<?php
/*
 * The player's own "My Regalia Sizes" page. Everyone else gets
 * Regalia_sheet.tpl at the same address. Data from Controller_Regalia::profile.
 *
 * One editor (#rg-editor) serves the guide, the drawing and the phone list:
 * regalia-sizes.js moves it, and holds the values, drafts and which measurement
 * is open. An owner with no measurements is first shown the introduction
 * (#rg-intro). #rg-page[data-mode] is 'guide' (the three starter sizes) or
 * 'page'. The numbered list holds every
 * value and is the path for screen readers; the drawings are hidden from them.
 * Jobs are never mentioned, except in the paragraph every player reads.
 *
 * Everything user-supplied (names, values) is escaped here and in the scripts.
 */
$h = fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$rgV = fn (string $file): string => HTTP_TEMPLATE . 'revised-frontend/' . $file . '?v=' . filemtime(__DIR__ . '/' . $file);
?>
<link rel="stylesheet" href="<?= $rgV('style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/../default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= $rgV('style/regalia.css') ?>">
<?php if (!empty($Error) || empty($Regalia)): ?>
<div class="rg-page">
	<div class="rg-refusal" role="alert">
		<i class="fas <?= empty($Retry) ? 'fa-lock' : 'fa-exclamation-circle' ?>" aria-hidden="true"></i>
		<p><?= $h(!empty($Error) ? $Error : 'This regalia profile could not be shown.') ?></p>
		<?php if (!empty($Retry)): ?><a class="rg-btn rg-btn-primary" href="">Try again</a><?php endif; ?>
	</div>
</div>
<?php return; endif; ?>
<?php
require_once __DIR__ . '/_regalia_figure.tpl';
$rgPlayer = $Regalia['Player'];
$rgPid = (int) $rgPlayer['MundaneId'];
$rgUnit = $Regalia['Unit'] === 'cm' ? 'cm' : 'in';
$rgOtherUnit = $rgUnit === 'in' ? 'cm' : 'in';
$rgValues = $Regalia['Values'];
$rgShape = $Regalia['Silhouette'];
$rgChosen = array_map(static fn (array $v): string => (string) $v['Value'], $rgValues);
$rgKeys = array_keys($Measures);
$rgNew = array_intersect_key($rgValues, $Measures) === [];
$rgReady = count(array_filter($Regalia['Readiness'], static fn (array $r): bool => $r['State'] === 'ready'));
$rgName = static fn (string $piece): string => $Pieces[$piece]['name'] ?? $Pieces[$piece]['label'];
$rgState = static fn (array $r): string => ['ready' => ', ready', 'fits_anyone' => ': no sizes needed'][$r['State']] ?? ': ' . count($r['Missing']) . ' more';
$rgGroups = ['head' => 'Head', 'upper' => 'Neck and shoulders', 'body' => 'Body', 'down' => 'From the shoulder down', 'arm' => 'Arms and hands', 'leg' => 'Legs', 'extra' => 'For a closer fit'];
// Number 12 is the only one no piece needs, so it goes last.
$rgGroupOf = static fn (string $key): string => $key === 'shoulder_waist' ? 'extra' : $Measures[$key]['group'];
$rgSwatches = [
    'black' => '#1c1c1e', 'grey' => '#8a8f98', 'white' => '#ffffff', 'brown' => '#7b4a24', 'red' => '#c0242b', 'orange' => '#e8772e',
    'yellow' => '#e6b422', 'green' => '#2f7d3b', 'teal' => '#12807f', 'blue' => '#2456b8', 'purple' => '#6d3a9c', 'pink' => '#e58bb0',
];
$rgLimbs = ['arm_bent', 'hand', 'leg'];
// SPEC 8.1: word for word.
$rgNotice = 'By entering measurements into this tool, you grant officers in your park and kingdom permission to see this information. '
    . 'If your measurements are needed for creation of any regalia, you also grant those officers permission to share this information with relevant crafters.';
