@extends('layouts.app')

@section('title', 'Meeting: ' . $meeting->title)

@section('content')
    {{-- A <section>, not a <main>: layouts/app.blade.php already owns the
         page's only <main> landmark, and two of them is a landmark-structure
         failure (WCAG 1.3.1). Classes and spacing are unchanged; public/
         css/responsive.css matches `section` and `main > *` with the same
         declarations, so mobile rendering is identical. --}}
    @php
        $isHost = (int) $meeting->user_id === (int) auth()->id();
        $canCall = ! empty($externalUrl) || ($meeting->status === 'scheduled' && $meeting->videoUrl());
        $recordUrl = route('meetings.notes', $meeting).'#record-meeting';
    @endphp
    <section class="max-w-2xl mx-auto px-4 py-8" aria-label="Meeting details">
        <section class="rounded-2xl border border-emerald-200 bg-emerald-50 p-6 shadow-sm">
            <p class="text-sm font-semibold text-emerald-700">My Digital Diary meeting</p>
            <h1 class="mt-1 text-2xl font-bold text-slate-900">{{ $meeting->title }}</h1>
            <p class="mt-3 text-slate-700">
                {{ $meeting->start_at?->format('D, M j, Y · g:i A') }}
                @if ($meeting->end_at)
                    - {{ $meeting->end_at->format('g:i A') }}
                @endif
            </p>
            @if ($meeting->location)
                <p class="mt-2 text-slate-600">{{ $meeting->location }}</p>
            @endif
            @if ($meeting->notes)
                <div class="mt-4 whitespace-pre-line text-slate-700">{{ $meeting->notes }}</div>
            @endif
            @if (!empty($externalUrl))
                <div class="mt-6 rounded-lg border border-amber-200 bg-amber-50 p-4 text-slate-700">
                    <h2 class="font-semibold text-slate-900">You’re leaving My Digital Diary</h2>
                    <p class="mt-1 text-sm">This meeting is hosted at <strong>{{ parse_url($externalUrl, PHP_URL_HOST) }}</strong>.</p>
                    <p class="mt-1 break-all text-sm text-slate-600">{{ $externalUrl }}</p>
                    <a href="{{ $externalUrl }}" data-meeting-call target="_blank" rel="noopener noreferrer" class="mt-4 inline-flex rounded-lg bg-emerald-600 px-4 py-2 font-semibold text-white hover:bg-emerald-700">
                        Continue to external meeting
                    </a>
                </div>
            @endif
            @if (empty($externalUrl) && $meeting->status === 'scheduled' && ($video = $meeting->videoUrl()))
                <div class="mt-6">
                    <a href="{{ $video }}" data-meeting-call target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-2 rounded-lg bg-emerald-600 px-4 py-2 font-semibold text-white hover:bg-emerald-700">
                        <i class="fa-solid fa-video" aria-hidden="true"></i> {{ (int) $meeting->user_id === (int) auth()->id() ? 'Start video call' : 'Join video call' }}
                    </a>
                    @if (parse_url($video, PHP_URL_HOST) === 'meet.jit.si' && (int) $meeting->user_id === (int) auth()->id())
                        <p class="mt-2 text-sm text-slate-600">Jitsi asks the host to sign in with Google, GitHub or Facebook to start the call.</p>
                    @endif
                </div>
            @endif
            @if ($isHost && $canCall)
                <label class="mt-4 flex items-start gap-2 text-sm text-slate-700">
                    <input type="checkbox" id="record-with-call" class="mt-0.5 rounded border-slate-300">
                    <span><strong>Record this meeting.</strong> I have told everyone and they agree. The call opens in a new tab and this page opens the recorder.</span>
                </label>
                <script>
                    document.querySelectorAll('[data-meeting-call]').forEach(function (link) {
                        link.addEventListener('click', function () {
                            if (! document.getElementById('record-with-call').checked) { return; }
                            try { sessionStorage.setItem('pm-record-meeting-{{ $meeting->id }}', '1'); } catch (error) {}
                            // Let the browser open the call first.
                            setTimeout(function () { window.location.href = @json($recordUrl); }, 300);
                        });
                    });
                </script>
            @elseif ($isHost)
                <a href="{{ $recordUrl }}" class="mt-6 inline-flex items-center gap-2 rounded-lg border border-emerald-600 bg-white px-4 py-2 font-semibold text-emerald-700 hover:bg-emerald-50">
                    <i class="fa-solid fa-microphone" aria-hidden="true"></i> Record this meeting
                </a>
            @endif
            @if ($meeting->status === 'scheduled' && ($inviteUrl = $meeting->inviteUrl()))
                <div class="mt-6 border-t border-emerald-200 pt-4">
                    <label for="meeting-invite-url" class="text-sm font-semibold text-slate-900">Link for guests</label>
                    <div class="mt-1 flex flex-wrap gap-2">
                        <input id="meeting-invite-url" type="text" readonly value="{{ $inviteUrl }}" class="pm-input min-w-0 flex-1 text-sm" onfocus="this.select()">
                        <button type="button" class="apple-btn" onclick="var b=this,f=document.getElementById('meeting-invite-url');f.select();navigator.clipboard.writeText(f.value).then(function(){b.textContent='Copied'})">Copy link</button>
                    </div>
                    <p class="mt-1 text-sm text-slate-600">Anyone with this link can join without an account.</p>
                </div>
            @endif
            <a href="{{ route('meetings.index') }}" class="mt-6 inline-flex rounded-lg bg-emerald-600 px-4 py-2 font-semibold text-white hover:bg-emerald-700">
                Open my meetings
            </a>
        </section>
    </section>
@endsection
