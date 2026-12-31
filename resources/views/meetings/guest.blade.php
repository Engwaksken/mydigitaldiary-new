<x-guest-layout>
    @php
        $video = $meeting->videoUrl();
        $open = $meeting->status === 'scheduled';
        $button = 'btn-primary text-white px-5 py-2.5 rounded-xl text-sm font-semibold';
    @endphp

    <p class="text-sm font-semibold text-slate-600">{{ $meeting->user->name }} invited you to</p>
    <h1 class="text-xl font-bold text-slate-900 mb-3 break-words">{{ $meeting->title }}</h1>
    <p class="text-sm text-slate-700 mb-4">
        {{ $meeting->whenText() }}
        @if ($meeting->location && ! $meeting->safe_external_url)
            <br>{{ $meeting->location }}
        @endif
    </p>

    @if ($meeting->status === 'cancelled')
        <p role="status" class="rounded-md bg-rose-50 px-4 py-3 text-sm font-medium text-rose-700">This meeting has been cancelled.</p>
    @elseif (! $open)
        <p role="status" class="rounded-md bg-slate-100 px-4 py-3 text-sm font-medium text-slate-700">This meeting has ended.</p>
    @else
        @if ($video)
            <p class="mb-4"><a href="{{ $video }}" target="_blank" rel="noopener noreferrer" class="{{ $button }}" style="display:inline-block"><i class="fa-solid fa-video" aria-hidden="true"></i> Join video call</a></p>
            <p class="text-sm text-slate-600 mb-4">Opens {{ parse_url($video, PHP_URL_HOST) }}. If the call has not started yet, wait for {{ $meeting->user->name }} to start it.</p>
        @endif
        <p class="mb-4"><a href="{{ route('meetings.guest.calendar', $token) }}" class="text-sm font-semibold text-[var(--brand-1)] underline">Add to my calendar</a></p>
    @endif

    @if ($open && trim((string) $meeting->notes) !== '')
        <h2 class="text-sm font-bold text-slate-900">Agenda</h2>
        <div class="mt-1 whitespace-pre-line break-words text-sm text-slate-700">{{ $meeting->notes }}</div>
    @endif
</x-guest-layout>
