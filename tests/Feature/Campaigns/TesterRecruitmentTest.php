<?php

namespace Tests\Feature\Campaigns;

use App\Models\EngagementAudit;
use App\Models\TesterProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class TesterRecruitmentTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = ['admin.testers.index', 'admin.testers.export', 'admin.testers.settings', 'admin.campaigns.index', 'admin.campaigns.create'];

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function tester(string $google, array $profile = [], array $user = []): TesterProfile
    {
        return TesterProfile::create($profile + [
            'user_id' => User::factory()->create($user)->id, 'google_email' => $google,
            'confirmed_at' => now(), 'consent_at' => now(), 'consent_version' => 'v', 'consent_source' => 'signed_in',
        ]);
    }

    public function test_signed_link_records_consent_only_on_submit(): void
    {
        $user = User::factory()->create();
        $url = URL::temporarySignedRoute('app-testing.show', now()->addDay(), ['user' => $user->id]);

        $this->get($url)->assertOk()->assertSee('Google account email');
        $this->assertSame(0, TesterProfile::count());

        $this->post($url, ['action' => 'confirm', 'google_email' => 'phone@example.com'])->assertSessionHasErrors('consent');
        $this->post($url, ['action' => 'confirm', 'google_email' => 'phone@example.com', 'consent' => '1'])->assertRedirect();
        $this->get($url)->assertOk()->assertSee('phone@example.com');

        $tester = TesterProfile::firstOrFail();
        $this->assertSame([$user->id, 'email_link', TesterProfile::CONSENT_VERSION], [(int) $tester->user_id, $tester->consent_source, $tester->consent_version]);

        $unsigned = route('app-testing.show', ['user' => $user->id]);
        $this->get($unsigned)->assertForbidden();
        $this->post($unsigned, ['action' => 'withdraw'])->assertForbidden();
    }

    public function test_changing_google_account_needs_adding_to_play_again_and_withdrawing_works(): void
    {
        $tester = $this->tester('old@example.com', ['exported_at' => now(), 'added_to_play_at' => now()]);
        $this->actingAs($tester->user);

        $this->post('/app-testing', ['action' => 'joined']);
        $this->assertNotNull($tester->refresh()->self_reported_joined_at);

        $this->post('/app-testing', ['action' => 'confirm', 'google_email' => 'OLD@example.com', 'consent' => '1']);
        $this->assertNotNull($tester->refresh()->added_to_play_at);

        $this->post('/app-testing', ['action' => 'confirm', 'google_email' => 'new@example.com', 'consent' => '1']);
        $this->assertNull($tester->refresh()->added_to_play_at);
        $this->assertNull($tester->self_reported_joined_at);

        $this->post('/app-testing', ['action' => 'withdraw']);
        $this->assertSame('withdrawn', $tester->refresh()->status());
    }

    public function test_google_play_export_holds_only_eligible_unique_addresses(): void
    {
        $off = ['engagement_notification_preferences' => ['product_updates' => false]];
        $this->tester(' one+tag@example.com ');
        $this->tester('first.last@example.com');
        $this->tester('First.Last@Example.com');
        $this->tester('not-an-email');
        $this->tester('gone@example.com', ['withdrawn_at' => now()]);
        $this->tester('suspended@example.com', [], ['suspended_at' => now()]);
        $this->tester('unsubscribed@example.com', [], $off);
        $this->tester('listed@example.com', ['exported_at' => now(), 'added_to_play_at' => now()], $off);

        $this->actingAs($this->admin());
        $this->get(route('admin.testers.export'))->assertOk()
            ->assertSee('Left out: Duplicate email')->assertSee('Left out: Invalid email')->assertSee('Left out: Unsubscribed');

        $response = $this->post(route('admin.testers.download'), ['format' => 'google_play'])->assertOk();
        $this->assertSame("one+tag@example.com\nfirst.last@example.com\nlisted@example.com\n", $response->getContent());
        $this->assertStringContainsString('my_digital_diary_play_testers_'.now()->format('Y-m-d').'.csv', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $audit = EngagementAudit::where('action', 'testers.export')->firstOrFail();
        $this->assertSame(3, $audit->details['exported']);
        $this->assertStringNotContainsString('@', json_encode($audit->details));

        $this->post(route('admin.testers.mark-listed'))->assertSessionHas('success');
        $this->assertSame(3, TesterProfile::whereNotNull('added_to_play_at')->count());
    }

    public function test_exporting_a_subset_warns_that_uploading_it_removes_listed_testers(): void
    {
        $this->tester('listed@example.com', ['exported_at' => now(), 'added_to_play_at' => now()]);
        $new = $this->tester('new@example.com');

        $this->actingAs($this->admin());
        $this->get(route('admin.testers.export', ['ids' => [$new->id]]))->assertSee('1 tester already on your Play Console list is not in this file');
        $this->get(route('admin.testers.export'))->assertDontSee('not in this file');
    }

    public function test_internal_report_escapes_formulas(): void
    {
        $this->tester('a@example.com', [], ['name' => '=HYPERLINK("x")']);

        $csv = $this->actingAs($this->admin())->post(route('admin.testers.download'), ['format' => 'internal'])->assertOk()->getContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertNull(TesterProfile::first()->exported_at);
    }

    public function test_only_admins_reach_testers_campaigns_and_settings(): void
    {
        $this->actingAs(User::factory()->create());
        foreach (self::PAGES as $route) {
            $this->get(route($route))->assertForbidden();
        }
        $this->post(route('admin.testers.download'), ['format' => 'google_play'])->assertForbidden();

        $this->tester('a@example.com');
        $this->actingAs($this->admin());
        foreach (self::PAGES as $route) {
            $this->get(route($route))->assertOk();
        }
    }

    public function test_live_status_needs_a_store_link_and_totals_can_be_recorded(): void
    {
        $this->actingAs($this->admin());
        $base = ['emails_per_minute' => 10, 'emails_per_day' => 200, 'release_status' => 'production'];
        $this->put(route('admin.testers.settings.update'), $base)->assertSessionHasErrors('public_store_url');
        $this->put(route('admin.testers.settings.update'), $base + ['test_opt_in_url' => 'https://evil.test/x'])->assertSessionHasErrors('test_opt_in_url');

        $this->post(route('admin.testers.snapshots.store'), ['opted_in_count' => 14, 'observed_on' => today()->toDateString(), 'note' => 'Morning check'])
            ->assertSessionHas('success');
        $this->get(route('admin.testers.index'))->assertSee('Morning check');
    }
}
