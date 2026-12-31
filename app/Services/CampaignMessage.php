<?php

namespace App\Services;

use App\Mail\AnnouncementMail;
use App\Models\EmailCampaign;
use App\Models\EngagementSetting;
use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;

/**
 * Turns a campaign's plain text and {{placeholders}} into the subject, text
 * and HTML for one person. Admin text is always escaped; the only HTML is
 * what this class adds (paragraphs, links and buttons).
 */
class CampaignMessage
{
    private const PLACEHOLDER = '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/';

    /** How long an emailed "confirm my interest" link works. */
    private const INTEREST_LINK_DAYS = 60;

    /** @return array<string, string> */
    public static function values(User $user): array
    {
        $settings = EngagementSetting::current();

        return [
            'first_name' => AppreciationMessageService::firstName($user),
            'app_name' => SiteSetting::current()->site_name ?: 'My Digital Diary',
            'support_email' => (string) $settings->support_email,
            'interest_url' => URL::temporarySignedRoute('app-testing.show', now()->addDays(self::INTEREST_LINK_DAYS), ['user' => $user->id]),
            'test_opt_in_url' => (string) $settings->test_opt_in_url,
            'tester_group_url' => (string) $settings->google_group_url,
            'feedback_url' => route('feedback.index'),
            'public_store_url' => (string) $settings->public_store_url,
        ];
    }

    /** @return list<string> placeholder names used in the text */
    public static function used(string $text): array
    {
        preg_match_all(self::PLACEHOLDER, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** @return list<string> everything that must be fixed before this campaign can go out */
    public static function problems(EmailCampaign $campaign): array
    {
        $settings = EngagementSetting::current();
        $used = self::used($campaign->subject.' '.$campaign->body);
        $problems = [];

        foreach (array_diff($used, array_keys(config('campaigns.placeholders'))) as $unknown) {
            $problems[] = "{{{$unknown}}} is not a placeholder this app knows.";
        }

        $needed = ['support_email' => 'support email', 'test_opt_in_url' => 'closed test link', 'public_store_url' => 'public store link'];
        foreach ($needed as $field => $label) {
            if (in_array($field, $used, true) && blank($settings->{$field})) {
                $problems[] = "Add the {$label} in Testing settings.";
            }
        }

        $hasGroupLink = in_array('tester_group_url', self::used($campaign->body), true);
        if ($settings->usesGoogleGroup()) {
            // Google Play turns away anyone who opens the test before joining the group.
            if (in_array('test_opt_in_url', $used, true) && ! $hasGroupLink) {
                $problems[] = 'Testers must join your Google Group first, so add {{tester_group_url}} before the closed test link.';
            }
        } elseif (in_array('tester_group_url', $used, true)) {
            $problems[] = 'Testing settings use an email list, so remove {{tester_group_url}} from the message.';
        }

        $mustContain = [
            EmailCampaign::RECRUITMENT => 'interest_url',
            EmailCampaign::TEST_INVITE => 'test_opt_in_url',
            EmailCampaign::PUBLIC_LAUNCH => 'public_store_url',
        ][$campaign->type] ?? null;
        if ($mustContain && ! in_array($mustContain, self::used($campaign->body), true)) {
            $problems[] = "The message must include {{{$mustContain}}}.";
        }

        if ($campaign->type === EmailCampaign::PUBLIC_LAUNCH && ! $settings->isPubliclyReleased()) {
            $problems[] = 'The app is not marked as live on Google Play in Testing settings.';
        }

        return $problems;
    }

    public static function subject(EmailCampaign $campaign, User $user): string
    {
        return trim(preg_replace('/\s+/', ' ', self::fill($campaign->subject, self::values($user))) ?? '');
    }

    public static function text(EmailCampaign $campaign, User $user): string
    {
        return self::fill(self::normalised($campaign->body), self::values($user));
    }

    public static function html(EmailCampaign $campaign, User $user, string $color): HtmlString
    {
        $values = self::values($user);
        $html = '';

        foreach (preg_split('/\n{2,}/', self::normalised($campaign->body)) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }

            $button = preg_match('/^\{\{\s*([a-z_]+)\s*\}\}$/', $paragraph, $match)
                ? config('campaigns.placeholders.'.$match[1]) : null;

            if ($button && filled($values[$match[1]] ?? null)) {
                $html .= '<p style="margin:26px 0;text-align:center;"><a href="'.e($values[$match[1]]).'" style="display:inline-block;padding:14px 28px;border-radius:8px;background:'.e($color).';color:#ffffff;font-size:16px;font-weight:700;text-decoration:none;">'.e($button).'</a></p>';

                continue;
            }

            $html .= '<p style="font-size:16px;line-height:1.7;color:#374151;margin:0 0 16px;">'
                .nl2br(self::linked(self::fill($paragraph, $values)), false).'</p>';
        }

        return new HtmlString($html);
    }

    public static function unsubscribeUrl(User $user): string
    {
        return AnnouncementMail::unsubscribeUrl($user);
    }

    private static function fill(string $text, array $values): string
    {
        return preg_replace_callback(self::PLACEHOLDER, fn (array $m) => $values[$m[1]] ?? $m[0], $text) ?? $text;
    }

    private static function normalised(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }

    /** Escapes the text, then links the https addresses in it. */
    private static function linked(string $text): string
    {
        $parts = preg_split('~(https?://[^\s<>"\']*[^\s<>"\'.,;:!?)])~', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];

        return implode('', array_map(
            fn (string $part, int $i) => $i % 2 ? '<a href="'.e($part).'" style="color:#0f766e;">'.e($part).'</a>' : e($part),
            $parts,
            array_keys($parts)
        ));
    }
}
