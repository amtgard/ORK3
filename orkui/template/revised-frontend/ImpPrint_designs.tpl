<?php
/**
 * Print Studio Designs (Controller_ImpPrint::designs, page 'designs'): the
 * working scope's saved flyers, posters and signs (spec §5.5 PS-30;
 * print-design §8.2, §8.9).
 *
 * A DataTable #impp-designs (rows rendered here from $Designs; the shared
 * .imp-dt class stacks each row into a card under 600px): Name (with a
 * thumbnail <canvas> the script draws from the design's doc: nothing is
 * stored as an image), Made for (the linked event, else the job), Size,
 * Changed (human date, data-order the stored timestamp), By, Scans (visits to
 * its printed codes; empty until it has a counted one), and Actions:
 * Open, Duplicate, Rename / Delete only where the row's Can allows them, and
 * for officers (Can.Template) "Publish as a template" / "Stop sharing as a
 * template" (ImpPrintAjax/template; the Template badge follows).
 *
 * Below the table, "Templates from {name}": the templates the groups above
 * share with this one ($Templates where Own is false, grouped by FromName),
 * each with "Open a copy" (ImpPrint/index/{scope}&template={id}). Opening one
 * never changes the original.
 *
 * Rename, Delete and Duplicate open an inline row under their row, filled by
 * imp-print-designs.js from the <template>s at the foot of the page:
 *   Rename     a name field with Save / Cancel;
 *   Delete     "Delete “{name}”? It leaves the Designs list for everyone." [Delete] [Keep];
 *   Duplicate  the copy is made at once; when the event the design was made for
 *              has a next occurrence, "[x] Use the next occurrence of this event
 *              ({date})" (ticked) with Open the copy / Stay here; otherwise the
 *              copy opens straight away.
 *
 * Data: the shell data of ImpPage::impGate() and $Designs (ImpDesign::listFor:
 * DesignId, Name, Job, Product, Layout, EventId, EventName, IsTemplate,
 * UpdatedAt, UpdatedBy, Rev, Doc, Can {Rename, Delete, Template}) and
 * $Templates (ImpDesign::templatesFor without the docs).
 *
 * window.ImpConfig = {uir, csrf, scope, scopeName, role, designs: $Designs,
 * makeUrl, fontsUrl, phoenix}; script-safe (JSON_HEX_TAG, invalid UTF-8
 * substituted). Thumbnails take the wordmark from window.ImpBrand's scope,
 * else scopeName.
 */
include __DIR__ . '/Imp_header.tpl';

