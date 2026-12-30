<?php include_once __DIR__ . '/_monarchy_only_badge.tpl'; ?>
<style>
.mo-badge { display:inline-flex; align-items:center; gap:4px; margin-left:6px; font-size:var(--ork-font-size-xs); font-weight:600; color:#6b46c1; background:rgba(107,70,193,.08); border:1px solid rgba(107,70,193,.45); border-radius:var(--ork-radius-xs); padding:0 5px; white-space:nowrap; position:relative; vertical-align:1px; }
html[data-theme="dark"] .mo-badge { color:#c4b5fd; background:rgba(196,181,253,.10); border-color:rgba(196,181,253,.45); }
.mo-check-hint { font-size:var(--ork-font-size-xs); color:#718096; margin-top:3px; padding-left:24px; }
html[data-theme="dark"] .mo-check-hint { color:#a0aec0; }
.mo-note-hint { margin-top:6px; font-size:var(--ork-font-size-sm); line-height:1.4; color:#553c9a; background:#faf5ff; border:1px solid #d6bcfa; border-radius:var(--ork-radius-md); padding:6px 8px; }
.mo-note-hint[hidden] { display:none; }
.mo-note-hint i { margin-right:4px; color:#6b46c1; }
html[data-theme="dark"] .mo-note-hint { color:#d6bcfa; background:rgba(196,181,253,.10); border-color:rgba(196,181,253,.4); }
html[data-theme="dark"] .mo-note-hint i { color:#c4b5fd; }
.mo-check-ineligible { margin-top:4px; padding-left:24px; font-size:var(--ork-font-size-xs); line-height:1.4; color:#9c4221; }
.mo-check-ineligible[hidden] { display:none; }
.mo-check-ineligible i { margin-right:4px; }
html[data-theme="dark"] .mo-check-ineligible { color:#fbd38d; }
label.mo-check-off { cursor:not-allowed !important; opacity:.6; }
label.mo-check-off input { cursor:not-allowed !important; }
.mo-toast { position:fixed; left:50%; bottom:24px; transform:translateX(-50%); z-index:100000; max-width:min(92vw,520px); padding:10px 14px; border-radius:var(--ork-radius-md); font-size:var(--ork-font-size-base); line-height:1.4; color:#553c9a; background:#faf5ff; border:1px solid #d6bcfa; box-shadow:var(--ork-shadow-float); cursor:pointer; }
.mo-toast i { margin-right:6px; color:#6b46c1; }
html[data-theme="dark"] .mo-toast { color:#e9d8fd; background:#2d2440; border-color:rgba(196,181,253,.45); box-shadow:var(--ork-shadow-float); }
html[data-theme="dark"] .mo-toast i { color:#c4b5fd; }
</style>
<script>
window.orkMonarchyOnlyBadge = function (level) {
    level = parseInt(level, 10) || 0;
    if (level <= 0) return '';
    var tip = level >= 2 ? 'Visible only to kingdom officers' : 'Visible to park and kingdom officers';
    return '<span class="mo-badge" data-tip="' + tip + '"><i class="fas fa-eye-slash" aria-hidden="true"></i> Monarchy Only</span>';
};
// Grant-from-rec modals: a Monarchy Only rec's reason is never copied into the
// public award note. Shows (or hides) a short explanation right under the note box.
window.orkMonarchyOnlyNoteHint = function (noteEl, show) {
    if (!noteEl || !noteEl.parentNode) return;
    var id = (noteEl.id || 'mo-note') + '-mo-hint';
    var hint = document.getElementById(id);
    if (!show) { if (hint) hint.hidden = true; return; }
    if (!hint) {
        hint = document.createElement('div');
        hint.id = id;
        hint.className = 'mo-note-hint';
        hint.innerHTML = '<i class="fas fa-eye-slash" aria-hidden="true"></i>This recommendation is Monarchy Only \u2014 its reason is not copied into the public award note.';
        noteEl.parentNode.insertBefore(hint, noteEl.nextSibling);
    }
    hint.hidden = false;
};
// Non-blocking notice: the server's Monarchy Only gate did not save a note because it
// was a hidden rec's reason (an "Add Award" form opened while the rec was public).
// Auto-dismisses; click to close. Never a native dialog.
window.orkMonarchyOnlyWithheldNotice = function (msg) {
    var t = document.createElement('div');
    t.className = 'mo-toast';
    t.setAttribute('role', 'status');
    t.setAttribute('aria-live', 'polite');
    t.innerHTML = '<i class="fas fa-eye-slash" aria-hidden="true"></i>';
    t.appendChild(document.createTextNode(msg || "The note matched a Monarchy Only recommendation\u2019s reason and was not saved."));
    t.addEventListener('click', function () { t.remove(); });
    document.body.appendChild(t);
    setTimeout(function () { if (t.parentNode) t.remove(); }, 7000);
};
// The Admin addaward response carries X-Ork-Note-Withheld when that gate fired.
window.orkMonarchyOnlyCheckWithheld = function (resp) {
    try {
        if (resp && resp.headers && resp.headers.get('X-Ork-Note-Withheld') === '1') window.orkMonarchyOnlyWithheldNotice();
    } catch (e) { /* notice only */ }
};
// Add Rec modals (Kingdom/Park pages): the checkbox is offered page-wide, but whether
// the PICKED recipient may be marked depends on the caller's authority over that
// player. Re-check on every pick: not eligible -> unticked, disabled, short note.
// recipientId 0 resets to the enabled state. The server stays the authority.
window.orkMonarchyOnlyRecheck = function (cb, url, recipientId) {
    if (!cb) return;
    var label = cb.closest('label');
    var field = (label && label.parentNode) || cb.parentNode;
    var seq = cb._moSeq = (cb._moSeq || 0) + 1;
    var tip = "Only officers of this player's park or kingdom can mark a recommendation Monarchy Only.";
    function apply(eligible) {
        if (seq !== cb._moSeq) return; // a later pick superseded this answer
        cb.disabled = !eligible;
        if (!eligible) cb.checked = false;
        if (label) {
            label.classList.toggle('mo-check-off', !eligible);
            if (eligible) label.removeAttribute('data-tip'); else label.setAttribute('data-tip', tip);
        }
        var note = document.getElementById(cb.id + '-ineligible');
        if (!note && !eligible) {
            note = document.createElement('div');
            note.id = cb.id + '-ineligible';
            note.className = 'mo-check-ineligible';
            note.setAttribute('role', 'status');
            note.innerHTML = '<i class="fas fa-circle-info" aria-hidden="true"></i>You are not an officer of this player\u2019s park or kingdom, so this recommendation cannot be Monarchy Only.';
            field.appendChild(note);
        }
        if (note) note.hidden = eligible;
    }
    recipientId = parseInt(recipientId, 10) || 0;
    if (!recipientId || !url) { apply(true); return; }
    cb.disabled = true; // no tick while the answer is pending
    fetch(url + '&MundaneId=' + recipientId, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) { apply(!!(d && d.status === 0 && d.eligible)); })
        .catch(function () { apply(true); }); // unknown: leave it to the server's check
};
</script>
