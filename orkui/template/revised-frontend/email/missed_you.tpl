<?php
/** "We missed you" email, filled in by MissedYouEmail::Compose. */
if (!isset($w)) {
	return;
}
$first = $w['days'][0] ?? null;
$docTitle  = 'We missed you';
$preheader = $first !== null
	? $w['park']['name'] . ' meets ' . lcfirst($first['when']) . '. There\'s still a place for you.'
	: 'There\'s still a place for you at ' . $w['park']['name'] . '.';
$hero      = 'We missed you, ' . $w['persona'] . '!';
$introHtml = 'It\'s been a few weeks since your last sign-in. Life gets busy, and that\'s fine. There\'s still a place for you at <strong style="color:#ffffff">'
	. htmlspecialchars($w['park']['name']) . '</strong>, and we\'d love to see you back.';
$stepsTitle = 'Coming back is easy';
$steps      = MissedYouEmail::Steps();
include __DIR__ . '/_top.tpl';
include __DIR__ . '/_schedule.tpl';
include __DIR__ . '/_steps.tpl';
?>
<tr><td class="pad" bgcolor="#fbf5ee" style="padding:24px 36px 28px">
	<p style="margin:0 0 12px;<?= $body ?>"><strong>Been playing?</strong> Your sign-ins may not be in the ORK yet. An officer can check, so you get your credit.</p>
	<p style="margin:0;<?= $body ?>"><strong>Moved, or the schedule doesn't fit?</strong> <a href="<?= $h($w['links']['atlas']) ?>" style="<?= $link ?>">Find another park</a>, or see <a href="<?= $h($w['kingdom']['url']) ?>" style="<?= $link ?>">what's coming up in <?= $h($w['kingdom']['in']) ?></a>.</p>
<?php include __DIR__ . '/_bottom.tpl'; ?>
