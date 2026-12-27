<?php
/**
 * API v2 key management (ORK admin only). Backend: Controller_AdminApi (F-22).
 * Key pages load no third-party script (spec U18): DataTables and Flatpickr come from the
 * pinned local copies through the shared partial, never from a CDN.
 */
$__ak_denied = !empty($KeysDenied);
$__ak_rp_css = HTTP_TEMPLATE . 'default/style/reports.css?v=' . (int)@filemtime(DIR_TEMPLATE . 'default/style/reports.css');
?>
<link rel="stylesheet" href="<?= $__ak_rp_css ?>">
<?php include __DIR__ . '/_key_page_vendor_assets.tpl'; ?>
<style>
/* API keys page. Colours come from --ork-* tokens; dark mode flips them, with explicit
   overrides below only where orkui.css global control rules would win. */
.ak-root { margin-top: 3px; }
.ak-root .rp-header-title { font-size: 20px; }
/* default.theme repaints dark-mode anchors #63b3ed (3.8:1 on the header); the ghost link keeps the header text colour. */
html[data-theme="dark"] #theme_container a.rp-btn-ghost { color: rgba(255,255,255,.92); }
.ak-toolbar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-bottom: 12px; }
.ak-toolbar label { font-size: 12px; color: var(--ork-text-secondary); font-weight: 600; }
.ak-toolbar select { margin-left: 4px; }
.ak-ctl, .ak-field input[type=text], .ak-field input[type=email], .ak-field input[type=number], .ak-field input[type=password],
.ak-field select, .ak-field textarea, .ak-toolbar select {
    background: var(--ork-input-bg); color: var(--ork-text); border: 1px solid var(--ork-input-border);
    border-radius: 6px; padding: 7px 9px; font-size: 13px; width: 100%; box-sizing: border-box; font-family: inherit;
}
.ak-toolbar select { width: auto; }
.ak-field textarea { min-height: 62px; resize: vertical; }
.ak-field input:disabled, .ak-field select:disabled, .ak-field textarea:disabled { opacity: .6; cursor: not-allowed; }
.ak-btn { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; border-radius: 6px; font-size: 13px; font-weight: 600;
    cursor: pointer; border: 1px solid var(--ork-input-border); background: var(--ork-bg-secondary); color: var(--ork-text); }
