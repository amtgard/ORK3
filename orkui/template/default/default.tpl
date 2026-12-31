<?php
	// Pre-process kingdoms and principalities
	$hmKingdoms = [];
	$hmPrinz    = [];
	$hmTotalParks = 0;
	$hmTotalAttendance = 0;
	$hmWkStart  = date('Y-m-d', strtotime('-6 month'));
	$hmWkEnd    = date('Y-m-d');
	$hmWkCount  = max(1, (int)ceil((strtotime($hmWkEnd) - strtotime($hmWkStart)) / (7 * 86400)));
	if (is_array($ActiveKingdomSummary['ActiveKingdomsSummaryList'])) {
		foreach ($ActiveKingdomSummary['ActiveKingdomsSummaryList'] as $r) {
			$r['_weekly']   = $r['Attendance'] > 0 ? round($r['Attendance'] / $hmWkCount, 1) : 0;
			$r['_monthly']  = $r['MonthlyAvg'] > 0 ? $r['MonthlyAvg'] : 0;
			$r['_heraldry'] = HTTP_KINGDOM_HERALDRY . Common::resolve_image_ext(DIR_KINGDOM_HERALDRY, sprintf('%04d', (int)$r['KingdomId']));
			if ((int)$r['ParentKingdomId'] === 0) {
				$hmKingdoms[]       = $r;
				$hmTotalParks      += (int)$r['ParkCount'];
				$hmTotalAttendance += (int)$r['Attendance'];
			} else {
				$hmPrinz[] = $r;
			}
		}
	}
	// Pin the logged-in user's home kingdom / principality to the first slot
	$hmUserKingdomId       = isset($UserKingdomId)       ? (int)$UserKingdomId       : 0;
	$hmUserParentKingdomId = isset($UserParentKingdomId) ? (int)$UserParentKingdomId : 0;

	// Build a sort key by stripping common leading words before alphabetizing
	$hmSortKey = function($name) {
		$words    = preg_split('/\s+/', trim($name));
		$skip     = ['the', 'kingdom', 'empire', 'of'];
		$filtered = array_filter($words, function($w) use ($skip) {
			return !in_array(strtolower($w), $skip);
		});
		return strtolower(implode(' ', array_values($filtered)));
	};
	// Sort kingdoms alphabetically, ignoring "The", "Kingdom", "Empire", "Of"
	usort($hmKingdoms, function($a, $b) use ($hmSortKey) {
		return strcmp($hmSortKey($a['KingdomName']), $hmSortKey($b['KingdomName']));
	});
	usort($hmPrinz, function($a, $b) use ($hmSortKey) {
		return strcmp($hmSortKey($a['KingdomName']), $hmSortKey($b['KingdomName']));
	});
	// Move user's home kingdom to front after sorting (only if not in a principality)
	if ($hmUserParentKingdomId === 0 && $hmUserKingdomId > 0) {
		$pinIdx = array_search($hmUserKingdomId, array_map('intval', array_column($hmKingdoms, 'KingdomId')));
		if ($pinIdx !== false) {
			$pinned = array_splice($hmKingdoms, $pinIdx, 1);
			$pinned[0]['_pinned'] = true;
			array_unshift($hmKingdoms, $pinned[0]);
		}
	}
	// Pin the user's principality in $hmPrinz
	if ($hmUserParentKingdomId > 0 && $hmUserKingdomId > 0) {
		$prinzIdx = array_search($hmUserKingdomId, array_map('intval', array_column($hmPrinz, 'KingdomId')));
		if ($prinzIdx !== false) {
			$pinnedPrinz = array_splice($hmPrinz, $prinzIdx, 1);
			$pinnedPrinz[0]['_pinned'] = true;
			array_unshift($hmPrinz, $pinnedPrinz[0]);
		}
	}

	$hmWeeklyAvg = $hmTotalAttendance > 0 ? round($hmTotalAttendance / $hmWkCount) : 0;
	$hmEventList = is_array($EventSummary) ? $EventSummary : [];
?>

