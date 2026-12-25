<?php
/* The optional photo + caption on the three "recommend an award" modals (player,
   Kingdom, Park). Preview, Remove and the type check are script/award-photos.js
   (loaded by _award_info_modal.tpl).
   Expects: $rpfPrefix (id prefix, e.g. 'kn-rec'), $rpfFieldClass (the modal's field
   wrapper class). The names Photo / PhotoCaption are what the profile's plain
   multipart form posts. */
?>
<div class="<?= htmlspecialchars($rpfFieldClass) ?> pn-photo-field">
	<label for="<?= htmlspecialchars($rpfPrefix) ?>-photo">Photo <span class="pn-photo-optional">(optional)</span></label>
	<input type="file" name="Photo" id="<?= htmlspecialchars($rpfPrefix) ?>-photo" accept="image/jpeg,image/png" />
	<div class="pn-photo-preview" hidden>
		<span class="pn-ai-photo-thumb"><img alt="Selected photo preview"></span>
		<button type="button" class="pn-btn pn-btn-secondary pn-btn-sm pn-photo-field-remove">Remove</button>
	</div>
	<input type="text" name="PhotoCaption" id="<?= htmlspecialchars($rpfPrefix) ?>-photo-caption" maxlength="140" placeholder="Photo caption (optional)" aria-label="Photo caption (optional)" />
	<p class="pn-ai-note">For example, a scroll or other work you are recommending them for. JPEG or PNG; large images are shrunk automatically.</p>
	<p class="pn-ai-empty pn-ai-error pn-photo-field-error" role="alert" hidden></p>
</div>
