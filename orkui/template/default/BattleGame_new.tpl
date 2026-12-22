<?php
/**
 * BattleGame_new.tpl — quick add (BattleGame/create): a new game on one screen. battlegame-quick.js wires it; the full form
 * is BattleGame/create/full.
 *
 * Vars from Controller_BattleGame::create(): $Error, $BglConfig (the form config plus preset_owner, starters, home_park).
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-quick.css?v=<?= filemtime(__DIR__ . '/style/battlegame-quick.css') ?>">
<link rel="stylesheet" media="print" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-print.css?v=<?= filemtime(__DIR__ . '/style/battlegame-print.css') ?>">
<div class="rp-root bgl-root">
<?php
$BglShell = ['title' => 'New battle game', 'section' => 'mine', 'exact' => false,
	'crumbs' => [['My games', UIR . 'BattleGame/index&scope=mine'], ['New game', null]]];
include __DIR__ . '/BattleGame_shell.tpl';
if (!empty($Error)) : ?>
	<div class="rp-table-area bgl-panel">
	<div class="bgl-error" role="alert"><?= $h($Error) ?></div>
	<p class="bgl-error-next"><a class="bgl-btn" href="<?= UIR ?>BattleGame/index">Back to the battle game library</a></p>
	</div>
</div>
<?php return; endif;
?>
	<div class="rp-context"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span>Write your game down in a few minutes. A name is enough to save it. Everything can be changed later.</span></div>
<?php
$cat    = $BglConfig['catalog'];
$owners = $BglConfig['owners'];
$preset = $BglConfig['preset_owner'];
$home   = $BglConfig['home_park'];
$ownerKey = $preset ? $preset['type'] . ':' . $preset['id'] : 'player:0';
// Who "Save and share" shares with: the player's home park, or the park that keeps the game.
$shareLabel = $preset === null && $home !== null ? 'Save and share with my park' : null;
$parkOwner  = false;
foreach ($owners as $o) {
	if ($o['type'] === 'park') {
		$parkOwner = true;
		if ($ownerKey === 'park:' . $o['id']) {
			$shareLabel = 'Save and share with ' . $o['label'];
		}
	}
}
$err = static fn(string $key): string => '<div class="bgl-err" id="bglq-err-' . $key . '" hidden></div>';
// Each choice is [label, icon, hint]; the hint says what the words mean, never a rule the game would then claim.
$radios = static function (string $name, string $legend, array $choices, string $inside = '') use ($h, $err): void {
	?>
		<fieldset class="bglq-choices">
			<legend><?= $h($legend) ?></legend>
			<div class="bglq-options">
<?php foreach ($choices as $value => [$label, $icon, $hint]) : ?>
				<label class="bglq-option">
					<input type="radio" name="<?= $h($name) ?>" id="bglq-r-<?= $h($name . '-' . $value) ?>" value="<?= $h($value) ?>">
					<i class="fas <?= $h($icon) ?> bglq-icon" aria-hidden="true"></i>
					<span class="bglq-words"><span class="bglq-name"><?= $h($label) ?></span><span class="bglq-tip"><?= $h($hint) ?></span></span>
					<i class="fas fa-circle-check bglq-on" aria-hidden="true"></i>
				</label>
<?php endforeach; ?>
			</div>
			<?= $err($name) ?>
<?= $inside ?>
		</fieldset>
	<?php
};
// A box an answer opens: hidden until its radio is chosen.
$extra = static fn(string $key, string $label, string $control): string => '<div class="bgl-field" id="bglq-' . $key . '-wrap" hidden><label for="bglq-' . $key . '">' . $h($label) . '</label>' . $control . $err(str_replace('-', '_', $key)) . '</div>';
$select = static function (string $id, array $options) use ($h): string {
	$out = '<select id="' . $id . '"><option value="">Choose one</option>';
	foreach ($options as $value => $label) {
		$out .= '<option value="' . $h($value) . '">' . $h($label) . '</option>';
	}
	return $out . '</select>';
};
$teamKinds = array_diff_key($cat['TEAM_STRUCTURES'], array_flip(['two_team', 'free_for_all', 'asymmetric_attack_defense']));
$triggers  = array_intersect_key($cat['RESPAWN_TRIGGERS'], array_flip(['instant', 'next_round', 'on_reset', 'killer_killed', 'leader_event', 'objective_event', 'prison_rescue', 'none']));
$mainModes = array_slice($cat['MODES'], 0, 4, true);
$modeLook  = ['ditch' => ['fa-shield-halved', 'No classes, no archery'], 'militia' => ['fa-bullseye', 'Archery, no classes'],
	'full_class_no_magic' => ['fa-users', 'Classes, no casters'], 'full_class' => ['fa-wand-sparkles', 'Classes and magic']];
$checks = ['title' => 'Name', 'summary' => 'In one line', 'rules' => 'How do you play?', 'players' => 'Fewest players', 'teams' => 'Teams',
	'deaths' => 'When you die', 'win' => 'How do you win?', 'mode' => 'What do you play it as?'];
$setup = $BglConfig['starters'] || count($owners) > 1;
?>
	<form id="bglq-form" class="bglq-form qt-page" novalidate>
	<div class="rp-body">
	<div class="rp-table-area bglq-main">
<?php if ($setup) : ?>
		<div class="bglq-setup">
<?php 	if ($BglConfig['starters']) : ?>
		<div class="bgl-field">
			<label for="bglq-start">Start from</label>
			<select id="bglq-start">
				<option value="">Blank</option>
<?php 		foreach ($BglConfig['starters'] as $s) : ?>
				<option value="<?= (int) $s['id'] ?>">Like <?= $h($s['title']) ?></option>
<?php 		endforeach; ?>
			</select>
		</div>
<?php 	endif; ?>
<?php 	if (count($owners) > 1) : ?>
		<div class="bgl-field">
			<label for="bglq-owner">Who keeps this game?</label>
			<select id="bglq-owner">
<?php 		foreach ($owners as $o) :
			$key = $o['type'] === 'player' ? 'player:0' : $o['type'] . ':' . (int) $o['id']; ?>
				<option value="<?= $h($key) ?>"<?= $key === $ownerKey ? ' selected' : '' ?>><?= $h($o['type'] === 'player' ? 'Me (a personal game)' : $o['label'] . ' (' . $o['type'] . ')') ?></option>
<?php 		endforeach; ?>
			</select>
		</div>
<?php 	endif; ?>
		</div>
<?php endif; ?>
<?php if ($BglConfig['starters']) : ?>
		<div id="bglq-like" class="bglq-note bglq-like" hidden>
			<p id="bglq-like-summary"></p>
			<button type="button" class="bgl-btn bgl-btn-primary" id="bglq-copy">Make my copy</button>
		</div>
<?php endif; ?>
		<fieldset id="bglq-questions" class="bglq-questions">
		<div class="bglq-note" id="bglq-restore" role="status" hidden><span id="bglq-restore-text"></span><span class="bglq-note-buttons"><button type="button" class="bgl-btn bgl-btn-primary" id="bglq-restore-yes">Restore them</button> <button type="button" class="bgl-btn" id="bglq-restore-no">Discard</button></span></div>
		<div class="bglq-note" id="bglq-draft" hidden><span>You have an unsaved game on this device.</span> <a href="<?= UIR ?>BattleGame/create/full">Continue it</a></div>
		<section class="bgl-section"><h2>The game</h2>
		<div class="bgl-field">
			<label for="bglq-title">Name</label>
			<input type="text" id="bglq-title" maxlength="120" required autocomplete="off">
			<?= $err('title') ?>
		</div>
		<div class="bgl-field">
			<label for="bglq-summary">In one line</label>
			<input type="text" id="bglq-summary" maxlength="300" aria-describedby="bglq-summary-hint">
			<div class="bgl-hint" id="bglq-summary-hint">What do players try to do?</div>
			<?= $err('summary') ?>
		</div>
		<div class="bgl-field">
			<label for="bglq-rules">How do you play?</label>
			<textarea id="bglq-rules" rows="6" maxlength="20000" aria-describedby="bglq-rules-hint"></textarea>
			<div class="bgl-hint" id="bglq-rules-hint">Say it the way you would at the field: where each side starts, what happens, when it ends.</div>
			<?= $err('rules') ?>
		</div>
		<div class="bgl-field bglq-short">
			<label for="bglq-players">Fewest players</label>
			<input type="number" id="bglq-players" min="1" max="2000" step="1" inputmode="numeric">
			<?= $err('players') ?>
		</div>
		</section>
		<section class="bgl-section"><h2>How it plays</h2>
<?php
$radios('teams', 'Teams', ['two' => ['Two teams', 'fa-people-arrows', 'Side against side'], 'ffa' => ['Everyone for themselves', 'fa-person', 'No sides'],
	'attack' => ['Attack and defend', 'fa-chess-rook', 'One side holds, one side takes'], 'other' => ['Other', 'fa-ellipsis', 'Pick from a list']],
	$extra('teams-kind', 'Which teams?', $select('bglq-teams-kind', $teamKinds)));
$radios('deaths', 'When you die', ['one' => ['One life', 'fa-heart', 'No coming back'], 'count' => ['Count, then come back', 'fa-hourglass-half', 'You set the count'],
	'other' => ['Other', 'fa-ellipsis', 'Say how you come back']],
	$extra('count', 'Count to', '<input type="number" id="bglq-count" min="0" max="3600" step="1" inputmode="numeric" value="30">')
	. $extra('deaths-other', 'Say how', '<input type="text" id="bglq-deaths-other" maxlength="120">')
	. $extra('back', 'How do they come back?', $select('bglq-back', $triggers)));
$radios('win', 'How do you win?', ['last' => ['Last standing', 'fa-person-rays', 'Outlive the rest'], 'flag' => ['Capture the flag', 'fa-flag', 'Take theirs'],
	'points' => ['Points', 'fa-list-ol', 'Outscore the rest'], 'hold' => ['Hold a place', 'fa-location-dot', 'Control the ground'], 'other' => ['Other', 'fa-ellipsis', 'Say it yourself']],
	$extra('win-other', 'Say how', '<input type="text" id="bglq-win-other" maxlength="300">'));
$modeChoices = [];
foreach ($mainModes as $key => $label) {
	$modeChoices[$key] = [$label, ...($modeLook[$key] ?? ['fa-circle', ''])];
}
$radios('mode', 'What do you play it as?', $modeChoices + ['other' => ['Other', 'fa-ellipsis', 'Pick from a list']],
	$extra('mode-kind', 'Which kind?', $select('bglq-mode-kind', array_diff_key($cat['MODES'], $mainModes))));
?>
		</section>
		<section class="bgl-section"><h2>Good to know <span class="bglq-optional">Optional</span></h2>
		<p class="bgl-hint">These help people find the game. Leave out what you are not sure of.</p>
		<div class="bglq-good">
			<div class="bgl-field bglq-short">
				<label for="bglq-minutes">About how many minutes?</label>
				<input type="number" id="bglq-minutes" min="1" max="<?= (int) $cat['LIMITS']['minutes_max'] ?>" step="1" inputmode="numeric">
				<?= $err('minutes') ?>
			</div>
			<div class="bglq-ticks">
				<label class="bgl-check"><input type="checkbox" id="bglq-newcomers"> Good for newcomers</label>
				<label class="bgl-check"><input type="checkbox" id="bglq-youth"> Good for youth</label>
				<label class="bgl-check" id="bglq-no-archery-wrap"><input type="checkbox" id="bglq-no-archery"> No archery</label>
			</div>
		</div>
		</section>
		</fieldset>
		<div class="bglq-missing" id="bglq-missing" role="alert" hidden></div>
	</div>
	<div class="rp-sidebar bglq-side" id="bglq-side">
		<section class="rp-filter-card">
			<h2 class="rp-filter-card-header"><i class="fas fa-eye" aria-hidden="true"></i> In the library</h2>
			<div class="rp-filter-card-body bglq-preview">
				<p class="bglq-p-title is-empty" id="bglq-p-title">Your game</p>
				<p class="bglq-p-summary" id="bglq-p-summary" hidden></p>
				<p class="bglq-p-line" id="bglq-p-line">Fills in as you answer.</p>
			</div>
		</section>
		<section class="rp-filter-card">
			<h2 class="rp-filter-card-header"><i class="fas fa-share-nodes" aria-hidden="true"></i> To share it</h2>
			<div class="rp-filter-card-body">
				<p id="bglq-left"><?= count($checks) ?> answers to go. Until then you can save it for yourself.</p>
				<ul class="bglq-checks">
<?php foreach ($checks as $key => $label) : ?>
					<li id="bglq-ck-<?= $h($key) ?>"><i class="far fa-circle bglq-todo" aria-hidden="true"></i><i class="fas fa-circle-check bglq-done" aria-hidden="true"></i><a href="#"><?= $h($label) ?></a><span class="bgl-sr" id="bglq-ck-<?= $h($key) ?>-done"></span></li>
<?php endforeach; ?>
				</ul>
			</div>
		</section>
		<section class="rp-filter-card">
			<h2 class="rp-filter-card-header"><i class="fas fa-layer-group" aria-hidden="true"></i> Got more to say?</h2>
			<div class="rp-filter-card-body"><p><strong>Add more detail</strong> keeps your answers and opens the full form: maps, props, roles, rounds, safety notes and more.</p></div>
		</section>
	</div>
	</div>
		<div class="bglq-bar">
		<div class="bgl-status" id="bglq-status" role="status" aria-live="polite"></div>
		<div class="bglq-actions" id="bglq-actions">
<?php if ($home !== null || $parkOwner) : ?>
			<button type="button" class="bgl-btn bgl-btn-primary" id="bglq-share"<?= $shareLabel === null ? ' hidden' : '' ?>><?= $h($shareLabel ?? 'Save and share with my park') ?></button>
<?php endif; ?>
			<button type="button" class="bgl-btn<?= $shareLabel === null ? ' bgl-btn-primary' : '' ?>" id="bglq-save">Save</button>
			<button type="button" class="bgl-btn" id="bglq-more">Add more detail</button>
		</div>
		</div>
	</form>
</div>
<script>window.BglConfig = <?= json_encode($BglConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-core.js?v=<?= filemtime(__DIR__ . '/script/battlegame-core.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-quick.js?v=<?= filemtime(__DIR__ . '/script/battlegame-quick.js') ?>"></script>
