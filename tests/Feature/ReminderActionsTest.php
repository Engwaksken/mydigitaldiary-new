<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\DailyPlan;
use App\Models\DailyPlanItem;
use App\Models\DeviceToken;
use App\Models\Expense;
use App\Models\HealthCheckup;
use App\Models\Meeting;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Reminder;
use App\Models\User;
use App\Services\DailyPlannerTaskReminderService;
use App\Services\ProjectTaskReminderService;
use App\Services\ReminderCadenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A reminder says when its item is or was due, and can be finished or moved from there. */
class ReminderActionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-02-10 08:00:00'));
        $this->user = User::factory()->create(['subscription_status' => 'active', 'subscription_expires_at' => now()->addYear()]);
        $this->actingAs($this->user);
    }

    private function task(array $data = []): DailyPlanItem
    {
        $plan = DailyPlan::first() ?? DailyPlan::create(['user_id' => $this->user->id, 'plan_date' => '2027-02-10', 'title' => 'Plan']);
        $item = DailyPlanItem::create([
            'daily_plan_id' => $plan->id, 'title' => 'Call the bank', 'priority' => 'high',
            'start_time' => '09:00:00', 'end_time' => '09:45:00', 'repeat_type' => 'once',
            'reminder_enabled' => true, 'reminder_offset_minutes' => 0, ...$data,
        ]);
        app(DailyPlannerTaskReminderService::class)->sync($item, $this->user);

        return $item->fresh();
    }

    private function reminder(array $data = []): Reminder
    {
        return Reminder::create([
            'user_id' => $this->user->id, 'title' => 'Water the plants', 'frequency' => 'once',
            'next_run_at' => '2027-02-10 09:00:00', 'channel' => 'database', 'is_active' => true, 'alarm_enabled' => true, ...$data,
        ]);
    }

    private function nudge(string $type, int $id, int $index): Reminder
    {
        return Reminder::where('source_type', $type)->where('source_id', $id)
            ->where('source_signature', ReminderCadenceService::signature($id, $index))->sole();
    }

    private function activeFor(string $type, int $id): int
    {
        return Reminder::where('source_type', $type)->where('source_id', $id)->where('is_active', true)->count();
    }

    public function test_every_ring_of_a_task_shows_the_time_of_the_task(): void
    {
        $task = $this->task();

        // Rings at 8:30.
        $this->get(route('reminders.open', $this->nudge('daily_plan_item', $task->id, 0)))->assertOk()
            ->assertSee('Due Wed 10 Feb 2027, 9:00 AM')->assertSee('Mark as done')->assertSee('Reschedule');

        $this->travelTo(Carbon::parse('2027-02-10 09:30:00'));
        $this->get(route('reminders.open', $this->nudge('daily_plan_item', $task->id, 5)))->assertOk()
            ->assertSee('Was due Wed 10 Feb 2027, 9:00 AM');
        $this->get(route('reminders.index'))->assertOk()->assertSee('Was due Wed 10 Feb 2027, 9:00 AM');
    }

    public function test_notification_push_and_popup_carry_the_due_time_and_open_the_reminder(): void
    {
        config(['services.firebase.project_id' => 'demo']);
        Cache::put('fcm_access_token', 'token', 7200);
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'ok'])]);
        foreach (['android', 'web'] as $platform) {
            DeviceToken::create(['user_id' => $this->user->id, 'device_id' => $platform, 'fcm_token' => $platform, 'platform' => $platform]);
        }
        $task = $this->task();
        $reminder = $this->nudge('daily_plan_item', $task->id, 0);
        $open = route('reminders.open', ['reminder' => $reminder->id, 'due' => '2027-02-10T09:00']);

        $this->getJson(route('reminders.due-now'))->assertOk()
            ->assertJsonPath('0.due_label', 'Due Wed 10 Feb 2027, 9:00 AM')->assertJsonPath('0.open_url', $open);

        $this->travelTo(Carbon::parse('2027-02-10 08:30:10'));
        $this->artisan('reminders:send')->assertSuccessful();

        $data = $this->user->notifications()->sole()->data;
        $this->assertStringContainsString('Due Wed 10 Feb 2027, 9:00 AM.', $data['message']);
        $this->assertSame($open, $data['open_url']);

        $sent = Http::recorded(fn ($request) => str_contains($request->url(), 'fcm.googleapis.com'))
            ->map(fn ($pair) => $pair[0]->data()['message'])->keyBy('token');
        $this->assertSame($open, $sent['web']['data']['link']);
        // The installed app keeps the link it knows.
        $this->assertSame(url('/daily-planner'), $sent['android']['data']['link']);
        $this->assertArrayNotHasKey('web_link', $sent['android']['data']);

        $this->get($open)->assertOk();
        $this->assertSame(0, $this->user->unreadNotifications()->count());
    }

    public function test_task_can_be_done_from_its_reminder(): void
    {
        $task = $this->task();
        $reminder = $this->nudge('daily_plan_item', $task->id, 0);

        $this->post(route('reminders.complete', $reminder))->assertRedirect(route('reminders.index'))->assertSessionHas('success');

        $this->assertTrue($task->fresh()->is_completed);
        $this->get(route('reminders.index'))->assertOk();
        $this->assertSame(0, $this->activeFor('daily_plan_item', $task->id));
        $this->get(route('reminders.open', $reminder))->assertOk()->assertDontSee('Mark as done');
    }

    public function test_task_can_be_moved_from_its_reminder(): void
    {
        $task = $this->task(['reminder_offset_minutes' => 1440]);
        $reminder = Reminder::where('source_id', $task->id)->firstOrFail();

        $this->post(route('reminders.reschedule', $reminder), ['at' => '2027-02-10T14:30'])->assertSessionHasNoErrors();

        $task = $task->fresh('plan');
        $this->assertSame('2027-02-10', $task->plan->plan_date->toDateString());
        $this->assertSame('14:30', substr($task->start_time, 0, 5));
        $this->assertSame('15:15', substr($task->end_time, 0, 5));
        // A day's notice is impossible now, so it rings around the new time.
        $this->assertSame('2027-02-10 14:00:00', $this->nudge('daily_plan_item', $task->id, 0)->next_run_at->toDateTimeString());

        $this->post(route('reminders.reschedule', $reminder), ['at' => '2027-02-09T14:30'])->assertSessionHasErrors('at');
    }

    public function test_one_day_of_a_repeating_task_can_be_done_or_moved(): void
    {
        $task = $this->task(['repeat_type' => 'daily', 'repeat_interval' => 1, 'repeat_starts_on' => '2027-02-10']);
        $reminder = $this->nudge('daily_plan_item', $task->id, 0);

        $this->post(route('reminders.complete', $reminder), ['due' => '2027-02-10T09:00'])->assertSessionHas('success');
        $this->assertFalse($task->fresh()->is_completed);
        $this->assertTrue($task->occurrences()->sole()->is_completed);
        // Opening the list must not ring again for the day that is done.
        $this->get(route('reminders.index'))->assertOk();
        $this->assertSame('2027-02-11 08:30:00', $reminder->fresh()->next_run_at->toDateTimeString());

        $this->post(route('reminders.reschedule', $reminder), ['due' => '2027-02-11T09:00', 'at' => '2027-02-13T16:00'])->assertSessionHasNoErrors();
        $this->assertSame('2027-02-12 08:30:00', $reminder->fresh()->next_run_at->toDateTimeString());
        $moved = DailyPlanItem::with('plan')->latest('id')->first();
        $this->assertNotSame($task->id, $moved->id);
        $this->assertFalse($moved->isRecurring());
        $this->assertSame('2027-02-13', $moved->plan->plan_date->toDateString());
        $this->assertSame('daily', $task->fresh()->repeat_type);
    }

    public function test_opening_the_list_does_not_ring_overdue_items_again(): void
    {
        $task = $this->task();
        $daily = $this->task(['title' => 'Stretch', 'repeat_type' => 'daily', 'repeat_interval' => 1, 'repeat_starts_on' => '2027-02-10']);
        $project = ProjectTask::create([
            'project_id' => Project::create(['user_id' => $this->user->id, 'name' => 'Report', 'status' => 'planned'])->id,
            'user_id' => $this->user->id, 'title' => 'Draft', 'status' => 'todo', 'due_date' => '2027-02-10', 'due_time' => '09:00:00',
            'reminder_enabled' => true, 'reminder_offset_minutes' => 0, 'reminder_channel' => 'push',
        ]);
        app(ProjectTaskReminderService::class)->sync($project, $this->user);

        // Between the follow-ups, the one still to come stays as planned.
        $this->travelTo(Carbon::parse('2027-02-10 09:25:00'));
        $this->artisan('reminders:send');
        $this->get(route('reminders.index'))->assertOk();
        $this->assertSame(1, $this->activeFor('daily_plan_item', $task->id));
        $this->assertSame('2027-02-10 09:30:00', $this->nudge('daily_plan_item', $task->id, 5)->next_run_at->toDateTimeString());

        $this->travelTo(Carbon::parse('2027-02-10 11:00:00'));
        $this->artisan('reminders:send');
        $rung = $this->user->notifications()->count();
        $this->get(route('reminders.index'))->assertOk()->assertSee('Was due Wed 10 Feb 2027, 9:00 AM');
        Sanctum::actingAs($this->user);
        $this->getJson('/api/reminders')->assertOk();

        $this->travelTo(Carbon::parse('2027-02-10 11:30:00'));
        $this->artisan('reminders:send');
        $this->assertSame($rung, $this->user->notifications()->count());
        $this->assertSame(0, $this->activeFor('daily_plan_item', $task->id));
        $this->assertSame(0, $this->activeFor('project_task', $project->id));
        // The repeating task is set for tomorrow instead.
        $this->assertSame('2027-02-11 08:30:00', $this->nudge('daily_plan_item', $daily->id, 0)->next_run_at->toDateTimeString());
    }

    public function test_repeating_tasks_ring_the_next_day_without_opening_the_app(): void
    {
        $repeat = ['repeat_type' => 'daily', 'repeat_interval' => 1, 'repeat_starts_on' => '2027-02-10'];
        $task = $this->task($repeat);
        $night = $this->task(['title' => 'Medicine', 'start_time' => '00:15:00', 'end_time' => null, ...$repeat]);
        $ended = $this->task(['title' => 'Ended', 'repeat_ends_on' => '2027-02-10', ...$repeat]);
        $once = $this->task(['title' => 'Once']);
        $set = fn (string $time) => tap($this->travelTo(Carbon::parse($time)), fn () => $this->artisan('planner:set-repeating-reminders')->assertSuccessful());
        $next = fn (DailyPlanItem $item) => $this->nudge('daily_plan_item', $item->id, 0)->next_run_at->toDateTimeString();

        // While today's are still ringing nothing moves.
        $set('2027-02-10 08:35:00');
        $this->assertSame('2027-02-10 08:30:00', $next($task));

        // Too early for tomorrow: the missed day stays visible.
        $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));
        $this->artisan('reminders:send');
        $set('2027-02-10 10:35:00');
        $this->assertSame(0, $this->activeFor('daily_plan_item', $task->id));

        $set('2027-02-10 18:35:00');
        $this->assertSame('2027-02-10 23:45:00', $next($night));
        $this->assertSame(0, $this->activeFor('daily_plan_item', $task->id));

        $set('2027-02-11 03:35:00');
        $set('2027-02-11 04:35:00');
        $this->assertSame('2027-02-11 08:30:00', $next($task));
        $this->assertSame(6, $this->activeFor('daily_plan_item', $task->id));
        $this->assertSame(0, $this->activeFor('daily_plan_item', $ended->id));
        $this->assertSame(0, $this->activeFor('daily_plan_item', $once->id));

        $before = $this->user->notifications()->count();
        $this->travelTo(Carbon::parse('2027-02-11 08:30:05'));
        $this->artisan('reminders:send');
        $this->assertGreaterThan($before, $this->user->notifications()->count());
    }

    public function test_repeating_reminders_skip_finished_days_and_suspended_people(): void
    {
        $task = $this->task(['repeat_type' => 'daily', 'repeat_interval' => 1, 'repeat_starts_on' => '2027-02-10']);
        Reminder::query()->update(['is_active' => false]);
        $task->occurrences()->create(['user_id' => $this->user->id, 'occurrence_date' => '2027-02-11', 'is_completed' => true]);

        $this->travelTo(Carbon::parse('2027-02-11 04:35:00'));
        $this->artisan('planner:set-repeating-reminders');
        $this->assertSame(0, $this->activeFor('daily_plan_item', $task->id));

        $this->travelTo(Carbon::parse('2027-02-12 04:35:00'));
        $this->user->forceFill(['suspended_at' => now()])->save();
        $this->artisan('planner:set-repeating-reminders');
        $this->assertSame(0, $this->activeFor('daily_plan_item', $task->id));

        $this->user->forceFill(['suspended_at' => null])->save();
        $this->artisan('planner:set-repeating-reminders');
        $this->assertSame(6, $this->activeFor('daily_plan_item', $task->id));
    }

    public function test_project_task_can_be_moved_and_done(): void
    {
        $task = ProjectTask::create([
            'project_id' => Project::create(['user_id' => $this->user->id, 'name' => 'Report', 'status' => 'planned'])->id, 'user_id' => $this->user->id, 'title' => 'Draft', 'status' => 'todo', 'due_date' => '2027-02-10', 'due_time' => '10:00:00',
            'reminder_enabled' => true, 'reminder_offset_minutes' => 0, 'reminder_channel' => 'push',
        ]);
        app(ProjectTaskReminderService::class)->sync($task, $this->user);
        $reminder = $this->nudge('project_task', $task->id, 0);
        $this->assertSame('2027-02-10 09:30:00', $reminder->next_run_at->toDateTimeString());

        $this->post(route('reminders.reschedule', $reminder), ['at' => '2027-02-12T11:00'])->assertSessionHasNoErrors();
        $this->assertSame('2027-02-12', $task->fresh()->due_date->toDateString());
        $this->assertSame('2027-02-12 10:30:00', $reminder->fresh()->next_run_at->toDateTimeString());

        $this->post(route('reminders.complete', $reminder))->assertSessionHas('success');
        $this->assertSame('done', $task->fresh()->status);
        $this->assertSame(0, $this->activeFor('project_task', $task->id));
    }

    public function test_meeting_can_be_moved_and_done(): void
    {
        $meeting = Meeting::create([
            'user_id' => $this->user->id, 'title' => 'Board', 'start_at' => '2027-02-10 10:00:00', 'end_at' => '2027-02-10 11:00:00', 'status' => 'scheduled',
        ]);
        $reminder = $this->reminder([
            'source_type' => Meeting::class, 'source_id' => $meeting->id, 'next_run_at' => '2027-02-10 09:30:00',
            'source_signature' => ReminderCadenceService::signature($meeting->id, 0),
        ]);
        $this->get(route('reminders.open', $reminder))->assertSee('Due Wed 10 Feb 2027, 10:00 AM');

        $this->post(route('reminders.reschedule', $reminder), ['at' => '2027-02-11T15:00'])->assertSessionHasNoErrors();
        $this->assertSame('2027-02-11 15:00:00', $meeting->fresh()->start_at->toDateTimeString());
        $this->assertSame('2027-02-11 16:00:00', $meeting->fresh()->end_at->toDateTimeString());
        $this->assertSame(6, $this->activeFor(Meeting::class, $meeting->id));

        $this->post(route('reminders.complete', $reminder));
        $this->assertSame('completed', $meeting->fresh()->status);
        $this->assertSame(0, $this->activeFor(Meeting::class, $meeting->id));

        $synced = Meeting::create(['user_id' => $this->user->id, 'title' => 'Synced', 'start_at' => '2027-02-10 10:00:00', 'status' => 'scheduled', 'external_platform' => 'google']);
        $other = $this->reminder(['source_type' => Meeting::class, 'source_id' => $synced->id]);
        $this->post(route('reminders.reschedule', $other), ['at' => '2027-02-11T15:00'])->assertSessionHasErrors('at');
    }

    public function test_budget_is_marked_paid_once(): void
    {
        $budget = Budget::create([
            'user_id' => $this->user->id, 'category' => 'Rent', 'amount' => 500, 'period' => 'monthly',
            'month_year' => '2027-02', 'application_type' => 'expense', 'is_expensed' => false, 'applied_amount' => 0,
        ]);
        $reminder = $this->reminder(['source_type' => Budget::class, 'source_id' => $budget->id, 'source_signature' => Budget::REMINDER_SIGNATURE]);

        $this->get(route('reminders.open', $reminder))->assertSee('Mark as paid');
        $this->post(route('reminders.complete', $reminder));
        $this->post(route('reminders.complete', $reminder))->assertSessionHas('success', 'This was already done.');

        $this->assertTrue((bool) $budget->fresh()->is_expensed);
        $this->assertSame(1, Expense::count());
    }

    public function test_moving_a_checkup_keeps_one_reminder(): void
    {
        $checkup = HealthCheckup::create(['user_id' => $this->user->id, 'checkup_type' => 'Dental', 'checkup_date' => '2026-08-01 10:00:00', 'next_due_date' => '2027-02-12 10:00:00']);
        $this->artisan('checkups:create-reminders')->assertSuccessful();
        $reminder = Reminder::sole();
        $this->get(route('reminders.open', $reminder))->assertSee('Due Fri 12 Feb 2027, 10:00 AM');

        $this->post(route('reminders.reschedule', $reminder), ['at' => '2027-02-15T11:00'])->assertSessionHasNoErrors();
        $this->artisan('checkups:create-reminders')->assertSuccessful();

        $this->assertSame('2027-02-15 11:00:00', $checkup->fresh()->next_due_date->toDateTimeString());
        $this->assertSame('2027-02-14 11:00:00', Reminder::sole()->next_run_at->toDateTimeString());
    }

    public function test_plain_reminder_can_be_done_and_moved(): void
    {
        $reminder = $this->reminder();
        $this->post(route('reminders.reschedule', $reminder), ['at' => '2027-02-10T18:00'])->assertSessionHasNoErrors();
        $this->assertSame('2027-02-10 18:00:00', $reminder->fresh()->next_run_at->toDateTimeString());

        $this->travelTo(Carbon::parse('2027-02-10 18:00:05'));
        $this->artisan('reminders:send');
        $this->assertFalse($reminder->fresh()->is_active);
        $this->post(route('reminders.complete', $reminder));
        $this->assertNotNull($reminder->fresh()->completed_at);

        // A new time opens it again.
        $reminder->fresh()->update(['next_run_at' => '2027-02-11 09:00:00']);
        $this->assertNull($reminder->fresh()->completed_at);
    }

    public function test_repeating_reminder_keeps_its_schedule(): void
    {
        $reminder = $this->reminder(['frequency' => 'daily', 'next_run_at' => '2027-02-10 08:00:00']);
        $this->artisan('reminders:send');
        $this->assertSame('2027-02-11 08:00:00', $reminder->fresh()->next_run_at->toDateTimeString());

        // The notification still says today, and Done does not skip tomorrow.
        $this->travelTo(Carbon::parse('2027-02-10 08:20:00'));
        $this->get($this->user->notifications()->sole()->data['open_url'])->assertSee('Was due Wed 10 Feb 2027, 8:00 AM');
        $this->post(route('reminders.complete', $reminder), ['due' => '2027-02-10T08:00']);
        $this->assertSame('2027-02-11 08:00:00', $reminder->fresh()->next_run_at->toDateTimeString());

        $this->post(route('reminders.reschedule', $reminder), ['at' => '2027-02-10T12:00', 'due' => '2027-02-10T08:00'])->assertSessionHasNoErrors();
        $this->assertSame('2027-02-11 08:00:00', $reminder->fresh()->next_run_at->toDateTimeString());
        $this->assertSame('2027-02-10 12:00:00', Reminder::where('frequency', 'once')->sole()->next_run_at->toDateTimeString());
    }

    public function test_app_can_open_finish_and_move_a_reminder(): void
    {
        Sanctum::actingAs($this->user);
        $task = $this->task();
        $reminder = $this->nudge('daily_plan_item', $task->id, 0);

        $this->getJson('/api/reminders')->assertOk()->assertJsonPath('data.0.due_label', 'Due Wed 10 Feb 2027, 9:00 AM');
        $this->getJson("/api/reminders/{$reminder->id}/details")->assertOk()
            ->assertJsonPath('data.can_complete', true)->assertJsonPath('data.can_reschedule', true)
            ->assertJsonPath('data.due_at', Carbon::parse('2027-02-10 09:00')->toIso8601String());
        // The app sends the time in UTC; the diary runs on Kampala time.
        $this->postJson("/api/reminders/{$reminder->id}/reschedule", ['at' => '2027-02-10T12:00:00Z'])->assertOk();
        $this->assertSame('15:00', substr($task->fresh()->start_time, 0, 5));
        $this->postJson("/api/reminders/{$reminder->id}/complete")->assertOk()->assertJsonPath('message', 'Marked as done.');
        $this->assertTrue($task->fresh()->is_completed);
    }

    public function test_a_phone_alarm_shows_the_time_it_rang_for(): void
    {
        Sanctum::actingAs($this->user);
        $this->travelTo(Carbon::parse('2027-02-09 12:00:00'));
        $reminder = $this->reminder(['frequency' => 'daily', 'module' => Reminder::SEVERAL_TIMES_MODULE, 'next_run_at' => '2027-02-10 08:00:00']);
        $this->travelTo(Carbon::parse('2027-02-10 08:01:00'));
        $this->artisan('reminders:send');

        $this->getJson("/api/reminders/{$reminder->id}/details?just_rang=1")->assertJsonPath('data.due_label', 'Due Wed 10 Feb 2027, 8:00 AM');
        $this->getJson("/api/reminders/{$reminder->id}/details")->assertJsonPath('data.due_label', 'Due Thu 11 Feb 2027, 8:00 AM');
    }

    public function test_only_the_owner_can_use_a_reminder(): void
    {
        $reminder = $this->reminder();
        $this->actingAs(User::factory()->create());

        $this->get(route('reminders.open', $reminder))->assertRedirect(route('reminders.index'));
        $this->post(route('reminders.complete', $reminder))->assertNotFound();
        $this->post(route('reminders.reschedule', $reminder), ['at' => '2027-02-11T09:00'])->assertNotFound();
        $this->assertNull($reminder->fresh()->completed_at);
    }

    public function test_free_plan_cannot_change_premium_items_through_a_reminder(): void
    {
        $task = ProjectTask::create(['project_id' => Project::create(['user_id' => $this->user->id, 'name' => 'Report', 'status' => 'planned'])->id, 'user_id' => $this->user->id, 'title' => 'Draft', 'status' => 'todo', 'due_date' => '2027-02-10', 'due_time' => '10:00:00']);
        $reminder = $this->reminder(['source_type' => 'project_task', 'source_id' => $task->id]);
        $plain = $this->reminder();
        $this->user->forceFill(['subscription_status' => 'expired', 'subscription_expires_at' => now()->subDay(), 'trial_ends_at' => now()->subMonth()])->save();
        $this->actingAs($this->user->fresh());

        $this->get(route('reminders.open', $reminder))->assertOk()->assertSee('Premium feature')->assertDontSee('Mark as done');
        $this->post(route('reminders.complete', $reminder))->assertSessionHasErrors('reminder');
        $this->assertSame('todo', $task->fresh()->status);
        $this->post(route('reminders.complete', $plain))->assertSessionHasNoErrors();
        $this->assertNotNull($plain->fresh()->completed_at);
    }
}
