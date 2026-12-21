<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class IpRule extends Model
{
    public const CACHE_KEY = 'gog.ip_rules.active';

    protected $fillable = [
        'ip_address',
        'label',
        'tailscale_device_id',
        'status',
        'reason',
        'expires_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => static::flushCache());
        static::deleted(fn () => static::flushCache());
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return array<int, array{ip_address: string, status: string, expires_at: int|null}>
     */
    public static function cachedActive(): array
    {
        return Cache::remember(self::CACHE_KEY, now()->addMinute(), function () {
            return static::query()
                ->where(function ($query) {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now());
                })
                ->get(['ip_address', 'status', 'expires_at'])
                ->map(fn (self $rule) => [
                    'ip_address' => $rule->ip_address,
                    'status' => $rule->status,
                    'expires_at' => $rule->expires_at?->timestamp,
                ])
                ->all();
        });
    }

    public static function flushCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
