<?php
/** Elections and althings for one kingdom or park. */
$vt_title = 'Elections & Althings'; $vt_scope = $scope;
$list_id  = ucfirst($scope['type']) . '_' . $scope['id'];
$vt_actions = $can_run && $enabled ? '<a class="vt-btn" href="' . UIR . 'Voting/create/' . $list_id . '&amp;type=althing">New althing</a><a class="vt-btn vt-btn-main" href="' . UIR . 'Voting/create/' . $list_id . '">New election</a>' : '';
$groups = ['open' => [], 'work' => [], 'published' => [], 'done' => []];
foreach ($events as $e) {
	$paused = $e['status'] === 'draft' && $e['reopened_at'] !== null;
	$groups[$e['status'] === 'open' || $paused ? 'open' : ($e['status'] === 'published' ? 'published'
		: ($e['status'] === 'cancelled' ? 'done' : ($e['can_manage'] ? 'work' : 'done')))][] = $e;
}
$heads = ['open' => 'Open now', 'work' => 'Being prepared or counted', 'published' => 'Results', 'done' => 'Other'];
include __DIR__ . '/_voting_head.tpl';
?>
	<?php if (!$enabled && $can_run && !$is_admin): ?>
	<div class="vt-note"><p><strong>You can hold elections and althings here, once online voting is turned on.</strong> It is off for this kingdom. Ask an ORK administrator to turn it on; they can do it from this page. Members do not see this page until then.</p></div>
	<?php endif; ?>
	<div id="vt-events" data-vt-section>
	<?php if (!$events): ?>
		<div class="vt-card vt-empty"><p>No elections or althings yet.<?= $can_run && $enabled ? ' For officers, start with New election. For proposals, New althing.' : '' ?></p></div>
	<?php endif; ?>
	<?php foreach ($groups as $g => $list): if (!$list) { continue; } ?>
		<section class="vt-card">
			<h2><?= $heads[$g] ?><?= $g === 'work' ? ' <span class="vt-muted vt-small">(only election managers see these)</span>' : '' ?></h2>
			<ul class="vt-list">
			<?php foreach ($list as $e): $id = (int) $e['voting_event_id']; [$css, $words] = Voting::statusLabel($e); ?>
				<li>
					<div>
						<strong><?= htmlspecialchars($e['title']) ?></strong>
						<div class="vt-meta">
							<span class="vt-status vt-status-<?= $css ?>"><?= $words ?></span>
							<span><?= $e['event_type'] === 'althing' ? 'Althing' : 'Election' ?></span>
							<?php if ($e['status'] === 'open'): ?><span>Closes <?= VotingClock::html($e['end_date']) ?></span>
							<?php elseif ($e['status'] === 'draft' && $e['reopened_at'] === null): ?><span>Opens <?= VotingClock::html($e['start_date']) ?></span>
							<?php elseif ($e['closed_at'] !== null): ?><span>Closed <?= VotingClock::html($e['closed_at']) ?></span><?php endif; ?>
							<?php if ($e['status'] === 'open' && (int) $e['voted']): ?><span>You have voted</span><?php endif; ?>
						</div>
					</div>
					<div class="vt-actions">
						<?php if ($e['status'] === 'open'): ?>
						<a class="vt-btn <?= (int) $e['voted'] ? '' : 'vt-btn-go' ?>" href="<?= UIR ?>Voting/event/<?= $id ?>"><?= (int) $e['voted'] ? 'See my ballot' : 'Vote' ?><span class="vt-sr">: <?= htmlspecialchars($e['title']) ?></span></a>
						<?php elseif ($e['status'] === 'published'): ?>
						<a class="vt-btn" href="<?= UIR ?>Voting/results/<?= $id ?>">See results<span class="vt-sr">: <?= htmlspecialchars($e['title']) ?></span></a>
						<?php elseif (!$e['can_manage']): ?>
						<a class="vt-btn" href="<?= UIR ?>Voting/event/<?= $id ?>">View<span class="vt-sr">: <?= htmlspecialchars($e['title']) ?></span></a>
						<?php endif; ?>
						<?php if ($e['can_manage']): ?>
						<a class="vt-btn" href="<?= UIR ?>Voting/<?= $e['status'] === 'draft' ? 'edit' : 'runner' ?>/<?= $id ?>"><?= $e['status'] === 'draft' ? 'Edit' : 'Manage' ?><span class="vt-sr">: <?= htmlspecialchars($e['title']) ?></span></a>
						<?php endif; ?>
					</div>
				</li>
			<?php endforeach; ?>
			</ul>
		</section>
	<?php endforeach; ?>
	</div>
	<?php if ($is_admin && $scope['type'] === 'kingdom'): ?>
	<section class="vt-card" id="vt-switch" data-vt-section>
		<h2>Online voting for this kingdom</h2>
		<p><?= $enabled
			? 'On. Officers of this kingdom and its parks can create elections and althings.'
			: 'Off. Officers cannot create elections here, and the kingdom and park pages do not link to them. Turn it on once you have checked this kingdom\'s voting rules.' ?></p>
		<form data-vt-action="set_kingdom_voting" data-vt-id="<?= $scope['id'] ?>" data-vt-done="Online voting is now <?= $enabled ? 'off' : 'on' ?>.">
			<input type="hidden" name="Enabled" value="<?= $enabled ? 0 : 1 ?>">
			<button type="submit" class="vt-btn<?= $enabled ? '' : ' vt-btn-main' ?>"><?= $enabled ? 'Turn off' : 'Turn on' ?></button>
		</form>
		<?php if ($enabled): ?><p class="vt-muted vt-small">Turning it off stops new elections. Voting that is already open carries on.</p><?php endif; ?>
	</section>
	<?php endif; ?>
<?php include __DIR__ . '/_voting_foot.tpl'; ?>
