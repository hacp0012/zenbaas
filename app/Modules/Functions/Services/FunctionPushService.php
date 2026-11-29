<?php

namespace App\Modules\Functions\Services;

use App\Models\App;
use App\Modules\Push\Services\PushService;
use RuntimeException;

class FunctionPushService
{
    private int $sendsCount = 0;

    public function __construct(
        private App $app,
        private PushService $pushService,
        private int $maxSendsPerInvocation = 10,
    ) {}

    /**
     * Send a push notification using the full FCM-like options array.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function send(array $options): array
    {
        if ($this->sendsCount >= $this->maxSendsPerInvocation) {
            throw new RuntimeException(
                "Limite d'envois Push par exécution atteinte ({$this->maxSendsPerInvocation}).",
            );
        }

        if (! $this->app->pushSettings()['enabled']) {
            return [
                'sent' => false,
                'targeted' => 0,
                'error' => 'Zenbase Push est désactivé pour cette application.',
            ];
        }

        $this->sendsCount++;

        return $this->pushService->send($this->app, $options);
    }

    /**
     * Send a notification to a specific device token (`zb_push_...`).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function sendToToken(string $token, string $title, string $body, array $data = []): array
    {
        return $this->send([
            'to' => ['token' => $token],
            'notification' => ['title' => $title, 'body' => $body],
            'data' => $data,
        ]);
    }

    /**
     * Send a notification to all devices subscribed to a topic.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function sendToTopic(string $topic, string $title, string $body, array $data = []): array
    {
        return $this->send([
            'to' => ['topic' => $topic],
            'notification' => ['title' => $title, 'body' => $body],
            'data' => $data,
        ]);
    }

    /**
     * Send a notification to all devices linked to a specific tenant user ID.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function sendToUser(string $userId, string $title, string $body, array $data = []): array
    {
        return $this->send([
            'to' => ['user_id' => $userId],
            'notification' => ['title' => $title, 'body' => $body],
            'data' => $data,
        ]);
    }
}
