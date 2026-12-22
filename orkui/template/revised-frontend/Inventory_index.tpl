<?php
/* -----------------------------------------------------------------
   Inventory — officer-only per-org durable-goods register (Kingdom/Park).
   Plain-PHP template (extract()+include). Page CSS/JS inlined, `inv-`
   prefixed; the shared working-record layer (.rp-wr, rp-toolpage.js) supplies
   tabs, menus, drawer, modals and formatters. Dark mode via --ork-* / --rp-*.
   Variables (from controller.Inventory::render):
     $owner_type, $owner_id, $categories, $removal_reasons, $conditions,
     $org_name, $kingdom_id, $summary|null, $items|null, $register_rows
     (null = the server could not load it; the page retries and says so)
   ----------------------------------------------------------------- */
$uir      = UIR;
$ajaxBase = $uir . 'InventoryAjax/handle/' . $owner_type . '/' . $owner_id . '/';
// Condition vocabulary is owned by the domain (Inventory::$CONDITIONS, passed in
// as $conditions); label them here rather than keeping a second hardcoded list.
$condLabels = [];
foreach ((array)($conditions ?? []) as $c) {
    $condLabels[$c] = ucwords(str_replace('_', ' ', (string)$c));
}

// Defensive defaults (controller supplies these, but render must never fatal).
$summary = is_array($summary ?? null) ? $summary : null;
$items   = is_array($items ?? null) ? $items : null;
$categories      = (array)($categories ?? []);
$removal_reasons = (array)($removal_reasons ?? []);
// Treasury vocab for "record this sale as income" on Remove (sold).
$treasury_income_categories = (array)($treasury_income_categories ?? []);
if (!$treasury_income_categories) { $treasury_income_categories = ['income_other' => 'Other Income']; }
$treasury_methods = (array)($treasury_methods ?? []);

// Header scope chip — links back to the org this register belongs to.
$isPark          = ($owner_type === 'park');
$ownerLabel      = $isPark ? 'Park' : 'Kingdom';
$ownerLabelLower = $isPark ? 'park' : 'kingdom';
$scopeIcon       = $isPark ? 'fa-tree' : 'fa-chess-rook';
$scopeLink       = $uir . ($isPark ? 'Park/profile/' : 'Kingdom/profile/') . (int)$owner_id;
// Sibling officer tool for the same org — Treasury and Inventory are a pair.
$siblingLink     = $uir . 'Treasury/' . $owner_type . '/' . (int)$owner_id;
$org_name        = (string)($org_name ?? '');
$jsonFlags       = JSON_HEX_TAG | JSON_HEX_AMP;
$styleV  = filemtime(__DIR__ . '/../default/style/reports.css');
$tipV    = filemtime(__DIR__ . '/../default/script/rp-tooltip.js');
$toolV   = filemtime(__DIR__ . '/../default/script/rp-toolpage.js');
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= $styleV ?>">
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/rp-tooltip.js?v=<?= $tipV ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/rp-toolpage.js?v=<?= $toolV ?>"></script>
<style>
/* =====================================================
   Inventory — .inv-* additions on top of the shared working-record
   layer (.rp-wr, reports.css): grouping, count mode, the hand-over
   popover, the player/location dropdown and toasts.
   ===================================================== */
.inv-root { width: 100%; margin: 0; padding: 16px 16px 48px; box-sizing: border-box; color: var(--ork-text); }
.inv-root [hidden], .inv-pop[hidden], .inv-pop [hidden], .rp-modal [hidden] { display: none !important; }
.inv-pop :is(button, a):focus-visible, .inv-toast :is(button, a):focus-visible { outline: 2px solid var(--rp-wr-ring); outline-offset: 2px; }

/* Register bar: status toggle, grouping, count */
.inv-reg-bar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 10px; }
:is(.inv-reg-bar, #inv-slot-group) .rp-btn { display: inline-flex; justify-content: center; align-items: center; gap: 6px; min-height: 36px; box-sizing: border-box; }
#inv-group[aria-pressed="true"] { background: var(--rp-wr-selected); border-color: var(--rp-primary); }
.inv-reg-end { margin-left: auto; }
.inv-seg-count { font-weight: 400; }
/* Phones: status, grouping and sort live in the filter panel (placeControls moves the first two). */
.inv-only-m { display: none; }
.inv-slot-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--rp-text-muted); }

.inv-banner {
    display: flex; flex-wrap: wrap; gap: 4px 10px; align-items: baseline; margin-bottom: 10px; padding: 8px 12px;
    font-size: 0.84rem; border-radius: 6px; color: var(--ork-text);
    background: var(--ork-bg-secondary); border: 1px solid var(--ork-border);
}
.inv-link { background: none; border: 0; padding: 0; font: inherit; color: var(--ork-link); cursor: pointer; text-align: left; overflow-wrap: anywhere; }
.inv-link:hover { text-decoration: underline; }

/* Load failure: never dressed up as an empty register */
.inv-error { padding: 28px 16px; text-align: center; background: var(--ork-card-bg); border: 1px solid var(--rp-danger); border-radius: 8px; }
.inv-error p { margin: 0 0 12px; }
.inv-empty { padding: 28px 16px; text-align: center; color: var(--rp-wr-muted); }
.inv-empty p { margin: 0 0 12px; }

/* Table bits */
.inv-badge-repair { background: var(--ork-badge-orange-bg); color: var(--ork-badge-orange-text); }
.inv-badge-repair, .inv-badge-reason { white-space: nowrap; }
.inv-badge-reason { background: var(--ork-badge-gray-bg); color: var(--ork-badge-gray-text); }
.inv-name { font-weight: 600; overflow-wrap: anywhere; }
.inv-holder-profile { display: inline-flex; align-items: center; justify-content: center; margin-left: 6px; font-size: 0.75rem; }
.inv-dt-foot { display: flex; flex-wrap: wrap; gap: 6px 14px; align-items: center; justify-content: space-between; }
.inv-dt-foot .dataTables_length { margin-bottom: 0 !important; }
.inv-dt-foot.inv-one-page .dataTables_paginate { display: none; }
.inv-all-rows .dataTables_length { display: none; }

/* Group rows (by location, by person) */
.rp-wr .rp-table-area table.dataTable.rp-record-table tbody tr.inv-group > td { background: var(--ork-bg-secondary); vertical-align: middle; padding: 6px 12px; }
.inv-group-in { display: flex; flex-wrap: wrap; gap: 2px 12px; align-items: center; }
.inv-group-btn { display: inline-flex; gap: 8px; align-items: center; background: none; border: 0; padding: 4px 0; font: inherit; font-weight: 700; color: var(--ork-text); cursor: pointer; text-align: left; overflow-wrap: anywhere; }
.inv-group-btn i { font-size: 0.7rem; color: var(--rp-wr-muted); transition: transform .15s; }
.inv-group-btn[aria-expanded="false"] i { transform: rotate(-90deg); }
.inv-group-sum { font-size: 0.82rem; color: var(--rp-wr-muted); font-variant-numeric: tabular-nums; }

/* Count mode */
.inv-tally { display: inline-flex; gap: 6px; }
.inv-tally button {
    min-height: 32px; padding: 0 12px; border-radius: 6px; font: inherit; font-size: 0.82rem; font-weight: 600; cursor: pointer; white-space: nowrap;
    background: var(--ork-card-bg); color: var(--ork-text); border: 1px solid var(--ork-border-dark);
}
.inv-tally button:hover { background: var(--ork-bg-tertiary); }
.inv-tally button[data-count="here"][aria-pressed="true"] { background: #276749; border-color: #276749; color: #fff; }
.inv-tally button[data-count="missing"][aria-pressed="true"] { background: #9c4221; border-color: #9c4221; color: #fff; }
.inv-count-bar {
    position: sticky; bottom: 0; z-index: 20; display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; margin-top: 10px; padding: 10px 14px;
    background: var(--ork-card-bg); border: 1px solid var(--ork-border); border-radius: 8px; box-shadow: 0 -4px 16px rgba(15, 23, 42, .12);
}
.inv-count-text { flex: 1 1 auto; font-weight: 600; font-variant-numeric: tabular-nums; }

/* Summary tab */
.inv-summary-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 380px), 1fr)); gap: 16px; align-items: start; }
.inv-chart { height: 260px; }
.inv-summary-grid tfoot td { padding: 9px 12px; font-weight: 700; color: var(--ork-text); border-top: 1px solid var(--ork-border-dark); }

/* Modals */
#inv-item-overlay .rp-modal { max-width: 560px; }
#inv-remove-overlay .rp-modal { max-width: 520px; }
.rp-modal.inv-modal-wide { max-width: 720px; }
.rp-field-row > .rp-field.inv-field-grow { flex: 2 1 0; }
.inv-label-opt { font-weight: 400; text-transform: none; letter-spacing: 0; color: var(--rp-wr-muted); }
.inv-modal-intro { margin: 0 0 14px; color: var(--rp-wr-muted); font-size: 0.85rem; }
.inv-hint { font-size: 0.78rem; color: var(--rp-wr-muted); margin-top: 5px; }
.inv-dupe { color: var(--rp-wr-warn); }
.inv-seg, .inv-cond { flex-wrap: wrap; }
.inv-heldby-chip { margin-top: 6px; }
.inv-check { display: flex; gap: 8px; align-items: flex-start; font-size: 0.86rem; color: var(--ork-text); cursor: pointer; }
.inv-check input { margin-top: 3px; }
.inv-treasury-box { padding: 10px 12px 1px; margin-bottom: 13px; border: 1px solid var(--ork-border); border-radius: 8px; background: var(--ork-bg-secondary); }
.inv-treasury-box .rp-field-row { margin-top: 10px; }

/* Player / location dropdown. revised.css (home of the kn-ac-* rules) isn't loaded here. */
.inv-ac.kn-ac-results {
    position: fixed; z-index: 10001; margin: 0; max-height: 220px; overflow-y: auto; display: none; box-sizing: border-box;
    background: var(--ork-card-bg); border: 1px solid var(--ork-input-border); border-radius: 6px; box-shadow: 0 6px 18px rgba(0,0,0,.28);
}
.inv-ac.kn-ac-open { display: block; }
.inv-ac .kn-ac-item { padding: 9px 11px; font-size: 0.86rem; cursor: pointer; color: var(--ork-text); border-bottom: 1px solid var(--ork-border); }
.inv-ac .kn-ac-item:last-child { border-bottom: 0; }
.inv-ac .kn-ac-item:hover, .inv-ac .kn-ac-item.kn-ac-focused { background: var(--rp-wr-selected); }
.inv-ac .kn-ac-item.inv-ac-empty { color: var(--rp-wr-muted); cursor: default; background: none; }
.inv-ac-meta { color: var(--rp-wr-muted); font-size: 0.76rem; }

/* Hand to… / Return popover: absolute, so it scrolls with its row */
.inv-pop {
    position: absolute; z-index: 9990; width: 340px; max-width: calc(100vw - 16px); box-sizing: border-box; padding: 14px 16px;
    background: var(--ork-card-bg); color: var(--ork-text); border: 1px solid var(--ork-border); border-radius: 10px;
    box-shadow: 0 8px 24px rgba(15, 23, 42, .22), 0 2px 6px rgba(15, 23, 42, .12);
}
.inv-pop-title { margin: 0 0 10px; font-size: 0.95rem; font-weight: 700; overflow-wrap: anywhere; }
.inv-pop-foot { display: flex; gap: 8px; justify-content: flex-end; }
.inv-pop .rp-field-err-form { text-align: left; margin: 0 0 12px; }

/* History + change log */
.inv-hist-change { font-size: 0.86rem; margin-top: 4px; overflow-wrap: anywhere; }
.inv-hist-field { font-weight: 600; }
.inv-hist-old { text-decoration: line-through; color: var(--rp-wr-muted); }
.inv-badge-act-create, .inv-badge-act-verify { background: var(--ork-badge-green-bg); color: var(--ork-badge-green-text); }
.inv-badge-act-edit, .inv-badge-act-restore { background: var(--ork-badge-blue-bg); color: var(--ork-badge-blue-text); }
.inv-badge-act-remove   { background: var(--ork-badge-orange-bg); color: var(--ork-badge-orange-text); }
.inv-badge-act-delete   { background: var(--ork-badge-red-bg);    color: var(--ork-badge-red-text); }
.inv-badge-act-undelete { background: var(--ork-badge-purple-bg); color: var(--ork-badge-purple-text); }
.inv-badge-act-split    { background: var(--ork-badge-gray-bg);   color: var(--ork-badge-gray-text); }
.inv-log-toolbar { display: flex; gap: 8px; align-items: center; margin-bottom: 10px; }
.inv-log-toolbar .rp-select { width: auto; }
.inv-log-toolbar .rp-label { margin: 0; }
.inv-log-row { display: block; width: 100%; padding: 9px 4px; text-align: left; font: inherit; cursor: pointer; background: none; border: 0; border-bottom: 1px solid var(--ork-border); color: var(--ork-text); }
.inv-log-row:hover { background: var(--ork-bg-secondary); }
.inv-log-row:focus-visible { outline-offset: -2px !important; }
.inv-log-item { font-weight: 600; font-size: 0.88rem; overflow-wrap: anywhere; }

