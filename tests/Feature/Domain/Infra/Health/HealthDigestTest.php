<?php

use App\Domain\Infra\Health\HealthDigest;
use App\Enums\HealthStatus;
use App\Enums\NotificationStatus;
use App\Enums\SyncJob;
use App\Enums\SyncStatus;
use App\Models\NotificationLog;
use App\Models\Server;
use App\Models\ServerHealthCheck;
use App\Models\SyncRun;
use App\Models\WafDailyStat;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function digestDate(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-11-17', 'Asia/Taipei');
}

/**
 * @param  array<int, array<string, mixed>>  $findings
 * @param  array<string, mixed>  $metrics
 */
function healthCheckWith(array $findings, string $name = 'web-1', array $metrics = [], HealthStatus $status = HealthStatus::Warning, string $at = '2026-11-17 07:00:00'): ServerHealthCheck
{
    $server = Server::factory()->create(['name' => $name]);

    return ServerHealthCheck::factory()->create([
        'server_id' => $server->id, 'checked_at' => $at, 'status' => $status, 'findings' => $findings, 'metrics' => $metrics,
    ]);
}

function dFinding(string $level, string $title, int $streak = 1): array
{
    return ['key' => 'k'.md5($title), 'level' => $level, 'title' => $title, 'value' => null, 'baseline' => null, 'streak_days' => $streak];
}

beforeEach(function () {
    config([
        'services.line.channel_access_token' => 'tok',
        'services.line.user_id' => 'Uuser',
        'services.line.group_id' => 'Cgroup',
        'app.url' => 'http://127.0.0.1:8080',
    ]);
    Http::fake(['api.line.me/*' => Http::response([], 200)]);
});

it('returns null when everything is normal', function () {
    healthCheckWith([], status: HealthStatus::Ok);
    healthCheckWith([dFinding('notice', '需要重開機')], 'web-2', status: HealthStatus::Ok);
    WafDailyStat::factory()->create(['date' => '2026-11-16']);

    expect(app(HealthDigest::class)->build(digestDate()))->toBeNull();
});

it('formats the header and sections for 18 servers and 4 ACLs', function () {
    foreach (range(1, 16) as $i) {
        healthCheckWith([], "ok-{$i}", status: HealthStatus::Ok);
    }
    healthCheckWith([dFinding('critical', 'journal 錯誤暴增')], 'bad-1', status: HealthStatus::Critical);
    healthCheckWith([dFinding('warning', 'ssh 失敗 300 次', 3)], 'bad-2');
    healthCheckWith([], 'stopped-1', status: HealthStatus::Stopped);
    foreach (range(1, 3) as $i) {
        WafDailyStat::factory()->create(['web_acl' => "acl-{$i}", 'date' => '2026-11-16']);
    }
    WafDailyStat::factory()->create([
        'web_acl' => 'acl-bad', 'date' => '2026-11-16', 'status' => HealthStatus::Warning,
        'findings' => [dFinding('warning', 'blocked 暴增')],
    ]);

    $text = app(HealthDigest::class)->build(digestDate());
    fwrite(STDERR, "\n---SAMPLE---\n{$text}\n---\n");

    expect($text)->toBe(implode("\n", [
        '⚠️ 每日巡檢 11/17：18 台機器（2 台異常）、4 個 WAF（1 個異常）',
        '',
        '🔴 新',
        '• bad-1｜journal 錯誤暴增',
        '🟡 新',
        '• acl-bad｜blocked 暴增',
        '⏳ 持續',
        '• bad-2｜ssh 失敗 300 次（持續 3 天）',
        '',
        '明細：http://127.0.0.1:8080/admin/health-checks',
    ]));
});

it('lists critical first, caps at 10 bullets and counts the rest', function () {
    foreach (range(1, 6) as $i) {
        healthCheckWith([dFinding('warning', "w{$i}"), dFinding('critical', "c{$i}")], "srv-{$i}", status: HealthStatus::Critical);
    }

    $text = app(HealthDigest::class)->build(digestDate());

    expect(substr_count($text, '• '))->toBe(11)
        ->and($text)->toContain('• 另有 2 項')
        ->and(strpos($text, 'c1'))->toBeLessThan(strpos($text, 'w1'))
        ->and($text)->not->toContain('w6');
});

it('uses only the newest check per server on that date', function () {
    $server = Server::factory()->create(['name' => 'web-1']);
    ServerHealthCheck::factory()->create(['server_id' => $server->id, 'checked_at' => '2026-11-17 06:40:00', 'status' => HealthStatus::Warning, 'findings' => [dFinding('warning', 'old')]]);
    ServerHealthCheck::factory()->create(['server_id' => $server->id, 'checked_at' => '2026-11-17 07:10:00', 'status' => HealthStatus::Ok, 'findings' => []]);
    ServerHealthCheck::factory()->create(['server_id' => $server->id, 'checked_at' => '2026-11-16 07:10:00', 'status' => HealthStatus::Warning, 'findings' => [dFinding('warning', 'yesterday')]]);

    expect(app(HealthDigest::class)->build(digestDate()))->toBeNull();
    expect(ServerHealthCheck::query()->latestPerServerOn(digestDate())->count())->toBe(1);
});

it('never includes metric samples', function () {
    healthCheckWith([dFinding('warning', 'journal 錯誤暴增')], metrics: [
        'journal' => ['count' => 90, 'samples' => ['jwtSecret=abc123 failed', 'Nov 17 sshd[1]: Failed password for root']],
    ]);

    $text = app(HealthDigest::class)->build(digestDate());

    expect($text)->not->toContain('jwtSecret')->not->toContain('Failed password')->toContain('journal 錯誤暴增');
});

