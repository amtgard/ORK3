<?php
/** Ballot/proposal — read one proposal, write it, or review it for the committee. */
$_blIcon  = 'fa-scroll';
$_blTitle = empty($Error) ? ($Proposal['title'] !== '' ? $Proposal['title'] : 'New proposal') : '';
$_blBack  = empty($Error) ? [UIR . 'Ballot/proposals/' . $Org['id'], 'Corpora proposals'] : null;
include __DIR__ . '/_ballot_head.tpl';
if (!empty($Error)) { return; }
$_p    = $Proposal;
$_id   = (int) $_p['proposal_id'];
$_may  = $_p['may'];
$_msg  = '<p class="bl-msg" role="alert" hidden></p>';
$_last = null;
foreach ($_p['reviews'] as $_r) { if ($_r['verdict'] === 'returned') { $_last = $_r; } }
?>
<div class="bl-body">
<div class="bl-card bl-head-row"><?=bl_status($_p['status'])?><span class="bl-sub">By <?=bl_h($_p['author'])?><?=$_p['document'] ? ', against ' . bl_h($_p['document']['label']) : ''?></span><?php if ($_p['changes'] && $_p['document']): ?><a class="bl-btn bl-btn-small" href="<?=UIR?>Ballot/tracked/<?=$_id?>">Show in the document</a><?php endif; ?></div>
<?php if ($_p['status'] === 'returned' && $_last): ?><div class="bl-note"><strong><?=bl_h($_last['persona'])?> asked for changes:</strong> <?=nl2br(bl_h($_last['comment']))?></div><?php endif; ?>

<?php if ($_may['edit']): ?>
<form id="bl-proposal" data-id="<?=$_id?>" data-kingdom="<?=$Org['id']?>" autocomplete="off">
	<?php if ($_p['status'] === 'submitted'): ?><div class="bl-note">Committee edits keep the author's intent. Saving a change clears the votes cast so far.</div><?php endif; ?>
	<section class="bl-card">
		<label class="bl-field"><span>Title</span><input type="text" name="title" maxlength="200" value="<?=bl_h($_p['title'])?>" placeholder="What will be true if it passes"></label>
		<label class="bl-field"><span>Summary <em>optional, for longer changes</em></span><textarea name="summary" rows="2" maxlength="4000"><?=bl_h($_p['summary'])?></textarea></label>
	</section>
	<section class="bl-card">
		<h2>What changes</h2>
		<div id="bl-changes"></div>
		<?php if (!$_p['document']): ?><div class="bl-head-row" id="bl-add"><button type="button" class="bl-btn" data-op="amend">Change wording</button><button type="button" class="bl-btn" data-op="insert_after">Add something new</button><button type="button" class="bl-btn" data-op="strike">Strike wording</button></div><?php endif; ?>
		<div class="bl-find"<?=$_p['document'] ? '' : ' hidden'?>>
			<label class="bl-field"><span>Find a provision</span><input type="search" id="bl-find" placeholder="Words, or a citation such as II.2.6"></label>
			<ul id="bl-found" class="bl-found" hidden></ul>
		</div>
	</section>
	<section class="bl-card">
		<label class="bl-field"><span>Why is this needed?</span><textarea name="rationale" rows="4" maxlength="6000" placeholder="Who is inconvenienced or at risk today, what this fixes, and what it leaves alone"><?=bl_h($_p['rationale'])?></textarea></label>
		<fieldset class="bl-field"><legend>Impact</legend><div class="bl-choices bl-choices-row"><?php foreach (['low' => 'Low: wording, or writing down what already happens', 'medium' => 'Medium: a duty moves, a number changes, a deadline binds someone', 'high' => 'High: structure of the kingdom, or outside obligations'] as $_k => $_l): ?>
			<label class="bl-choice"><input type="radio" name="impact" value="<?=$_k?>"<?=$_p['impact'] === $_k ? ' checked' : ''?>><span><?=$_l?></span></label><?php endforeach; ?></div></fieldset>
		<label class="bl-field"><span>More on the impact <em>optional</em></span><input type="text" name="impact_note" maxlength="300" value="<?=bl_h($_p['impact_note'])?>"></label>
		<label class="bl-field"><span>Note <em>optional: its weakest point, or what you would split off</em></span><textarea name="note" rows="2" maxlength="4000"><?=bl_h($_p['note'])?></textarea></label>
	</section>
	<section class="bl-card"><h2>Checks</h2><div id="bl-checks"></div></section>
	<div class="bl-castbar"><span id="bl-saved" class="bl-sub" role="status">Saved</span><div class="bl-head-row">
		<button type="button" class="bl-btn" id="bl-save">Save</button>
		<?php if ($_may['submit']): ?><button type="button" class="bl-btn bl-btn-go" id="bl-submit">Submit to the committee</button><?php endif; ?></div></div>
	<?=$_msg?>
