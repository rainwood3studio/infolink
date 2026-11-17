<?php

namespace App\Domain\Infra\Health;

use App\Enums\HealthStatus;
use App\Models\WafDailyStat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Stores one {@see WafDailyStat} per web ACL of the account for a Taipei calendar day. An ACL whose counts cannot be
 * read is skipped (the others still run); the failures are thrown together at the end.
 */
class WafCollector
{
    public function __construct(
        private readonly WafGateway $gateway,
        private readonly HealthEvaluator $evaluator,
    ) {}

    /**
     * @return array<string, int>
     */
    public function collect(string $account, CarbonImmutable $date): array
    {
        $from = $date->setTimezone('Asia/Taipei')->startOfDay();
        $to = $from->addDay();
        $stats = ['acls' => 0, 'warning' => 0, 'critical' => 0];
        $errors = [];

        foreach ($this->gateway->webAcls($account) as $acl) {
            try {
                $counts = $this->gateway->dailyCounts($account, $acl, $from, $to);
            } catch (Throwable $exception) {
                Log::error('WAF counts failed.', ['account' => $account, 'web_acl' => $acl['name'], 'exception' => $exception]);
                $errors[] = "{$account}/{$acl['name']}: {$exception->getMessage()}";

                continue;
            }

            $top = null;

            if ($acl['logGroup'] !== null) {
                try {
                    $top = $this->gateway->topBlocked($account, $acl, $from, $to);
                } catch (Throwable $exception) {
                    Log::warning('WAF top blocked failed.', ['account' => $account, 'web_acl' => $acl['name'], 'exception' => $exception]);
                }
            }

            $day = $from->toDateString();
            $history = WafDailyStat::query()
                ->where('account', $account)->where('web_acl', $acl['name'])->where('date', '<', $day)
                ->latest('date')->limit(config('infolink.health.baseline_runs'))
                ->get(['allowed', 'blocked'])->map->only(['allowed', 'blocked'])->all();
            $previous = WafDailyStat::query()
                ->where('account', $account)->where('web_acl', $acl['name'])->where('date', '<', $day)
                ->latest('date')->first()?->findings ?? [];

            $findings = $this->evaluator->evaluateWaf($counts, $history, $previous);
            $status = HealthStatus::fromFindings($findings);

            // `date` is cast to a datetime, so match by calendar day instead of the raw string.
            $stat = WafDailyStat::query()->where('account', $account)->where('web_acl', $acl['name'])->whereDate('date', $day)->first()
                ?? new WafDailyStat(['account' => $account, 'web_acl' => $acl['name'], 'date' => $day]);
            $stat->fill(
                [
                    'scope' => $acl['scope'],
                    'region' => $acl['region'],
                    'allowed' => $counts['allowed'],
                    'blocked' => $counts['blocked'],
                    'counted' => $counts['counted'],
                    'rules' => $counts['rules'],
                    'top' => $top,
                    'findings' => array_map(fn (Finding $finding): array => $finding->toArray(), $findings),
                    'status' => $status,
                ],
            )->save();

            $stats['acls']++;
            if ($status === HealthStatus::Warning) {
                $stats['warning']++;
            } elseif ($status === HealthStatus::Critical) {
                $stats['critical']++;
            }
        }

        WafDailyStat::query()->where('date', '<', now()->subDays(config('infolink.health.retention_days'))->toDateString())->delete();

        if ($errors !== []) {
            throw new RuntimeException(Str::limit(implode("\n", $errors), 2000));
        }

        return $stats;
    }
}
