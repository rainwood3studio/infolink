<?php

namespace App\Filament\Resources\TrackedIssues\Schemas;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;

class TrackedIssueForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components(self::fields());
    }

    /**
     * @return list<DatePicker|Textarea>
     */
    public static function fields(): array
    {
        return [
            DatePicker::make('target_date')
                ->label('期望完成日')
                ->helperText('留空就用 Redmine 的「預計完成」日期。'),
            Textarea::make('notes')
                ->label('為什麼追蹤')
                ->rows(3),
        ];
    }
}
