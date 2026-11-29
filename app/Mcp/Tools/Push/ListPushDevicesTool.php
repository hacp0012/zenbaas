<?php

namespace App\Mcp\Tools\Push;

use App\Mcp\Support\McpAppContext;
use App\Modules\Push\Services\PushService;
use App\Services\TenantManagerService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use stdClass;

#[Name('list_push_devices')]
#[Description('List registered Zenbase Push devices (token, platform, device_name, user_id, topics, last_seq_acked, last_seen_at). Never exposes Web Push encryption keys (p256dh/auth).')]
#[IsReadOnly]
class ListPushDevicesTool extends Tool
{
    public function __construct(
        public McpAppContext $context,
        public TenantManagerService $tenantManager,
    ) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'platform' => ['nullable', 'string', Rule::in(PushService::ALLOWED_PLATFORMS)],
            'topic' => ['nullable', 'string', 'max:64'],
            'user_id' => ['nullable', 'string', 'max:128'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $app = $this->context->app();
        $this->tenantManager->connect($app);

        $db = DB::connection('tenant');
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 50;

        $query = $db->table('push_devices');

        if (isset($validated['platform']) && trim((string) $validated['platform']) !== '') {
            $query->where('platform', trim((string) $validated['platform']));
        }

        if (isset($validated['user_id']) && trim((string) $validated['user_id']) !== '') {
            $query->where('user_id', trim((string) $validated['user_id']));
        }

        if (isset($validated['topic']) && trim((string) $validated['topic']) !== '') {
            $topicDeviceIds = $db->table('push_topics')
                ->where('topic', trim((string) $validated['topic']))
                ->pluck('device_id')
                ->all();

            if ($topicDeviceIds === []) {
                return Response::text(json_encode([
                    'devices' => [],
                    'returned' => 0,
                    'total' => 0,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            }

            $query->whereIn('id', $topicDeviceIds);
        }

        $total = (int) (clone $query)->count();
        $rows = $query->orderByDesc('updated_at')->limit($limit)->get();

        $deviceIds = $rows->pluck('id')->all();
        $topicMap = [];

        if ($deviceIds !== []) {
            $topicRows = $db->table('push_topics')
                ->whereIn('device_id', $deviceIds)
                ->orderBy('topic')
                ->get();

            foreach ($topicRows as $topicRow) {
                $topicMap[(string) $topicRow->device_id][] = (string) $topicRow->topic;
            }
        }

        $devices = $rows->map(static function (stdClass $row) use ($topicMap): array {
            $hasSubscription = is_string($row->subscription_json ?? null)
                && trim($row->subscription_json) !== '';

            return [
                'id' => (string) $row->id,
                'token' => (string) $row->token,
                'user_id' => $row->user_id !== null ? (string) $row->user_id : null,
                'platform' => (string) $row->platform,
                'device_name' => $row->device_name !== null ? (string) $row->device_name : null,
                'topics' => $topicMap[(string) $row->id] ?? [],
                'has_web_subscription' => $hasSubscription,
                'last_seq_acked' => (int) ($row->last_seq_acked ?? 0),
                'last_seen_at' => $row->last_seen_at !== null ? (string) $row->last_seen_at : null,
                'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
            ];
        })->all();

        return Response::text(json_encode([
            'devices' => $devices,
            'returned' => count($devices),
            'total' => $total,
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
            'platform' => $schema->string()
                ->description('Optional transport platform filter: web, ws, sse, android, desktop, or unifiedpush.')
                ->enum(PushService::ALLOWED_PLATFORMS),
            'topic' => $schema->string()
                ->description('Optional topic name filter (returns only devices subscribed to this topic).'),
            'user_id' => $schema->string()
                ->description('Optional tenant user_id filter.'),
            'limit' => $schema->integer()
                ->description('Maximum number of devices to return (1-200, default: 50).')
                ->min(1)
                ->max(200),
        ];
    }
}
