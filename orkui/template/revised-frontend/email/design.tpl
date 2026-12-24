<?php
/**
 * A designed email, filled in by EmailRender. $blocks are the ones to show, in order.
 * Mail apps ignore most CSS, so this is tables and inline styles on purpose.
 *
 * Blocks share a section until one has a heading or a different background.
 */
if (!isset($w)) {
	return;
}
$line   = static fn ($s) => EmailRender::line((string)$s, $values);
$inline = static fn ($s) => EmailRender::inline((string)$s, $values);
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

$section = null; // null when closed, otherwise its shade
$count   = 0;
$open = static function ($shade) use (&$section, &$count) {
	if ($section !== null) {
		echo "</td></tr>\n";
	}
	$rule = $section === false && !$shade ? 'border-top:1px solid #eadfd3;' : '';
	echo '<tr><td class="pad"' . ($shade ? ' bgcolor="#fbf5ee"' : '') . ' style="padding:' . ($count === 0 || $section === null ? 32 : 24) . 'px 36px 24px;' . $rule . '">' . "\n";
	$section = $shade;
	$count++;
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title><?= $h($line($design['subject'])) ?></title>
<style>
@media (max-width:480px){.pad{padding-left:20px!important;padding-right:20px!important}.hero{font-size:28px!important;line-height:34px!important}}
</style>
</head>
<body style="margin:0;padding:0;background:#efe8df">
<div style="display:none;max-height:0;overflow:hidden;opacity:0"><?= $h($line($design['preview'])) ?></div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#efe8df"><tr><td align="center" style="padding:24px 8px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background:#ffffff;border-radius:10px;overflow:hidden">


<?php foreach ($blocks as $b): ?>
<?php
	if ($b['type'] === 'banner') {
		if ($section !== null) {
			echo "</td></tr>\n";
			$section = null;
		}
	} else {
		$shade = $b['type'] === 'text' ? !empty($b['shade']) : (bool)$section;
		if (in_array($b['type'], ['schedule', 'steps'], true)) {
			$shade = false;
		}
		if ($section === null || $shade !== $section || ($b['heading'] ?? '') !== '') {
			$open($shade);
		}
	}
	if (in_array($b['type'], ['steps', 'text'], true) && ($b['heading'] ?? '') !== '') {
		echo '<h2 style="' . $title . '">' . $h($line($b['heading'])) . "</h2>\n";
	}
?>
<?php if ($b['type'] === 'banner'): ?>
<tr><td class="pad" align="center" bgcolor="#2b1a12" style="padding:32px 36px 34px;border-bottom:5px solid #e2571e">
	<img src="<?= $h($w['links']['logo']) ?>" width="84" height="84" alt="Amtgard" style="display:block;margin:0 auto 18px;border:6px solid #ffffff;border-radius:12px;background:#ffffff">
<?php if ($b['heading'] !== ''): ?>
	<h1 class="hero" style="margin:0 0 10px;font-family:Georgia,'Times New Roman',serif;font-size:34px;line-height:40px;color:#ffffff"><?= $h($line($b['heading'])) ?></h1>
<?php endif; ?>
<?php foreach (EmailRender::paragraphs($b['text']) as $i => $p): ?>
	<p style="margin:<?= $i ? '12px' : '0' ?> 0 0;<?= $font ?>font-size:17px;line-height:26px;color:#f3dfcf"><?= EmailRender::inline($p, $values, 'color:#ffffff;font-weight:bold;') ?></p>
<?php endforeach; ?>
</td></tr>
<?php elseif ($b['type'] === 'schedule'): ?>
<?php include __DIR__ . '/_schedule.tpl'; ?>
<?php elseif ($b['type'] === 'steps'): ?>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<?php foreach ($b['items'] as $i => $item): ?>
		<tr>
			<td width="44" valign="top" style="padding-bottom:14px"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td width="30" height="30" align="center" bgcolor="#2b1a12" style="border-radius:15px;<?= $font ?>font-size:15px;font-weight:bold;color:#ffffff"><?= $i + 1 ?></td></tr></table></td>
			<td valign="top" style="padding:3px 0 14px;<?= $body ?>"><?php if ($item['title'] !== ''): ?><strong><?= $h($line($item['title'])) ?></strong> <?php endif; ?><?= $inline($item['text']) ?></td>
		</tr>
<?php endforeach; ?>
	</table>
<?php elseif ($b['type'] === 'officers'): ?>
<?php if ($b['text'] !== ''): ?>
	<p style="margin:6px 0 6px;<?= $body ?>"><?= $inline($b['text']) ?></p>
<?php endif; ?>
<?php foreach ($w['officers'] as $o): ?>
	<p style="margin:0 0 4px;<?= $body ?>"><?= $h($o['persona']) ?>, <?= $h($o['role']) ?> <span style="color:#6b5f57">(<?= $h($o['does']) ?>)</span></p>
<?php endforeach; ?>
<?php elseif ($b['type'] === 'text'): ?>
<?php foreach (EmailRender::paragraphs($b['text']) as $p): ?>
	<p style="margin:0 0 12px;<?= $body ?>"><?= $inline($p) ?></p>
<?php endforeach; ?>
<?php elseif ($b['type'] === 'button'): ?>
	<div style="padding:4px 0 8px"><?= $button(EmailRender::url($b['url'], $values), $line($b['label'])) ?></div>
<?php elseif ($b['type'] === 'image'): ?>
	<p style="margin:0 0 14px"><img src="<?= $h($b['url']) ?>" alt="<?= $h($line($b['alt'])) ?>" width="528" style="display:block;border:0;width:100%;max-width:528px;height:auto;<?= $small ?>"></p>
<?php elseif ($b['type'] === 'signoff'): ?>
	<p style="margin:12px 0 0;font-family:Georgia,'Times New Roman',serif;font-size:18px;line-height:26px;color:#2b1a12"><?= $inline($b['text']) ?></p>
<?php endif; ?>
<?php endforeach; ?>
<?php if ($section === null) { $open(false); } ?>
	<?= MailQueue::FOOTER ?>

</td></tr>
</table>
</td></tr></table>
</body>
</html>
