/*
 * My photos (Imp_myphotos.tpl): take a donated photo back, take one's name off
 * a photo, stop its press use, ask for a takedown, and turn tagging off. Each
 * step is confirmed in the photo's own card and says what will happen.
 */
(function () {
    'use strict';

    var root = document.getElementById('imp-mine');
    if (!root || !window.ImpApi || !window.ImpConfig) return;
    var Api = window.ImpApi;
    Api.configure(window.ImpConfig);
    var msg = document.getElementById('imp-mine-msg');
    var error = document.getElementById('imp-mine-error');

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function say(el, text) {
        [msg, error].forEach(function (x) { x.hidden = true; });
        el.innerHTML = '<i class="fas ' + (el === msg ? 'fa-circle-check' : 'fa-circle-exclamation') + '" aria-hidden="true"></i><span>' + esc(text) + '</span>';
        el.hidden = false;
        el.scrollIntoView({ block: 'nearest' });
    }

    // act -> {ask, go, ajax, done}; report also asks why.
    var ACTS = {
        withdraw: { ask: 'Take this photo back? It’s deleted from the ORK, and the group never gets it.', go: 'Take it back', ajax: 'donationwithdraw', done: 'You took the photo back.' },
        untag: { ask: 'Take your name off this photo? Nobody can add it again.', go: 'Take my name off', ajax: 'untagme', done: 'Your name is off that photo.' },
        press: { ask: 'Stop news media from using this photo? Amtgard groups can still use it.', go: 'Stop news media using it', ajax: 'ImpPressAjax/consent', done: 'News media can no longer use that photo.' },
        report: { go: 'Send request', ajax: 'takedownrequest', done: 'Your request was sent. You can follow it at the bottom of this page.' }
    };
    var REASONS = [
        ['no_consent', 'I’m in it, or someone else is, and didn’t agree'],
        ['photographer', 'The photographer didn’t give permission'],
        ['minor', 'Someone in it is under 18'],
        ['inappropriate', 'It’s inappropriate'],
        ['other', 'Something else']
    ];

    function closeAll() {
        root.querySelectorAll('.imp-pcard-slot').forEach(function (s) { s.innerHTML = ''; });
        root.querySelectorAll('[data-act][aria-expanded]').forEach(function (b) { b.removeAttribute('aria-expanded'); });
    }

    function open(card, act, btn) {
        closeAll();
        var a = ACTS[act];
        var slot = card.querySelector('.imp-pcard-slot');
        slot.innerHTML = '<form class="imp-pcard-form" novalidate>'
            + (act === 'report'
                ? '<label class="imp-label">Why?<select class="imp-input" name="reason"><option value="">Choose a reason</option>' + REASONS.map(function (r) {
                    return '<option value="' + r[0] + '">' + r[1] + '</option>';
                }).join('') + '</select></label><p class="imp-hint">The first three hide the photo everywhere right away. An officer then reviews it.</p>'
                    + '<label class="imp-label">Anything to add?<textarea class="imp-textarea" name="details" maxlength="1000" rows="2"></textarea></label>'
                : '<p>' + a.ask + '</p>')
            + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
            + '<div class="imp-form-actions"><button type="submit" class="imp-btn imp-btn-primary imp-btn-sm">' + a.go + '</button>'
            + '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-act="cancel">Cancel</button></div></form>';
        btn.setAttribute('aria-expanded', 'true');
        var form = slot.querySelector('form');
        form.querySelector('select, button').focus();
        function fail(text) {
            var box = form.querySelector('.imp-msg');
            box.textContent = text;
            box.hidden = false;
        }
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var fields = { photo_id: card.getAttribute('data-id') };
            if (act === 'press') fields.on = false;
            if (act === 'report') {
                if (!form.elements.reason.value) { fail('Choose a reason.'); form.elements.reason.focus(); return; }
                fields.reason = form.elements.reason.value;
                fields.details = form.elements.details.value.trim();
            }
            var go = form.querySelector('[type="submit"]');
            go.disabled = true;
            Api.post(a.ajax, fields).then(function () { finish(card, act, a.done); }, function (err) {
                go.disabled = false;
                fail(err.message);
            });
        });
    }

    function finish(card, act, text) {
        // The same photo can be in both lists, and a report changes both: show the page as it now is.
        if (act === 'report') {
            try { sessionStorage.setItem('imp-mine-msg', text); } catch (e) { /* the page still shows the request */ }
            window.location.reload();
            return;
        }
        var heading = card.closest('.imp-section').querySelector('h2');
        if (act === 'press') {
            card.querySelector('[data-act="press"]').remove();
            closeAll();
        } else {
            card.remove();
        }
        say(msg, text);
        heading.focus({ preventScroll: true });
    }

    root.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('button[data-act]') : null;
        if (!b) return;
        var card = b.closest('.imp-pcard');
        var act = b.getAttribute('data-act');
        if (act === 'cancel' || b.getAttribute('aria-expanded') === 'true') {
            var opener = card.querySelector('[aria-expanded="true"]');
            closeAll();
            if (opener) opener.focus();
            return;
        }
        open(card, act, b);
    });

    var optout = document.getElementById('imp-tag-optout');
    optout.addEventListener('change', function () {
        var off = optout.checked;
        optout.disabled = true;
        Api.post('tagoptout', { off: off }).then(function () {
            optout.disabled = false;
            var list = document.getElementById('imp-mine-in');
            if (off && list) list.remove();
            say(msg, off ? 'Nobody can tag you in photos now.' : 'People can tag you in photos again. You’ll be told when they do.');
        }, function (err) {
            optout.disabled = false;
            optout.checked = !off;
            say(error, err.message);
        });
    });

    try {
        var kept = sessionStorage.getItem('imp-mine-msg');
        if (kept) { sessionStorage.removeItem('imp-mine-msg'); say(msg, kept); }
    } catch (e) { /* no storage: no message */ }
})();
