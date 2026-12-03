<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $code_hash
 * @property string $client_id
 * @property int $user_id
 * @property string $app_id
 * @property string $redirect_uri
 * @property string $code_challenge
 * @property string $code_challenge_method
 * @property string $scope
 * @property string|null $resource
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'code_hash',
    'client_id',
    'user_id',
    'app_id',
    'redirect_uri',
    'code_challenge',
    'code_challenge_method',
    'scope',
    'resource',
    'expires_at',
    'used_at',
])]
class McpOAuthCode extends Model
{
    use HasUuids;

    protected $table = 'mcp_oauth_codes';

    /**
     * Get the OAuth client that requested this code.
     *
     * @return BelongsTo<McpOAuthClient, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(McpOAuthClient::class, 'client_id');
    }

    /**
     * Get the Zenbase platform user who authorized this code.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the target Zenbase application authorized by this code.
     *
     * @return BelongsTo<App, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }
}
