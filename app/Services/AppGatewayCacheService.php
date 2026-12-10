<?php

namespace App\Services;

use App\Models\App;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

class AppGatewayCacheService
{
    private const KEY_INDEX_PREFIX = 'zenbase:gw:key:';

    private const APP_PAYLOAD_PREFIX = 'zenbase:gw:app:';

    /**
     * Safe subset of User attributes cached for owner status & quota evaluation (never secrets/passwords).
     *
     * @var array<int, string>
     */
    private const CACHED_USER_ATTRIBUTES = [
        'id',
        'name',
        'email',
        'is_admin',
        'is_suspended',
        'max_apps',
        'max_storage_mb',
        'max_connections_per_app',
        'max_push_devices_per_app',
        'max_functions_per_app',
        'expires_at',
        'created_at',
        'updated_at',
    ];

    /**
     * Safe subset of App attributes cached for gateway authentication and settings evaluation.
     *
     * @var array<int, string>
     */
    private const CACHED_APP_ATTRIBUTES = [
        'id',
        'user_id',
        'name',
        'description',
        'public_key',
        'secret_key',
        'push_key',
        'database_config',
        'settings',
        'api_calls_count',
        'created_at',
        'updated_at',
    ];

    /**
     * Determine whether gateway metadata caching is enabled.
     */
    public function isEnabled(): bool
    {
        return (bool) config('zenbase.performance.gateway_cache_enabled', true);
    }

    /**
     * Return the configured cache TTL in seconds.
     */
    public function ttlSeconds(): int
    {
        return max(5, (int) config('zenbase.performance.gateway_cache_ttl_seconds', 60));
    }

    /**
     * Resolve an application, its API key role ('public'|'secret'), and allowed CORS origins by API key.
     *
     * @return array{app: App, role: 'public'|'secret', cors_origins: array<int, string>}|null
     */
    public function resolveByApiKey(string $apiKey): ?array
    {
        $trimmed = trim($apiKey);
        if ($trimmed === '') {
            return null;
        }

        if ($this->isEnabled()) {
            $cached = $this->resolveFromCacheByKey('api', $trimmed);
            if ($cached !== null) {
                $app = $cached['app'];

                if ($app->secret_key === $trimmed) {
                    return [
                        'app' => $app,
                        'role' => 'secret',
                        'cors_origins' => $cached['cors_origins'],
                    ];
                }

                if ($app->public_key === $trimmed) {
                    return [
                        'app' => $app,
                        'role' => 'public',
                        'cors_origins' => $cached['cors_origins'],
                    ];
                }
            }
        }

        $app = App::query()
            ->with(['user', 'corsOrigins'])
            ->where('public_key', $trimmed)
            ->orWhere('secret_key', $trimmed)
            ->first();

        if (! $app instanceof App) {
            return null;
        }

        $corsOrigins = $this->extractCorsOrigins($app);
        $role = $app->secret_key === $trimmed ? 'secret' : 'public';

        if ($this->isEnabled()) {
            $this->storeAppSnapshot($app, $corsOrigins);
        }

        return [
            'app' => $app,
            'role' => $role,
            'cors_origins' => $corsOrigins,
        ];
    }

    /**
     * Resolve an application and allowed CORS origins by dedicated Push Server Key (`zb_push_key_...`).
     *
     * @return array{app: App, cors_origins: array<int, string>}|null
     */
    public function resolveByPushKey(string $pushKey): ?array
    {
        $trimmed = trim($pushKey);
        if ($trimmed === '') {
            return null;
        }

        if ($this->isEnabled()) {
            $cached = $this->resolveFromCacheByKey('push', $trimmed);
            if ($cached !== null && $cached['app']->push_key === $trimmed) {
                return $cached;
            }
        }

        $app = App::query()
            ->with(['user', 'corsOrigins'])
            ->where('push_key', $trimmed)
            ->first();

        if (! $app instanceof App) {
            return null;
        }

        $corsOrigins = $this->extractCorsOrigins($app);

        if ($this->isEnabled()) {
            $this->storeAppSnapshot($app, $corsOrigins);
        }

        return [
            'app' => $app,
            'cors_origins' => $corsOrigins,
        ];
    }

