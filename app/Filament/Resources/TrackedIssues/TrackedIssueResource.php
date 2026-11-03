<?php

namespace App\Filament\Resources\TrackedIssues;

use App\Filament\NavigationGroup;
use App\Filament\Resources\TrackedIssues\Pages\ListTrackedIssues;
use App\Filament\Resources\TrackedIssues\Schemas\TrackedIssueForm;
use App\Filament\Resources\TrackedIssues\Tables\TrackedIssuesTable;
use App\Models\TrackedIssue;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * 重點追蹤: Redmine issues followed until closed. Adding goes through the 加入追蹤 action (or the issue mirror),
 * editing (notes, target date) happens in a modal, and stopping keeps the row (never deleted).
 */
class TrackedIssueResource extends Resource
{
    protected static ?string $model = TrackedIssue::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Work;

    protected static ?int $navigationSort = 15;

    protected static ?string $navigationLabel = '重點追蹤';

    protected static ?string $modelLabel = '追蹤議題';

    protected static ?string $pluralModelLabel = '重點追蹤';

    protected static ?string $slug = 'tracked-issues';

    public static function form(Schema $schema): Schema
    {
        return TrackedIssueForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TrackedIssuesTable::configure($table);
    }

    /**
     * Open tracked issues (closed ones waiting to be stopped are not counted).
     */
    public static function getNavigationBadge(): ?string
    {
        $open = TrackedIssue::query()->active()
            ->whereDoesntHave('issue', fn ($query) => $query->where('is_closed', true))
            ->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTrackedIssues::route('/'),
        ];
    }
}
