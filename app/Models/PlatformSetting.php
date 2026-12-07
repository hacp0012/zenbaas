<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * @property string $key
 * @property array<string, mixed>|null $value
 */
#[Fillable(['key', 'value'])]
class PlatformSetting extends Model
{
    public const CACHE_KEY = 'zenbase:platform_settings';

    public $incrementing = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    /**
     * Hardcoded fallback platform defaults used before settings are customized.
     *
     * @return array{
     *     default_user_expiration_days: int|null,
     *     default_user_max_storage_mb: int|null,
     *     default_user_max_apps: int,
     *     default_user_max_functions_per_app: int|null,
     *     default_user_max_connections_per_app: int,
     *     default_rate_limit_enabled: bool,
     *     default_rate_limit_key_by: 'app'|'ip',
     *     default_api_rate_limit: int,
     *     default_auth_rate_limit: int,
     *     default_functions_rate_limit: int,
     *     default_storage_rate_limit: int,
     *     default_mcp_rate_limit: int,
     *     default_function_mail_per_minute: int,
     *     default_function_mail_per_invocation: int,
     *     default_function_mail_max_recipients: int,
     *     default_function_http_per_invocation: int,
     *     default_function_http_timeout_seconds: int,
     *     default_realtime_enabled: bool,
     *     default_realtime_max_connections: int,
     *     default_realtime_max_payload_kb: int,
     *     default_realtime_require_auth: bool,
     *     default_push_enabled: bool,
     *     default_push_max_devices: int,
     *     default_push_default_ttl_seconds: int,
     *     default_push_require_auth_to_register: bool,
     *     default_push_allow_secret_key_send: bool,
     *     default_push_vapid_subject: string,
     *     global_max_storage_mb: int|null,
     *     support_email: string|null,
     *     log_api_requests: bool,
     *     log_auth_events: bool,
     *     log_storage_events: bool,
     *     log_function_executions: bool,
     *     log_mcp_requests: bool,
     *     log_level_info: bool,
     *     log_level_warning: bool,
     *     log_level_error: bool,
     *     log_system_enabled: bool,
     *     log_system_level: 'debug'|'info'|'warning'|'error'
     * }
     */
    public static function defaults(): array
    {
        return [
            'default_user_expiration_days' => null,
            'default_user_max_storage_mb' => 100,
            'default_user_max_apps' => 1,
            'default_user_max_functions_per_app' => 2,
            'default_user_max_connections_per_app' => max(1, min(10000, (int) config('zenbase.realtime.default_max_connections', 10))),
            'default_rate_limit_enabled' => true,
            'default_rate_limit_key_by' => 'app',
            'default_api_rate_limit' => 120,
            'default_auth_rate_limit' => 30,
            'default_functions_rate_limit' => 60,
            'default_storage_rate_limit' => 60,
            'default_mcp_rate_limit' => 120,
            'default_function_mail_per_minute' => 30,
            'default_function_mail_per_invocation' => 5,
            'default_function_mail_max_recipients' => 10,
            'default_function_http_per_invocation' => 5,
            'default_function_http_timeout_seconds' => 3,
            'default_realtime_enabled' => false,
            'default_realtime_max_connections' => max(1, min(10000, (int) config('zenbase.realtime.default_max_connections', 10))),
            'default_realtime_max_payload_kb' => max(1, min(256, (int) config('zenbase.realtime.default_max_payload_kb', 32))),
            'default_realtime_require_auth' => false,
            'default_push_enabled' => false,
            'default_push_max_devices' => 10,
            'default_push_default_ttl_seconds' => 86400,
            'default_push_require_auth_to_register' => false,
            'default_push_allow_secret_key_send' => true,
            'default_push_vapid_subject' => 'mailto:push@zenbase.local',
            'global_max_storage_mb' => null,
            'support_email' => null,
            'log_api_requests' => true,
            'log_auth_events' => true,
            'log_storage_events' => true,
            'log_function_executions' => true,
            'log_mcp_requests' => true,
            'log_level_info' => true,
            'log_level_warning' => true,
            'log_level_error' => true,
            'log_system_enabled' => true,
            'log_system_level' => 'debug',
        ];
    }

