<?php

namespace App\Modules\Database\Rules;

use App\Modules\Auth\Models\TenantUser;

class RuleContext
{
    /**
     * @param  array{id: string, email: string, name: string|null, auth_method: string, is_blocked: bool}|null  $auth
     * @param  array<string, mixed>|null  $doc
     * @param  array<string, mixed>|null  $input
     * @param  array<int, string>  $changed
     */
    public function __construct(
        public readonly ?array $auth = null,
        public readonly ?array $doc = null,
        public readonly ?array $input = null,
        public readonly array $changed = [],
    ) {}

    /**
     * Build a RuleContext from an optional TenantUser model and normalized document/input payloads.
     *
     * @param  array<string, mixed>|null  $doc
     * @param  array<string, mixed>|null  $input
     * @param  array<int, string>  $changed
     */
    public static function make(
        ?TenantUser $user = null,
        ?array $doc = null,
        ?array $input = null,
        array $changed = [],
    ): self {
        $auth = $user instanceof TenantUser ? [
            'id' => (string) $user->id,
            'email' => (string) $user->email,
            'name' => $user->name !== null ? (string) $user->name : null,
            'auth_method' => (string) $user->auth_method,
            'is_blocked' => (bool) $user->is_blocked,
        ] : null;

        return new self(
            auth: $auth,
            doc: $doc !== null ? self::flattenRecord($doc) : null,
            input: $input,
            changed: array_values(array_unique(array_map('strval', $changed))),
        );
    }

    /**
     * Flatten a formatted Zenbase record (`{id, collection, created_at, updated_at, data: {...}}`)
     * so rules can address fields naturally as `doc.user_id`, `doc.id`, `doc.status`, etc.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public static function flattenRecord(array $record): array
    {
        $payload = is_array($record['data'] ?? null) ? $record['data'] : $record;
        $flattened = $payload;

        foreach (['id', 'collection', 'created_at', 'updated_at'] as $metaKey) {
            if (array_key_exists($metaKey, $record)) {
                $flattened[$metaKey] = $record[$metaKey];
            }
        }

        return $flattened;
    }

    /**
     * Resolve a root + nested dot path from the active rule context.
     *
     * @param  array<int, string>  $segments
     */
    public function resolvePath(string $root, array $segments): mixed
    {
        $current = match ($root) {
            'auth' => $this->auth,
            'doc' => $this->doc,
            'input' => $this->input,
            'changed' => $this->changed,
            default => null,
        };

        foreach ($segments as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return null;
            }

            $current = $current[$segment];
        }

        return $current;
    }
}
