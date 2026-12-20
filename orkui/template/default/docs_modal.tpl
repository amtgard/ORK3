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
/* ========== ORK Documentation Data ========== */
var ORKDOC_DATA = {
	sections: [
		{
		  id: 'getting-started',
		  title: 'Getting Started',
		  icon: 'fas fa-rocket',
		  articles: [
		    {
		      id: 'welcome',
		      title: 'Welcome to the ORK',
		      audience: 'player',
		      related: ['logging-in', 'navigation', 'viewing-profile', 'how-attendance-works'],
		      body: '<h2>Welcome to the Online Record Keeper</h2>' +
		        '<p>The <strong>ORK</strong> (Online Record Keeper) is the official record-keeping system for <strong>Amtgard</strong>, an international live-action roleplaying (LARP) organization where players participate in foam-weapon combat, arts and sciences, and community building.</p>' +
		        '<p>The ORK tracks the essential records that make Amtgard work:</p>' +
		        '<ul>' +
		        '<li><strong>Players</strong> &mdash; Every Amtgard participant has a player profile with their persona name, awards, and history</li>' +
		        '<li><strong>Kingdoms &amp; Parks</strong> &mdash; Amtgard is organized into kingdoms (large regional chapters) and parks (local chapters that hold regular game days)</li>' +
		        '<li><strong>Attendance</strong> &mdash; Your attendance at park days and events earns class credits that advance your character</li>' +
		        '<li><strong>Awards</strong> &mdash; Honors given by the monarchy for achievements in combat, arts, service, and more</li>' +
		        '<li><strong>Events</strong> &mdash; Tournaments, feasts, quests, and multi-day gatherings hosted by parks and kingdoms</li>' +
		        '</ul>' +
		        '<h3>What Can You Do on the ORK?</h3>' +
		        '<p>Without logging in, you can browse kingdoms, search for players, and view public profiles. Once you log in, you unlock the full experience:</p>' +
		        '<ul>' +
		        '<li>View and edit your own player profile</li>' +
		        '<li>Recommend players for awards</li>' +
		        '<li>RSVP to upcoming events</li>' +
		        '<li>Access reports like Knights &amp; Masters, Top Parks, and Class Masters</li>' +
		        '<li>Manage your park or kingdom (if you hold an officer position)</li>' +
		        '</ul>' +
		        '<p>A few shareable pages are open to everyone, no login needed: the <strong>Amtgard Week in Review</strong> recap and its <strong>Platform Trends</strong>, <a href="#help/live-attendance" class="orkdoc-xref" data-doc="live-attendance">Live Attendance</a>, and the weekly <a href="#help/weather" class="orkdoc-xref" data-doc="weather">Amtgard Weather</a> page. When you paste a link to an ORK player, park, kingdom, event, or recap page into Discord, Facebook, or a chat app, it unfurls as a preview card with that page\'s name, details, and heraldry or photo.</p>' +
		        '<h3>Keeping Up with Changes</h3>' +
		        '<p>The ORK is updated regularly. The first time you log in after a new release, a <strong>What&rsquo;s New on the ORK?</strong> window lists the highlights. Click <strong>Got it!</strong> to close it, or <strong>See the Full Release Notes</strong> for every change in that release and earlier ones. You can return to the release notes at any time by clicking the <strong>ORK version number</strong> in the footer at the bottom of every page.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> New to Amtgard? Visit <a href="https://play.amtgard.com" target="_blank">play.amtgard.com</a> to find a chapter near you and start playing!</blockquote>'
		    },
		    {
		      id: 'logging-in',
		      title: 'Logging In',
		      audience: 'player',
		      related: ['forgot-password', 'editing-profile', 'navigation'],
		      body: '<h2>Logging In</h2>' +
		        '<p>To access your ORK account, you have two ways to sign in.</p>' +
		        '<h3>Username and Password</h3>' +
		        '<ol>' +
		        '<li><strong>Username</strong> &mdash; On the login page, enter your username. It was set when your account was created and is typically different from your persona name.</li>' +
		        '<li><strong>Password</strong> &mdash; Enter your password.</li>' +
		        '<li><strong>Sign In</strong> &mdash; Click the button to log in.</li>' +
		        '</ol>' +
		        '<h3>Sign in with Amtgard</h3>' +
		        '<p>If your account is linked to the Amtgard identity service, you can click the <strong>Sign in with Amtgard</strong> button instead. This takes you to the Amtgard authentication page, where you log in once and are returned to the ORK automatically.</p>' +
		        '<h3>Linking Your ORK Record to Amtgard Sign-In</h3>' +
		        '<p>To connect an ORK player record to your Amtgard Sign-In account:</p>' +
		        '<ol>' +
		        '<li><strong>Request a code</strong> &mdash; Start from your profile on the Amtgard Sign-In site and ask it to email you a code.</li>' +
		        '<li><strong>Your Amtgard verification code</strong> &mdash; The ORK sends an email with this title to the address on your ORK account.</li>' +
		        '<li><strong>Enter the code</strong> &mdash; Type it back into your Amtgard Sign-In profile, in all capital letters, to finish linking.</li>' +
		        '</ol>' +
		        '<ul>' +
		        '<li>The code expires after <strong>10 minutes</strong>. If it runs out, request a new one.</li>' +
		        '<li>The code only goes to the email address on your ORK account, so keep that address current (see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>).</li>' +
		        '<li>Once the link is made, sign in again with <strong>Sign in with Amtgard</strong> to start a fresh session.</li>' +
		        '</ul>' +
		        '<h3>Signing In on More Than One Device</h3>' +
		        '<p>You can stay signed in on up to <strong>six devices or apps</strong> at once. Signing in on your phone does not sign you out on your laptop. If you sign in on a seventh, the ORK makes room by signing out the session you used least recently.</p>' +
		        '<h3>Log Out and Log Out Everywhere</h3>' +
		        '<p>Click your persona name in the top-right corner of the nav bar to open your account menu:</p>' +
		        '<ul>' +
		        '<li><strong>Log Out</strong> signs out only the browser you are using.</li>' +
		        '<li><strong>Log Out Everywhere</strong> appears only when you are signed in on more than one device. It opens a window listing every active session: the browser or app and device (for example, &ldquo;Chrome on Android&rdquo;), its internet address, and when it was last used. Your current session is marked <strong>(this one)</strong>. Click <strong>Log Out All</strong> to sign out of every session, or <strong>Cancel</strong> to keep them.</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If you used a shared or public computer and forgot to log out, sign in on your own device and use <strong>Log Out Everywhere</strong>. It is also a good way to check whether anything on the list looks unfamiliar.</blockquote>' +
		        '<h3>Password Expiration</h3>' +
		        '<p>For security, ORK passwords expire every <strong>2 years</strong>. When your password expires:</p>' +
		        '<ul>' +
		        '<li>You will not be able to log in until you change it</li>' +
		        '<li>If you are already viewing your profile, you will see a warning banner alerting you that your password has expired or is expiring soon</li>' +
		        '<li>Use the <strong>Forgot your password?</strong> link on the login page to receive a temporary password by email, then log in and set a new one</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Your profile page shows when your password expires under the <strong>Player Details</strong> card. If it is within two weeks, you will see a yellow warning.</blockquote>' +
		        '<h3>Can\'t Get Into Your Account?</h3>' +
		        '<p>If there is no email on your account, or you cannot remember your username, the <strong>Forgot your password?</strong> email cannot help you. Instead, ask an officer at your park to reset your account in person. They can show you a QR code from your player profile; scanning it with your phone lets you set a new password, change your username, and add an email address. See <a href="#help/forgot-password" class="orkdoc-xref" data-doc="forgot-password">Forgot Your Password</a> for the full steps.</p>' +
		        '<h3>Don\'t Have an Account?</h3>' +
		        '<p>You cannot create your own account. Your local park\'s officers will create one for you when you start participating. Reach out to your park officers to get set up.</p>'
		    },
		    {
		      id: 'forgot-password',
		      title: 'Forgot Your Password',
		      audience: 'player',
		      related: ['logging-in', 'editing-profile', 'player-admin'],
		      body: '<h2>Forgot Your Password</h2>' +
		        '<p>If you cannot remember your password or it has expired, you can request a reset from the login page.</p>' +
		        '<h3>How to Reset Your Password</h3>' +
		        '<ol>' +
		        '<li>From the login page, click the <strong>Forgot your password?</strong> link</li>' +
		        '<li>Enter your <strong>Username</strong> and the <strong>Email address</strong> associated with your account</li>' +
		        '<li>Click <strong>Send Reset Email</strong></li>' +
		        '<li>Check your email for a message from the ORK with a temporary password</li>' +
		        '<li>Use the temporary password to log in, then immediately change your password from your profile</li>' +
		        '</ol>' +
		        '<h3>Important Details</h3>' +
		        '<ul>' +
		        '<li>The temporary password is valid for <strong>24 hours</strong> only &mdash; if you do not use it in time, you will need to request another one</li>' +
		        '<li>You must provide both your username and email &mdash; they must match what is on file for your account</li>' +
		        '<li>After logging in with the temporary password, change it right away by editing your profile (click the pencil icon on <strong>Player Details</strong>)</li>' +
		        '</ul>' +
		        '<h3>No Email on File, or Forgot Your Username?</h3>' +
		        '<p>The reset email only works if your username and email match what is on file. If they don\'t, any officer at your park can reset your account <strong>in person</strong> with a QR code:</p>' +
		        '<ol>' +
		        '<li>The officer opens your player profile. In the <strong>Player Details</strong> card, under <strong>Can\'t log in?</strong>, they click <strong>Reset with QR code</strong>. (The same tool is the <strong>Account Helper</strong> button in the Update Account window.)</li>' +
		        '<li>Scan the QR code with your phone. It opens an <strong>Account Recovery</strong> page that names the account it belongs to. If that isn\'t you, tell the officer.</li>' +
		        '<li>Enter a new password twice. You can also change your username here.</li>' +
		        '<li>Enter an email address. One is required, so the regular reset email can reach you next time.</li>' +
		        '<li>Save. You are signed in on that phone right away, and any other sessions on your account are signed out.</li>' +
		        '</ol>' +
		        '<ul>' +
		        '<li>Each code works once and expires after <strong>15 minutes</strong>. The recovery page shows how much time is left.</li>' +
		        '<li>If the code expires, or the officer clicks <strong>Generate new code</strong>, the old code stops working. Ask the officer for a new one.</li>' +
		        '<li>A recovery code does not lift a suspension. If your account is suspended, your new password is saved but you are not signed in.</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Only officers who can already edit your player record can create a recovery code, and they cannot create one for their own account.</blockquote>'
		    },
		    {
		      id: 'navigation',
		      title: 'Navigating the ORK',
		      audience: 'player',
		      related: ['search', 'logging-in', 'dark-mode'],
		      body: '<h2>Navigating the ORK</h2>' +
		        '<p>The ORK navigation bar appears at the bottom of every page. It provides quick access to all major features.</p>' +
		        '<h3>Breadcrumb Navigation (Left Side)</h3>' +
		        '<p>On the left side of the nav bar, you will see breadcrumb links showing where you are &mdash; for example, <strong>Kingdom &raquo; Park &raquo; Player</strong>. Click any breadcrumb to jump back to that page. On mobile, tap the home icon to return to the front page.</p>' +
		        '<h3>Search</h3>' +
		        '<p>Click the <strong>magnifying glass</strong> icon to open the universal search bar. Start typing to search across players, parks, kingdoms, and companies/households. See the <a href="#help/search" class="orkdoc-xref" data-doc="search">Using Search</a> article for more details.</p>' +
		        '<h3>Home Kingdom &amp; Park Links</h3>' +
		        '<p>When you are logged in, you will see quick-link buttons for your home <strong>kingdom</strong> (chess rook icon) and home <strong>park</strong> (tree icon). Click either one to jump directly to that page.</p>' +
		        '<h3>Resources Menu</h3>' +
		        '<p>Click the <strong>book</strong> icon to open the Resources dropdown, which contains:</p>' +
		        '<ul>' +
		        '<li><strong>Amtgard Website</strong> &mdash; The official amtgard.com site</li>' +
		        '<li><strong>Amtgard Wiki</strong> &mdash; Community wiki with rules, history, and more</li>' +
		        '<li><strong>Amtgard ORK Discord</strong> &mdash; Join the community Discord server (shown when you are logged in)</li>' +
		        '<li><strong>Find a Chapter</strong> &mdash; Interactive map at play.amtgard.com</li>' +
		        '<li><strong>ORK Documentation</strong> &mdash; Opens this help system</li>' +
		        '</ul>' +
		        '<h3>Maintenance &amp; Connection Notices</h3>' +
		        '<p>From time to time you may see a <strong>Scheduled Maintenance</strong> notice in the nav bar. Click it to see when the ORK will be briefly unavailable and why. If your device loses its internet connection, an <strong>offline banner</strong> appears at the bottom of the page to let you know &mdash; changes may not save until your connection is restored.</p>' +
		        '<h3>Your Profile Menu</h3>' +
		        '<p>When logged in, your persona name and avatar appear on the far right. Click to open a dropdown with:</p>' +
		        '<ul>' +
		        '<li><strong>View Profile</strong> &mdash; Go to your player profile page</li>' +
		        '<li><strong>ORK Admin</strong> &mdash; Access the admin panel (only visible if you have officer or admin permissions)</li>' +
		        '<li><strong>Log Out</strong> &mdash; Sign out of this browser</li>' +
		        '<li><strong>Log Out Everywhere</strong> &mdash; Sign out of every device at once (only shown when you are signed in on more than one device; see <a href="#help/logging-in" class="orkdoc-xref" data-doc="logging-in">Logging In</a>)</li>' +
		        '</ul>' +
		        '<p>If you are not logged in, you will see a <strong>Login</strong> button instead.</p>' +
		        '<h3>Release Notes</h3>' +
		        '<p>The footer at the bottom of every page shows the current ORK version number. Click it to open the <strong>ORK Release Notes</strong>, which list what changed in each release.</p>'
		    },
		    {
		      id: 'search',
		      title: 'Using Search',
		      audience: 'player',
		      related: ['navigation', 'working-with-tables', 'viewing-profile'],
		      body: '<h2>Using Search</h2>' +
		        '<p>The ORK has a universal search built into the navigation bar that lets you quickly find players, parks, kingdoms, and companies or households.</p>' +
		        '<h3>How to Search</h3>' +
		        '<ol>' +
		        '<li>Click the <strong>magnifying glass</strong> icon in the nav bar</li>' +
		        '<li>Type at least <strong>2 characters</strong> into the search field</li>' +
		        '<li>Results appear automatically in a dropdown, grouped by category: <strong>Players</strong>, <strong>Parks</strong>, <strong>Kingdoms</strong>, and <strong>Companies &amp; Households</strong></li>' +
		        '<li>Click any result to go to that page</li>' +
		        '</ol>' +
		        '<h3>Search Priority</h3>' +
		        '<p>Results from your home kingdom and park are prioritized and appear first. This makes it faster to find people in your local community.</p>' +
		        '<h3>Prefix Scoping</h3>' +
		        '<p>You can narrow your search to a specific kingdom or park using abbreviation prefixes:</p>' +
		        '<ul>' +
		        '<li><strong>KD: search term</strong> &mdash; Replace "KD" with a kingdom abbreviation (e.g., <strong>GE: Aragon</strong>) to search only within that kingdom</li>' +
		        '<li><strong>KD:PK search term</strong> &mdash; Add a park abbreviation after the kingdom (e.g., <strong>GE:CL Aragon</strong>) to search within a specific park of that kingdom</li>' +
		        '</ul>' +
		        '<h3>Full Player Search Page</h3>' +
		        '<p>For a more thorough search that includes inactive players, go to the <strong>Search Players</strong> link on the home page under Reports and Utilities. This opens a dedicated search page with results displayed in a table showing kingdom, park, and player name. Results include both active and inactive players, with inactive and banned players clearly marked.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> You can use the keyboard to navigate search results. Press <strong>Arrow Down</strong> to move into the results, <strong>Arrow Up</strong> to move back, and <strong>Escape</strong> to close the dropdown.</blockquote>'
		    },
		    {
		      id: 'working-with-tables',
		      title: 'Working with Tables',
		      audience: 'player',
		      since: '3.5.5',
		      related: ['profile-sections', 'recommendations-manager', 'reports-overview'],
		      body: '<h2>Working with Tables</h2>' +
		        '<p>Most lists on kingdom, park, and player pages share the same table toolbar, so once you learn one table you know them all.</p>' +
		        '<h3>The Table Toolbar</h3>' +
		        '<ul>' +
		        '<li><strong>Sort</strong> &mdash; Click any column header to sort by that column. Click it again to reverse the order. Action columns (buttons such as edit or delete) do not sort.</li>' +
		        '<li><strong>Show</strong> &mdash; Choose how many rows appear per page: 10, 25, 50, 100, or All. Most tables start at 25.</li>' +
		        '<li><strong>Search&hellip;</strong> &mdash; Type in the search box to filter the table instantly. It matches text in any column.</li>' +
		        '<li><strong>Pages</strong> &mdash; Below the table, a line shows which rows you are seeing out of the total, with page buttons to move through the rest.</li>' +
		        '<li><strong>Export CSV</strong> (or <strong>CSV</strong>) &mdash; Downloads the table as a spreadsheet file you can open in Excel, Google Sheets, or Numbers.</li>' +
		        '</ul>' +
		        '<p>The export matches what you are looking at: your search and sort are applied, but it includes <strong>every matching row</strong>, not only the current page. Button columns are left out.</p>' +
		        '<h3>Where You\'ll Find It</h3>' +
		        '<ul>' +
		        '<li><strong>Kingdom pages</strong> &mdash; The Parks list (in list view) and each principality\'s parks table on the Parks tab; the Recommendations table; and <strong>Show Granted &amp; Dismissed Recommendations</strong>.</li>' +
		        '<li><strong>Park pages</strong> &mdash; The Recommendations table and the granted and dismissed recommendations list.</li>' +
		        '<li><strong>Player profiles</strong> &mdash; The Awards, Titles, Attendance, Class Levels, Bonus Credits, Recommendations, and Notes tables, plus revoked awards and titles where they appear.</li>' +
		        '</ul>' +
		        '<p>The Recommendations tables on kingdom and park pages also keep their own <strong>Print</strong> and <strong>CSV</strong> buttons in the filter bar above the table.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> On a phone, wide tables scroll sideways. Swipe left on the table to see the remaining columns.</blockquote>'
		    }
		  ]
		},
		{
		  id: 'viewer-preferences',
		  title: 'Display & Viewer Preferences',
		  icon: 'fas fa-sliders-h',
		  articles: [
		    {
		      id: 'dark-mode',
		      title: 'Dark Mode',
		      audience: 'player',
		      related: ['accessibility-fonts', 'design-my-profile', 'about-and-milestones'],
		      body: '<h2>Dark Mode</h2>' +
		        '<p>The ORK can be viewed in a bright <strong>light</strong> theme, a low-light <strong>dark</strong> theme, or an <strong>auto</strong> mode that simply follows whatever your device is already set to. Dark mode is easier on the eyes in dim rooms and at night, and it can save battery on some screens.</p>' +
		        '<h3>Where to find it</h3>' +
		        '<p>Look for the small round theme button in the top navigation bar &mdash; it shows a sun, a moon, or a half-filled circle depending on the mode you\'re in. You don\'t need to be logged in to use it.</p>' +
		        '<h3>The three modes</h3>' +
		        '<p>Each click of the button moves you to the next mode in a simple loop:</p>' +
		        '<ul>' +
		        '<li><strong>Auto (half circle):</strong> The ORK matches your device\'s own light-or-dark setting. If your phone or computer switches to dark in the evening, the ORK follows along automatically. This is the starting mode until you pick something else.</li>' +
		        '<li><strong>Dark (moon):</strong> Always shows the dark theme, no matter what your device is set to.</li>' +
		        '<li><strong>Light (sun):</strong> Always shows the bright theme.</li>' +
		        '</ul>' +
		        '<p>So the cycle is <strong>Auto &raquo; Dark &raquo; Light &raquo; Auto</strong>. Just keep clicking until you reach the look you want. Hover over the button to see a label confirming the current mode.</p>' +
		        '<h3>Does my choice stick?</h3>' +
		        '<p>Yes. Once you pick Dark or Light, the ORK remembers it in your browser and keeps using it on this device every time you come back. Choosing Auto clears that saved choice and hands control back to your device\'s setting.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Your theme choice is saved per browser and device, not to your account. If you use the ORK on your phone and your laptop, you can set each one independently &mdash; and you may need to pick your preference again on a new device or after clearing your browser data.</blockquote>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Leaving it on Auto is the most hands-off option &mdash; the ORK will quietly switch to dark in the evening and back to light in the morning if your device does the same.</blockquote>'
		    },
		    {
		      id: 'accessibility-fonts',
		      title: 'Accessibility & Font Preferences',
		      audience: 'player',
		      related: ['dark-mode', 'profile-name-and-colors', 'editing-profile'],
		      body: '<h2>Accessibility &amp; Font Preferences</h2>' +
		        '<p>The ORK lets you adjust the typefaces used across the site to make text easier to read. These settings live on <strong>your own profile</strong>, so they travel with your account wherever you sign in.</p>' +
		        '<h3>The default font</h3>' +
		        '<p>Out of the box, the ORK uses <strong>Open Sans</strong> &mdash; a clean, modern, highly legible typeface chosen specifically because it reads well on screens of every size. Most people won\'t need to change anything; the two preferences below are there if you\'d like a different reading experience.</p>' +
		        '<h3>Where to find these settings</h3>' +
		        '<ol>' +
		        '<li><strong>Player Details</strong> &mdash; Open your own player profile, find this card, and click the pencil (edit) button.</li>' +
		        '<li><strong>Preferences</strong> &mdash; In the window that opens, scroll to this section. There you\'ll find two checkboxes for fonts.</li>' +
		        '<li><strong>Tick and save</strong> &mdash; Tick the one you want and save. The change applies across the whole site for your account.</li>' +
		        '</ol>' +
		        '<h3>Basic Fonts</h3>' +
		        '<p>Some corners of the ORK allow decorative or stylized lettering &mdash; for example, a fancy font for a persona name on a profile header. Turning on <strong>Basic Fonts</strong> overrides those flourishes and shows everything in plain, standard type instead. Choose this if stylistic fonts are hard for you to read or you simply prefer a consistent, no-frills look.</p>' +
		        '<h3>Use Dyslexia-friendly Fonts</h3>' +
		        '<p>Turning on <strong>Use Dyslexia-friendly Fonts</strong> switches the entire site to <strong>Lexend</strong>, a typeface designed to improve reading proficiency for people with reading difficulties such as dyslexia. Like Basic Fonts, it applies everywhere for your account and replaces any decorative fonts.</p>' +
		        '<h3>How these interact with custom name fonts</h3>' +
		        '<p>If you\'ve picked a decorative font for your persona name (see <a href="#help/profile-name-and-colors" class="orkdoc-xref" data-doc="profile-name-and-colors">Your Display Name &amp; Name Font</a>), keep in mind that turning on <strong>either</strong> Basic Fonts or Dyslexia-friendly Fonts will hide that custom font when <em>you</em> are viewing pages &mdash; readability comes first. Other people who haven\'t enabled those preferences will still see your chosen name font normally.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> These font preferences are tied to your account, so they follow you to any device where you log in &mdash; unlike <a href="#help/dark-mode" class="orkdoc-xref" data-doc="dark-mode">Dark Mode</a>, which is saved per browser.</blockquote>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> You can combine a font preference with Dark Mode. For example, Dyslexia-friendly Fonts plus the dark theme gives you a low-glare, high-readability view at the same time.</blockquote>'
		    }
		  ]
		},
		{
		  id: 'player-profiles',
		  title: 'Player Profiles',
		  icon: 'fas fa-user',
		  articles: [
		    {
		      id: 'viewing-profile',
		      title: 'Viewing Your Profile',
		      audience: 'player',
		      related: ['profile-sections', 'editing-profile', 'design-my-profile', 'waivers-dues'],
		      body: '<h2>Viewing Your Profile</h2>' +
		        '<p>Your player profile is the central hub for your Amtgard record. To get there, click your persona name in the top-right corner of the nav bar and choose <strong>View Profile</strong>.</p>' +
		        '<h3>My Amtgard Dashboard</h3>' +
		        '<p>When you view your own profile, the first tab you see is <strong>My Amtgard</strong> &mdash; a personal dashboard designed to give you a quick overview of your Amtgard life.</p>' +
		        '<p>The dashboard includes:</p>' +
		        '<ul>' +
		        '<li><strong>Alerts</strong> &mdash; Important notifications appear at the top, such as overdue dues, missing waiver status, or an expired/expiring password</li>' +
		        '<li><strong>Recent Attendance Sparkline</strong> &mdash; A visual chart showing your attendance over recent months, with green bars for weeks you attended and gray bars for weeks you did not</li>' +
		        '<li><strong>Class Progression</strong> &mdash; Your three most recently played classes with progress bars showing how close you are to the next level (levels 1 through 6)</li>' +
		        '<li><strong>Recent Awards</strong> &mdash; Your most recently received awards</li>' +
		        '<li><strong>Officer Positions</strong> &mdash; Any current officer roles you hold at your park or kingdom</li>' +
		        '<li><strong>Upcoming Events</strong> &mdash; Events you have RSVP\'d to</li>' +
		        '<li><strong>Member Tenure</strong> &mdash; How many years you have been a member, calculated from your oldest attendance record</li>' +
		        '</ul>' +
		        '<h3>Stats Row</h3>' +
		        '<p>Below the profile hero, four stat cards show your total <strong>Attendance</strong>, <strong>Awards</strong>, <strong>Titles</strong>, and <strong>Last Played</strong> class. Click any of these to jump directly to that tab.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The My Amtgard dashboard only appears when viewing your own profile. When viewing another player, the profile opens to the Awards tab instead.</blockquote>'
		    },
		    {
		      id: 'editing-profile',
		      title: 'Editing Your Profile',
		      audience: 'player',
		      related: ['forgot-password', 'profile-name-and-colors', 'heraldry', 'design-my-profile'],
		      body: '<h2>Editing Your Profile</h2>' +
		        '<p>You can update your account details from your profile page. Look for the pencil icon on the <strong>Player Details</strong> card in the sidebar and click it to open the Update Account modal.</p>' +
		        '<h3>Fields You Can Edit</h3>' +
		        '<ul>' +
		        '<li><strong>Given Name</strong> and <strong>Surname</strong> &mdash; Your real name (only visible to you and officers)</li>' +
		        '<li><strong>Persona</strong> &mdash; Your Amtgard character name (required)</li>' +
		        '<li><strong>Email</strong> &mdash; Used for password resets; keep this up to date</li>' +
		        '<li><strong>Username</strong> &mdash; Your login name (required)</li>' +
		        '<li><strong>Password</strong> &mdash; Enter a new password and confirm it to change; leave blank to keep your current password</li>' +
		        '<li><strong>Pronouns</strong> &mdash; Choose from a dropdown of common pronouns, or click <strong>Custom</strong> to build a custom set by selecting subjective, objective, possessive, possessive pronoun, and reflexive forms</li>' +
		        '</ul>' +
		        '<h3>Uploading a Player Photo</h3>' +
		        '<p>Your player photo appears as the circular avatar on your profile. To update it:</p>' +
		        '<ol>' +
		        '<li>Hover over your photo and click the <strong>camera icon</strong> that appears</li>' +
		        '<li>Choose an image file (JPEG, PNG, or GIF, maximum 1 MB &mdash; larger images are automatically resized)</li>' +
		        '<li>Use the crop tool to adjust the framing</li>' +
		        '<li>Click <strong>Upload</strong> to save</li>' +
		        '</ol>' +
		        '<h3>Administrative Fields (Officers Only)</h3>' +
		        '<p>If you are an officer with edit permissions for this player\'s park, you will also see administrative options including <strong>Status</strong> (Visible/Retired), <strong>Waiver</strong> status, and <strong>Park Member Since</strong> date.</p>' +
		        '<h3>Restrict Mundane Name Visibility</h3>' +
		        '<p>You can control whether your real (mundane) name is visible to others by toggling <strong>Restrict Mundane Name Visibility</strong> in the Update Account modal &mdash; this is a self-service setting you manage yourself. When it is on, only kingdom officers and ORK admins can see your mundane name and email, even if the individual visibility toggles in <a href="#help/profile-name-and-colors" class="orkdoc-xref" data-doc="profile-name-and-colors">Your Display Name &amp; Name Font</a> are checked.</p>'
		    },
		    {
		      id: 'design-my-profile',
		      title: 'Customizing Your Profile',
		      audience: 'player',
		      related: ['profile-name-and-colors', 'about-and-milestones', 'heraldry', 'dark-mode'],
		      body: '<h2>Customizing Your Profile with Design My Profile</h2>' +
		        '<p>The <strong>Design My Profile</strong> tool lets you personalize how your player profile looks to everyone who visits it &mdash; your colors, your display name, your photo, your story, and more. It is your profile, so make it feel like home.</p>' +
		        '<h3>Opening the designer</h3>' +
		        '<ol>' +
		        '<li><strong>Design My Profile</strong> &mdash; Go to your own profile and click this button (it has a paint-palette icon) near the top of the page. A window opens with a row of tabs across the top.</li>' +
		        '<li><strong>Pick a tab</strong> &mdash; Make your changes on any of the tabs described below.</li>' +
		        '<li><strong>Save Changes</strong> &mdash; Click it at the bottom when you are done. To leave without saving, click <strong>Cancel</strong>, press Escape, or click outside the window.</li>' +
		        '</ol>' +
		        '<p>Officers and admins who can edit your profile will see the same button labeled <strong>Edit Profile Design</strong>.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Not sure where to start? Try the <strong>Colors</strong> tab first &mdash; the visual change is instant and fun.</blockquote>' +
		        '<h3>The tabs at a glance</h3>' +
		        '<ul>' +
		        '<li><strong>Welcome</strong> &mdash; a friendly overview that points you to the most popular customizations.</li>' +
		        '<li><strong>About</strong> &mdash; write your bio and persona story (both support Markdown), toggle whether your beltline shows, and choose <strong>Show My Feast Preferences</strong> to display your saved diet, restrictions, and allergens on your About tab (off by default &mdash; turn it on only if you\'re comfortable making this public).</li>' +
		        '<li><strong>Colors</strong> &mdash; choose your nameplate colors, gradient, pride flag, and heraldry overlay strength.</li>' +
		        '<li><strong>Name</strong> &mdash; build your display name, add a pronunciation guide, pick a name font, and set persona display privacy.</li>' +
		        '<li><strong>Photo Focus</strong> &mdash; pick the part of your photo that shows in your thumbnail.</li>' +
		        '<li><strong>Milestones</strong> &mdash; choose which life events appear on your timeline and add your own.</li>' +
		        '<li><strong>Icons</strong> &mdash; for Knights, choose which belt icon appears beside your name.</li>' +
		        '</ul>' +
		        '<h3>Colors &amp; nameplate</h3>' +
		        '<p>The Colors tab shows a live preview of your hero header so you can see changes before saving. You can:</p>' +
		        '<ul>' +
		        '<li>Click a <strong>color preset</strong> swatch (Forest Green, Crimson Red, Royal Purple, and more) to set a matching background and accent in one tap.</li>' +
		        '<li>Click a <strong>gradient preset</strong> to give your nameplate a two-color blend.</li>' +
		        '<li>Set a <strong>Primary</strong> color (your hero background) and an <strong>Accent</strong> color (used for links, tab indicators, stat cards, and icons) by hand, either with the color picker or by typing a hex code.</li>' +
		        '<li>Turn on <strong>Enable gradient</strong> and pick a <strong>Secondary</strong> color to blend your own custom gradient.</li>' +
		        '<li>Expand <strong>Amtpride Nameplate</strong> to display a pride flag as your nameplate background. While a pride flag is active it overrides the custom colors; click a preset or <em>Go Back to Previous Color/Gradient</em> to turn it off.</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> ORK ships with a <a href="#help/dark-mode" class="orkdoc-xref" data-doc="dark-mode">dark mode</a>. Your hero background is automatically shifted to a darker tint for dark-mode visitors, but your accent color shows as-is. Pick a medium or saturated accent &mdash; very pale or pastel colors can be hard to read on a dark card.</blockquote>' +
		        '<h3>Heraldry overlay strength</h3>' +
		        '<p>If you have heraldry uploaded, it can show through your hero background. Under <strong>Heraldry Overlay Strength</strong> choose how much of it appears:</p>' +
		        '<ul>' +
		        '<li><strong>Low</strong>, <strong>Medium</strong>, or <strong>High</strong> &mdash; a subtle blurred wash behind your name, increasing in intensity.</li>' +
		        '<li><strong>Vignette</strong> &mdash; your heraldry stays sharp in the center and softly fades toward the edges.</li>' +
		        '</ul>' +
		        '<p>The preview at the top of the Colors tab updates live as you change this, so you can find the look you like.</p>' +
		        '<h3>Photo Focus</h3>' +
		        '<p>On the <strong>Photo Focus</strong> tab, move and resize the circle over your player photo to choose which part is used for your round thumbnail. (You will need a photo uploaded first.)</p>' +
		        '<h3>Milestones &amp; Knight belt icons</h3>' +
		        '<p>The <strong>Milestones</strong> tab lets you choose which automatic life events (first sign-in, reaching Level 6, earning Master, Paragon, Knight, or a title, serving as an officer, and more) appear on your timeline, switch to a compact list, reverse the order, and add your own custom milestones with a date and icon.</p>' +
		        '<p>If you are a Knight, the <strong>Icons</strong> tab lets you choose the belt icon shown next to your name: the generic white belt (the default), your own earned knighthood belt(s) shown oldest first, or no belt at all.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Your About and Story text each have a 10,000-character limit &mdash; plenty of room for a full persona tale. See the <a href="#help/about-and-milestones" class="orkdoc-xref" data-doc="about-and-milestones">About &amp; My Milestones</a> article for writing tips.</blockquote>'
		    },
		    {
		      id: 'profile-name-and-colors',
		      title: 'Your Display Name & Name Font',
		      audience: 'player',
		      related: ['design-my-profile', 'accessibility-fonts', 'editing-profile', 'custom-titles'],
		      body: '<h2>Your Display Name, Pronunciation &amp; Name Font</h2>' +
		        '<p>The <strong>Name</strong> tab inside <strong>Design My Profile</strong> controls how your persona name appears in your profile\'s hero header &mdash; including any titles you\'ve earned, how it\'s pronounced, the font it uses, and which of your details other members can see.</p>' +
		        '<h3>Building your display name</h3>' +
		        '<p>Your name is built from three pieces, with a live preview that updates as you type:</p>' +
		        '<ul>' +
		        '<li><strong>Prefix</strong> &mdash; a title that comes before your name (for example Syr or Lady).</li>' +
		        '<li><strong>Core Name</strong> &mdash; your persona name.</li>' +
		        '<li><strong>Suffix</strong> &mdash; a title or phrase that comes after your name (for example Esquire or &ldquo;the Realmstrider&rdquo;).</li>' +
		        '</ul>' +
		        '<p>The Prefix and Suffix dropdowns are pre-filled with titles you have actually earned in the ORK &mdash; your noble titles, plus <strong>Master</strong> or <strong>Paragon</strong> if you hold those awards. Just pick one from the list.</p>' +
		        '<p>Use the small <strong>comma</strong> button between Core Name and Suffix to add a comma before your suffix &mdash; the difference between &ldquo;Feywild the Brewer&rdquo; and &ldquo;Feywild, Esquire&rdquo;.</p>' +
		        '<h3>Using &ldquo;Other&hellip;&rdquo;</h3>' +
		        '<p>If a title isn\'t in the dropdown, choose <strong>Other&hellip;</strong> and type it in. When you do, a reminder appears: only include name elements you are <em>entitled</em> to use. Claiming a title you have not been granted is not allowed, and officers can take action on profiles that do.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Custom prefixes and suffixes (and your pronunciation guide) are checked for profanity when you save. If something is flagged, you\'ll see a message and can adjust it before saving again.</blockquote>' +
		        '<h3>Pronunciation guide</h3>' +
		        '<p>Add a <strong>Pronunciation Guide</strong> to help others say your persona name correctly &mdash; for example, &ldquo;veh-ree-lah nigh-born&rdquo;. It appears in parentheses beneath your name.</p>' +
		        '<h3>Name font</h3>' +
		        '<p>Pick a decorative <strong>Name Font</strong> for your persona name in the hero header. Each option shows a sample so you can preview the look.</p>' +
		        '<p>One thing to know: if a visitor has turned on a simple or reading-friendly font in their own <a href="#help/accessibility-fonts" class="orkdoc-xref" data-doc="accessibility-fonts">accessibility settings</a>, your decorative font won\'t be shown to them &mdash; they\'ll see your name in their preferred readable typeface instead. This keeps the ORK accessible for everyone.</p>' +
		        '<h3>Persona display privacy</h3>' +
		        '<p>At the bottom of the Name tab you control who can see your personal details:</p>' +
		        '<ul>' +
		        '<li><strong>Show Mundane First Name</strong></li>' +
		        '<li><strong>Show Mundane Last Name</strong></li>' +
		        '<li><strong>Show Email Address</strong></li>' +
		        '</ul>' +
		        '<p>By default these are hidden from the public. Your Monarchy and ORK administrators can always see your real name and email regardless of these settings.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Turning one of these on shares that detail with any logged-in user.</blockquote>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> If you have <strong>Restrict Mundane Name Visibility</strong> turned on in your account settings (see <a href="#help/editing-profile" class="orkdoc-xref" data-doc="editing-profile">Editing Your Profile</a>), these toggles are disabled &mdash; while restricted, only kingdom officers and ORK admins can see your mundane name and email even if the boxes are checked.</blockquote>'
		    },
		    {
		      id: 'about-and-milestones',
		      title: 'About & My Milestones',
		      audience: 'player',
		      related: ['design-my-profile', 'profile-name-and-colors', 'viewing-profile'],
		      body: '<h2>About &amp; My Milestones</h2>' +
		        '<p>The <strong>About tab</strong> on your player profile is your space to tell other Amtgarders who you are &mdash; both your real-world self and your persona. It also hosts <strong>My Milestones</strong>, a personal timeline of meaningful moments from your Amtgard journey.</p>' +
		        '<h3>The About tab</h3>' +
		        '<p>Your About tab can hold two free-form sections:</p>' +
		        '<ul>' +
		        '<li><strong>About [your persona]</strong> &mdash; a friendly introduction. Who you are, where you play, what you love about the game.</li>' +
		        '<li><strong>Your Story</strong> &mdash; your persona\'s in-character background and tale.</li>' +
		        '</ul>' +
		        '<p>Both sections support <strong>Markdown</strong>, so you can add <strong>bold</strong> and <em>italic</em> text, headings, lists, links, and quotes without knowing any HTML. While editing, use the <strong>Write</strong> and <strong>Preview</strong> toggle to see exactly how your text will look before you save. There is a Markdown reference (the small &ldquo;?&rdquo; button) right next to each field if you need a refresher.</p>' +
		        '<p>Each section holds up to <strong>10,000 characters</strong>, which is plenty of room for a thorough introduction and a rich backstory. A live character counter helps you keep track as you write.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Your About sections render in both light and dark mode automatically. If you embed fixed colors, images, or tables via raw HTML, flip the site\'s theme toggle and preview your tab first &mdash; those custom bits may not read well on a dark background.</blockquote>' +
		        '<h3>Editing your About tab</h3>' +
		        '<p>When you are viewing <em>your own</em> profile, a small <strong>pencil button</strong> sits in the top-right corner of the About tab. It is always visible to you &mdash; even if your About sections are still empty &mdash; so you can start writing at any time. Clicking it opens the <strong>Design My Profile</strong> editor, where the About fields, milestone settings, colors, and more all live together.</p>' +
		        '<h3>Quick Add snippets</h3>' +
		        '<p>To help you get started, each About field offers a <strong>Quick Add</strong> button that drops a ready-made template into your text:</p>' +
		        '<ul>' +
		        '<li><strong>Find Me Links</strong> (on the About section) inserts a tidy list of social links &mdash; Facebook, Instagram, Amtwiki, and more &mdash; for you to fill in with your own handles.</li>' +
		        '<li><strong>Signature Quote</strong> (on the Story section) inserts a formatted quote block you can personalize.</li>' +
		        '</ul>' +
		        '<p>Each snippet includes a short reminder to edit the placeholder text before saving, then delete the reminder itself.</p>' +
		        '<h3>Remember: your About tab is public</h3>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Everything in your About sections is visible to the public &mdash; a yellow notice at the top of the About editor says the same. Please keep the content appropriate &mdash; kingdom and park officers can take action on your profile if impermissible content is added.</blockquote>' +
		        '<h3>My Milestones</h3>' +
		        '<p><strong>My Milestones</strong> is a timeline of memorable moments that appears at the bottom of your About tab. ORK fills part of it in for you automatically &mdash; things like your first sign-in, reaching Level 6, earning Master, Paragon, Knight, or a title, becoming or taking an associate, and serving as an officer. You choose which of these types appear using the on/off toggles in the Milestones section of the Design editor.</p>' +
		        '<h3>Adding your own milestones</h3>' +
		        '<p>Beyond the automatic entries, you can add your own <strong>custom milestones</strong> to mark moments that matter to you. In the Milestones section of the Design editor, each custom milestone needs:</p>' +
		        '<ul>' +
		        '<li>A short <strong>description</strong> of what happened (up to 500 characters).</li>' +
		        '<li>A <strong>date</strong>.</li>' +
		        '<li>An <strong>icon</strong>, chosen from a picker of pre-made options &mdash; stars, trophies, crowns, dragons, shields, instruments, paint brushes, and many more &mdash; so each milestone gets a fitting little symbol on your timeline.</li>' +
		        '</ul>' +
		        '<p>Click <strong>Add</strong> and your milestone joins the list right away. You can delete any custom milestone you no longer want from the same list.</p>' +
		        '<h3>Sort order</h3>' +
		        '<p>By default your timeline runs oldest to newest. Turn on <strong>Show newest first</strong> to flip it so your most recent moments appear at the top. The custom milestones list in the editor follows the same order you choose, so what you see while editing matches what visitors see.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Custom milestones are a wonderful way to celebrate meaningful moments in your Amtgard story &mdash; please keep them accurate, especially anything involving awards, titles, and other recognitions. A reminder banner above the list says the same. Descriptions are also screened, and anything containing profanity will be rejected.</blockquote>'
		    },
		    {
		      id: 'profile-sections',
		      title: 'Profile Sections',
		      audience: 'player',
		      related: ['working-with-tables', 'viewing-awards', 'how-attendance-works', 'amtgard-classes'],
		      body: '<h2>Profile Sections</h2>' +
		        '<p>Your player profile is organized into tabs. Each tab contains a sortable table of records.</p>' +
		        '<h3>Awards Tab</h3>' +
		        '<p>Lists every award you have received, with columns for <strong>Award Name</strong>, <strong>Date</strong>, <strong>Rank/Ladder</strong> (the level of the award), <strong>Given By</strong> (who bestowed it), and <strong>Entered By</strong>. Click any column header to sort. If an award is missing the "Given By" information, a red warning icon explains that the record is incomplete.</p>' +
		        '<h3>Titles Tab</h3>' +
		        '<p>Shows titles (like Lord, Lady, Baronet, etc.) and officer roles (like Monarch, Regent, Prime Minister). Titles include the date awarded and who bestowed the title. Officer roles show the position held, the park or kingdom, and the term dates.</p>' +
		        '<h3>Attendance Tab</h3>' +
		        '<p>Your complete attendance history at park days and events. Each row shows the <strong>Date</strong>, <strong>Park</strong>, <strong>Event</strong> (if applicable), <strong>Class</strong> you played, and the number of <strong>Credits</strong> earned. Click column headers to sort by any field. Sign-ins recorded as online show a small wifi icon (hover over it to see &ldquo;Signed in online&rdquo;), and the CSV export includes an <strong>Online</strong> column.</p>' +
		        '<h3>Recommendations Tab</h3>' +
		        '<p>Shows all open award recommendations for this player &mdash; awards that someone has suggested the player should receive. Each recommendation shows the <strong>Award</strong>, suggested <strong>Rank</strong>, the <strong>Recommender</strong>, and any notes they included. Officers can delete recommendations from this tab.</p>' +
		        '<h3>Notes Tab</h3>' +
		        '<p>Private notes attached to this player\'s record, typically used by officers for administrative purposes.</p>' +
		        '<h3>Class Levels Tab</h3>' +
		        '<p>Displays your level in each Amtgard class, calculated from attendance credits. The table shows the class name, total credits earned, reconciled credits (imported from older records), and your computed level (1 through 6). Classes where you have earned the Paragon award are specially marked.</p>' +
		        '<p>A badge next to the class name shows where you stand:</p>' +
		        '<ul>' +
		        '<li><strong>Soon to Level!</strong> &mdash; You are within two credits of your next level in that class</li>' +
		        '<li><strong>Leveled Up!</strong> &mdash; You have just reached a new level</li>' +
		        '<li><strong>Level 6</strong> &mdash; You have reached the highest level in that class</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Every tab\'s table can be sorted, searched, paged, and exported to CSV. See <a href="#help/working-with-tables" class="orkdoc-xref" data-doc="working-with-tables">Working with Tables</a> in Getting Started.</blockquote>'
		    },
		    {
		      id: 'heraldry',
		      title: 'Heraldry & Images',
		      audience: 'player',
		      related: ['design-my-profile', 'editing-profile', 'managing-park', 'managing-units'],
		      body: '<h2>Heraldry &amp; Images</h2>' +
		        '<p>Your player profile can show three images: a <strong>player photo</strong>, a <strong>heraldry</strong> image, and an optional <strong>hero banner</strong>. Understanding the difference helps you set up your profile.</p>' +
		        '<h3>Player Photo</h3>' +
		        '<p>Your player photo is the circular image that appears in the top-left of your profile hero. This is typically a photo of you (in or out of costume). It appears next to your persona name throughout the ORK.</p>' +
		        '<h3>Heraldry</h3>' +
		        '<p>Heraldry is your character\'s coat of arms or personal device &mdash; an image that represents your Amtgard persona. Your heraldry appears in the <strong>Heraldry</strong> card in the sidebar, and as the background of your profile hero section unless you add a hero banner.</p>' +
		        '<h3>Uploading Images</h3>' +
		        '<p>To upload or change your photo or heraldry:</p>' +
		        '<ol>' +
		        '<li>Hover over the image and click the <strong>camera icon</strong> that appears</li>' +
		        '<li>Choose a file &mdash; accepted formats are <strong>JPEG</strong>, <strong>PNG</strong>, or <strong>GIF</strong></li>' +
		        '<li>Maximum file size is <strong>1 MB</strong> (larger images are automatically resized to fit)</li>' +
		        '<li>Use the crop tool to frame the image, then click <strong>Upload</strong></li>' +
		        '</ol>' +
		        '<p>You can also remove an existing image by clicking the <strong>Remove Image</strong> button in the upload modal.</p>' +
		        '<h3>Custom Hero Banners</h3>' +
		        '<p>A hero banner is a wide image that stretches across the top of a profile, behind the name. Banners are available on <strong>Player</strong>, <strong>Park</strong>, <strong>Kingdom</strong>, and <strong>Unit</strong> (company and household) profiles. When a banner is set, it replaces the heraldry background in the hero.</p>' +
		        '<p>To add one, click <strong>Add Banner Image</strong> in the profile hero (it reads <strong>Update Banner Image</strong> once a banner exists). In the window that opens:</p>' +
		        '<ol>' +
		        '<li>Read the sizing guide. The recommended size is <strong>1800 &times; 240 pixels</strong> (a 7.5:1 ratio). Click <strong>Download blank template</strong> to get a PNG at exactly that size to design on.</li>' +
		        '<li>Choose your display settings (see below).</li>' +
		        '<li>Click to choose a banner image &mdash; <strong>JPG</strong> or <strong>PNG</strong>, maximum <strong>1 MB</strong> (larger images are automatically resized).</li>' +
		        '<li>Drag the image to frame it. Translucent shapes show where the logo, name, badges, and breadcrumb will sit, and dashed lines mark the middle band that phones show.</li>' +
		        '<li>Click <strong>Use This View</strong> to save, or <strong>Back</strong> to pick a different image.</li>' +
		        '</ol>' +
		        '<h3>Safe Zones</h3>' +
		        '<p>The left side and bottom edge of the banner are covered by the logo, title, badges, and breadcrumb, so keep important art toward the <strong>right side</strong>. On phones the banner is cropped to roughly the <strong>middle third</strong>, so keep your main subject centered if you want it to show on mobile.</p>' +
		        '<h3>Banner Display Settings</h3>' +
		        '<ul>' +
		        '<li><strong>Show Persona Avatar on Left</strong> (players), <strong>Show Park Heraldry on Left</strong>, <strong>Show Kingdom Heraldry on Left</strong>, or <strong>Show Unit Heraldry on Left</strong> &mdash; When off, the logo or photo is hidden and the name moves left, so more of the banner shows.</li>' +
		        '<li><strong>Apply Vignette Effect</strong> &mdash; Adds a soft blur and darkening over the covered areas so the text on top stays readable.</li>' +
		        '</ul>' +
		        '<p>Once a banner is uploaded, the same window also offers <strong>Adjust Image Framing</strong> to reposition it, <strong>Save settings only</strong> to change the toggles without uploading again, and <strong>Remove Banner</strong>.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> You can only edit images on your own profile. Officers with edit permissions for your park can also update your images. Park, kingdom, and unit banners are managed by the officers or managers who can edit that profile.</blockquote>'
		    },
		    {
		      id: 'waivers-dues',
		      title: 'Waivers & Dues',
		      audience: 'player',
		      related: ['qualtests-taking', 'viewing-profile', 'managing-park'],
		      body: '<h2>Waivers &amp; Dues</h2>' +
		        '<p>Waivers and dues are important parts of your Amtgard membership. Your profile tracks both so you and your officers can stay on top of them.</p>' +
		        '<h3>Waivers</h3>' +
		        '<p>A waiver is a liability document that you sign at your local park acknowledging the physical nature of Amtgard activities. Having a waiver on file is required for participation.</p>' +
		        '<p>Your waiver status appears as a badge on your profile:</p>' +
		        '<ul>' +
		        '<li><strong>Waivered</strong> (blue badge) &mdash; Your park has a waiver on file for you</li>' +
		        '<li><strong>Needs Waiver</strong> (yellow badge) &mdash; No waiver is on file; speak with your park officers to get one signed</li>' +
		        '</ul>' +
		        '<p>Waiver status is managed by your park officers &mdash; they update it in the ORK after you sign a physical waiver at your park.</p>' +
		        '<h3>Dues</h3>' +
		        '<p>Dues are periodic membership payments made to your park or kingdom. Your dues status is displayed in the <strong>Dues</strong> card in the profile sidebar, showing each park where you have paid and the date through which your dues are current.</p>' +
		        '<ul>' +
		        '<li><strong>Dues Paid</strong> (green badge) &mdash; Your dues are current</li>' +
		        '<li><strong>Dues Expired</strong> (gray badge) &mdash; Your dues have lapsed</li>' +
		        '<li><strong>Dues for Life</strong> &mdash; If your park or kingdom offers a lifetime dues option and you have paid it, your record will show "Lifetime" instead of an expiration date</li>' +
		        '</ul>' +
		        '<p>Logged-in users can view their full dues payment history by clicking the history icon on the Dues card. Officers can add new dues entries by clicking the pencil icon.</p>' +
		        '<h3>Qualifications</h3>' +
		        '<p>The <strong>Qualifications</strong> card in your profile sidebar tracks two certifications:</p>' +
		        '<ul>' +
		        '<li><strong>Reeve Qualified</strong> &mdash; Indicates you have passed the rules test and can referee games</li>' +
		        '<li><strong>Corpora Qualified</strong> &mdash; Indicates you have passed the organizational rules test</li>' +
		        '</ul>' +
		        '<p>Each qualification shows whether it is active and its expiration date. Officers can set them by hand, and if your kingdom runs its tests in the ORK, a <strong>Take Tests</strong> button on the card lets you take the Reeve&rsquo;s Test or Corpora Test yourself; a pass updates the card automatically. See <a href="#help/qualtests-taking" class="orkdoc-xref" data-doc="qualtests-taking">Taking a Qualification Test</a> for details.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If your My Amtgard dashboard shows an alert about lapsed dues or a missing waiver, reach out to your park officers to get current.</blockquote>'
		    }
		  ]
		},

		{
		  id: 'parks',
		  title: 'Parks',
		  icon: 'fas fa-tree',
		  articles: [
		    {
		      id: 'park-overview',
		      title: 'Park Profile Overview',
		      audience: 'player',
		      related: ['park-schedule', 'park-events-players', 'kingdom-overview', 'managing-park'],
		      body: '<h2>Park Profile Overview</h2>' +
		        '<p>A <strong>park</strong> is your local Amtgard chapter — the group of players who meet regularly in your area to play. Every park belongs to a kingdom (a larger regional organization) and has its own profile page in the ORK.</p>' +
		        '<h3>What You See on a Park Profile</h3>' +
		        '<p>When you visit a park profile, the top of the page displays a <strong>hero header</strong> with the following information:</p>' +
		        '<ul>' +
		          '<li><strong>Park name</strong> and park title (Shire, Barony, Duchy, etc.)</li>' +
		          '<li><strong>Heraldry</strong> — the park\'s coat of arms or logo</li>' +
		          '<li><strong>Kingdom link</strong> — click to visit the parent kingdom\'s profile</li>' +
		          '<li><strong>Location</strong> — city and state/province</li>' +
		          '<li><strong>Monarch and Regent</strong> — the park\'s current elected leaders</li>' +
		          '<li><strong>Status badge</strong> — if the park is inactive, a badge will appear</li>' +
		        '</ul>' +
		        '<h3>Stats Cards</h3>' +
		        '<p>Below the hero header, four summary cards give you a quick snapshot of the park:</p>' +
		        '<ul>' +
		          '<li><strong>Next Park Day</strong> — the date and day of the week of the next scheduled meeting</li>' +
		          '<li><strong>Active Players</strong> — the number of players who have signed in at this park within the past year</li>' +
		          '<li><strong>Avg / Month</strong> — the average monthly attendance</li>' +
		          '<li><strong>Events</strong> — the number of upcoming events associated with this park</li>' +
		        '</ul>' +
		        '<p>Clicking on the <strong>Active Players</strong> or <strong>Events</strong> stat card will jump you directly to that tab.</p>' +
		        '<h3>Sidebar</h3>' +
		        '<p>The left sidebar shows:</p>' +
		        '<ul>' +
		          '<li><strong>Officers</strong> — a full list of the park\'s current officers (Monarch, Regent, Prime Minister, etc.)</li>' +
		          '<li><strong>Map</strong> — if the park has a location on file, an embedded Google Map appears</li>' +
		          '<li><strong>Quick Links</strong> — shortcuts to search players, view heraldry, see companies and households, the park website, and a map link</li>' +
		        '</ul>'
		    },
		    {
		      id: 'park-schedule',
		      title: 'Park Schedule & Park Days',
		      audience: 'player',
		      related: ['park-events-players', 'kingdom-events', 'weather', 'managing-park'],
		      body: '<h2>Park Schedule &amp; Park Days</h2>' +
		        '<p>The <strong>About</strong> tab on a park profile shows the park\'s description, directions, and — most importantly — its <strong>schedule</strong> of recurring meetings (park days).</p>' +
		        '<h3>Park Day Cards</h3>' +
		        '<p>Each scheduled park day appears as a card displaying:</p>' +
		        '<ul>' +
		          '<li><strong>Day and time</strong> — for example, "Every Saturday" at "2:00 PM"</li>' +
		          '<li><strong>Purpose</strong> — the type of meeting, shown as a colored badge:' +
		            '<ul>' +
		              '<li><strong>Park Day</strong> — a standard meeting day for all activities</li>' +
		              '<li><strong>Fighter Practice</strong> — focused on combat and sparring</li>' +
		              '<li><strong>A&amp;S Day</strong> — focused on Arts and Sciences (crafting, garb-making, etc.)</li>' +
		              '<li><strong>Other</strong> — any other kind of regular meeting</li>' +
		            '</ul>' +
		          '</li>' +
		          '<li><strong>Location</strong> — the street address where the park meets</li>' +
		          '<li><strong>Map link</strong> — click to open directions in Google Maps</li>' +
		          '<li><strong>Online badge</strong> — if the park day is held online rather than in-person, an "Online" badge is shown instead of an address</li>' +
		          '<li><strong>Description</strong> — optional additional details about what happens at this meeting</li>' +
		        '</ul>' +
		        '<h3>Recurrence Types</h3>' +
		        '<p>Park days can recur on different schedules:</p>' +
		        '<ul>' +
		          '<li><strong>Weekly</strong> — meets the same day every week (e.g. "Every Saturday")</li>' +
		          '<li><strong>Every X Weeks</strong> — meets every 2, 3, or 4 weeks (e.g. "Every other Sunday" or "Every 3 weeks on Thursdays"). The <strong>Start Date</strong> of the first meeting sets the cadence.</li>' +
		          '<li><strong>Week of Month</strong> — meets on a specific weekday of the month (e.g. "Every 3rd Tuesday")</li>' +
		          '<li><strong>Monthly</strong> — meets on a specific date each month (e.g. "Monthly on the 15th")</li>' +
		        '</ul>' +
		        '<p>The calendar, the weather page\'s list of parks playing today, and park lists all follow every recurrence type, including every-X-weeks.</p>' +
		        '<h3>Calendar View</h3>' +
		        '<p>Park days also appear on the <strong>Events</strong> tab\'s calendar view as green entries, so you can see exactly when the next meeting falls on the calendar alongside other events.</p>' +
		        '<h3>The Park Events Tab</h3>' +
		        '<p>The park\'s <strong>Events</strong> tab has the same tools as the kingdom calendar: List, Calendar, and Map views; <strong>Show</strong> filters that include <strong>Calendar Items</strong>; RSVP buttons in the list; and a quick-look popup when you click an event on the calendar. Park officers can click <strong>Add Event</strong> to create an Amtgard Event or a Calendar Item for the park, including officer-only and locals-only items. See <a href="#help/kingdom-events" class="orkdoc-xref" data-doc="kingdom-events">Kingdom Events &amp; Calendar</a> for how Calendar Items work.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If a park day has an alternate location that differs from the park\'s main address, the card will show that specific address with its own map link.</blockquote>'
		    },
		    {
		      id: 'park-events-players',
		      title: 'Park Events & Players',
		      audience: 'player',
		      related: ['park-schedule', 'rsvp-attendance', 'heraldry', 'events-overview'],
		      body: '<h2>Park Events &amp; Players</h2>' +
		        '<h3>Events Tab</h3>' +
		        '<p>The <strong>Events</strong> tab shows all upcoming events associated with the park. You can view events in two ways:</p>' +
		        '<ul>' +
		          '<li><strong>List view</strong> (default) — a sortable table showing event name, next date, and RSVP counts (Going and Interested)</li>' +
		          '<li><strong>Calendar view</strong> — a full monthly calendar with color-coded entries:' +
		            '<ul>' +
		              '<li>Green entries are <strong>park days</strong> (recurring meetings)</li>' +
		              '<li>Blue entries are <strong>regular events</strong> (campouts, tournaments, etc.)</li>' +
		              '<li>Red entries are <strong>fighter practices</strong></li>' +
		              '<li>Purple entries are <strong>A&amp;S days</strong></li>' +
		            '</ul>' +
		          '</li>' +
		        '</ul>' +
		        '<p>Use the <strong>Show</strong> filter buttons to toggle between <strong>Events</strong> and <strong>Park Days</strong>. Click any event in the list to go to its detail page.</p>' +
		        '<h3>Players Tab</h3>' +
		        '<p>The <strong>Players</strong> tab shows everyone who has signed in at this park. Players are grouped by how recently they attended:</p>' +
		        '<ul>' +
		          '<li>The first group shows players active in the <strong>past 6 months</strong></li>' +
		          '<li>Click <strong>Load More</strong> to reveal older groups (6-12 months ago, 12-18 months, etc.)</li>' +
		        '</ul>' +
		        '<p>You can view players in two formats:</p>' +
		        '<ul>' +
		          '<li><strong>Cards view</strong> — visual cards showing the player\'s persona, avatar/heraldry, sign-in count, last visit date, last class played, and any officer roles</li>' +
		          '<li><strong>List view</strong> — a compact sortable table with the same information</li>' +
		        '</ul>' +
		        '<p>Use the <strong>search box</strong> to quickly find a specific player by name.</p>' +
		        '<h3>Hall of Arms</h3>' +
		        '<p>If players at the park have uploaded personal heraldry, a <strong>Hall of Arms</strong> tab will appear showing a gallery of player devices (coat of arms images). Click any device to visit that player\'s profile. You can search the gallery by name.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If you are a member of this park and haven\'t uploaded your own heraldry yet, you\'ll see a prompt encouraging you to add one on your player profile (see <a href="#help/heraldry" class="orkdoc-xref" data-doc="heraldry">Heraldry &amp; Images</a>).</blockquote>'
		    },
		    {
		      id: 'managing-park',
		      officer: true,
		      title: 'Managing Your Park',
		      audience: 'officer',
		      related: ['park-attendance', 'giving-awards', 'player-merge', 'park-schedule'],
		      body: '<h2>Managing Your Park</h2>' +
		        '<p>If you are a park officer with admin permissions, you will see additional controls on the park profile. These features are only visible to authorized users.</p>' +
		        '<h3>Admin Buttons</h3>' +
		        '<p>Officers with park admin access will see these buttons in the hero header:</p>' +
		        '<ul>' +
		          '<li><strong>Enter Attendance</strong> — opens the attendance modal (see <a href="#help/park-attendance" class="orkdoc-xref" data-doc="park-attendance">Recording Park Attendance</a>)</li>' +
		          '<li><strong>Enter Awards</strong> — opens the award entry modal to grant awards or officer titles to players (see <a href="#help/giving-awards" class="orkdoc-xref" data-doc="giving-awards">Giving Awards</a>)</li>' +
		          '<li><strong>Admin</strong> — opens the park administration modal</li>' +
		        '</ul>' +
		        '<h3>Park Administration Modal</h3>' +
		        '<p>The <strong>Admin</strong> button opens a modal where you can edit park details:</p>' +
		        '<ul>' +
		          '<li><strong>Park name</strong> and <strong>abbreviation</strong></li>' +
		          '<li><strong>Address</strong> — street address, city, state/province, postal code</li>' +
		          '<li><strong>Website URL</strong> and <strong>Map URL</strong></li>' +
		          '<li><strong>Description</strong> — a text description of your park (supports Markdown formatting)</li>' +
		          '<li><strong>Directions</strong> — how to find the park meeting location (supports Markdown)</li>' +
		        '</ul>' +
		        '<h3>Heraldry</h3>' +
		        '<p>To change the park\'s heraldry image, click the <strong>camera icon</strong> on the heraldry image in the hero header. You can upload a new image file to replace the current one.</p>' +
		        '<h3>Managing Officers</h3>' +
		        '<ol>' +
		          '<li><strong>Pencil icon</strong> &mdash; Click it next to the Officers heading in the sidebar to open the officer management modal.</li>' +
		          '<li><strong>Assign or vacate</strong> &mdash; Assign players to officer roles (Monarch, Regent, Prime Minister, etc.) or vacate a position.</li>' +
		        '</ol>' +
		        '<h3>Managing Park Days</h3>' +
		        '<ol>' +
		          '<li><strong>Add Park Day</strong> &mdash; On the <strong>About</strong> tab, click it to create a new recurring meeting. To change an existing one, click the pencil icon on its park day card instead; you can edit or delete it from there.</li>' +
		          '<li><strong>Set the details</strong> &mdash; Choose the day, time, recurrence pattern, purpose, location, and whether it\'s online.</li>' +
		          '<li><strong>Save</strong> &mdash; The park day appears on the About tab and the park calendar (see <a href="#help/park-schedule" class="orkdoc-xref" data-doc="park-schedule">Park Schedule &amp; Park Days</a>).</li>' +
		        '</ol>' +
		        '<h3>Managing Players</h3>' +
		        '<p>Admins also have access to player management tools on the <strong>Players</strong> tab, including:</p>' +
		        '<ul>' +
		          '<li><strong>Add Player</strong> — create a new player record in this park</li>' +
		          '<li><strong>Move Player</strong> — transfer a player to a different park</li>' +
		          '<li><strong>Merge Players</strong> — combine duplicate player records into one (see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>)</li>' +
		        '</ul>' +
		        '<h3>Admin Tasks Tab</h3>' +
		        '<p>Officers will see an <strong>Admin Tasks</strong> tab with additional administrative links and tools.</p>'
		    },
		    {
		      id: 'park-attendance',
		      officer: true,
		      title: 'Recording Park Attendance',
		      audience: 'officer',
		      related: ['event-signin-links', 'how-attendance-works', 'attendance-reports', 'managing-park'],
		      body: '<h2>Recording Park Attendance</h2>' +
		        '<p>Park officers use the <strong>Enter Attendance</strong> button to record who attended a park day. This is one of the most important features in the ORK, as attendance records determine player eligibility for awards, titles, and more.</p>' +
		        '<h3>Opening the Attendance Modal</h3>' +
		        '<p>Click <strong>Enter Attendance</strong> in the park hero header. The attendance modal opens with today\'s date selected. To enter attendance for a different date, click the date button at the top to open a calendar picker.</p>' +
		        '<h3>Adding Players via Search</h3>' +
		        '<p>The <strong>Search</strong> tab is the default view. To add a player:</p>' +
		        '<ol>' +
		          '<li>Start typing the player\'s persona name in the <strong>Player</strong> field. An autocomplete dropdown will appear with matching results.</li>' +
		          '<li>Select the correct player from the dropdown.</li>' +
		          '<li>Choose a <strong>Class</strong> from the dropdown (Warrior, Wizard, Archer, Scout, Healer, Monk, Barbarian, Bard, Druid, Assassin, Anti-Paladin, or Color).</li>' +
		          '<li>Set the <strong>Credits</strong> (defaults to 1). You can use half-credits (0.5) if needed.</li>' +
		          '<li>Click <strong>Add</strong> to record the entry.</li>' +
		        '</ol>' +
		        '<p>You can narrow the player search using the scope buttons:</p>' +
		        '<ul>' +
		          '<li><strong>Park</strong> — searches only players who belong to this park</li>' +
		          '<li><strong>Kingdom</strong> — searches across all parks in the kingdom</li>' +
		          '<li><strong>Global</strong> — searches all players in the ORK</li>' +
		        '</ul>' +
		        '<h3>Quick Entry via Recent Attendees</h3>' +
		        '<p>Click the <strong>Recent Park Attendees</strong> tab to see players who have signed in at this park in the last 90 days. Each row has pre-filled class and credits, making it quick to record regulars. Just click the add button next to each player.</p>' +
		        '<h3>Viewing Entered Attendance</h3>' +
		        '<p>As you add players, they appear in the <strong>Attendance</strong> section at the bottom of the modal with a running count. If you make a mistake, you can remove an entry by clicking the delete button on that row.</p>' +
		        '<p>When you\'re finished, click <strong>Done</strong> to close the modal.</p>' +
		        '<h3>Letting Players Sign Themselves In</h3>' +
		        '<p>Park admins also see a <strong>Sign-in Link</strong> tab in the attendance modal:</p>' +
		        '<ol>' +
		          '<li><strong>Sign-in Link</strong> &mdash; Open this tab in the attendance modal.</li>' +
		          '<li><strong>Duration (hrs)</strong> and <strong>Credits</strong> &mdash; Set how long the link stays open and how many credits each sign-in earns.</li>' +
		          '<li><strong>Generate</strong> &mdash; Click it, then show the QR code. Players scan it, log in, and pick their class.</li>' +
		        '</ol>' +
		        '<p>Brand-new players can use the <strong>Self Registration</strong> QR code in the Add Player window instead. See <a href="#help/event-signin-links" class="orkdoc-xref" data-doc="event-signin-links">Event Sign-In Links &amp; QR Codes</a> for details.</p>' +
		        '<h3>Reports Tab</h3>' +
		        '<p>The park\'s <strong>Reports</strong> tab provides links to detailed attendance reports covering various time periods (past week, past month, past 6 months, past year, or all time). Additional reports include event attendance, player rosters, and more. Some reports require you to be logged in. See <a href="#help/attendance-reports" class="orkdoc-xref" data-doc="attendance-reports">Attendance Reports</a>.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Always double-check the date at the top of the attendance modal before entering records, especially if you\'re entering attendance after the fact.</blockquote>'
		    }
		  ]
		},
		{
		  id: 'kingdoms',
		  title: 'Kingdoms',
		  icon: 'fas fa-crown',
		  articles: [
		    {
		      id: 'kingdom-overview',
		      audience: 'player',
		      related: ['kingdom-parks-map', 'kingdom-events', 'principalities', 'kingdom-admin'],
		      title: 'Kingdom Profile Overview',
		      body: '<h2>Kingdom Profile Overview</h2>' +
		        '<p>A <strong>kingdom</strong> is a collection of parks organized under a single regional banner. Kingdoms typically cover a geographic area (like a state, group of states, or country) and oversee the parks within their borders.</p>' +
		        '<h3>What You See on a Kingdom Profile</h3>' +
		        '<p>The top of the kingdom profile shows a <strong>hero header</strong> with:</p>' +
		        '<ul>' +
		          '<li><strong>Kingdom name</strong> and heraldry (coat of arms)</li>' +
		          '<li><strong>Entity type badge</strong> — indicates whether this is a <strong>Kingdom</strong> or a <strong>Principality</strong> (a sub-kingdom)</li>' +
		          '<li><strong>Monarch</strong> — the kingdom\'s current elected leader</li>' +
		        '</ul>' +
		        '<h3>Stats Cards</h3>' +
		        '<p>Below the hero, four stats cards summarize the kingdom at a glance:</p>' +
		        '<ul>' +
		          '<li><strong>Parks</strong> — the total number of active parks in the kingdom. Click to jump to the Parks tab.</li>' +
		          '<li><strong>Events</strong> — the number of upcoming events. Click to jump to the Events tab.</li>' +
		          '<li><strong>Avg / Week</strong> — the average number of unique player sign-ins per week across the kingdom (measured over 26 weeks)</li>' +
		          '<li><strong>Avg / Month</strong> — the average monthly player count across all parks</li>' +
		        '</ul>' +
		        '<h3>Sidebar</h3>' +
		        '<p>The sidebar on the left contains:</p>' +
		        '<ul>' +
		          '<li><strong>Officers</strong> — the kingdom\'s current officers (Monarch, Regent, Prime Minister, etc.). Kingdom admins can click the pencil icon to manage officer assignments.</li>' +
		          '<li><strong>About</strong> — the kingdom\'s description text, if one has been entered, along with a link to the kingdom website</li>' +
		          '<li><strong>Quick Links</strong> — shortcuts to search players, enter awards, view the kingdom map, browse companies and households, and find events</li>' +
		        '</ul>'
		    },
		    {
		      id: 'kingdom-parks-map',
		      audience: 'player',
		      related: ['kingdom-overview', 'park-overview', 'principalities'],
		      title: 'Kingdom Parks & Map',
		      body: '<h2>Kingdom Parks &amp; Map</h2>' +
		        '<h3>Parks Tab</h3>' +
		        '<p>The <strong>Parks</strong> tab is the default view on a kingdom profile and shows all active parks in the kingdom. You can view parks in three formats:</p>' +
		        '<ul>' +
		          '<li><strong>Tile view</strong> (default) — visual cards showing each park\'s heraldry, name, title (Shire, Barony, etc.), and attendance statistics (average per week and per month)</li>' +
		          '<li><strong>List view</strong> — a detailed sortable table with columns for park name, type, average weekly attendance, average monthly attendance, total players (12 months), and total members</li>' +
		          '<li><strong>Map view</strong> — switches to the Map tab for a geographic view</li>' +
		        '</ul>' +
		        '<p>Click on any park tile or row to navigate to that park\'s profile page.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If you are logged in and have a home park, it will be pinned to the first position and highlighted with a "Your Park" badge.</blockquote>' +
		        '<h3>Understanding the Stats</h3>' +
		        '<p>The park stats in the list view show:</p>' +
		        '<ul>' +
		          '<li><strong>Avg/Wk</strong> — average unique sign-ins per week over the past 26 weeks</li>' +
		          '<li><strong>Avg/Mo</strong> — average unique sign-ins per month over the past 12 months</li>' +
		          '<li><strong>Total Players</strong> — distinct players who signed in at this park in the past 12 months (players may be counted at multiple parks)</li>' +
		          '<li><strong>Total Members</strong> — of those players, how many have this park set as their home park</li>' +
		        '</ul>' +
		        '<p>The list footer shows kingdom-wide totals for all columns.</p>' +
		        '<h3>Map Tab</h3>' +
		        '<p>The <strong>Map</strong> tab shows an interactive Google Map with pins for every park that has location data on file. You can:</p>' +
		        '<ul>' +
		          '<li><strong>Click a pin</strong> to see the park\'s details in the sidebar panel (name, city, heraldry, description, and directions)</li>' +
		          '<li><strong>Navigate to the park</strong> by clicking the park name in the sidebar to visit its profile</li>' +
		          '<li><strong>Zoom and pan</strong> the map to explore the kingdom\'s geographic footprint</li>' +
		        '</ul>' +
		        '<p>If no parks have location data, the map will show a message indicating no location data is available.</p>'
		    },
		    {
		      id: 'kingdom-events',
		      audience: 'player',
		      related: ['events-overview', 'creating-events', 'rsvp-attendance', 'park-schedule'],
		      title: 'Kingdom Events & Calendar',
		      body: '<h2>Kingdom Events &amp; Calendar</h2>' +
		        '<p>The <strong>Events</strong> tab shows all upcoming events across the kingdom, including both kingdom-level events and park-level events.</p>' +
		        '<h3>Views</h3>' +
		        '<p>You can switch between three views using the toolbar buttons:</p>' +
		        '<ul>' +
		          '<li><strong>List view</strong> (default) — a sortable table showing the next date, event name, host park, and RSVP counts (Going and Interested). You can RSVP right from the list. Click any row to visit the event detail page.</li>' +
		          '<li><strong>Calendar view</strong> — a monthly calendar with color-coded entries. Blue entries are regular events; green entries are park days; Calendar Items use the color chosen for them.</li>' +
		          '<li><strong>Map view</strong> — a map with a pin for each upcoming event that has a location. Calendar Items and park days are not mapped, and a note under the map says how many events have no location.</li>' +
		        '</ul>' +
		        '<h3>Quick-Look Popup</h3>' +
		        '<p>Click an event on the calendar to open a quick-look popup without leaving the page. It shows the event\'s heraldry, dates, time, host park, and description, with RSVP buttons. Click <strong>See Full Details</strong> to open the event page, or <strong>Close</strong> to keep browsing.</p>' +
		        '<h3>Royal Attendance</h3>' +
		        '<p>A crown icon next to an event means the Kingdom Monarch or Regent has RSVP\'d &mdash; hover it to see <strong>Kingdom Monarch in Attendance</strong> or <strong>Kingdom Regent in Attendance</strong>.</p>' +
		        '<h3>Filters</h3>' +
		        '<p>Use the <strong>Show</strong> filter buttons to control which events appear:</p>' +
		        '<ul>' +
		          '<li><strong>Kingdom Events</strong> — events hosted by the kingdom itself (enabled by default)</li>' +
		          '<li><strong>Park Events</strong> — events hosted by individual parks (enabled by default)</li>' +
		          '<li><strong>Calendar Items</strong> — lightweight calendar entries (enabled by default)</li>' +
		          '<li><strong>Park Days</strong> — recurring park meetings (hidden by default; click to show)</li>' +
		        '</ul>' +
		        '<p>Multiple filters can be active at the same time. Toggle each one on or off independently.</p>' +
		        '<h3>Calendar Subscription</h3>' +
		        '<p>Click the <strong>RSS icon</strong> button in the toolbar to subscribe to the kingdom\'s event calendar. A popup appears with three options:</p>' +
		        '<ul>' +
		          '<li><strong>Copy the URL</strong> — copies the ICS calendar feed URL to your clipboard for use in any calendar app</li>' +
		          '<li><strong>Add to Google Calendar</strong> — opens Google Calendar\'s subscription page with the URL pre-filled</li>' +
		          '<li><strong>webcal:// link</strong> — for apps that support the webcal protocol (such as Apple Calendar), click to add the feed directly</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> When you subscribe to the calendar feed, new events will automatically appear in your personal calendar app as they are added to the ORK.</blockquote>' +
		        '<h3>Calendar Items</h3>' +
		        '<p>Not everything on the calendar needs a full event page. A <strong>Calendar Item</strong> is a lightweight entry &mdash; a reminder, a deadline, an officer meeting, or a date to save. Items show a <strong>Calendar Item</strong> pill in the list, and clicking one opens its details. Calendar Items do <strong>not</strong> support RSVPs, sign-ins, schedules, attendance, heraldry, pricing, or event authorization lists; use an Amtgard Event for those.</p>' +
		        '<p>To add one:</p>' +
		        '<ol>' +
		          '<li><strong>Add Event</strong> &mdash; click it in the toolbar and choose <strong>Calendar Item</strong>.</li>' +
		          '<li><strong>Name</strong>, <strong>Start</strong> and <strong>End</strong> &mdash; fill them in, or tick <strong>All day</strong>. Add an optional <strong>Description</strong> and pick a <strong>Color</strong>.</li>' +
		          '<li><strong>Host Park</strong> &mdash; from a kingdom, leave it blank to make a kingdom-wide item.</li>' +
		          '<li><strong>Visibility</strong> &mdash; optionally limit who sees the item with one of the two options below, then save.</li>' +
		        '</ol>' +
		        '<p>Two options limit who sees a Calendar Item:</p>' +
		        '<ul>' +
		          '<li><strong>Only Display to Officers</strong> &mdash; visible only to ORK admins and people serving as Monarch, Regent, Prime Minister, or Champion of this kingdom or park. Marked with a shield icon.</li>' +
		          '<li><strong>Only Display to Local Park/Kingdom Players</strong> &mdash; visible only to ORK admins and logged-in players whose home park (or kingdom, for kingdom-level items) matches. Marked with a map-pin icon.</li>' +
		        '</ul>' +
		        '<p>When you change a Calendar Item\'s start date, its end date moves by the same amount, so the item keeps its length.</p>' +
		        '<h3>Creating Events</h3>' +
		        '<p>Kingdom admins will see an <strong>Add Event</strong> button in the toolbar to create new kingdom-level events, park events (by choosing a Host Park), or Calendar Items. See <a href="#help/creating-events" class="orkdoc-xref" data-doc="creating-events">Creating Events</a> for the details.</p>'
		    },
		    {
		      id: 'kingdom-admin',
		      officer: true,
		      audience: 'officer',
		      related: ['permissions', 'court-planner', 'reports-overview', 'principalities'],
		      title: 'Kingdom Administration',
		      body: '<h2>Kingdom Administration</h2>' +
		        '<p>Kingdom officers with admin permissions have access to additional management features. These are only visible to authorized users.</p>' +
		        '<h3>Admin Buttons</h3>' +
		        '<p>Kingdom admins will see these buttons in the hero header:</p>' +
		        '<ul>' +
		          '<li><strong>Enter Awards</strong> — opens a modal to grant awards or officer titles to players in the kingdom</li>' +
		          '<li><strong>Bonus Credits</strong> — shown to officers who may grant bonus credits</li>' +
		          '<li><strong>Admin</strong> — opens the <strong>Kingdom Administration</strong> modal</li>' +
		        '</ul>' +
		        '<h3>The Kingdom Administration Modal</h3>' +
		        '<p>The modal is divided into panels you expand one at a time:</p>' +
		        '<ul>' +
		          '<li><strong>Kingdom Details</strong> — the kingdom\'s name, abbreviation, description, and website URL</li>' +
		          '<li><strong>Configuration</strong> — kingdom settings such as attendance minimums, <strong>Award Recommendations Visibility</strong>, and (for kingdoms with principalities) <strong>Include Principality in Statistics</strong>; press <strong>Save Configuration</strong> when done</li>' +
		          '<li><strong>Park Titles</strong> — the park titles your kingdom uses and the minimum attendance for each</li>' +
		          '<li><strong>Awards</strong> — your kingdom\'s award list</li>' +
		          '<li><strong>Edit Parks</strong> — each park\'s name, title, and abbreviation</li>' +
		          '<li><strong>Operations</strong> — <strong>Reset Waivers</strong> and the kingdom\'s <strong>Active Status</strong></li>' +
		        '</ul>' +
		        '<h3>Include Principality in Statistics</h3>' +
		        '<p>This setting appears only for kingdoms that have principalities. When it is on, the kingdom\'s statistics, graphs, and reports include the relevant figures from its principalities, such as attendance and player counts. Each principality\'s parks are still listed in their own sections, so nothing is counted twice.</p>' +
		        '<h3>Admin Tasks Tab</h3>' +
		        '<p>The <strong>Admin Tasks</strong> tab provides quick access to common administrative actions, organized into groups:</p>' +
		        '<ul>' +
		          '<li><strong>Players</strong>' +
		            '<ul>' +
		              '<li><strong>Create Player</strong> — add a new player record to a park in the kingdom</li>' +
		              '<li><strong>Move Player</strong> — transfer a player from one park to another</li>' +
		              '<li><strong>Merge Players</strong> — combine duplicate player records</li>' +
		              '<li><strong>Suspensions</strong> — view suspended players</li>' +
		            '</ul>' +
		          '</li>' +
		          '<li><strong>Kingdom</strong>' +
		            '<ul>' +
		              '<li><strong>Roles &amp; Permissions</strong> — manage who has admin access to the kingdom</li>' +
		              '<li><strong>Claim Park</strong> — adopt an unaffiliated park into the kingdom</li>' +
		            '</ul>' +
		          '</li>' +
		        '</ul>' +
		        '<p>Depending on your permissions, the tab can also include <strong>Surveys</strong>, <strong>Scrolls</strong>, and <strong>Tests</strong> groups and a collapsible <strong>Court Planner</strong> section. Kingdom details, configuration, awards, and park titles are edited from the <strong>Admin</strong> button&rsquo;s Kingdom Administration modal.</p>' +
		        '<h3>Who Can Move Players</h3>' +
		        '<p>Moving a player is a <strong>Create</strong>-level power. You can move a player if you hold Create authority over either the park they are leaving or the park they are joining &mdash; directly, or through Create authority over that park\'s kingdom. The move carries the player\'s kingdom with it, so a receiving park\'s Prime Minister can transfer in a player from another kingdom. Edit-level authority is not enough, and the <strong>Move Player</strong> button on a player\'s profile only appears for officers who can actually make the move. Every move is recorded in the <a href="#help/audit-log" class="orkdoc-xref" data-doc="audit-log">Audit Log</a>.</p>' +
		        '<h3>Managing Parks</h3>' +
		        '<p>On the <strong>Parks</strong> tab, kingdom admins will see:</p>' +
		        '<ul>' +
		          '<li>An <strong>Add Park</strong> button to create a new park under the kingdom</li>' +
		          '<li>A <strong>pencil icon</strong> on each park row (in list view) to edit that park\'s details</li>' +
		        '</ul>' +
		        '<h3>Managing Officers</h3>' +
		        '<p>Click the <strong>pencil icon</strong> next to Officers in the sidebar to assign or vacate kingdom officer positions. A kingdom\'s officer must be a member of the kingdom <em>or one of its principalities</em> &mdash; the player search in this dialog covers both, and shows each player\'s kingdom and park abbreviations. Members of the parent kingdom cannot be seated in a principality\'s offices, and players from unrelated kingdoms are refused.</p>' +
		        '<h3>Reports Tab</h3>' +
		        '<p>The <strong>Reports</strong> tab offers an extensive library of kingdom-wide reports in five groups &mdash; <strong>Players</strong>, <strong>Awards</strong>, <strong>Attendance</strong>, <strong>Other</strong>, and <strong>Find</strong>. See <a href="#help/reports-overview" class="orkdoc-xref" data-doc="reports-overview">Reports Overview</a> for the full list. The <strong>All Time</strong> attendance report asks you to confirm before it starts, because it can take up to a minute to build.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Some reports are only available to logged-in users. If you see a message about logging in, sign in to your ORK account to access the full report library.</blockquote>'
		    },
		    {
		      id: 'principalities',
		      audience: 'player',
		      related: ['kingdom-overview', 'kingdom-parks-map', 'kingdom-admin'],
		      title: 'Principalities',
		      body: '<h2>Principalities</h2>' +
		        '<p>A <strong>principality</strong> is a sub-kingdom that exists within a larger kingdom. Principalities are an intermediate level of organization between individual parks and the full kingdom.</p>' +
		        '<h3>What Is a Principality?</h3>' +
		        '<p>In Amtgard\'s organizational structure, some kingdoms contain principalities — groups of parks that are organized together within the kingdom\'s borders. A principality:</p>' +
		        '<ul>' +
		          '<li>Belongs to a parent kingdom</li>' +
		          '<li>Has its own set of officers (Monarch, Regent, etc.)</li>' +
		          '<li>Can manage its own awards</li>' +
		          '<li>Contains one or more parks</li>' +
		          '<li>Operates semi-independently while remaining part of the parent kingdom</li>' +
		        '</ul>' +
		        '<h3>Identifying Principalities</h3>' +
		        '<p>On a kingdom or principality profile page, you can tell whether you\'re looking at a kingdom or principality by the <strong>entity type badge</strong> in the hero header. It will read either "Kingdom" or "Principality."</p>' +
		        '<h3>Principalities on the Parks Tab</h3>' +
		        '<p>Principalities no longer have a tab of their own. If a kingdom contains principalities, they appear on the kingdom\'s <strong>Parks</strong> tab, below the kingdom\'s own parks. Each principality is shown with its heraldry and name (click it to visit the principality\'s profile), followed by its parks &mdash; as tiles in tile view, or as a separate table with its own totals in list view.</p>' +
		        '<p>On the kingdom <strong>Map</strong>, principality parks use a different pin color from the kingdom\'s own parks, with a legend telling them apart, and the map sidebar shows which principality a park belongs to.</p>' +
		        '<p>A principality\'s profile page looks and works the same as a kingdom profile — with parks, events, a map, players, and reports — but scoped to the parks within that principality. A link to its parent kingdom appears above the principality\'s name in the hero header.</p>' +
		        '<h3>Principality Members and Kingdom Offices</h3>' +
		        '<p>Because a principality is part of its kingdom, its members may hold the parent kingdom\'s officer seats. When a kingdom officer assigns an office, the player search includes members of the kingdom\'s principalities. This does not work the other way: a member of the parent kingdom cannot be seated in one of its principality\'s offices.</p>' +
		        '<h3>Principalities in Kingdom Statistics</h3>' +
		        '<p>A kingdom with principalities can choose whether its statistics include them. When the kingdom\'s <strong>Include Principality in Statistics</strong> setting is on, kingdom-level statistics, graphs, and reports fold in the principalities\' figures, such as attendance and player counts. When it is off, the kingdom\'s figures cover only its own parks.</p>' +
		        '<h3>How Principalities Are Created</h3>' +
		        '<p>Principalities are set up by ORK administrators and cannot be created by kingdom or park officers directly. If your kingdom is forming a new principality, contact your kingdom\'s Monarch or the ORK administrators for assistance.</p>' +
		        '<p>ORK administrators also see a <strong>Principality Status</strong> panel in a principality\'s Kingdom Administration modal, where they can <strong>Change Sponsor Kingdom</strong> or <strong>Convert to Kingdom</strong>.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Principality sections only appear on the Parks tab of kingdoms that actually have principalities. If you don\'t see any, the kingdom has no principalities.</blockquote>'
		    }
		  ]
		},

		{
		  id: 'awards',
		  title: 'Awards & Honors',
		  icon: 'fas fa-award',
		  articles: [
		    {
		      id: 'understanding-awards',
		      audience: 'player',
		      related: ['viewing-awards', 'award-recommendations', 'custom-titles', 'amtgard-classes'],
		      title: 'Understanding Awards',
		      body: '<h2>Understanding Awards</h2>' +
		        '<p>Awards are one of the core ways Amtgard recognizes achievement, service, and excellence. The ORK tracks every award given to every player, building a permanent record of accomplishments across the game.</p>' +
		        '<h3>Ladder Awards</h3>' +
		        '<p>Ladder awards are progression-based honors that advance through <strong>ranks 1 through 10</strong>. Each rank represents a deeper level of achievement in the award\'s area. All levels must be earned consecutively. The standard ladder awards recognized across all kingdoms are:</p>' +
		        '<ul>' +
		        '<li><strong>Order of the Rose</strong> &mdash; service to the club not necessarily related to an elected office</li>' +
		        '<li><strong>Order of the Smith</strong> &mdash; organizing and running battlegames, quests, workshops, and demonstrations</li>' +
		        '<li><strong>Order of the Lion</strong> &mdash; going above and beyond the call of duty in office, or leadership outside of office</li>' +
		        '<li><strong>Order of the Crown</strong> &mdash; serving with excellence in an elected office, from local to kingdom level</li>' +
		        '<li><strong>Order of the Owl</strong> &mdash; construction sciences: weapon and armor construction, furniture, shoes, belts, and more</li>' +
		        '<li><strong>Order of the Dragon</strong> &mdash; the arts: performance, painting, sculpting, photography, cooking, writing, acting, and role-playing</li>' +
		        '<li><strong>Order of the Garber</strong> &mdash; creation of garb: tabards, pants, cloaks, gloves, sashes, pouches, and more</li>' +
		        '<li><strong>Order of the Warrior</strong> &mdash; fighting prowess, following a regimented tournament-based progression</li>' +
		        '<li><strong>Order of Battle</strong> &mdash; tactical skill and effectiveness in class battlegaming, from individual play to commanding teams</li>' +
		        '</ul>' +
		        '<h3>Masterhoods</h3>' +
		        '<p>Earning your <strong>tenth rank</strong> in a ladder award makes you eligible for a <strong>Masterhood</strong> &mdash; a title recognizing deep expertise in that field. Having the tenth rank does not automatically grant masterhood; it must be bestowed by the monarchy when you have demonstrated obvious expertise. The masterhoods are:</p>' +
		        '<ul>' +
		        '<li><strong>Master Rose</strong>, <strong>Master Smith</strong>, <strong>Master Lion</strong>, <strong>Master Crown</strong>, <strong>Master Owl</strong>, <strong>Master Dragon</strong>, <strong>Master Garber</strong></li>' +
		        '<li><strong>Warlord</strong> (Warrior masterhood) and <strong>Battlemaster</strong> (Battle masterhood)</li>' +
		        '</ul>' +
		        '<h3>Knighthood</h3>' +
		        '<p>Achieving a Masterhood makes a player <strong>eligible</strong> for Knighthood in the corresponding order. Knighthood recognizes both skill and character. The five orders of Knighthood are:</p>' +
		        '<ul>' +
		        '<li><strong>Knight of the Flame</strong> &mdash; eligible after obtaining Master Rose, Master Smith, or Master Lion</li>' +
		        '<li><strong>Knight of the Crown</strong> &mdash; eligible after obtaining Master Crown</li>' +
		        '<li><strong>Knight of the Serpent</strong> &mdash; eligible after obtaining Master Owl, Master Dragon, or Master Garber</li>' +
		        '<li><strong>Knight of the Sword</strong> &mdash; eligible after obtaining the title of Warlord</li>' +
		        '<li><strong>Knight of Battle</strong> &mdash; eligible after obtaining the title of Battlemaster</li>' +
		        '</ul>' +
		        '<h3>Title Awards</h3>' +
		        '<p>Titles reflect nobility and special status. They include ranks of the peerage such as Lord/Lady, Baron/Baroness, Duke/Duchess, and the Knighthoods above. Titles are displayed prominently on a player\'s profile.</p>' +
		        '<h3>Kingdom &amp; Park Awards</h3>' +
		        '<p>Many Amtgard kingdoms and parks have their own awards and orders that they grant based on kingdom traditions or governing documents. For example, the <strong>Order of the Mask</strong> is given for excellence in roleplaying while the <strong>Order of the Flame</strong> is given out to groups in recognition of collective service. Check with your kingdom\'s governing documents (such as the Corpora) to learn more about what awards are available in your area.</p>' +
		        '<p>Some kingdoms have <strong>ladder awards of their own</strong> &mdash; ranked orders that exist only in that kingdom. The ORK treats these exactly like the standard ladders: they have ranks, show the ranks a player already holds when you recommend or give them, and appear on the Ladder Award Grid. Where two kingdoms record the same ladder under different names, such as a principality and its parent kingdom, the grid shows them together.</p>' +
		        '<h3>Officer Role Awards &amp; Custom Awards</h3>' +
		        '<p>When a player holds an official position (such as Champion, Prime Minister, or Sheriff), that role is recorded as an award for historical tracking. Officers do not have ranks. Kingdoms and parks can also create <strong>custom awards</strong> for one-time or unique recognitions outside the standard categories.</p>' +
		        '<h3>Legends (In Memoriam)</h3>' +
		        '<p>When a member of our community passes away, a kingdom officer can mark them as a <strong>Legend</strong> using the <strong>Legend Status</strong> card on their profile. Their profile becomes a memorial: an <strong>In Memoriam</strong> card shows the year they passed, their photo is softened to sepia, and by default a <strong>Memory Wall</strong> lets friends, family and fellow players leave a few words in remembrance.</p>' +
		        '<p>A Legend\'s awards, titles, attendance and history stay exactly as they earned them. They can still be recommended for a posthumous award, and they stay on award and title lists with a Legend marker. They no longer appear in attendance searches or current-player lists, and their login is closed. Each kingdom\'s <strong>Hall of Legends</strong> is linked from the ORK home page and the kingdom\'s reports.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Legend status is only for a player who has passed away in real life &mdash; not for a retired persona or a character. Kingdom officers and ORK admins can remove it with <strong>Remove Legend Status</strong> if it was set in error.</blockquote>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> The rank number on a ladder award indicates progression. A player with Order of the Rose 5 has been recognized five times for service &mdash; a significant achievement. Reaching the tenth rank is the gateway to Masterhood eligibility.</blockquote>'
		    },
		    {
		      id: 'viewing-awards',
		      audience: 'player',
		      related: ['understanding-awards', 'print-my-scrolls', 'award-recommendations'],
		      title: 'Viewing Your Awards',
		      body: '<h2>Viewing Your Awards</h2>' +
		        '<p>Every player\'s profile has a complete record of their awards and honors. You can view any player\'s awards by visiting their profile page.</p>' +
		        '<h3>Awards Tab</h3>' +
		        '<p>The <strong>Awards</strong> tab on a player profile lists all awards sorted by date. Each row shows:</p>' +
		        '<ul>' +
		        '<li><strong>Award Name</strong> &mdash; the name of the award or order</li>' +
		        '<li><strong>Date</strong> &mdash; when the award was given</li>' +
		        '<li><strong>Rank</strong> &mdash; the rank level (for ladder awards)</li>' +
		        '<li><strong>Given By</strong> &mdash; the officer or monarch who bestowed it</li>' +
		        '</ul>' +
		        '<p>You can sort the table by clicking any column header, and the list is paginated if there are many awards.</p>' +
		        '<h3>Award Details</h3>' +
		        '<p>Click the info button (<strong>Award details</strong>) on any award to see more about it: the court it was given at, who conferred it, who made its scroll and regalia, whether its scroll has been printed with the Scrollery, and the recommendations behind it that you are allowed to see.</p>' +
		        '<h3>Printing Your Scrolls</h3>' +
		        '<p>On your own profile, the Awards tab has a <strong>Print My Scrolls</strong> button for printing certificates of the awards on your record. See <a href="#help/print-my-scrolls" class="orkdoc-xref" data-doc="print-my-scrolls">Print My Scrolls</a>.</p>' +
		        '<h3>Titles Tab</h3>' +
		        '<p>Title-type awards (such as Lord, Baroness, Duke, or Knight) and Masterhoods (such as Warlord or Battlemaster) appear under a separate <strong>Titles</strong> tab. This gives a quick view of a player\'s peerage and noble standing.</p>' +
		        '<h3>Class Levels</h3>' +
		        '<p>The <strong>Class Levels</strong> section shows which Amtgard classes a player has earned credits in, along with their level in each class. Players who reach the highest level in a class are recognized as a <strong>Master</strong> or <strong>Paragon</strong> of that class.</p>' +
		        '<h3>Knighthood Indicator</h3>' +
		        '<p>Players who hold a knighthood (Knight of the Flame, Crown, Serpent, Sword, or Battle) will see a special belt icon displayed on their profile hero section, making their knightly status immediately visible.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If you believe an award is missing from your profile, contact your park or kingdom officers. They can verify the record and add any missing entries.</blockquote>'
		    },
		    {
		      id: 'giving-awards',
		      officer: true,
		      audience: 'officer',
		      related: ['court-planner', 'award-recommendations', 'officer-scroll-printing', 'custom-titles'],
		      title: 'Giving Awards',
		      body: '<h2>Giving Awards</h2>' +
		        '<p>Officers with the appropriate authority can give awards to players through the ORK. This is typically done by Monarchs, Regents, and other kingdom or park leaders.</p>' +
		        '<h3>Accessing the Award Form</h3>' +
		        '<p>Navigate to the <strong>Awards</strong> page for your kingdom or park. If you have officer permissions, you will see the award entry form.</p>' +
		        '<h3>Filling Out the Form</h3>' +
		        '<ol>' +
		        '<li><strong>Award Type</strong> &mdash; Toggle between <strong>Awards</strong> (ladder, title, and custom awards) and <strong>Officers</strong> (officer role assignments). Selecting Officers hides the Rank field since officer roles do not have ranks.</li>' +
		        '<li><strong>Award</strong> &mdash; Choose from the dropdown. Awards are grouped into <em>Common Awards</em> and a full list. Select <strong>Custom Award</strong> to enter a unique award name.</li>' +
		        '<li><strong>Rank</strong> &mdash; For ladder awards, enter a rank from 1 to 10. This field is hidden for officer roles.</li>' +
		        '<li><strong>Date</strong> &mdash; The date the award was given. Uses a date picker.</li>' +
		        '<li><strong>Given To</strong> &mdash; Start typing a player\'s persona name and select from the search results.</li>' +
		        '<li><strong>Given By</strong> &mdash; The officer bestowing the award. Click into the field to see your kingdom and park Monarchs and Regents pre-loaded for quick selection, or type to search for another player.</li>' +
		        '<li><strong>Given At</strong> &mdash; Search for the event or location where the award was given.</li>' +
		        '<li><strong>Note</strong> &mdash; An optional note describing what the award was given for.</li>' +
		        '</ol>' +
		        '<h3>Required Fields</h3>' +
		        '<p>These fields are required to submit an award:</p>' +
		        '<ul>' +
		        '<li>The <strong>Award</strong> selection</li>' +
		        '<li>The <strong>Given To</strong> recipient</li>' +
		        '<li>The <strong>Date</strong></li>' +
		        '<li>The <strong>Given By</strong> officer</li>' +
		        '<li>The <strong>Given At</strong> location</li>' +
		        '</ul>' +
		        '<p>After a successful submission, you will see a confirmation message and the form will reset for the next entry. If the award is one the Scrollery can print, a print button appears in the window\'s footer so you can print its scroll right away.</p>' +
		        '<h3>Public Comments &amp; Internal Notes</h3>' +
		        '<p>Awards given through the <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a> carry two kinds of text, kept visibly apart so private notes are never published by mistake:</p>' +
		        '<ul>' +
		        '<li><strong>Public Comment</strong> (green box, megaphone icon) &mdash; the citation, published on the public Court Report.</li>' +
		        '<li><strong>Internal Notes</strong> (yellow box, eye-slash icon) &mdash; private notes for the monarchy, never published.</li>' +
		        '</ul>' +
		        '<p>Once the court is complete, officers who could manage that court can still find its internal note in the award\'s <strong>Award details</strong> on the player\'s profile, under <strong>Officer Only</strong> (&ldquo;Internal Notes from Court Plan&rdquo;). The recipient never sees it. A <strong>Monarchy Only</strong> recommendation\'s reason is never printed or published.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> You must be logged in and have officer-level authority for the relevant kingdom or park to give awards.</blockquote>' +
		        '<h3>Revoking &amp; Reactivating</h3>' +
		        '<p>Officers can revoke an award or title that was granted in error using the revoke (ban) button on the entry. Revoked entries don\'t disappear &mdash; they move into a <strong>Revoked Awards</strong> or <strong>Revoked Titles</strong> section on the player\'s profile, where you can see when each was revoked and by whom.</p>' +
		        '<p>If a revocation was a mistake, an officer can put it back:</p>' +
		        '<ol>' +
		        '<li><strong>Revoked Awards</strong> or <strong>Revoked Titles</strong> &mdash; find the entry in that section of the player\'s profile.</li>' +
		        '<li><strong>Reactivate</strong> &mdash; click it next to the entry to restore it to the player\'s active awards or titles.</li>' +
		        '</ol>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Revoke and Reactivate require officer-level authority for the relevant kingdom or park.</blockquote>'
		    },
		    {
		      id: 'award-recommendations',
		      audience: 'player',
		      related: ['recommendations-manager', 'giving-awards', 'court-planner'],
		      title: 'Award Recommendations',
		      body: '<h2>Award Recommendations</h2>' +
		        '<p>Any logged-in player can recommend another player for an award. Recommendations let the community highlight outstanding contributions and bring them to the attention of officers who can grant awards.</p>' +
		        '<h3>How to Recommend an Award</h3>' +
		        '<ol>' +
		        '<li>Visit the profile of the player you want to recommend.</li>' +
		        '<li>Click the <strong>Recommend Award</strong> button in their profile header (or <strong>Recommend an Award</strong> on the Recommendations tab).</li>' +
		        '<li>In the recommendation form, fill in:' +
		        '<ul>' +
		        '<li><strong>Award</strong> &mdash; Select the award you are recommending from the dropdown (required). A short description of the selected award appears below it.</li>' +
		        '<li><strong>Rank</strong> &mdash; For ladder awards, pick the rank you are recommending. Ranks already earned are shown in green, and you may suggest a rank higher than their next one if you believe they have achieved it.</li>' +
		        '<li><strong>Reason</strong> &mdash; A written explanation of why this player deserves the award. Be specific about their contributions.</li>' +
		        '<li><strong>Submit Anonymously</strong> &mdash; Optional. Tick it to keep your name off the recommendation.</li>' +
		        '<li><strong>Monarchy Only</strong> &mdash; Shown only to officers who may use it. Only officers will see the recommendation; the player will not, and its reason is never printed or published.</li>' +
		        '</ul></li>' +
		        '<li>Click <strong>Submit Recommendation</strong>.</li>' +
		        '</ol>' +
		        '<p>When an award you recommended or seconded is granted, a notice appears in the <strong>Notifications</strong> card on your own profile.</p>' +
		        '<p>The form checks your selection against what the player has already earned. If you recommend a rank or peerage they already hold, you\'ll see a gentle warning so you can adjust before submitting.</p>' +
		        '<h3>Viewing Recommendations</h3>' +
		        '<p>Recommendations appear on the player\'s profile under the <strong>Recommendations</strong> tab. The tab shows a count of open recommendations. Each entry displays the award name, recommended rank, date, who recommended it, and the reason given.</p>' +
		        '<p>Recommendations are for logged-in players only. Visitors who are not logged in see &ldquo;Log in to see recommendations.&rdquo; on profiles and on kingdom and park Recommendations tabs. Once you are logged in, whether you can see everyone\'s recommendations or only your own depends on your kingdom\'s visibility setting &mdash; you can always see your own.</p>' +
		        '<h3>Seconding a Recommendation</h3>' +
		        '<p>If you agree with someone else\'s recommendation, you can <strong>second</strong> it &mdash; an endorsement that tells the awarding officer the community is behind it. Seconds work the same way on a player\'s profile and on the Kingdom and Park recommendation lists, and they update right on the page without a reload.</p>' +
		        '<ol>' +
		        '<li>Find the recommendation you want to support and click the <strong>+</strong> (Second) button in its row.</li>' +
		        '<li>In the <strong>Second this Recommendation</strong> window, you may add optional <strong>Supporting Notes</strong> &mdash; anything you\'d like the awarding officer to know about why you support it.</li>' +
		        '<li>Save. Your name is added to the recommendation as a supporter, and a running count of seconds appears beside the recommendation.</li>' +
		        '</ol>' +
		        '<p>Each second is listed under the recommendation with the supporter\'s name and their note (or &ldquo;no comment&rdquo; if they didn\'t add one). Long notes are shortened with a link to expand them, and hovering the seconds badge shows how many supporters there are.</p>' +
		        '<h3>Editing &amp; Withdrawing</h3>' +
		        '<ul>' +
		        '<li><strong>Edit your reason</strong> &mdash; The person who created a recommendation can update its wording. Look for the pencil button next to the reason text.</li>' +
		        '<li><strong>Edit your note</strong> &mdash; If you\'ve seconded a recommendation, you can change your supporting note at any time using the pencil button on your second.</li>' +
		        '<li><strong>Withdraw your second</strong> &mdash; Use the &times; button on your second to remove it. Officers with recommendation authority can also remove a second left by someone else.</li>' +
		        '</ul>' +
		        '<h3>Acting on Recommendations (Officers)</h3>' +
		        '<p>Kingdom and park officers with the appropriate authority see additional actions next to each recommendation:</p>' +
		        '<ul>' +
		        '<li><strong>Grant</strong> &mdash; Approve the recommendation and create the actual award record for the player. A granted recommendation is recorded as granted (not dismissed), links to its award, and cannot be granted twice.</li>' +
		        '<li><strong>Delete</strong> &mdash; Remove the recommendation if it is not appropriate or has already been addressed.</li>' +
		        '</ul>' +
		        '<p>The original recommender and the player being recommended can also delete a recommendation.</p>' +
		        '<p>To work the whole queue at once &mdash; grant, add to a court, pass down to a park, snooze until the next monarchy, or dismiss &mdash; click <strong>Manage Recs</strong> on the kingdom or park Recommendations tab. See <a href="#help/recommendations-manager" class="orkdoc-xref" data-doc="recommendations-manager">Recommendations Manager</a>. Officers see a <strong>snoozed</strong> marker on recommendations set aside until the next monarchy; other players see those as ordinary rows. On a park page, recommendations the kingdom has passed down appear under <strong>Delegated by the Kingdom</strong>.</p>' +
		        '<h3>Deleted Recommendations</h3>' +
		        '<p>Officers can bring back a recommendation that was deleted in error from the Kingdom and Park recommendation lists:</p>' +
		        '<ol>' +
		        '<li><strong>Show Deleted Recommendations</strong> &mdash; expand this panel below the main list. It shows recommendations that were removed, including when each was deleted and by whom.</li>' +
		        '<li><strong>Search</strong> &mdash; narrow the list by player, award, notes, or actor.</li>' +
		        '<li><strong>Restore</strong> &mdash; click it on the entry to return it to the active list.</li>' +
		        '</ol>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> When writing a recommendation reason &mdash; or a supporting note when you second one &mdash; include specific examples such as events attended, projects completed, or contributions made. This helps officers make informed decisions.</blockquote>'
		    },
		    {
		      id: 'custom-titles',
		      officer: true,
		      audience: 'officer',
		      related: ['understanding-awards', 'giving-awards', 'viewing-awards'],
		      title: 'Custom Titles',
		      body: '<h2>Custom Titles</h2>' +
		        '<p>A <strong>Custom Title</strong> is a title your kingdom defines for itself, beyond the standard awards and peerages built into the ORK. Custom Titles let a kingdom honor its own local traditions &mdash; a special order, a ceremonial rank, or a name unique to your realm &mdash; while still keeping everything on a player\'s profile.</p>' +
		        '<h3>How a Custom Title Differs from a Custom Award</h3>' +
		        '<p>The ORK has long supported <strong>Custom Awards</strong> for one-off honors. A Custom Title is the title-flavored version of that idea: it appears among a player\'s titles rather than their awards, and it can optionally be linked to a standard peerage or award so the ORK treats it as equivalent.</p>' +
		        '<h3>Aliasing a Custom Title</h3>' +
		        '<p>When an officer creates a Custom Title, they can choose to <strong>alias</strong> it to a standard award or peerage. Aliasing makes the Custom Title <em>count as</em> that core award for relationships such as belts and for reports. For example, a kingdom-specific knightly title aliased to a Knight peerage will be recognized as that knighthood throughout the ORK.</p>' +
		        '<ul>' +
		        '<li><strong>Alias of</strong> &mdash; an optional choice, organized into a <em>Peerage Ladder</em> group and an <em>Other Titles</em> group.</li>' +
		        '<li>Leave it set to <em>None</em> for a purely decorative title with no equivalency.</li>' +
		        '</ul>' +
		        '<h3>How Aliased Titles Appear</h3>' +
		        '<p>On a player\'s profile, an aliased Custom Title shows an &ldquo;aka&rdquo; line beneath it naming the standard award it stands in for, so everyone can see both the local name and what it equates to. If a Custom Title is aliased to a Knight peerage, the player also receives the matching belt treatment, exactly as if they held the standard knighthood.</p>' +
		        '<h3>Turning a Custom Award into a Custom Title</h3>' +
		        '<p>Officers can reconcile an existing entry when editing it. In the edit-award window, a <strong>Type</strong> choice lets you switch a custom entry between <strong>Custom Award</strong> and <strong>Custom Title</strong>. Choosing Custom Title reveals the <strong>Alias of</strong> dropdown so you can link it to a standard peerage or award at the same time. This is handy for cleaning up older records so a long-standing local honor finally counts the way it should.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Reach for an alias whenever a local title is meant to be the &ldquo;same thing&rdquo; as a standard one &mdash; that\'s what keeps belts, peerage counts, and reports accurate. Use an unaliased Custom Title for purely ceremonial names that shouldn\'t affect any of that.</blockquote>'
		    },
		    {
		      id: 'court-planner',
		      officer: true,
		      audience: 'officer',
		      since: '3.5.6',
		      related: ['smart-court', 'recommendations-manager', 'officer-scroll-printing', 'giving-awards'],
		      title: 'Court Planner',
		      body: '<h2>Court Planner</h2>' +
		        '<p>The <strong>Court Planner</strong> lets Monarchs, Regents, Prime Ministers and kingdom or park editors plan a court before it is held, run it live or from paper, and then write every grant to players\' records in one step. A court moves through three stages: <strong>Draft</strong>, <strong>Published</strong> and <strong>Complete</strong>.</p>' +
		        '<h3>Planning a Court</h3>' +
		        '<ol>' +
		        '<li>On your kingdom or park page, open the <strong>Admin Tasks</strong> tab and expand the <strong>Court Planner</strong> section. It lists the courts already planned.</li>' +
		        '<li>Click <strong>Plan a Court</strong>, give the court a name and date, and choose how it will be run (you can change this later).</li>' +
		        '<li>Open the court to start building its list.</li>' +
		        '</ol>' +
		        '<h3>Building the List</h3>' +
		        '<ul>' +
		        '<li><strong>Add from Recs</strong> &mdash; pull awards straight from pending recommendations. The recommendation\'s rank and reason come with it.</li>' +
		        '<li><strong>+ Award</strong> and <strong>+ Title</strong> &mdash; add an award or title for anyone, recommended or not.</li>' +
		        '<li><strong>+ Note</strong> &mdash; put non-award business on the order of court, such as announcements or an officer changeover. A note can name the people it is about.</li>' +
		        '</ul>' +
		        '<p>The <strong>Sort Order</strong> buttons arrange the list in one click: <strong>By Precedence</strong>, <strong>By Type</strong> or <strong>By Recipient</strong>. Then fine-tune by dragging a row by its grip handle or using its up and down arrows.</p>' +
		        '<h3>Row Details &amp; Court Notes</h3>' +
		        '<p>Expand a row, or click <strong>Expand all</strong>, to fill in its details. Changes save themselves a few seconds after you stop typing.</p>' +
		        '<ul>' +
		        '<li><strong>Public Comment</strong> &mdash; the citation for the award. It is published on the public Court Report and carried onto a Scrollery scroll. You can start from the recommendation\'s wording, rewrite it, or clear it. Public text boxes are tinted green with a megaphone icon.</li>' +
		        '<li><strong>Internal Notes</strong> &mdash; private notes for the monarchy, never published. Internal text boxes are tinted yellow with an eye-slash icon. After the court is complete, officers who could manage the court still see the note in the award\'s details on the player\'s profile, under <strong>Officer Only</strong>; the recipient never does.</li>' +
		        '<li><strong>Pass to Local</strong> &mdash; hand the award down to the recipient\'s home park to grant at their court.</li>' +
		        '<li><strong>Artisans</strong> &mdash; name who made the scroll and regalia so the herald can thank them and the Court Report can credit them.</li>' +
		        '</ul>' +
		        '<p>On a court held at a park, <strong>Edit Details</strong> sets the <strong>Court Type</strong>. A <strong>Kingdom Court</strong> stays at its park and event, but its awards are given by the kingdom and it appears on the kingdom\'s court list. Only kingdom officers can change it or record its grants.</p>' +
		        '<h3>Scrolls &amp; Regalia</h3>' +
		        '<p>Each row has two status chips, one for its scroll and one for its regalia. Click a chip to set its state. The <strong>Resource Planning</strong> tab lists every scroll and piece of regalia the court needs, with status bars and a place to assign who makes each one.</p>' +
		        '<h3>Publishing &amp; Running Court</h3>' +
		        '<p>When the list is final, click <strong>Publish</strong> and choose how the court will be run:</p>' +
		        '<ul>' +
		        '<li><strong>Run at Court</strong> &mdash; a live ceremony. Use <strong>Grant</strong> or <strong>Skip</strong> on each award as the herald calls it, from a phone if you like. Several officers can run court together and see each other\'s changes as they happen.</li>' +
		        '<li><strong>Lock as Plan</strong> &mdash; print the order of court now, and record the grants afterwards.</li>' +
		        '</ul>' +
		        '<p>You can switch between the two at any time after publishing. Every court has a recorder &mdash; the Prime Minister unless you choose someone else &mdash; who is reminded if the court is left unrecorded.</p>' +
		        '<h3>Printing the Court Packet</h3>' +
		        '<p><strong>Print Court Docs</strong> prints, one at a time or all together:</p>' +
		        '<ul>' +
		        '<li><strong>Order of Court</strong> &mdash; the running order for the herald</li>' +
		        '<li><strong>Court Record</strong> &mdash; a sheet for the recorder to mark during court</li>' +
		        '<li><strong>Prep Sheet</strong> &mdash; for scribes and regalia makers</li>' +
		        '<li><strong>Court Cards</strong> &mdash; one card per award or item of business, six to a page, cut apart so the herald holds a stack instead of sheets</li>' +
		        '</ul>' +
		        '<p>The court warns you if the plan has changed since the packet was printed.</p>' +
		        '<h3>Printing Scrollery Scrolls from the Planner</h3>' +
		        '<p>Set a line\'s scroll status to <strong>Scrollery Print</strong>, then click <strong>Print Scrollery scrolls</strong> to print all of those scrolls together in running order. The planner checks every line first, carries each line\'s Public Comment onto its scroll as the citation, and offers to mark the scrolls Complete afterwards. See <a href="#help/scrollery" class="orkdoc-xref" data-doc="scrollery">The Scrollery</a> for more.</p>' +
		        '<h3>Record Court &amp; Complete Court</h3>' +
		        '<p>After the court is held:</p>' +
		        '<ol>' +
		        '<li><strong>Record Court</strong> &mdash; if you worked from paper, open it and enter what happened to each line.</li>' +
		        '<li><strong>Mark all remaining Given</strong> &mdash; optionally record every line still outstanding in one click.</li>' +
		        '<li><strong>Complete Court</strong> &mdash; press it to write the grants to players\' records.</li>' +
		        '</ol>' +
		        '<p><strong>Nothing reaches a player\'s record until you press Complete Court.</strong> Completing writes the grants to the player registry, links any recommendations to the awards they produced, and publishes the court on the public <strong>Court Report</strong> under Reports on the kingdom and park pages. If nothing has been recorded yet, the Complete Court window says so and offers <strong>Record Court first</strong>.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Completing is final. A complete court cannot be reopened, edited or re-recorded, and a grant written to the registry can only be corrected by revoking the award on the player\'s record. Resolve anything questionable first.</blockquote>'
		    },
		    {
		      id: 'smart-court',
		      officer: true,
		      audience: 'officer',
		      since: '3.5.6',
		      related: ['court-planner', 'recommendations-manager', 'award-recommendations'],
		      title: 'Smart Court & the Ladder Award Grid',
		      body: '<h2>Smart Court &amp; the Ladder Award Grid</h2>' +
		        '<p>The <strong>Ladder Award Grid</strong> report shows every active player\'s rank in each ladder award at a glance. It is listed under Reports on kingdom and park pages, and includes <strong>Last Award</strong> and <strong>Last Sign-in</strong> columns (also in its CSV export). A <strong>New Players</strong> box lists players without ladder awards who have signed in at least twice in the past 90 days.</p>' +
		        '<p>The grid includes your kingdom\'s own ladder awards as well as the standard orders. A principality\'s grid also includes the ladder awards of its parent kingdom, so a rank earned under either is shown on one ladder.</p>' +
		        '<h3>Opening Smart Court</h3>' +
		        '<p>Officers who can plan courts can turn the grid into a court builder. Either click the <strong>Smart Court</strong> button on the Ladder Award Grid, or click <strong>Plan Court from Smart Grid</strong> in the <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a> section of the <strong>Admin Tasks</strong> tab.</p>' +
		        '<h3>Building a Court on the Grid</h3>' +
		        '<ul>' +
		        '<li>Click a player\'s cell to step them up one rank in that ladder. A <strong>+</strong> count shows how many ranks you have added. Matching recommendations are carried onto the court automatically.</li>' +
		        '<li>An <strong>R</strong> marker means the player has a recommendation above their current rank. A recommendation is linked to the planned award only when the ranks match exactly; if several match, the one with the most seconds is chosen, then the oldest.</li>' +
		        '<li>A <strong>crown</strong> means the player already has a line for that ladder on another open court. Hover it to see which.</li>' +
		        '<li>An <strong>hourglass</strong> beside a name marks someone who has signed in within 60 days but has gone more than 180 days without an award.</li>' +
		        '</ul>' +
		        '<h3>Ladder Limit Assist</h3>' +
		        '<p>If your park or region cannot give awards above a certain rank, choose that limit in <strong>Ladder Limit Assist</strong>. Cells at or above the limit are grayed out and any award above it is flagged in red. It is a guide only and never blocks you. Suspended players are hidden while Smart Court is on.</p>' +
		        '<h3>Saving to a Court</h3>' +
		        '<ol>' +
		        '<li><strong>Save to Court</strong> &mdash; click it once your ranks are marked on the grid.</li>' +
		        '<li><strong>Start a new court</strong> (name, date, an optional linked event, and whether it will be <strong>Run at Court</strong> or a <strong>Lock as Plan</strong> court) or <strong>Add to an existing court</strong> &mdash; choose one.</li>' +
		        '<li>The court opens in the <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a> for ordering, notes and printing.</li>' +
		        '</ol>' +
		        '<h3>Awards Planned on Future Courts</h3>' +
		        '<p>When you view another player\'s profile, an <strong>Awards Planned on Future Courts</strong> card lists any awards planned for them on courts you manage. It helps avoid planning the same award twice. Players never see this card on their own profile, so a planned award stays a surprise.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Smart Court is a fast way to catch players who are overdue for recognition. Turn it on before a coronation or midreign and sweep the grid for hourglasses and R markers.</blockquote>'
		    },
		    {
		      id: 'recommendations-manager',
		      officer: true,
		      audience: 'officer',
		      since: '3.5.6',
		      related: ['award-recommendations', 'court-planner', 'giving-awards'],
		      title: 'Recommendations Manager',
		      body: '<h2>Recommendations Manager</h2>' +
		        '<p>The <strong>Recommendations Manager</strong> lets officers work through a kingdom\'s or park\'s whole recommendation queue on one page. Click <strong>Manage Recs</strong> on the <strong>Recommendations</strong> tab of your kingdom or park page to open it.</p>' +
		        '<h3>Finding Recommendations</h3>' +
		        '<p>Matching recommendations for the same player and award are gathered into one row. Use the search box and filters to narrow the list:</p>' +
		        '<ul>' +
		        '<li><strong>Eligibility</strong> &mdash; <strong>Open Recs</strong>, <strong>Below Rec&rsquo;d</strong>, <strong>Non-Ladder</strong>, <strong>At or Above Rec&rsquo;d</strong>, <strong>All</strong> or <strong>Snoozed</strong></li>' +
		        '<li><strong>Court status</strong> &mdash; any court status, not on a court, on any court, or on a specific court</li>' +
		        '<li><strong>Park</strong> and <strong>rank</strong> filters</li>' +
		        '</ul>' +
		        '<p>The list can be sorted and exported to CSV. The CSV includes a Legend column, so you can see which recipients would be receiving a posthumous honor.</p>' +
		        '<h3>Acting on a Recommendation</h3>' +
		        '<p>From any row, or for several selected rows at once:</p>' +
		        '<ul>' +
		        '<li><strong>Grant</strong> &mdash; opens <strong>Grant Award</strong> pre-filled from the recommendation, including its rank. A recommendation closed by a grant is recorded as granted and linked to its award, so it cannot be granted twice.</li>' +
		        '<li><strong>Add to Court</strong> &mdash; puts the award on a court in the <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a>.</li>' +
		        '<li><strong>Pass down</strong> &mdash; (kingdom level) for an award higher than the park would normally give, this grants the recipient\'s park authority to award it at this level. The recommendation appears on the park\'s Recommendations tab under <strong>Delegated by the Kingdom</strong>, and the park\'s officers are notified.</li>' +
		        '<li><strong>Snooze</strong> &mdash; <strong>Snooze to Next Monarchy</strong> sets the recommendation aside until the Monarch or Regent at this level changes. <strong>Unsnooze</strong> returns it to the active list early. Only officers who can manage recommendations see that a recommendation is snoozed; everyone else sees a plain row.</li>' +
		        '<li><strong>Dismiss</strong> &mdash; for an award already given or one you have no plans to give. Dismissed recommendations are kept, and can be found and restored later.</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Officers with Edit authority (such as a Champion or Guildmaster of Reeves) can open the manager, but closing a recommendation &mdash; Grant, Dismiss or Restore &mdash; requires Create authority (Monarch, Regent or Prime Minister). For other officers those buttons are shown locked, with the reason in the tooltip.</blockquote>'
		    }
		  ]
		},

		{
		  id: 'scrolls',
		  title: 'Scrolls',
		  icon: 'fas fa-scroll',
		  articles: [
		    {
		      id: 'scrollery',
		      audience: 'player',
		      since: '3.5.8',
		      related: ['print-my-scrolls', 'officer-scroll-printing', 'scrollery-credits'],
		      title: 'The Scrollery',
		      body: '<h2>The Scrollery</h2>' +
		        '<p>The <strong>Scrollery</strong> prints award scrolls (certificates) straight from the award record. The recipient, rank, date, giver and issuing park all come from the award itself, so nothing is typed twice. Open <strong>Scrollery: Digital Scroll Builder</strong> under <strong>Reports and Utilities</strong> on the ORK home page (you must be logged in).</p>' +
		        '<h3>What the Scrollery Prints</h3>' +
		        '<ul>' +
		        '<li><strong>Ladder orders</strong> &mdash; Battle, Crown, Dragon, Flame, Garber, Griffin, Hydra, Jovius, Lion, Mask, Owl, Rose, Smith, Warrior, Zodiac and archery (printed under your kingdom\'s own name for it). Each order has its own design.</li>' +
		        '<li>A kingdom\'s own <strong>Custom Award</strong> and <strong>Custom Title</strong>, which print on a composed scroll you design in the Scrollery.</li>' +
		        '</ul>' +
		        '<p>Nothing else prints. Knighthoods, masterhoods, paragons, associate titles and noble titles are deliberately left to a scribe, and officer positions are jobs rather than honors. An award with no Print button is one of those &mdash; not a fault.</p>' +
		        '<h3>The Landing Page</h3>' +
		        '<p>Every logged-in player sees <strong>Print My Scrolls</strong>. Officers who may issue scrolls also see <strong>Print a Scroll</strong> and <strong>Print Scrolls in Bulk</strong>; if you hold office in more than one kingdom or park, choose which one to <strong>Issue for</strong>, since the issuing body\'s name and heraldry print on the scroll. ORK Admins get a search box to open the Scrollery for any kingdom or park.</p>' +
		        '<h3>Designing a Scroll</h3>' +
		        '<p>The <strong>Print a Scroll</strong> page reads top to bottom like the certificate. Work down it in order:</p>' +
		        '<ol>' +
		        '<li><strong>Award</strong> &mdash; choose the recipient and the award being honored.</li>' +
		        '<li><strong>Customize Design</strong> &mdash; heraldry (kingdom, park or recipient) and layout, recoloring the knot border or ribbon, plain paper instead of parchment for some designs, and for Custom Awards and Titles a composed scroll of backgrounds, borders and rank symbols.</li>' +
		        '<li><strong>Wording</strong> &mdash; the lettering <strong>Hand</strong> (each order has a default, or pick another), the flavor text and the citation. Flavor text uses the recipient\'s pronouns, which officers can override.</li>' +
		        '<li><strong>Signature Line</strong> &mdash; sign in a script hand, or upload a transparent PNG of a real signature. An uploaded signature stays in your browser and is never sent to the ORK.</li>' +
		        '<li><strong>Print</strong> &mdash; opens a preview first; nothing reaches the printer until you choose Print there.</li>' +
		        '</ol>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Scrolls print the recipient\'s <strong>current</strong> persona name. An award record keeps no persona of its own, so reprinting an old grant letters the name the player goes by today.</blockquote>'
		    },
		    {
		      id: 'print-my-scrolls',
		      audience: 'player',
		      since: '3.5.8',
		      related: ['scrollery', 'viewing-awards', 'officer-scroll-printing'],
		      title: 'Print My Scrolls',
		      body: '<h2>Print My Scrolls</h2>' +
		        '<p>Any player can print scrolls for awards on their own record. Click <strong>Print My Scrolls</strong> on the Awards tab of your own profile, or open the Scrollery and choose <strong>My Scrolls</strong>.</p>' +
		        '<h3>Printing</h3>' +
		        '<ol>' +
		        '<li>Choose a lettering <strong>Hand</strong> and whether to include <strong>Reason lines</strong> (ruled lines behind the citation). These carry onto every scroll you open from the list.</li>' +
		        '<li>View or print a single scroll from its row, or tick several rows and click <strong>Print selected</strong>. Tick one row, then shift-click another, to select everything between them.</li>' +
		        '<li>A preview opens in a new tab. Choose Print there when you are ready.</li>' +
		        '</ol>' +
		        '<p>Large selections open in batches, one tab each, because browsers stop drawing full-page scrolls past a couple of dozen at a time.</p>' +
		        '<h3>Why Some Awards Don\'t Appear</h3>' +
		        '<p>The list shows only the awards the Scrollery can draw: the ladder orders and your kingdom\'s Custom Awards and Custom Titles. Knighthoods, masterhoods, paragons, associate titles and noble titles are left to your kingdom\'s scribes on purpose, and offices are not printed at all. If one of those is missing, that is the reason &mdash; not a fault.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Your scroll prints your current persona name, even for an award you received years ago under a different name.</blockquote>'
		    },
		    {
		      id: 'officer-scroll-printing',
		      officer: true,
		      audience: 'officer',
		      since: '3.5.8',
		      related: ['scrollery', 'court-planner', 'giving-awards'],
		      title: 'Printing Scrolls as an Officer',
		      body: '<h2>Printing Scrolls as an Officer</h2>' +
		        '<p>Officers who may issue awards for a kingdom or park can print scrolls for the awards it grants &mdash; one at a time or a whole event at once.</p>' +
		        '<h3>The Scrolls Card</h3>' +
		        '<p>On your kingdom or park page, open the <strong>Admin Tasks</strong> tab. The <strong>Scrolls</strong> card has two links:</p>' +
		        '<ul>' +
		        '<li><strong>Print a Scroll</strong> &mdash; compose and print one scroll, choosing its design, wording and signature.</li>' +
		        '<li><strong>Print Scrolls in Bulk</strong> &mdash; print every scroll for an event or a date range in one pass.</li>' +
		        '</ul>' +
		        '<h3>Printing While Granting</h3>' +
		        '<p>After you grant a printable award in the <strong>Add Award</strong> window, a print button appears in the window\'s footer (&ldquo;Print the scroll for the award you just granted&rdquo;). On a player\'s Awards tab, award rows show a <strong>Print scroll</strong> button only where you are allowed to print, along with <strong>View scroll</strong> and <strong>Customize this scroll</strong>, which opens the composer filled in from that award.</p>' +
		        '<h3>Printing in Bulk</h3>' +
		        '<ol>' +
		        '<li>Under <strong>Find awards</strong>, pick an <strong>Event</strong>, a <strong>From</strong> / <strong>To</strong> date range, or both to narrow a large event. If an event is not in the list, use <strong>Can&rsquo;t find the event?</strong> to enter its id.</li>' +
		        '<li>Choose the lettering <strong>Hand</strong> and whether to include <strong>Reason lines</strong>, then click <strong>Find awards</strong>.</li>' +
		        '<li>Tick the scrolls you want (or select all on the page) and click <strong>Print selected</strong>.</li>' +
		        '</ol>' +
		        '<p>Only awards granted by your kingdom or park are listed &mdash; at a shared event, another group\'s awards are not included. A single print run is limited to <strong>200 scrolls</strong>; larger results come a page at a time with a link to the next. Runs open in batches of 25, one tab each, with a link per batch in case your browser blocks a pop-up.</p>' +
		        '<h3>Scrolls from the Court Planner</h3>' +
		        '<p>In the Court Planner, set a line\'s scroll status to <strong>Scrollery Print</strong> and use <strong>Print Scrollery scrolls</strong> to print the whole court in running order, with each line\'s citation. See <a href="#help/court-planner" class="orkdoc-xref" data-doc="court-planner">Court Planner</a>.</p>'
		    },
		    {
		      id: 'scrollery-credits',
		      audience: 'player',
		      since: '3.5.8',
		      related: ['scrollery', 'print-my-scrolls'],
		      title: 'Scrollery Credits',
		      body: '<h2>Scrollery Credits</h2>' +
		        '<p>The Scrollery began as the <strong>Arcanyst Scroll Generator</strong>, originally created, along with its initial artwork, by <strong>Valory Fox</strong> (aka Ash). Its flavor text is credited in Arcanyst to <strong>Kisa</strong> (Shelly Alexandra).</p>' +
		        '<p>Every certificate the ORK prints starts from that work. Thank you, Valory, and thank you to the Arcanyst.</p>'
		    }
		  ]
		},
		{
		  id: 'events',
		  title: 'Events',
		  icon: 'fas fa-calendar-alt',
		  articles: [
		    {
		      id: 'events-overview',
		      title: 'Events Overview',
		      audience: 'player',
		      related: ['rsvp-attendance', 'event-schedule-board', 'kingdom-events', 'park-events-players'],
		      body:'<h2>Events Overview</h2>' +
		        '<p>Events are organized gatherings in Amtgard, ranging from local park activities to large kingdom-wide campouts and wars. The ORK serves as the central calendar and record for all events.</p>' +
		        '<h3>Event Types</h3>' +
		        '<p>Events are organized by the level of group hosting them:</p>' +
		        '<ul>' +
		        '<li><strong>Kingdom Events</strong> &mdash; Large-scale events hosted by a kingdom, such as coronation events, midreigns, wars, and inter-kingdom gatherings.</li>' +
		        '<li><strong>Park Events</strong> &mdash; Events organized by a specific park, such as local tournaments, feasts, or special game days.</li>' +
		        '<li><strong>Unit Events</strong> &mdash; Events hosted by fighting companies, households, or other player units.</li>' +
		        '</ul>' +
		        '<h3>Event Details</h3>' +
		        '<p>Each event in the ORK includes:</p>' +
		        '<ul>' +
		        '<li><strong>Name</strong> &mdash; the event title</li>' +
		        '<li><strong>Description</strong> &mdash; details about the event (may include formatted text)</li>' +
		        '<li><strong>Start and End Dates</strong> &mdash; when the event takes place (with times)</li>' +
		        '<li><strong>Event Type</strong> &mdash; an optional type such as Coronation, Midreign, Day Event, Park Raid, Meeting, or Althing</li>' +
		        '<li><strong>Admission &amp; Fees</strong> &mdash; one or more admission tiers and their prices (a tier with no charge shows as "Free"), plus an optional ticket button</li>' +
		        '<li><strong>Location</strong> &mdash; street address, city, province, and postal code, with a map</li>' +
		        '<li><strong>Links</strong> &mdash; optional external links such as registration, rules, or a Discord server</li>' +
		        '<li><strong>Heraldry and banner</strong> &mdash; an optional event logo and a custom hero banner</li>' +
		        '<li><strong>Weather</strong> &mdash; a forecast for the venue as the event gets close</li>' +
		        '</ul>' +
		        '<h3>The Event Page Tabs</h3>' +
		        '<p>Every event page is a planning workspace organized into tabs:</p>' +
		        '<ul>' +
		        '<li><strong>Details</strong> &mdash; the description, the <strong>Admission &amp; Fees</strong> card (with a ticket button such as <strong>Buy Tickets</strong> when the organizers have added one), and any <strong>Links</strong></li>' +
		        '<li><strong>Schedule</strong> &mdash; everything happening at the event, shown as a <strong>Board</strong> or a <strong>List</strong> (see <a href="#help/event-schedule-board" class="orkdoc-xref" data-doc="event-schedule-board">The Event Schedule Board</a>)</li>' +
		        '<li><strong>Feast</strong> &mdash; meals with their menus, costs, dietary notes, and allergens</li>' +
		        '<li><strong>Attendance</strong> &mdash; who has signed in to the event</li>' +
		        '<li><strong>RSVPs</strong> &mdash; how many players are Going or Interested</li>' +
		        '<li><strong>Staff</strong> &mdash; the people running the event and their roles</li>' +
		        '<li><strong>Map</strong> &mdash; an embedded map of the venue with an <strong>Open in Maps</strong> button (when the event has a location)</li>' +
		        '<li><strong>Admin Tasks</strong> &mdash; only visible to people who can manage the event</li>' +
		        '</ul>' +
		        '<h3>Finding Events</h3>' +
		        '<p>You can find events listed on kingdom and park profile pages under the <strong>Events</strong> tab, as a list, a calendar, or a map. Clicking an event on the calendar opens a quick-look popup with its dates, host park, description, and RSVP buttons; click <strong>See Full Details</strong> to open the full event page. On the kingdom Events tab, a crown icon shows when the Kingdom Monarch or Regent has RSVP\'d to an event.</p>' +
		        '<h3>Sharing an Event</h3>' +
		        '<p>On an event\'s detail page, click the <strong>Share</strong> button to copy a direct link to the event to your clipboard. You can then paste it into a message, email, or social media post so others can find the event quickly.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Check your kingdom\'s event listings regularly to stay up to date on upcoming gatherings in your area.</blockquote>'
		    },
		    {
		      id: 'creating-events',
		      officer: true,
		      title: 'Creating Events',
		      audience: 'officer',
		      related: ['event-planning', 'event-schedule-board', 'event-signin-links', 'kingdom-events'],
		      body: '<h2>Creating Events</h2>' +
		        '<p>Officers with event management authority can create new events in the ORK. This is typically available to kingdom and park officers.</p>' +
		        '<h3>Creating a New Event</h3>' +
		        '<ol>' +
		        '<li><strong>Add Event</strong> &mdash; click it on a kingdom or park\'s Events tab. The window that opens first asks what you are adding:' +
		        '<ul>' +
		        '<li><strong>Amtgard Event</strong> &mdash; a full event with its own page, RSVPs, sign-ins, schedule, staff, and feast.</li>' +
		        '<li><strong>Calendar Item</strong> &mdash; a lightweight calendar entry (see <a href="#help/kingdom-events" class="orkdoc-xref" data-doc="kingdom-events">Kingdom Events &amp; Calendar</a>).</li>' +
		        '</ul></li>' +
		        '<li><strong>Name</strong> and dates &mdash; for an Amtgard Event, give it a name and its start and end dates.</li>' +
		        '<li><strong>Host Park</strong> &mdash; from a kingdom, this is optional; leave it blank for a kingdom-level event.</li>' +
		        '</ol>' +
		        '<h3>Copy From a Past Event</h3>' +
		        '<p>Running the same event again?</p>' +
		        '<ol>' +
		        '<li><strong>Copy from past event</strong> &mdash; open it and pick the source event.</li>' +
		        '<li>Tick what to bring along: <strong>Event Details</strong> (description, address, fees, links), <strong>Schedule</strong>, <strong>Staff</strong>, <strong>Feast</strong>, and <strong>Banner</strong>. Use <strong>Select all</strong> to take everything.</li>' +
		        '</ol>' +
		        '<p>Banned or deactivated staff are skipped.</p>' +
		        '<h3>Filling In the Details</h3>' +
		        '<p>On the event page, click <strong>Edit Details</strong> to open the <strong>Edit Event Details</strong> window. It is organized into sections:</p>' +
		        '<ul>' +
		        '<li><strong>Event Name &amp; Type</strong> &mdash; the name and an optional <strong>Event Type</strong> (Coronation, Midreign, Endreign, Crown Qualifications, Day Event, Park Raid, Meeting, Althing, Interkingdom Event, Weaponmaster, Warmaster, Dragonmaster, or Other).</li>' +
		        '<li><strong>Dates</strong> &mdash; the start and end date and time.</li>' +
		        '<li><strong>Admission &amp; Fees</strong> &mdash; click <strong>Add Fee</strong> once for each admission tier (for example, adult, child, or feast-included) and give each one a price. You can also add a ticket link with a <strong>Label</strong> (default <strong>Buy Tickets</strong>) and a <strong>URL</strong> for online ticketing or payments; it appears as a button inside the Fees card.</li>' +
		        '<li><strong>Description</strong> &mdash; details about the event. Click <strong>Help Me Write&hellip;</strong> for a starter outline instead of a blank box.</li>' +
		        '<li><strong>External Links</strong> &mdash; click <strong>Add Link</strong> for registration pages, rules, a Discord server, and so on.</li>' +
		        '<li><strong>Location</strong> and <strong>Map Link</strong> &mdash; the venue address, which drives the map and the weather forecast.</li>' +
		        '</ul>' +
		        '<h3>Draft Events</h3>' +
		        '<p>An event in <strong>Draft</strong> is hidden from members and carries a DRAFT pill in the Events list. Click <strong>Publish</strong> on the event page to make it visible.</p>' +
		        '<h3>Planning the Rest</h3>' +
		        '<p>Once the event exists, build out its schedule, staff, and feast from the event page tabs. See <a href="#help/event-planning" class="orkdoc-xref" data-doc="event-planning">Event Planning: Schedule, Staff &amp; Feast</a>, <a href="#help/event-schedule-board" class="orkdoc-xref" data-doc="event-schedule-board">The Event Schedule Board</a>, and <a href="#help/event-signin-links" class="orkdoc-xref" data-doc="event-signin-links">Event Sign-In Links &amp; QR Codes</a>.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> You must be logged in with appropriate officer authority to create events. Event Staff with the manage capability can also edit an event\'s details. If you do not see the creation option, contact your kingdom or park officers.</blockquote>'
		    },
		    {
		      id: 'rsvp-attendance',
		      title: 'RSVP & Event Attendance',
		      audience: 'player',
		      related: ['events-overview', 'event-signin-links', 'how-attendance-works', 'event-planning'],
		      body:'<h2>RSVP & Event Attendance</h2>' +
		        '<p>The ORK allows players to indicate their plans for upcoming events and tracks actual attendance for events that have occurred.</p>' +
		        '<h3>RSVPing to Events</h3>' +
		        '<p>When viewing an event with upcoming dates, logged-in players can RSVP to indicate their plans:</p>' +
		        '<ul>' +
		        '<li><strong>Going</strong> &mdash; You plan to attend the event.</li>' +
		        '<li><strong>Interested</strong> &mdash; You are considering attending but have not committed.</li>' +
		        '</ul>' +
		        '<ol>' +
		        '<li><strong>RSVP</strong> &mdash; click the button on the event\'s date entry.</li>' +
		        '<li><strong>Going</strong> or <strong>Interested</strong> &mdash; pick the one that fits your plans.</li>' +
		        '</ol>' +
		        '<p>You can change or remove your RSVP at any time by clicking the button again &mdash; it toggles on and off. You can also RSVP straight from the Events list on a kingdom or park page, or from the quick-look popup that opens when you click an event on the calendar.</p>' +
		        '<h3>Your RSVPs</h3>' +
		        '<p>Events you have RSVP\'d to are listed on your <strong>My Amtgard</strong> dashboard and in the <strong>Event RSVPs</strong> card on your profile. An event stays on that list until its last day is over, not just until it starts, so on the day you can use it to jump straight to the event you are standing at.</p>' +
		        '<h3>RSVP Counts</h3>' +
		        '<p>Each event displays a count of how many players are Going or Interested. This helps the community gauge interest and helps event organizers plan accordingly.</p>' +
		        '<h3>RSVP List (Event Managers)</h3>' +
		        '<p>People who can manage the event\'s attendance see the full list on the <strong>RSVPs</strong> tab, with a <strong>Filter by name&hellip;</strong> box, CSV export, and print. Each row shows the player, their <strong>Kingdom</strong> and <strong>Park</strong>, their <strong>Status</strong> (Going or Interested), and a <strong>Waivered?</strong> column showing whether their profile is marked as having a waiver. Follow your kingdom, park, or event policy for confirming waivers at check-in.</p>' +
		        '<h3>Checking In From the RSVP List</h3>' +
		        '<p>Once sign-ins are open, each RSVP row has quick check-in buttons:</p>' +
		        '<ul>' +
		        '<li><strong>Check-in as [class]</strong> &mdash; signs the player in as the class they last played, in one click</li>' +
		        '<li><strong>Check-in as...</strong> &mdash; opens a window to pick a different class</li>' +
		        '</ul>' +
		        '<p>Set the <strong>Sign-in Credits</strong> box in the column header before you start; quick check-ins use that number. Checked-in players show <strong>Checked In</strong>.</p>' +
		        '<h3>Recording Event Attendance</h3>' +
		        '<p>Event attendance is separate from RSVPs. People with attendance authority for the event can record who actually attended and what class they played on the <strong>Attendance</strong> tab, using the <strong>Add Attendance</strong> form (Player, Class, Credits). Sign-ins open 24 hours before the event start time; until then the page shows when they can be processed. Players can also sign themselves in with a QR code (see <a href="#help/event-signin-links" class="orkdoc-xref" data-doc="event-signin-links">Event Sign-In Links &amp; QR Codes</a>).</p>' +
		        '<h3>Which Date a Sign-In Gets</h3>' +
		        '<p>Every check-in on the event page &mdash; the Attendance tab form and both RSVP check-in buttons &mdash; is dated by the same rule: <strong>today</strong> while the event is running, otherwise the <strong>event\'s first day</strong>. So if you catch up on sign-ins a week after a tournament, they are still credited to the event\'s dates, not to the day you entered them.</p>' +
		        '<p>For past events, the RSVP buttons are hidden and replaced with a static attendance count showing how many players attended.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> RSVPing helps event organizers estimate turnout for food, supplies, and site fees. Even an "Interested" RSVP is helpful information.</blockquote>'
		    },
		    {
		      id: 'event-planning',
		      officer: true,
		      title: 'Event Planning: Schedule, Staff & Feast',
		      audience: 'officer',
		      since: '3.5.3',
		      related: ['event-schedule-board', 'creating-events', 'event-signin-links', 'profile-sections'],
		      body:'<h2>Event Planning: Schedule, Staff &amp; Feast</h2>' +
		        '<p>Every event page doubles as a planning workspace. Organizers can build the schedule, appoint staff with exactly the powers they need, and plan the feast, all on the event itself.</p>' +
		        '<h3>Building the Schedule</h3>' +
		        '<p>On the <strong>Schedule</strong> tab, click <strong>Add Schedule Item</strong>. Each item has:</p>' +
		        '<ul>' +
		        '<li><strong>Title</strong>, <strong>Start Time</strong>, and <strong>End Time</strong> &mdash; items can run past midnight or across several days, and the end time shows its weekday when it lands on a different day</li>' +
		        '<li><strong>Location</strong> &mdash; where on site it happens (for example, "North Field")</li>' +
		        '<li><strong>Primary Category</strong> and an optional <strong>Secondary Category</strong> &mdash; Administrative, Tournament, Battlegame, Arts and Sciences, Class, Feast and Food, Court, Meeting, Roleplay and Quests, or Other. Categories color-code the schedule and let visitors filter it.</li>' +
		        '<li><strong>Item Lead(s)</strong> &mdash; the people running the activity, linked to their profiles</li>' +
		        '<li><strong>Description</strong> &mdash; any extra details</li>' +
		        '</ul>' +
		        '<p>The List view groups items by day with <strong>Start</strong>, <strong>End</strong>, <strong>Title</strong>, <strong>Location</strong>, <strong>Lead(s)</strong>, and <strong>Description</strong> columns. Use the pencil to edit an item or &times; to remove it. For faster entry, see <a href="#help/event-schedule-board" class="orkdoc-xref" data-doc="event-schedule-board">The Event Schedule Board</a>.</p>' +
		        '<h3>Event Staff</h3>' +
		        '<ol>' +
		        '<li><strong>Add Staff</strong> &mdash; click it on the <strong>Staff</strong> tab.</li>' +
		        '<li><strong>Role</strong> &mdash; enter the job, for example Autocrat or Gate Staff.</li>' +
		        '<li><strong>Player</strong> &mdash; choose who holds it.</li>' +
		        '<li>Tick the powers they should have:</li>' +
		        '</ol>' +
		        '<ul>' +
		        '<li><strong>Can manage event details</strong> &mdash; edit the event\'s details, artwork, and settings</li>' +
		        '<li><strong>Can manage attendance</strong> &mdash; sign players in, use the RSVP check-in buttons, and generate sign-in links</li>' +
		        '<li><strong>Can manage schedule</strong> &mdash; add, edit, and remove schedule items</li>' +
		        '<li><strong>Can manage feast</strong> &mdash; add, edit, and remove feast items and see the Dietary Summary</li>' +
		        '</ul>' +
		        '<p>The powers stack, so you can appoint a feastcrat or gatecrat without making them a park officer. Someone can run the schedule and the feast but not touch attendance, exactly as you set it. A staff member who can manage the feast but not the schedule can change feast items only; other schedule items stay read-only for them.</p>' +
		        '<p><strong>Category lead for</strong> lets a staff member lead one or more schedule categories: new schedule items in those categories list that person as lead automatically. You can still remove them from any single item. Leading a category does not grant any permission by itself.</p>' +
		        '<p>The staff table shows each person\'s <strong>Role</strong>, the categories they <strong>Lead</strong>, and a check or cross under <strong>Can Manage</strong>, <strong>Attendance</strong>, <strong>Schedule</strong>, and <strong>Feast</strong>. Anyone can see who is on staff; only people who can manage the event or its attendance can add, edit, or remove staff.</p>' +
		        '<h3>Admission Tiers and Tickets</h3>' +
		        '<p>In <strong>Edit Details</strong>, the <strong>Admission &amp; Fees</strong> section takes as many tiers as you need, each with its own price. Add a ticket link there too, and visitors get a <strong>Buy Tickets</strong> button (or your own label) right in the event\'s Fees card.</p>' +
		        '<h3>Planning the Feast</h3>' +
		        '<p>Feast and food are part of the schedule: a feast item is a schedule item in the <strong>Feast and Food</strong> category. Click <strong>Add Feast Item</strong> on the <strong>Feast</strong> tab and fill in the time and place along with:</p>' +
		        '<ul>' +
		        '<li><strong>Menu</strong> &mdash; what is being served</li>' +
		        '<li><strong>Cost</strong> &mdash; the price of the meal (shown as "Free" when it is zero)</li>' +
		        '<li><strong>Dietary</strong> &mdash; tick options such as Vegetarian Option, Vegan Option, Gluten-Free Option, Kosher, or Halal</li>' +
		        '<li><strong>Contains Allergens</strong> &mdash; tick the allergens in the food (Dairy, Eggs, Fish, Shellfish, Tree Nuts, and more); they show as warning tags on the meal</li>' +
		        '</ul>' +
		        '<p>Each meal appears as a card on the Feast tab, and feast items on the Schedule tab show a small scroll icon when they have a menu.</p>' +
		        '<h3>Dietary Summary</h3>' +
		        '<p>People who can manage the feast see a <strong>Dietary Summary</strong> card on the Feast tab. It totals the dietary preferences that checked-in and RSVP\'d players have set on their profiles &mdash; <strong>Diet</strong> (such as Vegetarian, Vegan, Halal, or Kosher), <strong>Won\'t Eat</strong> (such as No Pork or No Shellfish), and <strong>Allergens</strong> split into Severe and Mild &mdash; and shows how many players have no restrictions or have not set preferences. Players who opted in to sharing their name are listed under <strong>Named Attendees (opted in)</strong>. Print the summary or download it as CSV for the kitchen.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Encourage attendees to fill in the Dietary Preferences card on their profile before the event. Their answers carry to every feast they RSVP to or sign in at.</blockquote>'
		    },
		    {
		      id: 'event-schedule-board',
		      title: 'The Event Schedule Board',
		      audience: 'player',
		      since: '3.5.7',
		      related: ['event-planning', 'events-overview', 'creating-events'],
		      body:'<h2>The Event Schedule Board</h2>' +
		        '<p>The <strong>Schedule</strong> tab on every event page can be shown two ways. Use the <strong>Board</strong> and <strong>List</strong> buttons at the top to switch.</p>' +
		        '<h3>Reading the Board</h3>' +
		        '<ul>' +
		        '<li>All of the event\'s days appear side by side, with each item color-coded by its category.</li>' +
		        '<li>The category legend doubles as a filter &mdash; click a category to show or hide it.</li>' +
		        '<li>During the event, a line marks the current time, and a <strong>Now</strong> / <strong>Next</strong> strip above both the board and the list shows what is happening and what is coming up.</li>' +
		        '<li>Click any item to see its details in a popup, including its location and leads.</li>' +
		        '<li>Long administrative and feast items (six hours or more, such as troll, gate, or tavern) are drawn as narrow rails down the side of their day so they don\'t squeeze everything else.</li>' +
		        '</ul>' +
		        '<h3>Sharing the Schedule</h3>' +
		        '<ul>' +
		        '<li><strong>Copy link</strong> &mdash; copies a link that opens the schedule in the exact view you are looking at.</li>' +
		        '<li><strong>Share as image</strong> &mdash; makes a picture of the board to post: <strong>Download PNG</strong> for every day, or download or copy a single day, which is laid out wider so it reads well on a phone.</li>' +
		        '</ul>' +
		        '<h3>Quick Schedule Mode (Organizers)</h3>' +
		        '<p>People who can manage the schedule see a <strong>Quick schedule mode</strong> button.</p>' +
		        '<ol>' +
		        '<li><strong>Quick schedule mode</strong> &mdash; click it to start typing items straight onto the board.</li>' +
		        '<li>Type your items. Changes save as you go, with <strong>Undo</strong> and <strong>Redo</strong> if you need them.</li>' +
		        '<li><strong>Done</strong> &mdash; click it when you are finished. There is no separate publish step.</li>' +
		        '</ol>' +
		        '<p>A single typed line can carry the whole item. For example:</p>' +
		        '<p><code>sat 10-11:30a Ditch #bg @Luna at North Field "Bring a shield"</code></p>' +
		        '<p>That reads as Saturday, 10:00 to 11:30 AM, titled Ditch, in the Battlegame category, led by Luna, at North Field, with a description. Evening activities like <code>feast 7-9</code> are read as PM. You can also write things like <code>all day</code>, <code>all weekend</code>, <code>Sat 9a to Sun 2p</code>, <code>9a Troll until 5p</code>, <code>every day</code>, or several items in one line separated by semicolons. The <strong>Schedule entry help</strong> panel lists everything it understands, with examples.</p>' +
		        '<p>On the board you can also drag items to move them, drag an edge to resize, select several at once, duplicate, and copy and paste.</p>' +
		        '<h3>Starting Faster</h3>' +
		        '<ul>' +
		        '<li><strong>Paste lines of text</strong> &mdash; paste a list (for example, a Discord post), check the <strong>Preview</strong>, and click <strong>Add all</strong>.</li>' +
		        '<li><strong>Start from a past event</strong> &mdash; copy another event\'s schedule in as a starting point.</li>' +
		        '<li><strong>Copy schedule as text</strong> &mdash; copy the schedule out as plain lines.</li>' +
		        '</ul>' +
		        '<p>When a schedule is empty, organizers see <strong>Build the schedule</strong> and <strong>Start from a past event</strong> buttons to get going.</p>' +
		        '<h3>Working Together</h3>' +
		        '<p>Several organizers can edit at once. If someone else changed or deleted an item since you loaded it, the board tells you instead of overwriting their work. Overlapping items get conflict badges so clashes are easy to spot.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Category leads set on the Staff tab are filled in automatically when you add an item in that category. See <a href="#help/event-planning" class="orkdoc-xref" data-doc="event-planning">Event Planning: Schedule, Staff &amp; Feast</a>.</blockquote>'
		    },
		    {
		      id: 'event-signin-links',
		      officer: true,
		      title: 'Event Sign-In Links & QR Codes',
		      audience: 'officer',
		      since: '3.5.3',
		      related: ['rsvp-attendance', 'park-attendance', 'how-attendance-works', 'amtgard-classes'],
		      body:'<h2>Event Sign-In Links &amp; QR Codes</h2>' +
		        '<p>Instead of typing in every player, you can let players sign themselves in by scanning a QR code. Players scan, log in, pick their class, and their credits are recorded automatically.</p>' +
		        '<h3>Making an Event Sign-In Link</h3>' +
		        '<ol>' +
		        '<li>On the event\'s <strong>Attendance</strong> tab, click <strong>Sign-In Link</strong>. (You need to be able to manage the event\'s attendance, and sign-ins must be open &mdash; that is, within 24 hours of the start or later.)</li>' +
		        '<li>Enter the <strong>Credits per sign-in</strong>. This is set per link, so you can make a 1-credit link for one day and a different one for another.</li>' +
		        '<li>Click <strong>Generate</strong>. Copy the URL with <strong>Copy</strong>, or click <strong>QR</strong> to show a <strong>Scan to Sign In</strong> code you can display or download as an image.</li>' +
		        '</ol>' +
		        '<p>An event sign-in link expires 24 hours after the event ends. Once the event has ended, new links can no longer be generated. The <strong>Active Links</strong> list in the same window shows every live link with its expiry time and credits, and lets you revoke one early.</p>' +
		        '<h3>Park Sign-In Links</h3>' +
		        '<p>Park officers can make the same kind of link for a park day:</p>' +
		        '<ol>' +
		        '<li><strong>Enter Attendance</strong> &mdash; open the park\'s attendance window.</li>' +
		        '<li><strong>Sign-in Link</strong> &mdash; open that tab.</li>' +
		        '<li><strong>Duration (hrs)</strong> and <strong>Credits</strong> &mdash; set how long the link lasts (default 3 hours) and what each sign-in earns.</li>' +
		        '<li><strong>Generate</strong> &mdash; click it to make the link.</li>' +
		        '</ol>' +
		        '<p>Park links can be copied, shown as a QR code, or revoked with <strong>Revoke</strong>, and also appear under Active Links.</p>' +
		        '<h3>What Players See</h3>' +
		        '<ul>' +
		        '<li>A logged-in player who opens the link picks the class to sign in as. Each class shows their current level and how many credits until the next one (for example, "Warrior &middot; L4 &middot; 5 to L5").</li>' +
		        '<li>Someone who is not logged in sees a card naming the park or event, its kingdom, the credits, and roughly how long the link is good for, with a <strong>Log in</strong> button that brings them back to the link afterwards.</li>' +
		        '<li>Posted in Discord or another chat app, the link unfurls as that same card. An expired or invalid link says it is unavailable.</li>' +
		        '<li>A player who has already signed in through the link can come back and change their class without earning a second credit.</li>' +
		        '</ul>' +
		        '<h3>Self-Registration QR for Newcomers</h3>' +
		        '<p>For brand-new players who don\'t have an ORK account yet, park officers can use a self-registration code:</p>' +
		        '<ol>' +
		        '<li><strong>Add Player</strong> &mdash; open it on the park\'s Players tab.</li>' +
		        '<li><strong>Self Registration</strong> &mdash; click it to show the code.</li>' +
		        '<li>The newcomer scans the code on their own phone and creates their account.</li>' +
		        '</ol>' +
		        '<p>They are checked in on the spot with a Color credit for today, so they show up in active player lists. You can change the class later.</p>' +
		        '<ul>' +
		        '<li>The code runs on a countdown timer (about 15 minutes) and can only be used once. When it expires, click <strong>Regenerate</strong> for a fresh one.</li>' +
		        '<li>Someone who already has an account and scans it is told they don\'t need to register again.</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Do not distribute the self-registration QR code. It is designed for in-person registration only &mdash; show it on your own screen rather than posting it.</blockquote>'
		    }
		  ]
		},
		{
		  id: 'attendance',
		  title: 'Attendance',
		  icon: 'fas fa-clipboard-check',
		  articles: [
		    {
		      id: 'how-attendance-works',
		      title: 'How Attendance Works',
		      audience: 'player',
		      related: ['park-attendance', 'amtgard-classes', 'attendance-reports', 'event-signin-links'],
		      body:'<h2>How Attendance Works</h2>' +
		        '<p>Attendance tracking is a fundamental part of the ORK system. Every time a player participates in Amtgard &mdash; whether at a regular park day, a kingdom event, or a special gathering &mdash; that participation can be recorded as an attendance entry.</p>' +
		        '<h3>What Gets Recorded</h3>' +
		        '<p>Each attendance entry captures:</p>' +
		        '<ul>' +
		        '<li><strong>Player</strong> &mdash; who attended (selected by persona search)</li>' +
		        '<li><strong>Date</strong> &mdash; the date of attendance</li>' +
		        '<li><strong>Class Played</strong> &mdash; the Amtgard class the player participated as</li>' +
		        '<li><strong>Credits</strong> &mdash; the number of credits earned (defaults to 1)</li>' +
		        '<li><strong>Park / Kingdom</strong> &mdash; where attendance was recorded</li>' +
		        '<li><strong>Event</strong> &mdash; optionally linked to a specific event</li>' +
		        '</ul>' +
		        '<h3>Entry Points</h3>' +
		        '<p>There are three main places where attendance is recorded:</p>' +
		        '<ul>' +
		        '<li><strong>Park Attendance</strong> &mdash; The most common method. Officers enter attendance for players at regular park days. Accessible from a park\'s attendance page (see <a href="#help/park-attendance" class="orkdoc-xref" data-doc="park-attendance">Recording Park Attendance</a>).</li>' +
		        '<li><strong>Kingdom Attendance</strong> &mdash; Kingdom-level officers can record attendance for kingdom-wide activities.</li>' +
		        '<li><strong>Event Attendance</strong> &mdash; Event managers can record attendance for specific events. Sign-ins open 24 hours before the event starts.</li>' +
		        '</ul>' +
		        '<h3>Online Sign-Ins</h3>' +
		        '<p>Many parks and kingdoms hold online gatherings, such as Discord hangouts or online arts days, alongside their in-person park days. Each sign-in can be marked as <strong>online</strong> when it is entered:</p>' +
		        '<ul>' +
		        '<li><strong>Entering attendance</strong> &mdash; The attendance forms on park, event, and player pages have an <strong>Online?</strong> switch. Everything you add while it is on is recorded as online. On a park, the switch turns on by itself when the date matches one of the park\'s online park days (you\'ll see the hint &ldquo;Online park day&rdquo;); you can always flip it.</li>' +
		        '<li><strong>Sign-in links</strong> &mdash; When you create a sign-in link, the <strong>Online?</strong> switch decides whether everyone who signs in through it is recorded as online. Park sign-in links start with the switch <strong>on</strong>, with a reminder: &ldquo;Not for an online event? Disable this.&rdquo; Event sign-in links start with it off. Players who open an online link see <strong>Online sign-in</strong> on the sign-in page.</li>' +
		        '<li><strong>Fixing mistakes</strong> &mdash; When editing an attendance entry, officers can switch the online setting on or off.</li>' +
		        '</ul>' +
		        '<p>Online sign-ins show a small wifi icon in attendance lists. They count exactly like in-person sign-ins for class credits, levels, and active status.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Kingdoms whose Corpora count only in-person attendance for voting can turn off the <strong>Count Online Attendance</strong> kingdom setting. When it is off, online sign-ins are left out of <a href="#help/voting-eligibility" class="orkdoc-xref" data-doc="voting-eligibility">Voting Eligibility</a> only. Class credits, active status, player records, other reports, and attendance history are not affected.</blockquote>' +
		        '<h3>Why Attendance Matters</h3>' +
		        '<p>Credits earned through attendance contribute directly to your <strong>class levels</strong>. As you accumulate credits in a class, your level in that class increases, unlocking new abilities in the game. Attendance is also used to determine eligibility for certain awards and titles.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Make sure your attendance is recorded each time you play. If you notice a missing entry, ask your park officers to add it.</blockquote>'
		    },
		    {
		      id: 'amtgard-classes',
		      title: 'Amtgard Classes',
		      audience: 'player',
		      related: ['how-attendance-works', 'bonus-credits', 'profile-sections'],
		      body:'<h2>Amtgard Classes</h2>' +
		        '<p>When attendance is recorded, each player selects the class they played that day. The ORK tracks these class credits over time to determine your class levels. Classes in Amtgard are designed so that each one brings a unique and valuable set of skills to the field which can be used as part of a team.</p>' +
		        '<h3>Magic Users</h3>' +
		        '<p>Magic Users have access to a broad array of magical abilities. They purchase spells from a point-based system, gaining new options at each level.</p>' +
		        '<ul>' +
		        '<li><strong>Bard</strong> &mdash; battlefield control, with a focus on enhancing allies while hindering enemies</li>' +
		        '<li><strong>Druid</strong> &mdash; versatile support and fighting, with a focus on empowering allies and hindering enemies</li>' +
		        '<li><strong>Healer</strong> &mdash; support and protection, with a focus on restoring and fortifying allies</li>' +
		        '<li><strong>Wizard</strong> &mdash; powerful ranged offense and battlefield control, with a focus on damaging and disrupting enemies</li>' +
		        '</ul>' +
		        '<h3>Martial Classes</h3>' +
		        '<p>Martial classes have fewer but more focused abilities, paired with expanded equipment availability including heavier armor, shields, and a wider range of weapons.</p>' +
		        '<ul>' +
		        '<li><strong>Anti-Paladin</strong> &mdash; aggressive front-line combat, with a focus on offense and disrupting enemies (reserved class; requires 6th level in at least one other class)</li>' +
		        '<li><strong>Archer</strong> &mdash; ranged combat, with a focus on strategic use of enhanced arrows</li>' +
		        '<li><strong>Assassin</strong> &mdash; high-mobility stealth-based play, with a focus on precision and hit-and-run tactics</li>' +
		        '<li><strong>Barbarian</strong> &mdash; aggressive front-line fighting, with a focus on melee combat and endurance</li>' +
		        '<li><strong>Monk</strong> &mdash; support and skirmishing, with a focus on melee combat and supporting allies</li>' +
		        '<li><strong>Paladin</strong> &mdash; support and tank roles, with a focus on defense and healing (reserved class; requires 6th level in at least one other class)</li>' +
		        '<li><strong>Scout</strong> &mdash; versatile support and control, with a focus on mobility and disruption</li>' +
		        '<li><strong>Warrior</strong> &mdash; frontline combat and resilience, with a focus on durability and disruption</li>' +
		        '</ul>' +
		        '<h3>Other Classes</h3>' +
		        '<ul>' +
		        '<li><strong>Color</strong> &mdash; a catch-all class for members who do not participate in the combat portion of the game, but provide logistics, leadership, and support (e.g. water bearers, heralds, event organizers)</li>' +
		        '<li><strong>Monster</strong> &mdash; a special class representing creatures from imagination or legend, playable only in games where the game designer and local monarch have given permission; your level determines which monsters you may portray</li>' +
		        '<li><strong>Peasant</strong> &mdash; the default class for players who do not meet the garb requirement for any other class; limited to daggers and short weapons with no armor, shields, or abilities</li>' +
		        '<li><strong>Reeve</strong> &mdash; the judges and referees of the game who ensure rules are followed and the game is run fairly; identified by a black-and-white sash or other high-visibility garb</li>' +
		        '</ul>' +
		        '<h3>Credits and Levels</h3>' +
		        '<p>As you accumulate attendance credits in a class, your level in that class increases. Only one credit may be given on a single day. All classes gain new levels at the following rate:</p>' +
		        '<ul>' +
		        '<li><strong>1st Level</strong> &mdash; fewer than 5 credits</li>' +
		        '<li><strong>2nd Level</strong> &mdash; 5 to 11 credits</li>' +
		        '<li><strong>3rd Level</strong> &mdash; 12 to 20 credits</li>' +
		        '<li><strong>4th Level</strong> &mdash; 21 to 33 credits</li>' +
		        '<li><strong>5th Level</strong> &mdash; 34 to 52 credits</li>' +
		        '<li><strong>6th Level</strong> &mdash; 53 or more credits</li>' +
		        '</ul>' +
		        '<p><strong>Bonus credits</strong> &mdash; class credits your kingdom or park grants for something other than attendance, such as answering a survey &mdash; also count toward these levels. They are not attendance. See <a href="#help/bonus-credits" class="orkdoc-xref" data-doc="bonus-credits">Bonus Credits</a>.</p>' +
		        '<p>Your current class levels are visible on your player profile under the <strong>Class Levels</strong> section. Reaching the highest level in a class may qualify you for the distinction of <strong>Paragon</strong> &mdash; an award that can be bestowed on a player for consistently being an excellent example of their class in battlegames. Paragon is not automatic; it is granted by kingdom officers to players who look the part, role-play well, and are highly effective at playing their class. Paragons take the lead in teaching new players how to play their class.</p>' +
		        '<h3>Portraying a Class</h3>' +
		        '<p>While class names reflect a European-centric viewpoint, they do not define how you must portray them. You can play Barbarian or Warrior as a samurai, Healer as a necromancer, or Scout as a pirate. Your character is defined through your actions and behavior, not the name of your class. Some players choose a &ldquo;flavor&rdquo; name for their class when signing in &mdash; for example, signing in as &ldquo;Plague Doctor&rdquo; while playing Wizard. The underlying class is still tracked for credits, but the flavor name adds a personal touch to the attendance record.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Diversifying across multiple classes can make you a more versatile player, but focusing on one class helps you reach Paragon status faster.</blockquote>'
		    },
		    {
		      id: 'attendance-reports',
		      title: 'Attendance Reports',
		      audience: 'player',
		      related: ['attendance-roster-reports', 'reports-overview', 'how-attendance-works', 'population-explorer'],
		      body:'<h2>Attendance Reports</h2>' +
		        '<p>The ORK provides detailed attendance reports that help officers and players understand participation trends across kingdoms, parks, and events.</p>' +
		        '<h3>Kingdom Attendance Report</h3>' +
		        '<p>The kingdom-level attendance report provides a comprehensive overview with:</p>' +
		        '<ul>' +
		        '<li><strong>Stats Cards</strong> &mdash; Quick summary numbers including Total Attendees, Total Credits, Parks Represented, and Classes Played.</li>' +
		        '<li><strong>Charts</strong> &mdash; Visual breakdowns of attendees by park and by class, making it easy to spot trends at a glance.</li>' +
		        '<li><strong>Sortable Table</strong> &mdash; A detailed list of all attendance entries that you can sort by any column. Use the <strong>Export</strong> options to download the data as CSV or print it for your records.</li>' +
		        '</ul>' +
		        '<h3>Park Attendance</h3>' +
		        '<p>Park-level attendance pages show who attended on a given date. Officers use this view to:</p>' +
		        '<ul>' +
		        '<li>See all players who signed in for a specific day</li>' +
		        '<li>Add new attendance entries for players</li>' +
		        '<li>Edit or remove incorrect entries</li>' +
		        '<li>Browse attendance by date to review historical records</li>' +
		        '</ul>' +
		        '<p>The park attendance explorer lets you navigate through dates to review trends in park activity over time.</p>' +
		        '<h3>Event Attendance Report</h3>' +
		        '<p>Each event has its own attendance view showing all players who were checked in. Event managers can see the full list and add or remove entries as needed.</p>' +
		        '<h3>New Player Attendance</h3>' +
		        '<p>The system tracks new players within a <strong>90-day window</strong>, helping parks and kingdoms understand how many newcomers are participating and measure retention and growth efforts.</p>' +
		        '<h3>Player Profile Attendance</h3>' +
		        '<p>On any player\'s profile, the <strong>Attendance</strong> tab shows their complete personal attendance history with dates, parks, and classes played.</p>' +
		        '<h3>Online vs. In-Person in Reports</h3>' +
		        '<p>Reports treat online sign-ins in one of three ways:</p>' +
		        '<ul>' +
		        '<li><strong>Separate columns</strong> &mdash; The Attendance report shows <strong>In-Person</strong>, <strong>Online</strong>, and <strong>Total</strong> columns for each period. A player with both kinds of sign-in counts once in each split and once in the total.</li>' +
		        '<li><strong>An In-Person / Online / All switch</strong> &mdash; The Park Attendance Explorer, New Player Attendance, State of Amtgard, and Population Explorer (as <strong>Sign-ins counted</strong>) let you choose which sign-ins to count. <strong>All</strong> is the default. Officers also get this switch in the corner of the attendance average cards on their park or kingdom page.</li>' +
		        '<li><strong>Everything counted</strong> &mdash; Most other reports, such as rosters and active-player lists, count all sign-ins the same way.</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Officers can use the CSV export to create custom reports or share attendance data with kingdom leadership for planning purposes.</blockquote>'
		    }
		  ]
		},
		{
		  id: 'live-weather',
		  title: 'Live & Weather',
		  icon: 'fas fa-satellite-dish',
		  articles: [
		    {
		      id: 'live-attendance',
		      title: 'Live Attendance Dashboard',
		      audience: 'player',
		      related: ['weather', 'how-attendance-works', 'event-signin-links'],
		      body:'<h2>Live Attendance Dashboard</h2>' +
		        '<p>The <strong>Live Attendance</strong> dashboard shows who\'s signing in across Amtgard right now. It\'s a rolling view of the <strong>past 24 hours</strong> of sign-ins &mdash; a great way to see which parks and events are active and to feel the heartbeat of the game in real time.</p>' +
		        '<p>Because it aggregates activity from across the whole game, the dashboard is available <strong>only when you\'re logged in</strong>. You\'ll find a link to it on the home page once you sign in.</p>' +
		        '<h3>The Live Map</h3>' +
		        '<p>The map plots a marker at every park and event with recent sign-ins. When a new player signs in somewhere, that location\'s marker gives a quick <strong>gold flash</strong> &mdash; so you can literally watch activity light up across the map as the day goes on. Click a marker to see the park or event name and its current sign-in count.</p>' +
		        '<h3>The Live Ticker</h3>' +
		        '<p>Alongside the map, a live ticker lists the most recent sign-ins as they happen, each tagged with the park or event name and the time. Sign-in times are shown in <strong>your own local timezone</strong>, so you never have to do any math to know how fresh an entry is.</p>' +
		        '<p>When someone is signing in for the very first time, the ticker celebrates them with a <strong>&ldquo;New player&rdquo;</strong> label &mdash; a nice way to spot newcomers joining the game.</p>' +
		        '<h3>Staying Current</h3>' +
		        '<p>The dashboard <strong>refreshes itself automatically</strong> &mdash; you don\'t need to reload the page. New sign-ins, updated counts, and marker flashes appear on their own as activity comes in.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Use the &ldquo;Reset view&rdquo; control (or press Esc on a desktop) to zoom the map back out and fit every active location on screen at once.</blockquote>'
		    },
		    {
		      id: 'weather',
		      title: 'Weather Forecasts & Safety',
		      audience: 'player',
		      related: ['live-attendance', 'park-overview', 'events-overview'],
		      body:'<h2>Weather Forecasts &amp; Safety</h2>' +
		        '<p>Amtgard happens outdoors, so the ORK brings weather right to where you\'re planning your day. Forecasts and safety badges appear in several places, plus there\'s a dedicated <strong>Weather</strong> page that pulls it all together.</p>' +
		        '<h3>Where You\'ll See Weather</h3>' +
		        '<ul>' +
		        '<li><strong>Park profiles</strong> &mdash; a weather card in the stats row shows the forecast for that park\'s location</li>' +
		        '<li><strong>Event detail pages</strong> &mdash; the forecast for the event\'s venue, so you know what to pack</li>' +
		        '<li><strong>The Live map</strong> &mdash; current conditions surface on a park\'s info panel when you click its marker</li>' +
		        '</ul>' +
		        '<h3>The Weather Page</h3>' +
		        '<p>The <strong>Weather</strong> page (linked from the home page when you\'re logged in) gives you the big picture. It includes:</p>' +
		        '<ul>' +
		        '<li>A <strong>map</strong> of parks and their conditions</li>' +
		        '<li>A <strong>date pill strip</strong> across the top &mdash; tap Today or any of the next several days to jump that date</li>' +
		        '<li>A <strong>per-day play list</strong> of parks with in-person play scheduled, alongside their forecast and any safety flags</li>' +
		        '<li><strong>Upcoming events</strong> with their venue forecasts, so you can plan ahead</li>' +
		        '</ul>' +
		        '<h3>What the Safety Badges Mean</h3>' +
		        '<p>Safety badges are quick visual cues to help you decide whether (and how) to show up. They come in two flavors:</p>' +
		        '<ul>' +
		        '<li><strong>Warnings</strong> flag genuinely hazardous conditions no matter where you live &mdash; think extreme heat, frostbite-risk cold, thunderstorms, severe wind gusts, or very high UV. If you see one, take it seriously: hydrate, layer up, seek shade, or consider sitting the day out.</li>' +
		        '<li><strong>Cautions</strong> are relative heads-up notes &mdash; a day that\'s notably warmer, cooler, or windier than the rest of the week for that location. They aren\'t dangerous on their own, just worth knowing so you can dress for it.</li>' +
		        '</ul>' +
		        '<h3>Tap a Badge for Safety Tips</h3>' +
		        '<p>The <strong>Extreme heat</strong> and <strong>Frostbite risk</strong> badges on park, event, and weather pages can be clicked or tapped. Each opens a short safety summary with links to trusted guidance:</p>' +
		        '<ul>' +
		        '<li><strong>Extreme Heat Safety</strong> &mdash; links to the CDC and Health Canada, including Health Canada\'s advice on medications and heat</li>' +
		        '<li><strong>Frostbite &amp; Hypothermia Safety</strong> &mdash; links to the CDC on hypothermia and Health Canada on extreme cold</li>' +
		        '</ul>' +
		        '<h3>&ldquo;Feels Like&rdquo; Temperatures</h3>' +
		        '<p>When heat index or wind chill pushes the apparent temperature meaningfully away from the plain air reading, weather cards and map popups add it after the temperature &mdash; for example, &ldquo;(feels 107/41&deg;)&rdquo; &mdash; so the number matches the weekly rundown at the top of the Weather page.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> A badge is a planning aid, not a final ruling &mdash; always use your own judgment and follow any guidance from your park\'s officers.</blockquote>' +
		        '<h3>How Fresh Is the Forecast?</h3>' +
		        '<p>Forecasts are refreshed in the background on a schedule: about every hour for a park that meets today, and about every 90 minutes for every other active park. Event venues follow the same two intervals. Current conditions are only shown while they are less than two hours old.</p>' +
		        '<p>Parks with no attendance recorded in the last 60 days are considered dormant. Their weather is not tracked &mdash; the Weather page map marks them &ldquo;no recent activity &mdash; weather not tracked&rdquo; &mdash; and they are left out of the rundown\'s badge counts and its worst-forecast pick.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Check the Park or Event page again the morning of a game day for the freshest read on conditions.</blockquote>'
		    }
		  ]
		},

		{
		  id: 'tournaments',
		  title: 'Tournaments',
		  icon: 'fas fa-trophy',
		  articles: [
		    {
		      id: 'tournaments-overview',
		      title: 'Tournaments Overview',
		      audience: 'player',
		      related: ['creating-tournament', 'events-overview', 'kingdom-overview'],
		      body: '<h2>Tournaments Overview</h2>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The Tournament Module is under construction! There is basic functionality today, but keep an eye out for even more capabilities in a future release.</blockquote>' +
		        '<p>Tournaments in the ORK are bracket-style competitions that can be associated with a <strong>kingdom</strong>, a <strong>park</strong>, or an <strong>event</strong>. They provide a structured way to organize and record competitive play at any level of Amtgard.</p>' +
		        '<h3>How Tournaments Are Structured</h3>' +
		        '<p>Every tournament has three layers:</p>' +
		        '<ul>' +
		        '<li><strong>Tournament</strong> &mdash; The top-level record. It has a name, description, date, and an optional association with a kingdom, park, or event.</li>' +
		        '<li><strong>Brackets</strong> &mdash; Divisions or categories within the tournament (for example, &ldquo;Sword &amp; Board&rdquo; or &ldquo;Florentine&rdquo;). Each bracket has its own settings for competition style and participants.</li>' +
		        '<li><strong>Participants</strong> &mdash; The individual players or teams entered into a bracket.</li>' +
		        '</ul>' +
		        '<h3>Bracket Settings</h3>' +
		        '<p>Each bracket is configured with several options:</p>' +
		        '<ul>' +
		        '<li><strong>Style</strong> &mdash; The competition format, such as single elimination or round robin.</li>' +
		        '<li><strong>Method</strong> &mdash; How participants are seeded into the bracket.</li>' +
		        '<li><strong>Rings</strong> &mdash; The number of simultaneous competition areas (rings or fields) used for that bracket.</li>' +
		        '<li><strong>Seeding</strong> &mdash; Whether participant ordering is manual, random, or automatic.</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Tournaments are visible on kingdom, park, and event profile pages under the <strong>Tournaments</strong> tab, so players can see upcoming and past competitions.</blockquote>'
		    },
		    {
		      id: 'creating-tournament',
		      officer: true,
		      title: 'Creating a Tournament',
		      audience: 'officer',
		      related: ['tournaments-overview', 'creating-events', 'permissions'],
		      body: '<h2>Creating a Tournament</h2>' +
		        '<p>Officers with edit-level authorization for a kingdom, park, or event can create and manage tournaments. Here is the typical workflow:</p>' +
		        '<ol>' +
		        '<li><strong>Create the Tournament</strong> &mdash; fill in its name, description, and date.</li>' +
		        '<li><strong>Add Brackets</strong> &mdash; one per division, each with its own format.</li>' +
		        '<li><strong>Add Participants</strong> &mdash; enter the players in each bracket.</li>' +
		        '</ol>' +
		        '<h3>Step 1: Create the Tournament</h3>' +
		        '<p>Navigate to the tournament creation page. Fill in the basic details:</p>' +
		        '<ul>' +
		        '<li><strong>Name</strong> (required) &mdash; A descriptive title for the tournament.</li>' +
		        '<li><strong>Description</strong> &mdash; Additional details such as rules or format notes.</li>' +
		        '<li><strong>URL</strong> &mdash; An optional link to external information.</li>' +
		        '<li><strong>When</strong> &mdash; Use the date/time picker to set the tournament date.</li>' +
		        '</ul>' +
		        '<h3>Step 2: Add Brackets</h3>' +
		        '<p>After the tournament is created, add one or more brackets. For each bracket, configure:</p>' +
		        '<ul>' +
		        '<li><strong>Style</strong> &mdash; Single elimination, round robin, or other supported format.</li>' +
		        '<li><strong>Method</strong> &mdash; The seeding method for participant placement.</li>' +
		        '<li><strong>Rings</strong> &mdash; How many fields or rings will run simultaneously.</li>' +
		        '<li><strong>Participants</strong> &mdash; The expected number of entrants.</li>' +
		        '<li><strong>Seeding</strong> &mdash; Manual, random, or automatic ordering.</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> To save time when creating similar divisions, use the <strong>Copy Bracket</strong> feature. It duplicates all settings and participants from an existing bracket into a new one that you can then adjust.</blockquote>' +
		        '<h3>Step 3: Add Participants</h3>' +
		        '<p>Participants can be added one at a time by searching for a player, or copied from another bracket. Each participant is linked to their ORK player record so results are tracked automatically.</p>' +
		        '<h3>Managing an Existing Tournament</h3>' +
		        '<p>Officers can edit tournament details, add or remove brackets, and modify participants at any time. If a tournament is no longer needed, it can be deleted by an authorized officer.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Deleting a tournament removes all of its brackets and participant records.</blockquote>'
		    }
		  ]
		},
		{
		  id: 'units',
		  title: 'Companies & Households',
		  icon: 'fas fa-shield-alt',
		  articles: [
		    {
		      id: 'understanding-units',
		      title: 'Understanding Units',
		      audience: 'player',
		      related: ['managing-units', 'heraldry', 'viewing-profile'],
		      body:'<h2>Understanding Units</h2>' +
		        '<p>Units are player-created groups that exist independently of the park and kingdom structure. They represent fighting companies and households.</p>' +
		        '<h3>Types of Units</h3>' +
		        '<ul>' +
		        '<li><strong>Company</strong> &mdash; A military or social fighting group. When you create a company, you automatically become its <strong>Captain</strong>. Your player record is linked to the company as your primary unit affiliation.</li>' +
		        '<li><strong>Household</strong> &mdash; A social group or family structure. The creator becomes the <strong>Lord</strong> of the household.</li>' +
		        '</ul>' +
		        '<h3>Unit Information</h3>' +
		        '<p>Each unit has a profile page displaying:</p>' +
		        '<ul>' +
		        '<li><strong>Name</strong> &mdash; The unit&rsquo;s display name.</li>' +
		        '<li><strong>Type</strong> &mdash; Company or Household.</li>' +
		        '<li><strong>Description</strong> &mdash; A summary of the unit&rsquo;s purpose or theme.</li>' +
		        '<li><strong>History</strong> &mdash; Background and lore for the unit.</li>' +
		        '<li><strong>URL</strong> &mdash; An optional link to the unit&rsquo;s website or social media.</li>' +
		        '<li><strong>Heraldry</strong> &mdash; An uploaded image representing the unit&rsquo;s arms or logo.</li>' +
		        '</ul>' +
		        '<h3>Membership</h3>' +
		        '<p>Unit members each have a <strong>role</strong> (such as captain, lord, member, or officer) and an optional <strong>title</strong> (for example, &ldquo;Founder&rdquo;). Members can be active or retired. Units are separate from your park and kingdom membership &mdash; you can belong to a unit regardless of which park you are in.</p>'
		    },
		    {
		      id: 'managing-units',
		      officer: true,
		      title: 'Managing Units',
		      audience: 'officer',
		      related: ['understanding-units', 'permissions', 'player-merge'],
		      body: '<h2>Managing Units</h2>' +
		        '<p>If you have management authorization for a unit, you can administer its details and membership from the unit admin panel.</p>' +
		        '<h3>Creating a Unit</h3>' +
		        '<p>Any logged-in player can create a new unit:</p>' +
		        '<ol>' +
		        '<li><strong>Name</strong> &mdash; give the unit its display name.</li>' +
		        '<li><strong>Type</strong> &mdash; select Company or Household.</li>' +
		        '<li>Optionally fill in a description, history, URL, and heraldry image.</li>' +
		        '</ol>' +
		        '<p>You will automatically be added as the first member with the appropriate leadership role and the &ldquo;Founder&rdquo; title.</p>' +
		        '<h3>Editing Unit Details</h3>' +
		        '<p>From the admin panel, you can update the unit&rsquo;s name, description, history, URL, and heraldry image at any time.</p>' +
		        '<h3>Managing Members</h3>' +
		        '<ul>' +
		        '<li><strong>Add a member</strong> &mdash; Search for a player by persona name, then assign them a role (captain, lord, member, officer, or organizer) and an optional title.</li>' +
		        '<li><strong>Edit a member</strong> &mdash; Change an existing member&rsquo;s role or title.</li>' +
		        '<li><strong>Retire a member</strong> &mdash; Marks the member as retired. They remain on the roster for historical purposes, but their management authorization for the unit is removed. Members can also retire themselves.</li>' +
		        '<li><strong>Remove a member</strong> &mdash; Completely deletes the membership record and removes any unit authorization. Retire a member instead if you want to keep them on the roster.</li>' +
		        '</ul>' +
		        '<h3>Converting Unit Type</h3>' +
		        '<p>A Company can be converted to a Household, and vice versa. This action is available to the unit&rsquo;s managing officer or to kingdom-level officers. The conversion changes the unit type but preserves all members and history.</p>' +
		        '<h3>Merging Units</h3>' +
		        '<p>Administrators can merge two units:</p>' +
		        '<ol>' +
		        '<li><strong>Merge Units</strong> &mdash; open the tool from the Admin Dashboard.</li>' +
		        '<li><strong>Source</strong> &mdash; select the unit that will be folded in and deleted.</li>' +
		        '<li><strong>Destination</strong> &mdash; select the unit that will remain.</li>' +
		        '<li>Confirm the merge.</li>' +
		        '</ol>' +
		        '<p>All members, awards, authorizations, and event records from the source are transferred to the destination, and the source unit is deleted.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Merging units is permanent and cannot be undone. Double-check the source and destination before confirming.</blockquote>'
		    }
		  ]
		},
		{
		  id: 'surveys',
		  title: 'Surveys',
		  icon: 'fas fa-poll',
		  articles: [
		    {
		      id: 'surveys-answering',
		      title: 'Answering Surveys',
		      audience: 'player',
		      since: '3.5.7',
		      related: ['bonus-credits', 'surveys-running', 'amtgard-classes'],
		      body:'<h2>Answering Surveys</h2>' +
		        '<p>Amtgard, a kingdom, or a park can ask its players questions with a survey built right in the ORK. Surveys work on a phone, and you answer them while logged in, so you are never asked to type your kingdom or how long you have played.</p>' +
		        '<h3>Finding Your Surveys</h3>' +
		        '<ul>' +
		        '<li><strong>Site banner</strong> &mdash; A new survey can promote itself with a banner across the top of the site. Click <strong>Take survey</strong> (or <strong>Continue</strong> if you have started it), or close the banner with the &times; button.</li>' +
		        '<li><strong>My Amtgard</strong> &mdash; When a survey is open to you, an alert on your My Amtgard tab invites you to take it, and the <strong>Available Surveys</strong> card at the foot of the sidebar lists every open survey you can answer.</li>' +
		        '<li><strong>Kingdom and park pages</strong> &mdash; The same <strong>Available Surveys</strong> card appears on your kingdom and park pages for that kingdom&rsquo;s or park&rsquo;s surveys.</li>' +
		        '<li><strong>Share links</strong> &mdash; Officers can post a survey&rsquo;s link in Discord, Facebook, or anywhere else. If you open it while logged out, you see the survey&rsquo;s title, who it is for, any bonus credit, and the closing date, with a button to log in.</li>' +
		        '</ul>' +
		        '<p>Each survey in the card shows who it is for, when it closes, and an <strong>Earns a bonus credit</strong> tag when answering it can earn you a credit toward your class levels. The button reads <strong>Take survey</strong>, <strong>Continue</strong> for one you have started, or <strong>Update my answers</strong> for one you can still change.</p>' +
		        '<h3>Who Can Answer</h3>' +
		        '<p>A park survey is for the park&rsquo;s members, a kingdom survey is for the kingdom and its principalities, and an Amtgard-wide survey can reach every kingdom or just some. The survey&rsquo;s officers may narrow it further, for example to players who attended a particular event (visitors included) or who have signed in recently. If a survey is not open to you, it tells you who it is for instead of showing an error.</p>' +
		        '<h3>The Choice at the End</h3>' +
		        '<p>Most surveys end with a screen titled <strong>Help us understand these results</strong>, where you choose what the ORK may attach to your answers. Your answers are recorded either way:</p>' +
		        '<ul>' +
		        '<li><strong>Any ORK Data</strong> &mdash; Your answers are linked to your ORK profile. The officers and ORK administrators who run the survey, now and in future reigns, will see your name beside your answers, including in exported spreadsheets.</li>' +
		        '<li><strong>My Kingdom and How Long I&rsquo;ve Been Playing</strong> &mdash; Only your kingdom and a years-played range (such as 3&ndash;5 years) are recorded. No name, no profile link.</li>' +
		        '<li><strong>Anonymous Only</strong> &mdash; Nothing about you is recorded.</li>' +
		        '</ul>' +
		        '<p>The wording of this screen is the same on every survey and survey authors cannot change it. The first screen of the survey tells you the choice is coming, so you know before you answer anything sensitive. Results never break out a group of fewer than five people, so nobody can be picked out of a small park.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> A bonus credit can only be given when you choose <strong>Any ORK Data</strong>, because the other choices leave no profile to attach it to. The last screen tells you when a survey gives a bonus credit, or may give one later. See <a href="#help/bonus-credits" class="orkdoc-xref" data-doc="bonus-credits">Bonus Credits</a>.</blockquote>' +
		        '<h3>One Response Each</h3>' +
		        '<p>You can answer each survey once. If you leave partway through, you can come back and <strong>Continue</strong> while it is open.</p>' +
		        '<h3>Updating Your Answers</h3>' +
		        '<p>Some surveys let you change your answers until they close. Your thank-you screen also gives you a link you can keep for coming back later.</p>' +
		        '<ol>' +
		        '<li><strong>Update my answers</strong> &mdash; after you have answered, click it on the survey&rsquo;s card. Opening the survey brings back your own answers.</li>' +
		        '<li>Change whatever you like.</li>' +
		        '<li><strong>Update my answers</strong> &mdash; press it at the end to save your changes.</li>' +
		        '</ol>' +
		        '<ul>' +
		        '<li>An update replaces your earlier answers. It is still one response, and it never earns a second bonus credit.</li>' +
		        '<li>You are not asked the choice at the end again; the choice you made the first time stays.</li>' +
		        '<li>Once the survey closes, your answers are final.</li>' +
		        '</ul>'
		    },
		    {
		      id: 'surveys-building',
		      officer: true,
		      title: 'Building a Survey',
		      audience: 'officer',
		      since: '3.5.7',
		      related: ['surveys-running', 'surveys-results', 'bonus-credits-managing', 'surveys-answering'],
		      body:'<h2>Building a Survey</h2>' +
		        '<p>Kingdom and park officers can build surveys for their players, and ORK administrators can run Amtgard-wide surveys.</p>' +
		        '<h3>Who Can Create and Manage Surveys</h3>' +
		        '<ul>' +
		        '<li><strong>Kingdom officers</strong> with create or admin authority &mdash; surveys for the kingdom and its principalities, and every park survey in the kingdom</li>' +
		        '<li><strong>Park officers</strong> with create or admin authority &mdash; surveys for their park</li>' +
		        '<li><strong>ORK administrators</strong> &mdash; surveys at any level, including Amtgard-wide</li>' +
		        '</ul>' +
		        '<p>Officers with edit-only authority cannot create or manage surveys. Management stays with the office, so whoever holds it in future reigns can manage the same surveys.</p>' +
		        '<h3>Where to Find Surveys</h3>' +
		        '<ol>' +
		        '<li><strong>Admin Tasks</strong> &mdash; open that tab on your kingdom or park page. (ORK administrators find <strong>Surveys</strong> in the Admin panel instead.)</li>' +
		        '<li><strong>Manage Surveys</strong> &mdash; click it under <strong>Surveys</strong>.</li>' +
		        '<li><strong>New Survey</strong> &mdash; click it to start. A new survey begins as a <strong>Draft</strong>, which players cannot see until you open it.</li>' +
		        '</ol>' +
		        '<p>The Surveys list is organized by level (Amtgard, Kingdom, and Park) and shows surveys from other levels that reach your players alongside your own, with fewer actions on the ones you do not own. Row actions include <strong>Build</strong>, <strong>Preview</strong>, <strong>Take</strong>, <strong>Results</strong>, <strong>Clone</strong>, <strong>Share Link</strong>, <strong>Credits</strong>, <strong>Archive</strong>, and <strong>Delete</strong>, depending on the survey and your access.</p>' +
		        '<h3>The Builder</h3>' +
		        '<ul>' +
		        '<li><strong>The canvas</strong> shows your pages the way a player will see them. Click a question to edit it in place: type the question, click an option to rename it, and use the question&rsquo;s toolbar to change its type, make it required, duplicate it, or delete it. The &hellip; menu holds skip logic, shuffling, and answer limits.</li>' +
		        '<li><strong>Survey settings</strong> are collapsible sections: <strong>Basics</strong>, <strong>Screens</strong> (welcome and thank-you), <strong>Audience</strong>, <strong>Schedule</strong>, <strong>Privacy</strong>, <strong>Promotion</strong>, and <strong>Experience</strong>.</li>' +
		        '</ul>' +
		        '<p>Everything saves as you go. The status in the header reads <strong>Saved</strong> once your changes are stored.</p>' +
		        '<h3>Question Types</h3>' +
		        '<ul>' +
		        '<li><strong>Multiple choice, Dropdown, Yes / No</strong> &mdash; one pick from a list</li>' +
		        '<li><strong>Checkboxes</strong> &mdash; several picks, with an optional minimum and maximum</li>' +
		        '<li><strong>Rating</strong> and <strong>NPS</strong> &mdash; a star or number scale, or the 0&ndash;10 &ldquo;how likely are you to recommend&rdquo; scale</li>' +
		        '<li><strong>Matrix</strong> &mdash; several rows answered against the same set of columns</li>' +
		        '<li><strong>Ranking</strong> &mdash; put a list in order (shuffled for each player by default)</li>' +
		        '<li><strong>Pairwise</strong> &mdash; two options at a time; the player picks one or calls a tie, and results rank every option by how often it wins. A progress bar tells players when they have done enough, so a long list does not need every matchup from everyone.</li>' +
		        '<li><strong>Short text, Paragraph, Number, Date</strong> &mdash; free-form answers</li>' +
		        '<li><strong>Section</strong> and <strong>Image</strong> &mdash; headings and pictures that break up a long page without asking anything</li>' +
		        '</ul>' +
		        '<p>A Multiple choice, Dropdown, Yes / No, or Checkboxes question can drive <strong>skip logic</strong>, so a later question or page only shows when a chosen option was picked.</p>' +
		        '<h3>Testing Your Survey</h3>' +
		        '<p>Use <strong>Preview</strong> to walk through the survey without saving anything. You can also submit a test response from the preview; test responses are left out of results unless you tick <strong>Include test responses</strong>.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> <strong>Delete</strong> only works on a draft that has never collected a response. Once a survey has responses, close or archive it instead. <strong>Clone</strong> copies a survey into a new draft so you can run it again or for another group.</blockquote>'
		    },
		    {
		      id: 'surveys-running',
		      officer: true,
		      title: 'Opening, Closing & Sharing Surveys',
		      audience: 'officer',
		      since: '3.5.7',
		      related: ['surveys-building', 'surveys-results', 'surveys-answering'],
		      body:'<h2>Opening, Closing &amp; Sharing Surveys</h2>' +
		        '<h3>Audience</h3>' +
		        '<p>The <strong>Audience</strong> section decides who can answer. A park survey reaches players whose home park is that park, and a kingdom survey reaches the kingdom and its principalities. An Amtgard-wide survey can be limited to a list of kingdoms. Within that scope you can narrow the audience further:</p>' +
		        '<ul>' +
		        '<li><strong>Exclude retired accounts</strong> &mdash; leaves out accounts marked retired.</li>' +
		        '<li><strong>Attended in the last &hellip; months</strong> &mdash; only players with a recent sign-in at your park or in your kingdom. Leave it at 0 to turn it off.</li>' +
		        '<li><strong>Attended an event</strong> &mdash; anyone signed in at one of your published events can answer, including visitors from other parks and kingdoms. This suits Coronation or event feedback.</li>' +
		        '<li><strong>Minimum months played</strong> &mdash; players who have been playing at least this long.</li>' +
		        '</ul>' +
		        '<h3>Opening and Closing</h3>' +
		        '<ol>' +
		        '<li><strong>Schedule</strong> &mdash; set the opening and closing dates.</li>' +
		        '<li><strong>Open survey</strong> &mdash; press it to let players in.</li>' +
		        '</ol>' +
		        '<p>A future opening date does not open a survey by itself; you still press Open. A closing date that has passed closes an open survey automatically, or you can press <strong>Close survey</strong> at any time. Players see the closing date on the survey&rsquo;s first screen.</p>' +
		        '<p>A survey cannot be opened until it has at least one question that records an answer.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Once a survey opens, its <strong>structure locks</strong>: you can no longer add, delete, retype, or reorder questions, options, or pages, so every response answers the same survey. Wording, help text, option labels, screens, audience, schedule, and promotion stay editable.</blockquote>' +
		        '<h3>Letting Players Change Their Answers</h3>' +
		        '<p>In <strong>Experience</strong>, tick <strong>Allow respondents to change their answers before the survey closes</strong> to let players come back and update what they sent. It is off by default and can be switched on or off while the survey is open. It suits long surveys, such as a big pairwise question, where players may want to come back later.</p>' +
		        '<h3>Promotion and the Share Link</h3>' +
		        '<ul>' +
		        '<li><strong>Site banner</strong> &mdash; Every new survey has <strong>Promote with a site banner</strong> turned on in the <strong>Promotion</strong> section. Untick it if you would rather reach players only by link.</li>' +
		        '<li><strong>Share link</strong> &mdash; Use <strong>Share Link</strong> on the Surveys list (or the share link in Promotion) and <strong>Copy link</strong>. Posted in Discord or Facebook, the link unfurls as a card showing the survey&rsquo;s title, who it is for, any bonus credit, and the closing date.</li>' +
		        '<li><strong>Available Surveys</strong> &mdash; Open surveys also appear automatically on eligible players&rsquo; My Amtgard tab and on your kingdom or park page.</li>' +
		        '</ul>' +
		        '<h3>The Data Gate</h3>' +
		        '<p>Every survey ends with the identity choice described in <a href="#help/surveys-answering" class="orkdoc-xref" data-doc="surveys-answering">Answering Surveys</a>, unless you turn it off under <strong>Privacy</strong>. Its wording is fixed. If you turn it off, every response is stored as Anonymous Only and no bonus credit can be given.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Players who choose Any ORK Data were promised that only the officers and administrators running the survey would see their names. Keep the responses table and exported spreadsheets off shared screens and out of group chats.</blockquote>'
		    },
		    {
		      id: 'surveys-results',
		      officer: true,
		      title: 'Survey Results',
		      audience: 'officer',
		      since: '3.5.7',
		      related: ['surveys-running', 'surveys-building', 'release-utilization'],
		      body:'<h2>Survey Results</h2>' +
		        '<p>Click <strong>Results</strong> on a survey to see its responses as they come in.</p>' +
		        '<h3>What the Results Page Shows</h3>' +
		        '<ul>' +
		        '<li><strong>Headline numbers</strong> &mdash; responses, response rate, completion, the median time to finish, and how respondents split across the three privacy choices.</li>' +
		        '<li><strong>A chart for each question</strong>, shaped to its type, with how many answered out of how many were shown the question.</li>' +
		        '<li><strong>Filters</strong> &mdash; kingdom, <strong>Privacy choice</strong>, date range, <strong>Include test responses</strong>, and <strong>Split results by</strong>, which splits every chart by the answers to one Multiple choice, Dropdown, or Yes / No question. Press <strong>Apply</strong> to use them. Applied filters are kept in the page address, so you can send the link to a co-officer.</li>' +
		        '<li><strong>Responses table</strong> &mdash; one row per response, in a shuffled order so nobody can work out who wrote what. Click a row to read the whole response. Names appear only for respondents who chose Any ORK Data.</li>' +
		        '<li><strong>Export</strong> &mdash; <strong>CSV</strong> downloads the rows your filters show; <strong>Analysis CSV</strong> and <strong>Codebook</strong> are for statistics tools.</li>' +
		        '</ul>' +
		        '<h3>Small Groups Stay Hidden</h3>' +
		        '<p>A chart about three people is not anonymous, so the results page never shows a group smaller than five. If your filters leave fewer than five responses, charts say <strong>Too few responses to show</strong>; widen the date range or remove a filter. When you split results, small groups are hidden, and sometimes another group with them, so a hidden group cannot be worked out by subtraction.</p>' +
		        '<h3>Sharing Results at Court</h3>' +
		        '<ol>' +
		        '<li><strong>Summary for sharing</strong> &mdash; press it at the top of the results page.</li>' +
		        '<li><strong>Print</strong> &mdash; print the summary from your browser.</li>' +
		        '</ol>' +
		        '<p>The summary shows charts only: no responses table, no individual responses, and written comments replaced by a count. A caption states the filters, total responses, and date, so a filtered slice cannot be passed off as the whole picture.</p>' +
		        '<h3>Sharing Results with Kingdoms and Parks</h3>' +
		        '<p>An Amtgard-wide survey can share its results with each kingdom, and a kingdom survey with each park, from the <strong>Privacy</strong> section. Choose whether each sees only its own players or everyone&rsquo;s results, and whether they see them as responses arrive or 24 hours after the survey ends. A shared view shows charts and counts only, never names, the responses table, or exports.</p>' +
		        '<h3>Clearing Results</h3>' +
		        '<p>Survey managers see a <strong>Clear Results</strong> button that deletes every response so everyone can take the survey again. The confirmation says how many responses will be deleted and waits a few seconds before you can confirm. Bonus credits already given stay in place.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Clear Results permanently deletes every response and cannot be undone. Export the spreadsheet first if you might need the answers later.</blockquote>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> ORK administrators can also see survey and bonus-credit adoption across Amtgard in the <a href="#help/release-utilization" class="orkdoc-xref" data-doc="release-utilization">Release Feature Utilization</a> report in the Admin panel.</blockquote>'
		    },
		    {
		      id: 'bonus-credits',
		      title: 'Bonus Credits',
		      audience: 'player',
		      since: '3.5.7',
		      related: ['amtgard-classes', 'surveys-answering', 'bonus-credits-managing', 'profile-sections'],
		      body:'<h2>Bonus Credits</h2>' +
		        '<p>A <strong>bonus credit</strong> is a class credit granted for something other than attendance, such as answering a survey or anything else your kingdom chooses to recognize. Bonus credits count toward your <strong>class levels</strong> exactly like attendance credits do, raising your level in the class they are given in.</p>' +
		        '<p>Bonus credits are not attendance. They do not count toward park or kingdom attendance or voting eligibility, and they never create an event.</p>' +
		        '<h3>Where They Appear</h3>' +
		        '<p>On your profile&rsquo;s <strong>Class Levels</strong> tab, a class that includes bonus credits shows a small <strong>bonus</strong> badge with the number included. Below the class table, a <strong>Bonus Credits</strong> table lists each one with its category, who it came from, the class, the number of credits, the date, and who granted it.</p>' +
		        '<h3>Survey Bonus Credits</h3>' +
		        '<p>A kingdom or park can reward everyone who completes a survey with a bonus credit. Surveys that offer one show an <strong>Earns a bonus credit</strong> tag, and the last screen of the survey tells you about it.</p>' +
		        '<ul>' +
		        '<li>The credit is only given when you choose <strong>Any ORK Data</strong> at the end of the survey, so it has a profile to attach to.</li>' +
		        '<li>It is granted when you submit, in a category named <strong>Survey Bonus &ndash;</strong> followed by the survey&rsquo;s title.</li>' +
		        '<li>You can earn it once per survey, even if more than one kingdom or park turns credit on for it, and updating your answers never earns a second one.</li>' +
		        '</ul>' +
		        '<h3>Credits from Other Kingdoms</h3>' +
		        '<p>Normally only your own kingdom and park give you bonus credits. Your kingdom can also let other kingdoms grant you theirs &mdash; for example, a credit for answering another kingdom&rsquo;s event survey as a visitor. This is on by default, and your kingdom&rsquo;s officers can turn it off.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If a bonus credit is missing or wrong, ask your park or kingdom officers. They can grant, edit, or remove bonus credits.</blockquote>'
		    },
		    {
		      id: 'bonus-credits-managing',
		      officer: true,
		      title: 'Managing Bonus Credits',
		      audience: 'officer',
		      since: '3.5.7',
		      related: ['bonus-credits', 'surveys-building', 'kingdom-admin'],
		      body:'<h2>Managing Bonus Credits</h2>' +
		        '<p>Officers who can grant bonus credits see a <strong>Bonus Credits</strong> button at the top of their kingdom or park page. The window has up to four tabs, depending on your access:</p>' +
		        '<ul>' +
		        '<li><strong>Grant</strong> &mdash; Pick a <strong>Category</strong>, search for the <strong>Player</strong>, choose the <strong>Class</strong> and number of <strong>Credits</strong>, and click <strong>Add</strong>. The list below shows who already holds the selected credit. A park page grants to the park&rsquo;s own members.</li>' +
		        '<li><strong>Categories</strong> &mdash; Kingdom officers with create authority define what earns a credit: a <strong>Name</strong>, <strong>Credits per player</strong>, an optional description, and whether it <strong>Can be earned more than once</strong>. Categories can be archived and restored. Amtgard-wide categories defined by ORK administrators reach your kingdom only once you <strong>Adopt</strong> them.</li>' +
		        '<li><strong>Granters</strong> &mdash; Appoint players who may grant and remove credits anywhere in the kingdom without holding an officer seat, either for <strong>All categories</strong> or one specific credit. Kingdom officers can always grant.</li>' +
		        '<li><strong>Settings</strong> &mdash; <strong>Let this Kingdom&rsquo;s players receive bonus credits from other Kingdoms</strong>. On by default; turn it off to stop other kingdoms granting their credits to your players.</li>' +
		        '</ul>' +
		        '<p>Parks hand out credits but do not create categories; categories belong to the kingdom.</p>' +
		        '<h3>Rewarding a Survey</h3>' +
		        '<p>Survey credit is switched on by a kingdom or park, not by whoever wrote the survey.</p>' +
		        '<ol>' +
		        '<li><strong>Credits</strong> &mdash; use that action on the Surveys list, or the <strong>Bonus credit</strong> card in the builder.</li>' +
		        '<li><strong>Turn on credit</strong> &mdash; click it.</li>' +
		        '</ol>' +
		        '<p>The first time credit is switched on, the ORK creates a <strong>Survey Bonus</strong> category for that survey worth 1 credit per player.</p>' +
		        '<ul>' +
		        '<li>Credits post automatically, both for players who already answered and for everyone who answers afterward, as long as they chose Any ORK Data.</li>' +
		        '<li>For an Amtgard-wide survey, a kingdom adopts the credit for its players and a park can follow. For a kingdom or park survey, the kingdom or park itself turns it on.</li>' +
		        '<li><strong>Turn off credit</strong> stops credit for responses submitted after that moment. Credits already given stay.</li>' +
		        '</ul>' +
		        '<h3>Removing a Credit</h3>' +
		        '<p>Officers can edit or remove an individual bonus credit from the Bonus Credits table on the player&rsquo;s <strong>Class Levels</strong> tab, and anyone can undo a credit they granted themselves.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> A credit an officer removes from a survey is not given again.</blockquote>'
		    }
		  ]
		},
		{
		  id: 'qualification-tests',
		  title: 'Qualification Tests',
		  icon: 'fas fa-clipboard-check',
		  articles: [
		    {
		      id: 'qualtests-taking',
		      title: 'Taking a Qualification Test',
		      audience: 'player',
		      since: '3.5.4',
		      related: ['qualtests-setup', 'profile-sections', 'award-specialty-reports'],
		      body:'<h2>Taking a Qualification Test</h2>' +
		        '<p>Kingdoms can run the <strong>Reeve&rsquo;s Test</strong> and the <strong>Corpora Test</strong> right in the ORK. You take the test on your own time, it grades itself, and a passing score is written straight into your official qualifications. Each test is opt-in per kingdom, so you only see a test once your kingdom has turned it on.</p>' +
		        '<h3>Starting a Test</h3>' +
		        '<ol>' +
		        '<li>Go to your own profile and find the <strong>Qualifications</strong> card in the sidebar, which shows your Reeve and Corpora status.</li>' +
		        '<li>Click <strong>Take Tests</strong>. (If no test is ready but you have taken one before, the button reads <strong>Test History</strong>.)</li>' +
		        '<li>Each test shows whether you have <strong>Passed</strong> (with your score and expiration date), <strong>Expired</strong>, <strong>Not passed yet</strong>, or <strong>Not yet taken</strong>, plus how many retakes you have used.</li>' +
		        '<li>Click <strong>Take Test</strong> (or <strong>Retake Test</strong>), read the kingdom&rsquo;s instructions, and click <strong>Begin Test</strong>.</li>' +
		        '</ol>' +
		        '<p>If a test says it isn&rsquo;t ready yet, your kingdom is still putting the questions together. Check back soon.</p>' +
		        '<h3>Answering Questions</h3>' +
		        '<p>Questions come one at a time and are drawn at random, so every player gets a different mix. Pick your answer and press <strong>Submit Answer</strong>. Depending on your kingdom&rsquo;s settings, a wrong answer may show you the correct one.</p>' +
		        '<ul>' +
		        '<li><strong>Single-answer questions</strong> have round buttons; choose the one correct answer.</li>' +
		        '<li><strong>Select-all-that-apply questions</strong> have square checkboxes. You must pick every correct option to get the question right; they are scored all-or-nothing.</li>' +
		        '</ul>' +
		        '<p>When you finish, press <strong>Submit Test</strong>. You see your score right away, and a passing score sets off a little confetti. If you leave a test partway through, that attempt is not recorded.</p>' +
		        '<h3>Reporting a Question</h3>' +
		        '<p>If a question looks wrong, you can flag it without leaving the test:</p>' +
		        '<ol>' +
		        '<li><strong>Report question</strong> &mdash; click it on the question.</li>' +
		        '<li>Choose a reason: <strong>Question is worded poorly</strong>, <strong>My answer was correct</strong>, <strong>This has not been updated for recent changes</strong>, or <strong>Other</strong>.</li>' +
		        '<li>Add a description and send the report.</li>' +
		        '</ol>' +
		        '<p>Your kingdom&rsquo;s test managers review reported questions.</p>' +
		        '<h3>Validity and Retakes</h3>' +
		        '<ul>' +
		        '<li>Your kingdom decides how long a pass stays valid: a set number of days from passing, or until a fixed date (often an officer changeover). The Qualifications card shows <strong>Until</strong> with the date, or <strong>Expired</strong> once it passes.</li>' +
		        '<li>Your kingdom may limit how many times you can take a test. If you reach the limit, you are asked to contact your local monarchy.</li>' +
		        '<li>Use <strong>View past attempts</strong> to review earlier attempts and your answers.</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Officers can still set qualifications by hand with the pencil icon on the Qualifications card, for players who qualified outside the ORK.</blockquote>'
		    },
		    {
		      id: 'qualtests-setup',
		      officer: true,
		      title: 'Setting Up Qualification Tests',
		      audience: 'officer',
		      since: '3.5.4',
		      related: ['qualtests-questions', 'qualtests-results', 'qualtests-taking', 'kingdom-admin'],
		      body:'<h2>Setting Up Qualification Tests</h2>' +
		        '<h3>Who Can Do What</h3>' +
		        '<ul>' +
		        '<li><strong>Turn a test on</strong> &mdash; anyone who can open the kingdom page&rsquo;s <strong>Admin</strong> panel, in practice the monarchy.</li>' +
		        '<li><strong>Run a test</strong> (settings, questions, publishing) &mdash; the Monarch, Regent, Prime Minister, GMR, anyone with kingdom edit authority, and any appointed <strong>Test Manager</strong>.</li>' +
		        '<li><strong>Take a test</strong> &mdash; any logged-in player of the kingdom, once the test is on and published.</li>' +
		        '</ul>' +
		        '<p>The test tools live on the kingdom page under the <strong>Admin Tasks</strong> tab, in the <strong>Tests</strong> group: <strong>Configure Tests</strong>, <strong>Reeve&rsquo;s Test Questions</strong>, <strong>Corpora Test Questions</strong>, and the results reports.</p>' +
		        '<h3>Getting Started</h3>' +
		        '<ol>' +
		        '<li><strong>Turn the test on</strong> &mdash; Kingdom page &rarr; <strong>Admin</strong> &rarr; <strong>Configuration</strong>, set <strong>Reeve&rsquo;s Test</strong> and/or <strong>Corpora Test</strong> to Yes, and <strong>Save Configuration</strong>. Players see nothing until a version is also published, so it is safe to do this first.</li>' +
		        '<li><strong>Save your settings</strong> &mdash; <strong>Configure Tests</strong>, adjust each test, and press <strong>Save Settings</strong>. Until you save, the page shows a &ldquo;Never saved&rdquo; notice and only defaults are in effect.</li>' +
		        '<li><strong>Write your questions</strong> &mdash; see <a href="#help/qualtests-questions" class="orkdoc-xref" data-doc="qualtests-questions">Managing Test Questions</a>.</li>' +
		        '<li><strong>Publish</strong> &mdash; set the rules or Corpora version label on the draft and press <strong>Publish</strong>. The button stays disabled until the version has a label, enough active questions to fill a test, and every question has at least two answers with one marked correct.</li>' +
		        '</ol>' +
		        '<h3>Test Settings</h3>' +
		        '<ul>' +
		        '<li><strong>Questions per test</strong> &mdash; how many questions each player is asked, drawn at random. Keep your bank comfortably larger than this.</li>' +
		        '<li><strong>Pass % required</strong> &mdash; the score needed to pass.</li>' +
		        '<li><strong>Validity</strong> &mdash; <strong>Days from passing</strong> (a rolling window) or <strong>Until date</strong> (everyone expires on the same date). If you line it up with an officer changeover, leave a week or two of slack.</li>' +
		        '<li><strong>Max retakes</strong> &mdash; attempts allowed per player; 0 means unlimited.</li>' +
		        '<li><strong>Display correct answer on incorrect</strong> &mdash; whether a wrong answer reveals the right one, during the test and when reviewing past attempts.</li>' +
		        '<li><strong>Instructions</strong> &mdash; text shown before the test begins, such as whether the rulebook may be consulted.</li>' +
		        '<li><strong>Opt-in to share questions</strong> (Reeve&rsquo;s Test only) &mdash; share your published questions with other kingdoms and gain access to the shared library.</li>' +
		        '</ul>' +
		        '<h3>Test Managers</h3>' +
		        '<p>On <strong>Configure Tests</strong>, the <strong>Test Managers</strong> card lets you hand the tests to a subject-matter expert without making them an officer:</p>' +
		        '<ol>' +
		        '<li><strong>Test Managers</strong> &mdash; find the card on Configure Tests.</li>' +
		        '<li>Search for the player.</li>' +
		        '<li><strong>Add Manager</strong> &mdash; click it.</li>' +
		        '</ol>' +
		        '<p>They can manage both of the kingdom&rsquo;s tests and gain no other kingdom powers.</p>' +
		        '<h3>Resetting Retakes</h3>' +
		        '<p>When a retake limit is set, <strong>Reset Retakes</strong> on Configure Tests resets the count for every player on that test, which is handy after you rewrite a batch of questions.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Reset Retakes applies to every player on the test and cannot be undone.</blockquote>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The GMR can run the tests but does not see the kingdom <strong>Admin</strong> button, so the monarchy flips the on/off switch. If the Admin Tasks tab has no Tests group for you, ask the monarchy to check your officer record or add you as a Test Manager.</blockquote>'
		    },
		    {
		      id: 'qualtests-questions',
		      officer: true,
		      title: 'Managing Test Questions',
		      audience: 'officer',
		      since: '3.5.4',
		      related: ['qualtests-setup', 'qualtests-results', 'qualtests-taking'],
		      body:'<h2>Managing Test Questions</h2>' +
		        '<p>Open <strong>Reeve&rsquo;s Test Questions</strong> or <strong>Corpora Test Questions</strong> from the Tests group on the kingdom&rsquo;s Admin Tasks tab.</p>' +
		        '<h3>Adding Questions</h3>' +
		        '<ul>' +
		        '<li><strong>Add Question</strong> &mdash; write the question, choose <strong>Single correct answer</strong> or <strong>Multiple correct (select all that apply)</strong>, and add answer choices. The <strong>Quick Answers</strong> buttons fill in True / False or Yes / No. A select-all question may have just one correct answer.</li>' +
		        '<li><strong>Bulk Import</strong> &mdash; paste up to 200 questions at once, separated by blank lines. The first line is the question and the following lines are answers, with <strong>*</strong> in front of each correct one. Two or more starred answers make a select-all question; put <strong>[multi]</strong> on its own line above a select-all question that has only one correct answer. Click <strong>Parse &amp; Preview</strong>, then <strong>Import Questions</strong>.</li>' +
		        '<li><strong>Add from Library</strong> (Reeve&rsquo;s Test only) &mdash; browse the <strong>Global Question Library</strong> of questions other kingdoms have shared and click <strong>Add</strong>. You get your own independent copy to edit as you like, badged with the kingdom it came from. Questions you already have are hidden, and the library never shows which answer is correct. Your kingdom must opt in to sharing to use the library.</li>' +
		        '</ul>' +
		        '<p>Questions can be exported as text in the same format Bulk Import reads, so a question bank can be copied or backed up.</p>' +
		        '<h3>Versions</h3>' +
		        '<p>Questions belong to <strong>versions</strong>. Your first question creates a <strong>Draft</strong> version; publishing it makes it the <strong>Live</strong> test. To change the test without disturbing the one players are taking, press <strong>Start next version</strong>: new questions go into the draft, and the live test keeps running unchanged until you publish. Previous versions are kept for reference.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Editing a question edits it in every version that uses it, including the live test. The question form warns you when a question is live.</blockquote>' +
		        '<p>Questions are never deleted, only archived, so players reviewing old attempts still see what they were asked.</p>' +
		        '<h3>Reported Questions</h3>' +
		        '<p>Questions players have reported show a count. Open the report to read the reasons and who reported it, then edit the question or click <strong>Clear Flags</strong>. Heavily reported questions are also marked in the shared library.</p>'
		    },
		    {
		      id: 'qualtests-results',
		      officer: true,
		      title: 'Test Results Reports',
		      audience: 'officer',
		      since: '3.5.4',
		      related: ['qualtests-setup', 'qualtests-questions', 'award-specialty-reports'],
		      body:'<h2>Test Results Reports</h2>' +
		        '<p>Once a test is switched on, <strong>Reeve&rsquo;s Test Results</strong> and <strong>Corpora Test Results</strong> appear in the Tests group on the kingdom&rsquo;s Admin Tasks tab.</p>' +
		        '<ul>' +
		        '<li>The report lists everyone who has attempted the test, one row per player showing their most recent attempt, with their score, pass or fail, and current qualification expiry. Expired rows are grayed out.</li>' +
		        '<li>Summary cards show active qualified players, active questions, and flagged questions.</li>' +
		        '<li>Click <strong>History</strong> on a row for a player&rsquo;s full attempt log, and open an attempt to see each question exactly as it was asked, their pick, and the correct answer.</li>' +
		        '<li>Use <strong>Export CSV</strong> or <strong>Print</strong> to take the list offline.</li>' +
		        '</ul>' +
		        '<p>Every attempt is stamped with the version and rules label it was taken on, so years later you can still tell which edition of the rules a player was tested against. A pass writes to the player&rsquo;s official Reeve or Corpora qualification, so every existing report that reads qualifications keeps working.</p>'
		    }
		  ]
		},
		{
		  id: 'reports',
		  title: 'Reports',
		  icon: 'fas fa-chart-bar',
		  articles: [
		    {
		      id: 'reports-overview',
		      title: 'Reports Overview',
		      audience: 'player',
		      related: ['attendance-roster-reports', 'award-specialty-reports', 'population-explorer', 'working-with-tables'],
		      body:'<h2>Reports Overview</h2>' +
		        '<p>The ORK includes a comprehensive reporting system that lets you view attendance trends, player rosters, award standings, and more. Most reports are accessed from the <strong>Reports</strong> tab on a kingdom or park profile page.</p>' +
		        '<h3>Where to Find Reports</h3>' +
		        '<ul>' +
		        '<li><strong>Kingdom profile &rarr; Reports tab</strong> &mdash; Kingdom-wide reports covering all parks.</li>' +
		        '<li><strong>Park profile &rarr; Reports tab</strong> &mdash; Reports scoped to a single park.</li>' +
		        '</ul>' +
		        '<h3>The Kingdom Reports Tab</h3>' +
		        '<p>On a kingdom or principality profile, the Reports tab is organized into these groups:</p>' +
		        '<ul>' +
		        '<li><strong>Players</strong> &mdash; Player Roster, Active Players, Dues Paid, Waivered, Unwaivered, Suspended, Player Attendance, Waivered Attendance, Voting Eligible (participating kingdoms only), Reeve Qualified, Corpora Qualified, Player Status Reconciliation, Guilds, <strong>Population Explorer</strong>, Hall of Legends, and the Park Officer Directory.</li>' +
		        '<li><strong>Awards</strong> &mdash; Recommendations (when your kingdom makes them visible, or you manage the kingdom), Knights &amp; Masters, Court Report, Knights, Masters, Kingdom-level Awards, Class Masters/Paragons, Ladder Award Grid, Custom Awards, Beltline Explorer, and <strong>Award Explorer</strong>.</li>' +
		        '<li><strong>Attendance</strong> &mdash; Past Week, Past Month, Past 3 Months, Past 6 Months, Past 12 Months, All Time, Event Attendance, Park Attendance Explorer, and New Player Attendance.</li>' +
		        '<li><strong>Other</strong> &mdash; Park and player heraldry galleries and the Park Distance Matrix.</li>' +
		        '<li><strong>Find</strong> &mdash; Search for players, companies &amp; households, events, and units.</li>' +
		        '</ul>' +
		        '<h3>The Park Reports Tab</h3>' +
		        '<p>A park profile\'s Reports tab has three groups:</p>' +
		        '<ul>' +
		        '<li><strong>Players</strong> &mdash; Player Roster, Inactive Players, Active Players, Dues Paid, Waivered Players, Unwaivered Players, Suspended Players, Player Attendance, Waivered Attendance, Voting Eligible (participating kingdoms only), Reeve Qualified, Corpora Qualified, Player Status Reconciliation, Park Guilds, Closest Parks, and <strong>Population Explorer</strong>.</li>' +
		        '<li><strong>Attendance</strong> &mdash; Past Week through All Time, plus Event Attendance.</li>' +
		        '<li><strong>Awards</strong> &mdash; Recommendations (when visible to you), Player Awards, Class Masters, Ladder Award Grid, Custom Awards, Court Report, and <strong>Award Explorer</strong>.</li>' +
		        '</ul>' +
		        '<h3>Reports Outside the Reports Tab</h3>' +
		        '<ul>' +
		        '<li><strong>Park Activity</strong>, <strong>Inactive Parks</strong>, and <strong>Inactive Kingdoms</strong> are administrative reports opened from the admin pages (see <a href="#help/park-activity" class="orkdoc-xref" data-doc="park-activity">Park Activity Report</a> and <a href="#help/inactivity-reports" class="orkdoc-xref" data-doc="inactivity-reports">Inactive Parks &amp; Kingdoms</a>).</li>' +
		        '<li>Closest Parks shows distances in both miles and kilometres, with parks and kingdoms linked to their profiles.</li>' +
		        '</ul>' +
		        '<h3>Public vs. Restricted Reports</h3>' +
		        '<p>Visitors who are not logged in see a short list: the Player Roster, the Park Officer Directory, Knights &amp; Masters, the Past 6 Months attendance report, and Event Attendance. A <strong>Log in</strong> notice at the top of the tab is a reminder that signing in shows the full list. Some reports are further limited to officers or administrators, depending on the data involved.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> If a report you expect to see is missing, make sure you are logged in and have the appropriate officer role for that kingdom or park. Many reports are wide tables that work best on a full-size screen rather than a phone.</blockquote>'
		    },
		    {
		      id: 'attendance-roster-reports',
		      officer: true,
		      title: 'Attendance & Roster Reports',
		      audience: 'officer',
		      related: ['attendance-reports', 'reports-overview', 'waivers-dues', 'voting-eligibility'],
		      body:'<h2>Attendance &amp; Roster Reports</h2>' +
		        '<p>These reports help officers track who is playing, how often, and whether they meet activity requirements.</p>' +
		        '<h3>Attendance Summary</h3>' +
		        '<p>Shows total attendance counts for a kingdom or park over a configurable time period. Trend indicators compare the current period to the previous one so you can see whether activity is growing or declining.</p>' +
		        '<h3>All Time Attendance for a Kingdom</h3>' +
		        '<p>The <strong>All Time</strong> report for a kingdom reads every sign-in the kingdom has ever recorded, so it is much slower than the shorter periods. Before it starts, the ORK asks you to confirm (&ldquo;All-time attendance is a big report&rdquo;) and, once you choose <strong>Continue</strong>, shows a &ldquo;Building the report&rdquo; notice.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Leave the page open and do not click again &mdash; the All Time report can take up to a minute.</blockquote>' +
		        '<ul>' +
		        '<li>The All Time report requires you to be logged in.</li>' +
		        '<li>If the same report is already being built (for example, after a second click), you see <strong>This report is already being built</strong>. The page checks again by itself every 10 seconds.</li>' +
		        '<li>If the report runs too long, the site stops it so other pages stay fast and shows <strong>This report took too long</strong>, with a <strong>Try again</strong> link. It usually works on a second try, and a shorter period loads right away.</li>' +
		        '<li>Once built, the report is kept for a few minutes, so opening it again soon afterwards is quick.</li>' +
		        '</ul>' +
		        '<p>Park and event attendance reports are small and load without these steps.</p>' +
		        '<h3>Park Attendance Explorer</h3>' +
		        '<p>An interactive report that lets you dig into attendance patterns. Choose a time range and a grouping period (weekly, monthly, quarterly, or annually). In <strong>All Parks</strong> mode, you see one row per park with sign-in totals, unique players, and member thresholds. In <strong>Single Park</strong> mode, you see a player-by-period pivot table showing exactly when each person attended. Options include filtering to local players only and setting a minimum sign-in count.</p>' +
		        '<p><strong>Grid View</strong> (All Parks mode) pivots the table so each park becomes a row and each time period becomes a column &mdash; with an average column shown first &mdash; making it easy to scan a whole kingdom\'s attendance trend at a glance. You can switch the grid to show either total sign-ins or unique players per period.</p>' +
		        '<p><strong>Local Players Only</strong> narrows the results to players whose home park is the one being viewed, filtering out visitors from other chapters. In Single Park mode this focuses the player pivot on your own members; it is also available alongside Grid View.</p>' +
		        '<p>When you group by <strong>year</strong>, the player roster is bucketed by year so you can compare who attended in each year side by side &mdash; a quick way to spot returning members and year-over-year changes.</p>' +
		        '<p><strong>Export CSV</strong> and <strong>Print</strong> work in Single Park mode as well as All Parks mode. The single-park table is sorted by each player\'s total sign-ins, highest first.</p>' +
		        '<h3>New Player Attendance</h3>' +
		        '<p>Tracks players who first appeared in the system within a configurable date window (default 90 days). Useful for measuring new-player retention by showing how many of those newcomers returned for additional visits.</p>' +
		        '<h3>Event Attendance</h3>' +
		        '<p>Lists events hosted by a kingdom or park along with their attendance counts, making it easy to compare event turnout.</p>' +
		        '<h3>Active Player Roster</h3>' +
		        '<p>Lists all players who meet the minimum attendance requirement set in your kingdom&rsquo;s configuration. Includes persona, park, waiver status, and dues status columns.</p>' +
		        '<h3>Inactive Player Roster</h3>' +
		        '<p>Players who have not met the attendance threshold. Helpful for identifying members who may have moved away or stopped playing.</p>' +
		        '<h3>Other Roster Variants</h3>' +
		        '<ul>' +
		        '<li><strong>Waivered / Unwaivered</strong> &mdash; Filters the roster by waiver status.</li>' +
		        '<li><strong>Suspended</strong> &mdash; Shows players who are currently under suspension, including dates and reason.</li>' +
		        '<li><strong>Dues Paid</strong> &mdash; Players whose dues are recorded as current.</li>' +
		        '</ul>' +
		        '<h3>The Mundane Column</h3>' +
		        '<p>Every roster variant (Player Roster, Waivered, Unwaivered, Dues Paid, and Suspended) shows a <strong>Mundane</strong> column with the player\'s real name to ORK administrators and to officers with edit rights over the kingdom or park being reported on. Everyone else does not see the column. A player who has restricted their mundane name shows &ldquo;Restricted&rdquo;. The <strong>Column Guide</strong> beside each roster lists the same columns, in the same order, as the table.</p>' +
		        '<h3>Dues Expiry Reminders</h3>' +
		        '<p>The Dues Paid report shows each player\'s <strong>Dues Through</strong> date. Players are also reminded directly: starting 30 days before their dues run out and for 30 days after they lapse, a logged-in player sees a banner such as &ldquo;Your dues expire in 12 days&rdquo; or &ldquo;Your dues lapsed 3 days ago&rdquo;, with a <strong>View my dues</strong> link and a suggestion to see their Prime Minister to renew. The same message appears as an alert on their own profile. Players with lifetime dues, or no dues on file, are not reminded. Dismissing the banner hides it for the rest of that sign-in session; it returns sooner if the dues date changes or the notice moves from expiring to lapsed. The profile alert is not dismissed with it.</p>'
		    },
		    {
		      id: 'award-specialty-reports',
		      officer: true,
		      title: 'Award & Specialty Reports',
		      audience: 'officer',
		      related: ['award-explorer', 'viewing-awards', 'recommendations-manager', 'reports-overview'],
		      body:'<h2>Award &amp; Specialty Reports</h2>' +
		        '<p>These reports cover awards, qualifications, and specialized data that officers and players frequently reference.</p>' +
		        '<h3>Knights &amp; Masters Lists</h3>' +
		        '<p>View all knighted or mastered players for a kingdom or park. Available as separate lists (Knights List, Masters List) or combined (Knights &amp; Masters). These reports are publicly accessible.</p>' +
		        '<h3>Ladder Grid</h3>' +
		        '<p>A comprehensive matrix showing every player&rsquo;s current rank in each ladder award for a kingdom or park. Columns represent individual awards; rows represent players. This is the quickest way to see who is close to their next rank.</p>' +
		        '<h3>Class Masters &amp; Paragons</h3>' +
		        '<p>Lists players who have reached Master or Paragon status in any Amtgard class, based on accumulated credits.</p>' +
		        '<h3>Custom Awards</h3>' +
		        '<p>Shows awards that do not fall into standard ladder categories, such as kingdom-specific honors or special recognitions.</p>' +
		        '<h3>Award Recommendations</h3>' +
		        '<p>An admin-only report that identifies players who may qualify for awards based on their attendance and existing award history. Useful for monarchs preparing their award lists.</p>' +
		        '<h3>Beltline Explorer</h3>' +
		        '<p>Visualizes mentorship and peerage chains within a kingdom. See which knights have belted which squires, and trace the lineage across generations of players.</p>' +
		        '<h3>Reeve &amp; Corpora Qualified</h3>' +
		        '<p>Lists players who meet the qualification requirements for Reeve or Corpora certification based on their recorded credits and attendance.</p>' +
		        '<h3>Kingdom Officer Directory</h3>' +
		        '<p>A consolidated list of all current park-level officers across an entire kingdom, making it easy to find contact points for any chapter.</p>' +
		        '<h3>Other Specialty Reports</h3>' +
		        '<ul>' +
		        '<li><strong>Guild Report</strong> &mdash; Guild membership and activity data by kingdom or park.</li>' +
		        '<li><strong>Heraldry Galleries</strong> &mdash; Browse uploaded heraldry images for players, parks, units, kingdoms, or events.</li>' +
		        '<li><strong>Closest Parks</strong> &mdash; Find the nearest parks to a given location.</li>' +
		        '</ul>'
		    },
		    {
		      id: 'population-explorer',
		      title: 'Population Explorer',
		      audience: 'player',
		      since: '3.5.7',
		      related: ['award-explorer', 'reports-overview', 'attendance-reports', 'principalities'],
		      body:'<h2>Population Explorer</h2>' +
		        '<p>The <strong>Population Explorer</strong> lists the players of one kingdom or park who match rules you build, with the columns you choose. Use it to answer questions such as &ldquo;who has signed in at least six times in the last six months but has not paid dues?&rdquo; It shows personas only &mdash; no real names or email addresses, on screen or in the export.</p>' +
		        '<h3>Where to Find It</h3>' +
		        '<ol>' +
		        '<li><strong>Log in</strong> &mdash; the report needs a signed-in account; any logged-in player can run it.</li>' +
		        '<li><strong>Reports</strong> &mdash; open that tab on a kingdom or park profile.</li>' +
		        '<li><strong>Population Explorer</strong> &mdash; choose it in the <strong>Players</strong> group.</li>' +
		        '</ol>' +
		        '<h3>Who Is Included</h3>' +
		        '<ul>' +
		        '<li>On a <strong>park</strong>, every player whose home park is that park, active or not.</li>' +
		        '<li>On a <strong>kingdom</strong>, every player whose home kingdom is that kingdom, active or not. A kingdom\'s principalities are included only when the kingdom has turned on <strong>Include Principality in Statistics</strong>.</li>' +
		        '<li>Legends (In Memoriam players) are left out unless a rule asks for them.</li>' +
		        '</ul>' +
		        '<h3>Building Rules</h3>' +
		        '<p>In the <strong>Filters</strong> card, use <strong>+ Rule</strong> to add a condition and <strong>+ Group</strong> to nest conditions, with an AND/OR switch for each group. Rules are grouped by topic:</p>' +
		        '<ul>' +
		        '<li><strong>Activity</strong> &mdash; last sign-in date or days ago, player since, sign-ins in the last N months, total sign-ins, last class played, and classes played recently.</li>' +
		        '<li><strong>Location</strong> &mdash; home kingdom, home park, and the park of the last sign-in.</li>' +
		        '<li><strong>Status</strong> &mdash; dues paid, dues paid through, waivered, active, and Legend. Officers of the kingdom or park also get <strong>Suspended</strong> and <strong>Banned</strong>.</li>' +
		        '<li><strong>Peerage</strong>, <strong>Awards</strong>, and <strong>Ladder Award Ranks</strong> &mdash; knighthoods, masterhoods, paragons, specific awards, award counts, and ladder ranks.</li>' +
		        '<li><strong>Qualifications</strong> &mdash; Reeve qualified and Corpora qualified.</li>' +
		        '</ul>' +
		        '<p>The <strong>Sign-ins counted</strong> switch (<strong>In-Person</strong>, <strong>Online</strong>, or <strong>All</strong>) applies to every sign-in rule and column. Pick columns in the <strong>Columns</strong> card (Persona is always shown), then press <strong>Run</strong>.</p>' +
		        '<h3>Results, Export, and Sharing</h3>' +
		        '<ul>' +
		        '<li>The results table can be sorted, searched, and printed. Up to 5,000 matches are shown.</li>' +
		        '<li><strong>Export</strong> downloads the results as an Excel file. It is available after a successful run.</li>' +
		        '<li><strong>Copy link</strong> copies a link that carries your rules, columns, and scope (not the results). Anyone logged in who opens it sees the report run with the same settings.</li>' +
		        '<li><strong>Help</strong> opens the full Population Explorer guide, including a reference for every rule.</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> Very broad searches can time out with &ldquo;This query took too long &mdash; narrow your filter.&rdquo; You can run one Population Explorer search at a time.</blockquote>'
		    },
		    {
		      id: 'award-explorer',
		      title: 'Award Explorer',
		      audience: 'player',
		      since: '3.5.7',
		      related: ['population-explorer', 'award-specialty-reports', 'viewing-awards'],
		      body:'<h2>Award Explorer</h2>' +
		        '<p>The <strong>Award Explorer</strong> lists award grants, one row per award given, newest first &mdash; so a player with five awards appears five times. Where the <a href="#help/population-explorer" class="orkdoc-xref" data-doc="population-explorer">Population Explorer</a> lists <em>players</em>, the Award Explorer lists <em>awards</em>.</p>' +
		        '<h3>Where to Find It</h3>' +
		        '<ol>' +
		        '<li><strong>Log in</strong> &mdash; award records are public, but this report is available only to signed-in members.</li>' +
		        '<li><strong>Reports</strong> &mdash; open that tab on a kingdom or park profile.</li>' +
		        '<li><strong>Award Explorer</strong> &mdash; choose it in the <strong>Awards</strong> group.</li>' +
		        '</ol>' +
		        '<h3>Searching</h3>' +
		        '<ul>' +
		        '<li>Opening it from a kingdom or park starts with a filter for players who belong there now. You can remove that filter to search everywhere. Nothing runs until you press <strong>Run</strong>.</li>' +
		        '<li>The search box finds a recipient or an award by name.</li>' +
		        '<li>The date window defaults to <strong>Last 12 months</strong>; choose <strong>Last 5 years</strong> or <strong>Everything</strong> to see older awards.</li>' +
		        '<li><strong>Quick picks</strong> &mdash; <strong>Knights</strong>, <strong>Masterhoods</strong>, <strong>Paragons</strong>, <strong>Ladder awards</strong>, <strong>Titles</strong>, and <strong>Kingdom-level</strong> &mdash; replace your rules with a ready-made search and run it.</li>' +
		        '<li>The <strong>Filters</strong> card builds rules about when an award was given, which award, where it was given, and who received or gave it.</li>' +
		        '<li>Revoked awards and awards stripped from a player are left out unless you tick <strong>Include revoked awards</strong> or <strong>Include awards stripped from a player</strong>.</li>' +
		        '</ul>' +
		        '<h3>Reading the Results</h3>' +
		        '<p>A plain-English sentence above the table summarizes the search. <strong>Recipient\'s park</strong> and <strong>Recipient\'s kingdom</strong> are where the player belongs today; <strong>Park it was given in</strong> and <strong>Kingdom it was given in</strong> are recorded on the award itself. <strong>Given by</strong> is the person recorded as giving the award, not whoever typed it in. Awards with no recorded date never match a date rule &mdash; use the <strong>Date is unknown</strong> rule to find them.</p>' +
		        '<h3>Export and Sharing</h3>' +
		        '<ul>' +
		        '<li><strong>CSV</strong> downloads every loaded row (up to 5,000), not just the current page.</li>' +
		        '<li><strong>Copy link</strong> shares your filters, columns, and date range. Someone opening the link sees a banner explaining it is a shared filter, with a <strong>Start over with a blank report</strong> button.</li>' +
		        '<li><strong>Help</strong> opens the full Award Explorer guide.</li>' +
		        '</ul>'
		    },
		    {
		      id: 'voting-eligibility',
		      officer: true,
		      title: 'Voting Eligibility',
		      audience: 'officer',
		      related: ['how-attendance-works', 'waivers-dues', 'attendance-roster-reports'],
		      body:'<h2>Voting Eligibility</h2>' +
		        '<p>Many kingdoms hold elections for offices such as Monarch and Prime Minister, and those elections have rules about who is allowed to vote. The <strong>Voting Eligible Players</strong> report does the bookkeeping for you &mdash; it looks at every player\'s recent attendance, waiver, dues, and membership records and tells you, at a glance, who currently qualifies to vote.</p>' +
		        '<h3>Where to Find It</h3>' +
		        '<p>Open the <strong>Reports</strong> tab on a kingdom or park profile and look for <strong>Voting Eligible Players</strong>. This report is enabled for a set of participating kingdoms (for example Emerald Hills, Dragonspine, and Winter\'s Edge, among others). If your kingdom has not turned it on yet, the report will say that voting eligibility reporting has not been configured for that kingdom.</p>' +
		        '<h3>How Eligibility Is Determined</h3>' +
		        '<p>Each participating kingdom configures its own voting rules, so the exact requirements vary from kingdom to kingdom. In general, to be marked eligible a player must:</p>' +
		        '<ul>' +
		        '<li>Have a <strong>signed waiver</strong> on file.</li>' +
		        '<li>Have <strong>current dues</strong>.</li>' +
		        '<li>Meet a <strong>recent attendance requirement</strong> &mdash; a minimum number of sign-ins (or attendance weeks, days, or credits) within a set time window, counted either across the whole kingdom or just at the player\'s home park.</li>' +
		        '<li>In some kingdoms, have been a <strong>chapter member for a minimum number of months</strong>.</li>' +
		        '</ul>' +
		        '<p>The exact thresholds and time window for your kingdom are always printed at the top of the report, so you never have to guess what the current rules are.</p>' +
		        '<h3>Sign-ins Spread Across Months</h3>' +
		        '<p>Some kingdoms also require the counted sign-ins to fall in more than one calendar month. Painted Skies, for example, asks for six sign-ins in the past six months, spread across at least two different months. For these kingdoms the report adds a <strong>Months</strong> column showing how many different calendar months a player\'s counted sign-ins fall in, marked against the number required.</p>' +
		        '<p>Where a kingdom also sets a minimum age, the rules summary says so. The ORK does not hold birth dates, so officers must confirm age by hand.</p>' +
		        '<h3>Online Sign-ins</h3>' +
		        '<p>Some kingdoms do not count online or virtual gatherings toward voting attendance. When a kingdom uses that rule, sign-ins at events with &ldquo;Online&rdquo; in the name are left out of the totals, and the report can show an <strong>excluded online sign-in count</strong> so you can see how many of a player\'s sign-ins were set aside. This is informational only &mdash; it explains why a total may look lower than expected.</p>' +
		        '<h3>Active Knights</h3>' +
		        '<p>Kingdoms that grant Knights a vote can also flag <strong>Active Knights</strong>. A player is counted as an Active Knight when they are a Knight <em>and</em> meet a minimum total sign-in count during the same attendance window. The required number is shown in the report\'s rules summary.</p>' +
		        '<h3>The Voting Badge on Player Profiles</h3>' +
		        '<p>When a player belongs to a participating kingdom and currently qualifies, a <strong>Voting Eligible</strong> badge appears on their profile. The badge loads a moment after the rest of the profile, so it may pop in shortly after the page finishes drawing. In kingdoms that distinguish province-level from kingdom-level voting, the badge also notes which level the player is eligible for.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> Eligibility is calculated live from current records. If a player expects the badge but does not see it, double-check that their waiver and dues are up to date and that they have enough recent sign-ins for the window shown at the top of the report.</blockquote>'
		    },
		    {
		      id: 'inactivity-reports',
		      officer: true,
		      title: 'Inactive Parks & Kingdoms',
		      audience: 'admin',
		      related: ['park-activity', 'admin-dashboard', 'reports-overview'],
		      body:'<h2>Inactive Parks &amp; Kingdoms</h2>' +
		        '<p>These administrative reports help you keep an eye on chapters that have wound down. They list parks, kingdoms, and principalities that have been marked <strong>Retired</strong>, so you can review which groups are no longer active and when they last recorded attendance.</p>' +
		        '<h3>Inactive Parks</h3>' +
		        '<p>Lists every park with a Retired status. You can view all retired parks across the system or filter the list down to a single kingdom. Each row shows the park\'s kingdom, its type, the date of its <strong>last recorded attendance</strong> (or &ldquo;Never&rdquo; if a park never logged any), and when the record was last modified. The summary at the top counts how many parks are listed, how many kingdoms they span, and how many never recorded any attendance.</p>' +
		        '<h3>Inactive Kingdoms &amp; Principalities</h3>' +
		        '<p>Lists every kingdom and principality with a Retired status, along with each one\'s parent kingdom (for principalities), its last recorded attendance, and its last-modified date. The summary separates the count of inactive kingdoms from inactive principalities.</p>' +
		        '<h3>Exporting</h3>' +
		        '<p>Both reports include an <strong>Export CSV</strong> button so you can pull the list into a spreadsheet, and a <strong>Print</strong> option for a clean paper copy.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> A park or kingdom appears here because someone set its status to Retired. If an active group shows up by mistake, correct its status from its profile and it will drop off the list.</blockquote>'
		    },
		    {
		      id: 'park-activity',
		      officer: true,
		      title: 'Park Activity Report',
		      audience: 'officer',
		      since: '3.5.7',
		      related: ['inactivity-reports', 'admin-dashboard', 'attendance-roster-reports'],
		      body:'<h2>Park Activity Report</h2>' +
		        '<p>The <strong>Park Activity</strong> report lists every active park with its most recent attendance and its sign-in totals over a chosen window. It is a quick way to spot chapters that have gone quiet before they need to be retired (see <a href="#help/inactivity-reports" class="orkdoc-xref" data-doc="inactivity-reports">Inactive Parks &amp; Kingdoms</a>).</p>' +
		        '<h3>Who Can Use It</h3>' +
		        '<ul>' +
		        '<li><strong>ORK Administrators</strong> open it from the <strong>Reports</strong> list on the Admin Dashboard and can view any kingdom, or <strong>All Kingdoms</strong> at once.</li>' +
		        '<li><strong>Kingdom officers</strong> with edit rights over their kingdom can also run it, limited to their own kingdom.</li>' +
		        '</ul>' +
		        '<h3>Options</h3>' +
		        '<ul>' +
		        '<li><strong>Kingdom</strong> &mdash; which kingdom to report on (administrators only).</li>' +
		        '<li><strong>Window</strong> &mdash; Last 12 months, Last 24 months (the default), Last 36 months, or Last 5 years.</li>' +
		        '<li><strong>Include retired parks</strong> &mdash; also list parks marked Retired.</li>' +
		        '</ul>' +
		        '<p>Press <strong>Run Report</strong> to apply your choices.</p>' +
		        '<h3>What It Shows</h3>' +
		        '<p>Summary cards count the parks listed, total attendances in the window, parks <strong>Quiet &gt; 90 Days</strong>, and parks with <strong>No Attendance Ever</strong>. The table shows each park\'s kingdom, type, <strong>Last Attendance</strong>, <strong>Days Inactive</strong>, <strong>Sign-in Days</strong>, <strong>Attendances</strong>, and <strong>Players</strong> for the window. Use <strong>Export CSV</strong> or <strong>Print</strong> to take the list elsewhere.</p>'
		    }
		  ]
		},
		{
		  id: 'administration',
		  officer: true,
		  title: 'Administration',
		  icon: 'fas fa-cogs',
		  articles: [
		    {
		      id: 'admin-dashboard',
		      officer: true,
		      title: 'Admin Dashboard',
		      audience: 'admin',
		      related: ['admin-guide', 'permissions', 'audit-log', 'server-health'],
		      body:'<h2>Admin Dashboard</h2>' +
		        '<p>The Admin Dashboard (<strong>ORK Administration</strong>) is the system control panel for ORK Administrators. It gives a high-level overview of activity across the whole ORK and links to every global tool.</p>' +
		        '<h3>What the Dashboard Shows</h3>' +
		        '<ul>' +
		        '<li><strong>Headline cards</strong> &mdash; Awards This Year, Attendance This Year, Active Players (1yr), and Recommendations This Year, each compared with last year.</li>' +
		        '<li><strong>Kingdom Overview</strong> &mdash; A table of every active kingdom with recent attendance and player counts, with an In-Person / Online / All switch.</li>' +
		        '<li><strong>Action cards</strong> &mdash; Kingdoms (Create Kingdom, Create Park, Inactive Kingdoms), Players (Create Player, Move Player, Merge Players, Bonus Credits), Parks (Transfer Park, Migrate Park Members, Inactive Parks), and Units &amp; Authorization (Merge Units, Global Permissions).</li>' +
		        '<li><strong>Reports</strong> &mdash; Kingdom Officer Directory, Suspended Players, Knights &amp; Masters, Kingdom-level Awards, Class Masters / Paragons, Companies &amp; Households, Top Parks by Attendance, Park Activity, New Player Attendance, Audit Log, Server Health, State of Amtgard Report, Release Feature Utilization, and Surveys.</li>' +
		        '<li><strong>Quick Links</strong> &mdash; Source Code, Global Permissions, and the Administrator Guide.</li>' +
		        '</ul>' +
		        '<h3>Cached Figures</h3>' +
		        '<p>The headline cards and the Kingdom Overview take a while to calculate, so the dashboard keeps them for up to 12 hours. A line above the cards reads <strong>Figures as of</strong> followed by the time they were calculated. Click <strong>Refresh stats</strong> to recompute them now; it takes a few seconds.</p>' +
		        '<h3>Who Can Access It</h3>' +
		        '<p>The Admin Dashboard is for <strong>ORK Administrators</strong> only. Anyone else who opens it is returned to the home page. Kingdom and park officers manage their own areas from the <strong>Admin</strong> button and <strong>Admin</strong> tab on their kingdom or park profile instead (see <a href="#help/kingdom-admin" class="orkdoc-xref" data-doc="kingdom-admin">Kingdom Administration</a> and <a href="#help/managing-park" class="orkdoc-xref" data-doc="managing-park">Managing Your Park</a>).</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--tip"><strong>Tip:</strong> New administrators should read the <strong>Administrator Guide</strong> first &mdash; see <a href="#help/admin-guide" class="orkdoc-xref" data-doc="admin-guide">ORK Administrator Guide</a>.</blockquote>'
		    },
		    {
		      id: 'player-admin',
		      officer: true,
		      title: 'Player Administration',
		      audience: 'officer',
		      related: ['player-merge', 'permissions', 'managing-park', 'audit-log'],
		      body:'<h2>Player Administration</h2>' +
		        '<p>Officers with the appropriate authorization can create, edit, and manage player accounts through the admin panel.</p>' +
		        '<h3>Creating a Player</h3>' +
		        '<p>To create a new player account, fill in these fields:</p>' +
		        '<ul>' +
		        '<li><strong>Persona</strong> &mdash; The player&rsquo;s Amtgard character name.</li>' +
		        '<li><strong>Username</strong> &mdash; Their login name.</li>' +
		        '<li><strong>Password</strong> &mdash; An initial password (the player should change it after first login).</li>' +
		        '<li><strong>Email</strong> &mdash; Contact email for account recovery.</li>' +
		        '<li><strong>Park</strong> &mdash; The player&rsquo;s home park.</li>' +
		        '<li><strong>Heraldry &amp; Waiver</strong> (optional) &mdash; Upload a heraldry image or a scanned waiver document.</li>' +
		        '</ul>' +
		        '<h3>Merging Duplicate Players</h3>' +
		        '<p>If a player has two accounts, you can merge them by selecting a <strong>From</strong> (source) player and a <strong>To</strong> (destination) player. All attendance, awards, authorizations, and other records from the source are transferred to the destination. The source account is then removed. For the full steps and who can merge, see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Merging players is permanent and cannot be reversed. Verify both accounts carefully before proceeding.</blockquote>' +
		        '<h3>Moving Players Between Parks</h3>' +
		        '<p>Use the <strong>Move Player</strong> or <strong>Claim Player</strong> function to transfer a player to a different park. This updates their home park record without affecting their award or attendance history.</p>' +
		        '<h3>Suspending a Player</h3>' +
		        '<p>Officers can suspend a player for a defined period. A suspension requires:</p>' +
		        '<ul>' +
		        '<li><strong>Suspended From / Until</strong> &mdash; The date range of the suspension.</li>' +
		        '<li><strong>Reason</strong> &mdash; A description of why the suspension was issued.</li>' +
		        '</ul>' +
		        '<p>Suspensions automatically lift when the &ldquo;Until&rdquo; date passes. They can also be removed manually.</p>' +
		        '<h3>Banning a Player</h3>' +
		        '<p>Banning is a more severe action that permanently blocks a player from logging in. Unlike suspension, a ban has no automatic end date. Banned players appear on the banned players list.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> A ban blocks the player from logging in until an administrator lifts it; it never ends on its own.</blockquote>'
		    },
		    {
		      id: 'permissions',
		      officer: true,
		      title: 'Permissions & Authorization',
		      audience: 'officer',
		      related: ['admin-guide', 'kingdom-admin', 'audit-log', 'player-admin'],
		      body:'<h2>Permissions &amp; Authorization</h2>' +
		        '<p>The ORK uses a three-part authorization model to control who can do what. Understanding this model helps officers and administrators manage access effectively.</p>' +
		        '<h3>The Three Parts</h3>' +
		        '<ul>' +
		        '<li><strong>Type</strong> &mdash; The kind of entity the authorization applies to: Kingdom, Park, Event, Unit, or Admin (system-wide).</li>' +
		        '<li><strong>ID</strong> &mdash; Which specific entity the authorization is for (for example, a particular kingdom or park). For Admin-level authorization, no specific ID is needed.</li>' +
		        '<li><strong>Role</strong> &mdash; The level of access granted:' +
		        '<ul>' +
		        '<li><strong>Create</strong> &mdash; Full management rights. Can add and remove members, grant awards, modify settings, and manage other authorizations for that entity.</li>' +
		        '<li><strong>Edit</strong> &mdash; Limited modification rights. Can update records and enter data but cannot manage authorizations or perform destructive actions.</li>' +
		        '<li><strong>Admin</strong> &mdash; System-wide override. Grants access to all ORK functions regardless of entity.</li>' +
		        '</ul>' +
		        '</li>' +
		        '</ul>' +
		        '<h3>How Authorization Is Assigned</h3>' +
		        '<p>When a player is elected or appointed as an officer, an administrator grants them the appropriate authorization. Officers automatically receive authorization for the entity they serve.</p>' +
		        '<h3>Authorization Hierarchy</h3>' +
		        '<p>Authorization cascades through the organizational structure:</p>' +
		        '<ul>' +
		        '<li><strong>Kingdom authorization</strong> cascades down to all parks within that kingdom.</li>' +
		        '<li><strong>Park authorization</strong> cascades to events hosted by that park.</li>' +
		        '<li><strong>Unit authorization</strong> can also be granted by kingdom-level officers.</li>' +
		        '</ul>' +
		        '<h3>Viewing &amp; Managing Authorizations</h3>' +
		        '<p>Administrators can view, add, and remove authorizations from the admin panel. Each authorization entry shows the player, entity type, entity name, and role. To add a new authorization, search for the player by persona and select the appropriate type, entity, and role.</p>' +
		        '<p>Kingdom and park officers manage their own grants from <strong>Roles &amp; Permissions</strong> on the <strong>Admin</strong> tab of their kingdom or park profile.</p>' +
		        '<h3>Who Can See the Lists</h3>' +
		        '<ul>' +
		        '<li>The <strong>system-wide</strong> list of authorizations (Global Permissions) is visible only to signed-in ORK Administrators.</li>' +
		        '<li>Lists for one specific park, kingdom, event, or unit are unaffected &mdash; for example, a unit\'s page still shows who manages that unit.</li>' +
		        '</ul>' +
		        '<h3>Granting Global Admin</h3>' +
		        '<p>The Global Permissions page includes a <strong>Granting guide</strong> button that opens the &ldquo;Granting and reviewing access&rdquo; part of the Administrator Guide (see <a href="#help/admin-guide" class="orkdoc-xref" data-doc="admin-guide">ORK Administrator Guide</a>). Read it before granting system-wide access. The administrators table shows each admin\'s <strong>Last Seen</strong> date &mdash; their last activity on the ORK, to the day.</p>' +
		        '<h3>Scoped Admin Grants Stay Scoped</h3>' +
		        '<p>An <strong>Admin</strong> role granted for a specific park or kingdom applies only to that park or kingdom. Scoped Park Admin and Kingdom Admin grants are no longer treated as system-wide authority &mdash; only a true ORK Admin authorization (with no specific entity) carries global override across the entire ORK.</p>' +
		        '<p>To make this clear, a player\'s profile banner surfaces any scoped Park Admin or Kingdom Admin grants they hold, so you can see at a glance the exact scope of someone\'s elevated access.</p>' +
		        '<h3>Restrict Mundane Name Visibility</h3>' +
		        '<p>The setting formerly called &ldquo;Restricted Account&rdquo; is now named <strong>Restrict Mundane Name Visibility</strong>, which better describes what it does: while it is on, only kingdom officers and ORK admins can see that player\'s mundane (legal) name and email. Players can now toggle their own Restrict Mundane Name Visibility setting from their profile, rather than relying on an officer to set it for them.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> If an officer steps down or is replaced, remember to remove their old authorization so they no longer have management access to that entity.</blockquote>'
		    },
		    {
		      id: 'audit-log',
		      officer: true,
		      title: 'Audit Log',
		      audience: 'admin',
		      related: ['admin-dashboard', 'permissions', 'admin-guide'],
		      body:'<h2>Audit Log</h2>' +
		        '<p>The Audit Log is a searchable record of sensitive changes made throughout the ORK. Whenever an officer or administrator performs an action that alters important data &mdash; creating or editing a player, changing park or kingdom settings, recording attendance, granting or revoking permissions, editing awards, and more &mdash; the system records who did it, when, and exactly what changed. The log gives administrators a reliable way to answer the question &ldquo;who changed this, and what did it look like before?&rdquo;</p>' +
		        '<h3>What Gets Logged</h3>' +
		        '<p>The log captures the kinds of actions that are worth keeping an accountable history of, including:</p>' +
		        '<ul>' +
		        '<li>Player creation and edits, merges, moves, suspensions, and bans</li>' +
		        '<li>Park and kingdom record changes</li>' +
		        '<li>Attendance entries and revocations</li>' +
		        '<li>Award edits and award recommendation actions</li>' +
		        '<li>Permission (authorization) grants and revocations</li>' +
		        '<li>Waiver changes</li>' +
		        '</ul>' +
		        '<h3>Filtering the Log</h3>' +
		        '<p>The viewer opens to the last seven days by default. You can narrow the results using these filters:</p>' +
		        '<ul>' +
		        '<li><strong>Start &amp; End Date</strong> &mdash; The date range to search.</li>' +
		        '<li><strong>Action</strong> &mdash; Limit the log to a single type of change (for example, only attendance edits or only permission grants).</li>' +
		        '<li><strong>By Whom</strong> &mdash; Show only changes made by a specific player.</li>' +
		        '<li><strong>Affected Record</strong> &mdash; Focus on changes to one specific player, park, kingdom, event, or unit.</li>' +
		        '</ul>' +
		        '<h3>Reading an Entry</h3>' +
		        '<p>Each row summarizes one action with a labeled <strong>action badge</strong> (such as &ldquo;Park Details Updated&rdquo;), the person who performed it, the affected record, and a timestamp. Expanding a row reveals a structured detail panel:</p>' +
		        '<ul>' +
		        '<li><strong>Before &amp; After</strong> &mdash; For edits, a side-by-side table highlights exactly which fields changed, showing the previous value next to the new one.</li>' +
		        '<li><strong>Name resolution with links</strong> &mdash; Record IDs stored in the raw data are translated into readable names (players, parks, kingdoms, events, units, awards) and linked to their profiles, so you can jump straight to the affected record.</li>' +
		        '<li><strong>Record IDs</strong> &mdash; The underlying identifiers remain visible for precise reference.</li>' +
		        '</ul>' +
		        '<h3>Coverage</h3>' +
		        '<p>History is uneven before mid-2026: player, award, and attendance changes go back to 2016, but permission changes have only been logged since May 2026. The log records who made a change, not which permission allowed it, so it cannot tell whether someone acted as an administrator or as an officer.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> The Audit Log is available to ORK Administrators only. It is a read-only history &mdash; viewing the log never changes any data.</blockquote>'
		    },
		    {
		      id: 'player-merge',
		      officer: true,
		      title: 'Merging Duplicate Players',
		      audience: 'officer',
		      related: ['player-admin', 'audit-log', 'kingdom-admin', 'managing-park'],
		      body: '<h2>Merging Duplicate Players</h2>' +
		        '<p>When a single person ends up with two player records &mdash; for example, one created at a demo and another made later at their home park &mdash; the duplicate accounts can be combined into one. Merging consolidates all of a player\'s history into a single record.</p>' +
		        '<h3>How Merging Works</h3>' +
		        '<ol>' +
		        '<li><strong>Merge Players</strong> &mdash; open the tool from the Admin Dashboard, or from your kingdom or park admin page.</li>' +
		        '<li><strong>From</strong> &mdash; select the source player, the duplicate that will be removed.</li>' +
		        '<li><strong>To</strong> &mdash; select the destination player, the record that will remain.</li>' +
		        '<li>Check both accounts, then confirm the merge.</li>' +
		        '</ol>' +
		        '<p>All attendance, awards, authorizations, and other records from the source are transferred to the destination, and the source account is then removed.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--warning"><strong>Warning:</strong> Merging is permanent and cannot be reversed. Verify both accounts carefully before proceeding &mdash; make sure they are genuinely the same person and that you have the <strong>From</strong> and <strong>To</strong> the right way around.</blockquote>' +
		        '<h3>Who Can Merge Players</h3>' +
		        '<p>Merging is no longer restricted to ORK Administrators. Officers with sufficient management rights can now merge duplicates within their own scope:</p>' +
		        '<ul>' +
		        '<li><strong>ORK Administrators</strong> &mdash; Can merge any two players, system-wide.</li>' +
		        '<li><strong>Kingdom officers</strong> &mdash; Can merge players within their kingdom from the kingdom admin page.</li>' +
		        '<li><strong>Park officers</strong> &mdash; Can merge players within their park from the park admin page.</li>' +
		        '</ul>' +
		        '<p>The <strong>Merge Players</strong> option only appears if you have the permission to use it. If you do not see it, you do not currently have merge rights at that level &mdash; contact a kingdom officer or administrator for help.</p>'
		    },
		    {
		      id: 'server-health',
		      officer: true,
		      title: 'Server Health',
		      audience: 'admin',
		      related: ['admin-dashboard', 'weather', 'audit-log'],
		      body:'<h2>Server Health</h2>' +
		        '<p>The Server Health page is a technical diagnostics dashboard for the people who keep the ORK running. It surfaces live information about the application and database so a technical administrator can spot trouble before it affects users.</p>' +
		        '<h3>What It Reports</h3>' +
		        '<ul>' +
		        '<li><strong>PHP-FPM workers</strong> &mdash; How many web-request workers are busy or idle.</li>' +
		        '<li><strong>Database metrics</strong> &mdash; Statements per second, active queries, and other database activity indicators.</li>' +
		        '<li><strong>Cache checks</strong> &mdash; The status of the Memcache and OPcache layers that keep the site fast.</li>' +
		        '<li><strong>Weather API stats</strong> &mdash; Usage of the external weather service.</li>' +
		        '<li><strong>Weather Data Freshness</strong> &mdash; How current each park\'s stored forecast is, including parks with a stale row (older than 4 hours) and parks with no weather data at all.</li>' +
		        '<li><strong>Active Queries</strong> and <strong>Active Workers</strong> &mdash; The database queries and web requests running right now.</li>' +
		        '<li><strong>Optional Checks</strong> &mdash; On-demand buttons: Check Filesystem, Check Memcache, Check OPcache, Refresh Weather, and Weather API Stats.</li>' +
		        '<li><strong>Threshold event log</strong> &mdash; A history of moments when a monitored metric crossed a warning level.</li>' +
		        '</ul>' +
		        '<p>A <strong>Load Test</strong> panel appears only on development servers, never on the live ORK.</p>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> This page is for technical administrators only and is restricted to ORK Administrators. The figures here describe server infrastructure, not Amtgard records, and are not needed for day-to-day officer tasks.</blockquote>'
		    },
		    {
		      id: 'admin-guide',
		      officer: true,
		      title: 'ORK Administrator Guide',
		      audience: 'admin',
		      since: '3.5.8',
		      related: ['admin-dashboard', 'permissions', 'audit-log', 'player-merge'],
		      body:'<h2>ORK Administrator Guide</h2>' +
		        '<p>The <strong>ORK Administrator Guide</strong> is a page inside the ORK written for global administrators. It explains what global admin is, when to use it, and &mdash; just as important &mdash; when not to.</p>' +
		        '<h3>Where to Find It</h3>' +
		        '<p>Open it from the Admin Dashboard: the <strong>Admin Guide</strong> badge in the header, the <strong>Read the guide</strong> button, or <strong>Administrator Guide</strong> under Quick Links. The Global Permissions page also links to it with a <strong>Granting guide</strong> button. The guide is available to ORK Administrators only, and shows when it was last updated.</p>' +
		        '<h3>What It Covers</h3>' +
		        '<ul>' +
		        '<li><strong>What global admin is</strong> and <strong>the core principle</strong> behind using it.</li>' +
		        '<li><strong>Do</strong> and <strong>Don\'t</strong> lists, and how to help the community.</li>' +
		        '<li><strong>High-impact actions</strong> such as merges and transfers that are hard to undo (see <a href="#help/player-merge" class="orkdoc-xref" data-doc="player-merge">Merging Duplicate Players</a>).</li>' +
		        '<li><strong>Granting and reviewing access</strong> &mdash; grant the narrowest scope and lowest level that does the job, and review the administrators list regularly using its Last Seen dates.</li>' +
		        '<li><strong>Accounts and security</strong>, <strong>what is logged</strong> in the <a href="#help/audit-log" class="orkdoc-xref" data-doc="audit-log">Audit Log</a>, and what to do <strong>when unsure</strong>.</li>' +
		        '</ul>' +
		        '<blockquote class="orkdoc-callout orkdoc-callout--note"><strong>Note:</strong> If a person\'s work is all inside one kingdom, the guide recommends granting a permission through that kingdom\'s Roles &amp; Permissions rather than global admin (see <a href="#help/permissions" class="orkdoc-xref" data-doc="permissions">Permissions &amp; Authorization</a>).</blockquote>'
		    },
		    {
		      id: 'release-utilization',
		      officer: true,
		      title: 'Release Feature Utilization',
		      audience: 'admin',
		      since: '3.5.3',
		      related: ['admin-dashboard', 'surveys-results', 'bonus-credits-managing'],
		      body:'<h2>Release Feature Utilization</h2>' +
		        '<p>The <strong>Release Feature Utilization</strong> report shows how much each ORK release\'s new features are actually being used. It helps the ORK team see which features have caught on and which need more attention.</p>' +
		        '<h3>Where to Find It</h3>' +
		        '<p>Open it from the <strong>Reports</strong> list on the Admin Dashboard. It is available to ORK Administrators only.</p>' +
		        '<h3>How It Is Organized</h3>' +
		        '<p>The <strong>Releases</strong> menu on the left lists each release by version and name. Each release has a card per feature, with headline numbers and charts &mdash; for example, Court Planner, Recommendations Manager, Surveys Created, Survey Responses &amp; Trends, Bonus Credits Awarded, Event Schedule &amp; Activity Leads, and Account Helper. A <strong>Print</strong> button produces a paper copy.</p>' +
		        '<h3>A Few Cards in Detail</h3>' +
		        '<ul>' +
		        '<li><strong>Multi-Device Sessions</strong> &mdash; Players can now stay signed in on up to six devices at once; signing in on a seventh signs the oldest one out. The card shows signed-in players right now, active sessions, players with two or more sessions, and sign-ins over the last 7 and 30 days.</li>' +
		        '<li><strong>Survey Responses &amp; Trends</strong> &mdash; Shows survey completion, including <strong>Typical time to complete</strong> (the median, in minutes) and <strong>95% finish within</strong> (the 95th percentile). The median is used because a few very long sessions made an average misleading.</li>' +
		        '</ul>' +
		        '<h3>Platform Trends</h3>' +
		        '<p>For a public view of overall ORK usage over time &mdash; visitors, sign-ins by kind of app, players on the field each week, and site traffic &mdash; see <strong>Platform Trends</strong>, linked from the Amtgard Week in Review (&ldquo;Also worth a visit: Platform Trends&rdquo;, and <strong>Trends</strong> in its footer). Each chart there has a <strong>Data table</strong> you can expand.</p>'
		    }
		  ]
		}

	]
};

