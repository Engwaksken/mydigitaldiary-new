<?php

namespace Tests\Feature\Campaigns;

use App\Mail\CampaignMail;
use App\Models\EmailCampaign;
use App\Models\EngagementAudit;
use App\Models\EngagementSetting;
use App\Models\TesterProfile;
use App\Models\User;
use App\Services\CampaignAudience;
use App\Services\CampaignMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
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

    private function useGroup(): void
    {
        EngagementSetting::current()->update([
            'tester_access' => 'google_group', 'google_group_url' => 'https://groups.google.com/g/diary-testers',
            'test_opt_in_url' => 'https://play.google.com/apps/testing/com.example', 'support_email' => 'help@example.com',
        ]);
    }

    public function test_google_group_settings_need_a_real_group_link_and_the_test_link(): void
    {
        $this->actingAs($this->admin());
        $save = fn (array $data) => $this->put(route('admin.testers.settings.update'), $data + [
            'emails_per_minute' => 10, 'emails_per_day' => 200, 'release_status' => 'closed_testing', 'tester_access' => 'google_group',
        ]);

        $save([])->assertSessionHasErrors(['google_group_url', 'test_opt_in_url']);
        foreach (['https://evil.test/g/x', 'https://groups.google.com/my-groups', 'https://groups.google.com.evil.test/g/x'] as $bad) {
            $save(['google_group_url' => $bad])->assertSessionHasErrors('google_group_url');
        }
        foreach (['https://groups.google.com/a/example.org/g/testers', 'https://groups.google.com/u/1/g/testers', 'https://groups.google.com/g/diary-testers'] as $good) {
            $save(['google_group_url' => $good, 'test_opt_in_url' => 'https://play.google.com/apps/testing/com.example'])->assertSessionHasNoErrors();
        }
        $this->assertTrue(EngagementSetting::current()->usesGoogleGroup());
        $save(['tester_access' => 'email_list'])->assertSessionHasNoErrors();
        $this->assertFalse(EngagementSetting::current()->usesGoogleGroup());
    }

    public function test_with_a_google_group_testers_get_the_joining_steps_straight_away(): void
    {
        $tester = $this->tester('phone@example.com');
        $this->actingAs($tester->user);

        $this->get('/app-testing')->assertDontSee('groups.google.com')->assertSee('We will email you the joining steps');
        $this->post('/app-testing', ['action' => 'joined']);
        $this->assertNull($tester->refresh()->self_reported_joined_at);

        $this->useGroup();
        $this->get('/app-testing')->assertSeeInOrder(['https://groups.google.com/g/diary-testers', 'https://play.google.com/apps/testing/com.example', 'I have joined the test']);
        $this->post('/app-testing', ['action' => 'joined']);
        $this->assertNotNull($tester->refresh()->self_reported_joined_at);
        $this->get('/app-testing')->assertSee('Send feedback')->assertSee('testers group');

        $this->post('/app-testing', ['action' => 'withdraw'])->assertSessionHas('status', fn (string $text) => str_contains($text, 'also leave our testers group'));
    }

    public function test_google_group_campaigns_reach_everyone_who_agreed_and_include_the_group_link(): void
    {
        $tester = $this->tester('phone@example.com');
        $this->tester('gone@example.com', ['withdrawn_at' => now()]);
        $make = fn (string $type) => new EmailCampaign(['type' => $type] + EmailCampaign::templates()[$type]);
        $reached = fn (string $type) => array_keys(app(CampaignAudience::class)->resolve($make($type))['recipients']);
        $this->assertSame([], $reached('test_invite'));
        $old = $make('test_invite');

        $this->useGroup();
        foreach (['test_invite', 'reminder'] as $type) {
            $this->assertSame([(int) $tester->user_id], $reached($type));
            $this->assertSame([], CampaignMessage::problems($make($type)));
            $this->assertStringContainsString('href="https://groups.google.com/g/diary-testers"', (string) CampaignMessage::html($make($type), $tester->user, '#000'));
        }
        $this->assertSame([], CampaignMessage::problems($make('recruitment')));
        $this->assertStringContainsString('{{tester_group_url}}', implode(' ', CampaignMessage::problems($old)));
        $new = $make('test_invite');

        $this->actingAs($this->admin());
        $this->get(route('admin.testers.index'))->assertOk()->assertSee('Testers join through your Google Group')->assertDontSee('Mark ticked as on Play list')->assertSee('Can join through the group');
        $this->get(route('admin.testers.export'))->assertOk()->assertSee('you do not need to upload this file');
        $this->get(route('admin.campaigns.create', ['type' => 'test_invite']))->assertOk()->assertSee('Everyone who agreed to test')->assertSee('tester_group_url');

        EngagementSetting::current()->update(['tester_access' => 'email_list']);
        $this->assertStringContainsString('remove {{tester_group_url}}', implode(' ', CampaignMessage::problems($new)));
    }

    /** Runs the scheduled sender a few times; returns who was emailed. */
    private function emailed(): array
    {
        Mail::fake();
        foreach (range(1, 3) as $ignored) {
            $this->artisan('campaigns:send')->assertSuccessful();
            $this->travel(1)->minutes();
        }

        return Mail::sent(CampaignMail::class)->map(fn ($mail) => $mail->to[0]['address'])->sort()->values()->all();
    }

    public function test_with_an_email_list_the_steps_are_sent_once_after_the_admin_lists_someone(): void
    {
        $listed = $this->tester('a@example.com', ['exported_at' => now()], ['email' => 'ann@example.com']);
        $this->tester('b@example.com', [], ['email' => 'ben@example.com']);
        $this->tester('c@example.com', ['added_to_play_at' => now(), 'self_reported_joined_at' => now()]);
        $this->tester('d@example.com', ['added_to_play_at' => now(), 'withdrawn_at' => now()]);
        $this->actingAs($this->admin());
        $this->assertSame([], $this->emailed());

        $this->post(route('admin.testers.mark-listed'), ['ids' => [$listed->id]])->assertSessionHas('success');
        // Nothing half-finished goes out while the link is missing, and the admin is told.
        $this->assertSame([], $this->emailed());
        $this->get(route('admin.testers.index'))->assertSee('Add the closed test link')->assertSee('1 person agreed and is waiting for you')->assertSee('Not emailed');

        EngagementSetting::current()->update(['support_email' => 'help@example.com', 'test_opt_in_url' => 'https://play.google.com/apps/testing/com.example']);
        $this->assertSame(['ann@example.com'], $this->emailed());
        $this->assertSame([], $this->emailed());
        $this->get(route('admin.testers.index'))->assertDontSee('Joining steps are not being emailed')->assertSee('Emailed '.now()->format('j M Y'));
        $this->get(route('admin.campaigns.index'))->assertOk();
        $this->get(route('admin.campaigns.show', EmailCampaign::sole()))->assertOk();
    }

    public function test_with_a_google_group_the_steps_are_emailed_after_agreeing_and_pausing_stops_them(): void
    {
        $this->useGroup();
        $agree = function (string $email): User {
            $user = User::factory()->create(['email' => $email]);
            $this->actingAs($user)->post('/app-testing', ['action' => 'confirm', 'google_email' => $email, 'consent' => '1'])
                ->assertSessionHas('status', fn (string $text) => str_contains($text, 'steps below'));

            return $user;
        };

        $agree('ann@example.com');
        $this->assertSame(['ann@example.com'], $this->emailed());
        $agree('ben@example.com');
        $this->assertSame(['ben@example.com'], $this->emailed());
        $this->assertSame(2, EmailCampaign::sole()->recipients()->count());

        EmailCampaign::sole()->update(['status' => EmailCampaign::PAUSED]);
        $agree('cat@example.com');
        $this->assertSame([], $this->emailed());
        EmailCampaign::sole()->update(['status' => EmailCampaign::SENT]);
        $this->assertSame(['cat@example.com'], $this->emailed());
    }

    public function test_switching_to_a_group_sends_the_group_steps_to_people_who_had_the_old_ones(): void
    {
        $this->useGroup();
        EngagementSetting::current()->update(['tester_access' => 'email_list']);
        $this->tester('a@example.com', ['added_to_play_at' => now()], ['email' => 'ann@example.com']);
        $this->assertSame(['ann@example.com'], $this->emailed());

        EngagementSetting::current()->update(['tester_access' => 'google_group']);
        $this->assertSame(['ann@example.com'], $this->emailed());
        $this->assertStringContainsString('tester_group_url', EmailCampaign::latest('id')->first()->body);
        $this->assertSame([], $this->emailed());

        EngagementSetting::current()->update(['release_status' => 'production']);
        $this->tester('b@example.com', [], ['email' => 'ben@example.com']);
        $this->assertSame([], $this->emailed());
    }

    public function test_live_status_needs_a_store_link_and_totals_can_be_recorded(): void
    {
        $this->actingAs($this->admin());
        $base = ['emails_per_minute' => 10, 'emails_per_day' => 200, 'release_status' => 'production', 'tester_access' => 'email_list'];
        $this->put(route('admin.testers.settings.update'), $base)->assertSessionHasErrors('public_store_url');
        $this->put(route('admin.testers.settings.update'), $base + ['test_opt_in_url' => 'https://evil.test/x'])->assertSessionHasErrors('test_opt_in_url');

        $this->post(route('admin.testers.snapshots.store'), ['opted_in_count' => 14, 'observed_on' => today()->toDateString(), 'note' => 'Morning check'])
            ->assertSessionHas('success');
        $this->get(route('admin.testers.index'))->assertSee('Morning check');
    }
}
