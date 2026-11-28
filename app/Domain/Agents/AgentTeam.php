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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Read model for the 「AI 經營團隊」 page. Snapshots are written by an LLM, so every read here degrades to
 * null / empty instead of throwing on missing keys, wrong types or unknown statuses.
 */
class AgentTeam
{
    /** Everything but the (large) Markdown body. */
    private const array LIST_COLUMNS = ['id', 'type', 'agent', 'title', 'period_start', 'period_end', 'created_at', 'metrics_snapshot'];

    /**
     * @return array{agent: AgentRole, status: ?string, headline: ?string, report: ?Report, cadence: string}
     */
    public function card(AgentRole $agent): array
    {
        $report = $this->latestReport($agent);
        $data = $this->snapshot($agent, $report);

        return [
            'agent' => $agent,
            'status' => $data['status'],
            'headline' => $data['headline'],
            'report' => $report,
            'cadence' => match ($agent) {
                AgentRole::Chairman => '每月 2 日',
                AgentRole::Ceo => '每週一 09:00',
                default => '每週日 21:00',
            },
        ];
    }

    /**
     * The report an agent's card describes (no body loaded). The CEO uses the same lookup as ceoSummary().
     */
    public function latestReport(AgentRole $agent): ?Report
    {
        if ($agent === AgentRole::Ceo) {
            return $this->latestCeoReport();
        }

        return $this->reportQuery($agent)->latest('period_start')->latest('id')->first();
    }

    /**
     * Past reports of one agent, newest first (no body loaded).
     *
     * @return Collection<int, Report>
     */
    public function history(AgentRole $agent, int $limit = 8): Collection
    {
        $reports = $this->reportQuery($agent)->latest('period_start')->latest('id')->limit($agent === AgentRole::Ceo ? $limit * 4 : $limit)->get();

        // Legacy pre-V2 weekly_company reports have no `ceo` snapshot and are not 啟航's.
        return $agent === AgentRole::Ceo
            ? $reports->filter(fn (Report $r): bool => is_array($r->metrics_snapshot['ceo'] ?? null))->take($limit)->values()
            : $reports;
    }

    /**
     * An agent's brief out of a report snapshot, normalised: unknown shapes and statuses become null / empty.
     *
     * @return array{status: ?string, headline: ?string, findings: array<int, string>, recommendations: array<int, string>, decisions: array<int, array<string, mixed>>}
     */
    public function snapshot(AgentRole $agent, ?Report $report): array
    {
        $key = match ($agent) {
            AgentRole::Chairman => 'board',
            AgentRole::Ceo => 'ceo',
            default => 'brief',
        };
        $data = $report?->metrics_snapshot[$key] ?? null;
        $data = is_array($data) ? $data : [];
        $strings = fn (mixed $list): array => collect(is_array($list) ? $list : [])
            ->filter(fn (mixed $line): bool => is_string($line) && $line !== '')->values()->all();

        return [
            'status' => is_string($data['status'] ?? null) && in_array($data['status'], CompanyAdvisor::STATUSES, true) ? $data['status'] : null,
            'headline' => is_string($data['headline'] ?? null) && $data['headline'] !== '' ? $data['headline'] : null,
            'findings' => $strings($data['findings'] ?? null),
            'recommendations' => $strings($data['recommendations'] ?? null),
            'decisions' => collect(is_array($data['decisions'] ?? null) ? $data['decisions'] : [])
                ->filter(fn (mixed $item): bool => is_array($item))->values()->all(),
        ];
    }

    /**
     * @return Builder<Report>
     */
    private function reportQuery(AgentRole $agent): Builder
    {
        $type = match ($agent) {
            AgentRole::Chairman => ReportType::BoardMonthly,
            AgentRole::Ceo => ReportType::WeeklyCompany,
            default => ReportType::AgentBrief,
        };
        $query = Report::query()->select(self::LIST_COLUMNS)->where('type', $type);

        return in_array($agent, AgentRole::briefWriters(), true) ? $query->where('agent', $agent) : $query;
    }

    private function latestCeoReport(): ?Report
    {
        return $this->reportQuery(AgentRole::Ceo)->latest('period_start')->latest('id')->limit(20)->get()
            ->first(fn (Report $report): bool => is_array($report->metrics_snapshot['ceo'] ?? null));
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
        $report = $this->latestCeoReport();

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
        return $this->feed(null, $limit);
    }

    /**
     * What one agent wrote into infolink over the last $days days, same shape as activity().
     *
     * @return Collection<int, array{when: Carbon, agent: AgentRole, kind: string, title: string, url: ?string}>
     */
    public function writtenBy(AgentRole $agent, int $days = 14, int $limit = 20): Collection
    {
        return $this->feed($agent, $limit, now()->subDays($days));
    }

    /**
     * @return Collection<int, array{when: Carbon, agent: AgentRole, kind: string, title: string, url: ?string}>
     */
    private function feed(?AgentRole $agent, int $limit, ?Carbon $since = null): Collection
    {
        $scope = fn (Builder $query): Builder => $query
            ->when($agent, fn (Builder $q) => $q->where('agent', $agent), fn (Builder $q) => $q->whereNotNull('agent'))
            ->when($since, fn (Builder $q) => $q->where('created_at', '>=', $since))
            ->latest()->limit($limit);

        $reports = $scope(Report::query()->select(['id', 'title', 'agent', 'created_at']))->get()
            ->map(fn (Report $r): array => $this->row($r, '報告', $r->title, ReportResource::getUrl('view', ['record' => $r])));
        $insights = $scope(Insight::query()->select(['id', 'title', 'agent', 'created_at']))->get()
            ->map(fn (Insight $i): array => $this->row($i, '注意事項', $i->title, InsightResource::getUrl('view', ['record' => $i])));
        $items = $scope(ActionItem::query()->select(['id', 'title', 'agent', 'created_at']))->get()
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
