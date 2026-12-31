@extends('layouts.app')

@section('title', $campaign->exists ? 'Edit campaign' : 'New email campaign')

@section('content')
@php
    $onceOnly = in_array($campaign->type, \App\Models\EmailCampaign::ONCE_ONLY, true);
    $everyone = in_array($campaign->type, \App\Models\EmailCampaign::TESTERS_ONLY, true) ? (\App\Models\EngagementSetting::current()->usesGoogleGroup() ? 'Everyone who agreed to test' : 'Testers on your Play Console list') : 'Everyone who can be emailed';
@endphp
<div class="apple-page space-y-5 max-w-3xl">
    <div>
        <a href="{{ route('admin.campaigns.index') }}" class="apple-link text-sm">Email Campaigns</a>
        <h1 class="text-2xl font-bold text-slate-800 tracking-tight">{{ $campaign->typeLabel() }}</h1>
        <p class="mt-1 text-sm text-slate-600">To: {{ $audienceLabel ?: $everyone }}</p>
    </div>

    <form method="POST" action="{{ $campaign->exists ? route('admin.campaigns.update', $campaign) : route('admin.campaigns.store') }}" class="apple-surface p-5 space-y-4">
        @csrf
        @if ($campaign->exists)
            @method('PUT')
        @else
            <input type="hidden" name="type" value="{{ $campaign->type }}">
            <input type="hidden" name="selection" value="{{ $token }}">
        @endif

        <div>
            <label for="subject" class="block text-sm font-medium text-slate-700 mb-1">Subject</label>
            <input type="text" id="subject" name="subject" value="{{ old('subject', $campaign->subject) }}" required maxlength="200" class="pm-input" @error('subject') aria-invalid="true" @enderror>
            @error('subject')<p role="alert" class="text-sm text-rose-600 mt-1">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="body" class="block text-sm font-medium text-slate-700 mb-1">Message</label>
            <textarea id="body" name="body" rows="16" required maxlength="10000" class="pm-input" @error('body') aria-invalid="true" @enderror>{{ old('body', $campaign->body) }}</textarea>
            @error('body')<p role="alert" class="text-sm text-rose-600 mt-1">{{ $message }}</p>@enderror
            <details class="mt-2 text-sm text-slate-600">
                <summary class="cursor-pointer font-semibold">Placeholders you can use</summary>
                <p class="mt-1">
                    @foreach (array_keys(config('campaigns.placeholders')) as $name)
                        <code class="mr-2">&#123;&#123;{{ $name }}&#125;&#125;</code>
                    @endforeach
                </p>
                <p class="mt-1">A link placeholder on a line of its own becomes a button. The unsubscribe link is added to every email.</p>
            </details>
        </div>
        <div>
            <label for="max_recipients" class="block text-sm font-medium text-slate-700 mb-1">Wave size</label>
            <input type="number" id="max_recipients" name="max_recipients" min="1" value="{{ old('max_recipients', $campaign->max_recipients) }}"
                   placeholder="e.g. 25 most recently active first (blank for all)" class="pm-input" @error('max_recipients') aria-invalid="true" @enderror>
            @error('max_recipients')<p role="alert" class="text-sm text-rose-600 mt-1">{{ $message }}</p>@enderror
        </div>
        @if ($onceOnly)
            <label class="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" name="include_past_recipients" value="1" @checked(old('include_past_recipients', $campaign->include_past_recipients)) class="rounded border-slate-300">
                Include people who already got this type of email
            </label>
        @endif
        <div class="flex items-center gap-3">
            <button type="submit" class="apple-btn apple-btn-primary">Save draft and preview</button>
            <a href="{{ $campaign->exists ? route('admin.campaigns.show', $campaign) : route('admin.campaigns.index') }}" class="text-sm text-slate-500 hover:underline">Cancel</a>
        </div>
    </form>
</div>
@endsection
