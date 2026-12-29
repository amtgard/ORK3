<?php
/*
 * One player's sheet: what a maker reads and prints, at the same address as the
 * player's own page. For an officer, coordinator or maker (the player gets
 * Regalia_profile.tpl). Data from Controller_Regalia::profile:
 *   $Regalia     Regalia::view(), already filtered to what the viewer may read
 *   $Jobs        the viewer's own open jobs for this player: "To make"
 *   $Assignments every open job, for officers and coordinators only
 *
 * Everything user-supplied (names, notes, values) is escaped here and in
 * regalia.js.
 */
$h = fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$rgCssV = filemtime(__DIR__ . '/style/regalia.css');
$rgJsV = filemtime(__DIR__ . '/script/regalia.js');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(__DIR__ . '/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/../default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/regalia.css?v=<?= $rgCssV ?>">
<?php if (!empty($Error) || empty($Regalia)): ?>
<div class="rg-page">
	<div class="rg-refusal" role="alert">
		<i class="fas fa-lock" aria-hidden="true"></i>
		<p><?= $h(!empty($Error) ? $Error : 'This regalia profile could not be shown.') ?></p>
	</div>
</div>
<?php return; endif; ?>
<?php
require_once __DIR__ . '/_regalia_figure.tpl';

$rgAccess = $Regalia['Access'];
$rgPlayer = $Regalia['Player'];
$rgPid = (int) $rgPlayer['MundaneId'];
$rgUnit = $Regalia['Unit'] === 'cm' ? 'cm' : 'in';
$rgValues = $Regalia['Values'];
$rgJobs = $Jobs ?? [];
$rgVia = [
    'officer'     => 'You can see this as an officer over this player’s park or kingdom.',
    'coordinator' => 'You can see this as a regalia coordinator for this player’s kingdom.',
    'maker'       => 'You can see this because this player picked you as one of their makers.',
    'assignment'  => 'You can see the sizes for the pieces you are making for this player.',
][$rgAccess['Via']] ?? '';
$rgNotice = 'Amtgard acknowledges that regalia may fit differently on different body types, including limb differences, users of mobility devices, etc. Please enter the best approximation of measurements as necessary and specify any special handling in the notes. Please do not enter private health information into the ORK.';
$rgShort = fn (string $key): string => mb_strtolower($Measures[$key]['short'], 'UTF-8');
$rgPieceName = fn (string $key): string => $Pieces[$key]['name'] ?? $Pieces[$key]['label'] ?? $key;
$rgDate = static fn (string $at): string => ($t = strtotime($at)) ? date('M j, Y', $t) : '';
$rgReady = static function (array $r) use ($rgShort, $Measures): string {
    if ($r['State'] === 'missing') {
        // view() names keys, a job names short names.
        return 'Missing: ' . implode(', ', array_map(static fn (string $m): string => isset($Measures[$m]) ? $rgShort($m) : mb_strtolower($m, 'UTF-8'), $r['Missing']));
    }

    return $r['State'] === 'ready' ? 'Ready' : 'No sizes needed';
};
$rgOptions = static function (string $key, string $value) use ($Fields): string {
    $options = $Fields[$key]['options'] ?? [];

    return implode(', ', array_map(static fn (string $k): string => $options[$k] ?? $k, explode(',', $value)));
};

// The pieces this viewer is making, and what they measure.
$rgMaking = array_values(array_unique(array_column($rgJobs, 'Piece')));
$rgUses = [];     // measurement => the piece names that use it
$rgRequired = []; // measurement => true when a piece cannot be made without it
$rgExtras = [];
$rgCautions = [];
foreach ($rgMaking as $rgPiece) {
    $rgDef = $Pieces[$rgPiece] ?? null;
    $rgR = $Regalia['Readiness'][$rgPiece] ?? null;
    if ($rgDef === null || $rgR === null) {
        continue;
    }
    foreach (array_unique(array_merge($rgDef['nice'] ?? [], ...$rgDef['sets'])) as $rgKey) {
        $rgUses[$rgKey][] = $rgPieceName($rgPiece);
    }
    foreach ($rgR['Missing'] as $rgKey) {
        $rgRequired[$rgKey] = true;
    }
    foreach ($rgR['Nice'] as $rgKey) {
        $rgExtras[$rgKey] = true;
    }
    // A caution matters when its measurement is the one that made the piece ready.
    foreach ($rgDef['caution'] ?? [] as $rgKey => $rgText) {
        if ($rgR['State'] === 'ready' && in_array($rgKey, $rgR['Set'], true)) {
            $rgCautions[$rgKey] = $rgText;
        }
    }
}
$rgExtras = array_diff_key($rgExtras, $rgRequired);

// Missing required sizes first, then what is on file, each in catalog order.
$rgRows = [];
foreach (array_keys($Measures) as $rgKey) {
    if (isset($rgRequired[$rgKey])) {
        $rgRows[$rgKey] = null;
    }
}
foreach (array_keys($Measures) as $rgKey) {
    if (isset($rgValues[$rgKey])) {
        $rgRows[$rgKey] = $rgValues[$rgKey];
    }
}

$rgChoices = [];
foreach ($rgValues as $rgKey => $rgV) {
    $rgChoices[$rgKey] = $rgV['Value'];
}
// The piece choices: those of the pieces being made, else every one given.
$rgStyleKeys = $rgMaking
    ? array_unique(array_merge([], ...array_values(array_map(static fn (string $p): array => $Pieces[$p]['choices'] ?? [], $rgMaking))))
    : array_keys(array_filter($Fields, static fn (array $f): bool => $f['kind'] === 'choice'));
$rgStyleKeys = array_merge(['fav_colors'], $rgStyleKeys, ['general_notes']);
$rgStyle = array_values(array_filter($rgStyleKeys, static fn (string $k): bool => isset($rgValues[$k])));
$rgAvoid = array_values(array_filter(['avoid_materials', 'avoid_colors'], static fn (string $k): bool => isset($rgValues[$k])));
$rgFigure = rg_figure(array_keys($rgRows), $Regalia['Silhouette'], $rgChoices);
$rgAnchored = [];
?>
<div class="rg-page rg-maker-sheet rp-root" id="rg-page"
	data-uir="<?= $h(UIR) ?>"
	data-player="<?= $rgPid ?>"
	data-kingdom="<?= (int) ($rgPlayer['KingdomId'] ?? 0) ?>">

	<?php $rgToWork = $rgJobs || in_array($rgAccess['Via'], ['assignment', 'maker'], true); ?>
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<?php if ($rgPlayer['Heraldry'] !== ''): ?>
				<img class="rg-heraldry" src="<?= $h($rgPlayer['Heraldry']) ?>" alt="">
				<?php else: ?>
				<i class="fas fa-ruler rp-header-icon" aria-hidden="true"></i>
				<?php endif; ?>
				<h1 class="rp-header-title"><?= $h($rgPlayer['Persona']) ?></h1><?php if (isset($Assignments)): ?><button type="button" class="orkdoc-help-btn rg-noprint" data-tip="Learn more about Managing Regalia as an Officer in the ORK help library." aria-label="Learn more about Managing Regalia as an Officer in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('managing-regalia')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button><?php else: ?><button type="button" class="orkdoc-help-btn rg-noprint" data-tip="Learn more about Making Regalia for Others in the ORK help library." aria-label="Learn more about Making Regalia for Others in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('making-regalia')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button><?php endif; ?>
			</div>
		</div>
		<div class="rp-header-actions">
			<a class="rp-btn-ghost rg-back" href="<?= UIR ?><?= $rgToWork ? 'Regalia/work' : 'Player/profile/' . $rgPid ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to <?= $rgToWork ? 'regalia work' : 'profile' ?></a>
			<button type="button" class="rp-btn-ghost" id="rg-print"><i class="fas fa-print" aria-hidden="true"></i> Print</button>
		</div>
	</div>
	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i>
		<div>
			<span class="rg-noprint">Regalia sizes. <?= $h($rgVia) ?> Read only.</span>
			<?php if ($rgJobs): ?>
			<p class="rg-surprise"><i class="fas fa-gift" aria-hidden="true"></i> Keep this a surprise unless the officer says otherwise.</p>
			<?php endif; ?>
		</div>
	</div>

	<details class="rg-notice">
		<summary><strong>About This Tool:</strong> fit and privacy</summary>
		<p><?= $h($rgNotice) ?></p>
	</details>

	<?php if ($rgJobs): ?>
	<section class="rg-card" aria-labelledby="rg-tomake-h">
		<h2 class="rg-h" id="rg-tomake-h">To make</h2>
		<ul class="rg-tomake">
		<?php foreach ($rgJobs as $rgJob): $rgPiece = $rgJob['Piece']; ?>
			<li<?php if (!isset($rgAnchored[$rgPiece])): $rgAnchored[$rgPiece] = true; ?> id="piece-<?= $h($rgPiece) ?>"<?php endif; ?> data-piece="<?= $h($rgPiece) ?>" data-state="<?= $h($rgJob['Readiness']['State']) ?>">
				<div class="rg-tomake-head"><strong><?= $h($rgJob['Name']) ?></strong> <span class="rg-tomake-state"><?= $h($rgReady($rgJob['Readiness'])) ?></span></div>
				<div class="rg-tomake-for"><?= $h(implode(' · ', array_filter([
				    $rgJob['AwardName'], $rgJob['CourtName'], $rgJob['CourtDate'] === '' ? '' : $rgDate($rgJob['CourtDate']),
				])) ?: 'No court') ?></div>
				<?php if ($rgJob['Note'] !== ''): ?><div class="rg-tomake-note"><span>Officer’s note:</span> <?= $h($rgJob['Note']) ?></div><?php endif; ?>
				<?php if (isset($Pieces[$rgPiece]['tip'])): ?><div class="rg-tomake-tip"><?= $h($Pieces[$rgPiece]['tip']) ?></div><?php endif; ?>
			</li>
		<?php endforeach; ?>
		</ul>
	</section>
	<?php endif; ?>

	<?php if ($rgAvoid): ?>
	<section class="rg-card rg-avoid" aria-labelledby="rg-avoid-h">
		<h2 class="rg-h" id="rg-avoid-h">Avoid</h2>
		<dl class="rg-facts">
		<?php foreach ($rgAvoid as $rgKey): ?>
			<div><dt><?= $rgKey === 'avoid_materials' ? 'Materials' : 'Colors' ?></dt><dd><?= $h($rgOptions($rgKey, $rgValues[$rgKey]['Value'])) ?></dd></div>
		<?php endforeach; ?>
		</dl>
	</section>
	<?php endif; ?>

	<section class="rg-card" aria-labelledby="rg-sizes-h">
		<h2 class="rg-h" id="rg-sizes-h">Measurements</h2>
		<p class="rg-hint">Body measurements. No ease or seam allowance added.</p>
		<?php if (!$rgRows): ?>
		<p class="rg-empty"><?= $rgJobs ? 'No sizes needed for these pieces.' : 'No sizes given yet.' ?></p>
		<?php else: ?>
		<?php /* A printed spec sheet in a fixed order (missing first), so not a sortable DataTable. */ ?>
		<table class="rg-sizes">
			<thead><tr><th scope="col">Measurement</th><th scope="col">Inches</th><th scope="col">Centimetres</th><?php if ($rgJobs): ?><th scope="col">Used for</th><?php endif; ?><th scope="col">Last checked</th></tr></thead>
			<tbody>
			<?php foreach ($rgRows as $rgKey => $rgV): $rgNum = array_search($rgKey, array_keys($Measures), true) + 1; ?>
				<tr data-measure="<?= $h($rgKey) ?>"<?php if ($rgV === null): ?> class="is-missing"<?php endif; ?>>
					<th scope="row">
						<span class="rg-num"><?= $rgNum ?></span> <?= $h($Measures[$rgKey]['short']) ?>
						<?php if (isset($rgCautions[$rgKey])): ?><span class="rg-size-note rg-caution"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> <?= $h($rgCautions[$rgKey]) ?></span><?php endif; ?>
						<?php if ($rgV !== null && $rgV['Confirmed']): ?><span class="rg-size-note">Confirmed by the player</span><?php endif; ?>
						<?php if ($rgV !== null && $rgV['VeryOld']): ?><span class="rg-size-note rg-caution">Over 2 years old</span><?php endif; ?>
					</th>
					<?php if ($rgV === null): ?>
					<td colspan="2" class="rg-size-missing">Missing</td>
					<?php else: ?>
					<td data-label="Inches" class="rg-size"><?= $h($rgUnit === 'in' ? $rgV['Value'] : $rgV['Other']) ?> <small>in</small></td>
					<td data-label="Centimetres" class="rg-size"><?= $h($rgUnit === 'cm' ? $rgV['Value'] : $rgV['Other']) ?> <small>cm</small></td>
					<?php endif; ?>
					<?php if ($rgJobs): ?><td data-label="Used for" class="rg-size-uses"><?= $h(implode(', ', $rgUses[$rgKey] ?? [])) ?></td><?php endif; ?>
					<td data-label="Last checked" class="rg-size-checked"><?= $rgV === null ? '' : $h($rgDate($rgV['CheckedAt'])) ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php endif; ?>
		<?php if ($rgExtras): ?>
		<p class="rg-extras">Would also help: <?= $h(implode(', ', array_map($rgShort, array_values(array_intersect(array_keys($Measures), array_keys($rgExtras)))))) ?>.</p>
		<?php endif; ?>
	</section>

	<?php if ($rgFigure !== '' || $rgStyle): ?>
	<section class="rg-card" aria-labelledby="rg-style-h">
		<h2 class="rg-h" id="rg-style-h">Drawing and style</h2>
		<?php if ($rgFigure !== ''): ?><div class="rg-sheet-figs"><?= $rgFigure ?></div><?php endif; ?>
		<?php if ($rgStyle): ?>
		<dl class="rg-facts">
		<?php foreach ($rgStyle as $rgKey): $rgF = $Fields[$rgKey]; $rgV = $rgValues[$rgKey]['Value']; ?>
			<div><dt><?= $h($rgF['label']) ?></dt><dd><?= $h($rgF['kind'] === 'text' ? $rgV : $rgOptions($rgKey, $rgV)) ?></dd></div>
		<?php endforeach; ?>
		</dl>
		<?php endif; ?>
	</section>
	<?php endif; ?>

	<?php if ($rgAccess['Level'] === 'full'): ?>
	<section class="rg-card rg-noprint" aria-labelledby="rg-ready-h">
		<h2 class="rg-h" id="rg-ready-h">What these sizes can make</h2>
		<ul class="rg-ready">
		<?php foreach ($Regalia['Readiness'] as $rgPiece => $rgR): ?>
			<li data-piece="<?= $h($rgPiece) ?>" data-state="<?= $h($rgR['State']) ?>">
				<strong><?= $h($rgPieceName($rgPiece)) ?></strong>
				<span><?= $h($rgReady($rgR)) ?></span>
			</li>
		<?php endforeach; ?>
		</ul>
	</section>
	<?php endif; ?>

	<?php if (isset($Assignments)): ?>
	<section class="rg-card rg-asg rg-noprint" id="rg-assignments" aria-labelledby="rg-asg-h">
		<h2 class="rg-h" id="rg-asg-h"><i class="fas fa-scissors" aria-hidden="true"></i> Jobs for makers</h2>
		<p class="rg-hint">A maker with a job can see that piece's sizes and the style for six months. <?= $h($rgPlayer['Persona']) ?> is not told.</p>
		<div class="rg-table-area">
			<table class="rg-table display" id="rg-asg-table">
				<thead><tr><th>Maker</th><th>Piece</th><th>Access ends</th><th class="rg-col-actions">Actions</th></tr></thead>
				<tbody>
				<?php foreach ($Assignments as $rgA): $rgExp = strtotime((string) $rgA['ExpiresAt']); ?>
					<tr data-assignment-id="<?= (int) $rgA['AssignmentId'] ?>">
						<td data-label="Maker"><a href="<?= UIR ?>Player/profile/<?= (int) $rgA['MakerId'] ?>"><?= $h($rgA['MakerPersona']) ?></a></td>
						<td data-label="Piece"><?= $h($rgA['Name']) ?><?php if ($rgA['Note'] !== ''): ?><div class="rg-hint"><?= $h($rgA['Note']) ?></div><?php endif; ?></td>
						<td data-label="Access ends" data-order="<?= (int) $rgExp ?>"><?= $rgExp ? $h(date('M j, Y', $rgExp)) : '' ?><?php if (!empty($rgA['Expired'])): ?> <span class="rg-pill rg-pill-expired">Expired</span><?php endif; ?></td>
						<td class="rg-col-actions">
							<span class="rg-row-actions">
								<button type="button" class="rg-btn rg-btn-small rg-btn-ghost rg-asg-renew" data-tip="Six more months from today">Renew</button>
								<button type="button" class="rg-btn rg-btn-small rg-btn-ghost rg-asg-remove">Remove</button>
							</span>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<div class="rg-add">
			<div class="rg-sfield-label">Give a maker a job</div>
			<div class="rg-add-row">
				<div class="rg-ac">
					<label class="rg-sr" for="rg-assign-search">Maker</label>
					<input type="text" id="rg-assign-search" class="rg-search" placeholder="Search any player by name" autocomplete="off">
					<input type="hidden" id="rg-assign-maker" value="">
					<div class="kn-ac-results" id="rg-assign-results" role="listbox"></div>
				</div>
				<label class="rg-sr" for="rg-assign-piece">Piece</label>
				<select id="rg-assign-piece" class="rg-select">
					<option value="">Choose a piece</option>
					<?php foreach ($PieceOptions as $rgGroup => $rgOpts): ?>
					<optgroup label="<?= $h($rgGroup) ?>">
						<?php foreach ($rgOpts as $rgOk => $rgOl): ?><option value="<?= $h($rgOk) ?>"><?= $h($rgOl) ?></option><?php endforeach; ?>
					</optgroup>
					<?php endforeach; ?>
				</select>
				<label class="rg-sr" for="rg-assign-label">Name, for Something else</label>
				<input type="text" id="rg-assign-label" class="rg-input rg-assign-text" maxlength="60" placeholder="Name it" hidden>
				<label class="rg-sr" for="rg-assign-note">Note for the maker</label>
				<input type="text" id="rg-assign-note" class="rg-input rg-assign-text" maxlength="500" placeholder="Note for the maker">
				<button type="button" class="rg-btn rg-btn-primary" id="rg-assign-btn" disabled>Give a maker a job</button>
			</div>
			<div class="rg-inline-msg" id="rg-assign-msg" role="status"></div>
		</div>
	</section>
	<?php endif; ?>

	<p class="rg-sheet-foot">Printed <?= $h(date('M j, Y')) ?>. Please destroy this sheet when you finish.</p>

	<div class="rg-toast" id="rg-toast" role="status" aria-live="polite" hidden></div>
</div>
<?php if (isset($Assignments)): ?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/ork-datatables.css?v=<?= filemtime(__DIR__ . '/style/ork-datatables.css') ?>">
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<?php endif; ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/regalia.js?v=<?= $rgJsV ?>"></script>
