/* Digital waivers on the player profile: waiver QR dialog and officer approve / reject.
 * Needs window.PnWaiver = {mid, qrUrl, approveUrl, rejectUrl} (Playernew_index.tpl) and the
 * pnConfirm dialog from revised.js. Every server string is written as text, never as HTML. */
(function () {
	'use strict';
	var cfg = window.PnWaiver;
	if (!cfg) return;

	function gid(id) { return document.getElementById(id); }
	function show(id, on) { var e = gid(id); if (e) e.style.display = on ? '' : 'none'; }

	function postJson(url, data) {
		var body = new URLSearchParams();
		Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
		return fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		}).then(function (r) { return r.json(); });
	}

	function showCardError(card, msg) {
		var e = card && card.querySelector('.pn-wv-error');
		if (!e) return;
		e.textContent = msg || '';
		e.style.display = msg ? '' : 'none';
	}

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

	document.addEventListener('click', function (e) {
		var t = e.target;
		if (!t || !t.closest) return;
		if (t.closest('.pn-wv-qr-btn')) { e.preventDefault(); openQr(); return; }
		if (t.closest('#pn-wv-qr-close-btn, #pn-wv-qr-close')) { closeQr(); return; }
		if (t.closest('#pn-wv-qr-print')) { printQr(); return; }
		if (t.id === 'pn-wv-qr-overlay') { closeQr(); return; }

		var act = t.closest('.pn-wv-approve, .pn-wv-reject');
		if (!act) return;
		var box = act.closest('.pn-wv-pending');
		var card = act.closest('.pn-wv-card');
		var id = box ? parseInt(box.getAttribute('data-waiver-id'), 10) : 0;
		if (!id) return;
		var approve = act.classList.contains('pn-wv-approve');
		var reasonEl = box.querySelector('.pn-wv-reason');
		showCardError(card, '');
		window.pnConfirm({
			title: approve ? 'Approve this waiver?' : 'Reject this waiver?',
			message: approve ? 'The player will be marked as waivered.' : 'The player will need to sign again.',
			confirmText: approve ? 'Approve' : 'Reject',
			danger: !approve
		}, function () {
			var url = (approve ? cfg.approveUrl : cfg.rejectUrl).replace('{id}', String(id));
			act.disabled = true;
			postJson(url, approve ? {} : { Reason: reasonEl ? reasonEl.value : '' })
				.then(function (r) {
					if (r && r.status === 0) { window.location.reload(); return; }
					act.disabled = false;
					showCardError(card, (r && r.error) ? r.error : 'That did not work. Please try again.');
				})
				.catch(function () {
					act.disabled = false;
					showCardError(card, 'Could not reach the server. Please try again.');
				});
		});
	});

	document.addEventListener('keydown', function (e) {
		var ov = gid('pn-wv-qr-overlay');
		if (e.key === 'Escape' && ov && ov.classList.contains('pn-open')) closeQr();
	});
})();
