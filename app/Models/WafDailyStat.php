<?php

namespace App\Models;

use App\Enums\HealthStatus;
use Database\Factories\WafDailyStatFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One web ACL's request totals, per-rule breakdown and top offenders for one day.
 */
#[Fillable([
    'account', 'scope', 'region', 'web_acl', 'date', 'allowed', 'blocked', 'counted',
    'rules', 'top', 'findings', 'status',
])]
class WafDailyStat extends Model
{
    /** @use HasFactory<WafDailyStatFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'allowed' => 'integer',
            'blocked' => 'integer',
            'counted' => 'integer',
            'rules' => 'array',
            'top' => 'array',
            'findings' => 'array',
            'status' => HealthStatus::class,
        ];
    }
}
