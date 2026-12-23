<?php
/**
 * One race's result: the sentence first, then the figures, then how it was
 * counted. Shared by the published results and the manager's page.
 * Input: $entry from Voting::tally(). Every figure adds up to the ballots cast.
 */
$race = $entry['race']; $r = $entry['result']; $f = $entry['final']; $h = $entry['headline'];
$labels = array_column($race['choices'], 'label', 'id');
$gone   = array_column(array_filter($race['choices'], static fn ($c) => $c['withdrawn_at'] !== null), 'id');
$ranked = isset($r['rounds']);
$counts = $ranked ? ($r['rounds'][0]['counts'] ?? []) : ($r['counts'] ?? []);
$bars   = [];
if ($r['kind'] === 'confidence' && isset($r['yes'])) {
	$bars[] = ['Yes', $r['yes'], $f['outcome'] === 'pass', false];
	$bars[] = ['No', $r['no'], $f['outcome'] === 'fail', false];
} else {
	arsort($counts);
	foreach ($counts as $id => $n) {
		$bars[] = [($labels[$id] ?? 'Removed choice') . (in_array((int) $id, $gone, true) ? ' (withdrew)' : ''), $n, (int) $id === (int) $f['winner_id'], false];
	}
}
if ((int) $race['allow_none_of_above'] && $r['kind'] !== 'confidence' || ($r['nota'] ?? 0)) { $bars[] = ['None of the above', $r['nota'], $f['outcome'] === 'none_of_above', true]; }
if ((int) $race['allow_abstain'] || ($r['abstain'] ?? 0)) { $bars[] = ['Abstained', $r['abstain'] ?? 0, false, true]; }
if ($r['blank'] ?? 0) { $bars[] = ['Left blank', $r['blank'], false, true]; }
$total = array_sum(array_column($bars, 1));
$most  = max(1, ...array_column($bars ?: [[0, 0]], 1));
$modes = ['plurality' => 'The most votes wins.', 'majority' => 'More than half was needed to win.', 'irv' => 'Ranked choice: candidates are removed one round at a time until someone has more than half.'];
?>
<article class="vt-result">
	<h2 class="vt-result-race"><?= htmlspecialchars($race['title']) ?><?= (int) $race['is_non_binding'] ? ' (advisory)' : '' ?></h2>
	<p class="vt-result-title"><?= htmlspecialchars($h['title']) ?></p>
	<?php if ($h['detail'] !== ''): ?><p><?= htmlspecialchars($h['detail']) ?></p><?php endif; ?>
	<?php if ($f['note'] !== ''): ?><p class="vt-pre"><strong><?= ['tie' => 'How the tie was broken:', 'override' => 'Reason given:', 'runoff' => 'Note:'][$f['how']] ?? 'Note:' ?></strong> <?= htmlspecialchars($f['note']) ?></p><?php endif; ?>
	<?php if (!empty($f['runoff_event_id'])): ?><p><a href="<?= UIR ?>Voting/results/<?= (int) $f['runoff_event_id'] ?>">Go to the runoff</a></p><?php endif; ?>

	<?php if ($bars && $total): ?>
	<table class="vt-bars">
		<caption class="vt-sr"><?= $ranked ? 'First choices' : 'Votes' ?> for <?= htmlspecialchars($race['title']) ?></caption>
		<?php foreach ($bars as [$label, $n, $won, $minor]): ?>
		<tr class="<?= $won ? 'vt-won' : '' ?><?= $minor ? ' vt-other' : '' ?>">
			<th scope="row"><?= $won ? '✓ ' : '' ?><?= htmlspecialchars($label) ?></th>
			<td aria-hidden="true"><?php if ($n): ?><span class="vt-bar" style="width:<?= round($n / $most * 100, 1) ?>%"></span><?php endif; ?></td>
			<td class="vt-num"><?= (int) $n ?></td>
		</tr>
		<?php endforeach; ?>
		<tr class="vt-total"><th scope="row"><?= $ranked ? 'Ballots (first choices shown)' : 'Ballots' ?></th><td></td><td class="vt-num"><?= $total ?></td></tr>
	</table>
	<?php endif; ?>

	<?php if ($r['kind'] === 'confidence' && isset($r['yes'])): ?>
	<p class="vt-muted vt-small">Yes needs more than half<?= $r['denominator_basis'] === 'ballots_cast' ? ' of everyone who answered, abstentions included' : ' of the Yes and No votes' ?>.</p>
	<?php elseif (!$ranked && $race['race_type'] === 'position' && $r['kind'] === 'single'): ?>
	<p class="vt-muted vt-small"><?= $modes[$race['voting_mode']] ?? '' ?><?= $race['voting_mode'] === 'majority' && $race['majority_denominator'] === 'ballots_cast' ? ' Abstentions count toward the total.' : '' ?><?= $race['nota_counts_as'] === 'no' ? ' “None of the above” can win, which means nobody is chosen.' : '' ?></p>
	<?php endif; ?>
	<?php if (!empty($r['quorum'])): ?>
	<p class="vt-muted vt-small">Quorum: <?= (int) $r['quorum']['turnout'] ?> voted<?= $r['quorum']['required'] !== null ? ', ' . (int) $r['quorum']['required'] . ' needed' : '' ?>.<?= !empty($r['quorum']['overridden']) ? ' The election managers let the result stand: ' . htmlspecialchars($r['quorum']['note']) : '' ?></p>
	<?php endif; ?>

	<?php if ($ranked): ?>
	<details id="rounds-<?= (int) $race['voting_race_id'] ?>">
		<summary>See how the votes were counted</summary>
		<p class="vt-small"><?= $modes['irv'] ?> A ballot stops counting when everyone it ranked has been removed.</p>
		<div class="vt-rounds" tabindex="0" role="region" aria-label="Rounds for <?= htmlspecialchars($race['title']) ?>">
		<table class="vt-table">
			<thead><tr><th scope="col">Candidate</th><?php foreach ($r['rounds'] as $rd): ?><th scope="col" class="vt-num">Round <?= (int) $rd['round'] ?></th><?php endforeach; ?></tr></thead>
			<tbody>
			<?php foreach (array_keys($counts) as $id): ?>
			<tr><th scope="row"><?= htmlspecialchars($labels[$id] ?? 'Removed choice') ?></th>
				<?php foreach ($r['rounds'] as $rd): $in = isset($rd['counts'][$id]); ?>
				<td class="vt-num"><?= $in ? (int) $rd['counts'][$id] : '–' ?><?= in_array((int) $id, array_map('intval', $rd['eliminated_ids'] ?? []), true) ? '<br><span class="vt-small">removed</span>' : '' ?><?= (int) ($rd['winner'] ?? 0) === (int) $id ? '<br><span class="vt-small">wins</span>' : '' ?></td>
				<?php endforeach; ?>
			</tr>
			<?php endforeach; ?>
			<tr><th scope="row">Ballots with nobody left</th><?php foreach ($r['rounds'] as $rd): ?><td class="vt-num"><?= (int) $rd['exhausted_this_round'] ?></td><?php endforeach; ?></tr>
			</tbody>
		</table>
		</div>
		<?php foreach ($r['rounds'] as $rd): if (count($rd['eliminated_ids'] ?? []) > 1): ?>
		<p class="vt-small">Round <?= (int) $rd['round'] ?>: several candidates were removed together because, even combined, they could not catch the next one.</p>
		<?php elseif (!empty($rd['decided_by_officer'])): ?>
		<p class="vt-small">Round <?= (int) $rd['round'] ?>: last place was tied. An election manager removed <?= htmlspecialchars($labels[$rd['eliminated']] ?? '') ?>: <?= htmlspecialchars($rd['decision_note']) ?></p>
		<?php endif; endforeach; ?>
	</details>
	<?php endif; ?>
</article>
