<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** That one user used the web or the app on one day. Never what they did. */
class UserActivityDay extends Model
{
    public const WEB = 'web';
    public const APP = 'app';

    /** Rows older than this are deleted by the daily clean-up. */
    public const KEEP_DAYS = 400;

    public $timestamps = false;

    protected $fillable = ['user_id', 'day', 'channel', 'platform', 'app_version', 'first_seen_at', 'last_seen_at'];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** "Android 1.4.0", "Windows", or null when nothing is known. */
    public static function deviceLabel(?string $platform, ?string $version): ?string
    {
        $names = ['android' => 'Android', 'ios' => 'iPhone/iPad', 'windows' => 'Windows', 'mac' => 'Mac', 'linux' => 'Linux'];

        return trim(($names[$platform] ?? '').' '.($version ?? '')) ?: null;
    }
}
