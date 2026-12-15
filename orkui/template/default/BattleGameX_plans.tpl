<?php
/**
 * BattleGameX_plans.tpl — CA-05, game-day plans (Game-day plans).
 * Vars from Controller_BattleGameX: $PlanConfig (JSON for the script: uir, csrf, parks, initial data). Everything is drawn by
 * battlegame-x-plan.js with textContent; the JSON below is encoded with the JSON_HEX flags.
 */
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-x-plan.css?v=<?= filemtime(__DIR__ . '/style/battlegame-x-plan.css') ?>">
<div class="bgl-root bgx-planpage">
	<p class="no-print"><a class="bgl-btn" href="<?= UIR ?>BattleGame">Library</a> <a class="bgl-btn" href="<?= UIR ?>BattleGameX/plans">All plans</a></p>
	<div id="bgx-plans"><noscript><p class="bgl-error">Plans need JavaScript.</p></noscript></div>
</div>
<script>window.BglPlan = <?= json_encode($PlanConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-plan.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-plan.js') ?>"></script>
