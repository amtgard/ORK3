<?php
/**
 * BattleGame_field.tpl: one field template, read-only (phase 5). The map is drawn by bgm-render.js from the
 * document in window.BglConfig; everything else on the page is server-rendered and escaped here.
 *
 * Vars from Controller_BattleGame::showField(): $Error, $Field (BattleGameField::get payload, share_slug
 * turned into share_url), $BglConfig.
 */
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$v = static fn(string $rel) => HTTP_TEMPLATE . 'default/' . $rel . '?v=' . filemtime(__DIR__ . '/' . $rel);
?>
<link rel="stylesheet" href="<?= $v('style/reports.css') ?>">
<link rel="stylesheet" href="<?= $v('style/battlegame.css') ?>">
<link rel="stylesheet" media="print" href="<?= HTTP_TEMPLATE ?>default/style/battlegame-print.css?v=<?= filemtime(__DIR__ . '/style/battlegame-print.css') ?>">
<link rel="stylesheet" href="<?= $v('style/battlegame-map.css') ?>">
<div class="rp-root qt-page bgl-root bgm-viewpage">
<?php if (!empty($Error)) : ?>
<?php 	$BglShell = ['title' => 'Field', 'icon' => 'fa-map', 'section' => 'fields', 'exact' => false]; ?>
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-table-area bgl-panel">
		<div class="bgl-error" role="alert"><?= $h($Error) ?></div>
		<p class="bgl-error-next"><a class="bgl-btn" href="<?= UIR ?>BattleGame/fields">Back to the fields</a></p>
	</div>
</div>
<?php return; endif;

$f      = $Field;
$meta   = $f['meta'];
$cat    = $BglConfig['catalog'];
$visLabel = ['private' => 'Only the owner', 'park' => 'Park', 'kingdom' => 'Kingdom', 'public' => 'Everyone'];
$ruleLevel = ['hard' => 'Hard rule', 'soft' => 'Caution', 'info' => 'Info'];
$surface = $meta['surface'] !== 'unset' ? ($cat['FIELD_SURFACES'][$meta['surface']] ?? '') : '';
$env     = $cat['FIELD_ENVIRONMENTS'][$meta['environment']] ?? '';
$isOld   = (int) $f['version'] !== (int) $f['current_version'];
$sizeW   = (int) $f['summary']['grid_w'] * 5;
$sizeH   = (int) $f['summary']['grid_h'] * 5;
$signedIn = (int) ($BglUid ?? 0) > 0;   // the field list is for signed-in players; a share link opens this page for anyone
$BglShell = ['title' => $meta['name'], 'icon' => 'fa-map', 'section' => 'fields',
	'crumbs' => [['Battle games', UIR . 'BattleGame/index'], ['Fields', $signedIn ? UIR . 'BattleGame/fields' : null], [$meta['name'], null]],
	'chips' => [
		['fa-user-pen', $f['owner']['label'], null],
		['fa-eye', ($visLabel[$f['visibility']] ?? '') . ($f['scope_label'] !== '' && $f['visibility'] !== 'public' && $f['visibility'] !== 'private' ? ' (' . $f['scope_label'] . ')' : ''), null],
	],
	'actions' => !empty($f['can_manage']) && !$isOld ? [['fa-pen', 'Edit', UIR . 'BattleGame/fieldedit/' . (int) $f['id']]] : []];
$stats = [
	['fa-ruler-combined', $sizeW . ' × ' . $sizeH . ' ft', 'Size'],
	['fa-draw-polygon', number_format((int) $f['summary']['playable_sqft']) . ' sq ft', 'Playable'],
	['fa-chess-knight', (int) $f['pinned_by'] . ((int) $f['pinned_by'] === 1 ? ' map' : ' maps'), 'Used by'],
	['fa-code-branch', (string) (int) $f['version'], 'Version'],
];
?>
<?php include __DIR__ . '/BattleGame_shell.tpl'; ?>
	<div class="rp-context"><i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i><span>One site as it always looks. Games draw their own maps on top of it.</span></div>
	<article class="bgl-game bgm-fieldpage">
<?php if ($f['status'] === 'removed') : ?>
		<p class="bgl-removed" role="status"><i class="fas fa-ban" aria-hidden="true"></i> Removed. Only ORK admins can see this field.</p>