<style type="text/css">
/* ========================================
   Home / Landing Page
   All classes prefixed with hm- to avoid collisions
   ======================================== */

/* ---- Downtime info box ---- */
.hm-infobox {
	display: flex;
	align-items: flex-start;
	gap: 10px;
	background: var(--ork-alert-info-bg);
	border: 1px solid var(--ork-line-info);
	border-radius: var(--ork-radius-lg);
	padding: 11px 16px;
	margin: 0 0 14px;
	color: var(--ork-text-info);
	font-size: var(--ork-font-size-md);
	line-height: 1.5;
}
.hm-infobox-icon {
	flex-shrink: 0;
	font-size: var(--ork-font-size-2xl);
	margin-top: 1px;
}

/* ---- Stats bar ---- */
.hm-stats-bar {
	display: flex;
	gap: 0;
	background: var(--ork-card-bg);
	border: 1px solid var(--ork-border);
	border-radius: var(--ork-radius-lg);
	margin-bottom: 14px;
	overflow: hidden;
}
/* Logo cell — also serves as the page <h1>, so it resets the global heading
   pill box (background/border/padding/radius) the same way other hero
   headings on this page do. */
.hm-logo-cell {
	flex: 0 0 auto;
	display: flex;
	align-items: center;
	justify-content: center;
	margin: 0;
	padding: 8px 18px;
	background: transparent;
	border: none;
	border-right: 1px solid var(--ork-divider);
	border-radius: 0;
	font-size: 0;
	line-height: 0;
}
.hm-logo-cell img {
	display: block;
	height: 110px;
	width: auto;
	/* Full width needs ~252px of viewport. Below that the clamp kicks in and
	   object-fit scales the artwork down rather than squashing it. */
	max-width: 100%;
	object-fit: contain;
}
/* Scoped to .hm-logo-cell so it outranks `.hm-logo-cell img` above. */
.hm-logo-cell .hm-logo-dark { display: none; }
/* Wrapper around the four widgets. Keeps the responsive nth-child rules
   further down scoped to the stat items only — without it the logo cell
   would shift every index by one and break the 2-column border grid. */
