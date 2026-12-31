/* ===========================
   Theme choice
   ===========================
   Loaded first in <head>, without defer, so the page never flashes the wrong
   colours. The choice is kept in localStorage as ork_theme; nothing stored means
   auto, which follows the device.

   data-theme says light or dark and is what stylesheets and charts check.
   data-palette names a recolouring of that theme, a block in tokens.css.
   To add one: a block there and a line in THEMES. */
(function () {
    var root = document.documentElement;
    var svg = function (body) {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + body + '</svg>';
    };
    var MOON = 'M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z';

    // In the order the button steps through them.
    var THEMES = [
        { id: 'auto', label: 'Auto', icon: svg('<circle cx="12" cy="12" r="10"/><path d="M12 2a10 10 0 0 1 0 20V2z" fill="currentColor" stroke="none"/>') },
        { id: 'dark', label: 'Dark', base: 'dark', icon: svg('<path d="' + MOON + '"/>') },
        // On trial: skipped by the button until someone opens a page with &ork_theme=navy.
        { id: 'navy', label: 'Navy', base: 'dark', palette: 'navy', trial: true, icon: svg('<path fill="currentColor" d="' + MOON + '"/>') },
        { id: 'light', label: 'Light', base: 'light', icon: svg('<circle cx="12" cy="12" r="5"/><path d="M12 1v2M12 21v2M4.22 4.22l1.42 1.42M18.36 18.36l1.42 1.42M1 12h2M21 12h2M4.22 19.78l1.42-1.42M18.36 5.64l1.42-1.42"/>') }
    ];

    // localStorage can throw, not merely return null: blocked site data, a private
    // window, some privacy extensions. Then a choice lasts until the page is left.
    var memory = {};
    function read(key) {
        try { return localStorage.getItem(key); } catch (e) { return memory[key] || null; }
    }
    function write(key, value) {
        memory[key] = value;
        try {
            if (value) localStorage.setItem(key, value); else localStorage.removeItem(key);
        } catch (e) { /* kept in memory only */ }
    }

    function find(id) {
        return THEMES.filter(function (t) { return t.id === id; })[0];
    }
    function current() { return find(read('ork_theme')) || THEMES[0]; }

    var osDark = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    function apply() {
        var theme = current();
        var base = theme.base || (osDark && osDark.matches ? 'dark' : null);
        // Palette first: charts and maps redraw when data-theme is set.
        if (theme.palette) root.setAttribute('data-palette', theme.palette); else root.removeAttribute('data-palette');
        if (base) root.setAttribute('data-theme', base); else root.removeAttribute('data-theme');
    }

    function next() {
        var open = THEMES.filter(function (t) {
            return !t.trial || t === current() || read('ork_theme_trial') === t.id;
        });
        return open[(open.indexOf(current()) + 1) % open.length];
    }

    function drawButton() {
        var btn = document.getElementById('ork-theme-toggle');
        if (!btn) return;
        var label = current().label + ' mode (click for ' + next().label.toLowerCase() + ')';
        btn.innerHTML = current().icon;
        btn.title = label;
        btn.setAttribute('aria-label', label);
    }

    function changed() {
        apply();
        drawButton();
        document.dispatchEvent(new CustomEvent('orkthemechange'));
    }

    var asked = /[?&]ork_theme=(\w+)/.exec(window.location.search);
    if (asked && find(asked[1])) {
        write('ork_theme', asked[1] === 'auto' ? null : asked[1]);
        if (find(asked[1]).trial) write('ork_theme_trial', asked[1]);
    }
    apply();

    document.addEventListener('DOMContentLoaded', function () {
        var btn = document.getElementById('ork-theme-toggle');
        if (!btn) return;
        drawButton();
        btn.addEventListener('click', function () {
            var id = next().id;
            write('ork_theme', id === 'auto' ? null : id);
            changed();
        });
    });

    if (osDark && osDark.addEventListener) {
        osDark.addEventListener('change', function () {
            if (current().id === 'auto') changed();
        });
    }
})();
