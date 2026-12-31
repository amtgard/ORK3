<?php if (empty($isOwnProfile)) return; ?>
<?php
$_blNameMin = (int)($BeltlineRules['CustomNameMin'] ?? 0);
$_blNameMax = (int)($BeltlineRules['CustomNameMax'] ?? 0);
$_blNoteMax = (int)($BeltlineRules['NoteMax'] ?? 0);
?>
<!-- =============================================
     My Beltline modals: Add (both directions) + Relinquish/Release
     ============================================= -->
<div class="pn-overlay" id="pn-bl-add-overlay" role="dialog" aria-modal="true" aria-labelledby="pn-bl-add-title">
	<div class="pn-modal-box pn-bl-modal">
		<div class="pn-modal-header">
			<div style="display:flex;align-items:center;gap:6px;min-width:0"><h3 class="pn-modal-title" id="pn-bl-add-title"><i class="fas fa-link" aria-hidden="true"></i> Add a beltline association</h3><button type="button" class="orkdoc-help-btn" data-tip="Learn more about My Beltline in the ORK help library." aria-label="Learn more about My Beltline in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('my-beltline')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></div>
			<button class="pn-modal-close-btn" id="pn-bl-add-close" type="button" aria-label="Close">&times;</button>
		</div>
		<div class="pn-modal-body">
			<fieldset class="pn-bl-direction">
				<legend>Who are they to you?</legend>
				<label class="pn-bl-direction-opt"><input type="radio" name="pn-bl-direction" value="associate"> <span>They are my associate (I took them)</span></label>
				<label class="pn-bl-direction-opt"><input type="radio" name="pn-bl-direction" value="peer"> <span>They are my peer (they took me)</span></label>
			</fieldset>

			<div class="pn-bl-field">
				<label for="pn-bl-person">Person <span class="required-indicator">*</span></label>
				<div class="pn-bl-search-wrap">
					<input type="text" id="pn-bl-person" placeholder="Search persona or username..." autocomplete="off" role="combobox" aria-autocomplete="list" aria-controls="pn-bl-person-results" aria-expanded="false">
					<input type="hidden" id="pn-bl-person-id" value="">
					<div class="kn-ac-results" id="pn-bl-person-results" role="listbox" aria-label="Matching players"></div>
				</div>
			</div>

			<div class="pn-bl-field">
				<span class="pn-bl-label" id="pn-bl-titles-label">Title <span class="required-indicator">*</span></span>
				<div class="pn-bl-titles" id="pn-bl-titles" role="radiogroup" aria-labelledby="pn-bl-titles-label">
					<p class="pn-bl-hint">Pick a person to see the titles available.</p>
				</div>
				<div class="pn-bl-writein" id="pn-bl-writein" hidden>
					<label class="pn-bl-title-option pn-bl-writein-opt" for="pn-bl-writein-radio">
						<input type="radio" name="pn-bl-title" id="pn-bl-writein-radio" value="__custom">
						<span><strong>Not listed?</strong> Write in your own title</span>
					</label>
					<div class="pn-bl-writein-fields" id="pn-bl-writein-fields" hidden>
						<label for="pn-bl-custom-name" class="pn-bl-sublabel">Your title <span class="required-indicator">*</span></label>
						<input type="text" id="pn-bl-custom-name" class="pn-bl-input" maxlength="<?= $_blNameMax ?>" autocomplete="off" placeholder="e.g. Valkyrie-at-Arms" aria-describedby="pn-bl-custom-help pn-bl-custom-count">
						<span class="pn-bl-note-count" id="pn-bl-custom-count" aria-hidden="true">0 / <?= $_blNameMax ?></span>
						<label for="pn-bl-custom-rank" class="pn-bl-sublabel">Counts as</label>
						<select id="pn-bl-custom-rank" class="pn-bl-input" aria-describedby="pn-bl-custom-help"></select>
						<p class="pn-bl-hint" id="pn-bl-custom-help">Counts as: pick the rank this title is equivalent to. Letters, numbers, spaces and - ' . , &amp; only (<?= $_blNameMin ?> to <?= $_blNameMax ?> characters).</p>
					</div>
				</div>
			</div>

			<div class="pn-bl-field">
				<label for="pn-bl-date">Start date <span class="required-indicator">*</span></label>
				<input type="text" id="pn-bl-date" class="pn-bl-input" placeholder="Select date..." autocomplete="off">
			</div>

			<div class="pn-bl-field">
				<label for="pn-bl-note">Note <span class="pn-bl-optional">(optional)</span></label>
				<textarea id="pn-bl-note" class="pn-bl-input" maxlength="<?= $_blNoteMax ?>" placeholder="Optional short note about this association"></textarea>
				<span class="pn-bl-note-count" id="pn-bl-note-count" aria-hidden="true">0 / <?= $_blNoteMax ?></span>
			</div>

			<p class="pn-bl-consent" id="pn-bl-add-consent">They will be asked to confirm. Nothing shows on either profile until they do.</p>

			<div class="pn-bl-banner" id="pn-bl-add-banner" role="alert"></div>

			<div class="pn-bl-guidance" id="pn-bl-guidance" role="note"><i class="fas fa-circle-info" aria-hidden="true"></i><p><?= htmlspecialchars($BeltlineGuidance ?? '') ?></p></div>
		</div>
		<div class="pn-modal-footer">
			<button class="pn-btn pn-btn-secondary" id="pn-bl-add-cancel" type="button">Cancel</button>
			<button class="pn-btn pn-btn-primary" id="pn-bl-add-submit" type="button" disabled>Send request</button>
		</div>
	</div>
</div>

<div class="pn-overlay" id="pn-bl-end-overlay" role="dialog" aria-modal="true" aria-labelledby="pn-bl-end-title">
	<div class="pn-modal-box pn-bl-modal pn-bl-modal-sm">
		<div class="pn-modal-header">
			<div style="display:flex;align-items:center;gap:6px;min-width:0"><h3 class="pn-modal-title" id="pn-bl-end-title">Relinquish your belt</h3><button type="button" class="orkdoc-help-btn" data-tip="Learn more about My Beltline in the ORK help library." aria-label="Learn more about My Beltline in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('my-beltline')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></div>
			<button class="pn-modal-close-btn" id="pn-bl-end-close" type="button" aria-label="Close">&times;</button>
		</div>
		<div class="pn-modal-body">
			<div class="pn-bl-banner" id="pn-bl-end-banner" role="alert"></div>
			<p class="pn-bl-end-sentence" id="pn-bl-end-sentence"></p>
			<p class="pn-bl-end-note" id="pn-bl-end-note"></p>
		</div>
		<div class="pn-modal-footer">
			<button class="pn-btn pn-btn-secondary" id="pn-bl-end-cancel" type="button">Cancel</button>
			<button class="pn-btn pn-bl-danger" id="pn-bl-end-confirm" type="button">Relinquish</button>
		</div>
	</div>
</div>
