<?php

use App\Mcp\Prompts\BoardMonthlyReview;
use App\Mcp\Servers\InfolinkServer;

beforeEach(fn () => $this->travelTo('2026-12-02 09:30:00'));

it('reviews last month as chairman 鎮遠', function () {
    InfolinkServer::actingAs(mcpUser())->prompt(BoardMonthlyReview::class)
        ->assertOk()
        ->assertSee(['鎮遠', 'type: weekly_company', 'type: monthly_finance', 'type: board_monthly', 'agent: chairman', 'period_start: 2026-11-01', '"questions"', '剛好 3 個', 'to: 2026-10-31', 'limit: 1', 'limit: 10', 'from: 2026-08-01', 'keys', 'list_metric_definitions'])
        ->assertSee('不要 `raise_insight`');
});

it('accepts an explicit month', function () {
    InfolinkServer::actingAs(mcpUser())->prompt(BoardMonthlyReview::class, ['month' => '2026-09'])
        ->assertOk()
        ->assertSee('period_start: 2026-09-01');
});

it('rejects an invalid month', function () {
    InfolinkServer::actingAs(mcpUser())->prompt(BoardMonthlyReview::class, ['month' => '2026-13'])->assertHasErrors();
    InfolinkServer::actingAs(mcpUser())->prompt(BoardMonthlyReview::class, ['month' => 'last month'])->assertHasErrors();
});

it('stays read-only even at L1', function () {
    config(['infolink.agents.permission' => 'L1']);
    InfolinkServer::actingAs(mcpUser())->prompt(BoardMonthlyReview::class)
        ->assertSee('不要 `raise_insight`');
});

it('asks for an overall board status', function () {
    InfolinkServer::actingAs(mcpUser())->prompt(BoardMonthlyReview::class)
        ->assertSee(['"status": "red|yellow|green"', '必須剛好是 `red`、`yellow`、`green` 三者之一']);
});
