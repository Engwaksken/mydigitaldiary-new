/*
 * Commas in money fields (1,500,000), also while typing.
 *
 * Add data-amount-input to a number input. Scripts keep using its .value as
 * before: they read and write the plain number (1500000), and forms send the
 * plain number too. Only what the person sees has commas. Without this
 * script the field is an ordinary number input.
 */
(function () {
    'use strict';

    var native = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');

    function plain(text) {
        return String(text).replace(/,/g, '');
    }

    // Only the digits and the first decimal point, with commas.
    function typed(text) {
        var kept = String(text).replace(/[^\d.]/g, '');
        var point = kept.indexOf('.');
        var whole = point < 0 ? kept : kept.slice(0, point);
        var rest = point < 0 ? '' : '.' + kept.slice(point + 1).replace(/\./g, '');
        return whole.replace(/^0+(?=\d)/, '').replace(/\B(?=(\d{3})+$)/g, ',') + rest;
    }

    // A saved value: 1500000.00 shows as 1,500,000. Anything that is not a
    // plain amount is left as it is, so the server can report it.
    function saved(value) {
        var text = value === null || value === undefined ? '' : plain(value).trim();
        return /^\d+(\.\d*)?$/.test(text) ? typed(text.replace(/\.0*$/, '')) : text;
    }

    function onInput(event) {
        var input = event.target;
        var text = native.get.call(input);
        var cursor = input.selectionStart === null ? text.length : input.selectionStart;
        // The cursor keeps the same digits on its right.
        var after = text.slice(cursor).replace(/[^\d.]/g, '').length;
        var next = typed(text);
        if (next === text) { return; }

        native.set.call(input, next);
        var offset = next.length;
        for (var seen = 0; seen < after && offset > 0; offset--) {
            if (next[offset - 1] !== ',') { seen++; }
        }
        if (document.activeElement === input) { input.setSelectionRange(offset, offset); }
    }

    function enhance(input) {
        if (input.pmAmountReady) { return; }
        input.pmAmountReady = true;

        var value = input.value;
        input.type = 'text';
        input.inputMode = 'decimal';
        input.autocomplete = 'off';

        Object.defineProperty(input, 'value', {
            configurable: true,
            get: function () { return plain(native.get.call(input)); },
            set: function (next) { native.set.call(input, saved(next)); }
        });
        input.value = value;
        // First, so other listeners already see the tidied amount.
        input.addEventListener('input', onInput, true);
    }

    function scan(root) {
        if (root.matches && root.matches('input[data-amount-input]')) { enhance(root); }
        if (root.querySelectorAll) { root.querySelectorAll('input[data-amount-input]').forEach(enhance); }
    }

    // Covers normal submits, form.submit() and new FormData(form).
    document.addEventListener('formdata', function (event) {
        var names = {};
        Array.prototype.forEach.call(event.target.elements, function (input) {
            if (input.pmAmountReady && input.name) { names[input.name] = true; }
        });
        Object.keys(names).forEach(function (name) {
            var values = event.formData.getAll(name);
            event.formData.delete(name);
            values.forEach(function (value) { event.formData.append(name, plain(value)); });
        });
    }, true);

    // Resetting puts the original value back without commas.
    document.addEventListener('reset', function (event) {
        window.setTimeout(function () {
            Array.prototype.forEach.call(event.target.elements, function (input) {
                if (input.pmAmountReady) { input.value = input.value; }
            });
        }, 0);
    }, true);

    scan(document);
    // Rows added later, such as invoice and receipt lines.
    new MutationObserver(function (changes) {
        changes.forEach(function (change) { change.addedNodes.forEach(scan); });
    }).observe(document.documentElement, { childList: true, subtree: true });
})();
