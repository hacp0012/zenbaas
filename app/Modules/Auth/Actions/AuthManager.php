<?php

namespace App\Modules\Auth\Actions;

use App\Mail\TenantOtpMail;
use App\Mail\TenantPasswordResetMail;
use App\Models\App;
use App\Modules\Auth\Models\TenantUser;
use App\Services\DashboardRealtimeService;
use App\Services\TenantManagerService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use RuntimeException;

class AuthManager
{
    public const PASSWORD_RESET_TTL_MINUTES = 15;

    public const PASSWORD_RESET_MAX_ATTEMPTS = 5;

    public const OTP_PASSWORD_GRACE_MINUTES = 10;

    public function __construct(public TokenGenerator $tokenGenerator) {}

    /**
     * Register a new tenant user with email, password, and optional display name.
     *
     * @return array{user: TenantUser, token: string}
     */
    public function signUp(string $email, string $password, ?string $name = null): array
    {
        $normalizedEmail = mb_strtolower(trim($email));
        $normalizedName = $name !== null && trim($name) !== '' ? trim($name) : null;

        $existing = TenantUser::query()->where('email', $normalizedEmail)->first();

        if ($existing) {
            throw new RuntimeException('Un utilisateur avec cette adresse e-mail existe déjà.');
        }

        $token = $this->tokenGenerator->generate();

        $user = TenantUser::query()->create([
            'name' => $normalizedName,
            'email' => $normalizedEmail,
            'password_hash' => Hash::make($password),
            'auth_method' => 'password',
            'is_blocked' => false,
            'access_token' => $token,
        ]);

        $this->notifyAuthDashboard('user.registered', ['email' => $normalizedEmail]);

        return [
            'user' => $user,
            'token' => $token,
        ];
    }

    /**
     * Authenticate a tenant user with email and password.
     *
     * @return array{user: TenantUser, token: string}
     */
    public function signInWithPassword(string $email, string $password): array
    {
        $normalizedEmail = mb_strtolower(trim($email));

        $user = TenantUser::query()->where('email', $normalizedEmail)->first();

        if (! $user || ! $user->password_hash || ! Hash::check($password, $user->password_hash)) {
            throw new RuntimeException('Identifiants invalides.');
        }

        if ($user->is_blocked) {
            throw new RuntimeException('Ce compte utilisateur est suspendu.');
        }

        $token = $this->tokenGenerator->generate();
        $user->update(['access_token' => $token]);

        return [
            'user' => $user,
            'token' => $token,
        ];
    }

