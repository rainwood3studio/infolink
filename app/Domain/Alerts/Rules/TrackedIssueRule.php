<?php

namespace App\Domain\Alerts\Rules;

use App\Domain\Alerts\Firing;
use App\Domain\Delivery\IssueTracker;
use App\Enums\InsightKind;
use App\Models\AlertRule;
use App\Models\TrackedIssue;
use Carbon\CarbonImmutable;

/**
 * 重點追蹤議題: for every actively tracked Redmine issue
 * - closed → `tracked-issue-done:<issue id>` (「已完成」, stays open until tracking is stopped, then auto-resolves);
 * - open and past its target date (own, else Redmine's due date) → `tracked-issue:<issue id>` (逾期);
 * - open and in the same status for `threshold` days or more (default 7) → `tracked-issue:<issue id>` (卡住).
 *
 * Overdue wins over stalled (one risk insight per issue; its title follows the current reason). Stopping tracking
 * resolves both. Template variables: id, subject, title, reason, status, assignee, days.
 */
class TrackedIssueRule extends BaseRule
{
    public static function label(): string
    {
        return '重點追蹤議題';
    }

    public function evaluate(AlertRule $rule, CarbonImmutable $now): array
    {
        $tracker = app(IssueTracker::class);
        $minimumDays = (int) $this->threshold($rule, IssueTracker::STALLED_DAYS);

        $tracked = TrackedIssue::query()->active()->with('issue')->orderBy('issue_id')->get();

        return $tracker->present($tracked, $now)
            ->map(fn (array $row): ?Firing => $this->firing($rule, $row, $minimumDays))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public function ownedFingerprints(AlertRule $rule): array
    {
        return ['tracked-issue:*', 'tracked-issue-done:*'];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function firing(AlertRule $rule, array $row, int $minimumDays): ?Firing
    {
        if ($row['stage'] === 'not_synced') {
            return null;
        }

        $label = "#{$row['issue_id']} {$row['subject']}";

        if ($row['is_closed']) {
            return $this->make($row, "{$label} 已完成", '已完成', [
                "- 議題：[{$label}]({$row['url']})（{$row['project']}）",
                "- 狀態：{$row['status']}（{$row['closed_on']} 關閉）",
                '',
                '**建議**：確認結果沒問題後，在「重點追蹤」按停止追蹤，這則會自動解除。',
            ], "tracked-issue-done:{$row['issue_id']}", InsightKind::Observation);
        }

        if ($row['is_overdue']) {
            $days = abs($row['days_left']);
            $from = $row['target_source'] === 'redmine' ? 'Redmine 預計完成日' : '期望完成日';

            return $this->make($row, "{$label} 已逾期 {$days} 天", "逾期 {$days} 天", [
                "- 議題：[{$label}]({$row['url']})（{$row['project']}）",
                "- {$from}：{$row['target_date']}，**已逾期 {$days} 天**",
                ...$this->statusLines($row),
                '',
                '**建議**：問負責人卡在哪裡、重新約定完成日；若已不需要，關閉議題或停止追蹤。',
            ], "tracked-issue:{$row['issue_id']}", days: $days);
        }

        if ($row['days_in_status'] !== null && self::breaches($rule->operator ?? '>=', $row['days_in_status'], $minimumDays)) {
            $days = $row['days_in_status'];

            return $this->make($row, "{$label} 停在「{$row['status']}」{$days} 天", "停在「{$row['status']}」{$days} 天", [
                "- 議題：[{$label}]({$row['url']})（{$row['project']}）",
                ...$this->statusLines($row),
                $row['target_date'] === null ? '- 期望完成日：未設定' : "- 期望完成日：{$row['target_date']}（剩 {$row['days_left']} 天）",
                '',
                '**建議**：'.match ($row['stage']) {
                    'awaiting_acceptance' => '在等文豪驗收，請他排進驗收順序。',
                    'off_flow' => '驗證中卻沒有指派給文豪，請負責人轉給文豪驗收。',
                    'unassigned' => '沒有人負責，請先指派。',
                    default => "問 {$row['assignee']} 目前進度與預計完成時間。",
                },
            ], "tracked-issue:{$row['issue_id']}", days: $days);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function statusLines(array $row): array
    {
        return [
            sprintf('- 狀態：%s（%s，自 %s 起 %d 天）', $row['status'], IssueTracker::stageLabel($row['stage']), $row['status_since'], $row['days_in_status']),
            '- 被分派者：'.($row['assignee'] ?? '未指派'),
            ...(filled($row['notes']) ? ["- 追蹤原因：{$row['notes']}"] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $lines
     */
    private function make(array $row, string $title, string $reason, array $lines, string $fingerprint, InsightKind $kind = InsightKind::Risk, int $days = 0): Firing
    {
        return new Firing(
            vars: [
                'id' => $row['issue_id'],
                'subject' => (string) $row['subject'],
                'title' => $title,
                'reason' => $reason,
                'status' => (string) $row['status'],
                'assignee' => (string) ($row['assignee'] ?? '未指派'),
                'days' => $days,
            ],
            body: implode("\n", $lines),
            evidence: [
                'issue_id' => $row['issue_id'],
                'status' => $row['status'],
                'stage' => $row['stage'],
                'assignee' => $row['assignee'],
                'status_since' => $row['status_since'],
                'days_in_status' => $row['days_in_status'],
                'target_date' => $row['target_date'],
                'target_source' => $row['target_source'],
                'closed_on' => $row['closed_on'],
            ],
            kind: $kind,
            fingerprint: $fingerprint,
            title: $title,
        );
    }
}
