<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Reminder extends Model
{
    use HasFactory;

    /**
     * `module` of a reminder that is one of several times a day, such as
     * medicine. The phone rings for these itself, exactly on time.
     */
    public const SEVERAL_TIMES_MODULE = 'daily_times';

    protected $fillable = [
        'user_id', 'title', 'module', 'message', 'frequency', 'interval_minutes',
        'next_run_at', 'channel', 'is_active', 'alarm_enabled',
        'source_type', 'source_id', 'source_signature', 'is_archived', 'completed_at',];

    protected $casts = [
        'next_run_at' => 'datetime',
        'completed_at' => 'datetime',
        'is_active' => 'boolean',
        'alarm_enabled' => 'boolean',
        'interval_minutes' => 'integer',
    ];

    protected static function booted(): void
    {
        // A reminder given a new time is open again.
        static::saving(function (Reminder $reminder): void {
            if ($reminder->completed_at && $reminder->isDirty('next_run_at') && ! $reminder->isDirty('completed_at')) {
                $reminder->completed_at = null;
            }
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function items()
    {
        return $this->hasMany(ReminderItem::class);
    }

    /**
     * Push this reminder's next_run_at forward based on its frequency.
     * Sets is_active=false for a one-off reminder once it has fired.
     *
     * NOTE: for 'every_n_minutes'/'hourly' reminders to actually fire on
     * time, routes/console.php must run `reminders:send` frequently
     * (everyMinute(), not hourly()) - see the comment there. This method
     * only decides what the NEXT run time should be; how often the
     * scheduler checks for due reminders is a separate setting.
     */
    public function scheduleNext(): void
    {
        // One-off reminders are finished after their occurrence is processed.
        if ($this->frequency === 'once') {
            $this->is_active = false;
            $this->save();
            return;
        }

        $next = $this->next_run_at?->copy() ?? now();
        $now = now();
        $guard = 0;

        // Advance past every missed occurrence in one pass. This prevents a
        // reminder that was overdue while cron/server was unavailable from
        // firing once per minute until it eventually catches up.
        do {
            switch ($this->frequency) {
                case 'every_n_minutes':
                    $next->addMinutes(max(1, $this->interval_minutes ?: 15));
                    break;
                case 'hourly':
                    $next->addHour();
                    break;
                case 'daily':
                    $next->addDay();
                    break;
                case 'weekly':
                    $next->addWeek();
                    break;
                case 'monthly':
                    $next->addMonthNoOverflow();
                    break;
                case 'annually':
                    $next->addYearNoOverflow();
                    break;
                default:
                    $this->is_active = false;
                    $this->save();
                    return;
            }
            $guard++;
        } while ($next->lte($now) && $guard < 100000);

        $this->next_run_at = $next;
        $this->save();
    }
}
