<?php

namespace App\Filament\Pages;

use App\Domain\Agents\AgentTeam as AgentTeamData;
use App\Enums\AgentRole;
use App\Filament\Pages\AgentTeam as AgentTeamPage;
use App\Filament\Resources\Reports\ReportResource;
use App\Models\Report;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * One AI executive: who they are, their latest brief in full, what they wrote into infolink lately,
 * their tools, past reports and the (read-only) permission level.
 */
class AgentProfile extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = '主管資料';

    protected static ?string $slug = 'agent-team/profile';

    protected string $view = 'filament.pages.agent-team.profile';

    #[Locked]
    #[Url]
    public string $agent = 'cfo';

    public function mount(): void
    {
        abort_if(AgentRole::tryFrom($this->agent) === null, 404);
    }

    public function getTitle(): string
    {
        $role = AgentRole::tryFrom($this->agent);

        return $role ? $role->getLabel() : static::$title;
    }

    public function getBreadcrumbs(): array
    {
        return [AgentTeamPage::getUrl() => 'AI 經營團隊'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $role = AgentRole::from($this->agent);
        $team = app(AgentTeamData::class);
        $card = $team->card($role);
        $brief = $team->snapshot($role, $card['report']);
        $latest = $card['report'] ? Report::query()->find($card['report']->id) : null;
        $monthly = $role === AgentRole::Chairman;

        return [
            'role' => $role,
            'card' => $card,
            'brief' => $brief,
            'writesBrief' => in_array($role, AgentRole::briefWriters(), true),
            'latest' => $latest,
            'latestUrl' => $latest ? ReportResource::getUrl('view', ['record' => $latest]) : null,
            'latestLabel' => $latest ? $this->label($latest, $monthly) : null,
            'history' => $team->history($role)->reject(fn (Report $r): bool => $latest !== null && $r->is($latest))->map(fn (Report $r): array => [
                'label' => $this->label($r, $monthly),
                'date' => $r->period_start->format('Y-m-d'),
                'status' => $team->snapshot($role, $r)['status'],
                'headline' => $team->snapshot($role, $r)['headline'],
                'url' => ReportResource::getUrl('view', ['record' => $r]),
            ])->values()->all(),
            'written' => $team->writtenBy($role),
            'permission' => config('infolink.agents.permission') === 'L1' ? 'L1' : 'L0',
        ];
    }

    private function label(Report $report, bool $monthly): string
    {
        return $monthly ? $report->period_start->format('Y-m') : 'W'.$report->period_start->isoWeek();
    }
}
