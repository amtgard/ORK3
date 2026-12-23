<?php
/**
 * The corpora with proposals marked in it as tracked changes. $Mode:
 * one = a single proposal, pending = all headed for a vote, passed = what passed, to write in.
 */
$_blIcon  = 'fa-highlighter';
$_blTitle = empty($Error) ? ['one' => $Tracked['proposal']['title'] ?? '', 'pending' => 'Headed for a vote', 'passed' => 'Write in what passed'][$Mode] : 'Corpora';
$_blBack  = empty($Error) ? ($Mode === 'one' ? [UIR . 'Ballot/proposal/' . (int) $Tracked['proposal']['proposal_id'], 'The proposal'] : [UIR . 'Ballot/proposals/' . $Org['id'], 'Corpora proposals']) : null;
include __DIR__ . '/_ballot_head.tpl';
if (!empty($Error)) { return; }
$_t      = $Tracked;
$_nodes  = $_t['nodes'];
$_titles = array_column($_t['proposals'], 'title', 'proposal_id');
$_on     = array_column(array_filter($_t['proposals'], function ($p) { return $p['on']; }), 'proposal_id');
$_msg    = '<p class="bl-msg" role="alert" hidden></p>';
$_url    = function ($ids) use ($Org) { sort($ids); return UIR . 'Ballot/integrate/' . $Org['id'] . '/' . ($ids ? implode('-', $ids) : '0'); };
// What to show when only the changes are wanted: each one, the headings above it, and a neighbour each side.
$_near = [];
foreach ($_nodes as $_i => $_n) {
	if (!isset($_n['change'])) { continue; }
	foreach ([-1, 0, 1] as $_o) { $_near[$_i + $_o] = true; }
	for ($_j = $_i, $_d = $_n['depth']; $_j >= 0 && $_d > 0; $_j--) { if ($_nodes[$_j]['depth'] < $_d && !in_array($_nodes[$_j]['kind'], ['para', 'table'], true)) { $_near[$_j] = true; $_d = $_nodes[$_j]['depth']; } }
}
$_seg = function ($class, $off, $on, $checked) { return '<fieldset class="bl-seg bl-seg-small"><legend class="bl-hide">' . $off . ' or ' . lcfirst($on) . '</legend>' . implode('', array_map(function ($v, $l) use ($class, $checked) { return '<label><input type="radio" name="' . $class . '" value="' . $v . '" data-bl-view="' . $class . '"' . ($v === $checked ? ' checked' : '') . '><span>' . $l . '</span></label>'; }, ['0', '1'], [$off, $on])) . '</fieldset>'; };
?>
<div class="bl-body<?=$Mode === 'one' ? '' : ' bl-two'?>">
<main>
	<?php if (!$_t['proposals']): ?><p class="bl-card bl-empty"><?=$Mode === 'pending' ? 'Nothing is headed for a vote.' : 'Everything that passed is in the corpora.'?></p><?php else: ?>
	<?php if ($Mode === 'one' && $_t['proposals'][0]['held'] !== ''): ?><div class="bl-note bl-note-bad"><?=bl_h($_t['proposals'][0]['held'])?></div><?php endif; ?>
	<?php $_k = count(array_filter($_nodes, function ($n) { return isset($n['change']); })); if ($_k): ?>
	<div class="bl-card bl-track-bar">
		<?=$_seg('is-brief', 'Whole document', 'Only changes', '1')?><?=$_seg('is-clean', 'Marked up', 'As it will read', '0')?>
		<div class="bl-head-row"><button type="button" class="bl-icon" data-bl-step="-1" aria-label="Previous change"><i class="fas fa-chevron-up" aria-hidden="true"></i></button><button type="button" class="bl-icon" data-bl-step="1" aria-label="Next change"><i class="fas fa-chevron-down" aria-hidden="true"></i></button><span class="bl-sub" id="bl-step" role="status"><?=$_k?> marked</span></div>
	</div><?php endif; ?>
	<article class="bl-card bl-doc is-brief" id="bl-tracked">
		<?php $_by = null; foreach ($_nodes as $_i => $_n):
			$_c     = $_n['change'] ?? '';
			$_loose = in_array($_n['kind'], ['para', 'table'], true);
			$_moved = !$_loose && $_n['cite'] !== '' && $_n['was'] !== '' && $_n['was'] !== $_n['cite'];
			$_from  = isset($_n['by'], $_titles[$_n['by']]) ? $_titles[$_n['by']] : '';
		?>
		<div class="bl-node bl-node-<?=$_n['kind']?><?=isset($_near[$_i]) ? ' is-near' : ''?><?=$_c !== '' ? ' is-change is-' . $_c : ''?>"<?=$_c !== '' ? ' data-change' : ''?> style="--d:<?=max(0, (int) $_n['depth'] - 2)?>"><span class="bl-cite"><?php if ($_loose): ?><?php elseif ($_c === 'struck'): ?><del><?=bl_h($_n['was'])?></del><?php elseif ($_moved): ?><del><?=bl_h($_n['was'])?></del> <ins><?=bl_h($_n['cite'])?></ins><?php else: ?><?=$_c === 'added' ? '<ins>' . bl_h($_n['cite']) . '</ins>' : bl_h($_n['cite'])?><?php endif; ?></span><div><?php
			if ($_c === 'struck') { echo '<del>' . bl_text($_n['text']) . '</del>'; }
			elseif ($_c === 'added') { echo '<ins>' . bl_text($_n['text']) . '</ins>'; }
			elseif (isset($_n['before'])) { echo '<div class="bl-marked">' . bl_diff($_n['diff'], $_n['table']) . '</div><div class="bl-final">' . bl_text($_n['text']) . '</div>'; }
			else { echo bl_text($_n['text']); }
			if ($_c === 'reference') { echo '<small class="bl-from">Reference follows the new numbering</small>'; }
			elseif ($Mode !== 'one' && $_from !== '' && $_n['by'] !== $_by) { echo '<small class="bl-from">' . bl_h($_from) . '</small>'; }
			$_by = $_n['by'] ?? null;
		?></div></div>
		<?php endforeach; ?>
		<?php if (!$_k): ?><p class="bl-empty">Nothing is marked.</p><?php endif; ?>
	</article><?php endif; ?>
