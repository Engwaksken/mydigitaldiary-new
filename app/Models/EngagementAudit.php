<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Who exported, approved, paused or changed what. Holds counts, never lists of email addresses. */
class EngagementAudit extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'action', 'details'];

    protected $casts = ['details' => 'array'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function log(string $action, array $details = []): void
    {
        static::create(['user_id' => auth()->id(), 'action' => $action, 'details' => $details]);
    }
}
