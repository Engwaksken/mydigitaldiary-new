<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Budget;
use App\Models\Reminder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The optional "Remind me" on a budget: one reminder linked to it. It stops
 * once the budget is paid (see SendReminders) and goes when it is deleted.
 */
class BudgetReminderService
{
    public const FREQUENCIES = ['once', 'weekly', 'monthly', 'annually'];

    /** @return array<string, string> */
    public static function rules(): array
    {
        return [
            'reminder_at' => 'nullable|date',
            'reminder_frequency' => 'nullable|in:'.implode(',', self::FREQUENCIES),
        ];
    }

    /** Clients that do not send `reminder_at`, such as the website, change nothing. */
    public function saveFrom(Request $request, Budget $budget): void
    {
        if (! $request->exists('reminder_at')) {
            return;
        }

        $at = $request->input('reminder_at');
        $this->save(
            $budget,
            $at ? Carbon::parse($at)->setTimezone(config('app.timezone')) : null,
            $request->input('reminder_frequency') ?: 'once'
        );
    }

    /**
     * A budget saved offline can arrive after its reminder time. That must not
     * reject the budget: a one-off is dropped, a repeating one moves ahead.
     */
    public function save(Budget $budget, ?Carbon $at, string $frequency): void
    {
        if (! $at || ($frequency === 'once' && $at->isPast())) {
            $this->delete($budget);

            return;
        }

        $reminder = $budget->reminder()->firstOrNew();
        $reminder->forceFill([
            'user_id' => $budget->user_id,
            'source_type' => Budget::class,
            'source_id' => $budget->id,
            'source_signature' => Budget::REMINDER_SIGNATURE,
            'module' => 'budget',
            'frequency' => $frequency,
            'next_run_at' => $at,
            'channel' => 'database',
            'alarm_enabled' => true,
            'is_active' => ! $budget->is_expensed && ! $budget->is_archived,
            ...$this->text($budget),
        ])->save();

        $this->moveAhead($reminder);
    }

    /** Keeps the reminder in step after the budget itself changed. */
    public function refresh(Budget $budget): void
    {
        $reminder = $budget->reminder()->first();
        if (! $reminder) {
            return;
        }

        if ($budget->wasChanged(['category', 'amount'])) {
            $reminder->fill($this->text($budget));
        }
        if ($budget->wasChanged(['is_expensed', 'is_archived'])) {
            $open = ! $budget->is_expensed && ! $budget->is_archived;
            // A one-off that already rang stays finished.
            $reminder->is_active = $open
                && ($reminder->frequency !== 'once' || $reminder->next_run_at->isFuture());
        }
        $reminder->save();
        $this->moveAhead($reminder);
    }

    /** The same reminder for a copy of the budget in another month. */
    public function copy(Budget $from, Budget $to): void
    {
        $reminder = $from->reminder()->first();
        if (! $reminder || ! $from->month_year || ! $to->month_year) {
            return;
        }

        $at = $reminder->next_run_at->copy();
        $month = Carbon::parse($to->month_year.'-01');
        if ($reminder->frequency === 'once') {
            $at->addMonthsNoOverflow((int) round(Carbon::parse($from->month_year.'-01')->diffInMonths($month, false)));
        }
        // A repeating one starts in the new month, and may already be there.
        while ($reminder->frequency !== 'once' && $at->lt($month)) {
            $reminder->frequency === 'weekly' ? $at->addWeek() : $at->addMonthNoOverflow();
        }

        $this->save($to, $at, $reminder->frequency);
    }

    public function delete(Budget $budget): void
    {
        $budget->reminder()->delete();
    }

    private function moveAhead(Reminder $reminder): void
    {
        if ($reminder->is_active && $reminder->frequency !== 'once' && $reminder->next_run_at->isPast()) {
            $reminder->scheduleNext();
        }
    }

    /** @return array{title: string, message: string} */
    private function text(Budget $budget): array
    {
        return [
            'title' => mb_substr('Budget: '.$budget->category, 0, 255),
            'message' => format_money((float) $budget->amount).' planned for '.$budget->category
                .'. Mark it as paid in Budgets once it is done.',
        ];
    }
}