it('builds the failure text from the first 300 characters of the error', function () {
    $run = SyncRun::create(['job' => SyncJob::HealthCheck, 'started_at' => now(), 'status' => SyncStatus::Failed, 'error' => str_repeat('錯', 400)]);

    expect(app(HealthDigest::class)->failureText($run))->toBe('❌ 今日巡檢失敗：'.str_repeat('錯', 300));
});

function checkRun(SyncStatus $status = SyncStatus::Ok, ?string $error = null): SyncRun
{
    return SyncRun::create(['job' => SyncJob::HealthCheck, 'started_at' => '2026-11-17 07:00:00', 'finished_at' => '2026-11-17 07:05:00', 'status' => $status, 'error' => $error]);
}

function pushedTo(): array
{
    return collect(Http::recorded())->map(fn (array $pair): mixed => $pair[0]->data()['to'])->all();
}

it('pushes to the group id when set, else personal with a warning', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 08:10', 'Asia/Taipei'));
    healthCheckWith([dFinding('warning', 'x')]);
    checkRun();

    $this->artisan('infolink:health-digest')->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request->data()['to'] === 'Cgroup');
    expect(SyncRun::latestFor(SyncJob::HealthDigest)->stats)->toMatchArray(['sent' => 1, 'findings' => 1, 'target' => 'group']);
    expect(NotificationLog::query()->latest('id')->first()->payload['to'])->toBe('Cgroup');

    SyncRun::query()->where('job', SyncJob::HealthDigest)->delete();
    config(['services.line.group_id' => '']);
    Log::spy();

    $this->artisan('infolink:health-digest')->assertSuccessful();

    Log::shouldHaveReceived('warning')->with('LINE_GROUP_ID 未設定，巡檢摘要改送個人')->once();
    expect(pushedTo())->toBe(['Cgroup', 'Uuser'])
        ->and(SyncRun::latestFor(SyncJob::HealthDigest)->stats['target'])->toBe('personal');
});

it('records sent 0 and pushes nothing when everything is normal', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 08:10', 'Asia/Taipei'));
    healthCheckWith([], status: HealthStatus::Ok);
    checkRun();

    $this->artisan('infolink:health-digest')->assertSuccessful();

    Http::assertNothingSent();
    expect(SyncRun::latestFor(SyncJob::HealthDigest))->stats->toMatchArray(['sent' => 0])->status->toBe(SyncStatus::Ok);
});

it('does not send before 08:00 or after noon', function (string $time) {
    $this->travelTo(CarbonImmutable::parse("2026-11-17 {$time}", 'Asia/Taipei'));
    healthCheckWith([dFinding('critical', 'x')], status: HealthStatus::Critical);
    checkRun();

    $this->artisan('infolink:health-digest')->assertSuccessful();

    Http::assertNothingSent();
    expect(SyncRun::query()->where('job', SyncJob::HealthDigest)->count())->toBe(0);
})->with(['07:59', '12:00', '12:05']);

it('--force bypasses the window', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:05', 'Asia/Taipei'));
    healthCheckWith([dFinding('critical', 'x')], status: HealthStatus::Critical);
    checkRun();

    $this->artisan('infolink:health-digest --force')->assertSuccessful();

    Http::assertSentCount(1);
});

it('sends at most once per day', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 08:10', 'Asia/Taipei'));
    healthCheckWith([dFinding('warning', 'x')]);
    checkRun();

    $this->artisan('infolink:health-digest')->assertSuccessful();
    $this->artisan('infolink:health-digest')->assertSuccessful();

    Http::assertSentCount(1);
});

it('does nothing when no health check ran today yet', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 08:10', 'Asia/Taipei'));
    healthCheckWith([dFinding('warning', 'x')]);
    SyncRun::create(['job' => SyncJob::HealthCheck, 'started_at' => '2026-11-16 07:00:00', 'status' => SyncStatus::Ok]);

    $this->artisan('infolink:health-digest')->assertSuccessful();

    Http::assertNothingSent();
    expect(SyncRun::query()->where('job', SyncJob::HealthDigest)->count())->toBe(0);
});

it('sends a failed check to the personal user only', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 08:10', 'Asia/Taipei'));
    healthCheckWith([dFinding('critical', 'x')], status: HealthStatus::Critical);
    checkRun(SyncStatus::Failed, 'SSM 逾時');

    $this->artisan('infolink:health-digest')->assertSuccessful();

    expect(pushedTo())->toBe(['Uuser']);
    Http::assertSent(fn (Request $request) => str_contains($request->data()['messages'][0]['text'], '❌ 今日巡檢失敗：SSM 逾時'));
    expect(SyncRun::latestFor(SyncJob::HealthDigest)->stats)->toMatchArray(['sent' => 1, 'target' => 'personal']);
});

it('marks the digest run failed when LINE refuses the push', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 08:10', 'Asia/Taipei'));
    Http::swap(new Factory);
    Http::fake(['api.line.me/*' => Http::response(['message' => 'bad'], 400)]);
    healthCheckWith([dFinding('warning', 'x')]);
    checkRun();

    $this->artisan('infolink:health-digest');

    $run = SyncRun::latestFor(SyncJob::HealthDigest);
    expect($run->status)->toBe(SyncStatus::Failed)->and($run->error)->toContain('400')
        ->and(NotificationLog::query()->latest('id')->first()->status)->toBe(NotificationStatus::Failed);
});
