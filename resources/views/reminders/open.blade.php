@extends('layouts.app')
@section('title', 'Reminder')
@section('content')
@php
    $tone = $details['done'] ? 'bg-emerald-50 text-emerald-700' : ($details['overdue'] ? 'bg-rose-50 text-rose-700' : 'bg-sky-50 text-sky-700');
@endphp
<div class="max-w-xl mx-auto space-y-4">
    <a href="{{ route('reminders.index') }}" class="text-sm font-semibold text-[var(--brand-1)] hover:underline"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> All reminders</a>

    <section class="rounded-2xl border border-slate-100 bg-white shadow-sm p-5">
        <h1 class="text-xl font-bold text-slate-900 break-words">{{ $details['title'] }}</h1>
        <p class="mt-3 inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold {{ $tone }}">
            <i class="fa-solid {{ $details['done'] ? 'fa-circle-check' : 'fa-clock' }}" aria-hidden="true"></i>
            {{ $details['due_label'] }}{{ $details['done'] ? ' · Done' : '' }}
        </p>
        @if ($details['message'])
            <p class="mt-3 text-sm text-slate-600 break-words">{{ $details['message'] }}</p>
        @endif
        @foreach ($details['linked_items'] as $linked)
            <p class="mt-2 text-sm text-slate-600"><i class="fa-solid fa-link text-slate-400" aria-hidden="true"></i> {{ $linked['label'] }}@if ($linked['at']) ({{ \Illuminate\Support\Carbon::parse($linked['at'])->setTimezone(config('app.timezone'))->format('D j M Y, g:i A') }})@endif</p>
        @endforeach
        @if ($details['blocked_reason'])
            <p class="mt-3 text-sm text-amber-700">{{ $details['blocked_reason'] }}</p>
        @endif

        @if ($details['can_complete'])
            <form method="POST" action="{{ route('reminders.complete', $reminder->id) }}" class="mt-5">
                @csrf
                <input type="hidden" name="due" value="{{ $due }}">
                <button type="submit" class="w-full btn-primary text-white px-4 py-3 rounded-xl text-sm font-semibold">
                    <i class="fa-solid fa-check" aria-hidden="true"></i> {{ $details['complete_label'] }}
                </button>
                @if ($details['complete_note'])
                    <p class="mt-2 text-xs text-slate-500">{{ $details['complete_note'] }}</p>
                @endif
            </form>
        @endif
        @if ($details['item_url'])
            <a href="{{ $details['item_url'] }}" class="mt-4 inline-block text-sm font-semibold text-[var(--brand-1)] hover:underline">See it in its list</a>
        @endif
    </section>

    @if ($details['can_reschedule'])
        <section class="rounded-2xl border border-slate-100 bg-white shadow-sm p-5">
            <h2 class="font-bold text-slate-900">Reschedule</h2>
            @if ($details['repeats'])
                <p class="mt-1 text-sm text-slate-500">This moves this time only. The repeat schedule stays the same.</p>
            @endif
            <form method="POST" action="{{ route('reminders.reschedule', $reminder->id) }}" class="mt-3">
                @csrf
                <input type="hidden" name="due" value="{{ $due }}">
                <div class="flex flex-wrap gap-2 mb-3">
                    @foreach (['In 1 hour' => now()->addHour(), 'Tomorrow' => now()->addDay(), 'Next week' => now()->addWeek()] as $label => $time)
                        <button type="button" class="rounded-full border border-slate-200 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50"
                                onclick="document.getElementById('reminder-new-time').value = @js($time->format('Y-m-d\TH:i'))">{{ $label }}</button>
                    @endforeach
                </div>
                <label for="reminder-new-time" class="block text-sm font-medium text-slate-700 mb-1">New date and time</label>
                <input type="datetime-local" id="reminder-new-time" name="at" required min="{{ now()->addMinute()->format('Y-m-d\TH:i') }}" value="{{ old('at') }}" class="w-full rounded-xl border-slate-300 text-sm">
                <button type="submit" class="mt-3 w-full rounded-xl border border-[var(--brand-1)] px-4 py-3 text-sm font-semibold text-[var(--brand-1)] hover:bg-slate-50">
                    <i class="fa-solid fa-calendar-days" aria-hidden="true"></i> Reschedule
                </button>
            </form>
        </section>
    @endif
</div>
@endsection
