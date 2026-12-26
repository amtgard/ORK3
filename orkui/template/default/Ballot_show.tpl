<?php
/** Ballot/show — what a member sees: the agenda or candidates, the ballot itself, and results. */
$_blIcon    = ($Ballot['kind'] ?? '') === 'althing' ? 'fa-landmark' : 'fa-crown';
$_blTitle   = $Ballot['title'] ?? '';
$_blBack    = empty($Error) ? [UIR . 'Ballot/index/' . ucfirst($Org['type']) . '/' . $Org['id'], 'All elections and Althings'] : null;
$_blActions = !empty($Standing['manage']) ? '<a class="rp-btn-ghost" href="' . UIR . 'Ballot/manage/' . $Ballot['ballot_id'] . '"><i class="fas fa-cog"></i> Manage</a>' : '';
include __DIR__ . '/_ballot_head.tpl';
if (!empty($Error)) { return; }
$_id     = $Ballot['ballot_id'];
$_status = $Ballot['status'];
$_canIds = $Voter['state'] === 'can' ? $Voter['item_ids'] : [];
$_votes  = array_filter($Items, function ($i) { return $i['item_type'] !== 'discussion'; });
?>
<div class="bl-body">
<?php ob_start(); /* The facts: first for a reader, after the ballot for someone here to vote. */ ?>
<section class="bl-card">
	<div class="bl-head-row"><?=bl_status($_status)?><?php if ($Ballot['emergency_basis']): ?><span class="bl-pill bl-pill-closed">Emergency</span><?php endif; ?></div>
	<dl class="bl-facts">
		<?php if ($Ballot['kind'] === 'election' && in_array($_status, ['posted', 'draft'], true)): ?><dt>Declarations</dt><dd><?=$Ballot['declare_open_at'] ? bl_time($Ballot['declare_open_at']) . ' to ' : 'Close '?><?=bl_time($Ballot['declare_close_at'])?></dd><?php endif; ?>
		<?php if ($_votes): ?><dt>Voting</dt><dd><?=bl_time($Ballot['vote_open_at'])?> to <?=bl_time($Ballot['vote_close_at'])?>, online</dd>
		<?php elseif ($Ballot['vote_close_at']): ?><dt>Open until</dt><dd><?=bl_time($Ballot['vote_close_at'])?></dd><?php endif; ?>
		<?php if ($Ballot['meeting_at']): ?><dt>Meeting</dt><dd><?=bl_time($Ballot['meeting_at'])?><?=$Ballot['meeting_place'] ? ', ' . bl_h($Ballot['meeting_place']) : ''?></dd><?php endif; ?>
		<?php if ($Ballot['emergency_basis']): ?><dt>Called by</dt><dd><?=bl_h($Rules['EmergencyBases'][$Ballot['emergency_basis']] ?? '')?></dd><?php endif; ?>
		<?php if ($Standing['conductor']): ?><dt>Run by</dt><dd><a href="<?=UIR?>Player/profile/<?=$Standing['conductor']['mundane_id']?>"><?=bl_h($Standing['conductor']['persona'])?></a>, <?=bl_h($Standing['conductor']['role'])?></dd><?php endif; ?>
		<?php if ($Ballot['discussion_url']): ?><dt>Discussion</dt><dd><a href="<?=bl_h($Ballot['discussion_url'])?>" rel="noopener nofollow"><?=bl_h(preg_replace('~^https?://~', '', $Ballot['discussion_url']))?></a></dd><?php endif; ?>
		<?php if ($_votes && !in_array($_status, ['draft', 'posted', 'cancelled'], true)): ?><dt>Turnout</dt><dd><?=$Turnout['voted']?> of <?=$Turnout['voters']?> voters</dd><?php endif; ?>
	</dl>
	<?php if ($Ballot['override_note']): ?><p class="bl-sub">Note on timing: <?=bl_h($Ballot['override_note'])?></p><?php endif; ?>
</section>
<?php $_facts = ob_get_clean(); if (!$_canIds) { echo $_facts; } ?>
<?php if ($Ballot['description_md']): ?><section class="bl-card bl-md"><?=Ballot::markdown($Ballot['description_md'])?></section><?php endif; ?>
<?=bl_to_write($ToWrite, $MayWrite, $Org['kingdom_id'])?>

