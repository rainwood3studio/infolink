<?php

namespace App\Domain\Infra\Health;

use App\Enums\FindingLevel;
use App\Enums\HealthStatus;
use App\Models\ServerHealthCheck;
use App\Models\WafDailyStat;
use Carbon\CarbonImmutable;

/**
 * Read model of the 每日巡檢 page: one row per active server (newest check of the Taipei day) and per WAF ACL.
 * WAF rows are stored for the day before the check date, so page date D shows ACL rows dated D-1 (see HealthDigest).
 */
class HealthCheckReport
{
    /** Count columns of the server table: column key => finding key that colours it. */
    public const array COLUMNS = ['journal', 'oom', 'ssh_fail', 'nginx_5xx', 'docker_dies', 'failed_units'];

    private const int BASELINE_RUNS = 7;

    private const int SERIES_DAYS = 7;

    /**
     * @return array{servers: list<array<string, mixed>>, wafs: list<array<string, mixed>>, summary: array{servers: int, abnormal: int, unreachable: int, wafs: int, waf_abnormal: int}}
     */
    public function forDate(CarbonImmutable $date): array
    {
        $date = $date->setTimezone(config('app.timezone'))->startOfDay();

        $servers = $this->servers($date);
        $wafs = $this->wafs($date->subDay());

        $isAbnormal = fn (array $row): bool => in_array($row['status'], [HealthStatus::Warning, HealthStatus::Critical], true);

        return [
            'servers' => $servers,
            'wafs' => $wafs,
            'summary' => [
                // Long-stopped machines (Stopped without an actionable finding) are listed but not counted, as in the digest.
                'servers' => count(array_filter($servers, fn (array $row): bool => $row['status'] !== HealthStatus::Stopped
                    || array_filter($row['findings'], fn (array $f): bool => in_array($f['level'], [FindingLevel::Warning->value, FindingLevel::Critical->value], true)) !== [])),
                'abnormal' => count(array_filter($servers, $isAbnormal)),
                'unreachable' => count(array_filter($servers, fn (array $row): bool => $row['status'] === HealthStatus::Unreachable)),
                'wafs' => count($wafs),
                'waf_abnormal' => count(array_filter($wafs, $isAbnormal)),
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function servers(CarbonImmutable $date): array
    {
        $checks = ServerHealthCheck::query()
            ->latestPerServerOn($date)
            ->whereHas('server', fn ($query) => $query->where('is_active', true))
            ->with('server')
            ->get();

        $history = ServerHealthCheck::query()
            ->whereIn('server_id', $checks->pluck('server_id'))
            ->where('checked_at', '<', $date)
            ->where('checked_at', '>=', $date->subDays(self::BASELINE_RUNS * 2))
            ->orderByDesc('id')
            ->get()
            ->groupBy('server_id');

        return $checks
            ->map(function (ServerHealthCheck $check) use ($history): array {
                $past = ($history[$check->server_id] ?? collect())
                    ->map(fn (ServerHealthCheck $past): ?array => $past->metrics ? self::counts($past->metrics) : null)
                    ->filter()
                    ->take(self::BASELINE_RUNS)
                    ->values();

                $findings = $check->findings ?? [];

                return [
                    'label' => $check->server->label(),
                    'instance_id' => $check->server->instance_id,
                    'account' => $check->server->account,
                    'status' => $check->status,
                    'error' => $check->error,
                    'counts' => $check->metrics ? self::counts($check->metrics) : array_fill_keys(self::COLUMNS, null),
                    'means' => collect(self::COLUMNS)->mapWithKeys(fn (string $key): array => [
                        $key => ($values = $past->pluck($key)->filter(fn ($v) => $v !== null))->isEmpty() ? null : round($values->avg(), 1),
                    ])->all(),
                    'levels' => collect($findings)->mapWithKeys(fn (array $f): array => [$f['key'] => $f['level']])->all(),
                    'findings' => $findings,
                    'samples' => self::samples($check->metrics ?? []),
                ];
            })
            ->sort(fn (array $a, array $b): int => [self::rank($a['status']), $a['label']] <=> [self::rank($b['status']), $b['label']])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function wafs(CarbonImmutable $day): array
    {
        $stats = WafDailyStat::query()
            ->whereDate('date', '>=', $day->subDays(self::SERIES_DAYS - 1)->toDateString())
            ->whereDate('date', '<=', $day->toDateString())
            ->get();

        return $stats
            ->filter(fn (WafDailyStat $stat): bool => $stat->date->toDateString() === $day->toDateString())
            ->map(function (WafDailyStat $stat) use ($stats, $day): array {
                $mine = $stats->where('account', $stat->account)->where('web_acl', $stat->web_acl)
                    ->mapWithKeys(fn (WafDailyStat $s): array => [$s->date->toDateString() => $s->blocked]);

                $series = [];
                for ($i = self::SERIES_DAYS - 1; $i >= 0; $i--) {
                    $key = $day->subDays($i)->toDateString();
                    $series[$key] = $mine[$key] ?? null;
                }

                return [
                    'name' => $stat->web_acl,
                    'account' => $stat->account,
                    'scope' => $stat->scope,
                    'status' => $stat->status,
                    'allowed' => $stat->allowed,
                    'blocked' => $stat->blocked,
                    'series' => $series,
                    'rules' => $stat->rules ?? [],
                    'top' => $stat->top,
                    'findings' => $stat->findings ?? [],
                ];
            })
            ->sort(fn (array $a, array $b): int => [self::rank($a['status']), $a['name']] <=> [self::rank($b['status']), $b['name']])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array<string, int|null>
     */
    public static function counts(array $metrics): array
    {
        return [
            'journal' => data_get($metrics, 'journal_err.count'),
            'oom' => data_get($metrics, 'oom.count'),
            'ssh_fail' => data_get($metrics, 'ssh_fail.count'),
            'nginx_5xx' => data_get($metrics, 'nginx_5xx.count'),
            'docker_dies' => is_array($metrics['docker'] ?? null) ? array_sum(array_column($metrics['docker'], 'dies')) : null,
            'failed_units' => is_array($metrics['failed_units'] ?? null) ? count($metrics['failed_units']) : null,
        ];
    }

    /**
     * Redacted samples as stored by the parser, grouped under a heading for display.
     *
     * @param  array<string, mixed>  $metrics
     * @return array<string, list<string>>
     */
    private static function samples(array $metrics): array
    {
        $samples = [
            'journal 錯誤' => array_map(fn (array $row): string => "{$row['n']}× {$row['msg']}", data_get($metrics, 'journal_err.top', [])),
            'kernel 錯誤' => data_get($metrics, 'kernel_err.samples', []),
            'SSH 失敗來源' => array_map(fn (array $row): string => "{$row['ip']} ×{$row['n']}", data_get($metrics, 'ssh_fail.top_ips', [])),
            'nginx 5xx URI' => array_map(fn (array $row): string => "{$row['n']}× {$row['uri']}", data_get($metrics, 'nginx_5xx.top_uris', [])),
            'failed 服務' => $metrics['failed_units'] ?? [],
        ];

        return array_filter(array_map(fn ($rows): array => array_values((array) $rows), $samples));
    }

    private static function rank(HealthStatus $status): int
    {
        return match ($status) {
            HealthStatus::Critical => 0,
            HealthStatus::Warning => 1,
            HealthStatus::Unreachable => 2,
            HealthStatus::Ok => 3,
            default => 4,
        };
    }

    public static function levelColor(?string $level): ?string
    {
        return match ($level) {
            FindingLevel::Critical->value => 'danger',
            FindingLevel::Warning->value => 'warning',
            default => null,
        };
    }
}
