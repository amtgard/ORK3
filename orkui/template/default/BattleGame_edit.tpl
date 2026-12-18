<?php
/**
 * BattleGame_edit.tpl — the game form shell. battlegame-edit.js draws every field from the
 * catalogue in window.BglConfig; nothing user-supplied is echoed here except through json_encode.
 *
 * Vars from Controller_BattleGame::create()/edit(): $Error, $BglConfig.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" media="print" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-print.css?v=<?= filemtime(__DIR__ . '/style/battlegame-print.css') ?>">
<div class="bgl-root">
<?php if (!empty($Error)) : ?>
	<div class="bgl-error" role="alert"><?= $h($Error) ?></div>
</div>
<?php return; endif;
$sections = ['basics' => 'Basics', 'players' => 'Players and staff', 'teams' => 'Teams and roles', 'lives' => 'Lives, respawn, refresh',
	'objectives' => 'Objectives and winning', 'rounds' => 'Rounds and time', 'classes' => 'Classes and equipment',
	'restrictions' => 'Restrictions', 'props' => 'Props and objects', 'field' => 'Field and zones', 'text' => 'Rules text',
	'feel' => 'Notes and feel', 'variants' => 'Variants', 'credits' => 'Credits and origin']; $bglCtx = ['game' => $BglConfig['game'] ?? null, 'uid' => (int) ($BglUid ?? 0)]; ?>
	<header class="bgl-header">
		<h1 class="bgl-title"><?= empty($BglConfig['game']) ? 'New battle game' : 'Edit battle game' ?></h1>
	</header>
	<div class="bgl-owner-slot" id="bgl-owner-slot"></div>
	<div class="bgl-summary-strip" id="bgl-summary-strip" aria-live="polite"></div>
	<div class="bgl-edit-layout">
		<nav class="bgl-sections" aria-label="Form sections">
<?php foreach ($sections as $id => $title) : ?>
			<a href="#bgl-sec-<?= $h($id) ?>"><?= $h($title) ?></a>
<?php endforeach; ?>
		</nav>
		<form id="bgl-form" novalidate>
			<div id="bgl-form-body"></div>
		</form>
<?php bgl_slot('game_edit_side', $bglCtx) ?>
	</div>
<?php bgl_slot('game_edit_extra', $bglCtx) ?>
	<div class="bgl-savebar">
		<button type="button" class="bgl-btn bgl-btn-primary" id="bgl-save">Save</button>
		<a class="bgl-btn" id="bgl-cancel" href="<?= UIR ?>BattleGame/index">Cancel</a>
		<span class="bgl-status" id="bgl-status" role="status" aria-live="polite"></span>
	</div>
</div>
<script>window.BglConfig = <?= json_encode($BglConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/dompurify/3.1.6/purify.min.js"
	integrity="sha512-jB0TkTBeQC9ZSkBqDhdmfTv1qdfbWpGE72yJ/01Srq6hEzZIz2xkz1e57p9ai7IeHMwEG7HpzG6NdptChif5Pg=="
	crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-safe.js?v=<?= filemtime(__DIR__ . '/script/battlegame-safe.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-core.js?v=<?= filemtime(__DIR__ . '/script/battlegame-core.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-edit.js?v=<?= filemtime(__DIR__ . '/script/battlegame-edit.js') ?>"></script>
<?php if (!empty($BglConfig['game'])) : ?>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-edit-layouts.js?v=<?= filemtime(__DIR__ . '/script/battlegame-edit-layouts.js') ?>"></script>
<?php endif; ?>
<?php bgl_addons('game_edit') ?>