    /**
     * Return cached CORS origins for an application.
     *
     * @return array<int, string>
     */
    public function getCorsOrigins(App $app): array
    {
        if ($this->isEnabled()) {
            $payload = $this->getRawPayload($app->id);
            if ($payload !== null) {
                return $payload['cors_origins'];
            }
        }

        if ($app->relationLoaded('corsOrigins')) {
            return $this->extractCorsOrigins($app);
        }

        /** @var array<int, string> $origins */
        $origins = $app->corsOrigins()->pluck('origin')->all();

        return $origins;
    }

    /**
     * Invalidate cached gateway metadata for an application and any associated API/Push key indices.
     *
     * @param  array<int, string|null>  $extraKeysToForget
     */
    public function forgetApp(App|string $app, array $extraKeysToForget = []): void
    {
        $appId = $app instanceof App ? $app->id : $app;

        try {
            $keys = $extraKeysToForget;

            if ($app instanceof App) {
                $keys[] = $app->public_key;
                $keys[] = $app->secret_key;
                $keys[] = $app->push_key;
                $keys[] = is_string($app->getRawOriginal('public_key')) ? $app->getRawOriginal('public_key') : null;
                $keys[] = is_string($app->getRawOriginal('secret_key')) ? $app->getRawOriginal('secret_key') : null;
                $keys[] = is_string($app->getRawOriginal('push_key')) ? $app->getRawOriginal('push_key') : null;
            }

            Cache::forget(self::APP_PAYLOAD_PREFIX.$appId);

            foreach (array_unique(array_filter($keys, static fn (?string $k): bool => is_string($k) && trim($k) !== '')) as $rawKey) {
                Cache::forget($this->keyIndexCacheKey('api', $rawKey));
                Cache::forget($this->keyIndexCacheKey('push', $rawKey));
            }
        } catch (Throwable) {
            // Never break model lifecycle hooks if cache backend is temporarily unavailable
        }
    }

    /**
     * Invalidate cached gateway metadata for every application owned by the given user.
     */
    public function forgetUserApps(int $userId): void
    {
        try {
            $appIds = App::query()
                ->where('user_id', $userId)
                ->pluck('id');

            foreach ($appIds as $appId) {
                if (is_string($appId) && $appId !== '') {
                    Cache::forget(self::APP_PAYLOAD_PREFIX.$appId);
                }
            }
        } catch (Throwable) {
            // Best-effort invalidation
        }
    }

