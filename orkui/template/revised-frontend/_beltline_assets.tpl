<?php if (empty($isOwnProfile)) return; ?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<style>
/* ============================================================
   My Beltline (card, add modal, relinquish/release modal)
   ============================================================ */
.pn-bl-sr { position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0,0,0,0); white-space: nowrap; border: 0; }
.pn-bl-card { padding: 0; }
.pn-bl-card-head { padding: 14px 16px 8px; border-bottom: 1px solid #e2e8f0; }
.pn-bl-card .pn-bl-card-title { font-size: 15px; font-weight: 600; color: #2d3748; margin: 0; display: flex; align-items: center; gap: 8px; line-height: 1.3;
	background: transparent; border: none; padding: 0; border-radius: 0; text-shadow: none; }
.pn-bl-card .pn-bl-card-title i { color: #805ad5; }

.pn-bl-incoming { padding: 12px 16px; border-bottom: 1px solid #e2e8f0; background: #fffaf0; box-shadow: inset 3px 0 0 #b7791f; }
.pn-bl-incoming-head { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: #975a16; margin-bottom: 8px; }
.pn-bl-incoming-row { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; padding: 8px 0; font-size: 13px; color: #2d3748; }
.pn-bl-incoming-row + .pn-bl-incoming-row { border-top: 1px solid #fbd38d; }
.pn-bl-incoming-text { flex: 1 1 260px; min-width: 0; line-height: 1.45; }
.pn-bl-note-line { font-size: 12px; color: #718096; font-style: italic; margin-top: 2px; overflow-wrap: anywhere; }
.pn-bl-incoming-actions { display: flex; gap: 6px; flex-wrap: wrap; }

.pn-bl-grid { display: grid; grid-template-columns: 1fr 1fr; }
.pn-bl-col { padding: 12px 16px 16px; min-width: 0; }
.pn-bl-col + .pn-bl-col { border-left: 1px solid #e2e8f0; }
.pn-bl-col-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 10px; flex-wrap: wrap; }
.pn-bl-col .pn-bl-col-title { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: #718096; margin: 0; }
.pn-bl-add { font-size: 12px; font-weight: 600; border: 1px solid #c6f6d5; background: #f0fff4; color: #276749; padding: 4px 10px; min-height: 40px; border-radius: 4px; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; }
.pn-bl-add:hover { background: #c6f6d5; border-color: #9ae6b4; }
.pn-bl-add i { font-size: 10px; }
.pn-bl-hint { font-size: 12px; color: #718096; margin: 0 0 8px; line-height: 1.4; }
.pn-bl-group { margin-top: 10px; }
.pn-bl-group-title { font-size: 12px; font-weight: 600; color: #4a5568; margin-bottom: 4px; }
.pn-bl-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 6px; }
.pn-bl-row { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; padding: 8px 10px; border-radius: 4px; background: #f7fafc; border: 1px solid #edf2f7; transition: opacity .25s ease; }
.pn-bl-row.pn-bl-fading { opacity: 0; }
.pn-bl-row-pending { border-left: 3px dashed #a0aec0; background: transparent; }
.pn-bl-row-main { display: flex; flex-direction: column; gap: 2px; min-width: 0; flex: 1 1 140px; }
.pn-bl-name { font-weight: 600; color: #2c5282; text-decoration: none; overflow-wrap: anywhere; }
a.pn-bl-name:hover { text-decoration: underline; }
.pn-bl-title { font-size: 12px; color: #4a5568; }
.pn-bl-since { font-size: 11px; color: #718096; }
.pn-bl-empty { font-size: 13px; color: #718096; font-style: italic; padding: 6px 0; margin: 0; }
.pn-bl-empty[hidden] { display: none; }

.pn-bl-btn { font-size: 12px; font-weight: 600; border: 1px solid #cbd5e0; background: #fff; color: #2d3748; padding: 4px 10px; min-height: 40px; border-radius: 4px; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 4px; }
.pn-bl-btn:disabled { opacity: .55; cursor: default; }
.pn-bl-btn-confirm { background: #f0fff4; border-color: #9ae6b4; color: #276749; }
.pn-bl-btn-confirm:hover:not(:disabled) { background: #c6f6d5; }
.pn-bl-btn-decline, .pn-bl-btn-end { background: #fff; border-color: #fed7d7; color: #c53030; }
.pn-bl-btn-decline:hover:not(:disabled), .pn-bl-btn-end:hover:not(:disabled) { background: #fed7d7; }
.pn-bl-btn-withdraw:hover:not(:disabled) { background: #edf2f7; }
.pn-bl-btn:focus-visible, .pn-bl-add:focus-visible { outline: 2px solid #3182ce; outline-offset: 2px; }
.pn-bl-inline-error { flex-basis: 100%; font-size: 12px; color: #c53030; margin: 2px 0 0; }
.pn-bl-incoming-row .pn-bl-inline-error { flex-basis: 100%; }

/* Modals */
.pn-bl-modal { width: 540px; max-width: calc(100vw - 40px); }
.pn-bl-modal-sm { width: 460px; }
.pn-bl-modal .pn-modal-title i { margin-right: 8px; color: #805ad5; }
.pn-bl-modal .pn-modal-body { overflow-y: auto; }
.pn-bl-direction { border: 0; margin: 0 0 14px; padding: 0; }
.pn-bl-direction legend { font-size: 13px; font-weight: 600; color: #2d3748; padding: 0; margin-bottom: 6px; }
.pn-bl-direction-opt { display: flex; align-items: center; gap: 8px; padding: 6px 4px; min-height: 40px; font-size: 13px; color: #2d3748; cursor: pointer; }
.pn-bl-field { margin-bottom: 14px; }
.pn-bl-field > label, .pn-bl-label { display: block; font-size: 13px; font-weight: 600; color: #2d3748; margin-bottom: 6px; }
.pn-bl-optional { color: #718096; font-weight: 400; font-size: 11px; }
.pn-bl-search-wrap { position: relative; }
.pn-bl-search-wrap input[type="text"], .pn-bl-input { width: 100%; padding: 8px 10px; font-size: 13px; border: 1px solid #cbd5e0; border-radius: 4px; box-sizing: border-box; background: #fff; color: #2d3748; }
.pn-bl-field textarea.pn-bl-input { resize: vertical; min-height: 70px; }
#pn-bl-person-results { position: fixed; z-index: 10050; margin: 0; }
#pn-bl-person-results .kn-ac-item { padding: 8px 12px; cursor: pointer; font-size: 13px; }
#pn-bl-person-results .kn-ac-item small { color: #718096; margin-left: 4px; }
#pn-bl-person-results .kn-ac-empty { padding: 8px 12px; font-size: 13px; color: #718096; }
.pn-bl-pill { display: inline-block; margin-left: 6px; padding: 0 6px; font-size: 10px; border-radius: 8px; background: #edf2f7; color: #4a5568; }
.pn-bl-titles { display: flex; flex-direction: column; gap: 2px; max-height: 240px; overflow-y: auto; padding: 4px; border: 1px solid #e2e8f0; border-radius: 4px; }
.pn-bl-title-group { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: #718096; padding: 6px 6px 2px; }
.pn-bl-title-option { display: flex; align-items: center; gap: 8px; padding: 6px 8px; min-height: 40px; cursor: pointer; border-radius: 3px; font-size: 13px; color: #2d3748; flex-wrap: wrap; }
.pn-bl-title-option:hover { background: #f7fafc; }
.pn-bl-title-option input { margin: 0; }
.pn-bl-title-disabled { cursor: not-allowed; opacity: .75; }
.pn-bl-title-disabled:hover { background: transparent; }
.pn-bl-title-reason { flex-basis: 100%; font-size: 11px; color: #718096; padding-left: 24px; line-height: 1.4; }
.pn-bl-writein { margin-top: 8px; padding-top: 8px; border-top: 1px dashed #cbd5e0; }
.pn-bl-writein[hidden], .pn-bl-writein-fields[hidden] { display: none; }
.pn-bl-writein-opt { padding-left: 4px; }
.pn-bl-writein-fields { padding: 4px 4px 0 28px; }
.pn-bl-sublabel { display: block; font-size: 12px; font-weight: 600; color: #4a5568; margin: 8px 0 4px; }
.pn-bl-writein-fields select.pn-bl-input { min-height: 36px; }
.pn-bl-writein-fields .pn-bl-hint { margin: 6px 0 0; font-size: 11px; color: #718096; line-height: 1.4; }
.pn-bl-input.pn-bl-invalid { border-color: #c53030; }
.pn-bl-note-count { font-size: 11px; color: #718096; margin-top: 2px; display: block; }
.pn-bl-consent { font-size: 12px; color: #4a5568; margin: 0 0 12px; line-height: 1.45; }
.pn-bl-banner { display: none; background: #fed7d7; color: #742a2a; border: 1px solid #feb2b2; padding: 8px 12px; border-radius: 4px; font-size: 13px; margin-bottom: 12px; line-height: 1.45; overflow-wrap: anywhere; }
.pn-bl-banner.pn-show { display: block; }
.pn-bl-banner .pn-bl-btn { margin-top: 8px; }
.pn-bl-guidance { display: flex; gap: 8px; background: #ebf8ff; border: 1px solid #bee3f8; color: #2c5282; font-size: 13px; line-height: 1.45; padding: 10px 12px; border-radius: 6px; }
.pn-bl-guidance i { color: #3182ce; margin-top: 2px; flex-shrink: 0; }
.pn-bl-guidance p { margin: 0; min-width: 0; overflow-wrap: break-word; }
.pn-bl-end-sentence { font-size: 14px; color: #2d3748; margin: 0 0 10px; line-height: 1.5; }
.pn-bl-end-note { font-size: 12px; color: #718096; font-style: italic; margin: 0; line-height: 1.45; }
.pn-bl-danger { background: #c53030; border-color: #c53030; color: #fff; }
.pn-bl-danger:hover:not(:disabled) { background: #9b2c2c; }
.pn-bl-danger:disabled { opacity: .6; }

@media (max-width: 700px) {
	.pn-bl-grid { grid-template-columns: 1fr; }
	.pn-bl-col + .pn-bl-col { border-left: none; border-top: 1px solid #e2e8f0; }
}
@media (max-width: 480px) {
	.pn-bl-incoming-row, .pn-bl-row { flex-direction: column; align-items: stretch; }
	.pn-bl-incoming-actions { width: 100%; }
	.pn-bl-incoming-actions .pn-bl-btn, .pn-bl-row > .pn-bl-btn { width: 100%; }
	.pn-bl-incoming-actions .pn-bl-btn { flex: 1 1 0; }
	.pna-notif-actions { flex-basis: 100%; }
	.pn-bl-modal { width: calc(100vw - 24px); max-width: calc(100vw - 24px); }
}
@media (prefers-reduced-motion: reduce) {
	.pn-bl-row { transition: none; }
}

/* Dark mode */
html[data-theme="dark"] .pn-bl-card-head, html[data-theme="dark"] .pn-bl-col + .pn-bl-col { border-color: var(--ork-border); }
html[data-theme="dark"] .pn-bl-card .pn-bl-card-title { color: var(--ork-text); }
html[data-theme="dark"] .pn-bl-card .pn-bl-col-title { color: var(--ork-text-muted); }
html[data-theme="dark"] .pn-bl-incoming { background: rgba(183, 121, 31, .15); border-color: var(--ork-border); }
html[data-theme="dark"] .pn-bl-incoming-head { color: #f6ad55; }
html[data-theme="dark"] .pn-bl-incoming-row { color: var(--ork-text); }
html[data-theme="dark"] .pn-bl-incoming-row + .pn-bl-incoming-row { border-color: rgba(246, 173, 85, .3); }
html[data-theme="dark"] .pn-bl-note-line, html[data-theme="dark"] .pn-bl-hint, html[data-theme="dark"] .pn-bl-empty,
html[data-theme="dark"] .pn-bl-since, html[data-theme="dark"] .pn-bl-note-count, html[data-theme="dark"] .pn-bl-title-reason,
html[data-theme="dark"] .pn-bl-optional, html[data-theme="dark"] .pn-bl-end-note { color: var(--ork-text-muted); }
html[data-theme="dark"] .pn-bl-group-title, html[data-theme="dark"] .pn-bl-title, html[data-theme="dark"] .pn-bl-consent { color: var(--ork-text-secondary); }
html[data-theme="dark"] .pn-bl-add { background: rgba(56, 161, 105, .15); border-color: rgba(56, 161, 105, .35); color: #68d391; }
html[data-theme="dark"] .pn-bl-add:hover { background: rgba(56, 161, 105, .25); }
html[data-theme="dark"] .pn-bl-row { background: var(--ork-bg-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .pn-bl-row-pending { background: transparent; border-left-color: var(--ork-text-muted); }
html[data-theme="dark"] .pn-bl-name { color: var(--ork-link); }
html[data-theme="dark"] .pn-bl-btn { background: var(--ork-bg-secondary); border-color: var(--ork-border); color: var(--ork-text); }
html[data-theme="dark"] .pn-bl-btn-confirm { background: rgba(56, 161, 105, .15); border-color: rgba(56, 161, 105, .35); color: #68d391; }
html[data-theme="dark"] .pn-bl-btn-confirm:hover:not(:disabled) { background: rgba(56, 161, 105, .25); }
html[data-theme="dark"] .pn-bl-btn-decline, html[data-theme="dark"] .pn-bl-btn-end { background: rgba(197, 48, 48, .15); border-color: rgba(197, 48, 48, .35); color: #feb2b2; }
html[data-theme="dark"] .pn-bl-btn-decline:hover:not(:disabled), html[data-theme="dark"] .pn-bl-btn-end:hover:not(:disabled) { background: rgba(197, 48, 48, .3); }
html[data-theme="dark"] .pn-bl-btn-withdraw:hover:not(:disabled) { background: var(--ork-bg-tertiary); }
html[data-theme="dark"] .pn-bl-inline-error { color: #feb2b2; }
html[data-theme="dark"] .pn-bl-modal .pn-modal-title i { color: #b794f4; }
html[data-theme="dark"] .pn-bl-direction legend, html[data-theme="dark"] .pn-bl-direction-opt, html[data-theme="dark"] .pn-bl-field > label,
html[data-theme="dark"] .pn-bl-label, html[data-theme="dark"] .pn-bl-title-option, html[data-theme="dark"] .pn-bl-end-sentence { color: var(--ork-text); }
html[data-theme="dark"] .pn-bl-search-wrap input[type="text"], html[data-theme="dark"] .pn-bl-input { background: var(--ork-bg-secondary); border-color: var(--ork-border); color: var(--ork-text); }
html[data-theme="dark"] #pn-bl-person-results { background: var(--ork-card-bg); border-color: var(--ork-border); box-shadow: 0 6px 20px rgba(0,0,0,.5); }
html[data-theme="dark"] #pn-bl-person-results .kn-ac-item { color: var(--ork-text); }
html[data-theme="dark"] #pn-bl-person-results .kn-ac-item:hover, html[data-theme="dark"] #pn-bl-person-results .kn-ac-item.kn-ac-focused { background: var(--ork-bg-tertiary); }
html[data-theme="dark"] #pn-bl-person-results .kn-ac-item small, html[data-theme="dark"] #pn-bl-person-results .kn-ac-empty { color: var(--ork-text-muted); }
html[data-theme="dark"] .pn-bl-pill { background: var(--ork-bg-tertiary); color: var(--ork-text-secondary); }
html[data-theme="dark"] .pn-bl-titles { background: var(--ork-bg-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .pn-bl-title-group { color: var(--ork-text-muted); }
html[data-theme="dark"] .pn-bl-title-option:hover { background: var(--ork-bg-tertiary); }
html[data-theme="dark"] .pn-bl-title-disabled:hover { background: transparent; }
html[data-theme="dark"] .pn-bl-writein { border-top-color: var(--ork-border); }
html[data-theme="dark"] .pn-bl-sublabel { color: var(--ork-text-secondary); }
html[data-theme="dark"] .pn-bl-writein-fields .pn-bl-hint { color: var(--ork-text-muted); }
html[data-theme="dark"] .pn-bl-input { background: var(--ork-bg-secondary); color: var(--ork-text); border-color: var(--ork-border); }
html[data-theme="dark"] .pn-bl-input.pn-bl-invalid { border-color: #fc8181; }
html[data-theme="dark"] .pn-bl-banner { background: rgba(197, 48, 48, .2); color: #feb2b2; border-color: rgba(197, 48, 48, .4); }
html[data-theme="dark"] .pn-bl-guidance { background: rgba(66, 153, 225, .12); border-color: rgba(66, 153, 225, .35); color: var(--ork-text); }
html[data-theme="dark"] .pn-bl-guidance i { color: #63b3ed; }
/* Flatpickr (start date) in dark mode; the calendar is appended to <body>, above the modal overlay. */
html[data-theme="dark"] .flatpickr-calendar { background: var(--ork-card-bg); border-color: var(--ork-border); box-shadow: 0 4px 16px rgba(0,0,0,.4); }
html[data-theme="dark"] .flatpickr-calendar:before, html[data-theme="dark"] .flatpickr-calendar:after { border-bottom-color: var(--ork-card-bg); border-top-color: var(--ork-card-bg); }
html[data-theme="dark"] .flatpickr-months, html[data-theme="dark"] .flatpickr-month { background: var(--ork-bg-tertiary); color: var(--ork-text); }
html[data-theme="dark"] .flatpickr-months .flatpickr-prev-month svg, html[data-theme="dark"] .flatpickr-months .flatpickr-next-month svg { fill: var(--ork-text-secondary); }
html[data-theme="dark"] .flatpickr-current-month .flatpickr-monthDropdown-months { background: var(--ork-bg-tertiary); color: var(--ork-text); }
html[data-theme="dark"] .flatpickr-current-month input.cur-year { color: var(--ork-text); }
html[data-theme="dark"] .flatpickr-weekdays, html[data-theme="dark"] span.flatpickr-weekday { background: var(--ork-bg-secondary); color: var(--ork-text-muted); }
html[data-theme="dark"] .flatpickr-day { color: var(--ork-text); }
html[data-theme="dark"] .flatpickr-day:hover { background: var(--ork-bg-tertiary); border-color: var(--ork-bg-tertiary); }
html[data-theme="dark"] .flatpickr-day.today { border-color: #63b3ed; }
html[data-theme="dark"] .flatpickr-day.selected, html[data-theme="dark"] .flatpickr-day.selected:hover { background: #2b6cb0; border-color: #2b6cb0; color: #fff; }
html[data-theme="dark"] .flatpickr-day.prevMonthDay, html[data-theme="dark"] .flatpickr-day.nextMonthDay, html[data-theme="dark"] .flatpickr-day.flatpickr-disabled { color: var(--ork-text-lighter, #718096); }
.flatpickr-calendar { z-index: 10200; }
</style>
<script>
window.PnBeltline = {
	uir: <?= json_encode(UIR) ?>,
	playerId: <?= (int)($Player['MundaneId'] ?? 0) ?>,
	parkId: <?= (int)($Player['ParkId'] ?? 0) ?>,
	labels: <?= json_encode($BeltlineLabels ?? []) ?>,
	peerages: <?= json_encode($ProtegePeerages ?? []) ?>,
	myRanks: <?= json_encode($BeltlineMyRanks ?? []) ?>
};
</script>
<script>
(function () {
	if (!window.PnConfig || !PnConfig.isOwnProfile || !window.PnBeltline) return;
	var B = window.PnBeltline;
	var NET_ERR = "That didn't go through. Please try again.";
	var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

	function gid(id) { return document.getElementById(id); }
	function mk(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) e.className = cls;
		if (text != null) e.textContent = text;
		return e;
	}
	function pick(o, a, b) { return (o && o[a] !== undefined) ? o[a] : (o ? o[b] : undefined); }
	function statusOf(r) { var s = pick(r, 'status', 'Status'); return s === undefined ? 1 : Number(s); }
	function live(msg) { var l = gid('pn-bl-live'); if (l) { l.textContent = ''; setTimeout(function () { l.textContent = msg; }, 30); } }
	function sinceText(d) {
		if (!d || d === '0000-00-00') return '';
		var p = String(d).split('-'), m = parseInt(p[1], 10) - 1;
		var mo = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
		return (m >= 0 && m < 12 && p[0]) ? mo[m] + ' ' + p[0] : '';
	}
	function labelFor(peerage, key) { var l = B.labels && B.labels[peerage]; return (l && l[key]) || peerage; }

	// Status-code messages that replace the server's terse text. 5 = not signed in.
	var STATUS_MSG = { 5: 'You were signed out (perhaps by signing in somewhere else). Please sign in again, then try once more.' };
	// A replaced session answers with a redirect to an HTML Login page, not JSON: read
	// that as status 5 so the sign-in-again message shows instead of the generic error.
	// Any other non-JSON answer rejects, which callers show as NET_ERR.
	function readJson(res) {
		var type = (res.headers && res.headers.get('content-type')) || '';
		if (type.indexOf('json') === -1) {
			if (res.redirected || /[?&\/]Login/i.test(res.url || '')) return { status: 5, error: STATUS_MSG[5] };
			throw new Error('not json');
		}
		return res.json().then(function (r) {
			if (r && statusOf(r) === 5) { r.status = 5; r.error = STATUS_MSG[5]; delete r.Status; delete r.Error; }
			return r;
		});
	}
	function post(url, data) {
		var fd = new FormData();
		if (data) Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
		return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' }).then(readJson);
	}

	// ---------- modals ----------
	var openStack = [];
	function focusables(root) {
		return Array.prototype.filter.call(root.querySelectorAll('a[href],button,input,textarea,select,[tabindex]'), function (e) {
			return !e.disabled && e.type !== 'hidden' && e.tabIndex >= 0 && e.offsetParent !== null;
		});
	}
	function openModal(overlay, focusEl, opener) {
		overlay._blOpener = opener || document.activeElement;
		overlay.classList.add('pn-open');
		openStack.push(overlay);
		setTimeout(function () { if (focusEl) focusEl.focus(); }, 40);
	}
	function closeModal(overlay, restore) {
		overlay.classList.remove('pn-open');
		openStack = openStack.filter(function (o) { return o !== overlay; });
		var back = restore || overlay._blOpener;
		if (back && document.body.contains(back) && back.focus) back.focus();
	}
	document.addEventListener('keydown', function (e) {
		var top = openStack[openStack.length - 1];
		if (!top) return;
		if (e.key === 'Escape') {
			var res = gid('pn-bl-person-results');
			if (top.id === 'pn-bl-add-overlay' && res && res.classList.contains('kn-ac-open')) { closeResults(); return; }
			e.preventDefault();
			closeModal(top);
		} else if (e.key === 'Tab') {
			var f = focusables(top);
			if (!f.length) return;
			var first = f[0], last = f[f.length - 1];
			if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
			else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
		}
	});
	['pn-bl-add-overlay', 'pn-bl-end-overlay'].forEach(function (id) {
		var o = gid(id);
		if (o) o.addEventListener('mousedown', function (e) { if (e.target === o) closeModal(o); });
	});

	// ---------- card DOM helpers ----------
	function colFor(otherIs) { return gid(otherIs === 'peer' ? 'pn-bl-col-peers' : 'pn-bl-col-associates'); }
	function refreshCol(col) {
		if (!col) return;
		Array.prototype.forEach.call(col.querySelectorAll('.pn-bl-group'), function (g) {
			if (!g.querySelector('.pn-bl-row')) g.parentNode.removeChild(g);
		});
		var empty = col.querySelector('.pn-bl-empty');
		if (empty) empty.hidden = !!col.querySelector('.pn-bl-row');
	}
	function groupIn(col, peerage) {
		var groups = col.querySelectorAll('.pn-bl-group');
		var idx = B.peerages.indexOf(peerage); if (idx < 0) idx = 99;
		var before = null;
		for (var i = 0; i < groups.length; i++) {
			if (groups[i].getAttribute('data-peerage') === peerage) return groups[i].querySelector('.pn-bl-list');
			var gi = B.peerages.indexOf(groups[i].getAttribute('data-peerage')); if (gi < 0) gi = 99;
			if (!before && gi > idx) before = groups[i];
		}
		var g = mk('div', 'pn-bl-group');
		g.setAttribute('data-peerage', peerage);
		g.appendChild(mk('div', 'pn-bl-group-title', labelFor(peerage, col.getAttribute('data-direction') === 'peer' ? 'to' : 'many')));
		var ul = mk('ul', 'pn-bl-list');
		g.appendChild(ul);
		if (before) col.insertBefore(g, before);
		else col.insertBefore(g, col.querySelector('.pn-bl-empty'));
		return ul;
	}
	function confirmedRow(otherIs, a) {
		var peer = otherIs === 'peer';
		var otherId = peer ? pick(a, 'PeerId', 'RecipientId') : pick(a, 'RecipientId', 'PeerId');
		var li = mk('li', 'pn-bl-row');
		li.setAttribute('data-awards-id', String(a.AwardsId));
		var main = mk('div', 'pn-bl-row-main');
		var link = mk('a', 'pn-bl-name', a.Persona);
		link.href = B.uir + 'Player/profile/' + otherId;
		main.appendChild(link);
		main.appendChild(mk('span', 'pn-bl-title', a.TitleName));
		var s = sinceText(a.Date);
		if (s) main.appendChild(mk('span', 'pn-bl-since', 'Since ' + s));
		li.appendChild(main);
		var b = mk('button', 'pn-bl-btn pn-bl-btn-end', peer ? 'Relinquish' : 'Release');
		b.type = 'button';
		b.setAttribute('data-bl-action', peer ? 'relinquish' : 'release');
		b.setAttribute('data-awards-id', String(a.AwardsId));
		b.setAttribute('data-persona', a.Persona);
		b.setAttribute('data-title', a.TitleName);
		b.setAttribute('aria-label', peer ? 'Relinquish your ' + a.TitleName + ' belt to ' + a.Persona : 'Release ' + a.Persona + ' as your ' + a.TitleName);
		li.appendChild(b);
		return li;
	}
	function pendingRow(r) {
		var li = mk('li', 'pn-bl-row pn-bl-row-pending');
		li.setAttribute('data-request-id', String(r.RequestId));
		var main = mk('div', 'pn-bl-row-main');
		var nm = mk('span', 'pn-bl-name');
		var ic = mk('i', 'fas fa-hourglass-half'); ic.setAttribute('aria-hidden', 'true');
		nm.appendChild(ic);
		nm.appendChild(document.createTextNode(' ' + r.OtherPersona));
		main.appendChild(nm);
		if (r.TitleName) main.appendChild(mk('span', 'pn-bl-title', r.TitleName));
		main.appendChild(mk('span', 'pn-bl-since', 'Awaiting their confirmation \u00b7 sent just now'));
		li.appendChild(main);
		var b = mk('button', 'pn-bl-btn pn-bl-btn-withdraw', 'Withdraw');
		b.type = 'button';
		b.setAttribute('data-bl-action', 'withdraw');
		b.setAttribute('data-request-id', String(r.RequestId));
		b.setAttribute('aria-label', 'Withdraw your request to ' + r.OtherPersona);
		li.appendChild(b);
		return li;
	}
	function removeEl(el, done) {
		var col = el.closest ? el.closest('.pn-bl-col') : null;
		function fin() { if (el.parentNode) el.parentNode.removeChild(el); refreshCol(col); if (done) done(); }
		if (reduceMotion) { fin(); return; }
		el.classList.add('pn-bl-fading');
		setTimeout(fin, 260);
	}
	function dropIncomingRow(rid) {
		var row = document.querySelector('.pn-bl-incoming-row[data-request-id="' + rid + '"]');
		if (row && row.parentNode) row.parentNode.removeChild(row);
		var list = gid('pn-bl-incoming-list'), band = gid('pn-bl-incoming');
		if (list && band) {
			var n = list.querySelectorAll('.pn-bl-incoming-row').length;
			var c = gid('pn-bl-incoming-count'); if (c) c.textContent = String(n);
			if (!n) band.parentNode.removeChild(band);
		}
	}
	function settleNotification(rid, text) {
		Array.prototype.forEach.call(document.querySelectorAll('.pna-notif-actions [data-request-id="' + rid + '"]'), function (btn) {
			var box = btn.closest('.pna-notif-actions');
			var li = btn.closest('.pna-notif-item');
			if (box && box.parentNode) {
				var res = mk('span', 'pna-notif-result', text);
				box.parentNode.replaceChild(res, box);
			}
			if (li) li.classList.remove('pna-notif-actionable');
		});
	}

	// ---------- confirm / decline / withdraw ----------
	function resolveRequest(btn) {
		var action = btn.getAttribute('data-bl-action');
		var rid = btn.getAttribute('data-request-id');
		var inBanner = !!btn.closest('#pn-bl-add-banner');
		var all = Array.prototype.slice.call(document.querySelectorAll('[data-bl-action][data-request-id="' + rid + '"]'));
		var host = btn.parentNode;
		var prevErr = host.parentNode && host.parentNode.querySelector ? host.parentNode.querySelector('.pn-bl-inline-error') : null;
		if (prevErr && prevErr.parentNode) prevErr.parentNode.removeChild(prevErr);
		all.forEach(function (b) { b.disabled = true; });
		function reenable() { all.forEach(function (b) { b.disabled = false; }); }
		function inlineError(msg) {
			if (inBanner) { setBanner('pn-bl-add-banner', msg); return; }
			var p = mk('div', 'pn-bl-inline-error', msg);
			p.setAttribute('role', 'alert');
			(host.parentNode || host).appendChild(p);
		}
		post(B.uir + 'BeltlineAjax/' + action + '/' + encodeURIComponent(rid)).then(function (r) {
			var code = pick(r, 'code', 'Code');
			if (statusOf(r) !== 0) {
				if (code === 'not_open' || code === 'not_found') {
					settleNotification(rid, 'This request is no longer open.');
					dropIncomingRow(rid);
					var pr = document.querySelector('.pn-bl-row-pending[data-request-id="' + rid + '"]');
					if (pr) removeEl(pr);
					if (inBanner) setBanner('pn-bl-add-banner', 'This request is no longer open.');
					live('This request is no longer open.');
					return;
				}
				reenable();
				inlineError(pick(r, 'error', 'Error') || NET_ERR);
				return;
			}
			if (action === 'withdraw') {
				var wrow = document.querySelector('.pn-bl-row-pending[data-request-id="' + rid + '"]');
				if (wrow) removeEl(wrow);
				live('Request withdrawn.');
				return;
			}
			var persona = '';
			var inc = document.querySelector('.pn-bl-incoming-row[data-request-id="' + rid + '"] .pn-bl-btn-confirm');
			var aria = btn.getAttribute('aria-label') || '';
			var m = aria.match(/^(?:Confirm|Decline) (.*?)(?: as your .*|'s request)$/);
			persona = m ? m[1] : '';
			if (!persona && inc) { var m2 = (inc.getAttribute('aria-label') || '').match(/^Confirm (.*?) as your /); persona = m2 ? m2[1] : ''; }
			settleNotification(rid, action === 'confirm' ? 'Confirmed.' : 'Declined.');
			dropIncomingRow(rid);
			if (action === 'confirm') {
				var assoc = pick(r, 'association', 'Association');
				var otherIs = pick(r, 'otherIs', 'OtherIs');
				if (assoc && assoc.AwardsId && (otherIs === 'peer' || otherIs === 'associate')) {
					var col = colFor(otherIs);
					if (col) {
						var ul = groupIn(col, assoc.Peerage || '');
						ul.appendChild(confirmedRow(otherIs, assoc));
						refreshCol(col);
					}
				}
				if (inBanner) closeModal(gid('pn-bl-add-overlay'));
				live(persona ? 'Confirmed ' + persona + '.' : 'Confirmed.');
			} else {
				live('Declined.');
			}
		}).catch(function () {
			reenable();
			inlineError(NET_ERR);
		});
	}

	// ---------- Add modal ----------
	var addOverlay = gid('pn-bl-add-overlay');
	var personIn = gid('pn-bl-person'), personId = gid('pn-bl-person-id'), results = gid('pn-bl-person-results');
	var titlesBox = gid('pn-bl-titles'), dateIn = gid('pn-bl-date'), noteIn = gid('pn-bl-note'), noteCount = gid('pn-bl-note-count');
	var consent = gid('pn-bl-add-consent'), submitBtn = gid('pn-bl-add-submit');
	var dateFp = null, searchTimer = null, searchAbort = null, optSeq = 0, picked = null, activeIdx = -1;
	var CONSENT_DEFAULT = 'They will be asked to confirm. Nothing shows on either profile until they do.';

	function setBanner(id, msg) {
		var b = gid(id);
		if (!b) return;
		b.textContent = msg || '';
		b.classList.toggle('pn-show', !!msg);
	}
	function direction() {
		var r = addOverlay.querySelector('input[name="pn-bl-direction"]:checked');
		return r ? r.value : 'associate';
	}
	var wi = gid('pn-bl-writein'), wiRadio = gid('pn-bl-writein-radio'), wiFields = gid('pn-bl-writein-fields');
	var wiName = gid('pn-bl-custom-name'), wiCount = gid('pn-bl-custom-count'), wiRank = gid('pn-bl-custom-rank'), wiHelp = gid('pn-bl-custom-help');
	var wiMin = 3, wiMax = 60, wiRe = /^[\p{L}\p{M}0-9 \-'\u2019.,&]+$/u, wiHelpDefault = wiHelp ? wiHelp.textContent : '';
	function chosenTitle() { return addOverlay.querySelector('input[name="pn-bl-title"]:checked'); }
	function customMode() { var t = chosenTitle(); return !!(t && t.value === '__custom'); }
	function customValid() {
		var v = wiName.value.trim();
		return v.length >= wiMin && v.length <= wiMax && wiRe.test(v) && !/[\u{10000}-\u{10FFFF}]/u.test(v) && wiRank.value !== '';
	}
	function updateSubmit() {
		var t = chosenTitle();
		submitBtn.disabled = !(picked && t && dateIn && dateIn.value && (t.value !== '__custom' || customValid()));
	}
	function syncWritein() {
		wiFields.hidden = !customMode();
		wiName.classList.remove('pn-bl-invalid');
		updateSubmit();
	}
	function hideWritein() {
		wi.hidden = true; wiFields.hidden = true;
		wiRadio.checked = false; wiName.value = ''; wiCount.textContent = '0 / ' + wiMax;
		wiRank.textContent = ''; wiHelp.textContent = wiHelpDefault;
		wiName.classList.remove('pn-bl-invalid');
	}
	function renderWritein(ca) {
		hideWritein();
		if (!ca || !ca.available) return;
		var ranks = ca.ranks || [];
		if (!ranks.length) return;
		wiMin = Number(ca.minLength) || 3; wiMax = Number(ca.maxLength) || 60;
		wiName.maxLength = wiMax; wiCount.textContent = '0 / ' + wiMax;
		var first = null, reasons = [];
		ranks.forEach(function (rk) {
			var o = document.createElement('option');
			o.value = rk.Peerage;
			o.textContent = rk.Label || labelFor(rk.Peerage, 'one');
			if (rk.Allowed === false) {
				o.disabled = true;
				if (rk.Reason) reasons.push((rk.Label || rk.Peerage) + ': ' + rk.Reason);
			} else if (!first) first = o;
			wiRank.appendChild(o);
		});
		if (!first) { return; }
		first.selected = true;
		if (reasons.length) wiHelp.textContent = wiHelpDefault + ' Unavailable: ' + reasons.join(' ');
		wi.hidden = false;
	}
	function titlesHint(text) {
		titlesBox.textContent = '';
		titlesBox.appendChild(mk('p', 'pn-bl-hint', text));
	}
	function closeResults() {
		results.classList.remove('kn-ac-open');
		results.textContent = '';
		personIn.setAttribute('aria-expanded', 'false');
		personIn.removeAttribute('aria-activedescendant');
		activeIdx = -1;
	}
	function resetAdd(dir) {
		var radios = addOverlay.querySelectorAll('input[name="pn-bl-direction"]');
		Array.prototype.forEach.call(radios, function (r) { r.checked = (r.value === dir); });
		personIn.value = ''; personId.value = ''; picked = null; optSeq++;
		closeResults();
		titlesHint('Pick a person to see the titles available.');
		hideWritein();
		if (dateFp) dateFp.clear(); else if (dateIn) dateIn.value = '';
		noteIn.value = ''; noteCount.textContent = '0 / 400';
		consent.textContent = CONSENT_DEFAULT;
		setBanner('pn-bl-add-banner', '');
		submitBtn.disabled = true;
		submitBtn.textContent = 'Send request';
	}
	function renderTitles(titles) {
		titlesBox.textContent = '';
		if (!titles.length) { titlesHint('No titles are available.'); return; }
		var byP = {};
		titles.forEach(function (t) { (byP[t.Peerage] = byP[t.Peerage] || []).push(t); });
		var order = B.peerages.filter(function (p) { return byP[p]; });
		Object.keys(byP).forEach(function (p) { if (order.indexOf(p) < 0) order.push(p); });
		order.forEach(function (p) {
			titlesBox.appendChild(mk('div', 'pn-bl-title-group', labelFor(p, 'one')));
			byP[p].forEach(function (t) {
				var lab = mk('label', 'pn-bl-title-option');
				var inp = document.createElement('input');
				inp.type = 'radio'; inp.name = 'pn-bl-title'; inp.value = String(t.KingdomAwardId);
				var text = t.Label + (t.IsAlias ? ' (counts as ' + t.CountsAs + ')' : '');
				lab.appendChild(inp);
				lab.appendChild(mk('span', null, text));
				if (t.Allowed === false) {
					inp.disabled = true;
					lab.classList.add('pn-bl-title-disabled');
					if (t.Reason) {
						lab.setAttribute('data-tip', t.Reason);
						lab.appendChild(mk('span', 'pn-bl-title-reason', t.Reason));
					}
				} else {
					inp.addEventListener('change', updateSubmit);
				}
				titlesBox.appendChild(lab);
			});
		});
	}
	function loadOptions() {
		if (!picked) return;
		var seq = ++optSeq;
		setBanner('pn-bl-add-banner', '');
		titlesHint('Loading\u2026');
		hideWritein();
		submitBtn.disabled = true;
		var url = B.uir + 'BeltlineAjax/options&OtherIs=' + encodeURIComponent(direction()) + '&OtherId=' + encodeURIComponent(picked.id);
		fetch(url, { credentials: 'same-origin' }).then(readJson).then(function (r) {
			if (seq !== optSeq) return;
			if (statusOf(r) !== 0) { titlesHint(''); setBanner('pn-bl-add-banner', pick(r, 'error', 'Error') || NET_ERR); return; }
			var blocked = pick(r, 'blocked', 'Blocked');
			if (blocked) { titlesHint('No titles can be requested.'); setBanner('pn-bl-add-banner', blocked); return; }
			renderTitles(pick(r, 'titles', 'Titles') || []);
			renderWritein(pick(r, 'customAlias', 'CustomAlias'));
			updateSubmit();
		}).catch(function () {
			if (seq !== optSeq) return;
			titlesHint(''); setBanner('pn-bl-add-banner', NET_ERR);
		});
	}
	function pickPerson(id, name) {
		picked = { id: id, name: name };
		personIn.value = name; personId.value = String(id);
		consent.textContent = name + ' will be asked to confirm. Nothing shows on either profile until they do.';
		closeResults();
		loadOptions();
	}
	function paintResults(list) {
		results.textContent = '';
		activeIdx = -1;
		if (!list.length) results.appendChild(mk('div', 'kn-ac-empty', 'No matching players.'));
		list.forEach(function (p, i) {
			var it = mk('div', 'kn-ac-item');
			it.id = 'pn-bl-ac-' + i;
			it.setAttribute('role', 'option');
			it.setAttribute('data-id', String(p.MundaneId));
			it.setAttribute('data-name', p.Persona || '');
			it.appendChild(document.createTextNode(p.Persona || ''));
			if (p.KAbbr || p.PAbbr) it.appendChild(mk('small', null, '(' + (p.KAbbr || '') + ':' + (p.PAbbr || '') + ')'));
			if (p.Active === 0 || p.Active === '0') it.appendChild(mk('span', 'pn-bl-pill', 'Inactive'));
			it.addEventListener('mousedown', function (e) { e.preventDefault(); pickPerson(Number(p.MundaneId), p.Persona || ''); });
			results.appendChild(it);
		});
		results.classList.add('kn-ac-open');
		personIn.setAttribute('aria-expanded', 'true');
		if (typeof tnPositionAcFixed === 'function') tnPositionAcFixed(personIn, results);
	}
	function search(term) {
		if (searchAbort) searchAbort.abort();
		searchAbort = (typeof AbortController !== 'undefined') ? new AbortController() : null;
		var url = B.uir + 'ParkAjax/park/' + B.parkId + '/playersearch&scope=all&prioritize=1&include_inactive=1&q=' + encodeURIComponent(term);
		fetch(url, { credentials: 'same-origin', signal: searchAbort ? searchAbort.signal : undefined })
			.then(function (res) { return res.json(); })
			.then(function (rows) {
				if (personIn.value.trim() !== term) return;
				var list = (Array.isArray(rows) ? rows : []).filter(function (p) { return Number(p.MundaneId) !== Number(B.playerId); });
				paintResults(list);
			}).catch(function (err) { if (!err || err.name !== 'AbortError') closeResults(); });
	}
	function moveActive(delta) {
		var items = results.querySelectorAll('.kn-ac-item');
		if (!items.length) return;
		if (activeIdx >= 0) items[activeIdx].classList.remove('kn-ac-focused');
		activeIdx = (activeIdx + delta + items.length) % items.length;
		items[activeIdx].classList.add('kn-ac-focused');
		personIn.setAttribute('aria-activedescendant', items[activeIdx].id);
		if (items[activeIdx].scrollIntoView) items[activeIdx].scrollIntoView({ block: 'nearest' });
	}
	if (addOverlay) {
		personIn.addEventListener('input', function () {
			if (picked) {
				picked = null; personId.value = ''; optSeq++;
				titlesHint('Pick a person to see the titles available.');
				consent.textContent = CONSENT_DEFAULT;
				setBanner('pn-bl-add-banner', '');
				updateSubmit();
			}
			clearTimeout(searchTimer);
			var term = personIn.value.trim();
			if (term.length < 2) { if (searchAbort) searchAbort.abort(); closeResults(); return; }
			searchTimer = setTimeout(function () { search(term); }, 250);
		});
		personIn.addEventListener('keydown', function (e) {
			var open = results.classList.contains('kn-ac-open');
			if (e.key === 'ArrowDown') { if (open) { e.preventDefault(); moveActive(1); } }
			else if (e.key === 'ArrowUp') { if (open) { e.preventDefault(); moveActive(-1); } }
			else if (e.key === 'Enter') {
				if (open && activeIdx >= 0) {
					e.preventDefault();
					var it = results.querySelectorAll('.kn-ac-item')[activeIdx];
					if (it) pickPerson(Number(it.getAttribute('data-id')), it.getAttribute('data-name'));
				}
			}
		});
		personIn.addEventListener('blur', function () { setTimeout(closeResults, 150); });
		window.addEventListener('resize', function () { if (results.classList.contains('kn-ac-open') && typeof tnPositionAcFixed === 'function') tnPositionAcFixed(personIn, results); });
		Array.prototype.forEach.call(addOverlay.querySelectorAll('input[name="pn-bl-direction"]'), function (r) {
			r.addEventListener('change', function () { if (picked) loadOptions(); });
		});
		wiRadio.addEventListener('change', function () { syncWritein(); if (customMode()) wiName.focus(); });
		titlesBox.addEventListener('change', syncWritein);
		wiName.addEventListener('input', function () {
			wiCount.textContent = wiName.value.length + ' / ' + wiMax;
			wiName.classList.remove('pn-bl-invalid');
			updateSubmit();
		});
		wiRank.addEventListener('change', updateSubmit);
		noteIn.addEventListener('input', function () { noteCount.textContent = noteIn.value.length + ' / 400'; });
		if (dateIn && typeof flatpickr !== 'undefined') {
			dateFp = flatpickr(dateIn, {
				dateFormat: 'Y-m-d', altInput: true, altFormat: 'F j, Y',
				minDate: '1983-01-01', maxDate: 'today', onChange: updateSubmit
			});
		} else if (dateIn) {
			dateIn.addEventListener('input', updateSubmit);
		}
		gid('pn-bl-add-close').addEventListener('click', function () { closeModal(addOverlay); });
		gid('pn-bl-add-cancel').addEventListener('click', function () { closeModal(addOverlay); });
		submitBtn.addEventListener('click', function () {
			var t = chosenTitle();
			if (!picked || !t || !dateIn.value) return;
			setBanner('pn-bl-add-banner', '');
			submitBtn.disabled = true;
			submitBtn.textContent = 'Sending\u2026';
			var otherIs = direction();
			var body = { OtherIs: otherIs, OtherId: picked.id, Date: dateIn.value, Note: noteIn.value };
			if (t.value === '__custom') {
				body.CustomName = wiName.value.trim();
				body.AliasPeerage = wiRank.value;
			} else {
				body.KingdomAwardId = t.value;
			}
			post(B.uir + 'BeltlineAjax/request', body).then(function (r) {
				submitBtn.textContent = 'Send request';
				if (statusOf(r) !== 0) {
					submitBtn.disabled = false;
					var msg = pick(r, 'error', 'Error') || NET_ERR;
					setBanner('pn-bl-add-banner', msg);
					var code = pick(r, 'code', 'Code'), rid = pick(r, 'requestId', 'RequestId');
					if (code === 'bad_custom_name') { wiName.classList.add('pn-bl-invalid'); wiName.focus(); }
					if (code === 'incoming_exists' && rid) {
						var b = mk('button', 'pn-bl-btn pn-bl-btn-confirm', 'Confirm theirs');
						b.type = 'button';
						b.setAttribute('data-bl-action', 'confirm');
						b.setAttribute('data-request-id', String(rid));
						gid('pn-bl-add-banner').appendChild(document.createElement('br'));
						gid('pn-bl-add-banner').appendChild(b);
					}
					return;
				}
				var req = pick(r, 'request', 'Request') || {};
				var col = colFor(req.OtherIs || otherIs);
				if (col && req.RequestId) {
					groupIn(col, req.Peerage || '').appendChild(pendingRow(req));
					refreshCol(col);
				}
				var opener = addOverlay._blOpener;
				closeModal(addOverlay, opener);
				live('Request sent to ' + (picked ? picked.name : (req.OtherPersona || '')) + '.');
			}).catch(function () {
				submitBtn.textContent = 'Send request';
				submitBtn.disabled = false;
				setBanner('pn-bl-add-banner', NET_ERR);
			});
		});
	}
	function openAdd(btn) {
		resetAdd(btn.getAttribute('data-direction') === 'peer' ? 'peer' : 'associate');
		openModal(addOverlay, personIn, btn);
	}

	// ---------- Relinquish / Release modal ----------
	var endOverlay = gid('pn-bl-end-overlay'), endAwardsId = 0, endAction = '';
	function bold(parent, text) { var s = document.createElement('strong'); s.textContent = text; parent.appendChild(s); }
	function openEnd(btn) {
		endAction = btn.getAttribute('data-bl-action');
		endAwardsId = parseInt(btn.getAttribute('data-awards-id'), 10) || 0;
		var persona = btn.getAttribute('data-persona') || '', title = btn.getAttribute('data-title') || '';
		var relinquish = endAction === 'relinquish';
		gid('pn-bl-end-title').textContent = relinquish ? 'Relinquish your belt' : 'Release your associate';
		var s = gid('pn-bl-end-sentence'); s.textContent = '';
		if (relinquish) {
			s.appendChild(document.createTextNode('Relinquish your ')); bold(s, title);
			s.appendChild(document.createTextNode(' belt to ')); bold(s, persona); s.appendChild(document.createTextNode('?'));
		} else {
			s.appendChild(document.createTextNode('Release ')); bold(s, persona);
			s.appendChild(document.createTextNode(' as your ')); bold(s, title); s.appendChild(document.createTextNode('?'));
		}
		gid('pn-bl-end-note').textContent = 'This is recorded as a revocation, with your name and today\u2019s date. It comes off both profiles and the Beltline Explorer, and ' + persona + ' will be told. A park or kingdom officer can restore it.';
		var c = gid('pn-bl-end-confirm'); c.textContent = relinquish ? 'Relinquish' : 'Release'; c.disabled = false;
		setBanner('pn-bl-end-banner', '');
		openModal(endOverlay, gid('pn-bl-end-cancel'), btn);
	}
	if (endOverlay) {
		gid('pn-bl-end-close').addEventListener('click', function () { closeModal(endOverlay); });
		gid('pn-bl-end-cancel').addEventListener('click', function () { closeModal(endOverlay); });
		gid('pn-bl-end-confirm').addEventListener('click', function () {
			var c = gid('pn-bl-end-confirm');
			if (!endAwardsId) return;
			c.disabled = true;
			setBanner('pn-bl-end-banner', '');
			var action = endAction;
			post(B.uir + 'BeltlineAjax/end/' + endAwardsId).then(function (r) {
				if (statusOf(r) !== 0) { c.disabled = false; setBanner('pn-bl-end-banner', pick(r, 'error', 'Error') || NET_ERR); return; }
				var row = document.querySelector('.pn-bl-row[data-awards-id="' + endAwardsId + '"]');
				var col = row ? row.closest('.pn-bl-col') : null;
				var add = col ? col.querySelector('.pn-bl-add') : null;
				closeModal(endOverlay, add || document.body);
				if (row) removeEl(row);
				live(action === 'relinquish' ? 'Relinquished.' : 'Released.');
			}).catch(function () { c.disabled = false; setBanner('pn-bl-end-banner', NET_ERR); });
		});
	}

	// ---------- one delegated handler ----------
	document.addEventListener('click', function (e) {
		var btn = e.target.closest ? e.target.closest('[data-bl-action]') : null;
		if (!btn || btn.disabled) return;
		switch (btn.getAttribute('data-bl-action')) {
			case 'add': if (addOverlay) openAdd(btn); break;
			case 'confirm': case 'decline': case 'withdraw': resolveRequest(btn); break;
			case 'relinquish': case 'release': if (endOverlay) openEnd(btn); break;
		}
	});
})();
</script>
