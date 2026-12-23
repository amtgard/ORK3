<?php
/**
 * The event form's fields, for creating and editing.
 * Inputs: $form (field name => value), $errors (field name => message),
 * $locked (voting has opened before: some fields can no longer change).
 */
$errors = $errors ?? [];
$locked = !empty($locked);
$bad = static function ($f) use ($errors) {
	return isset($errors[$f]) ? ' aria-invalid="true" aria-describedby="err-' . $f . '"' : '';
};
$msg = static function ($f) use ($errors) {
	return isset($errors[$f]) ? '<div class="vt-error" id="err-' . $f . '">' . htmlspecialchars($errors[$f]) . '</div>' : '';
};
$zone  = VotingClock::zoneLabel();
$quorum = $form['QuorumType'] ?? 'none';
?>
<?php if (!$locked): ?>
<fieldset class="vt-set">
	<legend>What is it?</legend>
	<label class="vt-check"><input type="radio" name="EventType" value="election"<?= ($form['EventType'] ?? '') !== 'althing' ? ' checked' : '' ?>><span>Election<small>Members choose officers.</small></span></label>
	<label class="vt-check"><input type="radio" name="EventType" value="althing"<?= ($form['EventType'] ?? '') === 'althing' ? ' checked' : '' ?>><span>Althing<small>Members vote on proposals and questions.</small></span></label>
	<?= $msg('EventType') ?>
</fieldset>
<?php endif; ?>
<div class="vt-field">
	<label class="vt-label" for="ev-title">Title</label>
	<input class="vt-input" id="ev-title" name="Title" maxlength="255" value="<?= htmlspecialchars($form['Title'] ?? '') ?>"<?= $bad('Title') ?>>
	<div class="vt-help">For example, “Spring Crown Elections 2027”.</div>
	<?= $msg('Title') ?>
</div>
<div class="vt-field">
	<label class="vt-label" for="ev-desc">Description (optional)</label>
	<textarea class="vt-input" id="ev-desc" name="Description" rows="3"><?= htmlspecialchars($form['Description'] ?? '') ?></textarea>
	<div class="vt-help">Voters see this above the ballot.</div>
</div>
<div class="vt-row">
	<?php if (!$locked): ?>
	<div class="vt-field">
		<label class="vt-label" for="ev-start">Voting opens (<?= $zone ?>)</label>
		<input class="vt-input" type="datetime-local" id="ev-start" name="StartDate" value="<?= htmlspecialchars($form['StartDate'] ?? '') ?>"<?= $bad('StartDate') ?>>
		<?= $msg('StartDate') ?>
	</div>
	<?php endif; ?>
	<div class="vt-field">
		<label class="vt-label" for="ev-end">Voting closes (<?= $zone ?>)</label>
		<input class="vt-input" type="datetime-local" id="ev-end" name="EndDate" value="<?= htmlspecialchars($form['EndDate'] ?? '') ?>"<?= $bad('EndDate') ?>>
		<?= $msg('EndDate') ?>
	</div>
</div>
<p class="vt-help" style="margin-top:-8px">Enter times in <?= $zone ?>. Voters see them in their own time zone.</p>
<fieldset class="vt-set">
	<legend>Settings</legend>
	<label class="vt-check"><input type="checkbox" name="AllowProvisional" value="1"<?= !empty($form['AllowProvisional']) ? ' checked' : '' ?>><span>Accept ballots from members whose only problem is dues<small>The ballot is held, and counts by itself once their dues are recorded.</small></span></label>
	<?php if (!$locked): ?>
	<label class="vt-check"><input type="checkbox" name="HideResultsFromCandidateRunners" value="1"<?= !empty($form['HideResultsFromCandidateRunners']) ? ' checked' : '' ?>><span>Hide results from election managers who are candidates<small>They see the results when everyone else does. A candidate can never close voting, enter paper ballots, break a tie or publish.</small></span></label>
	<?php endif; ?>
</fieldset>
<?php if (!$locked): ?>
<div class="vt-field">
	<label class="vt-label" for="ev-quorum">How many people must vote for it to count? (quorum)</label>
	<select class="vt-input" id="ev-quorum" name="QuorumType">
		<option value="none"<?= $quorum === 'none' || $quorum === '' ? ' selected' : '' ?>>No minimum</option>
		<option value="count"<?= $quorum === 'count' ? ' selected' : '' ?>>A number of ballots</option>
		<option value="percent"<?= $quorum === 'percent' ? ' selected' : '' ?>>A percentage of eligible voters</option>
	</select>
	<div data-vt-when="QuorumType=count,percent" style="margin-top:8px">
		<label class="vt-label" for="ev-quorum-value">Minimum</label>
		<input class="vt-input" id="ev-quorum-value" name="QuorumValue" inputmode="decimal" value="<?= htmlspecialchars($form['QuorumValue'] ?? '') ?>"<?= $bad('QuorumValue') ?>>
		<?= $msg('QuorumValue') ?>
	</div>
</div>
<?php endif; ?>
