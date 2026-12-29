<?php
/**
 * ApiKeyOwner_index.tpl (F-32): the owner confirms, declines or revokes acting API keys.
 * Plain PHP. No third-party script: DataTables and Flatpickr come from the vendored copies.
 * The key secret is shown once in a modal and is never written to storage.
 */
$__keys = $OwnerKeys ?? [];
$__boot = json_encode(['keys' => $__keys, 'csrf' => $KeyPageCsrf ?? '', 'ajax' => $KeyPageAjax ?? ''], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(DIR_TEMPLATE . 'default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<?php include __DIR__ . '/_key_page_vendor_assets.tpl'; ?>
<style>
.ako-wrap { max-width: 1100px; margin: 0 auto; padding: 0 16px 40px; }
.ako-card { background: var(--ork-card-bg); color: var(--ork-text); border: 1px solid var(--ork-border); border-radius: 10px; padding: 16px 18px; margin: 16px 0; }
.ako-card h2 { margin: 0 0 6px; font-size: 16px; color: var(--ork-text);  background: transparent; border: 0; padding: 0; text-shadow: none; border-radius: 0; }
.ako-card p.ako-sub, .ako-warn { text-align: left; }
.ako-card p.ako-sub { margin: 0 0 12px; color: var(--ork-text-secondary); font-size: 13px; }
.ako-empty { color: var(--ork-text-secondary); font-size: 13px; padding: 8px 0; }
.ako-card table.dataTable tbody tr > .sorting_1, .ako-card table.dataTable tbody tr > .sorting_2 { box-shadow: none !important; }
.ako-scopes { margin: 0; padding-left: 16px; font-size: 12px; }
.ako-scopes li { margin: 0; }
.ako-actions { display: flex; gap: 6px; justify-content: flex-end; flex-wrap: wrap; }
.ako-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; white-space: nowrap; border: 1px solid var(--ork-border); background: var(--ork-bg-secondary); color: var(--ork-text); border-radius: 6px; padding: 6px 12px; font-size: 13px; font-weight: 600; cursor: pointer; }
.ako-btn:hover { filter: brightness(0.96); }
.ako-btn-primary { background: #276749; border-color: #276749; color: #fff; }
.ako-btn-danger { background: #c53030; border-color: #c53030; color: #fff; }
.ako-banner { display: none; margin: 12px 0; padding: 10px 14px; border-radius: 8px; font-size: 13px; }
.ako-banner.ako-show { display: block; }
.ako-banner-err { background: var(--ork-alert-danger-bg); color: var(--ork-alert-danger-text); border: 1px solid var(--ork-alert-danger-border); }
.ako-banner-ok { background: var(--ork-badge-green-bg); color: var(--ork-badge-green-text); border: 1px solid var(--ork-badge-green-text); }
.ako-overlay { display: none; position: fixed; inset: 0; background: var(--ork-overlay); z-index: var(--z-modal, 10100); align-items: center; justify-content: center; padding: 16px; }
.ako-overlay.ako-open { display: flex; }
.ako-modal { background: var(--ork-card-bg); color: var(--ork-text); border-radius: 10px; width: 100%; max-width: 520px; padding: 20px; box-shadow: 0 20px 60px rgba(0,0,0,.3); max-height: 90vh; overflow: auto; }
.ako-modal h3 { margin: 0 0 8px; font-size: 16px; color: var(--ork-text);  background: transparent; border: 0; padding: 0; text-shadow: none; border-radius: 0; }
html[data-theme="dark"] .ako-card h2, html[data-theme="dark"] .ako-modal h3 { background: transparent; border: 0; color: var(--ork-text); }
.ako-modal label { display: block; font-size: 13px; font-weight: 600; margin: 10px 0 4px; color: var(--ork-text); }
.ako-modal input[type=password], .ako-modal textarea { width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1px solid var(--ork-border); border-radius: 6px; background: var(--ork-bg-secondary); color: var(--ork-text); font-size: 14px; }
.ako-modal .ako-foot { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }
.ako-keybox { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 13px; word-break: break-all; background: var(--ork-bg-inset); border: 1px solid var(--ork-border); border-radius: 6px; padding: 10px; user-select: all; color: var(--ork-text); }
.ako-warn { font-size: 13px; color: var(--ork-text-secondary); margin: 8px 0; }
.ako-badge { display: inline-block; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 999px; background: var(--ork-bg-tertiary); color: var(--ork-text-secondary); }
.ako-badge-suspended { background: var(--ork-badge-orange-bg); color: var(--ork-badge-orange-text); border: 1px solid var(--ork-badge-orange-text); }
.ako-lapse-soon { color: #c05621; font-weight: 600; }
html[data-theme="dark"] .ako-lapse-soon { color: #f6ad55; }
@media (max-width: 640px) { .ako-actions { justify-content: flex-start; } }
/* Phone width: each key is a card (labelled rows) so Confirm / Decline / Revoke are never scrolled out of view. */
@media (max-width: 700px) {
    .ako-wrap { padding: 0 8px 32px; }
    .ako-card { padding: 14px 12px; }
    .ako-card table.dataTable, .ako-card table.dataTable tbody, .ako-card table.dataTable tr { display: block; width: 100% !important; }
    .ako-card table.dataTable thead { display: none; }
    .ako-card .rp-table-area { border: 0; padding: 0; background: transparent; box-shadow: none; }
    .ako-card table.dataTable { background: transparent; }
    .ako-card table.dataTable tbody tr { border: 1px solid var(--ork-border); background: transparent !important; border-radius: 8px; margin: 0 0 10px; padding: 4px 10px; }
    .ako-card table.dataTable tbody td { display: block; padding: 6px 0; border: 0; text-align: left; background: transparent; }
    .ako-card table.dataTable tbody td::before { color: var(--ork-text-secondary); font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; display: block; margin-bottom: 2px; }
    .ako-card table.dataTable tbody td.dataTables_empty { display: block; }
    .ako-card table.dataTable tbody td.dataTables_empty::before { content: none; }
    .ako-card tbody td:nth-child(1)::before { content: "Key"; }
    .ako-card tbody td:nth-child(2)::before { content: "Requested by"; }
    .ako-card tbody td:nth-child(3)::before { content: "Can do"; }
    .ako-card tbody td:nth-child(4)::before { content: "IP ranges"; }
    .ako-card tbody td:nth-child(5)::before { content: "Expires"; }
    .ako-card tbody td:nth-child(6)::before { content: "Requested"; }
    #ako-pending tbody td:nth-child(7)::before { content: "Lapses"; }
    #ako-active tbody td:nth-child(7)::before { content: "Last used"; }
    .ako-card tbody td:nth-child(8)::before { content: none; }
    .ako-btn { min-height: 40px; }
}
</style>

<div class="rp-root">
<div class="ako-wrap">
  <div class="rp-header">
    <div class="rp-header-left">
      <div class="rp-header-icon-title">
        <i class="fas fa-key rp-header-icon"></i>
        <h1 class="rp-header-title">My acting API keys</h1>
      </div>
    </div>
  </div>
  <div class="rp-context">
    <i class="fas fa-info-circle rp-context-icon"></i>
    <span>An ORK admin can ask to create an API key that acts <strong>as you</strong>. Nothing exists until you confirm it with your password, and the key is shown once, only to you. Requests you do not answer lapse after 7 days.</span>
  </div>

  <div id="ako-banner" class="ako-banner" role="status" aria-live="polite"></div>

  <div class="ako-card">
    <h2>Waiting for your answer</h2>
    <p class="ako-sub">No key has been created for these yet.</p>
    <div class="rp-table-area"><table id="ako-pending" class="display" style="width:100%">
      <thead><tr><th>Key</th><th>Requested by</th><th>Can do</th><th>IP ranges</th><th>Expires</th><th>Requested</th><th>Lapses</th><th class="ako-col-actions">Actions</th></tr></thead>
      <tbody></tbody>
    </table></div>
  </div>

  <div class="ako-card">
    <h2>Active acting keys</h2>
    <p class="ako-sub">Revoking a key stops it at once. This does not need your password. A key an admin has suspended stays here so you can still revoke it.</p>
    <div class="rp-table-area"><table id="ako-active" class="display" style="width:100%">
      <thead><tr><th>Key</th><th>Requested by</th><th>Can do</th><th>IP ranges</th><th>Expires</th><th>Requested</th><th>Last used</th><th class="ako-col-actions">Actions</th></tr></thead>
      <tbody></tbody>
    </table></div>
  </div>
</div>
</div>

<!-- Password (confirm) / reason (decline) dialog -->
<div id="ako-ask" class="ako-overlay" role="dialog" aria-modal="true" aria-labelledby="ako-ask-title">
  <div class="ako-modal">
    <h3 id="ako-ask-title"></h3>
    <p class="ako-warn" id="ako-ask-text"></p>
    <div id="ako-ask-pw"><label for="ako-pw">Your ORK password</label><input type="password" id="ako-pw" autocomplete="current-password"></div>
    <div id="ako-ask-reason"><label for="ako-reason">Reason (optional)</label><textarea id="ako-reason" rows="3" maxlength="255"></textarea></div>
    <div id="ako-ask-err" class="ako-banner ako-banner-err"></div>
    <div class="ako-foot"><button type="button" class="ako-btn" id="ako-ask-cancel">Cancel</button><button type="button" class="ako-btn ako-btn-primary" id="ako-ask-ok">OK</button></div>
  </div>
</div>

<!-- Once-only reveal -->
<div id="ako-reveal" class="ako-overlay" role="dialog" aria-modal="true" aria-labelledby="ako-reveal-title">
  <div class="ako-modal">
    <h3 id="ako-reveal-title">Your new API key</h3>
    <p class="ako-warn">This is the only time the key is shown. Store it somewhere safe now; it cannot be shown again.</p>
    <div class="ako-keybox" id="ako-key"></div>
    <div class="ako-foot">
      <button type="button" class="ako-btn" id="ako-copy" data-tip="Copy the key to your clipboard"><i class="fas fa-copy"></i> Copy</button>
      <button type="button" class="ako-btn ako-btn-primary" id="ako-stored">I have stored this key</button>
    </div>
  </div>
</div>

<?php /* orkConfirm comes from orkui.js, which the shell loads; revised.js is not loaded here (it can pull third-party scripts). */ ?>
<script type="application/json" id="ako-boot"><?= $__boot ?></script>
<script>
(function () {
  'use strict';
  var boot = JSON.parse(document.getElementById('ako-boot').textContent);
  document.getElementById('ako-boot').remove();
  var csrf = boot.csrf, base = boot.ajax, keys = boot.keys;
  var tPending = null, tActive = null;

  function esc(s) { return (s == null ? '' : String(s)).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
  function when(s) {
    if (!s) return '<span class="ako-empty">never</span>';
    var d = new Date(String(s).replace(' ', 'T') + 'Z');
    if (isNaN(d)) return esc(s);
    return esc(d.toLocaleString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }));
  }
  function banner(msg, ok) {
    var b = document.getElementById('ako-banner');
    b.textContent = msg; b.className = 'ako-banner ako-show ' + (ok ? 'ako-banner-ok' : 'ako-banner-err');
  }
  function sessionEnded() { banner('Your session has ended. Log in again and reload this page.', false); }

  // POST/GET helper: a redirect or a non-JSON answer means the session ended.
  function call(action, id, body, method) {
    var opts = { method: method || 'POST', credentials: 'same-origin', redirect: 'manual', headers: { 'X-CSRF-Token': csrf } };
    if (opts.method === 'POST') { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body || {}); }
    return fetch(base + action + (id ? '/' + id : ''), opts).then(function (r) {
      if (r.type === 'opaqueredirect' || r.redirected) throw 'ended';
      var ct = r.headers.get('content-type') || '';
      if (ct.indexOf('application/json') < 0) throw 'ended';
      return r.json();
    });
  }

  function scopesHtml(r) {
    if (!r.scopes.length) return '<span class="ako-empty">nothing</span>';
    return '<ul class="ako-scopes">' + r.scopes.map(function (s) { return '<li data-tip="' + esc(s.scope) + '">' + esc(s.words) + '</li>'; }).join('') + '</ul>';
  }
  function common(r) {
    return [
      '<strong>' + esc(r.name) + '</strong>' + (r.status === 'suspended' ? ' <span class="ako-badge ako-badge-suspended" data-tip="An admin has suspended this key. It does nothing until the admin resumes it, but you can revoke it.">Suspended by an admin</span>' : '') + '<br><span class="ako-empty">' + esc(r.prefix) + '</span>' + (r.description ? '<br><span class="ako-empty">' + esc(r.description) + '</span>' : ''),
      esc(r.requested_by || 'an ORK admin'),
      scopesHtml(r),
      r.allowed_ips.length ? r.allowed_ips.map(esc).join('<br>') : '<span class="ako-empty">any address</span>',
      r.expires_at ? when(r.expires_at) : '<span class="ako-empty">no expiry</span>',
      when(r.created_at)
    ];
  }
  function btn(cls, act, id, icon, label, tip) {
    return '<button type="button" class="ako-btn ' + cls + '" data-act="' + act + '" data-id="' + id + '" data-tip="' + esc(tip) + '"><i class="fas fa-' + icon + '"></i> ' + label + '</button>';
  }

  function render() {
    var pend = keys.filter(function (k) { return k.status === 'pending'; });
    var act = keys.filter(function (k) { return k.status === 'active' || k.status === 'suspended'; });
    var pRows = pend.map(function (r) {
      var soon = r.lapses_at && (new Date(String(r.lapses_at).replace(' ', 'T') + 'Z') - Date.now()) < 2 * 86400000;
      return common(r).concat([
        '<span class="' + (soon ? 'ako-lapse-soon' : '') + '">' + when(r.lapses_at) + '</span>',
        '<div class="ako-actions">' + btn('ako-btn-primary', 'confirm', r.id, 'check', 'Confirm', 'Enter your password to create the key') + btn('', 'decline', r.id, 'times', 'Decline', 'Refuse this request') + '</div>'
      ]);
    });
    var aRows = act.map(function (r) {
      return common(r).concat([
        when(r.last_used_at),
        '<div class="ako-actions">' + btn('ako-btn-danger', 'revoke', r.id, 'ban', 'Revoke', 'Stop this key at once') + '</div>'
      ]);
    });
    fill('ako-pending', pRows, 'tPending');
    fill('ako-active', aRows, 'tActive');
  }
  function fill(id, rows, slot) {
    var tbl = window.jQuery('#' + id);
    if (slot === 'tPending' && tPending) { tPending.destroy(); }
    if (slot === 'tActive' && tActive) { tActive.destroy(); }
    tbl.find('tbody').empty();
    var dt = tbl.DataTable({
      data: rows, paging: rows.length > 10, searching: rows.length > 10, info: false, autoWidth: false, order: [],
      language: { emptyTable: id === 'ako-pending' ? 'No requests are waiting for you.' : 'You have no active acting keys.' },
      columnDefs: [{ targets: 'ako-col-actions', orderable: false }]
    });
    if (slot === 'tPending') tPending = dt; else tActive = dt;
  }

  function reload() {
    return call('list', 0, null, 'GET').then(function (j) {
      if (j.status === 0) { keys = j.keys; render(); }
    }).catch(function () { sessionEnded(); });
  }

  // ---- ask dialog ----
  var ask = document.getElementById('ako-ask'), cur = null;
  function openAsk(kind, id) {
    cur = { kind: kind, id: id };
    var c = kind === 'confirm';
    document.getElementById('ako-ask-title').textContent = c ? 'Confirm this key' : 'Decline this request';
    document.getElementById('ako-ask-text').textContent = c
      ? 'Enter your password to confirm. The key is created now and shown once.'
      : 'The admin who asked is told you declined.';
    document.getElementById('ako-ask-pw').style.display = c ? '' : 'none';
    document.getElementById('ako-ask-reason').style.display = c ? 'none' : '';
    document.getElementById('ako-ask-ok').textContent = c ? 'Confirm key' : 'Decline';
    document.getElementById('ako-ask-ok').className = 'ako-btn ' + (c ? 'ako-btn-primary' : 'ako-btn-danger');
    document.getElementById('ako-ask-err').className = 'ako-banner ako-banner-err';
    document.getElementById('ako-pw').value = ''; document.getElementById('ako-reason').value = '';
    ask.classList.add('ako-open');
    setTimeout(function () { (c ? document.getElementById('ako-pw') : document.getElementById('ako-reason')).focus(); }, 30);
  }
  function closeAsk() { ask.classList.remove('ako-open'); document.getElementById('ako-pw').value = ''; cur = null; }
  function askErr(m) { var e = document.getElementById('ako-ask-err'); e.textContent = m; e.className = 'ako-banner ako-banner-err ako-show'; }

  document.getElementById('ako-ask-cancel').onclick = closeAsk;
  document.getElementById('ako-ask-ok').onclick = function () {
    if (!cur) return;
    var kind = cur.kind, id = cur.id, okb = this;
    var body = kind === 'confirm' ? { password: document.getElementById('ako-pw').value } : { reason: document.getElementById('ako-reason').value };
    if (kind === 'confirm' && !body.password) { askErr('Enter your password.'); return; }
    okb.disabled = true;
    call(kind, id, body).then(function (j) {
      okb.disabled = false; body = null;
      if (j.status === 5 && j.error === 'Not logged in.') { closeAsk(); sessionEnded(); return; }
      if (j.status !== 0) { askErr(j.detail || 'That did not work (' + (j.error || 'error') + ').'); return; }
      closeAsk();
      if (kind === 'confirm') { reveal(j.key); banner('Key confirmed.', true); } else { banner('Request declined.', true); }
      reload();
    }).catch(function () { okb.disabled = false; closeAsk(); sessionEnded(); });
  };
  ask.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.id === 'ako-pw') document.getElementById('ako-ask-ok').click(); if (e.key === 'Escape') closeAsk(); });

  // ---- once-only reveal: the secret lives in one DOM node and one local, nowhere else ----
  var holder = { v: null };
  function reveal(k) {
    holder.v = k;
    document.getElementById('ako-key').textContent = k;
    document.getElementById('ako-reveal').classList.add('ako-open');
  }
  document.getElementById('ako-copy').onclick = function () {
    var b = this;
    function done() { b.innerHTML = '<i class="fas fa-check"></i> Copied'; }
    if (navigator.clipboard && holder.v) { navigator.clipboard.writeText(holder.v).then(done, function () { selectKey(); }); } else { selectKey(); }
  };
  function selectKey() { var r = document.createRange(); r.selectNodeContents(document.getElementById('ako-key')); var s = window.getSelection(); s.removeAllRanges(); s.addRange(r); }
  document.getElementById('ako-stored').onclick = function () {
    holder.v = null;
    document.getElementById('ako-key').textContent = '';
    document.getElementById('ako-reveal').classList.remove('ako-open');
    var s = window.getSelection(); if (s) s.removeAllRanges();
    document.getElementById('ako-copy').innerHTML = '<i class="fas fa-copy"></i> Copy';
  };

  // ---- row actions ----
  document.addEventListener('click', function (e) {
    var b = e.target.closest('button[data-act]');
    if (!b) return;
    var act = b.getAttribute('data-act'), id = parseInt(b.getAttribute('data-id'), 10);
    if (act === 'confirm' || act === 'decline') { openAsk(act, id); return; }
    if (act === 'revoke') {
      orkConfirm({
        title: 'Revoke key', body: 'Revoke this key? Anything using it stops working at once.',
        confirmLabel: 'Revoke', danger: true,
        onConfirm: function () {
          call('revoke', id, {}).then(function (j) {
            if (j.status === 5 && j.error === 'Not logged in.') { sessionEnded(); return; }
            if (j.status !== 0) { banner(j.detail || 'Could not revoke the key (' + (j.error || 'error') + ').', false); return; }
            banner('Key revoked.', true); reload();
          }).catch(sessionEnded);
        }
      });
    }
  });

  render();
})();
</script>
