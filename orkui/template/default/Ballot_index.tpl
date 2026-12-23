<?php
/** Ballot/index — a group's elections and Althings, and the form that starts one. */
$_blIcon    = 'fa-vote-yea';
$_blTitle   = 'Elections and Althings';
$_blActions = empty($Error) && $Org['type'] === 'kingdom' ? '<a class="rp-btn-ghost" href="' . UIR . 'Ballot/proposals/' . $Org['id'] . '"><i class="fas fa-scroll"></i> Corpora proposals</a>' : '';
include __DIR__ . '/_ballot_head.tpl';
if (!empty($Error)) { return; }
$_live = array_filter($Ballots, function ($b) { return in_array($b['status'], ['draft', 'posted', 'open', 'closed'], true); });
$_past = array_filter($Ballots, function ($b) { return !in_array($b['status'], ['draft', 'posted', 'open', 'closed'], true); });
$_line = function ($b) {
	switch ($b['status']) {
		case 'draft': return 'Not posted yet';
		case 'open': return 'Voting closes ' . bl_when($b['vote_close_at']);
		case 'closed': return $b['vote_close_at'] ? 'Voting closed ' . bl_when($b['vote_close_at']) : 'Met ' . bl_when($b['meeting_at']);
		case 'certified': return 'Certified ' . bl_when($b['certified_at'], 'M j, Y');
		case 'cancelled': return 'Cancelled';
	}
	if ($b['kind'] === 'election' && $b['declare_close_at'] > date('Y-m-d H:i:s')) { return 'Declarations close ' . bl_when($b['declare_close_at']); }
	if ($b['vote_open_at']) { return 'Voting opens ' . bl_when($b['vote_open_at']); }
	return 'Meets ' . bl_when($b['meeting_at']);
};
$_list = function ($rows) use ($_line, $Todo) {
	foreach ($rows as $b) {
		$do = $Todo[$b['ballot_id']] ?? ''; ?>
		<li><a class="bl-row" href="<?=UIR?>Ballot/<?=$b['status'] === 'draft' ? 'manage' : 'show'?>/<?=$b['ballot_id']?>">
			<i class="fas <?=$b['kind'] === 'election' ? 'fa-crown' : 'fa-landmark'?>" aria-hidden="true"></i>
			<span class="bl-row-main"><strong><?=bl_h($b['title'])?></strong><span class="bl-sub"><?=bl_h($_line($b))?></span></span>
			<?php if ($do): ?><span class="bl-do"><?=$do === 'vote' ? 'Vote' : 'Declare'?></span><?php endif; ?>
			<?=bl_status($b['status'])?>
		</a></li>
	<?php }
};
?>
<div class="bl-body<?=$CanCreate ? ' bl-two' : ''?>">
	<main>
		<section class="bl-card">
			<h2>Current</h2>
			<?php if ($_live): ?><ul class="bl-list"><?php $_list($_live); ?></ul>
			<?php else: ?><p class="bl-empty">Nothing is scheduled.<?=$CanCreate ? ' Start an election or an Althing with the form on this page.' : ''?></p><?php endif; ?>
		</section>
		<?php if ($_past): ?>
		<section class="bl-card"><h2>Past</h2><ul class="bl-list"><?php $_list($_past); ?></ul></section>
		<?php endif; ?>
	</main>
	<?php if ($CanCreate): ?>
	<aside>
		<form class="bl-card" data-bl="create" id="bl-new">
			<h2>Start a new one</h2>
			<input type="hidden" name="scope_type" value="<?=$Org['type']?>"><input type="hidden" name="scope_id" value="<?=$Org['id']?>">
			<fieldset class="bl-seg"><legend class="bl-hide">Kind</legend>
				<label><input type="radio" name="kind" value="election" checked><span><i class="fas fa-crown" aria-hidden="true"></i> Election</span></label>
				<label><input type="radio" name="kind" value="althing"><span><i class="fas fa-landmark" aria-hidden="true"></i> Althing</span></label>
			</fieldset>
			<div data-bl-when="kind=election">
				<label class="bl-field"><span>Offices</span>
					<select name="office_set"><?php foreach ($OfficeSets as $k => $s): ?><option value="<?=$k?>"><?=bl_h($s['label'])?></option><?php endforeach; ?></select></label>
				<?php foreach ($OfficeSets as $k => $s): if (!$s['offices']) { continue; } ?>
				<p class="bl-sub" data-bl-when="office_set=<?=$k?>"><?=bl_h(implode(', ', array_map(function ($o) use ($Offices) { return $Offices[$o]['label']; }, $s['offices'])))?></p>
				<?php endforeach; ?>
				<div class="bl-picks" data-bl-when="office_set=custom">
					<?php foreach ($Offices as $k => $o): ?><label><input type="checkbox" name="offices[]" value="<?=$k?>"> <?=bl_h($o['label'])?></label><?php endforeach; ?>
				</div>
			</div>
			<label class="bl-field"><span>Title <em>optional</em></span><input type="text" name="title" maxlength="160"></label>
			<p class="bl-msg" role="alert" hidden></p>
			<button class="bl-btn bl-btn-go" type="submit">Continue</button>
			<p class="bl-sub">Nothing is public until you post it.</p>
		</form>
	</aside>
	<?php endif; ?>
</div>
</div>
