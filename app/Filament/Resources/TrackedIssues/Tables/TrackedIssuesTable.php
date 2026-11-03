<?php

namespace App\Filament\Resources\TrackedIssues\Tables;

use App\Domain\Delivery\IssueTracker;
use App\Filament\Resources\TrackedIssues\Actions\TrackedIssueActions;
use App\Models\RedmineIssue;
use App\Models\TrackedIssue;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use WeakMap;

class TrackedIssuesTable
{
    /** @var WeakMap<TrackedIssue, array<string, mixed>>|null presented rows, so each record is computed once */
    private static ?WeakMap $rows = null;

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('issue'))
            ->columns([
                TextColumn::make('issue_id')
                    ->label('#')
                    ->prefix('#')
                    ->url(fn (TrackedIssue $record): string => self::row($record)['url'], shouldOpenInNewTab: true)
                    ->color('primary')
                    ->searchable(),
                TextColumn::make('subject')
                    ->label('主旨')
                    ->state(fn (TrackedIssue $record): string => self::row($record)['subject'] ?? '（尚未同步，下次同步後顯示）')
                    ->description(fn (TrackedIssue $record): ?string => self::row($record)['project'])
                    ->wrap(),
                TextColumn::make('stage')
                    ->label('狀態')
                    ->state(fn (TrackedIssue $record): string => self::row($record)['status'] ?? IssueTracker::stageLabel('not_synced'))
                    ->description(fn (TrackedIssue $record): string => IssueTracker::stageLabel(self::row($record)['stage']))
                    ->badge()
                    ->color(fn (TrackedIssue $record): string => self::stageColor(self::row($record)['stage'])),
                TextColumn::make('assignee')
                    ->label('被分派者')
                    ->state(fn (TrackedIssue $record): ?string => self::row($record)['assignee'])
                    ->placeholder('未指派'),
                TextColumn::make('days_in_status')
                    ->label('停在此狀態')
                    ->state(fn (TrackedIssue $record): ?string => self::daysInStatus(self::row($record)))
                    ->description(fn (TrackedIssue $record): ?string => self::row($record)['status_since'] === null ? null : '自 '.self::row($record)['status_since'])
                    ->color(fn (TrackedIssue $record): ?string => self::row($record)['is_stalled'] ? 'danger' : null)
                    ->placeholder('—'),
                TextColumn::make('target_date')
                    ->label('期望完成')
                    ->state(fn (TrackedIssue $record): ?string => self::row($record)['target_date'])
                    ->description(fn (TrackedIssue $record): ?string => self::targetText(self::row($record)))
                    ->color(fn (TrackedIssue $record): ?string => self::row($record)['is_overdue'] ? 'danger' : null)
                    ->placeholder('—'),
                TextColumn::make('notes')
                    ->label('為什麼追蹤')
                    ->wrap()
                    ->limit(80)
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('開始追蹤')
                    ->date()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('stopped_at')
                    ->label('停止追蹤')
                    ->date()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderBy(RedmineIssue::withTrashed()->select('is_closed')->whereColumn('redmine_issues.id', 'tracked_issues.issue_id'))
                ->orderByRaw('target_date is null')
                ->orderBy('target_date')
                ->orderBy('created_at'))
            ->recordActions([
                EditAction::make()->label('編輯'),
                TrackedIssueActions::stop(),
                TrackedIssueActions::resume(),
            ])
            ->emptyStateHeading('還沒有追蹤的議題')
            ->emptyStateDescription('按右上角「加入追蹤」輸入議題編號，或在「議題（鏡像）」勾選議題加入。');
    }

    /**
     * The presented row for a record, computed once per request.
     *
     * @return array<string, mixed>
     */
    public static function row(TrackedIssue $record): array
    {
        self::$rows ??= new WeakMap;

        return self::$rows[$record] ??= app(IssueTracker::class)->present(collect([$record]))->first();
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function daysInStatus(array $row): ?string
    {
        if ($row['is_closed']) {
            return $row['closed_on'] === null ? '已完成' : "{$row['closed_on']} 完成";
        }

        return $row['days_in_status'] === null ? null : "{$row['days_in_status']} 天";
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function targetText(array $row): ?string
    {
        if ($row['target_date'] === null || $row['is_closed']) {
            return null;
        }

        $from = $row['target_source'] === 'redmine' ? '（Redmine）' : '';
        $days = $row['days_left'];

        return match (true) {
            $days < 0 => '逾期 '.abs($days)." 天{$from}",
            $days === 0 => "今天到期{$from}",
            default => "剩 {$days} 天{$from}",
        };
    }

    private static function stageColor(string $stage): string
    {
        return match ($stage) {
            'closed' => 'success',
            'awaiting_acceptance' => 'info',
            'off_flow', 'unassigned' => 'warning',
            'not_synced' => 'gray',
            default => 'primary',
        };
    }
}
