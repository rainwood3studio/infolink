<?php

namespace App\Domain\Infra\Health;

use App\Domain\Alerts\RuleEvaluator;
use App\Domain\Infra\SsmGateway;
use App\Enums\SyncJob;
use App\Enums\SyncStatus;
use App\Models\AlertRule;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs the daily health check (servers, WAF, then the `server-health` rule) with once-a-day catch-up: the scheduler
 * calls {@see shouldRun()} every few minutes, so a host that was asleep at 06:30 still gets its check when it wakes.
 */
class HealthCheckRunner
{
    /** A run still `Running` after this many minutes was killed (job timeout is 10 minutes) and counts as failed. */
    public const int STALE_MINUTES = 15;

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

        $today = self::todaysRuns($now);

        // A stale Running run does not block (it was killed) but still counts as an attempt.
        $blocking = (clone $today)->where(fn ($query) => $query
            ->where('status', SyncStatus::Ok)
            ->orWhere(fn ($query) => $query->where('status', SyncStatus::Running)->where('started_at', '>=', self::staleBefore($now))));

        return ! $blocking->exists() && $today->count() < config('infolink.health.max_attempts');
    }

    /**
     * HealthCheck runs started on the app-timezone day of $now.
     *
     * @return Builder<SyncRun>
     */
    public static function todaysRuns(CarbonImmutable $now): Builder
    {
        $start = $now->setTimezone(config('app.timezone'))->startOfDay();

        return SyncRun::query()
            ->where('job', SyncJob::HealthCheck)
            ->where('started_at', '>=', $start)
            ->where('started_at', '<', $start->addDay());
    }

    /**
     * Whether $run is still Running although it started more than {@see STALE_MINUTES} ago.
     */
    public static function isStale(SyncRun $run, CarbonImmutable $now): bool
    {
        return $run->status === SyncStatus::Running && $run->started_at->lt(self::staleBefore($now));
    }

    private static function staleBefore(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subMinutes(self::STALE_MINUTES);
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

        try {
            $partial = null;
            $stats = $stage('伺服器', function () use (&$partial): array {
                try {
                    return $this->servers->collect();
                } catch (PartialCollectionFailure $exception) {
                    $partial = $exception->stats;

                    throw $exception;
                }
            }) ?? $partial ?? [];

            $accounts = $stage('WAF 帳號清單', fn (): array => collect($this->ssm->targets())->pluck('account')->unique()->values()->all()) ?? [];
            $date = CarbonImmutable::yesterday()->startOfDay();

            foreach ($accounts as $account) {
                $wafStats = $stage("WAF {$account}", fn (): array => $this->waf->collect($account, $date));

                foreach ($wafStats ?? [] as $key => $value) {
                    $stats["waf_{$key}"] = ($stats["waf_{$key}"] ?? 0) + $value;
                }
            }

            if (! AlertRule::query()->where('key', 'server-health')->where('is_active', true)->exists()) {
                Log::warning('每日巡檢：找不到啟用中的 server-health 告警規則，critical 發現不會建立注意事項');
            }

            $evaluation = $stage('規則評估', fn () => $this->rules->evaluate('server-health'));

            foreach ($evaluation?->outcomes ?? [] as $outcome) {
                if ($outcome->error !== null) {
                    Log::error('每日巡檢規則 server-health 失敗', ['error' => $outcome->error]);
                    $errors[] = "規則 {$outcome->key}: {$outcome->error}";
                }
            }
        } catch (Throwable $exception) {
            Log::error('每日巡檢未預期錯誤', ['exception' => $exception]);
            $errors[] = "未預期錯誤: {$exception->getMessage()}";

            throw $exception;
        } finally {
            $run->update([
                'status' => $errors === [] ? SyncStatus::Ok : SyncStatus::Failed,
                'finished_at' => now(),
                'stats' => $stats,
                'error' => $errors === [] ? null : Str::limit(implode("\n", $errors), 2000),
            ]);
        }

        return $run->refresh();
    }
}
