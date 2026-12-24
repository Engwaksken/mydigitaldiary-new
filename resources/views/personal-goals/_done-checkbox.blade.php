{{-- Ticks a goal as completed, or reopens it. $label shows text beside the box. --}}
@php($goalDone = $goal->status === 'completed')
@once
    <style>
        /* Round and green, so it is not mistaken for the box that selects rows. */
        input[type="checkbox"].pm-goal-done {
            appearance: none !important;
            flex: none;
            box-sizing: border-box !important;
            width: 22px !important; min-width: 22px !important; height: 22px !important; min-height: 22px !important;
            margin: 0 !important; padding: 0 !important;
            border: 2px solid #059669 !important; border-radius: 9999px !important;
            background: #fff !important;
            cursor: pointer;
        }
        input[type="checkbox"].pm-goal-done:checked {
            background: #059669 url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16' fill='none' stroke='%23fff' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m3.5 8.5 3 3 6-7'/%3E%3C/svg%3E") center / 90% no-repeat !important;
        }
    </style>
@endonce
<form method="POST" action="{{ route('personal-goals.toggle', $goal->id) }}" class="shrink-0">
    @csrf
    @method('PATCH')
    <input type="hidden" name="completed" value="{{ $goalDone ? 0 : 1 }}">
    <label class="inline-flex items-center gap-2 cursor-pointer" title="{{ $goalDone ? 'Reopen goal' : 'Mark goal completed' }}">
        {{-- autocomplete off: browsers otherwise restore the old tick on reload. --}}
        <input type="checkbox" class="pm-goal-done" autocomplete="off" @checked($goalDone)
               onchange="this.disabled = true; this.form.submit();"
               aria-label="Completed: {{ $goal->title }}">
        @isset($label)<span>{{ $label }}</span>@endisset
    </label>
</form>
