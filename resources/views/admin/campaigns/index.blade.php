@extends('layouts.app')

@section('title', 'Email Campaigns')

@section('content')
<div class="apple-page space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-slate-800 tracking-tight">Email Campaigns</h1>
            <p class="mt-1 text-sm text-slate-500">Start from a template. Nothing goes out until you have sent yourself a test and approved the recipient count.</p>
        </div>
        <a href="{{ route('admin.testers.settings') }}" class="apple-btn"><i class="fa-solid fa-gear" aria-hidden="true"></i> Testing settings</a>
    </div>

    @include('admin.campaigns._types')

    <div class="apple-surface p-0 overflow-hidden">
        <div class="overflow-x-auto pm-admin-table-scroll">
            <table class="apple-table min-w-full pm-admin-horizontal-table">
                <thead><tr><th>Campaign</th><th>Type</th><th>Status</th><th>Sent</th><th>Created</th></tr></thead>
                <tbody>
                    @forelse ($campaigns as $campaign)
                        <tr>
                            <td><a href="{{ route('admin.campaigns.show', $campaign) }}" class="font-semibold text-slate-800 hover:underline">{{ $campaign->subject }}</a></td>
                            <td class="whitespace-nowrap">{{ $campaign->typeLabel() }}</td>
                            <td class="whitespace-nowrap">{{ ucfirst($campaign->status) }}{{ $campaign->status === 'scheduled' ? ' for '.\App\Services\SendTime::format($campaign->scheduled_at) : '' }}</td>
                            <td class="whitespace-nowrap">{{ $campaign->isDraft() ? '-' : $campaign->sent_count.' of '.$campaign->recipients_count }}</td>
                            <td class="whitespace-nowrap">{{ $campaign->created_at->format('j M Y') }}<div class="text-xs text-slate-500">{{ $campaign->creator?->name }}</div></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-12 text-center text-slate-500">No campaigns yet. Choose a template above to write the first one.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div>{{ $campaigns->links() }}</div>
</div>
@endsection
