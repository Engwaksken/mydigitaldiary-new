<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Budget;
use App\Models\DailyPlan;
use App\Models\DailyPlanItem;
use App\Models\DailyPlanItemOccurrence;
use App\Models\EducationPlan;
use App\Models\HealthCheckup;
use App\Models\Meeting;
use App\Models\NetworkContact;
use App\Models\PersonalGoal;
use App\Models\PersonalRelationship;
use App\Models\Plan;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Reminder;
use App\Models\SavingsGoal;
use App\Models\SpiritualPractice;
use App\Models\User;
use App\Notifications\ReminderNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What a reminder is really about: when its item is (or was) due, and marking
 * that item done or moving it. A reminder rings before and after its item is
 * due, so its own next_run_at is not the due time.
 */
class ReminderActionService
{
    private const ALIASES = [
        'daily_plan_item' => DailyPlanItem::class,
        'project_task' => ProjectTask::class,
        'annual_plan' => Plan::class,
    ];

    /** Items with their own date: [date column, has a time, has a "completed" status]. */
    private const DATED = [
        Meeting::class => ['start_at', true, true],
        Project::class => ['deadline', false, true],
        PersonalGoal::class => ['target_date', false, true],
        EducationPlan::class => ['target_completion_date', false, true],
        NetworkContact::class => ['next_follow_up_date', false, false],
        PersonalRelationship::class => ['next_planned_interaction', false, false],
        SpiritualPractice::class => ['next_planned_date', false, false],
        SavingsGoal::class => ['target_date', false, false],
    ];

    /** A reminder that rings on time is not called late straight away. */
    private const GRACE_MINUTES = 5;

    /** @var array<string, Model|false> */
    private array $sources = [];

    public function __construct(
        private readonly DailyPlannerRecurrenceService $recurrence,
        private readonly DailyPlannerTaskReminderService $plannerReminders,
        private readonly ProjectTaskReminderService $taskReminders,
        private readonly FreeTierAccess $freeTier,
    ) {
    }

    /** Loads the items of many reminders at once, for lists. */
    public function preload(iterable $reminders): void
    {
        $wanted = [];
        foreach ($reminders as $reminder) {
            if ($class = $this->sourceClass($reminder)) {
                $wanted[$class][(int) $reminder->source_id] = true;
            }
        }

        foreach ($wanted as $class => $ids) {
            foreach (array_chunk(array_keys($ids), 500) as $chunk) {
                $found = $class::query()
                    ->when($class === DailyPlanItem::class, fn ($query) => $query->with('plan'))
                    ->findMany($chunk)->keyBy('id');
                foreach ($chunk as $id) {
                    $this->sources["{$class}:{$id}"] = $found->get($id) ?? false;
                }
            }
        }
    }

    /**
     * When the item is or was due.
     *
     * @param  ?Carbon  $occurrence  which time of a repeating reminder is meant
     * @return array{at: Carbon, has_time: bool}
     */
    public function due(Reminder $reminder, ?Carbon $occurrence = null): array
    {
        $source = $this->source($reminder);

        if ($source instanceof DailyPlanItem) {
            return $this->plannerDue($reminder, $source, $occurrence);
        }
        if ($source instanceof ProjectTask && $source->due_date) {
            return $this->at($source->due_date, $source->due_time);
        }
        if ($source instanceof Plan && $source->target_date) {
            return $this->at($source->target_date);
        }
        if ($source instanceof HealthCheckup && ($date = $source->{$this->checkupColumn($reminder)})) {
            return ['at' => $date->copy(), 'has_time' => true];
        }
        if ($source && isset(self::DATED[$source::class])) {
            [$column, $hasTime] = self::DATED[$source::class];
            if ($date = $source->{$column}) {
                return ['at' => Carbon::parse($date), 'has_time' => $hasTime];
            }
        }

        $at = $occurrence ?? $reminder->next_run_at ?? now();

        return ['at' => $at->copy()->addMinutes($occurrence ? 0 : $this->nudgeOffset($reminder)), 'has_time' => true];
    }

