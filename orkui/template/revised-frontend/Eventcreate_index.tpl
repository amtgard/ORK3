<?php
	// ---- Normalize data ----
	$info     = $EventInfo    ?? [];
	$details  = $EventDetails ?? [];
	$eventId  = (int)($event_id ?? 0);

	$eventName   = htmlspecialchars($details['Name'] ?? $info['Name'] ?? 'Event');
	$hasHeraldry = !empty($details['HasHeraldry']);
	$heraldryFile  = $hasHeraldry ? Common::resolve_image_ext(DIR_EVENT_HERALDRY, sprintf('%05d', $eventId)) : '00000.jpg';
	$heraldryFs    = DIR_EVENT_HERALDRY . $heraldryFile;
	$heraldryVer   = ($hasHeraldry && file_exists($heraldryFs)) ? '?v=' . filemtime($heraldryFs) : '';
	$heraldryUrl   = HTTP_EVENT_HERALDRY . $heraldryFile . $heraldryVer;

	$kingdomId   = (int)($info['KingdomId'] ?? 0);
	$kingdomName = htmlspecialchars($info['KingdomName'] ?? '');
	$parkId      = (int)($info['ParkId'] ?? 0);
	$parkName    = htmlspecialchars($info['ParkName'] ?? '');
	$atParkId    = (int)($AtParkId ?? 0);
	$atParkName  = htmlspecialchars($AtParkName ?? '');
?>

<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">

