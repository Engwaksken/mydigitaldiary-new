<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

/**
 * Helps people who signed up but never confirmed their email: the 6-digit
 * code in the verification email, resending that email, letting an admin
 * confirm them, and making sure the free trial starts when they can
 * actually use the app.
 */
final class EmailVerificationService
{
    public const CODE_HOURS = 24;

    /** Wrong guesses allowed per user per hour, across all their codes. */
    private const MAX_WRONG_CODES = 10;

    public function __construct(
        private readonly OrganizationAccessService $organizations
    ) {}

    /**
     * A fresh 6-digit code for this user's current address, replacing any
     * earlier one. Only its hash is stored. Null when the table is not
     * there yet, in which case the email carries just the link.
     */
    public function issueCode(User $user): ?string
    {
        if (! Schema::hasTable('email_verification_codes')) {
            return null;
        }

        $code = (string) random_int(100000, 999999);

        DB::table('email_verification_codes')->updateOrInsert(
            ['user_id' => $user->id],
            [
                'email' => $user->getEmailForVerification(),
                'code' => Hash::make($code),
                'expires_at' => now()->addHours(self::CODE_HOURS),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        return $code;
    }

    /** Verify the address with the emailed code. Returns what went wrong, or null on success. */
    public function verifyCode(User $user, string $code): ?string
    {
        if ($user->hasVerifiedEmail()) {
            return null;
        }

        // Counted per user rather than per code, so asking for new codes
        // does not buy more guesses.
        $key = 'verification-code-wrong:'.$user->id;

        $row = Schema::hasTable('email_verification_codes')
            ? DB::table('email_verification_codes')->where('user_id', $user->id)->first()
            : null;

        if (! $row || $row->email !== $user->getEmailForVerification() || now()->greaterThanOrEqualTo($row->expires_at)) {
            return 'This code has expired. Please request a new one.';
        }

        // Counted before the check, so guesses sent at the same moment
        // cannot slip past the limit; a correct code clears the count.
        if (RateLimiter::hit($key, 3600) > self::MAX_WRONG_CODES) {
            return 'Too many incorrect codes. Use the button in the email instead, or try again in an hour.';
        }

        if (! Hash::check($code, $row->code)) {
            return 'That code is incorrect. Use the code in the newest email we sent you.';
        }

        $this->markVerified($user);
        DB::table('email_verification_codes')->where('user_id', $user->id)->delete();
        RateLimiter::clear($key);

        return null;
    }

    /** Send a fresh verification email. Returns false when the mail could not be sent. */
    public function resend(User $user): bool
    {
        if ($user->hasVerifiedEmail()) {
            return false;
        }

        try {
            $user->sendEmailVerificationNotification();

            return true;
        } catch (\Throwable $e) {
            Log::warning('Verification email could not be sent.', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** Confirm the address on the user's behalf (e.g. after checking by phone). */
    public function markVerified(User $user): bool
    {
        if ($user->hasVerifiedEmail() || ! $user->markEmailAsVerified()) {
            return false;
        }

        event(new Verified($user));

        return true;
    }

    /**
     * The trial counts from verification, not sign-up: someone who only
     * confirms their email on day 20 still gets the full trial. Never
     * shortens a trial, and leaves paying, admin and organization-member
     * accounts alone.
     */
    public function startTrialOnVerification(User $user): void
    {
        $user->refresh();

        if (
            $user->isAdmin()
            || $user->isSuspended()
            || $user->subscription_expires_at !== null
            || $user->subscription_status === 'active'
            || $this->organizations->isManagedMember($user)
        ) {
            return;
        }

        $status = strtolower(trim((string) ($user->subscription_status ?? '')));

        if (! in_array($status, ['', 'trial', 'trialing', 'expired', 'inactive'], true)) {
            return;
        }

        $trialEnds = now()->addDays(SiteSetting::current()->trial_days ?: 30);

        if ($user->trial_ends_at && $user->trial_ends_at->greaterThanOrEqualTo($trialEnds)) {
            return;
        }

        $user->forceFill([
            'subscription_status' => 'trial',
            'trial_ends_at' => $trialEnds,
        ])->save();
    }
}
