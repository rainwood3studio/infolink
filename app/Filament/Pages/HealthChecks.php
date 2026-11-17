<?php

namespace App\Filament\Pages;

use App\Domain\Infra\Health\HealthCheckReport;
use App\Enums\SyncJob;
use App\Filament\NavigationGroup;
use App\Models\SyncRun;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Artisan;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * 每日巡檢: the daily SSM server and WAF health check for one Taipei day, with findings and redacted samples.
 */
class HealthChecks extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Ops;

    protected static ?int $navigationSort = 11;

    protected static ?string $navigationLabel = '每日巡檢';

    protected static ?string $title = '每日巡檢';

    protected static ?string $slug = 'health-checks';

    protected string $view = 'filament.pages.health-checks';

    /** Y-m-d, today in Taipei when empty or invalid. */
    #[Url]
    public ?string $date = null;

    public function getSubheading(): string
    {
        $run = SyncRun::latestFor(SyncJob::HealthCheck);

        if ($run === null) {
            return '尚未執行過巡檢。';
        }

        $duration = $run->finished_at ? $run->started_at->diffInSeconds($run->finished_at, true) : null;

        return '最近一次巡檢：'.$run->started_at->format('Y-m-d H:i')
            .($duration !== null ? '，耗時 '.round($duration).' 秒' : '，執行中');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('runNow')
                ->label('立即巡檢')
                ->icon(Heroicon::OutlinedPlay)
                ->requiresConfirmation()
                ->action(function (): void {
                    Artisan::queue('infolink:health-check', ['--force' => true]);

                    Notification::make()->title('已排入巡檢，約 1–2 分鐘後重新整理')->success()->send();
                }),
        ];
    }

    public function selectedDate(): CarbonImmutable
    {
        $timezone = config('app.timezone');

        try {
            if ($this->date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->date)) {
                return CarbonImmutable::createFromFormat('!Y-m-d', $this->date, $timezone);
            }
        } catch (\Throwable) {
            // fall through to today
        }

        return CarbonImmutable::today($timezone);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $date = $this->selectedDate();
        $today = CarbonImmutable::today(config('app.timezone'));

        return [
            'day' => $date,
            'report' => app(HealthCheckReport::class)->forDate($date),
            'columns' => [
                'journal' => 'journal 錯誤', 'oom' => 'OOM', 'ssh_fail' => 'SSH 失敗',
                'nginx_5xx' => 'nginx 5xx', 'docker_dies' => '容器重啟', 'failed_units' => 'failed 服務',
            ],
            'prevUrl' => static::getUrl(['date' => $date->subDay()->toDateString()]),
            'nextUrl' => $date->lt($today) ? static::getUrl(['date' => $date->addDay()->toDateString()]) : null,
            'blindSpots' => (array) config('infolink.health.blind_spots'),
        ];
    }
}
