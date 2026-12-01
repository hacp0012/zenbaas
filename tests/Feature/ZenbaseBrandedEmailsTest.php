<?php

use App\Mail\SupportMessageMail;
use App\Mail\SupportReplyMail;
use App\Mail\TenantOtpMail;
use App\Models\SupportMessage;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('verify email notification renders branded Zenbase HTML template', function () {
    $user = User::factory()->unverified()->create(['name' => 'Marie Dev']);

    $mailMessage = (new VerifyEmail)->toMail($user);

    expect($mailMessage->subject)->toBe('Vérifiez votre adresse e-mail — Zenbase');
    expect($mailMessage->view)->toBe('emails.verify-email');

    $html = view($mailMessage->view, $mailMessage->viewData)->render();

    expect($html)
        ->toContain('Confirmez votre adresse e-mail')
        ->toContain('Marie Dev')
        ->toContain('Vérifier mon adresse e-mail')
        ->toContain('Plateforme BaaS Souveraine')
        ->toContain('/email/verify/');
});

test('reset password notification renders branded Zenbase HTML template with reset link', function () {
    $user = User::factory()->create([
        'name' => 'Paul Admin',
        'email' => 'paul@zenbase.test',
    ]);

    $mailMessage = (new ResetPassword('test-reset-token-123'))->toMail($user);

    expect($mailMessage->subject)->toBe('Réinitialisation de votre mot de passe — Zenbase');
    expect($mailMessage->view)->toBe('emails.reset-password');

    $html = view($mailMessage->view, $mailMessage->viewData)->render();

    expect($html)
        ->toContain('Réinitialisez votre mot de passe')
        ->toContain('Paul Admin')
        ->toContain('Réinitialiser mon mot de passe')
        ->toContain('test-reset-token-123')
        ->toContain('paul%40zenbase.test');
});

test('tenant otp mailable renders branded Zenbase HTML template with 6-digit code', function () {
    $mailable = new TenantOtpMail('482910', 'ShopApp');
    $html = $mailable->render();

    expect($mailable->envelope()->subject)->toBe('[ShopApp] Votre code de connexion OTP : 482910');
    expect($html)
        ->toContain('Connexion à ShopApp')
        ->toContain('482910')
        ->toContain('Code OTP')
        ->toContain('Zenbase Auth');
});

test('support message and support reply mailables render branded Zenbase templates and escape HTML', function () {
    $client = User::factory()->create([
        'name' => 'Alex <script>alert(1)</script>',
        'email' => 'alex@client.test',
    ]);

    $supportMessage = SupportMessage::factory()->create([
        'user_id' => $client->id,
        'category' => SupportMessage::CATEGORY_BUG_REPORT,
        'priority' => SupportMessage::PRIORITY_HIGH,
        'subject' => 'Bug WebSocket',
        'body' => "Ligne 1\n<b>gras</b>",
    ]);

    $messageMail = new SupportMessageMail(
        supportMessage: $supportMessage,
        senderName: $client->name,
        senderEmail: $client->email,
        appName: 'RealtimeChat',
    );
    $messageHtml = $messageMail->render();

    expect($messageHtml)
        ->toContain('Bug WebSocket')
        ->toContain('RealtimeChat')
        ->toContain('Ouvrir dans Zenbase Admin')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<script>alert(1)</script>');

    $replyMail = new SupportReplyMail(
        supportMessage: $supportMessage,
        replyBody: 'Correctif déployé sur votre instance.',
        adminName: 'Équipe Zenbase',
        replyToAddress: 'support@zenbase.io',
    );
    $replyHtml = $replyMail->render();

    expect($replyHtml)
        ->toContain('Bug WebSocket')
        ->toContain('Équipe Zenbase')
        ->toContain('Correctif déployé sur votre instance.')
        ->toContain('Consulter la discussion sur Zenbase');
});
