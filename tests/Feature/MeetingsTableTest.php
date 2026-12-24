<?php

namespace Tests\Feature;

use App\Models\Meeting;
use App\Models\Reminder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class MeetingsTableTest extends TestCase
{
    use RefreshDatabase;

    private function subscriber(): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'subscription_status' => 'active',
            'subscription_expires_at' => now()->addMonth(),
        ])->save();

        return $user;
    }

    public function test_external_meeting_link_shows_as_view_not_the_full_url(): void
    {
        $user = $this->subscriber();
        $url = 'https://us02web.zoom.us/j/81234567890?pwd=averyveryverylongpasswordtoken';

        Meeting::create([
            'user_id' => $user->id,
            'title' => 'Synced call',
            'start_at' => now()->addDay(),
            'location' => $url,
            'status' => 'scheduled',
            // Imported from a calendar, so it isn't joinable through the diary.
            'calendar_provider' => 'google',
            'external_event_id' => 'evt-123',
        ]);

        $html = $this->actingAs($user)->get(route('meetings.index'))->assertOk()->getContent();

        $this->assertStringContainsString('title="View meeting link"', $html);
        // Neither printed as cell text nor linked to directly.
        $this->assertStringNotContainsString(\Illuminate\Support\Str::limit($url, 34), $html);
        $this->assertStringNotContainsString('href="' . e($url) . '"', $html);
    }

    public function test_owner_rows_have_record_meeting_in_the_row_menu(): void
    {
        $user = $this->subscriber();
        $meeting = Meeting::create([
            'user_id' => $user->id,
            'title' => 'Weekly sync',
            'start_at' => now()->addDay(),
            'status' => 'scheduled',
        ]);

        $this->actingAs($user)
            ->get(route('meetings.index'))
            ->assertOk()
            ->assertSee(route('meetings.notes', $meeting->id) . '#record-meeting', false)
            ->assertSee('Record meeting', false)
            ->assertDontSee('title="Record meeting"', false);
    }

    public function test_only_past_due_meetings_get_the_complete_checkbox(): void
    {
        $user = $this->subscriber();
        Meeting::create([
            'user_id' => $user->id,
            'title' => 'Overdue review',
            'start_at' => now()->subHours(2),
            'status' => 'scheduled',
        ]);
        Meeting::create([
            'user_id' => $user->id,
            'title' => 'Future planning',
            'start_at' => now()->addDay(),
            'status' => 'scheduled',
        ]);
        Meeting::create([
            'user_id' => $user->id,
            'title' => 'Finished retro',
            'start_at' => now()->subDay(),
            'status' => 'completed',
            'meeting_status' => 'completed',
        ]);

        $html = $this->actingAs($user)->get(route('meetings.index'))->assertOk()->getContent();

        $this->assertStringContainsString('aria-label="Mark past meeting completed: Overdue review"', $html);
        $this->assertStringNotContainsString('aria-label="Mark past meeting completed: Future planning"', $html);
        $this->assertStringNotContainsString('aria-label="Mark past meeting completed: Finished retro"', $html);
    }

    public function test_meetings_page_exposes_day_week_and_month_filters(): void
    {
        $html = $this->actingAs($this->subscriber())
            ->get(route('meetings.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('<option value="daily"', $html);
        $this->assertStringContainsString('<option value="weekly"', $html);
        $this->assertStringContainsString('<option value="monthly"', $html);
        $this->assertStringContainsString('Today', $html);
        $this->assertStringContainsString('This week', $html);
        $this->assertStringContainsString('This month', $html);
        $this->assertStringContainsString('aria-label="Filter meetings by date"', $html);
        $this->assertStringContainsString(route('meetings.index', ['period' => 'daily']), $html);
        $this->assertStringContainsString(route('meetings.index', ['period' => 'weekly']), $html);
        $this->assertStringContainsString(route('meetings.index', ['period' => 'monthly']), $html);
    }

    public function test_happening_now_prefers_an_active_meeting_over_one_that_has_ended(): void
    {
        $user = $this->subscriber();
        Meeting::create([
            'user_id' => $user->id,
            'title' => 'Already ended',
            'start_at' => now()->subHours(2),
            'end_at' => now()->subHour(),
            'status' => 'scheduled',
        ]);
        Meeting::create([
            'user_id' => $user->id,
            'title' => 'Currently active',
            'start_at' => now()->subMinutes(20),
            'end_at' => now()->addMinutes(20),
            'status' => 'scheduled',
        ]);

        $html = $this->actingAs($user)->get(route('meetings.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Happening now', $html);
        $this->assertStringContainsString('Currently active', $html);
    }

    public function test_past_meeting_is_not_shown_as_happening_now_when_a_future_meeting_exists(): void
    {
        $user = $this->subscriber();
        Meeting::create([
            'user_id' => $user->id,
            'title' => 'WITU Staff Meeting',
            'start_at' => now()->subDays(22)->setTime(8, 0),
            'end_at' => now()->subDays(22)->setTime(9, 0),
            'status' => 'scheduled',
        ]);
        Meeting::create([
            'user_id' => $user->id,
            'title' => 'Incoming meeting',
            'start_at' => now()->addHour(),
            'end_at' => now()->addHours(2),
            'status' => 'scheduled',
        ]);

        $html = $this->actingAs($user)->get(route('meetings.index'))->assertOk()->getContent();
        preg_match('/<section[^>]*aria-label="Nearest meeting"[^>]*>.*?<\/section>/s', $html, $nearestSection);

        $this->assertNotEmpty($nearestSection);
        $this->assertStringContainsString('Incoming meeting', $nearestSection[0]);
        $this->assertStringNotContainsString('WITU Staff Meeting', $nearestSection[0]);
        $this->assertStringContainsString('Next meeting', $html);
        $this->assertStringNotContainsString('Happening now', $html);
    }

    public function test_due_reminder_for_completed_meeting_is_deactivated_without_sending(): void
    {
        $user = $this->subscriber();
        $meeting = Meeting::create([
            'user_id' => $user->id,
            'title' => 'Finished meeting',
            'start_at' => now()->subHour(),
            'status' => 'completed',
        ]);
        $reminder = Reminder::create([
            'user_id' => $user->id,
            'title' => 'Meeting: Finished meeting',
            'frequency' => 'once',
            'next_run_at' => now()->subMinute(),
            'channel' => 'database',
            'is_active' => true,
            'source_type' => Meeting::class,
            'source_id' => $meeting->id,
        ]);
        $followUp = Reminder::create([
            'user_id' => $user->id,
            'title' => 'Meeting follow-up: Finished meeting',
            'frequency' => 'once',
            'next_run_at' => now()->addMinutes(10),
            'channel' => 'database',
            'is_active' => true,
            'source_type' => Meeting::class,
            'source_id' => $meeting->id,
        ]);

        Artisan::call('reminders:send');

        $this->assertFalse($reminder->fresh()->is_active);
        $this->assertFalse($followUp->fresh()->is_active, 'completing the source cancels its future follow-ups too');
        $this->assertDatabaseMissing('notifications', [
            'notifiable_id' => $user->id,
            'type' => \App\Notifications\ReminderNotification::class,
        ]);
    }
}
