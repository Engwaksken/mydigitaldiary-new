<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailCampaign extends Model
{
    public const RECRUITMENT = 'recruitment';
    public const TEST_INVITE = 'test_invite';
    public const REMINDER = 'reminder';
    public const RELEASE_UPDATE = 'release_update';
    public const PUBLIC_LAUNCH = 'public_launch';

    /** Types a person should get once, unless the admin chooses to include past recipients. */
    public const ONCE_ONLY = [self::RECRUITMENT, self::TEST_INVITE, self::PUBLIC_LAUNCH];

    /** Types only for confirmed testers who can already open the test. */
    public const TESTERS_ONLY = [self::TEST_INVITE, self::REMINDER];

    public const DRAFT = 'draft';
    public const SCHEDULED = 'scheduled';
    public const SENDING = 'sending';
    public const PAUSED = 'paused';
    public const SENT = 'sent';
    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'type', 'subject', 'body', 'recipient_ids', 'audience_label', 'max_recipients', 'include_past_recipients',
        'status', 'last_error', 'created_by', 'approved_by', 'test_sent_at', 'approved_at', 'scheduled_at', 'finished_at',
    ];

    protected $attributes = ['status' => self::DRAFT, 'include_past_recipients' => false];

    protected $casts = [
        'recipient_ids' => 'array',
        'max_recipients' => 'integer',
        'include_past_recipients' => 'boolean',
        'test_sent_at' => 'datetime',
        'approved_at' => 'datetime',
        'scheduled_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /** @return array<string, array{label:string,description:string,icon:string,subject:string,body:string}> */
    public static function types(): array
    {
        return (array) config('campaigns.types', []);
    }

    /** Starting text for new campaigns, worded for how testers currently get access. */
    public static function templates(): array
    {
        return EngagementSetting::current()->usesGoogleGroup()
            ? array_replace_recursive(self::types(), (array) config('campaigns.google_group_types', []))
            : self::types();
    }

    public function recipients()
    {
        return $this->hasMany(EmailCampaignRecipient::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function typeLabel(): string
    {
        return self::types()[$this->type]['label'] ?? $this->type;
    }

    /** Moves the campaign on only if it is still in one of these states; false if something else got there first. */
    public function transition(array $from, string $to, array $extra = []): bool
    {
        $moved = static::query()->whereKey($this->id)->whereIn('status', $from)
            ->update(['status' => $to, 'updated_at' => now()] + $extra) === 1;
        $this->refresh();

        return $moved;
    }
}
