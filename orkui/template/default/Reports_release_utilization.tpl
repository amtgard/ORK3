<?php
/* ─────────────────────────────────────────────────────────────────────────
   Release Feature Utilization — exec-facing adoption dashboard.
   The page is an outline (ReleaseUtilization::Outline()): every card is drawn at once
   as a placeholder shaped like what it will hold. The script at the end asks for each
   card's numbers when it is within a screen of view, so only what is read is queried.
   Dark mode is driven by the shared --rp-* variables in reports.css plus the
   Highcharts dark-detection pattern copied from Admin_newplayerattendance.tpl.
   ───────────────────────────────────────────────────────────────────────── */

$releases = (isset($Releases) && is_array($Releases)) ? $Releases : [];

/* Friendly date formatter for release dates ("2026-05-13" -> "May 13, 2026"). */
$rfu_fmt_date = static function ($d) {
	if (empty($d)) {
		return '';
	}
	$ts = strtotime($d);
	return $ts ? date('M j, Y', $ts) : htmlspecialchars($d);
};
?>
<link rel="stylesheet" href="<?=HTTP_TEMPLATE?>default/style/reports.css?v=<?=filemtime(__DIR__.'/style/reports.css')?>">

<style>
/* ── Layout shell ── */
.rfu-shell { display:flex; gap:22px; align-items:flex-start; }
.rfu-nav   { position:sticky; top:14px; flex:0 0 218px; align-self:flex-start; }
.rfu-main  { flex:1 1 auto; min-width:0; }

/* ── Jump nav ── */
.rfu-nav-card {
	background: var(--rp-bg-table, var(--ork-card-bg));
	border: 1px solid var(--rp-border);
	border-radius: 10px;
	overflow: hidden;
}
.rfu-nav-head {
	font-size: 11px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase;
	color: var(--rp-text-muted);
	padding: 11px 14px 9px;
	border-bottom: 1px solid var(--rp-divider);
	background: var(--rp-bg-light);
}
.rfu-nav-link {
	display: block; text-decoration: none;
	padding: 10px 14px;
	border-left: 3px solid transparent;
	color: var(--rp-text-body);
	transition: background .12s, border-color .12s, color .12s;
}
.rfu-nav-link + .rfu-nav-link { border-top: 1px solid var(--rp-divider); }
.rfu-nav-link:hover { background: var(--rp-bg-light); border-left-color: var(--rp-accent-mid); }
.rfu-nav-link.is-active { background: var(--rp-bg-light); border-left-color: var(--rp-accent); }
.rfu-nav-ver  { font-weight: 800; font-size: 12.5px; color: var(--rp-accent); letter-spacing: .02em; }
.rfu-nav-name { font-size: 13px; font-weight: 700; color: var(--rp-text); }
.rfu-nav-date { font-size: 11px; color: var(--rp-text-muted); margin-top: 1px; }

/* ── Totals strip ── */
.rfu-totals {
	display: flex; flex-wrap: wrap; gap: 0;
	border: 1px solid var(--rp-border);
	border-radius: 10px;
	background: var(--rp-bg-table, var(--ork-card-bg));
	overflow: hidden;
	margin-bottom: 22px;
}
.rfu-total {
	flex: 1 1 0; min-width: 150px;
	padding: 14px 18px;
	border-right: 1px solid var(--rp-divider);
}
.rfu-total:last-child { border-right: none; }
.rfu-total-num   { font-size: 26px; font-weight: 800; color: var(--rp-text); line-height: 1.1; letter-spacing: -.01em; }
.rfu-total-label { font-size: 11px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--rp-text-muted); margin-top: 3px; }

/* ── Release section ── */
.rfu-release { margin-bottom: 30px; scroll-margin-top: 14px; }
.rfu-release-head {
	display: flex; align-items: baseline; flex-wrap: wrap; gap: 10px;
	padding-bottom: 10px; margin-bottom: 16px;
	border-bottom: 2px solid var(--rp-border);
}
.rfu-pill {
	display: inline-flex; align-items: center; gap: 6px;
	background: var(--rp-accent); color: #fff;
	font-weight: 800; font-size: 13px; letter-spacing: .02em;
	padding: 4px 11px; border-radius: 999px;
	/* defeat orkui.css h1-h6 gray box */
	border: none; text-shadow: none;
}
.rfu-release-name {
	font-size: 20px; font-weight: 800; color: var(--rp-text); margin: 0;
	/* defeat orkui.css h1-h6 gray box */
	background: transparent; border: none; padding: 0; border-radius: 0; text-shadow: none;
}
.rfu-release-date { font-size: 12.5px; color: var(--ork-text-on-ground); font-weight: 600; }
.rfu-release-blurb { width: 100%; font-size: 13.5px; color: var(--rp-text-body); line-height: 1.5; margin-top: 2px; }