.hm-stats-cells {
	flex: 1;
	min-width: 0;
	display: flex;
}
.hm-stat-item {
	flex: 1;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	padding: 11px 12px;
	gap: 3px;
	border-right: 1px solid var(--ork-divider);
}
.hm-stat-item:last-child { border-right: none; }
.hm-stat-item-link { text-decoration: none; color: inherit; transition: background 0.15s; }
.hm-stat-item-link:hover { background: var(--ork-bg-tertiary, #edf2f7); }
.hm-stat-value {
	font-size: var(--ork-font-size-4xl);
	font-weight: 700;
	color: var(--ork-text);
	line-height: 1;
}
.hm-stat-label {
	font-size: var(--ork-font-size-xs);
	color: var(--ork-text-muted);
	text-transform: uppercase;
	letter-spacing: 0.06em;
}

/* ---- Section header ---- */
.hm-section { margin-bottom: 20px; }
.hm-section-header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	margin-bottom: 10px;
	padding-bottom: 7px;
	border-bottom: 2px solid var(--ork-border);
}
.hm-section-title {
	font-size: var(--ork-font-size-xl);
	font-weight: 700;
	color: var(--ork-text);
}
.hm-section-title i { margin-right: 7px; color: var(--ork-text-secondary); }
.hm-section-hint { font-size: var(--ork-font-size-sm); color: var(--ork-text-on-ground); font-style: italic; }
.hm-view-all {
	font-size: var(--ork-font-size-base);
	color: var(--ork-link);
	text-decoration: none;
}
.hm-view-all:hover { text-decoration: underline; }

/* ---- Kingdom cards grid ---- */
.hm-kingdoms-grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
	gap: 14px;
}
.hm-kingdom-card {
	background: var(--ork-card-bg);
	border: 1px solid var(--ork-border);
	border-radius: var(--ork-radius-xl);
	overflow: hidden;
	text-decoration: none;
	color: inherit;
	display: flex;
	flex-direction: column;
	transition: box-shadow 0.15s, transform 0.12s, border-color 0.15s;
	cursor: pointer;
}
.hm-kingdom-card:hover {
	box-shadow: var(--ork-shadow-dropdown);
	transform: translateY(-3px);
	border-color: var(--ork-border-dark);
}
.hm-card-heraldry-wrap {
	background: var(--ork-bg-secondary);
	height: 140px;
	flex-shrink: 0;
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 14px 14px 0;
	overflow: hidden;
	position: relative;
}
/* Fade the bottom of the heraldry into white */
.hm-card-heraldry-wrap::after {
	content: '';
	position: absolute;
	bottom: 0;
	left: 0;
	right: 0;
	height: 72px;
	background: linear-gradient(to bottom, rgba(var(--ork-card-bg-rgb,255,255,255),0) 0%, rgba(var(--ork-card-bg-rgb,255,255,255),0.6) 40%, var(--ork-card-bg) 100%);
	pointer-events: none;
}
.hm-card-heraldry {
	max-width: 100%;
	max-height: 100%;
	object-fit: contain;
	transition: transform 0.2s;
}
.hm-kingdom-card:hover .hm-card-heraldry { transform: scale(1.06); }
.hm-card-body {
	padding: 8px 14px 14px;
	margin-top: -18px;
	position: relative;
	z-index: 1;
	background: var(--ork-card-bg);
	flex: 1;
}
.hm-card-name {
	font-size: var(--ork-font-size-md);
	font-weight: 700;
	color: var(--ork-text);
	margin-bottom: 8px;
	line-height: 1.3;
}
.hm-card-stats {
	display: flex;
	gap: 10px;
	flex-wrap: wrap;
}
.hm-card-stat {
	font-size: var(--ork-font-size-sm);
	color: var(--ork-text-muted);
	display: flex;
	align-items: center;
	gap: 4px;
}
.hm-card-stat i { font-size: var(--ork-font-size-2xs); }
.hm-card-stat-full { width: 100%; }
.hm-stat-sep { margin: 0 2px; opacity: 0.5; }

/* ---- Principalities grid (smaller cards) ---- */
.hm-prinz-grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
	gap: 12px;
}
.hm-prinz-card {
	background: var(--ork-card-bg);
	border: 1px solid var(--ork-border);
	border-radius: var(--ork-radius-lg);
	text-decoration: none;
	color: inherit;
	display: flex;
	flex-direction: column;
	align-items: center;
	padding: 14px 10px 12px;
	gap: 8px;
	text-align: center;
	transition: box-shadow 0.15s, border-color 0.15s;
}
.hm-prinz-card:hover {
	box-shadow: var(--ork-shadow-card-hover);
	border-color: var(--ork-border-dark);
}
.hm-prinz-heraldry {
	width: 70px;
	height: 70px;
	object-fit: contain;
}
.hm-prinz-name {
	font-size: var(--ork-font-size-sm);
	font-weight: 600;
	color: var(--ork-text);
	line-height: 1.3;
}
.hm-prinz-stat {
	font-size: var(--ork-font-size-xs);
	color: var(--ork-text-muted);
}

/* ---- Bottom: Principalities then Reports and Utilities ---- */
.hm-bottom-row {
	display: flex;
	flex-direction: column;
	gap: 20px;
}
.hm-bottom-main { min-width: 0; }
.hm-bottom-side { min-width: 0; }

/* ---- Events list ---- */
.hm-events-list {
	display: flex;
	flex-direction: column;
	gap: 2px;
}
.hm-event-row {
	display: flex;
	align-items: center;
	gap: 12px;
	padding: 9px 10px;
	border-radius: var(--ork-radius-md);
	text-decoration: none;
	color: inherit;
	transition: background 0.1s;
}
.hm-event-row:hover { background: var(--ork-bg-secondary); }
.hm-event-heraldry {
	width: 36px;
	height: 36px;
	flex-shrink: 0;
	border-radius: 4px;
	overflow: hidden;
	background: transparent;
	display: flex;
	align-items: center;
	justify-content: center;
}
.hm-event-heraldry img {
	width: 100%;
	height: 100%;
	object-fit: contain;
}
.hm-event-info { flex: 1; min-width: 0; }
.hm-event-name {
	font-size: var(--ork-font-size-base);
	font-weight: 600;
	color: var(--ork-text);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}
