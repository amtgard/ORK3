<?php if (!empty($Error)): ?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css">
<div class="rp-context" style="background:var(--ork-badge-red-bg);border-color:var(--ork-alert-danger-border);color:var(--ork-badge-red-text);">
	<i class="fas fa-exclamation-circle rp-context-icon" style="color:var(--ork-red-danger);"></i>
	<span><?= htmlspecialchars($Error) ?></span>
</div>
<?php return; endif; ?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css">

<style>
/* ── QualTest Take Page — qt- prefix ─────────────────────── */

/* ── View Transitions ──────────────────────────────────────── */
.qt-view {
	opacity: 0;
	transform: translateY(10px);
	transition: opacity 0.25s ease, transform 0.25s ease;
	display: none;
}
.qt-view-active {
	display: block;
	opacity: 1;
	transform: translateY(0);
}
.qt-view-entering {
	display: block;
	opacity: 0;
	transform: translateY(10px);
}

/* ── Pre-Test: Overview Hero ────────────────────────────────── */
.qt-overview {
	background: var(--ork-card-bg);
	border: 1px solid var(--rp-border);
	border-radius: var(--ork-radius-lg);
	overflow: hidden;
	margin-bottom: 20px;
}
.qt-overview-header {
	display: flex;
	align-items: center;
	gap: 16px;
	padding: 28px 28px 20px;
	border-bottom: 1px solid var(--rp-divider);
	background: var(--rp-bg-light);
}
.qt-overview-icon {
	width: 56px;
	height: 56px;
	border-radius: var(--ork-radius-2xl);
	background: linear-gradient(135deg, var(--ork-btn-bright-bg), var(--ork-btn-primary-bg));
	display: flex;
	align-items: center;
	justify-content: center;
	color: var(--ork-text-on-accent);
	font-size: var(--ork-font-size-4xl);
	flex-shrink: 0;
}
.qt-overview-info { flex: 1; }
.qt-overview-title {
	font-size: var(--ork-font-size-3xl);
	font-weight: 700;
	color: var(--rp-text);
	margin: 0;
	/* reset global heading styles */
	background: transparent;
	border: none;
	padding: 0;
	border-radius: 0;
	text-shadow: none;
}
.qt-overview-scope {
	font-size: var(--ork-font-size-md);
	color: var(--rp-text-muted);
	margin-top: 3px;
}
.qt-overview-scope a {
	color: var(--rp-accent);
	text-decoration: none;
}
.qt-overview-scope a:hover { text-decoration: underline; }

/* ── Stat chips ─────────────────────────────────────────────── */
.qt-stat-chips {
	display: flex;
	gap: 12px;
	flex-wrap: wrap;
	padding: 20px 28px;
	border-bottom: 1px solid var(--rp-divider);
}
.qt-stat-chip {
	display: flex;
	align-items: center;
	gap: 8px;
	padding: 10px 18px;
	background: var(--rp-bg-light);
	border: 1px solid var(--rp-border);
	border-radius: var(--ork-radius-lg);
	flex: 1 1 0;
	min-width: 120px;
}
.qt-stat-chip-icon {
	font-size: var(--ork-font-size-xl);
	color: var(--rp-accent);
	width: 20px;
	text-align: center;
	flex-shrink: 0;
}
.qt-stat-chip-text {
	font-size: var(--ork-font-size-base);
	color: var(--rp-text-muted);
	line-height: 1.3;
}
.qt-stat-chip-value {
	font-weight: 700;
	color: var(--rp-text);
	font-size: var(--ork-font-size-lg);
	display: block;
}

