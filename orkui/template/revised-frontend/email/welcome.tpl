<?php
/**
 * Welcome email, filled in by WelcomeEmail::Compose. $w is WelcomeEmail::data().
 * Mail apps ignore most CSS, so this is tables and inline styles on purpose.
 */
if (!isset($w)) {
	return;
}
$h = static fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$park  = $w['park'];
$font  = "font-family:'Segoe UI',Helvetica,Arial,sans-serif;";
$title = "margin:0 0 14px;font-family:Georgia,'Times New Roman',serif;font-size:22px;line-height:28px;font-weight:bold;color:#2b1a12;";
$body  = $font . 'font-size:16px;line-height:24px;color:#3b332e;';
$small = $font . 'font-size:14px;line-height:20px;color:#6b5f57;';
$link  = 'color:#a8320b;font-weight:bold;';
$button = static fn ($url, $label, $solid = true) => '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="display:inline-table;margin:0 8px 8px 0"><tr>'
	. '<td bgcolor="' . ($solid ? '#b5380d' : '#ffffff') . '" style="border-radius:6px;border:2px solid #b5380d">'
	. '<a href="' . $h($url) . '" style="display:inline-block;padding:10px 20px;' . $font . 'font-size:15px;line-height:20px;font-weight:bold;text-decoration:none;color:'
	. ($solid ? '#ffffff' : '#a8320b') . '">' . $h($label) . '</a></td></tr></table>';
$first = $w['days'][0] ?? null;
$preheader = $first !== null
	? $park['name'] . ' meets ' . lcfirst($first['when']) . '. Come back and play!'
	: 'Come back and play with ' . $park['name'] . '!';
