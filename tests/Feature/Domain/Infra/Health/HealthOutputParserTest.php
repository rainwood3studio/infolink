<?php

use App\Domain\Infra\Health\HealthOutputParser;
use App\Domain\Infra\Health\UnparseableOutput;

const HEALTH_KEYS = ['journal_err', 'oom', 'kernel_err', 'ssh_fail', 'ssh_login', 'docker', 'nginx_5xx', 'failed_units', 'reboot_required', 'snapshot'];

function healthFixture(string $name): string
{
    return trim(file_get_contents(base_path("tests/Fixtures/health/{$name}.json")));
}

it('parses a full ubuntu output', function () {
    $metrics = (new HealthOutputParser)->parse(healthFixture('ubuntu-full'));

    expect($metrics['ssh_fail']['count'])->toBe(350)
        ->and($metrics['docker'][0]['dies'])->toBe(4)
        ->and($metrics['snapshot']['mem_pct'])->toBe(63.2);
});

it('parses a minimal host with every optional key null', function () {
    $metrics = (new HealthOutputParser)->parse(healthFixture('minimal'));

    foreach (HEALTH_KEYS as $key) {
        expect($metrics)->toHaveKey($key);
        if ($key !== 'snapshot') {
            expect($metrics[$key])->toBeNull();
        }
    }
    expect($metrics['snapshot'])->not->toBeNull();
});

it('ignores noise before the json line', function () {
    $metrics = (new HealthOutputParser)->parse("Welcome\n".healthFixture('minimal')."\n");

    expect($metrics['snapshot']['mem_pct'])->toBe(10.0);
});

it('throws on output without json', function () {
    $parser = new HealthOutputParser;

    expect(fn () => $parser->parse('bash: error'))->toThrow(UnparseableOutput::class);
});

it('redacts secrets in every sample field', function () {
    $hex = str_repeat('ab12', 10);
    $json = json_encode([
        'journal_err' => ['count' => 2, 'top' => [['msg' => 'jwtSecret=abc123 boot', 'n' => 1], ['msg' => 'Authorization: Bearer xyz', 'n' => 1]]],
        'kernel_err' => ['count' => 1, 'samples' => ["dump {$hex} end"]],
        'nginx_5xx' => ['count' => 1, 'top_uris' => [['uri' => '/x?token=abcdef', 'n' => 1]]],
    ]);

    $metrics = (new HealthOutputParser)->parse($json);

    expect($metrics['journal_err']['top'][0]['msg'])->toBe('jwtSecret=*** boot')
        ->and($metrics['journal_err']['top'][1]['msg'])->toBe('Authorization: ***')
        ->and($metrics['kernel_err']['samples'][0])->toContain('***')->not->toContain($hex)
        ->and($metrics['nginx_5xx']['top_uris'][0]['uri'])->toBe('/x?token=***');
});

it('keeps ordinary long URI paths but redacts a long token segment', function () {
    $token = str_repeat('Ab1', 12);
    $json = json_encode(['nginx_5xx' => ['count' => 2, 'top_uris' => [
        ['uri' => '/api/v1/customers/orders/export/list?x=1', 'n' => 1],
        ['uri' => "/reset/{$token}", 'n' => 1],
    ]]]);

    $uris = (new HealthOutputParser)->parse($json)['nginx_5xx']['top_uris'];

    expect($uris[0]['uri'])->toBe('/api/v1/customers/orders/export/list?x=1')
        ->and($uris[1]['uri'])->toBe('/reset/***');
});

it('redacts quoted JSON-style secrets and quoted values with spaces', function () {
    $json = json_encode(['journal_err' => ['count' => 2, 'top' => [
        ['msg' => 'config {"jwtSecret":"tcsb_app_short"} loaded', 'n' => 1],
        ['msg' => 'login password: "abc def" rejected', 'n' => 1],
    ]]]);

    $top = (new HealthOutputParser)->parse($json)['journal_err']['top'];

    expect($top[0]['msg'])->toBe('config {"jwtSecret":"***"} loaded')->not->toContain('tcsb_app_short')
        ->and($top[1]['msg'])->not->toContain('abc')->toContain('password: "***');
});
