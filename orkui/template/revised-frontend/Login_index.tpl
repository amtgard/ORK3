<?php
	$error           = isset($error)           ? $error           : '';
	$detail          = isset($detail)          ? $detail          : '';
	$refusal         = isset($refusal)         ? $refusal         : '';
	$session_message = isset($session_message) ? $session_message : '';
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">

<style>
/* ===========================
   Login Page (lg-)
   =========================== */
.lg-wrap {
	display: flex;
	align-items: stretch;
	gap: 0;
	min-height: 560px;
	border-radius: var(--ork-radius-2xl);
	overflow: hidden;
	box-shadow: var(--ork-shadow-panel);
	margin: 24px auto;
	max-width: 920px;
}

/* Left panel — form */
.lg-form-panel {
	flex: 0 0 380px;
	background: var(--ork-card-bg);
	padding: 44px 40px 36px;
	display: flex;
	flex-direction: column;
}
.lg-logo-row {
	display: flex;
	align-items: center;
	gap: 12px;
	margin-bottom: 28px;
}
.lg-logo-sword {
	font-size: var(--ork-font-size-5xl);
	color: var(--ork-blue-primary);
}
.lg-logo-text {
	font-size: var(--ork-font-size-3xl);
	font-weight: 700;
	color: var(--ork-text-strong);
	letter-spacing: 0.3px;
}
.lg-logo-text span {
	color: var(--ork-blue-primary);
}
.lg-heading {
	font-size: var(--ork-font-size-4xl);
	font-weight: 700;
	color: var(--ork-text-strong);
	margin: 0 0 4px 0;
	background: transparent !important;
	border: none !important;
	padding: 0 !important;
	border-radius: 0 !important;
	text-shadow: none !important;
}
.lg-subheading {
	font-size: var(--ork-font-size-base);
	color: var(--ork-text-muted);
	margin: 0 0 24px 0;
}
.lg-field {
	margin-bottom: 16px;
}
.lg-label {
	display: block;
	font-size: var(--ork-font-size-sm);
	font-weight: 600;
	color: var(--ork-text-body);
	text-transform: uppercase;
	letter-spacing: 0.5px;
	margin-bottom: 6px;
}
.lg-input {
	width: 100%;
	padding: 10px 12px;
	border: 1px solid var(--ork-input-border);
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-md);
	color: var(--ork-text);
	background: var(--ork-input-bg);
	transition: border-color 0.15s, box-shadow 0.15s;
	box-sizing: border-box;
}
.lg-input:focus {
	outline: none;
	border-color: var(--ork-focus-ring);
	box-shadow: var(--ork-shadow-focus-wide);
	background: var(--ork-card-bg);
}
.lg-btn-primary {
	width: 100%;
	padding: 11px;
	background: var(--ork-btn-primary-bg);
	color: var(--ork-text-on-accent);
	border: none;
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-lg);
	font-weight: 600;
	cursor: pointer;
	transition: background 0.15s, transform 0.1s;
	margin-top: 4px;
}
.lg-btn-primary:hover {
	background: var(--ork-btn-primary-hover-bg);
}
.lg-btn-primary:active {
	transform: scale(0.98);
}
.lg-divider {
	display: flex;
	align-items: center;
	gap: 10px;
	margin: 18px 0;
	color: var(--ork-text-hint);
	font-size: var(--ork-font-size-sm);
}
.lg-divider::before,
.lg-divider::after {
	content: '';
	flex: 1;
	height: 1px;
	background: var(--ork-divider);
}
.lg-btn-oauth {
	width: 100%;
	padding: 10px 12px;
	background: var(--ork-card-bg);
	border: 1px solid var(--ork-border-dark);
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-md);
	font-weight: 500;
	color: var(--ork-text);
	cursor: pointer;
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 10px;
	transition: background 0.15s, border-color 0.15s;
}
.lg-btn-oauth:hover {
	background: var(--ork-surface-light);
	border-color: var(--ork-text-hint);
}
.lg-btn-oauth img {
	height: 22px;
	width: auto;
}
.lg-links {
	margin-top: 16px;
	font-size: var(--ork-font-size-base);
	color: var(--ork-text-muted);
	display: flex;
	flex-direction: column;
	gap: 6px;
}
.lg-links a {
	color: var(--ork-blue-link);
	text-decoration: none;
}
.lg-links a:hover {
	text-decoration: underline;
}
.lg-no-account {
	margin-top: 20px;
	padding: 12px 14px;
	background: var(--ork-alert-info-bg);
	border: 1px solid var(--ork-line-info);
	border-radius: var(--ork-radius-lg);
	font-size: var(--ork-font-size-base);
	color: var(--ork-text-info);
	line-height: 1.5;
}
.lg-no-account i {
	margin-right: 6px;
	opacity: 0.75;
}
.lg-error {
	margin-top: 14px;
	padding: 10px 12px;
	background: var(--ork-bg-danger-soft);
	border: 1px solid var(--ork-line-danger-soft);
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-base);
	color: var(--ork-status-danger);
}
.lg-error-detail {
	font-weight: 600;
	margin-top: 4px;
}
.lg-session-notice {
	margin-top: 0;
	margin-bottom: 16px;
	padding: 10px 14px;
	background: var(--ork-alert-info-bg);
	border: 1px solid var(--ork-line-info);
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-base);
	color: var(--ork-text-info);
	display: flex;
	align-items: center;
	gap: 8px;
}

