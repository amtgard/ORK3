<?php /* Expire Waivers modal (spec §14). Needs $wvScope ('kingdom'|'park'); filled by script/waiver-admin.js. */ ?>
<div id="wv-expire-overlay" class="wv-overlay" role="dialog" aria-modal="true" aria-labelledby="wv-expire-title">
	<div class="wv-modal">
		<div class="wv-modal-hdr">
			<h3 id="wv-expire-title"><i class="fas fa-user-clock" style="margin-right:8px;color:#e53e3e"></i>Expire Waivers</h3>
			<button type="button" class="wv-modal-x" id="wv-expire-close" aria-label="Close">&times;</button>
		</div>
		<div class="wv-modal-body">
			<p class="wv-help" style="margin-top:0">Choose who is affected, then preview. Nothing changes until you confirm.</p>
			<div id="wv-expire-feedback" class="kn-admin-feedback" style="display:none"></div>

			<?php if ($wvScope === 'kingdom'): ?>
			<div class="kn-admin-field">
				<label>Parks</label>
				<div class="wv-park-tools"><button type="button" class="wv-link-btn" id="wv-park-all">All</button> &middot; <button type="button" class="wv-link-btn" id="wv-park-none">None</button></div>
				<div id="wv-park-list" class="wv-park-list"></div>
			</div>
			<?php else: ?>
			<div class="kn-admin-field"><label>Park</label><div class="wv-help" style="margin:0"><?= htmlspecialchars($park_name ?? 'This park') ?> (fixed)</div></div>
			<?php endif; ?>

			<div class="kn-admin-field">
				<label for="wv-signin-before">Last sign-in before</label>
				<input type="date" id="wv-signin-before">
				<label class="wv-inline wv-check"><input type="checkbox" id="wv-never-signed" checked> Include players who never signed in</label>
			</div>
			<div class="kn-admin-field">
				<label for="wv-signed-before">Waiver signed before</label>
				<input type="date" id="wv-signed-before">
				<label class="wv-inline wv-check"><input type="checkbox" id="wv-legacy" checked> Include legacy waivers with no signed date</label>
			</div>
			<div class="kn-admin-field">
				<label class="wv-inline wv-check"><input type="checkbox" id="wv-notify"> Notify affected players</label>
			</div>

			<div class="wv-btn-row"><button type="button" class="kn-admin-save-btn" id="wv-preview-btn"><i class="fas fa-search"></i> Preview</button></div>
			<div id="wv-preview-result" style="display:none">
				<div id="wv-preview-count" class="wv-preview-count"></div>
				<div class="kn-admin-table-wrap"><table class="kn-admin-table" id="wv-preview-table"><thead><tr>
					<th>Player</th><th>Park</th><th>Last sign-in</th><th>Waiver signed</th><th>Source</th>
				</tr></thead><tbody id="wv-preview-tbody"></tbody></table></div>
				<div id="wv-preview-more" class="wv-help"></div>
			</div>
		</div>
		<div class="wv-modal-ftr">
			<button type="button" class="kn-btn-ghost" id="wv-expire-cancel">Cancel</button>
			<button type="button" class="kn-admin-ops-btn kn-admin-ops-btn-danger" id="wv-expire-go" disabled><i class="fas fa-eraser"></i> Expire waivers</button>
		</div>
	</div>
</div>
