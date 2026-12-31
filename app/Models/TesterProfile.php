<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A user who agreed to join the Google Play closed test, with the Google
 * account email they confirmed. Joining is only ever self-reported here;
 * Play Console is the authority on who actually opted in.
 */
class TesterProfile extends Model
{
    /** Change this when the consent wording on the interest page changes. */
    public const CONSENT_VERSION = '2026-12-31.2';

    public const STATUSES = [
        'confirmed' => 'Confirmed, not exported',
        'exported' => 'Exported, not on Play list',
        'listed' => 'On Play Console list',
        'joined' => 'Says they joined',
        'withdrawn' => 'Withdrawn',
    ];

    protected $fillable = [
        'user_id', 'google_email', 'confirmed_at', 'consent_at', 'consent_version', 'consent_source',
        'exported_at', 'added_to_play_at', 'self_reported_joined_at', 'withdrawn_at',
    ];

    protected $casts = [
        'confirmed_at' => 'datetime',
        'consent_at' => 'datetime',
        'exported_at' => 'datetime',
        'added_to_play_at' => 'datetime',
        'self_reported_joined_at' => 'datetime',
        'withdrawn_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function status(): string
    {
        return match (true) {
            $this->withdrawn_at !== null => 'withdrawn',
            $this->self_reported_joined_at !== null => 'joined',
            $this->added_to_play_at !== null => 'listed',
            $this->exported_at !== null => 'exported',
            default => 'confirmed',
        };
    }

    /** @param array<string, string> $labels */
    public function statusLabel(array $labels = self::STATUSES): string
    {
        return $labels[$this->status()];
    }

    /** With a Google Group nobody waits to be exported or listed. */
    public static function labels(bool $usesGroup): array
    {
        return $usesGroup ? [
            'confirmed' => 'Can join through the group',
            'exported' => 'Can join through the group (exported)',
            'listed' => 'Can join through the group (on old list)',
        ] + self::STATUSES : self::STATUSES;
    }

    public function scopeWithStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            'withdrawn' => $query->whereNotNull('withdrawn_at'),
            'joined' => $query->whereNull('withdrawn_at')->whereNotNull('self_reported_joined_at'),
            'listed' => $query->whereNull('withdrawn_at')->whereNull('self_reported_joined_at')->whereNotNull('added_to_play_at'),
            'exported' => $query->whereNull('withdrawn_at')->whereNull('self_reported_joined_at')->whereNull('added_to_play_at')->whereNotNull('exported_at'),
            'confirmed' => $query->whereNull('withdrawn_at')->whereNull('self_reported_joined_at')->whereNull('added_to_play_at')->whereNull('exported_at'),
            default => $query,
        };
    }
}
