/* Optional device-only usage memory. No requests, cookies or automatic opt-in. */
(function () {
    'use strict';
    var config = window.nnlLanguageMemoryConfig || {}, key = 'nnlLanguageMemoryV1';
    var ttl = 30 * 24 * 60 * 60 * 1000, state = null, controls = [], views = [];
    function remove() { try { localStorage.removeItem(key); } catch (e) {} state = null; }
    try {
        localStorage.removeItem('nnlLanguageChoices'); // Remove statistics from earlier versions.
        var raw = localStorage.getItem(key), value = raw ? JSON.parse(raw) : null;
        if (value && value.consent === true && Number.isFinite(value.expires) &&
            value.expires > Date.now() && value.expires <= Date.now() + ttl &&
            value.counts && typeof value.counts === 'object' && !Array.isArray(value.counts)) {
            state = value;
        } else if (raw) { remove(); }
    } catch (e) { remove(); }
    function persist() {
        try { localStorage.setItem(key, JSON.stringify(state)); return true; }
        catch (e) { remove(); return false; }
    }
    function active() { if (state && state.expires <= Date.now()) { remove(); } return !!state; }
    function count(code) { var n = state && state.counts[code]; return Number.isSafeInteger(n) && n > 0 ? n : 0; }
    function refresh() {
        var enabled = active();
        controls.forEach(function (input) { input.checked = enabled; });
        views.forEach(function (v) {
            var links = v.links.slice();
            if (enabled && v.nav.dataset.nnlSort === 'popular') {
                var pins = Array.isArray(config.pins) ? config.pins : [];
                links.sort(function (a, b) {
                    var ap = pins.includes(a.hreflang), bp = pins.includes(b.hreflang);
                    if (ap !== bp) { return ap ? -1 : 1; }
                    return ap ? 0 : count(b.hreflang) - count(a.hreflang);
                });
            }
            links.forEach(function (a) { v.list.appendChild(a); });
        });
    }
    document.querySelectorAll('.nnl-switcher').forEach(function (nav) {
        var list = nav.querySelector('.nnl-language-list');
        if (!list) { return; }
        var links = Array.from(list.querySelectorAll('a[hreflang]'));
        views.push({nav: nav, list: list, links: links});
        // Only show the choice where remembered usage has a purpose.
        if (nav.dataset.nnlSort === 'popular') {
            var label = document.createElement('label'), input = document.createElement('input');
            input.type = 'checkbox'; input.checked = active();
            label.style.cssText = 'display:block;padding:.7em;max-width:22rem;font-size:.85em';
            label.appendChild(input);
            label.appendChild(document.createTextNode(' ' + (config.label || 'Remember language usage on this device for 30 days (optional). Uncheck to delete.')));
            nav.querySelector('details').appendChild(label); controls.push(input);
            input.addEventListener('change', function () {
                if (input.checked) { state = {consent: true, expires: Date.now() + ttl, counts: {}}; persist(); }
                else { remove(); }
                refresh();
            });
        }
        links.forEach(function (a) {
            a.addEventListener('click', function () {
                if (!active()) { refresh(); return; }
                state.counts[a.hreflang] = Math.min(count(a.hreflang) + 1, 1000000);
                if (!persist()) { refresh(); }
            });
        });
    });
    // If the site no longer offers usage sorting, discard previous permission/data.
    if (!controls.length) { remove(); }
    refresh();
    window.addEventListener('storage', function (event) {
        if (event.key === key || event.key === null) { remove(); refresh(); }
    });
})();
