@extends('layouts.app')

@section('title', 'App & Web Usage')

@section('content')
@php
    $when = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->diffForHumans() : null;
    $link = fn (string $key) => route('admin.usage.index', ['period' => $period, 'segment' => $key]);
@endphp
<div class="apple-page space-y-5">
    <div>
        <h1 class="text-2xl font-bold text-slate-800 tracking-tight">App &amp; Web Usage</h1>
        <p class="mt-1 text-sm text-slate-500">Which days people used the diary, on the web and in the mobile app. Shows activity only, never what anyone wrote.</p>
    </div>

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        @foreach ([
            ['App today', $today['app']], ['Web today', $today['web']],
            ['App, last 7 days', $week['app']], ['Web, last 7 days', $week['web']],
        ] as [$label, $value])
            <div class="apple-surface p-4">
                <p class="text-xs font-semibold text-slate-500">{{ $label }}</p>
                <p class="mt-1 text-2xl font-extrabold text-slate-900">{{ number_format($value) }}</p>
            </div>
        @endforeach
    </div>

    <form method="GET" action="{{ route('admin.usage.index') }}" class="apple-surface p-4 grid gap-3 sm:grid-cols-3">
        <input type="search" name="q" value="{{ $search }}" placeholder="Search name or email" aria-label="Search" class="pm-input text-sm">
        <select name="segment" class="pm-input text-sm" aria-label="Activity">
            <option value="">Choose activity (optional)</option>
            @foreach (\App\Http\Controllers\Admin\AdminUsageController::SEGMENTS as $key => $label)
                <option value="{{ $key }}" @selected($segment === $key)>{{ $label }}</option>
            @endforeach
        </select>
        <select name="period" class="pm-input text-sm" aria-label="Period">
            @foreach (\App\Http\Controllers\Admin\AdminUsageController::PERIODS as $days => $label)
                <option value="{{ $days }}" @selected($period === $days)>{{ $label }}</option>
            @endforeach
        </select>
    </form>

    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3">
        @foreach ([
            ['Registered', $totals->registered, route('admin.usage.index', ['period' => $period])],
            ['App only', $totals->app_only, $link('app_only')],
            ['Web only', $totals->web_only, $link('web_only')],
            ['Both', $totals->both_channels, $link('both')],
            ['Not active', $totals->inactive, $link('none')],
        ] as [$label, $value, $href])
            <a href="{{ $href }}" class="apple-surface p-4 block">
                <span class="block text-xs font-semibold text-slate-500">{{ $label }}</span>
                <span class="mt-1 block text-2xl font-extrabold text-slate-900">{{ number_format((int) $value) }}</span>
            </a>
        @endforeach
    </div>

    <div class="apple-surface p-5">
        <h2 class="text-sm font-bold text-slate-900">People active each day</h2>
        <div class="mt-3" style="height:260px">
            <canvas id="usage-chart" role="img" aria-label="Line chart of people active each day on the web and in the app. The same numbers are in the table below."></canvas>
        </div>
        <details class="mt-3 text-sm">
            <summary class="cursor-pointer font-semibold text-slate-600">Show as a table</summary>
            <div class="mt-2 overflow-auto" style="max-height:280px">
                <table class="apple-table min-w-full">
                    <thead><tr><th>Day</th><th>App</th><th>Web</th></tr></thead>
                    <tbody>
                        @foreach (array_reverse($daily) as $row)
                            <tr><td>{{ $row['day']->format('D j M Y') }}</td><td>{{ $row['app'] }}</td><td>{{ $row['web'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    </div>

    <div class="apple-surface p-0 overflow-hidden">
        <div class="overflow-x-auto pm-admin-table-scroll">
            <table class="apple-table min-w-full pm-admin-horizontal-table">
                <thead><tr><th>User</th><th>Last in the app</th><th>App days</th><th>Last on the web</th><th>Web days</th></tr></thead>
                <tbody>
                    @forelse ($users as $user)
                        <tr>
                            <td>
                                <a href="{{ route('admin.users.show', $user) }}" class="font-semibold text-slate-800 hover:underline">{{ $user->name }}</a>
                                <div class="text-xs text-slate-500">{{ $user->email }}</div>
                            </td>
                            @foreach (['app', 'web'] as $channel)
                                <td class="whitespace-nowrap">
                                    {{ $when($user->{"last_{$channel}_at"}) ?? '-' }}
                                    <div class="text-xs text-slate-500">{{ $devices[$user->id][$channel] ?? '' }}</div>
                                </td>
                                <td>{{ (int) $user->{"{$channel}_days"} }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-12 text-center text-slate-500">No users match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div>{{ $users->links() }}</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script>
    (function () {
        var canvas = document.getElementById('usage-chart');
        if (!canvas || typeof Chart === 'undefined') { return; }
        var series = function (label, data, color) {
            return { label: label, data: data, borderColor: color, backgroundColor: color, borderWidth: 2, pointRadius: 0, pointHoverRadius: 5, tension: 0 };
        };
        new Chart(canvas, {
            type: 'line',
            data: {
                labels: @json(array_map(fn ($row) => $row['day']->format('j M'), $daily)),
                datasets: [
                    series('App', @json(array_column($daily, 'app')), '#257de0'),
                    series('Web', @json(array_column($daily, 'web')), '#f47230')
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { intersect: false, mode: 'index' },
                scales: {
                    x: { grid: { display: false }, ticks: { color: '#64748b', maxRotation: 0, autoSkip: true, maxTicksLimit: 8 } },
                    y: { beginAtZero: true, ticks: { precision: 0, color: '#64748b' }, grid: { color: 'rgba(148,163,184,.16)' } }
                },
                plugins: { legend: { align: 'start', labels: { color: '#334155', usePointStyle: true, pointStyle: 'line' } } }
            }
        });
    })();
</script>
@endsection