    /**
     * Return all platform settings merged with defaults.
     *
     * @return array{
     *     default_user_expiration_days: int|null,
     *     default_user_max_storage_mb: int|null,
     *     default_user_max_apps: int,
     *     default_user_max_functions_per_app: int|null,
     *     default_user_max_connections_per_app: int,
     *     default_rate_limit_enabled: bool,
     *     default_rate_limit_key_by: 'app'|'ip',
     *     default_api_rate_limit: int,
     *     default_auth_rate_limit: int,
     *     default_functions_rate_limit: int,
     *     default_storage_rate_limit: int,
     *     default_mcp_rate_limit: int,
     *     default_function_mail_per_minute: int,
     *     default_function_mail_per_invocation: int,
     *     default_function_mail_max_recipients: int,
     *     default_function_http_per_invocation: int,
     *     default_function_http_timeout_seconds: int,
     *     default_realtime_enabled: bool,
     *     default_realtime_max_connections: int,
     *     default_realtime_max_payload_kb: int,
     *     default_realtime_require_auth: bool,
     *     default_push_enabled: bool,
     *     default_push_max_devices: int,
     *     default_push_default_ttl_seconds: int,
     *     default_push_require_auth_to_register: bool,
     *     default_push_allow_secret_key_send: bool,
     *     default_push_vapid_subject: string,
     *     global_max_storage_mb: int|null,
     *     support_email: string|null,
     *     log_api_requests: bool,
     *     log_auth_events: bool,
     *     log_storage_events: bool,
     *     log_function_executions: bool,
     *     log_mcp_requests: bool,
     *     log_level_info: bool,
     *     log_level_warning: bool,
     *     log_level_error: bool,
     *     log_system_enabled: bool,
     *     log_system_level: 'debug'|'info'|'warning'|'error'
     * }
     */
    public static function allSettings(): array
    {
        $defaults = self::defaults();

        try {
            $cached = Cache::get(self::CACHE_KEY);
            if (is_array($cached) && array_key_exists('log_system_level', $cached) && array_key_exists('default_user_max_functions_per_app', $cached)) {
                /** @var array{default_user_expiration_days: int|null, default_user_max_storage_mb: int|null, default_user_max_apps: int, default_user_max_functions_per_app: int|null, default_user_max_connections_per_app: int, default_rate_limit_enabled: bool, default_rate_limit_key_by: 'app'|'ip', default_api_rate_limit: int, default_auth_rate_limit: int, default_functions_rate_limit: int, default_storage_rate_limit: int, default_mcp_rate_limit: int, default_function_mail_per_minute: int, default_function_mail_per_invocation: int, default_function_mail_max_recipients: int, default_function_http_per_invocation: int, default_function_http_timeout_seconds: int, default_realtime_enabled: bool, default_realtime_max_connections: int, default_realtime_max_payload_kb: int, default_realtime_require_auth: bool, default_push_enabled: bool, default_push_max_devices: int, default_push_default_ttl_seconds: int, default_push_require_auth_to_register: bool, default_push_allow_secret_key_send: bool, default_push_vapid_subject: string, global_max_storage_mb: int|null, support_email: string|null, log_api_requests: bool, log_auth_events: bool, log_storage_events: bool, log_function_executions: bool, log_mcp_requests: bool, log_level_info: bool, log_level_warning: bool, log_level_error: bool, log_system_enabled: bool, log_system_level: 'debug'|'info'|'warning'|'error'} $cached */
                return $cached;
            }

            if (! Schema::hasTable('platform_settings')) {
                return $defaults;
            }

            $record = self::query()->find('platform_defaults');
            $stored = is_array($record?->value) ? $record->value : [];

            $keyBy = ($stored['default_rate_limit_key_by'] ?? $defaults['default_rate_limit_key_by']) === 'ip'
                ? 'ip'
                : 'app';

            $rawSupportEmail = $stored['support_email'] ?? $defaults['support_email'];
            $supportEmail = is_string($rawSupportEmail) && trim($rawSupportEmail) !== ''
                ? mb_strtolower(trim($rawSupportEmail))
                : null;

            $rawVapidSubject = $stored['default_push_vapid_subject'] ?? $defaults['default_push_vapid_subject'];
            $vapidSubject = is_string($rawVapidSubject) && trim($rawVapidSubject) !== ''
                ? trim($rawVapidSubject)
                : $defaults['default_push_vapid_subject'];

            $rawSystemLevel = $stored['log_system_level'] ?? $defaults['log_system_level'];
            $systemLevel = in_array($rawSystemLevel, ['debug', 'info', 'warning', 'error'], true)
                ? $rawSystemLevel
                : $defaults['log_system_level'];

            $resolved = [
                'default_user_expiration_days' => array_key_exists('default_user_expiration_days', $stored)
                    ? ($stored['default_user_expiration_days'] !== null ? max(1, (int) $stored['default_user_expiration_days']) : null)
                    : $defaults['default_user_expiration_days'],
                'default_user_max_storage_mb' => array_key_exists('default_user_max_storage_mb', $stored)
                    ? ($stored['default_user_max_storage_mb'] !== null ? max(1, (int) $stored['default_user_max_storage_mb']) : null)
                    : $defaults['default_user_max_storage_mb'],
                'default_user_max_apps' => max(1, min(1000, (int) ($stored['default_user_max_apps'] ?? $defaults['default_user_max_apps']))),
                'default_user_max_functions_per_app' => array_key_exists('default_user_max_functions_per_app', $stored)
                    ? ($stored['default_user_max_functions_per_app'] !== null ? max(1, min(1000, (int) $stored['default_user_max_functions_per_app'])) : null)
                    : $defaults['default_user_max_functions_per_app'],
                'default_user_max_connections_per_app' => max(1, min(10000, (int) ($stored['default_user_max_connections_per_app'] ?? $defaults['default_user_max_connections_per_app']))),
                'default_rate_limit_enabled' => array_key_exists('default_rate_limit_enabled', $stored)
                    ? (bool) $stored['default_rate_limit_enabled']
                    : $defaults['default_rate_limit_enabled'],
                'default_rate_limit_key_by' => $keyBy,
                'default_api_rate_limit' => max(10, min(10000, (int) ($stored['default_api_rate_limit'] ?? $defaults['default_api_rate_limit']))),
                'default_auth_rate_limit' => max(5, min(2000, (int) ($stored['default_auth_rate_limit'] ?? $defaults['default_auth_rate_limit']))),
                'default_functions_rate_limit' => max(5, min(5000, (int) ($stored['default_functions_rate_limit'] ?? $defaults['default_functions_rate_limit']))),
                'default_storage_rate_limit' => max(5, min(2000, (int) ($stored['default_storage_rate_limit'] ?? $defaults['default_storage_rate_limit']))),
                'default_mcp_rate_limit' => max(10, min(5000, (int) ($stored['default_mcp_rate_limit'] ?? $defaults['default_mcp_rate_limit']))),
                'default_function_mail_per_minute' => max(1, min(500, (int) ($stored['default_function_mail_per_minute'] ?? $defaults['default_function_mail_per_minute']))),
                'default_function_mail_per_invocation' => max(1, min(25, (int) ($stored['default_function_mail_per_invocation'] ?? $defaults['default_function_mail_per_invocation']))),
                'default_function_mail_max_recipients' => max(1, min(50, (int) ($stored['default_function_mail_max_recipients'] ?? $defaults['default_function_mail_max_recipients']))),
                'default_function_http_per_invocation' => max(1, min(25, (int) ($stored['default_function_http_per_invocation'] ?? $defaults['default_function_http_per_invocation']))),
                'default_function_http_timeout_seconds' => max(1, min(4, (int) ($stored['default_function_http_timeout_seconds'] ?? $defaults['default_function_http_timeout_seconds']))),
                'default_realtime_enabled' => array_key_exists('default_realtime_enabled', $stored)
                    ? (bool) $stored['default_realtime_enabled']
                    : $defaults['default_realtime_enabled'],
                'default_realtime_max_connections' => max(1, min(10000, (int) ($stored['default_realtime_max_connections'] ?? $defaults['default_realtime_max_connections']))),
                'default_realtime_max_payload_kb' => max(1, min(256, (int) ($stored['default_realtime_max_payload_kb'] ?? $defaults['default_realtime_max_payload_kb']))),
                'default_realtime_require_auth' => array_key_exists('default_realtime_require_auth', $stored)
                    ? (bool) $stored['default_realtime_require_auth']
                    : $defaults['default_realtime_require_auth'],
                'default_push_enabled' => array_key_exists('default_push_enabled', $stored)
                    ? (bool) $stored['default_push_enabled']
                    : $defaults['default_push_enabled'],
                'default_push_max_devices' => max(1, min(100000, (int) ($stored['default_push_max_devices'] ?? $defaults['default_push_max_devices']))),
                'default_push_default_ttl_seconds' => max(60, min(2419200, (int) ($stored['default_push_default_ttl_seconds'] ?? $defaults['default_push_default_ttl_seconds']))),
                'default_push_require_auth_to_register' => array_key_exists('default_push_require_auth_to_register', $stored)
                    ? (bool) $stored['default_push_require_auth_to_register']
                    : $defaults['default_push_require_auth_to_register'],
                'default_push_allow_secret_key_send' => array_key_exists('default_push_allow_secret_key_send', $stored)
                    ? (bool) $stored['default_push_allow_secret_key_send']
                    : $defaults['default_push_allow_secret_key_send'],
                'default_push_vapid_subject' => $vapidSubject,
                'global_max_storage_mb' => array_key_exists('global_max_storage_mb', $stored)
                    ? ($stored['global_max_storage_mb'] !== null ? max(10, (int) $stored['global_max_storage_mb']) : null)
                    : $defaults['global_max_storage_mb'],
                'support_email' => $supportEmail,
                'log_api_requests' => array_key_exists('log_api_requests', $stored)
                    ? (bool) $stored['log_api_requests']
                    : $defaults['log_api_requests'],
                'log_auth_events' => array_key_exists('log_auth_events', $stored)
                    ? (bool) $stored['log_auth_events']
                    : $defaults['log_auth_events'],
                'log_storage_events' => array_key_exists('log_storage_events', $stored)
                    ? (bool) $stored['log_storage_events']
                    : $defaults['log_storage_events'],
                'log_function_executions' => array_key_exists('log_function_executions', $stored)
                    ? (bool) $stored['log_function_executions']
                    : $defaults['log_function_executions'],
                'log_mcp_requests' => array_key_exists('log_mcp_requests', $stored)
                    ? (bool) $stored['log_mcp_requests']
                    : $defaults['log_mcp_requests'],
                'log_level_info' => array_key_exists('log_level_info', $stored)
                    ? (bool) $stored['log_level_info']
                    : $defaults['log_level_info'],
                'log_level_warning' => array_key_exists('log_level_warning', $stored)
                    ? (bool) $stored['log_level_warning']
                    : $defaults['log_level_warning'],
                'log_level_error' => array_key_exists('log_level_error', $stored)
                    ? (bool) $stored['log_level_error']
                    : $defaults['log_level_error'],
                'log_system_enabled' => array_key_exists('log_system_enabled', $stored)
                    ? (bool) $stored['log_system_enabled']
                    : $defaults['log_system_enabled'],
                'log_system_level' => $systemLevel,
            ];

            Cache::put(self::CACHE_KEY, $resolved, now()->addMinutes(5));

            return $resolved;
        } catch (Throwable) {
            return $defaults;
        }
    }

