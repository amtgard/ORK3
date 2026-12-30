<?php
	$type       = $PermType      ?? 'Kingdom';
	$entityId   = (int)($PermId  ?? 0);
	$entityName = $PermName      ?? '';
	$entityUrl  = $PermUrl       ?? (UIR . ($type === 'Kingdom' ? 'Kingdom/profile/' : 'Park/profile/') . $entityId);
	$auths      = is_array($PermAuths)     ? $PermAuths     : [];
	$parkAuths  = is_array($PermParkAuths) ? $PermParkAuths : [];
	$ajaxBaseMap = [
		'Kingdom' => UIR . 'KingdomAjax/kingdom/' . $entityId . '/',
		'Park'    => UIR . 'ParkAjax/park/'        . $entityId . '/',
		'Event'   => UIR . 'EventAjax/auth/'       . $entityId . '/',
	];
	$ajaxBase      = $ajaxBaseMap[$type] ?? $ajaxBaseMap['Park'];
	$canGrantAdmin = !empty($PermCanGrantAdmin);

	$eventCreator            = $PermEventCreator            ?? null;
	$inheritedParkAuths      = is_array($PermInheritedParkAuths)    ? $PermInheritedParkAuths    : [];
	$inheritedKingdomAuths   = is_array($PermInheritedKingdomAuths) ? $PermInheritedKingdomAuths : [];
	$inheritedParkName       = $PermInheritedParkName    ?? '';
	$inheritedKingdomName    = $PermInheritedKingdomName ?? '';

	// Group park auths by park name for rendering
	$parkAuthsByPark = [];
	foreach ($parkAuths as $a) {
		$parkAuthsByPark[$a['ParkName']][] = $a;
	}
	ksort($parkAuthsByPark);
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?=filemtime(__DIR__.'/style/reports.css')?>">

<style>
/* Green accent override */
.rp-root { --rp-accent-dark: #1a3d2b; --rp-accent: #276749; --rp-accent-mid: #38a169; }

/* Add-permission card */
.ap-card { background:var(--ork-card-bg); border:1px solid var(--ork-border); border-radius:var(--ork-radius-lg); margin-bottom:20px; box-shadow:var(--ork-shadow-card); }
.ap-card-header { border-radius:var(--ork-radius-lg) var(--ork-radius-lg) 0 0; }
.ap-card-header { background:var(--rp-bg-light); border-bottom:1px solid var(--rp-divider); padding:9px 16px; font-size:var(--ork-font-size-xs); font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--rp-text-muted); display:flex; align-items:center; gap:7px; }
.ap-card-body { padding:16px 18px; }
.ap-row { display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap; }
.ap-field { display:flex; flex-direction:column; gap:5px; flex:1; min-width:180px; }
.ap-field label { font-size:var(--ork-font-size-xs); font-weight:700; color:var(--rp-text-muted); text-transform:uppercase; letter-spacing:.05em; }
.ap-field input,
.ap-field select { height:34px; border:1px solid var(--ork-input-border); border-radius:var(--ork-radius-md); padding:0 10px; font-size:var(--ork-font-size-base); color:var(--rp-text); background:var(--ork-input-bg); width:100%; box-sizing:border-box; font-family:inherit; }
.ap-field input:focus,
.ap-field select:focus { outline:none; border-color:var(--rp-accent-mid); box-shadow:var(--ork-shadow-focus-green); background:var(--ork-card-bg); }
.ap-btn { height:34px; padding:0 18px; border-radius:var(--ork-radius-md); font-size:var(--ork-font-size-base); font-weight:600; cursor:pointer; border:none; display:inline-flex; align-items:center; gap:6px; white-space:nowrap; background:var(--rp-accent); color:var(--ork-text-on-accent); font-family:inherit; }
.ap-btn:hover { background:var(--rp-accent-dark); }
.ap-btn:disabled { opacity:.5; cursor:not-allowed; }
.ap-feedback { font-size:var(--ork-font-size-base); font-weight:600; margin-top:10px; display:none; }
.ap-feedback.ok  { color:var(--rp-accent); }
.ap-feedback.err { color:var(--ork-red-danger); }

/* Section headers between tables */
.ap-section { font-size:var(--ork-font-size-base); font-weight:700; color:var(--rp-text-body); margin:24px 0 10px; display:flex; align-items:center; gap:7px; padding-bottom:7px; border-bottom:1px solid var(--rp-border); }
.ap-section i { color:var(--rp-text-muted); }

