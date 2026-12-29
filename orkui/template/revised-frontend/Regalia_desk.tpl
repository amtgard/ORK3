<?php
/*
 * The Regalia Desk of a kingdom or park. Data from Controller_Regalia::desk:
 *   $Scope, $ScopeId
 *   $Desk      {Jobs, Counts} from RegaliaDesk::jobs: only recipients the viewer
 *              may send for, so never their own awards
 *   $Sizes     {Given, Active}, a count with no names
 *   $Reminder  the preview: {Status, Recipients, Message} or the reason it cannot go
 *   $CanCoordinators  may manage the kingdom's regalia coordinators
 *   $Error     set alone when the desk could not be read
 * Personas and notes are unescaped in the data; every one is escaped here.
 */
$h = fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$rdJobs = $Desk['Jobs'] ?? [];
$rdStatus = [0 => 'Pending', 1 => 'Assigned', 4 => 'In progress'];
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/../default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/regalia.css?v=<?= filemtime(__DIR__ . '/style/regalia.css') ?>">
<?php if ($rdJobs): ?>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/ork-datatables.css?v=<?= filemtime(__DIR__ . '/style/ork-datatables.css') ?>">
<?php endif; ?>

<div class="rg-page rg-work rg-desk rp-root" id="rg-desk" data-uir="<?= $h(UIR) ?>">
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-clipboard-list rp-header-icon" aria-hidden="true"></i>
				<h1 class="rp-header-title">Regalia Desk</h1><button type="button" class="orkdoc-help-btn rg-noprint" data-tip="Learn more about Managing Regalia as an Officer in the ORK help library." aria-label="Learn more about Managing Regalia as an Officer in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('managing-regalia')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button>
			</div>
		</div>
		<?php if (empty($Error)): ?>
		<div class="rp-header-actions">
			<a class="rp-btn-ghost" href="<?= UIR ?><?= $Scope === 'park' ? 'Park' : 'Kingdom' ?>/profile/<?= (int) $ScopeId ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to <?= $Scope === 'park' ? 'park' : 'kingdom' ?></a>
			<?php if (!empty($CanCoordinators)): ?>
			<a class="rp-btn-ghost" href="<?= UIR ?>Kingdom/profile/<?= (int) $ScopeId ?>#regalia-coordinators"><i class="fas fa-user-check" aria-hidden="true"></i> Regalia Coordinators</a>
			<?php endif; ?>
		</div>
		<?php endif; ?>
	</div>
	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i>
		<span>Unfinished pieces on upcoming, undated and recent courts. Your own awards are never listed here. Keep court pieces a surprise.</span>
	</div>

	<?php if (!empty($Error)): ?>
	<div class="rg-refusal" role="alert">
		<i class="fas fa-exclamation-circle" aria-hidden="true"></i>
		<p><?= $h($Error) ?></p>
	</div>
	<?php else: ?>
	<ul class="rg-counts">
		<?php foreach (['NeedsMaker' => 'Needs a maker', 'NotSent' => 'Not sent', 'WaitingSizes' => 'Waiting on sizes', 'InProgress' => 'In progress'] as $rdKey => $rdLabel): ?>
		<li data-count="<?= $rdKey ?>"><strong><?= (int) $Desk['Counts'][$rdKey] ?></strong> <span><?= $rdLabel ?></span></li>
		<?php endforeach; ?>
	</ul>

	<section class="rg-card rg-work-card" aria-labelledby="rg-desk-jobs-h">
		<h2 class="rg-h" id="rg-desk-jobs-h"><i class="fas fa-tasks" aria-hidden="true"></i> Jobs</h2>
		<?php if (!$rdJobs): ?>
		<p class="rg-work-empty">No unfinished pieces. Pieces added to a court in the Court Planner appear here.</p>
		<?php else: ?>
		<div class="rg-table-area">
			<table class="rg-table display" id="rg-desk-table">
				<thead><tr><th>Piece</th><th>For</th><th>Award</th><th>Court</th><th>Maker</th><th>Sizes</th><th>Status</th><th>Sent</th><th class="rg-col-actions">Actions</th></tr></thead>
				<tbody>
				<?php foreach ($rdJobs as $rdJ):
				    $rdDue = $rdJ['CourtDate'] === '' ? 0 : (int) strtotime($rdJ['CourtDate']);
				    $rdState = $rdJ['Readiness']['State'] ?? 'fits_anyone';
				    $rdSent = (string) ($rdJ['Sent'] ?? 'none');
				    $rdUntil = empty($rdJ['SentUntil']) ? '' : date('M j, Y', (int) strtotime($rdJ['SentUntil']));
				    $rdMayGo = $rdJ['SendBlock'] === null
				        && $rdSent !== 'open' && !($rdSent === 'self' && $rdJ['Mine']);
				    // The viewer sees these sizes by their office, so their own job is not "shared".
				    $rdOnMine = $rdJ['Mine'] && in_array($rdSent, ['open', 'self'], true);
				    ?>
					<tr data-item-id="<?= (int) $rdJ['ItemId'] ?>" data-maker-id="<?= (int) $rdJ['MakerId'] ?>" data-piece="<?= $h($rdJ['Piece']) ?>"
						data-name="<?= $h($rdJ['Name']) ?>" data-for="<?= $h($rdJ['Persona']) ?>" data-maker="<?= $h($rdJ['MakerPersona']) ?>" data-mine="<?= $rdJ['Mine'] ? 1 : 0 ?>">
						<td data-label="Piece"><strong><?= $h($rdJ['Name']) ?></strong><?php if ($rdJ['Notes'] !== ''): ?><div class="rg-hint"><?= $h($rdJ['Notes']) ?></div><?php endif; ?></td>
						<td data-label="For"><a href="<?= UIR ?>Regalia/profile/<?= (int) $rdJ['MundaneId'] ?>"><?= $h($rdJ['Persona']) ?></a></td>
						<td data-label="Award"><?= $h($rdJ['AwardName']) ?></td>
						<td data-label="Court" data-order="<?= $rdDue ?: 9999999999 ?>"><?= $h($rdJ['CourtName']) ?><div class="rg-hint"><?= $rdDue ? $h(date('M j, Y', $rdDue)) : 'No date' ?></div></td>
						<td data-label="Maker"><?= $rdJ['MakerId'] > 0 ? $h($rdJ['MakerPersona']) : 'Needs a maker' ?></td>
						<td data-label="Sizes">
							<?php if ($rdState === 'missing'): ?>Missing <?= count($rdJ['Readiness']['Missing']) ?>: <?= $h(mb_strtolower(implode(', ', $rdJ['Readiness']['Missing']), 'UTF-8')) ?>
							<?php else: ?><?= $rdState === 'ready' ? 'Ready' : 'No sizes needed' ?><?php endif; ?>
						</td>
						<td data-label="Status"><?= $rdStatus[$rdJ['Status']] ?? 'Pending' ?></td>
						<td data-label="Sent">
							<?= $rdOnMine ? 'On your work list' : ['none' => 'Not sent', 'open' => 'Sent', 'self' => 'On their work list', 'expired' => 'Access ran out', 'ended' => 'Sharing stopped'][$rdSent] ?>
							<?php if ($rdSent === 'open' && !$rdOnMine && $rdUntil !== ''): ?><div class="rg-hint">until <?= $h($rdUntil) ?></div><?php endif; ?>
						</td>
						<td class="rg-col-actions">
							<span class="rg-row-actions">
								<?php if ($rdMayGo): ?><button type="button" class="rg-btn rg-btn-small rg-btn-primary rg-desk-send"><?= $rdJ['Mine'] ? 'Add to my work list' : (in_array($rdSent, ['expired', 'ended'], true) ? 'Send again' : 'Send') ?></button><?php endif; ?>
								<?php if ($rdOnMine || in_array($rdSent, ['open', 'expired'], true)): ?><button type="button" class="rg-btn rg-btn-small rg-btn-ghost rg-desk-stop"><?= $rdOnMine ? 'Take it off' : 'Stop sharing' ?></button><?php endif; ?>
								<?php if ($rdJ['CanPlan']): ?><a class="rg-btn rg-btn-small rg-btn-ghost" href="<?= UIR ?>Court/detail/<?= (int) $rdJ['CourtId'] ?>">Open in Court Planner</a><?php endif; ?>
							</span>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php endif; ?>
		<div class="rg-inline-msg" id="rg-desk-msg" role="status"></div>
	</section>

	<section class="rg-card rg-work-card" aria-labelledby="rg-desk-sizes-h">
		<h2 class="rg-h" id="rg-desk-sizes-h"><i class="fas fa-ruler" aria-hidden="true"></i> Sizes</h2>
		<p><?= (int) $Sizes['Given'] ?> of <?= (int) $Sizes['Active'] ?> active players have given the starter sizes.</p>
		<h3 class="rg-desk-sub">Group reminder</h3>
		<?php if ($Reminder['Status'] === 0): ?>
		<p class="rg-hint">It goes to <?= (int) $Reminder['Recipients'] ?> players whose starter sizes are missing and who have not opted out. It says:</p>
		<blockquote class="rg-desk-quote"><?= $h($Reminder['Message']) ?></blockquote>
		<span class="rg-row-actions"><button type="button" class="rg-btn rg-btn-primary" id="rg-desk-remind" data-scope="<?= $h($Scope) ?>" data-id="<?= (int) $ScopeId ?>" data-count="<?= (int) $Reminder['Recipients'] ?>">Remind <?= (int) $Reminder['Recipients'] ?> players</button></span>
		<?php else: ?>
		<p class="rg-hint"><?= $h($Reminder['Error'] ?? '') ?></p>
		<?php endif; ?>
		<div class="rg-inline-msg" id="rg-remind-msg" role="status"></div>
	</section>
	<?php endif; ?>

	<div class="rg-toast" id="rg-toast" role="status" aria-live="polite" hidden></div>
</div>
<?php if ($rdJobs): ?>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<?php endif; ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/regalia.js?v=<?= filemtime(__DIR__ . '/script/regalia.js') ?>"></script>
