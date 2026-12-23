<?php
/** Ballot/proposals — every corpora proposal the viewer may see. */
$_blIcon    = 'fa-scroll';
$_blTitle   = 'Corpora proposals';
$_blBack    = empty($Error) ? [UIR . 'Ballot/index/Kingdom/' . $Org['id'], 'Elections and Althings'] : null;
$_blActions = empty($Error) ? '<a class="rp-btn-ghost" href="' . UIR . 'Ballot/corpora/' . $Org['id'] . '"><i class="fas fa-book"></i> Corpora</a>' : '';
include __DIR__ . '/_ballot_head.tpl';
if (!empty($Error)) { return; }
$_groups = ['Being written' => ['draft', 'returned'], 'With the committee' => ['submitted'], 'Ready for an Althing' => ['finalized', 'scheduled'], 'Decided' => ['passed', 'failed', 'withdrawn']];
?>
<div class="bl-body">
	<?php if ($CanPropose): ?><div class="bl-card bl-head-row"><button class="bl-btn bl-btn-go" data-bl-do="propose" data-kingdom_id="<?=$Org['id']?>">Propose a change</button><span class="bl-sub"><?=$Document ? 'Written against ' . bl_h($Document['label']) . '.' : 'You paste the current wording and write the new.'?> Only you can see it until you submit it.</span><p class="bl-msg" role="alert" hidden></p></div>
	<?php if (!$Document && $CanRun): ?><p class="bl-sub">You can also <a href="<?=UIR?>Ballot/corpora/<?=$Org['id']?>">keep your corpora here</a>. Proposals then find the wording, renumber, and can be written in after a vote. Voting works either way.</p><?php endif; ?>
	<?php endif; ?>
	<?php $_any = false; foreach ($_groups as $_name => $_in): $_rows = array_filter($Proposals, function ($p) use ($_in) { return in_array($p['status'], $_in, true); }); if (!$_rows) { continue; } $_any = true; ?>
	<section class="bl-card"><h2><?=$_name?></h2><?php if ($_name === 'Ready for an Althing' && $Document): ?><p><a href="<?=UIR?>Ballot/pending/<?=$Org['id']?>">See them all marked in the corpora</a></p><?php elseif ($_name === 'Decided' && $Awaiting): ?><div class="bl-note bl-head-row"><span><?=$Awaiting?> passed and <?=$Awaiting === 1 ? 'is' : 'are'?> not in the corpora yet.</span><a href="<?=UIR?>Ballot/integrate/<?=$Org['id']?>"><?=$CanIntegrate ? 'Review and write in' : 'See the changes'?></a></div><?php endif; ?><ul class="bl-list"><?php foreach ($_rows as $_p): ?>
		<li><a class="bl-row" href="<?=UIR?>Ballot/proposal/<?=(int) $_p['proposal_id']?>"><i class="fas fa-scroll" aria-hidden="true"></i>
			<span class="bl-row-main"><strong><?=bl_h($_p['title'] !== '' ? $_p['title'] : 'Untitled')?></strong><span class="bl-sub"><?=bl_h($_p['author'])?><?=$_p['cites'] ? ' &middot; ' . bl_h(implode(', ', array_slice($_p['cites'], 0, 4))) . (count($_p['cites']) > 4 ? ' and more' : '') : ''?></span></span><?=bl_status($_p['status'])?></a></li>
	<?php endforeach; ?></ul></section>
	<?php endforeach; ?>
	<?php if (!$_any): ?><p class="bl-empty bl-card">No proposals yet.</p><?php endif; ?>
</div>
</div>
