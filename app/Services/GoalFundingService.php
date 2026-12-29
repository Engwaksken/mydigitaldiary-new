<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\Expense;
use App\Models\PersonalGoal;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Optional links between goals, Budgets and Expenses.
 *
 * A Budget is an intention and never counts as progress. An Expense keeps
 * its own copy of the goal (personal_goal_id + goal_link_source), so
 * relinking a Budget later never rewrites history. Only goals tracked by
 * "spending" take their progress from linked Expenses.
 */
class GoalFundingService
{
    public const INHERITED = 'inherited';
    public const MANUAL = 'manual';
    public const NONE = 'none';

    /** Life areas whose target is an amount of money. */
    private const MONEY_MODULES = ['finance', 'savings'];

    public function ready(): bool
    {
        return Schema::hasColumn('expenses', 'goal_link_source')
            && Schema::hasColumn('budgets', 'personal_goal_id');
    }

    /** Goals offered by the pickers: active ones, plus ids already in use. */
    public function options(User $user, array $include = [], ?string $search = null): Collection
    {
        if (! Schema::hasTable('personal_goals')) {
            return collect();
        }

        return PersonalGoal::query()
            ->where('user_id', $user->id)
            ->where(fn ($q) => $q
                ->where(fn ($active) => $active->where('is_archived', false)->where('status', '!=', 'completed'))
                ->orWhereIn('id', $include))
            ->when(filled($search), fn ($q) => $q->where('title', 'like', '%'.$search.'%'))
            ->orderBy('title')
            ->limit(500)
            ->get()
            ->map(fn (PersonalGoal $goal) => [
                'id' => (int) $goal->id,
                'title' => (string) $goal->title,
                'module' => (string) $goal->module,
                'status' => (string) $goal->status,
                'is_archived' => (bool) $goal->is_archived,
                'target_date' => $goal->target_date?->toDateString(),
                'tracks_spending' => $goal->tracksSpending(),
                'remaining' => $this->hasMoneyTarget($goal)
                    ? max(0, round((float) $goal->target_value - (float) $goal->current_value, 2))
                    : null,
            ])
            ->values();
    }

    /**
     * The goal id to store on a Budget. Leaving the key out keeps the
     * current link, null unlinks, and another user's goal fails like a
     * missing one. An archived goal can stay linked but not be newly linked.
     */
    public function budgetGoalId(Request $request, ?Budget $budget = null): ?int
    {
        $current = $budget?->personal_goal_id;

        if (! $request->has('personal_goal_id') || ! $this->ready()) {
            return $current;
        }

        return $this->ownedGoalId($request->user(), $request->input('personal_goal_id'), $current);
    }

    /** Goal column for a Budget copied to another month; archived goals are left behind. */
    public function copiedGoal(Budget $source): array
    {
        return $this->ready()
            ? ['personal_goal_id' => $this->inheritedGoal($source->user, $source->id)['personal_goal_id']]
            : [];
    }

