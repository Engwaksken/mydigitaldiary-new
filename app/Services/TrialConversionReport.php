<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Controllers\SubscriptionExitSurveyController;
use App\Models\Feedback;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Answers "why are trial users not subscribing?" with numbers: for the
 * users whose trial is over, how much did they actually use the diary,
 * and how many of each group paid. Plus the exit-survey reasons.
 *
 * "Paid" means a completed payment was recorded for the user's plan. An
 * expiry date alone is not proof: referral rewards and admins set one too.
 * People who never verified their email could not get in, so they are
 * counted apart instead of as "Never used it".
 *
 * If most non-payers never really used the app, the fix is onboarding;
 * if heavy users still do not pay, it is price, payment or value.
 */
final class TrialConversionReport
{
    /** label => [min items, max items or null] */
    public const BUCKETS = [
        'Never used it (0 items)' => [0, 0],
        'Tried it (1-9 items)' => [1, 9],
        'Used it (10-49 items)' => [10, 49],
        'Relied on it (50+ items)' => [50, null],
    ];

    private const TABLES = [
        'reminders', 'daily_plan_items', 'notes', 'expenses', 'incomes', 'budgets',
        'savings_goals', 'debts', 'personal_goals', 'meetings', 'projects',
        'health_checkups', 'sleep_logs', 'exercise_logs', 'diet_logs', 'spiritual_practices',
    ];

    public function __construct(
        private readonly OrganizationAccessService $organizations
    ) {}

    /**
     * @return array{
     *     status: array<string, int>,
     *     buckets: list<array{label: string, users: int, paid: int, rate: float}>,
     *     reasons: array<string, int>,
     *     trial_ended: int,
     *     never_verified: int,
     *     paid: int
     * }
     */
    public function build(): array
    {
        $items = $this->itemsPerUser();
        $payers = $this->payingUserIds();
        $status = ['Paying now' => 0, 'Free access' => 0, 'On trial' => 0, 'Free plan' => 0, 'Suspended' => 0];
        $buckets = array_fill_keys(array_keys(self::BUCKETS), ['users' => 0, 'paid' => 0]);
        $trialEnded = 0;
        $paidTotal = 0;
        $neverVerified = 0;

        $users = User::query()->where('role', '!=', 'admin')->orderBy('id')->get();

        foreach ($users as $user) {
            if ($this->organizations->isManagedMember($user)) {
                continue; // their plan belongs to the organization owner
            }

            $paidEver = isset($payers[$user->id]);
            $count = $items[$user->id] ?? 0;

            $status[match (true) {
                $user->isSuspended() => 'Suspended',
                $user->onTrial() => 'On trial',
                $user->hasActiveAccess() => $paidEver ? 'Paying now' : 'Free access',
                default => 'Free plan',
            }]++;

            // Only people who have reached the decision point count.
            if ($user->onTrial() || $user->isSuspended()) {
                continue;
            }

            if ($user->email_verified_at === null && $count === 0 && ! $paidEver) {
                $neverVerified++;

                continue;
            }

            $trialEnded++;
            $paidTotal += $paidEver ? 1 : 0;

            foreach (self::BUCKETS as $label => [$min, $max]) {
                if ($count >= $min && ($max === null || $count <= $max)) {
                    $buckets[$label]['users']++;
                    $buckets[$label]['paid'] += $paidEver ? 1 : 0;
                    break;
                }
            }
        }

        return [
            'status' => $status,
            'buckets' => array_map(
                fn (string $label, array $row) => [
                    'label' => $label,
                    'users' => $row['users'],
                    'paid' => $row['paid'],
                    'rate' => $row['users'] > 0 ? round($row['paid'] / $row['users'] * 100, 1) : 0.0,
                ],
                array_keys($buckets),
                $buckets
            ),
            'reasons' => $this->surveyReasons(),
            'trial_ended' => $trialEnded,
            'never_verified' => $neverVerified,
            'paid' => $paidTotal,
        ];
    }

    /**
     * Users whose own plan was paid for, by them or by someone else. ioTec
     * transactions are read too, as older ones have no payments row.
     *
     * @return array<int, true>
     */
    private function payingUserIds(): array
    {
        $sources = [
            'payments' => ['completed', 'paid', 'successful', 'success'],
            'iotec_subscription_transactions' => ['success'],
        ];
        $ids = [];

        foreach ($sources as $table => $statuses) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'status')) {
                continue;
            }

            $recipient = Schema::hasColumn($table, 'beneficiary_user_id')
                ? 'COALESCE(beneficiary_user_id, user_id)'
                : 'user_id';

            $rows = DB::table($table)
                ->whereIn(DB::raw('LOWER(status)'), $statuses)
                ->where('amount', '>', 0)
                ->selectRaw("DISTINCT {$recipient} as recipient_id")
                ->pluck('recipient_id');

            foreach ($rows as $id) {
                $ids[(int) $id] = true;
            }
        }

        return $ids;
    }

    /** @return array<int, int> user id => items saved across the main modules */
    private function itemsPerUser(): array
    {
        $totals = [];

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'user_id')) {
                continue;
            }

            $rows = DB::table($table)
                ->select('user_id', DB::raw('COUNT(*) as total'))
                ->whereNotNull('user_id')
                // The app adds this reminder itself (see
                // User::createDefaultHydrationReminder), so it is not usage.
                ->when($table === 'reminders', fn ($query) => $query->where(
                    fn ($own) => $own->where('title', '!=', 'Drink water')
                        ->orWhereNull('module')
                        ->orWhere('module', '!=', 'health')
                ))
                ->groupBy('user_id')
                ->pluck('total', 'user_id');

            foreach ($rows as $userId => $total) {
                $totals[(int) $userId] = ($totals[(int) $userId] ?? 0) + (int) $total;
            }
        }

        return $totals;
    }

    /** @return array<string, int> reason => answers, most common first */
    private function surveyReasons(): array
    {
        $prefix = SubscriptionExitSurveyController::SUBJECT_PREFIX;

        $reasons = Feedback::query()
            ->where('subject', 'like', $prefix.'%')
            ->select('subject', DB::raw('COUNT(*) as total'))
            ->groupBy('subject')
            ->pluck('total', 'subject')
            ->mapWithKeys(fn ($total, $subject) => [substr((string) $subject, strlen($prefix)) => (int) $total])
            ->sortDesc()
            ->all();

        return $reasons;
    }
}
