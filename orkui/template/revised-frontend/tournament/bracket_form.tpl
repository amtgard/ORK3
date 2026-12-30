<?php
/**
 * The Add Bracket and the Edit Bracket dialog. Included twice by Tournametnew_index.tpl with
 * $_bfEdit set; field ids start with tn-addbracket- or tn-editbracket-.
 * Behaviour: script/tournament/bracket-forms.js.
 */
$_bf = $_bfEdit ? 'tn-editbracket' : 'tn-addbracket';
?>
<div class="tn-overlay" id="<?= $_bf ?>-overlay">
	<div class="tn-modal-box" style="width:520px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas <?= $_bfEdit ? 'fa-pencil-alt' : 'fa-sitemap' ?> tn-mt-icon" aria-hidden="true"></i><?= $_bfEdit ? 'Edit' : 'Add' ?> Bracket</h3>
			<button class="tn-modal-close" aria-label="Close" id="<?= $_bf ?>-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="<?= $_bf ?>-feedback" class="tn-feedback"></div>
			<?php if ($_bfEdit): ?>
			<input type="hidden" id="<?= $_bf ?>-bid">
			<?php endif; ?>
			<div class="tn-field-row">
				<div class="tn-field">
					<label for="<?= $_bf ?>-style">Weapon Style <span style="color:#e53e3e">*</span></label>
					<select id="<?= $_bf ?>-style">
						<?php foreach ($styleLabelMap as $_v => $_l): ?>
						<option value="<?= htmlspecialchars($_v) ?>"><?= htmlspecialchars($_l) ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="tn-field">
					<label for="<?= $_bf ?>-method">Format <span style="color:#e53e3e">*</span></label>
					<select id="<?= $_bf ?>-method">
						<?php foreach ($methodLabelMap as $_v => $_l): ?>
						<option value="<?= $_v ?>"><?= $_l ?></option>
						<?php endforeach; ?>
					</select>
					<div class="tn-field-hint tn-hint" id="<?= $_bf ?>-method-hint" aria-live="polite"></div>
				</div>
			</div>
			<div id="<?= $_bf ?>-points-config" class="tn-field-row" style="display:none">
				<div class="tn-field">
					<label for="<?= $_bf ?>-point-rounds">Rounds <span style="color:#e53e3e">*</span></label>
					<input type="number" id="<?= $_bf ?>-point-rounds" value="3" min="1" max="32">
				</div>
				<div class="tn-field">
					<label>Point Mode <span style="color:#e53e3e">*</span></label>
					<div style="display:flex;gap:12px;align-items:center;padding-top:6px">
						<label style="display:flex;gap:4px;align-items:center;font-weight:400;cursor:pointer">
							<input type="radio" name="<?= $_bf ?>-point-mode" value="fixed" checked> Fixed Points
						</label>
						<label style="display:flex;gap:4px;align-items:center;font-weight:400;cursor:pointer">
							<input type="radio" name="<?= $_bf ?>-point-mode" value="open"> Open Points
						</label>
					</div>
				</div>
			</div>
			<?php if ($_bfEdit): ?>
			<p id="<?= $_bf ?>-points-lock" class="tn-points-lock-note" hidden></p>
			<?php endif; ?>
			<div id="<?= $_bf ?>-point-scale-row" class="tn-field-row" style="display:none">
				<div class="tn-field" style="flex:1">
					<label for="<?= $_bf ?>-point-scale">Point Scale <span style="color:#e53e3e">*</span></label>
					<input type="text" id="<?= $_bf ?>-point-scale" value="5,3,1,0" placeholder="e.g. 5,3,1,0">
					<div class="tn-muted" style="font-size:12px;margin-top:4px">Comma-separated values shown as clickable pips. First value is highest.</div>
					<div id="<?= $_bf ?>-point-scale-preview" style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap"></div>
					<div id="<?= $_bf ?>-point-scale-err" style="display:none;color:#e53e3e;font-size:12px;margin-top:4px"></div>
				</div>
			</div>
			<?php if ($_bfEdit): ?>
			<p id="<?= $_bf ?>-draw-lock" class="tn-points-lock-note" hidden></p>
			<?php endif; ?>
			<div id="<?= $_bf ?>-advanced">
				<div class="tn-field-row">
					<div class="tn-field">
						<label for="<?= $_bf ?>-participants">Participants</label>
						<div class="tn-seg" id="<?= $_bf ?>-participants">
							<button type="button" class="tn-seg-btn tn-seg-active" data-val="individual">Individual</button>
							<button type="button" class="tn-seg-btn" data-val="team">Team</button>
						</div>
					</div>
					<div class="tn-field" id="<?= $_bf ?>-rings-field">
						<label for="<?= $_bf ?>-rings" id="<?= $_bf ?>-rings-label">Matches at once</label>
						<input type="number" id="<?= $_bf ?>-rings" value="1" min="1" max="20">
						<div class="tn-field-hint tn-hint" id="<?= $_bf ?>-rings-hint"></div>
					</div>
				</div>
				<div class="tn-field-row">
					<div class="tn-field">
						<label for="<?= $_bf ?>-seeding">Seeding</label>
						<select id="<?= $_bf ?>-seeding">
							<option value="random">Random</option>
							<option value="manual">Manual</option>
							<option value="warrior">Orders of the Warrior</option>
							<option value="random-manual">Random + Manual Adjust</option>
							<?php if ($_bfEdit): ?>
							<?php /* Performance Score is no longer offered (no ratings exist); shown only for a bracket already set to it. */ ?>
							<option value="glicko2" data-tn-legacy hidden disabled>Entry order (was Performance Score)</option>
							<option value="glicko2-manual" data-tn-legacy hidden disabled>Entry order + Manual Adjust (was Performance Score)</option>
							<?php endif; ?>
						</select>
						<div class="tn-field-hint tn-hint" id="<?= $_bf ?>-seeding-hint" aria-live="polite"></div>
					</div>
					<div class="tn-field" id="<?= $_bf ?>-bestof-field">
						<label for="<?= $_bf ?>-bestof">Bouts per match</label>
						<select id="<?= $_bf ?>-bestof">
							<option value="1">Single bout</option>
							<option value="3">Best of 3</option>
							<option value="5">Best of 5</option>
							<option value="7">Best of 7</option>
							<option value="9">Best of 9</option>
						</select>
					</div>
				</div>
				<div class="tn-field" id="<?= $_bf ?>-duration-field" style="display:none">
					<label for="<?= $_bf ?>-duration">Max Duration <span class="tn-muted" style="font-size:12px;font-weight:400">(minutes, 0 = unlimited)</span></label>
					<input type="number" id="<?= $_bf ?>-duration" value="0" min="0" max="480">
				</div>
				<div class="tn-field">
					<label for="<?= $_bf ?>-stylenote">Style Note <span class="tn-muted" style="font-size:12px;font-weight:400">(optional)</span></label>
					<input type="text" id="<?= $_bf ?>-stylenote" placeholder="e.g. No shields allowed, florentine only…" maxlength="255">
				</div>
				<?php if ($_bfEdit): ?>
				<div class="tn-field" id="<?= $_bf ?>-firstround-field" style="display:none">
					<label>How to handle the first round?</label>
					<div class="tn-seg" id="<?= $_bf ?>-firstround">
						<button type="button" class="tn-seg-btn" data-val="play-in">Play-In for First Round Position</button>
						<button type="button" class="tn-seg-btn" data-val="byes">Assign Byes for First Round</button>
					</div>
					<div class="tn-field-hint" id="<?= $_bf ?>-firstround-hint"></div>
				</div>
				<?php endif; ?>
			</div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="<?= $_bf ?>-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="<?= $_bf ?>-submit">
				<?= $_bfEdit ? '<i class="fas fa-save"></i> Save Changes' : '<i class="fas fa-plus"></i> Add Bracket' ?>

			</button>
		</div>
	</div>
</div>
