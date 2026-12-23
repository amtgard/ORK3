<?php
/** A player picker that takes several people. Inputs: $many (field name prefix, or ''), $many_id, $list_id. */
$f = static fn ($name) => $many === '' ? $name : $many . '[' . $name . ']';
?>
<div class="vt-search" data-vt-search="candidate_search/<?= $list_id ?>" data-vt-many>
	<input type="text" class="vt-input" id="<?= $many_id ?>" name="<?= $f('Typed') ?>" placeholder="Type a player's name"><input type="hidden" name="<?= $f('Candidates') ?>">
</div>
