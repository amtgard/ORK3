<?php
/**
 * BattleGame_game.tpl — the read view of one battle game.
 *
 * Vars from Controller_BattleGame::game(): $Error, $Game (BattleGame::get payload), $Catalog
 * (BattleGameCatalog::forClient()), $BglConfig. Markdown HTML is never echoed here: the containers
 * stay empty and battlegame-view.js inserts it through BglSafe (DOMPurify.sanitize(), or an allowlist rebuild when DOMPurify did not load).
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" media="print" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-print.css?v=<?= filemtime(__DIR__ . '/style/battlegame-print.css') ?>">
<div class="rp-root qt-page bgl-root">
<?php if (!empty($Error)) : ?>
<?php 	$BglShell = ['title' => 'Battle game', 'section' => 'library', 'exact' => false]; ?>
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-table-area bgl-panel">
		<div class="bgl-error" role="alert"><?= $h($Error) ?></div>
<?php if (empty($SignedIn)) : ?>
		<p class="bgl-hint">If it was shared with your park or kingdom, sign in to see it. <a href="<?= UIR ?>Login/login">Sign in</a></p>
<?php endif; ?>
		<p class="bgl-error-next"><a class="bgl-btn" href="<?= UIR ?>BattleGame/index">Back to the battle game library</a></p>
	</div>
</div>
<?php return; endif;

$g    = $Game;
$core = $g['core'];
$cat  = $Catalog;
$unsetKey = static fn($v) => $v === null || $v === '' || $v === 'unset';
$lab = static function ($const, $key) use ($cat) {
	$v = $cat[$const][$key] ?? '';
	return is_array($v) ? (string) ($v['label'] ?? '') : (string) $v;
};
$enum = static function ($const, $key) use ($lab, $unsetKey) {
	return $unsetKey($key) ? null : $lab($const, $key);
};
$range = static function ($min, $max, $suffix = '') {
	if ($min !== null && $max !== null) {
		return ($min === $max ? $min : $min . ' to ' . $max) . $suffix;
	}
	if ($min !== null) {
		return $min . ' or more' . $suffix;
	}
	if ($max !== null) {
		return 'up to ' . $max . $suffix;
	}
	return null;
};
$basisSuffix = ['total' => '', 'per_team' => ' per team', 'per_role' => ' (see roles)'][$core['count_basis']] ?? '';
$secs = static fn($n) => $n === null ? null : $n . ' seconds';
$mins = static fn($n) => $n === null ? null : $n . ' minutes';

$lives = $enum('LIVES_MODES', $core['lives_mode']);
if ($lives !== null && $core['lives_count'] !== null) {
	$lives .= ' (' . $core['lives_count'] . ')';
}
if ($lives !== null && $core['lives_formula'] !== '') {
	$lives .= ', ' . $core['lives_formula'];
}
$respawn = $enum('RESPAWN_TRIGGERS', $core['respawn_trigger']);
if ($respawn !== null && $core['respawn_seconds'] !== null) {
	$respawn .= ': ' . $core['respawn_seconds'] . ($core['respawn_seconds_max'] !== null ? ' to ' . $core['respawn_seconds_max'] : '') . ' seconds';
}
$refresh = $enum('REFRESH_TRIGGERS', $core['refresh_trigger']);
if ($refresh !== null && $core['refresh_value'] !== null) {
	$unit = $cat['REFRESH_VALUE_UNITS'][$core['refresh_trigger']] ?? '';
	$refresh .= ' (' . $core['refresh_value'] . ($unit !== '' ? ' ' . $unit : '') . ')';
}
$win = $enum('WIN_METRICS', $core['win_metric']);
if ($win !== null && $core['win_score_target'] !== null) {
	$win .= ' (' . $core['win_score_target'] . ($core['win_margin'] !== null ? ', win by ' . $core['win_margin'] : '') . ')';
}
$rounds = $enum('ROUND_STRUCTURES', $core['round_structure']);
if ($rounds !== null && $core['rounds_count'] !== null) {
	$rounds .= ' (' . $core['rounds_count'] . ')';
}
$field = ($core['field_w_ft'] !== null && $core['field_h_ft'] !== null) ? $core['field_w_ft'] . ' by ' . $core['field_h_ft'] . ' feet' : null;
$armor = $enum('ARMOR', $core['armor']);
if ($armor !== null && $core['armor_cap'] !== null) {
	$armor .= ' (up to ' . $core['armor_cap'] . ')';
}
$yn = static fn($v) => $v === null ? null : ($v ? 'Yes' : 'No');

$facts = [
	'Players'        => $range($core['players_min'], $core['players_max'], $basisSuffix),
	'Ideal players'  => $range($core['players_ideal_min'], $core['players_ideal_max'], $basisSuffix),
	'In total'       => ($core['count_basis'] !== 'total') ? $range($g['totals']['min'], $g['totals']['max']) : null,
	'Alternates'     => ($core['alternates'] ?? 0) > 0 ? (string) $core['alternates'] : null,
	'Player note'    => $core['players_note'] !== '' ? $core['players_note'] : null,
	'Reeves'         => ($core['reeves_min'] ?? 0) > 0 ? $core['reeves_min'] . ($core['reeves_ideal'] !== null ? ' (ideal ' . $core['reeves_ideal'] . ')' : '') : null,
	'Teams'          => $enum('TEAM_STRUCTURES', $core['team_structure']),
	'Team formation' => $enum('TEAM_FORMATIONS', $core['team_formation']),
	'Switching'      => $core['team_switching'] !== 'none' ? $enum('TEAM_SWITCHING', $core['team_switching']) : null,
	'Role rotation'  => $core['role_rotation'] !== 'none' ? $enum('ROLE_ROTATION', $core['role_rotation']) : null,
	'Uneven teams ok' => $yn($core['uneven_ok']),
	'Lives'          => $lives,
	'Respawn'        => $respawn,
	'Respawn at'     => $enum('RESPAWN_LOCATIONS', $core['respawn_location']),
	'Dead players'   => $enum('DEAD_ZONES', $core['dead_zone']),
	'Refresh'        => $refresh,
	'Refresh applies to' => $enum('REFRESH_SCOPES', $core['refresh_scope']),
	'Healing'        => $enum('HEALING', $core['healing']),
	'Win by'         => $win,
	'Tie breaker'    => $core['tie_breaker'] !== '' ? $core['tie_breaker'] : null,
	'Rounds'         => $rounds,
	'Round reset'    => $enum('ROUND_RESETS', $core['round_reset']),
	'Time limit'     => $mins($core['time_limit']),
	'Typical length' => $range($core['duration_min'], $core['duration_max'], ' minutes'),
	'Setup'          => $core['setup_minutes'] !== null ? $core['setup_minutes'] . ' minutes' : $enum('SETUP_EFFORT', $core['setup_effort']),
	'Classes'        => $enum('CLASSES_MODES', $core['classes_mode']),
	'Armor'          => $armor,
	'Shields'        => $enum('SHIELDS', $core['shields']),
	'Weapons'        => $enum('WEAPON_RULES', $core['weapon_rule']),
	'Space'          => $field,
	'Setting'        => $enum('BATTLE_CATEGORIES', $core['battle_category']),
	'Field needs'    => $core['field_needs'] !== '' ? $core['field_needs'] : null,
	'Roleplay'       => $enum('ROLEPLAY', $core['roleplay']),
	'Newcomers'      => ($core['newcomer_ok'] ?? null) === null ? null : ((int) $core['newcomer_ok'] === 1 ? 'Suits newcomers' : 'Not for newcomers'),
	'Youth'          => ($core['youth_ok'] ?? null) === null ? null : ((int) $core['youth_ok'] === 1 ? 'Suits youth' : 'Not for youth'),
	'Complexity'     => $core['complexity'] !== null ? $core['complexity'] . ' of 5' : null,
	'Intensity'      => $core['intensity'] !== null ? $core['intensity'] . ' of 5' : null,
	'Rules version'  => $enum('RULES_VERSIONS', $core['rules_version']),
	'Origin'         => $enum('ORIGIN_KINDS', $core['origin_kind']),
];
foreach ($cat['TRISTATE_FIELDS'] as $f => $label) {
	$facts[$label] = $enum('TRISTATE', $core[$f]);
}
$facts = array_filter($facts, static fn($v) => $v !== null && $v !== '');

$modeLabels = [];
foreach ($g['modes'] as $m) {
	$modeLabels[] = $lab('MODES', $m['mode']) . ($m['fit'] === 'designed' ? ' (designed for)' : '');
}
$purposeLabels = array_map(static fn($p) => $lab('PURPOSES', $p), $g['purposes']);

$teamNames = [];
foreach ($g['teams'] as $t) {
	$teamNames[$t['id']] = $t['name'];
}
$paramText = static function (array $objective) use ($cat) {
	$def = $cat['OBJECTIVE_TYPES'][$objective['type']] ?? null;
	$out = [];
	if ($def === null) {
		return $out;
	}
	foreach ($def['params'] as $key => $p) {
		$v = $objective['params'][$key] ?? null;
		if ($v === null || $v === '' || $v === false && $p['type'] !== 'bool') {
			continue;
		}
		if ($p['type'] === 'bool') {
			$v = $v ? 'Yes' : 'No';
		} elseif ($p['type'] === 'enum') {
			$v = $p['options'][$v] ?? $v;
		}
		$out[] = [$p['label'], (string) $v];
	}
	return $out;
};
// The first four of these the game answers head the page as stat cards; the rest stay in the facts list.
$stats = [];
foreach (['Players' => 'fa-users', 'Typical length' => 'fa-clock', 'Teams' => 'fa-people-group', 'Space' => 'fa-ruler-combined', 'Complexity' => 'fa-layer-group', 'Intensity' => 'fa-fire', 'Reeves' => 'fa-flag', 'Time limit' => 'fa-stopwatch'] as $label => $icon) {
	if (isset($facts[$label]) && count($stats) < 4) {
		$stats[] = [$icon, $facts[$label], $label];
		unset($facts[$label]);
	}
}
$ownerType = (string) ($g['owner']['type'] ?? 'player');
$BglShell = ['title' => $core['title'], 'badge' => !empty($core['is_modifier']) ? 'Modifier' : '', 'section' => 'library',
	'crumbs' => [['Battle games', UIR . 'BattleGame/index'], [$core['title'], null]], 'chips' => [], 'actions' => []];
if ($ownerType !== 'player') {
	$BglShell['chips'][] = [$ownerType === 'park' ? 'fa-tree' : 'fa-chess-rook', $g['owner']['label'] !== '' ? $g['owner']['label'] : 'A ' . $ownerType, UIR . ($ownerType === 'park' ? 'Park' : 'Kingdom') . '/profile/' . (int) $g['owner']['id']];
}
if (!empty($g['can_edit'])) {
	$BglShell['chips'][]   = ['fa-eye', $g['scope_label'], null];
	$BglShell['actions'][] = ['fa-pen', 'Edit', UIR . 'BattleGame/edit/' . (int) $g['id']];
}
$bglCtx = ['game' => $g, 'uid' => (int) ($BglUid ?? 0), 'slug' => $BglConfig['game']['slug'] ?? null];
$sections = ['setup' => 'Setup', 'rules' => 'Rules', 'win' => 'Winning', 'safety' => 'Safety', 'description' => 'Overview', 'reeve' => 'For the reeve', 'balance' => 'Balance', 'flavor' => 'Flavor'];
?>
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
<?php if ($core['summary'] !== '') : ?>
	<div class="rp-context"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span class="bgl-summary"><?= $h($core['summary']) ?></span></div>
<?php endif; ?>
	<article class="bgl-game">
<?php if (($g['status'] ?? 'active') === 'removed') : ?>
		<p class="bgl-removed" role="status"><i class="fas fa-ban" aria-hidden="true"></i> Removed. Only ORK admins can see this game.</p>
<?php endif; ?>
<?php $hold = is_array($g['hold'] ?? null) ? $g['hold'] : null;
if ($hold !== null) :
	$holdWho = $hold['level'] === 'admin' ? 'An ORK admin' : 'An officer of ' . ($hold['scope_label'] !== '' ? $hold['scope_label'] : 'this scope');
	$holdOn  = $hold['at'] ? date('j M Y', strtotime((string) $hold['at'])) : ''; ?>
		<div class="bgl-hold bgl-hold-banner" role="status">
			<p><strong><?= $h($holdWho) ?> unshared this game<?= $holdOn !== '' ? ' on ' . $h($holdOn) : '' ?>.</strong></p>
<?php 	if ($hold['reason'] !== '') : ?>
			<p class="bgl-hold-reason">Reason: <?= $h($hold['reason']) ?></p>
<?php 	endif; ?>
<?php 	if (!empty($g['can_edit'])) : ?>
			<p>It stays private until they release it.</p>
<?php 	endif; ?>
<?php 	if (!empty($g['can_release'])) : ?>
			<div class="bgl-hold-actions"><button type="button" class="bgl-btn" id="bgl-release">Release</button></div>
<?php 	endif; ?>
		</div>
<?php endif; ?>
<?php if (!empty($g['via_slug']) && empty($g['can_edit'])) : ?>
		<p class="bgl-linknote" role="note">You're viewing this by a shared link.</p>
<?php endif; ?>

		<div class="rp-chart-card bgl-toolcard">
<?php // Buffered so a visitor with nothing to do here gets no empty row.
ob_start(); ?>
<?php bgl_slot('game_view_primary', $bglCtx) ?>
<?php if (!empty($g['can_save'])) : ?>
				<button type="button" class="bgl-btn" id="bgl-save" aria-pressed="<?= !empty($g['saved']) ? 'true' : 'false' ?>"><i class="<?= !empty($g['saved']) ? 'fas' : 'far' ?> fa-bookmark" aria-hidden="true"></i> <span class="bgl-save-label"><?= !empty($g['saved']) ? 'Saved' : 'Save' ?></span> <span class="bgl-save-count" id="bgl-save-count"><?= (int) $g['save_count'] > 0 ? (int) $g['save_count'] : '' ?></span></button>
<?php endif; ?>
<?php if (!empty($g['can_copy'])) :
	$copyOwners = $BglConfig['copy_owners'] ?? []; ?>
<?php 	if (count($copyOwners) > 1) : ?>
				<label class="bgl-copy-to"><span class="bgl-sr">Copy to</span>
					<select id="bgl-copy-owner" class="bgl-owner-select">
<?php 		foreach ($copyOwners as $co) :
			$ck = $co['type'] === 'player' ? 'player:0' : $co['type'] . ':' . (int) $co['id']; ?>
						<option value="<?= $h($ck) ?>"><?= $h($co['type'] === 'player' ? 'My games' : $co['label'] . ' (' . $co['type'] . ')') ?></option>
<?php 		endforeach; ?>
					</select>
				</label>
<?php 	endif; ?>
				<button type="button" class="bgl-btn" id="bgl-copy"><i class="fas fa-copy" aria-hidden="true"></i> Copy</button>
<?php endif; ?>
<?php if (!empty($g['can_edit']) && !empty($BglConfig['share'])) : ?>
				<a class="bgl-btn" id="bgl-share-jump" href="#bgl-share"><i class="fas fa-share-nodes" aria-hidden="true"></i> Share</a>
<?php endif; ?>
<?php $bglTop = (string) ob_get_clean(); ?>
<?php if (trim($bglTop) !== '') : ?>
			<div class="bgl-actions">
<?= $bglTop ?>
			</div>
<?php endif; ?>
			<details class="bgl-more-actions" id="bgl-more-actions">
				<summary class="bgl-btn">More</summary>
				<div class="bgl-actions">
<?php if (!empty($g['layouts_summary']) && (!empty($g['can_copy']) || !empty($g['can_edit']))) : ?>
				<a class="bgl-btn" id="bgl-fit" href="<?= UIR ?>BattleGame/fit/<?= (int) $g['id'] ?><?= !empty($BglConfig['game']['slug']) ? '&slug=' . $h($BglConfig['game']['slug']) : '' ?>"><i class="fas fa-ruler-combined" aria-hidden="true"></i> Use at my field</a>
<?php endif; ?>
				<button type="button" class="bgl-btn" id="bgl-print"><i class="fas fa-print" aria-hidden="true"></i> Print</button>
<?php if (!empty($g['can_unshare'])) : ?>
				<button type="button" class="bgl-btn" id="bgl-unshare"><i class="fas fa-eye-slash" aria-hidden="true"></i> Unshare</button>
<?php endif; ?>
<?php if (!empty($g['can_link_off'])) : ?>
				<button type="button" class="bgl-btn" id="bgl-link-off-mod" data-tip="Stops the share link working. Only the link changes: the keeper can make a new one and will see your reason."><i class="fas fa-unlink" aria-hidden="true"></i> Turn off link</button>
<?php endif; ?>
<?php if (!empty($g['can_remove'])) : ?>
				<button type="button" class="bgl-btn bgl-btn-danger" id="bgl-remove"><i class="fas fa-ban" aria-hidden="true"></i> Remove</button>
<?php endif; ?>
<?php if (!empty($g['can_restore'])) : ?>
				<button type="button" class="bgl-btn" id="bgl-restore"><i class="fas fa-undo" aria-hidden="true"></i> Restore</button>
<?php endif; ?>
<?php bgl_slot('game_view_actions', $bglCtx) ?>
<?php if (!empty($g['can_edit'])) : ?>
				<button type="button" class="bgl-btn bgl-btn-danger bgl-btn-end" id="bgl-delete"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button>
<?php endif; ?>
				</div>
			</details>
			<div class="bgl-play" id="bgl-play" hidden></div>
		</div>
<?php if (!empty($g['my_credits'])) : ?>
		<div class="bgl-my-credits" id="bgl-my-credits">
<?php 	foreach ($g['my_credits'] as $mc) : ?>
			<div class="bgl-my-credit" data-credit-id="<?= (int) $mc['id'] ?>">
				<p class="bgl-my-credit-text">You are credited on this game as <strong><?= $h($lab('CREDIT_ROLES', $mc['role'])) ?></strong>.<?= !empty($mc['pending']) ? ' Your name stays hidden from everyone else until you confirm.' : '' ?></p>
				<div class="bgl-my-credit-actions">
<?php 		if (!empty($mc['pending'])) : ?>
					<button type="button" class="bgl-btn bgl-btn-primary bgl-credit-act" data-act="confirm" data-tip="Show your name on this game.">Confirm</button>
<?php 		endif; ?>
					<button type="button" class="bgl-btn bgl-credit-act" data-act="remove" data-tip="Take your name off this game. Its keepers see in its history that you did.">Remove</button>
					<span class="bgl-status" role="status" aria-live="polite"></span>
				</div>
			</div>
<?php 	endforeach; ?>
		</div>
<?php endif; ?>

		<div class="rp-body">
		<div class="rp-table-area">
<?php bgl_slot('game_view_top', $bglCtx) ?>
<?php foreach ($sections as $key => $title) :
	if (($g['html'][$key] ?? '') === '') { continue; } ?>
		<section class="bgl-section"><h2><?= $h($title) ?></h2>
			<div class="bgl-md" data-md="<?= $h($key) ?>"></div>
		</section>
<?php endforeach; ?>

<?php if (count($stats) > 1) : ?>
		<div class="rp-stats-row">
<?php 	foreach ($stats as [$icon, $value, $label]) : ?>
			<div class="rp-stat-card"><div class="rp-stat-icon"><i class="fas <?= $h($icon) ?>" aria-hidden="true"></i></div><div class="rp-stat-number"><?= $h($value) ?></div><div class="rp-stat-label"><?= $h($label) ?></div></div>
<?php 	endforeach; ?>
		</div>
<?php endif; ?>
<?php if ($g['summary_line'] !== '') : ?>
		<p class="bgl-line"><?= $h($g['summary_line']) ?></p>
<?php endif; ?>
<?php if ($facts) : ?>
		<dl class="bgl-facts">
<?php foreach ($facts as $label => $value) : ?>
			<div class="bgl-fact"><dt><?= $h($label) ?></dt><dd><?= $h($value) ?></dd></div>
<?php endforeach; ?>
		</dl>
<?php endif; ?>

<?php if ($g['teams']) : ?>
		<section class="bgl-section"><h2>Teams</h2>
			<ul class="bgl-rows">
<?php foreach ($g['teams'] as $t) :
	$colour = $cat['TEAM_COLORS'][$t['color'] ?? ''] ?? null; ?>
				<li>
<?php if ($colour !== null) : ?><span class="bgl-swatch bgl-shape-<?= $h($colour['shape']) ?>" data-color="<?= $h($t['color']) ?>" aria-hidden="true"></span><?php endif; ?>
					<strong><?= $h($t['name']) ?></strong>
					<span class="bgl-muted"><?= $h(implode(', ', array_filter([
						$colour !== null && strcasecmp($colour['label'], trim((string) $t['name'])) !== 0 ? $colour['label'] : '',
						$t['side'] !== 'team' && strcasecmp($lab('TEAM_SIDES', $t['side']), trim((string) $t['name'])) !== 0 ? $lab('TEAM_SIDES', $t['side']) : '',
						$t['size_mode'] !== 'unstated' ? $lab('TEAM_SIZE_MODES', $t['size_mode']) : '',
						$t['lives_mode'] !== null ? $lab('LIVES_MODES', $t['lives_mode']) : '',
						$t['note'],
					]))) ?></span>
				</li>
<?php endforeach; ?>
			</ul>
		</section>
<?php endif; ?>

<?php if ($g['roles']) : ?>
		<section class="bgl-section"><h2>Roles</h2>
			<ul class="bgl-rows">
<?php foreach ($g['roles'] as $r) : ?>
				<li><strong><?= $h($r['name']) ?></strong>
					<span class="bgl-muted"><?= $h(implode(', ', array_filter([
						$r['team_id'] !== null ? ($teamNames[$r['team_id']] ?? '') : '',
						$lab('ROLE_FILLED_BY', $r['filled_by']),
						$r['count_value'] !== null ? $lab('ROLE_COUNT_MODES', $r['count_mode']) . ': ' . $r['count_value'] : '',
						$r['note'],
					]))) ?></span></li>
<?php endforeach; ?>
			</ul>
		</section>
<?php endif; ?>

<?php if ($g['objectives']) : ?>
		<section class="bgl-section"><h2>Objectives</h2>
			<ul class="bgl-rows">
<?php foreach ($g['objectives'] as $o) : ?>
				<li><strong><?= $h($o['label'] !== '' ? $o['label'] : $lab('OBJECTIVE_TYPES', $o['type'])) ?></strong>
					<span class="bgl-muted"><?= $h($lab('OBJECTIVE_ROLES', $o['role'])) ?><?= $o['label'] !== '' ? ', ' . $h($lab('OBJECTIVE_TYPES', $o['type'])) : '' ?><?= !empty($o['team_id']) && isset($teamNames[$o['team_id']]) ? ', ' . $h($teamNames[$o['team_id']]) : '' ?></span>
<?php 	$pt = $paramText($o); if ($pt) : ?>
					<ul class="bgl-params">
<?php 		foreach ($pt as [$pl, $pv]) : ?><li><?= $h($pl) ?>: <?= $h($pv) ?></li><?php endforeach; ?>
					</ul>
<?php 	endif; ?>
				</li>
<?php endforeach; ?>
			</ul>
		</section>
<?php endif; ?>

<?php if ($g['restrictions']) : ?>
		<section class="bgl-section"><h2>Restrictions</h2>
			<ul class="bgl-rows">
<?php foreach ($g['restrictions'] as $r) : ?>
				<li><strong><?= $h($lab('RESTRICTION_RULES', $r['rule'])) ?>:</strong> <?= $h($lab('RESTRICTION_KINDS', $r['kind'])) ?>
					<?= $h($r['subject']) ?>
					<span class="bgl-muted"><?= $h(implode(', ', array_filter([!empty($r['team_id']) && isset($teamNames[$r['team_id']]) ? $teamNames[$r['team_id']] : '', $r['limit_count'] !== null ? 'limit ' . $r['limit_count'] . ' for ' . ($cat['PER'][$r['limit_per']] ?? 'a game') : '', $r['note']]))) ?></span></li>
<?php endforeach; ?>
			</ul>
		</section>
<?php endif; ?>

<?php if ($g['props']) : ?>
		<section class="bgl-section"><h2>Props</h2>
			<ul class="bgl-rows">
<?php foreach ($g['props'] as $r) : ?>
				<li><strong><?= $h($r['label']) ?></strong>
					<span class="bgl-muted"><?= $h(implode(', ', array_filter([$lab('PROP_KINDS', $r['kind']), $r['quantity'] !== null ? $r['quantity'] . ' for ' . ($cat['PER'][$r['quantity_per']] ?? 'a game') : '', $r['anchored'] ? 'fixed in place' : '', $r['required'] ? '' : 'optional', $r['substitute'] !== '' ? 'or ' . $r['substitute'] : '', $r['note']]))) ?></span></li>
<?php endforeach; ?>
			</ul>
		</section>
<?php endif; ?>

<?php bgl_slot('game_view_props', $bglCtx) ?>
<?php if ($g['objects']) : ?>
		<section class="bgl-section"><h2>Game objects</h2>
			<ul class="bgl-rows">
<?php foreach ($g['objects'] as $r) : ?>
				<li><strong><?= $h($r['name']) ?></strong>
					<span class="bgl-muted"><?= $h(implode(', ', array_filter([$r['quantity'] !== null ? 'x' . $r['quantity'] : '', $r['indestructible'] ? 'indestructible' : '', $r['heavy'] ? 'heavy' : '', $r['who_can_touch'], $r['drop_rule'], $r['note']]))) ?></span></li>
<?php endforeach; ?>
			</ul>
		</section>
<?php endif; ?>

<?php if ($g['zones']) : ?>
		<section class="bgl-section"><h2>Zones</h2>
			<ul class="bgl-rows">
<?php foreach ($g['zones'] as $r) : ?>
				<li><strong><?= $h($r['name']) ?></strong>
					<span class="bgl-muted"><?= $h(implode(', ', array_filter([$lab('ZONE_KINDS', $r['kind']), $r['team_id'] !== null ? ($teamNames[$r['team_id']] ?? '') : '', $r['effect'], $r['size_note']]))) ?></span></li>
<?php endforeach; ?>
			</ul>
		</section>
<?php endif; ?>

<?php if ($g['staff']) : ?>
		<section class="bgl-section"><h2>Staff</h2>
			<ul class="bgl-rows">
<?php foreach ($g['staff'] as $r) : ?>
				<li><strong><?= $h($lab('STAFF_ROLES', $r['role'])) ?></strong> x<?= (int) $r['quantity'] ?>
					<span class="bgl-muted"><?= $h($r['note']) ?></span></li>
<?php endforeach; ?>
			</ul>
		</section>
<?php endif; ?>

<?php if ($g['variants']) : ?>
		<section class="bgl-section"><h2>Variants</h2>
<?php foreach ($g['variants'] as $v) : ?>
			<div class="bgl-variant">
				<h3><?= $h($v['title']) ?></h3>
<?php 	$vp = $range($v['players_min'], $v['players_max'], ' players');
	$meta = array_filter([$vp, $v['credit'] !== '' ? 'Credit: ' . $v['credit'] : null]);
	if ($meta) : ?>
				<p class="bgl-muted"><?= $h(implode(' · ', $meta)) ?></p>
<?php 	endif; ?>
				<div class="bgl-md" data-md-variant="<?= (int) $v['id'] ?>"></div>
			</div>
<?php endforeach; ?>
		</section>
<?php endif; ?>

<?php bgl_slot('game_view_notes', $bglCtx) ?>
		<div class="bgl-layouts" id="bgl-layouts"></div>

<?php if (!empty($g['can_edit']) || !empty($g['can_moderate']) || !empty($g['can_release']) || !empty($g['can_remove']) || !empty($g['can_restore'])) : ?>
		<details class="bgl-history" id="bgl-history">
			<summary>History</summary>
			<ul class="bgl-history-list" id="bgl-history-list" aria-live="polite"></ul>
		</details>
<?php endif; ?>

		</div>
		<div class="rp-sidebar<?= !empty($g['can_edit']) ? ' rp-sidebar-wide' : '' ?>">
<?php if (!empty($g['can_edit']) && !empty($BglConfig['share'])) :
	$sh = $BglConfig['share'];
	$held = !empty($sh['hold']);
	$visOptions = [];
	foreach ($sh['options'] as $opt) {
		$visOptions[$opt['key']] = [$opt['label'], !empty($opt['enabled'])];
	}
	$isOrgGame = ($g['owner']['type'] ?? 'player') !== 'player'; ?>
		<section class="rp-filter-card bgl-share" id="bgl-share" aria-labelledby="bgl-share-h">
			<h2 class="rp-filter-card-header" id="bgl-share-h" tabindex="-1"><i class="fas fa-eye" aria-hidden="true"></i> Who can see this game</h2>
			<div class="rp-filter-card-body">
<?php 	if ($held) : ?>
			<p class="bgl-hint">Sharing is off while the hold above is in place.</p>
<?php 	endif; ?>
			<fieldset class="bgl-fieldset"<?= $held ? ' disabled' : '' ?>>
				<legend class="bgl-sr">Visibility</legend>
				<div class="bgl-radios">
<?php 	foreach ($visOptions as $key => [$label, $enabled]) : ?>
					<label class="bgl-radio"><input type="radio" name="bgl-visibility" value="<?= $h($key) ?>"<?= $g['visibility'] === $key ? ' checked' : '' ?><?= $enabled ? '' : ' disabled' ?>> <?= $h($label) ?></label>
<?php 	endforeach; ?>
				</div>
<?php 	if ($isOrgGame) : ?>
				<p class="bgl-hint">Officers of <?= $h($g['owner']['label']) ?> can always see and edit this game.</p>
<?php 	elseif (empty($sh['has_park']) || empty($sh['has_kingdom'])) : ?>
				<p class="bgl-hint">Set your home park in your profile to share with your park or kingdom.</p>
<?php 	endif; ?>
				<div class="bgl-share-row">
					<button type="button" class="bgl-btn bgl-btn-primary" id="bgl-share-save">Save who can see it</button>
					<span class="bgl-status" id="bgl-share-status" role="status" aria-live="polite"><?= $h($g['scope_label']) ?></span>
				</div>
				<ul class="bgl-problems" id="bgl-share-problems" hidden></ul>
				<div class="bgl-link-share">
					<label class="bgl-check"><input type="checkbox" id="bgl-link-on"<?= !empty($sh['share_url']) ? ' checked' : '' ?>> Share by link</label>
					<div class="bgl-link-box" id="bgl-link-box"<?= empty($sh['share_url']) ? ' hidden' : '' ?>>
						<input type="text" id="bgl-link-url" readonly value="<?= $h((string) $sh['share_url']) ?>" aria-label="Share link">
						<button type="button" class="bgl-btn" id="bgl-link-copy">Copy</button>
						<button type="button" class="bgl-btn" id="bgl-link-regen">Make a new link</button>
					</div>
					<p class="bgl-hint">Anyone with the link can read this game, even if they are signed out. A link needs only a title, a summary and the rules text.</p>
				</div>
			</fieldset>
			</div>
		</section>
<?php endif; ?>
<?php if (!empty($g['can_transfer']) && !empty($BglConfig['transfer']['owners'])) :
	$here = ($g['owner']['type'] ?? 'player') . ':' . (int) ($g['owner']['id'] ?? 0);
	$targets = array_values(array_filter($BglConfig['transfer']['owners'], static fn($o) => $o['type'] . ':' . ($o['type'] === 'player' ? (int) $g['owner']['id'] : (int) $o['id']) !== $here));
	if (($g['owner']['type'] ?? '') === 'player') {
		$targets = array_values(array_filter($targets, static fn($o) => $o['type'] !== 'player'));
	} ?>
<?php 	if ($targets) : ?>
		<section class="rp-filter-card bgl-transfer" id="bgl-transfer" aria-labelledby="bgl-transfer-h">
			<h2 class="rp-filter-card-header" id="bgl-transfer-h"><i class="fas fa-right-left" aria-hidden="true"></i> Move this game</h2>
			<div class="rp-filter-card-body">
			<p class="bgl-hint">Hand it to <?= ($g['owner']['type'] ?? '') === 'player' ? 'a park or kingdom you are an officer of' : 'yourself or another park or kingdom you keep games for' ?>. Its history and credits stay with it.</p>
			<div class="bgl-transfer-row">
				<label for="bgl-transfer-to" class="bgl-sr">Move to</label>
				<select id="bgl-transfer-to" class="bgl-owner-select">
<?php 		foreach ($targets as $t) :
			$tk = $t['type'] === 'player' ? 'player:0' : $t['type'] . ':' . (int) $t['id']; ?>
					<option value="<?= $h($tk) ?>"><?= $h($t['type'] === 'player' ? 'Me (a personal game)' : $t['label'] . ' (' . $t['type'] . ')') ?></option>
<?php 		endforeach; ?>
				</select>
				<button type="button" class="bgl-btn" id="bgl-transfer-go">Move</button>
				<span class="bgl-status" id="bgl-transfer-status" role="status" aria-live="polite"></span>
			</div>
			</div>
		</section>
<?php 	endif; ?>
<?php endif; ?>
			<section class="rp-filter-card bgl-about" aria-labelledby="bgl-about-h">
				<h2 class="rp-filter-card-header" id="bgl-about-h"><i class="fas fa-circle-info" aria-hidden="true"></i> About this game</h2>
				<div class="rp-filter-card-body">
<?php if ($core['aliases'] !== '') : ?>
				<p class="bgl-aliases">Also called <?= $h($core['aliases']) ?></p>
<?php endif; ?>
<?php if (!empty($g['credit'])) : ?>
				<p class="bgl-lineage"><?php if (!empty($g['credit']['game_id'])) : ?><a href="<?= UIR ?>BattleGame/game/<?= (int) $g['credit']['game_id'] ?>"><?= $h($g['credit']['text']) ?></a><?php else : ?><?= $h($g['credit']['text']) ?><?php endif; ?></p>
<?php endif; ?>
<?php if (($g['owner']['type'] ?? 'player') !== 'player') : ?>
		<p class="bgl-owner-line"><span class="bgl-owner-badge bgl-owner-<?= $h($g['owner']['type']) ?>"><?= $h($g['owner']['label'] !== '' ? $g['owner']['label'] : 'A ' . $g['owner']['type']) ?> (<?= $h($g['owner']['type']) ?>)</span> keeps this game.</p>
<?php endif; ?>
		<p class="bgl-byline"><?= ($g['owner']['type'] ?? 'player') === 'player' ? 'Entered by ' . $h($g['owner']['persona']) : 'Entered by ' . $h($g['author']['persona'] ?? '') ?>
<?php if (!empty($g['last_edited']['persona']) && ($g['last_edited']['id'] ?? 0) !== ($g['author']['id'] ?? 0)) : ?>
			<span class="bgl-credit">Last edited by <?= $h($g['last_edited']['persona']) ?></span>
<?php endif; ?>
<?php foreach ($g['credits'] as $c) :
	$who = trim($c['person_name'] . ($c['person_title'] !== '' ? ', ' . $c['person_title'] : '') . ($c['group_text'] !== '' ? ' (' . $c['group_text'] . ')' : ''));
	if ($who === '') { continue; } ?>
			<span class="bgl-credit"><?= $h($lab('CREDIT_ROLES', $c['role'])) ?>: <?= $h($who) ?><?php if (!empty($c['pending'])) : ?> <span class="bgl-credit-pending" data-tip="<?= !empty($c['is_me']) ? 'Only you and the game&rsquo;s keepers see your name here until you confirm.' : 'Waiting for this player to confirm. Until they do, only the game&rsquo;s keepers and the player see the name.' ?>">(not confirmed yet)</span><?php endif; ?></span>
<?php endforeach; ?>
		</p>
<?php bgl_slot('game_view_credit', $bglCtx) ?>
<?php if ($modeLabels || $purposeLabels || $g['tags']) : ?>
		<ul class="bgl-chips">
<?php foreach ($modeLabels as $l) : ?><li class="bgl-chip"><?= $h($l) ?></li><?php endforeach; ?>
<?php foreach ($purposeLabels as $l) : ?><li class="bgl-chip bgl-chip-alt"><?= $h($l) ?></li><?php endforeach; ?>
<?php foreach ($g['tags'] as $l) : ?><li class="bgl-chip bgl-chip-tag">#<?= $h($l) ?></li><?php endforeach; ?>
		</ul>
<?php endif; ?>

<?php if (preg_match('#^https?://#i', (string) $core['rules_url'])) : ?>
		<p class="bgl-rules-link">Rules: <a class="bgl-ext" href="<?= $h($core['rules_url']) ?>" rel="noopener nofollow ugc"><?= $h($core['rules_url']) ?></a></p>
<?php endif; ?>
<?php if ((int) ($g['play_count'] ?? 0) > 0) : ?>
			<p class="bgl-hint" id="bgl-play-count">Played <?= (int) $g['play_count'] === 1 ? 'once' : (int) $g['play_count'] . ' times' ?> at parks.</p>
<?php endif; ?>
<?php bgl_slot('game_view_stats', $bglCtx) ?>

		<footer class="bgl-footer">Updated <?= $h(date('j M Y', strtotime((string) $g['updated_at']))) ?></footer>
				</div>
			</section>
		</div>
		</div>
	</article>
</div>
<script>window.BglConfig = <?= json_encode($BglConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/js/dompurify/purify.min.js?v=<?= filemtime(__DIR__ . '/script/js/dompurify/purify.min.js') ?>"
	integrity="sha384-0wW2WsM7JTc/TTsxe+kNSzU+dvZH64ADzDeTAofsegjyZ0zHFqR13c2PNlRYidAV"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-safe.js?v=<?= filemtime(__DIR__ . '/script/battlegame-safe.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-core.js?v=<?= filemtime(__DIR__ . '/script/battlegame-core.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-view.js?v=<?= filemtime(__DIR__ . '/script/battlegame-view.js') ?>"></script>
<?php if (!empty($g['layouts_summary'])) : ?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-map.css?v=<?= filemtime(__DIR__ . '/style/battlegame-map.css') ?>">
<?php foreach (['bgm-core', 'bgm-icons', 'bgm-render', 'bgm-tools', 'bgm-dialog', 'bgm-export'] as $bgmScript) : ?>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-map/<?= $bgmScript ?>.js?v=<?= filemtime(__DIR__ . '/script/battlegame-map/' . $bgmScript . '.js') ?>"></script>
<?php endforeach; ?>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-layouts.js?v=<?= filemtime(__DIR__ . '/script/battlegame-layouts.js') ?>"></script>
<?php endif; ?>
<?php bgl_addons('game_view') ?>
