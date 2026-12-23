<?php
/** The election manager's page: turnout while voting is open; then held ballots, decisions, publishing. */
$status  = $event['status'];
$open    = $status === 'open';
$closed  = in_array($status, ['closed', 'unpublished'], true);
$public  = $status === 'published';
$kind    = $event['event_type'];
$vt_title = $event['title']; $vt_scope = $scope; $vt_event = $event; $vt_poll = $open ? 30 : 0;
$vt_actions = $open ? '<a class="vt-btn" href="' . UIR . 'Voting/event/' . $event_id . '">See the ballot</a>' : ($public ? '<a class="vt-btn vt-btn-main" href="' . UIR . 'Voting/results/' . $event_id . '">See the results</a>' : '');
$to_decide = $tally !== null ? Voting::undecided($tally) : [];
$no_quorum = $tally !== null && in_array('no_quorum', array_map(static fn ($t) => $t['final']['outcome'], $tally), true);
$overrode  = $event['quorum_overridden_at'] !== null;
include __DIR__ . '/_voting_head.tpl';
?>
	<?php if ($is_candidate && !$public && $status !== 'cancelled'): ?>
	<div class="vt-note vt-note-warn"><h2>You are a candidate here</h2><p>You cannot close voting, enter paper ballots, decide held ballots, break ties or publish.<?= $results_hidden ? ' Results stay hidden from you until they are published.' : '' ?> <?= $can_delegate && !$delegates ? 'Add an election manager below who is not running, so someone can finish this.' : 'Another election manager has to do those.' ?></p></div>
	<?php endif; ?>

	<div class="vt-stats" id="vt-turnout" data-vt-section>
		<div class="vt-stat"><b><?= $counts['counted'] ?></b> counted <?= $counts['counted'] === 1 ? 'ballot' : 'ballots' ?><?= $counts['paper'] ? '<div class="vt-muted vt-small">' . $counts['paper'] . ' on paper</div>' : '' ?></div>
		<?php if ($counts['provisional'] || $counts['rejected']): ?><div class="vt-stat"><b><?= $counts['provisional'] + $counts['rejected'] ?></b> <?= $counts['provisional'] ? 'held for dues' : 'held, not counted' ?></div><?php endif; ?>
		<div class="vt-stat"><b><?= $eligible_count ?></b> can vote<?= $eligible_count ? '<div class="vt-muted vt-small">' . round($counts['counted'] / $eligible_count * 100) . '% turnout</div>' : '' ?></div>
	</div>

	<?php if ($open): ?>
	<section class="vt-card">
		<h2>Voting is open</h2>
		<p>It closes by itself <?= VotingClock::html($event['end_date']) ?>. Nobody can see results before then, including you. <span class="vt-muted" data-vt-updated></span></p>
		<div class="vt-actions">
			<button type="button" class="vt-btn vt-btn-main" data-vt-copy="<?= UIR ?>Voting/event/<?= $event_id ?>">Copy the voting link</button>
			<?php if (!$is_candidate): ?><button type="button" class="vt-btn" data-vt-open="dlg-paper">Enter a paper ballot</button><?php endif; ?>
			<form data-vt-action="reopen_event" data-vt-id="<?= $event_id ?>" data-vt-ask="Pause voting to edit the ballot?" data-vt-ask-yes="Pause voting" data-vt-then="go" data-vt-go="<?= UIR ?>Voting/edit/<?= $event_id ?>"><button type="submit" class="vt-btn vt-btn-pause">Pause to edit the ballot</button></form>
			<?php if (!$is_candidate): ?><button type="button" class="vt-btn" data-vt-open="dlg-close">Close voting early</button>
			<button type="button" class="vt-btn-link vt-btn-link-danger" data-vt-open="dlg-cancel">Cancel this <?= $kind ?></button><?php endif; ?>
		</div>
		<dialog class="vt-dialog" id="dlg-close" aria-labelledby="dlg-close-title">
			<form data-vt-action="close_event" data-vt-id="<?= $event_id ?>" data-vt-then="reload" data-vt-done="Voting is closed.">
				<h2 id="dlg-close-title">Close voting now?</h2>
				<p>Members were told they have until <?= VotingClock::html($event['end_date']) ?>. Closing now stops anyone who has not voted yet, and voting cannot be opened again.</p>
				<div class="vt-dialog-foot"><button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Keep voting open</button><button type="submit" class="vt-btn vt-btn-danger">Close voting</button></div>
			</form>
		</dialog>
	</section>
	<?php if (!$is_candidate): ?>
	<dialog class="vt-dialog vt-dialog-wide" id="dlg-paper" data-vt-paper aria-labelledby="dlg-paper-title">
		<form data-vt-ballot="paper" data-vt-id="<?= $event_id ?>" novalidate>
			<h2 id="dlg-paper-title">Enter a paper ballot</h2>
			<p>Type in exactly what the member wrote. They are told that a paper ballot was entered for them.</p>
			<div class="vt-field"><label class="vt-label" for="paper-voter">Whose ballot is it?</label>
				<div class="vt-search" data-vt-search="voter_search/<?= $event_id ?>"><input type="text" class="vt-input" id="paper-voter" data-vt-field="Voter" placeholder="Type a member's name"><input type="hidden" name="VoterMundaneId"></div>
			</div>
			<div class="vt-note" data-vt-paper-about hidden></div>
			<div data-vt-paper-body></div>
			<div data-vt-paper-more hidden>
				<div data-vt-attest hidden><label class="vt-check"><input type="checkbox" name="AttestEligibility" value="1"><span>I have checked that this member can vote<small>Counts the ballot although the ORK's records do not show it yet. Say how you know in the reason below.</small></span></label></div>
				<div class="vt-field"><label class="vt-label" for="paper-reason">Why are you entering it?</label><input class="vt-input" id="paper-reason" name="Reason" maxlength="255"><div class="vt-help">For example, “handed in at Althing”. Kept in the history.</div></div>
			</div>
			<div class="vt-dialog-foot"><button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Cancel</button><button type="submit" class="vt-btn vt-btn-main" hidden>Check and record</button></div>
		</form>
	</dialog>
	<?php endif; ?>
	<?php elseif ($public): ?>
	<section class="vt-card">
		<h2>The results are public</h2>
		<div class="vt-actions">
			<button type="button" class="vt-btn vt-btn-main" data-vt-copy="<?= UIR ?>Voting/results/<?= $event_id ?>">Copy the results link</button>
			<?php if (!$is_candidate): ?><button type="button" class="vt-btn" data-vt-open="dlg-unpublish">Take the results down</button><?php endif; ?>
		</div>
		<dialog class="vt-dialog" id="dlg-unpublish" aria-labelledby="dlg-unpublish-title">
			<form data-vt-action="unpublish" data-vt-id="<?= $event_id ?>" data-vt-then="reload" data-vt-done="The results are no longer public.">
				<h2 id="dlg-unpublish-title">Take the results down?</h2><p>Nobody will be able to see them until they are published again. People may already have seen or copied them.</p>
				<div class="vt-dialog-foot"><button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Leave them up</button><button type="submit" class="vt-btn vt-btn-danger">Take them down</button></div>
			</form>
		</dialog>
	</section>
	<?php elseif ($status === 'cancelled'): ?>
	<div class="vt-note vt-note-warn"><h2>This <?= $kind ?> was cancelled</h2><p class="vt-pre"><?= htmlspecialchars((string) $event['cancel_reason']) ?></p></div>
	<?php endif; ?>

	<?php /* These parts are always on the page, even empty, so a refresh can fill them. */ ?>
	<div id="vt-held" data-vt-section>
	<?php if ($closed && !$reviewed || $open && $held): ?>
	<section class="vt-card">
		<h2><?= $closed ? 'Step 1: decide the held ballots' : 'Ballots held for dues' ?></h2>
		<p><?= $closed ? 'These members did not meet the voting rules when voting closed. Decide each one before anyone sees a result; after that it cannot change.' : 'Each one counts by itself as soon as the member\'s dues are recorded. Count one yourself only if you know the ORK is wrong.' ?></p>
		<ul class="vt-list">
			<?php foreach ($held as $b): $bid = (int) $b['voting_ballot_id']; ?>
			<li><div><strong><?= htmlspecialchars((string) $b['voter_name']) ?></strong> <span class="vt-muted"><?= htmlspecialchars((string) $b['park_name']) ?></span><div class="vt-muted vt-small"><?= htmlspecialchars($b['why']) ?>. Sent <?= VotingClock::html($b['submitted_at']) ?></div></div>
				<?php if (!$is_candidate): ?>
				<div class="vt-actions"><?php if ($closed): ?><button type="button" class="vt-btn vt-btn-small" data-vt-open="dlg-reject-<?= $bid ?>">Don't count<span class="vt-sr"> <?= htmlspecialchars((string) $b['voter_name']) ?></span></button><?php endif; ?><button type="button" class="vt-btn vt-btn-small" data-vt-open="dlg-count-<?= $bid ?>">Count it<span class="vt-sr">: <?= htmlspecialchars((string) $b['voter_name']) ?></span></button></div>
				<?php foreach ($closed ? ['count' => 1, 'reject' => 0] : ['count' => 1] as $w => $v): ?>
				<dialog class="vt-dialog" id="dlg-<?= $w ?>-<?= $bid ?>" aria-labelledby="dlg-<?= $w ?>-title-<?= $bid ?>">
					<form data-vt-action="decide_provisional" data-vt-id="<?= $bid ?>" data-vt-then="reload" data-vt-done="<?= $v ? 'Ballot counted.' : 'Ballot left out.' ?>">
						<h2 id="dlg-<?= $w ?>-title-<?= $bid ?>"><?= $v ? 'Count' : 'Leave out' ?> <?= htmlspecialchars((string) $b['voter_name']) ?>'s ballot?</h2>
						<input type="hidden" name="Count" value="<?= $v ?>">
						<div class="vt-field"><label class="vt-label" for="why-<?= $w ?>-<?= $bid ?>">Why?</label><input class="vt-input" id="why-<?= $w ?>-<?= $bid ?>" name="Reason" maxlength="1000"><div class="vt-help">Kept in the history.</div></div>
						<div class="vt-dialog-foot"><button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Cancel</button><button type="submit" class="vt-btn vt-btn-main"><?= $v ? 'Count it' : 'Leave it out' ?></button></div>
					</form>
				</dialog>
				<?php endforeach; endif; ?>
			</li>
			<?php endforeach; ?>
		</ul>
		<?php if ($closed && !$is_candidate): ?>
		<button type="button" class="vt-btn vt-btn-main" data-vt-open="dlg-finish">Leave the rest out and see the results</button>
		<dialog class="vt-dialog" id="dlg-finish" aria-labelledby="dlg-finish-title">
			<form data-vt-action="finish_review" data-vt-id="<?= $event_id ?>" data-vt-then="reload" data-vt-done="Review finished.">
				<h2 id="dlg-finish-title">Leave <?= count($held) === 1 ? 'this ballot' : 'these ' . count($held) . ' ballots' ?> out?</h2><p>They will not be counted, and nothing about held ballots can change after this.</p>
				<div class="vt-dialog-foot"><button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Cancel</button><button type="submit" class="vt-btn vt-btn-main">Leave out and see the results</button></div>
			</form>
		</dialog>
		<?php endif; ?>
	</section>
	<?php endif; ?>
	</div>

	<?php if ($closed && $reviewed && $results_hidden): ?>
	<section class="vt-card"><h2>Voting has closed</h2><p>The results are hidden from you because you are a candidate. You will see them when they are published.</p></section>
	<?php elseif ($closed && $tally !== null): ?>
	<section class="vt-card" id="vt-results" data-vt-section>
		<h2>Results <span class="vt-muted vt-small">(not public yet)</span></h2>
		<?php if ($no_quorum): ?>
		<div class="vt-note vt-note-warn"><h3>Not enough people voted</h3><p>You can publish that nothing was decided, or let the result stand and say why.</p><?php if (!$is_candidate): ?><button type="button" class="vt-btn vt-btn-small" data-vt-open="dlg-quorum">Let the result stand</button><?php endif; ?></div>
		<dialog class="vt-dialog" id="dlg-quorum" aria-labelledby="dlg-quorum-title"><form data-vt-action="override_quorum" data-vt-id="<?= $event_id ?>" data-vt-done="The result will stand.">
			<h2 id="dlg-quorum-title">Let the result stand without a quorum?</h2><input type="hidden" name="Override" value="1">
			<div class="vt-field"><label class="vt-label" for="quorum-note">Why? This is published with the results.</label><textarea class="vt-input" id="quorum-note" name="Note"></textarea></div>
			<div class="vt-dialog-foot"><button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Cancel</button><button type="submit" class="vt-btn vt-btn-main">Let it stand</button></div></form></dialog>
		<?php elseif ($overrode && !$is_candidate): ?>
		<form class="vt-note" data-vt-action="override_quorum" data-vt-id="<?= $event_id ?>" data-vt-done="Undone."><p>You let this result stand without a quorum.</p><input type="hidden" name="Override" value="0"><button type="submit" class="vt-btn vt-btn-small">Undo</button></form>
		<?php endif; ?>

		<?php foreach ($tally as $entry): $rid = (int) $entry['race']['voting_race_id']; include __DIR__ . '/_voting_result_race.tpl';
			$needs = $entry['final']['needs']; $labels = array_column($entry['race']['choices'], 'label', 'id');
			$running = array_column(VotingTally::running($entry['race']['choices']), 'label', 'id');
			$tied = is_array($entry['result']['tie'] ?? null) ? array_intersect_key($labels, array_flip($entry['result']['tie'])) : [];
			$decided = $entry['final']['how'] !== '' || $entry['race']['eliminations'];
		?>
		<?php if (!$is_candidate && $needs !== ''): ?>
			<div class="vt-decide">
				<?php if ($needs !== 'majority'): ?>
				<form data-vt-action="resolve_tie" data-vt-id="<?= $rid ?>" data-vt-done="Tie decided.">
					<fieldset class="vt-set" data-vt-field="Choice" tabindex="-1">
						<legend><?= ['tie' => 'Who wins the tie?', 'yesno_tie' => 'It is tied. What happens?', 'elimination' => 'Who is removed from the count?'][$needs] ?></legend>
						<?php foreach ($needs === 'yesno_tie' ? ['pass' => $entry['race']['race_type'] === 'position' ? 'Elected' : 'It passes', 'fail' => $entry['race']['race_type'] === 'position' ? 'Not elected' : 'It fails'] : $tied as $v => $label): ?>
						<label class="vt-check"><input type="radio" name="<?= ['tie' => 'WinnerChoiceId', 'yesno_tie' => 'Outcome', 'elimination' => 'EliminatedChoiceId'][$needs] ?>" value="<?= $v ?>"><span><?= htmlspecialchars($label) ?></span></label>
						<?php endforeach; ?>
					</fieldset>
					<div class="vt-field"><label class="vt-label" for="tie-note-<?= $rid ?>">How was it decided?</label><textarea class="vt-input" id="tie-note-<?= $rid ?>" name="Note"></textarea><div class="vt-help">Published with the results. For example, “coin toss at Althing, witnessed by the Regent”.</div></div>
					<button type="submit" class="vt-btn vt-btn-main">Save this decision</button>
				</form>
				<?php endif; ?>
				<?php if ($needs === 'majority'): ?>
				<form data-vt-action="resolve_no_majority" data-vt-id="<?= $rid ?>" data-vt-done="Decision saved.">
					<h3>Nobody got more than half. What happens?</h3>
					<input type="hidden" name="Resolution" value="override">
					<fieldset class="vt-set" data-vt-field="Choice" tabindex="-1"><legend>Declare a winner anyway</legend>
						<?php foreach ($running as $v => $label): ?><label class="vt-check"><input type="radio" name="WinnerChoiceId" value="<?= $v ?>"><span><?= htmlspecialchars($label) ?> (<?= (int) $entry['result']['counts'][$v] ?>)</span></label><?php endforeach; ?>
					</fieldset>
					<div class="vt-field"><label class="vt-label" for="maj-note-<?= $rid ?>">Why?</label><textarea class="vt-input" id="maj-note-<?= $rid ?>" name="Note"></textarea><div class="vt-help">Published with the results.</div></div>
					<button type="submit" class="vt-btn">Declare this winner</button>
				</form>
				<?php endif; ?>
				<?php if (in_array($needs, ['majority', 'tie'], true)): ?>
				<form data-vt-action="resolve_no_majority" data-vt-id="<?= $rid ?>" data-vt-done="Runoff created." style="margin-top:14px">
					<h3>Or hold a runoff</h3><p>Creates a new draft with <?= $needs === 'tie' ? 'the tied names' : 'the leading candidates' ?>. You check its dates and open it.</p>
					<input type="hidden" name="Resolution" value="runoff"><button type="submit" class="vt-btn">Create a runoff</button>
				</form>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<?php if (!$is_candidate && $decided): ?>
			<div class="vt-actions">
				<?php if ($entry['final']['runoff_event_id']): ?><a class="vt-btn" href="<?= UIR ?>Voting/runner/<?= (int) $entry['final']['runoff_event_id'] ?>">Set up the runoff</a><?php endif; ?>
				<form data-vt-action="undo_resolution" data-vt-id="<?= $rid ?>" data-vt-done="Undone."><button type="submit" class="vt-btn-link">Undo this decision</button></form>
			</div>
		<?php endif; ?>
		<?php endforeach; ?>

		<?php if ($to_decide): ?>
		<div class="vt-note vt-note-warn"><p><strong>Before you can publish,</strong> decide: <?= htmlspecialchars(implode(', ', array_map(static fn ($t) => $t['race']['title'], $to_decide))) ?>.</p></div>
		<?php elseif (!$is_candidate): ?>
		<button type="button" class="vt-btn vt-btn-go" data-vt-open="dlg-publish">Publish the results</button>
		<dialog class="vt-dialog" id="dlg-publish" aria-labelledby="dlg-publish-title">
			<form data-vt-action="publish" data-vt-id="<?= $event_id ?>" data-vt-then="go" data-vt-go="<?= UIR ?>Voting/results/<?= $event_id ?>">
				<h2 id="dlg-publish-title">Publish these results?</h2>
				<dl class="vt-recorded"><?php foreach ($tally as $t): ?><div><dt><?= htmlspecialchars($t['race']['title']) ?></dt><dd><?= htmlspecialchars($t['headline']['title']) ?></dd></div><?php endforeach; ?></dl>
				<p>Anyone will be able to see them, with the vote counts and any notes you wrote. No voter's name is shown.</p>
				<div class="vt-dialog-foot"><button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Not yet</button><button type="submit" class="vt-btn vt-btn-go">Publish</button></div>
			</form>
		</dialog>
		<?php endif; ?>
	</section>
	<?php endif; ?>

	<div id="vt-paper" data-vt-section>
	<?php if ($paper): ?>
	<section class="vt-card">
		<h2>Paper ballots</h2>
		<ul class="vt-list">
			<?php foreach ($paper as $p): ?>
			<li><div><strong><?= htmlspecialchars((string) $p['voter_name']) ?></strong><?= (int) $p['replaced_online'] ? ' (replaced their online vote)' : '' ?><?= (int) $p['is_provisional'] ? ' (held)' : '' ?><div class="vt-muted vt-small">Entered by <?= htmlspecialchars((string) $p['entered_by_name']) ?>, <?= VotingClock::html($p['submitted_at']) ?>: <?= htmlspecialchars((string) $p['entry_reason']) ?></div></div></li>
			<?php endforeach; ?>
		</ul>
	</section>
	<?php endif; ?>
	</div>

	<?php include __DIR__ . '/_voting_managers.tpl'; ?>
	<?php if ($closed && !$is_candidate): ?>
	<p><button type="button" class="vt-btn-link vt-btn-link-danger" data-vt-open="dlg-cancel">Cancel this <?= $kind ?></button></p>
	<?php endif; ?>
	<?php if (!$is_candidate) { include __DIR__ . '/_voting_cancel_dialog.tpl'; } ?>
	<?php if ($is_admin && !$is_candidate && $status !== 'cancelled'): ?>
	<p><button type="button" class="vt-btn-link" data-vt-open="dlg-lookup">Look up one member's ballot (ORK administrators)</button></p>
	<dialog class="vt-dialog" id="dlg-lookup" aria-labelledby="dlg-lookup-title">
		<form data-vt-action="view_ballot" data-vt-id="<?= $event_id ?>" data-vt-then="show">
			<h2 id="dlg-lookup-title">Look up one member's ballot</h2>
			<p>Ballots are private. Your name, theirs and your reason are written into the history before you see it.</p>
			<div class="vt-field"><label class="vt-label" for="lookup-voter">Member</label><div class="vt-search" data-vt-search="voter_search/<?= $event_id ?>"><input type="text" class="vt-input" id="lookup-voter" data-vt-field="VoterMundaneId"><input type="hidden" name="VoterMundaneId"></div></div>
			<div class="vt-field"><label class="vt-label" for="lookup-why">Why do you need to see it?</label><input class="vt-input" id="lookup-why" name="Reason"></div>
			<div data-vt-show aria-live="polite"></div>
			<div class="vt-dialog-foot"><button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Close</button><button type="submit" class="vt-btn">Show ballot</button></div>
		</form>
	</dialog>
	<?php endif; ?>
	<p><a href="<?= UIR ?>Voting/audit/<?= $event_id ?>">History of this <?= $kind ?></a></p>
<?php include __DIR__ . '/_voting_foot.tpl'; ?>
