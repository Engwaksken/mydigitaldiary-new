<?php

namespace Tests\Feature\Campaigns;

use App\Mail\CampaignMail;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailSuppression;
use App\Models\EngagementSetting;
use App\Models\TesterProfile;
use App\Models\User;
use App\Services\AnnouncementAudience;
use App\Services\CampaignMessage;
use App\Services\CampaignSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class EmailCampaignTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // Blocked, so the admin is never one of the recipients.
        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Ada Admin']);
        EmailSuppression::add($this->admin->email, EmailSuppression::BLOCKED);
        EngagementSetting::current()->update(['support_email' => 'help@example.com', 'test_opt_in_url' => 'https://play.google.com/apps/testing/com.example']);
    }

    private function draft(string $type = 'recruitment', array $extra = []): EmailCampaign
    {
        $template = EmailCampaign::types()[$type];

        return EmailCampaign::create($extra + ['type' => $type, 'subject' => $template['subject'], 'body' => $template['body'], 'test_sent_at' => now()]);
    }

    private function approve(EmailCampaign $campaign, int $count): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('admin.campaigns.approve', $campaign), ['expected_count' => $count, 'when' => 'now']);
    }

    private function failingMail(string $message, int $code = 0): void
    {
        $pending = \Mockery::mock();
        $pending->shouldReceive('send')->andThrow(new TransportException($message, $code));
        Mail::shouldReceive('to')->andReturn($pending);
    }

    public function test_draft_test_approve_and_send_flow(): void
    {
        Mail::fake();
        $users = User::factory()->count(2)->create();
        User::factory()->create(['email_verified_at' => null]);
        User::factory()->create(['suspended_at' => now()]);
        User::factory()->create(['engagement_notification_preferences' => [AnnouncementAudience::EMAIL_PREFERENCE => false]]);
        $template = ['type' => 'recruitment'] + EmailCampaign::types()['recruitment'];

        $this->actingAs($this->admin)->get(route('admin.campaigns.create', ['type' => 'recruitment']))->assertOk()->assertSee('{{interest_url}}');
        $this->post(route('admin.campaigns.store'), $template)->assertRedirect();
        $campaign = EmailCampaign::firstOrFail();

        $this->get(route('admin.campaigns.show', $campaign))->assertOk()
            ->assertSee('Left out: Unsubscribed')->assertSee('Left out: Suspended account')->assertSee('Left out: Email not verified')
            ->assertSee('name="expected_count" value="2"', false);

        $this->approve($campaign, 2)->assertSessionHas('error', 'Send yourself a test email first.');
        $this->post(route('admin.campaigns.test', $campaign))->assertSessionHas('success');
        Mail::assertSent(CampaignMail::class, fn ($mail) => $mail->isTest && $mail->hasTo($this->admin->email));

        $this->approve($campaign, 5)->assertSessionHas('error');
        $this->assertTrue($campaign->refresh()->isDraft());
        $this->approve($campaign, 2)->assertSessionHas('success');
        $this->approve($campaign, 2)->assertSessionHas('error');

        $this->artisan('campaigns:send')->assertSuccessful();
        $this->artisan('campaigns:send')->assertSuccessful();

        foreach ($users as $user) {
            $this->assertCount(1, Mail::sent(CampaignMail::class, fn ($mail) => ! $mail->isTest && $mail->hasTo($user->email) && count($mail->to) === 1));
        }
        $this->assertCount(3, Mail::sent(CampaignMail::class));
        $this->assertSame(EmailCampaign::SENT, $campaign->refresh()->status);
        $this->get(route('admin.campaigns.show', $campaign))->assertOk()->assertSee($users[0]->email);
    }

    public function test_someone_who_unsubscribes_while_waiting_is_not_emailed(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $campaign = $this->draft();
        $this->approve($campaign, 1);

        $this->post(CampaignMessage::unsubscribeUrl($user), ['List-Unsubscribe' => 'One-Click'])->assertOk();
        app(CampaignSender::class)->run();

        Mail::assertNothingSent();
        $recipient = $campaign->recipients()->first();
        $this->assertSame(['skipped', 'Unsubscribed'], [$recipient->status, $recipient->reason]);
    }

    public function test_limits_waves_and_no_second_recruitment_email(): void
    {
        Mail::fake();
        User::factory()->count(5)->create();
        EngagementSetting::current()->update(['emails_per_minute' => 2, 'emails_per_day' => 3]);
        $campaign = $this->draft('recruitment', ['max_recipients' => 4]);
        $this->approve($campaign, 4);

        $sender = app(CampaignSender::class);
        $this->assertSame([2, 1, 0], [$sender->run(), $sender->run(), $sender->run()]);
        $this->travel(1)->days();
        $this->assertSame(1, $sender->run());

        // Only the fifth person is left for the next wave.
        $this->approve($this->draft(), 1)->assertSessionHas('success');
        $this->assertSame(5, EmailCampaignRecipient::distinct()->count('user_id'));
    }

    public function test_pause_resume_and_cancel(): void
    {
        Mail::fake();
        User::factory()->count(2)->create();
        $campaign = $this->draft();
        $this->approve($campaign, 2);
        $sender = app(CampaignSender::class);

        $this->post(route('admin.campaigns.pause', $campaign))->assertSessionHas('success');
        $this->assertSame(0, $sender->run());
        EngagementSetting::current()->update(['emails_per_minute' => 1]);
        $this->post(route('admin.campaigns.resume', $campaign));
        $this->assertSame(1, $sender->run());
        $this->post(route('admin.campaigns.cancel', $campaign));
        $this->assertSame(0, $sender->run());
        $this->assertSame(['sent', 'skipped'], $campaign->recipients()->orderBy('id')->pluck('status')->all());
    }

    public function test_scheduled_campaign_waits_for_its_time(): void
    {
        Mail::fake();
        User::factory()->create();
        $campaign = $this->draft();
        $this->actingAs($this->admin)->post(route('admin.campaigns.approve', $campaign), [
            'expected_count' => 1, 'when' => 'later', 'scheduled_for' => now()->addHour()->format('Y-m-d\TH:i'),
        ])->assertSessionHas('success');

        $this->assertSame(0, app(CampaignSender::class)->run());
        $this->travel(61)->minutes();
        $this->assertSame(1, app(CampaignSender::class)->run());
    }

    public function test_unknown_mailbox_is_suppressed_and_never_retried(): void
    {
        $user = User::factory()->create();
        $campaign = $this->draft();
        $this->approve($campaign, 1);
        $this->failingMail('Expected response code "250" but got code "550", with message "550 5.1.1 <'.$user->email.'> User unknown".', 550);

        app(CampaignSender::class)->run();

        $recipient = $campaign->recipients()->first();
        $this->assertSame('bounced', $recipient->status);
        $this->assertStringNotContainsString($user->email, $recipient->reason);
        $this->assertTrue(EmailSuppression::where('email', $user->email)->where('reason', 'bounced')->exists());
        $this->assertSame(EmailCampaign::SENT, $campaign->refresh()->status);
    }

    public function test_mail_server_outage_retries_later_then_pauses_without_losing_anyone(): void
    {
        User::factory()->create();
        $campaign = $this->draft();
        $this->approve($campaign, 1);
        $this->failingMail('Connection could not be established');
        $sender = app(CampaignSender::class);

        $sender->run();
        $sender->run(); // still backing off
        $this->assertSame(1, $campaign->recipients()->first()->attempts);
        $this->travel(6)->minutes();
        $sender->run();
        $this->travel(31)->minutes();
        $sender->run();

        $this->assertSame(EmailCampaign::PAUSED, $campaign->refresh()->status);
        $this->assertStringContainsString('Connection', $campaign->last_error);
        $this->assertSame('pending', $campaign->recipients()->first()->status);
        $this->assertSame(1, EmailSuppression::count()); // only the admin from setUp
    }

    public function test_interrupted_send_is_marked_unknown_not_repeated(): void
    {
        Mail::fake();
        User::factory()->create();
        $campaign = $this->draft();
        $this->approve($campaign, 1);
        $campaign->recipients()->update(['status' => 'sending']);

        $this->travel(20)->minutes();
        app(CampaignSender::class)->run();

        Mail::assertNothingSent();
        $this->assertSame('unknown', $campaign->recipients()->first()->status);
    }

    public function test_invitations_only_reach_testers_on_the_play_list(): void
    {
        $make = fn (array $extra) => TesterProfile::create($extra + [
            'user_id' => User::factory()->create()->id, 'google_email' => fake()->unique()->safeEmail(),
            'confirmed_at' => now(), 'consent_at' => now(), 'consent_version' => 'v', 'consent_source' => 'signed_in',
        ]);
        User::factory()->create();
        $make([]);
        $make(['added_to_play_at' => now(), 'withdrawn_at' => now()]);
        $ready = $make(['added_to_play_at' => now()]);

        $campaign = $this->draft('test_invite');
        $this->approve($campaign, 1)->assertSessionHas('success');
        $this->assertSame([(int) $ready->user_id], $campaign->recipients()->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_missing_links_and_unreleased_app_block_sending(): void
    {
        User::factory()->create();
        EngagementSetting::current()->update(['test_opt_in_url' => null]);

        $this->assertStringContainsString('closed test link', implode(' ', CampaignMessage::problems($this->draft('test_invite'))));

        $launch = $this->draft('public_launch');
        $this->approve($launch, 1)->assertSessionHas('error');
        EngagementSetting::current()->update(['public_store_url' => 'https://play.google.com/store/apps/details?id=x']);
        $this->approve($launch, 1)->assertSessionHas('error', 'The app is not marked as live on Google Play in Testing settings.');
        EngagementSetting::current()->update(['release_status' => 'production']);
        $this->approve($launch, 1)->assertSessionHas('success');

        $this->assertStringContainsString('{{nope}}', CampaignMessage::problems($this->draft('release_update', ['body' => 'Hi {{nope}}']))[0]);
    }

    public function test_real_message_has_working_links_escaped_text_and_unsubscribe_headers(): void
    {
        $user = User::factory()->create(['name' => 'Zoe <b>Okello']);
        $campaign = $this->draft('recruitment', ['body' => "Dear {{first_name}},\n\n<script>alert(1)</script> see https://example.com/a_b.\n\n{{interest_url}}"]);

        Mail::to($user->email)->send(new CampaignMail($campaign, $user));
        $message = app('mailer')->getSymfonyTransport()->messages()->first()->getOriginalMessage();

        $this->assertStringNotContainsString('<script>', $message->getHtmlBody());
        $this->assertStringContainsString('<a href="https://example.com/a_b"', $message->getHtmlBody());
        $this->assertStringNotContainsString('{{', $message->getHtmlBody().$message->getTextBody());
        $this->assertSame('List-Unsubscribe=One-Click', $message->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString());

        preg_match('~https?://\S+/app-testing/\S+~', $message->getTextBody(), $text);
        preg_match('~href="([^"]+/app-testing/[^"]+)"~', $message->getHtmlBody(), $html);
        $this->get($text[0])->assertOk();
        $this->get(html_entity_decode($html[1]))->assertOk();
    }

    public function test_users_page_selection_starts_a_campaign_for_those_users(): void
    {
        $picked = User::factory()->create();
        User::factory()->create();

        $url = $this->actingAs($this->admin)->post(route('admin.users.bulk'), ['ids' => [$picked->id], 'action' => 'campaign'])
            ->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->get($url)->assertOk()->assertSee('To 1 selected user');

        $this->post(route('admin.campaigns.store'), ['type' => 'recruitment', 'selection' => $query['selection']] + EmailCampaign::types()['recruitment']);
        $this->assertSame([$picked->id], EmailCampaign::firstOrFail()->recipient_ids);

        foreach (['agreed', 'invited', 'never', 'unsubscribed'] as $testing) {
            $this->get(route('admin.users.index', ['testing' => $testing]))->assertOk();
        }
    }
}
