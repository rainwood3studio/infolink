<?php

namespace App\Console\Commands;

use App\Domain\Infra\Health\HealthCheckRunner;
use App\Domain\Infra\Health\HealthDigest;
use App\Domain\Notify\Notifier;
use App\Enums\NotificationStatus;
use App\Enums\SyncJob;
use App\Enums\SyncStatus;
use App\Models\NotificationLog;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('infolink:health-digest {--force : 忽略推播時間窗}')]
#[Description('Push the daily health digest to the LINE group (once a day, only inside the digest window)')]
class SendHealthDigest extends Command
{
    /** After this many failed digest runs in a day, stop retrying. */
    public const int MAX_FAILED_DIGESTS = 3;

    /** From this app-timezone time on, a failed check is final even with attempts left (no retry would finish in time). */
    public const string FAILURE_FINAL_AT = '11:50';

    public function handle(HealthDigest $digest, Notifier $notifier): int
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        $time = $now->format('H:i');

        if (! $this->option('force') && ($time < config('infolink.health.digest_after') || $time >= config('infolink.health.digest_until'))) {
            $this->components->info('不在推播時間內');

            return self::SUCCESS;
        }

        $today = $now->startOfDay();

        $digests = SyncRun::query()
            ->where('job', SyncJob::HealthDigest)
            ->where('started_at', '>=', $today)
            ->where('started_at', '<', $today->addDay());

        // A failed push (e.g. LINE 5xx) is retried on the next tick, at most MAX_FAILED_DIGESTS times a day.
        // A run left Running crashed mid-send (or is still sending): never retry it, or the same LINE repeats every tick.
        $alreadySent = (clone $digests)->whereIn('status', [SyncStatus::Ok, SyncStatus::Running])->exists()
            || (clone $digests)->where('status', SyncStatus::Failed)->count() >= self::MAX_FAILED_DIGESTS;

        if ($alreadySent) {
            $this->components->info('今日已推播');

            return self::SUCCESS;
        }

        $check = HealthCheckRunner::todaysRuns($now)->latest('started_at')->latest('id')->first();
        $stale = $check !== null && HealthCheckRunner::isStale($check, $now);

        if ($check === null || ($check->status === SyncStatus::Running && ! $stale)) {
            $this->components->info('今日巡檢尚未完成');

            return self::SUCCESS;
        }

        $checkFailed = $stale || $check->status === SyncStatus::Failed;

        // A failed attempt is final only once no retry is left (attempts used up, or too close to the digest cutoff).
        if ($checkFailed
            && HealthCheckRunner::todaysRuns($now)->count() < config('infolink.health.max_attempts')
            && $time < self::FAILURE_FINAL_AT) {
            $this->components->info('今日巡檢失敗，等待重試');

            return self::SUCCESS;
        }

        $run = SyncRun::create(['job' => SyncJob::HealthDigest, 'started_at' => now(), 'status' => SyncStatus::Running]);
        $stats = ['sent' => 0, 'findings' => 0, 'target' => 'personal'];
        $logs = [];
        $targets = [];

        try {
            // Build everything before the first push, so an error here can never follow a sent message.
            $text = null;
            $buildError = null;

            try {
                if (($text = $digest->build($today, partialFailure: $checkFailed)) !== null) {
                    $stats['findings'] = $digest->countFindings($today);
                }
            } catch (Throwable $e) {
                report($e);
                $text = null;
                $buildError = '❌ 巡檢摘要產生失敗：'.mb_substr($e->getMessage(), 0, 300);
            }

            if ($checkFailed) {
                $logs[] = $notifier->sendLine($digest->failureText($check));
                $targets[] = 'personal';
            } elseif ($buildError !== null) {
                $logs[] = $notifier->sendLine($buildError);
                $targets[] = 'personal';
            }

            // A partial failure still pushes the group digest when it has something new, with a hint line.
            if ($text !== null) {
                $groupId = config('services.line.group_id') ?: null;

                if ($groupId === null) {
                    Log::warning('LINE_GROUP_ID 未設定，巡檢摘要改送個人');
                }

                $targets[] = $groupId === null ? 'personal' : 'group';
                $logs[] = $notifier->sendLine($text, to: $groupId);
            }
        } catch (Throwable $e) {
            $run->update(['status' => SyncStatus::Failed, 'finished_at' => now(), 'stats' => $stats, 'error' => mb_substr($e->getMessage(), 0, 1000)]);

            throw $e;
        }

        $failedLogs = collect($logs)->filter(fn (NotificationLog $log): bool => $log->status === NotificationStatus::Failed);
        $failed = $failedLogs->isNotEmpty();
        $errors = $failedLogs->map(fn (NotificationLog $log): string => (string) $log->error)->implode("\n");
        $stats['sent'] = collect($logs)->filter(fn (NotificationLog $log): bool => $log->status === NotificationStatus::Sent)->count();
        $stats['target'] = $targets === [] ? 'personal' : implode('+', array_unique($targets));

        $run->update([
            'status' => $failed ? SyncStatus::Failed : SyncStatus::Ok,
            'finished_at' => now(),
            'stats' => $stats,
            'error' => $failed ? $errors : null,
        ]);

        $summary = collect($stats)->map(fn ($value, string $key): string => "{$key} {$value}")->implode(', ');

        if ($failed) {
            $this->components->error("巡檢摘要: {$summary}\n{$errors}");

            return self::FAILURE;
        }

        $this->components->info("巡檢摘要: {$summary}");

        return self::SUCCESS;
    }
}
