<?php
	$adminAuths = is_array($AdminAuths) ? $AdminAuths : [];
	$kingdoms   = is_array($Kingdoms)   ? $Kingdoms   : [];
	$ajaxBase   = UIR . 'AdminAjax/global/';
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?=filemtime(__DIR__.'/style/reports.css')?>">

<style>
.rp-root { --rp-accent-dark: #1a3d2b; --rp-accent: #276749; --rp-accent-mid: #38a169; }

.ap-card { background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:var(--ork-radius-lg); margin-bottom:20px; box-shadow:var(--ork-shadow-card); }
.ap-card-header { border-radius:var(--ork-radius-lg) var(--ork-radius-lg) 0 0; background:var(--rp-bg-light); border-bottom:1px solid var(--rp-divider); padding:9px 16px; font-size:var(--ork-font-size-xs); font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--rp-text-muted); display:flex; align-items:center; gap:7px; }
.ap-card-body { padding:16px 18px; }
.ap-row { display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap; }
.ap-field { display:flex; flex-direction:column; gap:5px; flex:1; min-width:180px; }
.ap-field label { font-size:var(--ork-font-size-xs); font-weight:700; color:var(--rp-text-muted); text-transform:uppercase; letter-spacing:.05em; }
.ap-field input { height:34px; border:1px solid var(--ork-input-border); border-radius:var(--ork-radius-md); padding:0 10px; font-size:var(--ork-font-size-base); color:var(--rp-text); background:var(--ork-input-bg); width:100%; box-sizing:border-box; font-family:inherit; }
.ap-field input:focus { outline:none; border-color:var(--rp-accent-mid); box-shadow:var(--ork-shadow-focus-green); background:var(--ork-card-bg); }
.ap-btn { height:34px; padding:0 18px; border-radius:var(--ork-radius-md); font-size:var(--ork-font-size-base); font-weight:600; cursor:pointer; border:none; display:inline-flex; align-items:center; gap:6px; white-space:nowrap; background:var(--rp-accent); color:var(--ork-text-on-accent); font-family:inherit; }
.ap-btn:hover { background:var(--rp-accent-dark); }
.ap-btn:disabled { opacity:.5; cursor:not-allowed; }
.ap-feedback { font-size:var(--ork-font-size-base); font-weight:600; margin-top:10px; display:none; }
.ap-feedback.ok  { color:var(--rp-accent); }
.ap-feedback.err { color:var(--ork-red-danger); }

.ap-section { font-size:var(--ork-font-size-base); font-weight:700; color:var(--rp-text-body); margin:24px 0 10px; display:flex; align-items:center; gap:7px; padding-bottom:7px; border-bottom:1px solid var(--rp-border); }
.ap-section i { color:var(--rp-text-muted); }

.ap-explainer { background:var(--ork-alert-success-bg); border:1px solid var(--ork-alert-success-border); border-radius:var(--ork-radius-lg); padding:14px 16px; margin-bottom:14px; font-size:var(--ork-font-size-base); color:var(--rp-text-body); }
.ap-explainer-title { font-size:var(--ork-font-size-xs); font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--ork-badge-green-text); margin-bottom:8px; display:flex; align-items:center; gap:6px; }
/* Guide pointer inside the notice: a button in the box's own green, with a
   three-beat ring pulse on load so the eye lands on it, then still. */