/* Toasts: bottom-right stack, clear of the sticky bar */
/* Lift toasts clear of the count bar so they never cover Finish. */
:root:has(#inv-count-bar:not([hidden])) .inv-toasts { bottom: 80px; }
.inv-toasts {
    position: fixed; right: 16px; bottom: calc(16px + var(--rp-sticky-bar-h)); z-index: 10003;
    display: flex; flex-direction: column; gap: 8px; align-items: flex-end;
    max-width: min(420px, calc(100vw - 32px)); pointer-events: none;
}
.inv-toast {
    pointer-events: auto; display: flex; gap: 10px; align-items: flex-start; box-sizing: border-box; max-width: 100%;
    padding: 10px 10px 10px 14px; border-radius: 8px; font-size: 0.86rem;
    background: var(--ork-card-bg); color: var(--ork-text); border: 1px solid var(--ork-border-dark); box-shadow: 0 8px 24px rgba(0,0,0,.25);
}
.inv-toast > i { margin-top: 3px; color: var(--rp-wr-pos); }
.inv-toast.inv-toast-warn { border-color: var(--rp-wr-warn); }
.inv-toast.inv-toast-warn > i { color: var(--rp-wr-warn); }
.inv-toast-msg { flex: 1 1 auto; overflow-wrap: anywhere; }
.inv-toast-act { background: none; border: 0; padding: 0; margin-left: 10px; font: inherit; font-weight: 700; color: var(--ork-link); cursor: pointer; }
.inv-toast-act:hover { text-decoration: underline; }
.inv-toast-close { flex: 0 0 auto; background: none; border: 0; cursor: pointer; font-size: 1.1rem; line-height: 1; color: var(--rp-wr-muted); padding: 0 4px; }

@media (pointer: coarse), (max-width: 640px) {
    :is(.inv-reg-bar, #inv-slot-group) .rp-btn, .inv-seg button, .inv-cond button, .inv-tally button,
    .inv-group-btn, .inv-toast-act, .inv-link, .inv-pop .rp-btn, .inv-check, .inv-root .rp-form-input,
    .inv-root .rp-filter-reset, .inv-root .rp-form-check, .inv-root .dataTables_wrapper .dataTables_length select, :is(.rp-modal, .inv-pop) :is(.rp-input, .rp-select) { min-height: 44px; }
    .inv-holder-profile, .inv-toast-close { min-width: 44px; min-height: 44px; }
    .inv-root .rp-table-area .dataTables_wrapper .dataTables_paginate .paginate_button { min-width: 44px; min-height: 44px; box-sizing: border-box; line-height: 34px; }
    .inv-ac .kn-ac-item { padding: 13px 12px; }
}
@media (max-width: 640px) {
    .inv-root { padding: 8px 10px 48px; }
    .inv-root .rp-table-area { padding: 0; border: 0; background: transparent; box-shadow: none; }
    .inv-root .dataTables_wrapper { background: transparent !important; }
    .inv-only-m { display: flex; }
    .inv-seg { display: flex; width: 100%; flex-wrap: nowrap; box-sizing: border-box; }
    .inv-seg button { flex: 1 1 0; padding: 7px 6px; }
    /* All that stays above the list is Collapse all, and only while grouped. */
    .inv-reg-bar { display: none; margin-bottom: 4px; }
    .inv-reg-bar:has(#inv-group-all:not([hidden])) { display: flex; }
    .inv-count-bar, .inv-reg-bar .inv-hide-m { display: none !important; }
    /* 16px stops iOS zooming the page when a field takes focus. */
    :is(.inv-root, .rp-modal, .inv-pop) :is(.rp-input, .rp-select, .rp-textarea, .rp-form-input) { font-size: 16px; }
    .rp-modal-overlay .rp-field-row { flex-direction: column; gap: 0; }
    .rp-modal-overlay .rp-field-row > .rp-field { flex: 0 0 auto; }
    #inv-sticky-count .inv-count-text { align-self: center; font-size: 0.88rem; }
    #inv-sticky-count .rp-btn { flex: 0 0 auto; padding-left: 16px; padding-right: 16px; }
    .inv-toasts { left: 16px; right: 16px; max-width: none; align-items: stretch; }
    /* Pinned near the top so the on-screen keyboard can't cover it. */
    .inv-pop { position: fixed; z-index: 10000; top: 12px !important; left: 8px !important; right: 8px; width: auto; max-width: none; }
}
@media (max-width: 640px), (horizontal-viewport-segments: 2) {
    .rp-wr .rp-table-area table.dataTable.rp-record-table.rp-cards-m tbody tr.inv-group { padding: 0; border: 0; background: transparent; margin-bottom: 4px; }
    .rp-wr .rp-table-area table.dataTable.rp-record-table.rp-cards-m tbody tr.inv-group > td { display: block; text-align: left; padding: 4px 8px; border-radius: 6px; background: var(--ork-bg-secondary); }
    .rp-record-table.rp-cards-m tbody tr.inv-group > td::before { content: none !important; }
    .rp-wr .rp-table-area table.dataTable.rp-record-table.rp-cards-m tbody tr > td.inv-td-count { padding: 8px 0 4px; }
    .rp-record-table.rp-cards-m tbody td.inv-td-count::before { content: none !important; }
    .rp-record-table.rp-cards-m tbody tr:not(.inv-group):not([hidden]) { display: flex !important; flex-direction: column; }
    .rp-record-table.rp-cards-m tbody td.inv-td-count { order: 9; }
    .inv-td-count .inv-tally { display: flex; width: 100%; }
    .inv-td-count .inv-tally button { flex: 1 1 0; min-height: 44px; }
}
/* Cover screens: name, units and value fit; the share can wait for a wider window. */
@media (max-width: 400px) {
    #inv-cat-table tr > :nth-child(4) { display: none; }
    #inv-cat-table.rp-record-table :is(th, td) { padding-left: 4px !important; }
    #inv-cat-table.rp-record-table td { padding-right: 4px !important; }
    #inv-cat-table.rp-record-table th { padding-right: 20px !important; }
}
@media (max-height: 560px) {
    .inv-root { padding-top: 8px; }
    .inv-count-bar { padding: 4px 10px; }
    :root:has(#inv-count-bar:not([hidden])) .rp-status-strip { display: none; }   /* counting: the lines matter more */
    .inv-pop { max-height: calc(100vh - 16px); max-height: calc(100dvh - 16px); overflow-y: auto; padding-top: 10px; padding-bottom: 10px; }
}
/* Clear of the hinge: a place name heads both sides, toasts sit on the right, Summary splits. */
@media (horizontal-viewport-segments: 2) {
    .rp-record-table.rp-cards-m tbody tr.inv-group { grid-column: 1 / -1; }
    .inv-group-in, .inv-reg-bar, .inv-banner { max-width: calc(50% - var(--rp-hinge-gap) / 2); box-sizing: border-box; }
    .inv-toasts { left: auto; max-width: min(420px, calc(100vw - var(--rp-hinge-r) - 32px)); }
    .inv-summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); column-gap: var(--rp-hinge-gap); }
}
@media (prefers-reduced-motion: reduce) { .inv-group-btn i { transition: none; } }
</style>

<div class="rp-root rp-wr inv-root" id="inv-app">

    <!-- ── Header ─────────────────────────────────────── -->
    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fas fa-boxes rp-header-icon" aria-hidden="true"></i>
                <h1 class="rp-header-title">Inventory</h1>
            </div>
            <div class="rp-header-scope">
                <span class="rp-scope-chip-label"><?= $ownerLabel ?> register</span>
                <?php if ($org_name !== ''): ?>
                <a class="rp-scope-chip" href="<?= htmlspecialchars($scopeLink) ?>">
                    <i class="fas <?= $scopeIcon ?>" aria-hidden="true"></i>
                    <?= htmlspecialchars($org_name) ?>
                </a>
                <?php endif; ?>
            </div>
        </div>
        <div class="rp-header-actions rp-header-sibling">
            <a class="rp-btn-ghost" href="<?= htmlspecialchars($siblingLink) ?>"><i class="fas fa-coins" aria-hidden="true"></i> Go to Treasury <i class="fas fa-arrow-right rp-btn-arrow" aria-hidden="true"></i></a>
        </div>
    </div>

    <!-- ── Status strip ───────────────────────────────── -->
    <div class="rp-status-strip">
        <div class="rp-status-figures">
            <div class="rp-status-fig"><span class="rp-status-label">Active items</span><span class="rp-status-value" id="inv-s-active">&mdash;</span></div>
            <button type="button" class="rp-status-chip" id="inv-chip-repair" aria-pressed="false">
                <span class="rp-status-label">Needs repair</span><span class="rp-status-value" id="inv-s-repair">&mdash;</span></button>
            <button type="button" class="rp-status-chip" id="inv-chip-stale" aria-pressed="false">
                <span class="rp-status-label">Not verified in 12 months</span><span class="rp-status-value" id="inv-s-stale">&mdash;</span></button>
            <div class="rp-status-fig"><span class="rp-status-label">Total value</span><span class="rp-status-value" id="inv-s-value">&mdash;</span></div>
        </div>
        <p class="rp-status-note rp-status-note-key" id="inv-s-note"></p>
    </div>

    <!-- ── Tabs ───────────────────────────────────────── -->
    <div class="rp-tabs" id="inv-tabs">
        <div class="rp-tablist" role="tablist" aria-label="Inventory views">
            <button type="button" class="rp-tab" role="tab" id="inv-tab-register" aria-controls="inv-panel-register" aria-selected="true">Register</button>
            <button type="button" class="rp-tab" role="tab" id="inv-tab-out" aria-controls="inv-panel-out" aria-selected="false">Out with people <span class="rp-tab-count" id="inv-out-count"></span></button>
            <button type="button" class="rp-tab" role="tab" id="inv-tab-summary" aria-controls="inv-panel-summary" aria-selected="false">Summary</button>
        </div>
        <div class="rp-tabs-aside rp-hide-with-sticky">
            <button type="button" class="rp-btn" data-inv-more aria-haspopup="menu" aria-expanded="false">More <i class="fas fa-chevron-down" aria-hidden="true"></i></button>
            <button type="button" class="rp-btn rp-btn-primary" id="inv-add" data-inv-add><i class="fas fa-plus" aria-hidden="true"></i> Add item</button>
        </div>
    </div>

    <!-- ── Toolbar: one set of filters for every tab, the export, the count sheet and counting ── -->
    <div class="rp-toolbar">
        <div class="rp-toolbar-search">
            <i class="fas fa-search rp-toolbar-search-icon" aria-hidden="true"></i>
            <input type="search" class="rp-input" id="inv-f-q" placeholder="Name, location, holder, notes&hellip;" aria-label="Search inventory" autocomplete="off">
        </div>
        <button type="button" class="rp-btn rp-filter-toggle" id="inv-filter-btn" data-rp-filter-toggle aria-controls="inv-filters" aria-expanded="false">
            <i class="fas fa-sliders-h" aria-hidden="true"></i> Filters <span class="rp-filter-count" aria-hidden="true" hidden></span><span class="rp-filter-count-sr rp-sr-only"></span>
            <i class="fas fa-chevron-down rp-filter-chevron" aria-hidden="true"></i>
        </button>
        <div class="rp-toolbar-chips" id="inv-chips"></div>
    </div>
    <div class="rp-filter-panel" id="inv-filters" hidden>
        <div class="rp-filter-panel-grid">
            <div class="rp-form-group inv-only-m" id="inv-slot-status"><span class="inv-slot-label">Status</span></div>
            <div class="rp-form-group">
                <label for="inv-f-cat">Category</label>
                <select id="inv-f-cat" class="rp-form-input">
                    <option value="">All categories</option>
                    <?php foreach ($categories as $k => $lbl): ?>
                    <option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="rp-form-group">
                <label for="inv-f-cond">Condition</label>
                <select id="inv-f-cond" class="rp-form-input">
                    <option value="">Any condition</option>
                    <?php foreach ($condLabels as $k => $lbl): ?>
                    <option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="rp-form-group">
                <label for="inv-f-loc">Location</label>
                <select id="inv-f-loc" class="rp-form-input"><option value="">Any location</option></select>
            </div>
            <div class="rp-form-group">
                <label class="rp-form-check" for="inv-f-stale"><input type="checkbox" id="inv-f-stale"> Not verified in 12 months</label>
            </div>
            <div class="rp-form-group rp-sort-slot" id="inv-slot-sort">
                <label for="inv-sort-m">Sort by</label>
                <select class="rp-form-input" id="inv-sort-m">
                    <option value="1:asc">Name</option>
                    <option value="4:asc">Location</option>
                    <option value="5:asc">Held by</option>
                    <option value="3:desc">Worst condition first</option>
                    <option value="6:asc">Longest since verified</option>
                    <option value="2:desc">Most units first</option>
                </select>
            </div>
            <div class="rp-form-group inv-only-m" id="inv-slot-group"></div>
        </div>
        <div class="rp-filter-panel-foot"><button type="button" class="rp-filter-reset" data-inv-clear>Clear search and filters</button></div>
    </div>

    <!-- ── Load failure (replaces the lists; never shown as "no items") ── -->
    <div class="inv-error" id="inv-error" role="alert" hidden>
        <p id="inv-error-text"></p>
        <button type="button" class="rp-btn" id="inv-retry"><i class="fas fa-redo" aria-hidden="true"></i> Try again</button>
    </div>

    <!-- ── Register ───────────────────────────────────── -->
    <section class="rp-tabpanel" id="inv-panel-register">
        <div class="inv-data">
            <div class="inv-reg-bar" id="inv-reg-bar">
                <div class="rp-seg inv-seg" id="inv-status-seg" role="group" aria-label="Item status">
                    <button type="button" data-status="active" class="rp-seg-on" aria-pressed="true">Active <span class="inv-seg-count" data-n="Active"></span></button>
                    <button type="button" data-status="removed" aria-pressed="false">Removed <span class="inv-seg-count" data-n="Removed"></span></button>
                    <button type="button" data-status="deleted" aria-pressed="false">Deleted <span class="inv-seg-count" data-n="Deleted"></span></button>
                </div>
                <button type="button" class="rp-btn" id="inv-group" aria-pressed="false"><i class="fas fa-map-marker-alt" aria-hidden="true"></i> Group by location</button>
                <button type="button" class="inv-link" id="inv-group-all" hidden>Collapse all</button>
                <button type="button" class="rp-btn inv-reg-end inv-hide-m" id="inv-count-start" data-inv-count><i class="fas fa-clipboard-check" aria-hidden="true"></i> Start a count</button>
            </div>
            <div class="inv-banner" id="inv-banner" hidden></div>
            <div class="rp-table-area" id="inv-register-area">
                <table class="rp-record-table rp-cards-m" id="inv-register" style="width:100%">
                    <thead><tr><th>Count</th><th>Name</th><th>Qty</th><th>Condition</th><th>Location</th><th>Held by</th><th>Last verified</th><th><span class="rp-sr-only">Actions</span></th></tr></thead>
                    <tbody></tbody>
                </table>
            </div>
            <div class="inv-empty" id="inv-empty" hidden></div>
            <div class="inv-count-bar" id="inv-count-bar" hidden>
                <span class="inv-count-text" role="status"></span>
                <button type="button" class="rp-btn" data-count-stop>Stop counting</button>
                <button type="button" class="rp-btn rp-btn-primary" data-count-finish>Finish</button>
            </div>
        </div>
    </section>

    <!-- ── Out with people ────────────────────────────── -->
    <section class="rp-tabpanel" id="inv-panel-out" hidden>
        <div class="inv-data">
            <div class="rp-table-area" id="inv-out-area">
                <table class="rp-record-table rp-cards-m" id="inv-out" style="width:100%">
                    <thead><tr><th>Held by</th><th>Item</th><th>Qty</th><th>Condition</th><th>Usual location</th><th>Last verified</th><th><span class="rp-sr-only">Actions</span></th></tr></thead>
                    <tbody></tbody>
                </table>
            </div>
            <div class="inv-empty" id="inv-out-empty" hidden></div>
        </div>
    </section>

    <!-- ── Summary (rendered on first show) ───────────── -->
    <section class="rp-tabpanel" id="inv-panel-summary" hidden>
        <div class="inv-error" id="inv-summary-error" role="alert" hidden>
            <p id="inv-summary-error-text"></p>
            <button type="button" class="rp-btn" id="inv-summary-retry"><i class="fas fa-redo" aria-hidden="true"></i> Try again</button>
        </div>
        <div class="inv-summary-grid" id="inv-summary-body">
            <div class="rp-table-area">
                <h2 class="rp-wr-section-title">Value by category</h2>
                <table class="rp-record-table" id="inv-cat-table" style="width:100%">
                    <thead><tr><th>Category</th><th>Units</th><th>Value</th><th>Share</th></tr></thead>
                    <tbody></tbody>
                    <tfoot><tr><td>Total</td><td class="rp-num" id="inv-cat-units"></td><td class="rp-num" id="inv-cat-value"></td><td></td></tr></tfoot>
                </table>
                <div class="inv-empty" id="inv-cat-empty" hidden>No active items to summarise.</div>
            </div>
            <div class="rp-table-area">
                <h2 class="rp-wr-section-title">Units by condition</h2>
                <div class="inv-chart" id="inv-chart-condition"></div>
            </div>
        </div>
    </section>
</div>

<!-- Phone action bars: the normal one, and the count in progress -->
<div class="rp-sticky-bar" id="inv-sticky">
    <button type="button" class="rp-btn" data-inv-more aria-haspopup="menu" aria-expanded="false">More</button>
    <button type="button" class="rp-btn" data-inv-count>Count</button>
    <button type="button" class="rp-btn rp-btn-primary" data-inv-add><i class="fas fa-plus" aria-hidden="true"></i> Add item</button>
</div>
<div class="rp-sticky-bar" id="inv-sticky-count" hidden>
    <span class="inv-count-text" style="flex:1 1 auto"></span>
    <button type="button" class="rp-btn" data-count-stop>Stop</button>
    <button type="button" class="rp-btn rp-btn-primary" data-count-finish>Finish</button>
</div>

<!-- Hand to… / Return popover -->
<div class="inv-pop" id="inv-pop" role="dialog" aria-labelledby="inv-pop-title" hidden>
    <form id="inv-pop-form" autocomplete="off" novalidate>
        <p class="inv-pop-title" id="inv-pop-title"></p>
        <div class="rp-field" id="inv-p-person-field">
            <label class="rp-label" for="inv-p-person">Who is taking it?</label>
            <input class="rp-input" type="text" id="inv-p-person" maxlength="255" placeholder="Search players, or type a name&hellip;">
            <input type="hidden" id="inv-p-person-id" value="0">
            <div class="inv-ac kn-ac-results" id="inv-p-person-results"></div>
            <div class="inv-hint" id="inv-p-linked" role="status" hidden></div>
            <div class="rp-field-err" data-err="person">Say who is taking it.</div>
        </div>
        <div class="rp-field" id="inv-p-units-field">
            <label class="rp-label" for="inv-p-units">Units</label>
            <input class="rp-input" type="number" inputmode="numeric" min="1" step="1" id="inv-p-units">
            <div class="inv-hint" id="inv-p-units-hint"></div>
            <div class="rp-field-err" data-err="units"></div>
        </div>
        <div class="rp-field" id="inv-p-loc-field">
            <label class="rp-label" for="inv-p-loc">Put back at</label>
            <input class="rp-input" type="text" id="inv-p-loc" maxlength="255" placeholder="Where is it now?">
            <div class="inv-ac kn-ac-results" id="inv-p-loc-results"></div>
            <div class="inv-hint inv-dupe" id="inv-p-loc-dupe" role="status" hidden></div>
        </div>
        <div class="rp-field-err rp-field-err-form" data-err="_form" role="alert"></div>
        <div class="inv-pop-foot">
            <button type="button" class="rp-btn" id="inv-pop-cancel">Cancel</button>
            <button type="submit" class="rp-btn rp-btn-primary" id="inv-pop-save"></button>
        </div>
    </form>
</div>

<!-- Add / Edit item -->
<div class="rp-modal-overlay" id="inv-item-overlay" aria-hidden="true">
    <div class="rp-modal" role="dialog" aria-modal="true" aria-labelledby="inv-item-title">
        <div class="rp-modal-head">
            <h2 id="inv-item-title">Add item</h2>
            <button class="rp-modal-close" type="button" data-rp-modal-close aria-label="Close">&times;</button>
        </div>
        <form id="inv-item-form" autocomplete="off" novalidate>
            <div class="rp-modal-body">
                <div class="rp-field-row">
                    <div class="rp-field inv-field-grow">
                        <label class="rp-label" for="inv-i-name">Name</label>
                        <input class="rp-input" type="text" id="inv-i-name" name="name" maxlength="255" placeholder="e.g. Boffer longsword">
                        <div class="rp-field-err" data-err="name">A name is required.</div>
                    </div>
                    <div class="rp-field">
                        <label class="rp-label" for="inv-i-quantity">Quantity</label>
                        <input class="rp-input" type="number" inputmode="numeric" min="1" step="1" id="inv-i-quantity" name="quantity" value="1">
                        <div class="rp-field-err" data-err="quantity">Quantity must be at least 1.</div>
                    </div>
                </div>
                <div class="rp-field" id="inv-i-change-note-field" hidden>
                    <label class="rp-label" for="inv-i-change-note">Why did the quantity go down?</label>
                    <textarea class="rp-textarea" id="inv-i-change-note" name="change_note" maxlength="500" placeholder="e.g. miscounted at the last inventory"></textarea>
                    <div class="inv-hint">To record lost, sold, or donated units, use <strong>Remove from inventory</strong> instead.</div>
                    <div class="rp-field-err" data-err="change_note">Add a note explaining why the quantity went down.</div>
                </div>
                <div class="rp-field">
                    <label class="rp-label" for="inv-i-category">Category</label>
                    <select class="rp-select" id="inv-i-category" name="category">
                        <option value="">Select&hellip;</option>
                        <?php foreach ($categories as $k => $lbl): ?>
                        <option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="rp-field-err" data-err="category">Choose a category.</div>
                </div>
                <div class="rp-field">
                    <span class="rp-label" id="inv-i-cond-label">Condition</span>
                    <div class="rp-seg inv-cond" id="inv-i-cond-seg" role="group" aria-labelledby="inv-i-cond-label">
                        <?php foreach ($condLabels as $k => $lbl): ?>
                        <button type="button" data-cond="<?= htmlspecialchars($k) ?>" aria-pressed="false"><?= htmlspecialchars($lbl) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <input type="hidden" name="condition" id="inv-i-condition" value="good">
                </div>
                <div class="rp-field-row">
                    <div class="rp-field">
                        <label class="rp-label" for="inv-i-unit-value">Unit value</label>
                        <input class="rp-input" type="number" inputmode="decimal" step="0.01" min="0" id="inv-i-unit-value" name="unit_value" placeholder="0.00">
                        <div class="rp-field-err" data-err="unit_value">Enter an amount of 0 or more.</div>
                    </div>
                    <div class="rp-field">
                        <label class="rp-label" for="inv-i-acquired">Acquired date</label>
                        <input class="rp-input" type="text" id="inv-i-acquired" name="acquired_date" placeholder="Select date">
                    </div>
                </div>
                <div class="rp-field">
                    <label class="rp-label" for="inv-i-location">Location</label>
                    <input class="rp-input" type="text" id="inv-i-location" name="location" maxlength="255" placeholder="e.g. Kingdom shed">
                    <div class="inv-ac kn-ac-results" id="inv-i-location-results"></div>
                    <div class="inv-hint inv-dupe" id="inv-i-location-dupe" role="status" hidden></div>
                </div>
                <div class="rp-field">
                    <label class="rp-label" for="inv-i-heldby">Held by</label>
                    <input class="rp-input" type="text" id="inv-i-heldby" name="held_by" maxlength="255" placeholder="Search players, or type a name&hellip;">
                    <input type="hidden" id="inv-i-heldby-player-id" name="held_by_player_id" value="0">
                    <div class="inv-ac kn-ac-results" id="inv-i-heldby-results"></div>
                    <div class="inv-heldby-chip" id="inv-i-heldby-chip" hidden>
                        <span class="rp-filter-chip"><i class="fas fa-user" aria-hidden="true"></i><span class="rp-filter-chip-text" id="inv-i-heldby-chip-label"></span><button type="button" id="inv-i-heldby-unlink" aria-label="Unlink player" data-tip="Unlink this player (keeps the name as free text)">&times;</button></span>
                    </div>
                </div>
                <div class="rp-field">
                    <label class="rp-label" for="inv-i-notes">Notes</label>
                    <textarea class="rp-textarea" id="inv-i-notes" name="notes" maxlength="500" placeholder="Anything else worth recording?"></textarea>
                </div>
                <div class="rp-field-err rp-field-err-form" data-err="_form" role="alert"></div>
            </div>
            <div class="rp-modal-foot">
                <button class="rp-btn" type="button" data-rp-modal-close>Cancel</button>
                <button class="rp-btn rp-btn-primary" type="submit" id="inv-i-save">Add item</button>
            </div>
        </form>
    </div>
</div>

<!-- Remove from inventory -->
<div class="rp-modal-overlay" id="inv-remove-overlay" aria-hidden="true">
    <div class="rp-modal rp-confirm-box" role="dialog" aria-modal="true" aria-labelledby="inv-remove-title">
        <div class="rp-modal-head">
            <h2 id="inv-remove-title">Remove from inventory</h2>
            <button class="rp-modal-close" type="button" data-rp-modal-close aria-label="Close">&times;</button>
        </div>
        <form id="inv-remove-form" autocomplete="off" novalidate>
            <div class="rp-modal-body">
                <p class="inv-modal-intro">For something the <?= $ownerLabelLower ?> no longer has. It moves to <strong>Removed</strong> and can be restored.
                    Entered by mistake? Use <strong>Delete record</strong> instead.</p>
                <div class="rp-field">
                    <label class="rp-label" for="inv-r-reason">Reason</label>
                    <select class="rp-select" id="inv-r-reason" name="removal_reason">
                        <option value="">Select a reason&hellip;</option>
                        <?php foreach ($removal_reasons as $k => $lbl): ?>
                        <option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="rp-field-err" data-err="removal_reason">Choose a reason for removal.</div>
                </div>
                <div class="rp-field" id="inv-r-units-field">
                    <label class="rp-label" for="inv-r-units">Units to remove</label>
                    <input class="rp-input" type="number" inputmode="numeric" min="1" step="1" id="inv-r-units" name="units" value="1">
                    <div class="inv-hint" id="inv-r-units-hint"></div>
                    <div class="rp-field-err" data-err="units"></div>
                </div>
                <div class="rp-field-row">
                    <div class="rp-field">
                        <label class="rp-label" for="inv-r-date">Disposal date</label>
                        <input class="rp-input" type="text" id="inv-r-date" name="disposal_date" placeholder="Select date">
                        <div class="rp-field-err" data-err="disposal_date">Choose a date that isn&rsquo;t in the future.</div>
                    </div>
                    <div class="rp-field">
                        <label class="rp-label" for="inv-r-value">Proceeds <span class="inv-label-opt" id="inv-r-value-opt">(optional)</span></label>
                        <input class="rp-input" type="number" inputmode="decimal" step="0.01" min="0" id="inv-r-value" name="disposal_value" placeholder="0.00">
                        <div class="rp-field-err" data-err="disposal_value"></div>
                    </div>
                </div>
                <div class="inv-hint" id="inv-r-book" style="margin:-6px 0 13px"></div>
                <div class="rp-field">
                    <label class="rp-label" for="inv-r-to">Disposed to <span class="inv-label-opt">(optional)</span></label>
                    <input class="rp-input" type="text" id="inv-r-to" name="disposed_to" maxlength="255" placeholder="Buyer, recipient, or receiving org">
                </div>
                <div class="inv-treasury-box" id="inv-r-treasury" hidden>
                    <label class="inv-check" for="inv-r-rec">
                        <input type="checkbox" id="inv-r-rec" name="record_treasury" value="1"> Also record this sale as income in Treasury
                    </label>
                    <div class="rp-field-row" id="inv-r-treasury-fields" hidden>
                        <div class="rp-field">
                            <label class="rp-label" for="inv-r-tcat">Treasury category</label>
                            <select class="rp-select" id="inv-r-tcat" name="treasury_category">
                                <?php foreach ($treasury_income_categories as $k => $lbl): ?>
                                <option value="<?= htmlspecialchars($k) ?>"<?= $k === 'income_other' ? ' selected' : '' ?>><?= htmlspecialchars($lbl) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="rp-field">
                            <label class="rp-label" for="inv-r-tmethod">Payment method</label>
                            <select class="rp-select" id="inv-r-tmethod" name="treasury_method">
                                <option value="">Select&hellip;</option>
                                <?php foreach ($treasury_methods as $k => $lbl): ?>
                                <option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($lbl) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="rp-field-err" data-err="treasury_method">Choose a payment method.</div>
                        </div>
                    </div>
                </div>
                <div class="rp-field">
                    <label class="rp-label" for="inv-r-note">Note <span class="inv-label-opt">(optional)</span></label>
                    <textarea class="rp-textarea" id="inv-r-note" name="removal_note" maxlength="500" placeholder="e.g. damaged at June war, disposed of on-site"></textarea>
                </div>
                <div class="rp-field-err rp-field-err-form" data-err="_form" role="alert"></div>
            </div>
            <div class="rp-modal-foot">
                <button class="rp-btn" type="button" data-rp-modal-close>Cancel</button>
                <button class="rp-btn rp-btn-danger" type="submit" id="inv-r-save">Remove from inventory</button>
            </div>
        </form>
    </div>
</div>

<!-- Split: move N units to a new line item -->
<div class="rp-modal-overlay" id="inv-split-overlay" aria-hidden="true">
    <div class="rp-modal rp-confirm-box" role="dialog" aria-modal="true" aria-labelledby="inv-split-title">
        <div class="rp-modal-head">
            <h2 id="inv-split-title">Split item</h2>
            <button class="rp-modal-close" type="button" data-rp-modal-close aria-label="Close">&times;</button>
        </div>
        <form id="inv-split-form" autocomplete="off" novalidate>
            <div class="rp-modal-body">
                <p class="inv-modal-intro" id="inv-s-intro"></p>
                <div class="rp-field">
                    <label class="rp-label" for="inv-s-units">Units to move to a new line</label>
                    <input class="rp-input" type="number" inputmode="numeric" min="1" step="1" id="inv-s-units" name="units" value="1">
                    <div class="inv-hint" id="inv-s-hint"></div>
                    <div class="rp-field-err" data-err="units"></div>
                </div>
                <div class="rp-field-err rp-field-err-form" data-err="_form" role="alert"></div>
            </div>
            <div class="rp-modal-foot">
                <button class="rp-btn" type="button" data-rp-modal-close>Cancel</button>
                <button class="rp-btn rp-btn-primary" type="submit" id="inv-s-save">Split</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete record (mis-entry correction; required note) -->
<div class="rp-modal-overlay" id="inv-delete-overlay" aria-hidden="true">
    <div class="rp-modal rp-confirm-box" role="dialog" aria-modal="true" aria-labelledby="inv-delete-title">
        <div class="rp-modal-head">
            <h2 id="inv-delete-title">Delete this record?</h2>
            <button class="rp-modal-close" type="button" data-rp-modal-close aria-label="Close">&times;</button>
        </div>
        <form id="inv-delete-form" autocomplete="off" novalidate>
            <div class="rp-modal-body">
                <p class="inv-modal-intro">Only for a row <strong>added by mistake in the last 7 days</strong>, such as a typo or a duplicate.
                    It leaves the register, stays in the change log with your note, and can be undeleted.
                    If the <?= $ownerLabelLower ?> really owned this, use <strong>Remove from inventory</strong> instead.</p>
                <div class="rp-field">
                    <label class="rp-label" for="inv-d-note">Why is this a mis-entry?</label>
                    <textarea class="rp-textarea" id="inv-d-note" name="delete_note" maxlength="500" placeholder="e.g. duplicate of the row added the same day"></textarea>
                    <div class="rp-field-err" data-err="delete_note">A note is required.</div>
                </div>
                <div class="rp-field-err rp-field-err-form" data-err="_form" role="alert"></div>
            </div>
            <div class="rp-modal-foot">
                <button class="rp-btn" type="button" data-rp-modal-close>Cancel</button>
                <button class="rp-btn rp-btn-danger" type="submit" id="inv-d-save">Delete record</button>
            </div>
        </form>
    </div>
</div>

<!-- Org-level change log -->
<div class="rp-modal-overlay" id="inv-log-overlay" aria-hidden="true">
    <div class="rp-modal inv-modal-wide" role="dialog" aria-modal="true" aria-labelledby="inv-log-title">
        <div class="rp-modal-head">
            <h2 id="inv-log-title">Change log</h2>
            <button class="rp-modal-close" type="button" data-rp-modal-close aria-label="Close">&times;</button>
        </div>
        <div class="rp-modal-body">
            <div class="inv-log-toolbar">
                <label class="rp-label" for="inv-log-action">Action</label>
                <select class="rp-select" id="inv-log-action">
                    <option value="">All actions</option>
                    <option value="create">Created</option>
                    <option value="edit">Edited</option>
                    <option value="split">Split</option>
                    <option value="remove">Removed</option>
                    <option value="restore">Restored</option>
                    <option value="delete">Deleted</option>
                    <option value="undelete">Undeleted</option>
                    <option value="verify">Verified</option>
                </select>
            </div>
            <div id="inv-log-list"></div>
            <div class="rp-pager" id="inv-log-pager"></div>
        </div>
    </div>
</div>

<!-- About (opened in the drawer from More) -->
<template id="inv-about">
    <p>The <?= $ownerLabelLower ?>&rsquo;s durable goods: loaner gear, regalia, pavilions, event equipment. What there is, what condition it&rsquo;s in, where it lives, and who has it.</p>
    <h3 class="rp-wr-section-title">Remove or delete?</h3>
    <p><strong>Remove from inventory</strong> is about the item: the <?= $ownerLabelLower ?> had it and no longer does (sold, lost, donated, worn out).
        It keeps its history. Find it under <strong>Removed</strong>, above the register (on a phone, under Filters), and restore it from there.</p>
    <p><strong>Delete record</strong> is about the row: a typo or a duplicate added in the last 7 days that should never have existed.
        It leaves the register, stays in the change log, and can be undeleted from <strong>Deleted</strong>.</p>
    <h3 class="rp-wr-section-title">Handing gear out</h3>
    <p><strong>Hand to&hellip;</strong> records who has an item; <strong>Return</strong> clears it. Handing over part of a line puts those units on their own line, and they stay separate after they come back.</p>
    <h3 class="rp-wr-section-title">Counting</h3>
    <p>A count marks each line Here or Missing. Finishing stamps the lines marked Here as verified today. Lines marked Missing are listed for you, not changed.</p>
    <h3 class="rp-wr-section-title">Exports and totals</h3>
    <p><strong>Export this view</strong> uses the current search and filters. <strong>Export full register</strong> is every active and removed item; use it for an end-of-term handoff.
        Total value is quantity times unit value over active items.</p>
</template>

<div class="inv-toasts" id="inv-toasts" aria-live="polite" aria-atomic="false"></div>

<script>
window.InvConfig = {
    ajax:            <?= json_encode($ajaxBase, $jsonFlags) ?>,
    uir:             <?= json_encode(UIR, $jsonFlags) ?>,
    ownerType:       '<?= $isPark ? 'park' : 'kingdom' ?>',
    ownerId:         <?= (int)$owner_id ?>,
    kingdomId:       <?= (int)($kingdom_id ?? 0) ?>,
    maxRows:         <?= max(1, (int)($register_rows ?? 5000)) ?>,
    categories:      <?= json_encode($categories, $jsonFlags) ?>,
    removalReasons:  <?= json_encode($removal_reasons, $jsonFlags) ?>,
    orgName:         <?= json_encode($org_name, $jsonFlags) ?>,
    conditionLabels: <?= json_encode($condLabels, $jsonFlags) ?>,
    summary:         <?= json_encode($summary, $jsonFlags) ?>,
    initialItems:    <?= json_encode($items, $jsonFlags) ?>
};
</script>

<script>
/* =====================================================
   Inventory page. The server-driven filters in `state` are the one source of
   truth: the register, "Out with people", the summary, the export, the count
   sheet and counting all read filterParams(). DataTables only sorts, groups
   and pages the set the server returned; it never filters.
   ===================================================== */
(function () {
    'use strict';

    var app = document.getElementById('inv-app');
    if (!app) { return; }
    var cfg = window.InvConfig || {};
    var $ = window.jQuery;
    var byId = function (id) { return document.getElementById(id); };
    var each = function (list, fn) { Array.prototype.forEach.call(list, fn); };
    var esc = RpFmt.escape, money = RpFmt.money, fmtDate = RpFmt.date;

    var state = { q: '', category: '', condition: '', location: '', held_by_player_id: 0, held_by: '', holderLabel: '',
        stale: false, status: 'active', grouped: false };
    var register = { rows: [], total: 0 };   // rows for the chosen status
    var active   = { rows: [], total: 0 };   // active rows (same filters): Out with people, strip, counting
    var rowsById = {};
    var locations = [];
    var treasuryUrl = cfg.uir + 'Treasury/' + cfg.ownerType + '/' + cfg.ownerId;
    var orgWord = cfg.ownerType === 'park' ? 'park' : 'kingdom';

    /* ---- small helpers ---- */
    function condLabel(c) { return (cfg.conditionLabels && cfg.conditionLabels[c]) || c || ''; }
    function catLabel(c) { return (cfg.categories && cfg.categories[c]) || c || ''; }
    function reasonLabel(k) { return (cfg.removalReasons && cfg.removalReasons[k]) || k || ''; }
    function plural(n, one, many) { return n.toLocaleString('en-US') + ' ' + (n === 1 ? one : (many || one + 's')); }
    function quoted(name) { return '\u201c' + (name || 'Item') + '\u201d'; }
    function units(r) { return Number(r.Quantity) || 0; }
    function isOut(r) { return !!String(r.HeldBy || '').trim(); }
    function todayYmd() {
        var d = new Date();
        return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
    }
    /* Case-, accent- and edge-space-insensitive key: how the database compares these columns. */
    function normKey(s) {
        return String(s == null ? '' : s).trim().normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    }
    var collator = new Intl.Collator('en', { numeric: true, sensitivity: 'base' });
    /* Natural order ("Tent 2" before "Tent 10"); blanks last whichever way the column is sorted. */
    function natCmp(a, b, dir) {
        a = String(a || '').trim(); b = String(b || '').trim();
        if (!a || !b) { return a ? -1 : (b ? 1 : 0); }
        var ka = normKey(a), kb = normKey(b);
        return dir * (collator.compare(a, b) || (ka < kb ? -1 : (ka > kb ? 1 : 0)));
    }

    /* ---- server calls ---- */
    // The lib puts the readable reason in detail and a generic label in error.
    function errText(j, fallback) {
        if (j && typeof j.detail === 'string' && j.detail) { return j.detail; }
        return (j && j.error) || fallback;
    }
    function getJson(path) {
        // cfg.ajax already ends in '?Route=...'; append params with '&' (a 2nd '?' breaks routing).
        return fetch(cfg.ajax + path, { credentials: 'same-origin' }).then(function (r) {
            return r.json().catch(function () { throw new Error('The server sent an answer this page couldn\u2019t read.'); });
        }, function () { throw new Error('Couldn\u2019t reach the server. Check your connection.'); }).then(function (j) {
            if (j.status === 5) { throw new Error('You\u2019re no longer logged in, or no longer have access. Reload the page to log in again.'); }
            if (j.status !== 0 || !j.detail) { throw new Error(errText(j, 'The server couldn\u2019t load this.')); }
            return j.detail;
        });
    }
    function postForm(action, data) {
        var fd = new URLSearchParams();
        Object.keys(data).forEach(function (k) { fd.append(k, data[k] == null ? '' : data[k]); });
        return fetch(cfg.ajax + action, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: fd.toString()
        }).then(function (r) { return r.json(); });
    }
    var NET_MSG = 'No answer from the server. The change may or may not have been saved; check the register before trying again.';

    /* ---- toasts: non-blocking, auto-dismiss (paused on hover/focus) ----
       opts: { actions: [{label, fn}], link: {label, href}, warn, sticky }. Returns its dismiss function. */
    var toastRegion = byId('inv-toasts');
    function toast(msg, opts) {
        opts = opts || {};
        var t = document.createElement('div');
        t.className = 'inv-toast' + (opts.warn ? ' inv-toast-warn' : '');
        t.setAttribute('role', opts.warn ? 'alert' : 'status');
        t.innerHTML = '<i class="fas ' + (opts.warn ? 'fa-exclamation-triangle' : 'fa-check') + '" aria-hidden="true"></i><div class="inv-toast-msg"></div>' +
            '<button type="button" class="inv-toast-close" aria-label="Dismiss">&times;</button>';
        var m = t.querySelector('.inv-toast-msg'), timer = null;
        m.textContent = msg;
        function dismiss() { clearTimeout(timer); if (t.parentNode) { t.parentNode.removeChild(t); } }
        (opts.actions || []).forEach(function (a) {
            var b = document.createElement('button');
            b.type = 'button'; b.className = 'inv-toast-act'; b.textContent = a.label;
            b.addEventListener('click', function () { dismiss(); a.fn(); });
            m.appendChild(b);
        });
        if (opts.link) {
            var l = document.createElement('a');
            l.className = 'inv-toast-act'; l.href = opts.link.href; l.textContent = opts.link.label;
            m.appendChild(l);
        }
        t.querySelector('.inv-toast-close').addEventListener('click', dismiss);
        function arm() { clearTimeout(timer); if (!opts.sticky) { timer = setTimeout(dismiss, 8000); } }
        function hold() { clearTimeout(timer); }
        t.addEventListener('mouseenter', hold); t.addEventListener('mouseleave', arm);
        t.addEventListener('focusin', hold);    t.addEventListener('focusout', arm);
        toastRegion.appendChild(t);
        arm();
        return dismiss;
    }
    /* Undo: POST, refresh, and say so if it didn't work. */
    function undoPost(action, data, failMsg, onOk) {
        postForm(action, data).then(function (j) {
            refreshAll();
            if (j.status !== 0) { toast(failMsg + ' ' + errText(j, ''), { warn: true, sticky: true }); }
            else if (onOk) { onOk(j.detail || {}); }
        }).catch(function () { refreshAll(); toast(NET_MSG, { warn: true, sticky: true }); });
    }

    /* =====================================================
       Filters
       ===================================================== */
    function filterParams() {
        var f = { q: state.q, category: state.category, condition: state.condition, location: state.location };
        if (state.held_by_player_id > 0) { f.held_by_player_id = state.held_by_player_id; }
        else if (state.held_by) { f.held_by = state.held_by; }
        if (state.stale) { f.stale = 1; }
        return f;
    }
    function filterChips() {
        var c = [];
        if (state.category) { c.push(['category', 'Category', catLabel(state.category)]); }
        if (state.condition) { c.push(['condition', 'Condition', condLabel(state.condition)]); }
        if (state.location) { c.push(['location', 'Location', state.location]); }
        if (state.held_by_player_id > 0 || state.held_by) { c.push(['holder', 'Held by', state.holderLabel || state.held_by]); }
        if (state.stale) { c.push(['stale', 'Verified', 'not in 12 months']); }
        return c;
    }
    function filtersActive() { return !!state.q || filterChips().length > 0; }

    /* Phones keep status, grouping and sort in the filter panel. The controls themselves move,
       so there is one of each and `state` stays the only truth. */
    var phone = RpToolpage.phone;
    function onRegister() { return !tabs || tabs.current() === 'inv-panel-register'; }
    function placeControls() {
        var seg = byId('inv-status-seg'), grp = byId('inv-group'), bar = byId('inv-reg-bar');
        if (phone.matches) {
            byId('inv-slot-status').appendChild(seg);
            byId('inv-slot-group').appendChild(grp);
        } else {
            bar.insertBefore(grp, bar.firstChild);
            bar.insertBefore(seg, grp);
        }
    }
    phone.addEventListener('change', function () { placeControls(); syncFilterUi(); });

    /* Everything that mirrors `state`: selects, chips, badge, strip chips, status toggle. */
    function syncFilterUi() {
        var chips = filterChips();
        byId('inv-f-cat').value = state.category;
        byId('inv-f-cond').value = state.condition;
        byId('inv-f-loc').value = state.location;
        byId('inv-f-stale').checked = state.stale;
        // Those three only act on the register. With the status toggle folded away, a chip has to say it isn't Active.
        ['status', 'sort', 'group'].forEach(function (k) { byId('inv-slot-' + k).hidden = !onRegister(); });
        if (phone.matches && onRegister() && state.status !== 'active') {
            chips.unshift(['status', 'Status', state.status === 'removed' ? 'Removed' : 'Deleted']);
        }
        RpFilters.setCount('inv-filter-btn', chips.length);
        RpFilters.setChips('inv-chips', 'inv-filter-btn', chips, function (k) { clearFilter(k); applyFilters(); });
        byId('inv-chip-repair').setAttribute('aria-pressed', state.condition === 'needs_repair' ? 'true' : 'false');
        byId('inv-chip-stale').setAttribute('aria-pressed', state.stale ? 'true' : 'false');
        byId('inv-s-note').textContent = filtersActive() ? 'Active items matching your filters' : '';
        each(byId('inv-status-seg').querySelectorAll('button'), function (b) {
            var on = b.getAttribute('data-status') === state.status;
            b.classList.toggle('rp-seg-on', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }
    function applyFilters() { syncFilterUi(); loadItems(true); loadSummary(); }
    function clearFilter(k) {
        if (k === 'holder') { state.held_by_player_id = 0; state.held_by = ''; state.holderLabel = ''; }
        else if (k === 'stale') { state.stale = false; }
        else if (k === 'status') { state.status = 'active'; }
        else { state[k] = ''; }
    }
    var qTimer = null;
    function clearFilters(fromPanel) {
        clearTimeout(qTimer);
        byId('inv-f-q').value = ''; state.q = '';
        ['category', 'condition', 'location', 'holder', 'stale'].forEach(clearFilter);
        if (fromPanel && phone.matches) { clearFilter('status'); }   // there, status is one of the panel's filters
        applyFilters();
    }
    function setStatus(st) {
        state.status = ['removed', 'deleted'].indexOf(st) !== -1 ? st : 'active';
        if (state.status !== 'active' && count.on) { count.on = false; syncCountUi(); }
        syncFilterUi();
        return loadItems(true);
    }
    function setHolderFilter(r) {
        var pid = Number(r.HeldByPlayerId) || 0;
        state.held_by_player_id = pid;
        state.held_by = pid > 0 ? '' : String(r.HeldBy || '');
        state.holderLabel = String(r.HeldBy || '');
        applyFilters();
    }

    byId('inv-f-q').addEventListener('input', function () {
        var v = this.value;
        clearTimeout(qTimer);
        qTimer = setTimeout(function () { state.q = v.trim(); applyFilters(); }, 250);
    });
    byId('inv-f-cat').addEventListener('change', function () { state.category = this.value; applyFilters(); });
    byId('inv-f-cond').addEventListener('change', function () { state.condition = this.value; applyFilters(); });
    byId('inv-f-loc').addEventListener('change', function () { state.location = this.value; applyFilters(); });
    byId('inv-f-stale').addEventListener('change', function () { state.stale = this.checked; applyFilters(); });
    /* Strip chips are shortcuts to the same two filters; they describe active items. */
    function stripChip(id, isOn, set) {
        byId(id).addEventListener('click', function () {
            var on = !isOn();
            set(on);
            if (on) {
                if (state.status !== 'active') { state.status = 'active'; }
                if (tabs.current() === 'inv-panel-summary') { tabs.show('inv-panel-register'); }
            }
            applyFilters();
        });
    }
    stripChip('inv-chip-repair', function () { return state.condition === 'needs_repair'; }, function (on) { state.condition = on ? 'needs_repair' : ''; });
    stripChip('inv-chip-stale', function () { return state.stale; }, function (on) { state.stale = on; });
    byId('inv-status-seg').addEventListener('click', function (e) {
        var b = e.target.closest('button[data-status]');
        if (!b || b.getAttribute('data-status') === state.status) { return; }
        var to = b.getAttribute('data-status');
        if (count.on) { stopCount(function () { setStatus(to); }); } else { setStatus(to); }
    });

    function loadLocations() {
        getJson('locations').then(function (d) {
            locations = (d.Locations || []).map(String).sort(function (a, b) { return natCmp(a, b, 1); });
            var sel = byId('inv-f-loc'), list = locations.slice();
            if (state.location && list.indexOf(state.location) === -1) { list.unshift(state.location); }
            sel.innerHTML = '<option value="">Any location</option>' + list.map(function (l) {
                return '<option value="' + esc(l) + '">' + esc(l) + '</option>';
            }).join('');
            sel.value = state.location;
        }).catch(function (e) { console.log('[Inventory] locations:', e.message); });
    }

    /* =====================================================
       Loading. A newer request wins; a failure shows as a failure.
       ===================================================== */
    var loadSeq = 0, sumSeq = 0;
    function itemsPath(status, extra) {
        var q = new URLSearchParams(filterParams());
        q.set('page', 1); q.set('per', cfg.maxRows); q.set('status', status); q.set('sort', 'name'); q.set('dir', 'asc');
        Object.keys(extra || {}).forEach(function (k) { q.set(k, extra[k]); });
        return 'items&' + q.toString();
    }
    function toSet(d) { return { rows: d.Rows || [], total: Number(d.Total) || 0 }; }
    function setItems(reg, act, firstPage) {
        register = reg; active = act; rowsById = {};
        act.rows.concat(reg.rows).forEach(function (r) { rowsById[r.Id] = r; });
        showLoadError('');
        renderRegister(firstPage);
        renderOut();
        // Lines, like the rows on that tab.
        var out = active.rows.filter(isOut).length;
        byId('inv-out-count').textContent = out ? plural(out, 'line') : '';
    }
    function showLoadError(msg) {
        byId('inv-error').hidden = !msg;
        byId('inv-error-text').textContent = msg ? 'The inventory couldn\u2019t be loaded. ' + msg : '';
        each(app.querySelectorAll('.inv-data'), function (el) { el.hidden = !!msg; });
        if (msg) { byId('inv-out-count').textContent = ''; }
        syncErrorTab();
    }
    /* The error belongs to the two list tabs; Summary has its own. */
    function syncErrorTab() {
        if (byId('inv-error-text').textContent) { byId('inv-error').hidden = !!tabs && tabs.current() === 'inv-panel-summary'; }
    }
    function loadItems(firstPage) {
        if (!dt) { return Promise.resolve(); }
        var seq = ++loadSeq, st = state.status;
        app.setAttribute('aria-busy', 'true');
        return Promise.all([getJson(itemsPath(st)), st === 'active' ? null : getJson(itemsPath('active'))]).then(function (d) {
            if (seq !== loadSeq) { return; }
            app.removeAttribute('aria-busy');
            var reg = toSet(d[0]);
            setItems(reg, d[1] ? toSet(d[1]) : reg, firstPage);
        }, function (e) {
            if (seq !== loadSeq) { return; }
            app.removeAttribute('aria-busy');
            showLoadError(e.message);
        });
    }
    function loadSummary() {
        var seq = ++sumSeq;
        return getJson('summary&' + new URLSearchParams(filterParams()).toString()).then(function (s) {
            if (seq === sumSeq) { cfg.summary = s; renderStrip(); renderSummary(); }
        }, function (e) {
            if (seq === sumSeq) { cfg.summary = null; cfg.summaryError = e.message; renderStrip(); renderSummary(); }
        });
    }
    function refreshAll() { return Promise.all([loadItems(false), loadSummary()]); }
    byId('inv-retry').addEventListener('click', refreshAll);
    byId('inv-summary-retry').addEventListener('click', loadSummary);

    /* ---- status strip ---- */
    function renderStrip() {
        var s = cfg.summary;
        function set(id, v) { byId(id).textContent = s ? v(s) : '\u2014'; }
        // A line can hold many units, so say both; the lines are what each filter lists.
        function both(lines, unitCount) {
            return function (x) { return Number(x[lines]) ? plural(Number(x[lines]), 'line') + ', ' + plural(Number(x[unitCount]) || 0, 'unit') : 'None'; };
        }
        set('inv-s-active', both('LineItems', 'TotalUnits'));
        set('inv-s-repair', both('NeedsRepairLines', 'NeedsRepair'));
        set('inv-s-stale', both('StaleLines', 'StaleUnits'));
        set('inv-s-value', function (x) { return money(x.TotalValue); });
        byId('inv-s-repair').classList.toggle('rp-tone-warn', !!s && Number(s.NeedsRepairLines) > 0);
        each(app.querySelectorAll('[data-n]'), function (el) {
            var c = s && s.Counts ? s.Counts[el.getAttribute('data-n')] : null;
            el.textContent = c == null ? '' : '(' + (Number(c) || 0) + ')';
        });
    }
    /* =====================================================
       Tables
       ===================================================== */
    var COND_ORDER = Object.keys(cfg.conditionLabels || {});
    var dt = null, outDt = null, catDt = null;

    function nameCell(r) {
        var h = '<span class="inv-name">' + esc(r.Name) + '</span>';
        function sub(html) { h += '<span class="rp-record-sub">' + html + '</span>'; }
        if (r.DeletedAt) { sub('Deleted ' + esc(fmtDate(r.DeletedAt))); }
        else if (r.RemovedAt) {
            if (r.RemovalReason) { h += ' <span class="rp-badge inv-badge-reason">' + esc(reasonLabel(r.RemovalReason)) + '</span>'; }
            sub('Removed ' + esc(fmtDate(r.DisposalDate || r.RemovedAt)) + (r.DisposedTo ? ', to ' + esc(r.DisposedTo) : ''));
            var got = Number(r.DisposalValue) || 0;
            if (got > 0 || r.RemovalReason === 'sold') { sub('Proceeds ' + esc(money(got)) + ' against book value ' + esc(money(r.BookValue))); }
            if (Number(r.TreasuryEntryId) > 0) { sub('<a href="' + esc(treasuryUrl) + '">Treasury entry #' + Number(r.TreasuryEntryId) + '</a>'); }
            if (r.RemovalNote) { sub(esc(r.RemovalNote)); }
        } else {
            // Stand-ins for the columns a narrower page folds away (reports.css, .rp-fold-*).
            h += '<span class="rp-record-sub rp-fold-line"><span class="rp-unfold-sm">' + (r.LastVerifiedAt ? 'Verified ' + esc(fmtDate(r.LastVerifiedAt)) +
                (r.LastVerifiedByName ? ' by ' + esc(r.LastVerifiedByName) : '') : 'Never verified') + '</span>' +
                (r.Location ? '<span class="rp-unfold-count">' + esc(r.Location) + '</span>' : '') +
                (r.HeldBy ? '<span class="rp-unfold-count-sm">Held by ' + esc(r.HeldBy) + '</span>' : '') + '</span>';
        }
        return h;
    }
    function conditionCell(r) {
        return r.Condition === 'needs_repair' ? '<span class="rp-badge inv-badge-repair">Needs repair</span>' : esc(condLabel(r.Condition));
    }
    function profileLink(pid, name) {
        return pid > 0 ? '<a class="inv-holder-profile" href="' + esc(cfg.uir) + 'Playernew/index/' + pid + '" aria-label="Open ' + esc(name) +
            '\u2019s player profile" data-tip="Open player profile"><i class="fas fa-external-link-alt" aria-hidden="true"></i></a>' : '';
    }
    function heldByCell(r) {
        if (!r.HeldBy) { return ''; }
        return '<span><button type="button" class="inv-link" data-holder data-tip="Show only what ' + esc(r.HeldBy) + ' has">' + esc(r.HeldBy) + '</button>' +
            profileLink(Number(r.HeldByPlayerId) || 0, r.HeldBy) + '</span>';
    }
    function verifiedCell(r) {
        if (!r.LastVerifiedAt) { return '<span class="rp-wr-muted">Never</span>'; }
        return '<span>' + esc(fmtDate(r.LastVerifiedAt)) + (r.LastVerifiedByName ? '<span class="rp-record-sub">by ' + esc(r.LastVerifiedByName) + '</span>' : '') + '</span>';
    }
    function menuCell(r) {
        return '<button type="button" class="rp-row-menu-btn" data-rp-row-menu aria-haspopup="menu" aria-expanded="false" aria-label="Actions for ' +
            esc(r.Name) + '"><i class="fas fa-ellipsis-h" aria-hidden="true"></i></button>';
    }
    function tallyCell(r) {
        var v = (count.marks[r.Id] || {}).v;
        return '<div class="inv-tally" role="group" aria-label="Count ' + esc(r.Name) + '">' +
            '<button type="button" data-count="here" aria-pressed="' + (v === 'here') + '">Here</button>' +
            '<button type="button" data-count="missing" aria-pressed="' + (v === 'missing') + '">Missing</button></div>';
    }
    /* A DataTables column: html(row) to show, key(row) to sort on. */
    function col(html, key, extra) {
        var c = { data: null, render: function (d, type, r) { return type === 'display' ? html(r) : (key ? key(r) : ''); } };
        if (!key) { c.orderable = false; }
        Object.keys(extra || {}).forEach(function (k) { c[k] = extra[k]; });
        return c;
    }
    function rowSetup(labels) {
        return function (tr, r, i, cells) {
            tr.setAttribute('data-id', r.Id);
            each(cells, function (td, n) {
                if (!labels[n]) { return; }
                td.setAttribute('data-label', labels[n]);
                // Phone cards drop empty fields rather than print a bare label.
                if (!td.firstElementChild && td.textContent.trim() === '') { td.classList.add('rp-td-hide-m'); }
            });
        };
    }

    /* Group header rows with subtotals over the whole set, drawn after each table draw.
       g: { on(), key(row), label(row)->html, collapsed{}, value } */
    function drawGroups(api, g) {
        var body = api.table().body(), cols = api.columns().visible().toArray().filter(Boolean).length;
        each(Array.prototype.slice.call(body.querySelectorAll('tr.inv-group')), function (tr) { body.removeChild(tr); });
        var on = g.on(), tot = {}, last = null;
        if (on) {
            api.rows().data().each(function (r) {
                var t = tot[g.key(r)] || (tot[g.key(r)] = { lines: 0, units: 0, value: 0 });
                t.lines++; t.units += units(r); t.value += Number(r.TotalValue) || 0;
            });
        }
        api.rows({ page: 'current', order: 'current' }).every(function () {
            var tr = this.node(), r = this.data();
            if (!on) { tr.hidden = false; return; }
            var k = g.key(r), shut = !!g.collapsed[k];
            if (k !== last) {
                last = k;
                var h = document.createElement('tr'), t = tot[k];
                h.className = 'inv-group';
                h.innerHTML = '<td colspan="' + cols + '"><div class="inv-group-in"><button type="button" class="inv-group-btn" aria-expanded="' + !shut +
                    '"><i class="fas fa-chevron-down" aria-hidden="true"></i><span>' + g.label(r) + '</span></button>' + (g.after ? g.after(r) : '') +
                    '<span class="inv-group-sum">' + esc(plural(t.lines, 'line') + ', ' + plural(t.units, 'unit') + (g.value ? ', ' + money(t.value) : '')) + '</span></div></td>';
                h.querySelector('button').addEventListener('click', function () {
                    if (g.collapsed[k]) { delete g.collapsed[k]; } else { g.collapsed[k] = 1; }
                    this.setAttribute('aria-expanded', g.collapsed[k] ? 'false' : 'true');
                    for (var n = h.nextElementSibling; n && !n.classList.contains('inv-group'); n = n.nextElementSibling) { n.hidden = !!g.collapsed[k]; }
                    if (g.onToggle) { g.onToggle(); }
                });
                body.insertBefore(h, tr);
            }
            tr.hidden = shut;
        });
        if (g.onToggle) { g.onToggle(); }
    }
    /* "Shed" and "shed" are one place to the database, so they are one group, under the commoner spelling. */
    var locNames = {};
    function nameLocations(rows) {
        var n = {};
        locNames = {};
        rows.forEach(function (r) {
            var t = String(r.Location || '').trim(), k = normKey(t);
            n[t] = (n[t] || 0) + 1;
            if (!locNames[k] || n[t] > n[locNames[k]]) { locNames[k] = t; }
        });
    }
    var locGroup = {
        on: function () { return state.grouped; },
        key: function (r) { return '_' + normKey(r.Location); },
        label: function (r) { return String(r.Location || '').trim() ? esc(locNames[normKey(r.Location)]) : 'No location recorded'; },
        collapsed: {}, value: true,
        onToggle: function () {
            var all = byId('inv-group-all');
            all.hidden = !state.grouped;
            all.textContent = Object.keys(locGroup.collapsed).length ? 'Expand all' : 'Collapse all';
        }
    };
    /* One person can be written differently on different lines; a linked player is one group. */
    var holderNames = {};
    function holderKey(r) { return Number(r.HeldByPlayerId) > 0 ? '#' + Number(r.HeldByPlayerId) : '_' + normKey(r.HeldBy); }
    var outGroup = {
        on: function () { return true; }, key: holderKey, collapsed: {}, value: false,
        label: function (r) { return esc(holderNames[holderKey(r)]); },
        after: function (r) { return profileLink(Number(r.HeldByPlayerId) || 0, holderNames[holderKey(r)]); }
    };

    function footSync(api, area) {
        var info = api.page.info(), foot = area.querySelector('.inv-dt-foot');
        if (foot) { foot.classList.toggle('inv-one-page', info.pages <= 1); }
    }
    function initTables() {
        if (!$ || !$.fn || !$.fn.DataTable) { return false; }
        // Never let DataTables raise a native alert().
        $.fn.dataTable.ext.errMode = function (s, tn, msg) { console.log('[Inventory] DataTables:', msg); };
        $.extend($.fn.dataTable.ext.type.order, {
            'inv-natural-asc': function (a, b) { return natCmp(a, b, 1); },
            'inv-natural-desc': function (a, b) { return natCmp(a, b, -1); }
        });
        var NAT = { type: 'inv-natural' };
        var common = { autoWidth: false, searching: false, dom: 't<"inv-dt-foot"lip>', lengthMenu: [[25, 50, 100, -1], [25, 50, 100, 'All']],
            language: { info: '_START_\u2013_END_ of _TOTAL_ lines', infoEmpty: '', emptyTable: '', lengthMenu: 'Show _MENU_' } };
        var cName = col(nameCell, function (r) { return r.Name; }, { type: 'inv-natural', className: 'rp-td-primary' });
        var cQty  = col(function (r) { return units(r).toLocaleString('en-US'); }, units, { type: 'num', className: 'rp-num' });
        var cCond = col(conditionCell, function (r) { return COND_ORDER.indexOf(r.Condition); }, { type: 'num' });
        var cLoc  = col(function (r) { return esc(r.Location); }, function (r) { return r.Location; }, { type: 'inv-natural', className: 'rp-fold-count' });
        var cVer  = col(verifiedCell, function (r) { return r.LastVerifiedAt || ''; }, { type: 'string', className: 'rp-fold-sm' });
        var cMenu = col(menuCell, null, { className: 'rp-col-actions' });
        dt = $('#inv-register').DataTable($.extend({}, common, {
            data: [], order: [[1, 'asc']], pageLength: 25,
            columns: [
                col(tallyCell, null, { className: 'inv-td-count', visible: false }), cName, cQty, cCond, cLoc,
                col(heldByCell, function (r) { return r.HeldBy; }, { type: 'inv-natural', className: 'rp-fold-count-sm' }), cVer, cMenu
            ],
            createdRow: rowSetup(['', '', 'Qty', 'Condition', 'Location', 'Held by', 'Last verified', '']),
            drawCallback: function () { drawGroups(this.api(), locGroup); footSync(this.api(), byId('inv-register-area')); }
        }));
        outDt = $('#inv-out').DataTable($.extend({}, common, {
            data: [], order: [[1, 'asc']], orderFixed: [[0, 'asc']], paging: false, dom: 't',
            columns: [
                col(function () { return ''; }, function (r) { return holderNames[holderKey(r)] + ' ' + holderKey(r); }, { type: 'inv-natural', visible: false }),
                cName, cQty, cCond, cLoc, cVer, cMenu
            ],
            createdRow: rowSetup(['', '', 'Qty', 'Condition', 'Usual location', 'Last verified', '']),
            drawCallback: function () { drawGroups(this.api(), outGroup); }
        }));
        catDt = $('#inv-cat-table').DataTable($.extend({}, common, {
            data: [], order: [[2, 'desc']], paging: false, dom: 't',
            columns: [
                col(function (r) { return esc(r.name); }, function (r) { return r.name; }, NAT),
                col(function (r) { return r.units.toLocaleString('en-US'); }, function (r) { return r.units; }, { type: 'num', className: 'rp-num' }),
                col(function (r) { return esc(money(r.value)); }, function (r) { return r.value; }, { type: 'num', className: 'rp-num' }),
                col(function (r) { return r.share == null ? '\u2014' : r.share.toFixed(1) + '%'; }, function (r) { return r.share || 0; }, { type: 'num', className: 'rp-num' })
            ]
        }));
        return true;
    }

    /* Redrawing replaces the row the keyboard was on: note it, then put focus back. */
    function focusToken() {
        var a = document.activeElement, tr = a && a.closest && a.closest('tr[data-id]');
        if (!tr || !app.contains(tr)) { return null; }
        var sel = a.hasAttribute('data-rp-row-menu') ? '[data-rp-row-menu]' : a.hasAttribute('data-count')
            ? '[data-count="' + a.getAttribute('data-count') + '"]' : '[data-holder]';
        return { table: tr.closest('table').id, id: tr.getAttribute('data-id'), sel: sel };
    }
    function restoreFocus(t) {
        if (!t || (document.activeElement && document.activeElement !== document.body)) { return; }
        var el = document.querySelector('#' + t.table + ' tr[data-id="' + t.id + '"] ' + t.sel) ||
            byId(t.table).closest('[role="tabpanel"]');
        if (el) { el.focus({ preventScroll: true }); }
    }

    var pageLen = 25;
    function renderRegister(firstPage) {
        if (!dt) { return; }
        var tok = focusToken(), page = firstPage ? 0 : dt.page();
        var whole = state.grouped || count.on;
        dt.column(0).visible(count.on, false);
        dt.column(6).visible(state.status === 'active', false);
        dt.order.fixed(state.grouped ? { pre: [[4, 'asc']] } : { pre: [] });
        byId('inv-register-area').classList.toggle('inv-all-rows', whole);
        byId('inv-register-area').classList.toggle('rp-fold-more', count.on);
        dt.page.len(whole ? -1 : pageLen);
        nameLocations(register.rows);
        dt.clear().rows.add(register.rows).draw();
        var pages = dt.page.info().pages;
        if (page > 0 && pages > 1) { dt.page(Math.min(page, pages - 1)).draw('page'); }
        byId('inv-register-area').hidden = !register.rows.length;
        renderEmpty();
        renderBanner();
        syncCountUi();
        restoreFocus(tok);
    }
    $ && $('#inv-register').on('length.dt', function (e, s, len) { if (!state.grouped && !count.on) { pageLen = len; } });

    function renderEmpty() {
        var el = byId('inv-empty');
        el.hidden = register.rows.length > 0;
        byId('inv-count-start').disabled = state.status === 'active' && !register.rows.length;
        if (!el.hidden) {
            if (filtersActive()) {
                el.innerHTML = '<p>No ' + (state.status === 'active' ? '' : state.status + ' ') + 'items match your search and filters.</p>' +
                    '<button type="button" class="rp-btn" data-inv-clear>Clear search and filters</button>';
            } else if (state.status !== 'active') {
                el.textContent = 'No ' + state.status + ' items.';
            } else {
                el.innerHTML = '<p>Nothing on the register yet. Start with the gear the ' + orgWord + ' owns: loaner weapons, regalia, pavilions.</p>' +
                    '<button type="button" class="rp-btn rp-btn-primary" data-inv-add><i class="fas fa-plus" aria-hidden="true"></i> Add your first item</button>';
            }
        }
    }
    function renderBanner() {
        var h = [];
        if (count.on) {
            h.push('Mark each line Here or Missing. If only some of a line\u2019s units are there, leave it unmarked and fix the quantity.');
        } else if (state.status === 'removed') {
            h.push('Items the ' + orgWord + ' no longer has. The totals above count active items only.');
        } else if (state.status === 'deleted') {
            h.push('Rows deleted as mis-entries. The totals above count active items only.');
        }
        if (h.length && !count.on) { h.push('<button type="button" class="inv-link" data-inv-about>Remove or delete?</button>'); }
        if (register.total > register.rows.length) {
            h.push('<strong>Showing the first ' + register.rows.length.toLocaleString('en-US') + ' of ' + register.total.toLocaleString('en-US') +
                ' lines.</strong> Use the filters to reach the rest.');
        }
        byId('inv-banner').innerHTML = h.map(function (x) { return '<span>' + x + '</span>'; }).join('');
        byId('inv-banner').hidden = !h.length;
    }
    function renderOut() {
        if (!outDt) { return; }
        var tok = focusToken(), rows = active.rows.filter(isOut);
        holderNames = {};
        rows.forEach(function (r) { var k = holderKey(r); if (!holderNames[k]) { holderNames[k] = String(r.HeldBy).trim(); } });
        outDt.clear().rows.add(rows).draw();
        byId('inv-out-area').hidden = !rows.length;
        var el = byId('inv-out-empty');
        el.hidden = rows.length > 0;
        if (!rows.length) {
            el.innerHTML = filtersActive()
                ? '<p>Nobody is holding anything that matches your search and filters.</p><button type="button" class="rp-btn" data-inv-clear>Clear search and filters</button>'
                : '<p>Nothing is out with anyone. To lend something, open its \u22ef menu in the register and choose Hand to\u2026</p>';
        }
        restoreFocus(tok);
    }

    function setGrouped(on) {
        state.grouped = !!on;
        locGroup.collapsed = {};
        byId('inv-group').setAttribute('aria-pressed', on ? 'true' : 'false');
    }
    byId('inv-group').addEventListener('click', function () {
        setGrouped(!state.grouped);
        if (count.on) { count.autoGroup = false; saveCount(); }   // now it's the user's choice; keep it after the count
        renderRegister(true);
    });
    byId('inv-group-all').addEventListener('click', function () {
        if (Object.keys(locGroup.collapsed).length) { locGroup.collapsed = {}; }
        else { register.rows.forEach(function (r) { locGroup.collapsed[locGroup.key(r)] = 1; }); }
        dt.draw('page');
    });
    /* The table's order is the truth; the phone select shows it (blank for an order it doesn't offer). */
    $ && $('#inv-register').on('order.dt', function () { if (dt) { byId('inv-sort-m').value = (dt.order()[0] || []).slice(0, 2).join(':'); } });
    byId('inv-sort-m').addEventListener('change', function () {
        var p = this.value.split(':');
        dt.order([[Number(p[0]), p[1]]]).draw();
    });

    /* =====================================================
       Summary tab: built when it is first shown, then kept in step
       ===================================================== */
    var condChart = null;
    function summaryVisible() { return !!tabs && tabs.current() === 'inv-panel-summary'; }
    function renderSummary() {
        if (!summaryVisible()) { return; }
        var s = cfg.summary;
        byId('inv-summary-error').hidden = !!s;
        byId('inv-summary-body').hidden = !s;
        if (!s) {
            byId('inv-summary-error-text').textContent = 'The summary couldn\u2019t be loaded. ' + (cfg.summaryError || '');
            return;
        }
        var val = s.ByCategory || {}, un = s.ByCategoryUnits || {}, total = Number(s.TotalValue) || 0;
        var rows = Object.keys(val).map(function (k) {
            var v = Number(val[k]) || 0;
            return { name: catLabel(k), units: Number(un[k]) || 0, value: v, share: total > 0 ? v / total * 100 : null };
        });
        if (catDt) { catDt.clear().rows.add(rows).draw(); }
        byId('inv-cat-table').hidden = !rows.length;
        byId('inv-cat-empty').hidden = rows.length > 0;
        byId('inv-cat-units').textContent = (Number(s.TotalUnits) || 0).toLocaleString('en-US');
        byId('inv-cat-value').textContent = money(total);
        renderConditionChart(s.ByCondition || {});
    }
    var COND_COLORS = { 'new': '#2f855a', good: '#38a169', fair: '#d69e2e', poor: '#dd6b20', needs_repair: '#c53030' };
    function renderConditionChart(byCondition) {
        var host = byId('inv-chart-condition');
        // The global Highcharts is 3.0.7 (bundled in orkui.js): no .update(), no pointFormatter. Destroy and rebuild.
        if (condChart) { condChart.destroy(); condChart = null; }
        host.innerHTML = '';
        var data = COND_ORDER.map(function (k) { return { y: Number(byCondition[k]) || 0, color: COND_COLORS[k] || '#4338ca' }; });
        if (typeof Highcharts === 'undefined' || !data.some(function (p) { return p.y > 0; })) {
            host.innerHTML = '<div class="inv-empty">' + (typeof Highcharts === 'undefined' ? 'The chart couldn\u2019t be loaded.' : 'No active items to chart.') + '</div>';
            return;
        }
        var dark = document.documentElement.getAttribute('data-theme') === 'dark';
        var text = dark ? '#cbd5e0' : '#4a5568', line = dark ? '#4a5568' : '#e2e8f0';
        var tip = { style: { color: dark ? '#e2e8f0' : '#333333' },
            formatter: function () { return '<b>' + esc(this.x) + '</b><br/>Units: <b>' + (Number(this.y) || 0).toLocaleString('en-US') + '</b>'; } };
        if (dark) { tip.backgroundColor = '#1e293b'; tip.borderColor = '#334155'; }
        condChart = new Highcharts.Chart({
            chart: { renderTo: host, type: 'column', backgroundColor: 'transparent', style: { fontFamily: 'inherit' } },
            title: { text: null },
            xAxis: { categories: COND_ORDER.map(condLabel), lineColor: line, tickColor: line, labels: { style: { color: text, fontSize: '12px' } } },
            yAxis: { title: { text: null }, gridLineColor: line, allowDecimals: false, min: 0, labels: { style: { color: text, fontSize: '12px' } } },
            plotOptions: { column: { borderRadius: 2, borderWidth: 0, pointPadding: 0.05, groupPadding: 0.08,
                dataLabels: { enabled: true, color: text, formatter: function () { return this.y ? this.y.toLocaleString('en-US') : ''; } } } },
            series: [{ name: 'Units', data: data }],
            legend: { enabled: false }, credits: { enabled: false }, exporting: { enabled: false }, tooltip: tip
        });
    }
    RpToolpage.onWidthChange(renderSummary);
    new MutationObserver(renderSummary).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });

    /* =====================================================
       Form dialogs: RpModal plus inline errors and an unsaved-changes guard
       ===================================================== */
    function fieldErrors(root) {
        function clearWrap(w) {
            w.classList.remove('rp-has-err');
            each(w.querySelectorAll('[aria-invalid]'), function (c) { c.removeAttribute('aria-invalid'); });
        }
        var fe = root.querySelector('[data-err="_form"]');
        var api = {
            clear: function () { each(root.querySelectorAll('.rp-has-err'), clearWrap); fe.textContent = ''; fe.style.display = 'none'; },
            form: function (msg) { fe.textContent = msg; fe.style.display = 'block'; },
            mark: function (name, msg) {
                var el = root.querySelector('[data-err="' + name + '"]'), w = el.closest('.rp-field');
                if (msg) { el.textContent = msg; }
                if (!el.id) { el.id = 'inv-err-' + root.id + '-' + name; }
                w.classList.add('rp-has-err');
                each(w.querySelectorAll('.rp-input, .rp-select, .rp-textarea'), function (c) {
                    c.setAttribute('aria-invalid', 'true'); c.setAttribute('aria-describedby', el.id);
                });
            },
            /* True when something is marked; focus goes to the first marked field. */
            focusFirst: function () {
                var w = root.querySelector('.rp-has-err');
                if (!w) { return false; }
                var c = Array.prototype.filter.call(w.querySelectorAll('.rp-input, .rp-select, .rp-textarea'), function (x) { return x.type !== 'hidden' && x.offsetParent; })[0];
                if (c) { c.focus(); }
                return true;
            }
        };
        function onEdit(e) {
            var w = e.target.closest('.rp-has-err');
            if (w) { clearWrap(w); }
            fe.textContent = ''; fe.style.display = 'none';
        }
        root.addEventListener('input', onEdit);
        root.addEventListener('change', onEdit);
        return api;
    }
    function formModal(ovId, focusSel, onClose) {
        var ov = byId(ovId), form = ov.querySelector('form'), snap = '', btn = form.querySelector('[type="submit"]');
        function dump() { return new URLSearchParams(new FormData(form)).toString(); }
        var m = { form: form, btn: btn, err: fieldErrors(form), saving: false,
            snapshot: function () { snap = dump(); } };
        var modal = RpModal.attach(ov, {
            initialFocus: focusSel, onClose: onClose,
            beforeClose: function (why) {
                if (m.saving) { return false; }
                if (why === 'button' || dump() === snap) { return true; }
                if (why === 'escape') {
                    RpModal.confirm({ title: 'Discard what you\u2019ve entered?', body: 'Nothing has been saved yet.', confirmLabel: 'Discard', cancelLabel: 'Keep editing',
                        danger: true, onConfirm: function () { modal.close(); } });
                }
                return false;   // a stray backdrop click never throws away a half-filled form
            }
        });
        m.open = function () { m.err.clear(); m.snapshot(); modal.open(); };
        m.close = function () { modal.close(); };
        /* POST with the button locked; ok(detail, json) on success, inline error otherwise. */
        m.submit = function (action, data, ok, failMsg) {
            m.saving = true; btn.disabled = true;
            function done() { m.saving = false; btn.disabled = false; }
            postForm(action, data).then(function (j) {
                done();
                if (j.status === 0) { m.close(); ok(j.detail || {}); refreshAll(); }
                else { m.err.form(errText(j, failMsg)); }
            }, function () { done(); m.err.form(NET_MSG); refreshAll(); });
        };
        return m;
    }

    /* =====================================================
       Dropdowns: one keyboard-driven kn-ac-results combobox, used for
       players (scoped server search) and locations (known locations)
       ===================================================== */
    var acOpen = null;
    function combo(o) {
        var input = o.input, list = o.list, items = [], idx = -1, timer = null, seq = 0;
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', o.label);
        input.setAttribute('role', 'combobox'); input.setAttribute('autocomplete', 'off');
        input.setAttribute('aria-autocomplete', 'list'); input.setAttribute('aria-controls', list.id); input.setAttribute('aria-expanded', 'false');
        function isOpen() { return list.classList.contains('kn-ac-open'); }
        function place() { window.tnPositionAcFixed(input, list); }
        function close() {
            clearTimeout(timer); seq++; items = []; idx = -1;
            list.classList.remove('kn-ac-open'); list.innerHTML = '';
            input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant');
            if (acOpen === api) { acOpen = null; }
        }
        function open(html) {
            list.innerHTML = html; list.classList.add('kn-ac-open'); input.setAttribute('aria-expanded', 'true');
            acOpen = api; place();
        }
        function show(rows) {
            items = rows; idx = -1; input.removeAttribute('aria-activedescendant');
            if (!rows.length) { if (o.empty) { open('<div class="kn-ac-item inv-ac-empty">' + esc(o.empty) + '</div>'); } else { close(); } return; }
            open(rows.map(function (r, i) {
                return '<div class="kn-ac-item" role="option" aria-selected="false" id="' + list.id + '-' + i + '" data-i="' + i + '">' + o.render(r) + '</div>';
            }).join(''));
        }
        function run(force) {
            clearTimeout(timer);
            var term = input.value.trim(), my = ++seq;
            if (!force && term.length < o.min) { close(); return; }
            timer = setTimeout(function () {
                Promise.resolve(o.source(force ? '' : term)).then(function (rows) {
                    if (my === seq && document.activeElement === input) { show(rows); }
                }, function () {
                    if (my === seq && document.activeElement === input) { items = []; open('<div class="kn-ac-item inv-ac-empty">Search isn\u2019t answering. You can still type a name.</div>'); }
                });
            }, o.delay);
        }
        function move(to) {
            var els = list.querySelectorAll('[role="option"]');
            if (!els.length) { return; }
            if (idx >= 0) { els[idx].classList.remove('kn-ac-focused'); els[idx].setAttribute('aria-selected', 'false'); }
            idx = (to + els.length) % els.length;
            els[idx].classList.add('kn-ac-focused'); els[idx].setAttribute('aria-selected', 'true');
            els[idx].scrollIntoView({ block: 'nearest' });
            input.setAttribute('aria-activedescendant', els[idx].id);
        }
        function pick(i) { var r = items[i]; close(); if (r !== undefined) { o.pick(r); } }
        input.addEventListener('input', function () { if (o.onType) { o.onType(); } run(false); });
        if (o.browse) { input.addEventListener('click', function () { if (!isOpen()) { run(true); } }); }
        input.addEventListener('blur', close);
        input.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown') { e.preventDefault(); if (isOpen()) { move(idx + 1); } else if (o.browse) { run(true); } else { run(false); } }
            else if (e.key === 'ArrowUp' && isOpen()) { e.preventDefault(); move(idx < 0 ? -1 : idx - 1); }
            else if (e.key === 'Enter' && isOpen() && idx >= 0) { e.preventDefault(); pick(idx); }
            else if (e.key === 'Escape' && isOpen()) { e.preventDefault(); e.stopPropagation(); close(); }   // only the list, not the dialog
        });
        list.addEventListener('mousedown', function (e) { e.preventDefault(); });   // keep focus, or blur eats the click
        list.addEventListener('click', function (e) { var el = e.target.closest('[data-i]'); if (el) { pick(Number(el.getAttribute('data-i'))); } });
        var api = { close: close, place: place, list: list };
        return api;
    }
    window.addEventListener('scroll', function (e) { if (acOpen && e.target !== acOpen.list) { acOpen.place(); } }, true);
    window.addEventListener('resize', function () { if (acOpen) { acOpen.place(); } });

    /* Player search, scoped to this register's kingdom (a park's register uses its kingdom). */
    function playerCombo(input, idEl, list, onLink) {
        function meta(p) { return (p.KAbbr || '') + (p.PAbbr ? ':' + p.PAbbr : ''); }
        return combo({
            input: input, list: list, min: 2, delay: 250, empty: 'No players found', label: 'Players',
            onType: function () { idEl.value = '0'; onLink(''); },   // typing makes it free text again
            source: function (term) {
                return fetch(cfg.uir + 'KingdomAjax/playersearch/' + cfg.kingdomId + '&scope=own&include_inactive=1&q=' + encodeURIComponent(term), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); }).then(function (d) { return Array.isArray(d) ? d : []; });
            },
            render: function (p) {
                return esc(p.Persona) + ' <span class="inv-ac-meta">(' + esc(meta(p)) + ')' + (Number(p.Active) === 0 ? ', inactive' : '') + '</span>';
            },
            pick: function (p) {
                input.value = p.Persona || ''; idEl.value = String(Number(p.MundaneId) || 0);
                input.dispatchEvent(new Event('change', { bubbles: true }));
                onLink(input.value + (meta(p) ? ' (' + meta(p) + ')' : ''));
            }
        });
    }
    /* Location: pick a known one or type a new one; warn when a new one is nearly an old one. */
    function squash(s) { return normKey(s).replace(/[^a-z0-9]+/g, ''); }
    function nearDuplicate(v) {
        v = v.trim();
        if (!v || locations.indexOf(v) !== -1) { return ''; }
        var k = squash(v);
        return k ? (locations.filter(function (l) { return squash(l) === k; })[0] || '') : '';
    }
    function locationCombo(input, list, dupeEl) {
        function check() {
            var d = nearDuplicate(input.value);
            dupeEl.hidden = !d;
            dupeEl.innerHTML = d ? 'You already use ' + esc(quoted(d)) + '. <button type="button" class="inv-link">Use that</button>' : '';
        }
        combo({
            input: input, list: list, min: 1, delay: 0, browse: true, label: 'Known locations', render: esc,
            source: function (term) { var k = normKey(term); return locations.filter(function (l) { return normKey(l).indexOf(k) !== -1; }).slice(0, 50); },
            pick: function (l) { input.value = l; input.dispatchEvent(new Event('change', { bubbles: true })); }
        });
        input.addEventListener('input', check);
        input.addEventListener('change', check);
        dupeEl.addEventListener('mousedown', function (e) { e.preventDefault(); });
        dupeEl.addEventListener('click', function (e) {
            if (!e.target.closest('button')) { return; }
            input.value = nearDuplicate(input.value) || input.value; check(); input.focus();
        });
        return { check: check };
    }

    /* =====================================================
       Add / Edit
       ===================================================== */
    var editId = '', loadedQty = null, loadedVersion = '';   // '' = adding; a failed load can never turn into an add
    var acqInput = byId('inv-i-acquired'), heldBy = byId('inv-i-heldby'), heldById = byId('inv-i-heldby-player-id');
    var fpOpts = { dateFormat: 'Y-m-d', altInput: true, altFormat: 'M j, Y', allowInput: false };
    var fpAcq = window.flatpickr ? flatpickr(acqInput, fpOpts) : null;
    var itemModal = formModal('inv-item-overlay', '#inv-i-name', function () { editId = ''; });
    function setLinked(label) {
        byId('inv-i-heldby-chip').hidden = !label;
        byId('inv-i-heldby-chip-label').textContent = label || '';
    }
    playerCombo(heldBy, heldById, byId('inv-i-heldby-results'), setLinked);
    var itemLoc = locationCombo(byId('inv-i-location'), byId('inv-i-location-results'), byId('inv-i-location-dupe'));
    byId('inv-i-heldby-unlink').addEventListener('click', function () { heldById.value = '0'; setLinked(''); heldBy.focus(); });
    function setCondition(c) {
        byId('inv-i-condition').value = c || 'good';
        each(byId('inv-i-cond-seg').querySelectorAll('button'), function (b) {
            var on = b.getAttribute('data-cond') === byId('inv-i-condition').value;
            b.classList.toggle('rp-seg-on', on); b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }
    byId('inv-i-cond-seg').addEventListener('click', function (e) { var b = e.target.closest('button[data-cond]'); if (b) { setCondition(b.getAttribute('data-cond')); } });
    function qtyLowered() { return !!editId && loadedQty !== null && parseInt(byId('inv-i-quantity').value, 10) < loadedQty; }
    function syncChangeNote() { byId('inv-i-change-note-field').hidden = !qtyLowered(); }
    byId('inv-i-quantity').addEventListener('input', syncChangeNote);
    function fillItem(e) {
        itemModal.form.reset();
        byId('inv-i-name').value = e.name || '';
        byId('inv-i-category').value = e.category || '';
        byId('inv-i-quantity').value = e.quantity != null ? e.quantity : 1;
        byId('inv-i-unit-value').value = e.unit_value != null && e.unit_value !== '' ? Number(e.unit_value).toFixed(2) : '';
        byId('inv-i-location').value = e.location || '';
        byId('inv-i-notes').value = e.notes || '';
        heldBy.value = e.held_by || '';
        heldById.value = String(parseInt(e.held_by_player_id, 10) || 0);
        setLinked(heldById.value !== '0' ? (e.held_by_player_label || e.held_by || '') : '');
        setCondition(e.condition);
        var d = String(e.acquired_date || '').slice(0, 10);
        if (fpAcq) { if (d) { fpAcq.setDate(d, false); } else { fpAcq.clear(false); } } else { acqInput.value = d; }
        syncChangeNote();
        itemLoc.check();
    }
    function openAdd() {
        editId = ''; loadedQty = null;
        fillItem({});
        byId('inv-item-title').textContent = 'Add item';
        itemModal.btn.textContent = 'Add item'; itemModal.btn.disabled = false;
        itemModal.open();
    }
    function openEdit(id) {
        var key = editId = String(id);
        loadedQty = null;
        fillItem({});
        byId('inv-item-title').textContent = 'Edit ' + ((rowsById[id] || {}).Name || 'item');
        itemModal.btn.textContent = 'Loading\u2026'; itemModal.btn.disabled = true;
        itemModal.open();
        getJson('getitem&id=' + encodeURIComponent(id)).then(function (d) {
            if (editId !== key) { return; }   // closed, or another item opened meanwhile
            loadedQty = parseInt(d.quantity, 10);
            if (isNaN(loadedQty)) { loadedQty = null; }
            loadedVersion = d.version || '';   // the server refuses the save if the item changed since
            fillItem(d);
            itemModal.snapshot();
            itemModal.btn.textContent = 'Save changes'; itemModal.btn.disabled = false;
        }, function (e) {
            if (editId !== key) { return; }
            itemModal.btn.textContent = 'Save changes';   // stays disabled
            itemModal.err.form('This item couldn\u2019t be loaded. ' + e.message + ' Close this and try again.');
        });
    }
    itemModal.form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (itemModal.btn.disabled) { return; }
        var err = itemModal.err, isEdit = !!editId;
        err.clear();
        var uv = byId('inv-i-unit-value');
        var data = {
            name: byId('inv-i-name').value.trim(), category: byId('inv-i-category').value, quantity: byId('inv-i-quantity').value,
            condition: byId('inv-i-condition').value, unit_value: uv.value || '0', location: byId('inv-i-location').value.trim(),
            held_by: heldBy.value.trim(), held_by_player_id: heldById.value || '0', acquired_date: acqInput.value, notes: byId('inv-i-notes').value
        };
        if (!data.name) { err.mark('name'); }
        if (!/^\d+$/.test(data.quantity) || Number(data.quantity) < 1) { err.mark('quantity', 'Enter a whole number, 1 or more.'); }
        if (!data.category) { err.mark('category'); }
        if (!uv.validity.valid && uv.validity.badInput || Number(data.unit_value) < 0) { err.mark('unit_value'); }
        if (isEdit) {
            data.id = editId;
            data.expected_version = loadedVersion;
            data.change_note = qtyLowered() ? byId('inv-i-change-note').value.trim() : '';
            if (qtyLowered() && !data.change_note) { err.mark('change_note'); }
        }
        if (err.focusFirst()) { return; }
        itemModal.submit(isEdit ? 'edititem' : 'additem', data, function () {
            loadLocations();
            toast((isEdit ? 'Saved ' : 'Added ') + quoted(data.name));
        }, 'This item couldn\u2019t be saved.');
    });

    /* =====================================================
       Remove / restore / delete / undelete / split
       ===================================================== */
    var remRow = {}, remQty = 1;
    var fpRem = window.flatpickr ? flatpickr(byId('inv-r-date'), Object.assign({ maxDate: 'today' }, fpOpts)) : null;
    var remModal = formModal('inv-remove-overlay', '#inv-r-reason');
    function remUnits() { var u = parseInt(byId('inv-r-units').value, 10); return remQty < 2 ? 1 : (u >= 1 && u <= remQty ? u : remQty); }
    function syncRemove() {
        var sold = byId('inv-r-reason').value === 'sold', u = remUnits(), each1 = Number(remRow.UnitValue) || 0;
        byId('inv-r-value-opt').textContent = sold ? '(required)' : '(optional)';
        byId('inv-r-treasury').hidden = !sold;
        byId('inv-r-treasury-fields').hidden = !(sold && byId('inv-r-rec').checked);
        byId('inv-r-book').textContent = 'Book value ' + money(u * each1) + ' (' + u + ' \u00d7 ' + money(each1) + ').' +
            (u < remQty ? ' Enter proceeds for the units being removed only.' : '');
    }
    ['inv-r-reason', 'inv-r-rec'].forEach(function (id) { byId(id).addEventListener('change', syncRemove); });
    byId('inv-r-units').addEventListener('input', syncRemove);
    function openRemove(id) {
        remRow = rowsById[id] || {}; remQty = Math.max(1, units(remRow));
        remModal.form.reset();
        byId('inv-remove-title').textContent = 'Remove ' + quoted(remRow.Name) + ' from inventory';
        if (fpRem) { fpRem.setDate(todayYmd(), false); } else { byId('inv-r-date').value = todayYmd(); }
        byId('inv-r-units').max = remQty; byId('inv-r-units').value = remQty;
        byId('inv-r-units-hint').textContent = 'Of ' + remQty + '. If you remove fewer, the rest stay active.';
        byId('inv-r-units-field').hidden = remQty < 2;
        syncRemove();
        remModal.open();
    }
    remModal.form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (remModal.btn.disabled) { return; }
        var err = remModal.err, row = remRow, n = remQty < 2 ? 1 : Number(byId('inv-r-units').value);
        err.clear();
        var data = { id: row.Id, removal_reason: byId('inv-r-reason').value, removal_note: byId('inv-r-note').value, units: n,
            disposal_date: byId('inv-r-date').value || todayYmd(), disposal_value: byId('inv-r-value').value.trim(), disposed_to: byId('inv-r-to').value.trim() };
        var got = Number(data.disposal_value), sold = data.removal_reason === 'sold';
        if (!data.removal_reason) { err.mark('removal_reason'); }
        if (!(n >= 1 && n <= remQty) || n % 1) { err.mark('units', 'Enter a whole number from 1 to ' + remQty + '.'); }
        if (data.disposal_date > todayYmd()) { err.mark('disposal_date'); }
        if (byId('inv-r-value').validity.badInput || !(got >= 0)) { err.mark('disposal_value', 'Enter an amount of 0 or more.'); }
        else if (sold && !(got > 0)) { err.mark('disposal_value', 'Enter the sale price.'); }
        if (sold && byId('inv-r-rec').checked) {
            data.record_treasury = '1';
            data.treasury_category = byId('inv-r-tcat').value || 'income_other';
            data.treasury_method = byId('inv-r-tmethod').value;
            if (!data.treasury_method) { err.mark('treasury_method'); }
        }
        if (err.focusFirst()) { return; }
        var view = { label: 'View', fn: function () { tabs.show('inv-panel-register'); setStatus('removed'); } };
        remModal.submit('removeitem', data, function () {
            if (n >= units(row)) {
                toast('Moved ' + quoted(row.Name) + ' to Removed.', { actions: [
                    { label: 'Undo', fn: function () { undoPost('restoreitem', { id: row.Id }, 'The removal couldn\u2019t be undone.', warnTreasury); } }, view] });
            } else { toast('Removed ' + n + ' of ' + quoted(row.Name) + '.', { actions: [view] }); }
        }, 'This item couldn\u2019t be removed.');
    });
    /* Restoring never reverses the Treasury entry a sale posted: say so and leave it up. Returns a function that takes it down. */
    function warnTreasury(d) {
        var te = Number((d || {}).TreasuryEntryId) || 0;
        if (te > 0) {
            return toast('This item\u2019s sale was recorded in Treasury (entry #' + te + '). Restoring it did not reverse that entry; adjust Treasury if needed.',
                { warn: true, sticky: true, link: { label: 'Open Treasury', href: treasuryUrl } });
        }
        return function () {};
    }
    function simplePost(action, data, failMsg, ok) {
        postForm(action, data).then(function (j) {
            if (j.status === 0) { refreshAll(); ok(j.detail || {}); }
            else { toast(failMsg + ' ' + errText(j, ''), { warn: true, sticky: true }); }
        }, function () { refreshAll(); toast(NET_MSG, { warn: true, sticky: true }); });
    }
    function restoreItem(id) {
        var r = rowsById[id] || {};
        RpModal.confirm({ title: 'Restore ' + quoted(r.Name) + '?', body: 'It goes back to active inventory and its removal details are cleared.', confirmLabel: 'Restore',
            onConfirm: function () {
                simplePost('restoreitem', { id: id }, 'This item couldn\u2019t be restored.', function (d) {
                    // Undo removes it again with the same details and the same Treasury entry; it never posts a second one.
                    var again = { id: id, removal_reason: r.RemovalReason || '', removal_note: r.RemovalNote || '', units: units(r) || 1,
                        disposal_date: String(r.DisposalDate || r.RemovedAt || '').slice(0, 10),
                        disposal_value: Number(r.DisposalValue) > 0 ? String(r.DisposalValue) : '', disposed_to: r.DisposedTo || '',
                        relink_treasury_entry_id: Number(d.TreasuryEntryId) || 0 };
                    var clearWarning = function () {};
                    toast('Restored ' + quoted(r.Name) + '.', { actions: [{ label: 'Undo', fn: function () { undoPost('removeitem', again, 'The restore couldn\u2019t be undone.', clearWarning); } }] });
                    clearWarning = warnTreasury(d);
                });
            } });
    }
    function undeleteItem(id) {
        var name = (rowsById[id] || {}).Name;
        simplePost('undeleteitem', { id: id }, 'This record couldn\u2019t be undeleted.', function () { toast('Undeleted ' + quoted(name) + '.'); });
    }
    var delModal = formModal('inv-delete-overlay', '#inv-d-note'), delId = '';
    function openDelete(id) {
        delId = String(id);
        delModal.form.reset();
        byId('inv-delete-title').textContent = 'Delete the record for ' + quoted((rowsById[id] || {}).Name) + '?';
        delModal.open();
    }
    delModal.form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (delModal.btn.disabled) { return; }
        var id = delId, name = (rowsById[id] || {}).Name, note = byId('inv-d-note').value.trim();
        delModal.err.clear();
        if (!note) { delModal.err.mark('delete_note'); }
        if (delModal.err.focusFirst()) { return; }
        delModal.submit('deleteitem', { id: id, delete_note: note }, function () {
            toast('Deleted ' + quoted(name) + '.', { actions: [
                { label: 'Undo', fn: function () { undoPost('undeleteitem', { id: id }, 'The delete couldn\u2019t be undone.', function () { toast('Undeleted ' + quoted(name) + '.'); }); } }] });
        }, 'This record couldn\u2019t be deleted.');
    });
    var splitModal = formModal('inv-split-overlay', '#inv-s-units'), splitRow = {};
    function openSplit(id) {
        splitRow = rowsById[id] || {};
        var max = units(splitRow) - 1;
        splitModal.form.reset();
        byId('inv-split-title').textContent = 'Split ' + quoted(splitRow.Name);
        byId('inv-s-intro').textContent = 'This line has ' + (max + 1) + ' units. Move some to their own line when they need a different location or condition. Lines can\u2019t be merged again.';
        byId('inv-s-hint').textContent = 'From 1 to ' + max + '.';
        byId('inv-s-units').max = max; byId('inv-s-units').value = 1;
        splitModal.open();
    }
    splitModal.form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (splitModal.btn.disabled) { return; }
        var max = units(splitRow) - 1, n = Number(byId('inv-s-units').value), name = splitRow.Name;
        splitModal.err.clear();
        if (!(n >= 1 && n <= max) || n % 1) { splitModal.err.mark('units', 'Enter a whole number from 1 to ' + max + '.'); }
        if (splitModal.err.focusFirst()) { return; }
        splitModal.submit('splititem', { id: splitRow.Id, units: n }, function () {
            toast('Moved ' + plural(n, 'unit') + ' of ' + quoted(name) + ' to a new line.');
        }, 'This item couldn\u2019t be split.');
    });

    /* =====================================================
       Hand to… / Return. One server action, so a partial hand-over (the units move to their
       own line) either fully happens or not at all.
       ===================================================== */
    var popEl = byId('inv-pop'), popForm = byId('inv-pop-form'), popBtn = byId('inv-pop-save');
    var popErr = fieldErrors(popForm), pop = null;
    var pPerson = byId('inv-p-person'), pPersonId = byId('inv-p-person-id'), pUnits = byId('inv-p-units'), pLoc = byId('inv-p-loc');
    function popLinked(label) {
        byId('inv-p-linked').hidden = !label;
        byId('inv-p-linked').textContent = label ? 'Linked to ' + label : '';
    }
    playerCombo(pPerson, pPersonId, byId('inv-p-person-results'), popLinked);
    var popLoc = locationCombo(pLoc, byId('inv-p-loc-results'), byId('inv-p-loc-dupe'));

    function placePop() {
        if (!pop) { return; }
        var t = document.contains(pop.trigger) ? pop.trigger : null;
        if (!t) { return; }
        var r = t.getBoundingClientRect(), w = popEl.offsetWidth, h = popEl.offsetHeight, seg = RpToolpage.segmentOf(r);
        var top = r.bottom + 6;
        if (top + h > window.innerHeight - 8 && r.top - h - 6 >= 8) { top = r.top - h - 6; }
        else if (top + h > window.innerHeight - 8) { top = Math.max(8, window.innerHeight - 8 - h); }   // short window: stay in view
        popEl.style.left = Math.round(Math.max(seg.left + 8, Math.min(r.right - w, seg.right - w - 8)) + window.pageXOffset) + 'px';
        popEl.style.top = Math.round(top + window.pageYOffset) + 'px';
    }
    function openPop(id, mode, trigger) {
        var r = rowsById[id];
        if (!r) { return; }
        closePop(false);
        var q = units(r);
        pop = { id: r.Id, version: r.Version, mode: mode, qty: q, name: r.Name, holder: r.HeldBy, trigger: trigger, busy: false };
        popForm.reset(); popErr.clear(); popLinked('');
        pPersonId.value = '0'; pUnits.max = q; pUnits.value = q;
        pLoc.value = mode === 'return' ? (r.Location || '') : '';
        popLoc.check();
        byId('inv-pop-title').textContent = mode === 'hand' ? 'Hand ' + quoted(r.Name) + ' to\u2026' : 'Return ' + quoted(r.Name) + ' from ' + r.HeldBy;
        byId('inv-p-person-field').hidden = mode !== 'hand';
        byId('inv-p-loc-field').hidden = mode !== 'return';
        byId('inv-p-units-field').hidden = q < 2;
        byId('inv-p-units-hint').textContent = 'Of ' + q + '. ' + (mode === 'hand' ? 'Handing over fewer moves them to their own line.' : 'Returning fewer moves them to their own line.');
        popBtn.disabled = false; popBtn.textContent = mode === 'hand' ? 'Hand over' : 'Return';
        popEl.hidden = false;
        placePop();
        (mode === 'hand' ? pPerson : (q >= 2 ? pUnits : popBtn)).focus({ preventScroll: true });
    }
    function closePop(refocus) {
        if (!pop || pop.busy) { return; }
        var p = pop;
        pop = null;
        popEl.hidden = true;
        if (refocus) {
            var t = document.contains(p.trigger) ? p.trigger : app.querySelector('tr[data-id="' + p.id + '"] [data-rp-row-menu]');
            if (t) { t.focus(); }
        }
    }
    function popDirty() { return !!pop && (pPerson.value.trim() !== '' || String(pUnits.value) !== String(pop.qty) || pLoc.value !== ((rowsById[pop.id] || {}).Location || '') && pop.mode === 'return'); }
    byId('inv-pop-cancel').addEventListener('click', function () { closePop(true); });
    popEl.addEventListener('keydown', function (e) {
        if (e.defaultPrevented) { return; }
        if (e.key === 'Escape') { e.preventDefault(); closePop(true); }
        else if (e.key === 'Tab') {
            var f = Array.prototype.filter.call(popEl.querySelectorAll('input:not([type="hidden"]), button'), function (x) { return !x.disabled && x.offsetParent; });
            var i = f.indexOf(document.activeElement);
            if (e.shiftKey ? i <= 0 : i === f.length - 1) { e.preventDefault(); f[e.shiftKey ? f.length - 1 : 0].focus(); }
        }
    });
    document.addEventListener('mousedown', function (e) {
        if (pop && !popEl.contains(e.target) && !toastRegion.contains(e.target) && !popDirty()) { closePop(false); }
    });
    window.addEventListener('resize', placePop);
    // Folding reflows the rows, so bring the item back into view with its half-filled popover.
    RpToolpage.onWidthChange(function () {
        if (!pop || !document.contains(pop.trigger)) { return; }
        pop.trigger.scrollIntoView({ block: 'center' });   // clear of the site bar
        placePop();
    });

    popForm.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (!pop || pop.busy || popBtn.disabled) { return; }
        var p = pop, n = p.qty < 2 ? p.qty : Number(pUnits.value);
        popErr.clear();
        if (p.mode === 'hand' && !pPerson.value.trim()) { popErr.mark('person'); }
        if (!(n >= 1 && n <= p.qty) || n % 1) { popErr.mark('units', 'Enter a whole number from 1 to ' + p.qty + '.'); }
        if (popErr.focusFirst()) { return; }
        var change = p.mode === 'hand'
            ? { held_by: pPerson.value.trim(), held_by_player_id: pPersonId.value || '0' }
            : { held_by: '', held_by_player_id: 0, location: pLoc.value.trim() };
        var label = popBtn.textContent;
        function busy(on) { p.busy = on; popBtn.disabled = on; popBtn.textContent = on ? 'Saving\u2026' : label; }
        function fail(msg) { busy(false); popErr.form(msg); placePop(); refreshAll(); }
        var data = { id: p.id, units: n, expected_quantity: p.qty, expected_version: p.version };
        Object.keys(change).forEach(function (k) { data[k] = change[k]; });
        busy(true);
        postForm('handover', data).then(function (j) {
            if (j.status !== 0) { fail('Nothing was changed. ' + errText(j, 'The server refused the change.')); return; }
            busy(false); closePop(true);
            var what = (n > 1 || p.qty > 1 ? n + ' \u00d7 ' : '') + quoted(p.name);
            // Undo puts back only what a hand-over writes. None for a split (it can't be merged back) or for a repeat
            // of a hand-over that had already gone through: Before is missing, as there is nothing to go back to.
            var before = (j.detail || {}).Before;
            var opts = n === p.qty && before ? { actions: [{ label: 'Undo', fn: function () {
                undoPost('handover', { id: p.id, units: n, expected_quantity: n, expected_version: j.detail.Version, held_by: before.held_by || '',
                    held_by_player_id: Number(before.held_by_player_id) || 0, location: before.location || '' }, 'That couldn\u2019t be undone.');
            } }] } : {};
            toast(p.mode === 'hand' ? 'Handed ' + what + ' to ' + change.held_by + '.' : 'Returned ' + what + ' from ' + p.holder + '.', opts);
            refreshAll(); loadLocations();
        }, function () {
            // A repeat can't split twice: the server refuses it once the quantity has changed.
            fail((p.mode === 'hand' ? 'The hand-over' : 'The return') + ' wasn\u2019t confirmed. The server didn\u2019t answer. It\u2019s safe to try again.');
        });
    });

    /* =====================================================
       Count mode: mark lines Here / Missing, then stamp the Here lines as verified.
       Marks survive filter changes, refreshes and a page reload (this tab, one day).
       ===================================================== */
    var count = { on: false, marks: {}, busy: false, autoGroup: false };   // autoGroup: the count turned grouping on
    var COUNT_KEY = 'inv-count-' + cfg.ownerType + '-' + cfg.ownerId;
    function saveCount() {
        try {
            if (count.on) { sessionStorage.setItem(COUNT_KEY, JSON.stringify({ t: Date.now(), marks: count.marks, grouped: state.grouped, autoGroup: count.autoGroup })); }
            else { sessionStorage.removeItem(COUNT_KEY); }
        } catch (e) { /* private mode: the count just won't survive a reload */ }
    }
    function countStats() {
        var all = Object.keys(count.marks).length;
        var shown = active.rows.filter(function (r) { return count.marks[r.Id]; }).length;
        return { total: active.rows.length, shown: shown, all: all, elsewhere: all - shown };
    }
    function syncCountUi() {
        var c = countStats();
        var txt = c.shown + ' of ' + c.total + ' counted' + (c.elsewhere ? ', plus ' + c.elsewhere + ' outside these filters' : '');
        each(document.querySelectorAll('.inv-count-text'), function (el) { if (el.textContent !== txt) { el.textContent = txt; } });
        each(document.querySelectorAll('[data-count-finish]'), function (b) { b.disabled = !c.all || count.busy; });
        byId('inv-count-bar').hidden = !count.on;
        byId('inv-sticky').hidden = count.on;
        byId('inv-sticky-count').hidden = !count.on;
        byId('inv-count-start').hidden = count.on;
    }
    function startCount() {
        tabs.show('inv-panel-register');
        if (count.on) { return; }
        count.on = true;
        count.autoGroup = !state.grouped;   // people count a place at a time
        setGrouped(true);
        saveCount();
        if (state.status !== 'active') { setStatus('active'); } else { renderRegister(true); }
        syncCountUi();
    }
    function endCount() {
        count.on = false; count.marks = {};
        if (count.autoGroup) { count.autoGroup = false; setGrouped(false); }
        saveCount(); renderRegister(true);
    }
    function stopCount(then) {
        function go() { endCount(); if (typeof then === 'function') { then(); } }
        var n = Object.keys(count.marks).length;
        if (!n) { go(); return; }
        RpModal.confirm({ title: 'Stop counting?', body: 'Your ' + plural(n, 'mark') + ' will be thrown away and nothing will be verified.',
            confirmLabel: 'Stop counting', cancelLabel: 'Keep counting', danger: true, onConfirm: go });
    }
    function mark(btn, r) {
        var v = btn.getAttribute('data-count');
        if ((count.marks[r.Id] || {}).v === v) { delete count.marks[r.Id]; } else { count.marks[r.Id] = { v: v, name: r.Name }; }
        each(btn.parentNode.querySelectorAll('button'), function (b) {
            b.setAttribute('aria-pressed', (count.marks[r.Id] || {}).v === b.getAttribute('data-count') ? 'true' : 'false');
        });
        saveCount();
        syncCountUi();
    }
    function finishCount() {
        var here = [], missing = [], c = countStats();
        Object.keys(count.marks).forEach(function (id) { (count.marks[id].v === 'here' ? here : missing).push(id); });
        var names = missing.map(function (id) { return count.marks[id].name; });
        var left = c.total - c.shown;
        var html = '<p style="margin-top:0">' + (here.length ? 'Mark <strong>' + plural(here.length, 'line') + '</strong> as verified today.' : 'Nothing is marked Here, so nothing will be verified.') + '</p>' +
            (missing.length ? '<p><strong>Missing:</strong> ' + esc(names.slice(0, 20).join(', ')) + (names.length > 20 ? ' and ' + (names.length - 20) + ' more' : '') + '. These aren\u2019t changed.</p>' : '') +
            (left > 0 ? '<p>' + plural(left, 'line') + ' not counted; ' + (left === 1 ? 'it keeps its' : 'they keep their') + ' last verified date.</p>' : '');
        RpModal.confirm({ title: 'Finish this count?', bodyHtml: html, confirmLabel: 'Finish', cancelLabel: 'Keep counting', onConfirm: function () { sendCount(here, names); } });
    }
    function sendCount(ids, missing) {
        var done = 0, sent = 0;
        count.busy = true; syncCountUi();
        function next() {
            var part = ids.slice(sent, sent + 500);   // the server takes 500 at a time
            if (!part.length) { return Promise.resolve(); }
            return postForm('verifyitems', { ids: part.join(',') }).then(function (j) {
                if (j.status !== 0) { throw new Error(errText(j, 'The server refused the count.')); }
                done += Number((j.detail || {}).Count) || 0;
                sent += part.length;
                part.forEach(function (id) { delete count.marks[id]; });
                return next();
            }, function () { throw new Error('The server didn\u2019t answer.'); });
        }
        next().then(function () {
            count.busy = false;
            endCount(); refreshAll();
            var gone = ids.length - done;
            var msg = (ids.length ? 'Verified ' + plural(done, 'line') + '.' : 'Count finished; nothing verified.') +
                (gone > 0 ? ' ' + plural(gone, 'line was', 'lines were') + ' no longer active and skipped.' : '');
            if (missing.length) {
                toast(msg + ' Missing: ' + missing.slice(0, 8).join(', ') + (missing.length > 8 ? ' and ' + (missing.length - 8) + ' more' : '') +
                    '. If they\u2019re really gone, use Remove from inventory with the reason Lost.', { warn: true, sticky: true });
            } else { toast(msg); }
        }, function (e) {
            count.busy = false; saveCount(); renderRegister(false); refreshAll();
            toast((done ? 'Only ' + plural(done, 'line') + ' verified. ' : 'The count wasn\u2019t confirmed. ') + e.message + ' Your remaining marks are still here; press Finish to try again.', { warn: true, sticky: true });
        });
    }
    each(document.querySelectorAll('[data-count-stop]'), function (b) { b.addEventListener('click', function () { stopCount(); }); });
    each(document.querySelectorAll('[data-count-finish]'), function (b) { b.addEventListener('click', finishCount); });

    /* =====================================================
       Count sheet: a printable window of the active items matching the filters
       ===================================================== */
    function openCountSheet() {
        var w = window.open('', '_blank');
        if (!w) { toast('Your browser blocked the count sheet window. Allow pop-ups for this site and try again.', { warn: true, sticky: true }); return; }
        var doc = w.document, filters = filterChips().map(function (c) { return c[1] + ': ' + c[2]; });
        if (state.q) { filters.unshift('Search: ' + state.q); }
        function write(title, css, body) {
            doc.open();
            doc.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + esc(title) + '</title><style>' + css + '</style></head><body>' + body + '</body></html>');
            doc.close();
        }
        write('Count sheet', '', '<p>Loading\u2026</p>');
        getJson(itemsPath('active')).then(function (d) {
            if (w.closed) { return; }
            var set = toSet(d), rows = set.rows.slice().sort(function (a, b) { return natCmp(a.Location, b.Location, 1) || natCmp(a.Name, b.Name, 1); });
            var title = (cfg.orgName ? cfg.orgName + ' \u2014 ' : '') + 'Inventory count sheet';
            write(title,
                'body{font:13px/1.4 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#111;background:#fff;margin:24px}' +
                '.bar{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;margin-bottom:14px}.t{font-size:18px;font-weight:700;margin:0 0 4px}.m{color:#444;margin:0}' +
                'button{font:inherit;padding:6px 14px;cursor:pointer}table{width:100%;border-collapse:collapse}th,td{border:1px solid #999;padding:6px 8px;text-align:left;vertical-align:top}' +
                'th{background:#eee;font-size:11px;text-transform:uppercase}td.n{text-align:right}th.w{width:70px}th.nt{width:22%}tr{page-break-inside:avoid}@media print{.np{display:none}body{margin:0}}',
                '<div class="bar"><div><p class="t">' + esc(title) + '</p><p class="m">' + esc(fmtDate(todayYmd()) + ' \u00b7 ' + (filters.join(' \u00b7 ') || 'All active items')) + '</p>' +
                '<p class="m">' + esc(set.total > rows.length ? 'The first ' + rows.length + ' of ' + set.total + ' lines; narrow the filters to print the rest.' : plural(rows.length, 'line')) + '</p></div>' +
                '<button type="button" class="np" id="cs-print">Print</button></div><table><thead><tr><th>Location</th><th>Item</th><th>Category</th><th>Condition</th><th class="w">Expected</th>' +
                '<th class="w">Counted</th><th class="w">Initials</th><th class="nt">Notes</th></tr></thead><tbody>' +
                (rows.map(function (r) {
                    return '<tr><td>' + esc(r.Location) + '</td><td>' + esc(r.Name) + '</td><td>' + esc(catLabel(r.Category)) + '</td><td>' + esc(condLabel(r.Condition)) + '</td><td class="n">' + units(r) + '</td><td></td><td></td><td></td></tr>';
                }).join('') || '<tr><td colspan="8">No active items match these filters.</td></tr>') + '</tbody></table>');
            doc.getElementById('cs-print').addEventListener('click', function () { w.print(); });
        }).catch(function (e) { if (!w.closed) { doc.body.textContent = 'The items couldn\u2019t be loaded. ' + e.message + ' Close this window and try again.'; } });
    }

    /* =====================================================
       History drawer + change log
       ===================================================== */
    var ACTIONS = { create: 'Created', edit: 'Edited', remove: 'Removed', restore: 'Restored', 'delete': 'Deleted', undelete: 'Undeleted', split: 'Split', verify: 'Verified' };
    var HIST_FIELDS = [['name', 'Name'], ['category', 'Category'], ['quantity', 'Quantity'], ['condition', 'Condition'], ['unit_value', 'Unit value'],
        ['location', 'Location'], ['held_by', 'Held by'], ['acquired_date', 'Acquired'], ['notes', 'Notes'], ['removal_reason', 'Removal reason'], ['removal_note', 'Removal note']];
    function histVal(f, v) {
        if (v == null || v === '') { return ''; }
        if (f === 'category') { return catLabel(v); }
        if (f === 'condition') { return condLabel(v); }
        if (f === 'unit_value') { return money(v); }
        if (f === 'removal_reason') { return reasonLabel(v); }
        if (f === 'acquired_date') { return fmtDate(v); }
        return String(v);
    }
    function actionBadge(a) { return '<span class="rp-badge inv-badge-act-' + esc(a) + '">' + esc(ACTIONS[a] || a) + '</span>'; }
    function histLine(label, html) { return '<div class="inv-hist-change"><span class="inv-hist-field">' + esc(label) + ':</span> ' + html + '</div>'; }
    function histNote(label, text) { return text ? '<div class="rp-history-note"><span class="inv-hist-field">' + esc(label) + ':</span> ' + esc(text) + '</div>' : ''; }
    function histBody(e) {
        var b = e.Before, a = e.After, out = '';
        // Split / partial remove store {source, new_row|removed_row, units}, not a flat snapshot.
        if (a && a.units != null && (a.new_row || a.removed_row)) {
            var n = Number(a.units) || 0, rr = a.removed_row || {};
            out += e.Action === 'split' ? histLine('Split', esc(plural(n, 'unit') + ' moved to a new line')) : histLine('Removed', esc(plural(n, 'unit') + ' moved to a separate removed line'));
            if (rr.removal_reason) { out += histLine('Reason', esc(reasonLabel(rr.removal_reason))); }
            out += histNote('Note', rr.removal_note);
            if (a.source && a.source.quantity != null) { out += histLine('Quantity left', esc(a.source.quantity)); }
            return out;
        }
        if (e.Action === 'verify') { return ''; }
        if (a) {
            HIST_FIELDS.forEach(function (f) {
                if (!Object.prototype.hasOwnProperty.call(a, f[0])) { return; }   // older audit rows can be partial
                var nv = histVal(f[0], a[f[0]]), ov = b ? histVal(f[0], b[f[0]]) : '';
                if (nv === ov) { return; }
                out += histLine(f[1], (ov ? '<span class="inv-hist-old">' + esc(ov) + '</span> \u2192 ' : '') + (nv ? esc(nv) : '<em>cleared</em>'));
            });
            out += histNote('Why', a._change_note) + histNote('Why deleted', a.delete_note);
        }
        return out;
    }
    function histMeta(e) {
        return '<div class="rp-history-meta">' + actionBadge(e.Action) + ' <strong>' + esc(e.ChangedByName || 'Unknown officer') + '</strong> &middot; ' + esc(RpFmt.datetime(e.ChangedAt)) + '</div>';
    }
    function openHistory(id, name) {
        name = name || (rowsById[id] || {}).Name || '';
        var d = RpDrawer.open({ title: name ? 'History of ' + name : 'History', html: '<div class="inv-empty">Loading\u2026</div>' });
        function put(html) { if (document.contains(d.body)) { d.setContent(html); } }
        getJson('history&id=' + encodeURIComponent(id)).then(function (res) {
            var rows = res.Rows || [];
            put((rows.some(function (e) { return e.Action === 'create'; }) ? '' :
                    '<div class="rp-history-note" style="margin:0 0 10px">This line was split off another item. Its earlier history is on that item.</div>') +
                (rows.length ? '<ul class="rp-history-list">' + rows.map(function (e) {
                    return '<li class="rp-history-item">' + histMeta(e) + '<div class="rp-history-body">' + histBody(e) + '</div></li>';
                }).join('') + '</ul>' : '<div class="inv-empty">No recorded changes yet.</div>'));
        }).catch(function (e) { put('<div class="inv-empty">The history couldn\u2019t be loaded. ' + esc(e.message) + '</div>'); });
    }
    var log = { page: 1, action: '', seq: 0 }, logList = byId('inv-log-list'), logPager = byId('inv-log-pager');
    var logModal = RpModal.attach('inv-log-overlay', { initialFocus: '#inv-log-action', onClose: function () { log.seq++; } });
    function loadLog() {
        var seq = ++log.seq;
        logList.innerHTML = '<div class="inv-empty">Loading\u2026</div>'; logPager.innerHTML = '';
        getJson('audit&action=' + encodeURIComponent(log.action) + '&page=' + log.page + '&per=50').then(function (d) {
            if (seq !== log.seq) { return; }
            var rows = d.Rows || [], total = Number(d.Total) || 0, pages = Math.max(1, Math.ceil(total / 50));
            logList.innerHTML = rows.map(function (e) {
                return '<button type="button" class="inv-log-row" data-id="' + (Number(e.ItemId) || 0) + '" data-name="' + esc(e.ItemName) + '"><div class="inv-log-item">' + esc(e.ItemName) + '</div>' + histMeta(e) + '</button>';
            }).join('') || '<div class="inv-empty">No changes recorded' + (log.action ? ' for this action.' : ' yet.') + '</div>';
            if (pages > 1) {
                logPager.innerHTML = '<button type="button" data-d="-1"' + (log.page <= 1 ? ' disabled' : '') + '>Prev</button><span>Page ' + log.page + ' of ' + pages + '</span>' +
                    '<button type="button" data-d="1"' + (log.page >= pages ? ' disabled' : '') + '>Next</button>';
            }
        }).catch(function (e) { if (seq === log.seq) { logList.innerHTML = '<div class="inv-empty">The change log couldn\u2019t be loaded. ' + esc(e.message) + '</div>'; } });
    }
    byId('inv-log-action').addEventListener('change', function () { log.action = this.value; log.page = 1; loadLog(); });
    logPager.addEventListener('click', function (e) { var b = e.target.closest('[data-d]'); if (b) { log.page += Number(b.getAttribute('data-d')); loadLog(); byId('inv-log-action').focus(); } });
    logList.addEventListener('click', function (e) { var b = e.target.closest('.inv-log-row'); if (b) { openHistory(b.getAttribute('data-id'), b.getAttribute('data-name')); } });
    function openAbout() { RpDrawer.open({ title: 'About Inventory', node: document.importNode(byId('inv-about').content, true) }); }

    /* =====================================================
       Menus
       ===================================================== */
    function rowMenu(btn) {
        var id = btn.closest('tr').getAttribute('data-id'), r = rowsById[id];
        if (!r) { return []; }
        var hist = { label: 'History', icon: 'fa-history', onClick: function () { openHistory(id); } };
        if (r.DeletedAt) { return [{ label: 'Undelete', icon: 'fa-trash-restore', onClick: function () { undeleteItem(id); } }, hist]; }
        if (r.RemovedAt) { return [{ label: 'Restore\u2026', icon: 'fa-undo', onClick: function () { restoreItem(id); } }, hist]; }
        return [
            r.HeldBy ? { label: 'Return\u2026', icon: 'fa-sign-in-alt', onClick: function (t) { openPop(id, 'return', t); } }
                : { label: 'Hand to\u2026', icon: 'fa-hand-holding', onClick: function (t) { openPop(id, 'hand', t); } },
            { label: 'Edit\u2026', icon: 'fa-pen', onClick: function () { openEdit(id); } },
            units(r) >= 2 ? { label: 'Split\u2026', icon: 'fa-code-branch', onClick: function () { openSplit(id); } } : null,
            hist,
            { divider: true },
            { label: 'Remove from inventory\u2026', icon: 'fa-box-open', tip: 'The ' + orgWord + ' no longer has it: sold, lost, donated, worn out. Kept under Removed.', onClick: function () { openRemove(id); } },
            r.Deletable ? { label: 'Delete record\u2026', icon: 'fa-trash-alt', danger: true, tip: 'The row was a mistake: a typo or duplicate added in the last 7 days.', onClick: function () { openDelete(id); } } : null
        ];
    }
    RpRowMenu.bind(app, rowMenu);
    /* The export follows the register: same filters, status and sort. */
    function exportUrl() {
        var SORT = [null, 'name', 'quantity', 'condition', 'location', 'held_by', 'last_verified'];
        var o = (dt && dt.order()[0]) || [1, 'asc'];
        var key = state.grouped ? 'location' : (SORT[o[0]] || 'name');
        return cfg.ajax + itemsPath(state.status, { sort: key, dir: state.grouped ? 'asc' : o[1] }).replace(/^items&/, 'export&');
    }
    function moreMenu() {
        return [
            { label: 'Start a count', icon: 'fa-clipboard-check', disabled: count.on || !active.rows.length, onClick: startCount },
            { label: 'Print a count sheet', icon: 'fa-print', onClick: openCountSheet },
            { divider: true },
            { label: 'Export this view (CSV)', icon: 'fa-download', onClick: function () { location.href = exportUrl(); } },
            { label: 'Export full register (CSV)', icon: 'fa-file-csv', tip: 'Every active and removed item, ignoring the filters. Use it for an end-of-term handoff.',
                onClick: function () { location.href = cfg.ajax + 'export&full=1'; } },
            { divider: true },
            { label: 'Change log', icon: 'fa-history', onClick: function () { log.page = 1; logModal.open(); loadLog(); } },
            !phone.matches ? null : { label: 'Go to Treasury', icon: 'fa-coins', onClick: function () { location.href = treasuryUrl; } },
            { label: 'About Inventory', icon: 'fa-info-circle', onClick: openAbout }
        ];
    }
    document.addEventListener('click', function (e) {
        var t = e.target.closest && e.target.closest('[data-inv-more], [data-inv-add], [data-inv-clear], [data-inv-count], [data-inv-about]');
        if (!t) { return; }
        if (t.hasAttribute('data-inv-more')) { RpRowMenu.open(t, moreMenu()); }
        else if (t.hasAttribute('data-inv-add')) { openAdd(); }
        else if (t.hasAttribute('data-inv-clear')) { clearFilters(!!t.closest('#inv-filters')); }
        else if (t.hasAttribute('data-inv-count')) { if (active.rows.length) { startCount(); } }
        else { openAbout(); }
    });
    app.addEventListener('click', function (e) {
        var b = e.target.closest('[data-count], [data-holder]'), tr = b && b.closest('tr[data-id]'), r = tr && rowsById[tr.getAttribute('data-id')];
        if (!r) { return; }
        if (b.hasAttribute('data-count')) { mark(b, r); } else { setHolderFilter(r); }
    });

    /* =====================================================
       Start + live refresh: poll a cheap revision token, refetch only on a real change
       ===================================================== */
    var lastRev = null;
    function busyEditing() {
        return !!pop || count.busy || RpRowMenu.isOpen() || RpDrawer.isOpen() || !!document.querySelector('.rp-modal-overlay.rp-open');
    }
    function checkRevision() {
        if (document.hidden || (lastRev !== null && busyEditing())) { return; }
        getJson('rev').then(function (d) {
            if (lastRev === null) { lastRev = d.Rev; return; }
            if (d.Rev !== lastRev && !busyEditing()) { lastRev = d.Rev; refreshAll(); }
        }).catch(function () { /* the next poll tries again */ });
    }

    var tabs = null;
    tabs = RpTabs.init('#inv-tabs', { onShow: function (id) {
        // The first call happens inside init(), before `tabs` exists; Register needs nothing then.
        if (tabs) { syncErrorTab(); syncFilterUi(); closePop(false); renderSummary(); }
    } });
    try {
        var saved = JSON.parse(sessionStorage.getItem(COUNT_KEY) || 'null');
        if (saved && saved.marks && Date.now() - saved.t < 86400000) {
            count.on = true; count.marks = saved.marks; count.autoGroup = !!saved.autoGroup;
            setGrouped(saved.grouped !== false);
        }
    } catch (e) { /* no stored count */ }
    placeControls();
    syncFilterUi();
    renderStrip();
    syncCountUi();
    if (!initTables()) {
        showLoadError('Part of the page didn\u2019t load. Reload the page to try again.');
        byId('inv-retry').hidden = true;
    } else if (cfg.initialItems) {
        var first = toSet(cfg.initialItems);
        setItems(first, first, true);
    } else { loadItems(true); }
    if (!cfg.summary) { loadSummary(); }
    loadLocations();
    if (count.on && Object.keys(count.marks).length) { toast('Picked up the count you had started: ' + plural(Object.keys(count.marks).length, 'mark') + '.'); }
    checkRevision();
    setInterval(checkRevision, 25000);
    document.addEventListener('visibilitychange', checkRevision);
    window.addEventListener('focus', checkRevision);
})();
</script>
