<?php

use App\Domain\Alerts\EvaluationResult;
use App\Domain\Alerts\RuleEvaluator;
use App\Domain\Alerts\RuleOutcome;
use App\Domain\Infra\Health\HealthCheckRunner;
use App\Domain\Infra\Health\PartialCollectionFailure;
use App\Domain\Infra\Health\ServerHealthCollector;
use App\Domain\Infra\Health\WafCollector;
use App\Domain\Infra\SsmGateway;
use App\Enums\HealthStatus;
use App\Enums\SyncJob;
use App\Enums\SyncStatus;
use App\Jobs\RunHealthCheckJob;
use App\Models\Insight;
use App\Models\Server;
use App\Models\ServerHealthCheck;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Database\Seeders\AlertRuleSeeder;
use Illuminate\Support\Facades\Log;

function healthRun(SyncStatus $status, string $startedAt): SyncRun
{
    return SyncRun::create(['job' => SyncJob::HealthCheck, 'started_at' => $startedAt, 'status' => $status]);
}

function at(string $time): CarbonImmutable
{
    return CarbonImmutable::parse("2026-11-17 {$time}", 'Asia/Taipei');
}

it('does not run before 06:30', function () {
    expect(app(HealthCheckRunner::class)->shouldRun(at('06:29')))->toBeFalse()
        ->and(app(HealthCheckRunner::class)->shouldRun(at('06:30')))->toBeTrue();
});

it('runs once after 06:30 and not again after success', function () {
    $runner = app(HealthCheckRunner::class);
    expect($runner->shouldRun(at('07:00')))->toBeTrue();

    healthRun(SyncStatus::Ok, '2026-11-17 07:00:00');
    expect($runner->shouldRun(at('07:10')))->toBeFalse();
});

it('does not count a success from yesterday', function () {
    healthRun(SyncStatus::Ok, '2026-11-16 23:55:00');

    expect(app(HealthCheckRunner::class)->shouldRun(at('06:40')))->toBeTrue();
});

it('retries after a failure up to 3 attempts', function () {
    $runner = app(HealthCheckRunner::class);

    healthRun(SyncStatus::Failed, '2026-11-17 06:30:00');
    healthRun(SyncStatus::Failed, '2026-11-17 06:40:00');
    expect($runner->shouldRun(at('06:50')))->toBeTrue();

    healthRun(SyncStatus::Failed, '2026-11-17 06:50:00');
    expect($runner->shouldRun(at('07:00')))->toBeFalse();
});

it('run records stats from servers and waf and evaluates the rule', function () {
    $this->travelTo(at('07:00'));
    $this->mock(SsmGateway::class)->shouldReceive('targets')->andReturn([
        ['account' => 'EC', 'region' => 'ap-northeast-1'],
        ['account' => 'EC', 'region' => 'us-east-1'],
        ['account' => 'TCSB', 'region' => 'ap-northeast-1'],
    ]);
    $this->mock(ServerHealthCollector::class)->shouldReceive('collect')->once()->andReturn(['servers' => 4, 'checked' => 3]);
    $this->mock(WafCollector::class, function ($mock) {
        foreach (['EC', 'TCSB'] as $account) {
            $mock->shouldReceive('collect')->once()
                ->withArgs(fn ($a, $date) => $a === $account && $date->toDateString() === '2026-11-16' && $date->hour === 0)
                ->andReturn(['acls' => 2, 'warning' => 1, 'critical' => 0]);
        }
    });
    $this->mock(RuleEvaluator::class)->shouldReceive('evaluate')->once()->with('server-health')->andReturn(new EvaluationResult([], false));

    $run = app(HealthCheckRunner::class)->run();

    expect($run->error)->toBeNull()
        ->and($run->status)->toBe(SyncStatus::Ok)
        ->and($run->job)->toBe(SyncJob::HealthCheck)
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->error)->toBeNull()
        ->and($run->stats)->toMatchArray(['servers' => 4, 'checked' => 3, 'waf_acls' => 4, 'waf_warning' => 2, 'waf_critical' => 0]);
});

it('one failing stage still runs the others and marks the run failed', function () {
    $this->mock(SsmGateway::class)->shouldReceive('targets')->andReturn([
        ['account' => 'EC', 'region' => 'ap-northeast-1'],
        ['account' => 'TCSB', 'region' => 'ap-northeast-1'],
    ]);
    $this->mock(ServerHealthCollector::class)->shouldReceive('collect')->andThrow(new PartialCollectionFailure('EC@x: boom', ['servers' => 3, 'checked' => 2]));
    $this->mock(WafCollector::class, function ($mock) {
        $mock->shouldReceive('collect')->with('EC', Mockery::any())->once()->andThrow(new RuntimeException('waf down'));
        $mock->shouldReceive('collect')->with('TCSB', Mockery::any())->once()->andReturn(['acls' => 1, 'warning' => 0, 'critical' => 0]);
    });
    $this->mock(RuleEvaluator::class)->shouldReceive('evaluate')->once()->with('server-health')->andReturn(new EvaluationResult([], false));

    $run = app(HealthCheckRunner::class)->run();

    expect($run->status)->toBe(SyncStatus::Failed)
        ->and($run->error)->toContain('EC@x: boom')->toContain('waf down')
        ->and($run->stats)->toMatchArray(['servers' => 3, 'checked' => 2, 'waf_acls' => 1]);
});