    /**
     * Generate a 6-digit OTP code and send it via email.
     *
     * @return array{email: string, expires_at: string}
     */
    public function sendOtp(string $email, string $appName = 'Zenbase'): array
    {
        $normalizedEmail = mb_strtolower(trim($email));

        $user = TenantUser::query()->firstOrCreate(
            ['email' => $normalizedEmail],
            [
                'auth_method' => 'otp',
                'is_blocked' => false,
            ]
        );

        if ($user->is_blocked) {
            throw new RuntimeException('Ce compte utilisateur est suspendu.');
        }

        $otpCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes(10);

        $user->update([
            'otp_code' => $otpCode,
            'otp_expires_at' => $expiresAt,
        ]);

        Mail::to($normalizedEmail)->send(new TenantOtpMail($otpCode, $appName));

        $this->notifyAuthDashboard('otp.sent', ['email' => $normalizedEmail]);

        return [
            'email' => $normalizedEmail,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * Validate a 6-digit OTP code, consume it, and return an access token.
     *
     * @return array{user: TenantUser, token: string}
     */
    public function verifyOtp(string $email, string $code): array
    {
        $normalizedEmail = mb_strtolower(trim($email));

        $user = TenantUser::query()->where('email', $normalizedEmail)->first();

        if (! $user || ! $user->otp_code || $user->otp_code !== trim($code)) {
            throw new RuntimeException('Code OTP invalide.');
        }

        if (! $user->otp_expires_at || $user->otp_expires_at->isPast()) {
            throw new RuntimeException('Le code OTP a expiré.');
        }

        if ($user->is_blocked) {
            throw new RuntimeException('Ce compte utilisateur est suspendu.');
        }

        $token = $this->tokenGenerator->generate();

        $user->update([
            'otp_code' => null,
            'otp_expires_at' => null,
            'otp_verified_at' => now(),
            'access_token' => $token,
        ]);

        $this->notifyAuthDashboard('otp.verified', ['email' => $normalizedEmail]);

        return [
            'user' => $user,
            'token' => $token,
        ];
    }

    /**
     * Generate a 6-digit password reset code and a 64-character link token for a tenant user
     * without sending the default Zenbase email (useful for Web Functions sending custom emails/SMS).
     *
     * @return array{
     *     generated: bool,
     *     email: string,
     *     code: string|null,
     *     token: string|null,
     *     reset_url: string|null,
     *     expires_at: string|null,
     *     expires_in_minutes: int
     * }
     */
    public function generatePasswordReset(
        string $email,
        ?string $redirectUrl = null,
        ?App $app = null,
    ): array {
        $normalizedEmail = mb_strtolower(trim($email));
        $validatedRedirectUrl = $this->validateRedirectUrl($redirectUrl, $app);

        $user = TenantUser::query()->where('email', $normalizedEmail)->first();

        if (! $user || $user->is_blocked) {
            return [
                'generated' => false,
                'email' => $normalizedEmail,
                'code' => null,
                'token' => null,
                'reset_url' => null,
                'expires_at' => null,
                'expires_in_minutes' => self::PASSWORD_RESET_TTL_MINUTES,
            ];
        }

        $resetCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $resetToken = bin2hex(random_bytes(32));
        $expiresAt = now()->addMinutes(self::PASSWORD_RESET_TTL_MINUTES);

        $user->update([
            'password_reset_code_hash' => hash('sha256', $resetCode),
            'password_reset_token_hash' => hash('sha256', $resetToken),
            'password_reset_expires_at' => $expiresAt,
            'password_reset_attempts' => 0,
        ]);

        $resetUrl = $validatedRedirectUrl !== null
            ? $this->appendResetQueryParams($validatedRedirectUrl, $resetToken, $normalizedEmail)
            : null;

        $this->notifyAuthDashboard('password_reset.requested', ['email' => $normalizedEmail]);

        return [
            'generated' => true,
            'email' => $normalizedEmail,
            'code' => $resetCode,
            'token' => $resetToken,
            'reset_url' => $resetUrl,
            'expires_at' => $expiresAt->toIso8601String(),
            'expires_in_minutes' => self::PASSWORD_RESET_TTL_MINUTES,
        ];
    }

    /**
     * Initiate a forgot-password email containing a 6-digit reset code and (optionally) a clickable reset link.
     * Always returns a neutral success payload when the email is unknown or blocked to prevent account enumeration.
     *
     * @return array{sent: bool, expires_in_minutes: int}
     */
    public function requestPasswordReset(
        string $email,
        string $appName = 'Zenbase',
        ?string $redirectUrl = null,
        ?App $app = null,
    ): array {
        $generated = $this->generatePasswordReset($email, $redirectUrl, $app);

        if ($generated['generated'] && $generated['code'] !== null) {
            Mail::to($generated['email'])->send(new TenantPasswordResetMail(
                resetCode: $generated['code'],
                appName: $appName,
                resetUrl: $generated['reset_url'],
                expiresInMinutes: $generated['expires_in_minutes'],
            ));
        }

        return [
            'sent' => true,
            'expires_in_minutes' => $generated['expires_in_minutes'],
        ];
    }

    /**
     * Check whether a password reset code or link token is valid without consuming it.
     *
     * @return array{valid: bool, email: string, expires_at: string|null}
     */
    public function verifyPasswordReset(?string $email, ?string $code, ?string $token): array
    {
        $user = $this->resolveValidPasswordResetUser($email, $code, $token);

        return [
            'valid' => true,
            'email' => $user->email,
            'expires_at' => $user->password_reset_expires_at?->toIso8601String(),
        ];
    }

    /**
     * Consume a valid password reset code or token, update the password hash, revoke existing sessions,
     * and optionally issue a fresh session token.
     *
     * @return array{user: TenantUser, token: string|null, reset: bool}
     */
    public function resetPassword(
        ?string $email,
        ?string $code,
        ?string $token,
        string $newPassword,
        bool $signIn = true,
    ): array {
        $user = $this->resolveValidPasswordResetUser($email, $code, $token);
        $newAccessToken = $signIn ? $this->tokenGenerator->generate() : null;

        $user->update([
            'password_hash' => Hash::make($newPassword),
            'password_reset_code_hash' => null,
            'password_reset_token_hash' => null,
            'password_reset_expires_at' => null,
            'password_reset_attempts' => 0,
            'otp_verified_at' => null,
            'access_token' => $newAccessToken,
        ]);

        $this->notifyAuthDashboard('password_reset.completed', ['email' => $user->email]);

        return [
            'user' => $user->fresh() ?? $user,
            'token' => $newAccessToken,
            'reset' => true,
        ];
    }

    /**
     * Resolve a tenant user from a Bearer token.
     */
    public function resolveUserFromToken(?string $token): ?TenantUser
    {
        if (! $token || trim($token) === '') {
            return null;
        }

        $user = TenantUser::query()->where('access_token', trim($token))->first();

        if (! $user || $user->is_blocked) {
            return null;
        }

        return $user;
    }

    /**
     * Update an authenticated tenant user's password after verifying the current password when set
     * (unless the user recently verified an OTP within the grace window).
     */
    public function updatePassword(TenantUser $user, ?string $currentPassword, string $newPassword): TenantUser
    {
        $hasRecentOtpGrace = $user->otp_verified_at !== null
            && $user->otp_verified_at->gt(now()->subMinutes(self::OTP_PASSWORD_GRACE_MINUTES));

        if ($user->password_hash !== null && $user->password_hash !== '' && ! $hasRecentOtpGrace) {
            if (! $currentPassword || ! Hash::check($currentPassword, $user->password_hash)) {
                throw new RuntimeException('Le mot de passe actuel est incorrect.');
            }
        }

        $user->update([
            'password_hash' => Hash::make($newPassword),
            'otp_verified_at' => null,
        ]);

        return $user->fresh() ?? $user;
    }

    /**
     * Revoke the current user's access token.
     */
    public function signOut(TenantUser $user): void
    {
        $user->update(['access_token' => null]);
    }

    /**
     * Validate a reset code or token against `auth_users`, enforcing expiry, block status, and max attempts.
     */
    private function resolveValidPasswordResetUser(?string $email, ?string $code, ?string $token): TenantUser
    {
        $cleanEmail = $email !== null ? mb_strtolower(trim($email)) : '';
        $cleanCode = $code !== null ? trim($code) : '';
        $cleanToken = $token !== null ? trim($token) : '';

        if ($cleanCode === '' && $cleanToken === '') {
            throw new RuntimeException('Veuillez fournir un code à 6 chiffres ou un jeton de réinitialisation.');
        }

        $user = null;

        if ($cleanToken !== '') {
            $tokenHash = hash('sha256', $cleanToken);
            $query = TenantUser::query()->where('password_reset_token_hash', $tokenHash);
            if ($cleanEmail !== '') {
                $query->where('email', $cleanEmail);
            }
            $user = $query->first();

            if (! $user) {
                if ($cleanEmail !== '') {
                    $candidate = TenantUser::query()->where('email', $cleanEmail)->first();
                    if ($candidate) {
                        $this->recordFailedResetAttempt($candidate);
                    }
                }
                throw new RuntimeException('Jeton de réinitialisation invalide ou expiré.');
            }
        } else {
            if ($cleanEmail === '') {
                throw new RuntimeException('L\'adresse e-mail est requise pour valider un code de réinitialisation.');
            }

            $user = TenantUser::query()->where('email', $cleanEmail)->first();

            if (! $user || ! $user->password_reset_code_hash) {
                throw new RuntimeException('Code de réinitialisation invalide ou expiré.');
            }
        }

        if ($user->is_blocked) {
            throw new RuntimeException('Ce compte utilisateur est suspendu.');
        }

        if (! $user->password_reset_expires_at || $user->password_reset_expires_at->isPast()) {
            $this->clearPasswordResetState($user);
            throw new RuntimeException('Le code ou jeton de réinitialisation a expiré. Veuillez en demander un nouveau.');
        }

        if ($user->password_reset_attempts >= self::PASSWORD_RESET_MAX_ATTEMPTS) {
            $this->clearPasswordResetState($user);
            throw new RuntimeException('Trop de tentatives échouées. Veuillez demander un nouveau code de réinitialisation.');
        }

        if ($cleanToken !== '') {
            $expectedHash = (string) $user->password_reset_token_hash;
            if (! hash_equals($expectedHash, hash('sha256', $cleanToken))) {
                $this->recordFailedResetAttempt($user);
                throw new RuntimeException('Jeton de réinitialisation invalide ou expiré.');
            }
        } else {
            $expectedHash = (string) $user->password_reset_code_hash;
            if (! hash_equals($expectedHash, hash('sha256', $cleanCode))) {
                $this->recordFailedResetAttempt($user);
                throw new RuntimeException('Code de réinitialisation invalide.');
            }
        }

        return $user;
    }

    /**
     * Increment the failed reset attempt counter and invalidate the active reset state once the limit is reached.
     */
    private function recordFailedResetAttempt(TenantUser $user): void
    {
        if (! $user->password_reset_code_hash && ! $user->password_reset_token_hash) {
            return;
        }

        $nextAttempts = ((int) $user->password_reset_attempts) + 1;

        if ($nextAttempts >= self::PASSWORD_RESET_MAX_ATTEMPTS) {
            $this->clearPasswordResetState($user);

            return;
        }

        $user->update(['password_reset_attempts' => $nextAttempts]);
    }

    /**
     * Wipe active password reset credentials from the user record.
     */
    private function clearPasswordResetState(TenantUser $user): void
    {
        $user->update([
            'password_reset_code_hash' => null,
            'password_reset_token_hash' => null,
            'password_reset_expires_at' => null,
            'password_reset_attempts' => 0,
        ]);
    }

    /**
     * Validate an optional redirect URL against HTTP(S) rules and the application's configured CORS origins.
     */
    private function validateRedirectUrl(?string $redirectUrl, ?App $app): ?string
    {
        if ($redirectUrl === null || trim($redirectUrl) === '') {
            return null;
        }

        $trimmed = trim($redirectUrl);

        if (filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('L\'URL de redirection fournie est invalide.');
        }

        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('L\'URL de redirection doit utiliser le protocole http:// ou https://.');
        }

        $port = isset($parts['port']) ? ":{$parts['port']}" : '';
        $origin = "{$scheme}://{$host}{$port}";

        if ($app !== null) {
            $allowedOrigins = $app->corsOrigins()->pluck('origin')
                ->map(fn (mixed $o): string => rtrim(strtolower(trim((string) $o)), '/'))
                ->filter()
                ->values()
                ->all();

            if ($allowedOrigins !== [] && ! in_array('*', $allowedOrigins, true) && ! in_array($origin, $allowedOrigins, true)) {
                throw new InvalidArgumentException(
                    "L'origine [{$origin}] de redirect_url n'est pas autorisée dans la configuration CORS de cette application."
                );
            }
        }

        return $trimmed;
    }

    /**
     * Append `token` and `email` query parameters cleanly to a validated redirect URL.
     */
    private function appendResetQueryParams(string $baseUrl, string $token, string $email): string
    {
        $separator = str_contains($baseUrl, '?') ? '&' : '?';

        return $baseUrl.$separator.http_build_query([
            'token' => $token,
            'email' => $email,
        ]);
    }

    /**
     * Notify the application owner's Auth Live dashboard view when tenant users sign up or authenticate.
     *
     * @param  array<string, mixed>  $payload
     */
    private function notifyAuthDashboard(string $event, array $payload = []): void
    {
        $currentApp = app(TenantManagerService::class)->currentApp();

        if ($currentApp === null) {
            return;
        }

        app(DashboardRealtimeService::class)->notifyAppDashboard(
            app: $currentApp,
            topic: 'auth',
            event: $event,
            payload: $payload,
            throttleSeconds: 1,
        );
    }
}
