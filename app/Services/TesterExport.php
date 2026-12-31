<?php

namespace App\Services;

use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EngagementSetting;
use App\Models\Feedback;
use App\Models\TesterProfile;
use Illuminate\Support\Collection;

/** Picks which confirmed testers go in an export, and writes the two CSV formats. */
class TesterExport
{
    /** Google Play's limit for one tester email list. */
    public const PLAY_LIST_LIMIT = 2000;

    public function __construct(private readonly AnnouncementAudience $preferences)
    {
    }

    /**
     * @param  list<int>|null  $profileIds  null means every tester
     * @return array{testers: Collection<int, TesterProfile>, selected: int, excluded: array<string, int>, missing_from_list: int}
     *   missing_from_list: testers already on the Play list who are not in this
     *   export; uploading it over that list would remove them from the test
     */
    public function resolve(?array $profileIds): array
    {
        $profiles = TesterProfile::query()->with('user')
            ->when($profileIds !== null, fn ($query) => $query->whereIn('id', $profileIds))
            ->orderBy('confirmed_at')->orderBy('id')->get();

        $excluded = [];
        $seen = [];
        $testers = $profiles->filter(function (TesterProfile $tester) use (&$excluded, &$seen): bool {
            $key = mb_strtolower(trim($tester->google_email));
            $reason = $this->reason($tester, $key) ?? (isset($seen[$key]) ? 'Duplicate email' : null);

            if ($reason !== null) {
                $excluded[$reason] = ($excluded[$reason] ?? 0) + 1;

                return false;
            }

            return $seen[$key] = true;
        })->values();

        $missing = TesterProfile::query()->whereNull('withdrawn_at')->whereNotNull('added_to_play_at')
            ->pluck('google_email')
            ->reject(fn (string $email) => isset($seen[mb_strtolower(trim($email))]))
            ->count();

        return ['testers' => $testers, 'selected' => $profiles->count(), 'excluded' => $excluded, 'missing_from_list' => $missing];
    }

    private function reason(TesterProfile $tester, string $email): ?string
    {
        $user = $tester->user;

        return match (true) {
            $email === '' => 'Blank email',
            filter_var($email, FILTER_VALIDATE_EMAIL) === false => 'Invalid email',
            $tester->consent_at === null || $tester->confirmed_at === null => 'No consent recorded',
            $tester->withdrawn_at !== null => 'Withdrew from testing',
            $user === null || $user->suspended_at !== null => 'Suspended account',
            $user->deletion_requested_at !== null || $user->scheduled_deletion_at !== null => 'Account being deleted',
            // Opting out of emails is not leaving the test, so someone already
            // on the Play list stays on it.
            $tester->added_to_play_at === null
                && ! $user->engagementNotificationEnabled(AnnouncementAudience::EMAIL_PREFERENCE) => 'Unsubscribed',
            default => null,
        };
    }

    /** One address per line: no header, no byte-order mark, nothing but emails. */
    public function googlePlayCsv(Collection $testers): string
    {
        return $testers->map(fn (TesterProfile $tester) => trim($tester->google_email)."\n")->implode('');
    }

    public function internalCsv(Collection $testers): string
    {
        $labels = TesterProfile::labels(EngagementSetting::current()->usesGoogleGroup());
        $userIds = $testers->pluck('user_id');
        $feedback = Feedback::query()->whereIn('user_id', $userIds)->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) AS total')->pluck('total', 'user_id');
        $invited = EmailCampaignRecipient::query()->whereIn('user_id', $userIds)
            ->where('status', EmailCampaignRecipient::SENT)
            ->whereHas('campaign', fn ($query) => $query->where('type', EmailCampaign::TEST_INVITE))
            ->pluck('user_id')->flip();

        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['User ID', 'Name', 'Contact email', 'Google email', 'Consent date', 'Status', 'Invitation sent', 'Feedback count']);
        foreach ($testers as $tester) {
            fputcsv($out, array_map(self::spreadsheetSafe(...), [
                (string) $tester->user_id,
                (string) $tester->user?->name,
                (string) $tester->user?->email,
                $tester->google_email,
                $tester->consent_at->format('Y-m-d H:i'),
                $tester->statusLabel($labels),
                $invited->has($tester->user_id) ? 'Yes' : 'No',
                (string) ($feedback[$tester->user_id] ?? 0),
            ]));
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }

    /** Stops a name such as "=HYPERLINK(...)" running as a formula when opened in Excel. */
    private static function spreadsheetSafe(string $value): string
    {
        return preg_match('/^\s*[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }
}