$map = $park['map'];
foreach ($w['days'] as $day) {
	$map = $map ?: $day['map'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>Welcome to Amtgard</title>
<style>
@media (max-width:480px){.pad{padding-left:20px!important;padding-right:20px!important}.hero{font-size:28px!important;line-height:34px!important}}
</style>
</head>
<body style="margin:0;padding:0;background:#efe8df">
<div style="display:none;max-height:0;overflow:hidden;opacity:0"><?= $h($preheader) ?></div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#efe8df"><tr><td align="center" style="padding:24px 8px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background:#ffffff;border-radius:10px;overflow:hidden">

<tr><td class="pad" align="center" bgcolor="#2b1a12" style="padding:32px 36px 34px;border-bottom:5px solid #e2571e">
	<img src="<?= $h($w['links']['logo']) ?>" width="84" height="84" alt="Amtgard" style="display:block;margin:0 auto 18px;border:6px solid #ffffff;border-radius:12px;background:#ffffff">
	<h1 class="hero" style="margin:0 0 10px;font-family:Georgia,'Times New Roman',serif;font-size:34px;line-height:40px;color:#ffffff">Well met, <?= $h($w['persona']) ?>!</h1>
	<p style="margin:0;<?= $font ?>font-size:17px;line-height:26px;color:#f3dfcf">We're glad you found <strong style="color:#ffffff"><?= $h($park['name']) ?></strong> in <?= $h($w['kingdom']['in']) ?>. You're one of us now. Here's when we play next, and a few ways to make the game your own.</p>
</td></tr>

<tr><td class="pad" style="padding:32px 36px 24px">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
<?php if ($park['heraldry'] !== ''): ?>
		<td width="84" valign="top" style="padding-right:16px"><img src="<?= $h($park['heraldry']) ?>" width="68" alt="<?= $h($park['name']) ?> heraldry" style="display:block;border:0;width:68px;height:auto"></td>
<?php endif; ?>
		<td valign="middle">
			<h2 style="<?= $title ?>margin-bottom:2px">Next at <?= $h($park['name']) ?></h2>
			<p style="margin:0;<?= $small ?>"><?= $h(implode(' | ', array_filter([$park['place'], $w['kingdom']['name']]))) ?></p>
		</td>
	</tr></table>
<?php foreach ($w['days'] as $day): ?>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top:14px"><tr>
		<td bgcolor="#fbf5ee" style="padding:14px 16px;border-left:4px solid #e2571e">
			<p style="margin:0;<?= $body ?>"><strong><?= $h($day['when']) ?></strong></p>
			<p style="margin:2px 0 0;<?= $small ?>"><?= $h($day['what']) ?><?= $day['note'] === '' ? '' : ': ' . $h($day['note']) ?></p>
<?php if ($day['next'] !== []): ?>
			<p style="margin:2px 0 0;<?= $small ?>">Next: <strong><?= $h(implode(' and ', array_map(WelcomeEmail::shortDate(...), $day['next']))) ?></strong></p>
<?php endif; ?>
<?php if ($day['online']): ?>
			<p style="margin:2px 0 0;<?= $small ?>">Online</p>
<?php elseif ($day['where'] !== '' || $day['map'] !== ''): ?>
			<p style="margin:2px 0 0;<?= $small ?>"><?php if ($day['map'] !== ''): ?><a href="<?= $h($day['map']) ?>" style="color:#a8320b"><?= $h($day['where'] ?: 'See the map') ?></a><?php else: ?><?= $h($day['where']) ?><?php endif; ?></p>
<?php endif; ?>
		</td>
	</tr></table>
<?php endforeach; ?>
<?php if ($w['days'] === []): ?>
	<p style="margin:14px 0 0;<?= $body ?>">No regular park day is listed yet. Check the park page, or ask an officer when they next meet.</p>
<?php endif; ?>
<?php if ($park['directions'] !== ''): ?>
	<p style="margin:14px 0 0;<?= $body ?>"><strong>Finding us:</strong> <?= $h($park['directions']) ?></p>
<?php endif; ?>
	<div style="padding-top:18px"><?= $map === '' ? '' : $button($map, 'Get directions') ?><?= $button($park['url'], 'Park page', $map === '') ?><?= $park['website'] === '' ? '' : $button($park['website'], 'Park website', false) ?></div>
</td></tr>

<tr><td class="pad" style="padding:24px 36px;border-top:1px solid #eadfd3">
	<h2 style="<?= $title ?>">Where to go from here</h2>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<?php foreach (WelcomeEmail::Steps($w) as $i => [$stepTitle, $stepDetail]): ?>
		<tr>
			<td width="44" valign="top" style="padding-bottom:14px"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td width="30" height="30" align="center" bgcolor="#2b1a12" style="border-radius:15px;<?= $font ?>font-size:15px;font-weight:bold;color:#ffffff"><?= $i + 1 ?></td></tr></table></td>
			<td valign="top" style="padding:3px 0 14px;<?= $body ?>"><strong><?= $h($stepTitle) ?></strong> <?= $h($stepDetail) ?></td>
		</tr>
<?php endforeach; ?>
	</table>
<?php if ($w['officers'] !== []): ?>
	<p style="margin:6px 0 6px;<?= $body ?>"><strong>People to know.</strong> Ask them anything.</p>
<?php foreach ($w['officers'] as $o): ?>
	<p style="margin:0 0 4px;<?= $body ?>"><?= $h($o['persona']) ?>, <?= $h($o['role']) ?> <span style="color:#6b5f57">(<?= $h($o['does']) ?>)</span></p>
<?php endforeach; ?>
<?php endif; ?>
</td></tr>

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
	<p style="margin:20px 0 0;font-family:Georgia,'Times New Roman',serif;font-size:18px;line-height:26px;color:#2b1a12"><?= empty($first['next']) ? 'See you on the field!' : 'Hope to see you ' . $h(WelcomeEmail::shortDate($first['next'][0])) . '!' ?></p>
	<?= MailQueue::FOOTER ?>

</td></tr>
</table>
</td></tr></table>
</body>
</html>
