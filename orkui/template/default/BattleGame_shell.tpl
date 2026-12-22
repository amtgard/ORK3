<?php
/**
 * BattleGame_shell.tpl: the page header (the .rp-header every ORK tool page uses, reports.css) and the module navigation of every
 * battle game page. A template sets $BglShell and includes this right after it opens `.rp-root.bgl-root`:
 *
 *   title    string    the page heading
 *   icon     string    FontAwesome name, default fa-chess-knight
 *   badge    string    a short word after the title ('Modifier')
 *   chips    list      [icon, text, href|null] under the title
 *   actions  list      [icon, label, href|null, id|null] at the right of the header (a link with href, else a button)
 *   section  string    the navigation entry this page belongs to: library, mine, fields, or an addition's own key;
 *                      ours and saved are tabs of My games and highlight it
 *   exact    bool      the page IS that entry (aria-current="page"); false on a child page. Default: no crumbs given
 *   crumbs   list      [label, href|null], from "Battle games" down to this page
 *   park_id, kingdom_id  int  the park or kingdom this page is about: the library and field links keep it
 *   links    array     entry key => address, to replace an entry's address (the library keeps its filters this way)
 *
 * $BglNav comes from the controllers (Model_BattleGame::nav): who is looking, their home park, whether they keep games for a park or kingdom.
 * Additions put their own entries in through the library_nav slot, so nothing here names one.
 */
(static function (array $shell, array $who, bool $enabled): void {
	$h  = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
	$s  = $shell + ['title' => 'Battle Game Library', 'icon' => 'fa-chess-knight', 'badge' => '', 'chips' => [], 'actions' => [], 'section' => '', 'exact' => null, 'crumbs' => [], 'park_id' => 0, 'kingdom_id' => 0, 'links' => []];
	$uid   = (int) ($who['uid'] ?? 0);
	$park  = (int) $s['park_id'];
	$king  = (int) $s['kingdom_id'];
	$exact = $s['exact'] ?? !$s['crumbs'];
	$items = ['library' => ['Find', UIR . 'BattleGame/index' . ($uid > 0 && $park > 0 ? '/Park/' . $park : ($uid > 0 && $king > 0 ? '/Kingdom/' . $king : ''))]];
	if ($uid > 0) {
		$items['mine'] = ['My games', UIR . 'BattleGame/index&scope=mine'];
		$items['fields'] = ['Fields', UIR . 'BattleGame/fields' . ($park > 0 ? '&scope=all&park_id=' . $park : ($king > 0 ? '&scope=kingdom&scope_kingdom_id=' . $king : ''))];
	}
	// Our games and Saved are tabs of My games: their pages highlight it.
	$navKey = in_array($s['section'], ['ours', 'saved'], true) ? 'mine' : $s['section'];
	$ctx = ['uid' => $uid, 'section' => $navKey, 'exact' => $exact, 'park_id' => $park > 0 ? $park : (int) ($who['park_id'] ?? 0)];
	?>
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas <?= $h($s['icon']) ?> rp-header-icon" aria-hidden="true"></i>
				<h1 class="rp-header-title bgl-title"><?= $h($s['title']) ?></h1>
<?php if ($s['badge'] !== '') : ?>
				<span class="bgl-badge bgl-badge-modifier"><?= $h($s['badge']) ?></span>
<?php endif; ?>
			</div>
<?php if ($s['chips']) : ?>
			<div class="rp-header-scope">
<?php 	foreach ($s['chips'] as $c) : ?>
				<<?= !empty($c[2]) ? 'a href="' . $h($c[2]) . '"' : 'span' ?> class="rp-scope-chip"><i class="fas <?= $h($c[0]) ?>" aria-hidden="true"></i> <?= $h($c[1]) ?></<?= !empty($c[2]) ? 'a' : 'span' ?>>
<?php 	endforeach; ?>
			</div>
<?php endif; ?>
		</div>
<?php if ($s['actions']) : ?>
		<div class="rp-header-actions">
<?php 	foreach ($s['actions'] as $a) : ?>
<?php 		if (!empty($a[2])) : ?>
			<a class="rp-btn-ghost"<?= !empty($a[3]) ? ' id="' . $h($a[3]) . '"' : '' ?> href="<?= $h($a[2]) ?>"><i class="fas <?= $h($a[0]) ?>" aria-hidden="true"></i> <?= $h($a[1]) ?></a>
<?php 		else : ?>
			<button type="button" class="rp-btn-ghost" id="<?= $h($a[3] ?? '') ?>"><i class="fas <?= $h($a[0]) ?>" aria-hidden="true"></i> <?= $h($a[1]) ?></button>
<?php 		endif; ?>
<?php 	endforeach; ?>
		</div>
<?php endif; ?>
	</div>
<?php if ($enabled) : ?>
	<nav class="bgl-nav" aria-label="Battle games">
		<div class="bgl-nav-items">
<?php 	foreach ($items as $key => [$label, $href]) : ?>
			<a class="bgl-nav-link<?= $navKey === $key ? ' is-active' : '' ?>"<?= $navKey === $key ? ' aria-current="' . ($exact && $navKey === $s['section'] ? 'page' : 'true') . '"' : '' ?> href="<?= $h($s['links'][$key] ?? $href) ?>"><?= $h($label) ?></a>
<?php 	endforeach; ?>
<?php bgl_slot('library_nav', $ctx) ?>
		</div>
<?php 	if ($s['crumbs']) : ?>
		<ol class="bgl-crumbs">
<?php 		foreach ($s['crumbs'] as $i => $c) : ?>
			<li<?= $i === count($s['crumbs']) - 1 ? ' aria-current="page"' : '' ?>><?php if (!empty($c[1])) : ?><a href="<?= $h($c[1]) ?>"><?= $h($c[0]) ?></a><?php else : ?><?= $h($c[0]) ?><?php endif; ?></li>
<?php 		endforeach; ?>
		</ol>
<?php 	endif; ?>
	</nav>
	<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-shell.js?v=<?= filemtime(__DIR__ . '/script/battlegame-shell.js') ?>"></script>
<?php endif; ?>
	<?php
})($BglShell ?? [], $BglNav ?? ['uid' => (int) ($BglUid ?? 0)], (bool) ($BglEnabled ?? true));
