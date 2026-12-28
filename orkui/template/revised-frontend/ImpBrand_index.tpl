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
 * Managers (B-M2, B-M3, B-M5, B-M11) also get, in markup so they exist
 * before the script runs: the guided-setup banner frame (#imp-brand-setup,
 * hidden until imp-brand-edit.js decides to show it), the mark-upload frame
 * (<template id="imp-brand-markup-tpl">: the attestation ImpBrand::MARK_ATTEST
 * and the file control and Upload button, both disabled until it is ticked),
 * the two Share switches (#imp-brand-public-on "Share our brand page",
 * #imp-brand-public-listed "Show a Brand link on our profile") and
 * imp-brand-edit.js, loaded last. Members get none of these.
 *
 * Managers also get the Changes section (S8, #imp-brand-changes, after
 * Share): a toggle (#imp-brand-changes-btn) over a hidden panel holding the
 * empty DataTable #imp-brand-log (When, Who, What, Before, After), which
 * imp-brand-edit.js fills from ImpBrandAjax/log the first time it opens;
 * DataTables is loaded for managers only. Amtgard-scope managers (S7) also
 * get <template id="imp-brand-starter-tpl">: ImpBrand::STARTER_RULES as hint
 * rows, each with an "Add this rule" button (data-starter-add = its index in
 * ImpBrandPage.starterRules), which the script places under Do and don't.
 * (Controller_ImpBrand::index passes $BrandStarterRules at Amtgard only.)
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
$bpIsManager = $bpRole === 'manager';
$bpIsOfficer = !empty($ImpIsOfficer);   // the public switches: not for a Marketing lead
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

// S7: starter rules, {kind: do|dont, text}. The controller hands them over for Amtgard-scope managers only.
$bpStarters = [];
if ($bpIsManager && is_array($BrandStarterRules ?? null)) {
    foreach (array_values($BrandStarterRules) as $bpRule) {
        if (is_array($bpRule) && is_scalar($bpRule['text'] ?? null) && trim((string) $bpRule['text']) !== '') {
            $bpStarters[] = ['kind' => ($bpRule['kind'] ?? '') === 'dont' ? 'dont' : 'do', 'text' => (string) $bpRule['text']];
        }
    }
}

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
    'starterRules' => $bpStarters,
    'pressUrl' => $bpPress,
    'profileUrl' => $bpProfile,
];

// [key, heading, icon, lede]
$bpSections = [
    ['colors', 'Colors', 'fa-droplet', 'Tap a swatch to copy its code.'],
    ['marks', 'Logos and heraldry', 'fa-shield-halved', ''],
    ['fonts', 'Fonts', 'fa-font', ''],
    ['words', 'Words', 'fa-quote-left', 'Names, website, taglines, hashtags, accounts and the About text to reuse.'],
    ['voice', 'How we write', 'fa-comment-dots', 'The tone your posts should have, and what to do and avoid.'],
];

// Managers: the saved public-page state for the two Share switches (own values first).
$bpPublic = ['on' => false, 'listed' => false];
if ($bpIsManager) {
    $bpPubSrc = is_array($BrandOwn['public'] ?? null) ? $BrandOwn['public']
        : (is_array($bpBrand['public'] ?? null) ? $bpBrand['public'] : []);
    $bpPublic['on'] = !empty($bpPubSrc['on']);
    $bpPublic['listed'] = $bpPublic['on'] && !empty($bpPubSrc['listed']);
}
$bpLevelWord = $bpP > 0 ? 'park' : ($bpK > 0 ? 'kingdom' : 'group');
?>
<?php if ($bpIsManager): ?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<?php endif; ?>
<?php if (!is_array($ImpBrand ?? null) && $bpBrand !== null): ?>
<link rel="stylesheet" href="<?= $bpH($bpCss('revised-frontend/style/imp-brand.css')) ?>">
<script>window.ImpBrand = <?= (json_encode($bpBrand, $bpFlags) ?: 'null') ?>;</script>
<script src="<?= $bpH($bpJs('imp/imp-brand-core.js')) ?>"></script>
<script src="<?= $bpH($bpJs('imp/imp-brand-ui.js')) ?>"></script>
<?php endif; ?>

    <div class="imp-brand-page" id="imp-brand-page">
        <p class="imp-brand-status" id="imp-brand-status" role="status" aria-live="polite"></p>

        <nav class="imp-brand-jump" aria-label="Sections">
            <?php foreach ($bpSections as [$bpJumpKey, $bpJumpTitle]): ?>
                <a href="#imp-brand-h-<?= $bpH($bpJumpKey) ?>"><?= $bpH($bpJumpTitle) ?></a>
            <?php endforeach; ?>
            <a href="#imp-brand-h-share">Share</a>
        </nav>

        <noscript><p class="imp-brand-noscript"><?= $bpH($bpBrand['scope']['fullName'] ?? ($bpScope['name'] ?? '')) ?>: turn on JavaScript to see this brand guide.</p></noscript>

<?php if ($bpIsManager): ?>
        <section class="imp-brand-setup" id="imp-brand-setup" aria-labelledby="imp-brand-setup-h" hidden>
            <h2 class="imp-brand-setup-h" id="imp-brand-setup-h"><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i>Make this brand your own</h2>
            <div class="imp-brand-setup-body"></div>
        </section>

        <template id="imp-brand-markup-tpl">
            <div class="imp-brand-markup" data-markup="root">
                <p class="imp-brand-markup-note"><i class="fas fa-circle-info" aria-hidden="true"></i><span>Logos and heraldry only. Photos go on the Photos page. Only upload logos your group has the right to use.</span></p>
                <label class="imp-check imp-brand-attest">
                    <input type="checkbox" data-markup="attest" required>
                    <span>This is not a photograph of people.</span>
                </label>
                <div class="imp-field">
                    <label class="imp-label" for="imp-brand-mark-file">Image file</label>
                    <input type="file" class="imp-brand-file" id="imp-brand-mark-file" data-markup="file" accept="image/png,image/jpeg,image/webp" aria-describedby="imp-brand-mark-file-hint" disabled>
                    <p class="imp-hint" id="imp-brand-mark-file-hint">PNG, JPEG or WebP. Images over 5 MB are made smaller for you. Tick the box above first.</p>
                </div>
                <div class="imp-brand-markup-preview" data-markup="preview" hidden></div>
                <label class="imp-check" data-markup="keyrow" hidden>
                    <input type="checkbox" data-markup="key">
                    <span>Remove the white background</span>
                </label>
                <p class="imp-brand-ed-warn" data-markup="warn" hidden></p>
                <div class="imp-brand-markup-fields" data-markup="fields">
                    <div class="imp-field">
                        <label class="imp-label" for="imp-brand-mark-name">Name</label>
                        <input type="text" class="imp-input" id="imp-brand-mark-name" data-markup="name" maxlength="40" autocomplete="off">
                    </div>
                    <div class="imp-field">
                        <label class="imp-label" for="imp-brand-mark-kind">Kind</label>
                        <select class="imp-input" id="imp-brand-mark-kind" data-markup="kind">
                            <option value="logo">Logo</option>
                            <option value="wordmark">Name only (no picture)</option>
                            <option value="icon">Icon</option>
                            <option value="heraldry">Heraldry</option>
                        </select>
                    </div>
                    <label class="imp-check">
                        <input type="checkbox" data-markup="internal">
                        <span>Internal: hidden from the public page and the brand sheet</span>
                    </label>
                </div>
                <p class="imp-brand-ed-error" data-markup="error" role="alert"></p>
                <div class="imp-brand-ed-actions">
                    <button type="button" class="imp-btn imp-btn-primary" data-markup="upload" disabled><i class="fas fa-upload" aria-hidden="true"></i>Upload</button>
                    <button type="button" class="imp-btn imp-btn-secondary" data-markup="cancel">Cancel</button>
                </div>
            </div>
        </template>
<?php if ($bpStarters !== []): ?>

        <template id="imp-brand-starter-tpl">
            <div class="imp-brand-starter" data-starter="root" role="group" aria-labelledby="imp-brand-starter-h">
                <h4 class="imp-brand-starter-h" id="imp-brand-starter-h"><i class="fas fa-lightbulb" aria-hidden="true"></i>Starter rules</h4>
                <p class="imp-brand-starter-lede">Suggestions for Amtgard-wide guidance. Nothing is added until you choose it.</p>
                <ul class="imp-brand-starter-list">
<?php foreach ($bpStarters as $bpI => $bpRule): ?>
                    <li class="imp-brand-starter-row is-<?= $bpH($bpRule['kind']) ?>" data-starter-row="<?= (int) $bpI ?>">
                        <span class="imp-brand-starter-kind"><i class="fas <?= $bpRule['kind'] === 'dont' ? 'fa-xmark' : 'fa-check' ?>" aria-hidden="true"></i><?= $bpRule['kind'] === 'dont' ? 'Don’t' : 'Do' ?></span>
                        <span class="imp-brand-starter-text"><?= $bpH($bpRule['text']) ?></span>
                        <button type="button" class="imp-btn imp-btn-secondary imp-brand-starter-add" data-starter-add="<?= (int) $bpI ?>"><i class="fas fa-plus" aria-hidden="true"></i><span>Add this rule</span></button>
                    </li>
<?php endforeach; ?>
                </ul>
            </div>
        </template>
<?php endif; ?>
<?php endif; ?>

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
<?php if ($bpIsOfficer): ?>
                    <div class="imp-brand-public" id="imp-brand-public" role="group" aria-labelledby="imp-brand-public-h">
                        <h3 class="imp-brand-public-h" id="imp-brand-public-h">Public brand page</h3>
                        <label class="imp-brand-switch" for="imp-brand-public-on">
                            <input type="checkbox" id="imp-brand-public-on" role="switch"<?= $bpPublic['on'] ? ' checked' : '' ?>>
                            <span class="imp-brand-switch-track" aria-hidden="true"></span>
                            <span class="imp-brand-switch-text">Share our brand page
                                <span class="imp-brand-switch-hint">Anyone with the link can see this guide and download the sheet and logos. Anything marked internal stays private.</span>
                            </span>
                        </label>
                        <label class="imp-brand-switch" for="imp-brand-public-listed">
                            <input type="checkbox" id="imp-brand-public-listed" role="switch"<?= $bpPublic['listed'] ? ' checked' : '' ?><?= $bpPublic['on'] ? '' : ' disabled' ?>>
                            <span class="imp-brand-switch-track" aria-hidden="true"></span>
                            <span class="imp-brand-switch-text">Show a Brand link on our profile
                                <span class="imp-brand-switch-hint">Adds a Brand link to the <?= $bpH($bpLevelWord) ?> profile while the page is shared.</span>
                            </span>
                        </label>
                    </div>
<?php elseif ($bpIsManager): ?>
                    <p class="imp-hint">The public brand page is <?= $bpPublic['on'] ? 'on' : 'off' ?>. Only an officer can turn it <?= $bpPublic['on'] ? 'off' : 'on' ?>.</p>
<?php endif; ?>
                </div>
                <div class="imp-brand-sec-body"></div>
            </section>

<?php if ($bpIsManager): ?>
            <section class="imp-brand-sec imp-brand-changes" id="imp-brand-changes" data-brand-sec="changes" aria-labelledby="imp-brand-h-changes">
                <div class="imp-brand-sec-head">
                    <h2 id="imp-brand-h-changes"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i>Changes</h2>
                    <p>The last 50 changes to this brand: who made them, and what it was before and after. Only officers see this.</p>
                </div>
                <button type="button" class="imp-btn imp-btn-secondary imp-brand-changes-btn" id="imp-brand-changes-btn" aria-expanded="false" aria-controls="imp-brand-changes-panel"><i class="fas fa-chevron-down" aria-hidden="true"></i><span>Show changes</span></button>
                <div class="imp-brand-changes-panel" id="imp-brand-changes-panel" hidden>
                    <p class="imp-brand-changes-msg" id="imp-brand-changes-msg" role="status"></p>
                    <div class="rp-table-area imp-table-area imp-brand-log-area">
                        <table class="display imp-dt imp-brand-log" id="imp-brand-log">
                            <thead>
                                <tr>
                                    <th class="imp-brand-log-when">When</th>
                                    <th>Who</th>
                                    <th>What</th>
                                    <th class="imp-brand-log-val">Before</th>
                                    <th class="imp-brand-log-val">After</th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                    </div>
                </div>
            </section>
<?php endif; ?>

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
<script src="<?= $bpH($bpJs('imp/imp-brand-tabs.js')) ?>"></script>
<script src="<?= $bpH($bpJs('imp/imp-brand-view.js')) ?>"></script>
<script src="<?= $bpH($bpJs('imp/imp-brand-kit.js')) ?>"></script>
<?php if ($bpIsManager): ?>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="<?= $bpH($bpJs('imp/imp-brand-edit.js')) ?>"></script>
<?php endif; ?>
