<?php
/**
 * Print Studio (Controller_ImpPrint::index, page 'make'): flyers, posters,
 * handbills and signs, made in the browser (print-design §8.1, spec §5.5).
 *
 * Two regions:
 *   #impp-chooser  "What are you making?": one button per job (the script
 *                  hides the ones ImpPrintCore.jobsFor(level) doesn't offer at
 *                  this scope), "Open a saved design" when the Designs page
 *                  exists, and the restorable local draft (#impp-draft).
 *   #impp-studio   laid out like Image Studio (imp.css .imp-studio grid, the
 *                  same phone bottom sheet): the photo strip (#impp-strip:
 *                  search, "Print-ready for this size", a "No photo" tile,
 *                  tiles with print-fitness badges, a link to the library's
 *                  Upload page; never a file control), the stage (conflict
 *                  bar, Undo / Redo / Reset all, "Ready to print?" with its
 *                  count, "See it photocopied", "Show trim and safe area",
 *                  the canvas with the inline text editor #impp-editor and
 *                  the in-place editor #impp-pop, the live ppi line, the size
 *                  thumbnails), and the tools (Size, Layout, Details, Photo,
 *                  Style, QR code: one open at a time, in place) with Save and Download pinned at the foot
 *                  (Download is enabled by the script and opens the
 *                  download sheet #impp-dl). imp-print-studio.js fills every panel from the doc.
 *
 * Data: the shell data of ImpPage::impGate() and $Print (Controller_ImpPrint:
 * Token, Level, Wordmark {Rank, Name}, QrEnv {PublicHost, IsTestServer},
 * Open {design, template, job, event, detail, photo, product, occ, from},
 * Jobs, Products, Layouts), and $Templates (ImpDesign::templatesFor without
 * the docs: DesignId, Name, Job, Product, FromToken, FromName, Own) for the
 * chooser's "Start from a template" row (#impp-templates): the templates
 * from above first, each "From {name}", then the scope's own; each a link
 * to &template={id}, which opens an unsaved copy. Designs, events, park
 * days, photos and QR codes are read by the script through ImpPrintAjax.
 *
 * Second wave (print-design §9.11, §11.2; spec §5.5 SHOULD): "Make the
 * matching post" (#impp-matching, under Download, shown by the script when
 * Image Studio is shipped) hands the flyer to Image Studio; "See it
 * photocopied" paints the preview as a copier would and lists what turns
 * gray on gray (#impp-copy-notes); the download sheet adds "Crop marks"
 * (Print shop only) and "Download for screens" (a 1080 px JPEG).
 *
 * window.ImpConfig = {uir, csrf, scope, scopeName, role, print: $Print,
 * plan: $PlanHandoff or null, fontsUrl, phoenix, uploadUrl, designsUrl}; every JSON emission
 * is script-safe (JSON_HEX_TAG, invalid UTF-8 substituted). The brand is
 * window.ImpBrand (the header's partial); ImpBrandCore always reaches the
 * page: from that partial, or loaded here when $ImpBrand is not an array.
 *
 * Opened for a plan item ($PlanHandoff is an array, spec §7.4): imp-plan-link.js
 * loads before the studio script, "Attach to plan" (#impp-plan) sits under
 * Save and Download, and "Attach this PDF to the plan" (#impp-plan-pdf-row)
 * in the download sheet's done panel. The script enables them only while the
 * design is saved ("Save the design first." otherwise).
 *
 * Publish to Downloads (Task 83, spec §7.6): when the Press Kit is shipped
 * and open in this scope (the shell's Urls has 'press'), "Publish to
 * Downloads" (#impp-publish) sits under Save and Download and the page loads
 * imp-press-publish.js before the studio script. The script shows the row
 * only when ImpShell.url('press') is not '', and enables the button only
 * while the design is saved ("Save the design first." otherwise); the PDF it
 * hands ImpPressPublish.open() is the home-mode PDF from the normal export
 * path, so "Ready to print?" and the credit rule apply.
 *
 * Print places library photos, so the no-minors line shows ($impShowRule).
 */
$impShowRule = true;
include __DIR__ . '/Imp_header.tpl';

$ppH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
// Cache-busted asset URLs; a file not on disk still gets its tag (v=0).
$ppJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$ppCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$ppFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

$ppScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$ppToken = (string) ($ppScope['token'] ?? 'a');
$ppRole = (string) ($ImpRole ?? 'member') === 'manager' ? 'manager' : 'member';
$ppPrint = is_array($Print ?? null) ? $Print : [];
$ppPhoenix = defined('HTTP_ASSETS') ? (string) parse_url(HTTP_ASSETS . 'images/clippy_large.png', PHP_URL_PATH) : '';
$ppDesigns = is_file(__DIR__ . '/ImpPrint_designs.tpl') ? UIR . 'ImpPrint/designs/' . $ppToken : '';
$ppUpload = UIR . 'Imp/upload/' . $ppToken;
// The Planner's handoff (Model_ImpPrint::print_plan): an array only when the
// page was opened for a plan item this viewer can attach to.
$ppPlan = is_array($PlanHandoff ?? null) ? $PlanHandoff : null;
// The Press Kit's route in this scope, from the shell (ImpSuite::page Urls):
// '' when it is not shipped or not open here.
$ppShellUrls = is_array($ImpShell['Urls'] ?? null) ? $ImpShell['Urls'] : [];
$ppPress = is_scalar($ppShellUrls['press'] ?? null) ? (string) $ppShellUrls['press'] : '';
$ppTemplates = is_array($Templates ?? null) ? array_values(array_filter($Templates, 'is_array')) : [];
// The words ImpPrintCore uses for products (PRODUCTS[].label).
$ppProducts = [
    'letter' => 'Letter flyer', 'a4' => 'A4 flyer', 'tabloid' => 'Tabloid poster', 'a3' => 'A3 poster',
    'half_letter' => 'Half-sheet handbill', 'quarter_letter' => 'Quarter-sheet handbill', 'a5' => 'A5 handbill',
    'a6' => 'A6 handbill', 'card_us' => 'Pocket card', 'card_iso' => 'Pocket card',
];

$ppConfig = [
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => $ppToken,
    'scopeName' => (string) ($ppScope['name'] ?? ''),
    'role' => $ppRole,
    'print' => $ppPrint,
    'plan' => $ppPlan,
    'fontsUrl' => HTTP_TEMPLATE . 'revised-frontend/style/fonts/',
    'phoenix' => $ppPhoenix,
    'uploadUrl' => $ppUpload,
    'designsUrl' => $ppDesigns,
];

// The chooser: [job key, label, one line]; the script draws each one's picture. The labels are ImpPrintCore.JOBS's.
$ppJobs = [
    ['recruit', 'Recruit for my park', 'A flyer for the library board, the game store and the campus.'],
    ['event_poster', 'Event poster', 'Your event’s name, date and place, filled from the ORK.'],
    ['event_handbill', 'Event handbill', 'Small flyers to hand out, four to a sheet.'],
    ['table_sign', 'Demo table sign', 'A sign for your demo table, with a big QR code.'],
    ['site_sign', 'Site sign', 'Registration, Troll (check-in), Parking or Feast, with an arrow.'],
    ['custom', 'Flyer or poster', 'A flyer or poster for Amtgard as a whole.'],
];

// The recruiting claims, in ImpPrintCore.CLAIMS's keys and words.
$ppClaims = [
    'new_players' => 'New players welcome', 'no_experience' => 'No experience needed',
    'loaner_gear' => 'Loaner gear available', 'free_to_try' => 'Free to try',
];

