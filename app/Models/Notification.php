<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Notification extends Model
{
    protected $fillable = [
        'user_id', 'kind', 'source_id', 'title', 'body', 'read_at',
    ];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
        ];
    }

    // ── Relations ──────────────────────────────────────────────────────────

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // ── Scopes ─────────────────────────────────────────────────────────────

    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('read_at');
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    public function markRead(): void
    {
        if ($this->read_at === null) {
            $this->update(['read_at' => now()]);
        }
    }

    /**
     * Deliver a notification to a user, skipping duplicates.
     * Uses updateOrCreate so re-approval/re-announcement updates the body
     * and resets read state.
     */
    public static function deliver(
        int $userId,
        string $kind,
        int $sourceId,
        string $title,
        string $body,
    ): self {
        return static::updateOrCreate(
            ['user_id' => $userId, 'kind' => $kind, 'source_id' => $sourceId],
            ['title' => $title, 'body' => $body, 'read_at' => null, 'created_at' => now(), 'updated_at' => now()],
        );
    }
}
