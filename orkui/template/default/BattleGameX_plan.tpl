<?php
/**
 * BattleGameX_plan.tpl — CA-05, game-day plans (Game-day plan).
 * Vars from Controller_BattleGameX: $PlanConfig (JSON for the script: uir, csrf, parks, initial data). Everything is drawn by
 * battlegame-x-plan.js with textContent; the JSON below is encoded with the JSON_HEX flags.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$plan     = $PlanConfig['initial']['plan'];
$BglShell = ['title' => $plan['title'], 'icon' => 'fa-calendar-day', 'section' => 'plans',
	'crumbs' => [['Battle games', UIR . 'BattleGame/index'], ['Plans', UIR . 'BattleGameX/plans'], [$plan['title'], null]],
	'actions' => [['fa-print', 'Print the run sheet', null, 'bgx-plan-print']]];
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" media="print" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-print.css?v=<?= filemtime(__DIR__ . '/style/battlegame-print.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-x-plan.css?v=<?= filemtime(__DIR__ . '/style/battlegame-x-plan.css') ?>">
<div class="rp-root qt-page bgl-root bgx-planpage">
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-context"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span id="bgx-plan-meta"></span></div>
	<div id="bgx-plan"><noscript><p class="bgl-error">Plans need JavaScript.</p></noscript></div>
</div>
<script>window.BglPlan = <?= json_encode($PlanConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-plan.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-plan.js') ?>"></script>
