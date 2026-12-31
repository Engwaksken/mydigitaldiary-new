<?php

namespace App\Http\Controllers;

use App\Models\Meeting;
use App\Services\MeetingCalendarFile;
use Illuminate\Http\Response;

/** The page behind an invitation's link: no account needed, the secret link is the key. */
class GuestMeetingController extends Controller
{
    public function show(string $token): Response
    {
        $meeting = $this->meeting($token)->nextDate();

        return response()->view('meetings.guest', ['meeting' => $meeting, 'token' => $token])
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private');
    }

    public function calendar(string $token, MeetingCalendarFile $calendar): Response
    {
        $meeting = $this->meeting($token);
        abort_if($meeting->status === 'cancelled', 404);

        return response($calendar->make([$meeting], MeetingCalendarFile::REQUEST, $meeting->isRecurring()), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="meeting.ics"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function meeting(string $token): Meeting
    {
        $meeting = Meeting::query()->with('user')->where('join_token', $token)->firstOrFail();
        abort_if($meeting->user === null || $meeting->user->isSuspended() || ! $meeting->isInternallyCreated(), 404);
        $meeting->ensureInviteKeys();

        return $meeting;
    }
}
