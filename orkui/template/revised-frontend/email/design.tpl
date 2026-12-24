<?php
/**
 * A designed email, filled in by EmailRender. $blocks are the ones to show, in order.
 * Mail apps ignore most CSS, so this is tables and inline styles on purpose.
 *
 * A block with a background ('back') starts a new section; one without continues it.
 */
if (!isset($w)) {
	return;
}
$h    = static fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$line = static fn ($s) => EmailRender::line((string)$s, $values);
$url  = static fn ($s) => EmailRender::url((string)$s, $values);
$park = $w['park'];
$style = $design['style'];
$font  = "font-family:'Segoe UI',Helvetica,Arial,sans-serif;";
$heads = $style['font'] === 'plain' ? $font : "font-family:Georgia,'Times New Roman',serif;";

// Text styles that can be read on a given background.
$on = static function (string $bg) use ($font, $heads, $style): array {
	$dark = EmailRender::on($bg) === '#ffffff';
	$link = EmailRender::contrast($style['button'], $bg) >= 4.5 ? $style['button'] : ($dark ? '#ffffff' : '#2b1a12');
	return [
		'bg'    => $bg,
		'link'  => $link,
		'a'     => 'color:' . $link . ';font-weight:bold;',
		'title' => $heads . 'font-size:22px;line-height:28px;font-weight:bold;color:' . ($dark ? '#ffffff' : '#2b1a12') . ';',
		'body'  => $font . 'font-size:16px;line-height:24px;color:' . ($dark ? '#f3ece6' : '#3b332e') . ';',
		'small' => $font . 'font-size:14px;line-height:20px;color:' . ($dark ? '#e3d8cf' : '#6b5f57') . ';',
	];
};
$grounds = ['white' => $on('#ffffff'), 'shade' => $on($style['shade']), 'dark' => $on($style['banner'])];

$button = static function ($href, $label, $solid = true) use ($h, $font, &$t, $style) {
	// On a background like its own color, a button is drawn in the text's color instead.
	$color = EmailRender::contrast($style['button'], $t['bg']) >= 1.5 ? $style['button'] : EmailRender::on($t['bg']);
	$words = $solid ? EmailRender::on($color) : $t['link'];
	return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="display:inline-table;margin:0 8px 8px 0"><tr>'
		. '<td' . ($solid ? ' bgcolor="' . $color . '"' : '') . ' style="border-radius:6px;border:2px solid ' . ($solid ? $color : $t['link']) . '">'
		. '<a href="' . $h($href) . '" style="display:inline-block;padding:10px 20px;' . $font . 'font-size:15px;line-height:20px;font-weight:bold;text-decoration:none;color:'
		. $words . '">' . $h($label) . '</a></td></tr></table>';
};
$inline = static function ($s, $row = null) use (&$t, $values) {
	return EmailRender::inline((string)$s, $row ?? $values, $t['a']);
};
$prose = static function ($text, $row = null, $gap = 12) use (&$t, $inline) {
	$out = '';
	foreach (EmailRender::parts((string)$text) as [$kind, $words]) {
		if ($kind === 'ul' || $kind === 'ol') {
			$out .= '<' . $kind . ' style="margin:0 0 ' . $gap . 'px;padding:0 0 0 24px;text-align:left;' . $t['body'] . '">';
			foreach ($words as $item) {
				$out .= '<li style="margin:0 0 6px">' . $inline($item, $row) . '</li>';
			}
			$out .= '</' . $kind . ">\n";
		} elseif ($kind === 'h') {
			$out .= '<h3 style="margin:16px 0 6px;' . $t['title'] . 'font-size:18px;line-height:24px">' . $inline($words, $row) . "</h3>\n";
		} else {
			$out .= '<p style="margin:0 0 ' . $gap . 'px;' . $t['body'] . '">' . $inline($words, $row) . "</p>\n";
		}
	}
	return $out;
};
$picture = static function ($src, $alt, $width, $href = '', $css = '') use ($h, &$t) {
	$img = '<img src="' . $h($src) . '" alt="' . $h($alt) . '" width="' . $width . '" style="display:inline-block;border:0;width:100%;max-width:' . $width . 'px;height:auto;' . $css . $t['small'] . '">';
	return $href === '' ? $img : '<a href="' . $h($href) . '">' . $img . '</a>';
};

