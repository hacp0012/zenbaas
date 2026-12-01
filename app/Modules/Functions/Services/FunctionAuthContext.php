<?php

namespace App\Modules\Functions\Services;

use App\Models\App;
use App\Modules\Auth\Actions\AuthManager;
use App\Modules\Auth\Models\TenantUser;
use InvalidArgumentException;
use RuntimeException;

class FunctionAuthContext
{
    public const MAX_PASSWORD_RESETS_PER_INVOCATION = 5;

    private int $passwordResetRequestsCount = 0;

    private AuthManager $authManager;

    public function __construct(
        private ?TenantUser $user = null,
        private ?App $app = null,
        ?AuthManager $authManager = null,
    ) {
        $this->authManager = $authManager ?? app(AuthManager::class);
    }

    /**
     * Determine whether the caller is an authenticated tenant user.
     */
    public function check(): bool
    {
        return $this->user !== null;
    }

    /**
     * Return a safe snapshot of the authenticated tenant user, or null.
     *
     * @return array{id: string, email: string, auth_method: string, created_at: string|null}|null
     */
    public function user(): ?array
    {
        if (! $this->user) {
            return null;
        }

        return $this->formatUserSnapshot($this->user);
    }

    /**
     * Return the authenticated tenant user ID, or null.
     */
    public function id(): ?string
    {
        return $this->user?->id;
    }

    /**
     * Return the authenticated tenant user email, or null.
     */
    public function email(): ?string
    {
        return $this->user?->email;
    }

    /**
     * Send the standard Zenbase password reset email (6-digit code + optional CORS-validated link).
     * Always returns a neutral anti-enumeration response even if the email is unknown or blocked.
     *
     * @param  string|array{redirect_url?: string|null, redirectUrl?: string|null}|null  $optionsOrRedirectUrl
     * @return array{sent: bool, expires_in_minutes: int}
     */
    public function forgotPassword(string $email, string|array|null $optionsOrRedirectUrl = null): array
    {
        $cleanEmail = $this->validateEmail($email);
        $this->assertPasswordResetQuota();

        $redirectUrl = $this->extractRedirectUrl($optionsOrRedirectUrl);

        return $this->authManager->requestPasswordReset(
            email: $cleanEmail,
            appName: $this->app !== null ? $this->app->name : 'Zenbase',
            redirectUrl: $redirectUrl,
            app: $this->app,
        );
    }

    /**
     * Generate a 6-digit password reset code and a 64-character link token WITHOUT sending the default email,
     * allowing Web Functions to deliver custom-branded emails via `$context->mail` or SMS/WhatsApp via `$context->http`.
     *
     * @param  string|array{redirect_url?: string|null, redirectUrl?: string|null}|null  $optionsOrRedirectUrl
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
    public function generatePasswordReset(string $email, string|array|null $optionsOrRedirectUrl = null): array
    {
        $cleanEmail = $this->validateEmail($email);
        $this->assertPasswordResetQuota();

        $redirectUrl = $this->extractRedirectUrl($optionsOrRedirectUrl);

        return $this->authManager->generatePasswordReset(
            email: $cleanEmail,
            redirectUrl: $redirectUrl,
            app: $this->app,
        );
    }

    /**
     * Pre-validate a password reset code or link token without consuming it.
     * Accepted keys: `email`, `code`, `token`.
     *
     * @param  array<string, mixed>  $params
     * @return array{valid: bool, email: string, expires_at: string|null}
     */
    public function verifyPasswordReset(array $params): array
    {
        $email = is_string($params['email'] ?? null) ? $params['email'] : null;
        $code = isset($params['code']) && is_scalar($params['code']) ? (string) $params['code'] : null;
        $token = is_string($params['token'] ?? null) ? $params['token'] : null;

        return $this->authManager->verifyPasswordReset($email, $code, $token);
    }

    /**
     * Consume a valid password reset code or token, update the tenant user's password hash,
     * revoke existing sessions, and optionally issue a fresh session token.
     * Accepted keys: `email`, `code`, `token`, `new_password` / `newPassword`, `sign_in` / `signIn`.
     *
     * @param  array<string, mixed>  $params
     * @return array{
     *     reset: bool,
     *     user: array{id: string, email: string, auth_method: string, created_at: string|null},
     *     token: string|null
     * }
     */
    public function resetPassword(array $params): array
    {
        $email = is_string($params['email'] ?? null) ? $params['email'] : null;
        $code = isset($params['code']) && is_scalar($params['code']) ? (string) $params['code'] : null;
        $token = is_string($params['token'] ?? null) ? $params['token'] : null;

        $newPassword = $params['new_password'] ?? $params['newPassword'] ?? null;
        if (! is_string($newPassword) || mb_strlen($newPassword) < 6) {
            throw new InvalidArgumentException('Le nouveau mot de passe doit contenir au moins 6 caractères.');
        }

        $signIn = true;
        if (array_key_exists('sign_in', $params)) {
            $signIn = (bool) $params['sign_in'];
        } elseif (array_key_exists('signIn', $params)) {
            $signIn = (bool) $params['signIn'];
        }

        $result = $this->authManager->resetPassword(
            email: $email,
            code: $code,
            token: $token,
            newPassword: $newPassword,
            signIn: $signIn,
        );

        return [
            'reset' => $result['reset'],
            'user' => $this->formatUserSnapshot($result['user']),
            'token' => $result['token'],
        ];
    }

    /**
     * Format a tenant user into the safe read-only snapshot returned to Web Functions.
     *
     * @return array{id: string, email: string, auth_method: string, created_at: string|null}
     */
    private function formatUserSnapshot(TenantUser $user): array
    {
        return [
            'id' => $user->id,
            'email' => $user->email,
            'auth_method' => $user->auth_method,
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }

    /**
     * Validate and normalize an email address for password reset operations.
     */
    private function validateEmail(string $email): string
    {
        $clean = mb_strtolower(trim($email));

        if ($clean === '' || filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException("L'adresse e-mail fournie est invalide.");
        }

        return $clean;
    }

    /**
     * Enforce a per-invocation cap on password reset generation to prevent accidental abuse loops.
     */
    private function assertPasswordResetQuota(): void
    {
        if ($this->passwordResetRequestsCount >= self::MAX_PASSWORD_RESETS_PER_INVOCATION) {
            throw new RuntimeException(
                'Limite de demandes de réinitialisation de mot de passe atteinte pour cette invocation (max '.self::MAX_PASSWORD_RESETS_PER_INVOCATION.').'
            );
        }

        $this->passwordResetRequestsCount++;
    }

    /**
     * Extract an optional redirect URL from either a string or an options array.
     *
     * @param  string|array{redirect_url?: string|null, redirectUrl?: string|null}|null  $optionsOrRedirectUrl
     */
    private function extractRedirectUrl(string|array|null $optionsOrRedirectUrl): ?string
    {
        if (is_string($optionsOrRedirectUrl)) {
            $trimmed = trim($optionsOrRedirectUrl);

            return $trimmed !== '' ? $trimmed : null;
        }

        if (is_array($optionsOrRedirectUrl)) {
            $candidate = $optionsOrRedirectUrl['redirect_url'] ?? $optionsOrRedirectUrl['redirectUrl'] ?? null;
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }
}