<?php endif; ?>
<?php if ($isOld) : ?>
		<p class="bgl-hold" role="status">You are looking at version <?= (int) $f['version'] ?>. <a href="<?= UIR ?>BattleGame/field/<?= (int) $f['id'] ?>">Show the current version (<?= (int) $f['current_version'] ?>)</a></p>
<?php endif; ?>
<?php $hold = is_array($f['hold'] ?? null) ? $f['hold'] : null;
if ($hold !== null) :
	$holdWho = $hold['level'] === 'admin' ? 'An ORK admin' : 'An officer of ' . ($hold['scope_label'] !== '' ? $hold['scope_label'] : 'this scope');
	$holdOn  = $hold['at'] ? date('j M Y', strtotime((string) $hold['at'])) : ''; ?>
		<div class="bgl-hold bgl-hold-banner" role="status">
			<p><strong><?= $h($holdWho) ?> unshared this field<?= $holdOn !== '' ? ' on ' . $h($holdOn) : '' ?>.</strong></p>
<?php 	if ($hold['reason'] !== '') : ?>
			<p class="bgl-hold-reason">Reason: <?= $h($hold['reason']) ?></p>
<?php 	endif; ?>
<?php 	if (!empty($f['can_manage'])) : ?>
			<p>It stays private until they release it.</p>
<?php 	endif; ?>
<?php 	if (!empty($f['can_release'])) : ?>
			<div class="bgl-hold-actions"><button type="button" class="bgl-btn" id="bgm-release">Release</button></div>
<?php 	endif; ?>
		</div>
<?php endif; ?>

		<div class="rp-stats-row">
<?php foreach ($stats as [$icon, $value, $label]) : ?>
			<div class="rp-stat-card"><div class="rp-stat-icon"><i class="fas <?= $h($icon) ?>" aria-hidden="true"></i></div><div class="rp-stat-number"><?= $h($value) ?></div><div class="rp-stat-label"><?= $h($label) ?></div></div>
<?php endforeach; ?>
		</div>
		<div class="rp-chart-card bgl-toolcard">
			<div class="bgl-actions">
<?php if (!empty($f['can_clone'])) : ?>
				<button type="button" class="bgl-btn" id="bgm-clone"><i class="fas fa-copy" aria-hidden="true"></i> Clone</button>
<?php endif; ?>
				<button type="button" class="bgl-btn" id="bgm-export"><i class="fas fa-download" aria-hidden="true"></i> Export</button>
<?php if (!empty($f['can_unshare'])) : ?>
				<button type="button" class="bgl-btn" id="bgm-unshare"><i class="fas fa-eye-slash" aria-hidden="true"></i> Unshare</button>
<?php endif; ?>
<?php if (!empty($f['can_link_off'])) : ?>
				<button type="button" class="bgl-btn" id="bgm-link-off-mod" data-tip="Stops the share link working. Only the link changes: the keeper can make a new one and will see your reason."><i class="fas fa-unlink" aria-hidden="true"></i> Turn off link</button>
<?php endif; ?>
<?php if (!empty($f['can_remove'])) : ?>
				<button type="button" class="bgl-btn bgl-btn-danger" id="bgm-remove"><i class="fas fa-ban" aria-hidden="true"></i> Remove</button>
<?php endif; ?>
<?php if (!empty($f['can_restore'])) : ?>
				<button type="button" class="bgl-btn" id="bgm-restore"><i class="fas fa-undo" aria-hidden="true"></i> Restore</button>
<?php endif; ?>
<?php if (!empty($f['can_manage']) && !$isOld) : ?>
				<button type="button" class="bgl-btn bgl-btn-danger bgl-btn-end" id="bgm-delete"><i class="fas fa-trash" aria-hidden="true"></i> Delete</button>
<?php endif; ?>
			</div>
		</div>
		<div class="rp-body">
		<div class="rp-sidebar<?= !empty($f['can_manage']) ? ' rp-sidebar-wide' : '' ?>">
<?php if (!empty($f['can_manage'])) : ?>
		<section class="rp-filter-card bgl-share bgm-share" id="bgm-share">
			<h2 class="rp-filter-card-header"><i class="fas fa-eye" aria-hidden="true"></i> Sharing</h2>
			<div class="rp-filter-card-body">
			<fieldset class="bgl-fieldset"<?= $hold !== null ? ' disabled' : '' ?>>
				<legend class="bgl-sr">Sharing</legend>
				<label class="bgl-field"><span class="bgl-label">Who can see this field</span>
					<select id="bgm-visibility">
