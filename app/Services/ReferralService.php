<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Notifications\ReferralRewardNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * "Invite a friend: when they subscribe, you both get a free month."
 *
 * Builds on the Growth feature's user_referrals table: a user's shareable
 * code is the row GrowthStrategyService::referralLink() keeps open. Each
 * sign-up through that code gets its own row (referred_user_id set), and
 * converted_at marks that the reward was paid out, once, the first time
 * the invited user became a paying subscriber.
 */
final class ReferralService
{
    public const REWARD_DAYS = 30;

    public function __construct(
        private readonly GrowthStrategyService $growth
    ) {}

    public function available(): bool
    {
        return Schema::hasTable('user_referrals');
    }

    /** @return array{code: string, url: string, share_text: string}|null */
    public function linkFor(User $user, string $channel = 'subscription'): ?array
    {
        return $this->available() ? $this->growth->referralLink($user, $channel) : null;
    }

    /** Record who invited a brand-new account. Unknown codes and self-invites are ignored. */
    public function attach(User $newUser, ?string $code): void
    {
        $code = Str::upper(trim((string) $code));

        if ($code === '' || ! $this->available()) {
            return;
        }

        $invite = DB::table('user_referrals')->whereRaw('UPPER(code) = ?', [$code])->first();

        if (! $invite || (int) $invite->referrer_user_id === (int) $newUser->id) {
            return;
        }

        if (DB::table('user_referrals')->where('referred_user_id', $newUser->id)->exists()) {
            return;
        }

        // The shared code stays open for more friends; this sign-up gets
        // its own row so conversions and rewards are tracked per friend.
        DB::table('user_referrals')->insert([
            'referrer_user_id' => $invite->referrer_user_id,
            'code' => Str::limit($invite->code, 20, '').'-'.$newUser->id,
            'referred_user_id' => $newUser->id,
            'channel' => $invite->channel ?: 'invite',
            'clicked_at' => $invite->clicked_at ?? now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Pay out the reward if this user was invited and has just become a
     * paying subscriber for the first time. Safe to call repeatedly.
     */
    public function rewardIfDue(User $invited): void
    {
        if (! $this->available() || $invited->subscription_status !== 'active') {
            return;
        }

        $rewarded = DB::transaction(function () use ($invited): ?array {
            $row = DB::table('user_referrals')
                ->where('referred_user_id', $invited->id)
                ->whereNull('converted_at')
                ->lockForUpdate()
                ->first();

            if (! $row) {
                return null;
            }

            DB::table('user_referrals')->where('id', $row->id)->update(['converted_at' => now(), 'updated_at' => now()]);

            /** @var User $fresh */
            $fresh = User::query()->lockForUpdate()->findOrFail($invited->id);
            $referrer = User::query()->lockForUpdate()->find($row->referrer_user_id);

            $this->addFreeDays($fresh);
            $fresh->saveQuietly();

            if ($referrer && ! $referrer->isSuspended()) {
                $this->addFreeDays($referrer);
                $referrer->saveQuietly();
            } else {
                $referrer = null;
            }

            return [$fresh, $referrer];
        });

        if (! $rewarded) {
            return;
        }

        [$fresh, $referrer] = $rewarded;

        try {
            $fresh->notify(new ReferralRewardNotification(self::REWARD_DAYS, $referrer?->name, false));
            $referrer?->notify(new ReferralRewardNotification(self::REWARD_DAYS, $fresh->name, true));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @return array{joined: int, rewarded: int} */
    public function statsFor(User $user): array
    {
        if (! $this->available()) {
            return ['joined' => 0, 'rewarded' => 0];
        }

        $base = DB::table('user_referrals')->where('referrer_user_id', $user->id)->whereNotNull('referred_user_id');

        return [
            'joined' => (clone $base)->count(),
            'rewarded' => (clone $base)->whereNotNull('converted_at')->count(),
        ];
    }

    /** Add the free days on top of whatever access the user has now. */
    private function addFreeDays(User $user): void
    {
        $days = self::REWARD_DAYS;

        if ($user->subscription_status === 'active') {
            if ($user->subscription_expires_at === null) {
                return; // lifetime plan: nothing to extend
            }

            $from = $user->subscription_expires_at->isFuture() ? $user->subscription_expires_at : now();
            $user->subscription_expires_at = Carbon::parse($from)->addDays($days);

            return;
        }

        if ($user->onTrial()) {
            $user->trial_ends_at = $user->trial_ends_at->copy()->addDays($days);

            return;
        }

        // Free plan: a month of full access.
        $user->subscription_status = 'active';
        $user->subscription_expires_at = now()->addDays($days);
    }
}
