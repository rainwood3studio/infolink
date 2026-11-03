<?php

namespace Database\Factories;

use App\Models\RedmineIssue;
use App\Models\TrackedIssue;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TrackedIssue>
 */
class TrackedIssueFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'issue_id' => RedmineIssue::factory(),
            'target_date' => null,
            'stopped_at' => null,
        ];
    }

    public function stopped(): static
    {
        return $this->state(fn (): array => ['stopped_at' => now()]);
    }
}
