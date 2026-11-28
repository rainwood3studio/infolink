<?php

use App\Enums\ReportType;
use App\Filament\Pages\AgentProfile;
use App\Models\Insight;
use App\Models\Report;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

it('shows one agent with its latest brief, history and tools', function () {
    Report::factory()->create(['type' => ReportType::AgentBrief, 'agent' => 'cfo', 'period_start' => '2026-11-16',
        'metrics_snapshot' => ['brief' => ['status' => 'yellow', 'headline' => '上週注意現金']]]);
    Report::factory()->create(['type' => ReportType::AgentBrief, 'agent' => 'cfo', 'period_start' => '2026-11-23',
        'body' => '## 內文 <b>x</b>',
        'metrics_snapshot' => ['brief' => ['status' => 'red', 'headline' => '長照期中款逾期', 'findings' => ['現金 3,180,000'], 'recommendations' => ['致電窗口']]]]);
    Insight::factory()->create(['agent' => 'cfo', 'title' => 'receivable-overdue:長照']);

    Livewire::withQueryParams(['agent' => 'cfo'])->test(AgentProfile::class)
        ->assertSeeInOrder(['金算', 'CFO 財務長', '需處理', '保守', 'W48', '長照期中款逾期'])
        ->assertSee(['list_receivables', '權限 L0', 'AGENT_TEAM_PERMISSION', 'W47', '現金 3,180,000', '致電窗口', 'receivable-overdue:長照'])
        ->assertDontSeeHtml('<b>x</b>');
});

it('renders agents without reports or with malformed snapshots', function () {
    Report::factory()->create(['type' => ReportType::BoardMonthly, 'agent' => 'chairman', 'period_start' => '2026-11-02',
        'metrics_snapshot' => ['board' => 'oops']]);

    Livewire::withQueryParams(['agent' => 'chairman'])->test(AgentProfile::class)->assertOk()->assertSee(['鎮遠', '沒有評估', '2026-11']);
    Livewire::withQueryParams(['agent' => 'cto'])->test(AgentProfile::class)->assertOk()->assertSee('尚未報告');
});

it('404s for an unknown agent', function () {
    $this->get(AgentProfile::getUrl(['agent' => 'cmo']))->assertNotFound();
});

it('uses the newest weekly_company with a ceo snapshot as the CEO latest without listing it twice', function () {
    Report::factory()->create(['type' => ReportType::WeeklyCompany, 'agent' => 'ceo', 'period_start' => '2026-11-09',
        'metrics_snapshot' => ['ceo' => ['status' => 'green', 'headline' => '更早的啟航']]]);
    Report::factory()->create(['type' => ReportType::WeeklyCompany, 'agent' => 'ceo', 'period_start' => '2026-11-16',
        'metrics_snapshot' => ['ceo' => ['status' => 'yellow', 'headline' => '較新的啟航']]]);
    Report::factory()->create(['type' => ReportType::WeeklyCompany, 'agent' => null, 'period_start' => '2026-11-23',
        'metrics_snapshot' => ['cash' => 1]]);

    $component = Livewire::withQueryParams(['agent' => 'ceo'])->test(AgentProfile::class)->assertOk();
    expect($component->viewData('latest')->period_start->toDateString())->toBe('2026-11-16');
    $history = $component->viewData('history');
    expect($history)->toHaveCount(1)
        ->and($history[0]['date'])->toBe('2026-11-09')
        ->and($history[0]['headline'])->toBe('更早的啟航');
});