<div class="ec-wrap">

	<?php // ---- Context banner ---- ?>
	<div class="ec-banner" id="ec-banner">
		<?php if ($heraldryUrl): ?>
		<div class="ec-banner-bg"
			style="background-image:url('<?= htmlspecialchars($heraldryUrl) ?>')"></div>
		<?php endif; ?>

		<div class="ec-banner-heraldry-col">
			<div class="ec-banner-heraldry">
				<img id="ec-heraldry-img"
					src="<?= htmlspecialchars($heraldryUrl) ?>"
					onerror="this.src='<?= HTTP_EVENT_HERALDRY ?>00000.jpg'"
					alt="<?= $eventName ?> logo"
					crossorigin="anonymous">
			</div>
			<?php if ($eventId > 0): ?>
			<a href="#" class="ec-add-image-link" onclick="event.preventDefault(); evOpenImgModal();">
				<i class="fas fa-camera" style="margin-right:4px"></i>Add Image
			</a>
			<?php else: ?>
			<span class="ec-add-image-link ec-add-image-link-disabled" data-tip="Save the event first to add a logo">
				<i class="fas fa-camera" style="margin-right:4px"></i>Add Image
			</span>
			<?php endif; ?>
		</div>

		<div class="ec-banner-info">
			<div class="ec-banner-label"><i class="fas fa-plus-circle" style="margin-right:4px"></i>New Event</div>
			<h1 class="ec-banner-name"><?= $eventName ?></h1>
			<div class="ec-banner-crumb">
				<?= $eventName ?>
				<?php if ($kingdomId): ?>
					<span>›</span>
					<a href="<?= UIR ?>Kingdom/profile/<?= $kingdomId ?>"><?= $kingdomName ?></a>
				<?php endif; ?>
				<?php if ($parkId): ?>
					<span>›</span>
					<a href="<?= UIR ?>Park/profile/<?= $parkId ?>"><?= $parkName ?></a>
				<?php endif; ?>
			</div>
		</div>
	</div>

	<?php // ---- Form card ---- ?>
	<div class="ec-form-card">

		<?php if (!empty($Error)): ?>
		<div class="ec-error">
			<i class="fas fa-exclamation-triangle" style="margin-right:6px"></i><?= htmlspecialchars($Error ?? '') ?>
		</div>
		<?php endif; ?>

		<form method="post" action="<?= UIR ?>Event/create/<?= $eventId ?>" id="ec-form">

			<?php // ---- Section: Dates & Pricing ---- ?>
			<div class="ec-section">
				<h4 class="ec-section-title">
					<i class="fas fa-calendar-alt"></i> Dates &amp; Pricing
				</h4>
				<div class="ec-row">
					<div class="ec-field">
						<label>Start Date &amp; Time <span class="ec-required">*</span></label>
						<input type="text" name="StartDate" id="ec-fp-start" autocomplete="off" required<?= !empty($PresetDate) ? ' value="' . htmlspecialchars($PresetDate) . '"' : '' ?>>
					</div>
					<div class="ec-field">
						<label>End Date &amp; Time</label>
						<input type="text" name="EndDate" id="ec-fp-end" autocomplete="off"<?= !empty($PresetEndDate) ? ' value="' . htmlspecialchars($PresetEndDate) . '"' : '' ?>>
					</div>
				</div>
			</div>

			<?php // ---- Section: Admission & Fees ---- ?>
			<div class="ec-section">
				<h4 class="ec-section-title">
					<i class="fas fa-ticket-alt"></i> Admission &amp; Fees
				</h4>
				<div id="ec-fees-list" style="margin-bottom:8px"></div>
				<button type="button" onclick="evFeesAdd()" style="background:var(--ork-alert-info-bg);border:1px solid var(--ork-input-focus);color:var(--ork-text-info);border-radius:var(--ork-radius-sm);padding:5px 12px;font-size:var(--ork-font-size-base);cursor:pointer">
					<i class="fas fa-plus"></i> Add Fee
				</button>
				<span class="ec-field-hint" style="display:block;margin-top:6px">Leave empty for a free event.</span>
				<input type="hidden" name="Fees" id="ev-fees-json">

				<div id="ev-ticket-link-block" class="ec-ticket-link-block" style="display:none">
					<div class="ec-ticket-link-heading">
						<i class="fas fa-ticket-alt"></i>
						Add Ticket Link?
						<span class="ec-help-tip" data-ec-tip="If you are offering a mechanism for people to pay fees online, such as through a ticketing website or digital payments (PayPal, Venmo, etc), make it easy to collect fees by adding your link here." aria-label="Help" tabindex="0">?</span>
					</div>
					<div class="ec-ticket-link-row">
						<div class="ec-ticket-link-field">
							<label for="ev-ticket-link-label" class="ec-ticket-link-label">Label</label>
							<input type="text" id="ev-ticket-link-label" class="ec-ticket-link-input" value="Buy Tickets" maxlength="60">
						</div>
						<div class="ec-ticket-link-field ec-ticket-link-field-grow">
							<label for="ev-ticket-link-url" class="ec-ticket-link-label">URL</label>
							<input type="url" id="ev-ticket-link-url" class="ec-ticket-link-input" placeholder="https://...">
						</div>
					</div>
				</div>
			</div>

			<?php // ---- Section: Event Type ---- ?>
			<div class="ec-section">
				<h4 class="ec-section-title">
					<i class="fas fa-tag"></i> Event Type
				</h4>
				<div class="ec-row">
					<div class="ec-field ec-full">
						<label>Event Type</label>
						<select name="EventType">
							<option value="">-- None --</option>
					<option value="Coronation">Coronation</option>
					<option value="Midreign">Midreign</option>
					<option value="Endreign">Endreign</option>
					<option value="Crown Qualifications">Crown Qualifications</option>
					<option value="Day Event">Day Event</option>
					<option value="Park Raid">Park Raid</option>
					<option value="Meeting">Meeting</option>
					<option value="Althing">Althing</option>
					<option value="Interkingdom Event">Interkingdom Event</option>
					<option value="Weaponmaster">Weaponmaster</option>
					<option value="Warmaster">Warmaster</option>
					<option value="Dragonmaster">Dragonmaster</option>
					<option value="Other">Other</option>
						</select>
						<span class="ec-field-hint">Optional. Categorize this event for display in the hero header.</span>
					</div>
				</div>
			</div>

			<?php // ---- Section: Description ---- ?>
			<div class="ec-section">
				<h4 class="ec-section-title">
					<i class="fas fa-align-left"></i> Description
				</h4>
				<div class="ec-row">
					<div class="ec-field ec-full">
						<label style="display:flex;align-items:center;gap:6px;">
							Event Description <span class="kn-admin-hint-inline">(optional — Markdown supported)</span>
							<button type="button" class="kn-md-help-btn" onclick="document.getElementById('ec-md-help-overlay').classList.add('kn-open')" data-tip="Markdown help">?</button>
							<button type="button" class="ev-help-write-btn"
								data-target='textarea[name="Description"]'
								data-event-name="<?= $eventName ?>"
								onclick="evHelpMeWrite(this)">
								<i class="fas fa-magic"></i> Help Me Write…
							</button>
						</label>
						<textarea name="Description" rows="6" placeholder="Describe the event — activities, schedule, what to bring, camping info, etc."></textarea>
					</div>
				</div>
			</div>

			<?php // ---- Section: Held At ---- ?>
			<div class="ec-section">
				<h4 class="ec-section-title">
					<i class="fas fa-map-marker-alt"></i> Held At
					<span class="ec-held-at-optional">(optional)</span>
				</h4>
				<div class="ec-row">
					<div class="ec-field ec-full">
						<label>Park or Kingdom</label>
						<div class="ec-ac-wrap">
							<input type="text" id="ec-heldat-text"
								autocomplete="off"
								placeholder="Search parks and kingdoms..."
								value="<?= $atParkName ?>">
							<div class="ec-ac-results" id="ec-ac-results" style="display:none"></div>
						</div>
						<input type="hidden" name="AtParkId" id="ec-heldat-parkid" value="<?= $atParkId ?: '' ?>">
						<span class="ec-field-hint">Where this occurrence takes place. Leave blank if hosted at the kingdom level.</span>
					</div>
				</div>
			</div>

			<?php // ---- Section: Location ---- ?>
			<div class="ec-section">
				<h4 class="ec-section-title">
					<i class="fas fa-map-marker-alt"></i> Location
				</h4>
				<div class="ec-row">
					<div class="ec-field ec-full">
						<label>Street Address</label>
						<input type="text" name="Address" placeholder="123 Main St">
					</div>
				</div>
				<div class="ec-row">
					<div class="ec-field">
						<label>City</label>
						<input type="text" name="City" placeholder="Anytown">
					</div>
					<div class="ec-field ec-md">
						<label>Province / State</label>
						<input type="text" name="Province" placeholder="TX">
					</div>
					<div class="ec-field ec-sm">
						<label>Postal Code</label>
						<input type="text" name="PostalCode" placeholder="78201">
					</div>
					<div class="ec-field ec-md">
						<label>Country</label>
						<input type="text" name="Country" value="United States">
					</div>
				</div>
			</div>

			<?php // ---- Section: External Links ---- ?>
			<div class="ec-section">
				<h4 class="ec-section-title">
					<i class="fas fa-link"></i> External Links
				</h4>
				<div id="ec-links-list" style="margin-bottom:8px"></div>
				<button type="button" onclick="evLinksAdd()" style="background:var(--ork-alert-info-bg);border:1px solid var(--ork-input-focus);color:var(--ork-text-info);border-radius:var(--ork-radius-sm);padding:5px 12px;font-size:var(--ork-font-size-base);cursor:pointer">
					<i class="fas fa-plus"></i> Add Link
				</button>
				<span class="ec-field-hint" style="display:block;margin-top:6px">Add links to registration, social media, or other resources.</span>
				<input type="hidden" name="ExternalLinks" id="ev-links-json">
			</div>

			<?php // ---- Action bar ---- ?>
			<div class="ec-action-bar">
				<div class="ec-action-bar-left">
					<i class="fas fa-info-circle" style="margin-right:4px"></i>
					You can edit any of these details after creation.
				</div>
				<div class="ec-action-bar-right">
					<a class="ec-btn-cancel" href="<?= htmlspecialchars($_ec_return ?: UIR) ?>" id="ec-cancel-btn" onclick="ecCancelAndReturn(event, <?= $eventId ?>)">
						Cancel
					</a>
					<button type="submit" class="ec-btn-submit" id="ec-submit-btn">
						<i class="fas fa-calendar-plus"></i> Create Event
					</button>
				</div>
			</div>

		</form>
	</div><!-- /.ec-form-card -->