it('the command prints a notice and skips when already done today', function () {
    $this->travelTo(at('08:00'));
    healthRun(SyncStatus::Ok, '2026-11-17 07:00:00');
    $this->mock(HealthCheckRunner::class)->makePartial()->shouldNotReceive('run');

    $this->artisan('infolink:health-check')->expectsOutputToContain('今日已巡檢')->assertExitCode(0);
});

it('raises a real insight for a critical finding through the unmocked rule evaluator', function () {
    $this->seed(AlertRuleSeeder::class);
    $server = Server::factory()->create(['name' => 'scm', 'instance_id' => 'i-scm', 'account' => 'TCSB']);
    ServerHealthCheck::factory()->for($server)->create([
        'checked_at' => now(),
        'status' => HealthStatus::Critical,
        'findings' => [['key' => 'container:web', 'level' => 'critical', 'title' => '容器 web 重啟', 'value' => 5, 'baseline' => 0.0, 'streak_days' => 1]],
    ]);
    $this->mock(SsmGateway::class)->shouldReceive('targets')->andReturn([]);
    $this->mock(ServerHealthCollector::class)->shouldReceive('collect')->andReturn(['servers' => 1]);
    $this->mock(WafCollector::class)->shouldNotReceive('collect');

    $run = app(HealthCheckRunner::class)->run();

    expect($run->status)->toBe(SyncStatus::Ok)
        ->and(Insight::sole()->fingerprint)->toBe('health:i-scm:container:web');
});

it('marks the run failed when the rule outcome carries an error', function () {
    $this->mock(SsmGateway::class)->shouldReceive('targets')->andReturn([]);
    $this->mock(ServerHealthCollector::class)->shouldReceive('collect')->andReturn(['servers' => 1]);
    $this->mock(RuleEvaluator::class)->shouldReceive('evaluate')->with('server-health')
        ->andReturn(new EvaluationResult([new RuleOutcome('server-health', '伺服器巡檢', error: 'handler exploded')], false));

    $run = app(HealthCheckRunner::class)->run();

    expect($run->status)->toBe(SyncStatus::Failed)
        ->and($run->error)->toContain('規則 server-health: handler exploded');
});

it('a fresh Running run blocks, a stale one (over 15 minutes) does not but counts as an attempt', function () {
    $runner = app(HealthCheckRunner::class);

    healthRun(SyncStatus::Running, '2026-11-17 07:00:00');
    expect($runner->shouldRun(at('07:10')))->toBeFalse()
        ->and($runner->shouldRun(at('07:16')))->toBeTrue();

    healthRun(SyncStatus::Failed, '2026-11-17 07:20:00');
    healthRun(SyncStatus::Failed, '2026-11-17 07:30:00');
    expect($runner->shouldRun(at('07:40')))->toBeFalse();
});

it('finalizes the run as failed when something unexpected throws', function () {
    $this->mock(SsmGateway::class)->shouldReceive('targets')->andReturn([['account' => 'EC', 'region' => 'ap-northeast-1']]);
    $this->mock(ServerHealthCollector::class)->shouldReceive('collect')->andReturn(['servers' => 1]);
    // A malformed stat value makes the merge outside any stage throw a TypeError.
    $this->mock(WafCollector::class)->shouldReceive('collect')->andReturn(['acls' => []]);
    $this->mock(RuleEvaluator::class)->shouldNotReceive('evaluate');

    expect(fn () => app(HealthCheckRunner::class)->run())->toThrow(TypeError::class);

    $run = SyncRun::sole();
    expect($run->status)->toBe(SyncStatus::Failed)
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->error)->toContain('未預期錯誤')
        ->and($run->stats)->toMatchArray(['servers' => 1]);
});

it('warns when the server-health rule is missing or inactive', function () {
    Log::spy();
    $this->mock(SsmGateway::class)->shouldReceive('targets')->andReturn([]);
    $this->mock(ServerHealthCollector::class)->shouldReceive('collect')->andReturn([]);

    app(HealthCheckRunner::class)->run();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'server-health'))->once();
});

it('the job runs the health check once, without retries', function () {
    $this->mock(HealthCheckRunner::class)->shouldReceive('run')->once()->andReturn(new SyncRun);

    $job = new RunHealthCheckJob;
    app()->call([$job, 'handle']);

    expect($job->tries)->toBe(1)->and($job->timeout)->toBe(600)->and($job->failOnTimeout)->toBeTrue();
});

it('keeps the scheduled health check and digest off unless HEALTH_CHECK_ENABLED is set', function () {
    config(['infolink.health.enabled' => false]);

    $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->command, 'infolink:health-'));

    expect($events)->toHaveCount(2)
        ->and($events->contains(fn ($event): bool => $event->filtersPass(app())))->toBeFalse();
});
