<?php

use App\Domain\Alerts\RuleEvaluator;
use App\Domain\Delivery\IssueTracker;
use App\Enums\InsightKind;
use App\Enums\InsightSeverity;
use App\Enums\InsightStatus;
use App\Models\Insight;
use App\Models\RedmineIssue;
use App\Models\TrackedIssue;
use Carbon\CarbonImmutable;
use Database\Seeders\AlertRuleSeeder;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-03 10:00'));
    config(['services.redmine.url' => 'http://redmine.test', 'services.redmine.acceptor_name' => '文豪']);
    $this->seed(AlertRuleSeeder::class);
    $this->evaluate = fn () => app(RuleEvaluator::class)->evaluate('tracked-issue');
});

test('an overdue tracked issue raises a warning', function () {
    RedmineIssue::factory()->create(['id' => 1234, 'subject' => '金流退款', 'created_on' => '2026-11-01', 'assignee_name' => '鈺文']);
    TrackedIssue::factory()->create(['issue_id' => 1234, 'target_date' => '2026-10-31', 'notes' => '客戶在等']);

    ($this->evaluate)();

    expect(Insight::sole())
        ->fingerprint->toBe('tracked-issue:1234')
        ->severity->toBe(InsightSeverity::Warning)
        ->title->toBe('#1234 金流退款 已逾期 3 天')
        ->body->toContain('客戶在等')
        ->evidence->toMatchArray(['alert_rule' => 'tracked-issue', 'issue_id' => 1234, 'target_source' => 'tracking']);
});

test('a tracked issue stuck in one status for the threshold raises a warning', function () {
    RedmineIssue::factory()->create(['id' => 7, 'subject' => '報表', 'status' => RedmineIssue::STATUS_VERIFYING, 'assignee_name' => '文豪', 'created_on' => '2026-10-27']);
    RedmineIssue::factory()->create(['id' => 8, 'created_on' => '2026-10-28']);
    TrackedIssue::factory()->create(['issue_id' => 7]);
    TrackedIssue::factory()->create(['issue_id' => 8]);

    ($this->evaluate)();

    expect(Insight::sole())
        ->fingerprint->toBe('tracked-issue:7')
        ->title->toBe('#7 報表 停在「驗證中」7 天')
        ->body->toContain('文豪驗收');
});

test('closing raises a done insight that resolves the risk one and stays until tracking stops', function () {
    $issue = RedmineIssue::factory()->create(['id' => 55, 'subject' => '上線', 'due_date' => '2026-10-01']);
    $tracked = TrackedIssue::factory()->create(['issue_id' => 55]);

    ($this->evaluate)();
    expect(Insight::sole()->fingerprint)->toBe('tracked-issue:55');

    $issue->update(['is_closed' => true, 'status' => '完成', 'closed_on' => '2026-11-03 09:00']);
    ($this->evaluate)();

    expect(Insight::where('fingerprint', 'tracked-issue:55')->sole()->status)->toBe(InsightStatus::Resolved)
        ->and(Insight::where('fingerprint', 'tracked-issue-done:55')->sole())
        ->status->toBe(InsightStatus::Open)
        ->kind->toBe(InsightKind::Observation)
        ->title->toBe('#55 上線 已完成');

    app(IssueTracker::class)->stop($tracked);
    ($this->evaluate)();

    expect(Insight::where('fingerprint', 'tracked-issue-done:55')->sole()->status)->toBe(InsightStatus::Resolved);
});

test('healthy and not yet synced tracked issues stay quiet', function () {
    RedmineIssue::factory()->create(['id' => 1, 'created_on' => '2026-11-02', 'due_date' => '2026-11-30']);
    TrackedIssue::factory()->create(['issue_id' => 1]);
    TrackedIssue::factory()->create(['issue_id' => 999]);

    ($this->evaluate)();

    expect(Insight::count())->toBe(0);
});
