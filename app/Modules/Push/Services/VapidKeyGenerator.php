<?php

namespace App\Modules\Push\Services;

use App\Models\App;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

class VapidKeyGenerator
{
    /**
     * Generate a fresh ECDSA P-256 (prime256v1) VAPID key pair formatted per RFC 8292 (Base64URL).
     *
     * @return array{public_key: string, private_key: string}
     */
    public function generate(): array
    {
        $config = [
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];

        $resource = @openssl_pkey_new($config);
        $tempConfigPath = null;

        if ($resource === false) {
            $fallbackConfig = $this->resolveOpensslConfigPath();

            if ($fallbackConfig === null) {
                $tempConfigPath = tempnam(sys_get_temp_dir(), 'zb_openssl_');

                if (is_string($tempConfigPath)) {
                    file_put_contents($tempConfigPath, "[req]\ndistinguished_name = req_distinguished_name\n[req_distinguished_name]\n");
                    $fallbackConfig = $tempConfigPath;
                }
            }

            if ($fallbackConfig !== null) {
                $config['config'] = $fallbackConfig;
                $resource = @openssl_pkey_new($config);
            }
        }

        if (is_string($tempConfigPath) && is_file($tempConfigPath)) {
            @unlink($tempConfigPath);
        }

        if ($resource === false) {
            throw new RuntimeException(
                'Impossible de générer une paire de clés VAPID ECDSA P-256 via OpenSSL : '.(openssl_error_string() ?: 'erreur inconnue'),
            );
        }

        $details = openssl_pkey_get_details($resource);

        if (! is_array($details) || ! is_array($details['ec'] ?? null)) {
            throw new RuntimeException('Détails de clé ECDSA P-256 invalides retournés par OpenSSL.');
        }

        $ec = $details['ec'];
        $x = is_string($ec['x'] ?? null) ? str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) : '';
        $y = is_string($ec['y'] ?? null) ? str_pad($ec['y'], 32, "\0", STR_PAD_LEFT) : '';
        $d = is_string($ec['d'] ?? null) ? str_pad($ec['d'], 32, "\0", STR_PAD_LEFT) : '';

        if (strlen($x) !== 32 || strlen($y) !== 32 || strlen($d) !== 32) {
            throw new RuntimeException('Coordonnées ECDSA P-256 incomplètes lors de la génération VAPID.');
        }

        // Uncompressed ANSI X9.62 public key: 0x04 || X(32) || Y(32) = 65 bytes
        $rawPublicKey = "\x04".$x.$y;

        return [
            'public_key' => $this->base64UrlEncode($rawPublicKey),
            'private_key' => $this->base64UrlEncode($d),
        ];
    }

    /**
     * Ensure the given application has a persisted VAPID key pair (encrypted private key),
     * optionally forcing regeneration.
     *
     * @return array{public_key: string, private_key: string}
     */
    public function ensureForApp(App $app, bool $forceRegenerate = false): array
    {
        $currentSettings = $app->pushSettings();
        $existingPrivate = $app->vapidPrivateKey();

        if (
            ! $forceRegenerate
            && $currentSettings['vapid_public_key'] !== null
            && $existingPrivate !== null
        ) {
            return [
                'public_key' => $currentSettings['vapid_public_key'],
                'private_key' => $existingPrivate,
            ];
        }

        $pair = $this->generate();

        $settings = is_array($app->settings) ? $app->settings : [];
        $push = is_array($settings['push'] ?? null) ? $settings['push'] : [];

        $push['vapid_public_key'] = $pair['public_key'];
        $push['vapid_private_key_encrypted'] = Crypt::encryptString($pair['private_key']);
        $settings['push'] = $push;

        $app->update(['settings' => $settings]);

        return $pair;
    }

    private function resolveOpensslConfigPath(): ?string
    {
        $candidates = [
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf',
            dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'openssl.cnf',
            '/etc/ssl/openssl.cnf',
        ];

        foreach ($candidates as $path) {
            if (is_string($path) && is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    private function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }
}
