<?php

use App\Mail\SupportMessageMail;
use App\Mail\SupportReplyMail;
use App\Models\App;
use App\Models\PlatformSetting;
use App\Models\SupportMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

test('admin can configure the platform support email from both configs and support inbox', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $client = User::factory()->create(['is_admin' => false]);

    // Non-admin blocked
    $this->actingAs($client)
        ->put('/admin/support/email', ['support_email' => 'hacker@example.test'])
        ->assertForbidden();

    // Update from admin support workspace
    $this->actingAs($admin)
        ->put('/admin/support/email', ['support_email' => 'Support@Zenbase.IO'])
        ->assertRedirect();

    expect(PlatformSetting::supportEmail())->toBe('support@zenbase.io');

    // Update from admin global configs
    $defaults = PlatformSetting::allSettings();
    $this->actingAs($admin)
        ->put('/admin/settings/configs', [
            ...$defaults,
            'support_email' => 'helpdesk@zenbase.io',
        ])
        ->assertRedirect();

    expect(PlatformSetting::supportEmail())->toBe('helpdesk@zenbase.io');
});

test('client can send an internal support message and dispatch an email to the configured support address', function () {
    Mail::fake();

    PlatformSetting::saveSettings([
        'support_email' => 'support@zenbase.io',
    ]);

    $client = User::factory()->create([
        'name' => 'Alex Dev',
        'email' => 'alex@client.test',
        'is_admin' => false,
    ]);
    $app = App::factory()->create(['user_id' => $client->id, 'name' => 'ShopApp']);

    $this->actingAs($client)
        ->get('/dashboard/support')
        ->assertOk();

    $response = $this->actingAs($client)
        ->post('/dashboard/support', [
            'category' => SupportMessage::CATEGORY_FEATURE_REQUEST,
            'priority' => SupportMessage::PRIORITY_HIGH,
            'app_id' => $app->id,
            'subject' => 'Ajouter des webhooks SQLite temps réel',
            'body' => 'Ce serait génial de recevoir un webhook à chaque insertion de document.',
            'send_email' => true,
        ]);

    $message = SupportMessage::query()->first();
    expect($message)->not->toBeNull();
    expect($message->user_id)->toBe($client->id);
    expect($message->app_id)->toBe($app->id);
    expect($message->category)->toBe(SupportMessage::CATEGORY_FEATURE_REQUEST);
    expect($message->sent_via_email)->toBeTrue();
    expect($message->email_recipient)->toBe('support@zenbase.io');
    expect($message->admin_read_at)->toBeNull();

    $response->assertRedirect("/dashboard/support?message={$message->id}");

    Mail::assertSent(SupportMessageMail::class, function (SupportMessageMail $mail) use ($client): bool {
        return $mail->hasTo('support@zenbase.io')
            && $mail->hasReplyTo($client->email)
            && $mail->appName === 'ShopApp';
    });
});

test('admin can view, reply to, update status, toggle read, and delete support messages', function () {
    Mail::fake();

    PlatformSetting::saveSettings([
        'support_email' => 'support@zenbase.io',
    ]);

    $admin = User::factory()->create(['is_admin' => true, 'name' => 'Super Admin']);
    $client = User::factory()->create(['is_admin' => false, 'email' => 'client@example.test']);

    $message = SupportMessage::factory()->create([
        'user_id' => $client->id,
        'category' => SupportMessage::CATEGORY_BUG_REPORT,
        'subject' => 'Erreur export JSON',
        'admin_read_at' => null,
    ]);

    // Selecting a message in admin inbox marks it as read
    $this->actingAs($admin)
        ->get("/admin/support?message={$message->id}")
        ->assertOk();

    $message->refresh();
    expect($message->admin_read_at)->not->toBeNull();

    // Admin replies with email notification
    $this->actingAs($admin)
        ->post("/admin/support/{$message->id}/reply", [
            'body' => 'Merci pour votre retour, le correctif est déployé.',
            'notify_by_email' => true,
        ])
        ->assertRedirect("/admin/support?message={$message->id}");

    $message->refresh();
    expect($message->status)->toBe(SupportMessage::STATUS_IN_PROGRESS);
    expect($message->client_read_at)->toBeNull();
    expect($message->replies()->count())->toBe(1);

    Mail::assertSent(SupportReplyMail::class, function (SupportReplyMail $mail) use ($client): bool {
        return $mail->hasTo($client->email);
    });

    // Update status to resolved
    $this->actingAs($admin)
        ->patch("/admin/support/{$message->id}/status", ['status' => SupportMessage::STATUS_RESOLVED])
        ->assertRedirect();

    expect($message->fresh()->status)->toBe(SupportMessage::STATUS_RESOLVED);

    // Toggle unread
    $this->actingAs($admin)
        ->patch("/admin/support/{$message->id}/toggle-read")
        ->assertRedirect();

    expect($message->fresh()->admin_read_at)->toBeNull();

    // Delete message
    $this->actingAs($admin)
        ->delete("/admin/support/{$message->id}")
        ->assertRedirect('/admin/support');

    expect(SupportMessage::query()->find($message->id))->toBeNull();
});

test('client cannot reply to another clients support message or attach another users app', function () {
    $clientA = User::factory()->create(['is_admin' => false]);
    $clientB = User::factory()->create(['is_admin' => false]);
    $appA = App::factory()->create(['user_id' => $clientA->id]);

    $messageA = SupportMessage::factory()->create(['user_id' => $clientA->id]);

    // Client B cannot reply to Client A's thread
    $this->actingAs($clientB)
        ->post("/dashboard/support/{$messageA->id}/reply", [
            'body' => 'Trying to hijack thread',
        ])
        ->assertNotFound();

    // Client B cannot attach Client A's app
    $this->actingAs($clientB)
        ->post('/dashboard/support', [
            'category' => SupportMessage::CATEGORY_SUPPORT,
            'priority' => SupportMessage::PRIORITY_NORMAL,
            'app_id' => $appA->id,
            'subject' => 'Cross-tenant attempt',
            'body' => 'Attempting to reference an app owned by another user.',
        ])
        ->assertSessionHasErrors('app_id');
});
