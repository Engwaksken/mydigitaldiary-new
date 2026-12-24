{{-- What is left of a budget item once part of it has been spent. --}}
@php
    $spent = (float) $item->spent_amount;
    $left = (float) $item->remaining_amount;
@endphp
@if ($left < 0)
    <span class="pm-budget-left is-over">{{ money(abs($left)) }} over</span>
@elseif ($spent > 0 && $left > 0 && ! $item->is_expensed)
    <span class="pm-budget-left">Balance {{ money($left) }}</span>
    <span class="pm-budget-spent">{{ money($spent) }} spent</span>
@endif
