<?php
/**
 * BattleGame_map.tpl: the map editor page (phase 5, base mode). The editor builds its own screen inside
 * #bgm-root from window.BglConfig; nothing user-supplied is echoed here except through json_encode with
 * the hex flags.
 *
 * Vars from Controller_BattleGame::fieldedit(): $Error, $BglConfig (uir, csrf, catalog, mode, field|null, owners, persona).
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$v = static fn(string $rel) => HTTP_TEMPLATE . 'default/' . $rel . '?v=' . filemtime(__DIR__ . '/' . $rel);
?>
<link rel="stylesheet" href="<?= $v('style/reports.css') ?>">
<link rel="stylesheet" href="<?= $v('style/battlegame.css') ?>">
<link rel="stylesheet" media="print" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-print.css?v=<?= filemtime(__DIR__ . '/style/battlegame-print.css') ?>">
<link rel="stylesheet" href="<?= $v('style/battlegame-map.css') ?>">
<div class="rp-root bgl-root bgm-page">
<?php if (!empty($Error)) : ?>
<?php 	$BglShell = ['title' => 'Fields', 'icon' => 'fa-map', 'section' => 'fields', 'exact' => false]; ?>
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-table-area bgl-panel">
		<div class="bgl-error" role="alert"><?= $h($Error) ?></div>
		<p class="bgl-error-next"><a class="bgl-btn" href="<?= UIR ?>BattleGame/fields">Back to the fields</a></p>
	</div>
</div>
<?php return; endif;
if (($BglConfig['mode'] ?? 'base') === 'layout') {
	$BglShell = ['title' => $BglConfig['layout']['name'], 'icon' => 'fa-map-location-dot', 'section' => 'library', 'crumbs' => [
		['Battle games', UIR . 'BattleGame/index'],
		[$BglConfig['game']['title'], UIR . 'BattleGame/game/' . (int) $BglConfig['game']['id']],
		['Edit', UIR . 'BattleGame/edit/' . (int) $BglConfig['game']['id']],
		[$BglConfig['layout']['name'], null]]];
} else {
	$field    = $BglConfig['field'] ?? null;
	$BglShell = ['title' => $field ? (string) ($field['meta']['name'] ?? 'Field') : 'New field', 'icon' => 'fa-map', 'section' => 'fields', 'crumbs' => [
		['Battle games', UIR . 'BattleGame/index'], ['Fields', UIR . 'BattleGame/fields']]];
	if ($field) {
		$BglShell['crumbs'][] = [$field['meta']['name'] ?? 'Field', UIR . 'BattleGame/field/' . (int) $field['id']];
	}
	$BglShell['crumbs'][] = [$field ? 'Edit' : 'New', null];
}
?>
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div id="bgm-root" class="bgm-root" data-mode="<?= $h($BglConfig['mode'] ?? 'base') ?>">
		<noscript><p class="bgl-error">The map editor needs JavaScript.</p></noscript>
	</div>
</div>
<script>window.BglConfig = <?= json_encode($BglConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= $v('script/battlegame-map/bgm-core.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-icons.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-render.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-store.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-dialog.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-tools.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-export.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-editor.js') ?>"></script>
<script>
(function () {
	BgmCore.configure(window.BglConfig.catalog.map);
	BgmEditor.mount(document.getElementById('bgm-root'), window.BglConfig);
})();
</script>
