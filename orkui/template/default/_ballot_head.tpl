<?php
/**
 * Shared top of every Ballot page: styles, script, header and helpers.
 * Set before including: $_blIcon, $_blTitle, $_blBack [url, label] | null, $_blActions (html).
 */
if (!function_exists('bl_h')) {
	function bl_h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
	/** 'Sat, Jan 9, 2027, 7:00 PM' */
	function bl_when($at, $fmt = 'D, M j, Y, g:i A') { return $at ? date($fmt, strtotime($at)) : ''; }
	function bl_field_time($at) { return $at ? date('Y-m-d\TH:i', strtotime($at)) : ''; }
	function bl_cite($c) { return (string) $c === '' ? '' : ' <span class="bl-cite">' . bl_h($c) . '</span>'; }
	function bl_status($s) {
		$label = ['draft' => 'Draft', 'posted' => 'Posted', 'open' => 'Voting open', 'closed' => 'Counting', 'certified' => 'Certified', 'cancelled' => 'Cancelled',
			'submitted' => 'With the committee', 'returned' => 'Changes requested', 'finalized' => 'Ready for an Althing', 'scheduled' => 'On an agenda', 'passed' => 'Passed', 'failed' => 'Did not pass', 'withdrawn' => 'Withdrawn'][$s] ?? $s;
		return '<span class="bl-pill bl-pill-' . bl_h($s) . '">' . bl_h($label) . '</span>';
	}
	/** Notes from a check, worst first. */
	function bl_checks($list) {
		if (!$list) { return ''; }
		$icon = ['block' => 'fa-times-circle', 'warn' => 'fa-exclamation-triangle', 'info' => 'fa-info-circle'];
		$rank = ['block' => 0, 'warn' => 1, 'info' => 2];
		usort($list, function ($a, $b) use ($rank) { return $rank[$a['level']] <=> $rank[$b['level']]; });
		$out = '<ul class="bl-checks">';
		foreach ($list as $c) {
			$out .= '<li class="bl-check-' . $c['level'] . '"><i class="fas ' . $icon[$c['level']] . '" aria-hidden="true"></i><span>' . bl_h($c['text']) . bl_cite($c['cite'] ?? '') . '</span></li>';
		}
		return $out . '</ul>';
	}
	function bl_diff($runs) {
		$out = '';
		foreach ($runs as $r) {
			$s    = bl_h($r['s']);
			$out .= $r['t'] === '-' ? '<del>' . $s . '</del>' : ($r['t'] === '+' ? '<ins>' . $s . '</ins>' : $s);
		}
		return $out;
	}
	/** The changes of a proposal, as voters read them. script/ballot-proposal.js draws the same markup live. */
	function bl_changes($described) {
		$out = '';
		foreach ($described as $d) {
			$out .= '<div class="bl-change"><div class="bl-change-head"><strong>' . bl_h($d['instruction']) . '</strong></div>';
			if ($d['op'] === 'amend') {
				$out .= '<p class="bl-provision">' . bl_diff($d['diff']) . '</p>';
			} elseif ($d['op'] === 'strike') {
				$out .= '<p class="bl-provision"><del>' . bl_h($d['current']) . '</del></p>';
				foreach ($d['children'] as $c) {
					$out .= '<p class="bl-provision" style="margin-left:' . (18 * (int) $c['depth']) . 'px"><del>' . bl_h(($c['marker'] !== '' ? $c['marker'] . '. ' : '') . $c['text']) . '</del></p>';
				}
			} else {
				$out .= '<p class="bl-provision"><ins>' . bl_h($d['text']) . '</ins></p>';
			}
			$out .= '</div>';
		}
		return $out;
	}
	function bl_proposal_body($p) {
		$out = trim((string) $p['summary']) !== '' ? '<p>' . nl2br(bl_h($p['summary'])) . '</p>' : '';
		$out .= bl_changes($p['described']);
		$out .= '<dl class="bl-facts bl-facts-wide"><dt>Why</dt><dd>' . nl2br(bl_h($p['rationale'])) . '</dd><dt>Impact</dt><dd>' . bl_h(ucfirst((string) $p['impact'])) . (trim((string) $p['impact_note']) !== '' ? '. ' . bl_h($p['impact_note']) : '') . '</dd>';
		if (trim((string) $p['note']) !== '') { $out .= '<dt>Note</dt><dd>' . nl2br(bl_h($p['note'])) . '</dd>'; }
		return $out . '</dl>';
	}
	/** Counts for one item, most first. */
	function bl_result($item, $r) {
		$choices = Ballot::choices($item);
		$counts  = $r['counts'];
		$abstain = $counts['abstain'] ?? 0;
		unset($counts['abstain']);
		if ($item['format'] !== 'yesno') { arsort($counts); }
		$said = ['elected' => $r['label'] . ($item['item_type'] === 'poll' ? ' chosen' : ' elected'), 'passed' => $item['item_type'] === 'office' ? 'Confirmed' : 'Passed', 'failed' => $item['item_type'] === 'office' ? 'Not confirmed' : 'Did not pass',
			'tied' => 'Tied', 'runoff' => 'No majority', 'no_votes' => 'No votes cast'][$r['outcome']];
		$out  = '<div class="bl-result"><p class="bl-outcome bl-outcome-' . bl_h($r['outcome']) . '">' . bl_h($said) . '</p><table class="bl-count"><tbody>';
		foreach ($counts as $key => $n) {
			$pct  = $r['decided'] ? round(100 * $n / $r['decided']) : 0;
			$won  = (string) $key === (string) $r['winner'];
			$out .= '<tr' . ($won ? ' class="is-won"' : '') . '><th scope="row">' . bl_h($choices[$key] ?? $key) . '</th><td class="bl-bar"><span style="width:' . $pct . '%"></span></td><td class="bl-num">' . (int) $n . '</td><td class="bl-num">' . $pct . '%</td></tr>';
		}
		$need = $r['needed'] ? $r['needed'] . ' of ' . $r['decided'] . ' votes needed' . ($item['threshold'] === 'two_thirds' ? ' (two thirds)' : ' (majority)') : 'Most votes wins';
		$out .= '</tbody></table><p class="bl-sub">' . $need . ($abstain ? ' &middot; ' . (int) $abstain . ' abstained' : '') . '</p>';
		if ($item['tiebreak_by']) {
			$out .= '<p class="bl-sub">Tie broken by ' . bl_h($item['tiebreaker']) . ($item['tiebreak_note'] ? ': ' . bl_h($item['tiebreak_note']) : '') . '</p>';
		}
		return $out . '</div>';
	}
}
?>
<link rel="stylesheet" href="<?=HTTP_TEMPLATE?>default/style/reports.css?v=<?=filemtime(__DIR__.'/style/reports.css')?>">
<link rel="stylesheet" href="<?=HTTP_TEMPLATE?>default/style/ballot.css?v=<?=filemtime(__DIR__.'/style/ballot.css')?>">
<script>window.BlConfig = <?=json_encode(['uir' => UIR, 'csrf' => $Csrf, 'kid' => (int) ($Org['kingdom_id'] ?? 0)], JSON_HEX_TAG | JSON_HEX_AMP)?>;</script>
<script src="<?=HTTP_TEMPLATE?>default/script/ballot.js?v=<?=filemtime(__DIR__.'/script/ballot.js')?>" defer></script>
<?php if (!empty($Error)): ?>
<div class="bl-page"><div class="bl-note bl-note-bad"><?=bl_h($Error)?></div></div>
<?php return; endif; ?>
<div class="rp-root bl-page">
<div class="rp-header">
	<div class="rp-header-left">
		<div class="rp-header-icon-title"><i class="fas <?=$_blIcon?> rp-header-icon" aria-hidden="true"></i><h1 class="rp-header-title"><?=bl_h($_blTitle)?></h1></div>
		<div class="rp-header-scope">
			<a class="rp-scope-chip" href="<?=$Org['url']?>"><i class="fas <?=$Org['type'] === 'park' ? 'fa-tree' : 'fa-chess-rook'?>" aria-hidden="true"></i> <?=bl_h($Org['name'])?></a>
			<?php if (!empty($_blBack)): ?><a class="rp-scope-chip" href="<?=$_blBack[0]?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> <?=bl_h($_blBack[1])?></a><?php endif; ?>
		</div>
	</div>
	<div class="rp-header-actions"><?=$_blActions ?? ''?></div>
</div>
