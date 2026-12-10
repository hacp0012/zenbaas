<?php

namespace App\Models;

use App\Services\AppGatewayCacheService;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property bool $is_admin
 * @property bool $is_suspended
 * @property int $max_apps
 * @property int|null $max_storage_mb
 * @property int|null $max_connections_per_app
 * @property int|null $max_push_devices_per_app
 * @property int|null $max_functions_per_app
 * @property Carbon|null $expires_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'is_admin', 'is_suspended', 'max_apps', 'max_storage_mb', 'max_connections_per_app', 'max_push_devices_per_app', 'max_functions_per_app', 'expires_at'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Invalidate cached gateway snapshots for this user's apps when status or quotas change.
     */
    protected static function booted(): void
    {
        static::saved(function (User $user): void {
            if ($user->wasChanged([
                'is_admin',
                'is_suspended',
                'expires_at',
                'max_apps',
                'max_storage_mb',
                'max_connections_per_app',
                'max_push_devices_per_app',
                'max_functions_per_app',
            ])) {
                app(AppGatewayCacheService::class)->forgetUserApps($user->id);
            }
        });

        static::deleted(function (User $user): void {
            app(AppGatewayCacheService::class)->forgetUserApps($user->id);
        });
    }

    /**
     * Get the applications owned by the user.
     *
     * @return HasMany<App, $this>
     */
    public function apps(): HasMany
    {
        return $this->hasMany(App::class);
    }

    /**
     * Get the support messages created by this user.
     *
     * @return HasMany<SupportMessage, $this>
     */
    public function supportMessages(): HasMany
    {
        return $this->hasMany(SupportMessage::class);
    }

    /**
     * Determine whether the user's account expiration date has passed.
     */
    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Determine whether the user is suspended manually or due to expiration.
     */
    public function isSuspendedOrExpired(): bool
    {
        return (bool) $this->is_suspended || $this->isExpired();
    }

    /**
     * Return the user's maximum allowed storage quota in bytes, or null when unlimited.
     */
    public function maxStorageBytes(): ?int
    {
        if ($this->max_storage_mb === null) {
            return null;
        }

        return max(1, (int) $this->max_storage_mb) * 1024 * 1024;
    }

    /**
     * Calculate the total file storage currently consumed across all applications owned by the user.
     */
    public function usedStorageBytes(): int
    {
        return (int) AppFile::query()
            ->whereIn('app_id', $this->apps()->select('id'))
            ->sum('size');
    }

    /**
     * Return the user's maximum simultaneous connected devices allowed per application.
     */
    public function maxConnectionsPerApp(): int
    {
        $configured = $this->max_connections_per_app;

        if ($configured !== null) {
            return max(1, min(10000, (int) $configured));
        }

        return PlatformSetting::allSettings()['default_user_max_connections_per_app'];
    }

    /**
     * Return the user's maximum registered Push notification devices allowed per application.
     */
    public function maxPushDevicesPerApp(): int
    {
        $configured = $this->max_push_devices_per_app;

        if ($configured !== null) {
            return max(1, min(100000, (int) $configured));
        }

        return PlatformSetting::allSettings()['default_push_max_devices'];
    }

    /**
     * Return the user's maximum allowed Web Functions per application, or null when unlimited.
     */
    public function maxFunctionsPerApp(): ?int
    {
        if ($this->is_admin) {
            return null;
        }

        if ($this->max_functions_per_app === null) {
            return null;
        }

        return max(1, min(1000, (int) $this->max_functions_per_app));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'is_suspended' => 'boolean',
            'max_apps' => 'integer',
            'max_storage_mb' => 'integer',
            'max_connections_per_app' => 'integer',
            'max_push_devices_per_app' => 'integer',
            'max_functions_per_app' => 'integer',
            'expires_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }
}