// [key, long name, short name, icon]
$ppTools = [
    ['size', 'Size', 'Size', 'fa-ruler-combined'],
    ['layout', 'Layout', 'Layout', 'fa-table-cells-large'],
    ['details', 'Details', 'Details', 'fa-pen-to-square'],
    ['photo', 'Photo', 'Photo', 'fa-image'],
    ['style', 'Style', 'Style', 'fa-palette'],
    ['qr', 'QR code', 'QR', 'fa-qrcode'],
];
// The first tool of each later group gets a divider (the order is unchanged):
// the one after Layout, and Style.
$ppToolGaps = ['details', 'style'];
?>
<link rel="stylesheet" href="<?= $ppH($ppCss('revised-frontend/style/imp-print.css')) ?>">
<link rel="stylesheet" href="<?= $ppH($ppCss('revised-frontend/style/imp-phone.css')) ?>">
<?php if ($ppPress !== '') : /* the Publish to Downloads sheet (imp-press-publish.js) */ ?>
<link rel="stylesheet" href="<?= $ppH($ppCss('revised-frontend/style/imp-press.css')) ?>">
<?php endif; ?>

    <div class="impp" id="impp-root">
        <noscript><p class="impp-noscript">Turn on JavaScript to make a flyer.</p></noscript>

        <div class="impp-notices" id="impp-notices" role="status" aria-live="polite"></div>

        <section class="impp-chooser" id="impp-chooser" aria-labelledby="impp-chooser-h">
            <div class="imp-msg imp-msg-info impp-draft" id="impp-draft" hidden>
                <i class="fas fa-clock-rotate-left" aria-hidden="true"></i>
                <p class="impp-draft-text" id="impp-draft-text"></p>
                <span class="impp-draft-actions">
                    <button type="button" class="imp-btn imp-btn-primary imp-btn-sm" id="impp-draft-restore">Restore</button>
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" id="impp-draft-discard">Discard</button>
                </span>
            </div>

            <div class="impp-chooser-head">
                <h2 class="impp-chooser-h" id="impp-chooser-h">What are you making?</h2>
<?php if ($ppDesigns !== ''): ?>
                <a class="imp-btn imp-btn-secondary imp-btn-sm" href="<?= $ppH($ppDesigns) ?>" data-imp-guard><i class="fas fa-folder-open" aria-hidden="true"></i><span>Open a saved design</span></a>
<?php endif; ?>
            </div>
            <div class="impp-jobs" id="impp-jobs">
<?php foreach ($ppJobs as [$ppKey, $ppLabel, $ppLine]): ?>
                <button type="button" class="impp-job" data-job="<?= $ppH($ppKey) ?>">
                    <canvas class="impp-job-thumb" width="360" height="264" aria-hidden="true"></canvas>
                    <span class="impp-job-name"><?= $ppH($ppLabel) ?></span>
                    <span class="impp-job-line"><?= $ppH($ppLine) ?></span>
                </button>
<?php endforeach; ?>
            </div>
            <section class="impp-events" id="impp-events" aria-labelledby="impp-events-h" hidden>
                <h2 class="impp-chooser-h" id="impp-events-h" tabindex="-1">Which event is it for?</h2>
                <ul class="impp-events-list" id="impp-events-list"></ul>
                <div class="impp-events-foot">
                    <button type="button" class="imp-btn imp-btn-secondary" id="impp-events-back"><i class="fas fa-arrow-left" aria-hidden="true"></i><span>Back</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary" id="impp-events-own">It isn’t in the ORK. I’ll type it in.</button>
                </div>
            </section>
<?php if ($ppTemplates !== []): ?>
            <section class="impp-templates" id="impp-templates" aria-labelledby="impp-templates-h">
                <div class="impp-templates-head">
                    <h3 class="impp-templates-h" id="impp-templates-h">Start from a template</h3>
                    <p class="impp-templates-line">A copy opens for you to change. The original stays as it is.</p>
                </div>
                <ul class="impp-tpl-list">
<?php
// Opened from the Planner: each template link keeps the plan item (and the
// plan file it replaces, as the server checked it), so "Attach to plan"
// is still offered on the copy. data-imp-guard asks before leaving a change,
// as the chooser's other links do.
$ppTplPlanQ = '';
if ($ppPlan !== null && (int) ($ppPlan['ItemId'] ?? 0) > 0) {
    $ppTplPlanQ = '&plan=' . (int) $ppPlan['ItemId'];
    $ppTplRep = (int) ($ppPlan['ReplaceAssetId'] ?? 0);
    if ($ppTplRep > 0) {
        $ppTplPlanQ .= '&replace=' . $ppTplRep;
    }
}
foreach ($ppTemplates as $ppT):
    $ppTid = (int) ($ppT['DesignId'] ?? 0);
    $ppTfrom = !empty($ppT['Own']) ? 'Ours' : 'From ' . (string) ($ppT['FromName'] ?? '');
    $ppTsize = $ppProducts[(string) ($ppT['Product'] ?? '')] ?? '';
    ?>
                    <li class="impp-tpl<?= !empty($ppT['Own']) ? ' is-own' : '' ?>">
                        <a class="impp-tpl-link" href="<?= $ppH(UIR . 'ImpPrint/index/' . $ppToken . '&template=' . $ppTid . $ppTplPlanQ) ?>" data-template="<?= $ppTid ?>" data-imp-guard>
                            <i class="fas fa-layer-group impp-tpl-icon" aria-hidden="true"></i>
                            <span class="impp-tpl-name"><?= $ppH($ppT['Name'] ?? '') ?></span>
                            <span class="impp-tpl-from"><?= $ppH($ppTfrom) ?><?= $ppTsize !== '' ? ' · ' . $ppH($ppTsize) : '' ?></span>
                        </a>
                    </li>
