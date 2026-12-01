<?php

use App\Mail\WebFunctionMail;
use App\Mcp\Prompts\BuildWebFunctionPrompt;
use App\Mcp\Prompts\DebugWebFunctionPrompt;
use App\Mcp\Resources\FunctionCodeResource;
use App\Mcp\Resources\FunctionJsStubsResource;
use App\Mcp\Servers\ZenbaseAppServer;
use App\Mcp\Support\McpAppContext;
use App\Mcp\Tools\Functions\GetFunctionCodeTool;
use App\Mcp\Tools\Functions\ListFunctionsTool;
use App\Mcp\Tools\Functions\UpsertFunctionTool;
use App\Models\App;
use App\Models\User;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Modules\Functions\Models\AppFunction;
use App\Modules\Functions\Services\FunctionHttpClient;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Config::set('zenbase.functions.js_enabled', true);
    Config::set('zenbase.functions.js_runner_url', 'http://127.0.0.1:6002');
    Config::set('zenbase.functions.js_runner_secret', 'test-js-runner-secret-2026');
    Config::set('zenbase.functions.js_timeout_ms', 5000);
    Config::set('zenbase.functions.js_max_rpc_rounds', 25);
});

afterEach(function (): void {
    FunctionHttpClient::setDnsResolver(null);
});

test('dashboard allows creating, updating, uploading, downloading JS functions and enforces ownership 404', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);

    $jsCode = <<<'JS'
