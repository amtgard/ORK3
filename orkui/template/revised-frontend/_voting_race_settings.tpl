<?php
/** How a race is voted on and counted. Inputs: $race (or [] for a new one), $uid (unique id prefix), $has_votes. */
$type = $race['race_type'] ?? '';
$mode = $race['voting_mode'] ?? 'plurality';
$has_votes = !empty($has_votes);
$counting = [
	'plurality' => ['Most votes wins', 'Each voter picks one. Whoever gets the most votes wins, even with less than half.'],
	'majority'  => ['More than half', 'Each voter picks one. The winner needs more than half; if nobody gets there, you choose what happens next.'],
	'irv'       => ['Ranked choice', 'Voters rank the candidates. The last-placed candidate is removed and their votes move to each voter\'s next choice, until someone has more than half.'],
];
?>
<?php if ($type === '' || $type === 'position'): ?>
<fieldset class="vt-set"<?= $type === '' ? ' data-vt-when="RaceType=position"' : '' ?>>
	<legend>How is the winner decided?</legend>
	<?php foreach ($counting as $m => [$label, $help]): ?>
	<label class="vt-check"><input type="radio" name="VotingMode" value="<?= $m ?>"<?= $mode === $m ? ' checked' : '' ?><?= $has_votes ? ' disabled' : '' ?>><span><?= $label ?><small><?= $help ?></small></span></label>
	<?php endforeach; ?>
	<p class="vt-help">With only one candidate, members vote Yes or No whichever you pick, and Yes needs more than half.</p>
</fieldset>
<?php endif; ?>
<fieldset class="vt-set">
	<legend>Options for voters</legend>
	<label class="vt-check"><input type="checkbox" name="AllowAbstain" value="1"<?= !isset($race['allow_abstain']) || (int) $race['allow_abstain'] ? ' checked' : '' ?>><span>Offer “Abstain”<small>Counts as turning up, but for nobody.</small></span></label>
	<?php if ($type !== 'yesno'): ?>
	<div<?= $type === '' ? ' data-vt-when="RaceType=position,multichoice"' : '' ?>>
		<label class="vt-check"><input type="checkbox" name="AllowNoneOfAbove" value="1"<?= (int) ($race['allow_none_of_above'] ?? 0) ? ' checked' : '' ?>><span>Offer “None of the above”<small>Not shown when there is only one candidate; voting No does that job.</small></span></label>
		<div<?= $type !== 'multichoice' ? ' data-vt-when="VotingMode=plurality,majority,"' : '' ?>>
			<label class="vt-label" for="<?= $uid ?>-nota">If “None of the above” is offered, it</label>
			<select class="vt-input" id="<?= $uid ?>-nota" name="NotaCountsAs"<?= $has_votes ? ' disabled' : '' ?>>
				<option value="">is only reported; a candidate still wins</option>
				<option value="no"<?= ($race['nota_counts_as'] ?? '') === 'no' ? ' selected' : '' ?>>can win, which means nobody is chosen</option>
			</select>
		</div>
	</div>
	<?php endif; ?>
</fieldset>
<?php if ($type !== 'multichoice'): ?>
<div class="vt-field"<?= $type === '' ? ' data-vt-when="VotingMode=majority"' : ($type === 'position' ? ' data-vt-when="VotingMode=majority"' : '') ?>>
	<label class="vt-label" for="<?= $uid ?>-basis">“More than half” of what?</label>
	<select class="vt-input" id="<?= $uid ?>-basis" name="MajorityBasis"<?= $has_votes ? ' disabled' : '' ?>>
		<option value="choice_votes">Of the votes for someone (abstentions do not matter)</option>
		<option value="ballots_cast"<?= ($race['majority_denominator'] ?? '') === 'ballots_cast' ? ' selected' : '' ?>>Of everyone who answered (an abstention makes it harder to win)</option>
	</select>
</div>
<?php endif; ?>
<label class="vt-check"><input type="checkbox" name="IsNonBinding" value="1"<?= (int) ($race['is_non_binding'] ?? 0) ? ' checked' : '' ?>><span>Advisory only<small>Tells voters the result is a guide, not a decision.</small></span></label>
<?php if ($has_votes): ?><p class="vt-help">Members have already voted here, so how it is counted cannot change.</p><?php endif; ?>