</div><!-- /.ec-wrap -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<style>
.ev-fp-title { background: var(--ork-accent); color: var(--ork-text-on-accent); font-size: var(--ork-font-size-sm); font-weight: 700; padding: 6px 12px; text-align: center; letter-spacing: .04em; }
html[data-theme="dark"] .ev-fp-title { background: var(--ork-bg-navy); color: var(--ork-link-bright); }
</style>
<script>
function ecFpAddTitle(label, calEl) {
	var title = document.createElement('div');
	title.className = 'ev-fp-title';
	title.textContent = label;
	calEl.insertBefore(title, calEl.firstChild);
}
var _ecFpOpts = {
	enableTime: true,
	dateFormat: 'Y-m-d\\TH:i',
	altInput: true,
	altFormat: 'F j, Y  h:i K',
	minuteIncrement: 10,
	time_24hr: false
};
var _ecFpEnd = flatpickr('#ec-fp-end', Object.assign({}, _ecFpOpts, {
	onReady: function(sel, str, fp) { ecFpAddTitle('End Date & Time', fp.calendarContainer); }
}));
var _ecPrevStartDate = null;
var _ecFpStart = flatpickr('#ec-fp-start', Object.assign({}, _ecFpOpts, {
	onReady: function(sel, str, fp) {
		ecFpAddTitle('Start Date & Time', fp.calendarContainer);
		_ecPrevStartDate = sel[0] || null;
	},
	onChange: function(sel) {
		if (!sel[0]) return;
		var endDates = _ecFpEnd.selectedDates;
		if (endDates[0] && _ecPrevStartDate) {
			var offset = endDates[0].getTime() - _ecPrevStartDate.getTime();
			_ecFpEnd.setDate(new Date(sel[0].getTime() + offset), true);
		} else if (!endDates[0]) {
			_ecFpEnd.setDate(new Date(sel[0].getTime() + 60 * 60 * 1000), true);
		}
		_ecPrevStartDate = sel[0];
	}
}));
</script>

