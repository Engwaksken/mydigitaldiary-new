<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\SubscriptionWinBackNotification;
use App\Services\FcmService;
use App\Services\OrganizationAccessService;
use App\Services\UserUsageSummary;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operator-run win-back campaign: give each lapsed user a one-time free
 * window with every feature on, and tell them by email, in-app and push.
 *
 * Each user gets the offer at most once ever (the notification row is
 * the record). Not scheduled: run it when you decide to, ideally with
 * --dry-run first. At the end of the window the normal expiry job
 * moves them back to the free plan.
 */
final class SendWinBackOffer extends Command
{
    protected $signature = 'subscriptions:win-back
                            {--days=7 : Free days of full access to grant}
                            {--limit=0 : Most users to include in this run (0 = all)}
                            {--dry-run : Report who would get the offer without changing anything}';

    protected $description = 'Give lapsed users a one-time free window of full access and notify them.';

    public function handle(OrganizationAccessService $organizations, UserUsageSummary $usage, FcmService $fcm): int
    {
        $days = max(1, (int) $this->option('days'));
        $limit = max(0, (int) $this->option('limit'));
        $dryRun = (bool) $this->option('dry-run');

        $query = User::query()
            ->where('role', '!=', 'admin')
            ->whereNull('suspended_at')
            ->whereRaw("LOWER(TRIM(COALESCE(subscription_status, ''))) IN ('expired', 'inactive', 'cancelled', 'canceled', 'trial', 'trialing')")
            ->orderBy('id');

        $eligible = [];

        foreach ($query->cursor() as $user) {
            if ($user->hasActiveAccess() || $organizations->isManagedMember($user) || $this->alreadyOffered($user)) {
                continue;
            }

            $eligible[] = $user;

            if ($limit > 0 && count($eligible) >= $limit) {
                break;
            }
        }

        if ($dryRun) {
            $this->info('Would give '.count($eligible)." lapsed user(s) {$days} free day(s) of full access.");

            return self::SUCCESS;
        }

        foreach ($eligible as $user) {
            // Reuse the trial state: every gate, banner and reminder already
            // understands it, and subscriptions:expire ends it on time.
            $user->forceFill([
                'subscription_status' => 'trial',
                'trial_ends_at' => now()->addDays($days),
            ])->save();

            try {
                $user->notify(new SubscriptionWinBackNotification($days, $usage->sentence($user)));
            } catch (\Throwable $e) {
                // The in-app message is already saved; a mail failure must
                // not stop the rest of the campaign.
                report($e);
            }

            try {
                $fcm->sendToUser(
                    $user,
                    'Everything is unlocked for '.$days.' days',
                    'Your diary is just as you left it. Plan tomorrow and set a reminder.',
                    ['type' => 'subscription_win_back', 'route' => 'dashboard']
                );
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $this->info('Gave '.count($eligible)." lapsed user(s) {$days} free day(s) of full access.");

        return self::SUCCESS;
    }

    private function alreadyOffered(User $user): bool
    {
        return Schema::hasTable('notifications')
            && DB::table('notifications')
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $user->id)
                ->where('type', SubscriptionWinBackNotification::class)
                ->exists();
    }
}
