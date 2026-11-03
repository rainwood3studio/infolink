<?php

namespace App\Models;

use App\Models\Concerns\HasSource;
use Database\Factories\TrackedIssueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Redmine issue Kenneth wants to follow until it is closed (重點追蹤). `notes` holds why it matters.
 * A closed issue stays on the list until tracking is stopped (`stopped_at`); stopping never deletes the row,
 * and tracking the same issue again clears `stopped_at`.
 */
#[Fillable(['issue_id', 'target_date', 'stopped_at'])]
class TrackedIssue extends Model
{
    /** @use HasFactory<TrackedIssueFactory> */
    use HasFactory, HasSource;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'issue_id' => 'integer',
            'target_date' => 'date',
            'stopped_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<RedmineIssue, $this>
     */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(RedmineIssue::class, 'issue_id')->withTrashed();
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('stopped_at');
    }

    public function isActive(): bool
    {
        return $this->stopped_at === null;
    }
}
