<?php

namespace App\Mcp\Tools\Push;

use App\Mcp\Support\McpAppContext;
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

#[Name('list_push_messages')]
#[Description('Inspect recent Store & Forward Zenbase Push delivery records (status, transport_used, error_message, seq, timestamps) to diagnose push delivery.')]
#[IsReadOnly]
class ListPushMessagesTool extends Tool
{
    /**
     * @var array<int, string>
     */
    private const ALLOWED_STATUSES = ['queued', 'delivered', 'acked', 'failed', 'expired'];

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
            'status' => ['nullable', 'string', Rule::in(self::ALLOWED_STATUSES)],
            'device_token' => ['nullable', 'string', 'max:128'],
            'batch_id' => ['nullable', 'string', 'max:64'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $app = $this->context->app();
        $this->tenantManager->connect($app);

        $db = DB::connection('tenant');
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 40;

        $query = $db->table('push_messages');

        if (isset($validated['status']) && trim((string) $validated['status']) !== '') {
            $query->where('status', trim((string) $validated['status']));
        }

        if (isset($validated['device_token']) && trim((string) $validated['device_token']) !== '') {
            $query->where('device_token', trim((string) $validated['device_token']));
        }

        if (isset($validated['batch_id']) && trim((string) $validated['batch_id']) !== '') {
            $query->where('batch_id', trim((string) $validated['batch_id']));
        }

        $total = (int) (clone $query)->count();
        $rows = $query->orderByDesc('seq')->limit($limit)->get();

        $messages = $rows->map(static function (stdClass $row): array {
            $decodedData = is_string($row->data ?? null)
                ? (json_decode($row->data, true) ?? [])
                : [];

            return [
                'id' => (string) $row->id,
                'seq' => (int) $row->seq,
                'batch_id' => (string) $row->batch_id,
                'device_token' => (string) $row->device_token,
                'notification' => [
                    'title' => $row->title !== null ? (string) $row->title : null,
                    'body' => $row->body !== null ? (string) $row->body : null,
                    'icon' => $row->icon !== null ? (string) $row->icon : null,
                    'click_action' => $row->click_action !== null ? (string) $row->click_action : null,
                ],
                'data' => is_array($decodedData) ? $decodedData : [],
                'priority' => (string) ($row->priority ?? 'normal'),
                'status' => (string) ($row->status ?? 'queued'),
                'transport_used' => $row->transport_used !== null ? (string) $row->transport_used : null,
                'error_message' => $row->error_message !== null ? (string) $row->error_message : null,
                'expires_at' => $row->expires_at !== null ? (string) $row->expires_at : null,
                'delivered_at' => $row->delivered_at !== null ? (string) $row->delivered_at : null,
                'acked_at' => $row->acked_at !== null ? (string) $row->acked_at : null,
                'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
            ];
        })->all();

        $statusCounts = [
            'queued' => (int) $db->table('push_messages')->where('status', 'queued')->count(),
            'delivered' => (int) $db->table('push_messages')->where('status', 'delivered')->count(),
            'acked' => (int) $db->table('push_messages')->where('status', 'acked')->count(),
            'failed' => (int) $db->table('push_messages')->where('status', 'failed')->count(),
            'expired' => (int) $db->table('push_messages')->where('status', 'expired')->count(),
        ];

        return Response::text(json_encode([
            'messages' => $messages,
            'returned' => count($messages),
            'total' => $total,
            'summary' => $statusCounts,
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
            'status' => $schema->string()
                ->description('Optional delivery status filter: queued, delivered, acked, failed, or expired.')
                ->enum(self::ALLOWED_STATUSES),
            'device_token' => $schema->string()
                ->description('Optional device token filter (zb_push_...).'),
            'batch_id' => $schema->string()
                ->description('Optional batch UUID filter returned by send_push_notification.'),
            'limit' => $schema->integer()
                ->description('Maximum number of push messages to return (1-100, default: 40).')
                ->min(1)
                ->max(100),
        ];
    }
}
