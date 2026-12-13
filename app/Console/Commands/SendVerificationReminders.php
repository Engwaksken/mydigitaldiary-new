<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\EmailVerificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Follow up with people who signed up but never confirmed their email:
 * a fresh verification link 1, 3 and 7 days after sign-up, then stop.
 * Scheduled daily; the cache guard keeps a second run that day quiet.
 */
final class SendVerificationReminders extends Command
{
    public const REMINDER_DAYS = [1, 3, 7];

    protected $signature = 'verification:send-reminders';

    protected $description = 'Resend the verification link to unverified users 1, 3 and 7 days after sign-up.';

    public function handle(EmailVerificationService $verification): int
    {
        $sent = 0;

        foreach (self::REMINDER_DAYS as $days) {
            $day = now()->subDays($days);

            User::query()
                ->whereNull('email_verified_at')
                ->whereNull('suspended_at')
                ->where('role', '!=', 'admin')
                ->whereBetween('created_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
                ->orderBy('id')
                ->each(function (User $user) use ($days, $verification, &$sent): void {
                    $key = "verification-reminder:{$user->id}:{$days}";

                    if (Cache::has($key)) {
                        return;
                    }

                    if ($verification->resend($user)) {
                        Cache::put($key, true, now()->addDays(10));
                        $sent++;
                    }
                });
        }

        $this->info("{$sent} verification reminder(s) sent.");

        return self::SUCCESS;
    }
}
