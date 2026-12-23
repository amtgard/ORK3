<?php /** Who can vote here, by what rule. Inputs: $electorate, $scope. */ ?>
	<section class="vt-card">
		<h2>Who can vote</h2>
		<p><strong><?= (int) $electorate['count'] ?> <?= (int) $electorate['count'] === 1 ? 'member' : 'members' ?></strong> today. <?= htmlspecialchars($electorate['summary']) ?></p>
		<?php foreach ($electorate['caveats'] as $c): ?><p class="vt-note vt-note-warn"><?= htmlspecialchars($c) ?></p><?php endforeach; ?>
		<button type="button" class="vt-btn vt-btn-small" data-vt-roster="<?= ucfirst($scope['type']) . '_' . $scope['id'] ?>" data-vt-roster-into="vt-roster">See their names</button>
		<dialog class="vt-dialog" id="vt-roster-dialog" aria-labelledby="vt-roster-title">
			<h2 id="vt-roster-title">Who can vote today</h2>
			<div id="vt-roster" aria-live="polite"></div>
			<div class="vt-dialog-foot"><button type="button" class="vt-btn" data-vt-close>Close</button></div>
		</dialog>
	</section>
