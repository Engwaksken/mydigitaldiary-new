<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Reminder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Shared by the web and app reminder controllers. */
trait HandlesReminderActions
{
    private function ownReminders(Request $request): Builder
    {
        return Reminder::query()->where('user_id', $request->user()->id);
    }

    /** Which time of a repeating reminder was opened. A bad value is ignored. */
    private function occurrence(Request $request): ?Carbon
    {
        $due = $request->input('due');

        return is_string($due) && $due !== ''
            ? rescue(fn () => Carbon::parse($due)->setTimezone(config('app.timezone')), null, false)
            : null;
    }

    private function newTime(Request $request): Carbon
    {
        $data = $request->validate(['at' => ['required', 'date']], ['at.required' => 'Choose a new date and time.']);

        return Carbon::parse($data['at']);
    }
}
