<?php

namespace Tests\Feature;

use App\Mail\MeetingInvitationMail;
use App\Models\Meeting;
use App\Models\Reminder;
use App\Models\User;
use App\Services\MeetingCalendarFile;
use App\Services\RecurringMeetingService;
use App\Services\ReminderActionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MeetingInvitationsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-02-08 08:00:00'));
        $this->owner = User::factory()->create(['name' => 'Olive Owner', 'email' => 'olive@example.com', 'subscription_status' => 'active']);
        Mail::fake();
    }

    private function form(array $extra = []): array
    {
        return $extra + [
            'title' => 'Budget review', 'start_at' => '2027-02-10T09:00', 'end_at' => '2027-02-10T10:00',
            'attendees' => 'ann@example.com, ben@example.com', 'status' => 'scheduled', 'video_call' => '1', 'notes' => 'Bring receipts',
        ];
    }

    private function create(array $extra = []): Meeting
    {
        $this->actingAs($this->owner)->post(route('meetings.store'), $this->form($extra))->assertSessionHasNoErrors()->assertRedirect();

        return Meeting::query()->oldest('id')->firstOrFail();
    }

    private function edit(Meeting $meeting, array $extra): Meeting
    {
        $this->actingAs($this->owner)->put(route('meetings.update', $meeting), $this->form($extra))->assertSessionHasNoErrors()->assertRedirect();

        return $meeting->refresh();
    }

    /** @return list<string> "kind address" for everything mailed since the last call */
    private function mailed(): array
    {
        $rows = Mail::queued(MeetingInvitationMail::class)->map(fn ($mail) => $mail->kind.' '.$mail->to[0]['address'])->sort()->values()->all();
        Mail::fake();

        return $rows;
    }

    private function unfold(string $ics): string
    {
        return str_replace("\r\n ", '', $ics);
    }

    public function test_creating_a_meeting_makes_a_room_and_invites_everyone_with_a_link_that_needs_no_account(): void
    {
        $meeting = $this->create();
        $mail = Mail::queued(MeetingInvitationMail::class)->first();
        $html = $mail->render();
        $this->assertSame(['invite ann@example.com', 'invite ben@example.com'], $this->mailed());
        $this->assertSame(['ann@example.com', 'ben@example.com'], $meeting->invited_emails);

        $url = $meeting->inviteUrl();
        foreach (['Budget review', 'Olive Owner', 'Wed, 10 Feb 2027, 9:00 AM - 10:00 AM', 'Bring receipts', $url] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('ben@example.com', $html);
        $this->assertStringNotContainsString($meeting->video_room, $html);

        auth()->logout();
        $this->get($url)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Olive Owner invited you to')->assertSee('https://meet.jit.si/'.$meeting->video_room)
            ->assertDontSee('ann@example.com')->assertDontSee('olive@example.com');
        $this->get('/meet/'.str_repeat('a', 32))->assertNotFound();
        $this->assertStringNotContainsString($meeting->join_token, $meeting->video_room);
        $this->assertArrayNotHasKey('join_token', $meeting->toArray());
        $this->assertArrayNotHasKey('video_room', $meeting->toArray());
    }

    public function test_calendar_file_has_the_right_time_zone_and_safe_text(): void
    {
        $this->owner->forceFill(['timezone' => 'Europe/London'])->save();
        $meeting = $this->create(['title' => 'Plan; budget, 2027 '.str_repeat('é', 60), 'start_at' => '2027-07-10T09:00', 'end_at' => '2027-07-10T09:30']);
        $ics = app(MeetingCalendarFile::class)->make([$meeting], 'REQUEST', false, 'ann@example.com');

        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
        $flat = $this->unfold($ics);
        foreach ([
            'METHOD:REQUEST', 'DTSTART;TZID=Europe/London:20270710T090000', 'DTEND;TZID=Europe/London:20270710T093000',
            'SUMMARY:Plan\; budget\, 2027 '.str_repeat('é', 60), 'ORGANIZER;CN="Olive Owner":mailto:olive@example.com',
            'RSVP=TRUE:mailto:ann@example.com', "BEGIN:DAYLIGHT\r\nDTSTART:20270328T010000\r\nTZOFFSETFROM:+0000\r\nTZOFFSETTO:+0100",
        ] as $expected) {
            $this->assertStringContainsString($expected, $flat);
        }
        $this->assertStringNotContainsString('ben@example.com', $flat);
        $this->get(route('meetings.guest.calendar', $meeting->join_token))->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=UTF-8');
    }

    public function test_changes_reach_only_the_people_they_affect(): void
    {
        $meeting = $this->create();
        $this->mailed();

        $this->edit($meeting, ['notes' => 'New agenda']);
        $this->assertSame([], $this->mailed());

        $this->edit($meeting, ['start_at' => '2027-02-11T09:00', 'end_at' => '2027-02-11T10:00', 'attendees' => 'ann@example.com, cy@example.com']);
        $this->assertSame(['cancel ben@example.com', 'invite cy@example.com', 'update ann@example.com'], $this->mailed());
        $room = $meeting->refresh()->video_room;
        $this->assertSame(['ann@example.com', 'cy@example.com'], $meeting->invited_emails);
        $this->assertSame(1, $meeting->invite_sequence);

        $this->edit($meeting, ['start_at' => '2027-02-11T09:00', 'end_at' => '2027-02-11T10:00', 'attendees' => 'ann@example.com, cy@example.com', 'status' => 'cancelled']);
        $this->assertSame(['cancel ann@example.com', 'cancel cy@example.com'], $this->mailed());
        $this->get($meeting->inviteUrl())->assertOk()->assertSee('has been cancelled')->assertDontSee($room);
    }

    public function test_deleting_cancels_future_meetings_but_past_ones_stay_quiet(): void
    {
        $meeting = $this->create();
        $past = $this->create(['title' => 'Old', 'start_at' => '2027-02-01T09:00', 'end_at' => '2027-02-01T10:00']);
        $this->assertSame(['invite ann@example.com', 'invite ben@example.com'], $this->mailed());

        $this->delete(route('meetings.bulk-destroy'), ['ids' => Meeting::pluck('id')->all()])->assertSessionHas('success', '2 Meetings deleted. Emailing 2 attendees now; allow a minute or two.');
        $mail = Mail::queued(MeetingInvitationMail::class)->first();
        $this->assertStringContainsString('METHOD:CANCEL', $mail->calendar);
        $this->assertStringContainsString('UID:'.$meeting->calendar_uid, $this->unfold($mail->calendar));
        $this->assertStringContainsString('Cancelled: Budget review', $mail->render());
        $this->assertSame(['cancel ann@example.com', 'cancel ben@example.com'], $this->mailed());
        $this->get('/meet/'.$meeting->join_token)->assertNotFound();
    }

    public function test_repeating_meetings_are_one_calendar_series_and_one_date_can_move(): void
    {
        $parent = $this->create(['attendees' => 'ann@example.com', 'recurrence_frequency' => 'weekly', 'recurrence_days_of_week' => '3', 'recurrence_ends_at' => '2027-03-31']);
        $mail = Mail::queued(MeetingInvitationMail::class)->first();
        $this->assertSame(['invite ann@example.com'], $this->mailed());
        $this->assertStringContainsString('RRULE:FREQ=WEEKLY;BYDAY=WE;UNTIL=20270331T205959Z', $this->unfold($mail->calendar));
        $this->assertStringContainsString('Weekly on Wed until 31 Mar 2027', $mail->render());

        $dates = $parent->recurrenceInstances()->orderBy('start_at')->get();
        $this->assertSame(7, $dates->count());
        $this->assertSame(['09:00'], $dates->map(fn ($date) => $date->start_at->format('H:i'))->unique()->all());
        $this->assertSame([$parent->calendar_uid], $dates->pluck('calendar_uid')->unique()->all());
        $this->assertSame(['ann@example.com'], $dates[0]->invited_emails);
        $this->assertSame($parent->video_room, $dates[0]->video_room);

        $this->edit($dates[0], ['attendees' => 'ann@example.com', 'start_at' => '2027-02-18T14:00', 'end_at' => '2027-02-18T15:00']);
        $ics = $this->unfold(Mail::queued(MeetingInvitationMail::class)->sole()->calendar);
        $this->assertStringContainsString('RECURRENCE-ID;TZID=Africa/Kampala:20270217T090000', $ics);
        $this->assertStringContainsString('DTSTART;TZID=Africa/Kampala:20270218T140000', $ics);
        $this->assertStringNotContainsString('RRULE', $ics);
        $this->assertSame(['update ann@example.com'], $this->mailed());

        // Someone added to the series can open every coming date.
        $this->edit($parent, ['attendees' => 'ann@example.com, dee@example.com', 'recurrence_frequency' => 'weekly', 'recurrence_days_of_week' => '3', 'recurrence_ends_at' => '2027-03-31']);
        $this->assertSame(['invite dee@example.com'], $this->mailed());
        $this->assertSame('ann@example.com, dee@example.com', $dates[3]->refresh()->attendees);

        // The invitation's link moves on to the next date.
        $this->travelTo(Carbon::parse('2027-02-20 08:00:00'));
        $this->get($parent->inviteUrl())->assertOk()->assertSee('24 Feb 2027');

        $this->actingAs($this->owner)->delete(route('meetings.bulk-destroy'), ['ids' => Meeting::pluck('id')->all()]);
        $this->assertSame(['cancel ann@example.com', 'cancel dee@example.com'], $this->mailed());
    }

    public function test_older_series_join_their_calendar_event_when_topped_up(): void
    {
        $parent = Meeting::create(['user_id' => $this->owner->id, 'title' => 'Old series', 'start_at' => '2027-02-10 09:00:00', 'status' => 'scheduled', 'recurrence_frequency' => 'daily']);
        $child = Meeting::create(['user_id' => $this->owner->id, 'title' => 'Old series', 'start_at' => '2027-02-11 09:00:00', 'status' => 'scheduled', 'recurrence_parent_id' => $parent->id]);

        app(RecurringMeetingService::class)->generateUpcoming($parent);
        $this->assertSame($parent->calendar_uid, $child->refresh()->calendar_uid);
        $this->assertSame('2027-02-11 09:00:00', $child->occurrence_at->toDateTimeString());

        // Moving the last date does not shift the ones added after it.
        $last = $parent->recurrenceInstances()->orderByDesc('start_at')->first();
        $last->update(['start_at' => $last->start_at->copy()->addDays(2)->setTime(16, 0)]);
        $child->delete();
        app(RecurringMeetingService::class)->generateUpcoming($parent);
        $this->assertSame($last->occurrence_at->copy()->addDay()->toDateTimeString(), $parent->recurrenceInstances()->orderByDesc('id')->first()->start_at->toDateTimeString());
    }

    public function test_the_phone_app_sends_invitations_too(): void
    {
        Sanctum::actingAs($this->owner);
        $data = ['title' => 'From phone', 'start_at' => '2027-02-10T09:00:00', 'attendees' => 'ann@example.com', 'status' => 'scheduled'];

        // Off unless chosen; build 6 of the app does not send the setting at all.
        $this->postJson('/api/meetings', ['title' => 'No video', 'attendees' => null] + $data)->assertCreated()->assertJsonPath('video_call', false);
        $created = $this->postJson('/api/meetings', ['video_call' => true] + $data)->assertCreated()->assertJsonPath('video_call', true)->assertJsonPath('invitations.sent', 1);
        $meeting = Meeting::findOrFail($created->json('id'));
        $this->assertSame($meeting->inviteUrl(), $created->json('invite_url'));
        $this->assertSame(['invite ann@example.com'], $this->mailed());
        $this->getJson('/api/meetings')->assertOk()->assertJsonFragment(['invite_url' => $meeting->inviteUrl()])->assertJsonMissingPath('data.0.join_token');

        $room = $meeting->video_room;
        $this->putJson("/api/meetings/{$meeting->id}", ['start_at' => '2027-02-10T11:00:00'] + $data)->assertOk()->assertJsonPath('video_call', true);
        $this->assertSame($room, $meeting->refresh()->video_room);
        $this->assertSame(['update ann@example.com'], $this->mailed());

        $this->putJson("/api/meetings/{$meeting->id}", ['start_at' => '2027-02-10T11:00:00', 'video_call' => false, 'location' => 'Room B'] + $data)->assertJsonPath('video_call', false);
        $this->mailed();
        $this->deleteJson("/api/meetings/{$meeting->id}")->assertOk();
        $this->assertSame(['cancel ann@example.com'], $this->mailed());

        $this->postJson('/api/meetings', ['location' => 'Room B'] + $data)->assertJsonPath('video_call', false);
        $many = collect(range(1, 101))->map(fn ($i) => "p{$i}@example.com")->implode(',');
        $this->postJson('/api/meetings', ['attendees' => $many] + $data)->assertJsonValidationErrorFor('attendees');
    }

    public function test_moving_a_meeting_from_its_reminder_tells_attendees(): void
    {
        $meeting = $this->create();
        $this->mailed();
        $reminder = Reminder::create([
            'user_id' => $this->owner->id, 'module' => 'meeting', 'title' => 'Budget review', 'frequency' => 'once', 'channel' => 'in_app',
            'next_run_at' => '2027-02-10 08:30:00', 'is_active' => true, 'alarm_enabled' => true, 'source_type' => Meeting::class, 'source_id' => $meeting->id,
        ]);

        app(ReminderActionService::class)->reschedule($reminder, $this->owner, Carbon::parse('2027-02-12 15:00:00'));
        $this->assertSame('2027-02-12 15:00:00', $meeting->refresh()->start_at->toDateTimeString());
        $this->assertSame(['update ann@example.com', 'update ben@example.com'], $this->mailed());
    }

    public function test_copies_and_calendar_imports_never_email_and_a_failed_email_is_reported(): void
    {
        $meeting = $this->create();
        $ann = User::factory()->create(['email' => 'ann@example.com', 'subscription_status' => 'active']);
        $this->mailed();
        $this->actingAs($ann)->post(route('meetings.add-to-calendar', $meeting));
        $copy = Meeting::where('user_id', $ann->id)->sole();
        $this->assertSame($meeting->inviteUrl(), $copy->inviteUrl());
        $this->put(route('meetings.update', $copy), $this->form(['title' => 'Mine']));
        $this->delete(route('meetings.destroy', $copy));
        Meeting::create(['user_id' => $this->owner->id, 'title' => 'Zoom', 'start_at' => '2027-02-10 09:00:00', 'status' => 'scheduled', 'attendees' => 'ann@example.com', 'external_platform' => 'zoom', 'external_id' => '1'])->delete();
        $this->assertSame([], $this->mailed());

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('Mail server is down'));
        $this->actingAs($this->owner)->post(route('meetings.store'), $this->form(['title' => 'Still saved']))
            ->assertSessionHas('success', 'Meeting created. Could not email: ann@example.com, ben@example.com.');
        $this->assertSame([], Meeting::where('title', 'Still saved')->sole()->invited_emails);
    }

    public function test_the_hosts_own_link_is_used_instead_of_a_room_and_pages_show_the_controls(): void
    {
        $meeting = $this->create(['location' => 'https://zoom.example.test/j/1']);
        $this->assertNull($meeting->video_room);
        $this->assertStringNotContainsString('zoom.example.test', $this->unfold(Mail::queued(MeetingInvitationMail::class)->first()->calendar));
        $this->get($meeting->inviteUrl())->assertSee('https://zoom.example.test/j/1');

        $room = $this->create(['title' => 'With room']);
        $room = Meeting::where('title', 'With room')->sole();
        $this->get(route('meetings.join', $room))->assertOk()->assertSee('Start video call')->assertSee($room->inviteUrl())->assertSee('Copy link')
            ->assertSee('id="record-with-call"', false);
        $ann = User::factory()->create(['email' => 'ann@example.com']);
        $this->actingAs($ann)->get(route('meetings.join', $room))->assertOk()->assertSee('Join video call')->assertDontSee('Record this meeting')->assertDontSee('record-with-call');
        $this->actingAs($this->owner);
        $this->get(route('meetings.index'))->assertOk()->assertSee('Create a video link')->assertSee('Join meeting')->assertSee('paste a Google Meet or Zoom link');

        // Off by default, and choosing nothing makes no room.
        $this->assertSame('0', (new Meeting)->video_call);
        $this->create(['title' => 'Unset', 'video_call' => null]);
        $this->assertNull(Meeting::where('title', 'Unset')->sole()->video_room);
    }

    public function test_a_meeting_link_decides_how_it_is_recorded(): void
    {
        $room = $this->create();
        $pasted = $this->meetingNamed('Pasted', ['location' => 'https://meet.google.com/abc', 'video_call' => '0']);
        $inPerson = $this->meetingNamed('In person', ['location' => 'Room B', 'video_call' => '0']);
        $synced = Meeting::create(['user_id' => $this->owner->id, 'title' => 'Zoom', 'start_at' => '2027-02-10 09:00:00', 'status' => 'scheduled', 'location' => 'https://zoom.example.test/j/1', 'external_platform' => 'zoom', 'external_id' => '1']);

        foreach ([[$room, 'online'], [$pasted, 'online'], [$synced, 'online'], [$inPerson, 'physical']] as [$meeting, $mode]) {
            $this->get(route('meetings.notes', $meeting))->assertOk()
                ->assertSee('data-mode="'.$mode.'"', false)->assertDontSee('What kind of meeting is this?');
        }
        $this->get(route('meetings.join', $inPerson))->assertOk()->assertSee('Record this meeting')->assertDontSee('id="record-with-call"', false);
    }

    public function test_the_scheduler_sends_waiting_invitations_and_leaves_other_jobs(): void
    {
        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        config(['queue.default' => 'database', 'mail.default' => 'array']);
        \Illuminate\Support\Facades\DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
        $this->create();
        $waiting = fn (string $queue) => \Illuminate\Support\Facades\DB::table('jobs')->where('queue', $queue)->count();
        $sent = fn () => Mail::mailer('array')->getSymfonyTransport()->messages();
        $invited = Meeting::sole()->attendeeEmails();
        $this->assertSame($invited->count(), $waiting(MeetingInvitationMail::QUEUE));
        $this->assertCount(0, $sent());

        $command = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->pluck('command')->sole(fn ($line) => str_contains((string) $line, 'queue:work'));
        \Illuminate\Support\Facades\Artisan::call(substr($command, strpos($command, 'queue:work')));

        $this->assertSame([0, 1], [$waiting(MeetingInvitationMail::QUEUE), $waiting('default')]);
        $this->assertEqualsCanonicalizing($invited->all(), $sent()->map(fn ($mail) => $mail->getEnvelope()->getRecipients()[0]->getAddress())->all());
        $this->assertStringContainsString('meeting.ics', $sent()->first()->toString());
    }

    private function meetingNamed(string $title, array $extra): Meeting
    {
        $this->create(['title' => $title] + $extra);

        return Meeting::where('title', $title)->sole();
    }
}
