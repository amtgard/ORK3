<?php
/** Ballot/manage — the officers' side: setup, candidates, voters, results, history. */
$_blIcon    = ($Ballot['kind'] ?? '') === 'althing' ? 'fa-landmark' : 'fa-crown';
$_blTitle   = $Ballot['title'] ?? '';
$_blBack    = empty($Error) ? [UIR . 'Ballot/index/' . ucfirst($Org['type']) . '/' . $Org['id'], 'All elections and Althings'] : null;
$_blActions = !empty($Ballot) && $Ballot['status'] !== 'draft' ? '<a class="rp-btn-ghost" href="' . UIR . 'Ballot/show/' . $Ballot['ballot_id'] . '"><i class="fas fa-eye"></i> Member view</a>' : '';
include __DIR__ . '/_ballot_head.tpl';
if (!empty($Error)) { return; }
$_id       = $Ballot['ballot_id'];
$_status   = $Ballot['status'];
$_election = $Ballot['kind'] === 'election';
$_setup    = in_array($_status, ['draft', 'posted'], true);
$_votes    = array_filter($Items, function ($i) { return $i['item_type'] !== 'discussion'; });
$_blocks   = array_filter($Checks, function ($c) { return $c['level'] === 'block'; });
$_warns    = array_filter($Checks, function ($c) { return $c['level'] === 'warn' && $c['cite'] !== ''; });
$_pending  = 0;
foreach ($Items as $_i) { foreach ($_i['candidates'] as $_c) { $_pending += $_c['status'] === 'declared' ? 1 : 0; } }
$_time     = date('Y-m-d H:i:s');
$_empty    = $_election ? Ballot::emptyOffices($Items) : [];
$_declared = $_election && $Ballot['declare_close_at'] && $Ballot['declare_close_at'] <= $_time;
$_unseated = $_status === 'certified' && $Standing['authority'] ? count(array_filter($Items, function ($i) { return !$i['seated_at'] && Ballot::seating($i); })) : 0;
$_begun    = array_column(array_filter($Log, function ($l) { return $l['action'] === 'Run-off started'; }), 'detail');
$_runoffs  = $_status === 'certified' ? count(array_filter($Items, function ($i) use ($_begun) { return !in_array($i['title'], $_begun, true) && $i['outcome'] === 'runoff' && $i['item_type'] === 'office'; })) : 0;
$_steps    = $_election ? ['setup' => 'Set it up', 'declare' => 'Members declare', 'decide' => 'Confirm candidates', 'vote' => 'Voting', 'count' => 'Certify and publish', 'done' => 'Seat winners']
	: ($_votes || !$Items ? ['setup' => 'Set the agenda', 'notice' => 'Members read it', 'vote' => 'Online voting', 'count' => 'Certify and publish', 'done' => 'Published'] : ['setup' => 'Set the agenda', 'notice' => 'Discussion', 'count' => 'Close it', 'done' => 'Done']);
