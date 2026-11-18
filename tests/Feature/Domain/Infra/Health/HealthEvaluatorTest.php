<?php

use App\Domain\Infra\Health\Finding;
use App\Domain\Infra\Health\HealthEvaluator;
use App\Enums\FindingLevel;

function evalMetrics(array $overrides = []): array
{
    return array_merge(array_fill_keys(
        ['journal_err', 'oom', 'kernel_err', 'ssh_fail', 'ssh_login', 'docker', 'nginx_5xx', 'failed_units', 'reboot_required', 'snapshot'],
        null,
    ), $overrides);
}

function journalHistory(array $counts): array
{
    return array_map(fn ($c) => evalMetrics(['journal_err' => ['count' => $c, 'top' => []]]), $counts);
}

function findingByKey(array $findings, string $key): ?Finding
{
    foreach ($findings as $f) {
        if ($f->key === $key) {
            return $f;
        }
    }

    return null;
}

it('skips baseline comparison with fewer than 3 prior checks', function () {
    $metrics = evalMetrics(['journal_err' => ['count' => 10000, 'top' => []]]);

    expect(findingByKey((new HealthEvaluator)->evaluateServer($metrics, journalHistory([20, 20]), []), 'journal'))->toBeNull();
});

it('flags journal at 3x baseline above the floor', function () {
    $history = journalHistory([20, 20, 20]);
    $ev = new HealthEvaluator;

    $hit = findingByKey($ev->evaluateServer(evalMetrics(['journal_err' => ['count' => 60, 'top' => []]]), $history, []), 'journal');
    $miss = findingByKey($ev->evaluateServer(evalMetrics(['journal_err' => ['count' => 59, 'top' => []]]), $history, []), 'journal');

    expect($hit->level)->toBe(FindingLevel::Warning)
        ->and($hit->title)->toBe('journal 錯誤 60（平時 20，3.0×）')
        ->and($hit->value)->toBe(60.0)
        ->and($hit->baseline)->toBe(20.0)
        ->and($miss)->toBeNull();
});

it('floor wins over a tiny baseline', function () {
    $history = journalHistory([1, 1, 1]);
    $ev = new HealthEvaluator;

    expect(findingByKey($ev->evaluateServer(evalMetrics(['journal_err' => ['count' => 49, 'top' => []]]), $history, []), 'journal'))->toBeNull()
        ->and(findingByKey($ev->evaluateServer(evalMetrics(['journal_err' => ['count' => 50, 'top' => []]]), $history, []), 'journal')->level)->toBe(FindingLevel::Warning)
        ->and(findingByKey($ev->evaluateServer(evalMetrics(['journal_err' => ['count' => 149, 'top' => []]]), $history, []), 'journal')->level)->toBe(FindingLevel::Warning)
        ->and(findingByKey($ev->evaluateServer(evalMetrics(['journal_err' => ['count' => 150, 'top' => []]]), $history, []), 'journal')->level)->toBe(FindingLevel::Critical);
});

it('uses a zero mean title and ignores null history entries', function () {
    $history = [...journalHistory([0, 0, 0]), evalMetrics()];
    $f = findingByKey((new HealthEvaluator)->evaluateServer(evalMetrics(['journal_err' => ['count' => 50, 'top' => []]]), $history, []), 'journal');

    expect($f->title)->toBe('journal 錯誤 50（平時 0）');
});

it('ssh login from allowlisted and private ips is fine, others are critical', function () {
    $metrics = evalMetrics(['ssh_login' => [
        ['user' => 'ubuntu', 'ip' => '211.72.1.43', 'n' => 1],
        ['user' => 'ubuntu', 'ip' => '172.31.1.5', 'n' => 1],
        ['user' => 'ubuntu', 'ip' => '127.0.0.1', 'n' => 1],
        ['user' => 'ubuntu', 'ip' => '::1', 'n' => 1],
        ['user' => 'root', 'ip' => '220.134.215.127', 'n' => 1],
    ]]);

    $findings = (new HealthEvaluator)->evaluateServer($metrics, [], []);

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->key)->toBe('ssh_login:220.134.215.127')
        ->and($findings[0]->level)->toBe(FindingLevel::Critical)
        ->and($findings[0]->title)->toBe('非白名單 IP 登入 root ← 220.134.215.127');
});

it('kernel errors are critical and not double reported', function () {
    $history = array_map(fn () => evalMetrics(['kernel_err' => ['count' => 0, 'samples' => []]]), range(1, 3));
    $findings = (new HealthEvaluator)->evaluateServer(evalMetrics(['kernel_err' => ['count' => 2, 'samples' => []]]), $history, []);

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->key)->toBe('kernel_io')
        ->and($findings[0]->level)->toBe(FindingLevel::Critical)
        ->and($findings[0]->title)->toBe('kernel 錯誤 2 次');
});

it('oom escalates at 3', function () {
    $ev = new HealthEvaluator;
    $two = $ev->evaluateServer(evalMetrics(['oom' => ['count' => 2, 'procs' => ['java', 'php']]]), [], []);
    $three = $ev->evaluateServer(evalMetrics(['oom' => ['count' => 3, 'procs' => ['java']]]), [], []);

    expect($two[0]->level)->toBe(FindingLevel::Warning)
        ->and($two[0]->title)->toBe('OOM kill 2 次（java,php）')
        ->and($three[0]->level)->toBe(FindingLevel::Critical);
});

