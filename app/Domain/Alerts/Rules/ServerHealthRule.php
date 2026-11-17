<?php

namespace App\Domain\Alerts\Rules;

use App\Domain\Alerts\Firing;
use App\Enums\InsightSeverity;
use App\Models\AlertRule;
use App\Models\Server;
use App\Models\ServerHealthCheck;
use App\Models\WafDailyStat;
use Carbon\CarbonImmutable;

/**
 * 每日巡檢異常: every `critical` finding of each active server's newest health check (at most 36 hours old) and of
 * each web ACL's newest daily stat (at most 2 days old) becomes an insight. Fingerprint `health:<subject_id>:<key>`
 * (subject_id is the instance id or `waf:<account>:<web_acl>`; keys may contain `:`); it auto-resolves once the next check no
 * longer reports the finding. Raw metric samples are never put in the body.
 *
 * Template variables: subject, subject_id, key, title.
 */
class ServerHealthRule extends BaseRule
{
    public static function label(): string
    {
        return '每日巡檢異常';
    }

    public function evaluate(AlertRule $rule, CarbonImmutable $now): array
    {
        $firings = [];

        $servers = Server::query()->where('is_active', true)->orderBy('id')->get();

        foreach ($servers as $server) {
            $check = $server->healthChecks()
                ->where('checked_at', '>=', $now->subHours(36))
                ->orderByDesc('checked_at')
                ->orderByDesc('id')
                ->first();

            if (! $check instanceof ServerHealthCheck) {
                continue;
            }

            foreach (self::critical($check->findings) as $finding) {
                $firings[] = $this->firing($server->label(), $server->instance_id, $server->account, '巡檢時間 '.$check->checked_at->format('Y-m-d H:i'), $finding);
            }
        }

        $stats = WafDailyStat::query()
            ->where('date', '>=', $now->startOfDay()->subDays(2))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get()
            ->unique(fn (WafDailyStat $stat): string => $stat->account.'|'.$stat->scope.'|'.$stat->region.'|'.$stat->web_acl);

        foreach ($stats as $stat) {
            foreach (self::critical($stat->findings) as $finding) {
                $firings[] = $this->firing($stat->web_acl, "waf:{$stat->account}:{$stat->web_acl}", $stat->account, '統計日期 '.$stat->date->format('Y-m-d'), $finding);
            }
        }

        return $firings;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $findings
     * @return list<array<string, mixed>>
     */
    protected static function critical(?array $findings): array
    {
        return array_values(array_filter($findings ?? [], fn (array $finding): bool => ($finding['level'] ?? null) === 'critical'));
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    protected function firing(string $subject, string $subjectId, ?string $account, string $when, array $finding): Firing
    {
        $baseline = $finding['baseline'] ?? null;

        return new Firing(
            vars: [
                'subject' => $subject,
                'subject_id' => $subjectId,
                'key' => (string) $finding['key'],
                'title' => (string) $finding['title'],
            ],
            body: implode("\n", [
                "- 對象：{$subject}（`{$subjectId}`，{$account}）",
                "- {$when}",
                '- 數值：**'.self::format($finding['value'] ?? null).'**，基準 '.($baseline === null ? '資料不足' : self::format($baseline))
                    .(($finding['streak_days'] ?? 0) > 1 ? "，連續 {$finding['streak_days']} 天" : ''),
                '',
                '明細：後台「維運 → 每日巡檢」',
            ]),
            evidence: [
                'subject_id' => $subjectId,
                'key' => $finding['key'],
                'value' => $finding['value'] ?? null,
                'baseline' => $baseline,
            ],
            severity: InsightSeverity::Critical,
        );
    }

    protected static function format(mixed $value): string
    {
        return is_numeric($value) ? self::number($value) : (string) ($value ?? '—');
    }
}
