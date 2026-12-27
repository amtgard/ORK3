<?php
/**
 * The public brand page (Controller_ImpBrand::public, B-M11). No login.
 * Off by default: the controller hands over a brand only when IMP is on for
 * the scope and its manager turned on "Share our brand page".
 *
 * Data: $BrandUnavailable (bool), $BrandPublic (the public-audience resolved
 * brand, brand-design §5: internal marks, notes and rules already stripped,
 * lastChange null), $BrandQr ({size, rows} or null), $PressRoute (the live
 * press page's route, else ''), $no_index (bool).
 *
 * Not live (or no brand): one line, "This brand page isn't available.", and
 * nothing about the scope: no name, no mark, no accent, no brand object.
 *
 * Live: the shared public header (Imp_public_head.tpl) with the group's full
 * name, "Brand guide", the primary mark (marks[0]) and the primary color
 * (palette[0]) as the one accent rule; then the same frames as the member
 * page, which imp-brand-view.js (ImpBrandView.render, audience 'public')
 * fills from window.ImpBrand. The Share frame has the two downloads and no
 * "Include internal notes" switch. No imp-api.js, DataTables or editor.
 *
 * window.ImpBrandPage keeps the member page's keys: {audience:'public', uir,
 * csrf:'', scope, role:'member', fontsUrl, own:null, qr, aboutDraft:null,
 * starterRules:[], pressUrl, profileUrl}. Every JSON emission is script-safe.
 */
$bpuH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$bpuJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$bpuCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$bpuFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

$bpuBrand = empty($BrandUnavailable) && is_array($BrandPublic ?? null) ? $BrandPublic : null;

if ($bpuBrand === null): ?>
<link rel="stylesheet" href="<?= $bpuH($bpuCss('revised-frontend/style/revised.css')) ?>">
<link rel="stylesheet" href="<?= $bpuH($bpuCss('revised-frontend/style/imp-public.css')) ?>">
<div class="imp-public imp-public-gone">
    <p class="imp-public-gone-text">This brand page isn't available.</p>
</div>
<?php
    return;
endif;

$bpuScope = is_array($bpuBrand['scope'] ?? null) ? $bpuBrand['scope'] : [];
$bpuToken = is_scalar($bpuScope['token'] ?? null) ? (string) $bpuScope['token'] : '';
$bpuName = is_scalar($bpuScope['fullName'] ?? null) && trim((string) $bpuScope['fullName']) !== ''
    ? trim((string) $bpuScope['fullName'])
    : (is_scalar($bpuScope['name'] ?? null) ? trim((string) $bpuScope['name']) : '');

// Guarantee 3 (brand-design §5): palette[0] is the primary color, marks[0] the primary mark.
$bpuAccent = (string) ($bpuBrand['palette'][0]['hex'] ?? '');
$bpuMark = '';
if (is_array($bpuBrand['marks'][0]['versions']['full'] ?? null)) {
    $bpuMark = (string) ($bpuBrand['marks'][0]['versions']['full']['url'] ?? '');
}

$bpuK = 0;
$bpuP = 0;
if (preg_match('/^p([1-9][0-9]*)$/D', $bpuToken, $bpuM)) {
    $bpuP = (int) $bpuM[1];
} elseif (preg_match('/^k([1-9][0-9]*)$/D', $bpuToken, $bpuM)) {
    $bpuK = (int) $bpuM[1];
}
$bpuProfile = $bpuP > 0 ? UIR . 'Park/profile/' . $bpuP : ($bpuK > 0 ? UIR . 'Kingdom/profile/' . $bpuK : '');
$bpuPress = is_scalar($PressRoute ?? null) && trim((string) $PressRoute) !== '' ? UIR . trim((string) $PressRoute) : '';

$bpuQr = null;
if (is_array($BrandQr ?? null) && is_array($BrandQr['rows'] ?? null)) {
    $bpuQr = ['size' => (int) ($BrandQr['size'] ?? 0), 'rows' => array_values(array_map('strval', $BrandQr['rows']))];
}

$bpuConfig = [
    'audience' => 'public',
    'uir' => UIR,
    'csrf' => '',
    'scope' => $bpuToken,
    'role' => 'member',
    'fontsUrl' => HTTP_TEMPLATE . 'revised-frontend/style/fonts/',
    'own' => null,
    'qr' => $bpuQr,
    'aboutDraft' => null,
    'starterRules' => [],
    'pressUrl' => $bpuPress,
    'profileUrl' => $bpuProfile,
];

