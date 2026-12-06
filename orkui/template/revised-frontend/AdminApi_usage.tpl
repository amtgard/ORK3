<?php
/**
 * API v2 usage dashboards (H-06) and the needs-attention panel (H-07). ORK admin only.
 * Backend: Controller_AdminApi::usage / usageajax (read-only JSON, no mutations here).
 * Like the key pages it loads no third-party script (spec U18): DataTables from the pinned
 * local copy, and the charts are plain HTML/CSS columns built from the JSON, so they follow
 * the --ork-* tokens in both themes without a chart library.
 */
$__ua_denied = !empty($UsageDenied);
$__ua_rp_css = HTTP_TEMPLATE . 'default/style/reports.css?v=' . (int)@filemtime(DIR_TEMPLATE . 'default/style/reports.css');
?>
<link rel="stylesheet" href="<?= $__ua_rp_css ?>">
<?php include __DIR__ . '/_key_page_vendor_assets.tpl'; ?>
<style>
/* API usage page. Colours come from --ork-* tokens; html[data-theme="dark"] flips them, with explicit
   overrides below only where orkui.css global control and heading rules would win. */
.ua-root { margin-top: 3px; }
.ua-root .rp-header-title { font-size: 20px; }
.ua-root h2.ua-h, .ua-root h3.ua-h {
    background: transparent; border: none; text-shadow: none; padding: 0; border-radius: 0;
    margin: 0 0 10px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: var(--ork-text-secondary);
}
.ua-banner { display: none; border-radius: 6px; padding: 10px 14px; margin: 12px 0; font-size: 13px; border: 1px solid; }
.ua-banner.ua-show { display: block; }
.ua-banner-warn { background: var(--ork-alert-warning-bg); border-color: var(--ork-alert-warning-border); color: var(--ork-alert-warning-text); }
.ua-banner-danger { background: var(--ork-alert-danger-bg); border-color: var(--ork-alert-danger-border); color: var(--ork-alert-danger-text); }
.ua-banner a { color: inherit; font-weight: 700; text-decoration: underline; }

.ua-card { background: var(--ork-card-bg); border: 1px solid var(--ork-border); border-radius: 8px; padding: 16px; margin-top: 14px; box-shadow: var(--ork-shadow-card); }
.ua-card-hd { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; margin-bottom: 10px; }
.ua-card-hd .ua-h { margin: 0; }
.ua-sub { font-size: 12px; color: var(--ork-text-secondary); }

/* controls */
.ua-controls { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin-top: 14px; }
.ua-seg { display: inline-flex; border: 1px solid var(--ork-input-border); border-radius: 8px; overflow: hidden; }
.ua-seg button { border: 0; border-right: 1px solid var(--ork-input-border); background: var(--ork-card-bg); color: var(--ork-text-secondary);
    padding: 6px 14px; font-size: 12px; font-weight: 600; cursor: pointer; font-family: inherit; }
