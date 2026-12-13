<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Log;

/**
 * Helps people who signed up but never confirmed their email: resending
 * the link, letting an admin confirm them, and making sure the free
 * trial starts when they can actually use the app.
 */
final class EmailVerificationService
{
    public function __construct(
        private readonly OrganizationAccessService $organizations
    ) {}

    /** Send a fresh verification link. Returns false when the mail could not be sent. */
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