<?php endforeach; ?>
                </ul>
            </section>
<?php endif; ?>
        </section>

        <div class="imp-studio impp-studio" id="impp-studio" hidden>
            <a class="impp-phone-back" id="impp-phone-back" href="<?= $ppH($ppDesigns !== '' ? $ppDesigns : UIR . 'ImpPrint/index/' . $ppToken) ?>" data-imp-guard hidden>Back to flyers</a>
            <aside class="imp-strip impp-strip" id="impp-strip" aria-label="Photos">
                <div class="imp-search imp-strip-search">
                    <i class="fas fa-search" aria-hidden="true"></i>
                    <label class="rp-sr-only" for="impp-strip-q">Search photos</label>
                    <input type="search" class="imp-input" id="impp-strip-q" placeholder="Search photos" autocomplete="off">
                </div>
                <label class="impp-check impp-fit-only">
                    <input type="checkbox" id="impp-fit-only">
                    <span>Only photos sharp enough for this size</span>
                </label>
                <p class="impp-strip-pick" id="impp-strip-pick" hidden></p>
                <div class="imp-strip-list impp-strip-list" id="impp-strip-list" role="list" aria-label="Photos to print"></div>
                <p class="imp-strip-note" id="impp-strip-note" aria-live="polite" hidden></p>
                <a class="impp-upload-link" href="<?= $ppH($ppUpload) ?>" data-imp-guard><i class="fas fa-cloud-arrow-up" aria-hidden="true"></i><span>Upload a photo</span></a>
            </aside>

            <section class="imp-stage impp-stage" aria-label="Flyer">
                <div class="imp-msg imp-msg-warning impp-conflict" id="impp-conflict" role="alert" hidden>
                    <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                    <p class="impp-conflict-text" id="impp-conflict-text"></p>
                    <span class="impp-conflict-actions">
                        <button type="button" class="imp-btn imp-btn-primary imp-btn-sm" id="impp-conflict-copy">Save as a copy</button>
                        <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" id="impp-conflict-reload">Reload theirs</button>
                    </span>
                </div>

                <div class="imp-stage-bar impp-stage-bar" id="impp-stage-bar" role="group" aria-label="Edit history and checks">
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm imp-btn-icon" id="impp-undo" aria-keyshortcuts="Control+Z Meta+Z" data-tip="Undo (Ctrl or Cmd + Z)" disabled><i class="fas fa-rotate-left" aria-hidden="true"></i><span class="imp-btn-label">Undo</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm imp-btn-icon" id="impp-redo" aria-keyshortcuts="Control+Shift+Z Meta+Shift+Z" data-tip="Redo (Shift + Ctrl or Cmd + Z)" disabled><i class="fas fa-rotate-right" aria-hidden="true"></i><span class="imp-btn-label">Redo</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" id="impp-shuffle" data-tip="A new layout, shape and font. Your words, colors and photos stay, and Undo brings the last look back."><i class="fas fa-dice" aria-hidden="true"></i><span>Surprise me</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm imp-btn-icon" id="impp-reset" aria-label="Reset all" data-tip="Reset all: back to how this flyer started. Undo brings it back."><i class="fas fa-eraser" aria-hidden="true"></i><span class="imp-btn-label">Reset all</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm impp-preflight-btn" id="impp-preflight-btn" aria-expanded="false" aria-controls="impp-preflight"><i class="fas fa-list-check" aria-hidden="true"></i><span>Ready to print?</span><span class="impp-count" id="impp-preflight-count" hidden></span></button>
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" id="impp-gray" aria-pressed="false" data-tip="How the flyer looks on a black-and-white copier"><i class="fas fa-circle-half-stroke" aria-hidden="true"></i><span>See it photocopied</span></button>
                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" id="impp-guides" aria-pressed="false" data-tip="Keep words and QR codes inside the blue line, so none are cut off"><i class="fas fa-expand" aria-hidden="true"></i><span>Show where it gets cut</span></button>
                </div>

                <div class="imp-msg imp-msg-info impp-copy-notes" id="impp-copy-notes" role="status" aria-live="polite" hidden>
                    <i class="fas fa-circle-half-stroke" aria-hidden="true"></i>
                    <div class="impp-copy-body">
                        <p class="impp-copy-h">This is how a black-and-white copier prints it.</p>
                        <ul class="impp-copy-list" id="impp-copy-list"></ul>
                    </div>
                </div>

                <section class="impp-preflight" id="impp-preflight" aria-labelledby="impp-preflight-h" hidden>
                    <h3 class="impp-preflight-h" id="impp-preflight-h">Ready to print?</h3>
                    <p class="impp-preflight-ok" id="impp-preflight-ok" hidden><i class="fas fa-circle-check" aria-hidden="true"></i>Everything checks out.</p>
                    <ul class="impp-preflight-list" id="impp-preflight-list"></ul>
                </section>

                <div class="impp-claims" id="impp-claims" role="group" aria-labelledby="impp-claims-h" hidden>
                    <p class="impp-claims-h" id="impp-claims-h">What can you promise a newcomer? Tick what is true.</p>
                    <div class="impp-claims-row">
