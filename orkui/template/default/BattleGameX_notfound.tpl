<?php
/**
 * BattleGameX_notfound.tpl — what every creative-addition route shows when the addition is off or the game cannot be seen
 * (README 11.2). $Error is set by Controller_BattleGameX; nothing else is echoed.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<div class="bgl-root">
	<div class="bgl-error" role="alert"><?= $h($Error ?? 'Not found.') ?></div>
	<p class="bgl-hint"><a href="<?= UIR ?>BattleGame/index">Back to the battle game library</a></p>
</div>
