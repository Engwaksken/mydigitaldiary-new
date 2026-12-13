<?php

namespace Tests\Feature\Api;

use App\Models\Expense;
use App\Models\User;
use App\Services\FreeTierAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FreePlanApiTest extends TestCase
{
    use RefreshDatabase;

    private function freeUser(): User
    {
        return User::factory()->create([
            'subscription_status' => 'expired',
            'trial_ends_at' => now()->subDays(3),
        ]);
    }

    public function test_free_user_can_read_premium_data_and_write_the_daily_core(): void
    {
        $user = $this->freeUser();
        Expense::create(['user_id' => $user->id, 'category' => 'Food', 'amount' => 15000, 'spent_at' => now()->toDateString()]);
        Sanctum::actingAs($user);

        $this->getJson('/api/expenses')->assertOk();
        $this->postJson('/api/notes', ['title' => 'Still mine'])->assertSuccessful();
        $this->assertDatabaseHas('notes', ['user_id' => $user->id, 'title' => 'Still mine']);
    }

    public function test_free_user_gets_premium_required_for_premium_writes(): void
    {
        $user = $this->freeUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/expenses', ['category' => 'Taxi', 'amount' => 5000, 'spent_at' => now()->toDateString()])
            ->assertStatus(402)
            ->assertJson(['code' => FreeTierAccess::PREMIUM_REQUIRED_CODE, 'free_plan' => true]);

        $this->assertDatabaseMissing('expenses', ['user_id' => $user->id]);
    }

    public function test_trial_user_keeps_full_api_access(): void
    {
        $user = User::factory()->create(['subscription_status' => 'trial', 'trial_ends_at' => now()->addDays(5)]);
        Sanctum::actingAs($user);

        $this->postJson('/api/expenses', ['category' => 'Taxi', 'amount' => 5000, 'spent_at' => now()->toDateString()])
            ->assertSuccessful();
    }

    public function test_me_reports_the_free_plan(): void
    {
        Sanctum::actingAs($this->freeUser());

        $this->getJson('/api/me')->assertOk()->assertJsonPath('user.on_free_plan', true);
    }
}