    /**
     * Goal columns for an Expense about to be saved with $budgetId.
     *
     * @return array{personal_goal_id?: ?int, goal_link_source?: ?string} empty = leave as it is
     */
    public function expenseGoal(Request $request, int|string|null $budgetId, ?Expense $expense = null): array
    {
        $budgetId = (int) $budgetId ?: null; // Web forms post strings.

        if (! $this->ready()) {
            return [];
        }

        $budgetChanged = $expense === null || (int) $expense->budget_id !== (int) $budgetId;
        $current = $expense?->personal_goal_id;

        if (! $request->has('personal_goal_id')) {
            // Older apps never send a goal. A goal the user picked or cleared
            // stays; otherwise a newly chosen budget brings its own.
            if (! $budgetChanged || in_array($expense?->goal_link_source, [self::MANUAL, self::NONE], true)) {
                return [];
            }

            return $this->inheritedGoal($request->user(), $budgetId);
        }

        $choice = $request->input('personal_goal_id');
        $choice = $choice === '' ? null : $choice;

        // Unchanged: keep the snapshot, even if the budget has moved on.
        if (! $budgetChanged && (string) $choice === (string) $current) {
            return [];
        }

        if ($choice === null) {
            return [
                'personal_goal_id' => null,
                'goal_link_source' => $budgetId ? self::NONE : null,
            ];
        }

        $goalId = $this->ownedGoalId($request->user(), $choice, $current);

        if ($request->input('goal_link_source') === self::INHERITED) {
            if ($this->inheritedGoal($request->user(), $budgetId)['personal_goal_id'] !== $goalId) {
                // The budget was relinked since the form was opened. Money is
                // never moved to a different goal without the user knowing.
                $message = 'This budget is no longer linked to that goal. Reopen the expense and choose the goal again.';

                throw new HttpResponseException($request->expectsJson()
                    ? response()->json([
                        'message' => $message,
                        'conflict' => true,
                        'errors' => ['personal_goal_id' => [$message]],
                    ], 409)
                    : back()->withInput()->withErrors(['personal_goal_id' => $message]));
            }

            return ['personal_goal_id' => $goalId, 'goal_link_source' => self::INHERITED];
        }

        return ['personal_goal_id' => $goalId, 'goal_link_source' => self::MANUAL];
    }

    /** @return array{personal_goal_id: ?int, goal_link_source: ?string} */
    public function inheritedGoal(User $user, ?int $budgetId): array
    {
        $goalId = $budgetId
            ? Budget::query()->where('user_id', $user->id)->whereKey($budgetId)->value('personal_goal_id')
            : null;

        if ($goalId && ! PersonalGoal::query()->where('user_id', $user->id)
            ->where('is_archived', false)->whereKey($goalId)->exists()) {
            $goalId = null;
        }

        return [
            'personal_goal_id' => $goalId ? (int) $goalId : null,
            'goal_link_source' => $goalId ? self::INHERITED : null,
        ];
    }

