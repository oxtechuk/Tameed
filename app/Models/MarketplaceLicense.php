<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Edition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A client project's license on the base project's module marketplace.
 * Only the SHA-256 of the key is stored; the plain key is shown once when issued.
 *
 * @property string $name
 * @property string $key_hash
 * @property string $key_prefix
 * @property ?string $domain
 * @property string $edition
 * @property ?list<string> $modules null = every module of the license's edition
 * @property bool $active
 */
class MarketplaceLicense extends Model
{
    public const KEY_PREFIX = 'skl_';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'key_hash',
        'key_prefix',
        'domain',
        'edition',
        'modules',
        'active',
        'expires_at',
        'last_seen_at',
        'last_ip',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['key_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'modules' => 'array',
            'active' => 'boolean',
            'expires_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * Create a license and return it with its plain key (never stored).
     *
     * @param  ?list<string>  $modules
     * @return array{0: self, 1: string}
     */
    public static function issue(string $name, string $edition = Edition::STANDARD, ?array $modules = null, ?string $domain = null, ?\DateTimeInterface $expiresAt = null): array
    {
        $plain = self::KEY_PREFIX.Str::random(40);

        $license = self::query()->create([
            'name' => $name,
            'key_hash' => self::hashKey($plain),
            'key_prefix' => substr($plain, 0, 12),
            'domain' => $domain,
            'edition' => $edition === Edition::ENTERPRISE ? Edition::ENTERPRISE : Edition::STANDARD,
            'modules' => $modules,
            'active' => true,
            'expires_at' => $expiresAt,
        ]);

        return [$license, $plain];
    }

    public static function hashKey(string $plain): string
    {
        return hash('sha256', trim($plain));
    }

    public static function findByKey(?string $plain): ?self
    {
        if ($plain === null || trim($plain) === '') {
            return null;
        }

        return self::query()->where('key_hash', self::hashKey($plain))->first();
    }

    public function isUsable(): bool
    {
        return $this->active && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    /**
     * May this license download the module? Enterprise modules need an enterprise license,
     * and a license limited to a module list only gets those modules.
     *
     * @param  array<string, mixed>  $module  module.json
     */
    public function allows(array $module): bool
    {
        if (($module['edition'] ?? null) === Edition::ENTERPRISE && $this->edition !== Edition::ENTERPRISE) {
            return false;
        }

        return $this->modules === null || in_array((string) $module['key'], $this->modules, true);
    }
}