</main>
<?php if ($Mode !== 'one'): ?><aside>
	<?php if ($_t['notes']): ?><section class="bl-card"><h2>Check these</h2><?=bl_checks(array_map(function ($n) { return ['level' => 'warn', 'text' => $n]; }, $_t['notes']))?><?php if ($Mode === 'passed'): ?><p class="bl-sub">Write in as a draft if one needs correcting. The editor can change it before publishing.</p><?php endif; ?></section><?php endif; ?>
	<?php if ($_t['proposals']): ?><section class="bl-card"><h2>Proposals</h2><ul class="bl-list"><?php foreach ($_t['proposals'] as $_p): $_pid = (int) $_p['proposal_id']; ?>
		<li class="bl-pick"><a href="<?=UIR?>Ballot/proposal/<?=$_pid?>"><?=bl_h($_p['title'])?></a>
			<?php if ($_p['held'] !== ''): ?><p class="bl-sub"><i class="fas fa-exclamation-triangle" aria-hidden="true"></i> <?=$Mode === 'pending' ? 'Clash: ' : 'Held back: '?><?=bl_h($_p['held'])?></p>
				<?php if ($Mode === 'passed' && $CanIntegrate): ?><details><summary>Settle it by hand</summary><form data-bl="settle" data-confirm="Take this off the list? Your note is public."><input type="hidden" name="kingdom_id" value="<?=$Org['id']?>"><input type="hidden" name="proposal_id" value="<?=$_pid?>"><label class="bl-field"><span>How was it handled?</span><input type="text" name="note" maxlength="300" required placeholder="A later vote replaced it"></label><?=$_msg?><button class="bl-btn bl-btn-small">Settle</button></form></details><?php endif; ?>
			<?php elseif ($Mode === 'passed' && $CanIntegrate && count($_t['proposals']) > 1): ?><a class="bl-btn bl-btn-small" href="<?=$_url($_p['on'] ? array_diff($_on, [$_pid]) : array_merge($_on, [$_pid]))?>"><?=$_p['on'] ? 'Leave out' : 'Put in'?></a><?php endif; ?></li>
	<?php endforeach; ?></ul></section><?php endif; ?>
	<?php if ($Mode === 'passed' && $CanIntegrate && $_on): ?><form class="bl-card" data-bl="integrate"><h2>Write in <?=count($_on) === 1 ? 'one change' : count($_on) . ' proposals'?></h2>
		<input type="hidden" name="kingdom_id" value="<?=$Org['id']?>"><input type="hidden" name="revision" value="<?=bl_h($_t['document']['revision'])?>"><?php foreach ($_on as $_o): ?><input type="hidden" name="proposal_ids[]" value="<?=(int) $_o?>"><?php endforeach; ?>
		<p class="bl-sub">Builds on <?=bl_h($_t['document']['label'])?>, which stays readable. <?=count($_t['moved']) ? count($_t['moved']) . (count($_t['moved']) === 1 ? ' provision is' : ' provisions are') . ' renumbered' . ($_t['references'] ? ' and ' . $_t['references'] . ($_t['references'] === 1 ? ' reference follows' : ' references follow') : '') . '.' : 'Nothing is renumbered.'?></p>
		<label class="bl-field"><span>New version</span><input type="text" name="label" maxlength="80" required value="<?=bl_h(bl_next_label($_t['document']['label']))?>"></label><?=$_msg?>
		<div class="bl-head-row"><button class="bl-btn bl-btn-go" name="publish" value="1" data-confirm="Write this in and publish it as the current corpora? It takes effect now, and the change is recorded under your name.">Write in and publish</button>
		<?php if ($CanRun): ?><button class="bl-btn">Write in as a draft</button><?php endif; ?></div></form><?php endif; ?>
</aside><?php endif; ?>
</div>
</div>
<?=bl_scripts(['corpora-outline', 'corpora-field', 'corpora-read'])?>
