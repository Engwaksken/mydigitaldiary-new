<?php

namespace Tests\Feature;

use App\Models\Reminder;
use App\Models\SmsProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmsRemindersTest extends TestCase
{
    use RefreshDatabase;

    private function provider(): void
    {
        SmsProvider::create([
            'name' => 'Test SMS', 'endpoint' => 'https://sms.example.test/send', 'http_method' => 'POST',
            'auth_type' => 'bearer', 'api_key' => 'key', 'recipient_field' => 'to', 'message_field' => 'message',
            'is_enabled' => true, 'is_default' => true,
        ]);
    }

    private function dueReminder(User $user): void
    {
        Reminder::create([
            'user_id' => $user->id, 'title' => 'Pay rent', 'frequency' => 'once',
            'next_run_at' => now()->subMinute(), 'channel' => 'database', 'is_active' => true,
        ]);
    }

    private function smsUser(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addDays(5),
            'engagement_notification_preferences' => ['sms_reminders' => true],
        ], $attributes));
        $user->forceFill(['phone_number' => '+256700000001'])->save();

        return $user;
    }

    public function test_opted_in_premium_user_gets_reminder_by_sms_once(): void
    {
        Http::fake(['sms.example.test/*' => Http::response(['ok' => true])]);
        $this->provider();
        $this->dueReminder($this->smsUser());

        Artisan::call('reminders:send');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === '+256700000001' && str_contains($request['message'], 'Pay rent'));
    }

    public function test_sms_is_not_sent_without_opt_in_or_on_the_free_plan(): void
    {
        Http::fake();
        $this->provider();
        $this->dueReminder($this->smsUser(['engagement_notification_preferences' => []]));
        $this->dueReminder($this->smsUser(['subscription_status' => 'expired', 'trial_ends_at' => now()->subDay()]));

        Artisan::call('reminders:send');

        Http::assertNothingSent();
    }

    public function test_user_can_turn_on_sms_reminders_with_a_phone_number(): void
    {
        $user = User::factory()->create(['subscription_status' => 'trial', 'trial_ends_at' => now()->addDays(5)]);

        $this->actingAs($user)->put(route('profile.personalisation'), [
            'engagement_notification_preferences' => ['sms_reminders' => '1'],
            'sms_phone' => '+256 700 000002',
        ])->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertTrue($user->engagementNotificationEnabled('sms_reminders'));
        $this->assertSame('+256 700 000002', $user->smsPhone());
        $this->assertTrue($user->wantsSmsReminders());
    }
}
