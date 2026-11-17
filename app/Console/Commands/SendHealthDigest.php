<?php

namespace App\Console\Commands;

use App\Domain\Infra\Health\HealthDigest;
use App\Domain\Notify\Notifier;
use App\Enums\NotificationStatus;
use App\Enums\SyncJob;
use App\Enums\SyncStatus;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('infolink:health-digest {--force : 忽略推播時間窗}')]
#[Description('Push the daily health digest to the LINE group (once a day, only inside the digest window)')]
class SendHealthDigest extends Command
{
    public function handle(HealthDigest $digest, Notifier $notifier): int
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        $time = $now->format('H:i');

        if (! $this->option('force') && ($time < config('infolink.health.digest_after') || $time >= config('infolink.health.digest_until'))) {
            $this->components->info('不在推播時間內');

            return self::SUCCESS;
        }

        $today = $now->startOfDay();

        $alreadySent = SyncRun::query()
            ->where('job', SyncJob::HealthDigest)
            ->where('started_at', '>=', $today)
            ->where('started_at', '<', $today->addDay())
            ->exists();

        if ($alreadySent) {
            $this->components->info('今日已推播');

            return self::SUCCESS;
        }

        $check = SyncRun::query()
            ->where('job', SyncJob::HealthCheck)
            ->where('started_at', '>=', $today)
            ->where('started_at', '<', $today->addDay())
            ->latest('started_at')->latest('id')
            ->first();

        if ($check === null || $check->status === SyncStatus::Running) {
            $this->components->info('今日巡檢尚未完成');

            return self::SUCCESS;
        }

        $run = SyncRun::create(['job' => SyncJob::HealthDigest, 'started_at' => now(), 'status' => SyncStatus::Running]);
        $stats = ['sent' => 0, 'findings' => 0, 'target' => 'personal'];
        $log = null;

        if ($check->status === SyncStatus::Failed) {
            $log = $notifier->sendLine($digest->failureText($check));
        } elseif (($text = $digest->build($today)) !== null) {
            $stats['findings'] = $digest->countFindings($today);
            $groupId = config('services.line.group_id') ?: null;

            if ($groupId === null) {
                Log::warning('LINE_GROUP_ID 未設定，巡檢摘要改送個人');
            }

            $stats['target'] = $groupId === null ? 'personal' : 'group';
            $log = $notifier->sendLine($text, to: $groupId);
        }

        $failed = $log?->status === NotificationStatus::Failed;
        $stats['sent'] = $log?->status === NotificationStatus::Sent ? 1 : 0;

        $run->update([
            'status' => $failed ? SyncStatus::Failed : SyncStatus::Ok,
            'finished_at' => now(),
            'stats' => $stats,
            'error' => $failed ? $log->error : null,
        ]);

        $summary = collect($stats)->map(fn ($value, string $key): string => "{$key} {$value}")->implode(', ');

        if ($failed) {
            $this->components->error("巡檢摘要: {$summary}\n{$log->error}");

            return self::FAILURE;
        }

        $this->components->info("巡檢摘要: {$summary}");

        return self::SUCCESS;
    }
}
