<?php

use App\Enums\AgentRole;
use App\Enums\ReportType;
use App\Enums\Source;
use App\Mcp\Servers\InfolinkServer;
use App\Mcp\Tools\GetReport;
use App\Mcp\Tools\ListReports;
use App\Mcp\Tools\SaveReport;
use App\Models\Report;

test('save_report stores a periodic report and upserts it by type and period', function () {
    $arguments = [
        'type' => 'weekly_company',
        'period_start' => '2026-09-24',
        'title' => '第 39 週營運回顧',
        'body' => "## 摘要\n\n驗證中堆積 58 筆。",
        'metrics_snapshot' => ['delivery.verifying.others' => 58],
        'vault_ref' => '03.Business/INFOLINK/週報/2026-W39.md',
        'notify' => true,
    ];

    InfolinkServer::actingAs(mcpUser(['write']))
        ->tool(SaveReport::class, $arguments)
        ->assertOk()
        ->assertSee(['"result":"created"', '"period_start":"2026-09-21"', '"period_end":"2026-09-27"', '"external_key":"weekly_company:2026-09-21"', '"notify":true']);

    InfolinkServer::actingAs(mcpUser(['write']))
        ->tool(SaveReport::class, [...$arguments, 'period_start' => '2026-09-21', 'title' => '第 39 週營運回顧（修訂）'])
        ->assertOk()
        ->assertSee('"result":"updated"');

    $report = Report::query()->sole();

    expect($report->title)->toBe('第 39 週營運回顧（修訂）')
        ->and($report->type)->toBe(ReportType::WeeklyCompany)
        ->and($report->metrics_snapshot)->toBe(['delivery.verifying.others' => 58])
        ->and($report->notify)->toBeTrue()
        ->and($report->source)->toBe(Source::Claude)
        ->and($report->actor)->toBe('claude-cli');
});

test('monthly reports are keyed by the first of the month', function () {
    InfolinkServer::actingAs(mcpUser(['write']))
        ->tool(SaveReport::class, ['type' => 'monthly_finance', 'period_start' => '2026-09-15', 'title' => '9 月月結', 'body' => 'x'])
        ->assertOk()
        ->assertSee(['"period_start":"2026-09-01"', '"period_end":"2026-09-30"']);
});

test('adhoc reports upsert by external key when given and are otherwise always new', function () {
    $adhoc = ['type' => 'adhoc', 'period_start' => '2026-09-26', 'title' => '長照延到 11 月的影響', 'body' => 'x'];

    InfolinkServer::actingAs(mcpUser(['write']))->tool(SaveReport::class, [...$adhoc, 'external_key' => 'what-if:長照-11月'])->assertOk();
    InfolinkServer::actingAs(mcpUser(['write']))->tool(SaveReport::class, [...$adhoc, 'external_key' => 'what-if:長照-11月'])->assertOk()->assertSee('"result":"updated"');

    expect(Report::query()->count())->toBe(1);

    InfolinkServer::actingAs(mcpUser(['write']))->tool(SaveReport::class, $adhoc)->assertOk();
    InfolinkServer::actingAs(mcpUser(['write']))->tool(SaveReport::class, $adhoc)->assertOk();

    expect(Report::query()->count())->toBe(3);
});

test('save_report validates input with actionable messages', function () {
    InfolinkServer::actingAs(mcpUser(['write']))
        ->tool(SaveReport::class, ['type' => 'weekly', 'title' => 'x', 'metrics_snapshot' => 'cash 1m'])
        ->assertHasErrors(['type must be one of: daily_brief', 'Pass `period_start`', 'Pass the report `body`', 'metrics_snapshot must be a JSON object']);
});

it('keeps one agent brief per agent per week', function () {
    $tool = fn (string $agent, string $body) => InfolinkServer::actingAs(mcpUser(['read', 'write']))
        ->tool(SaveReport::class, ['type' => 'agent_brief', 'agent' => $agent, 'period_start' => '2026-11-26', 'title' => 't', 'body' => $body]);
    $tool('cfo', 'v1')->assertOk();
    $tool('coo', 'coo')->assertOk();
    $tool('cfo', 'v2')->assertOk();

    expect(Report::where('type', 'agent_brief')->count())->toBe(2);
    expect(Report::where('agent', 'cfo')->sole())
        ->body->toBe('v2')
        ->period_start->toDateString()->toBe('2026-11-23')
        ->external_key->toBe('agent_brief:cfo:2026-11-23');
});

it('requires a known agent for agent briefs', function (array $args, string $message) {
    InfolinkServer::actingAs(mcpUser(['read', 'write']))
        ->tool(SaveReport::class, ['type' => 'agent_brief', 'period_start' => '2026-11-23', 'title' => 't', 'body' => 'b', ...$args])
        ->assertHasErrors([$message]);
})->with([
    'missing' => [[], 'agent'],
    'unknown' => [['agent' => 'cmo'], 'chairman, ceo, cfo, coo, cto, cso'],
]);

it('normalises board_monthly to the 1st and keeps other keys unchanged', function () {
    InfolinkServer::actingAs(mcpUser(['write']))
        ->tool(SaveReport::class, ['type' => 'board_monthly', 'agent' => 'chairman', 'period_start' => '2026-11-18', 'title' => 't', 'body' => 'b'])
        ->assertOk();
    InfolinkServer::actingAs(mcpUser(['write']))
        ->tool(SaveReport::class, ['type' => 'weekly_company', 'agent' => 'ceo', 'period_start' => '2026-11-26', 'title' => 't', 'body' => 'b'])
        ->assertOk();

    $board = Report::where('type', 'board_monthly')->sole();
    expect($board->period_start->toDateString())->toBe('2026-11-01')
        ->and($board->period_end->toDateString())->toBe('2026-11-30')
        ->and($board->agent)->toBe(AgentRole::Chairman)
        ->and($board->external_key)->toBe('board_monthly:2026-11-01')
        ->and(Report::where('type', 'weekly_company')->sole()->external_key)->toBe('weekly_company:2026-11-23');
});

it('filters and presents reports by agent', function () {
    foreach (['cfo', 'coo'] as $agent) {
        InfolinkServer::actingAs(mcpUser(['write']))
            ->tool(SaveReport::class, ['type' => 'agent_brief', 'agent' => $agent, 'period_start' => '2026-11-23', 'title' => $agent, 'body' => 'b'])
            ->assertOk();
    }

    InfolinkServer::actingAs(mcpUser(['read']))
        ->tool(ListReports::class, ['agent' => 'cfo'])
        ->assertOk()
        ->assertSee(['"returned":1', '"agent":"cfo"'])
        ->assertDontSee('"agent":"coo"');

    InfolinkServer::actingAs(mcpUser(['read']))
        ->tool(GetReport::class, ['id' => Report::where('agent', 'coo')->value('id')])
        ->assertOk()
        ->assertSee('"agent":"coo"');
});