// [key, heading, icon, lede]
$bpuSections = [
    ['colors', 'Colors', 'fa-droplet', 'Tap a swatch to copy its code.'],
    ['marks', 'Logos and heraldry', 'fa-shield-halved', ''],
    ['fonts', 'Fonts', 'fa-font', ''],
    ['words', 'Words', 'fa-quote-left', 'Names, website, taglines, hashtags, accounts and the About text to reuse.'],
    ['voice', 'How we write', 'fa-comment-dots', 'The tone our posts have, and what to do and avoid.'],
];

$impPublicName = $bpuName;
$impPublicSubtitle = 'Brand guide';
$impPublicMark = $bpuMark;
$impPublicAccent = $bpuAccent;
$impPublicNoindex = !isset($no_index) || (bool) $no_index;
$impPublicCss = ['revised-frontend/style/imp.css', 'revised-frontend/style/imp-brand.css'];
include __DIR__ . '/Imp_public_head.tpl';
?>
    <div class="imp-brand-page imp-public-body" id="imp-brand-page">
        <p class="imp-brand-status" id="imp-brand-status" role="status" aria-live="polite"></p>

        <nav class="imp-brand-jump" aria-label="Sections">
            <?php foreach ($bpuSections as [$bpuJumpKey, $bpuJumpTitle]): ?>
                <a href="#imp-brand-h-<?= $bpuH($bpuJumpKey) ?>"><?= $bpuH($bpuJumpTitle) ?></a>
            <?php endforeach; ?>
            <a href="#imp-brand-h-share">Share</a>
        </nav>

        <noscript><p class="imp-brand-noscript"><?= $bpuH($bpuName) ?>: turn on JavaScript to see this brand guide.</p></noscript>

        <div class="imp-brand-guide" id="imp-brand-root" data-audience="public">
            <?php foreach ($bpuSections as [$bpuKey, $bpuTitle, $bpuIcon, $bpuLede]): ?>
                <section class="imp-brand-sec" data-brand-sec="<?= $bpuH($bpuKey) ?>" aria-labelledby="imp-brand-h-<?= $bpuH($bpuKey) ?>">
                    <div class="imp-brand-sec-head">
                        <h2 id="imp-brand-h-<?= $bpuH($bpuKey) ?>"><i class="fas <?= $bpuH($bpuIcon) ?>" aria-hidden="true"></i><?= $bpuH($bpuTitle) ?></h2>
                        <?php if ($bpuLede !== ''): ?><p><?= $bpuH($bpuLede) ?></p><?php endif; ?>
                    </div>
                    <div class="imp-brand-sec-body"></div>
                </section>
            <?php endforeach; ?>

            <section class="imp-brand-sec" data-brand-sec="share" aria-labelledby="imp-brand-h-share">
                <div class="imp-brand-sec-head">
                    <h2 id="imp-brand-h-share"><i class="fas fa-share-nodes" aria-hidden="true"></i>Share</h2>
                    <p>Download the brand sheet and logos for a story, a flyer or a design.</p>
                </div>
                <div class="imp-brand-share-tools">
                    <div class="imp-brand-downloads">
                        <button type="button" class="imp-btn imp-btn-primary" id="imp-brand-sheet-btn"><i class="fas fa-file-pdf" aria-hidden="true"></i>Download brand sheet (PDF)</button>
                        <button type="button" class="imp-btn imp-btn-secondary" id="imp-brand-logos-btn"><i class="fas fa-file-zipper" aria-hidden="true"></i>Download logos (zip)</button>
                    </div>
                </div>
                <div class="imp-brand-sec-body"></div>
            </section>

            <footer class="imp-brand-foot" data-brand-sec="foot"></footer>
        </div>
    </div>
</div><?php /* .imp-public, opened in Imp_public_head.tpl */ ?>

<script>window.ImpBrand = <?= (json_encode($bpuBrand, $bpuFlags) ?: 'null') ?>;</script>
<script>window.ImpBrandPage = <?= (json_encode($bpuConfig, $bpuFlags) ?: 'null') ?>;</script>
<script src="<?= $bpuH($bpuJs('imp/imp-fonts.js')) ?>"></script>
<script src="<?= $bpuH($bpuJs('imp/imp-brand-core.js')) ?>"></script>
<script src="<?= $bpuH($bpuJs('imp/imp-brand-ui.js')) ?>"></script>
<script src="<?= $bpuH($bpuJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $bpuH($bpuJs('imp/imp-pdf.js')) ?>"></script>
<script src="<?= $bpuH($bpuJs('imp/imp-brand-sheet.js')) ?>"></script>
<script src="<?= $bpuH($bpuJs('imp/imp-brand-view.js')) ?>"></script>
<script src="<?= $bpuH($bpuJs('imp/imp-brand-kit.js')) ?>"></script>
