<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\CampaignMail;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EngagementAudit;
use App\Models\EngagementSetting;
use App\Models\TesterProfile;
use App\Models\User;
use App\Services\AdminUserSelection;
use App\Services\CampaignAudience;
use App\Services\CampaignMessage;
use App\Services\SendTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Draft, test, approve and watch bulk emails. Nothing is sent from a page
 * request except the test email: campaigns:send does the rest in batches.
 */
class AdminEmailCampaignController extends Controller
{
    public function index(): View
    {
        return view('admin.campaigns.index', [
            'types' => EmailCampaign::templates(),
            'campaigns' => EmailCampaign::query()->with('creator')
                ->withCount(['recipients', 'recipients as sent_count' => fn ($query) => $query->where('status', EmailCampaignRecipient::SENT)])
                ->latest('id')->paginate(20),
        ]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        $types = EmailCampaign::templates();
        $token = (string) $request->old('selection', $request->query('selection', ''));
        $selection = $token !== '' ? AdminUserSelection::get($token) : null;

        if ($token !== '' && $selection === null) {
            return redirect()->route('admin.users.index')->withErrors(['bulk' => 'That selection has expired. Select the users again.']);
        }

        $type = (string) $request->old('type', $request->query('type', ''));
        if (! isset($types[$type])) {
            // Coming from the Users page: choose what to send first.
            return view('admin.campaigns.choose', ['types' => $types, 'token' => $token, 'selection' => $selection]);
        }

        return view('admin.campaigns.form', [
            'campaign' => new EmailCampaign(['type' => $type, 'subject' => $types[$type]['subject'], 'body' => $types[$type]['body']]),
            'token' => $token,
            'audienceLabel' => $selection ? count($selection['ids']).' selected: '.$selection['description'] : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $type = $request->validate(['type' => ['required', Rule::in(array_keys(EmailCampaign::types()))]])['type'];
        $data = $this->validated($request);
        $token = (string) $request->input('selection', '');
        $selection = $token !== '' ? AdminUserSelection::get($token) : null;

        if ($token !== '' && $selection === null) {
            return redirect()->route('admin.users.index')->withErrors(['bulk' => 'That selection has expired. Select the users again.']);
        }

        $campaign = EmailCampaign::create($data + [
            'type' => $type,
            'recipient_ids' => $selection['ids'] ?? null,
            'audience_label' => $selection ? mb_substr($selection['description'], 0, 250) : null,
            'created_by' => $request->user()->id,
        ]);

        return redirect()->route('admin.campaigns.show', $campaign)->with('success', 'Draft saved. Check the preview, then send yourself a test.');
    }

    public function edit(EmailCampaign $campaign): View|RedirectResponse
    {
        if (! $campaign->isDraft()) {
            return redirect()->route('admin.campaigns.show', $campaign)->with('error', 'Only a draft can be edited.');
        }

        return view('admin.campaigns.form', ['campaign' => $campaign, 'token' => '', 'audienceLabel' => $campaign->audience_label]);
    }

    public function update(Request $request, EmailCampaign $campaign): RedirectResponse
    {
        // Edits need a new test email before approval.
        $saved = $campaign->transition([EmailCampaign::DRAFT], EmailCampaign::DRAFT, $this->validated($request) + ['test_sent_at' => null]);

        return redirect()->route('admin.campaigns.show', $campaign)
            ->with($saved ? 'success' : 'error', $saved ? 'Draft saved. Send yourself a new test before approving.' : 'Only a draft can be edited.');
    }

    public function show(Request $request, EmailCampaign $campaign, CampaignAudience $audience): View
    {
        $counts = $campaign->recipients()->groupBy('status')->selectRaw('status, COUNT(*) AS total')->pluck('total', 'status');
        $sentTo = $campaign->recipients()->where('status', EmailCampaignRecipient::SENT)->select('user_id');

        return view('admin.campaigns.show', [
            'campaign' => $campaign->loadMissing('creator'),
            'settings' => EngagementSetting::current(),
            'problems' => $campaign->isDraft() ? CampaignMessage::problems($campaign) : [],
            'audience' => $campaign->isDraft() ? $audience->resolve($campaign) : null,
            'subject' => CampaignMessage::subject($campaign, $request->user()),
            'preview' => (new CampaignMail($campaign, $request->user()))->render(),
            'counts' => $counts,
            'agreed' => $campaign->type === EmailCampaign::RECRUITMENT && $campaign->approved_at
                ? TesterProfile::query()->whereIn('user_id', $sentTo)->where('confirmed_at', '>=', $campaign->approved_at)->count() : null,
            'recipients' => $campaign->isDraft() ? null : $campaign->recipients()->with('user:id,name')->orderBy('id')->paginate(50),
            'minScheduledFor' => SendTime::minInput(),
            'timezone' => SendTime::timezone(),
        ]);
    }

    /** Sends the draft to the signed-in admin only. */
    public function test(Request $request, EmailCampaign $campaign): RedirectResponse
    {
        if (! $campaign->isDraft()) {
            return back()->with('error', 'Only a draft can be tested.');
        }
        if ($problems = CampaignMessage::problems($campaign)) {
            return back()->with('error', $problems[0]);
        }

        try {
            Mail::to($request->user()->email)->send(new CampaignMail($campaign, $request->user(), isTest: true));
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'The test email could not be sent. Check the mail settings on the server.');
        }

        $campaign->update(['test_sent_at' => now()]);

        return back()->with('success', 'Test sent to '.$request->user()->email.'. Check it on your phone before approving.');
    }

    /** Fixes the recipient list and hands the campaign to the scheduled sender. */
    public function approve(Request $request, EmailCampaign $campaign, CampaignAudience $audience): RedirectResponse
    {
        $data = $request->validate(['expected_count' => ['required', 'integer', 'min:1']] + SendTime::rules());

        if ($campaign->test_sent_at === null) {
            return back()->with('error', 'Send yourself a test email first.');
        }
        if ($problems = CampaignMessage::problems($campaign)) {
            return back()->with('error', $problems[0]);
        }

        $recipients = $audience->resolve($campaign)['recipients'];
        if (count($recipients) !== (int) $data['expected_count']) {
            return back()->with('error', 'The number of people who can receive this has changed to '.count($recipients).'. Check it and approve again.');
        }

        $scheduledAt = SendTime::fromRequest($request);
        $approved = DB::transaction(function () use ($campaign, $recipients, $scheduledAt, $request): bool {
            $moved = $campaign->transition([EmailCampaign::DRAFT], $scheduledAt ? EmailCampaign::SCHEDULED : EmailCampaign::SENDING, [
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'scheduled_at' => $scheduledAt,
            ]);
            if (! $moved) {
                return false;
            }

            collect($recipients)->map(fn (string $email, int $userId) => [
                'email_campaign_id' => $campaign->id,
                'user_id' => $userId,
                'email' => $email,
                'status' => EmailCampaignRecipient::PENDING,
                'created_at' => now(),
                'updated_at' => now(),
            ])->chunk(500)->each(fn ($rows) => EmailCampaignRecipient::query()->insert($rows->values()->all()));

            EngagementAudit::log('campaign.approved', ['campaign_id' => $campaign->id, 'type' => $campaign->type, 'recipients' => count($recipients)]);

            return true;
        });

        if (! $approved) {
            return back()->with('error', 'This campaign has already been approved.');
        }

        return redirect()->route('admin.campaigns.show', $campaign)->with('success', $scheduledAt
            ? 'Scheduled for '.SendTime::format($scheduledAt).' ('.SendTime::timezone().').'
            : 'Approved. Emails start going out within a minute.');
    }

    public function pause(EmailCampaign $campaign): RedirectResponse
    {
        return $this->move($campaign, [EmailCampaign::SENDING, EmailCampaign::SCHEDULED], EmailCampaign::PAUSED, 'paused', 'Paused. Nobody else will be emailed until you resume.');
    }

    public function resume(EmailCampaign $campaign): RedirectResponse
    {
        // Still waiting for its scheduled time: go back to waiting, not straight to sending.
        $to = $campaign->scheduled_at?->isFuture() ? EmailCampaign::SCHEDULED : EmailCampaign::SENDING;

        return $this->move($campaign, [EmailCampaign::PAUSED], $to, 'resumed', 'Resumed.', ['last_error' => null]);
    }

    public function cancel(EmailCampaign $campaign): RedirectResponse
    {
        $response = $this->move($campaign, [EmailCampaign::SENDING, EmailCampaign::SCHEDULED, EmailCampaign::PAUSED], EmailCampaign::CANCELLED, 'cancelled', 'Cancelled. People already emailed are listed below.', ['finished_at' => now()]);

        if ($campaign->status === EmailCampaign::CANCELLED) {
            $campaign->recipients()->where('status', EmailCampaignRecipient::PENDING)
                ->update(['status' => EmailCampaignRecipient::SKIPPED, 'reason' => 'Campaign cancelled']);
        }

        return $response;
    }

    /** Drafts only: a campaign that went out is kept as the record of who was emailed. */
    public function destroy(EmailCampaign $campaign): RedirectResponse
    {
        $deleted = EmailCampaign::query()->whereKey($campaign->id)->where('status', EmailCampaign::DRAFT)->delete() === 1;

        return redirect()->route('admin.campaigns.index')
            ->with($deleted ? 'success' : 'error', $deleted ? 'Draft deleted.' : 'Only a draft can be deleted.');
    }

    private function move(EmailCampaign $campaign, array $from, string $to, string $action, string $message, array $extra = []): RedirectResponse
    {
        if (! $campaign->transition($from, $to, $extra)) {
            return back()->with('error', 'This campaign is '.$campaign->status.', so it cannot be '.$action.'.');
        }

        EngagementAudit::log("campaign.{$action}", ['campaign_id' => $campaign->id]);

        return back()->with('success', $message);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:10000'],
            'max_recipients' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);

        return $data + ['max_recipients' => null, 'include_past_recipients' => $request->boolean('include_past_recipients')];
    }
}