/* Right panel — features */
.lg-features-panel {
	flex: 1;
	background: linear-gradient(145deg, var(--ork-bg-navy) 0%, color-mix(in srgb, var(--ork-bg-navy) 45%, var(--ork-btn-primary-bg)) 60%);
	padding: 44px 40px;
	display: flex;
	flex-direction: column;
	color: var(--ork-text-on-accent);
	position: relative;
	overflow: hidden;
}
.lg-features-panel::before {
	content: '';
	position: absolute;
	top: -60px; right: -60px;
	width: 280px; height: 280px;
	border-radius: 50%;
	background: rgba(255,255,255,0.04);
}
.lg-features-panel::after {
	content: '';
	position: absolute;
	bottom: -80px; left: -40px;
	width: 220px; height: 220px;
	border-radius: 50%;
	background: rgba(255,255,255,0.04);
}
.lg-features-heading {
	font-size: var(--ork-font-size-3xl);
	font-weight: 700;
	margin: 0 0 6px 0;
	color: var(--ork-text-on-accent);
	background: transparent !important;
	border: none !important;
	padding: 0 !important;
	border-radius: 0 !important;
	text-shadow: none !important;
	position: relative;
	z-index: 1;
}
.lg-features-sub {
	font-size: var(--ork-font-size-base);
	color: rgba(255,255,255,0.65);
	margin: 0 0 28px 0;
	position: relative;
	z-index: 1;
}
.lg-feature-list {
	list-style: none;
	margin: 0 0 28px 0;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 16px;
	position: relative;
	z-index: 1;
}
.lg-feature-item {
	display: flex;
	align-items: flex-start;
	gap: 14px;
}
.lg-feature-icon {
	flex-shrink: 0;
	width: 36px;
	height: 36px;
	border-radius: var(--ork-radius-lg);
	background: rgba(255,255,255,0.12);
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: var(--ork-font-size-xl);
	color: color-mix(in srgb, var(--ork-focus-ring) 50%, var(--ork-text-on-accent));
}
.lg-feature-text strong {
	display: block;
	font-size: var(--ork-font-size-md);
	font-weight: 600;
	color: var(--ork-text-on-accent);
	margin-bottom: 2px;
}
.lg-feature-text span {
	font-size: var(--ork-font-size-sm);
	color: rgba(255,255,255,0.6);
	line-height: 1.4;
}
.lg-benefits-heading {
	font-size: var(--ork-font-size-base);
	font-weight: 700;
	text-transform: uppercase;
	letter-spacing: 0.8px;
	color: rgba(255,255,255,0.5);
	margin: 0 0 12px 0;
	position: relative;
	z-index: 1;
}
.lg-benefit-tags {
	display: grid;
	grid-template-columns: 1fr 1fr;
	gap: 8px;
	position: relative;
	z-index: 1;
}
.lg-benefit-tag {
	padding: 7px 11px;
	border-radius: var(--ork-radius-lg);
	background: rgba(255,255,255,0.1);
	border: 1px solid rgba(255,255,255,0.18);
	font-size: var(--ork-font-size-sm);
	color: rgba(255,255,255,0.85);
	display: flex;
	align-items: center;
	gap: 7px;
}
.lg-benefit-tag i {
	font-size: var(--ork-font-size-xs);
	opacity: 0.75;
}

