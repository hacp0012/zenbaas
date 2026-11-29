<?php

namespace App\Mcp\Tools\Push;

use App\Mcp\Support\McpAppContext;
use App\Services\TenantManagerService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use stdClass;

#[Name('list_push_topics')]
#[Description('List active Zenbase Push topics with their subscriber device counts.')]
#[IsReadOnly]
class ListPushTopicsTool extends Tool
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
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $app = $this->context->app();
        $this->tenantManager->connect($app);

        $db = DB::connection('tenant');
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 50;

        $totalDevices = (int) $db->table('push_devices')->count();
        $totalTopics = (int) $db->table('push_topics')->distinct()->count('topic');

        $topics = $db->table('push_topics')
            ->selectRaw('topic, COUNT(*) as subscribers_count')
            ->groupBy('topic')
            ->orderByDesc('subscribers_count')
            ->orderBy('topic')
            ->limit($limit)
            ->get()
            ->map(static fn (stdClass $row): array => [
                'topic' => (string) $row->topic,
                'subscribers_count' => (int) $row->subscribers_count,
            ])
            ->all();

        return Response::text(json_encode([
            'topics' => $topics,
            'returned' => count($topics),
            'total_topics' => $totalTopics,
            'total_devices' => $totalDevices,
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
            'limit' => $schema->integer()
                ->description('Maximum number of topics to return (1-200, default: 50).')
                ->min(1)
                ->max(200),
        ];
    }
}
