<?php
/**
 * BattleGameX_notfound.tpl — what every creative-addition route shows when the addition is off or the game cannot be seen
 * (README 11.2). $Error is set by Controller_BattleGameX; $OpenGame (optional) is the address of a game the viewer may see whose addition is off.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<?php $BglShell = ['section' => 'library', 'exact' => false]; ?>
<div class="rp-root bgl-root">
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-table-area bgl-panel">
		<div class="bgl-error" role="alert"><?= $h($Error ?? 'Not found.') ?></div>
		<p class="bgl-error-next">
<?php if (!empty($OpenGame)) : ?>
			<a class="bgl-btn bgl-btn-primary" href="<?= $h($OpenGame) ?>">Open the game instead</a>
<?php endif; ?>
			<a class="bgl-btn" href="<?= UIR ?>BattleGame/index">Back to the battle game library</a>
		</p>
	</div>
</div>
