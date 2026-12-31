<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One person in one campaign. "Sent" means the mail server accepted the
 * message; whether it was delivered is not known, so it is never claimed.
 */
class EmailCampaignRecipient extends Model
{
    public const PENDING = 'pending';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const BOUNCED = 'bounced';
    public const SKIPPED = 'skipped';
    public const UNKNOWN = 'unknown';

    public const LABELS = [
        self::PENDING => 'Waiting',
        self::SENDING => 'Sending',
        self::SENT => 'Sent',
        self::FAILED => 'Failed',
        self::BOUNCED => 'Bounced',
        self::SKIPPED => 'Skipped',
        self::UNKNOWN => 'Unknown',
    ];

    /** The person has, or may have, received the email. */
    public const RECEIVED = [self::PENDING, self::SENDING, self::SENT, self::UNKNOWN];

    protected $fillable = ['email_campaign_id', 'user_id', 'email', 'status', 'reason', 'attempts', 'next_attempt_at', 'sent_at'];

    protected $casts = ['attempts' => 'integer', 'next_attempt_at' => 'datetime', 'sent_at' => 'datetime'];

    public function campaign()
    {
        return $this->belongsTo(EmailCampaign::class, 'email_campaign_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
