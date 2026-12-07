<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\App;
use App\Models\AppFile;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\TenantManagerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AdminSettingsController extends Controller
{
    public function __construct(public TenantManagerService $tenantManager) {}

    /**
     * Display the global platform default settings page (Users & Rate Limits).
     */
    public function configs(): Response
    {
        return Inertia::render('admin/settings/configs', [
            'configs' => PlatformSetting::allSettings(),
        ]);
    }

    /**
     * Save the global platform default settings (Users & Rate Limits).
     */
    public function updateConfigs(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'default_user_expiration_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'default_user_max_storage_mb' => ['nullable', 'integer', 'min:1', 'max:1048576'],
            'default_user_max_apps' => ['required', 'integer', 'min:1', 'max:1000'],
            'default_user_max_functions_per_app' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'default_user_max_connections_per_app' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'default_rate_limit_enabled' => ['required', 'boolean'],
            'default_rate_limit_key_by' => ['required', 'string', 'in:app,ip'],
            'default_api_rate_limit' => ['required', 'integer', 'min:10', 'max:10000'],
            'default_auth_rate_limit' => ['required', 'integer', 'min:5', 'max:2000'],
            'default_functions_rate_limit' => ['required', 'integer', 'min:5', 'max:5000'],
            'default_storage_rate_limit' => ['required', 'integer', 'min:5', 'max:2000'],
            'default_mcp_rate_limit' => ['required', 'integer', 'min:10', 'max:5000'],
            'default_function_mail_per_minute' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'default_function_mail_per_invocation' => ['sometimes', 'integer', 'min:1', 'max:25'],
            'default_function_mail_max_recipients' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'default_function_http_per_invocation' => ['sometimes', 'integer', 'min:1', 'max:25'],
            'default_function_http_timeout_seconds' => ['sometimes', 'integer', 'min:1', 'max:4'],
            'default_realtime_enabled' => ['sometimes', 'boolean'],
            'default_realtime_max_connections' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'default_realtime_max_payload_kb' => ['sometimes', 'integer', 'min:1', 'max:256'],
            'default_realtime_require_auth' => ['sometimes', 'boolean'],
            'default_push_enabled' => ['sometimes', 'boolean'],
            'default_push_max_devices' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'default_push_default_ttl_seconds' => ['sometimes', 'integer', 'min:60', 'max:2419200'],
            'default_push_require_auth_to_register' => ['sometimes', 'boolean'],
            'default_push_allow_secret_key_send' => ['sometimes', 'boolean'],
            'default_push_vapid_subject' => ['sometimes', 'string', 'max:160'],
            'support_email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'log_api_requests' => ['sometimes', 'boolean'],
            'log_auth_events' => ['sometimes', 'boolean'],
            'log_storage_events' => ['sometimes', 'boolean'],
            'log_function_executions' => ['sometimes', 'boolean'],
            'log_mcp_requests' => ['sometimes', 'boolean'],
            'log_level_info' => ['sometimes', 'boolean'],
            'log_level_warning' => ['sometimes', 'boolean'],
            'log_level_error' => ['sometimes', 'boolean'],
            'log_system_enabled' => ['sometimes', 'boolean'],
            'log_system_level' => ['sometimes', 'string', 'in:debug,info,warning,error'],
        ]);

        $current = PlatformSetting::allSettings();

        $supportEmail = array_key_exists('support_email', $validated)
            ? (is_string($validated['support_email']) && trim($validated['support_email']) !== ''
                ? mb_strtolower(trim($validated['support_email']))
                : null)
            : $current['support_email'];

        $vapidSubject = array_key_exists('default_push_vapid_subject', $validated)
            && is_string($validated['default_push_vapid_subject'])
            && trim($validated['default_push_vapid_subject']) !== ''
            ? trim($validated['default_push_vapid_subject'])
            : $current['default_push_vapid_subject'];

        PlatformSetting::saveSettings([
            'default_user_expiration_days' => $validated['default_user_expiration_days'] !== null
                ? (int) $validated['default_user_expiration_days']
                : null,
            'default_user_max_storage_mb' => $validated['default_user_max_storage_mb'] !== null
                ? (int) $validated['default_user_max_storage_mb']
                : null,
            'default_user_max_apps' => (int) $validated['default_user_max_apps'],
            'default_user_max_functions_per_app' => array_key_exists('default_user_max_functions_per_app', $validated)
                ? ($validated['default_user_max_functions_per_app'] !== null ? (int) $validated['default_user_max_functions_per_app'] : null)
                : $current['default_user_max_functions_per_app'],
            'default_user_max_connections_per_app' => (int) ($validated['default_user_max_connections_per_app'] ?? $current['default_user_max_connections_per_app']),
            'default_rate_limit_enabled' => (bool) $validated['default_rate_limit_enabled'],
            'default_rate_limit_key_by' => $validated['default_rate_limit_key_by'] === 'ip' ? 'ip' : 'app',
            'default_api_rate_limit' => (int) $validated['default_api_rate_limit'],
            'default_auth_rate_limit' => (int) $validated['default_auth_rate_limit'],
            'default_functions_rate_limit' => (int) $validated['default_functions_rate_limit'],
            'default_storage_rate_limit' => (int) $validated['default_storage_rate_limit'],
            'default_mcp_rate_limit' => (int) $validated['default_mcp_rate_limit'],
            'default_function_mail_per_minute' => (int) ($validated['default_function_mail_per_minute'] ?? $current['default_function_mail_per_minute']),
            'default_function_mail_per_invocation' => (int) ($validated['default_function_mail_per_invocation'] ?? $current['default_function_mail_per_invocation']),
            'default_function_mail_max_recipients' => (int) ($validated['default_function_mail_max_recipients'] ?? $current['default_function_mail_max_recipients']),
            'default_function_http_per_invocation' => (int) ($validated['default_function_http_per_invocation'] ?? $current['default_function_http_per_invocation']),
            'default_function_http_timeout_seconds' => (int) ($validated['default_function_http_timeout_seconds'] ?? $current['default_function_http_timeout_seconds']),
            'default_realtime_enabled' => array_key_exists('default_realtime_enabled', $validated)
                ? (bool) $validated['default_realtime_enabled']
                : $current['default_realtime_enabled'],
            'default_realtime_max_connections' => (int) ($validated['default_realtime_max_connections'] ?? $current['default_realtime_max_connections']),
            'default_realtime_max_payload_kb' => (int) ($validated['default_realtime_max_payload_kb'] ?? $current['default_realtime_max_payload_kb']),
            'default_realtime_require_auth' => array_key_exists('default_realtime_require_auth', $validated)
                ? (bool) $validated['default_realtime_require_auth']
                : $current['default_realtime_require_auth'],
            'default_push_enabled' => array_key_exists('default_push_enabled', $validated)
                ? (bool) $validated['default_push_enabled']
                : $current['default_push_enabled'],
            'default_push_max_devices' => (int) ($validated['default_push_max_devices'] ?? $current['default_push_max_devices']),
            'default_push_default_ttl_seconds' => (int) ($validated['default_push_default_ttl_seconds'] ?? $current['default_push_default_ttl_seconds']),
            'default_push_require_auth_to_register' => array_key_exists('default_push_require_auth_to_register', $validated)
                ? (bool) $validated['default_push_require_auth_to_register']
                : $current['default_push_require_auth_to_register'],
            'default_push_allow_secret_key_send' => array_key_exists('default_push_allow_secret_key_send', $validated)
                ? (bool) $validated['default_push_allow_secret_key_send']
                : $current['default_push_allow_secret_key_send'],
            'default_push_vapid_subject' => $vapidSubject,
            'support_email' => $supportEmail,
            'log_api_requests' => array_key_exists('log_api_requests', $validated)
                ? (bool) $validated['log_api_requests']
                : $current['log_api_requests'],
            'log_auth_events' => array_key_exists('log_auth_events', $validated)
                ? (bool) $validated['log_auth_events']
                : $current['log_auth_events'],
            'log_storage_events' => array_key_exists('log_storage_events', $validated)
                ? (bool) $validated['log_storage_events']
                : $current['log_storage_events'],
            'log_function_executions' => array_key_exists('log_function_executions', $validated)
                ? (bool) $validated['log_function_executions']
                : $current['log_function_executions'],
            'log_mcp_requests' => array_key_exists('log_mcp_requests', $validated)
                ? (bool) $validated['log_mcp_requests']
                : $current['log_mcp_requests'],
            'log_level_info' => array_key_exists('log_level_info', $validated)
                ? (bool) $validated['log_level_info']
                : $current['log_level_info'],
            'log_level_warning' => array_key_exists('log_level_warning', $validated)
                ? (bool) $validated['log_level_warning']
                : $current['log_level_warning'],
            'log_level_error' => array_key_exists('log_level_error', $validated)
                ? (bool) $validated['log_level_error']
                : $current['log_level_error'],
            'log_system_enabled' => array_key_exists('log_system_enabled', $validated)
                ? (bool) $validated['log_system_enabled']
                : $current['log_system_enabled'],
            'log_system_level' => array_key_exists('log_system_level', $validated)
                ? (string) $validated['log_system_level']
                : $current['log_system_level'],
        ]);

        return back()->with('success', 'Configurations globales par défaut enregistrées avec succès.');
    }

    /**
     * Save only the granular platform logging & performance controls (from Diagnostic Logs or Settings).
     */
    public function updateLogging(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'log_api_requests' => ['required', 'boolean'],
            'log_auth_events' => ['required', 'boolean'],
            'log_storage_events' => ['required', 'boolean'],
            'log_function_executions' => ['required', 'boolean'],
            'log_mcp_requests' => ['required', 'boolean'],
            'log_level_info' => ['required', 'boolean'],
            'log_level_warning' => ['required', 'boolean'],
            'log_level_error' => ['required', 'boolean'],
            'log_system_enabled' => ['required', 'boolean'],
            'log_system_level' => ['required', 'string', 'in:debug,info,warning,error'],
        ]);

        PlatformSetting::saveSettings([
            'log_api_requests' => (bool) $validated['log_api_requests'],
            'log_auth_events' => (bool) $validated['log_auth_events'],
            'log_storage_events' => (bool) $validated['log_storage_events'],
            'log_function_executions' => (bool) $validated['log_function_executions'],
            'log_mcp_requests' => (bool) $validated['log_mcp_requests'],
            'log_level_info' => (bool) $validated['log_level_info'],
            'log_level_warning' => (bool) $validated['log_level_warning'],
            'log_level_error' => (bool) $validated['log_level_error'],
            'log_system_enabled' => (bool) $validated['log_system_enabled'],
            'log_system_level' => (string) $validated['log_system_level'],
        ]);

        return back()->with('success', 'Préférences de journalisation mises à jour avec succès.');
    }

    /**
     * Display the global platform Storage quota configuration and usage charts page.
     */
    public function storage(): Response
    {
        $settings = PlatformSetting::allSettings();
        $apps = App::query()->with('user:id,name,email')->get();

        $totalDbBytes = 0;
        $storageByApp = [];

        $fileBytesByApp = AppFile::query()
            ->selectRaw('app_id, COALESCE(SUM(size), 0) as total_bytes, COUNT(*) as files_count')
            ->groupBy('app_id')
            ->get()
            ->keyBy('app_id');

        foreach ($apps as $app) {
            $dbBytes = $this->tenantManager->getDatabaseSizeBytes($app);
            $totalDbBytes += $dbBytes;

            /** @var object{total_bytes: int|string, files_count: int|string}|null $fileRow */
            $fileRow = $fileBytesByApp->get($app->id);
            $fileBytes = $fileRow ? (int) $fileRow->total_bytes : 0;
            $filesCount = $fileRow ? (int) $fileRow->files_count : 0;

            $storageByApp[] = [
                'id' => $app->id,
                'name' => $app->name,
                'owner' => $app->user instanceof User ? $app->user->name : '—',
                'db_bytes' => $dbBytes,
                'files_bytes' => $fileBytes,
                'total_bytes' => $dbBytes + $fileBytes,
                'files_count' => $filesCount,
            ];
        }

        usort($storageByApp, fn (array $a, array $b): int => $b['total_bytes'] <=> $a['total_bytes']);

        $totalFileBytes = (int) AppFile::query()->sum('size');
        $totalFilesCount = AppFile::query()->count();

        // Storage breakdown by file MIME category
        $imageBytes = (int) AppFile::query()->where('mime_type', 'like', 'image/%')->sum('size');
        $pdfBytes = (int) AppFile::query()->where('mime_type', 'application/pdf')->sum('size');
        $mediaBytes = (int) AppFile::query()
            ->where(function ($q): void {
                $q->where('mime_type', 'like', 'video/%')
                    ->orWhere('mime_type', 'like', 'audio/%');
            })
            ->sum('size');
        $codeBytes = (int) AppFile::query()
            ->where(function ($q): void {
                $q->where('mime_type', 'like', 'text/%')
                    ->orWhere('mime_type', 'like', '%json%')
                    ->orWhere('mime_type', 'like', '%javascript%')
                    ->orWhere('mime_type', 'like', '%xml%')
                    ->orWhere('mime_type', 'like', '%php%');
            })
            ->sum('size');
        $otherFileBytes = max(0, $totalFileBytes - ($imageBytes + $pdfBytes + $mediaBytes + $codeBytes));

        // Top storage consumers by User
        $userStorageRows = DB::table('app_files')
            ->join('apps', 'app_files.app_id', '=', 'apps.id')
            ->join('users', 'apps.user_id', '=', 'users.id')
            ->selectRaw('users.id, users.name, users.email, users.max_storage_mb, COALESCE(SUM(app_files.size), 0) as used_bytes, COUNT(app_files.id) as files_count')
            ->groupBy('users.id', 'users.name', 'users.email', 'users.max_storage_mb')
            ->orderByDesc('used_bytes')
            ->limit(8)
            ->get()
            ->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'email' => (string) $row->email,
                'max_storage_mb' => $row->max_storage_mb !== null ? (int) $row->max_storage_mb : null,
                'used_bytes' => (int) $row->used_bytes,
                'files_count' => (int) $row->files_count,
            ])
            ->all();

        $totalUsedBytes = $totalDbBytes + $totalFileBytes;
        $globalMaxMb = $settings['global_max_storage_mb'];
        $globalMaxBytes = $globalMaxMb !== null ? $globalMaxMb * 1024 * 1024 : null;

        return Inertia::render('admin/settings/storage', [
            'storageConfig' => [
                'global_max_storage_mb' => $globalMaxMb,
                'global_max_storage_bytes' => $globalMaxBytes,
            ],
            'storageSummary' => [
                'total_used_bytes' => $totalUsedBytes,
                'files_bytes' => $totalFileBytes,
                'databases_bytes' => $totalDbBytes,
                'total_files_count' => $totalFilesCount,
                'total_apps_count' => $apps->count(),
                'total_users_count' => User::query()->where('is_admin', false)->count(),
                'remaining_bytes' => $globalMaxBytes !== null ? max(0, $globalMaxBytes - $totalUsedBytes) : null,
            ],
            'mimeBreakdown' => [
                ['label' => 'Bases SQLite', 'bytes' => $totalDbBytes, 'color' => '#10b981'],
                ['label' => 'Images', 'bytes' => $imageBytes, 'color' => '#3b82f6'],
                ['label' => 'Documents PDF', 'bytes' => $pdfBytes, 'color' => '#f43f5e'],
                ['label' => 'Vidéo / Audio', 'bytes' => $mediaBytes, 'color' => '#8b5cf6'],
                ['label' => 'Code / JSON / Texte', 'bytes' => $codeBytes, 'color' => '#f59e0b'],
                ['label' => 'Autres fichiers', 'bytes' => $otherFileBytes, 'color' => '#64748b'],
            ],
            'topApps' => array_slice($storageByApp, 0, 8),
            'topUsers' => $userStorageRows,
        ]);
    }

    /**
     * Save the global maximum storage limit for the Zenbase platform.
     */
    public function updateStorage(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'global_max_storage_mb' => ['nullable', 'integer', 'min:10', 'max:104857600'],
        ]);

        $limitMb = $validated['global_max_storage_mb'] !== null
            ? (int) $validated['global_max_storage_mb']
            : null;

        PlatformSetting::saveSettings([
            'global_max_storage_mb' => $limitMb,
        ]);

        $message = $limitMb !== null
            ? "Quota global de stockage défini à {$limitMb} Mo."
            : 'Quota global de stockage défini sur Illimité.';

        return back()->with('success', $message);
    }
}