/* Responsive */
@media (max-width: 700px) {
	.lg-wrap {
		flex-direction: column;
		max-width: 100%;
		border-radius: var(--ork-radius-lg);
	}
	.lg-form-panel {
		flex: unset;
		padding: 32px 24px 28px;
	}
	.lg-features-panel {
		padding: 28px 24px;
	}
}
/* =====================================================
   DARK MODE — Login page (.lg-*)
   Left panel (form) goes dark; right panel already dark.
   ===================================================== */
html[data-theme="dark"] .lg-form-panel { background: var(--ork-card-bg); }
html[data-theme="dark"] .lg-logo-sword { color: var(--ork-link-bright); }
html[data-theme="dark"] .lg-logo-text { color: var(--ork-text); }
html[data-theme="dark"] .lg-logo-text span { color: var(--ork-link-bright); }
html[data-theme="dark"] .lg-heading { color: var(--ork-text) !important; }
html[data-theme="dark"] .lg-subheading { color: var(--ork-text-muted); }
html[data-theme="dark"] .lg-label { color: var(--ork-text-secondary); }
html[data-theme="dark"] .lg-input { background: var(--ork-input-bg); border-color: var(--ork-input-border); color: var(--ork-text); }
html[data-theme="dark"] .lg-input:focus { background: var(--ork-input-bg); border-color: var(--ork-link); }
html[data-theme="dark"] .lg-divider { color: var(--ork-text-muted); }
html[data-theme="dark"] .lg-divider::before,
html[data-theme="dark"] .lg-divider::after { background: var(--ork-border); }
html[data-theme="dark"] .lg-btn-oauth { background: var(--ork-bg-secondary); border-color: var(--ork-border); color: var(--ork-text); }
html[data-theme="dark"] .lg-btn-oauth:hover { background: var(--ork-bg-tertiary); border-color: var(--ork-border); }
html[data-theme="dark"] .lg-links { color: var(--ork-text-muted); }
html[data-theme="dark"] .lg-links a { color: var(--ork-link); }
</style>