<?php if ($_status === 'cancelled'): ?>
<div class="bl-note bl-note-bad">Cancelled<?=$Cancelled !== '' ? ': ' . bl_h($Cancelled) : '.'?></div>
<?php elseif ($Waiting !== '' && $_votes): ?>
<div class="bl-note">Voting has not opened yet. <?=bl_h($Waiting)?></div>
<?php elseif ($_canIds): $_pick = count($_canIds); ?>
<div class="bl-note bl-note-good"><strong>You can vote.</strong> <?=$_pick === 1 ? 'Make your choice' : 'Make your ' . $_pick . ' choices'?> below, then press Review and cast. Voting closes <?=bl_time($Ballot['vote_close_at'])?>.</div>
<?php elseif ($Voter['state'] === 'voted'): ?>
<div class="bl-note bl-note-good"><i class="fas fa-check" aria-hidden="true"></i> <?=$Voter['method'] === 'paper' ? 'You voted on paper.' : 'Your vote is in.'?><?=$_status === 'certified' ? '' : ' Results appear here once an officer certifies them.'?></div>
<?php elseif ($Voter['state'] === 'guest' && $_votes && in_array($_status, ['posted', 'open'], true)): ?>
<div class="bl-note bl-head-row"><span><?=$_status === 'open' ? 'Log in with your ORK account to vote.' : 'Log in to see whether you can vote' . ($Ballot['kind'] === 'election' ? ' or to declare for office' : '') . '.'?></span><a class="bl-btn bl-btn-go" href="<?=UIR?>Login/login/Ballot/show/<?=$_id?>">Log in</a></div>
<?php elseif ($Voter['state'] === 'eligible' && $_votes): ?>
<div class="bl-note bl-note-good"><i class="fas fa-check" aria-hidden="true"></i> You are eligible to vote as of today. Voting opens <?=bl_time($Ballot['vote_open_at'])?>, and you will get a notification.</div>
<?php elseif ($Voter['state'] === 'not_eligible' && $_votes && !$IsMember): ?>
<div class="bl-note">This vote is for members of <?=bl_h($Org['name'])?>. If you play there, ask your Prime Minister to move your ORK record.</div>
<?php elseif ($Voter['state'] === 'not_eligible' && $_votes && $IsMember): ?>
<div class="bl-note bl-note-bad"><strong><?=$_status === 'open' ? 'You cannot vote on this.' : 'You could not vote on this today.'?></strong> <?=bl_h(implode(' ', $Voter['missing']))?>
	<?=$Standing['conductor'] ? 'If that is wrong, tell <a href="' . UIR . 'Player/profile/' . $Standing['conductor']['mundane_id'] . '">' . bl_h($Standing['conductor']['persona']) . '</a>, who can correct the list of voters' . ($_status === 'open' ? ' until voting closes' : '') . '.' : ''?></div>
<?php elseif ($_status === 'closed' && $_votes): ?>
<div class="bl-note">Voting has closed. Results appear here once an officer certifies them.</div>
<?php elseif ($Voter['state'] === 'can' && !$_canIds): ?>
<div class="bl-note">Nothing on this ballot is open to you. Class guild contests are voted on by that guild's members.</div>
<?php endif; ?>

<?php foreach ($MyTies as $_iid => $_r): $_it = current(array_filter($Items, function ($i) use ($_iid) { return $i['item_id'] === $_iid; })); $_ch = Ballot::choices($_it); ?>
<form class="bl-card" data-bl="tie" data-confirm="Break this tie? It is recorded under your name.">
	<h2><?=bl_h($_it['title'])?> is tied. You break it.</h2>
	<input type="hidden" name="item_id" value="<?=$_iid?>">
	<div class="bl-choices"><?php foreach ($_r['leaders'] as $_k): ?><label class="bl-choice"><input type="radio" name="choice" value="<?=bl_h($_k)?>" required><span><?=bl_h($_ch[$_k])?></span></label><?php endforeach; ?></div>
	<label class="bl-field"><span>Reason <em>optional, public</em></span><input type="text" name="note" maxlength="300"></label>
	<p class="bl-msg" role="alert" hidden></p><button class="bl-btn bl-btn-go">Break the tie</button>
</form>
<?php endforeach; ?>

<?php if ($_canIds): ?><form data-bl="cast" id="bl-cast"><input type="hidden" name="ballot_id" value="<?=$_id?>"><?php endif; ?>
<?php foreach ($Items as $_n => $_it):
	$_iid    = $_it['item_id'];
	$_office = $_it['item_type'] === 'office';
	$_voting = in_array($_iid, $_canIds, true);
	$_mine   = current(array_filter($_it['candidates'], function ($c) use ($Uid) { return $Uid > 0 && $c['mundane_id'] === $Uid; })) ?: null;
	$_shown  = array_filter($_it['candidates'], function ($c) use ($_status) { return $c['status'] === 'qualified' || ($c['status'] === 'declared' && $_status === 'posted'); });
	$_kind   = ['corpora' => 'Corpora change', 'motion' => 'Vote', 'confidence' => 'Vote of confidence', 'removal' => 'Removal from office', 'poll' => 'Choose one', 'discussion' => 'Discussion', 'office' => ''][$_it['item_type']];
	?>
