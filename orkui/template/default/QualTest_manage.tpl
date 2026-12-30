<?php
	if (strlen($Error ?? '') > 0) {
		echo '<div class="error-message">' . htmlspecialchars($Error) . '</div>';
		return;
	}
	$typeLabels = ['reeve' => "Reeve's Test", 'corpora' => 'Corpora Test'];
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css">

<style>
.qt-nav-link { display: flex; align-items: center; gap: 8px; padding: 7px 10px; background: var(--ork-bg-secondary); border: 1px solid var(--ork-divider); border-radius: var(--ork-radius-md); font-size: var(--ork-font-size-base); font-weight: 600; color: var(--ork-link); text-decoration: none; transition: background 0.15s; }
.qt-nav-link:hover { background: var(--ork-alert-info-bg); border-color: var(--ork-line-info); color: var(--ork-blue-primary); }
</style>

<style>
/* ── Card shell ────────────────────────────────────────── */
/* Unsaved-config warning (test is running on invisible defaults) */
.qt-unsaved-warning {
	display:flex; align-items:flex-start; gap:10px;
	margin:0 0 14px; padding:11px 14px;
	background:var(--ork-alert-warning-bg); border:1px solid var(--ork-alert-warning-border); border-left:4px solid var(--ork-star);
	border-radius:var(--ork-radius-md); font-size:var(--ork-font-size-md); color:var(--ork-alert-warning-text); line-height:1.5;
}
.qt-unsaved-warning i { color:var(--ork-text-warn); margin-top:2px; flex-shrink:0; }
/* A value shown but NOT owned here — it belongs to the published version. Deliberately not an
   input: it must not look editable, because editing it here is exactly the bug we removed. */
.qt-derived-value { padding:8px 0; font-size:var(--ork-font-size-lg); font-weight:600; color:var(--ork-text); }
.qt-derived-empty { font-weight:400; font-style:italic; color:var(--ork-text-hint); }
html[data-theme="dark"] .qt-derived-value { color:var(--ork-text-strong); }
html[data-theme="dark"] .qt-derived-empty { color:var(--ork-text-lighter); }
html[data-theme="dark"] .qt-unsaved-warning { color:var(--ork-alert-warning-text); }
.qt-config-card { background: var(--ork-bg-inset); border: 1px solid var(--ork-border); border-radius: var(--ork-radius-lg); padding: 20px 22px; margin-bottom: 20px; display: flex; flex-direction: column; }
/* Was an inline style on the wrapper div — inline, no media query could reach it, so the two
   cards stayed on fixed min-content tracks and the second one sat off a phone screen. */
.qt-config-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; align-items: stretch; }
.qt-config-card h3 { margin: 0 0 6px; font-size: var(--ork-font-size-xl); color: var(--ork-text); }
.qt-config-card h3 i { margin-right: 6px; color: var(--ork-link); }
.qt-stat-row { display: flex; gap: 18px; margin-bottom: 14px; flex-wrap: wrap; }
.qt-mini-stat { font-size: var(--ork-font-size-base); color: var(--rp-text-muted); }
.qt-mini-stat strong { color: var(--ork-link); font-size: var(--ork-font-size-xl); }

/* ── Form & sections ───────────────────────────────────── */
.qt-config-form { display: flex; flex-direction: column; flex: 1; }
.qt-section { padding-top: 14px; margin-top: 14px; border-top: 1px solid var(--rp-divider); }
.qt-section:first-of-type { padding-top: 0; margin-top: 0; border-top: none; }
.qt-section-header { font-size: var(--ork-font-size-xs); font-weight: 700; color: var(--rp-text-muted); text-transform: uppercase; letter-spacing: 0.08em; margin-bottom: 10px; }

/* ── Form rows ─────────────────────────────────────────── */
.qt-form-row { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; flex-wrap: wrap; }
.qt-form-row:last-child { margin-bottom: 0; }
.qt-form-row label { font-size: var(--ork-font-size-base); font-weight: 600; color: var(--rp-text-muted); min-width: 160px; text-transform: uppercase; letter-spacing: 0.04em; }
.qt-form-row input[type=number] { width: 80px; padding: 5px 8px; border: 1px solid var(--ork-input-border); background: var(--ork-card-bg); border-radius: var(--ork-radius-sm); font-size: var(--ork-font-size-md); box-sizing: border-box; }
.qt-hint-inline { font-size: var(--ork-font-size-sm); color: var(--rp-text-muted); }
.qt-form-row.qt-stack { align-items: flex-start; }
.qt-form-row.qt-stack > label { padding-top: 6px; }
.qt-field-grow { flex: 1; min-width: 0; }
.qt-text-input { width: 100%; padding: 5px 8px; border: 1px solid var(--ork-input-border); background: var(--ork-card-bg); border-radius: var(--ork-radius-sm); font-size: var(--ork-font-size-md); }
.qt-textarea { width: 100%; padding: 5px 8px; border: 1px solid var(--ork-input-border); background: var(--ork-card-bg); border-radius: var(--ork-radius-sm); font-size: var(--ork-font-size-md); font-family: inherit; resize: vertical; box-sizing: border-box; }
.qt-help-text { font-size: var(--ork-font-size-sm); color: var(--rp-text-muted); margin-top: 3px; }
.qt-required { color: var(--ork-red-danger); margin-left: 2px; }