$pdH = static fn ($s): string => htmlspecialchars(is_scalar($s) ? (string) $s : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
// Cache-busted asset URLs; a file not on disk still gets its tag (v=0).
$pdJs = static function (string $rel): string {
    $file = DIR_TEMPLATE . 'revised-frontend/script/' . $rel;
    return HTTP_TEMPLATE . 'revised-frontend/script/' . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$pdCss = static function (string $rel): string {
    $file = DIR_TEMPLATE . $rel;
    return HTTP_TEMPLATE . $rel . '?v=' . (is_file($file) ? filemtime($file) : 0);
};
$pdFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

$pdScope = is_array($ImpScope ?? null) ? $ImpScope : ['token' => 'a', 'name' => 'Amtgard', 'kingdom_id' => 0, 'park_id' => 0];
$pdToken = (string) ($pdScope['token'] ?? 'a');
$pdRole = (string) ($ImpRole ?? 'member') === 'manager' ? 'manager' : 'member';
$pdDesigns = is_array($Designs ?? null) ? array_values(array_filter($Designs, 'is_array')) : [];
$pdMake = UIR . 'ImpPrint/index/' . $pdToken;
$pdTemplates = is_array($Templates ?? null) ? array_values(array_filter($Templates, 'is_array')) : [];
// The templates from above, grouped by the group that shares them, nearest first.
$pdAbove = [];
foreach ($pdTemplates as $pdT) {
    if (!empty($pdT['Own'])) {
        continue;
    }
    $pdAbove[(string) ($pdT['FromToken'] ?? '')]['name'] = (string) ($pdT['FromName'] ?? '');
    $pdAbove[(string) ($pdT['FromToken'] ?? '')]['rows'][] = $pdT;
}
$pdPhoenix = defined('HTTP_ASSETS') ? (string) parse_url(HTTP_ASSETS . 'images/clippy_large.png', PHP_URL_PATH) : '';

// The words ImpPrintCore uses for jobs and products (JOBS[].label, PRODUCTS[].label).
$pdJobs = [
    'recruit' => 'Recruit for my park', 'event_poster' => 'Event poster', 'event_handbill' => 'Event handbill',
    'table_sign' => 'Demo table sign', 'site_sign' => 'Site sign', 'custom' => 'Flyer or poster',
];
$pdProducts = [
    'letter' => 'Letter flyer', 'a4' => 'A4 flyer', 'tabloid' => 'Tabloid poster', 'a3' => 'A3 poster',
    'half_letter' => 'Half-sheet handbill', 'quarter_letter' => 'Quarter-sheet handbill', 'a5' => 'A5 handbill',
    'a6' => 'A6 handbill', 'card_us' => 'Pocket card (3.5 x 2 in)', 'card_iso' => 'Pocket card (85 x 55 mm)',
];
/** 'Nov 30, 2026' from a stored timestamp; '' when it doesn't parse. */
$pdDate = static function (string $ts): string {
    $t = $ts !== '' ? strtotime($ts) : false;
    return $t === false ? '' : date('M j, Y', $t);
};

$pdConfig = [
    'uir' => UIR,
    'csrf' => (string) ($ImpCsrf ?? ''),
    'scope' => $pdToken,
    'scopeName' => (string) ($pdScope['name'] ?? ''),
    'role' => $pdRole,
    'designs' => $pdDesigns,
    'makeUrl' => $pdMake,
    'fontsUrl' => HTTP_TEMPLATE . 'revised-frontend/style/fonts/',
    'phoenix' => $pdPhoenix,
];
?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= $pdH($pdCss('revised-frontend/style/imp-print.css')) ?>">

    <div class="impp-designs" id="imppd-root">
        <div class="imp-msg imp-msg-ok" id="imppd-status" role="status" hidden></div>
        <div class="imp-msg imp-msg-error" id="imppd-error" role="alert" hidden></div>

        <section class="imp-section" aria-labelledby="imppd-title">
            <div class="imp-section-head impp-designs-head">
                <div>
                    <h2 id="imppd-title">Designs <span class="imp-count-pill" id="imppd-n"><?= count($pdDesigns) ?></span></h2>
                    <p>Flyers, posters and signs saved for <?= $pdH($pdScope['name'] ?? '') ?>. Anyone here can open one or make a copy; the person who made it and the officers can rename or delete it.</p>
                </div>
                <a class="imp-btn imp-btn-primary" href="<?= $pdH($pdMake) ?>" data-imp-guard><i class="fas fa-plus" aria-hidden="true"></i><span>Make a flyer</span></a>
            </div>

            <?php if ($pdDesigns === []) : ?>
                <div class="imp-empty impp-designs-empty">
                    <i class="fas fa-folder-open" aria-hidden="true"></i>
                    <p>No designs yet. Make your first flyer, and save it to find it here next time.</p>
                    <a class="imp-btn imp-btn-primary" href="<?= $pdH($pdMake) ?>" data-imp-guard><i class="fas fa-print" aria-hidden="true"></i><span>Make a flyer</span></a>
                </div>
            <?php else : ?>
                <div class="rp-table-area imp-table-area">
                    <table class="imp-dt impp-dt" id="impp-designs">
                        <thead>
                            <tr>
                                <th class="imp-col-name">Name</th>
                                <th class="impp-col-for">Made for</th>
                                <th class="impp-col-size">Size</th>
                                <th class="impp-col-when">Changed</th>
                                <th class="impp-col-by">By</th>
                                <th class="impp-col-scans">QR code scans</th>
                                <th class="imp-col-actions"><span class="rp-sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($pdDesigns as $pdRow) :
                            $pdId = (int) ($pdRow['DesignId'] ?? 0);
                            $pdName = (string) ($pdRow['Name'] ?? '');
                            $pdJob = (string) ($pdRow['Job'] ?? '');
                            $pdEvent = (string) ($pdRow['EventName'] ?? '');
                            $pdFor = $pdEvent !== '' ? $pdEvent : ($pdJobs[$pdJob] ?? '');
                            $pdProduct = (string) ($pdRow['Product'] ?? '');
                            $pdSize = $pdProducts[$pdProduct] ?? $pdProduct;
                            $pdWhen = (string) ($pdRow['UpdatedAt'] ?? '');
                            $pdCan = is_array($pdRow['Can'] ?? null) ? $pdRow['Can'] : [];
                            ?>
                            <tr data-id="<?= $pdId ?>">
                                <td class="imp-col-name" data-label="Name" data-order="<?= $pdH($pdName) ?>">
                                    <div class="impp-dname">
                                        <canvas class="impp-dthumb" data-id="<?= $pdId ?>" width="56" height="72" aria-hidden="true"></canvas>
                                        <span class="impp-dname-main">
                                            <a class="impp-dname-text" href="<?= $pdH($pdMake . '&design=' . $pdId) ?>" data-imp-guard><?= $pdH($pdName) ?></a>
                                            <?php if (!empty($pdRow['IsTemplate'])) : ?>
                                                <span class="imp-badge imp-badge-wait impp-dtemplate" data-tip="Parks and groups below this one can start from a copy"><i class="fas fa-layer-group" aria-hidden="true"></i>Template</span>
                                            <?php endif; ?>
                                        </span>
                                    </div>
                                </td>
                                <td class="impp-col-for" data-label="Made for"><?= $pdH($pdFor) ?></td>
                                <td class="impp-col-size" data-label="Size"><?= $pdH($pdSize) ?></td>
                                <td class="impp-col-when" data-label="Changed" data-order="<?= $pdH($pdWhen) ?>"><?= $pdH($pdDate($pdWhen)) ?></td>
                                <td class="impp-col-by" data-label="By"><?= $pdH($pdRow['UpdatedBy'] ?? '') ?></td>
                                <?php $pdScans = $pdRow['Scans'] ?? null; ?>
                                <td class="impp-col-scans" data-label="QR code scans" data-order="<?= $pdScans === null ? -1 : (int) $pdScans ?>"><?= $pdScans === null ? '<span class="rp-sr-only">Not counted</span>' : (int) $pdScans ?></td>
                                <td class="imp-col-actions">
                                    <div class="imp-row-actions impp-dactions">
                                        <a class="imp-btn imp-btn-secondary" data-act="open" href="<?= $pdH($pdMake . '&design=' . $pdId) ?>" data-imp-guard data-tip="Open it to change or download"><i class="fas fa-pen-to-square" aria-hidden="true"></i><span>Open</span></a>
                                        <button type="button" class="imp-btn imp-btn-secondary" data-act="duplicate" aria-expanded="false" data-tip="Save a copy here and open it: reuse last year’s flyer"><i class="fas fa-clone" aria-hidden="true"></i><span>Duplicate</span></button>
                                        <?php if (!empty($pdCan['Rename'])) : ?>
                                            <button type="button" class="imp-btn imp-btn-secondary imp-btn-icon-desk" data-act="rename" aria-expanded="false" data-tip="Change the name"><i class="fas fa-pen" aria-hidden="true"></i><span class="imp-btn-label">Rename</span></button>
                                        <?php endif; ?>
                                        <?php if (!empty($pdCan['Template'])) : $pdIsT = !empty($pdRow['IsTemplate']); ?>
                                            <button type="button" class="imp-btn imp-btn-secondary" data-act="template" aria-pressed="<?= $pdIsT ? 'true' : 'false' ?>" data-tip="<?= $pdIsT ? 'Groups below this one stop seeing it. Copies they made stay theirs.' : 'Groups below this one can start from a copy. Only officers here can change it.' ?>"><i class="fas fa-layer-group" aria-hidden="true"></i><span><?= $pdIsT ? 'Stop sharing as a template' : 'Share as a template' ?></span></button>
                                        <?php endif; ?>
                                        <?php if (!empty($pdCan['Delete'])) : ?>
                                            <button type="button" class="imp-btn imp-btn-danger-quiet imp-btn-icon-desk" data-act="delete" aria-expanded="false" data-tip="Remove it from this list"><i class="fas fa-trash-can" aria-hidden="true"></i><span class="imp-btn-label">Delete</span></button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php foreach ($pdAbove as $pdFromToken => $pdGroup) : ?>
            <section class="imp-section impp-above" aria-labelledby="imppd-above-<?= $pdH($pdFromToken) ?>">
                <div class="imp-section-head">
                    <div>
                        <h2 id="imppd-above-<?= $pdH($pdFromToken) ?>">Templates from <?= $pdH($pdGroup['name']) ?></h2>
                        <p>Shared by <?= $pdH($pdGroup['name']) ?> for groups like yours. Open a copy to make it your own; the original stays as it is.</p>
                    </div>
                </div>
                <ul class="impp-tpl-list impp-above-list">
                    <?php foreach ($pdGroup['rows'] as $pdT) :
                        $pdTid = (int) ($pdT['DesignId'] ?? 0);
                        $pdTsize = $pdProducts[(string) ($pdT['Product'] ?? '')] ?? '';
                        $pdTjob = $pdJobs[(string) ($pdT['Job'] ?? '')] ?? '';
                        ?>
                        <li class="impp-tpl">
                            <span class="impp-tpl-main">
                                <i class="fas fa-layer-group impp-tpl-icon" aria-hidden="true"></i>
                                <span class="impp-tpl-name"><?= $pdH($pdT['Name'] ?? '') ?></span>
                                <span class="impp-tpl-from"><?= $pdH(trim($pdTjob . ($pdTsize !== '' ? ' · ' . $pdTsize : ''), ' ·')) ?></span>
                            </span>
                            <a class="imp-btn imp-btn-secondary imp-btn-sm impp-tpl-open" href="<?= $pdH($pdMake . '&template=' . $pdTid) ?>" data-imp-guard><i class="fas fa-clone" aria-hidden="true"></i><span>Open a copy</span></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endforeach; ?>

        <?php /* The inline rows the script fills ({name}, {date}); never shown as they are. */ ?>
        <template id="imppd-rename-tpl">
            <form class="imp-inline-form imp-child-form impp-dform" data-form="rename" novalidate>
                <div class="impp-drename">
                    <label class="impp-dlabel" for="imppd-rename-input">New name</label>
                    <input type="text" class="imp-input" id="imppd-rename-input" maxlength="120" autocomplete="off" required>
                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                    <div class="imp-form-actions">
                        <button type="submit" class="imp-btn imp-btn-save">Save name</button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button>
                    </div>
                </div>
            </form>
        </template>
        <template id="imppd-del-tpl">
            <form class="imp-inline-form imp-child-form impp-dform" data-form="delete">
                <div class="imp-confirm">
                    <p data-fill="question">Delete “{name}”? It leaves the Designs list for everyone.</p>
                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                    <div class="imp-form-actions">
                        <button type="submit" class="imp-btn imp-btn-danger">Delete</button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Keep</button>
                    </div>
                </div>
            </form>
        </template>
        <template id="imppd-dup-tpl">
            <form class="imp-inline-form imp-child-form impp-dform" data-form="duplicate">
                <div class="imp-confirm imp-confirm-info">
                    <p data-fill="saved">Your copy “{name}” is saved.</p>
                    <label class="imp-check impp-dnext">
                        <input type="checkbox" data-fill="next" checked>
                        <span data-fill="next-text">Use the next occurrence of this event ({date})</span>
                    </label>
                    <div class="imp-msg imp-msg-error" role="alert" hidden></div>
                    <div class="imp-form-actions">
                        <button type="submit" class="imp-btn imp-btn-primary">Open the copy</button>
                        <button type="button" class="imp-btn imp-btn-secondary" data-act="stay">Stay here</button>
                    </div>
                </div>
            </form>
        </template>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= (json_encode($pdConfig, $pdFlags) ?: 'null') ?>;</script>
<script src="<?= $pdH($pdJs('revised.js')) ?>"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="<?= $pdH($pdJs('imp/imp-core.js')) ?>"></script>
<script src="<?= $pdH($pdJs('imp/imp-api.js')) ?>"></script>
<?php if (!is_array($ImpBrand ?? null)) : /* no brand object: the header's partial printed nothing, so load ImpBrandCore here */ ?>
<script src="<?= $pdH($pdJs('imp/imp-brand-core.js')) ?>"></script>
<?php endif; ?>
<script src="<?= $pdH($pdJs('imp/imp-print-core.js')) ?>"></script>
<script src="<?= $pdH($pdJs('imp/imp-post-art.js')) ?>"></script>
<script src="<?= $pdH($pdJs('imp/imp-print-paint.js')) ?>"></script>
<script src="<?= $pdH($pdJs('imp/imp-print-designs.js')) ?>"></script>
