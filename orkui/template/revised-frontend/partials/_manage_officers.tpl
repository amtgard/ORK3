<?php
/* =====================================================================
   Manage Officers — reusable, page-agnostic partial
   ---------------------------------------------------------------------
   INCLUDE CONTRACT (set these PHP locals before including):
     $mo_kingdom_id (int)  — the kingdom whose officer positions to manage
     $mo_park_id    (int)  — 0 for the kingdom console, or the park's id
     $mo_can_manage (bool) — must be truthy or this partial renders nothing
     $mo_viewer_id  (int)  — the signed-in player's mundane id, so Vacate,
                             Retire and Transition can tell when the holder
                             is the viewer (0 = unknown; no self warnings)
     $mo_can_edit_history (bool) — OfficerPosition::can_edit_history_for() for
                             this kingdom/park (via the model): the gate the
                             history writes enforce. Decides Edit vs View on the
                             Correct the Rolls tab and whether the "Start date
                             unknown" nudge offers Set it.
   The partial is self-contained: it emits its own CSS, its own JS module,
   its own window.MoConfig, and exposes window.moRefresh() to (re)load and
   render the officer cards into the #mo-cards container. Designed to be
   dropped inside a modal body on ANY revised-frontend page.
   ===================================================================== */
if (empty($mo_can_manage)) return;
$mo_kingdom_id = (int)($mo_kingdom_id ?? 0);
$mo_park_id = (int)($mo_park_id ?? 0);
$mo_viewer_id = (int)($mo_viewer_id ?? 0);
$mo_can_edit_history = !empty($mo_can_edit_history);
// The Officer History page (the ledger with &edit=1); #office-N opens one office.
$mo_rolls_url = UIR . 'Reports/officer_history&KingdomId=' . $mo_kingdom_id . ($mo_park_id > 0 ? '&ParkId=' . $mo_park_id : '');
?>

<!-- ============ Manage Officers — UI ============ -->
<div class="mo-root">
	<div class="mo-tabs" role="tablist" aria-label="Crown Officers">
		<button type="button" class="mo-tab mo-tab-active" id="mo-tabbtn-positions" role="tab"
			aria-selected="true" aria-controls="mo-tabpanel-positions" onclick="crShowTab('positions')">
			<i class="fas fa-user-shield" aria-hidden="true"></i> Offices
		</button>
		<button type="button" class="mo-tab" id="mo-tabbtn-rolls" role="tab"
			aria-selected="false" aria-controls="mo-tabpanel-rolls" onclick="crShowTab('rolls')">
			<i class="fas fa-scroll" aria-hidden="true"></i> Past officers
		</button>
	</div>

	<div class="mo-tabpanel" id="mo-tabpanel-positions" role="tabpanel" aria-labelledby="mo-tabbtn-positions">
	<div class="mo-toolbar">
		<button class="kn-btn kn-btn-primary" id="mo-create-btn" onclick="moOpenCreate()">
			<i class="fas fa-plus"></i> Add an office
		</button>
		<button class="mo-retired-toggle" id="mo-retired-toggle" onclick="moToggleRetired()" style="display:none">
			<i class="fas fa-archive"></i> Retired offices (<span id="mo-retired-count">0</span>)
			<i class="fas fa-chevron-down mo-retired-caret" id="mo-retired-caret"></i>
		</button>
	</div>
	<div id="mo-loading" style="text-align:center;padding:24px;color:var(--ork-text-secondary,#a0aec0)">
		<i class="fas fa-spinner fa-spin"></i> Loading offices...
	</div>
	<!-- Load FAILURE. Deliberately separate from #mo-empty below: "we could not read
	     the positions" and "no positions exist yet" need different words and
	     different next steps. -->
	<div id="mo-error" class="mo-loaderr" style="display:none"></div>
	<div id="mo-cards" style="display:none">
		<!-- Nothing configured at all (no crown AND no supporting offices). -->
		<div class="mo-empty" id="mo-empty" style="display:none">
			<div class="mo-empty-icon"><i class="fas fa-user-shield"></i></div>
			<div class="mo-empty-title">This kingdom&rsquo;s offices aren&rsquo;t set up yet</div>
			<div class="mo-empty-text">
				Officers listed elsewhere on this page aren&rsquo;t linked to an office until one exists here &mdash;
				add the offices your kingdom uses, then appoint the people who hold them.
			</div>
			<button type="button" class="kn-btn kn-btn-primary" id="mo-create-btn-empty" onclick="moOpenCreate()">
				<i class="fas fa-plus" style="margin-right:6px"></i> Add your first office
			</button>
		</div>
		<!-- Re-ordering is drag-only and drag is a pointer gesture, so below the house
		     768px breakpoint the grips are hidden and this replaces them. Display is
		     driven ENTIRELY by the stylesheet (none -> flex at <=768px); moRender only
		     ever sets it to 'none' (nothing configured) or '' (back to the stylesheet). -->
		<div class="mo-reorder-note" id="mo-reorder-note" role="note">
			<i class="fas fa-desktop" aria-hidden="true"></i>
			<span>Visit this page on desktop to re-order your officer hierarchy.</span>
		</div>
		<!-- ONE list: crown and supporting offices render together, ordered by sort
		     order, nesting shown by indentation. Classification is still carried in the
		     data (and edited on the position) — it is only the visual split that is gone,
		     marked inline by the gold crown glyph on the title. -->
		<div class="mo-list" id="mo-cards-list"></div>
		<div class="mo-retired-panel" id="mo-retired-panel" style="display:none">
			<h4 class="mo-group-title"><i class="fas fa-archive"></i> Retired offices</h4>
			<div class="mo-list" id="mo-cards-retired"></div>
		</div>
	</div>
	</div>

	<?php include __DIR__ . '/_correct_the_rolls.tpl'; ?>

	<?php include __DIR__ . '/_officer_transition.tpl'; ?>
</div>

<!-- ============ Manage Officers — Sub-modals ============
     Chrome = the SHARED .ka-overlay / .ka-modal-* classes from admin-console.css
     (the same set the host Manage Officers modal and every other kingdom-admin
     dialog use). It already carries the <=600px full-screen rule and the dark
     palette, which the private copy that used to live here did not. Stacking
     (--z-modal-top / --z-help-overlay, above the host modal) and box width are
     the only local overrides; see the <style> block below. -->

<!-- Create/Edit Position Modal -->
<div id="mo-pos-overlay" class="ka-overlay ka-overlay-top" role="dialog" aria-modal="true" aria-labelledby="mo-pos-title">
	<div class="ka-modal-box ka-modal-box-lg">
		<div class="ka-modal-header">
			<h3 class="ka-modal-title"><i class="fas fa-user-shield" style="margin-right:8px;color:var(--ork-badge-blue-text)"></i><span id="mo-pos-title">Add an office</span></h3>
			<button type="button" class="ka-modal-close" onclick="moClosePos()" aria-label="Close">&times;</button>
		</div>
		<div class="ka-modal-body">
			<!-- Enter submits: the footer Save button is type=submit bound back here
			     with form="mo-pos-form", so the form can live inside the scrolling
			     body without becoming a flex child of the shared box chrome. -->
			<form id="mo-pos-form" autocomplete="off">
				<div class="ka-feedback ka-feedback-err" id="mo-pos-error"></div>
				<input type="hidden" id="mo-pos-id" value="" />

				<div class="ka-field">
					<label for="mo-pos-title-input">Title <span class="ka-req" aria-hidden="true">*</span></label>
					<input type="text" id="mo-pos-title-input" placeholder="e.g. Knight Marshal" autocomplete="off" required aria-required="true" />
				</div>

				<div class="ka-field">
					<label for="mo-pos-alias">Local name <span class="ka-hint">(optional &mdash; what members see instead of the official title)</span></label>
					<input type="text" id="mo-pos-alias" placeholder="Leave blank to use the official title" autocomplete="off" />
				</div>

				<div class="ka-field">
					<label id="mo-pos-class-label">Listed with</label>
					<div class="mo-seg" id="mo-pos-class-seg" role="group" aria-labelledby="mo-pos-class-label">
						<button type="button" class="mo-seg-btn mo-seg-active" data-class="crown" onclick="moSetClass('crown')">Crown Officers</button>
						<button type="button" class="mo-seg-btn" data-class="supporting" onclick="moSetClass('supporting')">Deputies and Other Officers</button>
					</div>
					<div class="mo-pinned-note" id="mo-pos-class-lock" style="display:none">
						<i class="fas fa-lock"></i> One of the five Crown Officers every kingdom has, so this cannot be changed.
					</div>
				</div>

				<div class="ka-field" id="mo-pos-hidevac-wrap">
					<label class="mo-check-label" for="mo-pos-hidevac"><input type="checkbox" id="mo-pos-hidevac" /> <span>Hide this office when vacant <span class="ka-hint">(not for Crown Officers &mdash; the empty office is left off public pages)</span></span></label>
				</div>

				<div class="ka-field">
					<label for="mo-pos-parent">Reports to <span class="ka-hint">(optional &mdash; the office this one is a deputy of)</span></label>
					<select id="mo-pos-parent"><option value="">&mdash; None (top-level) &mdash;</option></select>
				</div>

				<div class="ka-field">
					<label id="mo-pos-rbac-label">What can this officer do?</label>
					<div class="mo-seg" id="mo-pos-rbac-seg" role="group" aria-labelledby="mo-pos-rbac-label">
						<button type="button" class="mo-seg-btn mo-seg-active" data-rbac="existing" onclick="moSetRbacMode('existing')">Same as an existing role</button>
						<button type="button" class="mo-seg-btn" data-rbac="custom" onclick="moSetRbacMode('custom')">Choose each thing</button>
						<button type="button" class="mo-seg-btn" data-rbac="none" onclick="moSetRbacMode('none')">Nothing extra</button>
					</div>
				</div>

				<div class="ka-field" id="mo-pos-none-wrap" style="display:none">
					<div class="mo-pinned-note">This office gives no extra access. It is only listed.</div>
				</div>

				<div class="ka-field" id="mo-pos-role-wrap">
					<label for="mo-pos-role">Role</label>
					<select id="mo-pos-role"><option value="">Loading roles...</option></select>
					<div class="mo-role-desc" id="mo-pos-role-desc"></div>
				</div>

				<div class="ka-field" id="mo-pos-perm-wrap" style="display:none">
					<label id="mo-pos-perm-label">This officer can</label>
					<div class="mo-perm-toolbar">
						<input type="search" id="mo-perm-search" class="mo-perm-search" placeholder="Search..." aria-label="Search what an officer can do">
						<label class="mo-perm-selonly"><input type="checkbox" id="mo-perm-selonly"> Selected only</label>
						<span class="mo-perm-count" id="mo-perm-count" aria-live="polite"></span>
					</div>
					<div class="mo-perm-grid" id="mo-pos-perm-grid" role="group" aria-labelledby="mo-pos-perm-label">
						<div class="mo-muted" style="padding:8px">Loading permissions...</div>
					</div>
					<div class="mo-perm-hint" id="mo-pos-perm-hint"></div>
				</div>
			</form>
		</div>
		<div class="ka-modal-footer">
			<button type="button" class="kn-btn kn-btn-secondary" onclick="moClosePos()">Cancel</button>
			<button type="submit" form="mo-pos-form" class="kn-btn kn-btn-primary" id="mo-pos-save-btn">
				<i class="fas fa-save" style="margin-right:4px"></i> Save office
			</button>
		</div>
	</div>
</div>

<!-- Confirm (Retire / Vacate) Modal -->
<div id="mo-confirm-overlay" class="ka-overlay ka-overlay-topmost" role="dialog" aria-modal="true" aria-labelledby="mo-confirm-title">
	<div class="ka-modal-box ka-modal-box-sm">
		<div class="ka-modal-header">
			<h3 class="ka-modal-title"><i class="fas fa-exclamation-triangle ka-icon-warn" style="margin-right:8px"></i><span id="mo-confirm-title">Confirm</span></h3>
			<button type="button" class="ka-modal-close" onclick="moCloseConfirm()" aria-label="Close">&times;</button>
		</div>
		<div class="ka-modal-body">
			<div class="mo-warn-box" id="mo-confirm-body"></div>
		</div>
		<div class="ka-modal-footer">
			<button type="button" class="kn-btn kn-btn-secondary" id="mo-confirm-cancel" onclick="moCloseConfirm()">Cancel</button>
			<button type="button" class="kn-btn kn-btn-danger" id="mo-confirm-ok" onclick="moConfirmGo()">Confirm</button>
		</div>
	</div>
</div>

<!-- Set Term Start Modal — the one-field editor the "Start date unknown" nudge
     opens (history editors only). It takes season text ("Spring 24", "Mar 2024"),
     reads it back through parseperiod, and saves it as a Period on the seat's OPEN
     ork_officer_history row via edithistory -- on a current row that sets the start
     only. No date-only picker: forcing an exact day is a spec anti-goal; the exact
     day, when known, goes in on the ledger's Calendar mode (linked below). -->
<div id="mo-start-overlay" class="ka-overlay ka-overlay-top" role="dialog" aria-modal="true" aria-labelledby="mo-start-title">
	<div class="ka-modal-box ka-modal-box-sm">
		<div class="ka-modal-header">
			<h3 class="ka-modal-title" id="mo-start-title"><i class="fas fa-calendar-day" style="margin-right:8px;color:var(--ork-badge-blue-text)"></i>Set Term Start</h3>
			<button type="button" class="ka-modal-close" onclick="moCloseStart()" aria-label="Close">&times;</button>
		</div>
		<div class="ka-modal-body">
			<form id="mo-start-form" autocomplete="off">
				<div class="ka-feedback ka-feedback-err" id="mo-start-error"></div>
				<input type="hidden" id="mo-start-pos-id" value="" />
				<input type="hidden" id="mo-start-history-id" value="" />
				<p class="mo-start-lede" id="mo-start-lede"></p>
				<div class="ka-field">
					<label for="mo-start-period">Term Start <span class="ka-req" aria-hidden="true">*</span></label>
					<input type="text" id="mo-start-period" autocomplete="off" spellcheck="false" aria-required="true"
						placeholder="e.g. Spring 24 or Mar 2024" aria-describedby="mo-start-readback" />
					<div class="mo-start-readback" id="mo-start-readback" aria-live="polite"></div>
				</div>
				<p class="mo-start-hint">Know the exact day? <a id="mo-start-ledger" class="mo-start-ledger-link" href="<?= htmlspecialchars($mo_rolls_url . '&edit=1', ENT_QUOTES) ?>">Enter it on the rolls</a> (Calendar mode).</p>
			</form>
		</div>
		<div class="ka-modal-footer">
			<button type="button" class="kn-btn kn-btn-secondary" onclick="moCloseStart()">Cancel</button>
			<button type="submit" form="mo-start-form" class="kn-btn kn-btn-primary" id="mo-start-save-btn">
				<i class="fas fa-save" style="margin-right:4px"></i> Save
			</button>
		</div>
	</div>
