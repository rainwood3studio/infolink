<?php

use App\Domain\Infra\Health\HealthEvaluator;
use App\Domain\Infra\Health\PartialCollectionFailure;
use App\Domain\Infra\Health\ServerHealthCollector;
use App\Domain\Infra\SsmGateway;
use App\Enums\FindingLevel;
use App\Enums\HealthStatus;
use App\Models\Server;
use App\Models\ServerHealthCheck;

function healthNode(string $id, array $overrides = []): array
{
    return [
        'instance_id' => $id,
        'computer_name' => "host-{$id}",
        'platform' => 'Linux',
        'platform_name' => 'Ubuntu',
        'ping_status' => 'Online',
        'name' => "name-{$id}",
        'instance_type' => 't3.small',
        'state' => 'running',
        ...$overrides,
    ];
}

function mockHealthGateway(array $nodes, ?Closure $runScript = null): void
{
    test()->mock(SsmGateway::class, function ($mock) use ($nodes, $runScript) {
        $mock->shouldReceive('targets')->andReturn([['account' => 'default', 'region' => 'ap-northeast-1']]);
        $mock->shouldReceive('instances')->with('default', 'ap-northeast-1')->andReturn($nodes);
        if ($runScript) {
            $mock->shouldReceive('runScript')->andReturnUsing($runScript);
        }
    });
}

function okResults(array $ids, string $output): array
{
    return collect($ids)->mapWithKeys(fn ($id) => [$id => ['status' => 'Success', 'output' => $output, 'error' => '']])->all();
}

it('stores one check per server with status from findings', function () {
    $fixture = file_get_contents(base_path('tests/Fixtures/health/minimal.json'));
    mockHealthGateway([healthNode('i-a')], fn ($a, $r, $doc, $script, $ids) => okResults($ids, $fixture));

    $stats = app(ServerHealthCollector::class)->collect();

    $check = ServerHealthCheck::query()->sole();
    expect($check->status)->toBe(HealthStatus::Ok)
        ->and($check->metrics['snapshot'])->not->toBeNull()
        ->and($stats)->toMatchArray(['servers' => 1, 'checked' => 1, 'unreachable' => 0]);
});

it('stores a check with unparseable output as unreachable and keeps going', function () {
    $fixture = file_get_contents(base_path('tests/Fixtures/health/minimal.json'));
    mockHealthGateway([healthNode('i-bad'), healthNode('i-good')], fn ($a, $r, $doc, $script, $ids) => [
        'i-bad' => ['status' => 'Success', 'output' => 'garbage', 'error' => ''],
        'i-good' => ['status' => 'Success', 'output' => $fixture, 'error' => ''],
    ]);

    $stats = app(ServerHealthCollector::class)->collect();

    $bad = ServerHealthCheck::query()->whereRelation('server', 'instance_id', 'i-bad')->sole();
    $good = ServerHealthCheck::query()->whereRelation('server', 'instance_id', 'i-good')->sole();
    expect($bad->status)->toBe(HealthStatus::Unreachable)
        ->and($bad->findings[0]['key'])->toBe('unreachable')
        ->and($bad->findings[0]['title'])->toStartWith('巡檢失敗')
        ->and($bad->error)->not->toBeNull()
        ->and($good->status)->toBe(HealthStatus::Ok)
        ->and($stats['unreachable'])->toBe(1)
        ->and($stats['checked'])->toBe(1);
});

it('flags a server that stopped since the last check but not one that was already stopped', function () {
    foreach (['i-new-stop' => HealthStatus::Ok, 'i-clone' => HealthStatus::Stopped] as $id => $previous) {
        ServerHealthCheck::factory()->for(Server::factory()->create(['instance_id' => $id]))->create([
            'status' => $previous, 'checked_at' => now()->subDay(),
        ]);
    }
    mockHealthGateway([healthNode('i-new-stop', ['state' => 'stopped']), healthNode('i-clone', ['state' => 'stopped'])], fn () => []);

    $stats = app(ServerHealthCollector::class)->collect();

    $new = ServerHealthCheck::query()->whereRelation('server', 'instance_id', 'i-new-stop')->latest('id')->first();
    $clone = ServerHealthCheck::query()->whereRelation('server', 'instance_id', 'i-clone')->latest('id')->first();
    expect($new->status)->toBe(HealthStatus::Warning)
        ->and($new->findings[0]['key'])->toBe('stopped')
        ->and($new->findings[0]['title'])->toBe('機器已停機')
        ->and($clone->status)->toBe(HealthStatus::Stopped)
        ->and($clone->findings)->toBe([])
        ->and($stats['stopped'])->toBe(2);
});

