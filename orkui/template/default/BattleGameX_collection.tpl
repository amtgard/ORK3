<?php
/**
 * BattleGameX_collection.tpl — CA-06, one collection (members the viewer may see; the owner edits).
 * Vars from Controller_BattleGameX: $ColConfig (JSON for the script). Everything is drawn by battlegame-x-collections.js with textContent;
 * the JSON below is encoded with the JSON_HEX flags.
 */
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-x-collections.css?v=<?= filemtime(__DIR__ . '/style/battlegame-x-collections.css') ?>">
<div class="bgl-root bgx-col-page">
	<p class="no-print"><a class="bgl-btn" href="<?= UIR ?>BattleGame">Library</a> <a class="bgl-btn" href="<?= UIR ?>BattleGameX/collections">All collections</a></p>
	<div id="bgx-col"><noscript><p class="bgl-error">Collections need JavaScript.</p></noscript></div>
</div>
<script>window.BglCol = <?= json_encode($ColConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-collections.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-collections.js') ?>"></script>
