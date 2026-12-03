<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $client_id
 * @property int $user_id
 * @property string $app_id
 * @property string $access_token_hash
 * @property string|null $refresh_token_hash
 * @property string $scope
 * @property string|null $resource
 * @property Carbon $access_expires_at
 * @property Carbon|null $refresh_expires_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'client_id',
    'user_id',
    'app_id',
    'access_token_hash',
    'refresh_token_hash',
    'scope',
    'resource',
    'access_expires_at',
    'refresh_expires_at',
    'last_used_at',
    'revoked_at',
])]
class McpOAuthToken extends Model
{
    use HasUuids;

    protected $table = 'mcp_oauth_tokens';

    /**
     * Get the OAuth client owning this token session.
     *
     * @return BelongsTo<McpOAuthClient, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(McpOAuthClient::class, 'client_id');
    }

    /**
     * Get the Zenbase user who authorized this token session.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the Zenbase application bound to this token session.
     *
     * @return BelongsTo<App, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /**
     * Determine whether this session has been revoked.
     */
    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Determine whether the access token is currently valid.
     */
    public function isAccessActive(): bool
    {
        return ! $this->isRevoked() && $this->access_expires_at->isFuture();
    }

    /**
     * Determine whether the refresh token can still rotate this session.
     */
    public function isRefreshActive(): bool
    {
        return ! $this->isRevoked()
            && $this->refresh_token_hash !== null
            && $this->refresh_expires_at !== null
            && $this->refresh_expires_at->isFuture();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_expires_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
