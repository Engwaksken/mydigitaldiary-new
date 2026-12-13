{{-- One-question survey for free-plan users: why they have not subscribed. --}}
@if (\App\Http\Controllers\SubscriptionExitSurveyController::shouldAsk(auth()->user()))
    <div class="rounded-2xl border border-slate-200 bg-white p-5" data-testid="exit-survey">
        <div class="text-sm font-black text-slate-900">Quick question: what has kept you from subscribing?</div>
        <form method="POST" action="{{ route('subscription.exit-survey') }}" class="mt-3 grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-start">
            @csrf
            <div>
                <label for="exit-reason" class="sr-only">Reason *</label>
                <select id="exit-reason" name="reason" required class="w-full rounded-xl border-slate-300 text-sm">
                    <option value="">Choose a reason</option>
                    @foreach (\App\Http\Controllers\SubscriptionExitSurveyController::REASONS as $value => $label)
                        <option value="{{ $value }}" @selected(old('reason') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('reason')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="exit-details" class="sr-only">Details</label>
                <input id="exit-details" name="details" type="text" maxlength="2000" value="{{ old('details') }}"
                       placeholder="What would make it worth it? (optional)"
                       class="w-full rounded-xl border-slate-300 text-sm">
            </div>
            <button type="submit" class="btn-primary rounded-xl px-4 py-2.5 text-sm font-bold text-white">Send</button>
        </form>
    </div>
@endif
