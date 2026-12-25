<?php
/**
 * Votes, declarations and ballots to run that wait on the viewer. Inputs: $_blcRows (rows from
 * Ballot::forPlayer), $_blcWrap (host card class), $_blcHead ('pna' for the
 * profile's title style, anything else for the org sidebars' h4).
 */
?>
<div class="<?= htmlspecialchars($_blcWrap) ?>">
	<?php if ($_blcHead === 'pna'): ?><div class="pna-card-title"><i class="fas fa-vote-yea"></i> Your Vote</div>
	<?php else: ?><h4 class="kn-bare-heading"><i class="fas fa-vote-yea"></i> Your Vote</h4><?php endif; ?>
	<?php foreach ($_blcRows as $_b): $_do = $_b['todo']; ?>
	<div style="padding:6px 0;font-size:13px;line-height:1.4">
		<div style="font-weight:600;color:var(--ork-text)"><?= htmlspecialchars($_b['title']) ?></div>
		<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;min-height:44px;color:var(--ork-text-secondary);font-size:12px">
			<span><?= htmlspecialchars($_b['scope_name']) ?> &middot; <?= $_do === 'run' ? ($_b['status'] === 'closed' ? 'ready to certify' : 'candidates to confirm') : ($_do === 'vote' ? 'closes ' : 'declare by ') . date('M j', strtotime($_b[$_do === 'vote' ? 'vote_close_at' : 'declare_close_at'])) ?></span>
			<a href="<?= UIR ?>Ballot/<?= $_do === 'run' ? 'manage' : 'show' ?>/<?= (int) $_b['ballot_id'] ?>" style="display:inline-flex;align-items:center;min-height:44px;padding:0 6px;font-weight:600;white-space:nowrap;color:var(--ork-link)"><?= ['vote' => 'Vote', 'run' => 'Open', 'declare' => 'Declare'][$_do] ?></a>
		</div>
	</div>
	<?php endforeach; ?>
</div>
