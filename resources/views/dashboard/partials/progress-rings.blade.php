{{-- The Progress cards. Also returned on its own by dashboard.progress, which
     the dashboard uses to refresh them in place. --}}
@php
    $ringStyles = [
        'week' => ['color' => '#7c3aed', 'url' => route('activity'), 'hint' => 'Share of this week’s planned tasks you have completed.'],
        'annual_plans' => ['color' => '#2563eb', 'url' => route('annual-plans.index'), 'hint' => 'Average progress across this year’s plans.'],
        'savings' => ['color' => '#0d9488', 'url' => route('savings-goals.index'), 'hint' => 'Saved so far against all savings goal targets.'],
        'money_health' => ['color' => '#d97706', 'url' => route('financial-planner.index'), 'hint' => 'Score out of 100 from your latest month of income, spending and saving.'],
    ];
@endphp
@foreach ($progressRings as $ring)
    @php $style = $ringStyles[$ring['key']]; @endphp
    <a href="{{ $style['url'] }}" class="td-ring-card {{ $ring['empty'] ? 'empty' : '' }}" title="{{ $style['hint'] }}" data-ring="{{ $ring['key'] }}">
        <div class="td-ring" style="--p:{{ $ring['empty'] ? 0 : $ring['value'] }};--c:{{ $style['color'] }}">
            <div class="td-ring-num">
                @if ($ring['empty'])
                    <i class="fa-solid fa-plus" style="color:{{ $style['color'] }}"></i>
                @else
                    {{ $ring['value'] }}{{ $ring['unit'] }}
                @endif
            </div>
        </div>
        <div class="min-w-0">
            <div class="td-ring-label">{{ $ring['label'] }}</div>
            <div class="td-ring-text">{{ $ring['amount'] !== null ? money($ring['amount']) : $ring['text'] }}</div>
        </div>
    </a>
@endforeach
