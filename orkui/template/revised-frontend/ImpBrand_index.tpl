<?php
/**
 * The brand page (Controller_ImpBrand::index, B-M1): the scope's resolved
 * brand, which members read and managers edit in place. This template prints
 * the frames; imp-brand-view.js (ImpBrandView.render) fills them from
 * window.ImpBrand, the member brand the header's quick-panel partial already
 * printed (this page prints $Brand itself only when the header has none).
 *
 * Data: the shell data of ImpPage::impGate(), plus $Brand (member brand),
 * $BrandOwn (managers, else null), $BrandQr ({size, rows} or null),
 * $BrandAboutDraft ({base, loaner} or null), $BrandStarterRules (list).
 *
 * Frames, in order (each a labelled <section data-brand-sec="…"> with an
 * empty .imp-brand-sec-body): colors, marks, fonts, words, voice, share,
 * then the footer. The Share frame carries the two downloads
 * (#imp-brand-sheet-btn, #imp-brand-logos-btn) and the "Include internal
 * notes" switch (#imp-brand-internal) in markup, so they exist before the
 * script runs. One polite status region (#imp-brand-status) for the page.
 *
 * window.ImpBrandPage = {audience:'member', uir, csrf, scope, role, fontsUrl,
 * own, qr, aboutDraft, starterRules, pressUrl, profileUrl}. pressUrl comes
 * from the shell's Urls (the Press Kit's nav route when it is shipped and
 * open here), else ''. Every JSON emission is script-safe.
 *
 * Managers' editors (imp-brand-edit.js) are added by a later task.
 */
$impShowRule = false;   // Brand never places a photo: no no-minors line here.
include __DIR__ . '/Imp_header.tpl';

$bpH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
// Cache-busted script URL; a file not built yet still gets its tag (v=0).
$bpJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$bpCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$bpFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

$bpScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$bpK = (int) ($bpScope['kingdom_id'] ?? 0);
$bpP = (int) ($bpScope['park_id'] ?? 0);
$bpToken = (string) ($bpScope['token'] ?? 'a');
$bpRole = (string) ($ImpRole ?? 'member') === 'manager' ? 'manager' : 'member';
$bpBrand = is_array($Brand ?? null) ? $Brand : null;
$bpUrls = is_array($ImpShell['Urls'] ?? null) ? $ImpShell['Urls'] : [];
$bpPress = is_scalar($bpUrls['press'] ?? null) && (string) $bpUrls['press'] !== '' ? UIR . (string) $bpUrls['press'] : '';
$bpProfile = $bpP > 0 ? UIR . 'Park/profile/' . $bpP : ($bpK > 0 ? UIR . 'Kingdom/profile/' . $bpK : '');

$bpQr = null;
if (is_array($BrandQr ?? null) && is_array($BrandQr['rows'] ?? null)) {
    $bpQr = ['size' => (int) ($BrandQr['size'] ?? 0), 'rows' => array_values(array_map('strval', $BrandQr['rows']))];
}
$bpDraft = $bpRole === 'manager' && is_array($BrandAboutDraft ?? null)
    ? ['base' => (string) ($BrandAboutDraft['base'] ?? ''), 'loaner' => (string) ($BrandAboutDraft['loaner'] ?? '')]
    : null;

$bpConfig = [
    'audience' => 'member',
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => $bpToken,
    'role' => $bpRole,
    'fontsUrl' => HTTP_TEMPLATE . 'revised-frontend/style/fonts/',
    'own' => $bpRole === 'manager' && is_array($BrandOwn ?? null) ? $BrandOwn : null,
    'qr' => $bpQr,
    'aboutDraft' => $bpDraft,
    'starterRules' => $bpRole === 'manager' && is_array($BrandStarterRules ?? null) ? array_values($BrandStarterRules) : [],
    'pressUrl' => $bpPress,
    'profileUrl' => $bpProfile,
];