/* ── Validity segmented toggle ─────────────────────────── */
.qt-validity-row { flex-direction: column; align-items: stretch; gap: 8px; }
.qt-validity-row > label { min-width: 0; }
.qt-validity-toggle { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.qt-segmented { display: inline-flex; border: 1px solid var(--rp-border); border-radius: var(--ork-radius-sm); overflow: hidden; background: var(--rp-bg-light, #f7fafc); }
.qt-segmented label.qt-radio-opt { position: relative; cursor: pointer; padding: 5px 12px; font-size: var(--ork-font-size-base); font-weight: 600; color: var(--rp-text-muted); text-transform: none; letter-spacing: 0; min-width: 0; margin: 0; border-right: 1px solid var(--rp-border); transition: background 0.12s, color 0.12s; }
.qt-segmented label.qt-radio-opt:last-child { border-right: none; }
.qt-segmented input[type=radio] { position: absolute; opacity: 0; pointer-events: none; }
.qt-segmented label.qt-radio-opt.qt-active { background: var(--ork-btn-bright-hover-bg); color: var(--ork-text-on-accent); }
.qt-validity-days, .qt-validity-until { padding: 5px 8px; border: 1px solid var(--ork-input-border); background: var(--ork-card-bg); border-radius: var(--ork-radius-sm); font-size: var(--ork-font-size-md); box-sizing: border-box; }
.qt-validity-days { width: 100px; }
.qt-validity-until { width: 170px; }
.qt-validity-warn { display: none; align-items: flex-start; gap: 8px; background: var(--ork-alert-warning-bg); border: 1px solid var(--ork-alert-warning-border); border-left: 4px solid var(--ork-star); border-radius: var(--ork-radius-sm); padding: 9px 12px; font-size: var(--ork-font-size-base); line-height: 1.4; color: var(--ork-alert-warning-text); }
.qt-validity-warn i { color: var(--ork-text-warn); margin-top: 1px; flex-shrink: 0; }

/* ── Toggle switch (label .... [switch]) ───────────────── */
.qt-switch-row { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
.qt-switch-row:last-child { margin-bottom: 0; }
.qt-switch-row .qt-switch-label { flex: 0 1 auto; font-size: var(--ork-font-size-md); font-weight: 600; color: var(--ork-text-secondary); cursor: pointer; }
.qt-switch { appearance: none; -webkit-appearance: none; position: relative; width: 38px; height: 22px; flex-shrink: 0; background: var(--ork-toggle-off); border-radius: var(--ork-radius-pill); cursor: pointer; transition: background 0.18s; border: none; outline: none; margin: 0; padding: 0; }
.qt-switch::after { content: ""; position: absolute; top: 2px; left: 2px; width: 18px; height: 18px; background: var(--ork-toggle-knob); border-radius: 50%; transition: transform 0.18s; box-shadow: var(--ork-shadow-knob); }
.qt-switch:checked { background: var(--ork-btn-bright-hover-bg); }
.qt-switch:checked::after { transform: translateX(16px); }
.qt-switch:focus-visible { box-shadow: 0 0 0 3px rgba(43,108,176,0.25); }
.qt-switch-help { margin-left: 6px; }
/* The help icon is now a sibling of the label (it must not live inside label[for=…]), so the
   free space has to be absorbed here instead of by the label — otherwise the "?" is flung to
   the right edge of the card and its centred tooltip box overhangs the card. */
.qt-switch-row .qt-switch-help { margin-right: auto; }

/* ── Save / actions ────────────────────────────────────── */
.qt-save-row { display: flex; align-items: center; gap: 10px; margin-top: auto; padding-top: 16px; border-top: 1px solid var(--rp-divider); }
.qt-save-btn { padding: 7px 20px; background: var(--ork-btn-bright-hover-bg); color: var(--ork-text-on-accent); border: none; border-radius: var(--ork-radius-sm); font-size: var(--ork-font-size-md); font-weight: 600; cursor: pointer; }
.qt-save-btn:hover { background: var(--ork-btn-primary-bg); }
.qt-saved-msg { font-size: var(--ork-font-size-base); color: var(--ork-status-success); display: none; }
.qt-link-row { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--rp-divider); }
.qt-link-btn { display: inline-block; padding: 6px 14px; border-radius: var(--ork-radius-sm); font-size: var(--ork-font-size-base); font-weight: 600; text-decoration: none; }
.qt-link-btn-primary { background: var(--ork-btn-bright-hover-bg); color: var(--ork-text-on-accent); }
.qt-link-btn-primary:hover { background: var(--ork-btn-primary-bg); }
.qt-link-btn-ghost { background: transparent; color: var(--ork-link); border: 1px solid var(--ork-accent); }
.qt-link-btn-ghost:hover { background: var(--ork-alert-info-bg); }

/* ── Tooltips (existing pattern) ───────────────────────── */
.qt-tooltip-wrap { position:relative; display:inline-block; flex-shrink:0; }
.qt-tooltip-icon { display:inline-flex; align-items:center; justify-content:center; background:none; border:none; padding:0; cursor:pointer; color:var(--ork-text-muted); font-size:var(--ork-font-size-base); margin-left:4px; }
.qt-tooltip-box { display:none; position:absolute; left:50%; transform:translateX(-50%); bottom:calc(100% + 6px); width:max-content; max-width:min(280px, calc(100vw - 24px)); background:var(--ork-tip-bg); color:var(--ork-tip-text); font-size:var(--ork-font-size-sm); line-height:1.45; padding:8px 10px; border-radius:var(--ork-radius-md); z-index:100; pointer-events:none; }
.qt-tooltip-wrap:hover .qt-tooltip-box, .qt-tooltip-wrap:focus-within .qt-tooltip-box { display:block; }
/* Touch has no :hover and the icon is not focusable by tap, so the help text was unreadable on a
   phone. Click-toggled class; pointer-events restored so tapping the box cannot fall through. */
.qt-tooltip-wrap.qt-tip-open .qt-tooltip-box { display:block; pointer-events:auto; }

/* ── Dark mode ─────────────────────────────────────────── */
html[data-theme="dark"] .qt-nav-link {
	background: var(--ork-bg-secondary, #2d3748);
	border-color: var(--ork-border, #4a5568);
	color: var(--ork-link);
}
html[data-theme="dark"] .qt-nav-link:hover {
	background: var(--ork-surface-hover);
	border-color: var(--ork-border-strong);
	color: var(--ork-link-bright);
}
html[data-theme="dark"] .qt-config-card {
	background: var(--ork-card-bg, #2d3748);
	border-color: var(--ork-border, #4a5568);
}
[data-tip] { position: relative; }
[data-tip]::after { content: attr(data-tip); position: absolute; bottom: calc(100% + 6px); left: 50%; transform: translateX(-50%); background: var(--ork-tip-bg); color: var(--ork-tip-text); font-size: var(--ork-font-size-sm); font-weight: 600; padding: 3px 8px; border-radius: var(--ork-radius-sm); white-space: normal; width: max-content; max-width: 240px; pointer-events: none; opacity: 0; transition: opacity 0.1s; z-index: 100; }
[data-tip]:hover::after { opacity: 1; }
/* fight orkui.css h1-h6 dark pill */
html[data-theme="dark"] .qt-config-card h3 {
	background: transparent !important;
	border: none !important;
	padding: 0 !important;
	border-radius: 0 !important;
	text-shadow: none !important;
	color: var(--ork-text, #e2e8f0) !important;
}
html[data-theme="dark"] .qt-config-card h3 i { color: var(--ork-link); }
html[data-theme="dark"] .qt-mini-stat strong { color: var(--ork-link); }
html[data-theme="dark"] .qt-section-header { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .qt-form-row label,
html[data-theme="dark"] .qt-switch-row .qt-switch-label,
html[data-theme="dark"] .qt-segmented label.qt-radio-opt {
	color: var(--ork-text-secondary, #cbd5e0);
}
html[data-theme="dark"] .qt-segmented { background: var(--ork-input-bg, #374151); border-color: var(--ork-border, #4a5568); }
html[data-theme="dark"] .qt-segmented label.qt-radio-opt { border-right-color: var(--ork-border, #4a5568); }
html[data-theme="dark"] .qt-segmented label.qt-radio-opt.qt-active { background: var(--ork-btn-bright-hover-bg); color: var(--ork-text-on-accent); }
html[data-theme="dark"] .qt-form-row input,
html[data-theme="dark"] .qt-text-input,
html[data-theme="dark"] .qt-textarea,
html[data-theme="dark"] .qt-validity-days,
html[data-theme="dark"] .qt-validity-until {
	background: var(--ork-input-bg, #374151);
	color: var(--ork-text, #e2e8f0);
	border-color: var(--ork-border, #4a5568);
}
html[data-theme="dark"] .qt-form-row input::placeholder,
html[data-theme="dark"] .qt-text-input::placeholder,
html[data-theme="dark"] .qt-textarea::placeholder { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .qt-hint-inline,
html[data-theme="dark"] .qt-help-text { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .qt-validity-warn { color: var(--ork-alert-warning-text); }
html[data-theme="dark"] .qt-section { border-top-color: var(--ork-border, #4a5568); }
html[data-theme="dark"] .qt-save-row,
html[data-theme="dark"] .qt-link-row { border-top-color: var(--ork-border, #4a5568); }
html[data-theme="dark"] .qt-link-btn-ghost {
	color: var(--ork-link);
	border-color: var(--ork-input-focus);
}
html[data-theme="dark"] .qt-link-btn-ghost:hover { background: var(--ork-alert-info-bg); color: var(--ork-link-bright); }
html[data-theme="dark"] .qt-saved-msg { color: var(--ork-status-success); }
html[data-theme="dark"] .qt-tooltip-icon { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .qt-required { color: var(--ork-status-danger); }
/* Test Managers card — autocomplete + manager rows + reset retakes */
html[data-theme="dark"] #qt-manager-search {
	background: var(--ork-input-bg, #374151) !important;
	border-color: var(--ork-input-border, #4a5568) !important;
	color: var(--ork-text, #e2e8f0) !important;
}
html[data-theme="dark"] #qt-manager-search::placeholder { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] #qt-manager-ac-results {
	background: var(--ork-card-bg, #2d3748) !important;
	border-color: var(--ork-border, #4a5568) !important;
	color: var(--ork-text, #e2e8f0);
}
html[data-theme="dark"] .qt-ac-item { border-bottom-color: var(--ork-border, #4a5568) !important; color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .qt-ac-item:hover { background: var(--ork-surface-hover); }
/* Keyboard/pointer highlight is a class, not an inline background — an inline hex cannot be
   reached by the dark rule and measured 1.11:1 against the dark text. */
.qt-ac-item.qt-ac-active { background: var(--ork-alert-info-bg); }
html[data-theme="dark"] .qt-ac-item.qt-ac-active { background: var(--ork-badge-gray-bg); color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .qt-manager-row { border-bottom-color: var(--ork-border, #4a5568) !important; }
html[data-theme="dark"] .qt-reset-retakes-btn {
	background: var(--ork-badge-purple-bg) !important;
	color: var(--ork-badge-purple-text) !important;
}
html[data-theme="dark"] #qt-manager-error { color: var(--ork-status-danger) !important; }
/* ── In-product confirm/alert modal (replaces native confirm/alert) ── */
.qt-confirm-overlay { display:none; position:fixed; inset:0; background:rgba(0,0,0,0.45); z-index:9500; align-items:center; justify-content:center; }
.qt-confirm-overlay.qt-open { display:flex; }
.qt-confirm-modal { background:var(--ork-card-bg); border-radius:var(--ork-radius-lg); padding:22px 24px; box-sizing:border-box; min-width:0; max-width:420px; width:100%; box-shadow:var(--ork-shadow-dialog); }
.qt-confirm-title { margin:0 0 10px; font-size:var(--ork-font-size-xl); font-weight:700; color:var(--ork-text); }
/* orkui.css paints every h1..h6 as a grey "chip" (background + border + white text-shadow).
   On a modal title that reads as a pale box — a glaring white box in dark mode. The config-card
   h3 headers were already stripped for dark above; the confirm dialog title was not. Strip it,
   specific enough to beat the global heading rule. */
.qt-confirm-title, html[data-theme="dark"] .qt-confirm-title {
	background:none; border:none; box-shadow:none; text-shadow:none; padding:0; border-radius:0;
}
.qt-confirm-body { font-size:var(--ork-font-size-md); color:var(--ork-text-secondary); line-height:1.5; margin-bottom:18px; }
.qt-confirm-footer { display:flex; gap:10px; justify-content:flex-end; }
.qt-confirm-btn { padding:7px 16px; border-radius:var(--ork-radius-md); font-size:var(--ork-font-size-md); font-weight:600; cursor:pointer; border:none; }
.qt-confirm-cancel { background:var(--ork-btn-neutral-bg); color:var(--ork-text); }
.qt-confirm-cancel:hover { background:var(--ork-btn-neutral-hover-bg); }
.qt-confirm-ok { background:var(--ork-btn-bright-hover-bg); color:var(--ork-text-on-accent); }
.qt-confirm-ok:hover { background:var(--ork-btn-primary-bg); }
.qt-confirm-ok.qt-confirm-danger { background:var(--ork-btn-danger-bg); }
.qt-confirm-ok.qt-confirm-danger:hover { background:var(--ork-btn-danger-hover-bg); }
html[data-theme="dark"] .qt-confirm-modal { background: var(--ork-bg-secondary, #2d3748); }
html[data-theme="dark"] .qt-confirm-title { color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .qt-confirm-body { color: var(--ork-text-secondary, #cbd5e0); }
html[data-theme="dark"] .qt-confirm-cancel { background: var(--ork-btn-neutral-bg); color: var(--ork-text-strong); }
html[data-theme="dark"] .qt-confirm-cancel:hover { background: var(--ork-btn-neutral-hover-bg); }

/* ── Press / keyboard feedback ─────────────────────────── */
/* Paired with the :hover rules above, not a replacement — on touch a tap otherwise gets no
   acknowledgement at all until the AJAX round-trip lands. */
.qt-save-btn:active, .qt-link-btn:active, .qt-confirm-btn:active, .qt-nav-link:active, .qt-rm-manager-btn:active { filter: brightness(0.88); transform: scale(0.97); }
.qt-save-btn:focus-visible, .qt-link-btn:focus-visible, .qt-confirm-btn:focus-visible, .qt-tooltip-icon:focus-visible { outline: 2px solid var(--ork-accent); outline-offset: 2px; }
html[data-theme="dark"] .qt-save-btn:focus-visible,
html[data-theme="dark"] .qt-link-btn:focus-visible,
html[data-theme="dark"] .qt-confirm-btn:focus-visible,
html[data-theme="dark"] .qt-tooltip-icon:focus-visible { outline-color: var(--ork-input-focus); }
/* WebKit synthesises a hover on tap and leaves it applied, latching data-tip boxes open. */
@media (hover: none) {
	[data-tip]:hover::after { opacity: 0; }
}

/* ── Reduced motion ────────────────────────────────────── */
@media (prefers-reduced-motion: reduce) {
	.qt-nav-link, .qt-segmented label.qt-radio-opt, .qt-switch, .qt-switch::after, [data-tip]::after { transition: none !important; animation: none !important; }
	.qt-save-btn:active, .qt-link-btn:active, .qt-confirm-btn:active, .qt-nav-link:active, .qt-rm-manager-btn:active { transform: none !important; }
}

/* ── Narrow viewports ──────────────────────────────────── */
@media (max-width: 900px) {
	/* Anchor the help box to the switch row so it can never leave the screen; the wrap itself is
	   only ~13px wide, which is what pushed the box up to 180px off the right edge. */
	.qt-switch-row { position: relative; }
	.qt-tooltip-wrap { position: static; }
	.qt-tooltip-box { left: 0; right: 0; width: auto; max-width: none; transform: none; }
	.qt-tooltip-icon { min-width: 44px; min-height: 44px; margin-left: 0; }
}
@media (max-width: 768px) {
	.qt-config-grid { grid-template-columns: 1fr; gap: 14px; }
	.qt-form-row { flex-direction: column; align-items: stretch; gap: 6px; }
	.qt-form-row > label { min-width: 0; width: 100%; text-transform: none; letter-spacing: 0; }
	.qt-form-row.qt-stack > label { padding-top: 0; }
	.qt-field-grow, .qt-textarea { width: 100%; }
	.qt-field-grow { flex: none; }
	/* Direct children only — the base `.qt-form-row input[type=number]` rule also reaches the
	   Days input nested in `.qt-validity-toggle`, which is handled by its own rule below. */
	.qt-form-row > input[type=number] { width: 120px; min-height: 44px; }
	.qt-validity-toggle { flex-direction: column; align-items: stretch; gap: 8px; }
	/* `input.qt-validity-days` matches the base `.qt-form-row input[type=number]` specificity and
	   comes later, so this actually wins; a bare class selector would silently lose to it. */
	.qt-form-row input.qt-validity-days, .qt-form-row input.qt-validity-until { width: 100%; min-height: 44px; }
	.qt-segmented { width: 100%; }
	/* No `white-space: nowrap` — `.qt-segmented` is `overflow:hidden` and the option has
	   `min-width:0`, so a nowrap label is clipped ("Days from passing" loses ~28px at 320). */
	.qt-segmented label.qt-radio-opt { flex: 1; display: flex; align-items: center; justify-content: center; text-align: center; min-height: 44px; }
}
@media (max-width: 600px) {
	.qt-confirm-overlay { padding: 12px; }
	/* column-reverse puts the destructive action furthest from the resting thumb. */
	.qt-confirm-footer { flex-direction: column-reverse; gap: 12px; }
	.qt-confirm-btn { width: 100%; min-height: 44px; }
	.qt-save-btn, .qt-link-btn, #qt-add-manager-btn, #qt-manager-search { min-height: 44px; }
	.qt-link-btn { display: inline-flex; align-items: center; justify-content: center; }
	.qt-switch { width: 52px; height: 30px; }
	.qt-switch::after { width: 26px; height: 26px; }
	.qt-switch:checked::after { transform: translateX(22px); }
}
</style>

<div class="rp-root qt-page">

	<!-- Header -->
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-clipboard-list rp-header-icon"></i>
				<h1 class="rp-header-title">Configure Tests</h1>
			</div>
			<div class="rp-header-scope">
				<span class="rp-scope-chip">
					<i class="fas fa-chess-rook rp-scope-chip-label"></i>
					<?= htmlspecialchars($KingdomName) ?>
				</span>
			</div>
		</div>
	</div>

	<!-- Context strip -->
	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon"></i>
		<span>Set passing requirements and manage question banks for each test type. Players take these tests from their profile page.</span>
	</div>

	<div class="rp-body">

		<!-- Sidebar -->
		<div class="rp-sidebar">
			<div class="rp-filter-card">
				<div class="rp-filter-card-header"><i class="fas fa-sitemap"></i> Navigation</div>
				<div class="rp-filter-card-body" style="display:flex;flex-direction:column;gap:8px;">
					<a class="qt-nav-link" href="<?= UIR ?>Kingdom/profile/<?= $KingdomId ?>">
						<i class="fas fa-chess-rook"></i> Kingdom Profile
					</a>
					<a class="qt-nav-link" href="<?= UIR ?>QualTest/questions/<?= $KingdomId ?>/reeve">
						<i class="fas fa-scroll"></i> Reeve's Test Questions
					</a>
					<a class="qt-nav-link" href="<?= UIR ?>QualTest/questions/<?= $KingdomId ?>/corpora">
						<i class="fas fa-scroll"></i> Corpora Test Questions
					</a>
				</div>
			</div>
		</div><!-- /.rp-sidebar -->

		<!-- Main content -->
		<div class="rp-table-area">

			<div class="qt-config-grid">
			<?php foreach (['reeve' => $ReeveConfig, 'corpora' => $CorporaConfig] as $type => $cfg): ?>
			<?php
				$count = ($type === 'reeve') ? $ReeveCount : $CorporaCount;
				$label = $typeLabels[$type];
			?>
			<div class="qt-config-card">
				<h3><i class="fas fa-scroll"></i> <?= $label ?></h3>

				<?php // getConfig() falls back to DEFAULTS when no row was ever saved, so
				      // the fields below can look deliberate when nothing was chosen. ?>
				<?php if (empty($cfg['Configured'])): ?>
				<div class="qt-unsaved-warning">
					<i class="fas fa-exclamation-triangle"></i>
					<span>
						<strong>Never saved.</strong> The values below are <em>defaults</em>, not settings anyone chose &mdash;
						nothing is stored for this test. It still runs on them<?php if ($type === 'reeve'): ?>, and the kingdom
						is <strong>not</strong> opted in to the Global Question Library<?php endif; ?>.
						Press <strong>Save</strong> below to make these settings explicit.
					</span>
				</div>
				<?php endif; ?>

				<div class="qt-stat-row">
					<div class="qt-mini-stat"><strong><?= $count ?></strong> active question<?= $count !== 1 ? 's' : '' ?></div>
				</div>

				<form class="qt-config-form" data-kingdom="<?= $KingdomId ?>" data-type="<?= $type ?>">

					<!-- Section: Scoring -->
					<div class="qt-section">
						<div class="qt-section-header">Scoring</div>
						<div class="qt-form-row">
							<label>Questions per test</label>
							<input type="number" name="QuestionCount" min="1" max="100" value="<?= (int)$cfg['QuestionCount'] ?>">
						</div>
						<div class="qt-form-row">
							<label>Pass % required</label>
							<input type="number" name="PassPercent" min="1" max="100" value="<?= (int)$cfg['PassPercent'] ?>">
						</div>
						<div class="qt-form-row qt-validity-row">
							<label>Validity</label>
							<span class="qt-validity-toggle">
								<span class="qt-segmented">
									<label class="qt-radio-opt <?= empty($cfg['ValidUntil']) ? 'qt-active' : '' ?>">
										<input type="radio" name="ValidityMode" value="days" <?= empty($cfg['ValidUntil']) ? 'checked' : '' ?>>
										Days from passing
									</label>
									<label class="qt-radio-opt <?= !empty($cfg['ValidUntil']) ? 'qt-active' : '' ?>">
										<input type="radio" name="ValidityMode" value="until" <?= !empty($cfg['ValidUntil']) ? 'checked' : '' ?>>
										Until date
									</label>
								</span>
								<input type="number" name="ValidDays" min="1"
									value="<?= (int)$cfg['ValidDays'] ?>"
									class="qt-validity-days"
									<?= !empty($cfg['ValidUntil']) ? 'disabled style="display:none"' : '' ?>>
								<input type="date" name="ValidUntil"
									value="<?= htmlspecialchars($cfg['ValidUntil'] ?? '') ?>"
									class="qt-validity-until"
									<?= empty($cfg['ValidUntil']) ? 'disabled style="display:none"' : '' ?>>
							</span>
							<div class="qt-validity-warn" style="display:<?= !empty($cfg['ValidUntil']) ? 'flex' : 'none' ?>">
								<i class="fas fa-exclamation-triangle"></i>
								<span>If your intent is to render tests invalid at a specific officer changeover, we recommend adding at least 1&ndash;2 weeks to allow the incoming officer to configure new tests.</span>
							</div>
						</div>
						<div class="qt-form-row">
							<label>Max retakes</label>
							<input type="number" name="MaxRetakes" min="0" value="<?= (int)$cfg['MaxRetakes'] ?>">
							<span class="qt-hint-inline">0 = unlimited</span>
						</div>
					</div>

					<!-- Section: Player experience -->
					<div class="qt-section">
						<div class="qt-section-header">Player Experience</div>
						<div class="qt-switch-row">
							<?php // The help icon must sit OUTSIDE the label: inside it, tapping "?" activates the switch. ?>
							<label class="qt-switch-label" for="qt-show-correct-<?= $type ?>">Display correct answer on incorrect</label>
							<span class="qt-tooltip-wrap qt-switch-help">
								<button type="button" class="qt-tooltip-icon" aria-expanded="false" aria-label="More information about displaying the correct answer"><i class="fas fa-question-circle"></i></button>
								<span class="qt-tooltip-box">When enabled, players who pick the wrong answer will see the correct answer highlighted in green. When disabled, only their incorrect choice is marked.</span>
							</span>
							<input type="checkbox" class="qt-switch" name="ShowCorrectOnIncorrect" id="qt-show-correct-<?= $type ?>" value="1" <?= !empty($cfg['ShowCorrectOnIncorrect']) ? 'checked' : '' ?>>
						</div>
						<div class="qt-form-row qt-stack">
							<label>Instructions</label>
							<div class="qt-field-grow">
								<textarea name="Instructions" rows="4" class="qt-textarea"
									placeholder="Optional instructions shown before the test begins."><?= htmlspecialchars($cfg['Instructions'] ?? '') ?></textarea>
								<div class="qt-help-text">Shown as the first card when a player begins the test. Line breaks will be preserved.</div>
							</div>
						</div>
					</div>

					<?php
					  // The version label is READ-ONLY here. It belongs to the published version:
					  // publishing requires it, and the attempt record stamps it. An editable copy
					  // on this page was a second source of truth for one fact — and the copy that
					  // WON on the player's permanent record, so retyping it here silently rewrote
					  // what future attempts claimed to have been sat under. Show it, don't own it.
					  $_liveSet = ($type === 'reeve') ? ($ReeveLiveSet ?? null) : ($CorporaLiveSet ?? null);
					  $_liveVer = $_liveSet ? trim((string)$_liveSet['RulesVersion']) : '';
					?>
					<?php if ($type === 'reeve'): ?>
					<!-- Section: Reeve only -->
					<div class="qt-section">
						<div class="qt-section-header">Reeve Only</div>
						<div class="qt-form-row qt-stack">
							<label>Rules of Play version</label>
							<div class="qt-field-grow">
								<?php if ($_liveVer !== ''): ?>
									<div class="qt-derived-value"><?= htmlspecialchars($_liveVer) ?></div>
									<div class="qt-help-text">
										From the live version &ldquo;<?= htmlspecialchars($_liveSet['Name']) ?>&rdquo;.
										Shown as a footer on every test card: &ldquo;Based on Amtgard Rules of Play Version <em>{value}</em>&rdquo;.
										Set it on the version itself &mdash; it is required before you can publish.
									</div>
								<?php else: ?>
									<div class="qt-derived-value qt-derived-empty">Not set yet</div>
									<div class="qt-help-text">
										The version label lives on each version of the test, and is required before you can publish one.
										Set it in <strong>Questions &rarr; Versions</strong>; it then appears as a footer on every test card.
									</div>
								<?php endif; ?>
							</div>
						</div>
						<div class="qt-switch-row">
							<label class="qt-switch-label" for="qt-share-<?= $type ?>">Opt-in to share questions</label>
							<span class="qt-tooltip-wrap qt-switch-help">
								<button type="button" class="qt-tooltip-icon" aria-expanded="false" aria-label="More information about sharing questions"><i class="fas fa-question-circle"></i></button>
								<span class="qt-tooltip-box">By checking this box and saving, you agree to share your active Reeve's questions with other kingdoms and you gain access to the library of questions from other kingdoms. You will still need to add any given question to your database.</span>
							</span>
							<input type="checkbox" class="qt-switch" name="ShareQuestions" id="qt-share-<?= $type ?>" value="1" <?= !empty($cfg['ShareQuestions']) ? 'checked' : '' ?>>
						</div>
					</div>
					<?php else: ?>
					<!-- Section: Corpora attribution -->
					<div class="qt-section">
						<div class="qt-section-header">Attribution</div>
						<div class="qt-form-row qt-stack">
							<label>Based on</label>
							<div class="qt-field-grow">
								<?php if ($_liveVer !== ''): ?>
									<div class="qt-derived-value"><?= htmlspecialchars($_liveVer) ?></div>
									<div class="qt-help-text">
										From the live version &ldquo;<?= htmlspecialchars($_liveSet['Name']) ?>&rdquo;.
										Shown as a footer on every test card: &ldquo;Based on <em>{value}</em>&rdquo;.
										Set it on the version itself &mdash; it is required before you can publish.
									</div>
								<?php else: ?>
									<div class="qt-derived-value qt-derived-empty">Not set yet</div>
									<div class="qt-help-text">
										The version label lives on each version of the test, and is required before you can publish one.
										Set it in <strong>Questions &rarr; Versions</strong>; it then appears as a footer on every test card.
									</div>
								<?php endif; ?>
							</div>
						</div>
					</div>
					<?php endif; ?>

					<div class="qt-save-row">
						<button type="submit" class="qt-save-btn"><i class="fas fa-save"></i> Save Settings</button>
						<span class="qt-saved-msg"><i class="fas fa-check-circle"></i> Saved</span>
					</div>
				</form>

				<div class="qt-link-row">
					<a class="qt-link-btn qt-link-btn-primary" href="<?= UIR ?>QualTest/questions/<?= $KingdomId ?>/<?= $type ?>">
						<i class="fas fa-list"></i> View Questions
					</a>
					<a class="qt-link-btn qt-link-btn-ghost" href="<?= UIR ?>QualTest/question/create/<?= $KingdomId ?>/<?= $type ?>">
						<i class="fas fa-plus"></i> Add Question
					</a>
					<button class="qt-link-btn qt-reset-retakes-btn" style="background:var(--ork-badge-purple-bg);color:var(--ork-badge-purple-text);border:none;cursor:pointer;"
					        data-kingdom="<?= $KingdomId ?>" data-type="<?= $type ?>">
						<i class="fas fa-undo-alt"></i> Reset Retakes
					</button>
				</div>
			</div>
			<?php endforeach; ?>
			</div>

		<!-- Test Managers widget -->
		<div class="qt-config-card" id="qt-managers-card">
			<h3><i class="fas fa-users-cog"></i> Test Managers</h3>
			<p style="font-size:var(--ork-font-size-base);color:var(--rp-text-muted);margin:0 0 12px;">
				Personas listed here can view and manage these tests without needing kingdom editor or officer rights.
			</p>

			<ul id="qt-manager-list" style="list-style:none;padding:0;margin:0 0 14px;">
				<?php if (empty($Managers)): ?>
				<li id="qt-no-managers" style="font-size:var(--ork-font-size-md);color:var(--rp-text-muted);">No managers added yet.</li>
				<?php else: ?>
				<?php foreach ($Managers as $mgr): ?>
				<li class="qt-manager-row" data-id="<?= (int)$mgr['MundaneId'] ?>" style="display:flex;align-items:center;gap:8px;padding:5px 0;border-bottom:1px solid var(--ork-divider);">
					<span style="flex:1;font-size:var(--ork-font-size-md);">
						<a href="<?= UIR ?>Player/index/<?= (int)$mgr['MundaneId'] ?>" target="_blank"><?= htmlspecialchars($mgr['Name']) ?></a>
						<span style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm);">&nbsp;<?= !empty($mgr['Park']) ? htmlspecialchars($mgr['Park']) : '&mdash;' ?></span>
					</span>
					<button class="qt-rm-manager-btn" data-id="<?= (int)$mgr['MundaneId'] ?>" data-tip="Remove" style="background:none;border:none;cursor:pointer;color:var(--ork-red-danger);font-size:var(--ork-font-size-xl);padding:0 4px;">
						<i class="fas fa-times-circle"></i>
					</button>
				</li>
				<?php endforeach; ?>
				<?php endif; ?>
			</ul>

			<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
				<div class="qt-manager-search-wrap" style="position:relative;">
					<input type="text" id="qt-manager-search" placeholder="Search player name&hellip;" autocomplete="off"
					       style="width:220px;padding:5px 8px;border:1px solid var(--ork-input-border);background:var(--ork-card-bg);border-radius:var(--ork-radius-sm);font-size:var(--ork-font-size-md);">
					<input type="hidden" id="qt-manager-id-input">
					<div id="qt-manager-ac-results" style="display:none;position:absolute;bottom:100%;left:0;right:0;background:var(--ork-card-bg);border:1px solid var(--ork-input-border);border-radius:var(--ork-radius-sm);box-shadow:var(--ork-shadow-dropdown);z-index:200;max-height:200px;overflow-y:auto;"></div>
				</div>
				<button id="qt-add-manager-btn" class="qt-save-btn" style="white-space:nowrap;"><i class="fas fa-user-plus"></i> Add Manager</button>
				<span id="qt-manager-error" style="font-size:var(--ork-font-size-base);color:var(--ork-red-danger);display:none;"></span>
			</div>
		</div>

		</div><!-- /.rp-table-area -->

	</div><!-- /.rp-body -->

</div><!-- /.rp-root -->

<!-- In-product confirm/alert modal -->
<div class="qt-confirm-overlay" id="qt-confirm-overlay">
	<div class="qt-confirm-modal">
		<h4 class="qt-confirm-title" id="qt-confirm-title"></h4>
		<div class="qt-confirm-body" id="qt-confirm-body"></div>
		<div class="qt-confirm-footer">
			<button type="button" class="qt-confirm-btn qt-confirm-cancel" id="qt-confirm-cancel">Cancel</button>
			<button type="button" class="qt-confirm-btn qt-confirm-ok" id="qt-confirm-ok">Confirm</button>
		</div>
	</div>
</div>

<script>
// In-product replacement for native confirm()/alert().
// qtConfirm({title, body, confirmLabel, danger, okOnly, onConfirm})
var qtConfirm = (function() {
	var overlay  = document.getElementById('qt-confirm-overlay');
	var titleEl  = document.getElementById('qt-confirm-title');
	var bodyEl   = document.getElementById('qt-confirm-body');
	var cancelEl = document.getElementById('qt-confirm-cancel');
	var okEl     = document.getElementById('qt-confirm-ok');
	var pending  = null;
	function close() { overlay.classList.remove('qt-open'); pending = null; }
	okEl.addEventListener('click', function() { var cb = pending; close(); if (cb) cb(); });
	cancelEl.addEventListener('click', close);
	overlay.addEventListener('click', function(e) { if (e.target === overlay) close(); });
	return function(opts) {
		opts = opts || {};
		titleEl.textContent = opts.title || 'Please Confirm';
		bodyEl.textContent  = opts.body || '';
		okEl.textContent    = opts.confirmLabel || (opts.okOnly ? 'OK' : 'Confirm');
		okEl.classList.toggle('qt-confirm-danger', !!opts.danger);
		cancelEl.style.display = opts.okOnly ? 'none' : '';
		pending = typeof opts.onConfirm === 'function' ? opts.onConfirm : null;
		overlay.classList.add('qt-open');
	};
})();
function qtAlert(msg) { qtConfirm({ title: 'Error', body: msg, okOnly: true }); }

// ----- Help tooltips -----
// :hover / :focus-within can never fire on touch, so the help text was unreachable on a phone.
// Click toggles a class; the CSS :hover rule is untouched, so desktop behaviour is unchanged.
(function() {
	function closeAll(except) {
		document.querySelectorAll('.qt-tooltip-wrap.qt-tip-open').forEach(function(w) {
			if (w === except) return;
			w.classList.remove('qt-tip-open');
			var b = w.querySelector('.qt-tooltip-icon');
			if (b) b.setAttribute('aria-expanded', 'false');
		});
	}
	document.querySelectorAll('.qt-tooltip-icon').forEach(function(btn) {
		btn.addEventListener('click', function(e) {
			e.preventDefault();
			var wrap = btn.closest('.qt-tooltip-wrap');
			if (!wrap) return;
			closeAll(wrap);
			var open = wrap.classList.toggle('qt-tip-open');
			btn.setAttribute('aria-expanded', open ? 'true' : 'false');
		});
	});
	document.addEventListener('click', function(e) {
		if (e.target.closest && e.target.closest('.qt-tooltip-wrap')) return;
		closeAll(null);
	});
	document.addEventListener('keydown', function(e) {
		if (e.key === 'Escape') closeAll(null);
	});
})();

(function() {
	document.querySelectorAll('.qt-config-form').forEach(function(form) {
		// Wire validity mode radio toggles
		form.querySelectorAll('input[name="ValidityMode"]').forEach(function(radio) {
			radio.addEventListener('change', function() {
				var daysInput  = form.querySelector('.qt-validity-days');
				var untilInput = form.querySelector('.qt-validity-until');
				var warnBox    = form.querySelector('.qt-validity-warn');
				if (radio.value === 'days') {
					daysInput.style.display  = '';  daysInput.disabled  = false;
					untilInput.style.display = 'none'; untilInput.disabled = true; untilInput.value = '';
					if (warnBox) warnBox.style.display = 'none';
				} else {
					untilInput.style.display = '';  untilInput.disabled  = false;
					daysInput.style.display  = 'none'; daysInput.disabled = true;
					if (warnBox) warnBox.style.display = 'flex';
				}
				// Update segmented active state
				form.querySelectorAll('.qt-segmented label.qt-radio-opt').forEach(function(lbl) {
					var input = lbl.querySelector('input[name="ValidityMode"]');
					if (input && input.checked) lbl.classList.add('qt-active');
					else lbl.classList.remove('qt-active');
				});
			});
		});

		form.addEventListener('submit', function(e) {
			e.preventDefault();
			var fd = new FormData(form);
			fd.append('KingdomId', form.dataset.kingdom);
			fd.append('TestType',  form.dataset.type);
			// Clear the inactive validity field so the server sees exactly one
			var mode = form.querySelector('input[name="ValidityMode"]:checked');
			if (mode && mode.value === 'until') {
				fd.delete('ValidDays');
			} else {
				fd.delete('ValidUntil');
			}
			fetch('<?= UIR ?>QualTestAjax/saveconfig', { method: 'POST', body: fd })
				.then(function(r) { return r.json(); })
				.then(function(j) {
					if (j.status === 0) {
						var msg = form.querySelector('.qt-saved-msg');
						if (msg) { msg.style.display = 'inline'; setTimeout(function() { msg.style.display = 'none'; }, 2500); }
						// The "Never saved / these are defaults" banner is rendered from the
						// server's Configured flag. Saving is exactly what makes that flag true,
						// so a banner still shouting "nothing is stored" after a successful save
						// is now simply wrong — and it only went away on refresh. Drop it here.
						// Scoped to THIS test's card: the two tests are configured separately, so
						// saving the Reeve's test must not clear the Corpora banner.
						var card = form.closest('.qt-config-card');
						var warn = card && card.querySelector('.qt-unsaved-warning');
						if (warn) warn.remove();
					} else {
						qtAlert(j.error || 'Error saving settings.');
					}
				});
		});
	});
})();

// ----- Reset Retakes -----
	document.querySelectorAll('.qt-reset-retakes-btn').forEach(function(btn) {
		btn.addEventListener('click', function() {
			qtConfirm({
				title: 'Reset Retake Counts',
				body: 'Reset retake counts for ALL players on this test? This cannot be undone.',
				confirmLabel: 'Reset for All Players',
				danger: true,
				onConfirm: function() {
					var fd = new FormData();
					fd.append('KingdomId', btn.dataset.kingdom);
					fd.append('TestType',  btn.dataset.type);
					fetch('<?= UIR ?>QualTestAjax/resetretakes', { method: 'POST', body: fd })
						.then(function(r) { return r.json(); })
						.then(function(j) {
							if (j.status === 0) {
								btn.textContent = '✓ Done';
								setTimeout(function() { btn.innerHTML = '<i class="fas fa-undo-alt"></i> Reset Retakes'; }, 2000);
							} else { qtAlert(j.error || 'Error resetting retakes.'); }
						});
				}
			});
		});
	});

// ----- Test Managers -----
(function() {
	var kingdomId  = <?= (int)$KingdomId ?>;
	var ajaxBase   = '<?= UIR ?>QualTestAjax/';
	var searchBase = '<?= UIR ?>SearchAjax/universal';

	var searchInput = document.getElementById('qt-manager-search');
	var idInput     = document.getElementById('qt-manager-id-input');
	var acDrop      = document.getElementById('qt-manager-ac-results');
	var _acTimer, _acItems = [], _acIndex = -1;

	function escHtml(s) {
		return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
	}

	function showManagerError(msg) {
		var el = document.getElementById('qt-manager-error');
		el.textContent = msg;
		el.style.display = msg ? 'inline' : 'none';
	}

	// Autocomplete
	function acClose() { acDrop.style.display = 'none'; _acItems = []; _acIndex = -1; }
	function acHighlight(idx) {
		_acIndex = idx;
		_acItems.forEach(function(el, i) { el.classList.toggle('qt-ac-active', i === idx); });
		if (idx >= 0 && _acItems[idx] && _acItems[idx].scrollIntoView) {
			_acItems[idx].scrollIntoView({ block: 'nearest' });
		}
	}
	function acSelect(item) {
		if (!item) return;
		searchInput.value = item.dataset.name;
		idInput.value     = item.dataset.id;
		acClose();
	}

	searchInput.addEventListener('input', function() {
		idInput.value = '';
		var q = searchInput.value.trim();
		if (q.length < 2) { acClose(); return; }
		clearTimeout(_acTimer);
		_acTimer = setTimeout(function() {
			fetch(searchBase + '&q=' + encodeURIComponent(q) + '&kid=' + kingdomId)
				.then(function(r) { return r.json(); })
				.then(function(data) {
					var items = data.players || [];
					if (!items.length) { acClose(); return; }
					acDrop.innerHTML = items.map(function(pl) {
						return '<div class="qt-ac-item" data-id="' + pl.id + '" data-name="' + escHtml(pl.name) + '"'
							+ ' style="padding:6px 10px;cursor:pointer;font-size:var(--ork-font-size-md);border-bottom:1px solid var(--ork-divider);">'
							+ escHtml(pl.name)
							+ (pl.park ? '<div style="font-size:var(--ork-font-size-sm);color:var(--ork-text-muted);">' + escHtml(pl.park) + '</div>' : '')
							+ '</div>';
					}).join('');
					acDrop.style.display = 'block';
					_acItems = Array.prototype.slice.call(acDrop.querySelectorAll('.qt-ac-item'));
					_acIndex = -1;
					_acItems.forEach(function(item, i) {
						item.addEventListener('mousedown', function(e) { e.preventDefault(); acSelect(item); });
						item.addEventListener('mouseenter', function() { acHighlight(i); });
					});
				}).catch(function(){});
		}, 220);
	});

	// Keyboard: ↓/↑ move through matches, Enter chooses, Esc closes.
	searchInput.addEventListener('keydown', function(e) {
		var open = acDrop.style.display !== 'none' && _acItems.length;
		if (e.key === 'ArrowDown') {
			if (!open) return;
			e.preventDefault();
			acHighlight((_acIndex + 1) % _acItems.length);
		} else if (e.key === 'ArrowUp') {
			if (!open) return;
			e.preventDefault();
			acHighlight((_acIndex - 1 + _acItems.length) % _acItems.length);
		} else if (e.key === 'Enter') {
			if (open && _acIndex >= 0) { e.preventDefault(); acSelect(_acItems[_acIndex]); }
			else if (open && _acItems.length === 1) { e.preventDefault(); acSelect(_acItems[0]); }
		} else if (e.key === 'Escape') {
			acClose();
		}
	});

	document.addEventListener('click', function(e) {
		if (!e.target.closest('.qt-manager-search-wrap')) acClose();
	});

	// Add button
	function buildManagerRow(id, name, park) {
		var li = document.createElement('li');
		li.className = 'qt-manager-row';
		li.dataset.id = id;
		li.style.cssText = 'display:flex;align-items:center;gap:8px;padding:5px 0;border-bottom:1px solid var(--ork-divider);';
		li.innerHTML =
			'<span style="flex:1;font-size:var(--ork-font-size-md);">' +
				'<a href="<?= UIR ?>Player/index/' + id + '" target="_blank">' + escHtml(name) + '</a>' +
				'<span style="color:var(--rp-text-muted);font-size:var(--ork-font-size-sm);">&nbsp;' + (park ? escHtml(park) : '—') + '</span>' +
			'</span>' +
			'<button class="qt-rm-manager-btn" data-id="' + id + '" data-tip="Remove" style="background:none;border:none;cursor:pointer;color:var(--ork-red-danger);font-size:var(--ork-font-size-xl);padding:0 4px;">' +
				'<i class="fas fa-times-circle"></i>' +
			'</button>';
		return li;
	}

	document.getElementById('qt-add-manager-btn').addEventListener('click', function() {
		showManagerError('');
		var mid = parseInt(idInput.value, 10);
		if (!mid || mid < 1) { showManagerError('Select a player from the list first.'); return; }

		var fd = new FormData();
		fd.append('KingdomId', kingdomId);
		fd.append('MundaneId', mid);
		fetch(ajaxBase + 'addmanager', { method: 'POST', body: fd })
			.then(function(r) { return r.json(); })
			.then(function(j) {
				if (j.status !== 0) { showManagerError(j.error || 'Error adding manager.'); return; }
				searchInput.value = '';
				idInput.value     = '';
				var noMsg = document.getElementById('qt-no-managers');
				if (noMsg) noMsg.remove();
				var existing = document.querySelector('#qt-manager-list [data-id="' + j.mundane_id + '"]');
				if (!existing) {
					document.getElementById('qt-manager-list').appendChild(buildManagerRow(j.mundane_id, j.name, j.park));
					attachRemoveHandlers();
				}
			});
	});

	function attachRemoveHandlers() {
		document.querySelectorAll('.qt-rm-manager-btn').forEach(function(btn) {
			btn.onclick = null;
			btn.addEventListener('click', function() {
				var mid = parseInt(btn.dataset.id, 10);
				var row0    = btn.closest('.qt-manager-row');
				var link    = row0 ? row0.querySelector('a') : null;
				var persona = (link && link.textContent.trim()) ? link.textContent.trim() : 'this player';
				qtConfirm({
					title: 'Remove Test Manager',
					body: 'Remove ' + persona + ' as a test manager? They will lose the ability to view and manage these tests.',
					confirmLabel: 'Remove',
					danger: true,
					onConfirm: function() {
						var fd = new FormData();
						fd.append('KingdomId', kingdomId);
						fd.append('MundaneId', mid);
						fetch(ajaxBase + 'removemanager', { method: 'POST', body: fd })
							.then(function(r) { return r.json(); })
							.then(function(j) {
								if (j.status !== 0) { showManagerError(j.error || 'Error removing manager.'); return; }
								var row = document.querySelector('#qt-manager-list [data-id="' + mid + '"]');
								if (row) row.remove();
								if (!document.querySelector('#qt-manager-list .qt-manager-row')) {
									var li = document.createElement('li');
									li.id = 'qt-no-managers';
									li.style.cssText = 'font-size:var(--ork-font-size-md);color:var(--rp-text-muted);';
									li.textContent = 'No managers added yet.';
									document.getElementById('qt-manager-list').appendChild(li);
								}
							});
					}
				});
			});
		});
	}

	attachRemoveHandlers();
})();
</script>