<script>
<?php
$_ec_return = $parkId    ? UIR . 'Park/profile/'    . $parkId
				: ($kingdomId ? UIR . 'Kingdom/profile/' . $kingdomId
				: UIR);
?>
var EcConfig = {
	httpService: '<?= HTTP_SERVICE ?>',
	cancelUrl:   '<?= UIR ?>EventAjax/cancel',
	returnUrl:   '<?= htmlspecialchars($_ec_return) ?>',
	hasFees:     true,
	fees:        [],
	feesListId:  'ec-fees-list',
	hasLinks:    true,
	links:       [],
	linksListId: 'ec-links-list',
};
function ecCancelAndReturn(ev, eventId) {
	if (ev && ev.preventDefault) ev.preventDefault();
	// Eventcreate adds an occurrence to an existing event — never POST to
	// EventAjax/cancel (that would cancel the parent event). Just navigate back.
	var fallback = '<?= UIR ?>Event/index/' + (eventId || '');
	window.location.href = EcConfig.returnUrl || fallback;
}
</script>
<!-- Markdown Help Modal -->
<div id="ec-md-help-overlay" onclick="if(event.target===this)this.classList.remove('kn-open')">
	<div class="kn-modal-box" style="width:420px;max-width:calc(100vw - 40px)">
		<div class="kn-modal-header">
			<h3 class="kn-modal-title"><i class="fas fa-hashtag" style="margin-right:8px;color:var(--ork-link)"></i>Markdown Reference</h3>
			<button class="kn-modal-close-btn" onclick="document.getElementById('ec-md-help-overlay').classList.remove('kn-open')">&times;</button>
		</div>
		<div class="kn-modal-body" style="padding:16px 20px">
			<table class="kn-md-help-table">
				<thead><tr><th>You type</th><th>Result</th></tr></thead>
				<tbody>
					<tr><td><code>**bold**</code></td><td><strong>bold</strong></td></tr>
					<tr><td><code>*italic*</code></td><td><em>italic</em></td></tr>
					<tr><td><code>~~strikethrough~~</code></td><td><s>strikethrough</s></td></tr>
					<tr><td><code>[link](https://...)</code></td><td><a href="#">link</a></td></tr>
					<tr><td><code>`inline code`</code></td><td><code>inline code</code></td></tr>
					<tr><td><code>- item</code></td><td>• Bullet list</td></tr>
					<tr><td><code>1. item</code></td><td>1. Numbered list</td></tr>
					<tr><td><code># Heading</code></td><td><strong>Large heading</strong></td></tr>
					<tr><td><code>## Heading</code></td><td><strong>Smaller heading</strong></td></tr>
					<tr><td><code>&gt; quote</code></td><td><em>Blockquote</em></td></tr>
					<tr><td>Blank line</td><td>New paragraph</td></tr>
					<tr><td>Single newline</td><td>Line break</td></tr>
				</tbody>
			</table>
		</div>
	</div>
</div>

<?php // ---- Event Heraldry Upload Modal (ported from Eventnew_index) ---- ?>
<?php if ($eventId > 0): ?>
<style>
.ec-banner-heraldry-col {
	display: flex; flex-direction: column; align-items: center;
	flex-shrink: 0; gap: 6px;
}
.ec-add-image-link {
	display: inline-flex; align-items: center;
	font-size: var(--ork-font-size-xs); font-weight: 600; color: var(--ork-on-dark-soft);
	text-decoration: none; cursor: pointer; white-space: nowrap;
	transition: color .15s;
}
.ec-add-image-link:hover { color: var(--ork-text-on-accent); text-decoration: underline; }
.ec-add-image-link-disabled { color: var(--ork-on-dark-faint); cursor: not-allowed; }
.ec-add-image-link-disabled:hover { color: var(--ork-on-dark-faint); text-decoration: none; }

.ev-img-overlay {
	display: none; position: fixed; inset: 0; background: var(--ork-scrim);
	z-index: 1500; align-items: center; justify-content: center;
}
.ev-img-overlay.ev-open { display: flex; }
.ev-img-modal {
	background: var(--ork-card-bg); border-radius: var(--ork-radius-xl); width: min(520px, 96vw);
	box-shadow: var(--ork-shadow-dialog); overflow: hidden;
}
.ev-img-modal-header {
	display: flex; align-items: center; justify-content: space-between;
	padding: 14px 18px; border-bottom: 1px solid var(--ork-divider); background: var(--ork-bg-secondary);
}
.ev-img-modal-title { font-size: var(--ork-font-size-lg); font-weight: 700; color: var(--ork-text); margin: 0; }
.ev-img-close-btn { background: none; border: none; font-size: var(--ork-font-size-3xl); color: var(--ork-text-muted); cursor: pointer; padding: 0 4px; }
.ev-img-modal-body { padding: 20px 22px; }
.ev-upload-area {
	display: flex; flex-direction: column; align-items: center; gap: 8px;
	border: 2px dashed var(--ork-input-border); border-radius: var(--ork-radius-lg); padding: 28px 20px;
	cursor: pointer; color: var(--ork-text-secondary); font-size: var(--ork-font-size-md); text-align: center;
	transition: border-color .15s, background .15s;
}
.ev-upload-area:hover { border-color: var(--ork-link-bright); background: var(--ork-alert-info-bg); }
.ev-upload-icon { font-size: var(--ork-font-size-6xl); color: var(--ork-text-hint); }
.ev-upload-area small { font-size: var(--ork-font-size-sm); color: var(--ork-text-hint); }
.ev-img-step-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 14px; }
.ev-crop-wrap { overflow: auto; max-height: 360px; display: flex; justify-content: center; }
.ev-img-form-error { background: var(--ork-alert-danger-bg); border: 1px solid var(--ork-line-danger); color: var(--ork-status-danger); padding: 8px 12px; border-radius: var(--ork-radius-md); font-size: var(--ork-font-size-base); margin-top: 8px; }
.ev-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: var(--ork-radius-md); font-size: var(--ork-font-size-base); font-weight: 600; cursor: pointer; border: 1px solid transparent; }
.ev-btn-outline { background: var(--ork-card-bg); border-color: var(--ork-border-dark); color: var(--ork-text-secondary); }
.ev-btn-outline:hover { background: var(--ork-bg-secondary); }
.ev-btn-white { background: var(--ork-btn-bright-bg); color: var(--ork-text-on-accent); }
.ev-btn-white:hover { background: var(--ork-btn-primary-hover-bg); }
/* revised.css dark .ev-btn-white / .ev-btn-outline are hero-bar styles: Upload lost its fill on the dark modal */
html[data-theme="dark"] .ev-img-modal .ev-btn-outline { background: var(--ork-bg-secondary); color: var(--ork-text); border-color: var(--ork-border); }
html[data-theme="dark"] .ev-img-modal .ev-btn-outline:hover { background: var(--ork-bg-tertiary); }
html[data-theme="dark"] .ev-img-modal .ev-btn-white { background: var(--ork-btn-primary-bg); color: var(--ork-text-on-accent); }
html[data-theme="dark"] .ev-img-modal .ev-btn-white:hover { background: var(--ork-btn-primary-hover-bg); }
</style>

