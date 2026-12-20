<!-- ORK Documentation Modal -->
<style>
/* ========== ORK Documentation Modal ==========
   Colors come from the --ork-* tokens (tokens.css, orkui.css), which flip under
   html[data-theme="dark"], so few rules need a dark override. Every selector is
   scoped under .orkdoc-overlay so it outranks the orkui.css element rules,
   including html[data-theme="dark"] h1-h6 / a (specificity 0,1,2). */
.orkdoc-overlay {
	--orkdoc-surface: var(--ork-card-bg);
	--orkdoc-rail: var(--ork-bg-secondary);
	--orkdoc-header: var(--ork-bg-dark);
	--orkdoc-code: #b83280;
	display: none;
	position: fixed;
	inset: 0;
	background: var(--ork-overlay);
	z-index: 11000;
}
html[data-theme="dark"] .orkdoc-overlay {
	--orkdoc-surface: var(--ork-bg);
	--orkdoc-rail: var(--ork-bg);
	--orkdoc-header: #171923;
	--orkdoc-code: #f687b3;
}
.orkdoc-overlay.orkdoc-open { display: flex; }
.orkdoc-overlay .orkdoc-container {
	display: flex;
	flex-direction: column;
	width: 100%;
	height: 100%;
	position: relative;
	background: var(--orkdoc-surface);
	color: var(--ork-text);
}
.orkdoc-overlay :focus-visible { outline: 2px solid var(--ork-link-bright); outline-offset: 2px; }
.orkdoc-overlay .orkdoc-sr {
	position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px;
	overflow: hidden; clip: rect(0,0,0,0); white-space: nowrap; border: 0;
}

/* Reset the orkui.css global h1-h6 band (gray fill, border, text-shadow) in both
   themes: (0,2,1) beats html[data-theme="dark"] h1 (0,1,2). Headings that carry
   a class are written hN.class below so they keep the same specificity. */
.orkdoc-overlay .orkdoc-container :is(h1, h2, h3, h4, h5, h6) {
	background: transparent;
	border: 0;
	border-radius: 0;
	padding: 0;
	text-shadow: none;
	color: var(--ork-text);
	font-family: inherit;
}
/* orkui.css justifies every <p>; docs read better ragged-right. */
.orkdoc-overlay p { text-align: left; }

