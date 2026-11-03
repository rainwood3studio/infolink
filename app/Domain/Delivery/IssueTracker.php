<?php

namespace App\Domain\Delivery;

use App\Enums\Source;
use App\Models\RedmineIssue;
use App\Models\RedmineStatusChange;
use App\Models\TrackedIssue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * 重點追蹤: Redmine issues Kenneth follows until they are closed. Done means closed in Redmine; a closed issue
 * stays listed until tracking is stopped. Reads come from the Redmine mirror (hourly sync).
 *
 * Stage (who the issue waits on): `closed`, `awaiting_acceptance` (驗證中 with the acceptor), `off_flow`
 * (驗證中 with someone else or nobody), `in_progress` (assigned), `unassigned`, or `not_synced` (not mirrored yet).
 */
class IssueTracker
{
    /** An open tracked issue whose status has not changed for this many days is flagged as stalled. */
    public const int STALLED_DAYS = 7;

    public function __construct(private readonly RedmineSync $sync) {}

    /**
     * Start (or resume) tracking an issue. Fields passed as null are left as they are on an existing row; an issue
     * that is not mirrored yet is fetched from Redmine right away (best effort — the hourly sync catches up otherwise).
     */
    public function track(int $issueId, ?string $notes = null, ?string $targetDate = null, Source $source = Source::Manual): TrackedIssue
    {
        $tracked = TrackedIssue::query()->firstOrNew(['issue_id' => $issueId]);

        if (! $tracked->exists) {
            $tracked->source = $source;
        }

        $tracked->stopped_at = null;

        if ($notes !== null) {
            $tracked->notes = $notes;
        }

        if ($targetDate !== null) {
            $tracked->target_date = $targetDate;
        }

        $tracked->save();

        if (! RedmineIssue::withTrashed()->whereKey($issueId)->exists()) {
            $this->sync->syncIssue($issueId);
        }

        return $tracked;
    }

    public function stop(TrackedIssue $tracked): void
    {
        if ($tracked->isActive()) {
            $tracked->update(['stopped_at' => now()]);
        }
    }

    /**
     * Active tracked issues as rows: open ones first (overdue, then nearest target, then longest in their status),
     * closed ones after (most recently closed first).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(?CarbonImmutable $now = null): Collection
    {
        $now ??= CarbonImmutable::now();

        $tracked = TrackedIssue::query()->active()->with('issue')->get();

        return $this->present($tracked, $now)
            ->sortBy([
                fn (array $a, array $b): int => $a['is_closed'] <=> $b['is_closed'],
                fn (array $a, array $b): int => $a['is_closed']
                    ? strcmp((string) $b['closed_on'], (string) $a['closed_on'])
                    : [! $a['is_overdue'], $a['days_left'] ?? PHP_INT_MAX, -($a['days_in_status'] ?? 0)]
                        <=> [! $b['is_overdue'], $b['days_left'] ?? PHP_INT_MAX, -($b['days_in_status'] ?? 0)],
            ])
            ->values();
    }

    /**
     * @return array{tracked: int, open: int, closed: int, overdue: int, stalled: int, not_synced: int}
     */
    public function summary(?Collection $rows = null): array
    {
        $rows ??= $this->rows();

        return [
            'tracked' => $rows->count(),
            'open' => $rows->where('is_closed', false)->count(),
            'closed' => $rows->where('is_closed', true)->count(),
            'overdue' => $rows->where('is_overdue', true)->count(),
            'stalled' => $rows->where('is_stalled', true)->count(),
            'not_synced' => $rows->where('stage', 'not_synced')->count(),
        ];
    }

