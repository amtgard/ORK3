<?php
/**
 * One office on the new election page. Inputs: $i (row number), $office (its
 * name, or null for a row where the officer types the name), $list_id.
 */
$n = 'Items[' . $i . ']';
?>
<div class="vt-office" role="group" aria-label="<?= $office === null ? 'Another office' : htmlspecialchars($office) ?>">
	<input type="hidden" name="<?= $n ?>[RaceType]" value="position">
	<?php if ($office === null): ?>
	<div class="vt-field"><label class="vt-label" for="office-<?= $i ?>-title">Office</label><input class="vt-input" id="office-<?= $i ?>-title" name="<?= $n ?>[Title]" maxlength="255"></div>
	<?php else: ?>
	<input type="hidden" name="<?= $n ?>[Title]" value="<?= htmlspecialchars($office) ?>"><input type="hidden" name="<?= $n ?>[Optional]" value="1">
	<?php endif; ?>
	<div class="vt-field">
		<label class="vt-label" for="office-<?= $i ?>"><?= $office === null ? 'Candidates' : htmlspecialchars($office) ?></label>
		<?php $many = $n; $many_id = 'office-' . $i; include __DIR__ . '/_voting_candidates_field.tpl'; ?>
	</div>
</div>
