@extends('layouts.app')

@section('title', 'Meeting Notes')

@section('content')

@php
    $tz = auth()->user()?->timezone ?: 'Africa/Kampala';

    /*
     * Extract attendee emails from the Meeting attendees field.
     * Supports:
     * - comma/semicolon/new-line separated strings
     * - arrays of emails
     * - arrays/objects containing email/value fields
     */
    $attendeeEmails = collect();

    $rawAttendees = $meeting->attendees ?? null;

    if (
        is_array($rawAttendees)
        || $rawAttendees instanceof \Illuminate\Support\Collection
    ) {
        $attendeeEmails = collect($rawAttendees)
            ->map(function ($entry) {
                if (is_string($entry)) {
                    return trim($entry);
                }

                if (is_array($entry)) {
                    return trim(
                        (string) (
                            $entry['email']
                            ?? $entry['value']
                            ?? ''
                        )
                    );
                }

                if (is_object($entry)) {
                    return trim(
                        (string) (
                            $entry->email
                            ?? $entry->value
                            ?? ''
                        )
                    );
                }

                return '';
            });
    } elseif (filled($rawAttendees)) {
        $attendeeEmails = collect(
            preg_split(
                '/[,;\n]+/',
                (string) $rawAttendees
            )
        );
    }

    $attendeeEmails = $attendeeEmails
        ->map(fn ($email) => trim((string) $email))
        ->filter(
            fn ($email) => filter_var(
                $email,
                FILTER_VALIDATE_EMAIL
            )
        )
        ->unique()
        ->values();

    $attendeeEmailString = $attendeeEmails->implode(', ');
@endphp


<div
    id="meeting-notes-page"
    class="space-y-4"
>

    {{-- =========================================================
         HEADER
    ========================================================== --}}
    <div class="flex flex-wrap items-start justify-between gap-3">

        <div class="min-w-0">
            <div class="text-xs font-black uppercase tracking-[.12em] text-slate-400">
                Meeting Workspace
            </div>

            <h1 class="mt-1 text-xl font-black text-slate-900">
                {{ $meeting->title }}
            </h1>

            <p class="mt-1 text-sm text-slate-500">
                @if($meeting->start_at)
                    {{
                        optional($meeting->start_at)
                            ->timezone($tz)
                            ->format('d M Y, g:i A')
                    }}
                @endif

                @if($meeting->location)
                    <span>
                        · {{ $meeting->location }}
                    </span>
                @endif
            </p>
        </div>


        <div class="flex flex-wrap items-center gap-2">

            @if($meeting->diary_join_url)
                <a
                    href="{{ $meeting->diary_join_url }}"
                    class="btn-primary inline-flex items-center rounded-xl px-4 py-2.5 text-sm font-bold text-white"
                >
                    <i class="fa-solid fa-video mr-1"></i>
                    Join meeting
                </a>
            @endif


            <a
                href="{{ route('meetings.index') }}"
                class="apple-btn inline-flex items-center rounded-xl px-4 py-2.5 text-sm font-bold"
            >
                <i class="fa-solid fa-arrow-left mr-1"></i>
                Meetings
            </a>

        </div>
    </div>


    {{-- =========================================================
         ALERTS
    ========================================================== --}}
    @if(session('success'))
        <x-alert type="success" :message="session('success')" />
    @endif


    @if($errors->any())
        <x-alert type="error" :dismissible="false" :auto-dismiss="false">
            <div class="mb-1 font-bold">
                Please check the following:
            </div>

            <ul class="list-disc space-y-1 pl-5">
                @foreach($errors->all() as $error)
                    <li>
                        {{ $error }}
                    </li>
                @endforeach
            </ul>
        </x-alert>
    @endif


    {{-- =========================================================
         WORKSPACE
    ========================================================== --}}
    <section class="apple-surface overflow-hidden rounded-2xl">

        {{-- Tabs --}}
        <div
            class="meeting-tabs"
            role="tablist"
            aria-label="Meeting workspace"
        >

            <button
                type="button"
                class="meeting-tab is-active"
                data-meeting-tab="notes"
                role="tab"
            >
                <i class="fa-solid fa-note-sticky"></i>
                Notes
            </button>


            <button
                type="button"
                class="meeting-tab"
                data-meeting-tab="record-meeting"
                role="tab"
            >
                <i class="fa-solid fa-record-vinyl"></i>
                Record Meeting
            </button>


            <button
                type="button"
                class="meeting-tab"
                data-meeting-tab="transcripts-summary"
                role="tab"
            >
                <i class="fa-solid fa-file-waveform"></i>
                Transcript &amp; Summary
            </button>

        </div>


        <div class="p-4 sm:p-5">

            {{-- =================================================
                 NOTES PANEL
            ================================================== --}}
            <div
                class="meeting-panel"
                data-meeting-panel="notes"
            >

                <form
                    method="POST"
                    action="{{ route('meetings.notes.update', $meeting) }}"
                >
                    @csrf
                    @method('PUT')


                    <label
                        for="meeting-notes"
                        class="text-sm font-black text-slate-800"
                    >
                        Meeting Notes / Minutes
                    </label>


                    <textarea
                        id="meeting-notes"
                        name="notes"
                        rows="16"
                        class="pm-input mt-2 w-full"
                        placeholder="Write discussion points, decisions, actions and follow-up notes..."
                    >{{ old('notes', $meeting->notes) }}</textarea>


                    <div class="mt-4 flex flex-wrap justify-between gap-2">

                        <div class="flex flex-wrap gap-2">

                            <a
                                href="{{ route('meetings.notes.pdf', $meeting) }}"
                                class="apple-btn rounded-xl px-4 py-2.5 text-sm font-bold"
                            >
                                <i class="fa-solid fa-file-pdf mr-1"></i>
                                Download PDF
                            </a>


                            <button
                                type="button"
                                data-open-email-notes
                                class="apple-btn rounded-xl px-4 py-2.5 text-sm font-bold"
                            >
                                <i class="fa-solid fa-envelope mr-1"></i>
                                Email Notes
                            </button>

                        </div>


                        <button
                            type="submit"
                            class="btn-primary rounded-xl px-5 py-2.5 text-sm font-bold text-white"
                        >
                            <i class="fa-solid fa-floppy-disk mr-1"></i>
                            Save Notes
                        </button>

                    </div>

                </form>

            </div>


            {{-- =================================================
                 RECORD MEETING PANEL
            ================================================== --}}
            <div
                id="record-meeting"
                class="meeting-panel"
                data-meeting-panel="record-meeting"
                hidden
            >

                <div class="grid gap-4 lg:grid-cols-2">


                    {{-- Browser recorder --}}
                    <div class="meeting-work-card">

                        <div class="flex flex-wrap items-start justify-between gap-3">

                            <div>
                                <h2 class="font-black text-slate-900">
                                    <i class="fa-solid fa-record-vinyl mr-1 text-rose-600"></i>
                                    Record in Browser
                                </h2>

                                <p class="mt-1 text-xs leading-5 text-slate-500">
                                    Click Start Recording, then choose a physical (in-person) or online meeting.
                                </p>
                            </div>


                            <div
                                id="recording-badge"
                                class="meeting-recording-badge"
                            >
                                <span class="meeting-recording-dot"></span>

                                <span id="recording-badge-label">
                                    Not recording
                                </span>
                            </div>

                        </div>


                        <div
                            id="recording-message"
                            class="hidden meeting-recording-message"
                            role="status"
                            aria-live="polite"
                        ></div>


                        {{-- Unsaved recordings kept in this browser (IndexedDB) after a failed upload or closed tab --}}
                        <div
                            id="recording-recovery"
                            class="hidden meeting-recording-recovery"
                            role="region"
                            aria-label="Unsaved recordings"
                        >
                            <p class="meeting-recording-recovery-title">
                                Unsaved recordings found in this browser
                            </p>
                            <ul id="recording-recovery-list"></ul>
                        </div>


                        {{-- Sources --}}
                        <div class="mt-4 grid gap-3 sm:grid-cols-2">

                            <div
                                id="microphone-source-card"
                                class="meeting-audio-source"
                            >
                                <div class="meeting-audio-source-icon">
                                    <i class="fa-solid fa-microphone"></i>
                                </div>

                                <div>
                                    <div class="text-xs font-black text-slate-800">
                                        Microphone
                                    </div>

                                    <div
                                        id="microphone-status"
                                        class="text-xs text-slate-500"
                                    >
                                        Waiting
                                    </div>
                                </div>
                            </div>


                            <div
                                id="meeting-audio-source-card"
                                class="meeting-audio-source"
                            >
                                <div class="meeting-audio-source-icon">
                                    <i class="fa-solid fa-volume-high"></i>
                                </div>

                                <div>
                                    <div class="text-xs font-black text-slate-800">
                                        Meeting Audio
                                    </div>

                                    <div
                                        id="meeting-audio-status"
                                        class="text-xs text-slate-500"
                                    >
                                        Waiting
                                    </div>
                                </div>
                            </div>

                        </div>


                        <div class="meeting-recording-help">
                            <i class="fa-solid fa-circle-info mt-0.5"></i>

                            <div>
                                <strong>Physical meeting:</strong>
                                <p class="mt-1">Only your microphone is recorded. Allow microphone access and keep this page open.</p>

                                <strong class="mt-2 block">Online meeting:</strong>
                                <p class="mt-1">When Chrome or Edge asks what to share, pick the meeting tab and turn on <strong>Share tab audio</strong>. Your microphone is recorded too.</p>
                            </div>
                        </div>


                        <label class="meeting-consent">
                            <input
                                type="checkbox"
                                id="record-consent"
                                class="mt-0.5"
                            >

                            <span>
                                I confirm participants have been informed and consent to this recording where required.
                            </span>
                        </label>


                        <div class="mt-4 flex flex-wrap items-center gap-2">

                            <button
                                type="button"
                                id="start-recording"
                                class="meeting-control meeting-control-start"
                            >
                                <i class="fa-solid fa-circle"></i>
                                Start Recording
                            </button>


                            <button
                                type="button"
                                id="pause-recording"
                                class="meeting-control meeting-control-pause hidden"
                            >
                                <i class="fa-solid fa-pause"></i>
                                Pause
                            </button>


                            <button
                                type="button"
                                id="resume-recording"
                                class="meeting-control meeting-control-resume hidden"
                            >
                                <i class="fa-solid fa-play"></i>
                                Resume
                            </button>


                            <button
                                type="button"
                                id="stop-recording"
                                class="meeting-control meeting-control-stop hidden"
                            >
                                <i class="fa-solid fa-stop"></i>
                                Stop &amp; Save
                            </button>


                            <div
                                id="recording-timer"
                                class="meeting-timer"
                            >
                                00:00:00
                            </div>

                        </div>


                        <div
                            id="recording-status"
                            class="mt-3 text-xs font-bold text-slate-500"
                        >
                            Ready to record.
                        </div>

                    </div>


                    {{-- Existing upload --}}
                    <div class="meeting-work-card">

                        <h2 class="font-black text-slate-900">
                            <i class="fa-solid fa-cloud-arrow-up mr-1 text-blue-600"></i>
                            Upload Existing Recording
                        </h2>


                        <p class="mt-1 text-xs leading-5 text-slate-500">
                            Upload audio or video captured on another device.
                        </p>


                        <form
                            method="POST"
                            action="{{ route('meetings.recordings.upload', $meeting) }}"
                            enctype="multipart/form-data"
                            class="mt-4 space-y-3"
                        >
                            @csrf


                            <input
                                type="file"
                                name="audio"
                                accept="audio/*,video/*,.webm,.weba,.ogg,.oga,.opus,.m4a,.mp3,.wav,.mp4,.mov"
                                required
                                class="pm-input w-full"
                            >


                            <button
                                type="submit"
                                class="btn-primary rounded-xl px-4 py-2.5 text-sm font-bold text-white"
                            >
                                <i class="fa-solid fa-upload mr-1"></i>
                                Upload Recording
                            </button>

                        </form>

                    </div>

                </div>

            </div>


            {{-- =================================================
                 TRANSCRIPTS & SUMMARY PANEL
            ================================================== --}}
            <div
                id="transcripts-summary"
                class="meeting-panel"
                data-meeting-panel="transcripts-summary"
                hidden
            >

                <div class="space-y-4">

                    @forelse($recordings as $recording)

                        <article class="meeting-work-card">

                            <div class="flex flex-wrap items-start justify-between gap-3">

                                <div>

                                    <h3 class="font-black text-slate-900">
                                        Recording #{{ $recording->id }}
                                    </h3>


                                    <div class="mt-1 flex flex-wrap items-center gap-2">

                                        <span class="meeting-status-pill">
                                            {{ ucfirst($recording->status) }}
                                        </span>


                                        <span class="text-xs text-slate-500">
                                            <i class="fa-regular fa-clock mr-1"></i>
                                            {{ $recording->formattedDuration() }}
                                        </span>


                                        @if($recording->audio_path && $recording->file_size_mb !== null)

                                            <span
                                                class="text-xs text-slate-500"
                                                data-file-size-mb="{{ $recording->file_size_mb }}"
                                            >
                                                <i class="fa-solid fa-hard-drive mr-1"></i>
                                                {{ number_format((float) $recording->file_size_mb, 1) }} MB
                                            </span>

                                            @if($recording->file_size_mb > 30)

                                                <a
                                                    href="{{ route('extra-requests.create') }}"
                                                    class="apple-btn rounded-xl px-3 py-2 text-xs font-bold"
                                                    data-top-up-link
                                                >
                                                    <i class="fa-solid fa-plus mr-1"></i>
                                                    Top-up
                                                </a>

                                            @endif

                                        @endif

                                    </div>

                                </div>


                                <x-row-menu :label="'Recording #'.$recording->id">
                                    <button
                                        type="button"
                                        class="pm-dt-menu-item is-danger"
                                        data-recording-delete
                                        data-action="{{ route('meeting-recordings.destroy', $recording) }}"
                                        data-label="Recording #{{ $recording->id }}"
                                    >
                                        <i class="fa-solid fa-trash-can" aria-hidden="true"></i> Delete
                                    </button>
                                </x-row-menu>

                            </div>


                            {{-- Long recordings are transcribed part by part in the background --}}
                            @if($recording->status === 'completed' && $recording->transcription_status === 'processing' && ! $recording->transcript)

                                <div
                                    class="meeting-recording-message info mt-4"
                                    role="status"
                                    aria-live="polite"
                                    data-transcription-poll="{{ route('meeting-recordings.transcription-status', $recording) }}"
                                >
                                    <i class="fa-solid fa-spinner fa-spin mr-1"></i>
                                    <span data-transcription-poll-text>
                                        Transcribing this recording. The transcript will appear here automatically.
                                    </span>
                                </div>

                            @elseif($recording->transcription_status === 'failed' && $recording->transcription_error && ! $recording->transcript)

                                <div class="meeting-recording-message error mt-4" role="status">
                                    {{ $recording->transcription_error }}

                                    @if(str_contains(strtolower($recording->transcription_error), 'per-meeting transcription limit'))
                                        <a
                                            href="{{ route('extra-requests.create') }}"
                                            class="apple-btn mt-3 inline-flex rounded-xl px-3 py-2 text-xs font-bold"
                                            data-top-up-link
                                        >
                                            <i class="fa-solid fa-plus mr-1"></i>
                                            Top up recording quota
                                        </a>
                                    @endif
                                </div>

                            @endif


                            @if($recording->audio_path)

                                <div class="mt-4 rounded-xl bg-slate-50 p-3">

                                    <audio
                                        controls
                                        preload="metadata"
                                        class="w-full"
                                    >
                                        <source
                                            src="{{ route('meeting-recordings.audio.stream', $recording) }}"
                                        >
                                    </audio>

                                </div>

                                {{-- Audio Editor / Waveform --}}
                                <div class="mt-4">
                                    <button
                                        type="button"
                                        class="meeting-edit-audio-button"
                                        data-recording-id="{{ $recording->id }}"
                                        data-audio-url="{{ route('meeting-recordings.audio.stream', $recording) }}"
                                        data-duration="{{ $recording->duration_seconds }}"
                                    >
                                        <i class="fa-solid fa-waveform-lines mr-1"></i>
                                        Edit Audio (Cut/Trim)
                                    </button>
                                </div>

                            @endif


                            {{-- Actions --}}
                            <div class="mt-4 flex flex-wrap items-center gap-2">

                                @if($recording->audio_path)

                                    <a
                                        href="{{ route('meeting-recordings.audio', $recording) }}"
                                        class="apple-btn rounded-xl px-3 py-2 text-xs font-bold"
                                    >
                                        <i class="fa-solid fa-download mr-1"></i>
                                        Audio
                                    </a>


