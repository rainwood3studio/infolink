<?php

namespace App\Filament\Pages;

use App\Domain\Agents\AgentTeam as AgentTeamData;
use App\Enums\AgentRole;
use App\Filament\Resources\Reports\ReportResource;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * AI 經營團隊: the roster of named AI executives (traffic light, headline and cadence each), the CEO's latest
 * summary with the decisions waiting on the owner, and the most recent agent-authored activity.
 */
class AgentTeam extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = -2;

    protected static ?string $navigationLabel = 'AI 經營團隊';

    protected static ?string $title = 'AI 經營團隊';

    protected static ?string $slug = 'agent-team';

    protected string $view = 'filament.pages.agent-team.index';

    protected ?string $subheading = '6 位 AI 主管各管一塊：四位部門主管每週交一份分報告，執行長整合成週報，董事長每月檢視方向。需要你拍板的事會集中列在最上面。';

    /**
     * Where a card links to.
     */
    public function profileUrl(AgentRole $agent): ?string
    {
        return AgentProfile::getUrl(['agent' => $agent->value]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $team = app(AgentTeamData::class);
        $roster = $team->roster();
        $summary = $team->ceoSummary();

        return [
            'permission' => config('infolink.agents.permission') === 'L1' ? 'L1' : 'L0',
            'roster' => $roster,
            'hasReports' => collect($roster)->flatten(1)->contains(fn (array $card): bool => $card['report'] !== null),
            'summary' => $summary,
            'summaryUrl' => $summary ? ReportResource::getUrl('view', ['record' => $summary['report']]) : null,
            'activity' => $team->activity(),
        ];
    }
}