.hm-event-meta {
	font-size: var(--ork-font-size-xs);
	color: var(--ork-text-muted);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}
.hm-event-right {
	display: flex;
	flex-direction: column;
	align-items: flex-end;
	gap: 4px;
	flex-shrink: 0;
}
.hm-event-date {
	font-size: var(--ork-font-size-sm);
	font-weight: 600;
	color: var(--ork-text-secondary);
	background: var(--ork-bg-tertiary);
	border-radius: var(--ork-radius-sm);
	padding: 3px 8px;
	white-space: nowrap;
}
.hm-event-rsvp {
	font-size: var(--ork-font-size-xs);
	color: var(--ork-link);
	font-weight: 600;
	white-space: nowrap;
}

/* ---- Find sidebar ---- */
.hm-find-list {
	display: grid;
	grid-template-columns: repeat(3, 1fr);
	gap: 6px;
}
@media (max-width: 500px) {
	.hm-find-list { grid-template-columns: 1fr; }
}
.hm-find-item {
	display: flex;
	align-items: center;
	gap: 10px;
	padding: 10px 14px;
	background: var(--ork-card-bg);
	border: 1px solid var(--ork-border);
	border-radius: var(--ork-radius-lg);
	font-size: var(--ork-font-size-base);
	font-weight: 500;
	color: var(--ork-text);
	text-decoration: none;
	transition: background 0.1s, border-color 0.1s, color 0.1s;
}
.hm-find-item:hover {
	background: var(--ork-bg-tertiary);
	border-color: var(--ork-border-dark);
	color: var(--ork-link);
}
.hm-find-item i {
	font-size: var(--ork-font-size-md);
	width: 18px;
	text-align: center;
	color: var(--ork-text-secondary);
}
.hm-find-item:hover i { color: var(--ork-link); }

/* ---- Pinned home kingdom/principality indicator ---- */
.hm-kingdom-card.hm-pinned,
.hm-prinz-card.hm-pinned {
	border-color: var(--ork-border-dark);
	box-shadow: 0 0 0 2px var(--ork-border-dark);
}
.hm-pin-badge {
	position: absolute;
	top: 7px;
	right: 8px;
	background: var(--ork-card-bg);
	border: 1px solid var(--ork-border);
	border-radius: var(--ork-radius-xl);
	font-size: var(--ork-font-size-2xs);
	color: var(--ork-link);
	padding: 2px 7px;
	font-weight: 600;
	letter-spacing: 0.04em;
	z-index: 2;
	pointer-events: none;
}

/* ---- Empty state ---- */
.hm-empty {
	font-size: var(--ork-font-size-base);
	color: var(--ork-text-muted);
	font-style: italic;
	padding: 20px 0;
	text-align: center;
}

/* ---- Responsive ---- */
@media (max-width: 900px) {
	.hm-bottom-main, .hm-bottom-side { width: 100%; }
	.hm-kingdoms-grid { grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); }
}
@media (max-width: 700px) {
	.hm-map-label { display: none; }
}
@media (max-width: 600px) {
	.hm-kingdoms-grid { grid-template-columns: repeat(2, 1fr); }
	.hm-stats-bar { flex-direction: column; }
	/* Logo keeps its full 110px height here — the stacked layout has the room. */
	.hm-logo-cell { padding: 10px 16px; border-right: none; border-bottom: 1px solid var(--ork-divider); }
	.hm-stats-cells { display: grid; grid-template-columns: 1fr 1fr; }
	.hm-stat-item { flex: unset; border-right: none; border-bottom: 1px solid var(--ork-divider); }
	.hm-stat-item:nth-child(odd) { border-right: 1px solid var(--ork-divider); }
	.hm-stat-item:last-child { border-bottom: none; }
	.hm-stat-item:nth-last-child(2):nth-child(odd) { border-bottom: none; }
	/* Last item spanning both columns when count is odd */
	.hm-stat-item:last-child:nth-child(odd) { grid-column: span 2; border-right: none; }
	.hm-stat-value { font-size: var(--ork-font-size-3xl); }
}