.ap-guide-row { display:flex; align-items:center; flex-wrap:wrap; gap:8px 12px; margin-top:12px; }
.ap-guide-link { display:inline-flex; align-items:center; gap:8px; padding:8px 14px; border-radius:var(--ork-radius-lg); background:var(--ork-btn-success-bg); color:var(--ork-text-on-accent); font-size:var(--ork-font-size-base); font-weight:600; text-decoration:none; box-shadow:0 0 0 0 color-mix(in srgb, var(--ork-success-bright) 50%, transparent); animation:ap-guide-pulse 1.6s ease-out 0.6s 3; }
.ap-guide-link strong { font-weight:800; color:var(--ork-text-on-accent); }
.ap-guide-link:hover { background:var(--ork-btn-success-hover-bg); color:var(--ork-text-on-accent); text-decoration:none; animation:none; }
.ap-guide-link:focus-visible { outline:2px solid var(--ork-success-bright); outline-offset:2px; }
.ap-guide-note { font-size:var(--ork-font-size-base); color:var(--rp-text-body); }
/* !important answers orkui.css's global dark link tint, as .pn-crumb does (project pattern). */
html[data-theme="dark"] .ap-guide-link { background:var(--ork-btn-success-bg); color:var(--ork-text-on-accent) !important; box-shadow:0 0 0 0 color-mix(in srgb, var(--ork-success-bright) 50%, transparent); }
html[data-theme="dark"] .ap-guide-link strong { color:var(--ork-text-on-accent); }
html[data-theme="dark"] .ap-guide-link:hover { background:var(--ork-btn-success-hover-bg); color:var(--ork-text-on-accent) !important; }
html[data-theme="dark"] .ap-guide-note { color:var(--ork-text-secondary); }
@keyframes ap-guide-pulse { 0% { box-shadow:0 0 0 0 color-mix(in srgb, var(--ork-success-bright) 50%, transparent); } 70% { box-shadow:0 0 0 12px transparent; } 100% { box-shadow:0 0 0 0 transparent; } }
@media (prefers-reduced-motion: reduce) { .ap-guide-link { animation:none; } }
@media (max-width:600px) { .ap-guide-link { width:100%; justify-content:center; min-height:44px; } }

.ap-table { width:100%; border-collapse:collapse; font-size:var(--ork-font-size-base); }
.ap-table th { background:var(--rp-bg-light); border-bottom:2px solid var(--rp-divider); padding:8px 10px; text-align:left; font-size:var(--ork-font-size-xs); font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:var(--rp-text-muted); white-space:nowrap; }
.ap-table th:last-child { text-align:right; }
.ap-table td { padding:10px 10px; border-bottom:1px solid var(--ork-divider); vertical-align:middle; color:var(--rp-text); }
.ap-table tr:last-child td { border-bottom:none; }
.ap-table tr:hover td { background:var(--ork-bg-secondary); }

.ap-role { display:inline-block; padding:2px 8px; border-radius:var(--ork-radius-xl); font-size:var(--ork-font-size-xs); font-weight:700; letter-spacing:.04em; text-transform:uppercase; }
.ap-role-admin { background:var(--ork-bg-danger-soft); color:var(--ork-badge-red-text); }

.ap-del { background:none; border:1px solid var(--ork-line-danger-soft); color:var(--ork-red-danger); border-radius:var(--ork-radius-sm); padding:3px 10px; font-size:var(--ork-font-size-sm); cursor:pointer; font-family:inherit; }
.ap-del:hover { background:var(--ork-alert-danger-bg); }
.ap-del.ap-del-confirm { background:var(--ork-red-danger); color:var(--ork-text-on-accent); border-color:var(--ork-red-danger); }

.ap-empty { padding:28px; text-align:center; color:var(--rp-text-hint); font-size:var(--ork-font-size-base); }
.ap-empty i { font-size:var(--ork-font-size-3xl); display:block; margin-bottom:8px; opacity:.4; }

#ap-admin-table th.tablesorter-header:not(.sorter-false) { cursor:pointer; user-select:none; }
#ap-admin-table th.tablesorter-header:not(.sorter-false) .tablesorter-header-inner::after { font-family:'Font Awesome 7 Free'; font-weight:900; content:'\f0dc'; margin-left:5px; opacity:.35; font-size:var(--ork-font-size-2xs); }
#ap-admin-table th.tablesorter-headerAsc .tablesorter-header-inner::after  { content:'\f0de' !important; opacity:1; color:var(--rp-accent); }
#ap-admin-table th.tablesorter-headerDesc .tablesorter-header-inner::after { content:'\f0dd' !important; opacity:1; color:var(--rp-accent); }

