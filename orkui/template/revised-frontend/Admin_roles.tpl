<?php
/* Deputies and Other Officers: everyone who can do something in a kingdom or at a park,
   and the forms that change it. Data from Controller_Admin::roles(). Three views in one
   page, picked by the address (#give, #role), so Back and links from elsewhere work. */
include __DIR__ . '/partials/_access_words.tpl';

$h       = static fn ($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE);
$atPark  = $AcScopeType === 'park';
$place   = (string)$AcName;
$org     = $atPark ? 'park' : strtolower($AcEntityLabel);
$whole   = $atPark ? $place : 'Whole ' . $org;
$guide   = UIR . 'Admin/permissionsgrid/' . ucfirst($AcScopeType) . '/' . (int)$AcScopeId;
$console = UIR . 'Admin/' . $AcScopeType . '/' . (int)$AcScopeId;

$words = static fn (int $roleId, bool $park): string => isset($AcRoles[$roleId]) ? $acRoleWords($AcRoles[$roleId], $park) : '';

/* What one line of a person's access is called and means. */
$itemText = static function (array $item, bool $park) use ($words, $AcRoles): array {
	if ($item['Kind'] === 'direct') {
		return [$item['Label'], $item['Level'] === 'edit' ? 'Everything except giving other people access. Can remove officers, merge players, and change records, details and settings' : ($park ? 'Everything at the park' : 'Everything in the kingdom')];
	}
	$desc = $words((int)$item['RoleId'], $park);
	if ($item['Kind'] === 'role' && !empty($AcRoles[(int)$item['RoleId']]['IsOffice'])) {
		return [$item['Label'] . ' access', trim($desc . '. Not on the officer list.', '. ') . '.'];
	}
	if (!empty($item['ExpiresAt'])) {
		$desc .= ($desc !== '' ? '. ' : '') . 'Until ' . date('M j, Y', strtotime($item['ExpiresAt']));
	}
	return [$item['Label'], $desc];
};

$choice = static function (array $r) use ($h, $acRoleWords, $atPark): string {
	return '<label class="ac-choice"><input type="radio" name="ac-role" value="' . (int)$r['RoleId'] . '"><span><strong>' . $h($r['DisplayName'])
		. '</strong><span class="ac-muted" data-desc>' . $h($acRoleWords($r, $atPark)) . '</span></span></label>';
};
$giveable = array_filter($AcRoles, static fn ($r) => $r['Grantable']);
$crownRoles = array_filter($giveable, static fn ($r) => $r['IsCrown']);
$otherRoles = array_diff_key($giveable, $crownRoles);

/* Taking away one's own access is allowed, so the question says that is what it is. */
$isMe = static fn ($id): string => (int)$id === (int)$AcViewerId ? 'data-me ' : '';

$jsRoles = [];
foreach ($AcRoles as $r) {
	$jsRoles[(int)$r['RoleId']] = [
		'name' => $r['DisplayName'], 'office' => (bool)$r['IsOffice'], 'desc' => $acRoleWords($r, $atPark), 'raw' => (string)$r['Description'],
		'parkDesc' => $acRoleWords($r, true), 'custom' => (int)$r['KingdomId'] === (int)$AcKingdomId && !$r['IsOffice'],
		'perms' => array_values(array_keys(array_filter($AcGranted, static fn ($set) => isset($set[(int)$r['RoleId']])))),
	];
}
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/access.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/access.css') ?>">

<div class="ac-page">

