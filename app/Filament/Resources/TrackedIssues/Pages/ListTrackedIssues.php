<?php

namespace App\Filament\Resources\TrackedIssues\Pages;

use App\Domain\Delivery\IssueTracker;
use App\Filament\Resources\TrackedIssues\Actions\TrackedIssueActions;
use App\Filament\Resources\TrackedIssues\TrackedIssueResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListTrackedIssues extends ListRecords
{
    protected static string $resource = TrackedIssueResource::class;

    public function getSubheading(): string
    {
        return '完成＝Redmine 已關閉。關閉的議題會留在清單上（標示已完成），直到你按「停止追蹤」。狀態來自每小時的 Redmine 同步；停留超過 '.IssueTracker::STALLED_DAYS.' 天沒換狀態會標紅。';
    }

    protected function getHeaderActions(): array
    {
        return [
            TrackedIssueActions::add(),
        ];
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'active' => Tab::make('追蹤中')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNull('stopped_at')),
            'stopped' => Tab::make('已停止')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotNull('stopped_at')),
        ];
    }
}