it('does not send the script to stopped, offline or windows nodes', function () {
    $fixture = file_get_contents(base_path('tests/Fixtures/health/minimal.json'));
    $sent = [];
    mockHealthGateway([
        healthNode('i-run'),
        healthNode('i-stop', ['state' => 'stopped']),
        healthNode('i-off', ['ping_status' => 'ConnectionLost']),
        healthNode('i-win', ['platform' => 'Windows']),
    ], function ($a, $r, $doc, $script, $ids, $comment) use (&$sent, $fixture) {
        $sent = $ids;
        expect($doc)->toBe('AWS-RunShellScript')
            ->and($script)->toStartWith("nice -n 19 ionice -c3 bash -s <<'INFOLINK_HEALTH'\n")
            ->and($comment)->toBe('infolink: daily health check (read-only)');

        return okResults($ids, $fixture);
    });

    $stats = app(ServerHealthCollector::class)->collect();

    expect($sent)->toBe(['i-run'])
        ->and($stats)->toMatchArray(['servers' => 4, 'checked' => 1, 'stopped' => 1, 'unreachable' => 1, 'unsupported' => 1]);
    $off = ServerHealthCheck::query()->whereRelation('server', 'instance_id', 'i-off')->sole();
    expect($off->status)->toBe(HealthStatus::Unreachable)->and($off->findings[0]['title'])->toBe('SSM 狀態 ConnectionLost');
    expect(ServerHealthCheck::query()->whereRelation('server', 'instance_id', 'i-win')->sole()->status)->toBe(HealthStatus::Unsupported);
});

it('prunes checks older than 90 days', function () {
    $server = Server::factory()->create();
    ServerHealthCheck::factory()->for($server)->create(['checked_at' => now()->subDays(91)]);
    $recent = ServerHealthCheck::factory()->for($server)->create(['checked_at' => now()->subDays(89)]);
    mockHealthGateway([]);

    app(ServerHealthCollector::class)->collect();

    expect(ServerHealthCheck::query()->pluck('id')->all())->toBe([$recent->id]);
});

it('throws after processing every target when all targets fail', function () {
    $this->mock(SsmGateway::class, function ($mock) {
        $mock->shouldReceive('targets')->andReturn([['account' => 'a', 'region' => 'r']]);
        $mock->shouldReceive('instances')->andThrow(new RuntimeException('boom'));
    });

    expect(fn () => app(ServerHealthCollector::class)->collect())->toThrow(RuntimeException::class, 'a@r: boom');
});

it('treats a server already flagged as stopped by a warning check as still stopped', function () {
    ServerHealthCheck::factory()->for(Server::factory()->create(['instance_id' => 'i-day2']))->create([
        'status' => HealthStatus::Warning, 'checked_at' => now()->subDay(),
        'findings' => [['key' => 'stopped', 'level' => 'warning', 'title' => '機器已停機', 'value' => null, 'baseline' => null, 'streak_days' => 1]],
    ]);
    mockHealthGateway([healthNode('i-day2', ['state' => 'stopped'])]);

    app(ServerHealthCollector::class)->collect();

    $check = ServerHealthCheck::query()->latest('id')->first();
    expect($check->status)->toBe(HealthStatus::Stopped)->and($check->findings)->toBe([]);
});

