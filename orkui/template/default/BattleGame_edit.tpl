<?php
/**
 * BattleGame_edit.tpl — the game form shell. battlegame-edit.js draws every field from the
 * catalogue in window.BglConfig; nothing user-supplied is echoed here except through json_encode.
 *
 * Vars from Controller_BattleGame::create()/edit(): $Error, $BglConfig.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-form.css?v=<?= filemtime(__DIR__ . '/style/battlegame-form.css') ?>">
<link rel="stylesheet" media="print" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-print.css?v=<?= filemtime(__DIR__ . '/style/battlegame-print.css') ?>">
<div class="rp-root bgl-root">
<?php if (!empty($Error)) : ?>
<?php 	$BglShell = ['title' => 'Edit battle game', 'section' => 'library', 'exact' => false]; ?>
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-table-area bgl-panel">
	<div class="bgl-error" role="alert"><?= $h($Error) ?></div>
	<p class="bgl-error-next">
<?php if (!empty($ErrorGameId)) : ?>
		<a class="bgl-btn" href="<?= UIR ?>BattleGame/game/<?= (int) $ErrorGameId ?>">View the game instead</a>
<?php endif; ?>
		<a class="bgl-btn" href="<?= UIR ?>BattleGame/index">Back to the battle game library</a>
	</p>
	</div>
</div>
<?php return; endif;
$sections = ['basics' => 'Basics', 'players' => 'Players and staff', 'teams' => 'Teams and roles', 'lives' => 'Lives, respawn, refresh',
	'objectives' => 'Objectives and winning', 'rounds' => 'Rounds and time', 'classes' => 'Classes and equipment',
	'restrictions' => 'Restrictions', 'props' => 'Props and objects', 'field' => 'Field and zones', 'text' => 'Rules text',
	'feel' => 'Notes and feel', 'variants' => 'Variants', 'credits' => 'Credits and origin']; $bglCtx = ['game' => $BglConfig['game'] ?? null, 'uid' => (int) ($BglUid ?? 0)]; ?>
<?php
$editing  = $BglConfig['game'] ?? null;
$gameHref = $editing ? UIR . 'BattleGame/game/' . (int) $editing['id'] : null;
$BglShell = ['title' => $editing ? 'Edit battle game' : 'New battle game', 'section' => 'library',
	'crumbs' => $editing
		? [['Battle games', UIR . 'BattleGame/index'], [($editing['core']['title'] ?? '') !== '' ? $editing['core']['title'] : 'Battle game', $gameHref], ['Edit', null]]
		: [['Battle games', UIR . 'BattleGame/index'], ['New battle game', null]],
	'actions' => $editing ? [['fa-eye', 'View the game', $gameHref]] : []];
?>
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-context"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span>Start with the basics. To share a game with your park, fill in the sections marked "Needed to share". The rest is optional.</span></div>
	<div class="bgl-owner-slot" id="bgl-owner-slot"></div>
	<div class="bgl-summary-strip" id="bgl-summary-strip" data-label="Summary" aria-live="polite" hidden></div>
	<div class="rp-body bgl-edit-layout">
		<div class="rp-sidebar bgl-secbar">
		<div class="rp-filter-card">
		<div class="rp-filter-card-header"><i class="fas fa-list" aria-hidden="true"></i> Sections <button type="button" class="bgl-toggle-all" id="bgl-toggle-all" aria-pressed="false">Expand all</button></div>
		<nav class="bgl-sections" aria-label="Form sections">
<?php foreach ($sections as $id => $title) : ?>
			<a href="#bgl-sec-<?= $h($id) ?>"><?= $h($title) ?></a>
<?php endforeach; ?>
		</nav>
		</div>
		</div>
		<div class="bgl-edit-main">
		<form id="bgl-form" novalidate>
			<div id="bgl-form-body"></div>
		</form>
<?php bgl_slot('game_edit_extra', $bglCtx) ?>
		<div class="bgl-savebar">
			<button type="button" class="bgl-btn bgl-btn-primary" id="bgl-save">Save</button>
			<a class="bgl-btn" id="bgl-view-share" hidden>View and share</a>
			<a class="bgl-btn" id="bgl-cancel" href="<?= UIR ?>BattleGame/index">Cancel</a>
			<span class="bgl-status" id="bgl-status" role="status" aria-live="polite"></span>
		</div>
		</div>
<?php bgl_slot('game_edit_side', $bglCtx) ?>
	</div>
</div>
<script>window.BglConfig = <?= json_encode($BglConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/js/dompurify/purify.min.js?v=<?= filemtime(__DIR__ . '/script/js/dompurify/purify.min.js') ?>"
	integrity="sha384-0wW2WsM7JTc/TTsxe+kNSzU+dvZH64ADzDeTAofsegjyZ0zHFqR13c2PNlRYidAV"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-safe.js?v=<?= filemtime(__DIR__ . '/script/battlegame-safe.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-core.js?v=<?= filemtime(__DIR__ . '/script/battlegame-core.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-edit.js?v=<?= filemtime(__DIR__ . '/script/battlegame-edit.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-edit-layouts.js?v=<?= filemtime(__DIR__ . '/script/battlegame-edit-layouts.js') ?>"></script>
<?php bgl_addons('game_edit') ?>
