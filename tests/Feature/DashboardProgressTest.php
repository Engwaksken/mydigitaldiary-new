<?php

namespace Tests\Feature;

use App\Models\DailyPlan;
use App\Models\DailyPlanItem;
use App\Models\Plan;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\SavingsContribution;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\DashboardProgressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardProgressTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        // A Wednesday, so the week has days on both sides.
        Carbon::setTestNow('2026-10-07 09:00:00');

        $this->user = User::factory()->create();
        $this->user->forceFill([
            'subscription_status' => 'active',
            'subscription_expires_at' => now()->addMonth(),
        ])->save();
    }

    private function ring(string $key): array
    {
        return collect(app(DashboardProgressService::class)->rings($this->user->fresh()))->firstWhere('key', $key);
    }

    private function task(string $date, array $attributes = []): DailyPlanItem
    {
        $plan = DailyPlan::create(['user_id' => $this->user->id, 'plan_date' => $date, 'title' => 'Plan']);

        return DailyPlanItem::create(['daily_plan_id' => $plan->id, 'title' => 'Task', 'is_completed' => false, ...$attributes]);
    }

    public function test_ticking_a_repeating_task_moves_this_week_on_web_and_app(): void
    {
        // Started last week, so this week holds only its repeats.
        $item = $this->task('2026-10-01', ['repeat_type' => 'daily', 'repeat_starts_on' => '2026-10-01']);
        $this->assertSame('0/7 tasks', $this->ring('week')['text']);

        $this->actingAs($this->user)
            ->patchJson(route('daily-planner.items.toggle', $item->id), ['occurrence_date' => '2026-10-07', 'respond' => 'json'])
            ->assertOk();

        $this->get(route('dashboard'))->assertOk()->assertSee('1/7 tasks');
        $this->get(route('dashboard.progress'))->assertOk()->assertSee('1/7 tasks')->assertDontSee('<html', false);

        Sanctum::actingAs($this->user);
        $this->getJson('/api/dashboard/today-hub')->assertOk()->assertJsonFragment(['key' => 'week', 'text' => '1/7 tasks', 'value' => 14]);
    }

    public function test_finished_project_tasks_count_under_either_status(): void
    {
        $project = Project::create(['user_id' => $this->user->id, 'name' => 'Home', 'title' => 'Home', 'status' => 'in_progress']);
        foreach (['done', 'completed', 'todo'] as $status) {
            ProjectTask::create([
                'user_id' => $this->user->id, 'project_id' => $project->id,
                'title' => $status, 'status' => $status, 'due_date' => '2026-10-11',
            ]);
        }

        $this->assertSame('2/3 tasks', $this->ring('week')['text']);
    }

    public function test_this_week_never_shows_an_older_week(): void
    {
        $this->task('2026-09-30', ['is_completed' => true]);

        $this->assertSame('0/0 tasks', $this->ring('week')['text']);
    }

    public function test_savings_and_annual_plans_match_their_pages(): void
    {
        $goal = SavingsGoal::create(['user_id' => $this->user->id, 'name' => 'Car', 'target_amount' => 1000, 'status' => 'in_progress']);
        $archived = SavingsGoal::create(['user_id' => $this->user->id, 'name' => 'Old', 'target_amount' => 9000, 'status' => 'in_progress', 'is_archived' => true]);
        foreach ([[$goal, 250, false], [$goal, 500, true], [$archived, 900, false]] as [$for, $amount, $isArchived]) {
            SavingsContribution::create([
                'user_id' => $this->user->id, 'savings_goal_id' => $for->id, 'amount' => $amount,
                'contributed_at' => '2026-10-02', 'is_archived' => $isArchived,
            ]);
        }
        foreach ([['annually', 100, 'completed'], ['monthly', 50, 'in_progress'], ['weekly', 0, 'pending']] as [$period, $percent, $status]) {
            Plan::create([
                'user_id' => $this->user->id, 'title' => $period, 'period' => $period, 'plan_year' => 2026,
                'progress_percent' => $percent, 'status' => $status,
            ]);
        }

        $this->assertSame(25, $this->ring('savings')['value']);
        $this->assertSame(75, $this->ring('annual_plans')['value']);
        $this->assertSame('1/2 done', $this->ring('annual_plans')['text']);
    }

    public function test_progress_cards_need_a_signed_in_user(): void
    {
        $this->get(route('dashboard.progress'))->assertRedirect();
    }
}
