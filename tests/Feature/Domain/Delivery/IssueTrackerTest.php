<?php

use App\Domain\Delivery\IssueTracker;
use App\Enums\Source;
use App\Models\RedmineIssue;
use App\Models\RedmineStatusChange;
use App\Models\TrackedIssue;
use Carbon\CarbonImmutable;
use Tests\Feature\Domain\Delivery\Sync\FakeRedmine;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-03 10:00'));
    config(['services.redmine.url' => 'http://redmine.test', 'services.redmine.acceptor_name' => '文豪']);
    $this->tracker = app(IssueTracker::class);
});

test('tracking twice keeps one row, resumes a stopped one and only overwrites the fields passed', function () {
    $issue = RedmineIssue::factory()->create(['id' => 1234]);

    $this->tracker->track(1234, '客戶在等', '2026-11-20');
    $tracked = TrackedIssue::sole();
    $this->tracker->stop($tracked);

    expect($tracked->refresh()->isActive())->toBeFalse();

    $this->tracker->track(1234);

    expect(TrackedIssue::sole())
        ->isActive()->toBeTrue()
        ->notes->toBe('客戶在等')
        ->target_date->toDateString()->toBe('2026-11-20')
        ->source->toBe(Source::Manual);
});

test('an issue the mirror does not have yet is fetched from Redmine', function () {
    $redmine = new FakeRedmine;
    $redmine->issues = [FakeRedmine::issue(4321, ['subject' => '新開的單'])];

    $this->tracker->track(4321);

    expect(RedmineIssue::find(4321)?->subject)->toBe('新開的單');
});

test('tracking still works when Redmine is unreachable, the row shows as not synced', function () {
    $redmine = new FakeRedmine;
    $redmine->unreachable = true;

    $this->tracker->track(999);

    expect($this->tracker->rows()->sole())
        ->toMatchArray(['issue_id' => 999, 'stage' => 'not_synced', 'subject' => null, 'url' => 'http://redmine.test/issues/999']);
});

test('rows report stage, days in the current status and the target', function () {
    RedmineIssue::factory()->create([
        'id' => 1, 'status' => '實作中', 'assignee_name' => '鈺文', 'created_on' => '2026-10-01', 'due_date' => '2026-11-01',
    ]);
    RedmineStatusChange::factory()->create(['issue_id' => 1, 'from_status' => '新建立', 'to_status' => '實作中', 'changed_at' => '2026-10-20 15:00']);
    RedmineStatusChange::factory()->create(['issue_id' => 1, 'from_status' => '實作中', 'to_status' => '新建立', 'changed_at' => '2026-10-10 15:00']);
    TrackedIssue::factory()->create(['issue_id' => 1]);

    expect($this->tracker->rows()->sole())->toMatchArray([
        'stage' => 'in_progress',
        'status_since' => '2026-10-20',
        'days_in_status' => 14,
        'is_stalled' => true,
        'target_date' => '2026-11-01',
        'target_source' => 'redmine',
        'days_left' => -2,
        'is_overdue' => true,
    ]);
});

test('without a status change the days count from creation, and the own target date wins', function () {
    RedmineIssue::factory()->create([
        'id' => 2, 'status' => RedmineIssue::STATUS_VERIFYING, 'assignee_name' => '文豪', 'created_on' => '2026-11-01', 'due_date' => '2026-11-04',
    ]);
    TrackedIssue::factory()->create(['issue_id' => 2, 'target_date' => '2026-11-10']);

    expect($this->tracker->rows()->sole())->toMatchArray([
        'stage' => 'awaiting_acceptance',
        'days_in_status' => 2,
        'is_stalled' => false,
        'target_date' => '2026-11-10',
        'target_source' => 'tracking',
        'days_left' => 7,
        'is_overdue' => false,
    ]);
});

test('closed issues stay listed after the open ones until tracking stops', function () {
    RedmineIssue::factory()->create(['id' => 10, 'is_closed' => true, 'status' => '完成', 'closed_on' => '2026-11-02 09:00']);
    RedmineIssue::factory()->create(['id' => 11, 'due_date' => '2026-11-30']);
    RedmineIssue::factory()->create(['id' => 12, 'due_date' => '2026-11-01']);
    RedmineIssue::factory()->create(['id' => 13]);
    TrackedIssue::factory()->create(['issue_id' => 10]);
    TrackedIssue::factory()->create(['issue_id' => 11]);
    TrackedIssue::factory()->create(['issue_id' => 12]);
    TrackedIssue::factory()->create(['issue_id' => 13]);
    TrackedIssue::factory()->stopped()->create();

    $rows = $this->tracker->rows();

    expect($rows->pluck('issue_id')->all())->toBe([12, 11, 13, 10])
        ->and($rows->last())->toMatchArray(['is_closed' => true, 'stage' => 'closed', 'closed_on' => '2026-11-02', 'days_left' => null, 'is_overdue' => false])
        ->and($this->tracker->summary($rows))->toBe(['tracked' => 4, 'open' => 3, 'closed' => 1, 'overdue' => 1, 'stalled' => 3, 'not_synced' => 0]);
});
