<?php

namespace App\Console\Commands;

use App\Domain\Infra\Health\HealthCheckRunner;
use App\Enums\SyncStatus;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('infolink:health-check {--force : 忽略今日已巡檢與時間限制}')]
#[Description('Run the daily server and WAF health check (once a day, with catch-up)')]
class RunHealthCheck extends Command
{
    public function handle(HealthCheckRunner $runner): int
    {
        if (! $this->option('force') && ! $runner->shouldRun(CarbonImmutable::now())) {
            $this->components->info('今日已巡檢');

            return self::SUCCESS;
        }

        $run = $runner->run();
        $stats = collect($run->stats ?? [])->map(fn ($value, string $key): string => "{$key} {$value}")->implode(', ');

        if ($run->status === SyncStatus::Ok) {
            $this->components->info("每日巡檢: {$stats}");

            return self::SUCCESS;
        }

        $this->components->error("每日巡檢: {$stats}\n{$run->error}");

        return self::FAILURE;
    }
}
