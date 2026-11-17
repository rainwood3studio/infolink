<?php

namespace App\Domain\Infra\Health;

use App\Domain\Infra\ServerRegistry;
use App\Domain\Infra\SsmGateway;
use App\Enums\FindingLevel;
use App\Enums\HealthStatus;
use App\Models\Server;
use App\Models\ServerHealthCheck;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Runs the read-only health script on every running Linux SSM node and stores one {@see ServerHealthCheck} per server.
 * The orchestrating runner owns the SyncRun. A failing server is stored as Unreachable and does not throw; a failing
 * target (account@region) throws {@see PartialCollectionFailure} after the other targets ran, carrying their stats.
 */
class ServerHealthCollector
{
    public const string COMMENT = 'infolink: daily health check (read-only)';

    public function __construct(
        private readonly SsmGateway $gateway,
        private readonly ServerRegistry $registry,
        private readonly HealthOutputParser $parser,
        private readonly HealthEvaluator $evaluator,
    ) {}

    /**
     * @param  array<string, int>  $stats
     * @return array<string, int>
     *
     * @throws PartialCollectionFailure when at least one target failed
     */
    public function collect(array $stats = []): array
    {
        $stats = [...array_fill_keys(['servers', 'checked', 'warning', 'critical', 'unreachable', 'stopped', 'unsupported'], 0), ...$stats];
        $errors = [];
        $targets = $this->gateway->targets();

        foreach ($targets as $target) {
            try {
                $this->collectTarget($target['account'], $target['region'], $stats);
            } catch (Throwable $exception) {
                Log::error('Server health check failed.', ['target' => $target, 'exception' => $exception]);
                $errors[] = "{$target['account']}@{$target['region']}: {$exception->getMessage()}";
            }
        }

        ServerHealthCheck::query()->where('checked_at', '<', now()->subDays(config('infolink.health.retention_days')))->delete();

        if ($errors !== []) {
            throw new PartialCollectionFailure(Str::limit(implode("\n", $errors), 2000), $stats);
        }

        return $stats;
    }

    /**
     * @param  array<string, int>  $stats
     */
    private function collectTarget(string $account, string $region, array &$stats): void
    {
        $nodes = collect($this->gateway->instances($account, $region))->keyBy('instance_id');
        $servers = $this->registry->sync($account, $region, $nodes->values()->all());
        $stats['servers'] += $servers->count();

        $runnable = [];

        foreach ($servers as $instanceId => $server) {
            $node = $nodes[$instanceId];

            if (($node['state'] ?? null) === 'stopped') {
                $previous = $server->healthChecks()->latest('checked_at')->latest('id')->first();
                $wasStopped = $previous?->status === HealthStatus::Stopped
                    || in_array('stopped', array_column($previous?->findings ?? [], 'key'), true);
                $findings = $wasStopped ? [] : [new Finding('stopped', FindingLevel::Warning, '機器已停機')];
                $this->store($server, $wasStopped ? HealthStatus::Stopped : HealthStatus::Warning, findings: $findings, stats: $stats, statKey: 'stopped');
            } elseif ($server->platform !== 'Linux') {
                $this->store($server, HealthStatus::Unsupported, stats: $stats, statKey: 'unsupported');
            } elseif ($server->ping_status !== 'Online') {
                $this->store($server, HealthStatus::Unreachable, findings: [new Finding('unreachable', FindingLevel::Warning, "SSM 狀態 {$server->ping_status}")], stats: $stats, statKey: 'unreachable');
            } else {
                $runnable[$instanceId] = $server;
            }
        }

        if ($runnable === []) {
            return;
        }

        $results = $this->gateway->runScript($account, $region, 'AWS-RunShellScript', $this->command(), array_keys($runnable), self::COMMENT);

        foreach ($runnable as $instanceId => $server) {
            $result = $results[$instanceId] ?? ['status' => 'Missing', 'output' => '', 'error' => '沒有回應'];

            try {
                if ($result['status'] !== 'Success') {
                    throw new RuntimeException(trim("{$result['status']} {$result['error']}"));
                }

                $metrics = $this->parser->parse($result['output']);
                $findings = $this->evaluator->evaluateServer($metrics, $this->history($server), $this->previousFindings($server));
            } catch (Throwable $exception) {
                $error = $exception instanceof UnparseableOutput ? trim("{$result['status']} {$exception->getMessage()}") : $exception->getMessage();
                // The title goes to the LINE group: status only, the error text stays on the page.
                $title = '巡檢失敗：'.($result['status'] === 'Success' ? '輸出無法處理' : $result['status']);
                $this->store($server, HealthStatus::Unreachable, findings: [new Finding('unreachable', FindingLevel::Warning, $title)], error: Str::limit($error, 2000), stats: $stats, statKey: 'unreachable');

                continue;
            }

            $this->store($server, HealthStatus::fromFindings($findings), $metrics, $findings, stats: $stats, statKey: 'checked');
        }
    }

    private function command(): string
    {
        $script = file_get_contents(base_path(HealthOutputParser::SCRIPT_PATH));

        return "nice -n 19 ionice -c3 bash -s <<'INFOLINK_HEALTH'\n{$script}\nINFOLINK_HEALTH";
    }

    /**
     * Metrics of the newest successful check of each prior day (one per day, so same-day re-runs never feed the
     * baseline), newest first, at most N days.
     *
     * @return list<array<string, mixed>>
     */
    private function history(Server $server): array
    {
        $timezone = config('app.timezone');

        return $server->healthChecks()
            ->whereNotNull('metrics')
            ->where('checked_at', '<', now()->setTimezone($timezone)->startOfDay())
            ->latest('checked_at')->latest('id')
            ->limit(config('infolink.health.baseline_runs') * 4)
            ->get(['checked_at', 'metrics'])
            ->unique(fn (ServerHealthCheck $check): string => $check->checked_at->setTimezone($timezone)->toDateString())
            ->take(config('infolink.health.baseline_runs'))
            ->pluck('metrics')
            ->values()
            ->all();
    }

    /**
     * Findings of the newest check from before today (app timezone).
     *
     * @return list<array<string, mixed>>
     */
    private function previousFindings(Server $server): array
    {
        return $server->healthChecks()
            ->where('checked_at', '<', now()->setTimezone(config('app.timezone'))->startOfDay())
            ->latest('checked_at')->latest('id')
            ->first()?->findings ?? [];
    }

    /**
     * @param  array<string, mixed>|null  $metrics
     * @param  list<Finding>  $findings
     * @param  array<string, int>  $stats
     */
    private function store(Server $server, HealthStatus $status, ?array $metrics = null, array $findings = [], ?string $error = null, array &$stats = [], string $statKey = 'checked'): void
    {
        $server->healthChecks()->create([
            'checked_at' => now()->startOfSecond(),
            'status' => $status,
            'metrics' => $metrics,
            'findings' => array_map(fn (Finding $finding): array => $finding->toArray(), $findings),
            'error' => $error,
        ]);

        $stats[$statKey]++;

        if ($status === HealthStatus::Warning || $status === HealthStatus::Critical) {
            $stats[$status->value]++;
        }
    }
}
