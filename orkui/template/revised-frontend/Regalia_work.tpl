<?php
/*
 * The maker's Regalia work list: their open jobs as cards on a phone, then the
 * players who picked them as a maker. Data from Controller_Regalia::work:
 *   $Work        {Jobs: list<Regalia::jobs() + KeepsAccess>, PickedBy: list<{MundaneId, Persona}>}
 *   $ViewerId    the signed-in player, for the link to their own Regalia page
 *   $Error       set alone (with $ViewerId) when the list could not be read
 * Personas and notes are unescaped in the data; every one is escaped here.
 */
$h = fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$rwJobs = is_array($Work['Jobs'] ?? null) ? $Work['Jobs'] : [];
$rwPicked = is_array($Work['PickedBy'] ?? null) ? $Work['PickedBy'] : [];
$rwMe = (int) ($ViewerId ?? 0);
$rwToday = strtotime('today');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/../default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/regalia.css?v=<?= filemtime(__DIR__ . '/style/regalia.css') ?>">
<?php if ($rwJobs || $rwPicked): ?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/ork-datatables.css?v=<?= filemtime(__DIR__ . '/style/ork-datatables.css') ?>">
<?php endif; ?>

<div class="rg-page rg-work rp-root" id="rg-work" data-uir="<?= $h(UIR) ?>">
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-scissors rp-header-icon" aria-hidden="true"></i>
				<h1 class="rp-header-title">Regalia work</h1><button type="button" class="orkdoc-help-btn rg-noprint" data-tip="Learn more about Making Regalia for Others in the ORK help library." aria-label="Learn more about Making Regalia for Others in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('making-regalia')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button>
			</div>
		</div>
		<?php if ($rwMe > 0): ?>
		<div class="rp-header-actions">
			<a class="rp-btn-ghost" href="<?= UIR ?>Regalia/profile/<?= $rwMe ?>"><i class="fas fa-ruler" aria-hidden="true"></i> My regalia profile</a>
		</div>
		<?php endif; ?>
	</div>
	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i>
		<span>Pieces an officer or regalia coordinator sent you to make, and players who let you see their measurements. Open a sheet to read or print the sizes. Keep court pieces a surprise.</span>
	</div>

	<?php if (!empty($Error)): ?>
	<div class="rg-refusal" role="alert">
		<i class="fas fa-exclamation-circle" aria-hidden="true"></i>
		<p><?= $h($Error) ?></p>
	</div>
	<?php else: ?>
	<section class="rg-card rg-work-card" aria-labelledby="rg-work-asg-h">
		<h2 class="rg-h" id="rg-work-asg-h"><i class="fas fa-tasks" aria-hidden="true"></i> Your jobs</h2>
		<?php if (!$rwJobs): ?>
		<p class="rg-work-empty">No jobs right now. When an officer sends you one, it appears here with its sizes and court date.</p>
		<?php else: ?>
		<div class="rg-table-area">
			<table class="rg-table display" id="rg-work-table">
				<thead><tr><th>Piece</th><th>For</th><th>Award</th><th>Needed by</th><th>Sizes</th><th>Status</th><th class="rg-col-actions">Actions</th></tr></thead>
				<tbody>
				<?php foreach ($rwJobs as $rwA):
                    $rwPid = (int) $rwA['MundaneId'];
                    $rwExp = strtotime((string) $rwA['ExpiresAt']);
                    $rwSheet = UIR . 'Regalia/profile/' . $rwPid . '#piece-' . rawurlencode((string) $rwA['Piece']);
                    $rwDue = $rwA['CourtDate'] === '' ? 0 : (int) strtotime($rwA['CourtDate']);
                    $rwDays = $rwDue ? (int) round(($rwDue - $rwToday) / 86400) : 0;
                    $rwMissing = $rwA['Readiness']['State'] === 'missing' ? $rwA['Readiness']['Missing'] : [];
                    $rwStarted = $rwA['Status'] === 4;
                    $rwAward = implode(' · ', array_filter([$rwA['AwardName'], $rwA['CourtName']]));
                    ?>
					<tr data-assignment-id="<?= (int) $rwA['AssignmentId'] ?>" data-keeps="<?= empty($rwA['KeepsAccess']) ? 0 : 1 ?>">
						<td data-label="Piece"><strong><?= $h($rwA['Name']) ?></strong><?php if ($rwA['Note'] !== ''): ?><div class="rg-hint"><?= $h($rwA['Note']) ?></div><?php endif; ?></td>
						<td data-label="For"><a href="<?= $h($rwSheet) ?>"><?= $h($rwA['Persona']) ?></a></td>
						<td data-label="Award"><?= $h($rwAward !== '' ? $rwAward : 'No court') ?></td>
						<td data-label="Needed by" data-order="<?= $rwDue ?: 9999999999 ?>">
							<?php if (!$rwDue): ?>No date<?php else: ?>
							<?= $h(date('M j, Y', $rwDue)) ?>
							<div class="rg-hint"><?= $rwDays < 0 ? 'Court has passed' : ($rwDays === 0 ? 'Today' : $rwDays . ($rwDays === 1 ? ' day' : ' days')) ?></div>
							<?php endif; ?>
						</td>
						<td data-label="Sizes">
							<?php if ($rwMissing): ?>Missing <?= count($rwMissing) ?>: <?= $h(mb_strtolower(implode(', ', $rwMissing), 'UTF-8')) ?>
							<?php else: ?><?= $rwA['Readiness']['State'] === 'ready' ? 'Ready' : 'No sizes needed' ?><?php endif; ?>
							<?php if ($rwA['SizesChanged']): ?><span class="rg-pill rg-changed">Changed</span><?php endif; ?>
						</td>
						<td data-label="Status">
							<?= $rwStarted ? 'In progress' : 'Not started' ?>
							<?php if (!$rwA['IsSelf'] && $rwExp && $rwExp - time() <= 14 * 86400): ?><div class="rg-hint">Access ends <?= $h(date('M j', $rwExp)) ?></div><?php endif; ?>
							<?php if ($rwA['AskedAt'] !== null): ?><div class="rg-hint">Asked for sizes <?= $h(date('M j', strtotime($rwA['AskedAt']))) ?></div><?php endif; ?>
						</td>
						<td class="rg-col-actions">
							<span class="rg-row-actions">
								<a class="rg-btn rg-btn-small rg-btn-ghost" href="<?= $h($rwSheet) ?>"><i class="fas fa-file-alt" aria-hidden="true"></i> Open sheet</a>
								<?php if ($rwA['Status'] !== null && !$rwStarted): ?><button type="button" class="rg-btn rg-btn-small rg-btn-ghost rg-work-started">Started</button><?php endif; ?>
								<button type="button" class="rg-btn rg-btn-small rg-btn-primary rg-work-done">Done</button>
								<?php if (!$rwA['IsSelf']): ?>
								<?php if ($rwMissing && $rwA['AskedAt'] === null): ?><button type="button" class="rg-btn rg-btn-small rg-btn-ghost rg-work-ask">Ask the officer</button><?php endif; ?>
								<button type="button" class="rg-btn rg-btn-small rg-btn-ghost rg-work-decline">I cannot make this</button>
								<?php endif; ?>
							</span>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php endif; ?>
		<div class="rg-inline-msg" id="rg-work-msg" role="status"></div>
	</section>

	<section class="rg-card rg-work-card" aria-labelledby="rg-work-picked-h">
		<h2 class="rg-h" id="rg-work-picked-h"><i class="fas fa-user-check" aria-hidden="true"></i> Players who picked you</h2>
		<?php if (!$rwPicked): ?>
		<p class="rg-work-empty">No one has picked you as a maker yet.</p>
		<?php else: ?>
		<p class="rg-hint">These players let you see all of their measurements and style until they take you off their list.</p>
		<div class="rg-table-area">
			<table class="rg-table display" id="rg-work-picked-table">
				<thead><tr><th>Player</th><th class="rg-col-actions">Actions</th></tr></thead>
				<tbody>
				<?php foreach ($rwPicked as $rwP): $rwSheet = UIR . 'Regalia/profile/' . (int) $rwP['MundaneId']; ?>
					<tr>
						<td data-label="Player"><a href="<?= $h($rwSheet) ?>"><?= $h($rwP['Persona']) ?></a></td>
						<td class="rg-col-actions"><a class="rg-btn rg-btn-small rg-btn-ghost" href="<?= $h($rwSheet) ?>"><i class="fas fa-file-alt" aria-hidden="true"></i> Open sheet</a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php endif; ?>
	</section>
	<?php endif; ?>

	<div class="rg-toast" id="rg-toast" role="status" aria-live="polite" hidden></div>
</div>
<?php if ($rwJobs || $rwPicked): ?>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<?php endif; ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/regalia.js?v=<?= filemtime(__DIR__ . '/script/regalia.js') ?>"></script>
