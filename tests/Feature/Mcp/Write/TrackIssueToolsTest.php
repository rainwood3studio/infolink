<?php

use App\Enums\Source;
use App\Mcp\Servers\InfolinkServer;
use App\Mcp\Tools\TrackedIssues;
use App\Mcp\Tools\TrackIssue;
use App\Models\RedmineIssue;
use App\Models\TrackedIssue;

beforeEach(function () {
    config(['services.redmine.url' => 'http://redmine.test']);
});

test('track_issue tracks, updates and stops an issue', function () {
    RedmineIssue::factory()->create(['id' => 1234, 'subject' => '金流退款']);

    InfolinkServer::actingAs(mcpUser(['write']))
        ->tool(TrackIssue::class, ['issue_id' => 1234, 'notes' => '客戶在等', 'target_date' => '2026-11-20'])
        ->assertOk()
        ->assertSee(['"result":"tracking"', '"subject":"金流退款"', '"target_source":"tracking"']);

    InfolinkServer::actingAs(mcpUser(['write']))
        ->tool(TrackIssue::class, ['issue_id' => 1234, 'target_date' => null])
        ->assertOk()
        ->assertSee('"result":"updated"');

    expect(TrackedIssue::sole())->source->toBe(Source::Claude)->notes->toBe('客戶在等')->target_date->toBeNull();

    InfolinkServer::actingAs(mcpUser(['write']))
        ->tool(TrackIssue::class, ['issue_id' => 1234, 'stop' => true])
        ->assertOk()
        ->assertSee('"result":"stopped"');

    expect(TrackedIssue::sole()->isActive())->toBeFalse();
});

test('track_issue refuses to stop an issue that is not tracked', function () {
    InfolinkServer::actingAs(mcpUser(['write']))
        ->tool(TrackIssue::class, ['issue_id' => 1, 'stop' => true])
        ->assertHasErrors(['not tracked']);
});

test('tracked_issues lists active tracked issues with a summary', function () {
    RedmineIssue::factory()->create(['id' => 1, 'is_closed' => true, 'status' => '完成']);
    TrackedIssue::factory()->create(['issue_id' => 1]);
    TrackedIssue::factory()->stopped()->create();

    InfolinkServer::actingAs(mcpUser(['read']))
        ->tool(TrackedIssues::class)
        ->assertOk()
        ->assertSee(['"tracked":1', '"closed":1', '"issue_id":1', '"stage":"closed"']);
});