it('container restarting, unhealthy or dying 3 times is a warning', function () {
    $metrics = evalMetrics(['docker' => [
        ['name' => 'a', 'state' => 'restarting', 'health' => null, 'dies' => 0],
        ['name' => 'b', 'state' => 'running', 'health' => 'unhealthy', 'dies' => 0],
        ['name' => 'c', 'state' => 'running', 'health' => 'healthy', 'dies' => 3],
        ['name' => 'd', 'state' => 'running', 'health' => 'healthy', 'dies' => 2],
    ]]);

    $findings = (new HealthEvaluator)->evaluateServer($metrics, [], []);

    expect(array_map(fn ($f) => $f->key, $findings))->toBe(['container:a', 'container:b', 'container:c'])
        ->and($findings[0]->level)->toBe(FindingLevel::Warning)
        ->and($findings[0]->title)->toBe('容器 a restarting')
        ->and($findings[1]->title)->toBe('容器 b unhealthy')
        ->and($findings[2]->title)->toBe('容器 c 重啟 3 次');
});

it('reports failed units, reboot and memory', function () {
    $metrics = evalMetrics([
        'failed_units' => ['x.service', 'y.service'],
        'reboot_required' => ['required' => true, 'since_days' => 14],
        'snapshot' => ['uptime_days' => 1.0, 'load' => [0, 0, 0], 'mem_pct' => 91.0, 'swap_pct' => 5.0],
    ]);
    $ev = new HealthEvaluator;
    $findings = $ev->evaluateServer($metrics, [], []);

    expect(array_map(fn ($f) => $f->key, $findings))->toBe(['failed_units', 'memory', 'reboot'])
        ->and(findingByKey($findings, 'failed_units')->title)->toBe('failed 服務：x.service,y.service')
        ->and(findingByKey($findings, 'reboot')->level)->toBe(FindingLevel::Notice)
        ->and(findingByKey($findings, 'reboot')->title)->toBe('待重開機 14 天')
        ->and(findingByKey($findings, 'memory')->title)->toBe('記憶體 91% / swap 5%');

    $quiet = evalMetrics([
        'reboot_required' => ['required' => true, 'since_days' => 13],
        'snapshot' => ['uptime_days' => 1.0, 'load' => [0, 0, 0], 'mem_pct' => 50.0, 'swap_pct' => 89.9],
    ]);
    expect($ev->evaluateServer($quiet, [], []))->toBe([]);
});

it('streak increments from yesterday\'s finding with the same key', function () {
    $metrics = evalMetrics(['failed_units' => ['x.service']]);
    $ev = new HealthEvaluator;

    expect($ev->evaluateServer($metrics, [], [['key' => 'failed_units', 'streak_days' => 2]])[0]->streakDays)->toBe(3)
        ->and($ev->evaluateServer($metrics, [], [new Finding('failed_units', FindingLevel::Warning, 't', null, null, 4)])[0]->streakDays)->toBe(5)
        ->and($ev->evaluateServer($metrics, [], [['key' => 'other', 'streak_days' => 2]])[0]->streakDays)->toBe(1);
});

it('orders findings by level then key', function () {
    $metrics = evalMetrics([
        'failed_units' => ['x'],
        'oom' => ['count' => 1, 'procs' => ['a']],
        'kernel_err' => ['count' => 1, 'samples' => []],
        'reboot_required' => ['required' => true, 'since_days' => 20],
    ]);

    expect(array_map(fn ($f) => $f->key, (new HealthEvaluator)->evaluateServer($metrics, [], [])))
        ->toBe(['kernel_io', 'failed_units', 'oom', 'reboot']);
});

it('waf blocked spike, allowed spike and allowed drop', function () {
    $ev = new HealthEvaluator;
    $blockedHistory = array_fill(0, 3, ['allowed' => 50000, 'blocked' => 1000]);

    $blocked = $ev->evaluateWaf(['allowed' => 50000, 'blocked' => 9300], $blockedHistory, []);
    $drop = $ev->evaluateWaf(['allowed' => 10000, 'blocked' => 1000], $blockedHistory, []);
    $spike = $ev->evaluateWaf(['allowed' => 150000, 'blocked' => 1000], $blockedHistory, []);
    $normal = $ev->evaluateWaf(['allowed' => 50000, 'blocked' => 1000], $blockedHistory, []);

    expect(findingByKey($blocked, 'waf_blocked')->level)->toBe(FindingLevel::Warning)
        ->and(findingByKey($blocked, 'waf_blocked')->title)->toBe('WAF 封鎖 9300（平時 1000，9.3×）')
        ->and(findingByKey($drop, 'allowed_drop')->level)->toBe(FindingLevel::Warning)
        ->and(findingByKey($spike, 'allowed_spike')->level)->toBe(FindingLevel::Warning)
        ->and($normal)->toBe([])
        ->and($ev->evaluateWaf(['allowed' => 1, 'blocked' => 0], array_fill(0, 3, ['allowed' => 99, 'blocked' => 0]), []))->toBe([]);
});

it('all null metrics produce no findings', function () {
    expect((new HealthEvaluator)->evaluateServer(evalMetrics(), journalHistory([1, 2, 3]), []))->toBe([])
        ->and((new HealthEvaluator)->evaluateWaf(['allowed' => null, 'blocked' => null], [], []))->toBe([]);
});

it('ignores failed units on the ignore list', function () {
    $ev = app(\App\Domain\Infra\Health\HealthEvaluator::class);

    expect($ev->evaluateServer(evalMetrics(['failed_units' => ['getty@tty1.service']]), [], []))->toBe([])
        ->and($ev->evaluateServer(evalMetrics(['failed_units' => ['getty@tty1.service', 'apache2.service']]), [], [])[0]->title)
        ->toBe('failed 服務：apache2.service');
});
