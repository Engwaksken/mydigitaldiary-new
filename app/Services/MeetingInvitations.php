<?php

namespace App\Services;

use App\Mail\MeetingInvitationMail;
use App\Models\Meeting;
use App\Models\User;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails attendees when a meeting is created, changed or cancelled. Used by
 * the website, the app and reminders, so they all behave the same.
 *
 * Only the organiser's own meeting sends anything: not calendar imports, not
 * the copy an attendee keeps, and not meetings that are already over.
 */
class MeetingInvitations
{
    /** Notes are left out: people edit them during and after the meeting. */
    private const DETAILS = ['title', 'start_at', 'end_at', 'location', 'video_room'];

    private const RULE = ['recurrence_frequency', 'recurrence_days_of_week', 'recurrence_ends_at'];

    /** @var array{sent: int, failed: list<string>} */
    private array $result = ['sent' => 0, 'failed' => []];

    /** Validation for the attendees field. */
    public static function limit(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $most = (int) config('meetings.max_attendees');
            if ((new Meeting(['attendees' => (string) $value]))->attendeeEmails()->count() > $most) {
                $fail("A meeting can invite up to {$most} people.");
            }
        };
    }

    /** @return array{sent: int, failed: list<string>} */
    public function created(Meeting $meeting): array
    {
        $this->reset();
        if ($this->canEmail($meeting) && $meeting->status === 'scheduled' && ! $this->isOver($meeting)) {
            $meeting->ensureInviteKeys();
            $sent = $this->send($meeting->attendeeEmails(), collect([$meeting]), MeetingInvitationMail::INVITE, $meeting->isRecurring());
            $this->remember($meeting, $sent);
        }

        return $this->result;
    }

    /**
     * Call right after saving, on the same model, so its changes are known.
     *
     * @return array{sent: int, failed: list<string>}
     */
    public function updated(Meeting $meeting): array
    {
        $this->reset();
        $details = $meeting->wasChanged(self::DETAILS);
        $rule = $meeting->wasChanged(self::RULE);
        $attendees = $meeting->wasChanged('attendees');
        $status = $meeting->wasChanged('status');
        if (! $this->canEmail($meeting) || ! ($details || $rule || $attendees || $status) || $this->isOver($meeting)) {
            return $this->result;
        }

        if ($attendees && $meeting->isRecurring()) {
            $this->copyAttendeesToComingDates($meeting);
        }
        $meeting->ensureInviteKeys();
        // Null means invited before this was recorded.
        $known = $meeting->invited_emails;
        $current = $meeting->attendeeEmails();

        if ($meeting->status === 'cancelled') {
            if ($status) {
                $this->nextSequence($meeting);
                $this->send($known === null ? $current : collect($known), collect([$meeting]), MeetingInvitationMail::CANCEL);
                $this->store($meeting, []);
            }

            return $this->result;
        }
        if ($meeting->status !== 'scheduled') {
            return $this->result;
        }

        $known = collect($known ?? []);
        $this->nextSequence($meeting);
        $repeats = $meeting->isRecurring();
        $one = collect([$meeting]);

        $sent = $this->send($current->diff($known), $one, MeetingInvitationMail::INVITE, $repeats);
        $kept = $current->intersect($known);
        if ($details || $rule) {
            // Each date of a repeating meeting is edited on its own in the
            // diary, so attendees' calendars only move that date too.
            $this->send($kept, $one, MeetingInvitationMail::UPDATE, $repeats && $rule);
        }
        $this->send($known->diff($current), $one, MeetingInvitationMail::CANCEL, $repeats);
        $this->remember($meeting, $kept->merge($sent));

        return $this->result;
    }

    /**
     * Call before or after deleting; dates of one series share one email.
     *
     * @param  Collection<int, Meeting>  $meetings
     * @return array{sent: int, failed: list<string>}
     */
    public function deleted(Collection $meetings): array
    {
        $this->reset();
        $meetings
            ->filter(fn (Meeting $meeting) => $this->canEmail($meeting) && $meeting->status === 'scheduled'
                && filled($meeting->invited_emails) && ! $this->isOver($meeting, false))
            ->each(fn (Meeting $meeting) => $meeting->invite_sequence++)
            ->sortBy('start_at')
            ->groupBy('calendar_uid')
            ->each(function (Collection $dates): void {
                $dates->flatMap(fn (Meeting $meeting) => $meeting->invited_emails)->unique()->each(fn (string $email) => $this->send(
                    collect([$email]),
                    $dates->filter(fn (Meeting $meeting) => in_array($email, $meeting->invited_emails, true))->values(),
                    MeetingInvitationMail::CANCEL,
                ));
            });

        return $this->result;
    }

    /** A sentence to show the organiser, or an empty string. */
    public static function summary(array $result): string
    {
        $text = $result['sent'] ? ' Emailing '.$result['sent'].' '.str('attendee')->plural($result['sent']).' now; allow a minute or two.' : '';

        return $text.($result['failed'] ? ' Could not email: '.implode(', ', array_unique($result['failed'])).'.' : '');
    }

    /** @return Collection<int, string> the addresses it went to */
    private function send(Collection $emails, Collection $meetings, string $kind, bool $series = false): Collection
    {
        return $emails->filter(function (string $email) use ($meetings, $kind, $series): bool {
            try {
                Mail::to($email)->send(new MeetingInvitationMail($meetings, null, $kind, $series, $email));
                $this->result['sent']++;

                return true;
            } catch (Throwable $exception) {
                // The meeting is saved either way; tell the organiser instead of failing.
                report($exception);
                $this->result['failed'][] = $email;

                return false;
            }
        })->values();
    }

    private function canEmail(Meeting $meeting): bool
    {
        return $meeting->copied_from_meeting_id === null && $meeting->isInternallyCreated() && $meeting->user !== null;
    }

    private function isOver(Meeting $meeting, bool $series = true): bool
    {
        if ($series && $meeting->isRecurring()) {
            return $meeting->recurrence_ends_at !== null && $meeting->recurrence_ends_at->copy()->endOfDay()->isPast();
        }

        return ($meeting->endsAt() ?? $meeting->startsAt()->addHour())->isPast();
    }

    private function nextSequence(Meeting $meeting): void
    {
        $this->storeQuietly($meeting, ['invite_sequence' => $meeting->invite_sequence + 1]);
    }

    private function remember(Meeting $meeting, Collection $emails): void
    {
        $this->store($meeting, $emails->unique()->values()->all());
        if ($meeting->isRecurring()) {
            // The series invitation covers these dates already.
            $meeting->recurrenceInstances()->where('calendar_uid', $meeting->calendar_uid)->where('start_at', '>', now())
                ->toBase()->update(['invited_emails' => json_encode($meeting->invited_emails)]);
        }
    }

    private function store(Meeting $meeting, array $emails): void
    {
        $this->storeQuietly($meeting, ['invited_emails' => $emails]);
    }

    /** Keeps updated_at, so a phone's offline edit is not seen as a conflict. */
    private function storeQuietly(Meeting $meeting, array $values): void
    {
        $meeting->forceFill($values);
        Meeting::query()->whereKey($meeting->id)->toBase()
            ->update(array_map(fn ($value) => is_array($value) ? json_encode($value) : $value, $values));
        $meeting->syncOriginalAttributes(array_keys($values));
    }

    private function copyAttendeesToComingDates(Meeting $meeting): void
    {
        $before = $meeting->getPrevious()['attendees'] ?? null;
        $meeting->recurrenceInstances()->where('start_at', '>', now())
            ->where(fn ($query) => $before === null ? $query->whereNull('attendees') : $query->where('attendees', $before))
            ->update(['attendees' => $meeting->attendees]);
    }

    private function reset(): void
    {
        $this->result = ['sent' => 0, 'failed' => []];
    }
}
