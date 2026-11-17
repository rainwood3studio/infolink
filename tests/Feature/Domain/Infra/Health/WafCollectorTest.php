<?php

use App\Domain\Infra\Health\WafCollector;
use App\Domain\Infra\Health\WafGateway;
use App\Models\WafDailyStat;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Carbon\CarbonImmutable;

const TOP = ['ips' => [['ip' => '1.2.3.4', 'country' => 'CN', 'n' => 9]], 'countries' => [['country' => 'CN', 'n' => 9]], 'uris' => [['uri' => '/x', 'n' => 9]], 'rules' => [['rule' => 'r1', 'n' => 9]]];

function acl(string $name, ?string $logGroup = null, string $scope = 'CLOUDFRONT', string $region = 'us-east-1'): array
{
    return ['name' => $name, 'arn' => "arn:aws:wafv2:{$region}:1:global/webacl/{$name}/x", 'scope' => $scope, 'region' => $region, 'logGroup' => $logGroup];
}

function counts(int $allowed = 100, int $blocked = 10): array
{
    return ['allowed' => $allowed, 'blocked' => $blocked, 'counted' => 0, 'rules' => [['rule' => 'r1', 'allowed' => 0, 'blocked' => $blocked, 'counted' => 0]]];
}

function wafCollector(WafGateway $gateway): WafCollector
{
    return app()->make(WafCollector::class, ['gateway' => $gateway]);
}

it('upserts one row per acl and only queries logs for acls with logging', function () {
    $gateway = Mockery::mock(WafGateway::class);
    $gateway->shouldReceive('webAcls')->with('EC')->andReturn([acl('tcsb-www', 'aws-waf-logs-tcsb-www'), acl('tesla-prod-external', null, 'REGIONAL', 'ap-northeast-1')]);
    $gateway->shouldReceive('dailyCounts')->twice()->andReturn(counts());
    $gateway->shouldReceive('topBlocked')->once()->withArgs(fn ($a, $acl, $from, $to) => $acl['name'] === 'tcsb-www'
        && $from->equalTo(CarbonImmutable::parse('2026-11-16 00:00', 'Asia/Taipei'))
        && $to->equalTo(CarbonImmutable::parse('2026-11-17 00:00', 'Asia/Taipei')))->andReturn(TOP);

    $stats = wafCollector($gateway)->collect('EC', CarbonImmutable::parse('2026-11-16', 'Asia/Taipei'));

    expect($stats)->toMatchArray(['acls' => 2])
        ->and(WafDailyStat::count())->toBe(2)
        ->and(WafDailyStat::where('web_acl', 'tcsb-www')->first()->top)->toBe(TOP)
        ->and(WafDailyStat::where('web_acl', 'tesla-prod-external')->first()->top)->toBeNull()
        ->and(WafDailyStat::where('web_acl', 'tcsb-www')->first()->date->toDateString())->toBe('2026-11-16');
});

it('re-running the same date updates instead of duplicating', function () {
    $gateway = Mockery::mock(WafGateway::class);
    $gateway->shouldReceive('webAcls')->andReturn([acl('a'), acl('b')]);
    $gateway->shouldReceive('dailyCounts')->andReturn(counts(), counts(), counts(200, 20), counts(200, 20));

    $collector = wafCollector($gateway);
    $date = CarbonImmutable::parse('2026-11-16', 'Asia/Taipei');
    $collector->collect('EC', $date);
    $collector->collect('EC', $date);

    expect(WafDailyStat::count())->toBe(2)
        ->and(WafDailyStat::first()->allowed)->toBe(200);
});

it('stores null top when logs insights times out', function () {
    $gateway = Mockery::mock(WafGateway::class);
    $gateway->shouldReceive('webAcls')->andReturn([acl('tcsb-www', 'aws-waf-logs-tcsb-www')]);
    $gateway->shouldReceive('dailyCounts')->andReturn(counts());
    $gateway->shouldReceive('topBlocked')->andReturn(null);

    wafCollector($gateway)->collect('EC', CarbonImmutable::parse('2026-11-16', 'Asia/Taipei'));

    expect(WafDailyStat::first())->top->toBeNull()->blocked->toBe(10);
});

it('keeps counts when logs insights throws', function () {
    $gateway = Mockery::mock(WafGateway::class);
    $gateway->shouldReceive('webAcls')->andReturn([acl('tcsb-www', 'g')]);
    $gateway->shouldReceive('dailyCounts')->andReturn(counts());
    $gateway->shouldReceive('topBlocked')->andThrow(new RuntimeException('boom'));

    wafCollector($gateway)->collect('EC', CarbonImmutable::parse('2026-11-16', 'Asia/Taipei'));

    expect(WafDailyStat::first())->top->toBeNull()->allowed->toBe(100);
});

