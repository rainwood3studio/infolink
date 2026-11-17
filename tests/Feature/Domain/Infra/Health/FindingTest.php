<?php

use App\Domain\Infra\Health\Finding;
use App\Enums\FindingLevel;
use App\Enums\HealthStatus;

test('a finding survives a toArray / fromArray round trip', function () {
    $finding = new Finding('journal', FindingLevel::Warning, 'journal errors up', 120.0, 30.5, 2);

    expect(Finding::fromArray($finding->toArray()))->toEqual($finding)
        ->and($finding->toArray())->toBe([
            'key' => 'journal', 'level' => 'warning', 'title' => 'journal errors up',
            'value' => 120.0, 'baseline' => 30.5, 'streak_days' => 2,
        ]);
});

test('a finding with defaults round trips', function () {
    $finding = new Finding('ssh', FindingLevel::Notice, 'x');

    expect(Finding::fromArray($finding->toArray()))->toEqual($finding)
        ->and($finding->streakDays)->toBe(1);
});

test('the status is the worst finding level', function () {
    $n = new Finding('a', FindingLevel::Notice, 't');
    $w = new Finding('b', FindingLevel::Warning, 't');
    $c = new Finding('c', FindingLevel::Critical, 't');

    expect(HealthStatus::fromFindings([]))->toBe(HealthStatus::Ok)
        ->and(HealthStatus::fromFindings([$n]))->toBe(HealthStatus::Ok)
        ->and(HealthStatus::fromFindings([$n, $w]))->toBe(HealthStatus::Warning)
        ->and(HealthStatus::fromFindings([$w, $c]))->toBe(HealthStatus::Critical)
        ->and(HealthStatus::fromFindings([$w->toArray(), $c->toArray()]))->toBe(HealthStatus::Critical);
});

test('health enums have labels and colors', function () {
    expect(HealthStatus::Critical->getLabel())->toBe('異常')
        ->and(HealthStatus::Ok->getColor())->toBe('success')
        ->and(HealthStatus::Stopped->getColor())->toBe('gray');
});
