<?php
/**
 * BattleGame_fit.tpl: "Use at my field" (phase 7). battlegame-fit.js builds the page inside #bgf-root from window.BglConfig;
 * nothing user-supplied is echoed here except through json_encode with the hex flags.
 *
 * Vars from Controller_BattleGame::fit(): $Error, $BglConfig (uir, csrf, catalog, game, layouts, preselect, park_id, uid).
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$v = static fn(string $rel) => HTTP_TEMPLATE . 'default/' . $rel . '?v=' . filemtime(__DIR__ . '/' . $rel);
?>
<link rel="stylesheet" href="<?= $v('style/battlegame.css') ?>">
<link rel="stylesheet" media="print" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-print.css?v=<?= filemtime(__DIR__ . '/style/battlegame-print.css') ?>">
<link rel="stylesheet" href="<?= $v('style/battlegame-map.css') ?>">
<div class="bgl-root bgf-page">
<?php if (!empty($Error)) : ?>
	<div class="bgl-error" role="alert"><?= $h($Error) ?></div>
	<p><a class="bgl-btn" href="<?= UIR ?>BattleGame">Back to battle games</a></p>
</div>
<?php return; endif; ?>
	<div id="bgf-root" class="bgf-root">
		<noscript><p class="bgl-error">Checking a map against your field needs JavaScript. You can still copy the game from its page.</p></noscript>
	</div>
</div>
<script>window.BglConfig = <?= json_encode($BglConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= $v('script/battlegame-map/bgm-core.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-render.js') ?>"></script>
<script src="<?= $v('script/battlegame-fit.js') ?>"></script>
