<?php
	$Sign       = $Sign       ?? null;
	$Status     = $Status     ?? null;
	$First      = !empty($First);
	$StatusMode = !empty($StatusMode);
	$ProfileUrl = $ProfileUrl ?? UIR;
	$CheckUrl   = $CheckUrl   ?? '';
	$Flash      = $Flash      ?? '';

	$_h = static function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
	$_state     = is_array($Status) ? (string)($Status['State'] ?? 'none') : 'none';
	$_expiresOn = is_array($Status) ? ($Status['ExpiresOn'] ?? null) : null;
	$_fmtDate   = static function ($d) { return $d ? date('F j, Y', strtotime((string)$d)) : ''; };

	$_kind = '';
	if (is_array($Sign)) {
		if (($Sign['Status'] ?? 1) != 0) {
			$_kind = 'error';
		} else {
			$_kind = (string)($Sign['Kind'] ?? 'info');
		}
	}
	$_kingdom = is_array($Sign) ? (string)($Sign['KingdomName'] ?? '') : '';
	$_persona = is_array($Sign) ? (string)($Sign['Persona'] ?? '') : '';
	$_confirm = is_array($Sign) ? (string)($Sign['ConfirmKind'] ?? '') : '';
	$_activeNow = ($_state === 'active');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">

<style>
/* Waiver signing (wvs-) */
.wvs-wrap { max-width: 560px; margin: 32px auto; background: var(--ork-card-bg); border-radius: 12px; box-shadow: 0 4px 24px rgba(0,0,0,0.12); overflow: hidden; }
.wvs-header { background: linear-gradient(135deg, #276749 0%, #1a4a30 100%); padding: 28px 32px 24px; color: #fff; text-align: center; }
.wvs-eyebrow { font-size: 11px; font-weight: 700; letter-spacing: 0.12em; text-transform: uppercase; opacity: 0.75; margin-bottom: 6px; }
.wvs-header h1 { margin: 0 0 4px; font-size: 26px; font-weight: 800; background: transparent; border: none; padding: 0; border-radius: 0; text-shadow: 0 2px 6px rgba(0,0,0,0.25); color: #fff; line-height: 1.15; }
.wvs-header p { margin: 0; font-size: 13px; opacity: 0.85; }
.wvs-body { padding: 26px 32px 30px; color: #2d3748; font-size: 14px; line-height: 1.55; }
.wvs-note { background: var(--ork-bg-inset); border: 1px solid var(--ork-border); border-left: 4px solid #276749; border-radius: 6px; padding: 12px 14px; margin-bottom: 18px; font-size: 13px; }
.wvs-step { background: #ebf8ff; border: 1px solid #90cdf4; color: #2c5282; border-radius: 6px; padding: 10px 14px; margin-bottom: 18px; font-size: 13px; font-weight: 600; }
.wvs-flash { background: #f0fff4; border: 1px solid #9ae6b4; color: #276749; border-radius: 6px; padding: 10px 14px; margin-bottom: 16px; font-size: 13px; }
.wvs-error { background: #fff5f5; border: 1px solid #fc8181; color: #c53030; border-radius: 6px; padding: 12px 14px; margin-bottom: 18px; font-size: 14px; }
.wvs-privacy { font-size: 12px; color: #718096; margin: 0 0 18px; }
.wvs-instructions { margin: 0 0 18px; }
.wvs-btn { display: block; width: 100%; box-sizing: border-box; padding: 13px; background: #276749; color: #fff !important; border: none; border-radius: 8px; font-size: 16px; font-weight: 600; cursor: pointer; text-align: center; text-decoration: none; margin-top: 10px; touch-action: manipulation; }
.wvs-btn:hover { background: #22543d; }
.wvs-btn-alt { background: #3182ce; }
.wvs-btn-alt:hover { background: #2b6cb0; }
.wvs-btn-ghost { background: transparent; color: #4a5568 !important; border: 1px solid var(--ork-border, #cbd5e0); font-weight: 500; font-size: 14px; }
.wvs-btn-ghost:hover { background: var(--ork-bg-inset); }
.wvs-btn:disabled { background: #a0aec0; cursor: default; }
.wvs-result { text-align: center; padding: 8px 0; }
.wvs-result i { font-size: 44px; margin-bottom: 10px; }
.wvs-result h3 { margin: 6px 0; font-size: 18px; background: transparent; border: none; padding: 0; border-radius: 0; text-shadow: none; color: inherit; }
.wvs-ok i { color: #38a169; }
.wvs-warn i { color: #dd6b20; }
.wvs-bad i { color: #c53030; }
.wvs-live { margin-top: 14px; font-size: 13px; min-height: 18px; text-align: center; color: #4a5568; }
.wvs-live.wvs-live-ok { color: #276749; font-weight: 600; }
.wvs-hidden { display: none; }
@media (max-width: 560px) {
	.wvs-wrap { margin: 0; border-radius: 0; box-shadow: none; min-height: 100vh; }
	.wvs-header { padding: 20px 20px 16px; }
	.wvs-body { padding: 20px; }
}
html[data-theme="dark"] .wvs-wrap { background: var(--ork-card-bg, #2d3748); box-shadow: 0 4px 24px rgba(0,0,0,0.4); }
html[data-theme="dark"] .wvs-body { color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .wvs-note { background: var(--ork-bg-secondary, #2d3748); border-color: var(--ork-border, #4a5568); border-left-color: #38a169; color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .wvs-step { background: #2a4365; border-color: #2c5282; color: #bee3f8; }
html[data-theme="dark"] .wvs-flash { background: #22543d; border-color: #276749; color: #c6f6d5; }
html[data-theme="dark"] .wvs-error { background: var(--ork-alert-danger-bg, #742a2a); border-color: var(--ork-alert-danger-border, #9b2c2c); color: var(--ork-alert-danger-text, #feb2b2); }
html[data-theme="dark"] .wvs-privacy, html[data-theme="dark"] .wvs-live { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .wvs-live.wvs-live-ok { color: #9ae6b4; }
html[data-theme="dark"] .wvs-btn { background: #38a169; }
html[data-theme="dark"] .wvs-btn:hover { background: #48bb78; }
html[data-theme="dark"] .wvs-btn-alt { background: #3182ce; }
html[data-theme="dark"] .wvs-btn-ghost { background: transparent; color: var(--ork-text, #e2e8f0) !important; border-color: var(--ork-border, #4a5568); }
html[data-theme="dark"] .wvs-btn:disabled { background: var(--ork-bg-tertiary, #4a5568); color: var(--ork-text-muted, #a0aec0) !important; }
html[data-theme="dark"] .wvs-ok i { color: #68d391; }
html[data-theme="dark"] .wvs-bad i { color: #fc8181; }
</style>

<div class="wvs-wrap">
	<div class="wvs-header">
		<div class="wvs-eyebrow"><?= $_kingdom !== '' ? $_h($_kingdom) : 'Amtgard' ?></div>
		<h1><i class="fas fa-file-signature" style="margin-right:8px"></i>Waiver</h1>
		<?php if ($_persona !== ''): ?><p>Signing for <?= $_h($_persona) ?></p><?php endif; ?>
	</div>
	<div class="wvs-body">
	<?php if ($Flash !== ''): ?>
		<div class="wvs-flash" role="status"><?= $_h($Flash) ?></div>
	<?php endif; ?>

	<?php if ($StatusMode): ?>
		<?php /* ---- Status state (provider return page) ---- */ ?>
		<?php if ($_state === 'active'): ?>
			<div class="wvs-result wvs-ok">
				<i class="fas fa-check-circle"></i>
				<h3>Waiver received</h3>
				<p><?= $_expiresOn ? 'Valid until ' . $_h($_fmtDate($_expiresOn)) . '.' : 'Your waiver does not expire.' ?></p>
			</div>
		<?php elseif ($_state === 'expired'): ?>
			<div class="wvs-result wvs-bad">
				<i class="fas fa-exclamation-circle"></i>
				<h3>Waiver expired</h3>
				<p><?= $_expiresOn ? 'It expired on ' . $_h($_fmtDate($_expiresOn)) . '.' : 'Your last waiver is no longer valid.' ?></p>
			</div>
		<?php else: ?>
			<div class="wvs-result wvs-warn">
				<i class="fas fa-file-signature"></i>
				<h3>No waiver on file yet</h3>
				<p>We haven't received your waiver. If you just signed, give it a minute and refresh.</p>
			</div>
			<div class="wvs-live" id="wvs-live" aria-live="polite"></div>
		<?php endif; ?>
		<?php if ($_state !== 'active'): ?>
			<a class="wvs-btn wvs-btn-alt" href="<?= $_h(UIR . 'Waiver/sign') ?>">Sign your waiver</a>
		<?php endif; ?>
		<a class="wvs-btn wvs-btn-ghost" href="<?= $_h($ProfileUrl) ?>">Go to my profile</a>

	<?php elseif ($_kind === 'error'): ?>
		<?php /* ---- Error state ---- */ ?>
		<div class="wvs-error" role="alert"><?= $_h($Sign['Error'] ?? 'Something went wrong.') ?></div>
		<a class="wvs-btn wvs-btn-ghost" href="<?= $_h($ProfileUrl) ?>"><?= $ProfileUrl === UIR ? 'Go to the home page' : 'Go to my profile' ?></a>

	<?php elseif ($_kind === 'info'): ?>
		<?php /* ---- Info state (manual / not yet set up) ---- */ ?>
		<?php if ($First): ?><div class="wvs-step">One more step: sign the <?= $_h($_kingdom) ?> waiver</div><?php endif; ?>
		<div class="wvs-note">Your kingdom records waivers in person.</div>
		<?php if (trim((string)($Sign['Instructions'] ?? '')) !== ''): ?>
			<div class="wvs-instructions"><?= nl2br($_h($Sign['Instructions'])) ?></div>
		<?php endif; ?>
		<?php if ($_activeNow): ?>
			<div class="wvs-result wvs-ok"><i class="fas fa-check-circle"></i><h3>You have a waiver on file</h3>
				<p><?= $_expiresOn ? 'Valid until ' . $_h($_fmtDate($_expiresOn)) . '.' : 'It does not expire.' ?></p></div>
		<?php endif; ?>
		<a class="wvs-btn wvs-btn-ghost" href="<?= $_h($ProfileUrl) ?>"><?= $First ? 'Continue to my profile' : 'Go to my profile' ?></a>

	<?php else: ?>
		<?php /* ---- Redirect state ---- */ ?>
		<?php if ($First): ?><div class="wvs-step">One more step: sign the <?= $_h($_kingdom) ?> waiver</div><?php endif; ?>
		<?php if ($_activeNow): ?>
			<div class="wvs-result wvs-ok">
				<i class="fas fa-check-circle"></i>
				<h3>You have a waiver on file</h3>
				<p><?= $_expiresOn ? 'Valid until ' . $_h($_fmtDate($_expiresOn)) . '.' : 'It does not expire.' ?> You can sign a new one below if you need to renew.</p>
			</div>
		<?php endif; ?>
		<?php if ($_confirm === 'link'): ?>
			<div class="wvs-note">This form is completed outside the ORK. Submitting it does not by itself put a waiver on file &mdash; your kingdom's officers record it separately.</div>
		<?php endif; ?>
		<?php if (trim((string)($Sign['Instructions'] ?? '')) !== ''): ?>
			<div class="wvs-instructions"><?= nl2br($_h($Sign['Instructions'])) ?></div>
		<?php endif; ?>
		<?php if ($_confirm !== 'link'): ?>
		<p class="wvs-privacy">
			<?php if (!empty($Sign['SendsName'])): ?>
			Your legal name will be sent to <?= $_h($_kingdom) ?>'s waiver provider (<?= $_h($Sign['ProviderLabel'] ?? '') ?>)<?= !empty($Sign['SendsEmail']) ? ' and your email' : '' ?>.
			<?php elseif (!empty($Sign['SendsEmail'])): ?>
			Your email will be sent to <?= $_h($_kingdom) ?>'s waiver provider (<?= $_h($Sign['ProviderLabel'] ?? '') ?>). Type your own name on the form.
			<?php else: ?>
			Your kingdom's waiver opens on <?= $_h($Sign['ProviderLabel'] ?? '') ?>. Type your own name on the form; ORK sends only a one-time link.
			<?php endif; ?>
		</p>
		<?php endif; ?>
		<a class="wvs-btn wvs-btn-alt" id="wvs-open" href="<?= $_h($Sign['Url'] ?? '') ?>" target="_blank" rel="noopener noreferrer"><i class="fas fa-external-link-alt" style="margin-right:6px"></i><?= $_confirm === 'link' ? 'Open the form' : 'Open waiver' ?></a>

		<?php if ($_confirm === 'provider' && $CheckUrl !== ''): ?>
			<button type="button" class="wvs-btn" id="wvs-check">I've signed — check now</button>
			<div class="wvs-live" id="wvs-live" aria-live="polite"></div>
		<?php endif; ?>

		<a class="wvs-btn wvs-btn-ghost" href="<?= $_h($ProfileUrl) ?>"><?= $First ? 'Skip for now' : 'Back to my profile' ?></a>
	<?php endif; ?>
	</div>
</div>

<?php if ($CheckUrl !== '' && (($_kind === 'redirect' && $_confirm === 'provider') || ($StatusMode && $_state === 'none'))): ?>
<script>
(function () {
	var checkUrl = <?= json_encode($CheckUrl) ?>;
	var profileUrl = <?= json_encode($ProfileUrl) ?>;
	// The waiver that was current when this page rendered: on a renewal it is already 'active',
	// so only a different waiver id (or a freshly ingested one) counts as the new signature.
	var baseWaiverId = <?= (int)(is_array($Status) ? ($Status['WaiverId'] ?? 0) : 0) ?>;
	var live = document.getElementById('wvs-live');
	var btn = document.getElementById('wvs-check');
	var started = Date.now();
	var timer = null;
	var done = false;
	var MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];

	function fmt(d) {
		var p = /^(\d{4})-(\d{2})-(\d{2})/.exec(d || '');
		return p ? MONTHS[parseInt(p[2], 10) - 1] + ' ' + parseInt(p[3], 10) + ', ' + p[1] : '';
	}
	function say(msg, ok) {
		if (!live) return;
		live.textContent = msg;
		live.className = 'wvs-live' + (ok ? ' wvs-live-ok' : '');
	}
	function success(expiresOn) {
		done = true;
		clearInterval(timer);
		if (btn) btn.classList.add('wvs-hidden');
		var open = document.getElementById('wvs-open');
		if (open) open.classList.add('wvs-hidden');
		live.textContent = '';
		var msg = document.createElement('span');
		msg.textContent = 'Waiver received — ' + (expiresOn ? 'valid until ' + fmt(expiresOn) : 'does not expire') + '. ';
		var a = document.createElement('a');
		a.href = profileUrl;
		a.textContent = 'Go to my profile';
		live.className = 'wvs-live wvs-live-ok';
		live.appendChild(msg);
		live.appendChild(a);
	}
	function poll(manual) {
		if (done) return;
		if (manual) say('Checking…', false);
		fetch(checkUrl, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' }, body: manual ? 'manual=1' : '' })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				if (!j || j.status !== 0) { if (manual) say((j && j.error) || 'Could not check right now.', false); return; }
				if (j.state === 'active' && (j.ingested > 0 || (j.waiver_id > 0 && j.waiver_id !== baseWaiverId))) { success(j.expires_on); }
				else if (manual) { say('We have not received your waiver yet. Finish signing, then try again.', false); }
			})
			.catch(function () { if (manual) say('Could not check right now. Please try again.', false); });
	}
	if (btn) btn.addEventListener('click', function () { poll(true); });
	timer = setInterval(function () {
		if (Date.now() - started > 300000) { clearInterval(timer); return; }
		poll(false);
	}, 15000);
})();
</script>
<?php endif; ?>
