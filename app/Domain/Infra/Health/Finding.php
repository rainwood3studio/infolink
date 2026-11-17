<?php

namespace App\Domain\Infra\Health;

use App\Enums\FindingLevel;

/**
 * One anomaly (or notice) raised by a health check, stored as JSON on the check row.
 */
final readonly class Finding
{
    public function __construct(
        public string $key,
        public FindingLevel $level,
        public string $title,
        public ?float $value = null,
        public ?float $baseline = null,
        public int $streakDays = 1,
    ) {}

    /**
     * @return array{key: string, level: string, title: string, value: ?float, baseline: ?float, streak_days: int}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'level' => $this->level->value,
            'title' => $this->title,
            'value' => $this->value,
            'baseline' => $this->baseline,
            'streak_days' => $this->streakDays,
        ];
    }

    /**
     * @param  array<string, mixed>  $a
     */
    public static function fromArray(array $a): self
    {
        return new self(
            $a['key'],
            FindingLevel::from($a['level']),
            $a['title'],
            isset($a['value']) ? (float) $a['value'] : null,
            isset($a['baseline']) ? (float) $a['baseline'] : null,
            (int) ($a['streak_days'] ?? 1),
        );
    }
}