<form
                                        method="POST"
                                        action="{{ route('meeting-recordings.process', $recording) }}"
                                        class="flex flex-wrap items-center gap-2 transcribe-form"
                                        data-recording-id="{{ $recording->id }}"
                                        data-check-capacity-url="{{ route('meeting-recordings.check-capacity', $recording) }}"
                                    >
                                        @csrf


                                        <select
                                            name="transcription_language"
                                            class="pm-input meeting-language-select"
                                        >
                                            <option value="auto">
                                                Auto detect
                                            </option>

                                            <option value="en-GB">
                                                UK English
                                            </option>

                                            <option value="lg">
                                                Luganda
                                            </option>

                                            <option value="sw">
                                                Kiswahili
                                            </option>
                                        </select>


                                        <button
                                            type="submit"
                                            class="btn-primary rounded-xl px-3 py-2 text-xs font-bold text-white transcribe-submit-btn"
                                        >
                                            <i class="fa-solid fa-wand-magic-sparkles mr-1"></i>
                                            Transcribe & Summarise
                                        </button>

                                    </form>

                                @endif


                                @if($recording->transcript)

                                    <a
                                        href="{{ route('meeting-recordings.transcript.download', $recording) }}"
                                        class="apple-btn rounded-xl px-3 py-2 text-xs font-bold"
                                    >
                                        <i class="fa-solid fa-file-arrow-down mr-1"></i>
                                        Transcript
                                    </a>

                                @endif


                                @if($recording->summary)

                                    <a
                                        href="{{ route('meeting-recordings.summary.download', $recording) }}"
                                        class="apple-btn rounded-xl px-3 py-2 text-xs font-bold"
                                    >
                                        <i class="fa-solid fa-file-arrow-down mr-1"></i>
                                        Summary
                                    </a>

                                @endif


                                @if(
                                    $recording->transcript
                                    || $recording->summary
                                )

                                    <button
                                        type="button"
                                        class="meeting-share-button"
                                        data-meeting-share
                                        data-action="{{ route('meeting-recordings.email-summary', $recording) }}"
                                        data-attendees="{{ $attendeeEmailString }}"
                                        data-has-transcript="{{ $recording->transcript ? '1' : '0' }}"
                                        data-has-summary="{{ $recording->summary ? '1' : '0' }}"
                                    >
                                        <i class="fa-solid fa-paper-plane"></i>
                                        Share with Attendees
                                    </button>

                                @endif

                            </div>


                            {{-- Transcript --}}
                            @if($recording->transcript)

                                <div class="meeting-result-section">

                                    <h4 class="text-sm font-black text-slate-900">
                                        <i class="fa-solid fa-file-lines mr-1 text-blue-600"></i>
                                        Transcript
                                    </h4>


                                    <p class="mt-1 text-xs text-slate-500">
                                        Review and correct the transcript before sharing it with attendees.
                                    </p>


                                    <form
                                        method="POST"
                                        action="{{ route('meeting-recordings.transcript.update', $recording) }}"
                                        class="mt-2"
                                    >
                                        @csrf
                                        @method('PUT')


                                        <textarea
                                            name="transcript"
                                            rows="8"
                                            class="pm-input w-full"
                                        >{{ $recording->transcript }}</textarea>


                                        <button
                                            type="submit"
                                            class="mt-2 apple-btn rounded-xl px-3 py-2 text-xs font-bold"
                                        >
                                            <i class="fa-solid fa-floppy-disk mr-1"></i>
                                            Save Transcript
                                        </button>

                                    </form>

                                </div>

                            @endif


                            {{-- Summary --}}
                            @if($recording->summary)

                                @php
                                    $sum = (array) $recording->summary;
                                @endphp


                                <div class="meeting-result-section">

                                    <h4 class="text-sm font-black text-slate-900">
                                        <i class="fa-solid fa-wand-magic-sparkles mr-1 text-violet-600"></i>
                                        AI Meeting Summary
                                    </h4>


                                    <div class="mt-3 grid gap-3 md:grid-cols-2">


                                        <div class="meeting-summary-box">

                                            <h5 class="text-sm font-black text-slate-800">
                                                Main Discussion Points
                                            </h5>


                                            <ul class="mt-2 list-disc pl-5 text-sm text-slate-600">

                                                @forelse($sum['main_points'] ?? [] as $point)

                                                    <li>
                                                        {{ $point }}
                                                    </li>

                                                @empty

                                                    <li>
                                                        No discussion points yet.
                                                    </li>

                                                @endforelse

                                            </ul>

                                        </div>


                                        <div class="meeting-summary-box">

                                            <h5 class="text-sm font-black text-slate-800">
                                                Decisions
                                            </h5>


                                            <ul class="mt-2 list-disc pl-5 text-sm text-slate-600">

                                                @forelse($sum['decisions'] ?? [] as $decision)

                                                    <li>
                                                        {{ $decision }}
                                                    </li>

                                                @empty

                                                    <li>
                                                        No decisions yet.
                                                    </li>

                                                @endforelse

                                            </ul>

                                        </div>


                                        <div class="meeting-summary-box md:col-span-2">

                                            <h5 class="text-sm font-black text-slate-800">
                                                Action Items
                                            </h5>


                                            <ul class="mt-2 space-y-2 text-sm text-slate-600">

                                                @forelse($sum['action_items'] ?? [] as $item)

                                                    <li class="flex items-start gap-2">

                                                        <i class="fa-solid fa-circle-check mt-1 text-emerald-500"></i>

                                                        <div>

                                                            @if(is_array($item))

                                                                <span>
                                                                    {{ $item['task'] ?? '' }}
                                                                </span>


                                                                @if(!empty($item['assigned_to']))
                                                                    <span class="text-slate-400">
                                                                        -
                                                                        {{ $item['assigned_to'] }}
                                                                    </span>
                                                                @endif


                                                                @if(!empty($item['deadline']))
                                                                    <span class="text-slate-400">
                                                                        ·
                                                                        {{ $item['deadline'] }}
                                                                    </span>
                                                                @endif

                                                            @else

                                                                {{ $item }}

                                                            @endif

                                                        </div>

                                                    </li>

                                                @empty

                                                    <li>
                                                        No action items yet.
                                                    </li>

                                                @endforelse

                                            </ul>

                                        </div>


                                        @if(!empty($sum['questions_for_followup']))

                                            <div class="meeting-summary-box md:col-span-2">

                                                <h5 class="text-sm font-black text-slate-800">
                                                    Follow-up Questions
                                                </h5>


                                                <ul class="mt-2 list-disc pl-5 text-sm text-slate-600">

                                                    @foreach($sum['questions_for_followup'] as $question)

                                                        <li>
                                                            {{ $question }}
                                                        </li>

                                                    @endforeach

                                                </ul>

                                            </div>

                                        @endif

                                    </div>

                                </div>

                            @endif

                            {{-- Segments --}}
                            <div
                                class="meeting-segments-section"
                                data-recording-id="{{ $recording->id }}"
                            >
                                <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                                    <h4 class="text-sm font-black text-slate-900">
                                        <i class="fa-solid fa-scissors mr-1 text-amber-600"></i>
                                        Audio Segments
                                    </h4>
                                    <span class="text-xs text-slate-500" id="segments-count-{{ $recording->id }}">Loading...</span>
                                </div>
                                <div class="meeting-segments-list space-y-2" id="segments-list-{{ $recording->id }}"></div>
                            </div>

                        </article>


                    @empty

                        <x-empty-state
                            icon="fa-solid fa-headphones"
                            title="No recordings yet."
                        >
                            <x-slot name="action">
                                <button
                                    type="button"
                                    data-go-to-recording
                                    class="apple-btn rounded-xl px-4 py-2 text-sm font-bold"
                                >
                                    <i class="fa-solid fa-record-vinyl mr-1"></i>
                                    Record Meeting
                                </button>
                            </x-slot>
                        </x-empty-state>

                    @endforelse


                    @if(method_exists($recordings, 'links'))

                        <div>
                            {{ $recordings->links() }}
                        </div>

                    @endif

                </div>

            </div>

        </div>

    </section>

</div>


{{-- =============================================================
     SHARE MEETING INFORMATION MODAL
     (fixed header/footer + body-only scrolling)
 ============================================================== --}}
<dialog
    id="meeting-share-dialog"
    class="meeting-share-dialog"
>

    <form
        id="meeting-share-form"
        method="POST"
        class="meeting-share-form"
    >
        @csrf


        {{-- Fixed Header --}}
        <header class="meeting-share-header">

            <div class="min-w-0">

                <h3 class="text-lg font-black text-slate-900">
                    Share Meeting Information
                </h3>


                <p class="mt-1 text-xs text-slate-500">
                    Send notes, transcript and AI summary by email.
                </p>

            </div>


            <button
                type="button"
                data-close-meeting-share
                class="meeting-dialog-close shrink-0"
                aria-label="Close share dialog"
            >
                <i class="fa-solid fa-xmark"></i>
            </button>

        </header>


        {{-- ONLY THIS SECTION SCROLLS --}}
        <div class="meeting-share-body">

            <div
                id="meeting-share-validation"
                class="meeting-recording-message error hidden mb-4"
                role="alert"
            ></div>

            <div>

                <label
                    for="meeting-share-emails"
                    class="meeting-label"
                >
                    Recipients
                </label>


                <textarea
                    name="emails"
                    id="meeting-share-emails"
                    rows="3"
                    required
                    class="pm-input mt-1 w-full"
                    placeholder="attendee@example.com, another@example.com"
                ></textarea>


                <p class="mt-1 text-[11px] leading-5 text-slate-400">
                    Attendee email addresses are filled automatically.
                    You can add or remove recipients before sending.
                </p>

            </div>


            <div class="mt-5">

                <label class="meeting-label">
                    Include
                </label>


                <div class="mt-2 grid gap-3 sm:grid-cols-3">


                    <label class="meeting-share-option">

                        <input
                            type="checkbox"
                            id="share-include-notes"
                            name="include_notes"
                            value="1"
                            checked
                        >


                        <span>
                            <i class="fa-solid fa-note-sticky"></i>
                            Notes
                        </span>

                    </label>


                    <label
                        id="share-transcript-option"
                        class="meeting-share-option"
                    >

                        <input
                            type="checkbox"
                            id="share-include-transcript"
                            name="include_transcript"
                            value="1"
                            checked
                        >


                        <span>
                            <i class="fa-solid fa-file-lines"></i>
                            Transcript
                        </span>

                    </label>


                    <label
                        id="share-summary-option"
                        class="meeting-share-option"
                    >

                        <input
                            type="checkbox"
                            id="share-include-summary"
                            name="include_summary"
                            value="1"
                            checked
                        >


                        <span>
                            <i class="fa-solid fa-wand-magic-sparkles"></i>
                            AI Summary
                        </span>

                    </label>

                </div>

            </div>


            <div class="mt-5">

                <label
                    for="meeting-share-message"
                    class="meeting-label"
                >
                    Message to Attendees
                </label>


                <textarea
                    id="meeting-share-message"
                    name="message"
                    rows="5"
                    class="pm-input mt-1 w-full"
                    placeholder="Optional message..."
                ></textarea>

            </div>


            <div class="meeting-share-tip">

                <i class="fa-solid fa-shield-halved mt-0.5"></i>

                <p>
                    Review the transcript and AI summary before sharing.
                    Only the sections selected above will be included in the email.
                </p>

            </div>

        </div>


        {{-- Always-visible Footer --}}
        <footer class="meeting-share-footer">

            <button
                type="button"
                data-close-meeting-share
                class="apple-btn rounded-xl px-4 py-2.5 text-sm font-bold"
            >
                Cancel
            </button>


            <button
                type="submit"
                id="meeting-share-submit"
                class="btn-primary rounded-xl px-5 py-2.5 text-sm font-bold text-white"
            >
                <i class="fa-solid fa-paper-plane mr-1"></i>
                Send Email
            </button>

        </footer>

    </form>

</dialog>


{{-- =============================================================
     EMAIL NOTES MODAL
============================================================== --}}
<dialog
    id="email-notes-dialog"
    class="meeting-simple-dialog"
>

    <form
        method="POST"
        action="{{ route('meetings.notes.email', $meeting) }}"
        class="meeting-simple-dialog-card"
    >
        @csrf


        <header class="meeting-dialog-header">

            <div>

                <h3 class="text-lg font-black text-slate-900">
                    Email Meeting Notes
                </h3>


                <p class="mt-1 text-xs text-slate-500">
                    Attendee addresses are filled automatically.
                </p>

            </div>


            <button
                type="button"
                data-close-email-notes
                class="meeting-dialog-close"
                aria-label="Close email notes dialog"
            >
                <i class="fa-solid fa-xmark"></i>
            </button>

        </header>


        <div class="meeting-dialog-body">

            <label
                for="email-notes-recipients"
                class="meeting-label"
            >
                Recipients
            </label>


            <textarea
                id="email-notes-recipients"
                name="emails"
                rows="3"
                required
                class="pm-input mt-1 w-full"
                placeholder="name@example.com, another@example.com"
            >{{ $attendeeEmailString }}</textarea>


            <p class="mt-1 text-[11px] text-slate-400">
                Add or remove recipients as needed.
            </p>

        </div>


        <footer class="meeting-dialog-footer">

            <button
                type="button"
                data-close-email-notes
                class="apple-btn rounded-xl px-4 py-2.5 text-sm font-bold"
            >
                Cancel
            </button>


            <button
                type="submit"
                class="btn-primary rounded-xl px-4 py-2.5 text-sm font-bold text-white"
            >
                <i class="fa-solid fa-paper-plane mr-1"></i>
                Send Notes
            </button>

        </footer>

    </form>

</dialog>


{{-- =============================================================
     RECORDING MODE MODAL (physical vs online)
============================================================== --}}
<dialog
    id="recording-mode-dialog"
    class="meeting-simple-dialog"
    aria-labelledby="recording-mode-title"
>

    <div class="meeting-simple-dialog-card">

        <header class="meeting-dialog-header">

            <div>
                <h3
                    id="recording-mode-title"
                    class="text-lg font-black text-slate-900"
                >
                    What kind of meeting is this?
                </h3>

                <p class="mt-1 text-xs text-slate-500">
                    This decides which audio is recorded.
                </p>
            </div>


            <button
                type="button"
                data-close-recording-mode
                class="meeting-dialog-close"
                aria-label="Close meeting type dialog"
            >
                <i class="fa-solid fa-xmark"></i>
            </button>

        </header>


        <div class="meeting-dialog-body">

            <div class="grid gap-3 sm:grid-cols-2">

                <button
                    type="button"
                    class="meeting-mode-option"
                    data-recording-mode="physical"
                >
                    <span class="meeting-audio-source-icon">
                        <i class="fa-solid fa-people-group"></i>
                    </span>

                    <span>
                        <span class="block text-sm font-black text-slate-900">
                            Physical meeting
                        </span>

                        <span class="mt-1 block text-xs leading-5 text-slate-500">
                            In-person. Records your microphone only.
                        </span>
                    </span>
                </button>


                <button
                    type="button"
                    class="meeting-mode-option"
                    data-recording-mode="online"
                >
                    <span class="meeting-audio-source-icon">
                        <i class="fa-solid fa-laptop"></i>
                    </span>

                    <span>
                        <span class="block text-sm font-black text-slate-900">
                            Online meeting
                        </span>

                        <span class="mt-1 block text-xs leading-5 text-slate-500">
                            Zoom, Meet, Teams… Records the meeting tab audio and your microphone.
                        </span>
                    </span>
                </button>

            </div>

        </div>


        <footer class="meeting-dialog-footer">

            <button
                type="button"
                data-close-recording-mode
                class="apple-btn rounded-xl px-4 py-2.5 text-sm font-bold"
            >
                Cancel
            </button>

        </footer>

    </div>

</dialog>


{{-- =============================================================
     DELETE RECORDING MODAL
============================================================== --}}
<dialog
    id="recording-delete-dialog"
    class="meeting-simple-dialog"
>

    <form
        id="recording-delete-form"
        method="POST"
        class="meeting-simple-dialog-card"
    >
        @csrf
        @method('DELETE')


        <header class="meeting-dialog-header">

            <div class="flex items-start gap-3">

                <div class="meeting-danger-icon">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                </div>


                <div>

                    <h3 class="text-lg font-black text-slate-900">
                        Delete Recording?
                    </h3>


                    <p class="mt-1 text-xs text-slate-500">
                        This action cannot be undone.
                    </p>

                </div>

            </div>


            <button
                type="button"
                data-close-recording-delete
                class="meeting-dialog-close"
                aria-label="Close delete dialog"
            >
                <i class="fa-solid fa-xmark"></i>
            </button>

        </header>


        <div class="meeting-dialog-body">

            <div class="rounded-xl border border-rose-100 bg-rose-50 p-4">

                <p
                    id="recording-delete-text"
                    class="text-sm text-rose-800"
                >
                    Delete this recording?
                </p>

            </div>

        </div>


        <footer class="meeting-dialog-footer">

            <button
                type="button"
                data-close-recording-delete
                class="apple-btn rounded-xl px-4 py-2.5 text-sm font-bold"
            >
                Cancel
            </button>


            <button
                type="submit"
                class="rounded-xl bg-rose-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-rose-700"
            >
                <i class="fa-solid fa-trash-can mr-1"></i>
                Delete
            </button>

        </footer>

    </form>

</dialog>


{{-- =============================================================
     AUDIO EDITOR MODAL (Cut/Trim like CapCut)
============================================================== --}}
<dialog
    id="audio-editor-dialog"
    class="meeting-audio-editor-dialog"