    /**
     * Lookup an application payload via a hashed key index in cache.
     *
     * @param  'api'|'push'  $namespace
     * @return array{app: App, cors_origins: array<int, string>}|null
     */
    private function resolveFromCacheByKey(string $namespace, string $rawKey): ?array
    {
        try {
            $appId = Cache::get($this->keyIndexCacheKey($namespace, $rawKey));

            if (! is_string($appId) || $appId === '') {
                return null;
            }

            $payload = $this->getRawPayload($appId);
            if ($payload === null) {
                return null;
            }

            return [
                'app' => $this->hydrateApp($payload),
                'cors_origins' => $payload['cors_origins'],
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Read and validate a cached plain-array application snapshot.
     *
     * @return array{
     *     app: array<string, mixed>,
     *     user: array<string, mixed>|null,
     *     cors_origins: array<int, string>
     * }|null
     */
    private function getRawPayload(string $appId): ?array
    {
        try {
            $cached = Cache::get(self::APP_PAYLOAD_PREFIX.$appId);

            if (
                ! is_array($cached)
                || ! isset($cached['app'])
                || ! is_array($cached['app'])
                || ! isset($cached['cors_origins'])
                || ! is_array($cached['cors_origins'])
            ) {
                return null;
            }

            $user = isset($cached['user']) && is_array($cached['user']) ? $cached['user'] : null;

            $origins = [];
            foreach ($cached['cors_origins'] as $origin) {
                if (is_string($origin) && $origin !== '') {
                    $origins[] = $origin;
                }
            }

            /** @var array<string, mixed> $appAttrs */
            $appAttrs = $cached['app'];

            /** @var array<string, mixed>|null $userAttrs */
            $userAttrs = $user;

            return [
                'app' => $appAttrs,
                'user' => $userAttrs,
                'cors_origins' => $origins,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Persist a plain-array snapshot of the application, owner, CORS origins, and key indices.
     *
     * @param  array<int, string>  $corsOrigins
     */
    private function storeAppSnapshot(App $app, array $corsOrigins): void
    {
        try {
            $ttl = $this->ttlSeconds();
            $rawAppAttrs = $app->getAttributes();
            $appSnapshot = [];

            foreach (self::CACHED_APP_ATTRIBUTES as $attr) {
                if (array_key_exists($attr, $rawAppAttrs)) {
                    $appSnapshot[$attr] = $rawAppAttrs[$attr];
                }
            }

            $userSnapshot = null;
            $owner = $app->relationLoaded('user') ? $app->getRelation('user') : $app->user;
            if ($owner instanceof User) {
                $rawUserAttrs = $owner->getAttributes();
                $userSnapshot = [];
                foreach (self::CACHED_USER_ATTRIBUTES as $attr) {
                    if (array_key_exists($attr, $rawUserAttrs)) {
                        $userSnapshot[$attr] = $rawUserAttrs[$attr];
                    }
                }
            }

            Cache::put(self::APP_PAYLOAD_PREFIX.$app->id, [
                'app' => $appSnapshot,
                'user' => $userSnapshot,
                'cors_origins' => array_values($corsOrigins),
            ], $ttl);

            if ($app->public_key !== '') {
                Cache::put($this->keyIndexCacheKey('api', $app->public_key), $app->id, $ttl);
            }

            if ($app->secret_key !== '') {
                Cache::put($this->keyIndexCacheKey('api', $app->secret_key), $app->id, $ttl);
            }

            if (is_string($app->push_key) && $app->push_key !== '') {
                Cache::put($this->keyIndexCacheKey('push', $app->push_key), $app->id, $ttl);
            }
        } catch (Throwable) {
            // Best-effort caching
        }
    }

    /**
     * Rehydrate an App Eloquent model (and optional User relation) from a plain cached array.
     *
     * @param  array{
     *     app: array<string, mixed>,
     *     user: array<string, mixed>|null,
     *     cors_origins: array<int, string>
     * }  $payload
     */
    private function hydrateApp(array $payload): App
    {
        $app = new App;
        $app->setRawAttributes($payload['app'], true);
        $app->exists = true;

        if ($payload['user'] !== null) {
            $user = new User;
            $user->setRawAttributes($payload['user'], true);
            $user->exists = true;
            $app->setRelation('user', $user);
        } else {
            $app->setRelation('user', null);
        }

        return $app;
    }

    /**
     * Extract allowed CORS origin strings from an App model's loaded relation.
     *
     * @return array<int, string>
     */
    private function extractCorsOrigins(App $app): array
    {
        if (! $app->relationLoaded('corsOrigins')) {
            /** @var array<int, string> $origins */
            $origins = $app->corsOrigins()->pluck('origin')->all();

            return $origins;
        }

        $origins = [];
        foreach ($app->corsOrigins as $cors) {
            if ($cors->origin !== '') {
                $origins[] = $cors->origin;
            }
        }

        return $origins;
    }

    /**
     * Build a non-reversible hashed cache key for an API or Push key.
     *
     * @param  'api'|'push'  $namespace
     */
    private function keyIndexCacheKey(string $namespace, string $rawKey): string
    {
        return self::KEY_INDEX_PREFIX.$namespace.':'.hash('sha256', $rawKey);
    }
}