    /**
     * Return only the granular logging toggles and system log level.
     *
     * @return array{
     *     log_api_requests: bool,
     *     log_auth_events: bool,
     *     log_storage_events: bool,
     *     log_function_executions: bool,
     *     log_mcp_requests: bool,
     *     log_level_info: bool,
     *     log_level_warning: bool,
     *     log_level_error: bool,
     *     log_system_enabled: bool,
     *     log_system_level: 'debug'|'info'|'warning'|'error'
     * }
     */
    public static function loggingSettings(): array
    {
        $all = self::allSettings();

        return [
            'log_api_requests' => $all['log_api_requests'],
            'log_auth_events' => $all['log_auth_events'],
            'log_storage_events' => $all['log_storage_events'],
            'log_function_executions' => $all['log_function_executions'],
            'log_mcp_requests' => $all['log_mcp_requests'],
            'log_level_info' => $all['log_level_info'],
            'log_level_warning' => $all['log_level_warning'],
            'log_level_error' => $all['log_level_error'],
            'log_system_enabled' => $all['log_system_enabled'],
            'log_system_level' => $all['log_system_level'],
        ];
    }

    /**
     * Return the configured platform support email address, or null if not configured yet.
     */
    public static function supportEmail(): ?string
    {
        return self::allSettings()['support_email'];
    }

