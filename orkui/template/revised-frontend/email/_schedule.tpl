<?php
/** The park's schedule and place. Expects what _top.tpl set up. */
if (!isset($w)) {
	return;
}
$map = $park['map'];
foreach ($w['days'] as $day) {
	$map = $map ?: $day['map'];
}
?>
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
			<p style="margin:2px 0 0;<?= $small ?>">Next: <strong><?= $h(implode(' and ', array_map(ParkEmail::shortDate(...), $day['next']))) ?></strong></p>
<?php endif; ?>
<?php if ($day['online']): ?>
			<p style="margin:2px 0 0;<?= $small ?>">Online</p>
<?php elseif ($day['where'] !== '' || $day['map'] !== ''): ?>
			<p style="margin:2px 0 0;<?= $small ?>"><?php if ($day['map'] !== ''): ?><a href="<?= $h($day['map']) ?>" style="color:#a8320b"><?= $h($day['where'] ?: 'See the map') ?></a><?php else: ?><?= $h($day['where']) ?><?php endif; ?></p>
<?php endif; ?>
<?php if ($day['calendar'] !== null): ?>
			<p style="margin:8px 0 0;<?= $small ?>"><strong>Add to calendar:</strong> <a href="<?= $h($day['calendar']['google']) ?>" style="color:#a8320b">Google</a> | <a href="<?= $h($day['calendar']['ics']) ?>" style="color:#a8320b">Apple or Outlook</a></p>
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
