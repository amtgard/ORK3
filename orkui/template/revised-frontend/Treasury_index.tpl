<?php
/* -----------------------------------------------------------------
   Treasury — officer-only per-org financial ledger (Kingdom/Park)
   Plain-PHP template (extract()+include). A "working record" page:
   status strip, then Ledger / Summary tabs. Shared behaviour is in
   default/script/rp-toolpage.js, shared styles in reports.css; only
   Treasury-specific pieces live here, `tr-` prefixed. Dark mode via
   the --ork-* and --rp-wr-* vars + html[data-theme=dark].
   Variables (from controller.Treasury::render):
     $owner_type, $owner_id, $categories, $methods, $org_name, $kingdom_id,
     $has_opening, $opening_date,
     $ledger, $reconciliations   (null when the read failed)
   ----------------------------------------------------------------- */
$uir = UIR;

// Flatten the grouped category map (key => label) for the filter dropdown + JS.
$catFlat = [];
foreach ((array)$categories as $grp => $items) {
    foreach ((array)$items as $k => $lbl) {
        $catFlat[$k] = $lbl;
    }
}

$methods = (array)($methods ?? []);

$ajaxBase = $uir . 'TreasuryAjax/handle/' . $owner_type . '/' . $owner_id . '/';
$duesAjax = $uir . 'DuesPaymentAjax/handle/' . $owner_type . '/' . $owner_id . '/';

// Header scope chip — links back to the org this ledger belongs to.
$isPark          = ($owner_type === 'park');
$ownerLabel      = $isPark ? 'Park' : 'Kingdom';
$ownerLabelLower = $isPark ? 'park' : 'kingdom';
$scopeIcon       = $isPark ? 'fa-tree' : 'fa-chess-rook';
$scopeLink       = $uir . ($isPark ? 'Park/profile/' : 'Kingdom/profile/') . (int)$owner_id;
// Sibling officer tool for the same org — Treasury and Inventory are a pair.
$siblingLink     = $uir . 'Inventory/' . $owner_type . '/' . (int)$owner_id;
$org_name        = (string)($org_name ?? '');

$ledger          = is_array($ledger ?? null) ? $ledger : null;
$reconciliations = is_array($reconciliations ?? null) ? array_values($reconciliations) : null;

$js = fn($v) => json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/../default/style/reports.css') ?>">
<script src="<?= HTTP_TEMPLATE ?>default/script/rp-tooltip.js?v=<?= filemtime(__DIR__ . '/../default/script/rp-tooltip.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/rp-toolpage.js?v=<?= filemtime(__DIR__ . '/../default/script/rp-toolpage.js') ?>"></script>
<style>
/* Full-bleed: the ledger has nine columns and wants every pixel. */
.tr-root { width: 100%; margin: 0; padding: 16px 16px 48px; box-sizing: border-box; color: var(--ork-text); }

/* First-run banner */
.tr-firstrun {
    background: var(--ork-alert-info-bg); border: 1px solid var(--ork-alert-info-border);
    color: var(--ork-alert-info-text); border-radius: 8px; padding: 14px 18px; margin: 14px 0;
    display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap;
}
.tr-firstrun[hidden] { display: none; }
.tr-firstrun p { margin: 0; font-size: 0.92rem; }

@media (min-width: 641px) { .tr-root td.tr-td-date { white-space: nowrap; } }

/* Reconcile chip: the action reads as a link beside its date */
.tr-chip-act { margin-left: 6px; font-size: 0.82rem; font-weight: 600; color: var(--ork-link); }

.tr-toggle { display: inline-flex; align-items: center; gap: 7px; min-height: 36px; font-size: 0.86rem; color: var(--ork-text); cursor: pointer; }
.tr-toggle input { margin: 0; width: 16px; height: 16px; cursor: pointer; }

/* Loading / error / empty block shown in place of a table */
.tr-state { padding: 32px 16px; text-align: center; color: var(--rp-wr-muted); font-size: 0.92rem; }
.tr-state[hidden] { display: none; }
.tr-state p { margin: 0 0 12px; }
.tr-state p:last-child { margin-bottom: 0; }
.tr-state.tr-state-error p { color: var(--rp-danger-text); }

/* Ledger */
.tr-badge-void { background: var(--ork-bg-tertiary); color: var(--ork-text); margin-left: 6px; }
.tr-badge-opening { background: var(--rp-primary); color: #fff; margin-left: 6px; }
.rp-wr .rp-table-area table.dataTable.rp-record-table tbody tr.tr-voided > td { color: var(--rp-wr-muted); }
.tr-voided .tr-amt { text-decoration: line-through; color: var(--rp-wr-muted); }
.tr-desc { overflow-wrap: anywhere; }
.tr-badge-link { background: var(--ork-bg-tertiary); color: var(--ork-text); border: 1px solid var(--ork-border); margin-left: 6px; }
.tr-link-note { margin: 0 0 12px; font-size: 0.86rem; color: var(--ork-text-secondary); }
.tr-dues-hint { margin-top: 6px; font-size: 0.82rem; color: var(--ork-text-secondary); }
.tr-dues-hint .rp-btn { margin-top: 6px; }
.rp-modal .rp-seg button:disabled, .rp-modal .rp-select:disabled, .rp-modal .rp-input:disabled, .rp-modal .tr-check input:disabled { opacity: .55; cursor: not-allowed; }
.tr-void-choice { display: flex; align-items: center; gap: 10px; padding: 4px 0; cursor: pointer; }
.tr-void-choice input { flex: none; margin: 0; }
.tr-dt-foot { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; padding-top: 6px; }

/* Summary tab */
.tr-sum-period { margin: 0 0 14px; font-size: 0.88rem; color: var(--rp-wr-muted); }
.tr-sum-section { margin-bottom: 16px; }
.tr-cat-cols { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 340px), 1fr)); gap: 16px 32px; }
.tr-cat-table { width: 100%; border-collapse: collapse; }
.tr-cat-table caption { text-align: left; font-weight: 700; font-size: 0.92rem; padding: 0 0 6px; color: var(--ork-text); }
.tr-cat-table th, .tr-cat-table td { padding: 8px 6px; font-size: 0.88rem; border-bottom: 1px solid var(--ork-border); color: var(--ork-text); text-align: left; background: transparent; }
.tr-cat-table thead th { font-size: 12px; font-weight: 700; color: var(--rp-wr-th-text); }
.tr-cat-table tbody th { font-weight: 400; }
.tr-cat-table tfoot th, .tr-cat-table tfoot td { font-weight: 700; border-bottom: 0; }
.tr-cat-table .rp-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.tr-share { display: block; height: 4px; margin-top: 5px; border-radius: 2px; background: var(--ork-border); overflow: hidden; }
.tr-share > span { display: block; height: 100%; border-radius: 2px; }
.tr-share-in > span { background: var(--rp-wr-pos); }
.tr-share-out > span { background: var(--rp-wr-neg); }

