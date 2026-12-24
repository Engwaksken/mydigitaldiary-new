<?php

namespace Tests\Feature\Auth;

use App\Models\LoginOtp;
use App\Models\User;
use App\Notifications\LoginOtpNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LoginCodeGuessingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function newestCode(User $user): string
    {
        return Notification::sent($user, LoginOtpNotification::class)->last()->code;
    }

    private function wrong(string $code): string
    {
        return $code === '111111' ? '222222' : '111111';
    }

    private function login(User $user): void
    {
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    }

    public function test_a_code_cannot_be_requested_without_the_password(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/resend-otp', ['user_id' => $user->id])->assertStatus(422);
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnauthorized();
        $this->postJson('/api/resend-otp', ['user_id' => $user->id])->assertStatus(422);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('login_otps', 0);
    }

    public function test_resend_works_after_the_password_until_sign_in_or_time_out(): void
    {
        $user = User::factory()->create();
        $this->login($user);

        $this->postJson('/api/resend-otp', ['user_id' => $user->id])->assertOk();
        $this->postJson('/api/verify-otp', ['user_id' => $user->id, 'code' => $this->newestCode($user)])->assertOk();

        $this->travel(2)->minutes();
        $this->postJson('/api/resend-otp', ['user_id' => $user->id])->assertStatus(422);

        $this->login($user);
        $this->travel(31)->minutes();
        $this->postJson('/api/resend-otp', ['user_id' => $user->id])->assertStatus(422);
    }

    public function test_a_code_allows_five_guesses_and_works_once(): void
    {
        $user = User::factory()->create();
        LoginOtp::createFor($user);
        $code = $this->newestCode($user);

        foreach (range(1, 5) as $i) {
            $this->assertSame('That code is incorrect.', LoginOtp::verifyFor($user->id, $this->wrong($code)));
        }
        $this->assertStringContainsString('Too many', (string) LoginOtp::verifyFor($user->id, $code));

        LoginOtp::createFor($user);
        $code = $this->newestCode($user);
        $this->assertNull(LoginOtp::verifyFor($user->id, $code));
        $this->assertNotNull(LoginOtp::verifyFor($user->id, $code));
    }

    public function test_new_codes_do_not_buy_more_guesses(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 20) as $i) {
            LoginOtp::createFor($user);
            LoginOtp::verifyFor($user->id, $this->wrong($this->newestCode($user)));
        }

        LoginOtp::createFor($user);
        $this->assertStringContainsString('try again in an hour', (string) LoginOtp::verifyFor($user->id, $this->newestCode($user)));

        // Another account is unaffected, and the limit lifts by itself.
        $other = User::factory()->create();
        LoginOtp::createFor($other);
        $this->assertNull(LoginOtp::verifyFor($other->id, $this->newestCode($other)));

        $this->travel(61)->minutes();
        LoginOtp::createFor($user);
        $this->assertNull(LoginOtp::verifyFor($user->id, $this->newestCode($user)));
    }

    public function test_web_sign_in_and_resend_still_work(): void
    {
        $user = User::factory()->create();
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('otp.verify', absolute: false));
        $this->post('/login/otp/resend')->assertSessionHas('status');

        $code = $this->newestCode($user);
        $this->from('/login/otp')->post('/login/otp', ['code' => $this->wrong($code)])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->post('/login/otp', ['code' => $code])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }
}