>

    <div class="meeting-audio-editor-form">
        {{-- Fixed Header --}}
        <header class="meeting-audio-editor-header">

            <div class="min-w-0">

                <h3 class="text-lg font-black text-slate-900">
                    <i class="fa-solid fa-waveform-lines mr-1 text-amber-600"></i>
                    Edit Audio
                </h3>


                <p class="mt-1 text-xs text-slate-500">
                    Select a portion of the audio to create a segment for transcription.
                </p>

            </div>


            <button
                type="button"
                data-close-audio-editor
                class="meeting-dialog-close shrink-0"
                aria-label="Close audio editor"
            >
                <i class="fa-solid fa-xmark"></i>
            </button>

        </header>


        {{-- ONLY THIS SECTION SCROLLS --}}
        <div class="meeting-audio-editor-body">

            <div
                id="audio-editor-validation"
                class="meeting-recording-message error hidden mb-4"
                role="alert"
            ></div>

            {{-- Waveform Visualization --}}
            <div class="meeting-waveform-container">
                <canvas
                    id="audio-waveform-canvas"
                    class="meeting-waveform-canvas"
                ></canvas>
                <div class="meeting-waveform-overlay">
                    <div
                        id="waveform-selection"
                        class="meeting-waveform-selection hidden"
                    ></div>
                    <div
                        id="waveform-playhead"
                        class="meeting-waveform-playhead hidden"
                    ></div>
                </div>
            </div>

            {{-- Time Controls --}}
            <div class="mt-4 grid gap-3 sm:grid-cols-3">

                <div>
                    <label class="meeting-label">Start Time</label>
                    <input
                        type="text"
                        id="segment-start-time"
                        class="pm-input mt-1 w-full text-center font-mono"
                        placeholder="00:00"
                        readonly
                    >
                </div>

                <div>
                    <label class="meeting-label">End Time</label>
                    <input
                        type="text"
                        id="segment-end-time"
                        class="pm-input mt-1 w-full text-center font-mono"
                        placeholder="00:00"
                        readonly
                    >
                </div>

                <div>
                    <label class="meeting-label">Duration</label>
                    <input
                        type="text"
                        id="segment-duration"
                        class="pm-input mt-1 w-full text-center font-mono"
                        placeholder="00:00"
                        readonly
                    >
                </div>

            </div>

            {{-- Manual Time Input --}}
            <div class="mt-4 grid gap-3 sm:grid-cols-2">
                <div>
                    <label for="segment-start-input" class="meeting-label">Set Start (min:sec)</label>
                    <input
                        type="text"
                        id="segment-start-input"
                        class="pm-input mt-1 w-full font-mono"
                        inputmode="text"
                        autocomplete="off"
                        pattern="^\s*(\d+:){0,2}\d+(\.\d+)?\s*$"
                        placeholder="e.g. 1:20"
                    >
                </div>
                <div>
                    <label for="segment-end-input" class="meeting-label">Set End (min:sec)</label>
                    <input
                        type="text"
                        id="segment-end-input"
                        class="pm-input mt-1 w-full font-mono"
                        inputmode="text"
                        autocomplete="off"
                        pattern="^\s*(\d+:){0,2}\d+(\.\d+)?\s*$"
                        placeholder="e.g. 2:45"
                    >
                </div>
            </div>

            {{-- Segment Metadata --}}
            <div class="mt-4 space-y-3">
                <div>
                    <label
                        for="segment-title"
                        class="meeting-label"
                    >
                        Segment Title (Optional)
                    </label>
                    <input
                        type="text"
                        id="segment-title"
                        class="pm-input mt-1 w-full"
                        placeholder="e.g., Key Discussion Point"
                        maxlength="255"
                    >
                </div>

                <div>
                    <label
                        for="segment-notes"
                        class="meeting-label"
                    >
                        Notes (Optional)
                    </label>
                    <textarea
                        id="segment-notes"
                        rows="3"
                        class="pm-input mt-1 w-full"
                        placeholder="Add context about this segment..."
                    ></textarea>
                </div>
            </div>

            {{-- Preview Audio --}}
            <div class="mt-4">
                <label class="meeting-label">Preview Selection</label>
                <audio
                    id="segment-preview-audio"
                    controls
                    preload="metadata"
                    class="w-full hidden"
                ></audio>
                <p class="mt-1 text-xs text-slate-500" id="preview-hint">Select a region on the waveform to preview.</p>
            </div>

        </div>


        {{-- Always-visible Footer --}}
        <footer class="meeting-audio-editor-footer">

            <button
                type="button"
                data-close-audio-editor
                class="apple-btn rounded-xl px-4 py-2.5 text-sm font-bold"
            >
                Cancel
            </button>


            <button
                type="button"
                id="create-segment-button"
                class="btn-primary rounded-xl px-5 py-2.5 text-sm font-bold text-white"
                disabled
            >
                <i class="fa-solid fa-scissors mr-1"></i>
                Create Segment
            </button>

        </footer>

    </div>

</dialog>
<style>

.meeting-tabs{
    display:flex;
    gap:.2rem;
    overflow-x:auto;
    border-bottom:1px solid #e2e8f0;
    padding:0 1rem;
}

.meeting-tab{
    position:relative;
    display:inline-flex;
    align-items:center;
    gap:.45rem;
    white-space:nowrap;
    padding:.9rem .8rem;
    border:0;
    background:transparent;
    font-size:.8rem;
    font-weight:800;
    color:#64748b;
}

.meeting-tab.is-active{
    color:#0f766e;
}

.meeting-tab.is-active::after{
    content:'';
    position:absolute;
    height:2px;
    left:.7rem;
    right:.7rem;
    bottom:0;
    background:#0d9488;
}

.meeting-panel[hidden]{
    display:none!important;
}


/* =============================================================
   Cards
============================================================= */

.meeting-work-card{
    min-width:0;
    padding:16px;
    border:1px solid #e2e8f0;
    border-radius:16px;
    background:#fff;
}

.meeting-label{
    display:block;
    font-size:.75rem;
    font-weight:800;
    color:#334155;
}


/* =============================================================
   Recorder
============================================================= */

.meeting-recording-badge{
    display:inline-flex;
    align-items:center;
    gap:7px;
    padding:6px 10px;
    border-radius:999px;
    background:#f1f5f9;
    color:#475569;
    font-size:.7rem;
    font-weight:900;
}

.meeting-recording-dot{
    width:8px;
    height:8px;
    border-radius:999px;
    background:#94a3b8;
}

.meeting-recording-badge.is-recording{
    background:#fff1f2;
    color:#be123c;
}

.meeting-recording-badge.is-recording .meeting-recording-dot{
    background:#e11d48;
    animation:meetingRecorderPulse 1s infinite;
}

.meeting-recording-badge.is-paused{
    background:#fffbeb;
    color:#92400e;
}

.meeting-recording-badge.is-paused .meeting-recording-dot{
    background:#f59e0b;
}

.meeting-audio-source{
    display:flex;
    align-items:center;
    gap:10px;
    padding:12px;
    border:1px solid #e2e8f0;
    border-radius:12px;
    background:#f8fafc;
}

.meeting-audio-source-icon{
    display:grid;
    place-items:center;
    width:36px;
    height:36px;
    flex:0 0 36px;
    border:1px solid #e2e8f0;
    border-radius:10px;
    background:#fff;
    color:#64748b;
}

.meeting-audio-source.is-active{
    border-color:#86efac;
    background:#f0fdf4;
}

.meeting-audio-source.is-active .meeting-audio-source-icon{
    border-color:#86efac;
    color:#047857;
}

.meeting-mode-option{
    display:flex;
    align-items:flex-start;
    gap:10px;
    width:100%;
    padding:14px;
    border:1px solid #e2e8f0;
    border-radius:12px;
    background:#f8fafc;
    text-align:left;
    cursor:pointer;
    transition:border-color .15s, background .15s;
}

.meeting-mode-option:hover,
.meeting-mode-option:focus-visible{
    border-color:#fda4af;
    background:#fff1f2;
    outline:none;
}

.meeting-mode-option:hover .meeting-audio-source-icon,
.meeting-mode-option:focus-visible .meeting-audio-source-icon{
    border-color:#fda4af;
    color:#e11d48;
}

.meeting-recording-help{
    display:flex;
    gap:9px;
    margin-top:14px;
    padding:12px 14px;
    border:1px solid #bae6fd;
    border-radius:12px;
    background:#f0f9ff;
    color:#075985;
    font-size:.75rem;
    line-height:1.5;
}

.meeting-consent{
    display:flex;
    align-items:flex-start;
    gap:9px;
    margin-top:14px;
    padding:12px 14px;
    border:1px solid #fde68a;
    border-radius:12px;
    background:#fffbeb;
    color:#92400e;
    font-size:.78rem;
    line-height:1.5;
}

.meeting-control{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:6px;
    min-height:40px;
    padding:9px 13px;
    border:0;
    border-radius:10px;
    font-size:.78rem;
    font-weight:800;
}

.meeting-control-start{
    background:#e11d48;
    color:#fff;
}

.meeting-control-pause{
    background:#fef3c7;
    color:#92400e;
}

.meeting-control-resume{
    background:#d1fae5;
    color:#065f46;
}

.meeting-control-stop{
    background:#0f172a;
    color:#fff;
}

.meeting-control:disabled{
    cursor:not-allowed;
    opacity:.55;
}

.meeting-timer{
    margin-left:auto;
    padding:8px 12px;
    border-radius:9px;
    background:#f1f5f9;
    color:#0f172a;
    font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;
    font-size:.88rem;
    font-weight:900;
}

.meeting-recording-message{
    margin-top:12px;
    padding:10px 12px;
    border-radius:10px;
    font-size:.75rem;
    font-weight:700;
}

.meeting-recording-message.success{
    border:1px solid #a7f3d0;
    background:#ecfdf5;
    color:#047857;
}

.meeting-recording-message.warning{
    border:1px solid #fde68a;
    background:#fffbeb;
    color:#92400e;
}

.meeting-recording-message.error{
    border:1px solid #fecdd3;
    background:#fff1f2;
    color:#be123c;
}

.meeting-recording-message.info{
    border:1px solid #bfdbfe;
    background:#eff6ff;
    color:#1d4ed8;
}

.meeting-recording-recovery{
    margin-top:12px;
    padding:10px 12px;
    border:1px solid #fde68a;
    border-radius:10px;
    background:#fffbeb;
    color:#92400e;
    font-size:.75rem;
}

.meeting-recording-recovery-title{
    font-weight:900;
    margin-bottom:6px;
}

.meeting-recording-recovery li{
    display:flex;
    flex-wrap:wrap;
    align-items:center;
    gap:6px;
    padding:6px 0;
    border-top:1px dashed #fde68a;
}

.meeting-recording-recovery li:first-child{
    border-top:0;
}

.meeting-recording-recovery-label{
    flex:1 1 180px;
    font-weight:700;
}

.meeting-recording-recovery button{
    padding:4px 10px;
    border:1px solid #f59e0b;
    border-radius:8px;
    background:#fff;
    color:#92400e;
    font-weight:800;
}

.meeting-recording-recovery button.is-primary{
    background:#f59e0b;
    color:#fff;
}

.meeting-recording-recovery button:disabled{
    opacity:.6;
    cursor:wait;
}

.meeting-status-pill{
    display:inline-flex;
    align-items:center;
    padding:3px 8px;
    border-radius:999px;
    background:#f1f5f9;
    color:#475569;
    font-size:.7rem;
    font-weight:800;
}

.meeting-language-select{
    width:auto;
    min-width:130px;
    min-height:36px!important;
    padding:.35rem .6rem!important;
    font-size:.72rem!important;
}


/* =============================================================
   Transcript / Summary
============================================================= */

.meeting-result-section{
    margin-top:16px;
    padding-top:14px;
    border-top:1px solid #e2e8f0;
}

.meeting-summary-box{
    min-width:0;
    padding:13px;
    border-radius:12px;
    background:#f8fafc;
}

.meeting-share-button{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:6px;
    min-height:35px;
    padding:8px 11px;
    border:0;
    border-radius:10px;
    background:#0f766e;
    color:#fff;
    font-size:.75rem;
    font-weight:800;
}

.meeting-share-button:hover{
    background:#115e59;
}

.meeting-delete-button{
    display:inline-flex;
    align-items:center;
    gap:6px;
    padding:7px 10px;
    border:1px solid #fecdd3;
    border-radius:10px;
    background:#fff1f2;
    color:#be123c;
    font-size:.72rem;
    font-weight:800;
}


/* =============================================================
   SHARE MODAL
   Fixed header + body scrolling + always-visible footer
============================================================= */

.meeting-share-dialog{
    width:min(94vw,820px);
    max-width:820px;

    height:min(88dvh,760px);
    max-height:88dvh;

    padding:0;
    border:0;
    border-radius:20px;
    background:transparent;

    overflow:hidden;
}

.meeting-share-dialog[open]{
    display:block;
}

.meeting-share-dialog::backdrop{
    background:rgba(15,23,42,.65);
    backdrop-filter:blur(3px);
}

.meeting-share-form{
    display:grid;

    grid-template-rows:
        auto
        minmax(0,1fr)
        auto;

    width:100%;
    height:100%;
    max-height:88dvh;

    overflow:hidden;

    border-radius:20px;
    background:#fff;

    box-shadow:
        0 28px 80px
        rgba(15,23,42,.35);
}


/*
 * Header never scrolls
 */
.meeting-share-header{
    display:flex;
    align-items:flex-start;
    justify-content:space-between;
    gap:1rem;

    min-height:0;
    flex-shrink:0;

    padding:18px 20px;

    border-bottom:1px solid #e2e8f0;

    background:#fff;
}


/*
 * IMPORTANT:
 * this is the ONLY scrolling area in the share modal.
 */
.meeting-share-body{
    min-height:0;
    overflow-y:auto;
    overflow-x:hidden;

    overscroll-behavior:contain;
    -webkit-overflow-scrolling:touch;

    padding:20px;

    background:#fff;

    scrollbar-width:thin;
    scrollbar-color:#94a3b8 transparent;
}

.meeting-share-body::-webkit-scrollbar{
    width:7px;
}

.meeting-share-body::-webkit-scrollbar-track{
    background:transparent;
}

.meeting-share-body::-webkit-scrollbar-thumb{
    border-radius:999px;
    background:#94a3b8;
}


/*
 * Footer remains visible at all times.
 */
.meeting-share-footer{
    display:flex;
    align-items:center;
    justify-content:flex-end;
    gap:10px;

    min-height:0;
    flex-shrink:0;

    padding:14px 20px;

    border-top:1px solid #e2e8f0;

    background:#fff;

    box-shadow:
        0 -8px 18px
        rgba(15,23,42,.04);
}

.meeting-share-option{
    display:flex;
    align-items:center;
    gap:8px;

    min-height:62px;

    padding:11px 12px;

    border:1px solid #e2e8f0;
    border-radius:12px;

    background:#f8fafc;

    cursor:pointer;
}

.meeting-share-option input{
    flex:0 0 auto;
}

.meeting-share-option span{
    display:flex;
    align-items:center;
    gap:7px;

    min-width:0;

    font-size:.75rem;
    font-weight:800;
    color:#475569;
}

.meeting-share-option.is-disabled{
    opacity:.45;
    cursor:not-allowed;
}

.meeting-share-tip{
    display:flex;
    gap:9px;

    margin-top:20px;
    margin-bottom:4px;

    padding:12px 14px;

    border:1px solid #e2e8f0;
    border-radius:12px;

    background:#f8fafc;

    color:#64748b;

    font-size:.73rem;
    line-height:1.5;
}

.meeting-share-dialog .pm-input{
    width:100%;
}

.meeting-share-dialog textarea{
    max-width:100%;
    resize:vertical;
}


/* =============================================================
   Small Generic Meeting Dialogs
============================================================= */

.meeting-simple-dialog{
    width:min(94vw,520px);
    max-width:520px;
    max-height:90dvh;

    padding:0;
    border:0;
    border-radius:18px;

    background:transparent;
}

.meeting-simple-dialog::backdrop{
    background:rgba(15,23,42,.62);
    backdrop-filter:blur(2px);
}

.meeting-simple-dialog-card{
    display:grid;
    grid-template-rows:auto minmax(0,1fr) auto;

    max-height:90dvh;

    overflow:hidden;

    border-radius:18px;
    background:#fff;

    box-shadow:
        0 24px 70px
        rgba(15,23,42,.3);
}

.meeting-dialog-header,
.meeting-dialog-footer{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:12px;

    flex-shrink:0;

    padding:16px 18px;

    background:#fff;
}

.meeting-dialog-header{
    border-bottom:1px solid #e2e8f0;
}

.meeting-dialog-footer{
    justify-content:flex-end;
    border-top:1px solid #e2e8f0;
}

.meeting-dialog-body{
    min-height:0;
    overflow-y:auto;
    padding:18px;
}

.meeting-dialog-close{
    display:grid;
    place-items:center;

    width:36px;
    height:36px;

    flex:0 0 36px;

    border:1px solid #e2e8f0;
    border-radius:10px;

    background:#fff;
    color:#475569;
}

.meeting-dialog-close:hover{
    background:#f8fafc;
}

.meeting-danger-icon{
    display:grid;
    place-items:center;

    width:40px;
    height:40px;

    flex:0 0 40px;

    border-radius:12px;

    background:#fff1f2;
    color:#e11d48;
}


/* =============================================================
   Animations
============================================================= */

@keyframes meetingRecorderPulse{
    0%,100%{
        opacity:1;
    }

    50%{
        opacity:.3;
    }
}


/* =============================================================
   Mobile
============================================================= */

@media(max-width:640px){

    .meeting-tabs{
        padding:0 .5rem;
    }

    .meeting-tab{
        padding:.8rem .65rem;
        font-size:.74rem;
    }

    .meeting-timer{
        width:100%;
        margin-left:0;
        text-align:center;
    }

    .meeting-control{
        flex:1 1 calc(50% - 5px);
    }


    /*
     * Give the modal a little more vertical space on phones,
     * while keeping the footer outside the scrolling body.
     */
    .meeting-share-dialog{
        width:96vw;
        height:92dvh;
        max-height:92dvh;
        border-radius:16px;
    }

    .meeting-share-form{
        max-height:92dvh;
        border-radius:16px;
    }

    .meeting-share-header{
        padding:14px 15px;
    }

    .meeting-share-body{
        padding:15px;
    }

    .meeting-share-footer{
        padding:
            12px
            15px
            max(
                12px,
                env(safe-area-inset-bottom)
            );
    }

    .meeting-share-footer button{
        flex:1;
    }

    .meeting-share-option{
        min-height:54px;
    }


    .meeting-simple-dialog{
        width:96vw;
    }

    .meeting-dialog-header,
    .meeting-dialog-footer{
        padding:14px;
    }

    .meeting-dialog-body{
        padding:14px;
    }

}

