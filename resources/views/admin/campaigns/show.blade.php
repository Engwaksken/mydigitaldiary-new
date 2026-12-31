@extends('layouts.app')

@section('title', $campaign->subject)

@section('content')
@php
    $count = $audience ? count($audience['recipients']) : 0;
    $labels = \App\Models\EmailCampaignRecipient::LABELS;
    $statusText = ucfirst($campaign->status).($campaign->status === 'scheduled' ? ' for '.\App\Services\SendTime::format($campaign->scheduled_at)." ({$timezone})" : '');
@endphp
<div class="apple-page space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <a href="{{ route('admin.campaigns.index') }}" class="apple-link text-sm">Email Campaigns</a>
            <h1 class="text-2xl font-bold text-slate-800 tracking-tight break-words">{{ $campaign->subject }}</h1>
            <p class="mt-1 text-sm text-slate-600">{{ $campaign->typeLabel() }} · {{ $statusText }}{{ $campaign->audience_label ? ' · To '.$campaign->audience_label : '' }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($campaign->isDraft())
                <a href="{{ route('admin.campaigns.edit', $campaign) }}" class="apple-btn">Edit</a>
                <form method="POST" action="{{ route('admin.campaigns.destroy', $campaign) }}" data-confirm="Delete this draft?" data-confirm-title="Delete draft?" data-confirm-text="Delete">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="apple-btn danger">Delete</button>
                </form>
            @endif
            @if (in_array($campaign->status, ['sending', 'scheduled'], true))
                <form method="POST" action="{{ route('admin.campaigns.pause', $campaign) }}">
                    @csrf
                    <button type="submit" class="apple-btn">Pause</button>
                </form>
            @endif
            @if ($campaign->status === 'paused')
                <form method="POST" action="{{ route('admin.campaigns.resume', $campaign) }}">
                    @csrf
                    <button type="submit" class="apple-btn apple-btn-primary">Resume</button>
                </form>
            @endif
            @if (in_array($campaign->status, ['sending', 'scheduled', 'paused'], true))
                <form method="POST" action="{{ route('admin.campaigns.cancel', $campaign) }}" data-confirm="Stop this campaign for good? People still waiting will not be emailed." data-confirm-title="Cancel campaign?" data-confirm-text="Cancel campaign">
                    @csrf
                    <button type="submit" class="apple-btn danger">Cancel campaign</button>
                </form>
            @endif
        </div>
    </div>

    @if ($campaign->status === 'paused' && $campaign->last_error)
        <div role="alert" class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
            <strong>Sending stopped because of a problem.</strong> {{ $campaign->last_error }}
        </div>
    @endif
    @if ($problems)
        <div role="alert" class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
            <strong>Fix before sending</strong>
            <ul class="mt-1 list-disc pl-5">
                @foreach ($problems as $problem)
                    <li>{{ $problem }}</li>
                @endforeach
            </ul>
            <a href="{{ route('admin.testers.settings') }}" class="mt-2 inline-block underline font-semibold">Open Testing settings</a>
        </div>
    @endif

    <div class="grid gap-5 lg:grid-cols-2">
        <div class="apple-surface p-5">
            <h2 class="text-sm font-bold text-slate-900">Preview, as sent to you</h2>
            <p class="mt-1 text-sm text-slate-600 break-words">Subject: {{ $subject }}</p>
            <iframe title="Email preview" sandbox="" srcdoc="{{ $preview }}" class="mt-3 w-full rounded-xl border border-slate-200 bg-white" style="height:560px"></iframe>
        </div>

        <div class="space-y-5">
            @if ($campaign->isDraft())
                <div class="apple-surface p-5">
                    <h2 class="text-sm font-bold text-slate-900">Who will get it</h2>
                    <p class="mt-2 text-3xl font-extrabold text-slate-900">{{ number_format($count) }} <span class="text-base font-semibold text-slate-600">{{ str('person')->plural($count) }}</span></p>
                    <dl class="mt-3 text-sm divide-y divide-slate-100">
                        @if ($audience['held_back'] > 0)
                            <div class="flex justify-between gap-3 py-1.5"><dt class="text-slate-600">Kept for a later wave</dt><dd class="font-semibold">{{ number_format($audience['held_back']) }}</dd></div>
                        @endif
                        @foreach ($audience['excluded'] as $reason => $total)
                            <div class="flex justify-between gap-3 py-1.5"><dt class="text-slate-600">Left out: {{ $reason }}</dt><dd class="font-semibold">{{ number_format($total) }}</dd></div>
                        @endforeach
                    </dl>
                </div>

                <div class="apple-surface p-5 space-y-3">
                    <h2 class="text-sm font-bold text-slate-900">1. Send yourself a test</h2>
                    <form method="POST" action="{{ route('admin.campaigns.test', $campaign) }}" class="flex flex-wrap items-center gap-3">
                        @csrf
                        <button type="submit" class="apple-btn" @disabled($problems)>Send test to {{ auth()->user()->email }}</button>
                        @if ($campaign->test_sent_at)
                            <span class="text-sm text-emerald-700"><i class="fa-solid fa-check" aria-hidden="true"></i> Sent {{ $campaign->test_sent_at->diffForHumans() }}</span>
                        @endif
                    </form>
                </div>

                <form method="POST" action="{{ route('admin.campaigns.approve', $campaign) }}" class="apple-surface p-5 space-y-3"
                      data-confirm="Email {{ number_format($count) }} {{ str('person')->plural($count) }} with the message shown in the preview?" data-confirm-title="Approve this campaign?" data-confirm-text="Approve" data-confirm-danger="false">
                    @csrf
                    <input type="hidden" name="expected_count" value="{{ $count }}">
                    <h2 class="text-sm font-bold text-slate-900">2. Approve</h2>
                    <div class="flex flex-wrap gap-x-6 gap-y-2 text-sm text-slate-700">
                        <label class="inline-flex items-center gap-2"><input type="radio" name="when" value="now" @checked(old('when', 'now') === 'now')> Send now</label>
                        <label class="inline-flex items-center gap-2"><input type="radio" name="when" value="later" @checked(old('when') === 'later')> Schedule</label>
                    </div>
                    <input type="datetime-local" name="scheduled_for" aria-label="Date and time to send ({{ $timezone }})" min="{{ $minScheduledFor }}" value="{{ old('scheduled_for') }}" class="pm-input" id="campaign-at" @if (old('when') !== 'later') hidden @endif>
                    <p class="text-sm text-slate-600">Goes out at up to {{ $settings->emails_per_minute }} a minute and {{ number_format($settings->emails_per_day) }} a day.</p>
                    <button type="submit" class="apple-btn apple-btn-primary" @disabled($problems || ! $campaign->test_sent_at || $count === 0)>Approve for {{ number_format($count) }} {{ str('person')->plural($count) }}</button>
                </form>
                <script>
                    document.querySelectorAll('input[name="when"]').forEach(function (radio) {
                        radio.addEventListener('change', function () { document.getElementById('campaign-at').hidden = this.value !== 'later'; });
                    });
                </script>
            @else
                <div class="apple-surface p-5">
                    <h2 class="text-sm font-bold text-slate-900">Progress</h2>
                    <dl class="mt-3 text-sm divide-y divide-slate-100">
                        @foreach ($labels as $key => $label)
                            @if (($counts[$key] ?? 0) > 0 || $key === 'sent')
                                <div class="flex justify-between gap-3 py-1.5"><dt class="text-slate-600">{{ $label }}</dt><dd class="font-semibold">{{ number_format((int) ($counts[$key] ?? 0)) }}</dd></div>
                            @endif
                        @endforeach
                        @if ($agreed !== null)
                            <div class="flex justify-between gap-3 py-1.5"><dt class="text-slate-600">Agreed to test since</dt><dd class="font-semibold">{{ number_format($agreed) }}</dd></div>
                        @endif
                    </dl>
                    <p class="mt-3 text-sm text-slate-500">Sent means your mail server accepted the email. It does not prove it reached the inbox.</p>
                </div>
            @endif
        </div>
    </div>

    @if ($recipients)
        <div class="apple-surface p-0 overflow-hidden">
            <div class="overflow-x-auto pm-admin-table-scroll">
                <table class="apple-table min-w-full pm-admin-horizontal-table">
                    <thead><tr><th>Person</th><th>Status</th><th>Sent at</th><th>Detail</th></tr></thead>
                    <tbody>
                        @foreach ($recipients as $recipient)
                            <tr>
                                <td><span class="font-semibold text-slate-800">{{ $recipient->user?->name }}</span><div class="text-xs text-slate-500">{{ $recipient->email }}</div></td>
                                <td>{{ $labels[$recipient->status] ?? $recipient->status }}</td>
                                <td class="whitespace-nowrap">{{ $recipient->sent_at?->format('j M Y H:i') ?? '-' }}</td>
                                <td>{{ $recipient->reason }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        <div>{{ $recipients->links() }}</div>
    @endif
</div>
@endsection
