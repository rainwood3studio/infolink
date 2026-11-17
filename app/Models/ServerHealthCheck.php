<?php

namespace App\Models;

use App\Enums\HealthStatus;
use Database\Factories\ServerHealthCheckFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The result of one daily health check of one server: raw metrics, derived findings and overall status.
 */
#[Fillable(['server_id', 'checked_at', 'status', 'metrics', 'findings', 'error'])]
class ServerHealthCheck extends Model
{
    /** @use HasFactory<ServerHealthCheckFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'checked_at' => 'datetime',
            'status' => HealthStatus::class,
            'metrics' => 'array',
            'findings' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
