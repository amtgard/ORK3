<?php
/** Step 1 of making an election: what it is and when. The ballot comes next. */
$vt_title = 'New election or althing'; $vt_scope = $scope;
include __DIR__ . '/_voting_head.tpl';
?>
	<?php if ($Error !== ''): ?><div class="vt-note vt-note-bad" role="alert"><p><?= htmlspecialchars($Error) ?></p></div><?php endif; ?>
	<form class="vt-card" method="post" action="<?= UIR ?>Voting/create/<?= ucfirst($scope['type']) . '_' . $scope['id'] ?>" novalidate data-vt-keep>
		<input type="hidden" name="Action" value="create_event">
		<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($VotingCsrf) ?>">
		<?php include __DIR__ . '/_voting_event_fields.tpl'; ?>
		<div class="vt-actions">
			<button type="submit" class="vt-btn vt-btn-main">Create and add the ballot</button>
			<a class="vt-btn vt-btn-quiet" href="<?= $scope['list'] ?>">Cancel</a>
		</div>
		<p class="vt-help">Nobody can see or vote in it until you say the ballot is ready.</p>
	</form>
	<?php include __DIR__ . '/_voting_electorate.tpl'; ?>
<?php include __DIR__ . '/_voting_foot.tpl'; ?>
