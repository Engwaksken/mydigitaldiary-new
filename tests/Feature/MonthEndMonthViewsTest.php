<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** On the 31st, choosing a shorter month must open that month, not the one after it. */
class MonthEndMonthViewsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-31 10:00:00'));
        $this->user = User::factory()->create([
            'subscription_status' => 'active',
            'trial_ends_at' => now()->addYear(),
        ]);
    }

    public function test_budgets_step_to_the_months_either_side(): void
    {
        $this->actingAs($this->user)->get('/budgets?budget_month=2026-11')->assertOk()
            ->assertViewHas('selectedMonth', '2026-11')
            ->assertViewHas('previousMonth', '2026-10')
            ->assertViewHas('nextMonth', '2026-12')
            ->assertSee('budget_month=2026-10', false)
            ->assertSee('budget_month=2026-12', false)
            ->assertDontSee('budget_month=2027-01', false);
    }

    public function test_monthly_review_opens_the_chosen_month_on_web_and_app(): void
    {
        $this->actingAs($this->user)->get(route('monthly-review', ['month' => '2026-02']))->assertOk()
            ->assertViewHas('selectedMonth', '2026-02');

        Sanctum::actingAs($this->user);
        $february = $this->getJson('/api/monthly-review?month=2026-02')->assertOk()->json('data');
        $this->assertStringContainsString('February 2026', json_encode($february));
    }

    public function test_list_calendar_opens_the_chosen_month(): void
    {
        $this->actingAs($this->user)->get('/education-plans?cal_month=2026-11')->assertOk()
            ->assertViewHas('calendar', fn (array $calendar) => $calendar['month']->format('Y-m') === '2026-11'
                && $calendar['prevMonth'] === '2026-10'
                && $calendar['nextMonth'] === '2026-12');
    }
}
