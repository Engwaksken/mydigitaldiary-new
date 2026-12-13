<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\RegistrationVerificationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmailVerificationHelpTest extends TestCase
{
    use RefreshDatabase;

    private function unverified(array $attributes = []): User
    {
        return User::factory()->unverified()->create($attributes);
    }

    public function test_verification_email_is_the_branded_one_and_lasts_three_days(): void
    {
        Notification::fake();
        $user = $this->unverified();

        $user->sendEmailVerificationNotification();

        Notification::assertSentTo($user, RegistrationVerificationNotification::class);
        $this->assertSame(4320, (int) config('auth.verification.expire'));
    }

    public function test_reminders_go_out_one_three_and_seven_days_after_sign_up_only(): void
    {
        Notification::fake();
        $dayOne = $this->unverified(['created_at' => now()->subDay()]);
        $dayThree = $this->unverified(['created_at' => now()->subDays(3)]);
        $dayTwo = $this->unverified(['created_at' => now()->subDays(2)]);
        $verified = User::factory()->create(['created_at' => now()->subDay()]);

        $this->artisan('verification:send-reminders')->assertSuccessful();
        $this->artisan('verification:send-reminders')->assertSuccessful();

        Notification::assertSentToTimes($dayOne, RegistrationVerificationNotification::class, 1);
        Notification::assertSentToTimes($dayThree, RegistrationVerificationNotification::class, 1);
        Notification::assertNotSentTo($dayTwo, RegistrationVerificationNotification::class);
        Notification::assertNotSentTo($verified, RegistrationVerificationNotification::class);
    }

    public function test_trial_starts_when_the_email_is_verified(): void
    {
        $user = $this->unverified([
            'subscription_status' => 'expired',
            'trial_ends_at' => now()->subDays(2),
            'created_at' => now()->subDays(32),
        ]);

        $user->markEmailVerifiedByOtp();

        $user->refresh();
        $this->assertTrue($user->onTrial());
        $this->assertTrue($user->trial_ends_at->greaterThan(now()->addDays(29)));
    }

    public function test_verification_does_not_shorten_or_touch_paid_access(): void
    {
        $paying = $this->unverified(['subscription_status' => 'active', 'subscription_expires_at' => now()->addDays(3)]);

        $paying->markEmailVerifiedByOtp();

        $this->assertSame('active', $paying->fresh()->subscription_status);
        $this->assertTrue($paying->fresh()->subscription_expires_at->lessThan(now()->addDays(4)));
    }

    public function test_admin_can_resend_or_mark_verified_in_bulk_including_all_filtered(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $a = $this->unverified();
        $b = $this->unverified();
        $done = User::factory()->create();

        $this->actingAs($admin)->post(route('admin.users.bulk'), [
            'action' => 'resend_verification', 'ids' => [$a->id, $done->id],
        ])->assertSessionHas('success', '1 verification email sent. 1 skipped (already verified or the email could not be sent).');
        Notification::assertSentTo($a, RegistrationVerificationNotification::class);

        $this->actingAs($admin)->post(route('admin.users.bulk'), [
            'action' => 'mark_verified', 'scope' => 'filtered', 'filter' => ['verification' => 'unverified'],
        ])->assertSessionHasNoErrors();

        $this->assertTrue($a->fresh()->hasVerifiedEmail());
        $this->assertTrue($b->fresh()->hasVerifiedEmail());
        $this->assertTrue($b->fresh()->onTrial());
    }
}