    /**
     * The time of a repeating reminder that has just rung, when the caller
     * cannot say which: a phone rings by itself and only knows the reminder.
     */
    public function justRang(Reminder $reminder): ?Carbon
    {
        if ($this->source($reminder) || $reminder->frequency === 'once' || ! $reminder->next_run_at) {
            return null;
        }

        $last = $reminder->next_run_at->copy();
        match ($reminder->frequency) {
            'every_n_minutes' => $last->subMinutes(max(1, $reminder->interval_minutes ?: 15)),
            'hourly' => $last->subHour(),
            'daily' => $last->subDay(),
            'weekly' => $last->subWeek(),
            'monthly' => $last->subMonthNoOverflow(),
            default => $last->subYearNoOverflow(),
        };

        return $last->isPast() && $last->gte(now()->subHours(12))
            && $last->gte($reminder->created_at->copy()->startOfMinute())
            && $last->diffInSeconds(now()) < now()->diffInSeconds($reminder->next_run_at, false)
                ? $last : null;
    }

    /** "Due Thu 31 Dec 2026, 9:00 AM", or "Was due ..." once it has passed. */
    public function dueLabel(Reminder $reminder, ?Carbon $occurrence = null): string
    {
        $due = $this->due($reminder, $occurrence);

        return ($this->isPast($due) ? 'Was due ' : 'Due ')
            .$due['at']->format($due['has_time'] ? 'D j M Y, g:i A' : 'D j M Y');
    }

    public function openUrl(Reminder $reminder): string
    {
        return route('reminders.open', [
            'reminder' => $reminder->id,
            'due' => $this->due($reminder)['at']->format('Y-m-d\TH:i'),
        ]);
    }

    public function isDone(Reminder $reminder, ?Carbon $occurrence = null): bool
    {
        $source = $this->source($reminder);

        if (! $source) {
            return $reminder->completed_at !== null;
        }
        if ($source instanceof DailyPlanItem) {
            if (! $source->isRecurring()) {
                return (bool) $source->is_completed;
            }

            return DailyPlanItemOccurrence::query()
                ->where('daily_plan_item_id', $source->id)
                ->whereDate('occurrence_date', $this->due($reminder, $occurrence)['at']->toDateString())
                ->where(fn ($query) => $query->where('is_completed', true)->orWhere('is_skipped', true))
                ->exists();
        }
        if ($source instanceof Budget) {
            return (bool) $source->is_expensed;
        }

        return in_array($source->getAttribute('status'), ['completed', 'done'], true)
            || $source->getAttribute('meeting_status') === 'completed'
            || $reminder->completed_at !== null;
    }

    /** Everything a page or the app needs to show the reminder and its actions. */
    public function describe(Reminder $reminder, User $user, ?Carbon $occurrence = null): array
    {
        $source = $this->source($reminder);
        $due = $this->due($reminder, $occurrence);
        $done = $this->isDone($reminder, $occurrence);
        $blocked = $this->blockedReason($source, $user);

        return [
            'id' => $reminder->id,
            'title' => $reminder->title,
            'message' => $reminder->message,
            'due_at' => $due['at']->toIso8601String(),
            'due_has_time' => $due['has_time'],
            'due_label' => $this->dueLabel($reminder, $occurrence),
            'overdue' => ! $done && $this->isPast($due),
            'done' => $done,
            'repeats' => $this->repeats($reminder, $source),
            'complete_label' => $source instanceof Budget ? 'Mark as paid' : 'Mark as done',
            'complete_note' => $source instanceof Budget ? 'This records the payment and updates your balance.' : null,
            'can_complete' => ! $done && $blocked === null,
            'can_reschedule' => ! $done && $blocked === null && ! $this->isExternalMeeting($source),
            'blocked_reason' => $blocked ?? ($this->isExternalMeeting($source)
                ? 'This meeting comes from a connected calendar, so change its time there.'
                : null),
            'linked_items' => $reminder->items->map(fn ($item) => [
                'label' => $item->item_label,
                'at' => $item->item_datetime?->toIso8601String(),
            ])->all(),
            'item_url' => $source ? ReminderCopyService::linkFor($reminder) : null,
        ];
    }

