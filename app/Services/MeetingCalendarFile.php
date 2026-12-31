<?php

namespace App\Services;

use App\Models\Meeting;
use DateTimeZone;
use Illuminate\Support\Carbon;

/** Writes the .ics file that puts a meeting in Google, Outlook or Apple Calendar, moves it or takes it out. */
class MeetingCalendarFile
{
    public const REQUEST = 'REQUEST';
    public const CANCEL = 'CANCEL';

    private const DAYS = [1 => 'MO', 2 => 'TU', 3 => 'WE', 4 => 'TH', 5 => 'FR', 6 => 'SA', 7 => 'SU'];

    /**
     * @param  iterable<Meeting>  $meetings  rows of one calendar event (several only when cancelling a series' dates)
     * @param  bool  $series  the whole repeating meeting rather than one of its dates
     */
    public function make(iterable $meetings, string $method, bool $series = false, ?string $attendee = null): string
    {
        $events = [];
        $first = null;
        foreach ($meetings as $meeting) {
            $first ??= $meeting;
            array_push($events, ...$this->event($meeting, $method, $series, $attendee));
        }

        $lines = [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//My Digital Diary//Meetings//EN', 'CALSCALE:GREGORIAN', 'METHOD:'.$method,
            ...$this->timezone($first->timezone(), $first->startsAt()),
            ...$events,
            'END:VCALENDAR',
        ];

        return implode("\r\n", array_map($this->fold(...), $lines))."\r\n";
    }

    /** @return list<string> */
    private function event(Meeting $meeting, string $method, bool $series, ?string $attendee): array
    {
        $zone = $meeting->timezone();
        $time = fn (string $name, Carbon $at) => $name.';TZID='.$zone.':'.$at->format('Ymd\THis');
        $start = $series ? $meeting->occurrenceStartsAt() : $meeting->startsAt();
        $minutes = $meeting->end_at ? max(1, (int) $meeting->start_at->diffInMinutes($meeting->end_at)) : 60;
        $link = $meeting->inviteUrl();
        $organizer = $meeting->user;

        $lines = [
            'BEGIN:VEVENT',
            'UID:'.$meeting->calendar_uid,
            'SEQUENCE:'.(int) $meeting->invite_sequence,
            'DTSTAMP:'.now()->utc()->format('Ymd\THis\Z'),
            $time('DTSTART', $start),
            $time('DTEND', $start->copy()->addMinutes($minutes)),
            'SUMMARY:'.$this->text($meeting->title),
            'DESCRIPTION:'.$this->text(trim(($link ? "Join: {$link}\n\n" : '').mb_substr((string) $meeting->notes, 0, 2000))),
            'STATUS:'.($method === self::CANCEL ? 'CANCELLED' : 'CONFIRMED'),
        ];

        if ($series) {
            $lines[] = 'RRULE:'.$this->rule($meeting);
        } elseif ($meeting->occurrence_at) {
            $lines[] = $time('RECURRENCE-ID', $meeting->occurrenceStartsAt());
        }
        // A pasted video link stays behind the guest page, as in the email.
        $place = $meeting->safe_external_url ? $link : ($meeting->location ?: $link);
        if ($place) {
            $lines[] = 'LOCATION:'.$this->text($place);
        }
        if ($link) {
            $lines[] = 'URL:'.$link;
        }
        if ($organizer && filter_var($organizer->email, FILTER_VALIDATE_EMAIL)) {
            $lines[] = 'ORGANIZER;CN='.$this->parameter($organizer->name).':mailto:'.$organizer->email;
        }
        if ($attendee) {
            $lines[] = 'ATTENDEE;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:'.$attendee;
        }
        $lines[] = 'END:VEVENT';

        return $lines;
    }

    private function rule(Meeting $meeting): string
    {
        $rule = 'FREQ='.strtoupper($meeting->recurrence_frequency);
        $days = array_filter(array_map(fn ($day) => self::DAYS[(int) $day] ?? null, (array) $meeting->recurrence_days_of_week));
        if ($meeting->recurrence_frequency === 'weekly' && $days) {
            $rule .= ';BYDAY='.implode(',', $days);
        }
        if ($meeting->recurrence_ends_at) {
            $rule .= ';UNTIL='.Carbon::parse($meeting->recurrence_ends_at->format('Y-m-d').' 23:59:59', $meeting->timezone())->utc()->format('Ymd\THis\Z');
        }

        return $rule;
    }

    /** Outlook needs the zone spelled out, so list its clock changes around the meeting. */
    private function timezone(string $name, Carbon $around): array
    {
        $changes = (new DateTimeZone($name))->getTransitions($around->copy()->subYear()->timestamp, $around->copy()->addYears(3)->timestamp) ?: [];
        $lines = ['BEGIN:VTIMEZONE', 'TZID:'.$name];
        $previous = $changes[0]['offset'] ?? 0;

        foreach ($changes as $change) {
            $kind = $change['isdst'] ? 'DAYLIGHT' : 'STANDARD';
            array_push($lines, "BEGIN:{$kind}",
                'DTSTART:'.gmdate('Ymd\THis', $change['ts'] + $previous),
                'TZOFFSETFROM:'.$this->offset($previous),
                'TZOFFSETTO:'.$this->offset($change['offset']),
                'TZNAME:'.$change['abbr'],
                "END:{$kind}");
            $previous = $change['offset'];
        }
        $lines[] = 'END:VTIMEZONE';

        return $lines;
    }

    private function offset(int $seconds): string
    {
        return sprintf('%s%02d%02d', $seconds < 0 ? '-' : '+', intdiv(abs($seconds), 3600), intdiv(abs($seconds) % 3600, 60));
    }

    private function text(string $value): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\r", "\n"], ['\\\\', '\;', '\,', '\n', '\n', '\n'], $value);
    }

    private function parameter(string $value): string
    {
        return '"'.trim(preg_replace('/[\x00-\x1F"]+/', ' ', $value) ?? '').'"';
    }

    /** Lines may hold 75 bytes; longer ones continue on the next line after a space. */
    private function fold(string $line): string
    {
        $out = '';
        while (strlen($line) > 73) {
            $part = mb_strcut($line, 0, 73, 'UTF-8');
            $out .= $part."\r\n ";
            $line = substr($line, strlen($part));
        }

        return $out.$line;
    }
}
