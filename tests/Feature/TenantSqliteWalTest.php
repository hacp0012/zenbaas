<?php

use App\Models\App;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('tenant sqlite connection enables WAL journal mode, normal synchronous, busy timeout, and foreign keys', function () {
    $app = App::factory()->create();
    $tenantManager = app(TenantManagerService::class);

    $connection = $tenantManager->connect($app);

    $journalMode = $connection->selectOne('PRAGMA journal_mode');
    $synchronous = $connection->selectOne('PRAGMA synchronous');
    $busyTimeout = $connection->selectOne('PRAGMA busy_timeout');
    $foreignKeys = $connection->selectOne('PRAGMA foreign_keys');

    expect(strtolower((string) $journalMode->journal_mode))->toBe('wal')
        ->and((int) $synchronous->synchronous)->toBe(1)
        ->and((int) $busyTimeout->timeout)->toBe(5000)
        ->and((int) $foreignKeys->foreign_keys)->toBe(1);

    $tenantManager->deleteDatabase($app);
});

test('tenant database size accounts for WAL sidecar files and deleteDatabase removes all sidecar files', function () {
    $app = App::factory()->create();
    $tenantManager = app(TenantManagerService::class);

    $tenantManager->connect($app);
    $dbPath = $tenantManager->getDatabasePath($app);

    // Ensure sidecar files exist to verify both size accounting and full cleanup
    $walPath = $dbPath.'-wal';
    $shmPath = $dbPath.'-shm';

    $sizeBefore = $tenantManager->getDatabaseSizeBytes($app);
    expect($sizeBefore)->toBeGreaterThan(0);

    $tenantManager->deleteDatabase($app);
    expect(file_exists($dbPath))->toBeFalse()
        ->and(file_exists($walPath))->toBeFalse()
        ->and(file_exists($shmPath))->toBeFalse();

    // Recreate base file plus sidecar files to assert deterministic byte summation and deletion
    file_put_contents($dbPath, str_repeat('a', 100));
    file_put_contents($walPath, str_repeat('b', 40));
    file_put_contents($shmPath, str_repeat('c', 16));

    expect($tenantManager->getDatabaseSizeBytes($app))->toBe(156);

    $tenantManager->deleteDatabase($app);

    expect(file_exists($dbPath))->toBeFalse()
        ->and(file_exists($walPath))->toBeFalse()
        ->and(file_exists($shmPath))->toBeFalse();
});
