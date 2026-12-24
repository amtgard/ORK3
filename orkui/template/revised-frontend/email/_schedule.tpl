<?php
/** The park's schedule and place. Included by design.tpl. */
if (!isset($w)) {
	return;
}
$map = EmailRender::map($w);
$card = $section === 'shade' ? $grounds['white'] : $grounds['shade'];
?>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
<?php if ($park['heraldry'] !== ''): ?>
		<td width="84" valign="top" style="padding-right:16px"><img src="<?= $h($park['heraldry']) ?>" width="68" alt="<?= $h($park['name']) ?> heraldry" style="display:block;border:0;width:68px;height:auto"></td>
<?php endif; ?>
		<td valign="middle">
<?php if ($b['heading'] !== ''): ?>
			<h2 style="margin:0 0 2px;<?= $t['title'] ?>"><?= $h($line($b['heading'])) ?></h2>
<?php endif; ?>
			<p style="margin:0;<?= $t['small'] ?>"><?= $h(implode(' | ', array_filter([$park['place'], $w['kingdom']['name']]))) ?></p>
		</td>
	</tr></table>
<?php foreach ($w['days'] as $day): ?>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top:14px"><tr>
		<td bgcolor="<?= $card['bg'] ?>" style="padding:14px 16px;border-left:4px solid <?= $style['accent'] ?>">
			<p style="margin:0;<?= $card['body'] ?>"><strong><?= $h($day['when']) ?></strong></p>
			<p style="margin:2px 0 0;<?= $card['small'] ?>"><?= $h($day['what']) ?><?= $day['note'] === '' ? '' : ': ' . $h($day['note']) ?></p>
<?php if ($day['next'] !== []): ?>
			<p style="margin:2px 0 0;<?= $card['small'] ?>">Next: <strong><?= $h(implode(' and ', array_map(ParkEmail::shortDate(...), $day['next']))) ?></strong></p>
<?php endif; ?>
<?php if ($day['online']): ?>
			<p style="margin:2px 0 0;<?= $card['small'] ?>">Online</p>
<?php elseif ($day['where'] !== '' || $day['map'] !== ''): ?>
			<p style="margin:2px 0 0;<?= $card['small'] ?>"><?php if ($day['map'] !== ''): ?><a href="<?= $h($day['map']) ?>" style="color:<?= $card['link'] ?>"><?= $h($day['where'] ?: 'See the map') ?></a><?php else: ?><?= $h($day['where']) ?><?php endif; ?></p>
<?php endif; ?>
<?php if ($day['calendar'] !== null): ?>
			<p style="margin:8px 0 0;<?= $card['small'] ?>"><strong>Add to calendar:</strong> <a href="<?= $h($day['calendar']['google']) ?>" style="color:<?= $card['link'] ?>">Google</a> | <a href="<?= $h($day['calendar']['ics']) ?>" style="color:<?= $card['link'] ?>">Apple or Outlook</a></p>
<?php endif; ?>
		</td>
	</tr></table>
<?php endforeach; ?>
<?php if ($w['days'] === []): ?>
	<p style="margin:14px 0 0;<?= $t['body'] ?>">No regular park day is listed yet. Check the park page, or ask an officer when they next meet.</p>
<?php endif; ?>
<?php if ($park['directions'] !== ''): ?>
	<p style="margin:14px 0 0;<?= $t['body'] ?>"><strong>Finding us:</strong> <?= $h($park['directions']) ?></p>
<?php endif; ?>
	<div style="padding-top:18px"><?= $map === '' ? '' : $button($map, 'Get directions') ?><?= $button($park['url'], 'Park page', $map === '') ?><?= $park['website'] === '' ? '' : $button($park['website'], 'Park website', false) ?></div>
