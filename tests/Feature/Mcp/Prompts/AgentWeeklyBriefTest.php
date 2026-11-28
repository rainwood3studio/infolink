<?php

use App\Mcp\Prompts\AgentWeeklyBrief;
use App\Mcp\Servers\InfolinkServer;

beforeEach(fn () => $this->travelTo('2026-11-29 21:00:00'));

it('briefs each agent in its own voice and tools', function (string $agent, string $name, string $tool) {
    InfolinkServer::actingAs(mcpUser())->prompt(AgentWeeklyBrief::class, ['agent' => $agent])
        ->assertOk()
        ->assertSee([$name, $tool, 'get_briefing', "agent: {$agent}", 'type: agent_brief', 'period_start: 2026-11-23', '"brief"', '文豪']);
})->with([
    ['cfo', '金算', 'list_receivables'],
    ['coo', '如期', 'acceptance_queue'],
    ['cto', '鐵衛', 'dev_activity_summary'],
    ['cso', '拓客', 'list_deals'],
]);

it('looks up the previous brief strictly before this week', function () {
    InfolinkServer::actingAs(mcpUser())->prompt(AgentWeeklyBrief::class, ['agent' => 'cfo'])
        ->assertSee(['to: 2026-11-22', 'limit: 1']);
});

it('normalises the week argument to that week\'s Monday', function () {
    InfolinkServer::actingAs(mcpUser())->prompt(AgentWeeklyBrief::class, ['agent' => 'cfo', 'week' => '2026-12-02'])
        ->assertSee('period_start: 2026-11-30');
});

it('forbids insights and action items at L0 and allows them at L1', function () {
    config(['infolink.agents.permission' => 'L0']);
    InfolinkServer::actingAs(mcpUser())->prompt(AgentWeeklyBrief::class, ['agent' => 'cfo'])
        ->assertSee('本週權限 L0')->assertDontSee('本週權限 L1');
    config(['infolink.agents.permission' => 'L1']);
    InfolinkServer::actingAs(mcpUser())->prompt(AgentWeeklyBrief::class, ['agent' => 'cfo'])
        ->assertSee(['本週權限 L1', 'agent: cfo']);
});

it('treats unknown permission values as L0', function () {
    config(['infolink.agents.permission' => 'L9']);
    InfolinkServer::actingAs(mcpUser())->prompt(AgentWeeklyBrief::class, ['agent' => 'cfo'])
        ->assertSee('本週權限 L0');
});

it('rejects agents that do not write briefs', function (string $agent) {
    InfolinkServer::actingAs(mcpUser())->prompt(AgentWeeklyBrief::class, ['agent' => $agent])->assertHasErrors();
})->with(['ceo', 'chairman', 'cmo']);
