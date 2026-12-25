<?php
/**
 * The one header for IMP's public pages (spec §4.4 "Public page chrome",
 * Ruling R25): the public brand page and the Press Kit's public pages.
 *
 * Neutral chrome in --ork-* tokens, the group's full name and primary mark,
 * and one 4px rule in the group's accent color. No text is ever set on the
 * accent color (the rule is an empty, aria-hidden bar). No IMP nav, no scope
 * switcher, no Help, no shell data: nothing here needs a signed-in viewer.
 *
 * Locals the including page sets before the include:
 *   $impPublicName      the group's full name (escaped here)
 *   $impPublicSubtitle  one short line under the name, e.g. "Brand guide"; '' for none
 *   $impPublicMark      root-relative URL of the primary mark ('/…'), or ''
 *                       (anything else, e.g. an absolute or protocol-relative URL, prints no mark)
 *   $impPublicAccent    '#rrggbb'; anything else falls back to navy #14285a
 *   $impPublicNoindex   bool: print <meta name="robots" content="noindex">
 *   $impPublicCss       optional list of extra stylesheets, paths relative to
 *                       the template root (e.g. 'revised-frontend/style/imp.css');
 *                       printed after reports.css and before imp-public.css so
 *                       the public chrome wins. A path that is not a plain
 *                       '…/style/*.css' file under the template root is skipped.
 *
 * Opens <div class="rp-root imp-root imp-public">; the including page closes it.
 */
$impPubH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$impPubCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};

$impPubName = is_scalar($impPublicName ?? null) ? trim((string) $impPublicName) : '';
$impPubSub = is_scalar($impPublicSubtitle ?? null) ? trim((string) $impPublicSubtitle) : '';

$impPubAccent = is_string($impPublicAccent ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/D', $impPublicAccent)
    ? strtolower($impPublicAccent) : '#14285a';

// Same-origin, root-relative only: one leading '/', no second '/' or '\' after it,
// no whitespace, quotes or angle brackets anywhere.
$impPubMark = is_string($impPublicMark ?? null) && preg_match('#^/(?![/\\\\])[^\s"\'<>\\\\]*$#D', $impPublicMark)
    ? $impPublicMark : '';

$impPubExtra = [];
foreach ((is_array($impPublicCss ?? null) ? $impPublicCss : []) as $impPubRel) {
    if (is_string($impPubRel) && preg_match('#^[a-z0-9-]+/style/[a-z0-9-]+\.css$#D', $impPubRel)) {
        $impPubExtra[] = $impPubRel;
    }
}
?>
<?php if (!empty($impPublicNoindex)): ?>
<meta name="robots" content="noindex">
<?php endif; ?>
<link rel="stylesheet" href="<?= $impPubH($impPubCss('revised-frontend/style/revised.css')) ?>">
<link rel="stylesheet" href="<?= $impPubH($impPubCss('default/style/reports.css')) ?>">
<?php foreach ($impPubExtra as $impPubRel): ?>
<link rel="stylesheet" href="<?= $impPubH($impPubCss($impPubRel)) ?>">
<?php endforeach; ?>
<link rel="stylesheet" href="<?= $impPubH($impPubCss('revised-frontend/style/imp-public.css')) ?>">

<div class="rp-root imp-root imp-public">
    <header class="imp-public-head">
        <?php if ($impPubMark !== ''): ?>
            <span class="imp-public-mark"><img class="imp-public-mark-img" src="<?= $impPubH($impPubMark) ?>" alt="" width="64" height="64" decoding="async"></span>
        <?php endif; ?>
        <div class="imp-public-titles">
            <h1 class="imp-public-name"><?= $impPubH($impPubName) ?></h1>
            <?php if ($impPubSub !== ''): ?>
                <p class="imp-public-sub"><?= $impPubH($impPubSub) ?></p>
            <?php endif; ?>
        </div>
    </header>
    <div class="imp-public-rule" style="--imp-public-accent:<?= $impPubAccent ?>" aria-hidden="true"></div>
