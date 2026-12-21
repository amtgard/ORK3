/* Digital waivers on the player profile: waiver QR dialog.
 * Needs window.PnWaiver = {mid, qrUrl, syncUrl, checkUrl, openIntent, state} (Playernew_index.tpl). Every server string is written as text, never as HTML. */
(function () {
	'use strict';
	var cfg = window.PnWaiver;
	if (!cfg) return;

	function gid(id) { return document.getElementById(id); }
	function show(id, on) { var e = gid(id); if (e) e.style.display = on ? '' : 'none'; }

	/* ---- QR dialog ---- */
	var qrGen = 0;
	function qrError(msg) {
		var e = gid('pn-wv-qr-error');
		if (!e) return;
		e.textContent = msg || '';
		e.style.display = msg ? '' : 'none';
	}
	function openQr() {
		var ov = gid('pn-wv-qr-overlay');
		if (!ov) return;
		var mine = ++qrGen;
		ov.classList.add('pn-open');
		document.body.style.overflow = 'hidden';
		qrError('');
		show('pn-wv-qr-live', false);
		show('pn-wv-qr-loading', true);
		fetch(cfg.qrUrl, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
			.then(function (r) { return r.json(); })
			.then(function (r) {
				if (mine !== qrGen) return;
				show('pn-wv-qr-loading', false);
				if (r && r.status === 0 && r.data) {
					gid('pn-wv-qr-img').src = 'data:image/png;base64,' + r.data;
					var exp = gid('pn-wv-qr-expiry');
					exp.textContent = r.expires_at ? 'This code works until ' + r.expires_at + '.' : '';
					show('pn-wv-qr-live', true);
				} else {
					qrError((r && r.error) ? r.error : 'Could not generate a code. Please try again.');
				}
			})
			.catch(function () {
				if (mine !== qrGen) return;
				show('pn-wv-qr-loading', false);
				qrError('Could not reach the server. Please try again.');
			});
	}
	function closeQr() {
		qrGen++;
		var img = gid('pn-wv-qr-img');
		if (img) img.removeAttribute('src');
		var ov = gid('pn-wv-qr-overlay');
		if (ov) { ov.classList.remove('pn-open'); document.body.style.overflow = ''; }
	}
	function printQr() {
		var img = gid('pn-wv-qr-img');
		if (!img || !img.getAttribute('src')) return;
		var w = window.open('', '_blank', 'width=420,height=560');
		if (!w) { qrError('Allow pop-ups to print the code.'); return; }
		var d = w.document;
		d.title = 'Waiver QR';
		var h = d.createElement('h2');
		h.textContent = 'Scan to sign your waiver';
		var i = d.createElement('img');
		i.src = img.src; i.width = 300; i.height = 300; i.alt = 'Waiver QR code';
		var p = d.createElement('p');
		p.textContent = gid('pn-wv-qr-expiry').textContent;
		d.body.style.cssText = 'font-family:sans-serif;text-align:center;padding:24px';
		d.body.appendChild(h); d.body.appendChild(i); d.body.appendChild(p);
		i.onload = function () { w.focus(); w.print(); };
	}

	/* ---- Officer: Sync now ---- */
	function postJson(url) {
		return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
			.then(function (r) { return r.json(); });
	}
	function syncNow(btn) {
		if (!cfg.syncUrl || btn.disabled) return;
		var err = document.querySelector('.pn-wv-error');
		var out = document.querySelector('.pn-wv-sync-result');
		function setErr(msg) { if (err) { err.textContent = msg || ''; err.style.display = msg ? '' : 'none'; } }
		setErr('');
		btn.disabled = true;
		postJson(cfg.syncUrl).then(function (r) {
			if (!r || r.status !== 0) { btn.disabled = false; setErr((r && r.error) || 'Sync failed. Please try again.'); return; }
			var lines = (r.changes || []).map(function (c) { return String(c); });
			if (!lines.length) lines = ['Already up to date.'];
			if (out) { out.textContent = lines.join('\n'); out.style.display = ''; }
			setTimeout(function () { window.location.reload(); }, 1800);
		}).catch(function () { btn.disabled = false; setErr('Could not reach the server. Please try again.'); });
	}

	/* ---- Own profile: one check after a sign-in trip to the provider ---- */
	if (cfg.checkUrl && cfg.openIntent && cfg.state !== 'active') {
		postJson(cfg.checkUrl).then(function (r) {
			if (r && r.status === 0 && r.ingested > 0) window.location.reload();
		}).catch(function () { /* silent: the next page load checks again */ });
	}

	document.addEventListener('click', function (e) {
		var t = e.target;
		if (!t || !t.closest) return;
		var sb = t.closest('.pn-wv-sync-btn');
		if (sb) { e.preventDefault(); syncNow(sb); return; }
		if (t.closest('.pn-wv-qr-btn')) { e.preventDefault(); openQr(); return; }
		if (t.closest('#pn-wv-qr-close-btn, #pn-wv-qr-close')) { closeQr(); return; }
		if (t.closest('#pn-wv-qr-print')) { printQr(); return; }
		if (t.id === 'pn-wv-qr-overlay') { closeQr(); return; }
	});

	document.addEventListener('keydown', function (e) {
		var ov = gid('pn-wv-qr-overlay');
		if (e.key === 'Escape' && ov && ov.classList.contains('pn-open')) closeQr();
	});
})();
