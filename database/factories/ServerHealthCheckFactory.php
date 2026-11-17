<?php

namespace Database\Factories;

use App\Enums\HealthStatus;
use App\Models\Server;
use App\Models\ServerHealthCheck;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServerHealthCheck>
 */
class ServerHealthCheckFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'checked_at' => now()->startOfSecond(),
            'status' => HealthStatus::Ok,
            'metrics' => [],
            'findings' => [],
            'error' => null,
        ];
    }
}
