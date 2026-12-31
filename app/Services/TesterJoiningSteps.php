<?php

namespace App\Services;

use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient as Recipient;
use App\Models\EngagementSetting;
use App\Models\TesterProfile;
use Illuminate\Support\Facades\DB;

/**
 * Emails the closed test link and installing steps to each tester once they
 * can use them: as soon as they agree with a Google Group, or once an admin
 * marks them as on the Play Console list. Run every minute by campaigns:send.
 *
 * They go out as a "Closed test invitation" campaign, so the sending limits,
 * unsubscribes, history and Pause all apply. Pausing it stops new ones too.
 */
class TesterJoiningSteps
{
    public const LABEL = 'Automatic: testers whose access is ready';

    public function __construct(private readonly CampaignAudience $audience)
    {
    }

    /** @return int people added to the automatic campaign */
    public function queue(): int
    {
        $settings = EngagementSetting::current();
        if ($settings->release_status === EngagementSetting::PRODUCTION || ($ids = $this->waiting($settings)) === []) {
            return 0;
        }

        $latest = EmailCampaign::query()->where('type', EmailCampaign::TEST_INVITE)->where('audience_label', self::LABEL)->latest('id')->first();
        $draft = $this->draft($ids);
        if ($latest?->status === EmailCampaign::PAUSED || CampaignMessage::problems($draft) !== []) {
            return 0;
        }

        $people = $this->audience->resolve($draft)['recipients'];
        if ($people === []) {
            return 0;
        }

        return DB::transaction(function () use ($latest, $draft, $people): int {
            $campaign = $latest && $this->canExtend($latest, $draft, $people) ? $latest : null;
            if ($campaign === null) {
                $campaign = $draft;
                $campaign->fill(['recipient_ids' => null, 'status' => EmailCampaign::SENDING, 'approved_at' => now()])->save();
            }
            foreach ($people as $userId => $email) {
                $campaign->recipients()->create(['user_id' => $userId, 'email' => $email, 'status' => Recipient::PENDING]);
            }

            return count($people);
        });
    }

    /** @return list<string> settings that stop the steps from being sent */
    public function problems(): array
    {
        return CampaignMessage::problems($this->draft([]));
    }

    /** @return list<int> users who can open the test but have not been sent how since they got access */
    private function waiting(EngagementSetting $settings): array
    {
        $usesGroup = $settings->usesGoogleGroup();
        $ready = $usesGroup ? 'confirmed_at' : 'added_to_play_at';

        return TesterProfile::query()
            ->whereNull('withdrawn_at')->whereNull('self_reported_joined_at')->whereNotNull($ready)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('email_campaign_recipients as r')
                ->join('email_campaigns as c', 'c.id', '=', 'r.email_campaign_id')
                ->whereColumn('r.user_id', 'tester_profiles.user_id')
                ->whereColumn('r.created_at', '>=', 'tester_profiles.'.$ready)
                ->where('c.type', EmailCampaign::TEST_INVITE)
                // Steps from before the switch to a group do not mention the group.
                ->when($usesGroup, fn ($q) => $q->where('c.body', 'like', '%tester_group_url%'))
                // One automatic try each, whatever came of it.
                ->where(fn ($q) => $q->whereIn('r.status', Recipient::RECEIVED)->orWhere('c.audience_label', self::LABEL)))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    private function draft(array $ids): EmailCampaign
    {
        $template = EmailCampaign::templates()[EmailCampaign::TEST_INVITE];

        return new EmailCampaign([
            'type' => EmailCampaign::TEST_INVITE, 'subject' => $template['subject'], 'body' => $template['body'],
            'audience_label' => self::LABEL, 'recipient_ids' => $ids, 'include_past_recipients' => true,
        ]);
    }

    /** One campaign is reused while the wording is the same, unless someone needs a second email. */
    private function canExtend(EmailCampaign $latest, EmailCampaign $draft, array $people): bool
    {
        return $latest->subject === $draft->subject && $latest->body === $draft->body
            && ! $latest->recipients()->where(fn ($query) => $query->whereIn('user_id', array_keys($people))->orWhereIn('email', array_values($people)))->exists()
            && $latest->transition([EmailCampaign::SENDING, EmailCampaign::SENT], EmailCampaign::SENDING, ['finished_at' => null]);
    }
}