    /**
     * @param  Collection<int, TrackedIssue>  $tracked
     * @return Collection<int, array<string, mixed>>
     */
    public function present(Collection $tracked, ?CarbonImmutable $now = null): Collection
    {
        $now ??= CarbonImmutable::now();
        $statusSince = $this->statusSince($tracked);

        return $tracked->map(fn (TrackedIssue $row): array => $this->row($row, $statusSince[$row->issue_id] ?? null, $now));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(TrackedIssue $tracked, ?CarbonImmutable $statusSince, CarbonImmutable $now): array
    {
        $issue = $tracked->issue;
        $today = $now->startOfDay();
        $url = rtrim((string) config('services.redmine.url'), '/').'/issues/'.$tracked->issue_id;

        $target = $tracked->target_date ?? $issue?->due_date;
        $targetSource = match (true) {
            $tracked->target_date !== null => 'tracking',
            $issue?->due_date !== null => 'redmine',
            default => null,
        };

        $isClosed = (bool) $issue?->is_closed;
        $since = $issue === null ? null : ($statusSince ?? CarbonImmutable::instance($issue->created_on));
        $daysInStatus = $since === null ? null : (int) $since->startOfDay()->diffInDays($today);
        $daysLeft = $target === null ? null : (int) $today->diffInDays(CarbonImmutable::instance($target)->startOfDay(), false);

        return [
            'tracked_id' => $tracked->id,
            'issue_id' => $tracked->issue_id,
            'url' => $url,
            'subject' => $issue?->subject,
            'project' => $issue?->project_name,
            'project_identifier' => $issue?->project_identifier,
            'status' => $issue?->status,
            'is_closed' => $isClosed,
            'stage' => self::stage($issue),
            'assignee' => $issue?->assignee_name,
            'status_since' => $since?->toDateString(),
            'days_in_status' => $daysInStatus,
            'last_updated_on' => $issue?->updated_on?->toDateString(),
            'target_date' => $target?->toDateString(),
            'target_source' => $targetSource,
            'days_left' => $isClosed ? null : $daysLeft,
            'is_overdue' => ! $isClosed && $daysLeft !== null && $daysLeft < 0,
            'is_stalled' => ! $isClosed && $daysInStatus !== null && $daysInStatus >= self::STALLED_DAYS,
            'closed_on' => $isClosed ? ($issue->closed_on ?? $issue->updated_on)?->toDateString() : null,
            'notes' => $tracked->notes,
            'tracked_since' => $tracked->created_at?->toDateString(),
        ];
    }

    public static function stage(?RedmineIssue $issue): string
    {
        return match (true) {
            $issue === null => 'not_synced',
            $issue->is_closed => 'closed',
            $issue->status === RedmineIssue::STATUS_VERIFYING => RedmineIssue::isAcceptor($issue->assignee_name) ? 'awaiting_acceptance' : 'off_flow',
            $issue->assignee_name === null => 'unassigned',
            default => 'in_progress',
        };
    }

    public static function stageLabel(string $stage): string
    {
        return match ($stage) {
            'not_synced' => '尚未同步',
            'closed' => '已完成',
            'awaiting_acceptance' => '等待驗收',
            'off_flow' => '驗證中（流程外）',
            'unassigned' => '未指派',
            default => '處理中',
        };
    }

    /**
     * When each issue entered its current status: the latest observed change into that status. Issues without one
     * (never changed since the mirror started) count from their creation date.
     *
     * @param  Collection<int, TrackedIssue>  $tracked
     * @return array<int, CarbonImmutable>
     */
    private function statusSince(Collection $tracked): array
    {
        $current = $tracked->filter(fn (TrackedIssue $row): bool => $row->issue !== null)
            ->mapWithKeys(fn (TrackedIssue $row): array => [$row->issue_id => $row->issue->status]);

        if ($current->isEmpty()) {
            return [];
        }

        return RedmineStatusChange::query()
            ->whereIn('issue_id', $current->keys())
            ->orderByDesc('changed_at')
            ->get(['issue_id', 'to_status', 'changed_at'])
            ->filter(fn (RedmineStatusChange $change): bool => $change->to_status === $current[$change->issue_id])
            ->unique('issue_id')
            ->mapWithKeys(fn (RedmineStatusChange $change): array => [$change->issue_id => CarbonImmutable::instance($change->changed_at)])
            ->all();
    }
}
