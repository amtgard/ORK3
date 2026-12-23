<?php
/**
 * How the winner is decided, for one race or for every office at once.
 * Inputs: $rules (VotingMode or null, AllowNoneOfAbove or null; null means the
 * offices differ), and optionally $rules_locked (someone has voted)
 * and $rules_pick_one (a pick-one question: always most votes).
 */
$counting = [
	'plurality' => ['Most votes wins', 'Even with less than half.'],
	'majority'  => ['More than half', 'If nobody gets there, you choose what happens next.'],
	'irv'       => ['Ranked choice', 'Voters rank the candidates. Last place is removed and those votes move to each voter\'s next choice, until someone has more than half.'],
];
$off = !empty($rules_locked) ? ' disabled' : '';
?>
<?php if (empty($rules_pick_one)): ?>
<fieldset class="vt-set">
	<legend>With two or more candidates, who wins?</legend>
	<?php if ($rules['VotingMode'] === null): ?><p class="vt-help">Your offices use different rules now. Choosing one here changes them all.</p><?php endif; ?>
	<?php foreach ($counting as $m => [$label, $help]): ?>
	<label class="vt-check"><input type="radio" name="VotingMode" value="<?= $m ?>"<?= $rules['VotingMode'] === $m ? ' checked' : '' ?><?= $off ?>><span><?= $label ?><small><?= $help ?></small></span></label>
	<?php endforeach; ?>
</fieldset>
<?php endif; ?>
<?php if ($rules['AllowNoneOfAbove'] !== null): ?>
<label class="vt-check"><input type="checkbox" name="AllowNoneOfAbove" value="1"<?= $rules['AllowNoneOfAbove'] ? ' checked' : '' ?><?= $off ?>><span>Offer “None of the above”<small>If it wins, nobody is <?= empty($rules_pick_one) ? 'elected. With one candidate, voting No already does this.' : 'chosen.' ?></small></span></label>
<?php endif; ?>
<?php if ($off): ?><p class="vt-help">Members have already voted here, so this cannot change.</p><?php endif; ?>
<?php unset($rules_locked, $rules_pick_one); ?>
