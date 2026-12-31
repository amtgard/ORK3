<?php
	// ---- Normalize data into clean local variables ----
	$parkInfo    = $park_info['ParkInfo']     ?? [];
	$heraldryUrl = $park_info['Heraldry']['Url'] ?? '';
	$hasHeraldry = !empty($parkInfo['HasHeraldry']);
	$hasBanner       = !empty($parkInfo['HasBanner']);
	$bannerShowLogo  = !isset($parkInfo['BannerShowLogo']) || (int)$parkInfo['BannerShowLogo'] !== 0;
	$bannerVignette  = !isset($parkInfo['BannerVignette']) || (int)$parkInfo['BannerVignette'] !== 0;
	$bannerOffsetX   = isset($parkInfo['BannerOffsetX']) ? max(0, min(100, (int)$parkInfo['BannerOffsetX'])) : 50;
	$bannerOffsetY   = isset($parkInfo['BannerOffsetY']) ? max(0, min(100, (int)$parkInfo['BannerOffsetY'])) : 50;
	$bannerUrl       = '';
	if ($hasBanner) {
		$bannerFile = Common::resolve_image_ext(DIR_PARK_BANNER, sprintf('%05d', (int)($parkInfo['ParkId'] ?? 0)));
		$bannerFs   = DIR_PARK_BANNER . $bannerFile;
		if (file_exists($bannerFs)) {
			$bannerUrl = HTTP_PARK_BANNER . $bannerFile . '?v=' . filemtime($bannerFs);
		}
	}
	$parkTitle   = trim($parkInfo['ParkTitle']   ?? '');
	$description = trim(str_replace(['<br />', '<br/>', '<br>'], '', $parkInfo['Description'] ?? ''));
	$directions  = trim(str_replace(['<br />', '<br/>', '<br>'], '', $parkInfo['Directions']  ?? ''));
	$websiteUrl  = trim($parkInfo['Url']          ?? '');
	$parkIsInactive = (trim($parkInfo['Active'] ?? 'Active') !== 'Active');
	// Cycle 2 fix: do not expose banner-edit UI on retired parks (backend
	// already rejects update/config for inactive parks; this prevents the
	// dead-end UX of opening the modal only to receive a server rejection).
	$pkCanManageBanner = !empty($CanManagePark) && !$parkIsInactive;
	// Avg / Week + Avg / Month attendance-type filter (In-Person / Online / All): park officers,
	// officers of its kingdom, and ORK admins (park EDIT cascades). Informational only, default
	// All; never the kingdom's Count Online Attendance setting.
	$pkAvgFilter = !empty($CanManagePark);

	$officerList    = $park_officers['Officers']          ?? [];
	$parkDayList    = $park_days['ParkDays']              ?? [];
	$eventList      = (array)($event_summary              ?? []);
	// [TOURNAMENTS HIDDEN] $tournamentList = [];

	// Extract Monarch & Regent for hero display
	$monarch = null; $regent = null;
	foreach ($officerList as $o) {
		if ($o['OfficerRole'] === 'Monarch') $monarch = $o;
		if ($o['OfficerRole'] === 'Regent')  $regent  = $o;
	}

	// Parse park main location for map links
	$parkLat = null; $parkLng = null;
	if (!empty($parkInfo['Location'])) {
		$loc = @json_decode(stripslashes((string)$parkInfo['Location']));
		if ($loc) {
			$latlng = isset($loc->location) ? $loc->location
				: (isset($loc->bounds->northeast) ? $loc->bounds->northeast : null);
			if ($latlng && is_numeric($latlng->lat ?? null)) {
				$parkLat = (float)$latlng->lat;
				$parkLng = (float)$latlng->lng;
			}
		}
	}
	$parkMapUrl = (!is_null($parkLat))
		? 'https://maps.google.com/maps?q=@' . $parkLat . ',' . $parkLng
		: null;

	// Group all players by year of last sign-in (newest year first; 'never' last).
	// Also separately track players whose last signin is within the past 6 months
	// (for the "active member" stat) and 12 months (for the Heraldry hall of arms).
	$allPlayers      = $park_players ?? [];
	$nowTs           = time();
	$nowYear         = (int)date('Y');
	$sixMoCutoff     = strtotime('-6 months');
	$twelveMoCutoff  = strtotime('-12 months');
	$playersByYear   = [];   // key: 'YYYY' or 'never', value: array of players
	$playerList      = [];   // active in past 6 months
	$hoaPlayers12    = [];   // heraldry holders active in past 12 months
	$totalHeraldry   = 0;
	foreach ($allPlayers as $p) {
		$ts  = strtotime($p['LastSignin']);
		$key = ($ts && $ts > 0 && date('Y', $ts) !== '1970') ? date('Y', $ts) : 'never';
		$playersByYear[$key][] = $p;
		if (!empty($p['HasHeraldry'])) {
			$totalHeraldry++;
			if ($ts >= $twelveMoCutoff) $hoaPlayers12[] = $p;
		}
		if ($ts >= $sixMoCutoff) $playerList[] = $p;
	}
	// Sort: real years descending (newest first); 'never' bucket goes last.
	uksort($playersByYear, function ($a, $b) {
		if ($a === 'never') return 1;
		if ($b === 'never') return -1;
		return strcmp($b, $a);
	});

	$firstTab = 'about';

	// Render Markdown for display (no images)
	require_once(DIR_LIB . 'Parsedown.php');
	if (!function_exists('pk_markdown')) {
		function pk_markdown(string $text): string {
			$html = (new Parsedown())->setSafeMode(true)->setBreaksEnabled(true)->text($text);
			return preg_replace('/<img[^>]*>/i', '', $html);
		}
	}


	// Pre-compute FullCalendar event data
	$pkCalEvents = [];
	foreach ($eventList as $ev) {
		if (!$ev['NextDate'] || $ev['NextDate'] === '0000-00-00') continue;
		if (!empty($ev['_IsCalendarItem'])) {
			$allDay = !empty($ev['AllDay']);
			$_ciColor = $ev['Color'] ?? '#64748b';
			// Prefix kingdom-level items with the kingdom abbreviation so they're
			// distinguishable from this park's own items (mirrors the kingdom calendar,
			// which prefixes park items with the park abbreviation).
			$_ciTitle = (!empty($ev['_IsKingdomLevel']) && !empty($ev['KingdomAbbr']))
				? $ev['KingdomAbbr'] . ': ' . $ev['Name']
				: $ev['Name'];
			$calEv = [
				'title'         => $_ciTitle,
				'start'         => $allDay ? substr($ev['NextDate'], 0, 10) : $ev['NextDate'],
				'color'         => $_ciColor,
				'textColor'     => CalendarItem::TextColorFor($_ciColor),
				'type'          => 'calendar-item',
				'allDay'        => $allDay,
				'extendedProps' => [
					'calendarItemId' => $ev['CalendarItemId'],
					'description'    => $ev['Description'] ?? '',
					'rawStart'       => $ev['NextDate'],
					'rawEnd'         => $ev['NextEndDate'] ?? $ev['NextDate'],
				],
			];
			$startDate = substr($ev['NextDate'], 0, 10);
			$endDate   = substr($ev['NextEndDate'] ?? $ev['NextDate'], 0, 10);
			if ($endDate > $startDate) {
				$endDt = new DateTime($endDate);
				if ($allDay) $endDt->modify('+1 day');
				$calEv['end'] = $allDay ? $endDt->format('Y-m-d') : ($ev['NextEndDate'] ?? '');
			} elseif (!$allDay) {
				$calEv['end'] = $ev['NextEndDate'] ?? '';
			}
		} elseif (!empty($ev['is_park_day'])) {
			$calEv = [
				'title' => $ev['Name'],
				'start' => $ev['NextDate'] . 'T' . $ev['park_day_time'],
				'color' => '#38a169', // Green for park days
				'description' => $ev['park_day_description'],
			];
		} else {
			$calEv = [
				'title' => Event::StatusPrefix($ev['OccurrenceStatus'] ?? 'scheduled') . $ev['Name'],
				'start' => $ev['NextDate'],
				'url'   => $ev['NextDetailId'] ? UIR . 'Event/detail/' . $ev['EventId'] . '/' . $ev['NextDetailId'] : '',
				'color' => '#2b6cb0', // Blue for regular events
				'extendedProps' => [
					'eventId'  => (int)$ev['EventId'],
					'detailId' => (int)$ev['NextDetailId'],
					'isDraft'  => (($ev['Status'] ?? 'published') === 'draft'),
					'isCancelled' => (($ev['OccurrenceStatus'] ?? 'scheduled') === 'cancelled'),
				],
			];
			$endRaw = $ev['NextEndDate'] ?? '';
			if ($endRaw && substr($endRaw, 0, 10) > substr($ev['NextDate'], 0, 10)) {
				$endDt = new DateTime(substr($endRaw, 0, 10));
				$endDt->modify('+1 day');
				$calEv['end'] = $endDt->format('Y-m-d');
			}
		}
		$pkCalEvents[] = $calEv;
	}

	// Pre-compute recurring park day occurrences for calendar (next 90 days)
	$pkCalParkDays  = [];
	$_pd_today      = new DateTime(); $_pd_today->setTime(0, 0, 0);
	$_pd_end        = (clone $_pd_today)->modify('+90 days');
	$_pd_dayNames   = ['sunday','monday','tuesday','wednesday','thursday','friday','saturday'];
	$_pd_colors     = ['park-day'=>'#38a169','fighter-practice'=>'#e53e3e','arts-day'=>'#805ad5','other'=>'#ed8936'];
	$_pd_labels     = ['park-day'=>'Park Day','fighter-practice'=>'Fighter Practice','arts-day'=>'A&S Day','other'=>'Other'];
	foreach ($parkDayList as $_pd) {
		$_pdColor   = $_pd_colors[$_pd['Purpose']] ?? '#38a169';
		$_pdLabel   = $_pd_labels[$_pd['Purpose']] ?? 'Park Day';
		$_pdTimeStr = date('H:i:s', strtotime($_pd['Time']));
		$_pdOccs    = [];
		switch ($_pd['Recurrence']) {
			case 'weekly':
				$_pdWdn = array_search(strtolower($_pd['WeekDay']), $_pd_dayNames);
				if ($_pdWdn === false) break;
				$_pdD = clone $_pd_today;
				while ((int)$_pdD->format('w') !== $_pdWdn) { $_pdD->modify('+1 day'); }
				while ($_pdD <= $_pd_end) { $_pdOccs[] = $_pdD->format('Y-m-d'); $_pdD->modify('+7 days'); }
				break;
			case 'week-of-month':
				$_pdWdn = array_search(strtolower($_pd['WeekDay']), $_pd_dayNames);
				if ($_pdWdn === false) break;
				$_pdWom = (int)$_pd['WeekOfMonth'];
				$_pdD   = clone $_pd_today; $_pdD->modify('first day of this month'); $_pdD->setTime(0,0,0);
				for ($_pdM = 0; $_pdM < 4; $_pdM++) {
					$_pdFd   = (int)$_pdD->format('w');
					$_pdDiff = ($_pdWdn - $_pdFd + 7) % 7;
					$_pdDom  = 1 + $_pdDiff + ($_pdWom - 1) * 7;
					if ($_pdDom <= (int)$_pdD->format('t')) {
						$_pdOcc = clone $_pdD; $_pdOcc->setDate((int)$_pdD->format('Y'), (int)$_pdD->format('n'), $_pdDom);
						if ($_pdOcc >= $_pd_today && $_pdOcc <= $_pd_end) $_pdOccs[] = $_pdOcc->format('Y-m-d');
					}
					$_pdD->modify('first day of next month');
				}
				break;
			case 'every-x-weeks':
				$_pdEnd1 = (clone $_pd_end)->modify('+1 day'); // helper end is exclusive; keep day 90 inclusive
				$_pdOccs = Park::ExpandEveryXWeeks($_pd['StartDate'] ?? '', (int)($_pd['WeekInterval'] ?? 0), $_pd_today, $_pdEnd1);
				break;
			case 'monthly':
				$_pdMd = (int)$_pd['MonthDay'];
				$_pdD  = clone $_pd_today; $_pdD->modify('first day of this month'); $_pdD->setTime(0,0,0);
				for ($_pdM = 0; $_pdM < 4; $_pdM++) {
					if ($_pdMd <= (int)$_pdD->format('t')) {
						$_pdOcc = clone $_pdD; $_pdOcc->setDate((int)$_pdD->format('Y'), (int)$_pdD->format('n'), $_pdMd);
						if ($_pdOcc >= $_pd_today && $_pdOcc <= $_pd_end) $_pdOccs[] = $_pdOcc->format('Y-m-d');
					}
					$_pdD->modify('first day of next month');
				}
				break;
		}
		foreach ($_pdOccs as $_pdOcc) {
			$_pdTitle = !empty($_pd['Online']) ? '(Online) ' . $_pdLabel : $_pdLabel;
			$pkCalParkDays[] = ['title'=>$_pdTitle,'start'=>$_pdOcc.'T'.$_pdTimeStr,'color'=>$_pdColor,'online'=>!empty($_pd['Online'])];
		}
		// Lookup: first upcoming occurrence per park-day-id, for the schedule cards' forecast badges
		if (!empty($_pdOccs)) { $pdNextDateById[(int)$_pd['ParkDayId']] = $_pdOccs[0]; }
	}
	if (!isset($pdNextDateById)) { $pdNextDateById = []; }

	// Next Park Day: earliest upcoming IN-PERSON occurrence. Online park days
	// (Discord/Zoom A&S, virtual fighter practice prep, etc.) are excluded —
	// the card drives field/weather decisions, which don't apply to online.
	$nextParkDayDate = null;
	$_inPersonStarts = array_column(array_filter($pkCalParkDays, function($e) { return empty($e['online']); }), 'start');
	if (!empty($_inPersonStarts)) {
		sort($_inPersonStarts);
		$nextParkDayDate = substr($_inPersonStarts[0], 0, 10);
	}

	// "Today" anchor for forecast-vs-current labelling.
	// Open-Meteo returns dates in each park's local timezone (we use timezone=auto)
	// so the right comparison is "today in this park's local time" — not server time
	// (Chicago) and not the viewer's time (could be anywhere).
	$parkLocalToday = date('Y-m-d');  // sensible fallback
	if (!empty($park_weather['forecast_json'])) {
		$_wxDecoded = @json_decode($park_weather['forecast_json'], true);
		$_wxTz      = $_wxDecoded['timezone'] ?? null;
		if ($_wxTz) {
			try {
				$parkLocalToday = (new DateTime('now', new DateTimeZone($_wxTz)))->format('Y-m-d');
			} catch (Exception $e) { /* fall back to server-local */ }
		}
	}

	// Active Players: last sign-in within the past 6 months — matches the Players tab subtitle
	$activePlayersYear = count($playerList);
?>

<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/rank-pill.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/rank-pill.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/rank-filter.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/rank-filter.css') ?>">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/ork-datatables.css?v=<?= filemtime(__DIR__ . '/style/ork-datatables.css') ?>">

<!-- =============================================
     ZONE 1: Hero Header
     ============================================= -->
<?php
	$_heroBgUrl    = $bannerUrl ?: $heraldryUrl;
	$_heroClasses  = 'pk-hero';
	if ($parkIsInactive)              $_heroClasses .= ' pk-hero--inactive';
	if ($bannerUrl)                    $_heroClasses .= ' pk-hero-has-banner';
	if ($bannerUrl && $bannerVignette) $_heroClasses .= ' pk-hero-vignette';
	if ($pkCanManageBanner)            $_heroClasses .= ' pk-hero-editable';
	$_pkShowLogo = !$bannerUrl || $bannerShowLogo;
	$_bgStyle = '';
	if ($_heroBgUrl) {
		$_bgStyle = "background-image: url('" . htmlspecialchars($_heroBgUrl) . "');";
		if ($bannerUrl) {
			$_bgStyle .= ' background-position: ' . $bannerOffsetX . '% ' . $bannerOffsetY . '%;';
		}
	}
?>
<div class="<?= $_heroClasses ?>" id="pk-hero">
	<div class="pk-hero-bg"<?php if ($_bgStyle): ?> style="<?= $_bgStyle ?>"<?php endif; ?>></div>
	<?php if ($pkCanManageBanner): ?>
	<button type="button" class="pk-banner-edit-btn"
			onclick="pkOpenBannerModal()"
			aria-label="<?= $bannerUrl ? 'Update Banner Image' : 'Add Banner Image' ?>">
		<i class="fas fa-image"></i>
		<span class="pk-banner-edit-label"> <?= $bannerUrl ? 'Update Banner Image' : 'Add Banner Image' ?></span>
		<i class="fas fa-pencil-alt pk-banner-edit-pencil" aria-hidden="true"></i>
	</button>
	<?php endif; ?>
	<div class="pk-hero-content">

		<!-- Heraldry -->
		<?php if ($_pkShowLogo): ?>
		<div class="pk-hero-left">
			<?php $displayHeraldryUrl = $hasHeraldry ? $heraldryUrl : HTTP_PARK_HERALDRY . '00000.jpg'; ?>
			<div class="pk-heraldry-frame<?= !empty($CanAdminPark) ? ' pk-heraldry-editable' : '' ?>">

				<img class="heraldry-img" src="<?= htmlspecialchars($displayHeraldryUrl) ?>"
				     alt="<?= htmlspecialchars($park_name) ?> heraldry"
				     crossorigin="anonymous"
				     onload="typeof pkApplyHeroColor==='function'&&!<?= $parkIsInactive ? 'true' : 'false' ?>&&pkApplyHeroColor(this)">
				<?php if (!empty($CanAdminPark)): ?>
				<button class="pk-heraldry-edit-btn" onclick="pkOpenHeraldryModal()" data-tip="Change heraldry">
					<i class="fas fa-camera"></i>
				</button>
				<?php endif; ?>
			</div>
		</div>
		<?php endif; ?>

		<!-- Name / title / officers -->
		<div class="pk-hero-center">
			<div class="pk-kingdom-link">
				<a href="<?= UIR ?>Kingdom/profile/<?= $kingdom_id ?>">
					<i class="fas fa-crown"></i> <?= htmlspecialchars($kingdom_name) ?>
				</a>
			</div>
			<h1 class="pk-park-name"><?= htmlspecialchars($park_name) ?></h1>
			<div class="pk-hero-badges">
				<?php if (!empty($parkTitle)): ?>
					<span class="pk-park-title-badge"><?= htmlspecialchars($parkTitle) ?></span>
				<?php endif; ?>
				<?php
					$_heroCity     = trim($parkInfo['City']     ?? '');
					$_heroProvince = trim($parkInfo['Province'] ?? '');
					$_heroLocation = implode(', ', array_filter([$_heroCity, $_heroProvince]));
				?>
				<?php if ($parkIsInactive): ?>
					<span class="pk-inactive-badge"><i class="fas fa-moon"></i> Inactive Park</span>
				<?php endif; ?>
				<?php if ($_heroLocation): ?>
					<span class="pk-hero-location"><i class="fas fa-map-marker-alt"></i> <?= htmlspecialchars($_heroLocation) ?></span>
				<?php endif; ?>
			</div>
			<div class="pk-officers-inline">
				<?php if ($monarch): ?>
					<i class="fas fa-crown" style="font-size:10px;opacity:0.6;margin-right:3px"></i>
					Monarch:&nbsp;
					<?php if (!empty($monarch['MundaneId']) && $monarch['MundaneId'] > 0): ?>
						<a href="<?= UIR ?>Player/profile/<?= $monarch['MundaneId'] ?>"><?= htmlspecialchars($monarch['Persona']) ?></a>
					<?php else: ?>
						<span class="pk-vacant">Vacant</span>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		</div>

		<!-- Action buttons -->
		<div class="pk-hero-right">
			<div class="pk-hero-actions">
				<?php if (!empty($CanManagePark)): ?>
					<button class="pk-btn pk-btn-outline" onclick="pkOpenAttendanceModal()">
						<i class="fas fa-clipboard-list"></i> Enter Attendance
					</button>
				<?php endif; ?>
				<?php if (!empty($CanBonusCredits)): ?>
					<button class="pk-btn pk-btn-outline" onclick="bcOpen()">
						<i class="fas fa-star"></i> Bonus Credits
					</button>
				<?php endif; ?>
				<?php if (!empty($CanAdminPark)): ?>
					<button class="pk-btn pk-btn-outline" onclick="pkOpenAwardModal()">
						<i class="fas fa-medal"></i> Enter Awards
					</button>
					<button class="pk-btn pk-btn-outline" onclick="pkOpenAdminModal()">
						<i class="fas fa-cog"></i> Admin
					</button>
				<?php endif; ?>

			</div>
		</div>

	</div>
</div>

<!-- =============================================
     ZONE 2: Stats Row
     ============================================= -->
<div class="pk-stats-row">
	<?php
		// Forecast for the next park day (when within the 7-day cache window)
		$nextPdForecast = ($nextParkDayDate && $park_weather)
			? wx_forecast_for_date($park_id, $nextParkDayDate)
			: null;
	?>
	<div class="pk-stat-card<?= count($parkDayList) > 0 ? ' pk-stat-card-link' : '' ?>"<?php if (count($parkDayList) > 0): ?> onclick="pkActivateTab('about')"<?php endif; ?>>
		<div class="pk-stat-icon"><i class="fas fa-calendar-check"></i></div>
		<?php $_pdIsToday = ($nextParkDayDate === $parkLocalToday); ?>
		<?php if ($nextParkDayDate): ?>
			<div class="pk-stat-value" style="font-size:1.1rem"><?= $_pdIsToday ? 'Today' : date('M j', strtotime($nextParkDayDate)) ?></div>
			<div class="pk-stat-sub"><?= $_pdIsToday ? date('l, M j', strtotime($nextParkDayDate)) : date('l', strtotime($nextParkDayDate)) ?></div>
			<?php if ($_pdIsToday && !empty($TodayAtField)): ?>
				<div class="pk-stat-sub pk-field-count" data-tip="Distinct players credited with in-person attendance today (online sign-ins are not counted). Parks using QR sign-in links update live; reeve-entered attendance appears when it's typed in.">
					<i class="fas fa-users"></i> <?= (int)$TodayAtField ?> on the field today (in person)
				</div>
			<?php endif; ?>
			<?php if ($nextPdForecast && $nextPdForecast['hi_f'] !== null):
				// WMO code → emoji (daytime; forecast doesn't distinguish day/night)
				$fcCode = (int)$nextPdForecast['code'];
				if     ($fcCode === 0)                        { $fcIcon = '☀️'; }
				elseif ($fcCode === 1)                        { $fcIcon = '🌤️'; }
				elseif ($fcCode === 2)                        { $fcIcon = '⛅'; }
				elseif ($fcCode === 3)                        { $fcIcon = '☁️'; }
				elseif ($fcCode === 45 || $fcCode === 48)     { $fcIcon = '🌫️'; }
				elseif ($fcCode >= 51 && $fcCode <= 57)       { $fcIcon = '🌦️'; }
				elseif ($fcCode >= 61 && $fcCode <= 67)       { $fcIcon = '🌧️'; }
				elseif ($fcCode >= 71 && $fcCode <= 77)       { $fcIcon = '❄️'; }
				elseif ($fcCode >= 80 && $fcCode <= 82)       { $fcIcon = '🌦️'; }
				elseif ($fcCode === 85 || $fcCode === 86)     { $fcIcon = '🌨️'; }
				elseif ($fcCode >= 95 && $fcCode <= 99)       { $fcIcon = '⛈️'; }
				else                                          { $fcIcon = '🌡️'; }
				$fcHiC = round(($nextPdForecast['hi_f'] - 32) * 5 / 9);
				$fcLoC = $nextPdForecast['lo_f'] !== null ? round(($nextPdForecast['lo_f'] - 32) * 5 / 9) : null;
			?>
				<div class="pk-stat-sub" style="margin-top:2px;font-size:11px">
					<?php if ($nextParkDayDate !== $parkLocalToday): ?><span style="font-style:italic;opacity:.55;margin-right:3px">forecast</span><?php endif; ?>
					<?= $fcIcon ?> <?= round($nextPdForecast['hi_f']) ?>/<?= $fcHiC ?>°<?php
						if ($nextPdForecast['lo_f'] !== null) echo ' · <span style="opacity:.7">L ' . round($nextPdForecast['lo_f']) . '/' . $fcLoC . '°</span>';
						if (!empty($nextPdForecast['precip_pct']) && $nextPdForecast['precip_pct'] >= 20) echo ' · ' . (int)$nextPdForecast['precip_pct'] . '% rain';
					?>
					<?php foreach (wx_badges_for_date($park_id, $nextParkDayDate) as $_b): ?>
						<span class="pk-wx-badge pk-wx-<?= $_b['severity'] ?>" title="<?= htmlspecialchars($_b['label']) ?>"<?= wx_safety_attrs($_b['label']) ?>><?= $_b['icon'] ?> <?= htmlspecialchars($_b['label']) ?><?= wx_safety_icon_html($_b['label']) ?></span>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		<?php else: ?>
			<div class="pk-stat-value">&mdash;</div>
		<?php endif; ?>
		<div class="pk-stat-label"><?= $_pdIsToday ? 'Park Day Today' : 'Next Park Day' ?></div>
	</div>
	<div class="pk-stat-card pk-stat-card-link" onclick="pkActivateTab('players')">
		<div class="pk-stat-icon"><i class="fas fa-users"></i></div>
		<div class="pk-stat-value"><?= $activePlayersYear ?></div>
		<div class="pk-stat-label">Players, Last 6 Months <span class="pk-stat-tip" data-tip="Everyone who signed in at this park in the past 6 months. This is not the same as the Active Players report, which only counts players who meet the kingdom's attendance requirements, so that report's total is usually lower."><i class="fas fa-info-circle"></i></span></div>
	</div>
	<div class="pk-stat-card<?= $pkAvgFilter ? ' orn-avgf-host' : '' ?>">
		<?php if ($pkAvgFilter): ?><span class="orn-avgf-corner"><button type="button" class="orn-avgf-btn" aria-label="Filter averages by attendance type" data-tip="In-Person / Online / All"><i class="fas fa-filter"></i></button></span><?php endif; ?>
		<div class="pk-stat-icon"><i class="fas fa-chart-bar"></i></div>
		<div class="pk-stat-value" id="pk-stat-avgwk"><?= $WeeklyAvg > 0 ? number_format($WeeklyAvg, 1) : '&mdash;' ?></div>
		<div class="pk-stat-label">Avg / Week <span class="pk-stat-tip"><i class="fas fa-info-circle"></i><span class="pk-stat-tip-text">Distinct players per week, averaged over the past 6 months. Each player counts once per week. This matches the Top Parks ranking formula.</span></span></div>
		<?php if ($pkAvgFilter): ?><div class="orn-avgf-status" hidden></div><?php endif; ?>
	</div>
	<div class="pk-stat-card<?= $pkAvgFilter ? ' orn-avgf-host' : '' ?>">
		<?php if ($pkAvgFilter): ?><span class="orn-avgf-corner"><button type="button" class="orn-avgf-btn" aria-label="Filter averages by attendance type" data-tip="In-Person / Online / All"><i class="fas fa-filter"></i></button></span><?php endif; ?>
		<div class="pk-stat-icon"><i class="fas fa-chart-line"></i></div>
		<div class="pk-stat-value" id="pk-stat-avgmo"><?= $MonthlyAvg > 0 ? number_format($MonthlyAvg, 1) : '&mdash;' ?></div>
		<div class="pk-stat-label">Avg / Month <span class="pk-stat-tip"><i class="fas fa-info-circle"></i><span class="pk-stat-tip-text">Distinct players per month, averaged over the past 12 months. Higher than Avg/Week because a monthly window captures players who don&rsquo;t attend every week.</span></span></div>
		<?php if ($pkAvgFilter): ?><div class="orn-avgf-status" hidden></div><?php endif; ?>
	</div>
	<div class="pk-stat-card pk-stat-card-link" onclick="pkActivateTab('events')">
		<div class="pk-stat-icon"><i class="fas fa-flag"></i></div>
		<div class="pk-stat-value"><?= count($eventList) ?></div>
		<div class="pk-stat-label">Event<?= count($eventList) != 1 ? 's' : '' ?></div>
	</div>
	<?php
	// Park weather card — only render when we have a valid current temp AND the
	// Next Park Day card isn't already showing today/upcoming forecast (which
	// would make this redundant).
	$wx = $park_weather ?? null;
	$wxTemp = $wx['current_temp_f'] ?? null;
	if ($wxTemp !== null && empty($nextPdForecast)):
		$wxCode  = (int)($wx['current_code']  ?? -1);
		$wxIsDay = (int)($wx['current_is_day'] ?? 1);
		// WMO code → emoji + short label (mirrors Live ticker logic)
		$wxIcon  = '';
		$wxLabel = '';
		if     ($wxCode === 0)                          { $wxIcon = $wxIsDay ? '☀️' : '🌙';  $wxLabel = 'Clear'; }
		elseif ($wxCode === 1)                          { $wxIcon = $wxIsDay ? '🌤️' : '🌙'; $wxLabel = 'Mostly clear'; }
		elseif ($wxCode === 2)                          { $wxIcon = '⛅';  $wxLabel = 'Partly cloudy'; }
		elseif ($wxCode === 3)                          { $wxIcon = '☁️';  $wxLabel = 'Overcast'; }
		elseif ($wxCode === 45 || $wxCode === 48)       { $wxIcon = '🌫️'; $wxLabel = 'Fog'; }
		elseif ($wxCode >= 51 && $wxCode <= 57)         { $wxIcon = '🌦️'; $wxLabel = 'Drizzle'; }
		elseif ($wxCode >= 61 && $wxCode <= 67)         { $wxIcon = '🌧️'; $wxLabel = 'Rain'; }
		elseif ($wxCode >= 71 && $wxCode <= 77)         { $wxIcon = '❄️';  $wxLabel = 'Snow'; }
		elseif ($wxCode >= 80 && $wxCode <= 82)         { $wxIcon = '🌦️'; $wxLabel = 'Showers'; }
		elseif ($wxCode === 85 || $wxCode === 86)       { $wxIcon = '🌨️'; $wxLabel = 'Snow showers'; }
		elseif ($wxCode >= 95 && $wxCode <= 99)         { $wxIcon = '⛈️'; $wxLabel = 'Thunderstorm'; }
	?>
	<?php
		// Pair of °F / °C for the US + Canadian audience.
		$wxTempC      = ($wxTemp - 32) * 5 / 9;
		$wxTodayHi    = $wx['today_high_f'] ?? null;
		$wxTodayLo    = $wx['today_low_f']  ?? null;
		$wxTodayHiC   = $wxTodayHi !== null ? ($wxTodayHi - 32) * 5 / 9 : null;
		$wxTodayLoC   = $wxTodayLo !== null ? ($wxTodayLo - 32) * 5 / 9 : null;
	?>
	<div class="pk-stat-card pk-stat-card-weather">
		<div class="pk-stat-icon"><?= $wxIcon ?: '🌡️' ?></div>
		<div class="pk-stat-value" style="font-size:1.1rem"><?= round($wxTemp) ?>°F / <?= round($wxTempC) ?>°C</div>
		<div class="pk-stat-label">
			<?= htmlspecialchars($wxLabel) ?>
			<?php if ($wxTodayHi !== null && $wxTodayLo !== null): ?>
				<br><span style="font-size:.85em;color:var(--ork-text-muted,#718096)">H <?= round($wxTodayHi) ?>/<?= round($wxTodayHiC) ?>° · L <?= round($wxTodayLo) ?>/<?= round($wxTodayLoC) ?>°<?php
					if (!empty($wx['today_precip_pct'])) echo ' · ' . (int)$wx['today_precip_pct'] . '% rain';
				?></span>
			<?php endif; ?>
			<a href="https://open-meteo.com/" target="_blank" rel="noopener"
			   title="Weather data by Open-Meteo.com" aria-label="Weather data by Open-Meteo.com"
			   style="font-size:10px;color:var(--ork-text-muted,#a0aec0);text-decoration:none;margin-left:4px;opacity:.6">ⓘ</a>
		</div>
	</div>
	<?php endif; ?>
