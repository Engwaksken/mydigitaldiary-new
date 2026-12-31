<?php

namespace App\Services;

use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailSuppression;
use App\Models\EngagementSetting;
use App\Models\TesterProfile;
use App\Models\User;
use App\Models\UserActivityDay;

/**
 * Who may receive a campaign, and why everyone else is left out. The same
 * rules give the preview count, the approved list and the last check right
 * before each email, so the numbers always agree.
 */
class CampaignAudience
{
    public function __construct(private readonly AnnouncementAudience $preferences)
    {
    }

    /**
     * Most recently active people first, so a small first wave reaches those
     * likeliest to reply.
     *
     * @return array{recipients: array<int, string>, excluded: array<string, int>, held_back: int}
     *   recipients is user id => email; held_back were eligible but over the wave size
     */
    public function resolve(EmailCampaign $campaign): array
    {
        $recipients = [];
        $excluded = [];
        $seen = [];

        $context = $this->context($campaign);

        User::query()
            ->when($campaign->recipient_ids !== null, fn ($query) => $query->whereIn('id', $campaign->recipient_ids))
            ->orderByDesc(UserActivityDay::query()->selectRaw('MAX(last_seen_at)')->whereColumn('user_id', 'users.id'))
            ->orderBy('id')
            ->get()
            ->each(function (User $user) use ($campaign, $context, &$recipients, &$excluded, &$seen): void {
                $email = mb_strtolower(trim((string) $user->email));
                $reason = $this->reason($user, $campaign, $context)
                    ?? (isset($seen[$email]) ? 'Duplicate email address' : null);

                if ($reason !== null) {
                    $excluded[$reason] = ($excluded[$reason] ?? 0) + 1;

                    return;
                }

                $seen[$email] = true;
                $recipients[$user->id] = $email;
            });

        arsort($excluded);
        $eligible = count($recipients);
        if ($campaign->max_recipients) {
            $recipients = array_slice($recipients, 0, $campaign->max_recipients, true);
        }

        return ['recipients' => $recipients, 'excluded' => $excluded, 'held_back' => $eligible - count($recipients)];
    }

    /** Rechecked for one person immediately before sending; null means go ahead. */
    public function reasonToSkip(User $user, EmailCampaign $campaign): ?string
    {
        return $this->reason($user, $campaign, $this->context($campaign, $user));
    }

    /** @return array{suppressed: array<string, mixed>, testers: \Illuminate\Support\Collection, received: array<int, mixed>, uses_group: bool} */
    private function context(EmailCampaign $campaign, ?User $only = null): array
    {
        return [
            'suppressed' => EmailSuppression::query()
                ->when($only, fn ($query) => $query->where('email', mb_strtolower(trim((string) $only->email))))
                ->pluck('reason', 'email')->all(),
            'testers' => TesterProfile::query()
                ->when($only, fn ($query) => $query->where('user_id', $only->id))
                ->get()->keyBy('user_id'),
            'received' => in_array($campaign->type, EmailCampaign::ONCE_ONLY, true) && ! $campaign->include_past_recipients
                ? EmailCampaignRecipient::query()
                    ->whereIn('status', EmailCampaignRecipient::RECEIVED)
                    ->when($only, fn ($query) => $query->where('user_id', $only->id))
                    ->when($campaign->id, fn ($query) => $query->where('email_campaign_id', '!=', $campaign->id))
                    ->whereHas('campaign', fn ($query) => $query->where('type', $campaign->type))
                    ->pluck('user_id', 'user_id')->all()
                : [],
            'uses_group' => EngagementSetting::current()->usesGoogleGroup(),
        ];
    }

    private function reason(User $user, EmailCampaign $campaign, array $context): ?string
    {
        $email = mb_strtolower(trim((string) $user->email));
        $tester = $context['testers'][$user->id] ?? null;

        return match (true) {
            $user->suspended_at !== null => 'Suspended account',
            $user->deletion_requested_at !== null, $user->scheduled_deletion_at !== null => 'Account being deleted',
            filter_var($email, FILTER_VALIDATE_EMAIL) === false => 'Invalid email address',
            $user->email_verified_at === null => 'Email not verified',
            isset($context['suppressed'][$email]) => $context['suppressed'][$email] === EmailSuppression::BOUNCED ? 'Email bounced before' : 'Blocked by an admin',
            ! $this->preferences->wantsEmail($user) => 'Unsubscribed',
            in_array($campaign->type, EmailCampaign::TESTERS_ONLY, true) && $tester === null => 'Has not agreed to test',
            in_array($campaign->type, EmailCampaign::TESTERS_ONLY, true) && $tester->withdrawn_at !== null => 'Withdrew from testing',
            in_array($campaign->type, EmailCampaign::TESTERS_ONLY, true) && ! $context['uses_group'] && $tester->added_to_play_at === null => 'Not on the Play Console list yet',
            $campaign->type === EmailCampaign::RECRUITMENT && $tester?->withdrawn_at !== null => 'Withdrew from testing',
            $campaign->type === EmailCampaign::RECRUITMENT && $tester !== null => 'Already agreed to test',
            isset($context['received'][$user->id]) => 'Already sent this type of email',
            default => null,
        };
    }
}
