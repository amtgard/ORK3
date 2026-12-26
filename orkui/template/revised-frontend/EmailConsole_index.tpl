<?php
/* Email Console (controller.EmailConsole::index); script/email-console.js does the work.
   $Health: EmailStatus::Health(). $Emails: EmailStatus::Emails(), or null. $AllOn: the switch for everything.
   $Kingdoms: EmailStatus::Kingdoms(). $Failures: EmailStatus::Failures(). $Delivery: EmailFeedback::Summary(), or null. $Mailings: EmailMailing::Recent(). */
$ecDate = static fn (string $d): string => date('M j, Y', (int) strtotime($d));
$ecState = ['ok' => 'OK', 'warn' => 'Check this', 'bad' => 'Not working'];
$ecBad = count(array_filter($Health, static fn (array $h): bool => $h['state'] !== 'ok'));
$ecRow = static function (array $e): void { ?>
	<div class="ec-row">
		<label class="ec-main" for="ec-<?= htmlspecialchars($e['type']) ?>"><strong><?= htmlspecialchars($e['name']) ?></strong> <?= htmlspecialchars($e['detail']) ?></label>
		<span class="ec-counts"><?php if ($e['account']): ?>Sent directly, not counted<?php else: ?><?= number_format($e['sent']) ?> sent<?= $e['skipped'] ? ', ' . number_format($e['skipped']) . ' skipped' : '' ?><?= $e['failed'] ? ', ' . number_format($e['failed']) . ' failed' : '' ?><?php endif; ?></span>
		<a class="ec-edit" href="<?= UIR ?>EmailDesigner<?= $e['edit'] === '' ? '' : '/edit/' . htmlspecialchars($e['edit']) ?>" aria-label="<?= htmlspecialchars(($e['edit'] === '' ? 'Write and send: ' : 'Edit: ') . $e['name']) ?>"><?= $e['edit'] === '' ? 'Write' : 'Edit' ?></a>
		<input type="checkbox" role="switch" class="ec-switch" id="ec-<?= htmlspecialchars($e['type']) ?>" data-type="<?= htmlspecialchars($e['type']) ?>" data-name="<?= htmlspecialchars($e['name']) ?>"<?= $e['on'] ? ' checked' : '' ?>>
	</div>
<?php };
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/email-designer.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/email-designer.css') ?>">

<div class="cp-hero">
	<div class="cp-hero-content">
		<div class="cp-hero-icon"><i class="fas fa-envelope-open-text"></i></div>
		<div class="cp-hero-info">
			<h1 class="cp-hero-title">Email Console</h1>
			<div class="cp-hero-sub">Check, turn on or off, and write the emails the ORK sends</div>
			<div class="cp-hero-badges">
				<span class="cp-hero-badge"><i class="fas fa-shield-alt"></i> Admins only</span>
				<a class="cp-hero-badge" href="<?= UIR ?>EmailDesigner" style="text-decoration:none"><i class="fas fa-pencil-alt"></i> Email Designer</a>
				<a class="cp-hero-badge" href="<?= UIR ?>Admin" style="text-decoration:none"><i class="fas fa-arrow-left"></i> Back to Admin</a>
			</div>
		</div>
	</div>
</div>

<section class="ed-card">
	<h2>Email Status</h2>
	<p class="ed-note"><?= $ecBad === 0 ? 'Everything is working.' : ($ecBad === 1 ? 'One thing needs' : $ecBad . ' things need') . ' attention.' ?></p>
	<ul class="ec-health">
<?php foreach ($Health as $ecH): ?>
		<li><span><strong><?= htmlspecialchars($ecH['name']) ?></strong> <?= htmlspecialchars($ecH['detail']) ?></span> <span class="ed-state ec-<?= $ecH['state'] ?>"><?= $ecState[$ecH['state']] ?></span></li>
<?php endforeach; ?>
	</ul>
</section>

<section class="ed-card" id="ec-emails">
	<h2>Emails</h2>
<?php if ($Emails === null): ?>
	<p class="ed-error">The switches could not be read, so only essential email is being sent.</p>
<?php else: ?>
	<p class="ed-note">Turning one off stops it for everyone, and drops any copies still waiting. Players also have their own choices in Email Preferences. Numbers are for the last 30 days.</p>
	<p class="ed-error" id="ec-error" role="alert" hidden></p>
	<div class="ec-row ec-all">
		<label class="ec-main" for="ec-all"><strong>All of these</strong> Off stops everything in this list, and anything added later. Each one keeps its own setting.</label>
		<input type="checkbox" role="switch" class="ec-switch" id="ec-all" data-type="*" data-name="All of these"<?= $AllOn ? ' checked' : '' ?>>
	</div>
	<div id="ec-list"<?= $AllOn ? '' : ' class="ec-off"' ?>>
