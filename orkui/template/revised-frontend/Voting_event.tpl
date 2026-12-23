<?php
/** The ballot, and what the ORK has on record for this voter. */
$vt_title = $event['title']; $vt_scope = $scope; $vt_event = $event;
$vt_actions = $can_manage ? '<a class="vt-btn" href="' . UIR . 'Voting/runner/' . $event_id . '">Manage</a>' : '';
$ballot  = $voter['ballot'];
$status  = $event['status'];
$open    = $status === 'open';
$paused  = $status === 'draft' && $event['reopened_at'] !== null;
$pending = array_flip($voter['pending']);
$hit     = array_filter($voter['recorded'], static fn ($r) => $r['withdrawn']);
$kind    = $event['event_type'] === 'althing' ? 'althing' : 'election';
include __DIR__ . '/_voting_head.tpl';
?>
	<div id="vt-receipt" class="vt-note vt-note-good" data-event="<?= $event_id ?>" tabindex="-1" hidden>
		<h2>Your vote is in</h2>
		<p><?php if ($ballot && (int) $ballot['is_provisional']): ?>It is being held until your dues are recorded. If they are recorded before voting closes, it counts by itself.<?php else: ?>It is recorded below. You can change it as often as you like until voting closes.<?php endif; ?></p>
	</div>

	<?php if ($status === 'draft' && !$paused): ?>
	<div class="vt-card">
		<h2>Voting has not opened yet</h2>
		<p><?php if ($event['ready_at'] !== null): ?>Voting opens <?= VotingClock::html($event['start_date']) ?>. Come back to this page then.<?php else: ?>Officers are still preparing this ballot.<?php endif; ?></p>
	</div>
	<?php elseif ($paused): ?>
	<div class="vt-note vt-note-warn"><h2>Voting is paused</h2><p>An officer is correcting the ballot. Please come back shortly.<?= $ballot ? ' The ballot you sent is safe. If a change affects it, this page will say so.' : '' ?></p></div>
	<?php elseif ($status === 'cancelled'): ?>
	<div class="vt-note vt-note-warn"><h2>This <?= $kind ?> was cancelled</h2><p class="vt-pre"><?= htmlspecialchars((string) $event['cancel_reason']) ?></p></div>
	<?php elseif (!$open): ?>
	<div class="vt-card"><h2>Voting has closed</h2><p>The results are being checked. They will appear on this page when they are published.</p></div>
	<?php endif; ?>

	<?php if ($ballot): ?>
		<?php if ($open && $pending): ?>
		<div class="vt-note vt-note-warn"><h2>Please vote again in <?= count($pending) === 1 ? 'one race' : count($pending) . ' races' ?></h2><p>The ballot was corrected after you voted, and your answer there was cleared. It is marked below. Your other answers are kept.</p></div>
		<?php endif; ?>
		<?php if ($open && $hit): ?>
		<div class="vt-note vt-note-warn"><h2>Someone you voted for has withdrawn</h2><p>Your vote for them in <?= htmlspecialchars(implode(', ', array_column($hit, 'race'))) ?> no longer counts. You can choose again below.</p></div>
		<?php endif; ?>
		<div class="vt-card">
			<h2>Your recorded ballot</h2>
			<p class="vt-muted">Received <?= VotingClock::html($ballot['submitted_at']) ?><?= $ballot['entered_by_runner_id'] !== null && (int) $ballot['entered_by_runner_id'] !== (int) $viewer_id ? ', typed in from paper by an election manager. If you did not hand in a paper ballot, tell your officers' . ($open ? ' or vote again below to replace it' : '') : '' ?>.</p>
			<?php if ((int) $ballot['is_provisional'] && $ballot['provisional_rejected_at'] !== null): ?>
			<div class="vt-note vt-note-warn"><p><strong>This ballot was not counted.</strong> You did not meet the voting rules when voting closed. Ask your officers if you think that is wrong.</p></div>
			<?php elseif ((int) $ballot['is_provisional']): ?>
			<div class="vt-note vt-note-warn"><p><strong>Held until your dues are recorded.</strong> <?= htmlspecialchars($voter['reason']['next']) ?> It then counts by itself.</p></div>
			<?php elseif ($status !== 'cancelled'): ?>
			<p><strong><?= $open || $paused ? 'It counts.' : 'It was counted.' ?></strong></p>
			<?php endif; ?>
			<dl class="vt-recorded">
				<?php foreach ($voter['recorded'] as $r): ?>
				<div><dt><?= htmlspecialchars($r['race']) ?></dt><dd><?= implode('<br>', array_map('htmlspecialchars', isset($pending[$r['race_id']]) ? ['Needs your vote again'] : $r['answers'])) ?></dd></div>
				<?php endforeach; ?>
			</dl>
		</div>
	<?php endif; ?>

	<?php if ($open && !$voter['can_vote']): ?>
	<div class="vt-note vt-note-warn">
		<h2>You cannot vote in this <?= $kind ?> yet</h2>
		<p><?= htmlspecialchars($voter['reason']['text']) ?></p>
		<?php if ($voter['reason']['next'] !== ''): ?><p><?= htmlspecialchars($voter['reason']['next']) ?> Once that is done, come back to this page to vote.</p><?php endif; ?>
	</div>
	<?php elseif ($open): ?>
		<?php if ($voter['will_be_held'] && !$ballot): ?>
		<div class="vt-note vt-note-warn">
			<h2>You can vote now, but your dues are not on record</h2>
			<p>Your ballot will be held. If your dues are recorded before voting closes, it counts by itself; otherwise the election managers decide whether to count it.</p>
			<p><?= htmlspecialchars($voter['reason']['next']) ?></p>
		</div>
		<?php endif; ?>
		<?php if (trim((string) $event['description']) !== ''): ?><div class="vt-card"><p class="vt-pre"><?= htmlspecialchars($event['description']) ?></p></div><?php endif; ?>
		<?php if ($ballot): ?><details id="vt-change"<?= $pending || $hit ? ' open' : '' ?>><summary><?= $pending || $hit ? 'Your ballot' : 'Change my vote' ?></summary><?php endif; ?>
		<noscript><div class="vt-note vt-note-bad"><p>Voting needs JavaScript. Turn it on for this site and reload the page.</p></div></noscript>
		<form data-vt-ballot="own" data-vt-id="<?= $event_id ?>" data-version="<?= Voting::ballotVersion($event['races']) ?>" novalidate>
			<?php foreach ($event['races'] as $i => $race) {
				$number = $i + 1; $prefix = 'b';
				$vote = $voter['votes'][(int) $race['voting_race_id']] ?? null;
				if (isset($pending[(int) $race['voting_race_id']])) { $flag = 'Please vote here again'; }
				include __DIR__ . '/_voting_ballot_race.tpl';
			} ?>
			<div class="vt-submit">
				<span data-vt-progress class="vt-muted"></span>
				<button type="submit" class="vt-btn vt-btn-go"><?= $ballot ? 'Update my ballot' : 'Review and submit' ?></button>
			</div>
		</form>
		<?php if ($ballot): ?></details><?php endif; ?>
		<details id="vt-privacy">
			<summary>Who can see how I vote?</summary>
			<p>The election managers can see that you voted, but this site does not show them how. If you hand in a paper ballot, the person who types it in sees it. An ORK administrator can look up a ballot to settle a problem; doing that is written into this <?= $kind ?>'s history with their reason.</p>
		</details>
	<?php endif; ?>
<?php include __DIR__ . '/_voting_foot.tpl'; ?>
