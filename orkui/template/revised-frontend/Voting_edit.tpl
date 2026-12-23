<?php
/** Building the ballot: Ballot tab first, then details and managers, then the review that opens it. */
$vt_title = $event['title']; $vt_scope = $scope; $vt_event = $event;
$list_id  = ucfirst($scope['type']) . '_' . $scope['id'];
$opened   = $event['first_opened_at'] !== null;
$voted    = $counts['total'];
$races    = $event['races'];
$types    = ['position' => 'Office', 'yesno' => 'Yes or No question', 'multichoice' => 'Pick-one question'];
$modes    = ['plurality' => 'Most votes wins', 'majority' => 'More than half needed', 'irv' => 'Ranked choice'];
$late     = $event['start_date'] <= VotingClock::now();
$is_ready = $event['ready_at'] !== null;
$problem_of = [];
foreach ($problems as $p) { $problem_of[$p['race_id']][] = $p['text']; }
include __DIR__ . '/_voting_head.tpl';
?>
	<section class="vt-card" id="vt-next" data-vt-section aria-label="Next step">
		<?php if ($paused): ?>
			<h2>Voting is paused</h2>
			<p>Nobody can vote until you resume. <?= $voted ? $voted . ($voted === 1 ? ' member has' : ' members have') . ' already voted.' : 'Nobody has voted yet.' ?></p>
			<?php if ($problems): ?><ul class="vt-checklist"><?php foreach ($problems as $p): ?><li>• <?= htmlspecialchars($p['text']) ?></li><?php endforeach; ?></ul>
			<?php else: ?><button type="button" class="vt-btn vt-btn-go" data-vt-open="dlg-resume">Check and resume voting</button><?php endif; ?>
		<?php elseif ($problems): ?>
			<h2>Before you can open voting</h2>
			<ul class="vt-checklist"><?php foreach ($problems as $p): ?><li>• <?= htmlspecialchars($p['text']) ?></li><?php endforeach; ?></ul>
		<?php elseif ($is_ready): ?>
			<h2>Ready to open</h2>
			<p>Voting opens by itself <?= VotingClock::html($event['start_date']) ?>. Any change to the ballot takes this mark off, so you can check it again.</p>
			<div class="vt-actions">
				<button type="button" class="vt-btn" data-vt-open="dlg-review">Look at the ballot</button>
				<form data-vt-action="mark_ready" data-vt-id="<?= $event_id ?>" data-vt-done="It will not open by itself now."><input type="hidden" name="Ready" value="0"><button type="submit" class="vt-btn vt-btn-quiet">Not ready after all</button></form>
			</div>
		<?php else: ?>
			<h2>The ballot is complete</h2>
			<p>Check it the way voters will see it, then <?= $late ? 'open voting' : 'mark it ready' ?>. Until then nobody can vote.</p>
			<button type="button" class="vt-btn vt-btn-go" data-vt-open="dlg-review">Review the ballot</button>
		<?php endif; ?>

		<dialog class="vt-dialog vt-dialog-wide" id="dlg-review" aria-labelledby="dlg-review-title">
			<h2 id="dlg-review-title">This is what voters will see</h2>
			<p class="vt-muted">Closes <?= VotingClock::html($event['end_date']) ?>. You can try the buttons; nothing is sent.</p>
			<?php foreach ($races as $i => $race) { if (!isset($problem_of[(int) $race['voting_race_id']])) { $number = $i + 1; $prefix = 'preview'; $vote = null; include __DIR__ . '/_voting_ballot_race.tpl'; } } ?>
			<div class="vt-dialog-foot">
				<button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Keep editing</button>
				<form data-vt-action="open_event" data-vt-id="<?= $event_id ?>" data-vt-then="go" data-vt-go="<?= UIR ?>Voting/runner/<?= $event_id ?>"><button type="submit" class="vt-btn <?= $late ? 'vt-btn-go' : '' ?>">Open voting now</button></form>
				<?php if (!$late && !$is_ready): ?><form data-vt-action="mark_ready" data-vt-id="<?= $event_id ?>" data-vt-done="Ready. Voting will open by itself."><input type="hidden" name="Ready" value="1"><button type="submit" class="vt-btn vt-btn-go">It is ready: open <?= VotingClock::html($event['start_date']) ?></button></form><?php endif; ?>
			</div>
		</dialog>

		<?php if ($paused): $by_race = []; foreach ($resume['impacts'] as $im) { $by_race[$im['race_id']][] = $im; } ?>
		<dialog class="vt-dialog vt-dialog-wide" id="dlg-resume" aria-labelledby="dlg-resume-title">
			<form data-vt-action="resume_event" data-vt-id="<?= $event_id ?>" data-vt-then="go" data-vt-go="<?= UIR ?>Voting/runner/<?= $event_id ?>">
				<h2 id="dlg-resume-title">Resume voting?</h2>
				<?php if (!$by_race): ?>
				<p>Nothing you changed affects a ballot that is already in. Every vote is kept.</p>
				<?php else: ?>
				<p>Your changes affect races people have already voted in:</p>
				<ul class="vt-list">
					<?php foreach ($by_race as $list): ?>
					<li><div><strong><?= htmlspecialchars($list[0]['race_title']) ?></strong> (<?= $list[0]['ballots'] ?> voted)<?php foreach ($list as $im): ?><br><?= htmlspecialchars($im['text']) ?><?php endforeach; ?><?php if ($list[0]['forced'] || in_array($list[0]['race_id'], $resume['forced_races'], true)): ?><br><strong>These votes have to be cleared, because the question itself changed.</strong><?php endif; ?></div></li>
					<?php endforeach; ?>
				</ul>
				<?php if ($resume['requires_decision']): ?>
				<fieldset class="vt-set" data-vt-field="Decision" tabindex="-1">
					<legend><?= $resume['forced_races'] ? 'And in the other changed races?' : 'What should happen to those votes?' ?></legend>
					<label class="vt-check"><input type="radio" name="Decision" value="keep"><span>Keep them<small>Best for a typo or a withdrawal. A vote for someone who withdrew no longer counts, and that voter is told.</small></span></label>
					<label class="vt-check"><input type="radio" name="Decision" value="discard"><span>Clear them and ask those members to vote again<small>Best when the choice is really different. Only the changed races are cleared.</small></span></label>
				</fieldset>
				<?php else: ?><input type="hidden" name="Confirm" value="1"><?php endif; ?>
				<?php endif; ?>
				<div class="vt-dialog-foot">
					<button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Keep editing</button>
					<button type="submit" class="vt-btn vt-btn-go">Resume voting</button>
				</div>
			</form>
		</dialog>
		<?php endif; ?>
	</section>

	<div class="vt-tabs" role="tablist" aria-label="Parts of this event">
		<?php foreach (['ballot' => 'Ballot', 'details' => 'Dates and settings', 'people' => 'Who can vote and manage'] as $t => $label): ?>
		<button type="button" role="tab" id="tab-<?= $t ?>" data-vt-tab="<?= $t ?>" aria-controls="panel-<?= $t ?>" aria-selected="<?= $t === 'ballot' ? 'true' : 'false' ?>" tabindex="<?= $t === 'ballot' ? 0 : -1 ?>"><?= $label ?></button>
		<?php endforeach; ?>
	</div>

	<div role="tabpanel" id="panel-ballot" aria-labelledby="tab-ballot">
		<div id="vt-races" data-vt-section>
		<?php foreach ($races as $i => $race): $rid = (int) $race['voting_race_id']; $seat = $race['race_type'] === 'position'; ?>
			<section class="vt-card" aria-labelledby="race-<?= $rid ?>">
				<div class="vt-head-row">
					<div>
						<h2 id="race-<?= $rid ?>"><?= $i + 1 ?>. <?= htmlspecialchars($race['title']) ?></h2>
						<div class="vt-meta"><span><?= $types[$race['race_type']] ?></span><?php if ($seat): ?><span><?= $race['kind'] === 'confidence' ? 'One candidate, so voters choose Yes or No' : $modes[$race['voting_mode']] ?></span><?php endif; ?><?php if ((int) $race['is_non_binding']): ?><span>Advisory</span><?php endif; ?></div>
						<?php if ($race['original_title'] !== null): ?><p class="vt-muted vt-small">Was “<?= htmlspecialchars($race['original_title']) ?>” when members voted.</p><?php endif; ?>
					</div>
					<div class="vt-actions">
						<button type="button" class="vt-btn vt-btn-small" data-vt-open="dlg-race-<?= $rid ?>">Edit<span class="vt-sr"> <?= htmlspecialchars($race['title']) ?></span></button>
						<form data-vt-action="remove_race" data-vt-id="<?= $rid ?>" data-vt-ask="Remove this race?" data-vt-ask-yes="Remove it" data-vt-danger data-vt-done="Race removed."><button type="submit" class="vt-btn-link vt-btn-link-danger">Remove<span class="vt-sr"> <?= htmlspecialchars($race['title']) ?></span></button></form>
					</div>
				</div>
				<?php if (trim((string) $race['rationale']) !== ''): ?><p class="vt-pre"><?= htmlspecialchars($race['rationale']) ?></p><?php endif; ?>
				<?php foreach ($problem_of[$rid] ?? [] as $p): ?><p class="vt-error"><?= htmlspecialchars($p) ?></p><?php endforeach; ?>

				<?php if ($race['race_type'] !== 'yesno'): ?>
				<ul class="vt-list" aria-label="<?= $seat ? 'Candidates' : 'Options' ?>">
					<?php foreach ($race['choices'] as $c): $out = $c['withdrawn_at'] !== null; ?>
					<li>
						<span><?= $out ? '<s>' . htmlspecialchars($c['label']) . '</s> withdrew' : htmlspecialchars($c['label']) ?><?= $c['original_label'] !== null ? ' <span class="vt-muted">(was “' . htmlspecialchars($c['original_label']) . '”)</span>' : '' ?></span>
						<span class="vt-actions">
							<?php if (!$seat && !$out): ?><button type="button" class="vt-btn-link" data-vt-open="dlg-choice-<?= $c['id'] ?>">Rename<span class="vt-sr"> <?= htmlspecialchars($c['label']) ?></span></button><?php endif; ?>
							<form data-vt-action="<?= $out ? 'restore_choice' : 'remove_choice' ?>" data-vt-id="<?= $c['id'] ?>" data-vt-done="<?= htmlspecialchars($c['label']) ?> <?= $out ? 'is back on the ballot' : ($voted ? 'is withdrawn' : 'is off the ballot') ?>."><button type="submit" class="vt-btn-link<?= $out ? '' : ' vt-btn-link-danger' ?>"><?= $out ? 'Put back' : ($voted ? 'Withdraw' : 'Remove') ?><span class="vt-sr"> <?= htmlspecialchars($c['label']) ?></span></button></form>
							<?php if (!$seat && !$out): ?>
							<dialog class="vt-dialog" id="dlg-choice-<?= $c['id'] ?>" aria-label="Rename option">
								<form data-vt-action="edit_choice" data-vt-id="<?= $c['id'] ?>" data-vt-done="Option renamed.">
									<div class="vt-field"><label class="vt-label" for="choice-<?= $c['id'] ?>">Option</label><input class="vt-input" id="choice-<?= $c['id'] ?>" name="Label" maxlength="255" value="<?= htmlspecialchars($c['label']) ?>"></div>
									<div class="vt-dialog-foot"><button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Cancel</button><button type="submit" class="vt-btn vt-btn-main">Save</button></div>
								</form>
							</dialog>
							<?php endif; ?>
						</span>
					</li>
					<?php endforeach; ?>
				</ul>
				<form class="vt-inline-form" data-vt-action="<?= $seat ? 'add_candidate' : 'add_option' ?>" data-vt-id="<?= $rid ?>" data-vt-reset data-vt-done="<?= $seat ? 'Candidate' : 'Option' ?> added.">
					<div class="vt-field">
						<label class="vt-label" for="add-<?= $rid ?>"><?= $seat ? 'Add a candidate' : 'Add an option' ?></label>
						<?php if ($seat): ?>
						<div class="vt-search" data-vt-search="candidate_search/<?= $list_id ?>"><input type="text" class="vt-input" id="add-<?= $rid ?>" data-vt-field="Candidate" placeholder="Type a player's name"><input type="hidden" name="CandidateMundaneId"></div>
						<?php else: ?><input class="vt-input" id="add-<?= $rid ?>" name="Label" maxlength="255"><?php endif; ?>
					</div>
					<button type="submit" class="vt-btn" style="margin-top:25px">Add</button>
				</form>
				<?php endif; ?>

				<dialog class="vt-dialog" id="dlg-race-<?= $rid ?>" aria-labelledby="dlg-race-title-<?= $rid ?>">
					<h2 id="dlg-race-title-<?= $rid ?>">Edit “<?= htmlspecialchars($race['title']) ?>”</h2>
					<form data-vt-action="edit_race" data-vt-id="<?= $rid ?>" data-vt-done="Saved.">
						<div class="vt-field"><label class="vt-label" for="race-title-<?= $rid ?>"><?= $seat ? 'Office' : 'Question' ?></label><input class="vt-input" id="race-title-<?= $rid ?>" name="Title" maxlength="255" value="<?= htmlspecialchars($race['title']) ?>"></div>
						<div class="vt-field"><label class="vt-label" for="race-why-<?= $rid ?>">Description (optional)</label><textarea class="vt-input" id="race-why-<?= $rid ?>" name="Rationale"><?= htmlspecialchars((string) $race['rationale']) ?></textarea></div>
						<div class="vt-dialog-foot"><button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Cancel</button><button type="submit" class="vt-btn vt-btn-main">Save wording</button></div>
					</form>
					<details id="race-settings-<?= $rid ?>">
						<summary>How it is voted on and counted</summary>
						<form data-vt-action="edit_race_settings" data-vt-id="<?= $rid ?>" data-vt-done="Saved.">
							<?php $uid = 'rs' . $rid; $has_votes = !empty($race['has_votes']); include __DIR__ . '/_voting_race_settings.tpl'; ?>
							<div class="vt-dialog-foot"><button type="submit" class="vt-btn vt-btn-main">Save these</button></div>
						</form>
					</details>
				</dialog>
			</section>
		<?php endforeach; ?>
		<?php if (!$races): ?><div class="vt-card vt-empty"><p>The ballot is empty. Add the first office or question below.</p></div><?php endif; ?>
		</div>

		<form class="vt-card" data-vt-action="add_race" data-vt-id="<?= $event_id ?>" data-vt-reset data-vt-keep data-vt-done="Added to the ballot." id="vt-add-race">
			<h2>Add to the ballot</h2>
			<fieldset class="vt-set">
				<legend>What are members deciding?</legend>
				<label class="vt-check"><input type="radio" name="RaceType" value="position"<?= $event['event_type'] === 'election' ? ' checked' : '' ?>><span>Who holds an office<small>You add the candidates next.</small></span></label>
				<label class="vt-check"><input type="radio" name="RaceType" value="yesno"<?= $event['event_type'] === 'althing' ? ' checked' : '' ?>><span>A Yes or No question<small>For a proposal.</small></span></label>
				<label class="vt-check"><input type="radio" name="RaceType" value="multichoice"><span>One of several options<small>You add the options next. The one with the most votes wins.</small></span></label>
			</fieldset>
			<div class="vt-field"><label class="vt-label" for="new-title">Office or question</label><input class="vt-input" id="new-title" name="Title" maxlength="255"></div>
			<div class="vt-field"><label class="vt-label" for="new-why">Description (optional)</label><textarea class="vt-input" id="new-why" name="Rationale"></textarea></div>
			<details id="new-settings">
				<summary>How it is voted on and counted</summary>
				<?php $race = []; $uid = 'new'; $has_votes = false; include __DIR__ . '/_voting_race_settings.tpl'; ?>
			</details>
			<button type="submit" class="vt-btn vt-btn-main">Add to the ballot</button>
		</form>
	</div>

	<div role="tabpanel" id="panel-details" aria-labelledby="tab-details" hidden>
		<form class="vt-card" id="vt-details-form" data-vt-action="edit_event" data-vt-id="<?= $event_id ?>" data-vt-keep data-vt-done="Saved.">
			<?php
			$percent = (float) $event['quorum_fraction'] > 0;
			$form = [
				'EventType' => $event['event_type'], 'Title' => $event['title'], 'Description' => $event['description'],
				'StartDate' => VotingClock::toInput($event['start_date']), 'EndDate' => VotingClock::toInput($event['end_date']),
				'AllowProvisional' => (int) $event['allow_provisional'], 'HideResultsFromCandidateRunners' => (int) $event['hide_results_from_candidate_runners'],
				'QuorumType' => $percent ? 'percent' : ((int) $event['quorum_count'] ? 'count' : 'none'),
				'QuorumValue' => $percent ? rtrim(rtrim(number_format((float) $event['quorum_fraction'] * 100, 2, '.', ''), '0'), '.') : ((int) $event['quorum_count'] ?: ''),
			];
			$errors = []; $locked = $opened;
			include __DIR__ . '/_voting_event_fields.tpl';
			?>
			<?php if ($opened): ?><p class="vt-help">Voting has opened once, so the opening time, the quorum and who can see results early are fixed.</p><?php endif; ?>
			<button type="submit" class="vt-btn vt-btn-main">Save</button>
		</form>
		<section class="vt-card">
			<?php if ($opened): ?>
			<h2>Cancel it</h2>
			<p>Stops voting for good. The record is kept and members see your reason.</p>
			<button type="button" class="vt-btn vt-btn-small" data-vt-open="dlg-cancel">Cancel this <?= $event['event_type'] ?></button>
			<?php else: ?>
			<h2>Delete it</h2>
			<p>Voting has never opened, so it can be deleted completely.</p>
			<button type="button" class="vt-btn vt-btn-small" data-vt-open="dlg-delete">Delete this <?= $event['event_type'] ?></button>
			<dialog class="vt-dialog" id="dlg-delete" aria-labelledby="dlg-delete-title">
				<form data-vt-action="delete_event" data-vt-id="<?= $event_id ?>" data-vt-then="go" data-vt-go="<?= $scope['list'] ?>">
					<h2 id="dlg-delete-title">Delete “<?= htmlspecialchars($event['title']) ?>”?</h2>
					<p>The dates and the whole ballot are removed. This cannot be undone.</p>
					<div class="vt-dialog-foot"><button type="button" class="vt-btn vt-btn-quiet" data-vt-close>Keep it</button><button type="submit" class="vt-btn vt-btn-danger">Delete</button></div>
				</form>
			</dialog>
			<?php endif; ?>
			<?php include __DIR__ . '/_voting_cancel_dialog.tpl'; ?>
		</section>
	</div>

	<div role="tabpanel" id="panel-people" aria-labelledby="tab-people" hidden>
		<?php include __DIR__ . '/_voting_electorate.tpl'; ?>
		<?php include __DIR__ . '/_voting_managers.tpl'; ?>
	</div>
	<p><a href="<?= UIR ?>Voting/audit/<?= $event_id ?>">History of this <?= $event['event_type'] ?></a></p>
<?php include __DIR__ . '/_voting_foot.tpl'; ?>
