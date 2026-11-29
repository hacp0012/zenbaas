<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

test('artisan zenbase:admin is blocked by default until authorized via env config', function () {
    config()->set('zenbase.admin_cli_enabled', false);

    $admin = User::factory()->create([
        'email' => 'admin@zenbase.local',
        'password' => 'OriginalPassword123!',
        'is_admin' => true,
    ]);

    $this->artisan('zenbase:admin', [
        '--action' => 'reset-password',
        '--email' => 'admin@zenbase.local',
        '--password' => 'AttemptedReset456!',
    ])
        ->expectsOutputToContain('ZENBASE_ADMIN_CLI_ENABLED=true')
        ->assertFailed();

    $admin->refresh();
    expect(Hash::check('OriginalPassword123!', $admin->password))->toBeTrue();
});

test('artisan zenbase:admin resets password of an existing administrator when enabled', function () {
    config()->set('zenbase.admin_cli_enabled', true);

    $admin = User::factory()->create([
        'email' => 'admin@zenbase.local',
        'password' => 'OldPassword123!',
        'is_admin' => true,
        'is_suspended' => true,
    ]);

    $this->artisan('zenbase:admin', [
        '--action' => 'reset-password',
        '--email' => 'admin@zenbase.local',
        '--password' => 'NewSecurePass456!',
    ])
        ->expectsOutputToContain('réinitialisé avec succès')
        ->assertSuccessful();

    $admin->refresh();
    expect(Hash::check('NewSecurePass456!', $admin->password))->toBeTrue();
    expect($admin->is_suspended)->toBeFalse();
});

test('artisan zenbase:admin rejects targeting a non-admin client account', function () {
    config()->set('zenbase.admin_cli_enabled', true);

    $client = User::factory()->create([
        'email' => 'client@zenbase.local',
        'password' => 'ClientPass123!',
        'is_admin' => false,
    ]);

    $this->artisan('zenbase:admin', [
        '--action' => 'reset-password',
        '--email' => 'client@zenbase.local',
        '--password' => 'HackedPass999!',
    ])
        ->expectsOutputToContain("n'est pas un compte administrateur")
        ->assertFailed();

    $client->refresh();
    expect(Hash::check('ClientPass123!', $client->password))->toBeTrue();
});

test('artisan zenbase:admin updates existing administrator email and password', function () {
    config()->set('zenbase.admin_cli_enabled', true);

    $admin = User::factory()->create([
        'name' => 'Old Admin',
        'email' => 'old-admin@zenbase.local',
        'password' => 'InitialPass123!',
        'is_admin' => true,
    ]);

    $this->artisan('zenbase:admin', [
        '--action' => 'set-credentials',
        '--email' => 'old-admin@zenbase.local',
        '--new-email' => 'SuperAdmin@Zenbase.IO',
        '--password' => 'RotatedSecret789!',
        '--name' => 'Chief Admin',
    ])
        ->expectsOutputToContain('superadmin@zenbase.io')
        ->assertSuccessful();

    $admin->refresh();
    expect($admin->email)->toBe('superadmin@zenbase.io');
    expect($admin->name)->toBe('Chief Admin');
    expect(Hash::check('RotatedSecret789!', $admin->password))->toBeTrue();
    expect($admin->is_admin)->toBeTrue();
});

test('artisan zenbase:admin creates initial administrator when none exists during set-credentials', function () {
    config()->set('zenbase.admin_cli_enabled', true);

    expect(User::query()->where('is_admin', true)->count())->toBe(0);

    $this->artisan('zenbase:admin', [
        '--action' => 'set-credentials',
        '--new-email' => 'root@zenbase.io',
        '--password' => 'RootPassword123!',
        '--name' => 'Root Operator',
    ])
        ->expectsOutputToContain('créé avec succès')
        ->assertSuccessful();

    $admin = User::query()->where('email', 'root@zenbase.io')->first();
    expect($admin)->not->toBeNull();
    expect($admin->is_admin)->toBeTrue();
    expect($admin->email_verified_at)->not->toBeNull();
    expect(Hash::check('RootPassword123!', $admin->password))->toBeTrue();
});

test('artisan zenbase:admin validates short passwords and duplicate emails', function () {
    config()->set('zenbase.admin_cli_enabled', true);

    User::factory()->create([
        'email' => 'admin@zenbase.local',
        'is_admin' => true,
    ]);

    User::factory()->create([
        'email' => 'taken@zenbase.local',
        'is_admin' => false,
    ]);

    $this->artisan('zenbase:admin', [
        '--action' => 'reset-password',
        '--email' => 'admin@zenbase.local',
        '--password' => 'short',
    ])->assertFailed();

    $this->artisan('zenbase:admin', [
        '--action' => 'set-credentials',
        '--email' => 'admin@zenbase.local',
        '--new-email' => 'taken@zenbase.local',
        '--password' => 'ValidPassword123!',
    ])->assertFailed();
});