/* ── Status badge (large pill) ──────────────────────────────── */
.qt-status-section { padding: 20px 28px; border-bottom: 1px solid var(--rp-divider); }
.qt-status-pill {
	display: inline-flex;
	align-items: center;
	gap: 8px;
	padding: 8px 20px;
	border-radius: var(--ork-radius-pill);
	font-size: var(--ork-font-size-lg);
	font-weight: 700;
}
.qt-status-pill-pass    { background: #c6f6d5; color: #276749; }
.qt-status-pill-expired { background: #fef3c7; color: #b7791f; }
.qt-status-pill-none    { background: #edf2f7; color: #718096; }
.qt-status-pill-blocked { background: #fed7d7; color: #9b2c2c; }
.qt-status-detail {
	font-size: var(--ork-font-size-md);
	color: var(--rp-text-muted);
	line-height: 1.55;
	margin-top: 10px;
}
.qt-status-detail strong { color: var(--rp-text-body); }

/* ── Instructions callout ───────────────────────────────────── */
.qt-instructions-section { padding: 20px 28px; border-bottom: 1px solid var(--rp-divider); }
.qt-instructions-box {
	padding: 14px 18px;
	background: var(--ork-alert-info-bg);
	border: 1px solid var(--ork-line-info);
	border-left: 4px solid var(--ork-accent);
	border-radius: 0 var(--ork-radius-md) var(--ork-radius-md) 0;
	font-size: var(--ork-font-size-lg);
	color: var(--ork-blue-primary);
	line-height: 1.65;
	white-space: pre-line;
}
.qt-instructions-label {
	font-size: var(--ork-font-size-sm);
	font-weight: 700;
	text-transform: uppercase;
	letter-spacing: 0.05em;
	color: var(--ork-link);
	margin-bottom: 8px;
	display: flex;
	align-items: center;
	gap: 5px;
}

/* ── "What to expect" blurb ─────────────────────────────────── */
.qt-expect-section { padding: 20px 28px; border-bottom: 1px solid var(--rp-divider); }
.qt-expect-blurb {
	display: flex;
	align-items: flex-start;
	gap: 10px;
	padding: 12px 16px;
	background: var(--ork-bg-inset);
	border: 1px solid var(--ork-border);
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-md);
	color: var(--rp-text-body);
	line-height: 1.55;
}
.qt-expect-blurb-icon {
	color: var(--rp-accent);
	flex-shrink: 0;
	margin-top: 2px;
}

/* ── CTA area ───────────────────────────────────────────────── */
.qt-cta-section { padding: 24px 28px; text-align: center; }
.qt-begin-btn {
	display: inline-flex;
	align-items: center;
	gap: 10px;
	padding: 14px 40px;
	background: linear-gradient(135deg, var(--ork-btn-bright-bg), var(--ork-btn-primary-bg));
	color: var(--ork-text-on-accent);
	border: none;
	border-radius: var(--ork-radius-lg);
	font-size: var(--ork-font-size-xl);
	font-weight: 700;
	cursor: pointer;
	transition: background 0.15s, transform 0.15s, box-shadow 0.15s;
	box-shadow: 0 2px 8px rgba(43, 108, 176, 0.25);
}
.qt-begin-btn:hover {
	background: linear-gradient(135deg, var(--ork-btn-primary-bg), var(--ork-btn-primary-hover-bg));
	transform: translateY(-1px);
	box-shadow: 0 4px 14px rgba(43, 108, 176, 0.35);
}
.qt-begin-btn:active { transform: translateY(0); }
.qt-cta-back {
	display: inline-flex;
	align-items: center;
	gap: 7px;
	margin-top: 14px;
	font-size: var(--ork-font-size-md);
	color: var(--rp-text-muted);
	text-decoration: none;
	transition: color 0.15s;
}
.qt-cta-back:hover { color: var(--rp-accent); }
.qt-blocked-msg {
	display: flex;
	align-items: flex-start;
	gap: 10px;
	padding: 14px 18px;
	background: var(--ork-badge-red-bg);
	border: 1px solid var(--ork-line-danger);
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-md);
	color: var(--ork-badge-red-text);
	line-height: 1.5;
	max-width: 520px;
	margin: 0 auto 14px;
	text-align: left;
}

/* ── Question View ─────────────────────────────────────────── */
.qt-question-card {
	background: var(--ork-card-bg);
	border: 1px solid var(--rp-border);
	border-radius: var(--ork-radius-lg);
	padding: 24px 28px;
	margin-bottom: 20px;
}

/* Segmented progress bar */
.qt-progress-header {
	display: flex;
	justify-content: space-between;
	align-items: center;
	gap: 10px;
	margin-bottom: 10px;
}
/* Wraps only the two live-updating readouts, so the Exit button next to them
   isn't re-announced every time the question changes. */
.qt-progress-live {
	display: flex;
	justify-content: space-between;
	align-items: center;
	gap: 10px;
	flex: 1 1 auto;
	min-width: 0;
}
.qt-exit-link {
	background: none;
	border: 0;
	color: var(--rp-text-muted);
	font-size: var(--ork-font-size-md);
	padding: 8px;
	cursor: pointer;
	flex: 0 0 auto;
}
.qt-exit-link:hover { color: var(--rp-accent); }
.qt-progress-text {
	font-size: var(--ork-font-size-base);
	font-weight: 600;
	color: var(--rp-text-muted);
}
.qt-progress-score {
	font-size: var(--ork-font-size-sm);
	color: var(--rp-text-hint);
}
.qt-progress-segments {
	display: flex;
	gap: 3px;
	margin-bottom: 24px;
}
.qt-progress-seg {
	flex: 1;
	height: 8px;
	border-radius: var(--ork-radius-sm);
	background: var(--ork-bg-tertiary);
	transition: background 0.3s;
}
.qt-progress-seg-done {
	background: #38a169;
}
.qt-progress-seg-current {
	background: #2b6cb0;
	box-shadow: 0 0 0 2px rgba(43, 108, 176, 0.25);
}

/* Question text */
.qt-q-text {
	font-size: var(--ork-font-size-2xl);
	font-weight: 600;
	color: var(--ork-text);
	margin-bottom: 22px;
	line-height: 1.6;
	padding-bottom: 16px;
	border-bottom: 1px solid var(--rp-divider);
}

/* Answer options — card style */
.qt-answers { list-style: none; padding: 0; margin: 0 0 18px; }
.qt-answer-item { margin-bottom: 10px; }
.qt-answer-label {
	display: flex;
	align-items: flex-start;
	gap: 12px;
	padding: 14px 18px;
	border: 2px solid var(--ork-border);
	background: var(--ork-bg-inset);
	border-radius: var(--ork-radius-lg);
	cursor: pointer;
	font-size: var(--ork-font-size-lg);
	color: var(--ork-text);
	transition: background 0.15s, border-color 0.15s, box-shadow 0.15s, transform 0.15s;
	line-height: 1.5;
}
.qt-answer-radio {
	width: 20px;
	height: 20px;
	border-radius: 50%;
	border: 2px solid var(--ork-border-dark);
	flex-shrink: 0;
	margin-top: 1px;
	display: flex;
	align-items: center;
	justify-content: center;
	transition: border-color 0.15s, background 0.15s;
}
.qt-answer-radio-inner {
	width: 10px;
	height: 10px;
	border-radius: 50%;
	background: transparent;
	transition: background 0.15s;
}
/* "Select all that apply" questions get a square checkbox instead of the round
   radio, so the affordance itself says more-than-one is allowed. Multi options
   carry their own tick element, so none of the radio-inner fill rules apply. */
.qt-answer-radio.qt-answer-check {
	border-radius: var(--ork-radius-sm);
}
.qt-answer-check-tick {
	width: 10px;
	height: 6px;
	border: 2px solid transparent;
	border-top: 0;
	border-right: 0;
	transform: translateY(-2px) rotate(-45deg);
	transition: border-color 0.15s;
}
.qt-answer-label.qt-ans-selected:not(.qt-ans-correct):not(.qt-ans-wrong) .qt-answer-check-tick {
	border-color: #2b6cb0;
}
.qt-answer-label.qt-ans-correct .qt-answer-check-tick,
.qt-answer-label.qt-ans-wrong .qt-answer-check-tick {
	border-color: #fff;
}
.qt-answer-label:hover:not(.qt-ans-disabled):not(.qt-ans-correct):not(.qt-ans-wrong) {
	background: var(--ork-card-bg);
	border-color: #bee3f8;
	box-shadow: var(--ork-shadow-card-hover);
	transform: translateY(-1px);
}
.qt-answer-label:hover:not(.qt-ans-disabled):not(.qt-ans-correct):not(.qt-ans-wrong) .qt-answer-radio {
	border-color: #2b6cb0;
}
.qt-answer-label.qt-ans-selected:not(.qt-ans-correct):not(.qt-ans-wrong) {
	border-color: #2b6cb0;
	background: #ebf8ff;
}
.qt-answer-label.qt-ans-selected:not(.qt-ans-correct):not(.qt-ans-wrong) .qt-answer-radio {
	border-color: #2b6cb0;
}
.qt-answer-label.qt-ans-selected:not(.qt-ans-correct):not(.qt-ans-wrong) .qt-answer-radio-inner {
	background: #2b6cb0;
}
.qt-answer-label.qt-ans-correct {
	background: #f0fff4;
	border-color: #38a169;
	color: #276749;
	pointer-events: none;
}
.qt-answer-label.qt-ans-correct .qt-answer-radio {
	border-color: #38a169;
	background: #38a169;
}
.qt-answer-label.qt-ans-correct .qt-answer-radio-inner {
	background: #fff;
}
.qt-answer-label.qt-ans-wrong {
	background: #fff5f5;
	border-color: #e53e3e;
	color: #9b2c2c;
	pointer-events: none;
}
.qt-answer-label.qt-ans-wrong .qt-answer-radio {
	border-color: #e53e3e;
	background: #e53e3e;
}
.qt-answer-label.qt-ans-wrong .qt-answer-radio-inner {
	background: #fff;
}
.qt-answer-label.qt-ans-disabled {
	pointer-events: none;
	opacity: 0.55;
}
/* Correct/incorrect must not be carried by colour alone — scored options get a
   ✓/✗ glyph plus off-screen text for assistive tech. */
.qt-ans-marker {
	margin-left: auto;
	flex-shrink: 0;
	padding-left: 8px;
}
.qt-sr-only {
	position: absolute;
	width: 1px;
	height: 1px;
	padding: 0;
	margin: -1px;
	overflow: hidden;
	clip: rect(0, 0, 0, 0);
	white-space: nowrap;
	border: 0;
}
/* Programmatic focus targets for view transitions — no visible ring wanted. */
.qt-q-text:focus,
.qt-result-heading:focus { outline: none; }

/* Feedback bar with slide-down animation */
.qt-feedback {
	padding: 12px 18px;
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-lg);
	font-weight: 600;
	margin-top: 14px;
	overflow: hidden;
	max-height: 0;
	opacity: 0;
	transition: max-height 0.3s ease, opacity 0.3s ease, padding 0.3s ease, margin 0.3s ease;
	padding-top: 0;
	padding-bottom: 0;
	margin-top: 0;
}
.qt-feedback.qt-feedback-show {
	/* em, not px — a px cap clips the message at large text sizes (WCAG 1.4.4). */
	max-height: 8em;
	opacity: 1;
	padding: 12px 18px;
	margin-top: 14px;
}
.qt-fb-correct { background: #c6f6d5; color: #276749; }
.qt-fb-wrong   { background: #fed7d7; color: #9b2c2c; }

/* Navigation row */
.qt-nav-row {
	display: flex;
	justify-content: flex-end;
	align-items: center;
	margin-top: 18px;
	gap: 10px;
}
.qt-nav-btn {
	display: inline-flex;
	align-items: center;
	gap: 8px;
	padding: 10px 26px;
	background: var(--ork-btn-bright-hover-bg);
	color: var(--ork-text-on-accent);
	border: none;
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-lg);
	font-weight: 700;
	cursor: pointer;
	transition: background 0.15s, transform 0.1s;
}
.qt-nav-btn:hover { background: var(--ork-btn-primary-bg); transform: translateY(-1px); }
.qt-nav-btn:active { transform: translateY(0); }

/* Card footer (Rules of Play attribution) */
.qt-card-footer {
	margin-top: 20px;
	padding-top: 12px;
	border-top: 1px solid var(--rp-divider);
	font-size: var(--ork-font-size-sm);
	color: var(--rp-text-muted);
	text-align: center;
	font-style: italic;
}

/* Report question */
.qt-report-area { margin-top: 14px; }
.qt-report-toggle-btn {
	background: none;
	border: none;
	font-size: var(--ork-font-size-base);
	color: var(--ork-text-muted);
	cursor: pointer;
	padding: 4px 0;
	display: inline-flex;
	align-items: center;
	gap: 5px;
}
.qt-report-toggle-btn:hover { color: var(--ork-red-danger); }
.qt-report-form {
	margin-top: 8px;
	display: flex;
	align-items: center;
	gap: 6px;
	flex-wrap: wrap;
}
.qt-report-select {
	padding: 5px 8px;
	border: 1px solid var(--ork-input-border);
	background: var(--ork-input-bg);
	border-radius: var(--ork-radius-sm);
	font-size: var(--ork-font-size-md);
	/* A native select sizes to its widest option; clamp it to the flex row. */
	box-sizing: border-box;
	min-width: 0;
	max-width: 100%;
}
.qt-report-select:focus { background: var(--ork-card-bg); }
/* Shown only for "Other", which says nothing without the reporter's own words. */
.qt-report-comment {
	flex: 1 1 100%;
	box-sizing: border-box;
	width: 100%;
	max-width: 480px;
	padding: 6px 8px;
	border: 1px solid var(--ork-input-border);
	background: var(--ork-input-bg);
	border-radius: var(--ork-radius-sm);
	font: inherit;
	font-size: var(--ork-font-size-md);
	resize: vertical;
}
.qt-report-comment[hidden] { display: none; }
.qt-report-comment:focus { background: var(--ork-card-bg); }
.qt-report-submit {
	padding: 5px 12px;
	background: var(--ork-btn-danger-bg);
	color: var(--ork-text-on-accent);
	border: none;
	border-radius: var(--ork-radius-sm);
	font-size: var(--ork-font-size-base);
	font-weight: 600;
	cursor: pointer;
}
.qt-report-submit:hover { background: var(--ork-btn-danger-hover-bg); }
.qt-report-cancel {
	padding: 5px 10px;
	background: transparent;
	color: var(--ork-text-muted);
	border: 1px solid var(--ork-border-dark);
	border-radius: var(--ork-radius-sm);
	font-size: var(--ork-font-size-base);
	cursor: pointer;
}
.qt-report-thanks {
	font-size: var(--ork-font-size-base);
	color: var(--ork-status-success);
	display: none;
}

/* Question card content fade for next-question transition */
.qt-question-content {
	transition: opacity 0.2s ease;
}
.qt-question-content-fading {
	opacity: 0;
}

/* ── Loading ─────────────────────────────────────────────── */
.qt-loading {
	text-align: center;
	padding: 60px 0;
	color: var(--rp-text-muted);
	font-size: var(--ork-font-size-xl);
	opacity: 0;
	transition: opacity 0.2s ease;
	/* opacity:0 alone still reserved a 186px blank band above the overview. */
	display: none;
}
.qt-loading.qt-loading-show {
	opacity: 1;
	display: block;
}
.qt-loading-spinner {
	font-size: var(--ork-font-size-6xl);
	margin-bottom: 12px;
	display: block;
	color: var(--rp-accent);
}
.qt-error-msg {
	background: var(--ork-badge-red-bg);
	border: 1px solid var(--ork-alert-danger-border);
	color: var(--ork-badge-red-text);
	padding: 11px 16px;
	border-radius: var(--ork-radius-md);
	font-size: var(--ork-font-size-md);
	margin-bottom: 16px;
	display: none;
}

/* ── Result View ─────────────────────────────────────────── */
.qt-result-card {
	background: var(--ork-card-bg);
	border: 1px solid var(--rp-border);
	border-radius: var(--ork-radius-lg);
	padding: 48px 28px 36px;
	margin-bottom: 20px;
	text-align: center;
}
.qt-result-icon { font-size: 4rem; margin-bottom: 16px; }
.qt-result-heading {
	font-size: var(--ork-font-size-4xl);
	font-weight: 700;
	margin: 0 0 8px;
	/* reset global heading styles */
	background: transparent;
	border: none;
	padding: 0;
	border-radius: 0;
	text-shadow: none;
}
.qt-result-heading-pass { color: #276749; }
.qt-result-heading-fail { color: #9b2c2c; }
.qt-result-score {
	font-size: 3rem;
	font-weight: 800;
	margin-bottom: 6px;
	line-height: 1.1;
}
.qt-result-pass  { color: #276749; }
.qt-result-fail  { color: #9b2c2c; }
.qt-result-breakdown {
	font-size: var(--ork-font-size-xl);
	color: var(--rp-text-body);
	margin-bottom: 6px;
}
.qt-result-detail {
	font-size: var(--ork-font-size-lg);
	color: var(--rp-text-muted);
	margin-bottom: 20px;
}
.qt-result-expiry-badge {
	display: inline-flex;
	align-items: center;
	gap: 7px;
	padding: 8px 20px;
	border-radius: var(--ork-radius-pill);
	font-size: var(--ork-font-size-md);
	font-weight: 600;
	margin-bottom: 28px;
	background: var(--ork-badge-green-bg);
	color: var(--ork-status-success);
}
.qt-result-actions {
	display: flex;
	justify-content: center;
	gap: 14px;
	flex-wrap: wrap;
}
.qt-back-link {
	display: inline-flex;
	align-items: center;
	gap: 8px;
	padding: 11px 24px;
	background: transparent;
	color: var(--ork-link);
	border: 2px solid var(--ork-link);
	border-radius: var(--ork-radius-lg);
	font-size: var(--ork-font-size-lg);
	font-weight: 600;
	text-decoration: none;
	transition: background 0.15s, transform 0.1s;
}
.qt-back-link:hover { background: var(--ork-alert-info-bg); transform: translateY(-1px); }

/* ── Answer review (post-test + history drill-in) ───────────── */
.qt-review-toggle {
	display: inline-flex; align-items: center; gap: 8px;
	margin-top: 8px; padding: 9px 20px;
	background: transparent; color: var(--ork-text-secondary);
	border: 2px solid var(--ork-border-dark); border-radius: var(--ork-radius-lg);
	font-size: var(--ork-font-size-md); font-weight: 600; cursor: pointer;
	transition: background 0.15s;
}
.qt-review-toggle:hover { background: var(--ork-bg-secondary); }
.qt-review-wrap { margin-top: 18px; text-align: left; }
.qt-review-q {
	border: 1px solid var(--ork-border); border-radius: var(--ork-radius-xl);
	padding: 14px 16px; margin-bottom: 12px; background: var(--ork-bg-inset);
}
.qt-review-q-head { display: flex; align-items: flex-start; gap: 10px; margin-bottom: 10px; }
.qt-review-q-badge { flex: 0 0 auto; font-size: var(--ork-font-size-xl); line-height: 1.3; }
.qt-review-q-correct .qt-review-q-badge { color: #276749; }
.qt-review-q-wrong   .qt-review-q-badge { color: #9b2c2c; }
.qt-review-q-text { font-weight: 600; color: var(--ork-text); }
.qt-review-opt {
	display: flex; align-items: center; gap: 9px;
	padding: 7px 10px; border-radius: var(--ork-radius-lg); font-size: var(--ork-font-size-md);
	color: var(--ork-text-secondary); margin: 3px 0;
}
.qt-review-opt-correct   { background: #f0fff4; color: #276749; }
.qt-review-opt-wrongpick { background: #fff5f5; color: #9b2c2c; }
.qt-review-opt-icon { flex: 0 0 1.1em; text-align: center; }
.qt-review-opt-tag { margin-left: auto; font-size: var(--ork-font-size-sm); font-weight: 700; text-transform: uppercase; letter-spacing: .04em; opacity: .8; }

/* ── Test history list (status view) ────────────────────────── */
.qt-history-section { padding: 16px 22px 4px; }
.qt-history-title { font-size: var(--ork-font-size-base); font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--ork-text-muted); margin-bottom: 10px; }
.qt-history-item {
	display: flex; align-items: center; gap: 12px; width: 100%;
	padding: 11px 14px; margin-bottom: 8px;
	background: var(--ork-bg-inset); border: 1px solid var(--ork-border); border-radius: var(--ork-radius-lg);
	cursor: pointer; text-align: left; font: inherit;
	transition: border-color 0.15s, box-shadow 0.15s;
}
.qt-history-item:hover { border-color: var(--ork-border-strong); box-shadow: var(--ork-shadow-card-hover); }
.qt-history-outcome { flex: 0 0 auto; font-size: var(--ork-font-size-2xl); }
.qt-history-pass .qt-history-outcome { color: var(--ork-status-success); }
.qt-history-fail .qt-history-outcome { color: var(--ork-badge-red-text); }
.qt-history-meta { display: flex; flex-direction: column; gap: 1px; }
.qt-history-score { font-weight: 700; color: var(--ork-text); font-size: var(--ork-font-size-lg); }
.qt-history-date { font-size: var(--ork-font-size-base); color: var(--ork-text-muted); }
.qt-history-chevron { margin-left: auto; color: var(--ork-text-hint); }
.qt-history-detail { padding: 4px 14px 2px; }
/* Shared muted text for the JS-rendered loading/empty states (was inline #718096,
   which has no dark override and measures 2.99:1 on the dark card). */
.qt-modal-muted { color: var(--ork-text-muted); }

/* Light only: .rp-table-area is pure layout on this page; the qt cards are the
   L1 surfaces, so drop the wrapper chrome (no white frame around white cards).
   The history list sits outside .qt-overview, so it becomes its own card.
   Dark keeps its #1e2433 frame. */
html:not([data-theme="dark"]) .rp-table-area {
	background: transparent; border-color: transparent; box-shadow: none; padding: 0;
}
html:not([data-theme="dark"]) .qt-history-section {
	background: var(--ork-card-bg); border: 1px solid var(--rp-border); border-radius: var(--ork-radius-lg);
}
html:not([data-theme="dark"]) .qt-loading { color: var(--ork-text-on-ground); }

html[data-theme="dark"] .qt-review-q,
html[data-theme="dark"] .qt-history-item { background: var(--ork-card-bg); border-color: var(--ork-border); }
html[data-theme="dark"] .qt-review-q-text,
html[data-theme="dark"] .qt-history-score { color: var(--ork-text-strong); }
html[data-theme="dark"] .qt-review-opt { color: var(--ork-text-secondary); }
/* Dark: clearly-filled pills with near-white text, matching the reeve/corpora
   results report — state reads from the fill + left accent, text stays high
   contrast (a faint tint or pale-on-saturated both read poorly here). */
html[data-theme="dark"] .qt-review-opt-correct   { background: #24503c; color: #eafff4; border-left: 3px solid #48bb78; }
html[data-theme="dark"] .qt-review-opt-wrongpick { background: #532a2e; color: #ffe9e9; border-left: 3px solid #f56565; }
html[data-theme="dark"] .qt-review-opt-tag { opacity: 1; color: var(--ork-text-secondary); }
/* The ✓/✗ question badge keeps the light-mode dark green/red otherwise. */
html[data-theme="dark"] .qt-review-q-correct .qt-review-q-badge { color: #68d391; }
html[data-theme="dark"] .qt-review-q-wrong   .qt-review-q-badge { color: #fc8181; }
html[data-theme="dark"] .qt-review-toggle { color: var(--ork-text-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .qt-review-toggle:hover { background: var(--ork-bg-tertiary); }

/* ── Mobile ─────────────────────────────────────────────────── */
@media (max-width: 600px) {
	.qt-overview-header { padding: 20px 18px 16px; gap: 12px; }
	.qt-overview-icon { width: 44px; height: 44px; font-size: var(--ork-font-size-3xl); border-radius: var(--ork-radius-xl); }
	.qt-overview-title { font-size: var(--ork-font-size-2xl); }
	.qt-stat-chips { padding: 16px 18px; gap: 8px; }
	/* Border-box + half-gap subtraction, else the chip's own padding/border pushes
	   the intended 2-up row down to 1-up. */
	.qt-stat-chip { box-sizing: border-box; min-width: calc(50% - 4px); flex: 1 1 calc(50% - 4px); padding: 8px 12px; }
	.qt-status-section, .qt-instructions-section, .qt-expect-section, .qt-cta-section { padding: 16px 18px; }
	.qt-begin-btn { width: 100%; justify-content: center; padding: 14px 20px; }
	.qt-cta-back { display: flex; justify-content: center; align-items: center; min-height: 44px; }
	.qt-question-card { padding: 18px 16px; }
	.qt-answer-label { padding: 12px 14px; }
	.qt-nav-row { flex-direction: column; }
	.qt-nav-btn { width: 100%; justify-content: center; }
	.qt-result-card { padding: 32px 18px 28px; }
	.qt-result-score { font-size: var(--ork-font-size-7xl); }
	.qt-result-actions { flex-direction: column; }
	.qt-back-link { width: 100%; justify-content: center; }
	.qt-blocked-msg { margin-left: 0; margin-right: 0; }
	/* The width:100% rules above assume border-box; without it the padding
	   overhangs the column (Back to Kingdom rendered 289px in a 238px column). */
	.qt-begin-btn, .qt-nav-btn, .qt-back-link, .qt-review-toggle, .qt-blocked-msg, .qt-confirm-btn { box-sizing: border-box; }
	/* Progress row wraps so the readouts and Exit don't fight for 238px. */
	.qt-progress-header { flex-wrap: wrap; gap: 4px 10px; }
	.qt-progress-live { flex: 1 1 100%; }
	.qt-exit-link { margin-left: auto; min-height: 44px; }
	/* Non-colour cue for answered segments (they are only 8px tall). */
	.qt-progress-seg-done {
		background-image: linear-gradient(45deg, rgba(255,255,255,.35) 25%, transparent 25%, transparent 50%, rgba(255,255,255,.35) 50%, rgba(255,255,255,.35) 75%, transparent 75%);
		background-size: 6px 6px;
	}
	/* Report form: stack, and 16px on the select so iOS doesn't zoom on focus. */
	.qt-report-form { flex-direction: column; align-items: stretch; }
	.qt-report-select { width: 100%; font-size: 16px; }
	.qt-report-comment { flex: 0 0 auto; max-width: none; font-size: 16px; }
	/* Touch targets */
	.qt-nav-btn, #qt-multi-submit-btn { padding: 13px 26px; min-height: 48px; }
	.qt-report-toggle-btn, .qt-report-submit, .qt-report-cancel, .qt-review-toggle {
		min-height: 44px;
		display: inline-flex;
		align-items: center;
		justify-content: center;
	}
	/* column-reverse keeps the confirming action furthest from the resting thumb. */
	.qt-confirm-footer { flex-direction: column-reverse; gap: 12px; }
	.qt-confirm-btn { width: 100%; min-height: 44px; }
	.qt-confirm-overlay { padding: 12px; }
}
/* A coarse pointer on a wider screen (tablet) hits the same iOS zoom threshold. */
@media (pointer: coarse) {
	.qt-report-select { font-size: 16px; min-height: 44px; }
	.qt-report-comment { font-size: 16px; }
}
/* Landscape phones: the static page chrome eats 30% of a 390px-tall viewport and
   the action row sits below the fold on every question. */
@media (max-width: 900px) and (max-height: 520px) {
	.rp-header, .rp-context { display: none; }
	/* reports.css gives .rp-table-area overflow-x:auto, which forces overflow-y to
	   compute to auto, making it the nearest scrolling ancestor of the rows below.
	   Its height is uncapped so it never scrolls, and position:sticky resolved
	   against it would never pin. `clip` is the one non-visible value that does NOT
	   establish a scroll container, so overflow-y stays visible and sticky binds to
	   the viewport. No DataTables render on this route, so nothing needs the
	   horizontal scroller here. */
	.rp-table-area { overflow-x: clip; }
	#qt-multi-submit-row, .qt-nav-row {
		position: sticky;
		bottom: 0;
		z-index: 5;
		padding: 10px 0;
		background: var(--ork-card-bg, #fff);
		box-shadow: var(--ork-shadow-bar);
	}
	html[data-theme="dark"] #qt-multi-submit-row,
	html[data-theme="dark"] .qt-nav-row { background: var(--ork-card-bg, #2d3748); }
}
/* Respect the OS "reduce motion" preference. */
@media (prefers-reduced-motion: reduce) {
	.qt-view, .qt-answer-label, .qt-feedback, .qt-question-content, .qt-progress-seg {
		transition: none !important;
		animation: none !important;
	}
	.qt-answer-label:hover, .qt-begin-btn:hover, .qt-nav-btn:hover, .qt-back-link:hover { transform: none !important; }
}
/* Press + keyboard-focus feedback, paired with (not replacing) the hover rules
   so touch gets an acknowledgement and desktop is unchanged. */
.qt-nav-btn:active, .qt-begin-btn:active, .qt-back-link:active, .qt-review-toggle:active,
.qt-report-submit:active, .qt-report-cancel:active, .qt-report-toggle-btn:active,
.qt-confirm-btn:active, .qt-history-item:active, .qt-exit-link:active {
	filter: brightness(0.88);
	transform: scale(0.97);
}
.qt-nav-btn:focus-visible, .qt-begin-btn:focus-visible, .qt-back-link:focus-visible,
.qt-review-toggle:focus-visible, .qt-report-submit:focus-visible, .qt-report-cancel:focus-visible,
.qt-report-toggle-btn:focus-visible, .qt-confirm-btn:focus-visible, .qt-history-item:focus-visible,
.qt-exit-link:focus-visible, .qt-answer-label:focus-visible {
	outline: 2px solid var(--ork-link);
	outline-offset: 2px;
}
/* WebKit synthesises a hover on tap and leaves it latched until the next tap. */
@media (hover: none) {
	.qt-report-toggle-btn:hover { color: var(--ork-text-muted); }
	.qt-exit-link:hover { color: var(--rp-text-muted); }
	.qt-answer-label:hover:not(.qt-ans-disabled):not(.qt-ans-correct):not(.qt-ans-wrong),
	.qt-begin-btn:hover, .qt-nav-btn:hover, .qt-back-link:hover { transform: none; }
}

/* ── Dark mode ────────────────────────────────────────── */
html[data-theme="dark"] .qt-overview,
html[data-theme="dark"] .qt-question-card,
html[data-theme="dark"] .qt-result-card {
	background: var(--ork-card-bg, #2d3748);
	border-color: var(--ork-border, #4a5568);
}
html[data-theme="dark"] .qt-overview-header { background: var(--ork-bg-tertiary, #374151); }
html[data-theme="dark"] .qt-overview-title  { color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .qt-stat-chip       { background: var(--ork-bg-tertiary, #374151); border-color: var(--ork-border, #4a5568); }
html[data-theme="dark"] .qt-stat-chip-value { color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .qt-status-pill-pass    { background: #22543d; color: #9ae6b4; }
html[data-theme="dark"] .qt-status-pill-expired { background: #744210; color: #fbd38d; }
html[data-theme="dark"] .qt-status-pill-none    { background: #4a5568; color: #cbd5e0; }
html[data-theme="dark"] .qt-status-pill-blocked { background: #742a2a; color: #feb2b2; }
html[data-theme="dark"] .qt-status-detail strong { color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .qt-instructions-box {
	background: var(--ork-alert-info-bg);
	border-color: var(--ork-input-focus);
	border-left-color: var(--ork-input-focus);
	color: var(--ork-alert-info-text);
}
html[data-theme="dark"] .qt-instructions-label { color: var(--ork-link-bright); }
html[data-theme="dark"] .qt-expect-blurb {
	background: var(--ork-bg-tertiary, #374151);
	border-color: var(--ork-border, #4a5568);
	color: var(--ork-text-secondary, #cbd5e0);
}
html[data-theme="dark"] .qt-expect-blurb-icon { color: var(--ork-link-bright); }
html[data-theme="dark"] .qt-blocked-msg {
	background: var(--ork-alert-danger-bg);
	border-color: var(--ork-alert-danger-border);
	color: var(--ork-badge-red-text);
}
html[data-theme="dark"] .qt-cta-back { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .qt-cta-back:hover { color: var(--ork-link-bright); }
html[data-theme="dark"] .qt-q-text {
	color: var(--ork-text, #e2e8f0);
	border-bottom-color: var(--ork-border, #4a5568);
}
html[data-theme="dark"] .qt-progress-text  { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .qt-progress-score { color: var(--ork-text-muted, #a0aec0); }
/* background-COLOR, not the shorthand: the shorthand resets background-image and
   would wipe the mobile non-colour stripe on .qt-progress-seg-done (it out-specifies
   and post-dates the 600px rule). */
html[data-theme="dark"] .qt-progress-seg   { background-color: var(--ork-toggle-off); }
/* Done/current need brighter fills on the dark modal — the light-mode green/blue
   and the faint current-glow both wash out against #2d3748, so you can't tell
   which question you're on. */
html[data-theme="dark"] .qt-progress-seg-done    { background-color: #48bb78; }
html[data-theme="dark"] .qt-progress-seg-current { background: #63b3ed; box-shadow: 0 0 0 2px rgba(99,179,237,0.5); }
html[data-theme="dark"] .qt-answer-label {
	background: var(--ork-bg-tertiary, #374151);
	border-color: var(--ork-border, #4a5568);
	color: var(--ork-text, #e2e8f0);
}
html[data-theme="dark"] .qt-answer-radio { border-color: var(--ork-border-strong); }
html[data-theme="dark"] .qt-answer-label:hover:not(.qt-ans-disabled):not(.qt-ans-correct):not(.qt-ans-wrong) {
	background: #4a5568;
	border-color: #63b3ed;
}
html[data-theme="dark"] .qt-answer-label:hover:not(.qt-ans-disabled):not(.qt-ans-correct):not(.qt-ans-wrong) .qt-answer-radio { border-color: #63b3ed; }
html[data-theme="dark"] .qt-answer-label.qt-ans-selected:not(.qt-ans-correct):not(.qt-ans-wrong) {
	background: #2a4365;
	border-color: #63b3ed;
}
html[data-theme="dark"] .qt-answer-label.qt-ans-selected:not(.qt-ans-correct):not(.qt-ans-wrong) .qt-answer-radio { border-color: #63b3ed; }
html[data-theme="dark"] .qt-answer-label.qt-ans-selected:not(.qt-ans-correct):not(.qt-ans-wrong) .qt-answer-radio-inner { background: #63b3ed; }
html[data-theme="dark"] .qt-answer-label.qt-ans-selected:not(.qt-ans-correct):not(.qt-ans-wrong) .qt-answer-check-tick { border-color: #63b3ed; }
html[data-theme="dark"] .qt-answer-label.qt-ans-correct {
	background: #22543d;
	border-color: #38a169;
	color: #9ae6b4;
}
html[data-theme="dark"] .qt-answer-label.qt-ans-wrong {
	background: #742a2a;
	border-color: #fc8181;
	color: #feb2b2;
}
html[data-theme="dark"] .qt-answer-label.qt-ans-wrong .qt-answer-radio { border-color: #fc8181; background: #fc8181; }
html[data-theme="dark"] .qt-fb-correct { background: #22543d; color: #9ae6b4; }
html[data-theme="dark"] .qt-fb-wrong   { background: #742a2a; color: #feb2b2; }
html[data-theme="dark"] .qt-card-footer {
	color: var(--ork-text-muted, #a0aec0);
	border-top-color: var(--ork-border, #4a5568);
}
/* Result card */
html[data-theme="dark"] .qt-result-heading { color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .qt-result-score   { color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .qt-result-breakdown,
html[data-theme="dark"] .qt-result-detail  { color: var(--ork-text-secondary, #cbd5e0); }
html[data-theme="dark"] .qt-result-expiry-badge { background: var(--ork-badge-green-bg); color: var(--ork-status-success); }
html[data-theme="dark"] .qt-back-link { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .qt-back-link:hover { color: var(--ork-link-bright); }
/* Inline error context strip from $Error branch */
html[data-theme="dark"] .rp-context[style*="fed7d7"] {
	background: var(--ork-alert-danger-bg) !important;
	border-color: var(--ork-alert-danger-border) !important;
	color: var(--ork-badge-red-text) !important;
}
html[data-theme="dark"] .rp-context[style*="fed7d7"] .rp-context-icon { color: var(--ork-status-danger) !important; }
/* Report-question form inside question view.
   Scoped to the ghost controls — the blanket `.qt-report-area button` also hit
   the red Submit button and washed its white label down to 2.78:1. */
html[data-theme="dark"] .qt-report-toggle-btn,
html[data-theme="dark"] .qt-report-cancel { color: var(--ork-text-secondary, #cbd5e0); }
html[data-theme="dark"] .qt-report-cancel { border-color: var(--ork-border, #4a5568); }
html[data-theme="dark"] .qt-report-submit { color: var(--ork-text-on-accent); }
html[data-theme="dark"] .qt-report-thanks { color: var(--ork-success-bright); }
html[data-theme="dark"] .qt-report-select,
html[data-theme="dark"] .qt-report-comment {
	background: var(--ork-input-bg, #374151);
	border-color: var(--ork-input-border, #4a5568);
	color: var(--ork-text, #e2e8f0);
}
html[data-theme="dark"] .qt-loading { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .qt-exit-link { color: var(--ork-text-muted, #a0aec0); }
html[data-theme="dark"] .qt-exit-link:hover { color: var(--ork-link-bright); }
/* #718096 is only 2.99:1 on the dark card — muted text needs the lighter token. */
html[data-theme="dark"] .qt-history-title,
html[data-theme="dark"] .qt-history-date,
html[data-theme="dark"] .qt-modal-muted { color: var(--ork-text-muted, #a0aec0); }
/* ── In-product confirm modal (replaces native confirm) ── */
.qt-confirm-overlay { display:none; position:fixed; inset:0; background:rgba(0,0,0,0.45); z-index:9500; align-items:center; justify-content:center; overscroll-behavior:contain; }
.qt-confirm-overlay.qt-open { display:flex; }
/* box-sizing + min-width:0 so the 300px floor and the 24px padding can't push the
   modal past a 320px viewport; max-width still governs the desktop width. */
.qt-confirm-modal { background:var(--ork-card-bg); border-radius:var(--ork-radius-lg); padding:22px 24px; box-sizing:border-box; min-width:0; max-width:420px; width:100%; box-shadow:var(--ork-shadow-dialog); }
.qt-confirm-title { margin:0 0 10px; font-size:var(--ork-font-size-xl); font-weight:700; color:var(--ork-text); }
/* orkui.css paints every h1..h6 as a grey "chip" (background + border + white text-shadow),
   which on a modal title reads as a pale box — a glaring white box in dark mode. Strip it.
   The dark-context selector is specific enough to beat that global heading rule. */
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
html[data-theme="dark"] .qt-confirm-modal { background: var(--ork-bg-secondary, #2d3748); }
html[data-theme="dark"] .qt-confirm-title { color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .qt-confirm-body { color: var(--ork-text-secondary, #cbd5e0); }
html[data-theme="dark"] .qt-confirm-cancel { background: var(--ork-btn-neutral-bg); color: var(--ork-text-strong); }
html[data-theme="dark"] .qt-confirm-cancel:hover { background: var(--ork-btn-neutral-hover-bg); }
</style>

<div class="rp-root">

	<!-- Header -->
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-clipboard-check rp-header-icon"></i>
				<h1 class="rp-header-title">Take <?= htmlspecialchars($TestLabel) ?></h1>
			</div>
			<div class="rp-header-scope">
				<a class="rp-scope-chip" href="<?= UIR ?>Kingdom/profile/<?= (int)$KingdomId ?>">
					<i class="fas fa-chess-rook rp-scope-chip-label"></i>
					<?= htmlspecialchars($KingdomName) ?>
				</a>
			</div>
		</div>
	</div>

	<!-- Context strip -->
	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon"></i>
		<span>Answer each question below. You need <strong><?= (int)$Config['PassPercent'] ?>%</strong> to pass. Results are recorded for <?= htmlspecialchars($KingdomName) ?>.</span>
	</div>

	<div class="rp-body">

		<div class="rp-table-area">

			<!-- Error display -->
			<div class="qt-error-msg" id="qt-error-msg"></div>

			<!-- Loading indicator -->
			<div class="qt-loading" id="qt-loading">
				<i class="fas fa-spinner fa-spin qt-loading-spinner"></i>
				Loading questions&hellip;
			</div>

			<!-- ── A. Pre-Test Status View ───────────────────── -->
			<div id="qt-status-view" class="qt-view qt-view-active">
				<div class="qt-overview">

					<!-- Overview header: icon + test name + kingdom -->
					<div class="qt-overview-header">
						<div class="qt-overview-icon">
							<i class="fas fa-<?= ($TestType === 'corpora') ? 'scroll' : 'gavel' ?>"></i>
						</div>
						<div class="qt-overview-info">
							<h2 class="qt-overview-title"><?= htmlspecialchars($TestLabel) ?></h2>
							<div class="qt-overview-scope">
								<i class="fas fa-chess-rook" style="margin-right:3px;opacity:0.5;"></i>
								<a href="<?= UIR ?>Kingdom/profile/<?= (int)$KingdomId ?>"><?= htmlspecialchars($KingdomName) ?></a>
							</div>
						</div>
					</div>

					<!-- Stat chips row -->
					<div class="qt-stat-chips">
						<div class="qt-stat-chip">
							<div class="qt-stat-chip-icon"><i class="fas fa-list-ol"></i></div>
							<div class="qt-stat-chip-text">
								<span class="qt-stat-chip-value"><?= (int)$Config['QuestionCount'] ?></span>
								Questions
							</div>
						</div>
						<div class="qt-stat-chip">
							<div class="qt-stat-chip-icon"><i class="fas fa-bullseye"></i></div>
							<div class="qt-stat-chip-text">
								<span class="qt-stat-chip-value"><?= (int)$Config['PassPercent'] ?>%</span>
								Required to Pass
							</div>
						</div>
						<?php if (!empty($Config['ValidDays'])): ?>
						<div class="qt-stat-chip">
							<div class="qt-stat-chip-icon"><i class="fas fa-calendar-check"></i></div>
							<div class="qt-stat-chip-text">
								<span class="qt-stat-chip-value"><?= (int)$Config['ValidDays'] ?> days</span>
								Validity
							</div>
						</div>
						<?php elseif (!empty($Config['ValidUntil'])): ?>
						<div class="qt-stat-chip">
							<div class="qt-stat-chip-icon"><i class="fas fa-calendar-check"></i></div>
							<div class="qt-stat-chip-text">
								<span class="qt-stat-chip-value"><?= htmlspecialchars($Config['ValidUntil']) ?></span>
								Valid Until
							</div>
						</div>
						<?php endif; ?>
						<?php if (!empty($Config['MaxRetakes'])): ?>
						<div class="qt-stat-chip">
							<div class="qt-stat-chip-icon"><i class="fas fa-redo"></i></div>
							<div class="qt-stat-chip-text">
								<span class="qt-stat-chip-value"><?= (int)$Config['MaxRetakes'] ?></span>
								Max Retakes
							</div>
						</div>
						<?php endif; ?>
					</div>

					<!-- Status badge section -->
					<div class="qt-status-section">
						<?php if (!empty($PlayerResult)): ?>
							<?php if ($PlayerResult['Expired']): ?>
								<span class="qt-status-pill qt-status-pill-expired">
									<i class="fas fa-exclamation-triangle"></i> Expired
								</span>
								<div class="qt-status-detail">
									Your qualification expired on <strong><?= date('M j, Y', strtotime($PlayerResult['ExpiresAt'])) ?></strong>.
									<?php if ($PlayerResult['ScorePercent']): ?>
										Last score: <strong><?= (int)$PlayerResult['ScorePercent'] ?>%</strong>.
									<?php endif; ?>
									<?php if ($RetakeCount > 0): ?>
										You have retaken this test <strong><?= (int)$RetakeCount ?></strong> time<?= $RetakeCount !== 1 ? 's' : '' ?>.
									<?php endif; ?>
								</div>
							<?php else: ?>
								<span class="qt-status-pill qt-status-pill-pass">
									<i class="fas fa-check-circle"></i> Passed
								</span>
								<div class="qt-status-detail">
									Score: <strong><?= (int)$PlayerResult['ScorePercent'] ?>%</strong>
									&mdash; Valid until <strong><?= date('M j, Y', strtotime($PlayerResult['ExpiresAt'])) ?></strong>.
									<?php if ($RetakeCount > 0): ?>
										Retakes: <strong><?= (int)$RetakeCount ?></strong>.
									<?php endif; ?>
								</div>
							<?php endif; ?>
						<?php else: ?>
							<span class="qt-status-pill qt-status-pill-none">
								<i class="fas fa-minus-circle"></i> Not Yet Taken
							</span>
							<div class="qt-status-detail">You have not yet taken this test.</div>
						<?php endif; ?>
					</div>

					<?php if (!empty($Config['Instructions'])): ?>
					<!-- Instructions callout -->
					<div class="qt-instructions-section">
						<div class="qt-instructions-label"><i class="fas fa-info-circle"></i> Instructions</div>
						<div class="qt-instructions-box"><?= nl2br(htmlspecialchars($Config['Instructions'])) ?></div>
					</div>
					<?php endif; ?>

					<!-- What to expect blurb -->
					<div class="qt-expect-section">
						<div class="qt-expect-blurb">
							<i class="fas fa-lightbulb qt-expect-blurb-icon"></i>
							<span>
								<strong>What to expect:</strong>
								You'll answer <?= (int)$Config['QuestionCount'] ?> questions one at a time.
								Each answer is shown immediately after you select it.
								You need <strong><?= (int)$Config['PassPercent'] ?>%</strong> to pass.
							</span>
						</div>
					</div>

					<!-- CTA: Begin / Retake -->
					<div class="qt-cta-section">
						<?php if ($RetakeBlocked): ?>
						<div class="qt-blocked-msg">
							<i class="fas fa-ban" style="flex-shrink:0;margin-top:2px;"></i>
							<span>You have reached the maximum number of retakes for this test and cannot take it again.</span>
						</div>
						<?php else: ?>
						<button class="qt-begin-btn" id="qt-begin-btn">
							<i class="fas fa-play-circle"></i>
							<?= !empty($PlayerResult) ? 'Retake Test' : 'Begin Test' ?>
						</button>
						<?php endif; ?>
						<div>
							<a class="qt-cta-back" href="<?= UIR ?>Kingdom/profile/<?= (int)$KingdomId ?>">
								<i class="fas fa-arrow-left"></i> Back to Kingdom
							</a>
						</div>
					</div>

				</div><!-- /.qt-overview -->

				<?php if (!empty($PlayerAttempts)): ?>
				<!-- Durable history: every past attempt (pass or fail), reviewable. -->
				<div class="qt-history-section">
					<div class="qt-history-title"><i class="fas fa-history"></i> Your Test History</div>
					<?php foreach ($PlayerAttempts as $att): ?>
						<?php $att_passed = !empty($att['Passed']); ?>
						<button type="button"
							class="qt-history-item <?= $att_passed ? 'qt-history-pass' : 'qt-history-fail' ?>"
							data-attempt-id="<?= (int)$att['QualAttemptId'] ?>"
							aria-expanded="false">
							<span class="qt-history-outcome">
								<i class="fas <?= $att_passed ? 'fa-check-circle' : 'fa-times-circle' ?>"></i>
							</span>
							<span class="qt-history-meta">
								<span class="qt-history-score"><?= $att_passed ? 'Passed' : 'Did not pass' ?> &middot; <?= (int)$att['ScorePercent'] ?>%</span>
								<span class="qt-history-date"><?= date('M j, Y \a\t g:i A', strtotime($att['TakenAt'])) ?><?= !empty($att['RulesVersion']) ? ' &middot; ' . htmlspecialchars($att['RulesVersion']) : '' ?></span>
							</span>
							<span class="qt-history-chevron"><i class="fas fa-chevron-down"></i></span>
						</button>
						<div class="qt-history-detail" id="qt-history-detail-<?= (int)$att['QualAttemptId'] ?>" style="display:none;"></div>
					<?php endforeach; ?>
				</div>
				<?php endif; ?>
			</div><!-- /#qt-status-view -->

			<!-- ── B. Question View (shown during quiz) ────────────── -->
			<div id="qt-question-view" class="qt-view">
				<div class="qt-question-card">
					<div class="qt-question-content" id="qt-question-content">
						<div class="qt-progress-header">
							<div class="qt-progress-live" role="status" aria-live="polite" aria-atomic="true">
								<div class="qt-progress-text" id="qt-progress-text">Question 1 of 10</div>
								<div class="qt-progress-score" id="qt-progress-score"></div>
							</div>
							<button type="button" class="qt-exit-link" id="qt-exit-btn">Exit test</button>
						</div>
						<div class="qt-progress-segments" id="qt-progress-segments" role="img" aria-label=""></div>
						<div class="qt-q-text" id="qt-q-text" tabindex="-1"></div>
						<!-- Hint shown for multi-correct questions; hidden for single. -->
						<div class="qt-multi-hint" id="qt-multi-hint" style="display:none;font-size:var(--ork-font-size-base);color:var(--ork-text-secondary);margin:6px 0 10px;">
							<i class="fas fa-check-square" style="margin-right:5px;color:var(--ork-link);"></i>Select all that apply, then submit.
						</div>
						<ul class="qt-answers" id="qt-answers"></ul>
						<!-- Per-question submit for multi-correct questions.
						     Single questions submit on click and don't show this. -->
						<div id="qt-multi-submit-row" style="display:none;margin:0 0 14px;">
							<button class="qt-nav-btn" id="qt-multi-submit-btn" disabled><i class="fas fa-check"></i> Submit Answer</button>
						</div>
						<div class="qt-feedback" id="qt-feedback" role="status" aria-live="polite" aria-atomic="true"></div>
						<div class="qt-report-area" id="qt-report-area" style="display:none;">
							<button class="qt-report-toggle-btn" id="qt-report-btn">
								<i class="fas fa-flag" style="color:var(--ork-red-danger);"></i> Report Question
							</button>
							<div class="qt-report-form" id="qt-report-form" style="display:none;">
								<select class="qt-report-select" id="qt-report-reason">
									<option value="">— Select a reason —</option>
									<option value="wording">Question is worded poorly</option>
									<option value="correct">My answer was correct</option>
									<option value="outdated">This has not been updated for recent changes</option>
									<option value="other">Other</option>
								</select>
								<textarea class="qt-report-comment" id="qt-report-comment" rows="2" maxlength="500" placeholder="What's wrong with this question?" aria-label="Describe the problem with this question" hidden></textarea>
								<button class="qt-report-submit" id="qt-report-submit">Submit</button>
								<button class="qt-report-cancel" id="qt-report-cancel">Cancel</button>
							</div>
							<!-- Outside the form: a successful submit hides the form. -->
							<span class="qt-report-thanks" id="qt-report-thanks"><i class="fas fa-check-circle"></i> Thanks for your report.</span>
						</div>
						<div class="qt-nav-row">
							<button class="qt-nav-btn" id="qt-next-btn" style="display:none;">Next <i class="fas fa-chevron-right"></i></button>
							<button class="qt-nav-btn" id="qt-submit-btn" style="display:none;"><i class="fas fa-check"></i> Submit Test</button>
						</div>
						<?php if (!empty($Config['RulesVersion'])): ?>
						<div class="qt-card-footer">
							<?php if ($TestType === 'reeve'): ?>
							Based on Amtgard Rules of Play Version <?= htmlspecialchars($Config['RulesVersion']) ?>
							<?php else: ?>
							Based on <?= htmlspecialchars($Config['RulesVersion']) ?>
							<?php endif; ?>
						</div>
						<?php endif; ?>
					</div>
				</div>
			</div><!-- /#qt-question-view -->

			<!-- ── C. Result View (shown after submission) ─────────── -->
			<div id="qt-result-view" class="qt-view">
				<div class="qt-result-card">
					<div class="qt-result-icon" id="qt-result-icon"></div>
					<h2 class="qt-result-heading" id="qt-result-heading" tabindex="-1"></h2>
					<div class="qt-result-score" id="qt-result-score"></div>
					<div class="qt-result-breakdown" id="qt-result-breakdown"></div>
					<div class="qt-result-detail" id="qt-result-detail"></div>
					<div id="qt-result-expiry-wrap" style="display:none;">
						<div class="qt-result-expiry-badge" id="qt-result-expiry">
							<i class="fas fa-calendar-check"></i>
							<span id="qt-result-expiry-text"></span>
						</div>
					</div>
					<div class="qt-result-actions">
						<a class="qt-back-link" href="<?= UIR ?>Kingdom/profile/<?= (int)$KingdomId ?>">
							<i class="fas fa-chess-rook"></i> Back to Kingdom
						</a>
						<button class="qt-begin-btn" id="qt-retake-btn" style="display:none;">
							<i class="fas fa-redo"></i> Retake Test
						</button>
					</div>
					<button class="qt-review-toggle" id="qt-review-toggle" style="display:none;">
						<i class="fas fa-tasks"></i> <span id="qt-review-toggle-text">Review Your Answers</span>
					</button>
					<div class="qt-review-wrap" id="qt-review-wrap" style="display:none;"></div>
				</div>
			</div><!-- /#qt-result-view -->

		</div><!-- /.rp-table-area -->

	</div><!-- /.rp-body -->

</div><!-- /.rp-root -->

<!-- In-product confirm modal -->
<div class="qt-confirm-overlay" id="qt-confirm-overlay" role="dialog" aria-modal="true" aria-labelledby="qt-confirm-title" aria-describedby="qt-confirm-body">
	<div class="qt-confirm-modal">
		<h4 class="qt-confirm-title" id="qt-confirm-title"></h4>
		<div class="qt-confirm-body" id="qt-confirm-body"></div>
		<div class="qt-confirm-footer">
			<button type="button" class="qt-confirm-btn qt-confirm-cancel" id="qt-confirm-cancel">Cancel</button>
			<button type="button" class="qt-confirm-btn qt-confirm-ok" id="qt-confirm-ok">Confirm</button>
		</div>
	</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/canvas-confetti@1.9.3/dist/confetti.browser.min.js"></script>
<script>
(function() {
	var BASE_URL    = '<?= UIR ?>';
	// True when the OS asks for reduced motion — gates confetti, the score
	// count-up and smooth scrolling.
	function qtReducedMotion() {
		return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
	}
	// In-product replacement for native confirm() — qtConfirm({title, body, confirmLabel, onConfirm})
	var qtConfirm = (function() {
		var overlay  = document.getElementById('qt-confirm-overlay');
		var titleEl  = document.getElementById('qt-confirm-title');
		var bodyEl   = document.getElementById('qt-confirm-body');
		var cancelEl = document.getElementById('qt-confirm-cancel');
		var okEl     = document.getElementById('qt-confirm-ok');
		var pending  = null;
		var lastFocus = null;
		function close() {
			overlay.classList.remove('qt-open');
			pending = null;
			document.body.style.overflow = '';
			if (lastFocus && typeof lastFocus.focus === 'function') lastFocus.focus();
			lastFocus = null;
		}
		okEl.addEventListener('click', function() { var cb = pending; close(); if (cb) cb(); });
		cancelEl.addEventListener('click', close);
		overlay.addEventListener('click', function(e) { if (e.target === overlay) close(); });
		// Escape closes; Tab is trapped between the two footer buttons.
		overlay.addEventListener('keydown', function(e) {
			if (!overlay.classList.contains('qt-open')) return;
			if (e.key === 'Escape') { e.preventDefault(); close(); return; }
			if (e.key !== 'Tab') return;
			e.preventDefault();
			var focusable = [cancelEl, okEl];
			var pos  = focusable.indexOf(document.activeElement);
			var step = e.shiftKey ? -1 : 1;
			var next = focusable[(Math.max(pos, 0) + step + focusable.length) % focusable.length];
			if (next) next.focus();
		});
		return function(opts) {
			opts = opts || {};
			titleEl.textContent = opts.title || 'Please Confirm';
			bodyEl.textContent  = opts.body || '';
			okEl.textContent    = opts.confirmLabel || 'Confirm';
			pending = typeof opts.onConfirm === 'function' ? opts.onConfirm : null;
			lastFocus = document.activeElement;
			overlay.classList.add('qt-open');
			// Stop the page behind the scrim from scrolling with the modal open.
			document.body.style.overflow = 'hidden';
			// Land on the least-destructive action.
			cancelEl.focus();
		};
	})();
	var KINGDOM_ID  = <?= (int)$KingdomId ?>;
	var TEST_TYPE   = '<?= htmlspecialchars($TestType, ENT_QUOTES) ?>';
	var TEST_LABEL  = '<?= htmlspecialchars($TestLabel, ENT_QUOTES) ?>';
	var RETAKE_BLOCKED = <?= !empty($RetakeBlocked) ? 'true' : 'false' ?>;

	// View elements
	var statusView   = document.getElementById('qt-status-view');
	var questionView = document.getElementById('qt-question-view');
	var resultView   = document.getElementById('qt-result-view');
	var loadingEl    = document.getElementById('qt-loading');
	var errorMsgEl   = document.getElementById('qt-error-msg');

	// Question view elements
	var progressText    = document.getElementById('qt-progress-text');
	var progressScore   = document.getElementById('qt-progress-score');
	var progressSegs    = document.getElementById('qt-progress-segments');
	var questionContent = document.getElementById('qt-question-content');
	var qTextEl         = document.getElementById('qt-q-text');
	var answersEl       = document.getElementById('qt-answers');
	var multiHintEl     = document.getElementById('qt-multi-hint');
	var multiSubmitRow  = document.getElementById('qt-multi-submit-row');
	var multiSubmitBtn  = document.getElementById('qt-multi-submit-btn');
	// Set of currently-checked answer ids for the multi-select question in view.
	// Rebuilt at the start of each renderQuestion().
	var multiSelected   = null;
	// Pending answer id for a SINGLE-select question — chosen on click but not
	// submitted until "Submit Answer", so a fat-fingered pick can be changed.
	var singleSelected  = null;
	var feedbackEl      = document.getElementById('qt-feedback');
	var reportArea      = document.getElementById('qt-report-area');
	var reportBtn       = document.getElementById('qt-report-btn');
	var reportForm      = document.getElementById('qt-report-form');
	var reportReason    = document.getElementById('qt-report-reason');
	var reportCorrectOpt = reportReason ? reportReason.querySelector('option[value="correct"]') : null;
	var reportComment   = document.getElementById('qt-report-comment');
	var reportSubmit    = document.getElementById('qt-report-submit');
	var reportCancel    = document.getElementById('qt-report-cancel');
	var reportThanks    = document.getElementById('qt-report-thanks');
	var nextBtn         = document.getElementById('qt-next-btn');
	var submitBtn       = document.getElementById('qt-submit-btn');
	var beginBtn        = document.getElementById('qt-begin-btn');

	// Result view elements
	var resultIcon      = document.getElementById('qt-result-icon');
	var resultHeading   = document.getElementById('qt-result-heading');
	var resultScore     = document.getElementById('qt-result-score');
	var resultBreakdown = document.getElementById('qt-result-breakdown');
	var resultDetail    = document.getElementById('qt-result-detail');
	var resultExpiryWrap = document.getElementById('qt-result-expiry-wrap');
	var resultExpiryText = document.getElementById('qt-result-expiry-text');
	var retakeBtn       = document.getElementById('qt-retake-btn');

	// Quiz state
	var questions    = [];
	var answers      = {};
	var correctCount = 0;
	var currentIdx   = 0;
	var passPercent  = <?= (int)$Config['PassPercent'] ?>;
	var maxRetakes   = <?= (int)$Config['MaxRetakes'] ?>;
	var retakesTaken = <?= (int)$RetakeCount ?>;
	// True between "Begin Test" and the result view — gates the unload warning.
	var attemptInProgress = false;

	function showError(msg) {
		errorMsgEl.textContent = msg;
		errorMsgEl.style.display = msg ? 'block' : 'none';
	}

	function showLoading(show) {
		if (show) {
			loadingEl.style.display = 'block';
			requestAnimationFrame(function() {
				loadingEl.classList.add('qt-loading-show');
			});
		} else {
			loadingEl.classList.remove('qt-loading-show');
			setTimeout(function() { loadingEl.style.display = 'none'; }, 200);
		}
	}

	// View transition system: fade out current, then fade in target
	function showView(viewName) {
		var views = [statusView, questionView, resultView];
		var target = null;
		if (viewName === 'status')   target = statusView;
		if (viewName === 'question') target = questionView;
		if (viewName === 'result')   target = resultView;

		// Hide all non-target views
		views.forEach(function(v) {
			if (v !== target) {
				v.classList.remove('qt-view-active');
				v.classList.remove('qt-view-entering');
				// After transition, set display:none
				setTimeout(function() {
					if (!v.classList.contains('qt-view-active') && !v.classList.contains('qt-view-entering')) {
						v.style.display = 'none';


					}
				}, 260);
			}
		});

		// Show target with enter animation
		if (target) {
			target.style.display = 'block';
			target.classList.add('qt-view-entering');
			target.classList.remove('qt-view-active');
			// Force reflow, then activate
			void target.offsetHeight;
			requestAnimationFrame(function() {
				target.classList.remove('qt-view-entering');
				target.classList.add('qt-view-active');
			});
		}

		// Without this the new view renders wherever the previous one left the
		// scroll position — the question stem landed 238px above the fold after
		// Next, and the pass/fail heading was entirely off-screen after Submit.
		// This theme puts overflow:auto on html AND body, so reset both.
		var scroller = document.scrollingElement || document.documentElement;
		if (scroller) scroller.scrollTop = 0;
		document.body.scrollTop = 0;

		// Move focus to the top of the new view so assistive tech follows along
		// (preventScroll keeps the reset above intact).
		var focusTarget = null;
		if (viewName === 'question') focusTarget = qTextEl;
		if (viewName === 'result')   focusTarget = resultHeading;
		if (focusTarget && typeof focusTarget.focus === 'function') {
			try { focusTarget.focus({ preventScroll: true }); } catch (err) { focusTarget.focus(); }
		}
	}

	// Begin button
	if (beginBtn) {
		beginBtn.addEventListener('click', function() {
			if (RETAKE_BLOCKED) return;
			startQuiz();
		});
	}

	function startQuiz() {
		if (beginBtn) beginBtn.disabled = true;
		questions    = [];
		answers      = {};
		correctCount = 0;
		currentIdx   = 0;

		showView(null);
		showLoading(true);
		showError('');

		var fd = new FormData();
		fd.append('KingdomId', KINGDOM_ID);
		fd.append('TestType',  TEST_TYPE);
		fetch(BASE_URL + 'QualTestAjax/gettest', { method: 'POST', body: fd })
			.then(function(r) { return r.json(); })
			.then(function(j) {
				showLoading(false);
				if (j.status !== 0) {
					showView('status');
					showError(j.error || 'Unable to load test questions.');
					if (beginBtn) beginBtn.disabled = false;
					return;
				}
				questions   = j.questions;
				passPercent = j.pass_percent;
				attemptInProgress = true;
				buildProgressSegments();
				renderQuestion(0);
			})
			.catch(function() {
				showLoading(false);
				showView('status');
				showError('Network error. Please try again.');
				if (beginBtn) beginBtn.disabled = false;
			});
	}

	function buildProgressSegments() {
		progressSegs.innerHTML = '';
		for (var i = 0; i < questions.length; i++) {
			var seg = document.createElement('div');
			seg.className = 'qt-progress-seg';
			seg.dataset.idx = i;
			progressSegs.appendChild(seg);
		}
	}

	function updateProgressSegments() {
		var segs = progressSegs.querySelectorAll('.qt-progress-seg');
		var answered = 0;
		for (var i = 0; i < segs.length; i++) {
			segs[i].className = 'qt-progress-seg';
			if (answers.hasOwnProperty(questions[i].QualQuestionId)) {
				segs[i].classList.add('qt-progress-seg-done');
				answered++;
			}
			if (i === currentIdx) {
				// Current overrides done styling while answering
				if (!answers.hasOwnProperty(questions[i].QualQuestionId)) {
					segs[i].classList.add('qt-progress-seg-current');
				}
			}
		}
		// The strip is otherwise pure colour — give it a text equivalent.
		progressSegs.setAttribute('aria-label', answered + ' of ' + segs.length + ' answered');
	}

	function renderQuestion(idx) {
		var q     = questions[idx];
		var total = questions.length;
		currentIdx = idx;

		// Fade out content, then update and fade in
		questionContent.classList.add('qt-question-content-fading');

		setTimeout(function() {
			progressText.textContent = 'Question ' + (idx + 1) + ' of ' + total;
			progressScore.textContent = correctCount + ' correct so far';
			updateProgressSegments();
			qTextEl.textContent = q.QuestionText;

			feedbackEl.classList.remove('qt-feedback-show', 'qt-fb-correct', 'qt-fb-wrong');
			feedbackEl.className = 'qt-feedback';
			nextBtn.style.display    = 'none';
			submitBtn.style.display  = 'none';
			reportArea.style.display = 'none';
			reportForm.style.display = 'none';
			// A report submitted on the previous question leaves the button hidden.
			reportBtn.style.display  = 'inline-flex';
			reportThanks.style.display = 'none';
			reportReason.value = '';
			reportComment.value = '';
			syncReportComment();
			if (reportCorrectOpt) reportCorrectOpt.hidden = false;

			var isMulti = (q.AnswerMode === 'multi');
			multiHintEl.style.display    = isMulti ? '' : 'none';
			// Both single and multi now confirm with the Submit button, so a
			// mis-click can be corrected before it counts.
			multiSubmitRow.style.display = '';
			multiSubmitBtn.disabled      = true;
			multiSelected  = isMulti ? Object.create(null) : null;
			singleSelected = null;

			answersEl.innerHTML = '';
			// A bare `radio` outside a radiogroup is invalid ARIA — the options
			// announce with no group name and no set position.
			answersEl.setAttribute('role', isMulti ? 'group' : 'radiogroup');
			answersEl.setAttribute('aria-labelledby', 'qt-q-text');
			q.Answers.forEach(function(a, ansIdx) {
				var li    = document.createElement('li');
				li.className = 'qt-answer-item';
				var label = document.createElement('label');
				label.className = 'qt-answer-label';
				label.dataset.answerId = a.QualAnswerId;
				// Roving tabindex in single mode: the group is one tab stop, not
				// one per option. Multi keeps every checkbox tabbable.
				label.setAttribute('tabindex', (isMulti || ansIdx === 0) ? '0' : '-1');
				label.setAttribute('role', isMulti ? 'checkbox' : 'radio');
				label.setAttribute('aria-checked', 'false');
				label.setAttribute('aria-setsize', q.Answers.length);
				label.setAttribute('aria-posinset', ansIdx + 1);

				// Selection indicator — a round radio for one-of-N, a square
				// checkbox (with a tick) for "select all that apply", so the shape
				// matches the ARIA role the option already announces.
				var radio = document.createElement('span');
				radio.className = 'qt-answer-radio' + (isMulti ? ' qt-answer-check' : '');
				var inner = document.createElement('span');
				inner.className = isMulti ? 'qt-answer-check-tick' : 'qt-answer-radio-inner';
				radio.appendChild(inner);
				label.appendChild(radio);

				// Answer text
				var text = document.createElement('span');
				text.textContent = a.AnswerText;
				label.appendChild(text);

				if (isMulti) {
					var toggle = function() {
						if (isChecking) return;
						var already = !!multiSelected[a.QualAnswerId];
						if (already) {
							delete multiSelected[a.QualAnswerId];
							label.classList.remove('qt-ans-selected');
							label.setAttribute('aria-checked', 'false');
						} else {
							multiSelected[a.QualAnswerId] = true;
							label.classList.add('qt-ans-selected');
							label.setAttribute('aria-checked', 'true');
						}
						multiSubmitBtn.disabled = (Object.keys(multiSelected).length === 0);
					};
					label.addEventListener('click', toggle);
					label.addEventListener('keydown', function(e) {
						if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); }
					});
				} else {
					var selectSingle = function() {
						if (isChecking) return;
						// Radio behaviour: clear any prior pick, then select this one.
						answersEl.querySelectorAll('.qt-answer-label').forEach(function(l) {
							l.classList.remove('qt-ans-selected');
							l.setAttribute('aria-checked', 'false');
							l.setAttribute('tabindex', '-1');
						});
						label.classList.add('qt-ans-selected');
						label.setAttribute('aria-checked', 'true');
						label.setAttribute('tabindex', '0');
						singleSelected = a.QualAnswerId;
						multiSubmitBtn.disabled = false;
					};
					label.addEventListener('click', selectSingle);
					label.addEventListener('keydown', function(e) {
						if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); selectSingle(); return; }
						if (isChecking) return;
						// Arrow keys move + select within the radiogroup, per the
						// ARIA radio pattern.
						var step = 0;
						if (e.key === 'ArrowDown' || e.key === 'ArrowRight') step = 1;
						if (e.key === 'ArrowUp'   || e.key === 'ArrowLeft')  step = -1;
						if (!step) return;
						e.preventDefault();
						var all = answersEl.querySelectorAll('.qt-answer-label');
						var pos = Array.prototype.indexOf.call(all, label);
						if (pos === -1 || !all.length) return;
						var next = all[(pos + step + all.length) % all.length];
						if (!next) return;
						next.click();
						next.focus();
					});
				}
				li.appendChild(label);
				answersEl.appendChild(li);
			});

			// Fade content back in
			questionContent.classList.remove('qt-question-content-fading');

			showView('question');
		}, idx === 0 ? 0 : 200); // No delay on first question
	}

	var isChecking = false;
	// Scored options differ only by hue, which a deuteranope can't read and a
	// screen reader never sees — stamp a glyph plus off-screen text on each.
	function markScored(label, kind) {
		if (!label || label.querySelector('.qt-ans-marker')) return;
		var icon = (kind === 'wrong') ? 'fa-times' : 'fa-check';
		var text = (kind === 'wrong') ? 'Your answer — incorrect'
			: (kind === 'missed') ? 'Correct answer — not selected'
			: 'Correct answer';
		label.insertAdjacentHTML('beforeend',
			'<span class="qt-ans-marker"><i class="fas ' + icon + '" aria-hidden="true"></i>'
			+ '<span class="qt-sr-only">' + text + '</span></span>');
	}
	// `selected` is a number for single-select and an array of numbers for
	// multi-select. Both cases funnel through here so the feedback + scoring
	// pathway is identical.
	function checkAnswer(q, selected) {
		if (isChecking) return;
		var isMulti = Array.isArray(selected);
		if (isMulti && selected.length === 0) return;
		isChecking = true;

		var allLabels = answersEl.querySelectorAll('.qt-answer-label');
		// Freeze the current visual state — highlight what was picked; for
		// single, we clear other selections; for multi, keep what's checked.
		if (isMulti) {
			// Ensure the aria-checked reflects the current multiSelected set.
			allLabels.forEach(function(l) {
				var picked = selected.indexOf(parseInt(l.dataset.answerId, 10)) !== -1;
				l.classList.toggle('qt-ans-selected', picked);
				l.setAttribute('aria-checked', picked ? 'true' : 'false');
			});
			multiSubmitBtn.disabled = true;
		} else {
			allLabels.forEach(function(l) {
				l.classList.remove('qt-ans-selected');
				l.setAttribute('aria-checked', 'false');
			});
			var selLabel0 = answersEl.querySelector('[data-answer-id="' + selected + '"]');
			if (selLabel0) {
				selLabel0.classList.add('qt-ans-selected');
				selLabel0.setAttribute('aria-checked', 'true');
			}
		}

		// Disable further clicks while we score.
		allLabels.forEach(function(l) { l.classList.add('qt-ans-disabled'); });

		var fd = new FormData();
		fd.append('KingdomId',  KINGDOM_ID);
		fd.append('TestType',   TEST_TYPE);
		fd.append('QuestionId', q.QualQuestionId);
		if (isMulti) {
			selected.forEach(function(id) { fd.append('AnswerIds[]', id); });
		} else {
			fd.append('AnswerId', selected);
			fd.append('AnswerIds[]', selected); // dual-post for forward compat
		}
		fetch(BASE_URL + 'QualTestAjax/checkanswer', { method: 'POST', body: fd })
			.then(function(r) { return r.json(); })
			.then(function(j) {
				if (j.status !== 0) {
					allLabels.forEach(function(l) {
						l.classList.remove('qt-ans-disabled');
						l.classList.remove('qt-ans-selected');
					});
					showError(j.error || 'Error checking answer.');
					isChecking = false;
					return;
				}

				answers[q.QualQuestionId] = selected;

				// Highlight the RIGHT set (server may return the full set for
				// multi via correct_answer_ids). For single the legacy
				// correct_answer_id field still populates a one-element array.
				var correctIds = Array.isArray(j.correct_answer_ids)
					? j.correct_answer_ids.map(function(x) { return parseInt(x, 10); })
					: (j.correct_answer_id ? [parseInt(j.correct_answer_id, 10)] : []);

				if (j.is_correct) {
					correctCount++;
					var pickedIds = isMulti ? selected : [selected];
					pickedIds.forEach(function(id) {
						var l = answersEl.querySelector('[data-answer-id="' + id + '"]');
						if (l) { l.classList.remove('qt-ans-selected'); l.classList.add('qt-ans-correct'); markScored(l, 'correct'); }
					});
					feedbackEl.className = 'qt-feedback qt-fb-correct';
					feedbackEl.innerHTML = '<i class="fas fa-check-circle" style="margin-right:6px;"></i> Correct!';
				} else {
					var pickedIdsW = isMulti ? selected : [selected];
					pickedIdsW.forEach(function(id) {
						var l = answersEl.querySelector('[data-answer-id="' + id + '"]');
						if (!l) return;
						l.classList.remove('qt-ans-selected');
						// Wrong pick unless it's also in the correct set — in which
						// case it was partially right; still show as correct so
						// the player sees which of their picks was right.
						if (correctIds.indexOf(id) !== -1) { l.classList.add('qt-ans-correct'); markScored(l, 'correct'); }
						else                               { l.classList.add('qt-ans-wrong');   markScored(l, 'wrong'); }
					});
					// Also mark any correct answers the player MISSED.
					correctIds.forEach(function(id) {
						if (pickedIdsW.indexOf(id) !== -1) return;
						var l = answersEl.querySelector('[data-answer-id="' + id + '"]');
						if (l) { l.classList.remove('qt-ans-disabled'); l.classList.add('qt-ans-correct'); markScored(l, 'missed'); }
					});
					feedbackEl.className = 'qt-feedback qt-fb-wrong';
					feedbackEl.innerHTML = '<i class="fas fa-times-circle" style="margin-right:6px;"></i> Sorry, that\'s not correct.';
				}

				// Any question can be reported — a right answer doesn't mean the
				// question is sound (it may be poorly worded or outdated). The
				// "My answer was correct" reason only applies to a miss, so hide
				// it when they got it right.
				reportArea.style.display = 'block';
				reportBtn.dataset.questionId = q.QualQuestionId;
				if (reportCorrectOpt) reportCorrectOpt.hidden = !!j.is_correct;

				isChecking = false;

				// Slide-down feedback. In landscape the banner and the Next
				// button land ~245px below the fold, so bring them into view.
				requestAnimationFrame(function() {
					feedbackEl.classList.add('qt-feedback-show');
					if (feedbackEl.scrollIntoView) {
						feedbackEl.scrollIntoView({
							block: 'nearest',
							behavior: qtReducedMotion() ? 'auto' : 'smooth'
						});
					}
				});

				// Update progress
				progressScore.textContent = correctCount + ' correct so far';
				updateProgressSegments();

				// Hide the multi UI once the answer's locked in — the row
				// showed the "Submit Answer" affordance during selection;
				// after submission, Next / Submit Test takes over below.
				multiSubmitRow.style.display = 'none';
				multiHintEl.style.display    = 'none';

				if (currentIdx < questions.length - 1) {
					nextBtn.style.display = 'inline-flex';
				} else {
					submitBtn.style.display = 'inline-flex';
				}
			})
			.catch(function() {
				allLabels.forEach(function(l) {
					l.classList.remove('qt-ans-disabled');
					l.classList.remove('qt-ans-selected');
				});
				showError('Network error. Please try again.');
				isChecking = false;
			});
	}

	// Report question handlers
	// The text box follows the select's value rather than its change event: a
	// browser that restores "Other" on reload or back fires no change, so the
	// form re-checks whenever it opens too.
	function syncReportComment() {
		reportComment.hidden = reportReason.value !== 'other';
	}
	reportReason.addEventListener('change', syncReportComment);
	reportReason.addEventListener('input', syncReportComment);
	reportBtn.addEventListener('click', function() {
		reportForm.style.display = 'flex';
		reportBtn.style.display  = 'none';
		syncReportComment();
	});
	reportCancel.addEventListener('click', function() {
		reportForm.style.display = 'none';
		reportBtn.style.display  = 'inline-flex';
	});
	reportSubmit.addEventListener('click', function() {
		var reason = reportReason.value;
		if (!reason) { showError('Please select a reason.'); return; }
		var comment = reason === 'other' ? reportComment.value.trim() : '';
		if (reason === 'other' && !comment) {
			syncReportComment();
			showError('Please describe the problem with this question.');
			reportComment.focus();
			return;
		}
		var fd = new FormData();
		fd.append('QuestionId', reportBtn.dataset.questionId);
		fd.append('Reason', reason);
		fd.append('Comment', comment);
		fetch(BASE_URL + 'QualTestAjax/reportquestion', { method: 'POST', body: fd })
			.then(function(r) { return r.json(); })
			.then(function(j) {
				if (j && j.status !== 0) {
					reportForm.style.display = 'none';
					reportBtn.style.display  = 'inline-flex';
					showError(j.error || 'Failed to submit report.');
					return;
				}
				reportForm.style.display   = 'none';
				reportThanks.style.display = 'inline';
				showError('');
			})
			.catch(function() {
				reportForm.style.display = 'none';
				reportBtn.style.display  = 'inline-flex';
				showError('Failed to submit report. Please try again.');
			});
	});

	// Next button
	// Multi-select submit: flushes the currently-checked answer set through
	// the same checkAnswer() the single flow uses.
	multiSubmitBtn.addEventListener('click', function() {
		if (multiSubmitBtn.disabled) return;
		var q = questions[currentIdx];
		if (q.AnswerMode === 'multi') {
			var picks = Object.keys(multiSelected || {}).map(function(k) { return parseInt(k, 10); });
			if (!picks.length) return;
			checkAnswer(q, picks);
		} else {
			if (singleSelected == null) return;
			checkAnswer(q, singleSelected);
		}
	});

	nextBtn.addEventListener('click', function() {
		if (currentIdx < questions.length - 1) renderQuestion(currentIdx + 1);
	});

	// Submit test
	submitBtn.addEventListener('click', function() {
		qtConfirm({
			title: 'Submit Test',
			body: 'Submit your test? This cannot be undone.',
			confirmLabel: 'Submit',
			onConfirm: function() {
				showView(null);
				showLoading(true);
				showError('');
				var fd = new FormData();
				fd.append('KingdomId', KINGDOM_ID);
				fd.append('TestType',  TEST_TYPE);
				fd.append('Answers',   JSON.stringify(answers));
				fetch(BASE_URL + 'QualTestAjax/submittest', { method: 'POST', body: fd })
					.then(function(r) { return r.json(); })
					.then(function(j) {
						showLoading(false);
						if (j.status !== 0) {
							showView('question');
							showError(j.error || 'Error submitting test.');
							return;
						}
						showResult(j);
					})
					.catch(function() {
						showLoading(false);
						showView('question');
						showError('Network error. Please try again.');
					});
			}
		});
	});

	// Exit test — the question view otherwise offers no way out but the global
	// nav or a browser back gesture. Abandoning simply leaves; nothing is
	// recorded server-side until Submit Test.
	var exitBtn = document.getElementById('qt-exit-btn');
	if (exitBtn) {
		exitBtn.addEventListener('click', function() {
			qtConfirm({
				title: 'Leave This Test?',
				body: 'Leave this test? Your progress will be lost and this attempt will not be recorded.',
				confirmLabel: 'Leave Test',
				onConfirm: function() {
					attemptInProgress = false;
					window.location.href = BASE_URL + 'Kingdom/profile/' + KINGDOM_ID;
				}
			});
		});
	}

	// Warn only while an attempt is actually in flight.
	window.addEventListener('beforeunload', function(e) {
		if (!attemptInProgress) return;
		e.preventDefault();
		e.returnValue = '';
	});

	// Animated score counter using requestAnimationFrame
	function animateScore(targetPercent, duration) {
		if (qtReducedMotion()) { resultScore.textContent = targetPercent + '%'; return; }
		var startTime = null;
		function step(timestamp) {
			if (!startTime) startTime = timestamp;
			var progress = Math.min((timestamp - startTime) / duration, 1);
			// Ease-out curve
			var eased = 1 - Math.pow(1 - progress, 3);
			var current = Math.round(eased * targetPercent);
			resultScore.textContent = current + '%';
			if (progress < 1) {
				requestAnimationFrame(step);
			}
		}
		requestAnimationFrame(step);
	}

	function fireConfetti() {
		// A 2s full-viewport particle burst is exactly what "reduce motion" means.
		if (qtReducedMotion()) return;
		if (typeof window.confetti !== 'function') return;
		var end = Date.now() + 2000;
		var colors = ['#276749', '#48bb78', '#f6e05e', '#ffffff'];
		(function frame() {
			window.confetti({
				particleCount: 4,
				angle: 60,
				spread: 55,
				origin: { x: 0, y: 0.7 },
				colors: colors,
				zIndex: 2000
			});
			window.confetti({
				particleCount: 4,
				angle: 120,
				spread: 55,
				origin: { x: 1, y: 0.7 },
				colors: colors,
				zIndex: 2000
			});
			if (Date.now() < end) requestAnimationFrame(frame);
		})();
	}

	function showResult(j) {
		attemptInProgress = false;
		if (j.passed) {
			resultIcon.innerHTML    = '<i class="fas fa-check-circle qt-result-pass" style="font-size:inherit;"></i>';
			resultHeading.className = 'qt-result-heading qt-result-heading-pass';
			resultHeading.textContent = 'Congratulations!';
			resultScore.className   = 'qt-result-score qt-result-pass';
			resultBreakdown.textContent = j.correct + ' of ' + j.total + ' correct';
			resultDetail.textContent = 'You needed ' + j.pass_percent + '% to pass. You scored ' + j.score_percent + '%. Well done!';
			if (j.expires_at) {
				var d = new Date(j.expires_at.replace(' ', 'T'));
				resultExpiryText.textContent = 'Valid until ' + d.toLocaleDateString('en-US', {year:'numeric',month:'long',day:'numeric'});
				resultExpiryWrap.style.display = 'block';
			} else {
				resultExpiryWrap.style.display = 'none';
			}
			retakesTaken++;
			RETAKE_BLOCKED = (maxRetakes > 0 && retakesTaken >= maxRetakes);
			if (retakeBtn) retakeBtn.style.display = 'none';
			fireConfetti();
		} else {
			resultIcon.innerHTML    = '<i class="fas fa-times-circle qt-result-fail" style="font-size:inherit;"></i>';
			resultHeading.className = 'qt-result-heading qt-result-heading-fail';
			resultHeading.textContent = 'Not Quite';
			resultScore.className   = 'qt-result-score qt-result-fail';
			resultBreakdown.textContent = j.correct + ' of ' + j.total + ' correct';
			resultDetail.textContent = 'You needed ' + j.pass_percent + '%, you scored ' + j.score_percent + '%. Keep studying and try again!';
			resultExpiryWrap.style.display = 'none';
			retakesTaken++;
			RETAKE_BLOCKED = (maxRetakes > 0 && retakesTaken >= maxRetakes);
			if (retakeBtn && !RETAKE_BLOCKED) retakeBtn.style.display = 'inline-flex';
		}

		showView('result');
		// Start animated counter after view transition begins
		resultScore.textContent = '0%';
		setTimeout(function() {
			animateScore(j.score_percent, 1000);
		}, 300);

		// Offer the durable "Review Your Answers" drill-in for this fresh attempt.
		setupPostTestReview(j.attempt_id);
	}

	// Retake button
	if (retakeBtn) {
		retakeBtn.addEventListener('click', function() {
			startQuiz();
		});
	}

	// ── Answer review (shared by post-test + history) ───────────────────
	function esc(s) {
		return String(s == null ? '' : s)
			.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}

	// Build the review HTML from an attempt-detail object (see QualTest::getAttemptDetail).
	function renderReview(attempt) {
		if (!attempt || !attempt.Questions || !attempt.Questions.length) {
			return '<div class="qt-modal-muted" style="font-size:var(--ork-font-size-md);">No answer detail was recorded for this attempt.</div>';
		}
		var html = '';
		attempt.Questions.forEach(function(q, i) {
			var qClass = q.Correct ? 'qt-review-q-correct' : 'qt-review-q-wrong';
			var badge  = q.Correct ? '<i class="fas fa-check-circle"></i>' : '<i class="fas fa-times-circle"></i>';
			var archived = (q.Archived ? ' <span style="font-size:var(--ork-font-size-xs);font-weight:700;text-transform:uppercase;letter-spacing:.03em;color:var(--ork-badge-yellow-text);background:var(--ork-badge-yellow-bg);padding:1px 6px;border-radius:var(--ork-radius-sm);margin-left:4px;white-space:nowrap;">Archived</span>' : '') + (q.NotInLiveSet ? ' <span style="font-size:var(--ork-font-size-2xs);font-weight:600;text-transform:uppercase;letter-spacing:.03em;color:var(--ork-text-muted);background:var(--ork-bg-secondary);border:1px solid var(--ork-divider);padding:0 6px;border-radius:var(--ork-radius-sm);margin-left:4px;white-space:nowrap;">Not in current test</span>' : '');
			html += '<div class="qt-review-q ' + qClass + '">';
			html += '<div class="qt-review-q-head"><span class="qt-review-q-badge">' + badge + '</span>'
				+ '<span class="qt-review-q-text">' + (i + 1) + '. ' + esc(q.QuestionText) + archived + '</span></div>';
			(q.Options || []).forEach(function(o) {
				var cls = '', icon = '<i class="far fa-circle qt-review-opt-icon"></i>', tag = '';
				if (o.WasSelected && o.IsCorrect) {
					cls = 'qt-review-opt-correct';
					icon = '<i class="fas fa-check-circle qt-review-opt-icon"></i>';
					tag = '<span class="qt-review-opt-tag">Your pick</span>';
				} else if (o.WasSelected && !o.IsCorrect) {
					cls = 'qt-review-opt-wrongpick';
					icon = '<i class="fas fa-times-circle qt-review-opt-icon"></i>';
					tag = '<span class="qt-review-opt-tag">Your pick</span>';
				} else if (!o.WasSelected && o.IsCorrect) {
					cls = 'qt-review-opt-correct';
					icon = '<i class="fas fa-check qt-review-opt-icon"></i>';
					tag = '<span class="qt-review-opt-tag">Correct</span>';
				}
				html += '<div class="qt-review-opt ' + cls + '">' + icon
					+ '<span>' + esc(o.AnswerText) + '</span>' + tag + '</div>';
			});
			html += '</div>';
		});
		return html;
	}

	// Fetch one attempt's detail; cb(attemptObjOrNull).
	function fetchAttempt(attemptId, cb) {
		var fd = new FormData();
		fd.append('AttemptId', attemptId);
		fetch(BASE_URL + 'QualTestAjax/attemptdetail', { method: 'POST', body: fd })
			.then(function(r) { return r.json(); })
			.then(function(j) { cb(j && j.status === 0 ? j.attempt : null); })
			.catch(function() { cb(null); });
	}

	function setupPostTestReview(attemptId) {
		var toggle = document.getElementById('qt-review-toggle');
		var wrap   = document.getElementById('qt-review-wrap');
		if (!toggle || !wrap) return;
		if (!attemptId) { toggle.style.display = 'none'; wrap.style.display = 'none'; return; }
		var loaded = false, open = false;
		var label = document.getElementById('qt-review-toggle-text');
		toggle.style.display = 'inline-flex';
		wrap.style.display = 'none';
		wrap.innerHTML = '';
		toggle.onclick = function() {
			open = !open;
			wrap.style.display = open ? 'block' : 'none';
			if (label) label.textContent = open ? 'Hide Your Answers' : 'Review Your Answers';
			if (open && !loaded) {
				wrap.innerHTML = '<div class="qt-modal-muted" style="font-size:var(--ork-font-size-md);">Loading…</div>';
				fetchAttempt(attemptId, function(att) {
					loaded = true;
					wrap.innerHTML = renderReview(att);
				});
			}
		};
	}

	// History list on the status view: expand each row to its review inline.
	Array.prototype.forEach.call(document.querySelectorAll('.qt-history-item'), function(btn) {
		var id     = btn.getAttribute('data-attempt-id');
		var detail = document.getElementById('qt-history-detail-' + id);
		if (!detail) return;
		var loaded = false;
		btn.addEventListener('click', function() {
			var open = detail.style.display !== 'none';
			detail.style.display = open ? 'none' : 'block';
			btn.setAttribute('aria-expanded', open ? 'false' : 'true');
			var chev = btn.querySelector('.qt-history-chevron i');
			if (chev) chev.className = open ? 'fas fa-chevron-down' : 'fas fa-chevron-up';
			if (!open && !loaded) {
				detail.innerHTML = '<div class="qt-modal-muted" style="font-size:var(--ork-font-size-md);padding:6px 0;">Loading…</div>';
				fetchAttempt(id, function(att) {
					loaded = true;
					detail.innerHTML = renderReview(att);
				});
			}
		});
	});
})();
</script>
