<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Expense;
use App\Models\PersonalGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Spec: goals and budget integration, P0 acceptance tests (AT numbers). */
class GoalBudgetLinkTest extends TestCase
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

    private function goal(array $data = []): PersonalGoal
    {
        $id = $this->postJson('/api/personal-goals', [
            'module' => 'education', 'title' => 'School fees', 'status' => 'not_started', 'priority' => 'high',
            'target_value' => 1800000, 'tracking_metric' => 'spending', ...$data,
        ])->assertCreated()->json('id');

        return PersonalGoal::findOrFail($id);
    }

    private function budget(array $data = []): array
    {
        return $this->postJson('/api/budgets', $this->budgetData($data))->assertCreated()->json();
    }

    private function budgetData(array $data = []): array
    {
        return ['category' => 'Term 1 fees', 'amount' => 450000, 'period' => 'monthly', 'month_year' => '2027-02', ...$data];
    }

    private function expense(array $data = [], int $status = 201): array
    {
        return $this->postJson('/api/expenses', $this->expenseData($data))->assertStatus($status)->json();
    }

    private function expenseData(array $data = []): array
    {
        return ['category' => 'Fees', 'amount' => 450000, 'spent_at' => '2027-02-01', ...$data];
    }

    private function actual(PersonalGoal $goal): float
    {
        return (float) $goal->fresh()->current_value;
    }

    public function test_at01_budget_without_a_goal_is_unaffected(): void
    {
        $budget = $this->budget();
        $this->assertNull($budget['personal_goal_id']);

        $expense = $this->expense(['budget_id' => $budget['id']]);
        $this->assertNull($expense['personal_goal_id']);
        $this->assertNull($expense['goal_link_source']);
    }

    public function test_at02_at03_budgets_are_planned_funding_not_progress(): void
    {
        $goal = $this->goal();
        $fees = $this->budget(['personal_goal_id' => $goal->id]);
        $this->budget(['personal_goal_id' => $goal->id, 'category' => 'Shopping', 'amount' => 150000]);
        $this->assertSame($goal->id, $fees['personal_goal']['id']);

        $this->getJson("/api/personal-goals/{$goal->id}/funding")->assertOk()
            ->assertJsonPath('data.planned', 600000)
            ->assertJsonPath('data.actual', 0)
            ->assertJsonPath('data.coverage', 600000)
            ->assertJsonPath('data.unfunded', 1200000);

        // The worked example in section 14 of the spec.
        $this->expense(['budget_id' => $fees['id']]);
        $this->getJson("/api/personal-goals/{$goal->id}/funding")
            ->assertJsonPath('data.actual', 450000)
            ->assertJsonPath('data.remaining', 1350000)
            ->assertJsonPath('data.budget_used_percent', 75)
            ->assertJsonPath('data.coverage', 600000)
            ->assertJsonPath('data.budgets.1.remaining_amount', 0);
        $this->assertSame(25, $goal->fresh()->progress_percent);
        $this->getJson("/api/budgets?personal_goal_id={$goal->id}")->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_at05_at09_expense_inherits_the_goal_and_counts_once(): void
    {
        $goal = $this->goal();
        $budget = $this->budget(['personal_goal_id' => $goal->id]);
        // An older app: no goal fields at all.
        $expense = $this->expense(['budget_id' => $budget['id']]);

        $this->assertSame($goal->id, $expense['personal_goal_id']);
        $this->assertSame('inherited', $expense['goal_link_source']);
        $this->assertSame(1, Expense::count());
        $this->assertSame(450000.0, $this->actual($goal));

        $this->putJson("/api/expenses/{$expense['id']}", $this->expenseData(['amount' => 400000]))->assertOk();
        $this->assertSame(400000.0, $this->actual($goal));
        $this->getJson("/api/budgets/{$budget['id']}")->assertJsonPath('spent_amount', 400000);

        $this->deleteJson("/api/expenses/{$expense['id']}")->assertOk();
        $this->assertSame(0.0, $this->actual($goal));
        $this->getJson("/api/budgets/{$budget['id']}")->assertJsonPath('spent_amount', 0);
    }

    public function test_at06_an_explicit_goal_or_no_goal_overrides_the_budget(): void
    {
        $budgetGoal = $this->goal();
        $other = $this->goal(['title' => 'Other']);
        $budget = $this->budget(['personal_goal_id' => $budgetGoal->id]);

        $manual = $this->expense(['budget_id' => $budget['id'], 'amount' => 100, 'personal_goal_id' => $other->id, 'goal_link_source' => 'manual']);
        $none = $this->expense(['budget_id' => $budget['id'], 'amount' => 50, 'personal_goal_id' => null]);

        $this->assertSame('manual', $manual['goal_link_source']);
        $this->assertSame('none', $none['goal_link_source']);
        $this->assertSame([0.0, 100.0], [$this->actual($budgetGoal), $this->actual($other)]);
        $this->getJson("/api/budgets/{$budget['id']}")->assertJsonPath('spent_amount', 150);

        // An older app moving either expense to another budget keeps the choice.
        $second = $this->budget(['personal_goal_id' => $budgetGoal->id]);
        foreach ([$manual, $none] as $row) {
            $this->putJson("/api/expenses/{$row['id']}", $this->expenseData(['budget_id' => $second['id'], 'amount' => 10]))->assertOk();
        }
        $this->assertSame([0.0, 10.0], [$this->actual($budgetGoal), $this->actual($other)]);
    }

    public function test_at07_at08_relinking_a_budget_leaves_history_alone(): void
    {
        $first = $this->goal();
        $second = $this->goal(['title' => 'Second']);
        $budget = $this->budget(['personal_goal_id' => $first->id]);
        $old = $this->expense(['budget_id' => $budget['id'], 'amount' => 100, 'personal_goal_id' => $first->id, 'goal_link_source' => 'inherited']);

        $this->putJson("/api/budgets/{$budget['id']}", $this->budgetData(['personal_goal_id' => $second->id]))->assertOk();
        // Editing the old expense resends its snapshot; that is not a conflict.
        $this->putJson("/api/expenses/{$old['id']}", $this->expenseData(['budget_id' => $budget['id'], 'amount' => 120,
            'personal_goal_id' => $first->id, 'goal_link_source' => 'inherited']))->assertOk();
        $this->expense(['budget_id' => $budget['id'], 'amount' => 30]);
        $this->assertSame([120.0, 30.0], [$this->actual($first), $this->actual($second)]);

        // Leaving the key out keeps the link; null removes it.
        $this->putJson("/api/budgets/{$budget['id']}", $this->budgetData())->assertOk()->assertJsonPath('personal_goal_id', $second->id);
        $this->putJson("/api/budgets/{$budget['id']}", $this->budgetData(['personal_goal_id' => null]))->assertOk()->assertJsonPath('personal_goal_id', null);
        $this->assertNull($this->expense(['budget_id' => $budget['id'], 'amount' => 1])['personal_goal_id']);
        $this->assertSame([120.0, 30.0], [$this->actual($first), $this->actual($second)]);
    }

    public function test_a_stale_inherited_goal_is_a_conflict(): void
    {
        $first = $this->goal();
        $budget = $this->budget(['personal_goal_id' => $this->goal(['title' => 'Second'])->id]);

        $body = $this->expense(['budget_id' => $budget['id'], 'personal_goal_id' => $first->id, 'goal_link_source' => 'inherited'], 409);
        $this->assertTrue($body['conflict']);
        $this->assertSame(0, Expense::count());
    }

    public function test_paid_tick_counts_once_and_keeps_its_goal_when_edited(): void
    {
        $first = $this->goal();
        $second = $this->goal(['title' => 'Second']);
        $budget = $this->budget(['personal_goal_id' => $first->id, 'amount' => 1000]);
        $this->expense(['budget_id' => $budget['id'], 'amount' => 300]);

        $paid = fn (bool $on) => $this->postJson("/api/budgets/{$budget['id']}/expense-status", ['is_expensed' => $on])->assertOk();
        $paid(true);
        $this->assertSame(1000.0, $this->actual($first));

        $this->putJson("/api/budgets/{$budget['id']}", $this->budgetData(['amount' => 1200, 'is_expensed' => true, 'personal_goal_id' => $second->id]))->assertOk();
        $this->assertSame([1200.0, 0.0], [$this->actual($first), $this->actual($second)]);

        // Another expense shrinks the automatic one; its goal still stands.
        $this->expense(['budget_id' => $budget['id'], 'amount' => 200, 'personal_goal_id' => null]);
        $this->assertSame([1000.0, 0.0], [$this->actual($first), $this->actual($second)]);

        $paid(false);
        $this->assertSame([300.0, 0.0], [$this->actual($first), $this->actual($second)]);
    }

    public function test_a_rejected_budget_edit_does_not_undo_its_payment(): void
    {
        $budget = $this->budget(['is_expensed' => true]);

        $this->putJson("/api/budgets/{$budget['id']}", $this->budgetData(['personal_goal_id' => 999, 'is_expensed' => true]))
            ->assertStatus(422)->assertJsonValidationErrors('personal_goal_id');
        $this->assertTrue(Budget::findOrFail($budget['id'])->is_expensed);
        $this->assertSame(1, Expense::count());
    }

    public function test_at13_at30_other_goals_keep_their_own_progress(): void
    {
        $savings = $this->goal(['module' => 'savings', 'tracking_metric' => null, 'target_value' => 1000, 'current_value' => 400]);
        $budget = $this->budget(['personal_goal_id' => $savings->id, 'amount' => 200]);
        $this->expense(['budget_id' => $budget['id'], 'amount' => 200]);

        $this->assertSame(400.0, $this->actual($savings));
        $this->assertSame(40, $savings->fresh()->progress_percent);
        $this->getJson("/api/personal-goals/{$savings->id}/funding")
            ->assertJsonPath('data.spent', 200)->assertJsonPath('data.actual', 400);
    }

    public function test_at24_money_never_completes_a_count_goal(): void
    {
        $goal = $this->goal(['module' => 'projects', 'tracking_metric' => 'manual', 'target_value' => 5, 'current_value' => 2]);
        $budget = $this->budget(['personal_goal_id' => $goal->id]);
        $this->expense(['budget_id' => $budget['id']]);

        $this->assertSame([2.0, 40, 'not_started'], [$this->actual($goal), $goal->fresh()->progress_percent, $goal->fresh()->status === 'completed' ? 'completed' : 'not_started']);
        $this->getJson("/api/personal-goals/{$goal->id}/funding")
            ->assertJsonPath('data.target', null)->assertJsonPath('data.suggested.monthly', null);
    }

    public function test_switching_to_spending_keeps_earlier_progress_as_opening(): void
    {
        $goal = $this->goal(['tracking_metric' => null, 'target_value' => 1000, 'current_value' => 250]);
        $this->expense(['amount' => 100, 'personal_goal_id' => $goal->id]);
        $this->assertSame(250.0, $this->actual($goal));

        $form = ['module' => 'education', 'title' => 'School fees', 'status' => 'in_progress', 'priority' => 'high', 'target_value' => 1000];
        $this->putJson("/api/personal-goals/{$goal->id}", [...$form, 'current_value' => 250, 'tracking_metric' => 'spending'])->assertOk();
        $this->assertSame(350.0, $this->actual($goal));

        // The form sends the shown value back; it must not be added again.
        $this->putJson("/api/personal-goals/{$goal->id}", [...$form, 'current_value' => 999])->assertOk();
        $this->assertSame(350.0, $this->actual($goal));
        $this->assertSame(35, $goal->fresh()->progress_percent);
    }

    public function test_reaching_the_target_completes_and_a_reversal_reopens(): void
    {
        $goal = $this->goal(['target_value' => 100]);
        $expense = $this->expense(['amount' => 130, 'personal_goal_id' => $goal->id]);
        $this->assertSame('completed', $goal->fresh()->status);
        $this->assertSame(130.0, $this->actual($goal));

        $this->postJson('/api/expenses/bulk-delete', ['ids' => [$expense['id']]])->assertOk();
        $this->assertSame(['in_progress', 0, 0.0], [$goal->fresh()->status, $goal->fresh()->progress_percent, $this->actual($goal)]);
    }

    public function test_at16_other_users_goals_are_rejected_like_missing_ones(): void
    {
        $theirs = $this->goal();
        $me = User::factory()->create();
        Sanctum::actingAs($me);

        $forged = $this->postJson('/api/budgets', $this->budgetData(['personal_goal_id' => $theirs->id]))->assertStatus(422)->json();
        $missing = $this->postJson('/api/budgets', $this->budgetData(['personal_goal_id' => 99999]))->assertStatus(422)->json();
        $this->assertSame($missing, $forged);
        $this->expense(['personal_goal_id' => $theirs->id], 422);
        $this->getJson("/api/personal-goals/{$theirs->id}/funding")->assertNotFound();
        $this->getJson("/api/personal-goals/options?include[]={$theirs->id}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/budgets?personal_goal_id={$theirs->id}")->assertJsonCount(0, 'data');
    }

    public function test_at21_goals_in_use_are_not_deleted_and_archived_ones_take_no_new_links(): void
    {
        $goal = $this->goal();
        $budget = $this->budget(['personal_goal_id' => $goal->id]);
        $expense = $this->expense(['budget_id' => $budget['id']]);

        $this->deleteJson("/api/personal-goals/{$goal->id}")->assertStatus(422);
        $this->postJson('/api/personal-goals/bulk-delete', ['ids' => [$goal->id]])->assertStatus(422);
        $this->postJson("/api/personal-goals/{$goal->id}/archive")->assertOk();

        $this->postJson('/api/budgets', $this->budgetData(['personal_goal_id' => $goal->id]))->assertStatus(422);
        $this->assertNull($this->expense(['budget_id' => $budget['id']])['personal_goal_id']);
        // Existing links survive edits.
        $this->putJson("/api/budgets/{$budget['id']}", $this->budgetData(['personal_goal_id' => $goal->id]))->assertOk();
        $this->assertSame($goal->id, Expense::findOrFail($expense['id'])->personal_goal_id);

        // Deleting the budget keeps the expense and its goal.
        $this->deleteJson("/api/budgets/{$budget['id']}")->assertOk();
        $this->assertSame([null, $goal->id], array_values(Expense::findOrFail($expense['id'])->only(['budget_id', 'personal_goal_id'])));

        $unused = $this->goal(['title' => 'Unused']);
        $this->deleteJson("/api/personal-goals/{$unused->id}")->assertOk();
    }

    public function test_at19_an_offline_budget_edit_conflicts_with_a_newer_one(): void
    {
        $budget = $this->budget();
        $base = Budget::findOrFail($budget['id'])->updated_at->toIso8601String();
        Carbon::setTestNow(now()->addMinutes(5));
        $this->putJson("/api/budgets/{$budget['id']}", $this->budgetData(['amount' => 5]))->assertOk();

        $this->putJson("/api/budgets/{$budget['id']}", $this->budgetData(['personal_goal_id' => $this->goal()->id]), ['X-Offline-Base-Updated-At' => $base])
            ->assertStatus(409);
        $this->assertNull(Budget::findOrFail($budget['id'])->personal_goal_id);
    }

    public function test_at18_a_retried_expense_is_saved_once(): void
    {
        $goal = $this->goal();
        $headers = ['X-Idempotency-Key' => 'expense-1'];
        $body = $this->expenseData(['personal_goal_id' => $goal->id]);
        $id = $this->postJson('/api/expenses', $body, $headers)->assertCreated()->json('id');
        $this->assertSame($id, $this->postJson('/api/expenses', $body, $headers)->json('id'));
        $this->assertSame(450000.0, $this->actual($goal));
    }

    public function test_at22_at27_a_goal_without_target_or_budgets_has_empty_figures(): void
    {
        foreach ([null, 0] as $target) {
            $goal = $this->goal(['target_value' => $target]);
            $this->getJson("/api/personal-goals/{$goal->id}/progress")->assertOk()
                ->assertJsonPath('data.funding.target', null)
                ->assertJsonPath('data.funding.budget_used_percent', null)
                ->assertJsonPath('data.funding.budgets', []);
        }
    }

    public function test_at04_suggestion_covers_the_unfunded_part_by_the_deadline(): void
    {
        $goal = $this->goal(['module' => 'savings', 'tracking_metric' => null, 'target_value' => 8000000, 'target_date' => '2027-12-31', 'start_date' => '2027-01-01']);
        // February to December: 11 months.
        $this->getJson("/api/personal-goals/{$goal->id}/funding")->assertJsonPath('data.suggested.monthly', 727273);

        // Last month's unspent budget is no longer future funding.
        $this->budget(['personal_goal_id' => $goal->id, 'month_year' => '2027-01', 'amount' => 1000000]);
        $this->getJson("/api/personal-goals/{$goal->id}/funding")
            ->assertJsonPath('data.unfunded', 8000000)->assertJsonPath('data.planned', 1000000);

        $late = $this->goal(['target_date' => '2027-02-01']);
        $this->getJson("/api/personal-goals/{$late->id}/funding")->assertJsonPath('data.suggested.monthly', null);
    }

    public function test_duplicating_a_month_keeps_the_goal(): void
    {
        $goal = $this->goal();
        $this->budget(['personal_goal_id' => $goal->id]);
        $this->postJson('/api/budgets/duplicate-month', ['source_month' => '2027-02', 'target_month' => '2027-03'])
            ->assertCreated()->assertJsonPath('data.0.personal_goal_id', $goal->id);
    }

    public function test_web_pages_link_budgets_expenses_and_goals(): void
    {
        $goal = $this->goal(['target_date' => '2027-12-31']);
        $this->actingAs($this->user, 'web');

        $this->get("/personal-goals/{$goal->id}/progress")->assertOk()->assertSee('No budgets yet')->assertSee('Create budget');
        $this->get("/budgets?goal={$goal->id}&amount=5000")->assertOk()->assertSee('Link to goal (optional)')->assertSee('"title":"School fees"', false);

        $this->post('/budgets', $this->budgetData(['application_type' => 'expense', 'personal_goal_id' => $goal->id]))->assertRedirect();
        $budget = Budget::firstOrFail();
        $this->assertSame($goal->id, $budget->personal_goal_id);
        $this->get('/budgets')->assertOk()->assertSee('School fees');
        $this->get('/expenses')->assertOk()->assertSee('data-goal="'.$goal->id.'"', false)->assertSee('name="personal_goal_id"', false);

        $this->post('/expenses', $this->expenseData(['budget_id' => (string) $budget->id, 'personal_goal_id' => (string) $goal->id, 'goal_link_source' => 'inherited']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('inherited', Expense::firstOrFail()->goal_link_source);
        $this->assertSame(450000.0, $this->actual($goal));
        $this->get('/expenses')->assertOk()->assertSee('Linked goal');
        $this->put('/expenses/'.Expense::firstOrFail()->id, $this->expenseData(['amount' => '400000', 'budget_id' => (string) $budget->id, 'personal_goal_id' => (string) $goal->id, 'goal_link_source' => 'inherited']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(400000.0, $this->actual($goal));
        $this->get("/personal-goals/{$goal->id}/progress")->assertOk()->assertSee('Term 1 fees');

        $this->from('/personal-goals')->delete("/personal-goals/{$goal->id}")->assertRedirect('/personal-goals')->assertSessionHas('error');
        $this->assertNotNull($goal->fresh());
    }
}
