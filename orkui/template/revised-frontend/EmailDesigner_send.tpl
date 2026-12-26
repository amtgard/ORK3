<?php
/* Choosing who gets a newsletter or announcement (controller.EmailDesigner::send); script/email-send.js does the work.
   $Email: EmailDesign::Load(). $Problems: EmailDesign::Problems() of its draft. $Options: Model_EmailMailing::options().
   $History: EmailMailing::History(), or null. */
$edJson = static fn ($v): string => (string) json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
$edMonths = static fn (int $m): string => $m % 12 === 0 ? ($m === 12 ? 'year' : $m / 12 . ' years') : $m . ' months';
$edEdit = UIR . 'EmailDesigner/edit/' . htmlspecialchars($Email['type']);
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/email-designer.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/email-designer.css') ?>">

<div class="ed-bar">
	<a href="<?= $edEdit ?>" class="ed-back" aria-label="Back to the email"><i class="fas fa-arrow-left"></i></a>
	<h1><?= htmlspecialchars($Email['draft']['name']) ?></h1>
	<span class="ed-status">Subject: <?= htmlspecialchars($Email['draft']['subject']) ?: 'none yet' ?></span>
</div>

<?php if ($Options['missing'] !== [] || $Problems !== []): ?>
<section class="ed-card ed-bad">
	<h2>Not ready to send</h2>
<?php if ($Problems !== []): ?>
	<p class="ed-note">The email has something to fix: <?= htmlspecialchars($Problems[0]['text']) ?> <a href="<?= $edEdit ?>">Open the editor</a></p>
<?php endif; ?>
<?php if ($Options['missing'] !== []): ?>
	<p class="ed-note">This server still needs, in its config.php (see docs/email.md):</p>
	<ul class="ed-problems">
<?php foreach ($Options['missing'] as $edNeed): ?>
		<li><?= htmlspecialchars($edNeed) ?></li>
<?php endforeach; ?>
	</ul>
<?php endif; ?>
</section>
<?php endif; ?>

<div class="ed-layout ed-send">
	<form class="ed-card" id="es-form">
		<h2>Who gets it</h2>
		<fieldset class="ed-field">
			<legend>Where</legend>
			<label class="es-pick"><input type="radio" name="where" value="some" checked> Chosen kingdoms and parks</label>
			<label class="es-pick"><input type="radio" name="where" value="all"> All of Amtgard</label>
		</fieldset>
		<div id="es-places">
			<div class="es-chips" id="es-chips"></div>
			<div class="ed-field">
				<label for="es-q">Add a kingdom or park</label>
				<input type="search" id="es-q" autocomplete="off" placeholder="Type a name">
				<div class="ed-menu" id="es-menu" hidden></div>
			</div>
		</div>
		<div class="ed-field">
			<label for="es-role">Players</label>
			<select id="es-role">
<?php foreach ($Options['roles'] as $edRole => $edName): ?>
				<option value="<?= htmlspecialchars($edRole) ?>"><?= htmlspecialchars($edName) ?></option>
<?php endforeach; ?>
			</select>
			<p class="ed-hint" id="es-role-hint" hidden>Current officers, by where they hold office rather than their home park.</p>
		</div>
		<div class="ed-two">
			<div class="ed-field">
				<label for="es-within">Signed in at a park</label>
				<select id="es-within">
					<option value="0">At any time, or never</option>
<?php foreach ($Options['months'] as $edM): ?>
					<option value="<?= $edM ?>"<?= $edM === 12 ? ' selected' : '' ?>>In the last <?= $edMonths($edM) ?></option>
<?php endforeach; ?>
				</select>
			</div>
			<div class="ed-field">
				<label for="es-away">But not lately</label>
				<select id="es-away">
					<option value="0">It doesn't matter</option>
<?php foreach ($Options['months'] as $edM): ?>
					<option value="<?= $edM ?>">Not in the last <?= $edMonths($edM) ?></option>
<?php endforeach; ?>
				</select>
			</div>
		</div>
		<p class="ed-hint es-warn" id="es-old" hidden><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> This includes players who haven't signed in for over two years. Their addresses bounce the most, and too many bounces can get all of the ORK's email shut off, password resets included.</p>
<?php if ($History): ?>
		<label class="es-pick"><input type="checkbox" id="es-again"> Also send it to people who already got it</label>
		<p class="ed-hint">Left off, anyone sent this email in the last 90 days is skipped.</p>
<?php endif; ?>
	</form>

	<section class="ed-card ed-preview" aria-live="polite">
		<h2>What will happen</h2>
		<p class="es-total"><strong id="es-to">0</strong> <span id="es-to-label">people will get it</span></p>
		<p class="ed-note" id="es-note"></p>
		<dl class="es-why" id="es-why"></dl>
		<p class="ed-error" id="es-error" role="alert" hidden></p>
		<button type="button" class="pn-btn pn-btn-primary" id="es-send" disabled>Send</button>
	</section>
</div>

<section class="ed-card" id="es-history" hidden>
	<h2>Sent so far</h2>
	<div id="es-rows"></div>
</section>

<script>
window.edConfig = {
	uir: <?= $edJson(UIR) ?>,
	type: <?= $edJson($Email['type']) ?>,
	name: <?= $edJson($Email['draft']['name']) ?>,
	revision: <?= (int) $Email['revision'] ?>,
	ready: <?= $edJson($Options['missing'] === [] && $Problems === []) ?>,
	places: <?= $edJson($Options['places']) ?>,
	history: <?= $edJson($History ?? []) ?>
};
</script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/revised.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/revised.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/email-send.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/email-send.js') ?>"></script>
