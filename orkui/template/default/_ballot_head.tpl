<?php
/**
 * Shared top of every Ballot page: styles, script, header and helpers.
 * Set before including: $_blIcon, $_blTitle, $_blBack [url, label] | null, $_blActions (html).
 */
if (!function_exists('bl_h')) {
	function bl_h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
	/** 'Sat, Jan 9, 2027, 7:00 PM CST' */
	function bl_when($at, $fmt = 'D, M j, Y, g:i A T') { return $at ? date($fmt, strtotime($at)) : ''; }
	/** The same as HTML; ballot.js adds the reader's own time when theirs is another zone. */
	function bl_time($at) { return $at ? '<time datetime="' . date('c', strtotime($at)) . '">' . bl_when($at) . '</time>' : ''; }
	function bl_field_time($at) { return $at ? date('Y-m-d\TH:i', strtotime($at)) : ''; }
	function bl_cite($c) { return (string) $c === '' ? '' : ' <span class="bl-cite">' . bl_h($c) . '</span>'; }
	/** Where this is in its life: the steps of a ballot, with $now (a key) marked. */
	function bl_steps($steps, $now) {
		$at  = array_search($now, array_keys($steps), true);
		$out = '<ol class="bl-steps">';
		foreach (array_values($steps) as $i => $label) {
			$out .= '<li' . ($i === $at ? ' class="is-now" aria-current="step"' : ($i < $at ? ' class="is-done"' : '')) . '><span>' . ($i < $at ? '<i class="fas fa-check" aria-label="Done:"></i>' : $i + 1) . '</span>' . bl_h($label) . '</li>';
		}
		return $out . '</ol>';
	}
	function bl_status($s) {
		$label = ['draft' => 'Draft', 'posted' => 'Posted', 'open' => 'Voting open', 'closed' => 'Closed', 'certified' => 'Certified', 'cancelled' => 'Cancelled',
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
	/** What a candidate must meet. $after (state => HTML) is said after each requirement in that state. */
	function bl_reqs($checks, $after) {
		$icon = ['yes' => 'fa-check', 'no' => 'fa-times', 'ask' => 'fa-user-check'];
		$out  = '<ul class="bl-reqs">';
		foreach ($checks as $c) {
			$out .= '<li class="is-' . $c['state'] . '"><i class="fas ' . $icon[$c['state']] . '" aria-hidden="true"></i> ' . bl_h($c['text']) . bl_cite($c['cite']) . ($after[$c['state']] ?? '') . '</li>';
		}
		return $out . '</ul>';
	}
	function bl_item_type($type) {
		return ['corpora' => 'Corpora change', 'motion' => 'Vote', 'confidence' => 'Vote of confidence', 'removal' => 'Removal from office', 'poll' => 'Choose one', 'discussion' => 'Discussion', 'office' => 'Office'][$type];
	}
	/** Where script/ballot.js says what went wrong with the form around it. */
	function bl_msg() { return '<p class="bl-msg" role="alert" hidden></p>'; }
	/** A search box for one player; script/ballot.js fills the list. */
	function bl_player($name, $label) {
		return '<div class="bl-field bl-player" data-bl-player="' . $name . '"><span>' . bl_h($label) . '</span><input type="text" autocomplete="off" role="combobox" aria-expanded="false" aria-label="' . bl_h($label) . '" placeholder="Search by persona"><input type="hidden" name="' . $name . '"><ul role="listbox" hidden></ul></div>';
	}
	/** Where a provision sits on the page. */
	function bl_anchor($cite) { return bl_h(str_replace([' ', '¶'], ['-', 'p'], $cite)); }
	/** Bold, italic and links in corpora text; the rest escaped. Outline.inline() in script/corpora-outline.js is the live twin. $cites (cite => any) links citations found there. */
	function bl_inline($text, $cites = null) {
		$h = preg_replace(CorporaOutline::MARKUP, ['<a href="$2" rel="noopener nofollow">$1</a>', '<strong>$1</strong>', '<em>$1</em>'], bl_h($text));
		if ($cites === null) { return $h; }
		$parts = preg_split('/(<[^>]*>)/', $h, -1, PREG_SPLIT_DELIM_CAPTURE);
		$in    = false;
		foreach ($parts as &$p) {
			if ($p !== '' && $p[0] === '<') { $in = strpos($p, '<a ') === 0 || ($in && $p !== '</a>'); continue; }
			if (!$in) { $p = preg_replace_callback('/(?<![\w.])[IVXLC]+\.\d+(?:\.[0-9a-z]+)*\b/', function ($m) use ($cites) { return isset($cites[$m[0]]) ? '<a href="#' . bl_anchor($m[0]) . '">' . $m[0] . '</a>' : $m[0]; }, $p); }
		}
		return implode('', $parts);
	}
	/** Cells already in HTML. */
	function bl_grid($head, $rows) {
		$row = function ($cells, $tag) { return '<tr><' . $tag . '>' . implode('</' . $tag . '><' . $tag . '>', $cells) . '</' . $tag . '></tr>'; };
		return '<div class="bl-scroll"><table class="bl-grid-table"><thead>' . $row($head, 'th') . '</thead><tbody>' . implode('', array_map(function ($r) use ($row) { return $row($r, 'td'); }, $rows)) . '</tbody></table></div>';
	}
	/** One provision's words, or its table. */
	function bl_text($text, $cites = null) {
		$t = CorporaOutline::table((string) $text);
		if ($t === null) { return bl_inline($text, $cites); }
		$cells = function ($r) use ($cites) { return array_map(function ($c) use ($cites) { return bl_inline($c, $cites); }, $r); };
		return bl_grid($cells($t['head']), array_map($cells, $t['rows']));
	}
	function bl_diff($runs, $table = null) {
		if ($table !== null) {
			return bl_grid(array_map('bl_diff', $table['head']), array_map(function ($r) { return array_map('bl_diff', $r['cells']); }, $table['rows']));
		}
		$out = '';
		foreach ($runs as $r) {
			$s    = CorporaOutline::table($r['s']) === null ? bl_h($r['s']) : bl_text($r['s']);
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
				$out .= '<div class="bl-provision">' . bl_diff($d['diff'], $d['table'] ?? null) . '</div>';
			} elseif ($d['op'] === 'strike') {
				$out .= '<div class="bl-provision"><del>' . bl_text($d['current']) . '</del></div>';
				foreach ($d['children'] as $c) {
					$out .= '<div class="bl-provision" style="margin-left:' . (18 * (int) $c['depth']) . 'px"><del>' . ($c['marker'] !== '' ? bl_h($c['marker']) . '. ' : '') . bl_text($c['text']) . '</del></div>';
				}
			} else {
				$out .= '<div class="bl-provision"><ins>' . bl_text($d['text']) . '</ins></div>';
			}
			$out .= '</div>';
		}
		return $out;
	}
	/** A corpora change written straight onto an agenda. */
	function bl_quoted_change($s) {
		$out = $s['described'] ? bl_changes($s['described']) : ($s['quoted']['cite'] !== '' ? '<p class="bl-sub">Changes ' . bl_h($s['quoted']['cite']) . '</p>' : '');
		return $out . ($s['link'] ? '<p><a href="' . bl_h($s['link']) . '" rel="noopener nofollow">Read the full proposal</a></p>' : '');
	}
	/** Its fields: for a kingdom that keeps its corpora elsewhere, or a change that skipped the proposal builder. */
	function bl_quoted_fields($s = null) {
		$q = $s['quoted'] ?? ['cite' => '', 'original' => '', 'text' => ''];
		return '<label class="bl-field"><span>Where in the corpora <em>optional</em></span><input type="text" name="cite" maxlength="80" value="' . bl_h($q['cite']) . '" placeholder="Article II, Section 6"></label>'
			. '<label class="bl-field"><span>Current wording <em>optional, leave empty for something new</em></span><textarea name="original" rows="3" maxlength="20000" data-bl-outline>' . bl_h($q['original']) . '</textarea></label>'
			. '<label class="bl-field"><span>New wording <em>optional, leave empty to strike it</em></span><textarea name="text" rows="3" maxlength="20000" data-bl-outline>' . bl_h($q['text']) . '</textarea></label>'
			. '<label class="bl-field"><span>Link to the full proposal <em>optional</em></span><input type="url" name="link" maxlength="300" value="' . bl_h($s['link'] ?? '') . '" placeholder="https://"></label>';
	}
	/** 'v5.3' to 'v5.4' */
	function bl_next_label($label) { return preg_replace_callback('/(\d+)(?!.*\d)/', function ($m) { return (string) ($m[1] + 1); }, (string) $label); }
	/** After an Althing: the way from what passed to the corpora itself. */
	function bl_to_write($n, $may, $kid) {
		if (!$n) { return ''; }
		return '<div class="bl-note bl-head-row"><span><strong>' . ($n === 1 ? 'A corpora change passed.' : $n . ' corpora changes passed.') . '</strong> ' . ($n === 1 ? 'It is' : 'They are') . ' not written in yet.</span><a class="bl-btn' . ($may ? ' bl-btn-go' : '') . '" href="' . UIR . 'Ballot/integrate/' . $kid . '">' . ($may ? 'Review and write in' : 'See the changes') . '</a></div>';
	}
	/** Changes between two versions, or fixes in the log. */
	function bl_versions_diff($c) {
		if ($c['type'] === 'changed') { return '<div class="bl-provision">' . bl_diff($c['diff'], $c['table']) . '</div>'; }
		$tag = $c['type'] === 'added' ? 'ins' : 'del';
		return '<div class="bl-provision"><' . $tag . '>' . bl_text($c['text']) . '</' . $tag . '></div>';
	}
	/** The scripts that edit corpora text, for pages that need them. */
	function bl_scripts($names) {
		$out = '';
		foreach ($names as $n) { $out .= '<script src="' . HTTP_TEMPLATE . 'default/script/' . $n . '.js?v=' . filemtime(__DIR__ . '/script/' . $n . '.js') . '" defer></script>'; }
		return $out;
	}
	function bl_proposal_body($p) {
		$out = trim((string) $p['summary']) !== '' ? '<p>' . nl2br(bl_h($p['summary'])) . '</p>' : '';
		$out .= bl_changes($p['described']);
		$out .= '<dl class="bl-facts bl-facts-wide"><dt>Why</dt><dd>' . nl2br(bl_h($p['rationale'])) . '</dd><dt>Impact</dt><dd>' . bl_h(ucfirst((string) $p['impact'])) . (trim((string) $p['impact_note']) !== '' ? '. ' . bl_h($p['impact_note']) : '') . '</dd>';
		if (trim((string) $p['note']) !== '') { $out .= '<dt>Note</dt><dd>' . nl2br(bl_h($p['note'])) . '</dd>'; }
		return $out . '</dl>';
	}
	/** Counts for one item, most first. $live: voting is still open, so nothing is decided. */
	function bl_result($item, $r, $live = false) {
		$choices = Ballot::choices($item);
		$counts  = $r['counts'];
		$abstain = $counts['abstain'] ?? 0;
		unset($counts['abstain']);
		if ($item['format'] !== 'yesno') { arsort($counts); }
		$who  = $item['item_type'] === 'office' ? ($item['standing'][0]['persona'] ?? '') : '';
		$said = ['elected' => $r['label'] . ($item['item_type'] === 'poll' ? ' chosen' : ' elected'), 'passed' => $item['item_type'] === 'office' ? $who . ' elected' : 'Passed', 'failed' => $item['item_type'] === 'office' ? $who . ' was not elected' : 'Did not pass',
			'tied' => 'Tied', 'runoff' => 'No majority', 'no_votes' => 'No votes cast'][$r['outcome']];
		$out  = '<div class="bl-result">' . ($live ? '' : '<p class="bl-outcome bl-outcome-' . bl_h($r['outcome']) . '">' . bl_h($said) . '</p>') . '<table class="bl-count"><tbody>';
		foreach ($counts as $key => $n) {
			$pct  = $r['decided'] ? round(100 * $n / $r['decided']) : 0;
			$won  = !$live && (string) $key === (string) $r['winner'];
			$out .= '<tr' . ($won ? ' class="is-won"' : '') . '><th scope="row">' . bl_h($choices[$key] ?? $key) . '</th><td class="bl-bar"><span style="width:' . $pct . '%"></span></td><td class="bl-num">' . (int) $n . '</td><td class="bl-num">' . $pct . '%</td></tr>';
		}
		$need = $live ? $r['decided'] . ' so far' : ($r['needed'] ? $r['needed'] . ' of ' . $r['decided'] . ' votes needed' . ($item['threshold'] === 'two_thirds' ? ' (two thirds)' : ' (majority)') : 'Most votes wins');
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
