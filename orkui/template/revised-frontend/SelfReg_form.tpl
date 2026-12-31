<?php
	$error       = $error       ?? '';
	$token       = $token       ?? '';
	$park_name   = $park_name   ?? 'a park';
	$link        = $link        ?? null;
	$form        = $form        ?? [];
	$ttl_seconds = $ttl_seconds ?? 0;
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">

<style>
/* ===========================
   Self-Registration Form (sr-)
   =========================== */
.sr-wrap {
	max-width: 520px;
	margin: 32px auto;
	background: var(--ork-card-bg);
	border-radius: 12px;
	box-shadow: 0 4px 24px rgba(0,0,0,0.12);
	overflow: hidden;
}
.sr-header {
	background: linear-gradient(135deg, #276749 0%, #1a4a30 100%);
	padding: 32px 32px 28px;
	color: #fff;
	text-align: center;
}
.sr-header .sr-eyebrow {
	font-size: 11px;
	font-weight: 700;
	letter-spacing: 0.12em;
	text-transform: uppercase;
	opacity: 0.75;
	margin-bottom: 6px;
}
.sr-header h1 {
	margin: 0 0 6px;
	font-size: 28px;
	font-weight: 800;
	background: transparent;
	border: none;
	padding: 0;
	border-radius: 0;
	text-shadow: 0 2px 6px rgba(0,0,0,0.25);
	color: #fff;
	line-height: 1.15;
}
.sr-header h2 {
	margin: 0 0 4px;
	font-size: 22px;
	font-weight: 700;
	background: transparent;
	border: none;
	padding: 0;
	border-radius: 0;
	text-shadow: 0 1px 3px rgba(0,0,0,0.2);
	color: #fff;
}
.sr-header p {
	margin: 0;
	font-size: 13px;
	opacity: 0.85;
}
.sr-intro {
	background: var(--ork-bg-inset);
	border: 1px solid var(--ork-border);
	border-left: 4px solid #276749;
	border-radius: 6px;
	padding: 14px 16px;
	margin-bottom: 22px;
	font-size: 13px;
	line-height: 1.55;
	color: #2d3748;
}
.sr-intro strong { color: #1a4a30; }
.sr-intro ul {
	margin: 8px 0 0 0;
	padding: 0 0 0 18px;
	color: #4a5568;
}
.sr-intro li { margin-bottom: 4px; }
.sr-body {
	padding: 28px 32px 32px;
}
.sr-error {
	background: #fff5f5;
	border: 1px solid #fc8181;
	color: #c53030;
	border-radius: 6px;
	padding: 10px 14px;
	margin-bottom: 20px;
	font-size: 13px;
}
.sr-field {
	margin-bottom: 16px;
}
.sr-field label {
	display: block;
	font-size: 11px;
	font-weight: 700;
	color: #718096;
	text-transform: uppercase;
	letter-spacing: 0.04em;
	margin-bottom: 4px;
}
.sr-field label .sr-req {
	color: #c53030;
}
.sr-field input[type=text],
.sr-field input[type=email],
.sr-field input[type=password],
.sr-field select {
	width: 100%;
	padding: 10px 12px;
	border: 1px solid var(--ork-input-border);
	background: var(--ork-input-bg);
	border-radius: 6px;
	font-size: 16px;
	box-sizing: border-box;
	transition: border-color 0.15s;
}
.sr-field input:focus,
.sr-field select:focus {
	background: var(--ork-card-bg);
	border-color: #276749;
	outline: none;
	box-shadow: 0 0 0 3px rgba(39,103,73,0.1);
}
.sr-field-hint {
	font-size: 11px;
	color: var(--ork-text-muted, #718096);
	margin-top: 4px;
}
.sr-field-row {
	display: flex;
	gap: 12px;
}
.sr-field-row .sr-field {
	flex: 1;
}
.sr-btn-primary {
	width: 100%;
	padding: 14px;
	background: #276749;
	color: #fff;
	border: none;
	border-radius: 8px;
	font-size: 16px;
	font-weight: 600;
	cursor: pointer;
	transition: background 0.15s;
	display: block;
	touch-action: manipulation;
	margin-top: 8px;
}
.sr-btn-primary:hover:not(:disabled) { background: #22543d; }
.sr-btn-primary:disabled { background: #a0aec0; cursor: default; }
.sr-expired-wrap {
	text-align: center;
	padding: 40px 20px;
}
.sr-expired-wrap i {
	font-size: 48px;
	color: #c53030;
	margin-bottom: 16px;
}
.sr-expired-wrap h3 {
	font-size: 18px;
	color: #2d3748;
	margin: 12px 0 8px;
	background: transparent;
	border: none;
	padding: 0;
	border-radius: 0;
	text-shadow: none;
}
.sr-expired-wrap p {
	color: #718096;
	font-size: 14px;
}
/* A5: Client-side countdown timer */
.sr-timer {
	text-align: center;
	padding: 8px 14px;
	margin-bottom: 16px;
	font-size: 14px;
	font-weight: 600;
	color: #2d3748;
	background: #edf2f7;
	border-radius: 6px;
}
.sr-timer.sr-timer-warning {
	background: #fffbeb;
	color: #c05621;
}
.sr-timer.sr-timer-expired {
	background: #fff5f5;
	color: #c53030;
}
/* A15: Inline password mismatch error */
.sr-inline-error {
	background: #fff5f5;
	border: 1px solid #fc8181;
	color: #c53030;
	border-radius: 6px;
	padding: 8px 12px;
	margin-top: 8px;
	margin-bottom: 8px;
	font-size: 13px;
	display: none;
}
/* A16: Full-bleed mobile pattern */
@media (max-width: 560px) {
	.sr-wrap { margin: 0; border-radius: 0; box-shadow: none; min-height: 100vh; }
	.sr-header { padding: 20px 20px 16px; }
	.sr-body { padding: 20px; }
	.sr-field-row { flex-direction: column; gap: 0; }
}

/* Dark mode */
html[data-theme="dark"] .sr-wrap { background: var(--ork-card-bg, #2d3748); box-shadow: 0 4px 24px rgba(0,0,0,0.4); }
html[data-theme="dark"] .sr-intro {
	background: var(--ork-bg-secondary, #2d3748);
	border-color: var(--ork-border, #4a5568);
	border-left-color: #38a169;
	color: var(--ork-text, #e2e8f0);
}
html[data-theme="dark"] .sr-intro strong { color: #9ae6b4; }
html[data-theme="dark"] .sr-intro ul { color: var(--ork-text-secondary, #cbd5e0); }
html[data-theme="dark"] .sr-intro div { color: var(--ork-text-muted, #a0aec0) !important; }
html[data-theme="dark"] .sr-error,
html[data-theme="dark"] .sr-inline-error {
	background: var(--ork-alert-danger-bg, #742a2a);
	border-color: var(--ork-alert-danger-border, #9b2c2c);
	color: var(--ork-alert-danger-text, #feb2b2);
}
html[data-theme="dark"] .sr-field label { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .sr-field label .sr-req { color: #fc8181; }
html[data-theme="dark"] .sr-field input[type=text],
html[data-theme="dark"] .sr-field input[type=email],
html[data-theme="dark"] .sr-field input[type=password],
html[data-theme="dark"] .sr-field select {
	background: var(--ork-input-bg, #374151);
	border-color: var(--ork-input-border, #4a5568);
	color: var(--ork-text, #e2e8f0);
}
html[data-theme="dark"] .sr-field input:focus,
html[data-theme="dark"] .sr-field select:focus {
	border-color: #38a169;
	box-shadow: 0 0 0 3px rgba(56,161,105,0.2);
}
html[data-theme="dark"] .sr-btn-primary { background: #38a169; color: #fff; }
html[data-theme="dark"] .sr-btn-primary:hover:not(:disabled) { background: #48bb78; }
html[data-theme="dark"] .sr-btn-primary:disabled { background: var(--ork-bg-tertiary, #4a5568); color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .sr-expired-wrap i { color: #fc8181; }
html[data-theme="dark"] .sr-expired-wrap h3 { color: var(--ork-text, #e2e8f0) !important; }
html[data-theme="dark"] .sr-expired-wrap p { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .sr-timer { background: var(--ork-bg-tertiary, #374151); color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .sr-timer.sr-timer-warning { background: #744210; color: #fbd38d; }
html[data-theme="dark"] .sr-timer.sr-timer-expired { background: var(--ork-alert-danger-bg, #742a2a); color: var(--ork-alert-danger-text, #feb2b2); }

/* prefers-color-scheme fallback (when no manual theme set) */
@media (prefers-color-scheme: dark) {
	html:not([data-theme="light"]) .sr-wrap { background: #2d3748; box-shadow: 0 4px 24px rgba(0,0,0,0.4); }
	html:not([data-theme="light"]) .sr-intro {
		background: #2d3748; border-color: #4a5568; border-left-color: #38a169; color: #e2e8f0;
	}
	html:not([data-theme="light"]) .sr-intro strong { color: #9ae6b4; }
	html:not([data-theme="light"]) .sr-intro ul { color: #cbd5e0; }
	html:not([data-theme="light"]) .sr-intro div { color: #a0aec0 !important; }
	html:not([data-theme="light"]) .sr-error,
	html:not([data-theme="light"]) .sr-inline-error { background: #742a2a; border-color: #9b2c2c; color: #feb2b2; }
	html:not([data-theme="light"]) .sr-field label { color: #a0aec0; }
	html:not([data-theme="light"]) .sr-field label .sr-req { color: #fc8181; }
	html:not([data-theme="light"]) .sr-field input[type=text],
	html:not([data-theme="light"]) .sr-field input[type=email],
	html:not([data-theme="light"]) .sr-field input[type=password],
	html:not([data-theme="light"]) .sr-field select {
		background: #374151; border-color: #4a5568; color: #e2e8f0;
	}
	html:not([data-theme="light"]) .sr-field input:focus,
	html:not([data-theme="light"]) .sr-field select:focus {
		border-color: #38a169; box-shadow: 0 0 0 3px rgba(56,161,105,0.2);
	}
	html:not([data-theme="light"]) .sr-field-hint { color: #a0aec0; }
	html:not([data-theme="light"]) .sr-btn-primary:hover:not(:disabled) { background: #48bb78; }
	html:not([data-theme="light"]) .sr-btn-primary:disabled { background: #4a5568; color: #a0aec0; }
	html:not([data-theme="light"]) .sr-expired-wrap i { color: #fc8181; }
	html:not([data-theme="light"]) .sr-expired-wrap h3 { color: #e2e8f0 !important; }
	html:not([data-theme="light"]) .sr-expired-wrap p { color: #a0aec0; }
	html:not([data-theme="light"]) .sr-timer { background: #374151; color: #e2e8f0; }
	html:not([data-theme="light"]) .sr-timer.sr-timer-warning { background: #744210; color: #fbd38d; }
	html:not([data-theme="light"]) .sr-timer.sr-timer-expired { background: #742a2a; color: #feb2b2; }
}
</style>

<?php if (!empty($welcome)): ?>
<div class="sr-wrap">
	<div class="sr-header">
		<h2>Welcome, <?= htmlspecialchars($welcome['Persona']) ?>!</h2>
	</div>
	<div class="sr-body">
		<div class="sr-expired-wrap" style="color:inherit">
			<i class="fas fa-check-circle" style="color:#38a169"></i>
			<h3>You're registered. Show this to the gate staff.</h3>
			<p style="margin-top:14px;text-align:center">They will find you as <strong><?= htmlspecialchars($welcome['Persona']) ?></strong><?php if ($welcome['ParkName'] !== ''): ?> of <?= htmlspecialchars($welcome['ParkName']) ?><?php endif; ?> and check you in to <?= htmlspecialchars($welcome['EventName']) ?>.</p>
			<p style="margin-top:18px;text-align:center">
				<a href="<?= UIR ?>Event/detail/<?= (int)$welcome['EventId'] ?>/<?= (int)$welcome['EventCalendarDetailId'] ?>" class="sr-btn-primary" style="display:inline-block;width:auto;padding:12px 20px;text-decoration:none">See the event</a>
			</p>
		</div>
	</div>
</div>
<?php elseif (!empty($already_logged_in)): ?>
<!-- Logged-in user scanned a self-reg link: they already have an account. -->
<div class="sr-wrap">
	<div class="sr-header">
		<h2><i class="fas fa-user-check" style="margin-right:8px"></i>You're Already Registered</h2>
	</div>
	<div class="sr-body">
		<div class="sr-expired-wrap" style="color:inherit">
			<i class="fas fa-check-circle" style="color:#38a169"></i>
			<h3>Signed in as <?= htmlspecialchars($current_user['persona'] ?: 'your account') ?></h3>
			<?php
			$_locParts = array_filter([
				$current_user['park_name']    ?? '',
				$current_user['kingdom_name'] ?? '',
			], 'strlen');
			?>
			<?php if ($_locParts): ?>
			<p style="margin-top:6px;color:#718096"><?= htmlspecialchars(implode(' · ', $_locParts)) ?></p>
			<?php endif; ?>
			<p style="margin-top:14px">Self-registration links are for new players. You already have an ORK account, so you don't need to register again.</p>
			<p style="margin-top:18px">
				<a href="<?= UIR ?>Player/profile/<?= (int)$current_user['mundane_id'] ?>" class="sr-btn-primary" style="display:inline-block;background:#3182ce;color:#fff;padding:9px 18px;border-radius:6px;text-decoration:none;font-weight:600">Go to my profile</a>
			</p>
		</div>
	</div>
</div>

<?php elseif ($error && !$link): ?>
<!-- Token invalid/expired: error page -->
<div class="sr-wrap">
	<div class="sr-header">
		<h2><i class="fas fa-user-plus" style="margin-right:8px"></i>Self Registration</h2>
	</div>
	<div class="sr-body">
		<div class="sr-expired-wrap">
			<i class="fas fa-exclamation-circle"></i>
			<h3>Registration Link Unavailable</h3>
			<p><?= htmlspecialchars($error) ?></p>
			<p style="margin-top:16px;font-size:13px;color:#a0aec0;">Please ask the park officer to generate a new QR code.</p>
		</div>
	</div>
</div>

<?php else: ?>
<!-- Registration form -->
<div class="sr-wrap">
	<div class="sr-header">
		<div class="sr-eyebrow">Welcome to</div>
		<h1><?= htmlspecialchars($park_name) ?>!</h1>
		<p>Create your free ORK account &amp; join the park</p>
	</div>
	<div class="sr-body">
		<div class="sr-intro">
			You've been invited to join <strong><?= htmlspecialchars($park_name) ?></strong> on the <strong>Online Record Keeper (ORK)</strong> — the official Amtgard system that tracks players, attendance, awards, and ranks.
			<ul>
				<li>Sign in at park to earn attendance credits toward your awards</li>
				<li>Track your awards, classes, and progression over time</li>
				<li>RSVP to events and stay in the loop with your park</li>
				<li>Show your kingdom officers you're an active player</li>
			</ul>
			<div style="margin-top:8px;font-size:12px;color:#718096">It only takes about a minute. After you register, you'll be automatically signed in and added to the park.</div>
		</div>
		<!-- A5: Client-side countdown timer -->
		<div class="sr-timer" id="sr-timer" aria-live="polite">Time remaining: <span id="sr-timer-value">--:--</span></div>

		<?php if ($error): ?>
		<div class="sr-error" role="alert"><?= htmlspecialchars($error) ?></div>
		<?php endif; ?>

		<form method="POST" action="<?= UIR ?>SelfReg/form/<?= htmlspecialchars($token) ?>" id="sr-form">
			<div class="sr-field">
				<label>Persona <span class="sr-req">*</span></label>
				<input type="text" name="Persona" id="sr-persona" placeholder="Your in-game name"
				       value="<?= htmlspecialchars($form['Persona'] ?? '') ?>" required>
				<div class="sr-field-hint">It's okay if you haven't chosen an Amtgard persona name yet. Put your first name here as well.</div>
			</div>
			<div class="sr-field-row">
				<div class="sr-field">
					<label>First Name</label>
					<input type="text" name="GivenName" id="sr-given" placeholder="Given name"
					       value="<?= htmlspecialchars($form['GivenName'] ?? '') ?>">
				</div>
				<div class="sr-field">
					<label>Last Name</label>
					<input type="text" name="Surname" id="sr-surname" placeholder="Surname"
					       value="<?= htmlspecialchars($form['Surname'] ?? '') ?>">
				</div>
			</div>
			<div class="sr-field">
				<label>Email <span class="sr-req">*</span></label>
				<input type="email" name="Email" id="sr-email" placeholder="email@example.com"
				       value="<?= htmlspecialchars($form['Email'] ?? '') ?>" required>
				<div id="sr-email-suggestion" class="esc-suggestion" role="alert">
					<i class="fas fa-magic"></i>
					<span class="esc-suggestion-text">Did you mean <strong></strong>?</span>
					<button type="button" class="esc-suggestion-use">Use it</button>
					<button type="button" class="esc-suggestion-dismiss" aria-label="Dismiss">&times;</button>
				</div>
			</div>
			<div class="sr-field">
				<label>Username <span class="sr-req">*</span></label>
				<input type="text" name="UserName" id="sr-username" placeholder="min. 4 characters"
				       value="<?= htmlspecialchars($form['UserName'] ?? '') ?>" required minlength="4"
				       autocomplete="new-password">
				<div class="sr-field-hint" id="sr-username-hint">Publicly visible on your profile — don't use your email address.</div>
				<div class="sr-field-hint" id="sr-username-status" style="display:none"></div>
			</div>
			<div class="sr-field-row">
				<div class="sr-field">
					<label>Password <span class="sr-req">*</span></label>
					<input type="password" name="Password" id="sr-password" placeholder="password"
					       required autocomplete="new-password">
				</div>
				<div class="sr-field">
					<label>Confirm Password <span class="sr-req">*</span></label>
					<input type="password" name="ConfirmPassword" id="sr-confirm" placeholder="confirm"
					       required autocomplete="new-password">
				</div>
			</div>
			<!-- A15: Inline password mismatch error -->
			<div class="sr-inline-error" id="sr-pw-error" role="alert">Passwords do not match.</div>
			<?php if (!empty($RecruitmentSourceField)): ?>
			<?php include_once __DIR__ . '/_recruitment_source_select.tpl'; ?>
			<?= ork_recruitment_source_select($RecruitmentSourceField, ['id' => 'sr-recruitment', 'name' => 'RecruitmentSource', 'selected' => $form['RecruitmentSource'] ?? '', 'wrap_class' => 'sr-field', 'hint_class' => 'sr-field-hint']) ?>
			<?php endif; ?>
			<button type="submit" class="sr-btn-primary" id="sr-submit-btn">
				<i class="fas fa-user-plus"></i> Create Account &amp; Join
			</button>
		</form>
	</div>
</div>

<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/email-spell-checker.min.js"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/revised.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/revised.js') ?>"></script>
<script>
(function() {
	var personaEl  = document.getElementById('sr-persona');
	var usernameEl = document.getElementById('sr-username');
	var formEl     = document.getElementById('sr-form');
	var userEdited = false;

	// Track if user has manually edited the username field
	if (usernameEl) {
		usernameEl.addEventListener('input', function() {
			userEdited = true;
		});
	}

	// Auto-suggest username from persona (already publicly visible on the
	// profile, so no new info is leaked). Username gets sanitized to ASCII
	// alnum lowercase — emails are deliberately NOT used as the default
	// because the username column is shown on the public profile page.
	function sanitizeUsername(s) {
		return String(s || '')
			.normalize('NFD').replace(/[̀-ͯ]/g, '') // strip diacritics
			.toLowerCase()
			.replace(/[^a-z0-9]+/g, '')
			.slice(0, 32);
	}

	// Wire up the shared username-availability helper (defined in revised.js).
	// triggerRecheck() lets the persona→username auto-fill kick a fresh check
	// without waiting for a real input/blur event on the username field.
	var triggerRecheck = window.initUsernameAvailabilityCheck({
		inputId:     'sr-username',
		statusId:    'sr-username-status',
		submitBtnId: 'sr-submit-btn',
		endpointUrl: <?= json_encode(UIR . 'SelfReg/check_username/' . $token) ?>
	});

	if (personaEl && usernameEl) {
		var syncFromPersona = function() {
			if (!userEdited || usernameEl.value === '') {
				usernameEl.value = sanitizeUsername(personaEl.value);
				userEdited = false;
				if (triggerRecheck) triggerRecheck();
			}
		};
		personaEl.addEventListener('input', syncFromPersona);
		personaEl.addEventListener('blur',  syncFromPersona);
	}

	// Email typo suggestions ("Did you mean adf@me.com?") — same shared helper
	// the Park/Kingdom Create Player modals use.
	if (typeof window.initEmailSpellCheck === 'function') {
		window.initEmailSpellCheck('sr-email', 'sr-email-suggestion');
	}

	// A15: Client-side password match validation (inline error, not alert)
	if (formEl) {
		formEl.addEventListener('submit', function(e) {
			var pw     = document.getElementById('sr-password').value;
			var cpw    = document.getElementById('sr-confirm').value;
			var errEl  = document.getElementById('sr-pw-error');
			if (pw !== cpw) {
				e.preventDefault();
				if (errEl) errEl.style.display = 'block';
				return false;
			}
			if (errEl) errEl.style.display = 'none';
			// Disable button to prevent double-submit
			document.getElementById('sr-submit-btn').disabled = true;
			// Stop the countdown so it doesn't fire (and disable the submit button)
			// while the form POST is in flight.
			if (typeof timerInterval !== 'undefined' && timerInterval) {
				clearInterval(timerInterval);
			}
		});
	}

	// A5: Client-side countdown timer
	var expiresAt = Date.now() + <?= (int)($ttl_seconds ?? 900) ?> * 1000;
	var timerEl   = document.getElementById('sr-timer');
	var timerVal  = document.getElementById('sr-timer-value');
	var submitBtn = document.getElementById('sr-submit-btn');

	function updateTimer() {
		if (!timerEl || !timerVal) return;
		var remaining = Math.max(0, Math.floor((expiresAt - Date.now()) / 1000));
		if (remaining <= 0) {
			timerVal.textContent = 'Expired';
			timerEl.className = 'sr-timer sr-timer-expired';
			if (submitBtn) submitBtn.disabled = true;
			clearInterval(timerInterval);
			return;
		}
		var min = Math.floor(remaining / 60);
		var sec = remaining % 60;
		timerVal.textContent = min + ':' + (sec < 10 ? '0' : '') + sec;
		if (remaining < 120) {
			timerEl.className = 'sr-timer sr-timer-warning';
		} else {
			timerEl.className = 'sr-timer';
		}
	}

	updateTimer();
	var timerInterval = setInterval(updateTimer, 1000);
})();
</script>
<?php endif; ?>
