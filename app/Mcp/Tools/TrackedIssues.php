<?php

namespace App\Mcp\Tools;

use App\Domain\Delivery\IssueTracker;
use App\Enums\SyncJob;
use App\Mcp\Tools\Concerns\PresentsRecords;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('tracked_issues')]
#[Description(<<<'TEXT'
重點追蹤: the Redmine issues Kenneth follows until they are done. Done = closed in Redmine; a closed issue stays on the list (`is_closed` true) until he stops tracking it. Read from the app's Redmine mirror (see `sync` for freshness).
- `summary`: `tracked`, `open`, `closed` (done, waiting for him to stop tracking), `overdue`, `stalled` (open and in the same status for 7+ days), `not_synced` (tracked but not mirrored yet).
- `issues` (open first: overdue, nearest target, longest in status; then closed, latest first): `issue_id`, `url`, `subject`, `project`, `status`, `stage` (closed / awaiting_acceptance = 驗證中 with the acceptor / off_flow = 驗證中 with someone else / in_progress / unassigned / not_synced), `assignee`, `status_since` + `days_in_status` (since the last observed change into the current status, else since creation), `target_date` with `target_source` (tracking = his own date, redmine = the issue's due date), `days_left` (negative = overdue), `is_overdue`, `is_stalled`, `closed_on`, `notes` (why he tracks it).
Use track_issue to add or stop tracking.
TEXT)]
class TrackedIssues extends ReadTool
{
    use PresentsRecords;

    public function handle(Request $request, IssueTracker $tracker): Response
    {
        if ($denied = $this->forbidden($request)) {
            return $denied;
        }

        $rows = $tracker->rows();

        return Response::json([
            'generated_at' => now()->toIso8601String(),
            'sync' => [SyncJob::RedmineIssues->value => static::presentSyncJob(SyncJob::RedmineIssues)],
            'summary' => $tracker->summary($rows),
            'issues' => $rows->map(fn (array $row): array => array_diff_key($row, ['tracked_id' => true, 'project_identifier' => true]))->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
