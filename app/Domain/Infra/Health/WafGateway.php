<?php

namespace App\Domain\Infra\Health;

use App\Domain\Infra\SsmGateway;
use Aws\CloudWatch\CloudWatchClient;
use Aws\CloudWatchLogs\CloudWatchLogsClient;
use Aws\Exception\AwsException;
use Aws\Wafv2\Wafv2Client;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Read-only wrapper over WAFv2, CloudWatch and CloudWatch Logs for the daily health check. Credentials come from the
 * named profile (the account name), like {@see SsmGateway}.
 */
class WafGateway
{
    public const string NAMESPACE = 'AWS/WAFV2';

    public const int QUERY_WAIT_SECONDS = 60;

    /** Scope and region pairs: CloudFront ACLs live in us-east-1. */
    public const array SCOPES = ['CLOUDFRONT' => 'us-east-1', 'REGIONAL' => 'ap-northeast-1'];

    private const array METRICS = ['allowed' => 'AllowedRequests', 'blocked' => 'BlockedRequests', 'counted' => 'CountedRequests'];

    /**
     * @return list<array{name:string, arn:string, scope:string, region:string, logGroup:?string}>
     */
    public function webAcls(string $account): array
    {
        $acls = [];

        foreach (self::SCOPES as $scope => $region) {
            $client = $this->client(Wafv2Client::class, $account, $region);
            $marker = null;

            do {
                $page = $client->listWebACLs(array_filter(['Scope' => $scope, 'Limit' => 100, 'NextMarker' => $marker]));

                foreach ($page['WebACLs'] ?? [] as $acl) {
                    $acls[] = [
                        'name' => $acl['Name'],
                        'arn' => $acl['ARN'],
                        'scope' => $scope,
                        'region' => $region,
                        'logGroup' => $this->logGroup($client, $acl['ARN']),
                    ];
                }

                $marker = $page['NextMarker'] ?? null;
            } while ($marker);
        }

        return $acls;
    }

    /**
     * ACL totals over `[$from, $to)` plus the per-rule breakdown.
     *
     * @param  array{name:string, scope:string, region:string}  $acl
     * @return array{allowed:int, blocked:int, counted:int, rules:list<array{rule:string, allowed:int, blocked:int, counted:int}>}
     */
    public function dailyCounts(string $account, array $acl, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $client = $this->client(CloudWatchClient::class, $account, $acl['region']);

        $dimensions = [['Name' => 'WebACL', 'Value' => $acl['name']], ['Name' => 'Rule', 'Value' => 'ALL']];
        if ($acl['scope'] === 'REGIONAL') {
            $dimensions[] = ['Name' => 'Region', 'Value' => $acl['region']];
        }

        $totals = $this->sums($client, $this->queries('', $dimensions), $from, $to);

        $ruleDimensions = [];
        foreach ($client->getPaginator('ListMetrics', ['Namespace' => self::NAMESPACE, 'Dimensions' => [['Name' => 'WebACL', 'Value' => $acl['name']]]]) as $page) {
            foreach ($page['Metrics'] ?? [] as $metric) {
                $rule = collect($metric['Dimensions'])->firstWhere('Name', 'Rule')['Value'] ?? null;

                if ($rule !== null && $rule !== 'ALL') {
                    $ruleDimensions[$rule] ??= $metric['Dimensions'];
                }
            }
        }

        $rules = [];
        $index = 0;
        foreach (array_chunk($ruleDimensions, 150, true) as $chunk) {
            $queries = [];
            $names = [];
            foreach ($chunk as $rule => $dims) {
                $prefix = 'r'.$index.'_';
                $names[$prefix] = $rule;
                $queries = [...$queries, ...$this->queries($prefix, $dims)];
                $index++;
            }

            $sums = $this->sums($client, $queries, $from, $to);

            foreach ($names as $prefix => $rule) {
                $rules[] = ['rule' => $rule, 'allowed' => $sums[$prefix.'allowed'], 'blocked' => $sums[$prefix.'blocked'], 'counted' => $sums[$prefix.'counted']];
            }
        }

        return [
            'allowed' => $totals['allowed'],
            'blocked' => $totals['blocked'],
            'counted' => $totals['counted'],
            'rules' => $rules,
        ];
    }