/* ── Feature card ── */
.rfu-card {
	background: var(--rp-bg-table, var(--ork-card-bg));
	border: 1px solid var(--rp-border);
	border-radius: 12px;
	padding: 18px 20px 20px;
	margin-bottom: 16px;
}
.rfu-card-title {
	font-size: 15.5px; font-weight: 800; color: var(--rp-text); margin: 0 0 2px;
	/* defeat orkui.css h1-h6 gray box */
	background: transparent; border: none; padding: 0; border-radius: 0; text-shadow: none;
}
html[data-theme="dark"] .rfu-card-title, html[data-theme="dark"] .rfu-release-name { background: transparent; border: none; color: var(--rp-text); }
.rfu-card-desc { font-size: 13px; color: var(--rp-text-muted); line-height: 1.5; margin: 0 0 16px; }

/* ── KPI tiles ── */
.rfu-kpis {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
	gap: 12px;
	margin-bottom: 8px;
}
.rfu-kpi {
	position: relative;
	background: var(--rp-bg-light);
	border: 1px solid var(--rp-border);
	border-radius: 10px;
	padding: 13px 14px 14px;
}
.rfu-kpi-value { font-size: 27px; font-weight: 800; color: var(--rp-text); line-height: 1.05; letter-spacing: -.01em; }
.rfu-kpi-label {
	display: flex; align-items: center; gap: 5px;
	font-size: 12px; font-weight: 600; color: var(--rp-text-body); margin-top: 4px; line-height: 1.35;
}
.rfu-kpi-pct { font-size: 11.5px; font-weight: 700; color: var(--rp-accent); margin-top: 9px; }
.rfu-bar { height: 5px; border-radius: 999px; background: var(--rp-border); margin-top: 5px; overflow: hidden; }
.rfu-bar-fill { height: 100%; border-radius: 999px; background: var(--rp-accent); }

