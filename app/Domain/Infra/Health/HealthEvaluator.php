<?php

namespace App\Domain\Infra\Health;

use App\Enums\FindingLevel;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Judges one health check's metrics against recent history and hard rules.
 * Pure logic: reads thresholds from config('infolink.health'), touches no I/O.
 */
class HealthEvaluator
{
    /** @var array<string, string> */
    private const LABELS = [
        'journal' => 'journal 錯誤',
        'kernel' => 'kernel 錯誤',
        'ssh_fail' => 'SSH 登入失敗',
        'nginx_5xx' => 'nginx 5xx',
        'docker_dies' => '容器重啟',
        'waf_blocked' => 'WAF 封鎖',
    ];

    /**
     * @param  array<string, mixed>  $metrics
     * @param  list<array<string, mixed>>  $history
     * @param  list<array<string, mixed>|Finding>  $previousFindings
     * @return list<Finding>
     */
    public function evaluateServer(array $metrics, array $history, array $previousFindings): array
    {
        $findings = [];
        $kernelCount = data_get($metrics, 'kernel_err.count');

        $counts = [
            'journal' => fn (array $m) => data_get($m, 'journal_err.count'),
            'ssh_fail' => fn (array $m) => data_get($m, 'ssh_fail.count'),
            'nginx_5xx' => fn (array $m) => data_get($m, 'nginx_5xx.count'),
            'docker_dies' => fn (array $m) => is_array($m['docker'] ?? null)
                ? array_sum(array_column($m['docker'], 'dies'))
                : null,
        ];
        if ($kernelCount !== null && $kernelCount < 1) {
            $counts['kernel'] = fn (array $m) => data_get($m, 'kernel_err.count');
        }

        foreach ($counts as $key => $read) {
            $value = $read($metrics);
            if ($value === null) {
                continue;
            }
            $past = array_values(array_filter(array_map($read, $history), fn ($v) => $v !== null));
            if ($f = $this->baselineFinding($key, (float) $value, $past)) {
                $findings[] = $f;
            }
        }

        $oom = (int) data_get($metrics, 'oom.count', 0);
        if ($oom >= 1) {
            $level = $oom >= (int) config('infolink.health.oom_critical') ? FindingLevel::Critical : FindingLevel::Warning;
            $procs = implode(',', data_get($metrics, 'oom.procs', []));
            $findings[] = new Finding('oom', $level, "OOM kill {$oom} 次（{$procs}）", (float) $oom);
        }

        if ($kernelCount !== null && $kernelCount >= 1) {
            $findings[] = new Finding('kernel_io', FindingLevel::Critical, "kernel 錯誤 {$kernelCount} 次", (float) $kernelCount);
        }

        $allowlist = (array) config('infolink.health.ssh_allowlist');
        foreach ($metrics['ssh_login'] ?? [] as $login) {
            if (! IpUtils::checkIp($login['ip'], $allowlist)) {
                $findings[] = new Finding("ssh_login:{$login['ip']}", FindingLevel::Critical, "非白名單 IP 登入 {$login['user']} ← {$login['ip']}");
            }
        }

        $maxDies = (int) config('infolink.health.docker_dies');
        foreach ($metrics['docker'] ?? [] as $c) {
            $dies = (int) ($c['dies'] ?? 0);
            $desc = match (true) {
                $c['state'] === 'restarting' => 'restarting',
                ($c['health'] ?? null) === 'unhealthy' => 'unhealthy',
                $dies >= $maxDies => "重啟 {$dies} 次",
                default => null,
            };
            if ($desc !== null) {
                $findings[] = new Finding("container:{$c['name']}", FindingLevel::Warning, "容器 {$c['name']} {$desc}", (float) $dies);
            }
        }

        $failedUnits = array_values(array_diff($metrics['failed_units'] ?? [], config('infolink.health.ignored_units', [])));

        if ($failedUnits !== []) {
            $findings[] = new Finding('failed_units', FindingLevel::Warning, 'failed 服務：'.implode(',', $failedUnits), (float) count($failedUnits));
        }

        $reboot = $metrics['reboot_required'] ?? null;
        if (($reboot['required'] ?? false) && ($reboot['since_days'] ?? null) !== null
            && $reboot['since_days'] >= config('infolink.health.reboot_notice_days')) {
            $findings[] = new Finding('reboot', FindingLevel::Notice, "待重開機 {$reboot['since_days']} 天", (float) $reboot['since_days']);
        }

        $snap = $metrics['snapshot'] ?? null;
        if ($snap !== null) {
            $mem = (float) ($snap['mem_pct'] ?? 0);
            $swap = (float) ($snap['swap_pct'] ?? 0);
            if (max($mem, $swap) >= config('infolink.health.memory_pct')) {
                $findings[] = new Finding('memory', FindingLevel::Warning, '記憶體 '.$this->num($mem).'% / swap '.$this->num($swap).'%', max($mem, $swap));
            }
        }

        return $this->finalize($findings, $previousFindings);
    }