$_step     = ['draft' => 'setup', 'open' => 'vote', 'closed' => 'count', 'certified' => 'done'][$_status] ?? ($_election ? ($_declared ? 'decide' : 'declare') : 'notice');
$_first    = $_votes && in_array($_status, ['closed', 'certified'], true) ? 'results' : ($_pending && $_setup ? 'candidates' : ($_status === 'open' ? ($Results !== null ? 'results' : 'voters') : 'setup'));
$_hid      = '<input type="hidden" name="ballot_id" value="' . $_id . '">';
$_msg      = '<p class="bl-msg" role="alert" hidden></p>';
$_types    = ['corpora' => 'Corpora change', 'motion' => 'Vote', 'confidence' => 'Vote of confidence', 'removal' => 'Removal from office', 'poll' => 'Choose one', 'discussion' => 'Discussion', 'office' => 'Office'];
$_tabs     = ['setup' => $_election ? 'Setup' : 'Agenda'];
if ($_election) { $_tabs['candidates'] = 'Candidates' . ($_pending ? ' (' . $_pending . ')' : ''); }
if ($_votes) { $_tabs['voters'] = 'Voters'; }
if ($_votes && in_array($_status, ['closed', 'certified', 'cancelled'], true)) { $_tabs['results'] = 'Results'; }
$_live     = $_status === 'open' && $Results !== null; // running counts, for the officer running it
if ($_live) { $_tabs['results'] = 'Votes so far'; }
$_tabs['history'] = 'History';
$_player = function ($name, $label) { ?>
	<div class="bl-field bl-player" data-bl-player="<?=$name?>"><span id="lbl-<?=$name?>"><?=bl_h($label)?></span><input type="text" autocomplete="off" role="combobox" aria-expanded="false" aria-label="<?=bl_h($label)?>" placeholder="Search by persona"><input type="hidden" name="<?=$name?>"><ul role="listbox" hidden></ul></div>
<?php };
$_threshold = function ($v, $office = false) { ?>
	<label class="bl-field"><span>Needed to win</span><select name="threshold">
		<option value="majority"<?=$v === 'majority' ? ' selected' : ''?>>Simple majority</option>
		<?php if ($office): ?><option value="plurality"<?=$v === 'plurality' ? ' selected' : ''?>>Most votes</option><?php else: ?><option value="two_thirds"<?=$v === 'two_thirds' ? ' selected' : ''?>>Two thirds</option><?php endif; ?>
	</select></label>
<?php };
?>
<div class="bl-body">
<section class="bl-card bl-next">
	<?php if ($_status === 'cancelled'): ?><p><?=bl_status($_status)?></p><?php else: ?>
	<?=bl_steps($_steps, $_step)?>
	<div class="bl-now">
	<?php if ($_status === 'draft'): ?>
		<p><strong><?=$_blocks ? 'Finish these, then post it.' : 'Check the ' . ($_election ? 'dates and offices' : 'agenda and dates') . ' below, then post it.'?></strong> Only officers can see it until you do.<?=$_election && !$_declared ? ' Posting lets members declare for office.' : ''?></p>
	<?php elseif ($_status === 'posted' && $_election && !$_declared): $_later = $Ballot['declare_open_at'] > $_time; ?>
		<p><strong><?=$_pending ? 'Look over ' . ($_pending === 1 ? 'one candidate' : $_pending . ' candidates') . ' when you have a minute.' : 'Tell your members.'?></strong> They can declare <?=$_later ? 'from ' . bl_time($Ballot['declare_open_at']) . ' ' : ''?>until <?=bl_time($Ballot['declare_close_at'])?>.</p>
	<?php elseif ($_status === 'posted' && $Waiting !== '' && $_votes): ?>
		<p><strong><?=bl_h($Waiting)?></strong> <?=$Ballot['vote_open_at'] <= $_time ? 'Voting was due to open ' . bl_time($Ballot['vote_open_at']) . ' and opens as soon as this is settled.' : 'Voting opens ' . bl_time($Ballot['vote_open_at']) . ', once this is settled.'?></p>
	<?php elseif ($_status === 'posted' && $_votes): ?>
		<p><strong>Nothing to do for now.</strong> Voting opens by itself <?=bl_time($Ballot['vote_open_at'])?>, and every eligible voter gets a notification.</p>
	<?php elseif ($_status === 'posted'): ?>
		<p><strong>Nothing to do for now.</strong> Members can discuss it until <?=bl_time($Ballot['vote_close_at'] ?? $Ballot['meeting_at'])?>.</p>
	<?php elseif ($_status === 'open'): ?>
		<p><strong><?=$Turnout['voted']?> of <?=$Turnout['voters']?> have voted.</strong> Voting closes by itself <?=bl_time($Ballot['vote_close_at'])?>. <?=$_live ? 'You are running this, so you can see the votes so far below. Members and other officers cannot.' : 'Until then only ' . ($Standing['conductor'] ? bl_h($Standing['conductor']['persona']) . ', who is running it,' : 'the officer running it') . ' can see the count.'?></p>
	<?php elseif ($_status === 'closed'): ?>
		<p><strong><?=!$_votes ? 'Discussion has ended. Carry items to a vote under Agenda, then close it.' : ($CertifyBlocks ? 'Settle these, then certify and publish.' : 'Check the results below, then certify and publish them.')?></strong><?=$_votes ? ' Members cannot see them until you do.' : ''?></p>
	<?php elseif ($_status === 'certified'): ?>
		<p><strong><?=$_runoffs ? 'Set up the run-off below.' : ($_unseated ? 'Results are published. Seat ' . ($_unseated === 1 ? 'the winner' : 'the winners') . ' below when they take office.' : 'All done.' . ($_votes ? ' Results are published.' : ''))?></strong></p>
	<?php endif; ?>
	</div><?php endif; ?>
	<?=bl_checks($Checks)?>
	<?php if ($CertifyBlocks): ?><?=bl_checks(array_map(function ($t) { return ['level' => 'block', 'text' => $t]; }, $CertifyBlocks))?><?php endif; ?>
	<?php if ($_status === 'draft' && !$_blocks): ?>
		<?php if ($_warns && !$Ballot['override_note']): ?>
		<form data-bl="update" class="bl-inline"><?=$_hid?><label class="bl-field"><span>To go ahead anyway, say why. Members will see this.</span><input type="text" name="override_note" maxlength="500" required></label><button class="bl-btn">Save reason</button><?=$_msg?></form>
		<?php else: ?><div class="bl-head-row"><button class="bl-btn bl-btn-go" data-bl-do="post" data-bl-save="#bl-dates" data-ballot_id="<?=$_id?>" data-confirm="Post it for everyone to see? You can still change things, and changes are listed in its history.">Post it</button><p class="bl-msg" role="alert" hidden></p></div><?php endif; ?>
	<?php elseif ($_status === 'posted' && $_pending): ?><a class="bl-btn bl-btn-go" href="#candidates">Look over candidates</a>
	<?php elseif ($_status === 'posted' && $Waiting !== '' && $_votes): ?><?php if ($_declared && $_empty): ?><a class="bl-btn bl-btn-go" href="#candidates">Enter a candidate</a><?php elseif (!$AutoRoll && !$Roll['rows']): ?><a class="bl-btn bl-btn-go" href="#voters">Add voters</a><?php endif; ?>
	<?php elseif ($_status === 'closed' && !$CertifyBlocks): ?>
		<button class="bl-btn bl-btn-go" data-bl-do="certify" data-ballot_id="<?=$_id?>" data-confirm="<?=$_votes ? 'Certify and publish these results? Everyone can see them, and they cannot be changed.' : 'Close this Althing? Its record is kept.'?>"><?=$_votes ? 'Certify and publish' : 'Close it'?></button>
	<?php endif; ?>
	<?php if (in_array($_status, ['posted', 'open', 'certified'], true)): ?><button class="bl-btn" type="button" data-bl-link="Ballot/show/<?=$_id?>"><i class="fas fa-link" aria-hidden="true"></i>&nbsp; <?=$_status === 'certified' && $_votes ? 'Copy link to the results' : 'Copy link for members'?></button><?php endif; ?>
