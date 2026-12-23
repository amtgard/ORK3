<?php
$vt_title = $message_title; $vt_scope = $scope ?? null;
$vt_event = ($event ?? null) && in_array($event['status'], ['closed', 'unpublished', 'cancelled'], true) ? $event : null;
include __DIR__ . '/_voting_head.tpl';
?>
	<div class="vt-card"><p><?= htmlspecialchars($message_text) ?></p></div>
	<?php if (!empty($can_manage)): ?><p><a href="<?= UIR ?>Voting/runner/<?= (int) $event_id ?>">Manage this election</a></p><?php endif; ?>
<?php include __DIR__ . '/_voting_foot.tpl'; ?>