<!-- ============ THE LIST ============ -->
<div data-view="list" class="ac-page">
	<div class="ac-hero">
		<a href="<?= $console ?>">&larr; Back to <?= $atPark ? 'Park' : $h($AcEntityLabel) ?> Admin</a>
		<h1>Deputies and Other Officers</h1>
		<p>Everyone who can do something <?= $atPark ? 'at' : 'in' ?> <?= $h($place) ?></p>
	</div>
	<div class="ac-done" id="ac-done" role="status" hidden></div>

	<div class="ac-row">
		<div class="ac-grow">
			<label class="ac-label" for="ac-find">Find a person</label>
			<input type="text" id="ac-find" placeholder="Type a name" autocomplete="off">
		</div>
		<a class="ac-btn" href="<?= $guide ?>">What each role can do</a>
		<a class="ac-btn ac-btn-main" href="#give">Give someone access</a>
	</div>

	<h2>Crown Officers</h2>
	<table class="ac-table">
		<thead><tr><th scope="col">Person</th><th scope="col">Office</th><th scope="col">Where</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
		<tbody>
		<?php foreach ($AcRoster['Crown'] as $seat):
			$filled = $seat['MundaneId'] > 0;
		?>
			<tr data-person="<?= $h($seat['Persona']) ?>">
				<th scope="row"><?php if ($filled): ?><a href="<?= UIR ?>Player/profile/<?= (int)$seat['MundaneId'] ?>"><?= $h($seat['Persona']) ?></a><?php else: ?><span class="ac-vacant">Vacant</span><?php endif; ?></th>
				<td><div class="ac-item"><strong><?= $h($seat['Title']) ?></strong><span class="ac-muted"><?= $h($words((int)$seat['RoleId'], $atPark)) ?></span></div></td>
				<td><?= $h($whole) ?></td>
				<td class="ac-act">
					<?php if (isset($crownRoles[$seat['RoleId']])): ?>
					<a class="ac-btn" href="#give-<?= (int)$seat['RoleId'] ?>"><?= $filled ? 'Change officer' : 'Appoint' ?></a>
					<?php elseif ($AcCanSetOfficers): ?>
					<a class="ac-btn" href="<?= $console ?>#officers"><?= $filled ? 'Change officer' : 'Appoint' ?></a>
					<?php endif; ?>
					<?php if ($filled && $AcCanVacate): ?>
					<button type="button" class="ac-btn" data-remove data-id="<?= (int)$seat['MundaneId'] ?>" data-scope="<?= $AcScopeType ?>" data-scope-id="<?= (int)$AcScopeId ?>" data-position="<?= (int)$seat['PositionId'] ?>"
						<?= $isMe($seat['MundaneId']) ?>data-title="Vacate the office of <?= $h($seat['Title']) ?>?" data-button="Vacate office"
						data-text="<?= $h($seat['Persona']) ?>&rsquo;s term ends today, and the access that came with the office is removed.">Vacate</button>
					<?php endif; ?>
				</td>
			</tr>
		<?php endforeach; ?>
		<?php if (!$AcRoster['Crown']): ?>
			<tr><td colspan="4">No offices are set up here yet. <a href="<?= $console ?>#officers">Set them up in Crown Officers</a>.</td></tr>
		<?php endif; ?>
		</tbody>
	</table>

	<h2>Deputies and Other Officers</h2>
	<?php if (!$AcRoster['People']): ?>
	<div class="ac-card"><p>Nobody yet. Give someone a role, such as Attendance Clerk, and they get just the tools for that job.</p></div>
	<?php else: ?>
	<table class="ac-table">
		<thead><tr><th scope="col">Person</th><th scope="col">What they can do</th><th scope="col">Where</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
		<tbody>
		<?php foreach ($AcRoster['People'] as $p):
			$inPark = $p['ScopeType'] === 'park';
			$where = match ($p['ScopeType']) {
				'kingdom' => 'Whole ' . $org,
				'park'    => $p['Place'],
				'event'   => 'One event',
				default   => 'One company or household',
			};
			$labels = array_map(static fn ($i) => $itemText($i, $inPark)[0], $p['Items']);
			$offices = array_filter($p['Items'], static fn ($i) => $i['Kind'] === 'office');
		?>
			<tr data-person="<?= $h($p['Persona']) ?>">
				<th scope="row"><a href="<?= UIR ?>Player/profile/<?= (int)$p['MundaneId'] ?>"><?= $h($p['Persona']) ?></a></th>
				<td><?php foreach ($p['Items'] as $item): [$label, $desc] = $itemText($item, $inPark); ?><div class="ac-item"><strong><?= $h($label) ?></strong><span class="ac-muted"><?= $h($desc) ?></span></div><?php endforeach; ?></td>
				<td><?= $h($where) ?></td>
				<td class="ac-act"><?php if ($p['Removable']): ?><button type="button" class="ac-btn" data-remove <?= $isMe($p['MundaneId']) ?>data-id="<?= (int)$p['MundaneId'] ?>" data-scope="<?= $h($p['ScopeType']) ?>" data-scope-id="<?= (int)$p['ScopeId'] ?>"
					data-title="Remove <?= $h($p['Persona']) ?>&rsquo;s access?" data-button="Remove access"
					data-text="They lose <?= $h(implode(', ', $labels)) ?> (<?= $h($p['ScopeType'] === 'kingdom' ? 'whole ' . $org : $where) ?>).<?= $offices ? ' They leave office today.' : '' ?>">Remove access</button><?php endif; ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php endif; ?>

	<?php if ($AcRoster['ParkOfficers']): ?>
	<details id="ac-park-officers">
		<summary>Crown Officers at the parks (<?= count($AcRoster['ParkOfficers']) ?>)</summary>
		<table class="ac-table">
			<thead><tr><th scope="col">Person</th><th scope="col">Office</th><th scope="col">Where</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
			<tbody>
			<?php foreach ($AcRoster['ParkOfficers'] as $seat): ?>
				<tr data-person="<?= $h($seat['Persona']) ?>">
					<th scope="row"><a href="<?= UIR ?>Player/profile/<?= (int)$seat['MundaneId'] ?>"><?= $h($seat['Persona']) ?></a></th>
					<td><?= $h($seat['Title']) ?></td>
					<td><?= $h($seat['ParkName']) ?></td>
					<td class="ac-act"><a class="ac-btn" href="<?= UIR ?>Admin/roles/Park/<?= (int)$seat['ParkId'] ?>">Open park</a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</details>
	<?php endif; ?>
	<p id="ac-none" role="status" hidden>Nobody here matches that name.</p>