.kn-ac-results { position:absolute; top:100%; left:0; right:0; z-index:9999; margin-top:2px; border:1px solid var(--ork-input-border); border-radius:var(--ork-radius-md); background:var(--ork-card-bg); box-shadow:var(--ork-shadow-dropdown); max-height:220px; overflow-y:auto; display:none; }
.kn-ac-results.kn-ac-open { display:block; }
.kn-ac-item { padding:8px 12px; font-size:var(--ork-font-size-base); cursor:pointer; color:var(--ork-text); border-bottom:1px solid var(--ork-divider); }
.kn-ac-item:last-child { border-bottom:none; }
.kn-ac-item:hover, .kn-ac-item.kn-ac-focused { background:var(--ork-alert-info-bg); color:var(--ork-text-info); }

.gp-kd-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(200px, 1fr)); gap:10px; margin-top:4px; }
.gp-kd-tile { background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:var(--ork-radius-lg); padding:10px 14px; display:flex; align-items:center; justify-content:space-between; font-size:var(--ork-font-size-base); text-decoration:none; color:var(--rp-text); transition:box-shadow .12s, border-color .12s; }
.gp-kd-tile:hover { border-color:var(--rp-accent-mid); box-shadow:var(--ork-shadow-card-hover); color:var(--rp-accent-dark); }
.gp-kd-tile i { opacity:.4; font-size:var(--ork-font-size-sm); }

/* =====================================================
   DARK MODE
   ===================================================== */
html[data-theme="dark"] .ap-card-header { background:var(--ork-bg-secondary); border-bottom-color:var(--ork-border); color:var(--ork-text-muted); }
html[data-theme="dark"] .ap-field input { background:var(--ork-input-bg); border-color:var(--ork-input-border); color:var(--ork-text); }
html[data-theme="dark"] .ap-section { color:var(--ork-text-secondary); border-bottom-color:var(--ork-border); }
html[data-theme="dark"] .ap-explainer { background:var(--ork-alert-success-bg); border-color:var(--ork-alert-success-border); color:var(--ork-text-secondary); }
html[data-theme="dark"] .ap-table th { background:var(--ork-bg-secondary); border-bottom-color:var(--ork-border); color:var(--ork-text-muted); text-shadow:none; }
html[data-theme="dark"] .ap-table td { border-bottom-color:var(--ork-border); color:var(--ork-text-secondary); }
html[data-theme="dark"] .ap-table tr:hover td { background:var(--ork-bg-tertiary); }
html[data-theme="dark"] .ap-role-admin { background:var(--ork-bg-danger-soft); }
html[data-theme="dark"] .ap-del { border-color:var(--ork-line-danger); color:var(--ork-status-danger); }
html[data-theme="dark"] .ap-del:hover { background:var(--ork-wash-red); }
html[data-theme="dark"] .ap-del.ap-del-confirm { background:var(--ork-btn-danger-bg); border-color:var(--ork-btn-danger-bg); color:var(--ork-text-on-accent); }
html[data-theme="dark"] .ap-empty { color:var(--ork-text-muted); }
html[data-theme="dark"] .kn-ac-results { border-color:var(--ork-border); }
html[data-theme="dark"] .kn-ac-item { border-bottom-color:var(--ork-border); }
html[data-theme="dark"] .kn-ac-item:hover, html[data-theme="dark"] .kn-ac-item.kn-ac-focused { background:var(--ork-bg-tertiary); color:var(--ork-link-bright); }
html[data-theme="dark"] .gp-kd-tile { background:var(--ork-card-bg); border-color:var(--ork-border); color:var(--ork-text-secondary); }
html[data-theme="dark"] .gp-kd-tile:hover { border-color:var(--rp-accent); box-shadow:var(--ork-shadow-card-hover); color:var(--ork-text); }
</style>