<?php foreach ($ppClaims as $ppKey => $ppLabel): ?>
                        <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm impp-claim" data-claim="<?= $ppH($ppKey) ?>" aria-pressed="false"><i class="fas fa-check" aria-hidden="true"></i><span><?= $ppH($ppLabel) ?></span></button>
<?php endforeach; ?>
                        <button type="button" class="imp-btn imp-btn-primary imp-btn-sm" id="impp-claims-done">Done</button>
                    </div>
                </div>

                <div class="impp-stage-body">
                <div class="impp-canvas-area" id="impp-canvas-area">
                    <div class="impp-canvas-box" id="impp-canvas-box">
                        <canvas id="impp-canvas" class="impp-canvas" tabindex="0" role="application" aria-roledescription="flyer editor"
                                aria-label="Flyer preview" aria-describedby="impp-canvas-hint"></canvas>
                        <textarea class="impp-editor" id="impp-editor" rows="1" spellcheck="true" aria-label="Edit the words" hidden></textarea>
                        <div class="impp-pop" id="impp-pop" role="dialog" aria-modal="false" aria-labelledby="impp-pop-h" hidden>
                            <p class="impp-pop-h" id="impp-pop-h"></p>
                            <div class="impp-pop-body" id="impp-pop-body"></div>
                            <div class="impp-pop-actions">
                                <button type="button" class="imp-btn imp-btn-primary imp-btn-sm" id="impp-pop-done">Done</button>
                            </div>
                        </div>
                    </div>
                    <p class="impp-canvas-hint rp-sr-only" id="impp-canvas-hint">Tap any words to change them, the date or place to edit it, or the logo to move it to the other side. Drag or pinch the photo to frame it. With the preview selected, the arrow keys move the photo, + and &minus; zoom, and Enter edits the title.</p>
                    <div class="impp-canvas-foot">
                        <p class="impp-ppi" id="impp-ppi" aria-live="polite"></p>
                        <p class="impp-canvas-tip">Tap words to change them. Drag the photo to frame it.</p>
                    </div>
                </div>

                <div class="impp-sizes" id="impp-sizes" role="group" aria-labelledby="impp-sizes-h">
                    <div class="impp-sizes-top">
                        <p class="impp-sizes-h" id="impp-sizes-h">Sizes</p>
                        <div class="imp-segment impp-family" role="radiogroup" aria-label="Paper sizes">
                            <label class="imp-seg"><input type="radio" name="impp-family" value="us"><span>US sizes</span></label>
                            <label class="imp-seg"><input type="radio" name="impp-family" value="iso"><span>A4 and metric</span></label>
                        </div>
                    </div>
                    <div class="impp-sizes-row" id="impp-sizes-row"></div>
                    <button type="button" class="imp-sizes-all" id="impp-sizes-all"><i class="fas fa-ruler-combined" aria-hidden="true"></i><span>All sizes</span></button>
                </div>
                </div>
            </section>

            <aside class="imp-toolbar impp-toolbar" id="impp-toolbar" aria-label="Flyer tools">
                <div class="imp-tools impp-tools" id="impp-tools">