/* --- Header (dark slate in both themes) --- */
.orkdoc-overlay .orkdoc-header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	padding: 6px 12px 6px 24px;
	background: var(--orkdoc-header);
	color: var(--ork-text-light);
	flex-shrink: 0;
	min-height: 56px;
	box-sizing: border-box;
}
.orkdoc-overlay .orkdoc-header-left { display: flex; align-items: center; gap: 12px; min-width: 0; }
.orkdoc-overlay .orkdoc-header-icon { font-size: 22px; color: #63b3ed; } /* fixed: header never flips */
.orkdoc-overlay .orkdoc-header-title { font-size: 18px; font-weight: 700; color: var(--ork-text-light); }
.orkdoc-overlay .orkdoc-header-close,
.orkdoc-overlay .orkdoc-mobile-toggle {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 44px;
	height: 44px;
	padding: 0;
	background: none;
	border: none;
	border-radius: 6px;
	color: var(--ork-text-hint);
	font-size: 20px;
	line-height: 1;
	cursor: pointer;
	transition: color 0.15s, background 0.15s;
}
.orkdoc-overlay .orkdoc-header-close:hover,
.orkdoc-overlay .orkdoc-mobile-toggle:hover { color: #fff; background: rgba(255,255,255,0.1); }
.orkdoc-overlay .orkdoc-header :focus-visible { outline-color: #90cdf4; }
.orkdoc-overlay .orkdoc-mobile-toggle { display: none; }

/* --- Body layout --- */
.orkdoc-overlay .orkdoc-body { display: flex; flex: 1; min-height: 0; overflow: hidden; position: relative; }
.orkdoc-overlay .orkdoc-scrim { display: none; }

/* --- Sidebar --- */
.orkdoc-overlay .orkdoc-sidebar {
	width: 280px;
	min-width: 280px;
	background: var(--orkdoc-rail);
	border-right: 1px solid var(--ork-divider);
	display: flex;
	flex-direction: column;
	overflow: hidden;
	flex-shrink: 0;
}
.orkdoc-overlay .orkdoc-search-wrap { position: relative; padding: 16px 16px 10px; flex-shrink: 0; }
.orkdoc-overlay .orkdoc-search {
	width: 100%;
	height: 38px;
	padding: 8px 12px 8px 34px;
	border: 1px solid var(--ork-input-border);
	border-radius: 6px;
	font-size: 14px;
	font-family: inherit;
	color: var(--ork-text);
	background: var(--ork-card-bg);
	outline: none;
	box-sizing: border-box;
	transition: border-color 0.15s, box-shadow 0.15s;
}
.orkdoc-overlay .orkdoc-search::placeholder { color: var(--ork-text-muted); }
.orkdoc-overlay .orkdoc-search:focus { border-color: var(--ork-blue-link); box-shadow: 0 0 0 3px rgba(49,130,206,0.25); }
.orkdoc-overlay .orkdoc-search-icon {
	position: absolute;
	left: 28px;
	top: 35px;
	transform: translateY(-50%);
	color: var(--ork-text-muted);
	font-size: 13px;
	pointer-events: none;
}

/* Audience filter chips */
.orkdoc-overlay .orkdoc-filter {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
	padding: 0 16px 12px;
	border-bottom: 1px solid var(--ork-divider);
	flex-shrink: 0;
}
.orkdoc-overlay .orkdoc-filter-label {
	width: 100%;
	font-size: 12px;
	font-weight: 700;
	letter-spacing: 0.04em;
	text-transform: uppercase;
	color: var(--ork-text-muted);
}
.orkdoc-overlay .orkdoc-chip-btn {
	display: inline-flex;
	align-items: center;
	min-height: 28px;
	padding: 3px 11px;
	border: 1px solid var(--ork-border);
	border-radius: 20px;
	background: transparent;
	color: var(--ork-text-secondary);
	font-family: inherit;
	font-size: 12px;
	font-weight: 600;
	line-height: 1.2;
	cursor: pointer;
}
.orkdoc-overlay .orkdoc-chip-btn:hover { background: var(--ork-bg-tertiary); color: var(--ork-text); }
.orkdoc-overlay .orkdoc-chip-btn[aria-pressed="true"] { background: var(--ork-link); border-color: var(--ork-link); color: var(--ork-card-bg); }

.orkdoc-overlay .orkdoc-nav { flex: 1; overflow-y: auto; padding: 8px 0; }

/* --- Section accordion --- */
.orkdoc-overlay .orkdoc-section { margin: 0; }
.orkdoc-overlay .orkdoc-section-btn {
	display: flex;
	align-items: center;
	gap: 10px;
	width: 100%;
	min-height: 38px;
	padding: 8px 16px;
	background: none;
	border: none;
	cursor: pointer;
	font-family: inherit;
	font-size: 13px;
	font-weight: 600;
	color: var(--ork-text);
	text-align: left;
	transition: background 0.12s;
}
.orkdoc-overlay .orkdoc-section-btn:hover { background: var(--ork-bg-tertiary); }
.orkdoc-overlay .orkdoc-section-btn.orkdoc-section-active,
.orkdoc-overlay .orkdoc-section-btn.orkdoc-section-active .orkdoc-section-icon { color: var(--ork-link); }
.orkdoc-overlay .orkdoc-section-icon { width: 18px; text-align: center; color: var(--ork-text-muted); font-size: 13px; flex-shrink: 0; }
.orkdoc-overlay .orkdoc-section-label { flex: 1 1 auto; min-width: 0; }
.orkdoc-overlay .orkdoc-section-chevron { font-size: 10px; color: var(--ork-text-lighter); transition: transform 0.2s; flex-shrink: 0; }
.orkdoc-overlay .orkdoc-section-btn[aria-expanded="true"] .orkdoc-section-chevron { transform: rotate(90deg); }
.orkdoc-overlay .orkdoc-admin-group { margin-top: 8px; padding-top: 8px; border-top: 1px solid var(--ork-divider); }
.orkdoc-overlay .orkdoc-admin-toggle { font-size: 12px; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; color: var(--ork-text-muted); }
.orkdoc-overlay .orkdoc-article-list { padding: 0; margin: 0; list-style: none; }
.orkdoc-overlay .orkdoc-article-list[hidden],
.orkdoc-overlay [hidden] { display: none; }
.orkdoc-overlay .orkdoc-article-link {
	display: flex;
	align-items: center;
	gap: 8px;
	min-height: 34px;
	box-sizing: border-box;
	padding: 6px 16px 6px 44px;
	font-size: 13px;
	color: var(--ork-text-secondary);
	text-decoration: none;
	cursor: pointer;
	border-left: 3px solid transparent;
	transition: background 0.12s, color 0.12s;
}
.orkdoc-overlay .orkdoc-article-link:hover { background: var(--ork-bg-tertiary); color: var(--ork-text); text-decoration: none; }
.orkdoc-overlay .orkdoc-article-link.orkdoc-article-active {
	background: var(--ork-alert-info-bg);
	color: var(--ork-link);
	border-left-color: var(--ork-link);
	font-weight: 600;
}
.orkdoc-overlay .orkdoc-article-label { flex: 1 1 auto; min-width: 0; }
.orkdoc-overlay .orkdoc-aud-icon { color: inherit; font-size: 11px; flex-shrink: 0; }
.orkdoc-overlay .orkdoc-no-results { padding: 20px 16px; font-size: 13px; color: var(--ork-text-muted); text-align: center; }

/* --- Main pane --- */
.orkdoc-overlay .orkdoc-main {
	flex: 1;
	display: flex;
	flex-direction: column;
	overflow-y: auto;
	min-width: 0;
	background: var(--orkdoc-surface);
}
.orkdoc-overlay .orkdoc-view { flex: 1; display: flex; flex-direction: column; }
.orkdoc-overlay .orkdoc-msearch { display: none; }
.orkdoc-overlay .orkdoc-breadcrumb {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 6px;
	min-height: 48px;
	box-sizing: border-box;
	padding: 6px 16px 6px 32px;
	font-size: 12px;
	color: var(--ork-text-muted);
	border-bottom: 1px solid var(--ork-divider);
	flex-shrink: 0;
}
.orkdoc-overlay .orkdoc-breadcrumb-link { color: var(--ork-link); text-decoration: none; cursor: pointer; }
.orkdoc-overlay .orkdoc-breadcrumb-link:hover { text-decoration: underline; }
.orkdoc-overlay .orkdoc-breadcrumb-sep { color: var(--ork-text-lighter); font-size: 10px; }
.orkdoc-overlay .orkdoc-breadcrumb-current { color: var(--ork-text); font-weight: 600; }
.orkdoc-overlay .orkdoc-actions { margin-left: auto; display: flex; gap: 2px; }
.orkdoc-overlay .orkdoc-action {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 36px;
	height: 36px;
	padding: 0;
	border: none;
	border-radius: 6px;
	background: none;
	color: var(--ork-text-muted);
	font-size: 14px;
	cursor: pointer;
}
.orkdoc-overlay .orkdoc-action:hover { background: var(--ork-bg-tertiary); color: var(--ork-text); }

/* --- Article --- */
.orkdoc-overlay .orkdoc-content { flex: 1; padding: 32px; max-width: 800px; width: 100%; box-sizing: border-box; }
.orkdoc-overlay h1.orkdoc-article-title {
	font-size: 26px;
	font-weight: 700;
	line-height: 1.25;
	margin: 0 0 12px;
	padding-bottom: 14px;
	border-bottom: 2px solid var(--ork-divider);
}
/* Headings receive programmatic focus on navigation (screen readers announce them); no ring. */
.orkdoc-overlay [tabindex="-1"]:focus { outline: none; }
.orkdoc-overlay .orkdoc-meta { display: flex; flex-wrap: wrap; gap: 6px; margin: 0 0 22px; }
.orkdoc-overlay .orkdoc-chip {
	display: inline-flex;
	align-items: center;
	gap: 5px;
	padding: 3px 10px;
	border-radius: 12px;
	font-size: 12px;
	font-weight: 600;
	line-height: 1.4;
	white-space: nowrap;
	background: var(--ork-badge-blue-bg);
	color: var(--ork-badge-blue-text);
}
.orkdoc-overlay .orkdoc-chip--officer { background: var(--ork-badge-gold-bg); color: var(--ork-badge-gold-text); }
.orkdoc-overlay .orkdoc-chip--admin { background: var(--ork-badge-purple-bg); color: var(--ork-badge-purple-text); }
.orkdoc-overlay .orkdoc-chip--since { background: var(--ork-badge-green-bg); color: var(--ork-badge-green-text); }

.orkdoc-overlay .orkdoc-article-body { font-size: 15px; line-height: 1.7; color: var(--ork-text-secondary); }
.orkdoc-overlay .orkdoc-article-body h1 { font-size: 24px; font-weight: 700; margin: 32px 0 12px; }
.orkdoc-overlay .orkdoc-article-body h2 { font-size: 20px; font-weight: 700; margin: 28px 0 10px; }
.orkdoc-overlay .orkdoc-article-body h3 { font-size: 17px; font-weight: 600; margin: 24px 0 8px; scroll-margin-top: 16px; }
.orkdoc-overlay .orkdoc-article-body h4 { font-size: 15px; font-weight: 600; margin: 20px 0 8px; color: var(--ork-text-secondary); }
.orkdoc-overlay .orkdoc-article-body h5 { font-size: 14px; font-weight: 600; margin: 16px 0 6px; color: var(--ork-text-secondary); }
.orkdoc-overlay .orkdoc-article-body h6 { font-size: 13px; font-weight: 600; margin: 16px 0 6px; color: var(--ork-text-muted); }
.orkdoc-overlay .orkdoc-article-body .orkdoc-dup-title { display: none; }
.orkdoc-overlay .orkdoc-article-body .orkdoc-dup-title + * { margin-top: 0; }
.orkdoc-overlay .orkdoc-article-body p { margin: 0 0 16px; }
.orkdoc-overlay .orkdoc-article-body ul,
.orkdoc-overlay .orkdoc-article-body ol { margin: 0 0 16px; padding-left: 24px; }
.orkdoc-overlay .orkdoc-article-body li { margin-bottom: 6px; }
.orkdoc-overlay .orkdoc-article-body a { color: var(--ork-link); text-decoration: underline; text-decoration-thickness: 1px; text-underline-offset: 2px; }
.orkdoc-overlay .orkdoc-article-body a:hover { text-decoration-thickness: 2px; }
.orkdoc-overlay .orkdoc-article-body code {
	background: var(--ork-bg-secondary);
	color: var(--orkdoc-code);
	padding: 2px 6px;
	border-radius: 4px;
	font-size: 13px;
	font-family: 'SF Mono', Consolas, 'Liberation Mono', Menlo, monospace;
}
.orkdoc-overlay .orkdoc-article-body pre {
	background: var(--ork-bg-dark);
	color: var(--ork-text-light);
	padding: 16px;
	border-radius: 6px;
	overflow-x: auto;
	margin: 0 0 16px;
	font-size: 13px;
	line-height: 1.5;
}
.orkdoc-overlay .orkdoc-article-body pre code { background: none; color: inherit; padding: 0; border-radius: 0; }
/* Legacy plain <blockquote> */
.orkdoc-overlay .orkdoc-article-body blockquote {
	margin: 0 0 16px;
	padding: 12px 16px;
	border-left: 4px solid var(--ork-link-bright);
	border-radius: 0 6px 6px 0;
	background: var(--ork-alert-info-bg);
	color: var(--ork-text);
}
.orkdoc-overlay .orkdoc-article-body blockquote > :last-child { margin-bottom: 0; }
/* Callouts: icon (JS-inserted) + authored text label */
.orkdoc-overlay .orkdoc-article-body blockquote.orkdoc-callout { position: relative; padding-left: 44px; }
.orkdoc-overlay .orkdoc-callout-icon { position: absolute; left: 16px; top: 17px; font-size: 15px; width: 16px; text-align: center; }
.orkdoc-overlay .orkdoc-callout--note { border-left-color: var(--ork-link-bright); }
.orkdoc-overlay .orkdoc-callout--note .orkdoc-callout-icon,
.orkdoc-overlay .orkdoc-callout--note .orkdoc-callout-label { color: var(--ork-link); }
.orkdoc-overlay .orkdoc-article-body .orkdoc-callout--tip {
	background: var(--ork-bg-secondary);
	background: color-mix(in srgb, var(--ork-badge-green-bg) 40%, var(--orkdoc-surface));
	border-left-color: var(--ork-badge-green-text);
}
.orkdoc-overlay .orkdoc-callout--tip .orkdoc-callout-icon,
.orkdoc-overlay .orkdoc-callout--tip .orkdoc-callout-label { color: var(--ork-badge-green-text); }
.orkdoc-overlay .orkdoc-article-body .orkdoc-callout--warning {
	background: var(--ork-alert-warning-bg);
	background: color-mix(in srgb, var(--ork-badge-orange-bg) 45%, var(--orkdoc-surface));
	border-left-color: var(--ork-badge-orange-text);
}
.orkdoc-overlay .orkdoc-callout--warning .orkdoc-callout-icon,
.orkdoc-overlay .orkdoc-callout--warning .orkdoc-callout-label { color: var(--ork-badge-orange-text); }
.orkdoc-overlay .orkdoc-article-body .orkdoc-callout--officer {
	background: var(--ork-bg-secondary);
	background: color-mix(in srgb, var(--ork-badge-gold-bg) 45%, var(--orkdoc-surface));
	border-left-color: #d69e2e; /* gold edge reads in both themes */
}
.orkdoc-overlay .orkdoc-callout--officer .orkdoc-callout-icon,
.orkdoc-overlay .orkdoc-callout--officer .orkdoc-callout-label { color: var(--ork-badge-gold-text); }
.orkdoc-overlay .orkdoc-article-body table { width: 100%; border-collapse: collapse; margin: 0 0 16px; }
.orkdoc-overlay .orkdoc-article-body th,
.orkdoc-overlay .orkdoc-article-body td { padding: 8px 12px; border: 1px solid var(--ork-divider); text-align: left; }
.orkdoc-overlay .orkdoc-article-body th { background: var(--ork-bg-secondary); font-weight: 600; color: var(--ork-text); }
.orkdoc-overlay .orkdoc-article-body img { max-width: 100%; height: auto; border-radius: 6px; }
.orkdoc-overlay mark.orkdoc-mark { background: var(--ork-badge-gold-bg); color: var(--ork-badge-gold-text); padding: 0 1px; border-radius: 2px; }

/* On this page (>= 5 h3s) */
.orkdoc-overlay .orkdoc-toc {
	margin: 0 0 24px;
	padding: 12px 16px;
	background: var(--ork-bg-secondary);
	border: 1px solid var(--ork-divider);
	border-radius: 8px;
}
.orkdoc-overlay h2.orkdoc-toc-title,
.orkdoc-overlay h2.orkdoc-related-title,
.orkdoc-overlay h2.orkdoc-wsec-title {
	font-size: 12px;
	font-weight: 700;
	letter-spacing: 0.05em;
	text-transform: uppercase;
	color: var(--ork-text-muted);
	margin: 0 0 6px;
}
.orkdoc-overlay .orkdoc-toc ol { margin: 0; padding: 0 0 0 20px; columns: 2 220px; column-gap: 24px; font-size: 14px; color: var(--ork-text-muted); }
.orkdoc-overlay .orkdoc-toc li { break-inside: avoid; }
.orkdoc-overlay .orkdoc-toc a { display: inline-block; padding: 3px 0; color: var(--ork-link); text-decoration: none; }
.orkdoc-overlay .orkdoc-toc a:hover { text-decoration: underline; }

/* Link lists: related, role paths, tasks, browse */
.orkdoc-overlay .orkdoc-linklist { list-style: none; margin: 0; padding: 0; }
.orkdoc-overlay .orkdoc-linklist a {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 4px 8px;
	min-height: 32px;
	padding: 4px 0;
	box-sizing: border-box;
	font-size: 14px;
	color: var(--ork-link);
	text-decoration: none;
}
.orkdoc-overlay .orkdoc-linklist a:hover .orkdoc-ll-label { text-decoration: underline; }
.orkdoc-overlay .orkdoc-ll-sec { font-size: 12px; color: var(--ork-text-muted); }
.orkdoc-overlay .orkdoc-related { margin-top: 32px; padding-top: 16px; border-top: 1px solid var(--ork-divider); }
.orkdoc-overlay .orkdoc-pager { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-top: 28px; }
.orkdoc-overlay .orkdoc-pager a {
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-height: 44px;
	padding: 10px 14px;
	box-sizing: border-box;
	border: 1px solid var(--ork-border);
	border-radius: 8px;
	text-decoration: none;
}
.orkdoc-overlay .orkdoc-pager a:hover { background: var(--ork-bg-tertiary); }
.orkdoc-overlay .orkdoc-pager-next { grid-column: 2; text-align: right; }
.orkdoc-overlay .orkdoc-pager-dir { font-size: 12px; font-weight: 600; color: var(--ork-text-muted); }
.orkdoc-overlay .orkdoc-pager-title { font-size: 14px; font-weight: 600; color: var(--ork-link); }

/* --- Welcome --- */
.orkdoc-overlay .orkdoc-welcome { padding: 32px; max-width: 960px; width: 100%; box-sizing: border-box; }
.orkdoc-overlay .orkdoc-welcome-head { display: flex; gap: 16px; align-items: flex-start; margin-bottom: 24px; }
.orkdoc-overlay .orkdoc-welcome-icon { font-size: 30px; line-height: 1; margin-top: 2px; color: var(--ork-link); }
.orkdoc-overlay h1.orkdoc-welcome-title { font-size: 24px; font-weight: 700; margin: 0 0 4px; }
.orkdoc-overlay .orkdoc-welcome-sub { font-size: 14px; color: var(--ork-text-muted); margin: 0; max-width: 560px; }
.orkdoc-overlay .orkdoc-notice {
	margin: 0 0 20px;
	padding: 10px 14px;
	border: 1px solid var(--ork-alert-warning-border);
	border-radius: 6px;
	background: var(--ork-alert-warning-bg);
	color: var(--ork-alert-warning-text);
	font-size: 14px;
}
.orkdoc-overlay .orkdoc-wsec { margin: 0 0 28px; }
.orkdoc-overlay h2.orkdoc-wsec-title { margin-bottom: 10px; padding-bottom: 6px; border-bottom: 1px solid var(--ork-divider); }
.orkdoc-overlay .orkdoc-paths { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 14px; }
.orkdoc-overlay .orkdoc-path {
	display: flex;
	flex-direction: column;
	padding: 14px 16px;
	background: var(--ork-bg-secondary);
	border: 1px solid var(--ork-border);
	border-radius: 8px;
}
.orkdoc-overlay h3.orkdoc-path-title { display: flex; align-items: center; gap: 8px; font-size: 15px; font-weight: 700; margin: 0 0 2px; }
.orkdoc-overlay .orkdoc-path-title i { width: 18px; text-align: center; color: var(--ork-link); }
.orkdoc-overlay .orkdoc-path-desc { font-size: 13px; color: var(--ork-text-muted); margin: 0 0 8px; }
.orkdoc-overlay .orkdoc-path-more {
	align-self: flex-start;
	margin-top: auto;
	padding: 8px 0 0;
	min-height: 32px;
	border: none;
	background: none;
	color: var(--ork-link);
	font-family: inherit;
	font-size: 13px;
	font-weight: 600;
	cursor: pointer;
}
.orkdoc-overlay .orkdoc-path-more:hover { text-decoration: underline; }
.orkdoc-overlay .orkdoc-tasks { columns: 2 260px; column-gap: 28px; }
.orkdoc-overlay .orkdoc-tasks li { break-inside: avoid; }
.orkdoc-overlay .orkdoc-recent { display: flex; flex-wrap: wrap; gap: 8px; list-style: none; margin: 0; padding: 0; }
.orkdoc-overlay .orkdoc-recent a {
	display: inline-flex;
	align-items: center;
	min-height: 32px;
	padding: 4px 12px;
	box-sizing: border-box;
	border: 1px solid var(--ork-border);
	border-radius: 20px;
	font-size: 13px;
	color: var(--ork-link);
	text-decoration: none;
}
.orkdoc-overlay .orkdoc-recent a:hover { background: var(--ork-bg-tertiary); }
.orkdoc-overlay .orkdoc-legend p { margin: 0 0 8px; font-size: 13px; line-height: 1.6; color: var(--ork-text-secondary); }
.orkdoc-overlay .orkdoc-legend .orkdoc-chip { margin-right: 6px; }
.orkdoc-overlay .orkdoc-browse { display: none; }
.orkdoc-overlay h3.orkdoc-browse-sec { display: flex; align-items: center; gap: 8px; font-size: 14px; font-weight: 700; margin: 14px 0 2px; }
.orkdoc-overlay .orkdoc-browse-sec i { width: 18px; text-align: center; color: var(--ork-text-muted); }

/* --- Search results --- */
.orkdoc-overlay .orkdoc-results-wrap { padding: 24px 32px 32px; max-width: 800px; width: 100%; box-sizing: border-box; }
.orkdoc-overlay h1.orkdoc-results-title { font-size: 18px; font-weight: 700; margin: 0 0 4px; }
.orkdoc-overlay .orkdoc-results-sub { font-size: 13px; color: var(--ork-text-muted); margin: 0 0 14px; }
.orkdoc-overlay .orkdoc-results { list-style: none; margin: 0 0 24px; padding: 0; }
.orkdoc-overlay .orkdoc-results li + li { border-top: 1px solid var(--ork-divider); }
.orkdoc-overlay .orkdoc-result {
	display: block;
	margin: 0 -14px;
	padding: 12px 14px;
	border-radius: 8px;
	color: var(--ork-text-secondary);
	text-decoration: none;
}
.orkdoc-overlay .orkdoc-result:hover,
.orkdoc-overlay .orkdoc-result:focus-visible { background: var(--ork-bg-tertiary); text-decoration: none; }
.orkdoc-overlay .orkdoc-result-title { display: block; font-size: 15px; font-weight: 700; color: var(--ork-link); }
.orkdoc-overlay .orkdoc-result-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin: 3px 0 4px; font-size: 12px; color: var(--ork-text-muted); }
.orkdoc-overlay .orkdoc-result-snippet { display: block; font-size: 13px; line-height: 1.55; }
.orkdoc-overlay .orkdoc-noresult p { font-size: 14px; color: var(--ork-text-secondary); margin: 0 0 12px; }
.orkdoc-overlay .orkdoc-help-box {
	margin-top: 8px;
	padding: 14px 16px;
	background: var(--ork-bg-secondary);
	border: 1px solid var(--ork-border);
	border-radius: 8px;
}
.orkdoc-overlay .orkdoc-discord {
	display: inline-flex;
	align-items: center;
	gap: 8px;
	min-height: 44px;
	padding: 0 16px;
	box-sizing: border-box;
	border-radius: 6px;
	background: var(--ork-link);
	color: var(--ork-card-bg);
	font-size: 13px;
	font-weight: 600;
	text-decoration: none;
}
.orkdoc-overlay .orkdoc-discord:hover { opacity: 0.9; text-decoration: none; color: var(--ork-card-bg); }

/* --- Lazy-load states (content file not loaded yet / failed) --- */
.orkdoc-overlay .orkdoc-loading { display: flex; align-items: center; gap: 10px; padding: 32px; font-size: 14px; color: var(--ork-text-muted); }
.orkdoc-overlay .orkdoc-loading:focus { outline: none; }
.orkdoc-overlay .orkdoc-loaderr-actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin: 4px 0 16px; }
.orkdoc-overlay .orkdoc-retry {
	min-height: 44px;
	padding: 0 16px;
	border: 1px solid var(--ork-border);
	border-radius: 6px;
	background: var(--ork-bg-secondary);
	color: var(--ork-text);
	font: inherit;
	font-size: 13px;
	font-weight: 600;
	cursor: pointer;
}
.orkdoc-overlay .orkdoc-retry:hover { background: var(--ork-bg-tertiary); }

/* --- Keyboard hint footer --- */
.orkdoc-overlay .orkdoc-footer {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 16px;
	padding: 7px 24px;
	flex-shrink: 0;
	border-top: 1px solid var(--ork-divider);
	background: var(--orkdoc-rail);
	font-size: 12px;
	color: var(--ork-text-muted);
}
.orkdoc-overlay kbd {
	display: inline-block;
	min-width: 18px;
	margin: 0 1px;
	padding: 0 5px;
	box-sizing: border-box;
	border: 1px solid var(--ork-border);
	border-bottom-width: 2px;
	border-radius: 4px;
	background: var(--ork-card-bg);
	color: var(--ork-text);
	font: 600 12px/18px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
	text-align: center;
}

/* --- data-tip tooltips (revised.css is not on every page; !important beats its
   high-specificity generic [data-tip]:not(...) rule where it is) --- */
.orkdoc-overlay [data-tip] { position: relative; }
.orkdoc-overlay [data-tip]:hover::after,
.orkdoc-overlay [data-tip]:focus-visible::after {
	content: attr(data-tip) !important;
	position: absolute !important;
	top: calc(100% + 6px) !important;
	bottom: auto !important;
	left: 50% !important;
	right: auto !important;
	transform: translateX(-50%) !important;
	min-width: 0 !important;
	max-width: 240px !important;
	padding: 5px 9px !important;
	border-radius: 4px !important;
	background: var(--ork-text) !important;
	color: var(--ork-card-bg) !important;
	box-shadow: var(--ork-shadow-dropdown) !important;
	font-family: inherit;
	font-size: 12px !important;
	font-weight: 600;
	line-height: 1.4 !important;
	letter-spacing: normal;
	text-transform: none;
	white-space: nowrap !important;
	pointer-events: none;
	z-index: 30 !important;
}
.orkdoc-overlay [data-tip].orkdoc-tip-end:hover::after,
.orkdoc-overlay [data-tip].orkdoc-tip-end:focus-visible::after { left: auto !important; right: 0 !important; transform: none !important; }
.orkdoc-overlay [data-tip].orkdoc-tip-start:hover::after,
.orkdoc-overlay [data-tip].orkdoc-tip-start:focus-visible::after { left: 0 !important; transform: none !important; }

/* --- Phone width: drawer index, scrim, 44px targets, search in the main pane --- */
@media (max-width: 768px) {
	.orkdoc-overlay .orkdoc-header { padding: 6px 8px; }
	.orkdoc-overlay .orkdoc-header-left { gap: 4px; }
	.orkdoc-overlay .orkdoc-header-icon { display: none; }
	.orkdoc-overlay .orkdoc-mobile-toggle { display: inline-flex; }
	.orkdoc-overlay .orkdoc-sidebar {
		position: absolute;
		top: 0;
		bottom: 0;
		left: 0;
		z-index: 100;
		width: min(300px, 86vw);
		min-width: 0;
		transform: translateX(-100%);
		visibility: hidden;
		transition: transform 0.25s ease, visibility 0s linear 0.25s;
	}
	.orkdoc-overlay .orkdoc-sidebar.orkdoc-sidebar-open {
		transform: none;
		visibility: visible;
		box-shadow: 4px 0 24px rgba(0,0,0,0.25);
		transition: transform 0.25s ease;
	}
	.orkdoc-overlay .orkdoc-scrim {
		display: block;
		position: absolute;
		inset: 0;
		z-index: 99;
		background: var(--ork-overlay);
		opacity: 0;
		visibility: hidden;
		transition: opacity 0.2s, visibility 0s linear 0.2s;
	}
	.orkdoc-overlay .orkdoc-body.orkdoc-drawer-open .orkdoc-scrim { opacity: 1; visibility: visible; transition: opacity 0.2s; }
	.orkdoc-overlay .orkdoc-search { height: 44px; font-size: 16px; } /* 16px stops iOS focus zoom */
	.orkdoc-overlay .orkdoc-search-wrap .orkdoc-search-icon { top: 38px; }
	.orkdoc-overlay .orkdoc-msearch {
		display: block;
		position: sticky;
		top: 0;
		z-index: 5;
		padding: 10px 16px;
		background: var(--orkdoc-surface);
		border-bottom: 1px solid var(--ork-divider);
	}
	.orkdoc-overlay .orkdoc-msearch .orkdoc-search-icon { top: 50%; }
	.orkdoc-overlay .orkdoc-section-btn,
	.orkdoc-overlay .orkdoc-article-link,
	.orkdoc-overlay .orkdoc-chip-btn,
	.orkdoc-overlay .orkdoc-linklist a,
	.orkdoc-overlay .orkdoc-recent a,
	.orkdoc-overlay .orkdoc-path-more { min-height: 44px; }
	.orkdoc-overlay .orkdoc-chip-btn { padding: 0 14px; }
	.orkdoc-overlay .orkdoc-toc a { display: flex; align-items: center; min-height: 44px; padding: 0; }
	.orkdoc-overlay .orkdoc-action { width: 44px; height: 44px; }
	.orkdoc-overlay .orkdoc-breadcrumb { padding: 2px 4px 2px 16px; }
	.orkdoc-overlay .orkdoc-content,
	.orkdoc-overlay .orkdoc-welcome,
	.orkdoc-overlay .orkdoc-results-wrap { padding: 20px 16px; }
	.orkdoc-overlay .orkdoc-article-body h3 { scroll-margin-top: 76px; }
	.orkdoc-overlay h1.orkdoc-article-title { font-size: 22px; }
	.orkdoc-overlay .orkdoc-pager { grid-template-columns: 1fr; }
	.orkdoc-overlay .orkdoc-pager-next { grid-column: auto; }
	.orkdoc-overlay .orkdoc-browse { display: block; }
	.orkdoc-overlay .orkdoc-footer,
	.orkdoc-overlay .orkdoc-kbd-hint { display: none; }
}
@media (hover: none) and (pointer: coarse) {
	.orkdoc-overlay .orkdoc-footer,
	.orkdoc-overlay .orkdoc-kbd-hint { display: none; }
	.orkdoc-overlay .orkdoc-action { width: 44px; height: 44px; }
}
@media (prefers-reduced-motion: reduce) {
	.orkdoc-overlay *, .orkdoc-overlay *::after { transition: none !important; }
}

/* --- Print (the article is copied into #orkdoc-print at body level) --- */
#orkdoc-print { display: none; }
@media print {
	html.orkdoc-printing body > *:not(#orkdoc-print) { display: none !important; }
	html.orkdoc-printing body { margin: 0 !important; padding: 0 !important; background: #fff !important; overflow: visible !important; }
	html.orkdoc-printing #orkdoc-print { display: block; color: #000; font: 11pt/1.55 "Open Sans", Helvetica, Arial, sans-serif; }
	#orkdoc-print :is(h1, h2, h3, h4, h5, h6) { background: none; border: 0; padding: 0; text-shadow: none; color: #000; break-after: avoid; }
	#orkdoc-print h1 { font-size: 20pt; margin: 0 0 12pt; }
	#orkdoc-print h2 { font-size: 15pt; margin: 16pt 0 6pt; }
	#orkdoc-print h3 { font-size: 13pt; margin: 14pt 0 4pt; }
	#orkdoc-print p { text-align: left; margin: 0 0 8pt; }
	#orkdoc-print a { color: #000; text-decoration: underline; }
	#orkdoc-print blockquote { margin: 0 0 10pt; padding: 4pt 10pt; border-left: 3pt solid #555; break-inside: avoid; }
	#orkdoc-print table { border-collapse: collapse; width: 100%; }
	#orkdoc-print th, #orkdoc-print td { border: 1px solid #999; padding: 3pt 6pt; text-align: left; }
	#orkdoc-print .orkdoc-print-crumb, #orkdoc-print .orkdoc-print-src { font-size: 9pt; color: #444; }
	#orkdoc-print .orkdoc-print-src { margin-top: 16pt; word-break: break-all; }
}

</style>

<div class="orkdoc-overlay" id="orkdoc-overlay">
	<div class="orkdoc-container">
		<!-- Header -->
		<div class="orkdoc-header">
			<div class="orkdoc-header-left">
				<button class="orkdoc-mobile-toggle" id="orkdoc-mobile-toggle" onclick="orkDocToggleSidebar()" title="Toggle navigation">
					<i class="fas fa-bars"></i>
				</button>
				<span class="orkdoc-header-icon"><i class="fas fa-book"></i></span>
				<span class="orkdoc-header-title">ORK Documentation</span>
			</div>
			<button class="orkdoc-header-close" onclick="orkDocClose()" title="Close (Esc)">
				<i class="fas fa-times"></i>
			</button>
		</div>

		<!-- Body -->
		<div class="orkdoc-body">
			<!-- Sidebar -->
			<div class="orkdoc-sidebar" id="orkdoc-sidebar">
				<div class="orkdoc-search-wrap">
					<span class="orkdoc-search-icon"><i class="fas fa-search"></i></span>
					<input type="text" class="orkdoc-search" id="orkdoc-search" placeholder="Search documentation..." autocomplete="off" />
				</div>
				<div class="orkdoc-nav" id="orkdoc-nav">
					<!-- Populated by JS -->
				</div>
			</div>

			<!-- Main content -->
			<div class="orkdoc-main" id="orkdoc-main">
				<!-- Populated by JS -->
			</div>
		</div>
	</div>
</div>

<script>
/* ========== ORK Documentation Logic ==========
   Public API: orkDocOpen(articleId?, anchorId?). With no arguments it restores
   the last article viewed this session, else the welcome screen.
   Deep links: #help, #help/<articleId>, #help/<articleId>/<anchorId>. Opening
   pushes history; Back steps through articles and finally closes the modal.
   h3 anchors get id = slug of the heading text: lowercase, accents dropped,
   every run of non [a-z0-9] characters becomes "-", ends trimmed. */
(function() {
	'use strict';
	var _overlay = document.getElementById('orkdoc-overlay');
	if (!_overlay) return;
	var _container = _overlay.querySelector('.orkdoc-container');
	var _body      = _overlay.querySelector('.orkdoc-body');
	var _sidebar   = document.getElementById('orkdoc-sidebar');
	var _nav       = document.getElementById('orkdoc-nav');
	var _main      = document.getElementById('orkdoc-main');
	var _search    = document.getElementById('orkdoc-search');
	var _toggle    = document.getElementById('orkdoc-mobile-toggle');
	var _closeBtn  = _overlay.querySelector('.orkdoc-header-close');
	var _headTitle = _overlay.querySelector('.orkdoc-header-title');
	var _headIcon  = _overlay.querySelector('.orkdoc-header-icon');

	/* Same invite as the nav Resources menu in default.theme. */
	var DISCORD_URL = 'https://discord.gg/YTS82nxnsh';

	var AUD = {
		player:  { label: 'For all players',   chip: 'Players',      icon: 'fas fa-user',        sr: '' },
		officer: { label: 'For officers',      chip: 'Officer',      icon: 'fas fa-crown',       sr: '(officer topic)' },
		admin:   { label: 'For global admins', chip: 'Global admin', icon: 'fas fa-user-shield', sr: '(global admin topic)' }
	};
	var FILTERS = [['all', 'All'], ['player', 'Players'], ['officer', 'Officers'], ['admin', 'Admins']];
	/* Role start paths. Ids that are missing from ORKDOC_DATA are skipped at render. */
	var PATHS = [
		{ key: 'player', title: 'I play', icon: 'fas fa-user', filter: 'player',
		  desc: 'Your profile, attendance and credits, awards and events.',
		  ids: ['welcome', 'navigation', 'viewing-profile', 'editing-profile', 'how-attendance-works', 'award-recommendations', 'rsvp-attendance'] },
		{ key: 'officer', title: 'I run a park or kingdom', icon: 'fas fa-crown', filter: 'officer',
		  desc: 'Attendance entry, awards and court, events, and park or kingdom settings.',
		  ids: ['managing-park', 'park-attendance', 'kingdom-admin', 'giving-awards', 'court-planner', 'recommendations-manager', 'creating-events'] },
		{ key: 'admin', title: 'I\u2019m a global admin', icon: 'fas fa-user-shield', filter: 'admin',
		  desc: 'Player records, permissions, merges and the audit log.',
		  ids: ['admin-dashboard', 'player-admin', 'permissions', 'player-merge', 'audit-log', 'admin-guide'] }
	];
	var CALLOUT = {
		tip:     { label: 'Tip',          icon: 'fas fa-lightbulb' },
		note:    { label: 'Note',         icon: 'fas fa-info-circle' },
		warning: { label: 'Warning',      icon: 'fas fa-exclamation-triangle' },
		officer: { label: 'For officers', icon: 'fas fa-crown' }
	};
	var STOP = {};
	('a an the to of in on for and or how do does did i my me is are am can what where when why with it its your you be by at '
		+ 'from this that as into about use using want need get') .split(' ').forEach(function(w) { STOP[w] = 1; });
	/* Query-word synonyms: each alternative may satisfy the word (at reduced weight). */
	var SYN = {
		login: ['log in', 'sign in', 'logging'], logon: ['log in', 'sign in'], signin: ['sign in', 'log in', 'sign-in'],
		log: ['log in', 'login', 'logging'], sign: ['sign in', 'sign-in'],
		password: ['forgot', 'reset'], forgot: ['password'], reset: ['password', 'forgot'], username: ['user name', 'login'],
		rec: ['recommendation', 'recommend'], recs: ['recommendation', 'recommend'], recommend: ['recommendation'],
		nominate: ['recommend', 'recommendation'], nomination: ['recommendation'],
		merge: ['duplicate', 'combine'], duplicate: ['merge'], combine: ['merge'],
		move: ['transfer', 'claim'], transfer: ['move', 'claim'],
		credit: ['attendance'], credits: ['attendance'], attendance: ['credit', 'sign-in'],
		knight: ['knighthood', 'belt', 'circle of knights'], knighthood: ['knight', 'belt'], belt: ['knight', 'peerage', 'beltline'],
		peerage: ['knight', 'master', 'belt'],
		heraldry: ['image', 'photo', 'picture', 'avatar'], photo: ['heraldry', 'image', 'picture'], picture: ['heraldry', 'image', 'photo'],
		avatar: ['heraldry', 'image', 'photo'], image: ['heraldry', 'photo', 'picture'],
		monarch: ['crown', 'king', 'queen', 'monarchy', 'regent'], king: ['monarch', 'crown'], queen: ['monarch', 'crown'],
		regent: ['monarch', 'officer'],
		officer: ['authorization', 'permission', 'office'], permission: ['authorization', 'officer', 'access'],
		access: ['permission', 'authorization'], authorization: ['permission', 'officer'],
		admin: ['administrator', 'administration'], administrator: ['admin'],
		court: ['court planner', 'ceremony'], ceremony: ['court'],
		tournament: ['bracket', 'bout'], bracket: ['tournament'],
		unit: ['company', 'household', 'freehold'], company: ['unit', 'household'], household: ['unit', 'company'],
		park: ['chapter', 'shire', 'barony', 'duchy'], chapter: ['park'], shire: ['park'], barony: ['park'],
		kingdom: ['principality'], principality: ['kingdom'],
		'class': ['level', 'archetype'], level: ['class'],
		dark: ['dark mode', 'theme'], theme: ['dark mode'], night: ['dark mode'],
		font: ['dyslexia', 'lexend', 'typeface'], dyslexia: ['font', 'lexend'],
		scroll: ['scrollery', 'print'], scrolls: ['scrollery', 'print'], print: ['scroll', 'printing'],
		survey: ['poll', 'questionnaire'], poll: ['survey'],
		vote: ['voting', 'eligibility'], voting: ['vote', 'eligibility'], eligible: ['eligibility', 'voting'],
		qual: ['qualification', 'test'], quiz: ['qualification', 'test'], test: ['qualification', 'qualtest'],
		reeve: ['qualification'], corpora: ['qualification'],
		'delete': ['remove', 'retire'], remove: ['delete'],
		email: ['e-mail', 'mail'],
		dues: ['paid', 'payment'], paid: ['dues'], waiver: ['dues'],
		event: ['gathering', 'feast', 'quest'], feast: ['event'], rsvp: ['attending', 'going'],
		stats: ['statistics', 'report'], statistics: ['stats', 'report'],
		qr: ['qr code', 'sign-in link'], weather: ['forecast'], forecast: ['weather'],
		name: ['persona', 'display name'], persona: ['name', 'display name']
	};

	var KEY_LAST = 'orkdoc.last', KEY_RECENT = 'orkdoc.recent', KEY_FILTER = 'orkdoc.filter';
	function ssGet(k) { try { var v = window.sessionStorage.getItem(k); return v ? JSON.parse(v) : null; } catch (e) { return null; } }
	function ssSet(k, v) { try { window.sessionStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* storage off */ } }

	var S = {
		isOpen: false, view: 'welcome', article: null, anchor: null, query: '', filter: 'all',
		expanded: {}, adminOpen: false, opener: null, depth: 0, closing: false, closeTimer: null,
		notice: '', prevOverflow: ''
	};
	(function() { var f = ssGet(KEY_FILTER); if (f === 'all' || AUD[f]) S.filter = f; })();

	/* Content file (ORKDOC_DATA + ORKDOC_TASKS), versioned by mtime like the theme's other static assets. */
	var CONTENT_SRC = '<?=HTTP_TEMPLATE;?>default/script/orkdoc-data.js?v=<?=filemtime(DIR_TEMPLATE . 'default/script/orkdoc-data.js')?>';
	/* Lazy-load state: ready (content present), el (script tag in flight), pending (deferred open), shown (loading overlay up). */
	var _ld = { ready: false, el: null, failed: false, pending: null, shown: false, opener: null, prevOverflow: '', timer: null };

	/* ---------- Small helpers ---------- */
	function esc(s) {
		return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}
	function escRe(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
	var _dec = document.createElement('textarea');
	function plain(html) { _dec.innerHTML = String(html || '').replace(/<[^>]*>/g, ' '); return _dec.value.replace(/\s+/g, ' ').trim(); }
	function fold(s) { s = String(s || '').toLowerCase(); return s.normalize ? s.normalize('NFD').replace(/[\u0300-\u036f]/g, '') : s; }
	function words(s) { return fold(s).split(/[^a-z0-9]+/).filter(Boolean); }
	function slug(text) { return fold(text).replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'section'; }
	function uniq(a) { var seen = {}, out = []; a.forEach(function(x) { if (!seen[x]) { seen[x] = 1; out.push(x); } }); return out; }
	function each(list, fn) { Array.prototype.forEach.call(list, fn); }
	function href(id, anchor) {
		return '#help' + (id ? '/' + encodeURIComponent(id) + (anchor ? '/' + encodeURIComponent(anchor) : '') : '');
	}
	function baseUrl() { return location.pathname + location.search; }
	function absLink(id, anchor) { return location.origin + baseUrl() + href(id, anchor); }
	function parseHash(h) {
		var m = /^#help(?:\/([^\/?#]*))?(?:\/([^\/?#]*))?\/?$/.exec(h || '');
		if (!m) return null;
		var d = function(x) { if (!x) return null; try { return decodeURIComponent(x); } catch (e) { return x; } };
		return { id: d(m[1]), anchor: d(m[2]) };
	}
	var _mq = window.matchMedia ? window.matchMedia('(max-width: 768px)') : null;
	var _coarse = window.matchMedia ? window.matchMedia('(hover: none) and (pointer: coarse)') : null;
	function isMobile() { return !!(_mq && _mq.matches); }
	function isTouch() { return isMobile() || !!(_coarse && _coarse.matches); }

	/* ---------- Index over ORKDOC_DATA (rebuilt if the object is replaced) ---------- */
	var _ix = null, _ixSrc = null;
	function audOf(a, s) {
		if (a.audience && AUD[a.audience]) return a.audience;
		if (a.officer) return 'officer';
		if (s && s.audience && AUD[s.audience]) return s.audience;
		return 'player';
	}
	function ix() {
		if (typeof ORKDOC_DATA === 'undefined' || !ORKDOC_DATA || !ORKDOC_DATA.sections) return { list: [], map: {}, sections: [] };
		if (_ix && _ixSrc === ORKDOC_DATA) return _ix;
		var list = [], map = {};
		ORKDOC_DATA.sections.forEach(function(s) {
			(s.articles || []).forEach(function(a) {
				if (!a || !a.id || map[a.id]) return;
				var e = { id: a.id, a: a, s: s, aud: audOf(a, s), n: list.length };
				list.push(e); map[a.id] = e;
			});
		});
		_ix = { list: list, map: map, sections: ORKDOC_DATA.sections };
		_ixSrc = ORKDOC_DATA;
		_reCache = {}; _sCache = {};
		return _ix;
	}
	function entry(id) { return id ? (ix().map[id] || null) : null; }
	function passes(e) { return S.filter === 'all' || e.aud === S.filter; }
	function sectionEntries(s) { return (s.articles || []).map(function(a) { return entry(a && a.id); }).filter(function(e) { return e && e.s === s; }); }
	function secAud(s) {
		var es = sectionEntries(s);
		if (es.length && es.every(function(e) { return e.aud === 'admin'; })) return 'admin';
		if (s.officer || (es.length && es.every(function(e) { return e.aud !== 'player'; }))) return 'officer';
		return (s.audience && AUD[s.audience]) ? s.audience : 'player';
	}
	function getTasks() {
		var t = (typeof ORKDOC_TASKS !== 'undefined' && ORKDOC_TASKS && ORKDOC_TASKS.length) ? ORKDOC_TASKS : [];
		return t.filter(function(x) { return x && x.label && entry(x.article); });
	}
	function taskAud(t) { return AUD[t.audience] ? t.audience : entry(t.article).aud; }

	/* ---------- Search v2: tokenized AND, prefix stems, synonyms, ranked ---------- */
	function stem(w) {
		if (w.length <= 3) return w;
		var o = w;
		if (/ies$/.test(w) && w.length > 4) return w.slice(0, -3) + 'y';
		if (/(ss|us|is)$/.test(w)) return w;
		if (/(sses|xes|ches|shes)$/.test(w)) w = w.slice(0, -2);
		else if (/ing$/.test(w) && w.length > 5) w = w.slice(0, -3);
		else if (/ed$/.test(w) && w.length > 4) w = w.slice(0, -2);
		else if (/s$/.test(w)) w = w.slice(0, -1);
		if (w !== o && /([^aeiouls])\1$/.test(w)) w = w.slice(0, -1);
		if (/e$/.test(w) && w.length > 4) w = w.slice(0, -1);
		return w.length >= 3 ? w : o;
	}
	function prep(e) {
		if (e.prep) return e.prep;
		var body = e.a.body || '', heads = [];
		body.replace(/<h[23][^>]*>([\s\S]*?)<\/h[23]>/gi, function(m, h) { heads.push(plain(h)); return m; });
		var text = plain(body.replace(/^\s*<h2[^>]*>[\s\S]*?<\/h2>/i, ''));  /* snippets skip the restated title */
		var kw =e.a.keywords ? [].concat(e.a.keywords).join(' ') : '';
		var p = { title: fold(e.a.title), heads: fold(heads.join(' | ')), text: text, low: fold(text + ' ' + kw), sec: fold(e.s.title) };
		p.tw = uniq(words(p.title)); p.hw = uniq(words(p.heads)); p.sw = uniq(words(p.sec)); p.bw = uniq(words(p.low));
		e.prep = p;
		return p;
	}
	function parseQuery(q) {
		var toks = words(q), keep = toks.filter(function(w) { return !STOP[w]; });
		if (keep.length) toks = keep;
		return uniq(toks).map(function(t) {
			var raw = [t].concat(SYN[t] || SYN[t.replace(/s$/, '')] || []);
			return uniq(raw).map(function(r, i) {
				var ws = words(r);
				return { raw: fold(r), phrase: ws.length > 1, st: ws.length === 1 ? stem(ws[0]) : '', w: i === 0 ? 1 : 0.7 };
			});
		});
	}
	function hasWord(list, al) {
		var st = al.st, exact = st.length < 3, i;
		for (i = 0; i < list.length; i++) { if (exact ? list[i] === st : list[i].lastIndexOf(st, 0) === 0) return true; }
		return false;
	}
	function countIn(low, al) {
		var re = al.phrase ? new RegExp(escRe(al.raw), 'g') : new RegExp('\\b' + escRe(al.st) + (al.st.length < 3 ? '\\b' : ''), 'g');
		var m = low.match(re);
		return m ? m.length : 0;
	}
	function altScore(p, al) {
		var sc = 0;
		if (al.phrase) {
			if (p.title.indexOf(al.raw) !== -1) sc += 10;
			if (p.heads.indexOf(al.raw) !== -1) sc += 4;
			if (p.sec.indexOf(al.raw) !== -1) sc += 2;
			if (p.low.indexOf(al.raw) !== -1) sc += 1 + Math.min(countIn(p.low, al), 6) * 0.5;
			return sc;
		}
		if (hasWord(p.tw, al)) sc += 10;
		if (hasWord(p.hw, al)) sc += 4;
		if (hasWord(p.sw, al)) sc += 2;
		if (hasWord(p.bw, al)) sc += 1 + Math.min(countIn(p.low, al), 6) * 0.5;
		return sc;
	}
	var _sCache = {};
	function search(q, any) {
		ix();
		var key = (any ? '1:' : '0:') + q;
		if (_sCache[key]) return _sCache[key];
		var groups = parseQuery(q), full = fold(q).trim(), out = [];
		if (groups.length) {
			ix().list.forEach(function(e) {
				var p = prep(e), total = 0, hit = 0;
				groups.forEach(function(g) {
					var best = 0;
					g.forEach(function(al) { var s = altScore(p, al) * al.w; if (s > best) best = s; });
					if (best > 0) hit++;
					total += best;
				});
				if (any ? hit === 0 : hit < groups.length) return;
				if (p.title === full) total += 20;
				else if (groups.length > 1 && full.length > 3) {
					if (p.title.indexOf(full) !== -1) total += 15;
					else if (p.low.indexOf(full) !== -1) total += 5;
				}
				out.push({ e: e, score: total + hit * 2 });
			});
			out.sort(function(x, y) { return (y.score - x.score) || (x.e.n - y.e.n); });
		}
		_sCache[key] = out;
		return out;
	}
	var _reCache = {};
	function hlRe(q) {
		if (!q) return null;
		if (_reCache[q] !== undefined) return _reCache[q];
		var parts = [];
		parseQuery(q).forEach(function(g) {
			g.forEach(function(al) {
				if (al.phrase) parts.push(escRe(al.raw).replace(/[\s-]+/g, '[\\s-]+'));
				else if (al.st) parts.push('\\b' + escRe(al.st) + (al.st.length < 3 ? '\\b' : '[a-z0-9]*'));
			});
		});
		parts = uniq(parts).sort(function(a, b) { return b.length - a.length; });
		return (_reCache[q] = parts.length ? new RegExp('(?:' + parts.join('|') + ')', 'gi') : null);
	}
	/* Escape raw text, wrapping regex matches in <mark>. */
	function markText(raw, re) {
		raw = String(raw || '');
		if (!re) return esc(raw);
		var out = '', last = 0, m;
		re.lastIndex = 0;
		while ((m = re.exec(raw))) {
			if (!m[0].length) { re.lastIndex++; continue; }
			out += esc(raw.slice(last, m.index)) + '<mark class="orkdoc-mark">' + esc(m[0]) + '</mark>';
			last = m.index + m[0].length;
		}
		return out + esc(raw.slice(last));
	}
	function snippet(p, re) {
		var t = p.text, i = -1, m;
		if (re) { re.lastIndex = 0; m = re.exec(t); if (m) i = m.index; }
		if (i < 0) return esc(t.slice(0, 180)) + (t.length > 180 ? ' \u2026' : '');
		var start = Math.max(0, i - 70), end = Math.min(t.length, i + 170), sp;
		if (start > 0) { sp = t.indexOf(' ', start); if (sp > -1 && sp < i) start = sp + 1; }
		if (end < t.length) { sp = t.lastIndexOf(' ', end); if (sp > i) end = sp; }
		return (start > 0 ? '\u2026 ' : '') + markText(t.slice(start, end), re) + (end < t.length ? ' \u2026' : '');
	}
	function markDom(root, re) {
		if (!re) return null;
		var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, null), nodes = [], first = null;
		while (walker.nextNode()) {
			var n = walker.currentNode, par = n.parentNode;
			if (!n.nodeValue.trim() || (par.closest && par.closest('.orkdoc-dup-title, mark, script, style'))) continue;
			nodes.push(n);
		}
		nodes.forEach(function(n) {
			re.lastIndex = 0;
			if (!re.test(n.nodeValue)) return;
			var span = document.createElement('span'), frag = document.createDocumentFragment();
			span.innerHTML = markText(n.nodeValue, re);
			while (span.firstChild) frag.appendChild(span.firstChild);
			if (!first) first = frag.querySelector('mark');
			n.parentNode.replaceChild(frag, n);
		});
		return first;
	}

	/* ---------- Static DOM additions (markup lives above; enhanced here) ---------- */
	_container.setAttribute('role', 'dialog');
	_container.setAttribute('aria-modal', 'true');
	if (_headTitle) { _headTitle.id = 'orkdoc-dialog-title'; _container.setAttribute('aria-labelledby', 'orkdoc-dialog-title'); }
	if (_headIcon) _headIcon.setAttribute('aria-hidden', 'true');
	function tipButton(btn, label, tip, cls) {
		if (!btn) return;
		btn.removeAttribute('title');
		btn.setAttribute('type', 'button');
		btn.setAttribute('aria-label', label);
		btn.setAttribute('data-tip', tip);
		btn.classList.add(cls);
		each(btn.querySelectorAll('i'), function(i) { i.setAttribute('aria-hidden', 'true'); });
	}
	tipButton(_toggle, 'Show topic list', 'Topics', 'orkdoc-tip-start');
	tipButton(_closeBtn, 'Close documentation', 'Close (Esc)', 'orkdoc-tip-end');
	if (_toggle) { _toggle.setAttribute('aria-controls', 'orkdoc-sidebar'); _toggle.setAttribute('aria-expanded', 'false'); }
	_search.setAttribute('aria-label', 'Search documentation');
	_search.setAttribute('enterkeyhint', 'search');
	_search.parentNode.setAttribute('role', 'search');
	each(_search.parentNode.querySelectorAll('.orkdoc-search-icon'), function(i) { i.setAttribute('aria-hidden', 'true'); });
	_nav.setAttribute('role', 'navigation');
	_nav.setAttribute('aria-label', 'Documentation topics');

	var _filter = document.createElement('div');
	_filter.className = 'orkdoc-filter';
	_filter.setAttribute('role', 'group');
	_filter.setAttribute('aria-labelledby', 'orkdoc-filter-label');
	_filter.innerHTML = '<span class="orkdoc-filter-label" id="orkdoc-filter-label">Show topics for</span>' +
		FILTERS.map(function(f) {
			return '<button type="button" class="orkdoc-chip-btn" data-filter="' + f[0] + '" aria-pressed="' + (S.filter === f[0]) + '">' + f[1] + '</button>';
		}).join('');
	_sidebar.insertBefore(_filter, _nav);

	var _mbar = document.createElement('div');
	_mbar.className = 'orkdoc-msearch';
	_mbar.setAttribute('role', 'search');
	_mbar.innerHTML = '<span class="orkdoc-search-icon" aria-hidden="true"><i class="fas fa-search"></i></span>' +
		'<input type="text" class="orkdoc-search" id="orkdoc-msearch" placeholder="Search documentation..." autocomplete="off" aria-label="Search documentation" enterkeyhint="search" />';
	var _msearch = _mbar.querySelector('input');
	var _view = document.createElement('div');
	_view.className = 'orkdoc-view';
	_view.id = 'orkdoc-view';
	while (_main.firstChild) _main.removeChild(_main.firstChild);
	_main.appendChild(_mbar);
	_main.appendChild(_view);
	_main.setAttribute('role', 'region');
	_main.setAttribute('aria-label', 'Documentation content');

	var _scrim = document.createElement('div');
	_scrim.className = 'orkdoc-scrim';
	_scrim.setAttribute('aria-hidden', 'true');
	_body.appendChild(_scrim);

	var _live = document.createElement('div');
	_live.className = 'orkdoc-sr';
	_live.setAttribute('role', 'status');
	_live.setAttribute('aria-live', 'polite');
	_container.appendChild(_live);

	var _foot = document.createElement('div');
	_foot.className = 'orkdoc-footer';
	_foot.innerHTML = '<span class="orkdoc-sr">Keyboard shortcuts:</span>' +
		'<span><kbd>/</kbd> Search</span>' +
		'<span><kbd aria-label="Up arrow">&uarr;</kbd><kbd aria-label="Down arrow">&darr;</kbd> Move through lists</span>' +
		'<span><kbd>Enter</kbd> Open</span>' +
		'<span><kbd>[</kbd><kbd>]</kbd> Previous / next article</span>' +
		'<span><kbd>Esc</kbd> Close</span>';
	_container.appendChild(_foot);

	function announce(msg) { _live.textContent = ''; setTimeout(function() { _live.textContent = msg; }, 40); }

	/* ---------- Markup builders ---------- */
	function audMark(aud, extraCls) {
		if (!AUD[aud] || aud === 'player') return '';
		return '<i class="' + AUD[aud].icon + ' orkdoc-aud-icon' + (extraCls ? ' ' + extraCls : '') + '" aria-hidden="true"></i>' +
			'<span class="orkdoc-sr"> ' + AUD[aud].sr + '</span>';
	}
	function chip(aud, long) {
		var A = AUD[aud] || AUD.player;
		return '<span class="orkdoc-chip orkdoc-chip--' + aud + '"><i class="' + A.icon + '" aria-hidden="true"></i>' + esc(long ? A.label : A.chip) + '</span>';
	}
	function sinceChip(v) { return v ? '<span class="orkdoc-chip orkdoc-chip--since"><i class="fas fa-star" aria-hidden="true"></i>New in ' + esc(v) + '</span>' : ''; }
	function docLink(e, anchor, inner, extra) {
		return '<a href="' + href(e.id, anchor) + '" data-doc="' + esc(e.id) + '"' + (anchor ? ' data-anchor="' + esc(anchor) + '"' : '') + (extra || '') + '>' + inner + '</a>';
	}
	function linkItem(e, label, anchor, aud) {
		return '<li>' + docLink(e, anchor, '<span class="orkdoc-ll-label">' + esc(label || e.a.title) + '</span>' + audMark(aud || e.aud)) + '</li>';
	}

	/* ---------- Sidebar nav ---------- */
	function renderNav(focusSel) {
		var q = S.query, re = q ? hlRe(q) : null, matches = null, cur = entry(S.article);
		if (q) { matches = {}; search(q).forEach(function(r) { matches[r.e.id] = 1; }); }
		var normal = '', admin = '', count = 0;
		ix().sections.forEach(function(s) {
			var es = sectionEntries(s).filter(function(e) { return matches ? matches[e.id] : passes(e); });
			if (!es.length) return;
			count += es.length;
			var open = !!q || !!S.expanded[s.id], sa = secAud(s), lid = 'orkdoc-sec-' + slug(s.id);
			var h = '<div class="orkdoc-section" data-section-id="' + esc(s.id) + '">' +
				'<button type="button" class="orkdoc-section-btn' + (cur && cur.s === s ? ' orkdoc-section-active' : '') +
				(open ? ' orkdoc-section-expanded' : '') + '" aria-expanded="' + open + '" aria-controls="' + lid + '" data-section="' + esc(s.id) + '">' +
				'<span class="orkdoc-section-icon" aria-hidden="true"><i class="' + esc(s.icon || 'fas fa-file-alt') + '"></i></span>' +
				'<span class="orkdoc-section-label">' + markText(s.title, re) + '</span>' + audMark(sa, 'orkdoc-section-crown') +
				'<span class="orkdoc-section-chevron" aria-hidden="true"><i class="fas fa-chevron-right"></i></span></button>' +
				'<ul class="orkdoc-article-list' + (open ? ' orkdoc-articles-open' : '') + '" id="' + lid + '"' + (open ? '' : ' hidden') + '>';
			es.forEach(function(e) {
				var on = cur === e;
				h += '<li><a class="orkdoc-article-link' + (on ? ' orkdoc-article-active' : '') + (e.aud !== 'player' ? ' orkdoc-article-officer' : '') +
					'" href="' + href(e.id) + '" data-doc="' + esc(e.id) + '"' + (q ? ' data-hl="1"' : '') + (on ? ' aria-current="page"' : '') + '>' +
					'<span class="orkdoc-article-label">' + markText(e.a.title, re) + '</span>' + audMark(e.aud) + '</a></li>';
			});
			h += '</ul></div>';
			if (!q && S.filter === 'all' && sa === 'admin') admin += h; else normal += h;
		});
		var html = normal;
		if (admin) {
			var aopen = S.adminOpen || !!(cur && cur.aud === 'admin');
			html += '<div class="orkdoc-admin-group"><button type="button" class="orkdoc-section-btn orkdoc-admin-toggle" aria-expanded="' + aopen +
				'" aria-controls="orkdoc-admin-sections" data-admin-toggle="1"><span class="orkdoc-section-icon" aria-hidden="true"><i class="fas fa-user-shield"></i></span>' +
				'<span class="orkdoc-section-label">Global admin topics</span><span class="orkdoc-section-chevron" aria-hidden="true"><i class="fas fa-chevron-right"></i></span></button>' +
				'<div id="orkdoc-admin-sections"' + (aopen ? '' : ' hidden') + '>' + admin + '</div></div>';
		}
		if (!count) html = '<div class="orkdoc-no-results">' + (q ? 'No topics match \u201c' + esc(q) + '\u201d.' : 'No topics for this audience.') + '</div>';
		var st = _nav.scrollTop;
		_nav.innerHTML = html;
		_nav.scrollTop = st;
		if (focusSel) { var f = _nav.querySelector(focusSel); if (f) f.focus(); }
	}

	/* ---------- Views ---------- */
	function setView(html) { _view.innerHTML = html; }
	function focusView() {
		var t = _view.querySelector('[data-autofocus]');
		if (t) { try { t.focus({ preventScroll: true }); } catch (e) { t.focus(); } }
	}

	function renderWelcome() {
		S.view = 'welcome';
		var html = '<div class="orkdoc-welcome">';
		if (S.notice) { html += '<p class="orkdoc-notice" role="status">' + esc(S.notice) + '</p>'; S.notice = ''; }
		html += '<div class="orkdoc-welcome-head"><span class="orkdoc-welcome-icon" aria-hidden="true"><i class="fas fa-book-open"></i></span><div>' +
			'<h1 class="orkdoc-welcome-title" tabindex="-1" data-autofocus="1">How can we help?</h1>' +
			'<p class="orkdoc-welcome-sub">Step-by-step guides to the ORK for players and officers. Search, start from your role, or browse every topic.</p></div></div>';

		var recent = (ssGet(KEY_RECENT) || []).map(function(id) { return entry(id); }).filter(Boolean).slice(0, 6);
		if (recent.length) {
			html += '<section class="orkdoc-wsec" aria-labelledby="orkdoc-recent-h"><h2 class="orkdoc-wsec-title" id="orkdoc-recent-h">Recently viewed</h2><ul class="orkdoc-recent">' +
				recent.map(function(e) { return '<li>' + docLink(e, null, esc(e.a.title)) + '</li>'; }).join('') + '</ul></section>';
		}

		var paths = PATHS.map(function(p) {
			var items = p.ids.map(function(id) { return entry(id); }).filter(Boolean);
			if (!items.length) return '';
			return '<section class="orkdoc-path" aria-labelledby="orkdoc-path-' + p.key + '"><h3 class="orkdoc-path-title" id="orkdoc-path-' + p.key + '">' +
				'<i class="' + p.icon + '" aria-hidden="true"></i>' + esc(p.title) + '</h3><p class="orkdoc-path-desc">' + esc(p.desc) + '</p>' +
				'<ul class="orkdoc-linklist">' + items.map(function(e) { return linkItem(e, null, null, 'player'); }).join('') + '</ul>' +
				'<button type="button" class="orkdoc-path-more" data-filter="' + p.filter + '">List only ' + p.filter + ' topics</button></section>';
		}).join('');
		if (paths) html += '<section class="orkdoc-wsec" aria-labelledby="orkdoc-paths-h"><h2 class="orkdoc-wsec-title" id="orkdoc-paths-h">Start here</h2><div class="orkdoc-paths">' + paths + '</div></section>';

		var tasks = getTasks();
		if (S.filter !== 'all') { var ft = tasks.filter(function(t) { return taskAud(t) === S.filter; }); if (ft.length) tasks = ft; }
		if (tasks.length) {
			html += '<section class="orkdoc-wsec" aria-labelledby="orkdoc-tasks-h"><h2 class="orkdoc-wsec-title" id="orkdoc-tasks-h">Common tasks</h2><ul class="orkdoc-linklist orkdoc-tasks">' +
				tasks.map(function(t) { return linkItem(entry(t.article), t.label, t.anchor, taskAud(t)); }).join('') + '</ul></section>';
		}

		html += '<section class="orkdoc-wsec orkdoc-legend" aria-labelledby="orkdoc-legend-h"><h2 class="orkdoc-wsec-title" id="orkdoc-legend-h">Who each topic is for</h2>' +
			'<p>' + chip('officer') + 'The crown <i class="fas fa-crown" aria-hidden="true"></i> marks topics for officers: monarchs, regents, prime ministers and the other park and kingdom officers who keep records.</p>' +
			'<p>' + chip('admin') + 'The shield <i class="fas fa-user-shield" aria-hidden="true"></i> marks topics for the ORK\u2019s global administrators.</p>' +
			'<p>Topics with neither mark are for every player.</p></section>';

		var browse = '';
		ix().sections.forEach(function(s) {
			var es = sectionEntries(s).filter(passes);
			if (!es.length) return;
			browse += '<h3 class="orkdoc-browse-sec"><i class="' + esc(s.icon || 'fas fa-file-alt') + '" aria-hidden="true"></i>' + esc(s.title) + '</h3>' +
				'<ul class="orkdoc-linklist">' + es.map(function(e) { return linkItem(e); }).join('') + '</ul>';
		});
		if (browse) html += '<section class="orkdoc-wsec orkdoc-browse" aria-labelledby="orkdoc-browse-h"><h2 class="orkdoc-wsec-title" id="orkdoc-browse-h">All topics</h2>' + browse + '</section>';
		setView(html + '</div>');
		_main.scrollTop = 0;
	}

	function resultItem(re, r) {
		var e = r.e;
		return '<li><a class="orkdoc-result" href="' + href(e.id) + '" data-doc="' + esc(e.id) + '" data-hl="1">' +
			'<span class="orkdoc-result-title">' + markText(e.a.title, re) + '</span>' +
			'<span class="orkdoc-result-meta">' + esc(e.s.title) + (e.aud !== 'player' ? ' ' + chip(e.aud) : '') + sinceChip(e.a.since) + '</span>' +
			'<span class="orkdoc-result-snippet">' + snippet(prep(e), re) + '</span></a></li>';
	}
	function renderResults() {
		S.view = 'results';
		var q = S.query, rs = search(q), re = hlRe(q), html = '<div class="orkdoc-results-wrap">';
		if (rs.length) {
			html += '<h1 class="orkdoc-results-title" tabindex="-1" data-autofocus="1">' + rs.length + ' result' + (rs.length === 1 ? '' : 's') + ' for \u201c' + esc(q) + '\u201d</h1>' +
				'<p class="orkdoc-results-sub">Searching every topic, for all audiences.<span class="orkdoc-kbd-hint"> Press <kbd aria-label="Down arrow">&darr;</kbd> to move through results.</span></p>' +
				'<ol class="orkdoc-results">' + rs.slice(0, 50).map(resultItem.bind(null, re)).join('') + '</ol>';
			announce(rs.length + ' result' + (rs.length === 1 ? '' : 's'));
		} else {
			var some = search(q, true);
			html += '<div class="orkdoc-noresult"><h1 class="orkdoc-results-title" tabindex="-1" data-autofocus="1">No results for \u201c' + esc(q) + '\u201d</h1>' +
				'<p>Try fewer or simpler words, such as <em>award</em> instead of <em>giving someone an award</em>, and check the spelling.</p>';
			if (some.length) {
				html += '<h2 class="orkdoc-wsec-title">Topics matching some of your words</h2><ol class="orkdoc-results">' + some.slice(0, 5).map(resultItem.bind(null, re)).join('') + '</ol>';
			} else {
				var tasks = getTasks().slice(0, 6);
				if (tasks.length) html += '<h2 class="orkdoc-wsec-title">Common tasks</h2><ul class="orkdoc-linklist orkdoc-tasks">' +
					tasks.map(function(t) { return linkItem(entry(t.article), t.label, t.anchor, taskAud(t)); }).join('') + '</ul>';
			}
			html += '<div class="orkdoc-help-box"><p><strong>Still stuck?</strong> Volunteers answer ORK questions on Discord, and your park or kingdom officers can help with your records.</p>' +
				'<a class="orkdoc-discord" href="' + DISCORD_URL + '" target="_blank" rel="noopener noreferrer"><i class="fab fa-discord" aria-hidden="true"></i>Ask on the Amtgard ORK Discord<span class="orkdoc-sr"> (opens in a new tab)</span></a></div></div>';
			announce('No results');
		}
		setView(html + '</div>');
		_main.scrollTop = 0;
	}

	function readingOrder(cur) { var l = ix().list, f = l.filter(passes); return (cur && f.indexOf(cur) === -1) ? l : f; }
	function neighbors(e) {
		var l = readingOrder(e), i = l.indexOf(e);
		return { prev: i > 0 ? l[i - 1] : null, next: (i > -1 && i < l.length - 1) ? l[i + 1] : null };
	}
	function sameTitle(a, b) {
		var x = words(a).filter(function(w) { return !STOP[w]; }), y = words(b).filter(function(w) { return !STOP[w]; });
		if (!y.length || !x.length) return false;
		var xs = x.join(' '), ys = y.join(' ');
		if (xs === ys || xs.indexOf(ys) === 0 || ys.indexOf(xs) === 0) return true;
		return y.filter(function(w) { return x.indexOf(w) !== -1; }).length / y.length >= 0.5;
	}
	function findAnchor(anchor) {
		var body = _view.querySelector('.orkdoc-article-body'), hit = null;
		if (body && anchor) each(body.querySelectorAll('[id]'), function(n) { if (!hit && n.id === anchor) hit = n; });
		return hit;
	}

	function renderArticle(e, anchor, hl) {
		S.view = 'article';
		var a = e.a, s = e.s, sep = '<span class="orkdoc-breadcrumb-sep" aria-hidden="true"><i class="fas fa-chevron-right"></i></span>';
		var html = '<nav class="orkdoc-breadcrumb" aria-label="Breadcrumb">' +
			'<a class="orkdoc-breadcrumb-link" href="#help" data-doc="" data-clear="1">Documentation</a>' + sep +
			'<a class="orkdoc-breadcrumb-link" href="#help" data-doc="" data-clear="1" data-expand="' + esc(s.id) + '">' + esc(s.title) + '</a>' + sep +
			'<span class="orkdoc-breadcrumb-current" aria-current="page">' + esc(a.title) + '</span>' +
			'<span class="orkdoc-actions">' +
			'<button type="button" class="orkdoc-action orkdoc-tip-end" data-action="copy" aria-label="Copy a link to this article" data-tip="Copy link"><i class="fas fa-link" aria-hidden="true"></i></button>' +
			'<button type="button" class="orkdoc-action orkdoc-tip-end" data-action="page" aria-label="Open as a page in a new tab" data-tip="Open as page"><i class="fas fa-external-link-alt" aria-hidden="true"></i></button>' +
			'<button type="button" class="orkdoc-action orkdoc-tip-end" data-action="print" aria-label="Print this article" data-tip="Print"><i class="fas fa-print" aria-hidden="true"></i></button>' +
			'</span></nav>';
		html += '<article class="orkdoc-content" aria-labelledby="orkdoc-article-h">' +
			'<h1 class="orkdoc-article-title" id="orkdoc-article-h" tabindex="-1" data-autofocus="1">' + esc(a.title) + '</h1>' +
			'<div class="orkdoc-meta">' + chip(e.aud, true) + sinceChip(a.since) + '</div>' +
			'<div class="orkdoc-toc-slot"></div>' +
			'<div class="orkdoc-article-body">' + (a.body || '') + '</div>';
		var rel = [].concat(a.related || []).map(function(id) { return entry(id); }).filter(function(r) { return r && r !== e; });
		if (rel.length) {
			html += '<aside class="orkdoc-related" aria-labelledby="orkdoc-rel-h"><h2 class="orkdoc-related-title" id="orkdoc-rel-h">Related articles</h2><ul class="orkdoc-linklist">' +
				rel.map(function(r) {
					return '<li>' + docLink(r, null, '<span class="orkdoc-ll-label">' + esc(r.a.title) + '</span>' + audMark(r.aud) + '<span class="orkdoc-ll-sec">' + esc(r.s.title) + '</span>') + '</li>';
				}).join('') + '</ul></aside>';
		}
		var nb = neighbors(e);
		if (nb.prev || nb.next) {
			html += '<nav class="orkdoc-pager" aria-label="Previous and next articles">' +
				(nb.prev ? docLink(nb.prev, null, '<span class="orkdoc-pager-dir"><i class="fas fa-arrow-left" aria-hidden="true"></i> Previous</span><span class="orkdoc-pager-title">' + esc(nb.prev.a.title) + '</span>', ' class="orkdoc-pager-prev" rel="prev"') : '') +
				(nb.next ? docLink(nb.next, null, '<span class="orkdoc-pager-dir">Next <i class="fas fa-arrow-right" aria-hidden="true"></i></span><span class="orkdoc-pager-title">' + esc(nb.next.a.title) + '</span>', ' class="orkdoc-pager-next" rel="next"') : '') +
				'</nav>';
		}
		setView(html + '</article>');
		decorate(e);
		var target = anchor ? findAnchor(anchor) : null;
		var mark = (hl && S.query) ? markDom(_view.querySelector('.orkdoc-article-body'), hlRe(S.query)) : null;
		_main.scrollTop = 0;
		if (target) target.scrollIntoView({ block: 'start' });
		else if (mark) mark.scrollIntoView({ block: 'center' });
	}

	function decorate(e) {
		var body = _view.querySelector('.orkdoc-article-body');
		if (!body) return;
		/* A leading <h2> that repeats the article title */
		var first = body.firstElementChild;
		if (first && first.tagName === 'H2' && sameTitle(first.textContent, e.a.title)) first.classList.add('orkdoc-dup-title');
		/* h3 anchors */
		var used = {}, heads = [];
		each(body.querySelectorAll('h3'), function(h) {
			var id = h.id;
			if (!id || used[id]) { var base = slug(h.textContent), n = 2; id = base; while (used[id]) id = base + '-' + (n++); }
			used[id] = 1; h.id = id; heads.push(h);
		});
		/* Callouts: icon + text label (authors write <strong>Tip:</strong>; add one if missing) */
		each(body.querySelectorAll('blockquote.orkdoc-callout'), function(bq) {
			var m = /orkdoc-callout--(tip|note|warning|officer)/.exec(bq.className), v = m ? m[1] : 'note';
			if (!m) bq.classList.add('orkdoc-callout--note');
			var lead = bq.firstChild;
			while (lead && lead.nodeType === 3 && !lead.nodeValue.trim()) lead = lead.nextSibling;
			var host = (lead && lead.nodeType === 1 && /^(P|DIV)$/.test(lead.tagName)) ? lead : bq;
			var lbl = host === bq ? lead : host.firstChild;
			while (lbl && lbl.nodeType === 3 && !lbl.nodeValue.trim()) lbl = lbl.nextSibling;
			if (lbl && lbl.nodeType === 1 && lbl.tagName === 'STRONG') lbl.classList.add('orkdoc-callout-label');
			else {
				var st = document.createElement('strong');
				st.className = 'orkdoc-callout-label';
				st.textContent = CALLOUT[v].label + ':';
				host.insertBefore(document.createTextNode(' '), host.firstChild);
				host.insertBefore(st, host.firstChild);
			}
			var ic = document.createElement('i');
			ic.className = CALLOUT[v].icon + ' orkdoc-callout-icon';
			ic.setAttribute('aria-hidden', 'true');
			bq.insertBefore(ic, bq.firstChild);
		});
		/* External links open safely; cross-links get real hrefs */
		each(body.querySelectorAll('a[target="_blank"]'), function(l) {
			var r = l.getAttribute('rel') || '';
			if (!/noopener/.test(r)) l.setAttribute('rel', (r + ' noopener noreferrer').trim());
		});
		each(body.querySelectorAll('a.orkdoc-xref[data-doc]'), function(l) {
			if (!l.getAttribute('href')) l.setAttribute('href', href(l.getAttribute('data-doc'), l.getAttribute('data-anchor')));
		});
		/* On this page */
		var slot = _view.querySelector('.orkdoc-toc-slot');
		if (slot && heads.length >= 5) {
			slot.outerHTML = '<nav class="orkdoc-toc" aria-labelledby="orkdoc-toc-h"><h2 class="orkdoc-toc-title" id="orkdoc-toc-h">On this page</h2><ol>' +
				heads.map(function(h) { return '<li>' + docLink(e, h.id, esc(h.textContent)) + '</li>'; }).join('') + '</ol></nav>';
		} else if (slot) slot.parentNode.removeChild(slot);
	}

	/* ---------- Routing + history ---------- */
	function remember(id, anchor) {
		ssSet(KEY_LAST, id ? { a: id, h: anchor || null } : null);
		if (!id) return;
		var r = (ssGet(KEY_RECENT) || []).filter(function(x) { return x !== id; });
		r.unshift(id);
		ssSet(KEY_RECENT, r.slice(0, 8));
	}
	function pushHash(h) {
		var url = baseUrl() + h;
		if (location.hash === h) { history.replaceState({ orkdoc: 1, depth: S.depth }, '', url); return; }
		S.depth++;
		history.pushState({ orkdoc: 1, depth: S.depth }, '', url);
	}
	function replaceHash(h) { history.replaceState({ orkdoc: 1, depth: S.depth }, '', baseUrl() + h); }
	function stripHash() { if (parseHash(location.hash)) history.replaceState(null, '', baseUrl()); }

	/* Render a route. opts: push (history), hl (highlight query terms), focus. */
	function showRoute(id, anchor, opts) {
		opts = opts || {};
		var e = entry(id);
		if (id && !e) S.notice = 'That help article could not be found. It may have been renamed or removed.';
		if (e) {
			S.article = e.id; S.anchor = anchor || null;
			S.expanded[e.s.id] = true;
			if (e.aud === 'admin') S.adminOpen = true;
			renderArticle(e, anchor, opts.hl);
			remember(e.id, anchor);
		} else {
			S.article = null; S.anchor = null;
			if (S.query) renderResults(); else renderWelcome();
			remember(null);
		}
		if (opts.push) pushHash(href(e ? e.id : null, e ? anchor : null));
		renderNav();
		closeDrawer(false);
		if (opts.focus !== false) focusView();
	}
	function initialFocus() {
		if (S.view === 'article' || isTouch()) focusView();
		else _search.focus();
	}
	function openShell() {
		if (S.isOpen) return;
		var ae = document.activeElement;
		S.opener = (ae && ae !== document.body && !_overlay.contains(ae)) ? ae : null;
		_overlay.classList.add('orkdoc-open');
		S.prevOverflow = document.body.style.overflow;
		document.body.style.overflow = 'hidden';
		S.isOpen = true;
		applyInert();
	}
	function finishClose() {
		clearTimeout(S.closeTimer);
		S.closing = false;
		if (!S.isOpen) return;
		closeDrawer(false);
		_overlay.classList.remove('orkdoc-open');
		document.body.style.overflow = S.prevOverflow || '';
		S.isOpen = false;
		S.depth = 0;
		var o = S.opener;
		S.opener = null;
		if (o && o.isConnected && typeof o.focus === 'function') { try { o.focus({ preventScroll: true }); } catch (err) { o.focus(); } }
	}
	function requestClose() {
		if (!S.isOpen || S.closing) return;
		if (S.depth > 0) {
			/* Step back over the entries the modal pushed; popstate finishes the close. */
			S.closing = true;
			S.closeTimer = setTimeout(function() { if (S.closing) { finishClose(); stripHash(); } }, 800);
			history.go(-S.depth);
		} else {
			finishClose();
			stripHash();
		}
	}
	/* In-modal navigation (links, keys, search results). */
	function openTo(id, anchor, opts) {
		opts = opts || {};
		if (!_ld.ready) { whenLoaded(function() { openTo(id, anchor, opts); }); return; }
		if (!S.isOpen) {
			openShell();
			showRoute(id, anchor, { push: true, hl: opts.hl, focus: false });
			initialFocus();
			return;
		}
		var cur = entry(S.article);
		if (S.view === 'article' && cur && id === cur.id && anchor) {
			var t = findAnchor(anchor);
			if (t) { t.scrollIntoView({ block: 'start' }); S.anchor = anchor; replaceHash(href(id, anchor)); remember(id, anchor); return; }
		}
		showRoute(id, anchor, { push: true, hl: opts.hl });
	}

	window.addEventListener('popstate', function onPop(ev) {
		var st = ev.state, p = parseHash(location.hash);
		if (S.closing) { finishClose(); if (p) stripHash(); return; }
		if (!_ld.ready) {
			/* Content not loaded yet: replay against the then-current history entry, or drop the pending open. */
			if (p) whenLoaded(function() { if (parseHash(location.hash)) onPop({ state: history.state }); });
			else if (_ld.shown) cancelLoading(false);
			return;
		}
		if (p) {
			if (st && st.orkdoc) S.depth = st.depth || 0;
			else { S.depth = S.isOpen ? S.depth + 1 : 1; history.replaceState({ orkdoc: 1, depth: S.depth }, '', location.href); }
			var wasOpen = S.isOpen;
			openShell();
			showRoute(p.id, p.anchor, { push: false, focus: wasOpen });
			if (!wasOpen) initialFocus();
		} else if (S.isOpen) {
			S.depth = 0;
			finishClose();
		}
	});

	/* ---------- Drawer (phone width) + inert ---------- */
	function setInert(el, on) { if (on) el.setAttribute('inert', ''); else el.removeAttribute('inert'); }
	function drawerOpen() { return _sidebar.classList.contains('orkdoc-sidebar-open'); }
	function applyInert() {
		var m = isMobile(), o = drawerOpen();
		setInert(_sidebar, m && !o);
		setInert(_main, m && o);
		if (_toggle) _toggle.setAttribute('aria-expanded', String(m && o));
	}
	function openDrawer() {
		_sidebar.classList.add('orkdoc-sidebar-open');
		_body.classList.add('orkdoc-drawer-open');
		applyInert();
		var f = _nav.querySelector('.orkdoc-article-active') || _filter.querySelector('[aria-pressed="true"]');
		if (f) f.focus();
	}
	function closeDrawer(returnFocus) {
		if (drawerOpen()) {
			_sidebar.classList.remove('orkdoc-sidebar-open');
			_body.classList.remove('orkdoc-drawer-open');
			if (returnFocus && _toggle) _toggle.focus();
		}
		applyInert();
	}
	_scrim.addEventListener('click', function() { closeDrawer(true); });
	if (_mq) {
		var onMq = function() { if (!isMobile()) closeDrawer(false); applyInert(); };
		if (_mq.addEventListener) _mq.addEventListener('change', onMq); else if (_mq.addListener) _mq.addListener(onMq);
	}

	/* ---------- Search inputs (sidebar + phone bar stay in sync) ---------- */
	var _timer = null;
	function syncSearch(v, src) { [_search, _msearch].forEach(function(i) { if (i !== src && i.value !== v) i.value = v; }); }
	function activeSearch() { return (isMobile() && !drawerOpen()) ? _msearch : _search; }
	function setQuery(v) {
		var q = String(v || '').trim();
		if (q.length < 2) q = '';
		if (!_ld.ready) return;  /* content not loaded yet: the typed text is re-applied once it is */
		if (q === S.query) return;
		S.query = q;
		if (q) renderResults();
		else {
			var e = entry(S.article);
			if (e) renderArticle(e, null, false); else renderWelcome();
		}
		renderNav();
	}
	function onSearchInput(ev) {
		var v = ev.target.value;
		syncSearch(v, ev.target);
		clearTimeout(_timer);
		_timer = setTimeout(function() { setQuery(v); }, 150);
	}
	[_search, _msearch].forEach(function(inp) {
		inp.addEventListener('input', onSearchInput);
		inp.addEventListener('keydown', function(ev) {
			if (ev.key === 'Enter') {
				ev.preventDefault();
				clearTimeout(_timer);
				setQuery(inp.value);
				var r = S.view === 'results' ? _view.querySelector('.orkdoc-result') : null;
				if (r) openTo(r.getAttribute('data-doc'), null, { hl: true });
			} else if (ev.key === 'ArrowDown') {
				clearTimeout(_timer);
				setQuery(inp.value);
				var list = S.view === 'results' ? _view.querySelector('.orkdoc-results') : (inp === _search ? _nav : _view);
				var items = list ? visibleFocusables(list, 'a[href], button:not([disabled])') : [];
				if (items.length) { ev.preventDefault(); items[0].focus(); }
			}
		});
	});

	/* ---------- Filter ---------- */
	function setFilter(f) {
		if (f !== 'all' && !AUD[f]) return;
		S.filter = f;
		ssSet(KEY_FILTER, f);
		each(_filter.querySelectorAll('[data-filter]'), function(b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-filter') === f)); });
		if (!_ld.ready) return;
		renderNav();
		if (S.view === 'welcome') { var st = _main.scrollTop; renderWelcome(); _main.scrollTop = st; }
		announce(f === 'all' ? 'Showing all topics' : 'Showing ' + FILTERS.filter(function(x) { return x[0] === f; })[0][1].toLowerCase() + ' topics');
	}
	_filter.addEventListener('click', function(ev) {
		var b = ev.target.closest('[data-filter]');
		if (b) setFilter(b.getAttribute('data-filter'));
	});

	/* ---------- Nav accordion ---------- */
	_nav.addEventListener('click', function(ev) {
		var b = ev.target.closest('button');
		if (!b) return;
		if (b.hasAttribute('data-admin-toggle')) {
			S.adminOpen = b.getAttribute('aria-expanded') !== 'true';
			renderNav('[data-admin-toggle]');
			return;
		}
		var id = b.getAttribute('data-section');
		if (!id || S.query) return;
		S.expanded[id] = !S.expanded[id];
		renderNav('[data-section="' + id.replace(/["\\]/g, '\\$&') + '"]');
	});

	/* ---------- View actions: copy link, open as page, print, role-path filter ---------- */
	function exportBody() {
		var body = _view.querySelector('.orkdoc-article-body');
		if (!body) return '';
		var c = body.cloneNode(true);
		each(c.querySelectorAll('mark.orkdoc-mark'), function(m) { m.parentNode.replaceChild(document.createTextNode(m.textContent), m); });
		each(c.querySelectorAll('.orkdoc-dup-title, .orkdoc-callout-icon'), function(n) { n.parentNode.removeChild(n); });
		each(c.querySelectorAll('a[href^="#help"]'), function(l) { l.setAttribute('href', location.origin + baseUrl() + l.getAttribute('href')); l.removeAttribute('data-doc'); });
		return c.innerHTML;
	}
	var PAGE_CSS = 'body{margin:0;background:#fff;color:#2d3748;font:15px/1.7 "Open Sans",Helvetica,Arial,sans-serif}' +
		'main{max-width:760px;margin:0 auto;padding:32px 20px}h1{font-size:26px;line-height:1.25;margin:0 0 20px;padding-bottom:12px;border-bottom:2px solid #e2e8f0}' +
		'h2{font-size:20px;margin:28px 0 10px}h3{font-size:17px;margin:24px 0 8px}p{margin:0 0 14px}ul,ol{padding-left:24px;margin:0 0 14px}li{margin-bottom:6px}' +
		'a{color:#2b6cb0}code{background:#f3f5f8;padding:1px 5px;border-radius:4px;font-size:13px}' +
		'blockquote{margin:0 0 16px;padding:10px 14px;border-left:4px solid #4299e1;background:#ebf8ff;border-radius:0 6px 6px 0}' +
		'.orkdoc-callout--tip{border-left-color:#276749;background:#f0fff4}.orkdoc-callout--warning{border-left-color:#9c4221;background:#fffaf0}' +
		'.orkdoc-callout--officer{border-left-color:#d69e2e;background:#fffff0}' +
		'table{border-collapse:collapse;width:100%;margin:0 0 16px}th,td{border:1px solid #e2e8f0;padding:6px 10px;text-align:left}th{background:#f3f5f8}' +
		'img{max-width:100%;height:auto}.crumb{font-size:12px;color:#4a5568;margin:0 0 6px}.src{margin-top:32px;font-size:12px;color:#4a5568;word-break:break-all}' +
		'button{font:inherit;font-size:13px;font-weight:600;padding:8px 16px;border:0;border-radius:6px;background:#2c5282;color:#fff;cursor:pointer}' +
		'@media print{.noprint{display:none}main{padding:0}a{color:#000}}';
	function openAsPage() {
		var e = entry(S.article);
		if (!e) return;
		var link = absLink(e.id);
		var doc = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' +
			'<title>' + esc(e.a.title) + ' - ORK Documentation</title><style>' + PAGE_CSS + '</style></head><body><main>' +
			'<p class="crumb">ORK Documentation &rsaquo; ' + esc(e.s.title) + '</p><h1>' + esc(e.a.title) + '</h1>' + exportBody() +
			'<p class="src">From the ORK documentation: <a href="' + esc(link) + '">' + esc(link) + '</a></p>' +
			'<p class="noprint"><button type="button" onclick="window.print()">Print this page</button></p></main></body></html>';
		var url = URL.createObjectURL(new Blob([doc], { type: 'text/html' }));
		var w = window.open(url, '_blank');
		setTimeout(function() { URL.revokeObjectURL(url); }, 60000);
		if (!w) announce('The new tab was blocked. Use Print instead.');
	}
	function fillPrint() {
		var e = entry(S.article);
		if (!e || S.view !== 'article') return false;
		var box = document.getElementById('orkdoc-print');
		if (!box) { box = document.createElement('div'); box.id = 'orkdoc-print'; document.body.appendChild(box); }
		box.innerHTML = '<p class="orkdoc-print-crumb">ORK Documentation &rsaquo; ' + esc(e.s.title) + '</p><h1>' + esc(e.a.title) + '</h1>' +
			exportBody() + '<p class="orkdoc-print-src">' + esc(absLink(e.id)) + '</p>';
		document.documentElement.classList.add('orkdoc-printing');
		return true;
	}
	window.addEventListener('beforeprint', function() { if (S.isOpen) fillPrint(); });
	window.addEventListener('afterprint', function() { document.documentElement.classList.remove('orkdoc-printing'); });
	function copyLink(btn) {
		var tip = btn.getAttribute('data-tip');
		var done = function(ok) {
			btn.setAttribute('data-tip', ok ? 'Link copied' : 'Copy failed');
			announce(ok ? 'Link copied' : 'Could not copy. The link is in the address bar.');
			setTimeout(function() { btn.setAttribute('data-tip', tip); }, 2000);
		};
		var url = absLink(S.article, S.anchor);
		if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(url).then(function() { done(true); }, function() { done(false); });
		else done(false);
	}
	_view.addEventListener('click', function(ev) {
		var b = ev.target.closest('button[data-action], button[data-filter]');
		if (!b) return;
		var act = b.getAttribute('data-action');
		if (act === 'retry') loadContent(true);
		else if (act === 'copy') copyLink(b);
		else if (act === 'page') openAsPage();
		else if (act === 'print') { if (fillPrint()) window.print(); }
		else if (b.hasAttribute('data-filter')) {
			setFilter(b.getAttribute('data-filter'));
			if (isMobile()) openDrawer(); else { var c = _filter.querySelector('[aria-pressed="true"]'); if (c) c.focus(); }
		}
	});

	/* ---------- Links anywhere: #help hrefs, .orkdoc-xref, data-doc inside the modal ---------- */
	document.addEventListener('click', function(ev) {
		if (ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
		var t = ev.target;
		if (!t || !t.closest) return;
		var a = t.closest('a[href^="#help"], a.orkdoc-xref');
		if (!a && _overlay.contains(t)) a = t.closest('a[data-doc]');
		if (!a) return;
		var p = parseHash(a.getAttribute('href') || '');
		var id = a.hasAttribute('data-doc') ? a.getAttribute('data-doc') : (p ? p.id : null);
		var anchor = a.hasAttribute('data-anchor') ? a.getAttribute('data-anchor') : (p ? p.anchor : null);
		if (!p && !a.hasAttribute('data-doc')) return;
		ev.preventDefault();
		if (a.hasAttribute('data-clear') && S.query) { S.query = ''; syncSearch(''); }
		var exp = a.getAttribute('data-expand');
		if (exp) S.expanded[exp] = true;
		openTo(id || null, anchor || null, { hl: a.hasAttribute('data-hl') });
		if (exp && !isMobile()) {
			var sb = _nav.querySelector('[data-section="' + exp.replace(/["\\]/g, '\\$&') + '"]');
			if (sb) sb.scrollIntoView({ block: 'nearest' });
		}
	});

	/* ---------- Keyboard: Esc, focus trap, /, [ ], arrows ---------- */
	var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select, textarea, [tabindex]:not([tabindex="-1"])';
	function visibleFocusables(root, sel) {
		return Array.prototype.filter.call(root.querySelectorAll(sel), function(el) {
			if (el.closest('[inert]') || el.closest('[hidden]') || !el.getClientRects().length) return false;
			return getComputedStyle(el).visibility !== 'hidden';
		});
	}
	function trap(ev) {
		var f = visibleFocusables(_container, FOCUSABLE);
		if (!f.length) { ev.preventDefault(); return; }
		var first = f[0], last = f[f.length - 1], a = document.activeElement;
		if (ev.shiftKey && (a === first || !_container.contains(a))) { ev.preventDefault(); last.focus(); }
		else if (!ev.shiftKey && (a === last || !_container.contains(a))) { ev.preventDefault(); first.focus(); }
	}
	var GROUPS = '.orkdoc-results, .orkdoc-nav, .orkdoc-toc, .orkdoc-linklist, .orkdoc-recent, .orkdoc-pager, .orkdoc-filter, .orkdoc-actions';
	function moveInList(t, dir) {
		var g = t.closest && t.closest(GROUPS);
		if (!g || !_overlay.contains(g)) return false;
		var items = visibleFocusables(g, 'a[href], button:not([disabled])'), i = items.indexOf(t);
		if (i === -1) return false;
		var n = i + dir;
		if (n < 0) { if (g === _nav || g.classList.contains('orkdoc-results')) activeSearch().focus(); return true; }
		if (n < items.length) items[n].focus();
		return true;
	}
	document.addEventListener('keydown', function(ev) {
		if (!S.isOpen) {
			if (_ld.shown) {
				if (ev.key === 'Escape') { ev.preventDefault(); cancelLoading(true); }
				else if (ev.key === 'Tab') trap(ev);
			}
			return;
		}
		var t = ev.target, isSearch = (t === _search || t === _msearch);
		var typing = t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable);
		if (ev.key === 'Escape') {
			ev.preventDefault();
			if (isSearch && t.value) { t.value = ''; syncSearch(''); clearTimeout(_timer); setQuery(''); return; }
			if (drawerOpen()) { closeDrawer(true); return; }
			requestClose();
			return;
		}
		if (ev.key === 'Tab') { trap(ev); return; }
		if (typing || ev.altKey || ev.ctrlKey || ev.metaKey) return;
		if (ev.key === '/') { ev.preventDefault(); var s = activeSearch(); s.focus(); s.select(); return; }
		if (ev.key === '[' || ev.key === ']') {
			var e = entry(S.article);
			if (S.view === 'article' && e) {
				var nb = neighbors(e), to = ev.key === '[' ? nb.prev : nb.next;
				if (to) { ev.preventDefault(); openTo(to.id, null, {}); }
			}
			return;
		}
		if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') { if (moveInList(t, ev.key === 'ArrowDown' ? 1 : -1)) ev.preventDefault(); }
	});

	/* ---------- Lazy content: ORKDOC_DATA / ORKDOC_TASKS live in script/orkdoc-data.js ----------
	   Every entry point (orkDocOpen, #help links, deep link on load, popstate) goes through
	   whenLoaded(). Until the file arrives the overlay shows a loading state without the modal
	   being "open" (S.isOpen stays false), so the deferred call then runs as a normal fresh open.
	   Only the latest request is kept. */
	function hasData() { return typeof ORKDOC_DATA !== 'undefined' && !!ORKDOC_DATA && !!ORKDOC_DATA.sections; }
	function whenLoaded(fn) {
		if (hasData()) { _ld.ready = true; fn(); return; }
		_ld.pending = fn;
		showLoading();
		loadContent(false);
	}
	function loadContent(retry) {
		if (hasData()) { onContent(); return; }
		if (!_ld.el) _ld.failed = false;
		if (_ld.shown) renderLoading(retry);
		if (_ld.el) return;  /* already in flight */
		var s = document.createElement('script');
		s.src = CONTENT_SRC;
		s.async = true;
		s.onload = function() { _ld.el = null; if (hasData()) onContent(); else onLoadFail(); };
		s.onerror = function() { _ld.el = null; if (s.parentNode) s.parentNode.removeChild(s); onLoadFail(); };
		_ld.el = s;
		document.head.appendChild(s);
	}
	function onLoadFail() { _ld.failed = true; if (_ld.shown) renderLoadError(); }
	function onContent() {
		_ld.ready = true;
		var fn = _ld.pending;
		_ld.pending = null;
		if (!fn) return;
		var typed = String((isMobile() ? _msearch.value : _search.value) || _search.value || _msearch.value || '').trim();
		hideLoading();
		fn();
		if (typed.length >= 2 && S.isOpen) { syncSearch(typed); setQuery(typed); activeSearch().focus(); }
	}
	function showLoading() {
		if (S.isOpen || _ld.shown) return;
		var ae = document.activeElement;
		_ld.opener = (ae && ae !== document.body && !_overlay.contains(ae)) ? ae : null;
		_ld.prevOverflow = document.body.style.overflow;
		_overlay.classList.add('orkdoc-open');
		document.body.style.overflow = 'hidden';
		_ld.shown = true;  /* loadContent() paints the loading state */
	}
	/* Undo showLoading. Focus goes back to the opener so the real openShell() records it. */
	function hideLoading() {
		clearTimeout(_ld.timer);
		if (!_ld.shown) return;
		_ld.shown = false;
		setView('');
		_overlay.classList.remove('orkdoc-open');
		document.body.style.overflow = _ld.prevOverflow || '';
		var o = _ld.opener;
		_ld.opener = null;
		if (o && o.isConnected && typeof o.focus === 'function') { try { o.focus({ preventScroll: true }); } catch (err) { o.focus(); } }
		else if (_overlay.contains(document.activeElement)) document.activeElement.blur();
	}
	function cancelLoading(strip) {
		_ld.pending = null;
		hideLoading();
		if (strip) stripHash();
	}
	/* The text waits a beat so a cached file opens without a flash of "Loading". */
	function renderLoading(now) {
		clearTimeout(_ld.timer);
		var paint = function() {
			if (!_ld.shown || _ld.failed) return;
			setView('<div class="orkdoc-loading" role="status" tabindex="-1"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i>Loading documentation&hellip;</div>');
			var el = _view.querySelector('.orkdoc-loading');
			if (el && !_view.contains(document.activeElement)) el.focus({ preventScroll: true });
		};
		setView('');
		if (_closeBtn && !_container.contains(document.activeElement)) _closeBtn.focus({ preventScroll: true });
		if (now) paint(); else _ld.timer = setTimeout(paint, 250);
	}
	function renderLoadError() {
		clearTimeout(_ld.timer);
		setView('<div class="orkdoc-results-wrap orkdoc-noresult" role="alert">' +
			'<h1 class="orkdoc-results-title" tabindex="-1">The documentation could not be loaded</h1>' +
			'<p>Something interrupted the download. Check your connection, then try again.</p>' +
			'<div class="orkdoc-loaderr-actions"><button type="button" class="orkdoc-retry" data-action="retry"><i class="fas fa-redo" aria-hidden="true"></i> Try again</button></div>' +
			'<div class="orkdoc-help-box"><p><strong>Still not loading?</strong> Let the volunteers on Discord know which page you were on.</p>' +
			'<a class="orkdoc-discord" href="' + DISCORD_URL + '" target="_blank" rel="noopener noreferrer"><i class="fab fa-discord" aria-hidden="true"></i>Ask on the Amtgard ORK Discord<span class="orkdoc-sr"> (opens in a new tab)</span></a></div></div>');
		var h = _view.querySelector('.orkdoc-results-title');
		if (h) h.focus({ preventScroll: true });
	}
	/* Prefetch: right away for a #help deep link, else on idle unless the connection is slow or Data Saver is on. */
	function prefetchOk() {
		var c = navigator.connection;
		if (!c) return true;
		return !c.saveData && !/2g$/.test(c.effectiveType || '');
	}
	if (parseHash(location.hash)) loadContent(false);
	else {
		var idlePrefetch = function() {
			if (!prefetchOk()) return;
			var go = function() { if (!_ld.ready && !_ld.el) loadContent(false); };
			if (window.requestIdleCallback) window.requestIdleCallback(go, { timeout: 5000 }); else setTimeout(go, 2000);
		};
		if (document.readyState === 'complete') idlePrefetch(); else window.addEventListener('load', idlePrefetch);
	}

	/* ---------- Public API (+ legacy names) ---------- */
	window.orkDocOpen = function(articleId, anchorId) {
		if (!_ld.ready) { whenLoaded(function() { window.orkDocOpen(articleId, anchorId); }); return; }
		var wasOpen = S.isOpen, id = articleId || null, anchor = anchorId || null;
		if (!id) {
			if (wasOpen) { id = S.article; anchor = null; }
			else { var last = ssGet(KEY_LAST); if (last && entry(last.a)) { id = last.a; anchor = last.h || null; } }
		}
		if (!wasOpen) { S.query = ''; syncSearch(''); }
		openShell();
		showRoute(id, anchor, { push: true, focus: wasOpen });
		if (!wasOpen) initialFocus();
	};
	function closeAny() { if (!S.isOpen && _ld.shown) cancelLoading(true); else requestClose(); }
	window.orkDocClose = closeAny;
	window.orkDocToggleSidebar = function() { if (drawerOpen()) closeDrawer(true); else openDrawer(); };
	window.orkDocNavigate = function(sectionId, articleId) { openTo(articleId, null, {}); };
	window.orkDocShowWelcome = function() { openTo(null, null, {}); };
	window.orkDocToggleSection = function(sectionId) { S.expanded[sectionId] = !S.expanded[sectionId]; if (_ld.ready) renderNav(); };
	window.orkDocExpandSection = function(sectionId) { S.expanded[sectionId] = true; openTo(null, null, {}); };

	/* Click on the backdrop (outside the container) closes. */
	_overlay.addEventListener('click', function(ev) { if (ev.target === _overlay) closeAny(); });

	/* ---------- Deep link on load ---------- */
	function boot() {
		var p = parseHash(location.hash);
		if (!p || S.isOpen) return;
		if (!_ld.ready) { whenLoaded(boot); return; }
		S.depth = 0;
		history.replaceState({ orkdoc: 1, depth: 0 }, '', location.href);
		openShell();
		showRoute(p.id, p.anchor, { push: false, focus: false });
		initialFocus();
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
</script>