</div>

<style>
/* ============ Manage Officers (partial) ============ */
.mo-toolbar { display:flex; align-items:center; gap:10px; margin-bottom:16px; flex-wrap:wrap; }
.mo-retired-toggle {
	margin-left:auto; background:none; border:1px solid #e2e8f0; border-radius:6px;
	padding:7px 12px; font-size:13px; font-weight:600; color:#4a5568; cursor:pointer;
	display:inline-flex; align-items:center; gap:6px;
}
.mo-retired-toggle:hover { background:#f7fafc; }
.mo-retired-caret { transition:transform .15s ease; font-size:11px; }
@media (prefers-reduced-motion:reduce) { .mo-retired-caret { transition:none; } }
.mo-retired-toggle.mo-open .mo-retired-caret { transform:rotate(180deg); }
html[data-theme="dark"] .mo-retired-toggle { border-color:var(--ork-border); color:var(--ork-text-secondary); }
html[data-theme="dark"] .mo-retired-toggle:hover { background:var(--ork-bg-tertiary); color:var(--ork-text); }

.mo-loaderr { background:#fff5f5; border:1px solid #fed7d7; border-radius:6px; padding:10px 14px; color:#c53030; font-size:13px; }
html[data-theme="dark"] .mo-loaderr { background:rgba(252,129,129,0.12); border-color:#fc8181; color:#fc8181; }

.mo-group-title {
	font-size:14px; font-weight:700; color:#2d3748; margin:0 0 12px 0;
	display:flex; align-items:center; gap:8px;
	background:transparent; border:none; padding:0; border-radius:0; text-shadow:none;
}
html[data-theme="dark"] .mo-group-title { color:var(--ork-text); }

/* ---- Rows (one flat, indented list; no crown/supporting split) ---- */
.mo-list { display:flex; flex-direction:column; gap:8px; }

.mo-row {
	display:flex; align-items:flex-start; gap:10px; flex-wrap:wrap;
	background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:9px 12px;
}
html[data-theme="dark"] .mo-row { background:var(--ork-card-bg); border-color:var(--ork-border); }
.mo-row.mo-retired { opacity:0.72; }
/* Crown rows are marked by the gold crown glyph on the title, not by a group heading. */
.mo-row-main { flex:1 1 240px; min-width:0; display:flex; flex-direction:column; gap:4px; }
.mo-row-head { display:flex; align-items:flex-start; gap:8px; }
.mo-title { font-size:14px; font-weight:700; color:#2d3748; line-height:1.3; flex:1; min-width:0; overflow-wrap:anywhere; }
html[data-theme="dark"] .mo-title { color:var(--ork-text); }
.mo-title .mo-crown-glyph { color:#d69e2e; margin-right:5px; }
.mo-title .mo-official { font-size:12px; font-weight:400; color:#718096; }
html[data-theme="dark"] .mo-title .mo-official { color:var(--ork-text-secondary); }
.mo-pinned { color:#a0aec0; font-size:13px; }
html[data-theme="dark"] .mo-pinned { color:var(--ork-text-muted); }

.mo-occupant { font-size:13px; color:#2d3748; }
html[data-theme="dark"] .mo-occupant { color:var(--ork-text); }
.mo-occupant a { color:#2b6cb0; text-decoration:none; }
.mo-occupant a:hover { text-decoration:underline; }
html[data-theme="dark"] .mo-occupant a { color:hsl(210,80%,65%); }
.mo-vacant { font-style:italic; color:#a0aec0; }
html[data-theme="dark"] .mo-vacant { color:var(--ork-text-muted); }
.mo-term { font-size:12px; color:#718096; }
html[data-theme="dark"] .mo-term { color:var(--ork-text-secondary); }

/* Unknown-start-date nudge -- the mechanism that turns the 2026-08-29 backfill's
   honest NULLs into real data. Shown only while this office's occupant has no
   TermStartRaw on file; disappears the moment a start date is saved. */
.mo-nudge {
	display:flex; align-items:center; flex-wrap:wrap; gap:6px; font-size:12px;
	color:#975a16; background:#fffbea; border:1px solid #f6e05e; border-radius:5px;
	padding:4px 8px; margin-top:2px;
}
.mo-nudge i { color:#d69e2e; }
html[data-theme="dark"] .mo-nudge {
	background:rgba(214,158,46,0.12); border-color:rgba(214,158,46,0.45); color:#f6e05e;
}
html[data-theme="dark"] .mo-nudge i { color:#f6e05e; }
.mo-linkbtn {
	background:none; border:none; padding:0; margin:0; font:inherit; font-weight:700;
	color:#2b6cb0; text-decoration:underline; cursor:pointer;
}
.mo-linkbtn:hover, .mo-linkbtn:focus-visible { color:#1a4971; }
.mo-linkbtn:focus-visible { outline:2px solid var(--ork-blue-link); outline-offset:1px; border-radius:2px; }
html[data-theme="dark"] .mo-linkbtn { color:hsl(210,80%,65%); }
html[data-theme="dark"] .mo-linkbtn:hover, html[data-theme="dark"] .mo-linkbtn:focus-visible { color:#fff; }

.mo-start-lede { font-size:13px; color:var(--ork-text-secondary); line-height:1.5; margin:0 0 12px 0; }
.mo-start-readback { min-height:18px; margin-top:4px; font-size:12px; color:var(--ork-text-secondary); }
.mo-start-readback.mo-start-readback-err { color:#9b2c2c; }
html[data-theme="dark"] .mo-start-readback.mo-start-readback-err { color:var(--ork-alert-error-text); }
.mo-start-hint { font-size:12px; color:var(--ork-text-secondary); margin:8px 0 0 0; }
.mo-start-ledger-link { color:var(--ork-blue-link); font-weight:600; }
.mo-nudge-note { color:#744210; font-style:italic; }
html[data-theme="dark"] .mo-nudge-note { color:#faf089; }

/* Actions sit at the END of the row, right-aligned. They wrap under the row body
   before they ever push it sideways — nothing here may make the modal scroll
   horizontally. */
.mo-actions { display:flex; flex-wrap:wrap; gap:6px; margin-top:4px; }
.mo-row-actions { flex:0 1 auto; margin-left:auto; margin-top:0; justify-content:flex-end; align-items:flex-start; }
/* These tips sit at the row's right edge and the host modal box clips horizontal
   overflow, so right-anchor them instead of centring. */
.mo-row-actions [data-tip]:hover::after, .mo-row-actions [data-tip]:focus-visible::after {
	left:auto !important; right:0 !important; transform:none !important;
}
.mo-act-btn {
	background:#edf2f7; border:1px solid #e2e8f0; border-radius:5px; padding:5px 9px;
	font-size:12px; font-weight:600; color:#4a5568; cursor:pointer; display:inline-flex; align-items:center; gap:4px;
}
.mo-act-btn:hover:not(:disabled) { background:#e2e8f0; }
.mo-act-btn:focus-visible { outline:2px solid #3182ce; outline-offset:1px; }
.mo-act-btn:disabled { opacity:0.45; cursor:not-allowed; }
html[data-theme="dark"] .mo-act-btn { background:var(--ork-bg-tertiary); border-color:var(--ork-border); color:var(--ork-text-secondary); }
html[data-theme="dark"] .mo-act-btn:hover:not(:disabled) { background:var(--ork-bg-secondary); color:var(--ork-text); }
.mo-act-danger { color:#c53030; }
html[data-theme="dark"] .mo-act-danger { color:#fc8181; }

/* Reclassify dropdown */
.mo-reclass { position:relative; display:inline-block; }
/* right-anchored: the trigger now lives at the row's right edge, and a left-anchored
   menu ran off the modal box. */
.mo-reclass-menu {
	display:none; position:absolute; top:100%; left:auto; right:0; z-index:50; margin-top:4px;
	background:#fff; border:1px solid #e2e8f0; border-radius:6px; box-shadow:0 4px 12px rgba(0,0,0,0.12);
	min-width:170px; overflow:hidden;
}
.mo-reclass.mo-open .mo-reclass-menu { display:block; }
.mo-reclass-menu button {
	display:block; width:100%; text-align:left; background:none; border:none;
	padding:8px 12px; font-size:13px; color:#2d3748; cursor:pointer;
}
.mo-reclass-menu button:hover { background:#f7fafc; }
html[data-theme="dark"] .mo-reclass-menu { background:var(--ork-card-bg); border-color:var(--ork-border); }
html[data-theme="dark"] .mo-reclass-menu button { color:var(--ork-text); }
html[data-theme="dark"] .mo-reclass-menu button:hover { background:var(--ork-bg-tertiary); }

.mo-retired-panel { border-top:1px dashed #e2e8f0; padding-top:18px; }
html[data-theme="dark"] .mo-retired-panel { border-top-color:var(--ork-border); }

.mo-muted { color:#a0aec0; font-weight:400; font-size:11px; }
html[data-theme="dark"] .mo-muted { color:var(--ork-text-muted); }

/* Checkbox label (modal) */
.mo-check-label { display:flex !important; align-items:flex-start; gap:8px; font-weight:600; color:#4a5568; cursor:pointer; }
.mo-check-label input[type=checkbox] { margin:2px 0 0 0; flex-shrink:0; }
html[data-theme="dark"] .mo-check-label { color:var(--ork-text-secondary); }

/* Nesting is shown by indenting the .mo-children container inside the one list. */
.mo-node { display:flex; flex-direction:column; gap:8px; }
.mo-children { display:flex; flex-direction:column; gap:8px; margin-left:18px; padding-left:14px; border-left:2px solid #e2e8f0; margin-top:8px; }
html[data-theme="dark"] .mo-children { border-left-color:var(--ork-border); }

/* ---- Drag handle + drag state (desktop only; see the <=768px block below) ----
   Native HTML5 drag/drop. The HANDLE is draggable, not the row, so selecting text
   or hitting a button never starts a drag. */
.mo-grip {
	flex:0 0 auto; margin-top:1px; background:none; border:1px solid transparent; border-radius:5px;
	color:#a0aec0; cursor:grab; font-size:13px; line-height:1; padding:5px 4px;
}
.mo-grip:hover { background:#edf2f7; color:#4a5568; }
/* --ork-blue-link, not a literal: #3182ce measures 2.98:1 on the dark card surface
   (--ork-card-bg #2d3748), under the 3:1 minimum for a non-text focus indicator.
   The token is #3182ce in light and #63b3ed in dark (5.25:1). */
.mo-grip:focus-visible { outline:2px solid var(--ork-blue-link); outline-offset:1px; color:#4a5568; }
.mo-grip:active { cursor:grabbing; }
/* Inert placeholder: keeps the row aligned, explains itself, drags nowhere. */
.mo-grip-off { cursor:default; opacity:0.35; }
.mo-grip-off:hover { background:none; color:#a0aec0; }
/* The inert grip's explanation was previously data-tip only -- hover is mouse-only, so a
   screen-reader user got no hint that the row cannot be re-ordered or why. */
.mo-sr-only { position:absolute; width:1px; height:1px; padding:0; margin:-1px; overflow:hidden; clip:rect(0 0 0 0); white-space:nowrap; border:0; }
html[data-theme="dark"] .mo-grip-off:hover { background:none; color:var(--ork-text-muted); }
html[data-theme="dark"] .mo-grip { color:var(--ork-text-muted); }
html[data-theme="dark"] .mo-grip:hover { background:var(--ork-bg-tertiary); color:var(--ork-text); }
html[data-theme="dark"] .mo-grip:focus-visible { color:var(--ork-text); }
.mo-grip[data-tip]:hover::after,
.mo-grip[data-tip]:focus-visible::after { left:0 !important; right:auto !important; transform:none !important; }

.mo-node.mo-dragging > .mo-row { opacity:0.45; }
/* Insertion marker. box-shadow, not a border, so nothing reflows mid-drag. */
.mo-node.mo-drop-before > .mo-row { box-shadow:0 -3px 0 0 #3182ce; }
.mo-node.mo-drop-after  > .mo-row { box-shadow:0  3px 0 0 #3182ce; }
html[data-theme="dark"] .mo-node.mo-drop-before > .mo-row { box-shadow:0 -3px 0 0 #63b3ed; }
html[data-theme="dark"] .mo-node.mo-drop-after  > .mo-row { box-shadow:0  3px 0 0 #63b3ed; }

/* Mobile: no drag handles, one infobox instead. Everything else stays usable. */
.mo-reorder-note {
	display:none; align-items:flex-start; gap:8px; margin-bottom:12px;
	padding:10px 12px; border-radius:8px; font-size:12.5px; line-height:1.45;
	background:var(--ork-badge-blue-bg); color:var(--ork-badge-blue-text);
	border:1px solid var(--ork-badge-blue-bg);
}
.mo-reorder-note i { margin-top:2px; flex-shrink:0; }
@media (max-width:768px) {
	.mo-grip { display:none; }
	.mo-reorder-note { display:flex; }
	.mo-row-actions { margin-left:0; width:100%; justify-content:flex-start; }
	.mo-row-actions [data-tip]:hover::after, .mo-row-actions [data-tip]:focus-visible::after {
		left:0 !important; right:auto !important;
	}
	.mo-children { margin-left:8px; padding-left:10px; }
}
.mo-reports-to { font-size:11px; color:#718096; display:flex; align-items:center; gap:5px; margin-top:-2px; }
.mo-reports-to i { font-size:10px; color:#a0aec0; }
html[data-theme="dark"] .mo-reports-to { color:var(--ork-text-secondary); }
html[data-theme="dark"] .mo-reports-to i { color:var(--ork-text-muted); }

/* Hidden-when-vacant chip */
.mo-chip-hidden {
	align-self:flex-start; display:inline-flex; align-items:center; gap:5px;
	font-size:11px; font-weight:600; color:#718096; background:#edf2f7;
	border:1px solid #e2e8f0; border-radius:10px; padding:2px 8px;
}
.mo-chip-hidden i { font-size:10px; }
html[data-theme="dark"] .mo-chip-hidden { color:var(--ork-text-secondary); background:var(--ork-bg-tertiary); border-color:var(--ork-border); }

/* Segmented controls */
.mo-seg { display:inline-flex; border:1px solid #e2e8f0; border-radius:6px; overflow:hidden; }
.mo-seg-btn {
	background:#fff; border:none; padding:7px 14px; font-size:13px; font-weight:600;
	color:#718096; cursor:pointer; border-right:1px solid #e2e8f0;
}
.mo-seg-btn:last-child { border-right:none; }
.mo-seg-btn.mo-seg-active { background:#2b6cb0; color:#fff; }
.mo-seg-btn:disabled { opacity:0.45; cursor:not-allowed; }
html[data-theme="dark"] .mo-seg { border-color:var(--ork-border); }
html[data-theme="dark"] .mo-seg-btn { background:var(--ork-bg-tertiary); color:var(--ork-text-secondary); border-right-color:var(--ork-border); }
html[data-theme="dark"] .mo-seg-btn.mo-seg-active { background:#3182ce; color:#fff; }

.mo-pinned-note { font-size:12px; color:#718096; margin-top:6px; display:flex; align-items:center; gap:6px; }
html[data-theme="dark"] .mo-pinned-note { color:var(--ork-text-secondary); }

.mo-role-desc { font-size:12px; color:#718096; margin-top:6px; min-height:1em; }
html[data-theme="dark"] .mo-role-desc { color:var(--ork-text-secondary); }

/* Permission grid */
.mo-perm-grid { max-height:240px; overflow-y:auto; border:1px solid #e2e8f0; border-radius:6px; padding:10px 12px; }
html[data-theme="dark"] .mo-perm-grid { border-color:var(--ork-border); background:var(--ork-bg-tertiary); }
.mo-perm-cat { margin-bottom:12px; }
.mo-perm-cat:last-child { margin-bottom:0; }
/* Toolbar over the grid: the builder offers 71 keys, so finding one -- or answering
   "what does this office grant?" -- needs a filter, a count and a selected-only view
   rather than a scan of the whole list. */
.mo-perm-toolbar { display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:6px; }
.mo-perm-search { flex:1 1 160px; min-width:0; font-size:12.5px; padding:5px 8px;
	border:1px solid #e2e8f0; border-radius:6px; background:#fff; color:#2d3748; }
html[data-theme="dark"] .mo-perm-search { border-color:var(--ork-border); background:var(--ork-bg-tertiary); color:var(--ork-text); }
.mo-perm-selonly { display:inline-flex; align-items:center; gap:5px; font-size:12px; color:#4a5568; cursor:pointer; white-space:nowrap; }
html[data-theme="dark"] .mo-perm-selonly { color:var(--ork-text-secondary); }
.mo-perm-count { font-size:11.5px; font-weight:600; color:#718096; white-space:nowrap; }
html[data-theme="dark"] .mo-perm-count { color:var(--ork-text-muted); }
.mo-perm-cat-head { display:flex; align-items:baseline; justify-content:space-between; gap:8px; }
.mo-perm-catbtns { display:flex; gap:6px; flex-shrink:0; }
/* Size delta only -- these are .mo-linkbtn, which already carries the link
   colour plus the :hover / :focus-visible states in both themes. */
.mo-perm-catbtn { font-size:11px; font-weight:600; }
.mo-perm-empty { font-size:12.5px; color:#718096; padding:8px 2px; }
html[data-theme="dark"] .mo-perm-empty { color:var(--ork-text-muted); }
/* Headings are the controller's officer-facing group labels ("Kingdom Settings",
   not the raw "config" slug), so they are NOT uppercased here. */
.mo-perm-cat-title { font-size:12px; font-weight:700; color:#4a5568; margin-bottom:6px; }
html[data-theme="dark"] .mo-perm-cat-title { color:var(--ork-text-secondary); }
.mo-perm-item { margin-bottom:9px; }
.mo-perm-item:last-child { margin-bottom:0; }
.mo-perm-label { display:flex; align-items:flex-start; gap:7px; font-size:13px; color:#2d3748; cursor:pointer; }
html[data-theme="dark"] .mo-perm-label { color:var(--ork-text); }
.mo-perm-label input { margin:2px 0 0 0; flex-shrink:0; }
.mo-perm-name { font-weight:600; }
.mo-perm-desc { font-size:11.5px; color:#718096; line-height:1.45; margin:2px 0 0 22px; }
html[data-theme="dark"] .mo-perm-desc { color:var(--ork-text-muted); }
/* Scope chip. The builder now offers park-, event- and unit-scope permissions, not
   only kingdom ones -- a kingdom-held office genuinely can carry them, because a
   kingdom-scope grant resolves downward through the RBAC cascade. The chip says which
   things the permission reaches, so "Manage Attendance" does not read as something that
   happens at the kingdom rather than in its parks. What it reaches depends on where the
   console is: this partial is also included by _park_admin_modals.tpl, so the tip text is
   built from MoConfig.parkId (see moScopeTip()) rather than asserting kingdom-wide reach
   unconditionally. On the kingdom console, kingdom-scope keys get no chip -- marking the
   default adds noise to two thirds of the list; on a park console they DO get one, since
   there "no chip" would read as "park-level". */
.mo-perm-scope { display:inline-block; margin-left:6px; padding:0 5px; border-radius:3px;
	background:#edf2f7; color:#4a5568; font-size:9.5px; font-weight:700;
	text-transform:uppercase; letter-spacing:0.04em; vertical-align:middle; }
html[data-theme="dark"] .mo-perm-scope { background:var(--ork-bg-tertiary); color:var(--ork-text-secondary); }
/* The chip's tip is a sentence, and the generic [data-tip] rule in revised.css
   (min-width:max-content) would render it as one non-wrapping line. It also sits
   inside .mo-perm-grid, which scrolls, so an upward tip is cut off by the
   scroller's top edge. Force wrapping, cap the width and flip the tip downward
   and left-anchored. !important because the generic rule's specificity beats a
   plain class (same precedent as .kn-emod-check-label in revised.css). */
.mo-perm-scope[data-tip]:hover::after,
.mo-perm-scope[data-tip]:focus-visible::after {
	min-width:0 !important; max-width:220px !important; white-space:normal !important;
	bottom:auto !important; top:calc(100% + 6px) !important;
	left:0 !important; transform:none !important;
}
.mo-perm-hint { font-size:11.5px; color:#718096; margin-top:6px; }
html[data-theme="dark"] .mo-perm-hint { color:var(--ork-text-muted); }

/* Warning box (confirm modal) */
.mo-warn-box { font-size:14px; color:#2d3748; line-height:1.5; }
html[data-theme="dark"] .mo-warn-box { color:var(--ork-text); }
.mo-warn-box p { margin:0 0 10px; }
.mo-warn-box p:last-child { margin-bottom:0; }
/* The "this is your own office" line: the one sentence in the dialog that must not
   be skimmed past, so it carries the warning hue rather than body text. */
.mo-warn-box .mo-self-warn { color:#9c4221; font-weight:600; }
html[data-theme="dark"] .mo-warn-box .mo-self-warn { color:#fbd38d; }

/* ---- Sub-modal chrome ----------------------------------------------------
   The three sub-modals above carry NO private chrome. They use the shared
   admin-console.css set end to end: .ka-overlay (+ .ka-overlay-top /
   .ka-overlay-topmost for stacking above the host modal), .ka-modal-box
   (+ -sm/-md/-lg for width), .ka-modal-header/-title/-close/-body/-footer,
   .ka-field/.ka-field-row/.ka-hint/.ka-req and .ka-feedback. That set already
   carries the <=600px full-screen rule and the dark palette, neither of which
   the private .mo-modal-* copy that used to live here had. Do NOT re-add
   header/body/footer/field/width/z-index rules below. */

/* Empty state: NO positions configured at all. Deliberately distinct from
   #mo-error, which keeps its own copy for a load failure — "nothing is set up"
   and "we could not read what is set up" are different problems. Token-driven,
   so one declaration each covers light AND dark and there is no
   html[data-theme="dark"] block to keep in sync. */
.mo-empty {
	display:flex; flex-direction:column; align-items:center; text-align:center;
	gap:10px; padding:38px 20px; border-radius:10px;
	border:1px dashed var(--ork-border-dark); background:var(--ork-bg-secondary);
}
.mo-empty-icon {
	width:56px; height:56px; border-radius:50%; font-size:22px;
	background:var(--ork-badge-blue-bg); color:var(--ork-badge-blue-text);
	display:flex; align-items:center; justify-content:center;
}
.mo-empty-title { font-size:16px; font-weight:700; color:var(--ork-text); }
.mo-empty-text { font-size:13px; color:var(--ork-text-muted); line-height:1.55; max-width:52ch; }
.mo-empty .kn-btn { margin-top:4px; }

/* Occupant name link (one office, one holder — the card-level Vacate/Transition
   buttons act on them, so there is no per-holder control on this row). */
.mo-occ-name { overflow-wrap:anywhere; }

/* ============ Tabs (Positions / Correct the Rolls) ============ */
.mo-tabs { display:flex; align-items:center; gap:4px; margin-bottom:16px; border-bottom:1px solid #e2e8f0; }
html[data-theme="dark"] .mo-tabs { border-bottom-color:var(--ork-border); }
.mo-tab {
	background:none; border:none; border-bottom:2px solid transparent; margin-bottom:-1px;
	padding:9px 14px; font-size:13px; font-weight:600; color:#718096; cursor:pointer;
	display:inline-flex; align-items:center; gap:6px;
}
.mo-tab:hover { color:#2d3748; }
.mo-tab:focus-visible { outline:2px solid var(--ork-blue-link); outline-offset:-2px; border-radius:3px 3px 0 0; }
.mo-tab.mo-tab-active { color:#2b6cb0; border-bottom-color:#2b6cb0; }
html[data-theme="dark"] .mo-tab { color:var(--ork-text-secondary); }
html[data-theme="dark"] .mo-tab:hover { color:var(--ork-text); }
html[data-theme="dark"] .mo-tab.mo-tab-active { color:#63b3ed; border-bottom-color:#63b3ed; }
.mo-tabpanel[hidden] { display:none; }
@media (max-width:768px) {
	.mo-tabs { overflow-x:auto; }
}

</style>

<!-- ============ Manage Officers — JS module ============ -->
<script>
window.MoConfig = { kingdomId: <?= (int)$mo_kingdom_id ?>, parkId: <?= (int)$mo_park_id ?>, viewerId: <?= (int)$mo_viewer_id ?>, canManage: true, uir: '<?= UIR ?>',
		canEditHistory: <?= $mo_can_edit_history ? 'true' : 'false' ?>, rollsUrl: <?= json_encode($mo_rolls_url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> };
	/* The z-index an autocomplete dropdown must carry to clear the modal scale.
	   Derived from the token scale (--z-modal-top + 1) rather than hardcoded: this
	   value is an INLINE style, so a literal 10001 beats -- and defeats -- the
	   stylesheet rule admin-console.css sets for .ka-field-ac .kn-ac-results, and
	   lands BELOW the .ka-overlay / .ka-overlay-top modals (10100 / 10200), which
	   is the dropdown-behind-the-modal bug. Same derivation as revised.js.
	   Computed once; the literal is only a fallback if tokens.css is absent. */
	if (typeof window.tnAcZIndex !== 'function') {
		window.tnAcZIndex = (function () {
			var cached = null;
			return function () {
				if (cached !== null) return cached;
				var top = 0;
				try {
					top = parseInt(getComputedStyle(document.documentElement)
						.getPropertyValue('--z-modal-top'), 10);
				} catch (e) { top = 0; }
				cached = (top > 0) ? (top + 1) : 10201;
				return cached;
			};
		})();
	}
	if (typeof window.tnFixedAcPosition !== 'function') {
	  window.tnFixedAcPosition = function (input, dropdown) {
	    if (!input || !dropdown) return;
	    var r = input.getBoundingClientRect();
	    dropdown.style.position = 'fixed';
	    dropdown.style.top = (r.bottom + 2) + 'px';
	    dropdown.style.left = r.left + 'px';
	    dropdown.style.width = r.width + 'px';
	    dropdown.style.zIndex = String(window.tnAcZIndex());
	  };
	}

/* Guarded flatpickr loader — don't double-load if already on the page. */
(function() {
	if (!document.querySelector('link[href*="flatpickr"]')) {
		var l = document.createElement('link');
		l.rel = 'stylesheet';
		l.href = 'https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css';
		document.head.appendChild(l);
	}
	if (!window.flatpickr && !document.querySelector('script[src*="flatpickr"]')) {
		var s = document.createElement('script');
		s.src = 'https://cdn.jsdelivr.net/npm/flatpickr';
		document.head.appendChild(s);
	}
})();

(function() {
	// IIFE guard: config flag, NOT getElementById (external scripts load before modal HTML exists)
	if (!window.MoConfig || !MoConfig.canManage) return;

	var UIR        = MoConfig.uir || '';
	function base() { return UIR + 'OfficerAdminAjax/officer/' + MoConfig.kingdomId + '/'; }
	function searchUrl(q) { return UIR + 'KingdomAjax/playersearch/' + MoConfig.kingdomId + '&q=' + encodeURIComponent(q) + '&scope=own&include_inactive=1'; }

	var moData  = { crown: [], supporting: [], retired: [] };
	// Capability, not scope: whether THIS user holds kingdom-scope position-management
	// authority, as reported by actionList's CanManagePositions (mirrors the controller's
	// 'position' family gate, which is always kingdom-scoped regardless of ParkId). A
	// park-only officer gets false here and the create/edit/reclassify/retire/reinstate/
	// reorder controls are hidden rather than left as dead buttons that 400 on click.
	// SEEDED PER CONSOLE, and deliberately not a flat `true`: the create button lives in
	// .mo-toolbar, OUTSIDE #mo-cards, so it paints before the first list response lands --
	// a flat true left it live-and-refusing in that window, and left it live FOREVER when
	// the list load failed. The kingdom console seeds true because Admin_kingdom.tpl
	// already requires kingdom.officer.position.manage just to render this partial, so it
	// never flashes hidden; a park console seeds false and reveals only if the server says
	// so. Hide-then-reveal is the safe direction for a control backed by an authority check.
	var moCanManagePositions = !MoConfig.parkId;
	var moRoles = null;
	var moPerms = null;
	var moEditId = 0;       // 0 = create mode
	var moPinnedClass = false;
	var moClass = 'crown';
	var moRbacMode = 'existing';
	var moStartRead = { seq: 0, text: '', ok: false }; // the Set Term Start dialog's latest read-back
	var moConfirmFn = null;
	var moRetiredOpen = false;
	var moPosKeys = [];         // permission keys the position being edited already has
	var moPosIsCustom = false;  // that position owns its own permission set (RbacMode custom)
	var moPermDirty = false;    // the user has ticked/unticked in THIS modal session

	function esc(s) {
		if (s === null || s === undefined) return '';
		var d = document.createElement('div'); d.appendChild(document.createTextNode(String(s))); return d.innerHTML;
	}
	// esc() escapes &<> only (textContent round-trip). Attribute values also need the
	// quotes escaped or a persona containing one breaks out of the attribute.
	function escAttr(s) {
		return esc(s).replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}
	// Each end arrives as the domain's label (TermStartLabel: "Spring 2024",
	// "Winter 2022–23", or the exact date as "Aug 26, 2026"), the same words the
	// Officer History page uses; the date-only TermStart is only a fallback. A
	// genuinely unknown end yields '' and the caller omits the whole line.
	function termLine(o) {
		var start = esc(o.TermStartLabel || o.TermStart || '');
		var end   = esc(o.TermEndLabel || o.TermEnd || '');
		if (!start && !end) return '';
		if (start && end)   return 'Term: ' + start + ' \u2013 ' + end;
		if (start)          return 'Term: ' + start + ' \u2013 present';
		return 'Term ended ' + end;
	}
	// One office, one person. Kept as a list-returning helper so the callers
	// that iterate do not all have to change shape.
	function occupantsOf(pos) {
		return (pos && pos.Occupant && pos.Occupant.MundaneId) ? [pos.Occupant] : [];
	}
	// Is this occupant the signed-in player? Vacate, Retire and Transition all end the
	// holder's office -- and with it whatever access the office gives -- the moment they
	// succeed, so each one says so differently when the holder is the viewer.
	function isViewer(occ) {
		var me = parseInt(MoConfig.viewerId, 10) || 0;
		return me > 0 && !!occ && (parseInt(occ.MundaneId, 10) || 0) === me;
	}
	// The other Crown offices this person holds here: holding two is allowed and usually a slip.
	function crownOfficesOf(mundaneId, exceptPositionId) {
		return (moData.crown || []).filter(function(p) {
			return parseInt(p.PositionId, 10) !== parseInt(exceptPositionId, 10)
				&& occupantsOf(p).some(function(o) { return parseInt(o.MundaneId, 10) === parseInt(mundaneId, 10); });
		}).map(function(p) { return p.DisplayTitle || p.Title; });
	}
	// After the viewer ends their own office, this console may no longer be theirs to
	// see (the front door re-checks on load), so reload rather than re-render a list
	// whose controls may now all refuse.
	function moSelfEnded(officeName) {
		moShowConfirm('Your Office Has Ended',
			'<p>You are no longer <strong>' + esc(officeName) + '</strong>. The access it gave you has ended; reloading&hellip;</p>',
			'OK', function() { location.reload(); });
		setTimeout(function() { location.reload(); }, 1800);
	}
	// .ka-feedback is display:none in the stylesheet, so showing it needs an explicit
	// 'block' — style.display = '' would fall back to the stylesheet's none.
	function moFormError(id, message) {
		var el = document.getElementById(id);
		if (!el) return;
		el.textContent = message;
		el.style.display = 'block';
	}
	function moClearFormError(id) {
		var el = document.getElementById(id);
		if (el) el.style.display = 'none';
	}

	// Show/hide the controls that only a kingdom-scope position manager can use.
	// Called after EVERY list outcome -- success, error payload, and network failure --
	// not just success. On a failed load moCanManagePositions keeps its seeded value, and
	// applying it there is what stops a park console's create button from surviving a
	// failed refresh as a live control. The server gate is authoritative in all cases;
	// this only keeps the UI from offering what it would refuse.
	function moApplyCapability() {
		['mo-create-btn', 'mo-create-btn-empty'].forEach(function(id) {
			var el = document.getElementById(id);
			if (el) el.style.display = moCanManagePositions ? '' : 'none';
		});
		// The mobile note advertises re-ordering. Without the authority there are no grips
		// at any width, so the note would promise a desktop capability that does not exist.
		// Clearing the inline style hands display back to the stylesheet's <=768px rule
		// rather than forcing it visible -- see the markup comment on the note itself.
		var note = document.getElementById('mo-reorder-note');
		if (note && !moCanManagePositions) { note.style.display = 'none'; }
	}

	// ---------- Load + render ----------
	function moLoad() {
		var loadingEl = document.getElementById('mo-loading');
		var contentEl = document.getElementById('mo-cards');
		var errorEl   = document.getElementById('mo-error');
		if (!loadingEl) return; // partial not in DOM yet
		loadingEl.style.display = '';
		contentEl.style.display = 'none';
		errorEl.style.display = 'none';
		// $.getJSON is GET-only (no body), so ParkId has to ride the query string here --
		// moPost()'s POST-body injection can't reach this call. The controller reads
		// $_POST['ParkId'] ?? $_GET['ParkId'], and the domain query itself keys off
		// $park_id, so without this a park console would silently get the KINGDOM's
		// officer list back. Kingdom console: MoConfig.parkId is 0, so this is a no-op
		// and the URL is byte-identical to before.
		$.getJSON(base() + 'list' + (MoConfig.parkId ? '&ParkId=' + MoConfig.parkId : ''), function(resp) {
			loadingEl.style.display = 'none';
			if (!resp || resp.status !== 0) {
				// Same hazard as the .fail() path below: moRender() -- the only other place
				// the lock is released -- is not reached, so a single non-zero status here
				// would wedge every later drag/arrow re-order until the page is reloaded.
				moReorderBusy = false;
				moFocusGripPid = 0;
				errorEl.textContent = (resp && resp.error) ? resp.error : 'The offices could not be loaded.';
				errorEl.style.display = '';
				moApplyCapability();
				return;
			}
			moData = resp.data || { crown: [], supporting: [], retired: [] };
			moCanManagePositions = !!moData.CanManagePositions;
			moApplyCapability();
			moRender();
			contentEl.style.display = '';
		}).fail(function() {
			// moRender() is not reached on this path, so release the re-order lock here or a
			// single failed refresh wedges every subsequent drag until the page is reloaded.
			moReorderBusy = false;
			loadingEl.style.display = 'none';
			errorEl.textContent = 'The offices could not be loaded. Check your connection and try again.';
			errorEl.style.display = '';
			moApplyCapability();
		});
	}
	// Public refresh: (re)load + render the cards into #mo-cards.
	window.moRefresh = moLoad;

	// ---------- Bridges for the Officer Transition wizard and the Correct the
	// Rolls tab ----------
	// _officer_transition.tpl and _correct_the_rolls.tpl both render into this
	// same modal, but each has its own <script> tag, a separate closure — these
	// small, pure/read-only helpers are exposed so they reuse THIS module's AJAX,
	// notice UI and position lookup rather than inventing a second copy (and a
	// second error path). All are `function` declarations above, so hoisting
	// makes this assignment valid even though it runs before their definitions.
	window.moPost          = moPost;
	window.moShowNotice    = moShowNotice;
	window.moShowConfirm   = moShowConfirm;
	window.moFindPosition  = findPos;
	window.moOccupancyOf   = occupantsOf;
	window.moEsc           = esc;
	window.moBase          = base;
	window.moSearchUrl     = searchUrl;
	window.moIsViewer      = isViewer;
	window.moCrownOfficesOf = crownOfficesOf;
	window.moSelfEnded     = moSelfEnded;

	// One office, one occupant. The card-level Vacate button (see rowHtml) already
	// removes them, so there is no separate per-holder control here.
	function occupantLine(pos) {
		var occs = occupantsOf(pos);
		if (!occs.length) return '<div class="mo-occupant"><span class="mo-vacant">(Vacant)</span></div>';
		var o = occs[0];
		var mid = parseInt(o.MundaneId, 10) || 0;
		var name = o.Persona || 'Unknown';
		var html = '<div class="mo-occupant"><a href="' + UIR + 'Player/profile/' + mid + '" class="mo-occ-name">' + esc(name) + '</a></div>';
		var term = termLine(o);
		if (term) html += '<div class="mo-term">' + term + '</div>';
		// The only consumer of the 2026-08-29 backfill's honest NULLs: this office's
		// occupant has no recorded start at all -- no date AND no season (a season
		// start entered on the rolls is a known start). History editors can record
		// it here on the seat's open row; with no open row there is nothing to edit
		// yet. Anyone else is told whose permission it takes.
		if (o.TermStartOrdinal == null) {
			var pid = parseInt(pos.PositionId, 10) || 0;
			var act;
			if (!MoConfig.canEditHistory) {
				act = '<span class="mo-nudge-note">(ask someone who can correct past officers)</span>';
			} else if (parseInt(o.TermHistoryId, 10) > 0) {
				act = '<button type="button" class="mo-linkbtn" onclick="moSetStart(' + pid + ')">Set it</button>';
			} else {
				// No open row to edit, and the ledger's synthetic seat row only points
				// back here, so there is nothing to link: say so.
				act = '';
			}
			html += '<div class="mo-nudge">'
			     +  '<i class="fas fa-circle-question" aria-hidden="true"></i> Start date not recorded ' + act
			     +  '</div>';
		}
		return html;
	}

	// Drag handle. A <span role=button tabindex=0> rather than a <button>: form
	// controls have browser-specific drag quirks, and this way the same element is
	// both the pointer handle and the keyboard re-order control (arrow keys).
	// effParentId is the parent this row is DRAWN under. It differs from the row's real
	// ParentPositionId only when that parent is not in the visible set — a child of a
	// RETIRED office, which RetirePosition deliberately does not reparent. The server's
	// ReorderSiblings refuses a group its parent_position_id does not match, so such a
	// row gets an inert placeholder instead of a handle that could only ever error.
	function gripHtml(pos, effParentId) {
		// Re-ordering is part of the 'position' family (kingdom-scoped, see the
		// controller's Blocker-2 fix); a park-only officer has no group to drag
		// within, so omit the handle entirely rather than render one that 400s.
		if (!moCanManagePositions) return '';
		var pid      = parseInt(pos.PositionId, 10);
		var realPar  = parseInt(pos.ParentPositionId || 0, 10) || 0;
		if (realPar !== (parseInt(effParentId || 0, 10) || 0)) {
			return '<span class="mo-grip mo-grip-off"' +
				' data-tip="This office reports to a retired office, so it cannot be moved here. Change its “Reports to” first.">' +
				'<i class="fas fa-grip-vertical" aria-hidden="true"></i>' +
				'<span class="mo-sr-only">This office reports to a retired office, so it cannot be moved here. Change its Reports to setting first.</span>' +
				'</span>';
		}
		var label = 'Re-order ' + (pos.DisplayTitle || pos.Title || 'this office') +
		            ' among the offices at its level: drag, or press the up and down arrow keys';
		return '<span class="mo-grip" role="button" tabindex="0" draggable="true" data-pid="' + pid + '"' +
			' data-tip="Drag to change the order, or use the up and down arrow keys"' +
			' aria-label="' + escAttr(label) + '"><i class="fas fa-grip-vertical" aria-hidden="true"></i></span>';
	}

	function rowHtml(pos, effParentId) {
		var isCrown  = pos.Classification === 'crown';
		var isPinned = parseInt(pos.IsPinned, 10) === 1;
		var pid = parseInt(pos.PositionId, 10);
		// occupantsOf() drops a MundaneId=0 row. Vacating a supporting office's
		// holder blanks the occupancy row rather than deleting it, so reading
		// pos.Occupant directly would still count that office as filled.
		var holders = occupantsOf(pos);
		var filled = holders.length > 0;

		var titleHtml = '';
		if (isCrown) titleHtml += '<i class="fas fa-crown mo-crown-glyph"></i>';
		titleHtml += esc(pos.DisplayTitle || pos.Title);
		// muted official title when alias differs
		if (pos.TitleAlias && pos.Title && pos.TitleAlias !== pos.Title && (pos.DisplayTitle || '') !== (pos.Title || '')) {
			titleHtml += ' <span class="mo-official">(' + esc(pos.Title) + ')</span>';
		}
		var lock = isPinned ? '<span class="mo-pinned" data-tip="One of the five Crown Officers every kingdom has, so this cannot be changed"><i class="fas fa-lock"></i></span>' : '';

		// actions
		var acts = '';
		// One office, one holder: Transition closes the outgoing term and opens the
		// incoming one in a single wizard; Appoint is the same wizard starting at its
		// second step, since a vacant office has no outgoing term to close.
		if (filled) {
			acts += '<button class="mo-act-btn" onclick="otOpen(' + pid + ',\'transition\')"><i class="fas fa-people-arrows"></i> Change officer</button>';
			acts += '<button class="mo-act-btn" data-tip="Ends the current term now and removes the access that came with the office. To hand the office on, use Change officer." onclick="moVacate(' + pid + ')"><i class="fas fa-user-minus"></i> Vacate</button>';
		} else {
			acts += '<button class="mo-act-btn" onclick="otOpen(' + pid + ',\'appoint\')"><i class="fas fa-user-plus"></i> Appoint</button>';
		}
		// Edit/Reclassify/Retire all belong to the 'position' family, which the
		// controller gates at KINGDOM scope regardless of ParkId (Blocker 2 fix) --
		// so a park-only officer never has authority to reach them. Hide rather than
		// render disabled: unlike the isPinned disabled states above (a core office
		// that NO ONE may reclassify/retire), this is per-USER, and a button that is
		// merely greyed out here would still read as "maybe if I ask nicely."
		if (moCanManagePositions) {
			acts += '<button class="mo-act-btn" onclick="moOpenEdit(' + pid + ')"><i class="fas fa-pencil-alt"></i> Edit</button>';

			// reclassify dropdown
			if (isPinned) {
				acts += '<button class="mo-act-btn" disabled data-tip="One of the five Crown Officers every kingdom has, so this cannot be changed"><i class="fas fa-exchange-alt"></i> Move</button>';
			} else {
				var target = isCrown ? 'supporting' : 'crown';
				var targetLabel = isCrown ? 'Move to Deputies and Other Officers' : 'Move to Crown Officers';
				acts += '<span class="mo-reclass" id="mo-reclass-' + pid + '">' +
				        '<button class="mo-act-btn" onclick="moToggleReclass(' + pid + ')"><i class="fas fa-exchange-alt"></i> Move</button>' +
				        '<div class="mo-reclass-menu"><button onclick="moReclassify(' + pid + ',\'' + target + '\')">' + targetLabel + '</button></div>' +
				        '</span>';
			}

			// retire
			if (isPinned) {
				acts += '<button class="mo-act-btn mo-act-danger" disabled data-tip="One of the five Crown Officers every kingdom has, so this cannot be changed"><i class="fas fa-archive"></i> Retire</button>';
			} else {
				acts += '<button class="mo-act-btn mo-act-danger" onclick="moRetire(' + pid + ')"><i class="fas fa-archive"></i> Retire</button>';
			}
		}

		// Reports-to caption (when this card has a parent that exists somewhere).
		// When the row is NOT rendered beneath that parent -- its parent is retired, so
		// RetirePosition left the child pointing at a position that is no longer in the
		// active tree -- the row sits at top level while still claiming to report to
		// someone. Say why, inline: the grip's tooltip explains it too, but a tooltip is
		// hover-only and this contradiction is visible at rest.
		var reportsTo = '';
		var parentId = parseInt(pos.ParentPositionId || 0, 10);
		if (parentId) {
			var parent = findPos(parentId);
			if (parent) {
				var nestedUnderParent = parentId === (parseInt(effParentId || 0, 10) || 0);
				var parentGone = !nestedUnderParent && (moData.retired || []).some(function (r) {
					return parseInt(r.PositionId, 10) === parentId;
				});
				reportsTo = '<div class="mo-reports-to"><i class="fas fa-level-up-alt fa-rotate-90"></i> Reports to '
					+ esc(parent.DisplayTitle || parent.Title)
					+ (parentGone ? ' (retired)' : '') + '</div>';
			}
		}

		// Hidden-when-vacant chip: supporting + flagged + currently vacant
		var hiddenChip = '';
		if (!isCrown && parseInt(pos.HideWhenVacant || 0, 10) === 1 && !filled) {
			hiddenChip = '<span class="mo-chip-hidden" data-tip="This office is hidden from public displays while vacant"><i class="fas fa-eye-slash"></i> Hidden when vacant</span>';
		}

		// Row order: handle, body, then the actions at the END, right-aligned.
		return '<div class="mo-row">' +
			gripHtml(pos, effParentId) +
			'<div class="mo-row-main">' +
				'<div class="mo-row-head"><div class="mo-title">' + titleHtml + '</div>' + lock + '</div>' +
				reportsTo +
				occupantLine(pos) +
				hiddenChip +
			'</div>' +
			'<div class="mo-actions mo-row-actions">' + acts + '</div>' +
			'</div>';
	}

	function retiredRowHtml(pos) {
		var pid = parseInt(pos.PositionId, 10);
		var titleHtml = (pos.Classification === 'crown' ? '<i class="fas fa-crown mo-crown-glyph"></i>' : '') + esc(pos.DisplayTitle || pos.Title);
		// No drag handle: retired positions are not part of the live hierarchy.
		return '<div class="mo-row mo-retired">' +
			'<div class="mo-row-main">' +
				'<div class="mo-row-head"><div class="mo-title">' + titleHtml + '</div></div>' +
				// RetiredAt already arrives human-formatted from the controller; re-parsing it
				// as ISO produced a truncated string ("Aug 26, 20").
				'<div class="mo-term">Retired' + (pos.RetiredAt ? ' ' + esc(pos.RetiredAt) : '') + '</div>' +
			'</div>' +
			// Reinstate is in the controller's 'position' permission family, which is gated at
			// KINGDOM scope -- so a park-only officer would get {status:5} on click. Retired rows
			// still LIST for them (the payload is legitimately theirs to read); only the action
			// is withheld.
			(moCanManagePositions
				? '<div class="mo-actions mo-row-actions"><button class="mo-act-btn" onclick="moReinstate(' + pid + ')"><i class="fas fa-undo"></i> Bring back</button></div>'
				: '') +
			'</div>';
	}

	// Build a parent->children tree over the WHOLE active set (crown + supporting in
	// one list), then render nested. A position whose ParentPositionId is null/0, or
	// whose parent is not in the visible set (retired, deleted), renders as top-level
	// (never dropped). Recursive.
	// Ties on sort_order fall back to crown-first then title so the initial order is
	// deterministic — the server orders by (classification, sort_order) per group, so
	// merged rows can collide on sort_order until they are dragged into place.
	function sortBySort(a, b) {
		var d = (parseInt(a.SortOrder || 0, 10)) - (parseInt(b.SortOrder || 0, 10));
		if (d) return d;
		var ac = (a.Classification === 'crown') ? 0 : 1;
		var bc = (b.Classification === 'crown') ? 0 : 1;
		if (ac !== bc) return ac - bc;
		return String(a.DisplayTitle || a.Title || '').localeCompare(String(b.DisplayTitle || b.Title || ''));
	}
	function renderGroupTree(list) {
		if (!list || !list.length) return '';
		var byId = {};
		list.forEach(function(p) { byId[parseInt(p.PositionId, 10)] = p; });
		var childrenOf = {};   // parentId -> [pos]
		var roots = [];
		list.forEach(function(p) {
			var par = parseInt(p.ParentPositionId || 0, 10);
			if (par && byId[par]) { (childrenOf[par] = childrenOf[par] || []).push(p); }
			else { roots.push(p); }    // top-level, or parent in another group / missing
		});
		// Orphans -- a row whose real parent is retired, so it is drawn at top level but
		// cannot be re-ordered -- sort to the END of the roots. They are excluded from the
		// reorder payload (they would make the server reject the whole batch), so the ids
		// that ARE sent get renumbered 10/20/30 while an orphan keeps its old value. Left
		// interleaved, a row dropped "above" an orphan would reappear below it after the
		// refresh. Parked at the end, the draggable rows form one contiguous run and what
		// was dropped is what is saved.
		roots.sort(function (a, b) {
			var ao = (parseInt(a.ParentPositionId || 0, 10) && !byId[parseInt(a.ParentPositionId, 10)]) ? 1 : 0;
			var bo = (parseInt(b.ParentPositionId || 0, 10) && !byId[parseInt(b.ParentPositionId, 10)]) ? 1 : 0;
			if (ao !== bo) { return ao - bo; }
			return sortBySort(a, b);
		});
		var seen = {};
		// data-parent is the EFFECTIVE parent this row is drawn under (0 for a root),
		// which is what the reorder POST has to send. It differs from the raw
		// ParentPositionId only when the real parent is not in the visible set.
		function nodeHtml(pos, depth, effParentId) {
			var pid = parseInt(pos.PositionId, 10);
			if (seen[pid]) return '';   // cycle guard
			seen[pid] = true;
			var html = '<div class="mo-node" data-pid="' + pid + '" data-parent="' + effParentId + '">' + rowHtml(pos, effParentId);
			var kids = (childrenOf[pid] || []).slice().sort(sortBySort);
			if (kids.length && depth < 12) {
				html += '<div class="mo-children" data-parent="' + pid + '">';
				kids.forEach(function(k) { html += nodeHtml(k, depth + 1, pid); });
				html += '</div>';
			}
			html += '</div>';
			return html;
		}
		var out = '';
		roots.forEach(function(r) { out += nodeHtml(r, 0, 0); });
		return out;
	}

	function moRender() {
		// The re-order lock is released HERE, not when the POST returns. moPersistOrder holds
		// it across the whole save-then-refresh cycle so a second keypress cannot post while
		// the first refresh is still in flight (the older response would rebuild the list
		// without the second move, and the row would visibly jump back). moRender is the end
		// of every load path -- success and failure both route through moRefresh -> moLoad --
		// so this is the one place guaranteed to run afterwards.
		moReorderBusy = false;
		var crown = moData.crown || [], supporting = moData.supporting || [], retired = moData.retired || [];
		// ONE list. Classification still rides along in the data (and is still edited and
		// reclassified per position) — it just no longer splits the display; a crown
		// office is marked inline by the gold crown glyph.
		var active  = crown.concat(supporting);
		var emptyEl = document.getElementById('mo-empty');
		var listEl  = document.getElementById('mo-cards-list');
		var noteEl  = document.getElementById('mo-reorder-note');

		// NOTHING configured: one real empty state instead of a muted "No X offices."
		// sentence, which read as a load result and contradicted the work-queue card
		// sitting beside this modal ("All 5 crown offices filled").
		var nothingConfigured = !active.length;
		emptyEl.style.display = nothingConfigured ? '' : 'none';
		listEl.style.display  = nothingConfigured ? 'none' : '';
		// '' (not 'block'/'flex') so the stylesheet keeps deciding: hidden on desktop,
		// shown below 768px. moRender runs AFTER moApplyCapability, so it MUST re-apply the
		// capability here too -- otherwise the '' branch would silently undo the hide and
		// restore a note advertising a re-order the user has no grips for.
		if (noteEl) noteEl.style.display = (nothingConfigured || !moCanManagePositions) ? 'none' : '';

		listEl.innerHTML = nothingConfigured ? '' : renderGroupTree(active);
		moRestoreGripFocus();

		var toggle = document.getElementById('mo-retired-toggle');
		if (retired.length) {
			document.getElementById('mo-retired-count').textContent = retired.length;
			document.getElementById('mo-cards-retired').innerHTML = retired.map(retiredRowHtml).join('');
			toggle.style.display = '';
		} else {
			toggle.style.display = 'none';
			moRetiredOpen = false;
			document.getElementById('mo-retired-panel').style.display = 'none';
			toggle.classList.remove('mo-open');
		}
	}

	window.moToggleRetired = function() {
		moRetiredOpen = !moRetiredOpen;
		document.getElementById('mo-retired-panel').style.display = moRetiredOpen ? '' : 'none';
		document.getElementById('mo-retired-toggle').classList.toggle('mo-open', moRetiredOpen);
	};

	window.moToggleReclass = function(pid) {
		var el = document.getElementById('mo-reclass-' + pid);
		if (!el) return;
		var open = el.classList.contains('mo-open');
		document.querySelectorAll('.mo-reclass.mo-open').forEach(function(x){ x.classList.remove('mo-open'); });
		if (!open) el.classList.add('mo-open');
	};
	document.addEventListener('click', function(e) {
		if (!e.target.closest || !e.target.closest('.mo-reclass')) {
			document.querySelectorAll('.mo-reclass.mo-open').forEach(function(x){ x.classList.remove('mo-open'); });
		}
	});

	// ---------- Mutations ----------
	// onErr is optional: callers that changed the DOM optimistically (drag re-order)
	// use it to release their in-flight lock and re-sync from the server.
	function moPost(action, data, onOk, onErr) {
		function fail() { if (typeof onErr === 'function') { try { onErr(); } catch (e) {} } }
		// Centralised scope injection: every mutation this module (and the Officer
		// Transition wizard / Correct the Rolls, both of which reach the server only
		// through this bridge) issues gets ParkId for free when the host is a park
		// console. edithistory/deletehistory ignore the field (their domain methods
		// authorize off the row's own kingdom/park), so it is harmless there; every
		// other action's controller pre-filter and domain call both key off it. The
		// kingdom console never sets MoConfig.parkId, so this stays a no-op there.
		if (MoConfig.parkId) { data = $.extend({}, data, { ParkId: MoConfig.parkId }); }
		$.post(base() + action, data, function(resp) {
			if (resp && resp.status === 0) { onOk(resp); }
			else {
				try { console.error('[ManageOfficers] ' + action + ' failed:', resp); } catch (e) {}
				moShowNotice('Action Failed', esc((resp && resp.error) ? resp.error : 'Action failed.'));
				fail();
			}
		}, 'json').fail(function(xhr, st, err) {
			try { console.error('[ManageOfficers] ' + action + ' network error:', (xhr && xhr.status), err || st); } catch (e) {}
			moShowNotice('Network Error', 'The request could not be completed. Please check your connection and try again.');
			fail();
		});
	}

	window.moReclassify = function(pid, cls) {
		document.querySelectorAll('.mo-reclass.mo-open').forEach(function(x){ x.classList.remove('mo-open'); });
		moPost('reclassify', { PositionId: pid, Classification: cls }, function() { moRefresh(); });
	};

	// Vacate the office's one holder. Ends their term and removes their officer
	// permissions for this office -- immediately. Officers were vacating before handing
	// an office on, not knowing Transition already closes the outgoing term, and some
	// vacated themselves out of the console that way; the copy says both things.
	window.moVacate = function(pid) {
		var pos  = findPos(pid);
		var dt   = pos ? (pos.DisplayTitle || pos.Title) : 'this office';
		var occs = occupantsOf(pos);

		if (!occs.length) {
			moShowNotice('Nothing to Vacate', '<strong>' + esc(dt) + '</strong> has no current holder.');
			return;
		}

		var self = isViewer(occs[0]);
		var who  = occs[0].Persona || 'the current holder';
		var handOn = '<p>To hand the office to someone else, use <strong>Change officer</strong> instead: it ends this term and starts the next in one step, so there is no need to vacate first.</p>';
		var msg = self
			? '<p class="mo-self-warn">You are the current ' + esc(dt) + '.</p>' +
			  '<p>Vacating takes effect the moment you confirm: the office becomes empty and you lose the access it gives you right away, which may include this console.</p>' + handOn
			: '<p>Vacating takes effect immediately: <strong>' + esc(who) + '</strong> stops being <strong>' + esc(dt) + '</strong> and the office is left empty. Any access they have through it ends right away.</p>' + handOn;

		moShowConfirm(self ? 'Vacate your own office?' : 'Vacate this office?', msg, self ? 'Vacate my office' : 'Vacate', function() {
			moPost('vacateall', { PositionId: pid }, function() {
				moCloseConfirm();
				if (self) { moSelfEnded(dt); return; }
				moRefresh();
			});
		});
	};

	// Retiring an office vacates its holders at once (RetirePosition), so a viewer who
	// holds it gets the same self-aware warning and reload as Vacate.
	window.moRetire = function(pid) {
		var pos = findPos(pid);
		var occ = occupantsOf(pos)[0] || null;
		var who = occ ? (occ.Persona || 'the current holder') : '';
		var self = isViewer(occ);
		var dt = pos ? (pos.DisplayTitle || pos.Title) : 'this office';
		var hide = 'The office will no longer be listed anywhere. You can bring it back later.';
		var msg = self
			? '<p class="mo-self-warn">You are the current ' + esc(dt) + '.</p>' +
			  '<p>Retiring it ends your term immediately and you lose the access it gives you right away, which may include this console. ' + hide + '</p>'
			: (who
				? '<p>Retiring <strong>' + esc(dt) + '</strong> ends the current term for <strong>' + esc(who) + '</strong> immediately and removes the access that came with it. ' + hide + '</p>'
				: '<p>Retiring <strong>' + esc(dt) + '</strong>: ' + hide + '</p>');
		moShowConfirm(self ? 'Retire your own office?' : 'Retire this office?', msg, self ? 'Retire my office' : 'Retire', function() {
			moPost('retire', { PositionId: pid }, function() {
				moCloseConfirm();
				if (self) { moSelfEnded(dt); return; }
				moRefresh();
			});
		});
	};

	window.moReinstate = function(pid) {
		moPost('reinstate', { PositionId: pid }, function() { moRefresh(); });
	};

	function findPos(pid) {
		var all = (moData.crown||[]).concat(moData.supporting||[]).concat(moData.retired||[]);
		for (var i = 0; i < all.length; i++) { if (parseInt(all[i].PositionId,10) === parseInt(pid,10)) return all[i]; }
		return null;
	}

	// ---------- Re-order (drag handle, sibling-scoped) ----------
	// Native HTML5 drag and drop, plus an arrow-key equivalent on the same handle so
	// the feature is not pointer-only. SCOPE RULE: a row may only move AMONG ITS OWN
	// SIBLINGS. A drag never changes nesting — re-parenting stays the job of the
	// "Reports To" picker in the edit modal.
	var moReorderBusy  = false;
	var moFocusGripPid = 0;

	function moList()       { return document.getElementById('mo-cards-list'); }
	function moNodeOf(el)   { return (el && el.closest) ? el.closest('.mo-node') : null; }
	function moSiblings(node) {
		return Array.prototype.filter.call(node.parentNode.children, function(c) {
			return c.classList && c.classList.contains('mo-node');
		});
	}
	function moClearDropMarks() {
		var list = moList();
		if (!list) return;
		list.querySelectorAll('.mo-drop-before, .mo-drop-after').forEach(function(n) {
			n.classList.remove('mo-drop-before');
			n.classList.remove('mo-drop-after');
		});
	}
	// Same DOM parent === same parent position: top-level rows all sit directly in
	// #mo-cards-list, and every other row sits in exactly one .mo-children container
	// belonging to its parent office. Anything else — another branch, a different
	// depth, the dragged row's own subtree — is not a legal target.
	function moCanDrop(dragged, over) {
		return !!(dragged && over && over !== dragged &&
			!dragged.contains(over) && over.parentNode === dragged.parentNode);
	}
	function moDropBefore(over, clientY) {
		var row = over.querySelector('.mo-row');
		var r = (row || over).getBoundingClientRect();
		return clientY < (r.top + r.height / 2);
	}
	// POST the new sibling order for ONE parent, then re-sync from the server.
	function moPersistOrder(node) {
		if (moReorderBusy) return;
		var parentId = parseInt(node.getAttribute('data-parent') || 0, 10) || 0;   // 0 = top level
		// EXCLUDE ORPHANS. A child of a RETIRED office renders at top level (RetirePosition
		// deliberately does not reparent children), but its real parent_position_id still
		// points at that retired row. ReorderSiblings rejects the WHOLE batch if any id's
		// real parent differs from the posted ParentPositionId, so including such a row
		// would break every top-level re-order for that kingdom permanently — the Core Five
		// included. Those rows carry an inert grip; renumber around them. The server allows
		// a partial list on purpose: unlisted siblings keep their sort_order.
		var order = moSiblings(node)
			.filter(function(n) { return !n.querySelector(':scope > .mo-row > .mo-grip-off'); })
			.map(function(n) { return parseInt(n.getAttribute('data-pid'), 10) || 0; })
			.filter(function(id) { return id > 0; })
			.join(',');
		if (!order) return;
		// Held until moRender() finishes, NOT until the POST returns: clearing it early lets
		// a second keypress post while the first refresh is still in flight, and the older
		// response then rebuilds the list without the second move — the row visibly jumps back.
		moReorderBusy  = true;
		moFocusGripPid = parseInt(node.getAttribute('data-pid'), 10) || 0;
		moPost('reorderpositions', { ParentPositionId: parentId, Order: order }, function() {
			moRefresh();
		}, function() {
			// The row was moved optimistically — re-read the server's truth rather than
			// leaving the list showing an order that was never saved.
			moFocusGripPid = 0;
			moRefresh();
		});
	}
	// moRender() rebuilds every row, so a keyboard user would lose their place.
	function moRestoreGripFocus() {
		if (!moFocusGripPid) return;
		var pid = moFocusGripPid;
		moFocusGripPid = 0;
		var list = moList();
		var grip = list ? list.querySelector('.mo-node[data-pid="' + pid + '"] > .mo-row > .mo-grip') : null;
		if (grip && grip.offsetParent !== null) { try { grip.focus(); } catch (e) {} }
	}
	function moMoveByKey(node, dir) {
		var sibs = moSiblings(node);
		var i = sibs.indexOf(node);
		var j = i + dir;
		if (i < 0 || j < 0 || j >= sibs.length) return;   // already at the end of its group
		if (dir < 0) { node.parentNode.insertBefore(node, sibs[j]); }
		else         { node.parentNode.insertBefore(node, sibs[j].nextSibling); }
		moPersistOrder(node);
	}

	(function moBindReorder() {
		// Bound ONCE to the container, which outlives every re-render (moRender only
		// replaces its innerHTML).
		var list = moList();
		if (!list) return;

		list.addEventListener('dragstart', function(e) {
			var grip = (e.target && e.target.closest) ? e.target.closest('.mo-grip') : null;
			var node = grip ? moNodeOf(grip) : null;
			// Only the handle starts a drag. Cancelling here also stops the browser's
			// native drag of the occupant link / selected text inside a row.
			if (!node || moReorderBusy) { e.preventDefault(); return; }
			node.classList.add('mo-dragging');
			try {
				e.dataTransfer.effectAllowed = 'move';
				e.dataTransfer.setData('text/plain', node.getAttribute('data-pid') || '');
				var row = node.querySelector('.mo-row');
				if (row && e.dataTransfer.setDragImage) { e.dataTransfer.setDragImage(row, 14, 14); }
			} catch (err) {}
		});

		list.addEventListener('dragover', function(e) {
			var dragged = list.querySelector('.mo-node.mo-dragging');
			if (!dragged) return;
			var over = moNodeOf(e.target);
			moClearDropMarks();
			// NOT calling preventDefault() is exactly what rejects an out-of-group drop:
			// the browser shows the no-drop cursor and never fires a 'drop' event.
			if (!moCanDrop(dragged, over)) return;
			e.preventDefault();
			try { e.dataTransfer.dropEffect = 'move'; } catch (err) {}
			over.classList.add(moDropBefore(over, e.clientY) ? 'mo-drop-before' : 'mo-drop-after');
		});

		list.addEventListener('drop', function(e) {
			var dragged = list.querySelector('.mo-node.mo-dragging');
			var over    = moNodeOf(e.target);
			e.preventDefault();
			moClearDropMarks();
			if (moReorderBusy || !moCanDrop(dragged, over)) return;   // nothing moves
			var before = moDropBefore(over, e.clientY);
			over.parentNode.insertBefore(dragged, before ? over : over.nextSibling);
			moPersistOrder(dragged);
		});

		list.addEventListener('dragend', function() {
			var dragged = list.querySelector('.mo-node.mo-dragging');
			if (dragged) dragged.classList.remove('mo-dragging');
			moClearDropMarks();
		});

		// Keyboard equivalent, same sibling scope: focus a handle, Up/Down to move.
		list.addEventListener('keydown', function(e) {
			var grip = (e.target && e.target.closest) ? e.target.closest('.mo-grip') : null;
			if (!grip) return;
			if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
			var node = moNodeOf(grip);
			if (!node || moReorderBusy) return;
			e.preventDefault();
			moMoveByKey(node, e.key === 'ArrowUp' ? -1 : 1);
		});
	})();

	// ---------- Sub-modal overlay plumbing (shared .ka-overlay chrome) ----------
	// Topmost FIRST. Escape, backdrop-click and the focus trap all work off this order
	// so a nested overlay never takes the whole stack down with it.
	var MO_STACK = ['mo-confirm-overlay', 'mo-start-overlay', 'mo-pos-overlay'];
	var MO_CLOSERS = {
		'mo-confirm-overlay': function() { window.moCloseConfirm(); },
		'mo-start-overlay':   function() { window.moCloseStart(); },
		'mo-pos-overlay':     function() { window.moClosePos(); }
	};
	var moLastFocus = {};

	function moIsOpen(id) {
		var el = document.getElementById(id);
		return !!(el && el.classList.contains('ka-open'));
	}
	function moTopOverlay() {
		for (var i = 0; i < MO_STACK.length; i++) { if (moIsOpen(MO_STACK[i])) return MO_STACK[i]; }
		return null;
	}
	var MO_FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), ' +
	                   'select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
	function moFocusables(root) {
		// offsetParent filters out everything display:none inside the modal (the role
		// select in custom mode, the perm grid in existing mode, flatpickr's hidden
		// original inputs) so Tab never lands on an invisible control.
		return Array.prototype.filter.call(root.querySelectorAll(MO_FOCUSABLE), function(el) {
			return el.offsetParent !== null;
		});
	}
	function moOpenOverlay(id, focusId) {
		var el = document.getElementById(id);
		if (!el) return;
		moLastFocus[id] = document.activeElement;
		el.classList.add('ka-open');
		var f = focusId ? document.getElementById(focusId) : null;
		if (!f || f.offsetParent === null) f = moFocusables(el)[0];
		if (f) {
			try { f.focus(); if (typeof f.select === 'function') f.select(); } catch (e) {}
		}
	}
	function moCloseOverlay(id) {
		var el = document.getElementById(id);
		if (!el) return;
		el.classList.remove('ka-open');
		var prev = moLastFocus[id];
		moLastFocus[id] = null;
		if (prev && typeof prev.focus === 'function' && document.contains(prev)) {
			try { prev.focus(); } catch (e) {}
		}
	}

	MO_STACK.forEach(function(id) {
		var el = document.getElementById(id);
		if (!el) return;

		// Backdrop click. The mousedown guard stops a text selection that happens to
		// END on the backdrop from throwing the form away.
		el.addEventListener('mousedown', function(e) { el._moBackdrop = (e.target === el); });
		el.addEventListener('click', function(e) {
			var fromBackdrop = el._moBackdrop;
			el._moBackdrop = false;
			if (e.target === el && fromBackdrop) MO_CLOSERS[id]();
		});

		// Focus trap.
		el.addEventListener('keydown', function(e) {
			if (e.key !== 'Tab') return;
			var items = moFocusables(el);
			if (!items.length) return;
			var first = items[0], last = items[items.length - 1];
			if (e.shiftKey) {
				if (document.activeElement === first || !el.contains(document.activeElement)) { e.preventDefault(); last.focus(); }
			} else if (document.activeElement === last || !el.contains(document.activeElement)) {
				e.preventDefault(); first.focus();
			}
		});
	});

	// Escape closes ONLY the topmost open layer. Capture phase so it runs before the
	// host Manage Officers modal's own document-level Escape handler, which used to
	// tear down the whole stack — dismissing an autocomplete destroyed the form AND
	// the console modal behind it. When none of our overlays are open we do nothing
	// and the host handler runs as usual.
	document.addEventListener('keydown', function(e) {
		if (e.key !== 'Escape' && e.key !== 'Esc') return;
		var top = moTopOverlay();
		if (!top) return;

		MO_CLOSERS[top]();
		e.preventDefault();
		e.stopPropagation();
		if (e.stopImmediatePropagation) e.stopImmediatePropagation();
	}, true);

	// ---------- Confirm modal ----------
	function moShowConfirm(title, bodyHtml, okLabel, fn) {
		document.getElementById('mo-confirm-title').textContent = title;
		document.getElementById('mo-confirm-body').innerHTML = bodyHtml;
		document.getElementById('mo-confirm-ok').textContent = okLabel;
		moConfirmFn = fn;
		// Focus Cancel, never the destructive button — Escape and Enter should both be
		// safe on a dialog whose primary action removes an officer.
		moOpenOverlay('mo-confirm-overlay', 'mo-confirm-cancel');
	}
	// Notice = the same modal with a single dismiss action (native alert() is banned).
	function moShowNotice(title, bodyHtml) {
		moShowConfirm(title, bodyHtml, 'OK', function() { moCloseConfirm(); });
	}
	window.moCloseConfirm = function() { moCloseOverlay('mo-confirm-overlay'); moConfirmFn = null; };
	window.moConfirmGo = function() { if (moConfirmFn) moConfirmFn(); };

	// ---------- Create/Edit Position modal ----------
	// A failed fetch is NOT an empty list: surface the error in the modal + console and
	// leave the cache null so the next open retries instead of showing a bogus "none".
	function moLoadFailed(what, detail) {
		try { console.error('[ManageOfficers] Failed to load ' + what + ':', detail); } catch (e) {}
		moFormError('mo-pos-error', 'Could not load ' + what + '. Please try again or reload the page.');
	}
	function ensureRoles(cb) {
		if (moRoles) { cb(); return; }
		// See the ParkId comment on moLoad()'s list call above -- same GET-only
		// constraint. NOTE: ParkId no longer buys authorization here. 'roles' and
		// 'permissions' are in the 'position' family, which the controller now gates at
		// KINGDOM scope regardless of ParkId, so a park-ONLY officer IS refused these two.
		// That is fine: both loaders run only inside the position create/edit modal, whose
		// entry points are hidden when moCanManagePositions is false. ParkId still matters
		// -- it makes the controller derive the kingdom from the park instead of trusting
		// the URL segment -- so keep sending it.
		$.getJSON(base() + 'roles' + (MoConfig.parkId ? '&ParkId=' + MoConfig.parkId : ''), function(resp) {
			if (resp && resp.status === 0) { moRoles = resp.data || []; }
			else { moRoles = null; moLoadFailed('officer roles', (resp && resp.error) || resp); }
			cb();
		}).fail(function(xhr, st, err) {
			moRoles = null;
			moLoadFailed('officer roles', 'HTTP ' + ((xhr && xhr.status) || '?') + ' ' + (err || st || ''));
			cb();
		});
	}
	function ensurePerms(cb) {
		if (moPerms) { cb(); return; }
		// Same GET-only constraint as ensureRoles() above.
		$.getJSON(base() + 'permissions' + (MoConfig.parkId ? '&ParkId=' + MoConfig.parkId : ''), function(resp) {
			if (resp && resp.status === 0) { moPerms = resp.data || []; }
			else { moPerms = null; moLoadFailed('officer permissions', (resp && resp.error) || resp); }
			cb();
		}).fail(function(xhr, st, err) {
			moPerms = null;
			moLoadFailed('officer permissions', 'HTTP ' + ((xhr && xhr.status) || '?') + ' ' + (err || st || ''));
			cb();
		});
	}

	function renderRoleSelect(selectedId) {
		var sel = document.getElementById('mo-pos-role');
		var opts = '<option value="">Select a role...</option>';
		(moRoles || []).forEach(function(r) {
			opts += '<option value="' + parseInt(r.RoleId,10) + '"' + (parseInt(r.RoleId,10) === parseInt(selectedId||0,10) ? ' selected' : '') + '>' + esc(r.DisplayName || r.Name) + '</option>';
		});
		sel.innerHTML = opts;
		moUpdateRoleDesc();
	}
	window.moUpdateRoleDesc = function() {
		var id = parseInt(document.getElementById('mo-pos-role').value || 0, 10);
		var r = (moRoles || []).filter(function(x){ return parseInt(x.RoleId,10) === id; })[0];
		document.getElementById('mo-pos-role-desc').textContent = (r && r.Description) ? r.Description : '';
		// Picking a different role re-seeds the custom grid, unless the user has already
		// adjusted it by hand (moPermDirty) — their edits are never silently discarded.
		if (moRbacMode === 'custom' && !moPermDirty) refreshPermGrid(true);
	};

	// Populate "Reports To" from the currently-loaded positions (crown + supporting),
	// excluding the position being edited AND its whole descendant subtree - picking a
	// descendant would build a cycle the server (OfficerPosition::WouldCreateCycle)
	// rejects, so never offer it. selectedId pre-selects.
	function collectSubtree(list, rootId) {
		var excluded = {};
		rootId = parseInt(rootId || 0, 10);
		if (!rootId) return excluded;
		var childrenOf = {};
		list.forEach(function(p) {
			var par = parseInt(p.ParentPositionId || 0, 10);
			if (par) { (childrenOf[par] = childrenOf[par] || []).push(parseInt(p.PositionId, 10)); }
		});
		var queue = [rootId];
		while (queue.length) {
			var id = queue.shift();
			if (excluded[id]) continue;      // guard against pre-existing cycles in the data
			excluded[id] = true;
			(childrenOf[id] || []).forEach(function(kid) { if (!excluded[kid]) queue.push(kid); });
		}
		return excluded;
	}
	function renderParentSelect(selectedId, excludeId) {
		var sel = document.getElementById('mo-pos-parent');
		if (!sel) return;
		var all = (moData.crown || []).concat(moData.supporting || []);
		// Options come from active positions only, but the DESCENDANT map must also walk
		// retired ones: RetirePosition sets retired_at and never reparents children, so an
		// active position can still reach its ancestor through a retired node. Excluding
		// retired rows here offered a descendant as a parent, and the server rejected it.
		var excluded = collectSubtree(all.concat(moData.retired || []), excludeId);
		var opts = '<option value="">\u2014 None (top-level) \u2014</option>';
		all.slice().sort(function(a, b) {
			return (parseInt(a.SortOrder || 0, 10)) - (parseInt(b.SortOrder || 0, 10));
		}).forEach(function(pos) {
			var pid = parseInt(pos.PositionId, 10);
			if (excluded[pid]) return; // itself or one of its descendants would be a cycle
			var label = pos.DisplayTitle || pos.Title || ('#' + pid);
			opts += '<option value="' + pid + '"' + (pid === parseInt(selectedId || 0, 10) ? ' selected' : '') + '>' + esc(label) + '</option>';
		});
		sel.innerHTML = opts;
	}

	// role_id -> permission keys, learned from the positions already bound to that role.
	// posBase() ships PermissionKeys for every kingdom-owned role, so any role an office
	// in this kingdom already uses can seed the custom grid. Shared system roles do not
	// carry their keys in the /roles payload, so they seed nothing (see moPermHint).
	function roleKeyIndex() {
		var map = {};
		var all = (moData.crown || []).concat(moData.supporting || []).concat(moData.retired || []);
		all.forEach(function(p) {
			var rid = parseInt(p.RbacRoleId || 0, 10);
			if (rid > 0 && !map[rid] && p.PermissionKeys && p.PermissionKeys.length) {
				map[rid] = p.PermissionKeys.slice();
			}
		});
		return map;
	}
	function currentRoleId() {
		var sel = document.getElementById('mo-pos-role');
		return sel ? (parseInt(sel.value || 0, 10) || 0) : 0;
	}
	function currentGridKeys() {
		var keys = [];
		document.querySelectorAll('#mo-pos-perm-grid .mo-perm-cb:checked').forEach(function(cb) { keys.push(cb.value); });
		return keys;
	}
	// What the grid should show right now:
	//   1. the user's own ticks, once they have touched the grid in THIS modal session
	//   2. the permission set the position being edited already has (custom round-trip)
	//   3. the currently selected role's set, so "custom" starts as "a role, adjusted"
	function desiredPermKeys() {
		if (moPermDirty) return currentGridKeys();
		if (moPosKeys && moPosKeys.length) return moPosKeys.slice();
		return roleKeyIndex()[currentRoleId()] || [];
	}
	function moPermHint(prefilled) {
		var el = document.getElementById('mo-pos-perm-hint');
		if (!el) return;
		if (moPermDirty) { el.textContent = ''; return; }
		if (prefilled && moPosIsCustom) {
			el.textContent = 'This office\'s current permission set — tick or untick to change it.';
		} else if (prefilled) {
			el.textContent = 'Pre-filled from the selected role — tick or untick to adjust it for this office.';
		} else {
			el.textContent = 'Choose the permissions this office grants. Anyone appointed to it receives exactly this set.';
		}
	}
	// What a scope means for THIS console's office. Spelled out because "park" on an
	// officer's permission list is otherwise ambiguous between "one park" and "every
	// park" -- and the answer differs by console: this partial is included by the park
	// admin modals too (MoConfig.parkId > 0), where the kingdom-wide wording would be a
	// straight misstatement of what the office reaches.
	var MO_SCOPE_TIPS_KINGDOM = {
		park:  'Applies to every park in this kingdom',
		event: 'Applies to every event in this kingdom',
		unit:  'Applies to every unit in this kingdom'
	};
	var MO_SCOPE_TIPS_PARK = {
		kingdom: 'Applies to the whole kingdom, not just this park',
		park:    'Applies to this park',
		event:   'Applies to this park\'s events',
		unit:    'Applies to units at this park'
	};
	function moScopeTip(scope) {
		var tips = (window.MoConfig && MoConfig.parkId) ? MO_SCOPE_TIPS_PARK : MO_SCOPE_TIPS_KINGDOM;
		return tips[scope] || '';
	}
	// Kingdom-scope keys carry no chip on the kingdom console (it is the default there),
	// but DO on a park console, where an unchipped row reads as park-level.
	function moShowScopeChip(scope) {
		if (!scope) return false;
		return scope !== 'kingdom' || !!(window.MoConfig && MoConfig.parkId);
	}

	function renderPermGrid(checkedKeys) {
		checkedKeys = checkedKeys || [];
		var grid = document.getElementById('mo-pos-perm-grid');
		if (!grid) return;
		if (!moPerms || !moPerms.length) { grid.innerHTML = '<div class="mo-muted" style="padding:8px">No permissions available.</div>'; return; }
		// Category headings are the controller's officer-facing labels ("Kingdom
		// Settings"), not the raw slug, and the server emits them in a deliberate
		// order — so bucket in first-seen order rather than Object.keys() order.
		var order = [], cats = {};
		moPerms.forEach(function(p) {
			var c = p.Category || 'Other';
			if (!cats[c]) { cats[c] = []; order.push(c); }
			cats[c].push(p);
		});
		var html = '';
		order.forEach(function(cat, ci) {
			html += '<div class="mo-perm-cat" data-cat="' + escAttr(String(ci)) + '">' +
				'<div class="mo-perm-cat-head"><div class="mo-perm-cat-title">' + esc(cat) + '</div>' +
				'<div class="mo-perm-catbtns">' +
				'<button type="button" class="mo-linkbtn mo-perm-catbtn" data-catset="1" data-cat="' + escAttr(String(ci)) + '">All</button>' +
				'<button type="button" class="mo-linkbtn mo-perm-catbtn" data-catset="0" data-cat="' + escAttr(String(ci)) + '">None</button>' +
				'</div></div>';
			cats[cat].forEach(function(p) {
				var ck = checkedKeys.indexOf(p.Key) !== -1 ? ' checked' : '';
				var cbId = 'mo-perm-' + String(p.Key).replace(/[^A-Za-z0-9]+/g, '-');
				// Everything the filter matches on, lower-cased once at render time.
				var hay = ((p.DisplayName || '') + ' ' + (p.Description || '') + ' ' + p.Key).toLowerCase();
				html += '<div class="mo-perm-item" data-search="' + escAttr(hay) + '">' +
					'<label class="mo-perm-label" for="' + escAttr(cbId) + '">' +
					'<input type="checkbox" class="mo-perm-cb" id="' + escAttr(cbId) + '" value="' + escAttr(p.Key) + '"' + ck + '>' +
					'<span class="mo-perm-name">' + esc(p.DisplayName || p.Key) + '</span>' +
					(moShowScopeChip(p.ScopeType)
						? '<span class="mo-perm-scope" data-tip="' + escAttr(moScopeTip(p.ScopeType)) + '">' + esc(p.ScopeType) + '</span>'
						: '') +
					'</label>' +
					'</div>';
			});
			html += '</div>';
		});
		html += '<div class="mo-perm-empty" id="mo-perm-empty" style="display:none">No permissions match that filter.</div>';
		grid.innerHTML = html;
		moApplyPermFilter();
	}
	// Filter + counter. Items are HIDDEN, never removed: currentGridKeys() reads the
	// grid's checkboxes, so a filtered-out tick must stay in the DOM or saving while a
	// filter is active would silently drop it.
	function moApplyPermFilter() {
		var grid = document.getElementById('mo-pos-perm-grid');
		if (!grid) return;
		var searchEl = document.getElementById('mo-perm-search');
		var q = searchEl ? searchEl.value.trim().toLowerCase() : '';
		var selOnlyEl = document.getElementById('mo-perm-selonly');
		var selOnly = !!(selOnlyEl && selOnlyEl.checked);
		var total = 0, checked = 0, shown = 0;
		grid.querySelectorAll('.mo-perm-cat').forEach(function(cat) {
			var visibleInCat = 0;
			cat.querySelectorAll('.mo-perm-item').forEach(function(item) {
				var cb = item.querySelector('.mo-perm-cb');
				total++;
				if (cb && cb.checked) checked++;
				var ok = (q === '' || (item.getAttribute('data-search') || '').indexOf(q) !== -1)
					&& (!selOnly || (cb && cb.checked));
				item.style.display = ok ? '' : 'none';
				if (ok) { visibleInCat++; shown++; }
			});
			cat.style.display = visibleInCat > 0 ? '' : 'none';
		});
		var emptyEl = document.getElementById('mo-perm-empty');
		if (emptyEl) emptyEl.style.display = (total > 0 && shown === 0) ? '' : 'none';
		var countEl = document.getElementById('mo-perm-count');
		if (countEl) countEl.textContent = checked + ' of ' + total + ' selected';
	}
	// A filter left over from the last position opened would hide most of the next
	// one's grid, so both controls are cleared whenever the modal is (re)opened.
	function moResetPermFilter() {
		var searchEl = document.getElementById('mo-perm-search');
		if (searchEl) searchEl.value = '';
		var selOnlyEl = document.getElementById('mo-perm-selonly');
		if (selOnlyEl) selOnlyEl.checked = false;
	}
	// Counter only. Ticking a box does NOT re-run the filter: under "Selected only" that
	// would make the row the user just unticked vanish from under the cursor.
	function moUpdatePermCount() {
		var grid = document.getElementById('mo-pos-perm-grid');
		var countEl = document.getElementById('mo-perm-count');
		if (!grid || !countEl) return;
		countEl.textContent = grid.querySelectorAll('.mo-perm-cb:checked').length
			+ ' of ' + grid.querySelectorAll('.mo-perm-cb').length + ' selected';
	}
	// Re-render the grid from scratch. Called on EVERY mode switch and EVERY modal
	// open — it used to render once on first load, so opening a second position
	// inherited the first one's ticks.
	// allowFetch=false is the "modal just opened" case: re-render from what is already
	// cached so a hidden grid can never carry the previous position's ticks into the
	// next save, but do NOT spend a request on a catalogue the user may never open.
	function refreshPermGrid(allowFetch) {
		var grid = document.getElementById('mo-pos-perm-grid');
		if (!grid) return;
		var apply = function() {
			var keys = desiredPermKeys();
			renderPermGrid(keys);
			moPermHint(!moPermDirty && keys.length > 0);
		};
		if (moPerms === null) {
			if (allowFetch) { ensurePerms(apply); return; }
			grid.innerHTML = '<div class="mo-muted" style="padding:8px">Loading permissions...</div>';
			moPermHint(false);
			return;
		}
		apply();
	}

	window.moSetClass = function(cls) {
		if (moPinnedClass) return; // locked to crown
		moClass = cls;
		document.querySelectorAll('#mo-pos-class-seg .mo-seg-btn').forEach(function(b) {
			b.classList.toggle('mo-seg-active', b.getAttribute('data-class') === cls);
		});
		// Hide-when-vacant is supporting-only: hide + force-uncheck when Crown.
		var hvWrap = document.getElementById('mo-pos-hidevac-wrap');
		var hvCb   = document.getElementById('mo-pos-hidevac');
		if (hvWrap && hvCb) {
			if (cls === 'crown') { hvCb.checked = false; hvWrap.style.display = 'none'; }
			else { hvWrap.style.display = ''; }
		}
	};
	window.moSetRbacMode = function(mode) {
		moRbacMode = mode;
		document.querySelectorAll('#mo-pos-rbac-seg .mo-seg-btn').forEach(function(b) {
			b.classList.toggle('mo-seg-active', b.getAttribute('data-rbac') === mode);
		});
		document.getElementById('mo-pos-role-wrap').style.display = mode === 'existing' ? '' : 'none';
		document.getElementById('mo-pos-perm-wrap').style.display = mode === 'custom' ? '' : 'none';
		var noneWrap = document.getElementById('mo-pos-none-wrap');
		if (noneWrap) noneWrap.style.display = mode === 'none' ? '' : 'none';
		if (mode === 'custom') refreshPermGrid(true);
	};

	function openPosModal() {
		moClearFormError('mo-pos-error');
		document.getElementById('mo-pos-role').onchange = window.moUpdateRoleDesc;
		// Re-render the grid on EVERY open, whatever the mode: a hidden grid still
		// holds the previous position's ticks, and moSavePos() reads the DOM.
		refreshPermGrid(false);
		moOpenOverlay('mo-pos-overlay', 'mo-pos-title-input');
	}

	window.moOpenCreate = function() {
		moEditId = 0;
		moPinnedClass = false;
		moPosKeys = [];
		moPosIsCustom = false;
		moPermDirty = false;
		moResetPermFilter();
		document.getElementById('mo-pos-title').textContent = 'Add an office';
		document.getElementById('mo-pos-id').value = '';
		document.getElementById('mo-pos-title-input').value = '';
		document.getElementById('mo-pos-alias').value = '';
		document.getElementById('mo-pos-class-lock').style.display = 'none';
		document.querySelectorAll('#mo-pos-class-seg .mo-seg-btn').forEach(function(b){ b.disabled = false; });
		document.getElementById('mo-pos-hidevac').checked = false;
		renderParentSelect(0, 0);
		moSetClass('crown');
		moSetRbacMode('existing');
		ensureRoles(function() { renderRoleSelect(0); });
		openPosModal();
	};

	window.moOpenEdit = function(pid) {
		var pos = findPos(pid);
		if (!pos) return;
		moEditId = pid;
		moPinnedClass = parseInt(pos.IsPinned, 10) === 1;
		// The position's own permission set, so a custom office round-trips instead of
		// being re-saved with whatever was left in the grid from the last one opened.
		moPosKeys = (pos.PermissionKeys || []).slice();
		moPosIsCustom = (pos.RbacMode === 'custom');
		moPermDirty = false;
		moResetPermFilter();
		document.getElementById('mo-pos-title').textContent = 'Edit office';
		document.getElementById('mo-pos-id').value = pid;
		document.getElementById('mo-pos-title-input').value = pos.Title || '';
		document.getElementById('mo-pos-alias').value = pos.TitleAlias || '';

		var lockEl = document.getElementById('mo-pos-class-lock');
		lockEl.style.display = moPinnedClass ? '' : 'none';
		document.querySelectorAll('#mo-pos-class-seg .mo-seg-btn').forEach(function(b){ b.disabled = moPinnedClass; });
		// EditPosition refuses a reparent of a pinned/system position, and it returns BEFORE
		// applying anything -- so leaving this enabled would silently discard the title and
		// sort-order edits in the same submit. Lock it the way classification is locked.
		var parentSel = document.getElementById('mo-pos-parent');
		if (parentSel) { parentSel.disabled = moPinnedClass; }
		moPinnedClass = false; // allow moSetClass to set initial value
		moSetClass(pos.Classification === 'crown' ? 'crown' : 'supporting');
		moPinnedClass = parseInt(pos.IsPinned, 10) === 1;

		// Reports To: pre-select current parent, exclude self.
		renderParentSelect(parseInt(pos.ParentPositionId || 0, 10), pid);
		// Hide-when-vacant: reflect current value (moSetClass above already
		// forced it off + hidden if Crown).
		var hvCb = document.getElementById('mo-pos-hidevac');
		if (hvCb) hvCb.checked = (pos.Classification !== 'crown' && parseInt(pos.HideWhenVacant || 0, 10) === 1);

		// RbacMode comes from the server now: 'none' (no role bound), 'custom' (bound to
		// the kingdom-owned role this office created for itself) or 'existing'. Pinned /
		// system positions always show 'existing' — they keep their locked system role.
		var posRid = parseInt(pos.RbacRoleId || 0, 10);
		var mode = pos.RbacMode;
		if (mode !== 'none' && mode !== 'custom' && mode !== 'existing') {
			mode = posRid === 0 ? 'none' : 'existing';   // older payload without RbacMode
		}
		if (moPinnedClass) mode = 'existing';
		moSetRbacMode(mode);
		ensureRoles(function() { renderRoleSelect(posRid); });
		openPosModal();
	};

	window.moClosePos = function() { moCloseOverlay('mo-pos-overlay'); };

	window.moSavePos = function() {
		var title = document.getElementById('mo-pos-title-input').value.trim();
		var alias = document.getElementById('mo-pos-alias').value.trim();
		if (!title) { moFormError('mo-pos-error', 'Title is required.'); return; }
		moClearFormError('mo-pos-error');

		var parentId = parseInt((document.getElementById('mo-pos-parent') || {}).value || 0, 10) || 0;
		var hideVac  = (moClass === 'crown') ? 0 : (document.getElementById('mo-pos-hidevac').checked ? 1 : 0);

		var data = {
			Title: title,
			TitleAlias: alias,                 // '' clears (not null) per yapo rule
			Classification: moClass,
			RbacMode: moRbacMode,
			ParentPositionId: parentId,        // 0 = none / top-level
			HideWhenVacant: hideVac            // crown forced to 0
		};
		if (moRbacMode === 'existing') {
			var rid = parseInt(document.getElementById('mo-pos-role').value || 0, 10);
			if (!rid) { moFormError('mo-pos-error', 'Please select a role.'); return; }
			data.RoleId = rid;
		} else if (moRbacMode === 'none') {
			// None: no RoleId / PermissionKeys; server stores rbac_role_id=0.
		} else {
			var keys = currentGridKeys();
			if (!keys.length) { moFormError('mo-pos-error', 'Select at least one permission.'); return; }
			data['PermissionKeys'] = keys; // array -> PHP $_POST['PermissionKeys']
		}

		var btn = document.getElementById('mo-pos-save-btn');
		btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
		var action = moEditId ? 'editposition' : 'createposition';
		if (moEditId) data.PositionId = moEditId;
		// This posts directly rather than through moPost(), so it does not inherit
		// that function's centralised ParkId injection -- add it here too. Both
		// createposition and editposition key their controller pre-filter AND their
		// domain call off ParkId, same as every other position action.
		if (MoConfig.parkId) { data.ParkId = MoConfig.parkId; }

		$.post(base() + action, data, function(resp) {
			btn.disabled = false; btn.innerHTML = '<i class="fas fa-save" style="margin-right:4px"></i> Save office';
			if (resp && resp.status === 0) { moClosePos(); moRefresh(); }
			else { moFormError('mo-pos-error', (resp && resp.error) ? resp.error : 'The office could not be saved.'); }
		}, 'json').fail(function() {
			btn.disabled = false; btn.innerHTML = '<i class="fas fa-save" style="margin-right:4px"></i> Save office';
			moFormError('mo-pos-error', 'Network error.');
		});
	};

	// ---------- Set Term Start modal (the unknown-start-date nudge) ----------
	// Season text in, read back through parseperiod (as a current term's start),
	// saved as a Period on the seat's open history row (TermHistoryId, from the
	// list) through edithistory. Both actions sit in the history family, which is
	// why the nudge offers this only when MoConfig.canEditHistory.
	function moStartReadback(text, isErr) {
		var box = document.getElementById('mo-start-readback');
		box.textContent = text;
		box.classList.toggle('mo-start-readback-err', !!isErr);
	}

	// Read the typed start back. Answers out of order are dropped (seq); onDone
	// gets true when the text that is in the field now reads as a valid start.
	function moReadStart(onDone) {
		var text = document.getElementById('mo-start-period').value.trim();
		var seq = ++moStartRead.seq;
		moStartRead.text = text;
		moStartRead.ok = false;
		if (!text) { moStartReadback('', false); if (onDone) onDone(false); return; }
		var data = { Period: text, Current: 1 };
		if (MoConfig.parkId) data.ParkId = MoConfig.parkId;
		$.post(base() + 'parseperiod', data, function(resp) {
			if (seq !== moStartRead.seq) return;
			var ok = !!resp && resp.status === 0;
			moStartRead.ok = ok;
			moStartReadback(ok ? ('Saves as: ' + resp.Label) : ((resp && resp.error) || 'Could not read that start.'), !ok);
			if (onDone) onDone(ok);
		}, 'json').fail(function() {
			if (seq !== moStartRead.seq) return;
			moStartReadback('Could not check that start. Please try again.', true);
			if (onDone) onDone(false);
		});
	}

	var moStartTimer = null;
	window.moSetStart = function(pid) {
		var pos = findPos(pid);
		if (!pos) return;
		var occs = occupantsOf(pos);
		if (!occs.length) return; // vacated since the card was rendered -- nothing to set
		var occ = occs[0];
		var hid = parseInt(occ.TermHistoryId, 10) || 0;
		if (!hid) return; // no open row: the nudge links the rolls instead

		moClearFormError('mo-start-error');
		document.getElementById('mo-start-pos-id').value = pid;
		document.getElementById('mo-start-history-id').value = hid;
		document.getElementById('mo-start-lede').textContent =
			(occ.Persona || 'This officer') + '’s term as ' +
			(pos.DisplayTitle || pos.Title || 'this office') + ' has no recorded start. A season is enough.';
		document.getElementById('mo-start-period').value = '';
		document.getElementById('mo-start-ledger').href = MoConfig.rollsUrl + '&edit=1#office-' + (parseInt(pid, 10) || 0);
		moStartRead.seq++;
		moStartReadback('', false);
		var btn = document.getElementById('mo-start-save-btn');
		btn.disabled = false;
		btn.innerHTML = '<i class="fas fa-save" style="margin-right:4px"></i> Save';
		moOpenOverlay('mo-start-overlay', 'mo-start-period');
	};

	window.moCloseStart = function() { moCloseOverlay('mo-start-overlay'); };

	window.moSaveStart = function() {
		var hid = parseInt(document.getElementById('mo-start-history-id').value || 0, 10);
		var text = document.getElementById('mo-start-period').value.trim();
		if (!hid) { moFormError('mo-start-error', 'Could not find this officer’s open term. Set its start on the Officer History page.'); return; }
		if (!text) { moFormError('mo-start-error', 'Enter the term start, e.g. "Spring 24".'); return; }
		moClearFormError('mo-start-error');

		var btn = document.getElementById('mo-start-save-btn');
		if (btn.disabled) return;
		var original = btn.innerHTML;
		function release() { btn.disabled = false; btn.innerHTML = original; }
		// Busy is set BEFORE the network calls only inside this try/catch, and every
		// failure path restores it -- a synchronous throw would otherwise strand the
		// button on "Saving..." with no POST ever issued.
		try {
			btn.disabled = true;
			btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
			// Never save text the read-back has not confirmed: re-read it unless the
			// last answer was for exactly this text and valid.
			var save = function() {
				// ExpectCurrent: refuse if the seat changed hands since the list loaded,
				// rather than rewrite that closed term's span. Errors show inline.
				$.post(base() + 'edithistory', $.extend(MoConfig.parkId ? { ParkId: MoConfig.parkId } : {},
					{ OfficerHistoryId: hid, Period: text, ExpectCurrent: 1 }), function(resp) {
					if (resp && resp.status === 0) { moCloseStart(); moRefresh(); return; }
					moFormError('mo-start-error', (resp && resp.error) ? resp.error : 'Could not save this start.');
					release();
				}, 'json').fail(function() {
					moFormError('mo-start-error', 'Network error saving this start. Please try again.');
					release();
				});
			};
			if (moStartRead.ok && moStartRead.text === text) { save(); return; }
			moReadStart(function(ok) { if (ok) save(); else release(); });
		} catch (e) {
			release();
			moShowNotice('Error', 'Could not save this start. Please try again.');
		}
	};

	(function() {
		var input = document.getElementById('mo-start-period');
		if (!input) return;
		input.addEventListener('input', function() {
			clearTimeout(moStartTimer);
			moStartRead.seq++;
			moStartRead.ok = false;
			moStartReadback('', false);
			moStartTimer = setTimeout(function() { moReadStart(); }, 300);
		});
	})();

	// ---------- Form submit (Enter) + custom-permission dirty tracking ----------
	(function() {
		var posForm = document.getElementById('mo-pos-form');
		if (posForm) {
			posForm.addEventListener('submit', function(e) { e.preventDefault(); window.moSavePos(); });
		}
		var startForm = document.getElementById('mo-start-form');
		if (startForm) {
			startForm.addEventListener('submit', function(e) { e.preventDefault(); window.moSaveStart(); });
		}
		// Delegated: the grid's contents are replaced on every render.
		var grid = document.getElementById('mo-pos-perm-grid');
		if (grid) {
			grid.addEventListener('change', function(e) {
				if (e.target && e.target.classList && e.target.classList.contains('mo-perm-cb')) {
					moPermDirty = true;
					moPermHint(false);
					moUpdatePermCount();
				}
			});
			// Per-category All / None.
			grid.addEventListener('click', function(e) {
				var btn = e.target && e.target.closest ? e.target.closest('.mo-perm-catbtn') : null;
				if (!btn) return;
				e.preventDefault();
				var cat = btn.closest('.mo-perm-cat');
				if (!cat) return;
				var on = btn.getAttribute('data-catset') === '1';
				// Only rows the current filter leaves visible, so "All" under a filter
				// cannot tick permissions the user cannot see.
				cat.querySelectorAll('.mo-perm-item').forEach(function(item) {
					if (item.style.display === 'none') return;
					var cb = item.querySelector('.mo-perm-cb');
					if (cb) cb.checked = on;
				});
				moPermDirty = true;
				moPermHint(false);
				moUpdatePermCount();
			});
		}
		var permSearch = document.getElementById('mo-perm-search');
		if (permSearch) { permSearch.addEventListener('input', moApplyPermFilter); }
		var permSelOnly = document.getElementById('mo-perm-selonly');
		if (permSelOnly) { permSelOnly.addEventListener('change', moApplyPermFilter); }
	})();

	// Initial load (partial HTML is present at this point since the script follows it).
	moLoad();
})();
</script>
