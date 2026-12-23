<?php /** Cancel an event, with a reason members will see. Opened by data-vt-open="dlg-cancel". */ ?>
<dialog class="vt-dialog" id="dlg-cancel" aria-labelledby="dlg-cancel-title">
	<form data-vt-action="cancel_event" data-vt-id="<?= $event_id ?>" data-vt-then="go" data-vt-go="<?= UIR ?>Voting/runner/<?= $event_id ?>">
		<h2 id="dlg-cancel-title">Cancel “<?= htmlspecialchars($event['title']) ?>”?</h2>
		<p>Voting stops for good and no results are published. This cannot be undone.</p>
		<div class="vt-field"><label class="vt-label" for="cancel-reason">Why? Members will see this.</label><textarea class="vt-input" id="cancel-reason" name="Reason"></textarea></div>
		<div class="vt-dialog-foot"><button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Keep it</button><button type="submit" class="vt-btn vt-btn-danger">Cancel the <?= $event['event_type'] ?></button></div>
	</form>
</dialog>
