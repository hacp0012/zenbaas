<?php

use App\Models\App;
use App\Models\AppLog;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\AppLogService;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('non-admin users cannot update granular logging settings', function () {
    $client = User::factory()->create();

    $this->actingAs($client)
        ->put(route('admin.settings.logging.update'), [
            'log_api_requests' => false,
            'log_auth_events' => true,
            'log_storage_events' => true,
            'log_function_executions' => true,
            'log_mcp_requests' => true,
            'log_level_info' => false,
            'log_level_warning' => true,
            'log_level_error' => true,
            'log_system_enabled' => true,
            'log_system_level' => 'warning',
        ])
        ->assertForbidden();
});

test('admin can configure granular logging settings and view them in diagnostic logs and configs', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->put(route('admin.settings.logging.update'), [
            'log_api_requests' => false,
            'log_auth_events' => true,
            'log_storage_events' => false,
            'log_function_executions' => true,
            'log_mcp_requests' => false,
            'log_level_info' => false,
            'log_level_warning' => true,
            'log_level_error' => true,
            'log_system_enabled' => false,
            'log_system_level' => 'error',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $saved = PlatformSetting::loggingSettings();
    expect($saved)->toBe([
        'log_api_requests' => false,
        'log_auth_events' => true,
        'log_storage_events' => false,
        'log_function_executions' => true,
        'log_mcp_requests' => false,
        'log_level_info' => false,
        'log_level_warning' => true,
        'log_level_error' => true,
        'log_system_enabled' => false,
        'log_system_level' => 'error',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.diagnostic.logs'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/diagnostic/logs')
            ->where('loggingSettings.log_api_requests', false)
            ->where('loggingSettings.log_level_info', false)
            ->where('loggingSettings.log_system_enabled', false)
            ->where('loggingSettings.log_system_level', 'error')
        );

    $this->actingAs($admin)
        ->get(route('admin.settings.configs'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/settings/configs')
            ->where('configs.log_api_requests', false)
            ->where('configs.log_system_level', 'error')
        );
});

test('app log service skips disabled sources and levels to prevent unnecessary writes', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['user_id' => $owner->id]);
    $logService = app(AppLogService::class);

    // Disable API requests and INFO level, keep Auth + Warning + Error enabled
    PlatformSetting::saveSettings([
        'log_api_requests' => false,
        'log_auth_events' => true,
        'log_level_info' => false,
        'log_level_warning' => true,
        'log_level_error' => true,
    ]);

    expect($logService->isSourceEnabled(AppLog::SOURCE_API))->toBeFalse();
    expect($logService->isSourceEnabled(AppLog::SOURCE_AUTH))->toBeTrue();

    // 1. Disabled source (api) even with error level -> skipped
    $skippedApi = $logService->record(
        app: $app,
        source: AppLog::SOURCE_API,
        level: AppLog::LEVEL_ERROR,
        action: 'api.fail',
    );
    expect($skippedApi)->toBeNull();

    // 2. Enabled source (auth) with disabled level (info) -> skipped
    $skippedInfo = $logService->record(
        app: $app,
        source: AppLog::SOURCE_AUTH,
        level: AppLog::LEVEL_INFO,
        action: 'auth.login',
    );
    expect($skippedInfo)->toBeNull();

    // 3. Enabled source (auth) with enabled level (warning) -> persisted
    $recordedWarning = $logService->record(
        app: $app,
        source: AppLog::SOURCE_AUTH,
        level: AppLog::LEVEL_WARNING,
        action: 'auth.login_failed',
        statusCode: 401,
    );
    expect($recordedWarning)->not->toBeNull();

    expect(AppLog::query()->where('app_id', $app->id)->count())->toBe(1);

    app(TenantManagerService::class)->deleteDatabase($app);
});
