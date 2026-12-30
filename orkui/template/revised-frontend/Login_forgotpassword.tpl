<?php
	$error  = isset($error)  ? $error  : '';
	$detail = isset($detail) ? $detail : '';
	$isSuccess = (strlen($error) > 0 && stripos($error, 'sent') !== false);
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">

<style>
/* ===========================
   Forgot Password Page (fp-)
   =========================== */
.fp-wrap {
	max-width: 420px;
	margin: 40px auto;
	background: var(--ork-card-bg);
	border-radius: var(--ork-radius-2xl);
	box-shadow: var(--ork-shadow-panel);
	padding: 44px 40px 36px;
}
.fp-logo-row {
	display: flex;
	align-items: center;
	gap: 12px;
	margin-bottom: 28px;
}
.fp-logo-icon {
	font-size: var(--ork-font-size-5xl);
	color: var(--ork-blue-primary);
}
.fp-logo-text {
	font-size: var(--ork-font-size-2xl);
	font-weight: 700;
	color: #1a202c;
}
.fp-logo-text span { color: var(--ork-blue-primary); }
.fp-heading {
	font-size: var(--ork-font-size-4xl);
	font-weight: 700;
	color: #1a202c;
	margin: 0 0 6px 0;
	background: transparent !important;
	border: none !important;
	padding: 0 !important;
	border-radius: 0 !important;
	text-shadow: none !important;
}
.fp-subheading {
	font-size: var(--ork-font-size-base);
	color: var(--ork-text-muted);
	margin: 0 0 24px 0;
	line-height: 1.5;
}
.fp-field {
	margin-bottom: 0;
}
.fp-label {
	display: block;
	font-size: var(--ork-font-size-sm);
	font-weight: 600;
	color: var(--ork-text-body);
	text-transform: uppercase;
	letter-spacing: 0.5px;
	margin-bottom: 6px;
}
.fp-input {
	width: 100%;
	padding: 10px 12px;
	border: 1px solid var(--ork-input-border);
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-md);
	color: #2d3748;
	background: var(--ork-input-bg);
	transition: border-color 0.15s, box-shadow 0.15s;
	box-sizing: border-box;
}
.fp-input:focus {
	outline: none;
	border-color: #4299e1;
	box-shadow: var(--ork-shadow-focus-wide);
	background: var(--ork-card-bg);
}
.fp-divider {
	display: flex;
	align-items: center;
	gap: 10px;
	margin: 14px 0;
	color: var(--ork-text-hint);
	font-size: var(--ork-font-size-sm);
}
.fp-divider::before,
.fp-divider::after {
	content: '';
	flex: 1;
	height: 1px;
	background: var(--ork-divider);
}
.fp-btn {
	width: 100%;
	padding: 11px;
	background: var(--ork-blue-primary);
	color: #fff;
	border: none;
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-lg);
	font-weight: 600;
	cursor: pointer;
	transition: background 0.15s;
	margin-top: 20px;
}
.fp-btn:hover { background: #2a4a7f; }
.fp-back {
	display: block;
	margin-top: 16px;
	text-align: center;
	font-size: var(--ork-font-size-base);
	color: var(--ork-blue-link);
	text-decoration: none;
}
.fp-back:hover { text-decoration: underline; }
.fp-message {
	margin-top: 16px;
	padding: 10px 14px;
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-base);
	line-height: 1.5;
}
.fp-message-success {
	background: #f0fff4;
	border: 1px solid #9ae6b4;
	color: #276749;
}
.fp-message-error {
	background: #fff5f5;
	border: 1px solid #fed7d7;
	color: #c53030;
}
.fp-message-detail {
	font-weight: 600;
	margin-top: 4px;
}

/* ===========================
   Dark Mode
   =========================== */
html[data-theme="dark"] .fp-wrap {
	background: var(--ork-card-bg);
	box-shadow: var(--ork-shadow-panel);
}
html[data-theme="dark"] .fp-logo-icon {
	color: #90cdf4;
}
html[data-theme="dark"] .fp-logo-text {
	color: var(--ork-text);
}
html[data-theme="dark"] .fp-logo-text span {
	color: #90cdf4;
}
html[data-theme="dark"] .fp-heading {
	color: var(--ork-text);
}
html[data-theme="dark"] .fp-subheading {
	color: var(--ork-text-secondary);
}
html[data-theme="dark"] .fp-label {
	color: var(--ork-text-secondary);
}
html[data-theme="dark"] .fp-input {
	background: var(--ork-bg-secondary);
	border-color: var(--ork-border);
	color: var(--ork-text);
}
html[data-theme="dark"] .fp-input:focus {
	background: var(--ork-bg-tertiary);
	border-color: #63b3ed;
	box-shadow: var(--ork-shadow-focus-wide);
}
html[data-theme="dark"] .fp-divider {
	color: var(--ork-text-muted);
}
html[data-theme="dark"] .fp-divider::before,
html[data-theme="dark"] .fp-divider::after {
	background: var(--ork-border);
}
html[data-theme="dark"] .fp-btn {
	background: #2b4c7e;
}
html[data-theme="dark"] .fp-btn:hover {
	background: #3a5f96;
}
html[data-theme="dark"] .fp-back {
	color: #90cdf4;
}
html[data-theme="dark"] .fp-message-success {
	background: #1c4532;
	border-color: #276749;
	color: #9ae6b4;
}
html[data-theme="dark"] .fp-message-error {
	background: #742a2a;
	border-color: #c53030;
	color: #fed7d7;
}
</style>

<div class="fp-wrap">
	<div class="fp-logo-row">
		<i class="fas fa-shield-alt fp-logo-icon"></i>
		<div class="fp-logo-text">Amtgard <span>Online Record Keeper</span></div>
	</div>

	<h2 class="fp-heading">Reset your password</h2>
	<p class="fp-subheading">Enter both your username and email address and we'll send you a temporary password.</p>
	<p class="fp-subheading" style="margin-top:-6px">No email on your account, or can't remember your username? Any officer at your park can reset your account in person: ask them to open your player profile and use <strong>Reset with QR code</strong>.</p>

	<form action="<?= UIR ?>Login/forgotpassword/recover" method="POST">
		<div class="fp-field">
			<label class="fp-label" for="fp-username">Username</label>
			<input class="fp-input" type="text" id="fp-username" name="username" autocomplete="username" autofocus />
		</div>

		<div class="fp-divider">and</div>

		<div class="fp-field">
			<label class="fp-label" for="fp-email">Email address</label>
			<input class="fp-input" type="email" id="fp-email" name="email" autocomplete="email" />
		</div>

		<button type="submit" class="fp-btn">
			<i class="fas fa-paper-plane" style="margin-right:7px"></i> Send Reset Email
		</button>
	</form>

	<?php if (strlen($error) > 0): ?>
		<div class="fp-message <?= $isSuccess ? 'fp-message-success' : 'fp-message-error' ?>">
			<?= htmlspecialchars($error) ?>
			<?php if (strlen($detail) > 0): ?>
				<div class="fp-message-detail"><?= htmlspecialchars($detail) ?></div>
			<?php endif; ?>
		</div>
	<?php endif; ?>

	<a href="<?= UIR ?>Login" class="fp-back">
		<i class="fas fa-arrow-left" style="margin-right:5px;font-size:var(--ork-font-size-xs)"></i> Back to sign in
	</a>
</div>
