<?php
/**
 * BattleGameX_run.tpl — CA-04, the game runner: a phone-first screen that keeps the clocks, counts, scores and life pools of one game.
 * Vars from Controller_BattleGameX::run(): $Run (title, game id, mode, modes[], back address), $RunConfig (JSON for the script: the game's run fields, the card front as `ref`, the mode labels, whether the feedback addition is on).
 * The page holds no secrets and writes nothing: the run is kept in this browser (localStorage). Every value is echoed through $h;
 * the script reads its data from the JSON below, encoded with the JSON_HEX flags, and draws with textContent only.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$formAction = strpos(UIR, '?') !== false ? substr(UIR, 0, strpos(UIR, '?')) : UIR;   // a GET submit replaces the query string: the Route goes in a hidden input
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-x-runner.css?v=<?= filemtime(__DIR__ . '/style/battlegame-x-runner.css') ?>">
<?php
$BglShell = ['title' => $Run['title'], 'icon' => 'fa-stopwatch', 'section' => 'library', 'crumbs' => [
	['Battle games', UIR . 'BattleGame/index'], [$Run['title'], $Run['back']], ['Run', null]]];
?>
<div class="rp-root bgl-root">
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-context"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span>Clocks, scores and lives for one game, kept in this browser only. Nothing is sent anywhere unless you press "We played this" at the end.</span></div>
	<div class="bgx-runner">
<?php if ($Run['modes']) : ?>
	<div class="rp-chart-card bgx-head">
		<form method="get" id="bgx-modeform" class="bgx-modeform" action="<?= $h($formAction) ?>">
			<input type="hidden" name="Route" value="<?= $h($Run['route']) ?>">
			<label for="bgx-mode">Played as</label>
			<select id="bgx-mode" name="mode">
				<option value="">Any mode</option>
<?php foreach ($Run['modes'] as $key => $label) : ?>
				<option value="<?= $h($key) ?>"<?= $Run['mode'] === $key ? ' selected' : '' ?>><?= $h($label) ?></option>
<?php endforeach; ?>
			</select>
			<button type="submit" class="bgl-btn">Set</button>
		</form>
		<p class="bgx-muted bgx-modelock" id="bgx-modelock" hidden>The mode is fixed while a game is running. Finish it, or start a new run, to change it.</p>
	</div>
<?php endif; ?>
	<div id="bgx-run"><noscript><p class="bgl-error">The runner needs JavaScript.</p></noscript></div>
	</div>
</div>
<script>window.BglRun = <?= json_encode($RunConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<?php if (!empty($RunConfig['feedback']) && is_file(__DIR__ . '/script/battlegame-x-feedback.js') && is_file(__DIR__ . '/script/battlegame-x-slots.js')) : ?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-x-feedback.css?v=<?= filemtime(__DIR__ . '/style/battlegame-x-feedback.css') ?>">
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-slots.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-slots.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-feedback.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-feedback.js') ?>"></script>
<?php endif; ?>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-runner-core.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-runner-core.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-runner.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-runner.js') ?>"></script>
