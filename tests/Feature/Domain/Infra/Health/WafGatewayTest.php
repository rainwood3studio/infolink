<?php

use App\Domain\Infra\Health\WafGateway;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Result;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/** Gateway whose AWS clients use the given handler (MockHandler or any callable). */
function wafGatewayWith(callable $handler): WafGateway
{
    return new class($handler) extends WafGateway
    {
        public function __construct(private $handler) {}

        protected function client(string $class, string $account, string $region): object
        {
            return new $class(['region' => $region, 'version' => 'latest', 'handler' => $this->handler, 'credentials' => ['key' => 'k', 'secret' => 's']]);
        }
    };
}

function insightsRow(array $cells): array
{
    $row = [];
    foreach ($cells as $field => $value) {
        $row[] = ['field' => $field, 'value' => $value];
    }

    return $row;
}

function wafWindow(): array
{
    return [CarbonImmutable::parse('2026-11-16', 'Asia/Taipei'), CarbonImmutable::parse('2026-11-17', 'Asia/Taipei')];
}

it('topBlocked parses the four Logs Insights result sets', function () {
    Sleep::fake();
    $started = [];
    $polls = [];
    $payloads = [
        'q-ips' => [insightsRow(['ip' => '64.83.63.221', 'country' => 'US', 'n' => '15']), insightsRow(['ip' => '1.2.3.4', 'country' => 'CN', 'n' => '3'])],
        'q-countries' => [insightsRow(['country' => 'US', 'n' => '15'])],
        'q-uris' => [insightsRow(['uri' => '/wp-login.php', 'n' => '9'])],
        'q-rules' => [insightsRow(['rule' => 'rate-limit', 'n' => '12'])],
    ];

    $handler = function (CommandInterface $command) use (&$started, &$polls, $payloads) {
        if ($command->getName() === 'StartQuery') {
            $started[] = $command['queryString'];

            return new Result(['queryId' => ['q-ips', 'q-countries', 'q-uris', 'q-rules'][count($started) - 1]]);
        }

        $id = $command['queryId'];
        $polls[$id] = ($polls[$id] ?? 0) + 1;

        // First poll: still running; second: complete.
        return new Result($polls[$id] === 1 ? ['status' => 'Running', 'results' => []] : ['status' => 'Complete', 'results' => $payloads[$id]]);
    };

    [$from, $to] = wafWindow();
    $top = wafGatewayWith($handler)->topBlocked('EC', ['region' => 'us-east-1', 'logGroup' => 'aws-waf-logs-tcsb-www'], $from, $to);

    expect($started)->toHaveCount(4)
        ->and($started[0])->toContain('action = "BLOCK"')->toContain('httpRequest.clientIp')
        ->and($top)->toBe([
            'ips' => [['ip' => '64.83.63.221', 'country' => 'US', 'n' => 15], ['ip' => '1.2.3.4', 'country' => 'CN', 'n' => 3]],
            'countries' => [['country' => 'US', 'n' => 15]],
            'uris' => [['uri' => '/wp-login.php', 'n' => 9]],
            'rules' => [['rule' => 'rate-limit', 'n' => 12]],
        ]);
});

it('topBlocked returns null and stops the queries when they stay Running past the wait', function () {
    Carbon::setTestNow('2026-11-17 08:00:00');
    Sleep::fake();
    Sleep::whenFakingSleep(fn ($duration) => Carbon::setTestNow(now()->add($duration)));
    $stopped = [];
    $n = 0;

    $handler = function (CommandInterface $command) use (&$stopped, &$n) {
        return match ($command->getName()) {
            'StartQuery' => new Result(['queryId' => 'q'.$n++]),
            'StopQuery' => tap(new Result(['success' => true]), function () use (&$stopped, $command) {
                $stopped[] = $command['queryId'];
            }),
            default => new Result(['status' => 'Running', 'results' => []]),
        };
    };

    [$from, $to] = wafWindow();
    $top = wafGatewayWith($handler)->topBlocked('EC', ['region' => 'us-east-1', 'logGroup' => 'g'], $from, $to);

    expect($top)->toBeNull()
        ->and($stopped)->toBe(['q0', 'q1', 'q2', 'q3']);

    Carbon::setTestNow();
});

it('webAcls keeps an ACL with a null log group when reading its logging configuration fails', function () {
    Log::spy();

    $handler = function (CommandInterface $command) {
        return match ($command->getName()) {
            'ListWebACLs' => new Result(['WebACLs' => $command['Scope'] === 'REGIONAL' ? [['Name' => 'shop', 'ARN' => 'arn:aws:wafv2:ap-northeast-1:123456789012:regional/webacl/shop/abc', 'Id' => 'abc', 'LockToken' => 't']] : []]),
            'GetLoggingConfiguration' => new AwsException('denied', $command, ['code' => 'AccessDeniedException']),
        };
    };

    $acls = wafGatewayWith($handler)->webAcls('EC');

    expect($acls)->toHaveCount(1)
        ->and($acls[0])->toMatchArray(['name' => 'shop', 'logGroup' => null]);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => str_contains($message, 'WAF 記錄設定讀取失敗') && $context['error'] === 'AccessDeniedException')->once();
});
