<?php

namespace App\Jobs;

use App\Domain\Infra\Health\HealthCheckRunner;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * 立即巡檢 from the admin page. A full run (SSM on every host plus WAF) takes longer than the worker's default 60s
 * timeout, so this job carries its own timeout and is never retried: a retry would re-send Run Command to every host.
 *
 * The database connection's `retry_after` (90s) is shorter than the timeout. With `$tries = 1` a second reservation
 * of a still-running job (only possible with more than one worker) exceeds the attempt limit and is failed by the
 * worker without calling handle() again, so no duplicate run can start. A run killed by the timeout leaves its
 * SyncRun `Running`; {@see HealthCheckRunner::STALE_MINUTES} later it counts as failed.
 */
class RunHealthCheckJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    /** Seconds the unique lock is held at most (released earlier when the job finishes or fails). */
    public int $uniqueFor = 900;

    public function handle(HealthCheckRunner $runner): void
    {
        $runner->run();
    }
}
