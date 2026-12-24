<?php
/** Welcome email, filled in by WelcomeEmail::Compose. */
if (!isset($w)) {
	return;
}
$first = $w['days'][0] ?? null;
$docTitle  = 'Welcome to Amtgard';
$preheader = $first !== null
	? $w['park']['name'] . ' meets ' . lcfirst($first['when']) . '. Come back and play!'
	: 'Come back and play with ' . $w['park']['name'] . '!';
$hero      = 'Well met, ' . $w['persona'] . '!';
$introHtml = 'We\'re glad you found <strong style="color:#ffffff">' . htmlspecialchars($w['park']['name']) . '</strong> in ' . htmlspecialchars($w['kingdom']['in'])
	. '. You\'re one of us now. Here\'s when we play next, and a few ways to make the game your own.';
$stepsTitle = 'Where to go from here';
$steps      = WelcomeEmail::Steps($w);
include __DIR__ . '/_top.tpl';
include __DIR__ . '/_schedule.tpl';
include __DIR__ . '/_steps.tpl';
?>
<tr><td class="pad" bgcolor="#fbf5ee" style="padding:24px 36px">
	<h2 style="<?= $title ?>">The basics, one more time</h2>
	<p style="margin:0 0 12px;<?= $body ?>">First days go by fast, so here's a refresher.</p>
<?php foreach (WelcomeEmail::Rules() as [$ruleTitle, $ruleDetail]): ?>
	<p style="margin:0 0 8px;<?= $body ?>"><strong><?= $h($ruleTitle) ?></strong> <?= $h($ruleDetail) ?></p>
<?php endforeach; ?>
	<p style="margin:12px 0 0;<?= $body ?>">The rest comes with playing. If you like to read ahead, there's <a href="<?= $h($w['links']['basics']) ?>" style="<?= $link ?>">Learn the Basics</a> and the <a href="<?= $h($w['links']['rules']) ?>" style="<?= $link ?>">Rules of Play</a>.</p>
</td></tr>

<tr><td class="pad" style="padding:24px 36px 28px">
	<h2 style="<?= $title ?>">Your ORK account</h2>
	<p style="margin:0 0 12px;<?= $body ?>">The Online Record Keeper (ORK) keeps your story from here on: every sign-in, class level and award.</p>
	<p style="margin:0 0 12px;<?= $body ?>">Your username is <strong><?= $h($w['username']) ?></strong>.<?php if (!$w['self']): ?> An officer set up your account, so start by <a href="<?= $h($w['links']['password']) ?>" style="<?= $link ?>">getting your password</a> with that username and this email address.<?php endif; ?></p>
	<p style="margin:0 0 16px;<?= $body ?>">Sign in to add a photo and a coat of arms, watch your progress, and choose <a href="<?= $h($w['links']['prefs']) ?>" style="<?= $link ?>">which emails you get</a>.</p>
	<?= $button($w['links']['profile'], 'See your profile') ?>

	<p style="margin:16px 0 0;<?= $body ?>"><strong>Explore:</strong> <a href="<?= $h($w['kingdom']['url']) ?>" style="<?= $link ?>"><?= $h($w['kingdom']['name']) ?> and its events</a> | <a href="<?= $h($w['links']['wiki']) ?>" style="<?= $link ?>">AmtWiki</a></p>
<?php include __DIR__ . '/_bottom.tpl'; ?>
