<?php
/*
 * The player's own "My Regalia Sizes" page: a numbered list of measurements,
 * each saved on its own, then style, what the sizes on file are enough for and
 * who can see them. Everyone else gets Regalia_sheet.tpl. Data from
 * Controller_Regalia::profile.
 *
 * Everything user-supplied (names, values) is escaped here and in regalia.js.
 */
$h = fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$rgCssV = filemtime(__DIR__ . '/style/regalia.css');
$rgJsV = filemtime(__DIR__ . '/script/regalia.js');
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(__DIR__ . '/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/regalia.css?v=<?= $rgCssV ?>">
<?php if (!empty($Error) || empty($Regalia)): ?>
<div class="rg-page">
	<div class="rg-refusal" role="alert">
		<i class="fas fa-lock" aria-hidden="true"></i>
		<p><?= $h(!empty($Error) ? $Error : 'This regalia profile could not be shown.') ?></p>
	</div>
</div>
<?php return; endif; ?>
<?php
$rgPlayer = $Regalia['Player'];
$rgPid = (int) $rgPlayer['MundaneId'];
$rgUnit = $Regalia['Unit'] === 'cm' ? 'cm' : 'in';
$rgValues = $Regalia['Values'];
$rgVal = fn (string $key): string => isset($rgValues[$key]) ? (string) $rgValues[$key]['Value'] : '';
$rgShown = function (string $key) use ($rgValues, $rgUnit, $h): string {
    if (!isset($rgValues[$key])) {
        return '<span class="rg-empty">Not given</span>';
    }
    return '<strong>' . $h($rgValues[$key]['Value'] . ' ' . $rgUnit) . '</strong> <span class="rg-other-unit">('
        . $h($rgValues[$key]['Other'] . ' ' . ($rgUnit === 'in' ? 'cm' : 'in')) . ')</span>';
};
$rgShorts = array_map(static fn (array $m): string => $m['short'], $Measures);
$rgNotice = 'Amtgard acknowledges that regalia may fit differently on different body types, including limb differences, users of mobility devices, etc. Please enter the best approximation of measurements as necessary and specify any special handling in the notes. Please do not enter private health information into the ORK.';
?>
<div class="rg-page" id="rg-page"
	data-uir="<?= $h(UIR) ?>"
	data-player="<?= $rgPid ?>"
	data-kingdom="<?= (int) ($rgPlayer['KingdomId'] ?? 0) ?>"
	data-unit="<?= $h($rgUnit) ?>"
	data-shorts="<?= $h(json_encode($rgShorts)) ?>">

	<header class="rg-head">
		<div class="rg-head-text">
			<a class="rg-back" href="<?= UIR ?>Player/profile/<?= $rgPid ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to profile</a>
			<div class="rg-eyebrow">My Regalia Sizes</div>
			<h1 class="rg-title"><?= $h($rgPlayer['Persona']) ?></h1>
			<p class="rg-lede">Measurements and style for the people who make your regalia. Everything here is optional, and you can change it at any time.</p>
		</div>
		<div class="rg-head-actions">
			<a class="rg-btn rg-btn-ghost" href="<?= UIR ?>Regalia/work"><i class="fas fa-scissors" aria-hidden="true"></i> My regalia work</a>
		</div>
	</header>

	<div class="rg-notice" role="note"><?= $h($rgNotice) ?></div>

	<section class="rg-card" aria-labelledby="rg-sizes-h">
		<h2 class="rg-h" id="rg-sizes-h">Measurements</h2>
		<fieldset class="rg-units">
			<legend class="rg-sfield-label">Measure in</legend>
			<div class="rg-seg">
				<input type="radio" name="rg-unit" id="rg-unit-in" value="in"<?= $rgUnit === 'in' ? ' checked' : '' ?>><label for="rg-unit-in">Inches</label>
				<input type="radio" name="rg-unit" id="rg-unit-cm" value="cm"<?= $rgUnit === 'cm' ? ' checked' : '' ?>><label for="rg-unit-cm">Centimetres</label>
			</div>
		</fieldset>
		<ol class="rg-list">
		<?php $rgN = 0; foreach ($Measures as $rgKey => $rgM): $rgN++; $rgId = 'rg-f-' . $rgKey; ?>
			<li class="rg-item" data-measure="<?= $h($rgKey) ?>">
				<form class="rg-row" data-key="<?= $h($rgKey) ?>" data-kind="length" data-orig="<?= $h($rgVal($rgKey)) ?>" novalidate>
					<div class="rg-row-head">
						<span class="rg-num"><?= $rgN ?></span>
						<label for="<?= $h($rgId) ?>"><?= $h($rgM['label']) ?></label>
						<span class="rg-value" data-shown="<?= $h($rgKey) ?>"><?= $rgShown($rgKey) ?></span>
					</div>
					<p class="rg-hint" id="<?= $h($rgId) ?>-how"><?= $h($rgM['how']) ?></p>
					<div class="rg-row-controls">
						<input type="text" id="<?= $h($rgId) ?>" class="rg-input rg-length" value="<?= $h($rgVal($rgKey)) ?>" autocomplete="off" spellcheck="false" aria-describedby="<?= $h($rgId) ?>-how">
						<span class="rg-unit"><?= $rgUnit ?></span>
						<button type="submit" class="rg-btn rg-btn-primary rg-btn-small">Save</button>
					</div>
					<div class="rg-row-msg" role="status"></div>
				</form>
			</li>
		<?php endforeach; ?>
		</ol>
	</section>

	<section class="rg-card" aria-labelledby="rg-style-h">
		<h2 class="rg-h" id="rg-style-h">Style</h2>
		<p class="rg-hint">Colors, materials and the look you like.</p>
		<div class="rg-sfields rg-sfields-2">
		<?php foreach ($Fields as $rgKey => $rgF): if ($rgF['kind'] === 'length') { continue; } $rgId = 'rg-s-' . $rgKey; $rgCur = $rgVal($rgKey); ?>
			<form class="rg-row rg-sfield<?= $rgF['kind'] === 'text' ? ' rg-sfield-wide' : '' ?>" data-key="<?= $h($rgKey) ?>" data-kind="<?= $h($rgF['kind']) ?>" data-orig="<?= $h($rgCur) ?>" novalidate>
				<?php if ($rgF['kind'] === 'multi'): $rgOn = explode(',', $rgCur); ?>
					<fieldset>
						<legend class="rg-sfield-label"><?= $h($rgF['label']) ?></legend>
						<div class="rg-checks">
						<?php foreach ($rgF['options'] as $rgOk => $rgOl): ?>
							<label class="rg-check"><input type="checkbox" value="<?= $h($rgOk) ?>"<?= in_array($rgOk, $rgOn, true) ? ' checked' : '' ?>> <?= $h($rgOl) ?></label>
						<?php endforeach; ?>
						</div>
					</fieldset>
				<?php else: ?>
					<label class="rg-sfield-label" for="<?= $h($rgId) ?>"><?= $h($rgF['label']) ?></label>
					<?php if ($rgF['kind'] === 'choice'): ?>
						<select id="<?= $h($rgId) ?>" class="rg-input">
							<option value="">No preference</option>
							<?php foreach ($rgF['options'] as $rgOk => $rgOl): ?><option value="<?= $h($rgOk) ?>"<?= (string) $rgOk === $rgCur ? ' selected' : '' ?>><?= $h($rgOl) ?></option><?php endforeach; ?>
						</select>
					<?php else: // The parser drops one newline right after <textarea>; this one, not the value's. ?>
						<textarea id="<?= $h($rgId) ?>" class="rg-input" rows="3" maxlength="<?= (int) $MaxTextChars ?>"><?= "\n" . $h($rgCur) ?></textarea>
					<?php endif; ?>
				<?php endif; ?>
				<div class="rg-row-controls"><button type="submit" class="rg-btn rg-btn-primary rg-btn-small">Save</button></div>
				<div class="rg-row-msg" role="status"></div>
			</form>
		<?php endforeach; ?>
		</div>
	</section>

	<section class="rg-card" aria-labelledby="rg-ready-h">
		<h2 class="rg-h" id="rg-ready-h">What a maker could make now</h2>
		<p class="rg-hint">This is about sizes only. It does not mean anything is planned.</p>
		<p class="rg-inline-msg" id="rg-status" role="status" aria-live="polite"></p>
		<ul class="rg-ready" id="rg-ready">
		<?php foreach ($Regalia['Readiness'] as $rgPiece => $rgR): ?>
			<li data-piece="<?= $h($rgPiece) ?>" data-state="<?= $h($rgR['State']) ?>" data-name="<?= $h($Pieces[$rgPiece]['name'] ?? $Pieces[$rgPiece]['label']) ?>">
				<strong><?= $h($Pieces[$rgPiece]['name'] ?? $Pieces[$rgPiece]['label']) ?></strong>
				<span><?= $h($rgR['State'] === 'missing' ? 'Missing: ' . implode(', ', array_map(static fn (string $k): string => mb_strtolower($rgShorts[$k], 'UTF-8'), $rgR['Missing'])) : ($rgR['State'] === 'ready' ? 'Ready' : 'No sizes needed')) ?></span>
			</li>
		<?php endforeach; ?>
		</ul>
	</section>

	<?php if (isset($Makers)): ?>
	<section class="rg-card rg-who" aria-labelledby="rg-who-h">
		<h2 class="rg-h" id="rg-who-h"><i class="fas fa-eye" aria-hidden="true"></i> Who can see this</h2>
		<p>Your park and kingdom officers, your kingdom's regalia coordinators, and a maker with a job for you can see this. You can also let other makers see everything here; only you can change this list.</p>
		<ul class="rg-makers" id="rg-makers">
			<?php foreach ($Makers as $rgM): ?>
			<li class="rg-maker" data-maker-id="<?= (int) $rgM['MundaneId'] ?>">
				<a href="<?= UIR ?>Player/profile/<?= (int) $rgM['MundaneId'] ?>"><?= $h($rgM['Persona']) ?></a>
				<span class="rg-row-actions">
					<button type="button" class="rg-btn rg-btn-small rg-btn-ghost rg-maker-remove">Remove</button>
				</span>
			</li>
			<?php endforeach; ?>
		</ul>
		<p class="rg-hint rg-makers-empty"<?= $Makers ? ' hidden' : '' ?>>You have not added any makers.</p>
		<div class="rg-add">
			<label class="rg-sfield-label" for="rg-maker-search">Add a maker</label>
			<div class="rg-add-row">
				<div class="rg-ac">
					<input type="text" id="rg-maker-search" class="rg-search" placeholder="Search any player by name" autocomplete="off">
					<input type="hidden" id="rg-maker-id" value="">
					<div class="kn-ac-results" id="rg-maker-results" role="listbox"></div>
				</div>
				<button type="button" class="rg-btn rg-btn-primary" id="rg-maker-add" disabled>Add maker</button>
			</div>
			<div class="rg-inline-msg" id="rg-maker-msg" role="status"></div>
		</div>
	</section>
	<?php endif; ?>

	<div class="rg-toast" id="rg-toast" role="status" aria-live="polite" hidden></div>
</div>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/regalia.js?v=<?= $rgJsV ?>"></script>
