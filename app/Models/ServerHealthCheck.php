<?php

namespace App\Models;

use App\Enums\HealthStatus;
use Carbon\CarbonInterface;
use Database\Factories\ServerHealthCheckFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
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

    /**
     * Only the newest check of each server within the given calendar day (app timezone).
     *
     * @param  Builder<ServerHealthCheck>  $query
     */
    public function scopeLatestPerServerOn(Builder $query, CarbonInterface $date): void
    {
        $start = $date->copy()->setTimezone(config('app.timezone'))->startOfDay();
        $end = $start->copy()->addDay();

        $query->whereIn('id', static::query()
            ->selectRaw('max(id)')
            ->where('checked_at', '>=', $start)
            ->where('checked_at', '<', $end)
            ->groupBy('server_id'));
    }
}