    /** @return string what happened, to show the person */
    public function complete(Reminder $reminder, User $user, ?Carbon $occurrence = null): string
    {
        $source = $this->source($reminder);
        $this->assertAllowed($source, $user);
        $this->markNotificationsRead($reminder, $user);

        if ($this->isDone($reminder, $occurrence)) {
            return 'This was already done.';
        }

        $message = DB::transaction(function () use ($reminder, $user, $occurrence, $source): string {
            if ($source instanceof DailyPlanItem) {
                return $this->completePlannerTask($reminder, $source, $user, $occurrence);
            }

            if ($source instanceof Budget) {
                $paid = app(BudgetExpenseService::class)->apply($source, true);

                return $paid->application_type === 'debt_payment'
                    ? 'Marked as paid. Your debt was reduced.'
                    : 'Marked as paid and added to Expenses.';
            }

            if ($source instanceof ProjectTask) {
                $source->update(['status' => 'done', 'progress_percent' => 100]);
            } elseif ($source instanceof Plan) {
                $source->update(['status' => 'completed', 'progress_percent' => 100]);
                app(AnnualPlanWellbeingSyncService::class)->syncCompletion($user, $source->fresh(), true);
            } elseif ($source instanceof Meeting) {
                $source->update(['status' => 'completed', 'meeting_status' => 'completed']);
            } elseif ($source && (self::DATED[$source::class][2] ?? false)) {
                $source->update(['status' => 'completed']);
            }

            if ($source) {
                $this->sourceReminders($reminder)->update(['is_active' => false, 'completed_at' => now()]);

                return 'Marked as done.';
            }

            if ($reminder->frequency === 'once') {
                $reminder->forceFill(['is_active' => false, 'completed_at' => now()])->save();

                return 'Marked as done.';
            }

            $this->passThisTime($reminder);

            return 'Done for this time. Next reminder: '.$reminder->next_run_at->format('D j M Y, g:i A').'.';
        });

        $this->sources = [];
        if ($source instanceof Budget) {
            rescue(fn () => app(DailyInsightService::class)->invalidateFor($user));
        }

        return $message;
    }

    /** @return string what happened, to show the person */
    public function reschedule(Reminder $reminder, User $user, Carbon $at, ?Carbon $occurrence = null): string
    {
        $source = $this->source($reminder);
        $this->assertAllowed($source, $user);

        $at = $at->copy()->setTimezone(config('app.timezone'))->startOfMinute();
        if ($at->lte(now())) {
            throw ValidationException::withMessages(['at' => 'Choose a time in the future.']);
        }
        if ($this->isExternalMeeting($source)) {
            throw ValidationException::withMessages(['at' => 'This meeting comes from a connected calendar, so change its time there.']);
        }
        if ($this->isDone($reminder, $occurrence)) {
            throw ValidationException::withMessages(['at' => 'This is already done, so it cannot be moved.']);
        }

        DB::transaction(function () use ($reminder, $user, $at, $occurrence, $source): void {
            match (true) {
                $source instanceof DailyPlanItem => $this->movePlannerTask($reminder, $source, $user, $at, $occurrence),
                $source instanceof ProjectTask => $this->moveProjectTask($reminder, $source, $user, $at),
                $source instanceof Plan => $this->movePlan($reminder, $source, $at),
                $source instanceof HealthCheckup && $this->nudgeIndex($reminder) === null => $this->moveNextCheckup($reminder, $source, $at),
                $source instanceof HealthCheckup => $this->moveDated($reminder, $source, 'checkup_date', $at),
                $source && isset(self::DATED[$source::class]) => $this->moveDated($reminder, $source, self::DATED[$source::class][0], $at),
                default => $this->moveReminder($reminder, $at),
            };
        });

        $this->sources = [];
        $this->markNotificationsRead($reminder, $user);
        $emailed = $source instanceof Meeting ? app(MeetingInvitations::class)->updated($source) : ['sent' => 0, 'failed' => []];

        return 'Moved to '.$at->format('D j M Y, g:i A').'.'.MeetingInvitations::summary($emailed);
    }