// [key, heading, icon, lede]
$bpSections = [
    ['colors', 'Colors', 'fa-droplet', 'Tap a swatch to copy its code.'],
    ['marks', 'Logos and heraldry', 'fa-shield-halved', ''],
    ['fonts', 'Fonts', 'fa-font', ''],
    ['words', 'Words', 'fa-quote-left', 'Names, taglines, hashtags, accounts and the About text to reuse.'],
    ['voice', 'Voice', 'fa-comment-dots', 'How we sound, and what to do and avoid.'],
];
?>
<?php if (!is_array($ImpBrand ?? null) && $bpBrand !== null): ?>
<link rel="stylesheet" href="<?= $bpH($bpCss('revised-frontend/style/imp-brand.css')) ?>">
<script>window.ImpBrand = <?= (json_encode($bpBrand, $bpFlags) ?: 'null') ?>;</script>
<script src="<?= $bpH($bpJs('imp/imp-brand-core.js')) ?>"></script>
<script src="<?= $bpH($bpJs('imp/imp-brand-ui.js')) ?>"></script>
<?php endif; ?>

    <div class="imp-brand-page" id="imp-brand-page">
        <p class="imp-brand-status" id="imp-brand-status" role="status" aria-live="polite"></p>

        <noscript><p class="imp-brand-noscript"><?= $bpH($bpBrand['scope']['fullName'] ?? ($bpScope['name'] ?? '')) ?>: turn on JavaScript to see this brand guide.</p></noscript>

        <div class="imp-brand-guide" id="imp-brand-root" data-audience="member">
            <?php foreach ($bpSections as [$bpKey, $bpTitle, $bpIcon, $bpLede]): ?>
                <section class="imp-brand-sec" data-brand-sec="<?= $bpH($bpKey) ?>" aria-labelledby="imp-brand-h-<?= $bpH($bpKey) ?>">
                    <div class="imp-brand-sec-head">
                        <h2 id="imp-brand-h-<?= $bpH($bpKey) ?>"><i class="fas <?= $bpH($bpIcon) ?>" aria-hidden="true"></i><?= $bpH($bpTitle) ?></h2>
                        <?php if ($bpLede !== ''): ?><p><?= $bpH($bpLede) ?></p><?php endif; ?>
                    </div>
                    <div class="imp-brand-sec-body"></div>
                </section>
            <?php endforeach; ?>

            <section class="imp-brand-sec" data-brand-sec="share" aria-labelledby="imp-brand-h-share">
                <div class="imp-brand-sec-head">
                    <h2 id="imp-brand-h-share"><i class="fas fa-share-nodes" aria-hidden="true"></i>Share</h2>
                    <p>Download the brand for a printer, a designer or a press contact.</p>
                </div>
                <div class="imp-brand-share-tools">
                    <div class="imp-brand-downloads">
                        <button type="button" class="imp-btn imp-btn-primary" id="imp-brand-sheet-btn"><i class="fas fa-file-pdf" aria-hidden="true"></i>Download brand sheet (PDF)</button>
                        <button type="button" class="imp-btn imp-btn-secondary" id="imp-brand-logos-btn"><i class="fas fa-file-zipper" aria-hidden="true"></i>Download logos (zip)</button>
                    </div>
                    <label class="imp-brand-switch" for="imp-brand-internal">
                        <input type="checkbox" id="imp-brand-internal" role="switch">
                        <span class="imp-brand-switch-track" aria-hidden="true"></span>
                        <span class="imp-brand-switch-text">Include internal notes
                            <span class="imp-brand-switch-hint">The sheet is then headed “Internal: not for distribution” and internal logos join the zip.</span>
                        </span>
                    </label>
                </div>
                <div class="imp-brand-sec-body"></div>
            </section>

            <footer class="imp-brand-foot" data-brand-sec="foot"></footer>
        </div>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpBrandPage = <?= (json_encode($bpConfig, $bpFlags) ?: 'null') ?>;</script>
<script src="<?= $bpH($bpJs('revised.js')) ?>"></script>
<script src="<?= $bpH($bpJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $bpH($bpJs('imp/imp-api.js')) ?>"></script>
<script src="<?= $bpH($bpJs('imp/imp-pdf.js')) ?>"></script>
<script src="<?= $bpH($bpJs('imp/imp-brand-sheet.js')) ?>"></script>
<script src="<?= $bpH($bpJs('imp/imp-brand-view.js')) ?>"></script>
<script src="<?= $bpH($bpJs('imp/imp-brand-kit.js')) ?>"></script>