/* ========================================
   DARK MODE — Home page (hm-*)
   ======================================== */
html[data-theme="dark"] .hm-logo-cell .hm-logo-light {
  display: none;
}
html[data-theme="dark"] .hm-logo-cell .hm-logo-dark {
  display: block;
}
html[data-theme="dark"] .hm-stat-value {
  color: var(--ork-text-on-accent);
  text-shadow: 0 1px 3px rgba(0,0,0,0.3);
}
html[data-theme="dark"] .hm-stat-label {
  color: var(--ork-on-dark-muted);
}
html[data-theme="dark"] .hm-card-name {
  color: var(--ork-text-on-accent);
  text-shadow: 0 1px 3px rgba(0,0,0,0.3);
}
html[data-theme="dark"] .hm-card-stat {
  color: var(--ork-on-dark-muted);
}
html[data-theme="dark"] .hm-prinz-name {
  color: var(--ork-text-on-accent);
  text-shadow: 0 1px 2px rgba(0,0,0,0.3);
}
html[data-theme="dark"] .hm-prinz-stat {
  color: var(--ork-on-dark-muted);
}
html[data-theme="dark"] .hm-section-title {
  color: var(--ork-text-on-accent);
  text-shadow: 0 1px 2px rgba(0,0,0,0.2);
}
html[data-theme="dark"] .hm-section-title i {
  color: var(--ork-on-dark-soft);
}
html[data-theme="dark"] .hm-card-heraldry-wrap::after {
  background: linear-gradient(to bottom, transparent 0%, var(--ork-scrim) 40%, var(--ork-card-bg) 100%);
}
html[data-theme="dark"] .hm-kingdom-card:hover {
  border-color: var(--ork-border-dark);
}
html[data-theme="dark"] .hm-kingdom-card.hm-pinned,
html[data-theme="dark"] .hm-prinz-card.hm-pinned {
  border-color: var(--ork-link);
  box-shadow: 0 0 0 2px var(--ork-link);
}
</style>

<!-- =============================================
     Downtime Info Box
     ============================================= -->


<!-- =============================================
     Masthead + Stats Bar
     The logo cell is the page <h1>; its alt text carries the page name.
     ============================================= -->
<div class="hm-stats-bar">
	<h1 class="hm-logo-cell">
		<img class="hm-logo-light" src="/assets/images/logo-ork-wide.svg" alt="Amtgard Online Record Keeper">
		<img class="hm-logo-dark" src="/assets/images/logo-ork-wide-ondark.svg" alt="Amtgard Online Record Keeper">
	</h1>
	<div class="hm-stats-cells">
		<div class="hm-stat-item">
			<span class="hm-stat-value"><?= count($hmKingdoms) + count($hmPrinz) ?></span>
			<span class="hm-stat-label">Kingdoms &amp; Principalities</span>
		</div>
		<div class="hm-stat-item">
			<span class="hm-stat-value"><?= $hmTotalParks ?></span>
			<span class="hm-stat-label">Parks</span>
		</div>
		<div class="hm-stat-item">
			<span class="hm-stat-value">~<?= number_format($hmWeeklyAvg) ?></span>
			<span class="hm-stat-label">Players / Week</span>
		</div>
		<?php if (is_array($week_recap ?? null)): ?>
		<a class="hm-stat-item hm-stat-item-link" href="<?= UIR ?>Recap" title="Amtgard Week in Review — Week of <?= htmlspecialchars($week_recap['WeekStart']) ?>">
			<span class="hm-stat-value">Weekly Recap <i class="fas fa-arrow-right" style="font-size:0.7em;opacity:0.7"></i></span>
			<span class="hm-stat-label">Week of <?= htmlspecialchars(date('M j', strtotime($week_recap['WeekStart']))) ?></span>
		</a>
		<?php endif; ?>
	</div>