/* ========== ORK Documentation Task Index ========== */
var ORKDOC_TASKS = [
	// Player tasks
	{label: 'Reset my password', article: 'forgot-password', audience: 'player'},
	{label: 'Log out of every device', article: 'logging-in', audience: 'player'},
	{label: 'Find a player or park', article: 'search', audience: 'player'},
	{label: 'Turn on dark mode', article: 'dark-mode', audience: 'player'},
	{label: 'Customize my profile', article: 'design-my-profile', audience: 'player'},
	{label: 'Upload my photo or heraldry', article: 'heraldry', audience: 'player'},
	{label: 'Check my class levels', article: 'amtgard-classes', audience: 'player'},
	{label: 'Recommend someone for an award', article: 'award-recommendations', audience: 'player'},
	{label: 'Print my scrolls', article: 'print-my-scrolls', audience: 'player'},
	{label: 'RSVP to an event', article: 'rsvp-attendance', audience: 'player'},
	{label: 'Take a survey', article: 'surveys-answering', audience: 'player'},
	{label: 'Take the Reeve\'s or Corpora test', article: 'qualtests-taking', audience: 'player'},
	{label: 'Check the park day weather', article: 'weather', audience: 'player'},
	{label: 'Start a company or household', article: 'managing-units', audience: 'player'},
	// Officer tasks
	{label: 'Enter attendance', article: 'park-attendance', audience: 'officer'},
	{label: 'Make a sign-in QR code', article: 'event-signin-links', audience: 'officer'},
	{label: 'Give an award', article: 'giving-awards', audience: 'officer'},
	{label: 'Run a court', article: 'court-planner', audience: 'officer'},
	{label: 'Work the recommendations queue', article: 'recommendations-manager', audience: 'officer'},
	{label: 'Print scrolls for a court or event', article: 'officer-scroll-printing', audience: 'officer'},
	{label: 'Create an event', article: 'creating-events', audience: 'officer'},
	{label: 'Build an event schedule', article: 'event-schedule-board', audience: 'officer'},
	{label: 'Run a tournament', article: 'creating-tournament', audience: 'officer'},
	{label: 'Build a survey', article: 'surveys-building', audience: 'officer'},
	{label: 'Set up qualification tests', article: 'qualtests-setup', audience: 'officer'},
	{label: 'Check voting eligibility', article: 'voting-eligibility', audience: 'officer'},
	{label: 'Move a player', article: 'kingdom-admin', audience: 'officer'},
	{label: 'Merge duplicate players', article: 'player-merge', audience: 'officer'},
	// Admin tasks
	{label: 'Grant officer permissions', article: 'permissions', audience: 'admin'},
	{label: 'Review the audit log', article: 'audit-log', audience: 'admin'}
];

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

	window.addEventListener('popstate', function(ev) {
		var st = ev.state, p = parseHash(location.hash);
		if (S.closing) { finishClose(); if (p) stripHash(); return; }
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
		if (act === 'copy') copyLink(b);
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
		if (!S.isOpen) return;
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

	/* ---------- Public API (+ legacy names) ---------- */
	window.orkDocOpen = function(articleId, anchorId) {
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
	window.orkDocClose = requestClose;
	window.orkDocToggleSidebar = function() { if (drawerOpen()) closeDrawer(true); else openDrawer(); };
	window.orkDocNavigate = function(sectionId, articleId) { openTo(articleId, null, {}); };
	window.orkDocShowWelcome = function() { openTo(null, null, {}); };
	window.orkDocToggleSection = function(sectionId) { S.expanded[sectionId] = !S.expanded[sectionId]; renderNav(); };
	window.orkDocExpandSection = function(sectionId) { S.expanded[sectionId] = true; openTo(null, null, {}); };

	/* Click on the backdrop (outside the container) closes. */
	_overlay.addEventListener('click', function(ev) { if (ev.target === _overlay) requestClose(); });

	/* ---------- Deep link on load ---------- */
	function boot() {
		var p = parseHash(location.hash);
		if (!p || S.isOpen) return;
		S.depth = 0;
		history.replaceState({ orkdoc: 1, depth: 0 }, '', location.href);
		openShell();
		showRoute(p.id, p.anchor, { push: false, focus: false });
		initialFocus();
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
</script>
