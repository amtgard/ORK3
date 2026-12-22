<?php
/**
 * BattleGame_index.tpl — the battle game library: one row (players, search, Go) with two quick switches, the rest behind
 * "Filters", then the result cards.
 *
 * Server-rendered from the query string (README D15): the form is a plain GET form and works without
 * JavaScript; battlegame-index.js only debounces, remembers constraints and suggests tags.
 *
 * Vars from Controller_BattleGame::index(): $Error, $SignedIn, $CanCreate, $Filters, $Defaults, $Tabs,
 * $Result (Rows, Total, UnsetCount, Page, PerPage), $Catalog, $Classes, $BglConfig.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-library.css?v=<?= filemtime(__DIR__ . '/style/battlegame-library.css') ?>">
<link rel="stylesheet" media="print" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-print.css?v=<?= filemtime(__DIR__ . '/style/battlegame-print.css') ?>">
<div class="rp-root bgl-root">
<?php if (!empty($Error)) : ?>
<?php 	$BglShell = ['section' => 'library', 'exact' => false]; ?>
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-table-area bgl-panel">
		<div class="bgl-error" role="alert"><?= $h($Error) ?></div>
		<p class="bgl-error-next"><a class="bgl-btn" href="<?= UIR ?>BattleGame/index">Back to the battle game library</a></p>
	</div>
</div>
<?php return; endif;

$f   = $Filters;
$RoutePath = $RoutePath ?? null; // set only on index/Park/{id} and index/Kingdom/{id}
$cat = $Catalog;
$lab = static function ($const, $key) use ($cat) {
	$v = $cat[$const][$key] ?? '';
	return is_array($v) ? (string) ($v['label'] ?? '') : (string) $v;
};
// The base URL of the form (UIR ends in "index.php?Route=").
$formAction = strpos(UIR, '?') !== false ? substr(UIR, 0, strpos(UIR, '?')) : UIR;
// A link back to the library with these filters, overriding some. Defaults are left out of the URL.
$query = static function (array $over = []) use ($f, $Defaults, $RoutePath): string {
	$vals = $over + $f;
	$out  = [];
	// The owner filter travels as owner=park:12 (the form of the URL), not as the two normalized keys.
	if (!empty($vals['owner_type']) && (int) ($vals['owner_id'] ?? 0) > 0) {
		$out['owner'] = $vals['owner_type'] . ':' . (int) $vals['owner_id'];
	}
	unset($vals['owner_type'], $vals['owner_id']);
	// The sort is left out when it is the one these filters would get anyway, so an explicit one always survives.
	$auto = ($vals['players'] ?? null) !== null ? 'fit' : 'recent';
	if (($vals['sort'] ?? '') === $auto) {
		unset($vals['sort']);
	} elseif (!empty($vals['sort'])) {
		$out['sort'] = $vals['sort'];
		unset($vals['sort']);
	}
	foreach ($vals as $k => $v) {
		if (!empty($RoutePath) && in_array($k, ['scope', 'scope_park_id', 'scope_kingdom_id'], true)) {
			continue; // fixed by the route
		}
		if ($v === null || $v === '' || $v === false || $v === [] || (array_key_exists($k, $Defaults) && $v === $Defaults[$k])) {
			continue;
		}
		$out[$k] = is_array($v) ? implode(',', $v) : ($v === true ? '1' : $v);
	}
	return $out ? '&' . http_build_query($out, '', '&') : '';
};
$routePath = (string) ($RoutePath ?? 'BattleGame/index');
$link = static fn(array $over = []) => UIR . $routePath . $query($over);
$checked = static fn($on) => $on ? ' checked' : '';
$selected = static fn($a, $b) => (string) $a === (string) $b ? ' selected' : '';

// The "My constraints" switches, in the order of BglCore.CONSTRAINT_SWITCHES.
$constraints = ['no_archery', 'nothing_thrown', 'no_siege', 'no_casters', 'wants_archery', 'nothing_staked', 'youth', 'newcomer'];
$drawerSwitches = [
	'nothing_thrown' => 'Nothing thrown at players (no spell balls either)',
	'no_siege'       => 'No siege weapons',
	'no_casters'     => 'No spellcasters',
	'newcomer'       => 'Suitable for newcomers',
];
$moreSwitches = [
	'wants_archery'  => 'Archery wanted',
	'nothing_staked' => 'Nothing staked in the ground',
	'hide_modifiers' => 'Hide modifiers (rule add-ons, not whole games)',
	'has_layout'     => 'Has a map',
];
// What a map's site rule is called on a card and in "Also filtered by" ("Has a map for a no-archery site").
$siteBadge = ['no_projectiles' => 'a no-archery site', 'no_thrown' => 'a site where nothing is thrown', 'no_siege' => 'a site with no siege weapons',
	'no_stakes' => 'a site where nothing is staked', 'no_structures' => 'a site with no structures', 'max_players' => 'a site with a player limit',
	'hard_surface' => 'a hard surface', 'shared_space' => 'a shared public space'];
$singles = [
	'team_structure'  => ['Teams', 'TEAM_STRUCTURES'],
	'lives_mode'      => ['Lives', 'LIVES_MODES'],
	'win_metric'      => ['Winning', 'WIN_METRICS'],
	'battle_category' => ['Setting', 'BATTLE_CATEGORIES'],
];
$isSet = static fn($k) => !in_array($f[$k] ?? null, [null, '', false, []], true);
// How many filters are set inside the drawer (for its summary), and whether "More filters" holds any of them.
$moreSet = count(array_filter(array_merge(array_keys($singles), array_keys($moreSwitches), ['complexity_max', 'intensity_max', 'reeves', 'class_id', 'tag', 'mode', 'purpose', 'objective']), $isSet));
$drawerSet = $moreSet + count(array_filter(array_merge(array_keys($drawerSwitches), ['max_minutes', 'mode_group']), $isSet));
// Filters with no control on the page (from an old bookmark or a link on a game page): kept, named and clearable.
$also = [];
if ($isSet('class_rule')) {
	$also[] = 'class rule ' . $lab('RESTRICTION_RULES', $f['class_rule']);
}
if ($isSet('credit')) {
	$also[] = 'credited person "' . $f['credit'] . '"';
} elseif ($isSet('credit_id')) {
	$also[] = 'credited person';
}
if ($isSet('setup_effort')) {
	$also[] = 'setup effort ' . $lab('SETUP_EFFORT', $f['setup_effort']);
}
foreach ((array) ($f['site_rule'] ?? []) as $rule) {
	$also[] = 'map for ' . ($siteBadge[$rule] ?? $rule);
}
$rows   = $Result['Rows'] ?? [];
$total  = (int) ($Result['Total'] ?? 0);
$size   = max(1, (int) ($Result['PerPage'] ?? 25));
$page   = max(1, (int) ($Result['Page'] ?? 1));
$pages  = max(1, (int) ceil($total / $size));
$unset  = $Result['UnsetCount'] ?? null;
// Neutral wording: a kingdom officer reading someone else's park game is not in "My park".
$bglCtx = ['scope' => $f['scope'], 'filters' => $f, 'uid' => (int) ($BglUid ?? 0), 'route' => $RoutePath ?? null];
$visLabel  = ['park' => 'Park', 'kingdom' => 'Kingdom', 'private' => 'Private'];
$orgOwners = $OrgOwners ?? [];
$tierLabel = ['great' => 'Great fit', 'fits' => 'Fits', 'stretch' => 'A stretch'];
// Whether anything narrows the list (the tab, page and sort do not), so the empty state can tell "no match" from "none yet".
$filtered = false;
foreach ($Defaults as $k => $dv) {
	if (!in_array($k, ['scope', 'page', 'sort', 'scope_park_id', 'scope_kingdom_id'], true) && array_key_exists($k, $f) && $f[$k] !== $dv) {
		$filtered = true;
	}
}
$clearUrl = UIR . $routePath . (empty($RoutePath) && $f['scope'] !== 'all' ? '&scope=' . rawurlencode($f['scope']) : '');

// Where this list sits in the module navigation. The scopes with an entry of their own (mine, ours, saved) are not repeated as pills.
$navScope  = ['mine' => 'mine', 'ours' => 'ours', 'saved' => 'saved'];
$section   = $navScope[$f['scope']] ?? 'library';
$scopePark = (int) ($f['scope_park_id'] ?? 0);
$scopeKing = (int) ($f['scope_kingdom_id'] ?? 0);
$orgScope  = !empty($RoutePath);
$BglShell  = ['title' => ['mine' => 'My battle games', 'ours' => 'Our battle games', 'saved' => 'Saved battle games'][$section] ?? $Heading ?? 'Battle Game Library', 'section' => $section];
if ($orgScope) {
	$orgName = preg_replace('/^Battle games of /', '', (string) ($Heading ?? ''));
	$BglShell += ['park_id' => $scopePark, 'kingdom_id' => $scopeKing, 'exact' => true,
		'crumbs' => [['Battle games', UIR . 'BattleGame/index'], [$orgName, null]],
		'chips' => [$scopePark > 0 ? ['fa-tree', $orgName, UIR . 'Park/profile/' . $scopePark] : ['fa-chess-rook', $orgName, UIR . 'Kingdom/profile/' . $scopeKing]]];
} else {
	// The filters stay when the list changes from one section to another.
	foreach (['library' => 'all'] + $navScope as $key => $sc) {
		$BglShell['links'][$key] = $link(['scope' => $sc, 'page' => 1]);
	}
}
if (!empty($SignedIn) && !empty($CanCreate)) {
	$BglShell['actions'] = [['fa-plus', 'New battle game', UIR . 'BattleGame/create']];
} elseif (empty($SignedIn)) {
	$BglShell['actions'] = [['fa-right-to-bracket', 'Sign in to write your own', UIR . 'Login/login&return=' . rawurlencode('BattleGame/index')]];
}
$context = ['mine' => 'Games you keep, shared or not.', 'ours' => 'Games kept by the parks and kingdoms you are an officer of.', 'saved' => 'Games you saved for later.'][$section]
	?? ($orgScope ? 'The battle games listed for ' . $orgName . '.' : 'Battle games written by Amtgard players. Say how many players you have and what your site allows, and the list shows what fits.');
if ($section === 'library') {
	$pills     = array_values(array_filter($Tabs ?? [], static fn($t) => !isset($navScope[$t['scope']])));
	$pillLabel = 'Whose games';
} else {
	$byScope   = array_column($Tabs ?? [], null, 'scope');
	$pills     = array_values(array_filter([$byScope['mine'] ?? null, $byScope['ours'] ?? null, $byScope['saved'] ?? null]));
	$pillLabel = 'My games';
}
$autoSort  = $f['players'] !== null ? 'fit' : 'recent';
$sortValue = $f['sort'] === $autoSort ? '' : $f['sort'];
// Under best fit the first page leads with the best three. A game that does not say its player numbers has no tier
// and is never one of them.
$groups = [['', $rows]];
if ($section === 'library' && $f['players'] !== null && $f['sort'] === 'fit' && $page === 1 && $rows) {
	$tiered = array_values(array_filter($rows, static fn($r) => !empty($r['tier'])));
	$unsaid = array_values(array_filter($rows, static fn($r) => empty($r['tier'])));
	if ($tiered) {
		$n = (int) $f['players'];
		$groups = array_values(array_filter([
			['Best for ' . $n . ($n === 1 ? ' player' : ' players'), array_slice($tiered, 0, 3)],
			['More that fit', array_slice($tiered, 3)],
			['Games that don\'t say', $unsaid],
		], static fn($g) => (bool) $g[1]));
	}
}
$titleTag = $groups[0][0] !== '' ? 'h3' : 'h2';

$drawCard = static function (array $card) use ($h, $f, $titleTag, $tierLabel, $siteBadge, $visLabel, $bglCtx): void { ?>
		<li class="bgl-card">
			<<?= $titleTag ?> class="bgl-card-title"><a href="<?= UIR ?>BattleGame/game/<?= (int) $card['id'] ?>"><?= $h($card['title']) ?></a>
<?php 		if (!empty($card['is_modifier'])) : ?>
				<span class="bgl-badge bgl-badge-modifier">Modifier</span>
<?php 		endif; ?>
<?php 		if (!empty($card['tier']) && isset($tierLabel[$card['tier']])) : ?>
				<span class="bgl-tier bgl-tier-<?= $h($card['tier']) ?>"><?= $h($tierLabel[$card['tier']]) ?></span>
<?php 		endif; ?>
			</<?= $titleTag ?>>
<?php 		if ($card['summary'] !== '') : ?>
			<p class="bgl-card-summary"><?= $h($card['summary']) ?></p>
<?php 		endif; ?>
<?php 		if ($card['summary_line'] !== '') : ?>
			<p class="bgl-card-line"><?= $h($card['summary_line']) ?></p>
<?php 		endif; ?>
<?php 		if (!empty($card['site_rules'])) : ?>
			<ul class="bgl-chips bgl-site-badges">
<?php 			foreach ($card['site_rules'] as $sr) : if (isset($siteBadge[$sr['rule']])) : ?><li class="bgl-chip bgl-chip-site">Has a map for <?= $h($siteBadge[$sr['rule']]) ?><?= (int) $sr['layouts'] > 1 ? ' (' . (int) $sr['layouts'] . ')' : '' ?></li><?php endif; endforeach; ?>
			</ul>
<?php 		endif; ?>
<?php 		if (!empty($card['why']) || !empty($card['note'])) : ?>
			<ul class="bgl-chips">
<?php 			foreach ($card['why'] ?? [] as $why) : ?><li class="bgl-chip"><?= $h($why) ?></li><?php endforeach; ?>
<?php 			if (!empty($card['note'])) : ?><li class="bgl-chip bgl-chip-alt"><?= $h($card['note']) ?></li><?php endif; ?>
			</ul>
<?php 		endif; ?>
			<p class="bgl-card-meta">
<?php 		$ownType = (string) ($card['owner']['type'] ?? 'player'); ?>
<?php 		if ($ownType === 'park' || $ownType === 'kingdom') : ?><span class="bgl-owner-badge bgl-owner-<?= $h($ownType) ?>"><?= $h(($card['owner']['label'] ?? '') !== '' ? $card['owner']['label'] : 'A ' . $ownType) ?> (<?= $h($ownType) ?>)</span> &middot; <?php elseif (!empty($card['is_mine'])) : ?>Yours &middot; <?php elseif ($card['owner']['persona'] !== '') : ?>By <?= $h($card['owner']['persona']) ?> &middot; <?php endif; ?>
<?php 		if ($f['scope'] === 'removed') : ?><strong>Removed</strong> &middot; <?php endif; ?>
<?php 		if ($f['scope'] === 'held') : ?><strong>Held</strong> &middot; <?php endif; ?>
<?php 		if ($card['visibility'] !== 'public') : ?><?= $h($visLabel[$card['visibility']] ?? '') ?> &middot; <?php endif; ?>
				Updated <?= $h(date('j M Y', strtotime((string) $card['updated_at']))) ?>
			</p>
			<div class="bgl-card-actions">
<?php bgl_slot('library_card_actions', ['game' => ['id' => (int) $card['id'], 'is_modifier' => !empty($card['is_modifier'])]] + $bglCtx) ?>
				<a class="bgl-btn bgl-card-read" href="<?= UIR ?>BattleGame/game/<?= (int) $card['id'] ?>">Read</a>
			</div>
		</li>
<?php };
?>
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-context<?= $section === 'library' ? ' bgl-context-find' : '' ?>"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span><?= $h($context) ?></span></div>
<?php if (!empty($CreditsWaiting)) : ?>
	<section class="rp-chart-card bgl-my-credits" id="bgl-my-credits" aria-labelledby="bgl-my-credits-h">
		<h2 class="rp-chart-card-title" id="bgl-my-credits-h">Credits waiting for you</h2>
		<p class="bgl-hint">These games name you in their credits. Your name shows on a game only after you confirm.</p>
<?php 	foreach ($CreditsWaiting as $cw) : ?>
		<div class="bgl-my-credit" data-credit-id="<?= (int) $cw['credit_id'] ?>">
			<p class="bgl-my-credit-text">You are credited on <?php if (!empty($cw['viewable'])) : ?><a href="<?= UIR ?>BattleGame/game/<?= (int) $cw['game_id'] ?>"><?= $h($cw['title']) ?></a><?php else : ?><strong><?= $h($cw['title']) ?></strong> <span class="bgl-muted" data-tip="Its keeper has not shared this game with you, so only its title shows here.">(not shared with you)</span><?php endif; ?> as <?= $h($lab('CREDIT_ROLES', $cw['role'])) ?>.</p>
			<div class="bgl-my-credit-actions">
				<button type="button" class="bgl-btn bgl-btn-primary bgl-credit-act" data-act="confirm" data-tip="Show your name on this game.">Confirm</button>
				<button type="button" class="bgl-btn bgl-credit-act" data-act="remove" data-tip="Take your name off this game. Its keepers see in its history that you did.">Remove</button>
				<span class="bgl-status" role="status" aria-live="polite"></span>
			</div>
		</div>
<?php 	endforeach; ?>
	</section>
<?php endif; ?>
	<form class="rp-filter-card bgl-find bgl-filters" id="bgl-filter-form" method="get" action="<?= $h($formAction) ?>" aria-labelledby="bgl-find-h">
		<input type="hidden" name="Route" value="<?= $h($routePath) ?>">
<?php if (empty($RoutePath)) : ?>
		<input type="hidden" name="scope" value="<?= $h($f['scope']) ?>">
<?php endif; ?>
<?php if ($isSet('class_rule')) : ?>
		<input type="hidden" name="class_rule" value="<?= $h($f['class_rule']) ?>">
<?php endif; ?>
<?php if ($isSet('credit')) : ?>
		<input type="hidden" name="credit" value="<?= $h($f['credit']) ?>">
<?php endif; ?>
<?php if ($isSet('credit_id')) : ?>
		<input type="hidden" name="credit_id" value="<?= (int) $f['credit_id'] ?>">
<?php endif; ?>
<?php if ($isSet('setup_effort')) : ?>
		<input type="hidden" name="setup_effort" value="<?= $h($f['setup_effort']) ?>">
<?php endif; ?>
<?php foreach ((array) ($f['site_rule'] ?? []) as $rule) : ?>
		<input type="hidden" name="site_rule[]" value="<?= $h($rule) ?>">
<?php endforeach; ?>
		<h2 class="rp-filter-card-header" id="bgl-find-h"><i class="fas fa-magnifying-glass" aria-hidden="true"></i> <?= $section === 'library' ? 'Game now' : 'Search' ?></h2>
		<div class="rp-filter-card-body">
		<div class="bgl-find-row">
			<div class="bgl-field">
				<label for="bgl-players">Players</label>
				<input type="number" inputmode="numeric" min="1" max="<?= (int) $cat['LIMITS']['players_max'] ?>" id="bgl-players" name="players" value="<?= $f['players'] !== null ? (int) $f['players'] : '' ?>">
			</div>
			<div class="bgl-field bgl-find-q">
				<label for="bgl-q">Search</label>
				<input type="search" id="bgl-q" name="q" maxlength="<?= (int) $cat['LIMITS']['q_chars'] ?>" value="<?= $h($f['q']) ?>" autocomplete="off">
			</div>
			<button type="submit" class="bgl-btn bgl-btn-primary" id="bgl-go">Go</button>
		</div>
		<div class="bgl-find-quick">
			<label class="bgl-check"><input type="checkbox" id="bgl-no-archery" name="no_archery" value="1"<?= $checked(!empty($f['no_archery'])) ?>> No archery</label>
			<label class="bgl-check"><input type="checkbox" id="bgl-youth" name="youth" value="1"<?= $checked(!empty($f['youth'])) ?>> Youth</label>
		</div>
		<div class="bgl-use-constraints" id="bgl-use-constraints" hidden>
			<button type="button" class="bgl-btn" id="bgl-use-constraints-btn">Use my constraints</button>
			<button type="button" class="bgl-linkbtn" id="bgl-forget-constraints">Forget them</button>
			<span class="bgl-hint">The ones you used last time: <span id="bgl-use-constraints-list"></span></span>
		</div>
		<details class="bgl-filters-more" id="bgl-filters">
			<summary>Filters<?php if ($drawerSet > 0) : ?> <span class="bgl-nav-count"><?= $drawerSet ?></span><?php endif; ?></summary>
			<p class="bgl-hint">Games that don't say are left out.</p>
			<div class="bgl-checks">
<?php foreach ($drawerSwitches as $name => $label) : ?>
				<label class="bgl-check"><input type="checkbox" name="<?= $h($name) ?>" value="1"<?= $checked(!empty($f[$name])) ?>> <?= $h($label) ?></label>
<?php endforeach; ?>
			</div>
			<div class="bgl-filter-grid">
				<div class="bgl-field">
					<label for="bgl-minutes">Up to how many minutes</label>
					<input type="number" inputmode="numeric" id="bgl-minutes" name="max_minutes" min="1" max="<?= (int) $cat['LIMITS']['minutes_max'] ?>" value="<?= $f['max_minutes'] !== null ? (int) $f['max_minutes'] : '' ?>">
				</div>
			</div>
			<fieldset class="bgl-fieldset"><legend>Classes and magic</legend>
				<div class="bgl-checks">
<?php foreach ($cat['MODE_GROUPS'] as $key => $grp) : ?>
					<label class="bgl-check"><input type="checkbox" name="mode_group[]" value="<?= $h($key) ?>"<?= $checked(in_array($key, $f['mode_group'], true)) ?>> <?= $h($grp['label']) ?></label>
<?php endforeach; ?>
				</div>
			</fieldset>
			<div class="bgl-filter-grid">
				<div class="bgl-field">
					<label for="bgl-sort">Sort by</label>
					<select id="bgl-sort" name="sort">
						<option value=""<?= $selected($sortValue, '') ?>>Automatic</option>
						<option value="recent"<?= $selected($sortValue, 'recent') ?>>Recently changed</option>
						<option value="title"<?= $selected($sortValue, 'title') ?>>Title</option>
						<option value="fit"<?= $selected($sortValue, 'fit') ?>>Best fit for my players</option>
						<option value="copies"<?= $selected($sortValue, 'copies') ?>>Most copied</option>
						<option value="saves"<?= $selected($sortValue, 'saves') ?>>Most saved</option>
					</select>
				</div>
<?php if ($f['scope'] === 'ours' && count($orgOwners) > 1) : ?>
				<div class="bgl-field">
					<label for="bgl-owner-filter">Kept by</label>
					<select id="bgl-owner-filter" class="bgl-owner-select" name="owner">
						<option value="">All my parks and kingdoms</option>
<?php 	foreach ($orgOwners as $oo) :
		$key = $oo['type'] . ':' . (int) $oo['id']; ?>
						<option value="<?= $h($key) ?>"<?= $selected(!empty($f['owner_type']) ? $f['owner_type'] . ':' . (int) $f['owner_id'] : '', $key) ?>><?= $h($oo['label']) ?> (<?= $h($oo['type']) ?>)</option>
<?php 	endforeach; ?>
					</select>
				</div>
<?php endif; ?>
			</div>
<?php if (!($f['scope'] === 'ours' && count($orgOwners) > 1) && !empty($f['owner_type']) && (int) $f['owner_id'] > 0) : ?>
			<input type="hidden" name="owner" value="<?= $h($f['owner_type'] . ':' . (int) $f['owner_id']) ?>">
<?php endif; ?>
			<label class="bgl-check"><input type="checkbox" name="include_unset" value="1"<?= $checked(!empty($f['include_unset'])) ?>> Include games that don't say</label>

			<details id="bgl-more"<?= $moreSet > 0 ? ' open' : '' ?>>
				<summary>More filters</summary>
				<div class="bgl-filter-grid">
<?php foreach ($singles as $name => [$label, $const]) : ?>
				<div class="bgl-field">
					<label for="bgl-f-<?= $h($name) ?>"><?= $h($label) ?></label>
					<select id="bgl-f-<?= $h($name) ?>" name="<?= $h($name) ?>">
						<option value="">Any</option>
<?php 	foreach ($cat[$const] as $key => $_v) : ?>
						<option value="<?= $h($key) ?>"<?= $selected($f[$name], $key) ?>><?= $h($lab($const, $key)) ?></option>
<?php 	endforeach; ?>
					</select>
				</div>
<?php endforeach; ?>
				<div class="bgl-field">
					<label for="bgl-complexity">Complexity, at most (1 to 5)</label>
					<input type="number" id="bgl-complexity" name="complexity_max" min="1" max="5" value="<?= $f['complexity_max'] !== null ? (int) $f['complexity_max'] : '' ?>">
				</div>
				<div class="bgl-field">
					<label for="bgl-intensity">Intensity, at most (1 to 5)</label>
					<input type="number" id="bgl-intensity" name="intensity_max" min="1" max="5" value="<?= $f['intensity_max'] !== null ? (int) $f['intensity_max'] : '' ?>">
				</div>
				<div class="bgl-field">
					<label for="bgl-reeves">Reeves I have</label>
					<input type="number" id="bgl-reeves" name="reeves" min="0" max="50" value="<?= $f['reeves'] !== null ? (int) $f['reeves'] : '' ?>">
				</div>
				<div class="bgl-field">
					<label for="bgl-class">A class</label>
					<select id="bgl-class" name="class_id">
						<option value="">Any</option>
<?php foreach ($Classes as $c) : ?>
						<option value="<?= (int) $c['id'] ?>"<?= $selected($f['class_id'], $c['id']) ?>><?= $h($c['name']) ?></option>
<?php endforeach; ?>
					</select>
				</div>
				<div class="bgl-field">
					<label for="bgl-tag">Tags (comma separated)</label>
					<input type="text" id="bgl-tag" name="tag" list="bgl-tag-list" autocomplete="off" value="<?= $h(implode(', ', $f['tag'])) ?>">
					<datalist id="bgl-tag-list"></datalist>
				</div>
			</div>
			<fieldset class="bgl-fieldset"><legend>Modes</legend>
				<div class="bgl-checks">
<?php foreach ($cat['MODES'] as $key => $_v) : ?>
					<label class="bgl-check"><input type="checkbox" name="mode[]" value="<?= $h($key) ?>"<?= $checked(in_array($key, $f['mode'], true)) ?>> <?= $h($lab('MODES', $key)) ?></label>
<?php endforeach; ?>
				</div>
			</fieldset>
			<fieldset class="bgl-fieldset"><legend>What it is good for</legend>
				<div class="bgl-checks">
<?php foreach ($cat['PURPOSES'] as $key => $_v) : ?>
					<label class="bgl-check"><input type="checkbox" name="purpose[]" value="<?= $h($key) ?>"<?= $checked(in_array($key, $f['purpose'], true)) ?>> <?= $h($lab('PURPOSES', $key)) ?></label>
<?php endforeach; ?>
				</div>
			</fieldset>
			<fieldset class="bgl-fieldset"><legend>Objective</legend>
				<div class="bgl-checks">
<?php foreach ($cat['OBJECTIVE_TYPES'] as $key => $_v) : ?>
					<label class="bgl-check"><input type="checkbox" name="objective[]" value="<?= $h($key) ?>"<?= $checked(in_array($key, $f['objective'], true)) ?>> <?= $h($lab('OBJECTIVE_TYPES', $key)) ?></label>
<?php endforeach; ?>
				</div>
			</fieldset>
				<div class="bgl-checks">
<?php foreach ($moreSwitches as $name => $label) : ?>
					<label class="bgl-check"><input type="checkbox" name="<?= $h($name) ?>" value="1"<?= $checked(!empty($f[$name])) ?>> <?= $h($label) ?></label>
<?php endforeach; ?>
				</div>
<?php if (!empty($SignedIn)) : ?>
				<div class="bgl-field" id="bgl-match-field" hidden>
					<label for="bgl-match-select">Match my field</label>
					<select id="bgl-match-select"><option value="">Pick a field</option></select>
					<p class="bgl-hint" id="bgl-match-note" role="status" aria-live="polite"></p>
				</div>
<?php endif; ?>
			</details>
			<div class="bgl-filter-buttons bgl-apply-bar">
				<button type="submit" class="bgl-btn bgl-btn-primary">Apply</button>
				<a class="bgl-btn" href="<?= $h($clearUrl) ?>">Clear</a>
			</div>
		</details>
		</div>
	</form>

	<div class="rp-table-area">
<?php if ($also) : ?>
	<p class="bgl-hint" id="bgl-also">Also filtered by: <?= $h(implode(', ', $also)) ?>. <a href="<?= $h($link(['class_rule' => null, 'credit' => '', 'credit_id' => null, 'setup_effort' => null, 'site_rule' => [], 'page' => 1])) ?>">Clear these</a></p>
<?php endif; ?>
<?php bgl_slot('library_scope_top', $bglCtx) ?>

<?php bgl_slot('library_tabs', $bglCtx) ?>

<?php if (count($pills) > 1) : ?>
	<div class="rp-filter-pills bgl-scopes" role="group" aria-label="<?= $h($pillLabel) ?>">
<?php foreach ($pills as $tab) :
	$on = $f['scope'] === $tab['scope'];
	// The one-owner filter belongs to the park and kingdom tab only.
	$over = ['scope' => $tab['scope'], 'page' => 1] + ($tab['scope'] === 'ours' ? [] : ['owner_type' => null, 'owner_id' => 0]); ?>
		<a class="rp-filter-pill<?= $on ? ' active' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?> href="<?= $h($link($over)) ?>"><?= $h($tab['label']) ?></a>
<?php endforeach; ?>
	</div>
<?php endif; ?>
<?php if ($f['scope'] === 'ours' && !empty($CanCreate) && $orgOwners) : ?>
	<p class="bgl-owner-new">
<?php 	foreach ($orgOwners as $oo) : ?>
		<a class="bgl-btn bgl-owner-new-link" href="<?= UIR ?>BattleGame/create&amp;owner=<?= $h($oo['type'] . ':' . (int) $oo['id']) ?>"><i class="fas fa-plus" aria-hidden="true"></i> New game for <?= $h($oo['label']) ?></a>
<?php 	endforeach; ?>
	</p>
<?php endif; ?>
<?php if (!empty($f['owner_type']) && (int) $f['owner_id'] > 0) : ?>
	<p class="bgl-hint bgl-owner-filter">Showing games kept by one <?= $h($f['owner_type']) ?>. <a href="<?= $h($link(['owner_type' => null, 'owner_id' => 0, 'page' => 1])) ?>">Show all</a></p>
<?php endif; ?>
	<div class="bgl-results-head">
	<p class="bgl-count" role="status">
		<?= $total ?> <?= $total === 1 ? 'game' : 'games' ?>
<?php if (!empty($unset)) : ?>
		<a class="bgl-linkbtn" href="<?= $h($link(['include_unset' => true, 'page' => 1])) ?>">Include games that don't say (<?= (int) $unset ?>)</a>
<?php endif; ?>
<?php if (!empty($Result['Capped'])) : ?>
		<span class="bgl-capnote"><?= $h('Showing the best of the most recently changed games. Add filters to narrow it.') ?></span>
<?php endif; ?>
	</p>
<?php bgl_slot('library_toolbar', $bglCtx) ?>
	</div>
<?php if (!$rows) : ?>
	<div class="bgl-empty">
		<i class="fas fa-chess-knight" aria-hidden="true"></i>
<?php 	if ($filtered) : ?>
		<p>No battle games match these filters.</p>
		<p><a class="bgl-btn" href="<?= $h($clearUrl) ?>">Clear the filters</a></p>
<?php 	elseif ($f['scope'] === 'ours') : ?>
		<p>Nothing here yet. Games you make for your park or kingdom, or move to it, appear here for all its officers.</p>
<?php 	elseif ($f['scope'] === 'mine') : ?>
		<p>You have not written any battle games yet.</p>
<?php 	elseif ($f['scope'] === 'saved') : ?>
		<p>You have not saved any battle games yet. Save one from its page to find it here.</p>
<?php 	else : ?>
		<p>No battle games here yet.</p>
<?php 	endif; ?>
<?php 	if (($f['scope'] === 'mine' || $f['scope'] === 'ours') && !empty($CanCreate)) : ?>
		<a class="bgl-btn bgl-btn-primary" href="<?= UIR ?>BattleGame/create"><i class="fas fa-plus" aria-hidden="true"></i> New battle game</a>
<?php 	endif; ?>
	</div>
<?php else : ?>
<?php 	foreach ($groups as [$heading, $cards]) : ?>
<?php 		if ($heading !== '') : ?>
	<h2 class="bgl-group-h"><?= $h($heading) ?></h2>
<?php 		endif; ?>
	<ul class="bgl-cards">
<?php 		foreach ($cards as $card) {
			$drawCard($card);
		} ?>
	</ul>
<?php 	endforeach; ?>
<?php 	if ($pages > 1) : ?>
	<nav class="bgl-pager" aria-label="Pages">
<?php 		if ($page > 1) : ?>
		<a class="bgl-btn" href="<?= $h($link(['page' => $page - 1])) ?>">Previous</a>
<?php 		endif; ?>
		<span class="bgl-pager-status">Page <?= $page ?> of <?= $pages ?></span>
<?php 		if ($page < $pages) : ?>
		<a class="bgl-btn" href="<?= $h($link(['page' => $page + 1])) ?>">Next</a>
<?php 		endif; ?>
	</nav>
<?php 	endif; ?>
<?php endif; ?>
	</div>
</div>
<script>window.BglConfig = <?= json_encode(($BglConfig ?? []) + ['constraints' => $constraints], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-core.js?v=<?= filemtime(__DIR__ . '/script/battlegame-core.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-index.js?v=<?= filemtime(__DIR__ . '/script/battlegame-index.js') ?>"></script>
<?php bgl_addons('library') ?>
