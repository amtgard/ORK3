<?php
/**
 * Top of the park emails (see ParkEmail): styles, page and banner. Expects $w and,
 * already escaped where they are HTML, $docTitle, $preheader, $hero and $introHtml.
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title><?= $h($docTitle) ?></title>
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
	<h1 class="hero" style="margin:0 0 10px;font-family:Georgia,'Times New Roman',serif;font-size:34px;line-height:40px;color:#ffffff"><?= $h($hero) ?></h1>
	<p style="margin:0;<?= $font ?>font-size:17px;line-height:26px;color:#f3dfcf"><?= $introHtml ?></p>
</td></tr>
