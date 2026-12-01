<?php

namespace App\Modules\Realtime\Services;

use App\Models\App;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class RealtimePublisherService
{
    /**
     * Determine whether the Realtime server is enabled and properly configured for internal publishing.
     */
    public function isServerConfigured(): bool
    {
        return (bool) config('zenbase.realtime.enabled', false)
            && trim((string) config('zenbase.realtime.secret', '')) !== ''
            && trim((string) config('zenbase.realtime.internal_url', '')) !== '';
    }

    /**
     * Publish a database mutation event (`record.created`, `record.updated`, `record.deleted`, `collection.deleted`).
     *
     * @param  array<string, mixed>|null  $record
     */
    public function publishDbEvent(
        App $app,
        string $event,
        string $collection,
        ?array $record = null,
        ?string $recordId = null,
    ): void {
        if (! $this->isServerConfigured()) {
            return;
        }

        $settings = $app->realtimeSettings();

        if (! $settings['enabled'] || ! $settings['allow_db_events']) {
            return;
        }

        $allowedCollections = $settings['allowed_collections'];

        if ($allowedCollections !== [] && ! in_array($collection, $allowedCollections, true)) {
            return;
        }

        $sanitizedRecord = $record !== null ? $this->stripBlobPayloads($record) : null;

        $body = [
            'kind' => 'db',
            'app_id' => $app->id,
            'event' => $event,
            'collection' => $collection,
            'record_id' => $recordId ?? (is_string($record['id'] ?? null) ? $record['id'] : null),
            'record' => $sanitizedRecord,
            'timestamp' => now()->toIso8601String(),
        ];

        $this->dispatchPublish($body, useDefer: true);
    }

    /**
     * Publish a server-originated broadcast event to a specific room (`broadcast:<channel>`).
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws InvalidArgumentException
     */
    public function publishBroadcast(
        App $app,
        string $channel,
        string $event,
        array $payload = [],
        ?string $senderId = null,
        bool $useDefer = false,
    ): bool {
        $cleanChannel = $this->normalizeBroadcastChannel($channel);
        $cleanEvent = $this->normalizeEventName($event);

        if (! $this->isServerConfigured()) {
            return false;
        }

        $settings = $app->realtimeSettings();

        if (! $settings['enabled'] || ! $settings['allow_broadcast']) {
            return false;
        }

        $sanitizedPayload = $this->stripBlobPayloads($payload);
        $encodedPayload = json_encode($sanitizedPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $maxBytes = $settings['max_payload_kb'] * 1024;

        if (strlen($encodedPayload) > $maxBytes) {
            throw new InvalidArgumentException(
                "Le payload Broadcast dépasse la limite configurée pour cette application ({$settings['max_payload_kb']} Ko).",
            );
        }

        $body = [
            'kind' => 'broadcast',
            'app_id' => $app->id,
            'channel' => $cleanChannel,
            'event' => $cleanEvent,
            'payload' => $sanitizedPayload,
            'sender' => [
                'connection_id' => 'server',
                'user_id' => $senderId,
            ],
            'timestamp' => now()->toIso8601String(),
        ];

        return $this->dispatchPublish($body, useDefer: $useDefer);
    }

    /**
     * Publish an internal broadcast event into an isolated platform/dashboard namespace
     * without requiring public Realtime to be enabled on a tenant app.
     *
     * @param  array<string, mixed>  $payload
     */
    public function publishScopedBroadcast(
        string $scopeId,
        string $channel,
        string $event,
        array $payload = [],
        bool $useDefer = true,
    ): bool {
        if (! $this->isServerConfigured()) {
            return false;
        }

        $cleanScope = trim($scopeId);
        if ($cleanScope === '') {
            return false;
        }

        $cleanChannel = $this->normalizeBroadcastChannel($channel);
        $cleanEvent = $this->normalizeEventName($event);

        $body = [
            'kind' => 'broadcast',
            'app_id' => $cleanScope,
            'channel' => $cleanChannel,
            'event' => $cleanEvent,
            'payload' => $payload,
            'sender' => [
                'connection_id' => 'zenbase-platform',
                'user_id' => null,
            ],
            'timestamp' => now()->toIso8601String(),
        ];

        return $this->dispatchPublish($body, useDefer: $useDefer);
    }

    /**
     * Query the Node.js Realtime server for live per-application connection and channel metrics.
     *
     * @return array{
     *     ws_connections: int,
     *     sse_connections: int,
     *     total_connections: int,
     *     channels_count: int,
     *     presence_members_count: int,
     *     uptime_seconds: int
     * }|null
     */
    public function fetchAppStats(App $app): ?array
    {
        if (! $this->isServerConfigured()) {
            return null;
        }

        $internalUrl = rtrim(trim((string) config('zenbase.realtime.internal_url', '')), '/');
        $secret = trim((string) config('zenbase.realtime.secret', ''));
        $timestamp = (string) now()->timestamp;
        $queryString = 'app_id='.rawurlencode($app->id);
        $signature = $this->signInternalPayload($secret, $timestamp, $queryString);

        try {
            $response = Http::timeout(1.0)
                ->acceptJson()
                ->withHeaders([
                    'X-Zenbase-Timestamp' => $timestamp,
                    'X-Zenbase-Signature' => "sha256={$signature}",
                ])
                ->get("{$internalUrl}/internal/stats?{$queryString}");

            if (! $response->successful()) {
                return null;
            }

            $json = $response->json();

            if (! is_array($json)) {
                return null;
            }

            $ws = (int) ($json['ws_connections'] ?? 0);
            $sse = (int) ($json['sse_connections'] ?? 0);

            return [
                'ws_connections' => $ws,
                'sse_connections' => $sse,
                'total_connections' => (int) ($json['total_connections'] ?? ($ws + $sse)),
                'channels_count' => (int) ($json['channels_count'] ?? 0),
                'presence_members_count' => (int) ($json['presence_members_count'] ?? 0),
                'uptime_seconds' => (int) ($json['uptime_seconds'] ?? 0),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Sign an internal request body or query string using HMAC-SHA256.
     */
    public function signInternalPayload(string $secret, string $timestamp, string $payload): string
    {
        return hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
    }

    /**
     * Strip raw Base64 binary data from Zenbase BLOB fields before broadcasting over Realtime.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function stripBlobPayloads(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                if (($value['__type'] ?? null) === 'blob' && array_key_exists('data', $value)) {
                    $result[$key] = [
                        '__type' => 'blob',
                        'mime_type' => is_string($value['mime_type'] ?? null) ? $value['mime_type'] : 'application/octet-stream',
                        'name' => is_string($value['name'] ?? null) ? $value['name'] : null,
                        'size' => is_int($value['size'] ?? null) ? $value['size'] : 0,
                        'omitted' => true,
                    ];
                } else {
                    $result[$key] = $this->stripBlobPayloads($value);
                }
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Dispatch the signed HTTP POST request to `/internal/publish`, optionally deferred after the HTTP response.
     *
     * @param  array<string, mixed>  $body
     */
    private function dispatchPublish(array $body, bool $useDefer): bool
    {
        $internalUrl = rtrim(trim((string) config('zenbase.realtime.internal_url', '')), '/');
        $secret = trim((string) config('zenbase.realtime.secret', ''));
        $timeoutSeconds = max(0.2, ((int) config('zenbase.realtime.publish_timeout_ms', 1500)) / 1000);

        $rawBody = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $send = function () use ($internalUrl, $secret, $timeoutSeconds, $rawBody): bool {
            $timestamp = (string) now()->timestamp;
            $signature = $this->signInternalPayload($secret, $timestamp, $rawBody);

            try {
                $response = Http::timeout($timeoutSeconds)
                    ->withHeaders([
                        'X-Zenbase-Timestamp' => $timestamp,
                        'X-Zenbase-Signature' => "sha256={$signature}",
                    ])
                    ->withBody($rawBody, 'application/json')
                    ->post("{$internalUrl}/internal/publish");

                if (! $response->successful()) {
                    Log::warning('Zenbase Realtime internal publish returned a non-2xx status.', [
                        'status' => $response->status(),
                        'endpoint' => "{$internalUrl}/internal/publish",
                    ]);

                    return false;
                }

                return true;
            } catch (Throwable $exception) {
                Log::warning('Zenbase Realtime internal publish failed.', [
                    'message' => $exception->getMessage(),
                    'endpoint' => "{$internalUrl}/internal/publish",
                ]);

                return false;
            }
        };

        if ($useDefer && ! app()->runningUnitTests()) {
            defer($send);

            return true;
        }

        return $send();
    }

    /**
     * Validate and normalize a broadcast room identifier (strips optional `broadcast:` prefix).
     */
    private function normalizeBroadcastChannel(string $channel): string
    {
        $trimmed = trim($channel);

        if (str_starts_with($trimmed, 'broadcast:')) {
            $trimmed = substr($trimmed, 10);
        }

        if ($trimmed === '' || preg_match('/^[a-zA-Z0-9_.:-]{1,64}$/', $trimmed) !== 1) {
            throw new InvalidArgumentException("Nom de canal Broadcast invalide : [{$channel}].");
        }

        return $trimmed;
    }

    /**
     * Validate a broadcast event name.
     */
    private function normalizeEventName(string $event): string
    {
        $trimmed = trim($event);

        if ($trimmed === '' || preg_match('/^[a-zA-Z0-9_.:-]{1,64}$/', $trimmed) !== 1) {
            throw new InvalidArgumentException("Nom d'événement Broadcast invalide : [{$event}].");
        }

        return $trimmed;
    }
}