<div class="rp-root">

	<!-- Header -->
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-shield-alt rp-header-icon"></i>
				<h1 class="rp-header-title">Global ORK Permissions</h1>
			</div>
			<div class="rp-header-scope">
				<span class="rp-scope-chip">
					<i class="fas fa-globe"></i>
					<span class="rp-scope-chip-label">Scope:</span>
					All of ORK
				</span>
			</div>
		</div>
		<div class="rp-header-actions">
			<a class="rp-btn-ghost" href="<?= UIR ?>Admin/guide#granting-and-reviewing-access" data-tip="The Administrator Guide: when to grant global admin, and the twice-yearly review">
				<i class="fas fa-book-open"></i> Granting guide
			</a>
			<a class="rp-btn-ghost" href="<?= UIR ?>Admin">
				<i class="fas fa-arrow-left"></i> Back to Admin
			</a>
		</div>
	</div>

	<!-- Add System Admin -->
	<div class="ap-card" style="margin-top:18px">
		<div class="ap-card-header">
			<i class="fas fa-plus-circle"></i>
			Grant System Administrator
		</div>
		<div class="ap-card-body">
			<div class="ap-explainer">
				<div class="ap-explainer-title"><i class="fas fa-exclamation-triangle"></i> Use sparingly</div>
				System Administrator access satisfies <strong>all</strong> authorization checks across every kingdom, park, and event — regardless of scope. Prefer granting Kingdom-level <em>Create</em> access to local admins instead.
				<div class="ap-guide-row">
					<a class="ap-guide-link" href="<?= UIR ?>Admin/guide#granting-and-reviewing-access">
						<i class="fas fa-book-open" aria-hidden="true"></i> Before granting: read <strong>Granting and reviewing access</strong>
					</a>
					<span class="ap-guide-note">and run the request by the other admins in #ork-administrative-chat.</span>
				</div>
			</div>
			<div class="ap-row">
				<div class="ap-field" style="flex:2">
					<label>Player</label>
					<div style="position:relative">
						<input type="text" id="ap-player-input" placeholder="Search by persona or username&hellip;" autocomplete="off" style="width:100%;box-sizing:border-box">
						<input type="hidden" id="ap-player-id">
						<div class="kn-ac-results" id="ap-player-results"></div>
					</div>
				</div>
				<button class="ap-btn" id="ap-add-btn" disabled>
					<i class="fas fa-plus"></i> Grant Admin
				</button>
			</div>
			<div class="ap-feedback" id="ap-feedback"></div>
		</div>
	</div>

	<!-- System Admins table -->
	<div class="ap-section">
		<i class="fas fa-user-shield"></i>
		System Administrators
		<span style="margin-left:6px;background:var(--ork-bg-danger-soft);color:var(--ork-status-danger);border-radius:var(--ork-radius-xl);padding:1px 8px;font-size:var(--ork-font-size-xs);font-weight:700"><?= count($adminAuths) ?></span>
	</div>

	<div class="rp-table-area" style="margin-bottom:0;border-radius:var(--ork-radius-lg)">
		<?php if (count($adminAuths) > 0): ?>
		<table class="ap-table" id="ap-admin-table">
			<thead>
				<tr>
					<th>Person</th>
					<th data-sorter="false">Role</th>
					<th title="Last activity on the ORK (any signed-in page or app request), to the day">Last Seen</th>
					<th>Last Credit</th>
					<th>Last Modified</th>
					<th data-sorter="false"></th>
				</tr>
			</thead>
			<tbody id="ap-admin-tbody">
				<?php foreach ($adminAuths as $a): ?>
				<tr id="ap-row-<?= (int)$a['AuthorizationId'] ?>">
					<td>
						<a href="<?= UIR ?>Player/profile/<?= (int)$a['MundaneId'] ?>" style="font-weight:700;color:inherit;text-decoration:none" onmouseover="this.style.textDecoration='underline'" onmouseout="this.style.textDecoration='none'">
							<?= !empty($a['Persona']) ? htmlspecialchars($a['Persona']) : '<span style="color:var(--rp-text-hint);font-style:italic">(No Persona)</span>' ?>
						</a>
						<?php if (!empty($a['GivenName']) || !empty($a['Surname'])): ?>
							<span style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm)"> — <?= htmlspecialchars(trim($a['GivenName'] . ' ' . $a['Surname'])) ?></span>
						<?php endif; ?>
						<?php if (!empty($a['UserName'])): ?>
							<div style="font-size:var(--ork-font-size-xs);color:var(--rp-text-hint)"><?= htmlspecialchars($a['UserName']) ?></div>
						<?php endif; ?>
					</td>
					<td><span class="ap-role ap-role-admin">Administrator</span></td>
					<td style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm);white-space:nowrap" data-sort="<?= !empty($a['LastLogin'])  ? date('Y-m-d', strtotime($a['LastLogin']))  : '0000-00-00' ?>">
						<?= !empty($a['LastLogin']) ? date('M j, Y', strtotime($a['LastLogin'])) : '—' ?>
					</td>
					<td style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm);white-space:nowrap" data-sort="<?= !empty($a['LastCredit']) ? date('Y-m-d', strtotime($a['LastCredit'])) : '0000-00-00' ?>">
						<?= !empty($a['LastCredit']) ? date('M j, Y', strtotime($a['LastCredit'])) : '—' ?>
					</td>
					<td style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm);white-space:nowrap" data-sort="<?= !empty($a['Modified'])   ? date('Y-m-d', strtotime($a['Modified']))   : '0000-00-00' ?>">
						<?= !empty($a['Modified']) ? date('M j, Y', strtotime($a['Modified'])) : '—' ?>
					</td>
					<td style="text-align:right">
						<button class="ap-del" data-id="<?= (int)$a['AuthorizationId'] ?>">Revoke</button>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php else: ?>
		<div class="ap-empty" id="ap-admin-empty">
			<i class="fas fa-user-shield"></i>
			No system administrators found.
		</div>
		<?php endif; ?>
	</div>

	<!-- Kingdom permissions links -->
	<div class="ap-section" style="margin-top:32px">
		<i class="fas fa-chess-rook"></i>
		Kingdom Permissions
	</div>
	<p style="font-size:var(--ork-font-size-base);color:var(--ork-text-on-ground);margin:0 0 12px">Manage roles &amp; grants for each kingdom and its parks.</p>

	<div class="gp-kd-grid">
		<?php foreach ($kingdoms as $k): ?>
		<a class="gp-kd-tile" href="<?= UIR ?>Admin/permissions/Kingdom/<?= (int)$k['KingdomId'] ?>">
			<?= htmlspecialchars($k['KingdomName']) ?>
			<i class="fas fa-chevron-right"></i>
		</a>
		<?php endforeach; ?>
	</div>