    public function markNotificationsRead(Reminder $reminder, User $user): void
    {
        $user->unreadNotifications()
            ->where('type', ReminderNotification::class)
            ->latest('created_at')->limit(50)->get()
            ->filter(fn ($notification) => (int) ($notification->data['reminder_id'] ?? 0) === $reminder->id)
            ->each->markAsRead();
    }

    // ------------------------------------------------------------------ items

    private function sourceClass(Reminder $reminder): ?string
    {
        if (! $reminder->source_type || ! $reminder->source_id) {
            return null;
        }
        $class = self::ALIASES[$reminder->source_type] ?? $reminder->source_type;
        $known = in_array($class, [...self::ALIASES, Budget::class, HealthCheckup::class], true);

        return $known || isset(self::DATED[$class]) ? $class : null;
    }

    /** The item, only if it still exists and belongs to the reminder's owner. */
    private function source(Reminder $reminder): ?Model
    {
        $class = $this->sourceClass($reminder);
        if (! $class) {
            return null;
        }

        $source = $this->sources["{$class}:{$reminder->source_id}"] ??= $class::query()->find($reminder->source_id) ?? false;
        if (! $source) {
            return null;
        }
        $owner = $source instanceof DailyPlanItem ? $source->plan?->user_id : $source->user_id;

        return (int) $owner === (int) $reminder->user_id ? $source : null;
    }

    /** Every reminder of the same item, whichever way its type was written. */
    private function sourceReminders(Reminder $reminder)
    {
        $class = $this->sourceClass($reminder);

        return Reminder::query()
            ->where('user_id', $reminder->user_id)
            ->whereIn('source_type', [$class, ...array_keys(self::ALIASES, $class, true)])
            ->where('source_id', $reminder->source_id);
    }

    private function repeats(Reminder $reminder, ?Model $source): bool
    {
        return $source instanceof DailyPlanItem ? $source->isRecurring() : $reminder->frequency !== 'once';
    }

    private function checkupColumn(Reminder $reminder): string
    {
        // "Also set a reminder" is about the visit; the automatic one about the next.
        return $this->nudgeIndex($reminder) === null ? 'next_due_date' : 'checkup_date';
    }

    private function isExternalMeeting(?Model $source): bool
    {
        return $source instanceof Meeting && ! $source->isInternallyCreated();
    }

    /** Free users keep reminders and the planner, but not changes to Premium items. */
    private function blockedReason(?Model $source, User $user): ?string
    {
        if (! $source || $source instanceof DailyPlanItem || $source instanceof Meeting) {
            return null;
        }

        return $this->freeTier->isOnFreePlan($user) ? FreeTierAccess::DENIED_MESSAGE : null;
    }

    private function assertAllowed(?Model $source, User $user): void
    {
        if ($reason = $this->blockedReason($source, $user)) {
            throw ValidationException::withMessages(['reminder' => $reason]);
        }
    }

    // -------------------------------------------------------------- due times

    private function nudgeIndex(Reminder $reminder): ?int
    {
        return preg_match('/(?:^|:)nudge:([0-5])$/', (string) $reminder->source_signature, $match) ? (int) $match[1] : null;
    }

    /** Minutes from this ring to the moment it is about; negative for a follow-up. */
    private function nudgeOffset(Reminder $reminder): int
    {
        $index = $this->nudgeIndex($reminder);

        return $index === null ? 0 : ReminderCadenceService::OFFSETS[$index];
    }

    /** @return array{at: Carbon, has_time: bool} */
    private function at(mixed $date, ?string $time = null): array
    {
        $at = Carbon::parse($date)->startOfDay();

        return ['at' => $time ? $at->setTimeFromTimeString($time) : $at, 'has_time' => (bool) $time];
    }

