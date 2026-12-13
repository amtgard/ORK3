<?php
/**
 * API v1 usage and readiness (V-10). ORK admin only. Measurements for the Phase 7 retirement criteria:
 * v1 calls by client and key over 30 and 90 days, share of all API calls, methods with traffic but no
 * v2 successor, each named consumer's share of calls on v2, first-party (ORK-Web) versus third-party.
 * No retirement stage is scheduled (decision U2), so nothing here counts down; every criterion is shown
 * as information with its current number. Backend: Controller_AdminApi::v1 / v1ajax (read-only JSON).
 * Loads no third-party script (spec U18): DataTables comes from the pinned local copy.
 */
$__vd_denied = !empty($V1Denied);
$__vd_rp_css = HTTP_TEMPLATE . 'default/style/reports.css?v=' . (int)@filemtime(DIR_TEMPLATE . 'default/style/reports.css');
?>
<link rel="stylesheet" href="<?= $__vd_rp_css ?>">
<?php include __DIR__ . '/_key_page_vendor_assets.tpl'; ?>
<style>
/* API v1 readiness page. Colours come from --ork-* tokens; html[data-theme="dark"] flips them, with explicit
   overrides below only where orkui.css global control and heading rules would win. */
.vd-root { margin-top: 3px; }
.vd-root .rp-header-title { font-size: 20px; }
.vd-root h2.vd-h, .vd-root h3.vd-h {
    background: transparent; border: none; text-shadow: none; padding: 0; border-radius: 0;
    margin: 0 0 10px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: var(--ork-text-secondary);
}
.vd-banner { display: none; border-radius: 6px; padding: 10px 14px; margin: 12px 0; font-size: 13px; border: 1px solid; }
.vd-banner.vd-show { display: block; }
.vd-banner-warn { background: var(--ork-alert-warning-bg); border-color: var(--ork-alert-warning-border); color: var(--ork-alert-warning-text); }
.vd-banner-danger { background: var(--ork-alert-danger-bg); border-color: var(--ork-alert-danger-border); color: var(--ork-alert-danger-text); }
.vd-banner a { color: inherit; font-weight: 700; text-decoration: underline; }

.vd-card { background: var(--ork-card-bg); border: 1px solid var(--ork-border); border-radius: 8px; padding: 16px; margin-top: 14px; box-shadow: var(--ork-shadow-card); }
.vd-card-hd { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; margin-bottom: 10px; }
.vd-card-hd .vd-h { margin: 0; }
.vd-sub { font-size: 12px; color: var(--ork-text-secondary); }

/* controls */
.vd-controls { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin-top: 14px; }
.vd-seg { display: inline-flex; border: 1px solid var(--ork-input-border); border-radius: 8px; overflow: hidden; }
.vd-seg button { border: 0; border-right: 1px solid var(--ork-input-border); background: var(--ork-card-bg); color: var(--ork-text-secondary);
    padding: 6px 14px; font-size: 12px; font-weight: 600; cursor: pointer; font-family: inherit; }
