{{--
    Expense form: pick a Budget item (shows its balance, fills the category and links
    the expense so the budget's spent/remaining updates) or "+ Add new
    item" (free-text fields as usual, optionally also added to that
    month's budget). Rendered by crud/_field.blade.php for type
    'budget-picker'; options come from ExpenseController::withBudgetOptions().
    Expects $field, $fieldId, $name, $old, $inputClasses, $selectPlaceholder.
--}}
@php
    $pmBudgetGroups = $field['groups'] ?? [];
    $pmBudgetOptionCount = collect($pmBudgetGroups)->sum(fn ($entries) => count($entries));
    $pmBudgetChoice = (string) ($old ?? '');
    // An expense being edited is already counted in its budget's spending.
    $pmCountedBudget = data_get($item, 'id') ? data_get($item, 'budget_id') : null;
@endphp
<div class="space-y-2" data-pm-budget-picker
     data-symbol="{{ $siteSettings->default_currency_symbol ?? 'UGX' }}"
     data-decimals="{{ $siteSettings->default_currency_decimals ?? 0 }}"
     data-counted-budget="{{ $pmCountedBudget }}"
     data-counted-amount="{{ $pmCountedBudget ? data_get($item, 'amount') : '' }}">
    @if ($pmBudgetOptionCount > 8)
        <input type="search" class="pm-input text-sm" placeholder="Search budget items" aria-label="Search budget items" autocomplete="off" data-pm-budget-search>
    @endif

    <select id="{{ $fieldId }}" name="{{ $name }}" class="{{ $inputClasses }}" data-pm-budget-select
            @if ($errors->has($name)) aria-invalid="true" aria-describedby="{{ $fieldId }}-error" @endif>
        <option value="">{{ $selectPlaceholder }}</option>
        @foreach ($pmBudgetGroups as $groupLabel => $entries)
            <optgroup label="{{ $groupLabel }}">
                @foreach ($entries as $entry)
                    <option value="{{ $entry['id'] }}"
                            data-goal="{{ $entry['goal_id'] ?? '' }}"
                            data-category="{{ $entry['category'] }}"
                            data-planned="{{ $entry['planned'] }}"
                            data-remaining="{{ $entry['remaining'] }}"
                            @selected($pmBudgetChoice === (string) $entry['id'])>{{ $entry['label'] }}</option>
                @endforeach
            </optgroup>
        @endforeach
        <option value="new" @selected($pmBudgetChoice === 'new')>+ Add new item</option>
    </select>

    <div class="hidden rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm" data-pm-budget-balance>
        <div class="flex flex-wrap items-baseline justify-between gap-x-3">
            <span class="text-slate-600">Budget balance</span>
            <strong class="text-slate-900" data-pm-balance-now></strong>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-x-3 text-xs text-slate-500">
            <span role="status" data-pm-balance-note></span>
            <button type="button" class="hidden font-semibold underline" data-pm-balance-use>Use full balance</button>
        </div>
    </div>

    <input type="hidden" name="goal_link_source" value="{{ old('goal_link_source') }}" data-pm-goal-source>
    <p class="hidden text-xs text-slate-500" role="status" data-pm-goal-hint></p>

    <label class="items-center gap-2 text-sm text-slate-700 {{ $pmBudgetChoice === 'new' ? 'flex' : 'hidden' }}" data-pm-budget-add-wrap>
        <input type="checkbox" name="add_to_budget" value="1" @checked(old('add_to_budget'))
               class="rounded border-slate-300 text-[var(--brand-1)] focus:ring-[var(--brand-2)]">
        <span>Also add to <span data-pm-budget-month>{{ $field['current_month_label'] ?? now()->format('F Y') }}</span> budget</span>
    </label>
</div>

@once
<script>
    (function () {
        'use strict';

        function pickerParts(root) {
            return {
                select: root.querySelector('[data-pm-budget-select]'),
                search: root.querySelector('[data-pm-budget-search]'),
                addWrap: root.querySelector('[data-pm-budget-add-wrap]'),
                form: root.closest('form')
            };
        }

        function syncAddToBudget(root) {
            var parts = pickerParts(root);
            if (!parts.select || !parts.addWrap) { return; }
            var isNew = parts.select.value === 'new';
            parts.addWrap.classList.toggle('hidden', !isNew);
            parts.addWrap.classList.toggle('flex', isNew);
            if (!isNew) {
                var box = parts.addWrap.querySelector('input[type="checkbox"]');
                if (box) { box.checked = false; }
            }
        }

        function syncMonthLabel(root) {
            var parts = pickerParts(root);
            var label = root.querySelector('[data-pm-budget-month]');
            var date = parts.form ? parts.form.querySelector('[name="spent_at"]') : null;
            if (!label || !date || !/^\d{4}-\d{2}-\d{2}$/.test(date.value)) { return; }
            label.textContent = new Date(date.value + 'T00:00:00').toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
        }

        function balanceOf(root) {
            var parts = pickerParts(root);
            var option = parts.select ? parts.select.options[parts.select.selectedIndex] : null;
            if (!option || option.dataset.remaining === undefined) { return null; }
            var balance = Number(option.dataset.remaining) || 0;
            if (option.value === root.dataset.countedBudget) { balance += Number(root.dataset.countedAmount) || 0; }
            return { now: balance, planned: Number(option.dataset.planned) || 0 };
        }

        // What is left of the chosen budget, and what this expense leaves.
        function syncBalance(root) {
            var box = root.querySelector('[data-pm-budget-balance]');
            if (!box) { return; }
            var balance = balanceOf(root);
            box.classList.toggle('hidden', !balance);
            if (!balance) { return; }

            var decimals = Number(root.dataset.decimals) || 0;
            var show = function (value) {
                return root.dataset.symbol + ' ' + Math.abs(value).toLocaleString('en', {
                    minimumFractionDigits: decimals, maximumFractionDigits: decimals
                }) + (value < 0 ? ' over' : '');
            };
            var form = pickerParts(root).form;
            var amount = form ? form.querySelector('[name="amount"]') : null;
            var entered = amount ? Number(amount.value) || 0 : 0;
            var left = balance.now - entered;

            var now = box.querySelector('[data-pm-balance-now]');
            now.textContent = show(balance.now);
            now.classList.toggle('text-rose-600', balance.now < 0);
            var note = box.querySelector('[data-pm-balance-note]');
            note.textContent = entered > 0
                ? 'After this expense: ' + show(left) + (left < 0 ? ' budget' : ' left')
                : 'of ' + show(balance.planned) + ' planned';
            note.classList.toggle('text-rose-600', entered > 0 && left < 0);

            var itemized = document.getElementById('pm-expense-itemize-toggle');
            box.querySelector('[data-pm-balance-use]').classList.toggle('hidden',
                !amount || balance.now <= 0 || entered === balance.now || !!(itemized && itemized.checked));
        }

        function applyChoice(root) {
            var parts = pickerParts(root);
            var option = parts.select ? parts.select.options[parts.select.selectedIndex] : null;
            var form = parts.form;
            if (!option || !form) { return; }

            var category = form.querySelector('[name="category"]');

            if (option.dataset.category !== undefined) {
                // A budget item names the expense; the user enters its amount.
                if (category) { category.value = option.dataset.category; category.dataset.pmFromBudget = '1'; }
            } else if (parts.select.value === 'new' && category) {
                if (category.dataset.pmFromBudget === '1') { category.value = ''; }
                delete category.dataset.pmFromBudget;
                category.focus();
            }

            syncAddToBudget(root);
            syncMonthLabel(root);
        }

        // The budget's goal follows the budget unless the user chose another
        // goal; then both are offered and the user's choice stays.
        function syncGoal(root, budgetChanged) {
            var parts = pickerParts(root);
            var goal = parts.form ? parts.form.querySelector('[name="personal_goal_id"]') : null;
            var source = root.querySelector('[data-pm-goal-source]');
            var hint = root.querySelector('[data-pm-goal-hint]');
            if (!goal || !source || !hint || !parts.select) { return; }

            var option = parts.select.options[parts.select.selectedIndex];
            var budgetGoal = (option && option.dataset.goal) || '';
            if (budgetChanged && (goal.value === '' || source.value === 'inherited')) {
                goal.value = budgetGoal;
            }
            source.value = goal.value === '' ? 'none' : (goal.value === budgetGoal ? 'inherited' : 'manual');

            hint.textContent = '';
            hint.classList.toggle('hidden', !budgetGoal);
            if (!budgetGoal) { return; }
            if (goal.value === budgetGoal) {
                hint.textContent = 'Linked through ' + (option.dataset.category || 'this budget') + '.';
                return;
            }
            hint.append(goal.value === ''
                ? 'This expense counts towards the budget but not its goal. '
                : 'This expense counts towards the budget, and towards the goal you chose instead of the budget\'s goal. ');
            var use = document.createElement('button');
            use.type = 'button';
            use.className = 'font-semibold underline';
            use.textContent = 'Use the budget\'s goal';
            use.addEventListener('click', function () { goal.value = budgetGoal; syncGoal(root, false); });
            hint.append(use);
        }

        function filterOptions(root) {
            var parts = pickerParts(root);
            if (!parts.search || !parts.select) { return; }
            var term = parts.search.value.trim().toLowerCase();
            parts.select.querySelectorAll('optgroup').forEach(function (group) {
                var visible = 0;
                group.querySelectorAll('option').forEach(function (option) {
                    var match = !term || option.textContent.toLowerCase().indexOf(term) !== -1;
                    option.hidden = !match;
                    option.disabled = !match;
                    if (match) { visible++; }
                });
                group.hidden = visible === 0;
            });
        }

        // Edit modal: keep a link to a budget item that is no longer listed.
        function ensureOption(select, value) {
            if (!value || select.value === String(value)) { return; }
            var keep = document.createElement('option');
            keep.value = String(value);
            keep.textContent = 'Current budget item';
            keep.dataset.pmTemporary = '1';
            select.insertBefore(keep, select.options[1] || null);
            select.value = String(value);
        }

        function init(root) {
            if (root.dataset.pmBudgetReady) { return; }
            root.dataset.pmBudgetReady = '1';
            var parts = pickerParts(root);
            if (!parts.select) { return; }

            parts.select.addEventListener('change', function () { applyChoice(root); syncGoal(root, true); syncBalance(root); });
            if (parts.search) {
                parts.search.addEventListener('input', function () { filterOptions(root); });
            }
            root.querySelector('[data-pm-balance-use]').addEventListener('click', function () {
                var amount = parts.form ? parts.form.querySelector('[name="amount"]') : null;
                var balance = balanceOf(root);
                if (!amount || !balance) { return; }
                amount.value = balance.now;
                amount.focus();
                syncBalance(root);
            });
            if (parts.form) {
                // Amount, line items and the itemize tick all change what is left.
                ['input', 'change', 'click'].forEach(function (type) {
                    parts.form.addEventListener(type, function () { syncBalance(root); });
                });
                var goal = parts.form.querySelector('[name="personal_goal_id"]');
                if (goal) { goal.addEventListener('change', function () { syncGoal(root, false); }); }
                parts.form.addEventListener('reset', function () {
                    window.setTimeout(function () {
                        parts.select.querySelectorAll('[data-pm-temporary]').forEach(function (o) { o.remove(); });
                        if (parts.search) { parts.search.value = ''; filterOptions(root); }
                        syncAddToBudget(root);
                        syncGoal(root, false);
                        syncBalance(root);
                    }, 0);
                });
                var date = parts.form.querySelector('[name="spent_at"]');
                if (date) { date.addEventListener('change', function () { syncMonthLabel(root); }); }
            }
            syncAddToBudget(root);
            syncMonthLabel(root);
            syncGoal(root, false);
            syncBalance(root);
        }

        function initAll() {
            document.querySelectorAll('[data-pm-budget-picker]').forEach(init);

            if (typeof window.openCrudEditModal === 'function' && !window.openCrudEditModal.pmBudgetWrapped) {
                var original = window.openCrudEditModal;
                var wrapped = function (actionUrl, values) {
                    original(actionUrl, values);
                    document.querySelectorAll('[data-pm-budget-picker]').forEach(function (root) {
                        var select = root.querySelector('[data-pm-budget-select]');
                        if (select && values && values.budget_id) { ensureOption(select, values.budget_id); }
                        syncAddToBudget(root);
                        syncMonthLabel(root);
                        syncGoal(root, false);
                        root.dataset.countedBudget = (values && values.budget_id) || '';
                        root.dataset.countedAmount = (values && values.amount) || '';
                        syncBalance(root);
                    });
                };
                wrapped.pmBudgetWrapped = true;
                window.openCrudEditModal = wrapped;
            }

            if (typeof window.openCrudCreateModal === 'function' && !window.openCrudCreateModal.pmBudgetWrapped) {
                var create = window.openCrudCreateModal;
                window.openCrudCreateModal = function () {
                    document.querySelectorAll('[data-pm-budget-picker]').forEach(function (root) {
                        root.dataset.countedBudget = '';
                        root.dataset.countedAmount = '';
                    });
                    return create.apply(this, arguments);
                };
                window.openCrudCreateModal.pmBudgetWrapped = true;
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initAll);
        } else {
            initAll();
        }
    })();
</script>
@endonce