</section>
<?=bl_to_write($ToWrite, $MayWrite, $Org['kingdom_id'])?>

<nav class="bl-tabs" role="tablist" data-bl-first="<?=$_first?>"><?php foreach ($_tabs as $_k => $_l): ?><button type="button" role="tab" id="tab-<?=$_k?>" aria-controls="pane-<?=$_k?>" data-bl-tab="<?=$_k?>"><?=bl_h($_l)?></button><?php endforeach; ?></nav>

<div id="pane-setup" role="tabpanel" aria-labelledby="tab-setup" class="bl-pane">
	<?php ob_start(); /* The schedule form: first for an election, after the items for an Althing. */ ?>
	<form class="bl-card" data-bl="update" data-done="Saved." id="bl-dates"><?=$_hid?>
		<h2>Dates and details</h2>
		<?php if ($_status === 'draft'): ?><p class="bl-sub"><?='These dates are a suggestion' . ($Rules['Corpora'] !== '' && $Org['type'] === 'kingdom' ? ' that fits your corpora' : '') . '. '?>Times are <?=bl_h(date('T'))?>.</p><?php elseif ($_setup): ?><p class="bl-sub">Times are <?=bl_h(date('T'))?>.</p><?php endif; ?>
		<?php if (!$_setup): ?><fieldset disabled><?php endif; ?>
		<label class="bl-field"><span>Title</span><input type="text" name="title" maxlength="160" value="<?=bl_h($Ballot['title'])?>" required></label>
		<div class="bl-grid">
			<?php if ($_election): ?>
			<label class="bl-field"><span>Members can declare until</span><input type="datetime-local" name="declare_close_at" value="<?=bl_field_time($Ballot['declare_close_at'])?>"></label>
			<?php endif; ?>
			<?php /* With nothing to vote on, vote_close_at is when discussion ends. */ $_talk = $Items && !$_votes; ?>
			<?php if (!$_talk || $_status === 'posted'): ?>
			<label class="bl-field"><span>Voting opens<?=$_talk ? ' <em>only if you add a vote</em>' : ''?></span><input type="datetime-local" name="vote_open_at" value="<?=bl_field_time($Ballot['vote_open_at'])?>"></label>
			<?php endif; ?>
			<label class="bl-field"><span><?=$_talk ? 'Discussion ends' : 'Voting closes'?></span><input type="datetime-local" name="vote_close_at" value="<?=bl_field_time($Ballot['vote_close_at'])?>"></label>
		</div>
		<?php if ($_warns || $Ballot['override_note'] || (!$_election && $_status === 'posted' && $Rules['Cites'] && $Org['type'] === 'kingdom')): ?><label class="bl-field"><span>Reason for the timing <em>only if it departs from the corpora; members see this</em></span><input type="text" name="override_note" maxlength="500" value="<?=bl_h($Ballot['override_note'])?>"></label><?php endif; ?>
		<?php if ($_setup): ?><details<?=$Ballot['description_md'] || $Ballot['discussion_url'] || $Ballot['emergency_basis'] || $Ballot['declare_open_at'] || $Ballot['meeting_at'] ? ' open' : ''?>><summary>More options</summary><?php endif; ?>
		<?php if ($_election): ?>
		<label class="bl-field"><span>Declarations open <em>leave empty to open them when you post</em></span><input type="datetime-local" name="declare_open_at" value="<?=bl_field_time($Ballot['declare_open_at'])?>"></label>
		<?php else: ?>
		<label class="bl-field"><span>Emergency Althing</span><select name="emergency_basis"><option value="">No, a standard Althing</option><?php foreach ($Rules['EmergencyBases'] as $_k => $_l): ?><option value="<?=$_k?>"<?=$Ballot['emergency_basis'] === $_k ? ' selected' : ''?>><?=bl_h($_l)?></option><?php endforeach; ?></select></label>
		<div class="bl-grid">
			<label class="bl-field"><span>Meeting <em>if you also gather in person or on a call</em></span><input type="datetime-local" name="meeting_at" value="<?=bl_field_time($Ballot['meeting_at'])?>"></label>
			<label class="bl-field"><span>Where</span><input type="text" name="meeting_place" maxlength="200" value="<?=bl_h($Ballot['meeting_place'])?>"></label>
		</div>
		<?php endif; ?>
		<label class="bl-field"><span>Discussion link <em>optional</em></span><input type="url" name="discussion_url" maxlength="300" placeholder="https://" value="<?=bl_h($Ballot['discussion_url'])?>"></label>
		<label class="bl-field"><span>Introduction <em>optional, Markdown</em></span><textarea name="description_md" rows="4" maxlength="8000"><?=bl_h($Ballot['description_md'])?></textarea></label>
		<?php if ($_setup): ?></details><?php endif; ?>
		<?=$_msg?>
		<?php if (!$_setup): ?></fieldset><?php else: ?><button class="bl-btn bl-btn-go">Save</button><?php endif; ?>
	</form>
	<?php $_schedule = ob_get_clean(); if ($_election) { echo $_schedule; } ?>

	<section class="bl-card">
		<h2><?=$_election ? 'Offices' : 'Agenda items'?></h2>
		<?php if (!$Items): ?><p class="bl-empty">Nothing here yet.</p><?php endif; ?>
		<ol class="bl-items" data-bl-sort="<?=$_id?>">
		<?php foreach ($Items as $_it): ?>
			<li data-id="<?=$_it['item_id']?>">
				<div class="bl-item-row"><div><strong><?=bl_h($_it['title'])?></strong><?php if (!$_election): ?> <span class="bl-tag"><?=$_types[$_it['item_type']]?></span><?php endif; ?></div>
				<span class="bl-item-tools">
				<?php if ($_setup): ?>
					<?php if (count($Items) > 1): ?><button type="button" class="bl-icon" data-bl-move="-1" aria-label="Move <?=bl_h($_it['title'])?> up"><i class="fas fa-arrow-up"></i></button><button type="button" class="bl-icon" data-bl-move="1" aria-label="Move <?=bl_h($_it['title'])?> down"><i class="fas fa-arrow-down"></i></button><?php endif; ?>
					<button type="button" class="bl-icon" data-bl-do="item_remove" data-item_id="<?=$_it['item_id']?>" data-confirm="Remove <?=bl_h($_it['title'])?>?<?=$_it['candidates'] ? ' Its candidates go too.' : ''?>" aria-label="Remove <?=bl_h($_it['title'])?>"><i class="fas fa-trash"></i></button>
				<?php endif; ?>
				<?php if ($_it['item_type'] === 'discussion' && in_array($_status, ['posted', 'closed', 'certified'], true) && $CarryBlocks[$_it['item_id']] !== ''): ?><span class="bl-sub"><?=bl_h($CarryBlocks[$_it['item_id']])?></span>
				<?php elseif ($_it['item_type'] === 'discussion' && in_array($_status, ['posted', 'closed', 'certified'], true)): ?>
					<form data-bl="carry" class="bl-inline"><input type="hidden" name="item_id" value="<?=$_it['item_id']?>">
						<?php if ($DraftAlthings): ?><select name="to" aria-label="Althing to carry it to"><?php foreach ($DraftAlthings as $_d): ?><option value="<?=$_d['ballot_id']?>"><?=bl_h($_d['title'])?></option><?php endforeach; ?><option value="0">A new Althing</option></select><?php endif; ?>
						<button class="bl-btn">Carry to a vote</button><?=$_msg?></form>
				<?php endif; ?></span></div>
				<?php if ($_setup && $_it['item_type'] !== 'discussion' || $_setup && !$_it['proposal_id']): ?>
				<details><summary><?=$_election ? 'Options' : 'Edit'?></summary><form data-bl="item"><?=$_hid?><input type="hidden" name="item_id" value="<?=$_it['item_id']?>">
					<?php if (in_array($_it['item_type'], ['motion', 'poll', 'discussion', 'corpora'], true) && !$_it['proposal_id']): ?><label class="bl-field"><span>Title</span><input type="text" name="title" maxlength="200" value="<?=bl_h($_it['title'])?>" required></label><?php endif; ?>
					<?php if ($_it['item_type'] === 'corpora' && !$_it['proposal_id']): ?><?=bl_quoted_fields($_it['snapshot'])?><?php endif; ?>
					<label class="bl-field"><span>Details <em>optional, Markdown</em></span><textarea name="body_md" rows="4" maxlength="12000"><?=bl_h($_it['body_md'])?></textarea></label>
					<?php if ($_it['item_type'] === 'poll'): ?><label class="bl-field"><span>Choices, one per line</span><textarea data-lines="options" rows="4"><?=bl_h(implode("\n", $_it['options']))?></textarea></label><input type="hidden" name="threshold" value="plurality">
					<?php elseif ($_it['item_type'] !== 'discussion'): $_threshold($_it['threshold'], $_it['item_type'] === 'office'); endif; ?>
					<?=$_msg?><button class="bl-btn">Save item</button>
				</form></details>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
		</ol>
		<?php if ($_setup && $_election): $_left = array_diff_key($Offices, array_flip(array_column($Items, 'office_key'))); if ($_left): ?>
		<form data-bl="item" class="bl-inline"><?=$_hid?><input type="hidden" name="item_type" value="office"><label class="bl-field"><span>Add an office</span><select name="office_key"><?php foreach ($_left as $_k => $_o): ?><option value="<?=$_k?>"><?=bl_h($_o['label'])?></option><?php endforeach; ?></select></label><button class="bl-btn">Add</button><?=$_msg?></form>
		<?php endif; endif; ?>
	</section>

	<?php if ($_setup && !$_election): ?>
	<form class="bl-card" data-bl="item"><?=$_hid?>
		<h2>Add an item</h2>
		<label class="bl-field"><span>Kind</span><select name="item_type">
			<option value="motion">Vote: yes or no</option>
			<?php if ($Org['type'] === 'kingdom'): ?><option value="corpora">Corpora change: yes or no</option><?php endif; ?>
			<option value="discussion">Discussion only</option><option value="poll">Choose one of several</option>
			<option value="confidence">Vote of confidence in an appointee</option><option value="removal">Remove an officer</option></select></label>
		<div data-bl-when="item_type=corpora">
			<?php if ($Proposals): ?><label class="bl-field"><span>Proposal</span><select name="proposal_id"><?php foreach ($Proposals as $_p): ?><option value="<?=(int) $_p['proposal_id']?>"><?=bl_h($_p['title'])?></option><?php endforeach; ?><option value="">Write it here instead</option></select></label><?php endif; ?>
			<div<?=$Proposals ? ' data-bl-when="proposal_id="' : ''?>><label class="bl-field"><span>Title</span><input type="text" name="title" maxlength="200" placeholder="What will be true if it passes"></label><?=bl_quoted_fields()?></div>
		</div>
		<?php if ($Proposals): ?><div data-bl-when="item_type=discussion"><label class="bl-field"><span>About a corpora proposal <em>optional</em></span><select name="about_id"><option value="">No</option><?php foreach ($Proposals as $_p): ?><option value="<?=(int) $_p['proposal_id']?>"><?=bl_h($_p['title'])?></option><?php endforeach; ?></select></label></div><?php endif; ?>
		<div data-bl-when="item_type=confidence,removal"><?php $_player('subject_id', 'Player'); ?>
			<label class="bl-field"><span>Office</span><select name="office_key"><?php foreach ($Offices as $_k => $_o): ?><option value="<?=$_k?>"><?=bl_h($_o['label'])?></option><?php endforeach; ?></select></label></div>
		<div data-bl-when="item_type=motion,discussion,poll"><label class="bl-field"><span>Title</span><input type="text" name="title" maxlength="200" placeholder="What will be true if it passes"></label></div>
		<div data-bl-when="item_type=poll"><label class="bl-field"><span>Choices, one per line</span><textarea data-lines="options" rows="4"></textarea></label></div>
		<label class="bl-field"><span>Details <em>optional, Markdown</em></span><textarea name="body_md" rows="4" maxlength="12000"></textarea></label>
		<div data-bl-when="item_type=motion,corpora,confidence,removal"><?php $_threshold('majority'); ?></div>
		<?=$_msg?><button class="bl-btn bl-btn-go">Add item</button>
	</form>
	<?php endif; ?>
	<?php if (!$_election) { echo $_schedule; } ?>

	<?php if ($_status === 'open'): ?>
	<form class="bl-card" data-bl="extend"><h2>Extend voting</h2><?=$_hid?><div class="bl-inline"><label class="bl-field"><span>New closing time</span><input type="datetime-local" name="vote_close_at" value="<?=bl_field_time($Ballot['vote_close_at'])?>" required></label><button class="bl-btn">Extend</button></div><?=$_msg?></form>
	<?php endif; ?>
	<?php if (!in_array($_status, ['certified', 'cancelled'], true)): ?>
	<form class="bl-card bl-quiet" data-bl="cancel" data-confirm="<?=$_status === 'draft' ? 'Delete this draft?' : 'Cancel this? Votes already cast will not be counted.'?>"><?=$_hid?>
		<?php if ($_status === 'draft'): ?><button class="bl-btn bl-btn-bad">Delete this draft</button>
		<?php else: ?><div class="bl-inline"><label class="bl-field"><span>Cancel, with a reason members will see</span><input type="text" name="why" maxlength="400" required></label><button class="bl-btn bl-btn-bad">Cancel it</button></div><?php endif; ?><?=$_msg?></form>
	<?php endif; ?>
