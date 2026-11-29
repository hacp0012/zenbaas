<?php

namespace App\Mcp\Tools\Push;

use App\Mcp\Support\McpAppContext;
use App\Modules\Push\Services\PushService;
use App\Services\TenantManagerService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('send_push_notification')]
#[Description('Send a sovereign Zenbase Push notification (FCM-like API) to a single device token, list of tokens, topic, tenant user_id, or all registered devices.')]
#[IsDestructive]
class SendPushNotificationTool extends Tool
{
    public function __construct(
        public McpAppContext $context,
        public TenantManagerService $tenantManager,
        public PushService $pushService,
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
            'token' => ['nullable', 'string', 'max:128'],
            'tokens' => ['nullable', 'array', 'max:500'],
            'tokens.*' => ['string', 'max:128'],
            'topic' => ['nullable', 'string', 'max:64'],
            'user_id' => ['nullable', 'string', 'max:128'],
            'all' => ['nullable', 'boolean'],
            'title' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:2000'],
            'icon' => ['nullable', 'string', 'max:512'],
            'click_action' => ['nullable', 'string', 'max:512'],
            'data' => ['nullable', 'array'],
            'priority' => ['nullable', 'string', 'in:normal,high'],
            'ttl' => ['nullable', 'integer', 'min:60', 'max:2419200'],
        ]);

        $to = [];

        if (($validated['all'] ?? false) === true) {
            $to['all'] = true;
        } elseif (isset($validated['token']) && trim((string) $validated['token']) !== '') {
            $to['token'] = trim((string) $validated['token']);
        } elseif (is_array($validated['tokens'] ?? null) && $validated['tokens'] !== []) {
            $to['tokens'] = array_values($validated['tokens']);
        } elseif (isset($validated['topic']) && trim((string) $validated['topic']) !== '') {
            $to['topic'] = trim((string) $validated['topic']);
        } elseif (isset($validated['user_id']) && trim((string) $validated['user_id']) !== '') {
            $to['user_id'] = trim((string) $validated['user_id']);
        }

        if ($to === []) {
            return Response::error('Cible manquante : fournissez exactement un ciblage parmi `token`, `tokens`, `topic`, `user_id` ou `all: true`.');
        }

        $notification = [];

        foreach (['title', 'body', 'icon', 'click_action'] as $field) {
            if (isset($validated[$field]) && trim((string) $validated[$field]) !== '') {
                $notification[$field] = trim((string) $validated[$field]);
            }
        }

        $payload = [
            'to' => $to,
            'notification' => $notification,
            'data' => is_array($validated['data'] ?? null) ? $validated['data'] : [],
            'priority' => isset($validated['priority']) ? (string) $validated['priority'] : 'normal',
        ];

        if (isset($validated['ttl'])) {
            $payload['ttl'] = (int) $validated['ttl'];
        }

        $app = $this->context->app();
        $this->tenantManager->connect($app);

        try {
            $result = $this->pushService->send($app, $payload);
        } catch (InvalidArgumentException $exception) {
            return Response::error($exception->getMessage());
        }

        return Response::text(json_encode([
            'sent' => true,
            ...$result,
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
            'token' => $schema->string()
                ->description('Target a single device token (zb_push_...). Provide one targeting field: token, tokens, topic, user_id, or all.'),
            'tokens' => $schema->array()
                ->description('Target multiple device tokens (zb_push_...).')
                ->items($schema->string()),
            'topic' => $schema->string()
                ->description('Target all devices subscribed to a topic (e.g. "breaking-news").'),
            'user_id' => $schema->string()
                ->description('Target all registered devices belonging to a tenant user_id.'),
            'all' => $schema->boolean()
                ->description('Set to true to broadcast the push notification to all registered devices of this app.'),
            'title' => $schema->string()
                ->description('Notification title (e.g. "New order #42").'),
            'body' => $schema->string()
                ->description('Notification body text.'),
            'icon' => $schema->string()
                ->description('Optional icon URL displayed with the notification.'),
            'click_action' => $schema->string()
                ->description('Optional URL or deep link opened when the user clicks the notification.'),
            'data' => $schema->object()
                ->description('Optional custom JSON key-value payload delivered with the notification (for silent or data-driven pushes).'),
            'priority' => $schema->string()
                ->description('Delivery priority: "normal" or "high" (default: "normal").')
                ->enum(['normal', 'high']),
            'ttl' => $schema->integer()
                ->description('Store & Forward time-to-live in seconds (60 to 2419200). Defaults to app push settings.')
                ->min(60)
                ->max(2419200),
        ];
    }
}
