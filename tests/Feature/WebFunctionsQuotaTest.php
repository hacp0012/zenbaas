<?php

use App\Mcp\Resources\AppOverviewResource;
use App\Mcp\Servers\ZenbaseAppServer;
use App\Mcp\Support\McpAppContext;
use App\Mcp\Tools\App\GetAppInfoTool;
use App\Mcp\Tools\Functions\ListFunctionsTool;
use App\Mcp\Tools\Functions\UpsertFunctionTool;
use App\Models\App;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Http\UploadedFile;

const VALID_JS_FUNCTION_CODE = <<<'JS'
export default async function (event, context) {
    return { status: 200, data: { ok: true } };
}
JS;

test('platform defaults to 2 web functions per app and enforces the limit per application', function () {
    PlatformSetting::clearCache();

    expect(PlatformSetting::allSettings()['default_user_max_functions_per_app'])->toBe(2);

    $owner = User::factory()->create(['max_apps' => 2]);
    $appA = App::factory()->create(['user_id' => $owner->id]);
    $appB = App::factory()->create(['user_id' => $owner->id]);

    expect($owner->maxFunctionsPerApp())->toBe(2);

    // 1st function on App A succeeds via store
    $this->actingAs($owner)
        ->post("/dashboard/apps/{$appA->id}/functions", [
            'name' => 'fn-one',
            'runtime' => 'js',
            'code' => VALID_JS_FUNCTION_CODE,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // 2nd function on App A succeeds via upload
    $fileTwo = UploadedFile::fake()->createWithContent('fn-two.js', VALID_JS_FUNCTION_CODE);
    $this->actingAs($owner)
        ->post("/dashboard/apps/{$appA->id}/functions/upload", [
            'file' => $fileTwo,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($appA->functions()->count())->toBe(2);

    // 3rd function on App A is blocked via store
    $this->actingAs($owner)
        ->post("/dashboard/apps/{$appA->id}/functions", [
            'name' => 'fn-three',
            'runtime' => 'js',
            'code' => VALID_JS_FUNCTION_CODE,
        ])
        ->assertSessionHasErrors('name');

    // 3rd function on App A is blocked via upload
    $fileThree = UploadedFile::fake()->createWithContent('fn-three.js', VALID_JS_FUNCTION_CODE);
    $this->actingAs($owner)
        ->post("/dashboard/apps/{$appA->id}/functions/upload", [
            'file' => $fileThree,
        ])
        ->assertSessionHasErrors('file');

    expect($appA->functions()->count())->toBe(2);

    // Quota is per application: App B can still create its own 2 functions
    $this->actingAs($owner)
        ->post("/dashboard/apps/{$appB->id}/functions", [
            'name' => 'app-b-fn-one',
            'runtime' => 'js',
            'code' => VALID_JS_FUNCTION_CODE,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($appB->functions()->count())->toBe(1);
});

test('lowering quota preserves existing functions and keeps updates allowed while blocking new creations', function () {
    $owner = User::factory()->create(['max_functions_per_app' => 3]);
    $app = App::factory()->create([
        'user_id' => $owner->id,
        'settings' => [
            'mcp' => [
                'enabled' => true,
                'read_only' => false,
                'allow_functions' => true,
            ],
        ],
    ]);

    foreach (['existing-one', 'existing-two', 'existing-three'] as $name) {
        $app->functions()->create([
            'name' => $name,
            'runtime' => 'js',
            'code' => VALID_JS_FUNCTION_CODE,
            'env_variables' => [],
            'logs' => [],
            'is_active' => true,
        ]);
    }

    // Admin lowers quota to 1
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)
        ->patch("/admin/users/{$owner->id}/quota", [
            'max_apps' => 1,
            'max_functions_per_app' => 1,
            'max_connections_per_app' => 10,
            'max_push_devices_per_app' => 10,
            'max_storage_mb' => 100,
            'expires_at' => null,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $owner->refresh();
    expect($owner->maxFunctionsPerApp())->toBe(1);
    expect($app->functions()->count())->toBe(3);

    $existingOne = $app->functions()->where('name', 'existing-one')->firstOrFail();

    // Updating an existing function via dashboard PUT still works
    $this->actingAs($owner)
        ->put("/dashboard/apps/{$app->id}/functions/{$existingOne->id}", [
            'name' => 'existing-one',
            'runtime' => 'js',
            'description' => 'Updated while over quota',
            'code' => VALID_JS_FUNCTION_CODE,
            'is_active' => true,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // Updating an existing function via upload (same name) still works
    $overwriteUpload = UploadedFile::fake()->createWithContent('existing-one.js', VALID_JS_FUNCTION_CODE);
    $this->actingAs($owner)
        ->post("/dashboard/apps/{$app->id}/functions/upload", [
            'file' => $overwriteUpload,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // MCP updating an existing function still works
    app(McpAppContext::class)->setApp($app->fresh());
    ZenbaseAppServer::tool(UpsertFunctionTool::class, [
        'name' => 'existing-two',
        'runtime' => 'js',
        'description' => 'Updated via MCP',
        'code' => VALID_JS_FUNCTION_CODE,
    ])->assertOk()->assertSee('"status": "updated"');

    // MCP creating a new function is blocked by the quota
    ZenbaseAppServer::tool(UpsertFunctionTool::class, [
        'name' => 'blocked-new-fn',
        'runtime' => 'js',
        'code' => VALID_JS_FUNCTION_CODE,
    ])->assertHasErrors();

    expect($app->functions()->count())->toBe(3);
});

test('admin can configure global default and per-user unlimited web functions quota', function () {
    $admin = User::factory()->admin()->create();
    $client = User::factory()->create(['max_functions_per_app' => 2]);
    $app = App::factory()->create(['user_id' => $client->id]);

    // Admin updates global default to 5, then to unlimited (null)
    $configs = PlatformSetting::allSettings();

    $this->actingAs($admin)
        ->put('/admin/settings/configs', [
            ...$configs,
            'default_user_max_functions_per_app' => 5,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(PlatformSetting::allSettings()['default_user_max_functions_per_app'])->toBe(5);

    $this->actingAs($admin)
        ->put('/admin/settings/configs', [
            ...$configs,
            'default_user_max_functions_per_app' => null,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(PlatformSetting::allSettings()['default_user_max_functions_per_app'])->toBeNull();

    // Admin sets client's per-user quota to unlimited (null)
    $this->actingAs($admin)
        ->patch("/admin/users/{$client->id}/quota", [
            'max_apps' => 1,
            'max_functions_per_app' => null,
            'max_connections_per_app' => 10,
            'max_push_devices_per_app' => 10,
            'max_storage_mb' => 100,
            'expires_at' => null,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $client->refresh();
    expect($client->maxFunctionsPerApp())->toBeNull();

    // Client can now create more than 2 functions in the same app
    foreach (['fn-1', 'fn-2', 'fn-3'] as $fnName) {
        $this->actingAs($client)
            ->post("/dashboard/apps/{$app->id}/functions", [
                'name' => $fnName,
                'runtime' => 'js',
                'code' => VALID_JS_FUNCTION_CODE,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }

    expect($app->functions()->count())->toBe(3);
});

test('mcp inspection tools and overview resource expose per-app web functions quota', function () {
    $owner = User::factory()->create(['max_functions_per_app' => 2]);
    $app = App::factory()->create([
        'user_id' => $owner->id,
        'settings' => [
            'mcp' => [
                'enabled' => true,
                'read_only' => false,
                'allow_functions' => true,
            ],
        ],
    ]);

    app(McpAppContext::class)->setApp($app);

    // 0 / 2 -> can_create: true, remaining: 2
    ZenbaseAppServer::tool(GetAppInfoTool::class, [])
        ->assertOk()
        ->assertSee('"functions_quota"')
        ->assertSee('"max_per_app": 2')
        ->assertSee('"remaining": 2')
        ->assertSee('"unlimited": false')
        ->assertSee('"can_create": true');

    ZenbaseAppServer::tool(ListFunctionsTool::class, [])
        ->assertOk()
        ->assertSee('"functions_quota"')
        ->assertSee('"remaining": 2')
        ->assertSee('"can_create": true');

    ZenbaseAppServer::resource(AppOverviewResource::class)
        ->assertOk()
        ->assertSee('"functions_quota"')
        ->assertSee('"max_per_app": 2')
        ->assertSee('"can_create": true');

    // Create 2 functions -> remaining: 0, can_create: false
    ZenbaseAppServer::tool(UpsertFunctionTool::class, [
        'name' => 'quota-fn-1',
        'runtime' => 'js',
        'code' => VALID_JS_FUNCTION_CODE,
    ])->assertOk()->assertSee('"remaining": 1');

    ZenbaseAppServer::tool(UpsertFunctionTool::class, [
        'name' => 'quota-fn-2',
        'runtime' => 'js',
        'code' => VALID_JS_FUNCTION_CODE,
    ])->assertOk()->assertSee('"remaining": 0')->assertSee('"can_create": false');

    ZenbaseAppServer::tool(ListFunctionsTool::class, [])
        ->assertOk()
        ->assertSee('"current": 2')
        ->assertSee('"remaining": 0')
        ->assertSee('"can_create": false');

    // Unlimited user -> unlimited: true, max_per_app: null, remaining: null, can_create: true
    $owner->update(['max_functions_per_app' => null]);
    app(McpAppContext::class)->setApp($app->fresh());

    ZenbaseAppServer::tool(GetAppInfoTool::class, [])
        ->assertOk()
        ->assertSee('"max_per_app": null')
        ->assertSee('"remaining": null')
        ->assertSee('"unlimited": true')
        ->assertSee('"can_create": true');
});