</div>

<?php if ($_election): ?>
<div id="pane-candidates" role="tabpanel" aria-labelledby="tab-candidates" class="bl-pane" hidden>
	<?php foreach ($Items as $_it): ?>
	<section class="bl-card"><h2><?=bl_h($_it['title'])?></h2>
		<?php if (!$_it['candidates']): ?><p class="bl-empty">No one has declared.</p><?php endif; ?>
		<?php foreach ($_it['candidates'] as $_c): ?>
		<div class="bl-cand">
			<p class="bl-cand-name"><a href="<?=UIR?>Player/profile/<?=$_c['mundane_id']?>"><?=bl_h($_c['persona'])?></a> <small><?=bl_h($_c['park'])?></small>
				<span class="bl-pill bl-pill-<?=['declared' => 'posted', 'qualified' => 'passed', 'disqualified' => 'failed', 'withdrawn' => 'draft'][$_c['status']]?>"><?=['declared' => 'Needs a decision', 'qualified' => 'On the ballot', 'disqualified' => 'Did not qualify', 'withdrawn' => 'Withdrew'][$_c['status']]?></span></p>
			<?php if ($_c['status'] !== 'withdrawn'): ?>
			<ul class="bl-reqs"><?php foreach ($CandChecks[$_c['candidate_id']] as $_k): ?><li class="is-<?=$_k['state']?>"><i class="fas <?=['yes' => 'fa-check', 'no' => 'fa-times', 'ask' => 'fa-user-check'][$_k['state']]?>" aria-hidden="true"></i> <?=bl_h($_k['text'])?><?=bl_cite($_k['cite'])?><?=$_k['state'] === 'ask' ? ' <small>check this yourself</small>' : ''?></li><?php endforeach; ?></ul>
			<?php if ($_c['decision_note']): ?><p class="bl-sub"><?=bl_h($_c['decision_note'])?></p><?php endif; ?>
			<?php if ($_setup): $_unmet = array_filter($CandChecks[$_c['candidate_id']], function ($k) { return $k['state'] === 'no'; }); ?>
			<?php /* Each reason sits in the form it belongs to, so Enter can only do the one thing. */ ?>
			<div class="bl-decide">
			<?php if ($_c['status'] !== 'qualified' && !$_unmet): ?><form data-bl="decide"><input type="hidden" name="candidate_id" value="<?=$_c['candidate_id']?>"><input type="hidden" name="as" value="qualified"><button class="bl-btn bl-btn-go">Put on the ballot</button><?=$_msg?></form><?php endif; ?>
			<?php if ($_c['status'] !== 'disqualified'): ?><details><summary><?=$_c['status'] === 'qualified' ? 'Take off the ballot' : 'Does not qualify'?></summary><form data-bl="decide" class="bl-inline"><input type="hidden" name="candidate_id" value="<?=$_c['candidate_id']?>"><input type="hidden" name="as" value="disqualified">
				<label class="bl-field"><span>Why <em>they will see this</em></span><input type="text" name="note" maxlength="300" required value="<?=bl_h(implode('. ', array_column($_unmet, 'text')))?>"></label><button class="bl-btn">Keep off the ballot</button><?=$_msg?></form></details><?php endif; ?>
			<?php if ($_c['status'] !== 'qualified' && $_unmet): ?><details><summary>Qualifies anyway</summary><form data-bl="decide" class="bl-inline"><input type="hidden" name="candidate_id" value="<?=$_c['candidate_id']?>"><input type="hidden" name="as" value="qualified">
				<label class="bl-field"><span>Why, when the ORK shows otherwise</span><input type="text" name="note" maxlength="300" required placeholder="Passed the test on paper, not entered yet"></label><button class="bl-btn">Put on the ballot</button><?=$_msg?></form></details><?php endif; ?>
			<?php if ($_c['status'] !== 'disqualified'): ?><button class="bl-btn bl-btn-quiet" type="button" data-bl-do="withdraw" data-candidate_id="<?=$_c['candidate_id']?>" data-confirm="Record that <?=bl_h($_c['persona'])?> withdrew?">They withdrew</button><?php endif; ?>
			</div>
			<?php endif; endif; ?>
		</div>
		<?php endforeach; ?>
		<?php if ($_setup): ?><details><summary>Enter a declaration made in person</summary><form data-bl="candidate"><input type="hidden" name="item_id" value="<?=$_it['item_id']?>"><?php $_player('mundane_id', 'Player'); ?>
			<label class="bl-field"><span>Statement <em>optional</em></span><textarea name="statement" rows="3" maxlength="6000"></textarea></label><?=$_msg?><button class="bl-btn">Add candidate</button></form></details><?php endif; ?>
	</section>
	<?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($_votes): $_onroll = array_filter($Roll['rows'], function ($r) { return $r['on_roll']; }); ?>
