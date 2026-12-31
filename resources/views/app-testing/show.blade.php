<x-guest-layout>
    @php
        $active = $tester && $tester->withdrawn_at === null;
        $joined = $active && $tester->self_reported_joined_at;
        $hasAccess = $joined || ($active && ($groupUrl || $tester->added_to_play_at));
        $button = 'btn-primary text-white px-5 py-2.5 rounded-xl text-sm font-semibold';
    @endphp

    <h1 class="text-xl font-bold text-slate-900 mb-3">Test our Android app</h1>

    @if (session('status'))
        <div role="status" class="mt-4 rounded-md bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-700" style="margin-bottom:1rem">{{ session('status') }}</div>
    @endif

    @if ($active)
        <p class="text-sm text-slate-600 mb-4">
            You agreed to test with <strong class="break-all">{{ $tester->google_email }}</strong>.
            @if ($joined)
                Thank you for joining. Please stay in the test for at least 14 days in a row and tell us what you think.
            @elseif ($groupUrl)
                Use that Google account for both steps. Google Play only lets you in after you have joined the group.
            @elseif ($hasAccess)
                Your access is ready. Open the test with that Google account, choose to join, then install the app.
            @else
                We will email you the joining steps once your access is ready.
            @endif
        </p>

        @if ($hasAccess)
            <div class="mb-4">
                @if ($joined)
                    <a href="{{ route('feedback.index') }}" class="{{ $button }}" style="display:inline-block">Send feedback</a>
                    @if ($groupUrl)
                        <p class="text-sm text-slate-600" style="margin-top:1rem">Please stay in our <a href="{{ $groupUrl }}" class="font-semibold text-[var(--brand-1)] underline">testers group</a> too, or you may lose access.</p>
                    @endif
                @elseif ($optInUrl)
                    @if ($groupUrl)
                        <p style="margin-bottom:1rem"><a href="{{ $groupUrl }}" target="_blank" rel="noopener" class="{{ $button }}" style="display:inline-block">1. Join the testers group</a></p>
                    @endif
                    <p style="margin-bottom:1rem"><a href="{{ $optInUrl }}" @if ($groupUrl) target="_blank" rel="noopener" @endif class="{{ $button }}" style="display:inline-block">{{ $groupUrl ? '2. ' : '' }}Open the test on Google Play</a></p>
                    <form method="POST" action="{{ $actionUrl }}">
                        @csrf
                        <input type="hidden" name="action" value="joined">
                        <button type="submit" class="text-sm font-semibold text-[var(--brand-1)] underline">I have joined the test</button>
                    </form>
                @endif
            </div>
        @endif
    @else
        <p class="text-sm text-slate-600 mb-4">
            Hi {{ \App\Services\AppreciationMessageService::firstName($user) }}, tell us the Google account you use on your Android phone {{ $groupUrl ? 'and we will show you how to join the closed test on Google Play.' : 'and we will give it access to the closed test on Google Play.' }} Taking part is voluntary and you can leave at any time.
        </p>
    @endif

    <details @if (! $active || $errors->any()) open @endif>
        <summary class="text-sm font-semibold text-slate-700" style="cursor:pointer;margin-bottom:.75rem">{{ $active ? 'Use a different Google account' : 'Your Google account' }}</summary>
        <form method="POST" action="{{ $actionUrl }}">
            @csrf
            <input type="hidden" name="action" value="confirm">
            <label for="google_email" class="block text-sm font-medium text-slate-700 mb-1">Google account email</label>
            <input type="email" id="google_email" name="google_email" value="{{ old('google_email') }}" required maxlength="255" autocomplete="email"
                   placeholder="The account in Google Play on your phone" class="pm-input w-full" @error('google_email') aria-invalid="true" @enderror>
            <x-input-error :messages="$errors->get('google_email')" class="mt-4" />

            <label class="text-sm text-slate-600" style="display:flex;gap:.6rem;align-items:flex-start;margin:1rem 0">
                <input type="checkbox" name="consent" value="1" required style="margin-top:.2rem">
                <span>I want to join the closed test. You may use this email to give me access on Google Play, and email me about the test.</span>
            </label>
            <x-input-error :messages="$errors->get('consent')" class="mt-4" />

            <button type="submit" class="{{ $button }}">{{ $active ? 'Change account' : 'Join the testers' }}</button>
        </form>
    </details>

    @if ($active)
        <form method="POST" action="{{ $actionUrl }}" style="margin-top:1.5rem">
            @csrf
            <input type="hidden" name="action" value="withdraw">
            <button type="submit" class="auth-link-muted text-sm">Leave the testing programme</button>
        </form>
    @endif
</x-guest-layout>
