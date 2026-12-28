/*
 * ImpPhone: the phone editor, shared by Posts and Flyers.
 *
 * On a phone an open post or flyer is not the desktop page made narrow. It
 * takes the whole screen, and the page around it (site bar, Marketing header,
 * tabs) steps aside until the person leaves it:
 *
 *   bar      Back, what is being made and whether it is saved, Undo, Redo, Save
 *   picture  everything between the bar and the tools
 *   sizes    the same design in its other sizes, one tap each
 *   dock     the tools, under the thumb; the last one is the finish step
 *
 *   sheet    a tool opens over the dock. The picture shrinks to the room left,
 *            so every change is seen as it is made. The handle makes a sheet taller.
 *   finish   sharing, downloading and the caption, as a step of their own
 *   menu     the rest (start again, reset, checks), behind the title
 *
 * The controls are the page's own, with their ids and handlers: this module moves
 * them into place on a phone and puts them back when the screen is wide again.
 *
 *   var phone = ImpPhone.editor({
 *     studio, toolbar, area, box  elements: the editor, its tools, the picture's room, the picture
 *     back:   {label, go}         leave the editor
 *     bar:    {undo, redo, save, state}
 *     menu:   [nodes]             rows of the menu
 *     photos: {strip, pop, rule}  the photo list, and the Photo tool's panel
 *     sheets: [nodes]             other panels that open over the dock
 *     msgs:   [nodes]             messages that must never be covered
 *     finish: {label, icon, title, nodes, open}
 *     closeTool()                 closes the open tool
 *     fit()                       the room for the picture changed
 *   });
 *   phone.sync(open)     the editor opened or closed, or the window changed
 *   phone.on()           the phone editor is showing
 *   phone.title(text, detail)   what is being made, and its size on the finish step
 *   phone.finish(open)   the finish step
 *   phone.room()         px of height the picture may take
 */
