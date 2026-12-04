<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    use HasFactory;

    protected $fillable = ['key', 'value'];

    /**
     * Cache TTL: 60 minutes.
     * All settings are small key-value strings — safe to cache as one hash.
     */
    private const CACHE_KEY = 'settings:all';
    private const CACHE_TTL = 3600; // seconds

    /**
     * Get a single setting value with a cache layer.
     * Falls back to $default when the key does not exist in the database.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $all = static::allCached();

        return $all[$key] ?? $default;
    }

    /**
     * Return all settings as a key→value array, served from cache.
     *
     * @return array<string, string>
     */
    public static function allCached(): array
    {
        return Cache::remember(static::CACHE_KEY, static::CACHE_TTL, function () {
            return static::query()->pluck('value', 'key')->all();
        });
    }

    /**
     * Flush the settings cache. Called automatically after any save/delete.
     */
    public static function flushCache(): void
    {
        Cache::forget(static::CACHE_KEY);
    }

    // ── Eloquent event hooks ──────────────────────────────────────────────────

    protected static function booted(): void
    {
        $flush = fn () => static::flushCache();

        static::saved($flush);
        static::deleted($flush);
    }
}
