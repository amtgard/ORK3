<?php
/**
 * BattleGameX_plans.tpl — CA-05, game-day plans (Game-day plans).
 * Vars from Controller_BattleGameX: $PlanConfig (JSON for the script: uir, csrf, parks, initial data). Everything is drawn by
 * battlegame-x-plan.js with textContent; the JSON below is encoded with the JSON_HEX flags.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$BglShell = ['title' => 'Plans', 'icon' => 'fa-calendar-day', 'section' => 'plans'];
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-x-plan.css?v=<?= filemtime(__DIR__ . '/style/battlegame-x-plan.css') ?>">
<div class="rp-root qt-page bgl-root bgx-planpage">
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-context"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span>Line up the games for a day at the park, see how long they take and what to bring, and print a run sheet.</span></div>
	<div id="bgx-plans"><noscript><p class="bgl-error">Plans need JavaScript.</p></noscript></div>
</div>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script>window.BglPlan = <?= json_encode($PlanConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-plan.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-plan.js') ?>"></script>
