<?php /* Kingdom admin panel: Digital Waivers. Included from Kingdomnew_index.tpl for kingdom editors.
         Everything inside is built/filled by script/waiver-admin.js; secrets are write-only (never rendered here). */ ?>
<div class="kn-admin-panel" id="wv-panel">
	<button class="kn-admin-panel-hdr" id="wv-hdr" aria-expanded="false">
		<span><i class="fas fa-file-signature" style="margin-right:6px;color:#a0aec0"></i>Digital Waivers</span>
		<i class="fas fa-chevron-down kn-admin-chevron" id="wv-chev"></i>
	</button>
	<div class="kn-admin-panel-body" id="wv-body" style="display:none">
		<div id="wv-feedback" class="kn-admin-feedback" style="display:none"></div>
		<div id="wv-status" class="wv-status">Loading&hellip;</div>

		<div class="kn-admin-field">
			<label for="wv-mode">How do players sign?</label>
			<select id="wv-mode"></select>
		</div>
		<div id="wv-mode-fields"></div>
		<div id="wv-link-preview" class="wv-note" style="display:none"></div>

		<div class="kn-admin-field">
			<label>Waiver expiry</label>
			<div class="wv-radio-row">
				<label class="wv-inline"><input type="radio" name="wv-expire" id="wv-expire-days-opt" value="days" checked> Expires after
					<input type="number" id="wv-expire-days" min="1" max="3650" value="365" style="width:90px"> days</label>
				<label class="wv-inline"><input type="radio" name="wv-expire" id="wv-expire-never-opt" value="never"> Never expires</label>
			</div>
		</div>
		<div class="kn-admin-field-row">
			<div class="kn-admin-field">
				<label for="wv-warn-days">Warn players this many days before expiry</label>
				<input type="number" id="wv-warn-days" min="0" max="365" value="30">
			</div>
			<div class="kn-admin-field">
				<label for="wv-park-move">When a player moves parks</label>
				<select id="wv-park-move">
					<option value="clear">Waiver is cleared (must sign again)</option>
					<option value="keep">Waiver is kept</option>
				</select>
			</div>
		</div>
		<div class="kn-admin-field">
			<label for="wv-instructions">Instructions shown to players (optional)</label>
			<textarea id="wv-instructions" rows="3" maxlength="1000" placeholder="e.g. Bring a photo ID to your first park day."></textarea>
		</div>

		<div id="wv-webhook-row" class="kn-admin-field" style="display:none">
			<label for="wv-webhook-url">Webhook URL</label>
			<div class="wv-copy-row">
				<input type="text" id="wv-webhook-url" readonly>
				<button type="button" class="kn-admin-save-btn" id="wv-webhook-copy"><i class="fas fa-copy"></i> Copy</button>
				<button type="button" class="kn-admin-ops-btn kn-admin-ops-btn-danger" id="wv-webhook-rotate"><i class="fas fa-sync"></i> Rotate</button>
			</div>
			<div class="wv-help">Paste the webhook URL in SmartWaiver &rarr; Settings &rarr; Webhooks. Optional: set your template&rsquo;s after-signing redirect to <code id="wv-done-url"></code>.</div>
		</div>

		<div class="wv-btn-row">
			<button type="button" class="kn-admin-save-btn" id="wv-test-btn" style="display:none"><i class="fas fa-plug"></i> Test connection</button>
			<button type="button" class="kn-admin-save-btn" id="wv-save-btn"><i class="fas fa-save"></i> Save</button>
		</div>
		<div id="wv-test-result" class="wv-note" style="display:none"></div>

		<div id="wv-roster-section" style="display:none">
			<h4 class="wv-h">Waiting for verification</h4>
			<div class="kn-admin-table-wrap"><table class="kn-admin-table"><thead><tr>
				<th>Player</th><th>Park</th><th>Signed via</th><th>Submitted</th><th></th>
			</tr></thead><tbody id="wv-pending-tbody"></tbody></table></div>
			<div id="wv-pending-empty" class="wv-help" style="display:none">Nothing is waiting for verification.</div>

			<h4 class="wv-h">Roster</h4>
			<div class="wv-pills" id="wv-roster-pills">
				<button type="button" class="wv-pill wv-pill-on" data-filter="pending">Pending <span class="wv-count" data-count="Pending"></span></button>
				<button type="button" class="wv-pill" data-filter="expiring">Expiring soon <span class="wv-count" data-count="Expiring"></span></button>
				<button type="button" class="wv-pill" data-filter="expired">Expired / none <span class="wv-count" data-count="Expired"></span></button>
				<select id="wv-roster-park" aria-label="Park"><option value="0">All parks</option></select>
			</div>
			<div class="kn-admin-table-wrap"><table class="kn-admin-table"><thead><tr>
				<th>Player</th><th>Park</th><th>Expires</th><th>Source</th>
			</tr></thead><tbody id="wv-roster-tbody"></tbody></table></div>
			<div id="wv-roster-empty" class="wv-help" style="display:none">No players match.</div>
			<div class="wv-help"><a href="<?= UIR ?>Reports/unwaivered/Kingdom&amp;id=<?= (int)($kingdom_id ?? 0) ?>">Unwaivered players report</a></div>
		</div>

		<div class="wv-btn-row">
			<button type="button" class="kn-admin-save-btn" id="wv-qr-btn"><i class="fas fa-qrcode"></i> Printable kingdom QR</button>
		</div>
	</div>
</div>
