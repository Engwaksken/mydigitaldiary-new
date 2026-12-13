<?php

namespace Tests\Feature;

use App\Models\IoTecSubscriptionTransaction;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\SubscriptionPaymentActivationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class WeeklyPlanTest extends TestCase
{
    use RefreshDatabase;

    public function test_weekly_plan_is_added_switched_off_for_an_admin_to_price(): void
    {
        $weekly = SubscriptionPlan::where('key', 'weekly')->firstOrFail();

        $this->assertFalse($weekly->is_enabled);
        $this->assertSame(7, $weekly->durationDays());
        $this->assertFalse($weekly->isLifetime());
        $this->assertSame('week', $weekly->periodLabel());
    }

    public function test_term_end_uses_days_for_weekly_and_months_otherwise(): void
    {
        $from = now()->startOfDay();
        $weekly = new SubscriptionPlan(['duration_days' => 7, 'duration_months' => null]);
        $quarterly = new SubscriptionPlan(['duration_months' => 3]);
        $lifetime = new SubscriptionPlan(['duration_months' => null]);

        $this->assertTrue($weekly->termEnd($from)->equalTo($from->copy()->addDays(7)));
        $this->assertTrue($quarterly->termEnd($from)->equalTo($from->copy()->addMonths(3)));
        $this->assertNull($lifetime->termEnd($from));
        $this->assertSame('3 months', $quarterly->periodLabel());
    }

    public function test_paying_for_a_weekly_plan_gives_seven_days(): void
    {
        $user = User::factory()->create();
        $weekly = SubscriptionPlan::where('key', 'weekly')->firstOrFail();
        $weekly->update(['is_enabled' => true, 'flat_price' => 3000]);

        $transaction = IoTecSubscriptionTransaction::create([
            'user_id' => $user->id,
            'subscription_plan_id' => $weekly->id,
            'external_id' => (string) Str::uuid(),
            'payment_channel' => 'mobile_money',
            'payer' => '256700000000',
            'amount' => 3000,
            'currency' => 'UGX',
            'status' => 'success',
            'paid_at' => now(),
        ]);

        app(SubscriptionPaymentActivationService::class)->activateFromIoTec($transaction);

        $user->refresh();
        $this->assertSame('active', $user->subscription_status);
        $this->assertTrue($user->subscription_expires_at->isSameDay(now()->addDays(7)));
    }

    public function test_admin_can_save_a_weekly_plan(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'system_role' => 'super_admin']);
        $weekly = SubscriptionPlan::where('key', 'weekly')->firstOrFail();

        $this->actingAs($admin)->put(route('admin.subscription-plans.update', $weekly), [
            'key' => 'weekly', 'name' => 'Weekly', 'category' => 'individual', 'individual_tier' => 'starter',
            'pricing_type' => 'weekly', 'flat_price' => 3000, 'color' => '#0E7490',
            'max_transcription_minutes_per_meeting' => 0, 'is_enabled' => '1',
        ])->assertSessionHasNoErrors();

        $weekly->refresh();
        $this->assertSame(7, $weekly->durationDays());
        $this->assertNull($weekly->duration_months);
        $this->assertEquals(3000, (float) $weekly->flat_price);
    }
}