</form>
<script>window.BlProposal = <?=json_encode(['nodes' => array_map(function ($n) { return [$n['cite'], $n['text'], $n['depth'], $n['kind']]; }, $_p['document']['nodes'] ?? []), 'quoted' => !$_p['document'], 'changes' => $_p['changes'], 'revision' => $_p['revision'], 'described' => $_p['described'], 'checks' => $_p['checks']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)?>;</script>
<?=bl_scripts(['corpora-outline', 'corpora-field', 'ballot-proposal'])?>
<?php else: ?>
<article class="bl-card"><?=bl_proposal_body($_p)?><?php if ($_p['status'] === 'submitted' && $_p['checks']): ?><h3>Checks</h3><?=bl_checks($_p['checks'])?><?php endif; ?></article>
<?php endif; ?>

<?php if ($_p['reviews'] || $_may['return']): ?>
<section class="bl-card"><h2>Committee</h2>
	<?php if ($_p['status'] === 'submitted' && $_p['tally']['size']): ?><p><?=$_p['tally']['forward']?> of <?=$_p['tally']['needed']?> votes needed to forward it<?=$_p['tally']['against'] ? ', ' . $_p['tally']['against'] . ' against' : ''?>.</p>
	<?php elseif ($_p['status'] === 'submitted'): ?><p>This kingdom has not listed its committee, so an officer can forward it.</p><?php endif; ?>
	<?php foreach ($_p['reviews'] as $_r): ?><div class="bl-review<?=$_r['live'] ? '' : ' is-off'?>"><strong><?=bl_h($_r['persona'])?></strong> <span class="bl-tag"><?=['forward' => 'Forward it', 'against' => 'Against', 'comment' => 'Comment', 'returned' => 'Asked for changes', 'finalized' => 'Forwarded to the Althing'][$_r['verdict']]?></span> <small><?=bl_when($_r['created_at'], 'M j, Y')?><?=$_r['live'] ? '' : ', before later edits'?></small><?=$_r['comment'] ? '<p>' . nl2br(bl_h($_r['comment'])) . '</p>' : ''?></div><?php endforeach; ?>
	<?php if ($_may['review']): ?><form data-bl="proposal_review"><input type="hidden" name="proposal_id" value="<?=$_id?>"><input type="hidden" name="revision" value="<?=$_p['revision']?>"><label class="bl-field"><span>Comment</span><textarea name="comment" rows="3" maxlength="4000"></textarea></label><?=$_msg?>
		<div class="bl-head-row"><?php if ($_may['vote']): ?><button class="bl-btn" name="verdict" value="forward">Vote to forward</button><button class="bl-btn" name="verdict" value="against">Vote against</button><?php endif; ?>
		<button class="bl-btn" name="verdict" value="comment">Comment only</button><button class="bl-btn" name="verdict" value="returned">Ask for changes</button>
		<?php if ($_may['finalize']): ?><button class="bl-btn bl-btn-go" name="verdict" value="finalized">Forward to the Althing</button><?php endif; ?></div></form>
	<?php elseif ($_may['return']): ?><?php if ($_p['checks']): ?><?=bl_checks(array_filter($_p['checks'], function ($c) { return $c['level'] === 'block'; }))?><?php endif; ?>
	<details><summary>Send it back to its author</summary><form data-bl="proposal_review"><input type="hidden" name="proposal_id" value="<?=$_id?>"><input type="hidden" name="revision" value="<?=$_p['revision']?>"><input type="hidden" name="verdict" value="returned"><label class="bl-field"><span>What needs changing</span><textarea name="comment" rows="3" maxlength="4000" required></textarea></label><?=$_msg?><button class="bl-btn">Send it back</button></form></details><?php endif; ?>
</section>
<?php endif; ?>

<section class="bl-card bl-quiet bl-head-row">
	<button class="bl-btn" type="button" data-bl-copy="#bl-md">Copy as Markdown</button>
	<?php if ($_may['withdraw']): ?><button class="bl-btn bl-btn-quiet" data-bl-do="proposal_withdraw" data-proposal_id="<?=$_id?>" data-kingdom_id="<?=$Org['id']?>" data-confirm="<?=$_p['status'] === 'draft' ? 'Delete this draft?' : 'Withdraw this proposal?'?>"><?=$_p['status'] === 'draft' ? 'Delete draft' : 'Withdraw'?></button><?php endif; ?>
	<textarea id="bl-md" hidden><?=bl_h($Markdown)?></textarea>
</section>
</div>
</div>