    /**
     * Top blocked clients, countries, URIs and terminating rules from the ACL's log group, or null when Logs Insights
     * has not finished within {@see self::QUERY_WAIT_SECONDS}.
     *
     * @param  array{region:string, logGroup:?string}  $acl
     * @return array{ips:list<array{ip:string, country:?string, n:int}>, countries:list<array{country:string, n:int}>, uris:list<array{uri:string, n:int}>, rules:list<array{rule:string, n:int}>}|null
     */
    public function topBlocked(string $account, array $acl, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        $client = $this->client(CloudWatchLogsClient::class, $account, $acl['region']);
        $block = 'filter action = "BLOCK" | stats count(*) as n by ';
        $queries = [
            'ips' => $block.'httpRequest.clientIp as ip, httpRequest.country as country | sort n desc | limit 10',
            'countries' => $block.'httpRequest.country as country | sort n desc | limit 10',
            'uris' => $block.'httpRequest.uri as uri | sort n desc | limit 10',
            'rules' => $block.'terminatingRuleId as rule | sort n desc | limit 5',
        ];

        $ids = [];
        foreach ($queries as $key => $query) {
            $ids[$key] = $client->startQuery([
                'logGroupName' => $acl['logGroup'],
                'startTime' => $from->getTimestamp(),
                'endTime' => $to->getTimestamp() - 1,
                'queryString' => $query,
            ])['queryId'];
        }

        $deadline = Carbon::now()->addSeconds(self::QUERY_WAIT_SECONDS);
        $rows = [];

        do {
            Sleep::for(2)->seconds();

            foreach ($ids as $key => $id) {
                if (isset($rows[$key])) {
                    continue;
                }

                $result = $client->getQueryResults(['queryId' => $id]);
                $status = $result['status'] ?? null;

                if ($status === 'Complete') {
                    $rows[$key] = $result['results'] ?? [];
                } elseif (in_array($status, ['Failed', 'Cancelled', 'Timeout'], true)) {
                    throw new \RuntimeException("Logs Insights query {$key} {$status}");
                }
            }
        } while (count($rows) < count($ids) && Carbon::now()->lt($deadline));

        if (count($rows) < count($ids)) {
            foreach ($ids as $key => $id) {
                if (! isset($rows[$key])) {
                    try {
                        $client->stopQuery(['queryId' => $id]);
                    } catch (AwsException) {
                        // Best effort: the query is abandoned either way.
                    }
                }
            }

            return null;
        }

        $map = fn (string $key, array $fields): array => array_map(function (array $row) use ($fields): array {
            $values = [];
            foreach ($row as $cell) {
                $values[$cell['field']] = $cell['value'];
            }

            $item = [];
            foreach ($fields as $field) {
                $item[$field] = $values[$field] ?? null;
            }
            $item['n'] = (int) ($values['n'] ?? 0);

            return $item;
        }, $rows[$key]);

        return [
            'ips' => $map('ips', ['ip', 'country']),
            'countries' => $map('countries', ['country']),
            'uris' => $map('uris', ['uri']),
            'rules' => $map('rules', ['rule']),
        ];
    }

    private function logGroup(Wafv2Client $client, string $arn): ?string
    {
        try {
            $destinations = $client->getLoggingConfiguration(['ResourceArn' => $arn])['LoggingConfiguration']['LogDestinationConfigs'] ?? [];
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'WAFNonexistentItemException') {
                // Only the top-blocked lists need the log group; the daily counts still work without it.
                Log::warning('WAF 記錄設定讀取失敗，略過封鎖排行', ['arn' => $arn, 'error' => $e->getAwsErrorCode() ?? $e->getMessage()]);
            }

            return null;
        }

        foreach ($destinations as $destination) {
            if (str_starts_with($destination, 'arn:aws:logs:')) {
                // arn:aws:logs:<region>:<account>:log-group:<name>[:*]
                $parts = explode(':', $destination);

                return $parts[6] ?? null;
            }
        }

        return null;
    }

    /**
     * @param  list<array{Name:string, Value:string}>  $dimensions
     * @return list<array<string, mixed>>
     */
    private function queries(string $prefix, array $dimensions): array
    {
        $queries = [];

        foreach (self::METRICS as $key => $metric) {
            $queries[] = [
                'Id' => $prefix.$key,
                'MetricStat' => [
                    'Metric' => ['Namespace' => self::NAMESPACE, 'MetricName' => $metric, 'Dimensions' => $dimensions],
                    'Period' => 86400,
                    'Stat' => 'Sum',
                ],
                'ReturnData' => true,
            ];
        }

        return $queries;
    }

    /**
     * @param  list<array<string, mixed>>  $queries
     * @return array<string, int> summed values keyed by query id (missing data is 0)
     */
    private function sums(CloudWatchClient $client, array $queries, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $sums = array_fill_keys(array_column($queries, 'Id'), 0);

        foreach ($client->getPaginator('GetMetricData', [
            'MetricDataQueries' => $queries,
            'StartTime' => $from->getTimestamp(),
            'EndTime' => $to->getTimestamp(),
        ]) as $page) {
            foreach ($page['MetricDataResults'] ?? [] as $result) {
                $sums[$result['Id']] += (int) round(array_sum($result['Values'] ?? []));
            }
        }

        return $sums;
    }

    /**
     * AWS client factory; a seam so tests can inject a MockHandler.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    protected function client(string $class, string $account, string $region): object
    {
        return new $class(['profile' => $account, 'region' => $region, 'version' => 'latest']);
    }
}
