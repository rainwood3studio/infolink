<?php

namespace App\Filament\Resources\TrackedIssues\Actions;

use App\Domain\Delivery\IssueTracker;
use App\Filament\Resources\TrackedIssues\Schemas\TrackedIssueForm;
use App\Models\RedmineIssue;
use App\Models\TrackedIssue;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\TextInput;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;

/**
 * Start / stop tracking, from the tracking list and from the Redmine issue mirror.
 */
class TrackedIssueActions
{
    /**
     * Header action: track one or more issues by number ("1234, #1235").
     */
    public static function add(): Action
    {
        return Action::make('track')
            ->label('加入追蹤')
            ->icon(Heroicon::OutlinedPlus)
            ->schema([
                TextInput::make('issues')
                    ->label('議題編號')
                    ->placeholder('#1234, #1235')
                    ->helperText('可一次輸入多個，用逗號或空白分隔。')
                    ->required()
                    ->rule('regex:/^[#\d,，\s]*\d[#\d,，\s]*$/'),
                ...TrackedIssueForm::fields(),
            ])
            ->action(function (array $data, Action $action): void {
                $tracker = app(IssueTracker::class);

                foreach (self::parseIds($data['issues']) as $id) {
                    $tracker->track($id, filled($data['notes'] ?? null) ? $data['notes'] : null, $data['target_date'] ?? null);
                }

                $action->success();
            })
            ->successNotificationTitle('已加入追蹤');
    }

    public static function stop(): Action
    {
        return Action::make('stop')
            ->label('停止追蹤')
            ->icon(Heroicon::OutlinedXMark)
            ->color('gray')
            ->requiresConfirmation()
            ->visible(fn (TrackedIssue $record): bool => $record->isActive())
            ->action(function (TrackedIssue $record, Action $action): void {
                app(IssueTracker::class)->stop($record);

                $action->success();
            })
            ->successNotificationTitle('已停止追蹤');
    }

    public static function resume(): Action
    {
        return Action::make('resume')
            ->label('恢復追蹤')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->visible(fn (TrackedIssue $record): bool => ! $record->isActive())
            ->action(function (TrackedIssue $record, Action $action): void {
                app(IssueTracker::class)->track($record->issue_id);

                $action->success();
            })
            ->successNotificationTitle('已恢復追蹤');
    }

    /**
     * Row action on the issue mirror.
     */
    public static function trackIssue(): Action
    {
        return Action::make('trackIssue')
            ->label('追蹤')
            ->icon(Heroicon::OutlinedFlag)
            ->color('gray')
            ->visible(fn (RedmineIssue $record): bool => $record->activeTracking === null)
            ->schema(TrackedIssueForm::fields())
            ->action(function (RedmineIssue $record, array $data, Action $action): void {
                app(IssueTracker::class)->track($record->id, filled($data['notes'] ?? null) ? $data['notes'] : null, $data['target_date'] ?? null);

                $action->success();
            })
            ->successNotificationTitle('已加入重點追蹤');
    }

    /**
     * Bulk action on the issue mirror.
     */
    public static function trackIssues(): BulkAction
    {
        return BulkAction::make('trackIssues')
            ->label('加入重點追蹤')
            ->icon(Heroicon::OutlinedFlag)
            ->action(function (Collection $records, BulkAction $action): void {
                $tracker = app(IssueTracker::class);
                $records->each(fn (RedmineIssue $issue) => $tracker->track($issue->id));

                $action->success();
            })
            ->deselectRecordsAfterCompletion()
            ->successNotificationTitle('已加入重點追蹤');
    }

    /**
     * @return list<int>
     */
    public static function parseIds(string $input): array
    {
        preg_match_all('/\d+/', $input, $matches);

        return array_values(array_unique(array_map('intval', $matches[0])));
    }
}
