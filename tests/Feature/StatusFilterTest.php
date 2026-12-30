<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\BusinessInvoice;
use App\Models\DailyPlan;
use App\Models\Debt;
use App\Models\Expense;
use App\Models\Reminder;
use App\Models\SocialMediaPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StatusFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->user->forceFill([
            'subscription_status' => 'active',
            'subscription_expires_at' => now()->addMonth(),
        ])->save();
        $this->actingAs($this->user);
    }

    private function debt(string $person, string $status): void
    {
        Debt::create([
            'user_id' => $this->user->id, 'type' => 'borrowed', 'person_name' => $person,
            'amount' => 100, 'date' => now()->toDateString(), 'status' => $status,
        ]);
    }

    private function listed(string $route, array $query = []): array
    {
        return $this->get(route($route, $query))->assertOk()->viewData('items')->pluck('id')->all();
    }

    public function test_shared_lists_filter_by_their_own_status(): void
    {
        $this->debt('Akello', 'outstanding');
        $this->debt('Okot', 'paid');
        [$open, $paid] = Debt::orderBy('id')->pluck('id')->all();

        $this->assertSame([$paid], $this->listed('debts.index', ['status' => 'paid']));
        $this->assertSame([], $this->listed('debts.index', ['status' => 'paid', 'q' => 'Akello']));
        // An unknown status shows everything.
        $this->assertEqualsCanonicalizing([$open, $paid], $this->listed('debts.index', ['status' => 'nope']));
        $this->get(route('debts.index', ['status' => 'paid']))
            ->assertSee('<option value="paid" selected>Paid</option>', false);

        foreach (['projects', 'project-tasks', 'education-plans', 'personal-goals', 'savings-goals', 'feedback'] as $module) {
            $this->get(route("$module.index"))->assertOk()->assertSee("crud-status-$module", false);
        }
    }

    public function test_reminders_filter_by_active(): void
    {
        foreach ([true, false] as $active) {
            Reminder::create([
                'user_id' => $this->user->id, 'title' => $active ? 'On' : 'Off', 'frequency' => 'once',
                'remind_at' => now()->addDay(), 'next_run_at' => now()->addDay(), 'channel' => 'email',
                'is_active' => $active,
            ]);
        }
        $off = Reminder::where('title', 'Off')->value('id');

        $this->assertSame([$off], $this->listed('reminders.index', ['status' => 'inactive']));
        $this->assertNotContains($off, $this->listed('reminders.index', ['status' => 'active']));
    }

    public function test_meetings_keep_their_pills_when_searching(): void
    {
        $this->get(route('meetings.index', ['status_filter' => 'missed']))->assertOk()
            ->assertDontSee('crud-status-meetings', false)
            ->assertSee('<input type="hidden" name="status_filter" value="missed">', false);
    }

    public function test_expenses_offer_no_reminder_and_have_no_status(): void
    {
        $this->get(route('expenses.index'))->assertOk()
            ->assertDontSee('crud-set-reminder', false)
            ->assertDontSee('crud-status-expenses', false);
        $this->get(route('education-plans.index'))->assertSee('crud-set-reminder', false);

        // A page opened before the update may still send it.
        $this->post(route('expenses.store'), [
            'category' => 'Food', 'amount' => 10, 'spent_at' => now()->toDateString(), 'set_reminder' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, Expense::count());
        $this->assertSame(0, Reminder::count());
    }

    public function test_invoices_filter_by_status(): void
    {
        foreach ([['A', 'paid', -3], ['B', 'unpaid', -3], ['C', 'unpaid', 3]] as [$number, $status, $due]) {
            BusinessInvoice::forceCreate([
                'user_id' => $this->user->id, 'invoice_number' => $number, 'customer_name' => 'Jane',
                'customer_email' => 'jane@example.com', 'business_name' => 'Shop', 'issue_date' => now()->subDays(5),
                'due_date' => now()->addDays($due), 'currency' => 'UGX', 'line_items' => [],
                'total' => 5, 'status' => $status,
            ]);
        }
        $numbers = fn (?string $status) => $this->get(route('business-invoices.index', array_filter(['status' => $status])))
            ->assertOk()->viewData('invoices')->pluck('invoice_number')->sort()->values()->all();

        $this->assertSame(['A', 'B', 'C'], $numbers(null));
        $this->assertSame(['A'], $numbers('paid'));
        $this->assertSame(['B', 'C'], $numbers('unpaid'));
        $this->assertSame(['B'], $numbers('overdue'));
    }

    public function test_social_planner_has_a_status_filter(): void
    {
        foreach (['draft', 'published'] as $status) {
            SocialMediaPost::forceCreate(['user_id' => $this->user->id, 'title' => $status, 'caption' => 'x', 'platforms' => ['facebook'], 'status' => $status]);
        }
        $page = $this->get(route('social-media-planner.index', ['status' => 'published']))->assertOk()
            ->assertSee('<option value="published" selected>Published</option>', false);
        $this->assertSame(['published'], $page->viewData('posts')->pluck('title')->all());
    }

    public function test_budget_rows_carry_their_spending_status(): void
    {
        $statuses = [];
        foreach ([['unspent', 0, false], ['partly', 40, false], ['spent', 100, false], ['over', 130, false], ['spent', 0, true]] as [$expected, $spent, $ticked]) {
            $budget = Budget::create([
                'user_id' => $this->user->id, 'category' => "Item $spent", 'amount' => 100, 'period' => 'monthly',
                'month_year' => now()->format('Y-m'), 'is_expensed' => $ticked,
            ]);
            if ($spent) {
                Expense::create(['user_id' => $this->user->id, 'budget_id' => $budget->id, 'category' => 'x', 'amount' => $spent, 'spent_at' => now()]);
            }
            $statuses[$budget->id] = $expected;
        }
        $page = $this->get(route('budgets.index'))->assertOk()->assertSee('data-status-filter="budget-rows"', false);
        foreach ($statuses as $id => $status) {
            $page->assertSee('id="budget-row-'.$id.'" data-status="'.$status.'"', false);
        }
        $this->dump($page->getContent(), 'budgets');
    }

    public function test_planner_tasks_have_a_status_and_history_search_works(): void
    {
        $this->get(route('daily-planner.index'))->assertOk(); // creates today's plan
        $plans = [DailyPlan::sole()];
        foreach ([1, 2] as $i) {
            $plans[] = DailyPlan::create(['user_id' => $this->user->id, 'plan_date' => now()->subDays($i + 1)->toDateString(), 'title' => "Plan $i"]);
        }
        foreach ($plans as $plan) {
            foreach ([true, false] as $done) {
                $plan->items()->create(['user_id' => $this->user->id, 'title' => $done ? 'Done one' : 'Open one', 'is_completed' => $done, 'priority' => 'medium', 'sort_order' => 1]);
            }
        }
        // SQLite keeps a time in date columns, which the page's lookup by day misses.
        DB::table('daily_plans')->update(['plan_date' => DB::raw('date(plan_date)')]);

        $page = $this->get(route('daily-planner.index'))->assertOk()
            ->assertSee('<tr data-status="completed"', false)
            ->assertSee('<tr data-status="pending"', false)
            ->assertSee('name="history_q"', false);
        $this->dump($page->getContent(), 'planner');

        $past = $this->get(route('daily-planner.index', ['tab' => 'history', 'history_q' => 'Plan 2']))->viewData('pastPlans');
        $this->assertSame(['Plan 2'], $past->pluck('title')->all());
    }

    private function dump(string $html, string $name): void
    {
        if ($dir = getenv('PM_DUMP_DIR')) {
            file_put_contents("$dir/$name.html", $html);
        }
    }
}
