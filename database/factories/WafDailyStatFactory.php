<?php

namespace Database\Factories;

use App\Enums\HealthStatus;
use App\Models\WafDailyStat;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WafDailyStat>
 */
class WafDailyStatFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account' => 'EC',
            'scope' => 'REGIONAL',
            'region' => 'ap-northeast-1',
            'web_acl' => 'acl-'.fake()->unique()->word(),
            'date' => today()->subDay(),
            'allowed' => fake()->numberBetween(1000, 100000),
            'blocked' => fake()->numberBetween(0, 500),
            'counted' => 0,
            'rules' => [],
            'top' => ['ips' => [], 'countries' => [], 'uris' => [], 'rules' => []],
            'findings' => [],
            'status' => HealthStatus::Ok,
        ];
    }
}
