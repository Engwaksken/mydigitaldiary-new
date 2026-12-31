<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient;
use App\Models\EmailSuppression;
use App\Models\EngagementAudit;
use App\Models\EngagementSetting;
use App\Models\PlayTestSnapshot;
use App\Models\TesterProfile;
use App\Models\User;
use App\Models\UserActivityDay;
use App\Services\CampaignAudience;
use App\Services\TesterExport;
use App\Services\TesterJoiningSteps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminTesterController extends Controller
{
    public function index(Request $request, CampaignAudience $audience, TesterJoiningSteps $steps): View
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q', ''));

        $testers = TesterProfile::query()->with('user')
            ->withStatus($status)
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('google_email', 'like', "%{$search}%")
                ->orWhereHas('user', fn ($user) => $user->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))))
            ->latest('confirmed_at')
            ->paginate(50)
            ->withQueryString();

        $settings = EngagementSetting::current();
        $current = fn () => TesterProfile::query()->whereNull('withdrawn_at');

        return view('admin.testers.index', [
            'testers' => $testers,
            // user id => latest joining steps email
            'steps' => EmailCampaignRecipient::query()->whereIn('user_id', $testers->pluck('user_id'))
                ->whereHas('campaign', fn ($query) => $query->where('type', EmailCampaign::TEST_INVITE))
                ->orderBy('id')->get()->keyBy('user_id'),
            'stepProblems' => $settings->release_status === EngagementSetting::PRODUCTION ? [] : $steps->problems(),
            'needAccess' => $settings->usesGoogleGroup() || $settings->release_status === EngagementSetting::PRODUCTION ? 0
                : $current()->whereNull('added_to_play_at')->count(),
            'groupUrl' => $settings->usesGoogleGroup() ? $settings->google_group_url : null,
            'labels' => TesterProfile::labels($settings->usesGoogleGroup()),
            'status' => $status,
            'search' => $search,
            'stats' => [
                'Can be invited' => count($audience->resolve(new EmailCampaign(['type' => EmailCampaign::RECRUITMENT]))['recipients']),
                'Agreed to test' => $current()->count(),
                'On Play Console list' => $current()->whereNotNull('added_to_play_at')->count(),
                'Sent joining steps' => EmailCampaignRecipient::query()->where('status', EmailCampaignRecipient::SENT)
                    ->whereHas('campaign', fn ($query) => $query->where('type', EmailCampaign::TEST_INVITE))
                    ->distinct()->count('user_id'),
                'Say they joined' => $current()->whereNotNull('self_reported_joined_at')->count(),
                'Used the app, last 14 days' => $current()->whereIn('user_id', UserActivityDay::query()->select('user_id')
                    ->where('channel', UserActivityDay::APP)->where('day', '>=', today()->subDays(13)->toDateString()))->count(),
            ],
            'snapshots' => PlayTestSnapshot::query()->with('recorder')->latest('observed_on')->latest('id')->limit(10)->get(),
        ]);
    }

    /** Counts and warnings before anything is downloaded. */
    public function export(Request $request, TesterExport $export): View
    {
        $ids = $this->ids($request);

        return view('admin.testers.export', ['ids' => $ids, 'limit' => TesterExport::PLAY_LIST_LIMIT, 'usesGroup' => EngagementSetting::current()->usesGoogleGroup()] + $export->resolve($ids));
    }

    public function download(Request $request, TesterExport $export): Response|RedirectResponse
    {
        $format = $request->validate(['format' => ['required', Rule::in(['google_play', 'internal'])]])['format'];
        $ids = $this->ids($request);
        $result = $export->resolve($ids);
        $testers = $result['testers'];
        $isPlay = $format === 'google_play';

        if ($testers->isEmpty()) {
            return redirect()->route('admin.testers.index')->with('error', 'No eligible testers to export.');
        }
        if ($isPlay && $testers->count() > TesterExport::PLAY_LIST_LIMIT) {
            return redirect()->route('admin.testers.index')->with('error', 'Google Play allows '.number_format(TesterExport::PLAY_LIST_LIMIT).' addresses per list. Select fewer testers.');
        }

        $csv = $isPlay ? $export->googlePlayCsv($testers) : $export->internalCsv($testers);

        if ($isPlay) {
            TesterProfile::query()->whereIn('id', $testers->pluck('id'))->whereNull('exported_at')->update(['exported_at' => now()]);
        }

        EngagementAudit::log('testers.export', [
            'format' => $format,
            'selection' => $ids === null ? 'all' : 'selected',
            'exported' => $testers->count(),
            'excluded' => array_sum($result['excluded']),
        ]);

        $name = $isPlay ? 'my_digital_diary_play_testers_' : 'my_digital_diary_tester_report_';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.now()->format('Y-m-d').'.csv"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** The admin confirms these exported addresses are saved on the list in Play Console. */
    public function markListed(Request $request): RedirectResponse
    {
        $ids = $this->ids($request);
        $count = TesterProfile::query()->whereNull('withdrawn_at')->whereNotNull('exported_at')->whereNull('added_to_play_at')
            ->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))
            ->update(['added_to_play_at' => now()]);

        EngagementAudit::log('testers.marked_on_play_list', ['count' => $count]);

        return back()->with($count ? 'success' : 'error', $count
            ? "{$count} ".str('tester')->plural($count).' marked as on the Play Console list. The joining steps will be emailed to them automatically.'
            : 'None of these testers are waiting to be added. Export them for Google Play first.');
    }

    public function storeSnapshot(Request $request): RedirectResponse
    {
        PlayTestSnapshot::create($request->validate([
            'opted_in_count' => ['required', 'integer', 'min:0', 'max:100000'],
            'observed_on' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ]) + ['recorded_by' => $request->user()->id]);

        return back()->with('success', 'Play Console total recorded.');
    }

    public function settings(): View
    {
        return view('admin.testers.settings', [
            'settings' => EngagementSetting::current(),
            'suppressions' => EmailSuppression::query()->latest('id')->limit(100)->get(),
            'audits' => EngagementAudit::query()->with('user')->latest('id')->limit(30)->get(),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'release_status' => ['required', Rule::in([EngagementSetting::CLOSED_TESTING, EngagementSetting::PRODUCTION])],
            'tester_access' => ['required', Rule::in([EngagementSetting::EMAIL_LIST, EngagementSetting::GOOGLE_GROUP])],
            'google_group_url' => ['nullable', 'required_if:tester_access,'.EngagementSetting::GOOGLE_GROUP, 'url', 'max:255',
                'regex:~^https://groups\.google\.com/(?:u/\d+/|a/[^/]+/)*g/[\w.+-]+~i'],
            'test_opt_in_url' => ['nullable', 'required_if:tester_access,'.EngagementSetting::GOOGLE_GROUP, 'url', 'max:255', 'starts_with:https://play.google.com/'],
            'public_store_url' => ['nullable', 'required_if:release_status,'.EngagementSetting::PRODUCTION, 'url', 'max:255', 'starts_with:https://play.google.com/store/apps/details'],
            'support_email' => ['nullable', 'email', 'max:255'],
            'sender_name' => ['nullable', 'string', 'max:100', 'not_regex:/[\r\n<>]/'],
            'emails_per_minute' => ['required', 'integer', 'min:1', 'max:60'],
            'emails_per_day' => ['required', 'integer', 'min:1', 'max:50000'],
        ], [
            'public_store_url.required_if' => 'Add the public store link before marking the app as live.',
            'google_group_url.required_if' => 'Add the link to your Google Group.',
            'google_group_url.regex' => 'Use the group\'s own link, like https://groups.google.com/g/your-group.',
            'test_opt_in_url.required_if' => 'Add the closed test link too. Testers open it after joining the group.',
        ]);

        $settings = EngagementSetting::current();
        $settings->fill($data);
        $changed = array_keys($settings->getDirty());
        $settings->save();

        if ($changed) {
            EngagementAudit::log('settings.updated', ['changed' => $changed, 'release_status' => $settings->release_status, 'tester_access' => $settings->tester_access]);
        }

        return back()->with('success', 'Testing settings saved.');
    }

    public function suppress(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'reason' => ['required', Rule::in([EmailSuppression::BOUNCED, EmailSuppression::BLOCKED])],
        ]);
        EmailSuppression::add($data['email'], $data['reason'], $request->user()->id);
        EngagementAudit::log('suppression.added', ['reason' => $data['reason']]);

        return back()->with('success', 'Campaigns will no longer email that address.');
    }

    public function unsuppress(EmailSuppression $suppression): RedirectResponse
    {
        $suppression->delete();
        EngagementAudit::log('suppression.removed', ['reason' => $suppression->reason]);

        return back()->with('success', 'Campaigns can email that address again.');
    }

    /** @return list<int>|null ticked testers, or null for all of them */
    private function ids(Request $request): ?array
    {
        $ids = $request->validate(['ids' => ['nullable', 'array'], 'ids.*' => ['integer']])['ids'] ?? [];

        return $ids === [] ? null : array_values(array_map('intval', $ids));
    }
}
