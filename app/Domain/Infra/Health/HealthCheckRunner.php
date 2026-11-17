<?php

namespace App\Domain\Infra\Health;

use App\Domain\Alerts\RuleEvaluator;
use App\Domain\Infra\SsmGateway;
use App\Enums\SyncJob;
use App\Enums\SyncStatus;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs the daily health check (servers, WAF, then the `server-health` rule) with once-a-day catch-up: the scheduler
 * calls {@see shouldRun()} every few minutes, so a host that was asleep at 06:30 still gets its check when it wakes.
 */
class HealthCheckRunner
{
    public function __construct(
        private readonly ServerHealthCollector $servers,
        private readonly WafCollector $waf,
        private readonly SsmGateway $ssm,
        private readonly RuleEvaluator $rules,
    ) {}

    public function shouldRun(CarbonImmutable $now): bool
    {
        $now = $now->setTimezone(config('app.timezone'));

        if ($now->format('H:i') < config('infolink.health.collect_after')) {
            return false;
        }

        $today = SyncRun::query()
            ->where('job', SyncJob::HealthCheck)
            ->where('started_at', '>=', $now->startOfDay())
            ->where('started_at', '<', $now->startOfDay()->addDay());

        return ! (clone $today)->where('status', SyncStatus::Ok)->exists()
            && $today->count() < config('infolink.health.max_attempts');
    }

    public function run(): SyncRun
    {
        $run = SyncRun::create(['job' => SyncJob::HealthCheck, 'started_at' => now(), 'status' => SyncStatus::Running]);
        $stats = [];
        $errors = [];

        $stage = function (string $name, callable $callback) use (&$errors): mixed {
            try {
                return $callback();
            } catch (Throwable $exception) {
                Log::error("每日巡檢「{$name}」失敗", ['exception' => $exception]);
                $errors[] = "{$name}: {$exception->getMessage()}";

                return null;
            }
        };

        $stats = $stage('伺服器', fn (): array => $this->servers->collect()) ?? [];

        $accounts = $stage('WAF 帳號清單', fn (): array => collect($this->ssm->targets())->pluck('account')->unique()->values()->all()) ?? [];
        $date = CarbonImmutable::yesterday()->startOfDay();

        foreach ($accounts as $account) {
            $wafStats = $stage("WAF {$account}", fn (): array => $this->waf->collect($account, $date));

            foreach ($wafStats ?? [] as $key => $value) {
                $stats["waf_{$key}"] = ($stats["waf_{$key}"] ?? 0) + $value;
            }
        }

        $evaluation = $stage('規則評估', fn () => $this->rules->evaluate('server-health'));

        foreach ($evaluation?->outcomes ?? [] as $outcome) {
            if ($outcome->error !== null) {
                Log::error('每日巡檢規則 server-health 失敗', ['error' => $outcome->error]);
                $errors[] = "規則 {$outcome->key}: {$outcome->error}";
            }
        }

        $run->update([
            'status' => $errors === [] ? SyncStatus::Ok : SyncStatus::Failed,
            'finished_at' => now(),
            'stats' => $stats,
            'error' => $errors === [] ? null : Str::limit(implode("\n", $errors), 2000),
        ]);

        return $run->refresh();
    }
}
