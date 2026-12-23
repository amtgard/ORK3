<?php
/** Votes open now, in the sidebar of a kingdom or park page. Inputs: $VotingCard (Voting::scope_card), $_ovWrap (card class). */
if (empty($VotingCard['open'])) { return; }
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/voting.css?v=<?= filemtime(__DIR__ . '/style/voting.css') ?>">
<div class="<?= $_ovWrap ?> vt-open-card">
	<h4 class="kn-bare-heading"><i class="fas fa-vote-yea" aria-hidden="true"></i> Voting is open</h4>
	<ul>
	<?php foreach ($VotingCard['open'] as $_ov): ?>
		<li><strong><?= htmlspecialchars($_ov['title']) ?></strong> Closes <?= VotingClock::html($_ov['end_date']) ?><br>
			<a href="<?= UIR ?>Voting/event/<?= (int) $_ov['voting_event_id'] ?>"><?= $_ov['pending'] ? 'Please vote again' : ($_ov['voted'] ? 'You voted. See your ballot' : 'Vote') ?><span class="vt-sr">: <?= htmlspecialchars($_ov['title']) ?></span></a></li>
	<?php endforeach; ?>
	</ul>
</div>