<?php foreach ($visLabel as $key => $label) : ?>
<?php if ($key === 'park' && $f['owner']['type'] === 'kingdom' && $f['visibility'] !== 'park') { continue; } /* review n5: a kingdom's field has no park to share with */ ?>
						<option value="<?= $h($key) ?>"<?= $f['visibility'] === $key ? ' selected' : '' ?>><?= $h($label) ?></option>
<?php endforeach; ?>
					</select></label>
				<p class="bgl-muted" id="bgm-visibility-note"><?= $h($f['scope_label']) ?></p>
				<div class="bgm-linkrow">
					<span class="bgl-label">Share link</span>
					<input type="text" id="bgm-link" readonly value="<?= $h($f['share_url'] ?? '') ?>" aria-label="Share link" placeholder="No link yet">
					<button type="button" class="bgl-btn" id="bgm-link-on">Turn on</button>
					<button type="button" class="bgl-btn" id="bgm-link-copy">Copy</button>
					<button type="button" class="bgl-btn" id="bgm-link-new">New link</button>
					<button type="button" class="bgl-btn" id="bgm-link-off">Turn off</button>
				</div>
			</fieldset>
			<p class="bgl-status" id="bgm-share-status" role="status" aria-live="polite"></p>
<?php if ($f['owner']['type'] === 'player') : ?>
			<div class="bgm-transfer" id="bgm-transfer-wrap">
				<label class="bgl-field"><span class="bgl-label">Move to a park or kingdom you officer</span>
					<select id="bgm-transfer-to"></select></label>
				<button type="button" class="bgl-btn" id="bgm-transfer">Move field</button>
			</div>
<?php endif; ?>
			<p><a class="bgl-btn" href="<?= UIR ?>BattleGame/fieldedit/<?= (int) $f['id'] ?>#rules">Edit the site rules</a></p>
			</div>
		</section>
<?php if ($f['versions']) : ?>
		<section class="rp-filter-card">
			<h2 class="rp-filter-card-header"><i class="fas fa-code-branch" aria-hidden="true"></i> Versions</h2>
			<div class="rp-filter-card-body">
			<ul class="bgl-rows">
<?php 	foreach ($f['versions'] as $ver) : ?>
				<li><?php if ((int) $ver['version'] === (int) $f['version']) : ?><strong>Version <?= (int) $ver['version'] ?></strong><?php else : ?><a href="<?= UIR ?>BattleGame/field/<?= (int) $f['id'] ?>&amp;version=<?= (int) $ver['version'] ?>">Version <?= (int) $ver['version'] ?></a><?php endif; ?>
					&middot; <?= $h(date('j M Y', strtotime((string) $ver['created_at']))) ?><?= $ver['change_note'] !== '' ? ' &middot; ' . $h($ver['change_note']) : '' ?><?= (int) $ver['version'] === (int) $f['current_version'] ? ' &middot; current' : '' ?></li>
<?php 	endforeach; ?>
			</ul>
			</div>
		</section>
<?php endif; ?>
<?php endif; ?>

		<section class="rp-filter-card">
			<h2 class="rp-filter-card-header"><i class="fas fa-circle-info" aria-hidden="true"></i> Details</h2>
			<div class="rp-filter-card-body">
			<dl class="bgl-facts">
<?php if ($meta['address'] !== '') : ?><div class="bgl-fact"><dt>Address</dt><dd><?= $h($meta['address']) ?></dd></div><?php endif; ?>
<?php if ($meta['park_name'] !== '') : ?><div class="bgl-fact"><dt>Park</dt><dd><?= $h($meta['park_name']) ?></dd></div><?php endif; ?>
<?php if ($surface !== '') : ?><div class="bgl-fact"><dt>Surface</dt><dd><?= $h($surface) ?></dd></div><?php endif; ?>
				<div class="bgl-fact"><dt>Setting</dt><dd><?= $h($env) ?></dd></div>
				<div class="bgl-fact"><dt>Updated</dt><dd><?= $h(date('j M Y', strtotime((string) $f['updated_at']))) ?></dd></div>
			</dl>
