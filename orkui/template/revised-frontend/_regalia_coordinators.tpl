<?php
/*
 * The kingdom's Regalia Coordinators panel (Kingdomnew_index.tpl). Rendered
 * only for viewers who may appoint coordinators ($CanManageRegalia): inside
 * the Kingdom Admin modal for kingdom managers, or in its own small modal
 * for officers with kingdom edit authority only. Behaviour: regalia.js
 * (#kn-rgc). Expects $RegaliaCoordinators, $IsPrinz, $kingdom_id, and
 * $knRgcOpen (true: the panel starts open).
 */
$knRgcInactive = [
    'legend'   => 'Now a Legend, so this grants nothing.',
    'moved'    => 'No longer a player of this ' . (!empty($IsPrinz) ? 'principality' : 'kingdom') . ', so this grants nothing until they return.',
    'standing' => 'Suspended or in the penalty box, so this grants nothing for now.',
];
$knRgcUnit = !empty($IsPrinz) ? 'principality' : 'kingdom';
$knRgcOpen = !empty($knRgcOpen);
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/regalia.css?v=<?= filemtime(__DIR__ . '/style/regalia.css') ?>">
<div class="kn-admin-panel kn-rgc" id="kn-rgc" data-uir="<?= htmlspecialchars(UIR, ENT_QUOTES) ?>" data-kingdom="<?= (int)$kingdom_id ?>">
	<button type="button" class="kn-admin-panel-hdr" id="kn-rgc-hdr" aria-expanded="<?= $knRgcOpen ? 'true' : 'false' ?>" aria-controls="kn-rgc-body">
		<span><i class="fas fa-ruler kn-rgc-hdr-icon" aria-hidden="true"></i>Regalia Coordinators</span>
		<i class="fas fa-chevron-down kn-admin-chevron<?= $knRgcOpen ? ' kn-admin-chevron-open' : '' ?>" id="kn-rgc-chev" aria-hidden="true"></i>
	</button>
	<div class="kn-admin-panel-body" id="kn-rgc-body"<?= $knRgcOpen ? '' : ' hidden' ?>>
		<p class="kn-rgc-intro">Regalia coordinators can read the regalia measurements and style of every player in this <?= !empty($IsPrinz) ? 'principality' : 'kingdom and its principalities' ?>, and assign makers to pieces. They must be players of this <?= !empty($IsPrinz) ? 'principality' : 'kingdom or one of its principalities' ?>. <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Managing Regalia as an Officer in the ORK help library." aria-label="Learn more about Managing Regalia as an Officer in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('managing-regalia')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></p>
		<ul class="kn-rgc-list" id="kn-rgc-list" data-why="<?= htmlspecialchars(json_encode($knRgcInactive), ENT_QUOTES) ?>">
			<?php foreach ($RegaliaCoordinators ?? [] as $knRgc): ?>
			<li class="kn-rgc-row<?= empty($knRgc['Active']) ? ' is-inactive' : '' ?>" data-mundane-id="<?= (int)$knRgc['MundaneId'] ?>">
				<span class="kn-rgc-who">
					<a class="kn-rgc-name" href="<?= UIR ?>Player/profile/<?= (int)$knRgc['MundaneId'] ?>"><?= htmlspecialchars($knRgc['Persona'], ENT_QUOTES) ?></a>
					<?php if (empty($knRgc['Active'])): ?>
					<span class="kn-rgc-inactive">Inactive</span>
					<span class="kn-rgc-why"><?= htmlspecialchars($knRgcInactive[$knRgc['Inactive'] ?? ''] ?? 'This grants nothing for now.', ENT_QUOTES) ?></span>
					<?php endif; ?>
				</span>
				<span class="rg-row-actions">
					<button type="button" class="rg-btn rg-btn-small rg-btn-ghost kn-rgc-remove">Remove</button>
				</span>
			</li>
			<?php endforeach; ?>
		</ul>
		<p class="kn-rgc-empty" id="kn-rgc-empty"<?= !empty($RegaliaCoordinators) ? ' hidden' : '' ?>>No regalia coordinators yet.</p>
		<div class="kn-admin-field kn-rgc-add">
			<label for="kn-rgc-search">Add a coordinator</label>
			<div class="kn-rgc-add-row">
				<div class="rg-ac">
					<input type="text" id="kn-rgc-search" placeholder="Search players of this <?= $knRgcUnit ?>" autocomplete="off">
					<input type="hidden" id="kn-rgc-id" value="">
					<div class="kn-ac-results" id="kn-rgc-results" role="listbox"></div>
				</div>
				<button type="button" class="kn-admin-save-btn kn-rgc-addbtn" id="kn-rgc-add" disabled><i class="fas fa-plus" aria-hidden="true"></i> Add</button>
			</div>
		</div>
		<div class="rg-inline-msg" id="kn-rgc-msg" role="status" aria-live="polite"></div>
	</div>
</div>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/regalia.js?v=<?= filemtime(__DIR__ . '/script/regalia.js') ?>" defer></script>