<div id="pane-voters" role="tabpanel" aria-labelledby="tab-voters" class="bl-pane" hidden>
	<section class="bl-card"><h2>Who can vote</h2>
		<?php if ($AutoRoll): ?>
		<p><?=$_setup ? 'The roll is built from the ORK\'s voting-eligibility report when voting opens. You can look at it now and correct it.' : 'Built from the ORK\'s voting-eligibility report when voting opened. Anyone who becomes eligible while voting is open can vote.'?><?=bl_cite($Rules['Cites']['voter'] ?? '')?></p>
		<?php if ($Rules['VoterMinAge']): ?><p class="bl-sub">The ORK does not hold birth dates. Take anyone under <?=$Rules['VoterMinAge']?> off the roll.</p><?php endif; ?>
		<?php if ($_setup || $_status === 'open'): ?><button class="bl-btn" data-bl-do="roll_refresh" data-ballot_id="<?=$_id?>"><?=$_onroll ? 'Check eligibility again' : 'Show who is eligible today'?></button><p class="bl-msg" role="alert" hidden></p><?php endif; ?>
		<?php else: ?><p>The ORK has no voting-eligibility rule for this kingdom, so you keep the roll. Members not on it cannot vote.</p>
		<?php if ($_setup): ?><button class="bl-btn" data-bl-do="roll_seed" data-ballot_id="<?=$_id?>">Add everyone who signed in within six months</button><p class="bl-msg" role="alert" hidden></p><?php endif; ?>
		<?php endif; ?>
	</section>
	<?php if (in_array($_status, ['draft', 'posted', 'open'], true)): ?>
	<form class="bl-card" data-bl="roll_override"><h2>Correct the roll</h2><?=$_hid?>
		<div class="bl-grid"><?php $_player('mundane_id', 'Player'); ?>
		<label class="bl-field"><span>Do what</span><select name="to"><option value="added">Add to the roll</option><option value="removed">Take off the roll</option></select></label></div>
		<label class="bl-field"><span>Reason <em>kept with the roll</em></span><input type="text" name="note" maxlength="300" required></label><?=$_msg?><button class="bl-btn">Save correction</button></form>
	<?php endif; ?>
	<?php if ($Roll['rows']): ?>
	<section class="bl-card"><h2><?=count($_onroll)?> on the roll<?=$Turnout['voted'] ? ', ' . $Turnout['voted'] . ' voted' : ''?></h2>
		<?php if (count($Roll['parks']) > 1): ?><details><summary>By park</summary><table class="bl-table"><thead><tr><th>Park</th><th class="bl-num">Voters</th><th class="bl-num">Voted</th></tr></thead><tbody><?php foreach ($Roll['parks'] as $_p): ?><tr><td><?=bl_h($_p['park'])?></td><td class="bl-num"><?=$_p['voters']?></td><td class="bl-num"><?=$_p['voted']?></td></tr><?php endforeach; ?></tbody></table></details><?php endif; ?>
		<label class="bl-field"><span>Find</span><input type="search" data-bl-filter="#roll-rows" placeholder="Persona or park"></label>
		<div class="bl-scroll"><table class="bl-table"><thead><tr><th>Persona</th><th>Park</th><th>Voted</th><th></th></tr></thead><tbody id="roll-rows">
		<?php foreach ($Roll['rows'] as $_r): ?><tr<?=$_r['on_roll'] ? '' : ' class="is-off"'?>>
			<td><a href="<?=UIR?>Player/profile/<?=$_r['mundane_id']?>"><?=bl_h($_r['persona'])?></a><?php if ($_r['override']): ?><br><small><?=$_r['override'] === 'added' ? 'Added' : 'Taken off'?> by <?=bl_h($_r['by'])?>: <?=bl_h($_r['note'])?></small><?php endif; ?></td>
			<td><?=bl_h($_r['park'])?></td><td><?=$_r['voted'] ? ucfirst($_r['voted']) : ''?></td>
			<td class="bl-num"><?php if (in_array($_status, ['open', 'closed'], true) && $_r['on_roll'] && $_r['voted'] !== 'online'): ?><button class="bl-btn bl-btn-small" data-bl-do="paper" data-ballot_id="<?=$_id?>" data-mundane_id="<?=$_r['mundane_id']?>" data-voted="<?=$_r['voted'] ? '' : 1?>"><?=$_r['voted'] ? 'Undo' : 'Voted on paper'?></button>
			<?php elseif ($_r['override'] && !$_r['voted'] && ($_setup || $_status === 'open')): ?><button class="bl-btn bl-btn-small" data-bl-do="roll_override" data-ballot_id="<?=$_id?>" data-mundane_id="<?=$_r['mundane_id']?>" data-to="clear">Undo correction</button><?php endif; ?></td></tr><?php endforeach; ?>
		</tbody></table></div></section>
	<?php endif; ?>
