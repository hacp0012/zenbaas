<?php

namespace App\Modules\Functions\Services;

use App\Models\App;
use App\Modules\Realtime\Services\RealtimePublisherService;
use RuntimeException;

class FunctionRealtimeService
{
    private int $broadcastsSent = 0;

    public function __construct(
        private App $app,
        private RealtimePublisherService $publisher,
        private int $maxBroadcastsPerInvocation = 10,
    ) {}

    /**
     * Broadcast an ephemeral Realtime event from inside a serverless PHP Web Function.
     *
     * @param  array<string, mixed>  $payload
     */
    public function broadcast(string $channel, string $event, array $payload = []): bool
    {
        if ($this->broadcastsSent >= $this->maxBroadcastsPerInvocation) {
            throw new RuntimeException(
                "Limite de diffusions Realtime par exécution atteinte ({$this->maxBroadcastsPerInvocation}).",
            );
        }

        $settings = $this->app->realtimeSettings();

        if (! $settings['enabled'] || ! $settings['allow_broadcast']) {
            return false;
        }

        $this->broadcastsSent++;

        return $this->publisher->publishBroadcast(
            app: $this->app,
            channel: $channel,
            event: $event,
            payload: $payload,
            senderId: 'function',
            useDefer: false,
        );
    }
}
