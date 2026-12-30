<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\SavingsContribution;
use App\Models\SavingsGoal;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * The dashboard's Progress cards. The web dashboard and the mobile Today hub
 * both read them from here, so the two always show the same figures, and
 * those figures match the module page each card opens.
 */
class DashboardProgressService
{
    public function __construct(private PersonalProgressService $progress)
    {
    }

    /**
     * @param  array|null  $summary  PersonalProgressService::summary(), when the caller already has it
     * @return list<array{key:string,label:string,value:int,text:string,unit:string,empty:bool,amount:float|null}>
     */
    public function rings(User $user, ?array $summary = null): array
    {
        return [
            $this->week($user),
            $this->annualPlans($user),
            $this->savings($user),
            $this->moneyHealth($user, $summary),
        ];
    }

    /** Always the current week, even when nothing is planned in it yet. */
    private function week(User $user): array
    {
        $tasks = $this->safe(function () use ($user) {
            $now = Carbon::now($user->timezone ?: 'Africa/Kampala');

            return $this->progress->weekTasks((int) $user->id, $now->copy()->startOfWeek(), $now->copy()->endOfWeek());
        }, ['completed' => 0, 'total' => 0, 'percent' => 0]);

        return $this->ring('week', 'This week', $tasks['percent'], $tasks['completed'].'/'.$tasks['total'].' tasks');
    }

    /** Same plans as the Annual plans page: this year's annual and monthly ones. */
    private function annualPlans(User $user): array
    {
        $plans = $this->safe(
            fn () => Plan::where('user_id', $user->id)
                ->where('plan_year', now()->year)
                ->whereIn('period', ['annually', 'monthly'])
                ->get(['id', 'status', 'progress_percent']),
            collect()
        );

        $total = $plans->count();

        return $this->ring(
            'annual_plans',
            'Annual plans',
            (int) round((float) ($plans->avg('progress_percent') ?? 0)),
            $total > 0 ? $plans->where('status', 'completed')->count().'/'.$total.' done' : 'Add a plan',
            empty: $total === 0,
        );
    }

    /** Same goals and contributions as the Savings page: archived ones are left out. */
    private function savings(User $user): array
    {
        [$saved, $target] = $this->safe(function () use ($user) {
            $goals = SavingsGoal::where('user_id', $user->id)->where('is_archived', false)->get(['id', 'target_amount']);

            return [
                (float) SavingsContribution::whereIn('savings_goal_id', $goals->pluck('id'))->where('is_archived', false)->sum('amount'),
                (float) $goals->sum('target_amount'),
            ];
        }, [0.0, 0.0]);

        $hasTarget = $target > 0;

        return $this->ring(
            'savings',
            'Savings',
            $hasTarget ? (int) round(($saved / $target) * 100) : 0,
            $hasTarget ? format_money($saved) : 'Set a target',
            empty: ! $hasTarget,
            amount: $hasTarget ? $saved : null,
        );
    }

    private function moneyHealth(User $user, ?array $summary): array
    {
        $summary ??= $this->safe(fn () => $this->progress->summary($user), []);
        $health = (array) ($summary['financial_health'] ?? []);

        return $this->ring(
            'money_health',
            'Money health',
            (int) ($health['score'] ?? 0),
            (string) ($health['label'] ?? 'Getting started'),
            unit: '',
        );
    }

    private function ring(
        string $key,
        string $label,
        int $value,
        string $text,
        string $unit = '%',
        bool $empty = false,
        ?float $amount = null,
    ): array {
        return [
            'key' => $key,
            'label' => $label,
            'value' => max(0, min(100, $value)),
            'text' => $text,
            'unit' => $unit,
            'empty' => $empty,
            'amount' => $amount,
        ];
    }

    /** One failing source must not hide the other cards. */
    private function safe(callable $callback, mixed $fallback): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $exception) {
            report($exception);

            return $fallback;
        }
    }
}
