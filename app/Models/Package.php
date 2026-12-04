<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class Package extends Model
{
    use HasFactory;

    public const RATE_TOKEN_REGEX = '/^[1-9]\d*[kKmMgG]$/';

    protected $fillable = [
        'code',
        'name',
        'description',
        'service_type',
        'mikrotik_profile_name',
        'speed_download_mbps',
        'speed_upload_mbps',
        'burst_enabled',
        'burst_limit_download',
        'burst_limit_upload',
        'burst_threshold_download',
        'burst_threshold_upload',
        'burst_time_download',
        'burst_time_upload',
        'priority',
        'min_limit_download',
        'min_limit_upload',
        'price',
        'tax_rate',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'speed_download_mbps' => 'integer',
            'speed_upload_mbps' => 'integer',
            'burst_enabled' => 'boolean',
            'burst_time_download' => 'integer',
            'burst_time_upload' => 'integer',
            'priority' => 'integer',
            'price' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public static function normalizeRateToken(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $clean = strtoupper(trim($value));

        return $clean === '' ? null : $clean;
    }

    public static function isValidRateToken(string $value): bool
    {
        return preg_match(self::RATE_TOKEN_REGEX, trim($value)) === 1;
    }

    /**
     * Convert a RouterOS rate token (e.g. 5250K, 11M, 1G) to Kbps (SI 1000-based).
     */
    public static function parseRateToKbps(string $value): int
    {
        $normalized = self::normalizeRateToken($value);
        if ($normalized === null || ! self::isValidRateToken($normalized)) {
            return 0;
        }

        $unit = substr($normalized, -1);
        $amount = (int) substr($normalized, 0, -1);

        return match ($unit) {
            'G' => $amount * 1_000_000,
            'M' => $amount * 1_000,
            default => $amount,
        };
    }

    /**
     * Format MikroTik PPP Profile rate-limit string.
     * RouterOS convention: rx/tx = upload/download.
     * Example with burst: 7M/7M 11M/11M 5250K/5250K 53/53 8 875K/875K
     */
    public function mikrotikRateLimit(): string
    {
        $maxLimit = "{$this->speed_upload_mbps}M/{$this->speed_download_mbps}M";

        if (! $this->burst_enabled) {
            return $maxLimit;
        }

        $ulBurst = self::normalizeRateToken($this->burst_limit_upload);
        $dlBurst = self::normalizeRateToken($this->burst_limit_download);
        $ulThreshold = self::normalizeRateToken($this->burst_threshold_upload);
        $dlThreshold = self::normalizeRateToken($this->burst_threshold_download);
        $ulTime = $this->burst_time_upload;
        $dlTime = $this->burst_time_download;

        if (
            $ulBurst === null || $dlBurst === null
            || $ulThreshold === null || $dlThreshold === null
            || $ulTime === null || $dlTime === null
        ) {
            return $maxLimit;
        }

        $parts = [
            $maxLimit,
            "{$ulBurst}/{$dlBurst}",
            "{$ulThreshold}/{$dlThreshold}",
            "{$ulTime}/{$dlTime}",
        ];

        $ulMin = self::normalizeRateToken($this->min_limit_upload);
        $dlMin = self::normalizeRateToken($this->min_limit_download);
        $hasMinLimit = $ulMin !== null && $dlMin !== null;

        if ($this->priority !== null || $hasMinLimit) {
            $parts[] = (string) ($this->priority ?? 8);
        }

        if ($hasMinLimit) {
            $parts[] = "{$ulMin}/{$dlMin}";
        }

        return implode(' ', $parts);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function routers(): BelongsToMany
    {
        return $this->belongsToMany(MikrotikRouter::class, 'mikrotik_router_package')
            ->withTimestamps()
            ->orderBy('name');
    }

    /**
     * If a package has not restricted specific routers, all routers are permitted.
     */
    public function supportsRouter(int $routerId): bool
    {
        if ($this->relationLoaded('routers')) {
            return $this->routers->isEmpty() || $this->routers->contains('id', $routerId);
        }

        if (! $this->routers()->exists()) {
            return true;
        }

        return $this->routers()->where('mikrotik_routers.id', $routerId)->exists();
    }

    public static function assertRouterAllowed(?int $packageId, ?int $routerId): void
    {
        if ($packageId === null || $routerId === null) {
            return;
        }

        $package = static::query()->with('routers:id,name')->find($packageId);
        if ($package === null || $package->supportsRouter($routerId)) {
            return;
        }

        $allowedNames = $package->routers->pluck('name')->implode(', ');

        throw ValidationException::withMessages([
            'mikrotik_router_id' => "The selected router does not support package {$package->name}. Please choose one of: {$allowedNames}.",
        ]);
    }
}