.meeting-edit-audio-button{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:6px;
    min-height:36px;
    padding:8px 12px;
    border:0;
    border-radius:10px;
    background:#fef3c7;
    color:#92400e;
    font-size:.75rem;
    font-weight:800;
}

.meeting-edit-audio-button:hover{
    background:#fde68a;
}

.meeting-segments-section{
    margin-top:16px;
    padding-top:14px;
    border-top:1px solid #e2e8f0;
}

.meeting-segments-list{
    display:grid;
    grid-template-columns:repeat(auto-fill, minmax(250px, 1fr));
    gap:12px;
}

.meeting-segment-item{
    display:flex;
    flex-direction:column;
    gap:8px;
    padding:12px;
    border:1px solid #e2e8f0;
    border-radius:10px;
    background:#f8fafc;
    min-height:120px;
}

.meeting-segment-item.playing{
    border-color:#f59e0b;
    background:#fffbeb;
}

.meeting-segment-info{
    flex:1;
    min-width:0;
}

.meeting-segment-title{
    display:flex;
    align-items:center;
    gap:6px;
    font-size:.75rem;
    font-weight:800;
    color:#1e293b;
}

.meeting-segment-times{
    display:flex;
    align-items:center;
    gap:4px;
    margin-top:2px;
    font-size:.65rem;
    color:#64748b;
    font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;
}

.meeting-segment-actions{
    display:flex;
    flex-wrap:wrap;
    gap:4px;
}

.meeting-segment-action{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:4px;
    min-height:30px;
    padding:4px 8px;
    border:1px solid #e2e8f0;
    border-radius:8px;
    background:#fff;
    color:#475569;
    font-size:.65rem;
    font-weight:700;
}

.meeting-segment-action:hover{
    background:#f1f5f9;
}

.meeting-segment-action.transcribe{
    border-color:#bfdbfe;
    color:#1d4ed8;
}

.meeting-segment-action.transcribe:hover{
    background:#eff6ff;
}

.meeting-segment-action.summarize{
    border-color:#ddd6fe;
    color:#7c3aed;
}

.meeting-segment-action.summarize:hover{
    background:#f5f3ff;
}

.meeting-segment-action.delete{
    border-color:#fecdd3;
    color:#be123c;
}

.meeting-segment-action.delete:hover{
    background:#fff1f2;
}

.meeting-segment-action.play{
    border-color:#a7f3d0;
    color:#047857;
}

.meeting-segment-action.play:hover{
    background:#ecfdf5;
}

/* =============================================================
   Audio Editor Dialog
============================================================= */

.meeting-audio-editor-dialog{
    width:min(96vw,1000px);
    max-width:1000px;
    max-height:90dvh;

    padding:0;
    border:0;
    border-radius:20px;

    background:transparent;
}

.meeting-audio-editor-dialog[open]{
    display:block;
}

.meeting-audio-editor-dialog::backdrop{
    background:rgba(15,23,42,.65);
    backdrop-filter:blur(3px);
}

.meeting-audio-editor-form{
    display:grid;

    grid-template-rows:
        auto
        minmax(0,1fr)
        auto;

    width:100%;
    height:100%;
    max-height:90dvh;

    overflow:hidden;

    border-radius:20px;
    background:#fff;

    box-shadow:
        0 28px 80px
        rgba(15,23,42,.35);
}

.meeting-audio-editor-header{
    display:flex;
    align-items:flex-start;
    justify-content:space-between;
    gap:1rem;

    min-height:0;
    flex-shrink:0;

    padding:18px 20px;

    border-bottom:1px solid #e2e8f0;

    background:#fff.
}

.meeting-audio-editor-body{
    min-height:0;
    overflow-y:auto;
    overflow-x:hidden;

    overscroll-behavior:contain;
    -webkit-overflow-scrolling:touch;

    padding:20px;

    background:#fff;

    scrollbar-width:thin;
    scrollbar-color:#94a3b8 transparent;
}

.meeting-audio-editor-body::-webkit-scrollbar{
    width:7px;
}

.meeting-audio-editor-body::-webkit-scrollbar-track{
    background:transparent;
}

.meeting-audio-editor-body::-webkit-scrollbar-thumb{
    border-radius:999px;
    background:#94a3b8.
}

.meeting-audio-editor-footer{
    display:flex;
    align-items:center;
    justify-content:flex-end;
    gap:10px;

    min-height:0;
    flex-shrink:0;

    padding:14px 20px;

    border-top:1px solid #e2e8f0;

    background:#fff;

    box-shadow:
        0 -8px 18px
        rgba(15,23,42,.04).
}

/* =============================================================
   Waveform
============================================================= */

.meeting-waveform-container{
    position:relative;
    width:100%;
    height:180px;
    border:1px solid #e2e8f0;
    border-radius:12px;
    background:#f8fafc;
    overflow:hidden;
}

.meeting-waveform-canvas{
    display:block;
    width:100%;
    height:100%;
    touch-action:none;
}

.meeting-waveform-overlay{
    position:absolute;
    inset:0;
    pointer-events:none;
}

.meeting-waveform-selection{
    position:absolute;
    top:0;
    bottom:0.
    background:rgba(249,115,22,.2);
    border-left:2px solid #f97316;
    border-right:2px solid #f97316.
    pointer-events:none.
}

.meeting-waveform-selection.active{
    pointer-events:auto.
}

.meeting-waveform-playhead{
    position:absolute;
    top:0;
    bottom:0.
    width:2px.
    background:#f97316.
    pointer-events:none.
    z-index:10.
}

.meeting-waveform-time-markers{
    display:flex.
    justify-content:space-between.
    padding:4px 8px.
    font-size:.6rem.
    color:#64748b.
    font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace.
}

@media(max-width:640px){

    .meeting-audio-editor-dialog{
        width:98vw.
        height:95dvh.
        max-height:95dvh.
        border-radius:16px.
    }

    .meeting-audio-editor-form{
        max-height:95dvh.
        border-radius:16px.
    }

    .meeting-audio-editor-header{
        padding:14px 15px.
    }

    .meeting-audio-editor-body{
        padding:15px.
    }

    .meeting-audio-editor-footer{
        padding:
            12px
            15px
            max(
                12px,
                env(safe-area-inset-bottom)
            ).
    }

    .meeting-audio-editor-footer button{
        flex:1.
    }

    .meeting-waveform-container{
        height:140px.
    }

    .meeting-segments-list{
        grid-template-columns:repeat(auto-fill, minmax(200px, 1fr));
    }
}

</style>


