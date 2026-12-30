@props(['rows', 'options'])
{{-- Status pills that filter rows already on the page: every [data-status]
     row inside #{{ $rows }}. Hidden rows are unticked, so a bulk action never
     touches a row you cannot see. --}}
<div class="pm-tab-links flex flex-wrap gap-2 p-3" role="group" aria-label="Filter by status" data-status-filter="{{ $rows }}">
    @foreach (['' => 'All'] + $options as $value => $label)
        <button type="button" data-value="{{ $value }}" aria-pressed="{{ $value === '' ? 'true' : 'false' }}"
                class="px-3 py-1.5 rounded-full border border-slate-300 bg-white text-slate-600 text-sm font-medium transition-colors aria-pressed:border-[var(--brand-1)] aria-pressed:bg-[var(--brand-1)] aria-pressed:text-white">{{ $label }} <span data-count></span></button>
    @endforeach
</div>
<p class="hidden px-4 py-6 text-center text-sm text-slate-500" data-status-empty="{{ $rows }}">Nothing matches this filter.</p>
@once
    <script>
        window.pmRefreshStatusFilter = function (id) {
            var bar = document.querySelector('[data-status-filter="' + id + '"]');
            var rows = Array.from(document.querySelectorAll('#' + id + ' [data-status]'));
            var wanted = bar.querySelector('[aria-pressed="true"]').dataset.value;
            var shown = 0;
            rows.forEach(function (row) {
                var show = !wanted || row.dataset.status === wanted;
                row.style.display = show ? '' : 'none';
                if (show) { shown++; return; }
                row.querySelectorAll('input[name="ids[]"]:checked').forEach(function (box) {
                    box.checked = false;
                    box.dispatchEvent(new Event('change', { bubbles: true }));
                });
            });
            bar.querySelectorAll('[data-value]').forEach(function (pill) {
                pill.querySelector('[data-count]').textContent = rows.filter(function (row) {
                    return !pill.dataset.value || row.dataset.status === pill.dataset.value;
                }).length;
            });
            document.querySelector('[data-status-empty="' + id + '"]').classList.toggle('hidden', shown > 0);
        };
        document.addEventListener('click', function (event) {
            var pill = event.target.closest('[data-status-filter] [data-value]');
            if (!pill) { return; }
            var bar = pill.closest('[data-status-filter]');
            bar.querySelectorAll('[data-value]').forEach(function (other) {
                other.setAttribute('aria-pressed', other === pill ? 'true' : 'false');
            });
            window.pmRefreshStatusFilter(bar.dataset.statusFilter);
        });
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('[data-status-filter]').forEach(function (bar) {
                window.pmRefreshStatusFilter(bar.dataset.statusFilter);
            });
        });
    </script>
@endonce