</div>

<!-- =============================================
     Kingdoms
     ============================================= -->
<div class="hm-section">
	<div class="hm-section-header">
		<span class="hm-section-title"><i class="fas fa-crown"></i> Kingdoms</span>
		<div style="display:flex;gap:8px;align-items:center;">
			<a class="hm-find-item" href="https://play.amtgard.com" target="_blank" rel="noopener"><i class="fas fa-map-marker-alt"></i> Find a Chapter</a>
			<a class="hm-find-item hm-map-btn" href="<?= UIR ?>Atlas"><i class="fas fa-map-marked-alt"></i><span class="hm-map-label"> Kingdom Map</span></a>
		</div>
	</div>
	<div class="hm-kingdoms-grid">
		<?php foreach ($hmKingdoms as $k): ?>
		<a class="hm-kingdom-card<?= !empty($k['_pinned']) ? ' hm-pinned' : '' ?>" href="<?= UIR ?>Kingdom/profile/<?= (int)$k['KingdomId'] ?>">
			<div class="hm-card-heraldry-wrap">
				<?php if (!empty($k['_pinned'])): ?><span class="hm-pin-badge">Your Kingdom</span><?php endif; ?>
				<img class="hm-card-heraldry"
				     src="<?= htmlspecialchars($k['_heraldry']) ?>"
				     onerror="this.closest('.hm-card-heraldry-wrap').style.background='var(--ork-bg-tertiary,#edf2f7)'"
				     alt="<?= htmlspecialchars(stripslashes($k['KingdomName'])) ?> heraldry">
			</div>
			<div class="hm-card-body">
				<div class="hm-card-name"><?= htmlspecialchars(stripslashes($k['KingdomName'])) ?></div>
				<div class="hm-card-stats">
					<span class="hm-card-stat hm-card-stat-full">
						<i class="fas fa-map-marker-alt"></i>
						<?= (int)$k['ParkCount'] ?> park<?= (int)$k['ParkCount'] != 1 ? 's' : '' ?>
					</span>
					<span class="hm-card-stat hm-card-stat-full">
						<i class="fas fa-users"></i>
						<?= number_format($k['_weekly'], 1) ?>/wk
						<span class="hm-stat-sep">&middot;</span>
						<i class="fas fa-calendar-alt"></i>
						<?= number_format($k['_monthly'], 1) ?>/mo
					</span>
				</div>
			</div>
		</a>
		<?php endforeach; ?>
	</div>
</div>

<!-- =============================================
     Bottom: Principalities, then Reports and Utilities
     ============================================= -->
<div class="hm-bottom-row">

	<!-- Principalities -->
	<?php if (count($hmPrinz) > 0): ?>
	<div class="hm-bottom-main">
		<div class="hm-section-header">
			<span class="hm-section-title"><i class="fas fa-shield-alt"></i> Principalities</span>
		</div>
		<div class="hm-prinz-grid">
			<?php foreach ($hmPrinz as $p): ?>
			<a class="hm-prinz-card<?= !empty($p['_pinned']) ? ' hm-pinned' : '' ?>" href="<?= UIR ?>Kingdom/profile/<?= (int)$p['KingdomId'] ?>">
				<div class="hm-card-heraldry-wrap" style="position:relative">
					<?php if (!empty($p['_pinned'])): ?><span class="hm-pin-badge">Your Principality</span><?php endif; ?>
					<img class="hm-prinz-heraldry"
					     src="<?= htmlspecialchars($p['_heraldry']) ?>"
					     onerror="this.style.display='none'"
					     alt="<?= htmlspecialchars(stripslashes($p['KingdomName'])) ?>">
				</div>
				<div class="hm-prinz-name"><?= htmlspecialchars(stripslashes($p['KingdomName'])) ?></div>
				<div class="hm-prinz-stat"><?= (int)$p['ParkCount'] ?> parks &middot; <?= number_format($p['_weekly'], 1) ?>/wk &middot; <?= number_format($p['_monthly'], 1) ?>/mo</div>
			</a>
			<?php endforeach; ?>
		</div>
	</div>
	<?php endif; ?>

	<!-- Reports and Utilities -->
	<div class="hm-bottom-side">
		<div class="hm-section-header">
			<span class="hm-section-title"><i class="fas fa-search"></i> Reports and Utilities</span>
			<?php if (empty($LoggedIn)): ?>
			<span class="hm-section-hint">More available when logged in</span>
			<?php endif; ?>
		</div>
		<div class="hm-find-list">
			<a class="hm-find-item" href="<?= UIR ?>Search/index">
				<i class="fas fa-user"></i> Search Players
			</a>
