<?php
	require_once(DIR_LIB . 'Parsedown.php');

	// Author-supplied links point off-site; losing the event page mid-read is
	// disorienting, so every generated anchor opens in a new tab. rel guards
	// against tabnabbing via window.opener.
	function ev_link_new_tab(string $html): string {
		return preg_replace('/<a\s+href=/i', '<a target="_blank" rel="noopener noreferrer" href=', $html);
	}

	function ev_markdown(string $text): string {
		$html = (new Parsedown())->setSafeMode(true)->setBreaksEnabled(true)->text($text);
		return ev_link_new_tab(preg_replace('/<img[^>]*>/i', '', $html));
	}

	// Escape plain text and turn bare http/https URLs into new-tab links.
	// For description fields that are NOT markdown (schedule items), so that a
	// pasted URL is clickable instead of a wall of unusable text.
	//
	// Splitting on the URL first — rather than escaping up front — keeps '&' in
	// query strings intact; escaping first would leave '&amp;' inside the match
	// and corrupt the href. Only http/https ever matches, so 'javascript:' and
	// friends can never become an anchor.
	function ev_autolink(string $text): string {
		$parts = preg_split('~(https?://[^\s<>"\'`]+)~i', (string)$text, -1, PREG_SPLIT_DELIM_CAPTURE);
		if ($parts === false) {
			return htmlspecialchars((string)$text);
		}
		$out = '';
		foreach ($parts as $i => $part) {
			if ($i % 2 === 0) {
				$out .= htmlspecialchars($part);
				continue;
			}
			// Trailing punctuation almost always belongs to the sentence, not the
			// URL — "(https://example.com/x)" should not link the closing paren.
			$tail = '';
			while ($part !== '') {
				$last = substr($part, -1);
				if (strpos('.,;:!?', $last) !== false) {
					$tail = $last . $tail;
					$part = substr($part, 0, -1);
					continue;
				}
				// Keep balanced parens (Wikipedia-style URLs); drop an unmatched closer.
				if ($last === ')' && substr_count($part, ')') > substr_count($part, '(')) {
					$tail = $last . $tail;
					$part = substr($part, 0, -1);
					continue;
				}
				break;
			}
			if ($part === '') {
				$out .= htmlspecialchars($tail);
				continue;
			}
			$out .= '<a href="' . htmlspecialchars($part, ENT_QUOTES)
				. '" target="_blank" rel="noopener noreferrer">'
				. htmlspecialchars($part) . '</a>' . htmlspecialchars($tail);
		}
		return $out;
	}

	// ---- Normalize data ----
	$info      = $EventInfo   ?? [];
	$cd        = $EventDetail ?? [];
	$eventId   = (int)($event_id  ?? 0);
	$detailId  = (int)($detail_id ?? 0);
	$loggedIn  = $LoggedIn ?? false;

	$eventName   = htmlspecialchars($info['Name'] ?? 'Event');
	$hasHeraldry = !empty($info['HasHeraldry']);
	$heraldryFile = $hasHeraldry ? Common::resolve_image_ext(DIR_EVENT_HERALDRY, sprintf('%05d', $eventId)) : '00000.jpg';
	$heraldryFs   = DIR_EVENT_HERALDRY . $heraldryFile;
	$heraldryVer  = ($hasHeraldry && file_exists($heraldryFs)) ? '?v=' . filemtime($heraldryFs) : '';
	$heraldryUrl  = HTTP_EVENT_HERALDRY . $heraldryFile . $heraldryVer;

	$hasBanner       = !empty($info['HasBanner']);
	$bannerShowLogo  = !isset($info['BannerShowLogo']) || (int)$info['BannerShowLogo'] !== 0;
	$bannerVignette  = !isset($info['BannerVignette']) || (int)$info['BannerVignette'] !== 0;
	$bannerOffsetX   = isset($info['BannerOffsetX']) ? max(0, min(100, (int)$info['BannerOffsetX'])) : 50;
	$bannerOffsetY   = isset($info['BannerOffsetY']) ? max(0, min(100, (int)$info['BannerOffsetY'])) : 50;
	$bannerUrl       = '';
	if ($hasBanner) {
		$bannerFile = Common::resolve_image_ext(DIR_EVENT_BANNER, sprintf('%05d', $eventId));
		$bannerFs   = DIR_EVENT_BANNER . $bannerFile;
		if (file_exists($bannerFs)) {
			$bannerUrl = HTTP_EVENT_BANNER . $bannerFile . '?v=' . filemtime($bannerFs);
		}
	}

	$kingdomId   = (int)($info['KingdomId'] ?? 0);
	$kingdomName = htmlspecialchars($info['KingdomName'] ?? '');
	$parkId      = (int)($info['ParkId']    ?? 0);
	$parkName    = htmlspecialchars($info['ParkName']    ?? '');
	$atParkId    = (int)($cd['AtParkId']   ?? 0);
	$atParkName  = htmlspecialchars($AtParkName         ?? '');
	$unitId      = (int)($info['UnitId']    ?? 0);
	$unitName    = htmlspecialchars($info['Unit']        ?? '');
	$mundaneId   = (int)($info['MundaneId'] ?? 0);
	$persona     = htmlspecialchars($info['Persona']     ?? '');

	$isUpcoming    = $IsUpcoming     ?? false;
	$isOngoing     = $IsOngoing      ?? false;
	$attendeeCount = $AttendanceCount ?? 0;
	$mapLink       = $MapLink        ?? '';

	$eventStart  = $cd['EventStart']  ?? null;
	$eventEnd    = $cd['EventEnd']    ?? null;
	$price       = (float)($cd['Price'] ?? 0);
	$eventFees   = $EventFees ?? [];
	$description = $cd['Description'] ?? '';
	$hasDescription = !empty(trim($description));
	$websiteUrl  = $cd['Url']     ?? '';
	$websiteName = $cd['UrlName'] ?? '';
	$mapUrlName  = $cd['MapUrlName'] ?? '';
	$mapUrl      = $cd['MapUrl']     ?? '';
	$address    = $cd['Address']    ?? '';
	$city       = $cd['City']       ?? '';
	$province   = $cd['Province']   ?? '';
	$postalCode = $cd['PostalCode'] ?? '';
	$country    = $cd['Country']    ?? '';
	// Trimmed substring dedupe: include each component only if it isn't already contained
	// (case-insensitive) within $address. Handles map-picker addresses that already embed
	// city/province/country without relying on a fragile comma-count heuristic.
	$_parts = [];
	if (trim($address) !== '') $_parts[] = trim($address);
	$_addrLower = strtolower((string)$address);
	if (trim($city) !== '' && stripos($_addrLower, strtolower(trim($city))) === false) $_parts[] = trim($city);
	if (trim($province) !== '' && stripos($_addrLower, strtolower(trim($province))) === false) $_parts[] = trim($province);
	if (trim($country) !== '' && stripos($_addrLower, strtolower(trim($country))) === false) $_parts[] = trim($country);
	$locationDisplay = implode(', ', $_parts);
	$mapQueryAddress = implode(', ', array_filter([$address, $city, $province, $postalCode, $country]));

	$eventType = $cd['EventType'] ?? '';
	$externalLinks = $ExternalLinks ?? [];

	// Park address fallback (used when event has no address)
	$atParkAddress    = trim($AtParkAddress    ?? '');
	$atParkCity       = trim($AtParkCity       ?? '');
	$atParkProvince   = trim($AtParkProvince   ?? '');
	$atParkPostalCode = trim($AtParkPostalCode ?? '');
	// Prefer the park's street address ("123 Main St, City, ST") and fall back to "City, Province".
	// City/province are skipped when the street field already embeds them (same dedupe as above).
	$locationFallback = '';
	// The occurrence form defaults Country to "United States", so a country alone is not a real location.
	$_countryOnly = (trim($address) === '' && trim($city) === '' && trim($province) === '');
	if ((!$locationDisplay || $_countryOnly) && ($atParkAddress || $atParkCity || $atParkProvince)) {
		$_fbParts = [];
		$_fbLower = strtolower($atParkAddress);
		if ($atParkAddress !== '') $_fbParts[] = $atParkAddress;
		if ($atParkCity !== '' && ($atParkAddress === '' || stripos($_fbLower, strtolower($atParkCity)) === false)) $_fbParts[] = $atParkCity;
		// A map-picker address that already names the city also carries the state ("WA 98662, USA"), so
		// don't append the spelled-out province after it.
		$_fbHasCity = ($atParkAddress !== '' && $atParkCity !== '' && stripos($_fbLower, strtolower($atParkCity)) !== false);
		if ($atParkProvince !== '' && ($atParkAddress === '' || (!$_fbHasCity && stripos($_fbLower, strtolower($atParkProvince)) === false))) $_fbParts[] = $atParkProvince;
		$locationFallback = implode(', ', $_fbParts);
		if (!$mapQueryAddress || $_countryOnly) $mapQueryAddress = implode(', ', array_filter([$atParkAddress, $atParkCity, $atParkProvince, $atParkPostalCode]));
	}

	// Park map link fallback: parse park location JSON when event has no map link
	if (!$mapLink && $locationFallback) {
		$_parkLoc = @json_decode(stripslashes((string)($AtParkLocation ?? '')));
		if ($_parkLoc) {
			$_parkPt = isset($_parkLoc->location) ? $_parkLoc->location
				: (isset($_parkLoc->bounds->northeast) ? $_parkLoc->bounds->northeast : null);
			if ($_parkPt && is_numeric($_parkPt->lat ?? null))
				$mapLink = 'https://maps.google.com/maps?q=@' . $_parkPt->lat . ',' . $_parkPt->lng;
		}
	}

	// Duration
	$durationLabel = '';
	if ( $eventStart && $eventEnd ) {
		$startTs = strtotime($eventStart);
		$endTs   = strtotime($eventEnd);
		if ( $endTs > $startTs ) {
			$days = (int)ceil(($endTs - $startTs) / 86400);
			$durationLabel = $days . ' day' . ($days == 1 ? '' : 's');
		}
	}

	// [TOURNAMENTS HIDDEN]
	$tournaments  = [];
	$tourneyCount = 0;
	$attendanceList = $AttendanceReport['Attendance'] ?? [];
	$checkedInIds   = array_flip(array_column($attendanceList, 'MundaneId'));
	$attendanceForm = $Attendance_event ?? [];

	$defaultKingdomName = $DefaultKingdomName       ?? '';
	$defaultKingdomId   = $DefaultKingdomId         ?? 0;
	$defaultParkName    = $DefaultParkName          ?? '';
	$defaultParkId      = $DefaultParkId            ?? 0;
	$defaultCredits     = $DefaultAttendanceCredits ?? 1;

	// Detect attendance-date mismatch: event is in the future but attendance dates are all in the past
	$attDateMismatch = false;
	if (!empty($attendanceList) && $eventStart && strtotime($eventStart) > time()) {
		$allPast = true;
		foreach ($attendanceList as $_ar) {
			if (!empty($_ar['Date']) && strtotime($_ar['Date']) >= strtotime(date('Y-m-d'))) {
				$allPast = false;
				break;
			}
		}
		$attDateMismatch = $allPast;
	}

	$reconciled    = isset($_GET['reconciled']);
	$rsvpCounts    = is_array($RsvpCount ?? null) ? $RsvpCount : ['going' => 0, 'interested' => 0, 'total' => (int)($RsvpCount ?? 0)];
	$rsvpCount     = $rsvpCounts['total'];
	$userAttending = $UserAttending ?? false; // false or 'going' or 'interested'
	$rsvpList      = $RsvpList ?? [];
	$scheduleList  = $ScheduleList ?? [];
	$scheduleCount = count($scheduleList);
	$mealList       = $MealList ?? [];
	$mealCount      = count($mealList);
	$dietarySummary = $DietarySummary ?? null;
	$canManage           = $CanManageEvent ?? false;
	$canManageAttendance = $CanManageAttendance ?? false;
	$canManageSchedule   = $CanManageSchedule ?? false;
	$canManageFeast      = $CanManageFeast ?? false;
	// Can manage the feast but not the schedule: the schedule form opens for feast
	// items only (Feast and Food as primary or secondary), with the categories locked.
	$evFeastOnly         = $canManageFeast && !$canManageSchedule;
	$canManageStaff = $canManage || $canManageAttendance;
	$canDelete           = ($attendeeCount === 0 && $rsvpCount === 0);

	// Date badge label
	$startLabel = $eventStart ? date('M j, Y', strtotime($eventStart)) : '';
	$endLabel   = $eventEnd   ? date('M j, Y', strtotime($eventEnd))   : '';
	$dateBadgeText = $startLabel;
	if ( $endLabel && $endLabel !== $startLabel ) $dateBadgeText .= ' – ' . $endLabel;

	// Past-event check (date only, ignoring time)
	$_refDateStr  = $eventEnd ?: $eventStart;
	$isPastEvent  = $_refDateStr && (strtotime(date('Y-m-d', strtotime($_refDateStr))) < strtotime(date('Y-m-d')));
	// Sign-in date for every check-in path on this page (Attendance tab form,
	// RSVP quick check-in, RSVP check-in modal): today during the event, else day one.
	$evAttendanceDate = Event::DefaultAttendanceDate($eventStart, $eventEnd);
	// 24-hour check-in window
	$checkinOpenTs    = $eventStart ? strtotime($eventStart) - 86400 : 0;
	$checkinOpen      = !$isUpcoming || !$checkinOpenTs || time() >= $checkinOpenTs;
	$checkinOpenLabel = $checkinOpenTs ? date('D, M j, Y \\a\\t g:i A T', $checkinOpenTs) : '';

	// Calendar-enhancements R2: status
	$evtStatus       = $EventStatus      ?? 'published';
	$evtIsDraft      = ($evtStatus === 'draft');
	// The event as a whole: its visibility, logo and banner.
	$evtCanEditStat  = !empty($EventCanEditStatus);
	// This occurrence: scheduled | cancelled | postponed
	$evOccStatus     = $OccurrenceStatus     ?? 'scheduled';
	$evOccNote       = $OccurrenceStatusNote ?? '';
	$evIsCancelled   = ($evOccStatus === 'cancelled');
	$checkinOpen     = $checkinOpen && !$evIsCancelled;
	// Officers and staff only: everyone's tickets, and those who have one but no RSVP.
	$gateTickets     = $GateTickets ?? [];
	$paidNoRsvp      = array_filter($gateTickets, fn ($t) => $t['Rsvp'] === '');
	$myTicket        = $MyTicket ?? null;
?>

<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/event-board.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/event-board.css') ?>">
<style>
.ev-share-btn { display:inline-flex; align-items:center; gap:7px; padding:7px 13px; border-radius:7px;
	border:1px solid #c9ced6; background:#f3f5f8; color:#2d3748; font-size:13px; font-weight:600;
	cursor:pointer; line-height:1; transition:background .15s,border-color .15s; }
