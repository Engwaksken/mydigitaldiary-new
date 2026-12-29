{{-- Actual progress, planned funding and budget use of a goal, kept apart. --}}
@php
    $figures = array_filter([
        'Target' => $funding['target'],
        $funding['tracks_spending'] ? 'Spent so far' : 'Saved so far' => $funding['target'] !== null ? $funding['actual'] : null,
        'Still to go' => $funding['remaining'],
        'Planned in budgets' => $funding['planned'],
        'Used from budgets' => $funding['budget_used'],
        'Not yet planned' => $funding['unfunded'],
    ], fn ($value) => $value !== null);
@endphp
<section class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
    <div class="p-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="font-bold text-slate-900">Budgets for this goal</h2>
            <p class="text-xs text-slate-500">Budgets are plans. {{ $funding['tracks_spending'] ? 'Only linked expenses move this goal forward.' : 'They do not change this goal\'s progress.' }}</p>
        </div>
        @unless($goal->is_archived)
            <a href="{{ route('budgets.index', array_filter(['goal' => $goal->id, 'amount' => $funding['suggested']['monthly']])) }}" class="px-4 py-2.5 rounded-xl text-white font-semibold text-sm" style="background:var(--brand-1)"><i class="fa-solid fa-plus mr-1" aria-hidden="true"></i>Create budget</a>
        @endunless
    </div>
    @if($funding['budgets_total'] > 0 || $funding['target'] !== null)
        <dl class="p-4 grid grid-cols-2 lg:grid-cols-3 gap-2">
            @foreach($figures as $label => $value)
                <div class="rounded-xl bg-slate-50 border border-slate-100 p-3"><dt class="text-[11px] text-slate-500">{{ $label }}</dt><dd class="font-bold text-slate-900 mt-1">{{ money($value) }}</dd></div>
            @endforeach
        </dl>
    @endif
    @if($funding['opening'] > 0)
        <p class="px-4 pb-3 text-xs text-slate-500">Includes {{ money($funding['opening']) }} recorded before linked expenses were tracked.</p>
    @endif
    @if($funding['suggested']['monthly'])
        <p class="px-4 pb-3 text-xs text-slate-500">Setting aside {{ money($funding['suggested']['monthly']) }} a month would cover what is not yet planned by {{ $goal->target_date->format('d M Y') }}.</p>
    @endif
    <div class="divide-y divide-slate-100 border-t border-slate-100">
        @forelse($funding['budgets'] as $budget)
            <a href="{{ route('budgets.index', ['budget_month' => $budget->month_year]) }}" class="p-4 flex items-center justify-between gap-3 hover:bg-slate-50">
                <span class="min-w-0"><span class="block font-semibold text-slate-900 truncate">{{ $budget->category }}</span><span class="block text-xs text-slate-500">{{ ucfirst($budget->period) }} · {{ $budget->month_year }} · {{ $budget->paymentLabel() }}</span></span>
                <span class="text-right text-sm"><span class="block font-bold text-slate-900">{{ money($budget->amount) }}</span><span class="block text-xs text-slate-500">{{ money($budget->spent_amount) }} spent</span></span>
            </a>
        @empty
            <p class="p-6 text-center text-sm text-slate-500">No budgets yet. Create one to plan the money for this goal.</p>
        @endforelse
        @if($funding['budgets_total'] > $funding['budgets']->count())
            <p class="p-3 text-center text-xs text-slate-500">Showing the latest {{ $funding['budgets']->count() }} of {{ $funding['budgets_total'] }}.</p>
        @endif
    </div>
</section>
