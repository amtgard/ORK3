<?php
/**
 * BattleGame_index.tpl — the battle game library: tabs, search, filters and the result cards.
 *
 * Server-rendered from the query string (README D15): the form is a plain GET form and works without
 * JavaScript; battlegame-index.js only debounces, remembers constraints and suggests tags.
 *
 * Vars from Controller_BattleGame::index(): $Error, $SignedIn, $CanCreate, $Filters, $Defaults, $Tabs,
 * $Result (Rows, Total, UnsetCount, Page, PerPage), $Catalog, $Classes, $BglConfig.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" media="print" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-print.css?v=<?= filemtime(__DIR__ . '/style/battlegame-print.css') ?>">
<div class="bgl-root">
<?php if (!empty($Error)) : ?>
	<div class="bgl-error" role="alert"><?= $h($Error) ?></div>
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

$switches = [
	'no_archery'     => 'No archery or thrown weapons',
	'nothing_thrown' => 'Nothing thrown at players (no spell balls either)',
	'no_siege'       => 'No siege weapons',
	'no_casters'     => 'No spellcasters',
	'wants_archery'  => 'Archery wanted',
	'nothing_staked' => 'Nothing staked in the ground',
	'youth'          => 'Suitable for youth',
	'newcomer'       => 'Suitable for newcomers',
];
// What a layout's site rule is called on a card and in the filter ("Has a layout for a no-archery site").
$siteBadge = ['no_projectiles' => 'a no-archery site', 'no_thrown' => 'a site where nothing is thrown', 'no_siege' => 'a site with no siege weapons',
	'no_stakes' => 'a site where nothing is staked', 'no_structures' => 'a site with no structures', 'max_players' => 'a site with a player limit',
	'hard_surface' => 'a hard surface', 'shared_space' => 'a shared public space'];
$anyConstraint = false;
foreach ($switches as $k => $_) {
	$anyConstraint = $anyConstraint || !empty($f[$k]);
}
$singles = [
	'team_structure'  => ['Teams', 'TEAM_STRUCTURES'],
	'lives_mode'      => ['Lives', 'LIVES_MODES'],
	'win_metric'      => ['Winning', 'WIN_METRICS'],
	'battle_category' => ['Setting', 'BATTLE_CATEGORIES'],
	'audience'        => ['Best for', 'AUDIENCES'],
	'setup_effort'    => ['Setup effort', 'SETUP_EFFORT'],
];
$rows   = $Result['Rows'] ?? [];
$total  = (int) ($Result['Total'] ?? 0);
$size   = max(1, (int) ($Result['PerPage'] ?? 25));
$page   = max(1, (int) ($Result['Page'] ?? 1));
$pages  = max(1, (int) ceil($total / $size));
$unset  = $Result['UnsetCount'] ?? null;
$moreOpen = false;
foreach (['purpose', 'mode', 'mode_group', 'objective', 'tag'] as $k) {
	$moreOpen = $moreOpen || !empty($f[$k]);
}
foreach (array_merge(array_keys($singles), ['complexity_max', 'intensity_max', 'reeves', 'max_minutes', 'class_id', 'credit']) as $k) {
	$moreOpen = $moreOpen || ($f[$k] !== null && $f[$k] !== '');
}
// Neutral wording: a kingdom officer reading someone else's park game is not in "My park".
$bglCtx = ['scope' => $f['scope'], 'filters' => $f, 'uid' => (int) ($BglUid ?? 0), 'route' => $RoutePath ?? null];
$visLabel  = ['park' => 'Park', 'kingdom' => 'Kingdom', 'private' => 'Private'];
$orgOwners = $OrgOwners ?? [];
$tierLabel = ['great' => 'Great fit', 'fits' => 'Fits', 'stretch' => 'A stretch'];
?>
	<header class="bgl-header">
		<h1 class="bgl-title"><?= $h($Heading ?? 'Battle Game Library') ?></h1>
<?php if (!empty($SignedIn) && !empty($CanCreate)) : ?>
		<a class="bgl-btn bgl-btn-primary" href="<?= UIR ?>BattleGame/create"><i class="fas fa-plus" aria-hidden="true"></i> New battle game</a>
<?php elseif (empty($SignedIn)) : ?>
		<a class="bgl-btn" href="<?= UIR ?>Login/login">Sign in to write your own</a>
<?php endif; ?>
<?php bgl_slot('library_toolbar', $bglCtx) ?>
	</header>
<?php bgl_slot('library_scope_top', $bglCtx) ?>

<?php if (!empty($Tabs)) : ?>
	<nav class="bgl-tabs" aria-label="Library sections">
<?php foreach ($Tabs as $tab) :
	$on = $f['scope'] === $tab['scope']; ?>
		<a class="bgl-tab<?= $on ? ' is-active' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?> href="<?= $h($link(['scope' => $tab['scope'], 'page' => 1])) ?>"><?= $h($tab['label']) ?></a>
<?php endforeach; ?>
	</nav>
<?php else : ?>
	<p class="bgl-hint"><a href="<?= UIR ?>BattleGame/index">Back to the whole library</a></p>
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
<?php bgl_slot('library_tabs', $bglCtx) ?>

	<form class="bgl-filters" id="bgl-filter-form" method="get" action="<?= $h($formAction) ?>">
		<input type="hidden" name="Route" value="<?= $h($routePath) ?>">
<?php if (empty($RoutePath)) : ?>
		<input type="hidden" name="scope" value="<?= $h($f['scope']) ?>">
<?php endif; ?>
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
<?php elseif (!empty($f['owner_type']) && (int) $f['owner_id'] > 0) : ?>
		<input type="hidden" name="owner" value="<?= $h($f['owner_type'] . ':' . (int) $f['owner_id']) ?>">
<?php endif; ?>
		<div class="bgl-filter-main">
			<div class="bgl-field bgl-grow">
				<label for="bgl-q">Search</label>
				<input type="text" id="bgl-q" name="q" value="<?= $h($f['q']) ?>" maxlength="<?= (int) $cat['LIMITS']['q_chars'] ?>" placeholder="Title, nickname or what it is about" autocomplete="off">
			</div>
			<div class="bgl-field">
				<label for="bgl-players">I have this many players</label>
				<input type="number" id="bgl-players" name="players" min="1" max="<?= (int) $cat['LIMITS']['players_max'] ?>" inputmode="numeric" value="<?= $f['players'] !== null ? (int) $f['players'] : '' ?>">
			</div>
			<div class="bgl-field">
				<label for="bgl-sort">Sort by</label>
				<select id="bgl-sort" name="sort">
					<option value="recent"<?= $selected($f['sort'], 'recent') ?>>Recently changed</option>
					<option value="title"<?= $selected($f['sort'], 'title') ?>>Title</option>
					<option value="fit"<?= $selected($f['sort'], 'fit') ?>>Best fit for my players</option>
					<option value="copies"<?= $selected($f['sort'], 'copies') ?>>Most copied</option>
					<option value="saves"<?= $selected($f['sort'], 'saves') ?>>Most saved</option>
				</select>
			</div>
			<div class="bgl-filter-buttons">
				<button type="submit" class="bgl-btn bgl-btn-primary">Apply</button>
				<a class="bgl-btn" href="<?= $h(UIR . $routePath . (empty($RoutePath) && $f['scope'] !== 'all' ? '&scope=' . rawurlencode($f['scope']) : '')) ?>">Clear</a>
			</div>
		</div>

		<details class="bgl-filter-group" id="bgl-constraints"<?= $anyConstraint || !empty($f['include_unset']) ? ' open' : '' ?>>
			<summary>My constraints</summary>
			<p class="bgl-hint">Games that don't say are left out.</p>
			<div class="bgl-checks">
<?php foreach ($switches as $name => $label) : ?>
				<label class="bgl-check"><input type="checkbox" name="<?= $h($name) ?>" value="1"<?= $checked(!empty($f[$name])) ?>> <?= $h($label) ?></label>
<?php endforeach; ?>
				<label class="bgl-check"><input type="checkbox" name="include_unset" value="1"<?= $checked(!empty($f['include_unset'])) ?>> Include games that don't say</label>
			</div>
			<div class="bgl-use-constraints" id="bgl-use-constraints" hidden>
				<button type="button" class="bgl-btn" id="bgl-use-constraints-btn">Use my constraints</button>
				<button type="button" class="bgl-linkbtn" id="bgl-forget-constraints">Forget them</button>
				<span class="bgl-hint">The ones you used last time: <span id="bgl-use-constraints-list"></span></span>
			</div>
		</details>

		<details class="bgl-filter-group" id="bgl-layout-filters"<?= !empty($f['has_layout']) || !empty($f['site_rule']) ? ' open' : '' ?>>
			<summary>Layouts and sites</summary>
			<div class="bgl-checks">
				<label class="bgl-check"><input type="checkbox" name="has_layout" value="1"<?= $checked(!empty($f['has_layout'])) ?>> Has a layout</label>
<?php foreach ($siteBadge as $rule => $label) : ?>
				<label class="bgl-check"><input type="checkbox" name="site_rule[]" value="<?= $h($rule) ?>"<?= $checked(in_array($rule, (array) ($f['site_rule'] ?? []), true)) ?>> Has a layout for <?= $h($label) ?></label>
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

		<details class="bgl-filter-group" id="bgl-more"<?= $moreOpen ? ' open' : '' ?>>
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
					<label for="bgl-minutes">Minutes I have</label>
					<input type="number" id="bgl-minutes" name="max_minutes" min="1" max="<?= (int) $cat['LIMITS']['minutes_max'] ?>" value="<?= $f['max_minutes'] !== null ? (int) $f['max_minutes'] : '' ?>">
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
					<label for="bgl-class-rule">That class is</label>
					<select id="bgl-class-rule" name="class_rule">
						<option value="">Any rule</option>
<?php foreach ($cat['RESTRICTION_RULES'] as $key => $_v) : ?>
						<option value="<?= $h($key) ?>"<?= $selected($f['class_rule'], $key) ?>><?= $h($lab('RESTRICTION_RULES', $key)) ?></option>
<?php endforeach; ?>
					</select>
				</div>
				<div class="bgl-field">
					<label for="bgl-credit">Credited person</label>
					<input type="text" id="bgl-credit" name="credit" maxlength="80" value="<?= $h($f['credit']) ?>">
				</div>
				<div class="bgl-field">
					<label for="bgl-tag">Tags (comma separated)</label>
					<input type="text" id="bgl-tag" name="tag" list="bgl-tag-list" autocomplete="off" value="<?= $h(implode(', ', $f['tag'])) ?>">
					<datalist id="bgl-tag-list"></datalist>
				</div>
			</div>
			<fieldset class="bgl-fieldset"><legend>Modes</legend>
				<div class="bgl-checks">
<?php foreach ($cat['MODE_GROUPS'] as $key => $grp) : ?>
					<label class="bgl-check"><input type="checkbox" name="mode_group[]" value="<?= $h($key) ?>"<?= $checked(in_array($key, $f['mode_group'], true)) ?>> <?= $h($grp['label']) ?></label>
<?php endforeach; ?>
				</div>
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
		</details>
	</form>

	<p class="bgl-count" role="status">
		<?= $total ?> <?= $total === 1 ? 'game' : 'games' ?>
<?php if (!empty($unset)) : ?>
		<a class="bgl-linkbtn" href="<?= $h($link(['include_unset' => true, 'page' => 1])) ?>">Include games that don't say (<?= (int) $unset ?>)</a>
<?php endif; ?>
<?php if (!empty($Result['Capped'])) : ?>
		<span class="bgl-capnote"><?= $h('Showing the best of the most recently changed games. Add filters to narrow it.') ?></span>
<?php endif; ?>
	</p>

<?php if (!$rows) : ?>
	<div class="bgl-empty">
		<p>No battle games match. Try fewer filters.</p>
<?php 	if ($f['scope'] === 'ours') : ?>
		<p class="bgl-hint">Nothing here yet. Games you make for your park or kingdom, or move to it, appear here for all its officers.</p>
<?php 	endif; ?>
<?php 	if (($f['scope'] === 'mine' || $f['scope'] === 'ours') && !empty($CanCreate)) : ?>
		<a class="bgl-btn bgl-btn-primary" href="<?= UIR ?>BattleGame/create"><i class="fas fa-plus" aria-hidden="true"></i> New battle game</a>
<?php 	endif; ?>
	</div>
<?php else : ?>
	<ul class="bgl-cards">
<?php 	foreach ($rows as $card) : ?>
		<li class="bgl-card">
			<h2 class="bgl-card-title"><a href="<?= UIR ?>BattleGame/game/<?= (int) $card['id'] ?>"><?= $h($card['title']) ?></a>
<?php 		if (!empty($card['tier']) && isset($tierLabel[$card['tier']])) : ?>
				<span class="bgl-tier bgl-tier-<?= $h($card['tier']) ?>"><?= $h($tierLabel[$card['tier']]) ?></span>
<?php 		endif; ?>
			</h2>
<?php 		if ($card['summary'] !== '') : ?>
			<p class="bgl-card-summary"><?= $h($card['summary']) ?></p>
<?php 		endif; ?>
<?php 		if ($card['summary_line'] !== '') : ?>
			<p class="bgl-card-line"><?= $h($card['summary_line']) ?></p>
<?php 		endif; ?>
<?php 		if (!empty($card['site_rules'])) : ?>
			<ul class="bgl-chips bgl-site-badges">
<?php 			foreach ($card['site_rules'] as $sr) : if (isset($siteBadge[$sr['rule']])) : ?><li class="bgl-chip bgl-chip-site">Has a layout for <?= $h($siteBadge[$sr['rule']]) ?><?= (int) $sr['layouts'] > 1 ? ' (' . (int) $sr['layouts'] . ')' : '' ?></li><?php endif; endforeach; ?>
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
		</li>
<?php 	endforeach; ?>
	</ul>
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
<script>window.BglConfig = <?= json_encode(($BglConfig ?? []) + ['constraints' => array_keys($switches)], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-core.js?v=<?= filemtime(__DIR__ . '/script/battlegame-core.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-index.js?v=<?= filemtime(__DIR__ . '/script/battlegame-index.js') ?>"></script>
<?php bgl_addons('library') ?>