<div class="lg-wrap">

	<!-- =============================================
	     LEFT: Login Form
	     ============================================= -->
	<div class="lg-form-panel">
		<div class="lg-logo-row">
			<i class="fas fa-shield-alt lg-logo-sword"></i>
			<div class="lg-logo-text">Amtgard <span>Online Record Keeper</span></div>
		</div>

		<?php if (strlen($session_message) > 0): ?>
			<div class="lg-session-notice">
				<i class="fas fa-sign-in-alt"></i> <?= htmlspecialchars($session_message) ?>
			</div>
		<?php endif; ?>

		<h2 class="lg-heading">Welcome back</h2>
		<p class="lg-subheading">Sign in to access your records and community</p>

		<form action="<?= UIR ?>Login/login" method="POST" id="lg-form">
			<div class="lg-field">
				<label class="lg-label" for="lg-username">Username</label>
				<input class="lg-input" type="text" id="lg-username" name="username" autocomplete="username" autofocus />
			</div>
			<div class="lg-field">
				<label class="lg-label" for="lg-password">Password</label>
				<input class="lg-input" type="password" id="lg-password" name="password" autocomplete="current-password" value="<?= htmlspecialchars($_GET['pw'] ?? '') ?>" />
			</div>
			<button type="submit" class="lg-btn-primary" id="lg-submit-btn">
				<i class="fas fa-sign-in-alt" style="margin-right:7px"></i> Sign In
			</button>
		</form>
		<script>
		// Plain full-page POST (no fetch/JS elsewhere on this page) — a
		// double-tap or a slow-network second tap fires two independent
		// logins, each minting its own ork_session row. Disabling the button
		// on submit doesn't cancel the in-flight submission; it just makes a
		// second click/Enter a no-op until the page navigates away. A failed
		// login re-renders this page fresh, so there's nothing to reset.
		(function() {
			var form = document.getElementById('lg-form');
			var btn  = document.getElementById('lg-submit-btn');
			form.addEventListener('submit', function() {
				if (btn.disabled) return;
				btn.disabled = true;
				btn.innerHTML = '<i class="fas fa-spinner fa-spin" style="margin-right:7px"></i> Signing In…';
			});
		})();
		</script>

		<div class="lg-divider">or</div>

		<button type="button" class="lg-btn-oauth" onclick="window.location='<?= UIR ?>Login/login_oauth'">
			<img src="<?= HTTP_ASSETS ?>images/amtgard_idp_favicon.png" alt="Amtgard IDP" />
			Sign in with Amtgard
		</button>

		<div class="lg-links">
			<a href="<?= UIR ?>Login/forgotpassword"><i class="fas fa-key" style="margin-right:4px;opacity:0.6"></i>Forgot your password?</a>
		</div>
		<p class="lg-links" style="margin-top:6px;font-size:var(--ork-font-size-sm);line-height:1.5;opacity:0.85">
			No email on your account, or can't remember your username? Any officer at your park can reset it for you in person from your player profile.
		</p>

		<?php if (strlen($error) > 0): ?>
			<div class="lg-error">
				<?php if (strlen($refusal) > 0): ?>
					<?= htmlspecialchars($refusal) ?>
				<?php else: ?>
					Login failed. If you cannot remember your password, use the <strong>Forgot your password?</strong> link above.
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<div class="lg-no-account">
			<i class="fas fa-info-circle"></i>
			<strong>Don't have an account?</strong> Your local park's officers can create one for you as you start participating.
			Reach out to your park officers to get started.
		</div>
	</div>

	<!-- =============================================
	     RIGHT: Features & Benefits
	     ============================================= -->
	<div class="lg-features-panel">
		<h3 class="lg-features-heading">The Online Record Keeper</h3>
		<p class="lg-features-sub">Everything you need to track your Amtgard journey</p>

		<ul class="lg-feature-list">
			<li class="lg-feature-item">
				<div class="lg-feature-icon"><i class="fas fa-calendar-check"></i></div>
				<div class="lg-feature-text">
					<strong>Attendance Tracking</strong>
					<span>Every battle game counts. Your attendance record is maintained for dues and class credit purposes.</span>
				</div>
			</li>
			<li class="lg-feature-item">
				<div class="lg-feature-icon"><i class="fas fa-chess-king"></i></div>
				<div class="lg-feature-text">
					<strong>Class Levels &amp; Progression</strong>
					<span>Track your character class levels across Warrior, Wizard, Healer, Scout, and all other classes.</span>
				</div>
			</li>
			<li class="lg-feature-item">
				<div class="lg-feature-icon"><i class="fas fa-medal"></i></div>
				<div class="lg-feature-text">
					<strong>Awards &amp; Titles</strong>
					<span>Celebrate your wins! View your full award history and titles earned across all your parks.</span>
				</div>
			</li>
			<li class="lg-feature-item">
				<div class="lg-feature-icon"><i class="fas fa-map-marked-alt"></i></div>
				<div class="lg-feature-text">
					<strong>Parks &amp; Kingdoms</strong>
					<span>Find parks near you, see upcoming events, and explore the broader Amtgard community.</span>
				</div>
			</li>
			<li class="lg-feature-item">
				<div class="lg-feature-icon"><i class="fas fa-scroll"></i></div>
				<div class="lg-feature-text">
					<strong>Officer Rosters &amp; History</strong>
					<span>See who holds office, track officer terms, and browse your kingdom's leadership history.</span>
				</div>
			</li>
		</ul>

		<p class="lg-benefits-heading">When you log in you can</p>
		<div class="lg-benefit-tags">
			<span class="lg-benefit-tag"><i class="fas fa-star"></i> Recommend awards</span>
			<span class="lg-benefit-tag"><i class="fas fa-user-edit"></i> Edit your profile</span>
			<span class="lg-benefit-tag"><i class="fas fa-users"></i> Manage your park</span>
			<span class="lg-benefit-tag"><i class="fas fa-trophy"></i> Log attendance</span>
			<span class="lg-benefit-tag"><i class="fas fa-calendar-plus"></i> Create events</span>
			<span class="lg-benefit-tag"><i class="fas fa-shield-alt"></i> View more reports</span>
		</div>
	</div>

</div>
