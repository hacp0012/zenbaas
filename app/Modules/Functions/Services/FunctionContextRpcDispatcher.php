<?php

namespace App\Modules\Functions\Services;

use App\Modules\Database\Engines\CollectionQueryBuilder;
use InvalidArgumentException;
use Throwable;

class FunctionContextRpcDispatcher
{
    /**
     * Execute a batch of RPC calls emitted by a JavaScript Web Function against the in-memory tenant context.
     *
     * @param  array<int, array<string, mixed>>  $calls
     * @return array<int, array{call_id: string, ok: bool, data?: mixed, error?: string}>
     */
    public function dispatchBatch(ZenbaseFunctionContext $context, array $calls): array
    {
        $results = [];

        foreach ($calls as $call) {
            $callId = is_string($call['call_id'] ?? null) ? $call['call_id'] : '';
            $service = is_string($call['service'] ?? null) ? $call['service'] : '';
            $method = is_string($call['method'] ?? null) ? $call['method'] : '';
            $args = is_array($call['args'] ?? null) ? $call['args'] : [];

            try {
                $data = $this->dispatchSingle($context, $service, $method, $args);
                $results[] = [
                    'call_id' => $callId,
                    'ok' => true,
                    'data' => $data,
                ];
            } catch (Throwable $e) {
                $results[] = [
                    'call_id' => $callId,
                    'ok' => false,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * Dispatch a single RPC call onto the corresponding context service.
     *
     * @param  array<string, mixed>  $args
     */
    private function dispatchSingle(
        ZenbaseFunctionContext $context,
        string $service,
        string $method,
        array $args,
    ): mixed {
        return match ($service) {
            'auth' => $this->dispatchAuth($context, $method, $args),
            'database' => $this->dispatchDatabase($context, $method, $args),
            'storage' => $this->dispatchStorage($context, $method, $args),
            'mail' => $this->dispatchMail($context, $method, $args),
            'http' => $this->dispatchHttp($context, $method, $args),
            'realtime' => $this->dispatchRealtime($context, $method, $args),
            'push' => $this->dispatchPush($context, $method, $args),
            default => throw new InvalidArgumentException("Service RPC non autorisé : [{$service}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function dispatchAuth(ZenbaseFunctionContext $context, string $method, array $args): array
    {
        return match ($method) {
            'forgotPassword' => $context->auth->forgotPassword(
                $this->requireString($args, 'email'),
                is_string($args['redirect_url'] ?? null) ? $args['redirect_url'] : null,
            ),
            'generatePasswordReset' => $context->auth->generatePasswordReset(
                $this->requireString($args, 'email'),
                is_string($args['redirect_url'] ?? null) ? $args['redirect_url'] : null,
            ),
            'verifyPasswordReset' => $context->auth->verifyPasswordReset([
                'email' => is_string($args['email'] ?? null) ? $args['email'] : null,
                'code' => isset($args['code']) && is_scalar($args['code']) ? (string) $args['code'] : null,
                'token' => is_string($args['token'] ?? null) ? $args['token'] : null,
            ]),
            'resetPassword' => $context->auth->resetPassword([
                'email' => is_string($args['email'] ?? null) ? $args['email'] : null,
                'code' => isset($args['code']) && is_scalar($args['code']) ? (string) $args['code'] : null,
                'token' => is_string($args['token'] ?? null) ? $args['token'] : null,
                'new_password' => is_string($args['new_password'] ?? null) ? $args['new_password'] : '',
                'sign_in' => array_key_exists('sign_in', $args) ? (bool) $args['sign_in'] : true,
            ]),
            default => throw new InvalidArgumentException("Méthode auth RPC inconnue : [{$method}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function dispatchDatabase(ZenbaseFunctionContext $context, string $method, array $args): mixed
    {
        if ($method === 'listCollections') {
            return $context->database->listCollections();
        }

        $collection = $this->requireString($args, 'collection');
        $builder = $context->database->collection($collection);

        return match ($method) {
            'query' => $this->executeDatabaseQuery($builder, $args),
            'find' => $builder->find($this->requireString($args, 'id')),
            'create' => $builder->create($this->requireArray($args, 'data')),
            'update' => $builder->update($this->requireString($args, 'id'), $this->requireArray($args, 'data')),
            'delete' => $builder->delete($this->requireString($args, 'id')),
            default => throw new InvalidArgumentException("Méthode database RPC inconnue : [{$method}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<int, array<string, mixed>>
     */
    private function executeDatabaseQuery(
        CollectionQueryBuilder $builder,
        array $args,
    ): array {
        $filters = is_array($args['filters'] ?? null) ? $args['filters'] : [];
        foreach ($filters as $filter) {
            if (! is_array($filter) || ! is_string($filter['field'] ?? null)) {
                continue;
            }
            $operator = is_string($filter['operator'] ?? null) ? $filter['operator'] : '==';
            $builder->where($filter['field'], $operator, $filter['value'] ?? null);
        }

        if (is_string($args['order_by'] ?? null) && $args['order_by'] !== '') {
            $direction = is_string($args['order_direction'] ?? null) ? $args['order_direction'] : 'asc';
            $builder->orderBy($args['order_by'], $direction);
        }

        if (isset($args['limit']) && is_numeric($args['limit'])) {
            $builder->limit((int) $args['limit']);
        }

        if (isset($args['offset']) && is_numeric($args['offset'])) {
            $builder->offset((int) $args['offset']);
        }

        return $builder->get();
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function dispatchStorage(ZenbaseFunctionContext $context, string $method, array $args): mixed
    {
        return match ($method) {
            'upload', 'put' => $context->storage->upload(
                $this->requireString($args, 'path'),
                isset($args['contents']) && is_scalar($args['contents']) ? (string) $args['contents'] : '',
                is_string($args['mime_type'] ?? null) && $args['mime_type'] !== '' ? $args['mime_type'] : 'text/plain',
            ),
            'list' => $context->storage->list(
                is_string($args['folder'] ?? null) ? $args['folder'] : null,
            ),
            'delete' => $context->storage->delete(
                $this->requireString($args, 'file_id_or_path'),
            ),
            'getImageUrl' => $context->storage->getImageUrl(
                $this->requireString($args, 'file_id_or_path'),
                is_array($args['options'] ?? null) ? $args['options'] : [],
            ),
            default => throw new InvalidArgumentException("Méthode storage RPC inconnue : [{$method}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function dispatchMail(ZenbaseFunctionContext $context, string $method, array $args): array
    {
        /** @var array{to?: string|array<int, string>, cc?: string|array<int, string>|null, bcc?: string|array<int, string>|null, subject?: string, html?: string|null, text?: string|null, reply_to?: string|null, from_name?: string|null} $options */
        $options = $this->requireArray($args, 'options');

        return match ($method) {
            'send' => $context->mail->send($options),
            'queue' => $context->mail->queue($options),
            default => throw new InvalidArgumentException("Méthode mail RPC inconnue : [{$method}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{status: int, ok: bool, body: string, json: mixed, headers: array<string, array<int, string>>}
     */
    private function dispatchHttp(ZenbaseFunctionContext $context, string $method, array $args): array
    {
        if ($method !== 'request') {
            throw new InvalidArgumentException("Méthode http RPC inconnue : [{$method}].");
        }

        $httpMethod = $this->requireString($args, 'method');
        $url = $this->requireString($args, 'url');

        $client = $context->http;

        if (is_array($args['headers'] ?? null) && $args['headers'] !== []) {
            /** @var array<string, string|int|float> $headers */
            $headers = [];
            foreach ($args['headers'] as $key => $val) {
                if (is_string($key) && (is_string($val) || is_int($val) || is_float($val))) {
                    $headers[$key] = $val;
                }
            }
            if ($headers !== []) {
                $client = $client->withHeaders($headers);
            }
        }

        if (isset($args['timeout']) && is_numeric($args['timeout'])) {
            $client = $client->timeout((int) $args['timeout']);
        }

        $options = [];
        if (is_array($args['query'] ?? null) && $args['query'] !== []) {
            $options['query'] = $args['query'];
        }
        if (is_array($args['json'] ?? null)) {
            $options['json'] = $args['json'];
        } elseif (is_string($args['body'] ?? null)) {
            $options['body'] = $args['body'];
        }

        return $client->request($httpMethod, $url, $options);
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function dispatchRealtime(ZenbaseFunctionContext $context, string $method, array $args): bool
    {
        if ($method !== 'broadcast') {
            throw new InvalidArgumentException("Méthode realtime RPC inconnue : [{$method}].");
        }

        $channel = $this->requireString($args, 'channel');
        $event = $this->requireString($args, 'event');
        $payload = is_array($args['payload'] ?? null) ? $args['payload'] : [];

        return $context->realtime->broadcast($channel, $event, $payload);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function dispatchPush(ZenbaseFunctionContext $context, string $method, array $args): array
    {
        return match ($method) {
            'send' => $context->push->send($this->requireArray($args, 'options')),
            'sendToToken' => $context->push->sendToToken(
                $this->requireString($args, 'token'),
                $this->requireString($args, 'title'),
                $this->requireString($args, 'body'),
                is_array($args['data'] ?? null) ? $args['data'] : [],
            ),
            'sendToTopic' => $context->push->sendToTopic(
                $this->requireString($args, 'topic'),
                $this->requireString($args, 'title'),
                $this->requireString($args, 'body'),
                is_array($args['data'] ?? null) ? $args['data'] : [],
            ),
            'sendToUser' => $context->push->sendToUser(
                $this->requireString($args, 'user_id'),
                $this->requireString($args, 'title'),
                $this->requireString($args, 'body'),
                is_array($args['data'] ?? null) ? $args['data'] : [],
            ),
            default => throw new InvalidArgumentException("Méthode push RPC inconnue : [{$method}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $args
     */
    private function requireString(array $args, string $key): string
    {
        $value = $args[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("Paramètre RPC [{$key}] manquant ou invalide.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function requireArray(array $args, string $key): array
    {
        $value = $args[$key] ?? null;

        if (! is_array($value)) {
            throw new InvalidArgumentException("Paramètre RPC [{$key}] doit être un objet JSON.");
        }

        return $value;
    }
}
