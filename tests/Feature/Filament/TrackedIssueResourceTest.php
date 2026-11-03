<?php

use App\Filament\Resources\RedmineIssues\Pages\ListRedmineIssues;
use App\Filament\Resources\TrackedIssues\Pages\ListTrackedIssues;
use App\Models\RedmineIssue;
use App\Models\TrackedIssue;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    config(['services.redmine.url' => 'http://redmine.test']);
});

test('lists active tracked issues, closed ones included, and stopped ones on their own tab', function () {
    $open = TrackedIssue::factory()->create(['issue_id' => RedmineIssue::factory()->create(['subject' => '還在做'])]);
    $closed = TrackedIssue::factory()->create(['issue_id' => RedmineIssue::factory()->create(['is_closed' => true, 'status' => '完成'])]);
    $stopped = TrackedIssue::factory()->stopped()->create();

    Livewire::test(ListTrackedIssues::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$open, $closed])
        ->assertCanNotSeeTableRecords([$stopped])
        ->assertSee(['還在做', '已完成'])
        ->set('activeTab', 'stopped')
        ->assertCanSeeTableRecords([$stopped])
        ->assertCanNotSeeTableRecords([$open, $closed]);
});

test('adds several issues by number', function () {
    RedmineIssue::factory()->create(['id' => 1234]);
    RedmineIssue::factory()->create(['id' => 1235]);

    Livewire::test(ListTrackedIssues::class)
        ->callAction('track', ['issues' => '#1234, #1235', 'notes' => '月底前要上線', 'target_date' => '2026-11-30'])
        ->assertHasNoActionErrors();

    expect(TrackedIssue::orderBy('issue_id')->pluck('issue_id')->all())->toBe([1234, 1235])
        ->and(TrackedIssue::where('issue_id', 1235)->sole())->notes->toBe('月底前要上線');
});

test('rejects input without an issue number', function () {
    Livewire::test(ListTrackedIssues::class)
        ->callAction('track', ['issues' => 'abc'])
        ->assertHasActionErrors(['issues']);
});

test('stops and resumes tracking without deleting', function () {
    $tracked = TrackedIssue::factory()->create();

    Livewire::test(ListTrackedIssues::class)
        ->callAction(TestAction::make('stop')->table($tracked));

    expect($tracked->refresh()->isActive())->toBeFalse();

    Livewire::test(ListTrackedIssues::class)
        ->set('activeTab', 'stopped')
        ->callAction(TestAction::make('resume')->table($tracked));

    expect($tracked->refresh()->isActive())->toBeTrue()->and(TrackedIssue::count())->toBe(1);
});

test('the issue mirror tracks one issue or a selection', function () {
    [$a, $b, $c] = RedmineIssue::factory()->count(3)->create();

    Livewire::test(ListRedmineIssues::class)
        ->callAction(TestAction::make('trackIssue')->table($a), ['notes' => '重要'])
        ->assertActionHidden(TestAction::make('trackIssue')->table($a))
        ->selectTableRecords([$b->id, $c->id])
        ->callAction(TestAction::make('trackIssues')->table()->bulk());

    expect(TrackedIssue::orderBy('issue_id')->pluck('issue_id')->sort()->values()->all())
        ->toBe(collect([$a->id, $b->id, $c->id])->sort()->values()->all());
});
