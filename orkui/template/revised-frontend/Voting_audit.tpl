<?php
/** Everything that has happened to an event, in plain sentences. */
$vt_title = 'History: ' . $event['title']; $vt_scope = $scope;
$vt_actions = '<a class="vt-btn" href="' . UIR . 'Voting/runner/' . $event_id . '">Back</a>';
include __DIR__ . '/_voting_head.tpl';
?>
	<?php if (!$is_admin): ?><p class="vt-muted">Voters' names are left out of ballots cast and of held ballots.</p><?php endif; ?>
	<div class="vt-card">
		<table class="vt-table vt-stack-table">
			<thead><tr><th scope="col">When</th><th scope="col">Who</th><th scope="col">What happened</th></tr></thead>
			<tbody>
			<?php foreach ($rows as $r): ?>
			<tr><td class="vt-muted"><?= VotingClock::html($r['when']) ?></td><td><?= htmlspecialchars($r['actor']) ?></td><td><?= htmlspecialchars($r['sentence']) ?></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
<?php include __DIR__ . '/_voting_foot.tpl'; ?>
