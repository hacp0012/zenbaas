<?php

namespace App\Mcp\Resources;

use App\Mcp\Support\McpAppContext;
use App\Modules\Auth\Models\TenantUser;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Modules\Realtime\Services\RealtimePublisherService;
use App\Modules\Realtime\Services\RealtimeTokenService;
use App\Modules\Storage\Services\StorageManagerService;
use App\Services\TenantManagerService;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('app_overview')]
#[Description('Consolidated JSON overview of the current Zenbase application: collections, schemas, functions, CORS origins, storage usage, Realtime & Push configuration, and MCP permissions.')]
#[Uri('zenbase://app/overview')]
#[MimeType('application/json')]
class AppOverviewResource extends Resource
{
    public function __construct(
        public McpAppContext $context,
        public TenantManagerService $tenantManager,
        public NoSqlDatabaseEngine $databaseEngine,
        public StorageManagerService $storageManager,
        public RealtimePublisherService $realtimePublisher,
        public RealtimeTokenService $realtimeTokenService,
    ) {}

    /**
     * Handle the resource request.
     */
    public function handle(Request $request): Response
    {
        $app = $this->context->app();
        $this->tenantManager->connect($app);

        $collections = $this->databaseEngine->listCollections();
        $globalEnvKeys = is_array($app->settings['env_variables'] ?? null)
            ? array_map('strval', array_keys($app->settings['env_variables']))
            : [];

        $tenantDb = DB::connection('tenant');
        $pushSettings = $app->pushSettings();
        $pushDevicesCount = (int) $tenantDb->table('push_devices')->count();
        $pushTopicsCount = (int) $tenantDb->table('push_topics')->distinct()->count('topic');

        $functions = $app->functions()
            ->orderBy('name')
            ->get(['id', 'name', 'runtime', 'description', 'is_active', 'updated_at'])
            ->toArray();

        $payload = [
            'app' => [
                'id' => $app->id,
                'name' => $app->name,
                'description' => $app->description,
                'public_key' => $app->public_key,
                'api_base_url' => url('/api/v1'),
                'database_size_bytes' => $this->tenantManager->getDatabaseSizeBytes($app),
                'tenant_users_count' => TenantUser::query()->count(),
                'cors_origins' => $app->corsOrigins()->orderBy('origin')->pluck('origin')->values()->all(),
                'global_env_keys' => $globalEnvKeys,
                'mcp_permissions' => $app->mcpSettings(),
            ],
            'collections' => $collections,
            'functions' => $functions,
            'functions_quota' => $app->functionsQuotaSummary(count($functions)),
            'storage_usage' => $this->storageManager->getStorageUsageSummary($app),
            'realtime' => [
                'settings' => $app->realtimeSettings(),
                'server_configured' => $this->realtimePublisher->isServerConfigured(),
                'ws_url' => $this->realtimeTokenService->publicWebSocketUrl(),
                'sse_url' => $this->realtimeTokenService->publicSseUrl(),
            ],
            'push' => [
                'settings' => $pushSettings,
                'has_vapid_keys' => $pushSettings['vapid_public_key'] !== null,
                'devices_count' => $pushDevicesCount,
                'topics_count' => $pushTopicsCount,
                'unifiedpush_endpoint_template' => url("/api/v1/push/unifiedpush/{$app->id}/{device_token}"),
            ],
        ];

        return Response::text(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