(function (root) {
    'use strict';

    var doc = root.document;
    var QUERY = '(max-width: 700px)';
    var KEYS_PX = 140;          // the screen is this much shorter: the keyboard is up
    var TOLD = 'imp.phone.told';

    function is() { return !!root.matchMedia && root.matchMedia(QUERY).matches; }

    function make(tag, cls, html) {
        var e = doc.createElement(tag);
        if (cls) e.className = cls;
        if (html) e.innerHTML = html;
        return e;
    }
    function button(cls, icon, label) {
        var b = make('button', cls, '<i class="fas ' + icon + '" aria-hidden="true"></i>');
        b.type = 'button';
        b.setAttribute('aria-label', label);
        return b;
    }

    /** Moves nodes and remembers where each one was. */
    function Mover() {
        var moved = [];
        return {
            to: function (parent, node, before) {
                if (!node) return;
                var mark = doc.createComment('imp-phone');
                node.parentNode.insertBefore(mark, node);
                moved.push([node, mark]);
                parent.insertBefore(node, before || null);
            },
            back: function () {
                while (moved.length) {
                    var m = moved.pop();
                    m[1].parentNode.replaceChild(m[0], m[1]);
                }
            }
        };
    }

    /** Everything on the page but `el` and what opens over it is out of reach while the editor fills the screen. */
    function isolate(el) {
        var held = [];
        for (var n = el; n && n !== doc.body && n.parentElement; n = n.parentElement) {
            Array.prototype.forEach.call(n.parentElement.children, function (s) {
                if (s === n || s.inert || /^(SCRIPT|STYLE|LINK|TEMPLATE)$/.test(s.tagName)) return;
                if (s.matches('[role="dialog"], [role="alertdialog"], [role="status"], [aria-live], .flatpickr-calendar')) return;
                s.inert = true;
                held.push(s);
            });
        }
        return function () { held.forEach(function (s) { s.inert = false; }); };
    }

    function editor(o) {
        var studio = o.studio, toolbar = o.toolbar;
        var tools = toolbar.querySelector('.imp-tools');
        var mover = Mover();
        var active = false, release = null, raf = 0;
        var built = [];     // what this module added, removed again on a wide screen

        // ---- the pieces ----

        var bar = make('div', 'imp-fbar');
        var backBtn = button('imp-fbtn', 'fa-chevron-left', o.back.label);
        var name = make('div', 'imp-fname');
        var titleBtn = make('button', 'imp-ftitle', '<span class="imp-ftitle-text"></span><i class="fas fa-ellipsis" aria-hidden="true"></i><span class="rp-sr-only">, more options</span>');
        titleBtn.type = 'button';
        titleBtn.setAttribute('aria-expanded', 'false');
        titleBtn.setAttribute('aria-controls', 'imp-fmenu');
        name.appendChild(titleBtn);
        bar.appendChild(backBtn);
        bar.appendChild(name);

        var msgs = make('div', 'imp-fmsgs');

        var menu = make('div', 'imp-pop imp-fmenu');
        menu.id = 'imp-fmenu';
        menu.hidden = true;
        menu.setAttribute('role', 'group');
        menu.setAttribute('aria-label', 'More options');

        var goTool = make('div', 'imp-tool imp-tool-finish');
        var goBtn = make('button', 'imp-tool-btn', '<i class="fas ' + o.finish.icon + '" aria-hidden="true"></i><span class="imp-tool-name">' + o.finish.label + '</span>');
        goBtn.type = 'button';
        goBtn.id = 'imp-fgo';
        goTool.appendChild(goBtn);

        var fin = make('section', 'imp-finish');
        fin.hidden = true;
        fin.setAttribute('aria-labelledby', 'imp-finish-h');
        fin.innerHTML = '<div class="imp-fbar"><button type="button" class="imp-fbtn" id="imp-finish-back" aria-label="Keep editing"><i class="fas fa-chevron-left" aria-hidden="true"></i></button>'
            + '<h2 class="imp-finish-h" id="imp-finish-h" tabindex="-1"></h2></div>'
            + '<div class="imp-finish-body"><div class="imp-finish-what"><canvas class="imp-finish-pic" aria-hidden="true"></canvas><div><p class="imp-finish-name"></p><p class="imp-finish-dim"></p></div></div></div>';
        fin.querySelector('.imp-finish-h').textContent = o.finish.title;
        var finBody = fin.querySelector('.imp-finish-body');

        // ---- sheets ----

        function pops() { return Array.prototype.slice.call(toolbar.querySelectorAll('.imp-pop')).concat((o.sheets || []).filter(Boolean)); }
        function openSheet() { return pops().filter(function (p) { return !p.hidden && p.offsetParent !== null; })[0] || null; }

        function head(p) {
            if (p.querySelector(':scope > .imp-sheet-head')) return;
            var h = make('div', 'imp-sheet-head');
            var grab = make('button', 'imp-sheet-grab', '<span aria-hidden="true"></span>');
            grab.type = 'button';
            grab.setAttribute('aria-label', 'Taller panel');
            grab.setAttribute('aria-pressed', 'false');
            var t = make('span', 'imp-sheet-title');
            t.textContent = p.getAttribute('data-sheet') || p.getAttribute('aria-label') || '';
            t.setAttribute('aria-hidden', 'true');
            h.appendChild(t);
            h.appendChild(grab);
            if (!(o.sheets || []).some(function (s) { return s === p; })) {
                var done = make('button', 'imp-sheet-done');
                done.type = 'button';
                done.textContent = 'Done';
                done.addEventListener('click', function () {
                    var b = p === menu ? titleBtn : p.id && toolbar.querySelector('[aria-controls="' + p.id + '"]');
                    if (p === menu) setMenu(false); else o.closeTool();
                    if (b) b.focus({ preventScroll: true });
                });
                h.appendChild(done);
            }
            p.insertBefore(h, p.firstChild);
            built.push(h);
            drag(grab, p);
        }
        function tall(p, grab, on) {
            p.classList.toggle('is-tall', on);
            grab.setAttribute('aria-pressed', on ? 'true' : 'false');
            measure();
        }
        // A tap on the handle switches the height; a pull up or down does the same, and a pull down on a short one closes it.
        function drag(grab, p) {
            var y0 = null, moved = false;
            grab.addEventListener('pointerdown', function (ev) {
                y0 = ev.clientY;
                moved = false;
                if (grab.setPointerCapture) grab.setPointerCapture(ev.pointerId);
            });
            grab.addEventListener('pointerup', function (ev) {
                var d = y0 === null ? 0 : ev.clientY - y0;
                y0 = null;
                if (Math.abs(d) < 24) return;
                moved = true;
                if (d < 0) tall(p, grab, true);
                else if (p.classList.contains('is-tall')) tall(p, grab, false);
                else if (p === menu) setMenu(false);
                else if ((o.sheets || []).indexOf(p) < 0) o.closeTool();
            });
            grab.addEventListener('pointercancel', function () { y0 = null; });
            grab.addEventListener('click', function () {
                if (moved) { moved = false; return; }
                tall(p, grab, !p.classList.contains('is-tall'));
            });
        }

        function setMenu(on) {
            if (on) o.closeTool();
            menu.hidden = !on;
            titleBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
            measure();
        }
        titleBtn.addEventListener('click', function () {
            setMenu(menu.hidden);
            var f = !menu.hidden && menu.querySelector('.imp-sheet-done');
            if (f) f.focus({ preventScroll: true });
        });
        // Choosing something in the menu is done with it, unless it opened words to read there.
        menu.addEventListener('click', function (ev) {
            if (ev.target.closest('a[href], button:not(.imp-sheet-grab):not(.imp-sheet-done)')) setMenu(false);
        });
        toolbar.addEventListener('click', function (ev) {
            if (!menu.hidden && ev.target.closest('.imp-tool-btn')) setMenu(false);
        }, true);
        doc.addEventListener('pointerdown', function (ev) {
            if (active && !menu.hidden && !menu.contains(ev.target) && !name.contains(ev.target)) setMenu(false);
        });
        studio.addEventListener('keydown', function (ev) {
            if (!active || ev.key !== 'Escape' || ev.defaultPrevented) return;
            if (!menu.hidden) { ev.preventDefault(); setMenu(false); titleBtn.focus(); }
            else if (!fin.hidden) { ev.preventDefault(); finish(false); }
        });

        // ---- photos: the library first, how the photo sits second ----

        var tabs = null;
        function setTab(key) {
            o.photos.pop.setAttribute('data-tab', key);
            Array.prototype.forEach.call(tabs.children, function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-tab') === key ? 'true' : 'false'); });
            measure();
        }
        function photoTabs() {
            var pop = o.photos && o.photos.pop;
            if (!pop) return;
            tabs = make('div', 'imp-ftabs', '<button type="button" data-tab="pick">Choose</button><button type="button" data-tab="set">Adjust</button>');
            tabs.setAttribute('role', 'group');
            tabs.setAttribute('aria-label', 'Photo');
            tabs.addEventListener('click', function (ev) {
                var b = ev.target.closest('[data-tab]');
                if (b) setTab(b.getAttribute('data-tab'));
            });
            pop.classList.add('imp-pop-photos');
            pop.insertBefore(tabs, pop.children[1] || null);
            built.push(tabs);
            mover.to(pop, o.photos.strip, tabs.nextSibling);
            if (o.photos.rule) {
                var r = make('p', 'imp-frule');
                r.textContent = o.photos.rule;
                pop.insertBefore(r, o.photos.strip.nextSibling);
                built.push(r);
            }
            setTab('pick');
        }

        // ---- room ----

        // The picture gets what the bar, the messages, the sizes and the open sheet leave.
        function measure() {
            if (raf || !active) return;
            raf = root.requestAnimationFrame(function () {
                raf = 0;
                if (!active) return;
                var s = openSheet();
                studio.classList.toggle('is-sheeted', !!s);
                var dock = toolbar.offsetHeight;
                studio.style.setProperty('--imp-dock-h', dock + 'px');
                studio.style.setProperty('--imp-open-h', (s ? s.offsetHeight : 0) + 'px');
                o.fit();
            });
        }
        function room() {
            var a = o.area, cs = root.getComputedStyle(a);
            return Math.max(120, a.clientHeight - (parseFloat(cs.paddingTop) || 0) - (parseFloat(cs.paddingBottom) || 0));
        }

        // The editor is as tall as the screen that can be seen: above the keyboard when it is up.
        var vv = root.visualViewport;
        function viewport() {
            if (!active) return;
            var h = vv ? vv.height : root.innerHeight;
            // Pinched in to look closer: the size is the zoom's, not the keyboard's.
            if (vv && vv.scale > 1.05) return;
            studio.style.setProperty('--imp-vh', Math.round(h) + 'px');
            studio.style.setProperty('--imp-vy', Math.round(vv ? vv.offsetTop : 0) + 'px');
            var a = doc.activeElement;
            var typing = !!a && studio.contains(a) && (a.isContentEditable || a.tagName === 'TEXTAREA' || (a.tagName === 'INPUT' && !/^(checkbox|radio|range|color|button)$/.test(a.type)));
            var up = typing && root.innerHeight - h > KEYS_PX, rose = up && !studio.classList.contains('is-typing');
            studio.classList.toggle('is-typing', up);
            measure();
            // The sheet is shorter with the keyboard up: keep the field being typed in on it.
            if (rose) root.requestAnimationFrame(function () { root.requestAnimationFrame(function () { a.scrollIntoView({ block: 'nearest' }); }); });
        }
        if (vv) {
            vv.addEventListener('resize', viewport);
            vv.addEventListener('scroll', viewport);
        }
        root.addEventListener('resize', viewport);
        doc.addEventListener('focusin', viewport);
        doc.addEventListener('focusout', function () { root.setTimeout(viewport, 0); });

        var watch = root.MutationObserver ? new root.MutationObserver(function () {
            pops().forEach(head);
            measure();
        }) : null;
        var grow = root.ResizeObserver ? new root.ResizeObserver(measure) : null;

        // ---- finish ----

        function finish(on) {
            if (!active || on === !fin.hidden) return;
            if (on) {
                o.closeTool();
                setMenu(false);
                fin.hidden = false;
                finBody.insertBefore(msgs, finBody.firstChild);
                picture();
                if (o.finish.open) o.finish.open();
                fin.scrollTop = 0;
                fin.querySelector('.imp-finish-h').focus({ preventScroll: true });
            } else {
                fin.hidden = true;
                studio.insertBefore(msgs, bar.nextSibling);
                goBtn.focus({ preventScroll: true });
            }
            studio.classList.toggle('is-finishing', !fin.hidden);
            measure();
        }
        function picture() {
            var from = o.box.querySelector('canvas'), to = fin.querySelector('.imp-finish-pic');
            if (!from || !from.width) return;
            var k = Math.min(192 / from.width, 192 / from.height);
            to.width = Math.max(1, Math.round(from.width * k));
            to.height = Math.max(1, Math.round(from.height * k));
            to.style.width = to.width / 2 + 'px';
            to.style.height = to.height / 2 + 'px';
            to.getContext('2d').drawImage(from, 0, 0, to.width, to.height);
        }
        goBtn.addEventListener('click', function () { finish(true); });
        fin.querySelector('#imp-finish-back').addEventListener('click', function () { finish(false); });
        backBtn.addEventListener('click', function () { o.back.go(); });

        // How the picture is edited is said until it has been touched once.
        o.box.addEventListener('pointerdown', function () {
            if (!active || studio.classList.contains('is-told')) return;
            studio.classList.add('is-told');
            try { root.localStorage.setItem(TOLD, '1'); } catch (e) { /* said again next time */ }
            measure();
        });

        // ---- on and off ----

        function enter() {
            active = true;
            studio.classList.add('is-phone');
            doc.documentElement.classList.add('imp-phone-open');
            try { studio.classList.toggle('is-told', root.localStorage.getItem(TOLD) === '1'); } catch (e) { /* said again */ }
            studio.insertBefore(bar, studio.firstChild);
            studio.insertBefore(msgs, bar.nextSibling);
            studio.appendChild(fin);
            tools.appendChild(goTool);
            toolbar.appendChild(menu);
            (o.msgs || []).forEach(function (n) { mover.to(msgs, n); });
            mover.to(name, o.bar.state);
            [o.bar.undo, o.bar.redo, o.bar.save].forEach(function (n) { mover.to(bar, n); });
            (o.sheets || []).forEach(function (n) { mover.to(toolbar, n); });
            (o.menu || []).forEach(function (n) { mover.to(menu, n); });
            o.finish.nodes.forEach(function (n) { mover.to(finBody, n); });
            pops().forEach(head);
            photoTabs();
            release = isolate(studio);
            if (watch) watch.observe(toolbar, { subtree: true, attributes: true, attributeFilter: ['hidden'] });
            if (grow) { grow.observe(toolbar); pops().forEach(function (p) { grow.observe(p); }); grow.observe(o.area); }
            viewport();
        }
        function exit() {
            active = false;
            if (watch) watch.disconnect();
            if (grow) grow.disconnect();
            if (release) release();
            release = null;
            fin.hidden = true;
            menu.hidden = true;
            titleBtn.setAttribute('aria-expanded', 'false');
            mover.back();
            built.splice(0).forEach(function (n) { n.remove(); });
            [bar, msgs, fin, goTool, menu].forEach(function (n) { n.remove(); });
            pops().forEach(function (p) { p.classList.remove('is-tall'); });
            if (o.photos && o.photos.pop) { o.photos.pop.classList.remove('imp-pop-photos'); o.photos.pop.removeAttribute('data-tab'); }
            studio.classList.remove('is-phone', 'is-sheeted', 'is-typing', 'is-finishing', 'is-told');
            ['--imp-dock-h', '--imp-open-h', '--imp-vh', '--imp-vy'].forEach(function (v) { studio.style.removeProperty(v); });
            doc.documentElement.classList.remove('imp-phone-open');
        }
        function sync(open) {
            var want = !!open && is();
            if (want === active) { if (active) measure(); return; }
            var a = doc.activeElement;
            if (want) enter(); else exit();
            // Moving a control takes the focus off it.
            if (a && a !== doc.body && a !== doc.activeElement && a.isConnected && a.offsetParent !== null) a.focus({ preventScroll: true });
        }

        return {
            sync: sync,
            on: function () { return active; },
            title: function (text, detail) {
                titleBtn.querySelector('.imp-ftitle-text').textContent = text;
                fin.querySelector('.imp-finish-name').textContent = text;
                fin.querySelector('.imp-finish-dim').textContent = detail || '';
            },
            finish: finish,
            photos: function (tab) { if (active && tabs) setTab(tab || 'pick'); },
            room: room,
            measure: measure
        };
    }

    root.ImpPhone = { is: is, editor: editor };
})(window);
