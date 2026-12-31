@extends('layouts.app')

@section('title', 'App Testers')

@section('content')
<div class="apple-page space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-slate-800 tracking-tight">App Testers</h1>
            <p class="mt-1 text-sm text-slate-500">People who agreed to join the Google Play closed test. Play Console is the only place that shows who has actually opted in.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('admin.testers.settings') }}" class="apple-btn"><i class="fa-solid fa-gear" aria-hidden="true"></i> Testing settings</a>
            <a href="{{ route('admin.testers.export') }}" class="apple-btn {{ $groupUrl ? '' : 'apple-btn-primary' }}"><i class="fa-solid fa-file-export" aria-hidden="true"></i> Export all</a>
        </div>
    </div>

    @if ($groupUrl)
        <div class="apple-surface p-4 flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-slate-700"><strong>Testers join through your Google Group.</strong> There is no CSV to upload, and the joining steps are emailed to each person when they agree. The group's member list shows who has joined it.</p>
            <div class="flex flex-wrap gap-2">
                <a href="{{ $groupUrl }}" target="_blank" rel="noopener" class="apple-btn">Open the group</a>
                <a href="{{ route('admin.campaigns.create', ['type' => 'test_invite']) }}" class="apple-btn apple-btn-primary">Email the joining steps</a>
            </div>
        </div>
    @endif

    @if ($stepProblems)
        <div role="alert" class="apple-surface p-4 text-sm text-rose-700">
            <strong>Joining steps are not being emailed.</strong> {{ implode(' ', $stepProblems) }}
            <a href="{{ route('admin.testers.settings') }}" class="apple-link">Open Testing settings</a>
        </div>
    @endif
    @if ($needAccess)
        <div role="status" class="apple-surface p-4 text-sm text-slate-700">
            <strong>{{ $needAccess }} {{ str('person')->plural($needAccess) }} agreed and {{ $needAccess === 1 ? 'is' : 'are' }} waiting for you.</strong>
            Export them, add the file to your tester list in Play Console, then tick them and choose <em>Mark ticked as on Play list</em>. The joining steps are then emailed automatically.
        </div>
    @endif

    <div class="grid grid-cols-2 lg:grid-cols-6 gap-3">
        @foreach ($stats as $label => $value)
            <div class="apple-surface p-4">
                <p class="text-xs font-semibold text-slate-500">{{ $label }}</p>
                <p class="mt-1 text-2xl font-extrabold text-slate-900">{{ number_format($value) }}</p>
            </div>
        @endforeach
    </div>

    <form method="GET" action="{{ route('admin.testers.index') }}" class="apple-surface p-4 grid gap-3 sm:grid-cols-2">
        <input type="search" name="q" value="{{ $search }}" placeholder="Search name or email" aria-label="Search" class="pm-input text-sm">
        <select name="status" class="pm-input text-sm" aria-label="Status">
            <option value="">Choose a status (optional)</option>
            @foreach ($labels as $key => $label)
                <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
            @endforeach
        </select>
    </form>

    <form method="GET" action="{{ route('admin.testers.export') }}" class="apple-surface p-0 overflow-hidden" data-no-auto-filter>
        <div class="flex flex-wrap items-center gap-2 p-4 border-b border-slate-100">
            <button type="submit" class="apple-btn" data-needs-ticks disabled>Export ticked</button>
            @unless ($groupUrl)
                <button type="submit" class="apple-btn" data-needs-ticks disabled form="tester-listed-form">Mark ticked as on Play list</button>
            @endunless
        </div>
        <div class="overflow-x-auto pm-admin-table-scroll">
            <table class="apple-table min-w-full pm-admin-horizontal-table">
                <thead>
                    <tr>
                        <th><input type="checkbox" id="tester-all" aria-label="Tick everyone on this page" class="rounded border-slate-300"></th>
                        <th>User</th><th>Google account</th><th>Agreed</th><th>Status</th><th>Joining steps</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($testers as $tester)
                        <tr>
                            <td><input type="checkbox" name="ids[]" value="{{ $tester->id }}" class="tester-tick rounded border-slate-300" aria-label="Tick {{ $tester->user?->name }}"></td>
                            <td>
                                <a href="{{ route('admin.users.show', $tester->user_id) }}" class="font-semibold text-slate-800 hover:underline">{{ $tester->user?->name }}</a>
                                <div class="text-xs text-slate-500">{{ $tester->user?->email }}</div>
                            </td>
                            <td>{{ $tester->google_email }}</td>
                            <td class="whitespace-nowrap">{{ $tester->consent_at->format('j M Y') }}</td>
                            <td class="whitespace-nowrap">{{ $tester->statusLabel($labels) }}</td>
                            @php($step = $steps[$tester->user_id] ?? null)
                            <td class="whitespace-nowrap">
                                {{ $step === null ? 'Not emailed' : ($step->sent_at ? 'Emailed '.$step->sent_at->format('j M Y') : \App\Models\EmailCampaignRecipient::LABELS[$step->status]) }}
                                @if ($step?->reason && ! $step->sent_at)<div class="text-xs text-slate-500 whitespace-normal">{{ $step->reason }}</div>@endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-12 text-center text-slate-500">
                            No testers here yet. <a class="apple-link" href="{{ route('admin.campaigns.create', ['type' => 'recruitment']) }}">Ask your users to join</a>
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </form>
    <form method="POST" action="{{ route('admin.testers.mark-listed') }}" id="tester-listed-form"
          data-confirm="Only do this after the exported emails are saved on the tester list in Play Console, and that list is attached to the closed testing track." data-confirm-title="Mark as on the Play list?" data-confirm-text="They are on the list" data-confirm-danger="false">
        @csrf
    </form>
    <div>{{ $testers->links() }}</div>

    <div class="apple-surface p-5">
        <h2 class="text-sm font-bold text-slate-900">Opted-in totals from Play Console</h2>
        <p class="mt-1 text-sm text-slate-500">Copy the opted-in tester count from Play Console now and then, to follow progress towards production access.</p>
        <form method="POST" action="{{ route('admin.testers.snapshots.store') }}" class="mt-3 grid gap-3 sm:grid-cols-4">
            @csrf
            <input type="number" name="opted_in_count" min="0" required value="{{ old('opted_in_count') }}" placeholder="Testers opted in" aria-label="Testers opted in" class="pm-input text-sm">
            <input type="date" name="observed_on" required max="{{ today()->toDateString() }}" value="{{ old('observed_on', today()->toDateString()) }}" aria-label="Date seen" class="pm-input text-sm">
            <input type="text" name="note" maxlength="255" value="{{ old('note') }}" placeholder="Note (optional)" aria-label="Note" class="pm-input text-sm">
            <button type="submit" class="apple-btn apple-btn-primary">Record total</button>
        </form>
        @if ($snapshots->isNotEmpty())
            <table class="apple-table min-w-full mt-4">
                <thead><tr><th>Date seen</th><th>Opted in</th><th>Note</th><th>Recorded by</th></tr></thead>
                <tbody>
                    @foreach ($snapshots as $snapshot)
                        <tr>
                            <td>{{ $snapshot->observed_on->format('j M Y') }}</td><td>{{ $snapshot->opted_in_count }}</td>
                            <td>{{ $snapshot->note }}</td><td>{{ $snapshot->recorder?->name }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
<script>
    (function () {
        var ticks = Array.prototype.slice.call(document.querySelectorAll('.tester-tick'));
        var all = document.getElementById('tester-all');
        var listed = document.getElementById('tester-listed-form');
        function update() {
            var chosen = ticks.filter(function (t) { return t.checked; });
            document.querySelectorAll('[data-needs-ticks]').forEach(function (b) { b.disabled = !chosen.length; });
            all.checked = chosen.length > 0 && chosen.length === ticks.length;
            // Keep the second form in step with the ticked rows.
            listed.querySelectorAll('input[name="ids[]"]').forEach(function (i) { i.remove(); });
            chosen.forEach(function (t) {
                var input = document.createElement('input');
                input.type = 'hidden'; input.name = 'ids[]'; input.value = t.value;
                listed.appendChild(input);
            });
        }
        all.addEventListener('change', function () { ticks.forEach(function (t) { t.checked = all.checked; }); update(); });
        ticks.forEach(function (t) { t.addEventListener('change', update); });
        update();
    })();
</script>
@endsection