    /** @param array{at: Carbon, has_time: bool} $due */
    private function isPast(array $due): bool
    {
        return $due['has_time']
            ? $due['at']->copy()->addMinutes(self::GRACE_MINUTES)->isPast()
            : $due['at']->copy()->endOfDay()->isPast();
    }

    private function plannerDue(Reminder $reminder, DailyPlanItem $item, ?Carbon $occurrence): array
    {
        $date = $item->isRecurring()
            ? $this->plannerOccurrence($reminder, $item, $occurrence)
            : $item->plan->plan_date;

        if (! $item->start_time && $item->reminder_custom_at) {
            return ['at' => $item->reminder_custom_at->copy(), 'has_time' => true];
        }

        return $this->at($date, $item->start_time);
    }

    /** Which day of a repeating task this reminder rang for. */
    private function plannerOccurrence(Reminder $reminder, DailyPlanItem $item, ?Carbon $occurrence): Carbon
    {
        $day = ($occurrence ?? ($reminder->next_run_at ?? now())->copy()
            ->addMinutes($this->nudgeOffset($reminder) + (int) $item->reminder_offset_minutes))
            ->copy()->startOfDay();

        for ($back = 0; $back <= 366; $back++) {
            if ($item->occursOn($day)) {
                return $day;
            }
            $day->subDay();
        }

        return Carbon::parse($item->plan->plan_date);
    }

    // ---------------------------------------------------------------- actions

    private function completePlannerTask(Reminder $reminder, DailyPlanItem $item, User $user, ?Carbon $occurrence): string
    {
        $date = $this->due($reminder, $occurrence)['at']->copy()->startOfDay();
        $this->recurrence->completeOccurrence($item, $user->id, $date);
        $synced = app(DailyPlannerWellbeingSyncService::class)->syncCompletion($user, $item->fresh(), $date, true);
        $this->plannerReminders->syncNext($item->fresh(), $user);

        return $synced ?: 'Marked as done.';
    }

    private function movePlannerTask(Reminder $reminder, DailyPlanItem $item, User $user, Carbon $at, ?Carbon $occurrence): void
    {
        $task = $item;
        if ($item->isRecurring()) {
            // Move this day only: skip it in the series and add a single task.
            $day = $this->due($reminder, $occurrence)['at']->copy()->startOfDay();
            $this->recurrence->skipOccurrence($item, $user->id, $day);
            $this->plannerReminders->syncNext($item->fresh(), $user);
            $task = $item->replicate()->fill([
                'repeat_type' => 'once', 'repeat_days' => null, 'repeat_starts_on' => null, 'repeat_ends_on' => null,
                'recurrence_group_id' => null, 'series_parent_id' => null, 'reminder_id' => null,
                'is_completed' => false, 'completed_at' => null, 'achievements' => null, 'challenges' => null,
            ]);
        }

        $plan = DailyPlan::query()->where('user_id', $user->id)->whereDate('plan_date', $at->toDateString())->first()
            ?? DailyPlan::create(['user_id' => $user->id, 'plan_date' => $at->toDateString(), 'title' => 'My Daily Plan']);

        $end = null;
        if ($item->start_time && $item->end_time) {
            $length = Carbon::parse($item->start_time)->diffInMinutes(Carbon::parse($item->end_time), false);
            $end = $length > 0 ? $at->copy()->addMinutes((int) $length) : null;
        }

        $task->fill([
            'daily_plan_id' => $plan->id,
            'start_time' => $at->format('H:i:s'),
            'end_time' => $end?->isSameDay($at) ? $end->format('H:i:s') : null,
            'sort_order' => ($plan->items()->max('sort_order') ?? 0) + 1,
            ...$this->reminderSettings($item, $at),
        ])->save();

        $this->plannerReminders->sync($task->fresh(), $user);
    }