$rgHelper = ['yes' => 'You need a helper for this one.', 'eases' => 'A helper makes this one easier.', 'no' => ''];
$rgData = [
    'unit' => $rgUnit,
    'silhouette' => $rgShape,
    'values' => (object) $rgValues,
    'readiness' => $Regalia['Readiness'],
    'next' => $Regalia['Next'],
    'stale' => $Regalia['Stale'],
    'starter' => $Starter,
    'measures' => array_map(static fn (array $m): array => ['label' => $m['label'], 'short' => $m['short'], 'how' => $m['how'], 'helper' => $rgHelper[$m['helper']] ?? '', 'view' => $m['view']], $Measures),
    'pieces' => array_map(static fn (array $p): array => ['name' => $p['name'] ?? $p['label'], 'common' => isset($p['common']), 'sets' => $p['sets'], 'nice' => $p['nice'] ?? [], 'choices' => $p['choices'] ?? []], $Pieces),
    'choices' => array_map(static fn (array $f): array => ['label' => $f['label'], 'options' => $f['options']], array_filter($Fields, static fn (array $f): bool => $f['kind'] === 'choice')),
    'maxColors' => $Fields['fav_colors']['max'],
];
?>
<div class="rg-page rg-own rp-root" id="rg-page"
	data-uir="<?= $h(UIR) ?>"
	data-player="<?= $rgPid ?>"
	data-kingdom="<?= (int) ($rgPlayer['KingdomId'] ?? 0) ?>"
	data-mode="page">

	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-ruler rp-header-icon" aria-hidden="true"></i>
				<h1 class="rp-header-title">My Regalia Sizes</h1><button type="button" class="orkdoc-help-btn rg-noprint" data-tip="Learn more about Regalia Preferences in the ORK help library." aria-label="Learn more about Regalia Preferences in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('regalia-preferences')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button>
			</div>
			<div class="rp-header-scope">
				<a class="rp-scope-chip" href="<?= UIR ?>Player/profile/<?= $rgPid ?>"><i class="fas fa-user" aria-hidden="true"></i> <?= $h($rgPlayer['Persona']) ?></a>
			</div>
		</div>
		<div class="rp-header-actions">
			<a class="rp-btn-ghost rg-back" href="<?= UIR ?>Player/profile/<?= $rgPid ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to profile</a>
			<?php if (!empty($HasWork)): ?><a class="rp-btn-ghost" href="<?= UIR ?>Regalia/work"><i class="fas fa-scissors" aria-hidden="true"></i> Regalia work</a><?php endif; ?>
			<?php foreach ($Desks ?? [] as $rgDesk): ?><a class="rp-btn-ghost" href="<?= UIR ?>Regalia/desk/kingdom/<?= (int) $rgDesk ?>"><i class="fas fa-clipboard-list" aria-hidden="true"></i> Regalia Desk</a><?php endforeach; ?>
			<button type="button" class="rp-btn-ghost" id="rg-print"><i class="fas fa-print" aria-hidden="true"></i> Print</button>
		</div>
	</div>
	<div class="rp-context rg-noprint">
		<i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i>
		<span>Sizes and style for the people who make your regalia.</span>
	</div>

	<p class="rg-sr" id="rg-status" role="status" aria-live="polite"></p>

	<?php if ($rgNew): ?>
	<div class="rg-intro-overlay" id="rg-intro" hidden>
		<div class="rg-intro" role="dialog" aria-modal="true" aria-labelledby="rg-intro-h" tabindex="-1">
			<div class="rg-intro-head">
				<h2 class="rg-h" id="rg-intro-h">My Regalia Sizes</h2>
				<button type="button" class="rg-intro-close" id="rg-intro-close" aria-label="Close"><i class="fas fa-times" aria-hidden="true"></i></button>
			</div>
			<div class="rg-intro-body">
				<p>Record your sizes once, and whoever makes your regalia can get the fit right. You will need a soft tape measure, or string and a ruler.</p>
				<p><strong>Three sizes are enough for a circlet, a hood and a sash.</strong></p>
				<p class="rg-notice rg-intro-notice"><?= $h($rgNotice) ?></p>
				<div data-slot="units-start"></div>
				<div class="rg-start-actions">
					<button type="button" class="rg-btn rg-btn-primary rg-btn-big" id="rg-start">Start measuring</button>
					<button type="button" class="rg-link" id="rg-show-list">Show me the full list</button>
					<button type="button" class="rg-link" id="rg-intro-later">Not now</button>
				</div>
			</div>
		</div>
	</div>
	<?php endif; ?>

	<section class="rg-card rg-finish" id="rg-finish" aria-labelledby="rg-finish-h" hidden>
		<h2 class="rg-h" id="rg-finish-h" tabindex="-1"></h2>
		<p id="rg-finish-ready"></p>
		<p id="rg-finish-next"></p>
		<div class="rg-start-actions">
			<button type="button" class="rg-btn rg-btn-primary" id="rg-finish-add">Add it</button>
			<button type="button" class="rg-btn rg-btn-ghost" id="rg-finish-colors">Choose colors</button>
			<button type="button" class="rg-link" id="rg-finish-done">Finish for now</button>
		</div>
	</section>

	<section class="rg-stale" id="rg-stale"<?= $Regalia['Stale'] ? '' : ' hidden' ?> aria-label="Old sizes">
		<p>Some sizes are over a year old. Still right?</p>
		<span class="rg-row-actions">
			<button type="button" class="rg-btn rg-btn-small rg-btn-primary" id="rg-stale-yes">Yes, all still right</button>
			<button type="button" class="rg-btn rg-btn-small rg-btn-ghost" id="rg-stale-check">Check them</button>
		</span>
	</section>

	<section class="rg-card rg-shelf" id="rg-shelf" aria-labelledby="rg-shelf-h">
		<div class="rg-shelf-top">
			<h2 class="rg-h" id="rg-shelf-h">What a maker could make now</h2>
			<button type="button" class="rg-shelf-toggle" id="rg-shelf-toggle" aria-expanded="false" aria-controls="rg-shelf-body"><span data-ready-count><?= $rgReady ?> ready</span> <i class="fas fa-chevron-down" aria-hidden="true"></i></button>
			<span class="rg-shelf-count" data-ready-count><?= $rgReady ?> ready</span>
		</div>
		<div class="rg-shelf-body" id="rg-shelf-body">
			<ul class="rg-chips" id="rg-ready">
			<?php foreach ([true, false] as $rgCommon): foreach ($Regalia['Readiness'] as $rgPiece => $rgR): if (isset($Pieces[$rgPiece]['common']) !== $rgCommon) { continue; } ?>
				<li<?= $rgCommon ? '' : ' class="rg-uncommon"' ?>><button type="button" class="rg-chip" data-piece="<?= $h($rgPiece) ?>" data-state="<?= $h($rgR['State']) ?>" aria-pressed="false"><i class="fas fa-check" aria-hidden="true"></i><span><strong><?= $h($rgName($rgPiece)) ?></strong><span class="rg-chip-state"><?= $h($rgState($rgR)) ?></span></span></button></li>
			<?php endforeach; endforeach; ?>
			</ul>
			<button type="button" class="rg-link" id="rg-shelf-all" aria-expanded="false" aria-controls="rg-ready">Show all <?= count($Pieces) ?> pieces</button>
		</div>
		<p class="rg-hint">This is about sizes only. It does not mean anything is planned.</p>
		<div data-slot="nudge-shelf"><p class="rg-nudge" id="rg-nudge" hidden><span></span> <button type="button" class="rg-link" id="rg-nudge-add">Add it</button></p></div>
	</section>

	<div data-slot="notice-page">
		<details class="rg-notice" id="rg-notice">
			<summary><strong>About This Tool:</strong> fit and privacy</summary>
			<p><?= $h($rgNotice) ?></p>
			<p>Amtgard acknowledges that regalia may fit differently on different body types, including limb differences, users of mobility devices, etc. Please enter the best approximation of measurements as necessary and specify any special handling in the notes. Please do not enter private health information into the ORK.</p>
		</details>
	</div>

	<section class="rg-card rg-measure" id="rg-measure" aria-labelledby="rg-sizes-h">
		<div class="rg-measure-top">
			<h2 class="rg-h" id="rg-sizes-h">Measurements</h2>
			<div data-slot="units-page">
				<fieldset class="rg-units" id="rg-units">
					<legend>Measure in</legend>
					<div class="rg-seg">
						<input type="radio" name="rg-unit" id="rg-unit-in" value="in"<?= $rgUnit === 'in' ? ' checked' : '' ?>><label for="rg-unit-in">inches</label>
						<input type="radio" name="rg-unit" id="rg-unit-cm" value="cm"<?= $rgUnit === 'cm' ? ' checked' : '' ?>><label for="rg-unit-cm">centimetres</label>
					</div>
				</fieldset>
			</div>
		</div>

		<div class="rg-guide-head"><p id="rg-guide-step"></p><button type="button" class="rg-link" id="rg-guide-leave">Show me the full list</button></div>

		<div class="rg-filter" id="rg-filter" hidden>
			<p><strong id="rg-filter-name"></strong> <span id="rg-filter-text"></span></p>
			<button type="button" class="rg-btn rg-btn-small rg-btn-ghost" id="rg-filter-clear"><i class="fas fa-times" aria-hidden="true"></i> Show all measurements</button>
		</div>

		<div class="rg-layout" id="rg-layout">
			<div class="rg-stage" id="rg-stage">
				<div class="rg-stage-card" data-slot="editor-stage">
					<form class="rg-editor" id="rg-editor" novalidate hidden>
						<div class="rg-ed-head">
							<span class="rg-num" id="rg-ed-num" aria-hidden="true"></span>
							<label for="rg-ed-input" id="rg-ed-label"></label>
							<span class="rg-ed-state" id="rg-ed-state"></span>
						</div>
						<div class="rg-ed-body">
							<div class="rg-ed-draw" data-slot="figure-row"></div>
							<div class="rg-ed-how"><p id="rg-ed-how"></p><p class="rg-ed-helper" id="rg-ed-helper"></p></div>
						</div>
						<div class="rg-ed-entry">
							<span class="rg-ed-boxes">
								<input type="text" class="rg-input rg-length" id="rg-ed-input" inputmode="decimal" autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="done" aria-describedby="rg-ed-how rg-ed-msg">
								<input type="text" class="rg-input rg-length" id="rg-ed-frac" aria-label="Fraction of an inch" autocomplete="off" spellcheck="false" enterkeyhint="done" aria-describedby="rg-ed-msg" hidden>
							</span>
							<span class="rg-unit" id="rg-ed-unit"></span>
							<button type="submit" class="rg-btn rg-btn-primary" id="rg-ed-save">Save</button>
						</div>
						<div class="rg-frac-row" id="rg-ed-frac-row">
							<span class="rg-unit" aria-hidden="true">+</span>
							<div class="rg-fracs" id="rg-ed-fracs" role="group" aria-label="Add a fraction">
								<?php foreach (['1/8', '1/4', '3/8', '1/2', '5/8', '3/4', '7/8'] as $rgN => $rgFrac): ?><button type="button" data-eighths="<?= $rgN + 1 ?>" aria-pressed="false"><?= $rgFrac ?></button><?php endforeach; ?>
							</div>
							<span class="rg-unit" aria-hidden="true">in.</span>
						</div>
						<p class="rg-ed-read" id="rg-ed-read"></p>
						<div class="rg-ed-msg" id="rg-ed-msg"></div>
						<div class="rg-ed-more" id="rg-ed-more">
							<button type="button" class="rg-btn rg-btn-small rg-btn-ghost" id="rg-ed-same">Still right</button>
							<button type="button" class="rg-btn rg-btn-small rg-btn-ghost" id="rg-ed-remove">Remove</button>
							<button type="button" class="rg-btn rg-btn-small rg-btn-ghost" id="rg-ed-skip">Skip</button>
							<button type="button" class="rg-btn rg-btn-small rg-btn-ghost" id="rg-ed-clear">Clear</button>
						</div>
						<div class="rg-ed-help">
							<details><summary>No tape?</summary><p>Use string, mark where it meets, then lay it on a ruler.</p></details>
							<details><summary>Cannot measure this?</summary><p>Skip it, or say what works in the <a href="#rg-s-general_notes" id="rg-ed-notes">notes</a>.</p></details>
						</div>
						<div data-slot="shape-row"></div>
					</form>
					<p class="rg-stage-empty" id="rg-stage-empty">Pick a number on the drawing or in the list.</p>
				</div>
				<div class="rg-stage-fig" data-slot="figure-stage">
					<div class="rg-drawing" id="rg-drawing" aria-hidden="true">
						<div class="rg-drawing-views">
							<?php
                            // Every silhouette's head and body; the arm, hand and leg once.
                            echo rg_figure($rgKeys, $rgShape, $rgChosen);
