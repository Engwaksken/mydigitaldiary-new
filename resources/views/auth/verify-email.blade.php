<x-guest-layout>
    @php
        $verificationUser = auth()->user();
        $emailUpdateErrors = $errors->getBag('emailUpdate');
        $deletionErrors = $errors->getBag('userDeletion');
    @endphp

    <div class="space-y-1">
        <h1 class="text-lg font-semibold text-slate-800">Verify your email</h1>
        <p class="text-sm text-slate-500 leading-relaxed">
            We emailed a 6-digit code to
            <strong class="font-semibold text-slate-700 break-all" data-testid="verification-email">{{ $verificationUser->email }}</strong>.
            Enter it to start using your diary. Check spam too, if it hasn't shown up.
        </p>
    </div>

    @if (session('status') == 'verification-link-sent')
        <div role="status" class="mt-4 rounded-md bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-700">
            A new code has been sent to {{ $verificationUser->email }}.
        </div>
    @endif

    <x-input-error :messages="$errors->get('verification')" class="mt-4" />

    <form method="POST" action="{{ route('verification.code') }}" class="mt-6" id="verificationCodeForm">
        @csrf

        <x-auth-field
            name="code"
            label="Verification Code"
            type="text"
            placeholder="000000"
            hint="You can also use the button in the email."
            inputmode="numeric"
            pattern="[0-9]*"
            maxlength="6"
            autofocus
            required
            autocomplete="one-time-code"
            class="text-center text-2xl"
            style="letter-spacing: 0.5em;"
        />

        <x-primary-button class="w-full mt-4 justify-center gap-2">
            <x-icon name="check" class="text-xs" />
            Verify and open my diary
        </x-primary-button>
    </form>

    {{-- Its own form, so a stray submit can never resend instead of verify. --}}
    <form method="POST" action="{{ route('verification.send') }}" class="mt-5 text-center" id="verificationResendForm">
        @csrf

        <button type="submit" class="auth-link-muted text-sm" id="verificationResendButton">Resend the code</button>
    </form>

    <details class="mt-6 rounded-lg border border-slate-200 px-4 py-3" @if ($emailUpdateErrors->any()) open @endif>
        <summary class="cursor-pointer text-sm font-medium text-slate-700">Wrong email address?</summary>

        <form method="POST" action="{{ route('verification.email.update') }}" class="mt-4">
            @csrf
            @method('PUT')

            <x-input-label for="verification-email-update" value="Email" />
            <input id="verification-email-update" name="email" type="email" required autocomplete="email"
                   value="{{ old('email') }}" placeholder="you@example.com"
                   class="pm-input block mt-1 w-full"
                   @if ($emailUpdateErrors->has('email')) aria-invalid="true" aria-describedby="verification-email-update-error" @endif>
            <x-input-error :messages="$emailUpdateErrors->get('email')" id="verification-email-update-error" class="mt-2" />

            <x-primary-button class="w-full mt-4 justify-center gap-2">
                <x-icon name="envelope" class="text-xs" />
                Update email and send code
            </x-primary-button>
        </form>
    </details>

    <details class="mt-3 rounded-lg border border-slate-200 px-4 py-3" @if ($deletionErrors->any()) open @endif>
        <summary class="cursor-pointer text-sm font-medium text-slate-700">Delete this account</summary>

        <form method="POST" action="{{ route('profile.destroy') }}" class="mt-4">
            @csrf
            @method('DELETE')

            <x-input-label for="verification-delete-password" value="Password" />
            <input id="verification-delete-password" name="password" type="password" required autocomplete="current-password"
                   placeholder="Your password to confirm"
                   class="pm-input block mt-1 w-full"
                   @if ($deletionErrors->has('password')) aria-invalid="true" aria-describedby="verification-delete-password-error" @endif>
            <x-input-error :messages="$deletionErrors->get('password')" id="verification-delete-password-error" class="mt-2" />

            <x-danger-button class="w-full mt-4 justify-center">
                Delete account permanently
            </x-danger-button>
        </form>
    </details>

    <div class="mt-6 text-center">
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="auth-link-muted text-sm">Log out</button>
        </form>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const form = document.getElementById('verificationResendForm');
            const button = document.getElementById('verificationResendButton');

            if (!form || !button) return;

            // Stops a double-click sending two emails; the server also
            // rate-limits (one per minute per account, 6 per minute per route).
            form.addEventListener('submit', function () {
                if (button.disabled) return;
                button.disabled = true;
                button.innerHTML = @js(\App\View\Icon::svg('spinner', 'text-xs pm-icon-spin')) + ' Sending...';
            });
        });
    </script>
</x-guest-layout>
