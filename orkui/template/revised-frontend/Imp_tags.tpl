<?php
/**
 * IMP tag vocabulary (Controller_Imp::tags, ORK admins): every tag with its
 * use count, inline rename, and bulk Delete / Merge into... with an in-page
 * confirmation that states how many photos the change touches.
 *
 * imp-admin.js draws the DataTable from window.ImpConfig and reloads it from
 * ImpAjax/taglist after every change.
 */
include __DIR__ . '/Imp_header.tpl';

$impJs = static fn (string $rel): string => HTTP_TEMPLATE . 'revised-frontend/script/' . $rel
    . '?v=' . filemtime(DIR_TEMPLATE . 'revised-frontend/script/' . $rel);

$tTags = is_array($Tags ?? null) ? array_values($Tags) : [];

$impConfig = [
    'page'  => 'tags',
    'uir'   => UIR,
    'csrf'  => (string) ($ImpCsrf ?? ''),
    'scope' => 'a',
    'tags'  => $tTags,
];
?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">

    <div class="imp-admin imp-admin-narrow">
        <div class="imp-msg imp-msg-ok" id="imp-t-status" role="status" hidden></div>
        <div class="imp-msg imp-msg-error" id="imp-t-error" role="alert" hidden></div>

        <section class="imp-section" aria-labelledby="imp-tags-title">
            <div class="imp-section-head">
                <h2 id="imp-tags-title">Tags <span class="imp-count-pill" id="imp-tags-n"><?= count($tTags) ?></span></h2>
                <p>Every library shares one set of tags. A rename, merge or delete changes the tag on every photo that carries it, in every kingdom.</p>
            </div>

            <div class="rp-table-area imp-table-area">
                <div class="imp-bulk-dock">
                    <div class="imp-bulkbar" id="imp-bulkbar">
                        <label class="imp-check">
                            <input type="checkbox" id="imp-t-unused">
                            <span>Unused only</span>
                        </label>
                        <label class="imp-check">
                            <input type="checkbox" id="imp-t-all">
                            <span>Select all shown</span>
                        </label>
                        <span class="imp-bulk-n" id="imp-t-n" aria-live="polite">None selected</span>
                        <span class="imp-bulk-actions">
                            <button type="button" class="imp-btn imp-btn-secondary" id="imp-t-merge" aria-expanded="false" aria-controls="imp-t-panel" disabled>
                                <i class="fas fa-code-merge" aria-hidden="true"></i>Merge selected into&hellip;
                            </button>
                            <button type="button" class="imp-btn imp-btn-danger-quiet" id="imp-t-delete" aria-expanded="false" aria-controls="imp-t-panel" disabled>
                                <i class="fas fa-trash-can" aria-hidden="true"></i>Delete selected
                            </button>
                        </span>
                    </div>
                    <div class="imp-bulk-panel" id="imp-t-panel" hidden></div>
                </div>

                <table class="imp-dt" id="imp-tags" style="width:100%">
                    <thead>
                        <tr>
                            <th class="imp-col-pick"><span class="rp-sr-only">Select</span></th>
                            <th class="imp-col-name">Tag</th>
                            <th class="imp-col-uses">Photos</th>
                            <th class="imp-col-when">Created</th>
                            <th class="imp-col-actions"><span class="rp-sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </section>
    </div>
</div><?php /* .imp-root, opened in Imp_header.tpl */ ?>

<script>window.ImpConfig = <?= json_encode($impConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<script src="<?= $impJs('revised.js') ?>"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="<?= $impJs('imp/imp-core.js') ?>"></script>
<script src="<?= $impJs('imp/imp-api.js') ?>"></script>
<script src="<?= $impJs('imp/imp-tags.js') ?>"></script>
<script src="<?= $impJs('imp/imp-admin.js') ?>"></script>
