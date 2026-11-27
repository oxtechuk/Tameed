<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class BlockedIp extends Model
{
    protected $fillable = [
        'ip_address',
        'reason',
        'blocked_by',
        'attempts_count',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'attempts_count' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function blocker(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'blocked_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
        });
    }

    public static function cacheKey(string $ip): string
    {
        return "blocked_ip:{$ip}";
    }

    public static function isBlocked(string $ip): bool
    {
        if ($ip === '') {
            return false;
        }

        return (bool) Cache::remember(self::cacheKey($ip), now()->addMinutes(5), function () use ($ip) {
            return self::query()->where('ip_address', $ip)->active()->exists();
        });
    }

    public static function clearCache(string $ip): void
    {
        Cache::forget(self::cacheKey($ip));
        Cache::forget("login_failures:{$ip}");
    }
}
