<?php
	// Account Helper recovery page (Controller_Recovery::index). Three states:
	// a dead code ($dead_code), saved without a session ($saved), or the form.
	// Styles: the .acr-* block in revised.css. Passwords are never echoed back.
	// The code lives only in the PHP session: never render it into this page.
	$dead_code         = $dead_code         ?? '';
	$saved             = $saved             ?? null;
	$persona           = $persona           ?? '';
	$real_name         = $real_name         ?? '';
	$current_username  = $current_username  ?? '';
	$seconds_remaining = (int)($seconds_remaining ?? 0);
	$form              = $form              ?? [];
	$field_errors      = $field_errors      ?? [];
	$form_error        = $form_error        ?? '';
	$nonce             = $nonce             ?? '';

	$rcErr = function ($field) use ($field_errors) {
		return isset($field_errors[$field]) ? (string)$field_errors[$field] : '';
	};
	$askOfficer = 'Ask the officer for a new code.';
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">

<div class="acr-wrap">
	<div class="acr-header">
		<div class="acr-eyebrow">Online Record Keeper</div>
		<h1 class="acr-title"><i class="fas fa-key" aria-hidden="true"></i> Account Recovery</h1>
	</div>
	<div class="acr-body">

<?php if ($dead_code !== ''): ?>
	<?php
		// The domain's messages end with "Please ask the officer for a new code.";
		// show the reason, then the instruction once, on its own line.
		$deadReason = trim(str_replace('Please ask the officer for a new code.', '', $dead_code));
	?>
		<div class="acr-state acr-state-bad" role="alert">
			<i class="fas fa-exclamation-circle acr-state-icon" aria-hidden="true"></i>
			<h2 class="acr-state-title">This code can't be used</h2>
			<p><?= htmlspecialchars($deadReason !== '' ? $deadReason : $dead_code) ?></p>
			<p class="acr-state-action"><?= htmlspecialchars($askOfficer) ?></p>
		</div>

<?php elseif (is_array($saved)): ?>
		<div class="acr-state acr-state-ok" role="status">
			<i class="fas fa-check-circle acr-state-icon" aria-hidden="true"></i>
			<h2 class="acr-state-title">Your account has been updated</h2>
			<p>Your new password is saved. Your username is <strong><?= htmlspecialchars($saved['UserName']) ?></strong>.</p>
			<?php if ($saved['Notice'] !== ''): ?>
			<div class="acr-notice" role="alert"><?= htmlspecialchars($saved['Notice']) ?></div>
			<?php endif; ?>
			<p><a class="acr-btn acr-btn-link" href="<?= UIR ?>Login/login">Go to sign in</a></p>
		</div>

<?php else: ?>
		<p class="acr-tied">
			This recovery tool is tied to <strong><?= htmlspecialchars($persona) ?></strong><?php if ($real_name !== ''): ?> (<?= htmlspecialchars($real_name) ?>)<?php endif; ?>. If that isn't you, please tell the officer that gave you this code.
		</p>

		<div class="acr-timer" id="acr-timer" aria-live="polite">Time remaining: <span id="acr-timer-value">--:--</span></div>

		<?php if ($form_error !== ''): ?>
		<div class="acr-error" role="alert"><?= htmlspecialchars($form_error) ?></div>
		<?php endif; ?>

		<form method="POST" action="<?= UIR ?>Recovery/index" id="acr-form" novalidate autocomplete="on">
			<input type="hidden" name="Nonce" value="<?= htmlspecialchars($nonce) ?>">
			<div class="acr-row">
				<div class="acr-field">
					<label for="acr-password">New password <span class="acr-req">*</span></label>
					<input type="password" name="Password" id="acr-password" required minlength="<?= (int)AccountRecovery::MIN_PASSWORD ?>"
					       autocomplete="new-password" aria-describedby="acr-password-error">
				</div>
				<div class="acr-field">
					<label for="acr-password-again">Confirm new password <span class="acr-req">*</span></label>
					<input type="password" name="PasswordAgain" id="acr-password-again" required
					       autocomplete="new-password" aria-describedby="acr-password-error">
				</div>
			</div>
			<div class="acr-hint">At least <?= (int)AccountRecovery::MIN_PASSWORD ?> characters.</div>
			<div class="acr-field-error" id="acr-password-error" role="alert"<?= $rcErr('Password') === '' ? ' hidden' : '' ?>><?= htmlspecialchars($rcErr('Password')) ?></div>

			<div class="acr-field">
				<label for="acr-username">Username <span class="acr-req">*</span></label>
				<input type="text" name="UserName" id="acr-username" required autocomplete="username"
				       autocapitalize="none" spellcheck="false"
				       value="<?= htmlspecialchars($form['UserName'] ?? '') ?>" aria-describedby="acr-username-hint acr-username-error">
				<div class="acr-hint" id="acr-username-hint">You can change this</div>
				<div class="acr-hint" id="acr-username-status" style="display:none"></div>
				<div class="acr-field-error" id="acr-username-error" role="alert"<?= $rcErr('UserName') === '' ? ' hidden' : '' ?>><?= htmlspecialchars($rcErr('UserName')) ?></div>
			</div>

			<div class="acr-field">
				<label for="acr-email">Email <span class="acr-req">*</span></label>
				<input type="email" name="Email" id="acr-email" required autocomplete="email" inputmode="email"
				       placeholder="email@example.com"
				       value="<?= htmlspecialchars($form['Email'] ?? '') ?>" aria-describedby="acr-email-hint acr-email-error">
				<div class="acr-hint" id="acr-email-hint">To help with future account recovery, please provide an email address.</div>
				<div id="acr-email-suggestion" class="esc-suggestion" role="alert">
					<i class="fas fa-magic" aria-hidden="true"></i>
					<span class="esc-suggestion-text">Did you mean <strong></strong>?</span>
					<button type="button" class="esc-suggestion-use">Use it</button>
					<button type="button" class="esc-suggestion-dismiss" aria-label="Dismiss">&times;</button>
				</div>
				<div class="acr-field-error" id="acr-email-error" role="alert"<?= $rcErr('Email') === '' ? ' hidden' : '' ?>><?= htmlspecialchars($rcErr('Email')) ?></div>
			</div>

			<button type="submit" class="acr-btn" id="acr-submit">
				<i class="fas fa-unlock-alt" aria-hidden="true"></i> Save and sign in
			</button>
		</form>

