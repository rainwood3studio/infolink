<?php

namespace App\Domain\Infra\Health;

use App\Enums\FindingLevel;
use App\Enums\HealthStatus;
use App\Models\ServerHealthCheck;
use App\Models\SyncRun;
use App\Models\WafDailyStat;
use Carbon\CarbonImmutable;

/**
 * Builds the LINE text of the daily health digest (spec §5.6). It carries counts, subjects and finding titles only,
 * never metrics or log samples, because it goes to a group chat.
 */
class HealthDigest
{
    public const int MAX_BULLETS = 10;

    /**
     * @param  CarbonImmutable  $date  Taipei date of the check; WAF stats are collected for the previous day
     * @param  bool  $partialFailure  the day's check failed in part; adds a hint line before the detail link
     * @return string|null null when no server or ACL has a new (first-day) warning or critical finding; ongoing
     *                     findings alone never push, they are only listed when something new is pushed
     */
    public function build(CarbonImmutable $date, bool $partialFailure = false): ?string
    {
        $date = $date->setTimezone(config('app.timezone'))->startOfDay();
        ['servers' => $servers, 'acls' => $aclCount, 'items' => $items, 'abnormalServers' => $abnormalServers, 'abnormalAcls' => $abnormalAcls] = $this->gather($date);

        $isNew = fn (array $item): bool => (int) ($item[1]['streak_days'] ?? 1) <= 1;

        if (array_filter($items, $isNew) === []) {
            return null;
        }

        $isCritical = fn (array $item): bool => $item[1]['level'] === FindingLevel::Critical->value;

        $sections = [
            '🔴 新' => array_filter($items, fn (array $item): bool => $isNew($item) && $isCritical($item)),
            '🟡 新' => array_filter($items, fn (array $item): bool => $isNew($item) && ! $isCritical($item)),
            '⏳ 持續' => [
                ...array_filter($items, fn (array $item): bool => ! $isNew($item) && $isCritical($item)),
                ...array_filter($items, fn (array $item): bool => ! $isNew($item) && ! $isCritical($item)),
            ],
        ];

        $lines = [sprintf(
            '⚠️ 每日巡檢 %s：%d 台機器（%d 台異常）、%d 個 WAF（%d 個異常）',
            $date->format('n/j'), $servers, $abnormalServers, $aclCount, $abnormalAcls,
        ), ''];

        $budget = self::MAX_BULLETS;

        foreach ($sections as $heading => $section) {
            $shown = array_slice(array_values($section), 0, $budget);
            $budget -= count($shown);

            if ($shown === []) {
                continue;
            }

            $lines[] = $heading;

            foreach ($shown as [$subject, $finding]) {
                $streak = (int) ($finding['streak_days'] ?? 1);
                $lines[] = "• {$subject}｜{$finding['title']}".($streak > 1 ? "（持續 {$streak} 天）" : '');
            }
        }

        if (($rest = count($items) - self::MAX_BULLETS) > 0) {
            $lines[] = "• 另有 {$rest} 項";
        }

        $lines[] = '';

        if ($partialFailure) {
            $lines[] = '（部分巡檢失敗，詳見後台）';
        }

        $lines[] = '明細：'.rtrim((string) config('app.url'), '/').'/admin/health-checks';

        return implode("\n", $lines);
    }

    public function failureText(SyncRun $run): string
    {
        $error = (string) $run->error ?: '巡檢未完成（逾時或被中止）';

        return '❌ 今日巡檢失敗：'.mb_substr($error, 0, 300);
    }

    /**
     * Number of warning/critical findings behind {@see build()}, before the bullet cap.
     */
    public function countFindings(CarbonImmutable $date): int
    {
        return count($this->gather($date->setTimezone(config('app.timezone'))->startOfDay())['items']);
    }

    /**
     * @return array{servers: int, acls: int, items: array<int, array{0: string, 1: array<string, mixed>}>, abnormalServers: int, abnormalAcls: int}
     */
    private function gather(CarbonImmutable $date): array
    {
        $checks = ServerHealthCheck::query()
            ->latestPerServerOn($date)
            ->whereHas('server', fn ($query) => $query->where('is_active', true))
            ->with('server')
            ->get()
            ->reject(fn (ServerHealthCheck $check): bool => $check->status === HealthStatus::Stopped && $this->actionable($check->findings) === []);

        $acls = WafDailyStat::query()->whereDate('date', $date->subDay()->toDateString())->orderBy('web_acl')->get();

        $items = [];
        $abnormalServers = 0;
        $abnormalAcls = 0;

        foreach ($checks as $check) {
            $found = $this->actionable($check->findings);
            $abnormalServers += $found === [] ? 0 : 1;
            array_push($items, ...array_map(fn (array $finding): array => [$check->server->label(), $finding], $found));
        }

        foreach ($acls as $acl) {
            $found = $this->actionable($acl->findings);
            $abnormalAcls += $found === [] ? 0 : 1;
            array_push($items, ...array_map(fn (array $finding): array => [$acl->web_acl, $finding], $found));
        }

        return ['servers' => $checks->count(), 'acls' => $acls->count(), 'items' => $items, 'abnormalServers' => $abnormalServers, 'abnormalAcls' => $abnormalAcls];
    }

    /**
     * Warning and critical findings only; notices stay out of the digest.
     *
     * @param  array<int, array<string, mixed>>|null  $findings
     * @return array<int, array<string, mixed>>
     */
    private function actionable(?array $findings): array
    {
        return array_values(array_filter(
            $findings ?? [],
            fn (array $finding): bool => in_array($finding['level'], [FindingLevel::Warning->value, FindingLevel::Critical->value], true),
        ));
    }
}
