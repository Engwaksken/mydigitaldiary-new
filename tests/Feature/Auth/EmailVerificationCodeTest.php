<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\RegistrationVerificationNotification;
use App\Services\EmailVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailVerificationCodeTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/email/verify-code';

    private function unverified(array $attributes = []): User
    {
        return User::factory()->unverified()->create($attributes);
    }

    private function issue(User $user): string
    {
        return app(EmailVerificationService::class)->issueCode($user);
    }

    private function wrong(string $code): string
    {
        return $code === '111111' ? '222222' : '111111';
    }

    public function test_the_email_carries_a_code_and_the_link_and_only_a_hash_is_stored(): void
    {
        Notification::fake();
        $user = $this->unverified();

        $user->sendEmailVerificationNotification();

        Notification::assertSentTo($user, RegistrationVerificationNotification::class, function ($notification) use ($user) {
            $html = (string) $notification->toMail($user)->render();
            $this->assertMatchesRegularExpression('/^\d{6}$/', $notification->code);
            $this->assertStringContainsString($notification->code, $html);
            $this->assertStringContainsString('/verify-email/'.$user->id.'/', $html);
            $this->assertNotSame($notification->code, DB::table('email_verification_codes')->value('code'));

            return true;
        });
    }

    public function test_web_code_verifies_the_email_and_starts_the_trial(): void
    {
        $user = $this->unverified(['subscription_status' => 'expired', 'trial_ends_at' => now()->subDay()]);
        $code = $this->issue($user);

        $this->actingAs($user)->get('/verify-email')->assertOk()->assertSee(route('verification.code'), false);
        $this->actingAs($user)->from('/verify-email')->post('/verify-email/code', ['code' => $this->wrong($code)])
            ->assertRedirect('/verify-email')
            ->assertSessionHasErrors('code');
        $this->assertFalse($user->fresh()->hasVerifiedEmail());

        $this->actingAs($user)->post('/verify-email/code', ['code' => $code])
            ->assertRedirect(route('dashboard', absolute: false).'?verified=1');

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertTrue($user->fresh()->onTrial());
        $this->assertDatabaseCount('email_verification_codes', 0);
    }

    public function test_expired_replaced_and_other_peoples_codes_are_refused(): void
    {
        $user = $this->unverified();
        Sanctum::actingAs($user);

        $code = $this->issue($user);
        $this->travel(EmailVerificationService::CODE_HOURS)->hours();
        $this->postJson(self::API, ['code' => $code])->assertStatus(422)->assertJsonPath('email_verified', false);
        $this->travelBack();

        $old = $this->issue($user);
        do {
            $new = $this->issue($user);
        } while ($new === $old);
        $this->postJson(self::API, ['code' => $old])->assertStatus(422);

        do {
            $theirs = $this->issue($this->unverified());
        } while ($theirs === $new);
        $this->postJson(self::API, ['code' => $theirs])->assertStatus(422);

        // A code sent to an address the user has since changed proves nothing.
        $user->forceFill(['email' => 'changed@example.com'])->save();
        $this->postJson(self::API, ['code' => $new])->assertStatus(422);

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_guessing_is_capped_even_when_new_codes_are_requested(): void
    {
        $user = $this->unverified();
        $service = app(EmailVerificationService::class);

        foreach (range(1, 10) as $i) {
            $this->assertNotNull($service->verifyCode($user, $this->wrong($this->issue($user))));
        }

        $this->assertStringContainsString('Too many', (string) $service->verifyCode($user, $this->issue($user)));
        $this->assertFalse($user->fresh()->hasVerifiedEmail());

        $this->travel(61)->minutes();
        $this->assertNull($service->verifyCode($user, $this->issue($user)));
    }

    public function test_mobile_sign_up_gets_a_token_that_only_opens_verification_until_the_code_is_entered(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/register', [
            'name' => 'Mobile User', 'email' => 'mobile@example.com', 'data_consent' => true, 'issue_token' => true,
            'password' => 'password', 'password_confirmation' => 'password',
        ])->assertCreated()->assertJsonPath('user.email_verified', false);

        $user = User::where('email', 'mobile@example.com')->firstOrFail();
        $code = Notification::sent($user, RegistrationVerificationNotification::class)->sole()->code;
        $this->withToken($response->json('token'));

        $this->getJson('/api/notes')->assertForbidden()->assertJsonPath('code', 'email_unverified');
        $this->postJson(self::API, ['code' => $code])->assertOk()->assertJsonPath('email_verified', true);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/notes')->assertOk();
        $this->postJson(self::API, ['code' => $code])->assertOk(); // a repeated tap is harmless
    }

    public function test_older_apps_still_get_no_token_and_the_code_needs_a_session(): void
    {
        Notification::fake();

        $this->postJson('/api/register', [
            'name' => 'Old App', 'email' => 'old-app@example.com', 'data_consent' => true,
            'password' => 'password', 'password_confirmation' => 'password',
        ])->assertCreated()->assertJsonMissingPath('token');

        $this->postJson(self::API, ['code' => '123456'])->assertUnauthorized();
    }
}
