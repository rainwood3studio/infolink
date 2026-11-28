<?php

namespace App\Domain\Agents;

use App\Enums\AgentRole;
use App\Enums\ReportType;
use App\Filament\Resources\ActionItems\ActionItemResource;
use App\Filament\Resources\Insights\InsightResource;
use App\Filament\Resources\Reports\ReportResource;
use App\Mcp\Prompts\CompanyAdvisor;
use App\Models\ActionItem;
use App\Models\Insight;
use App\Models\Report;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Read model for the 「AI 經營團隊」 page. Snapshots are written by an LLM, so every read here degrades to
 * null / empty instead of throwing on missing keys, wrong types or unknown statuses.
 */
class AgentTeam
{
    /**
     * @return array{agent: AgentRole, status: ?string, headline: ?string, report: ?Report, cadence: string}
     */
    public function card(AgentRole $agent): array
    {
        [$type, $key] = match ($agent) {
            AgentRole::Chairman => [ReportType::BoardMonthly, 'board'],
            AgentRole::Ceo => [ReportType::WeeklyCompany, 'ceo'],
            default => [ReportType::AgentBrief, 'brief'],
        };

        $query = Report::query()->where('type', $type);
        if (in_array($agent, AgentRole::briefWriters(), true)) {
            $query->where('agent', $agent);
        }
        $report = $query->latest('period_start')->latest('id')->first();

        $data = $report?->metrics_snapshot[$key] ?? null;
        $data = is_array($data) ? $data : [];
        $status = $data['status'] ?? null;
        $headline = $data['headline'] ?? null;

        return [
            'agent' => $agent,
            'status' => is_string($status) && in_array($status, CompanyAdvisor::STATUSES, true) ? $status : null,
            'headline' => is_string($headline) && $headline !== '' ? $headline : null,
            'report' => $report,
            'cadence' => match ($agent) {
                AgentRole::Chairman => '每月 2 日',
                AgentRole::Ceo => '每週一 09:00',
                default => '每週日 21:00',
            },
        ];
    }

    /**
     * @return array<string, array<int, array>>
     */
    public function roster(): array
    {
        return [
            '董事會' => [$this->card(AgentRole::Chairman)],
            '執行長' => [$this->card(AgentRole::Ceo)],
            '各部門主管' => array_map($this->card(...), AgentRole::briefWriters()),
        ];
    }

    /**
     * @return ?array{report: Report, headline: string, plan: array<int, array{text: string, agent: ?string}>, decisions: array<int, array<string, mixed>>}
     */
    public function ceoSummary(): ?array
    {
        $report = Report::query()->where('type', ReportType::WeeklyCompany)
            ->latest('period_start')->latest('id')->limit(20)->get()
            ->first(fn (Report $report): bool => is_array($report->metrics_snapshot['ceo'] ?? null));

        if ($report === null) {
            return null;
        }

        $ceo = $report->metrics_snapshot['ceo'];

        return [
            'report' => $report,
            'headline' => is_string($ceo['headline'] ?? null) ? $ceo['headline'] : '',
            'plan' => collect(is_array($ceo['plan'] ?? null) ? $ceo['plan'] : [])
                ->filter(fn (mixed $item): bool => is_array($item) && is_string($item['text'] ?? null) && $item['text'] !== '')
                ->map(fn (array $item): array => ['text' => $item['text'], 'agent' => is_string($item['agent'] ?? null) ? $item['agent'] : null])
                ->values()->all(),
            'decisions' => collect(is_array($ceo['decisions'] ?? null) ? $ceo['decisions'] : [])
                ->filter(fn (mixed $item): bool => is_array($item))
                ->values()->all(),
        ];
    }

    /**
     * @return Collection<int, array{when: Carbon, agent: AgentRole, kind: string, title: string, url: ?string}>
     */
    public function activity(int $limit = 10): Collection
    {
        $reports = Report::query()->whereNotNull('agent')->latest()->limit($limit)->get()
            ->map(fn (Report $r): array => $this->row($r, '報告', $r->title, ReportResource::getUrl('view', ['record' => $r])));
        $insights = Insight::query()->whereNotNull('agent')->latest()->limit($limit)->get()
            ->map(fn (Insight $i): array => $this->row($i, '注意事項', $i->title, InsightResource::getUrl('view', ['record' => $i])));
        $items = ActionItem::query()->whereNotNull('agent')->latest()->limit($limit)->get()
            ->map(fn (ActionItem $a): array => $this->row($a, '待辦', $a->title, ActionItemResource::getUrl('edit', ['record' => $a])));

        return $reports->concat($insights)->concat($items)->sortByDesc('when')->take($limit)->values();
    }

    /**
     * @return array{when: mixed, agent: AgentRole, kind: string, title: string, url: ?string}
     */
    private function row(Report|Insight|ActionItem $model, string $kind, string $title, ?string $url): array
    {
        return ['when' => $model->created_at, 'agent' => $model->agent, 'kind' => $kind, 'title' => $title, 'url' => $url];
    }
}