<?php if (!empty($LoggedIn)): ?>
			<a class="hm-find-item" href="<?= UIR ?>Live">
				<i class="fas fa-broadcast-tower"></i> Live Attendance
			</a>
<?php endif; ?>
<?php if (!empty($LoggedIn)): ?>
			<a class="hm-find-item" href="<?= UIR ?>Weather">
				<i class="fas fa-cloud-sun"></i> Weather Forecast
			</a>
<?php endif; ?>
<?php if (!empty($LoggedIn)): ?>
			<a class="hm-find-item" href="<?= UIR ?>Unit/unitlist">
				<i class="fas fa-users"></i> Companies &amp; Households
			</a>
			<?php endif; ?>
<?php if (!empty($LoggedIn)): ?>
			<a class="hm-find-item" href="<?= UIR ?>Scrollery">
				<i class="fas fa-scroll"></i> Scrollery: Digital Scroll Builder
			</a>
<?php endif; ?>
			<a class="hm-find-item" href="<?= UIR ?>Search/event">
				<i class="fas fa-flag"></i> Find Events
			</a>
			<a class="hm-find-item" href="<?= UIR ?>Reports/suspended">
				<i class="fas fa-ban"></i> Suspended Players
			</a>
<?php if (!empty($LoggedIn)): ?>
			<a class="hm-find-item" href="<?= UIR ?>Reports/kingdom_officer_directory">
				<i class="fas fa-crown"></i> Kingdom Officer Directory
			</a>
<?php endif; ?>
<?php if (!empty($LoggedIn)): ?>
			<a class="hm-find-item" href="<?= UIR ?>Reports/knights_and_masters">
				<i class="fas fa-award"></i> Knights &amp; Masters
			</a>
<?php endif; ?>
<?php if (!empty($LoggedIn)): ?>
			<a class="hm-find-item" href="<?= UIR ?>Reports/player_awards&Ladder=8">
				<i class="fas fa-medal"></i> All Awards 8 and Up
			</a>
<?php endif; ?>
<?php if (!empty($LoggedIn)): ?>
			<a class="hm-find-item" href="<?= UIR ?>Reports/class_masters">
				<i class="fas fa-graduation-cap"></i> Class Masters/Paragons
			</a>
<?php endif; ?>
<?php if (!empty($LoggedIn)): ?>
			<a class="hm-find-item" href="<?= UIR ?>Admin/new_player_attendance">
				<i class="fas fa-user-plus"></i> New Player Attendance
			</a>
<?php endif; ?>
<?php if (!empty($LoggedIn)): ?>
			<a class="hm-find-item" href="<?= UIR ?>Admin/topparks">
				<i class="fas fa-trophy"></i> Top Parks by Attendance
			</a>
<?php endif; ?>
<?php if (!empty($LoggedIn)): ?>
			<a class="hm-find-item" href="<?= UIR ?>Legend">
				<i class="fas fa-feather-alt"></i> Hall of Legends
			</a>
<?php endif; ?>
		</div>
	</div>

</div><!-- /hm-bottom-row -->