<?php foreach ($ppTools as [$ppKey, $ppLong, $ppShort, $ppIcon]): ?>
                    <div class="imp-tool<?= in_array($ppKey, $ppToolGaps, true) ? ' imp-tool-gap' : '' ?>">
                        <button type="button" class="imp-tool-btn" id="impp-t-<?= $ppH($ppKey) ?>" data-tool="<?= $ppH($ppKey) ?>" aria-expanded="false" aria-controls="impp-p-<?= $ppH($ppKey) ?>">
                            <i class="fas <?= $ppH($ppIcon) ?>" aria-hidden="true"></i><span class="imp-tool-name"><span class="imp-tool-long"><?= $ppH($ppLong) ?></span><span class="imp-tool-short"><?= $ppH($ppShort) ?></span></span><span class="imp-tool-val" id="impp-v-<?= $ppH($ppKey) ?>"></span><i class="fas fa-chevron-down imp-tool-chev" aria-hidden="true"></i>
                        </button>
                        <div class="imp-pop impp-panel" id="impp-p-<?= $ppH($ppKey) ?>" role="group" aria-label="<?= $ppH($ppLong) ?>" hidden>
                            <p class="imp-pop-title"><?= $ppH($ppLong) ?></p>
                            <div class="impp-panel-body" id="impp-b-<?= $ppH($ppKey) ?>"></div>
<?php if ($ppKey === 'qr'): ?>
                            <p class="impp-qr-opens" id="impp-qr-opens" hidden>
                                <span class="impp-qr-opens-h">This code opens:</span>
                                <a class="impp-qr-link" id="impp-qr-link" href="#" target="_blank" rel="noopener"></a>
                            </p>
                            <a class="imp-btn imp-btn-secondary impp-qr-test" id="impp-qr-test" href="#" target="_blank" rel="noopener" hidden><i class="fas fa-up-right-from-square" aria-hidden="true"></i><span>Test this code</span></a>
                            <ul class="impp-qr-warn" id="impp-qr-warn"></ul>
<?php endif; ?>
                        </div>
                    </div>
<?php endforeach; ?>
                </div>

                <div class="imp-exports impp-exports">