<?php array_map($ecRow, array_filter($Emails, static fn (array $e): bool => !$e['account'])); ?>
	</div>
	<h3 class="ec-sub">Getting into an account</h3>
<?php array_map($ecRow, array_filter($Emails, static fn (array $e): bool => $e['account'])); ?>
<?php endif; ?>
</section>

<section class="ed-card">
	<h2>Kingdoms</h2>
	<p class="ed-note">A kingdom's players get only what their kingdom has turned on, apart from password resets and verification codes. Everything starts off. Kingdoms choose in Email Settings, on the Admin Tasks tab of their page, where a red dot shows until they have reviewed every email.</p>
<?php foreach ($Kingdoms as $ecK): ?>
	<a class="es-row ec-link" href="<?= UIR ?>EmailSettings/kingdom/<?= $ecK['id'] ?>">
		<span class="ed-row-main"><strong><?= htmlspecialchars($ecK['name']) ?></strong><?= $ecK['on'] === '' ? 'Nothing on' : 'On: ' . htmlspecialchars($ecK['on']) ?></span>
<?php if ($ecK['new'] > 0): ?>
		<span class="ec-counts"><?= $ecK['new'] ?> not reviewed</span>
<?php endif; ?>
	</a>
<?php endforeach; ?>
</section>

<section class="ed-card">
	<h2>Look up a player</h2>
	<p class="ed-note">See what they were sent in the last 90 days, and why they might not be getting something.</p>
	<div class="ed-field ec-find">
		<label for="ec-q">Player</label>
		<input type="search" id="ec-q" autocomplete="off" placeholder="Search players">
		<div class="ed-menu" id="ec-menu" hidden></div>
	</div>
	<div id="ec-player" aria-live="polite"></div>
</section>

<section class="ed-card">
	<h2>Newsletters and announcements</h2>
<?php if ($Mailings === []): ?>
	<p class="ed-note">None has been sent yet.</p>
<?php endif; ?>
<?php foreach ($Mailings as $ecM): ?>
	<a class="es-row ec-link" href="<?= UIR ?>EmailDesigner/send/<?= htmlspecialchars($ecM['type']) ?>">
		<span class="ed-row-main"><strong><?= htmlspecialchars($ecM['name']) ?></strong><?= htmlspecialchars($ecM['to'] . '. ' . $ecDate($ecM['at']) . ', by ' . $ecM['by'] . ($ecM['note'] === '' ? '' : '. Stopped by itself: ' . $ecM['note'])) ?></span>
		<span class="ed-row-side"><span class="ed-row-when"><?= number_format($ecM['sent']) ?> of <?= number_format($ecM['expected']) ?> sent</span>
		<span class="ed-state <?= $ecM['status'] === 'stopped' ? 'ed-state-draft' : 'ed-state-on' ?>"><?= ['sending' => 'Going out now', 'done' => 'Sent', 'stopped' => 'Stopped partway'][$ecM['status']] ?></span></span>
	</a>
<?php endforeach; ?>
</section>

<?php if ($Delivery !== null): ?>
<section class="ed-card ed-delivery">
	<h2>Delivery, last 30 days</h2>
	<dl>
		<div><dt>Sent from the queue</dt><dd><?= number_format($Delivery['sent']) ?></dd></div>
		<div><dt>Addresses that bounced</dt><dd><?= number_format($Delivery['bounce']) ?></dd></div>
		<div><dt>Marked as spam</dt><dd><?= number_format($Delivery['complaint']) ?></dd></div>
		<div><dt>Held back now</dt><dd><?= number_format($Delivery['held']) ?></dd></div>
	</dl>
	<p class="ed-note">Mail to a held-back address stops until the player changes it or asks us to try again.</p>
</section>
<?php endif; ?>

<section class="ed-card">
	<h2>Could not be sent</h2>
<?php if ($Failures === []): ?>
	<p class="ed-note">Nothing in the last 90 days.</p>
<?php else: ?>
	<p class="ed-note">The latest <?= count($Failures) === 1 ? 'one' : count($Failures) ?> the mail server turned away or that ran out of tries.</p>
<?php foreach ($Failures as $ecF): ?>
	<div class="es-row">
		<span class="ed-row-main"><strong><a href="<?= UIR ?>Player/profile/<?= $ecF['id'] ?>"><?= htmlspecialchars($ecF['persona'] ?: 'Player ' . $ecF['id']) ?></a></strong><?= htmlspecialchars($ecF['name'] . ': ' . $ecF['error']) ?></span>
		<span class="ed-row-when"><?= $ecDate($ecF['at']) ?></span>
	</div>
<?php endforeach; ?>
<?php endif; ?>
</section>

<script>window.ecConfig = { uir: <?= json_encode(UIR) ?> };</script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/revised.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/revised.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/email-console.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/email-console.js') ?>"></script>