it('skips an acl whose counts fail, continues, then throws listing failures', function () {
    $gateway = Mockery::mock(WafGateway::class);
    $gateway->shouldReceive('webAcls')->andReturn([acl('bad'), acl('good')]);
    $gateway->shouldReceive('dailyCounts')->andReturnUsing(fn ($account, $acl) => $acl['name'] === 'bad' ? throw new RuntimeException('denied') : counts());

    expect(fn () => wafCollector($gateway)->collect('EC', CarbonImmutable::parse('2026-11-16', 'Asia/Taipei')))
        ->toThrow(RuntimeException::class, 'EC/bad: denied');

    expect(WafDailyStat::pluck('web_acl')->all())->toBe(['good']);
});

it('throws immediately when listing acls fails', function () {
    $gateway = Mockery::mock(WafGateway::class);
    $gateway->shouldReceive('webAcls')->andThrow(new RuntimeException('no access'));

    expect(fn () => wafCollector($gateway)->collect('EC', CarbonImmutable::parse('2026-11-16', 'Asia/Taipei')))->toThrow(RuntimeException::class, 'no access');
});

it('evaluates findings against history, flags the status and prunes old rows', function () {
    foreach (range(1, 7) as $i) {
        WafDailyStat::factory()->create(['account' => 'EC', 'web_acl' => 'a', 'date' => '2026-11-'.(16 - $i), 'allowed' => 1000, 'blocked' => 100, 'findings' => []]);
    }
    WafDailyStat::factory()->create(['account' => 'EC', 'web_acl' => 'a', 'date' => now()->subDays(100)->toDateString()]);

    $gateway = Mockery::mock(WafGateway::class);
    $gateway->shouldReceive('webAcls')->andReturn([acl('a')]);
    $gateway->shouldReceive('dailyCounts')->andReturn(counts(1000, 50000));

    $stats = wafCollector($gateway)->collect('EC', CarbonImmutable::parse('2026-11-16', 'Asia/Taipei'));

    expect($stats['warning'] + $stats['critical'])->toBe(1)
        ->and(WafDailyStat::where('date', '<', now()->subDays(90))->count())->toBe(0)
        ->and(WafDailyStat::whereDate('date', '2026-11-16')->first()->findings)->not->toBeEmpty();
});

it('dailyCounts parses ACL totals and per-rule sums', function () {
    $captured = [];
    $handler = new MockHandler([
        function (CommandInterface $command) use (&$captured) {
            $captured = $command->toArray();

            return new Result(['MetricDataResults' => [
                ['Id' => 'allowed', 'Values' => [70.0, 30.0]],
                ['Id' => 'blocked', 'Values' => [5.0]],
                ['Id' => 'counted', 'Values' => []],
            ]]);
        },
        new Result(['Metrics' => [
            ['MetricName' => 'BlockedRequests', 'Dimensions' => [['Name' => 'WebACL', 'Value' => 'tcsb-www'], ['Name' => 'Rule', 'Value' => 'ALL']]],
            ['MetricName' => 'BlockedRequests', 'Dimensions' => [['Name' => 'WebACL', 'Value' => 'tcsb-www'], ['Name' => 'Rule', 'Value' => 'rate-limit']]],
        ]]),
        new Result(['MetricDataResults' => [
            ['Id' => 'r0_allowed', 'Values' => [0.0]],
            ['Id' => 'r0_blocked', 'Values' => [4.0]],
            ['Id' => 'r0_counted', 'Values' => []],
        ]]),
    ]);
    $gateway = new class($handler) extends WafGateway
    {
        public function __construct(private MockHandler $handler) {}

        protected function client(string $class, string $account, string $region): object
        {
            return new $class(['region' => $region, 'version' => 'latest', 'handler' => $this->handler, 'credentials' => ['key' => 'k', 'secret' => 's']]);
        }
    };

    $result = $gateway->dailyCounts('EC', acl('tcsb-www'), CarbonImmutable::parse('2026-11-16', 'Asia/Taipei'), CarbonImmutable::parse('2026-11-17', 'Asia/Taipei'));

    expect($result['allowed'])->toBe(100)
        ->and($result['blocked'])->toBe(5)
        ->and($result['counted'])->toBe(0)
        ->and($result['rules'])->toBe([['rule' => 'rate-limit', 'allowed' => 0, 'blocked' => 4, 'counted' => 0]]);

    expect($captured['Namespace'] ?? 'AWS/WAFV2')->toBe('AWS/WAFV2')
        ->and($captured['MetricDataQueries'][0]['MetricStat']['Metric']['Namespace'])->toBe('AWS/WAFV2')
        ->and($captured['MetricDataQueries'][0]['MetricStat']['Period'])->toBe(86400)
        ->and($captured['MetricDataQueries'][0]['MetricStat']['Stat'])->toBe('Sum')
        ->and($captured['MetricDataQueries'][0]['MetricStat']['Metric']['Dimensions'])->toBe([['Name' => 'WebACL', 'Value' => 'tcsb-www'], ['Name' => 'Rule', 'Value' => 'ALL']]);
});
