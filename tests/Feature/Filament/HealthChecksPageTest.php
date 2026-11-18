<?php

use App\Domain\Infra\Health\HealthCheckReport;
use App\Enums\HealthStatus;
use App\Filament\Pages\HealthChecks;
use App\Jobs\RunHealthCheckJob;
use App\Models\Server;
use App\Models\ServerHealthCheck;
use App\Models\User;
use App\Models\WafDailyStat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

it('renders servers, findings and wafs for the date', function () {
    $server = Server::factory()->create(['name' => 'scm-web', 'is_active' => true]);
    ServerHealthCheck::factory()->for($server)->create([
        'checked_at' => now(),
        'status' => HealthStatus::Warning,
        'metrics' => ['journal_err' => ['count' => 900, 'top' => [['msg' => 'disk slow', 'n' => 9]]]],
        'findings' => [['key' => 'journal', 'level' => 'warning', 'title' => 'journal 錯誤 900（平時 20，45×）', 'value' => 900, 'baseline' => 20, 'streak_days' => 1]],
    ]);
    WafDailyStat::factory()->create(['web_acl' => 'acl-shop', 'date' => today()->subDay(), 'blocked' => 4321]);

    $this->get(HealthChecks::getUrl())->assertOk();

    Livewire::test(HealthChecks::class)
        ->assertSee('scm-web')
        ->assertSee('journal 錯誤 900（平時 20，45×）')
        ->assertSee('disk slow')
        ->assertSee('acl-shop')
        ->assertSee('4,321')
        ->assertSee('Tesla QRCode引導站')
        ->assertSee('容器內的 nginx（如 scm-app1）不在 5xx 統計內');
});

it('shows empty state for a date without data', function () {
    Livewire::test(HealthChecks::class, ['date' => '2026-01-05'])
        ->assertSee('2026-01-05 沒有巡檢資料');
});

it('立即巡檢 dispatches the dedicated health check job', function () {
    Queue::fake();

    Livewire::test(HealthChecks::class)
        ->callAction('runNow')
        ->assertNotified('已排入巡檢，約 1–2 分鐘後重新整理');

    Queue::assertPushed(RunHealthCheckJob::class, fn (RunHealthCheckJob $job): bool => $job->timeout === 600 && $job->tries === 1 && $job->failOnTimeout);
});

it('builds the report with 7-day means, a blocked series and skips inactive servers', function () {
    $server = Server::factory()->create(['name' => 'a', 'is_active' => true]);
    foreach ([1, 2, 3] as $daysAgo) {
        ServerHealthCheck::factory()->for($server)->create(['checked_at' => now()->subDays($daysAgo), 'metrics' => ['ssh_fail' => ['count' => $daysAgo * 10]]]);
    }
    ServerHealthCheck::factory()->for($server)->create(['checked_at' => now(), 'metrics' => ['ssh_fail' => ['count' => 5]]]);
    ServerHealthCheck::factory()->for(Server::factory()->create(['is_active' => false]))->create(['checked_at' => now()]);
    WafDailyStat::factory()->create(['web_acl' => 'w', 'date' => today()->subDay(), 'blocked' => 7]);
    WafDailyStat::factory()->create(['web_acl' => 'w', 'date' => today()->subDays(3), 'blocked' => 3]);
    WafDailyStat::factory()->create(['web_acl' => 'w', 'date' => today(), 'blocked' => 99]);

    $report = app(HealthCheckReport::class)->forDate(CarbonImmutable::today(config('app.timezone')));

    expect($report['summary'])->toMatchArray(['servers' => 1, 'wafs' => 1])
        ->and($report['servers'][0]['counts']['ssh_fail'])->toBe(5)
        ->and($report['servers'][0]['means']['ssh_fail'])->toBe(20.0)
        ->and(array_values($report['wafs'][0]['series']))->toBe([null, null, null, null, 3, null, 7])
        ->and($report['wafs'][0]['blocked'])->toBe(7);
});

it('does not count a long-stopped machine in the summary', function () {
    ServerHealthCheck::factory()->for(Server::factory()->create(['is_active' => true]))->create(['checked_at' => now(), 'status' => HealthStatus::Ok, 'findings' => []]);
    ServerHealthCheck::factory()->for(Server::factory()->create(['is_active' => true]))->create(['checked_at' => now(), 'status' => HealthStatus::Stopped, 'findings' => []]);
    ServerHealthCheck::factory()->for(Server::factory()->create(['is_active' => true]))->create([
        'checked_at' => now(), 'status' => HealthStatus::Warning,
        'findings' => [['key' => 'stopped', 'level' => 'warning', 'title' => '機器已停機', 'value' => null, 'baseline' => null, 'streak_days' => 1]],
    ]);

    $report = app(HealthCheckReport::class)->forDate(CarbonImmutable::today(config('app.timezone')));

    expect($report['summary']['servers'])->toBe(2)
        ->and($report['servers'])->toHaveCount(3);
});
