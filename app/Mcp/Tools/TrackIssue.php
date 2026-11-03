<?php

namespace App\Mcp\Tools;

use App\Domain\Delivery\IssueTracker;
use App\Models\TrackedIssue;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('track_issue')]
#[Description('Add a Redmine issue to 重點追蹤 (Kenneth follows it until it is closed), update its `notes` (why it matters) or `target_date`, or `stop` tracking it. Tracking an issue again resumes it. Only the fields you pass change. An issue not yet in the mirror is fetched from Redmine right away when reachable. Never deletes. Idempotent.')]
class TrackIssue extends WriteTool
{
    public function handle(Request $request, IssueTracker $tracker): Response
    {
        if ($denied = $this->forbidden($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'issue_id' => ['required', 'integer', 'min:1'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'target_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'stop' => ['sometimes', 'boolean'],
        ]);

        $issueId = (int) $validated['issue_id'];

        if ($validated['stop'] ?? false) {
            $tracked = TrackedIssue::query()->where('issue_id', $issueId)->first();

            if ($tracked === null) {
                return Response::error("Issue #{$issueId} is not tracked.");
            }

            $tracker->stop($tracked);

            return Response::json(['result' => 'stopped', 'issue_id' => $issueId]);
        }

        $existed = TrackedIssue::query()->where('issue_id', $issueId)->whereNull('stopped_at')->exists();
        $tracked = $tracker->track($issueId, $validated['notes'] ?? null, $validated['target_date'] ?? null, self::SOURCE);

        if (array_key_exists('target_date', $validated) && $validated['target_date'] === null) {
            $tracked->update(['target_date' => null]);
        }

        return Response::json([
            'result' => $existed ? 'updated' : 'tracking',
            'issue' => $tracker->present(collect([$tracked->refresh()->load('issue')]))->first(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'issue_id' => $schema->integer()->description('Redmine issue number.')->required(),
            'notes' => $schema->string()->nullable()->description('Why this issue matters.'),
            'target_date' => $schema->string()->format('date')->nullable()->description('YYYY-MM-DD the issue should be done by; null clears it (then the Redmine due date applies).'),
            'stop' => $schema->boolean()->description('true = stop tracking.'),
        ];
    }
}
