<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Reminder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BudgetReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-10 09:00:00');
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
    }

    private function data(array $data = []): array
    {
        return [
            'category' => 'Rent', 'amount' => 500000, 'period' => 'monthly', 'month_year' => '2027-02',
            'reminder_at' => '2027-02-25 08:00:00', 'reminder_frequency' => 'once', ...$data,
        ];
    }

    private function budget(array $data = []): Budget
    {
        return Budget::findOrFail($this->postJson('/api/budgets', $this->data($data))->assertCreated()->json('id'));
    }

    public function test_budget_is_saved_with_its_reminder(): void
    {
        $budget = $this->budget();

        $reminder = Reminder::sole();
        $this->assertSame('Budget: Rent', $reminder->title);
        $this->assertStringContainsString('500,000', $reminder->message);
        $this->assertSame('2027-02-25 08:00:00', $reminder->next_run_at->toDateTimeString());
        $this->assertTrue($reminder->is_active);
        $this->assertSame($this->user->id, $reminder->user_id);

        $this->getJson('/api/budgets?month=2027-02')->assertOk()
            ->assertJsonPath('data.0.reminder.id', $reminder->id)
            ->assertJsonPath('data.0.reminder.frequency', 'once');

        // Changing it keeps the same reminder.
        $this->putJson("/api/budgets/{$budget->id}", $this->data([
            'category' => 'House rent', 'reminder_at' => '2027-02-26T05:00:00Z', 'reminder_frequency' => 'monthly',
        ]))->assertOk()->assertJsonPath('reminder.frequency', 'monthly');
        $changed = Reminder::sole();
        $this->assertSame($reminder->id, $changed->id);
        $this->assertSame('Budget: House rent', $changed->title);
        $this->assertTrue($changed->next_run_at->equalTo(Carbon::parse('2027-02-26T05:00:00Z')));

        $this->putJson("/api/budgets/{$budget->id}", $this->data(['reminder_at' => null]))
            ->assertOk()->assertJsonPath('reminder', null);
        $this->assertSame(0, Reminder::count());
    }

    public function test_reminder_is_optional_and_older_clients_leave_it_alone(): void
    {
        $this->budget(['reminder_at' => null]);
        $this->assertSame(0, Reminder::count());

        $budget = $this->budget(['category' => 'Food']);
        $old = $this->data(['category' => 'Food', 'amount' => 700000]);
        unset($old['reminder_at'], $old['reminder_frequency']);
        $this->putJson("/api/budgets/{$budget->id}", $old)->assertOk();

        $this->assertStringContainsString('700,000', Reminder::sole()->message);
        $this->postJson('/api/budgets', $this->data(['reminder_frequency' => 'hourly']))->assertUnprocessable();
    }

    public function test_paying_stops_the_reminder_and_undoing_brings_it_back(): void
    {
        $budget = $this->budget();
        $url = "/api/budgets/{$budget->id}/expense-status";

        $this->postJson($url, ['is_expensed' => true])->assertOk();
        $this->assertFalse(Reminder::sole()->is_active);

        $this->postJson($url, ['is_expensed' => false])->assertOk();
        $this->assertTrue(Reminder::sole()->is_active);

        // Editing a paid budget undoes and repeats the payment.
        $this->postJson($url, ['is_expensed' => true])->assertOk();
        $this->putJson("/api/budgets/{$budget->id}", $this->data(['is_expensed' => true]))->assertOk();
        $this->assertFalse(Reminder::sole()->is_active);
    }

    public function test_it_is_sent_when_due_and_repeats(): void
    {
        $this->budget(['reminder_frequency' => 'monthly']);

        Carbon::setTestNow('2027-02-25 08:00:30');
        $this->artisan('reminders:send')->assertSuccessful();

        $this->assertSame(1, $this->user->notifications()->count());
        $this->assertSame('2027-03-25 08:00:00', Reminder::sole()->next_run_at->toDateTimeString());
    }

    public function test_deleting_the_budget_removes_the_reminder(): void
    {
        $budget = $this->budget();
        $other = $this->budget(['category' => 'Food']);

        $this->deleteJson("/api/budgets/{$budget->id}")->assertOk();
        $this->assertSame($other->id, (int) Reminder::sole()->source_id);

        // A bulk delete skips the model, so the sender must notice.
        Budget::query()->delete();
        Carbon::setTestNow('2027-02-25 08:00:30');
        $this->artisan('reminders:send')->assertSuccessful();
        $this->assertSame(0, $this->user->notifications()->count());
        $this->assertFalse(Reminder::sole()->is_active);
    }

    public function test_time_that_passed_before_syncing_does_not_reject_the_budget(): void
    {
        $this->budget(['reminder_at' => '2027-02-09 08:00:00']);
        $this->assertSame(0, Reminder::count());

        $this->budget(['category' => 'Food', 'reminder_at' => '2027-02-09 08:00:00', 'reminder_frequency' => 'weekly']);
        $this->assertSame('2027-02-16 08:00:00', Reminder::sole()->next_run_at->toDateTimeString());
    }

    public function test_duplicated_month_gets_its_own_reminder(): void
    {
        $this->budget();
        $this->budget(['category' => 'Food', 'reminder_frequency' => 'weekly']);
        $this->budget(['category' => 'Water', 'reminder_frequency' => 'monthly']);
        $this->postJson('/api/budgets/duplicate-month', ['source_month' => '2027-02', 'target_month' => '2027-03'])
            ->assertCreated();

        $times = Budget::where('month_year', '2027-03')->get()
            ->mapWithKeys(fn (Budget $budget) => [$budget->category => $budget->reminder->next_run_at->toDateTimeString()])
            ->all();
        $this->assertSame(['Rent' => '2027-03-25 08:00:00', 'Food' => '2027-03-04 08:00:00', 'Water' => '2027-03-25 08:00:00'], $times);
        $this->assertSame(6, Reminder::count());
    }
}