</div>

<!-- ============ GIVE SOMEONE ACCESS ============ -->
<form data-view="give" class="ac-page" id="ac-give" hidden>
	<div class="ac-hero">
		<a href="#">&larr; Back to Deputies and Other Officers</a>
		<h1>Give someone access</h1>
		<p><?= $h($place) ?></p>
	</div>
	<div class="ac-card">
		<h2>1. Who?</h2>
		<div class="ac-field">
			<label class="ac-label" for="ac-who">Player name</label>
			<input type="text" id="ac-who" autocomplete="off" placeholder="Start typing a name" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="ac-who-results">
			<input type="hidden" id="ac-who-id">
			<div class="kn-ac-results" id="ac-who-results" role="listbox" aria-label="Players found"></div>
			<div class="sr-only" id="ac-who-status" role="status"></div>
		</div>
	</div>
	<?php if (!$atPark): ?>
	<div class="ac-card">
		<h2 id="ac-where-h">2. Where?</h2>
		<div class="ac-choices" role="radiogroup" aria-labelledby="ac-where-h">
			<?php if ($AcParks): ?>
			<label class="ac-choice"><input type="radio" name="ac-where" value="park"><span><strong>One park</strong><span class="ac-muted">Only at the park you choose</span></span></label>
			<?php endif; ?>
			<label class="ac-choice"><input type="radio" name="ac-where" value="kingdom"><span><strong>Whole <?= $h($org) ?></strong><span class="ac-muted">At every park in the <?= $h($org) ?></span></span></label>
		</div>
		<div class="ac-field" id="ac-park-wrap" hidden>
			<label class="ac-label" for="ac-park">Which park?</label>
			<select id="ac-park">
				<option value="">Choose a park</option>
				<?php foreach ($AcParks as $pk): ?><option value="<?= (int)$pk['ParkId'] ?>"><?= $h($pk['Name']) ?></option><?php endforeach; ?>
			</select>
		</div>
	</div>
	<?php endif; ?>
	<div class="ac-card">
		<h2 id="ac-what-h"><?= $atPark ? 2 : 3 ?>. What should they be able to do?</h2>
		<?php if (!$otherRoles): ?>
		<p>You can only hand out roles that you hold yourself, and your account has none. Ask your Monarch or Prime Minister to hand out the smaller roles.</p>
		<?php endif; ?>
		<div role="radiogroup" aria-labelledby="ac-what-h" class="ac-page">
		<?php if ($otherRoles): ?>
			<h3>Deputies and other officers</h3>
			<div class="ac-choices"><?php foreach ($otherRoles as $r) { echo $choice($r); } ?></div>
		<?php endif; ?>
		<?php if ($crownRoles): ?>
			<h3>Crown Officers</h3>
			<p class="ac-muted">Choosing an office also puts them on the officer list and starts their term.</p>
			<div class="ac-choices"><?php foreach ($crownRoles as $r) { echo $choice($r); } ?></div>
		<?php endif; ?>
		</div>
	</div>
	<div class="ac-error" id="ac-give-error" role="alert" hidden></div>
	<div class="ac-card ac-ask" id="ac-replace" role="alert" hidden>
		<h2 id="ac-replace-text"></h2>
		<p id="ac-replace-why">The new officer starts today and gets the access that comes with the office. The access it gave the person leaving is removed.</p>
		<div class="ac-row">
			<button type="button" class="ac-btn ac-btn-danger" id="ac-replace-yes">Replace</button>
			<button type="button" class="ac-btn" id="ac-replace-no">Keep the current officer</button>
		</div>
	</div>
	<div class="ac-card ac-foot" id="ac-give-foot">
		<p id="ac-summary" aria-live="polite"></p>
		<a class="ac-btn" href="#">Cancel</a>
		<button type="submit" class="ac-btn ac-btn-main">Give access</button>
	</div>
