<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An address that campaigns must never email again: it bounced, or an admin blocked it. */
class EmailSuppression extends Model
{
    public const BOUNCED = 'bounced';
    public const BLOCKED = 'blocked';

    protected $fillable = ['email', 'reason', 'created_by'];

    public static function add(string $email, string $reason, ?int $adminId = null): void
    {
        static::query()->firstOrCreate(
            ['email' => mb_strtolower(trim($email))],
            ['reason' => $reason, 'created_by' => $adminId]
        );
    }
}
