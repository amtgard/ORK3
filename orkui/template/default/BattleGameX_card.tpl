<?php
/**
 * BattleGameX_card.tpl — CA-01, the game card and briefing sheet: a printable front (what to say) and back (what to set up and
 * write down). Vars from Controller_BattleGameX::card(): $Card (BattleGameCard::forPage: Game, Card, Layout, Layouts, Qr,
 * ShareSlug), $CardMapCatalog, $CardBack (the game page address), $CardRoute (this page's route, for the GET forms). Every value is echoed through $h; the only raw values are
 * the QR data URI (built from a PNG we drew, base64) and JSON for the script, encoded with the JSON_HEX flags. The map is drawn by
 * battlegame-x-card.js from the layout JSON with textContent/vnodes, never from markup.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$g      = $Card['Game'];
$card   = $Card['Card'];
$front  = $card['front'];
$back   = $card['back'];
$layout = $Card['Layout'];
$modes  = $g['modes'] ?? [];
$modeNames = BattleGameCatalog::MODES;
$grid   = $back['score_grid'];
$formAction = strpos(UIR, '?') !== false ? substr(UIR, 0, strpos(UIR, '?')) : UIR;   // a GET submit replaces the query string: the Route goes in a hidden input
$facts  = [];
foreach ([['Lives', $front['lives']], ['Respawn', $front['respawn']], ['Refresh', $front['refresh']], ['Winning', $front['win']], ['Ends', $front['ends'] ?? '']] as $f) {
	if ($f[1] !== '') {
		$facts[] = $f;
	}
}
$players = $g['totals'] ?? ['min' => null, 'max' => null];
$cardCfg = [
	'mapCatalog' => $CardMapCatalog,
	'layout'     => $layout === null ? null : ['id' => $layout['id'], 'name' => $layout['name'], 'doc' => $layout['doc'], 'base_doc' => $layout['base_doc']],
	'teams'      => array_map(static fn($t) => ['id' => $t['id'], 'name' => (string) ($t['name'] ?? ''), 'color' => (string) ($t['color'] ?? '')], $g['teams'] ?? []),
];
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-x-card.css?v=<?= filemtime(__DIR__ . '/style/battlegame-x-card.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-map.css?v=<?= filemtime(__DIR__ . '/style/battlegame-map.css') ?>">
<?php
$BglShell = ['title' => $g['core']['title'] . ' card', 'icon' => 'fa-clipboard-list', 'section' => 'library', 'crumbs' => [
	['Battle games', UIR . 'BattleGame/index'], [$g['core']['title'], $CardBack], ['Game card', null]],
	'actions' => [['fa-print', 'Print', null, 'bgx-print']]];
?>
<div class="rp-root bgl-root">
	<div class="no-print">
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-context"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span>A sheet to print and carry: the front is what to say, the back is what to set up and write down.</span></div>
	</div>
	<div class="bgx-card" id="bgx-card">
<?php if ($modes || count($Card['Layouts']) > 1) : ?>
	<div class="rp-chart-card bgx-toolbar no-print">
<?php if ($modes) : ?>
		<form method="get" class="bgx-modeform" action="<?= $h($formAction) ?>">
			<input type="hidden" name="Route" value="<?= $h($CardRoute) ?>">
			<label for="bgx-mode">Played as</label>
			<select id="bgx-mode" name="mode">
				<option value="">Any mode</option>
<?php foreach ($modes as $m) : ?>
				<option value="<?= $h($m['mode']) ?>"<?= $card['mode'] === $m['mode'] ? ' selected' : '' ?>><?= $h($modeNames[$m['mode']] ?? $m['mode']) ?></option>
<?php endforeach; ?>
			</select>
<?php if ($layout !== null) : ?>
			<input type="hidden" name="layout" value="<?= (int) $layout['id'] ?>">
<?php endif; ?>
			<button type="submit" class="bgl-btn">Show</button>
		</form>
<?php endif; ?>
<?php if (count($Card['Layouts']) > 1) : ?>
		<form method="get" class="bgx-modeform" action="<?= $h($formAction) ?>">
			<input type="hidden" name="Route" value="<?= $h($CardRoute) ?>">
			<label for="bgx-layout">Map</label>
			<select id="bgx-layout" name="layout">
<?php foreach ($Card['Layouts'] as $l) : ?>
				<option value="<?= (int) $l['id'] ?>"<?= $layout !== null && (int) $layout['id'] === (int) $l['id'] ? ' selected' : '' ?>><?= $h($l['name']) ?></option>
<?php endforeach; ?>
			</select>
<?php if ($card['mode'] !== '') : ?>
			<input type="hidden" name="mode" value="<?= $h($card['mode']) ?>">
<?php endif; ?>
			<button type="submit" class="bgl-btn">Show</button>
		</form>
<?php endif; ?>
	</div>
<?php endif; ?>
<?php if ($card['long_briefing']) : ?>
	<p class="bgl-notice no-print" role="note">This one has a lot to say. Plan on more than five minutes to explain it.</p>
<?php endif; ?>

	<section class="bgx-sheet bgx-front" aria-label="Front of the card">
		<header class="bgx-head">
			<h1><?= $h($front['title']) ?><?php if (!empty($front['modifier'])) : ?> <span class="bgx-badge" data-tip="Played on top of another game">Modifier</span><?php endif; ?></h1>
<?php if ($players['min'] !== null || $players['max'] !== null) : ?>
			<p class="bgx-players"><?= $h($players['min'] !== null && $players['max'] !== null && $players['min'] !== $players['max'] ? $players['min'] . ' to ' . $players['max'] . ' players' : (($players['min'] ?? $players['max']) . ' players')) ?></p>
<?php endif; ?>
		</header>
<?php if ($front['objective'] !== '') : ?>
		<p class="bgx-objective"><?= $h($front['objective']) ?></p>
<?php endif; ?>
<?php if (!empty($front['objectives'])) : ?>
		<ul class="bgx-list bgx-objectives">
<?php foreach ($front['objectives'] as $o) : ?>
			<li><?= $h($o) ?></li>
<?php endforeach; ?>
		</ul>
<?php endif; ?>
<?php if ($front['teams']) : ?>
		<ul class="bgx-teams">
<?php foreach ($front['teams'] as $t) : ?>
			<li><strong><?= $h($t['name']) ?></strong><?php if ($t['color_label'] !== '') : ?> <span class="bgx-color">(<?= $h($t['color_label']) ?>)</span><?php endif; ?><?php if ($t['note'] !== '') : ?><span class="bgx-note">: <?= $h($t['note']) ?></span><?php endif; ?></li>
<?php endforeach; ?>
		</ul>
<?php endif; ?>
<?php if ($facts) : ?>
		<dl class="bgx-facts">
<?php foreach ($facts as $f) : ?>
			<dt><?= $h($f[0]) ?></dt><dd><?= $h($f[1]) ?></dd>
<?php endforeach; ?>
		</dl>
<?php endif; ?>
<?php if (!empty($front['restrictions'])) : ?>
		<h2>Allowed and banned</h2>
		<ul class="bgx-list bgx-restrictions">
<?php foreach ($front['restrictions'] as $line) : ?>
			<li><?= $h($line) ?></li>
<?php endforeach; ?>
		</ul>
<?php endif; ?>
<?php if (!empty($front['rules'])) : ?>
		<h2>Rules</h2>
		<ul class="bgx-list bgx-rules">
<?php foreach ($front['rules'] as $line) : ?>
			<li><?= $h($line) ?></li>
<?php endforeach; ?>
		</ul>
<?php endif; ?>
<?php if ($front['zones']) : ?>
		<h2>Places</h2>
		<ul class="bgx-list">
<?php foreach ($front['zones'] as $z) : ?>
			<li><?= $h($z) ?></li>
<?php endforeach; ?>
		</ul>
<?php endif; ?>
<?php if ($front['chants']) : ?>
		<h2>Calls and chants</h2>
		<ul class="bgx-list">
<?php foreach ($front['chants'] as $c) : ?>
			<li><?= $h($c) ?></li>
<?php endforeach; ?>
		</ul>
<?php endif; ?>
<?php if (!empty($front['safety'])) : ?>
		<h2>Before lay on</h2>
		<ul class="bgx-list bgx-safety">
<?php foreach ($front['safety'] as $line) : ?>
			<li><?= $h($line) ?></li>
<?php endforeach; ?>
		</ul>
<?php endif; ?>
<?php if ($Card['Qr'] !== null) : ?>
		<figure class="bgx-qr">
			<img src="<?= $h($Card['Qr']) ?>" width="148" height="148" alt="QR code for the shareable link to this game">
			<figcaption>Scan for the full rules</figcaption>
		</figure>
<?php elseif (!empty($Card['Address'])) : ?>
		<p class="bgx-address">Full rules: <span class="bgx-url"><?= $h($Card['Address']) ?></span></p>
<?php endif; ?>
	</section>

	<section class="bgx-sheet bgx-back" aria-label="Back of the card">
		<h2 class="bgx-backtitle"><?= $h($front['title']) ?>: setup and scoring</h2>
<?php if ($layout !== null) : ?>
		<figure class="bgx-map" id="bgx-map" aria-label="<?= $h('Map: ' . $layout['name']) ?>"><figcaption><?= $h($layout['name']) ?></figcaption></figure>
<?php endif; ?>
<?php if (!empty($Card['Walk'])) : ?>
		<h3>Walk the field</h3>
		<ul class="bgx-checks bgx-walk">
<?php foreach ($Card['Walk'] as $line) : ?>
			<li><span class="bgx-box" aria-hidden="true"></span><?= $h(preg_replace('/^\[ \] /', '', $line)) ?></li>
<?php endforeach; ?>
		</ul>
<?php endif; ?>
<?php if ($back['setup']) : ?>
		<h3>Setup</h3>
		<ul class="bgx-checks">
<?php foreach ($back['setup'] as $line) : ?>
			<li><span class="bgx-box" aria-hidden="true"></span><?= $h($line) ?></li>
<?php endforeach; ?>
		</ul>
<?php endif; ?>
<?php if ($back['props']) : ?>
		<h3>Props</h3>
		<ul class="bgx-checks">
<?php foreach ($back['props'] as $p) : ?>
			<li><span class="bgx-box" aria-hidden="true"></span><?= $h($p['label']) ?><?= $p['quantity'] !== '' ? $h(' (' . $p['quantity'] . ')') : '' ?><?= $p['required'] ? '' : $h(' (optional)') ?><?= $p['substitute'] !== '' ? $h(', or ' . $p['substitute']) : '' ?></li>
<?php endforeach; ?>
		</ul>
<?php endif; ?>
<?php if ($back['staff']) : ?>
		<h3>Reeves and helpers</h3>
		<ul class="bgx-list">
<?php foreach ($back['staff'] as $s) : ?>
			<li><?= $h($s) ?></li>
<?php endforeach; ?>
		</ul>
<?php endif; ?>
		<h3>Score</h3>
		<table class="bgx-grid">
			<thead><tr>
<?php foreach ($grid['columns'] as $c) : ?>
				<th scope="col"><?= $h($c) ?></th>
<?php if ($grid['time_column'] && $grid['columns'][0] !== 'Player') : ?>
				<th scope="col"><?= $h($c . ' time') ?></th>
<?php endif; ?>
<?php endforeach; ?>
<?php if ($grid['time_column'] && $grid['columns'][0] === 'Player') : ?>
				<th scope="col">Time</th>
<?php endif; ?>
			</tr></thead>
			<tbody>
<?php
$cols = count($grid['columns']) * ($grid['time_column'] ? 2 : 1) - ($grid['time_column'] && $grid['columns'][0] === 'Player' ? 1 : 0);
for ($i = 0; $i < $grid['rows']; $i++) : ?>
				<tr><?php for ($c = 0; $c < $cols; $c++) : ?><td></td><?php endfor; ?></tr>
<?php endfor; ?>
			</tbody>
		</table>
	</section>
	</div>
</div>
<script>window.BglCard = <?= json_encode($cardCfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<?php if ($layout !== null) : ?>
<?php foreach (['bgm-core', 'bgm-icons', 'bgm-render'] as $bgmScript) : ?>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-map/<?= $bgmScript ?>.js?v=<?= filemtime(__DIR__ . '/script/battlegame-map/' . $bgmScript . '.js') ?>"></script>
<?php endforeach; ?>
<?php endif; ?>
<script src="<?= HTTP_TEMPLATE ?>default/script/battlegame-x-card.js?v=<?= filemtime(__DIR__ . '/script/battlegame-x-card.js') ?>"></script>