    /**
     * Clear the cached platform settings snapshot.
     */
    public static function clearCache(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // Ignore cache errors during early boot or CLI teardown
        }
    }

    /**
     * Merge and persist a subset of platform settings.
     *
     * @param  array<string, mixed>  $values
     * @return array{
     *     default_user_expiration_days: int|null,
     *     default_user_max_storage_mb: int|null,
     *     default_user_max_apps: int,
     *     default_user_max_functions_per_app: int|null,
     *     default_user_max_connections_per_app: int,
     *     default_rate_limit_enabled: bool,
     *     default_rate_limit_key_by: 'app'|'ip',
     *     default_api_rate_limit: int,
     *     default_auth_rate_limit: int,
     *     default_functions_rate_limit: int,
     *     default_storage_rate_limit: int,
     *     default_mcp_rate_limit: int,
     *     default_function_mail_per_minute: int,
     *     default_function_mail_per_invocation: int,
     *     default_function_mail_max_recipients: int,
     *     default_function_http_per_invocation: int,
     *     default_function_http_timeout_seconds: int,
     *     default_realtime_enabled: bool,
     *     default_realtime_max_connections: int,
     *     default_realtime_max_payload_kb: int,
     *     default_realtime_require_auth: bool,
     *     default_push_enabled: bool,
     *     default_push_max_devices: int,
     *     default_push_default_ttl_seconds: int,
     *     default_push_require_auth_to_register: bool,
     *     default_push_allow_secret_key_send: bool,
     *     default_push_vapid_subject: string,
     *     global_max_storage_mb: int|null,
     *     support_email: string|null,
     *     log_api_requests: bool,
     *     log_auth_events: bool,
     *     log_storage_events: bool,
     *     log_function_executions: bool,
     *     log_mcp_requests: bool,
     *     log_level_info: bool,
     *     log_level_warning: bool,
     *     log_level_error: bool,
     *     log_system_enabled: bool,
     *     log_system_level: 'debug'|'info'|'warning'|'error'
     * }
     */
    public static function saveSettings(array $values): array
    {
        $current = self::allSettings();
        $merged = [...$current, ...$values];

        self::query()->updateOrCreate(
            ['key' => 'platform_defaults'],
            ['value' => $merged],
        );

        self::clearCache();

        return self::allSettings();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }
}
