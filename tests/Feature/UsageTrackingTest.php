<?php

namespace Tests\Feature;

use App\Models\DeviceToken;
use App\Models\LoginActivity;
use App\Models\User;
use App\Models\UserActivityDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UsageTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_pages_and_app_requests_are_counted_separately_once_a_day(): void
    {
        $user = User::factory()->create();
        DeviceToken::create(['user_id' => $user->id, 'device_id' => 'd1', 'fcm_token' => 't1', 'platform' => 'android']);

        $token = $user->createToken('flutter-app')->plainTextToken;
        $this->withToken($token)->withHeader('X-App-Version', '1.4.0')->getJson('/api/me')->assertOk();
        $this->getJson('/api/me')->assertOk();

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->actingAs($user->fresh(), 'web')->get('/user-guide')->assertOk();
        $this->get('/user-guide')->assertOk();

        $this->assertSame(['app', 'web'], UserActivityDay::orderBy('channel')->pluck('channel')->all());
        $app = UserActivityDay::where('channel', 'app')->first();
        $this->assertSame(['android', '1.4.0', today()->toDateString()], [$app->platform, $app->app_version, substr($app->day, 0, 10)]);
    }

    public function test_background_polling_and_guests_are_not_counted(): void
    {
        $this->get('/user-guide')->assertOk();
        $this->actingAs(User::factory()->create())->getJson('/user-guide');
        $this->flushHeaders()->withHeader('Sec-Fetch-Dest', 'image')->get('/user-guide');

        $this->assertSame(0, UserActivityDay::count());
    }

    public function test_app_sign_in_is_listed_in_login_activity(): void
    {
        LoginActivity::recordAppLogin(User::factory()->create());

        $this->assertSame('Mobile app', LoginActivity::firstOrFail()->deviceLabel());
    }

    public function test_admin_report_filters_people_by_channel(): void
    {
        $people = [];
        foreach (['Only App' => ['app'], 'Only Web' => ['web'], 'Uses Both' => ['app', 'web'], 'Never Seen' => []] as $name => $channels) {
            $people[$name] = User::factory()->create(['name' => $name]);
            foreach ($channels as $channel) {
                UserActivityDay::create(['user_id' => $people[$name]->id, 'day' => today()->toDateString(), 'channel' => $channel, 'first_seen_at' => now(), 'last_seen_at' => now()]);
            }
        }
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Boss']);

        $expect = ['app' => ['Only App', 'Uses Both'], 'web_only' => ['Only Web'], 'both' => ['Uses Both'], 'none' => ['Never Seen']];
        foreach ($expect as $segment => $names) {
            $page = $this->actingAs($admin)->get(route('admin.usage.index', ['segment' => $segment]))->assertOk();
            foreach (array_keys($people) as $name) {
                in_array($name, $names, true) ? $page->assertSee($name) : $page->assertDontSee($name);
            }
        }

        $this->get(route('admin.users.index', ['usage' => 'app']))->assertSee('Only App')->assertDontSee('Only Web');
        $this->actingAs($people['Only App'])->get(route('admin.usage.index'))->assertForbidden();
    }
}
