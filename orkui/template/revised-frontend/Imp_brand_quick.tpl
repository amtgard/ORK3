<?php
/**
 * Brand quick panel (B-M9): the header partial for every gated Marketing page.
 *
 * The header includes this as the first thing in its actions, only when
 * $ImpBrand is an array (the member brand impGate() resolved; null when Brand
 * is not shipped or the resolve failed). It prints, in this order:
 *   - the imp-brand.css link;
 *   - window.ImpBrand, the one copy of the resolved brand on the page (spec
 *     §7.3: a page never repeats it in its own config);
 *   - the Brand button, its icon the primary colour, and the empty panel the
 *     quick script fills on first open;
 *   - imp-brand-core.js, imp-brand-ui.js and imp-brand-quick.js.
 * imp-fonts.js is loaded by the header before this partial.
 *
 * JSON flags: the two quote flags stay pinned here (plan, "JSON inside
 * <script>"), and JSON_INVALID_UTF8_SUBSTITUTE keeps one bad byte in a group's
 * name from turning the whole brand into `false`.
 */
if (!is_array($ImpBrand ?? null)) {
    return;
}

$impBqBrand = $ImpBrand;
$impBqHex = (string) ($impBqBrand['palette'][0]['hex'] ?? '');
if (!preg_match('/^#[0-9a-fA-F]{6}$/', $impBqHex)) {
    $impBqHex = '#14285a';   // the floor navy; resolve() never leaves the palette empty
}
$impBqHex = strtolower($impBqHex);

$impBqJson = json_encode(
    $impBqBrand,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
);
if (!is_string($impBqJson)) {
    $impBqJson = 'null';   // e.g. a depth or INF failure: the page then runs as if the brand were absent
}

$impBqAsset = static fn (string $rel): string => HTTP_TEMPLATE . 'revised-frontend/' . $rel
    . '?v=' . (int) @filemtime(DIR_TEMPLATE . 'revised-frontend/' . $rel);
?>
<link rel="stylesheet" href="<?= htmlspecialchars($impBqAsset('style/imp-brand.css'), ENT_QUOTES, 'UTF-8') ?>">
<script>window.ImpBrand = <?= $impBqJson ?>;</script>
<div class="imp-bq">
    <button type="button" class="imp-btn imp-btn-secondary" id="imp-brand-btn" aria-expanded="false" aria-controls="imp-brand-panel">
        <span class="imp-bq-dot" aria-hidden="true" style="background-color:<?= $impBqHex ?>"></span>
        <span class="imp-bq-label">Logo &amp; colors</span>
    </button>
    <div class="imp-bq-panel" id="imp-brand-panel" role="dialog" aria-modal="false" aria-labelledby="imp-brand-btn" tabindex="-1" hidden></div>
</div>
<script src="<?= htmlspecialchars($impBqAsset('script/imp/imp-brand-core.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($impBqAsset('script/imp/imp-brand-ui.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars($impBqAsset('script/imp/imp-brand-quick.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
