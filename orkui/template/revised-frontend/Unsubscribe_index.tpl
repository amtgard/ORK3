<?php
	// The Unsubscribe link in optional email (Controller_Unsubscribe::index).
	// Styles: the .acr-* block in revised.css, shared with Account Recovery.
	$link      = $link      ?? null;
	$done      = $done      ?? '';
	$failed    = $failed    ?? false;
	$action    = $action    ?? '';
	$essential = $essential ?? [];
	$essentialNames = strtolower(implode(' and ', array_column($essential, 'label')));
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">

<div class="acr-wrap">
	<div class="acr-header">
		<div class="acr-eyebrow">Online Record Keeper</div>
		<h1 class="acr-title"><i class="fas fa-envelope" aria-hidden="true"></i> Email Preferences</h1>
	</div>
	<div class="acr-body">

<?php if (!is_array($link)): ?>
		<div class="acr-state acr-state-bad" role="alert">
			<i class="fas fa-exclamation-circle acr-state-icon" aria-hidden="true"></i>
			<h2 class="acr-state-title">This link doesn't work</h2>
			<p>Sign in and open Email Preferences on the My Amtgard tab of your profile to choose what we send you.</p>
			<p><a class="acr-btn acr-btn-link" href="<?= UIR ?>Login/login">Sign in</a></p>
		</div>

<?php else: ?>
		<p class="acr-tied">These are the email settings for <strong><?= htmlspecialchars($link['Persona']) ?></strong>.</p>

	<?php if ($failed): ?>
		<div class="acr-error" role="alert">That wasn't saved. Please try again.</div>
	<?php elseif ($done !== ''): ?>
		<div class="acr-state acr-state-ok" role="status">
			<i class="fas fa-check-circle acr-state-icon" aria-hidden="true"></i>
			<h2 class="acr-state-title">You're unsubscribed</h2>
			<p><?= $done === 'all'
				? 'We won\'t send you any optional email.'
				: 'We won\'t send you "' . htmlspecialchars($link['Label']) . '" emails.' ?></p>
		</div>
	<?php elseif (!$link['All']): ?>
		<p>All optional email is already off.</p>
	<?php endif; ?>

	<?php if ($link['All']): ?>
		<form method="POST" action="<?= htmlspecialchars($action) ?>">
		<?php if ($link['On']): ?>
			<p>Stop emails about: <strong><?= htmlspecialchars($link['Label']) ?></strong>?</p>
			<button type="submit" class="acr-btn" name="Scope" value="type">Stop these emails</button>
		<?php endif; ?>
			<button type="submit" class="acr-btn" name="Scope" value="all" style="margin-top:10px;background:#718096">Stop all optional email</button>
		</form>
	<?php endif; ?>

		<p class="acr-hint" style="margin-top:18px">
			You will still get essential messages about your account: <?= htmlspecialchars($essentialNames) ?>. These can't be turned off.
		</p>
		<p class="acr-hint">
			To turn an email back on, sign in and open
			<a href="<?= UIR ?>Player/profile/<?= (int)$link['MundaneId'] ?>&amp;email_preferences=1">Email Preferences</a>.
		</p>
<?php endif; ?>
	</div>
</div>