.ak-btn:hover { background: var(--ork-bg-tertiary); }
.ak-btn:disabled { opacity: .5; cursor: not-allowed; }
.ak-btn-primary { background: var(--ork-blue-primary); border-color: var(--ork-blue-primary); color: #fff; }
html[data-theme="dark"] .ak-btn-primary { color: #1a202c; }
.ak-btn-primary:hover { background: var(--ork-blue-primary); filter: brightness(1.1); }
.ak-btn-danger { background: var(--ork-red-danger); border-color: var(--ork-red-danger); color: #fff; }
.ak-btn-danger:hover { background: var(--ork-red-danger); filter: brightness(1.1); }

/* status pills */
.ak-pill { display: inline-block; padding: 2px 9px; border-radius: 10px; font-size: 11px; font-weight: 700; white-space: nowrap; }
.ak-pill-active    { background: var(--ork-badge-green-bg);  color: var(--ork-badge-green-text); }
.ak-pill-suspended { background: var(--ork-badge-orange-bg); color: var(--ork-badge-orange-text); }
.ak-pill-revoked   { background: var(--ork-badge-red-bg);    color: var(--ork-badge-red-text); }
.ak-pill-expired   { background: var(--ork-badge-gray-bg);   color: var(--ork-badge-gray-text); }
.ak-pill-pending   { background: var(--ork-badge-purple-bg); color: var(--ork-badge-purple-text); }
.ak-chip { display: inline-block; padding: 1px 7px; border-radius: 4px; font-size: 11px; background: var(--ork-badge-blue-bg); color: var(--ork-badge-blue-text); margin-right: 4px; }
.ak-chip-acts { background: var(--ork-badge-purple-bg); color: var(--ork-badge-purple-text); }
.ak-prefix { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 11px; color: var(--ork-text-secondary); }

/* grid */
.ak-table-area { padding-top: 22px; }
#ak-table { width: 100%; }
#ak-table th, #ak-table td { color: var(--ork-text); }
#ak-table td { vertical-align: middle; }
.ak-col-actions { text-align: right; white-space: nowrap; }
.ak-act { background: none; border: 1px solid transparent; border-radius: 5px; padding: 5px 7px; cursor: pointer; color: var(--ork-text-secondary); position: relative; }
.ak-act:hover { background: var(--ork-bg-tertiary); color: var(--ork-text); }
.ak-act-danger:hover { color: var(--ork-red-danger); }
/* data-tip: wraps, anchored to the button's right so Actions-column tips never leave the screen */
.ak-act[data-tip]:hover::after, .ak-act[data-tip]:focus-visible::after {
    content: attr(data-tip); position: absolute; right: 0; left: auto; bottom: 100%; margin-bottom: 4px; width: max-content; max-width: 220px;
    white-space: normal; text-align: left; line-height: 1.3; font-size: 11px; font-weight: 400; padding: 6px 8px; border-radius: 4px;
    background: var(--ork-bg-dark); color: var(--ork-text-light); box-shadow: 0 2px 6px rgba(0,0,0,.25); z-index: 5; pointer-events: none;
}
#ak-table_wrapper .dataTables_filter, #ak-table_wrapper .dataTables_length, #ak-table_wrapper .dataTables_info,
#ak-table_wrapper .dataTables_paginate { color: var(--ork-text-secondary); }
#ak-table_wrapper .dataTables_filter input, #ak-table_wrapper .dataTables_length select {
    background: var(--ork-input-bg); color: var(--ork-text); border: 1px solid var(--ork-input-border); border-radius: 6px; padding: 4px 8px; }
#ak-table_wrapper .dataTables_paginate .paginate_button { color: var(--ork-text-secondary) !important; }
#ak-table_wrapper .dataTables_paginate .paginate_button.disabled, #ak-table_wrapper .dataTables_paginate .paginate_button.disabled:hover { color: var(--ork-text-secondary) !important; opacity: .5; background: transparent !important; }
#ak-table_wrapper .dataTables_paginate .paginate_button.current { background: var(--ork-bg-tertiary) !important; border-color: var(--ork-border) !important; color: var(--ork-text) !important; }
table.dataTable.no-footer { border-bottom-color: var(--ork-border); }
table.dataTable thead th, table.dataTable thead td { border-bottom-color: var(--ork-border); color: var(--ork-text-secondary); }
table.dataTable tbody tr { background: transparent; }
table.dataTable.stripe tbody tr.odd, table.dataTable.display tbody tr.odd { background: transparent; }
table.dataTable.display tbody td, table.dataTable.stripe tbody td { border-top-color: var(--ork-divider); }
table.dataTable.display tbody tr > .sorting_1, table.dataTable.display tbody tr > .sorting_2, table.dataTable.display tbody tr > .sorting_3, table.dataTable.stripe tbody tr.odd > .sorting_1 { background-color: transparent; }
table.dataTable tbody tr > .sorting_1, table.dataTable tbody tr > .sorting_2, table.dataTable tbody tr > .sorting_3 { box-shadow: none !important; }
table.dataTable.hover tbody tr:hover, table.dataTable.display tbody tr:hover { background: var(--ork-bg-secondary); }
/* Phone width: the grid keeps Key (with its owner), Status and Actions; type, scopes, dates and counts
   are one tap away in the details dialog. Tap targets reach 36px; Actions may wrap. */
.ak-m-only { display: none; }
@media (max-width: 700px) {
    .ak-m-only { display: block; }
    #ak-table .ak-col-owner, #ak-table .ak-col-type, #ak-table .ak-col-scopes, #ak-table .ak-col-expires,
    #ak-table .ak-col-last, #ak-table .ak-col-calls { display: none; }
    .ak-col-actions { white-space: normal; min-width: 120px; }
    .ak-pill { white-space: normal; text-align: center; }
    .ak-act { min-width: 36px; min-height: 36px; }
    #ak-table_wrapper .dataTables_paginate .paginate_button { padding: 8px 12px; }
    .ak-btn, .ak-toolbar select { min-height: 36px; }
}
.ak-empty { text-align: center; color: var(--ork-text-secondary); padding: 24px; }

/* banners */
.ak-banner { display: none; border-radius: 6px; padding: 10px 14px; margin-bottom: 12px; font-size: 13px; border: 1px solid; }
.ak-banner.ak-show { display: block; }
.ak-banner-info { background: var(--ork-alert-info-bg); border-color: var(--ork-alert-info-border); color: var(--ork-alert-info-text); }
.ak-banner-warn { background: var(--ork-alert-warning-bg); border-color: var(--ork-alert-warning-border); color: var(--ork-alert-warning-text); }
.ak-banner-danger { background: var(--ork-alert-danger-bg); border-color: var(--ork-alert-danger-border); color: var(--ork-alert-danger-text); }
.ak-banner a { color: inherit; font-weight: 700; text-decoration: underline; }

/* modals */
.ak-overlay { display: none; position: fixed; inset: 0; background: var(--ork-overlay); z-index: var(--z-modal, 10100); align-items: flex-start; justify-content: center; padding: 24px 12px; overflow-y: auto; }
#ak-stepup-overlay { z-index: var(--z-modal-top, 10200); }  /* opens over the key form */
.ak-overlay.ak-open { display: flex; }
.ak-overlay[hidden] { display: none; }
.ak-modal { background: var(--ork-card-bg); color: var(--ork-text); border: 1px solid var(--ork-border); border-radius: 10px; width: 100%; max-width: 720px; box-shadow: var(--ork-shadow-dropdown); margin: auto; }
.ak-modal-sm { max-width: 460px; }
.ak-modal-hd { display: flex; align-items: center; justify-content: space-between; padding: 14px 18px; border-bottom: 1px solid var(--ork-divider); }
.ak-modal-title { font-size: 16px; font-weight: 700; color: var(--ork-text); margin: 0; background: transparent; border: none; padding: 0; text-shadow: none; border-radius: 0; }
.ak-x { background: none; border: none; font-size: 22px; line-height: 1; cursor: pointer; color: var(--ork-text-secondary); }
.ak-modal-bd { padding: 16px 18px; max-height: calc(100vh - 170px); overflow-y: auto; }
.ak-modal-ft { display: flex; justify-content: flex-end; gap: 8px; padding: 12px 18px; border-top: 1px solid var(--ork-divider); }
.ak-field { margin-bottom: 12px; position: relative; }
.ak-field > label, .ak-lbl { display: block; font-size: 12px; font-weight: 700; color: var(--ork-text-secondary); margin-bottom: 4px; }
.ak-hint { font-size: 11px; color: var(--ork-text-secondary); margin-top: 3px; }
.ak-modal p { text-align: left; }
.ak-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
@media (max-width: 600px) { .ak-row { grid-template-columns: 1fr; } }
.ak-err { color: var(--ork-red-danger); font-size: 12px; margin-top: 4px; min-height: 0; }
html[data-theme="dark"] .ak-err { color: #fc8181; }
.ak-scopes { border: 1px solid var(--ork-border); border-radius: 6px; padding: 8px 10px; }
.ak-tree-root { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 2px 0 8px; border-bottom: 1px solid var(--ork-border); margin-bottom: 6px; }
.ak-tree-root label, .ak-group-head label { display: inline-flex; align-items: center; gap: 6px; cursor: pointer; font-size: 12px; font-weight: 700; color: var(--ork-text); }
.ak-tree-tools button { background: none; border: 0; padding: 2px 4px; font-size: 12px; color: var(--ork-link, var(--ork-text-secondary)); cursor: pointer; text-decoration: underline; }
.ak-scope-group { margin-bottom: 2px; }
.ak-scope-group.ak-hidden { display: none; }
.ak-group-head { display: flex; align-items: center; gap: 4px; }
.ak-group-toggle { background: none; border: 0; width: 22px; height: 22px; padding: 0; cursor: pointer; color: var(--ork-text-secondary); }
.ak-group-toggle i { transition: transform .15s; font-size: 11px; }
.ak-scope-group.ak-open .ak-group-toggle i { transform: rotate(90deg); }
.ak-group-head .ak-group-name { text-transform: uppercase; letter-spacing: .04em; font-size: 11px; color: var(--ork-text-secondary); }
.ak-group-count { font-size: 11px; font-weight: 400; color: var(--ork-text-secondary); }
.ak-group-body { display: none; padding: 0 0 4px 30px; }
.ak-scope-group.ak-open .ak-group-body { display: block; }
.ak-scope { display: inline-flex; align-items: center; gap: 5px; margin: 2px 12px 2px 0; font-size: 12px; color: var(--ork-text); }
.ak-scope.ak-hidden { display: none; }
.ak-acts-box { border: 1px solid var(--ork-alert-warning-border); background: var(--ork-alert-warning-bg); color: var(--ork-alert-warning-text); border-radius: 6px; padding: 8px 10px; font-size: 12px; margin-top: 8px; display: none; line-height: 1.45; }
.ak-acts-box.ak-show { display: block; }
.ak-check { display: flex; align-items: center; gap: 7px; font-size: 13px; color: var(--ork-text); }
.ak-ac-results { position: fixed; z-index: var(--z-modal-top, 10200); background: var(--ork-card-bg); border: 1px solid var(--ork-input-border); border-radius: 6px; box-shadow: var(--ork-shadow-dropdown); max-height: 220px; overflow-y: auto; display: none; }
.ak-ac-results.kn-ac-open { display: block; }
.ak-ac-item { padding: 7px 10px; font-size: 13px; cursor: pointer; color: var(--ork-text); }
.ak-ac-item:hover, .ak-ac-item.kn-ac-focused { background: var(--ork-bg-tertiary); }
.ak-ac-none { padding: 7px 10px; font-size: 12px; color: var(--ork-text-secondary); }
.ak-owner-chosen { font-size: 12px; margin-top: 4px; color: var(--ork-text); }
.ak-secret { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 13px; word-break: break-all; user-select: all;
    background: var(--ork-bg-inset); color: var(--ork-text); border: 1px dashed var(--ork-border-dark); border-radius: 6px; padding: 12px; margin: 10px 0; }
.ak-detail h4 { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--ork-text-secondary); background: transparent; border: none; text-shadow: none; padding: 0; margin: 14px 0 6px; }
.ak-detail table { width: 100%; border-collapse: collapse; font-size: 12px; }
.ak-detail td, .ak-detail th { padding: 4px 6px; border-bottom: 1px solid var(--ork-divider); text-align: left; color: var(--ork-text); }
.ak-detail th { color: var(--ork-text-secondary); }
.ak-kv { display: grid; grid-template-columns: 150px 1fr; gap: 3px 10px; font-size: 13px; }
.ak-kv dt { color: var(--ork-text-secondary); } .ak-kv dd { margin: 0; color: var(--ork-text); word-break: break-word; }
.ak-overlay.ak-reveal:not([hidden]) { display: flex; z-index: var(--z-modal-top, 10200); }
.ak-copy-msg { font-size: 12px; color: var(--ork-text-secondary); margin-left: 8px; }
.flatpickr-calendar { z-index: var(--z-modal-top, 10200) !important; }
html[data-theme="dark"] .flatpickr-calendar { background: var(--ork-card-bg); color: var(--ork-text); border-color: var(--ork-border); box-shadow: var(--ork-shadow-dropdown); }
html[data-theme="dark"] .flatpickr-day, html[data-theme="dark"] .flatpickr-month, html[data-theme="dark"] .flatpickr-current-month input.cur-year,
html[data-theme="dark"] .flatpickr-weekday, html[data-theme="dark"] span.flatpickr-weekday, html[data-theme="dark"] .flatpickr-time input,
html[data-theme="dark"] .flatpickr-time .flatpickr-am-pm, html[data-theme="dark"] .flatpickr-current-month .flatpickr-monthDropdown-months { color: var(--ork-text); background: transparent; }
html[data-theme="dark"] .flatpickr-day.selected { background: var(--ork-blue-primary); color: #1a202c; border-color: var(--ork-blue-primary); }
html[data-theme="dark"] .flatpickr-day.flatpickr-disabled { color: var(--ork-text-lighter); }
html[data-theme="dark"] .flatpickr-months .flatpickr-prev-month svg, html[data-theme="dark"] .flatpickr-months .flatpickr-next-month svg { fill: var(--ork-text); }
html[data-theme="dark"] .flatpickr-calendar.arrowTop:before, html[data-theme="dark"] .flatpickr-calendar.arrowTop:after { border-bottom-color: var(--ork-card-bg); }
.flatpickr-input.flatpickr-mobile, input.ak-fp.input { width: 100%; }
</style>

<div class="rp-root ak-root">
    <div class="rp-header">
        <div class="rp-header-left">
            <div class="rp-header-icon-title">
                <i class="fas fa-key rp-header-icon"></i>
                <h1 class="rp-header-title">API Keys</h1>
            </div>
            <div class="rp-header-scope"><a class="rp-scope-chip" href="<?= UIR ?>Admin"><i class="fas fa-shield-alt"></i> ORK Administration</a></div>
        </div>
        <div class="rp-header-actions">
<?php if (!$__ak_denied): ?>
            <a class="rp-btn-ghost" id="ak-usage-link" href="<?= UIR ?>AdminApi/usage"><i class="fas fa-chart-line"></i> Usage</a>
            <button type="button" class="rp-btn-ghost" id="ak-new"><i class="fas fa-plus"></i> Issue key</button>
<?php endif; ?>
        </div>
    </div>
    <div class="rp-context"><i class="fas fa-info-circle rp-context-icon"></i>
        <span>Keys identify the apps that call the ORK API v2. A secret key is shown once, when it is issued or rotated. An &ldquo;acts as its owner&rdquo; key is requested here and only its owner can confirm it with their password.</span>
    </div>

<?php if ($__ak_denied): ?>
    <div class="ak-banner ak-banner-danger ak-show" style="margin-top:14px"><?= htmlspecialchars((string)($Error ?? 'Not authorized.')) ?></div>
</div>
<?php return; endif; ?>

    <div class="rp-body" style="margin-top:14px">
        <div class="rp-table-area ak-table-area">
            <div class="ak-banner ak-banner-info" id="ak-notice" role="status"></div>
            <div class="ak-banner ak-banner-warn" id="ak-relogin" role="alert">Your session has ended. <a href="<?= UIR ?>Login/login">Log in again</a>, then reload this page.</div>
            <div class="ak-toolbar">
                <label>Status
                    <select id="ak-f-status">
                        <option value="">All</option><option value="active">Active</option><option value="pending">Pending owner confirmation</option>
                        <option value="suspended">Suspended</option><option value="expired">Expired</option><option value="revoked">Revoked</option>
                    </select>
                </label>
                <label>Type
                    <select id="ak-f-type"><option value="">All</option><option value="secret">Secret</option><option value="publishable">Publishable</option></select>
                </label>
            </div>
            <table id="ak-table" class="display">
                <thead><tr>
                    <th>Key</th><th>Owner</th><th>Type</th><th>Scopes</th><th>Status</th><th>Expires</th><th>Last used</th><th>Calls today</th><th class="ak-col-actions">Actions</th>
                </tr></thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>

<!-- Issue / edit -->
<div class="ak-overlay" id="ak-form-overlay" aria-hidden="true">
  <div class="ak-modal" role="dialog" aria-modal="true" aria-labelledby="ak-form-title">
    <div class="ak-modal-hd"><h2 class="ak-modal-title" id="ak-form-title">Issue key</h2><button type="button" class="ak-x" data-ak-close="ak-form-overlay" aria-label="Close">&times;</button></div>
    <div class="ak-modal-bd">
      <div id="ak-form-sent" class="ak-banner ak-banner-info"></div>
      <div id="ak-form-body">
        <div class="ak-field" id="ak-owner-wrap">
            <label for="ak-owner-q">Owner</label>
            <input type="text" id="ak-owner-q" autocomplete="off" placeholder="Search players by persona (all kingdoms)">
            <input type="hidden" id="ak-owner-id">
            <div class="ak-owner-chosen" id="ak-owner-chosen"></div>
            <div class="ak-ac-results" id="ak-owner-results" role="listbox"></div>
            <div class="ak-err" data-ak-err="owner_mundane_id"></div>
        </div>
        <div class="ak-field"><label for="ak-name">Name</label><input type="text" id="ak-name" maxlength="100"><div class="ak-err" data-ak-err="name"></div></div>
        <div class="ak-field"><label for="ak-desc">Description</label><input type="text" id="ak-desc" maxlength="500"><div class="ak-err" data-ak-err="description"></div></div>
        <div class="ak-row">
            <div class="ak-field"><label for="ak-email">Contact email</label><input type="email" id="ak-email" maxlength="165"><div class="ak-err" data-ak-err="contact_email"></div></div>
            <div class="ak-field"><label for="ak-expires">Expires</label><input type="text" id="ak-expires" class="ak-fp" placeholder="Never"><button type="button" class="ak-btn" id="ak-expires-clear" style="margin-top:6px">No expiry</button><div class="ak-hint" id="ak-expires-hint"></div><div class="ak-err" data-ak-err="expires_at"></div></div>
        </div>
        <div class="ak-row">
            <div class="ak-field"><label for="ak-type">Key type</label>
                <select id="ak-type"><option value="secret">Secret (server side)</option><option value="publishable">Publishable (browser)</option></select><div class="ak-err" data-ak-err="key_type"></div></div>
            <div class="ak-field"><label for="ak-env">Environment</label>
                <select id="ak-env"><option value="live">Live</option><option value="test">Test</option></select><div class="ak-err" data-ak-err="environment"></div></div>
        </div>
        <div class="ak-field" id="ak-acts-wrap">
            <label class="ak-check"><input type="checkbox" id="ak-acts"> This key acts as its owner</label>
            <div class="ak-acts-box" id="ak-acts-box">An acting key makes calls as its owner. It is always a secret key, needs at least one allowed IP range and an expiry within 365 days, and cannot hold admin:write. Nothing is issued to you: the owner is asked to confirm it with their password, and the owner will be the only one to see the key.</div>
            <div class="ak-err" data-ak-err="acts_as_owner"></div>
        </div>
        <div class="ak-field"><span class="ak-lbl">Scopes</span><div class="ak-scopes" id="ak-scopes"></div><div class="ak-hint" id="ak-scopes-hint"></div><div class="ak-err" data-ak-err="scopes"></div></div>
        <div class="ak-row">
            <div class="ak-field"><label for="ak-origins">Allowed origins</label><textarea id="ak-origins" placeholder="https://example.org"></textarea><div class="ak-hint">One per line. Empty allows any origin.</div><div class="ak-err" data-ak-err="allowed_origins"></div></div>
            <div class="ak-field"><label for="ak-ips" id="ak-ips-label">Allowed IP ranges</label><textarea id="ak-ips" placeholder="203.0.113.0/24"></textarea><div class="ak-hint" id="ak-ips-hint">One address or CIDR range per line. Empty allows any address.</div><div class="ak-err" data-ak-err="allowed_ips"></div></div>
        </div>
        <div class="ak-row">
            <div class="ak-field"><label for="ak-rate">Requests per minute</label><input type="number" id="ak-rate" min="0" value="0"><div class="ak-hint">0 uses the tier default.</div><div class="ak-err" data-ak-err="rate_per_minute"></div></div>
            <div class="ak-field"><label for="ak-quota">Requests per day</label><input type="number" id="ak-quota" min="0" value="0"><div class="ak-hint">0 means no daily quota.</div><div class="ak-err" data-ak-err="quota_per_day"></div></div>
        </div>
        <div class="ak-err" id="ak-form-err"></div>
      </div>
    </div>
    <div class="ak-modal-ft"><button type="button" class="ak-btn" data-ak-close="ak-form-overlay" id="ak-form-cancel">Cancel</button><button type="button" class="ak-btn ak-btn-primary" id="ak-form-save">Issue key</button></div>
  </div>
</div>

<!-- Details: audit and usage -->
<div class="ak-overlay" id="ak-detail-overlay" aria-hidden="true">
  <div class="ak-modal" role="dialog" aria-modal="true" aria-labelledby="ak-detail-title">
    <div class="ak-modal-hd"><h2 class="ak-modal-title" id="ak-detail-title">Key details</h2><button type="button" class="ak-x" data-ak-close="ak-detail-overlay" aria-label="Close">&times;</button></div>
    <div class="ak-modal-bd ak-detail" id="ak-detail-body"></div>
    <div class="ak-modal-ft"><button type="button" class="ak-btn" data-ak-close="ak-detail-overlay">Close</button></div>
  </div>
</div>

<!-- Once-only key reveal: cannot be closed until the key is confirmed stored -->
<div class="ak-overlay ak-reveal" id="ak-reveal-overlay" hidden>
  <div class="ak-modal ak-modal-sm" role="alertdialog" aria-modal="true" aria-labelledby="ak-reveal-title" aria-describedby="ak-reveal-msg">
    <div class="ak-modal-hd"><h2 class="ak-modal-title" id="ak-reveal-title">Your new API key</h2></div>
    <div class="ak-modal-bd">
      <div class="ak-banner ak-banner-warn ak-show" id="ak-reveal-msg">This is the only time the key is shown. ORK keeps only a hash, so a lost key cannot be recovered, only rotated.</div>
      <div class="ak-secret" id="ak-reveal-key"></div>
      <div><button type="button" class="ak-btn" id="ak-reveal-copy"><i class="fas fa-copy"></i> Copy key</button><span class="ak-copy-msg" id="ak-copy-msg" role="status"></span></div>
      <label class="ak-check" style="margin-top:14px"><input type="checkbox" id="ak-reveal-stored"> I have stored this key</label>
    </div>
    <div class="ak-modal-ft"><button type="button" class="ak-btn ak-btn-primary" id="ak-reveal-close" disabled>Close</button></div>
  </div>
</div>

<!-- Password step-up -->
<div class="ak-overlay" id="ak-stepup-overlay" aria-hidden="true">
  <div class="ak-modal ak-modal-sm" role="dialog" aria-modal="true" aria-labelledby="ak-stepup-title">
    <div class="ak-modal-hd"><h2 class="ak-modal-title" id="ak-stepup-title">Confirm your password</h2></div>
    <div class="ak-modal-bd">
      <p class="ak-hint" style="font-size:13px;margin:0 0 10px">Issuing, rotating and widening keys needs your password again. It stays valid for 10 minutes.</p>
      <div class="ak-field"><label for="ak-stepup-pw">Password</label><input type="password" id="ak-stepup-pw" autocomplete="current-password"><div class="ak-err" id="ak-stepup-err"></div></div>
    </div>
    <div class="ak-modal-ft"><button type="button" class="ak-btn" id="ak-stepup-cancel">Cancel</button><button type="button" class="ak-btn ak-btn-primary" id="ak-stepup-ok">Confirm</button></div>
  </div>
</div>

<!-- Suspend / revoke / rotate confirmation -->
<div class="ak-overlay" id="ak-action-overlay" aria-hidden="true">
  <div class="ak-modal ak-modal-sm" role="alertdialog" aria-modal="true" aria-labelledby="ak-action-title" aria-describedby="ak-action-msg">
    <div class="ak-modal-hd"><h2 class="ak-modal-title" id="ak-action-title"></h2></div>
    <div class="ak-modal-bd">
      <p id="ak-action-msg" style="font-size:13px;margin:0 0 12px;color:var(--ork-text)"></p>
      <div class="ak-field" id="ak-action-reason-wrap"><label for="ak-action-reason" id="ak-action-reason-lbl">Reason</label><textarea id="ak-action-reason" maxlength="255"></textarea></div>
      <div class="ak-field" id="ak-action-grace-wrap"><label for="ak-action-grace">Grace period for the old key (days, 0 to 30)</label><input type="number" id="ak-action-grace" min="0" max="30" value="7"><div class="ak-hint">The old key keeps working for this long after the new one exists.</div></div>
      <div class="ak-err" id="ak-action-err"></div>
    </div>
    <div class="ak-modal-ft"><button type="button" class="ak-btn" data-ak-close="ak-action-overlay">Cancel</button><button type="button" class="ak-btn ak-btn-danger" id="ak-action-ok">Confirm</button></div>
  </div>
</div>

<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/admin-api-keys-reveal.js?v=<?= (int)@filemtime(DIR_TEMPLATE . 'revised-frontend/script/admin-api-keys-reveal.js') ?>"></script>

<script>
window.AdminApiKeys = <?= json_encode([
    'ajax' => (string)($KeyPageAjax ?? ''),
    'csrf' => (string)($KeyPageCsrf ?? ''),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script>
(function () {
'use strict';
var CFG = window.AdminApiKeys;
var $ = function (id) { return document.getElementById(id); };
var esc = function (x) { return String(x == null ? '' : x).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); };

var SCOPE_GROUPS = [
    ['Account and players', ['account', 'players:read', 'players:write', 'players:sensitive']],
    ['Attendance and awards', ['attendance:read', 'attendance:write', 'awards:write', 'recommendations:read', 'recommendations:write']],
    ['Courts and organisation', ['courts:read', 'courts:write', 'org:write']],
    ['Events', ['events:write', 'rsvps:write', 'media:write']],
    ['Reports', ['reports:read', 'explorers:run']],
    ['Surveys and qualification tests', ['surveys:read', 'surveys:write', 'surveys:respond', 'qualtests:manage', 'qualtests:take']],
    ['Credits and dues', ['credits:read', 'credits:write', 'dues:write']],
    ['Administration and integration', ['admin:read', 'admin:write', 'idp:integration']]
];
var PUBLISHABLE_FORBIDDEN = ['admin:read', 'admin:write', 'idp:integration'];
var ACTS_FORBIDDEN = ['admin:write'];
var ACTING_MAX_DAYS = 365;

var keys = [];        // list rows (no key material)
var table = null;
var editing = null;   // record being edited, or null when issuing
var fp = null;        // Flatpickr instance of the expiry field

// ---------------------------------------------------------------- transport
function utc(s) { return s ? new Date(String(s).replace(' ', 'T') + 'Z') : null; }
function human(s) {
    var d = utc(s); if (!d || isNaN(d)) return '';
    return d.toLocaleString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}
function sessionEnded() { $('ak-relogin').classList.add('ak-show'); window.scrollTo(0, 0); }

/** Resolves to the decoded envelope, or {status:5,error:'session_ended'} for a redirect or non-JSON answer. */
function send(action, method, body) {
    var opts = { method: method, credentials: 'same-origin', redirect: 'manual', headers: { 'Accept': 'application/json' } };
    var url = CFG.ajax + action;
    if (method === 'POST') {
        opts.headers['Content-Type'] = 'application/json';
        opts.headers['X-CSRF-Token'] = CFG.csrf;
        opts.body = JSON.stringify(body || {});
    } else if (body) {
        Object.keys(body).forEach(function (k) { url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(body[k]); });
    }
    return fetch(url, opts).then(function (res) {
        var ct = res.headers.get('Content-Type') || '';
        if (res.status >= 500) return { status: 1, error: 'server_error', detail: 'The server returned an error (' + res.status + '). Try again.' };
        if (res.type === 'opaqueredirect' || (res.status >= 300 && res.status < 400) || ct.indexOf('json') < 0) return { status: 5, error: 'session_ended' };
        return res.json().catch(function () { return { status: 5, error: 'session_ended' }; });
    }, function () { return { status: 1, error: 'network', detail: 'Could not reach the server.' }; })
    .then(function (r) {
        if (r && r.status === 5 && (r.error === 'session_ended' || r.error === 'Not logged in.')) { sessionEnded(); r.error = 'session_ended'; }
        return r;
    });
}

// ---------------------------------------------------------------- password step-up
var stepResolve = null;
function askStepUp() {
    return new Promise(function (resolve) {
        stepResolve = resolve;
        $('ak-stepup-pw').value = ''; $('ak-stepup-err').textContent = '';
        openModal('ak-stepup-overlay', $('ak-stepup-pw'));
    });
}
function stepDone(ok) {
    $('ak-stepup-pw').value = '';
    closeModal('ak-stepup-overlay');
    var r = stepResolve; stepResolve = null; if (r) r(ok);
}
function stepSubmit() {
    var pw = $('ak-stepup-pw').value; if (!pw) return;
    $('ak-stepup-ok').disabled = true;
    send('stepup', 'POST', { password: pw }).then(function (r) {
        $('ak-stepup-ok').disabled = false;
        if (r.status === 0) return stepDone(true);
        $('ak-stepup-pw').value = '';
        if (r.error === 'session_ended') return stepDone(false);
        $('ak-stepup-err').textContent = r.detail || 'That password is not right.';
    });
}
/** send() plus: a step_up_required answer asks for the password, then repeats the call once. */
function callWithStepUp(action, method, body) {
    return send(action, method, body).then(function (r) {
        if (!(r.status === 5 && r.error === 'step_up_required')) return r;
        return askStepUp().then(function (ok) {
            return ok ? send(action, method, body) : { status: 1, error: 'step_up_cancelled', detail: 'Password confirmation was cancelled.' };
        });
    });
}
var api = { call: callWithStepUp };

// ---------------------------------------------------------------- once-only key reveal
var reveal = null, revealTrap = null;
function copyFromNode(text) {
    if (navigator.clipboard && navigator.clipboard.writeText) return navigator.clipboard.writeText(text).then(function () { return true; }, function () { return false; });
    var n = $('ak-reveal-key'), sel = window.getSelection(), rg = document.createRange();
    rg.selectNodeContents(n); sel.removeAllRanges(); sel.addRange(rg);
    var ok = false; try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    sel.removeAllRanges();
    return ok;
}
function initReveal() {
    reveal = ApiKeyReveal.create(
        { key: $('ak-reveal-key'), stored: $('ak-reveal-stored'), close: $('ak-reveal-close'), copy: $('ak-reveal-copy'), dialog: $('ak-reveal-overlay') },
        { copy: copyFromNode, onClosed: function () { $('ak-copy-msg').textContent = ''; if (revealTrap) { revealTrap(); revealTrap = null; } load(); } }
    );
    $('ak-reveal-copy').addEventListener('click', function () {
        reveal.copy().then(function (ok) { $('ak-copy-msg').textContent = ok ? 'Copied.' : 'Copy failed: select the key and copy it by hand.'; });
    });
    $('ak-reveal-stored').addEventListener('change', reveal.storedChanged);
    $('ak-reveal-close').addEventListener('click', function () { reveal.close(); });
}
/** Takes the response, moves the key into the reveal module and removes it from the object. */
function showKey(r) {
    var k = r.key; delete r.key;
    reveal.open(k); k = null;
    if (revealTrap) revealTrap();
    revealTrap = orkDialogTrap($('ak-reveal-overlay'), { onEscape: function () {}, initialFocus: $('ak-reveal-copy') });   // Escape never closes the reveal
}

// ---------------------------------------------------------------- suspend / revoke / rotate / resume
var pendingAction = null;
function askAction(act, k) {
    pendingAction = { act: act, id: k.api_key_id, name: k.name };
    var pend = k.state === 'pending';
    var t = { suspend: 'Suspend key', revoke: pend ? 'Cancel request' : 'Revoke key', rotate: 'Rotate key' }[act];
    $('ak-action-title').textContent = t + ': ' + k.name;
    $('ak-action-msg').textContent = {
        suspend: 'A suspended key is refused on every call until you resume it.',
        revoke: pend ? 'The owner will no longer be asked to confirm this key. The request cannot be reopened.' : 'Revoking is permanent: the key stops working now and cannot be restored. Apps using it will fail.',
        rotate: k.acts_as_owner ? 'A new key is requested and the owner must confirm it with their password. You will not see the new key.' : 'A new key is issued and shown to you once. The old key keeps working for the grace period.'
    }[act];
    $('ak-action-reason-wrap').style.display = act === 'rotate' ? 'none' : '';
    $('ak-action-reason-lbl').textContent = act === 'revoke' ? 'Reason (required)' : 'Reason (optional)';
    $('ak-action-grace-wrap').style.display = act === 'rotate' ? '' : 'none';
    $('ak-action-reason').value = ''; $('ak-action-err').textContent = '';
    $('ak-action-ok').textContent = pend && act === 'revoke' ? 'Cancel request' : t.split(' ')[0];
    $('ak-action-ok').className = 'ak-btn ' + (act === 'revoke' ? 'ak-btn-danger' : 'ak-btn-primary');
    openModal('ak-action-overlay', act === 'rotate' ? $('ak-action-grace') : $('ak-action-reason'));
}
function runAction() {
    var a = pendingAction; if (!a) return;
    var body = {};
    if (a.act === 'rotate') body.grace_days = parseInt($('ak-action-grace').value, 10);
    else {
        body.reason = $('ak-action-reason').value.trim();
        if (a.act === 'revoke' && !body.reason) { $('ak-action-err').textContent = 'A reason is required to revoke a key.'; return; }
    }
    $('ak-action-ok').disabled = true;
    api.call(a.act + '/' + a.id, 'POST', body).then(function (r) {
        $('ak-action-ok').disabled = false;
        if (r.status !== 0) { if (r.error !== 'session_ended') $('ak-action-err').textContent = r.detail || r.error; return; }
        closeModal('ak-action-overlay'); pendingAction = null;
        if (r.key) { showKey(r); return; }
        notice(a.act === 'rotate' ? 'Rotation requested: the owner has to confirm the new key.' : (a.act === 'revoke' ? 'Key revoked.' : 'Key suspended.'));
        load();
    });
}
function resumeKey(k) {
    // orkConfirm(opts) -> Promise<boolean> is the orkui.js form; this page does not load revised.js.
    orkConfirm({ title: 'Resume key', body: 'Resume ' + k.name + '? It will accept calls again straight away.', confirmLabel: 'Resume', danger: false }).then(function (ok) {
        if (!ok) return;
        api.call('resume/' + k.api_key_id, 'POST', {}).then(function (r) {
            if (r.status !== 0) { if (r.error !== 'session_ended') notice('Could not resume: ' + (r.detail || r.error)); return; }
            notice('Key resumed.'); load();
        });
    });
}


function notice(msg) {
    var n = $('ak-notice'); n.textContent = msg; n.classList.add('ak-show');
}

// ---------------------------------------------------------------- grid
function ownerLabel(k) { return esc(k.owner_persona || ('#' + k.owner_mundane_id)); }
var STATE_LABEL = { active: 'Active', suspended: 'Suspended', revoked: 'Revoked', expired: 'Expired', pending: 'Pending owner confirmation' };
function pill(state) { return '<span class="ak-pill ak-pill-' + esc(state) + '">' + esc(STATE_LABEL[state] || state) + '</span>'; }
function actBtn(act, id, icon, tip, cls) {
    return '<button type="button" class="ak-act ' + (cls || '') + '" data-act="' + act + '" data-id="' + id + '" data-tip="' + esc(tip) + '" aria-label="' + esc(tip) + '"><i class="fas fa-' + icon + '"></i></button>';
}
function actionsFor(k) {
    var id = k.api_key_id, s = k.state, h = actBtn('detail', id, 'chart-line', 'Usage and history');
    if (s === 'active' || s === 'suspended' || s === 'expired') {
        if (s !== 'expired') h += actBtn('edit', id, 'pen', k.acts_as_owner ? 'Edit (narrowing only)' : 'Edit');
        if (s !== 'suspended') h += actBtn('rotate', id, 'sync-alt', 'Rotate the key');
        h += s === 'suspended' ? actBtn('resume', id, 'play', 'Resume the key') : (s === 'active' ? actBtn('suspend', id, 'pause', 'Suspend the key') : '');
    }
    if (s !== 'revoked') h += actBtn('revoke', id, 'ban', s === 'pending' ? 'Cancel this request' : 'Revoke the key', 'ak-act-danger');
    return h;
}
function initTable() {
    table = jQuery('#ak-table').DataTable({
        data: [],
        order: [[0, 'asc']],
        pageLength: 25,
        autoWidth: false,
        language: { emptyTable: 'No keys yet.', zeroRecords: 'No keys match.' },
        columns: [
            { data: null, className: 'ak-col-key', render: function (d, t, k) {
                if (t !== 'display') return k.name + ' ' + k.key_prefix;
                return '<div><strong>' + esc(k.name) + '</strong></div><div class="ak-prefix">' + esc(k.key_prefix) + '</div><div class="ak-prefix ak-m-only">' + ownerLabel(k) + '</div>';
            } },
            { data: null, className: 'ak-col-owner', render: function (d, t, k) { return t === 'display' ? ownerLabel(k) : (k.owner_persona || ''); } },
            { data: null, className: 'ak-col-type', render: function (d, t, k) {
                if (t !== 'display') return k.key_type + k.environment;
                return '<span class="ak-chip">' + esc(k.key_type) + '</span><span class="ak-chip">' + esc(k.environment) + '</span>' + (k.acts_as_owner ? '<span class="ak-chip ak-chip-acts">acts as owner</span>' : '');
            } },
            { data: null, className: 'ak-col-scopes', render: function (d, t, k) { return t === 'display' ? esc(k.scopes.length) : k.scopes.length; } },
            { data: null, className: 'ak-col-status', render: function (d, t, k) { return t === 'display' ? pill(k.state) : k.state; } },
            { data: null, className: 'ak-col-expires', render: function (d, t, k) { return t === 'display' ? (k.expires_at ? esc(human(k.expires_at)) : 'Never') : (k.expires_at || '9999'); } },
            { data: null, className: 'ak-col-last', render: function (d, t, k) { return t === 'display' ? (k.last_used_at ? esc(human(k.last_used_at)) : 'Never') : (k.last_used_at || ''); } },
            { data: null, className: 'ak-col-calls', render: function (d, t, k) { return k.calls_today; } },
            { data: null, className: 'ak-col-actions', render: function (d, t, k) { return t === 'display' ? actionsFor(k) : ''; } }
        ],
        columnDefs: [{ targets: ['ak-col-actions'], orderable: false, searchable: false }]
    });
    jQuery.fn.dataTable.ext.search.push(function (settings, row, idx) {
        if (settings.nTable.id !== 'ak-table') return true;
        var k = keys[idx]; if (!k) return true;
        var fs = $('ak-f-status').value, ft = $('ak-f-type').value;
        return (!fs || k.state === fs) && (!ft || k.key_type === ft);
    });
    $('ak-f-status').addEventListener('change', function () { table.draw(); });
    $('ak-f-type').addEventListener('change', function () { table.draw(); });
}
function load() {
    return send('list', 'GET', { limit: 500 }).then(function (r) {
        if (r.status !== 0) { if (r.error !== 'session_ended') notice('Could not load keys: ' + (r.detail || r.error)); return; }
        keys = r.keys || [];
        table.clear().rows.add(keys).draw();
    });
}
function byId(id) { for (var i = 0; i < keys.length; i++) if (keys[i].api_key_id === id) return keys[i]; return null; }

// ---------------------------------------------------------------- modal plumbing
var traps = {};   // overlay id -> release() of its orkDialogTrap (Escape, Tab wrap, focus restore; orkui.js)
function openModal(id, focusEl) {
    var o = $(id); o.classList.add('ak-open'); o.setAttribute('aria-hidden', 'false');
    if (traps[id]) traps[id]();
    traps[id] = orkDialogTrap(o, { onEscape: function () {
        if (id === 'ak-stepup-overlay') return stepDone(false);
        // Escape closes the innermost thing first: the owner list, then an open calendar, then the dialog.
        if (id === 'ak-form-overlay') {
            if ($('ak-owner-results').classList.contains('kn-ac-open')) return ownerClose();
            if (fp && fp.isOpen) return fp.close();
        }
        closeModal(id);
    }, initialFocus: focusEl || null });
}
function closeModal(id) {
    var o = $(id); o.classList.remove('ak-open'); o.setAttribute('aria-hidden', 'true');
    if (traps[id]) { traps[id](); delete traps[id]; }
}
document.addEventListener('click', function (e) {
    var c = e.target.closest ? e.target.closest('[data-ak-close]') : null;
    if (c) closeModal(c.getAttribute('data-ak-close'));
});

// ---------------------------------------------------------------- scope checkboxes
function buildScopes() {
    var h = '<div class="ak-tree-root"><label><input type="checkbox" id="ak-all"> Select all scopes</label>'
        + '<span class="ak-tree-tools"><button type="button" data-ak-tree="expand">Expand all</button><button type="button" data-ak-tree="collapse">Collapse all</button></span></div>';
    SCOPE_GROUPS.forEach(function (g, i) {
        h += '<div class="ak-scope-group" data-group="' + i + '"><div class="ak-group-head">'
            + '<button type="button" class="ak-group-toggle" aria-expanded="false" aria-label="Expand ' + esc(g[0]) + '"><i class="fas fa-chevron-right"></i></button>'
            + '<label><input type="checkbox" class="ak-grp"> <span class="ak-group-name">' + esc(g[0]) + '</span> <span class="ak-group-count"></span></label></div><div class="ak-group-body">';
        g[1].forEach(function (s) { h += '<label class="ak-scope" data-scope="' + s + '"><input type="checkbox" class="ak-leaf" value="' + s + '"> ' + s + '</label>'; });
        h += '</div></div>';
    });
    $('ak-scopes').innerHTML = h;
    syncTree();
}
function scopeBoxes() { return $('ak-scopes').querySelectorAll('input.ak-leaf'); }
function selectedScopes() { var o = []; scopeBoxes().forEach(function (b) { if (b.checked && !b.parentNode.classList.contains('ak-hidden')) o.push(b.value); }); return o; }
// Leaves a cascade may change: visible and not locked (narrowing mode disables the unchecked ones).
function liveLeaves(root) {
    return Array.prototype.filter.call(root.querySelectorAll('input.ak-leaf'), function (b) { return !b.disabled && !b.parentNode.classList.contains('ak-hidden'); });
}
function syncTree() {
    var root = $('ak-scopes'), all = 0, on = 0;
    root.querySelectorAll('.ak-scope-group').forEach(function (g) {
        var vis = Array.prototype.filter.call(g.querySelectorAll('input.ak-leaf'), function (b) { return !b.parentNode.classList.contains('ak-hidden'); });
        var n = vis.filter(function (b) { return b.checked; }).length, gb = g.querySelector('.ak-grp');
        gb.checked = vis.length > 0 && n === vis.length;
        gb.indeterminate = n > 0 && n < vis.length;
        gb.disabled = liveLeaves(g).length === 0;
        g.classList.toggle('ak-hidden', vis.length === 0);
        g.querySelector('.ak-group-count').textContent = n ? '(' + n + '/' + vis.length + ')' : '';
        all += vis.length; on += n;
    });
    var ab = $('ak-all');
    ab.checked = all > 0 && on === all; ab.indeterminate = on > 0 && on < all;
    ab.disabled = liveLeaves(root).length === 0;
}
document.addEventListener('change', function (e) {
    var t = e.target; if (!t || !t.closest || !t.closest('#ak-scopes')) return;
    if (t.id === 'ak-all') { liveLeaves($('ak-scopes')).forEach(function (b) { b.checked = t.checked; }); }
    else if (t.classList.contains('ak-grp')) { liveLeaves(t.closest('.ak-scope-group')).forEach(function (b) { b.checked = t.checked; }); }
    syncTree();
});
document.addEventListener('click', function (e) {
    var c = e.target.closest ? e.target.closest('#ak-scopes .ak-group-toggle, #ak-scopes [data-ak-tree]') : null; if (!c) return;
    var groups = $('ak-scopes').querySelectorAll('.ak-scope-group');
    function set(g, open) { g.classList.toggle('ak-open', open); var t = g.querySelector('.ak-group-toggle'); t.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    if (c.hasAttribute('data-ak-tree')) { groups.forEach(function (g) { set(g, c.getAttribute('data-ak-tree') === 'expand'); }); }
    else { var g = c.closest('.ak-scope-group'); set(g, !g.classList.contains('ak-open')); }
});
function applyScopeRules() {
    var pub = $('ak-type').value === 'publishable', acts = $('ak-acts').checked;
    scopeBoxes().forEach(function (b) {
        var hide = (pub && PUBLISHABLE_FORBIDDEN.indexOf(b.value) >= 0) || (acts && ACTS_FORBIDDEN.indexOf(b.value) >= 0);
        b.parentNode.classList.toggle('ak-hidden', hide);
        if (hide) b.checked = false;
    });
    $('ak-scopes-hint').textContent = pub ? 'A publishable key cannot hold the admin or integration scopes.' : '';
    syncTree();
}
function applyActsRules() {
    var acts = $('ak-acts').checked && !$('ak-acts').disabled || ($('ak-acts').checked && !!editing);
    $('ak-acts-box').classList.toggle('ak-show', acts);
    if (acts) { $('ak-type').value = 'secret'; }
    $('ak-type').disabled = !!editing || acts;
    if (!editing) $('ak-form-save').textContent = acts ? 'Send request' : 'Issue key';
    $('ak-ips-label').textContent = acts ? 'Allowed IP ranges (required)' : 'Allowed IP ranges';
    $('ak-expires-hint').textContent = acts ? 'Required, within 365 days from today.' : (editing && editing.acts_as_owner ? 'Can only be shortened, never extended.' : 'Pick a date, or use No expiry for a key that does not expire.');
    if (fp) {
        // An acting key's expiry may only move earlier (ceiling = its current expiry); a new acting key gets 365 days.
        var ceiling = editing ? (editing.acts_as_owner && editing.expires_at ? utc(editing.expires_at) : null)
                              : (acts ? new Date(Date.now() + ACTING_MAX_DAYS * 86400000) : null);
        fp.set('maxDate', ceiling);
        // Today is the floor, unless the key already has an expiry that has passed (a suspended key can):
        // Flatpickr drops a selected date before minDate, which would silently turn that expiry into "none".
        var cur = editing && editing.expires_at ? utc(editing.expires_at) : null;
        fp.set('minDate', cur && cur.getTime() <= Date.now() ? null : 'today');
    }
    $('ak-expires-clear').style.display = acts ? 'none' : '';
    applyScopeRules();
}

// ---------------------------------------------------------------- expiry picker
function initPicker() {
    fp = flatpickr('#ak-expires', {
        enableTime: true, altInput: true, altFormat: 'F j, Y \\a\\t h:i K', dateFormat: 'Y-m-d H:i',
        minDate: 'today', allowInput: false, disableMobile: true, appendTo: document.body
    });
}
function expiryValue() {
    var d = fp.selectedDates[0];
    if (!d) return '';
    // An expiry left as it was goes back exactly as stored (the picker shows minutes only).
    var old = editing && editing.expires_at ? utc(editing.expires_at) : null;
    if (old && Math.floor(d.getTime() / 60000) === Math.floor(old.getTime() / 60000)) return old.toISOString();
    return d.toISOString();
}

// ---------------------------------------------------------------- fixed dropdown positioner
/* Page-local copy of tnPositionAcFixed / tnFixedFrame from revised-frontend/script/revised.js (~line 119):
   this page does not load revised.js (it can pull third-party scripts), so the same logic lives here.
   Clamps the list to the viewport, flips it above the input when there is no room below, and caps its height. */
function akFixedFrame(el) {
    for (var p = el.parentElement; p; p = p.parentElement) {
        var cs = window.getComputedStyle(p);
        if (cs.transform !== 'none' || cs.perspective !== 'none' || cs.filter !== 'none') {
            var r = p.getBoundingClientRect();
            return { left: r.left + p.clientLeft, top: r.top + p.clientTop, bottom: r.top + p.clientTop + p.clientHeight };
        }
    }
    return { left: 0, top: 0, bottom: window.innerHeight };
}
function akPositionAc(inputEl, el) {
    if (!inputEl || !el) return;
    var rect = inputEl.getBoundingClientRect(), vw = window.innerWidth, frame = akFixedFrame(el);
    var w = Math.min(rect.width || 300, vw - 16);
    el.style.width = w + 'px';
    el.style.left = (Math.max(8, Math.min(rect.left, vw - w - 8)) - frame.left) + 'px';
    el.style.right = 'auto';
    var vv = window.visualViewport;
    var viewTop = vv ? vv.offsetTop : 0, viewBottom = vv ? vv.offsetTop + vv.height : window.innerHeight;
    var spaceBelow = viewBottom - rect.bottom, spaceAbove = rect.top - viewTop;
    var flipAbove = spaceBelow < 200 && spaceAbove > spaceBelow, avail = flipAbove ? spaceAbove : spaceBelow;
    if (flipAbove) { el.style.top = 'auto'; el.style.bottom = (frame.bottom - rect.top + 2) + 'px'; }
    else { el.style.bottom = 'auto'; el.style.top = (rect.bottom + 2 - frame.top) + 'px'; }
    el.style.maxHeight = Math.max(140, avail - 12) + 'px';
    el.style.overflowY = 'auto';
}

// ---------------------------------------------------------------- owner picker (global search; a deliberate exception)
var ownerTimer = null, ownerSeq = 0, ownerItems = [], ownerFocus = -1;
function ownerClose() { var r = $('ak-owner-results'); r.classList.remove('kn-ac-open'); r.innerHTML = ''; ownerItems = []; ownerFocus = -1; }
function ownerPick(row) {
    $('ak-owner-id').value = row.MundaneId;
    $('ak-owner-chosen').textContent = 'Owner: ' + row.Persona + (row.KAbbr ? ' (' + row.KAbbr + (row.PAbbr ? ':' + row.PAbbr : '') + ')' : '');
    $('ak-owner-q').value = ''; ownerClose();
}
function ownerRender(rows) {
    var r = $('ak-owner-results');
    ownerItems = rows;
    r.innerHTML = rows.length ? rows.map(function (p, i) {
        return '<div class="ak-ac-item" role="option" data-i="' + i + '">' + esc(p.Persona) + ' <span class="ak-prefix">' + esc((p.KAbbr || '') + (p.PAbbr ? ':' + p.PAbbr : '')) + (p.Legend ? ' &middot; Legend' : '') + '</span></div>';
    }).join('') : '<div class="ak-ac-none">No players found.</div>';
    r.classList.add('kn-ac-open');
    akPositionAc($('ak-owner-q'), r);
}
function initOwnerPicker() {
    var q = $('ak-owner-q'), r = $('ak-owner-results');
    q.addEventListener('input', function () {
        clearTimeout(ownerTimer);
        var v = q.value.trim();
        if (v.length < 2) { ownerClose(); return; }
        ownerTimer = setTimeout(function () {
            var seq = ++ownerSeq;
            send('ownersearch&q=' + encodeURIComponent(v), 'GET').then(function (res) {
                if (seq !== ownerSeq || res.status !== 0) return;
                ownerRender(res.results || []);
            });
        }, 250);
    });
    q.addEventListener('keydown', function (e) {
        var items = r.querySelectorAll('.ak-ac-item');
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault(); if (!items.length) return;
            ownerFocus = (ownerFocus + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
            items.forEach(function (it, i) { it.classList.toggle('kn-ac-focused', i === ownerFocus); });
        } else if (e.key === 'Enter' && ownerFocus >= 0 && ownerItems[ownerFocus]) { e.preventDefault(); ownerPick(ownerItems[ownerFocus]); }
        else if (e.key === 'Escape') ownerClose();
    });
    r.addEventListener('mousedown', function (e) {
        var it = e.target.closest('.ak-ac-item'); if (!it) return;
        e.preventDefault(); ownerPick(ownerItems[+it.getAttribute('data-i')]);
    });
    document.addEventListener('click', function (e) { if (e.target !== q && !r.contains(e.target)) ownerClose(); });
    $('ak-form-overlay').querySelector('.ak-modal-bd').addEventListener('scroll', function () { if (r.classList.contains('kn-ac-open')) akPositionAc(q, r); });
    window.addEventListener('resize', function () { if (r.classList.contains('kn-ac-open')) akPositionAc(q, r); });
}

// ---------------------------------------------------------------- issue / edit form
function lines(id) { return $(id).value.split(/[\n,]+/).map(function (s) { return s.trim(); }).filter(Boolean); }
function clearErrors() { document.querySelectorAll('#ak-form-overlay [data-ak-err]').forEach(function (e) { e.textContent = ''; }); $('ak-form-err').textContent = ''; }
function showErr(r) {
    var f = r.field && document.querySelector('#ak-form-overlay [data-ak-err="' + r.field + '"]');
    (f || $('ak-form-err')).textContent = r.detail || r.error || 'Something went wrong.';
}
function openForm(rec) {
    editing = rec || null;
    clearErrors();
    $('ak-form-sent').classList.remove('ak-show');
    $('ak-form-body').style.display = '';
    $('ak-form-cancel').textContent = 'Cancel';
    $('ak-form-save').style.display = '';
    $('ak-form-title').textContent = rec ? 'Edit key: ' + rec.name : 'Issue key';
    $('ak-form-save').textContent = rec ? 'Save changes' : 'Issue key';
    $('ak-owner-wrap').style.display = rec ? 'none' : '';
    $('ak-acts-wrap').style.display = rec && !rec.acts_as_owner ? 'none' : '';
    $('ak-acts').disabled = !!rec;
    $('ak-acts').checked = !!(rec && rec.acts_as_owner);
    var narrowing = !!(rec && rec.acts_as_owner);
    $('ak-owner-id').value = rec ? rec.owner_mundane_id : ''; $('ak-owner-q').value = ''; $('ak-owner-chosen').textContent = '';
    $('ak-name').value = rec ? rec.name : '';
    $('ak-desc').value = rec ? rec.description : '';
    $('ak-email').value = rec ? rec.contact_email : '';
    $('ak-type').value = rec ? rec.key_type : 'secret';
    $('ak-env').value = rec ? rec.environment : 'live'; $('ak-env').disabled = !!rec;
    $('ak-origins').value = rec ? rec.allowed_origins.join('\n') : '';
    $('ak-ips').value = rec ? rec.allowed_ips.join('\n') : '';
    $('ak-rate').value = rec ? rec.rate_per_minute : 0;
    $('ak-quota').value = rec ? rec.quota_per_day : 0;
    scopeBoxes().forEach(function (b) { b.checked = rec ? rec.scopes.indexOf(b.value) >= 0 : false; b.disabled = false; });
    fp.clear();
    if (narrowing) {
        // Narrowing only: no scope may be added, the lists may only shrink, and the expiry may only move earlier.
        scopeBoxes().forEach(function (b) { if (!b.checked) b.disabled = true; });
    }
    $('ak-scopes-hint').textContent = narrowing ? 'This acting key accepts narrowing only: you can remove scopes, origins and IP ranges and shorten the expiry, not add or lift them.' : '';
    applyActsRules();
    syncTree();
    $('ak-scopes').querySelectorAll('.ak-scope-group').forEach(function (g) {   // open the groups that hold a chosen scope
        var open = !!g.querySelector('input.ak-leaf:checked');
        g.classList.toggle('ak-open', open); g.querySelector('.ak-group-toggle').setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    if (rec && rec.expires_at) fp.setDate(utc(rec.expires_at), false);   // after minDate is set, so a past expiry survives
    if (narrowing) $('ak-scopes-hint').textContent = 'This acting key accepts narrowing only: you can remove scopes, origins and IP ranges and shorten the expiry, not add or lift them.';
    openModal('ak-form-overlay', rec ? $('ak-name') : $('ak-owner-q'));
}
function formPayload() {
    var p = {
        name: $('ak-name').value.trim(), description: $('ak-desc').value.trim(), contact_email: $('ak-email').value.trim(),
        scopes: selectedScopes(), allowed_origins: lines('ak-origins'), allowed_ips: lines('ak-ips'),
        rate_per_minute: parseInt($('ak-rate').value, 10) || 0, quota_per_day: parseInt($('ak-quota').value, 10) || 0,
        expires_at: expiryValue()
    };
    if (!editing) {
        p.owner_mundane_id = parseInt($('ak-owner-id').value, 10) || 0;
        p.key_type = $('ak-type').value; p.environment = $('ak-env').value;
    }
    return p;
}
function validateLocally(p) {
    var bad = function (field, msg) { return { field: field, detail: msg }; };
    if (!editing && !p.owner_mundane_id) return bad('owner_mundane_id', 'Choose the owner.');
    if (!p.name) return bad('name', 'Name is required.');
    if (!editing && $('ak-acts').checked) {
        if (!p.allowed_ips.length) return bad('allowed_ips', 'An acting key needs at least one allowed IP range.');
        if (!p.expires_at) return bad('expires_at', 'An acting key needs an expiry within 365 days.');
        if (new Date(p.expires_at).getTime() > Date.now() + ACTING_MAX_DAYS * 86400000) return bad('expires_at', 'The expiry must be within 365 days.');
    }
    if (editing && editing.acts_as_owner) {
        // Same rule as ApiKey::widening: narrowing only.
        var sub = function (a, b) { return a.every(function (x) { return b.indexOf(x) >= 0; }); };
        var eo = editing.allowed_origins;
        if (eo.length && (!p.allowed_origins.length || !sub(p.allowed_origins, eo))) return bad('allowed_origins', 'An acting key only accepts narrowing: remove origins, do not add them or lift the restriction.');
        if (!p.allowed_ips.length || !sub(p.allowed_ips, editing.allowed_ips)) return bad('allowed_ips', 'An acting key only accepts narrowing: remove IP ranges, do not add them, and keep at least one.');
        if (!sub(p.scopes, editing.scopes)) return bad('scopes', 'An acting key only accepts narrowing: scopes cannot be added.');
        if (!p.expires_at) return bad('expires_at', 'An acting key must keep an expiry.');
        var ne = new Date(p.expires_at).getTime(), oe = utc(editing.expires_at);
        if (oe && ne > oe.getTime() + 999) return bad('expires_at', 'An acting key can only get an earlier expiry.');
        if (ne !== (oe ? oe.getTime() : NaN) && ne <= Date.now()) return bad('expires_at', 'The expiry must be in the future.');
    }
    return null;
}
function submitForm() {
    clearErrors();
    var p = formPayload(), bad = validateLocally(p);
    if (bad) { showErr(bad); return; }
    var btn = $('ak-form-save'); btn.disabled = true;
    var acts = !editing && $('ak-acts').checked;
    var action = editing ? 'update/' + editing.api_key_id : (acts ? 'request' : 'issue');
    api.call(action, 'POST', p).then(function (r) {
        btn.disabled = false;
        if (r.status !== 0) { if (r.error !== 'session_ended') showErr(r); return; }
        afterSave(r, acts);
    });
}
function afterSave(r, acts) {
    if (r.key) { closeModal('ak-form-overlay'); showKey(r); return; }
    if (acts) {
        // Request sent: nothing to reveal, the owner confirms and is the only one who sees the key.
        $('ak-form-body').style.display = 'none';
        $('ak-form-title').textContent = 'Request sent';
        var s = $('ak-form-sent');
        s.textContent = 'Request sent. The owner has been asked to confirm this key with their password and will be the only one to see it. It shows as pending owner confirmation until then, and lapses after 7 days if they do not.';
        s.classList.add('ak-show');
        $('ak-form-save').style.display = 'none'; $('ak-form-cancel').textContent = 'Close';
        load(); return;
    }
    closeModal('ak-form-overlay');
    notice('Saved.');
    load();
}

// ---------------------------------------------------------------- row actions + details
function kv(rows) { return '<dl class="ak-kv">' + rows.map(function (r) { return '<dt>' + esc(r[0]) + '</dt><dd>' + r[1] + '</dd>'; }).join('') + '</dl>'; }
function openDetail(k) {
    $('ak-detail-title').textContent = k.name;
    $('ak-detail-body').innerHTML = '<p>Loading&hellip;</p>';
    openModal('ak-detail-overlay');
    var head = kv([
        ['Prefix', '<span class="ak-prefix">' + esc(k.key_prefix) + '</span>'], ['Owner', ownerLabel(k)], ['Status', pill(k.state) + (k.status_reason ? ' ' + esc(k.status_reason) : '')],
        ['Created', esc(human(k.created_at))], ['Expires', k.expires_at ? esc(human(k.expires_at)) : 'Never'],
        ['Last used', k.last_used_at ? esc(human(k.last_used_at)) + (k.last_client ? ' (' + esc(k.last_client) + ')' : '') : 'Never'],
        ['Scopes', k.scopes.length ? k.scopes.map(function (s) { return '<span class="ak-chip">' + esc(s) + '</span>'; }).join('') : 'None (public only)'],
        ['Origins', esc(k.allowed_origins.join(', ') || 'Any')], ['IP ranges', esc(k.allowed_ips.join(', ') || 'Any')],
        ['Limits', esc((k.rate_per_minute || 'default') + ' per minute, ' + (k.quota_per_day || 'no') + ' per day')]
    ]);
    send('audit/' + k.api_key_id, 'GET', { limit: 50 }).then(function (r) {
        if (r.status !== 0) { $('ak-detail-body').innerHTML = head + '<p class="ak-err">' + esc(r.detail || r.error) + '</p>'; return; }
        var u = (r.usage && r.usage.summary) || {}, ep = (r.usage && r.usage.by_endpoint) || [];
        var h = head + '<h4>Usage</h4>' + kv([['Calls', esc(u.calls || 0)], ['Client errors', esc(u.errors_4xx || 0)], ['Server errors', esc(u.errors_5xx || 0)], ['Rate limited', esc(u.limited_429 || 0)], ['Average time', esc(Math.round(u.avg_ms || 0)) + ' ms']]);
        h += '<h4>Busiest endpoints</h4>' + (ep.length ? '<table><tr><th>Endpoint</th><th>Calls</th></tr>' + ep.map(function (e) { return '<tr><td>' + esc(e.group_value || e.endpoint) + '</td><td>' + esc(e.calls) + '</td></tr>'; }).join('') + '</table>' : '<p class="ak-hint">No calls recorded.</p>');
        var ev = r.events || [];
        h += '<h4>History</h4>' + (ev.length ? '<table><tr><th>When</th><th>Event</th><th>Detail</th></tr>' + ev.map(function (e) { return '<tr><td>' + esc(human(e.created_at)) + '</td><td>' + esc(e.event) + '</td><td>' + esc(e.operation || e.target || '') + '</td></tr>'; }).join('') + '</table>' : '<p class="ak-hint">No events.</p>');
        $('ak-detail-body').innerHTML = h;
    });
}
function rowAction(act, k) {
    if (act === 'detail') return openDetail(k);
    if (act === 'edit') return openForm(k);
    if (act === 'resume') return resumeKey(k);
    return askAction(act, k);
}

// ---------------------------------------------------------------- boot
function boot() {
    buildScopes(); initTable(); initPicker(); initOwnerPicker(); initReveal();
    $('ak-stepup-ok').addEventListener('click', stepSubmit);
    $('ak-stepup-cancel').addEventListener('click', function () { stepDone(false); });
    $('ak-stepup-pw').addEventListener('keydown', function (e) { if (e.key === 'Enter') stepSubmit(); });
    $('ak-action-ok').addEventListener('click', runAction);
    $('ak-type').addEventListener('change', applyActsRules);
    $('ak-acts').addEventListener('change', applyActsRules);
    $('ak-expires-clear').addEventListener('click', function () { fp.clear(); });
    $('ak-new').addEventListener('click', function () { openForm(null); });
    $('ak-form-save').addEventListener('click', submitForm);
    document.querySelector('#ak-table tbody').addEventListener('click', function (e) {
        var b = e.target.closest('.ak-act'); if (!b) return;
        var k = byId(parseInt(b.getAttribute('data-id'), 10)); if (k) rowAction(b.getAttribute('data-act'), k);
    });
    load();
}
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
</script>
