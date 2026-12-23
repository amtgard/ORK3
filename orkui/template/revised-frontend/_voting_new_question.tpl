<?php /** One Yes or No question on the new althing page. Input: $i (row number). */ ?>
<div class="vt-office" role="group" aria-label="Question">
	<input type="hidden" name="Items[<?= $i ?>][RaceType]" value="yesno">
	<div class="vt-field"><label class="vt-label" for="question-<?= $i ?>">Question</label><input class="vt-input" id="question-<?= $i ?>" name="Items[<?= $i ?>][Title]" maxlength="255"<?= $i === 0 ? ' placeholder="Should we adopt the new corpora?"' : '' ?>></div>
	<div class="vt-field"><label class="vt-label" for="question-<?= $i ?>-why">Details for voters (optional)</label><textarea class="vt-input" id="question-<?= $i ?>-why" name="Items[<?= $i ?>][Rationale]" rows="2"></textarea></div>
</div>
