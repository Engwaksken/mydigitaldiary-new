<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialPlannerModalTest extends TestCase
{
    use RefreshDatabase;

    public function test_retirement_assumptions_open_in_a_modal_that_reopens_on_errors(): void
    {
        $user = User::factory()->create(['subscription_status' => 'active', 'subscription_expires_at' => null]);

        $this->actingAs($user)->get(route('financial-planner.index'))
            ->assertOk()
            ->assertSee('<dialog', false)
            ->assertSee('data-modal-name="retirement-assumptions"', false)
            ->assertDontSee('data-initial-show="true"', false);

        $this->from(route('financial-planner.index'))->followingRedirects()
            ->put(route('financial-planner.update'), ['current_age' => 5])
            ->assertOk()
            ->assertSee('data-initial-show="true"', false);
    }
}
