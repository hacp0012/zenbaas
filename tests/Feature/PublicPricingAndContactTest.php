<?php

use App\Mail\ContactMessageMail;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('public pricing page renders default platform quotas dynamically', function () {
    PlatformSetting::saveSettings([
        'default_user_max_apps' => 3,
        'default_user_max_storage_mb' => 250,
        'default_user_max_functions_per_app' => 5,
        'default_push_max_devices' => 50,
        'default_user_max_connections_per_app' => 25,
        'default_realtime_max_payload_kb' => 64,
        'default_api_rate_limit' => 200,
    ]);

    $this->get(route('pricing'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('pricing')
            ->where('quotas.max_apps', 3)
            ->where('quotas.max_storage_mb', 250)
            ->where('quotas.max_functions_per_app', 5)
            ->where('quotas.max_push_devices_per_app', 50)
            ->where('quotas.max_realtime_connections_per_app', 25)
            ->where('quotas.realtime_max_payload_kb', 64)
            ->where('quotas.api_rate_limit', 200)
        );
});

test('public contact page renders and prefills subject from query string', function () {
    PlatformSetting::saveSettings([
        'support_email' => 'support@zenbase.test',
    ]);

    $this->get(route('contact', ['subject' => 'Demande de quotas personnalisés']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('contact')
            ->where('supportEmail', 'support@zenbase.test')
            ->where('initialSubject', 'Demande de quotas personnalisés')
        );
});

test('contact form validates required fields and rejects invalid input', function () {
    Mail::fake();

    $this->from(route('contact'))
        ->post(route('contact.send'), [
            'name' => 'A',
            'email' => 'not-an-email',
            'subject' => 'Hi',
            'message' => 'Court',
        ])
        ->assertRedirect(route('contact'))
        ->assertSessionHasErrors(['name', 'email', 'subject', 'message']);

    Mail::assertNothingSent();
});

test('contact form delivers email to configured platform support address with sender reply-to', function () {
    Mail::fake();

    PlatformSetting::saveSettings([
        'support_email' => 'team@zenbase.test',
    ]);

    $this->post(route('contact.send'), [
        'name' => 'Marie Curie',
        'email' => 'marie@exemple.com',
        'subject' => 'Extension de stockage',
        'message' => 'Bonjour, nous souhaitons passer à 2 Go de stockage et 200 connexions Realtime.',
    ])
        ->assertRedirect(route('contact'))
        ->assertSessionHas('success');

    Mail::assertSent(ContactMessageMail::class, function (ContactMessageMail $mail): bool {
        return $mail->hasTo('team@zenbase.test')
            && $mail->hasReplyTo('marie@exemple.com', 'Marie Curie')
            && $mail->subjectLine === 'Extension de stockage'
            && str_contains($mail->bodyText, '2 Go de stockage');
    });
});

test('contact form falls back to the primary admin email when support email is not configured', function () {
    Mail::fake();

    PlatformSetting::saveSettings([
        'support_email' => null,
    ]);

    User::factory()->admin()->create([
        'email' => 'admin@zenbase.test',
    ]);

    $this->post(route('contact.send'), [
        'name' => 'Alex Dev',
        'email' => 'alex@exemple.com',
        'subject' => 'Question technique',
        'message' => 'Bonjour, comment augmenter le plafond de Web Functions par application ?',
    ])
        ->assertRedirect(route('contact'))
        ->assertSessionHas('success');

    Mail::assertSent(ContactMessageMail::class, function (ContactMessageMail $mail): bool {
        return $mail->hasTo('admin@zenbase.test')
            && $mail->hasReplyTo('alex@exemple.com', 'Alex Dev');
    });
});
