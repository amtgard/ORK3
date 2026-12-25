<?php
/* Camera button beside an award's name on the profile's Awards and Titles tables:
   shown when the award has photos, opens the award info modal. Always emitted, so
   award-info-modal.js can reveal it after an upload. The count is drawn by CSS from
   data-n: as text it would join the award name in search, sorting and the CSV.
   Expects: $detail (award row with PhotoCount), $displayName. */
$_pc = (int) ($detail['PhotoCount'] ?? 0);
$_pcLabel = $_pc . ($_pc === 1 ? ' photo' : ' photos');
?>
<button type="button" class="pn-award-action-btn pn-award-info-btn pn-award-photo-btn" data-awards-id="<?= (int) $detail['AwardsId'] ?>" data-award-name="<?= htmlspecialchars($displayName, ENT_QUOTES) ?>" aria-label="<?= $_pcLabel ?>" data-tip="<?= $_pcLabel ?>"<?= $_pc ? '' : ' hidden' ?>><i class="fas fa-camera" aria-hidden="true"></i><span class="pn-award-photo-n" data-n="<?= $_pc ?>"></span></button>
