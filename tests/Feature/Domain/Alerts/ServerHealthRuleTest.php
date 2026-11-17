<?php

use App\Domain\Alerts\RuleEvaluator;
use App\Enums\HealthStatus;
use App\Enums\InsightSeverity;
use App\Enums\InsightStatus;
use App\Models\Insight;
use App\Models\Server;
use App\Models\ServerHealthCheck;
use App\Models\WafDailyStat;
use Database\Seeders\AlertRuleSeeder;

beforeEach(function () {
    $this->seed(AlertRuleSeeder::class);
    $this->server = Server::factory()->create(['name' => 'scm', 'instance_id' => 'i-scm', 'account' => 'TCSB']);
    $this->finding = fn (string $key, string $level, string $title) => [
        'key' => $key, 'level' => $level, 'title' => $title, 'value' => 12, 'baseline' => 1.0, 'streak_days' => 1,
    ];
    $this->check = fn (array $findings, $at = null) => ServerHealthCheck::factory()->for($this->server)->create([
        'checked_at' => $at ?? now()->subHour(),
        'status' => HealthStatus::Critical,
        'findings' => $findings,
        'metrics' => ['ssh_login' => ['samples' => ['SECRET raw log line']]],
    ]);
});

test('raises an insight per critical finding only', function () {
    ($this->check)([
        ($this->finding)('ssh_login:1.2.3.4', 'critical', '非白名單 IP 登入 ubuntu ← 1.2.3.4'),
        ($this->finding)('journal_errors', 'warning', 'journal 錯誤偏高'),
    ]);

    app(RuleEvaluator::class)->evaluate('server-health');

    $insight = Insight::sole();
    expect($insight->fingerprint)->toBe('health:i-scm:ssh_login:1.2.3.4')
        ->and($insight->severity)->toBe(InsightSeverity::Critical)
        ->and($insight->title)->toBe('scm｜非白名單 IP 登入 ubuntu ← 1.2.3.4')
        ->and($insight->body)->toContain('TCSB', '明細：後台「維運 → 每日巡檢」')
        ->and($insight->body)->not->toContain('SECRET');
});

test('raises an insight for a critical WAF finding', function () {
    WafDailyStat::factory()->create([
        'account' => 'EC',
        'web_acl' => 'shop-acl',
        'date' => today()->subDay(),
        'findings' => [($this->finding)('waf_blocked', 'critical', 'WAF 封鎖暴增')],
    ]);

    app(RuleEvaluator::class)->evaluate('server-health');

    expect(Insight::sole()->only('fingerprint', 'title'))->toBe([
        'fingerprint' => 'health:waf:EC:shop-acl:waf_blocked',
        'title' => 'shop-acl｜WAF 封鎖暴增',
    ]);
});

test('resolves when the next check no longer has the finding', function () {
    ($this->check)([
        ($this->finding)('ssh_login:1.2.3.4', 'critical', '非白名單 IP 登入 ubuntu ← 1.2.3.4'),
        ($this->finding)('container:web', 'critical', '容器 web 重啟'),
    ], now()->subDay());
    app(RuleEvaluator::class)->evaluate('server-health');
    expect(Insight::unresolved()->count())->toBe(2);

    ($this->check)([($this->finding)('container:web', 'critical', '容器 web 重啟')]);
    app(RuleEvaluator::class)->evaluate('server-health');

    expect(Insight::orderBy('fingerprint')->get()->map(fn ($i) => [$i->fingerprint, $i->status])->all())->toBe([
        ['health:i-scm:container:web', InsightStatus::Open],
        ['health:i-scm:ssh_login:1.2.3.4', InsightStatus::Resolved],
    ]);
});

test('ignores checks older than 36 hours', function () {
    ($this->check)([($this->finding)('kernel', 'critical', 'kernel 錯誤')], now()->subHours(37));

    app(RuleEvaluator::class)->evaluate('server-health');

    expect(Insight::count())->toBe(0);
});

test('ignores inactive servers', function () {
    $this->server->update(['is_active' => false]);
    ($this->check)([($this->finding)('kernel', 'critical', 'kernel 錯誤')]);

    app(RuleEvaluator::class)->evaluate('server-health');

    expect(Insight::count())->toBe(0);
});