/* ── Before/after delta pill (themed for light + dark) ── */
.rfu-delta {
	display: inline-flex; align-items: center; gap: 4px;
	margin-top: 8px;
	padding: 2px 8px; border-radius: 999px;
	font-size: 11.5px; font-weight: 800; letter-spacing: .01em; line-height: 1.4;
	/* defeat any inherited heading styling */
	border: 1px solid transparent; text-shadow: none;
}
.rfu-delta-up   { background: #dcfce7; color: #15803d; border-color: #bbf7d0; }
.rfu-delta-down { background: #fee2e2; color: #b91c1c; border-color: #fecaca; }
.rfu-delta-flat { background: var(--rp-bg-light); color: var(--rp-text-muted); border-color: var(--rp-border); }
[data-theme="dark"] .rfu-delta-up   { background: rgba(16,185,129,.16);  color: #6ee7b7; border-color: rgba(16,185,129,.35); }
[data-theme="dark"] .rfu-delta-down { background: rgba(239,68,68,.16);   color: #fca5a5; border-color: rgba(239,68,68,.35); }
[data-theme="dark"] .rfu-delta-flat { background: rgba(148,163,184,.14); color: #cbd5e0; border-color: rgba(148,163,184,.3); }
@media (prefers-color-scheme: dark) {
	:root:not([data-theme="light"]) .rfu-delta-up   { background: rgba(16,185,129,.16);  color: #6ee7b7; border-color: rgba(16,185,129,.35); }
	:root:not([data-theme="light"]) .rfu-delta-down { background: rgba(239,68,68,.16);   color: #fca5a5; border-color: rgba(239,68,68,.35); }
	:root:not([data-theme="light"]) .rfu-delta-flat { background: rgba(148,163,184,.14); color: #cbd5e0; border-color: rgba(148,163,184,.3); }
}

/* ── Hint (CSS data-tip, no native title) ── */
.rfu-hint {
	display: inline-flex; align-items: center; justify-content: center;
	width: 14px; height: 14px; flex: 0 0 14px;
	border-radius: 50%; background: var(--rp-border); color: var(--rp-text-muted);
	font-size: 9px; font-weight: 800; font-style: normal; cursor: help; position: relative;
}
.rfu-hint::after {
	content: attr(data-tip);
	position: absolute; bottom: 150%; left: 50%; transform: translateX(-50%);
	white-space: normal; width: max-content; max-width: 220px;
	background: #1a2035; color: #f1f5f9;
	font-size: 11px; font-weight: 500; line-height: 1.4; text-align: left;
	padding: 7px 9px; border-radius: 6px;
	box-shadow: 0 4px 14px rgba(0,0,0,.35);
	opacity: 0; visibility: hidden; transition: opacity .12s; z-index: 50; pointer-events: none;
}
.rfu-hint:hover::after { opacity: 1; visibility: visible; }

/* ── Charts ── */
.rfu-charts { margin-top: 18px; display: grid; grid-template-columns: 1fr; gap: 18px; }
.rfu-chart-title { font-size: 12.5px; font-weight: 700; color: var(--rp-text-body); margin: 0 0 6px; }
.rfu-chart-empty {
	display: flex; flex-direction: column; align-items: center; justify-content: center;
	height: 200px; gap: 8px;
	border: 1px dashed var(--rp-border); border-radius: 10px;
	color: var(--rp-text-muted); font-size: 13px;
}
.rfu-chart-empty i { font-size: 24px; opacity: .4; }

/* ── Link tiles ── */
.rfu-links {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
	gap: 12px;
	margin-top: 18px;
}
.rfu-link-tile {
	background: var(--rp-bg-light);
	border: 1px solid var(--rp-border);
	border-radius: 10px;
	padding: 13px 14px 12px;
	min-width: 0;
}
.rfu-link-title {
	font-size: 11px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase;
	color: var(--rp-text-muted);
	margin: 0 0 8px;
	line-height: 1.35;
}
.rfu-link-item { padding: 5px 0; min-width: 0; }
.rfu-link-item + .rfu-link-item { border-top: 1px solid var(--rp-divider); }
.rfu-link-a {
	display: inline-flex; align-items: baseline; gap: 6px;
	font-size: 13px; font-weight: 600; line-height: 1.4;
	color: var(--rp-accent); text-decoration: none;
	max-width: 100%;
}
.rfu-link-a:hover { color: var(--rp-accent-mid); text-decoration: underline; }
.rfu-link-a i { font-size: 10px; opacity: .55; flex: 0 0 auto; }
.rfu-link-sub {
	font-size: 11.5px; color: var(--rp-text-muted); line-height: 1.35; margin-top: 1px;
	overflow-wrap: anywhere;
}

/* ── Placeholders: tiles, chart and links where the real ones will land ── */
.rfu-sk {
	display: block; border-radius: 6px;
	background: linear-gradient(100deg, var(--rfu-sk-base) 35%, var(--rfu-sk-glow) 50%, var(--rfu-sk-base) 65%) 0 0 / 300% 100%;
	animation: rfu-sheen 1.7s ease-in-out infinite;
	animation-delay: calc(var(--i, 0) * 70ms);
}
.rp-root { --rfu-sk-base: #e2e8f0; --rfu-sk-glow: #f8fafc; }
[data-theme="dark"] .rp-root { --rfu-sk-base: #2d3748; --rfu-sk-glow: #46546b; }
@media (prefers-color-scheme: dark) {
	:root:not([data-theme="light"]) .rp-root { --rfu-sk-base: #2d3748; --rfu-sk-glow: #46546b; }
}
.rfu-sk-total { width: 88px; height: 26px; margin: 2px 0; }
.rfu-sk-num   { width: 46%; height: 25px; }
.rfu-sk-label { width: 82%; height: 11px; margin-top: 10px; }
.rfu-sk-bar   { width: 100%; height: 5px; margin-top: 24px; border-radius: 999px; }
.rfu-sk-title { width: 210px; max-width: 70%; height: 12px; margin: 2px 0 10px; }
.rfu-sk-line  { width: 78%; height: 12px; margin: 13px 0; }
.rfu-sk-line:nth-child(odd) { width: 60%; }
.rfu-sk-chart {
	display: flex; align-items: flex-end; gap: 4%;
	height: 320px; padding: 24px 5% 0;
	border-bottom: 2px solid var(--rp-border);
}
.rfu-sk-col {
	flex: 1; height: var(--h); border-radius: 6px 6px 0 0; transform-origin: bottom;
	animation: rfu-sheen 1.7s ease-in-out infinite, rfu-breathe 2.2s ease-in-out infinite alternate;
	animation-delay: calc(var(--i) * 70ms), calc(var(--i) * -310ms);
}
@keyframes rfu-sheen   { from { background-position: 100% 0; } to { background-position: 0 0; } }
@keyframes rfu-breathe { from { transform: scaleY(.72); } to { transform: scaleY(1); } }

/* ── The real thing arriving: tiles rise in one after another, bars fill ── */
.rfu-in .rfu-kpi, .rfu-in .rfu-link-tile, .rfu-in .rfu-charts { animation: rfu-rise .38s cubic-bezier(.2,.7,.3,1) backwards; }
.rfu-in .rfu-kpi:nth-child(2) { animation-delay: 40ms; }
.rfu-in .rfu-kpi:nth-child(3) { animation-delay: 80ms; }
.rfu-in .rfu-kpi:nth-child(4) { animation-delay: 120ms; }
.rfu-in .rfu-kpi:nth-child(n+5) { animation-delay: 160ms; }
.rfu-in .rfu-bar-fill { animation: rfu-fill .7s .15s cubic-bezier(.2,.7,.3,1) backwards; }
@keyframes rfu-rise { from { opacity: 0; transform: translateY(10px); } }
@keyframes rfu-fill { from { width: 0; } }
@media (prefers-reduced-motion: reduce) {
	.rfu-sk, .rfu-sk-col, .rfu-in .rfu-kpi, .rfu-in .rfu-link-tile, .rfu-in .rfu-charts, .rfu-in .rfu-bar-fill { animation: none; }
}

.rfu-failed {
	display: flex; flex-wrap: wrap; align-items: center; gap: 10px 14px;
	padding: 14px 16px; border: 1px dashed var(--rp-border); border-radius: 10px;
	color: var(--rp-text-body); font-size: 13px;
}
.rfu-failed span { flex: 1 1 240px; }
.rfu-retry {
	font: inherit; font-weight: 700; color: var(--rp-accent); cursor: pointer;
	background: var(--rp-bg-light); border: 1px solid var(--rp-border); border-radius: 8px; padding: 6px 14px;
}

.rfu-empty-state { padding: 48px 16px; text-align: center; color: var(--ork-text-on-ground); font-size: 14px; }
.rfu-empty-state i { font-size: 30px; display: block; margin-bottom: 12px; opacity: .4; }

@media (max-width: 820px) {
	.rfu-shell { flex-direction: column; }
	.rfu-nav { position: static; flex-basis: auto; width: 100%; }
}

/* ── Print: full-width content, no chrome, stable KPI grid ─────────────
   The release rail duplicates the section headings, the site nav is
   noise on paper, and the narrow print viewport otherwise trips the
   820px mobile styles (stacking KPI cards one per row across 30+ pages).
   Chart SVGs are resized by the beforeprint hook below. */
@media print {
	#newmenu, .rfu-nav, .rp-header-actions, .rp-context { display: none !important; }
	body { padding-top: 0 !important; }
	.rfu-shell { display: block; }
	.rfu-main { width: 100%; }
	.rfu-kpis { grid-template-columns: repeat(3, 1fr); }
	.rfu-skeleton, .rfu-screen-only { display: none; }
	.rfu-in .rfu-kpi, .rfu-in .rfu-link-tile, .rfu-in .rfu-charts, .rfu-in .rfu-bar-fill { animation: none; }
	.rfu-card[aria-busy="true"] .rfu-card-body::after { content: 'Not loaded. Use the Print button on the page to load every card first.'; font-size: 12px; font-style: italic; }
	.rfu-kpi, .rfu-feature, .rfu-total { break-inside: avoid; }
	.rfu-release-head { break-after: avoid; }
	.rfu-charts > div { max-width: 100% !important; }
}
</style>

<div class="rp-root">

	<!-- Header -->
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-rocket rp-header-icon"></i>
				<h1 class="rp-header-title">Release Feature Utilization</h1>
			</div>
			<div class="rp-header-scope">
				<span class="rp-scope-chip"><i class="fas fa-clock"></i> <span>Generated <?=date('M j, Y, g:i A T')?><span class="rfu-screen-only">, loading as you scroll</span></span></span>
			</div>
		</div>
		<div class="rp-header-actions">
			<button class="rp-btn-ghost" type="button" id="rfu-print"><i class="fas fa-print"></i> <span>Print</span></button>
		</div>
	</div>

	<!-- Context strip -->
	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon"></i>
		<span>Adoption metrics for features shipped in each ORK release — how widely the org is actually using what we build.</span>
	</div>

<?php if (empty($releases)): ?>

	<div class="rfu-empty-state">
		<i class="fas fa-box-open"></i>
		No release utilization data is available yet.
	</div>

<?php else: ?>

	<!-- Totals strip -->
	<div class="rfu-totals" style="margin-top:20px;">
		<div class="rfu-total">
			<div class="rfu-total-num" data-rfu-total="active_players"><span class="rfu-sk rfu-sk-total"></span></div>
			<div class="rfu-total-label">Active Players</div>
		</div>
		<div class="rfu-total">
			<div class="rfu-total-num" data-rfu-total="players_with_design"><span class="rfu-sk rfu-sk-total"></span></div>
			<div class="rfu-total-label">Players With a Design</div>
		</div>
		<div class="rfu-total">
			<div class="rfu-total-num" data-rfu-total="active_recommendations"><span class="rfu-sk rfu-sk-total"></span></div>
			<div class="rfu-total-label">Active Recommendations</div>
		</div>
	</div>

	<div class="rfu-shell">

		<!-- Jump nav -->
		<nav class="rfu-nav">
			<div class="rfu-nav-card">
				<div class="rfu-nav-head"><i class="fas fa-list-ul"></i> Releases</div>
<?php foreach ($releases as $_ri => $_rel): ?>
<?php $_anchor = 'rfu-rel-' . $_ri; ?>
				<a class="rfu-nav-link<?=$_ri === 0 ? ' is-active' : ''?>" href="#<?=$_anchor?>" data-rfu-target="<?=$_anchor?>">
					<div class="rfu-nav-ver"><?=htmlspecialchars($_rel['version'] ?? '')?> <span class="rfu-nav-name"><?=htmlspecialchars($_rel['name'] ?? '')?></span></div>
					<div class="rfu-nav-date"><?=$rfu_fmt_date($_rel['date'] ?? '')?></div>
				</a>
<?php endforeach; ?>
			</div>
		</nav>

		<!-- Releases -->
		<div class="rfu-main">
<?php foreach ($releases as $_ri => $_rel): ?>
<?php
	$_anchor   = 'rfu-rel-' . $_ri;
	$_features = (isset($_rel['features']) && is_array($_rel['features'])) ? $_rel['features'] : [];
?>
			<section class="rfu-release" id="<?=$_anchor?>">
				<div class="rfu-release-head">
					<span class="rfu-pill"><i class="fas fa-tag"></i> <?=htmlspecialchars($_rel['version'] ?? '')?></span>
					<h2 class="rfu-release-name"><?=htmlspecialchars($_rel['name'] ?? '')?></h2>
<?php if (!empty($_rel['date'])): ?>
					<span class="rfu-release-date"><i class="far fa-calendar-alt"></i> <?=$rfu_fmt_date($_rel['date'])?></span>
<?php endif; ?>
<?php if (!empty($_rel['blurb'])): ?>
					<div class="rfu-release-blurb"><?=htmlspecialchars($_rel['blurb'])?></div>
<?php endif; ?>
				</div>

<?php if (empty($_features)): ?>
				<div class="rfu-card"><div class="rfu-card-desc" style="margin:0;">No features tracked for this release yet.</div></div>
<?php else: ?>
<?php foreach ($_features as $_feat): ?>
<?php [$_nKpis, $_nCharts, $_nLinks] = $_feat['shape']; ?>
				<div class="rfu-card" data-rfu-card="<?=htmlspecialchars($_feat['key'])?>" aria-busy="true">
					<h3 class="rfu-card-title"><?=htmlspecialchars($_feat['title'])?></h3>
					<p class="rfu-card-desc"><?=htmlspecialchars($_feat['description'])?></p>
					<div class="rfu-card-body">
						<div class="rfu-skeleton" aria-hidden="true">
							<div class="rfu-kpis">
<?php for ($_i = 0; $_i < $_nKpis; $_i++): ?>
								<div class="rfu-kpi rfu-sk-tile" style="--i:<?=$_i?>"><span class="rfu-sk rfu-sk-num"></span><span class="rfu-sk rfu-sk-label"></span><span class="rfu-sk rfu-sk-bar"></span></div>
<?php endfor; ?>
							</div>
<?php if ($_nCharts > 0): ?>
							<div class="rfu-charts">
<?php for ($_i = 0; $_i < $_nCharts; $_i++): ?>
								<div>
									<span class="rfu-sk rfu-sk-title"></span>
									<div class="rfu-sk-chart"><?php foreach ([46, 72, 58, 88, 64, 38, 52] as $_b => $_h): ?><span class="rfu-sk rfu-sk-col" style="--h:<?=$_h?>%;--i:<?=$_b?>"></span><?php endforeach; ?></div>
								</div>
<?php endfor; ?>
							</div>
<?php endif; ?>
<?php if ($_nLinks > 0): ?>
							<div class="rfu-links">
<?php for ($_i = 0; $_i < $_nLinks; $_i++): ?>
								<div class="rfu-link-tile rfu-sk-tile" style="--i:<?=$_i?>"><span class="rfu-sk rfu-sk-title"></span><span class="rfu-sk rfu-sk-line"></span><span class="rfu-sk rfu-sk-line"></span><span class="rfu-sk rfu-sk-line"></span></div>
<?php endfor; ?>
							</div>
<?php endif; ?>
						</div>
					</div>
				</div>
<?php endforeach; ?>
<?php endif; ?>
			</section>
<?php endforeach; ?>
		</div><!-- /.rfu-main -->

	</div><!-- /.rfu-shell -->

<?php endif; ?>

</div><!-- /.rp-root -->

<?php if (!empty($releases)): ?>
<script src="https://code.highcharts.com/highcharts.js"></script>
<script>
(function () {
	/* Dark-mode detection — same approach as Admin_newplayerattendance.tpl */
	function _rfuIsDark() {
		var a = document.documentElement.getAttribute('data-theme');
		return a === 'dark' || (!a && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
	}
	function _rfuTooltipTheme(dk) {
		return { backgroundColor: dk ? '#1a2035' : '#fff', borderColor: dk ? '#818cf8' : '#ccc', style: { color: dk ? '#f1f5f9' : '#333' } };
	}

	/* Palette that reads in both themes. */
	var RFU_COLORS = ['#6366f1', '#10b981', '#f59e0b', '#ef4444', '#06b6d4', '#a855f7', '#84cc16', '#ec4899'];

	var specs = [];   // every chart drawn so far, for a redraw when the theme changes
	var charts = [];

	function buildOne(spec) {
		var dk    = _rfuIsDark();
		var type  = spec.type || 'column';
		var axisLabel = dk ? '#cbd5e0' : '#333';
		var axisTitle = dk ? '#a0aec0' : '#666';
		var gridCol   = dk ? '#2d3748' : '#e6e6e6';
		var lineCol   = dk ? '#4a5568' : '#ccd6eb';

		var cfg = {
			chart  : { renderTo: spec.id, type: (type === 'bar' ? 'bar' : (type === 'pie' ? 'pie' : 'column')), backgroundColor: 'transparent', style: { fontFamily: 'inherit' } },
			title  : { text: null },
			colors : RFU_COLORS,
			credits: { enabled: false },
			tooltip: _rfuTooltipTheme(dk),
			legend : { enabled: true, itemStyle: { color: axisLabel }, itemHoverStyle: { color: dk ? '#fff' : '#000' } }
		};

		if (type === 'pie') {
			var cats = spec.categories || [];
			var vals = spec.data || [];
			var pieData = cats.map(function (c, i) { return { name: c, y: Number(vals[i]) || 0 }; });
			cfg.plotOptions = { pie: {
				allowPointSelect: true, cursor: 'pointer', borderWidth: 0,
				dataLabels: { enabled: true, format: '{point.name}: {point.y}', style: { color: axisLabel, textOutline: 'none', fontWeight: '600' } }
			}};
			cfg.series = [{ name: spec.title || 'Share', colorByPoint: true, data: pieData }];
		} else {
			cfg.xAxis = {
				categories: spec.categories || [],
				labels: { style: { fontSize: '11px', color: axisLabel } },
				lineColor: lineCol, tickColor: lineCol
			};
			if (type !== 'bar') { cfg.xAxis.labels.rotation = -25; }
			cfg.yAxis = {
				title: { text: null, style: { color: axisTitle } },
				allowDecimals: false, min: 0,
				labels: { style: { color: axisTitle } },
				gridLineColor: gridCol
			};
			cfg.plotOptions = { series: { borderWidth: 0 } };
			cfg.series = (spec.series || []).map(function (s, i) {
				return { name: s.name, data: (s.data || []).map(Number), color: RFU_COLORS[i % RFU_COLORS.length] };
			});
			/* Single-series column/bar: color points individually for visual clarity. */
			if (cfg.series.length === 1) {
				cfg.series[0].colorByPoint = true;
				cfg.legend.enabled = false;
			}
		}
		/* Nothing may still be growing when the page is printed. */
		if (loadAll) { cfg.plotOptions.series = Object.assign({}, cfg.plotOptions.series, { animation: false }); }
		else { settled = Date.now() + CHART_IN; }
		return new Highcharts.Chart(cfg);
	}

	function draw(spec) {
		if (window.Highcharts && document.getElementById(spec.id)) { charts.push(buildOne(spec)); }
	}
	new MutationObserver(function () {
		charts.forEach(function (c) { try { c.destroy(); } catch (e) {} });
		charts = [];
		specs.forEach(draw);
	}).observe(document.documentElement, { attributeFilter: ['data-theme'] });

	/* ── Loading: a card asks for its numbers once it is within a screen of view ── */
	var URL_BASE = <?=json_encode(UIR . 'Reports/release_utilization_card/')?>;
	var AT_ONCE  = 4;     // requests in flight
	var SETTLE   = 120;   // ms a card must stay near, so a jump down the page skips what it flies past
	var cards    = Array.prototype.slice.call(document.querySelectorAll('[data-rfu-card]'));
	var near     = new Set();
	var active   = 0;
	var loadAll  = null;  // set while printing: called after each card
	var CHART_IN = 1200;  // ms until a chart's opening animation is surely over
	var settled  = 0;     // when the last animated chart will be at full size

	function ask(key) {
		return fetch(URL_BASE + encodeURIComponent(key), { credentials: 'same-origin' }).then(function (r) {
			if (r.redirected) { throw new Error('You have been signed out. Sign in again, then reload this page.'); }
			return r.json().catch(function () { throw new Error(); });
		}).then(function (d) {
			if (d.status !== 0) { throw new Error(d.error || ''); }
			return d;
		});
	}

	/* Swap a card's body. A card above the view changing height must not move what is
	   being read; browsers with scroll anchoring see to that themselves. */
	function swap(card, fill) {
		var before = card.getBoundingClientRect();
		fill(card.querySelector('.rfu-card-body'));
		if (before.bottom < 0 && !(window.CSS && CSS.supports('overflow-anchor', 'auto'))) {
			window.scrollBy(0, card.getBoundingClientRect().height - before.height);
		}
	}

	function load(card) {
		card.dataset.rfuState = 'loading';
		active++;
		ask(card.dataset.rfuCard).then(function (d) {
			swap(card, function (body) {
				body.innerHTML = d.html;
				if (!loadAll) { body.classList.add('rfu-in'); }
				d.charts.forEach(function (spec) {
					specs.push(spec);
					try { draw(spec); } catch (e) { if (window.console) { console.error(e); } }
				});
			});
			card.dataset.rfuState = 'done';
		}).catch(function (e) {
			swap(card, function (body) {
				var box = document.createElement('div'), text = document.createElement('span'), again = document.createElement('button');
				box.className = 'rfu-failed';
				text.textContent = e.message && e.name === 'Error' ? e.message : 'These numbers did not load. Check your connection and try again.';
				again.type = 'button'; again.className = 'rfu-retry'; again.textContent = 'Try again';
				again.addEventListener('click', function () { again.disabled = true; again.textContent = 'Trying…'; load(card); });
				box.append(text, again);
				body.replaceChildren(box);
			});
			card.dataset.rfuState = 'failed';
		}).then(function () {
			card.removeAttribute('aria-busy');
			active--;
			if (loadAll) { loadAll(); }
			pump();
		});
	}

	/* Nearest to the top of the view first. */
	function pump() {
		var waiting = (loadAll ? cards : Array.from(near)).filter(function (c) { return !c.dataset.rfuState; });
		if (!loadAll) {
			waiting = waiting.map(function (c) { return [Math.abs(c.getBoundingClientRect().top), c]; })
				.sort(function (a, b) { return a[0] - b[0]; }).map(function (x) { return x[1]; });
		}
		while (active < AT_ONCE && waiting.length) { load(waiting.shift()); }
	}

	if ('IntersectionObserver' in window) {
		var timer = null, first = true;
		var watcher = new IntersectionObserver(function (entries) {
			entries.forEach(function (e) {
				if (e.isIntersecting) { near.add(e.target); } else { near.delete(e.target); }
			});
			clearTimeout(timer);
			timer = setTimeout(pump, first ? 0 : SETTLE);
			first = false;
		}, { rootMargin: '50% 0px 100% 0px' });
		cards.forEach(function (c) { watcher.observe(c); });
	} else {
		cards.forEach(function (c) { near.add(c); });
		pump();
	}

	ask('totals').then(function (d) { return d.totals; }, function () { return {}; }).then(function (totals) {
		document.querySelectorAll('[data-rfu-total]').forEach(function (el) {
			var n = totals[el.dataset.rfuTotal];
			el.textContent = typeof n === 'number' ? n.toLocaleString('en-US') : '—';
		});
	});

	/* The Print button loads whatever has not been scrolled to, then prints. */
	var printBtn = document.getElementById('rfu-print');
	printBtn.addEventListener('click', function () {
		var label = printBtn.querySelector('span');
		if (loadAll) { return; }
		printBtn.disabled = true;
		loadAll = function () {
			var left = cards.filter(function (c) { return !c.dataset.rfuState || c.dataset.rfuState === 'loading'; }).length;
			if (left) { label.textContent = 'Loading ' + (cards.length - left) + ' of ' + cards.length + '…'; return; }
			loadAll = null;
			printBtn.disabled = false;
			label.textContent = 'Print';
			/* Cards loaded for printing do not animate; one that arrived just before may still be. */
			setTimeout(function () { window.print(); }, Math.max(100, settled - Date.now()));
		};
		loadAll();
		pump();
	});

	/* Print: Highcharts renders SVG at the on-screen container width, which
	   clips on paper. Force a page-width render before printing, restore after. */
	window.addEventListener('beforeprint', function () {
		charts.forEach(function (c) { try { c.setSize(640, c.chartHeight, false); } catch (e) {} });
	});
	window.addEventListener('afterprint', function () {
		charts.forEach(function (c) { try { c.setSize(null, null, false); c.reflow(); } catch (e) {} });
	});
}());
</script>
<?php endif; ?>

<script>
/* Scrollspy for the jump nav (no dependency on chart presence). */
(function () {
	var links    = Array.prototype.slice.call(document.querySelectorAll('.rfu-nav-link[data-rfu-target]'));
	if (!links.length || !('IntersectionObserver' in window)) { return; }
	var sections = links.map(function (l) { return document.getElementById(l.getAttribute('data-rfu-target')); }).filter(Boolean);

	var io = new IntersectionObserver(function (entries) {
		entries.forEach(function (e) {
			if (!e.isIntersecting) { return; }
			links.forEach(function (l) {
				l.classList.toggle('is-active', l.getAttribute('data-rfu-target') === e.target.id);
			});
		});
	}, { rootMargin: '-20% 0px -70% 0px', threshold: 0 });

	sections.forEach(function (s) { io.observe(s); });
}());
</script>
