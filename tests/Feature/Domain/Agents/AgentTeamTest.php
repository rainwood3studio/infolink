<?php

use App\Domain\Agents\AgentTeam;
use App\Enums\AgentRole;
use App\Enums\ReportType;
use App\Models\ActionItem;
use App\Models\Insight;
use App\Models\Report;

it('reads each card from the right report and tolerates bad snapshots', function () {
    Report::factory()->create(['type' => ReportType::AgentBrief, 'agent' => 'cfo', 'period_start' => '2026-11-23',
        'metrics_snapshot' => ['brief' => ['status' => 'red', 'headline' => '長照期中款逾期 32 天']]]);
    Report::factory()->create(['type' => ReportType::AgentBrief, 'agent' => 'coo', 'period_start' => '2026-11-23',
        'metrics_snapshot' => ['brief' => ['status' => 'purple']]]);
    $team = app(AgentTeam::class);

    expect($team->card(AgentRole::Cfo))->status->toBe('red')->headline->toBe('長照期中款逾期 32 天')->cadence->toBe('每週日 21:00');
    expect($team->card(AgentRole::Coo))->status->toBeNull()->headline->toBeNull();
    expect($team->card(AgentRole::Cto))->report->toBeNull();
});

it('reads the CEO and chairman cards from their own report types', function () {
    Report::factory()->create(['type' => ReportType::WeeklyCompany, 'agent' => 'ceo', 'period_start' => '2026-11-23',
        'metrics_snapshot' => ['ceo' => ['headline' => '現金安全', 'status' => 'green']]]);
    Report::factory()->create(['type' => ReportType::BoardMonthly, 'agent' => 'chairman', 'period_start' => '2026-11-02',
        'metrics_snapshot' => ['board' => ['headline' => '方向沒偏']]]);
    $team = app(AgentTeam::class);

    expect($team->card(AgentRole::Ceo))->headline->toBe('現金安全')->cadence->toBe('每週一 09:00');
    expect($team->card(AgentRole::Chairman))->headline->toBe('方向沒偏')->cadence->toBe('每月 2 日');
});

it('groups the roster in display order', function () {
    $roster = app(AgentTeam::class)->roster();

    expect(array_keys($roster))->toBe(['董事會', '執行長', '各部門主管']);
    expect(collect($roster['各部門主管'])->pluck('agent')->all())->toBe(AgentRole::briefWriters());
});

it('builds the CEO summary and degrades on a malformed snapshot', function () {
    $team = app(AgentTeam::class);
    expect($team->ceoSummary())->toBeNull();

    Report::factory()->create(['type' => ReportType::WeeklyCompany, 'period_start' => '2026-11-16',
        'metrics_snapshot' => ['ceo' => ['headline' => '舊的', 'plan' => [['text' => 'a']], 'decisions' => []]]]);
    $good = Report::factory()->create(['type' => ReportType::WeeklyCompany, 'period_start' => '2026-11-23',
        'metrics_snapshot' => ['ceo' => ['headline' => '現金安全', 'plan' => [['text' => '開發票', 'agent' => 'cfo'], 'bad', ['text' => '']], 'decisions' => [['title' => '要不要降價']]]]]);

    $summary = $team->ceoSummary();
    expect($summary['report']->is($good))->toBeTrue();
    expect($summary['headline'])->toBe('現金安全');
    expect($summary['plan'])->toHaveCount(1)->and($summary['plan'][0]['text'])->toBe('開發票');
    expect($summary['decisions'])->toHaveCount(1);

    Report::factory()->create(['type' => ReportType::WeeklyCompany, 'period_start' => '2026-11-30',
        'metrics_snapshot' => ['ceo' => ['headline' => ['x'], 'plan' => '亂寫', 'decisions' => 'nope']]]);
    $bad = $team->ceoSummary();
    expect($bad['headline'])->toBe('')->and($bad['plan'])->toBe([])->and($bad['decisions'])->toBe([]);
});

it('lists only agent-authored activity, newest first', function () {
    Insight::factory()->create(['agent' => null, 'title' => '規則引擎寫的']);
    $this->travel(1)->minutes();
    Insight::factory()->create(['agent' => 'cfo', 'title' => '長照逾期']);
    $this->travel(1)->minutes();
    ActionItem::factory()->create(['agent' => 'coo', 'title' => '請文豪先驗收']);
    $this->travel(1)->minutes();
    $report = Report::factory()->create(['type' => ReportType::AgentBrief, 'agent' => 'cto', 'title' => '鐵衛週報']);

    $activity = app(AgentTeam::class)->activity();

    expect($activity->pluck('title')->all())->toBe(['鐵衛週報', '請文豪先驗收', '長照逾期']);
    expect($activity->pluck('kind')->all())->toBe(['報告', '待辦', '注意事項']);
    expect($activity->first()['url'])->toContain((string) $report->id);
    expect(app(AgentTeam::class)->activity(2))->toHaveCount(2);
});

it('describes the same week on the CEO card and the summary', function () {
    Report::factory()->create(['type' => ReportType::WeeklyCompany, 'period_start' => '2026-11-16',
        'metrics_snapshot' => ['ceo' => ['headline' => '有快照的一週']]]);
    Report::factory()->create(['type' => ReportType::WeeklyCompany, 'period_start' => '2026-11-23', 'metrics_snapshot' => []]);
    $team = app(AgentTeam::class);

    expect($team->card(AgentRole::Ceo)['headline'])->toBe('有快照的一週');
    expect($team->card(AgentRole::Ceo)['report']->is($team->ceoSummary()['report']))->toBeTrue();
});

it('lists history and one agent’s recent writes only', function () {
    Report::factory()->create(['type' => ReportType::AgentBrief, 'agent' => 'cfo', 'period_start' => '2026-11-16']);
    Report::factory()->create(['type' => ReportType::AgentBrief, 'agent' => 'cfo', 'period_start' => '2026-11-23']);
    Report::factory()->create(['type' => ReportType::AgentBrief, 'agent' => 'coo', 'period_start' => '2026-11-23']);
    Insight::factory()->create(['agent' => 'cfo', 'title' => 'cfo 的']);
    Insight::factory()->create(['agent' => 'coo', 'title' => 'coo 的']);
    $old = Insight::factory()->create(['agent' => 'cfo', 'title' => '很舊']);
    $old->forceFill(['created_at' => now()->subDays(30)])->save();
    $team = app(AgentTeam::class);

    expect($team->history(AgentRole::Cfo))->toHaveCount(2)->first()->period_start->toDateString()->toBe('2026-11-23');
    $titles = $team->writtenBy(AgentRole::Cfo)->pluck('title');
    expect($titles)->toContain('cfo 的')->not->toContain('coo 的')->not->toContain('很舊');
});
