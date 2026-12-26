<?php
	// Email Preferences window, own profile only. Included by Playernew_index.tpl.
	// Needs $EmailPreferences (EmailPreference::Get), $EmailTypes, $EmailProblem
	// (EmailFeedback::Problem) and $Player.
?>
<style>
.ep-row{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:9px 0;border-bottom:1px solid var(--ork-divider)}
.ep-row:last-child{border-bottom:none}
.ep-label{display:block;font-size:13px;font-weight:600;color:var(--ork-text)}
.ep-detail{display:block;font-size:12px;color:var(--ork-text-muted);margin-top:1px}
.ep-always{flex-shrink:0;font-size:12px;color:var(--ork-text-muted);white-space:nowrap}
.ep-row input[type=checkbox]{appearance:none;-webkit-appearance:none;flex-shrink:0;width:38px;height:22px;margin:0;border:0;border-radius:11px;background:#cbd5e0;position:relative;cursor:pointer;transition:background .15s}
.ep-row input[type=checkbox]::after{content:'';position:absolute;top:3px;left:3px;width:16px;height:16px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25);transition:left .15s}
.ep-row input[type=checkbox]:checked{background:#38a169}
.ep-row input[type=checkbox]:checked::after{left:19px}
.ep-row input[type=checkbox]:focus-visible{outline:2px solid #4299e1;outline-offset:2px}
.ep-row input[type=checkbox]:disabled{opacity:.45;cursor:not-allowed}
.ep-note{text-align:left;font-size:12px;line-height:1.5;color:var(--ork-text-secondary);margin:0 0 10px}
.ep-problem{text-align:left;font-size:13px;line-height:1.5;color:var(--ork-text);margin:0 0 14px;padding:10px 12px;background:var(--ork-alert-warning-bg,#fffbeb);border-left:3px solid #dd6b20}
.ep-problem button{margin-top:8px}
.ep-error{color:#c53030;font-size:13px;margin-top:10px}
html[data-theme="dark"] .ep-row input[type=checkbox]:not(:checked){background:#4a5568}
html[data-theme="dark"] .ep-error{color:#fc8181}
</style>
<div class="pn-overlay" id="pn-ep-overlay">
	<div class="pn-modal-box" role="dialog" aria-modal="true" aria-labelledby="pn-ep-title" style="width:480px;max-width:calc(100vw - 40px)">
		<div class="pn-modal-header">
			<h3 class="pn-modal-title" id="pn-ep-title"><i class="fas fa-envelope" style="margin-right:8px;color:#718096"></i>Email Preferences</h3>
			<button type="button" class="pn-modal-close-btn" data-ep-close aria-label="Close">&times;</button>
		</div>
		<form id="pn-ep-form">
			<div class="pn-modal-body">
				<?php if (trim((string)($Player['Email'] ?? '')) === ''): ?>
				<p class="ep-note"><strong>There is no email address on your account</strong>, so we can't send you any of these. Add one with Update Account.</p>
				<?php endif; ?>
				<?php if (!empty($EmailProblem)): ?>
				<div class="ep-problem" id="pn-ep-blocked" role="status">
					<?php if ($EmailProblem === 'bounce'): ?>
					<strong>Email to <?= htmlspecialchars($Player['Email'] ?? '') ?> bounces</strong>, so we've stopped sending to it, and a password reset might not reach you. If the address is wrong or closed, change it with Update Account. If it works now, tell us:
					<?php else: ?>
					<strong>An email we sent to <?= htmlspecialchars($Player['Email'] ?? '') ?> was marked as spam</strong>, so we've stopped sending optional email to it. If that was a mistake, tell us:
					<?php endif; ?>
					<br><button type="button" class="pn-btn pn-btn-secondary pn-btn-sm" id="pn-ep-retry">Email this address again</button>
				</div>
				<?php endif; ?>
				<div class="dp-section-hdr">Optional</div>
				<label class="ep-row">
					<span><span class="ep-label">Send me optional emails</span><span class="ep-detail">Off stops everything below, and anything we add later.</span></span>
					<input type="checkbox" name="All" value="1" role="switch"<?= $EmailPreferences['All'] ? ' checked' : '' ?>>
				</label>
				<?php foreach ($EmailTypes['optional'] as $_epType => $_ep): ?>
				<label class="ep-row">
					<span><span class="ep-label"><?= htmlspecialchars($_ep['label']) ?></span><span class="ep-detail"><?= htmlspecialchars($_ep['detail']) ?></span></span>
					<input type="checkbox" name="On[]" value="<?= htmlspecialchars($_epType) ?>" role="switch"<?= !empty($EmailPreferences['Types'][$_epType]) ? ' checked' : '' ?>>
				</label>
				<?php endforeach; ?>
				<?php if (!empty($EmailTypes['kingdom'])): ?>
				<p class="ep-note" style="margin-top:10px">Your kingdom hasn't turned these on for its players: <?= htmlspecialchars(implode(', ', $EmailTypes['kingdom'])) ?>.</p>
				<?php endif; ?>
				<div class="dp-section-hdr" style="margin-top:18px">Always sent</div>
				<p class="ep-note">These are essential to your account, so they can't be turned off.</p>
				<?php foreach ($EmailTypes['essential'] as $_ep): ?>
				<div class="ep-row">
					<span><span class="ep-label"><?= htmlspecialchars($_ep['label']) ?></span><span class="ep-detail"><?= htmlspecialchars($_ep['detail']) ?></span></span>
					<span class="ep-always"><i class="fas fa-lock" aria-hidden="true"></i> Always on</span>
				</div>
				<?php endforeach; ?>
				<div class="ep-error" id="pn-ep-error" role="alert" hidden></div>
			</div>
			<div class="pn-modal-footer">
				<button type="button" class="pn-btn pn-btn-secondary" data-ep-close>Cancel</button>
				<button type="submit" class="pn-btn pn-btn-primary" id="pn-ep-save">Save</button>
			</div>
		</form>
	</div>
</div>
<script>
(function() {
	var overlay = document.getElementById('pn-ep-overlay');
	var form    = document.getElementById('pn-ep-form');
	var saveBtn = document.getElementById('pn-ep-save');
	var errEl   = document.getElementById('pn-ep-error');
	var openBtn = document.getElementById('pn-ep-open');
	var boxes   = Array.prototype.slice.call(form.querySelectorAll('input[type=checkbox]'));
	var saved   = null;

	// Disabled, not cleared: each type's own choice comes back with the main switch.
	function sync() {
		boxes.forEach(function(b) { if (b !== form.elements.All) b.disabled = !form.elements.All.checked; });
	}
	function snapshot() { saved = boxes.map(function(b) { return b.checked; }); }
	function showError(msg) { errEl.textContent = msg; errEl.hidden = !msg; }
	function open() { showError(''); overlay.classList.add('pn-open'); form.elements.All.focus(); }
	function close() {
		overlay.classList.remove('pn-open');
		boxes.forEach(function(b, i) { b.checked = saved[i]; });
		sync();
		openBtn.focus();
	}

	snapshot();
	sync();
	form.elements.All.addEventListener('change', sync);
	openBtn.addEventListener('click', open);
	overlay.querySelectorAll('[data-ep-close]').forEach(function(b) { b.addEventListener('click', close); });
	document.addEventListener('keydown', function(e) {
		if (e.key === 'Escape' && overlay.classList.contains('pn-open')) close();
	});

	form.addEventListener('submit', function(e) {
		e.preventDefault();
		showError('');
		saveBtn.disabled = true;
		// Built by hand: a disabled box would be left out, and read as turned off.
		var fd = new FormData();
		fd.append('All', form.elements.All.checked ? '1' : '');
		boxes.forEach(function(b) {
			if (b.name !== 'On[]') return;
			fd.append('Shown[]', b.value);
			if (b.checked) fd.append('On[]', b.value);
		});
		fetch(<?= json_encode(UIR . 'PlayerAjax/save_email_preferences') ?>, {
			method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' }
		})
			.then(function(r) { return r.json(); })
			.then(function(r) {
				if (r.status !== 0) throw new Error(r.error);
				snapshot();
				close();
			})
			.catch(function(err) { showError(err instanceof SyntaxError || !err.message ? 'Your choices could not be saved. Please try again.' : err.message); })
			.then(function() { saveBtn.disabled = false; });
	});

	var retry = document.getElementById('pn-ep-retry');
	if (retry) retry.addEventListener('click', function() {
		showError('');
		retry.disabled = true;
		fetch(<?= json_encode(UIR . 'PlayerAjax/retry_email') ?>, { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
			.then(function(r) { return r.json(); })
			.then(function(r) {
				if (r.status !== 0) throw new Error(r.error);
				document.getElementById('pn-ep-blocked').textContent = 'Thanks. We\'ll email this address again.';
				var card = document.getElementById('pn-ep-problem');
				if (card) card.remove();
			})
			.catch(function(err) {
				retry.disabled = false;
				showError(err instanceof SyntaxError || !err.message ? 'That could not be saved. Please try again.' : err.message);
			});
	});

	// The Email preferences link in an email.
	if (/[?&]email_preferences=1(&|$)/.test(location.search)) open();
})();
</script>