<?php /* The download sheet (print-design §9.10): Home or Print-shop, n-up for
         handbills, PDF / PNG / Share, progress, then the printing instructions.
         imp-print-studio.js enables Download and runs every export through
         ImpPrintExport.prepare(). */ ?>
                    <section class="impp-dl" id="impp-dl" aria-labelledby="impp-dl-h" hidden>
                        <div class="impp-dl-head">
                            <h3 class="impp-dl-h" id="impp-dl-h">Download for printing</h3>
                            <button type="button" class="impp-dl-x" id="impp-dl-close" aria-label="Close" data-tip="Close"><i class="fas fa-xmark" aria-hidden="true"></i></button>
                        </div>
                        <fieldset class="impp-dl-modes" id="impp-dl-modes">
                            <legend class="impp-dl-legend">Where will you print it?</legend>
                            <label class="impp-choice impp-dl-mode">
                                <input type="radio" name="impp-dl-mode" value="home" checked>
                                <span><strong>At home or the office</strong><small>A PDF the size of the paper.</small></span>
                            </label>
                            <label class="impp-choice impp-dl-mode">
                                <input type="radio" name="impp-dl-mode" value="shop">
                                <span><strong>At a print shop</strong><small>The color runs a little past the edge, so the shop can cut it clean.</small></span>
                            </label>
                        </fieldset>
                        <label class="impp-choice impp-dl-nup" id="impp-dl-nup-row" hidden>
                            <input type="checkbox" id="impp-dl-nup">
                            <span id="impp-dl-nup-text">Several to a sheet, with cut lines</span>
                        </label>
                        <label class="impp-choice impp-dl-crop" id="impp-dl-crop-row" hidden>
                            <input type="checkbox" id="impp-dl-crop">
                            <span><strong>Add cutting marks</strong><small>Thin lines past the corners that show the shop where to cut. Ask first: some shops add their own.</small></span>
                        </label>
                        <div class="impp-dl-actions" id="impp-dl-actions">
                            <button type="button" class="imp-btn imp-btn-primary" id="impp-dl-pdf"><i class="fas fa-file-pdf" aria-hidden="true"></i><span>Download PDF</span></button>
                            <button type="button" class="imp-btn imp-btn-secondary" id="impp-dl-png"><i class="fas fa-file-image" aria-hidden="true"></i><span>Download as a picture (PNG)</span></button>
                            <button type="button" class="imp-btn imp-btn-secondary" id="impp-dl-screens" hidden><i class="fas fa-display" aria-hidden="true"></i><span>Download to post online (JPEG)</span></button>
                            <button type="button" class="imp-btn imp-btn-secondary" id="impp-dl-share" hidden><i class="fas fa-share-nodes" aria-hidden="true"></i><span>Share</span></button>
                            <button type="button" class="imp-btn imp-btn-primary" id="impp-dl-share-now" hidden><i class="fas fa-share-from-square" aria-hidden="true"></i><span>Share now</span></button>
                        </div>
                        <div class="imp-msg imp-msg-info impp-dl-big" id="impp-dl-big" hidden>
                            <p class="impp-dl-big-text" id="impp-dl-big-text"></p>
                            <span class="impp-dl-big-actions">
                                <button type="button" class="imp-btn imp-btn-primary imp-btn-sm" id="impp-dl-big-save">Save</button>
                                <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" id="impp-dl-big-cancel">Cancel</button>
                            </span>
                        </div>
                        <div class="imp-progress impp-dl-progress" id="impp-dl-progress" role="progressbar" aria-label="Making the file" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" hidden><span id="impp-dl-bar"></span></div>
                        <p class="impp-dl-status" id="impp-dl-status" role="status" aria-live="polite"></p>
                        <div class="imp-msg imp-msg-error impp-dl-error" id="impp-dl-error" role="alert" hidden>
                            <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                            <p class="impp-dl-error-text" id="impp-dl-error-text"></p>
                            <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" id="impp-dl-error-fix" hidden></button>
                        </div>
                        <div class="impp-dl-done" id="impp-dl-done" hidden>
                            <h4 class="impp-dl-done-h">How to print it</h4>
                            <ul class="impp-dl-steps" id="impp-dl-steps"></ul>
                            <div class="impp-dl-caption" id="impp-dl-caption" hidden>
                                <label class="imp-label" for="impp-dl-caption-text">The photo credit, for your post or email</label>
                                <div class="impp-dl-caption-row">
                                    <input type="text" class="imp-input" id="impp-dl-caption-text" readonly>
                                    <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" id="impp-dl-copy"><i class="fas fa-copy" aria-hidden="true"></i><span>Copy</span></button>
                                </div>
                            </div>
                            <p class="impp-dl-save-hint" id="impp-dl-save-hint" hidden>
                                <span>Save this design so the next officer can find it.</span>
                                <button type="button" class="imp-btn imp-btn-save kn-save-dirty imp-btn-sm" id="impp-dl-save"><i class="fas fa-floppy-disk" aria-hidden="true"></i><span>Save</span></button>
                            </p>
<?php if ($ppPlan !== null): ?>
                            <div class="impp-plan impp-plan-pdf-row" id="impp-plan-pdf-row" role="group" aria-label="Attach this PDF to the plan" hidden>
                                <button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" id="impp-plan-pdf" disabled><i class="fas fa-paperclip" aria-hidden="true"></i><span>Attach this PDF to the plan</span></button>
                                <p class="impp-save-status impp-plan-note" id="impp-plan-pdf-note">Save the design first.</p>
                                <p class="impp-save-status impp-plan-done" id="impp-plan-pdf-done" role="status" aria-live="polite" hidden></p>
                            </div>
<?php endif; ?>
                            <div class="impp-export-actions" id="impp-export-actions"></div>
                        </div>
                    </section>
                    <div class="impp-save-name" id="impp-save-name" hidden>
                        <label class="imp-label" for="impp-name">Name this design</label>
                        <input type="text" class="imp-input" id="impp-name" maxlength="120" autocomplete="off">
                        <div class="impp-save-name-actions">
                            <button type="button" class="imp-btn imp-btn-save kn-save-dirty" id="impp-name-ok">Save</button>
                            <button type="button" class="imp-btn imp-btn-secondary" id="impp-name-cancel">Cancel</button>
                        </div>
                    </div>
