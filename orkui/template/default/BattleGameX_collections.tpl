<?php
/**
 * BattleGameX_collections.tpl — CA-06, the collections list (tabs Mine, My park, My kingdom, Public) and a form to start one.
 * Vars from Controller_BattleGameX: $ColConfig (JSON for the script). Everything is drawn by battlegame-x-collections.js with textContent;
 * the JSON below is encoded with the JSON_HEX flags.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$BglShell = ['title' => 'Collections', 'icon' => 'fa-layer-group', 'section' => 'collections'];
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-x-collections.css?v=<?= filemtime(__DIR__ . '/style/battlegame-x-collections.css') ?>">
<div class="rp-root qt-page bgl-root bgx-col-page">
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-context"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span>Lists of battle games that go together, kept by a player and shared as widely as they like.</span></div>
	<div id="bgx-col-list"><noscript><p class="bgl-error">Collections need JavaScript.</p></noscript></div>
</div>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script>window.BglCol = <?= json_encode($ColConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-collections.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-collections.js') ?>"></script>
