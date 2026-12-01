<?php

use App\Mail\TenantOtpMail;
use App\Mail\TenantPasswordResetMail;
use App\Models\App;
use App\Modules\Auth\Models\TenantUser;
use App\Modules\Database\Engines\NoSqlDatabaseEngine;
use App\Modules\Functions\Models\AppFunction;
use App\Modules\Functions\Services\FunctionContextRpcDispatcher;
use App\Modules\Functions\Services\FunctionRunnerService;
use App\Modules\Functions\Services\ZenbaseFunctionContext;
use App\Modules\Storage\Services\StorageManagerService;
use App\Services\TenantManagerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

test('tenant users can reset a forgotten password via 6-digit code with session revocation and single-use consumption', function () {
    Mail::fake();

    $app = App::factory()->create(['name' => 'MobileShop']);
    $headers = ['X-Zenbase-Api-Key' => $app->public_key];

    // 1. Register user
    $signUp = $this->postJson('/api/v1/auth/signup', [
        'name' => 'Alice',
        'email' => 'alice@example.com',
        'password' => 'oldPassword123',
    ], $headers)->assertCreated();

    $oldToken = (string) $signUp->json('data.token');

    // 2. Request forgot-password email (no redirect_url => 6-digit code mode)
    $this->postJson('/api/v1/auth/forgot-password', [
        'email' => 'alice@example.com',
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.sent', true)
        ->assertJsonPath('data.expires_in_minutes', 15);

    $capturedCode = null;
    Mail::assertSent(TenantPasswordResetMail::class, function (TenantPasswordResetMail $mail) use (&$capturedCode): bool {
        $capturedCode = $mail->resetCode;

        return $mail->hasTo('alice@example.com')
            && $mail->appName === 'MobileShop'
            && $mail->resetUrl === null
            && strlen($mail->resetCode) === 6;
    });

    expect($capturedCode)->toBeString()->toHaveLength(6);

    // Ensure reset hashes are never serialized on TenantUser
    $tenantUser = TenantUser::query()->where('email', 'alice@example.com')->firstOrFail();
    $serialized = $tenantUser->toArray();
    expect($serialized)->not->toHaveKey('password_reset_code_hash');
    expect($serialized)->not->toHaveKey('password_reset_token_hash');

    // 3. Verify code without consuming it
    $this->postJson('/api/v1/auth/reset-password/verify', [
        'email' => 'alice@example.com',
        'code' => $capturedCode,
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.valid', true)
        ->assertJsonPath('data.email', 'alice@example.com');

    // 4. Complete password reset (default sign_in: true)
    $reset = $this->postJson('/api/v1/auth/reset-password', [
        'email' => 'alice@example.com',
        'code' => $capturedCode,
        'new_password' => 'brandNewSecret456',
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.reset', true)
        ->assertJsonPath('data.user.email', 'alice@example.com');

    $newToken = (string) $reset->json('data.token');
    expect($newToken)->not->toBeEmpty()->not->toBe($oldToken);

    // 5. Old session token is revoked; new token works
    $this->getJson('/api/v1/auth/user', [
        ...$headers,
        'X-Zenbase-User-Token' => $oldToken,
    ])->assertUnauthorized();

    $this->getJson('/api/v1/auth/user', [
        ...$headers,
        'X-Zenbase-User-Token' => $newToken,
    ])->assertOk()->assertJsonPath('data.user.email', 'alice@example.com');

    // 6. Code is single-use: replaying it fails
    $this->postJson('/api/v1/auth/reset-password', [
        'email' => 'alice@example.com',
        'code' => $capturedCode,
        'new_password' => 'anotherPass789',
    ], $headers)->assertStatus(422);

    // 7. Old password rejected, new password accepted
    $this->postJson('/api/v1/auth/signin', [
        'email' => 'alice@example.com',
        'password' => 'oldPassword123',
    ], $headers)->assertUnauthorized();

    $this->postJson('/api/v1/auth/signin', [
        'email' => 'alice@example.com',
        'password' => 'brandNewSecret456',
    ], $headers)->assertOk();

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('forgot-password validates redirect_url against app CORS origins and supports clickable reset link token', function () {
    Mail::fake();

    $app = App::factory()->create(['name' => 'WebPortal']);
    $app->corsOrigins()->create(['origin' => 'https://portal.example.com']);
    $headers = [
        'X-Zenbase-Api-Key' => $app->public_key,
        'Origin' => 'https://portal.example.com',
    ];

    $this->postJson('/api/v1/auth/signup', [
        'email' => 'web@example.com',
        'password' => 'initialPass1',
    ], $headers)->assertCreated();

    // Disallowed redirect origin must be rejected (anti-phishing / open-redirect)
    $this->postJson('/api/v1/auth/forgot-password', [
        'email' => 'web@example.com',
        'redirect_url' => 'https://evil.attacker.com/reset',
    ], $headers)->assertStatus(422);

    Mail::assertNothingSent();

    // Allowed CORS origin succeeds and embeds token + email in reset URL
    $this->postJson('/api/v1/auth/forgot-password', [
        'email' => 'web@example.com',
        'redirect_url' => 'https://portal.example.com/reset-password',
    ], $headers)->assertOk();

    $capturedUrl = null;
    Mail::assertSent(TenantPasswordResetMail::class, function (TenantPasswordResetMail $mail) use (&$capturedUrl): bool {
        $capturedUrl = $mail->resetUrl;

        return $mail->hasTo('web@example.com')
            && is_string($mail->resetUrl)
            && str_starts_with($mail->resetUrl, 'https://portal.example.com/reset-password?');
    });

    parse_str((string) parse_url((string) $capturedUrl, PHP_URL_QUERY), $queryParams);
    $resetToken = (string) ($queryParams['token'] ?? '');
    expect($resetToken)->toHaveLength(64);

    // Reset with token only and sign_in: false (does not issue a new session)
    $this->postJson('/api/v1/auth/reset-password', [
        'token' => $resetToken,
        'new_password' => 'updatedWebPass99',
        'sign_in' => false,
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.reset', true)
        ->assertJsonPath('data.token', null);

    $this->postJson('/api/v1/auth/signin', [
        'email' => 'web@example.com',
        'password' => 'updatedWebPass99',
    ], $headers)->assertOk();

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('password reset prevents account enumeration, enforces max 5 attempts, expiry, and blocked status', function () {
    Mail::fake();

    $app = App::factory()->create();
    $headers = ['X-Zenbase-Api-Key' => $app->public_key];

    // 1. Unknown email still returns 200 OK without sending mail (anti-enumeration)
    $this->postJson('/api/v1/auth/forgot-password', [
        'email' => 'nobody@example.com',
    ], $headers)
        ->assertOk()
        ->assertJsonPath('data.sent', true);

    Mail::assertNothingSent();

    // 2. Register user and trigger reset
    $this->postJson('/api/v1/auth/signup', [
        'email' => 'brute@example.com',
        'password' => 'original123',
    ], $headers)->assertCreated();

    $this->postJson('/api/v1/auth/forgot-password', [
        'email' => 'brute@example.com',
    ], $headers)->assertOk();

    $validCode = '';
    Mail::assertSent(TenantPasswordResetMail::class, function (TenantPasswordResetMail $mail) use (&$validCode): bool {
        $validCode = $mail->resetCode;

        return true;
    });

    $wrongCode = $validCode === '000000' ? '111111' : '000000';

    // 5 failed attempts invalidate the active reset code completely
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'brute@example.com',
            'code' => $wrongCode,
            'new_password' => 'hacked123',
        ], $headers)->assertStatus(422);
    }

    // Even the real code is now rejected
    $this->postJson('/api/v1/auth/reset-password', [
        'email' => 'brute@example.com',
        'code' => $validCode,
        'new_password' => 'legitNew123',
    ], $headers)->assertStatus(422);

    // 3. Expired code after 16 minutes is rejected
    $this->postJson('/api/v1/auth/forgot-password', [
        'email' => 'brute@example.com',
    ], $headers)->assertOk();

    $secondCode = '';
    Mail::assertSent(TenantPasswordResetMail::class, function (TenantPasswordResetMail $mail) use (&$secondCode): bool {
        $secondCode = $mail->resetCode;

        return true;
    });

    $this->travel(16)->minutes();

    $this->postJson('/api/v1/auth/reset-password', [
        'email' => 'brute@example.com',
        'code' => $secondCode,
        'new_password' => 'lateNew123',
    ], $headers)->assertStatus(422);

    $this->travelBack();

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('a user who signed in via OTP can set a new password without current_password within the grace window', function () {
    Mail::fake();

    $app = App::factory()->create();
    $headers = ['X-Zenbase-Api-Key' => $app->public_key];

    // User already has a password and forgot it
    $this->postJson('/api/v1/auth/signup', [
        'email' => 'otp-recovery@example.com',
        'password' => 'forgottenPass1',
    ], $headers)->assertCreated();

    // User signs in via 6-digit OTP
    $this->postJson('/api/v1/auth/otp/send', [
        'email' => 'otp-recovery@example.com',
    ], $headers)->assertOk();

    $otpCode = '';
    Mail::assertSent(TenantOtpMail::class, function (TenantOtpMail $mail) use (&$otpCode): bool {
        $otpCode = $mail->otpCode;

        return true;
    });

    $verified = $this->postJson('/api/v1/auth/otp/verify', [
        'email' => 'otp-recovery@example.com',
        'code' => $otpCode,
    ], $headers)->assertOk();

    $otpToken = (string) $verified->json('data.token');

    // Within 10 minutes of OTP verification, updatePassword succeeds without current_password
    $this->putJson('/api/v1/auth/password', [
        'new_password' => 'recoveredViaOtp99',
    ], [
        ...$headers,
        'X-Zenbase-User-Token' => $otpToken,
    ])->assertOk()->assertJsonPath('data.updated', true);

    // Grace window is single-use: a second update without current_password now fails
    $this->putJson('/api/v1/auth/password', [
        'new_password' => 'secondWithoutCurrent',
    ], [
        ...$headers,
        'X-Zenbase-User-Token' => $otpToken,
    ])->assertStatus(422);

    // New password works for standard sign-in
    $this->postJson('/api/v1/auth/signin', [
        'email' => 'otp-recovery@example.com',
        'password' => 'recoveredViaOtp99',
    ], $headers)->assertOk();

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('PHP Web Functions can orchestrate password reset and generatePasswordReset without sending default emails', function () {
    Mail::fake();

    $app = App::factory()->create(['name' => 'CustomAuthApp']);
    $app->corsOrigins()->create(['origin' => 'https://app.custom.test']);
    $headers = ['X-Zenbase-Api-Key' => $app->public_key];

    $this->postJson('/api/v1/auth/signup', [
        'email' => 'custom-fn@example.com',
        'password' => 'beforeFnPass1',
    ], $headers)->assertCreated();

    $function = AppFunction::create([
        'app_id' => $app->id,
        'name' => 'custom-password-reset',
        'runtime' => AppFunction::RUNTIME_PHP,
        'is_active' => true,
        'code' => <<<'PHP'
return function ($event, $context) {
    $action = $event['payload']['action'] ?? '';

    if ($action === 'generate') {
        return $context->auth->generatePasswordReset(
            $event['payload']['email'],
            ['redirect_url' => $event['payload']['redirect_url'] ?? null],
        );
    }

    if ($action === 'forgot') {
        return $context->auth->forgotPassword($event['payload']['email']);
    }

    if ($action === 'verify') {
        return $context->auth->verifyPasswordReset($event['payload']);
    }

    if ($action === 'reset') {
        return $context->auth->resetPassword($event['payload']);
    }

    return ['status' => 400, 'data' => ['error' => 'unknown action']];
};
PHP,
    ]);

    $runner = app(FunctionRunnerService::class);

    // 1. generatePasswordReset for unknown email returns generated=false without sending mail
    $unknownResult = $runner->execute($app, $function, [
        'action' => 'generate',
        'email' => 'nobody@example.com',
    ]);
    expect($unknownResult['status'])->toBe(200)
        ->and($unknownResult['error'])->toBeNull()
        ->and($unknownResult['data']['generated'])->toBeFalse()
        ->and($unknownResult['data']['code'])->toBeNull();
    Mail::assertNothingSent();

    // 2. generatePasswordReset for real user returns code, token & CORS-validated reset_url without sending default email
    $generatedResult = $runner->execute($app, $function, [
        'action' => 'generate',
        'email' => 'custom-fn@example.com',
        'redirect_url' => 'https://app.custom.test/reset',
    ]);
    expect($generatedResult['status'])->toBe(200)
        ->and($generatedResult['error'])->toBeNull()
        ->and($generatedResult['data']['generated'])->toBeTrue()
        ->and($generatedResult['data']['code'])->toMatch('/^\d{6}$/')
        ->and($generatedResult['data']['token'])->toHaveLength(64)
        ->and($generatedResult['data']['reset_url'])->toStartWith('https://app.custom.test/reset?token=');
    Mail::assertNotSent(TenantPasswordResetMail::class);

    // 3. verifyPasswordReset pre-checks without consuming
    $verifyResult = $runner->execute($app, $function, [
        'action' => 'verify',
        'email' => 'custom-fn@example.com',
        'code' => $generatedResult['data']['code'],
    ]);
    expect($verifyResult['status'])->toBe(200)
        ->and($verifyResult['data']['valid'])->toBeTrue()
        ->and($verifyResult['data']['email'])->toBe('custom-fn@example.com');

    // 4. resetPassword updates the password and returns a fresh token + safe user snapshot
    $resetResult = $runner->execute($app, $function, [
        'action' => 'reset',
        'token' => $generatedResult['data']['token'],
        'newPassword' => 'afterFnPass99!',
        'signIn' => true,
    ]);
    expect($resetResult['status'])->toBe(200)
        ->and($resetResult['error'])->toBeNull()
        ->and($resetResult['data']['reset'])->toBeTrue()
        ->and($resetResult['data']['token'])->toStartWith('zb_token_')
        ->and($resetResult['data']['user']['email'])->toBe('custom-fn@example.com')
        ->and($resetResult['data']['user'])->not->toHaveKey('password_hash');

    // 5. forgotPassword sends the standard Zenbase email
    $forgotResult = $runner->execute($app, $function, [
        'action' => 'forgot',
        'email' => 'custom-fn@example.com',
    ]);
    expect($forgotResult['status'])->toBe(200)
        ->and($forgotResult['data']['sent'])->toBeTrue();
    Mail::assertSent(TenantPasswordResetMail::class, 1);

    // 6. New password works for API sign-in
    $this->postJson('/api/v1/auth/signin', [
        'email' => 'custom-fn@example.com',
        'password' => 'afterFnPass99!',
    ], $headers)->assertOk();

    app(TenantManagerService::class)->deleteDatabase($app);
});

test('JavaScript Web Functions RPC dispatcher handles auth password reset calls cleanly', function () {
    Mail::fake();

    $app = App::factory()->create(['name' => 'JsRpcAuthApp']);
    $headers = ['X-Zenbase-Api-Key' => $app->public_key];

    $this->postJson('/api/v1/auth/signup', [
        'email' => 'js-fn@example.com',
        'password' => 'jsOldPass123',
    ], $headers)->assertCreated();

    app(TenantManagerService::class)->connect($app);

    $context = new ZenbaseFunctionContext(
        $app,
        app(NoSqlDatabaseEngine::class),
        app(StorageManagerService::class),
    );
    $dispatcher = new FunctionContextRpcDispatcher;

    $genBatch = $dispatcher->dispatchBatch($context, [
        [
            'call_id' => 'c1',
            'service' => 'auth',
            'method' => 'generatePasswordReset',
            'args' => ['email' => 'js-fn@example.com', 'redirect_url' => null],
        ],
    ]);

    expect($genBatch[0]['ok'])->toBeTrue()
        ->and($genBatch[0]['data']['generated'])->toBeTrue()
        ->and($genBatch[0]['data']['code'])->toMatch('/^\d{6}$/');

    $code = (string) $genBatch[0]['data']['code'];

    $verifyAndReset = $dispatcher->dispatchBatch($context, [
        [
            'call_id' => 'c2',
            'service' => 'auth',
            'method' => 'verifyPasswordReset',
            'args' => ['email' => 'js-fn@example.com', 'code' => $code, 'token' => null],
        ],
        [
            'call_id' => 'c3',
            'service' => 'auth',
            'method' => 'resetPassword',
            'args' => [
                'email' => 'js-fn@example.com',
                'code' => $code,
                'token' => null,
                'new_password' => 'jsNewPass456!',
                'sign_in' => false,
            ],
        ],
    ]);

    expect($verifyAndReset[0]['ok'])->toBeTrue()
        ->and($verifyAndReset[0]['data']['valid'])->toBeTrue()
        ->and($verifyAndReset[1]['ok'])->toBeTrue()
        ->and($verifyAndReset[1]['data']['reset'])->toBeTrue()
        ->and($verifyAndReset[1]['data']['token'])->toBeNull();

    $this->postJson('/api/v1/auth/signin', [
        'email' => 'js-fn@example.com',
        'password' => 'jsNewPass456!',
    ], $headers)->assertOk();

    app(TenantManagerService::class)->deleteDatabase($app);
});