    private function moveProjectTask(Reminder $reminder, ProjectTask $task, User $user, Carbon $at): void
    {
        $task->update([
            'due_date' => $at->toDateString(),
            'due_time' => $at->format('H:i:s'),
            ...$this->reminderSettings($task, $at),
        ]);
        $this->sourceReminders($reminder)->update(['is_active' => false]);
        $this->taskReminders->sync($task->fresh(), $user);
    }

    /** Keeps "30 minutes before" unless the new time is too close for it. */
    private function reminderSettings(Model $item, Carbon $at): array
    {
        $offset = $item->reminder_custom_at ? 0 : (int) $item->reminder_offset_minutes;

        return [
            'reminder_enabled' => true,
            'reminder_custom_at' => null,
            'reminder_offset_minutes' => $at->copy()->subMinutes($offset)->isFuture() ? $offset : 0,
        ];
    }

    private function movePlan(Reminder $reminder, Plan $plan, Carbon $at): void
    {
        $plan->update(['target_date' => $at->toDateString(), 'reminder_at' => $at]);
        $reminder->forceFill([
            'next_run_at' => $at, 'is_active' => true, 'completed_at' => null,
            'source_signature' => $plan->id.':'.$at->format('Y-m-d H:i:s'),
        ])->save();
    }

    /** The signature is the one checkups:create-reminders looks for, so it adds no second reminder. */
    private function moveNextCheckup(Reminder $reminder, HealthCheckup $checkup, Carbon $at): void
    {
        $checkup->update(['next_due_date' => $at]);
        $dayBefore = $at->copy()->subDay();
        $reminder->forceFill([
            'message' => "Your {$checkup->checkup_type} checkup is coming up.",
            'next_run_at' => $dayBefore->isFuture() ? $dayBefore : $at,
            'is_active' => true,
            'completed_at' => null,
            'source_signature' => $checkup->id.':'.$at->format('Y-m-d H:i'),
        ])->save();
    }

    private function moveDated(Reminder $reminder, Model $source, string $column, Carbon $at): void
    {
        $changes = [$column => $at];
        if ($source instanceof Meeting) {
            $changes += ['status' => 'scheduled', 'meeting_status' => 'scheduled'];
            if ($source->end_at && $source->start_at) {
                $changes['end_at'] = $source->end_at->copy()->addSeconds((int) $source->start_at->diffInSeconds($at, false));
            }
        }
        $source->update($changes);
        $this->sourceReminders($reminder)->update(['is_active' => false]);

        foreach (app(ReminderCadenceService::class)->nudgeTimes($at) as $index => $nudgeAt) {
            Reminder::query()->updateOrCreate([
                'user_id' => $reminder->user_id,
                'source_type' => $reminder->source_type,
                'source_id' => $reminder->source_id,
                'source_signature' => ReminderCadenceService::signature($source->id, $index),
            ], [
                'title' => $reminder->title,
                'module' => $reminder->module,
                'message' => $reminder->message,
                'frequency' => 'once',
                'next_run_at' => $nudgeAt,
                'channel' => $reminder->channel,
                'alarm_enabled' => $reminder->alarm_enabled,
                'is_active' => true,
            ]);
        }
    }

    private function moveReminder(Reminder $reminder, Carbon $at): void
    {
        if ($reminder->frequency === 'once') {
            $reminder->forceFill(['next_run_at' => $at, 'is_active' => true, 'completed_at' => null])->save();

            return;
        }

        // Move this time only; the repeat schedule stays as it is.
        $reminder->replicate()->forceFill([
            'frequency' => 'once',
            'interval_minutes' => null,
            'module' => $reminder->module === Reminder::SEVERAL_TIMES_MODULE ? 'custom' : $reminder->module,
            'source_signature' => null,
            'next_run_at' => $at,
            'is_active' => true,
        ])->save();
        $this->passThisTime($reminder);
    }

    /** Skips the coming ring when it is the one just dealt with, not a later one. */
    private function passThisTime(Reminder $reminder): void
    {
        if ($reminder->is_active && $reminder->next_run_at?->lte(now()->addMinutes(30))) {
            $reminder->scheduleNext();
        }
    }
}
