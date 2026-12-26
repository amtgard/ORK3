<?php
/** Ballot/corpora — read a version of the corpora; officers add versions and keep the committee. */
$_blIcon    = 'fa-book';
$_blTitle   = 'Corpora' . (!empty($Document) ? ' ' . $Document['label'] : '');
$_blBack    = empty($Error) ? [UIR . 'Ballot/proposals/' . $Org['id'], 'Corpora proposals'] : null;
$_blActions = !empty($Document['nodes']) ? '<a class="rp-btn-ghost" rel="nofollow" href="' . UIR . 'Ballot/pdf/' . $Org['id'] . '/' . (int) $Document['document_id'] . '"><i class="fas fa-file-pdf" aria-hidden="true"></i> Download PDF</a>' : '';
$_blActions .= !empty($CanPropose) && !empty($Document) ? '<button class="rp-btn-ghost" data-bl-do="propose" data-kingdom_id="' . $Org['id'] . '"><i class="fas fa-pen"></i> Propose a change</button>' : '';
include __DIR__ . '/_ballot_head.tpl';
if (!empty($Error)) { return; }
$_msg = '<p class="bl-msg" role="alert" hidden></p>';
?>
<div class="bl-body bl-two">
<main>
	<?php if (!$Document): ?><p class="bl-card bl-empty">No corpora is on file here.<?=$CanRun ? ' Adding it is optional: Althings can vote on corpora changes without it.' : ''?></p><?php else: ?>
	<?php $_doc = (int) $Document['document_id']; $_draft = $Document['status'] === 'draft'; ?>
	<?php if ($Document['status'] !== 'current'): ?><div class="bl-note"><?=$_draft ? 'A draft only officers can see. Check what differs, then make it current.' : 'This is an earlier version.'?><?php if (!empty($Overtaken)): ?> <strong>This draft was not made from <?=bl_h($Overtaken['label'])?>, the current version.</strong> Publishing this draft would undo what <?=bl_h($Overtaken['label'])?> changed, unless you have copied it in.<?php endif; ?><?php if ($CanRun && $Dropped): ?> <strong>It does not have: <?=bl_h(implode(', ', $Dropped))?>.</strong> If you make it current, what passed goes back on the list to be written in.<?php endif; ?>
		<?php if ($CanRun): ?><div class="bl-head-row"><?php if ($_draft): ?><a class="bl-btn" href="<?=UIR?>Ballot/outline/<?=$_doc?>">Edit it</a><?php endif; ?><button class="bl-btn bl-btn-go" data-bl-do="corpora_current" data-document_id="<?=$_doc?>"<?=!empty($Overtaken) || $Dropped ? ' data-replace="1"' : ''?> data-confirm="<?=(!empty($Overtaken) ? 'Replace ' . bl_h($Overtaken['label']) . ' with this older draft? Changes made in ' . bl_h($Overtaken['label']) . ' that are not in this draft are lost from the current corpora.' : 'Make ' . bl_h($Document['label']) . ' the current corpora? Proposals still being written will be checked against it.') . ($Dropped ? ' This takes out ' . (count($Dropped) === 1 ? 'a change' : count($Dropped) . ' changes') . ' that passed: ' . bl_h(implode(', ', $Dropped)) . '.' : '')?>"><?=!empty($Overtaken) ? 'Make current anyway' : 'Make current'?></button>
		<?php if ($_draft): ?><button class="bl-btn bl-btn-quiet" data-bl-do="corpora_delete" data-document_id="<?=$_doc?>" data-kingdom_id="<?=$Org['id']?>" data-confirm="Delete this draft version?">Delete draft</button><?php endif; ?></div><?=$_msg?><?php endif; ?></div><?php endif; ?>
	<?php $_look = array_values(array_filter($Problems, function ($p) { return $p['level'] !== 'info'; })); if ($_look): ?>
	<section class="bl-card"><h2>Look at these first</h2><?=bl_checks(array_map(function ($p) { return ['level' => $p['level'] === 'moved' ? 'warn' : $p['level'], 'text' => $p['cite'] . ': ' . $p['text']]; }, array_slice($_look, 0, 30)))?></section><?php endif; ?>
	<?php if ($Against): $_c = $Against['changes']; ?>
	<section class="bl-card"><details<?=$_draft ? ' open' : ''?>><summary>From <?=bl_h($Against['old'])?> to <?=bl_h($Against['new'])?>: <?=count($_c) ?: 'no'?> <?=count($_c) === 1 ? 'change' : 'changes'?><?=$Against['renumbered'] ? ', ' . $Against['renumbered'] . ' renumbered' : ''?></summary>
		<?php foreach (array_slice($_c, 0, 200) as $_x): ?><div class="bl-change"><div class="bl-change-head"><strong><?=bl_h($_x['cite'])?></strong> <span class="bl-tag"><?=['added' => 'Added', 'removed' => 'Removed', 'changed' => 'Reworded'][$_x['type']]?></span><?=($_x['was'] ?? $_x['cite']) !== $_x['cite'] ? ' <small>was ' . bl_h($_x['was']) . '</small>' : ''?></div><?=bl_versions_diff($_x)?></div><?php endforeach; ?>
		<?php if (count($_c) > 200): ?><p class="bl-sub"><?=count($_c) - 200?> more are not listed.</p><?php endif; ?></details></section><?php endif; ?>
	<article class="bl-card bl-doc">
		<label class="bl-field"><span>Find</span><input type="search" data-bl-filter="#bl-doc-text" placeholder="Words, or a citation"></label>
		<div id="bl-doc-text">
		<?php $_cites = array_flip(array_column($Document['nodes'], 'cite')); foreach ($Document['nodes'] as $_n): $_loose = in_array($_n['kind'], ['para', 'table'], true); ?>
		<div class="bl-node bl-node-<?=$_n['kind']?>" id="<?=bl_anchor($_n['cite'])?>" style="--d:<?=max(0, (int) $_n['depth'] - 2)?>"><span class="bl-cite"><?=$_loose ? '' : bl_h($_n['cite'])?></span><div><?=bl_text($_n['text'], $_cites)?><?php if ($CanFix && $_n['text'] !== ''): ?> <button type="button" class="bl-fix" data-fix="<?=bl_h($_n['cite'])?>" aria-label="Fix a typo in <?=bl_h($_n['cite'])?>"><i class="fas fa-pen" aria-hidden="true"></i></button><?php endif; ?></div></div>
		<?php endforeach; ?>
		</div>
	</article>
	<?php if ($CanFix): ?><script type="application/json" id="bl-fixable" data-document="<?=$_doc?>"><?=json_encode(array_column($Document['nodes'], 'text', 'cite'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)?></script><?php endif; ?>
	<?php endif; ?>
	<?php if ($Log): ?><section class="bl-card" id="bl-log"><h2>Record of changes</h2><?php $_entry = function ($_l) use ($CanFix, $Org) { ?>
		<li<?=$_l['undone'] ? ' class="is-off"' : ''?>><div class="bl-item-row"><span><?php if ($_l['kind'] === 'fix'): ?><strong><?=bl_h($_l['cite'])?></strong> corrected without a vote<?=$_l['note'] ? ': ' . bl_h($_l['note']) : ''?><?php elseif ($_l['kind'] === 'version'): ?><strong><?=bl_h($_l['note'])?></strong><?php else: ?><a href="<?=UIR?>Ballot/proposal/<?=(int) $_l['proposal_id']?>"><?=bl_h($_l['note'])?></a> <span class="bl-tag"><?=$_l['kind'] === 'voted' ? 'Passed by vote, now in ' . bl_h($_l['label']) : 'Settled without a change'?></span><?php endif; ?>
			<br><small><?=bl_when($_l['created_at'], 'M j, Y')?>, <?=bl_h($_l['by'])?><?=$_l['kind'] === 'fix' ? ', in ' . bl_h($_l['label']) : ''?><?=$_l['kind'] === 'fix' && $_l['undone'] ? ', undone' : ''?></small></span>
			<?php if ($_l['kind'] === 'fix' && $_l['undoable'] && $CanFix): ?><button class="bl-btn bl-btn-small" data-bl-do="corpora_unfix" data-change_id="<?=(int) $_l['change_id']?>" data-confirm="Put the earlier wording back?">Undo</button><?php endif; ?></div>
			<?php if ($_l['kind'] === 'fix'): ?><div class="bl-provision"><?=bl_diff($_l['diff'], $_l['table'])?></div><?php endif; ?></li><?php }; ?>
		<ul class="bl-log"><?php foreach (array_slice($Log, 0, 8) as $_l) { $_entry($_l); } ?></ul>
		<?php if (count($Log) > 8): ?><details><summary>Earlier</summary><ul class="bl-log"><?php foreach (array_slice($Log, 8) as $_l) { $_entry($_l); } ?></ul></details><?php endif; ?></section><?php endif; ?>
</main>
<aside>
	<?php if ($Document): ?><section class="bl-card"><h2>Versions</h2><ul class="bl-list"><?php foreach ($Documents as $_v): ?><li><a class="bl-row" href="<?=UIR?>Ballot/corpora/<?=$Org['id']?>/<?=(int) $_v['document_id']?>"><span class="bl-row-main"><strong><?=bl_h($_v['label'])?></strong><?php if ($_v['effective_on']): ?><span class="bl-sub"><?=bl_when($_v['effective_on'], 'M j, Y')?></span><?php endif; ?></span><span class="bl-tag"><?=['draft' => 'Draft', 'current' => 'Current', 'retired' => 'Earlier'][$_v['status']]?></span></a></li><?php endforeach; ?></ul>
		<?php if ($Document['source_url']): ?><p class="bl-sub"><a href="<?=bl_h($Document['source_url'])?>" rel="noopener nofollow">Official copy</a></p><?php endif; ?></section><?php endif; ?>
	<?php if ($Awaiting): ?><section class="bl-card"><h2>Passed, not written in yet</h2>
		<ul class="bl-plain"><?php foreach ($Awaiting as $_a): ?><li><a href="<?=UIR?>Ballot/proposal/<?=(int) $_a['proposal_id']?>"><?=bl_h($_a['title'])?></a></li><?php endforeach; ?></ul><a class="bl-btn<?=$CanFix || $CanRun ? ' bl-btn-go' : ''?>" href="<?=UIR?>Ballot/integrate/<?=$Org['id']?>"><?=$CanFix || $CanRun ? 'Review and write in' : 'See the changes'?></a></section><?php endif; ?>
	<?php if ($Committee || $CanRun): ?><section class="bl-card"><h2>Corpora committee</h2>
		<?php if (!$Committee): ?><p class="bl-empty">No one is listed.</p><?php endif; ?>
		<ul class="bl-plain"><?php foreach ($Committee as $_m): ?><li class="bl-item-row"><span><a href="<?=UIR?>Player/profile/<?=$_m['mundane_id']?>"><?=bl_h($_m['persona'])?></a><?=$_m['is_chair'] ? ' <span class="bl-tag">Chair</span>' : ''?><?=$_m['sits'] ? '' : ' <span class="bl-tag">Moved away or suspended: cannot act</span>'?><br><small><?=bl_h($_m['park'])?></small></span><?php if ($CanRun): ?><button class="bl-icon" data-bl-do="committee" data-kingdom_id="<?=$Org['id']?>" data-mundane_id="<?=$_m['mundane_id']?>" data-remove="1" data-confirm="Take <?=bl_h($_m['persona'])?> off the committee?" aria-label="Remove <?=bl_h($_m['persona'])?>"><i class="fas fa-times"></i></button><?php endif; ?></li><?php endforeach; ?></ul>
		<?php if ($CanRun): ?><form data-bl="committee"><input type="hidden" name="kingdom_id" value="<?=$Org['id']?>"><div class="bl-field bl-player" data-bl-player="mundane_id"><span>Add a member</span><input type="text" autocomplete="off" role="combobox" aria-expanded="false" aria-label="Add a member" placeholder="Search by persona"><input type="hidden" name="mundane_id"><ul role="listbox" hidden></ul></div><label class="bl-tick"><input type="checkbox" name="chair" value="1"> Chair</label><?=$_msg?><button class="bl-btn">Add</button></form><?php endif; ?></section><?php endif; ?>
	<?php if ($CanRun): ?><form class="bl-card" data-bl="corpora_start"><h2>Write a new version</h2><input type="hidden" name="kingdom_id" value="<?=$Org['id']?>">
		<label class="bl-field"><span>Name</span><input type="text" name="label" maxlength="80" placeholder="<?=$Document ? bl_h(bl_next_label($Document['label'])) : 'v1.0'?>" required></label>
		<label class="bl-field"><span>Start from</span><select name="from"><?php if ($Document): ?><option value="<?=(int) $Document['document_id']?>">A copy of <?=bl_h($Document['label'])?></option><?php endif; ?><option value="0">A blank page</option></select></label><?=$_msg?><button class="bl-btn bl-btn-go">Open the editor</button></form>
	<form class="bl-card" data-bl="corpora_import"><details<?=$Document ? '' : ' open'?>><summary>Bring in a Word file or PDF</summary><input type="hidden" name="kingdom_id" value="<?=$Org['id']?>"><input type="hidden" name="blocks">
		<label class="bl-field"><span>Corpora file</span><input type="file" accept=".docx,.pdf" data-bl-corpora data-pdfjs="<?=HTTP_TEMPLATE?>default/script/js/pdfjs/"></label>
		<p class="bl-sub">The ORK sorts it into articles, sections and numbered items, and shows you what it found before anything is saved.</p>
		<div id="bl-found" aria-live="polite" hidden></div>
		<details><summary>Paste the text instead</summary><label class="bl-field"><span>Text</span><textarea name="text" rows="8" data-bl-outline placeholder="Article I: Membership&#10;Section 1: Voting&#10;1. ..."></textarea></label></details>
		<label class="bl-field"><span>Name</span><input type="text" name="label" maxlength="80" placeholder="v5.3" required></label>
		<label class="bl-field"><span>In effect from <em>optional</em></span><input type="date" name="effective_on"></label>
		<label class="bl-field"><span>Link to the official copy <em>optional</em></span><input type="url" name="source_url" maxlength="300" placeholder="https://"></label><?=$_msg?><button class="bl-btn bl-btn-go">Save as a draft</button></details></form><?php endif; ?>
</aside>
</div>
</div>
<?=bl_scripts(array_merge(['corpora-outline', 'corpora-field'], !empty($CanRun) ? ['corpora-file'] : [], ['corpora-read']))?>
