@extends('layouts.app')

@section('title', 'Trial conversion')

@section('content')
<div class="max-w-5xl mx-auto space-y-6">
    <div>
        <h1 class="text-xl font-black text-slate-900">Trial conversion</h1>
        <p class="mt-1 text-sm text-slate-600">
            How much people used the diary before deciding, and how many paid. If most non-payers never really used it, work on onboarding; if heavy users still do not pay, look at price, payment and what is premium.
        </p>
    </div>

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-5">
        @foreach ($report['status'] as $label => $count)
            <div class="rounded-2xl border border-slate-200 bg-white p-4">
                <div class="text-xs font-bold uppercase tracking-wide text-slate-500">{{ $label }}</div>
                <div class="mt-1 text-2xl font-black text-slate-900">{{ number_format($count) }}</div>
            </div>
        @endforeach
    </div>

    <div class="rounded-2xl border border-slate-200 bg-white p-5">
        <h2 class="text-sm font-black text-slate-900">Users whose trial is over, by how much they used it</h2>
        <p class="mt-1 text-xs text-slate-500">
            {{ number_format($report['paid']) }} of {{ number_format($report['trial_ended']) }} paid at some point
            ({{ $report['trial_ended'] > 0 ? round($report['paid'] / $report['trial_ended'] * 100, 1) : 0 }}%). Items are everything saved in reminders, planner, notes, finance, goals, meetings, projects and health, except the "Drink water" reminder the app adds.
        </p>
        <p class="mt-1 text-xs text-slate-500">
            Paid means a completed payment was recorded; free months and access given by an admin do not count.
            @if ($report['never_verified'] > 0)
                {{ number_format($report['never_verified']) }} more signed up but never verified their email or saved anything, so they are left out of this table.
            @endif
        </p>
        <div class="mt-4 overflow-x-auto">
            <table class="w-full text-sm" data-testid="trial-buckets">
                <thead>
                    <tr class="text-left text-xs uppercase tracking-wide text-slate-500">
                        <th class="py-2 pr-4">Usage</th>
                        <th class="py-2 pr-4 text-right">Users</th>
                        <th class="py-2 pr-4 text-right">Paid</th>
                        <th class="py-2 text-right">Paid %</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($report['buckets'] as $row)
                        <tr>
                            <td class="py-2 pr-4 font-semibold text-slate-800">{{ $row['label'] }}</td>
                            <td class="py-2 pr-4 text-right tabular-nums">{{ number_format($row['users']) }}</td>
                            <td class="py-2 pr-4 text-right tabular-nums">{{ number_format($row['paid']) }}</td>
                            <td class="py-2 text-right tabular-nums">{{ $row['rate'] }}%</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="rounded-2xl border border-slate-200 bg-white p-5">
        <h2 class="text-sm font-black text-slate-900">Why people say they have not subscribed</h2>
        @if ($report['reasons'] === [])
            <p class="mt-2 text-sm text-slate-500">No answers yet. Free-plan users are asked one question on the subscription page.</p>
        @else
            <ul class="mt-3 space-y-1 text-sm">
                @foreach ($report['reasons'] as $reason => $count)
                    <li class="flex justify-between gap-4"><span>{{ $reason }}</span><span class="font-bold tabular-nums">{{ $count }}</span></li>
                @endforeach
            </ul>
            <a href="{{ route('admin.feedback.index') }}" class="mt-3 inline-block text-xs font-bold text-teal-700 underline">Read the full answers in Admin Feedback</a>
        @endif
    </div>

    <div class="rounded-2xl border border-slate-200 bg-slate-50 p-5 text-sm text-slate-700">
        <h2 class="text-sm font-black text-slate-900">Win back lapsed users</h2>
        <p class="mt-1">Give every lapsed user a one-time week of full access, with an email, in-app message and push. Each person gets it only once. Preview first, then run on the server:</p>
        <pre class="mt-2 overflow-x-auto rounded-xl bg-white p-3 text-xs">php artisan subscriptions:win-back --days=7 --dry-run
php artisan subscriptions:win-back --days=7</pre>
    </div>
</div>
@endsection
