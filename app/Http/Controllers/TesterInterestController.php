<?php

namespace App\Http\Controllers;

use App\Models\EngagementSetting;
use App\Models\TesterProfile;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Where a user agrees to join the Android closed test and gives the Google
 * account email on their phone. Reached from the signed link in a
 * recruitment email, or at /app-testing when signed in. Opening the page
 * records nothing, so mail scanners that follow links cannot enrol anyone.
 */
class TesterInterestController extends Controller
{
    public function show(Request $request, ?User $user = null): View
    {
        $user = $this->person($request, $user);
        $settings = EngagementSetting::current();

        return view('app-testing.show', [
            'user' => $user,
            'tester' => TesterProfile::query()->where('user_id', $user->id)->first(),
            'optInUrl' => $settings->test_opt_in_url,
            'groupUrl' => $settings->usesGoogleGroup() ? $settings->google_group_url : null,
            'actionUrl' => $request->fullUrl(),
        ]);
    }

    public function store(Request $request, ?User $user = null): RedirectResponse
    {
        $source = $user ? 'email_link' : 'signed_in';
        $user = $this->person($request, $user);
        $action = $request->validate(['action' => ['required', 'in:confirm,joined,withdraw']])['action'];
        $tester = TesterProfile::query()->where('user_id', $user->id)->first();

        if ($action === 'confirm') {
            $data = $request->validate([
                'google_email' => ['required', 'string', 'email:rfc', 'max:255'],
                'consent' => ['accepted'],
            ], ['consent.accepted' => 'Tick the box to agree before continuing.']);

            $email = trim($data['google_email']);
            $sameEmail = $tester && mb_strtolower($tester->google_email) === mb_strtolower($email);

            // A new address has to be exported and added to the Play list again.
            TesterProfile::query()->updateOrCreate(['user_id' => $user->id], [
                'google_email' => $email,
                'confirmed_at' => now(),
                'consent_at' => now(),
                'consent_version' => TesterProfile::CONSENT_VERSION,
                'consent_source' => $source,
                'withdrawn_at' => null,
            ] + ($sameEmail ? [] : ['exported_at' => null, 'added_to_play_at' => null, 'self_reported_joined_at' => null]));

            return redirect()->to($request->fullUrl())->with('status', EngagementSetting::current()->usesGoogleGroup()
                ? 'Thank you. Follow the steps below to join. We will email them to you too.'
                : 'Thank you. Your details have been saved.');
        }

        abort_if($tester === null, 404);

        if ($action === 'withdraw') {
            $tester->update(['withdrawn_at' => now()]);

            return redirect()->to($request->fullUrl())->with('status', 'You have left the testing programme.'
                .(EngagementSetting::current()->usesGoogleGroup() ? ' Please also leave our testers group in Google Groups.' : ''));
        }

        $hasAccess = $tester->added_to_play_at !== null || EngagementSetting::current()->usesGoogleGroup();
        if ($hasAccess && $tester->withdrawn_at === null) {
            $tester->update(['self_reported_joined_at' => $tester->self_reported_joined_at ?? now()]);
        }

        return redirect()->to($request->fullUrl())->with('status', 'Thank you for letting us know.');
    }

    private function person(Request $request, ?User $user): User
    {
        $person = $user ?? $request->user();
        abort_if($person === null || $person->isSuspended(), 403);

        return $person;
    }
}
