<?php
/**
 * BattleGameX_run.tpl — CA-04, the game runner: a phone-first screen that keeps the clocks, counts, scores and life pools of one game.
 * Vars from Controller_BattleGameX::run(): $Run (title, game id, mode, modes[], back address), $RunConfig (JSON for the script).
 * The page holds no secrets and writes nothing: the run is kept in this browser (localStorage). Every value is echoed through $h;
 * the script reads its data from the JSON below, encoded with the JSON_HEX flags, and draws with textContent only.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$formAction = strpos(UIR, '?') !== false ? substr(UIR, 0, strpos(UIR, '?')) : UIR;   // a GET submit replaces the query string: the Route goes in a hidden input
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-x-runner.css?v=<?= filemtime(__DIR__ . '/style/battlegame-x-runner.css') ?>">
<div class="bgl-root bgx-runner">
	<header class="bgx-head">
		<h1><?= $h($Run['title']) ?></h1>
		<a class="bgl-btn" href="<?= $h($Run['back']) ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to the game</a>
<?php if ($Run['modes']) : ?>
		<form method="get" class="bgx-modeform" action="<?= $h($formAction) ?>">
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
<?php endif; ?>
	</header>
	<div id="bgx-run" aria-live="polite"><noscript><p class="bgl-error">The runner needs JavaScript.</p></noscript></div>
	<p class="bgx-muted bgx-foot">This run is kept on this phone only. Nothing is sent anywhere unless you press "We played this" at the end.</p>
</div>
<script>window.BglRun = <?= json_encode($RunConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-runner-core.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-runner-core.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-runner.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-runner.js') ?>"></script>
