<?php

use App\Models\App;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('tenant connect stamps sqlite PRAGMA user_version and skips repeated schema introspection', function () {
    $app = App::factory()->create();
    $tenantManager = app(TenantManagerService::class);

    $connection = $tenantManager->connect($app);
    expect($tenantManager->readSchemaVersion($connection))->toBe(TenantManagerService::SCHEMA_VERSION);

    // 1. Warm in-memory path cache + active connection reuse: zero queries on reconnect
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $tenantManager->connect($app);

    $warmQueries = $connection->getQueryLog();
    expect($warmQueries)->toBeEmpty();

    // 2. Cold in-memory cache (simulating a fresh PHP worker): only PRAGMA user_version runs, no table/column DDL checks
    $tenantManager->forgetVerifiedSchemaCache();
    $connection->flushQueryLog();

    $tenantManager->connect($app);

    $coldQueries = array_map(
        static fn (array $entry): string => strtolower((string) ($entry['query'] ?? '')),
        $connection->getQueryLog(),
    );

    expect($coldQueries)->toHaveCount(1)
        ->and($coldQueries[0])->toContain('pragma user_version');

    $tenantManager->deleteDatabase($app);
});

test('tenant connect re-initializes schema when PRAGMA user_version is outdated or database is recreated', function () {
    $app = App::factory()->create();
    $tenantManager = app(TenantManagerService::class);

    $connection = $tenantManager->connect($app);
    $connection->statement('PRAGMA user_version = 0');
    $tenantManager->forgetVerifiedSchemaCache();

    $reconnected = $tenantManager->connect($app);
    expect($tenantManager->readSchemaVersion($reconnected))->toBe(TenantManagerService::SCHEMA_VERSION);

    // Deleting and reconnecting must cleanly recreate tables and stamp schema version again
    $tenantManager->deleteDatabase($app);
    $recreated = $tenantManager->connect($app);

    expect($tenantManager->readSchemaVersion($recreated))->toBe(TenantManagerService::SCHEMA_VERSION)
        ->and(DB::connection('tenant')->table('collections')->count())->toBe(0);

    $tenantManager->deleteDatabase($app);
});