</div><!-- /.rp-root -->

<script>
(function ($) {
	var AJAX_BASE = <?= json_encode($ajaxBase) ?>;

	function apEsc(s) { return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

	// ── Autocomplete ─────────────────────────────────────────────
	var apResults = document.getElementById('ap-player-results');
	var apTimer   = null;

	function apClose() { apResults.classList.remove('kn-ac-open'); apResults.innerHTML = ''; }

	function apOpen(items) {
		if (!items.length) { apClose(); return; }
		apResults.innerHTML = items.map(function (p) {
			return '<div class="kn-ac-item" tabindex="-1" data-id="' + p.MundaneId
				+ '" data-name="' + encodeURIComponent(p.Persona) + '">'
				+ apEsc(p.Persona)
				+ ' <span style="color:var(--ork-text-hint);font-size:var(--ork-font-size-xs)">(' + apEsc((p.KAbbr||'') + ':' + (p.PAbbr||'')) + ')</span></div>';
		}).join('');
		apResults.classList.add('kn-ac-open');
	}

	document.getElementById('ap-player-input').addEventListener('input', function () {
		var term = this.value.trim();
		document.getElementById('ap-player-id').value = '';
		document.getElementById('ap-add-btn').disabled = true;
		if (term.length < 2) { apClose(); return; }
		clearTimeout(apTimer);
		apTimer = setTimeout(function () {
			$.getJSON(AJAX_BASE + 'playersearch&q=' + encodeURIComponent(term), function (data) {
				apOpen(data || []);
			}).fail(apClose);
		}, 220);
	});

	apResults.addEventListener('click', function (e) {
		var item = e.target.closest('.kn-ac-item[data-id]');
		if (!item) return;
		document.getElementById('ap-player-input').value = decodeURIComponent(item.dataset.name);
		document.getElementById('ap-player-id').value    = item.dataset.id;
		document.getElementById('ap-add-btn').disabled   = false;
		apClose();
	});

	document.addEventListener('click', function (e) {
		if (!e.target.closest('#ap-player-input, #ap-player-results')) apClose();
	});

	// ── Add ──────────────────────────────────────────────────────
	function showFb(msg, ok) {
		$('#ap-feedback').text(msg).removeClass('ok err').addClass(ok ? 'ok' : 'err').show();
	}

	$('#ap-add-btn').on('click', function () {
		var btn = this;
		var mid = $('#ap-player-id').val();
		if (!mid) { showFb('Select a player first.', false); return; }

		$(btn).prop('disabled', true);
		$.post(AJAX_BASE + 'addauth', { MundaneId: mid }, function (r) {
			if (r && r.status === 0) {
				showFb('Administrator access granted.', true);
				$('#ap-player-input').val('');
				$('#ap-player-id').val('');

				var persona    = r.persona ? $('<div>').text(r.persona).html() : '<span style="color:var(--rp-text-hint);font-style:italic">(No Persona)</span>';
				var profileUrl = <?= json_encode(UIR) ?> + 'Player/profile/' + r.mundaneId;
				var today   = new Date().toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'});
				var row = '<tr id="ap-row-' + r.authId + '">'
					+ '<td><a href="' + profileUrl + '" style="font-weight:700;color:inherit;text-decoration:none" onmouseover="this.style.textDecoration=\'underline\';" onmouseout="this.style.textDecoration=\'none\'">' + persona + '</a></td>'
					+ '<td><span class="ap-role ap-role-admin">Administrator</span></td>'
					+ '<td style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm);white-space:nowrap">—</td>'
					+ '<td style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm);white-space:nowrap">—</td>'
					+ '<td style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm);white-space:nowrap">' + today + '</td>'
					+ '<td style="text-align:right"><button class="ap-del" data-id="' + r.authId + '">Revoke</button></td>'
					+ '</tr>';

				var $empty = $('#ap-admin-empty');
				if ($empty.length) {
					$empty.replaceWith(
						'<table class="ap-table" id="ap-admin-table">'
						+ '<thead><tr><th>Person</th><th>Role</th><th title="Last activity on the ORK (any signed-in page or app request), to the day">Last Seen</th><th>Last Credit</th><th>Last Modified</th><th></th></tr></thead>'
						+ '<tbody id="ap-admin-tbody"></tbody></table>'
					);
				}
				$('#ap-admin-tbody').append(row);
				bindDelete($('#ap-admin-tbody tr:last-child .ap-del')[0]);
				$(btn).prop('disabled', false);
			} else {
				$(btn).prop('disabled', false);
				showFb((r && r.error) ? r.error : 'Failed to grant access.', false);
			}
		}, 'json').fail(function () {
			$(btn).prop('disabled', false);
			showFb('Request failed. Try again.', false);
		});
	});

	// ── Delete ────────────────────────────────────────────────────
	function bindDelete(btn) {
		$(btn).on('click', function () {
			var $btn = $(this);
			if (!$btn.hasClass('ap-del-confirm')) {
				$btn.addClass('ap-del-confirm').text('Confirm?');
				$btn[0]._t = setTimeout(function () { $btn.removeClass('ap-del-confirm').text('Revoke'); }, 3000);
				return;
			}
			clearTimeout($btn[0]._t);
			$btn.prop('disabled', true).text('…');
			$.post(AJAX_BASE + 'removeauth', { AuthorizationId: $btn.data('id') }, function (r) {
				if (r && r.status === 0) {
					$('#ap-row-' + $btn.data('id')).remove();
				} else {
					$btn.prop('disabled', false).removeClass('ap-del-confirm').text('Revoke');
					alert((r && r.error) ? r.error : 'Failed to revoke access.');
				}
			}, 'json').fail(function () {
				$btn.prop('disabled', false).removeClass('ap-del-confirm').text('Revoke');
				alert('Request failed. Try again.');
			});
		});
	}

	$('.ap-del').each(function () { bindDelete(this); });

	// ── Sortable table ───────────────────────────────────────────
	if ($('#ap-admin-table').length) {
		$('#ap-admin-table').tablesorter({
			headerTemplate: '{content}',
			textExtraction: function (node) {
				return node.getAttribute('data-sort') || node.textContent || node.innerText || '';
			}
		});
	}

}(jQuery));
</script>
