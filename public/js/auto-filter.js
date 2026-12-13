/*
 * Auto-filter: every GET filter form on the site applies itself, with no
 * "Filter" button to click.
 *
 *  - Dropdowns, checkboxes and month pickers apply as soon as they change.
 *  - Search boxes apply 600 ms after the last keystroke (or on Enter), and
 *    the cursor is put back in the box after the page reloads.
 *  - Dates apply once the visible date range is complete; a lone "from"
 *    date applies when you click away from the filters.
 *  - Choosing "Custom range" in a period dropdown waits for the dates.
 *
 * The plain Filter / Search / Apply buttons are hidden; Reset links and
 * any named or export buttons stay. Add data-no-auto-filter to a form to
 * keep the old behaviour.
 */
(function () {
    'use strict';

    var TYPING_DELAY = 600;
    var FOCUS_KEY = 'pm-auto-filter-focus';
    var BUTTON_TEXT = /^(filter|filters|search|apply|apply filters|go|show)$/i;
    var CUSTOM_PERIOD = /^(custom|range|custom_range)$/i;

    function isVisible(el) {
        return !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
    }

    function isTextInput(el) {
        return el.tagName === 'INPUT' && /^(search|text|email|tel|number|)$/i.test(el.type || '');
    }

    function isDateInput(el) {
        return el.tagName === 'INPUT' && /^(date|datetime-local|week)$/i.test(el.type);
    }

    function submitsItself(el) {
        return /submit\(/.test(el.getAttribute('onchange') || '');
    }

    function eligible(form) {
        return (form.getAttribute('method') || 'get').toLowerCase() === 'get'
            && !form.hasAttribute('data-no-auto-filter')
            && !form.target
            && form.querySelector('input:not([type=hidden]), select');
    }

    function submit(form) {
        if (form.dataset.autoFilterSubmitting) {
            return;
        }
        form.dataset.autoFilterSubmitting = '1';
        var active = document.activeElement;
        if (active && form.contains(active) && isTextInput(active) && active.name) {
            try {
                sessionStorage.setItem(FOCUS_KEY, JSON.stringify({ path: location.pathname, name: active.name }));
            } catch (e) { /* storage unavailable */ }
        }
        // requestSubmit runs the form's own onsubmit handler, if any.
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
        // A handler may cancel the submit (e.g. it filters in place).
        setTimeout(function () { delete form.dataset.autoFilterSubmitting; }, 1500);
    }

    function emptyVisibleDate(form) {
        return Array.prototype.some.call(form.querySelectorAll('input'), function (el) {
            return isDateInput(el) && !el.value && isVisible(el);
        });
    }

    function hideButtons(form) {
        Array.prototype.forEach.call(form.querySelectorAll('button, input[type=submit]'), function (btn) {
            var type = (btn.getAttribute('type') || 'submit').toLowerCase();
            if (type !== 'submit' || btn.name || btn.hasAttribute('formaction')) {
                return;
            }
            var label = (btn.textContent || btn.value || '').replace(/\s+/g, ' ').trim();
            var aria = btn.getAttribute('aria-label') || '';
            if (BUTTON_TEXT.test(label) || BUTTON_TEXT.test(aria)) {
                btn.hidden = true;
                btn.style.display = 'none';
            }
        });
    }

    function wire(form) {
        if (form.dataset.autoFilter) {
            return;
        }
        form.dataset.autoFilter = '1';
        hideButtons(form);

        var typingTimer = null;
        var datePending = false;

        form.addEventListener('input', function (e) {
            var el = e.target;
            if (!isTextInput(el)) {
                return;
            }
            clearTimeout(typingTimer);
            typingTimer = setTimeout(function () { submit(form); }, TYPING_DELAY);
        });

        form.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && isTextInput(e.target)) {
                clearTimeout(typingTimer);
            }
        });

        form.addEventListener('change', function (e) {
            var el = e.target;
            if (!el.name || isTextInput(el) || submitsItself(el)) {
                return;
            }
            // Let the page's own onchange (showing the date range) run first.
            setTimeout(function () {
                if (el.tagName === 'SELECT' && CUSTOM_PERIOD.test(el.value) && emptyVisibleDate(form)) {
                    datePending = false;
                    return;
                }
                if (isDateInput(el) && emptyVisibleDate(form)) {
                    datePending = true;
                    return;
                }
                datePending = false;
                submit(form);
            }, 0);
        });

        form.addEventListener('focusout', function (e) {
            if (datePending && !(e.relatedTarget && form.contains(e.relatedTarget))) {
                datePending = false;
                submit(form);
            }
        });
    }

    function restoreFocus() {
        var saved;
        try {
            saved = JSON.parse(sessionStorage.getItem(FOCUS_KEY) || 'null');
            sessionStorage.removeItem(FOCUS_KEY);
        } catch (e) {
            return;
        }
        if (!saved || saved.path !== location.pathname) {
            return;
        }
        var el = document.querySelector('form[data-auto-filter] [name="' + saved.name.replace(/"/g, '\\"') + '"]');
        if (el && isVisible(el)) {
            el.focus();
            try {
                var end = el.value.length;
                el.setSelectionRange(end, end);
            } catch (e) { /* type does not support selection */ }
        }
    }

    function init() {
        Array.prototype.forEach.call(document.querySelectorAll('form'), function (form) {
            if (eligible(form)) {
                wire(form);
            }
        });
        restoreFocus();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
