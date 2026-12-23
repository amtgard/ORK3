<?php
/*
 * One player's sizes, read only, for an officer, coordinator or maker (the
 * player gets Regalia_profile.tpl at the same address). The measurements and
 * style the viewer may read, then, for officers and coordinators, the jobs
 * panel ($Assignments). Data from Controller_Regalia::profile.
 *
 * Everything user-supplied (names, values) is escaped here and in regalia.js.
 */
$h = fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$rgCssV = filemtime(__DIR__ . '/style/regalia.css');
$rgJsV = filemtime(__DIR__ . '/script/regalia.js');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(__DIR__ . '/style/revised.css') ?>">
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
$rgAccess = $Regalia['Access'];
$rgPlayer = $Regalia['Player'];
$rgPid = (int) $rgPlayer['MundaneId'];
$rgUnit = $Regalia['Unit'] === 'cm' ? 'cm' : 'in';
$rgValues = $Regalia['Values'];
$rgVisible = array_intersect_key($Fields, array_flip($Regalia['VisibleKeys']));
$rgVia = [
    'officer'     => 'You can see this as an officer over this player’s park or kingdom.',
    'coordinator' => 'You can see this as a regalia coordinator for this player’s kingdom.',
    'maker'       => 'You can see this because this player picked you as one of their makers.',
    'assignment'  => 'You can see the pieces you are assigned to make for this player.',
][$rgAccess['Via']] ?? '';
$rgNotice = 'Amtgard acknowledges that regalia may fit differently on different body types, including limb differences, users of mobility devices, etc. Please enter the best approximation of measurements as necessary and specify any special handling in the notes. Please do not enter private health information into the ORK.';
$rgShort = fn (string $key): string => mb_strtolower($Measures[$key]['short'], 'UTF-8');
?>
<div class="rg-page" id="rg-page"
	data-uir="<?= $h(UIR) ?>"
	data-player="<?= $rgPid ?>"
	data-kingdom="<?= (int) ($rgPlayer['KingdomId'] ?? 0) ?>">

	<header class="rg-head">
		<div class="rg-head-text">
			<?php if (in_array($rgAccess['Via'], ['assignment', 'maker'], true)): ?>
			<a class="rg-back" href="<?= UIR ?>Regalia/work"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to regalia work</a>
			<?php else: ?>
			<a class="rg-back" href="<?= UIR ?>Player/profile/<?= $rgPid ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to profile</a>
			<?php endif; ?>
			<div class="rg-eyebrow">Regalia</div>
			<h1 class="rg-title"><?= $h($rgPlayer['Persona']) ?></h1>
			<p class="rg-lede"><?= $h($rgVia) ?> Read only.</p>
		</div>
		<div class="rg-head-actions">
			<button type="button" class="rg-btn rg-btn-ghost" id="rg-print"><i class="fas fa-print" aria-hidden="true"></i> Print</button>
		</div>
	</header>

	<div class="rg-notice" role="note"><?= $h($rgNotice) ?></div>

	<section class="rg-card" aria-labelledby="rg-ready-h">
		<h2 class="rg-h" id="rg-ready-h">Pieces</h2>
		<ul class="rg-ready">
		<?php foreach ($Regalia['Readiness'] as $rgPiece => $rgR): ?>
			<li id="piece-<?= $h($rgPiece) ?>" data-piece="<?= $h($rgPiece) ?>" data-state="<?= $h($rgR['State']) ?>">
				<strong><?= $h($Pieces[$rgPiece]['name'] ?? $Pieces[$rgPiece]['label']) ?></strong>
				<span><?= $h($rgR['State'] === 'missing' ? 'Missing: ' . implode(', ', array_map($rgShort, $rgR['Missing'])) : ($rgR['State'] === 'ready' ? 'Ready' : 'No sizes needed')) ?></span>
			</li>
		<?php endforeach; ?>
		</ul>
	</section>

	<section class="rg-card" aria-labelledby="rg-sizes-h">
		<h2 class="rg-h" id="rg-sizes-h">Measurements</h2>
		<p class="rg-hint">Body measurements. No ease or seam allowance added.</p>
		<dl class="rg-sheet">
		<?php $rgN = 0; foreach ($Measures as $rgKey => $rgM): $rgN++; if (!isset($rgVisible[$rgKey])) { continue; } $rgV = $rgValues[$rgKey] ?? null; ?>
			<div class="rg-sheet-row" data-measure="<?= $h($rgKey) ?>">
				<dt><span class="rg-num"><?= $rgN ?></span> <?= $h($rgM['short']) ?></dt>
				<dd class="rg-value"><?php if ($rgV === null): ?><span class="rg-empty">Not given</span><?php else: ?><strong><?= $h($rgV['Value'] . ' ' . $rgUnit) ?></strong> <span class="rg-other-unit">(<?= $h($rgV['Other'] . ' ' . ($rgUnit === 'in' ? 'cm' : 'in')) ?>)</span><?php if ($rgV['Confirmed']): ?> <span class="rg-hint">Confirmed by the player</span><?php endif; ?><?php endif; ?></dd>
			</div>
		<?php endforeach; ?>
		</dl>
	</section>

	<section class="rg-card" aria-labelledby="rg-style-h">
		<h2 class="rg-h" id="rg-style-h">Style</h2>
		<dl class="rg-sheet">
		<?php foreach ($rgVisible as $rgKey => $rgF): if ($rgF['kind'] === 'length') { continue; } $rgV = $rgValues[$rgKey]['Value'] ?? ''; ?>
			<div class="rg-sheet-row">
				<dt><?= $h($rgF['label']) ?></dt>
				<dd class="rg-value rg-value-text"><?php
                    if ($rgV === '') {
                        echo '<span class="rg-empty">Not given</span>';
                    } elseif ($rgF['kind'] === 'choice') {
                        echo $h($rgF['options'][$rgV] ?? $rgV);
                    } elseif ($rgF['kind'] === 'multi') {
                        echo $h(implode(', ', array_map(static fn (string $k): string => $rgF['options'][$k] ?? $k, explode(',', $rgV))));
                    } else {
                        echo $h($rgV);
                    }
        ?></dd>
			</div>
		<?php endforeach; ?>
		</dl>
	</section>

	<?php if (isset($Assignments)): ?>
	<section class="rg-card rg-asg" id="rg-assignments" aria-labelledby="rg-asg-h">
		<h2 class="rg-h" id="rg-asg-h"><i class="fas fa-scissors" aria-hidden="true"></i> Regalia assignments</h2>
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
			<div class="rg-sfield-label">Assign a maker</div>
			<div class="rg-add-row">
				<div class="rg-ac">
					<label class="rg-sr" for="rg-assign-search">Maker</label>
					<input type="text" id="rg-assign-search" class="rg-search" placeholder="Search any player by name" autocomplete="off">
					<input type="hidden" id="rg-assign-maker" value="">
					<div class="kn-ac-results" id="rg-assign-results" role="listbox"></div>
				</div>
				<label class="rg-sr" for="rg-assign-piece">Piece</label>
				<select id="rg-assign-piece" class="rg-select">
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
				<button type="button" class="rg-btn rg-btn-primary" id="rg-assign-btn" disabled>Assign</button>
			</div>
			<div class="rg-inline-msg" id="rg-assign-msg" role="status"></div>
		</div>
	</section>
	<?php endif; ?>

	<div class="rg-toast" id="rg-toast" role="status" aria-live="polite" hidden></div>
</div>
<?php if (isset($Assignments)): ?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/ork-datatables.css?v=<?= filemtime(__DIR__ . '/style/ork-datatables.css') ?>">
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<?php endif; ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/regalia.js?v=<?= $rgJsV ?>"></script>