/* Explainer box */
.ap-explainer { background:#f0faf4; border:1px solid #c6e8d4; border-radius:var(--ork-radius-lg); padding:14px 16px; margin-bottom:14px; font-size:var(--ork-font-size-base); color:var(--rp-text-body); }
.ap-explainer-title { font-size:var(--ork-font-size-xs); font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:#276749; margin-bottom:10px; display:flex; align-items:center; gap:6px; }
.ap-roles { display:flex; gap:10px; flex-wrap:wrap; }
.ap-role-block { flex:1; min-width:160px; background:var(--ork-card-bg); border:1px solid var(--ork-line-success); border-radius:var(--ork-radius-md); padding:10px 12px; }
.ap-role-block-title { display:flex; align-items:center; gap:7px; margin-bottom:6px; }
.ap-role-block ul { margin:0; padding-left:16px; font-size:var(--ork-font-size-sm); color:var(--rp-text-muted); line-height:1.6; }
.ap-role-block ul li { margin-bottom:1px; }

/* Park group header row inside second table */
.ap-park-row td { background:var(--rp-bg-light); font-size:var(--ork-font-size-xs); font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--rp-text-muted); padding:6px 10px; border-bottom:1px solid var(--rp-divider); }

/* Shared table styles */
.ap-table { width:100%; border-collapse:collapse; font-size:var(--ork-font-size-base); }
.ap-table th { background:var(--rp-bg-light); border-bottom:2px solid var(--rp-divider); padding:8px 10px; text-align:left; font-size:var(--ork-font-size-xs); font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:var(--rp-text-muted); white-space:nowrap; }
.ap-table th:last-child { text-align:right; }
.ap-table td { padding:10px 10px; border-bottom:1px solid var(--ork-divider); vertical-align:middle; color:var(--rp-text); }
.ap-table tr:last-child td { border-bottom:none; }
.ap-table tr:hover td { background:var(--ork-bg-secondary); }

/* Role badges */
.ap-role { display:inline-block; padding:2px 8px; border-radius:var(--ork-radius-xl); font-size:var(--ork-font-size-xs); font-weight:700; letter-spacing:.04em; text-transform:uppercase; }
.ap-role-create { background:#ebf8f3; color:#276749; }
.ap-role-edit   { background:#ebf4ff; color:#2b6cb0; }
.ap-role-admin  { background:#fff5f5; color:#c53030; }

/* Officer role pill */
.ap-officer { display:inline-block; padding:2px 7px; border-radius:var(--ork-radius-xl); font-size:var(--ork-font-size-2xs); font-weight:600; background:var(--ork-badge-orange-bg); color:var(--ork-badge-yellow-text); letter-spacing:.03em; margin-left:5px; }
/* Direct-grant pill: same geometry as ap-officer, muted palette */
.ap-direct  { display:inline-block; padding:2px 7px; border-radius:var(--ork-radius-xl); font-size:var(--ork-font-size-2xs); font-weight:600; background:var(--ork-bg-tertiary); color:var(--ork-text-secondary); letter-spacing:.03em; margin-left:5px; font-style:italic; }
/* Direct-grant pill when redundant (mundane also has an officer-derived grant in this scope) */
.ap-direct.ap-direct-redundant { background:var(--ork-alert-warning-bg); color:var(--ork-text-warn); }
.ap-redundant-hint { display:block; margin-top:3px; font-size:var(--ork-font-size-xs); color:var(--ork-text-warn); font-style:italic; }

/* Delete button */
.ap-del { background:none; border:1px solid var(--ork-line-danger-soft); color:var(--ork-red-danger); border-radius:var(--ork-radius-sm); padding:3px 10px; font-size:var(--ork-font-size-sm); cursor:pointer; font-family:inherit; }
.ap-del:hover { background:var(--ork-alert-danger-bg); }
.ap-del.ap-del-confirm { background:var(--ork-red-danger); color:var(--ork-text-on-accent); border-color:var(--ork-red-danger); }

/* Empty states */
.ap-empty { padding:28px; text-align:center; color:var(--rp-text-hint); font-size:var(--ork-font-size-base); }
.ap-empty i { font-size:var(--ork-font-size-3xl); display:block; margin-bottom:8px; opacity:.4; }

.kn-ac-results { position:absolute; top:100%; left:0; right:0; z-index:9999; margin-top:4px; border:1px solid var(--ork-input-border); border-radius:var(--ork-radius-md); background:var(--ork-card-bg); box-shadow:var(--ork-shadow-dropdown); max-height:220px; overflow-y:auto; display:none; }
.kn-ac-results.kn-ac-open { display:block; }
.kn-ac-item { padding:8px 12px; font-size:var(--ork-font-size-base); cursor:pointer; color:var(--ork-text); border-bottom:1px solid var(--ork-divider); outline:none; }
.kn-ac-item:last-child { border-bottom:none; }
.kn-ac-item:hover, .kn-ac-item:focus, .kn-ac-item.kn-ac-focused { background:var(--ork-alert-info-bg); color:var(--ork-text-info); outline:none; }

html[data-theme="dark"] .kn-ac-results { background:var(--ork-card-bg); border-color:var(--ork-border); box-shadow:var(--ork-shadow-dropdown); }
html[data-theme="dark"] .kn-ac-item { color:var(--ork-text); border-bottom-color:var(--ork-border); }
html[data-theme="dark"] .kn-ac-item:hover,
html[data-theme="dark"] .kn-ac-item:focus,
html[data-theme="dark"] .kn-ac-item.kn-ac-focused { background:var(--ork-bg-tertiary); color:var(--ork-link-bright); outline:none; }

html[data-theme="dark"] .ap-card { background:var(--ork-card-bg); border-color:var(--ork-border); }
html[data-theme="dark"] .ap-field input,
html[data-theme="dark"] .ap-field select { background:var(--ork-input-bg); border-color:var(--ork-input-border); color:var(--ork-text); }
html[data-theme="dark"] .ap-table td { color:var(--ork-text-secondary); border-bottom-color:var(--ork-border); }
html[data-theme="dark"] .ap-table tr:hover td { background:var(--ork-bg-tertiary); }
html[data-theme="dark"] .ap-role-block { background:var(--ork-bg-secondary); border-color:var(--ork-border); }
html[data-theme="dark"] .ap-explainer { background:rgba(56,161,105,0.1); border-color:rgba(56,161,105,0.3); color:var(--ork-text-secondary); }
html[data-theme="dark"] .ap-del { border-color:rgba(197,48,48,0.4); color:var(--ork-status-danger); }
html[data-theme="dark"] .ap-del:hover { background:rgba(197,48,48,0.15); }
html[data-theme="dark"] .ap-del.ap-del-confirm { background:var(--ork-btn-danger-bg); border-color:var(--ork-btn-danger-bg); color:var(--ork-text-on-accent); }

</style>

<div class="rp-root">

	<!-- Header -->
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-user-shield rp-header-icon"></i>
				<h1 class="rp-header-title">Roles &amp; Permissions</h1>
			</div>
			<div class="rp-header-scope">
				<a class="rp-scope-chip" href="<?= htmlspecialchars($entityUrl) ?>">
					<?php $scopeIcon = $type === 'Kingdom' ? 'chess-rook' : ($type === 'Event' ? 'calendar-alt' : 'tree'); ?>
					<i class="fas fa-<?= $scopeIcon ?>"></i>
					<span class="rp-scope-chip-label">Scope:</span>
					<?= htmlspecialchars($entityName) ?>
				</a>
			</div>
		</div>
		<div class="rp-header-actions">
			<a class="rp-btn-ghost" href="<?= htmlspecialchars($entityUrl) ?>">
				<i class="fas fa-arrow-left"></i> Back to <?= htmlspecialchars($type) ?>
			</a>
		</div>
	</div>

	<!-- Add Permission -->
	<div class="ap-card" style="margin-top:18px">
		<div class="ap-card-header">
			<i class="fas fa-plus-circle"></i>
			Add <?= htmlspecialchars($type) ?>-Level Permission
		</div>
		<div class="ap-card-body">
			<div class="ap-row">
				<div class="ap-field" style="flex:2">
					<label>Player</label>
					<div style="position:relative">
						<input type="text" id="ap-player-input" placeholder="Search by persona or username&hellip;" autocomplete="off">
						<input type="hidden" id="ap-player-id">
						<div class="kn-ac-results" id="ap-player-results"></div>
					</div>
				</div>
				<div class="ap-field" style="flex:1;min-width:140px">
					<label>Role</label>
					<select id="ap-role-select">
						<option value="create">Create</option>
						<option value="edit">Edit</option>
					</select>
				</div>
				<button class="ap-btn" id="ap-add-btn" disabled>
					<i class="fas fa-plus"></i> Add
				</button>
			</div>
			<div class="ap-feedback" id="ap-feedback"></div>
		</div>
	</div>

	<!-- ── Table 1: Kingdom-level grants ─────────────────────── -->
	<div class="ap-section">
		<i class="fas fa-chess-rook"></i>
		<?= htmlspecialchars($entityName) ?> <?= htmlspecialchars($type) ?>-Level Permissions
	</div>

	<div class="ap-explainer">
		<div class="ap-explainer-title"><i class="fas fa-info-circle"></i> What <?= htmlspecialchars($type) ?>-level access controls</div>
		<div class="ap-roles">
			<div class="ap-role-block">
				<div class="ap-role-block-title"><span class="ap-role ap-role-create">Create</span></div>
				<ul>
					<?php if ($type === 'Kingdom'): ?>
					<li>Edit kingdom name, heraldry &amp; settings</li>
					<li>Set and vacate officer roles (Monarch, Regent, etc.)</li>
					<li>Add and edit parks within the kingdom</li>
					<li>Manage kingdom-level awards and park titles</li>
					<li>Track kingdom-wide attendance</li>
					<li>Grant and revoke permissions for others</li>
					<li>Inherits all park-level access within the kingdom</li>
					<?php elseif ($type === 'Event'): ?>
					<li>Add and remove event attendance</li>
					<li>Manage RSVPs</li>
					<li>Grant and revoke event-level permissions for others</li>
					<?php else: ?>
					<li>Edit park name, heraldry, schedule &amp; settings</li>
					<li>Set and vacate officer roles at the park</li>
					<li>Add, move, and merge players within the park</li>
					<li>Add and manage park events</li>
					<li>Enter awards and manage award recommendations</li>
					<li>Track park attendance</li>
					<li>Edit player records within the park</li>
					<li>Grant and revoke park-level permissions for others</li>
					<?php endif; ?>
				</ul>
			</div>
			<div class="ap-role-block">
				<div class="ap-role-block-title"><span class="ap-role ap-role-edit">Edit</span></div>
				<ul>
					<?php if ($type === 'Kingdom'): ?>
					<li>Track kingdom attendance (add and remove)</li>
					<li>Track kingdom event attendance (add and remove)</li>
					<li>Edit player records within the kingdom</li>
					<li>Cannot manage kingdom settings, events, awards, or grant permissions</li>
					<?php elseif ($type === 'Event'): ?>
					<li>Add and remove event attendance</li>
					<li>Manage RSVPs</li>
					<li>Cannot edit event details, heraldry, or grant permissions</li>
					<?php else: ?>
					<li>Track park attendance (add and remove)</li>
					<li>Track park event attendance (add and remove)</li>
					<li>Edit player records within the park</li>
					<li>Cannot manage park settings, events, awards, or grant permissions</li>
					<?php endif; ?>
				</ul>
			</div>
		</div>
		<?php if ($type === 'Kingdom'): ?>
		<p style="margin:10px 0 0;font-size:var(--ork-font-size-sm);color:var(--rp-text-muted)"><i class="fas fa-level-up-alt" style="margin-right:4px"></i><strong>Cascade:</strong> Kingdom Create/Edit access automatically satisfies the same check at any park within the kingdom — no separate park grant needed.</p>
		<?php endif; ?>
	</div>

	<?php if ($type === 'Event'): ?>
	<!-- ── Inherited Access (Event) ──────────────────────────── -->
	<div class="ap-section" style="margin-top:24px">
		<i class="fas fa-sitemap"></i> Inherited Access
	</div>
	<div class="ap-explainer" style="margin-bottom:16px">
		<div class="ap-explainer-title"><i class="fas fa-info-circle"></i> Who can manage this event without an explicit grant</div>
		<p style="margin:0 0 8px;font-size:var(--ork-font-size-base);color:var(--rp-text-body)">These people already have access through the event&rsquo;s parent park or kingdom. You do not need to add them here.</p>
	</div>
	<div class="rp-table-area" style="margin-bottom:24px;border-radius:var(--ork-radius-lg)">
		<table class="ap-table">
			<thead>
				<tr>
					<th>Person</th>
					<th>Access Via</th>
					<th>Role</th>
					<th>Officer</th>
				</tr>
			</thead>
			<tbody>
				<?php if ($eventCreator): ?>
				<tr>
					<td>
						<strong><a href="<?= UIR ?>Player/profile/<?= (int)$eventCreator['MundaneId'] ?>" style="color:inherit;text-decoration:none"><?= htmlspecialchars($eventCreator['Persona']) ?></a></strong>
						<?php if (!empty($eventCreator['GivenName']) || !empty($eventCreator['Surname'])): ?>
							<span style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm)"> — <?= htmlspecialchars(trim($eventCreator['GivenName'] . ' ' . $eventCreator['Surname'])) ?></span>
						<?php endif; ?>
					</td>
					<td style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm)"><i class="fas fa-star" style="color:var(--ork-star);margin-right:4px"></i>Event Creator</td>
					<td><span class="ap-role ap-role-create">Full Access</span></td>
					<td>—</td>
				</tr>
				<?php endif; ?>
				<?php foreach ($inheritedParkAuths as $a): ?>
				<tr>
					<td>
						<?php if ((int)$a['MundaneId'] > 0): ?>
						<strong><a href="<?= UIR ?>Player/profile/<?= (int)$a['MundaneId'] ?>" style="color:inherit;text-decoration:none"><?= htmlspecialchars($a['Persona']) ?></a></strong>
						<?php if (!empty($a['GivenName']) || !empty($a['Surname'])): ?>
							<span style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm)"> — <?= htmlspecialchars(trim($a['GivenName'] . ' ' . $a['Surname'])) ?></span>
						<?php endif; ?>
						<?php else: ?>
						<span style="color:var(--rp-text-hint);font-style:italic">(Vacant)</span>
						<?php endif; ?>
					</td>
					<td style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm)"><i class="fas fa-tree" style="margin-right:4px"></i><?= htmlspecialchars($inheritedParkName) ?> (Park)</td>
					<td><span class="ap-role ap-role-<?= htmlspecialchars($a['Role']) ?>"><?= htmlspecialchars(ucfirst($a['Role'])) ?></span></td>
					<td>
						<?php if (!empty($a['OfficerRole'])): ?>
							<span class="ap-officer"><?= htmlspecialchars($a['OfficerRole']) ?></span>
						<?php else: ?>—<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
				<?php foreach ($inheritedKingdomAuths as $a): ?>
				<tr>
					<td>
						<?php if ((int)$a['MundaneId'] > 0): ?>
						<strong><a href="<?= UIR ?>Player/profile/<?= (int)$a['MundaneId'] ?>" style="color:inherit;text-decoration:none"><?= htmlspecialchars($a['Persona']) ?></a></strong>
						<?php if (!empty($a['GivenName']) || !empty($a['Surname'])): ?>
							<span style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm)"> — <?= htmlspecialchars(trim($a['GivenName'] . ' ' . $a['Surname'])) ?></span>
						<?php endif; ?>
						<?php else: ?>
						<span style="color:var(--rp-text-hint);font-style:italic">(Vacant)</span>
						<?php endif; ?>
					</td>
					<td style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm)"><i class="fas fa-chess-rook" style="margin-right:4px"></i><?= htmlspecialchars($inheritedKingdomName) ?> (Kingdom)</td>
					<td><span class="ap-role ap-role-<?= htmlspecialchars($a['Role']) ?>"><?= htmlspecialchars(ucfirst($a['Role'])) ?></span></td>
					<td>
						<?php if (!empty($a['OfficerRole'])): ?>
							<span class="ap-officer"><?= htmlspecialchars($a['OfficerRole']) ?></span>
						<?php else: ?>—<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
				<?php if (!$eventCreator && !$inheritedParkAuths && !$inheritedKingdomAuths): ?>
				<tr><td colspan="4" style="color:var(--rp-text-hint);font-size:var(--ork-font-size-base);padding:14px 10px">No inherited access found.</td></tr>
				<?php endif; ?>
			</tbody>
		</table>
	</div>

	<div class="ap-section">
		<i class="fas fa-key"></i> Event-Specific Grants
	</div>
	<?php endif; ?>

	<div class="rp-table-area" style="margin-bottom:0;border-radius:8px 8px <?= ($type === 'Kingdom' && count($parkAuthsByPark)) ? '0 0' : '8px 8px' ?>">
		<?php if (count($auths) > 0): ?>
		<table class="ap-table" id="ap-kingdom-table">
			<thead>
				<tr>
					<th>Person</th>
					<th>Role</th>
					<th>Officer</th>
					<th>Last Modified</th>
					<?php if ($type !== 'Kingdom'): ?><th></th><?php endif; ?>
					<th></th>
				</tr>
			</thead>
			<tbody id="ap-kingdom-tbody">
				<?php
				// Pre-pass: collect mundane_ids that have an officer-derived grant
				// in this scope, so we can flag manual grants on the same mundane
				// as redundant (the officer grant already confers the same powers).
				$_officerHolders = [];
				foreach ($auths as $_pa) {
					if (!empty($_pa['OfficerId']) && (int)$_pa['MundaneId'] > 0) {
						$_officerHolders[(int)$_pa['MundaneId']] = true;
					}
				}
				?>
				<?php foreach ($auths as $a): ?>
				<tr id="ap-row-<?= (int)$a['AuthorizationId'] ?>">
					<td>
						<?php if ((int)$a['MundaneId'] > 0): ?>
						<strong><a href="<?= UIR ?>Player/profile/<?= (int)$a['MundaneId'] ?>" style="color:inherit;text-decoration:none"><?= htmlspecialchars($a['Persona']) ?></a></strong>
						<?php if (!empty($a['GivenName']) || !empty($a['Surname'])): ?>
							<span style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm)"> — <?= htmlspecialchars(trim($a['GivenName'] . ' ' . $a['Surname'])) ?></span>
						<?php endif; ?>
						<?php if (!empty($a['UserName'])): ?>
							<div style="font-size:var(--ork-font-size-xs);color:var(--rp-text-hint)"><?= htmlspecialchars($a['UserName']) ?></div>
						<?php endif; ?>
						<?php else: ?>
						<span style="color:var(--rp-text-hint);font-style:italic">(Vacant)</span>
						<?php endif; ?>
					</td>
					<td><span class="ap-role ap-role-<?= htmlspecialchars($a['Role']) ?>"><?= htmlspecialchars(ucfirst($a['Role'])) ?></span></td>
					<td>
						<?php if (!empty($a['OfficerRole'])): ?>
							<span class="ap-officer"><?= htmlspecialchars($a['OfficerRole']) ?></span>
						<?php else:
							$_redundant = !empty($_officerHolders[(int)$a['MundaneId']]); ?>
							<span class="ap-direct<?= $_redundant ? ' ap-direct-redundant' : '' ?>" title="<?= $_redundant ? 'This player already has an officer-derived grant in the same scope. Removing this manual grant is safe — the officer grant will continue to confer the same access.' : 'Granted access directly, not through an officer position. The original grantor is not tracked.' ?>">Manually Added<?= $_redundant ? ' (redundant)' : '' ?></span>
							<?php if ($_redundant): ?>
								<span class="ap-redundant-hint">Officer grant covers this — safe to remove</span>
							<?php endif; ?>
						<?php endif; ?>
					</td>
					<td style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm);white-space:nowrap">
						<?= !empty($a['Modified']) ? date('M j, Y', strtotime($a['Modified'])) : '—' ?>
					</td>
					<td style="text-align:right">
						<?php if (empty($a['OfficerId'])): ?>
							<button class="ap-del" data-id="<?= (int)$a['AuthorizationId'] ?>">Remove</button>
						<?php else: ?>
							<span style="color:var(--rp-text-hint);font-size:var(--ork-font-size-xs)">via officer</span>
						<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php else: ?>
		<div class="ap-empty" id="ap-kingdom-empty">
			<i class="fas fa-user-shield"></i>
			No <?= strtolower(htmlspecialchars($type)) ?>-level permissions granted yet.
		</div>
		<?php endif; ?>
	</div>

	<?php if ($type === 'Kingdom'): ?>
	<!-- ── Table 2: Park-level grants within this kingdom ────── -->
	<div class="ap-section" style="margin-top:32px">
		<i class="fas fa-tree"></i>
		Park-Level Permissions within <?= htmlspecialchars($entityName) ?>
	</div>

	<div class="ap-explainer">
		<div class="ap-explainer-title"><i class="fas fa-info-circle"></i> What park-level access controls</div>
		<div class="ap-roles">
			<div class="ap-role-block">
				<div class="ap-role-block-title"><span class="ap-role ap-role-create">Create</span></div>
				<ul>
					<li>Edit park name, heraldry, schedule &amp; settings</li>
					<li>Set and vacate officer roles at the park</li>
					<li>Add, move, and merge players within the park</li>
					<li>Add and manage park events</li>
					<li>Enter awards and manage award recommendations</li>
					<li>Track park attendance</li>
					<li>Edit player records within the park</li>
					<li>Grant and revoke park-level permissions for others</li>
				</ul>
			</div>
			<div class="ap-role-block">
				<div class="ap-role-block-title"><span class="ap-role ap-role-edit">Edit</span></div>
				<ul>
					<li>Track park attendance (add and remove)</li>
					<li>Track park event attendance (add and remove)</li>
					<li>Edit player records within the park</li>
					<li>Cannot manage park settings, events, awards, or grant permissions</li>
				</ul>
			</div>
		</div>
		<p style="margin:10px 0 0;font-size:var(--ork-font-size-sm);color:var(--rp-text-muted)"><i class="fas fa-info-circle" style="margin-right:4px"></i>Officers listed here received their access automatically when assigned their officer role — it will be revoked when the role is vacated.</p>
	</div>

	<div class="rp-table-area" style="border-radius:var(--ork-radius-lg);padding:0">
		<?php if (count($parkAuthsByPark) > 0): ?>
		<table class="ap-table">
			<thead>
				<tr>
					<th>Person</th>
					<th>Role</th>
					<th>Officer</th>
					<th>Last Modified</th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ($parkAuthsByPark as $parkName => $entries): ?>
				<tr class="ap-park-row">
					<td colspan="5">
						<a href="<?= UIR ?>Park/profile/<?= (int)$entries[0]['ParkId'] ?>" style="color:var(--rp-text-muted);text-decoration:none;">
							<i class="fas fa-tree" style="margin-right:5px;opacity:.6"></i><?= htmlspecialchars($parkName) ?>
						</a>
					</td>
				</tr>
				<?php
				// Pre-pass for this park: which mundanes already have an officer
				// grant in this park? Manual grants on the same mundane are redundant.
				$_officerHolders = [];
				foreach ($entries as $_pa) {
					if (!empty($_pa['OfficerId']) && (int)$_pa['MundaneId'] > 0) {
						$_officerHolders[(int)$_pa['MundaneId']] = true;
					}
				}
				?>
				<?php foreach ($entries as $a): ?>
				<tr id="ap-row-<?= (int)$a['AuthorizationId'] ?>">
					<td>
						<?php if ((int)$a['MundaneId'] > 0): ?>
						<strong><a href="<?= UIR ?>Player/profile/<?= (int)$a['MundaneId'] ?>" style="color:inherit;text-decoration:none"><?= htmlspecialchars($a['Persona']) ?></a></strong>
						<?php if (!empty($a['GivenName']) || !empty($a['Surname'])): ?>
							<span style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm)"> — <?= htmlspecialchars(trim($a['GivenName'] . ' ' . $a['Surname'])) ?></span>
						<?php endif; ?>
						<?php if (!empty($a['UserName'])): ?>
							<div style="font-size:var(--ork-font-size-xs);color:var(--rp-text-hint)"><?= htmlspecialchars($a['UserName']) ?></div>
						<?php endif; ?>
						<?php else: ?>
						<span style="color:var(--rp-text-hint);font-style:italic">(Vacant)</span>
						<?php endif; ?>
					</td>
					<td><span class="ap-role ap-role-<?= htmlspecialchars($a['Role']) ?>"><?= htmlspecialchars(ucfirst($a['Role'])) ?></span></td>
					<td>
						<?php if (!empty($a['OfficerRole'])): ?>
							<span class="ap-officer"><?= htmlspecialchars($a['OfficerRole']) ?></span>
						<?php else:
							$_redundant = !empty($_officerHolders[(int)$a['MundaneId']]); ?>
							<span class="ap-direct<?= $_redundant ? ' ap-direct-redundant' : '' ?>" title="<?= $_redundant ? 'This player already has an officer-derived grant in the same scope. Removing this manual grant is safe — the officer grant will continue to confer the same access.' : 'Granted access directly, not through an officer position. The original grantor is not tracked.' ?>">Manually Added<?= $_redundant ? ' (redundant)' : '' ?></span>
							<?php if ($_redundant): ?>
								<span class="ap-redundant-hint">Officer grant covers this — safe to remove</span>
							<?php endif; ?>
						<?php endif; ?>
					</td>
					<td style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm);white-space:nowrap">
						<?= !empty($a['Modified']) ? date('M j, Y', strtotime($a['Modified'])) : '—' ?>
					</td>
					<td style="text-align:right">
						<?php if (empty($a['OfficerId'])): ?>
							<button class="ap-del" data-id="<?= (int)$a['AuthorizationId'] ?>">Remove</button>
						<?php else: ?>
							<span style="color:var(--rp-text-hint);font-size:var(--ork-font-size-xs)">via officer</span>
						<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php else: ?>
		<div class="ap-empty">
			<i class="fas fa-tree"></i>
			No park-level permissions found within this kingdom.
		</div>
		<?php endif; ?>
	</div>
	<?php endif; ?>

