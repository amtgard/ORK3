<?php
/* -----------------------------------------------------------------
   Treasury, Dues tab: the content of #tr-panel-dues (Treasury_index.tpl).
   Behaviour is in script/treasury-dues-tab.js. $isPark, $org_name come
   from the including template.
   ----------------------------------------------------------------- */
?>
<style>
.tr-d-bar { display: flex; justify-content: flex-end; margin: 0 0 12px; }
.tr-d-section { margin-bottom: 16px; }
.tr-d-card { margin-bottom: 16px; padding: 14px 16px; background: var(--ork-card-bg); border: 1px solid var(--ork-border); border-radius: 8px; color: var(--ork-text); }
.tr-d-owed { margin: 0 0 4px; font-size: 1.3rem; font-weight: 700; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
#tr-panel-dues p, .tr-d-intro, .tr-d-ask p, .rp-modal .tr-d-note { text-align: left; }   /* the site justifies every paragraph */
.tr-d-note { margin: 0 0 10px; font-size: 0.86rem; color: var(--rp-wr-muted); }
.tr-d-card .tr-d-note:last-child { margin-bottom: 0; }
.tr-d-bulk { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; margin: 0 0 10px; }
.tr-d-pick { display: inline-flex; align-items: center; justify-content: center; min-width: 32px; min-height: 32px; flex: none; margin: -6px 4px -6px -6px; cursor: pointer; }
.tr-d-who { display: flex; align-items: center; min-width: 0; }
.tr-d-who a { min-width: 0; overflow-wrap: anywhere; }
.tr-d-pick input, .tr-d-all input { margin: 0; width: 18px; height: 18px; cursor: pointer; }
.tr-d-all { display: inline-flex; align-items: center; gap: 8px; min-height: 36px; margin: 0; font-size: 0.86rem; color: var(--ork-text); cursor: pointer; }
.tr-d-ask { margin: 0 0 13px; padding: 10px 12px; border: 1px solid var(--ork-border-dark); border-radius: 8px; background: var(--ork-bg-secondary); color: var(--ork-text); font-size: 0.86rem; }
.tr-d-ask:empty { display: none; }
.tr-d-ask p { margin: 0 0 6px; }
.tr-d-ask .rp-btn { margin: 0 6px 4px 0; }
.tr-d-intro { margin: 0 0 12px; font-size: 0.88rem; color: var(--ork-text-secondary); overflow-wrap: anywhere; }
@media (max-width: 640px) {
    .tr-root #tr-panel-dues .rp-table-area { padding: 0; border: 0; background: transparent; box-shadow: none; }
    .tr-d-card { padding: 12px; }
    .tr-d-bar .rp-btn, .tr-d-card .rp-btn { width: 100%; }
    #tr-panel-dues .rp-record-table.rp-cards-m td.tr-d-act::before { content: none; }
    #tr-panel-dues .rp-record-table.rp-cards-m td.tr-d-act .rp-btn { width: 100%; }
}
@media (pointer: coarse), (max-width: 640px) {
    .tr-d-pick { min-width: var(--rp-wr-touch); min-height: var(--rp-wr-touch); }
    .tr-d-all { min-height: var(--rp-wr-touch); }
}
/* Clear of the hinge: the blocks above the tables keep to the left half. */
@media (horizontal-viewport-segments: 2) {
    .tr-d-card, .tr-d-bulk, .tr-d-bar { max-width: calc(50% - var(--rp-hinge-gap) / 2); }
}
</style>

<div class="tr-state" id="tr-d-none" role="status" hidden><p>Set an opening balance to track dues here.</p></div>

<div id="tr-d-main">
    <div class="tr-d-bar"><button class="rp-btn" type="button" id="tr-d-record">Record dues</button></div>

    <!-- What is owed (park) / waiting payments and parks (kingdom); loaded on first show -->
    <div class="tr-state" id="tr-d-owed-state" role="status"><p>Loading&hellip;</p></div>
    <div id="tr-d-owed-wrap" hidden>
        <?php if ($isPark): ?>
        <div class="tr-d-card">
            <p class="tr-d-owed" id="tr-d-owed"></p>
            <p class="tr-d-note" id="tr-d-rate"></p>
            <button class="rp-btn rp-btn-primary" type="button" id="tr-d-pay">Record payment to kingdom</button>
        </div>
        <?php endif; ?>
    </div>

    <?php if (!$isPark): ?>
    <div id="tr-d-kingdom" hidden>
        <div class="rp-table-area tr-d-section">
            <h2 class="rp-wr-section-title">Waiting for you to confirm</h2>
            <div class="tr-state" id="tr-d-wait-state" role="status" hidden></div>
            <div id="tr-d-wait-wrap" hidden>
                <table class="rp-record-table rp-cards-m" id="tr-d-wait">
                    <caption class="rp-sr-only">Park payments waiting to be confirmed.</caption>
                    <thead><tr><th>Park</th><th>Date</th><th class="rp-num">Amount</th><th>Method</th><th class="tr-d-act"><span class="rp-sr-only">Confirm</span></th></tr></thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
        <div class="rp-table-area tr-d-section">
            <h2 class="rp-wr-section-title">Parks</h2>
            <p class="tr-d-note">Covers only parks using Treasury, each counted from its opening balance.</p>
            <div class="tr-state" id="tr-d-parks-state" role="status" hidden></div>
            <div id="tr-d-parks-wrap" hidden>
                <table class="rp-record-table rp-cards-m" id="tr-d-parks">
                    <caption class="rp-sr-only">What each park owes. Column headers sort the table.</caption>
                    <thead><tr><th>Park</th><th class="rp-num">Kingdom share</th><th class="rp-num">Sent</th><th class="rp-num">Owed</th></tr></thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="rp-table-area tr-d-section">
        <h2 class="rp-wr-section-title">Needs attention</h2>
        <p class="tr-d-note" id="tr-d-truncated" hidden></p>
        <div class="tr-d-bulk" id="tr-d-bulk" hidden>
            <label class="tr-d-all"><input type="checkbox" id="tr-d-all"> <span id="tr-d-all-label">Select all</span></label>
            <button class="rp-btn" type="button" id="tr-d-mark" aria-haspopup="menu" aria-expanded="false" disabled>Mark as <i class="fas fa-chevron-down" aria-hidden="true"></i></button>
        </div>
        <div class="tr-state" id="tr-d-att-state" role="status"><p>Loading&hellip;</p></div>
        <div id="tr-d-att-wrap" hidden>
            <table class="rp-record-table rp-cards-m" id="tr-d-att">
                <caption class="rp-sr-only">Dues and money that are out of step.</caption>
                <thead><tr><th>Player</th><th>What&rsquo;s wrong</th><th>Dues</th><th class="rp-num">Amount</th><th class="rp-col-actions"><span class="rp-sr-only">Actions</span></th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </div>

    <?php if ($isPark): ?>
    <div class="rp-table-area tr-d-section" id="tr-d-payments" hidden>
        <h2 class="rp-wr-section-title">Payments to the kingdom</h2>
        <p class="tr-d-note" id="tr-d-unused" hidden>The kingdom doesn&rsquo;t use Treasury yet, so payments can&rsquo;t be confirmed.</p>
        <div class="tr-state" id="tr-d-sent-state" role="status" hidden></div>
        <div id="tr-d-sent-wrap" hidden>
            <table class="rp-record-table rp-cards-m" id="tr-d-sent">
                <caption class="rp-sr-only">Payments sent to the kingdom. Column headers sort the table.</caption>
                <thead><tr><th>Date</th><th class="rp-num">Amount</th><th>Method</th><th>Status</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>