</div>
<?php endif; ?>

<?php if (isset($_tabs['results'])): ?>
<div id="pane-results" role="tabpanel" aria-labelledby="tab-results" class="bl-pane" hidden>
	<?php if ($_live): ?><p class="bl-sub">Online votes so far. Paper votes are added after voting closes. Reload the page to update.</p><?php endif; ?>
	<?php if ($Results === null): ?><p class="bl-empty">Cancelled votes are not counted.</p><?php endif; ?>
	<?php if ($_status === 'closed' && ($Turnout['paper'] > 0 || array_filter($Results ?? [], function ($r) { return array_sum($r['paper'] ?? []) > 0; }))): ?>
	<form class="bl-card" data-bl="paper_counts"><h2>Paper counts</h2><?=$_hid?><p><?=$Turnout['paper']?> <?=$Turnout['paper'] === 1 ? 'person is' : 'people are'?> marked as voting on paper. Blank or spoiled answers can be left out.</p>
		<?php foreach ($Items as $_it): if ($_it['format'] === 'none') { continue; } ?><fieldset class="bl-paper"><legend><?=bl_h($_it['title'])?></legend>
		<?php foreach (Ballot::choices($_it) as $_k => $_l): ?><label><span><?=bl_h($_l)?></span><input type="number" min="0" max="<?=$Turnout['paper']?>" inputmode="numeric" name="counts[<?=$_it['item_id']?>][<?=bl_h($_k)?>]" value="<?=(int) ($Results[$_it['item_id']]['paper'][$_k] ?? 0)?>"></label><?php endforeach; ?></fieldset><?php endforeach; ?>
		<?=$_msg?><button class="bl-btn bl-btn-go">Save paper counts</button></form>
	<?php endif; ?>
	<?php foreach ($Items as $_it): $_r = $Results[$_it['item_id']] ?? null; if (!$_r) { continue; } $_ch = Ballot::choices($_it); $_seat = $_status === 'certified' ? Ballot::seating($_it) : null; ?>
	<section class="bl-card"><h2><?=bl_h($_it['title'])?></h2><?=bl_result($_it, $_r, $_live)?>
		<?php if ($_status === 'closed' && $PaperBlock === '' && ($_r['outcome'] === 'tied' || !empty($_r['broken']))): ?>
		<form data-bl="tie"><input type="hidden" name="item_id" value="<?=$_it['item_id']?>"><p><?=$_r['breaker'] ? bl_h($_r['breaker']['persona']) . ' (' . bl_h($_r['breaker']['role']) . ') breaks the tie.' : 'No seated officer can break this tie.'?><?=bl_cite($Rules['Cites']['tie'] ?? '')?> They can do it from the member view, or you can record what they decided.</p>
			<div class="bl-choices bl-choices-row"><?php foreach ($_r['leaders'] as $_k): ?><label class="bl-choice"><input type="radio" name="choice" value="<?=bl_h($_k)?>" required<?=(string) $_it['winner_choice'] === (string) $_k ? ' checked' : ''?>><span><?=bl_h($_ch[$_k])?></span></label><?php endforeach; ?></div>
			<label class="bl-field"><span>Who decided, and when</span><input type="text" name="note" maxlength="300"></label><?=$_msg?><button class="bl-btn">Record the decision</button></form>
		<?php endif; ?>
		<?php if ($_status === 'certified' && $_it['outcome'] === 'runoff' && $_it['item_type'] === 'office'): $_again = in_array($_it['title'], $_begun, true); ?><?php if ($_again): ?><p>The run-off is under <a href="<?=UIR?>Ballot/index/<?=ucfirst($Org['type'])?>/<?=(int) $Org['id']?>">all elections and Althings</a>.</p><?php endif; ?><button class="bl-btn<?=$_again ? ' bl-btn-quiet' : ' bl-btn-go'?>" data-bl-do="runoff" data-item_id="<?=$_it['item_id']?>" data-confirm="Set up a run-off between the leaders? It starts as a draft with dates filled in, for you to post."><?=$_again ? 'Set up another' : 'Set up a run-off'?></button><p class="bl-msg" role="alert" hidden></p><?php endif; ?>
		<?php if ($_it['seated_at']): ?><p class="bl-sub"><i class="fas fa-check" aria-hidden="true"></i> Seated <?=bl_when($_it['seated_at'], 'M j, Y')?>.</p>
		<?php elseif ($_seat && !$Standing['authority']): ?><p class="bl-sub">An officer with ORK access seats them when they take office.</p>
		<?php elseif ($_seat): ?><button class="bl-btn" data-bl-do="seat" data-item_id="<?=$_it['item_id']?>" data-confirm="Make <?=bl_h($_seat['persona'] ?: 'them')?> <?=bl_h($_seat['role'])?> of <?=bl_h($Org['name'])?> now? This replaces the current officer and their access.">Seat <?=bl_h($_seat['persona'] ?: 'them')?> as <?=bl_h($_seat['role'])?></button><p class="bl-msg" role="alert" hidden></p><p class="bl-sub">Do this when they take office.</p>
		<?php elseif ($_status === 'certified' && $_it['item_type'] === 'removal' && $_it['outcome'] === 'passed'): ?><p class="bl-sub">Vacate the office from the <?=$Org['type']?>'s officer list.</p><?php endif; ?>
	</section>
	<?php endforeach; ?>
</div>
<?php endif; ?>

<div id="pane-history" role="tabpanel" aria-labelledby="tab-history" class="bl-pane" hidden>
	<section class="bl-card"><h2>History</h2><div class="bl-scroll"><table class="bl-table"><thead><tr><th>When</th><th>What</th><th>By</th></tr></thead><tbody><?php foreach ($Log as $_l): ?><tr><td class="bl-nowrap"><?=bl_when($_l['created_at'], 'M j, Y g:i A')?></td><td><?=bl_h($_l['action'])?><?=$_l['detail'] ? '<br><small>' . bl_h($_l['detail']) . '</small>' : ''?></td><td><?=bl_h($_l['by'])?></td></tr><?php endforeach; ?></tbody></table></div></section>
</div>
</div>
</div>
<?=bl_scripts(['corpora-outline', 'corpora-field', 'corpora-read'])?>