</div><!-- /.rp-root -->

<script>
(function ($) {
	var AJAX_BASE = <?= json_encode($ajaxBase) ?>;

	// ── Autocomplete ──────────────────────────────────────────────
	var AP_PERM_TYPE = <?= json_encode($type) ?>;
	var AP_PERM_ID   = <?= (int)$entityId ?>;
	var AP_UIR       = <?= json_encode(UIR) ?>;

	function apEsc(s) { return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

	// ── Custom autocomplete dropdown ───────────────────────────────
	var apResults = document.getElementById('ap-player-results');
	var apInput   = document.getElementById('ap-player-input');
	var apTimer   = null;
	var apSeq     = 0; // increments on each search to discard stale responses

	function apClose() { apResults.classList.remove('kn-ac-open'); apResults.innerHTML = ''; }

	function apSelect(item) {
		apInput.value = decodeURIComponent(item.dataset.name);
		document.getElementById('ap-player-id').value  = item.dataset.id;
		document.getElementById('ap-add-btn').disabled = false;
		apClose();
		apInput.focus();
	}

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

	apInput.addEventListener('input', function () {
		var term = this.value.trim();
		document.getElementById('ap-player-id').value = '';
		document.getElementById('ap-add-btn').disabled = true;
		clearTimeout(apTimer);
		if (term.length < 2) { apClose(); return; }
		var seq = ++apSeq;
		apTimer = setTimeout(function () {
			var urlA, urlB;
			if (AP_PERM_TYPE === 'Kingdom') {
				urlA = AP_UIR + 'KingdomAjax/playersearch/' + AP_PERM_ID + '&scope=own&q='     + encodeURIComponent(term);
				urlB = AP_UIR + 'KingdomAjax/playersearch/' + AP_PERM_ID + '&scope=exclude&q=' + encodeURIComponent(term);
			} else {
				urlA = AJAX_BASE + 'playersearch&scope=own&q='     + encodeURIComponent(term);
				urlB = AJAX_BASE + 'playersearch&scope=exclude&q=' + encodeURIComponent(term);
			}
			$.when($.getJSON(urlA), $.getJSON(urlB)).then(function (rA, rB) {
				if (seq !== apSeq) return; // input changed while request was in flight
				var seen = {}, items = [];
				(rA[0] || []).forEach(function (p) { if (!seen[p.MundaneId]) { seen[p.MundaneId] = true; items.push(p); } });
				(rB[0] || []).forEach(function (p) { if (!seen[p.MundaneId]) { seen[p.MundaneId] = true; items.push(p); } });
				apOpen(items.slice(0, 15));
			}).fail(function () { if (seq === apSeq) apClose(); });
		}, 220);
	});

	// Keyboard navigation from the input field
	apInput.addEventListener('keydown', function (e) {
		if (!apResults.classList.contains('kn-ac-open')) return;
		if (e.key === 'ArrowDown') {
			e.preventDefault();
			var first = apResults.querySelector('.kn-ac-item');
			if (first) first.focus();
		} else if (e.key === 'Escape') {
			apClose();
		}
	});

	// Keyboard navigation within the dropdown
	apResults.addEventListener('keydown', function (e) {
		var focused = document.activeElement;
		if (e.key === 'ArrowDown') {
			e.preventDefault();
			var next = focused.nextElementSibling;
			if (next) next.focus(); else apResults.querySelector('.kn-ac-item').focus();
		} else if (e.key === 'ArrowUp') {
			e.preventDefault();
			var prev = focused.previousElementSibling;
			if (prev) prev.focus(); else apInput.focus();
		} else if (e.key === 'Enter') {
			e.preventDefault();
			if (focused && focused.dataset.id) apSelect(focused);
		} else if (e.key === 'Escape') {
			apClose();
			apInput.focus();
		}
	});

	apResults.addEventListener('click', function (e) {
		var item = e.target.closest('.kn-ac-item[data-id]');
		if (!item) return;
		apSelect(item);
	});

	document.addEventListener('click', function (e) {
		if (!e.target.closest('#ap-player-input, #ap-player-results')) apClose();
	});

	// ── Add ───────────────────────────────────────────────────────
	function showFb(msg, ok) {
		$('#ap-feedback').text(msg).removeClass('ok err').addClass(ok ? 'ok' : 'err').show();
	}

	$('#ap-add-btn').on('click', function () {
		var btn  = this;
		var mid  = $('#ap-player-id').val();
		var role = $('#ap-role-select').val();
		if (!mid) { showFb('Select a player first.', false); return; }

		$(btn).prop('disabled', true);
		$.post(AJAX_BASE + 'addauth', { MundaneId: mid, Role: role }, function (r) {
			if (r && r.status === 0) {
				showFb('Permission added.', true);
				$('#ap-player-input').val('');
				$('#ap-player-id').val('');

				var badgeHtml = '<span class="ap-role ap-role-' + role + '">' + role.charAt(0).toUpperCase() + role.slice(1) + '</span>';
				var persona   = $('<div>').text(r.persona || '').html();
				var today     = new Date().toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'});
				var row = '<tr id="ap-row-' + r.authId + '">'
					+ '<td><strong>' + persona + '</strong></td>'
					+ '<td>' + badgeHtml + '</td>'
					+ '<td><span style="color:var(--rp-text-hint);font-size:var(--ork-font-size-sm)">—</span></td>'
					+ '<td style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm);white-space:nowrap">' + today + '</td>'
					+ '<td style="text-align:right"><button class="ap-del" data-id="' + r.authId + '">Remove</button></td>'
					+ '</tr>';

				var $empty = $('#ap-kingdom-empty');
				if ($empty.length) {
					$empty.replaceWith(
						'<table class="ap-table" id="ap-kingdom-table">'
						+ '<thead><tr><th>Person</th><th>Role</th><th>Officer</th><th>Last Modified</th><th></th></tr></thead>'
						+ '<tbody id="ap-kingdom-tbody"></tbody></table>'
					);
				}
				$('#ap-kingdom-tbody').append(row);
				bindDelete($('#ap-kingdom-tbody tr:last-child .ap-del')[0]);
				$(btn).prop('disabled', false);
			} else {
				$(btn).prop('disabled', false);
				showFb((r && r.error) ? r.error : 'Failed to add permission.', false);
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
				$btn[0]._t = setTimeout(function () { $btn.removeClass('ap-del-confirm').text('Remove'); }, 3000);
				return;
			}
			clearTimeout($btn[0]._t);
			$btn.prop('disabled', true).text('…');
			$.post(AJAX_BASE + 'removeauth', { AuthorizationId: $btn.data('id') }, function (r) {
				if (r && r.status === 0) {
					$('#ap-row-' + $btn.data('id')).remove();
				} else {
					$btn.prop('disabled', false).removeClass('ap-del-confirm').text('Remove');
					alert((r && r.error) ? r.error : 'Failed to remove permission.');
				}
			}, 'json').fail(function () {
				$btn.prop('disabled', false).removeClass('ap-del-confirm').text('Remove');
				alert('Request failed. Try again.');
			});
		});
	}

	$('.ap-del').each(function () { bindDelete(this); });

}(jQuery));
</script>