{{-- =============================================================
     JAVASCRIPT
============================================================== --}}
<script>
document.addEventListener(
    'DOMContentLoaded',
    function () {
        'use strict';


        /*
        |--------------------------------------------------------------------------
        | Helpers
        |--------------------------------------------------------------------------
        */

        function openDialog(
            dialog
        ) {
            if (!dialog) {
                return;
            }

            if (
                typeof dialog.showModal
                === 'function'
            ) {
                if (!dialog.open) {
                    dialog.showModal();
                }

                return;
            }

            dialog.setAttribute(
                'open',
                'open'
            );
        }


        function closeDialog(
            dialog
        ) {
            if (!dialog) {
                return;
            }

            if (
                typeof dialog.close
                === 'function'
                && dialog.open
            ) {
                dialog.close();

                return;
            }

            dialog.removeAttribute(
                'open'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Tabs
        |--------------------------------------------------------------------------
        */

        const tabs =
            Array.from(
                document.querySelectorAll(
                    '[data-meeting-tab]'
                )
            );

        const panels =
            Array.from(
                document.querySelectorAll(
                    '[data-meeting-panel]'
                )
            );


        window.activateMeetingTab =
            function (
                name
            ) {
                tabs.forEach(
                    function (tab) {
                        const active =
                            tab.dataset.meetingTab
                            === name;

                        tab.classList.toggle(
                            'is-active',
                            active
                        );

                        tab.setAttribute(
                            'aria-selected',
                            active
                                ? 'true'
                                : 'false'
                        );
                    }
                );


                panels.forEach(
                    function (panel) {
                        panel.hidden =
                            panel.dataset.meetingPanel
                            !== name;
                    }
                );


                try {
                    if (
                        name === 'notes'
                    ) {
                        history.replaceState(
                            null,
                            '',
                            location.pathname
                            + location.search
                        );
                    } else {
                        history.replaceState(
                            null,
                            '',
                            '#'
                            + name
                        );
                    }
                } catch (e) {
                    console.error('Failed to update URL for meeting tab:', e);
                }

                // Load segments when transcripts-summary tab is activated
                if (name === 'transcripts-summary') {
                    document.querySelectorAll('.meeting-segments-section').forEach(function(section) {
                        const recordingId = section.dataset.recordingId;
                        if (recordingId) {
                            refreshSegments(recordingId);
                        }
                    });
                }
            };


        tabs.forEach(
            function (tab) {
                tab.addEventListener(
                    'click',
                    function () {
                        window.activateMeetingTab(
                            tab.dataset.meetingTab
                        );
                    }
                );
            }
        );


        const initialHash =
            location.hash
                .replace(
                    '#',
                    ''
                );


        window.activateMeetingTab(
            [
                'record-meeting',
                'transcripts-summary'
            ].includes(
                initialHash
            )
                ? initialHash
                : 'notes'
        );

        // Safety net: if the initial activation could not trigger segment loading,
        // load any never-attempted sections while the transcripts-summary panel is visible.
        try {
            const transcriptsPanel = panels.find(function (p) {
                return p.dataset.meetingPanel === 'transcripts-summary';
            });

            if (transcriptsPanel && !transcriptsPanel.hidden) {
                document.querySelectorAll('.meeting-segments-section').forEach(function (section) {
                    const recordingId = section.dataset.recordingId;
                    const stateEl = recordingId
                        ? document.getElementById('segments-count-' + recordingId)
                        : null;

                    if (recordingId && stateEl && !stateEl.dataset.segmentsState) {
                        refreshSegments(recordingId);
                    }
                });
            }
        } catch (e) {
            console.error('Failed to run segments load safety net:', e);
        }


        /*
        |--------------------------------------------------------------------------
        | Shared click handling
        |--------------------------------------------------------------------------
        */

        document.addEventListener(
            'click',
            function (event) {

                /*
                 * Open share modal.
                 */
                const shareButton =
                    event.target.closest(
                        '[data-meeting-share]'
                    );


                if (shareButton) {
                    event.preventDefault();

                    const dialog =
                        document.getElementById(
                            'meeting-share-dialog'
                        );

                    const form =
                        document.getElementById(
                            'meeting-share-form'
                        );

                    const emails =
                        document.getElementById(
                            'meeting-share-emails'
                        );

                    const message =
                        document.getElementById(
                            'meeting-share-message'
                        );

                    const notes =
                        document.getElementById(
                            'share-include-notes'
                        );

                    const transcript =
                        document.getElementById(
                            'share-include-transcript'
                        );

                    const summary =
                        document.getElementById(
                            'share-include-summary'
                        );

                    const transcriptOption =
                        document.getElementById(
                            'share-transcript-option'
                        );

                    const summaryOption =
                        document.getElementById(
                            'share-summary-option'
                        );


                    if (
                        !dialog
                        || !form
                        || !emails
                    ) {
                        console.error(
                            'Meeting share modal elements were not found.'
                        );

                        return;
                    }


                    const action =
                        shareButton.dataset.action
                        || '';

                    const attendees =
                        shareButton.dataset.attendees
                        || '';

                    const hasTranscript =
                        shareButton
                            .dataset
                            .hasTranscript
                        === '1';

                    const hasSummary =
                        shareButton
                            .dataset
                            .hasSummary
                        === '1';


                    if (!action) {
                        console.error(
                            'Meeting share action URL is missing.'
                        );

                        return;
                    }


                    form.action =
                        action;


                    emails.value =
                        attendees;


                    if (message) {
                        message.value =
                            '';
                    }

                    const validation =
                        document.getElementById(
                            'meeting-share-validation'
                        );

                    if (validation) {
                        validation.textContent =
                            '';

                        validation.classList.add(
                            'hidden'
                        );
                    }


                    if (notes) {
                        notes.checked =
                            true;
                    }


                    if (transcript) {
                        transcript.disabled =
                            !hasTranscript;

                        transcript.checked =
                            hasTranscript;
                    }


                    transcriptOption
                        ?.classList
                        .toggle(
                            'is-disabled',
                            !hasTranscript
                        );


                    if (summary) {
                        summary.disabled =
                            !hasSummary;

                        summary.checked =
                            hasSummary;
                    }


                    summaryOption
                        ?.classList
                        .toggle(
                            'is-disabled',
                            !hasSummary
                        );


                    /*
                     * Critical scroll reset:
                     * always open the modal at the top of the body.
                     */
                    const shareBody =
                        dialog.querySelector(
                            '.meeting-share-body'
                        );

                    if (shareBody) {
                        shareBody.scrollTop =
                            0;
                    }


                    openDialog(
                        dialog
                    );


                    window.setTimeout(
                        function () {
                            emails.focus();

                            if (shareBody) {
                                shareBody.scrollTop =
                                    0;
                            }
                        },
                        30
                    );

                    return;
                }


                /*
                 * Close share modal.
                 */
                if (
                    event.target.closest(
                        '[data-close-meeting-share]'
                    )
                ) {
                    event.preventDefault();

                    closeDialog(
                        document.getElementById(
                            'meeting-share-dialog'
                        )
                    );

                    return;
                }


                /*
                 * Open delete modal.
                 */
                const deleteButton =
                    event.target.closest(
                        '[data-recording-delete]'
                    );


                if (deleteButton) {
                    event.preventDefault();

                    const dialog =
                        document.getElementById(
                            'recording-delete-dialog'
                        );

                    const form =
                        document.getElementById(
                            'recording-delete-form'
                        );

                    const text =
                        document.getElementById(
                            'recording-delete-text'
                        );


                    if (
                        !dialog
                        || !form
                    ) {
                        console.error(
                            'Recording delete modal elements were not found.'
                        );

                        return;
                    }


                    const action =
                        deleteButton.dataset.action
                        || '';

                    const label =
                        deleteButton.dataset.label
                        || 'this recording';


                    if (!action) {
                        console.error(
                            'Delete action URL is missing.'
                        );

                        return;
                    }


                    form.action =
                        action;


                    if (text) {
                        text.textContent =
                            'Delete '
                            + label
                            + '? The audio, transcript and AI summary will be permanently removed.';
                    }


                    openDialog(
                        dialog
                    );

                    return;
                }


                /*
                 * Close delete modal.
                 */
                if (
                    event.target.closest(
                        '[data-close-recording-delete]'
                    )
                ) {
                    event.preventDefault();

                    closeDialog(
                        document.getElementById(
                            'recording-delete-dialog'
                        )
                    );

                    return;
                }


                /*
                 * Open Email Notes.
                 */
                if (
                    event.target.closest(
                        '[data-open-email-notes]'
                    )
                ) {
                    event.preventDefault();

                    openDialog(
                        document.getElementById(
                            'email-notes-dialog'
                        )
                    );

                    return;
                }


                /*
                 * Close Email Notes.
                 */
                if (
                    event.target.closest(
                        '[data-close-email-notes]'
                    )
                ) {
                    event.preventDefault();

                    closeDialog(
                        document.getElementById(
                            'email-notes-dialog'
                        )
                    );

                    return;
                }


                /*
                 * Empty-recordings CTA.
                 */
                if (
                    event.target.closest(
                        '[data-go-to-recording]'
                    )
                ) {
                    event.preventDefault();

                    window.activateMeetingTab(
                        'record-meeting'
                    );
                }
            }
        );


        /*
        |--------------------------------------------------------------------------
        | Close dialogs when clicking backdrop
        |--------------------------------------------------------------------------
        */

        [
            'meeting-share-dialog',
            'recording-delete-dialog',
            'recording-mode-dialog',
            'email-notes-dialog'
        ].forEach(
            function (id) {

                const dialog =
                    document.getElementById(
                        id
                    );

                dialog?.addEventListener(
                    'click',
                    function (event) {
                        if (
                            event.target
                            === dialog
                        ) {
                            closeDialog(
                                dialog
                            );
                        }
                    }
                );
            }
        );


        /*
        |--------------------------------------------------------------------------
        | Share form submission
        |--------------------------------------------------------------------------
        */

        const shareForm =
            document.getElementById(
                'meeting-share-form'
            );


        shareForm?.addEventListener(
            'submit',
            function (event) {

                const notes =
                    document.getElementById(
                        'share-include-notes'
                    );

                const transcript =
                    document.getElementById(
                        'share-include-transcript'
                    );

                const summary =
                    document.getElementById(
                        'share-include-summary'
                    );


                const selected =
                    (
                        notes?.checked
                        || transcript?.checked
                        || summary?.checked
                    );


                if (!selected) {
                    event.preventDefault();

                    const validation =
                        document.getElementById(
                            'meeting-share-validation'
                        );

                    if (validation) {
                        validation.textContent =
                            'Select at least one item to share.';

                        validation.classList.remove(
                            'hidden'
                        );
                    }

                    const body =
                        document.querySelector(
                            '#meeting-share-dialog .meeting-share-body'
                        );


                    if (body) {
                        body.scrollTo({
                            top:0,
                            behavior:'smooth'
                        });
                    }
                }
            }
        );


        /*
        |--------------------------------------------------------------------------
        | Recorder
        |--------------------------------------------------------------------------
        */

        const startButton =
            document.getElementById(
                'start-recording'
            );

        const pauseButton =
            document.getElementById(
                'pause-recording'
            );

        const resumeButton =
            document.getElementById(
                'resume-recording'
            );

        const stopButton =
            document.getElementById(
                'stop-recording'
            );

        const consent =
            document.getElementById(
                'record-consent'
            );

        const recordingStatus =
            document.getElementById(
                'recording-status'
            );

        const recordingTimer =
            document.getElementById(
                'recording-timer'
            );

        const recordingBadge =
            document.getElementById(
                'recording-badge'
            );

        const recordingBadgeLabel =
            document.getElementById(
                'recording-badge-label'
            );

        const recordingMessage =
            document.getElementById(
                'recording-message'
            );

        const microphoneStatus =
            document.getElementById(
                'microphone-status'
            );

        const meetingAudioStatus =
            document.getElementById(
                'meeting-audio-status'
            );

        const microphoneCard =
            document.getElementById(
                'microphone-source-card'
            );

        const meetingAudioCard =
            document.getElementById(
                'meeting-audio-source-card'
            );


        let recorder =
            null;

        let displayStream =
            null;

        let microphoneStream =
            null;

        let mixedStream =
            null;

        let audioContext =
            null;

        let recorderChunks =
            [];

        let recordingId =
            null;

        let elapsedSeconds =
            0;

        let timerHandle =
            null;

        let recorderStopping =
            false;

        let recordingStartedAt =
            null;

        // Recordings whose upload failed while IndexedDB was unavailable;
        // kept in memory so the user can still retry or download them.
        const unsavedInMemory =
            new Map();


        /*
         * Long meetings are recorded in parts. Every PART_SECONDS of
         * recorded time the current part is closed, a new one starts
         * straight away on the same audio stream, and the finished part
         * is uploaded and transcribed in the background. Meetings shorter
         * than one part keep the single-upload flow.
         */
        const PART_SECONDS =
            Math.max(
                60,
                Number(@json(config('meeting_recordings.part_seconds', 1200))) || 1200
            );

        let recorderOptions =
            {};

        // { number, chunks, startElapsed, endElapsed, chunked, recorder, stopped }
        let currentPart =
            null;

        let rotatingPart =
            false;

        let partUploads =
            Promise.resolve();

        let partUploadsInFlight =
            0;

        // part number -> { part, blob, duration } for uploads still owed.
        const failedParts =
            new Map();


        /*
        |--------------------------------------------------------------------------
        | Local backup of recording chunks (IndexedDB)
        |--------------------------------------------------------------------------
        | Audio exists only in the browser until Stop uploads it, so a closed
        | tab, crash or failed upload used to lose the whole meeting. Every
        | chunk is mirrored to IndexedDB and removed only after a successful
        | upload; leftovers are offered for recovery on the next visit.
        */

        const recordingBackup = (function () {
            const DB_NAME = 'mdd-meeting-recording-backup';
            const MAX_AGE_MS = 30 * 24 * 60 * 60 * 1000;
            let dbPromise = null;
            let writeQueue = Promise.resolve();

            function open() {
                if (!window.indexedDB) {
                    return Promise.reject(new Error('IndexedDB is not available.'));
                }

                if (!dbPromise) {
                    dbPromise = new Promise(function (resolve, reject) {
                        const request = indexedDB.open(DB_NAME, 1);

                        request.onupgradeneeded = function () {
                            const db = request.result;

                            if (!db.objectStoreNames.contains('sessions')) {
                                db.createObjectStore('sessions', { keyPath: 'recordingId' });
                            }

                            if (!db.objectStoreNames.contains('chunks')) {
                                db.createObjectStore('chunks', { autoIncrement: true })
                                    .createIndex('recordingId', 'recordingId');
                            }
                        };

                        request.onsuccess = function () { resolve(request.result); };
                        request.onerror = function () { reject(request.error); };
                    });

                    dbPromise.catch(function () { dbPromise = null; });
                }

                return dbPromise;
            }

            function run(storeNames, mode, work) {
                return open().then(function (db) {
                    return new Promise(function (resolve, reject) {
                        const tx = db.transaction(storeNames, mode);
                        let result;

                        work(tx, function (value) { result = value; });

                        tx.oncomplete = function () { resolve(result); };
                        tx.onerror = function () { reject(tx.error); };
                        tx.onabort = function () { reject(tx.error); };
                    });
                });
            }

            // Writes are serialized so a delete never races ahead of a pending chunk.
            function enqueue(task) {
                const next = writeQueue.then(task, task);
                writeQueue = next.catch(function () {});
                return next;
            }

            function deleteNow(recordingId) {
                return run(['sessions', 'chunks'], 'readwrite', function (tx) {
                    tx.objectStore('sessions').delete(recordingId);

                    const cursorRequest = tx.objectStore('chunks')
                        .index('recordingId')
                        .openKeyCursor(IDBKeyRange.only(recordingId));

                    cursorRequest.onsuccess = function () {
                        const cursor = cursorRequest.result;

                        if (cursor) {
                            tx.objectStore('chunks').delete(cursor.primaryKey);
                            cursor.continue();
                        }
                    };
                });
            }

            return {
                addChunk: function (session, blob) {
                    return enqueue(function () {
                        return run(['sessions', 'chunks'], 'readwrite', function (tx) {
                            tx.objectStore('sessions').put(
                                Object.assign({}, session, { updatedAt: Date.now() })
                            );
                            tx.objectStore('chunks').add({
                                recordingId: session.recordingId,
                                blob: blob
                            });
                        });
                    });
                },

                list: function (meetingId, userId) {
                    return run(['sessions'], 'readonly', function (tx, done) {
                        const request = tx.objectStore('sessions').getAll();
                        request.onsuccess = function () {
                            done(request.result || []);
                        };
                    }).then(function (sessions) {
                        const now = Date.now();

                        sessions
                            .filter(function (s) { return now - (s.updatedAt || 0) > MAX_AGE_MS; })
                            .forEach(function (s) { enqueue(function () { return deleteNow(s.recordingId); }); });

                        return sessions.filter(function (s) {
                            return s.meetingId === meetingId
                                && s.userId === userId
                                && now - (s.updatedAt || 0) <= MAX_AGE_MS;
                        });
                    });
                },

                loadBlob: function (session) {
                    return run(['chunks'], 'readonly', function (tx, done) {
                        const request = tx.objectStore('chunks')
                            .index('recordingId')
                            .getAll(IDBKeyRange.only(session.recordingId));

                        request.onsuccess = function () {
                            done(request.result || []);
                        };
                    }).then(function (rows) {
                        return new Blob(
                            rows.map(function (row) { return row.blob; }),
                            { type: session.mimeType || 'audio/webm' }
                        );
                    });
                },

                remove: function (recordingId) {
                    return enqueue(function () { return deleteNow(recordingId); });
                }
            };
        })();

        const backupMeetingId = @json($meeting->id);
        const backupUserId = @json(auth()->id());

        let backupFailed = false;


        function backupSession() {
            return {
                recordingId: recordingId,
                meetingId: backupMeetingId,
                userId: backupUserId,
                mimeType: (recorder && recorder.mimeType) || 'audio/webm',
                startedAt: recordingStartedAt,
                elapsedSeconds: elapsedSeconds
            };
        }


        function recordingFileExtension(mimeType) {
            return String(mimeType || '').includes('ogg') ? 'ogg' : 'webm';
        }


        function downloadRecordingBlob(blob, startedAt) {
            const stamp = new Date(startedAt || Date.now())
                .toISOString()
                .slice(0, 16)
                .replace(/[:T]/g, '-');

            const link = document.createElement('a');
            link.href = URL.createObjectURL(blob);
            link.download = 'meeting-recording-' + stamp + '.' + recordingFileExtension(blob.type);
            document.body.appendChild(link);
            link.click();
            link.remove();

            window.setTimeout(function () { URL.revokeObjectURL(link.href); }, 60000);
        }


        async function getUnsavedRecordings() {
            let stored = [];

            try {
                stored = await recordingBackup.list(backupMeetingId, backupUserId);
            } catch (_) {
                stored = [];
            }

            const items = stored
                .filter(function (s) {
                    // Hide the recording that is still being captured.
                    return (s.serverRecordingId || s.recordingId) !== recordingId || !recorder;
                })
                .map(function (s) { return { session: s, blob: null }; });

            unsavedInMemory.forEach(function (entry, id) {
                if (!items.some(function (item) { return item.session.recordingId === id; })) {
                    items.push(entry);
                }
            });

            return items.sort(function (a, b) {
                return (b.session.startedAt || 0) - (a.session.startedAt || 0);
            });
        }


        async function renderRecoveryPanel() {
            const panel = document.getElementById('recording-recovery');
            const list = document.getElementById('recording-recovery-list');

            if (!panel || !list) {
                return;
            }

            const items = await getUnsavedRecordings();

            list.innerHTML = '';
            panel.classList.toggle('hidden', items.length === 0);

            items.forEach(function (item) {
                const session = item.session;
                const li = document.createElement('li');

                const label = document.createElement('span');
                label.className = 'meeting-recording-recovery-label';
                label.textContent =
                    (session.startedAt
                        ? new Date(session.startedAt).toLocaleString()
                        : 'Recording')
                    + (isPartSession(session) ? ' · part ' + session.partNumber : '')
                    + ' · ' + formatRecordingTime(session.elapsedSeconds || 0);

                const blobFor = function () {
                    return item.blob
                        ? Promise.resolve(item.blob)
                        : recordingBackup.loadBlob(session);
                };

                const makeButton = function (text, primary, onClick) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.textContent = text;
                    if (primary) {
                        button.classList.add('is-primary');
                    }
                    button.addEventListener('click', async function () {
                        li.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
                        try {
                            await onClick();
                        } finally {
                            li.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
                        }
                    });
                    return button;
                };

                const forget = async function () {
                    unsavedInMemory.delete(session.recordingId);
                    await recordingBackup.remove(session.recordingId).catch(function () {});
                };

                li.appendChild(label);

                li.appendChild(makeButton('Save to meeting', true, async function () {
                    try {
                        const blob = await blobFor();

                        if (!blob.size) {
                            throw new Error('This backup contains no audio.');
                        }

                        showRecordingMessage('Uploading recovered recording...', 'info');

                        if (isPartSession(session)) {
                            await uploadPart(session.serverRecordingId, session.partNumber, blob, session.elapsedSeconds);
                            await forget();

                            const finished = await finishParts(session.serverRecordingId);

                            if (!finished.ok) {
                                // Other parts of this meeting are still only in this browser.
                                showRecordingMessage(
                                    'Part ' + session.partNumber + ' saved. Save the other unsaved parts of this recording to finish it.',
                                    'info'
                                );
                                await renderRecoveryPanel();
                                return;
                            }
                        } else {
                            await saveRecording(blob, session.recordingId, session.elapsedSeconds);
                            await forget();
                        }

                        showRecordingMessage('Recovered recording saved successfully.', 'success');

                        window.location.hash = '#transcripts-summary';
                        window.location.reload();
                    } catch (error) {
                        showRecordingMessage(
                            (error.message || 'Could not save the recording.')
                            + ' Your audio is still kept in this browser - try again or download it.',
                            'error'
                        );
                    }
                }));

                li.appendChild(makeButton('Download', false, async function () {
                    try {
                        downloadRecordingBlob(await blobFor(), session.startedAt);
                    } catch (error) {
                        showRecordingMessage('Could not read the saved audio from this browser.', 'error');
                    }
                }));

                li.appendChild(makeButton('Discard', false, async function () {
                    if (!window.confirm('Permanently delete this unsaved recording from this browser? This cannot be undone.')) {
                        return;
                    }

                    await forget();
                    await renderRecoveryPanel();
                }));

                list.appendChild(li);
            });
        }


        function showRecordingMessage(
            text,
            type = 'info'
        ) {
            if (!recordingMessage) {
                return;
            }


            recordingMessage.textContent =
                text;


            recordingMessage.className =
                'meeting-recording-message '
                + type;
        }


        function clearRecordingMessage() {
            if (!recordingMessage) {
                return;
            }


            recordingMessage.textContent =
                '';


            recordingMessage.className =
                'hidden meeting-recording-message';
        }


        function setRecorderState(
            state
        ) {
            startButton
                ?.classList
                .toggle(
                    'hidden',
                    state !== 'idle'
                );


            pauseButton
                ?.classList
                .toggle(
                    'hidden',
                    state !== 'recording'
                );


            resumeButton
                ?.classList
                .toggle(
                    'hidden',
                    state !== 'paused'
                );


            stopButton
                ?.classList
                .toggle(
                    'hidden',
                    ![
                        'recording',
                        'paused',
                        'saving'
                    ].includes(state)
                );


            if (stopButton) {
                stopButton.disabled =
                    state === 'saving';
            }


            recordingBadge
                ?.classList
                .remove(
                    'is-recording',
                    'is-paused'
                );


            let text =
                'Not recording';


            if (
                state === 'recording'
            ) {
                text =
                    'Recording';

                recordingBadge
                    ?.classList
                    .add(
                        'is-recording'
                    );
            }


            if (
                state === 'paused'
            ) {
                text =
                    'Paused';

                recordingBadge
                    ?.classList
                    .add(
                        'is-paused'
                    );
            }


            if (
                state === 'saving'
            ) {
                text =
                    'Saving...';
            }


            if (recordingBadgeLabel) {
                recordingBadgeLabel.textContent =
                    text;
            }
        }


        function setAudioSourceState(
            microphoneActive,
            meetingActive
        ) {
            microphoneCard
                ?.classList
                .toggle(
                    'is-active',
                    microphoneActive
                );


            meetingAudioCard
                ?.classList
                .toggle(
                    'is-active',
                    meetingActive
                );


            if (microphoneStatus) {
                microphoneStatus.textContent =
                    microphoneActive
                        ? 'Captured'
                        : 'Waiting';
            }


            if (meetingAudioStatus) {
                meetingAudioStatus.textContent =
                    meetingActive
                        ? 'Captured'
                        : 'Waiting';
            }
        }


        function formatRecordingTime(
            seconds
        ) {
            const hours =
                Math.floor(
                    seconds / 3600
                );

            const minutes =
                Math.floor(
                    (
                        seconds
                        % 3600
                    ) / 60
                );

            const secs =
                seconds % 60;


            return [
                hours,
                minutes,
                secs
            ]
                .map(
                    value =>
                        String(value)
                            .padStart(
                                2,
                                '0'
                            )
                )
                .join(':');
        }


        function renderRecordingTimer() {
            if (recordingTimer) {
                recordingTimer.textContent =
                    formatRecordingTime(
                        elapsedSeconds
                    );
            }
        }


        function startRecordingTimer() {
            stopRecordingTimer();


            timerHandle =
                window.setInterval(
                    function () {
                        elapsedSeconds++;

                        renderRecordingTimer();

                        // Close the current part and upload it once it
                        // reaches the part length; recording carries on.
                        if (
                            currentPart
                            && elapsedSeconds - currentPart.startElapsed >= PART_SECONDS
                        ) {
                            rotatePart();
                        }
                    },
                    1000
                );
        }


        function stopRecordingTimer() {
            if (timerHandle) {
                window.clearInterval(
                    timerHandle
                );

                timerHandle =
                    null;
            }
        }


        function preferredMimeType() {
            const types = [
                'audio/webm;codecs=opus',
                'audio/webm',
                'video/webm;codecs=opus',
                'video/webm',
                'audio/ogg;codecs=opus'
            ];


            return types.find(
                function (type) {
                    return (
                        window.MediaRecorder
                        && MediaRecorder
                            .isTypeSupported(
                                type
                            )
                    );
                }
            ) || '';
        }


        async function releaseMedia() {
            stopRecordingTimer();


            [
                displayStream,
                microphoneStream,
                mixedStream
            ].forEach(
                function (stream) {
                    stream
                        ?.getTracks()
                        .forEach(
                            function (track) {
                                try {
                                    track.stop();
                                } catch (_) {
                                    //
                                }
                            }
                        );
                }
            );


            displayStream =
                null;

            microphoneStream =
                null;

            mixedStream =
                null;


            if (audioContext) {
                try {
                    await audioContext.close();
                } catch (_) {
                    //
                }
            }


            audioContext =
                null;


            setAudioSourceState(
                false,
                false
            );
        }


        async function createRecordingSession() {
            const response =
                await fetch(
                    @json(route('meetings.recordings.store', $meeting)),
                    {
                        method:
                            'POST',

                        credentials:
                            'same-origin',

                        headers: {
                            'X-CSRF-TOKEN':
                                @json(csrf_token()),

                            'Accept':
                                'application/json',

                            'Content-Type':
                                'application/json'
                        },

                        body:
                            JSON.stringify({
                                consent:1
                            })
                    }
                );


            const payload =
                await response
                    .json()
                    .catch(
                        function () {
                            return {};
                        }
                    );


            if (!response.ok) {
                throw new Error(
                    payload.message
                    || 'Could not start recording session.'
                );
            }


            const id =
                Number(
                    payload.recording_id
                    || payload.recording?.id
                    || 0
                );


            if (!id) {
                throw new Error(
                    'The server did not return a recording ID.'
                );
            }


            return id;
        }


        async function saveRecording(
            blob,
            targetRecordingId = recordingId,
            durationSeconds = elapsedSeconds
        ) {
            if (!targetRecordingId) {
                throw new Error(
                    'The recording session could not be identified.'
                );
            }


            const extension =
                recordingFileExtension(
                    blob.type
                );


            const formData =
                new FormData();


            formData.append(
                'recording',
                blob,
                'meeting-recording-'
                + Date.now()
                + '.'
                + extension
            );


            formData.append(
                'duration_seconds',
                String(
                    Math.max(
                        1,
                        Number(durationSeconds) || 0
                    )
                )
            );


            formData.append(
                'capture_type',
                'mixed'
            );


            formData.append(
                'meeting_audio_captured',
                '1'
            );


            formData.append(
                'microphone_audio_captured',
                '1'
            );


            const url =
                @json(
                    route(
                        'meeting-recordings.stop',
                        [
                            'recording' =>
                                '__ID__'
                        ]
                    )
                )
                .replace(
                    '__ID__',
                    String(targetRecordingId)
                );


            const response =
                await fetch(
                    url,
                    {
                        method:
                            'POST',

                        credentials:
                            'same-origin',

                        headers: {
                            'X-CSRF-TOKEN':
                                @json(csrf_token()),

                            'Accept':
                                'application/json'
                        },

                        body:
                            formData
                    }
                );


            const payload =
                await response
                    .json()
                    .catch(
                        function () {
                            return {};
                        }
                    );


            // A 202 "already being processed" reply has ok:false; treat it as
            // not-yet-saved so the local backup is kept for a later retry.
            if (
                !response.ok
                || payload.ok === false
            ) {
                throw new Error(
                    payload.message
                    || 'Could not save recording.'
                );
            }


            return payload;
        }


        /*
        |--------------------------------------------------------------------------
        | Recording parts
        |--------------------------------------------------------------------------
        */

        // A backup that must be saved through the parts endpoint rather than
        // the single-file stop endpoint.
        function isPartSession(session) {
            return Boolean(
                session
                && session.partNumber
                && session.serverRecordingId
                && (session.chunked || session.partNumber > 1)
            );
        }


        // Part 1 keeps the plain recording ID so a meeting that never
        // reaches a second part backs up exactly as before.
        function partBackupKey(part) {
            return part.number === 1
                ? recordingId
                : recordingId + ':' + part.number;
        }


        function partBackupSession(part) {
            const end =
                part.endElapsed === null
                    ? elapsedSeconds
                    : part.endElapsed;

            return Object.assign(backupSession(), {
                recordingId: partBackupKey(part),
                serverRecordingId: recordingId,
                partNumber: part.number,
                chunked: part.chunked,
                mimeType: (part.recorder && part.recorder.mimeType) || 'audio/webm',
                elapsedSeconds: Math.max(0, end - part.startElapsed)
            });
        }


        function partBlob(part) {
            return new Blob(
                part.chunks,
                { type: (part.recorder && part.recorder.mimeType) || 'audio/webm' }
            );
        }


        function waitFor(milliseconds) {
            return new Promise(function (resolve) {
                window.setTimeout(resolve, milliseconds);
            });
        }


        async function uploadPart(
            targetRecordingId,
            partNumber,
            blob,
            durationSeconds
        ) {
            const formData =
                new FormData();

            formData.append(
                'audio',
                blob,
                'meeting-recording-part-' + partNumber + '.' + recordingFileExtension(blob.type)
            );

            formData.append('part_number', String(partNumber));

            formData.append(
                'duration_seconds',
                String(Math.max(1, Math.round(Number(durationSeconds) || 0)))
            );

            const url =
                @json(route('meeting-recordings.parts.store', ['recording' => '__ID__']))
                    .replace('__ID__', String(targetRecordingId));

            const response =
                await fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'X-CSRF-TOKEN': @json(csrf_token()),
                        'Accept': 'application/json'
                    },
                    body: formData
                });

            const payload =
                await response.json().catch(function () { return {}; });

            if (!response.ok || payload.ok === false) {
                throw new Error(
                    payload.message
                    || 'Could not upload part ' + partNumber + ' of the recording.'
                );
            }

            return payload;
        }


        // Resolves { ok:false, missing } when other parts are still owed,
        // throws for any other failure.
        async function finishParts(
            targetRecordingId,
            partsCount = null
        ) {
            const url =
                @json(route('meeting-recordings.parts.finish', ['recording' => '__ID__']))
                    .replace('__ID__', String(targetRecordingId));

            const response =
                await fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'X-CSRF-TOKEN': @json(csrf_token()),
                        'Accept': 'application/json',
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify(
                        partsCount ? { parts_count: partsCount } : {}
                    )
                });

            const payload =
                await response.json().catch(function () { return {}; });

            if (response.status === 422 && Array.isArray(payload.missing_parts)) {
                return { ok: false, missing: payload.missing_parts, payload: payload };
            }

            if (!response.ok || payload.ok === false) {
                throw new Error(
                    payload.message
                    || 'Could not finish saving the recording.'
                );
            }

            return { ok: true, payload: payload };
        }


        async function uploadPartWithRetry(part, blob, durationSeconds) {
            const delays = [0, 5000, 15000];
            let lastError = null;

            for (const delay of delays) {
                if (delay) {
                    await waitFor(delay);
                }

                try {
                    await uploadPart(recordingId, part.number, blob, durationSeconds);
                    return true;
                } catch (error) {
                    lastError = error;
                }
            }

            console.warn('Recording part upload failed:', lastError);

            return false;
        }


        // Uploads run one at a time, in part order, behind the recording.
        function queuePartUpload(part, blob, durationSeconds) {
            partUploadsInFlight++;

            const job =
                partUploads.then(async function () {
                    const session = partBackupSession(part);
                    const uploaded = await uploadPartWithRetry(part, blob, durationSeconds);

                    if (uploaded) {
                        failedParts.delete(part.number);
                        unsavedInMemory.delete(session.recordingId);

                        await recordingBackup
                            .remove(session.recordingId)
                            .catch(function () {});

                        return;
                    }

                    failedParts.set(part.number, {
                        part: part,
                        blob: blob,
                        duration: durationSeconds
                    });

                    // Covers browsers where the IndexedDB backup is unavailable.
                    unsavedInMemory.set(session.recordingId, {
                        session: session,
                        blob: blob
                    });

                    if (recorder && recorder.state !== 'inactive') {
                        showRecordingMessage(
                            'Part ' + part.number + ' could not be uploaded yet. It is kept in this browser and will be retried when you stop.',
                            'warning'
                        );
                    }
                }).finally(function () {
                    partUploadsInFlight--;
                });

            partUploads =
                job.catch(function () {});

            return job;
        }


        function beginPart(number) {
            const rec =
                new MediaRecorder(
                    mixedStream,
                    recorderOptions
                );

            const part = {
                number: number,
                chunks: [],
                startElapsed: elapsedSeconds,
                endElapsed: null,
                chunked: number > 1,
                recorder: rec,
                stopped: null
            };

            part.stopped =
                new Promise(function (resolve) {
                    rec.addEventListener('stop', resolve, { once: true });
                });

            rec.addEventListener(
                'dataavailable',
                function (event) {
                    if (!event.data || event.data.size <= 0) {
                        return;
                    }

                    part.chunks.push(event.data);

                    recordingBackup
                        .addChunk(partBackupSession(part), event.data)
                        .catch(function (error) {
                            if (!backupFailed) {
                                backupFailed = true;
                                console.warn('Recording backup unavailable:', error);
                            }
                        });
                }
            );

            rec.start(1000);

            currentPart = part;
            recorder = rec;

            return part;
        }


        // Stops a part's recorder and resolves with its complete audio file.
        async function endPart(part) {
            if (part.endElapsed === null) {
                part.endElapsed = elapsedSeconds;
            }

            if (part.recorder.state !== 'inactive') {
                part.recorder.stop();
            }

            await part.stopped;

            return partBlob(part);
        }


        async function rotatePart() {
            if (
                rotatingPart
                || recorderStopping
                || !currentPart
                || currentPart.recorder.state !== 'recording'
            ) {
                return;
            }

            rotatingPart = true;

            try {
                const finished = currentPart;

                // Start the next part before stopping this one so no audio
                // falls between them.
                beginPart(finished.number + 1);
                finished.chunked = true;

                const blob = await endPart(finished);

                queuePartUpload(
                    finished,
                    blob,
                    finished.endElapsed - finished.startElapsed
                );

                if (recordingStatus) {
                    recordingStatus.textContent =
                        'Recording part ' + currentPart.number + '. Earlier parts are uploading and being transcribed in the background.';
                }
            } catch (error) {
                // The current part keeps recording; it is just longer.
                console.error('Could not start the next recording part:', error);
            } finally {
                rotatingPart = false;
            }
        }


        async function finishRecording() {
            if (recorderStopping || !currentPart) {
                return;
            }

            recorderStopping = true;

            stopRecordingTimer();
            setRecorderState('saving');

            if (recordingStatus) {
                recordingStatus.textContent = 'Saving recording...';
            }

            while (rotatingPart) {
                await waitFor(100);
            }

            const last = currentPart;
            const singleFile = last.number === 1 && !last.chunked;
            let blob = null;

            try {
                blob = await endPart(last);

                if (!last.chunks.length) {
                    throw new Error('No audio was captured in the last part of the recording.');
                }

                if (singleFile) {
                    // Short meeting: one upload, transcribed straight away.
                    const session = partBackupSession(last);

                    try {
                        await saveRecording(blob);
                    } catch (error) {
                        unsavedInMemory.set(session.recordingId, { session: session, blob: blob });
                        throw error;
                    }

                    await recordingBackup.remove(session.recordingId).catch(function () {});

                    showRecordingMessage('Meeting recording saved successfully.', 'success');
                } else {
                    last.chunked = true;

                    queuePartUpload(last, blob, last.endElapsed - last.startElapsed);
                    await partUploads;

                    // One more attempt for parts that failed during the meeting.
                    Array.from(failedParts.values()).forEach(function (entry) {
                        queuePartUpload(entry.part, entry.blob, entry.duration);
                    });
                    await partUploads;

                    if (failedParts.size) {
                        throw new Error(
                            failedParts.size === 1
                                ? '1 part of the recording could not be uploaded.'
                                : failedParts.size + ' parts of the recording could not be uploaded.'
                        );
                    }

                    if (recordingStatus) {
                        recordingStatus.textContent = 'Combining the recording...';
                    }

                    const finished = await finishParts(recordingId, last.number);

                    if (!finished.ok) {
                        throw new Error('Some parts of the recording did not reach the server.');
                    }

                    showRecordingMessage(
                        finished.payload.transcription_status === 'completed'
                            ? 'Meeting recording saved and transcribed.'
                            : 'Meeting recording saved. The last part is being transcribed and will appear shortly.',
                        'success'
                    );
                }

                await releaseMedia();

                // Audio is safely on the server; don't trigger the
                // unsaved-recording leave warning on reload.
                recorderStopping = false;

                window.location.href =
                    window.location.pathname
                    + window.location.search
                    + '#transcripts-summary';

                window.location.reload();
            } catch (error) {
                console.error(error);

                const kept =
                    (blob && blob.size) || failedParts.size;

                showRecordingMessage(
                    (error.message || 'Could not save recording.')
                    + (kept
                        ? ' Your audio is kept in this browser - use "Save to meeting" to retry or "Download" to keep a copy.'
                        : ''),
                    'error'
                );

                await releaseMedia();

                setRecorderState('idle');
            } finally {
                recorder = null;
                currentPart = null;
                failedParts.clear();
                recorderChunks = [];
                recorderStopping = false;

                renderRecoveryPanel();
            }
        }


        const recordingModeDialog =
            document.getElementById(
                'recording-mode-dialog'
            );


        /*
         * Start Recording click: check consent, then ask whether
         * this is a physical (in-person) or online meeting.
         */
        function promptRecordingMode() {
            clearRecordingMessage();


            if (
                !consent
                || !consent.checked
            ) {
                showRecordingMessage(
                    'Confirm recording consent before starting.',
                    'warning'
                );

                return;
            }


            if (
                !navigator.mediaDevices
                || !navigator.mediaDevices.getUserMedia
                || !window.MediaRecorder
            ) {
                showRecordingMessage(
                    'Your browser does not support meeting recording. Please use a recent version of Chrome or Edge.',
                    'error'
                );

                return;
            }


            if (!recordingModeDialog) {
                startMeetingRecording(
                    'physical'
                );

                return;
            }


            openDialog(
                recordingModeDialog
            );
        }


        document
            .querySelectorAll(
                '[data-recording-mode]'
            )
            .forEach(
                function (button) {
                    button.addEventListener(
                        'click',
                        function () {
                            closeDialog(
                                recordingModeDialog
                            );

                            startMeetingRecording(
                                button.dataset.recordingMode
                            );
                        }
                    );
                }
            );


        document
            .querySelectorAll(
                '[data-close-recording-mode]'
            )
            .forEach(
                function (button) {
                    button.addEventListener(
                        'click',
                        function () {
                            closeDialog(
                                recordingModeDialog
                            );
                        }
                    );
                }
            );


        async function startMeetingRecording(
            mode
        ) {
            clearRecordingMessage();


            const isOnline =
                mode === 'online';


            if (
                isOnline
                && !navigator.mediaDevices.getDisplayMedia
            ) {
                showRecordingMessage(
                    'This browser cannot capture meeting tab audio. Use a recent version of Chrome or Edge on a computer, or choose Physical meeting.',
                    'error'
                );

                return;
            }


            try {
                await releaseMedia();


                recorderChunks =
                    [];

                recordingId =
                    null;

                elapsedSeconds =
                    0;

                recorderStopping =
                    false;


                renderRecordingTimer();


                let meetingAudioTracks =
                    [];


                if (isOnline) {
                    if (recordingStatus) {
                        recordingStatus.textContent =
                            'Select the meeting browser tab and enable Share tab audio.';
                    }


                    // Online meetings: capture the meeting tab/system audio.
                    // Chrome requires video:true for tab audio; the video
                    // track is never recorded.
                    displayStream =
                        await navigator
                            .mediaDevices
                            .getDisplayMedia({
                                video:true,
                                audio:true
                            });


                    meetingAudioTracks =
                        displayStream
                            .getAudioTracks();


                    if (
                        !meetingAudioTracks.length
                    ) {
                        throw new Error(
                            'Meeting audio is not being captured. Select the meeting tab and enable Share tab audio.'
                        );
                    }
                }


                if (recordingStatus) {
                    recordingStatus.textContent =
                        'Allow microphone access to start recording.';
                }


                microphoneStream =
                    await navigator
                        .mediaDevices
                        .getUserMedia({
                            video:false,

                            audio:{
                                echoCancellation:true,
                                noiseSuppression:true,
                                autoGainControl:true
                            }
                        });


                if (
                    !microphoneStream
                        .getAudioTracks()
                        .length
                ) {
                    throw new Error(
                        'Microphone audio could not be captured.'
                    );
                }


                if (isOnline) {
                    // Mix meeting tab audio with the microphone.
                    const AudioContextClass =
                        window.AudioContext
                        || window.webkitAudioContext;


                    if (!AudioContextClass) {
                        throw new Error(
                            'Your browser does not support audio mixing.'
                        );
                    }


                    audioContext =
                        new AudioContextClass();


                    if (
                        audioContext.state
                        === 'suspended'
                    ) {
                        await audioContext.resume();
                    }


                    const destination =
                        audioContext
                            .createMediaStreamDestination();


                    audioContext
                        .createMediaStreamSource(
                            new MediaStream(
                                meetingAudioTracks
                            )
                        )
                        .connect(
                            destination
                        );


                    audioContext
                        .createMediaStreamSource(
                            microphoneStream
                        )
                        .connect(
                            destination
                        );


                    mixedStream =
                        new MediaStream(
                            destination.stream
                                .getAudioTracks()
                        );


                    if (
                        !mixedStream
                            .getAudioTracks()
                            .length
                    ) {
                        throw new Error(
                            'The meeting and microphone audio could not be combined.'
                        );
                    }
                } else {
                    // Physical meetings: the mic hears the room directly.
                    mixedStream =
                        microphoneStream;
                }


                recordingId =
                    await createRecordingSession();

                recordingStartedAt =
                    Date.now();

                backupFailed =
                    false;


                const mimeType =
                    preferredMimeType();


                const options = {
                    // Speech recordings do not need music-quality bitrates.
                    // 32 kbps keeps a 60-minute recording near 14 MB, reducing
                    // storage and upload time while preserving clear speech.
                    audioBitsPerSecond:
                        32000
                };


                if (mimeType) {
                    options.mimeType =
                        mimeType;
                }


                recorderOptions =
                    options;

                failedParts.clear();

                currentPart =
                    null;


                /*
                 * Stop/save if the microphone ends or the user
                 * stops sharing the meeting tab.
                 */
                [
                    ...(microphoneStream?.getTracks() || []),
                    ...(displayStream?.getTracks() || [])
                ]
                    .forEach(
                        function (track) {
                            track.addEventListener(
                                'ended',
                                function () {
                                    if (
                                        recorder
                                        && recorder.state
                                            !== 'inactive'
                                    ) {
                                        finishRecording();
                                    }
                                },
                                {
                                    once:true
                                }
                            );
                        }
                    );


                beginPart(
                    1
                );


                setAudioSourceState(
                    true,
                    isOnline
                );


                setRecorderState(
                    'recording'
                );


                startRecordingTimer();


                if (recordingStatus) {
                    recordingStatus.textContent =
                        isOnline
                            ? 'Recording online meeting audio and your microphone.'
                            : 'Recording physical meeting from your microphone.';
                }


                showRecordingMessage(
                    isOnline
                        ? 'Recording started. Meeting tab audio and your microphone are both being captured.'
                        : 'Recording started. Your microphone is capturing the physical meeting.',
                    'success'
                );

            } catch (error) {
                console.error(
                    error
                );


                await releaseMedia();


                recorder =
                    null;

                currentPart =
                    null;

                recorderChunks =
                    [];


                setRecorderState(
                    'idle'
                );


                let errorMessage =
                    error.message
                    || 'Could not start recording.';


                if (
                    error.name
                    === 'NotAllowedError'
                ) {
                    errorMessage =
                        isOnline
                            ? 'Permission was not granted. Allow microphone access, select the meeting tab and enable Share tab audio.'
                            : 'Permission was not granted. Allow microphone access to record this meeting.';
                }


                showRecordingMessage(
                    errorMessage,
                    'error'
                );


                if (recordingStatus) {
                    recordingStatus.textContent =
                        errorMessage;
                }
            }
        }


        startButton
            ?.addEventListener(
                'click',
                promptRecordingMode
            );


        pauseButton
            ?.addEventListener(
                'click',
                function () {
                    if (
                        !recorder
                        || recorder.state
                            !== 'recording'
                    ) {
                        return;
                    }


                    recorder.pause();


                    stopRecordingTimer();


                    setRecorderState(
                        'paused'
                    );


                    if (recordingStatus) {
                        recordingStatus.textContent =
                            'Recording paused.';
                    }
                }
            );


        resumeButton
            ?.addEventListener(
                'click',
                function () {
                    if (
                        !recorder
                        || recorder.state
                            !== 'paused'
                    ) {
                        return;
                    }


                    recorder.resume();


                    startRecordingTimer();


                    setRecorderState(
                        'recording'
                    );


                    if (recordingStatus) {
                        recordingStatus.textContent =
                            'Recording resumed.';
                    }
                }
            );


        stopButton
            ?.addEventListener(
                'click',
                function () {
                    if (
                        !recorder
                        || recorder.state
                            === 'inactive'
                    ) {
                        return;
                    }


                    finishRecording();
                }
            );


        /*
        |--------------------------------------------------------------------------
        | Page cleanup
        |--------------------------------------------------------------------------
        */

        window.addEventListener(
            'beforeunload',
            function (event) {
                // Warn before leaving while audio has not reached the server.
                if (
                    (recorder && recorder.state !== 'inactive')
                    || recorderStopping
                    || partUploadsInFlight > 0
                    || (backupFailed && unsavedInMemory.size)
                ) {
                    event.preventDefault();
                    event.returnValue = '';
                    return;
                }

                [
                    displayStream,
                    microphoneStream,
                    mixedStream
                ].forEach(
                    function (stream) {
                        stream
                            ?.getTracks()
                            .forEach(
                                function (track) {
                                    track.stop();
                                }
                            );
                    }
                );
            }
        );


        /*
        |--------------------------------------------------------------------------
        | Auto-hide success alerts
        |--------------------------------------------------------------------------
        */

        document
            .querySelectorAll(
                '[data-auto-dismiss]'
            )
            .forEach(
                function (alert) {
                    window.setTimeout(
                        function () {
                            alert.style.transition =
                                'opacity .3s ease';

                            alert.style.opacity =
                                '0';


                            window.setTimeout(
                                function () {
                                    alert.remove();
                                },
                                350
                            );
                        },
                        5000
                    );
                }
            );


        /*
        |--------------------------------------------------------------------------
        | Background transcription progress
        |--------------------------------------------------------------------------
        | Long recordings finish transcribing on the server after Stop; poll
        | and reload once the combined transcript (or an error) is ready.
        */

        document
            .querySelectorAll(
                '[data-transcription-poll]'
            )
            .forEach(
                function (banner) {
                    const url = banner.dataset.transcriptionPoll;
                    const text = banner.querySelector('[data-transcription-poll-text]');
                    let polls = 0;

                    const poll = async function () {
                        polls++;

                        try {
                            const response = await fetch(url, {
                                credentials: 'same-origin',
                                headers: { 'Accept': 'application/json' }
                            });

                            if (response.ok) {
                                const status = await response.json();

                                if (status.transcription_status !== 'processing') {
                                    window.location.hash = '#transcripts-summary';
                                    window.location.reload();
                                    return;
                                }

                                if (text && status.parts_total > 1) {
                                    text.textContent =
                                        'Transcribing this recording: '
                                        + status.parts_completed + ' of ' + status.parts_total
                                        + ' parts done. The transcript will appear here automatically.';
                                }
                            }
                        } catch (_) {
                            // Network blip; try again on the next tick.
                        }

                        // Every 10 s for the first 10 minutes, then every minute.
                        window.setTimeout(poll, polls < 60 ? 10000 : 60000);
                    };

                    window.setTimeout(poll, 5000);
                }
            );


        setRecorderState(
            'idle'
        );


        setAudioSourceState(
            false,
            false
        );


        renderRecordingTimer();


        renderRecoveryPanel();


        /*
        |--------------------------------------------------------------------------
        | Audio Editor (Cut/Trim like CapCut)
        |--------------------------------------------------------------------------
        */

        const audioEditorDialog =
            document.getElementById('audio-editor-dialog');
        const waveformCanvas =
            document.getElementById('audio-waveform-canvas');
        const waveformCtx = waveformCanvas
            ? waveformCanvas.getContext('2d')
            : null;
        const selectionOverlay =
            document.getElementById('waveform-selection');
        const playheadOverlay =
            document.getElementById('waveform-playhead');
        const segmentStartTimeEl =
            document.getElementById('segment-start-time');
        const segmentEndTimeEl =
            document.getElementById('segment-end-time');
        const segmentDurationEl =
            document.getElementById('segment-duration');
        const segmentStartInput =
            document.getElementById('segment-start-input');
        const segmentEndInput =
            document.getElementById('segment-end-input');
        const segmentTitleInput =
            document.getElementById('segment-title');
        const segmentNotesInput =
            document.getElementById('segment-notes');
        const previewAudio =
            document.getElementById('segment-preview-audio');
        const previewHint =
            document.getElementById('preview-hint');
        const createSegmentButton =
            document.getElementById('create-segment-button');
        const validationEl =
            document.getElementById('audio-editor-validation');

        let audioEditorState = {
            audioUrl: '',
            duration: 0,
            recordingId: null,
            audioBuffer: null,
            peaks: null,
            selectionStart: 0,
            selectionEnd: 0,
            isSelecting: false,
            isCreating: false,
            dragAnchor: 0,
            loadId: 0,
        };

        function formatTime(seconds) {
            const mins = Math.floor(seconds / 60);
            const secs = Math.floor(seconds % 60);
            return String(mins).padStart(2, '0') + ':' + String(secs).padStart(2, '0');
        }

        function showAudioEditorValidation(message, type = 'error') {
            if (!validationEl) return;
            validationEl.textContent = message;
            validationEl.className = 'meeting-recording-message ' + type;
            // The dialog body scrolls; bring the message next to the user's view.
            validationEl.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        }

        function clearAudioEditorValidation() {
            if (!validationEl) return;
            validationEl.textContent = '';
            validationEl.className = 'hidden meeting-recording-message';
        }

        // Decoding holds the whole recording in memory as raw samples (about
        // 700 MB per hour), which fails for long meetings; above this length
        // the editor works from dragging or typed times without a waveform.
        const MAX_WAVEFORM_SECONDS = 1800;
        const NO_WAVEFORM_LABEL = 'Drag here to select, or type the start and end times below';

        // Reads the audio length from the file's metadata without decoding it.
        function probeAudioDuration(audioUrl) {
            return new Promise(function (resolve) {
                const probe = new Audio();
                let timer = null;
                const done = function (value) {
                    window.clearTimeout(timer);
                    probe.removeAttribute('src');
                    resolve(value);
                };
                timer = window.setTimeout(function () { done(0); }, 15000);

                probe.preload = 'metadata';
                probe.addEventListener('loadedmetadata', function () {
                    done(Number.isFinite(probe.duration) && probe.duration > 0 ? probe.duration : 0);
                });
                probe.addEventListener('error', function () { done(0); });
                probe.src = audioUrl;
            });
        }

        async function loadAudioForEditor(recordingId, audioUrl, duration) {
            const loadId = (audioEditorState.loadId || 0) + 1;

            audioEditorState.loadId = loadId;
            audioEditorState.recordingId = recordingId;
            audioEditorState.audioUrl = audioUrl;
            audioEditorState.duration = duration > 0 ? duration : 0;
            audioEditorState.audioBuffer = null;
            audioEditorState.peaks = null;
            audioEditorState.selectionStart = 0;
            audioEditorState.selectionEnd = Math.min(30, audioEditorState.duration);
            audioEditorState.isSelecting = false;
            audioEditorState.isCreating = false;

            segmentStartInput.value = '';
            segmentEndInput.value = '';
            segmentTitleInput.value = '';
            segmentNotesInput.value = '';
            previewAudio.pause();
            previewAudio.removeAttribute('src');
            previewAudio.classList.add('hidden');
            previewHint.classList.remove('hidden');
            previewHint.textContent = 'Loading audio…';
            clearAudioEditorValidation();
            drawEmptyWaveform('Loading audio…');
            refreshSelection();

            const probed = await probeAudioDuration(audioUrl);
            if (loadId !== audioEditorState.loadId) return;

            if (probed > 0) {
                audioEditorState.duration = probed;
                audioEditorState.selectionEnd = Math.min(30, probed);
            }

            if (audioEditorState.duration > MAX_WAVEFORM_SECONDS) {
                drawEmptyWaveform(NO_WAVEFORM_LABEL);
                refreshSelection();
                return;
            }

            try {
                const response = await fetch(audioUrl, { credentials: 'same-origin' });
                if (!response.ok) throw new Error('HTTP ' + response.status);
                const arrayBuffer = await response.arrayBuffer();

                const AudioContextClass = window.AudioContext || window.webkitAudioContext;
                if (!audioEditorState.audioContext || audioEditorState.audioContext.state === 'closed') {
                    audioEditorState.audioContext = new AudioContextClass();
                }

                const buffer = await audioEditorState.audioContext.decodeAudioData(arrayBuffer);
                if (loadId !== audioEditorState.loadId) return;

                audioEditorState.audioBuffer = buffer;

                // Browser recordings often have no length in their metadata.
                if (!(probed > 0) && buffer.duration > 0) {
                    audioEditorState.duration = buffer.duration;
                    audioEditorState.selectionEnd = Math.min(30, buffer.duration);
                }

                audioEditorState.peaks = computePeaks(buffer, Math.round(waveformCanvas.getBoundingClientRect().width) || 800);
                drawWaveform();
            } catch (e) {
                console.error('Failed to load audio waveform:', e);
                if (loadId !== audioEditorState.loadId) return;

                // Selecting still works without the picture.
                drawEmptyWaveform(audioEditorState.duration > 0 ? NO_WAVEFORM_LABEL : 'Audio unavailable');
            }

            if (!(audioEditorState.duration > 0)) {
                previewHint.textContent = 'The audio could not be loaded.';
                showAudioEditorValidation('Could not read this recording\'s audio. Please reload the page and try again.');
            }

            refreshSelection();
        }

        function drawEmptyWaveform(label) {
            if (!waveformCanvas || !waveformCtx) return;

            const dpr = window.devicePixelRatio || 1;
            const rect = waveformCanvas.getBoundingClientRect();
            waveformCanvas.width = rect.width * dpr;
            waveformCanvas.height = rect.height * dpr;
            waveformCtx.setTransform(dpr, 0, 0, dpr, 0, 0);

            waveformCtx.fillStyle = '#e2e8f0';
            waveformCtx.fillRect(0, 0, rect.width, rect.height);
            waveformCtx.fillStyle = '#64748b';
            waveformCtx.font = '13px system-ui, sans-serif';
            waveformCtx.textAlign = 'center';
            waveformCtx.textBaseline = 'middle';
            waveformCtx.fillText(label, rect.width / 2, rect.height / 2);
        }

        function refreshSelection() {
            drawSelection();
            drawPlayhead();
            updateSelectionDisplay();
            updateCreateButton();
            schedulePreviewUpdate();
        }

        // The button follows the selection alone, not whether the waveform
        // or preview could be built.
        function updateCreateButton() {
            const length = audioEditorState.selectionEnd - audioEditorState.selectionStart;

            createSegmentButton.disabled = audioEditorState.isCreating
                || !(audioEditorState.duration > 0)
                || length < 1;
        }

        function computePeaks(audioBuffer, width) {
            const channelData = audioBuffer.getChannelData(0);
            const samplesPerPixel = Math.ceil(channelData.length / width);
            const peaks = [];

            for (let i = 0; i < width; i++) {
                const start = i * samplesPerPixel;
                const end = Math.min(start + samplesPerPixel, channelData.length);
                let min = 1.0;
                let max = -1.0;

                for (let j = start; j < end; j++) {
                    const value = channelData[j];
                    if (value < min) min = value;
                    if (value > max) max = value;
                }

                peaks.push({ min, max });
            }

            return peaks;
        }

        function drawWaveform() {
            if (!waveformCanvas || !waveformCtx || !audioEditorState.peaks) return;

            const dpr = window.devicePixelRatio || 1;
            const rect = waveformCanvas.getBoundingClientRect();
            waveformCanvas.width = rect.width * dpr;
            waveformCanvas.height = rect.height * dpr;
            waveformCtx.setTransform(dpr, 0, 0, dpr, 0, 0);

            const width = rect.width;
            const height = rect.height;
            const centerY = height / 2;
            const maxAmplitude = centerY - 4;

            waveformCtx.clearRect(0, 0, width, height);

            waveformCtx.fillStyle = '#e2e8f0';
            waveformCtx.fillRect(0, 0, width, height);

            waveformCtx.strokeStyle = '#94a3b8';
            waveformCtx.lineWidth = 1;
            waveformCtx.beginPath();
            waveformCtx.moveTo(0, centerY);
            waveformCtx.lineTo(width, centerY);
            waveformCtx.stroke();

            const peaks = audioEditorState.peaks;
            const step = width / peaks.length;

            waveformCtx.strokeStyle = '#0f766e';
            waveformCtx.lineWidth = 1.5;

            waveformCtx.beginPath();
            for (let i = 0; i < peaks.length; i++) {
                const x = i * step;
                const peak = peaks[i];
                const y1 = centerY - peak.max * maxAmplitude;
                const y2 = centerY - peak.min * maxAmplitude;

                waveformCtx.moveTo(x, y1);
                waveformCtx.lineTo(x, y2);
            }
            waveformCtx.stroke();

            drawSelection();
            drawPlayhead();
        }

        function drawSelection() {
            if (!selectionOverlay || audioEditorState.duration === 0) return;

            const rect = waveformCanvas.getBoundingClientRect();
            const startX = (audioEditorState.selectionStart / audioEditorState.duration) * rect.width;
            const endX = (audioEditorState.selectionEnd / audioEditorState.duration) * rect.width;

            selectionOverlay.style.left = startX + 'px';
            selectionOverlay.style.width = Math.max(0, endX - startX) + 'px';
            selectionOverlay.classList.remove('hidden');
        }

        function drawPlayhead() {
            if (!playheadOverlay || !(audioEditorState.duration > 0)) return;

            const rect = waveformCanvas.getBoundingClientRect();
            const time = previewAudio && !previewAudio.paused
                ? previewAudio.currentTime
                : audioEditorState.selectionStart;

            playheadOverlay.style.left = (time / audioEditorState.duration) * rect.width + 'px';
            playheadOverlay.classList.remove('hidden');
        }

        function updateSelectionDisplay() {
            if (segmentStartTimeEl) segmentStartTimeEl.value = formatTime(audioEditorState.selectionStart);
            if (segmentEndTimeEl) segmentEndTimeEl.value = formatTime(audioEditorState.selectionEnd);
            if (segmentDurationEl) segmentDurationEl.value = formatTime(audioEditorState.selectionEnd - audioEditorState.selectionStart);
        }

        let previewTimer = null;

        // Resetting the preview on every drag step would reload the audio
        // many times a second; wait until the selection settles.
        function schedulePreviewUpdate() {
            window.clearTimeout(previewTimer);
            previewTimer = window.setTimeout(updatePreviewAudio, 300);
        }

        // Plays the original file between the selected times (a media
        // fragment), so nothing has to be decoded or re-encoded here.
        function updatePreviewAudio() {
            if (!previewAudio) return;

            const start = audioEditorState.selectionStart;
            const end = audioEditorState.selectionEnd;

            if (!audioEditorState.audioUrl || !(audioEditorState.duration > 0) || end - start < 1) {
                previewAudio.pause();
                previewAudio.classList.add('hidden');
                previewHint.classList.remove('hidden');
                if (audioEditorState.duration > 0) {
                    previewHint.textContent = 'Select at least one second of audio to preview.';
                }
                return;
            }

            const src = audioEditorState.audioUrl.split('#')[0]
                + '#t=' + start.toFixed(2) + ',' + end.toFixed(2);

            if (previewAudio.getAttribute('src') !== src) {
                previewAudio.pause();
                previewAudio.src = src;
            }

            previewAudio.classList.remove('hidden');
            previewHint.classList.add('hidden');
        }

        function getClickPosition(event) {
            const rect = waveformCanvas.getBoundingClientRect();
            const clientX = event.touches ? event.touches[0].clientX : event.clientX;
            return (clientX - rect.left) / rect.width;
        }

        function handleWaveformPointerDown(event) {
            if (!(audioEditorState.duration > 0)) return;

            const pos = getClickPosition(event);
            const time = Math.max(0, Math.min(audioEditorState.duration, pos * audioEditorState.duration));

            audioEditorState.isSelecting = true;
            audioEditorState.dragAnchor = time;
            audioEditorState.selectionStart = time;
            audioEditorState.selectionEnd = time;

            document.addEventListener('mousemove', handleWaveformPointerMove);
            document.addEventListener('mouseup', handleWaveformPointerUp);
            document.addEventListener('touchmove', handleWaveformPointerMove, { passive: false });
            document.addEventListener('touchend', handleWaveformPointerUp);

            event.preventDefault();
        }

        function handleWaveformPointerMove(event) {
            if (!audioEditorState.isSelecting || !(audioEditorState.duration > 0)) return;

            const pos = getClickPosition(event);
            const time = Math.max(0, Math.min(audioEditorState.duration, pos * audioEditorState.duration));

            // Measure from where the drag began, so dragging back past it
            // keeps the right edges.
            audioEditorState.selectionStart = Math.min(audioEditorState.dragAnchor, time);
            audioEditorState.selectionEnd = Math.max(audioEditorState.dragAnchor, time);

            if (event.cancelable) event.preventDefault();
            refreshSelection();
        }

        function handleWaveformPointerUp() {
            audioEditorState.isSelecting = false;
            refreshSelection();
            document.removeEventListener('mousemove', handleWaveformPointerMove);
            document.removeEventListener('mouseup', handleWaveformPointerUp);
            document.removeEventListener('touchmove', handleWaveformPointerMove);
            document.removeEventListener('touchend', handleWaveformPointerUp);
        }

        // Accepts "80", "1:20", "1:20.5" or "1:02:30" (h:mm:ss); returns seconds or NaN.
        function parseTimeInput(raw) {
            const text = String(raw || '').trim();
            if (!/^(\d+:){0,2}\d+(\.\d+)?$/.test(text)) return NaN;

            const parts = text.split(':').map(Number);

            // Seconds (and minutes, when hours are given) must stay below 60.
            if (parts.length > 1 && parts[parts.length - 1] >= 60) return NaN;
            if (parts.length === 3 && parts[1] >= 60) return NaN;

            return parts.reduce(function (total, part) { return total * 60 + part; }, 0);
        }

        function applyTimeInput(input, isStart) {
            const raw = input.value.trim();
            if (raw === '') return;

            const value = parseTimeInput(raw);
            const duration = audioEditorState.duration;

            if (!(duration > 0)) {
                showAudioEditorValidation('The audio is still loading. Please wait a moment.', 'warning');
                return;
            }

            if (isNaN(value)) {
                showAudioEditorValidation('Enter a time like 1:20 (minutes:seconds).', 'warning');
                return;
            }

            const valid = isStart
                ? value >= 0 && value < duration
                : value > 0 && value <= duration;

            if (!valid) {
                showAudioEditorValidation(
                    'Time must be within the recording (0:00 - ' + formatTime(duration) + ').',
                    'warning'
                );
                return;
            }

            clearAudioEditorValidation();

            if (isStart) {
                audioEditorState.selectionStart = value;
                if (audioEditorState.selectionEnd <= audioEditorState.selectionStart) {
                    audioEditorState.selectionEnd = Math.min(duration, audioEditorState.selectionStart + 1);
                }
            } else {
                audioEditorState.selectionEnd = value;
                if (audioEditorState.selectionStart >= audioEditorState.selectionEnd) {
                    audioEditorState.selectionStart = Math.max(0, audioEditorState.selectionEnd - 1);
                }
            }

            input.value = formatTime(value);
            refreshSelection();
        }

        function handleStartInputChange() {
            applyTimeInput(segmentStartInput, true);
        }

        function handleEndInputChange() {
            applyTimeInput(segmentEndInput, false);
        }

        async function handleCreateSegment() {
            if (!audioEditorState.recordingId || audioEditorState.isCreating) return;

            const start = audioEditorState.selectionStart;
            const end = audioEditorState.selectionEnd;

            if (end - start < 1) {
                showAudioEditorValidation('Segment must be at least 1 second long.', 'warning');
                return;
            }

            if (start < 0 || end > audioEditorState.duration) {
                showAudioEditorValidation('Invalid selection range.', 'error');
                return;
            }

            audioEditorState.isCreating = true;
            updateCreateButton();
            createSegmentButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1"></i> Creating...';
            previewAudio.pause();

            try {
                const response = await fetch(
                    @json(route('meeting-recordings.segments.store', ['recording' => '__ID__'])).replace('__ID__', audioEditorState.recordingId),
                    {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'X-CSRF-TOKEN': @json(csrf_token()),
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                        },
                        body: JSON.stringify({
                            start_seconds: Math.floor(start),
                            end_seconds: Math.min(Math.ceil(end), Math.ceil(audioEditorState.duration)),
                            source_duration_seconds: Math.ceil(audioEditorState.duration),
                            title: segmentTitleInput.value.trim() || null,
                            notes: segmentNotesInput.value.trim() || null,
                        }),
                    }
                );

                const payload = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(payload.message || 'Failed to create segment.');
                }

                closeDialog(audioEditorDialog);

                // Show the new segment where the user can see it.
                await refreshSegments(audioEditorState.recordingId);
                const segmentsEl = document.getElementById('segments-list-' + audioEditorState.recordingId);
                if (segmentsEl) {
                    segmentsEl.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                }
            } catch (e) {
                console.error('Create segment failed:', e);
                showAudioEditorValidation(e.message || 'Failed to create segment. Please try again.', 'error');
            } finally {
                audioEditorState.isCreating = false;
                createSegmentButton.innerHTML = '<i class="fa-solid fa-scissors mr-1"></i> Create Segment';
                updateCreateButton();
            }
        }

        async function refreshSegments(recordingId) {
            const listEl = document.getElementById('segments-list-' + recordingId);
            const countEl = document.getElementById('segments-count-' + recordingId);
            let abortController, timeoutId;

            if (!listEl && !countEl) return;

            if (countEl) {
                countEl.dataset.segmentsState = 'loading';
                countEl.textContent = 'Loading…';
            }

            if (!listEl) {
                if (countEl) {
                    countEl.textContent = '';
                    countEl.dataset.segmentsState = 'error';
                }
                return;
            }

            try {
                abortController = new AbortController();
                timeoutId = setTimeout(function () { abortController.abort(); }, 15000);

                const response = await fetch(
                    @json(route('meeting-recordings.segments.index', ['recording' => '__ID__'])).replace('__ID__', recordingId),
                    {
                        credentials: 'same-origin',
                        headers: { 'Accept': 'application/json' },
                        signal: abortController.signal,
                    }
                );

                const payload = await response.json().catch(() => null);

                if (!response.ok || !payload || !payload.ok || !Array.isArray(payload.segments)) {
                    throw new Error((payload && payload.message) || 'Failed to load segments.');
                }

                listEl.innerHTML = '';

                if (countEl) {
                    countEl.textContent = payload.segments.length + ' segment' + (payload.segments.length !== 1 ? 's' : '');
                    countEl.dataset.segmentsState = 'loaded';
                }

                if (payload.segments.length === 0) {
                    listEl.innerHTML = '<p class="text-xs text-slate-500">No segments yet. Use Edit Audio (Cut/Trim) to cut one from this recording.</p>';
                    return;
                }

                    payload.segments.forEach(segment => {
                        const item = document.createElement('div');
                        item.className = 'meeting-segment-item';
                        item.dataset.segmentId = segment.id;

                        item.innerHTML = `
                            <div class="meeting-segment-info">
                                <div class="meeting-segment-title">
                                    <i class="fa-solid fa-waveform-lines text-amber-600"></i>
                                    ${segment.title ? escapeHtml(segment.title) : 'Segment #' + segment.id}
                                </div>
                                <div class="meeting-segment-times">
                                    ${segment.formatted_start} - ${segment.formatted_end} (${segment.formatted_duration})
                                </div>
                            </div>
                            <div class="meeting-segment-actions">
                                <button
                                    type="button"
                                    class="meeting-segment-action play"
                                    data-action="play"
                                    data-audio-url="${segment.audio_url}"
                                >
                                    <i class="fa-solid fa-play"></i> Play
                                </button>
                                <details class="pm-dt-menu shrink-0">
                                    <summary class="pm-dt-icon-btn" title="More actions" aria-label="Segment actions">
                                        <i class="fa-solid fa-ellipsis-vertical text-sm" aria-hidden="true"></i>
                                    </summary>
                                    <div class="pm-dt-menu-list">
                                        ${segment.transcription_status !== 'completed' ? `
                                            <form method="POST" action="${@json(route('meeting-recording-segments.transcribe', ['segment' => '__ID__'])).replace('__ID__', segment.id)}">
                                                @csrf
                                                <button type="submit" class="pm-dt-menu-item">
                                                    <i class="fa-solid fa-wand-magic-sparkles"></i> Transcribe
                                                </button>
                                            </form>
                                        ` : `
                                            <button
                                                type="button"
                                                class="pm-dt-menu-item"
                                                disabled
                                                title="Already transcribed"
                                            >
                                                <i class="fa-solid fa-check"></i> Transcribed
                                            </button>
                                        `}
                                        ${segment.transcript && segment.summary_status !== 'completed' ? `
                                            <form method="POST" action="${@json(route('meeting-recording-segments.summarize', ['segment' => '__ID__'])).replace('__ID__', segment.id)}">
                                                @csrf
                                                <button type="submit" class="pm-dt-menu-item">
                                                    <i class="fa-solid fa-wand-magic-sparkles"></i> Summarize
                                                </button>
                                            </form>
                                        ` : ''}
                                        <form method="POST" action="${@json(route('meeting-recording-segments.destroy', ['segment' => '__ID__'])).replace('__ID__', segment.id)}" onsubmit="return confirm('Delete this segment?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="pm-dt-menu-item is-danger">
                                                <i class="fa-solid fa-trash-can"></i> Delete
                                            </button>
                                        </form>
                                    </div>
                                </details>
                            </div>
                        `;

                        listEl.appendChild(item);
                    });

                    listEl.querySelectorAll('[data-action="play"]').forEach(btn => {
                        btn.addEventListener('click', function() {
                            playSegmentAudio(this.dataset.audioUrl, this.closest('.meeting-segment-item'));
                        });
                    });
            } catch (e) {
                console.error('Failed to load segments:', e);
                if (countEl) {
                    countEl.textContent = 'Could not load segments';
                    countEl.dataset.segmentsState = 'error';
                }
                listEl.innerHTML = '<p class="text-xs text-red-500">Could not load segments. Please refresh the page and try again.</p>';
            } finally {
                if (typeof timeoutId !== 'undefined' && timeoutId) clearTimeout(timeoutId);
                if (countEl && countEl.dataset.segmentsState === 'loading') {
                    countEl.textContent = 'Could not load segments';
                    countEl.dataset.segmentsState = 'error';
                }
            }
        }

        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }

        function playSegmentAudio(audioUrl, itemEl) {
            if (!audioUrl) return;

            document.querySelectorAll('.meeting-segment-item.playing').forEach(el => {
                el.classList.remove('playing');
                const audio = el.querySelector('audio');
                if (audio) audio.pause();
            });

            if (itemEl.classList.contains('playing')) {
                itemEl.classList.remove('playing');
                return;
            }

            let audioEl = itemEl.querySelector('audio');
            if (!audioEl) {
                audioEl = document.createElement('audio');
                audioEl.src = audioUrl;
                audioEl.preload = 'auto';
                itemEl.appendChild(audioEl);
            }

            audioEl.play().then(() => {
                itemEl.classList.add('playing');
            }).catch(e => {
                console.error('Play failed:', e);
            });

            audioEl.addEventListener('ended', () => {
                itemEl.classList.remove('playing');
            });
            audioEl.addEventListener('pause', () => {
                itemEl.classList.remove('playing');
            });
        }

        document.addEventListener('click', function(event) {
            const editButton = event.target.closest('.meeting-edit-audio-button');
            if (editButton) {
                event.preventDefault();
                const recordingId = editButton.dataset.recordingId;
                const audioUrl = editButton.dataset.audioUrl;
                const duration = parseInt(editButton.dataset.duration, 10);

                // Open first so the canvas has its size when the editor draws.
                openDialog(audioEditorDialog);
                loadAudioForEditor(recordingId, audioUrl, duration);
                return;
            }

            if (event.target.closest('[data-close-audio-editor]')) {
                event.preventDefault();
                closeDialog(audioEditorDialog);

                // Drop any load still in flight for this editor session.
                audioEditorState.loadId = (audioEditorState.loadId || 0) + 1;
                previewAudio.pause();
                return;
            }

            // closest(): a click on the scissors icon targets the <i>, not the button.
            if (
                createSegmentButton
                && event.target.closest('#create-segment-button') === createSegmentButton
                && !createSegmentButton.disabled
            ) {
                event.preventDefault();
                handleCreateSegment();
            }
        });

        if (waveformCanvas) {
            waveformCanvas.addEventListener('mousedown', handleWaveformPointerDown);
            waveformCanvas.addEventListener('touchstart', handleWaveformPointerDown, { passive: false });
        }

        if (segmentStartInput) {
            segmentStartInput.addEventListener('change', handleStartInputChange);
        }

        if (segmentEndInput) {
            segmentEndInput.addEventListener('change', handleEndInputChange);
        }

        if (previewAudio) {
            previewAudio.addEventListener('timeupdate', drawPlayhead);
            previewAudio.addEventListener('pause', drawPlayhead);
        }

        window.addEventListener('resize', () => {
            if (audioEditorState.peaks) {
                drawWaveform();
            } else if (audioEditorDialog && audioEditorDialog.open && audioEditorState.duration > 0) {
                drawEmptyWaveform(NO_WAVEFORM_LABEL);
                drawSelection();
            }
        });


        /*
        |--------------------------------------------------------------------------
        | Transcription Capacity Check (pre-check before submit)
        |--------------------------------------------------------------------------
        */

        document.querySelectorAll('.transcribe-form').forEach(function(form) {
            form.addEventListener('submit', async function(event) {
                const submitBtn = form.querySelector('.transcribe-submit-btn');
                const checkUrl = form.dataset.checkCapacityUrl;

                if (!checkUrl) return;

                event.preventDefault();

                submitBtn.disabled = true;
                submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1"></i> Checking...';

                try {
                    const response = await fetch(checkUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                        },
                        body: JSON.stringify({}),
                    });

                    const data = await response.json();

                    if (data.can_transcribe) {
                        submitBtn.disabled = true;
                        submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-1"></i> Transcribing...';
                        form.submit();
                    } else {
                        submitBtn.disabled = false;
                        submitBtn.innerHTML = '<i class="fa-solid fa-wand-magic-sparkles mr-1"></i> Transcribe & Summarise';

                        let title = 'Cannot Transcribe';
                        switch (data.reason) {
                            case 'quota_exceeded':
                                title = 'Quota Exceeded';
                                break;
                            case 'file_too_large':
                                title = 'File Too Large';
                                break;
                            case 'openai_not_configured':
                                title = 'Service Unavailable';
                                break;
                            case 'no_audio':
                                title = 'No Audio';
                                break;
                        }

                        showTranscriptionCapacityModal(title, data.message, data);
                    }
                } catch (e) {
                    console.error('Capacity check failed:', e);
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="fa-solid fa-wand-magic-sparkles mr-1"></i> Transcribe & Summarise';
                    alert('Failed to check transcription capacity. Please try again.');
                }
            });
        });

        function showTranscriptionCapacityModal(title, message, data) {
            const existingModal = document.getElementById('transcription-capacity-modal');
            if (existingModal) existingModal.remove();

            let detailsHtml = '';
            if (data.file_size_mb !== undefined) {
                detailsHtml += `<p class="text-sm text-slate-600">File size: ${data.file_size_mb} MB</p>`;
            }
            if (data.has_active_access !== undefined) {
                detailsHtml += `<p class="text-sm text-slate-600">Active subscription: ${data.has_active_access ? 'Yes' : 'No'}</p>`;
            }
            if (data.extra_minutes_remaining !== undefined) {
                detailsHtml += `<p class="text-sm text-slate-600">Extra minutes remaining: ${data.extra_minutes_remaining}</p>`;
            }

            const modalHtml = `
                <dialog id="transcription-capacity-modal" class="meeting-simple-dialog">
                    <div class="meeting-simple-dialog-card">
                        <header class="meeting-dialog-header">
                            <div>
                                <h3 class="text-lg font-black text-slate-900">${title}</h3>
                                <p class="mt-1 text-xs text-slate-500">${message}</p>
                            </div>
                            <button type="button" data-close-capacity-modal class="meeting-dialog-close" aria-label="Close">
                                <i class="fa-solid fa-xmark"></i>
                            </button>
                        </header>
                        <div class="meeting-dialog-body">
                            ${detailsHtml ? `<div class="mb-4 p-3 bg-slate-50 rounded-xl">${detailsHtml}</div>` : ''}
                            <div class="text-sm text-slate-600">
                                <p>To transcribe recordings, you need either:</p>
                                <ul class="list-disc pl-5 mt-2 space-y-1">
                                    <li>An active subscription</li>
                                    <li>Extra recording quota minutes (top-up)</li>
                                </ul>
                            </div>
                        </div>
                        <footer class="meeting-dialog-footer">
                            <button type="button" data-close-capacity-modal class="apple-btn rounded-xl px-4 py-2.5 text-sm font-bold">OK</button>
                            ${data.reason === 'quota_exceeded' || data.reason === 'file_too_large' ? `
                                <a href="{{ route('subscription.show') }}" class="btn-primary rounded-xl px-5 py-2.5 text-sm font-bold text-white">
                                    <i class="fa-solid fa-plus mr-1"></i> Get More Minutes
                                </a>
                            ` : ''}
                        </footer>
                    </div>
                </dialog>
            `;

            document.body.insertAdjacentHTML('beforeend', modalHtml);
            const modal = document.getElementById('transcription-capacity-modal');
            modal.showModal();

            modal.addEventListener('click', function(e) {
                if (e.target === modal || e.target.closest('[data-close-capacity-modal]')) {
                    modal.close();
                    modal.remove();
                }
            });
        }

    }
);
</script>

@endsection