.ua-seg button:last-child { border-right: 0; }
.ua-seg button:hover { background: var(--ork-bg-tertiary); color: var(--ork-text); }
.ua-seg button[aria-pressed="true"] { background: var(--ork-blue-primary); color: #fff; }
html[data-theme="dark"] .ua-seg button[aria-pressed="true"] { color: #1a202c; }
.ua-controls label { font-size: 12px; font-weight: 600; color: var(--ork-text-secondary); display: inline-flex; align-items: center; gap: 6px; }
.ua-controls select { background: var(--ork-input-bg); color: var(--ork-text); border: 1px solid var(--ork-input-border); border-radius: 6px; padding: 6px 9px; font-size: 13px; font-family: inherit; max-width: 100%; }
.ua-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 6px; font-size: 12px; font-weight: 600; cursor: pointer;
    border: 1px solid var(--ork-input-border); background: var(--ork-bg-secondary); color: var(--ork-text); font-family: inherit; }
.ua-btn:hover { background: var(--ork-bg-tertiary); }

/* tiles */
.ua-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(135px, 1fr)); gap: 12px; margin-top: 14px; }
.ua-tile { background: var(--ork-card-bg); border: 1px solid var(--ork-border); border-radius: 8px; padding: 12px; text-align: center; box-shadow: var(--ork-shadow-card); position: relative; }
.ua-tile-n { font-size: 22px; font-weight: 700; color: var(--ork-text); line-height: 1.2; }
.ua-tile-l { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--ork-text-secondary); margin-top: 3px; }
.ua-tile-s { font-size: 11px; color: var(--ork-text-secondary); margin-top: 2px; }
.ua-tile-warn .ua-tile-n { color: var(--ork-badge-orange-text); }
.ua-tile-bad .ua-tile-n { color: var(--ork-red-danger); }
html[data-theme="dark"] .ua-tile-bad .ua-tile-n { color: #fc8181; }

/* tooltips: data-tip, wrapping, never wider than the screen */
.ua-tip { position: relative; cursor: help; }
.ua-tip[data-tip]:hover::after, .ua-tip[data-tip]:focus-visible::after {
    content: attr(data-tip); position: absolute; left: 50%; transform: translateX(-50%); bottom: 100%; margin-bottom: 6px; width: max-content; max-width: 220px;
    white-space: normal; text-align: left; line-height: 1.35; font-size: 11px; font-weight: 400; text-transform: none; letter-spacing: 0; padding: 6px 8px; border-radius: 4px;
    background: var(--ork-bg-dark); color: var(--ork-text-light); box-shadow: 0 2px 6px rgba(0,0,0,.25); z-index: 20; pointer-events: none;
}
.ua-tip.ua-tip-r[data-tip]:hover::after, .ua-tip.ua-tip-r[data-tip]:focus-visible::after { left: auto; right: 0; transform: none; }
.ua-tip.ua-tip-l[data-tip]:hover::after, .ua-tip.ua-tip-l[data-tip]:focus-visible::after { left: 0; transform: none; }

/* column chart */
.ua-chart { display: flex; align-items: flex-end; gap: 2px; height: 170px; border-bottom: 1px solid var(--ork-border-dark); padding-top: 8px; }
.ua-col { flex: 1 1 0; min-width: 0; height: 100%; display: flex; flex-direction: column-reverse; justify-content: flex-start; }
.ua-seg-ok, .ua-seg-4, .ua-seg-429, .ua-seg-5 { display: block; width: 100%; min-height: 0; }
.ua-seg-ok { background: var(--ork-blue-primary); opacity: .85; }
.ua-seg-4 { background: var(--ork-badge-orange-text); }
.ua-seg-429 { background: var(--ork-badge-purple-text); }
.ua-seg-5 { background: var(--ork-red-danger); }
html[data-theme="dark"] .ua-seg-5 { background: #fc8181; }
.ua-col:hover .ua-seg-ok { opacity: 1; }
.ua-axis { display: flex; justify-content: space-between; font-size: 11px; color: var(--ork-text-secondary); margin-top: 4px; }
.ua-legend { display: flex; flex-wrap: wrap; gap: 4px 14px; font-size: 12px; color: var(--ork-text-secondary); margin-top: 8px; }
.ua-legend i { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 5px; vertical-align: -1px; }
.ua-empty { color: var(--ork-text-secondary); font-size: 13px; padding: 24px 0; text-align: center; }

/* latency + split bars */
.ua-bars { display: grid; gap: 7px; }
.ua-bar { display: grid; grid-template-columns: 78px 1fr 90px; gap: 8px; align-items: center; font-size: 12px; color: var(--ork-text-secondary); }
.ua-bar-track { background: var(--ork-bg-tertiary); border-radius: 4px; height: 12px; overflow: hidden; }
.ua-bar-fill { display: block; height: 100%; background: var(--ork-blue-primary); opacity: .85; border-radius: 4px; }
.ua-bar-n { text-align: right; color: var(--ork-text); font-variant-numeric: tabular-nums; }
.ua-two { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
@media (max-width: 700px) { .ua-two { grid-template-columns: 1fr; } .ua-bar { grid-template-columns: 64px 1fr 74px; } }
@media (max-width: 700px) { .ua-seg button, .ua-btn, #ua-key-select { min-height: 36px; } .ua-card .dataTables_paginate .paginate_button { padding: 8px 12px; } }

/* quota meter */
.ua-meter { background: var(--ork-bg-tertiary); border-radius: 6px; height: 12px; overflow: hidden; margin: 6px 0 4px; }
.ua-meter > span { display: block; height: 100%; background: var(--ork-blue-primary); }
.ua-meter.ua-hot > span { background: var(--ork-badge-orange-text); }
.ua-meter.ua-full > span { background: var(--ork-red-danger); }
.ua-kv { display: grid; grid-template-columns: 130px 1fr; gap: 4px 12px; font-size: 13px; margin: 0; }
.ua-kv dt { color: var(--ork-text-secondary); } .ua-kv dd { margin: 0; color: var(--ork-text); word-break: break-word; }
@media (max-width: 520px) { .ua-kv { grid-template-columns: 1fr; } .ua-kv dd { margin-bottom: 6px; } }

/* tables */
.ua-scroll { overflow-x: auto; }
.ua-card table.dataTable { width: 100%; }
.ua-card table.dataTable th, .ua-card table.dataTable td { color: var(--ork-text); font-size: 13px; }
.ua-card table.dataTable thead th { color: var(--ork-text-secondary); border-bottom-color: var(--ork-border); }
.ua-card table.dataTable tbody tr { background: transparent; }
.ua-card table.dataTable.display tbody tr.odd, .ua-card table.dataTable.stripe tbody tr.odd { background: transparent; }
.ua-card table.dataTable.display tbody td { border-top-color: var(--ork-divider); }
.ua-card table.dataTable tbody tr > .sorting_1, .ua-card table.dataTable tbody tr > .sorting_2 { box-shadow: none !important; }
.ua-card table.dataTable.display tbody tr:hover { background: var(--ork-bg-secondary); }
.ua-card table.dataTable.no-footer { border-bottom-color: var(--ork-border); }
.ua-card .dataTables_filter, .ua-card .dataTables_length, .ua-card .dataTables_info, .ua-card .dataTables_paginate { color: var(--ork-text-secondary); }
.ua-card .dataTables_filter input, .ua-card .dataTables_length select { background: var(--ork-input-bg); color: var(--ork-text); border: 1px solid var(--ork-input-border); border-radius: 6px; padding: 4px 8px; }
.ua-card .dataTables_paginate .paginate_button { color: var(--ork-text-secondary) !important; }
.ua-card .dataTables_paginate .paginate_button.disabled, .ua-card .dataTables_paginate .paginate_button.disabled:hover { color: var(--ork-text-secondary) !important; opacity: .5; background: transparent !important; }
.ua-card .dataTables_paginate .paginate_button.current { background: var(--ork-bg-tertiary) !important; border-color: var(--ork-border) !important; color: var(--ork-text) !important; }
.ua-card table.dataTable thead th.ua-num, .ua-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.ua-mono { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12px; word-break: break-all; }
.ua-prefix { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 11px; color: var(--ork-text-secondary); }
.ua-link { background: none; border: 0; padding: 0; color: var(--ork-blue-link); cursor: pointer; font: inherit; font-weight: 600; text-align: left; }
.ua-link:hover { text-decoration: underline; }
html:not([data-theme="dark"]) .ua-link { color: #2b6cb0; }
.ua-pill { display: inline-block; padding: 2px 9px; border-radius: 10px; font-size: 11px; font-weight: 700; white-space: nowrap; }
.ua-pill-high { background: var(--ork-badge-red-bg); color: var(--ork-badge-red-text); }
.ua-pill-medium { background: var(--ork-badge-orange-bg); color: var(--ork-badge-orange-text); }
.ua-pill-low { background: var(--ork-badge-gray-bg); color: var(--ork-badge-gray-text); }
.ua-ok { display: flex; align-items: center; gap: 8px; color: var(--ork-badge-green-text); font-size: 13px; font-weight: 600; }
</style>

<div class="rp-root ua-root">
    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fas fa-chart-line rp-header-icon"></i>
                <h1 class="rp-header-title">API Usage</h1>
            </div>
            <div class="rp-header-scope"><a class="rp-scope-chip" href="<?= UIR ?>AdminApi/keys"><i class="fas fa-key"></i> API Keys</a></div>
        </div>
        <div class="rp-header-actions"></div>
    </div>
    <div class="rp-context"><i class="fas fa-info-circle rp-context-icon"></i>
        <span>How the ORK API is being used, and what needs a look today. Counts are kept per UTC day, so &ldquo;24 hours&rdquo; means the current UTC day. Latency percentiles are estimates from five timing buckets.</span>
    </div>

<?php if ($__ua_denied): ?>
    <div class="ua-banner ua-banner-danger ua-show"><?= htmlspecialchars((string)($Error ?? 'Not authorized.')) ?></div>
</div>
<?php return; endif; ?>

    <div class="ua-banner ua-banner-warn" id="ua-relogin" role="alert">Your session has ended. <a href="<?= UIR ?>Login/login">Log in again</a>, then reload this page.</div>
    <div class="ua-banner ua-banner-danger" id="ua-error" role="alert"></div>

    <section class="ua-card" id="ua-attn-card" aria-labelledby="ua-attn-h">
        <div class="ua-card-hd">
            <h2 class="ua-h" id="ua-attn-h"><i class="fas fa-bell"></i> Needs attention</h2>
            <span class="ua-sub" id="ua-attn-sub"></span>
        </div>
        <div class="ua-scroll">
            <table id="ua-attn" class="display">
                <thead><tr><th class="ua-col-sev">Priority</th><th class="ua-col-rule">Finding</th><th class="ua-col-subject">Who</th><th class="ua-col-detail">Detail</th><th class="ua-col-when">Since</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </section>

    <div class="ua-controls">
        <div class="ua-seg" role="group" aria-label="Time range" id="ua-range">
            <button type="button" data-days="1" aria-pressed="false" class="ua-tip ua-tip-l" data-tip="The current UTC day so far. Usage is counted per UTC day.">24 hours</button>
            <button type="button" data-days="7" aria-pressed="true">7 days</button>
            <button type="button" data-days="30" aria-pressed="false">30 days</button>
            <button type="button" data-days="90" aria-pressed="false">90 days</button>
        </div>
        <label>View <select id="ua-key-select"><option value="0">All keys</option></select></label>
        <button type="button" class="ua-btn" id="ua-refresh"><i class="fas fa-sync-alt"></i> Refresh</button>
        <span class="ua-sub" id="ua-window"></span>
    </div>

    <div class="ua-tiles" id="ua-tiles" aria-live="polite"></div>

    <section class="ua-card" id="ua-key-card" style="display:none" aria-labelledby="ua-key-h">
        <div class="ua-card-hd"><h2 class="ua-h" id="ua-key-h">Key</h2><span class="ua-sub" id="ua-key-state"></span></div>
        <div class="ua-two">
            <dl class="ua-kv" id="ua-key-kv"></dl>
            <div id="ua-quota"></div>
        </div>
    </section>

    <section class="ua-card" aria-labelledby="ua-chart-h">
        <div class="ua-card-hd"><h2 class="ua-h" id="ua-chart-h">Calls per day</h2><span class="ua-sub" id="ua-chart-sub"></span></div>
        <div id="ua-chart-wrap"></div>
        <div class="ua-legend" aria-hidden="true">
            <span><i style="background:var(--ork-blue-primary)"></i>Successful</span>
            <span><i style="background:var(--ork-badge-orange-text)"></i>4xx</span>
            <span><i style="background:var(--ork-badge-purple-text)"></i>429 limited</span>
            <span><i style="background:var(--ork-red-danger)"></i>5xx</span>
        </div>
    </section>

    <div class="ua-two" style="margin-top:0">
        <section class="ua-card" aria-labelledby="ua-lat-h">
            <div class="ua-card-hd"><h2 class="ua-h" id="ua-lat-h">Response time</h2><span class="ua-sub">share of calls</span></div>
            <div class="ua-bars" id="ua-lat"></div>
        </section>
        <section class="ua-card" aria-labelledby="ua-ver-h" id="ua-ver-card">
            <div class="ua-card-hd"><h2 class="ua-h" id="ua-ver-h">v1 and v2</h2><span class="ua-sub">calls by API version</span></div>
            <div class="ua-bars" id="ua-ver"></div>
        </section>
    </div>

    <section class="ua-card" id="ua-keys-card" aria-labelledby="ua-keys-h">
        <div class="ua-card-hd"><h2 class="ua-h" id="ua-keys-h">By key</h2><span class="ua-sub">Pick a key name to see its own dashboard. The v1 row is calls with no v2 key.</span></div>
        <div class="ua-scroll">
            <table id="ua-keys" class="display">
                <thead><tr><th class="ua-col-key">Key</th><th class="ua-col-calls ua-num">Calls</th><th class="ua-col-e4 ua-num">4xx</th><th class="ua-col-e5 ua-num">5xx</th><th class="ua-col-l429 ua-num">429</th>
                    <th class="ua-col-p50 ua-num">p50 ms</th><th class="ua-col-p95 ua-num">p95 ms</th><th class="ua-col-avg ua-num">Avg ms</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </section>

    <section class="ua-card" aria-labelledby="ua-ep-h">
        <div class="ua-card-hd"><h2 class="ua-h" id="ua-ep-h">By endpoint</h2><span class="ua-sub" id="ua-ep-sub"></span></div>
        <div class="ua-scroll">
            <table id="ua-endpoints" class="display">
                <thead><tr><th class="ua-col-endpoint">Endpoint</th><th class="ua-col-calls ua-num">Calls</th><th class="ua-col-e4 ua-num">4xx</th><th class="ua-col-e5 ua-num">5xx</th><th class="ua-col-l429 ua-num">429</th>
                    <th class="ua-col-p50 ua-num">p50 ms</th><th class="ua-col-p95 ua-num">p95 ms</th><th class="ua-col-avg ua-num">Avg ms</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </section>

    <section class="ua-card" id="ua-clients-card" style="display:none" aria-labelledby="ua-cl-h">
        <div class="ua-card-hd"><h2 class="ua-h" id="ua-cl-h">Client labels</h2><span class="ua-sub">what this key's callers call themselves</span></div>
        <div class="ua-scroll">
            <table id="ua-clients" class="display">
                <thead><tr><th class="ua-col-client">Client</th><th class="ua-col-calls ua-num">Calls</th><th class="ua-col-e4 ua-num">4xx</th><th class="ua-col-e5 ua-num">5xx</th><th class="ua-col-l429 ua-num">429</th>
                    <th class="ua-col-p50 ua-num">p50 ms</th><th class="ua-col-p95 ua-num">p95 ms</th><th class="ua-col-avg ua-num">Avg ms</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </section>
</div>

<script>
(function () {
'use strict';
var CFG = <?= json_encode(['ajax' => (string)($UsageAjax ?? ''), 'player' => UIR . 'Player/profile/', 'keys' => (string)($UsageKeysUrl ?? '')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
function $(id) { return document.getElementById(id); }
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
function nf(n) { return Number(n || 0).toLocaleString(); }
function pct(n, d) { return d > 0 ? (n / d * 100) : 0; }
function pctText(n, d) { var p = pct(n, d); return (p >= 10 || p === 0 ? p.toFixed(0) : p.toFixed(1)) + '%'; }
function ms(v) { return v == null ? '-' : nf(v); }
function utc(s) { return s ? new Date(String(s).replace(' ', 'T') + 'Z') : null; }
function human(s) {
    var d = utc(s); if (!d || isNaN(d)) return '';
    return d.toLocaleString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}
function humanDay(s) {
    var d = new Date(s + 'T00:00:00Z'); if (isNaN(d)) return s;
    return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' });
}
function fail(msg) { var e = $('ua-error'); e.textContent = msg; e.classList.add('ua-show'); }
function clearFail() { $('ua-error').classList.remove('ua-show'); }

var days = 7, keyId = 0, data = null, tables = {};
var RULES = {
    error_rate_5xx: 'Server errors (5xx) over 2%', error_rate_4xx: 'Client errors (4xx) over 30%', quota_near: 'Daily quota nearly used',
    expiring: 'Expires within 14 days', unused: 'Unused for 90 days', origin_denied: 'Origin refused', owner_lost_authority: 'Owner lost authority',
    acting_pending: 'Owner has not confirmed (3+ days)', rotation_grace_ending: 'Rotation grace ends within 48 hours', secret_in_browser: 'Secret key used in a browser',
    login_failures_key: 'Sign-in failures through a key', login_failures_site: 'Sign-in failures site-wide', denied_burst: 'Burst of permission refusals',
    sensitive_reads: 'Unusual sensitive reads', upstream_cap: 'Paid upstream near its daily cap'
};
var SEV = { high: 'High', medium: 'Medium', low: 'Low' };

// ---------------------------------------------------------------- transport
function get(action, params) {
    var url = CFG.ajax + action, q = [];
    Object.keys(params || {}).forEach(function (k) { q.push(encodeURIComponent(k) + '=' + encodeURIComponent(params[k])); });
    if (q.length) url += (url.indexOf('?') >= 0 ? '&' : '?') + q.join('&');
    return fetch(url, { credentials: 'same-origin', redirect: 'manual', headers: { 'Accept': 'application/json' } }).then(function (res) {
        var ct = res.headers.get('Content-Type') || '';
        if (res.status >= 500) return { status: 1, error: 'server_error', detail: 'The server returned an error (' + res.status + ').' };
        if (res.type === 'opaqueredirect' || (res.status >= 300 && res.status < 400) || ct.indexOf('json') < 0) return { status: 5, error: 'session_ended' };
        return res.json().catch(function () { return { status: 5, error: 'session_ended' }; });
    }, function () { return { status: 1, error: 'network', detail: 'Could not reach the server.' }; }).then(function (r) {
        if (r && r.status === 5) { $('ua-relogin').classList.add('ua-show'); }
        return r;
    });
}

// ---------------------------------------------------------------- tiles
function tile(n, label, sub, cls, tip) {
    return '<div class="ua-tile ' + (cls || '') + (tip ? ' ua-tip' : '') + '"' + (tip ? ' tabindex="0" data-tip="' + esc(tip) + '"' : '') + '><div class="ua-tile-n">' + n + '</div><div class="ua-tile-l">' + esc(label) + '</div>' +
        (sub ? '<div class="ua-tile-s">' + esc(sub) + '</div>' : '') + '</div>';
}
function renderTiles(s, v) {
    var c = s.calls, r5 = pct(s.errors_5xx, c), r4 = pct(s.errors_4xx, c);
    var h = tile(nf(c), 'Calls', data.from === data.to ? humanDay(data.from) + ' UTC' : humanDay(data.from) + ' to ' + humanDay(data.to), '', 'Every API call counted in this range.');
    h += tile(pctText(s.errors_4xx, c), '4xx', nf(s.errors_4xx) + ' calls', r4 > 30 ? 'ua-tile-warn' : '', 'Client errors: bad requests, not found, forbidden. Not counting 429.');
    h += tile(pctText(s.errors_5xx, c), '5xx', nf(s.errors_5xx) + ' calls', r5 > 2 ? 'ua-tile-bad' : '', 'Server errors. Anything above 2 percent in a day is flagged.');
    h += tile(nf(s.limited_429), '429 limited', pctText(s.limited_429, c) + ' of calls', s.limited_429 > 0 ? 'ua-tile-warn' : '', 'Calls refused for going over a rate limit or daily quota.');
    h += tile(ms(s.p50_ms) + (s.p50_ms == null ? '' : ' ms'), 'p50', 'median, estimated', '', 'Estimated from five timing buckets (under 100, 300, 1000, 3000 ms and slower), not measured per call.');
    h += tile(ms(s.p95_ms) + (s.p95_ms == null ? '' : ' ms'), 'p95', 'slowest 5%, estimated', s.p95_ms > 1000 ? 'ua-tile-warn' : '', 'Estimated from five timing buckets. Slowest call seen: ' + nf(s.ms_max) + ' ms.');
    $('ua-tiles').innerHTML = h;
}

// ---------------------------------------------------------------- charts
function renderChart(daily) {
    var max = 0;
    var wrap = $('ua-chart-wrap');
    var total = 0; daily.forEach(function (d) { total += d.calls; });
    if (!daily.length || total === 0) { wrap.innerHTML = '<div class="ua-empty">No calls in this range.</div>'; $('ua-chart-sub').textContent = ''; return; }
    daily.forEach(function (d) { if (d.calls > max) max = d.calls; });
    var h = '<div class="ua-chart" role="img" aria-label="Calls per day, ' + esc(humanDay(daily[0].day)) + ' to ' + esc(humanDay(daily[daily.length - 1].day)) + ', peak ' + nf(max) + ' calls">';
    daily.forEach(function (d, i) {
        var ok = Math.max(0, d.calls - d.errors_4xx - d.errors_5xx - d.limited_429);
        var side = i > daily.length / 2 ? ' ua-tip-r' : (i < 3 ? ' ua-tip-l' : '');
        var tip = humanDay(d.day) + ': ' + nf(d.calls) + ' calls, ' + nf(d.errors_4xx) + ' 4xx, ' + nf(d.errors_5xx) + ' 5xx, ' + nf(d.limited_429) + ' limited';
        h += '<div class="ua-col ua-tip' + side + '" tabindex="0" data-tip="' + esc(tip) + '" style="height:' + (max ? (d.calls / max * 100) : 0) + '%;align-self:flex-end">' +
            '<span class="ua-seg-5" style="height:' + pct(d.errors_5xx, d.calls) + '%"></span>' +
            '<span class="ua-seg-429" style="height:' + pct(d.limited_429, d.calls) + '%"></span>' +
            '<span class="ua-seg-4" style="height:' + pct(d.errors_4xx, d.calls) + '%"></span>' +
            '<span class="ua-seg-ok" style="height:' + pct(ok, d.calls) + '%"></span></div>';
    });
    h += '</div><div class="ua-axis"><span>' + esc(humanDay(daily[0].day)) + '</span><span>' + (daily.length > 2 ? esc(humanDay(daily[Math.floor(daily.length / 2)].day)) : '') + '</span><span>' + esc(humanDay(daily[daily.length - 1].day)) + '</span></div>';
    wrap.innerHTML = h;
    $('ua-chart-sub').textContent = 'peak ' + nf(max) + ' calls in a day';
}
function bar(label, n, total, tip) {
    return '<div class="ua-bar"><span>' + esc(label) + '</span><span class="ua-bar-track' + (tip ? ' ua-tip' : '') + '"' + (tip ? ' data-tip="' + esc(tip) + '"' : '') + '><span class="ua-bar-fill" style="width:' + pct(n, total) + '%"></span></span><span class="ua-bar-n">' + nf(n) + ' (' + pctText(n, total) + ')</span></div>';
}
function renderLatency(s) {
    var b = s.buckets, t = s.calls;
    if (!t) { $('ua-lat').innerHTML = '<div class="ua-empty">No calls in this range.</div>'; return; }
    $('ua-lat').innerHTML = bar('under 100', b.lt100, t) + bar('100 - 300', b.lt300, t) + bar('300 - 1000', b.lt1000, t) + bar('1 - 3 s', b.lt3000, t) + bar('3 s and up', b.ge3000, t);
}
function renderVersions(v) {
    if (!v[1]) { $('ua-ver-card').style.display = 'none'; return; }
    $('ua-ver-card').style.display = '';
    var t = v[1].calls + v[2].calls;
    $('ua-ver').innerHTML = t ? bar('v1', v[1].calls, t) + bar('v2', v[2].calls, t) : '<div class="ua-empty">No calls in this range.</div>';
}

// ---------------------------------------------------------------- tables
function usageCols(first) {
    return [first,
        { data: 'calls', className: 'ua-col-calls ua-num', render: function (d, t) { return t === 'display' ? nf(d) : d; } },
        { data: 'errors_4xx', className: 'ua-col-e4 ua-num', render: function (d, t, r) { return t === 'display' ? nf(d) + ' <span class="ua-sub">' + pctText(d, r.calls) + '</span>' : d; } },
        { data: 'errors_5xx', className: 'ua-col-e5 ua-num', render: function (d, t, r) { return t === 'display' ? nf(d) + ' <span class="ua-sub">' + pctText(d, r.calls) + '</span>' : d; } },
        { data: 'limited_429', className: 'ua-col-l429 ua-num', render: function (d, t) { return t === 'display' ? nf(d) : d; } },
        { data: 'p50_ms', className: 'ua-col-p50 ua-num', render: function (d, t) { return t === 'display' ? ms(d) : (d == null ? -1 : d); } },
        { data: 'p95_ms', className: 'ua-col-p95 ua-num', render: function (d, t) { return t === 'display' ? ms(d) : (d == null ? -1 : d); } },
        { data: 'avg_ms', className: 'ua-col-avg ua-num', render: function (d, t) { return t === 'display' ? nf(Math.round(d)) : d; } }];
}
function dt(id, cols, empty, order) {
    return jQuery('#' + id).DataTable({
        data: [], columns: cols, order: order || [[1, 'desc']], pageLength: 10, autoWidth: false, lengthMenu: [10, 25, 50, 100],
        language: { emptyTable: empty, zeroRecords: 'Nothing matches.' }
    });
}
function initTables() {
    tables.attn = dt('ua-attn', [
        { data: 'severity', className: 'ua-col-sev', render: function (d, t) { return t === 'display' ? '<span class="ua-pill ua-pill-' + esc(d) + '">' + esc(SEV[d] || d) + '</span>' : ({ high: 0, medium: 1, low: 2 }[d]); } },
        { data: 'rule', className: 'ua-col-rule', render: function (d, t) { return esc(RULES[d] || d); } },
        { data: null, className: 'ua-col-subject', render: function (d, t, r) { return t === 'display' ? subject(r) : (r.key_name || r.actor_persona || ''); } },
        { data: 'message', className: 'ua-col-detail', render: function (d, t) { return esc(d); } },
        { data: 'at', className: 'ua-col-when', render: function (d, t) { return t === 'display' ? (d && /^\d{4}-\d\d-\d\d \d\d:\d\d/.test(d) ? esc(human(d)) : '') : (d || ''); } }
    ], 'Nothing needs attention right now.', [[0, 'asc']]);
    tables.keys = dt('ua-keys', usageCols({ data: null, className: 'ua-col-key', render: function (d, t, r) {
        if (t !== 'display') return r.key_name || 'v1';
        if (r.api_key_id === 0) return '<span class="ua-tip" tabindex="0" data-tip="Calls recorded with no v2 key: every v1 call, and v2 calls that were refused before a key was identified.">v1 and keyless</span>';
        return '<button type="button" class="ua-link" data-key="' + r.api_key_id + '">' + esc(r.key_name) + '</button><div class="ua-prefix">' + esc(r.key_prefix) + '</div>';
    } }), 'No calls in this range.');
    tables.endpoints = dt('ua-endpoints', usageCols({ data: 'endpoint', className: 'ua-col-endpoint ua-mono', render: function (d) { return esc(d); } }), 'No calls in this range.');
    tables.clients = dt('ua-clients', usageCols({ data: 'client', className: 'ua-col-client', render: function (d) { return d ? esc(d) : '<span class="ua-sub">(none sent)</span>'; } }), 'No calls in this range.');
    $('ua-keys').addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('button[data-key]') : null;
        if (b) pickKey(parseInt(b.getAttribute('data-key'), 10));
    });
    $('ua-attn').addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('button[data-key]') : null;
        if (b) pickKey(parseInt(b.getAttribute('data-key'), 10));
    });
}
function subject(r) {
    var h = '';
    if (r.key_id > 0) h += '<button type="button" class="ua-link" data-key="' + r.key_id + '">' + esc(r.key_name) + '</button>';
    if (r.actor_id > 0) h += (h ? '<br>' : '') + '<a href="' + esc(CFG.player + r.actor_id) + '">' + esc(r.actor_persona || ('Player ' + r.actor_id)) + '</a>';
    return h || '<span class="ua-sub">Whole site</span>';
}
function fill(t, rows) { t.clear().rows.add(rows || []).draw(); t.columns.adjust(); }

// ---------------------------------------------------------------- views
function render(r) {
    data = r;
    $('ua-window').textContent = r.from === r.to ? humanDay(r.from) + ' (UTC)' : humanDay(r.from) + ' to ' + humanDay(r.to) + ' (UTC days)';
    renderTiles(r.summary);
    renderChart(r.daily);
    renderLatency(r.summary);
    renderVersions(r.versions);
    fill(tables.endpoints, r.by_endpoint);
    $('ua-ep-sub').textContent = r.by_endpoint.length >= (keyId ? 100 : 300) ? 'busiest ' + r.by_endpoint.length + ' shown' : '';
    var single = keyId > 0;
    $('ua-keys-card').style.display = single ? 'none' : '';
    $('ua-key-card').style.display = single ? '' : 'none';
    $('ua-clients-card').style.display = single ? '' : 'none';
    if (single) {
        var k = r.key;
        $('ua-key-h').textContent = k.name;
        $('ua-key-state').textContent = k.status + ' - ' + k.key_type;
        $('ua-key-kv').innerHTML = '<dt>Key</dt><dd class="ua-mono">' + esc(k.key_prefix) + '</dd>' +
            '<dt>Last seen</dt><dd>' + (k.last_used_at ? esc(human(k.last_used_at)) : 'Never') + '</dd>' +
            '<dt>Last client</dt><dd>' + (k.last_client ? esc(k.last_client) : '<span class="ua-sub">none sent</span>') + '</dd>';
        var q = r.quota, p = q.percent, cls = p >= 100 ? ' ua-full' : (p >= 90 ? ' ua-hot' : '');
        $('ua-quota').innerHTML = '<div class="ua-sub">Daily quota used today (UTC)</div><div class="ua-meter' + cls + '" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + Math.min(100, p) + '"><span style="width:' + Math.min(100, p) + '%"></span></div>' +
            '<div style="font-size:13px;color:var(--ork-text)">' + nf(q.calls_today) + ' of ' + nf(q.per_day) + ' calls (' + p + '%)</div>';
        fill(tables.clients, r.by_client);
    } else {
        fill(tables.keys, r.by_key);
        fillKeySelect(r.by_key);
    }
}
function fillKeySelect(rows) {
    var sel = $('ua-key-select');
    if (sel.options.length > 1) return;
    rows.forEach(function (r) { if (r.api_key_id > 0) { var o = document.createElement('option'); o.value = r.api_key_id; o.textContent = r.key_name + ' (' + r.key_prefix + ')'; sel.appendChild(o); } });
}
function ensureKeyOption(id, name) {
    var sel = $('ua-key-select');
    for (var i = 0; i < sel.options.length; i++) if (sel.options[i].value === String(id)) return;
    var o = document.createElement('option'); o.value = id; o.textContent = name; sel.appendChild(o);
}
function load() {
    clearFail();
    var req = keyId > 0 ? get('key/' + keyId, { days: days }) : get('overview', { days: days });
    return req.then(function (r) {
        if (r.status !== 0) { if (r.error !== 'session_ended') fail('Could not load usage: ' + (r.detail || r.error)); return; }
        if (keyId > 0) ensureKeyOption(keyId, r.key.name);
        $('ua-key-select').value = String(keyId);
        render(r);
    });
}
function loadAttention() {
    return get('attention', {}).then(function (r) {
        if (r.status !== 0) { if (r.error !== 'session_ended') fail('Could not load the needs-attention list: ' + (r.detail || r.error)); return; }
        fill(tables.attn, r.items);
        $('ua-attn-sub').textContent = r.items.length ? r.items.length + (r.items.length === 1 ? ' finding' : ' findings') : 'all clear';
    });
}
function pickKey(id) { keyId = id || 0; load(); window.scrollTo({ top: $('ua-tiles').offsetTop - 80, behavior: 'smooth' }); }

document.addEventListener('DOMContentLoaded', function () {
    initTables();
    $('ua-range').addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('button[data-days]') : null; if (!b) return;
        days = parseInt(b.getAttribute('data-days'), 10);
        Array.prototype.forEach.call($('ua-range').querySelectorAll('button'), function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        load();
    });
    $('ua-key-select').addEventListener('change', function () { keyId = parseInt(this.value, 10) || 0; load(); });
    $('ua-refresh').addEventListener('click', function () { load(); loadAttention(); });
    load(); loadAttention();
});
})();
</script>
