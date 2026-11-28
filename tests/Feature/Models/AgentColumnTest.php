<?php

use App\Enums\AgentRole;
use App\Models\ActionItem;
use App\Models\Insight;
use App\Models\Report;

it('stores and casts the agent on reports, insights and action items', function () {
    $report = Report::factory()->create(['agent' => AgentRole::Cfo]);
    expect($report->fresh()->agent)->toBe(AgentRole::Cfo);
    expect(Insight::factory()->create(['agent' => 'coo'])->fresh()->agent)->toBe(AgentRole::Coo);
    expect(ActionItem::factory()->create()->fresh()->agent)->toBeNull();
});
