<?php
/** Numbered advice and the officers to ask. Expects _top.tpl's setup, $stepsTitle and $steps. */
if (!isset($w)) {
	return;
}
?>
<tr><td class="pad" style="padding:24px 36px;border-top:1px solid #eadfd3">
	<h2 style="<?= $title ?>"><?= $h($stepsTitle) ?></h2>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<?php foreach ($steps as $i => [$stepTitle, $stepDetail]): ?>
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
