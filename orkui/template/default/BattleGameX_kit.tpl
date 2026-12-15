<?php
/**
 * BattleGameX_kit.tpl — CA-09, a park's prop kit. Vars from Controller_BattleGameX: $KitConfig (JSON for the script).
 * Everything is drawn by battlegame-x-kit.js with textContent; the JSON below is encoded with the JSON_HEX flags.
 */
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-x-kit.css?v=<?= filemtime(__DIR__ . '/style/battlegame-x-kit.css') ?>">
<div class="bgl-root bgx-kit-page">
	<p class="no-print"><a class="bgl-btn" href="<?= UIR ?>BattleGame">Library</a></p>
	<div id="bgx-kit"><noscript><p class="bgl-error">The prop kit needs JavaScript.</p></noscript></div>
</div>
<script>window.BglKit = <?= json_encode($KitConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-kit.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-kit.js') ?>"></script>
