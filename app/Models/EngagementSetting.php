<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Singleton row (id=1) with the Google Play links, release status and email sending limits. */
class EngagementSetting extends Model
{
    public const CLOSED_TESTING = 'closed_testing';
    public const PRODUCTION = 'production';

    /** Testers get access from an uploaded email list, or by joining a Google Group. */
    public const EMAIL_LIST = 'email_list';
    public const GOOGLE_GROUP = 'google_group';

    protected $fillable = [
        'release_status', 'tester_access', 'google_group_url', 'test_opt_in_url', 'public_store_url', 'support_email', 'sender_name', 'emails_per_minute', 'emails_per_day',
    ];

    protected $attributes = [
        'release_status' => self::CLOSED_TESTING,
        'tester_access' => self::EMAIL_LIST,
        'emails_per_minute' => 10,
        'emails_per_day' => 200,
    ];

    protected $casts = ['emails_per_minute' => 'integer', 'emails_per_day' => 'integer'];

    public static function current(): self
    {
        return static::query()->find(1) ?? tap((new static)->forceFill(['id' => 1]))->save();
    }

    public function usesGoogleGroup(): bool
    {
        return $this->tester_access === self::GOOGLE_GROUP && filled($this->google_group_url);
    }

    public function isPubliclyReleased(): bool
    {
        return $this->release_status === self::PRODUCTION && filled($this->public_store_url);
    }
}
