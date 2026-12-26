<?php
/* A kingdom's Email Settings (controller.EmailSettings::kingdom); script/email-console.js does the work.
   $Emails: EmailStatus::Emails() for the kingdom, or null. $Changes: EmailSwitch::Changes(). */
$esBy = static fn (array $e): string => isset($Changes[$e['type']])
	? 'Turned ' . ($e['on'] ? 'on' : 'off') . ' by ' . ($Changes[$e['type']]['by'] ?: 'someone') . ', ' . date('M j, Y', (int) strtotime($Changes[$e['type']]['at'])) . '.' : '';
$esNew = count(array_filter($Emails ?? [], static fn (array $e): bool => $e['new']));
$esOrkAll = $Emails !== null && $Emails !== [] && array_filter($Emails, static fn (array $e): bool => !$e['ork_off']) === [];
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/email-designer.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/email-designer.css') ?>">

<div class="cp-hero">
	<div class="cp-hero-content">
		<div class="cp-hero-icon"><i class="fas fa-envelope-open-text"></i></div>
		<div class="cp-hero-info">
			<h1 class="cp-hero-title">Email Settings</h1>
			<div class="cp-hero-sub">Which emails the ORK sends to players in <?= htmlspecialchars($KingdomName) ?></div>
			<div class="cp-hero-badges">
				<a class="cp-hero-badge" href="<?= UIR ?>Kingdom/profile/<?= $KingdomId ?>" style="text-decoration:none"><i class="fas fa-arrow-left"></i> Back to <?= htmlspecialchars($KingdomName) ?></a>
			</div>
		</div>
	</div>
</div>

<section class="ed-card" id="ec-emails">
	<h2>Emails</h2>
<?php if ($Emails === null): ?>
	<p class="ed-error">The settings could not be read. Try again in a few minutes.</p>
<?php else: ?>
	<p class="ed-note">This is for players whose home park is in <?= htmlspecialchars($KingdomName) ?>. Everything starts off, so they get only what you turn on. Players can still turn most of these off for themselves. Descriptions are the ones players see. Numbers are for the last 30 days.</p>
<?php if ($esOrkAll): ?>
	<p class="ed-error">All of these are turned off across Amtgard right now, so none is sent whatever you choose here.</p>
<?php endif; ?>
	<p class="ed-error" id="ec-error" role="alert" hidden></p>
	<div class="ec-review" id="ec-review"<?= $esNew > 0 ? '' : ' hidden' ?>>
		<p><span class="ork-review-dot" aria-hidden="true"></span> Your players aren't getting the emails marked with a red dot. Turn on the ones you want, then leave the rest off to clear the dots.</p>
		<button type="button" class="pn-btn pn-btn-secondary" data-bulk="rest">Leave the rest off</button>
	</div>
<?php if (!$esOrkAll): ?>
	<div class="ec-bulk">
		<button type="button" class="pn-btn pn-btn-secondary" data-bulk="on">Turn all on</button>
		<button type="button" class="pn-btn pn-btn-secondary" data-bulk="off">Turn all off</button>
	</div>
<?php endif; ?>
	<div id="ec-list">
<?php foreach ($Emails as $esE): $esType = htmlspecialchars($esE['type']); ?>
		<div class="ec-row">
			<label class="ec-main" for="ec-<?= $esType ?>"><strong><?= htmlspecialchars($esE['name']) ?><?php if ($esE['new']): ?> <span class="ork-review-dot" role="img" aria-label="Not reviewed yet" title="Not reviewed yet"></span><?php endif; ?></strong> <?= htmlspecialchars($esE['detail']) ?>
				<?php if ($esE['ork_off']): ?>Turned off across Amtgard, so you can't turn it on.<?php else: ?><span data-by="<?= $esType ?>"><?= htmlspecialchars($esBy($esE)) ?></span><?php endif; ?></label>
			<span class="ec-counts"><?= number_format($esE['sent']) ?> sent</span>
			<input type="checkbox" role="switch" class="ec-switch" id="ec-<?= $esType ?>" data-type="<?= $esType ?>" data-name="<?= htmlspecialchars($esE['name']) ?>"<?= $esE['ork_off'] ? ' disabled' : ($esE['on'] ? ' checked' : '') ?>>
		</div>
<?php endforeach; ?>
	</div>
	<p class="ed-note">Password resets and verification codes are always sent, because players need them to get into their accounts.</p>
<?php endif; ?>
</section>

<script>
window.ecConfig = {
	turn: <?= json_encode(UIR . 'EmailSettings/turn/' . $KingdomId) ?>,
	warn: {
		off: 'Your players will get nothing from the ORK but password resets and verification codes. New players won\'t get the welcome email.',
		welcome: 'New players in your kingdom will get no email when they register.'
	}
};
</script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/revised.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/revised.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/email-console.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/email-console.js') ?>"></script>
