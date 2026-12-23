<?php
/**
 * One race on a ballot. The voter's ballot, the paper ballot form and the
 * officer's preview all use this, so they always match.
 *
 * Inputs: $race (with 'kind' and all its 'choices'), $number, $prefix (keeps
 * ids unique on the page), $vote (what is chosen already, or null),
 * $flag (a line shown in the race's heading, optional), $race_note (optional).
 */
$rid     = (int) $race['voting_race_id'];
$shape   = $race['kind'];
$is_seat = $race['race_type'] === 'position';
$running = VotingTally::running($race['choices']);
$gone    = array_filter($race['choices'], static fn ($c) => $c['withdrawn_at'] !== null);
$picked  = $vote['choice_ids'] ?? [];
$name    = $prefix . '_race_' . $rid;
$other   = [];
$nota_note = '<small>If this wins, nobody is ' . ($is_seat ? 'elected' : 'chosen') . '.</small>';
if ((int) $race['allow_none_of_above'] && $shape !== 'confidence') {
	$other['nota'] = 'None of the above';
}
$other['abstain'] = 'Abstain';
if ($shape === 'confidence' && $is_seat) {
	$options = [(string) $running[0]['id'] => 'Yes', 'nota' => 'No'];
	$how     = 'Only ' . $running[0]['label'] . ' is standing. Should they be elected?';
} else {
	$options = array_column($running, 'label', 'id');
	$how     = ['confidence' => 'Vote Yes or No.', 'single' => $is_seat ? 'Choose one candidate.' : 'Choose one option.', 'ranked' => ''][$shape];
}
$checked = !empty($vote['is_abstain']) ? 'abstain' : (!empty($vote['is_none_of_above']) ? 'nota' : ($shape === 'ranked' ? '' : (string) ($picked[0] ?? '')));
$ranked  = array_values(array_intersect($picked, array_column($running, 'id')));
?>
<fieldset class="vt-race" data-race="<?= $rid ?>" data-kind="<?= $shape ?>" data-title="<?= htmlspecialchars($race['title']) ?>"<?= $shape === 'ranked' ? ' data-ranked="' . implode(',', $ranked) . '"' : '' ?>>
	<legend>
		<?php if (!empty($flag)): ?><div class="vt-race-flag"><?= htmlspecialchars($flag) ?></div><?php endif; ?>
		<h2><?= (int) $number ?>. <?= htmlspecialchars($race['title']) ?></h2>
	</legend>
	<?php if (trim((string) $race['rationale']) !== ''): ?><p class="vt-pre"><?= htmlspecialchars($race['rationale']) ?></p><?php endif; ?>
	<?php if ($how !== ''): ?><p class="vt-how"><?= htmlspecialchars($how) ?></p><?php endif; ?>
	<?php foreach ($gone as $c): ?><p class="vt-muted"><?= htmlspecialchars($c['label']) ?> has withdrawn.<?= in_array($c['id'], $picked, true) ? ($shape === 'ranked' ? ' They were in your ranking and will be skipped.' : ' Your earlier vote for them no longer counts, so please choose again.') : '' ?></p><?php endforeach; ?>
	<?php if (!empty($race_note)): ?><p class="vt-race-flag"><?= htmlspecialchars($race_note) ?></p><?php endif; ?>

	<?php if ($shape === 'ranked'): ?>
	<ol class="vt-ranks" aria-label="Your ranking for <?= htmlspecialchars($race['title']) ?>"></ol>
	<p class="vt-rank-hint vt-how"></p>
	<div class="vt-options">
		<?php foreach ($options as $id => $label): ?>
		<button type="button" class="vt-add" data-id="<?= $id ?>" data-name="<?= htmlspecialchars($label) ?>"><?= htmlspecialchars($label) ?> <small></small></button>
		<?php endforeach; ?>
		<?php foreach ($other as $value => $label): ?>
		<label class="vt-option vt-option-other"><input type="checkbox" data-vt-other value="<?= $value ?>"<?= $checked === $value ? ' checked' : '' ?>> <span><?= $label ?><?= $value === 'nota' ? $nota_note : '' ?></span></label>
		<?php endforeach; ?>
	</div>
	<?php else: ?>
	<div class="vt-options<?= count($options) + count($other) > 4 ? ' vt-options-two' : '' ?>">
		<?php foreach ($options + $other as $value => $label): $value = (string) $value; ?>
		<label class="vt-option<?= isset($other[$value]) ? ' vt-option-other' : '' ?>"><input type="radio" name="<?= $name ?>" value="<?= $value ?>"<?= $checked === $value ? ' checked' : '' ?>> <span><?= htmlspecialchars($label) ?><?= $value === 'nota' && isset($other['nota']) ? $nota_note : '' ?><?php if ($shape === 'confidence' && $is_seat && !isset($other[$value])): ?><span class="vt-sr">, <?= htmlspecialchars($running[0]['label']) ?></span><?php endif; ?></span></label>
		<?php endforeach; ?>
	</div>
	<?php endif; ?>
	<button type="button" class="vt-btn-link" data-vt-clear hidden>Clear my answer</button>
</fieldset>
<?php unset($flag, $race_note); ?>
