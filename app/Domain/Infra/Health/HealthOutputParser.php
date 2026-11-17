<?php

namespace App\Domain\Infra\Health;

/**
 * Parses the single JSON line printed by scripts/health/linux-health.sh and redacts every free-text sample.
 */
class HealthOutputParser
{
    public const SCRIPT_PATH = 'scripts/health/linux-health.sh';

    public const KEYS = [
        'journal_err', 'oom', 'kernel_err', 'ssh_fail', 'ssh_login',
        'docker', 'nginx_5xx', 'failed_units', 'reboot_required', 'snapshot',
    ];

    public function __construct(private readonly Redactor $redactor = new Redactor) {}

    /**
     * @return array<string, mixed>
     *
     * @throws UnparseableOutput
     */
    public function parse(string $stdout): array
    {
        $json = null;
        foreach (array_reverse(preg_split('/\R/', $stdout) ?: []) as $line) {
            $line = trim($line);
            if (str_starts_with($line, '{')) {
                $json = $line;
                break;
            }
        }

        if ($json === null) {
            throw new UnparseableOutput('No JSON line in health script output.');
        }

        $data = json_decode($json, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (! is_array($data)) {
            throw new UnparseableOutput('Health script JSON line is not valid: '.json_last_error_msg());
        }

        $metrics = [];
        foreach (self::KEYS as $key) {
            $metrics[$key] = $data[$key] ?? null;
        }

        $this->redactList($metrics['journal_err'], 'top', 'msg');
        $this->redactList($metrics['kernel_err'], 'samples', null);
        $this->redactList($metrics['nginx_5xx'], 'top_uris', 'uri');

        return $metrics;
    }

    /**
     * @param  array<string, mixed>|null  $section
     */
    private function redactList(?array &$section, string $list, ?string $field): void
    {
        if (! is_array($section) || ! is_array($section[$list] ?? null)) {
            return;
        }

        foreach ($section[$list] as $i => $item) {
            if ($field === null && is_string($item)) {
                $section[$list][$i] = $this->redactor->redact($item);
            } elseif ($field !== null && is_array($item) && is_string($item[$field] ?? null)) {
                $section[$list][$i][$field] = $this->redactor->redact($item[$field]);
            }
        }
    }
}
