<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\User;
use App\Notifications\ClientPaymentReceivedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientPaymentAlertsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(bool $alerts, string $role = 'admin'): User
    {
        return User::factory()->create([
            'role' => $role,
            'engagement_notification_preferences' => ['client_payment_alerts' => $alerts],
        ]);
    }

    private function payment(User $client, string $status): Payment
    {
        return Payment::forceCreate([
            'user_id' => $client->id,
            'method' => 'mobile_money',
            'amount' => 50000,
            'currency' => 'UGX',
            'status' => $status,
            'reference' => 'ref-'.uniqid(),
        ]);
    }

    public function test_only_opted_in_admins_are_alerted_when_a_payment_completes(): void
    {
        Notification::fake();

        $optedIn = $this->admin(true);
        $superAdmin = $this->admin(true, 'super_admin');
        $optedOut = $this->admin(false);
        $defaultAdmin = User::factory()->create(['role' => 'admin']);
        $client = User::factory()->create([
            'engagement_notification_preferences' => ['client_payment_alerts' => true],
        ]);

        $this->payment($client, 'completed');

        Notification::assertSentToTimes($optedIn, ClientPaymentReceivedNotification::class, 1);
        Notification::assertSentToTimes($superAdmin, ClientPaymentReceivedNotification::class, 1);
        Notification::assertNotSentTo($optedOut, ClientPaymentReceivedNotification::class);
        Notification::assertNotSentTo($defaultAdmin, ClientPaymentReceivedNotification::class);
        Notification::assertNotSentTo($client, ClientPaymentReceivedNotification::class);
    }

    public function test_alert_is_sent_once_when_a_pending_payment_is_completed(): void
    {
        Notification::fake();

        $admin = $this->admin(true);
        $payment = $this->payment(User::factory()->create(), 'pending');

        Notification::assertNothingSent();

        $payment->update(['status' => 'completed']);
        $payment->assignReceiptNumber();
        $payment->update(['notes' => 'edited later']);

        Notification::assertSentToTimes($admin, ClientPaymentReceivedNotification::class, 1);
    }

    public function test_failed_payments_do_not_alert(): void
    {
        Notification::fake();

        $admin = $this->admin(true);
        $this->payment(User::factory()->create(), 'failed');

        Notification::assertNotSentTo($admin, ClientPaymentReceivedNotification::class);
    }

    public function test_alert_content_names_the_client_and_amount(): void
    {
        $admin = $this->admin(true);
        $client = User::factory()->create(['name' => 'Jane Client']);
        $payment = $this->payment($client, 'completed');

        $data = (new ClientPaymentReceivedNotification($payment))->toArray($admin);
        $this->assertStringContainsString('Jane Client', $data['body']);
        $this->assertSame($payment->id, $data['payment_id']);

        $mail = (new ClientPaymentReceivedNotification($payment))->toMail($admin);
        $this->assertStringContainsString('Jane Client', $mail->subject);
    }

    public function test_admin_can_turn_alerts_on_from_the_profile(): void
    {
        $admin = $this->admin(false);

        $this->actingAs($admin)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Client payment alerts');

        $this->actingAs($admin)
            ->put(route('profile.personalisation'), [
                'engagement_notification_preferences' => ['client_payment_alerts' => '1', 'goal_progress' => '1'],
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue($admin->fresh()->engagementNotificationEnabled('client_payment_alerts'));
    }

    public function test_non_admin_cannot_see_or_enable_alerts(): void
    {
        $client = User::factory()->create();

        $this->actingAs($client)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertDontSee('Client payment alerts');

        $this->actingAs($client)
            ->put(route('profile.personalisation'), [
                'engagement_notification_preferences' => ['client_payment_alerts' => '1'],
            ]);

        $this->assertFalse($client->fresh()->engagementNotificationEnabled('client_payment_alerts'));
    }

    public function test_api_update_merges_preferences_and_exposes_the_admin_switch(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'engagement_notification_preferences' => ['weekly_appreciation' => false],
        ]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/personalisation')
            ->assertOk()
            ->assertJsonPath('client_payment_alerts_available', true);

        $this->putJson('/api/personalisation', [
            'engagement_notification_preferences' => ['client_payment_alerts' => true],
        ])->assertOk();

        $prefs = $admin->fresh()->engagementNotificationPreferences();
        $this->assertTrue($prefs['client_payment_alerts']);
        // A key the request didn't send keeps its saved value.
        $this->assertFalse($prefs['weekly_appreciation']);

        $client = User::factory()->create();
        Sanctum::actingAs($client);
        $this->putJson('/api/personalisation', [
            'engagement_notification_preferences' => ['client_payment_alerts' => true],
        ])->assertOk()->assertJsonPath('client_payment_alerts_available', false);
        $this->assertFalse($client->fresh()->engagementNotificationEnabled('client_payment_alerts'));
    }
}
