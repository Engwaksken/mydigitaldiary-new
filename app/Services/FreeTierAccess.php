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

    /** Whether a free-plan user may open this route. */
    public function allows(Request $request): bool
    {
        $name = (string) ($request->route()?->getName() ?? '');

        if ($name === '' || in_array($name, self::PREMIUM_ONLY_ROUTES, true)) {
            return false;
        }

        if ($this->isFreeModule($name)) {
            return true;
        }

        if (! $request->isMethodSafe()) {
            return false;
        }

        // Forms to add or change premium data would only fail on submit.
        return ! str_ends_with($name, '.create') && ! str_ends_with($name, '.edit');
    }

    public function isFreeModule(string $routeName): bool
    {
        $prefix = explode('.', $routeName)[0];

        return in_array($prefix, self::FREE_MODULES, true);
    }
}