</form>

<?php if ($AcCanManageRoles): ?>
<!-- ============ MAKE OR EDIT A ROLE ============ -->
<form data-view="role" class="ac-page" id="ac-role" hidden>
	<div class="ac-hero">
		<a href="<?= $guide ?>">&larr; Back to What each role can do</a>
		<h1 id="ac-role-h">Make a new role</h1>
		<p><?= $h($place) ?></p>
	</div>
	<div class="ac-card" id="ac-copy-card">
		<h2 id="ac-start-h">How do you want to start?</h2>
		<div class="ac-choices" role="radiogroup" aria-labelledby="ac-start-h">
			<label class="ac-choice"><input type="radio" name="ac-start" value="copy"><span><strong>Start with the permissions in an existing role</strong><span class="ac-muted">Then add or take away what you need</span></span></label>
			<label class="ac-choice"><input type="radio" name="ac-start" value="empty"><span><strong>Start with nothing</strong><span class="ac-muted">Choose each thing yourself</span></span></label>
		</div>
		<div class="ac-field" id="ac-copy-wrap">
			<label class="ac-label" for="ac-copy">Which role?</label>
			<select id="ac-copy">
				<option value="">Choose a role</option>
				<?php foreach ($AcRoles as $r): ?><option value="<?= (int)$r['RoleId'] ?>"><?= $h($r['DisplayName']) ?></option><?php endforeach; ?>
			</select>
		</div>
	</div>
	<div class="ac-card">
		<h2>Name it</h2>
		<div class="ac-field">
			<label class="ac-label" for="ac-role-name">Role name</label>
			<input type="text" id="ac-role-name" maxlength="120" autocomplete="off" placeholder="For example, Autocrat">
		</div>
		<div class="ac-field">
			<label class="ac-label" for="ac-role-desc">What is it for? (optional)</label>
			<input type="text" id="ac-role-desc" autocomplete="off" placeholder="Shown when someone hands the role out">
		</div>
	</div>
	<div class="ac-card">
		<h2>What it can do</h2>
		<p class="ac-muted" id="ac-role-note">You only see things you can do yourself.</p>
		<div id="ac-perms">
		<?php foreach ($acPermsByArea(array_intersect_key($AcPermissions, array_flip($AcGrantableKeys))) as $area => $perms): ?>
			<details data-area>
				<summary><?= $h($acAreas[$area] ?? ucfirst($area)) ?> <span class="ac-muted" data-count></span></summary>
				<?php foreach ($perms as $key => $def): ?>
				<label class="ac-check"><input type="checkbox" value="<?= $h($key) ?>"><span><?= $h($AcPermWords[$key] ?? $def[1]) ?></span></label>
				<?php endforeach; ?>
			</details>
		<?php endforeach; ?>
		</div>
	</div>
	<div class="ac-error" id="ac-role-error" role="alert" hidden></div>
	<div class="ac-card ac-foot">
		<p><button type="button" class="ac-btn" id="ac-role-delete" hidden>Delete this role</button></p>
		<a class="ac-btn" href="<?= $guide ?>">Cancel</a>
		<button type="submit" class="ac-btn ac-btn-main">Save role</button>
	</div>