<?php if ($ppPlan !== null): ?>
                    <div class="impp-plan impp-plan-lead" id="impp-plan" role="group" aria-label="Attach to plan">
                        <button type="button" class="imp-btn imp-btn-secondary" id="impp-plan-attach" disabled><i class="fas fa-paperclip" aria-hidden="true"></i><span>Attach to plan</span></button>
                        <p class="impp-save-status impp-plan-note" id="impp-plan-note">Save the design first.</p>
                        <p class="impp-save-status impp-plan-done" id="impp-plan-done" role="status" aria-live="polite" hidden></p>
                    </div>
<?php endif; ?>
                    <p class="imp-save-state" id="impp-save-state"></p>
                    <div class="impp-save-row">
                        <button type="button" class="imp-btn imp-btn-save" id="impp-save"><i class="fas fa-floppy-disk" aria-hidden="true"></i><span>Save</span></button>
                        <button type="button" class="imp-btn imp-btn-secondary" id="impp-download" disabled aria-expanded="false" aria-controls="impp-dl" data-tip="A PDF to print, or a picture"><i class="fas fa-download" aria-hidden="true"></i><span>Download</span></button>
                    </div>
                    <button type="button" class="imp-btn imp-btn-secondary impp-more-btn" id="impp-exports-more" aria-expanded="false" aria-controls="impp-next"><span>More</span></button>
                    <p class="impp-save-status" id="impp-save-status" role="status" aria-live="polite"></p>
                    <div class="impp-next-list" id="impp-next">
                        <p class="impp-next-h">Next</p>
                        <button type="button" class="imp-btn imp-btn-secondary impp-matching impp-next" id="impp-matching" hidden data-tip="Makes a social post from this photo with this flyer's title, colors and look"><i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i><span>Make the matching post</span></button>
<?php if ($ppPress !== ''): ?>
                        <div class="impp-plan impp-publish" id="impp-publish-row" role="group" aria-label="Share on our Downloads page" hidden>
                            <button type="button" class="imp-btn imp-btn-secondary impp-next" id="impp-publish" disabled data-tip="Puts this design's PDF in your Press Kit, ready to download"><i class="fas fa-newspaper" aria-hidden="true"></i><span>Share on our Downloads page</span></button>
                            <p class="impp-save-status impp-plan-note" id="impp-publish-note">Save the design first.</p>
                            <p class="impp-save-status impp-plan-done" id="impp-publish-done" role="status" aria-live="polite" hidden></p>
                        </div>
<?php endif; ?>
                    </div>
                </div>
            </aside>
        </div>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= (json_encode($ppConfig, $ppFlags) ?: 'null') ?>;</script>
<?php /* The house date picker (Flatpickr, altInput), the same CDN pair as Image Studio. */ ?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="<?= $ppH($ppJs('revised.js')) ?>"></script>
<script src="<?= $ppH($ppJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $ppH($ppJs('imp/imp-api.js')) ?>"></script>
<script src="<?= $ppH($ppJs('imp/imp-pdf.js')) ?>"></script>
<?php if (!is_array($ImpBrand ?? null)) : /* no brand object: the header's partial printed nothing, so load ImpBrandCore here */ ?>
<script src="<?= $ppH($ppJs('imp/imp-brand-core.js')) ?>"></script>
<?php endif; ?>
<script src="<?= $ppH($ppJs('imp/imp-print-core.js')) ?>"></script>
<script src="<?= $ppH($ppJs('imp/imp-post-art.js')) ?>"></script>
<script src="<?= $ppH($ppJs('imp/imp-print-paint.js')) ?>"></script>
<script src="<?= $ppH($ppJs('imp/imp-file.js')) ?>"></script>
<script src="<?= $ppH($ppJs('imp/imp-print-export.js')) ?>"></script>
<script src="<?= $ppH($ppJs('imp/imp-handoff.js')) ?>"></script>
<?php if ($ppPlan !== null) : ?>
<script src="<?= $ppH($ppJs('imp/imp-plan-link.js')) ?>"></script>
<?php endif; ?>
<?php if ($ppPress !== '') : /* the Press Kit is shipped and open here: its Publish to Downloads sheet */ ?>
<script src="<?= $ppH($ppJs('imp/imp-press-publish.js')) ?>"></script>
<?php endif; ?>
<script src="<?= $ppH($ppJs('imp/imp-phone.js')) ?>"></script>
<script src="<?= $ppH($ppJs('imp/imp-print-studio.js')) ?>"></script>
