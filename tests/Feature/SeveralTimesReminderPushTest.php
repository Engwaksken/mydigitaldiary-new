<?php

namespace Tests\Feature;

use App\Models\DeviceToken;
use App\Models\Reminder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeveralTimesReminderPushTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array> the message sent to each token */
    private function pushesFor(?string $module): array
    {
        config(['services.firebase.project_id' => 'demo']);
        Cache::put('fcm_access_token', 'token', 60);
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'ok'])]);

        $user = User::factory()->create();
        foreach (['android', 'ios'] as $platform) {
            DeviceToken::create(['user_id' => $user->id, 'device_id' => $platform, 'fcm_token' => $platform, 'platform' => $platform]);
        }
        $reminder = Reminder::create([
            'user_id' => $user->id,
            'title' => 'Medicine',
            'module' => $module,
            'frequency' => 'daily',
            'next_run_at' => now()->subSeconds(5),
            'channel' => 'database',
            'is_active' => true,
            'alarm_enabled' => true,
        ]);

        $this->artisan('reminders:send')->assertSuccessful();
        $this->assertTrue($reminder->fresh()->next_run_at->isFuture());
        $this->assertSame(1, $user->notifications()->count());

        return Http::recorded(fn ($request) => str_contains($request->url(), 'fcm.googleapis.com'))
            ->map(fn ($pair) => $pair[0]->data()['message'])
            ->keyBy('token')
            ->all();
    }

    public function test_android_gets_a_quiet_push_when_it_rings_itself(): void
    {
        $pushes = $this->pushesFor(Reminder::SEVERAL_TIMES_MODULE);

        $android = $pushes['android'];
        $this->assertArrayNotHasKey('notification', $android);
        $this->assertArrayNotHasKey('notification', $android['android']);
        $this->assertSame('high', $android['android']['priority']);
        $this->assertSame('reminder', $android['data']['type']);
        $this->assertNotEmpty($android['data']['title']);
        $this->assertNotEmpty($android['data']['body']);
        $this->assertNotEmpty($android['data']['reminder_id']);

        $this->assertArrayHasKey('notification', $pushes['ios']);
    }

    public function test_other_reminders_are_pushed_as_before(): void
    {
        $pushes = $this->pushesFor(null);

        $this->assertArrayHasKey('notification', $pushes['android']);
        $this->assertSame('reminders_v2', $pushes['android']['android']['notification']['channel_id']);
    }
}
