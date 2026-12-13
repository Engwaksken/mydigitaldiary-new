<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ReferralRewardNotification;
use App\Services\ReferralService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReferralTest extends TestCase
{
    use RefreshDatabase;

    public function test_invite_link_carries_the_code_into_web_sign_up(): void
    {
        $inviter = User::factory()->create();
        $code = app(ReferralService::class)->linkFor($inviter)['code'];

        $this->get(route('growth.invite', $code))->assertOk()->assertSee('you both get a free month');
        $this->get(route('register', ['ref' => $code]))->assertSee($code);

        $this->post(route('register'), [
            'referral_code' => $code,
            'name' => 'Friend',
            'email' => 'friend@example.test',
            'password' => 'password123!',
            'password_confirmation' => 'password123!',
            'data_consent' => '1',
        ]);

        $friend = User::where('email', 'friend@example.test')->firstOrFail();
        $this->assertDatabaseHas('user_referrals', ['referrer_user_id' => $inviter->id, 'referred_user_id' => $friend->id]);
        // The shared code stays open for the next friend.
        $this->assertSame($code, app(ReferralService::class)->linkFor($inviter)['code']);
    }

    public function test_mobile_sign_up_accepts_an_invite_code_and_ignores_bad_ones(): void
    {
        $inviter = User::factory()->create();
        $code = app(ReferralService::class)->linkFor($inviter)['code'];

        $this->postJson('/api/register', [
            'name' => 'Friend', 'email' => 'a@example.test', 'password' => 'password123!',
            'password_confirmation' => 'password123!', 'data_consent' => true, 'referral_code' => strtolower($code),
        ])->assertCreated();
        $this->postJson('/api/register', [
            'name' => 'Other', 'email' => 'b@example.test', 'password' => 'password123!',
            'password_confirmation' => 'password123!', 'data_consent' => true, 'referral_code' => 'NOPE1234',
        ])->assertCreated();

        $this->assertDatabaseHas('user_referrals', ['referrer_user_id' => $inviter->id, 'referred_user_id' => User::where('email', 'a@example.test')->value('id')]);
        $this->assertDatabaseMissing('user_referrals', ['referred_user_id' => User::where('email', 'b@example.test')->value('id')]);
    }

    public function test_first_payment_gives_both_a_free_month_once(): void
    {
        Notification::fake();
        $inviter = User::factory()->create([
            'subscription_status' => 'active',
            'subscription_expires_at' => now()->addDays(10),
        ]);
        $friend = User::factory()->create(['subscription_status' => 'trial', 'trial_ends_at' => now()->addDays(3)]);
        app(ReferralService::class)->attach($friend, app(ReferralService::class)->linkFor($inviter)['code']);

        // Any payment route ends by setting the subscription active.
        $friend->forceFill(['subscription_status' => 'active', 'subscription_expires_at' => now()->addMonth()])->save();

        $friend->refresh();
        $inviter->refresh();
        $this->assertDatabaseMissing('user_referrals', ['referred_user_id' => $friend->id, 'converted_at' => null]);
        $this->assertTrue($friend->subscription_expires_at->greaterThan(now()->addMonth()->addDays(29)));
        $this->assertTrue($inviter->subscription_expires_at->greaterThan(now()->addDays(39)));
        Notification::assertSentTo($inviter, ReferralRewardNotification::class, fn ($n) => $n->toInviter);
        Notification::assertSentTo($friend, ReferralRewardNotification::class, fn ($n) => ! $n->toInviter);

        // A renewal later does not pay out again.
        $before = $inviter->subscription_expires_at->copy();
        $friend->forceFill(['subscription_status' => 'expired'])->save();
        $friend->forceFill(['subscription_status' => 'active'])->save();
        $this->assertTrue($before->equalTo($inviter->fresh()->subscription_expires_at));
    }

    public function test_free_plan_inviter_gets_a_month_of_full_access(): void
    {
        Notification::fake();
        $inviter = User::factory()->create(['subscription_status' => 'expired', 'trial_ends_at' => now()->subDays(5)]);
        $friend = User::factory()->create();
        app(ReferralService::class)->attach($friend, app(ReferralService::class)->linkFor($inviter)['code']);

        $friend->forceFill(['subscription_status' => 'active', 'subscription_expires_at' => now()->addMonth()])->save();

        $inviter->refresh();
        $this->assertTrue($inviter->hasActiveAccess());
        $this->assertTrue($inviter->subscription_expires_at->greaterThan(now()->addDays(29)));
    }

    public function test_subscription_page_and_api_show_the_invite_link(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('subscription.show'))->assertSee('data-testid="invite-friends"', false);

        Sanctum::actingAs($user);
        $this->getJson('/api/referral')
            ->assertOk()
            ->assertJsonPath('data.code', app(ReferralService::class)->linkFor($user)['code'])
            ->assertJsonPath('data.reward_days', ReferralService::REWARD_DAYS);
    }
}
