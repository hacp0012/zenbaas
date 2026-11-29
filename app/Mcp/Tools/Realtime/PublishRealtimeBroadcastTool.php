<?php

namespace App\Mcp\Tools\Realtime;

use App\Mcp\Support\McpAppContext;
use App\Modules\Realtime\Services\RealtimePublisherService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('publish_realtime_broadcast')]
#[Description('Publish an ephemeral Realtime broadcast event on a channel (broadcast:<channel>) to all connected WebSocket/SSE clients subscribed to that room.')]
#[IsDestructive]
class PublishRealtimeBroadcastTool extends Tool
{
    public function __construct(
        public McpAppContext $context,
        public RealtimePublisherService $realtimePublisher,
    ) {}

    /**
     * Only expose this tool when Realtime & Push write actions are explicitly allowed.
     */
    public function shouldRegister(): bool
    {
        return $this->context->canManageRealtimePush();
    }

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'channel' => ['required', 'string', 'max:64'],
            'event' => ['required', 'string', 'max:64'],
            'payload' => ['nullable', 'array'],
        ]);

        $app = $this->context->app();
        $settings = $app->realtimeSettings();

        if (! $settings['enabled']) {
            return Response::error('Zenbase Realtime est désactivé pour cette application.');
        }

        if (! $settings['allow_broadcast']) {
            return Response::error('Les événements Broadcast Realtime sont désactivés pour cette application.');
        }

        if (! $this->realtimePublisher->isServerConfigured()) {
            return Response::error('Le serveur Zenbase Realtime n\'est pas configuré sur cette instance.');
        }

        $channel = (string) $validated['channel'];
        $event = (string) $validated['event'];
        $payload = is_array($validated['payload'] ?? null) ? $validated['payload'] : [];

        try {
            $published = $this->realtimePublisher->publishBroadcast(
                app: $app,
                channel: $channel,
                event: $event,
                payload: $payload,
                senderId: 'mcp',
                useDefer: false,
            );
        } catch (InvalidArgumentException $exception) {
            return Response::error($exception->getMessage());
        }

        if (! $published) {
            return Response::error('Échec de publication vers le serveur Zenbase Realtime (vérifiez qu\'il est en ligne).');
        }

        return Response::text(json_encode([
            'published' => true,
            'channel' => str_starts_with(trim($channel), 'broadcast:')
                ? substr(trim($channel), 10)
                : trim($channel),
            'event' => trim($event),
            'payload' => $payload,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Get the tool's input schema.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'channel' => $schema->string()
                ->description('Broadcast room name (e.g. "alerts" or "room-1", without needing the "broadcast:" prefix).')
                ->required(),
            'event' => $schema->string()
                ->description('Event name emitted to subscribers (e.g. "announcement", "typing").')
                ->required(),
            'payload' => $schema->object()
                ->description('Optional JSON object payload sent to subscribed clients.'),
        ];
    }
}
