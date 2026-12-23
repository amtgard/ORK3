<?php
/*
 * The maker's Regalia work list: the pieces they are assigned to make (with
 * when access ends, and "Mark piece done"), then the players who picked them
 * as a maker. Data from Controller_Regalia::work:
 *   $Work     {Assigned: list<{AssignmentId, MundaneId, Persona, Piece, Name, Note, ExpiresAt}>,
 *              PickedBy: list<{MundaneId, Persona}>}
 *   $ViewerId the signed-in player, for the link to their own Regalia page
 *   $Error    set alone (with $ViewerId) when the list could not be read
 * Personas are unescaped in the data; every one is escaped here.
 */
$h = fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$rwAssigned = is_array($Work['Assigned'] ?? null) ? $Work['Assigned'] : [];
$rwPicked = is_array($Work['PickedBy'] ?? null) ? $Work['PickedBy'] : [];
$rwMe = (int) ($ViewerId ?? 0);
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/../default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/regalia.css?v=<?= filemtime(__DIR__ . '/style/regalia.css') ?>">
<?php if ($rwAssigned): ?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/ork-datatables.css?v=<?= filemtime(__DIR__ . '/style/ork-datatables.css') ?>">
<?php endif; ?>

<div class="rg-page rg-work rp-root" id="rg-work" data-uir="<?= $h(UIR) ?>">
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-scissors rp-header-icon" aria-hidden="true"></i>
				<h1 class="rp-header-title">Regalia work</h1>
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
		<span>Pieces an officer or regalia coordinator assigned you to make, and players who let you see their measurements. Open a player to read or print their sheet. When a piece is finished, mark it done: your access to that piece ends.</span>
	</div>

	<?php if (!empty($Error)): ?>
	<div class="rg-refusal" role="alert">
		<i class="fas fa-exclamation-circle" aria-hidden="true"></i>
		<p><?= $h($Error) ?></p>
	</div>
	<?php else: ?>
	<section class="rg-card rg-work-card" aria-labelledby="rg-work-asg-h">
		<h2 class="rg-h" id="rg-work-asg-h"><i class="fas fa-tasks" aria-hidden="true"></i> Assigned to you</h2>
		<?php if (!$rwAssigned): ?>
		<p class="rg-work-empty">Nothing is assigned to you right now.</p>
		<?php else: ?>
		<p class="rg-hint">Each assignment shows you that piece's measurements and the player's style, until access ends or you mark the piece done.</p>
		<div class="rg-table-area">
			<table class="rg-table display" id="rg-work-table">
				<thead><tr><th>Player</th><th>Piece</th><th>Access ends</th><th class="rg-col-actions">Actions</th></tr></thead>
				<tbody>
				<?php foreach ($rwAssigned as $rwA):
                    $rwPid = (int) $rwA['MundaneId'];
                    $rwG = (string) $rwA['Piece'];
                    $rwExp = strtotime((string) $rwA['ExpiresAt']);
                    $rwSheet = UIR . 'Regalia/profile/' . $rwPid . '#piece-' . rawurlencode($rwG);
                    ?>
					<tr data-assignment-id="<?= (int) $rwA['AssignmentId'] ?>">
						<td data-label="Player"><a href="<?= $h($rwSheet) ?>"><?= $h($rwA['Persona']) ?></a></td>
						<td data-label="Piece"><?= $h($rwA['Name']) ?><?php if ($rwA['Note'] !== ''): ?><div class="rg-hint"><?= $h($rwA['Note']) ?></div><?php endif; ?></td>
						<td data-label="Access ends" data-order="<?= (int) $rwExp ?>"><?= $rwExp ? $h(date('M j, Y', $rwExp)) : '' ?></td>
						<td class="rg-col-actions">
							<span class="rg-row-actions">
								<a class="rg-btn rg-btn-small rg-btn-ghost" href="<?= $h($rwSheet) ?>"><i class="fas fa-file-alt" aria-hidden="true"></i> Open sheet</a>
								<button type="button" class="rg-btn rg-btn-small rg-btn-ghost rg-work-done" data-tip="Your access to this piece ends">Mark piece done</button>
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
		<ul class="rg-makers rg-work-picked">
			<?php foreach ($rwPicked as $rwP): ?>
			<li class="rg-maker">
				<a href="<?= UIR ?>Regalia/profile/<?= (int) $rwP['MundaneId'] ?>"><?= $h($rwP['Persona']) ?></a>
				<span class="rg-row-actions">
					<a class="rg-btn rg-btn-small rg-btn-ghost" href="<?= UIR ?>Regalia/profile/<?= (int) $rwP['MundaneId'] ?>"><i class="fas fa-file-alt" aria-hidden="true"></i> Open sheet</a>
				</span>
			</li>
			<?php endforeach; ?>
		</ul>
		<?php endif; ?>
	</section>
	<?php endif; ?>

	<div class="rg-toast" id="rg-toast" role="status" aria-live="polite" hidden></div>
</div>
<?php if ($rwAssigned): ?>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<?php endif; ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/regalia.js?v=<?= filemtime(__DIR__ . '/script/regalia.js') ?>"></script>
