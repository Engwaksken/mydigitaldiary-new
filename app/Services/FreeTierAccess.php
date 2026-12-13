<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * The free plan a user drops to when their trial or subscription ends.
 *
 * Instead of locking an expired user out of everything (which also hid
 * their own data from them), they keep:
 *  - read access to every module, so nothing they saved is held hostage;
 *  - full use of the daily core: reminders, the daily planner and notes,
 *    so their schedule keeps working and they keep coming back daily.
 *
 * Creating and editing in every other module (finance, health, meetings,
 * AI, invoices, signatures, teams...) stays a paid feature.
 *
 * Suspended accounts never get the free plan. Members of an organization
 * keep the existing rule: their access comes from the owner's plan.
 */
final class FreeTierAccess
{
    /** Route-name prefixes a free user may create in and edit. */
    public const FREE_MODULES = [
        'reminders',
        'daily-planner',
        'notes',
        'onboarding',
        'feedback',
        'personal-email',
        'dashboard',
        // Inviting friends earns free months, so it stays open.
        'growth',
    ];

    /** Read-only routes that still start something paid, e.g. connecting a meeting platform. */
    private const PREMIUM_ONLY_ROUTES = [
        'meetings.connect',
        'meetings.connect.callback',
    ];

    public const FREE_FEATURES_SUMMARY = 'reminders, your daily planner and notes';

    public const DENIED_MESSAGE = 'That is a Premium feature. On the free plan you can still view everything you have saved and keep using reminders, your daily planner and notes. Subscribe to unlock everything again.';

    public function __construct(
        private readonly OrganizationAccessService $organizations
    ) {}

    /** Whether this user is on the free plan, i.e. has no paid or trial access but is not barred. */
    public function isOnFreePlan(User $user): bool
    {
        return ! $user->isSuspended()
            && ! $user->hasActiveAccess()
            && ! $this->organizations->isManagedMember($user);
    }

    /**
     * Extra first path segments (after /api/) a free user may write to in
     * the mobile API: account, billing, notifications and the daily core's
     * own endpoints. Everything else is checked against FREE_MODULES.
     */
    private const FREE_API_SEGMENTS = [
        'daily-routine',
        'notifications',
        'device-tokens',
        'profile',
        'personalisation',
        'privacy',
        'account-data',
        'subscription',
        'biometric',
        'logout',
        'email',
        'me',
        'organization',
        'support',
        'engagement',
        'extra-requests',
    ];

    /**
     * Bought extra transcription minutes are paid for separately, so a
     * free user who has some keeps the meetings modules to use them.
     */
    private const MEETING_MODULES = [
        'meetings',
        'meeting-recordings',
        'meeting-recording-segments',
    ];

    public const PREMIUM_REQUIRED_CODE = 'premium_required';

    /** Whether a free-plan user may open this route. */
    public function allows(Request $request, ?User $user = null): bool
    {
        $isApi = $request->is('api/*');
        $name = (string) ($request->route()?->getName() ?? '');
        $module = $isApi ? $this->apiModule($request) : explode('.', $name)[0];

        if (in_array($name, self::PREMIUM_ONLY_ROUTES, true)) {
            return false;
        }

        if (in_array($module, self::FREE_MODULES, true)
            || ($isApi && in_array($module, self::FREE_API_SEGMENTS, true))) {
            return true;
        }

        if ($user && in_array($module, self::MEETING_MODULES, true)
            && $user->availableExtraRecordingQuotaMinutes() > 0) {
            return true;
        }

        if (! $request->isMethodSafe()) {
            return false;
        }

        if ($isApi) {
            return true; // reading is always free
        }

        // Forms to add or change premium data would only fail on submit.
        return $name !== '' && ! str_ends_with($name, '.create') && ! str_ends_with($name, '.edit');
    }

    public function isFreeModule(string $routeName): bool
    {
        $prefix = explode('.', $routeName)[0];

        return in_array($prefix, self::FREE_MODULES, true);
    }

    /** First path segment after /api/, e.g. "notes" for /api/notes/5. */
    private function apiModule(Request $request): string
    {
        return (string) ($request->segments()[1] ?? '');
    }
}