<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/email-spell-checker.min.js"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/revised.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/revised.js') ?>"></script>
<script>
(function() {
	var MSG = <?= json_encode([
		'passwordShort'    => AccountRecovery::PASSWORD_SHORT,
		'passwordMismatch' => AccountRecovery::PASSWORD_MISMATCH,
		'usernameShort'    => AccountRecovery::USERNAME_SHORT,
		'email'            => AccountRecovery::EMAIL_REQUIRED,
		'expired'          => 'This code has expired. ' . $askOfficer,
	], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
	var MIN_PASSWORD = <?= (int)AccountRecovery::MIN_PASSWORD ?>;
	var MIN_USERNAME = <?= (int)AccountRecovery::MIN_USERNAME ?>;
	var CURRENT_USERNAME = <?= json_encode($current_username, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

	var formEl    = document.getElementById('acr-form');
	var submitBtn = document.getElementById('acr-submit');
	var pwEl      = document.getElementById('acr-password');
	var pw2El     = document.getElementById('acr-password-again');
	var userEl    = document.getElementById('acr-username');
	var emailEl   = document.getElementById('acr-email');
	var expired   = false;

	function showErr(id, text) {
		var el = document.getElementById(id);
		if (!el) return;
		el.textContent = text || '';
		el.hidden = !text;
	}

	// Live availability for a changed username. 'soft' gating: the server
	// re-checks on save, so only a name known to be taken blocks the button;
	// the player's own current name always passes.
	if (typeof window.initUsernameAvailabilityCheck === 'function') {
		window.initUsernameAvailabilityCheck({
			inputId:      'acr-username',
			statusId:     'acr-username-status',
			submitBtnId:  'acr-submit',
			endpointUrl:  <?= json_encode(UIR . 'Recovery/check_username') ?>,
			currentValue: CURRENT_USERNAME,
			gateMode:     'soft'
		});
	}
	if (typeof window.initEmailSpellCheck === 'function') {
		window.initEmailSpellCheck('acr-email', 'acr-email-suggestion', { confirmOnSubmit: true });
	}

	// Clear a field's error as soon as the player edits it.
	pwEl.addEventListener('input', function() { showErr('acr-password-error', ''); });
	pw2El.addEventListener('input', function() { showErr('acr-password-error', ''); });
	userEl.addEventListener('input', function() { showErr('acr-username-error', ''); });
	emailEl.addEventListener('input', function() { showErr('acr-email-error', ''); });

	// The same checks the server makes, with the same words, before posting.
	formEl.addEventListener('submit', function(e) {
		if (expired) { e.preventDefault(); return; }
		var firstBad = null;
		var pw = pwEl.value.trim(), pw2 = pw2El.value.trim();
		if (pw.length < MIN_PASSWORD) {
			showErr('acr-password-error', MSG.passwordShort); firstBad = firstBad || pwEl;
		} else if (pw !== pw2) {
			showErr('acr-password-error', MSG.passwordMismatch); firstBad = firstBad || pw2El;
		} else {
			showErr('acr-password-error', '');
		}
		var u = userEl.value.trim();
		if (u.toLowerCase() !== String(CURRENT_USERNAME).trim().toLowerCase() && u.length < MIN_USERNAME) {
			showErr('acr-username-error', MSG.usernameShort); firstBad = firstBad || userEl;
		} else {
			showErr('acr-username-error', '');
		}
		var em = emailEl.value.trim();
		if (em === '' || !emailEl.checkValidity()) {
			showErr('acr-email-error', MSG.email); firstBad = firstBad || emailEl;
		} else {
			showErr('acr-email-error', '');
		}
		if (firstBad) {
			e.preventDefault();
			firstBad.focus();
			return;
		}
		submitBtn.disabled = true; // no double submit
		clearInterval(timerInterval);
	});

	// Countdown to the code's expiry.
	var expiresAt = Date.now() + <?= $seconds_remaining ?> * 1000;
	var timerEl   = document.getElementById('acr-timer');
	var timerVal  = document.getElementById('acr-timer-value');
	var timerInterval = null;
	function updateTimer() {
		var remaining = Math.max(0, Math.floor((expiresAt - Date.now()) / 1000));
		if (remaining <= 0) {
			expired = true;
			timerEl.className = 'acr-timer acr-timer-expired';
			timerEl.textContent = MSG.expired;
			submitBtn.disabled = true;
			if (timerInterval) clearInterval(timerInterval);
			return;
		}
		var min = Math.floor(remaining / 60), sec = remaining % 60;
		timerVal.textContent = min + ':' + (sec < 10 ? '0' : '') + sec;
		timerEl.className = remaining < 120 ? 'acr-timer acr-timer-warning' : 'acr-timer';
	}
	updateTimer();
	if (!expired) timerInterval = setInterval(updateTimer, 1000);
})();
</script>
<?php endif; ?>
	</div>
</div>