.ev-share-btn:hover { background:#e8ecf1; border-color:#aab2bd; }
.ev-share-btn.is-shared { background:#e6f4ea; border-color:#9bd3ad; color:#1f6b3a; }
.ev-share-wrap { position:relative; display:inline-block; }
.ev-share-menu { position:absolute; z-index:50; top:calc(100% + 6px); left:0; min-width:220px;
	background:#fff; border:1px solid #d4d9e0; border-radius:8px; box-shadow:0 6px 22px rgba(0,0,0,.14);
	padding:6px; }
.ev-share-row { display:flex; align-items:center; gap:9px; padding:8px 9px; border-radius:6px;
	font-size:13px; color:#2d3748; cursor:pointer; }
.ev-share-row:hover { background:#f1f4f8; }
.ev-share-row input { width:15px; height:15px; cursor:pointer; }
html[data-theme="dark"] .ev-share-btn { background:#2a2f37; border-color:#444b56; color:#e3e7ee; }
html[data-theme="dark"] .ev-share-btn:hover { background:#333a44; border-color:#566070; }
html[data-theme="dark"] .ev-share-btn.is-shared { background:#1f3a29; border-color:#2f6b45; color:#9be3b4; }
/* Already-shared: hovering (or keyboard focus) reveals a red "Stop Sharing?" affordance; clicking unshares.
   The resting label stays in flow (visibility, not display) so the button keeps its width: the hero
   row is right-aligned, and a button that shrinks on hover slides out from under the pointer, so the
   left half could never be clicked. The stop label is overlaid, centred, on the same footprint. */
.ev-share-btn.is-shared { position:relative; }
.ev-share-btn .ev-share-stop-label { display:none; position:absolute; inset:0; align-items:center; justify-content:center; gap:7px; }
.ev-share-btn.is-shared:hover,
.ev-share-btn.is-shared:focus-visible { background:#fdeaea; border-color:#e2a3a3; color:#b02a2a; }
.ev-share-btn.is-shared:hover .ev-share-ic-on, .ev-share-btn.is-shared:hover .ev-share-label,
.ev-share-btn.is-shared:focus-visible .ev-share-ic-on, .ev-share-btn.is-shared:focus-visible .ev-share-label { visibility:hidden; }
.ev-share-btn.is-shared:hover .ev-share-stop-label,
.ev-share-btn.is-shared:focus-visible .ev-share-stop-label { display:inline-flex; }
html[data-theme="dark"] .ev-share-btn.is-shared:hover,
html[data-theme="dark"] .ev-share-btn.is-shared:focus-visible { background:#3a1f1f; border-color:#7a3a3a; color:#f3a6a6; }
html[data-theme="dark"] .ev-share-menu { background:#23272e; border-color:#3a414b; box-shadow:0 6px 22px rgba(0,0,0,.5); }
html[data-theme="dark"] .ev-share-row { color:#e3e7ee; }
html[data-theme="dark"] .ev-share-row:hover { background:#2d333c; }
/* Kingdoms this event has been shared INTO (shown to the event's own managers). */
.ev-sharedinto { display:flex; align-items:center; flex-wrap:wrap; gap:8px; margin:10px 0 0;
	font-size:12.5px; color:#4a5568; }
.ev-sharedinto-head { font-weight:600; color:#2d3748; }
.ev-sharedinto-head i { margin-right:5px; opacity:.7; }
.ev-sharedinto-list { display:flex; flex-wrap:wrap; gap:6px; }
.ev-sharedinto-chip { display:inline-flex; align-items:center; gap:6px; padding:3px 5px 3px 9px;
	border:1px solid #9bd3ad; background:#e6f4ea; color:#1f6b3a; border-radius:999px; font-weight:600; }
.ev-sharedinto-revoke { display:inline-flex; align-items:center; justify-content:center;
	width:18px; height:18px; padding:0; border:none; border-radius:50%; cursor:pointer;
	background:transparent; color:#1f6b3a; font-size:11px; line-height:1;
	transition:background .15s, color .15s; }
.ev-sharedinto-revoke:hover, .ev-sharedinto-revoke:focus-visible { background:#fdeaea; color:#b02a2a; }
.ev-sharedinto-revoke[disabled] { opacity:.5; cursor:default; }
html[data-theme="dark"] .ev-sharedinto { color:#b6bdc9; }
html[data-theme="dark"] .ev-sharedinto-head { color:#e3e7ee; }
html[data-theme="dark"] .ev-sharedinto-chip { background:#1f3a29; border-color:#2f6b45; color:#9be3b4; }
html[data-theme="dark"] .ev-sharedinto-revoke { color:#9be3b4; }
html[data-theme="dark"] .ev-sharedinto-revoke:hover,
html[data-theme="dark"] .ev-sharedinto-revoke:focus-visible { background:#3a1f1f; color:#f3a6a6; }
.ev-export-bar { display: flex; justify-content: flex-end; gap: 6px; margin-bottom: 10px; }
.ev-checkin-locked { display:flex; align-items:flex-start; gap:10px; background:#fffbeb; border:1px solid #f6e05e; border-radius:7px; padding:11px 14px; margin-bottom:14px; font-size:13px; color:#744210; line-height:1.45; }
.ev-checkin-locked i { color:#d69e2e; margin-top:1px; flex-shrink:0; }
.ev-icon-btn { background: #fff; border: 1px solid var(--ork-border); border-radius: 5px; padding: 5px 9px; font-size: 13px; color: var(--ork-text-body); cursor: pointer; transition: background .15s, border-color .15s; line-height: 1; }
.ev-icon-btn:hover { background: var(--ork-surface-hover); border-color: #cbd5e0; }
.ev-modal-btn-delete {
	background: #fff0f0; border: 1px solid #fc8181; color: #c53030;
	padding: 8px 14px; border-radius: 5px; font-size: 13px; font-weight: 600;
	cursor: pointer; transition: background .15s, border-color .15s;
}
.ev-modal-btn-delete:hover:not(:disabled) { background: #fed7d7; border-color: var(--ork-red-danger); }
.ev-modal-btn-delete-disabled { opacity: .45; cursor: not-allowed; }
.ev-del-detail-wrap { position: relative; display: inline-block; }
.ev-del-detail-tooltip {
	display: none; position: fixed; background: #1a202c; color: #fff; font-size: 12px;
	padding: 6px 11px; border-radius: 4px; white-space: nowrap;
	pointer-events: none; z-index: 9999; box-shadow: 0 2px 8px rgba(0,0,0,.25);
	transform: translateX(0) translateY(calc(-100% - 8px));
}
.ev-del-detail-tooltip::after {
	content: ''; position: absolute; top: 100%; left: 14px;
	border: 5px solid transparent; border-top-color: #1a202c;
}
.ev-del-detail-wrap:hover .ev-del-detail-tooltip { display: block; }
@keyframes ev-credits-pulse {
	0%   { box-shadow: 0 0 0 0 rgba(66,153,225,.7); border-color: #4299e1; }
	60%  { box-shadow: 0 0 0 6px rgba(66,153,225,0); border-color: #4299e1; }
	100% { box-shadow: 0 0 0 0 rgba(66,153,225,0); border-color: var(--ork-border); }
}
.ev-credits-pulse { animation: ev-credits-pulse 1s ease-out; }
/* Sign-in link modal */
#ev-signin-link-overlay { display:none; position:fixed; inset:0; background:rgba(0,0,0,0.55); z-index:9050; align-items:center; justify-content:center; }
#ev-signin-link-overlay.ev-open { display:flex; }
.ev-signin-link-modal { background:var(--ork-card-bg); border-radius:12px; box-shadow:0 8px 32px rgba(0,0,0,0.22); width:min(520px, calc(100vw - 32px)); max-height:calc(100vh - 40px); max-height:calc(100dvh - 40px); overflow:auto; }
.ev-signin-link-modal-header { display:flex; align-items:center; justify-content:space-between; padding:14px 18px; border-bottom:1px solid var(--ork-divider); background:var(--ork-bg-secondary); font-size:15px; font-weight:700; color:#2d3748; }
.ev-signin-link-close { background:none; border:none; font-size:22px; color:#718096; cursor:pointer; padding:0 4px; line-height:1; }
.ev-signin-link-modal-body { padding:18px 22px 22px; }
.ev-signin-link-blurb { margin:0 0 14px; font-size:13px; color:#4a5568; line-height:1.5; }
.ev-signin-link-row { display:flex; gap:12px; flex-wrap:wrap; align-items:flex-end; }
.ev-signin-link-field { display:flex; flex-direction:column; }
.ev-signin-link-field label { font-size:11px; font-weight:700; color:#718096; text-transform:uppercase; letter-spacing:.04em; margin-bottom:4px; }
.ev-signin-link-field input { padding:6px 9px; border:1px solid var(--ork-input-border); border-radius:5px; font-size:13px; width:120px; background:var(--ork-input-bg); }
.ev-signin-link-hint { margin-top:8px; font-size:11px; color:#718096; }
.ev-signin-link-url-row { display:flex; gap:6px; align-items:center; margin-top:12px; }
.ev-signin-link-url-row input { flex:1; min-width:0; font-size:12px; padding:6px 8px; border:1px solid var(--ork-input-border); border-radius:4px; background:var(--ork-input-bg); }
.ev-signin-link-field input:focus, .ev-signin-link-url-row input:focus { background:var(--ork-card-bg); }
#ev-signin-link-expires { margin-top:6px; font-size:11px; color:#718096; }
.ev-signin-feedback { margin-top:12px; padding:8px 12px; border-radius:6px; font-size:13px; }
.ev-signin-feedback.ev-signin-ok  { background:#f0fff4; border:1px solid #c6f6d5; color:#276749; }
.ev-signin-feedback.ev-signin-err { background:#fff5f5; border:1px solid #fed7d7; color:#c53030; }
#ev-signin-links-wrap { margin-top:14px; border-top:1px solid var(--ork-divider); padding-top:10px; }
#ev-signin-links-toggle { background:none; border:none; padding:0; cursor:pointer; font-size:12px; color:#4a5568; display:flex; align-items:center; gap:6px; }
#ev-signin-links-chevron { font-size:10px; transition:transform .15s; }
#ev-signin-links-loading, #ev-signin-links-empty { font-size:12px; color:#a0aec0; padding:4px 0; }
#ev-signin-links-table { width:100%; border-collapse:collapse; font-size:12px; margin-top:6px; }
#ev-signin-links-table th { color:#718096; text-align:left; padding:4px 6px; font-weight:600; }
#ev-signin-links-table td { color:#4a5568; }
/* QR modal */
#ev-qr-overlay { display:none; position:fixed; inset:0; background:rgba(0,0,0,0.55); z-index:var(--z-modal-top); align-items:center; justify-content:center; }
#ev-qr-overlay .ev-qr-box { background:var(--ork-card-bg); border-radius:12px; padding:28px 28px 20px; box-shadow:0 8px 32px rgba(0,0,0,0.22); max-width:320px; width:calc(100vw - 40px); text-align:center; }
#ev-qr-img { width:220px; height:220px; border:1px solid #e2e8f0; border-radius:6px; display:block; margin:0 auto 14px; }
.ev-rsvp-th-tooltip { position:relative; display:inline-block; cursor:default; }
.ev-rsvp-th-tooltip .ev-rsvp-th-tip {
	display:none; position:fixed; background:#1a202c; color:#fff; font-size:12px;
	padding:7px 11px; border-radius:4px; white-space:normal; max-width:280px; line-height:1.45;
	pointer-events:none; z-index:9999; box-shadow:0 2px 8px rgba(0,0,0,.25);
	transform:translateX(-50%) translateY(calc(-100% - 8px));
}
.ev-rsvp-th-tooltip:hover .ev-rsvp-th-tip { display:block; }
/* Heraldry edit button — corner target, mirrors player .pn-img-edit-btn.
   The logo image itself is a .heraldry-img lightbox trigger; this small
   button is the only edit affordance (frame no longer clicks-to-edit). */
.ev-heraldry-frame { position: relative; }
.ev-heraldry-edit-btn {
	position: absolute;
	bottom: 6px;
	right: 6px;
	width: 26px;
	height: 26px;
	background: rgba(0,0,0,0.62);
	border-radius: 50%;
	border: none;
	display: flex;
	align-items: center;
	justify-content: center;
	opacity: 0;
	transition: opacity 0.18s, background 0.15s;
	cursor: pointer;
	z-index: 2;
	padding: 0;
	line-height: 1;
}
.ev-heraldry-frame:hover .ev-heraldry-edit-btn { opacity: 1; }
.ev-heraldry-edit-btn:hover { background: rgba(44,82,130,0.9); }
.ev-heraldry-edit-btn i { color: #fff; font-size: 12px; pointer-events: none; }
/* Image upload modal */
.ev-img-overlay {
	display: none; position: fixed; inset: 0; background: rgba(0,0,0,.55);
	z-index: 1500; align-items: center; justify-content: center;
}
.ev-img-overlay.ev-open { display: flex; }
.ev-img-modal {
	background: var(--ork-card-bg); border-radius: 10px; width: min(520px, 96vw);
	box-shadow: 0 8px 32px rgba(0,0,0,.22); overflow: hidden;
}
.ev-img-modal-header {
	display: flex; align-items: center; justify-content: space-between;
	padding: 14px 18px; border-bottom: 1px solid var(--ork-divider); background: var(--ork-bg-secondary);
}
.ev-img-modal-title { font-size: 15px; font-weight: 700; color: #2d3748; margin: 0; }
.ev-img-close-btn { background: none; border: none; font-size: 20px; color: var(--ork-text-muted); cursor: pointer; padding: 0 4px; }
.ev-img-modal-body { padding: 20px 22px; }
.ev-upload-area {
	display: flex; flex-direction: column; align-items: center; gap: 8px;
	border: 2px dashed var(--ork-input-border); border-radius: 8px; padding: 28px 20px;
	cursor: pointer; color: var(--ork-text-body); font-size: 14px; text-align: center;
	transition: border-color .15s, background .15s;
}
.ev-upload-area:hover { border-color: #4299e1; background: #ebf8ff; }
.ev-upload-icon { font-size: 32px; color: var(--ork-text-hint); }
.ev-upload-area small { font-size: 12px; color: var(--ork-text-hint); }
.ev-img-step-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 14px; }
/* Buttons on white modal surfaces. The base .ev-btn-outline / .ev-btn-white are hero-bar
   styles (white text, white fill) and vanish on the logo/banner modals and modal footers. */
.ev-img-modal .ev-btn-outline,
.ev-modal-footer .ev-btn-outline { background: var(--ork-card-bg); color: var(--ork-text); border-color: var(--ork-input-border); }
.ev-img-modal .ev-btn-outline:hover,
.ev-modal-footer .ev-btn-outline:hover { background: var(--ork-bg-inset); }
.ev-modal-footer .ev-sched-delete-btn { color: #c53030; border-color: #c53030; margin-right: 8px; }
.ev-modal-footer .ev-sched-delete-btn:hover { background: rgba(197, 48, 48, .08); }
html[data-theme="dark"] .ev-modal-footer .ev-sched-delete-btn { color: #fc8181; border-color: #fc8181; }
html[data-theme="dark"] .ev-modal-footer .ev-sched-delete-btn:hover { background: rgba(252, 129, 129, .12); }
.ev-img-modal .ev-btn-white { background: #2b6cb0; color: #fff; border: 1px solid #2b6cb0; }
.ev-img-modal .ev-btn-white:hover { background: #2c5282; border-color: #2c5282; }
html[data-theme="dark"] .ev-img-modal .ev-btn-outline,
html[data-theme="dark"] .ev-modal-footer .ev-btn-outline { background: var(--ork-bg-secondary); color: var(--ork-text); border-color: var(--ork-border); }
html[data-theme="dark"] .ev-img-modal .ev-btn-outline:hover,
html[data-theme="dark"] .ev-modal-footer .ev-btn-outline:hover { background: var(--ork-bg-tertiary); }
html[data-theme="dark"] .ev-img-modal .ev-btn-white { background: #2b6cb0; color: #fff; border-color: #2b6cb0; }
html[data-theme="dark"] .ev-img-modal .ev-btn-white:hover { background: #2c5282; border-color: #2c5282; }
.ev-crop-wrap { overflow: auto; max-height: 360px; display: flex; justify-content: center; }
.ev-img-form-error { background: #fff5f5; border: 1px solid #feb2b2; color: #c53030; padding: 8px 12px; border-radius: 5px; font-size: 13px; margin-top: 8px; }
/* Same treatment as .ev-img-form-error — the schedule / meal modal was
   applying an unstyled class name, rendering the "Please enter a title."
   error as bare text that people missed. */
.ev-modal-error { background: #fff5f5; border: 1px solid #feb2b2; color: #c53030; padding: 8px 12px; border-radius: 5px; font-size: 13px; margin-top: 8px; font-weight: 600; }
.ev-modal-error i { margin-right: 6px; }
.ev-fp-title { background: #2b6cb0; color: #fff; font-size: 12px; font-weight: 700; padding: 6px 12px; text-align: center; letter-spacing: .04em; }
/* ── Edit Attendance Modal ─────────────────────── */
.att-edit-overlay { display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:9990; align-items:center; justify-content:center; }
.att-edit-overlay.att-edit-open { display:flex; }
.att-edit-modal { background:var(--ork-card-bg); border-radius:10px; box-shadow:0 20px 60px rgba(0,0,0,.3); width:360px; max-width:96vw; }
.att-edit-modal-header { background:#1e1b4b; color:#fff; padding:14px 18px; border-radius:10px 10px 0 0; display:flex; align-items:center; justify-content:space-between; }
.att-edit-modal-title { font-size:.9rem; font-weight:700; display:flex; align-items:center; gap:8px; }
.att-edit-modal-close { background:none; border:none; color:rgba(255,255,255,.7); font-size:1.2rem; cursor:pointer; padding:0 2px; line-height:1; }
.att-edit-modal-close:hover { color:#fff; }
.att-edit-modal-body { padding:18px 18px 10px; }
.att-edit-field { margin-bottom:14px; }
.att-edit-label { display:block; font-size:.72rem; font-weight:600; color:#6b7280; text-transform:uppercase; letter-spacing:.04em; margin-bottom:4px; }
.att-edit-input, .att-edit-select { width:100%; padding:7px 10px; border:1px solid var(--ork-input-border); border-radius:6px; font-size:.87rem; color:#111827; background:var(--ork-input-bg); box-sizing:border-box; }
.att-edit-input:focus, .att-edit-select:focus { outline:none; border-color:#6366f1; box-shadow:0 0 0 2px rgba(99,102,241,.15); background:var(--ork-card-bg); }
.att-edit-row { display:flex; gap:12px; }
.att-edit-row .att-edit-field { flex:1; }
.att-edit-row .att-edit-field.att-edit-field-sm { flex:0 0 90px; }
.att-edit-feedback { background:#fef2f2; border:1px solid #fca5a5; color:#991b1b; border-radius:6px; padding:8px 12px; font-size:.82rem; margin-bottom:12px; display:none; }
.att-edit-modal-footer { padding:12px 18px; border-top:1px solid var(--ork-divider); display:flex; justify-content:flex-end; gap:8px; }
.att-edit-btn-cancel { padding:7px 16px; background:#f3f4f6; color:#374151; border:1px solid #d1d5db; border-radius:6px; font-size:.85rem; cursor:pointer; }
.att-edit-btn-save { padding:7px 16px; background:#4338ca; color:#fff; border:none; border-radius:6px; font-size:.85rem; font-weight:600; cursor:pointer; }
.att-edit-btn-save:hover:not(:disabled) { background:#3730a3; }
.att-edit-btn-save:disabled { opacity:.5; cursor:not-allowed; }
/* ==============================================   DARK MODE — Eventnew components
   ===================================================== */
html[data-theme="dark"] .ev-checkin-locked { background: #744210; border-color: #975a16; color: #fbd38d; }
html[data-theme="dark"] .ev-checkin-locked i { color: #f6ad55; }
html[data-theme="dark"] .ev-icon-btn { background: var(--ork-bg-secondary); border-color: var(--ork-border); color: var(--ork-text-secondary); }
html[data-theme="dark"] .ev-icon-btn:hover { background: var(--ork-bg-tertiary); border-color: var(--ork-border); }
html[data-theme="dark"] .ev-modal-btn-delete { background: #742a2a; border-color: #9b2c2c; color: #feb2b2; }
html[data-theme="dark"] .ev-modal-btn-delete:hover:not(:disabled) { background: #9b2c2c; }
html[data-theme="dark"] .ev-img-modal { background: var(--ork-card-bg); }
html[data-theme="dark"] .ev-img-modal-header { background: var(--ork-bg-secondary); border-bottom-color: var(--ork-border); }
html[data-theme="dark"] .ev-img-modal-title { color: var(--ork-text); }
html[data-theme="dark"] .ev-img-close-btn { color: var(--ork-text-muted); }
html[data-theme="dark"] .ev-upload-area { border-color: var(--ork-border); color: var(--ork-text-secondary); background: var(--ork-bg-secondary); }
html[data-theme="dark"] .ev-upload-area:hover { border-color: var(--ork-link); background: var(--ork-bg-tertiary); }
html[data-theme="dark"] .ev-upload-icon { color: var(--ork-text-muted); }
html[data-theme="dark"] .ev-img-form-error { background: #742a2a; border-color: #9b2c2c; color: #feb2b2; }
html[data-theme="dark"] .ev-modal-error   { background: #742a2a; border-color: #9b2c2c; color: #feb2b2; }
html[data-theme="dark"] .ev-fp-title { background: #1a365d; color: #90cdf4; }
html[data-theme="dark"] .att-edit-modal { background: var(--ork-card-bg); }
html[data-theme="dark"] .att-edit-label { color: var(--ork-text-muted); }
html[data-theme="dark"] .att-edit-input, html[data-theme="dark"] .att-edit-select { background: var(--ork-input-bg); border-color: var(--ork-input-border); color: var(--ork-text); }
html[data-theme="dark"] .att-edit-feedback { background: #742a2a; border-color: #9b2c2c; color: #feb2b2; }
html[data-theme="dark"] .att-edit-modal-footer { border-top-color: var(--ork-border); }
html[data-theme="dark"] .att-edit-btn-cancel { background: var(--ork-bg-secondary); color: var(--ork-text); border-color: var(--ork-border); }
/* RSVP table: sign-in credits input + waivered tooltip (PR #454) */
html[data-theme="dark"] #ev-rsvp-credits {
	background: var(--ork-input-bg) !important;
	border-color: var(--ork-input-border) !important;
	color: var(--ork-text) !important;
}
html[data-theme="dark"] #ev-rsvp-table thead th label { color: var(--ork-text-muted) !important; }
html[data-theme="dark"] .ev-rsvp-th-tip { background: var(--ork-text, #e2e8f0); color: var(--ork-bg, #1a202c); }

/* Attendance player-search scoped autocomplete */
.ev-att-form .ev-pn-field { position: relative; }
.ev-att-form #ev-PlayerName-results { position: fixed; top: 0; left: 0; right: auto; width: min(320px, calc(100vw - 24px)); max-height: 360px; margin: 0; }
.ev-ac-section { padding: 4px 10px; font-size: 11px; font-weight: 700; letter-spacing: .04em; color: var(--ork-text-muted); background: var(--ork-bg-secondary); text-transform: uppercase; border-bottom: 1px solid var(--ork-divider); }
.ev-ac-empty { padding: 8px 12px; font-size: 13px; color: var(--ork-text-hint); cursor: default; }
html[data-theme="dark"] .ev-ac-section { color: var(--ork-text-muted); background: var(--ork-bg-secondary); border-bottom-color: var(--ork-border); }
html[data-theme="dark"] .ev-ac-empty { color: var(--ork-text-muted); }

/* Schedule pills + day-section table layout */
/* ==============================================   DARK MODE — Schedule tab (list)
   Category palette: darkened, hue-tinted bgs w/ lighter text
   ===================================================== */
html[data-theme="dark"] .ev-sched-day-header {
	color: var(--ork-text); border-bottom-color: var(--ork-border);
	background: transparent; border-top: none; border-left: none; border-right: none;
	padding: 3px 0 5px; border-radius: 0; text-shadow: none;
}
/* Inactive filter pill */
html[data-theme="dark"] .ev-sched-pill-inactive { background: var(--ork-bg-secondary) !important; border-color: var(--ork-border) !important; color: var(--ork-text-muted) !important; }
html[data-theme="dark"] .ev-sched-pill-inactive i { color: var(--ork-text-muted) !important; }

/* List rows: each <tr> carries its category's --evb-soft / --evb-soft-dark (EventPlanning::ScheduleCategories) */
.ev-sched-table tbody tr { background: var(--evb-soft); }
html[data-theme="dark"] .ev-sched-table tbody tr { background: var(--evb-soft-dark); }

/* ==============================================   Flatpickr time picker — obvious up/down carat buttons
   stacked above and below hour & minute inputs using a
   flex column so they don't overlap the input.
   Hour step = 1, minute step = 5 (set via JS opts).
   ===================================================== */
.flatpickr-time { overflow: visible !important; height: auto !important; max-height: none !important; align-items: center !important; min-height: 80px !important; padding: 4px 0 !important; }
.flatpickr-time .numInputWrapper {
	position: relative !important;
	overflow: visible !important;
	display: inline-flex !important;
	flex-direction: column !important;
	align-items: stretch !important;
	justify-content: center !important;
	padding: 0 !important;
	margin: 0 2px !important;
	height: auto !important;
	width: 72px !important;
	gap: 3px !important;
}
.flatpickr-time input.flatpickr-hour,
.flatpickr-time input.flatpickr-minute {
	order: 2 !important;
	font-size: 15px !important;
	font-weight: 700 !important;
	height: 28px !important;
	line-height: 28px !important;
	width: 100% !important;
	text-align: center !important;
	margin: 0 !important;
}
.flatpickr-time .numInputWrapper span.arrowUp,
.flatpickr-time .numInputWrapper span.arrowDown {
	position: static !important;
	display: block !important;
	width: 100% !important;
	height: 18px !important;
	opacity: 1 !important;
	background: #ebf8ff !important;
	border: 1px solid #90cdf4 !important;
	border-radius: 3px !important;
	margin: 0 !important;
	padding: 0 !important;
	cursor: pointer !important;
	transition: background .12s, border-color .12s !important;
	flex-shrink: 0 !important;
}
.flatpickr-time .numInputWrapper span.arrowUp   { order: 1 !important; }
.flatpickr-time .numInputWrapper span.arrowDown { order: 3 !important; }
.flatpickr-time .numInputWrapper span.arrowUp:hover,
.flatpickr-time .numInputWrapper span.arrowDown:hover { background: #bee3f8 !important; border-color: #4299e1 !important; }
.flatpickr-time .numInputWrapper span.arrowUp:after,
.flatpickr-time .numInputWrapper span.arrowDown:after {
	content: '' !important;
	position: absolute !important;
	left: 50% !important;
	transform: translateX(-50%) !important;
	width: 0 !important;
	height: 0 !important;
	border-style: solid !important;
	margin: 0 !important;
	opacity: 1 !important;
	top: auto !important;
	bottom: auto !important;
}
.flatpickr-time .numInputWrapper span.arrowUp:after {
	top: 4px !important;
	border-width: 0 6px 8px 6px !important;
	border-color: transparent transparent #2b6cb0 transparent !important;
}
.flatpickr-time .numInputWrapper span.arrowDown:after {
	bottom: 4px !important;
	border-width: 8px 6px 0 6px !important;
	border-color: #2b6cb0 transparent transparent transparent !important;
}
.flatpickr-time .flatpickr-am-pm { align-self: center !important; }
.flatpickr-time .flatpickr-time-separator { align-self: center !important; line-height: 1 !important; }
/* Dark mode */
html[data-theme="dark"] .flatpickr-time .numInputWrapper span.arrowUp,
html[data-theme="dark"] .flatpickr-time .numInputWrapper span.arrowDown {
	background: #1a365d !important;
	border-color: #2c5282 !important;
}
html[data-theme="dark"] .flatpickr-time .numInputWrapper span.arrowUp:hover,
html[data-theme="dark"] .flatpickr-time .numInputWrapper span.arrowDown:hover {
	background: #2c5282 !important;
	border-color: #4299e1 !important;
}
html[data-theme="dark"] .flatpickr-time .numInputWrapper span.arrowUp:after { border-bottom-color: #90cdf4 !important; }
html[data-theme="dark"] .flatpickr-time .numInputWrapper span.arrowDown:after { border-top-color: #90cdf4 !important; }

/* Sign-in link modal — dark mode */
html[data-theme="dark"] .ev-signin-link-modal { background: var(--ork-card-bg); box-shadow: 0 8px 32px rgba(0,0,0,0.5); }
html[data-theme="dark"] .ev-signin-link-modal-header { background: var(--ork-bg-secondary); border-bottom-color: var(--ork-border); color: var(--ork-text); }
html[data-theme="dark"] .ev-signin-link-close { color: var(--ork-text-muted); }
html[data-theme="dark"] .ev-signin-link-close:hover { color: var(--ork-text); }
html[data-theme="dark"] .ev-signin-link-blurb { color: var(--ork-text-secondary); }
html[data-theme="dark"] .ev-signin-link-field label { color: var(--ork-text-muted); }
html[data-theme="dark"] .ev-signin-link-field input,
html[data-theme="dark"] .ev-signin-link-url-row input { background: var(--ork-input-bg); border-color: var(--ork-input-border); color: var(--ork-text); }
html[data-theme="dark"] .ev-signin-link-hint { color: var(--ork-text-muted); }
html[data-theme="dark"] #ev-signin-link-expires { color: var(--ork-text-muted); }
html[data-theme="dark"] #ev-signin-links-wrap { border-top-color: var(--ork-border); }
html[data-theme="dark"] #ev-signin-links-toggle { color: var(--ork-text-secondary); }
html[data-theme="dark"] #ev-signin-links-loading,
html[data-theme="dark"] #ev-signin-links-empty { color: var(--ork-text-muted); }
html[data-theme="dark"] #ev-signin-links-table th { color: var(--ork-text-secondary); }
html[data-theme="dark"] #ev-signin-links-table td { color: var(--ork-text); border-color: var(--ork-border); }
/* "Active Links" section label uses inline #4a5568 which is unreadable
   on the dark modal background — promote it to bright body text. */
html[data-theme="dark"] #ev-signin-links-wrap > div:first-child { color: var(--ork-text) !important; }
html[data-theme="dark"] #ev-signin-links-count { color: var(--ork-text-muted) !important; }

/* QR modal — dark mode */
html[data-theme="dark"] #ev-qr-overlay .ev-qr-box { background: var(--ork-card-bg); color: var(--ork-text); box-shadow: 0 8px 32px rgba(0,0,0,0.5); }
html[data-theme="dark"] #ev-qr-img { border-color: var(--ork-border); background: #fff; }


.ev-sched-pill {
	display: inline-flex; align-items: center; padding: 4px 11px;
	border-radius: 20px; font-size: 12px; font-weight: 600; cursor: pointer;
	transition: opacity .15s, background .15s, border-color .15s;
	white-space: nowrap; border-width: 1px; border-style: solid;
}
.ev-sched-pill-inactive {
	background: #fff !important; border-color: #ddd !important;
	color: #bbb !important; opacity: 0.6;
}
.ev-sched-pill-inactive i { color: #ccc !important; }
.ev-sched-day-header {
	font-weight: 700; font-size: 15px; color: #2d3748;
	margin: 18px 0 6px; padding-bottom: 5px;
	border-bottom: 2px solid var(--ork-divider);
}
.ev-sched-day-section:first-child .ev-sched-day-header { margin-top: 4px; }
.ev-sched-day-section + .ev-sched-day-section { margin-top: 10px; }
.ev-sched-table { table-layout: fixed; width: 100%; }
.ev-meal-card {
	border: 1px solid #f7d9c4; border-radius: 8px; background: #fff8f5;
	margin-bottom: 12px; overflow: hidden;
}
.ev-meal-card-header {
	display: flex; align-items: center; justify-content: space-between;
	padding: 10px 14px; background: #fff3ec; border-bottom: 1px solid #f7d9c4;
}
.ev-meal-title { font-weight: 700; font-size: 15px; color: #2d3748; }
.ev-meal-cost { font-size: 14px; color: #4a5568; }
.ev-meal-menu {
	padding: 10px 14px; font-size: 14px; color: #4a5568;
	white-space: pre-line; line-height: 1.6;
}
.ev-meal-footer {
	padding: 8px 14px 10px; display: flex; flex-wrap: wrap; gap: 6px;
	border-top: 1px solid #f7d9c4;
}
.ev-meal-tag {
	display: inline-flex; align-items: center; gap: 4px;
	font-size: 11px; font-weight: 600; padding: 3px 8px; border-radius: 20px;
	white-space: nowrap;
}
.ev-meal-tag-dietary { background: #c6f6d5; color: #276749; }
.ev-meal-tag-allergen { background: #feebc8; color: #7b341e; }
.ev-meal-cb-group { display: flex; flex-wrap: wrap; gap: 6px 16px; margin-top: 4px; }
.ev-meal-cb-group label { display: flex; align-items: center; gap: 5px; font-size: 13px; font-weight: 400; cursor: pointer; }
.ev-meal-cb-group input[type=checkbox] { margin: 0; cursor: pointer; }
.ev-edit-btn { background: none; border: none; cursor: pointer; color: #718096; font-size: 15px; padding: 0; line-height: 1; }
.ev-edit-btn:hover { color: #2b6cb0; }
.ev-meal-free { color: #276749; font-weight: 600; }

/* Dark-mode overrides for meal cards. The light-mode "warm peach" tint
   (#fff8f5/#fff3ec) is replaced with the card-bg token + a darker amber
   border so the card still reads as a feast item but doesn't glow on dark. */
html[data-theme="dark"] .ev-meal-card {
	background: var(--ork-card-bg);
	border-color: #5a3a25;
}
html[data-theme="dark"] .ev-meal-card-header {
	background: rgba(230, 81, 0, 0.10);
	border-bottom-color: #5a3a25;
}
html[data-theme="dark"] .ev-meal-title { color: var(--ork-text-secondary); }
html[data-theme="dark"] .ev-meal-cost,
html[data-theme="dark"] .ev-meal-menu { color: var(--ork-text-secondary); }
html[data-theme="dark"] .ev-meal-footer { border-top-color: #5a3a25; }
html[data-theme="dark"] .ev-meal-tag-dietary {
	background: rgba(72, 187, 120, 0.18); color: #9ae6b4;
}
html[data-theme="dark"] .ev-meal-tag-allergen {
	background: rgba(237, 137, 54, 0.18); color: #fbd38d;
}
html[data-theme="dark"] .ev-meal-free { color: #9ae6b4; }

/* Banner / heraldry upload modal body copy and resize notice — use tokens
   so the muted helper text stays readable in both themes. */
.ev-img-modal-body p { color: var(--ork-text-secondary); }
html[data-theme="dark"] .ev-img-modal-body p { color: var(--ork-text-secondary); }
#ev-banner-resize-notice,
#ev-img-resize-notice { color: var(--ork-text-muted); }
html[data-theme="dark"] #ev-banner-resize-notice,
html[data-theme="dark"] #ev-img-resize-notice { color: var(--ork-text-muted); }

/* Sign-in link active links revoke button. The button HTML is built in
   revised.js with inline `background:#fed7d7;border-color:#fc8181;color:#c53030`
   which I cannot touch this round, so this rule uses !important to override the
   inline style in dark mode. Round 2 should move the styling off inline-style
   onto the .ev-signin-links-revoke class entirely. */
.ev-signin-links-revoke {
	background: #fed7d7;
	border: 1px solid #fc8181;
	color: #c53030;
}
html[data-theme="dark"] .ev-signin-links-revoke {
	background: rgba(252, 129, 129, 0.15) !important;
	border-color: #c53030 !important;
	color: #fc8181 !important;
}
/* ===== Feast Dietary Summary ===== */
.ev-ds-card{background:#f0fff4;border:1px solid #9ae6b4;border-radius:8px;padding:14px 16px;margin-top:14px}
.ev-ds-title{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#276749;margin-bottom:10px;display:flex;align-items:center;gap:6px}
.ev-ds-meta{font-size:12px;color:#2f855a;margin-bottom:10px}
.ev-ds-section{margin-bottom:10px}
.ev-ds-section-hdr{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#48bb78;margin-bottom:5px}
.ev-ds-pills{display:flex;flex-wrap:wrap;gap:4px}
.ev-ds-pill{font-size:11.5px;padding:2px 8px;border-radius:12px;background:#c6f6d5;color:#276749;border:1px solid #9ae6b4}
.ev-ds-pill.ev-ds-pill-mild{background:#fef3c7;color:#92400e;border-color:#f6ad55}
.ev-ds-pill.ev-ds-pill-severe{background:#fee2e2;color:#9b1c1c;border-color:#fc8181}
.ev-ds-named{margin-top:10px;border-top:1px solid #9ae6b4;padding-top:10px}
.ev-ds-named-hdr{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#48bb78;margin-bottom:6px}
.ev-ds-named-row{display:flex;gap:6px;align-items:flex-start;margin-bottom:5px;font-size:12px}
.ev-ds-named-persona{font-weight:600;color:#276749;flex-shrink:0;width:150px;overflow-wrap:break-word}
.ev-ds-action-btn{background:rgba(255,255,255,.5);border:1px solid rgba(154,230,180,.8);border-radius:5px;padding:3px 7px;font-size:11px;color:#276749;cursor:pointer;transition:background .15s;line-height:1}
.ev-ds-action-btn:hover{background:rgba(255,255,255,.8)}
.ev-ds-named-details{color:#2f855a;line-height:1.4}
html[data-theme="dark"] .ev-ds-card{background:rgba(72,187,120,.07);border-color:#276749}
html[data-theme="dark"] .ev-ds-title{color:#68d391}
html[data-theme="dark"] .ev-ds-meta{color:#9ae6b4}
html[data-theme="dark"] .ev-ds-section-hdr{color:#68d391}
html[data-theme="dark"] .ev-ds-pill{background:rgba(72,187,120,.15);color:#9ae6b4;border-color:#276749}
html[data-theme="dark"] .ev-ds-named{border-top-color:#276749}
html[data-theme="dark"] .ev-ds-named-hdr{color:#68d391}
html[data-theme="dark"] .ev-ds-named-persona{color:#68d391}
html[data-theme="dark"] .ev-ds-named-details{color:#9ae6b4}
html[data-theme="dark"] .ev-ds-pill.ev-ds-pill-mild{background:#78350f;color:#fde68a;border-color:#a16207}
html[data-theme="dark"] .ev-ds-pill.ev-ds-pill-severe{background:#7f1d1d;color:#fca5a5;border-color:#b91c1c}
html[data-theme="dark"] .ev-ds-action-btn{background:rgba(72,187,120,.1);border-color:#276749;color:#68d391}
html[data-theme="dark"] .ev-ds-action-btn:hover{background:rgba(72,187,120,.2)}
</style>

<?php // ---- DRAFT BLOCKED ---- ?>
<?php if (!empty($DraftBlocked ?? false)): ?>
<div style="margin:30px auto;max-width:520px;background:var(--ork-card-bg);border:1px solid var(--ork-border);border-radius:12px;padding:32px;text-align:center;color:var(--ork-text-secondary);box-shadow:var(--ork-shadow-card);">
	<i class="fas fa-eye-slash" style="font-size:32px;color:#a0aec0;margin-bottom:14px;display:block"></i>
	<h2 style="margin:0 0 6px;font-size:18px;background:transparent;border:none;padding:0;border-radius:0;color:var(--ork-text);text-shadow:none;">This event isn't visible</h2>
	<p style="margin:0;font-size:13px;color:var(--ork-text-muted)">It's currently a draft, accessible only to the creator and people authorized to edit it.</p>
</div>
<?php else: ?>

<?php // ---- HERO ---- ?>
<?php
	$_heroBgUrl = $bannerUrl ?: $heraldryUrl;
	$_heroClasses = 'ev-hero';
	if ($bannerUrl)        $_heroClasses .= ' ev-hero-has-banner';
	if ($bannerUrl && $bannerVignette) $_heroClasses .= ' ev-hero-vignette';
	if ($evtCanEditStat)   $_heroClasses .= ' ev-hero-editable';
	$_showLogo = !$bannerUrl || $bannerShowLogo;
	$_bgStyle = '';
	if ($_heroBgUrl) {
		$_bgStyle = 'background-image: url(\'' . htmlspecialchars($_heroBgUrl) . '\');';
		if ($bannerUrl) {
			$_bgStyle .= ' background-position: ' . $bannerOffsetX . '% ' . $bannerOffsetY . '%;';
		}
	}
?>
<div class="<?= $_heroClasses ?>" id="ev-hero">
	<div class="ev-hero-bg"<?php if ($_bgStyle): ?> style="<?= $_bgStyle ?>"<?php endif; ?>></div>
	<?php if ($evtCanEditStat): ?>
	<button type="button" class="ev-banner-edit-btn" onclick="evOpenBannerModal()" aria-label="<?= $bannerUrl ? 'Update Banner Image' : 'Add Banner Image' ?>">
		<i class="fas fa-image"></i>
		<span class="ev-banner-edit-label"> <?= $bannerUrl ? 'Update Banner Image' : 'Add Banner Image' ?></span>
		<i class="fas fa-pencil-alt ev-banner-edit-pencil" aria-hidden="true"></i>
	</button>
	<?php endif; ?>
	<div class="ev-hero-content">

		<?php if ($_showLogo): ?>
		<div class="ev-heraldry-frame">
			<img id="ev-heraldry-img"<?= $hasHeraldry ? ' class="heraldry-img"' : '' ?>
				src="<?= htmlspecialchars($heraldryUrl) ?>"
				onerror="this.src='<?= HTTP_EVENT_HERALDRY ?>00000.jpg'"
				alt="<?= $eventName ?> logo"
				crossorigin="anonymous">
			<?php if ($evtCanEditStat): ?>
			<button type="button" class="ev-heraldry-edit-btn" onclick="evOpenImgModal()" aria-label="Change logo"><i class="fas fa-camera"></i></button>
			<?php endif; ?>
		</div>
		<?php endif; ?>

		<div class="ev-hero-info">
			<h1 class="ev-event-name"><?= $eventName ?></h1>
			<div class="ev-badges">
				<?php if ($dateBadgeText): ?>
				<span class="ev-badge <?= $isUpcoming ? 'ev-badge-green' : 'ev-badge-gray' ?>">
					<i class="fas fa-calendar-alt"></i> <?= htmlspecialchars($dateBadgeText) ?>
				</span>
				<?php endif; ?>
				<?php if (!$isOngoing && !($isUpcoming && $evOccStatus !== 'scheduled')): ?>
				<span class="ev-badge <?= $isUpcoming ? 'ev-badge-green' : 'ev-badge-gray' ?>">
					<?= $isUpcoming ? '<i class="fas fa-clock"></i> Upcoming' : '<i class="fas fa-history"></i> Past' ?>
				</span>
				<?php endif; ?>
				<?php if ($evOccStatus !== 'scheduled'): ?>
				<span class="ev-badge ev-badge-off"><i class="fas fa-<?= $evIsCancelled ? 'ban' : 'hourglass-half' ?>"></i> <?= $evIsCancelled ? 'Cancelled' : 'Postponed' ?></span>
				<?php endif; ?>
				<span class="ev-badge ev-badge-blue">
					<i class="fas fa-<?= $parkId > 0 ? 'tree' : 'crown' ?>"></i>
					<?= $parkId > 0 ? 'Park Event' : 'Kingdom Event' ?>
				</span>
				<?php
				$_etIcons = ['Coronation'=>'fa-crown','Midreign'=>'fa-star-half-alt','Endreign'=>'fa-star','Crown Qualifications'=>'fa-trophy','Day Event'=>'fa-calendar-day','Park Raid'=>'fa-flag','Meeting'=>'fa-users','Althing'=>'fa-landmark','Interkingdom Event'=>'fa-globe','Weaponmaster'=>'fa-fist-raised','Warmaster'=>'fa-shield-alt','Dragonmaster'=>'fa-dragon','Other'=>'fa-calendar'];
				$_etIcon = $_etIcons[$eventType ?? ''] ?? 'fa-calendar';
				?>
				<?php if (!empty($eventType)): ?>
				<span class="ev-badge ev-badge-purple">
					<i class="fas <?= $_etIcon ?>"></i> <?= htmlspecialchars($eventType) ?>
				</span>
				<?php endif; ?>
			</div>
			<?php
				$breadcrumbParkId   = $atParkId   ?: $parkId;
				$breadcrumbParkName = $atParkName; // controller fetches name for atParkId ?: parkId
			?>
			<?php if ($kingdomId || ($breadcrumbParkId && $breadcrumbParkName)): ?>
			<div class="ev-owner-inline">
				<i class="fas fa-layer-group" style="font-size:10px;opacity:0.6;margin-right:4px"></i>
				<?php if ($kingdomId): ?>
					<a href="<?= UIR ?>Kingdom/profile/<?= $kingdomId ?>"><?= $kingdomName ?></a>
				<?php endif; ?>
				<?php if ($breadcrumbParkId && $breadcrumbParkName): ?>
					<?php if ($kingdomId): ?><span class="ev-owner-sep">›</span><?php endif; ?>
					<a href="<?= UIR ?>Park/profile/<?= $breadcrumbParkId ?>"><?= $breadcrumbParkName ?></a>
				<?php endif; ?>
			</div>
			<?php endif; ?>
		</div>

		<div class="ev-hero-actions">
			<button class="ev-btn ev-btn-white" type="button" id="ev-share-btn" onclick="evShareUrl(this)" data-tip="Copy link to this event">
				<i class="fas fa-share-alt"></i> Share
			</button>
			<?php if ($canManageAttendance && $checkinOpen && !$isPastEvent): ?>
			<a class="ev-btn ev-btn-white" href="<?= UIR ?>Event/gate/<?= $eventId ?>/<?= $detailId ?>" style="text-decoration:none"><i class="fas fa-door-open"></i> Gate Mode</a>
			<?php endif; ?>
			<?php if ($CanManageEvent ?? false): ?>
			<button class="ev-btn ev-btn-outline ev-edit-details-btn" type="button" onclick="evOpenEditModal()" aria-label="Edit Details">
				<i class="fas fa-pencil-alt"></i><span class="ev-edit-details-label"> Edit Details</span>
			</button>
			<?php endif; ?>
			<?php if ($evtCanEditStat && !$evtIsDraft): ?>
			<button class="ev-btn ev-btn-outline ev-hide-draft-btn" type="button" onclick="evSetEventStatus(<?= $eventId ?>, 'draft', this)" data-tip="Hide this event from members. Only editors and admins will see it." aria-label="Hide as draft">
				<i class="fas fa-eye-slash"></i><span class="ev-hide-draft-label"> Hide as draft</span>
			</button>
			<?php endif; ?>
				<?php if (!empty($ShareableKingdoms)): ?>
					<?php if (count($ShareableKingdoms) === 1): $sk = $ShareableKingdoms[0]; ?>
						<button type="button"
							class="ev-share-btn<?= $sk['IsShared'] ? ' is-shared' : '' ?>"
							id="ev-share-single"
							data-event="<?= (int)$event_id ?>"
							data-kingdom="<?= (int)$sk['KingdomId'] ?>"
							data-kingdom-name="<?= htmlspecialchars($sk['KingdomName']) ?>"
							data-shared="<?= $sk['IsShared'] ? '1' : '0' ?>"
							data-share-tip="Show this event on <?= htmlspecialchars($sk['KingdomName']) ?>'s events list"
							<?php if (!$sk['IsShared']): ?>data-tip="Show this event on <?= htmlspecialchars($sk['KingdomName']) ?>'s events list"<?php endif; ?>
							onclick="evToggleShare(this)">
							<i class="fas fa-share-alt ev-share-ic-on"></i>
							<span class="ev-share-label"><?= $sk['IsShared'] ? 'Shared with ' . htmlspecialchars($sk['KingdomName']) : 'Share with My Kingdom' ?></span>
							<span class="ev-share-stop-label"><i class="fas fa-ban"></i> Stop Sharing?</span>
						</button>
					<?php else: ?>
						<div class="ev-share-wrap">
							<button type="button" class="ev-share-btn" onclick="evToggleShareMenu(this)">
								<i class="fas fa-share-alt"></i> <span class="ev-share-label">Share with my kingdom(s)</span>
								<i class="fas fa-caret-down" style="margin-left:6px"></i>
							</button>
							<div class="ev-share-menu" id="ev-share-menu" hidden>
								<?php foreach ($ShareableKingdoms as $sk): ?>
									<label class="ev-share-row">
										<input type="checkbox"
											class="ev-share-check"
											data-event="<?= (int)$event_id ?>"
											data-kingdom="<?= (int)$sk['KingdomId'] ?>"
											<?= $sk['IsShared'] ? 'checked' : '' ?>
											onchange="evToggleShare(this)">
										<span><?= htmlspecialchars($sk['KingdomName']) ?></span>
									</label>
								<?php endforeach; ?>
							</div>
						</div>
					<?php endif; ?>
				<?php endif; ?>
			<?php if ($loggedIn && !$isPastEvent && $evIsCancelled): ?>
			<?php if ($userAttending): ?>
			<?php // Sending the status they already have takes the RSVP back. ?>
			<form method="post" action="<?= UIR ?>Event/detail/<?= $eventId ?>/<?= $detailId ?>/rsvp" style="margin:0;display:inline-flex">
				<button type="submit" name="status" value="<?= $userAttending === 'interested' ? 'interested' : 'going' ?>" class="ev-btn ev-btn-outline">
					<i class="fas fa-times-circle"></i> Remove my RSVP
				</button>
			</form>
			<?php endif; ?>
			<?php elseif ($loggedIn && !$isPastEvent): ?>
			<form method="post" action="<?= UIR ?>Event/detail/<?= $eventId ?>/<?= $detailId ?>/rsvp" style="margin:0;display:inline-flex;gap:6px">
				<button type="submit" name="status" value="going"
					class="ev-btn <?= $userAttending === 'going' ? 'ev-btn-primary' : 'ev-btn-outline' ?>">
					<i class="fas fa-check-circle"></i> <?= $userAttending === 'going' ? 'Going ✓' : 'Going' ?>
				</button>
				<button type="submit" name="status" value="interested"
					class="ev-btn <?= $userAttending === 'interested' ? 'ev-btn-secondary' : 'ev-btn-outline' ?>">
					<i class="fas fa-star"></i> <?= $userAttending === 'interested' ? 'Interested ✓' : 'Interested' ?>
				</button>
			</form>
			<?php endif; ?>

		</div>

	</div>
</div>

<?php // ---- KINGDOMS THIS EVENT IS SHARED INTO (event managers only) ---- ?>
<?php if (!empty($SharedIntoKingdoms)): ?>
<div class="ev-sharedinto" id="ev-sharedinto">
	<span class="ev-sharedinto-head"><i class="fas fa-share-alt"></i>Shared with:</span>
	<span class="ev-sharedinto-list">
		<?php foreach ($SharedIntoKingdoms as $sik): ?>
		<?php // An orphaned share row (kingdom deleted) joins to an empty name; label it
		      // rather than rendering a bare x with a nonsense tooltip. ?>
		<?php $sikName = $sik['KingdomName'] !== '' ? $sik['KingdomName'] : '(unknown kingdom)'; ?>
		<span class="ev-sharedinto-chip">
			<?= htmlspecialchars($sikName) ?>
			<?php if (!empty($sik['CanRevoke'])): ?>
			<button type="button" class="ev-sharedinto-revoke"
				data-event="<?= (int)$event_id ?>"
				data-kingdom="<?= (int)$sik['KingdomId'] ?>"
				data-tip="Stop showing this event on <?= htmlspecialchars($sikName) ?>'s events list"
				aria-label="Stop sharing this event with <?= htmlspecialchars($sikName) ?>"
				onclick="evRevokeShare(this)">
				<i class="fas fa-times"></i>
			</button>
			<?php endif; ?>
		</span>
		<?php endforeach; ?>
	</span>
</div>
<?php endif; ?>

<?php // ---- DRAFT BANNER (visible to editors) ---- ?>
<?php if ($evtIsDraft): ?>
<div class="ev-draft-banner">
	<div class="ev-draft-banner-text">
		<i class="fas fa-eye-slash"></i>
		<strong>Draft</strong> — this event is hidden from members. Publish to make it visible.
	</div>
	<?php if ($evtCanEditStat): ?>
	<button type="button" class="ev-draft-publish-btn" onclick="evSetEventStatus(<?= $eventId ?>, 'published', this)">
		<i class="fas fa-paper-plane"></i> Publish
	</button>
	<?php endif; ?>
</div>
<?php endif; ?>

<?php // ---- THIS VIEWER'S OWN TICKET (nobody else is shown it) ---- ?>
<?php if ($myTicket): ?>
<div class="ev-my-ticket"><?php $_ticket = $myTicket; include __DIR__ . '/_event_ticket_prompt.tpl'; ?></div>
<?php endif; ?>

<?php // ---- CANCELLED / POSTPONED BANNER (visible to everyone) ---- ?>
<?php if ($evOccStatus !== 'scheduled'): ?>
<div class="ev-off-banner ev-off-<?= $evIsCancelled ? 'cancelled' : 'postponed' ?>" role="status">
	<div class="ev-off-banner-text">
		<i class="fas fa-<?= $evIsCancelled ? 'ban' : 'hourglass-half' ?>"></i>
		<strong><?= $evIsCancelled ? 'Cancelled' : 'Postponed' ?></strong> —
		<?= $evIsCancelled ? 'this event is not happening.' : 'this event will not happen on the date shown. A new date has not been set.' ?>
		<?php if ($evOccNote !== ''): ?>
		<div class="ev-off-banner-note"><?= nl2br(htmlspecialchars($evOccNote)) ?></div>
		<?php endif; ?>
	</div>
	<?php if ($canManage): ?>
	<div class="ev-off-banner-actions">
		<button type="button" class="ev-off-btn" onclick="evOpenOccStatusModal()">Edit note</button>
		<button type="button" class="ev-off-btn" onclick="evPutBackOn(this)">Put back on</button>
	</div>
	<?php endif; ?>
</div>
<?php endif; ?>

<?php // ---- STATS ROW ---- ?>
<div class="ev-stats-row">
	<div class="ev-stat-card">
		<div class="ev-stat-icon"><i class="fas fa-calendar-alt"></i></div>
		<div class="ev-stat-value" style="font-size:15px;padding-top:3px">
			<?php if ($eventStart): ?>
				<?= $startLabel ?>
				<?php if ($endLabel && $endLabel !== $startLabel): ?>
				<div class="ev-stat-subvalue"><i class="fas fa-arrow-right" style="font-size:9px;opacity:.55;margin-right:3px"></i><?= $endLabel ?></div>
				<?php endif; ?>
			<?php else: ?>
				<span style="color:#a0aec0">TBD</span>
			<?php endif; ?>
		</div>
		<div class="ev-stat-label"><?= ($endLabel && $endLabel !== $startLabel) ? 'Dates' : 'Date' ?></div>
	</div>
	<div class="ev-stat-card">
		<div class="ev-stat-icon"><i class="fas fa-clock"></i></div>
		<div class="ev-stat-value" style="font-size:15px;padding-top:3px">
			<?= $eventStart ? date('g:i A', strtotime($eventStart)) : '<span style="color:#a0aec0">TBD</span>' ?>
		</div>
		<div class="ev-stat-label">Starts At</div>
	</div>
	<?php $hasMapTab = (bool)($locationDisplay ?: $locationFallback); ?>
	<?php $_dispLoc = ($_countryOnly && $locationFallback) ? $locationFallback : ($locationDisplay ?: $locationFallback); ?>
	<div class="ev-stat-card ev-stat-card-location">
		<div class="ev-stat-icon"><i class="fas fa-map-marker-alt"></i></div>
		<div class="ev-stat-value" style="font-size:14px;padding-top:3px">
			<?= $_dispLoc ? htmlspecialchars($_dispLoc) : '<span style="color:#a0aec0">TBD</span>' ?>
		</div>
		<div class="ev-stat-label">Location</div>
		<?php if ($hasMapTab || $mapLink || ($mapUrl && $mapUrlName)): ?>
		<div class="ev-stat-actions">
			<?php if ($hasMapTab): ?>
			<button type="button" class="ev-stat-action" onclick="evShowTab(document.querySelector('[data-tab=ev-tab-map]'),'ev-tab-map')" data-tip="View the embedded map">
				<i class="fas fa-map-marked-alt"></i> Map
			</button>
			<?php endif; ?>
			<?php // Prefer the street address: Google Maps shows a named place for it, a bare pin for coordinates. ?>
			<?php $_mapHref = $mapQueryAddress ? 'https://maps.google.com/maps?q=' . urlencode($mapQueryAddress) : $mapLink; ?>
			<?php if ($_mapHref): ?>
			<a href="<?= htmlspecialchars($_mapHref) ?>" target="_blank" rel="noopener" class="ev-stat-action" data-tip="Open in Google Maps">
				<i class="fas fa-map"></i> Google Maps
			</a>
			<?php endif; ?>
			<?php if ($mapUrl && $mapUrlName): ?>
			<a href="<?= htmlspecialchars($mapUrl) ?>" target="_blank" rel="noopener" class="ev-stat-action" data-tip="<?= htmlspecialchars($mapUrlName) ?>">
				<i class="fas fa-map-signs"></i> <?= htmlspecialchars($mapUrlName) ?>
			</a>
			<?php endif; ?>
		</div>
		<?php endif; ?>
	</div>
	<div class="ev-stat-card">
		<div class="ev-stat-icon"><i class="fas fa-users"></i></div>
		<div class="ev-stat-value"><?= !$isPastEvent ? $rsvpCount : $attendeeCount ?></div>
		<div class="ev-stat-label"><?= !$isPastEvent ? 'RSVPs' : 'Attendees' ?></div>
	</div>
	<?php if ($websiteUrl): ?>
	<a href="<?= htmlspecialchars($websiteUrl) ?>" target="_blank" rel="noopener" class="ev-stat-card ev-stat-card-link" style="cursor:pointer;text-decoration:none;color:inherit">
		<div class="ev-stat-icon"><i class="fas fa-external-link-alt"></i></div>
		<div class="ev-stat-value" style="font-size:14px;padding-top:3px;color:#4a90d9"><?= htmlspecialchars($websiteName ?: 'Event Website') ?></div>
		<div class="ev-stat-label">Website</div>
	</a>
	<?php endif; ?>
	<?php
		// Event forecast card.
		// Date selection. Three modes:
		//   - 'live'       : today is inside [start, end] (today's forecast)
		//   - 'forecast'   : event is upcoming AND start day is within the
		//                     7-day forecast cache window
		//   - 'historical' : event ended >5 days ago — lazy-fetched from the
		//                     Open-Meteo archive endpoint via AJAX
		// Past events <5 days back are still inside the archive lag → no card.
		$evWxDate    = null;
		$evWxParkId  = $atParkId ?: $parkId;
		$evWxMode    = null;  // 'live' | 'forecast' | 'historical'
		// Coord priority: event's own (event_calendardetail) → at_park → owning park.
		// Historical mode uses these coords directly; live/forecast modes use the
		// forecast cache keyed by park_id (event-specific coords don't have a
		// per-park forecast cache, so they fall back to the at_park/park).
		$evWxLat = null; $evWxLng = null;
		$_evCdCo = wx_coords_for_calendar_detail((int)($cd['EventCalendarDetailId'] ?? $detail_id ?? 0));
		if ($_evCdCo !== null) {
			$evWxLat = $_evCdCo[0];
			$evWxLng = $_evCdCo[1];
		}
		if (($evWxLat === null || $evWxLng === null) && $evWxParkId) {
			// Park coords with the same scalar→JSON fallback used everywhere else.
			$_evParkCoords = wx_coords_for_park($evWxParkId);
			if ($_evParkCoords !== null) {
				$evWxLat = $_evParkCoords[0];
				$evWxLng = $_evParkCoords[1];
			}
		}
		$evWxHasCoords = ($evWxLat !== null && $evWxLng !== null);
		if ($evWxHasCoords && $eventStart) {
			$_evStartDay = substr($eventStart, 0, 10);
			$_evEndDay   = $eventEnd ? substr($eventEnd, 0, 10) : $_evStartDay;
			// "Today" in the park's local timezone — not server time (Chicago).
			$_today    = date('Y-m-d');
			$_parkRow  = wx_for_park($evWxParkId);
			if (!empty($_parkRow['forecast_json'])) {
				$_pwx = @json_decode($_parkRow['forecast_json'], true);
				if (!empty($_pwx['timezone'])) {
					try { $_today = (new DateTime('now', new DateTimeZone($_pwx['timezone'])))->format('Y-m-d'); } catch (Exception $e) {}
				}
			}
			$_archiveCutoff = date('Y-m-d', strtotime('-5 days'));
			if ($_today >= $_evStartDay && $_today <= $_evEndDay) {
				$evWxDate = $_today;       $evWxMode = 'live';
			} elseif ($_evStartDay > $_today) {
				$evWxDate = $_evStartDay;  $evWxMode = 'forecast';
			} elseif ($_evEndDay < $_archiveCutoff && $_evStartDay >= '1940-01-01') {
				$evWxDate = $_evStartDay;  $evWxMode = 'historical';
			}
		}
		// For live/forecast: render from the cached 7-day forecast (server-side).
		// For historical: render placeholder; JS lazy-fetches the archive.
		//
		// Coord-first, park-fallback: prefer the event's own coords when we have
		// them, but if the coord-keyed memcached forecast is cold (never warmed
		// by the warm_event_venue_coords cron), fall back to the park's cached
		// 14-day forecast. Showing the park's data is much better than showing
		// nothing when the event coords are ~a few km away from the park.
		$evFC = null;
		if ($evWxMode === 'live' || $evWxMode === 'forecast') {
			if ($evWxLat !== null) {
				$evFC = wx_forecast_for_coords($evWxLat, $evWxLng, $evWxDate, false);
			}
			if ($evFC === null && $evWxParkId) {
				$evFC = wx_forecast_for_date($evWxParkId, $evWxDate);
			}
		}
		if ($evFC && $evFC['hi_f'] !== null):
			$c = (int)$evFC['code'];
			$evIc = ($c===0)?'☀️':(($c===1)?'🌤️':(($c===2)?'⛅':(($c===3)?'☁️':(($c===45||$c===48)?'🌫️':(($c>=51&&$c<=57)?'🌦️':(($c>=61&&$c<=67)?'🌧️':(($c>=71&&$c<=77)?'❄️':(($c>=80&&$c<=82)?'🌦️':(($c===85||$c===86)?'🌨️':(($c>=95)?'⛈️':'🌡️'))))))))));
			$evHiC = round(($evFC['hi_f']-32)*5/9);
			$evLoC = $evFC['lo_f'] !== null ? round(($evFC['lo_f']-32)*5/9) : null;
	?>
	<?php $evBadges = wx_badges_for_date($evWxParkId, $evWxDate); ?>
	<div class="ev-stat-card">
		<div class="ev-stat-icon"><?= $evIc ?></div>
		<div class="ev-stat-value" style="font-size:15px;padding-top:3px">
			<?= round($evFC['hi_f']) ?>/<?= $evHiC ?>°<?php if ($evFC['lo_f'] !== null): ?> <span style="font-size:11px;color:var(--ork-text-muted,#718096)">L <?= round($evFC['lo_f']) ?>/<?= $evLoC ?>°</span><?php endif; ?>
			<?php if (!empty($evFC['precip_pct']) && $evFC['precip_pct'] >= 20): ?>
				<div style="font-size:11px;color:var(--ork-text-muted,#718096);margin-top:2px"><?= (int)$evFC['precip_pct'] ?>% rain</div>
			<?php endif; ?>
			<?php if ($evBadges): ?>
				<div style="margin-top:4px;display:flex;flex-wrap:wrap;gap:3px;justify-content:center">
					<?php foreach ($evBadges as $_b): ?>
						<span data-tip="<?= htmlspecialchars($_b['label']) ?>" style="display:inline-block;padding:1px 6px;border-radius:10px;font-size:10px;font-weight:600;background:<?= $_b['severity']==='warning'?'#fee2e2':'#fef3c7' ?>;color:<?= $_b['severity']==='warning'?'#991b1b':'#92400e' ?>;border:1px solid <?= $_b['severity']==='warning'?'#fca5a5':'#fcd34d' ?>"<?= wx_safety_attrs($_b['label']) ?>><?= $_b['icon'] ?> <?= htmlspecialchars($_b['label']) ?><?= wx_safety_icon_html($_b['label']) ?></span>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<div class="ev-stat-label">
			<?= $evWxMode === 'live' ? 'Today' : 'Forecast' ?>
			<a href="https://open-meteo.com/" target="_blank" rel="noopener"
			   data-tip="Weather data by Open-Meteo.com" aria-label="Weather data by Open-Meteo.com"
			   style="font-size:10px;color:var(--ork-text-muted,#a0aec0);text-decoration:none;margin-left:4px">ⓘ</a>
		</div>
	</div>
	<?php elseif ($evWxMode === 'historical'): ?>
	<div class="ev-stat-card" id="ev-wx-historical"
	     data-lat="<?= htmlspecialchars((string)$evWxLat) ?>"
	     data-lng="<?= htmlspecialchars((string)$evWxLng) ?>"
	     data-date="<?= htmlspecialchars($evWxDate) ?>">
		<div class="ev-stat-icon" id="ev-wx-icon"><i class="fas fa-cloud-sun" style="opacity:.4"></i></div>
		<div class="ev-stat-value" id="ev-wx-temps" style="font-size:15px;padding-top:3px;opacity:.5">—</div>
		<div class="ev-stat-label" id="ev-wx-label"><em style="opacity:.6">loading historical…</em></div>
	</div>
	<?php endif; ?>
</div>

<?php // ---- LAYOUT ---- ?>
<div class="ev-layout">

	<?php // ---- MAIN CONTENT ---- ?>
	<div class="ev-main">

		<?php if (!empty($Error)): ?>
		<div class="ev-error"><i class="fas fa-exclamation-triangle" style="margin-right:6px"></i><?= htmlspecialchars($Error ?? '') ?></div>
		<?php endif; ?>

		<div class="ev-tabs">

			<ul class="ev-tab-nav" id="ev-tab-nav">
				<li class="ev-tab-active" data-tab="ev-tab-details" onclick="evShowTab(this,'ev-tab-details')">
					<i class="fas fa-align-left"></i><span class="ev-tab-label"> Details</span>
				</li>
				<li data-tab="ev-tab-schedule" onclick="evShowTab(this,'ev-tab-schedule')">
					<i class="fas fa-clock"></i><span class="ev-tab-label"> Schedule</span>
					<span class="ev-tab-count"><?= $scheduleCount ?></span>
				</li>
				<li data-tab="ev-tab-feast" onclick="evShowTab(this,'ev-tab-feast')">
					<i class="fas fa-utensils"></i><span class="ev-tab-label"> Feast</span>
					<span class="ev-tab-count"><?= $mealCount ?></span>
				</li>
				<li data-tab="ev-tab-attendance" onclick="evShowTab(this,'ev-tab-attendance')">
					<i class="fas fa-clipboard-list"></i><span class="ev-tab-label"> Attendance</span>
					<span class="ev-tab-count">(<?= $attendeeCount ?>)</span>
				</li>
				<?php /* [TOURNAMENTS HIDDEN] tab */ ?>
				<li data-tab="ev-tab-rsvp" onclick="evShowTab(this,'ev-tab-rsvp')">
					<i class="fas fa-calendar-check"></i><span class="ev-tab-label"> RSVPs</span>
					<span class="ev-tab-count">(<?= $rsvpCount ?>)</span>
				</li>
				<li data-tab="ev-tab-staff" onclick="evShowTab(this,'ev-tab-staff')">
					<i class="fas fa-id-badge"></i><span class="ev-tab-label"> Staff</span>
					<span class="ev-tab-count"><?= count($StaffList ?? []) ?></span>
				</li>
				<?php if ($hasMapTab): ?>
				<li data-tab="ev-tab-map" onclick="evShowTab(this,'ev-tab-map')">
					<i class="fas fa-map-marked-alt"></i><span class="ev-tab-label"> Map</span>
				</li>
				<?php endif; ?>
				<?php if ($canManage): ?>
				<li data-tab="ev-tab-admin" onclick="evShowTab(this,'ev-tab-admin')">
					<i class="fas fa-cog"></i><span class="ev-tab-label"> Admin Tasks</span>
				</li>
				<?php endif; ?>
			</ul>

			<?php // ---- Details Tab ---- ?>
			<div class="ev-tab-panel ev-tab-visible" id="ev-tab-details">
				<?php
					// Split the ticket link out of the External Links list so it can
					// surface as a "Buy Tickets" button inside the Fees card. The
					// ExternalLinks payload still stores both kinds together.
					$_ticketLink   = null;
					$_visibleLinks = [];
					foreach ($externalLinks as $_el) {
						if (($_el['Icon'] ?? '') === 'fas fa-ticket-alt') $_ticketLink = $_el;
						else                                              $_visibleLinks[] = $_el;
					}
					$_hasFees  = !empty($eventFees);
					$_hasLinks = !empty($_visibleLinks);
				?>
				<div class="ev-details-row">
					<div class="ev-details-main">
						<?php if ($hasDescription): ?>
							<div class="ev-description kn-description-body"><?= ev_markdown(rawurldecode($description)) ?></div>
						<?php else: ?>
							<div class="ev-empty">
								<i class="fas fa-file-alt" style="margin-right:6px"></i>No description provided
							</div>
						<?php endif; ?>
					</div>
					<?php if ($_hasFees || $_hasLinks): ?>
					<div class="ev-details-side">
						<?php if ($_hasFees): ?>
						<div class="ev-card ev-fees-card ev-details-fees">
							<h4 class="ev-fees-toggle" role="button" aria-expanded="true" tabindex="0">
								<span><i class="fas fa-ticket-alt" style="margin-right:5px"></i>Admission &amp; Fees</span>
								<i class="fas fa-chevron-down ev-fees-chevron" aria-hidden="true"></i>
							</h4>
							<div class="ev-fees-body">
								<?php foreach ($eventFees as $fee): ?>
								<div class="ev-detail-row">
									<span class="ev-detail-label"><?= htmlspecialchars($fee['AdmissionType']) ?></span>
									<span class="ev-detail-value"><?= (float)$fee['Cost'] == 0 ? '<span style="color:#276749">Free</span>' : '$' . number_format((float)$fee['Cost'], 2) ?></span>
								</div>
								<?php endforeach; ?>
								<?php if ($_ticketLink && trim($_ticketLink['Url'] ?? '')): ?>
								<a href="<?= htmlspecialchars($_ticketLink['Url']) ?>" target="_blank" rel="noopener" class="ev-map-btn ev-buy-tickets-btn" style="margin-top:10px">
									<i class="fas fa-ticket-alt"></i> <?= htmlspecialchars(trim($_ticketLink['Title'] ?? '') ?: 'Buy Tickets') ?>
								</a>
								<?php endif; ?>
							</div>
						</div>
						<?php endif; ?>
						<?php if ($_hasLinks): ?>
						<div class="ev-card ev-details-links">
							<h4><i class="fas fa-link" style="margin-right:5px"></i>Links</h4>
							<?php foreach ($_visibleLinks as $_el): ?>
								<?php if (trim($_el['Url']) && trim($_el['Title'])): ?>
								<a href="<?= htmlspecialchars($_el['Url']) ?>" target="_blank" class="ev-map-btn" style="margin-top:6px">
									<i class="<?= htmlspecialchars($_el['Icon']) ?>"></i> <?= htmlspecialchars($_el['Title']) ?>
								</a>
								<?php endif; ?>
							<?php endforeach; ?>
						</div>
						<?php endif; ?>
					</div>
					<?php endif; ?>
				</div>
			</div><!-- /.ev-tab-panel (details) -->

			<?php // ---- Schedule Tab ---- ?>
			<div class="ev-tab-panel" id="ev-tab-schedule">

				<?php
			// One category source (EventPlanning::ScheduleCategories): name => key/icon/color/bg/colorDark/bgDark/bold.
			$evSchedCategories = $ScheduleCategories ?? [];
			?>
			<div class="ev-grid-view-toolbar">
				<div class="ev-grid-view-toggle" aria-label="Schedule view">
					<button type="button" class="ev-grid-view-btn" data-ev-view="board" aria-pressed="false"><i class="fas fa-th"></i> Board</button>
					<button type="button" class="ev-grid-view-btn" data-ev-view="list" aria-pressed="true"><i class="fas fa-list-ul"></i> List</button>
				</div>
				<button type="button" class="ev-sched-copy-btn" onclick="evCopyScheduleLink(this)" data-tip="Copy a link that opens the schedule in this exact view">
					<i class="fas fa-link"></i> Copy link
				</button>
				<button type="button" class="orkdoc-help-btn" data-tip="Learn more about The Event Schedule Board in the ORK help library." aria-label="Learn more about The Event Schedule Board in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('event-schedule-board')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button>
				<div class="evb-share">
					<button type="button" class="ev-sched-copy-btn evb-share-btn" aria-expanded="false" aria-controls="evb-share-menu" data-tip="A picture of the board to post">
						<i class="fas fa-image"></i> Share as image
					</button>
					<div class="evb-share-menu" id="evb-share-menu" hidden>
						<button type="button" data-evb-share="download-all"><i class="fas fa-download"></i> Download PNG</button>
						<button type="button" data-evb-share="download-day" hidden><i class="fas fa-calendar-day"></i> Download this day</button>
						<button type="button" data-evb-share="copy" hidden><i class="fas fa-copy"></i> Copy image</button>
					</div>
				</div>
				<?php if ($canManageSchedule): ?>
				<button type="button" class="ev-sched-copy-btn evb-edit-btn" data-tip="Type items straight onto the board">
					<i class="fas fa-pencil-alt"></i> Quick schedule mode
				</button>
				<button type="button" class="ev-submit-btn" onclick="evOpenScheduleModal()">
					<i class="fas fa-plus"></i> Add Schedule Item
				</button>
				<?php endif; ?>
			</div>
			<div id="ev-sched-filters" style="display:none;flex-wrap:wrap;gap:6px;margin-bottom:14px"></div>
			<div id="ev-schedule-container">
			<?php
			// A multi-day item is expanded into one segment per calendar day it touches,
			// clipped to that day, so both views show it on every day it covers.
			$scheduleByDay = [];
			$dayTsByKey    = [];
			foreach ($scheduleList as $item) {
				$s = strtotime($item['StartTime']);
				$e = strtotime($item['EndTime']);
				if ($e < $s) $e = $s;
				$lastDayTs = strtotime(date('Y-m-d 00:00:00', $e));
				// '+1 day' rather than +86400 so DST transitions stay on day boundaries.
				for ($cursor = strtotime(date('Y-m-d 00:00:00', $s)); $cursor <= $lastDayTs; $cursor = strtotime('+1 day', $cursor)) {
					$nextDay  = strtotime('+1 day', $cursor);
					$segStart = max($s, $cursor);
					$segEnd   = min($e, $nextDay);
					// An item ending exactly at midnight must not leave an empty segment on
					// the next day, but a zero-length item still belongs on its start day.
					if ($segEnd <= $segStart && $cursor > $s) continue;
					$seg = $item;
					$seg['_SegStart']   = $segStart;
					$seg['_SegEnd']     = $segEnd;
					$seg['_IsFirstDay'] = ($segStart === $s);
					$seg['_IsLastDay']  = ($segEnd === $e);
					$dayKey = date('Ymd', $cursor);
					$scheduleByDay[$dayKey][] = $seg;
					$dayTsByKey[$dayKey]      = $cursor;
				}
			}
			ksort($scheduleByDay);
			foreach ($scheduleByDay as $dayKey => $dayItems) {
				usort($dayItems, function ($a, $b) { return ($a['_SegStart'] <=> $b['_SegStart']) ?: ($a['_SegEnd'] <=> $b['_SegEnd']); });
				$scheduleByDay[$dayKey] = $dayItems;
			}
			foreach ($scheduleByDay as $dayKey => $dayItems):
				$dayTs = $dayTsByKey[$dayKey];
			?>
			<div class="ev-sched-day-section" data-date="<?= date('Y-m-d', $dayTs) ?>">
				<div class="ev-sched-day-header"><?= date('l, F j, Y', $dayTs) ?></div>
				<table class="ev-table ev-sched-table" id="ev-schedule-table-<?= $dayKey ?>">
					<colgroup>
						<col style="width:90px">
						<col style="width:90px">
						<col style="width:22%">
						<col style="width:15%">
						<col style="width:18%">
						<col>
						<?php if ($canManageSchedule || $canManageFeast): ?><col style="width:56px"><?php endif; ?>
					</colgroup>
					<thead>
						<tr>
							<th>Start</th>
							<th>End</th>
							<th>Title</th>
							<th>Location</th>
							<th>Lead(s)</th>
							<th>Description</th>
							<?php if ($canManageSchedule || $canManageFeast): ?><th class="ev-del-cell"></th><?php endif; ?>
						</tr>
					</thead>
					<tbody id="ev-schedule-tbody-<?= $dayKey ?>">
						<?php foreach ($dayItems as $item): ?>
						<?php
							$evCat        = $item['Category'] ?? 'Other';
							$evCatCfg     = $evSchedCategories[$evCat] ?? $evSchedCategories['Other'];
							$evSecCat     = $item['SecondaryCategory'] ?? '';
							$evSecCatCfg  = $evSecCat ? ($evSchedCategories[$evSecCat] ?? $evSchedCategories['Other']) : null;
							// Which slice of a multi-day item this row is. The mobile card joins the
							// start/end cells into one line and only wants a dash between two real
							// times — on a spanning slice the end cell is a bare arrow, not a time.
							$evSeg = ($item['_IsFirstDay'] && $item['_IsLastDay']) ? 'single'
								: ($item['_IsFirstDay'] ? 'first' : ($item['_IsLastDay'] ? 'last' : 'mid'));
							// A feast editor changes and removes feast items only; other rows stay read-only.
							$evRowEditable = $canManageSchedule
								|| ($canManageFeast && ($evCat === 'Feast and Food' || $evSecCat === 'Feast and Food'));
						?>
						<tr <?php if ($item['_IsFirstDay']): ?>id="ev-schedule-row-<?= (int)$item['EventScheduleId'] ?>" <?php endif; ?>data-seg="<?= $evSeg ?>" data-schedule-id="<?= (int)$item['EventScheduleId'] ?>" data-title="<?= htmlspecialchars($item['Title'], ENT_QUOTES) ?>" data-start="<?= date('Y-m-d\TH:i', strtotime($item['StartTime'])) ?>" data-end="<?= date('Y-m-d\TH:i', strtotime($item['EndTime'])) ?>" data-location="<?= htmlspecialchars($item['Location'], ENT_QUOTES) ?>" data-description="<?= htmlspecialchars($item['Description'], ENT_QUOTES) ?>" data-category="<?= htmlspecialchars($evCat, ENT_QUOTES) ?>" data-secondary-category="<?= htmlspecialchars($evSecCat, ENT_QUOTES) ?>" data-leads="<?= htmlspecialchars(json_encode($item['Leads'] ?? []), ENT_QUOTES) ?>" data-menu="<?= htmlspecialchars($item['Menu'] ?? '', ENT_QUOTES) ?>" data-cost="<?= htmlspecialchars((string)($item['Cost'] ?? ''), ENT_QUOTES) ?>" data-dietary="<?= htmlspecialchars($item['Dietary'] ?? '', ENT_QUOTES) ?>" data-allergens="<?= htmlspecialchars($item['Allergens'] ?? '', ENT_QUOTES) ?>" data-modified="<?= htmlspecialchars((string)($item['Modified'] ?? ''), ENT_QUOTES) ?>" style="--evb-soft:<?= $evCatCfg['bg'] ?>;--evb-soft-dark:<?= $evCatCfg['bgDark'] ?>">
							<td style="white-space:nowrap"><?= $item['_IsFirstDay'] ? date('g:ia', $item['_SegStart']) : '(cont.)' ?></td>
							<td style="white-space:nowrap"><?php
								if (!$item['_IsLastDay']) {
									echo '&rarr;';
								} else {
									$evEndTs = strtotime($item['EndTime']);
									echo date('g:ia', $evEndTs);
									if (date('Ymd', $evEndTs) !== date('Ymd', strtotime($item['StartTime']))) {
										echo ' (' . date('D', $evEndTs) . ')';
									}
								}
							?></td>
							<td><i class="fas fa-fw <?= $evCatCfg['icon'] ?>" style="color:<?= $evCatCfg['color'] ?>" data-tip="<?= htmlspecialchars($evCat) ?>"></i><?php if ($evSecCatCfg): ?><i class="fas fa-fw <?= $evSecCatCfg['icon'] ?>" style="color:<?= $evSecCatCfg['color'] ?>;margin-right:4px" data-tip="<?= htmlspecialchars($evSecCat) ?>"></i><?php else: ?><span style="display:inline-block;width:1.25em;margin-right:4px"></span><?php endif; ?><?= htmlspecialchars($item['Title']) ?><?php if (($evCat === 'Feast and Food' || $evSecCat === 'Feast and Food') && !empty($item['Menu'])): ?> <i class="fas fa-scroll" style="color:#e65100;font-size:10px;margin-left:4px;vertical-align:middle" data-tip="Has menu"></i><?php endif; ?></td>
							<td><?= htmlspecialchars($item['Location']) ?></td>
							<td><?php foreach ($item['Leads'] ?? [] as $li => $lead) { if ($li > 0) echo ', '; echo '<a href="' . UIR . 'Player/profile/' . (int)$lead['MundaneId'] . '">' . htmlspecialchars($lead['Persona']) . '</a>'; } ?></td>
							<td class="ev-sched-desc"><?= ev_autolink($item['Description']) ?></td>
							<?php if ($evRowEditable): ?>
							<td class="ev-del-cell">
								<button class="ev-edit-link" data-tip="Edit" onclick="evOpenScheduleEditModal(<?= (int)$item['EventScheduleId'] ?>, this)" style="background:none;border:none;cursor:pointer;color:#666;font-size:13px;padding:0 5px 0 0">
									<i class="fas fa-pencil-alt"></i>
								</button>
								<button class="ev-del-link" data-tip="Remove"
									onclick="evRemoveSchedule(this, <?= (int)$item['EventScheduleId'] ?>)"
									style="background:none;border:none;cursor:pointer;color:#e53e3e;font-size:16px;padding:0">
									&times;
								</button>
							</td>
							<?php elseif ($canManageFeast): ?><td class="ev-del-cell"></td><?php endif; ?>
						</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endforeach; ?>
			</div><!-- /#ev-schedule-container -->

			<div id="evb-root" class="evb" style="display:none"></div>
			<div class="ev-empty" id="ev-schedule-empty"<?= empty($scheduleList) ? '' : ' style="display:none"' ?>>
				<i class="fas fa-clock" style="margin-right:6px"></i>No schedule items yet
				<?php if ($canManageSchedule): ?>
				<div class="evb-empty-actions">
					<button type="button" class="ev-submit-btn evb-build-btn"><i class="fas fa-pencil-alt"></i> Build the schedule</button>
					<button type="button" class="evb-past-btn"><i class="fas fa-history"></i> Start from a past event</button>
				</div>
				<?php endif; ?>
			</div>

			</div><!-- /.ev-tab-panel (schedule) -->

			<?php // ---- Feast Tab ---- ?>
			<div class="ev-tab-panel" id="ev-tab-feast">

				<?php if ($canManageFeast || $canManageSchedule): ?>
				<div style="margin-bottom:14px">
					<button type="button" class="ev-submit-btn" style="float:right" onclick="evOpenFeastScheduleModal()">
						<i class="fas fa-plus"></i> Add Feast Item
					</button>
				</div>
				<?php endif; ?>

				<div id="ev-meal-list">
				<?php if (!empty($mealList)): ?>
				<?php foreach ($mealList as $meal): ?>
				<?php
					$_mTimeHtml = '';
					if (!empty($meal['StartTime'])) {
						$_mTimeHtml = date('g:ia', strtotime($meal['StartTime']));
						if (!empty($meal['EndTime'])) $_mTimeHtml .= ' – ' . date('g:ia', strtotime($meal['EndTime']));
					}
				?>
				<div class="ev-meal-card" id="ev-meal-card-<?= (int)$meal['EventScheduleId'] ?>" data-schedule-id="<?= (int)$meal['EventScheduleId'] ?>">
					<div class="ev-meal-card-header">
						<span class="ev-meal-title"><i class="fas fa-utensils" style="color:#e65100;margin-right:7px"></i><?= htmlspecialchars($meal['Title']) ?></span>
						<span style="display:flex;align-items:center;gap:10px">
							<?php if ($meal['Cost'] !== null): ?>
							<span class="ev-meal-cost"><?= (float)$meal['Cost'] == 0 ? '<span class="ev-meal-free">Free</span>' : '<span style="font-weight:600">$' . number_format((float)$meal['Cost'], 2) . '</span>' ?></span>
							<?php endif; ?>
							<?php if ($canManageFeast || $canManageSchedule): ?>
							<button class="ev-edit-btn" data-tip="Edit feast item"
								onclick='evOpenFeastEditModal(<?= htmlspecialchars(json_encode(["EventScheduleId"=>(int)$meal["EventScheduleId"],"Title"=>$meal["Title"],"StartTime"=>$meal["StartTime"]??"","EndTime"=>$meal["EndTime"]??"","Location"=>$meal["Location"]??"","Description"=>$meal["Description"]??"","Category"=>$meal["Category"]??"","SecondaryCategory"=>$meal["SecondaryCategory"]??"","Leads"=>$meal["Leads"]??[],"Menu"=>$meal["Menu"]??"","Cost"=>$meal["Cost"],"Dietary"=>$meal["Dietary"]??"","Allergens"=>$meal["Allergens"]??"","Modified"=>(string)($meal["Modified"]??"")]), ENT_QUOTES) ?>)'>
								<i class="fas fa-pencil-alt"></i></button>
							<button class="ev-del-link" data-tip="Remove feast item" style="background:none;border:none;cursor:pointer;color:#e53e3e;font-size:18px;padding:0;line-height:1"
								onclick="evRemoveFeastCard(this, <?= (int)$meal['EventScheduleId'] ?>)">&times;</button>
							<?php endif; ?>
						</span>
					</div>
					<?php if ($_mTimeHtml || !empty($meal['Location'])): ?>
					<div style="padding:5px 14px 0;font-size:12px;color:#718096">
						<?php if ($_mTimeHtml): ?><i class="fas fa-clock" style="margin-right:4px"></i><?= htmlspecialchars($_mTimeHtml) ?><?php endif; ?>
						<?php if (!empty($meal['Location'])): ?><?php if ($_mTimeHtml): ?> &nbsp;&middot;&nbsp; <?php endif; ?><i class="fas fa-map-marker-alt" style="margin-right:4px"></i><?= htmlspecialchars($meal['Location']) ?><?php endif; ?>
					</div>
					<?php endif; ?>
					<?php if (!empty(trim($meal['Menu'] ?? ''))): ?>
					<div class="ev-meal-menu"><?= htmlspecialchars($meal['Menu']) ?></div>
					<?php endif; ?>
					<?php
						$_mDietary   = array_filter(array_map('trim', explode(',', $meal['Dietary']   ?? '')));
						$_mAllergens = array_filter(array_map('trim', explode(',', $meal['Allergens'] ?? '')));
					?>
					<?php if (!empty($_mDietary) || !empty($_mAllergens)): ?>
					<div class="ev-meal-footer">
						<?php foreach ($_mDietary as $_tag): ?>
						<span class="ev-meal-tag ev-meal-tag-dietary"><i class="fas fa-leaf"></i><?= htmlspecialchars($_tag) ?></span>
						<?php endforeach; ?>
						<?php foreach ($_mAllergens as $_tag): ?>
						<span class="ev-meal-tag ev-meal-tag-allergen"><i class="fas fa-exclamation-triangle"></i><?= htmlspecialchars($_tag) ?></span>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
				</div>
				<?php endforeach; ?>
				<?php endif; ?>
				</div><!-- /#ev-meal-list -->

				<div class="ev-empty" id="ev-meal-empty"<?= empty($mealList) ? '' : ' style="display:none"' ?>>
					<i class="fas fa-utensils" style="margin-right:6px"></i>No meals added yet
				</div>

				<?php if ($canManageFeast && is_array($dietarySummary)): ?>
				<?php
				// Aggregate dietary summary data
				$_dsTotal        = count($dietarySummary);
				$_dsCheckedIn    = count(array_filter($dietarySummary, fn($r) => $r['CheckedIn']));
				$_dsRsvpOnly     = $_dsTotal - $_dsCheckedIn;
				$_dsAllClear     = count(array_filter($dietarySummary, fn($r) => $r['HasPrefs'] && $r['NoRestrictions']));
				$_dsWithPrefs    = array_filter($dietarySummary, fn($r) => $r['HasPrefs'] && !$r['NoRestrictions']);
				$_dsPrefsCount   = count($_dsWithPrefs);
				$_dsNoResponse   = $_dsTotal - $_dsPrefsCount - $_dsAllClear;

				$_dsDietLabels = [
					'DietVegetarian' => 'Vegetarian', 'DietVegan'   => 'Vegan',
					'DietHalal'      => 'Halal',      'DietKosher'  => 'Kosher',
					'DietKeto'       => 'Keto',       'DietPaleo'   => 'Paleo',
				];
				$_dsRestrictLabels = [
					'RestrictDairy'    => 'No Dairy',    'RestrictEggs'     => 'No Eggs',
					'RestrictFish'     => 'No Fish',     'RestrictHoney'    => 'No Honey',
					'RestrictBeef'     => 'No Beef',     'RestrictPork'     => 'No Pork',
					'RestrictPoultry'  => 'No Poultry',
					'RestrictShellfish'=> 'No Shellfish',
				];
				$_dsAllergenLabels = [
					'AllergenPeanuts'   => 'Peanuts',   'AllergenTreenuts'  => 'Tree Nuts',
					'AllergenWheat'     => 'Wheat',     'AllergenMilk'      => 'Milk',
					'AllergenEggs'      => 'Eggs',      'AllergenFish'      => 'Fish',
					'AllergenShellfish' => 'Shellfish',  'AllergenSoy'      => 'Soy',
					'AllergenSesame'    => 'Sesame',    'AllergenGarlic'    => 'Garlic',
					'AllergenGluten'    => 'Gluten',    'AllergenOnion'     => 'Onion',
					'AllergenMushroom'    => 'Mushroom',  'AllergenNightshades' => 'Nightshades',
					'AllergenCorn'        => 'Corn',      'AllergenCoconut'     => 'Coconut',
					'AllergenCocoa'       => 'Cocoa',
				];

				$_dsDietCounts    = [];
				$_dsRestrictCounts = [];
				$_dsAllergenCounts = []; // field => [mild => n, severe => n]
				foreach ($_dsWithPrefs as $_dsRow) {
					foreach (array_keys($_dsDietLabels) as $_f)     { if ($_dsRow[$_f]) $_dsDietCounts[$_f]     = ($_dsDietCounts[$_f]    ?? 0) + 1; }
					foreach (array_keys($_dsRestrictLabels) as $_f) { if ($_dsRow[$_f]) $_dsRestrictCounts[$_f] = ($_dsRestrictCounts[$_f] ?? 0) + 1; }
					foreach (array_keys($_dsAllergenLabels) as $_f) {
						if ($_dsRow[$_f] >= 1) $_dsAllergenCounts[$_f]['mild']   = ($_dsAllergenCounts[$_f]['mild']   ?? 0) + 1;
						if ($_dsRow[$_f] >= 2) $_dsAllergenCounts[$_f]['severe'] = ($_dsAllergenCounts[$_f]['severe'] ?? 0) + 1;
					}
				}
				arsort($_dsDietCounts); arsort($_dsRestrictCounts);
				uasort($_dsAllergenCounts, fn($a,$b) => (($b['severe']??0) + ($b['mild']??0)) - (($a['severe']??0) + ($a['mild']??0)));

				$_dsNamed = array_values(array_filter($dietarySummary, fn($r) => $r['HasPrefs'] && !$r['IsAnonymous']));
				?>
				<div class="ev-ds-card">
					<div class="ev-ds-title">
						<i class="fas fa-leaf"></i> Dietary Summary
						<span style="margin-left:auto;display:flex;gap:5px">
							<button type="button" class="ev-ds-action-btn" onclick="evPrintDietary()" title="Print dietary summary"><i class="fas fa-print"></i></button>
							<button type="button" class="ev-ds-action-btn" onclick="evExportDietaryCsv()" title="Download CSV"><i class="fas fa-download"></i> CSV</button>
						</span>
					</div>
					<div class="ev-ds-meta">
						<?= $_dsCheckedIn ?> checked in<?php if ($_dsRsvpOnly > 0): ?> &middot; <?= $_dsRsvpOnly ?> RSVPed only<?php endif; ?>
						<?php if ($_dsPrefsCount > 0): ?> &middot; <?= $_dsPrefsCount ?> with restrictions<?php endif; ?>
						<?php if ($_dsAllClear > 0): ?> &middot; <?= $_dsAllClear ?> no restrictions<?php endif; ?>
						<?php if ($_dsNoResponse > 0): ?><span style="color:#a0aec0;font-size:11px"> &middot; <?= $_dsNoResponse ?> no preferences set</span><?php endif; ?>
					</div>

					<?php if (!empty($_dsDietCounts)): ?>
					<div class="ev-ds-section">
						<div class="ev-ds-section-hdr">Diet</div>
						<div class="ev-ds-pills">
							<?php foreach ($_dsDietCounts as $_f => $_n): ?>
							<span class="ev-ds-pill"><?= $_n ?> <?= $_dsDietLabels[$_f] ?></span>
							<?php endforeach; ?>
						</div>
					</div>
					<?php endif; ?>

					<?php if (!empty($_dsRestrictCounts)): ?>
					<div class="ev-ds-section">
						<div class="ev-ds-section-hdr">Won't Eat</div>
						<div class="ev-ds-pills">
							<?php foreach ($_dsRestrictCounts as $_f => $_n): ?>
							<span class="ev-ds-pill"><?= $_n ?> <?= $_dsRestrictLabels[$_f] ?></span>
							<?php endforeach; ?>
						</div>
					</div>
					<?php endif; ?>

					<?php if (!empty($_dsAllergenCounts)): ?>
					<div class="ev-ds-section">
						<div class="ev-ds-section-hdr">Allergens</div>
						<div class="ev-ds-pills">
							<?php foreach ($_dsAllergenCounts as $_f => $_ac):
								$_total = ($_ac['mild'] ?? 0) + ($_ac['severe'] ?? 0);
								$_sev   = $_ac['severe'] ?? 0;
								$_mild  = ($_ac['mild'] ?? 0) - $_sev;
							?>
							<?php if ($_sev): ?><span class="ev-ds-pill ev-ds-pill-severe"><?= $_sev ?> <?= $_dsAllergenLabels[$_f] ?> (Severe)</span><?php endif; ?>
							<?php if ($_mild): ?><span class="ev-ds-pill ev-ds-pill-mild"><?= $_mild ?> <?= $_dsAllergenLabels[$_f] ?> (Mild)</span><?php endif; ?>
							<?php endforeach; ?>
						</div>
					</div>
					<?php endif; ?>

					<?php if (!empty($_dsDietCounts) || !empty($_dsRestrictCounts) || !empty($_dsAllergenCounts)): ?>
					<?php else: ?>
					<div style="font-size:12px;color:#a0aec0;font-style:italic">No dietary preferences recorded yet.</div>
					<?php endif; ?>

					<?php if (!empty($_dsNamed)): ?>
					<div class="ev-ds-named">
						<div class="ev-ds-named-hdr">Named Attendees (opted in)</div>
						<?php foreach ($_dsNamed as $_dsp): ?>
						<?php
						$_dspParts = [];
						foreach ($_dsDietLabels    as $_f => $_lbl) { if ($_dsp[$_f]) $_dspParts[] = $_lbl; }
						foreach ($_dsRestrictLabels as $_f => $_lbl) { if ($_dsp[$_f]) $_dspParts[] = $_lbl; }
						$_dspAl = [];
						foreach ($_dsAllergenLabels as $_f => $_lbl) {
							if ($_dsp[$_f] >= 2)      $_dspAl[] = $_lbl . ' (Severe)';
							elseif ($_dsp[$_f] >= 1)  $_dspAl[] = $_lbl . ' (Mild)';
						}
						if (!empty($_dspAl)) $_dspParts[] = 'Allergens: ' . implode(', ', $_dspAl);
						?>
						<div class="ev-ds-named-row">
							<span class="ev-ds-named-persona"><?= htmlspecialchars($_dsp['Persona']) ?></span>
							<span class="ev-ds-named-details"><?= !empty($_dspParts) ? implode(' &middot; ', array_map('htmlspecialchars', $_dspParts)) : '<em style="color:#a0aec0">No restrictions</em>' ?></span>
						</div>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>
				</div><!-- /.ev-ds-card -->
				<?php endif; // canManageFeast && dietarySummary ?>

			</div><!-- /.ev-tab-panel (feast) -->

			<div class="ev-tab-panel" id="ev-tab-attendance">

				<?php if ($reconciled): ?>
				<div style="background:#f0fff4;border:1px solid #68d391;border-radius:6px;padding:12px 16px;margin-bottom:14px;color:#276749;font-size:13px;line-height:1.5;">
					<i class="fas fa-check-circle" style="margin-right:6px;"></i>
					<strong>Reconciled.</strong> Past attendance has been moved to a new occurrence dated to match those records.
				</div>
				<?php endif; ?>
				<?php if ($attDateMismatch && $canManage): ?>
				<div style="background:#fffbeb;border:1px solid #f6ad55;border-radius:6px;padding:12px 16px;margin-bottom:14px;color:#7b341e;font-size:13px;line-height:1.5;">
					<strong><i class="fas fa-exclamation-triangle" style="margin-right:6px;"></i>Data mismatch detected:</strong>
					This future event has <?= count($attendanceList) ?> attendance record<?= count($attendanceList) != 1 ? 's' : '' ?> dated in the past —
					likely because this occurrence's date was edited forward after attendance was entered.
					<?php if ($canManageAttendance): ?>
					<br><br>
					<strong>Reconcile</strong> will create a new past occurrence for those dates and move the attendance there, leaving this future occurrence clean.
					<form id="ev-reconcile-form" method="post" action="<?= UIR ?>Event/detail/<?= $eventId ?>/<?= $detailId ?>/reconcile"
						  style="display:inline-block;margin-top:8px;">
						<button type="button" style="background:#c05621;color:#fff;border:none;border-radius:4px;padding:7px 16px;font-size:13px;font-weight:600;cursor:pointer;"
						        onclick="pnConfirm({title:'Reconcile Attendance?',message:'Move <?= count($attendanceList) ?> attendance record(s) to a new past occurrence? This cannot be undone.',confirmText:'Reconcile',danger:true},function(){document.getElementById('ev-reconcile-form').submit();});">
							<i class="fas fa-tools" style="margin-right:5px;"></i>Reconcile Attendance
						</button>
					</form>
					<?php endif; ?>
				</div>
				<?php endif; ?>
				<div class="ev-export-bar">
					<?php if ($kingdomId): ?>
					<a class="ev-icon-btn"
						data-tip="Attendance Report"
						style="display:inline-flex;align-items:center;gap:6px;text-decoration:none"
						href="<?= UIR ?>Reports/event_attendance/Kingdom/<?= $kingdomId ?>&filter=<?= urlencode($info['Name'] ?? '') ?>">
						<i class="fas fa-list-alt"></i> Attendance Report
					</a>
					<?php endif; ?>
					<?php if ($canManageAttendance): ?>
					<a class="ev-icon-btn" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none" href="<?= UIR ?>Event/gate/<?= $eventId ?>/<?= $detailId ?>"><i class="fas fa-door-open"></i> Gate Mode</a>
					<?php endif; ?>
					<?php if ($canManageAttendance && $checkinOpen): ?>
					<button type="button" class="ev-icon-btn" id="ev-signin-link-open-btn"
						<?php if ($isPastEvent): ?>disabled data-tip="This event has ended — sign-in links can no longer be generated."<?php else: ?>data-tip="Sign-in Link" onclick="evOpenSigninLinkModal()"<?php endif; ?>
						style="display:inline-flex;align-items:center;gap:6px"><i class="fas fa-qrcode"></i> Sign-In Link</button>
					<?php endif; ?>
					<button class="ev-icon-btn" data-tip="Export CSV" onclick="evExportAttendanceCsv()"><i class="fas fa-download"></i></button>
					<button class="ev-icon-btn" data-tip="Print" onclick="evPrintAttendance()"><i class="fas fa-print"></i></button>
				</div>
				<?php if ($canManageAttendance): ?>
				<?php if (!$checkinOpen): ?>
				<div class="ev-checkin-locked"><?php if ($evIsCancelled): ?><i class="fas fa-ban"></i> This event has been cancelled, so sign-ins are closed.<?php else: ?><i class="fas fa-clock"></i> Sign-ins for this event can be processed starting on <?= htmlspecialchars($checkinOpenLabel) ?>.<?php endif; ?></div>
				<?php else: ?>
				<div class="ev-att-form">
					<h4><i class="fas fa-plus-circle" style="margin-right:6px;color:#276749"></i>Add Attendance <button type="button" class="orkdoc-help-btn" data-tip="Learn more about RSVP &amp; Event Attendance in the ORK help library." aria-label="Learn more about RSVP &amp; Event Attendance in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('rsvp-attendance')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h4>
					<form method="post" id="ev-attendance-form" action="<?= UIR ?>EventAjax/add_attendance/<?= $eventId ?>/<?= $detailId ?>" onsubmit="evHandleAttendanceSubmit(this); return false;">
						<div class="ev-form-row">
							<div class="ev-form-field ev-pn-field">
								<label>Player</label>
								<input type="text" id="ev-PlayerName" name="PlayerName" style="width:200px"
									value="<?= htmlspecialchars($attendanceForm['PlayerName'] ?? '') ?>"
									autocomplete="off" placeholder="Search players…">
								<input type="hidden" id="ev-MundaneId" name="MundaneId"
									value="<?= (int)($attendanceForm['MundaneId'] ?? 0) ?>">
								<div class="kn-ac-results" id="ev-PlayerName-results"></div>
							</div>
							<div class="ev-form-field">
								<label>Class</label>
								<select id="ev-ClassId" name="ClassId" style="width:120px">
									<option value="">— select —</option>
									<?php foreach ($Classes ?? [] as $class): ?>
									<option value="<?= (int)$class['ClassId'] ?>"
										<?= ($attendanceForm['ClassId'] ?? '') == $class['ClassId'] ? 'selected' : '' ?>>
										<?= htmlspecialchars($class['Name']) ?>
									</option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="ev-form-field">
								<label>Credits</label>
								<input type="text" id="ev-Credits" name="Credits" style="width:55px" oninput="evSyncCredits(this.value)"
									value="<?= (float)($attendanceForm['Credits'] ?? $defaultCredits) ?>">
							</div>
							<div class="ev-form-field ev-online-field">
								<span id="ev-att-online-switch"></span>
								<input type="hidden" id="ev-att-online" name="Online" value="0">
							</div>
							<div class="ev-form-field" style="justify-content:flex-end">
								<label>&nbsp;</label>
								<button type="submit" class="ev-submit-btn">
									<i class="fas fa-plus"></i> Add
								</button>
							</div>
						</div>
						<input type="hidden" id="ev-AttendanceDate" name="AttendanceDate"
							value="<?= htmlspecialchars($evAttendanceDate) ?>">
					</form>
				</div>
				<?php endif; // $checkinOpen ?>
				<?php endif; // $canManageAttendance — re-opened below ?>

				<?php if (count($attendanceList) > 0): ?>
				<table class="display" id="ev-attendance-table" style="width:100%">
					<thead>
						<tr>
							<th>Player</th>
							<th>Kingdom</th>
							<th>Park</th>
							<th>Class</th>
							<th>Credits</th>
							<?php if ($canManageAttendance): ?>
							<th class="ev-del-cell"></th>
							<?php endif; ?>
						</tr>
					</thead>
					<tbody>
						<?php foreach ($attendanceList as $att): ?>
						<?php $_attOnline = (int)($att['Online'] ?? 0) === 1; ?>
						<tr data-att-id="<?= (int)$att['AttendanceId'] ?>" data-mundane-id="<?= (int)$att['MundaneId'] ?>" data-att-class="<?= (int)$att['ClassId'] ?>" data-att-date="<?= htmlspecialchars($att['Date'] ?? '') ?>" data-online="<?= $_attOnline ? 1 : 0 ?>">
							<td><a href="<?= UIR ?>Player/profile/<?= (int)$att['MundaneId'] ?>"><?= htmlspecialchars($att['Persona']) ?></a><?= $_attOnline ? ' ' . ork_online_badge() : '' ?></td>
							<td><?php if (!empty($att['KingdomId'])): ?><a href="<?= UIR ?>Kingdom/profile/<?= (int)$att['KingdomId'] ?>"><?= htmlspecialchars($att['KingdomName']) ?></a><?php else: ?><?= htmlspecialchars($att['KingdomName'] ?? '') ?><?php endif; ?></td>
							<td><?php if (!empty($att['ParkId'])): ?><a href="<?= UIR ?>Park/profile/<?= (int)$att['ParkId'] ?>"><?= htmlspecialchars($att['ParkName']) ?></a><?php else: ?><?= htmlspecialchars($att['ParkName'] ?? '') ?><?php endif; ?></td>
							<td class="ev-class-cell"><?= htmlspecialchars($att['ClassName']) ?></td>
							<td class="ev-credits-cell"><?= htmlspecialchars($att['Credits']) ?></td>
							<?php if ($canManageAttendance): ?>
							<td class="ev-del-cell">
								<button class="ev-icon-btn" data-tip="Edit class &amp; credits" style="color:#9ca3af;border:none;background:none;padding:2px 4px;font-size:0.8rem;" onclick="evOpenAttEdit(this)"><i class="fas fa-pencil-alt"></i></button>
								<a class="ev-del-link" data-tip="Remove" href="#"
									data-del-url="<?= UIR ?>AttendanceAjax/attendance/<?= (int)$att['AttendanceId'] ?>/delete"
									onclick="evConfirmAttDelete(event, this)">×</a>
							</td>
							<?php endif; ?>
						</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php else: ?>
				<div class="ev-empty">
					<i class="fas fa-clipboard" style="margin-right:6px"></i>No attendance recorded yet
				</div>
				<?php endif; ?>

			</div><!-- /.ev-tab-panel -->

			<?php /* [TOURNAMENTS HIDDEN] tab panel */ ?>

			<?php // ---- RSVPs Tab ---- ?>
			<div class="ev-tab-panel" id="ev-tab-rsvp">
				<?php if (!$checkinOpen): ?>
				<div class="ev-checkin-locked"><?php if ($evIsCancelled): ?><i class="fas fa-ban"></i> This event has been cancelled, so sign-ins are closed.<?php else: ?><i class="fas fa-clock"></i> Sign-ins for this event can be processed starting on <?= htmlspecialchars($checkinOpenLabel) ?>.<?php endif; ?></div>
				<?php endif; ?>
				<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin:0 0 12px">
					<p class="ev-rsvp-summary" style="font-size:.95em;color:#4a5568;margin:0">
						<i class="fas fa-check-circle ev-rsvp-going-icon" style="margin-right:4px;color:#276749"></i>
						<strong><?= $rsvpCounts['going'] ?></strong> Going
						&nbsp;&nbsp;
						<i class="fas fa-star ev-rsvp-interested-icon" style="margin-right:4px;color:#b7791f"></i>
						<strong><?= $rsvpCounts['interested'] ?></strong> Interested
					</p>
					<div style="display:flex;gap:6px">
						<?php if ($canManageAttendance): ?>
						<a class="ev-icon-btn" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none" href="<?= UIR ?>Event/gate/<?= $eventId ?>/<?= $detailId ?>"><i class="fas fa-door-open"></i> Gate Mode</a>
						<button type="button" class="ev-icon-btn" style="display:inline-flex;align-items:center;gap:6px" data-pay="0"><i class="fas fa-receipt"></i> Add Paid Ticket</button>
						<?php endif; ?>
						<button class="ev-icon-btn" data-tip="Export CSV" onclick="evExportRsvpCsv()"><i class="fas fa-download"></i></button>
						<button class="ev-icon-btn" data-tip="Print" onclick="evPrintRsvp()"><i class="fas fa-print"></i></button>
					</div>
				</div>
				<?php if ($loggedIn && count($rsvpList) > 0): ?>
					<div style="margin-bottom:10px;position:relative;">
						<i class="fas fa-search" style="position:absolute;left:9px;top:50%;transform:translateY(-50%);color:#a0aec0;font-size:12px;pointer-events:none"></i>
						<input type="text" id="ev-rsvp-search" placeholder="Filter by name…" oninput="evFilterRsvp(this.value)"
							style="width:100%;box-sizing:border-box;padding:6px 28px 6px 28px;border:1px solid var(--ork-input-border);border-radius:5px;font-size:13px;color:#2d3748;background:var(--ork-input-bg);">
						<button id="ev-rsvp-clear" onclick="evClearRsvpSearch()" data-tip="Clear search"
							style="display:none;position:absolute;right:7px;top:50%;transform:translateY(-50%);background:none;border:none;color:#a0aec0;font-size:14px;cursor:pointer;padding:0;line-height:1;">&times;</button>
					</div>
					<table class="ev-table" id="ev-rsvp-table">
						<thead>
							<tr>
									<th>Player</th>
									<th>Kingdom</th>
									<th>Park</th>
									<th>Status</th>
									<th style="white-space:nowrap">Waivered?
									<span class="ev-rsvp-th-tooltip" style="font-size:11px;color:#a0aec0;margin-left:2px">(?)<span class="ev-rsvp-th-tip">This column indicates that the player's profile is marked as having a waiver. Please follow your kingdom, park, and/or event policy for confirming or completing waivers at check-in if necessary.</span></span>
								</th>
									<?php if ($canManageAttendance): ?>
									<th>Paid for</th>
									<th style="text-align:right;white-space:nowrap">
										<label style="display:block;font-size:10px;font-weight:600;color:#718096;text-transform:uppercase;letter-spacing:.04em;margin-bottom:3px">Sign-in Credits</label>
										<input type="number" id="ev-rsvp-credits" value="1" min="0.25" step="0.25"
											style="width:55px;padding:3px 5px;border:1px solid var(--ork-input-border);border-radius:4px;font-size:12px;text-align:center;background:var(--ork-card-bg)"
											oninput="evSyncCredits(this.value)" data-tip="Credits to assign on quick check-in">
									</th>
									<?php endif; ?>
								</tr>
						</thead>
						<tbody>
							<?php foreach ($rsvpList as $attendee): ?>
							<tr>
								<td><a href="<?= UIR ?>Player/profile/<?= $attendee['MundaneId'] ?>"><?= htmlspecialchars($attendee['Persona']) ?></a><?php if (!empty($attendee['IsLegend'])): ?> <span class="legend-pill">Legend</span><?php endif; ?><?php if (!empty($attendee['Banned'])): ?> <span class="ev-off-pill">BANNED</span><?php endif; ?></td>
								<td style="white-space:nowrap"><?php if (!empty($attendee['KingdomId']) && !empty($attendee['KingdomAbbr'])): ?><a href="<?= UIR ?>Kingdom/profile/<?= (int)$attendee['KingdomId'] ?>" target="_blank" rel="noopener"><?= htmlspecialchars($attendee['KingdomAbbr']) ?></a><?php else: ?><?= htmlspecialchars($attendee['KingdomAbbr'] ?? '') ?><?php endif; ?></td>
								<td style="white-space:nowrap"><?php if (!empty($attendee['ParkId']) && !empty($attendee['ParkAbbr'])): ?><a href="<?= UIR ?>Park/profile/<?= (int)$attendee['ParkId'] ?>" target="_blank" rel="noopener"><?= htmlspecialchars($attendee['ParkAbbr']) ?></a><?php else: ?><?= htmlspecialchars($attendee['ParkAbbr'] ?? '') ?><?php endif; ?></td>
								<td style="white-space:nowrap">
									<?php if ($attendee['Status'] === 'going'): ?>
										<i class="fas fa-check-circle ev-rsvp-going-icon" style="color:#276749;margin-right:4px"></i>Going
									<?php else: ?>
										<i class="fas fa-star ev-rsvp-interested-icon" style="color:#b7791f;margin-right:4px"></i>Interested
									<?php endif; ?>
								</td>
								<td style="text-align:center;white-space:nowrap">
									<?php if (!empty($attendee['Waivered'])): ?>
										<i class="fas fa-check-circle" style="color:#276749" data-tip="Waivered"></i>
									<?php else: ?>
										<i class="fas fa-circle" style="color:#cbd5e0" data-tip="Not waivered"></i>
									<?php endif; ?>
								</td>
								<?php if ($canManageAttendance): ?>
								<td class="ev-pay-cell" data-paid="<?= (int)$attendee['MundaneId'] ?>"><span class="ev-pay-for"><?= htmlspecialchars(implode(', ', ($gateTickets[$attendee['MundaneId']]['Tickets'] ?? []))) ?></span><?php if (empty($attendee['IsLegend'])): ?> <button type="button" class="ev-pay-btn" data-pay="<?= (int)$attendee['MundaneId'] ?>" data-persona="<?= htmlspecialchars($attendee['Persona'], ENT_QUOTES) ?>"><?= ($gateTickets[$attendee['MundaneId']]['Tickets'] ?? []) ? 'Edit' : 'Mark paid' ?></button><?php endif; ?></td>
								<td style="text-align:right;white-space:nowrap">
									<?php if (empty($attendee['IsLegend'])): ?>
									<?php if (!isset($checkedInIds[$attendee['MundaneId']]) && $checkinOpen && !empty($attendee['LastClassId'])): ?>
									<button class="ev-checkin-btn ev-checkin-as-btn" type="button"
										data-mundane="<?= (int)$attendee['MundaneId'] ?>"
										onclick="evQuickCheckin(this, <?= (int)$attendee['MundaneId'] ?>, <?= (int)$attendee['LastClassId'] ?>)">
										<i class="fas fa-user-check"></i> <span class="ev-checkin-label">Check-in </span>as <?= htmlspecialchars($attendee['LastClassName'] ?? '') ?>
									</button>
									<?php endif; ?>
									<button class="ev-checkin-btn<?= isset($checkedInIds[$attendee['MundaneId']]) ? ' ev-checkin-done' : '' ?>" type="button"
										data-mundane="<?= (int)$attendee['MundaneId'] ?>"
										data-persona="<?= htmlspecialchars($attendee['Persona'], ENT_QUOTES) ?>"
										<?php if (!isset($checkedInIds[$attendee['MundaneId']]) && $checkinOpen): ?>
										onclick="evOpenCheckinModal(<?= (int)$attendee['MundaneId'] ?>, <?= htmlspecialchars(json_encode($attendee['Persona']), ENT_QUOTES) ?>)"
										<?php else: ?>disabled<?php endif; ?>>
										<i class="fas fa-user-check"></i> <?= isset($checkedInIds[$attendee['MundaneId']]) ? 'Checked In' : '<span class="ev-checkin-label">Check-in </span>as...' ?>
									</button>
									<?php endif; ?>
									<button class="ev-rsvp-del-btn" type="button"
										onclick="evDeleteRsvp(this, <?= (int)$attendee['MundaneId'] ?>)" data-tip="Remove RSVP">
										<i class="fas fa-times"></i>
									</button>
								</td>
								<?php endif; ?>
							</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php elseif ($rsvpCount === 0 && !$paidNoRsvp): ?>
				<?php // Keyed on the COUNT, not the list: the roster list is only
				      // populated for attendance managers, so a plain player on an
				      // event with RSVPs used to see the counts contradicted by a
				      // "No RSVPs yet" empty state right below them. ?>
				<div class="ev-empty">
					<i class="fas fa-calendar-check" style="margin-right:6px"></i><?php echo $isPastEvent ? 'No RSVPs' : 'No RSVPs yet' ?>
				</div>
				<?php endif; ?>
				<?php if ($paidNoRsvp): ?>
				<h4 class="ev-paid-hdr">Paid, no RSVP (<?= count($paidNoRsvp) ?>)</h4>
				<p class="ev-paid-note">Only officers and event staff see this. Each of them has been asked to join the RSVP list.</p>
				<table class="ev-table" id="ev-paid-table">
					<thead><tr><th>Player</th><th>Park</th><th>Paid for</th><th></th></tr></thead>
					<tbody>
						<?php foreach ($paidNoRsvp as $_pid => $_paid): ?>
						<tr>
							<td><a href="<?= UIR ?>Player/profile/<?= (int)$_pid ?>"><?= htmlspecialchars($_paid['Persona']) ?></a><?php if ($_paid['Banned']): ?> <span class="ev-off-pill">BANNED</span><?php endif; ?></td>
							<td><?= htmlspecialchars($_paid['Abbr']) ?></td>
							<td class="ev-pay-cell" data-paid="<?= (int)$_pid ?>"><span class="ev-pay-for"><?= htmlspecialchars(implode(', ', $_paid['Tickets'])) ?></span> <button type="button" class="ev-pay-btn" data-pay="<?= (int)$_pid ?>" data-persona="<?= htmlspecialchars($_paid['Persona'], ENT_QUOTES) ?>"><?= $_paid['Tickets'] ? 'Edit' : 'Mark paid' ?></button></td>
							<td style="text-align:right"><?= $_paid['AttendanceId'] > 0 ? 'Checked in' : '' ?></td>
						</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php endif; ?>
			</div><!-- /.ev-tab-panel -->

			<?php // ---- Staff Tab ---- ?>
			<div class="ev-tab-panel" id="ev-tab-staff">

				<?php if ($canManageStaff): ?>
				<div style="margin-bottom:14px">
					<button type="button" class="ev-submit-btn" style="float:right" onclick="evOpenStaffModal()">
						<i class="fas fa-plus"></i> Add Staff
					</button>
				</div>
				<div id="ev-staff-lead-note" class="evb-staff-note" aria-live="polite"></div>
				<?php endif; ?>

				<?php
				// Category name => definition, for the bold colour of each "Leads" chip.
				$evStaffCats = $ScheduleCategories ?? [];
				?>
				<?php if (!empty($StaffList)): ?>
				<table class="ev-table" id="ev-staff-table">
					<thead>
						<tr>
							<th>Player</th>
							<th>Role</th>
							<th>Leads</th>
							<th>Can Manage</th>
							<th>Attendance</th>
							<th>Schedule</th>
							<th>Feast</th>
							<?php if ($canManageStaff): ?><th class="ev-del-cell">&times;</th><?php endif; ?>
						</tr>
					</thead>
					<tbody id="ev-staff-tbody">
						<?php foreach ($StaffList as $staff): ?>
						<tr id="ev-staff-row-<?= (int)$staff['EventStaffId'] ?>"
							data-mundane-id="<?= (int)$staff['MundaneId'] ?>"
							data-persona="<?= htmlspecialchars($staff['Persona']) ?>"
							data-role="<?= htmlspecialchars($staff['RoleName']) ?>"
							data-manage="<?= (int)!empty($staff['CanManage']) ?>"
							data-attendance="<?= (int)!empty($staff['CanAttendance']) ?>"
							data-schedule="<?= (int)!empty($staff['CanSchedule']) ?>"
							data-feast="<?= (int)!empty($staff['CanFeast']) ?>"
							data-lead-categories="<?= htmlspecialchars(json_encode(array_values($staff['LeadCategories'] ?? []))) ?>">
							<td><a href="<?= UIR ?>Player/profile/<?= (int)$staff['MundaneId'] ?>"><?= htmlspecialchars($staff['Persona']) ?></a></td>
							<td><?= htmlspecialchars($staff['RoleName']) ?></td>
							<td class="evb-staff-leads"><?php if (empty($staff['LeadCategories'])): ?><span class="evb-staff-none">&mdash;</span><?php else: foreach ($staff['LeadCategories'] as $leadCat): ?><span class="evb-cat-chip" data-category="<?= htmlspecialchars($leadCat) ?>" style="--evb-cat:<?= htmlspecialchars($evStaffCats[$leadCat]['bold'] ?? '#616161') ?>"><?= htmlspecialchars($leadCat) ?></span><?php endforeach; endif; ?></td>
							<td><?= $staff['CanManage'] ? '<i class="fas fa-check" style="color:#276749"></i>' : '<i class="fas fa-times" style="color:#a0aec0"></i>' ?></td>
							<td><?= $staff['CanAttendance'] ? '<i class="fas fa-check" style="color:#276749"></i>' : '<i class="fas fa-times" style="color:#a0aec0"></i>' ?></td>
							<td><?= $staff['CanSchedule'] ? '<i class="fas fa-check" style="color:#276749"></i>' : '<i class="fas fa-times" style="color:#a0aec0"></i>' ?></td>
							<td><?= $staff['CanFeast'] ? '<i class="fas fa-check" style="color:#276749"></i>' : '<i class="fas fa-times" style="color:#a0aec0"></i>' ?></td>
							<?php if ($canManageStaff): ?>
							<td class="ev-del-cell" style="white-space:nowrap">
								<button class="ev-del-link" data-tip="Edit"
									onclick="evEditStaff(this, <?= (int)$staff['EventStaffId'] ?>)"
									style="background:none;border:none;cursor:pointer;color:#4299e1;font-size:14px;padding:0 8px 0 0">
									<i class="fas fa-pencil-alt"></i>
								</button>
								<button class="ev-del-link" data-tip="Remove"
									onclick="evRemoveStaff(this, <?= (int)$staff['EventStaffId'] ?>)"
									style="background:none;border:none;cursor:pointer;color:#e53e3e;font-size:16px;padding:0">
									&times;
								</button>
							</td>
							<?php endif; ?>
						</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php else: ?>
				<div class="ev-empty" id="ev-staff-empty">
					<i class="fas fa-id-badge" style="margin-right:6px"></i>No staff assigned yet
				</div>
				<?php endif; ?>

			</div><!-- /.ev-tab-panel (staff) -->

			<?php if ($hasMapTab): ?>
			<?php
				$mapQuery    = urlencode($mapQueryAddress);
				$mapOpenUrl  = $mapQueryAddress ? 'https://maps.google.com/maps?q=' . $mapQuery : ($mapLink ?: null);
				// Always an embed iframe (free), never a JS-API pin map: JS-API map
				// loads bill against the Dynamic Maps SKU past 10,000 a month, and the
				// park/event pin maps pushed ORK well past that in late October 2026.
				if ($mapLink && strpos($mapLink, 'q=@') !== false) {
					// lat/lng link — strip @ for embed (Google Maps embed doesn't accept @)
					$mapEmbedUrl = str_replace('?q=@', '?q=', $mapLink) . '&output=embed&z=14';
				} else {
					$mapEmbedUrl = 'https://maps.google.com/maps?q=' . $mapQuery . '&output=embed';
				}
				if (!$mapOpenUrl) $mapOpenUrl = 'https://maps.google.com/maps?q=' . $mapQuery;
			?>
			<?php // ---- Map Tab ---- ?>
			<div class="ev-tab-panel" id="ev-tab-map">
				<div style="margin-bottom:10px;display:flex;justify-content:flex-end">
					<a href="<?= htmlspecialchars($mapOpenUrl) ?>" target="_blank" class="pk-btn pk-btn-secondary" style="font-size:13px;padding:6px 14px;text-decoration:none">
						<i class="fas fa-external-link-alt" style="margin-right:6px"></i>Open in Maps
					</a>
				</div>
				<div style="width:100%;border-radius:8px;overflow:hidden;border:1px solid var(--ork-border)">
					<iframe
						src="<?= htmlspecialchars($mapEmbedUrl) ?>"
						width="100%"
						height="400"
						style="border:0;display:block"
						allowfullscreen=""
						loading="lazy"
						referrerpolicy="no-referrer-when-downgrade"
					></iframe>
				</div>
			</div><!-- /.ev-tab-panel -->
			<?php endif; ?>

			<?php if ($canManage): ?>
			<div class="ev-tab-panel" id="ev-tab-admin">
				<?php if (!$checkinOpen): ?>
				<div class="ev-checkin-locked"><?php if ($evIsCancelled): ?><i class="fas fa-ban"></i> This event has been cancelled, so sign-ins are closed.<?php else: ?><i class="fas fa-clock"></i> Sign-ins for this event can be processed starting on <?= htmlspecialchars($checkinOpenLabel) ?>.<?php endif; ?></div>
				<?php endif; ?>
				<ul style="margin:0;padding:0;list-style:none;display:flex;flex-wrap:wrap;gap:8px">
					<li>
						<a href="<?= UIR ?>Admin/permissions/Event/<?= $eventId ?>/<?= $detailId ?>" class="ev-admin-link-btn">
							<i class="fas fa-key"></i> Roles &amp; Permissions
						</a>
					</li>
					<li>
						<button type="button" class="ev-admin-link-btn" onclick="evOpenOccStatusModal()">
							<i class="fas fa-ban"></i> <?= $evOccStatus === 'scheduled' ? 'Cancel or Postpone' : 'Change Cancellation' ?>
						</button>
					</li>
				</ul>
				<h4 class="ev-hist-title"><i class="fas fa-history"></i> History</h4>
				<div id="ev-hist" class="ev-hist" aria-live="polite"></div>
				<button type="button" id="ev-hist-more" class="ev-btn ev-btn-outline ev-hist-more" style="display:none">Show older changes</button>
			</div><!-- /.ev-tab-panel -->
			<?php endif; ?>

		</div><!-- /.ev-tabs -->
	</div><!-- /.ev-main -->

</div><!-- /.ev-layout -->

<?php if ($CanManageEvent ?? false): ?>
<div class="ev-modal-overlay" id="ev-edit-modal">
	<div class="ev-modal">
		<div class="ev-modal-header">
			<h3><i class="fas fa-pencil-alt" style="margin-right:8px"></i>Edit Event Details <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Creating Events in the ORK help library." aria-label="Learn more about Creating Events in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('creating-events')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h3>
			<button class="ev-modal-close" type="button" onclick="evCloseEditModal()">&times;</button>
		</div>
		<form method="post" id="ev-edit-form" action="<?= UIR ?>Event/detail/<?= $eventId ?>/<?= $detailId ?>/edit">
			<div class="ev-modal-body">

				<?php if ($isPastEvent): ?>
				<div class="ev-modal-warning-box">
					<i class="fas fa-exclamation-triangle" style="margin-right:6px;flex-shrink:0;margin-top:2px"></i>
					<span><strong>Stop!</strong> You are editing a past event. This can impact data for the event including attendance credit assignment. Use caution before proceeding.</span>
				</div>
				<?php endif; ?>

				<div class="ev-modal-section">
					<h4>Event Name &amp; Type</h4>
					<div class="ev-modal-row">
						<div class="ev-modal-field" style="flex:2">
							<label>Name</label>
							<input type="text" name="EventName" value="<?= htmlspecialchars($info['Name'] ?? '') ?>" required>
						</div>
						<div class="ev-modal-field" style="flex:1">
							<label>Event Type</label>
							<select name="EventType">
								<option value="">-- None --</option>
								<option value="Coronation"<?= ($eventType === 'Coronation') ? ' selected' : '' ?>>Coronation</option>
								<option value="Midreign"<?= ($eventType === 'Midreign') ? ' selected' : '' ?>>Midreign</option>
								<option value="Endreign"<?= ($eventType === 'Endreign') ? ' selected' : '' ?>>Endreign</option>
								<option value="Crown Qualifications"<?= ($eventType === 'Crown Qualifications') ? ' selected' : '' ?>>Crown Qualifications</option>
								<option value="Day Event"<?= ($eventType === 'Day Event') ? ' selected' : '' ?>>Day Event</option>
								<option value="Park Raid"<?= ($eventType === 'Park Raid') ? ' selected' : '' ?>>Park Raid</option>
								<option value="Meeting"<?= ($eventType === 'Meeting') ? ' selected' : '' ?>>Meeting</option>
								<option value="Althing"<?= ($eventType === 'Althing') ? ' selected' : '' ?>>Althing</option>
								<option value="Interkingdom Event"<?= ($eventType === 'Interkingdom Event') ? ' selected' : '' ?>>Interkingdom Event</option>
								<option value="Weaponmaster"<?= ($eventType === 'Weaponmaster') ? ' selected' : '' ?>>Weaponmaster</option>
								<option value="Warmaster"<?= ($eventType === 'Warmaster') ? ' selected' : '' ?>>Warmaster</option>
								<option value="Dragonmaster"<?= ($eventType === 'Dragonmaster') ? ' selected' : '' ?>>Dragonmaster</option>
								<option value="Other"<?= ($eventType === 'Other') ? ' selected' : '' ?>>Other</option>
							</select>
						</div>
					</div>
				</div>

				<div class="ev-modal-section">
					<h4>Dates</h4>
					<div class="ev-modal-row">
						<div class="ev-modal-field">
							<label>Start Date &amp; Time</label>
							<input type="text" name="StartDate" id="ev-fp-start" autocomplete="off"
								value="<?php $sTs = $eventStart ? strtotime($eventStart) : 0; echo ($sTs > 0) ? date('Y-m-d\TH:i', $sTs) : ''; ?>">
						</div>
						<div class="ev-modal-field">
							<label>End Date &amp; Time</label>
							<input type="text" name="EndDate" id="ev-fp-end" autocomplete="off"
								value="<?php $eTs = $eventEnd ? strtotime($eventEnd) : 0; echo ($eTs > 0) ? date('Y-m-d\TH:i', $eTs) : ''; ?>">
						</div>
					</div>
				</div>

				<div class="ev-modal-section" id="ev-fees-section">
					<h4>Admission &amp; Fees</h4>
					<div id="ev-fees-list" style="margin-bottom:8px"></div>
					<button type="button" onclick="evFeesAdd()" style="background:#ebf8ff;border:1px solid #90cdf4;color:#2b6cb0;border-radius:4px;padding:4px 10px;font-size:12px;cursor:pointer">
						<i class="fas fa-plus"></i> Add Fee
					</button>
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

				<div class="ev-modal-section">
					<h4>Description</h4>
					<div class="ev-modal-row">
						<div class="ev-modal-field ev-field-full">
							<label style="display:flex;align-items:center;gap:6px;">
								<span class="kn-admin-hint-inline">(optional — Markdown supported)</span>
								<button type="button" class="kn-md-help-btn" onclick="document.getElementById('ev-md-help-overlay').classList.add('kn-open')" data-tip="Markdown help">?</button>
								<button type="button" class="ev-help-write-btn"
									data-target='#ev-edit-modal textarea[name="Description"]'
									data-event-name="<?= htmlspecialchars($info['Name'] ?? '') ?>"
									onclick="evHelpMeWrite(this)">
									<i class="fas fa-magic"></i> Help Me Write…
								</button>
							</label>
							<textarea name="Description" rows="5"><?= htmlspecialchars(rawurldecode($description)) ?></textarea>
						</div>
					</div>
				</div>

				<div class="ev-modal-section" id="ev-links-section">
					<h4>External Links</h4>
					<div id="ev-links-list" style="margin-bottom:8px"></div>
					<button type="button" onclick="evLinksAdd()" style="background:#ebf8ff;border:1px solid #90cdf4;color:#2b6cb0;border-radius:4px;padding:4px 10px;font-size:12px;cursor:pointer">
						<i class="fas fa-plus"></i> Add Link
					</button>
					<input type="hidden" name="ExternalLinks" id="ev-links-json">
				</div>

				<div class="ev-modal-section">
					<h4>Location</h4>
					<?php if ($parkId > 0 || $atParkId > 0): ?>
					<div class="ev-modal-info-box"><i class="fas fa-info-circle"></i> If no address is provided, the park address will be used.</div>
					<?php endif; ?>
					<div class="ev-modal-row">
						<div class="ev-modal-field ev-field-full">
							<label>Address</label>
							<input type="text" name="Address"
								value="<?= htmlspecialchars($cd['Address'] ?? '') ?>">
						</div>
					</div>
					<div class="ev-modal-row">
						<div class="ev-modal-field">
							<label>City</label>
							<input type="text" name="City" value="<?= htmlspecialchars($city) ?>">
						</div>
						<div class="ev-modal-field">
							<label>Province / State</label>
							<input type="text" name="Province" value="<?= htmlspecialchars($province) ?>">
						</div>
						<div class="ev-modal-field" style="max-width:120px">
							<label>Postal Code</label>
							<input type="text" name="PostalCode"
								value="<?= htmlspecialchars($cd['PostalCode'] ?? '') ?>">
						</div>
						<div class="ev-modal-field" style="max-width:120px">
							<label>Country</label>
							<input type="text" name="Country" value="<?= htmlspecialchars($country) ?>">
						</div>
					</div>
				</div>

				<div class="ev-modal-section">
					<h4>Map Link</h4>
					<div class="ev-modal-row">
						<div class="ev-modal-field">
							<label>Map URL</label>
							<input type="text" name="MapUrl"
								value="<?= htmlspecialchars($mapUrl) ?>" placeholder="https://maps.google.com/…">
						</div>
						<div class="ev-modal-field">
							<label>Map Link Text</label>
							<input type="text" name="MapUrlName"
								value="<?= htmlspecialchars($mapUrlName) ?>" placeholder="Campsite Map">
						</div>
					</div>
				</div>

			</div><!-- /.ev-modal-body -->
		</form>
<?php $evSchedCount = count($ScheduleList ?? []); if ($evSchedCount > 0): ?>
		<div class="ev-modal-notice-box" id="ev-date-shift-warning" hidden>
			<i class="fas fa-exclamation-triangle" style="margin-right:6px;flex-shrink:0;margin-top:2px"></i>
			<span class="ev-shift-all">Heads up: changing the date of this event will also move all <?= $evSchedCount ?> schedule <?= $evSchedCount === 1 ? 'item' : 'items' ?>!</span>
			<span class="ev-shift-some" hidden>Heads up: changing the end date of this event may also move some of its <?= $evSchedCount ?> schedule <?= $evSchedCount === 1 ? 'item' : 'items' ?>!</span>
		</div>
<?php endif; ?>
		<div class="ev-modal-footer" style="justify-content:space-between;align-items:center;display:flex">
			<div>
<?php if ($canDelete): ?>
				<form method="post" action="<?= UIR ?>Event/detail/<?= $eventId ?>/<?= $detailId ?>/deletedetail" style="margin:0" onsubmit="evConfirmDeleteOccurrence(event, this)">
					<button type="submit" class="ev-modal-btn-delete">
						<i class="fas fa-trash-alt" style="margin-right:5px"></i>Delete Occurrence
					</button>
				</form>
<?php else: ?>
				<span class="ev-del-detail-wrap" onmouseenter="evPositionDelTooltip(this)" onmouseleave="">
					<button type="button" class="ev-modal-btn-delete ev-modal-btn-delete-disabled" disabled>
						<i class="fas fa-trash-alt" style="margin-right:5px"></i>Delete Occurrence
					</button>
					<span class="ev-del-detail-tooltip">You cannot delete an event that has associated attendance or RSVP data. You can cancel it instead.</span>
				</span>
<?php endif; ?>
<?php if ($evOccStatus === 'scheduled'): ?>
				<button type="button" class="ev-modal-btn-cancel" onclick="evOpenOccStatusModal()">Cancel or Postpone Event</button>
<?php endif; ?>
			</div>
			<div style="display:flex;gap:8px">
				<button type="button" class="ev-modal-btn-cancel" onclick="evCloseEditModal()">Cancel</button>
				<button type="submit" form="ev-edit-form" class="ev-modal-btn-save" id="ev-edit-save-btn" disabled>
					<i class="fas fa-save" style="margin-right:5px"></i>Save Changes
				</button>
			</div>
		</div>
	</div>
</div><!-- /.ev-edit-modal -->

<div class="ev-modal-overlay" id="ev-occ-modal" role="dialog" aria-modal="true" aria-labelledby="ev-occ-title">
	<div class="ev-modal" style="max-width:480px">
		<div class="ev-modal-header">
			<h3 id="ev-occ-title"><i class="fas fa-ban" style="margin-right:8px"></i>Cancel or Postpone <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Creating Events in the ORK help library." aria-label="Learn more about Creating Events in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('creating-events')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h3>
			<button class="ev-modal-close" type="button" onclick="evCloseOccStatusModal()" aria-label="Close">&times;</button>
		</div>
		<form id="ev-occ-form" onsubmit="evSaveOccStatus(); return false;">
			<div class="ev-modal-body">
				<div class="ev-occ-choices">
					<label><input type="radio" name="OccurrenceStatus" value="cancelled"<?= $evOccStatus !== 'postponed' ? ' checked' : '' ?>> <span><strong>Cancelled</strong><br>It is not happening. No one can RSVP.</span></label>
					<label><input type="radio" name="OccurrenceStatus" value="postponed"<?= $evOccStatus === 'postponed' ? ' checked' : '' ?>> <span><strong>Postponed</strong><br>It will happen later. RSVPs stay open.</span></label>
				</div>
				<div class="ev-modal-row">
					<div class="ev-modal-field">
						<label for="ev-occ-note">Note (optional, shown to everyone)</label>
						<textarea id="ev-occ-note" name="Note" maxlength="500" rows="3" placeholder="The site is closed because of flooding."><?= htmlspecialchars($evOccNote) ?></textarea>
					</div>
				</div>
				<p class="ev-occ-hint">
					<?php if ($isPastEvent): ?>
					This event is over, so no one will be notified.
					<?php elseif ($evtIsDraft): ?>
					This event is a draft, so no one will be notified.
					<?php elseif ($rsvpCount > 0): ?>
					<?= (int)$rsvpCount ?> <?= (int)$rsvpCount === 1 ? 'person has' : 'people have' ?> RSVP'd. They get a notification when the status changes, but not when you only edit the note.
					<?php else: ?>
					No one has RSVP'd yet, so there is no one to notify.
					<?php endif; ?>
				</p>
			</div>
			<div class="ev-modal-footer">
				<button type="button" class="ev-modal-btn-cancel" onclick="evCloseOccStatusModal()">Close</button>
				<button type="submit" class="ev-modal-btn-save" id="ev-occ-save">Save</button>
			</div>
		</form>
	</div>
</div><!-- /#ev-occ-modal -->

<?php endif; ?>

<?php if ($canManageAttendance): ?>
<div class="ev-modal-overlay" id="ev-checkin-modal">
	<div class="ev-modal">
		<div class="ev-modal-header">
			<h3><i class="fas fa-user-check" style="margin-right:8px"></i>Check In <span id="ev-checkin-name"></span></h3>
			<button class="ev-modal-close" type="button" onclick="evCloseCheckinModal()">&times;</button>
		</div>
		<form id="ev-checkin-form"
			action="<?= UIR ?>EventAjax/add_attendance/<?= $eventId ?>/<?= $detailId ?>"
			onsubmit="evHandleCheckinSubmit(this); return false;">
			<input type="hidden" name="MundaneId" id="ev-checkin-mundane-id">
			<input type="hidden" name="AttendanceDate" value="<?= htmlspecialchars($evAttendanceDate) ?>">
			<div class="ev-modal-body">
				<div class="ev-modal-row">
					<div class="ev-modal-field">
						<label>Class</label>
						<select name="ClassId">
							<?php foreach ($Classes ?? [] as $class): ?>
							<option value="<?= (int)$class['ClassId'] ?>"><?= htmlspecialchars($class['Name']) ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="ev-modal-field" style="max-width:100px">
						<label>Credits</label>
						<input type="number" name="Credits" value="1" min="0.25" step="0.25" oninput="evSyncCredits(this.value)">
					</div>
				</div>
				<div class="ev-modal-row">
					<span id="ev-checkin-online-switch"></span>
					<input type="hidden" id="ev-checkin-online" name="Online" value="0">
				</div>
			</div>
			<div class="ev-modal-footer">
				<button type="button" class="ev-modal-btn-cancel" onclick="evCloseCheckinModal()">Cancel</button>
				<button type="submit" class="ev-modal-btn-save">
					<i class="fas fa-user-check" style="margin-right:5px"></i>Check In
				</button>
			</div>
		</form>
	</div>
</div><!-- /.ev-checkin-modal -->

<div class="ev-modal-overlay" id="ev-pay-modal" role="dialog" aria-modal="true" aria-labelledby="ev-pay-title">
	<div class="ev-modal" style="max-width:480px">
		<div class="ev-modal-header">
			<h3><span id="ev-pay-title">Payments</span> <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Event Payments &amp; Paid Tickets in the ORK help library." aria-label="Learn more about Event Payments &amp; Paid Tickets in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('event-payments')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h3>
			<button class="ev-modal-close" type="button" data-close aria-label="Close">&times;</button>
		</div>
		<div class="ev-modal-body" id="ev-pay-body"></div>
		<div class="ev-modal-footer">
			<button type="button" class="ev-modal-btn-cancel" data-close>Close</button>
			<button type="button" class="ev-modal-btn-save" id="ev-pay-save" disabled>Record payment</button>
		</div>
	</div>
</div>
<script>window.EvPayConfig = <?= json_encode([
	'uir' => UIR,
	'path' => $eventId . '/' . $detailId,
	'ticketTypes' => array_map(fn ($f) => ['Type' => (string)$f['AdmissionType'], 'Cost' => (float)$f['Cost']], $eventFees),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-payments.js?v=<?= filemtime(__DIR__ . '/script/event-payments.js') ?>"></script>
<?php endif; ?>

<!-- Markdown Help Modal -->
<div id="ev-md-help-overlay" onclick="if(event.target===this)this.classList.remove('kn-open')">
	<div class="kn-modal-box" style="width:420px;max-width:calc(100vw - 40px)">
		<div class="kn-modal-header">
			<h3 class="kn-modal-title"><i class="fas fa-hashtag" style="margin-right:8px;color:#2b6cb0"></i>Markdown Reference</h3>
			<button class="kn-modal-close-btn" onclick="document.getElementById('ev-md-help-overlay').classList.remove('kn-open')">&times;</button>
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

<?php if ($canManageAttendance): ?>
<!-- ── Edit Attendance Modal ──────────────────────────── -->
<div class="att-edit-overlay" id="ev-att-edit-overlay">
	<div class="att-edit-modal">
		<div class="att-edit-modal-header">
			<div class="att-edit-modal-title">
				<i class="fas fa-pencil-alt"></i> Edit Attendance
			</div>
			<button class="att-edit-modal-close" id="ev-att-edit-close" data-tip="Close">&times;</button>
		</div>
		<div class="att-edit-modal-body">
			<div class="att-edit-feedback" id="ev-att-edit-feedback" style="display:none"></div>
			<input type="hidden" id="ev-att-edit-id">
			<input type="hidden" id="ev-att-edit-date">
			<input type="hidden" id="ev-att-edit-mundane">
			<div class="att-edit-row">
				<div class="att-edit-field">
					<label class="att-edit-label">Class</label>
					<select class="att-edit-select" id="ev-att-edit-class">
						<?php foreach ($Classes ?? [] as $class): ?>
						<option value="<?= (int)$class['ClassId'] ?>"><?= htmlspecialchars($class['Name']) ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="att-edit-field att-edit-field-sm">
					<label class="att-edit-label">Credits</label>
					<input class="att-edit-input" type="number" id="ev-att-edit-credits" min="0.5" max="4" step="0.5">
				</div>
			</div>
			<label class="orn-online-check" for="ev-att-edit-online">
				<input type="checkbox" id="ev-att-edit-online" value="1"> Online?
			</label>
		</div>
		<div class="att-edit-modal-footer">
			<button class="att-edit-btn-cancel" id="ev-att-edit-cancel">Cancel</button>
			<button class="att-edit-btn-save" id="ev-att-edit-save">Save</button>
		</div>
	</div>
</div>
<?php endif; ?>

<script>
function evShareUrl(btn) {
	var url = window.location.href;
	function flash(label) {
		var orig = btn.innerHTML;
		btn.innerHTML = '<i class="fas fa-check"></i> ' + label;
		btn.disabled = true;
		setTimeout(function() { btn.innerHTML = orig; btn.disabled = false; }, 1400);
	}
	if (navigator.clipboard && navigator.clipboard.writeText) {
		navigator.clipboard.writeText(url).then(function() { flash('Copied!'); }, function() { evShareFallback(url, btn); });
	} else {
		evShareFallback(url, btn);
	}
}
function evShareFallback(url, btn) {
	// http (non-https) origins and older browsers — use a temporary textarea + execCommand.
	var ta = document.createElement('textarea');
	ta.value = url;
	ta.style.position = 'fixed';
	ta.style.opacity = '0';
	document.body.appendChild(ta);
	ta.select();
	var ok = false;
	try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
	document.body.removeChild(ta);
	var orig = btn.innerHTML;
	btn.innerHTML = ok
		? '<i class="fas fa-check"></i> Copied!'
		: '<i class="fas fa-exclamation-circle"></i> Copy failed';
	btn.disabled = true;
	setTimeout(function() { btn.innerHTML = orig; btn.disabled = false; }, 1400);
}

// Copy a link that reopens the schedule in its current view/day. We stamp the hash first
// (in case the user hasn't toggled anything yet) so the copied URL is always accurate.
function evCopyScheduleLink(btn) {
	if (typeof window.evWriteHash === 'function') window.evWriteHash('ev-tab-schedule');
	evShareUrl(btn);
}

function evToggleShareMenu(btn) {
	var menu = document.getElementById('ev-share-menu');
	if (menu) menu.hidden = !menu.hidden;
}
document.addEventListener('click', function(e) {
	var menu = document.getElementById('ev-share-menu');
	if (menu && !menu.hidden && !e.target.closest('.ev-share-wrap')) menu.hidden = true;
});
function evToggleShare(el) {
	var eventId = el.dataset.event;
	var kingdomId = el.dataset.kingdom;
	var isCheckbox = el.tagName === 'INPUT';
	// For checkbox, the desired action is determined by its new checked state:
	var doShare = isCheckbox ? el.checked : (el.dataset.shared !== '1');
	var action = doShare ? 'share' : 'unshare';
	var body = 'KingdomId=' + encodeURIComponent(kingdomId);
	if (isCheckbox) el.disabled = true; else el.style.pointerEvents = 'none';
	fetch('<?= UIR ?>EventAjax/share/' + encodeURIComponent(eventId) + '/' + action, {
		method: 'POST',
		headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
		body: body
	})
	.then(function(r){ return r.json(); })
	.then(function(d){
		if (d.status !== 0) { throw new Error(d.error || 'Share failed'); }
		if (isCheckbox) {
			el.disabled = false;
		} else {
			el.dataset.shared = doShare ? '1' : '0';
			el.classList.toggle('is-shared', doShare);
			el.style.pointerEvents = '';
			var lbl = el.querySelector('.ev-share-label');
			var kname = el.dataset.kingdomName || 'My Kingdom';
			if (lbl) lbl.textContent = doShare ? ('Shared with ' + kname) : 'Share with My Kingdom';
			// Keep the informational tip only while NOT shared; when shared the red
			// hover state ("Stop Sharing?") already explains the click.
			if (doShare) { el.removeAttribute('data-tip'); }
			else if (el.dataset.shareTip) { el.setAttribute('data-tip', el.dataset.shareTip); }
		}
		// Keep the "Shared with:" chip list in step with the hero control.
		if (!doShare) { evDropSharedIntoChip(el.dataset.kingdom); }
	})
	.catch(function(err){
		console.error('[evToggleShare]', err);
		if (isCheckbox) { el.checked = !el.checked; el.disabled = false; }
		else { el.style.pointerEvents = ''; }
	});
}

// --- Keeping the two share surfaces in step -------------------------------
// The hero button/menu and the "Shared with:" chip list can both represent the
// same kingdom. Whichever one performs the change updates the other, so the page
// never shows "Shared with X" next to a list that no longer contains X.

// Reset the hero control for a kingdom to the not-shared state.
function evSyncHeroControl(kingdomId, isShared) {
	var check = document.querySelector('.ev-share-check[data-kingdom="' + kingdomId + '"]');
	if (check) { check.checked = isShared; }
	var single = document.getElementById('ev-share-single');
	if (single && single.dataset.kingdom === String(kingdomId)) {
		single.dataset.shared = isShared ? '1' : '0';
		single.classList.toggle('is-shared', isShared);
		var lbl = single.querySelector('.ev-share-label');
		var kname = single.dataset.kingdomName || 'My Kingdom';
		if (lbl) { lbl.textContent = isShared ? ('Shared with ' + kname) : 'Share with My Kingdom'; }
		if (isShared) { single.removeAttribute('data-tip'); }
		else if (single.dataset.shareTip) { single.setAttribute('data-tip', single.dataset.shareTip); }
	}
}

// Remove a kingdom's chip from the "Shared with:" list, dropping the whole block
// once the last chip is gone.
function evDropSharedIntoChip(kingdomId) {
	var wrap = document.getElementById('ev-sharedinto');
	if (!wrap || !kingdomId) { return; }
	var btn = wrap.querySelector('.ev-sharedinto-revoke[data-kingdom="' + kingdomId + '"]');
	var chip = btn ? btn.closest('.ev-sharedinto-chip') : null;
	if (chip) { chip.parentNode.removeChild(chip); }
	if (!wrap.querySelector('.ev-sharedinto-chip')) { wrap.parentNode.removeChild(wrap); }
}

// Revoke a share another kingdom created on this event. Same endpoint as the share
// control; the domain layer also authorises the event's OWNING kingdom to unshare.
function evRevokeShare(btn) {
	var eventId = btn.dataset.event;
	var kingdomId = btn.dataset.kingdom;
	btn.disabled = true;
	fetch('<?= UIR ?>EventAjax/share/' + encodeURIComponent(eventId) + '/unshare', {
		method: 'POST',
		headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
		body: 'KingdomId=' + encodeURIComponent(kingdomId)
	})
	.then(function(r){ return r.json(); })
	.then(function(d){
		if (d.status !== 0) { throw new Error(d.error || 'Unshare failed'); }
		var chip = btn.closest('.ev-sharedinto-chip');
		if (chip) chip.parentNode.removeChild(chip);
		var wrap = document.getElementById('ev-sharedinto');
		if (wrap && !wrap.querySelector('.ev-sharedinto-chip')) {
			// The activating button is going away with it; move focus somewhere
			// real instead of letting it fall to <body> silently.
			var refocus = document.getElementById('ev-share-single')
				|| document.querySelector('.ev-share-btn');
			wrap.parentNode.removeChild(wrap);
			if (refocus) refocus.focus();
		}
		// The hero share control may show the same kingdom; keep them in step.
		evSyncHeroControl(kingdomId, false);
	})
	.catch(function(err){
		console.error('[evRevokeShare]', err);
		btn.disabled = false;
	});
}

function evPositionDelTooltip(wrap) {
	var btn = wrap.querySelector('button');
	var tip = wrap.querySelector('.ev-del-detail-tooltip');
	if (!btn || !tip) return;
	var r = btn.getBoundingClientRect();
	tip.style.left = r.left + 'px';
	tip.style.top  = (r.top + window.scrollY) + 'px';
}

var _evSavedCredits = parseFloat(localStorage.getItem('ev_credits_default')) || null;
if (_evSavedCredits) { var _evCr = document.getElementById('ev-Credits'); if (_evCr) _evCr.value = _evSavedCredits; }
var _evRsvpCr = document.getElementById('ev-rsvp-credits'); if (_evRsvpCr && _evSavedCredits) _evRsvpCr.value = _evSavedCredits;
</script>
<?php if ($canManageAttendance && $checkinOpen): ?>
<!-- Sign-in Link Modal -->
<div id="ev-signin-link-overlay" onclick="if(event.target===this)evCloseSigninLinkModal()">
	<div class="ev-signin-link-modal">
		<div class="ev-signin-link-modal-header">
			<span><i class="fas fa-qrcode" style="margin-right:8px;color:#2b6cb0"></i>Event Sign-In Link <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Event Sign-In Links &amp; QR Codes in the ORK help library." aria-label="Learn more about Event Sign-In Links &amp; QR Codes in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('event-signin-links')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></span>
			<button type="button" onclick="evCloseSigninLinkModal()" class="ev-signin-link-close">&times;</button>
		</div>
		<div class="ev-signin-link-modal-body">
			<p class="ev-signin-link-blurb">Generate a shareable URL and QR code for players to sign themselves in to this event. The link expires 24 hours after the event ends.</p>
			<div class="ev-signin-link-row">
				<div class="ev-signin-link-field">
					<label>Credits per sign-in <span style="color:#e53e3e">*</span></label>
					<input type="number" id="ev-signin-credits" min="0.5" max="10" step="0.5" placeholder="" required>
				</div>
				<div class="ev-signin-link-field" style="justify-content:flex-end">
					<button type="button" class="ev-submit-btn" id="ev-signin-gen-btn" disabled>
						<i class="fas fa-link"></i> Generate
					</button>
				</div>
			</div>
			<div class="ev-signin-link-online-row" id="ev-signin-online-switch"></div>
			<div id="ev-signin-feedback" class="ev-signin-feedback" style="display:none"></div>
			<div id="ev-signin-link-result" style="display:none">
				<div class="ev-signin-link-url-row">
					<input type="text" id="ev-signin-link-url" readonly>
					<button type="button" class="ev-icon-btn" id="ev-signin-copy-btn" data-tip="Copy">
						<i class="fas fa-copy"></i> Copy
					</button>
					<button type="button" class="ev-icon-btn" id="ev-signin-qr-btn" data-tip="QR Code">
						<i class="fas fa-qrcode"></i> QR
					</button>
				</div>
				<div id="ev-signin-link-expires"></div>
			</div>
			<div id="ev-signin-links-wrap">
				<div style="font-size:12px;color:#4a5568;font-weight:600">
					Active Links <span id="ev-signin-links-count" style="color:#a0aec0;font-weight:400"></span>
				</div>
				<div id="ev-signin-links-body" style="margin-top:8px">
					<div id="ev-signin-links-loading">Loading&hellip;</div>
					<div id="ev-signin-links-empty" style="display:none">No active links.</div>
					<table id="ev-signin-links-table" style="display:none">
						<thead><tr><th>Expires</th><th>Cr.</th><th></th></tr></thead>
						<tbody id="ev-signin-links-tbody"></tbody>
					</table>
				</div>
			</div>
		</div>
	</div>
</div>
<!-- Sign-in QR Code Modal -->
<div id="ev-qr-overlay" onclick="if(event.target===this)evCloseQrModal()">
	<div class="ev-qr-box">
		<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px">
			<span style="font-weight:700;font-size:15px;color:var(--ork-text,#2d3748)"><i class="fas fa-qrcode" style="margin-right:8px;color:var(--ork-link,#2b6cb0)"></i>Scan to Sign In</span>
			<button type="button" onclick="evCloseQrModal()" style="background:none;border:none;font-size:20px;cursor:pointer;color:#a0aec0;line-height:1">&times;</button>
		</div>
		<img id="ev-qr-img" src="" alt="QR Code">
		<div id="ev-qr-expires" style="font-size:11px;color:#718096;margin-bottom:14px"></div>
		<a id="ev-qr-download" href="" download="signin-qr.png" class="ev-icon-btn" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none;font-size:13px">
			<i class="fas fa-download"></i> Download PNG
		</a>
	</div>
</div>
<?php endif; ?>
<script>
function evCloseQrModal() { if (typeof orkCloseQrModal === 'function') orkCloseQrModal('ev-qr-overlay'); }
</script>
<?php
// The schedule for the board, in its own JSON script so evRefreshScheduleGrid can
// read a re-fetched copy without evaluating script.
$evbSchedule = array_map(function ($it) {
	return [
		'EventScheduleId'   => (int)$it['EventScheduleId'],
		'Title'             => (string)($it['Title'] ?? ''),
		'StartTime'         => (string)($it['StartTime'] ?? ''),
		'EndTime'           => (string)($it['EndTime'] ?? ''),
		'Location'          => (string)($it['Location'] ?? ''),
		'Description'       => (string)($it['Description'] ?? ''),
		'Category'          => (string)($it['Category'] ?? ''),
		'SecondaryCategory' => (string)($it['SecondaryCategory'] ?? ''),
		'Leads'             => array_map(function ($l) { return ['MundaneId' => (int)$l['MundaneId'], 'Persona' => (string)$l['Persona'], 'Auto' => !empty($l['Auto'])]; }, $it['Leads'] ?? []),
		'Menu'              => (string)($it['Menu'] ?? ''),
		'Cost'              => $it['Cost'] ?? null,
		'Dietary'           => (string)($it['Dietary'] ?? ''),
		'Allergens'         => (string)($it['Allergens'] ?? ''),
		'Modified'          => (string)($it['Modified'] ?? ''),
	];
}, $scheduleList);
?>
<script type="application/json" id="evb-schedule-data"><?= json_encode($evbSchedule, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script>
var EvConfig = {
	uir:        '<?= UIR ?>',
	httpService:'<?= HTTP_SERVICE ?>',
	canManage:         <?= !empty($canManage) ? 'true' : 'false' ?>,
	canManageSchedule: <?= !empty($canManageSchedule) ? 'true' : 'false' ?>,
	// Ordered [{name, key, icon, color, bg, colorDark, bgDark, bold, tag, aliases, keywords, keywordRank}]
	// from EventPlanning::ScheduleCategories (every key passes through).
	scheduleCategories: <?= json_encode(array_map(
		function ($name, $def) { return ['name' => $name] + $def; },
		array_keys($evSchedCategories),
		array_values($evSchedCategories)
	), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
	canManageFeast:    <?= !empty($canManageFeast) ? 'true' : 'false' ?>,
	canManageStaff:    <?= !empty($canManageStaff) ? 'true' : 'false' ?>,
	canManageAttendance: <?= !empty($canManageAttendance) ? 'true' : 'false' ?>,
	checkinOpen:       <?= !empty($checkinOpen) ? 'true' : 'false' ?>,
	attendanceDate:    '<?= htmlspecialchars($evAttendanceDate) ?>',
	isPastEvent:       <?= !empty($isPastEvent) ? 'true' : 'false' ?>,
	eventId:    <?= $eventId ?>,
	detailId:   <?= $detailId ?>,
	eventName:  <?= json_encode($info['Name'] ?? 'Event', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>,
	eventDate:  <?= json_encode($eventStart ? date('Y-m-d', strtotime($eventStart)) : '') ?>,
	// For the board image's subtitle: the hero's date range, and the host park or else "City, Province".
	eventDateLabel: <?= json_encode($dateBadgeText, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>,
	eventPlace: <?= json_encode(trim((string)($AtParkName ?? '')) !== '' ? trim((string)$AtParkName) : implode(', ', array_filter([trim($city), trim($province)])), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>,
	parkId:     <?= (int)($atParkId ?: $parkId) ?>,
	kingdomId:  <?= (int)$kingdomId ?>,
	eventStart: '<?= $eventStart ? date('Y-m-d\TH:i', strtotime($eventStart)) : '' ?>',
	eventEnd:   '<?= $eventEnd   ? date('Y-m-d\TH:i', strtotime($eventEnd))   : '' ?>',
	// The schedule as emitted in #evb-schedule-data (naive local datetimes). The board's
	// now line reads the device's wall clock (evb-view.js), not the server's.
	schedule:   (function() { try { return JSON.parse(document.getElementById('evb-schedule-data').textContent); } catch (e) { return []; } })(),
	// Most operations one schedule batch may carry.
	scheduleBatchMax: <?= (int)($ScheduleBatchMax ?? 200) ?>,
	staffList:  <?= json_encode(array_map(function($s) { return ['MundaneId' => (int)$s['MundaneId'], 'Persona' => $s['Persona'], 'RoleName' => $s['RoleName'] ?? '', 'LeadCategories' => array_values($s['LeadCategories'] ?? [])]; }, $StaffList ?? []), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>,
	hasFees:    true,
	fees:       <?= json_encode(array_map(function($f) { return ['AdmissionType' => $f['AdmissionType'], 'Cost' => (float)$f['Cost']]; }, $eventFees), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>,
	hasLinks:   true,
	links:      <?= json_encode(array_map(function($l) { return ['Title' => $l['Title'], 'Url' => $l['Url'], 'Icon' => $l['Icon']]; }, $ExternalLinks ?? []), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>,
	linksListId:'ev-links-list',
	hasBanner:       <?= $hasBanner ? 'true' : 'false' ?>,
	bannerShowLogo:  <?= $bannerShowLogo ? 'true' : 'false' ?>,
	bannerVignette:  <?= $bannerVignette ? 'true' : 'false' ?>,
	bannerOffsetX:   <?= (int)$bannerOffsetX ?>,
	bannerOffsetY:   <?= (int)$bannerOffsetY ?>,
	bannerUrl:       <?= json_encode($bannerUrl) ?>,
};
</script>
<?php if ($canManageStaff): ?>
<!-- Staff Modal -->
<div class="ev-modal-overlay" id="ev-staff-modal">
	<div class="ev-modal">
		<div class="ev-modal-header">
			<h3><i class="fas fa-id-badge" style="margin-right:8px"></i>Add Staff Member <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Event Planning: Schedule Staff &amp; Feast in the ORK help library." aria-label="Learn more about Event Planning: Schedule Staff &amp; Feast in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('event-planning')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h3>
			<button class="ev-modal-close" type="button" onclick="evCloseStaffModal()">&times;</button>
		</div>
		<div class="ev-modal-body">
			<div class="ev-modal-row">
				<div class="ev-modal-field ev-field-full">
					<label>Role</label>
					<input type="text" id="ev-staff-role" placeholder="Autocrat, Gate Staff, etc..." autocomplete="off" style="width:100%">
				</div>
			</div>
			<div class="ev-modal-row">
				<div class="ev-modal-field ev-field-full" style="position:relative">
					<label>Player</label>
					<input type="text" id="ev-staff-player-name" placeholder="Search players..." autocomplete="off" style="width:100%">
					<input type="hidden" id="ev-staff-player-id">
					<div id="ev-staff-ac" class="kn-ac-results" style="display:none"></div>
				</div>
			</div>
			<div class="ev-modal-row" style="margin-top:12px">
				<div class="ev-modal-field">
					<label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:normal">
						<input type="checkbox" id="ev-staff-can-manage" style="width:auto;margin:0">
						Can manage event details
					</label>
				</div>
			</div>
			<div class="ev-modal-row">
				<div class="ev-modal-field">
					<label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:normal">
						<input type="checkbox" id="ev-staff-can-attendance" style="width:auto;margin:0">
						Can manage attendance
					</label>
				</div>
			</div>
			<div class="ev-modal-row">
				<div class="ev-modal-field">
					<label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:normal">
						<input type="checkbox" id="ev-staff-can-schedule" style="width:auto;margin:0">
						Can manage schedule
					</label>
				</div>
			</div>
			<div class="ev-modal-row">
				<div class="ev-modal-field">
					<label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:normal">
						<input type="checkbox" id="ev-staff-can-feast" style="width:auto;margin:0">
						Can manage feast
					</label>
				</div>
			</div>
			<div class="ev-modal-row" style="margin-top:12px">
				<div class="ev-modal-field ev-field-full">
					<label id="ev-staff-lead-label">Category lead for</label>
					<div id="ev-staff-lead-hint" class="evb-cat-hint">New schedule items in these categories will list this person as lead.</div>
					<div id="ev-staff-lead-cats" class="evb-cat-toggles" role="group" aria-labelledby="ev-staff-lead-label" aria-describedby="ev-staff-lead-hint">
						<?php foreach (($ScheduleCategories ?? []) as $leadCatName => $leadCatDef): ?>
						<button type="button" class="evb-cat-toggle" data-category="<?= htmlspecialchars($leadCatName) ?>" aria-pressed="false" style="--evb-cat:<?= htmlspecialchars($leadCatDef['bold'] ?? '#616161') ?>"><span class="evb-cat-swatch" aria-hidden="true"></span><?= htmlspecialchars($leadCatName) ?></button>
						<?php endforeach; ?>
					</div>
				</div>
			</div>
			<div id="ev-staff-error" class="ev-img-form-error" style="display:none;margin-top:10px"></div>
		</div><!-- /.ev-modal-body -->
		<div class="ev-modal-footer">
			<button type="button" class="ev-modal-btn-cancel" onclick="evCloseStaffModal()">Cancel</button>
			<button type="button" class="ev-modal-btn-save" id="ev-staff-save-btn" onclick="evSubmitStaff()">
				<i class="fas fa-plus" style="margin-right:5px"></i>Add Staff
			</button>
		</div>
	</div>
</div><!-- /.ev-staff-modal -->
<?php endif; ?>

<?php if ($canManage): ?>
<!-- Event Heraldry Upload Modal -->
<div class="ev-img-overlay" id="ev-img-overlay">
	<div class="ev-img-modal">
		<div class="ev-img-modal-header">
			<span class="ev-img-modal-title"><i class="fas fa-image" style="margin-right:8px;color:#2c5282"></i>Update Event Logo</span>
			<button class="ev-img-close-btn" id="ev-img-close-btn" aria-label="Close">&times;</button>
		</div>
		<div class="ev-img-modal-body" id="ev-img-step-select">
			<label class="ev-upload-area" for="ev-img-file-input">
				<i class="fas fa-cloud-upload-alt ev-upload-icon"></i>
				Click to choose an image
				<small>JPG, PNG &middot; Max 340&nbsp;KB (larger images auto-resized)</small>
			</label>
			<input type="file" id="ev-img-file-input" accept=".jpg,.jpeg,.png,image/jpeg,image/png" style="display:none;" />
			<div id="ev-img-resize-notice" style="font-size:12px;min-height:16px;margin-top:6px;"></div>
			<div class="ev-img-form-error" id="ev-img-error" style="display:none;"></div>
			<div style="text-align:center;margin-top:10px">
				<button class="ev-btn ev-btn-outline" id="ev-img-remove-btn" type="button" style="font-size:12px;padding:4px 14px;border-color:#feb2b2;color:#e53e3e;"><i class="fas fa-trash"></i> Remove Logo</button>
			</div>
		</div>
		<div class="ev-img-modal-body" id="ev-img-step-crop" style="display:none;">
			<p style="margin:0 0 10px;font-size:13px;">Drag inside the crop box to reposition it, or drag the corner handles to resize.</p>
			<div class="ev-crop-wrap"><canvas id="ev-img-canvas"></canvas></div>
			<div class="ev-img-step-actions">
				<button class="ev-btn ev-btn-outline" id="ev-img-back-btn"><i class="fas fa-arrow-left"></i> Choose Different</button>
				<button class="ev-btn ev-btn-white" id="ev-img-upload-btn"><i class="fas fa-upload"></i> Upload</button>
			</div>
		</div>
		<div class="ev-img-modal-body" id="ev-img-step-uploading" style="display:none;text-align:center;padding:40px 20px;">
			<i class="fas fa-spinner fa-spin" style="font-size:32px;color:#4299e1;"></i>
			<p style="margin-top:12px;">Uploading&hellip;</p>
		</div>
		<div class="ev-img-modal-body" id="ev-img-step-success" style="display:none;text-align:center;padding:40px 20px;">
			<i class="fas fa-check-circle" style="font-size:32px;color:#48bb78;"></i>
			<p style="margin-top:12px;color:#48bb78;font-weight:600;">Updated! Refreshing&hellip;</p>
		</div>
	</div>
</div>

<!-- Event Banner Upload Modal -->
<div class="ev-img-overlay ev-banner-modal" id="ev-banner-overlay">
	<div class="ev-img-modal" style="width:min(680px, 96vw)">
		<div class="ev-img-modal-header">
			<span class="ev-img-modal-title"><i class="fas fa-image" style="margin-right:8px;color:#2c5282"></i>Update Banner Image</span>
			<button class="ev-img-close-btn" id="ev-banner-close-btn" aria-label="Close">&times;</button>
		</div>

		<div class="ev-img-modal-body" id="ev-banner-step-select">
			<p style="margin:0 0 12px;font-size:13px;line-height:1.5">
				Banners are full-bleed across the event header. Recommended size <strong>1800 &times; 240&nbsp;px</strong> (7.5:1). The shaded zones below are reserved for the logo, title, badges, and crumb — keep important art on the right side so it isn't covered by overlays.
			</p>
			<p style="margin:0 0 12px">
				<a href="/assets/images/banner-template.png" download="ork-banner-template.png" style="font-size:13px;color:#4299e1;text-decoration:none;display:inline-flex;align-items:center;gap:5px">
					<i class="fas fa-download"></i> Download blank template (1800 &times; 240 px PNG)
				</a>
			</p>

			<div class="ev-banner-wireframes">
				<figure class="ev-banner-wireframe ev-banner-wf-desktop">
					<figcaption><i class="fas fa-desktop"></i> Desktop &middot; 1800 &times; 240 px</figcaption>
					<svg viewBox="0 0 600 80" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="none" aria-hidden="true" focusable="false">
						<rect x="0" y="0" width="600" height="80" fill="#cbd5e0"/>
						<rect x="0" y="0" width="360" height="80" fill="url(#wfLeftFade)" opacity="0.55"/>
						<rect x="0" y="58" width="600" height="22" fill="url(#wfBottomFade)" opacity="0.55"/>
						<rect x="20" y="14" width="52" height="52" rx="3" fill="#a0aec0" stroke="#fff" stroke-width="1.2"/>
						<rect x="84" y="22" width="170" height="10" rx="1.5" fill="#fff"/>
						<rect x="84" y="38" width="52" height="7" rx="1.5" fill="#fff" opacity="0.85"/>
						<rect x="142" y="38" width="46" height="7" rx="1.5" fill="#fff" opacity="0.85"/>
						<rect x="84" y="62" width="120" height="5" rx="1" fill="#fff" opacity="0.7"/>
						<text x="470" y="44" text-anchor="middle" font-size="10" fill="#2d3748" font-weight="700">Safe zone for art</text>
						<text x="596" y="11" text-anchor="end" font-size="7" fill="#2d3748" opacity="0.55">1800px wide</text>
						<text x="4"   y="78" text-anchor="start" font-size="7" fill="#2d3748" opacity="0.55">240px tall</text>
						<defs>
							<linearGradient id="wfLeftFade" x1="0" y1="0" x2="1" y2="0">
								<stop offset="0" stop-color="#000"/><stop offset="1" stop-color="#000" stop-opacity="0"/>
							</linearGradient>
							<linearGradient id="wfBottomFade" x1="0" y1="1" x2="0" y2="0">
								<stop offset="0" stop-color="#000"/><stop offset="1" stop-color="#000" stop-opacity="0"/>
							</linearGradient>
						</defs>
					</svg>
				</figure>

				<figure class="ev-banner-wireframe ev-banner-wf-mobile">
					<figcaption><i class="fas fa-mobile-alt"></i> Mobile &middot; middle ~32%</figcaption>
					<svg viewBox="0 0 600 80" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="none" aria-hidden="true" focusable="false">
						<!-- Saved banner (1800 × 240) drawn at 7.5:1 to match the desktop wireframe -->
						<rect x="0"   y="0" width="204" height="80" fill="#e2e8f0"/>
						<rect x="396" y="0" width="204" height="80" fill="#e2e8f0"/>
						<rect x="204" y="0" width="192" height="80" fill="#cbd5e0"/>
						<rect x="204" y="0" width="192" height="80" fill="url(#wfMobileFade)" opacity="0.40"/>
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
							<linearGradient id="wfMobileFade" x1="0" y1="0" x2="0" y2="1">
								<stop offset="0" stop-color="#000" stop-opacity="0"/>
								<stop offset="1" stop-color="#000" stop-opacity="0.5"/>
							</linearGradient>
						</defs>
					</svg>
				</figure>
			</div>
			<p class="ev-banner-wf-hint">
				<i class="fas fa-info-circle"></i> On phones, the banner is cropped to the middle third — keep your subject centred so it survives.
			</p>

			<div class="ev-banner-config">
				<label class="ev-banner-toggle">
					<input type="checkbox" id="ev-banner-show-logo" checked>
					<span>Show Event Logo on Left</span>
					<small>When off, the logo is hidden and the title/crumb shifts left.</small>
				</label>
				<label class="ev-banner-toggle">
					<input type="checkbox" id="ev-banner-vignette" checked>
					<span>Apply Vignette Effect</span>
					<small>Adds a soft radial blur and darkening only over the safe zones, so overlay text and pills stay legible.</small>
				</label>
			</div>

			<label class="ev-upload-area" for="ev-banner-file-input" style="margin-top:14px">
				<i class="fas fa-cloud-upload-alt ev-upload-icon"></i>
				Click to choose a banner image
				<small>JPG, PNG &middot; Max 1&nbsp;MB (larger images auto-resized)</small>
			</label>
			<input type="file" id="ev-banner-file-input" accept=".jpg,.jpeg,.png,image/jpeg,image/png" style="display:none;" />
			<div id="ev-banner-resize-notice" style="font-size:12px;min-height:16px;margin-top:6px;"></div>
			<div class="ev-img-form-error" id="ev-banner-error" style="display:none;"></div>

			<div style="display:flex;justify-content:space-between;align-items:center;margin-top:14px;gap:12px;flex-wrap:wrap">
				<?php if ($hasBanner): ?>
				<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
					<button class="ev-btn ev-btn-outline" id="ev-banner-adjust-btn" type="button" style="font-size:12px;padding:5px 14px"><i class="fas fa-arrows-alt"></i> Adjust Image Framing</button>
					<button class="ev-btn ev-btn-outline" id="ev-banner-save-config-btn" type="button" style="font-size:12px;padding:5px 14px"><i class="fas fa-save"></i> Save settings only</button>
				</div>
				<button class="ev-btn ev-btn-outline" id="ev-banner-remove-btn" type="button" style="font-size:12px;padding:5px 14px;border-color:#feb2b2;color:#e53e3e;"><i class="fas fa-trash"></i> Remove Banner</button>
				<?php else: ?>
				<span class="ec-field-hint">Upload a banner first to unlock the display toggles.</span>
				<?php endif; ?>
			</div>
		</div>

		<div class="ev-img-modal-body" id="ev-banner-step-position" style="display:none;">
			<p style="margin:0 0 10px;font-size:13px;line-height:1.5">
				Drag your image to set what shows through. The translucent shapes on top are where the logo, title, badges, and crumb will land — anything behind them will be partly covered.
			</p>
			<div class="ev-banner-position-wrap">
				<canvas id="ev-banner-position-canvas" class="ev-banner-position-canvas" width="1800" height="240"></canvas>
				<svg class="ev-banner-position-overlay" viewBox="0 0 1800 240" preserveAspectRatio="none" aria-hidden="true" focusable="false">
					<!-- Faint vignette tint for safe zones (matches the real .ev-hero-vignette) -->
					<rect x="0" y="0" width="900" height="240" fill="url(#posLeftFade)" opacity="0.40"/>
					<rect x="0" y="150" width="1800" height="90" fill="url(#posBottomFade)" opacity="0.35"/>
					<!-- Logo placeholder (~110px tall in real layout, vertically centered) -->
					<rect x="45" y="65" width="110" height="110" rx="8" fill="rgba(255,255,255,0.35)" stroke="#fff" stroke-width="2.5"/>
					<text x="100" y="128" text-anchor="middle" font-size="16" fill="#fff" font-weight="700" opacity="0.85">LOGO</text>
					<!-- Title bar -->
					<rect x="180" y="78" width="520" height="28" rx="3" fill="rgba(255,255,255,0.45)"/>
					<text x="190" y="99" font-size="20" font-weight="700" fill="#1a202c" opacity="0.78">Event Title goes here</text>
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
						<linearGradient id="posLeftFade" x1="0" y1="0" x2="1" y2="0">
							<stop offset="0" stop-color="#000"/><stop offset="1" stop-color="#000" stop-opacity="0"/>
						</linearGradient>
						<linearGradient id="posBottomFade" x1="0" y1="1" x2="0" y2="0">
							<stop offset="0" stop-color="#000"/><stop offset="1" stop-color="#000" stop-opacity="0"/>
						</linearGradient>
					</defs>
				</svg>
			</div>
			<p class="ev-banner-position-hint">
				<i class="fas fa-arrows-alt"></i>
				<span id="ev-banner-position-hint-text">Click and drag to position the image.</span>
			</p>
			<div class="ev-img-form-error" id="ev-banner-position-error" style="display:none;"></div>
			<div style="display:flex;justify-content:space-between;align-items:center;margin-top:14px;gap:12px">
				<button class="ev-btn ev-btn-outline" id="ev-banner-position-back-btn" type="button" style="font-size:12px;padding:5px 14px"><i class="fas fa-arrow-left"></i> Back</button>
				<button class="ev-btn ev-btn-white" id="ev-banner-position-confirm-btn" type="button" style="font-size:13px;padding:7px 18px">Use This View <i class="fas fa-check"></i></button>
			</div>
		</div>

		<div class="ev-img-modal-body" id="ev-banner-step-uploading" style="display:none;text-align:center;padding:40px 20px;">
			<i class="fas fa-spinner fa-spin" style="font-size:32px;color:#4299e1;"></i>
			<p style="margin-top:12px;">Uploading…</p>
		</div>
		<div class="ev-img-modal-body" id="ev-banner-step-success" style="display:none;text-align:center;padding:40px 20px;">
			<i class="fas fa-check-circle" style="font-size:32px;color:#48bb78;"></i>
			<p style="margin-top:12px;color:#48bb78;font-weight:600;">Updated! Refreshing&hellip;</p>
		</div>
	</div>
</div>
<?php endif; ?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<style>
html[data-theme="dark"] #ev-attendance-table_wrapper .dataTables_paginate .paginate_button,
html[data-theme="dark"] #ev-attendance-table_wrapper .dataTables_paginate .paginate_button:hover {
  background-color: #2d3748 !important; background-image: none !important;
  color: #cbd5e0 !important; border-color: #4a5568 !important;
}
html[data-theme="dark"] #ev-attendance-table_wrapper .dataTables_paginate .paginate_button.current,
html[data-theme="dark"] #ev-attendance-table_wrapper .dataTables_paginate .paginate_button.current:hover {
  background-color: #2b6cb0 !important; background-image: none !important;
  color: #fff !important; border-color: #2b6cb0 !important;
}
</style>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<?php if ($canManageSchedule || $canManageFeast): ?>
<!-- Schedule Modal (a feast editor's too: feast items only, categories locked) -->
<div class="ev-modal-overlay" id="ev-schedule-modal">
	<div class="ev-modal">
		<div class="ev-modal-header">
			<h3><i class="fas fa-clock" style="margin-right:8px"></i><span id="ev-sched-modal-title">Add Schedule Item</span> <button type="button" class="orkdoc-help-btn" data-tip="Learn more about Event Planning: Schedule Staff &amp; Feast in the ORK help library." aria-label="Learn more about Event Planning: Schedule Staff &amp; Feast in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('event-planning')"><i class="fa-brands fa-readme" aria-hidden="true"></i></button></h3>
			<button class="ev-modal-close" type="button" onclick="evCloseScheduleModal()">&times;</button>
		</div>
		<div class="ev-modal-body">
			<div class="ev-modal-row">
				<div class="ev-modal-field">
					<label>Primary Category <span style="cursor:help;color:#a0aec0;font-size:11px;border-bottom:1px dotted #a0aec0" data-tip="The primary category will determine schedule color coding.">(?)</span></label>
					<select id="ev-sched-category" style="width:100%"<?= $evFeastOnly ? ' disabled aria-describedby="ev-sched-cat-locked"' : '' ?>>
						<?php foreach ($evSchedCategories as $evCatName => $evCatDef): ?>
						<option value="<?= htmlspecialchars($evCatName, ENT_QUOTES) ?>"><?= htmlspecialchars($evCatName) ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="ev-modal-field">
					<label>Secondary Category <span style="font-size:11px;font-weight:400;color:#a0aec0">(optional)</span></label>
					<select id="ev-sched-secondary-category" style="width:100%"<?= $evFeastOnly ? ' disabled aria-describedby="ev-sched-cat-locked"' : '' ?>>
						<option value="">— None —</option>
						<?php foreach ($evSchedCategories as $evCatName => $evCatDef): ?>
						<option value="<?= htmlspecialchars($evCatName, ENT_QUOTES) ?>"><?= htmlspecialchars($evCatName) ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			</div>
			<?php if ($evFeastOnly): ?>
			<div id="ev-sched-cat-locked" class="evb-cat-hint">You can edit feast items only, so the categories are locked.</div>
			<?php endif; ?>
			<div class="ev-modal-row">
				<div class="ev-modal-field ev-field-full">
					<label>Title <span style="color:#e53e3e">*</span></label>
					<input type="text" id="ev-sched-title" maxlength="255" placeholder="Evening Feast, Battlegame, etc." autocomplete="off" style="width:100%">
				</div>
			</div>
			<div class="ev-modal-row">
				<div class="ev-modal-field">
					<label>Start Time <span style="color:#e53e3e">*</span></label>
					<input type="text" id="ev-sched-start" autocomplete="off" style="width:100%">
				</div>
				<div class="ev-modal-field">
					<label>End Time <span style="color:#e53e3e">*</span></label>
					<input type="text" id="ev-sched-end" autocomplete="off" style="width:100%">
				</div>
			</div>
			<div class="ev-modal-row">
				<div class="ev-modal-field ev-field-full">
					<label>Location</label>
					<input type="text" id="ev-sched-location" maxlength="255" placeholder="Main field, Feast hall, etc." autocomplete="off" style="width:100%">
				</div>
			</div>
			<div class="ev-modal-row">
				<div class="ev-modal-field ev-field-full">
					<label>Item Lead(s)</label>
					<div id="ev-sched-leads-list" style="display:flex;flex-wrap:wrap;gap:6px;min-height:26px;margin-bottom:8px;align-items:center"></div>
					<div style="position:relative">
						<input type="text" id="ev-sched-lead-input" placeholder="Search players to add as lead..." autocomplete="off" style="width:100%">
						<div id="ev-sched-lead-ac" class="kn-ac-results" style="display:none"></div>
					</div>
				</div>
			</div>
			<div class="ev-modal-row" id="ev-sched-staff-quickadd-row" style="display:none">
				<div class="ev-modal-field ev-field-full">
					<button type="button" onclick="evToggleStaffQuickAdd()" style="background:none;border:none;cursor:pointer;color:var(--ork-text-secondary);font-size:12px;padding:0;display:flex;align-items:center;gap:5px;margin-bottom:6px">
						<i id="ev-sched-staff-qa-chevron" class="fas fa-chevron-right" style="font-size:10px;transition:transform .15s"></i>
						<span>Add from Event Staff</span>
					</button>
					<div id="ev-sched-staff-qa-list" style="display:none;border:1px solid var(--ork-border);border-radius:6px;overflow:hidden;max-height:160px;overflow-y:auto"></div>
				</div>
			</div>
			<div class="ev-modal-row">
				<div class="ev-modal-field ev-field-full">
					<label>Description <span style="font-size:11px;color:#718096;font-weight:400">(shown on the Schedule tab)</span></label>
					<textarea id="ev-sched-description" rows="3" maxlength="4000" placeholder="Optional details..." style="width:100%;resize:vertical"></textarea>
				</div>
			</div>
			<!-- Meal details panel (shown when category or secondary category is Feast and Food) -->
			<div id="ev-sched-meal-panel" style="display:none;border-top:1px solid #f7d9c4;margin-top:8px;padding-top:10px">
				<div style="font-size:12px;font-weight:700;color:#e65100;text-transform:uppercase;letter-spacing:.05em;margin-bottom:8px"><i class="fas fa-utensils" style="margin-right:5px"></i>Meal Details</div>
				<div class="ev-modal-row">
					<div class="ev-modal-field" style="max-width:160px">
						<label>Cost <span style="font-size:11px;color:#718096;font-weight:400">(optional)</span></label>
						<input type="number" id="ev-sched-meal-cost" min="0" step="0.01" placeholder="0.00" style="width:100%">
					</div>
				</div>
				<div class="ev-modal-row">
					<div class="ev-modal-field ev-field-full">
						<label>Menu <span style="font-size:11px;color:#718096;font-weight:400">(optional &mdash; shown on the Feast tab)</span></label>
						<textarea id="ev-sched-meal-menu" rows="3" maxlength="4000" placeholder="List dishes, courses, dietary notes..." style="width:100%;resize:vertical"></textarea>
					</div>
				</div>
				<div class="ev-modal-row">
					<div class="ev-modal-field ev-field-full">
						<label style="margin-bottom:6px;display:block">Dietary <span style="font-size:11px;color:#718096;font-weight:400">(optional)</span></label>
						<div class="ev-meal-cb-group">
							<label><input type="checkbox" class="ev-sched-dietary-cb" value="Vegetarian Option"> Vegetarian Option</label>
							<label><input type="checkbox" class="ev-sched-dietary-cb" value="Vegan Option"> Vegan Option</label>
							<label><input type="checkbox" class="ev-sched-dietary-cb" value="Gluten-Free Option"> Gluten-Free Option</label>
							<label><input type="checkbox" class="ev-sched-dietary-cb" value="Kosher"> Kosher</label>
							<label><input type="checkbox" class="ev-sched-dietary-cb" value="Halal"> Halal</label>
							<label><input type="checkbox" class="ev-sched-dietary-cb" value="Keto"> Keto</label>
							<label><input type="checkbox" class="ev-sched-dietary-cb" value="Paleo"> Paleo</label>
						</div>
					</div>
				</div>
				<div class="ev-modal-row">
					<div class="ev-modal-field ev-field-full">
						<label style="margin-bottom:6px;display:block">Contains Allergens <span style="font-size:11px;color:#718096;font-weight:400">(optional)</span></label>
						<div class="ev-meal-cb-group">
							<label><input type="checkbox" class="ev-sched-allergen-cb" value="Dairy"> Dairy</label>
							<label><input type="checkbox" class="ev-sched-allergen-cb" value="Eggs"> Eggs</label>
							<label><input type="checkbox" class="ev-sched-allergen-cb" value="Fish"> Fish</label>
							<label><input type="checkbox" class="ev-sched-allergen-cb" value="Shellfish"> Shellfish</label>
							<label><input type="checkbox" class="ev-sched-allergen-cb" value="Tree Nuts"> Tree Nuts</label>
							<label><input type="checkbox" class="ev-sched-allergen-cb" value="Peanuts"> Peanuts</label>
							<label><input type="checkbox" class="ev-sched-allergen-cb" value="Wheat"> Wheat</label>
							<label><input type="checkbox" class="ev-sched-allergen-cb" value="Gluten"> Gluten</label>
							<label><input type="checkbox" class="ev-sched-allergen-cb" value="Soy"> Soy</label>
							<label><input type="checkbox" class="ev-sched-allergen-cb" value="Sesame"> Sesame</label>
						</div>
					</div>
				</div>
			</div><!-- /#ev-sched-meal-panel -->
			<div class="ev-modal-error" id="ev-sched-error" style="display:none"></div>
		</div>
		<div class="ev-modal-footer">
			<!-- Shown in edit mode only (evShowScheduleSaveButtons): the same remove as the
			     List view's trash icon, so the board's popover → Edit path has a way out too. -->
			<button class="ev-btn ev-btn-outline ev-sched-delete-btn" type="button" id="ev-sched-delete-btn" onclick="evDeleteScheduleFromModal()" style="display:none"><i class="fas fa-trash-alt"></i> Delete</button>
			<button class="ev-btn ev-btn-outline" type="button" onclick="evCloseScheduleModal()" style="margin-right:auto">Close</button>
			<input type="hidden" id="ev-sched-mode" value="add">
			<input type="hidden" id="ev-sched-id" value="">
			<input type="hidden" id="ev-sched-seen" value="">
			<button class="ev-submit-btn ev-sched-save-any ev-sched-save-secondary" type="button" id="ev-sched-save-similar-btn" onclick="evSubmitSchedule('similar')">
				<i class="fas fa-copy"></i> <span>Save and Create Similar</span>
			</button>
			<button class="ev-submit-btn ev-sched-save-any ev-sched-save-secondary" type="button" id="ev-sched-save-new-btn" onclick="evSubmitSchedule('new')">
				<i class="fas fa-plus"></i> <span>Save and Create New</span>
			</button>
			<button class="ev-submit-btn ev-sched-save-any" type="button" id="ev-sched-save-btn" onclick="evSubmitSchedule('close')">
				<i class="fas fa-save"></i> <span id="ev-sched-save-label">Save and Close</span>
			</button>
		</div>
	</div>
</div>
<?php endif; ?>

<!-- Confirmation Modal (shared knConfirm — see revised.js) -->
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

<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/revised.js?v=<?= filemtime(__DIR__ . '/script/revised.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-board/evb-core.js?v=<?= filemtime(__DIR__ . '/script/event-board/evb-core.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-board/evb-view.js?v=<?= filemtime(__DIR__ . '/script/event-board/evb-view.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-board/evb-image.js?v=<?= filemtime(__DIR__ . '/script/event-board/evb-image.js') ?>"></script>
<?php if ($canManageSchedule): ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-board/evb-store.js?v=<?= filemtime(__DIR__ . '/script/event-board/evb-store.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-board/evb-entry.js?v=<?= filemtime(__DIR__ . '/script/event-board/evb-entry.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-board/evb-edit.js?v=<?= filemtime(__DIR__ . '/script/event-board/evb-edit.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-board/evb-type.js?v=<?= filemtime(__DIR__ . '/script/event-board/evb-type.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-board/evb-select.js?v=<?= filemtime(__DIR__ . '/script/event-board/evb-select.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-board/evb-drag.js?v=<?= filemtime(__DIR__ . '/script/event-board/evb-drag.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-board/evb-keys.js?v=<?= filemtime(__DIR__ . '/script/event-board/evb-keys.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-board/evb-bulk.js?v=<?= filemtime(__DIR__ . '/script/event-board/evb-bulk.js') ?>"></script>
<?php endif; ?>
<script>
(function() {
    // Deep-link hash format: #<tabId>[?key=val&key=val]
    //   #ev-tab-schedule                        -> Schedule tab, default (list) view
    //   #ev-tab-schedule?view=board             -> Schedule tab, board view (old view=grid links too)
    //   #ev-tab-schedule?view=board&day=20260718 -> board view, that day pre-selected
    // Only the tab is opened here; EvBoardView.init (further down) reads
    // window.evHashParams to apply view/day once its DOM + helpers exist.
    var raw = location.hash.replace('#', '');
    if (!raw) return;
    var qIdx = raw.indexOf('?');
    var tabId = qIdx === -1 ? raw : raw.slice(0, qIdx);
    window.evHashParams = {};
    if (qIdx !== -1) {
        raw.slice(qIdx + 1).split('&').forEach(function(pair) {
            if (!pair) return;
            var kv = pair.split('=');
            window.evHashParams[decodeURIComponent(kv[0])] = decodeURIComponent(kv[1] || '');
        });
    }
    var li = document.querySelector('[data-tab="' + tabId + '"]');
    if (li && typeof evShowTab === 'function') evShowTab(li, tabId);
})();
(function() {
	var _evAttDt = null;
	function initEvAttDt() {
		if (_evAttDt || !$.fn || !$.fn.DataTable) return;
		if (!document.getElementById('ev-attendance-table')) return;
		_evAttDt = $('#ev-attendance-table').DataTable({
			dom: 'lfrtip',
			order: [[0, 'asc']],
			autoWidth: false,
			columnDefs: [
<?php if ($canManageAttendance): ?>
				{ targets: [-1], orderable: false, searchable: false }
<?php endif; ?>
			],
			pageLength: 25,
			scrollX: true
		});
		window._evAttDt = _evAttDt;
	}
	// Keep the address bar in sync with the visible tab so a copied URL reopens here.
	// The schedule tab contributes its own view/day suffix via evScheduleHashSuffix.
	window.evWriteHash = function(tabId) {
		var suffix = (tabId === 'ev-tab-schedule' && typeof window.evScheduleHashSuffix === 'function')
			? window.evScheduleHashSuffix() : '';
		var h = '#' + tabId + suffix;
		try { history.replaceState(null, '', h); }
		catch (e) { location.hash = h; }
	};
	var _origEvShowTab = window.evShowTab;
	window.evShowTab = function(li, tabId) {
		if (typeof _origEvShowTab === 'function') _origEvShowTab(li, tabId);
		if (tabId === 'ev-tab-attendance') {
			setTimeout(function() { initEvAttDt(); }, 0);
		}
		if (tabId === 'ev-tab-rsvp') {
			evPulseRsvpCredits();
		}
		if (tabId === 'ev-tab-admin' && window.evLoadHistory) {
			evLoadHistory();
		}
		window.evWriteHash(tabId);
	};
	// Init now if the attendance tab is already visible on page load
	$(function() {
		if (document.querySelector('#ev-tab-attendance.ev-tab-visible')) initEvAttDt();
	});
	window.evInitAttDt = initEvAttDt;
})();
(function() {
	window.evPulseRsvpCredits = function() {
		var el = document.getElementById('ev-rsvp-credits');
		if (!el) return;
		var count = 0;
		function pulse() {
			if (count >= 3) return;
			count++;
			el.classList.remove('ev-credits-pulse');
			void el.offsetWidth; // reflow to restart animation
			el.classList.add('ev-credits-pulse');
			el.addEventListener('animationend', function onEnd() {
				el.removeEventListener('animationend', onEnd);
				setTimeout(pulse, 200);
			});
		}
		pulse();
	};
	$(function() {
		if (document.querySelector('#ev-tab-rsvp.ev-tab-visible')) evPulseRsvpCredits();
	});
	// Position the fixed waivered tooltip on mouseenter so it tracks the (?) span
	document.addEventListener('mouseenter', function(e) {
		var wrap = e.target.closest && e.target.closest('.ev-rsvp-th-tooltip');
		if (!wrap) return;
		var tip = wrap.querySelector('.ev-rsvp-th-tip');
		if (!tip) return;
		var r = wrap.getBoundingClientRect();
		tip.style.left = (r.left + r.width / 2) + 'px';
		tip.style.top  = (r.top - 8) + 'px';
	}, true);
})();
<?php if ($canManage && ($CalendarDetailCount ?? 1) > 1): ?>
(function() {
	var form = document.getElementById('ev-edit-form');
	if (!form) return;
	var originalName = <?= json_encode($info['Name'] ?? '') ?>;
	var detailCount  = <?= (int)($CalendarDetailCount ?? 1) ?>;
	form.addEventListener('submit', function(e) {
		var newName = (form.querySelector('[name="EventName"]') || {}).value || '';
		if (newName && newName !== originalName) {
			e.preventDefault();
			pnConfirm({
				title: 'Rename Event?',
				message: 'This event has ' + detailCount + ' scheduled dates. Renaming it will update the name for all ' + detailCount + ' occurrences.',
				confirmText: 'Rename',
				danger: true
			}, function() { form.submit(); });
		}
	});
})();
<?php endif; ?>

function evConfirmAttDelete(e, link) {
	e.preventDefault();
	var url = link.dataset.delUrl;
	if (!url) return;
	pnConfirm({ title: 'Remove Attendance?', message: 'Remove this attendance record? This cannot be undone.', confirmText: 'Remove', danger: true }, function() {
		link.textContent = '…';
		fetch(url, { method: 'POST' })
			.then(function(r) { return r.json(); })
			.then(function(data) {
				if (data.status === 0) {
					var row = link.closest('tr');
					var mundaneId = row ? row.dataset.mundaneId : null;
					if (row) {
						if (window._evAttDt) { window._evAttDt.row(row).remove().draw(false); }
						else { row.remove(); }
					}
					if (mundaneId) {
						var rsvpBtn = document.querySelector('.ev-checkin-btn[data-mundane="' + mundaneId + '"]');
						if (rsvpBtn) {
							rsvpBtn.classList.remove('ev-checkin-done');
							rsvpBtn.disabled = false;
							var persona = rsvpBtn.dataset.persona || '';
							rsvpBtn.setAttribute('onclick', 'evOpenCheckinModal(' + mundaneId + ', ' + JSON.stringify(persona) + ')');
							rsvpBtn.innerHTML = '<i class="fas fa-user-check"></i> Check In';
						}
					}
					var tabCount = document.querySelector('[data-tab="ev-tab-attendance"] .ev-tab-count');
					if (tabCount) { tabCount.textContent = '(' + Math.max(0, (parseInt(tabCount.textContent.replace(/[^0-9]/g, '')) || 0) - 1) + ')'; }
				} else {
					link.textContent = '×';
					alert(data.error || 'Could not remove attendance.');
				}
			})
			.catch(function() { link.textContent = '×'; alert('Request failed.'); });
	});
}
function evExportCsv(filename, headers, rows) {
	var lines = [headers.map(function(h) { return '"' + h.replace(/"/g,'""') + '"'; }).join(',')];
	rows.forEach(function(row) { lines.push(row.map(function(v) { return '"' + String(v).replace(/"/g,'""') + '"'; }).join(',')); });
	var a = document.createElement('a');
	a.href = URL.createObjectURL(new Blob([lines.join('\n')], { type: 'text/csv' }));
	a.download = filename;
	a.click();
}
function evSyncCredits(val) {
	var n = parseFloat(val);
	if (!(n > 0)) return;
	var modal = document.querySelector('#ev-checkin-form [name="Credits"]');
	var form  = document.getElementById('ev-Credits');
	var rsvp  = document.getElementById('ev-rsvp-credits');
	if (modal && modal !== document.activeElement) modal.value = n;
	if (form  && form  !== document.activeElement) form.value  = n;
	if (rsvp  && rsvp  !== document.activeElement) rsvp.value  = n;
	if (typeof evSaveCredits === 'function') evSaveCredits(n);
}
function evFilterRsvp(q) {
	q = q.toLowerCase();
	document.querySelectorAll('#ev-rsvp-table tbody tr').forEach(function(tr) {
		tr.style.display = tr.textContent.toLowerCase().includes(q) ? '' : 'none';
	});
	var clr = document.getElementById('ev-rsvp-clear');
	if (clr) clr.style.display = q ? '' : 'none';
}
function evClearRsvpSearch() {
	var inp = document.getElementById('ev-rsvp-search');
	if (inp) { inp.value = ''; inp.focus(); }
	evFilterRsvp('');
}
function evPrintSection(contentHtml, title) {
	var w = window.open('', '_blank', 'width=800,height=600');
	w.document.write('<!DOCTYPE html><html><head><meta charset="utf-8"><title>' + title + '</title><style>' +
		'body{font-family:Arial,sans-serif;font-size:13px;color:#1a202c;padding:20px}' +
		'h2{margin:0 0 4px;font-size:16px}' +
		'.ev-print-sub{font-size:12px;color:var(--ork-text-muted);margin:0 0 14px}' +
		'table{border-collapse:collapse;width:100%}' +
		'th,td{border:1px solid var(--ork-border);padding:6px 10px;text-align:left;font-size:12px}' +
		'th{background:var(--ork-surface-light);font-weight:700}' +
		'tr:nth-child(even) td{background:var(--ork-surface-light)}' +
		'a{color:inherit;text-decoration:none}.ev-pay-btn{display:none}' +
		'@media print{body{padding:0}}' +
	'</style></head><body>' + contentHtml + '</body></html>');
	w.document.close();
	setTimeout(function() { w.print(); }, 250);
}
var evAttCols = ['Player','Kingdom','Park','Class','Credits'];
// DataTables only keeps the current page's rows in the DOM, so anything that needs
// every attendee must ask the API. filtered=true honours the search box and sort order.
function evAttRowNodes(filtered) {
	if (window._evAttDt) {
		return window._evAttDt.rows(filtered ? { search: 'applied', order: 'applied' } : {}).nodes().toArray();
	}
	return Array.prototype.slice.call(document.querySelectorAll('#ev-attendance-table tbody tr[data-att-id]'));
}
function evPrintAttendance() {
	var trs = evAttRowNodes(true);
	var tblHtml = '<p>No attendance recorded.</p>';
	if (trs.length) {
		tblHtml = '<table><thead><tr>' + evAttCols.map(function(h) { return '<th>' + h + '</th>'; }).join('') + '</tr></thead><tbody>' +
			trs.map(function(tr) {
				return '<tr>' + evAttCols.map(function(_, i) { return '<td>' + (tr.cells[i] ? ornStripOnlineBadge(tr.cells[i].innerHTML) + (i === 0 && tr.dataset.online === '1' ? ' (Online)' : '') : '') + '</td>'; }).join('') + '</tr>';
			}).join('') + '</tbody></table>';
	}
	var sub = EvConfig.eventDate || '';
	var header = '<h2>' + (EvConfig.eventName || 'Event') + ' — Attendance</h2>' + (sub ? '<p class="ev-print-sub">' + sub + '</p>' : '');
	evPrintSection(header + tblHtml, 'Attendance');
}
function evPrintRsvp() {
	var tbl = document.querySelector('#ev-rsvp-table');
	var going = document.querySelector('#ev-tab-rsvp .fa-check-circle')?.parentElement?.textContent?.trim() || '';
	var sub = (EvConfig.eventDate || '') + (going ? '  ·  ' + going : '');
	var header = '<h2>' + (EvConfig.eventName || 'Event') + ' — RSVPs</h2>' + (sub ? '<p class="ev-print-sub">' + sub + '</p>' : '');
	evPrintSection(header + (tbl ? tbl.outerHTML : '<p>No RSVPs.</p>'), 'RSVPs');
}
function evCsvSlug() {
	var name = (EvConfig.eventName || 'event').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
	var date = EvConfig.eventDate || '';
	return (date ? date + '-' : '') + name;
}
function evExportAttendanceCsv() {
	var rows = evAttRowNodes(true).map(function(tr) {
		return evAttCols.map(function(_, i) {
			if (!tr.cells[i]) return '';
			var cell = tr.cells[i].cloneNode(true);
			cell.querySelectorAll('.orn-online-badge').forEach(function(b) { b.remove(); });
			return cell.textContent.trim();
		}).concat([tr.dataset.online === '1' ? 'Yes' : '']);
	});
	evExportCsv(evCsvSlug() + '-attendance.csv', evAttCols.concat(['Online']), rows);
}
function evExportRsvpCsv() {
	var rows = [];
	document.querySelectorAll('#ev-rsvp-table tbody tr').forEach(function(tr) {
		if (tr.style.display === 'none') return;
		var c = tr.querySelectorAll('td');
		var text = function(i) { return c[i] ? c[i].textContent.trim() : ''; };
		// The name alone: the cell also holds the Legend and BANNED pills.
		var name = c[0] && c[0].querySelector('a') ? c[0].querySelector('a').textContent.trim() : text(0);
		var paidFor = tr.querySelector('.ev-pay-for');
		rows.push([name, text(1), text(2), text(3)].concat(EvConfig.canManageAttendance ? [paidFor ? paidFor.textContent : ''] : []));
	});
	document.querySelectorAll('#ev-paid-table tbody tr').forEach(function(tr) {
		var c = tr.querySelectorAll('td'), abbr = c[1].textContent.trim().split(':');
		var paidName = c[0].querySelector('a') ? c[0].querySelector('a').textContent.trim() : c[0].textContent.trim();
		rows.push([paidName, abbr[0] || '', abbr[1] || '', 'Paid, no RSVP', c[2].querySelector('.ev-pay-for').textContent]);
	});
	evExportCsv(evCsvSlug() + '-rsvps.csv', ['Player','Kingdom','Park','Status'].concat(EvConfig.canManageAttendance ? ['Paid for'] : []), rows);
}
function evPrintDietary() {
	var card = document.querySelector('.ev-ds-card');
	if (!card) return;
	var meta = card.querySelector('.ev-ds-meta');
	var sub  = (EvConfig.eventDate || '') + (meta ? '  ·  ' + meta.textContent.trim() : '');
	var html = '<h2>' + (EvConfig.eventName || 'Event') + ' — Dietary Summary</h2>';
	if (sub) html += '<p style="font-size:12px;color:#555;margin:0 0 16px">' + sub + '</p>';
	card.querySelectorAll('.ev-ds-section').forEach(function(sec) {
		var hdr   = sec.querySelector('.ev-ds-section-hdr');
		var pills = sec.querySelectorAll('.ev-ds-pill');
		if (!hdr || !pills.length) return;
		html += '<p style="font-weight:700;text-transform:uppercase;font-size:11px;letter-spacing:.05em;color:#555;margin:12px 0 4px">' + hdr.textContent + '</p><p style="margin:0 0 8px">';
		pills.forEach(function(p) {
			var bg = p.classList.contains('ev-ds-pill-severe') ? '#fee2e2' : p.classList.contains('ev-ds-pill-mild') ? '#fef3c7' : '#c6f6d5';
			var fg = p.classList.contains('ev-ds-pill-severe') ? '#9b1c1c' : p.classList.contains('ev-ds-pill-mild') ? '#92400e' : '#276749';
			html += '<span style="display:inline-block;margin:2px 3px;padding:2px 8px;border-radius:12px;background:' + bg + ';color:' + fg + ';font-size:11.5px">' + p.textContent + '</span>';
		});
		html += '</p>';
	});
	var namedRows = card.querySelectorAll('.ev-ds-named-row');
	if (namedRows.length) {
		html += '<hr style="margin:12px 0;border:none;border-top:1px solid #e2e8f0"><p style="font-weight:700;text-transform:uppercase;font-size:11px;letter-spacing:.05em;color:#555;margin:0 0 6px">Named Attendees (Opted In)</p>';
		html += '<table><thead><tr><th>Name</th><th>Dietary Notes</th></tr></thead><tbody>';
		namedRows.forEach(function(row) {
			var name    = (row.querySelector('.ev-ds-named-persona')?.textContent || '').trim();
			var details = (row.querySelector('.ev-ds-named-details')?.textContent || '').trim();
			html += '<tr><td style="white-space:nowrap">' + name + '</td><td>' + details + '</td></tr>';
		});
		html += '</tbody></table>';
	}
	evPrintSection(html, 'Dietary Summary');
}
function evExportDietaryCsv() {
	var card = document.querySelector('.ev-ds-card');
	if (!card) return;
	function esc(v) { return '"' + String(v).replace(/"/g, '""') + '"'; }
	var lines = [];

	// ---- Summary section ----
	var meta = card.querySelector('.ev-ds-meta');
	if (meta) lines.push(esc(meta.textContent.trim()) + ',,');
	lines.push('');
	lines.push([esc('Category'), esc('Item'), esc('Count')].join(','));
	card.querySelectorAll('.ev-ds-section').forEach(function(sec) {
		var hdr = sec.querySelector('.ev-ds-section-hdr');
		var cat = hdr ? hdr.textContent.trim() : '';
		sec.querySelectorAll('.ev-ds-pill').forEach(function(p) {
			var m = p.textContent.trim().match(/^(\d+)\s+(.+)$/);
			if (m) lines.push([esc(cat), esc(m[2]), esc(m[1])].join(','));
		});
	});

	// ---- Named attendees section ----
	var namedRows = card.querySelectorAll('.ev-ds-named-row');
	if (namedRows.length) {
		lines.push('');
		lines.push('');
		lines.push([esc('Name'), esc('Dietary Notes'), esc('')].join(','));
		namedRows.forEach(function(row) {
			var name    = (row.querySelector('.ev-ds-named-persona')?.textContent || '').trim();
			var details = (row.querySelector('.ev-ds-named-details')?.textContent || '').trim();
			lines.push([esc(name), esc(details), esc('')].join(','));
		});
	}

	var a = document.createElement('a');
	a.href = URL.createObjectURL(new Blob([lines.join('\n')], { type: 'text/csv' }));
	a.download = evCsvSlug() + '-dietary.csv';
	a.click();
}
<?php if ($canManage): ?>
// ── Cancel / postpone, and the History list ─────────────────
function evOpenOccStatusModal() {
	document.getElementById('ev-occ-modal').classList.add('ev-modal-open');
	document.body.style.overflow = 'hidden';
}
function evCloseOccStatusModal() {
	document.getElementById('ev-occ-modal').classList.remove('ev-modal-open');
	// The edit modal may still be open underneath.
	if (!document.querySelector('.ev-modal-overlay.ev-modal-open')) document.body.style.overflow = '';
}
document.addEventListener('keydown', function(e) {
	if (e.key === 'Escape') evCloseOccStatusModal();
});
function evPostOccStatus(status, note, btn) {
	if (btn) btn.disabled = true;
	$.post(EvConfig.uir + 'EventAjax/set_occurrence_status/' + EvConfig.eventId + '/' + EvConfig.detailId,
		{ OccurrenceStatus: status, Note: note }, function(r) {
			if (r && r.status === 0) { window.location.reload(); return; }
			if (btn) btn.disabled = false;
			orkAlert((r && r.error) || 'Could not save the change.', { title: 'Could Not Update Event' });
		}, 'json').fail(function() {
			if (btn) btn.disabled = false;
			orkAlert('Could not reach the server. Please try again.', { title: 'Request Failed' });
		});
}
function evSaveOccStatus() {
	var form = document.getElementById('ev-occ-form');
	evPostOccStatus(form.elements.OccurrenceStatus.value, form.elements.Note.value, document.getElementById('ev-occ-save'));
}
function evPutBackOn(btn) {
	pnConfirm({
		title: 'Put this event back on?',
		message: 'It will show as scheduled for <?= htmlspecialchars($dateBadgeText !== '' ? $dateBadgeText : 'its date', ENT_QUOTES) ?>, and people who RSVP\'d will be told. If the date has changed, edit it first.',
		confirmText: 'Put Back On'
	}, function() { evPostOccStatus('scheduled', '', btn); });
}
(function() {
	var box = document.getElementById('ev-hist'), more = document.getElementById('ev-hist-more');
	var before = 0, loaded = false, loading = false;
	if (!box) return;
	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) n.className = cls;
		if (text != null) n.textContent = text;
		return n;
	}
	function message(text) { box.appendChild(el('p', 'ev-hist-msg', text)); }
	function row(entry) {
		var item = el('div', 'ev-hist-row');
		var head = el('div', 'ev-hist-head');
		head.appendChild(el('strong', '', entry.Title));
		head.appendChild(el('span', 'ev-hist-meta', (entry.By || 'Unknown') + ' · ' + entry.AtLabel));
		item.appendChild(head);
		if (entry.Changes.length) {
			var list = el('ul', 'ev-hist-changes');
			entry.Changes.forEach(function(c) {
				var li = el('li');
				li.appendChild(el('span', 'ev-hist-label', c.label + ': '));
				if (c.from !== '') li.appendChild(el('del', '', c.from));
				if (c.from !== '' && c.to !== '') li.appendChild(document.createTextNode(' → '));
				li.appendChild(c.to !== '' ? el('ins', '', c.to) : el('span', 'ev-hist-meta', ' (removed)'));
				list.appendChild(li);
			});
			item.appendChild(list);
		}
		box.appendChild(item);
	}
	function load() {
		if (loading) return;
		loading = true;
		more.disabled = true;
		$.getJSON(EvConfig.uir + 'EventAjax/history/' + EvConfig.eventId + '/' + EvConfig.detailId + '/' + before, function(r) {
			box.querySelectorAll('.ev-hist-msg').forEach(function(n) { n.remove(); });
			if (!r || r.status !== 0) { message((r && r.error) || 'Could not load the history.'); return; }
			loaded = true;
			r.entries.forEach(row);
			before = r.next;
			more.style.display = before > 0 ? '' : 'none';
			if (!box.children.length) message('No changes recorded yet.');
		}).fail(function() {
			box.querySelectorAll('.ev-hist-msg').forEach(function(n) { n.remove(); });
			message('Could not load the history. Open this tab again to retry.');
		}).always(function() { loading = false; more.disabled = false; });
	}
	more.addEventListener('click', load);
	window.evLoadHistory = function() { if (!loaded) load(); };
	$(function() { if (document.querySelector('#ev-tab-admin.ev-tab-visible')) evLoadHistory(); });
})();
<?php endif; ?>

// An end before the start is refused by the server too; asked here so the form keeps what was typed.
(function() {
	var form = document.getElementById('ev-edit-form');
	if (!form) return;
	form.addEventListener('submit', function(e) {
		var start = form.elements.StartDate.value, end = form.elements.EndDate.value;
		if (start && end && end < start) {
			e.preventDefault();
			orkAlert('The event cannot end before it starts.', { title: 'Check the Dates' });
		}
	});
})();

function evConfirmDeleteOccurrence(e, form) {
	e.preventDefault();
	pnConfirm({ title: 'Delete Occurrence?', message: 'Delete this event occurrence? This cannot be undone.', confirmText: 'Delete', danger: true }, function() {
		form.submit();
	});
}

// Flatpickr for event edit modal date fields
function fpAddTitle(label, calEl) {
	// calEl (fp.calendarContainer) is undefined when flatpickr falls back to the
	// native mobile picker — bail out instead of throwing (which would abort the
	// rest of page init, e.g. the schedule/leads wiring).
	if (!calEl) return;
	var title = document.createElement('div');
	title.className = 'ev-fp-title';
	title.textContent = label;
	calEl.insertBefore(title, calEl.firstChild);
}
if (document.getElementById('ev-fp-start')) {
var _fpOpts = {
	enableTime: true,
	dateFormat: 'Y-m-d\\TH:i',
	altInput: true,
	altFormat: 'F j, Y  h:i K',
	minuteIncrement: 10,
	time_24hr: false
};
var _prevStartDate = null;
// Show the "schedule will move" notice once either date's DAY differs from what was loaded
// (time-only edits don't move anything).
var _evOrigDays = { start: <?= json_encode($eventStart ? date('Y-m-d', strtotime($eventStart)) : '') ?>, end: <?= json_encode($eventEnd ? date('Y-m-d', strtotime($eventEnd)) : '') ?> };
function evUpdateDateShiftNotice() {
	var box = document.getElementById('ev-date-shift-warning');
	if (!box) return;
	var s = (document.getElementById('ev-fp-start').value || '').slice(0, 10);
	var e = (document.getElementById('ev-fp-end').value || '').slice(0, 10);
	var startMoved = s && s !== _evOrigDays.start;
	var endMoved = e && e !== _evOrigDays.end;
	box.hidden = !(startMoved || endMoved);
	// A moved start shifts the whole schedule; an end-only change only displaces items on days the new window drops.
	box.querySelector('.ev-shift-all').hidden = !startMoved;
	box.querySelector('.ev-shift-some').hidden = !!startMoved;
}
var _fpStart = flatpickr('#ev-fp-start', Object.assign({}, _fpOpts, {
	onReady: function(sel, str, fp) {
		fpAddTitle('Start Date & Time', fp.calendarContainer);
		_prevStartDate = sel[0] || null;
	},
	onChange: function(sel) {
		if (!sel[0]) return;
		var endDates = _fpEnd.selectedDates;
		if (endDates[0] && _prevStartDate) {
			var offset = endDates[0].getTime() - _prevStartDate.getTime();
			_fpEnd.setDate(new Date(sel[0].getTime() + offset), true);
		} else if (!endDates[0]) {
			_fpEnd.setDate(new Date(sel[0].getTime() + 60 * 60 * 1000), true);
		}
		_prevStartDate = sel[0];
		evUpdateDateShiftNotice();
	}
}));
var _fpEnd = flatpickr('#ev-fp-end', Object.assign({}, _fpOpts, {
	onReady: function(sel, str, fp) { fpAddTitle('End Date & Time', fp.calendarContainer); },
	onChange: evUpdateDateShiftNotice
}));
}
<?php if ($canManageAttendance): ?>
// ── Edit Attendance Modal ──────────────────────────────────
(function() {
	var lastCredits = 1;
	var overlay = document.getElementById('ev-att-edit-overlay');
	if (!overlay) return;

	window.evOpenAttEdit = function(btn) {
		var tr = btn.closest('tr');
		document.getElementById('ev-att-edit-id').value      = tr.dataset.attId || '';
		document.getElementById('ev-att-edit-date').value    = tr.dataset.attDate || '';
		document.getElementById('ev-att-edit-mundane').value = tr.dataset.mundaneId || '';
		var sel = document.getElementById('ev-att-edit-class');
		sel.value = tr.dataset.attClass || '';
		sel.style.borderColor = '';
		var cred = document.getElementById('ev-att-edit-credits');
		var credCell = tr.querySelector('.ev-credits-cell');
		cred.value = credCell ? credCell.textContent.trim() : lastCredits;
		cred.style.borderColor = '';
		document.getElementById('ev-att-edit-online').checked = tr.dataset.online === '1';
		document.getElementById('ev-att-edit-feedback').style.display = 'none';
		document.getElementById('ev-att-edit-save').disabled = false;
		document.getElementById('ev-att-edit-save').textContent = 'Save';
		overlay.classList.add('att-edit-open');
		document.body.style.overflow = 'hidden';
	};

	function closeModal() {
		overlay.classList.remove('att-edit-open');
		document.body.style.overflow = '';
	}

	document.getElementById('ev-att-edit-close').addEventListener('click', closeModal);
	document.getElementById('ev-att-edit-cancel').addEventListener('click', closeModal);
	overlay.addEventListener('click', function(e) { if (e.target === overlay) closeModal(); });
	document.addEventListener('keydown', function(e) {
		if (e.key === 'Escape' && overlay.classList.contains('att-edit-open')) closeModal();
	});

	document.getElementById('ev-att-edit-save').addEventListener('click', function() {
		var sel     = document.getElementById('ev-att-edit-class');
		var credEl  = document.getElementById('ev-att-edit-credits');
		var newClassId = parseInt(sel.value, 10);
		var newCredits = parseFloat(credEl.value);
		if (!newClassId) { sel.style.borderColor = '#ef4444'; return; }
		if (isNaN(newCredits) || newCredits < 0) { credEl.style.borderColor = '#ef4444'; return; }
		var attId     = document.getElementById('ev-att-edit-id').value;
		var date      = document.getElementById('ev-att-edit-date').value;
		var mundaneId = document.getElementById('ev-att-edit-mundane').value;
		var saveBtn   = document.getElementById('ev-att-edit-save');
		var newOnline = document.getElementById('ev-att-edit-online').checked ? 1 : 0;
		saveBtn.disabled = true;
		saveBtn.textContent = '…';
		$.post('<?= UIR ?>AttendanceAjax/attendance/' + attId + '/edit', {
			Date: date, Credits: newCredits, ClassId: newClassId, MundaneId: mundaneId, Online: newOnline
		}, function(r) {
			if (r.status === 0) {
				var newClassName = sel.options[sel.selectedIndex].text;
				var tr = document.querySelector('#ev-attendance-table tr[data-att-id="' + attId + '"]');
				if (tr) {
					tr.dataset.attClass = newClassId;
					var classCell = tr.querySelector('.ev-class-cell');
					var credCell  = tr.querySelector('.ev-credits-cell');
					if (classCell) classCell.textContent = newClassName;
					if (credCell)  credCell.textContent  = newCredits;
					tr.dataset.online = newOnline;
					var nameCell = tr.cells[0];
					var oldBadge = nameCell && nameCell.querySelector('.orn-online-badge');
					if (oldBadge) oldBadge.remove();
					if (newOnline && nameCell) nameCell.insertAdjacentHTML('beforeend', ' ' + ornOnlineBadge());
				}
				lastCredits = newCredits;
				closeModal();
			} else {
				saveBtn.disabled = false;
				saveBtn.textContent = 'Save';
				var fb = document.getElementById('ev-att-edit-feedback');
				fb.textContent = r.error || 'Failed to save.';
				fb.style.display = '';
			}
		}, 'json').fail(function() {
			saveBtn.disabled = false;
			saveBtn.textContent = 'Save';
			var fb = document.getElementById('ev-att-edit-feedback');
			fb.textContent = 'Request failed.';
			fb.style.display = '';
		});
	});
})();
<?php endif; ?>

// Lazy-fill historical weather card for past events. Identical pattern to
// the Attendance day page: card renders immediately with a placeholder so
// there's no layout shift; AJAX resolves and either fills the slot or
// switches it to "unavailable" if the archive can't serve the date.
(function() {
	var card = document.getElementById('ev-wx-historical');
	if (!card) return;
	var lat  = card.dataset.lat;
	var lng  = card.dataset.lng;
	var date = card.dataset.date;
	if (!lat || !lng || !date) return;
	function wxIcon(c) {
		if (c === 0)                  return '☀️';
		if (c === 1)                  return '🌤️';
		if (c === 2)                  return '⛅';
		if (c === 3)                  return '☁️';
		if (c === 45 || c === 48)     return '🌫️';
		if (c >= 51 && c <= 57)       return '🌦️';
		if (c >= 61 && c <= 67)       return '🌧️';
		if (c >= 71 && c <= 77)       return '❄️';
		if (c >= 80 && c <= 82)       return '🌦️';
		if (c === 85 || c === 86)     return '🌨️';
		if (c >= 95 && c <= 99)       return '⛈️';
		return '🌡️';
	}
	function showUnavailable() {
		document.getElementById('ev-wx-icon').innerHTML  = '<i class="fas fa-cloud-sun" style="opacity:.35"></i>';
		document.getElementById('ev-wx-temps').innerHTML = '<span style="opacity:.55;font-size:12px;font-weight:400">unavailable</span>';
		document.getElementById('ev-wx-label').innerHTML = 'Historical';
	}
	fetch('<?=UIR?>AttendanceAjax/weather_at/' + lat + '/' + lng + '/' + date, { credentials: 'same-origin' })
		.then(function(r) { return r.json(); })
		.then(function(d) {
			if (!d || d.status !== 0 || !d.weather || d.weather.hi_f == null) { showUnavailable(); return; }
			var w = d.weather;
			var hi  = Math.round(w.hi_f), hiC = Math.round((w.hi_f - 32) * 5 / 9);
			var lo  = w.lo_f != null ? Math.round(w.lo_f) : null;
			var loC = w.lo_f != null ? Math.round((w.lo_f - 32) * 5 / 9) : null;
			document.getElementById('ev-wx-icon').textContent = wxIcon(w.code);
			document.getElementById('ev-wx-temps').style.opacity = '';
			document.getElementById('ev-wx-temps').innerHTML = hi + '/' + hiC + '°' +
				(lo != null ? ' <span style="font-size:11px;color:var(--ork-text-muted,#718096)">L ' + lo + '/' + loC + '°</span>' : '') +
				(w.precip_inches != null && w.precip_inches >= 0.1
					? '<div style="font-size:11px;color:var(--ork-text-muted,#718096);margin-top:2px">' + Number(w.precip_inches).toFixed(2) + '" / ' + Math.round(Number(w.precip_inches) * 25.4) + ' mm rain</div>'
					: '');
			document.getElementById('ev-wx-label').innerHTML = 'Historical' +
				' <a href="https://open-meteo.com/" target="_blank" rel="noopener"' +
				' data-tip="Weather data by Open-Meteo.com" aria-label="Weather data by Open-Meteo.com"' +
				' style="font-size:10px;color:var(--ork-text-muted,#a0aec0);text-decoration:none;margin-left:4px">ⓘ</a>';
		})
		.catch(showUnavailable);
})();

// ── Feast / Schedule integration helpers ─────────────────────────────────────
(function() {
	if (!EvConfig.canManageFeast && !EvConfig.canManageSchedule) return;

	// Show/hide the meal-details panel based on category selects
	function evSchedToggleMealPanel() {
		var cat    = document.getElementById('ev-sched-category');
		var secCat = document.getElementById('ev-sched-secondary-category');
		var panel  = document.getElementById('ev-sched-meal-panel');
		if (!panel) return;
		var isFeast = (cat && cat.value === 'Feast and Food') || (secCat && secCat.value === 'Feast and Food');
		panel.style.display = isFeast ? '' : 'none';
	}

	// Wire category change handlers
	window.addEventListener('DOMContentLoaded', function() {
		var cat    = document.getElementById('ev-sched-category');
		var secCat = document.getElementById('ev-sched-secondary-category');
		if (cat)    cat.addEventListener('change',    evSchedToggleMealPanel);
		if (secCat) secCat.addEventListener('change', evSchedToggleMealPanel);
	});

	// Also wire immediately in case DOM is already ready
	(function tryWire() {
		var cat = document.getElementById('ev-sched-category');
		if (cat) {
			cat.addEventListener('change', evSchedToggleMealPanel);
			var secCat = document.getElementById('ev-sched-secondary-category');
			if (secCat) secCat.addEventListener('change', evSchedToggleMealPanel);
		}
	})();

	// Clear meal panel fields
	function evSchedClearMealFields() {
		var cost = document.getElementById('ev-sched-meal-cost');
		var menu = document.getElementById('ev-sched-meal-menu');
		if (cost) cost.value = '';
		if (menu) menu.value = '';
		document.querySelectorAll('.ev-sched-dietary-cb, .ev-sched-allergen-cb').forEach(function(cb) { cb.checked = false; });
	}

	// Populate meal panel from a meal data object
	function evSchedPopulateMealFields(meal) {
		var cost = document.getElementById('ev-sched-meal-cost');
		var menu = document.getElementById('ev-sched-meal-menu');
		if (cost) cost.value = (meal.Cost !== null && meal.Cost !== undefined) ? meal.Cost : '';
		if (menu) menu.value = meal.Menu || '';
		var dietary   = (meal.Dietary   || '').split(',').map(function(s){return s.trim();});
		var allergens = (meal.Allergens || '').split(',').map(function(s){return s.trim();});
		document.querySelectorAll('.ev-sched-dietary-cb').forEach(function(cb)  { cb.checked = dietary.indexOf(cb.value)   >= 0; });
		document.querySelectorAll('.ev-sched-allergen-cb').forEach(function(cb) { cb.checked = allergens.indexOf(cb.value) >= 0; });
	}

	// Open schedule modal pre-set to Feast and Food category (Add mode)
	window.evOpenFeastScheduleModal = function() {
		if (typeof evOpenScheduleModal === 'function') evOpenScheduleModal();
		// Pre-set category after modal opens
		setTimeout(function() {
			var cat = document.getElementById('ev-sched-category');
			if (cat) { cat.value = 'Feast and Food'; evSchedToggleMealPanel(); }
			// The category's leads, as choosing it by hand would fill them.
			if (window.evSchedApplyCategoryLeads) window.evSchedApplyCategoryLeads();
			evSchedClearMealFields();
		}, 20);
	};

	// Open schedule modal in edit mode from a feast card (no table row available)
	window.evOpenFeastEditModal = function(meal) {
		// Build a synthetic row-like object and call evOpenScheduleModal in edit mode
		var modal = document.getElementById('ev-schedule-modal');
		if (!modal) return;
		var modeEl = document.getElementById('ev-sched-mode');
		var idEl   = document.getElementById('ev-sched-id');
		var titleEl = document.getElementById('ev-sched-title');
		var catEl   = document.getElementById('ev-sched-category');
		var secCatEl = document.getElementById('ev-sched-secondary-category');
		var locEl   = document.getElementById('ev-sched-location');
		var descEl  = document.getElementById('ev-sched-description');
		var startEl = document.getElementById('ev-sched-start');
		var endEl   = document.getElementById('ev-sched-end');
		var errEl   = document.getElementById('ev-sched-error');
		var titleLbl = document.getElementById('ev-sched-modal-title');
		var saveLbl  = document.getElementById('ev-sched-save-label');
		if (!modeEl || !idEl || !titleEl || !catEl || !startEl || !endEl) return;
		modeEl.value  = 'edit';
		idEl.value    = meal.EventScheduleId;
		// The item's version as the card has it, posted as Seen (none when the card has none).
		var seenEl = document.getElementById('ev-sched-seen');
		if (seenEl) seenEl.value = meal.Modified || '';
		if (titleLbl) titleLbl.textContent = 'Edit Schedule Item';
		if (saveLbl)  saveLbl.textContent  = 'Save Changes';
		titleEl.value  = meal.Title || '';
		catEl.value    = meal.Category || 'Feast and Food';
		if (secCatEl) secCatEl.value = meal.SecondaryCategory || '';
		if (locEl)  locEl.value  = meal.Location || '';
		if (descEl) descEl.value = meal.Description || '';
		if (errEl)  { errEl.style.display = 'none'; errEl.textContent = ''; }
		// Leads — evSchedLeads/evRenderSchedLeads live in revised.js's closure, not
		// global, so seed + render them through the exposed bridge.
		if (window.evSetSchedLeads) window.evSetSchedLeads(meal.Leads || []);
		// Collapse staff quick-add
		var qaList = document.getElementById('ev-sched-staff-qa-list');
		var qaChevron = document.getElementById('ev-sched-staff-qa-chevron');
		if (qaList) qaList.style.display = 'none';
		if (qaChevron) qaChevron.style.transform = '';
		if (typeof evRefreshStaffQuickAdd === 'function') evRefreshStaffQuickAdd();
		// Times
		if (EvConfig.eventStart) { startEl.min = EvConfig.eventStart; endEl.min = EvConfig.eventStart; }
		if (EvConfig.eventEnd)   { startEl.max = EvConfig.eventEnd;   endEl.max = EvConfig.eventEnd; }
		if (meal.StartTime) startEl.value = meal.StartTime.replace(' ', 'T').substring(0, 16);
		if (meal.EndTime)   endEl.value   = meal.EndTime.replace(' ', 'T').substring(0, 16);
		// Meal fields
		evSchedToggleMealPanel();
		evSchedPopulateMealFields(meal);
		// Sync Flatpickr from the .value writes above so the picker shows the
		// correct datetime instead of whatever was loaded last (mirrors the
		// wrappers around evOpenScheduleModal / evOpenScheduleEditModal).
		if (window._schedFpSyncFromValue) window._schedFpSyncFromValue();
		modal.style.display = 'flex';
		document.body.style.overflow = 'hidden';
		setTimeout(function() { titleEl.focus(); }, 50);
	};

	// Open the schedule modal in edit mode from a plain item object (the board's
	// Details button), with no list row. It goes through evOpenScheduleEditModal and
	// so through every wrapper on it (dirty flag, meal fields, Flatpickr sync): the
	// row those read is built here, detached, from the item.
	window.evOpenScheduleModalForItem = function(item) {
		var id = parseInt(item && item.EventScheduleId, 10);
		if (!id || typeof window.evOpenScheduleEditModal !== 'function') return;
		var t16 = function(v) { return String(v || '').replace(' ', 'T').substring(0, 16); };
		var row = document.createElement('tr');
		var attrs = {
			'data-title': item.Title || '',
			'data-category': item.Category || 'Other',
			'data-secondary-category': item.SecondaryCategory || '',
			'data-location': item.Location || '',
			'data-description': item.Description || '',
			'data-start': t16(item.StartTime),
			'data-end': t16(item.EndTime),
			'data-leads': JSON.stringify(item.Leads || []),
			'data-menu': item.Menu || '',
			'data-dietary': item.Dietary || '',
			'data-allergens': item.Allergens || '',
			// Posted as Seen: an item with no Modified posts none.
			'data-modified': item.Modified || ''
		};
		if (item.Cost !== null && item.Cost !== undefined && item.Cost !== '') attrs['data-cost'] = String(item.Cost);
		Object.keys(attrs).forEach(function(k) { row.setAttribute(k, attrs[k]); });
		var cell = document.createElement('td');
		var btn = document.createElement('button');
		btn.type = 'button';
		cell.appendChild(btn);
		row.appendChild(cell);
		window.evOpenScheduleEditModal(id, btn);
	};

	// Patch evSubmitSchedule to include meal fields on submit.
	// Strategy: temporarily override FormData.prototype.append so that when the
	// original function calls fd.append('Leads', ...) we tack on Menu/Cost/Dietary/
	// Allergens right after. Restored in a finally block so we never leave the
	// prototype mutated even if the inner function throws.
	var _origEvSubmitSchedule = window.evSubmitSchedule;
	window.evSubmitSchedule = function(postAction) {
		var panel = document.getElementById('ev-sched-meal-panel');
		var hasMealPanel = panel && panel.style.display !== 'none';
		var _origAppend = FormData.prototype.append;
		if (hasMealPanel) {
			var cost = document.getElementById('ev-sched-meal-cost');
			var menu = document.getElementById('ev-sched-meal-menu');
			var dietary   = Array.from(document.querySelectorAll('.ev-sched-dietary-cb:checked')).map(function(c){return c.value;}).join(',');
			var allergens = Array.from(document.querySelectorAll('.ev-sched-allergen-cb:checked')).map(function(c){return c.value;}).join(',');
			var extra = {
				Cost:      cost ? cost.value.trim() : '',
				Menu:      menu ? menu.value.trim() : '',
				Dietary:   dietary,
				Allergens: allergens
			};
			var injected = false;
			FormData.prototype.append = function(key, val) {
				_origAppend.call(this, key, val);
				if (!injected && key === 'Leads') {
					injected = true;
					_origAppend.call(this, 'Cost',      extra.Cost);
					_origAppend.call(this, 'Menu',      extra.Menu);
					_origAppend.call(this, 'Dietary',   extra.Dietary);
					_origAppend.call(this, 'Allergens', extra.Allergens);
				}
			};
		}
		try {
			_origEvSubmitSchedule(postAction);
		} finally {
			FormData.prototype.append = _origAppend;
		}
	};

	// A refused or failed remove says so on the card, under its header.
	function evFeastCardError(scheduleId, message) {
		var card = document.getElementById('ev-meal-card-' + scheduleId);
		if (!card) return;
		var el = card.querySelector('.evb-row-error');
		if (!el) {
			el = document.createElement('div');
			el.className = 'evb-row-error';
			el.setAttribute('role', 'alert');
			el.style.padding = '0 14px';
			var head = card.querySelector('.ev-meal-card-header');
			if (head) head.insertAdjacentElement('afterend', el); else card.appendChild(el);
		}
		el.textContent = message;
	}
	// Remove a feast card and hit remove_schedule endpoint
	window.evRemoveFeastCard = function(btn, scheduleId) {
		pnConfirm({ title: 'Remove Feast Item?', message: 'Remove this feast item from the event?', confirmText: 'Remove', danger: true }, function() {
			btn.disabled = true;
			var oldErr = btn.closest('.ev-meal-card') && btn.closest('.ev-meal-card').querySelector('.evb-row-error');
			if (oldErr) oldErr.remove();
			var fd = new FormData();
			fd.append('ScheduleId', scheduleId);
			fetch(EvConfig.uir + 'EventAjax/remove_schedule/' + EvConfig.eventId + '/' + EvConfig.detailId, {
				method: 'POST', body: fd,
				headers: { 'X-Requested-With': 'XMLHttpRequest' }
			})
			.then(function(r) { return r.json(); })
			.then(function(data) {
				if (data.status !== 0) {
					btn.disabled = false;
					evFeastCardError(scheduleId, data.error || 'Could not remove feast item.');
					return;
				}
				var card = document.getElementById('ev-meal-card-' + scheduleId);
				if (card) card.remove();
				var tab = document.querySelector('[data-tab="ev-tab-feast"] .ev-tab-count');
				if (tab) tab.textContent = Math.max(0, parseInt(tab.textContent || '0') - 1);
				var list = document.getElementById('ev-meal-list');
				if (list && !list.querySelector('.ev-meal-card')) {
					var empty = document.getElementById('ev-meal-empty');
					if (empty) empty.style.display = '';
				}
				// Also remove the item's schedule rows: a multi-day item has one per day it covers.
				var schedRows = document.querySelectorAll('#ev-schedule-container tr[data-schedule-id="' + scheduleId + '"]');
				if (schedRows.length) {
					schedRows.forEach(function(schedRow) {
						var daySection = schedRow.closest('.ev-sched-day-section');
						schedRow.remove();
						if (daySection) {
							var tbody = daySection.querySelector('tbody');
							if (tbody && tbody.querySelectorAll('tr').length === 0) daySection.remove();
						}
					});
					var schTab = document.querySelector('[data-tab="ev-tab-schedule"] .ev-tab-count');
					if (schTab) schTab.textContent = Math.max(0, parseInt(schTab.textContent || '0') - 1);
					var schContainer = document.getElementById('ev-schedule-container');
					if (schContainer && !schContainer.querySelector('.ev-sched-day-section')) {
						var schEmpty = document.getElementById('ev-schedule-empty');
						if (schEmpty) schEmpty.style.display = '';
					}
					if (typeof window.evBuildScheduleFilters === 'function') window.evBuildScheduleFilters();
				}
				if (typeof window.evRefreshScheduleGrid === 'function') window.evRefreshScheduleGrid({ removed: scheduleId });
			})
			.catch(function(err) {
				btn.disabled = false;
				evFeastCardError(scheduleId, 'Request failed: ' + err.message);
			});
		});
	};

	// Build/refresh/remove the Feast tab meal card for a schedule item. The Feast
	// tab is just a server-rendered, category-filtered view of schedule items, so
	// after an AJAX add/edit we mirror that filter client-side here (mirrors the
	// PHP meal-card markup in #ev-meal-list). Called from evSubmitSchedule's
	// success handler in revised.js.
	window.evSyncFeastCard = function(s) {
		var list = document.getElementById('ev-meal-list');
		if (!list || !s) return;
		var sid = parseInt(s.EventScheduleId, 10);
		if (!sid) return;
		var isFeast = (s.Category === 'Feast and Food' || s.SecondaryCategory === 'Feast and Food');
		var existing = document.getElementById('ev-meal-card-' + sid);
		var countEl  = document.querySelector('[data-tab="ev-tab-feast"] .ev-tab-count');
		var emptyEl  = document.getElementById('ev-meal-empty');

		if (!isFeast) {
			// Edit moved the item out of the feast category — drop any stale card.
			if (existing) {
				existing.remove();
				if (countEl) countEl.textContent = Math.max(0, parseInt(countEl.textContent || '0', 10) - 1);
				if (!list.querySelector('.ev-meal-card') && emptyEl) emptyEl.style.display = '';
			}
			return;
		}

		var esc = function(v) { var d = document.createElement('div'); d.textContent = (v == null ? '' : String(v)); return d.innerHTML; };
		var fmtT = function(t) { if (!t) return ''; var d = new Date(String(t).replace(' ', 'T')); return isNaN(d.getTime()) ? '' : d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }); };
		var st = fmtT(s.StartTime), en = fmtT(s.EndTime);
		var timeStr = st ? (st + (en ? ' – ' + en : '')) : '';

		var costHtml = '';
		if (s.Cost !== null && s.Cost !== undefined && s.Cost !== '') {
			var c = parseFloat(s.Cost);
			if (!isNaN(c)) costHtml = '<span class="ev-meal-cost">' + (c === 0 ? '<span class="ev-meal-free">Free</span>' : '<span style="font-weight:600">$' + c.toFixed(2) + '</span>') + '</span>';
		}

		var html = '';
		html += '<div class="ev-meal-card-header">';
		html += '<span class="ev-meal-title"><i class="fas fa-utensils" style="color:#e65100;margin-right:7px"></i>' + esc(s.Title) + '</span>';
		html += '<span style="display:flex;align-items:center;gap:10px">' + costHtml;
		html += '<button class="ev-edit-btn" data-tip="Edit feast item"><i class="fas fa-pencil-alt"></i></button>';
		html += '<button class="ev-del-link" data-tip="Remove feast item" style="background:none;border:none;cursor:pointer;color:#e53e3e;font-size:18px;padding:0;line-height:1">&times;</button>';
		html += '</span></div>';

		if (timeStr || s.Location) {
			html += '<div style="padding:5px 14px 0;font-size:12px;color:#718096">';
			if (timeStr)    html += '<i class="fas fa-clock" style="margin-right:4px"></i>' + esc(timeStr);
			if (s.Location) html += (timeStr ? ' &nbsp;&middot;&nbsp; ' : '') + '<i class="fas fa-map-marker-alt" style="margin-right:4px"></i>' + esc(s.Location);
			html += '</div>';
		}
		if (s.Menu && String(s.Menu).trim()) {
			html += '<div class="ev-meal-menu">' + esc(s.Menu) + '</div>';
		}
		var splitTags = function(v) { return String(v || '').split(',').map(function(x){ return x.trim(); }).filter(Boolean); };
		var dietary   = splitTags(s.Dietary);
		var allergens = splitTags(s.Allergens);
		if (dietary.length || allergens.length) {
			html += '<div class="ev-meal-footer">';
			dietary.forEach(function(t)   { html += '<span class="ev-meal-tag ev-meal-tag-dietary"><i class="fas fa-leaf"></i>' + esc(t) + '</span>'; });
			allergens.forEach(function(t) { html += '<span class="ev-meal-tag ev-meal-tag-allergen"><i class="fas fa-exclamation-triangle"></i>' + esc(t) + '</span>'; });
			html += '</div>';
		}

		var card = existing;
		if (!card) {
			card = document.createElement('div');
			card.className = 'ev-meal-card';
			card.id = 'ev-meal-card-' + sid;
			card.setAttribute('data-schedule-id', sid);
			list.appendChild(card);
			if (countEl) countEl.textContent = parseInt(countEl.textContent || '0', 10) + 1;
		}
		card.innerHTML = html;
		// Wire buttons in JS (avoids embedding the meal payload as an escaped attr).
		var mealPayload = {
			EventScheduleId: sid, Title: s.Title || '', StartTime: s.StartTime || '', EndTime: s.EndTime || '',
			Location: s.Location || '', Description: s.Description || '', Category: s.Category || '',
			SecondaryCategory: s.SecondaryCategory || '', Leads: s.Leads || [], Menu: s.Menu || '',
			Cost: (s.Cost === undefined ? null : s.Cost), Dietary: s.Dietary || '', Allergens: s.Allergens || '',
			// The saved version: the card's next save is checked against this one, not the one before.
			Modified: s.Modified || ''
		};
		var editBtn = card.querySelector('.ev-edit-btn');
		if (editBtn) editBtn.addEventListener('click', function() { window.evOpenFeastEditModal(mealPayload); });
		var delBtn = card.querySelector('.ev-del-link');
		if (delBtn) delBtn.addEventListener('click', function() { window.evRemoveFeastCard(delBtn, sid); });
		if (emptyEl) emptyEl.style.display = 'none';
	};

	// Also patch evOpenScheduleModal to reset meal fields on open (add mode)
	var _origEvOpenScheduleModal = window.evOpenScheduleModal;
	window.evOpenScheduleModal = function() {
		if (_origEvOpenScheduleModal) _origEvOpenScheduleModal();
		// A feast editor's categories are locked (disabled in the markup); what they
		// add is a feast item. The locked selects' values are still read and posted.
		if (EvConfig.canManageFeast && !EvConfig.canManageSchedule) {
			var cat = document.getElementById('ev-sched-category');
			var secCat = document.getElementById('ev-sched-secondary-category');
			if (cat) cat.value = 'Feast and Food';
			if (secCat) secCat.value = '';
			if (window.evSchedApplyCategoryLeads) window.evSchedApplyCategoryLeads();
		}
		evSchedClearMealFields();
		evSchedToggleMealPanel();
	};

	// Patch evOpenScheduleEditModal to also populate meal fields from row data-attrs
	var _origEvOpenScheduleEditModal = window.evOpenScheduleEditModal;
	window.evOpenScheduleEditModal = function(scheduleId, btn) {
		if (_origEvOpenScheduleEditModal) _origEvOpenScheduleEditModal(scheduleId, btn);
		var row = btn ? btn.closest('tr') : null;
		if (row) {
			evSchedToggleMealPanel();
			evSchedPopulateMealFields({
				Menu:      row.getAttribute('data-menu')      || '',
				Cost:      row.getAttribute('data-cost')      || null,
				Dietary:   row.getAttribute('data-dietary')   || '',
				Allergens: row.getAttribute('data-allergens') || ''
			});
		} else {
			evSchedClearMealFields();
			evSchedToggleMealPanel();
		}
	};

	// Flatpickr on schedule modal start/end — 5-minute increments, visible up/down carats.
	// Wrappers sync the picker display with values the base open-modal code assigns to .value.
	if ((EvConfig.canManageSchedule || EvConfig.canManageFeast) && typeof flatpickr === 'function' && document.getElementById('ev-sched-start')) {
		var _schedFpOpts = {
			enableTime:      true,
			dateFormat:      'Y-m-d\\TH:i',
			altInput:        true,
			altFormat:       'F j, Y  h:i K',
			minuteIncrement: 5,
			time_24hr:       false,
			allowInput:      false,
			onReady: function(sel, str, fp) { if (fp.calendarContainer) fp.calendarContainer.classList.add('ev-sched-fp'); }
		};
		// Bound schedule items to the event's DAYS, not its clock times. Passing the
		// event's full start/end datetime here made Flatpickr treat the time-of-day as a
		// floor/ceiling (minDateHasTime/maxDateHasTime), which clamped the hour spinner on
		// the event's own first and last days: stepping the hour computed an out-of-range
		// time, got snapped straight back, and the carat read as a dead button. Day-only
		// bounds keep items inside the event's dates while leaving the clock free.
		function _evDayPad2(n) { return (n < 10 ? '0' : '') + n; }
		function _evDayPlus(ymd, days) {
			var d = new Date(ymd + 'T00:00');
			d.setDate(d.getDate() + days);
			return d.getFullYear() + '-' + _evDayPad2(d.getMonth() + 1) + '-' + _evDayPad2(d.getDate());
		}
		var _evStartDay = EvConfig.eventStart ? String(EvConfig.eventStart).slice(0, 10) : '';
		var _evEndDay   = EvConfig.eventEnd   ? String(EvConfig.eventEnd).slice(0, 10)   : '';
		if (_evStartDay) _schedFpOpts.minDate = _evStartDay;
		if (_evEndDay)   _schedFpOpts.maxDate = _evEndDay + 'T23:59';

		// An item may legitimately run past midnight — the list view labels cross-midnight
		// end times with a weekday — so the end picker gets one extra day of headroom.
		var _schedFpEnd = flatpickr('#ev-sched-end', Object.assign({}, _schedFpOpts, {
			maxDate: _evEndDay ? _evDayPlus(_evEndDay, 1) + 'T23:59' : undefined
		}));
		var _schedFpStart = flatpickr('#ev-sched-start', Object.assign({}, _schedFpOpts, {
			onChange: function(selectedDates, dateStr, fp) {
				if (!selectedDates[0] || !_schedFpEnd) return;
				// Auto-set end = start + 1hr (matches the sibling DOM change listener in revised.js).
				var t = new Date(selectedDates[0].getTime() + 60 * 60 * 1000);
				_schedFpEnd.setDate(t, false);
			}
		}));

		// Snap a Date up to the next 5-minute mark (e.g. 06:32 → 06:35).
		// Ceiling (not rounding) so the snapped date stays at-or-after minDate.
		function _snap5(d) {
			if (!d) return d;
			var ms = 5 * 60 * 1000;
			return new Date(Math.ceil(d.getTime() / ms) * ms);
		}

		// Sync picker display after the base open-modal functions assign .value directly,
		// and round any initial value to a 5-minute increment so the displayed time stays
		// aligned with the ±5 minute carat stepping.
		function _schedFpSyncFromValue() {
			var s = document.getElementById('ev-sched-start');
			var e = document.getElementById('ev-sched-end');
			if (s && s._flatpickr) {
				s._flatpickr.setDate(s.value || null, false);
				var sd = s._flatpickr.selectedDates[0];
				if (sd) s._flatpickr.setDate(_snap5(sd), false);
			}
			if (e && e._flatpickr) {
				e._flatpickr.setDate(e.value || null, false);
				var ed = e._flatpickr.selectedDates[0];
				if (ed) e._flatpickr.setDate(_snap5(ed), false);
			}
		}
		// Expose for any other open paths (e.g. evOpenFeastEditModal) that assign
		// startEl.value / endEl.value directly and need to re-sync the picker.
		window._schedFpSyncFromValue = _schedFpSyncFromValue;
		var _origOpenForFp     = window.evOpenScheduleModal;
		var _origEditOpenForFp = window.evOpenScheduleEditModal;
		window.evOpenScheduleModal = function() {
			if (_origOpenForFp) _origOpenForFp();
			_schedFpSyncFromValue();
		};
		window.evOpenScheduleEditModal = function(id, btn) {
			if (_origEditOpenForFp) _origEditOpenForFp(id, btn);
			_schedFpSyncFromValue();
		};
	}
})();
</script>
<style>
/* ===========================================   Schedule view toolbar (Board/List toggle, copy link)
   ================================================== */
.ev-grid-view-toolbar {
	display: flex;
	justify-content: flex-end;
	align-items: center;
	gap: 10px;
	margin-bottom: 14px;
}
.ev-grid-view-toggle {
	display: inline-flex; background: #fff; border: 1px solid var(--ork-input-border);
	border-radius: 999px; padding: 3px; gap: 2px;
	box-shadow: 0 1px 2px rgba(0,0,0,0.04);
}
.ev-grid-view-btn {
	background: transparent; border: none; padding: 6px 14px;
	font-size: 12px; font-weight: 600; color: #718096; cursor: pointer;
	border-radius: 999px; display: inline-flex; align-items: center; gap: 6px;
	transition: background .15s, color .15s;
}
.ev-grid-view-btn:hover { color: #2d3748; }
.ev-grid-view-btn.ev-grid-view-active {
	background: #2d3748; color: #fff; box-shadow: 0 1px 3px rgba(0,0,0,0.15);
}
.ev-grid-view-btn i { font-size: 11px; }

/* "Copy link" button — deep-links the current schedule view (stays visible on mobile) */
.ev-sched-copy-btn {
	background: #fff; border: 1px solid var(--ork-input-border); color: #718096;
	padding: 7px 14px; font-size: 12px; font-weight: 600; cursor: pointer;
	border-radius: 999px; display: inline-flex; align-items: center; gap: 6px;
	box-shadow: 0 1px 2px rgba(0,0,0,0.04); transition: background .15s, color .15s;
}
.ev-sched-copy-btn:hover { color: #2d3748; background: #f7fafc; }
.ev-sched-copy-btn i { font-size: 11px; }
html[data-theme="dark"] .ev-sched-copy-btn {
	background: var(--ork-bg-secondary); border-color: var(--ork-border); color: var(--ork-text-muted);
	box-shadow: 0 1px 2px rgba(0,0,0,0.35);
}
html[data-theme="dark"] .ev-sched-copy-btn:hover { color: var(--ork-text); background: var(--ork-bg); }

/* Dark mode toggle */
html[data-theme="dark"] .ev-grid-view-toggle {
	background: var(--ork-bg-secondary);
	border-color: var(--ork-border);
	box-shadow: 0 1px 2px rgba(0,0,0,0.35);
}
html[data-theme="dark"] .ev-grid-view-btn { color: var(--ork-text-muted); }
html[data-theme="dark"] .ev-grid-view-btn:hover { color: var(--ork-text); }
html[data-theme="dark"] .ev-grid-view-btn.ev-grid-view-active {
	background: #4299e1; color: #fff; box-shadow: 0 1px 3px rgba(0,0,0,0.45);
}

/* Schedule board: day-selector pills (built in evb-view.js only when >1 day) */
.ev-grid-day-pills {
	display:flex; flex-wrap:wrap; gap:6px; margin-bottom:16px;
}
.ev-grid-day-pill {
	background:#fff; border:1px solid var(--ork-input-border); border-radius:999px;
	padding:6px 14px; font-size:12px; font-weight:600; color:#4a5568;
	cursor:pointer; display:inline-flex; align-items:center; gap:6px;
	transition: background .15s, color .15s, border-color .15s;
}
.ev-grid-day-pill:hover { border-color:#a0aec0; color:#2d3748; }
.ev-grid-day-pill.ev-grid-day-pill-active {
	background:#2d3748; border-color:#2d3748; color:#fff;
	box-shadow:0 1px 3px rgba(0,0,0,0.15);
}
.ev-grid-day-pill-today {
	width:6px; height:6px; border-radius:50%; background:#e53e3e; display:inline-block;
}
.ev-grid-day-pill.ev-grid-day-pill-active .ev-grid-day-pill-today { background:#fff; }
html[data-theme="dark"] .ev-grid-day-pill {
	background:var(--ork-bg-secondary); border-color:var(--ork-border); color:var(--ork-text-muted);
}
html[data-theme="dark"] .ev-grid-day-pill:hover { color:var(--ork-text); border-color:var(--ork-text-muted); }
html[data-theme="dark"] .ev-grid-day-pill.ev-grid-day-pill-active {
	background:#4299e1; border-color:#4299e1; color:#fff; box-shadow:0 1px 3px rgba(0,0,0,0.45);
}

/* Auto-linked URLs in description fields. --ork-link is defined for both themes,
   so this needs no separate html[data-theme="dark"] rule. Pasted URLs run long,
   so allow them to break rather than forcing the table to scroll. */
.ev-sched-desc { overflow-wrap:anywhere; }
.ev-sched-desc a { color:var(--ork-link); text-decoration:underline; }
.ev-sched-desc a:hover { text-decoration:none; }
/* A feast editor's locked categories: the dark theme's selects otherwise look editable. */
html[data-theme="dark"] #ev-schedule-modal select:disabled { opacity:.6; cursor:not-allowed; }

@media (max-width: 700px) {
	/* Keep the toolbar (Board/List toggle, Copy link, Add Schedule Item) reachable;
	   phones get a one-day board (evb-view.js, event-board.css). */
	.ev-grid-view-toolbar       { justify-content:flex-start; flex-wrap:wrap; }
	.ev-grid-view-toolbar .ev-submit-btn { padding:9px 16px; min-height:40px; }
	.ev-sched-pill { padding:8px 12px; min-height:36px; }
}

/* ── Mobile: stacked-card layout for the forced schedule LIST view ── */
@media (max-width: 768px) {
	.ev-sched-table,
	.ev-sched-table tbody,
	.ev-sched-table tr,
	.ev-sched-table td { display:block; width:auto; }
	.ev-sched-table { table-layout:auto !important; }
	.ev-sched-table thead { display:none; }
	.ev-sched-table colgroup { display:none; }
	.ev-sched-table tr {
		display:flex; flex-wrap:wrap; align-items:center;
		padding:10px 12px; margin-bottom:12px; border-radius:8px;
		border:1px solid var(--ork-border, #e2e8f0);
		border-left:4px solid rgba(0,0,0,0.18);
		box-shadow:0 1px 3px rgba(0,0,0,0.08);
	}
	.ev-sched-table td {
		display:flex; justify-content:space-between; gap:10px;
		padding:3px 0; white-space:normal !important; text-align:left;
		flex:0 0 100%;
		/* !important to outrank html[data-theme="dark"] .ev-table td in revised.css,
		   which re-adds a bottom border. The card draws its own border, so the cells
		   must not: on the headline the cells sit side by side, and each one's border
		   painted a separate stub under the time, the title and the action buttons. */
		border:none !important;
	}
	/* A cell the row had no value for carries no text at all, so :empty drops the
	   whole line — label included — without disturbing the desktop table, which
	   needs every cell to keep its column. nth-of-type still counts hidden cells,
	   so the labels below stay attached to the right fields. */
	.ev-sched-table td:empty { display:none !important; }

	/* Card headline: "12:00pm – 6:00pm        Gate Opens  [edit] [delete]" */
	.ev-sched-table td:nth-of-type(1),
	.ev-sched-table td:nth-of-type(2) {
		flex:0 0 auto; padding:0; gap:5px; white-space:nowrap !important;
		font-weight:600; color:var(--ork-text-secondary, #4a5568);
	}
	.ev-sched-table td:nth-of-type(1) { order:1; }
	.ev-sched-table td:nth-of-type(2) { order:2; margin-left:5px; }
	.ev-sched-table td:nth-of-type(3) {
		order:3; flex:1 1 auto; justify-content:flex-end; gap:5px;
		padding:0 0 0 10px; font-weight:700; text-align:right;
	}
	/* The title cell pads itself with an empty span when an item has no secondary
	   category, to hold the desktop column. As a flex item it becomes a visible gap. */
	.ev-sched-table td:nth-of-type(3) span:empty { display:none !important; }
	.ev-sched-table td:nth-of-type(4) { order:5; }
	.ev-sched-table td:nth-of-type(5) { order:6; }
	.ev-sched-table td:nth-of-type(6) { order:7; }
	/* The merged headline speaks for itself — labels only on the rows below it. */
	.ev-sched-table td:nth-of-type(1)::before,
	.ev-sched-table td:nth-of-type(2)::before,
	.ev-sched-table td:nth-of-type(3)::before { content:none !important; }
	/* Dash only between two real clock times: a spanning slice renders its end as a
	   bare arrow ("12:00pm →") or its start as "(cont.)". */
	.ev-sched-table tr[data-seg="single"] td:nth-of-type(1)::after,
	.ev-sched-table tr[data-seg="last"]   td:nth-of-type(1)::after {
		content:"–"; font-weight:400;
		color:var(--ork-text-muted, #718096);
	}
	.ev-sched-table td::before {
		flex-shrink:0; font-size:10px; font-weight:700;
		letter-spacing:.04em; text-transform:uppercase;
		color:var(--ork-text-muted, #718096);
	}
	.ev-sched-table td:nth-of-type(1)::before { content:"Start"; }
	.ev-sched-table td:nth-of-type(2)::before { content:"End"; }
	.ev-sched-table td:nth-of-type(3)::before { content:"Title"; }
	.ev-sched-table td:nth-of-type(4)::before { content:"Location"; }
	.ev-sched-table td:nth-of-type(5)::before { content:"Lead(s)"; }
	.ev-sched-table td:nth-of-type(6)::before { content:"Description"; }
	/* Editors get the actions on the headline row rather than a row of their own. */
	.ev-sched-table td.ev-del-cell {
		order:4; flex:0 0 auto; width:auto;
		justify-content:flex-end; gap:2px; padding:0 0 0 4px;
	}
	.ev-sched-table td.ev-del-cell::before { content:none; }
	.ev-sched-table td.ev-del-cell .ev-edit-link,
	.ev-sched-table td.ev-del-cell .ev-del-link {
		min-width:36px; min-height:36px; display:inline-flex;
		align-items:center; justify-content:center;
	}
	html[data-theme="dark"] .ev-sched-table tr {
		border-color:var(--ork-border);
		border-left-color:rgba(255,255,255,0.22);
	}
	html[data-theme="dark"] .ev-sched-table td::before { color:var(--ork-text-muted); }
	html[data-theme="dark"] .ev-sched-table .ev-edit-link { color:#cbd5e0 !important; }

	/* Banner/image modal mobile fit */
	.ev-img-overlay { align-items:flex-start; overflow:auto; }
	.ev-img-modal {
		width:min(520px, 96vw); max-height:calc(100vh - 32px); max-height:calc(100dvh - 32px);
		overflow:auto; margin:16px 0;
	}
	.ev-banner-position-wrap { min-height:120px !important; }

	/* Attendance add-form responsive field widths */
	.ev-att-form #ev-PlayerName { width:100% !important; max-width:240px; }
	.ev-att-form #ev-ClassId { width:100% !important; max-width:160px; }
	.ev-att-form #ev-Credits { width:70px !important; }
}
</style>
<script>
// The Schedule tab's Board/List switch, deep links and board refresh live in evb-view.js.
// The parser and the board use the server's categories (tags, aliases, keywords).
if (window.EvBoardCore && window.EvBoardCore.setCategories && window.EvConfig && Array.isArray(EvConfig.scheduleCategories)) {
	EvBoardCore.setCategories(EvConfig.scheduleCategories);
}
if (window.EvBoardView) EvBoardView.init();
if (window.EvBoardImage) EvBoardImage.init();
if (window.EvBoardEdit) EvBoardEdit.init();
if (window.EvBoardBulk) EvBoardBulk.init();
</script>

<?php endif; /* DraftBlocked */ ?>