<?php if (!empty($f['parent'])) : ?>
			<p class="bgl-lineage">Copied from <a href="<?= UIR ?>BattleGame/field/<?= (int) $f['parent']['id'] ?>"><?= $h($f['parent']['name']) ?></a></p>
<?php endif; ?>
<?php if ($meta['notes'] !== '') : ?>
			<p class="bgm-notes"><?= nl2br($h($meta['notes'])) ?></p>
<?php endif; ?>
			</div>
		</section>

		</div>
		<div class="rp-table-area">
		<section class="bgm-viewer" aria-label="Map of <?= $h($meta['name']) ?>">
			<div class="bgm-viewbar" role="toolbar" aria-label="Map controls">
				<button type="button" class="bgm-tool" id="bgm-zoom-out" aria-label="Zoom out" data-tip="Zoom out"><i class="fas fa-search-minus" aria-hidden="true"></i></button>
				<button type="button" class="bgm-tool" id="bgm-zoom-in" aria-label="Zoom in" data-tip="Zoom in"><i class="fas fa-search-plus" aria-hidden="true"></i></button>
				<button type="button" class="bgm-tool" id="bgm-fit" aria-label="Fit the field" data-tip="Fit the field"><i class="fas fa-expand" aria-hidden="true"></i><span class="bgm-tool-text">Fit</span></button>
				<span class="bgm-sep"></span>
				<label class="bgm-mini"><input type="checkbox" data-layer="terrain" checked> Terrain</label>
				<label class="bgm-mini"><input type="checkbox" data-layer="features" checked> Features</label>
				<label class="bgm-mini"><input type="checkbox" data-layer="nogo" checked> No-go</label>
				<label class="bgm-mini"><input type="checkbox" data-layer="labels" checked> Labels</label>
				<label class="bgm-mini"><input type="checkbox" data-layer="grid" checked> Grid</label>
			</div>
			<div class="bgm-viewcanvas" id="bgm-view" tabindex="0" role="region" aria-label="Map. Arrow keys pan, plus and minus zoom, zero fits the field.">
				<noscript><p class="bgl-error">The map needs JavaScript.</p></noscript>
			</div>
			<div class="bgm-popup" id="bgm-popup" role="status" hidden></div>
		</section>

		<section class="bgl-section">
			<h2>Legend</h2>
			<ul class="bgm-legend-list" id="bgm-legend"></ul>
		</section>

<?php if ($f['rules']) : ?>
		<section class="bgl-section">
			<h2>Site rules</h2>
			<ul class="bgm-rules">
<?php 	foreach ($f['rules'] as $r) :
		$info = $cat['SITE_RULES'][$r['rule']] ?? null;
		if ($info === null) { continue; }
		$bits = [$info[0]];
		if ($info[2] === 'int' && $r['value_int'] !== null) { $bits[0] .= ' ' . (int) $r['value_int']; }
		if ($info[2] === 'text' && $r['value_text'] !== '') { $bits[0] .= ': ' . $r['value_text']; }
		if ($r['note'] !== '') { $bits[] = $r['note']; } ?>
				<li class="bgm-rule bgm-rule-<?= $h($info[1]) ?>"><span class="bgm-badge bgm-badge-<?= $h($info[1]) ?>"><?= $h($ruleLevel[$info[1]] ?? '') ?></span> <?= $h(implode(' · ', $bits)) ?></li>
<?php 	endforeach; ?>
			</ul>
		</section>
<?php endif; ?>

<?php if (!empty($f['can_manage']) || !empty($f['can_moderate']) || !empty($f['can_release']) || !empty($f['can_remove']) || !empty($f['can_restore'])) : ?>
		<details class="bgl-history" id="bgm-history">
			<summary>History</summary>
			<ul class="bgl-history-list" id="bgm-history-list" aria-live="polite"></ul>
		</details>
<?php endif; ?>
		</div>
		</div>
	</article>
</div>
<script>window.BglConfig = <?= json_encode($BglConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= $v('script/battlegame-map/bgm-core.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-icons.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-render.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-dialog.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-tools.js') ?>"></script>
<script src="<?= $v('script/battlegame-map/bgm-export.js') ?>"></script>
<script src="<?= $v('script/battlegame-field-view.js') ?>"></script>
