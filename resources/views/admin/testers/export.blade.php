@extends('layouts.app')

@section('title', 'Export testers')

@section('content')
<div class="apple-page space-y-5 max-w-3xl">
    <div>
        <a href="{{ route('admin.testers.index') }}" class="apple-link text-sm">App Testers</a>
        <h1 class="text-2xl font-bold text-slate-800 tracking-tight">Export testers</h1>
    </div>

    <div class="apple-surface p-5">
        <dl class="grid grid-cols-2 gap-3 text-sm">
            <dt class="text-slate-500">{{ $ids === null ? 'All testers' : 'Ticked testers' }}</dt><dd class="font-bold">{{ number_format($selected) }}</dd>
            <dt class="text-slate-500">Will be exported</dt><dd class="font-bold">{{ number_format($testers->count()) }}</dd>
            @foreach ($excluded as $reason => $count)
                <dt class="text-slate-500">Left out: {{ $reason }}</dt><dd class="font-bold">{{ number_format($count) }}</dd>
            @endforeach
        </dl>
    </div>

    @if ($usesGroup)
        <div class="apple-surface p-4 text-sm text-slate-700">Your testers get access through your Google Group, so you do not need to upload this file.</div>
    @elseif ($missing_from_list > 0)
        <div role="alert" class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
            <strong>{{ $missing_from_list }} {{ str('tester')->plural($missing_from_list) }} already on your Play Console list {{ $missing_from_list === 1 ? 'is' : 'are' }} not in this file.</strong>
            Uploading a CSV replaces everything on that list, so they would lose access to the test.
            @if ($ids !== null)
                <a href="{{ route('admin.testers.export') }}" class="underline font-semibold">Export all testers instead</a>.
            @endif
        </div>
    @endif

    <div class="apple-surface p-5 space-y-4">
        <div>
            <h2 class="text-sm font-bold text-slate-900">In Play Console</h2>
            <ol class="mt-2 list-decimal pl-5 space-y-1 text-sm text-slate-700">
                <li>Create a separate email list, for example "My Digital Diary - Existing Clients". Do not upload over your original tester list.</li>
                <li>Upload the CSV to that list and save.</li>
                <li>Attach the list to your existing closed testing track, keep the original list attached too, and save.</li>
                <li>Come back to App Testers and mark these people as on the Play list.</li>
            </ol>
        </div>
        @if ($testers->isNotEmpty())
            <div class="flex flex-wrap gap-2">
                @foreach (['google_play' => 'Download Google Play CSV', 'internal' => 'Download internal report'] as $format => $label)
                    <form method="POST" action="{{ route('admin.testers.download') }}">
                        @csrf
                        <input type="hidden" name="format" value="{{ $format }}">
                        @foreach ($ids ?? [] as $id)
                            <input type="hidden" name="ids[]" value="{{ $id }}">
                        @endforeach
                        <button type="submit" class="apple-btn {{ $format === 'google_play' ? 'apple-btn-primary' : '' }}" @disabled($format === 'google_play' && $testers->count() > $limit)>{{ $label }}</button>
                    </form>
                @endforeach
            </div>
            @if ($testers->count() > $limit)
                <p class="text-sm text-rose-600">Google Play allows {{ number_format($limit) }} addresses per list. Go back and tick fewer testers.</p>
            @endif
            <details class="text-sm">
                <summary class="cursor-pointer font-semibold text-slate-600">Preview the Google Play file</summary>
                <pre class="mt-2 rounded-lg bg-slate-50 p-3 text-xs overflow-auto" style="max-height:240px">{{ $testers->take(100)->pluck('google_email')->implode("\n") }}</pre>
            </details>
        @else
            <p class="text-sm text-slate-600">There is nobody to export yet.</p>
        @endif
    </div>
</div>
@endsection
