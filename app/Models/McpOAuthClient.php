<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $name
 * @property array<int, string> $redirect_uris
 * @property string|null $client_uri
 * @property string|null $logo_uri
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'redirect_uris', 'client_uri', 'logo_uri', 'last_used_at'])]
class McpOAuthClient extends Model
{
    use HasUuids;

    protected $table = 'mcp_oauth_clients';

    /**
     * Get the authorization codes issued to this client.
     *
     * @return HasMany<McpOAuthCode, $this>
     */
    public function codes(): HasMany
    {
        return $this->hasMany(McpOAuthCode::class, 'client_id');
    }

    /**
     * Get the access/refresh token sessions issued to this client.
     *
     * @return HasMany<McpOAuthToken, $this>
     */
    public function tokens(): HasMany
    {
        return $this->hasMany(McpOAuthToken::class, 'client_id');
    }

    /**
     * Determine whether the given redirect URI is registered for this client (exact string match per RFC 6749/OAuth 2.1).
     */
    public function hasRedirectUri(string $redirectUri): bool
    {
        return in_array($redirectUri, $this->redirect_uris, true);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
            'last_used_at' => 'datetime',
        ];
    }
}
