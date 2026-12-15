<?php
/**
 * BattleGame_fields.tpl: the field base list (phase 5). Server-rendered from the query string, so it
 * works without JavaScript.
 *
 * Vars from Controller_BattleGame::fields(): $Error, $Tabs, $Scope, $Query, $ParkId, $ParkName, $Page,
 * $PerPage, $Result (Rows, Total), $CanCreate, $KingdomId, $KingdomName.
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
$base  = strpos(UIR, '?') !== false ? substr(UIR, 0, strpos(UIR, '?')) : UIR;
$link  = static function (array $over = []) use ($Scope, $Query, $ParkId, $KingdomId, $Page): string {
	$q = array_merge(['scope' => $Scope, 'q' => $Query, 'park_id' => $ParkId, 'scope_kingdom_id' => $KingdomId, 'page' => $Page], $over);
	foreach ($q as $k => $v) {
		if ($v === '' || $v === 0 || $v === null || ($k === 'scope' && $v === 'mine') || ($k === 'page' && (int) $v === 1)) {
			unset($q[$k]);
		}
	}
	return UIR . 'BattleGame/fields' . ($q ? '&' . http_build_query($q, '', '&') : '');
};
$rows  = $Result['Rows'] ?? [];
$total = (int) ($Result['Total'] ?? 0);
$pages = max(1, (int) ceil($total / max(1, (int) $PerPage)));
$visLabel = ['private' => 'Private', 'park' => 'Park', 'kingdom' => 'Kingdom', 'public' => 'Everyone'];
?>
	<header class="bgl-header">
		<h1 class="bgl-title">Battle game fields<?= $ParkName !== '' ? ' of ' . $h($ParkName) : ($KingdomName !== '' ? ' of ' . $h($KingdomName) : '') ?></h1>
<?php if (!empty($CanCreate)) : ?>
		<a class="bgl-btn bgl-btn-primary" href="<?= UIR ?>BattleGame/fieldedit/new"><i class="fas fa-plus" aria-hidden="true"></i> New field</a>
<?php endif; ?>
	</header>
	<p class="bgl-hint">A field is a playing site drawn once on a 5 ft grid. <a href="<?= UIR ?>BattleGame/index">Back to the battle games</a></p>

	<nav class="bgl-tabs" aria-label="Field sections">
<?php foreach ($Tabs as $tab) : $on = $Scope === $tab['scope']; ?>
		<a class="bgl-tab<?= $on ? ' is-active' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?> href="<?= $h($link(['scope' => $tab['scope'], 'page' => 1])) ?>"><?= $h($tab['label']) ?></a>
<?php endforeach; ?>
	</nav>

	<form class="bgl-filters" method="get" action="<?= $h($base) ?>">
		<input type="hidden" name="Route" value="BattleGame/fields">
		<input type="hidden" name="scope" value="<?= $h($Scope) ?>">
<?php if ($ParkId > 0) : ?><input type="hidden" name="park_id" value="<?= (int) $ParkId ?>"><?php endif; ?>
<?php if ($KingdomId > 0) : ?><input type="hidden" name="scope_kingdom_id" value="<?= (int) $KingdomId ?>"><?php endif; ?>
		<label class="bgl-field"><span class="bgl-label">Search by name or address</span>
			<input type="search" name="q" value="<?= $h($Query) ?>" maxlength="100"></label>
		<div class="bgl-filter-buttons"><button class="bgl-btn" type="submit">Search</button></div>
	</form>

	<p class="bgl-count" role="status"><?= $total ?> <?= $total === 1 ? 'field' : 'fields' ?></p>
<?php if (!$rows) : ?>
	<div class="bgl-empty">
		<p>No fields here yet.</p>
<?php 	if ($Scope === 'mine' && !empty($CanCreate)) : ?>
		<a class="bgl-btn bgl-btn-primary" href="<?= UIR ?>BattleGame/fieldedit/new"><i class="fas fa-plus" aria-hidden="true"></i> Draw your first field</a>
<?php 	endif; ?>
	</div>
<?php else : ?>
	<ul class="bgl-cards">
<?php 	foreach ($rows as $row) : ?>
		<li class="bgl-card">
			<h2 class="bgl-card-title"><a href="<?= UIR ?>BattleGame/field/<?= (int) $row['id'] ?>"><?= $h($row['name']) ?></a></h2>
			<p class="bgl-card-line"><?= (int) $row['grid_w'] * 5 ?> &times; <?= (int) $row['grid_h'] * 5 ?> ft &middot; <?= $h(number_format((int) $row['playable_sqft'])) ?> sq ft playable</p>
			<p class="bgl-card-meta">
<?php 		if (!empty($row['is_mine'])) : ?>Yours &middot; <?php endif; ?>
				<?= $h($row['owner_label']) ?> &middot; <?= $h($visLabel[$row['visibility']] ?? '') ?> &middot; version <?= (int) $row['version'] ?> &middot; Updated <?= $h(date('j M Y', strtotime((string) $row['updated_at']))) ?>
			</p>
		</li>
<?php 	endforeach; ?>
	</ul>
<?php 	if ($pages > 1) : ?>
	<nav class="bgl-pager" aria-label="Pages">
<?php 		if ($Page > 1) : ?><a class="bgl-btn" href="<?= $h($link(['page' => $Page - 1])) ?>">Previous</a><?php endif; ?>
		<span class="bgl-pager-status">Page <?= (int) $Page ?> of <?= $pages ?></span>
<?php 		if ($Page < $pages) : ?><a class="bgl-btn" href="<?= $h($link(['page' => $Page + 1])) ?>">Next</a><?php endif; ?>
	</nav>
<?php 	endif; ?>
<?php endif; ?>
</div>
