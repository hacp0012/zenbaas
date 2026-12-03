<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Aligns WebAuthn Passkeys Relying Party ID and Allowed Origins with the active application URL
 * and served request origin (including reverse-proxy HTTPS headers and local dev hosts),
 * while strictly respecting explicit PASSKEYS_RELYING_PARTY_ID / PASSKEYS_ALLOWED_ORIGINS overrides.
 */
class ConfigurePasskeysForRequest
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isPasskeyRoute($request)) {
            return $next($request);
        }

        $explicitRpId = (bool) config('fortify.passkeys.explicit_relying_party_id', false);
        $explicitOrigins = (bool) config('fortify.passkeys.explicit_allowed_origins', false);

        $configuredOrigins = config('passkeys.allowed_origins', config('fortify.passkeys.allowed_origins', []));
        $origins = [];

        if (is_array($configuredOrigins)) {
            foreach ($configuredOrigins as $origin) {
                if (is_string($origin) && trim($origin) !== '') {
                    $origins[] = rtrim(trim($origin), '/');
                }
            }
        }

        $appUrl = rtrim(trim((string) config('app.url', '')), '/');
        $requestHost = $this->resolveEffectiveHost($request);
        $requestOrigin = $this->resolveEffectiveOrigin($request);

        if (! $explicitOrigins) {
            if ($appUrl !== '') {
                $origins[] = $appUrl;
                $this->appendSchemeVariants($origins, $appUrl);
            }

            if ($requestOrigin !== '') {
                $origins[] = $requestOrigin;
                $this->appendSchemeVariants($origins, $requestOrigin);
            }

            if (app()->environment(['local', 'testing'])) {
                $origins[] = 'http://localhost';
                $origins[] = 'http://localhost:8000';
                $origins[] = 'http://127.0.0.1:8000';
            }
        }

        $normalizedOrigins = array_values(array_unique(array_filter(
            $origins,
            fn (string $origin): bool => $origin !== ''
                && preg_match('#^https?://#i', $origin) === 1
                && ($explicitOrigins || app()->environment(['local', 'testing']) || ! $this->isLocalhostOrigin($origin)),
        )));

        $currentRpId = $this->normalizeRelyingPartyId((string) config('passkeys.relying_party_id', ''));

        if (! $explicitRpId && $requestHost !== '' && ! $this->isIpAddress($requestHost)) {
            $currentRpId = $this->normalizeRelyingPartyId($requestHost);
        } elseif ($currentRpId === '' && $appUrl !== '') {
            $currentRpId = $this->normalizeRelyingPartyId($appUrl);
        }

        if ($currentRpId !== '') {
            config(['passkeys.relying_party_id' => $currentRpId]);
        }

        if ($normalizedOrigins !== []) {
            config(['passkeys.allowed_origins' => $normalizedOrigins]);
        }

        return $next($request);
    }

    private function isPasskeyRoute(Request $request): bool
    {
        return $request->is(
            'passkeys',
            'passkeys/*',
            'user/passkeys',
            'user/passkeys/*',
            'settings/security',
        );
    }

    private function resolveEffectiveHost(Request $request): string
    {
        $forwardedHost = trim((string) $request->headers->get('X-Forwarded-Host', ''));

        if ($forwardedHost !== '') {
            $firstHost = trim(explode(',', $forwardedHost)[0]);
            $hostOnly = parse_url("http://{$firstHost}", PHP_URL_HOST);

            if (is_string($hostOnly) && $hostOnly !== '') {
                return strtolower($hostOnly);
            }
        }

        return strtolower(trim($request->getHost()));
    }

    private function resolveEffectiveOrigin(Request $request): string
    {
        $originHeader = trim((string) $request->headers->get('Origin', ''));
        $host = $this->resolveEffectiveHost($request);

        // If browser sent Origin header matching the active request host, preserve its exact scheme + port
        if ($originHeader !== '' && preg_match('#^https?://#i', $originHeader) === 1) {
            $originHost = parse_url($originHeader, PHP_URL_HOST);
            if (is_string($originHost) && strtolower($originHost) === $host) {
                return rtrim($originHeader, '/');
            }
        }

        $forwardedProto = strtolower(trim(explode(',', (string) $request->headers->get('X-Forwarded-Proto', ''))[0]));
        $scheme = in_array($forwardedProto, ['http', 'https'], true)
            ? $forwardedProto
            : $request->getScheme();

        $forwardedHost = trim(explode(',', (string) $request->headers->get('X-Forwarded-Host', ''))[0]);
        $httpHost = $forwardedHost !== '' ? $forwardedHost : $request->getHttpHost();

        if ($httpHost === '') {
            return '';
        }

        return rtrim("{$scheme}://{$httpHost}", '/');
    }

    /**
     * Add https:// counterpart for reverse-proxy deployments where APP_URL or internal request uses http://.
     *
     * @param  array<int, string>  $origins
     */
    private function appendSchemeVariants(array &$origins, string $origin): void
    {
        $parsed = parse_url($origin);

        if (! is_array($parsed) || ! isset($parsed['scheme'], $parsed['host'])) {
            return;
        }

        $host = strtolower((string) $parsed['host']);
        $port = isset($parsed['port']) ? (int) $parsed['port'] : null;

        if ($parsed['scheme'] === 'http' && ! in_array($host, ['localhost', '127.0.0.1'], true)) {
            $httpsOrigin = ($port !== null && $port !== 80 && $port !== 443)
                ? "https://{$host}:{$port}"
                : "https://{$host}";
            $origins[] = $httpsOrigin;
        }
    }

    private function normalizeRelyingPartyId(string $value): string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return '';
        }

        $parsedHost = str_contains($trimmed, '://')
            ? parse_url($trimmed, PHP_URL_HOST)
            : parse_url('https://'.ltrim($trimmed, '/'), PHP_URL_HOST);

        return is_string($parsedHost) ? strtolower(trim($parsedHost)) : '';
    }

    private function isLocalhostOrigin(string $origin): bool
    {
        $host = parse_url($origin, PHP_URL_HOST);

        return is_string($host) && in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);
    }

    private function isIpAddress(string $host): bool
    {
        return filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false;
    }
}
