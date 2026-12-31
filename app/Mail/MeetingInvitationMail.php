<?php

namespace App\Mail;

use App\Models\Meeting;
use App\Services\MeetingCalendarFile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Collection;

/**
 * Invites one attendee, or tells them a meeting changed or was cancelled.
 * Attendees are plain email addresses, not necessarily registered users.
 * Everything is worked out here and kept as text, so a queued email about a
 * deleted meeting can still be sent.
 */
class MeetingInvitationMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public const INVITE = 'invite';
    public const UPDATE = 'update';
    public const CANCEL = 'cancel';

    /** Has its own scheduled worker in routes/console.php, so no other worker is needed. */
    public const QUEUE = 'meeting-invitations';

    public int $tries = 3;

    public int $backoff = 60;

    /** @var array<string, mixed> */
    public array $details;

    public string $calendar;

    /** @param Meeting|Collection<int, Meeting> $meetings several only for cancelled dates of one series */
    public function __construct(Meeting|Collection $meetings, ?string $organizerName = null, public string $kind = self::INVITE, bool $series = false, ?string $attendee = null)
    {
        $this->onQueue(self::QUEUE);
        $meetings = $meetings instanceof Meeting ? collect([$meetings]) : $meetings;
        /** @var Meeting $meeting */
        $meeting = $meetings->first();
        $meeting->ensureInviteKeys();
        $organizer = $meeting->user;

        $this->details = [
            'title' => self::plain($meeting->title),
            'organizer' => self::plain($organizerName ?? (string) $organizer?->name),
            'reply_to' => filter_var($organizer?->email, FILTER_VALIDATE_EMAIL) ? $organizer->email : null,
            'when' => $meetings->map(fn (Meeting $item) => $item->whenText())->all(),
            'repeats' => $series ? $meeting->repeatText() : null,
            'location' => $meeting->safe_external_url ? null : self::plain((string) $meeting->location),
            'video' => $meeting->videoUrl() !== null,
            'invite_url' => $kind === self::CANCEL ? null : $meeting->inviteUrl(),
            'diary_url' => $kind === self::CANCEL ? null : $meeting->diary_join_url,
            'notes' => str_replace('](', '] (', trim((string) $meeting->notes)),
        ];
        $this->calendar = app(MeetingCalendarFile::class)->make($meetings, $this->method(), $series, $attendee);
    }

    public function build()
    {
        $prefix = [self::INVITE => 'Meeting invitation', self::UPDATE => 'Meeting changed', self::CANCEL => 'Meeting cancelled'][$this->kind];
        if ($this->details['reply_to']) {
            $this->replyTo($this->details['reply_to'], $this->details['organizer']);
        }

        return $this->subject($prefix.': '.$this->details['title'])
            ->markdown('emails.meeting-invitation')
            ->attachData($this->calendar, 'meeting.ics', ['mime' => 'text/calendar; charset=UTF-8; method='.$this->method()]);
    }

    private function method(): string
    {
        return $this->kind === self::CANCEL ? MeetingCalendarFile::CANCEL : MeetingCalendarFile::REQUEST;
    }

    /** One line, and no typed-in Markdown links dressed up as ours. */
    private static function plain(string $value): string
    {
        return str_replace('](', '] (', str($value)->squish()->toString());
    }
}
