<?php

namespace App\Mcp\Tools\Realtime;

use App\Mcp\Support\McpAppContext;
use App\Modules\Realtime\Services\RealtimePublisherService;
use App\Modules\Realtime\Services\RealtimeTokenService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_realtime_status')]
#[Description('Inspect the application\'s Zenbase Realtime (WebSocket & SSE) configuration, public endpoints, and live connection/channel metrics from the Realtime server.')]
#[IsReadOnly]
class GetRealtimeStatusTool extends Tool
{
    public function __construct(
        public McpAppContext $context,
        public RealtimePublisherService $realtimePublisher,
        public RealtimeTokenService $realtimeTokenService,
    ) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $app = $this->context->app();
        $settings = $app->realtimeSettings();
        $serverConfigured = $this->realtimePublisher->isServerConfigured();
        $stats = $serverConfigured ? $this->realtimePublisher->fetchAppStats($app) : null;

        return Response::text(json_encode([
            'app_id' => $app->id,
            'app_name' => $app->name,
            'settings' => $settings,
            'server' => [
                'configured' => $serverConfigured,
                'online' => $stats !== null,
                'ws_url' => $this->realtimeTokenService->publicWebSocketUrl(),
                'sse_url' => $this->realtimeTokenService->publicSseUrl(),
            ],
            'stats' => $stats,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
