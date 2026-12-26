<?php
/* The optional photo + caption on the three "recommend an award" modals (player,
   Kingdom, Park). Preview, Remove and the type check are script/award-photos.js
   (loaded by _award_info_modal.tpl).
   Expects: $rpfPrefix (id prefix, e.g. 'kn-rec'), $rpfFieldClass (the modal's field
   wrapper class). Optional $rpfRecipient [MundaneId, Persona] where the page already
   knows who is being recommended (the profile); Kingdom and Park set it from their
   player search. The names Photo / PhotoCaption / PhotoArtisans(Notes) are what the
   profile's plain multipart form posts. */
$_rpfRec = isset($rpfRecipient) && is_array($rpfRecipient) ? $rpfRecipient : null;
?>
<div class="<?= htmlspecialchars($rpfFieldClass) ?> pn-photo-field">
	<label for="<?= htmlspecialchars($rpfPrefix) ?>-photo">Photo <span class="pn-photo-optional">(optional)</span></label>
	<input type="file" name="Photo" id="<?= htmlspecialchars($rpfPrefix) ?>-photo" accept="image/jpeg,image/png" />
	<div class="pn-photo-preview" hidden>
		<span class="pn-ai-photo-thumb"><img alt="Selected photo preview"></span>
		<button type="button" class="pn-btn pn-btn-secondary pn-btn-sm pn-photo-field-remove">Remove</button>
	</div>
	<input type="text" name="PhotoCaption" id="<?= htmlspecialchars($rpfPrefix) ?>-photo-caption" maxlength="140" placeholder="Photo caption (optional)" aria-label="Photo caption (optional)" />
	<div class="pn-photo-artisans" data-recipient-id="<?= (int) ($_rpfRec['MundaneId'] ?? 0) ?>" data-recipient-name="<?= htmlspecialchars((string) ($_rpfRec['Persona'] ?? ''), ENT_QUOTES) ?>" hidden></div>
	<?php if ($_rpfRec) { // Only the profile posts a form; enabled once the selection changes. ?>
	<input type="hidden" name="PhotoArtisans" disabled>
	<input type="hidden" name="PhotoArtisanNotes" disabled>
	<?php } ?>
	<p class="pn-ai-note pn-photo-shows" hidden>Once the recommendation is granted, anyone can see this photo and its caption in their Artisan Portfolio, even if the recommendation is Monarchy Only. If it isn&rsquo;t something they made, remove their name above.</p>
	<p class="pn-ai-note">For example, a scroll or other work you are recommending them for. JPEG or PNG; large images are shrunk automatically.</p>
	<p class="pn-ai-empty pn-ai-error pn-photo-field-error" role="alert" hidden></p>
</div>
<?php unset($rpfRecipient, $_rpfRec); ?>
