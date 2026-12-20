<?php

declare(strict_types=1);

namespace App\Modules\MobileApp\Models;

use App\Models\Car;
use App\Models\Lead;
use App\Modules\MobileApp\Support\SaudiPhone;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * A customer registered in the mobile app (phone number verified by a one-time code).
 * Authenticated with Sanctum personal access tokens (Authorization: Bearer ...).
 */
class MobileCustomer extends Authenticatable
{
    use HasApiTokens;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_BLOCKED = 'blocked';

    protected $table = 'ma_customers';

    protected $fillable = ['name', 'phone', 'email', 'locale', 'status', 'lead_id', 'last_login_at', 'last_seen_at'];

    protected $hidden = ['remember_token'];

    protected function casts(): array
    {
        return [
            'last_login_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * The phone as the CRM stores it on leads and bookings (9665xxxxxxxx).
     */
    public function crmPhone(): string
    {
        return SaudiPhone::international($this->phone);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function devices(): HasMany
    {
        return $this->hasMany(MobileDevice::class, 'customer_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(MobileSession::class, 'customer_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MobileEvent::class, 'customer_id');
    }

    public function favoriteCars(): BelongsToMany
    {
        return $this->belongsToMany(Car::class, 'ma_favorites', 'customer_id', 'car_id')->withPivot('created_at');
    }
}