foreach (array_keys($Silhouettes) as $rgOther) {
    if ($rgOther !== $rgShape) {
        echo rg_figure(array_values(array_filter($rgKeys, static fn (string $k): bool => !in_array($Measures[$k]['view'], $rgLimbs, true))), $rgOther, $rgChosen);
    }
}
?>
						</div>
						<p class="rg-drawing-cap"><span id="rg-drawing-view"></span> <span class="rg-drawing-key">Dashed: behind.</span></p>
					</div>
				</div>
				<div class="rg-stage-shape" data-slot="shape-stage">
					<details class="rg-shape" id="rg-shape">
						<summary>Change the drawing</summary>
						<fieldset>
							<legend class="rg-hint">This changes only the drawing, never a size.</legend>
							<div class="rg-seg">
								<?php foreach ($Silhouettes as $rgOk => $rgOl): ?><input type="radio" name="rg-shape" id="rg-shape-<?= $h($rgOk) ?>" value="<?= $h($rgOk) ?>"<?= $rgOk === $rgShape ? ' checked' : '' ?>><label for="rg-shape-<?= $h($rgOk) ?>"><?= $h($rgOl) ?></label><?php endforeach; ?>
							</div>
						</fieldset>
					</details>
				</div>
			</div>

			<div class="rg-index" id="rg-index">
			<?php foreach ($rgGroups as $rgG => $rgGl): ?>
				<div class="rg-group">
					<h3><?= $h($rgGl) ?></h3>
					<ul class="rg-list">
					<?php foreach ($Measures as $rgKey => $rgM): if ($rgGroupOf($rgKey) !== $rgG) { continue; } $rgVal = $rgValues[$rgKey] ?? null; ?>
						<li class="rg-item<?= $rgVal === null ? '' : ' is-given' ?>" data-measure="<?= $h($rgKey) ?>">
							<button type="button" class="rg-row-btn" aria-expanded="false" aria-controls="rg-editor">
								<span class="rg-num"><?= array_search($rgKey, $rgKeys, true) + 1 ?></span>
								<span class="rg-row-label"><?= $h($rgM['label']) ?><span class="rg-row-tag"><?= in_array($rgKey, $Regalia['Stale'], true) ? 'Last checked ' . $h(date('M Y', (int) strtotime($rgVal['CheckedAt']))) : '' ?></span></span>
								<span class="rg-value"><?php if ($rgVal === null): ?><span class="rg-empty">Add</span><?php else: ?><strong><?= $h($rgVal['Value'] . ' ' . $rgUnit) ?></strong> <span class="rg-other-unit"><?= $h($rgVal['Other'] . ' ' . $rgOtherUnit) ?></span><?php endif; ?></span>
							</button>
							<p class="rg-print-how"><?= $h($rgM['how']) ?></p>
							<div class="rg-row-slot" data-slot="editor-row"></div>
						</li>
					<?php endforeach; ?>
					</ul>
				</div>
			<?php endforeach; ?>
			</div>
		</div>
		<div class="rg-result" id="rg-result" hidden><p id="rg-result-text"></p><div data-slot="nudge-result"></div></div>
		<div class="rg-piece-choices" id="rg-piece-choices" hidden></div>
		<div class="rg-print-figs" id="rg-print-figs" aria-hidden="true"></div>
		<p class="rg-print-foot">Keep this card and enter the numbers yourself. Do not hand it in.</p>
	</section>

	<section class="rg-card rg-style" id="rg-style" aria-labelledby="rg-style-h">
		<div class="rg-style-top"><h2 class="rg-h" id="rg-style-h" tabindex="-1">Style</h2><span class="rg-saved" id="rg-style-saved"></span></div>
		<div class="rg-inline-msg" id="rg-style-msg"></div>
		<?php foreach (array_filter($Fields, static fn (array $f): bool => $f['kind'] === 'multi') as $rgKey => $rgF): $rgOn = explode(',', $rgChosen[$rgKey] ?? ''); ?>
		<div class="rg-pick" role="group" aria-labelledby="rg-p-<?= $h($rgKey) ?>" data-field="<?= $h($rgKey) ?>">
			<h3 id="rg-p-<?= $h($rgKey) ?>"><?= $h($rgF['label']) ?></h3>
			<p class="rg-hint"><?= $rgKey === 'avoid_materials' ? 'You do not need to say why.' : 'Up to ' . (int) $rgF['max'] . '.' ?></p>
			<div class="rg-pick-opts">
			<?php foreach ($rgF['options'] as $rgOk => $rgOl): ?>
				<button type="button" class="rg-opt" data-option="<?= $h($rgOk) ?>" aria-pressed="<?= in_array($rgOk, $rgOn, true) ? 'true' : 'false' ?>"><?php if ($rgKey !== 'avoid_materials'): ?><span class="rg-swatch" style="background:<?= $h($rgSwatches[$rgOk] ?? 'transparent') ?>"></span><?php endif; ?><?= $h($rgOl) ?><i class="fas fa-check" aria-hidden="true"></i></button>
			<?php endforeach; ?>
			</div>
		</div>
		<?php endforeach; ?>
		<div class="rg-pick">
			<h3><label for="rg-s-general_notes"><?= $h($Fields['general_notes']['label']) ?></label></h3>
			<p class="rg-hint" id="rg-notes-hint">Fit, symbols, anything else. Please leave out private health information.</p>
			<?php // The parser drops one newline right after <textarea>; this one, not the value's. ?>
			<textarea id="rg-s-general_notes" class="rg-input" rows="3" maxlength="<?= (int) $MaxTextChars ?>" aria-describedby="rg-notes-hint rg-notes-msg"><?= "\n" . $h($rgChosen['general_notes'] ?? '') ?></textarea>
			<div class="rg-inline-msg" id="rg-notes-msg"></div>
		</div>
	</section>

	<section class="rg-card rg-who" id="rg-who" aria-labelledby="rg-who-h">
		<h2 class="rg-h" id="rg-who-h">Who can see this</h2>
		<dl class="rg-who-list">
			<div><dt>Always</dt><dd>Officers of your park and kingdom, and your kingdom's regalia coordinators. They can see everything here.</dd></div>
			<div><dt>For a job</dt><dd>Someone making a piece for you can see only the sizes that piece uses, plus your colors, materials and notes. It ends when the piece is done, or after six months. We do not list these people here, so a surprise can stay a surprise.</dd></div>
			<div><dt>Makers you picked</dt><dd>
				They can see everything here until you remove them.
				<ul class="rg-makers" id="rg-makers">
					<?php foreach ($Makers as $rgM): ?>
					<li class="rg-maker" data-maker-id="<?= (int) $rgM['MundaneId'] ?>">
						<a href="<?= UIR ?>Player/profile/<?= (int) $rgM['MundaneId'] ?>"><?= $h($rgM['Persona']) ?></a>
						<span class="rg-row-actions"><button type="button" class="rg-btn rg-btn-small rg-btn-ghost rg-maker-remove">Remove</button></span>
					</li>
					<?php endforeach; ?>
				</ul>
				<div class="rg-add">
					<label for="rg-maker-search">Add a maker</label>
					<div class="rg-add-row">
						<div class="rg-ac">
							<input type="text" id="rg-maker-search" class="rg-search" placeholder="Search any player by name" autocomplete="off">
							<input type="hidden" id="rg-maker-id" value="">
							<div class="kn-ac-results" id="rg-maker-results" role="listbox"></div>
						</div>
						<span class="rg-row-actions"><button type="button" class="rg-btn rg-btn-ghost" id="rg-maker-add" disabled>Add maker</button></span>
					</div>
					<div class="rg-inline-msg" id="rg-maker-msg" role="status"></div>
				</div>
			</dd></div>
			<div><dt>Never</dt><dd>Other players, search engines or public pages.</dd></div>
		</dl>
		<div class="rg-clear-all"<?= $rgValues ? '' : ' hidden' ?> id="rg-clear-all"><span class="rg-row-actions"><button type="button" class="rg-btn rg-btn-ghost" id="rg-clear-btn">Remove all my sizes</button></span><div class="rg-inline-msg" id="rg-clear-msg" role="status"></div></div>
	</section>

	<label class="rg-remind"><input type="checkbox" id="rg-no-reminders"<?= $Regalia['NoReminders'] ? ' checked' : '' ?>> Do not send me reminders about sizes</label>

	<div class="rg-toast" id="rg-toast" role="status" aria-live="polite" hidden></div>
</div>
<script type="application/json" id="rg-data"><?= json_encode($rgData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="<?= $rgV('script/regalia.js') ?>"></script>
<script src="<?= $rgV('script/regalia-sizes.js') ?>"></script>
