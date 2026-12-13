{{--
    Getting-started checklist.

    It walks a new user to the first few actions that make the
    diary useful every day. It hides itself once every step is done, or
    when the user dismisses it (remembered in this browser).
--}}
@php
    $gsUser = auth()->user();
    $gsCounts = app(\App\Services\UserUsageSummary::class)->countsFor($gsUser);
    $gsRoute = static fn (string $name, string $fallback) => Route::has($name) ? route($name) : route($fallback);

    $gsSteps = [
        [
            'done' => $gsUser->onboarding_completed_at !== null,
            'label' => 'Choose what you want help with',
            'hint' => 'We will put those areas first.',
            'url' => $gsRoute('onboarding.show', 'dashboard'),
            'icon' => 'fa-compass',
        ],
        [
            'done' => ($gsCounts['reminders'] ?? 0) > 0,
            'label' => 'Set your first reminder',
            'hint' => 'A bill, a call, a birthday.',
            'url' => $gsRoute('reminders.create', 'reminders.index'),
            'icon' => 'fa-bell',
        ],
        [
            'done' => ($gsCounts['daily_plan_items'] ?? 0) > 0,
            'label' => 'Plan your day',
            'hint' => 'Add your top three tasks.',
            'url' => $gsRoute('daily-planner.index', 'dashboard'),
            'icon' => 'fa-list-check',
        ],
        [
            'done' => ($gsCounts['notes'] ?? 0) > 0,
            'label' => 'Write a note',
            'hint' => 'An idea, a thought, a lesson.',
            'url' => $gsRoute('notes.create', 'notes.index'),
            'icon' => 'fa-pen',
        ],
        [
            'done' => ($gsCounts['expenses'] ?? 0) + ($gsCounts['incomes'] ?? 0) > 0,
            'label' => 'Log today\'s spending',
            'hint' => 'See where your money goes.',
            'url' => $gsRoute('expenses.create', 'expenses.index'),
            'icon' => 'fa-receipt',
        ],
    ];

    $gsDone = collect($gsSteps)->where('done', true)->count();
    $gsShowChecklist = $gsDone < count($gsSteps);
@endphp

<style>
    .gs-list{padding:16px 18px}
    .gs-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:10px}
    .gs-progress{height:6px;border-radius:999px;background:#eef2f7;overflow:hidden;margin-bottom:12px}
    .gs-progress span{display:block;height:100%;background:var(--td-brand)}
    .gs-steps{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:8px}
    .gs-step{display:flex;align-items:center;gap:10px;padding:10px 12px;border-radius:14px;border:1px solid var(--td-line);background:#fff;color:var(--td-ink)!important;text-decoration:none}
    .gs-step:hover{background:var(--td-soft)}
    .gs-step-ic{width:30px;height:30px;flex:none;border-radius:10px;display:inline-flex;align-items:center;justify-content:center;background:color-mix(in srgb,var(--td-brand) 12%,#fff);color:var(--td-brand);font-size:13px}
    .gs-step.is-done{opacity:.6}
    .gs-step.is-done .gs-step-ic{background:#dcfce7;color:#15803d}
    .gs-step-label{font-size:13px;font-weight:700;line-height:1.3}
    .gs-step.is-done .gs-step-label{text-decoration:line-through}
    .gs-step-hint{font-size:12px;color:var(--td-muted)}
    .gs-dismiss{border:0;background:none;color:var(--td-muted);font-size:12px;font-weight:700;cursor:pointer}
</style>

@if ($gsShowChecklist)
    <section class="td-section td-card gs-list" id="gs-checklist" data-testid="getting-started" hidden>
        <div class="gs-head">
            <h2 class="td-h2"><i class="fa-solid fa-flag-checkered"></i>Get started: {{ $gsDone }} of {{ count($gsSteps) }} done</h2>
            <button type="button" class="gs-dismiss" id="gs-dismiss">Hide</button>
        </div>
        <div class="gs-progress" aria-hidden="true"><span style="width: {{ (int) round($gsDone / count($gsSteps) * 100) }}%"></span></div>
        <div class="gs-steps">
            @foreach ($gsSteps as $step)
                <a href="{{ $step['url'] }}" class="gs-step {{ $step['done'] ? 'is-done' : '' }}">
                    <span class="gs-step-ic"><i class="fa-solid {{ $step['done'] ? 'fa-check' : $step['icon'] }}"></i></span>
                    <span class="min-w-0">
                        <span class="gs-step-label block">{{ $step['label'] }}</span>
                        <span class="gs-step-hint block">{{ $step['hint'] }}</span>
                    </span>
                </a>
            @endforeach
        </div>
    </section>
    <script>
        (function () {
            var key = 'md-getting-started-hidden-{{ $gsUser->id }}';
            var box = document.getElementById('gs-checklist');
            if (!box) return;
            try { if (localStorage.getItem(key) === '1') return; } catch (e) {}
            box.hidden = false;
            document.getElementById('gs-dismiss').addEventListener('click', function () {
                box.hidden = true;
                try { localStorage.setItem(key, '1'); } catch (e) {}
            });
        })();
    </script>
@endif
