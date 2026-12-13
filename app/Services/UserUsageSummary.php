<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Counts what a user has put into their diary. Used to show people what
 * they have built (trial and win-back emails) and to see, per trial
 * cohort, whether people who did not subscribe ever really used the app.
 */
final class UserUsageSummary
{
    /** table => [singular label, plural label] */
    private const MODULES = [
        'reminders' => ['reminder', 'reminders'],
        'daily_plan_items' => ['planned task', 'planned tasks'],
        'notes' => ['note', 'notes'],
        'expenses' => ['expense', 'expenses'],
        'incomes' => ['income entry', 'income entries'],
        'budgets' => ['budget', 'budgets'],
        'savings_goals' => ['savings goal', 'savings goals'],
        'debts' => ['debt', 'debts'],
        'personal_goals' => ['goal', 'goals'],
        'meetings' => ['meeting', 'meetings'],
        'projects' => ['project', 'projects'],
        'health_checkups' => ['health checkup', 'health checkups'],
        'sleep_logs' => ['sleep log', 'sleep logs'],
        'exercise_logs' => ['workout', 'workouts'],
        'diet_logs' => ['meal log', 'meal logs'],
        'spiritual_practices' => ['spiritual practice', 'spiritual practices'],
    ];

    /** @var array<string, bool> */
    private array $usableTables = [];

    /**
     * Items per module for one user, only modules with at least one item.
     *
     * @return array<string, int>
     */
    public function countsFor(User $user, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $counts = [];

        foreach (array_keys(self::MODULES) as $table) {
            if (! $this->usable($table)) {
                continue;
            }

            $query = DB::table($table)->where('user_id', $user->id);

            if ($from) {
                $query->where('created_at', '>=', $from);
            }

            if ($to) {
                $query->where('created_at', '<', $to);
            }

            $count = (int) $query->count();

            if ($count > 0) {
                $counts[$table] = $count;
            }
        }

        arsort($counts);

        return $counts;
    }

    public function total(User $user, ?Carbon $from = null, ?Carbon $to = null): int
    {
        return array_sum($this->countsFor($user, $from, $to));
    }

    /**
     * Readable phrases such as "12 reminders", biggest first.
     *
     * @param  array<string, int>  $counts
     * @return list<string>
     */
    public function phrases(array $counts, int $limit = 4): array
    {
        $phrases = [];

        foreach (array_slice($counts, 0, $limit, true) as $table => $count) {
            [$one, $many] = self::MODULES[$table];
            $phrases[] = $count.' '.($count === 1 ? $one : $many);
        }

        return $phrases;
    }

    /** "12 reminders, 5 notes and 3 expenses", or null when there is nothing. */
    public function sentence(User $user, int $limit = 4): ?string
    {
        $phrases = $this->phrases($this->countsFor($user), $limit);

        if ($phrases === []) {
            return null;
        }

        if (count($phrases) === 1) {
            return $phrases[0];
        }

        $last = array_pop($phrases);

        return implode(', ', $phrases).' and '.$last;
    }

    private function usable(string $table): bool
    {
        return $this->usableTables[$table] ??= Schema::hasTable($table)
            && Schema::hasColumn($table, 'user_id')
            && Schema::hasColumn($table, 'created_at');
    }
}
