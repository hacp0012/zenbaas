<?php

namespace App\Models;

use Database\Factories\SupportMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string|null $app_id
 * @property string $category
 * @property string $priority
 * @property string $status
 * @property string $subject
 * @property string $body
 * @property bool $sent_via_email
 * @property string|null $email_recipient
 * @property Carbon|null $admin_read_at
 * @property Carbon|null $client_read_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'user_id',
    'app_id',
    'category',
    'priority',
    'status',
    'subject',
    'body',
    'sent_via_email',
    'email_recipient',
    'admin_read_at',
    'client_read_at',
])]
class SupportMessage extends Model
{
    /** @use HasFactory<SupportMessageFactory> */
    use HasFactory;

    public const CATEGORY_FEATURE_REQUEST = 'feature_request';

    public const CATEGORY_BUG_REPORT = 'bug_report';

    public const CATEGORY_SUPPORT = 'support';

    public const CATEGORY_QUOTA = 'quota';

    public const CATEGORY_OTHER = 'other';

    /** @var array<int, string> */
    public const CATEGORIES = [
        self::CATEGORY_FEATURE_REQUEST,
        self::CATEGORY_BUG_REPORT,
        self::CATEGORY_SUPPORT,
        self::CATEGORY_QUOTA,
        self::CATEGORY_OTHER,
    ];

    public const PRIORITY_LOW = 'low';

    public const PRIORITY_NORMAL = 'normal';

    public const PRIORITY_HIGH = 'high';

    /** @var array<int, string> */
    public const PRIORITIES = [
        self::PRIORITY_LOW,
        self::PRIORITY_NORMAL,
        self::PRIORITY_HIGH,
    ];

    public const STATUS_OPEN = 'open';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_CLOSED = 'closed';

    /** @var array<int, string> */
    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_IN_PROGRESS,
        self::STATUS_RESOLVED,
        self::STATUS_CLOSED,
    ];

    /**
     * Get the client user who created this support message.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the optional application associated with this support message.
     *
     * @return BelongsTo<App, $this>
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /**
     * Get the replies attached to this support conversation.
     *
     * @return HasMany<SupportMessageReply, $this>
     */
    public function replies(): HasMany
    {
        return $this->hasMany(SupportMessageReply::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Human-readable French label for a support message category.
     */
    public static function categoryLabel(string $category): string
    {
        return match ($category) {
            self::CATEGORY_FEATURE_REQUEST => 'Demande de fonctionnalité',
            self::CATEGORY_BUG_REPORT => 'Rapport de bug',
            self::CATEGORY_QUOTA => 'Demande de quota / compte',
            self::CATEGORY_OTHER => 'Autre suggestion',
            default => 'Support technique',
        };
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_via_email' => 'boolean',
            'admin_read_at' => 'datetime',
            'client_read_at' => 'datetime',
        ];
    }
}
