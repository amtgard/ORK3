<?php
/**
 * The event form's fields, for creating and editing: a title and two dates,
 * with everything that has a sensible starting value under "More options".
 * Inputs: $form (field name => value), $locked (voting has opened before: some
 * fields can no longer change), $rules (VotingMode and AllowNoneOfAbove for all
 * offices, null values where they differ; null when there are no offices).
 */
$zone   = VotingClock::zoneLabel();
$quorum = $form['QuorumType'] ?? 'none';
?>
<div class="vt-field">
	<label class="vt-label" for="ev-title">Title</label>
	<input class="vt-input" id="ev-title" name="Title" maxlength="255" value="<?= htmlspecialchars($form['Title'] ?? '') ?>">
</div>
<div class="vt-row">
	<?php if (!$locked): ?>
	<div class="vt-field">
		<label class="vt-label" for="ev-start">Voting opens (<?= $zone ?>)</label>
		<input class="vt-input" type="datetime-local" id="ev-start" name="StartDate" value="<?= htmlspecialchars($form['StartDate'] ?? '') ?>" data-vt-moves="ev-end">
	</div>
	<?php endif; ?>
	<div class="vt-field">
		<label class="vt-label" for="ev-end">Voting closes (<?= $zone ?>)</label>
		<input class="vt-input" type="datetime-local" id="ev-end" name="EndDate" value="<?= htmlspecialchars($form['EndDate'] ?? '') ?>">
	</div>
</div>
<details id="ev-more">
	<summary>More options</summary>
	<div class="vt-field">
		<label class="vt-label" for="ev-desc">Message to voters (optional)</label>
		<textarea class="vt-input" id="ev-desc" name="Description" rows="3"><?= htmlspecialchars($form['Description'] ?? '') ?></textarea>
		<div class="vt-help">Shown above the ballot.</div>
	</div>
	<?php if ($rules !== null && !$locked) { include __DIR__ . '/_voting_race_settings.tpl'; } ?>
	<?php if (!$locked): ?>
	<div class="vt-field">
		<label class="vt-label" for="ev-quorum">How many people must vote for it to count? (quorum)</label>
		<select class="vt-input" id="ev-quorum" name="QuorumType">
			<option value="none">No minimum</option>
			<option value="count"<?= $quorum === 'count' ? ' selected' : '' ?>>A number of ballots</option>
			<option value="percent"<?= $quorum === 'percent' ? ' selected' : '' ?>>A percentage of eligible voters</option>
		</select>
		<div data-vt-when="QuorumType=count,percent" style="margin-top:8px">
			<label class="vt-label" for="ev-quorum-value">Minimum</label>
			<input class="vt-input" id="ev-quorum-value" name="QuorumValue" inputmode="decimal" value="<?= htmlspecialchars((string) ($form['QuorumValue'] ?? '')) ?>">
		</div>
	</div>
	<?php endif; ?>
	<label class="vt-check"><input type="checkbox" name="AllowProvisional" value="1"<?= !empty($form['AllowProvisional']) ? ' checked' : '' ?>><span>Accept ballots from members whose only problem is dues<small>The ballot is held, and counts by itself once their dues are recorded.</small></span></label>
</details>