</form>
<?php endif; ?>

</div>

<dialog class="ac-dialog" id="ac-dialog" aria-labelledby="ac-dialog-h">
	<h2 id="ac-dialog-h"></h2>
	<p id="ac-dialog-text"></p>
	<div class="ac-row">
		<button type="button" class="ac-btn" id="ac-dialog-no">Cancel</button>
		<button type="button" class="ac-btn ac-btn-danger" id="ac-dialog-yes"></button>
	</div>
</dialog>

<script>
(function() {
	var J = <?= json_encode([
		'kid' => (int)$AcKingdomId, 'scope' => $AcScopeType, 'scopeId' => (int)$AcScopeId, 'place' => $place,
		'me' => (int)$AcViewerId, 'whole' => 'the whole ' . $org, 'uir' => UIR, 'guide' => $guide, 'roles' => (object)$jsRoles,
	], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?>;
	var $ = function(id) { return document.getElementById(id); };
	var page = location.href.split('#')[0];

	function post(action, fields) {
		var fd = new FormData();
		Object.keys(fields).forEach(function(k) { fd.append(k, fields[k]); });
		return fetch(J.uir + 'KingdomAjax/rbac/' + J.kid + '/' + action, { method: 'POST', body: fd })
			.then(function(r) { return r.json(); })
			.catch(function() { return { status: 1, error: 'That did not go through. Check your connection and try again.' }; });
	}
	function showError(id, text) { $(id).textContent = text || ''; $(id).hidden = !text; }

	// A result has to survive the reload that refreshes the list.
	function finish(message, url) {
		try { sessionStorage.setItem('ac-done', message); } catch (e) {}
		if (url && url !== page) { location.href = url; return; }
		history.replaceState(null, '', page);
		location.reload();
	}
	try {
		var done = sessionStorage.getItem('ac-done');
		sessionStorage.removeItem('ac-done');
		if (done) { $('ac-done').textContent = done; $('ac-done').hidden = false; }
	} catch (e) {}

	// ---- Ask before anything is taken away ----
	var onYes = null;
	function ask(title, text, button, yes) {
		$('ac-dialog-h').textContent = title;
		$('ac-dialog-text').textContent = text;
		$('ac-dialog-yes').textContent = button;
		$('ac-dialog-yes').disabled = false;
		$('ac-dialog-yes').hidden = !yes;
		$('ac-dialog-no').textContent = yes ? 'Cancel' : 'Close';
		onYes = yes;
		if (!$('ac-dialog').open) $('ac-dialog').showModal();
	}
	$('ac-dialog-no').addEventListener('click', function() { $('ac-dialog').close(); });
	$('ac-dialog-yes').addEventListener('click', function() { this.disabled = true; onYes(); });

	document.querySelectorAll('[data-remove]').forEach(function(btn) {
		btn.addEventListener('click', function() {
			var d = btn.dataset;
			ask(d.title, d.text + ('me' in d ? ' This is you: you may lose access to this page.' : ''), d.button, function() {
				post('removeaccess', { MundaneId: d.id, ScopeType: d.scope, ScopeId: d.scopeId, PositionId: d.position || 0 }).then(function(r) {
					if (r.status !== 0) { ask('Not everything was removed', r.error || 'Please try again.', '', null); return; }
					finish((d.position ? 'Office vacated.' : 'Access removed.') + (r.notice ? ' ' + r.notice : ''));
				});
			});
		});
	});

	// ---- Find a person ----
	$('ac-find').addEventListener('input', function() {
		var q = this.value.trim().toLowerCase(), hits = 0;
		document.querySelectorAll('tr[data-person]').forEach(function(tr) {
			var hit = tr.dataset.person.toLowerCase().indexOf(q) !== -1;
			tr.hidden = !hit;
			if (hit) hits++;
		});
		if ($('ac-park-officers')) $('ac-park-officers').open = q !== '';
		$('ac-none').hidden = hits > 0 || q === '';
	});

	// ---- Give someone access ----
	var give = $('ac-give'), replaceId = 0, alsoHolds = 0;
	var replaceWhy = $('ac-replace-why').textContent;
	function picked(name) { var el = give.querySelector('input[name="' + name + '"]:checked'); return el ? el.value : ''; }
	function atPark() { return J.scope === 'park' || picked('ac-where') === 'park'; }
	function target() {
		if (J.scope === 'park') return { type: 'park', id: J.scopeId, name: J.place };
		if (picked('ac-where') === 'kingdom') return { type: 'kingdom', id: J.scopeId, name: J.whole };
		var sel = $('ac-park');
		return sel.value ? { type: 'park', id: sel.value, name: sel.selectedOptions[0].text } : null;
	}
	function refresh() {
		replaceId = alsoHolds = 0;
		$('ac-replace').hidden = true;
		$('ac-give-foot').hidden = false;
		showError('ac-give-error', '');
		if ($('ac-park-wrap')) $('ac-park-wrap').hidden = picked('ac-where') !== 'park';
		give.querySelectorAll('input[name="ac-role"]').forEach(function(el) {
			var r = J.roles[el.value];
			el.closest('label').querySelector('[data-desc]').textContent = atPark() ? r.parkDesc : r.desc;
		});
		var role = J.roles[picked('ac-role')], t = target(), who = $('ac-who-id').value ? $('ac-who').value : '';
		$('ac-summary').textContent = (who && role && t)
			? (role.office ? who + ' will become ' + role.name + ' of ' + t.name.replace(/^the whole /, 'the ') + ', starting today.'
				: who + ' will have the ' + role.name + ' role ' + (t.type === 'park' ? 'at ' : 'in ') + t.name + '.')
			: '';
	}
	give.addEventListener('change', refresh);
	$('ac-replace-no').addEventListener('click', refresh);
	$('ac-replace-yes').addEventListener('click', function() { submitGive(); });
	give.addEventListener('submit', function(e) { e.preventDefault(); replaceId = alsoHolds = 0; submitGive(); });
	function submitGive() {
		var t = target(), roleId = picked('ac-role');
		var missing = !$('ac-who-id').value ? 'Pick a player from the list that appears as you type.'
			: !t ? 'Choose where.' : !roleId ? 'Choose what they should be able to do.' : '';
		showError('ac-give-error', missing);
		if (missing) return;
		var text = $('ac-summary').textContent, buttons = give.querySelectorAll('button');
		buttons.forEach(function(b) { b.disabled = true; });
		post('grantrole', { MundaneId: $('ac-who-id').value, RoleId: roleId, ScopeType: t.type, ScopeId: t.id, ReplaceMundaneId: replaceId, AlsoHolds: alsoHolds }).then(function(r) {
			buttons.forEach(function(b) { b.disabled = false; });
			if (r.status === 0 && r.confirm) {
				replaceId = r.replaceId;
				if (r.second) alsoHolds = 1;
				$('ac-replace-text').textContent = r.second
					? $('ac-who').value + ' is already ' + r.second + ' here. Make them ' + J.roles[roleId].name + ' too?' : r.confirm;
				$('ac-replace-why').textContent = r.second ? 'They keep the office they have and hold both.'
					: replaceWhy + (r.replaceId === J.me ? ' The current officer is you: you may lose access to this page.' : '');
				$('ac-replace-yes').textContent = r.second ? 'Yes, both offices' : 'Replace';
				$('ac-replace-no').textContent = r.second ? 'No, go back' : 'Keep the current officer';
				$('ac-replace').hidden = false;
				$('ac-give-foot').hidden = true;
				$('ac-replace-yes').focus();
			} else if (r.status === 0) {
				finish('Done. ' + text.replace(' will become ', ' is now ').replace(', starting today', '').replace(' will have ', ' now has '));
			} else {
				refresh();
				showError('ac-give-error', r.error || 'That could not be done. Please try again.');
			}
		});
	}

	// Player search. Built with DOM nodes, so a persona is never read as HTML.
	(function() {
		var input = $('ac-who'), hidden = $('ac-who-id'), box = $('ac-who-results'), timer = null, asked = 0, found = [], active = -1;
		function close() {
			box.classList.remove('kn-ac-open');
			box.textContent = '';
			found = [];
			active = -1;
			input.setAttribute('aria-expanded', 'false');
			input.removeAttribute('aria-activedescendant');
		}
		function choose(p) { asked++; input.value = p.Persona; hidden.value = p.MundaneId; close(); $('ac-who-status').textContent = p.Persona + ' chosen'; refresh(); }
		function mark(i) {
			active = (i + found.length) % found.length;
			Array.prototype.forEach.call(box.children, function(row, n) {
				row.classList.toggle('kn-ac-focused', n === active);
				row.setAttribute('aria-selected', n === active ? 'true' : 'false');
			});
			input.setAttribute('aria-activedescendant', box.children[active].id);
			box.children[active].scrollIntoView({ block: 'nearest' });
		}
		input.addEventListener('input', function() {
			hidden.value = '';
			refresh();
			clearTimeout(timer);
			close(); // the old names are not answers to the new text: Enter must not pick one
			var q = input.value.trim(), mine = ++asked;
			if (q.length < 2) return;
			timer = setTimeout(function() {
				var url = J.uir + 'KingdomAjax/playersearch/' + J.kid + '&q=' + encodeURIComponent(q) + '&scope=';
				var search = function(scope) { return fetch(url + scope).then(function(r) { return r.json(); }); };
				// This kingdom's players first, then everyone else's.
				Promise.all([search('own'), search('exclude')]).then(function(lists) {
					if (mine !== asked) return;
					close();
					found = lists[0].concat(lists[1]);
					found.forEach(function(p, i) {
						var row = document.createElement('div');
						row.className = 'kn-ac-item';
						row.id = 'ac-who-' + i;
						row.setAttribute('role', 'option');
						row.setAttribute('aria-selected', 'false');
						row.textContent = p.Persona + (p.PAbbr ? ' (' + (p.KAbbr || '') + ':' + p.PAbbr + ')' : '');
						row.addEventListener('click', function() { choose(p); });
						box.appendChild(row);
					});
					if (!found.length) box.textContent = 'Nobody found with that name.';
					$('ac-who-status').textContent = !found.length ? 'Nobody found with that name.'
						: found.length + (found.length === 1 ? ' player' : ' players') + ' found. Use the arrow keys to choose.';
					box.classList.add('kn-ac-open');
					input.setAttribute('aria-expanded', 'true');
				}).catch(close);
			}, 250);
		});
		input.addEventListener('keydown', function(e) {
			if (e.key === 'Escape') { asked++; close(); return; }
			if (e.key === 'Tab') { close(); return; }
			if (!found.length) { if (e.key === 'Enter') e.preventDefault(); return; }
			if (e.key === 'ArrowDown') { e.preventDefault(); mark(active + 1); }
			else if (e.key === 'ArrowUp') { e.preventDefault(); mark(active < 0 ? found.length - 1 : active - 1); }
			else if (e.key === 'Enter') { e.preventDefault(); choose(found[Math.max(active, 0)]); }
		});
		document.addEventListener('click', function(e) { if (!input.contains(e.target) && !box.contains(e.target)) close(); });
	})();

	// ---- Make or edit a role ----
	var roleForm = $('ac-role'), editing = 0, locked = false;
	function boxes() { return Array.prototype.slice.call(document.querySelectorAll('#ac-perms input')); }
	function counts() {
		document.querySelectorAll('#ac-perms [data-area]').forEach(function(d) {
			var n = d.querySelectorAll('input:checked').length;
			d.querySelector('[data-count]').textContent = n ? '(' + n + ' chosen)' : '';
		});
	}
	function tick(perms) {
		boxes().forEach(function(b) { b.checked = perms.indexOf(b.value) !== -1; });
		document.querySelectorAll('#ac-perms [data-area]').forEach(function(d) { d.open = !!d.querySelector('input:checked'); });
		counts();
		var shown = boxes().map(function(b) { return b.value; });
		return perms.filter(function(p) { return shown.indexOf(p) === -1; }).length;
	}
	function openRole(id) {
		var r = J.roles[id];
		editing = r && r.custom ? id : 0;
		$('ac-role-h').textContent = editing ? 'Edit ' + r.name : 'Make a new role';
		$('ac-copy-card').hidden = !!editing;
		$('ac-role-delete').hidden = !editing;
		$('ac-copy').value = '';
		roleForm.querySelector('input[name="ac-start"][value="copy"]').checked = true;
		$('ac-copy-wrap').hidden = false;
		$('ac-role-name').value = editing ? r.name : '';
		$('ac-role-desc').value = editing ? r.raw : '';
		showError('ac-role-error', '');
		var beyond = tick(editing ? r.perms : []);
		// Saving a list with parts this person cannot see would strip them from every holder.
		locked = editing > 0 && beyond > 0;
		boxes().forEach(function(b) { b.disabled = locked; });
		$('ac-role-note').textContent = locked
			? 'This role can do things you cannot, so you can change its name but not what it does.'
			: 'You only see things you can do yourself.';
	}
	if (roleForm) {
		$('ac-perms').addEventListener('change', counts);
		$('ac-copy-card').addEventListener('change', function(e) {
			if (e.target.name !== 'ac-start') return;
			var copy = e.target.value === 'copy';
			$('ac-copy-wrap').hidden = !copy;
			if (!copy) { $('ac-copy').value = ''; $('ac-copy').dispatchEvent(new Event('change')); }
		});
		$('ac-copy').addEventListener('change', function() {
			var r = J.roles[this.value], left = tick(r ? r.perms : []);
			$('ac-role-note').textContent = 'You only see things you can do yourself.'
				+ (left ? ' ' + left + (left === 1 ? ' thing' : ' things') + ' ' + r.name + ' can do ' + (left === 1 ? 'was' : 'were') + ' left out.' : '');
		});
		roleForm.addEventListener('submit', function(e) {
			e.preventDefault();
			var name = $('ac-role-name').value.trim();
			var perms = boxes().filter(function(b) { return b.checked; }).map(function(b) { return b.value; });
			var problem = !name ? 'Give the role a name.' : (!locked && !perms.length ? 'Choose at least one thing it can do.' : '');
			Object.keys(J.roles).forEach(function(id) {
				if (+id !== editing && J.roles[id].name.toLowerCase() === name.toLowerCase()) problem = 'There is already a role called ' + J.roles[id].name + '.';
			});
			showError('ac-role-error', problem);
			if (problem) return;
			var fields = { DisplayName: name, Description: $('ac-role-desc').value.trim() };
			if (!locked) fields.Permissions = JSON.stringify(perms);
			if (editing) fields.RoleId = editing; else fields.ScopeType = 'kingdom';
			post(editing ? 'editrole' : 'createrole', fields).then(function(r) {
				if (r.status !== 0) { showError('ac-role-error', r.error || 'The role could not be saved.'); return; }
				location.href = J.guide + '/' + (editing || r.role_id);
			});
		});
		$('ac-role-delete').addEventListener('click', function() {
			ask('Delete ' + J.roles[editing].name + '?', 'Everyone who has this role loses it. This cannot be undone.', 'Delete role', function() {
				post('deleterole', { RoleId: editing }).then(function(r) {
					if (r.status !== 0) { ask('The role was not deleted', r.error || 'Please try again.', '', null); return; }
					location.href = J.guide;
				});
			});
		});
	}

	// ---- Which view: #give, #give-<role>, #role, #role-<role> ----
	function route(e) {
		var m = /^#(give|role)(?:-(\d+))?$/.exec(location.hash), view = m && document.querySelector('[data-view="' + m[1] + '"]') ? m[1] : 'list';
		document.querySelectorAll('[data-view]').forEach(function(v) { v.hidden = v.dataset.view !== view; });
		if (view === 'give') {
			give.reset();
			$('ac-who-id').value = '';
			var radio = m[2] && give.querySelector('input[name="ac-role"][value="' + m[2] + '"]');
			if (radio) radio.checked = true;
			// An office opened from this kingdom's own list means the kingdom's seat.
			var where = give.querySelector('input[name="ac-where"][value="' + (radio && J.roles[m[2]].office ? 'kingdom' : 'park') + '"]')
				|| give.querySelector('input[name="ac-where"]');
			if (where) where.checked = true;
			refresh();
		} else if (view === 'role') {
			openRole(+(m[2] || 0));
		}
		window.scrollTo(0, 0);
		// Moving between views replaces the page, so start a keyboard or screen reader at its top.
		var h = e && document.querySelector('[data-view="' + view + '"] h1');
		if (h) { h.tabIndex = -1; h.focus({ preventScroll: true }); }
	}
	window.addEventListener('hashchange', route);
	route();
})();
</script>