export default async function (event, context) {
    return {
        status: 200,
        data: { hello: event.payload?.name ?? 'world' },
    };
}
JS;

    // Create JS function
    $this->actingAs($owner)
        ->post("/dashboard/apps/{$app->id}/functions", [
            'name' => 'hello-js',
            'runtime' => 'js',
            'description' => 'Ma fonction JS',
            'code' => $jsCode,
            'redirect_to_editor' => true,
        ])
        ->assertRedirect();

    $fn = $app->functions()->where('name', 'hello-js')->firstOrFail();
    expect($fn->runtime)->toBe(AppFunction::RUNTIME_JS);
    expect($fn->isJavaScript())->toBeTrue();
    expect($fn->fileExtension())->toBe('js');

    // Download .js file
    $download = $this->actingAs($owner)
        ->get("/dashboard/apps/{$app->id}/functions/{$fn->id}/download")
        ->assertOk();
    expect((string) $download->headers->get('Content-Disposition'))->toContain('hello-js.js');
    expect((string) $download->getContent())->toContain('export default async function');

    // Download JS/TS IDE stubs (.d.ts)
    $stubs = $this->actingAs($owner)
        ->get('/dashboard/stubs/zenbase-functions.d.ts')
        ->assertOk();
    expect((string) $stubs->headers->get('Content-Disposition'))->toContain('zenbase-functions.d.ts');

    // Upload a .js file auto-detects runtime = 'js'
    $uploaded = UploadedFile::fake()->createWithContent('webhook-handler.js', $jsCode);
    $this->actingAs($owner)
        ->post("/dashboard/apps/{$app->id}/functions/upload", [
            'file' => $uploaded,
        ])
        ->assertRedirect();

    $uploadedFn = $app->functions()->where('name', 'webhook-handler')->firstOrFail();
    expect($uploadedFn->runtime)->toBe(AppFunction::RUNTIME_JS);

    // Other user receives 404 on app function routes
    $this->actingAs($otherUser)
        ->get("/dashboard/apps/{$app->id}/functions/{$fn->id}/download")
        ->assertNotFound();

    // Static sandbox rejects forbidden JS constructs
    $this->actingAs($owner)
        ->post("/dashboard/apps/{$app->id}/functions", [
            'name' => 'bad-js',
            'runtime' => 'js',
            'code' => 'export default async function () { return process.env; }',
        ])
        ->assertSessionHasErrors('code');

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('api v1 invokes JS function with HMAC-signed Suspend/Resume RPC across database, storage, mail, http, realtime and push', function () {
    Mail::fake();
    Storage::fake('local');
    FunctionHttpClient::setDnsResolver(fn (string $host): array => ['93.184.216.34']);

    Config::set('zenbase.realtime.enabled', true);
    Config::set('zenbase.realtime.internal_url', 'http://127.0.0.1:6002');
    Config::set('zenbase.realtime.secret', 'test-js-runner-secret-2026');

    $app = App::factory()->create([
        'name' => 'JsTenantApp',
        'settings' => [
            'env_variables' => ['GLOBAL_FLAG' => 'enabled'],
            'realtime' => [
                'enabled' => true,
                'allow_broadcast' => true,
            ],
            'push' => [
                'enabled' => true,
            ],
        ],
    ]);

    $otherApp = App::factory()->create(['name' => 'IsolatedOtherApp']);

    $function = AppFunction::factory()->javascript()->create([
        'app_id' => $app->id,
        'name' => 'full-rpc-js',
        'env_variables' => ['LOCAL_KEY' => 'secret-local'],
    ]);

    $receivedResumeResults = [];

    Http::fake([
        'http://127.0.0.1:6002/internal/functions/start' => function (HttpClientRequest $request) {
            // Verify HMAC signature headers
            $timestamp = $request->header('X-Zenbase-Timestamp')[0] ?? '';
            $signature = $request->header('X-Zenbase-Signature')[0] ?? '';
            $expected = 'sha256='.hash_hmac('sha256', "{$timestamp}.{$request->body()}", 'test-js-runner-secret-2026');
            expect($signature)->toBe($expected);

            $body = $request->data();
            expect($body['env'])->toMatchArray([
                'GLOBAL_FLAG' => 'enabled',
                'LOCAL_KEY' => 'secret-local',
            ]);

            return Http::response([
                'state' => 'rpc_batch',
                'session_id' => 'sess-123',
                'calls' => [
                    [
                        'call_id' => 'c-db-create',
                        'service' => 'database',
                        'method' => 'create',
                        'args' => [
                            'collection' => 'orders',
                            'data' => ['item' => 'Laptop', 'amount' => 1200],
                        ],
                    ],
                    [
                        'call_id' => 'c-storage-upload',
                        'service' => 'storage',
                        'method' => 'upload',
                        'args' => [
                            'path' => 'reports/order.txt',
                            'contents' => 'Order confirmed',
                            'mime_type' => 'text/plain',
                        ],
                    ],
                    [
                        'call_id' => 'c-mail-send',
                        'service' => 'mail',
                        'method' => 'send',
                        'args' => [
                            'options' => [
                                'to' => 'buyer@example.com',
                                'subject' => 'Confirmation JS',
                                'text' => 'Merci pour votre commande',
                            ],
                        ],
                    ],
                    [
                        'call_id' => 'c-http-ok',
                        'service' => 'http',
                        'method' => 'request',
                        'args' => [
                            'method' => 'POST',
                            'url' => 'https://api.partner.example/webhook',
                            'json' => ['ok' => true],
                            'headers' => ['X-Custom' => 'zen'],
                        ],
                    ],
                    [
                        'call_id' => 'c-http-ssrf',
                        'service' => 'http',
                        'method' => 'request',
                        'args' => [
                            'method' => 'GET',
                            'url' => 'http://127.0.0.1/admin',
                        ],
                    ],
                    [
                        'call_id' => 'c-realtime',
                        'service' => 'realtime',
                        'method' => 'broadcast',
                        'args' => [
                            'channel' => 'orders',
                            'event' => 'created',
                            'payload' => ['amount' => 1200],
                        ],
                    ],
                    [
                        'call_id' => 'c-push',
                        'service' => 'push',
                        'method' => 'sendToTopic',
                        'args' => [
                            'topic' => 'vip',
                            'title' => 'Nouvelle commande',
                            'body' => 'Laptop 1200€',
                            'data' => ['amount' => 1200],
                        ],
                    ],
                ],
            ], 200);
        },
        'http://127.0.0.1:6002/internal/functions/resume' => function (HttpClientRequest $request) use (&$receivedResumeResults) {
            $body = $request->data();
            expect($body['session_id'])->toBe('sess-123');
            $receivedResumeResults = collect($body['results'])->keyBy('call_id')->all();

            return Http::response([
                'state' => 'completed',
                'status' => 201,
                'data' => [
                    'order_id' => $receivedResumeResults['c-db-create']['data']['id'] ?? null,
                    'ssrf_blocked' => $receivedResumeResults['c-http-ssrf']['ok'] === false,
                    'http_status' => $receivedResumeResults['c-http-ok']['data']['status'] ?? null,
                ],
                'stdout' => 'JS RPC batch done',
                'error' => null,
                'duration_ms' => 12.4,
            ], 200);
        },
        'https://api.partner.example/webhook' => Http::response(['accepted' => true], 202),
        'http://127.0.0.1:6002/internal/publish' => Http::response(['ok' => true, 'delivered' => 1], 200),
    ]);

    // Invoke via API v1
    $response = $this->postJson('/api/v1/functions/full-rpc-js/invoke', [
        'source' => 'checkout',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertStatus(201);

    expect($response->json('error'))->toBeNull();
    expect($response->json('data.order_id'))->toBeString();
    expect($response->json('data.ssrf_blocked'))->toBeTrue();
    expect($response->json('data.http_status'))->toBe(202);

    // Verify RPC results
    expect($receivedResumeResults['c-db-create']['ok'])->toBeTrue();
    expect($receivedResumeResults['c-storage-upload']['ok'])->toBeTrue();
    expect($receivedResumeResults['c-mail-send']['ok'])->toBeTrue();
    expect($receivedResumeResults['c-http-ok']['ok'])->toBeTrue();
    expect($receivedResumeResults['c-http-ssrf']['ok'])->toBeFalse();
    expect($receivedResumeResults['c-realtime']['ok'])->toBeTrue();
    expect($receivedResumeResults['c-push']['ok'])->toBeTrue();

    Mail::assertSent(WebFunctionMail::class, fn (WebFunctionMail $m): bool => $m->hasTo('buyer@example.com'));

    // Verify tenant SQLite isolation: record exists in $app, NOT in $otherApp
    $tenantManager = app(TenantManagerService::class);
    $engine = app(NoSqlDatabaseEngine::class);

    $tenantManager->connect($app);
    expect($engine->collection('orders')->get())->toHaveCount(1);

    $tenantManager->connect($otherApp);
    expect($engine->collection('orders')->get())->toHaveCount(0);

    // Verify API v1 list endpoint exposes runtime field
    $list = $this->getJson('/api/v1/functions', [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertOk();
    expect($list->json('data.0.runtime'))->toBe('js');

    // Verify execution log was persisted on AppFunction
    $function->refresh();
    expect($function->logs)->toBeArray()->not->toBeEmpty();
    expect($function->logs[0]['status'])->toBe(201);
    expect($function->logs[0]['output'])->toBe('JS RPC batch done');

    $tenantManager->deleteDatabase($app);
    $tenantManager->deleteDatabase($otherApp);
});

test('mcp tools support creating, listing and inspecting JS functions while preserving PHP default compatibility', function () {
    $app = App::factory()->create([
        'settings' => [
            'mcp' => [
                'enabled' => true,
                'read_only' => false,
                'allow_functions' => true,
            ],
        ],
    ]);

    app(McpAppContext::class)->setApp($app);

    // Create JS function via MCP upsert_function
    $upsertJs = ZenbaseAppServer::tool(UpsertFunctionTool::class, [
        'name' => 'mcp-js-fn',
        'runtime' => 'js',
        'description' => 'Created via MCP',
        'code' => 'export default async function (event, context) { return { status: 200, data: { ok: true } }; }',
    ]);
    $upsertJs->assertOk()->assertSee('"runtime": "js"');

    // Create PHP function via MCP without runtime param -> defaults to 'php'
    $upsertPhp = ZenbaseAppServer::tool(UpsertFunctionTool::class, [
        'name' => 'mcp-php-fn',
        'code' => 'return function($event, $context) { return ["status" => 200, "data" => ["legacy" => true]]; };',
    ]);
    $upsertPhp->assertOk()->assertSee('"runtime": "php"');

    // list_functions and get_function_code expose runtime
    $listed = ZenbaseAppServer::tool(ListFunctionsTool::class, []);
    $listed->assertOk()->assertSee('"runtime": "js"')->assertSee('"runtime": "php"');

    $inspected = ZenbaseAppServer::tool(GetFunctionCodeTool::class, ['name' => 'mcp-js-fn']);
    $inspected->assertOk()->assertSee('"runtime": "js"');

    // FunctionJsStubsResource serves TypeScript definitions and FunctionCodeResource does NOT prepend <?php to JS
    ZenbaseAppServer::resource(FunctionJsStubsResource::class)
        ->assertOk()
        ->assertSee('interface ZenbaseContext');

    ZenbaseAppServer::resource(FunctionCodeResource::class, ['function' => 'mcp-js-fn'])
        ->assertOk()
        ->assertSee('export default async function')
        ->assertDontSee('<?php');

    // Prompts adapt to JS runtime
    ZenbaseAppServer::prompt(BuildWebFunctionPrompt::class, [
        'function_name' => 'sync-orders',
        'goal' => 'Sync orders',
        'runtime' => 'js',
    ])->assertOk()->assertSee('zenbase://docs/function-js-stubs')->assertSee('export default async function');

    ZenbaseAppServer::prompt(DebugWebFunctionPrompt::class, [
        'function_name' => 'mcp-js-fn',
    ])->assertOk()->assertSee('```javascript')->assertSee('zenbase://docs/function-js-stubs');

    // Existing PHP function still executes normally
    $this->postJson('/api/v1/functions/mcp-php-fn/invoke', [], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])
        ->assertOk()
        ->assertJsonPath('data.legacy', true);

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('dashboard function upload validates file extension against selected runtime and env page exposes function runtimes', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);

    // 1. Unsupported extension rejected
    $badExtFile = UploadedFile::fake()->createWithContent('notes.txt', 'hello');
    $this->actingAs($owner)
        ->post(route('dashboard.apps.functions.upload', $app), [
            'file' => $badExtFile,
            'runtime' => 'js',
        ])
        ->assertSessionHasErrors('file');

    // 2. Mismatched extension (.php uploaded while runtime=js) rejected
    $mismatchedFile = UploadedFile::fake()->createWithContent(
        'mismatch.php',
        '<?php return function ($event, $context) { return ["status" => 200, "data" => []]; };',
    );
    $this->actingAs($owner)
        ->post(route('dashboard.apps.functions.upload', $app), [
            'file' => $mismatchedFile,
            'runtime' => 'js',
        ])
        ->assertSessionHasErrors('file');

    // 3. Matching .js file with runtime=js succeeds
    $jsFile = UploadedFile::fake()->createWithContent(
        'stripe-hook.js',
        'export default async function (event, context) { return { status: 200, data: { ok: true } }; }',
    );
    $this->actingAs($owner)
        ->post(route('dashboard.apps.functions.upload', $app), [
            'file' => $jsFile,
            'runtime' => 'js',
            'name' => 'stripe-hook',
        ])
        ->assertRedirect();

    // Also create a PHP function so both runtimes exist
    $app->functions()->create([
        'name' => 'legacy-report',
        'runtime' => AppFunction::RUNTIME_PHP,
        'code' => 'return function ($event, $context) { return ["status" => 200, "data" => []]; };',
        'env_variables' => [],
        'logs' => [],
        'is_active' => true,
    ]);

    // 4. Environment Variables page passes exact runtime for each deployed function
    $this->actingAs($owner)
        ->get(route('dashboard.apps.functions.env', $app))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('client/apps/function-env')
            ->has('app.functions', 2)
            ->where('app.functions', function ($fns): bool {
                $byName = collect($fns)->keyBy('name');

                return ($byName['stripe-hook']['runtime'] ?? null) === 'js'
                    && ($byName['legacy-report']['runtime'] ?? null) === 'php';
            })
        );

    app(TenantManagerService::class)->deleteDatabase($app);
});