    /**
     * @param  array{allowed: ?int, blocked: ?int}  $today
     * @param  list<array{allowed: ?int, blocked: ?int}>  $history
     * @param  list<array<string, mixed>|Finding>  $previousFindings
     * @return list<Finding>
     */
    public function evaluateWaf(array $today, array $history, array $previousFindings): array
    {
        $findings = [];
        $cfg = config('infolink.health');

        $blocked = $today['blocked'] ?? null;
        if ($blocked !== null) {
            $past = $this->usable($history, 'blocked');
            if ($f = $this->baselineFinding('waf_blocked', (float) $blocked, $past)) {
                $findings[] = $f;
            }
        }

        $allowed = $today['allowed'] ?? null;
        $past = $this->usable($history, 'allowed');
        if ($allowed !== null && count($past) >= $cfg['baseline_min']) {
            $mean = array_sum($past) / count($past);
            if ($mean >= 100) {
                $ratio = $this->num($allowed / $mean, 1);
                if ($allowed >= $cfg['multiplier'] * $mean) {
                    $findings[] = new Finding('allowed_spike', FindingLevel::Warning, "WAF 放行 {$allowed}（平時 ".round($mean)."，{$ratio}×）", (float) $allowed, $mean);
                } elseif ($allowed < $cfg['waf_allowed_drop'] * $mean) {
                    $findings[] = new Finding('allowed_drop', FindingLevel::Warning, "WAF 放行 {$allowed}（平時 ".round($mean)."，{$ratio}×）", (float) $allowed, $mean);
                }
            }
        }

        return $this->finalize($findings, $previousFindings);
    }

    /**
     * @param  list<int|float>  $past
     */
    private function baselineFinding(string $key, float $value, array $past): ?Finding
    {
        $cfg = config('infolink.health');
        $past = array_slice($past, 0, $cfg['baseline_runs']);
        if (count($past) < $cfg['baseline_min']) {
            return null;
        }

        $mean = array_sum($past) / count($past);
        $floor = (float) $cfg['floors'][$key];
        $level = match (true) {
            // Critical needs 3x the floor too, so a tiny baseline cannot turn a barely-above-floor day critical.
            $value >= max($cfg['critical_multiplier'] * $mean, 3 * $floor) => FindingLevel::Critical,
            $value >= max($cfg['multiplier'] * $mean, $floor) => FindingLevel::Warning,
            default => null,
        };
        if ($level === null) {
            return null;
        }

        $label = self::LABELS[$key];
        $v = $this->num($value);
        $title = $mean > 0
            ? "{$label} {$v}（平時 ".round($mean).'，'.$this->num($value / $mean, 1).'×）'
            : "{$label} {$v}（平時 0）";

        return new Finding($key, $level, $title, $value, $mean);
    }

    /**
     * @param  list<array<string, mixed>>  $history
     * @return list<int|float>
     */
    private function usable(array $history, string $field): array
    {
        return array_values(array_filter(array_column($history, $field), fn ($v) => $v !== null));
    }

    private function num(float|int $n, int $decimals = 0): string
    {
        return number_format($n, $decimals, '.', '');
    }

    /**
     * @param  list<Finding>  $findings
     * @param  list<array<string, mixed>|Finding>  $previous
     * @return list<Finding>
     */
    private function finalize(array $findings, array $previous): array
    {
        $streaks = [];
        foreach ($previous as $p) {
            $p = $p instanceof Finding ? $p : Finding::fromArray($p + ['level' => 'notice', 'title' => '']);
            $streaks[$p->key] = $p->streakDays;
        }

        $rank = [FindingLevel::Critical->value => 0, FindingLevel::Warning->value => 1, FindingLevel::Notice->value => 2];
        $findings = array_map(
            fn (Finding $f) => isset($streaks[$f->key])
                ? new Finding($f->key, $f->level, $f->title, $f->value, $f->baseline, $streaks[$f->key] + 1)
                : $f,
            $findings,
        );
        usort($findings, fn (Finding $a, Finding $b) => [$rank[$a->level->value], $a->key] <=> [$rank[$b->level->value], $b->key]);

        return $findings;
    }
}