<!-- EvConfig stub for revised.js (image modal needs uir + eventId + canManage) -->
<script>
var EvConfig = {
	uir:                '<?= UIR ?>',
	httpService:        '<?= HTTP_SERVICE ?>',
	canManage:          true,
	canManageSchedule:  false,
	canManageFeast:     false,
	canManageStaff:     false,
	canManageAttendance:false,
	kingdomId:          <?= (int)$kingdomId ?>,
	eventId:            <?= (int)$eventId ?>,
	detailId:           0,
	eventStart:         '',
	eventEnd:           '',
	staffList:          [],
	hasFees:            false,
	fees:               [],
	hasLinks:           false,
	links:              [],
	linksListId:        ''
};
</script>

<!-- Event Logo Upload Modal -->
<div class="ev-img-overlay" id="ev-img-overlay">
	<div class="ev-img-modal">
		<div class="ev-img-modal-header">
			<span class="ev-img-modal-title"><i class="fas fa-image" style="margin-right:8px;color:var(--ork-blue-primary)"></i>Update Event Logo</span>
			<button class="ev-img-close-btn" id="ev-img-close-btn" aria-label="Close">&times;</button>
		</div>
		<div class="ev-img-modal-body" id="ev-img-step-select">
			<label class="ev-upload-area" for="ev-img-file-input">
				<i class="fas fa-cloud-upload-alt ev-upload-icon"></i>
				Click to choose an image
				<small>JPG, PNG &middot; Max 340&nbsp;KB (larger images auto-resized)</small>
			</label>
			<input type="file" id="ev-img-file-input" accept=".jpg,.jpeg,.png,image/jpeg,image/png" style="display:none;" />
			<div id="ev-img-resize-notice" style="font-size:var(--ork-font-size-sm);color:var(--ork-text-muted);min-height:16px;margin-top:6px;"></div>
			<div class="ev-img-form-error" id="ev-img-error" style="display:none;"></div>
			<div style="text-align:center;margin-top:10px">
				<button class="ev-btn ev-btn-outline" id="ev-img-remove-btn" type="button" style="font-size:var(--ork-font-size-sm);padding:4px 14px;border-color:var(--ork-line-danger);color:var(--ork-red-danger);"><i class="fas fa-trash"></i> Remove Logo</button>
			</div>
		</div>
		<div class="ev-img-modal-body" id="ev-img-step-crop" style="display:none;">
			<p style="margin:0 0 10px;font-size:var(--ork-font-size-base);color:var(--ork-text-muted);">Drag inside the crop box to reposition it, or drag the corner handles to resize.</p>
			<div class="ev-crop-wrap"><canvas id="ev-img-canvas"></canvas></div>
			<div class="ev-img-step-actions">
				<button class="ev-btn ev-btn-outline" id="ev-img-back-btn"><i class="fas fa-arrow-left"></i> Choose Different</button>
				<button class="ev-btn ev-btn-white" id="ev-img-upload-btn"><i class="fas fa-upload"></i> Upload</button>
			</div>
		</div>
		<div class="ev-img-modal-body" id="ev-img-step-uploading" style="display:none;text-align:center;padding:40px 20px;">
			<i class="fas fa-spinner fa-spin" style="font-size:var(--ork-font-size-6xl);color:var(--ork-link-bright);"></i>
			<p style="margin-top:12px;color:var(--ork-text-muted);">Uploading&hellip;</p>
		</div>
		<div class="ev-img-modal-body" id="ev-img-step-success" style="display:none;text-align:center;padding:40px 20px;">
			<i class="fas fa-check-circle" style="font-size:var(--ork-font-size-6xl);color:var(--ork-success-bright);"></i>
			<p style="margin-top:12px;color:var(--ork-success-bright);font-weight:600;">Updated! Refreshing&hellip;</p>
		</div>
	</div>
</div>
<?php else: ?>
<style>
.ec-banner-heraldry-col {
	display: flex; flex-direction: column; align-items: center;
	flex-shrink: 0; gap: 6px;
}
.ec-add-image-link {
	display: inline-flex; align-items: center;
	font-size: var(--ork-font-size-xs); font-weight: 600; color: var(--ork-on-dark-faint);
	cursor: not-allowed; white-space: nowrap;
}
</style>
<?php endif; ?>

<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/revised.js?v=<?= filemtime(__DIR__ . '/script/revised.js') ?>"></script>
