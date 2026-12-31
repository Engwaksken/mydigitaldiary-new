<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Singleton row (id=1) with the Google Play links, release status and email sending limits. */
class EngagementSetting extends Model
{
    public const CLOSED_TESTING = 'closed_testing';
    public const PRODUCTION = 'production';

    protected $fillable = [
        'release_status', 'test_opt_in_url', 'public_store_url', 'support_email', 'sender_name', 'emails_per_minute', 'emails_per_day',
    ];

    protected $attributes = [
        'release_status' => self::CLOSED_TESTING,
        'emails_per_minute' => 10,
        'emails_per_day' => 200,
    ];

    protected $casts = ['emails_per_minute' => 'integer', 'emails_per_day' => 'integer'];

    public static function current(): self
    {
        return static::query()->find(1) ?? tap((new static)->forceFill(['id' => 1]))->save();
    }

    public function isPubliclyReleased(): bool
    {
        return $this->release_status === self::PRODUCTION && filled($this->public_store_url);
    }
}
