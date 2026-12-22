<?php
/**
 * BattleGameX_collection.tpl — CA-06, one collection (members the viewer may see; the owner edits).
 * Vars from Controller_BattleGameX: $ColConfig (JSON for the script). Everything is drawn by battlegame-x-collections.js with textContent;
 * the JSON below is encoded with the JSON_HEX flags.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$col      = $ColConfig['initial']['collection'];
$BglShell = ['title' => $col['title'], 'icon' => 'fa-layer-group', 'section' => 'collections',
	'crumbs' => [['Battle games', UIR . 'BattleGame/index'], ['Collections', UIR . 'BattleGameX/collections'], [$col['title'], null]],
	'actions' => [['fa-print', 'Print', null, 'bgx-col-print']]];
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" media="print" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-print.css?v=<?= filemtime(__DIR__ . '/style/battlegame-print.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-x-collections.css?v=<?= filemtime(__DIR__ . '/style/battlegame-x-collections.css') ?>">
<div class="rp-root qt-page bgl-root bgx-col-page">
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-context"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span id="bgx-col-meta"></span></div>
	<div id="bgx-col"><noscript><p class="bgl-error">Collections need JavaScript.</p></noscript></div>
</div>
<script>window.BglCol = <?= json_encode($ColConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-collections.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-collections.js') ?>"></script>
