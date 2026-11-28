<?php

use App\Enums\ReportType;
use App\Filament\Pages\AgentProfile;
use App\Filament\Pages\AgentTeam as AgentTeamPage;
use App\Models\Report;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

it('explains itself before any agent has reported', function () {
    $this->get(AgentTeamPage::getUrl())->assertOk()->assertSee(['還沒有主管報告', '尚未報告', '權限 L0']);
});

it('shows the permission level from config', function () {
    config(['infolink.agents.permission' => 'L1']);

    Livewire::test(AgentTeamPage::class)->assertSee('權限 L1');
});

it('shows the CEO summary and every agent card in roster order', function () {
    Report::factory()->create(['type' => ReportType::WeeklyCompany, 'agent' => 'ceo', 'period_start' => '2026-11-23',
        'metrics_snapshot' => ['ceo' => [
            'headline' => '現金安全 <script>alert(1)</script>',
            'plan' => [['text' => '開發票', 'agent' => 'cfo'], ['text' => '催驗收', 'agent' => 'coo'], ['text' => '補測試', 'agent' => 'cto']],
            'decisions' => [['title' => 'A'], ['title' => 'B']],
        ]]]);
    Report::factory()->create(['type' => ReportType::AgentBrief, 'agent' => 'cfo', 'period_start' => '2026-11-23',
        'metrics_snapshot' => ['brief' => ['status' => 'red', 'headline' => '長照逾期']]]);
    Report::factory()->create(['type' => ReportType::AgentBrief, 'agent' => 'coo', 'period_start' => '2026-11-23',
        'metrics_snapshot' => ['brief' => ['status' => 'green']]]);

    Livewire::test(AgentTeamPage::class)
        ->assertSeeInOrder(['啟航', '現金安全', '需要你決定 · 2 件', '董事會', '鎮遠', '執行長', '啟航', '各部門主管', '金算', '需處理', '如期', '正常', '鐵衛', '拓客'])
        ->assertDontSeeHtml('<script>alert(1)</script>');
});

it('hides the decisions block when there are none and survives a malformed ceo snapshot', function () {
    Report::factory()->create(['type' => ReportType::WeeklyCompany, 'agent' => 'ceo', 'period_start' => '2026-11-23',
        'metrics_snapshot' => ['ceo' => ['headline' => '本週平穩', 'plan' => '亂寫', 'decisions' => 'nope']]]);

    Livewire::test(AgentTeamPage::class)->assertOk()->assertSee('本週平穩')->assertDontSee('需要你決定');
});

it('links every card to the agent profile', function () {
    Livewire::test(AgentTeamPage::class)
        ->assertSeeHtml('href="'.AgentProfile::getUrl(['agent' => 'cfo']).'"');
});