/* Segmented control (shared .rp-seg) — direction colours */
.rp-seg.tr-seg-credit button.rp-seg-on { background: #276749; }
.rp-seg.tr-seg-debit button.rp-seg-on { background: #c53030; }

.tr-hint { display: none; margin-top: 5px; font-size: 0.78rem; color: var(--rp-wr-muted); }
.tr-hint.tr-hint-show { display: block; }
.tr-saved { margin: 0 0 12px; font-size: 0.86rem; font-weight: 600; color: var(--rp-wr-pos); }
.tr-saved:empty { display: none; }

/* To/From player checkbox */
.tr-check { display: inline-flex; align-items: center; gap: 6px; font-size: 0.8rem; font-weight: 600; color: var(--ork-text-secondary); cursor: pointer; margin: 0 0 5px; }
.tr-check input { margin: 0; cursor: pointer; }

/* "Record dues" dialog (script/treasury-dues-form.js) */
.tr-rd .rp-modal { max-width: 760px; display: flex; flex-direction: column; max-height: calc(100vh - 80px); max-height: calc(100dvh - 80px); box-sizing: border-box; }
.tr-rd form { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }
.tr-rd .rp-modal-head, .tr-rd .rp-modal-foot { flex: 0 0 auto; }
.tr-rd .rp-modal-body { flex: 1 1 auto; min-height: 0; overflow-y: auto; overscroll-behavior: contain; }
.tr-rd fieldset { border: 0; margin: 0; padding: 0; min-width: 0; }
.tr-rd-check { min-height: 36px; margin: 0; }
.tr-rd-rows { list-style: none; margin: 0 0 10px; padding: 0; }
.tr-rd-row { display: grid; grid-template-columns: minmax(0, 1fr) 160px 110px 44px; gap: 4px 10px; align-items: start; padding: 10px 0; border-top: 1px solid var(--ork-border); }
.tr-rd-row .rp-field { margin: 0; min-width: 0; }
.tr-rd-who { min-width: 0; overflow-wrap: anywhere; font-size: 0.9rem; }
.tr-rd-who strong { display: block; }
.tr-rd-note { display: block; font-size: 0.78rem; color: var(--rp-wr-muted); }
.tr-rd-remove { grid-column: 4; grid-row: 1; justify-self: end; width: 44px; height: 44px; padding: 0; border: 0; border-radius: 6px; background: transparent; color: var(--rp-wr-muted); font-size: 1.3rem; cursor: pointer; }
.tr-rd-remove:hover { background: var(--ork-bg-secondary); color: var(--ork-text); }
.tr-rd-link-btn { display: inline-block; margin-top: 4px; padding: 4px 0; border: 0; background: none; font: inherit; font-size: 0.8rem; font-weight: 600; color: var(--ork-link); cursor: pointer; text-align: left; }
.tr-rd-msg { grid-column: 1 / -1; font-size: 0.82rem; }
.tr-rd-msg:empty { display: none; }
.tr-rd-msg .tr-rd-err { margin: 4px 0 0; color: var(--rp-danger-text); }
.tr-rd-msg .tr-d-ask { margin: 6px 0 0; padding: 8px 10px; }
.tr-rd-err, .tr-rd-total { text-align: left; }
.tr-rd-row .rp-input[name$="_amount"][readonly] { opacity: .6; cursor: not-allowed; }
.tr-rd-total { margin: 0 0 8px; font-weight: 700; font-variant-numeric: tabular-nums; }
.tr-rd-total span { display: block; font-weight: 400; font-size: 0.85rem; color: var(--rp-wr-muted); }
@media (max-width: 640px) {
    .tr-rd .rp-modal { max-height: calc(100vh - 24px); max-height: calc(100dvh - 24px); }
    .tr-rd-row { display: flex; flex-wrap: wrap; position: relative; margin-bottom: 10px; padding: 10px 12px; border: 1px solid var(--ork-border); border-radius: 8px; }
    .tr-rd-who { flex: 1 1 100%; padding-right: 40px; }
    .tr-rd-row .rp-field { flex: 1 1 120px; }
    .tr-rd-remove { position: absolute; top: 4px; right: 4px; }
    .tr-rd-msg { flex: 1 1 100%; }
}
@media (pointer: coarse), (max-width: 640px) {
    .tr-rd-check, .tr-rd-link-btn { min-height: var(--rp-wr-touch); }
    .tr-rd .rp-input, .tr-rd .rp-select { font-size: 16px; min-height: var(--rp-wr-touch); }
}

/* Player-search autocomplete — canonical kn-ac-results dropdown. revised.css (which
   carries the shared kn-ac-* rules) is not loaded on this page, so they are defined
   here. Inside the scrolling modal it is position:fixed and placed by
   tnPositionAcFixed() (rp-toolpage.js) so the modal's overflow never clips it. */
.rp-modal-overlay .kn-ac-results {
    position: fixed; z-index: 10001;
    margin-top: 0; max-height: 220px; overflow-y: auto; display: none;
    background: var(--ork-card-bg); border: 1px solid var(--ork-input-border);
    border-radius: 6px; box-shadow: 0 6px 18px rgba(0,0,0,.28);
}
.rp-modal-overlay .kn-ac-results.kn-ac-open { display: block; }
.rp-modal-overlay .kn-ac-item { padding: 8px 11px; font-size: 0.84rem; cursor: pointer; color: var(--ork-text); border-bottom: 1px solid var(--ork-border); }
.rp-modal-overlay .kn-ac-item:last-child { border-bottom: none; }
.rp-modal-overlay .kn-ac-item:hover, .rp-modal-overlay .kn-ac-item.kn-ac-focused { background: var(--rp-wr-selected); }
.rp-modal-overlay .kn-ac-item.tr-ac-empty { color: var(--rp-wr-muted); cursor: default; }
.rp-modal-overlay .kn-ac-item .tr-ac-meta { color: var(--rp-wr-muted); font-size: 0.75rem; }

/* Live compare panel inside the reconcile modal */
.tr-recon-intro { margin: 0 0 14px; font-size: 0.88rem; color: var(--ork-text-secondary); }
.tr-recon-compare {
    border: 1px solid var(--ork-border); border-radius: 8px; padding: 12px 14px;
    background: var(--ork-bg-secondary); margin-bottom: 13px; font-size: 0.86rem;
}
.tr-recon-compare[hidden], .tr-root [hidden], .rp-modal [hidden] { display: none; }
.tr-recon-row { display: flex; justify-content: space-between; align-items: center; padding: 3px 0; }
.tr-recon-row .tr-recon-lbl { color: var(--rp-wr-muted); }
.tr-recon-row .tr-recon-val { font-variant-numeric: tabular-nums; font-weight: 600; color: var(--ork-text); }
.tr-recon-status { margin-top: 8px; padding-top: 8px; border-top: 1px dashed var(--ork-border); font-weight: 700; }
.tr-recon-status.tr-recon-match    { color: var(--rp-wr-pos); }
.tr-recon-status.tr-recon-mismatch { color: var(--rp-wr-neg); }
.tr-req-flag { color: var(--rp-danger-text); text-transform: none; }
.rp-modal .rp-field.rp-has-err .rp-textarea { border-color: var(--rp-danger); }

/* Toasts: sit above the sticky action bar on phones */
.tr-toasts {
    position: fixed; right: 16px; bottom: calc(16px + var(--rp-sticky-bar-h)); z-index: 9990;
    display: flex; flex-direction: column; gap: 8px; align-items: flex-end;
    max-width: min(420px, calc(100vw - 32px)); pointer-events: none;
}
.tr-toast {
    pointer-events: auto; display: flex; gap: 6px; align-items: center; box-sizing: border-box; max-width: 100%;
    padding: 6px 6px 6px 14px; border-radius: 8px; font-size: 0.88rem;
    background: var(--ork-card-bg); color: var(--ork-text);
    border: 1px solid var(--ork-border-dark); box-shadow: 0 8px 24px rgba(0,0,0,.25);
}
.tr-toast.tr-toast-warn { color: var(--rp-danger-text); }
.tr-toast-msg { flex: 1 1 auto; padding: 6px 0; overflow-wrap: anywhere; }
.tr-toast button { min-width: 36px; min-height: 36px; padding: 0 10px; background: none; border: 0; border-radius: 6px; font: inherit; font-weight: 700; color: var(--ork-link); cursor: pointer; }
.tr-toast button:hover { background: var(--ork-bg-secondary); }
.tr-toast button:focus-visible { outline: 2px solid var(--rp-wr-ring); }

.tr-help dt { font-weight: 700; margin-top: 14px; }
.tr-help dd { margin: 3px 0 0; }

@media (max-width: 640px) {
    .tr-toasts { left: 16px; right: 16px; max-width: none; align-items: stretch; }
    .tr-root { padding: 8px 10px 48px; }
    .tr-root :is(#tr-panel-ledger, #tr-panel-dues) .rp-table-area { padding: 0; border: 0; background: transparent; box-shadow: none; }
    .rp-modal .rp-field-row { flex-wrap: wrap; gap: 0 12px; }
    .rp-modal .rp-field-row > .rp-field { flex: 1 1 200px; }
    .rp-modal .rp-modal-foot { flex-wrap: wrap; }
}
@media (max-width: 640px), (horizontal-viewport-segments: 2) {
    /* Description leads each card; the rest follow in column order. */
    #tr-ledger.rp-cards-m tbody tr, #tr-recon-table.rp-cards-m tbody tr { display: flex; flex-direction: column; }
    #tr-ledger.rp-cards-m td.rp-td-primary { order: -1; }
}
@media (max-height: 560px) { .tr-root { padding-top: 8px; } }
/* Narrow cover screens: the bar under each category already shows its share. */
@media (max-width: 359px) {
    .tr-cat-table tr > :nth-child(3) { display: none; }
}
/* Clear of the hinge: toasts on the right, the Summary columns either side, the chart on the left. */
@media (horizontal-viewport-segments: 2) {
    .tr-toasts { left: auto; max-width: min(420px, calc(100vw - var(--rp-hinge-r) - 32px)); }
    .tr-cat-cols { grid-template-columns: repeat(2, minmax(0, 1fr)); column-gap: var(--rp-hinge-gap); }
    #tr-chart-balance { max-width: calc(50% - var(--rp-hinge-gap) / 2); }
}
@media (pointer: coarse), (max-width: 640px) {
    .tr-toggle, .tr-check, .tr-void-choice, .tr-toast button,
    .rp-modal .rp-seg button, .rp-modal :is(.rp-input, .rp-select),
    .tr-root .rp-filter-panel .rp-form-input,
    .rp-modal-overlay .kn-ac-item { min-height: var(--rp-wr-touch); box-sizing: border-box; }
    .rp-modal :is(.rp-input, .rp-select, .rp-textarea), .tr-root :is(.rp-input, .rp-form-input) { font-size: 16px; }  /* no iOS focus zoom */
    .tr-root .dataTables_wrapper .dataTables_paginate .paginate_button { min-width: var(--rp-wr-touch); min-height: var(--rp-wr-touch); line-height: calc(var(--rp-wr-touch) - 10px); box-sizing: border-box; }
    .tr-root .dataTables_wrapper .dataTables_length select { min-height: var(--rp-wr-touch); }
}
</style>

<div class="rp-root rp-wr tr-root" id="tr-app">

    <!-- ── Header ─────────────────────────────────────────── -->
    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fas fa-coins rp-header-icon" aria-hidden="true"></i>
                <h1 class="rp-header-title">Treasury</h1>
            </div>
            <div class="rp-header-scope">
                <span class="rp-scope-chip-label"><?= $ownerLabel ?> ledger</span>
                <?php if ($org_name !== ''): ?>
                <a class="rp-scope-chip" href="<?= htmlspecialchars($scopeLink) ?>">
                    <i class="fas <?= $scopeIcon ?>" aria-hidden="true"></i>
                    <?= htmlspecialchars($org_name) ?>
                </a>
                <?php endif; ?>
            </div>
        </div>
        <div class="rp-header-actions rp-header-sibling">
            <a class="rp-btn-ghost" href="<?= htmlspecialchars($siblingLink) ?>"><i class="fas fa-boxes" aria-hidden="true"></i> Go to Inventory <i class="fas fa-arrow-right rp-btn-arrow" aria-hidden="true"></i></a>
        </div>
    </div>

    <div class="tr-firstrun" id="tr-firstrun"<?= $has_opening ? ' hidden' : '' ?>>
        <p>Set your starting balance to begin. Enter the real-world balance at the start of a day; entries from that day on are counted on top of it.</p>
        <button class="rp-btn rp-btn-primary" id="tr-set-opening" type="button">Set opening balance</button>
    </div>

    <!-- ── Status strip ───────────────────────────────────── -->
    <div class="rp-status-strip">
        <div class="rp-status-figures">
            <div class="rp-status-fig">
                <span class="rp-status-label">Balance</span>
                <span class="rp-status-value" id="tr-bal">&mdash;</span>
            </div>
            <div class="rp-status-fig">
                <span class="rp-status-label">Opening balance</span>
                <span class="rp-status-value" id="tr-open">&mdash;</span>
            </div>
            <div class="rp-status-fig">
                <span class="rp-status-label" id="tr-in-label">In</span>
                <span class="rp-status-value rp-tone-pos" id="tr-in">&mdash;</span>
            </div>
            <div class="rp-status-fig">
                <span class="rp-status-label" id="tr-out-label">Out</span>
                <span class="rp-status-value rp-tone-neg" id="tr-out">&mdash;</span>
            </div>
            <button class="rp-status-chip rp-status-wide" type="button" id="tr-reconcile">
                <span class="rp-status-label">Last reconciled</span>
                <span><span class="rp-status-value" id="tr-last-recon">&mdash;</span> <span class="rp-status-value rp-tone-warn" id="tr-recon-off" hidden></span> <span class="tr-chip-act">Reconcile</span></span>
            </button>
        </div>
        <p class="rp-status-note" id="tr-status-note"></p>
    </div>

    <!-- ── Tabs ───────────────────────────────────────────── -->
    <div class="rp-tabs" id="tr-tabs">
        <div class="rp-tablist" role="tablist" aria-label="Treasury views">
            <button class="rp-tab" type="button" role="tab" id="tr-tab-ledger" aria-controls="tr-panel-ledger" aria-selected="true">Ledger</button>
            <button class="rp-tab" type="button" role="tab" id="tr-tab-summary" aria-controls="tr-panel-summary" aria-selected="false">Summary</button>
            <button class="rp-tab" type="button" role="tab" id="tr-tab-dues" aria-controls="tr-panel-dues" aria-selected="false">Dues <span class="rp-tab-count" id="tr-dues-count" hidden></span></button>
        </div>
        <div class="rp-tabs-aside rp-hide-with-sticky">
            <button class="rp-btn" type="button" data-tr-more aria-haspopup="menu" aria-expanded="false">More <i class="fas fa-chevron-down" aria-hidden="true"></i></button>
            <button class="rp-btn rp-btn-primary" type="button" data-tr-add><i class="fas fa-plus" aria-hidden="true"></i> Add entry</button>
        </div>
    </div>

    <!-- ── Ledger ─────────────────────────────────────────── -->
    <div class="rp-tabpanel" id="tr-panel-ledger" role="tabpanel" aria-labelledby="tr-tab-ledger">
        <div class="rp-toolbar">
            <div class="rp-toolbar-search">
                <i class="fas fa-search rp-toolbar-search-icon" aria-hidden="true"></i>
                <input class="rp-input" type="search" id="tr-f-q" aria-label="Search entries" placeholder="Search entries" autocomplete="off">
            </div>
            <button class="rp-btn rp-filter-toggle" type="button" id="tr-filter-toggle" data-rp-filter-toggle aria-controls="tr-filter-panel" aria-expanded="false">
                <i class="fas fa-sliders-h" aria-hidden="true"></i> Filters
                <span class="rp-filter-count" aria-hidden="true" hidden></span><span class="rp-sr-only rp-filter-count-sr"></span>
                <i class="fas fa-chevron-down rp-filter-chevron" aria-hidden="true"></i>
            </button>
            <label class="tr-toggle" id="tr-voided-toggle"><input type="checkbox" id="tr-f-voided"> <span>Show voided<span id="tr-voided-count"></span></span></label>
            <div class="rp-toolbar-chips" id="tr-chips"></div>
        </div>

        <div class="rp-filter-panel" id="tr-filter-panel" hidden>
            <div class="rp-filter-panel-grid">
                <div class="rp-form-group">
                    <label for="tr-f-from">From</label>
                    <input type="text" id="tr-f-from" class="rp-form-input" placeholder="Any date" autocomplete="off">
                </div>
                <div class="rp-form-group">
                    <label for="tr-f-to">To</label>
                    <input type="text" id="tr-f-to" class="rp-form-input" placeholder="Any date" autocomplete="off">
                </div>
                <div class="rp-form-group">
                    <label for="tr-f-cat">Category</label>
                    <select id="tr-f-cat" class="rp-form-input">
                        <option value="">All categories</option>
                        <?php foreach ((array)$categories as $grp => $items): ?>
                        <optgroup label="<?= $grp === 'income' ? 'Income' : 'Expense' ?>">
                            <?php foreach ((array)$items as $k => $lbl): ?>
                            <option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($lbl) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="rp-form-group">
                    <label for="tr-f-dir">Direction</label>
                    <select id="tr-f-dir" class="rp-form-input">
                        <option value="">In and out</option>
                        <option value="credit">In only</option>
                        <option value="debit">Out only</option>
                    </select>
                </div>
                <div class="rp-form-group rp-sort-slot">
                    <label for="tr-sort">Sort by</label>
                    <select id="tr-sort" class="rp-form-input">
                        <option value="0:desc">Newest first</option>
                        <option value="0:asc">Oldest first</option>
                        <option value="1:asc">Description</option>
                        <option value="2:asc">Category</option>
                        <option value="3:asc">Counterparty</option>
                        <option value="4:asc">Method</option>
                        <option value="5:desc">Largest in</option>
                        <option value="6:desc">Largest out</option>
                    </select>
                </div>
                <div class="rp-form-group" id="tr-voided-slot" hidden></div>
            </div>
            <div class="rp-filter-panel-foot">
                <button type="button" class="rp-btn" id="tr-f-reset">Clear filters</button>
            </div>
        </div>

        <div class="rp-table-area">
            <div class="tr-state" id="tr-ledger-state" role="status"><p>Loading the ledger&hellip;</p></div>
            <div id="tr-ledger-wrap" hidden>
                <table class="rp-record-table rp-cards-m" id="tr-ledger">
                    <caption class="rp-sr-only">Ledger entries. Column headers sort the table.</caption>
                    <thead>
                        <tr>
                            <th>Date</th><th>Description</th><th>Category</th><th>Counterparty</th><th>Method</th>
                            <th class="rp-num">In</th><th class="rp-num">Out</th><th class="rp-num">Balance</th>
                            <th class="rp-col-actions"><span class="rp-sr-only">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ── Summary (loaded the first time it is shown) ────── -->
    <div class="rp-tabpanel" id="tr-panel-summary" role="tabpanel" aria-labelledby="tr-tab-summary" hidden>
        <p class="tr-sum-period" id="tr-sum-period"></p>
        <div class="tr-state" id="tr-sum-state" role="status"><p>Loading the summary&hellip;</p></div>
        <div id="tr-sum-content" hidden>
            <div class="rp-table-area tr-sum-section">
                <h2 class="rp-wr-section-title">By category</h2>
                <div class="tr-cat-cols" id="tr-cat-cols"></div>
            </div>
            <div class="rp-table-area tr-sum-section">
                <h2 class="rp-wr-section-title">Balance by month, all dates</h2>
                <div id="tr-chart-balance" role="img" aria-label="Balance by month" style="height:200px"></div>
            </div>
        </div>
        <div class="rp-table-area">
            <h2 class="rp-wr-section-title">Reconciliations</h2>
            <div class="tr-state" id="tr-recon-state" role="status"><p>Loading reconciliations&hellip;</p></div>
            <div id="tr-recon-wrap" hidden>
                <table class="rp-record-table rp-cards-m" id="tr-recon-table">
                    <caption class="rp-sr-only">Reconciliation history. Column headers sort the table.</caption>
                    <thead>
                        <tr>
                            <th>As of</th><th class="rp-num">Actual</th><th class="rp-num">Book</th>
                            <th class="rp-num">Difference</th><th>Explanation</th><th>Recorded</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ── Dues ───────────────────────────────────────────── -->
    <div class="rp-tabpanel" id="tr-panel-dues" role="tabpanel" aria-labelledby="tr-tab-dues" hidden>
        <?php include __DIR__ . '/Treasury_dues.tpl'; ?>
    </div>
</div>

<!-- Phones: the primary action and More move here -->
<div class="rp-sticky-bar">
    <button class="rp-btn" type="button" data-tr-more aria-haspopup="menu" aria-expanded="false">More</button>
    <button class="rp-btn rp-btn-primary" type="button" data-tr-add><i class="fas fa-plus" aria-hidden="true"></i> Add entry</button>
</div>

<div class="tr-toasts" id="tr-toasts" aria-live="polite" aria-atomic="false"></div>
<div class="rp-sr-only" id="tr-live" role="status"></div>

<template id="tr-help-tpl">
    <div class="tr-help">
        <p>Every credit and debit against the <?= $ownerLabelLower ?>&rsquo;s funds, running to a live balance. Only officers with edit authority over this <?= $ownerLabelLower ?> can see or change this ledger.</p>
        <dl>
            <dt>Balance</dt>
            <dd>Runs from the opening balance forward, oldest entry first, so each row shows the funds on hand at that point. Filters never change it.</dd>
            <dt>Opening balance</dt>
            <dd>What the account held at the start of the opening day, before any of that day&rsquo;s entries. Entries dated that day or later count on top of it; earlier ones don&rsquo;t count. To correct it, open More and choose Change opening balance.</dd>
            <dt>Reconcile</dt>
            <dd>Records what the account actually held on a date. A difference is kept, not corrected; explain it in the note.</dd>
            <dt>Void</dt>
            <dd>Takes an entry out of the balance but keeps it, with its history, on record. Turn on Show voided to see or restore it.</dd>
            <dt>Counterparty</dt>
            <dd>Who the money came from or went to. Linking a player makes the name open their profile.</dd>
            <dt>Export CSV</dt>
            <dd>Exports exactly the entries the search, filters, and Show voided setting leave on screen, across all pages.</dd>
            <dt>Statement</dt>
            <dd>A printable term-end report: opening and closing balance, totals by category, reconciliations, and voided entries.</dd>
            <dt>Record dues</dt>
            <dd>Records players&rsquo; dues and the money together, so the dues and the ledger agree. Find it under More, or on the Dues tab. It needs an opening balance.</dd>
            <dt>Needs attention</dt>
            <dd>On the Dues tab: dues with no money recorded, and entries and dues that no longer match, each with a fix beside it.</dd>
            <dt>Dues sent to kingdom</dt>
            <dd>The category for a park&rsquo;s payment of the kingdom&rsquo;s share. It waits until the kingdom confirms what it received.</dd>
        </dl>
    </div>
</template>

<!-- Add / Edit entry -->
<div class="rp-modal-overlay" id="tr-entry-overlay" aria-hidden="true">
    <div class="rp-modal" role="dialog" aria-modal="true" aria-labelledby="tr-entry-title">
        <div class="rp-modal-head">
            <h2 id="tr-entry-title">Add entry</h2>
            <button class="rp-modal-close" type="button" data-rp-modal-close aria-label="Close">&times;</button>
        </div>
        <form id="tr-entry-form" autocomplete="off" novalidate>
            <div class="rp-modal-body">
                <p class="tr-saved" id="tr-e-saved" role="status"></p>
                <p class="tr-link-note" id="tr-e-linked" hidden></p>
                <input type="hidden" name="id" id="tr-e-id" value="">
                <input type="hidden" name="direction" id="tr-e-direction" value="credit">
                <div class="rp-field">
                    <span class="rp-label" id="tr-e-dir-label">Type</span>
                    <div class="rp-seg tr-seg-credit" id="tr-e-dir-seg" role="group" aria-labelledby="tr-e-dir-label">
                        <button type="button" data-dir="credit" class="rp-seg-on" aria-pressed="true">Money in</button>
                        <button type="button" data-dir="debit" aria-pressed="false">Money out</button>
                    </div>
                </div>
                <div class="rp-field-row">
                    <div class="rp-field">
                        <label class="rp-label" for="tr-e-date">Date</label>
                        <input class="rp-input" type="text" id="tr-e-date" name="entry_date" placeholder="Select date">
                        <div class="rp-field-err" id="tr-e-err-date" data-err="entry_date"></div>
                    </div>
                    <div class="rp-field">
                        <label class="rp-label" for="tr-e-amount">Amount</label>
                        <input class="rp-input" type="text" inputmode="decimal" id="tr-e-amount" name="amount" placeholder="0.00" autocomplete="off">
                        <div class="rp-field-err" id="tr-e-err-amount" data-err="amount"></div>
                        <div class="tr-hint" id="tr-e-amount-hint">No minus sign needed. Money out is subtracted for you.</div>
                    </div>
                </div>
                <div class="rp-field">
                    <label class="rp-label" for="tr-e-category">Category</label>
                    <select class="rp-select" id="tr-e-category" name="category"></select>
                    <div class="rp-field-err" id="tr-e-err-category" data-err="category"></div>
                    <div class="tr-dues-hint" id="tr-e-dues-hint" hidden>
                        Recording a player&rsquo;s dues? Use Record dues so their dues are updated too.<br>
                        <button class="rp-btn" type="button" id="tr-e-record-dues">Record dues</button>
                    </div>
                </div>
                <div class="rp-field">
                    <span class="rp-label" id="tr-e-method-label">Payment method</span>
                    <div class="rp-seg" id="tr-e-method-seg" role="group" aria-labelledby="tr-e-method-label">
                        <?php foreach ($methods as $k => $lbl): ?>
                        <button type="button" data-method="<?= htmlspecialchars($k) ?>" aria-pressed="false"><?= htmlspecialchars($lbl) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <input type="hidden" name="payment_method" id="tr-e-method" value="">
                    <div class="rp-field-err" id="tr-e-err-method" data-err="payment_method"></div>
                </div>
                <div class="rp-field">
                    <label class="rp-label" for="tr-e-description">Description</label>
                    <input class="rp-input" type="text" id="tr-e-description" name="description" maxlength="255" placeholder="What was this for?">
                </div>
                <div class="rp-field-row">
                    <div class="rp-field" id="tr-e-cp-field">
                        <label class="rp-label" id="tr-e-cp-label" for="tr-e-counterparty">Counterparty</label>
                        <input class="rp-input" type="text" id="tr-e-counterparty" name="counterparty" maxlength="255" placeholder="Paid to / received from">
                        <input class="rp-input" type="text" id="tr-e-player-text" placeholder="Search players&hellip;" autocomplete="off" hidden>
                        <input type="hidden" id="tr-e-counterparty-player-id" name="counterparty_player_id" value="0">
                        <div class="kn-ac-results" id="tr-e-player-results"></div>
                        <div class="rp-field-err" id="tr-e-err-player" data-err="counterparty_player_id"></div>
                        <label class="tr-check"><input type="checkbox" id="tr-e-toplayer"> This is a player</label>
                    </div>
                    <div class="rp-field">
                        <label class="rp-label" for="tr-e-reference">Reference #</label>
                        <input class="rp-input" type="text" id="tr-e-reference" name="reference_no" maxlength="64" placeholder="Check / receipt #">
                    </div>
                </div>
                <div class="rp-field-err rp-field-err-form" data-err="_form" role="alert"></div>
            </div>
            <div class="rp-modal-foot">
                <button class="rp-btn" type="button" data-rp-modal-close>Cancel</button>
                <button class="rp-btn" type="button" id="tr-e-save-another">Save and add another</button>
                <button class="rp-btn rp-btn-primary" type="submit" id="tr-e-save">Save entry</button>
            </div>
        </form>
    </div>
</div>

<!-- Reconcile / opening balance -->
<div class="rp-modal-overlay" id="tr-recon-overlay" aria-hidden="true">
    <div class="rp-modal" role="dialog" aria-modal="true" aria-labelledby="tr-recon-title">
        <div class="rp-modal-head">
            <h2 id="tr-recon-title">Reconcile</h2>
            <button class="rp-modal-close" type="button" data-rp-modal-close aria-label="Close">&times;</button>
        </div>
        <form id="tr-recon-form" autocomplete="off" novalidate>
            <div class="rp-modal-body">
                <p class="tr-recon-intro" id="tr-recon-intro"></p>
                <div class="rp-field-row">
                    <div class="rp-field">
                        <label class="rp-label" for="tr-r-date">As of date</label>
                        <input class="rp-input" type="text" id="tr-r-date" name="as_of_date" placeholder="Select date">
                        <div class="rp-field-err" id="tr-r-err-date" data-err="as_of_date"></div>
                    </div>
                    <div class="rp-field">
                        <label class="rp-label" for="tr-r-actual" id="tr-r-actual-label">Actual balance</label>
                        <input class="rp-input" type="number" step="0.01" id="tr-r-actual" name="actual_balance" placeholder="0.00">
                        <div class="rp-field-err" id="tr-r-err-actual" data-err="actual_balance"></div>
                    </div>
                </div>
                <div class="tr-recon-compare" id="tr-recon-compare">
                    <div class="tr-recon-row">
                        <span class="tr-recon-lbl">Book balance</span>
                        <span class="tr-recon-val" id="tr-r-computed">&mdash;</span>
                    </div>
                    <div class="tr-recon-row">
                        <span class="tr-recon-lbl">Actual balance</span>
                        <span class="tr-recon-val" id="tr-r-actual-echo">&mdash;</span>
                    </div>
                    <div class="tr-recon-status" id="tr-r-status" role="status"></div>
                </div>
                <div class="rp-field" id="tr-r-expl-field" hidden>
                    <label class="rp-label" for="tr-r-explanation"><span id="tr-r-expl-label">Explanation</span> <span class="tr-req-flag" id="tr-r-expl-req">(required: the balances don&rsquo;t match)</span></label>
                    <textarea class="rp-textarea" id="tr-r-explanation" name="explanation" maxlength="500" placeholder="Why does the actual balance differ from the book balance?"></textarea>
                    <div class="rp-field-err" id="tr-r-err-expl" data-err="explanation"></div>
                </div>
                <div class="rp-field-err rp-field-err-form" data-err="_form" role="alert"></div>
            </div>
            <div class="rp-modal-foot">
                <button class="rp-btn" type="button" data-rp-modal-close>Cancel</button>
                <button class="rp-btn rp-btn-primary" type="submit" id="tr-r-save">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Statement period -->
<div class="rp-modal-overlay" id="tr-stmt-overlay" aria-hidden="true">
    <div class="rp-modal" role="dialog" aria-modal="true" aria-labelledby="tr-stmt-title">
        <div class="rp-modal-head">
            <h2 id="tr-stmt-title">Print a statement</h2>
            <button class="rp-modal-close" type="button" data-rp-modal-close aria-label="Close">&times;</button>
        </div>
        <form id="tr-stmt-form" autocomplete="off" novalidate>
            <div class="rp-modal-body">
                <p class="tr-recon-intro">Opens a printable page with the opening and closing balance, totals by category, reconciliations, voided entries, and signature lines. It covers every entry in the period; ledger filters don&rsquo;t apply.</p>
                <div class="rp-field-row">
                    <div class="rp-field">
                        <label class="rp-label" for="tr-s-from">From</label>
                        <input class="rp-input" type="text" id="tr-s-from" name="from" placeholder="Select date">
                        <div class="rp-field-err" id="tr-s-err-from" data-err="from"></div>
                    </div>
                    <div class="rp-field">
                        <label class="rp-label" for="tr-s-to">To</label>
                        <input class="rp-input" type="text" id="tr-s-to" name="to" placeholder="Select date">
                        <div class="rp-field-err" id="tr-s-err-to" data-err="to"></div>
                    </div>
                </div>
                <div class="rp-field-err rp-field-err-form" data-err="_form" role="alert"></div>
            </div>
            <div class="rp-modal-foot">
                <button class="rp-btn" type="button" data-rp-modal-close>Cancel</button>
                <button class="rp-btn rp-btn-primary" type="submit" id="tr-s-open">Open statement</button>
            </div>
        </form>
    </div>
</div>

<script>
window.TrConfig = {
    ajax:            <?= $js($ajaxBase) ?>,
    duesAjax:        <?= $js($duesAjax) ?>,
    uir:             <?= $js(UIR) ?>,
    orgName:         <?= $js($org_name) ?>,
    ownerLabel:      <?= $js($ownerLabel) ?>,
    inventoryUrl:    <?= $js($siblingLink) ?>,
    ownerType:       <?= $js($isPark ? 'park' : 'kingdom') ?>,
    ownerId:         <?= (int)$owner_id ?>,
    kingdomId:       <?= (int)($kingdom_id ?? 0) ?>,
    categories:      <?= $js((object)$catFlat) ?>,
    categoryGroups:  <?= $js($categories) ?>,
    methods:         <?= $js((object)$methods) ?>,
    utcOffset:       <?= (int)date('Z') ?>,
    hasOpening:      <?= $has_opening ? 'true' : 'false' ?>,
    openingDate:     <?= $js((string)($opening_date ?? '')) ?>,
    initialLedger:   <?= $js($ledger) ?>,
    reconciliations: <?= $js($reconciliations) ?>
};
</script>

<script>
/* =====================================================
   Treasury — ledger, summary, entry / reconcile / statement dialogs
   ===================================================== */
(function () {
    'use strict';

    var app = document.getElementById('tr-app');
    if (!app) { return; }
    var cfg = window.TrConfig || {};
    var money = RpFmt.money, fmtDate = RpFmt.date, esc = RpFmt.escape;
    var DATE_RE = /^\d{4}-\d{2}-\d{2}$/;

    function $id(id) { return document.getElementById(id); }
    function methodLabel(m) { return (cfg.methods && cfg.methods[m]) || m || ''; }
    function catLabel(k) { return (cfg.categories && cfg.categories[k]) || k || ''; }
    function isoOf(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
    function todayIso() { return isoOf(new Date()); }
    /* Today by the server's clock, which decides what counts as a future date. */
    function serverToday() { return new Date(Date.now() + cfg.utcOffset * 1000).toISOString().slice(0, 10); }

    /* ---- server calls: resolve with `detail`, reject with a message fit to show ---- */
    function failMessage(j, fallback) {
        if (j && j.status === 5 && j.error === 'Not logged in') { return 'Your session has ended. Log in again to continue.'; }
        if (j && typeof j.detail === 'string' && j.detail) { return j.detail; }
        return (j && j.error) || fallback;
    }
    function request(url, opts, fallback) {
        return fetch(url, Object.assign({ credentials: 'same-origin' }, opts || {}))
            .then(function (r) { return r.json(); })
            .catch(function () { throw new Error(fallback + ' Check your connection and try again.'); })
            .then(function (j) {
                if (!j || j.status !== 0) {
                    var err = new Error(failMessage(j, fallback));
                    err.detail = j && j.detail;
                    throw err;
                }
                return j.detail;
            });
    }
    // cfg.ajax already ends in '?Route=...'; append params with '&' (a 2nd '?' breaks routing).
    function getJson(action, params, fallback) {
        var q = new URLSearchParams(params || {}).toString();
        return request(cfg.ajax + action + (q ? '&' + q : ''), null, fallback);
    }
    function postTo(url, data, fallback) {
        return request(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams(data).toString()
        }, fallback);
    }
    function postForm(action, data, fallback) { return postTo(cfg.ajax + action, data, fallback); }
    function postDues(action, data, fallback) { return postTo(cfg.duesAjax + action, data, fallback); }

    /* ---- toasts (auto-dismiss, paused while hovered or focused) ---- */
    function toast(msg, opts) {
        opts = opts || {};
        var t = document.createElement('div');
        t.className = 'tr-toast' + (opts.warn ? ' tr-toast-warn' : '');
        var m = document.createElement('span');
        m.className = 'tr-toast-msg'; m.textContent = msg;
        t.appendChild(m);
        var timer = null;
        function dismiss() { clearTimeout(timer); if (t.parentNode) { t.parentNode.removeChild(t); } }
        function arm() { clearTimeout(timer); timer = setTimeout(dismiss, opts.action ? 10000 : 5000); }
        function button(label, fn) {
            var b = document.createElement('button');
            b.type = 'button'; b.textContent = label;
            b.addEventListener('click', function () {
                var hadFocus = t.contains(document.activeElement);
                dismiss();
                if (hadFocus) { focusLedger(); }
                if (fn) { fn(); }
            });
            t.appendChild(b);
            return b;
        }
        if (opts.action) { button(opts.action.label, opts.action.onClick); }
        button('\u00d7').setAttribute('aria-label', 'Dismiss');
        ['mouseenter', 'focusin'].forEach(function (e) { t.addEventListener(e, function () { clearTimeout(timer); }); });
        ['mouseleave', 'focusout'].forEach(function (e) { t.addEventListener(e, arm); });
        $id('tr-toasts').appendChild(t);
        arm();
    }
    function focusLedger() {
        var p = document.querySelector('.rp-tabpanel:not([hidden])');
        if (p) { p.focus({ preventScroll: true }); }
    }

    /* ---- date fields: flatpickr with a readable altInput that keeps its label ---- */
    function datePicker(input, opts) {
        if (!window.flatpickr) { return null; }
        var fp = flatpickr(input, Object.assign({
            dateFormat: 'Y-m-d', altInput: true, altFormat: 'M j, Y', allowInput: false, disableMobile: true
        }, opts || {}));
        if (fp.altInput) {
            fp.altInput.id = input.id + '-alt';
            var lbl = document.querySelector('label[for="' + input.id + '"]');
            if (lbl) { lbl.htmlFor = fp.altInput.id; }
        }
        return fp;
    }
    function setDate(fp, input, iso) { if (fp) { fp.setDate(iso || null, true); } else { input.value = iso || ''; } }

    /* ---- inline form errors: clear as soon as the field is fixed; first invalid field gets focus ----
       validators: { fieldName: function () -> error message or '' } */
    function formErrors(form, validators) {
        function errEl(field) { return form.querySelector('[data-err="' + field + '"]'); }
        function control(wrap) {
            return Array.prototype.filter.call(wrap.querySelectorAll('input:not([type="hidden"]):not([type="checkbox"]), select, textarea, .rp-seg button'),
                function (el) { return el.getClientRects().length > 0; })[0] || null;
        }
        function mark(field, msg) {
            var el = errEl(field);
            if (!el) { return; }
            el.textContent = msg || '';
            if (field === '_form') { el.style.display = msg ? 'block' : 'none'; return; }
            var wrap = el.closest('.rp-field');
            wrap.classList.toggle('rp-has-err', !!msg);
            Array.prototype.forEach.call(wrap.querySelectorAll('[aria-invalid]'), function (c) {
                c.removeAttribute('aria-invalid'); c.removeAttribute('aria-describedby');
            });
            var c = msg ? control(wrap) : null;
            if (c) { c.setAttribute('aria-invalid', 'true'); c.setAttribute('aria-describedby', el.id); }
        }
        function recheck(wrap) {
            if (!wrap || !wrap.classList.contains('rp-has-err')) { return; }
            var el = wrap.querySelector('[data-err]');
            var field = el && el.getAttribute('data-err');
            if (field && validators[field]) { mark(field, validators[field]()); }
        }
        function onEdit(e) { recheck(e.target.closest('.rp-field')); }
        form.addEventListener('input', onEdit);
        form.addEventListener('change', onEdit);
        return {
            mark: mark,
            recheck: function (field) { var el = errEl(field); if (el) { recheck(el.closest('.rp-field')); } },
            clear: function () { mark('_form', ''); Object.keys(validators).forEach(function (f) { mark(f, ''); }); },
            validate: function () {
                mark('_form', '');
                var ok = true;
                Object.keys(validators).forEach(function (f) { var m = validators[f](); mark(f, m); if (m) { ok = false; } });
                if (!ok) {
                    var c = control(form.querySelector('.rp-field.rp-has-err'));
                    if (c) { c.focus(); }
                }
                return ok;
            }
        };
    }

    /* ---- player search: a kn-ac-results dropdown under a text input ----
       o: { url: fn(term), onPick: fn({id, name}), onClear: fn (on every edit), emptyText? }. Returns { close }. */
    function bindPlayerSearch(input, results, o) {
        var timer = null;
        function open() { window.tnPositionAcFixed(input, results); results.classList.add('kn-ac-open'); }
        function close() { clearTimeout(timer); results.classList.remove('kn-ac-open'); results.innerHTML = ''; }
        function run() {
            clearTimeout(timer);
            if (o.onClear) { o.onClear(); }
            var term = input.value.trim();
            if (term.length < 2) { close(); return; }
            timer = setTimeout(function () {
                fetch(o.url(term), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        // Drop a stale response: the input changed (or blurred) while it was in flight.
                        if (input.value.trim() !== term || document.activeElement !== input) { return; }
                        if (!Array.isArray(data) || !data.length) {
                            results.innerHTML = '<div class="kn-ac-item tr-ac-empty">' + esc(o.emptyText || 'No players found') + '</div>';
                            open();
                            return;
                        }
                        results.innerHTML = data.map(function (p) {
                            var meta = (p.KAbbr || '') + (p.PAbbr ? ':' + p.PAbbr : '');
                            return '<div class="kn-ac-item" data-id="' + Number(p.MundaneId) +
                                '" data-name="' + encodeURIComponent(p.Persona || '') + '">' +
                                esc(p.Persona || '') + ' <span class="tr-ac-meta">(' + esc(meta) + ')' + (p.Active === 0 ? ', inactive' : '') + '</span></div>';
                        }).join('');
                        open();
                    })
                    .catch(close);
            }, 250);
        }
        function choose(item) {
            var picked = { id: item.getAttribute('data-id') || '0', name: decodeURIComponent(item.getAttribute('data-name') || '') };
            input.value = picked.name;
            close();
            o.onPick(picked);
        }
        input.addEventListener('input', run);
        input.addEventListener('blur', close);
        input.addEventListener('keydown', function (e) {
            if (!results.classList.contains('kn-ac-open')) { return; }
            // preventDefault so Escape closes the list, not the whole dialog.
            if (e.key === 'Escape') { e.preventDefault(); close(); return; }
            var items = Array.prototype.slice.call(results.querySelectorAll('.kn-ac-item[data-id]'));
            if (!items.length) { return; }
            var idx = items.findIndex(function (i) { return i.classList.contains('kn-ac-focused'); });
            if (e.key === 'Enter') { e.preventDefault(); choose(items[Math.max(idx, 0)]); return; }
            if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') { return; }
            e.preventDefault();
            if (idx >= 0) { items[idx].classList.remove('kn-ac-focused'); }
            idx = e.key === 'ArrowDown' ? Math.min(idx + 1, items.length - 1) : Math.max(idx - 1, 0);
            items[idx].classList.add('kn-ac-focused');
            items[idx].scrollIntoView({ block: 'nearest' });
        });
        // Keep focus in the input while picking, so its blur-close doesn't eat the click.
        results.addEventListener('mousedown', function (e) { e.preventDefault(); });
        results.addEventListener('click', function (e) {
            var item = e.target.closest('.kn-ac-item[data-id]');
            if (item) { choose(item); }
        });
        // The fixed dropdown must follow its input when the dialog scrolls or the window changes.
        function follow(e) {
            if (e.target !== results && results.classList.contains('kn-ac-open')) { window.tnPositionAcFixed(input, results); }
        }
        (input.closest('.rp-modal-overlay') || document).addEventListener('scroll', follow, true);
        window.addEventListener('resize', follow);
        return { close: close };
    }

    /* =====================================================
       Ledger
       ===================================================== */
    var state = { from: '', to: '', category: '', direction: '', q: '', voided: false };
    var ledgerDT = null, ledgerRows = {}, ledgerToken = 0;

    function filterParams() {
        return {
            from: state.from, to: state.to, category: state.category, direction: state.direction,
            q: state.q, include_deleted: state.voided ? '1' : ''
        };
    }
    function filterCount() {
        return filterChips().length;
    }
    function filterChips() {
        return [
            ['from', 'From', fmtDate(state.from)], ['to', 'To', fmtDate(state.to)], ['category', 'Category', catLabel(state.category)],
            ['direction', 'Direction', state.direction === 'debit' ? 'Out only' : 'In only']
        ].filter(function (c) { return state[c[0]] !== ''; });
    }
    function entryName(r) {
        return (catLabel(r.Category) || 'Entry') + ', ' + money(r.Amount) + (r.Direction === 'debit' ? ' out' : ' in');
    }

    /* Swap a table for a loading / empty / error message. msg null shows the table. */
    function showState(stateId, wrapId, msg, opts) {
        opts = opts || {};
        var box = $id(stateId), wrap = $id(wrapId);
        if (box.contains(document.activeElement)) { focusLedger(); }   // its button is about to go away
        box.hidden = msg == null;
        if (wrap) { wrap.hidden = msg != null; }
        box.classList.toggle('tr-state-error', !!opts.error);
        box.setAttribute('role', opts.error ? 'alert' : 'status');
        box.innerHTML = '';
        if (msg == null) { return; }
        var p = document.createElement('p'); p.textContent = msg; box.appendChild(p);
        if (opts.action) {
            var b = document.createElement('button');
            b.type = 'button'; b.className = 'rp-btn'; b.textContent = opts.action.label;
            b.addEventListener('click', opts.action.onClick);
            box.appendChild(b);
        }
    }

    function numCell(show, value, cls) {
        return function (d, type, r) {
            if (type === 'display') { return show(r) ? '<span class="tr-amt ' + (cls || '') + '">' + money(value(r)) + '</span>' : ''; }
            return show(r) ? Number(value(r)) : -1e15;   // blanks sort below any real amount
        };
    }
    function byText(text, html) {
        return function (d, type, r) { return type === 'display' ? html(r) : text(r).toLowerCase(); };
    }
    /* Counterparty cell — link to the player profile when one is attached. */
    function cpCell(r) {
        var name = esc(r.Counterparty || '');
        if (name && r.CounterpartyPlayerId > 0) {
            return '<a href="' + esc(cfg.uir + 'Player/profile/' + Number(r.CounterpartyPlayerId)) + '">' + name + '</a>';
        }
        return name;
    }
    /* The reference, then whatever columns the width has folded away (reports.css, .rp-fold-*). */
    function foldLine(r) {
        var parts = [['', r.ReferenceNo ? 'Ref # ' + esc(r.ReferenceNo) : ''], ['rp-unfold-md', cpCell(r)],
            ['rp-unfold-md', esc(methodLabel(r.PaymentMethod))], ['rp-unfold-sm', esc(catLabel(r.Category))]];
        return '<span class="rp-record-sub rp-fold-line">' + parts.map(function (p) {
            return p[1] ? '<span class="' + p[0] + '">' + p[1] + '</span>' : '';
        }).join('') + '</span>';
    }
    function linkBadges(r) {
        return [[r.DuesId, 'Dues'], [r.RefundOf, 'Refund'], [r.Refunded, 'Refunded'], [r.Received, 'Received by kingdom']]
            .map(function (b) { return b[0] ? '<span class="rp-badge tr-badge-link">' + b[1] + '</span>' : ''; }).join('');
    }
    function descCell(r) {
        return '<span class="tr-desc">' + (r.Description ? esc(r.Description) : '<span class="rp-wr-muted">No description</span>') + '</span>' +
            (r.Voided ? '<span class="rp-badge tr-badge-void">Voided</span>' : '') +
            linkBadges(r) +
            foldLine(r) +
            (r.Voided ? '<span class="rp-record-sub">Voided ' + esc(fmtDate(r.VoidedAt)) + '</span>' : '');
    }
    function menuCell(r) {
        return '<button class="rp-row-menu-btn" type="button" data-rp-row-menu data-id="' + Number(r.Id) + '" aria-haspopup="menu" aria-expanded="false" ' +
            'aria-label="Actions for ' + esc(entryName(r) + ', ' + fmtDate(r.Date)) + '"><i class="fas fa-ellipsis-h" aria-hidden="true"></i></button>';
    }
    /* Cards on phones: name each cell, and drop the empty ones. */
    function labelCells(tr, labels, blankable) {
        Array.prototype.forEach.call(tr.cells, function (td, i) {
            td.setAttribute('data-label', labels[i] || '');
            if (blankable && !td.firstElementChild && td.textContent.trim() === '') { td.classList.add('rp-td-hide-m'); }
        });
    }
    var DT_BASE = {
        dom: 'rt<"tr-dt-foot"lip>', autoWidth: false, searching: false, pageLength: 25,
        lengthMenu: [[25, 50, 100, -1], [25, 50, 100, 'All']], data: []
    };
    var DT_LANG = { lengthMenu: 'Show _MENU_', paginate: { previous: 'Previous', next: 'Next' } };

    function ledgerTable() {
        if (ledgerDT) { return ledgerDT; }
        var cols = ['Date', 'Description', 'Category', 'Counterparty', 'Method', 'In', 'Out', 'Balance', ''];
        ledgerDT = jQuery('#tr-ledger').DataTable(Object.assign({}, DT_BASE, {
            deferRender: true,
            order: [[0, 'desc']],
            language: Object.assign({ info: '_START_ to _END_ of _TOTAL_ entries', infoEmpty: '', zeroRecords: '' }, DT_LANG),
            columns: [
                // Sorts by ledger position, so same-day entries keep their running-balance order.
                { data: null, className: 'tr-td-date', render: function (d, type, r) { return type === 'display' ? esc(fmtDate(r.Date)) : r._seq; } },
                { data: null, className: 'rp-td-primary', render: byText(function (r) { return r.Description || ''; }, descCell) },
                { data: null, className: 'rp-fold-sm', render: byText(function (r) { return catLabel(r.Category); }, function (r) { return esc(catLabel(r.Category)); }) },
                { data: null, className: 'rp-fold-md', render: byText(function (r) { return r.Counterparty || ''; }, cpCell) },
                { data: null, className: 'rp-fold-md', render: byText(function (r) { return methodLabel(r.PaymentMethod); }, function (r) { return esc(methodLabel(r.PaymentMethod)); }) },
                { data: null, type: 'num', className: 'rp-num', render: numCell(function (r) { return r.Direction === 'credit'; }, function (r) { return r.Amount; }, 'rp-tone-pos') },
                { data: null, type: 'num', className: 'rp-num', render: numCell(function (r) { return r.Direction === 'debit'; }, function (r) { return r.Amount; }, 'rp-tone-neg') },
                { data: null, type: 'num', className: 'rp-num', render: numCell(function (r) { return r.RunningBalance != null; }, function (r) { return r.RunningBalance; }) },
                { data: null, className: 'rp-col-actions', render: function (d, type, r) { return type === 'display' ? menuCell(r) : ''; } }
            ],
            columnDefs: [{ targets: 'rp-col-actions', orderable: false }],
            createdRow: function (tr, r) {
                if (r.Voided) { tr.classList.add('tr-voided'); }
                labelCells(tr, cols, true);
            }
        }));
        // The table's order is the truth; the select shows it (blank for an order it doesn't offer).
        jQuery('#tr-ledger').on('order.dt', function () { $id('tr-sort').value = (ledgerDT.order()[0] || []).slice(0, 2).join(':'); });
        return ledgerDT;
    }

    function renderLedger(d, keepPage) {
        var rows = d.Rows || [];
        ledgerRows = {};
        rows.forEach(function (r, i) { r._seq = rows.length - i; ledgerRows[r.Id] = r; });   // server order is newest first

        // Redrawing replaces every row, so put focus back where it was.
        var active = document.activeElement;
        var focusId = active && active.closest && active.closest('#tr-ledger') ? active.getAttribute('data-id') : null;

        $id('tr-bal').textContent = money(d.CurrentBalance);
        $id('tr-bal').classList.toggle('rp-tone-neg', Number(d.CurrentBalance) < 0);
        cfg.openingDate = String(d.OpeningDate || '').slice(0, 10);
        $id('tr-open').textContent = d.OpeningBalance == null ? 'Not set' : money(d.OpeningBalance);
        $id('tr-in').textContent = money(d.TotalIn);
        $id('tr-out').textContent = money(d.TotalOut);
        $id('tr-voided-count').textContent = d.VoidedCount ? ' (' + d.VoidedCount + ')' : '';
        var filtered = filterCount() > 0 || state.q !== '';
        $id('tr-status-note').classList.toggle('rp-status-note-key', filtered);   // small screens keep only this one
        // In and Out follow the filters; the two balances never do. Only claim the sum when it holds.
        $id('tr-in-label').textContent = filtered ? 'In (filtered)' : 'In';
        $id('tr-out-label').textContent = filtered ? 'Out (filtered)' : 'Out';
        $id('tr-status-note').textContent = filtered ? 'In and Out cover the filtered entries only. The balances cover everything.'
            : (cfg.openingDate ? 'Opening balance on ' + fmtDate(cfg.openingDate) + ', plus In, minus Out, is the Balance.' : '');

        if (!rows.length) {
            if (filtered) {
                showState('tr-ledger-state', 'tr-ledger-wrap', 'No entries match your search or filters.', { action: { label: 'Clear filters', onClick: resetFilters } });
            } else {
                showState('tr-ledger-state', 'tr-ledger-wrap', d.VoidedCount ? 'Every entry has been voided. Turn on Show voided to see them.'
                    : 'No entries yet. Use Add entry to record the first one.');
            }
        } else {
            if (!window.jQuery || !jQuery.fn.DataTable) {
                showState('tr-ledger-state', 'tr-ledger-wrap', 'The ledger table could not load. Reload the page to try again.', { error: true });
                return;
            }
            showState('tr-ledger-state', 'tr-ledger-wrap', null);
            ledgerTable().clear().rows.add(rows).draw(keepPage ? false : true);
        }
        if (focusId) {
            var again = document.querySelector('#tr-ledger [data-id="' + focusId + '"]');
            if (again) { again.focus({ preventScroll: true }); } else { focusLedger(); }
        }
    }

    function loadLedger(keepPage) {
        var token = ++ledgerToken;
        return getJson('ledger', Object.assign(filterParams(), { page: 1, per: 100000 }), 'The ledger could not be loaded.')
            .then(function (d) {
                if (token !== ledgerToken) { return; }   // a newer filter change is in flight
                renderLedger(d, keepPage);
                if (!keepPage) { $id('tr-live').textContent = d.Total === 1 ? '1 entry shown' : d.Total + ' entries shown'; }
            })
            .catch(function (e) {
                if (token !== ledgerToken) { return; }
                ['tr-bal', 'tr-open', 'tr-in', 'tr-out'].forEach(function (id) { $id(id).textContent = '\u2014'; });
                $id('tr-status-note').textContent = '';
                showState('tr-ledger-state', 'tr-ledger-wrap', e.message, { error: true, action: { label: 'Try again', onClick: function () { loadLedger(); } } });
            });
    }

    /* Reload everything a change can affect. */
    function refreshAll(toFirstPage) {
        summaryStale = true;
        var jobs = [loadLedger(!toFirstPage), loadRecons()];
        if (tabs && tabs.current() === 'tr-panel-summary') { jobs.push(loadSummary()); }
        refreshFns.forEach(function (fn) {
            jobs.push(Promise.resolve().then(fn).catch(function (e) { console.error(e); }));
        });
        // Re-baseline the poll so our own change doesn't trigger a second refetch.
        return Promise.all(jobs).then(syncRevision);
    }

    /* ---- live refresh: poll a cheap revision token; refetch only on a real change ---- */
    var lastRev = null;
    var refreshFns = [], tabFns = {};   // filled by the dues scripts through TrPage
    function busy() { return !!document.querySelector('.rp-modal-overlay.rp-open') || RpDrawer.isOpen() || RpRowMenu.isOpen(); }
    function syncRevision() {
        return getJson('rev', null, '').then(function (d) { lastRev = d.Rev; }).catch(function () {});
    }
    function checkRevision() {
        if (document.hidden || busy()) { return; }
        getJson('rev', null, '').then(function (d) {
            if (lastRev === null) { lastRev = d.Rev; return; }
            if (d.Rev !== lastRev && !busy()) { lastRev = d.Rev; refreshAll(); }
        }).catch(function () {});
    }

    /* ---- filters: every change goes to the server, so the export matches the table ---- */
    var fpFrom = null, fpTo = null;
    /* Phones keep Show voided in the filter panel, so there a chip has to say it is on. */
    var phone = RpToolpage.phone;
    function placeVoided() {
        var slot = $id('tr-voided-slot'), toggle = $id('tr-voided-toggle'), chips = $id('tr-chips');
        slot.hidden = !phone.matches;
        if (phone.matches) { slot.appendChild(toggle); } else { chips.parentNode.insertBefore(toggle, chips); }
    }
    function syncFilterUi() {
        var chips = filterChips();
        if (phone.matches && state.voided) { chips.push(['voided', 'Voided', 'shown']); }
        RpFilters.setCount('tr-filter-toggle', chips.length);
        RpFilters.setChips('tr-chips', 'tr-filter-toggle', chips, function (key) { clearFilter(key); filtersChanged(); });
    }
    phone.addEventListener('change', function () { placeVoided(); syncFilterUi(); });
    placeVoided();
    function filtersChanged() {
        syncFilterUi();
        summaryStale = true;
        loadLedger();
    }
    /* Drop one filter and empty its field; the caller reloads. */
    function clearFilter(key) {
        if (key === 'voided') { state.voided = $id('tr-f-voided').checked = false; return; }
        var fp = { from: fpFrom, to: fpTo }[key];
        // clear(false) — don't fire onChange, the caller reloads once at the end.
        if (fp) { fp.clear(false); } else { $id({ from: 'tr-f-from', to: 'tr-f-to', category: 'tr-f-cat', direction: 'tr-f-dir' }[key]).value = ''; }
        state[key] = '';
    }
    function resetFilters() {
        ['from', 'to', 'category', 'direction'].forEach(clearFilter);
        if (phone.matches) { clearFilter('voided'); }   // there, it is one of the panel's filters
        $id('tr-f-q').value = ''; state.q = '';
        filtersChanged();
    }
    (function bindFilters() {
        function onDate(key) { return function (sel, str) { state[key] = str || ''; filtersChanged(); }; }
        fpFrom = datePicker($id('tr-f-from'), { onChange: onDate('from') });
        fpTo = datePicker($id('tr-f-to'), { onChange: onDate('to') });
        $id('tr-f-cat').addEventListener('change', function () { state.category = this.value; filtersChanged(); });
        $id('tr-f-dir').addEventListener('change', function () { state.direction = this.value; filtersChanged(); });
        $id('tr-f-voided').addEventListener('change', function () { state.voided = this.checked; syncFilterUi(); loadLedger(); });
        $id('tr-sort').addEventListener('change', function () {
            var p = this.value.split(':');
            if (ledgerDT) { ledgerDT.order([[Number(p[0]), p[1]]]).draw(); }
        });
        $id('tr-f-voided').checked = false;   // browsers restore checkbox state on reload
        $id('tr-f-reset').addEventListener('click', resetFilters);
        var timer = null, q = $id('tr-f-q');
        q.value = ''; $id('tr-sort').value = '0:desc'; $id('tr-f-cat').value = ''; $id('tr-f-dir').value = '';
        q.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(function () {
                var v = q.value.trim();
                if (v !== state.q) { state.q = v; loadLedger(); }
            }, 250);
        });
    })();

    /* ---- row menu: Edit, History, Void (voided rows: Restore, History) ---- */
    RpRowMenu.bind($id('tr-ledger'), function (trigger) {
        var r = ledgerRows[trigger.getAttribute('data-id')];
        if (!r) { return []; }
        var history = { label: 'History', icon: 'fa-clock-rotate-left', onClick: function () { openHistory(r); } };
        if (r.Voided) {
            return [{ label: 'Restore', icon: 'fa-rotate-left', onClick: function () { restoreEntry(r); } }, history];
        }
        return [
            { label: 'Edit', icon: 'fa-pen', onClick: function (t) { openEdit(r.Id, t); } },
            history,
            { divider: true },
            { label: 'Void', icon: 'fa-ban', danger: true, onClick: function () { voidEntry(r); } }
        ];
    });

    function voidEntry(r) {
        var askDues = r.DuesId && !r.DuesRevoked, revoke = askDues;
        var choice = function (value, label, checked) {
            return '<label class="tr-void-choice"><input type="radio" name="tr-void-dues" value="' + value + '"' +
                (checked ? ' checked' : '') + '> <span>' + label + '</span></label>';
        };
        RpModal.confirm({
            title: 'Void this entry?',
            bodyHtml: '<p style="margin:0 0 10px"><strong>' + esc(entryName(r)) + '</strong>, dated ' + esc(fmtDate(r.Date)) +
                (r.Description ? '<br>' + esc(r.Description) : '') + '</p>' +
                '<p style="margin:0">It leaves the balance, but the entry and its history stay on record. You can restore it later.</p>' +
                (askDues ? '<div style="margin-top:8px">' + choice('1', 'Void it and revoke the dues', true) +
                    choice('0', 'Void it, keep the dues', false) + '</div>' : ''),
            confirmLabel: 'Void entry',
            danger: true,
            onConfirm: function () {
                // A linked entry goes through the dues endpoint; TreasuryAjax never touches the dues.
                var job = r.DuesId
                    ? postDues('voidentry', { id: r.Id, also_revoke: revoke ? '1' : '0' }, 'The entry could not be voided.')
                    : postForm('deleteentry', { id: r.Id }, 'The entry could not be voided.');
                job.then(function () {
                    var after = Object.assign({}, r, { DuesRevoked: r.DuesRevoked || revoke });
                    toast('Voided ' + entryName(r) + (revoke ? ' and revoked the dues.' : '.'),
                        { action: { label: 'Undo', onClick: function () { restoreEntry(after); } } });
                    return refreshAll();
                }).catch(function (e) { toast(e.message, { warn: true }); });
            }
        });
        // confirm() removes its body before onConfirm runs, so the choice is kept as it changes.
        Array.prototype.forEach.call(document.querySelectorAll('input[name="tr-void-dues"]'), function (radio) {
            radio.addEventListener('change', function () { revoke = this.value === '1'; });
        });
    }
    function restoreEntry(r) {
        var job = r.DuesId
            ? postDues('restoreentry', { id: r.Id }, 'The entry could not be restored.')
            : postForm('restoreentry', { id: r.Id }, 'The entry could not be restored.');
        job.then(function (d) {
            var still = r.DuesId && r.DuesRevoked && !(d && d.DuesRestored);
            toast('Restored ' + entryName(r) + '.' + (still ? ' The dues are still revoked.' : ''));
            return refreshAll();
        }).catch(function (e) { toast(e.message, { warn: true }); });
    }

    /* ---- History drawer ---- */
    var ACTIONS = { create: 'Added', edit: 'Edited', 'delete': 'Voided', restore: 'Restored' };
    var HIST_FIELDS = [
        ['entry_date', 'Date', fmtDate],
        ['direction', 'Type', function (v) { return v === 'debit' ? 'Money out' : (v === 'credit' ? 'Money in' : ''); }],
        ['amount', 'Amount', function (v) { return v === '' ? '' : money(v); }],
        ['category', 'Category', catLabel],
        ['payment_method', 'Method', methodLabel],
        ['description', 'Description', String],
        ['counterparty', 'Counterparty', String],
        ['reference_no', 'Reference #', String]
    ];
    function histChanges(h) {
        var before = h.Before || {}, after = h.After || {};
        if (h.Action === 'delete' || h.Action === 'restore') { return ''; }
        var out = HIST_FIELDS.map(function (f) {
            // Format both sides first: the log mixes "25.00" with 25, and null with ''.
            var a = f[2](before[f[0]] == null ? '' : before[f[0]]);
            var b = f[2](after[f[0]] == null ? '' : after[f[0]]);
            if (h.Action === 'create') { return b === '' ? '' : '<div>' + f[1] + ': ' + esc(b) + '</div>'; }
            if (a === b) { return ''; }
            return '<div>' + f[1] + ': ' + (a === '' ? '<em>blank</em>' : '<del>' + esc(a) + '</del>') + ' &rarr; ' + (b === '' ? '<em>blank</em>' : esc(b)) + '</div>';
        }).join('');
        if (h.Action === 'edit' && Number(before.counterparty_player_id || 0) !== Number(after.counterparty_player_id || 0)) {
            out += '<div>' + (Number(after.counterparty_player_id || 0) ? 'Linked to a player' : 'Player link removed') + '</div>';
        }
        return out || '<div class="rp-wr-muted">Saved with no changes</div>';
    }
    function openHistory(r) {
        var dr = RpDrawer.open({ title: 'History: ' + entryName(r), html: '<p role="status">Loading\u2026</p>' });
        getJson('history', { id: r.Id }, 'The history could not be loaded.').then(function (d) {
            var rows = (d.Rows || []).slice().reverse();
            if (!rows.length) { dr.setContent('<p>No history was recorded for this entry.</p>'); return; }
            dr.setContent('<ol class="rp-history-list">' + rows.map(function (h) {
                var body = histChanges(h);
                return '<li class="rp-history-item"><div class="rp-history-meta"><strong>' + esc(ACTIONS[h.Action] || h.Action) + '</strong> by ' +
                    esc(h.ChangedByName || 'an unknown player') + ', ' + esc(RpFmt.datetime(h.ChangedAt)) + '</div>' +
                    (body ? '<div class="rp-history-body">' + body + '</div>' : '') + '</li>';
            }).join('') + '</ol>');
        }).catch(function (e) { dr.setContent('<p role="alert">' + esc(e.message) + '</p>'); });
    }

    /* =====================================================
       Add / Edit entry
       ===================================================== */
    var form      = $id('tr-entry-form');
    var idInput   = $id('tr-e-id');
    var editVersion = '';   // of the entry being edited; the server refuses the save if it changed since
    var dirSeg    = $id('tr-e-dir-seg');
    var dirHidden = $id('tr-e-direction');
    var methodSeg = $id('tr-e-method-seg');
    var methodHid = $id('tr-e-method');
    var catSelect = $id('tr-e-category');
    var dateInput = $id('tr-e-date');
    var amountInput = $id('tr-e-amount');
    var amountHint  = $id('tr-e-amount-hint');
    var savedNote   = $id('tr-e-saved');
    var saveBtn     = $id('tr-e-save');
    var anotherBtn  = $id('tr-e-save-another');
    var overlay     = $id('tr-entry-overlay');
    var fpEntry     = datePicker(dateInput);

    // backdrop:false — a stray click outside must not throw away a half-filled form.
    var entryModal = RpModal.attach(overlay, { initialFocus: '#tr-e-amount', backdrop: false, guardDirty: true, onClose: function () { playerSearch.close(); } });

    var cpLabel    = $id('tr-e-cp-label');
    var cpText     = $id('tr-e-counterparty');
    var toPlayerCb = $id('tr-e-toplayer');
    var playerText = $id('tr-e-player-text');
    var playerId   = $id('tr-e-counterparty-player-id');
    var playerRes  = $id('tr-e-player-results');

    var entryErrs = formErrors(form, {
        entry_date: function () {
            if (!DATE_RE.test(dateInput.value)) { return 'Choose a date.'; }
            // Entries before the opening balance are never counted (the server refuses them too).
            if (cfg.openingDate && dateInput.value < cfg.openingDate.slice(0, 10)) {
                return 'This is before your opening balance (' + fmtDate(cfg.openingDate) + ').';
            }
            return '';
        },
        amount: function () {
            var v = amountInput.value.trim();
            if (!/^(\d+\.?\d{0,2}|\.\d{1,2})$/.test(v)) { return v === '' ? 'Enter an amount.' : 'Enter dollars and cents, like 25.00.'; }
            if (!(parseFloat(v) > 0)) { return 'Enter an amount greater than zero.'; }
            return parseFloat(v) >= 1e10 ? 'That amount is too large.' : '';
        },
        category: function () { return catSelect.value ? '' : 'Choose a category.'; },
        payment_method: function () { return methodHid.value ? '' : 'Choose a payment method.'; },
        counterparty_player_id: function () {
            return toPlayerCb.checked && !(parseInt(playerId.value, 10) > 0) ? 'Pick a player from the list.' : '';
        }
    });

    /* Amount: strip signs, commas and symbols, and explain on Money out. */
    amountInput.addEventListener('input', function () {
        var raw = amountInput.value;
        var cleaned = raw.replace(/[^0-9.]/g, '');
        if (cleaned !== raw) {
            var pos = Math.max(0, (amountInput.selectionStart || 0) - (raw.length - cleaned.length));
            amountInput.value = cleaned;
            try { amountInput.setSelectionRange(pos, pos); } catch (e) {}
        }
        if (/[-()\u2212]/.test(raw) && dirHidden.value === 'debit') { amountHint.classList.add('tr-hint-show'); }
    });

    function setPlayerMode(on) {
        toPlayerCb.checked = !!on;
        cpLabel.textContent = on ? 'Player' : 'Counterparty';
        cpLabel.htmlFor = on ? playerText.id : cpText.id;
        cpText.hidden = !!on;
        playerText.hidden = !on;
        if (!on) { playerId.value = '0'; playerSearch.close(); }
        entryErrs.recheck('counterparty_player_id');
    }
    var playerSearch = bindPlayerSearch(playerText, playerRes, {
        // UIR already ends in '?Route=', so query params use '&' (a 2nd '?' empties $_GET['q']).
        url: function (term) {
            return cfg.uir + 'KingdomAjax/playersearch/' + (cfg.kingdomId || 0) + '&scope=own&include_inactive=1&q=' + encodeURIComponent(term);
        },
        onPick: function (p) { playerId.value = p.id; entryErrs.recheck('counterparty_player_id'); },
        onClear: function () { playerId.value = '0'; }   // typing invalidates a prior pick
    });
    toPlayerCb.addEventListener('change', function () {
        setPlayerMode(this.checked);
        (this.checked ? playerText : cpText).focus();
    });

    /* Money in offers income categories, Money out offers expense ones. */
    function buildCategoryOptions(dir) {
        var prev  = catSelect.value;
        var items = (cfg.categoryGroups || {})[dir === 'debit' ? 'expense' : 'income'] || {};
        catSelect.innerHTML = '<option value="">Select\u2026</option>';
        Object.keys(items).forEach(function (k) {
            var opt = document.createElement('option');
            opt.value = k; opt.textContent = items[k];
            catSelect.appendChild(opt);
        });
        catSelect.value = items[prev] ? prev : '';
    }
    function pressSeg(seg, attr, value) {
        Array.prototype.forEach.call(seg.querySelectorAll('button'), function (b) {
            var on = b.getAttribute(attr) === value;
            b.classList.toggle('rp-seg-on', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }
    function setDirection(dir) {
        dir = dir === 'debit' ? 'debit' : 'credit';
        dirHidden.value = dir;
        dirSeg.className = 'rp-seg ' + (dir === 'debit' ? 'tr-seg-debit' : 'tr-seg-credit');
        pressSeg(dirSeg, 'data-dir', dir);
        buildCategoryOptions(dir);
        if (dir !== 'debit') { amountHint.classList.remove('tr-hint-show'); }
        syncDuesHint();
    }
    function setMethod(method) {
        methodHid.value = method || '';
        pressSeg(methodSeg, 'data-method', method);
        entryErrs.recheck('payment_method');
    }
    dirSeg.addEventListener('click', function (e) { var b = e.target.closest('button[data-dir]'); if (b) { setDirection(b.getAttribute('data-dir')); } });
    methodSeg.addEventListener('click', function (e) { var b = e.target.closest('button[data-method]'); if (b) { setMethod(b.getAttribute('data-method')); } });

    var linkedNote = $id('tr-e-linked'), duesHint = $id('tr-e-dues-hint'), entryOpener = null;
    /* Disable what a linked entry can't change (getentry's `locked`). The values are still sent. */
    function lockLinked(locked) {
        var fields = (locked && locked.Fields) || [];
        function fixed(name) { return fields.indexOf(name) !== -1; }
        linkedNote.textContent = (locked && locked.Reason) || '';
        linkedNote.hidden = !linkedNote.textContent;
        Array.prototype.forEach.call(dirSeg.querySelectorAll('button'), function (b) { b.disabled = fixed('direction'); });
        catSelect.disabled = fixed('category');
        toPlayerCb.disabled = playerText.disabled = fixed('counterparty_player_id');
        amountInput.disabled = fixed('amount');
        (fpEntry && fpEntry.altInput || dateInput).disabled = fixed('entry_date');
    }
    function syncDuesHint() { duesHint.hidden = !!idInput.value || catSelect.value !== 'dues' || !cfg.hasOpening; }
    function recordDues(opener) {
        document.dispatchEvent(new CustomEvent('tr:record-dues', { detail: { opener: opener, rows: [] } }));
    }
    catSelect.addEventListener('change', syncDuesHint);
    $id('tr-e-record-dues').addEventListener('click', function () {
        var opener = entryOpener;
        entryModal.close();
        recordDues(opener);
    });

    /* Fill the form from an entry (getentry shape), or from defaults for a new one. */
    function fillForm(e) {
        idInput.value = e.id || '';
        editVersion = e.version || '';
        setDirection(e.direction);
        amountInput.value = e.amount != null && e.amount !== '' ? Number(e.amount).toFixed(2) : '';
        amountHint.classList.remove('tr-hint-show');
        catSelect.value = e.category || '';
        setMethod(e.payment_method || '');
        $id('tr-e-description').value = e.description || '';
        var pid = parseInt(e.counterparty_player_id || 0, 10);
        setPlayerMode(pid > 0);
        playerText.value = pid > 0 ? (e.counterparty || '') : '';
        cpText.value = pid > 0 ? '' : (e.counterparty || '');
        playerId.value = String(pid > 0 ? pid : 0);
        $id('tr-e-reference').value = e.reference_no || '';
        if (fpEntry) { fpEntry.set('minDate', cfg.openingDate ? cfg.openingDate.slice(0, 10) : null); }
        setDate(fpEntry, dateInput, e.entry_date);
        entryErrs.clear();
        savedNote.textContent = '';
        lockLinked(e.locked);
        syncDuesHint();
    }
    function openEntryModal(isEdit, opener) {
        $id('tr-entry-title').textContent = isEdit ? 'Edit entry' : 'Add entry';
        saveBtn.textContent = isEdit ? 'Save changes' : 'Save entry';
        anotherBtn.hidden = isEdit;
        entryOpener = opener;
        entryModal.open(opener);
        if (amountInput.disabled) { $id('tr-e-description').focus(); }   // a disabled field can't take the initial focus
    }
    function openAdd(opener, prefill) {
        fillForm(Object.assign({ direction: 'credit', entry_date: todayIso() }, prefill || {}));
        openEntryModal(false, opener);
    }
    function openEdit(id, opener) {
        getJson('getentry', { id: id }, 'This entry could not be opened.').then(function (e) {
            if (busy()) { return; }
            fillForm(e);
            openEntryModal(true, opener);
        }).catch(function (e) { toast(e.message, { warn: true }); });
    }
    function saveEntry(another) {
        if (saveBtn.disabled || !entryErrs.validate()) { return; }
        var usingPlayer = toPlayerCb.checked;
        var data = {
            entry_date: dateInput.value, direction: dirHidden.value, amount: amountInput.value.trim(),
            category: catSelect.value, payment_method: methodHid.value,
            description: $id('tr-e-description').value.trim(),
            counterparty: (usingPlayer ? playerText.value : cpText.value).trim(),
            counterparty_player_id: usingPlayer ? playerId.value : '0',
            reference_no: $id('tr-e-reference').value.trim()
        };
        var isEdit = !!idInput.value;
        if (isEdit) { data.id = idInput.value; data.expected_version = editVersion; }
        var name = entryName({ Category: data.category, Amount: data.amount, Direction: data.direction });
        savedNote.textContent = '';
        saveBtn.disabled = anotherBtn.disabled = true;
        postForm(isEdit ? 'editentry' : 'addentry', data, 'The entry could not be saved.').then(function (saved) {
            if (another) {
                // A run of similar entries keeps its date, type, category and method.
                fillForm({ direction: data.direction, entry_date: data.entry_date, category: data.category, payment_method: data.payment_method });
                entryModal.snapshot();
                savedNote.textContent = 'Saved ' + name + '. Add the next one.';
                amountInput.focus();
            } else {
                entryModal.close();
            }
            refreshAll(!isEdit).then(function () {
                // Say so when the active filters keep the saved entry off the screen.
                var hiddenByFilters = (filterCount() > 0 || state.q !== '') && saved && !ledgerRows[saved.Id];
                if (!another || hiddenByFilters) {
                    toast((isEdit ? 'Updated ' : 'Added ') + name + '.' + (hiddenByFilters ? ' Your search or filters are hiding it.' : ''));
                }
            });
        }).catch(function (e) { entryErrs.mark('_form', e.message); })
            .then(function () { saveBtn.disabled = anotherBtn.disabled = false; });
    }
    form.addEventListener('submit', function (e) { e.preventDefault(); saveEntry(false); });
    anotherBtn.addEventListener('click', function () { saveEntry(true); });

    /* =====================================================
       Reconcile / opening balance
       ===================================================== */
    var rForm      = $id('tr-recon-form');
    var rDate      = $id('tr-r-date');
    var rActual    = $id('tr-r-actual');
    var rExpl      = $id('tr-r-explanation');
    var rExplField = $id('tr-r-expl-field');
    var rStatus    = $id('tr-r-status');
    var rSave      = $id('tr-r-save');
    var isOpening  = false;       // setting or changing the opening balance
    var editOpening = null;       // the opening row being changed, or null
    var bookBalance = null;       // null while loading, or when it could not be loaded
    var bookToken   = 0;
    var fpRecon = datePicker(rDate, { onChange: function () { loadBookBalance(); } });
    var reconModal = RpModal.attach('tr-recon-overlay', { initialFocus: '#tr-r-actual', backdrop: false, guardDirty: true });

    function variance() {
        var a = parseFloat(rActual.value);
        return isOpening || bookBalance === null || isNaN(a) ? 0 : Math.round((a - bookBalance) * 100) / 100;
    }
    var reconErrs = formErrors(rForm, {
        as_of_date: function () {
            if (!DATE_RE.test(rDate.value)) { return 'Choose a date.'; }
            if (!isOpening && cfg.openingDate && rDate.value < cfg.openingDate.slice(0, 10)) {
                return 'This is before your opening balance (' + fmtDate(cfg.openingDate) + ').';
            }
            return rDate.value > serverToday() ? 'The date can\u2019t be in the future.' : '';
        },
        actual_balance: function () {
            if (rActual.value === '' || isNaN(parseFloat(rActual.value))) { return 'Enter the real-world balance.'; }
            return Math.abs(parseFloat(rActual.value)) >= 1e10 ? 'That amount is too large.' : '';
        },
        explanation: function () {
            if (editOpening) { return rExpl.value.trim() === '' ? 'Say why the opening balance is changing.' : ''; }
            return Math.abs(variance()) >= 0.01 && rExpl.value.trim() === '' ? 'Explain why the balances don\u2019t match.' : '';
        }
    });

    /* The server computes the book balance, the same way it does when saving. */
    function loadBookBalance() {
        if (isOpening) { return; }
        var token = ++bookToken, asOf = rDate.value;
        bookBalance = null;
        if (!DATE_RE.test(asOf)) { updateCompare('Choose a date to compare.'); return; }
        updateCompare('Loading the book balance\u2026');
        getJson('balanceasof', { date: asOf }, 'The book balance could not be loaded.').then(function (d) {
            if (token !== bookToken) { return; }
            bookBalance = Number(d.Balance) || 0;
            updateCompare();
        }).catch(function (e) { if (token === bookToken) { updateCompare(e.message); } });
    }
    function updateCompare(note) {
        if (isOpening) { return; }
        var hasActual = rActual.value !== '' && !isNaN(parseFloat(rActual.value));
        $id('tr-r-computed').textContent = bookBalance === null ? '\u2014' : money(bookBalance);
        $id('tr-r-actual-echo').textContent = hasActual ? money(parseFloat(rActual.value)) : '\u2014';
        var ready = hasActual && bookBalance !== null, v = variance(), off = ready && Math.abs(v) >= 0.01;
        rStatus.classList.toggle('tr-recon-match', ready && !off);
        rStatus.classList.toggle('tr-recon-mismatch', off);
        rStatus.textContent = !ready ? (bookBalance === null ? (note || rStatus.textContent) : 'Enter the actual balance to compare.')
            : (off ? 'Off by ' + money(v, { plus: true }) : 'Balances match');
        rExplField.hidden = !off;
        reconErrs.recheck('explanation');
    }
    function openingRow() {
        return (cfg.reconciliations || []).filter(function (r) { return Number(r.IsOpening) === 1; })[0] || null;
    }
    /* mode: 'reconcile', 'opening' (set the first one) or 'edit' (change it) */
    var OPENING_MEANS = 'Enter what the account held at the start of the day you choose, before any of that day\u2019s entries. ' +
        'Entries dated that day or later are counted on top of it. Entries dated earlier are not counted.';
    var RECON_COPY = {
        reconcile: { title: 'Reconcile', amount: 'Actual balance', save: 'Save reconciliation',
            intro: 'Enter what the account really held on a date to compare it with the book. A difference needs an explanation.' },
        opening: { title: 'Set opening balance', amount: 'Balance at the start of that day', save: 'Set opening balance', intro: OPENING_MEANS },
        edit: { title: 'Change opening balance', amount: 'Balance at the start of that day', save: 'Change opening balance',
            intro: OPENING_MEANS + ' The change is recorded with your name, and past reconciliations keep the figures they were recorded with.' }
    };
    function openRecon(mode, opener) {
        var copy = RECON_COPY[mode];
        isOpening = mode !== 'reconcile';
        editOpening = mode === 'edit' ? openingRow() : null;
        rForm.reset();
        $id('tr-recon-title').textContent = copy.title;
        $id('tr-r-actual-label').textContent = copy.amount;
        $id('tr-recon-intro').textContent = copy.intro;
        rSave.textContent = copy.save;
        $id('tr-recon-compare').hidden = isOpening;
        rExplField.hidden = !editOpening;
        $id('tr-r-expl-label').textContent = editOpening ? 'Reason for the change' : 'Explanation';
        $id('tr-r-expl-req').textContent = editOpening ? '(required)' : '(required: the balances don\u2019t match)';
        rExpl.placeholder = editOpening ? 'What was wrong with the old balance or date?' : 'Why does the actual balance differ from the book balance?';
        rExpl.maxLength = editOpening ? 400 : 500;
        if (editOpening) { rActual.value = Number(editOpening.ActualBalance).toFixed(2); }
        if (fpRecon) {
            fpRecon.set('minDate', !isOpening && cfg.openingDate ? cfg.openingDate.slice(0, 10) : null);
            fpRecon.set('maxDate', serverToday());
        }
        // With flatpickr this also loads the book balance.
        setDate(fpRecon, rDate, editOpening ? String(editOpening.AsOfDate).slice(0, 10) : serverToday());
        if (!fpRecon) { loadBookBalance(); }
        reconErrs.clear();
        reconModal.open(opener);
    }
    function openReconcile(opener) { openRecon(cfg.hasOpening ? 'reconcile' : 'opening', opener); }   // the first one sets the opening
    rActual.addEventListener('input', function () { updateCompare(); });
    if (!fpRecon) { rDate.addEventListener('change', loadBookBalance); }
    rForm.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (rSave.disabled || !reconErrs.validate()) { return; }
        if (!isOpening && bookBalance === null) {
            reconErrs.mark('_form', 'The book balance isn\u2019t loaded yet. Trying again; save once it appears.');
            loadBookBalance();
            return;
        }
        saveRecon('');
    });
    /* confirmKey: '' first; the server's key once the officer has accepted what the date does to existing entries. */
    function saveRecon(confirmKey) {
        var opening = isOpening, editing = editOpening;
        var data = { as_of_date: rDate.value, actual_balance: rActual.value, explanation: opening && !editing ? '' : rExpl.value.trim(), confirm: confirmKey };
        if (editing) { data.expected_id = editing.Id; } else if (opening) { data.set_opening = '1'; }
        rSave.disabled = true;
        postForm(editing ? 'editopening' : 'addreconciliation', data, opening ? 'The opening balance could not be saved.' : 'The reconciliation could not be saved.').then(function () {
            rSave.disabled = false;
            reconModal.close();
            toast(editing ? 'Opening balance changed.' : (opening ? 'Opening balance set.' : 'Reconciliation saved.'));
            return refreshAll();
        }, function (e) {
            rSave.disabled = false;
            if (!e.detail || !e.detail.NeedsConfirm) { reconErrs.mark('_form', e.message); return; }
            rSave.focus();   // where focus returns when the confirm closes
            RpModal.confirm({
                title: editing ? 'Change the opening balance?' : 'Set the opening balance?',
                bodyHtml: '<p style="margin:0 0 10px"><strong>' + esc(e.detail.Message) + '</strong></p>' +
                    '<p style="margin:0">The opening balance is what the account held at the start of ' + esc(fmtDate(data.as_of_date)) +
                    ', before that day\u2019s entries. That day\u2019s entries are counted on top of it.</p>',
                confirmLabel: opening && !editing ? 'Set opening balance' : 'Change opening balance', cancelLabel: 'Go back', danger: true,
                onConfirm: function () { saveRecon(e.detail.ConfirmKey); }
            });
        });
    }

    /* ---- reconciliation history + the strip's "Last reconciled" ---- */
    var reconDT = null, reconError = '';
    function loadRecons() {
        return getJson('reconciliations', null, 'Reconciliations could not be loaded.').then(function (d) {
            reconError = '';
            cfg.reconciliations = d.Rows || [];
            var o = openingRow();
            cfg.hasOpening = !!o;
            cfg.openingDate = o ? String(o.AsOfDate).slice(0, 10) : '';
            renderRecons();
        }).catch(function (e) { reconError = e.message; renderRecons(); });
    }
    function varianceHtml(r) {
        var v = Number(r.Variance) || 0;
        if (Math.abs(v) < 0.005) { return money(0); }
        return '<span class="' + (v > 0 ? 'rp-tone-pos' : 'rp-tone-neg') + '">' + money(v, { plus: true }) + '</span>';
    }
    function renderRecons() {
        var rows = cfg.reconciliations;
        $id('tr-firstrun').hidden = cfg.hasOpening;
        // Rows are newest first; the opening balance is a starting point, not a reconciliation.
        var last = (rows || []).filter(function (r) { return Number(r.IsOpening) !== 1; })[0];
        var diff = last ? Number(last.Variance) || 0 : 0, off = Math.abs(diff) >= 0.005, offEl = $id('tr-recon-off');
        $id('tr-last-recon').textContent = !rows ? '\u2014' : (last ? fmtDate(last.AsOfDate) + (off ? ' \u00b7' : '') : 'Not yet');
        offEl.hidden = !off;
        offEl.innerHTML = off ? '<i class="fas fa-exclamation-triangle" aria-hidden="true"></i> off by ' + esc(money(diff, { plus: true })) : '';
        // DataTables needs a visible table to size itself, so build it only on the Summary tab.
        if (!tabs || tabs.current() !== 'tr-panel-summary') { return; }
        if (reconError || !rows) {
            showState('tr-recon-state', 'tr-recon-wrap', reconError || 'Loading reconciliations\u2026',
                reconError ? { error: true, action: { label: 'Try again', onClick: loadRecons } } : null);
            return;
        }
        if (!rows.length) { showState('tr-recon-state', 'tr-recon-wrap', 'No reconciliations recorded yet.'); return; }
        if (!window.jQuery || !jQuery.fn.DataTable) {
            showState('tr-recon-state', 'tr-recon-wrap', 'The table could not load. Reload the page to try again.', { error: true });
            return;
        }
        showState('tr-recon-state', 'tr-recon-wrap', null);
        if (!reconDT) {
            var num = function (key) { return function (d, type, r) { return type === 'display' ? money(r[key]) : Number(r[key]) || 0; }; };
            reconDT = jQuery('#tr-recon-table').DataTable(Object.assign({}, DT_BASE, {
                order: [[0, 'desc']],
                language: Object.assign({ info: '_START_ to _END_ of _TOTAL_ reconciliations', infoEmpty: '' }, DT_LANG),
                columns: [
                    { data: null, className: 'rp-td-primary', render: function (d, type, r) {
                        return type === 'display' ? esc(fmtDate(r.AsOfDate)) + (Number(r.IsOpening) === 1 ? '<span class="rp-badge tr-badge-opening">Opening</span>' : '') : r._seq;
                    } },
                    { data: null, className: 'rp-num', render: num('ActualBalance') },
                    { data: null, className: 'rp-num', render: num('ComputedBalance') },
                    { data: null, className: 'rp-num', render: function (d, type, r) { return type === 'display' ? varianceHtml(r) : Number(r.Variance) || 0; } },
                    { data: null, render: byText(function (r) { return r.Explanation || ''; }, function (r) { return esc(r.Explanation || ''); }) },
                    { data: null, render: function (d, type, r) { return type === 'display' ? esc(RpFmt.datetime(r.CreatedAt)) : String(r.CreatedAt || ''); } }
                ],
                createdRow: function (tr) { labelCells(tr, ['As of', 'Actual', 'Book', 'Difference', 'Explanation', 'Recorded'], true); }
            }));
        }
        rows.forEach(function (r, i) { r._seq = rows.length - i; });
        reconDT.clear().rows.add(rows).draw(false);
    }

    /* =====================================================
       Summary tab
       ===================================================== */
    var summaryStale = true, summaryToken = 0, seriesPoints = null, balanceChart = null;

    function periodText() {
        if (state.from && state.to) { return fmtDate(state.from) + ' to ' + fmtDate(state.to); }
        if (state.from) { return 'From ' + fmtDate(state.from); }
        if (state.to) { return 'Through ' + fmtDate(state.to); }
        return 'All dates' + (cfg.openingDate ? ' since the opening balance on ' + fmtDate(cfg.openingDate) : '');
    }
    function catTable(title, list, total, tone) {
        if (!list.length) { return '<table class="tr-cat-table"><caption>' + title + '</caption><tbody><tr><td class="rp-wr-muted">Nothing in this period.</td></tr></tbody></table>'; }
        return '<table class="tr-cat-table"><caption>' + title + '</caption>' +
            '<thead><tr><th scope="col">Category</th><th scope="col" class="rp-num">Entries</th><th scope="col" class="rp-num">Share</th><th scope="col" class="rp-num">Total</th></tr></thead><tbody>' +
            list.map(function (c) {
                var pct = total > 0 ? c.Total / total * 100 : 0;
                return '<tr><th scope="row">' + esc(c.Label) + '<span class="tr-share tr-share-' + tone + '" aria-hidden="true"><span style="width:' + pct.toFixed(1) + '%"></span></span></th>' +
                    '<td class="rp-num">' + Number(c.Count) + '</td><td class="rp-num">' + (pct > 0 && pct < 1 ? '&lt;1' : Math.round(pct)) + '%</td><td class="rp-num">' + money(c.Total) + '</td></tr>';
            }).join('') +
            '</tbody><tfoot><tr><th scope="row">Total</th><td></td><td></td><td class="rp-num">' + money(total) + '</td></tr></tfoot></table>';
    }
    function loadSummary() {
        var token = ++summaryToken;
        var other = state.category || state.direction || state.q;
        $id('tr-sum-period').textContent = 'Categories cover: ' + periodText() + '.' + (other ? ' The ledger\u2019s search, category, and direction filters don\u2019t apply here.' : '');
        return Promise.all([
            getJson('summary', { from: state.from, to: state.to }, 'The summary could not be loaded.'),
            getJson('series', null, 'The summary could not be loaded.')
        ]).then(function (res) {
            if (token !== summaryToken) { return; }
            summaryStale = false;
            showState('tr-sum-state', 'tr-sum-content', null);
            var s = res[0];
            $id('tr-cat-cols').innerHTML = catTable('In', s.InByCategory || [], s.TotalIn, 'in') + catTable('Out', s.OutByCategory || [], s.TotalOut, 'out');
            seriesPoints = fillMonths(res[1].Points || []);
            renderChart();
        }).catch(function (e) {
            if (token !== summaryToken) { return; }
            showState('tr-sum-state', 'tr-sum-content', e.message, { error: true, action: { label: 'Try again', onClick: loadSummary } });
        });
    }

    /* The series only has months with entries; carry the balance across the quiet ones. */
    function fillMonths(points) {
        var out = [];
        points.forEach(function (p) {
            var m = String(p.Month).split('-').map(Number), n = m[0] * 12 + m[1] - 1;
            var prev = out[out.length - 1];
            for (var i = prev ? prev.n + 1 : n; i < n; i++) { out.push({ n: i, balance: prev.balance }); }
            out.push({ n: n, balance: Number(p.Balance) || 0 });
        });
        return out;
    }
    function monthLabel(n) {
        return ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][n % 12] + ' ' + Math.floor(n / 12);
    }
    function renderChart() {
        var host = $id('tr-chart-balance');
        // Always destroy + rebuild: the global Highcharts (3.0.7, bundled in orkui.js) has no
        // Chart/Axis/Series.update(), and a rebuild picks up theme colours too.
        if (balanceChart) { balanceChart.destroy(); balanceChart = null; }
        host.innerHTML = '';
        var pts = seriesPoints || [];
        if (!pts.length || typeof Highcharts === 'undefined') {
            host.removeAttribute('role'); host.removeAttribute('aria-label');
            host.style.height = 'auto';
            host.innerHTML = '<p class="rp-wr-muted" style="margin:0">' + (pts.length ? 'The chart could not load.' : 'No balance history yet.') + '</p>';
            return;
        }
        host.style.height = '200px';
        var first = pts[0], last = pts[pts.length - 1];
        host.setAttribute('role', 'img');
        host.setAttribute('aria-label', 'Balance by month: ' + money(first.balance) + ' at the end of ' + monthLabel(first.n) + ', ' + money(last.balance) + ' at the end of ' + monthLabel(last.n) + '.');
        var dark = document.documentElement.getAttribute('data-theme') === 'dark';
        var label = { color: dark ? '#a0aec0' : '#5a6578', fontSize: '11px' }, line = dark ? '#4a5568' : '#e5e7eb';
        balanceChart = new Highcharts.Chart({
            chart: { renderTo: host.id, type: 'column', backgroundColor: 'transparent', style: { fontFamily: 'inherit' } },
            title: { text: null },
            xAxis: {
                categories: pts.map(function (p) { return monthLabel(p.n); }),
                tickInterval: Math.max(1, Math.ceil(pts.length / Math.max(2, Math.floor(host.clientWidth / 80)))),
                lineColor: line, tickColor: line, labels: { style: label }
            },
            yAxis: { title: { text: null }, gridLineColor: line, labels: { style: label, formatter: function () { return money(this.value).replace(/\.00$/, ''); } } },
            plotOptions: { column: { borderRadius: 2, borderWidth: 0, pointPadding: 0.05, groupPadding: 0.08, animation: false } },
            series: [{ name: 'Balance', data: pts.map(function (p) { return p.balance; }), color: dark ? '#818cf8' : '#4338ca' }],
            legend: { enabled: false }, credits: { enabled: false }, exporting: { enabled: false },
            tooltip: {
                backgroundColor: dark ? '#1e293b' : '#ffffff', borderColor: line,
                style: { color: dark ? '#e2e8f0' : '#333333' },
                formatter: function () { return '<b>' + this.x + '</b><br/>Balance: <b>' + money(this.y) + '</b>'; }
            }
        });
    }
    function redrawChart() {
        if ($id('tr-panel-summary').hidden) { summaryStale = true; }   // no width to draw into; redraw on show
        else if (seriesPoints) { renderChart(); }
    }
    RpToolpage.onWidthChange(redrawChart);
    new MutationObserver(redrawChart)
        .observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });

    /* =====================================================
       Statement
       ===================================================== */
    var sForm = $id('tr-stmt-form'), sFrom = $id('tr-s-from'), sTo = $id('tr-s-to'), sBtn = $id('tr-s-open');
    var fpSFrom = datePicker(sFrom), fpSTo = datePicker(sTo);
    var stmtModal = RpModal.attach('tr-stmt-overlay', { initialFocus: '#tr-s-open', backdrop: false });
    var stmtErrs = formErrors(sForm, {
        from: function () { return DATE_RE.test(sFrom.value) ? '' : 'Choose a start date.'; },
        to: function () {
            if (!DATE_RE.test(sTo.value)) { return 'Choose an end date.'; }
            return DATE_RE.test(sFrom.value) && sTo.value < sFrom.value ? 'The end date is before the start date.' : '';
        }
    });
    sForm.addEventListener('change', function () { stmtErrs.recheck('to'); });   // the end date's check depends on the start

    function openStatementDialog(opener) {
        // Defaults: the ledger's dates if set, else the last six months (one term).
        var d = new Date(); d.setMonth(d.getMonth() - 6);
        var from = state.from || isoOf(d), open = (cfg.openingDate || '').slice(0, 10);
        setDate(fpSFrom, sFrom, open && from < open ? open : from);
        setDate(fpSTo, sTo, state.to || todayIso());
        stmtErrs.clear();
        stmtModal.open(opener);
    }
    sForm.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (sBtn.disabled || !stmtErrs.validate()) { return; }
        // Opened inside the click, or the pop-up blocker stops it.
        var w = window.open('', '_blank');
        if (!w) { stmtErrs.mark('_form', 'Your browser blocked the statement window. Allow pop-ups for this site and try again.'); return; }
        w.document.write('<!DOCTYPE html><title>Treasury statement</title><p>Loading\u2026</p>');
        w.document.close();
        sBtn.disabled = true;
        getJson('statement', { from: sFrom.value, to: sTo.value }, 'The statement could not be loaded.').then(function (d) {
            stmtModal.close();
            if (w.closed) { return; }
            w.document.open();
            w.document.write(statementHtml(d));
            w.document.close();
            w.document.getElementById('print').addEventListener('click', function () { w.print(); });
        }).catch(function (e) {
            w.close();
            stmtErrs.mark('_form', e.message);
        }).then(function () { sBtn.disabled = false; });
    });

    function statementHtml(d) {
        var org = cfg.orgName || cfg.ownerLabel || '';
        var title = (org ? org + ' ' : '') + 'Treasury Statement';
        function table(head, rows, empty, foot) {
            if (!rows.length) { return '<p>' + empty + '</p>'; }
            return '<table><thead><tr>' + head.map(function (h) { return '<th' + (h[1] ? ' class="n"' : '') + '>' + h[0] + '</th>'; }).join('') + '</tr></thead><tbody>' +
                rows.map(function (r) { return '<tr>' + r.map(function (c, i) { return '<td' + (head[i][1] ? ' class="n"' : '') + '>' + c + '</td>'; }).join('') + '</tr>'; }).join('') +
                (foot || '') + '</tbody></table>';
        }
        function cats(list, total, empty) {
            return table([['Category'], ['Entries', 1], ['Total', 1]],
                list.map(function (c) { return [esc(c.Label), Number(c.Count), money(c.Total)]; }), empty,
                '<tr class="t"><td colspan="2">Total</td><td class="n">' + money(total) + '</td></tr>');
        }
        var recons = d.Reconciliations.map(function (r) {
            var opening = Number(r.IsOpening) === 1;
            return [esc(fmtDate(r.AsOfDate)), money(r.ActualBalance), money(r.ComputedBalance), opening ? money(0) : money(r.Variance, { plus: true }),
                opening ? 'Opening balance' + (r.Explanation ? '. ' + esc(r.Explanation) : '') : esc(r.Explanation), esc(r.RecordedBy)];
        });
        var voided = d.Voided.map(function (v) {
            return [esc(fmtDate(v.Date)) + (v.Date < d.From ? '<br><small>Before this period</small>' : ''),
                esc(v.Category) + (v.Description ? '<br><small>' + esc(v.Description) + '</small>' : ''), esc(v.Counterparty),
                v.Direction === 'credit' ? money(v.Amount) : '', v.Direction === 'debit' ? money(v.Amount) : '',
                esc(fmtDate(v.VoidedAt)) + (v.VoidedBy ? '<br><small>by ' + esc(v.VoidedBy) + '</small>' : '')];
        });
        function sign(role) { return '<div class="sig"><div class="ln"></div><div>' + role + '</div></div><div class="sig d"><div class="ln"></div><div>Date</div></div>'; }
        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' + esc(title) + '</title><style>' +
            ':root{color-scheme:light}body{font:14px/1.45 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#111;background:#fff;max-width:800px;margin:24px auto;padding:0 16px}' +
            'h1{font-size:22px;margin:0 0 2px}h2{font-size:15px;margin:22px 0 6px;break-after:avoid}p{margin:0 0 6px}.top{display:flex;justify-content:space-between;align-items:flex-start;gap:16px}' +
            'button{font:inherit;min-height:44px;padding:6px 18px;cursor:pointer}table{width:100%;border-collapse:collapse}' +
            'th,td{border-bottom:1px solid #bbb;padding:5px 8px;text-align:left;vertical-align:top;overflow-wrap:anywhere}th{border-bottom:2px solid #111;font-size:12px}' +
            '.n{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}.t td{font-weight:700}tr{break-inside:avoid}small{color:#444}' +
            '.sigs{display:grid;grid-template-columns:3fr 1fr;gap:44px 24px;margin-top:60px;break-inside:avoid}.ln{border-bottom:1px solid #111;margin-bottom:4px}' +
            '@media print{.np{display:none}body{margin:0;max-width:none;padding:0}}</style></head><body>' +
            '<div class="top"><div><h1>' + esc(title) + '</h1><p>' + esc(fmtDate(d.From)) + ' to ' + esc(fmtDate(d.To)) + '</p>' +
            '<p><small>Prepared ' + esc(fmtDate(todayIso())) + ' from ' + Number(d.EntryCount) + (Number(d.EntryCount) === 1 ? ' entry' : ' entries') +
            (d.From !== sFrom.value ? '. The period starts at the opening balance; nothing earlier is tracked' : '') + '.</small></p></div>' +
            '<button type="button" class="np" id="print">Print</button></div>' +
            '<h2>Balance</h2><table><tbody><tr><td>Opening balance</td><td class="n">' + money(d.OpeningBalance) + '</td></tr>' +
            '<tr><td>Money in</td><td class="n">' + money(d.TotalIn, { plus: true }) + '</td></tr>' +
            '<tr><td>Money out</td><td class="n">' + money(-d.TotalOut) + '</td></tr>' +
            '<tr class="t"><td>Closing balance</td><td class="n">' + money(d.ClosingBalance) + '</td></tr></tbody></table>' +
            '<h2>Money in by category</h2>' + cats(d.InByCategory, d.TotalIn, 'No money in during this period.') +
            '<h2>Money out by category</h2>' + cats(d.OutByCategory, d.TotalOut, 'No money out during this period.') +
            '<h2>Reconciliations</h2>' + table([['As of'], ['Actual', 1], ['Book', 1], ['Difference', 1], ['Explanation'], ['Recorded by']], recons, 'No reconciliations during this period.') +
            '<h2>Voided entries</h2>' + (voided.length ? '<p><small>Not included in the totals above.</small></p>' : '') +
            table([['Date'], ['Entry'], ['Counterparty'], ['In', 1], ['Out', 1], ['Voided']], voided, 'No voided entries.') +
            '<div class="sigs">' + sign('Prepared by') + sign('Reviewed by') + '</div></body></html>';
    }

    /* =====================================================
       Page actions + start-up
       ===================================================== */
    function moreItems() {
        return [
            { label: 'Reconcile', icon: 'fa-balance-scale', onClick: openReconcile },
            openingRow() ? { label: 'Change opening balance', icon: 'fa-pen', onClick: function (t) { openRecon('edit', t); } } : null,
            { label: 'Record dues', icon: 'fa-receipt', disabled: !cfg.hasOpening,
                tip: cfg.hasOpening ? '' : 'Set an opening balance first', onClick: recordDues },
            { label: 'Print a statement', icon: 'fa-print', onClick: openStatementDialog },
            { label: 'Export CSV', icon: 'fa-download', tip: 'Exports the entries your filters show', onClick: function () {
                window.location.href = cfg.ajax + 'export&' + new URLSearchParams(filterParams()).toString();
            } },
            { divider: true },
            !RpToolpage.phone.matches ? null : { label: 'Go to Inventory', icon: 'fa-boxes', onClick: function () { window.location.href = cfg.inventoryUrl; } },
            { label: 'How this works', icon: 'fa-circle-question', onClick: function () {
                RpDrawer.open({ title: 'How the treasury works', node: $id('tr-help-tpl').content.cloneNode(true) });
            } }
        ];
    }
    Array.prototype.forEach.call(document.querySelectorAll('[data-tr-add]'), function (b) { b.addEventListener('click', function () { openAdd(b); }); });
    Array.prototype.forEach.call(document.querySelectorAll('[data-tr-more]'), function (b) { b.addEventListener('click', function () { RpRowMenu.open(b, moreItems()); }); });
    // With no opening balance yet, reconciling starts by setting one.
    $id('tr-reconcile').addEventListener('click', function () { openReconcile(this); });
    $id('tr-set-opening').addEventListener('click', function () { openRecon('opening', this); });

    var tabs = null;
    tabs = RpTabs.init($id('tr-tabs'), {
        onShow: function (id) {
            (tabFns[id] || []).forEach(function (fn) { fn(); });
            if (id !== 'tr-panel-summary') { return; }
            // onShow runs after tabs is assigned: Ledger is always the starting tab.
            if (summaryStale) { loadSummary(); }
            renderRecons();
        }
    });

    if (cfg.initialLedger && cfg.initialLedger.Rows) { renderLedger(cfg.initialLedger); } else { loadLedger(); }
    if (cfg.reconciliations) { renderRecons(); } else { loadRecons(); }
    syncRevision();
    setInterval(checkRevision, 25000);
    document.addEventListener('visibilitychange', checkRevision);
    window.addEventListener('focus', checkRevision);

    /* The dues scripts load after this one, so they find TrPage already set. */
    window.TrPage = {
        cfg: cfg, $id: $id, getJson: getJson, postForm: postForm, request: request, toast: toast, refreshAll: refreshAll,
        showState: showState, datePicker: datePicker, setDate: setDate, formErrors: formErrors,
        bindPlayerSearch: bindPlayerSearch, labelCells: labelCells, DT_BASE: DT_BASE, DT_LANG: DT_LANG,
        openAdd: openAdd, openEdit: openEdit,
        // Whole numbers, so the cent rounds the way DuesPayment::shareOf does on the server.
        kingdomShare: function (amount, percent) { return Math.round(Math.round(amount * 100) * Math.round(percent * 100) / 10000) / 100; },
        onRefresh: function (fn) { refreshFns.push(fn); },
        onTab: function (panelId, fn) { (tabFns[panelId] = tabFns[panelId] || []).push(fn); }
    };
    document.dispatchEvent(new CustomEvent('tr:ready'));
})();
</script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/treasury-dues-form.js?v=<?= filemtime(__DIR__ . '/script/treasury-dues-form.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/treasury-dues-tab.js?v=<?= filemtime(__DIR__ . '/script/treasury-dues-tab.js') ?>"></script>
