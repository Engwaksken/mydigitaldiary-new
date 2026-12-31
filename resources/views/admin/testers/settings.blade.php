@extends('layouts.app')

@section('title', 'Testing settings')

@section('content')
@php
    $tab = $errors->hasAny(['emails_per_minute', 'emails_per_day', 'support_email', 'sender_name']) ? 1 : 0;
    $fields = [
        0 => [
            ['test_opt_in_url', 'Closed test link', 'url', 'Copy "Join on the web" from Play Console > Closed testing > Testers'],
            ['public_store_url', 'Public store link', 'url', 'https://play.google.com/store/apps/details?id=...'],
        ],
        1 => [
            ['sender_name', 'Sender name', 'text', 'The My Digital Diary Team'],
            ['support_email', 'Support email', 'email', 'Shown in emails; replies go here'],
            ['emails_per_minute', 'Most emails per minute', 'number', '10'],
            ['emails_per_day', 'Most emails per day', 'number', '200'],
        ],
    ];
@endphp
<div class="apple-page space-y-5 max-w-3xl">
    <div>
        <a href="{{ route('admin.testers.index') }}" class="apple-link text-sm">App Testers</a>
        <h1 class="text-2xl font-bold text-slate-800 tracking-tight">Testing settings</h1>
    </div>

    <form method="POST" action="{{ route('admin.testers.settings.update') }}" class="apple-surface p-5 space-y-4">
        @csrf
        @method('PUT')
        <div class="pm-form-tabs" role="tablist" aria-label="Settings sections" data-pm-form-tabs>
            @foreach (['Google Play', 'Email sending'] as $i => $label)
                <button type="button" role="tab" id="settings-tab-{{ $i }}" aria-controls="settings-panel-{{ $i }}" data-pm-form-tab="{{ $i }}"
                        aria-selected="{{ $tab === $i ? 'true' : 'false' }}" tabindex="{{ $tab === $i ? 0 : -1 }}" class="pm-form-tab {{ $tab === $i ? 'is-active' : '' }}">{{ $label }}</button>
            @endforeach
        </div>
        @foreach ($fields as $i => $group)
            <div class="pm-form-panel space-y-4" role="tabpanel" id="settings-panel-{{ $i }}" aria-labelledby="settings-tab-{{ $i }}" data-pm-form-panel="{{ $i }}" @if ($tab !== $i) hidden @endif>
                @if ($i === 0)
                    <div>
                        <label for="release_status" class="block text-sm font-medium text-slate-700 mb-1">Release status</label>
                        <select id="release_status" name="release_status" class="pm-input">
                            <option value="closed_testing" @selected(old('release_status', $settings->release_status) === 'closed_testing')>Closed testing</option>
                            <option value="production" @selected(old('release_status', $settings->release_status) === 'production')>Live on Google Play for everyone</option>
                        </select>
                    </div>
                @endif
                @foreach ($group as [$name, $label, $inputType, $placeholder])
                    <div>
                        <label for="{{ $name }}" class="block text-sm font-medium text-slate-700 mb-1">{{ $label }}</label>
                        <input type="{{ $inputType }}" id="{{ $name }}" name="{{ $name }}" value="{{ old($name, $settings->{$name}) }}" placeholder="{{ $placeholder }}"
                               @if ($inputType === 'number') min="1" required @endif class="pm-input" @error($name) aria-invalid="true" @enderror>
                        @error($name)<p role="alert" class="text-sm text-rose-600 mt-1">{{ $message }}</p>@enderror
                    </div>
                @endforeach
            </div>
        @endforeach
        <button type="submit" class="apple-btn apple-btn-primary">Save settings</button>
    </form>
    @include('partials.form-tabs')

    <div class="apple-surface p-5">
        <h2 class="text-sm font-bold text-slate-900">Addresses campaigns must not email</h2>
        <p class="mt-1 text-sm text-slate-500">Addresses your mail server refuses straight away are added for you. If a "could not be delivered" message arrives later in your inbox, add that address here.</p>
        <form method="POST" action="{{ route('admin.testers.suppressions.store') }}" class="mt-3 grid gap-3 sm:grid-cols-3">
            @csrf
            <input type="email" name="email" required placeholder="Email address" aria-label="Email address" class="pm-input text-sm">
            <select name="reason" class="pm-input text-sm" aria-label="Reason">
                <option value="bounced">Bounced</option>
                <option value="blocked">Asked not to be emailed</option>
            </select>
            <button type="submit" class="apple-btn">Add address</button>
        </form>
        <ul class="mt-4 divide-y divide-slate-100 text-sm">
            @foreach ($suppressions as $suppression)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <span class="break-all">{{ $suppression->email }} <span class="text-slate-500">({{ $suppression->reason }}, {{ $suppression->created_at->format('j M Y') }})</span></span>
                    <form method="POST" action="{{ route('admin.testers.suppressions.destroy', $suppression) }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="apple-link">Allow again</button>
                    </form>
                </li>
            @endforeach
        </ul>
    </div>

    <div class="apple-surface p-5">
        <h2 class="text-sm font-bold text-slate-900">Recent admin actions</h2>
        <ul class="mt-3 divide-y divide-slate-100 text-sm">
            @forelse ($audits as $audit)
                <li class="py-2">
                    <span class="font-semibold">{{ str($audit->action)->replace(['.', '_'], ' ')->ucfirst() }}</span>
                    by {{ $audit->user?->name ?? 'Unknown' }}, {{ $audit->created_at->format('j M Y H:i') }}
                    <span class="block text-xs text-slate-500">{{ collect($audit->details)->map(fn ($value, $key) => str($key)->replace('_', ' ').': '.(is_array($value) ? implode(', ', $value) : $value))->implode(' · ') }}</span>
                </li>
            @empty
                <li class="py-2 text-slate-500">Exports, approvals and setting changes will be listed here.</li>
            @endforelse
        </ul>
    </div>
</div>
@endsection
