<?php
/**
 * BattleGame_field.tpl: one field base, read-only. Completed in the field pages task.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<div class="bgl-root">
<?php if (!empty($Error)) : ?>
	<div class="bgl-error" role="alert"><?= $h($Error) ?></div>
<?php else : ?>
	<h1 class="bgl-title"><?= $h($Field['meta']['name']) ?></h1>
<?php endif; ?>
</div>
