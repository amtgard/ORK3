<?php
/** Published results, for anyone. */
$vt_title = $event['title']; $vt_scope = $scope; $vt_event = $event;
$vt_actions = '<button type="button" class="vt-btn" data-vt-copy="' . UIR . 'Voting/results/' . $event_id . '">Copy link</button>'
	. ($can_manage ? '<a class="vt-btn" href="' . UIR . 'Voting/runner/' . $event_id . '">Manage</a>' : '');
$eligible = (int) $event['eligible_count']; $cast = (int) $event['ballots_cast'];
include __DIR__ . '/_voting_head.tpl';
?>
	<section class="vt-card" aria-label="Results">
		<?php foreach ($tally as $entry) { include __DIR__ . '/_voting_result_race.tpl'; } ?>
	</section>
	<section class="vt-card">
		<h2>Turnout</h2>
		<p><strong><?= $cast ?></strong> of <?= $eligible ?> eligible members voted<?= $eligible ? ' (' . round($cast / $eligible * 100) . '%)' : '' ?>.<?= (int) $event['paper_ballots'] ? ' ' . (int) $event['paper_ballots'] . ' ' . ((int) $event['paper_ballots'] === 1 ? 'was a paper ballot' : 'were paper ballots') . ' typed in by an election manager.' : '' ?></p>
		<p class="vt-muted">Published <?= VotingClock::html($event['published_at']) ?>.</p>
	</section>
	<?php if ($my_ballot): ?>
	<section class="vt-card">
		<details id="vt-mine"><summary>Your recorded ballot</summary>
			<p class="vt-muted">Only you see this here. Received <?= VotingClock::html($my_ballot_row['submitted_at']) ?>.<?= (int) $my_ballot_row['is_provisional'] ? ' It was held and not counted.' : '' ?></p>
			<dl class="vt-recorded"><?php foreach ($my_ballot as $r): ?><div><dt><?= htmlspecialchars($r['race']) ?></dt><dd><?= implode('<br>', array_map('htmlspecialchars', $r['answers'])) ?></dd></div><?php endforeach; ?></dl>
		</details>
	</section>
	<?php endif; ?>
<?php include __DIR__ . '/_voting_foot.tpl'; ?>
