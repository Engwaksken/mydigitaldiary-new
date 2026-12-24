/*
 * Row action menus for .pm-dt tables (<details class="pm-dt-menu">).
 * Only one menu is open at a time; it closes on outside click, Escape or
 * after choosing an item, and opens upwards when near the viewport bottom.
 */
(function () {
    'use strict';

    function closeAll(except) {
        document.querySelectorAll('details.pm-dt-menu[open]').forEach(function (menu) {
            if (menu !== except) {
                menu.removeAttribute('open');
            }
        });
    }

    function isClipped(menu) {
        for (var el = menu.parentElement; el && el !== document.body; el = el.parentElement) {
            var style = getComputedStyle(el);
            if (/(auto|scroll|hidden|clip)/.test(style.overflowX + style.overflowY)) {
                return true;
            }
        }
        return false;
    }

    // Inside a box that scrolls or hides its overflow the list would be cut
    // off, so it is placed against the window instead.
    function placeFixed(menu, list) {
        menu.classList.add('is-fixed');
        list.style.left = '0px';
        list.style.top = '0px';
        var origin = list.getBoundingClientRect();
        var button = menu.getBoundingClientRect();
        var top = button.bottom + 4;
        if (top + origin.height > window.innerHeight - 8) {
            top = Math.max(8, button.top - origin.height - 4);
        }
        var left = Math.min(Math.max(8, button.right - origin.width), window.innerWidth - origin.width - 8);
        // A transformed parent moves the starting point of a fixed box.
        list.style.left = (left - origin.left) + 'px';
        list.style.top = (top - origin.top) + 'px';
    }

    document.addEventListener('toggle', function (event) {
        var menu = event.target;
        if (!(menu instanceof HTMLElement) || !menu.matches('details.pm-dt-menu') || !menu.open) {
            return;
        }

        closeAll(menu);
        menu.classList.remove('is-up', 'is-fixed');

        var list = menu.querySelector('.pm-dt-menu-list');
        if (list) {
            list.style.left = list.style.top = '';
            if (isClipped(menu)) {
                placeFixed(menu, list);
                return;
            }
            var rect = list.getBoundingClientRect();
            if (rect.bottom > window.innerHeight - 8 && menu.getBoundingClientRect().top > rect.height + 16) {
                menu.classList.add('is-up');
            }
        }
    }, true);

    document.addEventListener('click', function (event) {
        var inside = event.target.closest ? event.target.closest('details.pm-dt-menu') : null;

        if (!inside) {
            closeAll(null);
            return;
        }

        if (event.target.closest('.pm-dt-menu-item')) {
            inside.removeAttribute('open');
        }
    });

    // A fixed list does not follow its row.
    function closeFixed(event) {
        document.querySelectorAll('details.pm-dt-menu.is-fixed[open]').forEach(function (menu) {
            if (!(event.target instanceof Node) || !menu.contains(event.target)) {
                menu.removeAttribute('open');
            }
        });
    }
    window.addEventListener('scroll', closeFixed, true);
    // Only a new width matters: a phone's address bar changes the height.
    var width = window.innerWidth;
    window.addEventListener('resize', function (event) {
        if (window.innerWidth !== width) {
            width = window.innerWidth;
            closeFixed(event);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }

        var open = document.querySelector('details.pm-dt-menu[open]');
        if (open) {
            open.removeAttribute('open');
            var summary = open.querySelector('summary');
            if (summary) {
                summary.focus();
            }
        }
    });
})();
