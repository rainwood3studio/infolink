<?php

use App\Enums\AgentRole;

it('names the six V2 agents', function () {
    expect(array_map(fn ($a) => $a->getLabel(), AgentRole::cases()))->toBe([
        '鎮遠 · 董事長', '啟航 · CEO 執行長', '金算 · CFO 財務長',
        '如期 · COO 營運長', '鐵衛 · CTO 技術長', '拓客 · CSO 業務長',
    ]);
    expect(AgentRole::briefWriters())->toBe([AgentRole::Cfo, AgentRole::Coo, AgentRole::Cto, AgentRole::Cso]);
    expect(AgentRole::Cfo->initial())->toBe('金');
    expect(AgentRole::Cfo->tools())->toContain('list_receivables');
});

it('gives each agent its badge colour', function () {
    expect(array_map(fn ($a) => $a->hex(), AgentRole::cases()))->toBe([
        '#334155', '#1e3a8a', '#047857', '#b45309', '#0f766e', '#be185d',
    ]);
});