$section = null; // null when closed, otherwise its ground
$t = $grounds['white'];
$count = 0;
$close = static function () use (&$section) {
	if ($section !== null) {
		echo "</td></tr>\n";
	}
	$section = null;
};
$open = static function ($ground) use (&$section, &$count, &$t, $close, $grounds) {
	$rule = $section === 'white' && $ground === 'white' ? 'border-top:1px solid #eadfd3;' : '';
	$first = $section === null;
	$close();
	$t = $grounds[$ground];
	echo '<tr><td class="pad" bgcolor="' . $t['bg'] . '" style="padding:' . ($first ? 32 : 24) . 'px 36px 24px;' . $rule . '">' . "\n";
	$section = $ground;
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
@media (max-width:480px){.pad{padding-left:20px!important;padding-right:20px!important}.hero{font-size:28px!important;line-height:34px!important}.col{display:block!important;width:auto!important;padding-left:0!important;padding-right:0!important}.col img{max-width:100%!important}}
</style>
</head>
<body style="margin:0;padding:0;background:<?= $style['page'] ?>">
<div style="display:none;max-height:0;overflow:hidden;opacity:0"><?= $h($line($design['preview'])) ?></div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="<?= $style['page'] ?>"><tr><td align="center" style="padding:24px 8px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background:#ffffff;border-radius:10px;overflow:hidden">

<?php foreach ($blocks as $b): ?>
<?php
	$whole = $b['type'] === 'banner' || ($b['type'] === 'image' && $b['size'] === 'edge');
	if ($whole) {
		$close();
		$t = $grounds['dark'];
	} elseif ($section === null || $b['back'] !== '') {
		$open($b['back'] ?: 'white');
	}
	$align = empty($b['align']) ? '' : 'text-align:' . $b['align'] . ';';
	if (!$whole && $b['type'] !== 'schedule' && ($b['heading'] ?? '') !== '') {
		echo '<h2 style="margin:0 0 14px;' . $align . $t['title'] . '">' . $h($line($b['heading'])) . "</h2>\n";
	}
	if ($align !== '' && !$whole) {
		echo '<div style="' . $align . '">';
	}
?>
<?php if ($b['type'] === 'banner'): ?>
<?php $logo = ['amtgard' => $w['links']['logo'], 'park' => $park['heraldry'], 'kingdom' => $w['kingdom']['heraldry'], 'none' => ''][$b['logo']]; ?>
<tr><td class="pad" align="center" bgcolor="<?= $style['banner'] ?>" style="padding:32px 36px 34px;border-bottom:5px solid <?= $style['accent'] ?>">
<?php if ($logo !== ''): ?>
	<img src="<?= $h($logo) ?>" width="84"<?= $b['logo'] === 'amtgard' ? ' height="84"' : '' ?> alt="<?= $h(['amtgard' => 'Amtgard', 'park' => $park['name'], 'kingdom' => $w['kingdom']['name']][$b['logo']]) ?>" style="display:block;margin:0 auto 18px;border:6px solid #ffffff;border-radius:12px;background:#ffffff">
<?php endif; ?>
<?php if ($b['heading'] !== ''): ?>
	<h1 class="hero" style="margin:0 0 10px;<?= $t['title'] ?>font-size:34px;line-height:40px"><?= $h($line($b['heading'])) ?></h1>
<?php endif; ?>
<?php foreach (EmailRender::parts($b['text']) as $i => [$kind, $words]): ?>
	<p style="margin:<?= $i ? '12px' : '0' ?> 0 0;<?= $t['body'] ?>font-size:17px;line-height:26px"><?= $inline(is_array($words) ? implode("\n", $words) : $words) ?></p>
<?php endforeach; ?>
</td></tr>
<?php elseif ($b['type'] === 'schedule'): ?>
<?php include __DIR__ . '/_schedule.tpl'; ?>
<?php elseif ($b['type'] === 'steps'): ?>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<?php foreach ($b['items'] as $i => $item): ?>
		<tr>
			<td width="44" valign="top" style="padding-bottom:14px"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td width="30" height="30" align="center" bgcolor="<?= $style['banner'] ?>" style="border-radius:15px;<?= $font ?>font-size:15px;font-weight:bold;color:<?= EmailRender::on($style['banner']) ?>"><?= $i + 1 ?></td></tr></table></td>
			<td valign="top" style="padding:3px 0 14px;<?= $t['body'] ?>"><?php if ($item['title'] !== ''): ?><strong><?= $h($line($item['title'])) ?></strong> <?php endif; ?><?= $inline($item['text']) ?></td>
		</tr>
<?php endforeach; ?>
	</table>
<?php elseif ($b['type'] === 'columns'): ?>
<?php $across = (int)$b['across']; $wide = (int)floor(528 / $across); ?>
<?php foreach (array_chunk($b['items'], $across) as $rowOf): ?>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
<?php foreach ($rowOf as $i => $item): ?>
		<td class="col" width="<?= round(100 / $across) ?>%" valign="top" style="padding:0 <?= $i < $across - 1 ? 10 : 0 ?>px 14px <?= $i ? 10 : 0 ?>px">
<?php $src = $url($item['image']); $href = $url($item['url']); ?>
<?php if ($src !== ''): ?>
			<p style="margin:0 0 8px"><?= $picture($src, $line($item['title']), $wide, $href, 'border-radius:6px;') ?></p>
<?php endif; ?>
<?php if ($item['title'] !== ''): ?>
			<p style="margin:0 0 4px;<?= $t['body'] ?>"><strong><?= $h($line($item['title'])) ?></strong></p>
<?php endif; ?>
			<?= $prose($item['text'], null, 8) ?>
<?php if ($href !== '' && $item['label'] !== ''): ?>
			<p style="margin:0;<?= $t['body'] ?>"><a href="<?= $h($href) ?>" style="<?= $t['a'] ?>"><?= $h($line($item['label'])) ?></a></p>
<?php endif; ?>
		</td>
<?php endforeach; ?>
<?php for ($i = count($rowOf); $i < $across; $i++): ?>
		<td class="col" width="<?= round(100 / $across) ?>%"></td>
<?php endfor; ?>
	</tr></table>
<?php endforeach; ?>
<?php elseif ($b['type'] === 'list'): ?>
<?php if ($b['rows'] === []): ?>
	<p style="margin:0 0 12px;<?= $t['body'] ?>"><?= $inline($b['empty']) ?></p>
<?php elseif ($b['look'] === 'cards'): ?>
<?php $outer = $t; $t = $section === 'shade' ? $grounds['white'] : $grounds['shade']; ?>
<?php foreach ($b['rows'] as [$text, $row]): ?>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 14px"><tr>
		<td bgcolor="<?= $t['bg'] ?>" style="padding:14px 16px;border-left:4px solid <?= $style['accent'] ?>"><?= $prose($text, $row, 4) ?></td>
	</tr></table>
<?php endforeach; ?>
<?php $t = $outer; ?>
<?php elseif ($b['look'] === 'plain'): ?>
<?php foreach ($b['rows'] as [$text, $row]): ?>
	<?= $prose($text, $row, 8) ?>
<?php endforeach; ?>
<?php else: ?>
	<<?= $b['look'] === 'numbers' ? 'ol' : 'ul' ?> style="margin:0 0 12px;padding:0 0 0 24px;text-align:left;<?= $t['body'] ?>">
<?php foreach ($b['rows'] as [$text, $row]): ?>
		<li style="margin:0 0 8px"><?= $inline($text, $row) ?></li>
<?php endforeach; ?>
	</<?= $b['look'] === 'numbers' ? 'ol' : 'ul' ?>>
<?php endif; ?>
<?php elseif ($b['type'] === 'officers'): ?>
<?php if ($b['text'] !== ''): ?>
	<p style="margin:6px 0 6px;<?= $t['body'] ?>"><?= $inline($b['text']) ?></p>
<?php endif; ?>
<?php foreach ($w['officers'] as $o): ?>
	<p style="margin:0 0 4px;<?= $t['body'] ?>"><?= $h($o['persona']) ?>, <?= $h($o['role']) ?> <span style="<?= $t['small'] ?>font-size:16px">(<?= $h($o['does']) ?>)</span></p>
<?php endforeach; ?>
<?php elseif ($b['type'] === 'text'): ?>
<?= $prose($b['text']) ?>
<?php elseif ($b['type'] === 'big'): ?>
	<p style="margin:4px 0 16px;<?= $t['title'] ?>font-size:32px;line-height:40px"><?= $inline($b['text']) ?></p>
<?php elseif ($b['type'] === 'button'): ?>
	<div style="padding:4px 0 8px"><?= $url($b['url']) === '' ? '' : $button($url($b['url']), $line($b['label'])) ?><?= $b['label2'] === '' || $url($b['url2']) === '' ? '' : $button($url($b['url2']), $line($b['label2']), false) ?></div>
<?php elseif ($b['type'] === 'image' && $whole): ?>
<tr><td align="center" style="font-size:0;line-height:0"><?= $picture($b['src'], $line($b['alt']), 600, $url($b['link'])) ?></td></tr>
<?php elseif ($b['type'] === 'image'): ?>
	<p style="margin:0 0 14px"><?= $picture($b['src'], $line($b['alt']), $b['size'] === 'small' ? 180 : 528, $url($b['link'])) ?></p>
<?php elseif ($b['type'] === 'divider'): ?>
	<div style="<?= $b['look'] === 'space' ? 'height:24px;line-height:24px' : 'margin:8px 0 20px;border-top:1px solid #d9cbbd;height:0;line-height:0' ?>">&nbsp;</div>
<?php elseif ($b['type'] === 'signoff'): ?>
	<p style="margin:12px 0 0;<?= $t['title'] ?>font-size:18px;line-height:26px;font-weight:normal"><?= $inline($b['text']) ?></p>
<?php endif; ?>
<?php if ($align !== '' && !$whole) { echo "</div>\n"; } ?>
<?php endforeach; ?>
<?php
	// The footer's gray text needs a light background.
	if ($section === null || $section === 'dark') {
		$open('white');
	}
?>
	<?= MailQueue::FOOTER ?>

</td></tr>
</table>
</td></tr></table>
</body>
</html>
