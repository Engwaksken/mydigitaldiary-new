{{-- "Invite a friend: when they subscribe, you both get a free month." --}}
@php
    $referrals = app(\App\Services\ReferralService::class);
    $invite = $referrals->linkFor(auth()->user());
    $inviteLink = $invite['url'] ?? null;
    $inviteStats = $referrals->statsFor(auth()->user());
@endphp
@if ($inviteLink)
    <div class="rounded-2xl border border-teal-200 bg-teal-50 p-5" data-testid="invite-friends">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <div class="text-sm font-black text-slate-900"><i class="fa-solid fa-gift mr-1 text-teal-700"></i>Invite friends, get a free month</div>
                <p class="mt-1 text-xs text-slate-600">
                    When a friend signs up with your link and subscribes, you both get {{ \App\Services\ReferralService::REWARD_DAYS }} free days.
                    @if ($inviteStats['joined'] > 0)
                        {{ $inviteStats['joined'] }} joined so far, {{ $inviteStats['rewarded'] }} subscribed.
                    @endif
                </p>
            </div>
        </div>
        <div class="mt-3 flex flex-wrap gap-2">
            <input type="text" readonly value="{{ $inviteLink }}" id="invite-link" aria-label="Your invite link"
                   class="min-w-0 flex-1 rounded-xl border-slate-300 bg-white text-sm">
            <button type="button" class="btn-primary rounded-xl px-4 py-2.5 text-sm font-bold text-white" id="invite-copy">Copy link</button>
            <a class="rounded-xl border border-teal-300 bg-white px-4 py-2.5 text-sm font-bold text-teal-800"
               href="https://wa.me/?text={{ rawurlencode(($invite['share_text'] ?? '').' '.$inviteLink) }}"
               target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp mr-1"></i>Share on WhatsApp</a>
        </div>
        <script>
            document.getElementById('invite-copy')?.addEventListener('click', function () {
                var input = document.getElementById('invite-link');
                var button = this;
                var done = function () { button.textContent = 'Copied'; setTimeout(function () { button.textContent = 'Copy link'; }, 2000); };
                if (navigator.clipboard) { navigator.clipboard.writeText(input.value).then(done); }
                else { input.select(); document.execCommand('copy'); done(); }
            });
        </script>
    </div>
@endif
