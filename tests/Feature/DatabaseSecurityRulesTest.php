<?php

use App\Mcp\Prompts\DesignSecurityRulesPrompt;
use App\Mcp\Resources\AppSecurityResource;
use App\Mcp\Resources\SecurityRulesDocsResource;
use App\Mcp\Servers\ZenbaseAppServer;
use App\Mcp\Support\McpAppContext;
use App\Mcp\Tools\Database\GetCollectionRulesTool;
use App\Mcp\Tools\Database\UpdateCollectionRulesTool;
use App\Models\App;
use App\Models\User;
use App\Modules\Auth\Actions\AuthManager;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Modules\Realtime\Services\RealtimeTokenService;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('collection security rules enforce owner_only RLS with sqlite json1 pushdown and secret key bypass', function () {
    $app = App::factory()->create();
    app(TenantManagerService::class)->connect($app);

    $auth = app(AuthManager::class);
    $alice = $auth->signUp('alice@example.test', 'Password123!', 'Alice');
    $bob = $auth->signUp('bob@example.test', 'Password123!', 'Bob');

    // DDL via public key is rejected (403)
    $this->postJson('/api/v1/collections', ['name' => 'notes'], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertForbidden();

    $this->putJson('/api/v1/collections/notes/rules', ['preset' => 'owner_only'], [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertForbidden();

    // Create collection & set owner_only rules via secret key
    $this->postJson('/api/v1/collections', [
        'name' => 'notes',
        'rules' => ['preset' => 'owner_only'],
    ], ['X-Zenbase-Api-Key' => $app->secret_key])
        ->assertCreated()
        ->assertJsonPath('data.rules.preset', 'owner_only');

    // Anonymous list/create is rejected (403)
    $this->getJson('/api/v1/collections/notes/records', [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertForbidden();

    $this->postJson('/api/v1/collections/notes/records', [
        'user_id' => $alice['user']['id'],
        'title' => 'Spoofed',
    ], ['X-Zenbase-Api-Key' => $app->public_key])
        ->assertForbidden();

    // Alice cannot spoof Bob's user_id on create
    $this->postJson('/api/v1/collections/notes/records', [
        'user_id' => $bob['user']['id'],
        'title' => 'Not mine',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertForbidden();

    // Alice creates 2 notes, Bob creates 1 note
    $aliceNote1 = $this->postJson('/api/v1/collections/notes/records', [
        'user_id' => $alice['user']['id'],
        'title' => 'Alice Note 1',
        'tag' => 'work',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertCreated()->json('data');

    $this->postJson('/api/v1/collections/notes/records', [
        'user_id' => $alice['user']['id'],
        'title' => 'Alice Note 2',
        'tag' => 'home',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertCreated();

    $bobNote = $this->postJson('/api/v1/collections/notes/records', [
        'user_id' => $bob['user']['id'],
        'title' => 'Bob Secret Note',
        'tag' => 'work',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $bob['token'],
    ])->assertCreated()->json('data');

    // Alice list, count, and paginate ONLY return Alice's notes (SQLite JSON1 pushdown)
    $aliceList = $this->getJson('/api/v1/collections/notes/records', [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertOk();
    expect($aliceList->json('data'))->toHaveCount(2);

    $this->getJson('/api/v1/collections/notes/count', [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertOk()->assertJsonPath('data.count', 2);

    $this->getJson('/api/v1/collections/notes/paginate?page=1&per_page=10&search=Note', [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertOk()->assertJsonPath('data.total', 2);

    // Alice cannot get, update, or delete Bob's note
    $this->getJson("/api/v1/collections/notes/records/{$bobNote['id']}", [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertForbidden();

    $this->patchJson("/api/v1/collections/notes/records/{$bobNote['id']}", [
        'title' => 'Hacked',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertForbidden();

    $this->deleteJson("/api/v1/collections/notes/records/{$bobNote['id']}", [], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertForbidden();

    // Alice cannot reassign user_id on her own note, but CAN update title
    $this->patchJson("/api/v1/collections/notes/records/{$aliceNote1['id']}", [
        'user_id' => $bob['user']['id'],
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertForbidden();

    $this->patchJson("/api/v1/collections/notes/records/{$aliceNote1['id']}", [
        'title' => 'Alice Note 1 Updated',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertOk()->assertJsonPath('data.title', 'Alice Note 1 Updated');

    // Secret key bypasses all rules and sees all 3 notes
    $adminList = $this->getJson('/api/v1/collections/notes/records', [
        'X-Zenbase-Api-Key' => $app->secret_key,
    ])->assertOk();
    expect($adminList->json('data'))->toHaveCount(3);

    // Public key GET /collections omits internal rules metadata
    $publicCollections = $this->getJson('/api/v1/collections', [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertOk();
    expect($publicCollections->json('data.0'))->not->toHaveKey('rules');

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('custom rules protect immutable fields via changed and default deny policy blocks unprotected collections', function () {
    $app = App::factory()->create([
        'settings' => [
            'database' => ['default_rules_policy' => 'deny'],
        ],
    ]);
    app(TenantManagerService::class)->connect($app);

    $auth = app(AuthManager::class);
    $alice = $auth->signUp('alice2@example.test', 'Password123!', 'Alice');

    // Unprotected collection is denied when default_rules_policy is 'deny'
    $this->getJson('/api/v1/collections/unprotected/records', [
        'X-Zenbase-Api-Key' => $app->public_key,
    ])->assertForbidden();

    // Set custom immutable-field rule on `orders`
    $this->putJson('/api/v1/collections/orders/rules', [
        'list' => 'auth != null && doc.user_id == auth.id',
        'get' => 'auth != null && doc.user_id == auth.id',
        'create' => 'auth != null && input.user_id == auth.id && input.is_paid == false',
        'update' => "auth != null && doc.user_id == auth.id && !('is_paid' in changed) && !('total' in changed)",
        'delete' => 'false',
    ], ['X-Zenbase-Api-Key' => $app->secret_key])->assertOk();

    // Creating a pre-paid order fails
    $this->postJson('/api/v1/collections/orders/records', [
        'user_id' => $alice['user']['id'],
        'total' => 100,
        'is_paid' => true,
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertForbidden();

    // Creating unpaid order succeeds
    $order = $this->postJson('/api/v1/collections/orders/records', [
        'user_id' => $alice['user']['id'],
        'total' => 100,
        'is_paid' => false,
        'address' => '10 Rue Zen',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertCreated()->json('data');

    // Trying to flip is_paid fails
    $this->patchJson("/api/v1/collections/orders/records/{$order['id']}", [
        'is_paid' => true,
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertForbidden();

    // Updating allowed field `address` succeeds
    $this->patchJson("/api/v1/collections/orders/records/{$order['id']}", [
        'address' => '20 Avenue Base',
    ], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertOk()->assertJsonPath('data.address', '20 Avenue Base');

    // Delete is denied
    $this->deleteJson("/api/v1/collections/orders/records/{$order['id']}", [], [
        'X-Zenbase-Api-Key' => $app->public_key,
        'X-Zenbase-User-Token' => $alice['token'],
    ])->assertForbidden();

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('dashboard rules management, simulator, realtime denied_collections, mcp tools, and docs all work together', function () {
    config([
        'zenbase.realtime.enabled' => true,
        'zenbase.realtime.secret' => 'test-rules-realtime-secret',
        'zenbase.realtime.public_url' => 'https://rt.example.test',
    ]);

    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $app = App::factory()->create([
        'user_id' => $owner->id,
        'settings' => [
            'realtime' => ['enabled' => true, 'allow_db_events' => true],
            'mcp' => ['enabled' => true, 'read_only' => false],
        ],
    ]);

    app(TenantManagerService::class)->connect($app);
    app(NoSqlDatabaseEngine::class)->createCollection('private_logs');
    app(NoSqlDatabaseEngine::class)->createCollection('public_posts');

    // Non-owner receives 404
    $this->actingAs($otherUser)
        ->put("/dashboard/apps/{$app->id}/database/policy", ['default_rules_policy' => 'deny'])
        ->assertNotFound();

    $this->actingAs($otherUser)
        ->put("/dashboard/apps/{$app->id}/collections/private_logs/rules", ['rules' => json_encode(['preset' => 'server_only'])])
        ->assertNotFound();

    // Owner updates default policy and saves server_only rules on private_logs
    $this->actingAs($owner)
        ->put("/dashboard/apps/{$app->id}/database/policy", ['default_rules_policy' => 'deny'])
        ->assertRedirect();

    expect($app->fresh()->databaseSettings()['default_rules_policy'])->toBe('deny');

    $this->actingAs($owner)
        ->put("/dashboard/apps/{$app->id}/collections/private_logs/rules", [
            'rules' => json_encode(['preset' => 'server_only']),
        ])
        ->assertRedirect();

    // Owner simulates owner_only rule in Dashboard Playground
    $simResponse = $this->actingAs($owner)
        ->postJson("/dashboard/apps/{$app->id}/collections/private_logs/rules/simulate", [
            'operation' => 'list',
            'expression' => 'auth != null && doc.user_id == auth.id',
            'tenant_user_id' => null,
        ])
        ->assertOk();

    expect($simResponse->json('data.allowed'))->toBeFalse();
    expect($simResponse->json('data.mode'))->toBe('deny');

    // Realtime token includes `private_logs` and `public_posts` (default deny) in `denied_collections`
    $tokenService = app(RealtimeTokenService::class);
    $ticket = $tokenService->issueToken($app->fresh(), 'public');
    $claims = $tokenService->verifyToken($ticket['token']);
    expect($claims['perms']['denied_collections'])->toContain('private_logs', 'public_posts');

    // MCP tools, resources, and prompt
    app(McpAppContext::class)->setApp($app->fresh());

    ZenbaseAppServer::tool(GetCollectionRulesTool::class, ['collection' => 'private_logs'])
        ->assertOk()
        ->assertSee('server_only');

    ZenbaseAppServer::tool(UpdateCollectionRulesTool::class, [
        'collection' => 'public_posts',
        'preset' => 'public_read_server_write',
    ])->assertOk()
        ->assertSee('public_read_server_write');

    ZenbaseAppServer::resource(AppSecurityResource::class)
        ->assertOk()
        ->assertSee('"default_rules_policy": "deny"')
        ->assertSee('"protected_collections_count": 2');

    ZenbaseAppServer::resource(SecurityRulesDocsResource::class)
        ->assertOk()
        ->assertSee('Collection Security Rules');

    ZenbaseAppServer::prompt(DesignSecurityRulesPrompt::class, [
        'collection' => 'public_posts',
        'requirements' => 'Public read, author write',
    ])->assertOk()
        ->assertSee('zenbase://docs/database-rules');

    // Official documentation page renders cleanly
    $this->actingAs($owner)
        ->get('/docs?doc=docs/database-rules.md')
        ->assertOk();

    app(TenantManagerService::class)->deleteDatabase($app);
});