</div>

<!-- =============================================
     ZONE 3: Sidebar + Tabbed Main
     ============================================= -->
<div class="pk-layout">

	<!-- ---- Sidebar ---- -->
	<aside class="pk-sidebar">

		<!-- Officers -->
		<?php if (!empty($officerList) || !empty($CanManagePark)): ?>
		<div class="pk-card">
			<h4 class="kn-bare-heading" style="display:flex;align-items:center;justify-content:space-between;">
				<span><i class="fas fa-crown"></i> Officers</span>
				<?php if (!empty($CanAdminPark)): ?>
				<button onclick="pkOpenEditOfficersModal()" class="pk-edit-officers-btn" data-tip="Edit officers">
					<i class="fas fa-pencil-alt"></i>
				</button>
				<?php endif; ?>
			</h4>
			<ul class="pk-officer-list">
				<?php foreach ($officerList as $o): ?>
				<li>
					<span class="pk-officer-role"><?= htmlspecialchars($o['OfficerRole']) ?></span>
					<span class="pk-officer-name">
						<?php if (!empty($o['MundaneId']) && $o['MundaneId'] > 0): ?>
							<a href="<?= UIR ?>Player/profile/<?= $o['MundaneId'] ?>"><?= htmlspecialchars($o['Persona']) ?></a>
						<?php else: ?>
							<em style="color:#a0aec0">Vacant</em>
						<?php endif; ?>
					</span>
				</li>
				<?php endforeach; ?>
				<?php if (empty($officerList)): ?>
				<li><em style="color:#a0aec0;font-size:12px">No officers on record</em></li>
				<?php endif; ?>
			</ul>
		</div>
		<?php endif; ?>

		<!-- Map Widget -->
		<?php if (!is_null($parkLat)): ?>
		<div class="pk-card" style="padding:0;overflow:hidden;border-radius:10px;">
			<?php // Embed iframe, not a JS-API map: embeds are free, JS-API map loads
			      // bill against the Dynamic Maps SKU once past 10,000 a month, and park
			      // pages alone blew through that in late October 2026. Two-finger
			      // panning on touch is the price until the nonprofit Maps credit is in place. ?>
			<iframe
				src="https://maps.google.com/maps?q=<?= $parkLat ?>,<?= $parkLng ?>&output=embed&z=11"
				width="100%"
				height="200"
				style="border:0;display:block"
				allowfullscreen=""
				loading="lazy"
				referrerpolicy="no-referrer-when-downgrade">
			</iframe>
		</div>
		<?php endif; ?>

		<!-- Quick Links -->
		<div class="pk-card">
			<h4 class="kn-bare-heading"><i class="fas fa-link"></i> Quick Links</h4>
			<ul class="pk-link-list">
				<li>
					<span class="pk-link-icon"><i class="fas fa-search"></i></span>
					<a href="<?= UIR ?>Search/park/<?= $park_id ?>">Search Players</a>
				</li>
				<?php if ($IsLoggedIn): ?>
				<li>
					<span class="pk-link-icon"><i class="fas fa-image"></i></span>
					<a href="<?= UIR ?>Reports/playerheraldry/<?= $kingdom_id ?>&ParkId=<?= $park_id ?>">Park Heraldry</a>
				</li>
				<?php endif; ?>
				<?php if ($IsLoggedIn): ?>
				<?php /* <li>
					<span class="pk-link-icon"><i class="fas fa-eye"></i></span>
					<a href="<?= UIR ?>Attendance/behold/<?= $park_id ?>">Behold!</a>
				</li> */ ?>
				<?php endif; ?>
				<li>
					<span class="pk-link-icon"><i class="fas fa-users"></i></span>
					<a href="<?= UIR ?>Unit/unitlist&ParkId=<?= $park_id ?>">Companies &amp; Households</a>
				</li>
				<?php if (!empty($websiteUrl)): ?>
				<li>
					<span class="pk-link-icon"><i class="fas fa-globe"></i></span>
					<a href="<?= htmlspecialchars($websiteUrl) ?>" target="_blank" rel="noopener">Website</a>
				</li>
				<?php endif; ?>
				<?php if ($parkMapUrl): ?>
				<li>
					<span class="pk-link-icon"><i class="fas fa-map-marker-alt"></i></span>
					<a href="<?= $parkMapUrl ?>" target="_blank" rel="noopener">Park Map</a>
				</li>
				<?php endif; ?>
			</ul>
		</div>

		<?php
		// Available Surveys: this park's, its kingdom's and Amtgard-wide ones
		// the viewer is eligible for (SurveyAvailable is empty when logged out).
		$_svcRows = array_values(array_filter($SurveyAvailable ?? [], function ($s) use ($park_id, $kingdom_id) {
			$t  = (string) ($s['scope_type'] ?? '');
			$id = (int) ($s['scope_id'] ?? 0);
			return $t === 'ork' || ($t === 'kingdom' && $id === (int) $kingdom_id) || ($t === 'park' && $id === (int) $park_id);
		}));
		if ($_svcRows) { $_svcWrap = 'pk-card'; $_svcHead = 'pk'; include __DIR__ . '/_survey_available_card.tpl'; }
		?>

	</aside>

	<!-- ---- Tabbed Main ---- -->
	<div class="pk-main">
		<div class="pk-tabs">

			<!-- Tab navigation -->
			<ul class="pk-tab-nav">
				<li data-pktab="about" class="pk-tab-active">
					<i class="fas fa-info-circle"></i><span class="pk-tab-label"> About</span>
				</li>
				<li data-pktab="events" class="">
					<i class="fas fa-flag"></i><span class="pk-tab-label"> Events</span>
					<span class="pk-tab-count">(<?= count($eventList) ?>)</span>
				</li>
				<li data-pktab="players">
					<i class="fas fa-users"></i><span class="pk-tab-label"> Players</span>
					<span class="pk-tab-count">(<?= count($allPlayers) ?>)</span>
				</li>
				<?php if (count($hoaPlayers12) > 0): ?>
				<li data-pktab="heraldry">
					<i class="fas fa-shield-alt"></i><span class="pk-tab-label"> Hall of Arms</span>
					<span class="pk-tab-count">(<?= count($hoaPlayers12) ?>)</span>
				</li>
				<?php endif; ?>
				<li data-pktab="reports">
					<i class="fas fa-chart-bar"></i><span class="pk-tab-label"> Reports</span>
				</li>
				<?php if (!empty($ShowRecsTab)): ?>
				<li data-pktab="recommendations">
					<i class="fas fa-star"></i><span class="pk-tab-label"> Recommendations</span>
					<?php if (!empty($AwardRecommendations)): ?>
					<span class="pk-tab-count">(<?= count($AwardRecommendations) ?>)</span>
					<?php endif; ?>
				</li>
				<?php endif; ?>
				<?php if (!empty($CanManagePark) || !empty($CanManageCourt) || !empty($CanIssueScrolls)): ?>
				<li data-pktab="admin">
					<i class="fas fa-cog"></i><span class="pk-tab-label"> Admin Tasks</span>
				</li>
				<?php endif; ?>
			</ul>
			<div class="pk-active-tab-label" id="pk-active-tab-label">About</div>

			<!-- About Tab -->
			<div class="pk-tab-panel" id="pk-tab-about">
				<?php
					$_addrParts = array_filter([trim($parkInfo['Address'] ?? ''), trim($parkInfo['City'] ?? '')]);
					$_addrLine1 = implode(', ', $_addrParts);
					$_addrLine2 = trim(implode(' ', array_filter([trim($parkInfo['Province'] ?? ''), trim($parkInfo['PostalCode'] ?? '')])));
					$_addrFull  = implode(', ', array_filter([$_addrLine1, $_addrLine2]));
				?>
				<div class="pk-about-grid">
					<?php if (!empty($description)): ?>
					<div class="pk-about-section">
						<div class="pk-about-label">About</div>
						<div class="pk-about-text kn-description-body"><?= pk_markdown($description) ?></div>
					</div>
					<?php endif; ?>

					<?php if (!empty($directions) || !empty($_addrFull)): ?>
					<div class="pk-about-section">
						<div class="pk-about-label">Directions</div>
						<?php if (!empty($_addrFull)): ?>
						<div class="pk-about-meta-row" style="margin-bottom:10px">
							<i class="fas fa-map-marker-alt"></i>
							<span><?= htmlspecialchars($_addrFull) ?></span>
						</div>
						<?php endif; ?>
						<?php if (!empty($directions)): ?>
						<div class="pk-about-text kn-description-body"><?= pk_markdown($directions) ?></div>
						<?php endif; ?>
					</div>
					<?php endif; ?>
				</div>

				<?php if (!empty($websiteUrl) || !empty($parkInfo['MapUrl'])): ?>
				<div class="pk-about-section pk-about-meta" style="margin-top:12px">
					<?php if (!empty($websiteUrl)): ?>
					<div class="pk-about-meta-row">
						<i class="fas fa-globe"></i>
						<a href="<?= htmlspecialchars($websiteUrl) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($websiteUrl) ?></a>
					</div>
					<?php endif; ?>
					<?php if (!empty($parkInfo['MapUrl'])): ?>
					<div class="pk-about-meta-row">
						<i class="fas fa-map"></i>
						<a href="<?= htmlspecialchars($parkInfo['MapUrl']) ?>" target="_blank" rel="noopener">View on Map</a>
					</div>
					<?php endif; ?>
				</div>
				<?php endif; ?>

				<!-- Schedule sub-section -->
				<div class="pk-about-section pk-about-schedule">
					<div class="pk-about-label" style="display:flex;align-items:center;justify-content:space-between;">
						<span><i class="fas fa-calendar" style="margin-right:6px;color:#a0aec0;"></i>Schedule</span>
						<?php if (!empty($CanAdminPark)): ?>
						<button class="pk-btn pk-btn-primary pk-btn-sm" onclick="pkOpenAddDayModal()">
							<i class="fas fa-plus"></i> Add Park Day
						</button>
						<?php endif; ?>
					</div>
					<?php if (count($parkDayList) > 0): ?>
					<div class="pk-schedule-grid">
						<?php foreach ($parkDayList as $day): ?>
						<?php
							if (!function_exists('pk_ordinal')) {
								function pk_ordinal($n) {
									$n = (int)$n; $m = $n % 100;
									if ($m >= 11 && $m <= 13) return $n . 'th';
									return $n . (['th','st','nd','rd'][$n % 10] ?? 'th');
								}
							}
							switch ($day['Recurrence']) {
								case 'weekly':        $recText = 'Every ' . $day['WeekDay']; break;
								case 'week-of-month': $recText = 'Every ' . pk_ordinal($day['WeekOfMonth']) . ' ' . $day['WeekDay']; break;
								case 'every-x-weeks':
									$_wi = (int)($day['WeekInterval'] ?? 0);
									$recText = ($_wi === 2)
										? 'Every other ' . $day['WeekDay']
										: 'Every ' . $_wi . ' weeks on ' . $day['WeekDay'] . 's';
									break;
								case 'monthly':       $recText = 'Monthly on the ' . pk_ordinal($day['MonthDay']); break;
								default:              $recText = $day['Recurrence'];
							}
							switch ($day['Purpose']) {
								case 'park-day':         $purposeLabel = 'Park Day';          $purposeCls = 'purpose-parkday'; $iconCls = 'icon-parkday'; $iconFa = 'fa-shield-alt'; break;
								case 'fighter-practice': $purposeLabel = 'Fighter Practice';  $purposeCls = 'purpose-fighter'; $iconCls = 'icon-fighter'; $iconFa = 'fa-user-shield'; break;
								case 'arts-day':         $purposeLabel = 'A&S Day';           $purposeCls = 'purpose-arts';    $iconCls = 'icon-arts';    $iconFa = 'fa-palette';    break;
								case 'other':            $purposeLabel = 'Other';             $purposeCls = 'purpose-other';   $iconCls = 'icon-other';   $iconFa = 'fa-star';       break;
								default:                 $purposeLabel = 'Park Day';          $purposeCls = 'purpose-parkday'; $iconCls = 'icon-parkday'; $iconFa = 'fa-shield-alt';
							}
							// Day-specific map URL
							$dayMapUrl = null;
							if (!empty($day['Location'])) {
								$dl = @json_decode(stripslashes($day['Location']));
								if ($dl) {
									$dlatlng = isset($dl->location) ? $dl->location : (isset($dl->bounds->northeast) ? $dl->bounds->northeast : null);
									if ($dlatlng && is_numeric($dlatlng->lat ?? null))
										$dayMapUrl = 'https://maps.google.com/maps?z=14&t=m&q=loc:' . $dlatlng->lat . '+' . $dlatlng->lng;
								}
							} elseif (!empty($day['MapUrl'])) {
								$dayMapUrl = $day['MapUrl'];
							} elseif ($parkMapUrl) {
								$dayMapUrl = $parkMapUrl;
							}
						?>
						<div class="pk-schedule-card"
					data-day-id="<?= (int)$day['ParkDayId'] ?>"
					data-purpose="<?= htmlspecialchars($day['Purpose'] ?? '') ?>"
					data-recurrence="<?= htmlspecialchars($day['Recurrence'] ?? '') ?>"
					data-weekday="<?= htmlspecialchars($day['WeekDay'] ?? '') ?>"
					data-weekof="<?= (int)($day['WeekOfMonth'] ?? 0) ?>"
					data-monthday="<?= (int)($day['MonthDay'] ?? 0) ?>"
					data-startdate="<?= htmlspecialchars($day['StartDate'] ?? '') ?>"
					data-interval="<?= (int)($day['WeekInterval'] ?? 0) ?>"
					data-time="<?= htmlspecialchars($day['Time'] ?? '') ?>"
					data-desc="<?= htmlspecialchars($day['Description'] ?? '', ENT_QUOTES) ?>"
					data-online="<?= (int)($day['Online'] ?? 0) ?>"
					data-altloc="<?= (int)($day['AlternateLocation'] ?? 0) ?>"
					data-address="<?= htmlspecialchars($day['Address'] ?? '', ENT_QUOTES) ?>"
					data-city="<?= htmlspecialchars($day['City'] ?? '', ENT_QUOTES) ?>"
					data-province="<?= htmlspecialchars($day['Province'] ?? '', ENT_QUOTES) ?>"
					data-postal="<?= htmlspecialchars($day['PostalCode'] ?? '', ENT_QUOTES) ?>">
				<?php if (!empty($CanAdminPark)): ?>
				<button class="pk-schedule-card-edit" data-tip="Edit park day"><i class="fas fa-pencil-alt"></i></button>
				<?php endif; ?>
							<div class="pk-schedule-icon <?= $iconCls ?>">
								<i class="fas <?= $iconFa ?>"></i>
							</div>
							<div class="pk-schedule-info">
								<div class="pk-schedule-when"><?= htmlspecialchars($recText) ?></div>
								<div class="pk-schedule-time"><?= date('g:i A', strtotime($day['Time'])) ?></div>
								<?php $_pdNextDate = $pdNextDateById[(int)$day['ParkDayId']] ?? null; ?>
								<?php if ($_pdNextDate): ?>
									<div class="pk-schedule-next" style="font-size:12px;color:var(--ork-text-muted,#718096);margin-top:2px">
										<i class="fas fa-calendar-day" style="margin-right:4px;opacity:.7"></i>Next: <strong style="color:var(--ork-text,#2d3748);font-weight:600"><?= ($_pdNextDate === $parkLocalToday) ? 'Today' : date('D, M j', strtotime($_pdNextDate)) ?></strong>
									</div>
								<?php endif; ?>
								<span class="pk-schedule-purpose <?= $purposeCls ?>"><?= $purposeLabel ?></span>
								<?php if (!empty($day['Online'])): ?>
									<span class="pk-schedule-online-badge"><i class="fas fa-wifi"></i> Online</span>
								<?php else: ?>
									<?php
										$_dayAddr   = trim($day['Address'] ?? '');
										$_dayCity   = trim($day['City'] ?? '');
										if ($_dayCity && stripos($_dayAddr, $_dayCity) !== false) {
											$_dayAddrStr = $_dayAddr;
										} else {
											$_dayAddrStr = implode(', ', array_filter([$_dayAddr, $_dayCity, trim($day['Province'] ?? ''), trim($day['PostalCode'] ?? '')]));
										}
									?>
									<?php if (!empty($_dayAddrStr)): ?>
										<div class="pk-schedule-address"><?= htmlspecialchars($_dayAddrStr) ?></div>
									<?php endif; ?>
									<?php if ($dayMapUrl): ?>
										<a class="pk-schedule-map-link" href="<?= htmlspecialchars($dayMapUrl) ?>" target="_blank" rel="noopener">
											<i class="fas fa-map-marker-alt"></i> Map
										</a>
									<?php endif; ?>
								<?php endif; ?>
							<?php
								// Forecast for the next occurrence of THIS park day, when in-person and within the 7-day cache window
								$_pdNext = $pdNextDateById[(int)$day['ParkDayId']] ?? null;
								$_pdFC   = (empty($day['Online']) && $_pdNext)
									? wx_forecast_for_date($park_id, $_pdNext)
									: null;
								if ($_pdFC && $_pdFC['hi_f'] !== null):
									$c = (int)$_pdFC['code'];
									$ic = ($c===0)?'☀️':(($c===1)?'🌤️':(($c===2)?'⛅':(($c===3)?'☁️':(($c===45||$c===48)?'🌫️':(($c>=51&&$c<=57)?'🌦️':(($c>=61&&$c<=67)?'🌧️':(($c>=71&&$c<=77)?'❄️':(($c>=80&&$c<=82)?'🌦️':(($c===85||$c===86)?'🌨️':(($c>=95)?'⛈️':'🌡️'))))))))));
									$hiC = round(($_pdFC['hi_f']-32)*5/9);
									$loC = $_pdFC['lo_f'] !== null ? round(($_pdFC['lo_f']-32)*5/9) : null;
							?>
								<?php $_pdBadges = wx_badges_for_date($park_id, $_pdNext); ?>
								<div class="pk-schedule-forecast" style="margin-top:6px;padding:6px 8px;background:var(--ork-card-bg,#fff);border-radius:4px;font-size:11px;color:var(--ork-text-muted,#718096)">
									<?php if ($_pdNext !== $parkLocalToday): ?><em style="opacity:.75;margin-right:3px">forecast</em><?php endif; ?>
									<span style="font-size:13px"><?= $ic ?></span>
									<span style="color:var(--ork-text,#2d3748);font-weight:600;margin-left:4px"><?= round($_pdFC['hi_f']) ?>/<?= $hiC ?>°</span>
									<?php if ($_pdFC['lo_f'] !== null): ?>
										<span style="margin-left:6px">L <?= round($_pdFC['lo_f']) ?>/<?= $loC ?>°</span>
									<?php endif; ?>
									<?php if (!empty($_pdFC['precip_pct']) && $_pdFC['precip_pct'] >= 20): ?>
										<span style="margin-left:6px"><?= (int)$_pdFC['precip_pct'] ?>% rain</span>
									<?php endif; ?>
									<?php foreach ($_pdBadges as $_b): ?>
										<span class="pk-wx-badge pk-wx-<?= $_b['severity'] ?>" title="<?= htmlspecialchars($_b['label']) ?>" style="margin-left:6px"<?= wx_safety_attrs($_b['label']) ?>><?= $_b['icon'] ?> <?= htmlspecialchars($_b['label']) ?><?= wx_safety_icon_html($_b['label']) ?></span>
									<?php endforeach; ?>
									<a href="https://open-meteo.com/" target="_blank" rel="noopener"
									   title="Weather data by Open-Meteo.com" aria-label="Weather data by Open-Meteo.com"
									   style="font-size:10px;color:var(--ork-text-muted,#a0aec0);text-decoration:none;margin-left:6px;opacity:.6">ⓘ</a>
								</div>
							<?php endif; ?>
							<?php if (!empty($day['Description'])): ?>
								<p class="pk-schedule-desc"><?= htmlspecialchars($day['Description']) ?></p>
							<?php endif; ?>
							</div>
						</div>
						<?php endforeach; ?>
					</div>
				<?php else: ?>
					<div class="pk-empty">No park days scheduled</div>
				<?php endif; ?>
				</div><!-- /pk-about-schedule -->
			</div><!-- /pk-tab-about -->

			<!-- Events Tab -->
			<div class="pk-tab-panel" id="pk-tab-events" style="display:none">
				<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:12px;">
					<h4 class="kn-bare-heading" style="margin:0;font-size:14px;font-weight:700;"><i class="fas fa-calendar-alt" style="margin-right:6px;color:#a0aec0"></i>Events</h4>
					<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
						<button class="pk-view-btn pk-view-active" id="pk-ev-view-list" title="List view"><i class="fas fa-list"></i></button>
						<button class="pk-view-btn" id="pk-ev-view-cal" title="Calendar view"><i class="fas fa-calendar-alt"></i></button>
						<button class="pk-view-btn" id="pk-ev-view-map" title="Map view"><i class="fas fa-map-marked-alt"></i></button>
						<div id="pk-ev-filter-bar" style="display:flex;align-items:center;gap:5px;">
							<span style="font-size:11px;font-weight:700;color:#a0aec0;text-transform:uppercase;letter-spacing:.05em;margin-right:2px;">Show:</span>
							<button class="pk-filter-toggle pk-filter-on" data-filter="event">Events</button>
							<button class="pk-filter-toggle pk-filter-on" data-filter="calendar-item">Calendar Items</button>
							<?php if (count($parkDayList) > 0): ?>
							<button class="pk-filter-toggle" data-filter="park-day">Park Days</button>
							<?php endif; ?>
						</div>
						<?php if ($CanAdminPark): ?>
						<button onclick="pkOpenEventModal()"style="display:inline-flex;align-items:center;gap:5px;background:#276749;color:#fff;border-radius:5px;padding:5px 12px;font-size:12px;font-weight:600;text-decoration:none;border:none;cursor:pointer;">
							<i class="fas fa-plus"></i> Add Event
						</button>
						<?php endif; ?>
					</div>
				</div>

				<!-- Calendar view (lazy-loaded FullCalendar) -->
				<div id="pk-events-cal" style="display:none"></div>

				<!-- Map view (lazy-loaded Google Maps) -->
				<div id="pk-events-map-wrap" style="position:relative;display:none">
					<div id="pk-events-map" style="width:100%;height:480px;border-radius:8px;border:1px solid var(--ork-border);"></div>
					<div id="pk-events-map-footer" style="margin-top:8px;font-size:12px;color:#718096;display:none"></div>
				</div>

				<!-- List view -->
				<div id="pk-events-list-view">
				<?php if (count($eventList) > 0 || count($parkDayList) > 0): ?>
					<table class="pk-table" id="pk-events-table">
						<thead>
							<tr>
								<th data-sorttype="text">Event</th>
								<th data-sorttype="date">Next Date</th>
								<th colspan="2" style="text-align:right;padding-right:8px;">RSVP</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ($eventList as $event): ?>
								<?php if (!empty($event['_IsCalendarItem'])): ?>
								<?php $ciOff = !empty($event['IsOfficerOnly']); $ciLoc = !empty($event['IsLocalsOnly']); ?>
								<tr class="<?= $ciOff ? 'pk-officer-only' : '' ?> <?= $ciLoc ? 'pk-locals-only' : '' ?>" data-type="calendar-item" onclick="pkShowCalendarItemOverlay(<?= (int)$event['CalendarItemId'] ?>)">
									<td>
										<?php $ciColor = $event['Color'] ?? '#64748b'; $ciColorText = $event['ColorText'] ?? '#fff'; ?>
										<span class="pk-ci-pill" style="background:<?= htmlspecialchars($ciColor) ?>;border-color:<?= htmlspecialchars($ciColor) ?>;color:<?= htmlspecialchars($ciColorText) ?>"><i class="fas fa-calendar-day"></i> Calendar Item</span>
										<?php if ($ciOff): ?><span class="pk-officer-pill" data-tip="Officer-only — hidden from non-officers"><i class="fas fa-shield-alt"></i></span><?php endif; ?><?php if ($ciLoc): ?><span class="pk-locals-pill" data-tip="Locals-only — hidden from out-of-area players"><i class="fas fa-map-marker-alt"></i></span><?php endif; ?>
										<?= htmlspecialchars($event['Name']) ?>
									</td>
									<td class="pk-date-col" data-sortval="<?= htmlspecialchars($event['NextDate']) ?>">
										<?= $event['NextDate'] ? date('M. j, Y', strtotime($event['NextDate'])) : '' ?>
									</td>
									<td class="pk-date-col" colspan="2" style="text-align:right;color:#a0aec0;padding-right:8px;">—</td>
								</tr>
								<?php else: ?>
								<?php $isDraft = (($event['Status'] ?? 'published') === 'draft'); ?>
								<tr class="<?= $isDraft ? 'pk-row-draft' : '' ?>" data-type="event"<?= $event['NextDetailId'] ? ' onclick="if(event.target.closest(\'.pk-rsvp-wrap\'))return; window.location.href=\''.UIR.'Event/detail/' . $event['EventId'] . '/' . $event['NextDetailId'] . '\'"' : '' ?>>
									<td>
										<div class="pk-tiny-heraldry">
											<?php if ($event['HasHeraldry'] == 1): ?>
												<img src="<?= HTTP_EVENT_HERALDRY . Common::resolve_image_ext(DIR_EVENT_HERALDRY, sprintf('%05d', $event['EventId'])) ?>"
												     loading="lazy"
												     onerror="this.src='<?= HTTP_EVENT_HERALDRY ?>00000.jpg'">
											<?php else: ?>
												<img loading="lazy" src="<?= HTTP_EVENT_HERALDRY ?>00000.jpg">
											<?php endif; ?>
											<?php if ($isDraft): ?><span class="pk-draft-pill" data-tip="Draft — hidden from members. Publish to make visible.">DRAFT</span><?php endif; ?><?php if (($event['OccurrenceStatus'] ?? 'scheduled') !== 'scheduled'): ?><span class="ev-off-pill"><?= $event['OccurrenceStatus'] === 'cancelled' ? 'CANCELLED' : 'POSTPONED' ?></span><?php endif; ?><?= htmlspecialchars($event['Name']) ?>
										</div>
									</td>
									<td class="pk-date-col" data-sortval="<?= $event['NextDate'] ?>">
										<?php if (0 != $event['NextDate']): ?>
											<?= date('M. j, Y', strtotime($event['NextDate'])) ?>
											<?php
												// Compare date-to-date so an event happening *today* (NextDate
												// = today at 00:00) isn't flagged Past at 00:01.
												$_evDate    = date('Y-m-d', strtotime($event['NextDate']));
												$_isEvPast  = strtotime($_evDate) < strtotime(date('Y-m-d'));
											?>
											<?php if ($_isEvPast): ?><span class='event-past-badge'>Past</span><?php endif; ?>
											<?php
												// Forecast badge when the event date is within the 7-day cache window
												$evDateStr = substr($event['NextDate'], 0, 10);
												$evFC = (strtotime($event['NextDate']) >= time() && $park_weather)
													? wx_forecast_for_date($park_id, $evDateStr)
													: null;
												if ($evFC && $evFC['hi_f'] !== null):
													$c = (int)$evFC['code'];
													$ic = ($c===0)?'☀️':(($c===1)?'🌤️':(($c===2)?'⛅':(($c===3)?'☁️':(($c>=51&&$c<=67)?'🌧️':(($c>=71&&$c<=77)?'❄️':(($c>=80&&$c<=82)?'🌦️':(($c>=95)?'⛈️':'🌡️')))))));
													$hiC = round(($evFC['hi_f']-32)*5/9);
											?>
											<br><span style="font-size:11px;color:var(--ork-text-muted,#718096)"><?php if ($evDateStr !== $parkLocalToday): ?><em style="opacity:.7;margin-right:2px">forecast</em> <?php endif; ?><?= $ic ?> <?= round($evFC['hi_f']) ?>/<?= $hiC ?>°<?php
												if (!empty($evFC['precip_pct']) && $evFC['precip_pct'] >= 20) echo ' · ' . (int)$evFC['precip_pct'] . '%';
											?><?php foreach (wx_badges_for_date($park_id, $evDateStr) as $_b): ?> <span class="pk-wx-badge pk-wx-<?= $_b['severity'] ?>" title="<?= htmlspecialchars($_b['label']) ?>"<?= wx_safety_attrs($_b['label']) ?>><?= $_b['icon'] ?></span><?php endforeach; ?></span>
											<?php endif; ?>
										<?php endif; ?>
									</td>
									<td class="pk-date-col" colspan="2" style="text-align:right;padding:6px 8px;">
										<?php if ((int)$event['NextDetailId'] > 0): ?>
											<span class="pk-rsvp-wrap" data-detail="<?= (int)$event['NextDetailId'] ?>" data-going="<?= (int)($event['RsvpGoing'] ?? 0) ?>" data-interested="<?= (int)($event['RsvpInterested'] ?? 0) ?>" data-mine="<?= htmlspecialchars($event['MyRsvp'] ?? '') ?>"></span>
										<?php else: ?>
											<span style="color:#a0aec0">—</span>
										<?php endif; ?>
									</td>
								</tr>
								<?php endif; ?>
							<?php endforeach; ?>
							<?php foreach ($parkDayList as $pkDay): ?>
							<?php
								switch ($pkDay['Recurrence']) {
									case 'weekly':        $pkDayRec = 'Every ' . $pkDay['WeekDay']; break;
									case 'week-of-month': $pkDayRec = 'Every ' . pk_ordinal($pkDay['WeekOfMonth']) . ' ' . $pkDay['WeekDay']; break;
									case 'every-x-weeks':
										$_wi = (int)($pkDay['WeekInterval'] ?? 0);
										$pkDayRec = ($_wi === 2)
											? 'Every other ' . $pkDay['WeekDay']
											: 'Every ' . $_wi . ' weeks on ' . $pkDay['WeekDay'] . 's';
										break;
									case 'monthly':       $pkDayRec = 'Monthly on the ' . pk_ordinal($pkDay['MonthDay']); break;
									default:              $pkDayRec = $pkDay['Recurrence'];
								}
								$pkPurposeLabels = ['park-day'=>'Park Day','fighter-practice'=>'Fighter Practice','arts-day'=>'A&S Day','other'=>'Other'];
								$pkDayLabel = $pkPurposeLabels[$pkDay['Purpose']] ?? 'Park Day';
							?>
							<tr data-type="park-day" style="display:none">
								<td>
									<i class="fas fa-calendar-day" style="margin-right:6px;color:#a0aec0"></i>
									<?= htmlspecialchars($pkDayLabel) ?><?php if (!empty($pkDay['Online'])): ?> <span class="pk-online-pill"><i class="fas fa-wifi"></i> Online</span><?php endif; ?>
								</td>
								<td class="pk-date-col" style="color:#718096;font-style:italic" data-sortval="<?= htmlspecialchars($pkDayRec) ?>">
									<?= htmlspecialchars($pkDayRec) ?> &middot; <?= date('g:i A', strtotime($pkDay['Time'])) ?>
								</td>
								<td class="pk-date-col" style="text-align:center;color:#a0aec0">&mdash;</td>
								<td class="pk-date-col" style="text-align:center;color:#a0aec0">&mdash;</td>
							</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<div class="pk-pagination" id="pk-events-table-pages"></div>
				<?php else: ?>
					<div class="pk-empty">No events found</div>
				<?php endif; ?>
				</div><!-- /pk-events-list-view -->

				<?php /* [TOURNAMENTS HIDDEN] */ ?>
			</div>


			<!-- Players Tab -->
			<div class="pk-tab-panel" id="pk-tab-players" style="display:none">
				<?php if (count($allPlayers) > 0): ?>
					<div class="pk-players-toolbar">
						<span class="pk-players-toolbar-left">
							<?= count($playerList) ?> member<?= count($playerList) != 1 ? 's' : '' ?> with a sign-in in the past 6 months <span class="pk-stat-tip" data-tip="Anyone who signed in in the past 6 months. The Active Players report instead applies the kingdom's attendance requirements, so its total is usually lower."><i class="fas fa-info-circle"></i></span><?php if (count($allPlayers) > count($playerList)): ?> &middot; <?= count($allPlayers) ?> total<?php endif; ?>
						</span>
						<div class="pk-players-toolbar-right">
							<div class="pk-player-search-wrap">
								<i class="fas fa-search pk-player-search-icon"></i>
								<input type="text" id="pk-player-search" class="pk-player-search-input" placeholder="Search all players…" autocomplete="off">
							</div>
							<button class="pk-view-btn" id="pk-active-only-btn" type="button" title="Show only members with sign-ins in the past 6 months"><i class="fas fa-filter"></i> Active only</button>
							<div class="pk-view-toggle">
								<button class="pk-view-btn pk-view-active" data-pkview="cards">
									<i class="fas fa-th-large"></i> Cards
								</button>
								<button class="pk-view-btn" data-pkview="list">
									<i class="fas fa-list"></i> List
								</button>
							</div>
							<?php if ($CanAdminPark ?? false): ?>
							<div class="plr-action-group">
								<button class="plr-add-btn" onclick="pkOpenAddPlayerModal()"><i class="fas fa-user-plus"></i> Create Player</button>
								<div class="plr-gear-wrap">
									<button class="plr-gear-btn" id="pk-plr-gear-btn" aria-label="Player actions" aria-expanded="false" onclick="var m=this.nextElementSibling;var o=m.classList.toggle('open');this.setAttribute('aria-expanded',o)"><i class="fas fa-cog"></i></button>
									<div class="plr-gear-menu" id="pk-plr-gear-menu">
										<button class="plr-gear-item" onclick="pkOpenMovePlayerModal();document.getElementById('pk-plr-gear-menu').classList.remove('open')"><i class="fas fa-exchange-alt"></i> Move Player</button>
										<?php if (!empty($CanMergePlayers)): ?><button class="plr-gear-item" onclick="pkOpenMergePlayerModal();document.getElementById('pk-plr-gear-menu').classList.remove('open')"><i class="fas fa-compress-arrows-alt"></i> Merge Players</button><?php endif; ?>
									</div>
								</div>
							</div>
							<?php endif; ?>
						</div>
					</div>

					<?php
						// Renderers reused for each year section.
						$pkRenderCard = function (array $p) {
							$initial = htmlspecialchars(strtoupper(mb_substr($p['Persona'], 0, 1)));
							$heraldryBgSrc = $p['HasHeraldry']
								? HTTP_PLAYER_HERALDRY . Common::resolve_image_ext(DIR_PLAYER_HERALDRY, sprintf('%06d', $p['MundaneId']))
								: null;
							if ($p['HasImage']) {
								$avatarSrc = HTTP_PLAYER_IMAGE . Common::resolve_image_ext(DIR_PLAYER_IMAGE, sprintf('%06d', $p['MundaneId']));
							} elseif ($p['HasHeraldry']) {
								$avatarSrc = $heraldryBgSrc;
							} else {
								$avatarSrc = null;
							}
							?>
							<a class="pk-player-card<?= $heraldryBgSrc ? ' pk-player-card-hbg' : '' ?>"
							   <?= $heraldryBgSrc ? 'style="--hbg: url(\'' . htmlspecialchars($heraldryBgSrc) . '\')"'  : '' ?>
							   <?= !empty($p['MundaneName']) ? 'data-mundane-name="' . htmlspecialchars(strtolower($p['MundaneName'])) . '"' : '' ?>
							   data-signin-count="<?= (int)$p['SigninCount'] ?>"
							   href="<?= UIR ?>Player/profile/<?= $p['MundaneId'] ?>">
								<div class="pk-player-card-top">
									<div class="pk-player-avatar">
										<?php if ($avatarSrc): ?>
											<img src="<?= htmlspecialchars($avatarSrc) ?>" alt="" loading="lazy" onerror="pkAvatarFallback(this,'<?= $initial ?>')">
										<?php else: ?>
											<?= $initial ?>
										<?php endif; ?>
									</div>
									<div>
										<div class="pk-player-name"><?= htmlspecialchars($p['Persona']) ?></div>
										<?php if (!empty($p['OfficerRoles'])): ?>
											<?php foreach (explode(', ', $p['OfficerRoles']) as $role): ?>
												<span class="pk-officer-pill"><?= htmlspecialchars(trim($role)) ?></span>
											<?php endforeach; ?>
										<?php endif; ?>
									</div>
								</div>
								<div class="pk-player-stats">
									<span><i class="fas fa-check-circle" style="color:#68d391;width:14px"></i> <?= $p['SigninCount'] ?> six month sign-in<?= $p['SigninCount'] != 1 ? 's' : '' ?></span>
									<?php $_lsTs = strtotime($p['LastSignin']); ?>
									<span><i class="fas fa-calendar-check" style="color:#63b3ed;width:14px"></i> <?= ($_lsTs > 0 && date('Y', $_lsTs) !== '1970') ? date('M j, Y', $_lsTs) : '—' ?></span>
									<?php
										// "Last here" indicator when the player's most recent sign-in wasn't at this park.
										$_lpTs = !empty($p['LastSigninAtPark']) ? strtotime($p['LastSigninAtPark']) : 0;
										if (!empty($p['LastSigninAtPark']) && $p['LastSigninAtPark'] !== $p['LastSignin']):
											$_hereTxt = ($_lpTs > 0 && date('Y', $_lpTs) !== '1970') ? 'here ' . date('M j, Y', $_lpTs) : 'never here';
									?>
										<span style="color:#a0aec0"><i class="fas fa-flag" style="color:#a0aec0;width:14px"></i> <?= htmlspecialchars($_hereTxt) ?></span>
									<?php endif; ?>
									<?php if (!empty($p['LastClass'])): ?>
										<span><i class="fas fa-shield-alt" style="color:#b794f4;width:14px"></i> <?= htmlspecialchars($p['LastClass']) ?></span>
									<?php endif; ?>
								</div>
							</a>
							<?php
						};

						$pkRenderRow = function (array $p) {
							?>
							<tr <?= !empty($p['MundaneName']) ? 'data-mundane-name="' . htmlspecialchars(strtolower($p['MundaneName'])) . '"' : '' ?> data-signin-count="<?= (int)$p['SigninCount'] ?>" onclick='window.location.href="<?= UIR ?>Player/profile/<?= $p['MundaneId'] ?>"'>
								<td>
									<?= htmlspecialchars($p['Persona']) ?>
									<?php if (!empty($p['OfficerRoles'])): ?>
										<?php foreach (explode(', ', $p['OfficerRoles']) as $role): ?>
											<span class="pk-officer-pill"><?= htmlspecialchars(trim($role)) ?></span>
										<?php endforeach; ?>
									<?php endif; ?>
								</td>
								<td data-sortval="<?= $p['SigninCount'] ?>"><?= $p['SigninCount'] ?></td>
								<?php
									$_lsTsRow = strtotime($p['LastSignin']);
									$_lpTsRow = !empty($p['LastSigninAtPark']) ? strtotime($p['LastSigninAtPark']) : 0;
									$_dateCell = ($_lsTsRow > 0 && date('Y', $_lsTsRow) !== '1970') ? date('M j, Y', $_lsTsRow) : '—';
									if (!empty($p['LastSigninAtPark']) && $p['LastSigninAtPark'] !== $p['LastSignin']) {
										$_hereTxtRow = ($_lpTsRow > 0 && date('Y', $_lpTsRow) !== '1970') ? 'here ' . date('M j, Y', $_lpTsRow) : 'never here';
										$_dateCell .= ' <span style="color:#a0aec0;font-size:.85em">(' . htmlspecialchars($_hereTxtRow) . ')</span>';
									}
								?>
								<td class="pk-date-col" data-sortval="<?= $p['LastSignin'] ?>"><?= $_dateCell ?></td>
								<td><?= htmlspecialchars($p['LastClass'] ?? '') ?></td>
								<td><?= htmlspecialchars($p['OfficerRoles'] ?? '') ?></td>
							</tr>
							<?php
						};

						$pkYearLabel = function ($year) use ($nowYear) {
							if ($year === 'never') return 'No recorded sign-ins';
							return ((int)$year === $nowYear) ? ($year . ' (current)') : (string)$year;
						};
					?>

					<!-- Card view (default) — one details/year section -->
					<div id="pk-players-cards">
						<?php $_pkIdx = 0; foreach ($playersByYear as $_pkYear => $_pkYearPlayers): ?>
						<details class="pk-year-section"<?= $_pkIdx === 0 ? ' open' : '' ?> data-year="<?= htmlspecialchars((string)$_pkYear) ?>">
							<summary class="pk-year-summary">
								<span class="pk-year-label"><?= htmlspecialchars($pkYearLabel($_pkYear)) ?></span>
								<span class="pk-year-count"><?= count($_pkYearPlayers) ?> member<?= count($_pkYearPlayers) != 1 ? 's' : '' ?></span>
							</summary>
							<div class="pk-players-grid">
								<?php foreach ($_pkYearPlayers as $p) { $pkRenderCard($p); } ?>
							</div>
						</details>
						<?php $_pkIdx++; endforeach; ?>
					</div><!-- /pk-players-cards -->

					<!-- List view (hidden by default) — one details/year section, each with its own table -->
					<div id="pk-players-list" style="display:none">
						<?php $_pkIdx = 0; foreach ($playersByYear as $_pkYear => $_pkYearPlayers): ?>
						<details class="pk-year-section"<?= $_pkIdx === 0 ? ' open' : '' ?> data-year="<?= htmlspecialchars((string)$_pkYear) ?>">
							<summary class="pk-year-summary">
								<span class="pk-year-label"><?= htmlspecialchars($pkYearLabel($_pkYear)) ?></span>
								<span class="pk-year-count"><?= count($_pkYearPlayers) ?> member<?= count($_pkYearPlayers) != 1 ? 's' : '' ?></span>
							</summary>
							<table class="pk-table pk-year-table">
								<thead>
									<tr>
										<th data-sorttype="text">Persona</th>
										<th data-sorttype="numeric">6mo Sign-ins</th>
										<th data-sorttype="date">Last Visit</th>
										<th data-sorttype="text">Last Class</th>
										<th data-sorttype="text">Role</th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ($_pkYearPlayers as $p) { $pkRenderRow($p); } ?>
								</tbody>
							</table>
						</details>
						<?php $_pkIdx++; endforeach; ?>
					</div><!-- /pk-players-list -->
				<?php else: ?>
					<div class="pk-empty">No players found</div>
				<?php endif; ?>
			</div><!-- /pk-tab-players -->

			<!-- Hall of Arms Tab -->
			<?php
				$_isOwnPark = !empty($IsOwnPark);
				$_currentUserHasHeraldry = true;
				if ($_isOwnPark) {
					foreach ($allPlayers as $_cp) {
						if ((int)$_cp['MundaneId'] === (int)$CurrentUserId) {
							$_currentUserHasHeraldry = (bool)$_cp['HasHeraldry'];
							break;
						}
					}
				}
				$_showHoaPrompt = $_isOwnPark && !$_currentUserHasHeraldry;
			?>
			<?php if (count($hoaPlayers12) > 0): ?>
			<div class="pk-tab-panel" id="pk-tab-heraldry" style="display:none">
				<div class="pk-players-toolbar">
					<span class="pk-players-toolbar-left">
						<?= count($hoaPlayers12) ?> device<?= count($hoaPlayers12) != 1 ? 's' : '' ?> (sign-in past 12 months)
					</span>
				</div>
				<div class="pk-hoa-search-wrap">
					<i class="fas fa-search"></i>
					<input type="text" class="pk-hoa-search" placeholder="Search by name…" autocomplete="off">
				</div>
				<div class="pk-hoa-grid" id="pk-hoa-grid">
					<?php foreach ($hoaPlayers12 as $_hoaIdx => $p): ?>
					<a class="pk-hoa-card"
					   href="<?= UIR ?>Player/profile/<?= $p['MundaneId'] ?>"
					   data-name="<?= htmlspecialchars(strtolower($p['Persona'])) ?>"
					   style="animation-delay:<?= min($_hoaIdx * 18, 600) ?>ms">
						<img class="pk-hoa-img"
						     src="<?= HTTP_PLAYER_HERALDRY . Common::resolve_image_ext(DIR_PLAYER_HERALDRY, sprintf('%06d', $p['MundaneId'])) ?>"
						     alt="<?= htmlspecialchars($p['Persona']) ?>"
						     loading="lazy"
						     onerror="this.closest('.pk-hoa-card').style.display='none'">
						<div class="pk-hoa-overlay">
							<div class="pk-hoa-overlay-name"><?= htmlspecialchars($p['Persona']) ?></div>
							<?php if (!empty($p['LastSignin'])): ?>
							<div class="pk-hoa-overlay-meta"><i class="fas fa-sign-in-alt" style="font-size:8px;"></i> <?= htmlspecialchars($p['LastSignin']) ?></div>
							<?php endif; ?>
							<?php if (!empty($p['OfficerRoles'])): ?>
							<div class="pk-hoa-overlay-meta"><i class="fas fa-crown" style="font-size:8px;"></i> <?= htmlspecialchars(explode(', ', $p['OfficerRoles'])[0]) ?></div>
							<?php endif; ?>
						</div>
					</a>
					<?php endforeach; ?>
				</div>
				<div id="pk-hoa-empty" style="display:none;padding:32px 0;text-align:center;color:#a0aec0;font-size:14px;">No results match your search.</div>
				<?php if ($_showHoaPrompt): ?>
				<div class="pk-hoa-cta">
					<i class="fas fa-shield-alt pk-hoa-cta-icon"></i>
					<div class="pk-hoa-cta-body">
						<strong>Your arms should be here!</strong> Visit <a href="<?= UIR ?>Player/profile/<?= (int)$CurrentUserId ?>">your profile</a> to upload your own heraldry. Don't have heraldry of your own? Reach out to your park or kingdom Regent to be connected with heraldic resources who can help.
					</div>
				</div>
				<?php endif; ?>
			</div><!-- /pk-tab-heraldry -->
			<?php endif; ?>

			<!-- Reports Tab -->
			<div class="pk-tab-panel" id="pk-tab-reports" style="display:none">
				<?php if (!$IsLoggedIn): ?>
				<div style="background:var(--ork-alert-info-bg,#eaf4fb);border:1px solid var(--ork-alert-info-border,#b0d4ea);border-radius:4px;padding:8px 14px;margin-bottom:10px;font-size:0.9em;color:var(--ork-alert-info-text,#1a5276);">
					<i class="fas fa-info-circle"></i> <a href="<?= UIR ?>Login" style="color:var(--ork-alert-info-text,#1a5276);font-weight:600;">Log in</a> to see the full list of available reports.
				</div>
				<?php endif; ?>
				<div class="pk-reports-mobile-notice">
					<i class="fas fa-info-circle"></i>
					Some reports may not display as expected on mobile. For best results, view reports on a full screen device.
				</div>
				<div class="kn-reports-grid">
					<div class="kn-report-group">
						<h5><i class="fas fa-users"></i> Players <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Attendance &amp; Roster Reports in the ORK help library." aria-label="Learn more about Attendance &amp; Roster Reports in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('attendance-roster-reports')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h5>
						<ul>
							<li><a href="<?= UIR ?>Reports/roster/Park&id=<?= $park_id ?>">Player Roster</a></li>
							<?php if ($IsLoggedIn): ?>
							<li><a href="<?= UIR ?>Reports/inactive/Park&id=<?= $park_id ?>">Inactive Players</a></li>
							<li><a href="<?= UIR ?>Reports/active/Park&id=<?= $park_id ?>">Active Players</a></li>
							<li><a href="<?= UIR ?>Reports/dues/Park&id=<?= $park_id ?>">Dues Paid</a></li>
							<li><a href="<?= UIR ?>Reports/waivered/Park&id=<?= $park_id ?>">Waivered Players</a></li>
							<li><a href="<?= UIR ?>Reports/unwaivered/Park&id=<?= $park_id ?>">Unwaivered Players</a></li>
							<li><a href="<?= UIR ?>Reports/suspended/Park&id=<?= $park_id ?>">Suspended Players</a></li>
							<li><a href="<?= UIR ?>Reports/active_duespaid/Park&id=<?= $park_id ?>">Player Attendance</a></li>
							<li><a href="<?= UIR ?>Reports/active_waivered_duespaid/Park&id=<?= $park_id ?>">Waivered Attendance</a></li>
							<?php if ($ShowVotingEligibleLink ?? false): ?><li><a href="<?= UIR ?>Reports/voting_eligible/Park&id=<?= $park_id ?>">Voting Eligible</a></li><?php endif; ?>
							<li><a href="<?= UIR ?>Reports/reeve&KingdomId=<?= $kingdom_id ?>&ParkId=<?= $park_id ?>">Reeve Qualified</a></li>
							<li><a href="<?= UIR ?>Reports/corpora&KingdomId=<?= $kingdom_id ?>&ParkId=<?= $park_id ?>">Corpora Qualified</a></li>
							<li><a href="<?= UIR ?>Reports/player_status_reconciliation/Park&id=<?= $park_id ?>">Player Status Reconciliation</a></li>
							<li><a href="<?= UIR ?>Reports/guilds&KingdomId=<?= $kingdom_id ?>&ParkId=<?= $park_id ?>">Park Guilds</a></li>
							<li><a href="<?= UIR ?>Reports/closest_parks&ParkId=<?= $park_id ?>"><i class="fas fa-map-marker-alt"></i> Closest Parks</a></li>
							<li><a href="<?= UIR ?>Reports/population_explorer&ParkId=<?= $park_id ?>"><i class="fas fa-users-viewfinder"></i> Population Explorer</a></li>
							<?php if (!empty($CanViewRecruitment)): ?><li><a href="<?= UIR ?>Reports/player_recruitment&ParkId=<?= (int)$park_id ?>"><i class="fas fa-bullhorn"></i> Player Recruitment</a></li><?php endif; ?>
							<?php endif; ?>
						</ul>
					</div>
					<div class="kn-report-group">
						<h5><i class="fas fa-calendar-check"></i> Attendance <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Attendance Reports in the ORK help library." aria-label="Learn more about Attendance Reports in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('attendance-reports')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h5>
						<ul>
							<?php if ($IsLoggedIn): ?>
							<li><a href="<?= UIR ?>Reports/attendance/Park/<?= $park_id ?>/Weeks/1">Past Week</a></li>
							<li><a href="<?= UIR ?>Reports/attendance/Park/<?= $park_id ?>/Months/1">Past Month</a></li>
							<li><a href="<?= UIR ?>Reports/attendance/Park/<?= $park_id ?>/Months/3">Past 3 Months</a></li>
							<?php endif; ?>
							<li><a href="<?= UIR ?>Reports/attendance/Park/<?= $park_id ?>/Months/6">Past 6 Months</a></li>
							<?php if ($IsLoggedIn): ?>
							<li><a href="<?= UIR ?>Reports/attendance/Park/<?= $park_id ?>/Months/12">Past 12 Months</a></li>
							<li><a href="<?= UIR ?>Reports/attendance/Park/<?= $park_id ?>/All">All Time</a></li>
							<?php endif; ?>
							<li><a href="<?= UIR ?>Reports/event_attendance/Park/<?= $park_id ?>"><i class="fas fa-calendar-alt"></i> Event Attendance</a></li>
						</ul>
					</div>
					<?php if ($IsLoggedIn): ?>
					<div class="kn-report-group">
						<h5><i class="fas fa-medal"></i> Awards <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Award &amp; Specialty Reports in the ORK help library." aria-label="Learn more about Award &amp; Specialty Reports in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('award-specialty-reports')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h5>
						<ul>
							<?php if (!empty($AwardRecsPublic) || !empty($CanAdminPark)): ?>
							<li><a href="<?= UIR ?>Reports/player_award_recommendations&KingdomId=<?= $kingdom_id ?>&ParkId=<?= $park_id ?>">Recommendations</a></li>
							<?php endif; ?>
							<li><a href="<?= UIR ?>Reports/player_awards&Ladder=0&KingdomId=<?= $kingdom_id ?>&ParkId=<?= $park_id ?>">Player Awards</a></li>
							<li><a href="<?= UIR ?>Reports/class_masters&KingdomId=<?= $kingdom_id ?>&ParkId=<?= $park_id ?>">Class Masters</a></li>
							<li><a href="<?= UIR ?>Reports/ladder_grid&KingdomId=<?= $kingdom_id ?>&ParkId=<?= $park_id ?>">Ladder Award Grid</a></li>
							<li><a href="<?= UIR ?>Reports/custom_awards&KingdomId=<?= $kingdom_id ?>&ParkId=<?= $park_id ?>">Custom Awards</a></li>
							<li><a href="<?= UIR ?>Reports/courts&KingdomId=<?= $kingdom_id ?>&ParkId=<?= $park_id ?>"><i class="fas fa-gavel"></i> Court Report</a></li>
							<li><a href="<?= UIR ?>Reports/award_explorer&KingdomId=<?= $kingdom_id ?>&ParkId=<?= $park_id ?>"><i class="fas fa-award"></i> Award Explorer</a></li>
						</ul>
					</div>
					<?php endif; ?>

				</div>
			</div>

			<!-- Admin Tab (now also hosts Court Planner as a collapsible subsection) -->
			<?php if (!empty($CanAdminPark) || !empty($CanManageCourt) || !empty($CanIssueScrolls)): ?>
			<div class="pk-tab-panel" id="pk-tab-admin" style="display:none">
				<?php if (!empty($CanAdminPark) || !empty($CanIssueScrolls)): ?>
				<div class="kn-report-cols">
					<?php if (!empty($CanAdminPark)): ?>
					<div class="kn-report-group">
						<h5><i class="fas fa-users-cog"></i> Players <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Player Administration in the ORK help library." aria-label="Learn more about Player Administration in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('player-admin')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h5>
						<ul>
							<li><a href="#" onclick="pkOpenAddPlayerModal();return false;">Create Player</a></li>
							<li><a href="#" onclick="pkOpenMovePlayerModal();return false;">Move Player</a></li>
							<?php if (!empty($CanMergePlayers)): ?><li><a href="#" onclick="pkOpenMergePlayerModal();return false;">Merge Players</a></li><?php endif; ?>
							<li><a href="<?= UIR ?>Reports/suspended/Park&id=<?= $park_id ?>">Suspensions</a></li>
						</ul>
					</div>
					<div class="kn-report-group">
						<h5><i class="fas fa-cog"></i> Park <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Managing Your Park in the ORK help library." aria-label="Learn more about Managing Your Park in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('managing-park')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h5>
						<ul>
							<li><a href="<?= UIR ?>Admin/permissions/Park/<?= $park_id ?>">Roles &amp; Permissions</a></li>
						</ul>
					</div>
					<?php endif; ?>
					<?php /* Scrollery. Gated on CanIssueScrolls — Scrollery's own AUTH_EDIT
					         issuing check, the one create/bulk enforce — not CanAdminPark's
					         AUTH_CREATE, so an officer who may issue always sees the links. */ ?>
					<?php if (!empty($CanIssueScrolls)): ?>
					<div class="kn-report-group">
						<h5><i class="fas fa-scroll"></i> Scrolls <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Printing Scrolls as an Officer in the ORK help library." aria-label="Learn more about Printing Scrolls as an Officer in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('officer-scroll-printing')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h5>
						<ul>
							<li><a href="<?= UIR ?>Scrollery/create/park/<?= $park_id ?>">Print a Scroll</a></li>
							<li><a href="<?= UIR ?>Scrollery/bulk/park/<?= $park_id ?>">Print Scrolls in Bulk</a></li>
						</ul>
					</div>
					<?php endif; ?>
					<?php if (!empty($CanAdminPark)): ?>
					<div class="kn-report-group">
						<h5><i class="fas fa-poll"></i> Surveys <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Building a Survey in the ORK help library." aria-label="Learn more about Building a Survey in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('surveys-building')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h5>
						<ul>
							<li><a href="<?= UIR ?>Survey/index/Park/<?= $park_id ?>">Manage Surveys</a></li>
						</ul>
					</div>
					<?php endif; ?>
				</div>
				<?php endif; ?>

				<!-- Court Planner subsection (relocated from former top-level tab) -->
				<?php if (!empty($CanManageCourt)): ?>
				<?php $_cpOpen = !empty($CourtList); ?>
				<div class="pk-cp-section<?= $_cpOpen ? ' pk-cp-open' : '' ?>" id="pk-cp-section">
					<button type="button" class="pk-cp-header" onclick="pkCpToggleSection()" aria-expanded="<?= $_cpOpen ? 'true' : 'false' ?>">
						<span class="pk-cp-header-title"><i class="fas fa-gavel"></i> Court Planner<?php if (!empty($CourtList)): ?> <span class="pk-cp-header-count">(<?= count($CourtList) ?>)</span><?php endif; ?></span>
						<i class="fas fa-chevron-down pk-cp-chevron"></i>
					</button>
					<div class="pk-cp-body" id="pk-cp-body"<?= $_cpOpen ? '' : ' style="display:none"' ?>>
			<style>
			.pk-cp-toolbar { display:flex; align-items:center; justify-content:space-between; margin-bottom:16px; }
			.pk-cp-court-card { background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:14px 18px; margin-bottom:10px; display:flex; align-items:center; gap:14px; transition:box-shadow .15s; }
			.pk-cp-court-card:hover { box-shadow:0 2px 8px rgba(0,0,0,.1); }
			.pk-cp-court-date { font-size:13px; color:#718096; white-space:nowrap; min-width:88px; }
			.pk-cp-court-info { flex:1; }
			.pk-cp-court-name { font-weight:700; font-size:15px; color:#2d3748; }
			.pk-cp-court-meta { font-size:12px; color:#718096; margin-top:2px; }
			.pk-cp-court-badges { display:flex; align-items:center; gap:8px; flex-shrink:0; }
			.pk-cp-badge { display:inline-block; padding:3px 9px; border-radius:12px; font-size:11px; font-weight:700; }
			.pk-cp-badge-count { background:#edf2f7; color:#4a5568; padding:3px 9px; border-radius:12px; font-size:11px; }
			.pk-cp-btn-link { background:none; border:1px solid #cbd5e0; color:#4a5568; padding:5px 12px; border-radius:5px; font-size:12px; cursor:pointer; text-decoration:none; display:inline-block; }
			.pk-cp-btn-link:hover { background:#f7fafc; color:#2d3748; }
			.pk-cp-empty { text-align:center; padding:48px 24px; color:#718096; font-size:15px; border:1px dashed #e2e8f0; border-radius:8px; }
			/* .kn-rec-age-* and .pk-rec-passlocal live in revised.css: this block only renders for court managers. */
			/* Delegated-by-the-Kingdom pinned section (officer-only, to-schedule list) */
			.pk-delegated { border:1px solid rgba(44,95,139,.4); background:rgba(44,95,139,.07); border-radius:8px; padding:12px 16px; margin-bottom:16px; }
			.pk-delegated-head { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; }
			.pk-delegated-title { margin:0; font-size:14px; font-weight:700; color:#2c5f8b !important; display:flex; align-items:center; gap:8px; }
			.pk-delegated-title i { color:#2c5f8b; }
			.pk-delegated-count { font-weight:600; color:#718096; }
			.pk-delegated-help { font-size:12px; color:#718096; margin:6px 0 10px; }
			.pk-delegated-list { list-style:none; margin:0; padding:0; display:flex; flex-direction:column; gap:6px; }
			.pk-delegated-item { font-size:13px; color:#2d3748; display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
			.pk-delegated-item a { font-weight:600; }
			.pk-delegated-sep { color:#cbd5e0; }
			.pk-delegated-award { color:#4a5568; }
			.pk-delegated-rank { color:#4a5568; }
			.pk-delegated-approved { margin-left:auto; color:#718096; font-size:12px; }
			html[data-theme="dark"] .pk-delegated { border-color:rgba(111,176,230,.4); background:rgba(111,176,230,.08); }
			html[data-theme="dark"] .pk-delegated-title { color:#6fb0e6 !important; }
			html[data-theme="dark"] .pk-delegated-title i { color:#6fb0e6; }
			html[data-theme="dark"] .pk-delegated-count { color:#a0aec0; }
			html[data-theme="dark"] .pk-delegated-help { color:#a0aec0; }
			html[data-theme="dark"] .pk-delegated-item { color:#e2e8f0; }
			html[data-theme="dark"] .pk-delegated-award { color:#cbd5e0; }
			html[data-theme="dark"] .pk-delegated-rank { color:#cbd5e0; }
			html[data-theme="dark"] .pk-delegated-approved { color:#a0aec0; }
			html[data-theme="dark"] .pk-delegated-sep { color:#4a5568; }
			.pk-delegated-toggle { display:flex; align-items:center; gap:10px; background:none; border:none; cursor:pointer; padding:0; text-align:left; flex:1; min-width:0; }
			.pk-delegated-chevron { color:#a0aec0; flex-shrink:0; }
			.pk-delegated-body { padding-top:2px; }
			/* Collapsible subsection chrome (relocated court) */
			.pk-cp-section { border-top:1px solid #e2e8f0; margin-top:24px; padding-top:4px; }
			.pk-cp-header { display:flex; align-items:center; justify-content:space-between; width:100%; background:none; border:none; cursor:pointer; padding:10px 4px; font-size:15px; font-weight:700; color:#2d3748; text-align:left; }
			.pk-cp-header:hover { color:#1a202c; }
			.pk-cp-header-title i.fa-gavel { margin-right:8px; color:#4a5568; }
			.pk-cp-header-count { font-weight:600; color:#718096; font-size:13px; }
			.pk-cp-chevron { transition:transform .15s; color:#a0aec0; }
			.pk-cp-section.pk-cp-open .pk-cp-chevron { transform:rotate(180deg); }
			.pk-cp-body { padding-top:8px; }
			html[data-theme="dark"] .pk-cp-section { border-top-color:#2d3748; }
			html[data-theme="dark"] .pk-cp-header { color:#e2e8f0; }
			html[data-theme="dark"] .pk-cp-header:hover { color:#fff; }
			html[data-theme="dark"] .pk-cp-header-title i.fa-gavel { color:#a0aec0; }
			html[data-theme="dark"] .pk-cp-court-card { background:#1a202c; border-color:#2d3748; }
			html[data-theme="dark"] .pk-cp-court-name { color:#e2e8f0; }
			html[data-theme="dark"] .pk-cp-court-date { color:#a0aec0; }
			html[data-theme="dark"] .pk-cp-court-meta { color:#a0aec0; }
			html[data-theme="dark"] .pk-cp-badge-count { background:#2d3748; color:#cbd5e0; }
			html[data-theme="dark"] .pk-cp-btn-link { border-color:#4a5568; color:#cbd5e0; }
			html[data-theme="dark"] .pk-cp-btn-link:hover { background:#2d3748; color:#fff; }
			html[data-theme="dark"] .pk-cp-empty { border-color:#2d3748; color:#a0aec0; }
			/* Mode + staged badges */
			.pk-cp-badge-mode { display:inline-flex; align-items:center; gap:4px; padding:3px 9px; border-radius:12px; font-size:11px; font-weight:700; background:#ebf8ff; color:#2b6cb0; }
			.pk-cp-badge-mode-plan { background:#faf089; color:#744210; }
			.pk-cp-badge-staged { display:inline-flex; align-items:center; gap:4px; padding:3px 9px; border-radius:12px; font-size:11px; font-weight:700; background:#fefcbf; color:#975a16; box-shadow:inset 0 0 0 1px rgba(151,90,22,.25); }
			.pk-cp-badge-mode[data-tip]::after, .pk-cp-badge-staged[data-tip]::after { white-space:normal; width:max-content; max-width:240px; }
			html[data-theme="dark"] .pk-cp-badge-mode { background:#1a2f45; color:#90cdf4; }
			html[data-theme="dark"] .pk-cp-badge-mode-plan { background:#3d3512; color:#f6e05e; }
			html[data-theme="dark"] .pk-cp-badge-staged { background:#3d3512; color:#f6e05e; box-shadow:inset 0 0 0 1px rgba(246,224,94,.3); }
			/* Mode selector (create-court modal) */
			.pk-cp-mode-opts { display:flex; gap:10px; }
			.pk-cp-mode-opt { flex:1; border:1px solid #cbd5e0; border-radius:6px; padding:10px 12px; cursor:pointer; display:block; transition:border-color .12s,background .12s,box-shadow .12s; }
			.pk-cp-mode-opt input { position:absolute; opacity:0; pointer-events:none; }
			.pk-cp-mode-title { font-size:13px; font-weight:700; color:#2d3748; display:flex; align-items:center; gap:6px; }
			.pk-cp-mode-desc { font-size:11px; color:#718096; margin-top:3px; line-height:1.35; font-weight:400; }
			.pk-cp-mode-opt.pk-cp-mode-sel { border-color:#2c5282; background:#ebf2fb; box-shadow:0 0 0 1px #2c5282; }
			html[data-theme="dark"] .pk-cp-mode-opt { border-color:#2d3748; }
			html[data-theme="dark"] .pk-cp-mode-title { color:#e2e8f0; }
			html[data-theme="dark"] .pk-cp-mode-desc { color:#a0aec0; }
			html[data-theme="dark"] .pk-cp-mode-opt.pk-cp-mode-sel { border-color:#4299e1; background:#1a2f45; box-shadow:0 0 0 1px #4299e1; }
			/* Status badge (class-driven so dark mode can re-tone it) */
			.pk-cp-badge-draft     { background:#edf2f7; color:#718096; }
			.pk-cp-badge-published { background:#ebf8ff; color:#2b6cb0; }
			.pk-cp-badge-complete  { background:#f0fff4; color:#276749; }
			html[data-theme="dark"] .pk-cp-badge-draft     { background:#2d3748; color:#cbd5e0; }
			html[data-theme="dark"] .pk-cp-badge-published { background:#1a2f45; color:#90cdf4; }
			html[data-theme="dark"] .pk-cp-badge-complete  { background:#1c3a2a; color:#9ae6b4; }
			/* Mobile: court card stacks, Open becomes a full-width row action */
			@media (max-width:600px) {
				.pk-cp-court-card { flex-wrap:wrap; align-items:flex-start; }
				.pk-cp-court-badges { flex-wrap:wrap; flex-shrink:1; }
				.pk-cp-btn-link { flex:1 1 100%; width:100%; text-align:center; min-height:44px; line-height:44px; padding:0 12px; margin-top:8px; }
				.pk-cp-mode-opts { flex-direction:column; }
				.pk-cp-mode-opt { width:100%; }
				.pk-cp-court-info { min-width:0; }
				.pk-cp-court-name, .pk-cp-court-meta { overflow-wrap:anywhere; }
			}
			@media (pointer:coarse) {
				#pk-cp-new-court-modal .pk-modal-close-btn { min-width:44px; min-height:44px; }
				#pk-cp-new-court-modal .pk-modal-footer button { min-height:44px; }
			}
			</style>
			<div class="pk-cp-toolbar">
				<span style="font-size:13px;color:#718096"><?= count($CourtList ?? []) ?> court<?= count($CourtList ?? []) !== 1 ? 's' : '' ?> planned <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Court Planner in the ORK help library." aria-label="Learn more about Court Planner in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('court-planner')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></span>
				<span style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
					<a class="pk-cp-btn-link" href="<?= UIR ?>Reports/ladder_grid&KingdomId=<?= $kingdom_id ?>&ParkId=<?= $park_id ?>&SmartCourt=1"><i class="fas fa-th"></i> Plan Court from Smart Grid</a><button type="button" class="orkdoc-help-btn" data-tip="Learn more about Smart Court &amp; the Ladder Award Grid in the ORK help library." aria-label="Learn more about Smart Court &amp; the Ladder Award Grid in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('smart-court')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button>
					<button class="pk-btn pk-btn-primary" onclick="pkCpOpenNewCourt()">
						<i class="fas fa-plus"></i> Plan a Court
					</button>
				</span>
			</div>
			<?php
				$_cpStatusLabel = ['draft' => 'Draft', 'published' => 'Published', 'complete' => 'Complete'];
				$_cpStatusClass = ['draft' => 'pk-cp-badge-draft', 'published' => 'pk-cp-badge-published', 'complete' => 'pk-cp-badge-complete'];
			?>
			<?php if (empty($CourtList)): ?>
			<div class="pk-cp-empty">
				<i class="fas fa-gavel" style="font-size:32px;margin-bottom:12px;display:block;opacity:.3"></i>
				No courts planned yet. Click <strong>Plan a Court</strong> to get started.
			</div>
			<?php else: ?>
			<?php foreach ($CourtList as $_court): ?>
			<?php
				$_st     = $_court['Status'];
				$_lbl    = $_cpStatusLabel[$_st] ?? $_st;
				$_stCls  = $_cpStatusClass[$_st] ?? 'pk-cp-badge-draft';
				$_mode   = $_court['Mode'] ?? 'run';
				$_staged = (int)($_court['StagedCount'] ?? 0);
			?>
			<div class="pk-cp-court-card">
				<div class="pk-cp-court-date">
					<?= $_court['CourtDate'] ? date('M j, Y', strtotime($_court['CourtDate'])) : '<em style="color:#a0aec0">No date</em>' ?>
				</div>
				<div class="pk-cp-court-info">
					<div class="pk-cp-court-name"><?= htmlspecialchars($_court['Name']) ?></div>
					<?php if ($_court['EventName']): ?>
					<div class="pk-cp-court-meta"><i class="fas fa-calendar-alt" style="margin-right:3px"></i><?= htmlspecialchars($_court['EventName']) ?></div>
					<?php endif; ?>
				</div>
				<div class="pk-cp-court-badges">
					<span class="pk-cp-badge <?= $_stCls ?>"><?= $_lbl ?></span>
					<?php if ($_mode === 'plan'): ?>
					<span class="pk-cp-badge-mode pk-cp-badge-mode-plan" data-tip="Locked as a plan — prepared for someone to record later."><i class="fas fa-clipboard-list"></i> Plan</span>
					<?php else: ?>
					<span class="pk-cp-badge-mode" data-tip="Run at court — awards granted live during the ceremony."><i class="fas fa-bullhorn"></i> Run</span>
					<?php endif; ?>
					<?php if ($_staged > 0 && $_st !== 'complete'): ?>
					<span class="pk-cp-badge-staged" data-tip="Grants captured but not yet finalized — open to finalize."><i class="fas fa-hourglass-half"></i> <?= $_staged ?> staged</span>
					<?php endif; ?>
					<span class="pk-cp-badge-count"><i class="fas fa-award" style="margin-right:3px"></i><?= (int)$_court['AwardCount'] ?></span>
					<a href="<?= UIR ?>Court/detail/<?= (int)$_court['CourtId'] ?>" class="pk-cp-btn-link">
						Open <i class="fas fa-arrow-right"></i>
					</a>
				</div>
			</div>
			<?php endforeach; ?>
			<?php endif; ?>

			<?php if (empty($CanAdminPark)): ?>
			<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
			<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
			<?php endif; ?>

			<!-- New Court Modal (park-scoped) -->
			<div class="pk-overlay" id="pk-cp-new-court-modal" style="display:none">
				<div class="pk-modal-box" style="max-width:480px">
					<div class="pk-modal-header">
						<h3 class="pk-modal-title"><i class="fas fa-gavel" style="margin-right:8px;color:#4a5568"></i>Plan a New Court <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Court Planner in the ORK help library." aria-label="Learn more about Court Planner in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('court-planner')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h3>
						<button class="pk-modal-close-btn" onclick="pkCpCloseNewCourt()" aria-label="Close">&times;</button>
					</div>
					<div class="pk-modal-body">
						<div class="pk-acct-field">
							<label>Court Name <span style="color:#e53e3e">*</span></label>
							<input type="text" id="pk-cp-new-name" placeholder="Summer Coronation Court&#x2026;" autocomplete="off">
						</div>
						<?php if (!empty($CourtUpcomingEvents)): ?>
						<div class="pk-acct-field">
							<label>Link to Event (optional)</label>
							<select id="pk-cp-new-event" onchange="pkCpOnEventChange(this,'pk-cp-new-date')">
								<option value="0" data-start="">— None —</option>
								<?php foreach ($CourtUpcomingEvents as $_ev): ?>
								<option value="<?= (int)$_ev['EventCalendarDetailId'] ?>" data-start="<?= $_ev['EventStart'] ? date('Y-m-d', strtotime($_ev['EventStart'])) : '' ?>">
									<?= htmlspecialchars($_ev['Name']) ?><?= $_ev['EventStart'] ? ' (' . date('M j', strtotime($_ev['EventStart'])) . ')' : '' ?>
								</option>
								<?php endforeach; ?>
							</select>
						</div>
						<?php endif; ?>
						<div class="pk-acct-field">
							<label>Date</label>
							<input type="date" id="pk-cp-new-date" >
						</div>
						<div class="pk-acct-field">
							<label>How will this court be handled?</label>
							<div class="pk-cp-mode-opts">
								<label class="pk-cp-mode-opt pk-cp-mode-sel" id="pk-cp-mode-run-opt">
									<input type="radio" name="pk-cp-mode" value="run" checked onchange="pkCpSyncMode()">
									<span class="pk-cp-mode-title"><i class="fas fa-bullhorn"></i> Run at Court</span>
									<span class="pk-cp-mode-desc">I'll grant awards live during the ceremony.</span>
								</label>
								<label class="pk-cp-mode-opt" id="pk-cp-mode-plan-opt">
									<input type="radio" name="pk-cp-mode" value="plan" onchange="pkCpSyncMode()">
									<span class="pk-cp-mode-title"><i class="fas fa-clipboard-list"></i> Lock as Plan</span>
									<span class="pk-cp-mode-desc">I'm preparing the order of court for someone to record later.</span>
								</label>
							</div>
						</div>
						<div id="pk-cp-new-error" class="pk-form-error" style="display:none"></div>
					</div>
					<div class="pk-modal-footer">
						<button class="pk-btn-ghost" onclick="pkCpCloseNewCourt()">Cancel</button>
						<button class="pk-btn pk-btn-primary" onclick="pkCpSubmitNewCourt()">
							<i class="fas fa-plus"></i> Create Court
						</button>
					</div>
				</div>
			</div>

			<script>
			(function() {
				if (!<?= !empty($CanManageCourt) ? 'true' : 'false' ?>) return;
				var uir       = '<?= UIR ?>';
				var kingdomId = <?= (int)($kingdom_id ?? 0) ?>;
				var parkId    = <?= (int)($park_id ?? 0) ?>;

				window.pkCpToggleSection = function() {
					var sec = document.getElementById('pk-cp-section');
					var body = document.getElementById('pk-cp-body');
					if (!sec || !body) return;
					var open = sec.classList.toggle('pk-cp-open');
					body.style.display = open ? '' : 'none';
					var hdr = sec.querySelector('.pk-cp-header');
					if (hdr) hdr.setAttribute('aria-expanded', open ? 'true' : 'false');
				};

				window.pkDelegatedToggle = function() {
					var sec = document.getElementById('pk-delegated');
					var body = document.getElementById('pk-delegated-body');
					if (!sec || !body) return;
					var open = sec.classList.toggle('pk-delegated-open');
					body.style.display = open ? '' : 'none';
					var hdr = sec.querySelector('.pk-delegated-toggle');
					if (hdr) hdr.setAttribute('aria-expanded', open ? 'true' : 'false');
					var ico = sec.querySelector('.pk-delegated-chevron');
					if (ico) { ico.classList.toggle('fa-chevron-up', open); ico.classList.toggle('fa-chevron-down', !open); }
				};

				// House date pattern: Flatpickr with a human-readable altInput; the
				// underlying native date input keeps the Y-m-d value the controller expects.
				var pkCpDateFp = null;
				function pkCpInitDatePicker() {
					var el = document.getElementById('pk-cp-new-date');
					if (!el || pkCpDateFp || typeof flatpickr === 'undefined') return;
					pkCpDateFp = flatpickr(el, { dateFormat: 'Y-m-d', altInput: true, altFormat: 'F j, Y', disableMobile: true });
				}
				if (document.readyState === 'loading') {
					document.addEventListener('DOMContentLoaded', pkCpInitDatePicker);
				} else {
					pkCpInitDatePicker();
				}

				function pkCpSetDate(dateId, val) {
					var el = document.getElementById(dateId);
					if (!el) return;
					if (pkCpDateFp && el === pkCpDateFp.input) {
						if (val) { pkCpDateFp.setDate(val, false); } else { pkCpDateFp.clear(false); }
						return;
					}
					el.value = val || '';
				}

				window.pkCpOnEventChange = function(sel, dateId) {
					var opt = sel.options[sel.selectedIndex];
					var start = opt ? opt.getAttribute('data-start') : '';
					if (start) pkCpSetDate(dateId, start);
				};

				window.pkCpSyncMode = function() {
					var runOpt  = document.getElementById('pk-cp-mode-run-opt');
					var planOpt = document.getElementById('pk-cp-mode-plan-opt');
					var planEl  = planOpt ? planOpt.querySelector('input') : null;
					var isPlan  = planEl && planEl.checked;
					if (runOpt)  runOpt.classList.toggle('pk-cp-mode-sel', !isPlan);
					if (planOpt) planOpt.classList.toggle('pk-cp-mode-sel', !!isPlan);
				};

				window.pkCpOpenNewCourt = function() {
					document.getElementById('pk-cp-new-name').value = '';
					pkCpInitDatePicker();
					pkCpSetDate('pk-cp-new-date', '');
					var evEl = document.getElementById('pk-cp-new-event');
					if (evEl) evEl.value = '0';
					var runEl = document.querySelector('input[name="pk-cp-mode"][value="run"]');
					if (runEl) runEl.checked = true;
					pkCpSyncMode();
					document.getElementById('pk-cp-new-error').style.display = 'none';
					var modal = document.getElementById('pk-cp-new-court-modal');
					modal.style.display = 'flex';
					setTimeout(function() { document.getElementById('pk-cp-new-name').focus(); }, 50);
				};

				window.pkCpCloseNewCourt = function() {
					document.getElementById('pk-cp-new-court-modal').style.display = 'none';
				};

				window.pkCpSubmitNewCourt = function() {
					var name    = document.getElementById('pk-cp-new-name').value.trim();
					var date    = document.getElementById('pk-cp-new-date').value;
					var evEl    = document.getElementById('pk-cp-new-event');
					var eventId = evEl ? evEl.value : '0';
					var errEl   = document.getElementById('pk-cp-new-error');
					if (!name) { errEl.textContent = 'Please enter a court name.'; errEl.style.display = 'block'; return; }
					errEl.style.display = 'none';
					var modeEl = document.querySelector('input[name="pk-cp-mode"]:checked');
					var mode   = modeEl ? modeEl.value : 'run';
					var fd = new FormData();
					fd.append('KingdomId', kingdomId);
					fd.append('ParkId', parkId);
					fd.append('Name', name);
					fd.append('CourtDate', date);
					fd.append('EventCalendarDetailId', eventId);
					fd.append('Mode', mode);
					fetch(uir + 'CourtAjax/create_court', {
						method: 'POST', body: fd,
						headers: { 'X-Requested-With': 'XMLHttpRequest' }
					})
					.then(function(r) { return r.json(); })
					.then(function(data) {
						if (data.status === 0 && data.court_id) {
							window.location.href = uir + 'Court/detail/' + data.court_id;
						} else {
							errEl.textContent = data.error || 'An error occurred.';
							errEl.style.display = 'block';
						}
					})
					.catch(function(e) { errEl.textContent = 'Request failed: ' + e.message; errEl.style.display = 'block'; });
				};

				var modal = document.getElementById('pk-cp-new-court-modal');
				modal.addEventListener('click', function(e) { if (e.target === this) pkCpCloseNewCourt(); });
				document.addEventListener('keydown', function(e) {
					if (e.key !== 'Escape') return;
					if (pkCpDateFp && pkCpDateFp.isOpen) { pkCpDateFp.close(); return; }
					pkCpCloseNewCourt();
				}, true);
			})();
			</script>

					</div>
				</div>
				<?php endif; ?>
			</div>
			<?php endif; ?>

			<!-- Recommendations Tab -->
			<?php if (!empty($ShowRecsTab)): ?>
			<?php include_once __DIR__ . '/_monarchy_only_badge.tpl'; ?>
			<div class="pk-tab-panel" id="pk-tab-recommendations" style="display:none">
				<?php if (!empty($CanAdminPark)):
					$pkDelegated = array_values(array_filter($AwardRecommendations ?? [], function ($r) {
						return !empty($r['PassedToLocal']) && empty($r['IsOnCourt']);
					}));
				?>
				<?php if (!empty($pkDelegated)): ?>
				<div class="pk-delegated pk-delegated-open" id="pk-delegated">
					<div class="pk-delegated-head">
						<button type="button" class="pk-delegated-toggle" onclick="pkDelegatedToggle()" aria-expanded="true">
							<span class="pk-delegated-title"><i class="fas fa-arrow-down"></i> Delegated by the Kingdom &mdash; to schedule <span class="pk-delegated-count">(<?= count($pkDelegated) ?>)</span></span>
							<i class="fas fa-chevron-up pk-delegated-chevron"></i>
						</button>
						<a class="pk-btn pk-btn-secondary pk-delegated-manage" href="<?= UIR ?>Recommendations/manage/park/<?= (int)$park_id ?>?passlocal=1">Manage <i class="fas fa-arrow-right"></i></a>
					</div>
					<div class="pk-delegated-body" id="pk-delegated-body">
					<div class="pk-delegated-help">The kingdom granted your park authority to give these. Schedule them into a court.</div>
					<ul class="pk-delegated-list">
						<?php foreach ($pkDelegated as $dr): ?>
						<li class="pk-delegated-item">
							<a href="<?= UIR ?>Player/profile/<?= (int)$dr['MundaneId'] ?>"><?= htmlspecialchars($dr['Persona']) ?></a>
							<span class="pk-delegated-sep">&middot;</span>
							<span class="pk-delegated-award"><?= htmlspecialchars(preg_replace('/^Order of(?:\s+the)?\s+/i', '', $dr['AwardName'])) ?></span><?= ork_monarchy_only_badge((int)($dr['MonarchyOnlyLevel'] ?? 0)) ?>
							<?php if ((int)$dr['Rank'] > 0): ?><span class="pk-delegated-rank">Rank <?= (int)$dr['Rank'] ?></span><?php endif; ?>
							<?php if (!empty($dr['PassedToLocalAt'])): ?><span class="pk-delegated-approved">Approved on: <?= htmlspecialchars(date('F j, Y', strtotime($dr['PassedToLocalAt']))) ?></span><?php endif; ?>
						</li>
						<?php endforeach; ?>
					</ul>
				</div>
				</div>
				<?php endif; ?>
				<?php endif; ?>
				<?php if ($IsLoggedIn): ?>
				<div class="pk-tab-toolbar">
					<button class="pk-btn pk-btn-secondary kn-rec-header-action" onclick="pkOpenRecModal()">
						<i class="fas fa-star"></i> Recommend an Award
					</button>
					<button type="button" class="orkdoc-help-btn" data-tip="Learn more about Award Recommendations in the ORK help library." aria-label="Learn more about Award Recommendations in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('award-recommendations')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button>
					<?php if (!empty($CanAdminPark) || !empty($ViewerHasCircle)): ?>
					<a class="pk-btn pk-btn-primary pk-manage-recs kn-rec-header-action" href="<?= UIR ?>Recommendations/manage/park/<?= (int)$park_id ?>"><i class="fas fa-tasks"></i> Manage Recs</a>
					<?php endif; ?>
				</div>
				<?php endif; ?>
				<?php include __DIR__ . '/_recs_hidden_notice.tpl'; ?>
				<?php if (!empty($RecsLoginRequired)): ?>
				<div class="pk-recs-empty">Log in to see recommendations.</div>
				<?php elseif (empty($AwardRecommendations) && !empty($RecsHiddenBySetting)): ?>
				<div class="pk-recs-empty"><?= htmlspecialchars(ork_recs_hidden_notice(!empty($IsLoggedIn))) ?></div>
				<?php elseif (empty($AwardRecommendations)): ?>
				<div class="pk-recs-empty">There are no open award recommendations for <?= htmlspecialchars($park_name) ?>.</div>
				<?php else: ?>
				<?php if (!empty($CanAdminPark) || !empty($ViewerHasCircle)): ?>
				<div class="kn-rec-filter-bar">
					<button class="kn-rec-filter-btn kn-rec-filter-active" data-filter="open">Open Recs</button>
					<button class="kn-rec-filter-btn" data-filter="below">Below Rec&rsquo;d</button>
					<button class="kn-rec-filter-btn" data-filter="nonladder">Non-Ladder</button>
					<button class="kn-rec-filter-btn" data-filter="already">At or Above Rec&rsquo;d</button>
					<button class="kn-rec-filter-btn" data-filter="all">All</button>
					<?php if (!empty($ViewerHasCircle)): ?>
					<button class="kn-rec-filter-btn" data-filter="mycircles"><i class="fas fa-users"></i> My Circles</button>
					<?php endif; ?>
					<?php if (!empty($CanAdminPark) || !empty($CallerIsOrkAdmin)): ?>
					<button class="kn-rec-filter-btn" data-filter="snoozed">Snoozed</button>
					<?php endif; ?>
					<?php if (!empty($CanAdminPark)) { /* officers only; the partial also hides itself when no ladder recs */
						$rkfRecs = $AwardRecommendations; $rkfTable = 'pk-rec-table'; $rkfCol = 2; $rkfManage = '.pk-manage-recs';
						include __DIR__ . '/_recs_rank_filter.tpl';
					} ?>
					<span class="kn-rec-filter-info">
						<button class="kn-rec-filter-info-btn" type="button" aria-label="Filter help"><i class="fas fa-question-circle"></i></button>
						<div class="kn-rec-filter-popover">
							<h4 class="kn-bare-heading">About These Filters</h4>
							<dl>
								<dt>Open Recs <small style="font-weight:400;color:#718096">(default)</small></dt>
								<dd>All pending recommendations &mdash; both rank-based and flat awards. Hides recs that have already been fulfilled.</dd>
								<dt>Below Rec'd</dt>
								<dd>Players who haven&rsquo;t yet reached the recommended rank. The core action list &mdash; Grant these.</dd>
								<dt>Non-Ladder</dt>
								<dd>Includes titles such as Master, Noble, or Knight, custom awards, and other non-ranked options. Grant or Dismiss as appropriate.</dd>
								<dt>At or Above Rec'd</dt>
								<dd>Players who already hold this award at or above the recommended rank. The rec has been fulfilled &mdash; Dismiss these to keep the list tidy.</dd>
								<dt>All</dt>
								<dd>Every recommendation regardless of status. Use for a full audit.</dd>
								<?php if (!empty($ViewerHasCircle)): ?>
								<dt>My Circles</dt>
								<dd>Open recommendations your peerage circle votes on &mdash; all knighthood recs (knights vote as a group) plus recs for each Paragon you hold.</dd>
								<?php endif; ?>
							</dl>
						</div>
					</span>
					<span class="kn-rec-export-btns">
						<button class="kn-rec-export-btn" type="button" onclick="pkRecPrint()"><i class="fas fa-print"></i> Print</button>
						<button class="kn-rec-export-btn" type="button" onclick="pkRecCsv()"><i class="fas fa-download"></i> CSV</button>
					</span>
				</div>
				<?php endif; ?>
				<div class="pk-recs-table-wrap">
					<table id="pk-rec-table" class="pk-recs-table display" data-circle-ids="<?= htmlspecialchars(json_encode($ViewerCircleAwardIds ?? array())) ?>">
						<thead>
							<tr>
								<th>Player</th>
								<th>Award</th>
								<th>Rank</th>
								<th data-short="Rec. By">Recommended By</th>
								<th>Date</th>
								<th>Notes</th>
								<?php if (!empty($IsLoggedIn)): ?><th></th><?php endif; ?>
							</tr>
						</thead>
						<tbody id="pk-recs-tbody">
						<?php /* Snooze is officer triage: only viewers who can act on it get the
						   data-snoozed state (the fade, the pill, the Snoozed filter). Everyone
						   else sees a plain row rather than an unexplained faded one. */
						$pkRecMgr = !empty($CanAdminPark) || !empty($CallerIsOrkAdmin); ?>
						<?php foreach ($AwardRecommendations as $rec): ?>
						<tr class="pk-rec-row"
							data-rec-id="<?= (int)$rec['RecommendationsId'] ?>" data-award-id="<?= (int)$rec['AwardId'] ?>"
							<?php if ($pkRecMgr): ?>data-snoozed="<?= !empty($rec['IsSnoozed']) ? '1' : '0' ?>"<?php endif; ?>
							data-passlocal="<?= !empty($rec['PassedToLocal']) ? '1' : '0' ?>"
							data-filter="<?= !empty($rec['AlreadyHas']) ? 'already' : ((array_key_exists('IsLadder', $rec) ? !empty($rec['IsLadder']) : (int)$rec['Rank'] > 0) ? 'below' : 'nonladder') ?>">
							<td><a href="<?= UIR ?>Player/profile/<?= (int)$rec['MundaneId'] ?>"><?= htmlspecialchars($rec['Persona']) ?></a></td>
							<td><?= htmlspecialchars(preg_replace('/^Order of(?:\\s+the)?\\s+/i', '', $rec['AwardName'])) ?><?php /* officers only: a monarchy decision about a pending award */ if (!empty($rec['PassedToLocal']) && (!empty($CanAdminPark) || !empty($CallerIsOrkAdmin))): ?> <span class="pk-rec-passlocal" data-tip="The kingdom delegated this to the local park to award."><i class="fas fa-arrow-down"></i> passed to local</span><?php endif; ?><?php if ($pkRecMgr): ?> <span class="pk-rec-snoozed" data-tip="Snoozed: an officer set this aside. It stays out of the open list until the Monarch or Regent seat changes, then returns on its own. Not a dismissal."><i class="far fa-clock"></i> snoozed</span><?php endif; ?><?= ork_monarchy_only_badge((int)($rec['MonarchyOnlyLevel'] ?? 0)) ?></td>
							<td style="white-space:nowrap" data-order="<?= !empty($rec['IsMaster']) ? 11 : max(0, (int)$rec['Rank']) ?>" data-ladder="<?= (array_key_exists('IsLadder', $rec) ? !empty($rec['IsLadder']) : (int)$rec['Rank'] > 0) ? '1' : '0' ?>" data-master="<?= !empty($rec['IsMaster']) ? '1' : '0' ?>">
								<?php if (!empty($rec['IsMaster'])): ?><span class="ladder-rank ladder-rank-master" title="Master award">M</span><?php elseif ((int)$rec['Rank'] > 0): ?><span class="ladder-rank" data-lvl="<?= min((int)$rec['Rank'], 10) ?>"><?= (int)$rec['Rank'] ?></span><?php else: ?>&mdash;<?php endif; ?>
								<?php if (!empty($rec['AlreadyHas'])): ?>
								<span class="pk-rec-has-tip"
									title="<?= (int)$rec['Rank'] > 0 && empty($rec['IsMaster']) ? 'Player is currently at rank ' . (int)$rec['CurrentRank'] . ' as of ' . htmlspecialchars($rec['CurrentRankDate'] ?? '') : 'Player already has this award (granted ' . htmlspecialchars($rec['CurrentRankDate'] ?? 'unknown date') . ')' ?>">
									<i class="fas fa-info-circle"></i>
								</span>
								<?php endif; ?>
							</td>
							<td>
									<?php if (!empty($rec['IsAnonymous']) && !($CallerIsOrkAdmin ?? false)): ?>
										<span style="color:#718096;font-style:italic">Anonymous</span>
									<?php elseif (!empty($rec['IsAnonymous']) && ($CallerIsOrkAdmin ?? false)): ?>
										<a href="<?= UIR ?>Player/profile/<?= (int)$rec['RecommendedById'] ?>"><?= htmlspecialchars((string)$rec['RecommendedByName']) ?></a>
										<span style="color:#a0aec0;font-size:11px">(anon)</span>
									<?php elseif (!empty($rec['RecommendedById'])): ?>
										<a href="<?= UIR ?>Player/profile/<?= (int)$rec['RecommendedById'] ?>"><?= htmlspecialchars($rec['RecommendedByName']) ?></a>
									<?php else: ?>&mdash;<?php endif; ?>
								</td>
							<?php /* data-order: DataTables sorts this column by the attribute, not the cell text.
							   The cell also holds the age badge, and the built-in 'date' sorter ran Date.parse()
							   over that markup, got NaN for every row and so never reordered anything. */ ?>
							<td data-order="<?= (int)strtotime((string)$rec['DateRecommended']) ?>"><?= htmlspecialchars($rec['DateRecommended']) ?>
<?php
$_d = (int)($rec['AgeDays'] ?? 0);
if ($_d < 1)        { $_al = 'today'; $_ac = 'kn-rec-age-green'; }
elseif ($_d < 30)   { $_al = $_d.'d'; $_ac = 'kn-rec-age-green'; }
elseif ($_d < 90)   { $_mo = round($_d/30); $_al = $_mo.'mo'; $_ac = 'kn-rec-age-yellow'; }
elseif ($_d < 180)  { $_mo = round($_d/30); $_al = $_mo.'mo'; $_ac = 'kn-rec-age-orange'; }
else                { $_y  = round($_d/365); $_al = $_y.'y+'; $_ac = 'kn-rec-age-red'; }
?><span class="kn-rec-age-badge <?= $_ac ?>"><?= $_al ?></span></td>
							<td class="pk-rec-notes">
<?php if (!empty($rec['Reason'])): ?>
							<span class="pk-rec-notes-short"><?= htmlspecialchars(mb_substr($rec['Reason'], 0, 50)) ?><?php if (mb_strlen($rec['Reason']) > 50): ?><span class="pk-rec-notes-ellipsis">&hellip; <button class="pk-rec-expand-btn" type="button">[&hellip;]</button></span><span class="pk-rec-notes-full" style="display:none"><?= htmlspecialchars(mb_substr($rec['Reason'], 50)) ?> <button class="pk-rec-expand-btn pk-rec-collapse-btn" type="button">[&laquo;]</button></span><?php endif; ?></span>
<?php else: ?>&mdash;<?php endif; ?>
								<?php if (!empty($rec['ViewerCanEditReason'])): ?>
								<button class="rs-edit-reason-btn" data-rec="<?= (int)$rec['RecommendationsId'] ?>" data-reason="<?= htmlspecialchars($rec['Reason'] ?? '', ENT_QUOTES) ?>" data-award="<?= htmlspecialchars($rec['AwardName'] ?? '', ENT_QUOTES) ?>" data-rstip="Edit your reason"><i class="fas fa-pen"></i></button>
								<?php endif; ?>
								<?php if (!empty($rec['Seconds']) && is_array($rec['Seconds'])): ?>
								<div class="rs-seconds">
									<?php foreach ($rec['Seconds'] as $sec): ?>
									<div class="rs-second"><i class="fas fa-thumbs-up" style="color:#48bb78;font-size:10px"></i><a class="rs-supporter" href="<?= UIR ?>Player/profile/<?= (int)$sec['SupporterMundaneId'] ?>"><?= htmlspecialchars($sec['SupporterName'] ?? '') ?></a><?php if (!empty($sec['Notes'])): $_sn = $sec['Notes']; ?><span class="rs-notes">&mdash; "<?php if (mb_strlen($_sn) > 50): ?><span class="pk-rec-notes-short"><?= htmlspecialchars(mb_substr($_sn, 0, 50)) ?><span class="pk-rec-notes-ellipsis">&hellip; <button class="pk-rec-expand-btn" type="button">[&hellip;]</button></span><span class="pk-rec-notes-full" style="display:none"><?= htmlspecialchars(mb_substr($_sn, 50)) ?> <button class="pk-rec-expand-btn pk-rec-collapse-btn" type="button">[&laquo;]</button></span></span><?php else: ?><?= htmlspecialchars($_sn) ?><?php endif; ?>"</span><?php endif; ?><?php $_canWithdrawSec = !empty($sec['IsMine']) || ($CanAdminPark ?? false); if (!empty($sec['IsMine']) || $_canWithdrawSec): ?> <span class="rs-second-actions"><?php if (!empty($sec['IsMine'])): ?><button class="rs-second-edit" data-sid="<?= (int)$sec['RecommendationSecondsId'] ?>" data-notes="<?= htmlspecialchars($sec['Notes'] ?? '', ENT_QUOTES) ?>" data-rstip="Edit your notes"><i class="fas fa-pen"></i></button><?php endif; ?><?php if ($_canWithdrawSec): ?><button class="rs-second-withdraw" data-sid="<?= (int)$sec['RecommendationSecondsId'] ?>" data-supporter="<?= htmlspecialchars($sec['SupporterName'] ?? '', ENT_QUOTES) ?>" data-rstip="<?= !empty($sec['IsMine']) ? 'Withdraw your second' : 'Remove this second' ?>"><i class="fas fa-times"></i></button><?php endif; ?></span><?php endif; ?></div>
									<?php endforeach; ?>
								</div>
								<?php endif; ?>
							</td>
							<?php if (!empty($IsLoggedIn)): ?>
							<td class="pk-rec-actions rs-tip-right" style="white-space:nowrap;text-align:right;width:1%">
								<?php if (!empty($rec['SecondsCount'])): $_sc = (int)$rec['SecondsCount']; ?>
								<span class="rs-seconds-badge" data-rstip="<?= $_sc ?> supporting <?= $_sc === 1 ? 'second' : 'seconds' ?>"><i class="fas fa-thumbs-up"></i><?= $_sc ?></span>
								<?php endif; ?>
								<?php if (!empty($rec['ViewerCanSecond'])): ?>
								<button class="rs-action-btn" data-rec="<?= (int)$rec['RecommendationsId'] ?>" data-award="<?= htmlspecialchars($rec['AwardName'] ?? '', ENT_QUOTES) ?>" data-recipient="<?= htmlspecialchars($rec['Persona'] ?? '', ENT_QUOTES) ?>" data-rstip="Second this recommendation and add your feedback."><i class="fas fa-plus"></i></button>
								<?php endif; ?>
							</td>
							<?php endif; ?>
						</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php endif; ?>
				<?php if (!empty($CanAdminPark)): ?>
				<div class="pk-deleted-recs" id="pk-deleted-recs" data-loaded="0">
					<button type="button" class="pk-deleted-recs-toggle" id="pk-deleted-recs-toggle" aria-expanded="false">
						<span class="pk-deleted-recs-caret">&#9654;</span>
						<span class="pk-deleted-recs-toggle-label">Show Granted &amp; Dismissed Recommendations</span>
						<span class="pk-deleted-recs-count" id="pk-deleted-recs-count" style="display:none">0</span>
					</button>
					<div class="pk-deleted-recs-body" id="pk-deleted-recs-body" style="display:none">
						<div class="pk-deleted-recs-loading" id="pk-deleted-recs-loading">Loading&hellip;</div>
						<div class="pk-deleted-recs-empty" id="pk-deleted-recs-empty" style="display:none">No granted or dismissed recommendations yet.</div>
						<div class="pk-deleted-recs-msg" role="alert" style="display:none"></div>
						<div class="pk-closed-filter" role="group" aria-label="Show" style="display:none">
							<button type="button" class="pk-closed-filter-btn pk-closed-filter-on" data-filter="all" aria-pressed="true">All <span class="pk-closed-filter-n" data-n="all"></span></button>
							<button type="button" class="pk-closed-filter-btn" data-filter="granted" aria-pressed="false">Granted <span class="pk-closed-filter-n" data-n="granted"></span></button>
							<button type="button" class="pk-closed-filter-btn" data-filter="dismissed" aria-pressed="false">Dismissed <span class="pk-closed-filter-n" data-n="dismissed"></span></button>
						</div>
						<div class="pk-deleted-recs-table-wrap" id="pk-deleted-recs-table-wrap" style="display:none">
							<table class="pk-deleted-recs-table">
								<thead>
									<tr>
										<th>Player</th>
										<th>Award</th>
										<th>Rank</th>
										<th>Notes</th>
										<th>Date Rec.</th>
										<th>Recommended By</th>
										<th>Status</th>
										<th>Closed</th>
										<th>Closed By</th>
										<th class="no-export"></th>
									</tr>
								</thead>
								<tbody id="pk-deleted-recs-tbody"></tbody>
							</table>
						</div>
					</div>
				</div>
				<?php endif; ?>
			</div>
			<?php endif; ?>

		</div><!-- /pk-tabs -->
	</div><!-- /pk-main -->

</div><!-- /pk-layout -->

<!-- =============================================
     JavaScript
     ============================================= -->
<script>
window.tnPseudoLadderInfo = <?= json_encode(is_array($PseudoLadderSiblings ?? null) ? $PseudoLadderSiblings : (object)[]) ?>;
var PkConfig = {
	uir:            '<?= UIR ?>',
	httpService:    '<?= HTTP_SERVICE ?>',
	parkId:         <?= (int)($park_id ?? 0) ?>,
	parkName:       <?= json_encode($park_name ?? '') ?>,
	kingdomId:      <?= (int)($kingdom_id ?? 0) ?>,
	canManage:      <?= !empty($CanManagePark) ? 'true' : 'false' ?>,
	canAdmin:       <?= !empty($CanAdminPark)  ? 'true' : 'false' ?>,
	loggedIn:       <?= !empty($IsLoggedIn) ? 'true' : 'false' ?>,
	viewerId:       <?= (int)($CurrentUserId ?? 0) ?>,
	calEvents:      <?= json_encode(array_values($pkCalEvents ?? []), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
	calParkDays:    <?= json_encode(array_values($pkCalParkDays ?? []), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
	preloadOfficers:<?= json_encode($PreloadOfficers ?? []) ?>,
	awardOptHTML:   <?= json_encode('<option value="">Select award...</option>' . ($AwardOptions ?? '')) ?>,
	officerOptHTML: <?= json_encode('<option value="">Select title...</option>' . ($OfficerOptions ?? '')) ?>,
	classes:         <?= json_encode(array_values($Classes         ?? []), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
	recentAttendees: <?= json_encode(array_values($RecentAttendees ?? []), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
	officerList:     <?= json_encode(!empty($CanAdminPark) ? array_map(function($o) {
		return ['OfficerRole' => $o['OfficerRole'], 'MundaneId' => (int)$o['MundaneId'], 'Persona' => $o['Persona']];
	}, $officerList) : [], JSON_HEX_TAG | JSON_HEX_AMP) ?>,
	duesPay: <?= json_encode($DuesPaySettings ?? ['Type' => 'None', 'Value' => '', 'Instructions' => ''], JSON_HEX_TAG | JSON_HEX_AMP) ?>,
	parkDetails: {
		url:         <?= json_encode($parkInfo['Url']         ?? '') ?>,
		address:     <?= json_encode($parkInfo['Address']     ?? '') ?>,
		city:        <?= json_encode($parkInfo['City']        ?? '') ?>,
		province:    <?= json_encode($parkInfo['Province']    ?? '') ?>,
		postalCode:  <?= json_encode($parkInfo['PostalCode']  ?? '') ?>,
		mapUrl:      <?= json_encode($parkInfo['MapUrl']      ?? '') ?>,
		description: <?= json_encode($description) ?>,
		directions:  <?= json_encode($directions) ?>,
	},
};
window.pkEventMapLocations  = <?= json_encode(array_values($pkEventMapLocations ?? []), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
window.pkEventMapNoLocCount = <?= (int)($pkEventMapNoLocCount ?? 0) ?>;
</script>
<script>
/* Hero Avg / Week + Avg / Month: the corner filter (officers only) refetches the two figures
   as In-Person / Online / All. */
(function () {
	var btns = document.querySelectorAll('.pk-stats-row .orn-avgf-btn');
	if (!btns.length || typeof window.ornAvgFilter !== 'function' || !PkConfig.parkId) return;
	var seq = 0;
	function fmt(n) {
		n = Number(n) || 0;
		return n > 0 ? n.toLocaleString('en-US', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) : '\u2014';
	}
	window.ornAvgFilter({
		buttons: btns,
		value: 'all',
		onChange: function (type) {
			var mine = ++seq;
			var wk = document.getElementById('pk-stat-avgwk');
			var mo = document.getElementById('pk-stat-avgmo');
			[wk, mo].forEach(function (n) { if (n) n.classList.add('pk-avg-loading'); });
			var qs = type !== 'all' ? '&AttendanceType=' + encodeURIComponent(type) : '';
			fetch(PkConfig.uir + 'Park/attendance_averages_json/' + PkConfig.parkId + qs)
				.then(function (r) { return r.json(); })
				.then(function (d) {
					if (mine !== seq) return;
					if (wk) wk.textContent = fmt(d.WeeklyAvg);
					if (mo) mo.textContent = fmt(d.MonthlyAvg);
				})
				.catch(function (err) { console.error('Park attendance_averages_json failed:', err); })
				.then(function () {
					if (mine !== seq) return;
					[wk, mo].forEach(function (n) { if (n) n.classList.remove('pk-avg-loading'); });
				});
		}
	});
})();
</script>
<script>
var PkBannerConfig = {
	uir:            '<?= UIR ?>',
	canManage:      <?= $pkCanManageBanner ? 'true' : 'false' ?>,
	entityId:       <?= (int)($parkInfo['ParkId'] ?? 0) ?>,
	hasBanner:      <?= $hasBanner ? 'true' : 'false' ?>,
	bannerShowLogo: <?= $bannerShowLogo ? 'true' : 'false' ?>,
	bannerVignette: <?= $bannerVignette ? 'true' : 'false' ?>,
	bannerOffsetX:  <?= (int)$bannerOffsetX ?>,
	bannerOffsetY:  <?= (int)$bannerOffsetY ?>,
	bannerUrl:      <?= json_encode($bannerUrl) ?>,
};
</script>
<?php if (!empty($CanAdminPark)): ?>
<div id="pk-award-overlay">
	<div class="pk-modal-box" style="width:560px;max-width:calc(100vw - 40px);">
		<div class="pk-modal-header">
			<div style="display:flex;align-items:center;gap:6px;min-width:0"><h3 class="pk-modal-title" id="pk-award-modal-title"><i class="fas fa-trophy" style="margin-right:8px;color:#2c5282"></i>Add Award</h3><button type="button" class="orkdoc-help-btn" data-tip="Learn more about Giving Awards in the ORK help library." aria-label="Learn more about Giving Awards in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('giving-awards')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></div>
			<button class="pk-modal-close-btn" id="pk-award-close-btn" aria-label="Close">&times;</button>
		</div>
		<div class="pk-modal-body" id="pk-award-modal-body">
			<div class="pk-award-success" id="pk-award-success" style="display:none">
				<i class="fas fa-check-circle"></i> Award saved!
			</div>
			<?php /* Not on the success banner's timer: the court note and the print run stay
			         put while the modal is open (revised.js pkDoSave / pkNotePrintable). */ ?>
			<div class="ork-award-court-note" id="pk-award-court-note" role="status" style="display:none"></div>
			<div class="ork-award-print-run" id="pk-award-print-run" style="display:none"></div>
			<div class="pk-form-error" id="pk-award-error"></div>

			<!-- Award Type Toggle -->
			<div class="pk-award-type-row">
				<button type="button" class="pk-award-type-btn pk-active" id="pk-award-type-awards">
					<i class="fas fa-medal" style="margin-right:5px"></i>Awards
				</button>
				<button type="button" class="pk-award-type-btn" id="pk-award-type-officers">
					<i class="fas fa-crown" style="margin-right:5px"></i>Officer Titles
				</button>
				<button type="button" class="pk-award-type-btn" id="pk-award-type-achievements">
					<i class="fas fa-star" style="margin-right:5px"></i>Achievement Titles
				</button>
				<button type="button" class="pk-award-type-btn" id="pk-award-type-associations">
					<i class="fas fa-handshake" style="margin-right:5px"></i>Associations
				</button>
			</div>

			<!-- Player search -->
			<div class="pk-acct-field">
				<label>Player <span style="color:#e53e3e">*</span></label>
				<input type="text" id="pk-award-player-text" placeholder="Search by persona..." autocomplete="off" />
				<input type="hidden" id="pk-award-player-id" value="" />
				<div class="pk-ac-results" id="pk-award-player-results"></div>
			</div>

			<!-- Award Select -->
			<div class="pk-acct-field">
				<label for="pk-award-select" id="pk-award-select-label">Award <span style="color:#e53e3e">*</span></label>
				<select id="pk-award-select" name="KingdomAwardId">
					<option value="">Select award...</option>
					<?= $AwardOptions ?>
				</select>
				<div class="pk-award-info-line" id="pk-award-info-line"></div>
			</div>

			<!-- Custom Award Name -->
			<div class="pk-acct-field" id="pk-award-custom-row" style="display:none">
				<label for="pk-award-custom-name" id="pk-award-custom-label">Custom Award Name</label>
				<input type="text" id="pk-award-custom-name" maxlength="64" placeholder="Enter custom award name..." />
			</div>

			<!-- Alias dropdown (shown only for "Custom Title") -->
			<div class="pk-acct-field" id="pk-award-alias-row" style="display:none">
				<label for="pk-award-alias">Alias of <span style="color:var(--ork-text-lighter);font-weight:400;font-size:11px">(optional)</span></label>
				<select name="AliasAwardId" id="pk-award-alias">
					<option value="0">— None —</option>
					<?php if (!empty($CustomTitleAliasOptions['Peerage'])): ?>
					<optgroup label="Peerage Ladder">
						<?php foreach ($CustomTitleAliasOptions['Peerage'] as $_opt): ?>
						<option value="<?= (int)$_opt['AwardId'] ?>"><?= htmlspecialchars($_opt['Name']) ?> (<?= htmlspecialchars($_opt['Peerage']) ?>)</option>
						<?php endforeach; ?>
					</optgroup>
					<?php endif; ?>
					<?php if (!empty($CustomTitleAliasOptions['Titles'])): ?>
					<optgroup label="Other Titles">
						<?php foreach ($CustomTitleAliasOptions['Titles'] as $_opt): ?>
						<option value="<?= (int)$_opt['AwardId'] ?>"><?= htmlspecialchars($_opt['Name']) ?></option>
						<?php endforeach; ?>
					</optgroup>
					<?php endif; ?>
				</select>
				<div style="font-size:11px;color:var(--ork-text-muted);margin-top:4px">Aliasing makes this title count as the selected core award for belt relationships and reports.</div>
			</div>

			<!-- Rank Picker -->
			<div class="pk-acct-field" id="pk-award-rank-row" style="display:none">
				<label><span id="pk-rank-label">Rank</span> <span id="pk-rank-hint" style="color:#a0aec0;font-weight:400;font-size:11px">— Select the rank that was given. Green ranks have already been awarded.</span></label>
				<?php /* `for` cannot point at a <div> — it is only valid on a labelable element,
				         so this bare <label> named nothing and the pill group had no accessible
				         name: a screen reader met a row of ten (twelve, on zodiac) unrelated toggle buttons. role="group" named
				         through aria-labelledby is the shape that works, with aria-describedby
				         carrying the hint. Same pattern as #sc-rank-pills in Scrollery_create.tpl.
				         The label text is split into its own span so the hint is a DESCRIPTION and
				         not swallowed into the group's NAME. */ ?>
				<div class="pk-rank-pills-wrap" id="pk-rank-pills" role="group"
				     aria-labelledby="pk-rank-label" aria-describedby="pk-rank-hint"></div>
				<input type="hidden" id="pk-award-rank-val" value="" />
			</div>

			<!-- Date -->
			<div class="pk-acct-field">
				<label for="pk-award-date">Date <span style="color:#e53e3e">*</span></label>
				<input type="date" id="pk-award-date" />
			</div>

			<!-- Given By -->
			<div class="pk-acct-field">
				<label>Given By <span style="color:#e53e3e">*</span></label>
				<?php if (!empty($PreloadOfficers)): ?>
				<div class="pk-officer-chips" id="pk-award-officer-chips">
					<?php foreach ($PreloadOfficers as $officer): ?>
					<button type="button" class="pk-officer-chip"
					        data-id="<?= (int)$officer['MundaneId'] ?>"
					        data-name="<?= htmlspecialchars($officer['Persona']) ?>">
						<?= htmlspecialchars($officer['Persona']) ?> <span>(<?= htmlspecialchars($officer['Role']) ?>)</span>
					</button>
					<?php endforeach; ?>
				</div>
				<?php endif; ?>
				<input type="text" id="pk-award-givenby-text" placeholder="Search by persona..." autocomplete="off" />
				<input type="hidden" id="pk-award-givenby-id" value="" />
				<div class="pk-ac-results" id="pk-award-givenby-results"></div>
				<div id="pk-award-givenby-note" style="display:none;margin-top:6px;padding:8px 12px;background:#ebf8ff;border:1px solid #bee3f8;border-radius:6px;color:#2b6cb0;font-size:12px;line-height:1.5;"><i class="fas fa-info-circle" style="margin-right:5px"></i>This should reflect the person granting the association. For example, if a Knight is taking a Squire, enter the Knight's name here.</div>
			</div>

			<!-- Given At -->
			<div class="pk-acct-field">
				<label>Given At <span style="color:#e53e3e">*</span></label>
				<input type="text" id="pk-award-givenat-text"
				       placeholder="Search park, kingdom, or event..."
				       autocomplete="off"
				       value="<?= htmlspecialchars($park_name ?? '') ?>" />
				<div class="pk-ac-results" id="pk-award-givenat-results"></div>
				<input type="hidden" id="pk-award-park-id" value="<?= (int)$park_id ?>" />
				<input type="hidden" id="pk-award-kingdom-id" value="<?= (int)($kingdom_id ?? 0) ?>" />
				<input type="hidden" id="pk-award-event-id" value="0" />
			</div>

			<!-- Note -->
			<div class="pk-acct-field">
				<label for="pk-award-note">Note <span style="color:#a0aec0;font-weight:400;font-size:11px">(optional)</span></label>
				<textarea id="pk-award-note" rows="3" maxlength="400" placeholder="What was this award given for?"></textarea>
				<span class="pk-char-count" id="pk-award-char-count">400 characters remaining</span>
			</div>
		</div>
		<div class="pk-modal-footer award-save-footer">
			<div class="award-save-heading">Save this award and&hellip;</div>
			<?php /* Scrollery: the last printable award granted in this sitting, as on the
			         profile's Add Award modal. Shown only when the server said THIS officer
			         may print it (X-Ork-Printable), so it is never a dead link. */ ?>
			<a href="#" id="pk-award-print-link" class="pn-award-print-icon" style="display:none"
			   target="_blank" rel="noopener"
			   data-tip="Print the scroll for the award you just granted"
			   aria-label="Print the scroll for the award you just granted">
				<i class="fas fa-print"></i>
			</a>
			<div class="award-save-grid">
				<button class="pk-btn pk-btn-secondary" id="pk-award-save-rank" disabled>
					<i class="fas fa-save"></i> Add Next Rank
				</button>
				<button class="pk-btn pk-btn-secondary" id="pk-award-save-same" disabled>
					<i class="fas fa-save"></i> Add More Awards
				</button>
				<button class="pk-btn pk-btn-secondary" id="pk-award-save-new" disabled>
					<i class="fas fa-save"></i> Go to New Player
				</button>
				<button class="pk-btn pk-btn-primary" id="pk-award-save-close" disabled>
					<i class="fas fa-save"></i> Save and Close
				</button>
			</div>
			<button class="pk-btn-ghost award-save-cancel" id="pk-award-cancel">Close Without Saving</button>
		</div>
	</div>
</div>

<?php endif; ?>

<?php if (!empty($CanManagePark)): ?>
<div id="pk-att-overlay">
	<div class="pk-modal-box">

		<div class="pk-modal-header" style="padding:12px 20px">
			<h3 class="pk-modal-title">
				<i class="fas fa-clipboard-list" style="margin-right:8px;color:#2b6cb0"></i>Enter Attendance
				<button type="button" class="orkdoc-help-btn" data-tip="Learn more about Recording Park Attendance in the ORK help library." aria-label="Learn more about Recording Park Attendance in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('park-attendance')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button>
			</h3>
			<button class="pk-modal-close-btn" id="pk-att-close-btn" aria-label="Close">&times;</button>
		</div>

		<div class="pk-modal-body" id="pk-att-body">

			<div class="pk-att-date-row">
				<button type="button" class="pk-att-date-display" id="pk-att-date-display" aria-haspopup="true" aria-expanded="false">
					<i class="fas fa-calendar-alt"></i>
					<span id="pk-att-date-label"></span>
				</button>
				<input type="hidden" id="pk-att-date">
				<span id="pk-att-online-switch"></span>
				<span class="orn-online-hint" id="pk-att-online-hint" style="display:none"></span>
			</div>
			<div class="pk-att-cal" id="pk-att-cal" style="display:none">
				<div class="pk-att-cal-hdr">
					<button type="button" class="pk-att-cal-nav" id="pk-att-cal-prev">&#8249;</button>
					<span class="pk-att-cal-month" id="pk-att-cal-month"></span>
					<button type="button" class="pk-att-cal-nav" id="pk-att-cal-next">&#8250;</button>
				</div>
				<div class="pk-att-cal-dow">
					<span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span>
				</div>
				<div class="pk-att-cal-days" id="pk-att-cal-days"></div>
				<div class="pk-att-cal-footer">
					<button type="button" class="pk-att-cal-today-btn" id="pk-att-cal-today">Today</button>
				</div>
			</div>

			<div id="pk-att-event-nudge" class="pk-att-event-nudge" style="display:none">
				<div class="pk-att-event-nudge-icon"><i class="fas fa-info-circle"></i></div>
				<div class="pk-att-event-nudge-body">
					<p class="pk-att-event-nudge-text">It looks like <strong id="pk-att-event-nudge-name"></strong> is currently happening. Would you like to capture attendance on that event instead? Using event attendance makes for better and more accurate reporting.</p>
					<a class="pk-att-event-nudge-btn" id="pk-att-event-nudge-link" href="#">Go To Event <i class="fas fa-arrow-right"></i></a>
				</div>
			</div>

			<div class="pk-att-feedback" id="pk-att-feedback" style="display:none"></div>

			<!-- Tab bar -->
			<div class="pk-att-tabs">
				<button class="pk-att-tab pk-att-tab-active" id="pk-att-tab-search" data-panel="pk-att-panel-search">
					<i class="fas fa-search"></i> Search
				</button>
				<button class="pk-att-tab" id="pk-att-tab-recent" data-panel="pk-att-panel-recent">
					<i class="fas fa-users"></i> Recent Park Attendees
				</button>
			<?php if (!empty($CanManagePark)): ?>
				<button class="pk-att-tab" id="pk-att-tab-link" data-panel="pk-att-panel-link">
					<i class="fas fa-link"></i> Sign-in Link
				</button>
			<?php endif; ?>
			</div>

			<!-- Search panel -->
			<div class="pk-att-tab-panel" id="pk-att-panel-search">
				<div class="pk-att-search-section-inner">
					<div class="pk-att-scope-btns">
						<button type="button" class="pk-att-scope-btn pk-att-scope-active" id="pk-att-scope-park">Park</button>
						<button type="button" class="pk-att-scope-btn" id="pk-att-scope-kingdom">Kingdom</button>
						<button type="button" class="pk-att-scope-btn" id="pk-att-scope-global">Global</button>
					</div>
					<div class="pk-att-search-row">
						<div class="pk-att-field pk-att-field-grow">
							<label>Player</label>
							<input type="text" id="pk-att-player-name" autocomplete="off">
							<input type="hidden" id="pk-att-player-id">
						</div>
						<div class="pk-att-field pk-att-field-class">
							<label>Class</label>
							<select id="pk-att-class-select">
								<option value="">— class —</option>
							</select>
						</div>
						<div class="pk-att-field pk-att-field-sm">
							<label>Credits</label>
							<input type="number" id="pk-att-search-credits" min="0.5" step="0.5" value="1">
						</div>
						<div class="pk-att-field pk-att-field-btn">
							<label>&nbsp;</label>
							<button class="pk-btn pk-btn-primary" id="pk-att-add-btn">
								<i class="fas fa-plus"></i> Add
							</button>
						</div>
					</div>
				</div>
			</div>

			<!-- Recent Attendees panel -->
			<div class="pk-att-tab-panel" id="pk-att-panel-recent" style="display:none">
				<table class="pk-att-qa-table">
					<thead><tr><th>Player</th><th>Class</th><th data-short="Cr.">Credits</th><th></th></tr></thead>
					<tbody id="pk-att-qa-tbody"></tbody>
				</table>
				<div class="pk-att-qa-empty" id="pk-att-qa-empty" style="display:none">
					No recent attendees in the last 90 days.
				</div>
			</div>

			<?php if (!empty($CanManagePark)): ?>
			<!-- Sign-in Link panel -->
			<div class="pk-att-tab-panel" id="pk-att-panel-link" style="display:none">
				<div class="pk-att-search-section-inner">
					<div class="pk-att-search-row">
						<div class="pk-att-field pk-att-field-sm">
							<label>Duration (hrs)</label>
							<input type="number" id="pk-att-link-hours" min="1" max="120" step="1" value="3">
						</div>
						<div class="pk-att-field pk-att-field-sm">
							<label>Credits</label>
							<input type="number" id="pk-att-link-credits" min="0.5" max="10" step="0.5" value="1">
						</div>
						<div class="pk-att-field pk-att-field-btn">
							<label>&nbsp;</label>
							<button class="pk-btn pk-btn-primary" id="pk-att-link-gen-btn">
								<i class="fas fa-link"></i> Generate
							</button>
						</div>
					</div>
					<div class="pk-att-link-online-row" id="pk-att-link-online-switch"></div>
					<div id="pk-att-link-result" style="display:none;margin-top:12px">
						<div class="pk-att-link-url-row" style="display:flex;gap:8px;align-items:center">
							<input type="text" id="pk-att-link-url" readonly
								style="flex:1;min-width:0;font-size:12px;padding:6px 8px;border:1px solid var(--ork-input-border);border-radius:4px;background:var(--ork-input-bg)">
							<button class="pk-btn pk-btn-secondary" id="pk-att-link-copy-btn" style="white-space:nowrap">
								<i class="fas fa-copy"></i> Copy
							</button>
							<button class="pk-btn pk-btn-secondary" id="pk-att-link-qr-btn" style="white-space:nowrap">
								<i class="fas fa-qrcode"></i> QR
							</button>
							<button class="pk-btn" id="pk-att-link-remove-btn" style="white-space:nowrap;background:#fed7d7;border:1px solid #fc8181;color:#c53030" title="Revoke this link so it can no longer be used">
								<i class="fas fa-times"></i> Revoke
							</button>
						</div>
						<div id="pk-att-link-expires" style="margin-top:6px;font-size:11px;color:#718096"></div>
					</div>
					<div style="margin-top:10px;font-size:11px;color:#718096">
						<i class="fas fa-info-circle"></i> Players log in and select their class to record attendance.
					</div>
					<!-- Active links (always visible — typically 0-3 at any time) -->
					<div id="pk-att-links-wrap" style="margin-top:14px;border-top:1px solid var(--ork-divider);padding-top:10px">
						<div style="font-size:12px;color:#4a5568;font-weight:600">
							Active Links <span id="pk-att-links-count" style="color:#a0aec0;font-weight:400"></span>
						</div>
						<div id="pk-att-links-body" style="margin-top:8px">
							<div id="pk-att-links-loading" style="font-size:12px;color:#a0aec0">Loading&hellip;</div>
							<div id="pk-att-links-empty" style="display:none;font-size:12px;color:#a0aec0">No active links.</div>
							<table id="pk-att-links-table" style="display:none;width:100%;border-collapse:collapse;font-size:12px">
								<thead><tr style="color:#718096;text-align:left">
									<th style="padding:4px 6px;font-weight:600">Expires</th>
									<th style="padding:4px 6px;font-weight:600">Cr.</th>
									<th style="padding:4px 6px"></th>
								</tr></thead>
								<tbody id="pk-att-links-tbody"></tbody>
							</table>
						</div>
					</div>
				</div>
			</div>
			<?php endif; ?>

			<!-- Entered today (always visible, shared by both tabs) -->
			<div class="pk-att-entered-section">
				<div class="pk-att-section-label">
					<?php // The ORK now loads Font Awesome 7, where fa-tasks is kept as an
					      // alias of fa-list-check, so this name still resolves. ?>
					<i class="fas fa-tasks" style="margin-right:6px;color:#a0aec0"></i>Attendance
					<span class="pk-att-entered-count" id="pk-att-entered-count"></span>
				</div>
				<div id="pk-att-entered-empty" class="pk-att-qa-empty">No entries yet for this date.</div>
				<table class="pk-att-entered-table" id="pk-att-entered-table" style="display:none">
					<thead><tr><th>Player</th><th>Class</th><th>Cr.</th><th></th></tr></thead>
					<tbody id="pk-att-entered-tbody"></tbody>
				</table>
			</div>



		</div><!-- /.pk-modal-body -->

		<div class="pk-modal-footer" style="justify-content:flex-end">
			<button class="pk-btn pk-btn-ghost" id="pk-att-done-btn">Done</button>
		</div>

	</div>
</div>

<!-- QR Code Modal -->
<div id="pk-qr-overlay" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.55);z-index:var(--z-modal-top);align-items:center;justify-content:center" onclick="if(event.target===this)pkCloseQrModal()">
	<div style="background:var(--ork-card-bg);border-radius:12px;padding:28px 28px 20px;box-shadow:0 8px 32px rgba(0,0,0,0.22);max-width:320px;width:calc(100vw - 40px);text-align:center">
		<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px">
			<span style="font-weight:700;font-size:15px;color:var(--ork-text,#2d3748)"><i class="fas fa-qrcode" style="margin-right:8px;color:var(--ork-link,#2b6cb0)"></i>Scan to Sign In</span>
			<button onclick="pkCloseQrModal()" style="background:none;border:none;font-size:20px;cursor:pointer;color:#a0aec0;line-height:1">&times;</button>
		</div>
		<img id="pk-qr-img" src="" alt="QR Code" style="width:220px;height:220px;border:1px solid var(--ork-border);border-radius:6px;display:block;margin:0 auto 14px">
		<div id="pk-qr-expires" style="font-size:11px;color:#718096;margin-bottom:14px"></div>
		<a id="pk-qr-download" href="" download="signin-qr.png" class="pk-btn pk-btn-secondary" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none;font-size:13px">
			<i class="fas fa-download"></i> Download PNG
		</a>
	</div>
</div>

<!-- Recommend Award Modal — outside CanManagePark block; any logged-in user can submit -->
</div><!-- /CanManagePark -->
<?php endif; ?>
<div id="pk-rec-overlay">
	<div class="pk-modal-box" style="width:520px;max-width:calc(100vw - 40px);">
		<div class="pk-modal-header">
			<h3 class="pk-modal-title"><i class="fas fa-star" style="margin-right:8px;color:#d69e2e"></i>Make a Recommendation <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Award Recommendations in the ORK help library." aria-label="Learn more about Award Recommendations in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('award-recommendations')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h3>
			<button class="pk-modal-close-btn" id="pk-rec-close-btn" aria-label="Close">&times;</button>
		</div>
		<div class="pk-modal-body">
			<div class="pk-form-error" id="pk-rec-error" style="display:none"></div>
			<div class="pk-award-success" id="pk-rec-success" style="display:none">
				<i class="fas fa-check-circle"></i> Recommendation submitted!
			</div>
			<div class="pk-acct-field">
				<label>Player <span style="color:#e53e3e">*</span></label>
				<input type="text" id="pk-rec-player-text" placeholder="Search by persona..." autocomplete="off" />
				<input type="hidden" id="pk-rec-player-id" value="" />
				<div class="pk-ac-results" id="pk-rec-player-results"></div>
			</div>
			<div class="pk-acct-field">
				<label for="pk-rec-award-select">Award <span style="color:#e53e3e">*</span></label>
				<select id="pk-rec-award-select">
					<option value="">Select award...</option>
					<?= $AwardOptions ?>
				</select>
				<div id="pk-rec-award-desc" class="pn-rec-award-desc" style="display:none"></div>
			</div>
			<div class="pk-acct-field" id="pk-rec-rank-row" style="display:none">
				<label><span id="pk-rec-rank-label">Rank</span> <span id="pk-rec-rank-hint" style="color:#a0aec0;font-weight:400;font-size:11px">(optional)</span></label>
				<?php /* `for` cannot point at a <div> — it is only valid on a labelable element,
				         so this bare <label> named nothing and the pill group had no accessible
				         name: a screen reader met a row of ten (twelve, on zodiac) unrelated toggle buttons. role="group" named
				         through aria-labelledby is the shape that works, with aria-describedby
				         carrying the hint. Same pattern as #sc-rank-pills in Scrollery_create.tpl.
				         The label text is split into its own span so the hint is a DESCRIPTION and
				         not swallowed into the group's NAME. */ ?>
				<div class="pk-rank-pills-wrap" id="pk-rec-rank-pills" role="group"
				     aria-labelledby="pk-rec-rank-label" aria-describedby="pk-rec-rank-hint"></div>
				<input type="hidden" id="pk-rec-rank-val" value="" />
			</div>
			<div class="pk-acct-field">
				<label for="pk-rec-reason">Reason <span style="color:#e53e3e">*</span></label>
				<input type="text" id="pk-rec-reason" maxlength="400" placeholder="Why should this player receive this award?" />
				<span class="pk-char-count" id="pk-rec-char-count">400 characters remaining</span>
			</div>
			<div class="pk-acct-field" style="margin-top:12px">
				<label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:normal">
					<input type="checkbox" id="pk-rec-anon" value="1" style="width:16px;height:16px;cursor:pointer">
					<span>Submit Anonymously</span>
				</label>
				<div style="font-size:11px;color:#718096;margin-top:3px;padding-left:24px">Your name will not be visible to others on this recommendation</div>
			</div>
			<?php if (!empty($CanMonarchyOnlyRec)): ?>
			<div class="pk-acct-field" style="margin-top:12px">
				<label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:normal">
					<input type="checkbox" id="pk-rec-monarchy" value="1" style="width:16px;height:16px;cursor:pointer">
					<span>Monarchy Only</span>
				</label>
				<div class="mo-check-hint">Only officers will see this recommendation; the player will not.</div>
			</div>
			<?php endif; ?>
		</div>
		<div class="pk-modal-footer">
			<button class="pk-btn-ghost" id="pk-rec-cancel">Cancel</button>
			<button class="pk-btn pk-btn-primary" id="pk-rec-submit" disabled>
				<i class="fas fa-paper-plane"></i> Submit Recommendation
			</button>
		</div>
	</div>
</div>

<?php if ($CanAdminPark ?? false): ?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>

<div class="pk-emod-overlay" id="pk-event-modal">
	<div class="pk-emod-box">
		<div class="pk-emod-header">
			<div style="display:flex;align-items:center;gap:6px;min-width:0"><h3 id="pk-emod-title" class="kn-bare-heading"><i class="fas fa-calendar-plus" style="margin-right:8px;color:#276749"></i>Create New Event</h3><button type="button" class="orkdoc-help-btn" data-tip="Learn more about Creating Events in the ORK help library." aria-label="Learn more about Creating Events in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('creating-events')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></div>
			<button class="pk-emod-close" onclick="pkCloseEventModal()">&times;</button>
		</div>
		<div class="pk-emod-body">

			<div class="pk-emod-typesel">
				<label class="pk-emod-typeopt">
					<input type="radio" name="pk-emod-type" value="event" checked>
					<span><i class="fas fa-flag"></i> Amtgard Event</span>
				</label>
				<label class="pk-emod-typeopt">
					<input type="radio" name="pk-emod-type" value="calendar-item">
					<span><i class="fas fa-calendar-day"></i> Calendar Item</span>
				</label>
			</div>

			<div class="pk-emod-field">
				<label class="pk-emod-label">Name <span style="color:#e53e3e">*</span></label>
				<input type="text" class="pk-emod-input" id="pk-event-name" autocomplete="off" placeholder="e.g. Summer Dragonmaster">
			</div>
			<div id="pk-emod-date-row" style="display:none;font-size:12px;color:var(--ork-alert-info-text,#2b6cb0);margin-top:8px;padding:5px 8px;background:var(--ork-alert-info-bg,#ebf8ff);border-radius:5px;border-left:3px solid var(--ork-alert-info-border,#90cdf4)">
				<i class="fas fa-calendar-alt" style="margin-right:5px"></i><span id="pk-emod-date-text"></span>
			</div>
			<!-- Copy from past event (collapsible, event-mode only) -->
			<div class="pk-cfe-wrap pk-emod-event-only" id="pk-cfe-wrap" style="margin-top:14px">
				<button type="button" class="pk-cfe-toggle" id="pk-cfe-toggle" onclick="pkCfeToggleExpander()" aria-expanded="false">
					<i class="fas fa-clone" style="margin-right:6px;color:#2b6cb0"></i>
					Copy from past event <span style="color:#a0aec0;font-weight:400">(optional)</span>
					<i class="fas fa-chevron-down pk-cfe-chev" id="pk-cfe-chev" style="margin-left:auto"></i>
				</button>
				<div class="pk-cfe-body" id="pk-cfe-body" style="display:none">
					<div class="pk-cfe-field" id="pk-cfe-picker-wrap">
						<label class="pk-emod-label">Source event <span style="color:#a0aec0;font-weight:400;text-transform:none;letter-spacing:0">(park-level)</span></label>
						<div class="kn-ac-wrap">
							<input type="text" class="pk-emod-input" id="pk-cfe-search" autocomplete="off" placeholder="Search past events…">
							<div class="kn-ac-results" id="pk-cfe-results"></div>
						</div>
						<input type="hidden" id="pk-cfe-source-id" value="">
						<input type="hidden" id="pk-cfe-source-start" value="">
						<input type="hidden" id="pk-cfe-source-end" value="">
					</div>
					<div class="pk-cfe-chip" id="pk-cfe-chip" style="display:none">
						<i class="fas fa-bookmark" style="margin-right:6px;color:#2b6cb0"></i>
						<span id="pk-cfe-chip-label"></span>
						<button type="button" class="pk-cfe-chip-clear" onclick="pkCfeClear()" aria-label="Clear source">&times;</button>
					</div>
					<div class="pk-cfe-detail" id="pk-cfe-detail" style="display:none">
						<div class="pk-emod-row" style="display:flex;gap:10px;margin-top:12px">
							<div class="pk-emod-field" style="flex:1">
								<label class="pk-emod-label">Start <span style="color:#e53e3e">*</span></label>
								<input type="text" class="pk-emod-input" id="pk-cfe-start" autocomplete="off" placeholder="Select start…">
							</div>
							<div class="pk-emod-field" style="flex:1">
								<label class="pk-emod-label">End <span style="color:#e53e3e">*</span></label>
								<input type="text" class="pk-emod-input" id="pk-cfe-end" autocomplete="off" placeholder="Select end…">
							</div>
						</div>
						<div class="pk-cfe-modules" style="margin-top:12px">
							<div class="pk-cfe-mod-title">What to copy</div>
							<label class="pk-cfe-mod-row pk-cfe-mod-all">
								<input type="checkbox" id="pk-cfe-mod-all" checked onchange="pkCfeToggleAll(this)">
								<span><strong>Select all</strong></span>
							</label>
							<label class="pk-cfe-mod-row">
								<input type="checkbox" class="pk-cfe-mod" id="pk-cfe-mod-details" checked onchange="pkCfeSyncAll()">
								<span>Event Details <span class="pk-cfe-mod-hint">description, address, fees, links</span></span>
							</label>
							<label class="pk-cfe-mod-row">
								<input type="checkbox" class="pk-cfe-mod" id="pk-cfe-mod-schedule" checked onchange="pkCfeSyncAll()">
								<span>Schedule</span>
							</label>
							<label class="pk-cfe-mod-row">
								<input type="checkbox" class="pk-cfe-mod" id="pk-cfe-mod-staff" checked onchange="pkCfeSyncAll()">
								<span>Staff <span class="pk-cfe-mod-hint">banned/deactivated people are skipped</span></span>
							</label>
							<label class="pk-cfe-mod-row">
								<input type="checkbox" class="pk-cfe-mod" id="pk-cfe-mod-feast" checked onchange="pkCfeSyncAll()">
								<span>Feast</span>
							</label>
							<label class="pk-cfe-mod-row">
								<input type="checkbox" class="pk-cfe-mod" id="pk-cfe-mod-banner" onchange="pkCfeSyncAll()">
								<span>Banner <span class="pk-cfe-mod-hint">image + framing config</span></span>
							</label>
						</div>
					</div>
				</div>
			</div>

						<p class="pk-emod-hint pk-emod-event-only" style="margin-top:8px">This event will be assigned to <strong><?= htmlspecialchars($park_name ?? '') ?></strong>. You'll set dates and details on the next page.</p>

			<!-- Calendar-item-only fields -->
			<div class="pk-emod-ci-only" style="display:none">
				<div class="pk-emod-field" style="margin-top:12px">
					<label class="pk-emod-check-label">
						<input type="checkbox" id="pk-ci-allday"> All day
					</label>
				</div>
				<div class="pk-emod-field" style="margin-top:6px">
					<label class="pk-emod-check-label" data-tip="Officer-only items are visible only to ORK admins and people serving as Monarch / Regent / PM / Champion of this kingdom or park.">
						<input type="checkbox" id="pk-ci-officer-only"> <i class="fas fa-shield-alt" style="margin:0 4px 0 2px;color:#805ad5"></i>Only Display to Officers
					</label>
				</div>
				<div class="pk-emod-field" style="margin-top:6px">
					<label class="pk-emod-check-label" data-tip="Locals-only items are visible only to ORK admins and to logged-in players whose home park (or kingdom, for kingdom-level items) matches.">
						<input type="checkbox" id="pk-ci-locals-only"> <i class="fas fa-map-marker-alt" style="margin:0 4px 0 2px;color:#0d9488"></i>Only Display to Local Park/Kingdom Players
					</label>
				</div>
				<div style="display:flex;gap:10px;margin-top:8px">
					<div class="pk-emod-field" style="flex:1">
						<label class="pk-emod-label">Start <span style="color:#e53e3e">*</span></label>
						<input type="text" class="pk-emod-input" id="pk-ci-start" autocomplete="off" placeholder="Select start…">
					</div>
					<div class="pk-emod-field" style="flex:1">
						<label class="pk-emod-label">End <span style="color:#e53e3e">*</span></label>
						<input type="text" class="pk-emod-input" id="pk-ci-end" autocomplete="off" placeholder="Select end…">
					</div>
				</div>
				<div class="pk-emod-field" style="margin-top:10px">
					<label class="pk-emod-label">Color</label>
					<div class="ci-swatches" id="pk-ci-swatches">
						<button type="button" class="ci-swatch" data-color="#64748b" style="background:#64748b" title="Slate"></button>
						<button type="button" class="ci-swatch" data-color="#3b82f6" style="background:#3b82f6" title="Blue"></button>
						<button type="button" class="ci-swatch" data-color="#8b5cf6" style="background:#8b5cf6" title="Purple"></button>
						<button type="button" class="ci-swatch" data-color="#06b6d4" style="background:#06b6d4" title="Cyan"></button>
						<button type="button" class="ci-swatch" data-color="#22a06b" style="background:#22a06b" title="Green"></button>
						<button type="button" class="ci-swatch" data-color="#eab308" style="background:#eab308" title="Amber"></button>
						<button type="button" class="ci-swatch" data-color="#f97316" style="background:#f97316" title="Orange"></button>
						<button type="button" class="ci-swatch" data-color="#e11d48" style="background:#e11d48" title="Rose"></button>
					</div>
					<input type="hidden" id="pk-ci-color" value="#64748b">
				</div>
				<div class="pk-emod-field" style="margin-top:10px">
					<label class="pk-emod-label">Description</label>
					<textarea class="pk-emod-input" id="pk-ci-description" rows="3" placeholder="Optional details…"></textarea>
				</div>
				<div class="pk-emod-ci-note">
					<i class="fas fa-info-circle" style="margin-right:6px"></i>
					Calendar Items are lightweight. They do <strong>not</strong> support RSVPs, sign-ins, schedules, attendance, heraldry, pricing, or event authorization lists. Use an Amtgard Event for those.
				</div>
			</div>

			<div class="pk-emod-feedback" id="pk-emod-feedback" style="display:none"></div>
		</div>
		<div class="pk-emod-footer">
			<button class="pk-emod-btn-cancel" onclick="pkCloseEventModal()">Cancel</button>
			<button class="pk-emod-btn-cancel pk-emod-draft-btn" id="pk-emod-draft-btn" onclick="pkCreateEvent('draft')" disabled style="display:none;font-size:12px;">
				<i class="fas fa-eye-slash"></i> Save as Draft
			</button>
			<button class="pk-emod-btn-go" id="pk-emod-go-btn" onclick="pkCreateEvent()" disabled>
				<span id="pk-emod-go-label">Create Event</span> <i class="fas fa-arrow-right"></i>
			</button>
		</div>
	</div>
</div>

<?php endif; ?>

<!-- Event Preview Overlay (calendar quick-look) -->
<div class="evpv-overlay" id="evpv-overlay">
	<div class="evpv-box">
		<div class="evpv-header">
			<div class="evpv-header-meta">
				<span class="evpv-kind-pill" id="evpv-kind-pill"><i class="fas fa-flag"></i> <span id="evpv-kind-label">Amtgard Event</span></span>
				<span class="kn-draft-pill" id="evpv-draft-pill" style="display:none">DRAFT</span>
				<span class="ev-off-pill" id="evpv-off-pill" style="display:none"></span>
			</div>
			<button class="evpv-close" onclick="evpvClose()" aria-label="Close">&times;</button>
		</div>
		<div class="evpv-body">
			<div class="evpv-hero">
				<img class="evpv-heraldry" id="evpv-heraldry" alt="" loading="lazy">
				<div class="evpv-hero-text">
					<a class="evpv-name" id="evpv-name" href="#"></a>
					<div class="evpv-meta-row">
						<span class="evpv-meta-date"><i class="far fa-calendar-alt"></i> <span id="evpv-date"></span></span>
					</div>
					<div class="evpv-meta-row">
						<span class="evpv-meta-time" id="evpv-time-row"><i class="far fa-clock"></i> <span id="evpv-time"></span></span>
						<span class="evpv-meta-park" id="evpv-park-row" style="display:none"><i class="fas fa-tree"></i> <span id="evpv-park"></span></span>
					</div>
				</div>
			</div>
			<div class="evpv-description" id="evpv-description" style="display:none"></div>
			<div class="evpv-rsvp-row">
				<span class="kn-rsvp-wrap" id="evpv-rsvp"></span>
			</div>
		</div>
		<div class="evpv-footer">
			<button class="kn-emod-btn-cancel" onclick="evpvClose()">Close</button>
			<a class="evpv-cta" id="evpv-cta" href="#"><i class="fas fa-arrow-right"></i> See Full Details</a>
		</div>
	</div>
</div>

<!-- Calendar Item Detail Overlay (read/edit/delete) — available to all viewers -->
<div class="pk-ci-overlay" id="pk-ci-overlay">
	<div class="pk-ci-box">
		<div class="pk-ci-header">
			<h3><i class="fas fa-calendar-day" style="margin-right:8px;color:#64748b"></i>Calendar Item</h3>
			<button class="pk-emod-close" onclick="pkCloseCalendarItemOverlay()">&times;</button>
		</div>
		<div class="pk-ci-body">
			<div class="pk-ci-name" id="pk-ci-view-name"></div>
			<div class="pk-ci-meta">
				<i class="fas fa-clock" style="margin-right:6px;color:#a0aec0"></i>
				<span id="pk-ci-view-when"></span>
			</div>
			<div class="pk-ci-scope" id="pk-ci-view-scope"></div>
			<div class="pk-ci-description" id="pk-ci-view-desc"></div>
		</div>
		<div class="pk-ci-footer">
			<button class="pk-emod-btn-cancel" onclick="pkCloseCalendarItemOverlay()">Close</button>
			<button class="pk-emod-btn-cancel" id="pk-ci-edit-btn" style="display:none" onclick="pkEditCalendarItem()">
				<i class="fas fa-pencil-alt"></i> Edit
			</button>
			<button class="pk-emod-btn-cancel" id="pk-ci-delete-btn" style="display:none;color:#c53030;border-color:#fc8181" onclick="pkDeleteCalendarItem()">
				<i class="fas fa-trash"></i> Delete
			</button>
		</div>
	</div>
</div>

<?php if ($CanAdminPark ?? false): ?>
<!-- Add Player Modal -->
<div id="pk-addplayer-overlay">
	<div class="pk-modal-box" style="width:560px;max-width:calc(100vw - 40px);">
		<div class="pk-modal-header">
			<h3 class="pk-modal-title"><i class="fas fa-user-plus" style="margin-right:8px;color:#276749"></i>Create Player</h3>
			<button class="pk-modal-close-btn" id="pk-addplayer-close-btn" aria-label="Close">&times;</button>
		</div>
		<div class="pk-modal-body">
			<div id="pk-addplayer-feedback" class="plr-feedback" style="display:none"></div>
			<div class="plr-field-row">
				<div class="plr-field plr-field-grow">
					<label>Persona <span class="plr-req">*</span></label>
					<input type="text" id="pk-addplayer-persona" placeholder="In-game name">
				</div>
			</div>
			<div class="plr-field-row">
				<div class="plr-field">
					<label>First Name</label>
					<input type="text" id="pk-addplayer-given" placeholder="Given name">
				</div>
				<div class="plr-field">
					<label>Last Name</label>
					<input type="text" id="pk-addplayer-surname" placeholder="Surname">
				</div>
			</div>
			<div class="plr-field-row">
				<div class="plr-field plr-field-grow">
					<label>Email</label>
					<input type="email" id="pk-addplayer-email" placeholder="email@example.com">
					<div id="pk-addplayer-email-suggestion" class="esc-suggestion" role="alert">
						<i class="fas fa-magic"></i>
						<span class="esc-suggestion-text">Did you mean <strong></strong>?</span>
						<button type="button" class="esc-suggestion-use">Use it</button>
						<button type="button" class="esc-suggestion-dismiss" aria-label="Dismiss">&times;</button>
					</div>
				</div>
			</div>
			<div class="plr-field-row">
				<div class="plr-field">
					<label>Username <span class="plr-req">*</span></label>
					<input type="text" id="pk-addplayer-username" placeholder="min. 4 characters" autocomplete="new-password">
					<div class="plr-field-hint" id="pk-addplayer-username-status" style="display:none;font-size:12px;margin-top:4px"></div>
				</div>
				<div class="plr-field">
					<label>Password</label>
					<input type="password" id="pk-addplayer-password" placeholder="optional" autocomplete="new-password">
				</div>
			</div>
			<?php if (!empty($RecruitmentSourceField)): ?>
			<?php include_once __DIR__ . '/_recruitment_source_select.tpl'; ?>
			<div class="plr-field-row">
				<?= ork_recruitment_source_select($RecruitmentSourceField, ['id' => 'pk-addplayer-recruitment', 'wrap_class' => 'plr-field plr-field-grow']) ?>
			</div>
			<?php endif; ?>
			<div class="plr-field-row">
				<div class="plr-field">
					<label>Restrict Mundane Name Visibility</label>
					<div class="plr-radio-row">
						<label class="plr-radio"><input type="radio" name="pk-addplayer-restricted" value="0" checked> No</label>
						<label class="plr-radio"><input type="radio" name="pk-addplayer-restricted" value="1"> Yes</label>
					</div>
					<small style="display:block;color:var(--ork-text-muted);margin-top:4px">Hides the player's real name from searches and public displays. Use for members who prefer their mundane identity kept private.</small>
				</div>
				<div class="plr-field">
					<label>Waivered</label>
					<div class="plr-radio-row">
						<label class="plr-radio"><input type="radio" name="pk-addplayer-waivered" value="0" checked> No</label>
						<label class="plr-radio"><input type="radio" name="pk-addplayer-waivered" value="1"> Yes</label>
					</div>
				</div>
			</div>
			<div class="plr-field-row" id="pk-addplayer-waiver-row" style="display:none">
				<div class="plr-field plr-field-grow">
					<label>Waiver File <span class="plr-hint">(PDF, PNG, JPG, or GIF)</span></label>
					<input type="file" id="pk-addplayer-waiver" accept=".pdf,image/png,image/jpeg,image/gif">
				</div>
			</div>
		</div>
		<div class="pk-modal-footer" style="justify-content:flex-end;gap:8px;">
			<button class="pk-btn pk-btn-secondary pk-selfreg-trigger" id="pk-selfreg-btn" onclick="pkOpenSelfRegModal()" style="margin-right:auto;">
				<i class="fas fa-qrcode"></i> Self Registration
			</button>
			<button class="pk-btn pk-btn-ghost" id="pk-addplayer-cancel">Cancel</button>
			<button class="pk-btn pk-btn-primary" id="pk-addplayer-submit">
				<i class="fas fa-user-plus"></i> Create Player
			</button>
		</div>
	</div>
</div>
<?php endif; ?>

<style>
/* ---- Instant tooltip (data-tip) ---- */
[data-tip] { position: relative; }
[data-tip]::before, [data-tip]::after {
	position: absolute; left: 50%; bottom: 100%; pointer-events: none;
	opacity: 0; transition: opacity 0.08s;
}
[data-tip]::after {
	content: attr(data-tip); transform: translateX(-50%) translateY(-4px);
	background: #2d3748; color: #fff; font-size: 11px; font-weight: 500;
	padding: 4px 9px; border-radius: 4px; white-space: nowrap; z-index: 900;
}
[data-tip]::before {
	content: ''; transform: translateX(-50%); margin-bottom: -4px;
	border: 5px solid transparent; border-top-color: #2d3748; z-index: 901;
}
[data-tip]:hover::before, [data-tip]:hover::after { opacity: 1; }

/* ---- Copy-link icon ---- */
.pk-copy-link {
	display: inline-flex; align-items: center; justify-content: center;
	margin-left: 5px; font-size: 11px; color: #a0aec0;
	cursor: pointer; opacity: 0; transition: opacity 0.15s;
	position: relative;
}
tr:hover .pk-copy-link { opacity: 1; }
.pk-copy-link:hover { color: #4299e1; }
.pk-copy-link.pk-copied::after {
	content: 'Copied!' !important; position: absolute; bottom: 100%; left: 50%;
	transform: translateX(-50%); background: #2d3748; color: #fff;
	font-size: 11px; padding: 3px 8px; border-radius: 4px; white-space: nowrap;
	pointer-events: none; opacity: 1; animation: pkCopiedFade 1.4s forwards;
}
@keyframes pkCopiedFade {
	0%,70% { opacity: 1; } 100% { opacity: 0; }
}
</style>

<?php if ($CanAdminPark ?? false): ?>
<!-- Self-Registration QR Modal -->
<style>
/* ---- Self-Registration QR Modal ---- */
#pk-selfreg-overlay {
	position: fixed; inset: 0;
	background: rgba(0,0,0,0.5);
	display: flex; align-items: center; justify-content: center;
	z-index: var(--z-modal);
	opacity: 0; pointer-events: none; visibility: hidden;
	transition: opacity 0.2s, visibility 0s 0.2s;
}
#pk-selfreg-overlay.pk-selfreg-open {
	opacity: 1; pointer-events: auto; visibility: visible;
	transition: opacity 0.2s, visibility 0s 0s;
}
#pk-selfreg-overlay .pk-modal-box {
	background: var(--ork-card-bg); border-radius: 12px;
	box-shadow: 0 20px 60px rgba(0,0,0,0.3);
	max-height: 90vh; max-height: 90dvh; display: flex; flex-direction: column;
}
#pk-selfreg-overlay .pk-modal-header {
	display: flex; align-items: center; justify-content: space-between;
	padding: 16px 20px; border-bottom: 1px solid var(--ork-divider); flex-shrink: 0;
}
#pk-selfreg-overlay .pk-modal-title {
	background: transparent; border: none; padding: 0; border-radius: 0; text-shadow: none;
}
#pk-selfreg-overlay .pk-modal-close-btn {
	background: none; border: none; font-size: 22px; color: #a0aec0;
	cursor: pointer; line-height: 1; padding: 0 4px;
}
#pk-selfreg-overlay .pk-modal-close-btn:hover { color: #4a5568; }
#pk-selfreg-overlay .pk-modal-body {
	padding: 20px; overflow-y: auto; flex: 1;
}
#pk-selfreg-overlay .pk-modal-footer {
	padding: 14px 20px; border-top: 1px solid var(--ork-divider);
	display: flex; align-items: center; flex-shrink: 0;
}

/* Warning banner */
.pk-selfreg-warning {
	background: #fffbeb;
	border: 1px solid #f6e05e;
	color: #744210;
	border-radius: 8px;
	padding: 10px 14px;
	font-size: 13px;
	margin-bottom: 20px;
	text-align: left;
	line-height: 1.5;
}
.pk-selfreg-warning i {
	color: #d69e2e;
	margin-right: 6px;
}
.pk-selfreg-note {
	background: #ebf8ff;
	border: 1px solid #90cdf4;
	color: #2a4365;
	border-radius: 8px;
	padding: 10px 14px;
	font-size: 13px;
	margin-bottom: 20px;
	text-align: left;
	line-height: 1.5;
}
.pk-selfreg-note i {
	color: #3182ce;
	margin-right: 6px;
}

/* QR container + anti-copy shield */
#pk-selfreg-qr-wrap {
	position: relative;
	display: inline-block;
	margin: 0 auto 16px;
	background: #fff;
	padding: 10px;
	border-radius: 6px;
}
.pk-selfreg-qr-container {
	user-select: none;
	pointer-events: none;
	-webkit-user-select: none;
}
.pk-selfreg-qr-container canvas,
.pk-selfreg-qr-container img {
	display: block;
	margin: 0 auto;
}
.pk-selfreg-qr-shield {
	position: absolute; inset: 0;
	z-index: 2;
	background: transparent;
	cursor: default;
}

/* A18: Expired badge overlay */
.pk-selfreg-expired-badge {
	position: absolute;
	top: 50%; left: 50%;
	transform: translate(-50%, -50%);
	background: rgba(255,255,255,0.85);
	backdrop-filter: blur(4px);
	-webkit-backdrop-filter: blur(4px);
	color: #c53030;
	font-size: 20px;
	font-weight: 700;
	padding: 12px 28px;
	border-radius: 8px;
	z-index: 3;
	display: none;
}

/* Timer */
.pk-selfreg-timer-row {
	font-size: 18px;
	font-weight: 600;
	color: #2d3748;
	margin: 12px 0 8px;
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 8px;
}
.pk-selfreg-timer-row i {
	color: #a0aec0;
	font-size: 14px;
}
.pk-selfreg-timer-expired {
	color: #c53030;
}

/* Regenerate button */
#pk-selfreg-regen-btn {
	margin-top: 8px;
}
</style>
<div id="pk-selfreg-overlay">
	<div class="pk-modal-box" style="width:420px;max-width:calc(100vw - 40px);">
		<div class="pk-modal-header">
			<h3 class="pk-modal-title"><i class="fas fa-qrcode" style="margin-right:8px;color:#2c5282"></i>Self Registration</h3>
			<button class="pk-modal-close-btn" id="pk-selfreg-close-btn" aria-label="Close">&times;</button>
		</div>
		<div class="pk-modal-body" style="text-align:center;">
			<div id="pk-selfreg-feedback" class="plr-feedback" style="display:none" aria-live="polite" role="status"></div>
			<div class="pk-selfreg-warning">
				<i class="fas fa-exclamation-triangle"></i>
				Do not distribute this self-registration QR code. This is designed to be used for in-person registration only.
			</div>
			<div class="pk-selfreg-note">
				<i class="fas fa-info-circle"></i>
				The new player will be assigned a Color credit for today to ensure they show in Active Player lists, but you can change this to any other class at a later time.
			</div>
			<div id="pk-selfreg-qr-wrap">
				<div id="pk-selfreg-qr" class="pk-selfreg-qr-container"></div>
				<div class="pk-selfreg-qr-shield" id="pk-selfreg-shield"></div>
				<div class="pk-selfreg-expired-badge" id="pk-selfreg-expired-badge">Expired</div>
			</div>
			<div class="pk-selfreg-timer-row" aria-live="polite">
				<i class="fas fa-clock"></i>
				<span id="pk-selfreg-timer">--:--</span>
			</div>
			<button class="pk-btn pk-btn-primary" id="pk-selfreg-regen-btn" style="display:none;">
				<i class="fas fa-sync-alt"></i> Regenerate
			</button>
		</div>
		<div class="pk-modal-footer" style="justify-content:center;">
			<button class="pk-btn pk-btn-ghost" id="pk-selfreg-cancel">Close</button>
		</div>
	</div>
</div>
<?php endif; ?>

<!-- =============================================
     Parknew: Edit Officers Modal
     ============================================= -->
<?php if (!empty($CanAdminPark)): ?>
<div id="pk-editoff-overlay">
	<div class="pk-modal-box" style="width:520px;max-width:calc(100vw - 40px);">
		<div class="pk-modal-header">
			<h3 class="pk-modal-title"><i class="fas fa-crown" style="margin-right:8px;color:#2c5282"></i>Edit Officers</h3>
			<button class="pk-modal-close-btn" id="pk-editoff-close-btn" aria-label="Close">&times;</button>
		</div>
		<div class="pk-modal-body">
			<div id="pk-editoff-feedback" class="pk-editoff-feedback" style="display:none"></div>
			<p class="pk-editoff-hint">Search for a player to assign to each role; picking someone for an occupied role replaces the current officer when you save, so there is no need to vacate first. <strong>Vacate</strong> empties the role immediately and ends that officer's access, including your own if it is your role.</p>
			<div id="pk-editoff-rows"></div>
		</div>
		<div class="pk-modal-footer">
			<button class="pk-btn pk-btn-ghost" id="pk-editoff-cancel">Cancel</button>
			<button class="pk-btn pk-btn-primary" id="pk-editoff-submit"><i class="fas fa-save"></i> Save Officers</button>
		</div>
	</div>
</div>

<!-- =============================================
     Parknew: Add Park Day Modal
     ============================================= -->
<div id="pk-addday-overlay">
	<div class="pk-modal-box" style="width:540px;max-width:calc(100vw - 40px);">
		<div class="pk-modal-header">
			<h3 class="pk-modal-title" id="pk-addday-title"><i class="fas fa-calendar-plus" style="margin-right:8px;color:#2c5282" id="pk-addday-title-icon"></i><span id="pk-addday-title-text">Add Park Day</span></h3>
			<button class="pk-modal-close-btn" id="pk-addday-close-btn" aria-label="Close">&times;</button>
		</div>
		<div class="pk-modal-body">
			<div id="pk-addday-feedback" class="pk-addday-feedback" style="display:none"></div>
				<input type="hidden" id="pk-addday-id" value="0" />

			<div class="pk-addday-field">
				<label>Purpose</label>
				<div class="pk-seg-group">
					<button type="button" class="pk-seg-btn pk-seg-active" data-group="purpose" data-val="park-day">Park Day</button>
					<button type="button" class="pk-seg-btn" data-group="purpose" data-val="fighter-practice">Fighter Practice</button>
					<button type="button" class="pk-seg-btn" data-group="purpose" data-val="arts-day">A&amp;S Day</button>
					<button type="button" class="pk-seg-btn" data-group="purpose" data-val="other">Other</button>
				</div>
				<input type="hidden" id="pk-addday-purpose" value="park-day" />
			</div>

			<div class="pk-addday-field">
				<label>Recurrence</label>
				<div class="pk-seg-group">
					<button type="button" class="pk-seg-btn pk-seg-active" data-group="recurrence" data-val="weekly">Weekly</button>
					<button type="button" class="pk-seg-btn" data-group="recurrence" data-val="every-x-weeks">Every X Weeks</button>
					<button type="button" class="pk-seg-btn" data-group="recurrence" data-val="week-of-month">Week of Month</button>
					<button type="button" class="pk-seg-btn" data-group="recurrence" data-val="monthly">Monthly</button>
				</div>
				<input type="hidden" id="pk-addday-recurrence" value="weekly" />
			</div>

			<div class="pk-addday-field" id="pk-addday-interval-row" style="display:none">
				<label for="pk-addday-interval">Interval</label>
				<select id="pk-addday-interval">
					<option value="2">Every 2 weeks (biweekly)</option>
					<option value="3">Every 3 weeks</option>
					<option value="4">Every 4 weeks</option>
				</select>
			</div>

			<div class="pk-addday-field" id="pk-addday-startdate-row" style="display:none">
				<label for="pk-addday-startdate">Start Date <span style="color:#e53e3e">*</span> <span style="color:#a0aec0;font-weight:400;font-size:11px">(first occurrence — sets the cadence)</span></label>
				<input type="date" id="pk-addday-startdate" />
			</div>

			<div class="pk-addday-field" id="pk-addday-weekday-row">
				<label for="pk-addday-weekday">Day of Week</label>
				<select id="pk-addday-weekday">
					<option value="Monday">Monday</option>
					<option value="Tuesday">Tuesday</option>
					<option value="Wednesday">Wednesday</option>
					<option value="Thursday">Thursday</option>
					<option value="Friday">Friday</option>
					<option value="Saturday">Saturday</option>
					<option value="Sunday">Sunday</option>
				</select>
			</div>

			<div class="pk-addday-field" id="pk-addday-weekof-row" style="display:none">
				<label for="pk-addday-weekof">Week of Month</label>
				<select id="pk-addday-weekof">
					<option value="1">1st</option>
					<option value="2">2nd</option>
					<option value="3">3rd</option>
					<option value="4">4th</option>
					<option value="5">5th</option>
				</select>
			</div>

			<div class="pk-addday-field" id="pk-addday-monthday-row" style="display:none">
				<label for="pk-addday-monthday">Day of Month</label>
				<select id="pk-addday-monthday">
					<option value="1">1</option>
					<option value="2">2</option>
					<option value="3">3</option>
					<option value="4">4</option>
					<option value="5">5</option>
					<option value="6">6</option>
					<option value="7">7</option>
					<option value="8">8</option>
					<option value="9">9</option>
					<option value="10">10</option>
					<option value="11">11</option>
					<option value="12">12</option>
					<option value="13">13</option>
					<option value="14">14</option>
					<option value="15">15</option>
					<option value="16">16</option>
					<option value="17">17</option>
					<option value="18">18</option>
					<option value="19">19</option>
					<option value="20">20</option>
					<option value="21">21</option>
					<option value="22">22</option>
					<option value="23">23</option>
					<option value="24">24</option>
					<option value="25">25</option>
					<option value="26">26</option>
					<option value="27">27</option>
					<option value="28">28</option>
					<option value="29">29</option>
					<option value="30">30</option>
					<option value="31">31</option>
				</select>
			</div>

			<div class="pk-addday-field">
				<label for="pk-addday-time">Time <span style="color:#e53e3e">*</span></label>
				<input type="time" id="pk-addday-time" />
			</div>

			<div class="pk-addday-field">
				<label for="pk-addday-desc">Description <span style="color:#a0aec0;font-weight:400;font-size:11px">(optional)</span></label>
				<input type="text" id="pk-addday-desc" maxlength="200" placeholder="e.g. Amtgard, practice, etc." />
			</div>

			<div class="pk-addday-field">
				<label>Location</label>
				<div class="pk-addday-loc-radio">
					<label><input type="radio" name="pk-addday-altloc" value="0" checked /> Use Park's Location</label>
					<label><input type="radio" name="pk-addday-altloc" value="1" /> Alternate Location</label>
					<label><input type="radio" name="pk-addday-altloc" value="online" id="pk-addday-online-radio" /> <i class="fas fa-wifi" style="margin-right:3px;color:#0891b2"></i> Online / Virtual</label>
				</div>
			</div>

			<div id="pk-addday-altloc-block" style="display:none">
				<div class="pk-addday-field">
					<label for="pk-addday-address">Address</label>
					<input type="text" id="pk-addday-address" maxlength="100" />
				</div>
				<div class="pk-addday-field-row">
					<div class="pk-addday-field">
						<label for="pk-addday-city">City</label>
						<input type="text" id="pk-addday-city" maxlength="60" />
					</div>
					<div class="pk-addday-field">
						<label for="pk-addday-province">State / Province</label>
						<input type="text" id="pk-addday-province" maxlength="40" />
					</div>
					<div class="pk-addday-field pk-addday-field-sm">
						<label for="pk-addday-postal">Postal Code</label>
						<input type="text" id="pk-addday-postal" maxlength="12" />
					</div>
				</div>
			</div>

		<div id="pk-addday-delete-section" style="display:none;border-top:1px solid var(--ork-divider);margin-top:16px;padding-top:16px;">
				<button class="pk-btn pk-btn-danger" id="pk-addday-delete" type="button" style="width:100%"><i class="fas fa-trash-alt"></i> Delete Park Day</button>
			</div>

		</div>
		<div class="pk-modal-footer">
			<button class="pk-btn pk-btn-ghost" id="pk-addday-cancel">Cancel</button>
			<button class="pk-btn pk-btn-primary" id="pk-addday-submit"><i class="fas fa-calendar-plus" id="pk-addday-submit-icon"></i> <span id="pk-addday-submit-text">Add Park Day</span></button>
		</div>
	</div>
</div>
<?php endif; ?>

<?php if (!empty($CanAdminPark)): ?>
<!-- Heraldry Upload Modal -->
<div id="pk-heraldry-overlay">
	<div class="pk-modal-box" style="width:420px;max-width:calc(100vw - 40px)">
		<div class="pk-modal-header">
			<h3 class="pk-modal-title"><i class="fas fa-camera" style="margin-right:8px;color:#2c5282"></i>Change Heraldry</h3>
			<button class="pk-modal-close-btn" id="pk-heraldry-close-btn" aria-label="Close">&times;</button>
		</div>
		<!-- Step: select -->
		<div class="pk-modal-body" id="pk-heraldry-step-select">
			<label class="pn-upload-area" for="pk-heraldry-file-input" style="cursor:pointer">
				<i class="fas fa-cloud-upload-alt pn-upload-icon"></i>
				Click to choose an image
				<small>JPG, GIF, PNG &middot; Accepts transparent images</small>
			</label>
			<input type="file" id="pk-heraldry-file-input" accept="image/png,image/jpeg,image/gif" style="display:none">
<?php if ($hasHeraldry): ?>
			<div style="text-align:center;margin-top:14px">
				<button type="button" id="pk-heraldry-remove-btn" class="pn-btn pn-btn-ghost" style="color:#e53e3e;border-color:#feb2b2;font-size:12px;padding:4px 14px">
					<i class="fas fa-trash"></i> Remove Heraldry
				</button>
				<div id="pk-heraldry-remove-confirm" style="display:none;margin-top:10px;padding:10px;background:var(--ork-alert-danger-bg,#fff5f5);border:1px solid var(--ork-alert-danger-border,#fed7d7);border-radius:6px;font-size:13px;color:var(--ork-alert-danger-text,#c53030);text-align:left">
					Remove this park's heraldry image?
					<div style="margin-top:8px;display:flex;gap:8px">
						<button type="button" class="pn-btn pn-btn-ghost pn-btn-sm" onclick="document.getElementById('pk-heraldry-remove-confirm').style.display='none'">Cancel</button>
						<button type="button" class="pn-btn pn-btn-sm" style="background:#e53e3e;color:#fff" onclick="pkDoRemoveHeraldry()">Yes, Remove</button>
					</div>
				</div>
			</div>
<?php endif; ?>
		</div>
		<!-- Step: uploading -->
		<div class="pk-modal-body" id="pk-heraldry-step-uploading" style="display:none;text-align:center;padding:40px 20px">
			<i class="fas fa-spinner fa-spin" style="font-size:32px;color:#4299e1"></i>
			<p style="margin-top:12px;color:#718096">Uploading&hellip;</p>
		</div>
		<!-- Step: done -->
		<div class="pk-modal-body" id="pk-heraldry-step-done" style="display:none;text-align:center;padding:40px 20px">
			<i class="fas fa-check-circle" style="font-size:32px;color:#48bb78"></i>
			<p style="margin-top:12px;color:#48bb78;font-weight:600">Updated! Refreshing&hellip;</p>
		</div>
	</div>
</div>

<!-- Move Player Modal -->
<style>
.pk-mp-toggle { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:14px; }
.pk-mp-toggle-btn {
	flex:1 1 auto; min-width:130px; padding:7px 10px; border:1px solid #cbd5e0; border-radius:var(--ork-radius-md); font-size:var(--ork-font-size-sm); font-weight:var(--ork-font-weight-semibold);
	cursor:pointer; background:#fff; color:var(--ork-text-body); transition:background 0.15s,color 0.15s,border-color 0.15s; white-space:nowrap;
}
.pk-mp-toggle-btn:hover { border-color:#a0aec0; }
.pk-mp-toggle-btn.pk-mp-active { background:#2b6cb0; color:#fff; border-color:#2b6cb0; box-shadow:0 1px 3px rgba(0,0,0,0.15); }
.pk-mp-cascade { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:6px; }
.pk-mp-cascade-sel { flex:1 1 140px; min-width:0; font-size:12px; padding:6px 8px; border:1px solid var(--ork-input-border); border-radius:6px; background:var(--ork-input-bg); color:#4a5568; }
.pk-mp-cascade-sel:disabled { background:#edf2f7; color:#718096; cursor:not-allowed; }

/* ===================================================================
   DARK MODE OVERRIDES — Parknew profile
   Activated by: html[data-theme="dark"]
   =================================================================== */
html[data-theme="dark"] .pk-stat-number { color: hsl(var(--pk-hue), var(--pk-sat), var(--ork-accent-lightness, 65%)); }
html[data-theme="dark"] .pk-stat-icon { color: var(--ork-text-muted); }
html[data-theme="dark"] .pk-stat-label { color: var(--ork-text-secondary); }
html[data-theme="dark"] .pk-card { background: var(--ork-card-bg, #2d3748) !important; border-color: var(--ork-border, #4a5568) !important; color: var(--ork-text, #e2e8f0); }
html[data-theme="dark"] .pk-card-header { color: var(--ork-text); border-color: var(--ork-border); background: transparent; text-shadow: none; }
html[data-theme="dark"] .pk-sidebar { background: var(--ork-bg-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .pk-tab-nav { background: var(--ork-bg-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .pk-tab-nav li { color: var(--ork-text-secondary); }
html[data-theme="dark"] .pk-tab-nav li.pk-tab-active { background: var(--ork-card-bg); color: hsl(var(--pk-hue), var(--pk-sat), var(--ork-accent-lightness, 65%)); border-color: var(--ork-border); border-bottom-color: hsl(var(--pk-hue), var(--pk-sat), var(--ork-accent-lightness, 65%)); }
html[data-theme="dark"] .pk-tab-nav li:hover:not(.pk-tab-active) { background: var(--ork-bg-tertiary); color: var(--ork-text); }
html[data-theme="dark"] .pk-tab-count { color: var(--ork-text-muted); }
html[data-theme="dark"] .pk-table { background: var(--ork-card-bg); border-color: var(--ork-border); }
html[data-theme="dark"] .pk-table th { background: var(--ork-bg-secondary); color: var(--ork-text-secondary); border-color: var(--ork-border); text-shadow: none; }
html[data-theme="dark"] .pk-table td { color: var(--ork-text-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .pk-table tbody tr:hover { background: var(--ork-bg-tertiary); }
html[data-theme="dark"] .pk-day-card { background: var(--ork-card-bg); border-color: var(--ork-border); }
html[data-theme="dark"] .pk-day-time { color: var(--ork-text-muted); }
html[data-theme="dark"] .pk-day-name { color: var(--ork-text); }
html[data-theme="dark"] .pk-day-addr { color: var(--ork-text-secondary); }
html[data-theme="dark"] .pk-modal-box { background: var(--ork-card-bg); border-color: var(--ork-border); color: var(--ork-text); }
html[data-theme="dark"] .pk-modal-header { border-color: var(--ork-border); background: var(--ork-bg-secondary); }
html[data-theme="dark"] .pk-modal-title { color: var(--ork-text); }
html[data-theme="dark"] .pk-modal-body { background: var(--ork-card-bg); color: var(--ork-text); }
html[data-theme="dark"] .pk-modal-footer { background: var(--ork-bg-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .pk-modal-close-btn { color: var(--ork-text-muted); }
html[data-theme="dark"] .pk-modal-close-btn:hover { color: var(--ork-text); background: var(--ork-bg-tertiary); }
html[data-theme="dark"] .pk-acct-field label { color: var(--ork-text-secondary); }
html[data-theme="dark"] .pk-acct-field input[type="text"],
html[data-theme="dark"] .pk-acct-field input[type="date"],
html[data-theme="dark"] .pk-acct-field input[type="number"],
html[data-theme="dark"] .pk-acct-field select,
html[data-theme="dark"] .pk-acct-field textarea { background: var(--ork-input-bg); border-color: var(--ork-input-border); color: var(--ork-text); }
html[data-theme="dark"] .pk-mp-toggle-btn { background: var(--ork-bg-secondary); color: var(--ork-text-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .pk-mp-toggle-btn:hover { border-color: var(--ork-text-muted); }
html[data-theme="dark"] .pk-mp-toggle-btn.pk-mp-active { background: var(--ork-link); color: #fff; border-color: var(--ork-link); }
html[data-theme="dark"] .pk-mp-cascade-sel { background: var(--ork-input-bg); color: var(--ork-text); border-color: var(--ork-input-border); }
html[data-theme="dark"] .pk-mp-cascade-sel:disabled { background: var(--ork-bg-tertiary); color: var(--ork-text-muted); }
html[data-theme="dark"] .pk-officer-item { border-color: var(--ork-border); }
html[data-theme="dark"] .pk-officer-label { color: var(--ork-text-muted); }
html[data-theme="dark"] .pk-officer-name { color: var(--ork-text); }
html[data-theme="dark"] #theme_container .pk-officer-name a { color: hsl(calc(var(--pk-hue) + 35), 65%, var(--ork-accent-mid-lightness, 58%)); }
html[data-theme="dark"] .pk-empty { color: var(--ork-text-muted); }
/* FullCalendar dark overrides */
html[data-theme="dark"] .fc-toolbar { background: var(--ork-bg-secondary); }
html[data-theme="dark"] .fc-toolbar-title { color: var(--ork-text); }
html[data-theme="dark"] .fc-col-header { background: var(--ork-card-bg); border-color: var(--ork-border); }
html[data-theme="dark"] .fc-col-header-cell { background: var(--ork-bg-secondary); border-color: var(--ork-border); color: var(--ork-text-secondary); }
html[data-theme="dark"] .fc-daygrid-day { background: var(--ork-card-bg); border-color: var(--ork-border); }
html[data-theme="dark"] .fc-daygrid-day-number { color: var(--ork-text-secondary); }
html[data-theme="dark"] .fc-day-today { background: var(--ork-bg-tertiary) !important; }
html[data-theme="dark"] .fc-button { background: var(--ork-bg-secondary); border-color: var(--ork-border); color: var(--ork-text); }
html[data-theme="dark"] .fc-button:hover { background: var(--ork-bg-tertiary); }
html[data-theme="dark"] .fc-button-primary:not(:disabled):active,
html[data-theme="dark"] .fc-button-primary:not(:disabled).fc-button-active { background: var(--ork-bg-tertiary); border-color: var(--ork-border); }

/* Weather safety badges (heat, cold, storm, UV, wind) */
.pk-wx-badge { display:inline-block; padding:1px 6px; border-radius:10px; font-size:10px; font-weight:600; line-height:1.4; vertical-align:middle; white-space:nowrap; }
.pk-wx-caution { background:#fef3c7; color:#92400e; border:1px solid #fcd34d; }
.pk-wx-warning { background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; }
html[data-theme="dark"] .pk-wx-caution { background:#422006; color:#fcd34d; border-color:#78350f; }
html[data-theme="dark"] .pk-wx-warning { background:#450a0a; color:#fca5a5; border-color:#7f1d1d; }
/* ---- Self-Registration QR modal — dark mode ---- */
html[data-theme="dark"] #pk-selfreg-overlay .pk-modal-box {
	background: var(--ork-card-bg);
	box-shadow: 0 20px 60px rgba(0,0,0,0.5);
}
html[data-theme="dark"] #pk-selfreg-overlay .pk-modal-header { border-bottom-color: var(--ork-border); background: var(--ork-bg-secondary); }
html[data-theme="dark"] #pk-selfreg-overlay .pk-modal-footer { border-top-color: var(--ork-border); background: var(--ork-bg-secondary); }
html[data-theme="dark"] #pk-selfreg-overlay .pk-modal-close-btn { color: var(--ork-text-muted); }
html[data-theme="dark"] #pk-selfreg-overlay .pk-modal-close-btn:hover { color: var(--ork-text); }
html[data-theme="dark"] .pk-selfreg-warning {
	background: #744210;
	border-color: #975a16;
	color: #fbd38d;
}
html[data-theme="dark"] .pk-selfreg-warning i { color: #f6ad55; }
html[data-theme="dark"] .pk-selfreg-note {
	background: #1a365d;
	border-color: #2c5282;
	color: #90cdf4;
}
html[data-theme="dark"] .pk-selfreg-note i { color: #63b3ed; }
html[data-theme="dark"] .pk-selfreg-timer-row { color: var(--ork-text); }
html[data-theme="dark"] .pk-selfreg-timer-row i { color: var(--ork-text-muted); }
html[data-theme="dark"] .pk-selfreg-timer-expired { color: #fc8181 !important; }
html[data-theme="dark"] .pk-selfreg-expired-badge {
	background: rgba(45,55,72,0.85);
	color: #fc8181;
}

/* ---- Sign-in QR overlay (#pk-qr-overlay) — dark mode ---- */
html[data-theme="dark"] #pk-qr-overlay > div { background: var(--ork-card-bg) !important; box-shadow: 0 8px 32px rgba(0,0,0,0.5) !important; color: var(--ork-text); }
html[data-theme="dark"] #pk-qr-img { border-color: var(--ork-border) !important; background: #fff; }
html[data-theme="dark"] #pk-qr-expires { color: var(--ork-text-muted) !important; }

/* ---- Sign-in Link panel inputs/labels (within pk-att-* tabs) — dark mode ---- */
html[data-theme="dark"] #pk-att-link-url { background: var(--ork-input-bg) !important; border-color: var(--ork-input-border) !important; color: var(--ork-text); }
html[data-theme="dark"] #pk-att-link-expires { color: var(--ork-text-muted) !important; }
html[data-theme="dark"] #pk-att-links-wrap { border-top-color: var(--ork-border) !important; }
html[data-theme="dark"] #pk-att-links-toggle { color: var(--ork-text-secondary) !important; }
html[data-theme="dark"] #pk-att-links-loading,
html[data-theme="dark"] #pk-att-links-empty { color: var(--ork-text-muted) !important; }
html[data-theme="dark"] #pk-att-links-table thead tr,
html[data-theme="dark"] #pk-att-links-table th { color: var(--ork-text-muted) !important; }
html[data-theme="dark"] #pk-att-links-count { color: var(--ork-text-muted) !important; }

/* Copy-link / data-tip — dark mode */
html[data-theme="dark"] [data-tip]::after { background: #1a202c; color: #f7fafc; box-shadow: 0 0 0 1px var(--ork-border); }
html[data-theme="dark"] [data-tip]::before { border-top-color: #1a202c; }
html[data-theme="dark"] .pk-copy-link { color: var(--ork-text-muted); }
html[data-theme="dark"] .pk-copy-link:hover { color: #63b3ed; }
html[data-theme="dark"] .pk-copy-link.pk-copied::after { background: #1a202c; color: #f7fafc; box-shadow: 0 0 0 1px var(--ork-border); }

/* ============================================================

/* ---- Copy from past event (pk-cfe-*) ---- */
.pk-cfe-wrap { border: 1px solid var(--ork-border); border-radius: 6px; background: var(--ork-bg-inset); overflow: hidden; }
.pk-cfe-toggle { display: flex; align-items: center; width: 100%; padding: 10px 12px; background: transparent; border: 0; cursor: pointer; font-size: 13px; color: #2d3748; text-align: left; }
.pk-cfe-toggle:hover { background: var(--ork-card-bg); }
.pk-cfe-chev { transition: transform 0.15s ease; color: #a0aec0; }
.pk-cfe-toggle[aria-expanded="true"] .pk-cfe-chev { transform: rotate(180deg); }
.pk-cfe-body { padding: 12px; border-top: 1px solid var(--ork-divider); background: var(--ork-card-bg); }
.pk-cfe-field { position: relative; }
.pk-cfe-chip { display: inline-flex; align-items: center; padding: 6px 10px; background: #ebf8ff; border: 1px solid #90cdf4; border-radius: 999px; font-size: 13px; color: #2c5282; margin-top: 4px; max-width: 100%; }
.pk-cfe-chip-clear { background: transparent; border: 0; margin-left: 8px; font-size: 18px; line-height: 1; color: #2c5282; cursor: pointer; padding: 0 4px; }
.pk-cfe-chip-clear:hover { color: #1a365d; }
.pk-cfe-modules .pk-cfe-mod-title { font-size: 12px; font-weight: 600; color: #4a5568; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 6px; }
.pk-cfe-mod-row { display: flex; align-items: flex-start; gap: 8px; padding: 6px 0; cursor: pointer; font-size: 13px; color: #2d3748; }
.pk-cfe-mod-row input[type="checkbox"] { margin-top: 2px; }
.pk-cfe-mod-all { border-bottom: 1px solid var(--ork-divider); padding-bottom: 8px; margin-bottom: 4px; }
.pk-cfe-mod-hint { display: block; font-size: 11px; color: #718096; margin-top: 1px; }

#pk-cfe-results .kn-ac-row { display: block; padding: 8px 10px; border-bottom: 1px solid #edf2f7; cursor: pointer; }
#pk-cfe-results .kn-ac-row:hover, #pk-cfe-results .kn-ac-row.kn-ac-active { background: #ebf8ff; }
#pk-cfe-results .kn-ac-row:last-child { border-bottom: 0; }
#pk-cfe-results .kn-ac-row-title { font-size: 13px; color: #2d3748; font-weight: 500; }
#pk-cfe-results .kn-ac-row-meta { font-size: 11px; color: #718096; margin-top: 1px; }
#pk-cfe-results .kn-ac-empty { padding: 10px; color: #a0aec0; font-style: italic; font-size: 12px; }

html[data-theme="dark"] .pk-cfe-wrap { background: var(--ork-bg-secondary); border-color: var(--ork-border); }
html[data-theme="dark"] .pk-cfe-toggle { color: var(--ork-text); }
html[data-theme="dark"] .pk-cfe-toggle:hover { background: var(--ork-bg-tertiary); }
html[data-theme="dark"] .pk-cfe-chev { color: var(--ork-text-muted); }
html[data-theme="dark"] .pk-cfe-body { background: var(--ork-card-bg); border-top-color: var(--ork-border); }
html[data-theme="dark"] .pk-cfe-chip { background: #1a365d; border-color: #2c5282; color: #90cdf4; }
html[data-theme="dark"] .pk-cfe-chip-clear { color: #90cdf4; }
html[data-theme="dark"] .pk-cfe-chip-clear:hover { color: #ebf8ff; }
html[data-theme="dark"] .pk-cfe-mod-title { color: var(--ork-text-secondary); }
html[data-theme="dark"] .pk-cfe-mod-row { color: var(--ork-text); }
html[data-theme="dark"] .pk-cfe-mod-hint { color: var(--ork-text-muted); }
html[data-theme="dark"] .pk-cfe-mod-all { border-bottom-color: var(--ork-border); }
html[data-theme="dark"] #pk-cfe-results .kn-ac-row { border-bottom-color: var(--ork-border); }
html[data-theme="dark"] #pk-cfe-results .kn-ac-row:hover, html[data-theme="dark"] #pk-cfe-results .kn-ac-row.kn-ac-active { background: var(--ork-bg-tertiary); }
html[data-theme="dark"] #pk-cfe-results .kn-ac-row-title { color: var(--ork-text); }
html[data-theme="dark"] #pk-cfe-results .kn-ac-row-meta { color: var(--ork-text-muted); }
html[data-theme="dark"] #pk-cfe-results .kn-ac-empty { color: var(--ork-text-muted); }


/* ---- Park Day modal: "Every X Weeks" interval + start-date fields ---- */
/* The shared .pk-addday-field rule in revised.css covers input[type=text|time]
   and select, but NOT input[type=date]. Mirror that styling for the date input. */
#pk-addday-startdate { padding:7px 9px; border:1.5px solid var(--ork-input-border); border-radius:6px; font-size:13px; color:#2d3748; background:var(--ork-input-bg); box-sizing:border-box; width:100%; }
#pk-addday-startdate:focus { outline:none; border-color:#90cdf4; box-shadow:0 0 0 3px rgba(66,153,225,0.15); background:var(--ork-card-bg); }
html[data-theme="dark"] #pk-addday-startdate,
html[data-theme="dark"] #pk-addday-interval { background:var(--ork-input-bg); border-color:var(--ork-input-border); color:var(--ork-text); }
html[data-theme="dark"] #pk-addday-startdate { color-scheme:dark; }
</style>
<div id="pk-moveplayer-overlay">
	<div class="pk-modal-box" style="width:480px;max-width:calc(100vw - 40px)">
		<div class="pk-modal-header">
			<h3 class="pk-modal-title"><i class="fas fa-exchange-alt" style="margin-right:8px;color:#2b6cb0"></i>Move Player <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Player Administration in the ORK help library." aria-label="Learn more about Player Administration in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('player-admin')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h3>
			<button class="pk-modal-close-btn" id="pk-moveplayer-close-btn">&times;</button>
		</div>
		<div class="pk-modal-body">
			<div id="pk-moveplayer-feedback" style="display:none"></div>
			<!-- Mode toggle -->
			<div class="pk-mp-toggle">
				<button class="pk-mp-toggle-btn pk-mp-active" id="pk-mp-btn-in" type="button">
					<i class="fas fa-arrow-right" style="margin-right:4px"></i>Transfer Into Your Park
				</button>
				<button class="pk-mp-toggle-btn" id="pk-mp-btn-out" type="button">
					<i class="fas fa-arrow-right" style="margin-right:4px"></i>Transfer to New Park
				</button>
			</div>
			<div class="pk-acct-field">
				<label id="pk-moveplayer-player-label">Player <span style="color:#e53e3e">*</span></label>
				<div class="pk-mp-cascade" id="pk-mp-pfilter-wrap">
					<select class="pk-mp-cascade-sel" id="pk-mp-pfilter-kingdom" aria-label="Filter players by kingdom"></select>
					<select class="pk-mp-cascade-sel" id="pk-mp-pfilter-park" aria-label="Filter players by park" style="display:none"></select>
				</div>
				<input type="text" id="pk-moveplayer-player-name" autocomplete="off" placeholder="Search by name, or KD:PK name…">
				<input type="hidden" id="pk-moveplayer-player-id">
				<div class="pk-ac-results" id="pk-moveplayer-player-results"></div>
			</div>
			<div class="pk-acct-field" id="pk-moveplayer-park-section" style="margin-top:10px;display:none">
				<label>New Home Park <span style="color:#e53e3e">*</span></label>
				<div class="pk-mp-cascade">
					<select class="pk-mp-cascade-sel" id="pk-mp-dfilter-kingdom" aria-label="Destination kingdom"></select>
					<select class="pk-mp-cascade-sel" id="pk-mp-dfilter-park" aria-label="Destination park" style="display:none"></select>
				</div>
				<input type="hidden" id="pk-moveplayer-park-id">
			</div>
		</div>
		<div class="pk-modal-footer">
			<button class="pk-btn-ghost" id="pk-moveplayer-cancel">Cancel</button>
			<button class="pk-btn pk-btn-primary" id="pk-moveplayer-submit" disabled><i class="fas fa-arrow-right"></i> Move Player</button>
		</div>
	</div>
</div>

<!-- Merge Players Modal (Park) -->
<div id="pk-mergeplayer-overlay">
	<div class="pk-modal-box" style="width:540px;max-width:calc(100vw - 40px)">
		<div class="pk-modal-header">
			<h3 class="pk-modal-title"><i class="fas fa-compress-arrows-alt" style="margin-right:8px;color:#c53030"></i>Merge Players <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Merging Duplicate Players in the ORK help library." aria-label="Learn more about Merging Duplicate Players in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('player-merge')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h3>
			<button class="pk-modal-close-btn" id="pk-mergeplayer-close-btn">&times;</button>
		</div>
		<div class="pk-modal-body">
			<div id="pk-mergeplayer-feedback" style="display:none"></div>
			<div class="plr-merge-warning">
				<i class="fas fa-exclamation-triangle"></i>
				<div>
					<strong>This action is permanent and cannot be undone.</strong><br>
					The <em>Remove</em> player&rsquo;s account will be permanently deleted. All their awards, attendance, officer history, unit memberships, and notes will be transferred to the <em>Keep</em> player. Any attendance on the same date as an existing record will be dropped.
				</div>
			</div>
			<div class="plr-merge-scope-note">
				<i class="fas fa-info-circle"></i>
				Both players must be members of <strong><?= htmlspecialchars($park_name ?? 'this Park') ?></strong>. To merge players across Parks or Kingdoms, use the Kingdom profile&rsquo;s Merge Players tool.
			</div>
			<div class="pk-acct-field">
				<label>Player to Keep <span style="color:#e53e3e">*</span></label>
				<input type="text" id="pk-merge-keep-name" placeholder="Search for player to keep&hellip;" autocomplete="off">
				<input type="hidden" id="pk-merge-keep-id">
				<div class="pk-ac-results" id="pk-merge-keep-results"></div>
			</div>
			<div class="pk-acct-field" style="margin-top:12px">
				<label>Player to Remove &mdash; <span style="color:#c53030;font-size:12px"><i class="fas fa-skull-crossbones"></i> this account will be permanently deleted</span> <span style="color:#e53e3e">*</span></label>
				<input type="text" id="pk-merge-remove-name" placeholder="Search for player to remove&hellip;" autocomplete="off">
				<input type="hidden" id="pk-merge-remove-id">
				<div class="pk-ac-results" id="pk-merge-remove-results"></div>
			</div>
			<div class="plr-merge-summary" id="pk-merge-summary" style="display:none">
				<strong>What will happen when you click Merge:</strong>
				<ul>
					<li>All attendance &rarr; transferred to <strong id="pk-merge-keep-display"></strong> (duplicate dates dropped)</li>
					<li>All awards &amp; award history &rarr; transferred</li>
					<li>All officer roles &rarr; transferred</li>
					<li>All unit memberships &rarr; transferred</li>
					<li>Notes &rarr; transferred</li>
					<li style="color:#c53030"><strong id="pk-merge-remove-display"></strong>&rsquo;s account record is permanently deleted</li>
				</ul>
			</div>
		</div>
		<div class="pk-modal-footer">
			<button class="pk-btn-ghost" id="pk-mergeplayer-cancel">Cancel</button>
			<button class="pk-btn" id="pk-mergeplayer-submit" disabled style="background:#c53030;color:#fff;border-color:#c53030"><i class="fas fa-compress-arrows-alt"></i> Merge Players</button>
		</div>
	</div>
</div>

<!-- Shared Confirmation Modal -->
<div id="kn-confirm-overlay">
	<div class="kn-modal-box kn-confirm-box">
		<div class="kn-modal-header">
			<h3 class="kn-modal-title" id="kn-confirm-title"><i class="fas fa-exclamation-triangle" style="margin-right:8px;color:#e53e3e"></i>Confirm</h3>
			<button class="kn-modal-close-btn" id="kn-confirm-close-btn" aria-label="Close">&times;</button>
		</div>
		<div class="kn-modal-body">
			<p id="kn-confirm-message" style="margin:0;font-size:14px;color:var(--ork-text,#2d3748);line-height:1.6;white-space:pre-line"></p>
		</div>
		<div class="kn-modal-footer" style="justify-content:flex-end;gap:10px">
			<button class="kn-btn-ghost" id="kn-confirm-cancel-btn">Cancel</button>
			<button class="kn-admin-save-btn kn-confirm-ok-btn" id="kn-confirm-ok-btn">Confirm</button>
		</div>
	</div>
</div>

<!-- Markdown Help Modal -->
<div id="pk-md-help-overlay" onclick="if(event.target===this)this.classList.remove('kn-open')">
	<div class="kn-modal-box" style="width:420px;max-width:calc(100vw - 40px)">
		<div class="kn-modal-header">
			<h3 class="kn-modal-title"><i class="fas fa-hashtag" style="margin-right:8px;color:#2b6cb0"></i>Markdown Reference</h3>
			<button class="kn-modal-close-btn" onclick="document.getElementById('pk-md-help-overlay').classList.remove('kn-open')">&times;</button>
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

<!-- Park Administration Modal -->
<div id="pk-admin-overlay">
	<div class="kn-modal-box" style="width:560px;max-width:calc(100vw - 40px);">

		<div class="kn-modal-header">
			<h3 class="kn-modal-title"><i class="fas fa-cog" style="margin-right:8px;color:#2b6cb0"></i>Park Administration <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Managing Your Park in the ORK help library." aria-label="Learn more about Managing Your Park in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('managing-park')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h3>
			<button class="kn-modal-close-btn" id="pk-admin-close-btn" aria-label="Close">&times;</button>
		</div>

		<div class="kn-modal-body">

			<!-- Unsaved-changes notice (in-page; shown by revised.js when closing/collapsing with unsaved edits) -->
			<div class="pk-admin-unsaved-bar" id="pk-admin-unsaved-bar" role="alert" hidden>
				<span class="pk-admin-unsaved-msg" id="pk-admin-unsaved-msg">You have unsaved changes.</span>
				<span class="pk-admin-unsaved-actions">
					<button type="button" class="pk-admin-unsaved-btn pk-admin-unsaved-save" id="pk-admin-unsaved-save">Save</button>
					<button type="button" class="pk-admin-unsaved-btn pk-admin-unsaved-discard" id="pk-admin-unsaved-discard">Discard</button>
					<button type="button" class="pk-admin-unsaved-btn pk-admin-unsaved-keep" id="pk-admin-unsaved-keep">Keep editing</button>
				</span>
			</div>

			<!-- ── Panel: Park Details ── -->
			<div class="kn-admin-panel">
				<button class="kn-admin-panel-hdr" id="pk-admin-hdr-details" aria-expanded="true">
					<span><i class="fas fa-edit" style="margin-right:6px;color:#a0aec0"></i>Park Details</span>
					<i class="fas fa-chevron-down kn-admin-chevron kn-admin-chevron-open" id="pk-admin-chev-details"></i>
				</button>
				<div class="kn-admin-panel-body" id="pk-admin-body-details">
					<div id="pk-admin-details-feedback" class="kn-admin-feedback" style="display:none"></div>
					<div class="kn-admin-field">
						<label for="pk-editdetails-url">Website URL</label>
						<input type="url" id="pk-editdetails-url" placeholder="https://example.com" />
					</div>
					<div class="kn-admin-field">
						<label for="pk-editdetails-address">Street Address</label>
						<input type="text" id="pk-editdetails-address" placeholder="123 Main St" />
					</div>
					<div class="kn-admin-field-row">
						<div class="kn-admin-field">
							<label for="pk-editdetails-city">City</label>
							<input type="text" id="pk-editdetails-city" placeholder="City" />
						</div>
						<div class="kn-admin-field">
							<label for="pk-editdetails-province">Province / State</label>
							<input type="text" id="pk-editdetails-province" placeholder="State / Province" />
						</div>
					</div>
					<div class="kn-admin-field-row">
						<div class="kn-admin-field">
							<label for="pk-editdetails-postalcode">Postal Code</label>
							<input type="text" id="pk-editdetails-postalcode" placeholder="Zip / Postal Code" />
						</div>
						<div class="kn-admin-field">
							<label for="pk-editdetails-mapurl">Map URL</label>
							<input type="url" id="pk-editdetails-mapurl" placeholder="Google Maps link..." />
						</div>
					</div>
					<div class="kn-admin-field">
						<label for="pk-editdetails-description" style="display:flex;align-items:center;gap:6px;">
							Description <span class="kn-admin-hint-inline">(optional — Markdown supported)</span>
							<button type="button" class="kn-md-help-btn" onclick="document.getElementById('pk-md-help-overlay').classList.add('kn-open')" title="Markdown help">?</button>
						</label>
						<textarea id="pk-editdetails-description" rows="4" placeholder="About this park..." data-original=""></textarea>
					</div>
					<div class="kn-admin-field">
						<label for="pk-editdetails-directions" style="display:flex;align-items:center;gap:6px;">
							Directions <span class="kn-admin-hint-inline">(optional — Markdown supported)</span>
							<button type="button" class="kn-md-help-btn" onclick="document.getElementById('pk-md-help-overlay').classList.add('kn-open')" title="Markdown help">?</button>
						</label>
						<textarea id="pk-editdetails-directions" rows="3" placeholder="How to find us..." data-original=""></textarea>
					</div>
					<button class="kn-admin-save-btn" id="pk-admin-details-save">
						<i class="fas fa-save"></i> Save Details
					</button>
				</div>
			</div>

			<!-- ── Panel: Dues Payment ── -->
			<div class="kn-admin-panel">
				<button class="kn-admin-panel-hdr" id="pk-admin-hdr-duespay" aria-expanded="false">
					<span><i class="fas fa-receipt" style="margin-right:6px;color:#a0aec0"></i>Dues Payment</span>
					<i class="fas fa-chevron-down kn-admin-chevron" id="pk-admin-chev-duespay"></i>
				</button>
				<div class="kn-admin-panel-body" id="pk-admin-body-duespay" style="display:none">
					<div id="pk-admin-duespay-feedback" class="kn-admin-feedback" style="display:none"></div>
					<p class="pk-editoff-hint pk-duespay-intro">Members of this park see this when they open their Dues card on their profile and in the dues-expiring notice. Pick how they can pay and tell them what to do. <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Setting Up Dues Payment in the ORK help library." aria-label="Learn more about Setting Up Dues Payment in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('dues-payment-setup')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></p>
					<div class="kn-admin-field">
						<label for="pk-duespay-type">Payment method</label>
						<select id="pk-duespay-type" aria-describedby="pk-duespay-type-note">
<?php foreach (DuesPayment::TYPES as $__dpt): ?>
							<option value="<?= htmlspecialchars($__dpt) ?>"><?= htmlspecialchars(DuesPayment::typeLabel($__dpt)) ?></option>
<?php endforeach; ?>
						</select>
						<p class="pk-duespay-type-note" id="pk-duespay-type-note" hidden></p>
					</div>
					<div class="kn-admin-field" id="pk-duespay-value-row">
						<label for="pk-duespay-value" id="pk-duespay-value-label">Payment link</label>
						<div class="pk-duespay-link-row">
							<input type="text" id="pk-duespay-value" maxlength="500" autocomplete="off" aria-describedby="pk-duespay-value-hint pk-duespay-value-err" />
							<button type="button" class="pk-duespay-test-btn" id="pk-duespay-test" data-tip="Open this link in a new tab to check it"><i class="fas fa-external-link-alt" aria-hidden="true"></i> Test link</button>
						</div>
						<div class="pk-duespay-meta">
							<span class="kn-admin-hint-inline" id="pk-duespay-value-hint"></span>
							<span class="pk-duespay-count" id="pk-duespay-value-count" aria-live="off">0 / 500</span>
						</div>
						<span class="pk-duespay-err" id="pk-duespay-value-err" hidden></span>
						<span class="pk-duespay-savedas" id="pk-duespay-savedas" hidden></span>
					</div>
					<div class="kn-admin-field" id="pk-duespay-instructions-row">
						<label for="pk-duespay-instructions">Instructions <span class="kn-admin-hint-inline">(plain text; web links become clickable)</span></label>
						<textarea id="pk-duespay-instructions" rows="5" maxlength="2000" aria-describedby="pk-duespay-instructions-count" placeholder="Dues are $12 for 6 months. Put your persona and the word &quot;dues&quot; in the payment note so your Prime Minister can credit you."></textarea>
						<div class="pk-duespay-meta">
							<span class="pk-duespay-count" id="pk-duespay-instructions-count">0 / 2000</span>
						</div>
					</div>
					<div class="pk-duespay-preview" id="pk-duespay-preview" role="group" aria-label="Preview: what members will see">
						<span class="pk-duespay-preview-label" aria-hidden="true"><i class="fas fa-eye" aria-hidden="true"></i> Members will see (preview)</span>
						<div id="pk-duespay-preview-body"></div>
					</div>
					<button class="kn-admin-save-btn" id="pk-admin-duespay-save">
						<i class="fas fa-save"></i> Save Dues Payment
					</button>
					<div id="pk-duespay-stats" class="pk-duespay-stats" aria-live="polite" hidden></div>
				</div>
			</div>

			<!-- ── Panel: Operations ── -->
			<div class="kn-admin-panel">
				<button class="kn-admin-panel-hdr" id="pk-admin-hdr-ops" aria-expanded="false">
					<span><i class="fas fa-tools" style="margin-right:6px;color:#a0aec0"></i>Operations</span>
					<i class="fas fa-chevron-down kn-admin-chevron" id="pk-admin-chev-ops"></i>
				</button>
				<div class="kn-admin-panel-body" id="pk-admin-body-ops" style="display:none">
					<div id="pk-admin-ops-feedback" class="kn-admin-feedback" style="display:none"></div>
					<div class="kn-admin-ops-row">
						<div class="kn-admin-ops-info">
							<strong>Reset Waivers</strong>
							<p>Clears all waiver records for this park. This action cannot be undone.</p>
						</div>
						<button class="kn-admin-ops-btn kn-admin-ops-btn-danger" id="pk-admin-reset-waivers-btn">
							<i class="fas fa-eraser"></i> Reset Waivers
						</button>
					</div>
				</div>
			</div>

		</div><!-- /.kn-modal-body -->

		<div class="kn-modal-footer" style="justify-content:flex-end">
			<button class="kn-btn-ghost" id="pk-admin-done-btn">Done</button>
		</div>

	</div>
</div>

<?php endif; ?>
<!-- [TOURNAMENTS HIDDEN] add-tournament modal -->
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/email-spell-checker.min.js"></script>
<?php if ($CanAdminPark ?? false): ?>
<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<?php endif; ?>
<?php if ($pkCanManageBanner): ?>
<!-- pk-banner-modal -->
<div class="pk-img-overlay pk-banner-modal" id="pk-banner-overlay">
	<div class="pk-img-modal" style="width:min(680px, 96vw)">
		<div class="pk-img-modal-header">
			<span class="pk-img-modal-title" id="pk-banner-modal-title"><i class="fas fa-image" style="margin-right:8px"></i><?= $bannerUrl ? 'Update Banner Image' : 'Add Banner Image' ?></span>
			<button class="pk-img-close-btn" id="pk-banner-close-btn" aria-label="Close">&times;</button>
		</div>

		<div class="pk-img-modal-body" id="pk-banner-step-select">
			<p style="margin:0 0 12px;font-size:13px;line-height:1.5">
				Banners are full-bleed across the park header. Recommended size <strong>1800 &times; 240&nbsp;px</strong> (7.5:1). The shaded zones below are reserved for the logo, title, badges, and crumb — keep important art on the right side so it isn't covered by overlays.
			</p>
			<p style="margin:0 0 12px">
				<a href="/assets/images/banner-template.png" download="ork-banner-template.png" style="font-size:13px;color:#4299e1;text-decoration:none;display:inline-flex;align-items:center;gap:5px">
					<i class="fas fa-download"></i> Download blank template (1800 &times; 240 px PNG)
				</a>
			</p>

			<div class="pk-banner-wireframes">
				<figure class="pk-banner-wireframe pk-banner-wf-desktop">
					<figcaption><i class="fas fa-desktop"></i> Desktop &middot; 1800 &times; 240 px</figcaption>
					<svg viewBox="0 0 600 80" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="none" aria-hidden="true" focusable="false">
						<rect x="0" y="0" width="600" height="80" fill="#cbd5e0"/>
						<rect x="0" y="0" width="360" height="80" fill="url(#pk-wfLeftFade)" opacity="0.55"/>
						<rect x="0" y="58" width="600" height="22" fill="url(#pk-wfBottomFade)" opacity="0.55"/>
						<rect x="20" y="14" width="52" height="52" rx="3" fill="#a0aec0" stroke="#fff" stroke-width="1.2"/>
						<rect x="84" y="22" width="170" height="10" rx="1.5" fill="#fff"/>
						<rect x="84" y="38" width="52" height="7" rx="1.5" fill="#fff" opacity="0.85"/>
						<rect x="142" y="38" width="46" height="7" rx="1.5" fill="#fff" opacity="0.85"/>
						<rect x="84" y="62" width="120" height="5" rx="1" fill="#fff" opacity="0.7"/>
						<text x="470" y="44" text-anchor="middle" font-size="10" fill="#2d3748" font-weight="700">Safe zone for art</text>
						<text x="596" y="11" text-anchor="end" font-size="7" fill="#2d3748" opacity="0.55">1800px wide</text>
						<text x="4"   y="78" text-anchor="start" font-size="7" fill="#2d3748" opacity="0.55">240px tall</text>
						<defs>
							<linearGradient id="pk-wfLeftFade" x1="0" y1="0" x2="1" y2="0">
								<stop offset="0" stop-color="#000"/><stop offset="1" stop-color="#000" stop-opacity="0"/>
							</linearGradient>
							<linearGradient id="pk-wfBottomFade" x1="0" y1="1" x2="0" y2="0">
								<stop offset="0" stop-color="#000"/><stop offset="1" stop-color="#000" stop-opacity="0"/>
							</linearGradient>
						</defs>
					</svg>
				</figure>

				<figure class="pk-banner-wireframe pk-banner-wf-mobile">
					<figcaption><i class="fas fa-mobile-alt"></i> Mobile &middot; middle ~32%</figcaption>
					<svg viewBox="0 0 600 80" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="none" aria-hidden="true" focusable="false">
						<!-- Saved banner (1800 × 240) drawn at 7.5:1 to match the desktop wireframe -->
						<rect x="0"   y="0" width="204" height="80" fill="#e2e8f0"/>
						<rect x="396" y="0" width="204" height="80" fill="#e2e8f0"/>
						<rect x="204" y="0" width="192" height="80" fill="#cbd5e0"/>
						<rect x="204" y="0" width="192" height="80" fill="url(#pk-wfMobileFade)" opacity="0.40"/>
						<!-- Tiny logo + title inside the middle band -->
						<rect x="216" y="22" width="36" height="36" rx="3" fill="#a0aec0" stroke="#fff" stroke-width="1.2"/>
						<rect x="262" y="30" width="120" height="9" rx="1.5" fill="#fff"/>
						<rect x="262" y="46" width="80"  height="6" rx="1.5" fill="#fff" opacity="0.85"/>
						<!-- Cropped labels on each flank -->
						<text x="100" y="46" text-anchor="middle" font-size="10" fill="#718096" font-weight="600">cropped</text>
						<text x="498" y="46" text-anchor="middle" font-size="10" fill="#718096" font-weight="600">cropped</text>
						<!-- Mobile-safe band markers -->
						<line x1="204" y1="0" x2="204" y2="80" stroke="#4299e1" stroke-width="1.5" stroke-dasharray="4 3" opacity="0.65"/>
						<line x1="396" y1="0" x2="396" y2="80" stroke="#4299e1" stroke-width="1.5" stroke-dasharray="4 3" opacity="0.65"/>
						<text x="596" y="11" text-anchor="end" font-size="7" fill="#2d3748" opacity="0.55">1800px wide</text>
						<text x="4"   y="78" text-anchor="start" font-size="7" fill="#2d3748" opacity="0.55">240px tall</text>
						<defs>
							<linearGradient id="pk-wfMobileFade" x1="0" y1="0" x2="0" y2="1">
								<stop offset="0" stop-color="#000" stop-opacity="0"/>
								<stop offset="1" stop-color="#000" stop-opacity="0.5"/>
							</linearGradient>
						</defs>
					</svg>
				</figure>
			</div>
			<p class="pk-banner-wf-hint">
				<i class="fas fa-info-circle"></i> On phones, the banner is cropped to the middle third — keep your subject centred so it survives.
			</p>

			<div class="pk-banner-config">
				<label class="pk-banner-toggle">
					<input type="checkbox" id="pk-banner-show-logo" checked>
					<span>Show Park Heraldry on Left</span>
					<small>When off, the logo is hidden and the title/crumb shifts left.</small>
				</label>
				<label class="pk-banner-toggle">
					<input type="checkbox" id="pk-banner-vignette" checked>
					<span>Apply Vignette Effect</span>
					<small>Adds a soft radial blur and darkening only over the safe zones, so overlay text and pills stay legible.</small>
				</label>
			</div>

			<label class="pk-upload-area" for="pk-banner-file-input" style="margin-top:14px">
				<i class="fas fa-cloud-upload-alt pk-upload-icon"></i>
				Click to choose a banner image
				<small>JPG, PNG &middot; Max 1&nbsp;MB (larger images auto-resized)</small>
			</label>
			<input type="file" id="pk-banner-file-input" accept=".jpg,.jpeg,.png,image/jpeg,image/png" style="display:none;" />
			<div id="pk-banner-resize-notice" style="font-size:12px;min-height:16px;margin-top:6px;"></div>
			<div class="pk-img-form-error" id="pk-banner-error" style="display:none;"></div>

			<div style="display:flex;justify-content:space-between;align-items:center;margin-top:14px;gap:12px;flex-wrap:wrap">
				<?php if ($hasBanner): ?>
				<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
					<button class="pk-btn pk-btn-outline" id="pk-banner-adjust-btn" type="button" style="font-size:12px;padding:5px 14px"><i class="fas fa-arrows-alt"></i> Adjust Image Framing</button>
					<button class="pk-btn pk-btn-outline" id="pk-banner-save-config-btn" type="button" style="font-size:12px;padding:5px 14px"><i class="fas fa-save"></i> Save settings only</button>
				</div>
				<button class="pk-btn pk-btn-outline pk-btn-danger" id="pk-banner-remove-btn" type="button" style="font-size:12px;padding:5px 14px;border-color:#feb2b2;color:#e53e3e;"><i class="fas fa-trash"></i> Remove Banner</button>
				<?php else: ?>
				<span class="pk-field-hint">Upload an image to enable banner display settings.</span>
				<?php endif; ?>
			</div>
		</div>

		<div class="pk-img-modal-body" id="pk-banner-step-position" style="display:none;">
			<p style="margin:0 0 10px;font-size:13px;line-height:1.5">
				Drag your image to set what shows through. The translucent shapes on top are where the logo, title, badges, and crumb will land — anything behind them will be partly covered.
			</p>
			<div class="pk-banner-position-wrap">
				<canvas id="pk-banner-position-canvas" class="pk-banner-position-canvas" width="1800" height="240"></canvas>
				<svg class="pk-banner-position-overlay" viewBox="0 0 1800 240" preserveAspectRatio="none" aria-hidden="true" focusable="false">
					<!-- Faint vignette tint for safe zones (matches the real .pk-hero-vignette) -->
					<rect x="0" y="0" width="900" height="240" fill="url(#pk-posLeftFade)" opacity="0.40"/>
					<rect x="0" y="150" width="1800" height="90" fill="url(#pk-posBottomFade)" opacity="0.35"/>
					<!-- Logo placeholder (~110px tall in real layout, vertically centered) -->
					<rect x="45" y="65" width="110" height="110" rx="8" fill="rgba(255,255,255,0.35)" stroke="#fff" stroke-width="2.5"/>
					<text x="100" y="128" text-anchor="middle" font-size="16" fill="#fff" font-weight="700" opacity="0.85">LOGO</text>
					<!-- Title bar -->
					<rect x="180" y="78" width="520" height="28" rx="3" fill="rgba(255,255,255,0.45)"/>
					<text x="190" y="99" font-size="20" font-weight="700" fill="#1a202c" opacity="0.78">Park Name goes here</text>
					<!-- Badges row -->
					<rect x="180" y="118" width="100" height="20" rx="10" fill="rgba(72,187,120,0.55)"/>
					<rect x="290" y="118" width="115" height="20" rx="10" fill="rgba(66,153,225,0.55)"/>
					<rect x="415" y="118" width="90"  height="20" rx="10" fill="rgba(159,122,234,0.55)"/>
					<!-- Crumb -->
					<rect x="180" y="150" width="260" height="12" rx="2" fill="rgba(255,255,255,0.40)"/>
					<!-- Mobile-safe band markers: middle ~32% of width -->
					<line x1="612"  y1="0" x2="612"  y2="240" stroke="#fff" stroke-width="2" stroke-dasharray="8 6" opacity="0.55"/>
					<line x1="1188" y1="0" x2="1188" y2="240" stroke="#fff" stroke-width="2" stroke-dasharray="8 6" opacity="0.55"/>
					<text x="900" y="16" text-anchor="middle" font-size="12" fill="#fff" font-weight="600" opacity="0.75">mobile shows this band</text>
					<defs>
						<linearGradient id="pk-posLeftFade" x1="0" y1="0" x2="1" y2="0">
							<stop offset="0" stop-color="#000"/><stop offset="1" stop-color="#000" stop-opacity="0"/>
						</linearGradient>
						<linearGradient id="pk-posBottomFade" x1="0" y1="1" x2="0" y2="0">
							<stop offset="0" stop-color="#000"/><stop offset="1" stop-color="#000" stop-opacity="0"/>
						</linearGradient>
					</defs>
				</svg>
			</div>
			<p class="pk-banner-position-hint">
				<i class="fas fa-arrows-alt"></i>
				<span id="pk-banner-position-hint-text">Click and drag to position the image.</span>
			</p>
			<div class="pk-img-form-error" id="pk-banner-position-error" style="display:none;"></div>
			<div style="display:flex;justify-content:space-between;align-items:center;margin-top:14px;gap:12px">
				<button class="pk-btn pk-btn-outline" id="pk-banner-position-back-btn" type="button" style="font-size:12px;padding:5px 14px"><i class="fas fa-arrow-left"></i> Back</button>
				<button class="pk-btn pk-btn-white" id="pk-banner-position-confirm-btn" type="button" style="font-size:13px;padding:7px 18px">Use This View <i class="fas fa-check"></i></button>
			</div>
		</div>

		<div class="pk-img-modal-body" id="pk-banner-step-uploading" style="display:none;text-align:center;padding:40px 20px;">
			<i class="fas fa-spinner fa-spin" style="font-size:32px;color:#4299e1;"></i>
			<p style="margin-top:12px;">Uploading…</p>
		</div>
		<div class="pk-img-modal-body" id="pk-banner-step-success" style="display:none;text-align:center;padding:40px 20px;">
			<i class="fas fa-check-circle" style="font-size:32px;color:#48bb78;"></i>
			<p style="margin-top:12px;color:#48bb78;font-weight:600;">Updated! Refreshing&hellip;</p>
		</div>
	</div>
</div>
<?php endif; ?>

<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/revised.js?v=<?= filemtime(__DIR__ . '/script/revised.js') ?>"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>

<script>
function pkCopyEventLink(el) {
	var url = el.getAttribute('data-url');
	navigator.clipboard.writeText(url).then(function() {
		el.classList.add('pk-copied');
		setTimeout(function() { el.classList.remove('pk-copied'); }, 1500);
	});
}
// Only default to 'open' when the viewer can see the pill bar to change it; otherwise show everything.
window.pkRecActiveFilter = '<?= (!empty($CanAdminPark) || !empty($ViewerHasCircle)) ? 'open' : 'all' ?>';
window.pkRecCircleAwardIds = <?= json_encode($ViewerCircleAwardIds ?? array()) ?>;
$.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
	if (settings.nTable.id !== 'pk-rec-table') return true;
	var filter = window.pkRecActiveFilter || 'all';
	if (filter === 'all') return true;
	var row = settings.aoData[dataIndex].nTr;
	var rowFilter = row ? row.getAttribute('data-filter') : '';
	// Snoozed (officers only see the attribute): its own bucket, excluded from the rest.
	var snoozed = row && row.getAttribute('data-snoozed') === '1';
	if (filter === 'snoozed') return snoozed;
	if (snoozed) return false;
	if (filter === 'open') return rowFilter !== 'already';
	if (filter === 'mycircles') {
		if (rowFilter === 'already') return false;
		var aid = parseInt(row.getAttribute('data-award-id') || '0', 10);
		return (window.pkRecCircleAwardIds || []).indexOf(aid) !== -1;
	}
	return rowFilter === filter;
});
$(function() {
	if ($('#pk-rec-table').length) {
		window.pkRecDT = $('#pk-rec-table').DataTable({
			order: [[4, 'desc']],
			columnDefs: [
				// Column 4 (Date) sorts on its numeric data-order attribute; see the <td>.
				{ targets: [4], type: 'num' },
				<?php if (!empty($CanAdminPark)): ?>
				{ targets: [-1], orderable: false, searchable: false },
				<?php endif; ?>
			],
			pageLength: 25,
			scrollX: true,
			dom: "<'ork-dt-top'lf>rt<'ork-dt-bot'ip>",
			lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
			language: { searchPlaceholder: 'Search…', search: '', lengthMenu: 'Show _MENU_' }
		});
	}
	window.pkRecPrint = function() { if (window.pkRecDT) window.recsExportPrint(window.pkRecDT, 'Award Recommendations \u2014 <?= htmlspecialchars(addslashes($park_name)) ?>'); };
window.pkRecCsv   = function() { if (window.pkRecDT) window.recsExportCsv(window.pkRecDT, 'recs-<?= preg_replace('/[^a-z0-9]+/i', '-', $park_name) ?>.csv'); };
	initEmailSpellCheck('pk-addplayer-email', 'pk-addplayer-email-suggestion');
});
window.pkUsernameCheck = initUsernameAvailabilityCheck({
	inputId:     'pk-addplayer-username',
	statusId:    'pk-addplayer-username-status',
	submitBtnId: 'pk-addplayer-submit',
	endpointUrl: '<?= UIR ?>PlayerAjax/check_username',
	gateMode:    'soft'  // host form has its own required/min-length validation
});
// Patch the modal-open function so a stale "X is taken" doesn't linger across
// closes. Defined in revised.js; we wrap to call reset() after the original.
(function() {
	var _origOpen = window.pkOpenAddPlayerModal;
	if (typeof _origOpen !== 'function') return;
	window.pkOpenAddPlayerModal = function() {
		var r = _origOpen.apply(this, arguments);
		if (window.pkUsernameCheck && window.pkUsernameCheck.reset) window.pkUsernameCheck.reset();
		return r;
	};
})();
</script>

<?php if (!empty($IsLoggedIn)): ?>
<script>
window.OrkRsCfg = {
	uir:         '<?= UIR ?>',
	userId:      <?= (int)$this->__session->user_id ?>,
	userPersona: <?= json_encode($this->__session->persona ?? '') ?>,
	reload:      function() { location.reload(); }
};
</script>
<?php include __DIR__ . '/_recommendation_seconds_assets.tpl'; ?>
<?php include __DIR__ . '/_monarchy_only_assets.tpl'; ?>
<?php endif; ?>
<?php if (!empty($CanBonusCredits)): ?>
<script>
window.OrkBcCfg = {
	uir:       '<?= UIR ?>',
	scopeType: 'park',
	scopeId:   <?= (int)($park_id ?? 0) ?>,
	scopeName: <?= json_encode($park_name ?? '') ?>,
	kingdomId: <?= (int)($kingdom_id ?? 0) ?>
};
</script>
<?php include __DIR__ . '/_bonus_credit_assets.tpl'; ?>
<?php endif; ?>
<?php /* Award Info modal for the closed-recs panel's granted rows ((i) button). */ ?>
<?php include __DIR__ . '/_award_info_modal.tpl'; ?>
