<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Feedback;
use App\Models\Note;
use App\Models\Reminder;
use App\Models\User;
use App\Notifications\ReminderNotification;
use App\Notifications\SubscriptionExpiredWeeklyReminderNotification;
use App\Notifications\SubscriptionTrialReminderNotification;
use App\Notifications\SubscriptionWinBackNotification;
use App\Services\FreeTierAccess;
use App\Services\TrialConversionReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class FreePlanRetentionTest extends TestCase
{
    use RefreshDatabase;

    private function expiredUser(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'subscription_status' => 'expired',
            'trial_ends_at' => now()->subDays(3),
        ], $attributes));
    }

    public function test_expired_user_is_on_the_free_plan_and_can_view_premium_data(): void
    {
        $user = $this->expiredUser();
        Expense::create(['user_id' => $user->id, 'category' => 'Food', 'amount' => 15000, 'spent_at' => now()->toDateString()]);

        $this->assertTrue(app(FreeTierAccess::class)->isOnFreePlan($user));

        $this->actingAs($user)->get(route('expenses.index'))->assertOk();
    }

    public function test_free_plan_keeps_notes_and_reminders_writable(): void
    {
        $user = $this->expiredUser();

        $this->actingAs($user)
            ->post(route('notes.store'), ['title' => 'Still my diary'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('notes', ['user_id' => $user->id, 'title' => 'Still my diary']);

        $this->actingAs($user)
            ->post(route('reminders.store'), [
                'title' => 'Pay rent',
                'frequency' => 'once',
                'next_run_at' => now()->addDay()->toDateTimeString(),
                'channel' => 'database',
            ])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('reminders', ['user_id' => $user->id, 'title' => 'Pay rent']);
    }

    public function test_free_plan_blocks_creating_premium_data_with_a_clear_message(): void
    {
        $user = $this->expiredUser();

        $this->actingAs($user)->get(route('expenses.create'))
            ->assertRedirect(route('subscription.show'));

        $this->actingAs($user)->post(route('expenses.store'), ['title' => 'Taxi', 'amount' => 5000])
            ->assertRedirect(route('subscription.show'))
            ->assertSessionHas('error', FreeTierAccess::DENIED_MESSAGE);

        $this->assertDatabaseMissing('expenses', ['user_id' => $user->id]);
    }

    public function test_suspended_user_gets_no_free_plan(): void
    {
        $user = $this->expiredUser(['suspended_at' => now()]);

        $this->assertFalse(app(FreeTierAccess::class)->isOnFreePlan($user));
        $this->actingAs($user)->get(route('notes.index'))->assertRedirect();
    }

    public function test_reminders_keep_firing_after_the_trial_ends(): void
    {
        $user = $this->expiredUser();
        Reminder::create([
            'user_id' => $user->id,
            'title' => 'Call mum',
            'frequency' => 'once',
            'next_run_at' => now()->subMinute(),
            'channel' => 'database',
            'is_active' => true,
        ]);

        Artisan::call('reminders:send');

        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $user->id,
            'type' => ReminderNotification::class,
        ]);
    }

    public function test_win_back_grants_a_one_time_free_week(): void
    {
        Notification::fake();
        $user = $this->expiredUser();
        Note::create(['user_id' => $user->id, 'title' => 'Old note']);
        $paying = User::factory()->create(['subscription_status' => 'active', 'subscription_expires_at' => now()->addMonth()]);

        $this->artisan('subscriptions:win-back', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('expired', $user->fresh()->subscription_status);

        $this->artisan('subscriptions:win-back', ['--days' => 7])->assertSuccessful();

        $user->refresh();
        $this->assertTrue($user->hasActiveAccess());
        $this->assertTrue($user->trial_ends_at->greaterThan(now()->addDays(6)));
        Notification::assertSentTo($user, SubscriptionWinBackNotification::class, fn ($n) => $n->days === 7 && $n->usageSentence === '1 note');
        Notification::assertNotSentTo($paying, SubscriptionWinBackNotification::class);
    }

    public function test_win_back_is_only_offered_once(): void
    {
        $user = $this->expiredUser();

        $this->artisan('subscriptions:win-back')->assertSuccessful();
        $user->refresh()->forceFill(['subscription_status' => 'expired', 'trial_ends_at' => now()->subDay()])->save();
        $this->artisan('subscriptions:win-back')->assertSuccessful();

        $this->assertSame('expired', $user->fresh()->subscription_status);
        $this->assertSame(1, $user->notifications()->where('type', SubscriptionWinBackNotification::class)->count());
    }

    public function test_trial_and_expired_emails_show_what_the_user_has_built(): void
    {
        $user = $this->expiredUser();
        Note::create(['user_id' => $user->id, 'title' => 'One']);
        Note::create(['user_id' => $user->id, 'title' => 'Two']);

        $trial = (new SubscriptionTrialReminderNotification(3, 'Monthly', '2 notes'))->toMail($user)->render();
        $this->assertStringContainsString('2 notes', (string) $trial);
        $this->assertStringContainsString('free plan', (string) $trial);

        Notification::fake();
        $this->artisan('subscriptions:send-expired-weekly-reminder')->assertSuccessful();
        Notification::assertSentTo($user, SubscriptionExpiredWeeklyReminderNotification::class, function ($n) use ($user) {
            return str_contains((string) $n->toMail($user)->render(), '2 notes');
        });
    }

    public function test_exit_survey_is_shown_to_free_plan_users_and_saved_as_feedback(): void
    {
        $user = $this->expiredUser();

        $this->actingAs($user)->get(route('subscription.show'))->assertSee('data-testid="exit-survey"', false);

        $this->actingAs($user)
            ->post(route('subscription.exit-survey'), ['reason' => 'price', 'details' => 'Weekly payments would help'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('feedback', [
            'user_id' => $user->id,
            'subject' => 'Why I have not subscribed: It costs too much for me',
            'message' => 'Weekly payments would help',
        ]);
        $this->actingAs($user)->get(route('subscription.show'))->assertDontSee('data-testid="exit-survey"', false);
    }

    public function test_dashboard_shows_the_getting_started_checklist(): void
    {
        $user = User::factory()->create(['subscription_status' => 'trial', 'trial_ends_at' => now()->addDays(10)]);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-testid="getting-started"', false)
            ->assertSee('Set your first reminder');
    }

    public function test_new_user_is_sent_to_getting_started_once_per_session(): void
    {
        $user = User::factory()->needsOnboarding()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('onboarding.show'));
        $this->actingAs($user)->get(route('dashboard'))->assertOk();
    }

    public function test_older_or_onboarded_users_are_not_sent_to_getting_started(): void
    {
        $old = User::factory()->needsOnboarding()->create(['created_at' => now()->subDays(20)]);
        $done = User::factory()->create();

        $this->actingAs($old)->get(route('dashboard'))->assertOk();
        $this->actingAs($done)->get(route('dashboard'))->assertOk();
    }

    public function test_admin_trial_conversion_report_groups_users_by_usage(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $idle = $this->expiredUser();
        $active = $this->expiredUser();
        foreach (range(1, 12) as $i) {
            Note::create(['user_id' => $active->id, 'title' => 'Note '.$i]);
        }
        Feedback::create(['user_id' => $idle->id, 'category' => 'general', 'subject' => 'Why I have not subscribed: It costs too much for me', 'message' => 'x', 'status' => 'new']);

        $this->actingAs($admin)->get(route('admin.trial-conversion'))
            ->assertOk()
            ->assertSee('Never used it (0 items)')
            ->assertSee('It costs too much for me');

        $report = app(TrialConversionReport::class)->build();
        $buckets = collect($report['buckets'])->keyBy('label');
        $this->assertSame(1, $buckets['Never used it (0 items)']['users']);
        $this->assertSame(1, $buckets['Used it (10-49 items)']['users']);
        $this->assertSame(['It costs too much for me' => 1], $report['reasons']);
    }
}
