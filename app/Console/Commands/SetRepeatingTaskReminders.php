<?php

namespace App\Console\Commands;

use App\Models\DailyPlanItem;
use App\Services\DailyPlannerTaskReminderService;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Throwable;

/**
 * A repeating planner task has reminders for one day at a time. This sets the
 * next day's, so they ring even when nobody opens the app in between.
 */
class SetRepeatingTaskReminders extends Command
{
    protected $signature = 'planner:set-repeating-reminders';

    protected $description = 'Set the coming reminders of repeating planner tasks';

    public function handle(DailyPlannerTaskReminderService $reminders): int
    {
        $set = 0;

        DailyPlanItem::query()
            ->with('plan.user')
            ->where('reminder_enabled', true)
            ->whereNotNull('repeat_type')->where('repeat_type', '!=', 'once')
            ->where(fn ($query) => $query->whereNull('is_completed')->orWhere('is_completed', false))
            ->where(fn ($query) => $query->whereNull('repeat_ends_on')->orWhereDate('repeat_ends_on', '>=', today()->toDateString()))
            ->whereHas('plan.user', fn ($query) => $query->whereNull('suspended_at'))
            // Leave a series alone while any of it is still to ring.
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('reminders')
                ->whereColumn('reminders.source_id', 'daily_plan_items.id')
                ->where('reminders.source_type', 'daily_plan_item')
                ->where('reminders.is_active', true))
            ->chunkById(200, function ($items) use ($reminders, &$set): void {
                foreach ($items as $item) {
                    try {
                        $set += $reminders->setComing($item, $item->plan->user) ? 1 : 0;
                    } catch (Throwable $exception) {
                        // One bad task must not stop everybody else's.
                        report($exception);
                    }
                }
            });

        $this->info("Reminders set for {$set} repeating task(s).");

        return self::SUCCESS;
    }
}
