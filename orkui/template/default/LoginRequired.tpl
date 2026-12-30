<?php
	// Generic logged-out face of a login-gated page; see Controller::require_login().
	// $preview: kicker, heading, lines[], image, button. The link-preview card
	// itself is the og block in the theme head; this body is for the person.
	$preview = is_array($preview ?? null) ? $preview : [];
	$_lrKicker  = (string)($preview['kicker'] ?? '');
	$_lrHeading = (string)($preview['heading'] ?? 'Login required');
	$_lrLines   = is_array($preview['lines'] ?? null) ? $preview['lines'] : [];
	$_lrImage   = (string)($preview['image'] ?? '');
	$_lrButton  = (string)($preview['button'] ?? 'Log in to continue');
?>
<style>
.lr-wrap { max-width: 480px; margin: 32px auto; background: var(--ork-card-bg); border-radius: var(--ork-radius-2xl); box-shadow: var(--ork-shadow-panel); overflow: hidden; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
.lr-head { display: flex; align-items: center; gap: 16px; padding: 24px 24px 16px; }
.lr-head img { width: 72px; height: 72px; object-fit: contain; border-radius: var(--ork-radius-lg); flex: none; background: var(--ork-bg-tertiary); }
.lr-kicker { font-size: var(--ork-font-size-sm); letter-spacing: 0.06em; text-transform: uppercase; color: var(--ork-text-muted); margin: 0 0 4px; }
.lr-heading { font-size: var(--ork-font-size-4xl); font-weight: 700; color: var(--ork-text-strong); margin: 0; line-height: 1.2; }
.lr-body { padding: 0 24px 28px; }
.lr-line { margin: 0 0 8px; color: var(--ork-text-secondary); font-size: var(--ork-font-size-lg); line-height: 1.4; }
.lr-btn { display: block; text-align: center; margin-top: 20px; padding: 14px; border-radius: var(--ork-radius-lg); background: var(--ork-btn-bright-bg); color: var(--ork-text-on-accent) !important; font-weight: 600; font-size: var(--ork-font-size-xl); text-decoration: none; }
.lr-btn:hover { background: var(--ork-btn-bright-hover-bg); }
@media (max-width: 520px) { .lr-wrap { margin: 0; border-radius: 0; box-shadow: none; min-height: 100vh; } }
</style>
<div class="lr-wrap">
	<div class="lr-head">
		<?php if ($_lrImage !== '') : ?>
			<img src="<?= htmlspecialchars($_lrImage) ?>" alt="">
		<?php endif; ?>
		<div>
			<?php if ($_lrKicker !== '') : ?>
				<p class="lr-kicker"><?= htmlspecialchars($_lrKicker) ?></p>
			<?php endif; ?>
			<h1 class="lr-heading"><?= htmlspecialchars($_lrHeading) ?></h1>
		</div>
	</div>
	<div class="lr-body">
		<?php foreach ($_lrLines as $_lrLine) : ?>
			<p class="lr-line"><?= htmlspecialchars($_lrLine) ?></p>
		<?php endforeach; ?>
		<a class="lr-btn" href="<?= UIR ?>Login/login"><i class="fas fa-sign-in-alt"></i> <?= htmlspecialchars($_lrButton) ?></a>
	</div>
</div>
