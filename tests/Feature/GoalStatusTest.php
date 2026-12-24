<?php

namespace Tests\Feature;

use App\Models\PersonalGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GoalStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    private function goal(array $attributes = []): PersonalGoal
    {
        return PersonalGoal::create($attributes + [
            'user_id' => $this->user->id, 'module' => 'personal', 'title' => 'Read 12 books',
            'progress_percent' => 40, 'status' => 'in_progress', 'priority' => 'medium',
        ])->fresh();
    }

    private function form(PersonalGoal $goal, array $changes): array
    {
        return $changes + $goal->only(['module', 'title', 'progress_percent', 'status', 'priority']);
    }

    public function test_completed_status_sticks_on_the_website_and_in_the_app(): void
    {
        $web = $this->goal();
        $this->actingAs($this->user)->put(route('personal-goals.update', $web->id), $this->form($web, ['status' => 'completed']))->assertRedirect();
        $this->assertSame('completed', $web->fresh()->status);

        $app = $this->goal();
        Sanctum::actingAs($this->user);
        $this->putJson("/api/personal-goals/{$app->id}", $this->form($app, ['status' => 'completed']))->assertOk();
        $this->assertSame('completed', $app->fresh()->status);
    }

    public function test_goals_can_be_deleted_on_the_website_and_in_the_app(): void
    {
        $web = $this->goal();
        $this->actingAs($this->user)->delete(route('personal-goals.destroy', $web->id))->assertRedirect();
        $this->assertModelMissing($web);

        $app = $this->goal();
        Sanctum::actingAs($this->user);
        $this->deleteJson("/api/personal-goals/{$app->id}")->assertOk();
        $this->assertModelMissing($app);
    }

    public function test_the_tick_completes_and_reopens_a_goal_keeping_its_progress(): void
    {
        $goal = $this->goal();
        $this->actingAs($this->user)->patch(route('personal-goals.toggle', $goal->id), ['completed' => 1])->assertRedirect();
        $this->assertSame(['completed', 100], [$goal->fresh()->status, $goal->fresh()->progress_percent]);
        $this->get(route('personal-goals.index'))->assertOk()->assertSee('Reopen goal');
        $this->get(route('personal-goals.progress', $goal))->assertOk()->assertSee('100%');
        $this->assertSame('completed', $goal->fresh()->status);

        Sanctum::actingAs($this->user);
        $this->patchJson("/api/personal-goals/{$goal->id}/toggle", ['completed' => false])
            ->assertOk()->assertJsonPath('status', 'in_progress')->assertJsonPath('progress_percent', 40);
    }

    public function test_editing_a_completed_goal_does_not_lose_its_progress(): void
    {
        $goal = $this->goal(['status' => 'completed']);
        $this->actingAs($this->user)->put(route('personal-goals.update', $goal->id), $this->form($goal, ['title' => 'New']));
        $this->assertSame('completed', $goal->fresh()->status);
        $this->put(route('personal-goals.update', $goal->id), $this->form($goal->fresh(), ['status' => 'paused']));
        $this->assertSame(['paused', 40], [$goal->fresh()->status, $goal->fresh()->progress_percent]);
    }

    public function test_every_status_choice_survives_opening_the_goal(): void
    {
        foreach (['not_started', 'in_progress', 'paused', 'completed'] as $status) {
            foreach ([['progress_percent' => 40], ['target_value' => 10, 'current_value' => 10]] as $progress) {
                $goal = $this->goal($progress + ['status' => $status === 'in_progress' ? 'paused' : 'in_progress']);
                $goal->update(['status' => $status]);
                $this->actingAs($this->user)->get(route('personal-goals.progress', $goal))->assertOk();
                $this->assertSame($status, $goal->fresh()->status);
            }
        }
    }

    public function test_reaching_the_target_still_completes_a_goal(): void
    {
        $goal = $this->goal(['target_value' => 10, 'current_value' => 4]);
        $goal->update(['current_value' => 10]);
        $this->assertSame('completed', $goal->fresh()->status);
    }

    public function test_milestones_complete_and_reopen_a_goal_but_new_work_does_not(): void
    {
        $goal = $this->goal(['progress_percent' => 0]);
        $milestone = $goal->milestones()->create(['user_id' => $this->user->id, 'title' => 'One', 'status' => 'pending']);
        $toggle = route('personal-goals.milestones.toggle', [$goal, $milestone]);

        $this->actingAs($this->user)->patch($toggle);
        $this->assertSame('completed', $goal->fresh()->status);
        $this->patch($toggle);
        $this->assertSame('in_progress', $goal->fresh()->status);

        $goal->fresh()->update(['status' => 'completed']);
        $goal->milestones()->create(['user_id' => $this->user->id, 'title' => 'Two', 'status' => 'pending']);
        $this->assertSame('completed', $goal->fresh()->status);
    }

    public function test_health_goals_keep_the_chosen_status(): void
    {
        $goal = $this->goal(['module' => 'health']);
        foreach (['completed', 'not_started'] as $status) {
            $this->actingAs($this->user)->put(route('personal-goals.update', $goal->id), $this->form($goal->fresh(), ['status' => $status]));
            $this->get(route('personal-goals.index'))->assertOk();
            $this->assertSame($status, $goal->fresh()->status);
        }
    }

    public function test_other_peoples_goals_cannot_be_ticked_or_deleted(): void
    {
        $goal = $this->goal();
        $this->actingAs(User::factory()->create());
        $this->patch(route('personal-goals.toggle', $goal->id), ['completed' => 1])->assertNotFound();
        $this->delete(route('personal-goals.destroy', $goal->id))->assertNotFound();
        $this->assertSame('in_progress', $goal->fresh()->status);
    }

    public function test_deleting_from_the_goal_page_returns_to_the_list(): void
    {
        $goal = $this->goal();
        $this->actingAs($this->user)->from(route('personal-goals.progress', $goal))
            ->delete(route('personal-goals.destroy', $goal->id), ['from_goal_page' => 1])
            ->assertRedirect(route('personal-goals.index'));
    }
}
