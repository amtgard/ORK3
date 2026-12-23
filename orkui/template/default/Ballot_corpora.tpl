<?php
/** Ballot/corpora — read a version of the corpora; officers add versions and keep the committee. */
$_blIcon    = 'fa-book';
$_blTitle   = 'Corpora' . (!empty($Document) ? ' ' . $Document['label'] : '');
$_blBack    = empty($Error) ? [UIR . 'Ballot/proposals/' . $Org['id'], 'Corpora proposals'] : null;
$_blActions = !empty($CanPropose) && !empty($Document) ? '<button class="rp-btn-ghost" data-bl-do="propose" data-kingdom_id="' . $Org['id'] . '"><i class="fas fa-pen"></i> Propose a change</button>' : '';
include __DIR__ . '/_ballot_head.tpl';
if (!empty($Error)) { return; }
$_msg = '<p class="bl-msg" role="alert" hidden></p>';
?>
<div class="bl-body bl-two">
<main>
	<?php if (!$Document): ?><p class="bl-card bl-empty">No corpora is on file yet.<?=$CanRun ? ' Paste its text in the form on this page.' : ''?></p><?php else: ?>
	<?php if ($Document['status'] !== 'current'): ?><div class="bl-note"><?=$Document['status'] === 'draft' ? 'A draft only officers can see. Read it through, then make it current.' : 'This is an earlier version.'?>
		<?php if ($CanRun): ?><div class="bl-head-row"><button class="bl-btn bl-btn-go" data-bl-do="corpora_current" data-document_id="<?=(int) $Document['document_id']?>" data-confirm="Make <?=bl_h($Document['label'])?> the current corpora? Proposals still being written will be checked against it.">Make current</button>
		<?php if ($Document['status'] === 'draft'): ?><button class="bl-btn bl-btn-quiet" data-bl-do="corpora_delete" data-document_id="<?=(int) $Document['document_id']?>" data-kingdom_id="<?=$Org['id']?>" data-confirm="Delete this draft version?">Delete draft</button><?php endif; ?></div><?=$_msg?><?php endif; ?></div><?php endif; ?>
	<article class="bl-card bl-doc">
		<label class="bl-field"><span>Find</span><input type="search" data-bl-filter="#bl-doc-text" placeholder="Words, or a citation"></label>
		<div id="bl-doc-text">
		<?php foreach ($Document['nodes'] as $_n): $_d = (int) $_n['depth']; ?>
		<div class="bl-node bl-node-<?=$_n['kind']?>" id="<?=bl_h(str_replace([' ', '¶'], ['-', 'p'], $_n['cite']))?>" style="--d:<?=max(0, $_d - 2)?>"><span class="bl-cite"><?=bl_h(strpos($_n['cite'], '¶') === false ? $_n['cite'] : '')?></span><span><?=bl_h($_n['text'])?></span></div>
		<?php endforeach; ?>
		</div>
	</article><?php endif; ?>
</main>
<aside>
	<?php if ($Document): ?><section class="bl-card"><h2>Versions</h2><ul class="bl-list"><?php foreach ($Documents as $_v): ?><li><a class="bl-row" href="<?=UIR?>Ballot/corpora/<?=$Org['id']?>/<?=(int) $_v['document_id']?>"><span class="bl-row-main"><strong><?=bl_h($_v['label'])?></strong><?php if ($_v['effective_on']): ?><span class="bl-sub"><?=bl_when($_v['effective_on'], 'M j, Y')?></span><?php endif; ?></span><span class="bl-tag"><?=['draft' => 'Draft', 'current' => 'Current', 'retired' => 'Earlier'][$_v['status']]?></span></a></li><?php endforeach; ?></ul>
		<?php if ($Document['source_url']): ?><p class="bl-sub"><a href="<?=bl_h($Document['source_url'])?>" rel="noopener nofollow">Official copy</a></p><?php endif; ?></section><?php endif; ?>
	<?php if ($Awaiting): ?><form class="bl-card" data-bl="corpora_next"><h2>Write in what passed</h2><input type="hidden" name="kingdom_id" value="<?=$Org['id']?>">
		<ul class="bl-plain"><?php foreach ($Awaiting as $_a): ?><li><?=bl_h($_a['title'])?></li><?php endforeach; ?></ul><label class="bl-field"><span>New version</span><input type="text" name="label" maxlength="80" placeholder="v5.4" required></label><?=$_msg?><button class="bl-btn bl-btn-go">Draft it</button><p class="bl-sub">Makes a renumbered draft for you to read before it becomes current.</p></form><?php endif; ?>
	<?php if ($Committee || $CanRun): ?><section class="bl-card"><h2>Corpora committee</h2>
		<?php if (!$Committee): ?><p class="bl-empty">No one is listed.</p><?php endif; ?>
		<ul class="bl-plain"><?php foreach ($Committee as $_m): ?><li class="bl-item-row"><span><a href="<?=UIR?>Player/profile/<?=$_m['mundane_id']?>"><?=bl_h($_m['persona'])?></a><?=$_m['is_chair'] ? ' <span class="bl-tag">Chair</span>' : ''?><br><small><?=bl_h($_m['park'])?></small></span><?php if ($CanRun): ?><button class="bl-icon" data-bl-do="committee" data-kingdom_id="<?=$Org['id']?>" data-mundane_id="<?=$_m['mundane_id']?>" data-remove="1" data-confirm="Take <?=bl_h($_m['persona'])?> off the committee?" aria-label="Remove <?=bl_h($_m['persona'])?>"><i class="fas fa-times"></i></button><?php endif; ?></li><?php endforeach; ?></ul>
		<?php if ($CanRun): ?><form data-bl="committee"><input type="hidden" name="kingdom_id" value="<?=$Org['id']?>"><div class="bl-field bl-player" data-bl-player="mundane_id"><span>Add a member</span><input type="text" autocomplete="off" role="combobox" aria-expanded="false" aria-label="Add a member" placeholder="Search by persona"><input type="hidden" name="mundane_id"><ul role="listbox" hidden></ul></div><label class="bl-tick"><input type="checkbox" name="chair" value="1"> Chair</label><?=$_msg?><button class="bl-btn">Add</button></form><?php endif; ?></section><?php endif; ?>
	<?php if ($CanRun): ?><form class="bl-card" data-bl="corpora_import"><h2>Add a version</h2><input type="hidden" name="kingdom_id" value="<?=$Org['id']?>">
		<label class="bl-field"><span>Name</span><input type="text" name="label" maxlength="80" placeholder="v5.3" required></label>
		<label class="bl-field"><span>In effect from <em>optional</em></span><input type="date" name="effective_on"></label>
		<label class="bl-field"><span>Link to the official copy <em>optional</em></span><input type="url" name="source_url" maxlength="300" placeholder="https://"></label>
		<label class="bl-field"><span>Text</span><textarea name="text" rows="8" required placeholder="Article I: Membership&#10;Section 1: Voting&#10;1. ..."></textarea></label>
		<p class="bl-sub">Paste the whole document. Articles, sections and numbered items are recognized. You check it before it becomes current.</p><?=$_msg?><button class="bl-btn">Read it in</button></form><?php endif; ?>
</aside>
</div>
</div>
