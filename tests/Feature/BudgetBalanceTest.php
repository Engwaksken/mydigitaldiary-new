<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetBalanceTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['subscription_status' => 'active', 'subscription_expires_at' => now()->addMonth()])->save();

        return $user;
    }

    private function item(User $user, float $amount, float $spent = 0, array $extra = []): Budget
    {
        $budget = Budget::create($extra + [
            'user_id' => $user->id, 'category' => 'Rent', 'amount' => $amount, 'period' => 'monthly',
            'month_year' => now()->format('Y-m'), 'application_type' => 'expense', 'is_expensed' => false,
        ]);
        if ($spent > 0) {
            Expense::create([
                'user_id' => $user->id, 'budget_id' => $budget->id, 'category' => 'Rent',
                'amount' => $spent, 'spent_at' => now()->toDateString(),
            ]);
        }

        return $budget;
    }

    public function test_a_part_paid_item_shows_its_balance_until_it_is_ticked(): void
    {
        $user = $this->user();
        $budget = $this->item($user, 500000, 200000);

        $this->actingAs($user)->get(route('budgets.index'))->assertOk()
            ->assertSee('pm-budget-left', false)
            ->assertSee('Part paid')
            ->assertSee(format_money(300000))
            ->assertSee(format_short_money(300000));

        $ticked = $this->postJson(route('budgets.expense-status', $budget->id), ['is_expensed' => true])->assertOk();
        $this->assertStringNotContainsString('pm-budget-left', $ticked->json('balance_html'));
        $this->assertStringContainsString(format_money(0), $ticked->json('month_balance_html'));

        // Unticking removes only the automatic expense, not the part payment.
        $unticked = $this->postJson(route('budgets.expense-status', $budget->id), ['is_expensed' => false])->assertOk();
        $this->assertStringContainsString(format_money(300000), $unticked->json('balance_html'));
    }

    public function test_untouched_items_show_no_balance_and_overspending_does(): void
    {
        $user = $this->user();
        $this->item($user, 1000);
        $this->actingAs($user)->get(route('budgets.index'))->assertOk()->assertDontSee('pm-budget-left', false);

        $this->item($user, 1000, 1500);
        $this->get(route('budgets.index'))->assertOk()->assertSee('is-over', false);
    }

    public function test_a_ticked_debt_payment_counts_as_spent(): void
    {
        $user = $this->user();
        $budget = $this->item($user, 1000, 0, [
            'application_type' => 'debt_payment', 'is_expensed' => true, 'applied_amount' => 1000,
        ]);

        $this->assertEquals(0.0, $budget->appendSpending()->remaining_amount);
    }

    public function test_short_amounts_keep_their_zeros(): void
    {
        foreach (['950' => '950', '10000' => '10K', '1234567' => '1.23M', '20000000' => '20M', '999999' => '1M', '2500000000' => '2.5B'] as $amount => $short) {
            $this->assertStringEndsWith(' '.$short, format_short_money($amount));
        }
    }
}
