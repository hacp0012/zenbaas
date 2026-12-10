<?php

namespace App\Models;

use App\Modules\Functions\Models\AppFunction;
use App\Services\AppGatewayCacheService;
use Database\Factories\AppFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

/**
 * @property string $id
 * @property int $user_id
 * @property string $name
 * @property string|null $description
 * @property string $public_key
 * @property string $secret_key
 * @property string|null $push_key
 * @property array<string, mixed>|null $database_config
 * @property array<string, mixed>|null $settings
 * @property int $api_calls_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'name', 'description', 'public_key', 'secret_key', 'push_key', 'database_config', 'settings', 'api_calls_count'])]
class App extends Model
{
    /** @use HasFactory<AppFactory> */
    use HasFactory, HasUuids;

    /**
     * Generate a new public API key (`zb_pub_...`).
     */
    public static function generatePublicKey(): string
    {
        return 'zb_pub_'.Str::random(36);
    }

    /**
     * Generate a new secret/service API key (`zb_sec_...`).
     */
    public static function generateSecretKey(): string
    {
        return 'zb_sec_'.Str::random(40);
    }

    /**
     * Generate a dedicated sovereign Push Server Key (`zb_push_key_...`).
     */
    public static function generatePushKey(): string
    {
        return 'zb_push_key_'.Str::random(40);
    }

    /**
     * Ensure this application has a dedicated Push Server Key persisted.
     */
    public function ensurePushKey(): string
    {
        if (is_string($this->push_key) && trim($this->push_key) !== '') {
            return $this->push_key;
        }

        $generated = self::generatePushKey();
        $this->update(['push_key' => $generated]);

        return $generated;
    }

    /**
     * Bootstrap the model and its traits.
     */
    protected static function booted(): void
    {
        static::creating(function (App $app): void {
            if (empty($app->public_key)) {
                $app->public_key = self::generatePublicKey();
            }

            if (empty($app->secret_key)) {
                $app->secret_key = self::generateSecretKey();
            }

            if (empty($app->push_key)) {
                $app->push_key = self::generatePushKey();
            }
        });

        static::updating(function (App $app): void {
            app(AppGatewayCacheService::class)->forgetApp($app);
        });

        static::saved(function (App $app): void {
            app(AppGatewayCacheService::class)->forgetApp($app);
        });

        static::deleted(function (App $app): void {
            app(AppGatewayCacheService::class)->forgetApp($app);
        });
    }

    /**
     * Get the owner of the application.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the CORS origins allowed for the application.
     *
     * @return HasMany<AppCors, $this>
     */
    public function corsOrigins(): HasMany
    {
        return $this->hasMany(AppCors::class);
    }

    /**
     * Get the stored files belonging to the application.
     *
     * @return HasMany<AppFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(AppFile::class);
    }

    /**
     * Get the serverless PHP functions belonging to the application.
     *
     * @return HasMany<AppFunction, $this>
     */
    public function functions(): HasMany
    {
        return $this->hasMany(AppFunction::class);
    }

    /**
     * Get the per-application activity logs.
     *
     * @return HasMany<AppLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(AppLog::class);
    }

    /**
     * Get the MCP OAuth 2.1 client sessions linked to this application.
     *
     * @return HasMany<McpOAuthToken, $this>
     */
    public function mcpOAuthTokens(): HasMany
    {
        return $this->hasMany(McpOAuthToken::class);
    }

    /**
     * Return the default Database security rules policy for an application.
     *
     * @return array{default_rules_policy: 'open'|'deny'}
     */
    public static function defaultDatabaseSettings(): array
    {
        return [
            'default_rules_policy' => 'open',
        ];
    }

    /**
     * Return the normalized Database security rules settings for this application.
     *
     * @return array{default_rules_policy: 'open'|'deny'}
     */
    public function databaseSettings(): array
    {
        $defaults = self::defaultDatabaseSettings();
        $configured = is_array($this->settings['database'] ?? null)
            ? $this->settings['database']
            : [];

        $policy = ($configured['default_rules_policy'] ?? $defaults['default_rules_policy']) === 'deny'
            ? 'deny'
            : 'open';

        return [
            'default_rules_policy' => $policy,
        ];
    }

    /**
     * Return the default server-side image optimization settings for an application.
     *
     * @return array{
     *     enabled: bool,
     *     default_quality: int,
     *     default_format: 'auto'|'webp'|'jpeg'|'png'|'original',
     *     max_dimension: int
     * }
     */
    public static function defaultStorageImageSettings(): array
    {
        return [
            'enabled' => (bool) config('zenbase.images.enabled', true),
            'default_quality' => (int) config('zenbase.images.default_quality', 80),
            'default_format' => 'auto',
            'max_dimension' => (int) config('zenbase.images.max_dimension', 2048),
        ];
    }

    /**
     * Return the normalized server-side image optimization settings for this application.
     *
     * @return array{
     *     enabled: bool,
     *     default_quality: int,
     *     default_format: 'auto'|'webp'|'jpeg'|'png'|'original',
     *     max_dimension: int
     * }
     */
    public function storageImageSettings(): array
    {
        $defaults = self::defaultStorageImageSettings();
        $configured = is_array($this->settings['storage_images'] ?? null)
            ? $this->settings['storage_images']
            : [];

        $rawFormat = strtolower(trim((string) ($configured['default_format'] ?? $defaults['default_format'])));
        $format = in_array($rawFormat, ['auto', 'webp', 'jpeg', 'png', 'original'], true)
            ? $rawFormat
            : $defaults['default_format'];

        return [
            'enabled' => array_key_exists('enabled', $configured)
                ? (bool) $configured['enabled']
                : $defaults['enabled'],
            'default_quality' => max(10, min(95, (int) ($configured['default_quality'] ?? $defaults['default_quality']))),
            'default_format' => $format,
            'max_dimension' => max(64, min(4096, (int) ($configured['max_dimension'] ?? $defaults['max_dimension']))),
        ];
    }

    /**
     * Return the per-application Web Functions quota summary for this application.
     *
     * @return array{
     *     current: int,
     *     max_per_app: int|null,
     *     remaining: int|null,
     *     unlimited: bool,
     *     can_create: bool
     * }
     */
    public function functionsQuotaSummary(?int $currentCount = null): array
    {
        $current = $currentCount ?? $this->functions()->count();
        $maxPerApp = $this->user?->maxFunctionsPerApp();
        $unlimited = $maxPerApp === null;

        return [
            'current' => $current,
            'max_per_app' => $maxPerApp,
            'remaining' => $unlimited ? null : max(0, $maxPerApp - $current),
            'unlimited' => $unlimited,
            'can_create' => $unlimited || $current < $maxPerApp,
        ];
    }

    /**
     * Return the default MCP configuration for an application.
     *
     * @return array{
     *     enabled: bool,
     *     read_only: bool,
     *     allow_functions: bool,
     *     allow_auth_management: bool,
     *     allow_storage_write: bool,
     *     allow_realtime_push: bool
     * }
     */
    public static function defaultMcpSettings(): array
    {
        return [
            'enabled' => false,
            'read_only' => true,
            'allow_functions' => false,
            'allow_auth_management' => false,
            'allow_storage_write' => false,
            'allow_realtime_push' => false,
        ];
    }

    /**
     * Return the normalized MCP configuration for this application.
     *
     * @return array{
     *     enabled: bool,
     *     read_only: bool,
     *     allow_functions: bool,
     *     allow_auth_management: bool,
     *     allow_storage_write: bool,
     *     allow_realtime_push: bool
     * }
     */
    public function mcpSettings(): array
    {
        $defaults = self::defaultMcpSettings();
        $mcp = is_array($this->settings['mcp'] ?? null) ? $this->settings['mcp'] : [];

        $readOnly = array_key_exists('read_only', $mcp)
            ? (bool) $mcp['read_only']
            : $defaults['read_only'];

        return [
            'enabled' => (bool) ($mcp['enabled'] ?? $defaults['enabled']),
            'read_only' => $readOnly,
            'allow_functions' => ! $readOnly && (bool) ($mcp['allow_functions'] ?? $defaults['allow_functions']),
            'allow_auth_management' => ! $readOnly && (bool) ($mcp['allow_auth_management'] ?? $defaults['allow_auth_management']),
            'allow_storage_write' => ! $readOnly && (bool) ($mcp['allow_storage_write'] ?? $defaults['allow_storage_write']),
            'allow_realtime_push' => ! $readOnly && (bool) ($mcp['allow_realtime_push'] ?? $defaults['allow_realtime_push']),
        ];
    }

    /**
     * Return the default Realtime (WebSocket & SSE) configuration for an application.
     *
     * @return array{
     *     enabled: bool,
     *     allow_db_events: bool,
     *     allow_presence: bool,
     *     allow_broadcast: bool,
     *     require_auth: bool,
     *     allowed_collections: array<int, string>,
     *     max_connections: int,
     *     max_payload_kb: int
     * }
     */
    public static function defaultRealtimeSettings(): array
    {
        $platform = PlatformSetting::allSettings();

        return [
            'enabled' => $platform['default_realtime_enabled'],
            'allow_db_events' => true,
            'allow_presence' => true,
            'allow_broadcast' => true,
            'require_auth' => $platform['default_realtime_require_auth'],
            'allowed_collections' => [],
            'max_connections' => $platform['default_realtime_max_connections'],
            'max_payload_kb' => $platform['default_realtime_max_payload_kb'],
        ];
    }

    /**
     * Return the normalized Realtime (WebSocket & SSE) configuration for this application.
     *
     * @return array{
     *     enabled: bool,
     *     allow_db_events: bool,
     *     allow_presence: bool,
     *     allow_broadcast: bool,
     *     require_auth: bool,
     *     allowed_collections: array<int, string>,
     *     max_connections: int,
     *     max_payload_kb: int
     * }
     */
    public function realtimeSettings(): array
    {
        $defaults = self::defaultRealtimeSettings();
        $configured = is_array($this->settings['realtime'] ?? null)
            ? $this->settings['realtime']
            : [];

        $rawCollections = is_array($configured['allowed_collections'] ?? null)
            ? $configured['allowed_collections']
            : [];

        $allowedCollections = array_values(array_unique(array_filter(
            array_map(
                static fn (mixed $name): string => is_string($name) ? trim($name) : '',
                $rawCollections,
            ),
            static fn (string $name): bool => $name !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $name) === 1,
        )));

        return [
            'enabled' => array_key_exists('enabled', $configured)
                ? (bool) $configured['enabled']
                : $defaults['enabled'],
            'allow_db_events' => array_key_exists('allow_db_events', $configured)
                ? (bool) $configured['allow_db_events']
                : $defaults['allow_db_events'],
            'allow_presence' => array_key_exists('allow_presence', $configured)
                ? (bool) $configured['allow_presence']
                : $defaults['allow_presence'],
            'allow_broadcast' => array_key_exists('allow_broadcast', $configured)
                ? (bool) $configured['allow_broadcast']
                : $defaults['allow_broadcast'],
            'require_auth' => array_key_exists('require_auth', $configured)
                ? (bool) $configured['require_auth']
                : $defaults['require_auth'],
            'allowed_collections' => $allowedCollections,
            'max_connections' => $this->resolveEffectiveMaxConnections((int) ($configured['max_connections'] ?? $defaults['max_connections'])),
            'max_payload_kb' => max(1, min(256, (int) ($configured['max_payload_kb'] ?? $defaults['max_payload_kb']))),
        ];
    }

    /**
     * Resolve the owner's simultaneous-connection ceiling per application (VPS resource protection).
     */
    public function ownerMaxConnectionsLimit(): int
    {
        $owner = $this->user;

        if ($owner instanceof User) {
            return $owner->maxConnectionsPerApp();
        }

        return PlatformSetting::allSettings()['default_user_max_connections_per_app'];
    }

    private function resolveEffectiveMaxConnections(int $requested): int
    {
        $ownerLimit = $this->ownerMaxConnectionsLimit();

        return max(1, min($ownerLimit, 10000, $requested));
    }

    /**
     * Return the default Zenbase Push configuration for an application.
     *
     * @return array{
     *     enabled: bool,
     *     require_auth_to_register: bool,
     *     allow_secret_key_send: bool,
     *     allow_public_key_send: bool,
     *     allow_web_push: bool,
     *     allow_ws_push: bool,
     *     allow_unifiedpush: bool,
     *     default_ttl_seconds: int,
     *     max_devices: int,
     *     vapid_subject: string,
     *     vapid_public_key: string|null
     * }
     */
    public static function defaultPushSettings(): array
    {
        $platform = PlatformSetting::allSettings();

        return [
            'enabled' => $platform['default_push_enabled'],
            'require_auth_to_register' => $platform['default_push_require_auth_to_register'],
            'allow_secret_key_send' => $platform['default_push_allow_secret_key_send'],
            'allow_public_key_send' => false,
            'allow_web_push' => true,
            'allow_ws_push' => true,
            'allow_unifiedpush' => true,
            'default_ttl_seconds' => $platform['default_push_default_ttl_seconds'],
            'max_devices' => $platform['default_push_max_devices'],
            'vapid_subject' => $platform['default_push_vapid_subject'],
            'vapid_public_key' => null,
        ];
    }

    /**
     * Return the normalized public Push configuration for this application (never exposes private VAPID key).
     *
     * @return array{
     *     enabled: bool,
     *     require_auth_to_register: bool,
     *     allow_secret_key_send: bool,
     *     allow_public_key_send: bool,
     *     allow_web_push: bool,
     *     allow_ws_push: bool,
     *     allow_unifiedpush: bool,
     *     default_ttl_seconds: int,
     *     max_devices: int,
     *     vapid_subject: string,
     *     vapid_public_key: string|null
     * }
     */
    public function pushSettings(): array
    {
        $defaults = self::defaultPushSettings();
        $configured = is_array($this->settings['push'] ?? null)
            ? $this->settings['push']
            : [];

        $subject = isset($configured['vapid_subject']) && is_string($configured['vapid_subject']) && trim($configured['vapid_subject']) !== ''
            ? trim($configured['vapid_subject'])
            : $defaults['vapid_subject'];

        $publicKey = isset($configured['vapid_public_key']) && is_string($configured['vapid_public_key']) && trim($configured['vapid_public_key']) !== ''
            ? trim($configured['vapid_public_key'])
            : null;

        $ownerLimit = $this->ownerMaxPushDevicesLimit();
        $ownerHasExplicitQuota = $this->user instanceof User && $this->user->max_push_devices_per_app !== null;
        $requestedMaxDevices = array_key_exists('max_devices', $configured)
            ? (int) $configured['max_devices']
            : ($ownerHasExplicitQuota ? $ownerLimit : $defaults['max_devices']);

        return [
            'enabled' => array_key_exists('enabled', $configured)
                ? (bool) $configured['enabled']
                : $defaults['enabled'],
            'require_auth_to_register' => array_key_exists('require_auth_to_register', $configured)
                ? (bool) $configured['require_auth_to_register']
                : $defaults['require_auth_to_register'],
            'allow_secret_key_send' => array_key_exists('allow_secret_key_send', $configured)
                ? (bool) $configured['allow_secret_key_send']
                : $defaults['allow_secret_key_send'],
            'allow_public_key_send' => array_key_exists('allow_public_key_send', $configured)
                ? (bool) $configured['allow_public_key_send']
                : $defaults['allow_public_key_send'],
            'allow_web_push' => array_key_exists('allow_web_push', $configured)
                ? (bool) $configured['allow_web_push']
                : $defaults['allow_web_push'],
            'allow_ws_push' => array_key_exists('allow_ws_push', $configured)
                ? (bool) $configured['allow_ws_push']
                : $defaults['allow_ws_push'],
            'allow_unifiedpush' => array_key_exists('allow_unifiedpush', $configured)
                ? (bool) $configured['allow_unifiedpush']
                : $defaults['allow_unifiedpush'],
            'default_ttl_seconds' => max(60, min(2419200, (int) ($configured['default_ttl_seconds'] ?? $defaults['default_ttl_seconds']))),
            'max_devices' => $this->resolveEffectiveMaxPushDevices($requestedMaxDevices, $ownerLimit),
            'vapid_subject' => $subject,
            'vapid_public_key' => $publicKey,
        ];
    }

    /**
     * Resolve the owner's maximum registered Push devices ceiling per application.
     */
    public function ownerMaxPushDevicesLimit(): int
    {
        $owner = $this->user;

        if ($owner instanceof User) {
            return $owner->maxPushDevicesPerApp();
        }

        return PlatformSetting::allSettings()['default_push_max_devices'];
    }

    private function resolveEffectiveMaxPushDevices(int $requested, int $ownerLimit): int
    {
        return max(1, min($ownerLimit, 100000, $requested));
    }

    /**
     * Decrypt and return the application's private VAPID key for server-side Web Push signing.
     */
    public function vapidPrivateKey(): ?string
    {
        $encrypted = is_array($this->settings['push'] ?? null)
            ? ($this->settings['push']['vapid_private_key_encrypted'] ?? null)
            : null;

        if (! is_string($encrypted) || trim($encrypted) === '') {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Return the default rate limiting configuration for an application.
     *
     * @return array{
     *     enabled: bool,
     *     key_by: 'app'|'ip',
     *     api_per_minute: int,
     *     auth_per_minute: int,
     *     functions_per_minute: int,
     *     storage_per_minute: int,
     *     mcp_per_minute: int,
     *     function_mail_per_minute: int,
     *     function_mail_per_invocation: int,
     *     function_mail_max_recipients: int,
     *     function_http_per_invocation: int,
     *     function_http_timeout_seconds: int
     * }
     */
    public static function defaultRateLimitSettings(): array
    {
        $platform = PlatformSetting::allSettings();

        return [
            'enabled' => $platform['default_rate_limit_enabled'],
            'key_by' => $platform['default_rate_limit_key_by'],
            'api_per_minute' => $platform['default_api_rate_limit'],
            'auth_per_minute' => $platform['default_auth_rate_limit'],
            'functions_per_minute' => $platform['default_functions_rate_limit'],
            'storage_per_minute' => $platform['default_storage_rate_limit'],
            'mcp_per_minute' => $platform['default_mcp_rate_limit'],
            'function_mail_per_minute' => $platform['default_function_mail_per_minute'],
            'function_mail_per_invocation' => $platform['default_function_mail_per_invocation'],
            'function_mail_max_recipients' => $platform['default_function_mail_max_recipients'],
            'function_http_per_invocation' => $platform['default_function_http_per_invocation'],
            'function_http_timeout_seconds' => $platform['default_function_http_timeout_seconds'],
        ];
    }

    /**
     * Return the normalized rate limiting configuration for this application.
     *
     * @return array{
     *     enabled: bool,
     *     key_by: 'app'|'ip',
     *     api_per_minute: int,
     *     auth_per_minute: int,
     *     functions_per_minute: int,
     *     storage_per_minute: int,
     *     mcp_per_minute: int,
     *     function_mail_per_minute: int,
     *     function_mail_per_invocation: int,
     *     function_mail_max_recipients: int,
     *     function_http_per_invocation: int,
     *     function_http_timeout_seconds: int
     * }
     */
    public function rateLimitSettings(): array
    {
        $defaults = self::defaultRateLimitSettings();
        $configured = is_array($this->settings['rate_limits'] ?? null)
            ? $this->settings['rate_limits']
            : [];

        $legacyApiLimit = isset($this->settings['rate_limit'])
            ? (int) $this->settings['rate_limit']
            : $defaults['api_per_minute'];

        $keyBy = ($configured['key_by'] ?? $defaults['key_by']) === 'ip' ? 'ip' : 'app';

        return [
            'enabled' => array_key_exists('enabled', $configured)
                ? (bool) $configured['enabled']
                : $defaults['enabled'],
            'key_by' => $keyBy,
            'api_per_minute' => max(10, min(10000, (int) ($configured['api_per_minute'] ?? $legacyApiLimit))),
            'auth_per_minute' => max(5, min(2000, (int) ($configured['auth_per_minute'] ?? $defaults['auth_per_minute']))),
            'functions_per_minute' => max(5, min(5000, (int) ($configured['functions_per_minute'] ?? $defaults['functions_per_minute']))),
            'storage_per_minute' => max(5, min(2000, (int) ($configured['storage_per_minute'] ?? $defaults['storage_per_minute']))),
            'mcp_per_minute' => max(10, min(5000, (int) ($configured['mcp_per_minute'] ?? $legacyApiLimit))),
            'function_mail_per_minute' => max(1, min(500, (int) ($configured['function_mail_per_minute'] ?? $defaults['function_mail_per_minute']))),
            'function_mail_per_invocation' => max(1, min(25, (int) ($configured['function_mail_per_invocation'] ?? $defaults['function_mail_per_invocation']))),
            'function_mail_max_recipients' => max(1, min(50, (int) ($configured['function_mail_max_recipients'] ?? $defaults['function_mail_max_recipients']))),
            'function_http_per_invocation' => max(1, min(25, (int) ($configured['function_http_per_invocation'] ?? $defaults['function_http_per_invocation']))),
            'function_http_timeout_seconds' => max(1, min(4, (int) ($configured['function_http_timeout_seconds'] ?? $defaults['function_http_timeout_seconds']))),
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'database_config' => 'array',
            'settings' => 'array',
            'api_calls_count' => 'integer',
        ];
    }
}