<article class="bl-card bl-item" id="item-<?=$_iid?>">
	<header><h2><?=$_office ? '' : ($_n + 1) . '. '?><?=bl_h($_it['title'])?></h2><?php if ($_kind): ?><span class="bl-tag"><?=$_kind?></span><?php endif; ?>
		<?php if ($_it['threshold'] === 'two_thirds'): ?><span class="bl-tag">Needs two thirds</span><?php endif; ?></header>
	<?php if (!empty($_it['office']['class'])): ?><p class="bl-sub">Voted on by the <?=bl_h($_it['office']['class'])?> guild: a credit in the class in the last 12 months, or 6th level.</p><?php endif; ?>
	<?php if ($_it['body_md']): ?><div class="bl-md"><?=Ballot::markdown($_it['body_md'])?></div><?php endif; ?>
	<?php if ($_it['snapshot'] && !$_it['proposal_id']): ?><?=bl_quoted_change($_it['snapshot'])?><?php elseif ($_it['snapshot']): ?><p class="bl-sub">Proposed by <?=bl_h($_it['snapshot']['author'])?><?=$_it['snapshot']['version'] !== '' ? ', against ' . bl_h($_it['snapshot']['version']) : ''?>. <a href="<?=UIR?>Ballot/proposal/<?=$_it['proposal_id']?>">Open the proposal</a></p><?=bl_proposal_body($_it['snapshot'])?><?php endif; ?>

	<?php if (isset($Results[$_iid])): ?>
		<?=bl_result($_it, $Results[$_iid])?>
	<?php elseif ($_voting && $_it['format'] === 'candidates'): ?>
		<fieldset class="bl-choices"><legend class="bl-hide"><?=bl_h($_it['title'])?></legend>
		<?php foreach ($_it['standing'] as $_c): ?>
			<div class="bl-cand"><label class="bl-choice"><input type="radio" name="choice[<?=$_iid?>]" value="<?=$_c['candidate_id']?>" data-label="<?=bl_h($_it['title'] . ': ' . $_c['persona'])?>"><span><?=bl_h($_c['persona'])?> <small><?=bl_h($_c['park'])?></small></span></label>
			<?php if ($_c['statement_md']): ?><details><summary>Statement</summary><div class="bl-md"><?=Ballot::markdown($_c['statement_md'])?></div></details><?php endif; ?></div>
		<?php endforeach; ?>
			<label class="bl-choice bl-choice-quiet"><input type="radio" name="choice[<?=$_iid?>]" value="abstain" data-label="<?=bl_h($_it['title'])?>: Abstain"><span>Abstain <small>no vote on this one</small></span></label>
		</fieldset>
	<?php else: ?>
		<?php if ($_office): ?>
			<?php if (!$_shown): ?><p class="bl-empty"><?=$_status === 'posted' ? 'No one has declared yet.' : 'No one is standing.'?></p><?php endif; ?>
			<?php foreach ($_shown as $_c): ?>
			<div class="bl-cand"><p class="bl-cand-name"><a href="<?=UIR?>Player/profile/<?=$_c['mundane_id']?>"><?=bl_h($_c['persona'])?></a> <small><?=bl_h($_c['park'])?></small><?php if ($_c['status'] === 'declared'): ?> <span class="bl-tag">Not yet confirmed</span><?php endif; ?></p>
			<?php if ($_c['statement_md']): ?><div class="bl-md"><?=Ballot::markdown($_c['statement_md'])?></div><?php endif; ?></div>
			<?php endforeach; ?>
			<?php if (count($_it['standing']) === 1 && in_array($_status, ['open'], true)): ?><p>Only one person is standing. Vote yes to put them in office, or no to turn them down.<?=bl_cite($Rules['Cites']['confidence'] ?? '')?></p><?php endif; ?>
		<?php endif; ?>
		<?php if ($_voting): ?>
		<fieldset class="bl-choices bl-choices-row"><legend class="bl-hide"><?=bl_h($_it['title'])?></legend>
			<?php foreach (Ballot::choices($_it) as $_k => $_l): ?><label class="bl-choice<?=$_k === 'abstain' ? ' bl-choice-quiet' : ''?>"><input type="radio" name="choice[<?=$_iid?>]" value="<?=bl_h($_k)?>" data-label="<?=bl_h($_it['title'] . ': ' . $_l)?>"><span><?=bl_h($_l)?><?=$_k === 'abstain' ? ' <small>no vote on this one</small>' : ''?></span></label><?php endforeach; ?>
		</fieldset>
		<?php elseif ($_it['format'] === 'options' && !isset($Results[$_iid])): ?>
		<ul class="bl-plain"><?php foreach ($_it['options'] as $_o): ?><li><?=bl_h($_o)?></li><?php endforeach; ?></ul>
		<?php endif; ?>
	<?php endif; ?>

	<?php /* The viewer's own candidacy. Not nested in the voting form: declaring ends before voting opens. */ ?>
	<?php if ($_mine && $_status === 'posted' && $_mine['status'] !== 'withdrawn'): ?>
		<div class="bl-own">
			<h3>Your candidacy</h3>
			<?php if ($_mine['status'] === 'disqualified'): ?><div class="bl-note bl-note-bad">You did not qualify. <?=bl_h($_mine['decision_note'])?></div>
			<?php else: ?>
			<?php if ($_mine['status'] === 'qualified'): ?><p class="bl-sub"><i class="fas fa-check" aria-hidden="true"></i> You are on the ballot.</p>
			<?php else: ?><ul class="bl-reqs"><?php foreach ($MyChecks[$_iid] ?? [] as $_k): ?><li class="is-<?=$_k['state']?>"><i class="fas <?=['yes' => 'fa-check', 'no' => 'fa-times', 'ask' => 'fa-user-check'][$_k['state']]?>" aria-hidden="true"></i> <?=bl_h($_k['text'])?><?=bl_cite($_k['cite'])?><span class="bl-hide"><?=['yes' => ' met', 'no' => ' not met', 'ask' => ' an officer will confirm'][$_k['state']]?></span></li><?php endforeach; ?></ul><?php endif; ?>
			<form data-bl="declare_for" data-done="Saved."><input type="hidden" name="item_id" value="<?=$_iid?>">
				<label class="bl-field"><span>Statement</span><textarea name="statement" rows="5" maxlength="6000"><?=bl_h($_mine['statement_md'])?></textarea></label>
				<p class="bl-msg" role="alert" hidden></p>
				<button class="bl-btn">Save statement</button>
				<button class="bl-btn bl-btn-quiet" type="button" data-bl-do="withdraw" data-candidate_id="<?=$_mine['candidate_id']?>" data-confirm="Withdraw from <?=bl_h($_it['title'])?>? You can declare again until declarations close.">Withdraw</button>
			</form>
			<?php endif; ?>
		</div>
	<?php elseif ($_office && $Declaring && $IsMember): ?>
		<details class="bl-own"><summary>Run for <?=bl_h($_it['title'])?></summary>
			<form data-bl="declare_for"><input type="hidden" name="item_id" value="<?=$_iid?>">
				<label class="bl-field"><span>Statement <em>optional, public, Markdown</em></span><textarea name="statement" rows="5" maxlength="6000"></textarea></label>
				<label class="bl-tick"><input type="checkbox" name="attested" value="1"> <?php
					$_req = array_filter([
						$Rules['CandidateMinAge'] ? 'I am ' . $Rules['CandidateMinAge'] . ' or older' : '', $Rules['CandidateVoter'] ? 'I am a voting member' : '',
						$Rules['CandidateTests'] ? 'my ' . implode(' and ', array_map('ucfirst', $Rules['CandidateTests'])) . ' tests will be current when declarations close' : '',
						$Rules['TwoTermLimit'] ? 'I have not already served two full terms in a row' : '']);
					echo bl_h($_req ? ucfirst(implode(', ', $_req)) . '.' : 'I meet my group\'s requirements for this office.'); ?></label>
				<p class="bl-sub">While you are a candidate you cannot run this election.</p>
				<p class="bl-msg" role="alert" hidden></p><button class="bl-btn bl-btn-go">Declare</button>
			</form></details>
	<?php endif; ?>
</article>
<?php endforeach; ?>
<?php if ($_canIds): ?>
	<div class="bl-castbar"><div><strong data-bl-tally>0 of <?=count($_canIds)?> answered</strong><span class="bl-sub">Your choices are stored without your name. Only officers can see who has voted, and only the officer running this can see totals before voting closes.</span></div>
		<button class="bl-btn bl-btn-go" type="submit">Review and cast</button></div>
	<p class="bl-msg" role="alert" hidden></p>
</form>
<?=$_facts?>
<?php endif; ?>
</div>
</div>
