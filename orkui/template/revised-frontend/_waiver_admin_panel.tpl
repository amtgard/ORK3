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
		<div class="wv-help" id="wv-warn-note">Players are warned 15 days before their waiver expires.</div>
		<div class="kn-admin-field">
			<label class="wv-inline"><input type="checkbox" id="wv-park-move"> Require a new waiver when a player changes parks within the kingdom</label>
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
			<div class="wv-help" id="wv-webhook-help"></div>
			<div class="wv-help" id="wv-webhook-status"></div>
			<div class="wv-note wv-warn" id="wv-webhook-stale" style="display:none">The webhook subscription no longer matches this URL or template. Use Install webhook to refresh it.</div>
			<div class="wv-note wv-warn" id="wv-webhook-nosecret" style="display:none">No webhook secret is set, so ORK cannot check who sent each delivery. Add the app secret above and save.</div>
			<div class="wv-btn-row" id="wv-webhook-actions" style="display:none">
				<button type="button" class="kn-admin-save-btn" id="wv-webhook-install"><i class="fas fa-link"></i> Install webhook</button>
				<button type="button" class="kn-admin-ops-btn kn-admin-ops-btn-danger" id="wv-webhook-remove"><i class="fas fa-unlink"></i> Remove webhook</button>
			</div>
		</div>

		<div id="wv-sync-row" class="kn-admin-field" style="display:none">
			<div class="wv-btn-row">
				<button type="button" class="kn-admin-save-btn" id="wv-sync-btn"><i class="fas fa-sync-alt"></i> Sync now</button>
			</div>
			<div class="wv-help" id="wv-sync-info"></div>
			<div class="wv-note" id="wv-sync-result" style="display:none"></div>
		</div>

		<div class="wv-btn-row">
			<button type="button" class="kn-admin-save-btn" id="wv-test-btn" style="display:none"><i class="fas fa-plug"></i> Test connection</button>
			<button type="button" class="kn-admin-save-btn" id="wv-save-btn"><i class="fas fa-save"></i> Save</button>
		</div>
		<div id="wv-test-result" class="wv-note" style="display:none"></div>

		<div id="wv-roster-section" style="display:none">
			<h4 class="wv-h">Roster</h4>
			<div class="wv-pills" id="wv-roster-pills">
				<button type="button" class="wv-pill wv-pill-on" data-filter="expiring">Expiring soon <span class="wv-count" data-count="Expiring"></span></button>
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