it('stores healthy targets and then throws naming the failed target', function () {
    $fixture = file_get_contents(base_path('tests/Fixtures/health/minimal.json'));
    $this->mock(SsmGateway::class, function ($mock) use ($fixture) {
        $mock->shouldReceive('targets')->andReturn([['account' => 'a', 'region' => 'r1'], ['account' => 'b', 'region' => 'r2']]);
        $mock->shouldReceive('instances')->with('a', 'r1')->andThrow(new RuntimeException('boom'));
        $mock->shouldReceive('instances')->with('b', 'r2')->andReturn([healthNode('i-b')]);
        $mock->shouldReceive('runScript')->andReturnUsing(fn ($a, $r, $d, $s, $ids) => okResults($ids, $fixture));
    });

    try {
        app(ServerHealthCollector::class)->collect();
        $this->fail('expected PartialCollectionFailure');
    } catch (PartialCollectionFailure $exception) {
        expect($exception->getMessage())->toContain('a@r1: boom')
            ->and($exception->stats)->toMatchArray(['servers' => 1, 'checked' => 1]);
    }

    expect(ServerHealthCheck::query()->count())->toBe(1);
});

it('a same-day re-run does not feed its own baseline', function () {
    $this->travelTo(now()->setTimezone('Asia/Taipei')->setTime(9, 0));
    $server = Server::factory()->create(['instance_id' => 'i-a']);
    $journal = fn (int $count): array => ['journal_err' => ['count' => $count, 'top' => []]];
    foreach (range(1, 7) as $daysAgo) {
        // Two checks on one prior day: only the newest of that day may count.
        ServerHealthCheck::factory()->for($server)->create(['checked_at' => now()->subDays($daysAgo)->setTime(7, 0), 'metrics' => $journal(10)]);
    }
    ServerHealthCheck::factory()->for($server)->create(['checked_at' => now()->subDay()->setTime(6, 40), 'metrics' => $journal(5000)]);
    ServerHealthCheck::factory()->for($server)->create(['checked_at' => now()->setTime(7, 0), 'metrics' => $journal(200)]);
    mockHealthGateway([healthNode('i-a')], fn ($a, $r, $doc, $script, $ids) => okResults($ids, json_encode($journal(200))));

    app(ServerHealthCollector::class)->collect();

    $rerun = ServerHealthCheck::query()->latest('id')->first();
    $finding = collect($rerun->findings)->firstWhere('key', 'journal');
    expect($finding['level'])->toBe(FindingLevel::Critical->value)
        ->and($finding['baseline'])->toEqual(10);
});

it('stores a server whose evaluation throws as unreachable and keeps going', function () {
    $fixture = file_get_contents(base_path('tests/Fixtures/health/minimal.json'));
    mockHealthGateway([healthNode('i-bad'), healthNode('i-good')], fn ($a, $r, $doc, $script, $ids) => okResults($ids, $fixture));
    $this->mock(HealthEvaluator::class, function ($mock) {
        $mock->shouldReceive('evaluateServer')->once()->andThrow(new TypeError('malformed'));
        $mock->shouldReceive('evaluateServer')->once()->andReturn([]);
    });

    $stats = app(ServerHealthCollector::class)->collect();

    $bad = ServerHealthCheck::query()->whereRelation('server', 'instance_id', 'i-bad')->sole();
    expect($bad->status)->toBe(HealthStatus::Unreachable)
        ->and($bad->findings[0]['title'])->toBe('巡檢失敗：輸出無法處理')
        ->and($bad->error)->toBe('malformed')
        ->and($stats)->toMatchArray(['checked' => 1, 'unreachable' => 1]);
});

it('keeps the SSM error text out of the unreachable finding title', function () {
    mockHealthGateway([healthNode('i-a')], fn () => ['i-a' => ['status' => 'Failed', 'output' => '', 'error' => 'bash: /secret/path: Permission denied']]);

    app(ServerHealthCollector::class)->collect();

    $check = ServerHealthCheck::query()->sole();
    expect($check->findings[0]['title'])->toBe('巡檢失敗：Failed')
        ->and($check->error)->toBe('Failed bash: /secret/path: Permission denied');
});