.vd-seg button:last-child { border-right: 0; }
.vd-seg button:hover { background: var(--ork-bg-tertiary); color: var(--ork-text); }
.vd-seg button[aria-pressed="true"] { background: var(--ork-blue-primary); color: #fff; }
html[data-theme="dark"] .vd-seg button[aria-pressed="true"] { color: #1a202c; }
.vd-controls label { font-size: 12px; font-weight: 600; color: var(--ork-text-secondary); display: inline-flex; align-items: center; gap: 6px; }
.vd-controls select { background: var(--ork-input-bg); color: var(--ork-text); border: 1px solid var(--ork-input-border); border-radius: 6px; padding: 6px 9px; font-size: 13px; font-family: inherit; max-width: 100%; }
.vd-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer;
    border: 1px solid var(--ork-input-border); background: var(--ork-bg-secondary); color: var(--ork-text); font-family: inherit; }
.vd-btn:hover { background: var(--ork-bg-tertiary); }

/* tiles */
.vd-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(135px, 1fr)); gap: 12px; margin-top: 14px; }
.vd-tile { background: var(--ork-card-bg); border: 1px solid var(--ork-border); border-radius: 8px; padding: 12px; text-align: center; box-shadow: var(--ork-shadow-card); position: relative; }
.vd-tile-n { font-size: 22px; font-weight: 700; color: var(--ork-text); line-height: 1.2; }
.vd-tile-l { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--ork-text-secondary); margin-top: 3px; }
.vd-tile-s { font-size: 11px; color: var(--ork-text-secondary); margin-top: 2px; }
.vd-tile-warn .vd-tile-n { color: var(--ork-badge-orange-text); }
.vd-tile-bad .vd-tile-n { color: var(--ork-red-danger); }
html[data-theme="dark"] .vd-tile-bad .vd-tile-n { color: #fc8181; }

/* tooltips: data-tip, wrapping, never wider than the screen */
.vd-tip { position: relative; cursor: help; }
.vd-tip[data-tip]:hover::after, .vd-tip[data-tip]:focus-visible::after {
    content: attr(data-tip); position: absolute; left: 50%; transform: translateX(-50%); bottom: 100%; margin-bottom: 6px; width: max-content; max-width: 220px;
    white-space: normal; text-align: left; line-height: 1.35; font-size: 11px; font-weight: 400; text-transform: none; letter-spacing: 0; padding: 6px 8px; border-radius: 4px;
    background: var(--ork-bg-dark); color: var(--ork-text-light); box-shadow: 0 2px 6px rgba(0,0,0,.25); z-index: 20; pointer-events: none;
}
.vd-tip.vd-tip-r[data-tip]:hover::after, .vd-tip.vd-tip-r[data-tip]:focus-visible::after { left: auto; right: 0; transform: none; }
.vd-tip.vd-tip-l[data-tip]:hover::after, .vd-tip.vd-tip-l[data-tip]:focus-visible::after { left: 0; transform: none; }

/* latency + split bars */
.vd-bars { display: grid; gap: 7px; }
.vd-bar { display: grid; grid-template-columns: 78px 1fr 90px; gap: 8px; align-items: center; font-size: 12px; color: var(--ork-text-secondary); }
.vd-bar-track { background: var(--ork-bg-tertiary); border-radius: 4px; height: 12px; overflow: hidden; }
.vd-bar-fill { display: block; height: 100%; background: var(--ork-blue-primary); opacity: .85; border-radius: 4px; }
.vd-bar-n { text-align: right; color: var(--ork-text); font-variant-numeric: tabular-nums; }
.vd-two { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
@media (max-width: 700px) { .vd-two { grid-template-columns: 1fr; } .vd-bar { grid-template-columns: 64px 1fr 74px; } }
@media (max-width: 700px) { .vd-seg button, .vd-btn { min-height: 36px; } .vd-card .dataTables_paginate .paginate_button { padding: 8px 12px; } }

/* tables */
.vd-scroll { overflow-x: auto; }
.vd-card table.dataTable { width: 100%; }
.vd-card table.dataTable th, .vd-card table.dataTable td { color: var(--ork-text); font-size: 13px; }
.vd-card table.dataTable thead th { color: var(--ork-text-secondary); border-bottom-color: var(--ork-border); }
.vd-card table.dataTable tbody tr { background: transparent; }
.vd-card table.dataTable.display tbody tr.odd, .vd-card table.dataTable.stripe tbody tr.odd { background: transparent; }
.vd-card table.dataTable.display tbody td { border-top-color: var(--ork-divider); }
.vd-card table.dataTable tbody tr > .sorting_1, .vd-card table.dataTable tbody tr > .sorting_2 { box-shadow: none !important; }
.vd-card table.dataTable.display tbody tr:hover { background: var(--ork-bg-secondary); }
.vd-card table.dataTable.no-footer { border-bottom-color: var(--ork-border); }
.vd-card .dataTables_filter, .vd-card .dataTables_length, .vd-card .dataTables_info, .vd-card .dataTables_paginate { color: var(--ork-text-secondary); }
.vd-card .dataTables_filter input, .vd-card .dataTables_length select { background: var(--ork-input-bg); color: var(--ork-text); border: 1px solid var(--ork-input-border); border-radius: 6px; padding: 4px 8px; }
.vd-card .dataTables_paginate .paginate_button { color: var(--ork-text-secondary) !important; }
.vd-card .dataTables_paginate .paginate_button.disabled, .vd-card .dataTables_paginate .paginate_button.disabled:hover { color: var(--ork-text-secondary) !important; opacity: .5; background: transparent !important; }
.vd-card .dataTables_paginate .paginate_button.current { background: var(--ork-bg-tertiary) !important; border-color: var(--ork-border) !important; color: var(--ork-text) !important; }
.vd-card table.dataTable thead th.vd-num, .vd-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.vd-mono { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12px; word-break: break-all; }
.vd-prefix { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 11px; color: var(--ork-text-secondary); }
.vd-link { background: none; border: 0; padding: 0; color: var(--ork-blue-link); cursor: pointer; font: inherit; font-weight: 600; text-align: left; }
.vd-link:hover { text-decoration: underline; }
html:not([data-theme="dark"]) .vd-link { color: #2b6cb0; }
.vd-pill { display: inline-block; padding: 2px 9px; border-radius: 10px; font-size: 11px; font-weight: 700; white-space: nowrap; }
.vd-pill-high { background: var(--ork-badge-red-bg); color: var(--ork-badge-red-text); }
.vd-pill-medium { background: var(--ork-badge-orange-bg); color: var(--ork-badge-orange-text); }
.vd-pill-low { background: var(--ork-badge-gray-bg); color: var(--ork-badge-gray-text); }
.vd-ok { display: flex; align-items: center; gap: 8px; color: var(--ork-badge-green-text); font-size: 13px; font-weight: 600; }

.vd-pill-ok { background: var(--ork-badge-green-bg); color: var(--ork-badge-green-text); }
.vd-pill-info { background: var(--ork-badge-blue-bg, var(--ork-bg-tertiary)); color: var(--ork-badge-blue-text, var(--ork-text)); }
.vd-detail { font-size: 11px; color: var(--ork-text-secondary); margin-top: 3px; line-height: 1.5; }
.vd-info { text-align: left; font-size: 12px; color: var(--ork-text-secondary); margin: 0 0 10px; line-height: 1.5; }
.vd-card table.dataTable td.vd-col-value, .vd-card table.dataTable td.vd-col-label { white-space: normal; }
.vd-card table.dataTable td.vd-col-label { min-width: 200px; }
</style>

<div class="rp-root vd-root">
    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fas fa-hourglass-half rp-header-icon"></i>
                <h1 class="rp-header-title">API v1 Readiness</h1>
            </div>
            <div class="rp-header-scope">
                <a class="rp-scope-chip" href="<?= UIR ?>AdminApi/keys"><i class="fas fa-key"></i> API Keys</a>
                <a class="rp-scope-chip" href="<?= UIR ?>AdminApi/usage"><i class="fas fa-chart-line"></i> API Usage</a>
            </div>
        </div>
        <div class="rp-header-actions"></div>
    </div>
    <div class="rp-context"><i class="fas fa-info-circle rp-context-icon"></i>
        <span>How much the older v1 API is still used, and where each retirement criterion stands today. v1 is deprecated but no retirement date or stage is scheduled, so this page measures; it does not count down. Counts are kept per UTC day.</span>
    </div>

<?php if ($__vd_denied): ?>
    <div class="vd-banner vd-banner-danger vd-show"><?= htmlspecialchars((string)($Error ?? 'Not authorized.')) ?></div>
</div>
<?php return; endif; ?>

    <div class="vd-banner vd-banner-warn" id="vd-relogin" role="alert">Your session has ended. <a href="<?= UIR ?>Login/login">Log in again</a>, then reload this page.</div>
    <div class="vd-banner vd-banner-danger" id="vd-error" role="alert"></div>

    <div class="vd-controls">
        <div class="vd-seg" role="group" aria-label="Time range" id="vd-range">
            <button type="button" data-days="30" aria-pressed="true">30 days</button>
            <button type="button" data-days="90" aria-pressed="false">90 days</button>
        </div>
        <button type="button" class="vd-btn" id="vd-refresh"><i class="fas fa-sync-alt"></i> Refresh</button>
        <span class="vd-sub" id="vd-window"></span>
    </div>

    <div class="vd-tiles" id="vd-tiles" aria-live="polite"></div>

    <section class="vd-card" aria-labelledby="vd-both-h">
        <div class="vd-card-hd"><h2 class="vd-h" id="vd-both-h">v1 and v2 side by side</h2><span class="vd-sub">share of all API calls, 30 and 90 days</span></div>
        <div class="vd-bars" id="vd-both"></div>
    </section>

    <section class="vd-card" aria-labelledby="vd-crit-h">
        <div class="vd-card-hd"><h2 class="vd-h" id="vd-crit-h"><i class="fas fa-clipboard-check"></i> Retirement criteria</h2><span class="vd-sub">measurements only; no stage is scheduled</span></div>
        <p class="vd-info">Each row is a threshold from the retirement plan with today's number beside it. &ldquo;At target&rdquo; only says the number is on the right side of the line; it does not start anything.</p>
        <div class="vd-scroll">
            <table id="vd-crit" class="display">
                <thead><tr><th class="vd-col-stage">Stage</th><th class="vd-col-label">Criterion</th><th class="vd-col-target">Target</th><th class="vd-col-value">Now</th><th class="vd-col-met">Status</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </section>

    <section class="vd-card" aria-labelledby="vd-cons-h">
        <div class="vd-card-hd"><h2 class="vd-h" id="vd-cons-h">Named consumers</h2><span class="vd-sub" id="vd-cons-sub"></span></div>
        <div class="vd-scroll">
            <table id="vd-cons" class="display">
                <thead><tr><th class="vd-col-name">Consumer</th><th class="vd-col-v1 vd-num">v1 calls</th><th class="vd-col-v2 vd-num">v2 calls</th>
                    <th class="vd-col-pv2 vd-num"><span class="vd-tip" tabindex="0" data-tip="v2 calls divided by v1 plus v2 calls from this consumer. The retirement target is 99 percent for 30 days.">On v2</span></th>
                    <th class="vd-col-keyed vd-num"><span class="vd-tip" tabindex="0" data-tip="Share of this consumer's v1 calls that carried a valid API key.">v1 keyed</span></th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </section>

    <section class="vd-card" aria-labelledby="vd-party-h">
        <div class="vd-card-hd"><h2 class="vd-h" id="vd-party-h">First-party and third-party</h2>
            <span class="vd-sub vd-tip vd-tip-r" tabindex="0" data-tip="ORK-Web is a label set when a v1 call is same-origin with the website. Any non-browser client can forge it, so it is telemetry, not proof.">what is ORK-Web?</span></div>
        <div class="vd-bars" id="vd-party"></div>
    </section>

    <section class="vd-card" aria-labelledby="vd-cl-h">
        <div class="vd-card-hd"><h2 class="vd-h" id="vd-cl-h">v1 calls by client</h2><span class="vd-sub" id="vd-cl-sub"></span></div>
        <div class="vd-scroll">
            <table id="vd-clients" class="display">
                <thead><tr><th class="vd-col-client">Client</th><th class="vd-col-who">Who</th><th class="vd-col-calls vd-num">Calls</th><th class="vd-col-sv1 vd-num">Of v1</th><th class="vd-col-stot vd-num">Of all API calls</th><th class="vd-col-err vd-num">Errors</th><th class="vd-col-keyedc vd-num">With a key</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </section>

    <section class="vd-card" aria-labelledby="vd-key-h">
        <div class="vd-card-hd"><h2 class="vd-h" id="vd-key-h">v1 calls by key</h2><span class="vd-sub">calls with no key are listed as &ldquo;No key&rdquo;</span></div>
        <div class="vd-scroll">
            <table id="vd-keys" class="display">
                <thead><tr><th class="vd-col-key">Key</th><th class="vd-col-calls vd-num">Calls</th><th class="vd-col-sv1 vd-num">Of v1</th><th class="vd-col-stot vd-num">Of all API calls</th><th class="vd-col-err vd-num">Errors</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </section>

    <section class="vd-card" aria-labelledby="vd-ns-h">
        <div class="vd-card-hd"><h2 class="vd-h" id="vd-ns-h">Methods with traffic but no v2 successor</h2><span class="vd-sub" id="vd-ns-sub"></span></div>
        <div class="vd-scroll">
            <table id="vd-nosucc" class="display">
                <thead><tr><th class="vd-col-method">v1 method</th><th class="vd-col-kind">Kind</th><th class="vd-col-calls vd-num">Calls</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </section>
</div>

<script>
(function () {
'use strict';
var CFG = <?= json_encode(['ajax' => (string)($V1Ajax ?? '')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
function $(id) { return document.getElementById(id); }
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
function nf(n) { return Number(n || 0).toLocaleString(); }
function pc(n) { n = Number(n || 0); return (n >= 10 || n === 0 ? n.toFixed(n === 0 ? 0 : 1) : n.toFixed(2)) + '%'; }
function humanDay(s) {
    var d = new Date(s + 'T00:00:00Z'); if (isNaN(d)) return s;
    return d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric', timeZone: 'UTC' });
}
function fail(msg) { var e = $('vd-error'); e.textContent = msg; e.classList.add('vd-show'); }
function clearFail() { $('vd-error').classList.remove('vd-show'); }

var days = 30, data = null, tables = {};

function get(action) {
    return fetch(CFG.ajax + action, { credentials: 'same-origin', redirect: 'manual', headers: { 'Accept': 'application/json' } }).then(function (res) {
        var ct = res.headers.get('Content-Type') || '';
        if (res.status >= 500) return { status: 1, error: 'server_error', detail: 'The server returned an error (' + res.status + ').' };
        if (res.type === 'opaqueredirect' || (res.status >= 300 && res.status < 400) || ct.indexOf('json') < 0) return { status: 5, error: 'session_ended' };
        return res.json().catch(function () { return { status: 5, error: 'session_ended' }; });
    }, function () { return { status: 1, error: 'network', detail: 'Could not reach the server.' }; }).then(function (r) {
        if (r && r.status === 5) { $('vd-relogin').classList.add('vd-show'); }
        return r;
    });
}

function tile(n, label, sub, cls, tip) {
    return '<div class="vd-tile ' + (cls || '') + (tip ? ' vd-tip' : '') + '"' + (tip ? ' tabindex="0" data-tip="' + esc(tip) + '"' : '') + '><div class="vd-tile-n">' + n + '</div><div class="vd-tile-l">' + esc(label) + '</div>' +
        (sub ? '<div class="vd-tile-s">' + esc(sub) + '</div>' : '') + '</div>';
}
function bar(label, n, total, tip) {
    var p = total > 0 ? n / total * 100 : 0;
    return '<div class="vd-bar"><span>' + esc(label) + '</span><span class="vd-bar-track' + (tip ? ' vd-tip' : '') + '"' + (tip ? ' tabindex="0" data-tip="' + esc(tip) + '"' : '') + '><span class="vd-bar-fill" style="width:' + p + '%"></span></span><span class="vd-bar-n">' + nf(n) + ' (' + pc(p) + ')</span></div>';
}
function dt(id, cols, empty, order) {
    return jQuery('#' + id).DataTable({
        data: [], columns: cols, order: order, pageLength: 10, autoWidth: false, lengthMenu: [10, 25, 50, 100],
        language: { emptyTable: empty, zeroRecords: 'Nothing matches.' }
    });
}
function fill(t, rows) { t.clear().rows.add(rows || []).draw(); t.columns.adjust(); }
function numCol(field, cls, fmt) {
    return { data: field, className: cls + ' vd-num', render: function (d, t) { return t === 'display' ? fmt(d) : d; } };
}
var MET = { true: ['ok', 'At target'], false: ['medium', 'Below target'], null: ['low', 'Not measured here'] };

function initTables() {
    tables.crit = dt('vd-crit', [
        { data: 'stage', className: 'vd-col-stage' },
        { data: 'label', className: 'vd-col-label', render: function (d) { return esc(d); } },
        { data: 'target', className: 'vd-col-target', render: function (d) { return esc(d); } },
        { data: 'value', className: 'vd-col-value', render: function (d, t, r) {
            if (t !== 'display') return d || '';
            var h = esc(d || '');
            if (r.detail && r.detail.length) {
                h += '<div class="vd-detail">' + r.detail.map(function (x) { return esc(x.label) + ': ' + esc(x.value); }).join('<br>') + '</div>';
            }
            return h;
        } },
        { data: 'met', className: 'vd-col-met', render: function (d, t) {
            var m = MET[d === null || d === undefined ? null : !!d];
            return t === 'display' ? '<span class="vd-pill vd-pill-' + m[0] + '">' + m[1] + '</span>' : m[1];
        } }
    ], 'No criteria.', [[0, 'asc']]);
    tables.crit.order([]);
    tables.cons = dt('vd-cons', [
        { data: 'name', className: 'vd-col-name', render: function (d) { return esc(d); } },
        numCol('v1_calls', 'vd-col-v1', nf), numCol('v2_calls', 'vd-col-v2', nf),
        { data: 'v2_percent', className: 'vd-col-pv2 vd-num', render: function (d, t, r) { return t === 'display' ? (r.v1_calls + r.v2_calls ? pc(d) : '<span class="vd-sub">no calls</span>') : d; } },
        { data: 'keyed_percent', className: 'vd-col-keyed vd-num', render: function (d, t, r) { return t === 'display' ? (r.v1_calls ? pc(d) : '<span class="vd-sub">no v1 calls</span>') : d; } }
    ], 'No named consumers.', [[1, 'desc']]);
    tables.clients = dt('vd-clients', [
        { data: 'client', className: 'vd-col-client', render: function (d) { return d ? esc(d) : '<span class="vd-sub">(none sent)</span>'; } },
        { data: 'first_party', className: 'vd-col-who', render: function (d, t, r) {
            if (t !== 'display') return d ? 'First-party' : 'Third-party';
            return d ? '<span class="vd-pill vd-pill-info">First-party</span>' : '<span class="vd-pill vd-pill-low">Third-party</span>' + (r.consumer ? ' <span class="vd-sub">' + esc(r.consumer) + '</span>' : '');
        } },
        numCol('calls', 'vd-col-calls', nf),
        numCol('share_of_v1', 'vd-col-sv1', pc), numCol('share_of_total', 'vd-col-stot', pc),
        numCol('errors', 'vd-col-err', nf), numCol('keyed_calls', 'vd-col-keyedc', nf)
    ], 'No v1 calls in this range.', [[2, 'desc']]);
    tables.keys = dt('vd-keys', [
        { data: null, className: 'vd-col-key', render: function (d, t, r) {
            if (t !== 'display') return r.api_key_id ? r.key_name : 'No key';
            return r.api_key_id ? esc(r.key_name) + '<div class="vd-prefix">' + esc(r.key_prefix) + '</div>' : '<span class="vd-tip" tabindex="0" data-tip="v1 calls that carried no in-app key: the website itself and any client that has not moved to a key.">No key</span>';
        } },
        numCol('calls', 'vd-col-calls', nf), numCol('share_of_v1', 'vd-col-sv1', pc), numCol('share_of_total', 'vd-col-stot', pc), numCol('errors', 'vd-col-err', nf)
    ], 'No v1 calls in this range.', [[1, 'desc']]);
    tables.nosucc = dt('vd-nosucc', [
        { data: 'endpoint', className: 'vd-col-method vd-mono', render: function (d) { return esc(d); } },
        { data: 'mutating', className: 'vd-col-kind', render: function (d, t) { return t === 'display' ? (d ? '<span class="vd-pill vd-pill-medium vd-tip" tabindex="0" data-tip="Looks like a write, judged from the method name.">Write</span>' : '<span class="vd-pill vd-pill-low">Read</span>') : (d ? 'Write' : 'Read'); } },
        numCol('calls', 'vd-col-calls', nf)
    ], 'Every v1 method with traffic has a v2 successor.', [[2, 'desc']]);
}

function render() {
    var w = data.windows[days];
    var t = w.totals, p = w.party;
    $('vd-window').textContent = humanDay(w.from) + ' to ' + humanDay(w.to) + ' (UTC days)';
    var h = tile(nf(t.v1), 'v1 calls', 'last ' + days + ' days', '', 'Every call to the older JSON service and JSONService endpoints recorded in this range.');
    h += tile(pc(t.v1_share), 'Of all API calls', nf(t.v1) + ' of ' + nf(t.all), '', 'v1 calls divided by v1 plus v2 calls.');
    h += tile(nf(p.first_party), 'First-party (ORK-Web)', pc(p.first_party_share_of_v1) + ' of v1', '', 'v1 calls labelled as the website\'s own same-origin traffic.');
    h += tile(nf(p.third_party), 'Third-party', pc(p.third_party_share_of_v1) + ' of v1', '', 'Every other v1 client.');
    h += tile(nf(w.no_successor.length), 'No successor', 'methods with traffic', w.no_successor.length ? 'vd-tile-warn' : '', 'v1 methods called in this range that have no v2 operation in the generated map.');
    $('vd-tiles').innerHTML = h;
    var b = '';
    [30, 90].forEach(function (d) { var x = data.windows[d].totals; b += bar('v1, ' + d + ' days', x.v1, x.all) + bar('v2, ' + d + ' days', x.v2, x.all); });
    $('vd-both').innerHTML = (data.windows[30].totals.all || data.windows[90].totals.all) ? b : '<div class="vd-empty">No API calls recorded yet.</div>';
    $('vd-party').innerHTML = t.v1 ? bar('First-party', p.first_party, t.v1) + bar('Third-party', p.third_party, t.v1) +
        '<div class="vd-sub">Third-party v1 traffic is ' + pc(p.third_party_share_of_total) + ' of all API calls in this range.</div>' : '<div class="vd-empty">No v1 calls in this range.</div>';
    fill(tables.crit, data.criteria);
    fill(tables.cons, w.consumers);
    $('vd-cons-sub').textContent = data.consumers_note;
    fill(tables.clients, w.by_client);
    fill(tables.keys, w.by_key);
    fill(tables.nosucc, w.no_successor);
    $('vd-ns-sub').textContent = w.no_successor.length ? w.no_successor.length + ' method(s) in ' + days + ' days' : '';
}
function load() {
    clearFail();
    return get('readiness').then(function (r) {
        if (r.status !== 0) { if (r.error !== 'session_ended') fail('Could not load v1 usage: ' + (r.detail || r.error)); return; }
        data = r; render();
    });
}
document.addEventListener('DOMContentLoaded', function () {
    initTables();
    $('vd-range').addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('button[data-days]') : null; if (!b) return;
        days = parseInt(b.getAttribute('data-days'), 10);
        Array.prototype.forEach.call($('vd-range').querySelectorAll('button'), function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        if (data) render();
    });
    $('vd-refresh').addEventListener('click', load);
    load();
});
})();
</script>