    private function ownedGoalId(User $user, mixed $id, ?int $current): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }

        $goal = is_numeric($id) && (int) $id > 0
            ? PersonalGoal::query()->where('user_id', $user->id)->find((int) $id)
            : null;

        if (! $goal) {
            throw ValidationException::withMessages(['personal_goal_id' => 'The selected goal could not be found.']);
        }

        if ($goal->is_archived && (int) $goal->id !== (int) $current) {
            throw ValidationException::withMessages([
                'personal_goal_id' => 'This goal is archived. Restore it or choose another goal.',
            ]);
        }

        return (int) $goal->id;
    }

    /** Recomputes spending goals from their Expenses. Safe to repeat. */
    public function sync(iterable $goalIds): void
    {
        $ids = collect($goalIds)->filter()->map(fn ($id) => (int) $id)->unique();

        if ($ids->isEmpty() || ! $this->ready()) {
            return;
        }

        PersonalGoal::query()->whereIn('id', $ids)->where('tracking_metric', PersonalGoal::METRIC_SPENDING)->get()
            ->each(function (PersonalGoal $goal): void {
                $before = (float) $goal->current_value;
                $after = round((float) $goal->opening_value + $this->spent($goal), 2);

                if ($goal->current_value === null || $before !== $after) {
                    PersonalGoal::withoutEvents(fn () => $goal->forceFill(['current_value' => $after])->save());
                }

                $target = (float) $goal->target_value;
                app(GoalProgressService::class)->recalculate(
                    $goal,
                    workUndone: $target > 0 && $before >= $target && $after < $target,
                );
            });
    }

    public function spent(PersonalGoal $goal): float
    {
        return round((float) Expense::query()
            ->where('user_id', $goal->user_id)
            ->where('personal_goal_id', $goal->id)
            ->sum('amount'), 2);
    }

    /** Why these goals cannot be deleted, or null. Archiving keeps history. */
    public function deletionBlockedReason(User $user, array $goalIds): ?string
    {
        if (! $this->ready()) {
            return null;
        }

        $linked = fn (string $model): int => $model::query()
            ->where('user_id', $user->id)->whereIn('personal_goal_id', $goalIds)->count();
        $budgets = $linked(Budget::class);
        $expenses = $linked(Expense::class);

        if ($budgets + $expenses === 0) {
            return null;
        }

        return (count($goalIds) === 1 ? 'This goal has ' : 'These goals have ')."{$budgets} linked ".($budgets === 1 ? 'budget' : 'budgets')
            ." and {$expenses} linked ".($expenses === 1 ? 'expense' : 'expenses')
            .'. Unlink them first, or mark it as completed to keep its history.';
    }

    /**
     * Target, progress, planned funding and budget use, kept apart. Each
     * Budget and Expense counts once. All amounts are in the user's currency.
     */
    public function summary(PersonalGoal $goal, User $user): array
    {
        $today = Carbon::now($user->timezone ?: 'Africa/Kampala')->startOfDay();
        $budgets = $goal->budgets()
            ->where('user_id', $goal->user_id)
            ->where('is_archived', false)
            ->withSpending()
            ->orderByDesc('month_year')
            ->orderByDesc('id')
            ->get()
            ->each(fn (Budget $budget) => $budget->appendSpending());

        $planned = round((float) $budgets->sum('amount'), 2);
        $used = round((float) $budgets->sum('spent_amount'), 2);
        $stillPlanned = round((float) $budgets
            ->filter(fn (Budget $budget) => $this->isCurrentOrLater($budget, $today))
            ->sum(fn (Budget $budget) => max(0, $budget->openBalance())), 2);

        $money = $this->hasMoneyTarget($goal);
        $target = $money ? (float) $goal->target_value : null;
        $actual = $goal->tracksSpending() || $money ? (float) $goal->current_value : null;
        $remaining = $money ? max(0, round($target - $actual, 2)) : null;
        $unfunded = $money ? max(0, round($remaining - $stillPlanned, 2)) : null;

        return [
            'tracks_spending' => $goal->tracksSpending(),
            'target' => $target,
            'actual' => $actual,
            'opening' => (float) $goal->opening_value,
            'remaining' => $remaining,
            'spent' => $this->spent($goal),
            'planned' => $planned,
            'budget_used' => $used,
            'budget_remaining' => round($planned - $used, 2),
            'budget_used_percent' => $planned > 0 ? round($used / $planned * 100, 1) : null,
            'coverage' => $money ? round($actual + $stillPlanned, 2) : null,
            'unfunded' => $unfunded,
            'suggested' => $this->suggestions($goal, $unfunded, $today),
            'budgets_total' => $budgets->count(),
            // The rest are reached through GET budgets?personal_goal_id=.
            'budgets' => $budgets->take(20)->values(),
        ];
    }

    /**
     * What to set aside each week, month or year to close the gap by the
     * target date; null when there is no gap, no date or the date has passed.
     */
    private function suggestions(PersonalGoal $goal, ?float $unfunded, Carbon $today): array
    {
        $none = ['weekly' => null, 'monthly' => null, 'annually' => null];

        if (! $unfunded || ! $goal->target_date) {
            return $none;
        }

        $end = Carbon::parse($goal->target_date->toDateString(), $today->timezone);
        $start = $goal->start_date
            ? $today->copy()->max(Carbon::parse($goal->start_date->toDateString(), $today->timezone))
            : $today;

        if ($end->lt($start)) {
            return $none;
        }

        $occurrences = [
            'weekly' => intdiv((int) $start->diffInDays($end), 7) + 1,
            'monthly' => ($end->year - $start->year) * 12 + $end->month - $start->month + 1,
            'annually' => $end->year - $start->year + 1,
        ];

        return array_map(fn (int $count) => (float) ceil(round($unfunded / $count, 2)), $occurrences);
    }

    private function hasMoneyTarget(PersonalGoal $goal): bool
    {
        return (float) $goal->target_value > 0
            && ($goal->tracksSpending() || in_array($goal->module, self::MONEY_MODULES, true));
    }

    private function isCurrentOrLater(Budget $budget, Carbon $today): bool
    {
        $month = (string) $budget->month_year;

        return $budget->period === 'annually'
            ? substr($month, 0, 4) >= $today->format('Y')
            : $month >= $today->format('Y-m');
    }
}
