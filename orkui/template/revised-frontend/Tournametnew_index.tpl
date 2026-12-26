<?php
// ---- Normalize controller data into clean local variables ----
$tournament        = $tournament        ?? [];
$brackets          = $brackets          ?? [];
$bracketData       = $bracket_data      ?? [];
$standingsData     = $standings_data    ?? [];
$placementsData    = $placements_data   ?? [];
$totalBrackets     = (int)($TotalBrackets     ?? 0);
$totalParticipants = (int)($TotalParticipants ?? 0);
$totalMatches      = (int)($TotalMatches      ?? 0);
$canManage         = !empty($CanManageTournament);
$loggedIn          = !empty($LoggedIn);
$canManageReeves   = !empty($CanManageReeves);
$isOrganizerReeve  = !empty($IsOrganizerReeve);
$isBracketRunner   = !empty($IsBracketRunner);
$hasActiveBracket  = !empty($HasActiveBracket);
$isSpectator       = !empty($Spectator);
$reeves            = $Reeves ?? [];
// Current logged-in user's MundaneId (recommendation "recommended by" + reeve self-exclusion)
$tCurrentUserId    = isset($this->__session->user_id) ? (int)$this->__session->user_id : 0;
// Staff who may issue award recommendations from the standings table
$canRecommend      = !empty($CanRecommend);
// Staff who may record match results + enter points scores. Bracket runners exist
// specifically to record results, so they must reach the Record Result modal DOM +
// the points-grid edit controls.
$canRecordResult   = !empty($CanRecordResult);
// Role display labels for reeve badges
$reeveRoleLabels   = ['organizer' => 'Organizer', 'bracket_runner' => 'Bracket Runner'];

$tid          = (int)($tournament['TournamentId']          ?? 0);
$tName        = $tournament['Name']                        ?? 'Tournament';
$tDescription = trim($tournament['Description']            ?? '');
$tUrl         = trim($tournament['Url']                    ?? '');
// Only ever render the Url as a link when it is an http(s) URL. Anything else
// (javascript:, data:, vbscript:, relative, empty) is treated as non-linkable
// to prevent stored-XSS via the href. $tUrlIsLink gates the <a>; callers that
// still want to show the raw text can use htmlspecialchars($tUrl) directly.
$tUrlIsLink   = ($tUrl !== '' && preg_match('~^https?://~i', $tUrl) === 1);
$tDate        = $tournament['DateTime']                    ?? '';
$tKingdomId   = (int)($tournament['KingdomId']             ?? 0);
// Effective player-search kingdom: tournament > park > event kingdom (controller-resolved)
$tSearchKingdomId = (int)($SearchKingdomId                 ?? 0);
$tKingdomName = $tournament['KingdomName']                 ?? '';
$tParkId      = (int)($tournament['ParkId']                ?? 0);
$tParkName    = $tournament['ParkName']                    ?? '';
$tEventName   = $tournament['EventName']                   ?? '';
$tECDId       = (int)($tournament['EventCalendarDetailId'] ?? 0);
$tEventId     = (int)($tournament['EventId']               ?? 0);
$tEventLabel  = $tournament_event_label ?? '';
$standingsPoints = $standings_points ?? [5,4,3,2,1,0,0,0];

$displayDate   = ($tDate && substr($tDate, 0, 10) !== '0000-00-00')
	? date('F j, Y', strtotime($tDate))
	: 'Date TBD';
$shortDate     = ($tDate && substr($tDate, 0, 10) !== '0000-00-00')
	? date('M j, Y', strtotime($tDate))
	: '—';

if (!function_exists('tnParticipantPills')) {
	function tnParticipantPills(array $p): string {
		$html = '';
		if (($p['WarriorCount'] ?? 0) > 0) {
			$wc = min((int)$p['WarriorCount'], 10);
			$html .= '<span class="tn-pill tn-pill-warrior" data-tip="Order of the Warrior x' . (int)$p['WarriorCount'] . '">' . $wc . '</span>';
		}
		if (!empty($p['IsWarlord']))
			$html .= '<span class="tn-pill tn-pill-warlord" data-tip="Warlord">W</span>';
		if (!empty($p['IsKnightSword']))
			$html .= '<span class="tn-pill tn-pill-knight" data-tip="Knight of the Sword">K</span>';
		return $html ? '<span style="display:inline-flex;gap:3px;margin-left:4px;vertical-align:middle">' . $html . '</span>' : '';
	}
}
if (!function_exists('tnPidShield')) {
	// Stable per-person player number, rendered as a distinctive shield badge.
	function tnPidShield($n): string {
		$n = (int)$n;
		if ($n <= 0) return '';
		return '<span class="tn-pid" data-tip="Player #' . $n . ' — same number across every bracket">' . $n . '</span>';
	}
}
if (!function_exists('tnMatchWinnerSide')) {
	// PHP twin of the JS tnWinnerSide(): 1 | 2 | 0. Mirrors TournamentReport::ResolveWinnerId —
	// "N-forfeits"/"N-is-disqualified"/"N-is-bye" name the losing side; legacy 'forfeit'/'disqualified' = P2 wins.
	function tnMatchWinnerSide($result): int {
		switch ((string)$result) {
			case '1-wins': case '2-forfeits': case '2-is-disqualified': case '2-is-bye':
				return 1;
			case '2-wins': case 'forfeit': case 'disqualified':
			case '1-forfeits': case '1-is-disqualified': case '1-is-bye':
				return 2;
			default:
				return 0;
		}
	}
}
if (!function_exists('tnRoundName')) {
	// One vocabulary for rounds on every surface (bracket columns, Next Up, Match
	// Results). $maxBySide = deepest round per bracket side. Twin of JS tnRoundName().
	function tnRoundName(string $method, string $side, int $round, array $maxBySide, bool $short = false): string {
		$side = $side !== '' ? $side : 'winners';
		if ($method !== 'single' && $method !== 'double') return 'Round ' . $round;
		if ($side === 'grand-final') return $round > 1 ? 'Grand Final rematch' : 'Grand Final';
		if ($side === 'tiebreaker-3rd') return '3rd Place match';
		$max = (int)($maxBySide[$side] ?? $round);
		if ($side === 'losers') {
			$n = $round === $max ? 'Final' : 'Round ' . $round;
			return $short ? $n : 'Second Chance ' . $n;
		}
		$n = $round === $max ? 'Final' : ($round === $max - 1 ? 'Semifinal' : ($round === $max - 2 ? 'Quarterfinal' : 'Round ' . $round));
		return ($method === 'double' && !$short) ? 'Winners ' . $n : $n;
	}
	function tnMaxRoundBySide(array $mList): array {
		$mx = [];
		foreach ($mList as $m) { $sd = (string)($m['BracketSide'] ?? '') ?: 'winners'; $mx[$sd] = max($mx[$sd] ?? 0, (int)($m['Round'] ?? 0)); }
		return $mx;
	}
}
if (!function_exists('tnRosterBtnHtml')) {
	function tnRosterBtnHtml(int $n, bool $open): string {
		return '<i class="fas fa-chevron-' . ($open ? 'down' : 'right') . '" aria-hidden="true"></i> <i class="fas fa-users" aria-hidden="true"></i> ' . $n . ' member' . ($n === 1 ? '' : 's');
	}
}
if (!function_exists('tnMatchCounts')) {
	// The one definition of "matches" used everywhere on this page (hero, Brackets
	// menu, Run view): the server's per-row Counts flag (GetMatches). Byes, void rows,
	// round-robin bye rows and the bye seat of an unpaired Swiss round are 0;
	// elimination matches still waiting for a fighter and every recorded ironman
	// fight are 1. Done = Counts and decided. Twin of the JS tnMatchCounts().
	function tnMatchCounts(array $mList): array {
		$total = 0; $done = 0;
		foreach ($mList as $m) {
			if (empty($m['Counts'])) continue;
			$total++;
			if ((string)($m['Result'] ?? '') !== '') $done++;
		}
		return ['total' => $total, 'done' => $done];
	}
	// Nothing left to fight in a drawn bracket: no counted match without a result and no
	// recordable (two fighters, not void) match. An all-void round robin qualifies.
	// Twin of the JS tnNothingToFight().
	function tnNothingToFight(array $mList): bool {
		foreach ($mList as $m) {
			if ((string)($m['Result'] ?? '') !== '') continue;
			if (!empty($m['Counts'])) return false;
			if (empty($m['Voided']) && (int)($m['Participant1Id'] ?? 0) > 0 && (int)($m['Participant2Id'] ?? 0) > 0) return false;
		}
		return true;
	}
}
if (!function_exists('tnOrdinal')) {
	function tnOrdinal(int $n): string {
		$v = abs($n) % 100;
		if ($v >= 11 && $v <= 13) return $n . 'th';
		return $n . (['th','st','nd','rd'][$v % 10] ?? 'th');
	}
}

// Style label map for display
$styleLabelMap = [
	'Single Sword'    => 'Single Sword',
	'Florentine'      => 'Florentine',
	'Sword and Shield'=> 'Sword & Shield',
	'Great Weapon'    => 'Great Weapon',
	'Missile'         => 'Missile',
	'Other'           => 'Other',
	'Open Weapons'    => 'Open Weapons',
	'Jugging'         => 'Jugging',
	'Battlegame'      => 'Battlegame',
	'Quest'           => 'Quest',
];
$methodLabelMap = [
	'single'      => 'Single Elimination',
	'double'      => 'Double Elimination',
	'swiss'       => 'Swiss',
	'round-robin' => 'Round Robin',
	'ironman'     => 'Ironman',
	'points'      => 'Points',
];
// Two "Single Sword" chips differ by format.
$methodShortMap = ['single' => 'Single elim', 'double' => 'Double elim', 'swiss' => 'Swiss', 'round-robin' => 'Round robin', 'ironman' => 'Ironman', 'points' => 'Points'];

// Every bracket gets a stable display number (its position in the list) and
// markers (Teams, Quick, Draft) so same-named brackets stay distinguishable everywhere.
$bracketNum = [];
foreach ($brackets as $__i => $__b) { $bracketNum[(int)$__b['BracketId']] = $__i + 1; }
if (!function_exists('tnBracketMarkers')) {
	function tnBracketMarkers(array $b): array {
		$m = [];
		if (($b['Participants'] ?? 'individual') === 'team') $m[] = 'Teams';
		if ((int)($b['DrawSize'] ?? 0) > 0) {
			$m[] = 'Quick';
			if (in_array($b['Status'] ?? '', ['setup', ''], true)) $m[] = 'Draft';
		}
		return $m;
	}
	function tnBracketMarkersHtml(array $b): string {
		$h = '';
		foreach (tnBracketMarkers($b) as $mk) $h .= ' <span class="tn-tag tn-tag-' . strtolower($mk) . '">' . $mk . '</span>';
		return $h;
	}
	function tnBracketNumHtml(int $n): string {
		return $n > 0 ? '<span class="tn-bnum" aria-label="Bracket ' . $n . '">' . $n . '</span>' : '';
	}
}

// Unique styles across all brackets for hero badges
$heroStyles = [];
foreach ($brackets as $b) {
	$heroStyles[$b['Style']] = true;
}
$heroStyles = array_keys($heroStyles);
// Hero counts: fighters and teams separately, matches by tnMatchCounts().
$totalMatches = 0; $tnTeamCount = 0;
foreach ($bracketData as $__bd) {
	if (($__bd['Bracket']['Method'] ?? '') === 'ironman') {
		foreach (($__bd['Matches'] ?? []) as $__m) { if (!empty($__m['Result']) && empty($__m['Voided'])) $totalMatches++; }
	} else {
		$totalMatches += tnMatchCounts($__bd['Matches'] ?? [])['total'];
	}
}
foreach (($registered_teams ?? []) as $__t) { $tnTeamCount++; }
// The playtest warning is for tournaments being run now: not for old records (more
// than two weeks past) or ones whose every bracket is already finished.
$tnAllDone = !empty($brackets);
foreach ($brackets as $__b) { if (!in_array($__b['Status'] ?? '', ['complete', 'finalized'], true)) { $tnAllDone = false; break; } }
$tnPastDate = ($tDate && substr($tDate, 0, 10) !== '0000-00-00' && strtotime($tDate) < strtotime('-14 days'));
$tnShowPlaytest = !$tnAllDone && !$tnPastDate;

// Refresh after a result (tnRefreshBracketCard): only the counts and the cards asked for,
// not the whole page.
if (isset($_GET['cards'])) {
	$cardsOnly = array_map('intval', explode(',', (string)$_GET['cards']));
	while (ob_get_level() > 0) ob_end_clean();
	header('Cache-Control: no-store');
	include __DIR__ . '/tournament/statline.tpl';
	include __DIR__ . '/tournament/bracket_cards.tpl';
	exit;
}
?>

<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/ork-datatables.css?v=<?= filemtime(__DIR__ . '/style/ork-datatables.css') ?>">

<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/tournament.css?v=<?= filemtime(__DIR__ . '/style/tournament.css') ?>">

<!-- =============================================
     ZONE 1: Hero
     ============================================= -->
<div id="tn-root">

<?php if ($isSpectator): ?>
<!-- Spectator Mode banner (Feature 1) — auto-updates via /version poll loop -->
<div class="tn-spectator-bar" id="tn-spectator-bar">
	<span class="tn-spectator-msg">
		<span class="tn-spectator-dot" aria-hidden="true"></span>
		<strong>Spectator Mode</strong> — Live updates
		<span class="tn-spectator-sync" id="tn-spectator-sync" role="status" aria-live="polite"></span>
	</span>
	<button type="button" class="tn-spectator-dismiss" id="tn-spectator-dismiss" data-tip="Hide this bar (updates keep running)" aria-label="Hide spectator bar">
		<i class="fas fa-times"></i>
	</button>
</div>
<?php endif; ?>

<!-- Focus-mode slim bar (hidden unless focus mode active) -->
<div class="tn-focus-bar">
	<div class="tn-focus-bar-title"><i class="fas fa-trophy"></i><?= htmlspecialchars($tName) ?></div>
	<?php if ($tnShowPlaytest): ?><span class="tn-focus-playtest" data-tip="Tournaments are in open playtesting. Keep a paper backup."><i class="fas fa-flask" aria-hidden="true"></i> Playtest</span><?php endif; ?>
	<button class="tn-focus-exit" onclick="tnToggleFocus()"><i class="fas fa-compress"></i> Exit focus</button>
</div>

<?php
/* ==== Visual identity (K): host heraldry in the hero, like Kingdom/Park profiles.
   The host park's uploaded heraldry if park-hosted, else the kingdom's; the trophy
   stays when neither has one. Same URL pattern as the profile pages' park/kingdom
   tiles (HTTP_*_HERALDRY + Common::resolve_image_ext). ==== */
$tnHeraldryUrl = ''; $tnHeraldryAlt = '';
if ($tParkId > 0) {
	$__hf = Common::resolve_image_ext(DIR_PARK_HERALDRY, sprintf('%05d', $tParkId));
	if (file_exists(DIR_PARK_HERALDRY . $__hf)) { $tnHeraldryUrl = HTTP_PARK_HERALDRY . $__hf; $tnHeraldryAlt = $tParkName; }
}
if ($tnHeraldryUrl === '' && $tKingdomId > 0) {
	$__hf = Common::resolve_image_ext(DIR_KINGDOM_HERALDRY, sprintf('%04d', $tKingdomId));
	if (file_exists(DIR_KINGDOM_HERALDRY . $__hf)) { $tnHeraldryUrl = HTTP_KINGDOM_HERALDRY . $__hf; $tnHeraldryAlt = $tKingdomName; }
}
?>
<div class="tn-hero<?= $tnHeraldryUrl !== '' ? ' tn-hero-heraldry' : '' ?>">
	<?php if ($tnHeraldryUrl !== ''): ?><div class="tn-hero-bg" style="background-image:url('<?= htmlspecialchars($tnHeraldryUrl, ENT_QUOTES) ?>')" aria-hidden="true"></div><?php endif; ?>
	<div class="tn-hero-content">
		<?php if ($tnHeraldryUrl !== ''): ?>
		<div class="tn-hero-heraldry-wrap">
			<img class="tn-hero-heraldry-img" src="<?= htmlspecialchars($tnHeraldryUrl, ENT_QUOTES) ?>" alt="Heraldry of <?= htmlspecialchars($tnHeraldryAlt, ENT_QUOTES) ?>" crossorigin="anonymous"
			     onload="typeof knApplyHeroColor==='function'&&knApplyHeroColor(this)">
		</div>
		<?php else: ?>
		<!-- Trophy icon (no host heraldry uploaded) -->
		<div class="tn-hero-icon">
			<i class="fas fa-trophy" style="color:#f6e05e"></i>
		</div>
		<?php endif; ?>

		<!-- Name / breadcrumb / badges -->
		<div class="tn-hero-center">
			<div class="tn-breadcrumb">
				<?php if ($tKingdomId > 0): ?>
					<a href="<?= UIR ?>Kingdom/index/<?= $tKingdomId ?>"><i class="fas fa-crown" style="font-size:12px"></i> <?= htmlspecialchars($tKingdomName) ?></a>
					<span>/</span>
				<?php endif; ?>
				<?php if ($tParkId > 0): ?>
					<a href="<?= UIR ?>Park/index/<?= $tParkId ?>"><?= htmlspecialchars($tParkName) ?></a>
					<span>/</span>
				<?php endif; ?>
				<?php if (!empty($tEventName)): ?>
					<span><?= htmlspecialchars($tEventName) ?></span>
					<span>/</span>
				<?php endif; ?>
				<span style="color:rgba(255,255,255,0.5)">Tournament</span>
			</div>

			<h1><?= htmlspecialchars($tName) ?></h1>

			<div class="tn-hero-badges">
				<span class="tn-badge tn-badge-date">
					<i class="fas fa-calendar-alt"></i> <?= htmlspecialchars($shortDate) ?>
				</span>
				<?php foreach ($heroStyles as $style): ?>
					<span class="tn-badge tn-badge-style"><?= htmlspecialchars($styleLabelMap[$style] ?? $style) ?></span>
				<?php endforeach; ?>
				<?php if (!empty($tEventName)): ?>
					<span class="tn-badge tn-badge-event"><i class="fas fa-flag"></i> <?= htmlspecialchars($tEventName) ?></span>
				<?php endif; ?>
			</div>
		</div>

		<!-- Action buttons -->
		<?php if ($canManage): ?>
		<div class="tn-hero-right">
			<div class="tn-hero-actions">
				<button class="tn-btn tn-btn-outline" style="color:#fff;border-color:rgba(255,255,255,0.4)" onclick="tnOpenEditTournamentModal()">
					<i class="fas fa-pencil-alt"></i> Edit
				</button>
				<button class="tn-btn tn-btn-outline" style="color:#fff;border-color:rgba(255,255,255,0.4)" onclick="tnOpenAddBracketModal()">
					<i class="fas fa-plus"></i> Add Bracket
				</button>
				<button class="tn-btn tn-btn-outline" style="color:#fff;border-color:rgba(255,255,255,0.4)" onclick="TnQuickBracket.openModal()" data-tip="Empty single or double elimination draw: type names into the seats and start">
					<i class="fas fa-bolt"></i> Quick Bracket
				</button>
			</div>
		</div>
		<?php endif; ?>
	</div>
</div>

<!-- =============================================
     Playtest warning
     ============================================= -->
<?php if ($tnShowPlaytest): ?>
<div class="ork-playtest-note tn-playtest-compact" id="tn-playtest-compact" role="note">
	<i class="fas fa-flask tn-playtest-warn-icon" aria-hidden="true"></i>
	<div class="tn-playtest-warn-text">
		<strong>Open playtest: keep a paper backup.</strong>
		<details class="tn-playtest-more"><summary>Why?</summary>
		Results may not record as expected, standings may not calculate properly, and bugs may affect your brackets or data. Report problems on the <a href="https://discord.gg/YTS82nxnsh" target="_blank" rel="noopener">Amtgard ORK Discord</a>.
		</details>
	</div>
	<button type="button" class="tn-playtest-x" aria-label="Hide for this session" data-tip="Hide for this session" data-tip-right onclick="tnHidePlaytestNote()"><i class="fas fa-times"></i></button>
</div>
<script>
function tnHidePlaytestNote() { try { sessionStorage.setItem('tnPlaytestHidden', '1'); } catch (e) {} var el = document.getElementById('tn-playtest-compact'); if (el) el.hidden = true; }
(function() { try { if (sessionStorage.getItem('tnPlaytestHidden') === '1') document.getElementById('tn-playtest-compact').hidden = true; } catch (e) {} })();
</script>
<?php endif; ?>

<!-- =============================================
     ZONE 2: Stats Row
     ============================================= -->
<?php include __DIR__ . '/tournament/statline.tpl'; ?>

<!-- =============================================
     ZONE 3: Sidebar + Main
     ============================================= -->
<?php
// First-run checklist (add a bracket -> register fighters -> start), shown to
// managers until any bracket has started. Only the current step's button is primary.
$anyStarted = false;
foreach ($brackets as $__b) { if (!in_array($__b['Status'] ?? '', ['setup', ''], true)) { $anyStarted = true; break; } }
$anyEntrants = $totalParticipants > 0;
foreach ($bracketData as $__bd) { if (!empty($__bd['Participants'])) { $anyEntrants = true; break; } }
$showFirstRun = $canManage && !$anyStarted;
$firstRunStep = $totalBrackets === 0 ? 1 : (!$anyEntrants ? 2 : 3);
if (!function_exists('tnFirstRunHtml')) {
	function tnFirstRunHtml(int $step, int $totalBrackets): string {
		$cls = function ($n) use ($step) { return $n < $step ? 'tn-step-done' : ($n === $step ? 'tn-step-now' : 'tn-step-later'); };
		$btn = function ($n) use ($step) { return $n === $step ? 'tn-btn tn-btn-primary tn-btn-sm' : 'tn-btn tn-btn-outline tn-btn-sm'; };
		$mark = function ($n) use ($step) { return $n < $step ? '<i class="fas fa-check" aria-hidden="true"></i>' : (string)$n; };
		$h  = '<section class="tn-firstrun" aria-label="Getting started">';
		$h .= '<h2 class="tn-firstrun-title">Get this tournament running</h2><ol class="tn-steps">';
		$h .= '<li class="' . $cls(1) . '"><span class="tn-step-n">' . $mark(1) . '</span><div class="tn-step-body"><strong>Add a bracket</strong><span>Pick a weapon style and format. Quick Bracket makes an empty seeded draw you fill in by typing names.</span>'
			. '<div class="tn-step-actions"><button type="button" class="' . $btn(1) . '" onclick="tnOpenAddBracketModal()"><i class="fas fa-plus"></i> Add bracket</button>'
			. '<button type="button" class="tn-btn tn-btn-outline tn-btn-sm" onclick="TnQuickBracket.openModal()"><i class="fas fa-bolt"></i> Quick Bracket</button></div></div></li>';
		$h .= '<li class="' . $cls(2) . '"><span class="tn-step-n">' . $mark(2) . '</span><div class="tn-step-body"><strong>Register fighters</strong><span>Add people to the tournament roster, then assign them to brackets.</span>'
			. '<div class="tn-step-actions"><button type="button" class="' . $btn(2) . '" onclick="tnActivateTab(\'participants\');tnOpenRegisterModal()"><i class="fas fa-user-plus"></i> Register a fighter</button></div></div></li>';
		$h .= '<li class="' . $cls(3) . '"><span class="tn-step-n">' . $mark(3) . '</span><div class="tn-step-body"><strong>Start a bracket</strong><span>Generate the draw on the Brackets tab. After that, results are recorded here on Run Tournament.</span>'
			. '<div class="tn-step-actions"><button type="button" class="' . $btn(3) . '" onclick="tnActivateTab(\'brackets\')"' . ($totalBrackets === 0 ? ' disabled data-tip="Add a bracket first"' : '') . '><i class="fas fa-play"></i> Go to brackets</button></div></div></li>';
		$h .= '</ol></section>';
		return $h;
	}
}
?>
<div class="tn-layout">

	<!-- ---- Sidebar ---- -->
	<aside class="tn-sidebar">

		<!-- Tournament details -->
		<div class="tn-card">
			<h2><i class="fas fa-info-circle" aria-hidden="true"></i> Details</h2>
			<div class="tn-detail-row">
				<span class="tn-detail-icon"><i class="fas fa-calendar-alt"></i></span>
				<span class="tn-detail-text"><?= htmlspecialchars($displayDate) ?></span>
			</div>
			<?php if ($tParkId > 0): ?>
			<div class="tn-detail-row">
				<span class="tn-detail-icon"><i class="fas fa-map-marker-alt"></i></span>
				<span class="tn-detail-text"><a href="<?= UIR ?>Park/index/<?= $tParkId ?>"><?= htmlspecialchars($tParkName) ?></a></span>
			</div>
			<?php endif; ?>
			<?php if ($tKingdomId > 0): ?>
			<div class="tn-detail-row">
				<span class="tn-detail-icon"><i class="fas fa-crown"></i></span>
				<span class="tn-detail-text"><a href="<?= UIR ?>Kingdom/index/<?= $tKingdomId ?>"><?= htmlspecialchars($tKingdomName) ?></a></span>
			</div>
			<?php endif; ?>
			<?php if (!empty($tEventName)): ?>
			<div class="tn-detail-row">
				<span class="tn-detail-icon"><i class="fas fa-flag"></i></span>
				<span class="tn-detail-text"><?php if ($tEventId > 0 && $tECDId > 0): ?><a href="<?= UIR ?>Event/detail/<?= $tEventId ?>/<?= $tECDId ?>"><?= htmlspecialchars($tEventName) ?></a><?php else: ?><?= htmlspecialchars($tEventName) ?><?php endif; ?></span>
			</div>
			<?php endif; ?>
			<?php if (!empty($tUrl)): ?>
			<div class="tn-detail-row">
				<span class="tn-detail-icon"><i class="fas fa-globe"></i></span>
				<span class="tn-detail-text"><?php if ($tUrlIsLink): ?><a href="<?= htmlspecialchars($tUrl) ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars($tUrl) ?></a><?php else: ?><?= htmlspecialchars($tUrl) ?><?php endif; ?></span>
			</div>
			<?php endif; ?>
		</div>

		<!-- Bracket summary -->
		<?php if ($totalBrackets > 0): ?>
		<div class="tn-card">
			<h2><i class="fas fa-sitemap" aria-hidden="true"></i> Brackets</h2>
			<ul class="tn-participant-list">
				<?php foreach ($brackets as $i => $b): ?>
				<li style="cursor:pointer" role="button" tabindex="0" data-tn-keyclick onclick="tnActivateTab('brackets');tnScrollToBracket(<?= (int)$b['BracketId'] ?>)">
					<span class="tn-participant-seed"><?= $i + 1 ?></span>
					<span>
						<strong><?= htmlspecialchars($styleLabelMap[$b['Style']] ?? $b['Style']) ?><?= trim($b['StyleNote'] ?? '') !== '' ? ' (' . htmlspecialchars(trim($b['StyleNote'])) . ')' : '' ?></strong>
						<span class="tn-sidebar-method"><?= htmlspecialchars($methodLabelMap[$b['Method']] ?? $b['Method']) ?></span><?= tnBracketMarkersHtml($b) ?>
					</span>
				</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php endif; ?>

	</aside>

	<!-- ---- Main Tabbed Content ---- -->
	<div class="tn-main">
		<div class="tn-tabs">

			<ul class="tn-tab-nav" id="tn-tab-nav" role="tablist" aria-label="Tournament sections">
				<li data-tntab="about" class="tn-tab-active" role="tab" id="tn-tabhdr-about" aria-selected="true" aria-controls="tn-tab-about" tabindex="0" onclick="tnActivateTab('about')">
					<i class="fas fa-info-circle"></i> About
				</li>
				<li data-tntab="brackets" role="tab" id="tn-tabhdr-brackets" aria-selected="false" aria-controls="tn-tab-brackets" tabindex="-1" onclick="tnActivateTab('brackets')">
					<i class="fas fa-sitemap"></i> Brackets
					<span class="tn-tab-count">(<?= $totalBrackets ?>)</span>
				</li>
				<li data-tntab="participants" role="tab" id="tn-tabhdr-participants" aria-selected="false" aria-controls="tn-tab-participants" tabindex="-1" onclick="tnActivateTab('participants')">
					<i class="fas fa-users"></i> Participants
					<span class="tn-tab-count">(<?= $totalParticipants ?>)</span>
				</li>
				<li data-tntab="bracketviz" role="tab" id="tn-tabhdr-bracketviz" aria-selected="false" aria-controls="tn-tab-bracketviz" tabindex="-1" onclick="tnActivateTab('bracketviz')">
					<i class="fas fa-project-diagram"></i> <?= $canRecordResult ? 'Run Tournament' : 'Matches' ?>
				</li>
				<li class="tn-focus-toggle" role="button" tabindex="0" data-tn-keyclick onclick="tnToggleFocus()" data-tip="Hide everything but the bracket">
					<i class="fas fa-expand"></i> Focus
				</li>
				<li data-tntab="standings" role="tab" id="tn-tabhdr-standings" aria-selected="false" aria-controls="tn-tab-standings" tabindex="-1" onclick="tnActivateTab('standings')">
					<i class="fas fa-medal"></i> Standings
				</li>
			</ul>

			<!-- About Tab -->
			<div class="tn-tab-panel" id="tn-tab-about" role="tabpanel" aria-labelledby="tn-tabhdr-about" tabindex="0">
				<?= $showFirstRun ? tnFirstRunHtml($firstRunStep, $totalBrackets) : '' ?>
				<?php if (!empty($tDescription)): ?>
				<div class="tn-desc" style="font-size:14px;line-height:1.6;margin-bottom:14px">
					<?= nl2br(htmlspecialchars($tDescription)) ?>
				</div>
				<?php else: ?>
				<div class="tn-empty">No description provided.</div>
				<?php endif; ?>

				<?php if ($tUrlIsLink): ?>
				<div style="margin-top:12px">
					<a href="<?= htmlspecialchars($tUrl) ?>" target="_blank" rel="noopener noreferrer" class="tn-btn tn-btn-outline tn-btn-sm">
						<i class="fas fa-external-link-alt"></i> Tournament Website
					</a>
				</div>
				<?php elseif (!empty($tUrl)): ?>
				<div class="tn-muted" style="margin-top:12px;font-size:13px">
					<i class="fas fa-globe"></i> <?= htmlspecialchars($tUrl) ?>
				</div>
				<?php endif; ?>

				<?php if ($canManageReeves): ?>
				<!-- Tournament Reeves panel (Feature 2) -->
				<div class="tn-reeves-card" id="tn-reeves-card">
					<div class="tn-reeves-head">
						<h2 class="tn-reeves-title"><i class="fas fa-user-shield" aria-hidden="true"></i> Tournament Reeves</h2>
						<button type="button" class="tn-btn tn-btn-primary tn-btn-sm" id="tn-reeve-add-btn">
							<i class="fas fa-plus"></i> Add Reeve
						</button>
					</div>
					<p class="tn-reeves-sub">Reeves help run this tournament. <strong>Organizers</strong> can do everything you can; <strong>Bracket Runners</strong> can only record match results.</p>
					<ul class="tn-reeves-list" id="tn-reeves-list">
						<?php if (empty($reeves)): ?>
						<li class="tn-reeves-empty" id="tn-reeves-empty">No reeves assigned yet.</li>
						<?php else: foreach ($reeves as $_rv): ?>
						<?php $_rvRole = $_rv['Role'] ?? 'bracket_runner'; ?>
						<li class="tn-reeve-row" data-mundane-id="<?= (int)$_rv['MundaneId'] ?>">
							<span class="tn-reeve-persona"><a href="<?= UIR ?>Player/profile/<?= (int)$_rv['MundaneId'] ?>"><?= htmlspecialchars($_rv['Persona'] ?? ('#' . (int)$_rv['MundaneId'])) ?></a></span>
							<span class="tn-reeve-badge tn-reeve-badge-<?= htmlspecialchars($_rvRole) ?>"><?= htmlspecialchars($reeveRoleLabels[$_rvRole] ?? $_rvRole) ?></span>
							<button type="button" class="tn-reeve-remove" data-mundane-id="<?= (int)$_rv['MundaneId'] ?>" data-persona="<?= htmlspecialchars($_rv['Persona'] ?? '') ?>" data-tip="Remove reeve" aria-label="Remove reeve <?= htmlspecialchars($_rv['Persona'] ?? '') ?>"><i class="fas fa-times"></i></button>
						</li>
						<?php endforeach; endif; ?>
					</ul>
				</div>
				<?php endif; ?>
			</div>

			<!-- Brackets Tab -->
			<div class="tn-tab-panel" id="tn-tab-brackets" role="tabpanel" aria-labelledby="tn-tabhdr-brackets" tabindex="0" style="display:none">
				<?php if ($totalBrackets > 1): ?>
				<!-- Add Bracket / Quick Bracket live in the page header above (one place each). -->
				<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;gap:10px">
					<button class="tn-btn tn-btn-ghost tn-btn-sm" onclick="tnToggleAllBrackets()" id="tn-toggle-all-btn">
						<i class="fas fa-compress-arrows-alt"></i> <span>Collapse All</span>
					</button>
				</div>
				<?php endif; ?>

				<?php if ($totalBrackets === 0): ?>
				<div class="tn-empty">No brackets yet.<?= $canManage ? ' Use Add Bracket or Quick Bracket at the top of the page to create one.' : '' ?></div>
				<?php else: ?>
					<?php include __DIR__ . '/tournament/bracket_cards.tpl'; ?>
				<?php endif; ?>
			</div>

			<!-- Participants Tab -->
			<div class="tn-tab-panel" id="tn-tab-participants" role="tabpanel" aria-labelledby="tn-tabhdr-participants" tabindex="0" style="display:none">
				<div class="tn-roster-bar tn-roster-bar-split">
					<div class="tn-subtabs" role="tablist" aria-label="Participant type" onkeydown="tnParticipantsSubtabKey(event)">
						<button type="button" class="tn-subtab tn-subtab-active" id="tn-subtab-individuals" role="tab" aria-selected="true" aria-controls="tn-subpanel-individuals" tabindex="0" onclick="tnParticipantsSubtab('individuals')">Individuals</button>
						<button type="button" class="tn-subtab" id="tn-subtab-teams" role="tab" aria-selected="false" aria-controls="tn-subpanel-teams" tabindex="-1" onclick="tnParticipantsSubtab('teams')">Teams</button>
					</div>
<?php if ($canManage): ?>
					<div class="tn-roster-actions">
						<button class="tn-btn tn-btn-primary" id="tn-roster-action-individuals" onclick="tnOpenRegisterModal()"><i class="fas fa-user-plus"></i> Register Participant</button>
						<button class="tn-btn tn-btn-primary" id="tn-roster-action-teams" style="display:none" onclick="tnOpenCreateTeamModal()"><i class="fas fa-users"></i> Create Team</button>
					</div>
<?php endif; ?>
				</div>
				<div id="tn-subpanel-individuals" role="tabpanel" aria-labelledby="tn-subtab-individuals" tabindex="0">
				<div id="tn-roster-table-wrap">
<?php if (empty($registrants)): ?>
					<div class="tn-empty">No participants registered yet.</div>
<?php else: ?>
					<table class="tn-table tn-cardtable" id="tn-roster-table">
						<thead>
							<tr>
								<th>Name</th>
								<th>Park</th>
								<th><span data-tip="Orders of the Warrior (number), Warlord (W), Knight of the Sword (K)">Awards</span></th>
								<th>Brackets</th>
<?php if ($canManage): ?>								<th class="no-export">Actions</th>
<?php endif; ?>							</tr>
						</thead>
						<tbody>
<?php foreach ($registrants as $_r): ?>
<?php
	// One Name column: the bracket name leads; the linked persona is a sub-line only
	// when it differs; unlinked names say so. Mirrors tnRenderRoster().
	$_withdrawn = (($_r['Status'] ?? '') === 'withdrawn');
	$_pnum      = (int)($_r['ParticipantNumber'] ?? 0);
	$_mid       = (int)($_r['MundaneId'] ?? 0);
	$_alias     = trim((string)($_r['Alias'] ?? ''));
	$_persona   = trim((string)($_r['Persona'] ?? ''));
	$_lead      = $_alias !== '' ? $_alias : $_persona;
	$_plink     = UIR . 'Player/profile/' . $_mid;
?>
							<tr data-pnum="<?= $_pnum ?>"<?= $_withdrawn ? ' class="tn-reg-withdrawn"' : '' ?>>
								<td style="font-weight:600" data-label="Name" data-order="<?= htmlspecialchars(mb_strtolower($_lead)) ?>"><?php if ($_pnum): ?><span class="tn-pid" data-tip="Player #<?= $_pnum ?>, same number across every bracket"><?= $_pnum ?></span><?php endif; ?><?php if ($_lead === ''): ?>&mdash;<?php elseif ($_mid > 0 && $_lead === $_persona): ?><a href="<?= $_plink ?>" class="tn-lb-link"><?= htmlspecialchars($_lead) ?></a><?php else: ?><?= htmlspecialchars($_lead) ?><?php endif; ?><?php if ($_withdrawn): ?> <span class="tn-reg-wd-badge">Withdrawn</span><?php endif; ?><?php if ($_mid > 0 && $_persona !== '' && $_persona !== $_lead): ?><div class="tn-namesub">Player: <a href="<?= $_plink ?>" class="tn-lb-link"><?= htmlspecialchars($_persona) ?></a></div><?php elseif ($_mid <= 0): ?><div class="tn-namesub">Not linked to an ORK player</div><?php endif; ?></td>
								<td class="tn-lb-muted" data-label="Park"><?= htmlspecialchars(!empty($_r['ParkName']) ? $_r['ParkName'] : '') ?: '&mdash;' ?></td>
								<td data-label="Awards"><?= tnParticipantPills($_r) ?: '<span class="tn-muted">&mdash;</span>' ?></td>
								<td data-label="Brackets">
<?php if (!empty($_r['Brackets'])): ?>
<?php foreach ($_r['Brackets'] as $_b): $_bNum = $bracketNum[(int)$_b['BracketId']] ?? 0; $_bBr = $bracketData[(int)$_b['BracketId']]['Bracket'] ?? []; ?><span class="tn-reg-chip" data-tip="<?= htmlspecialchars('Bracket ' . $_bNum . ': ' . ($styleLabelMap[$_b['BracketStyle']] ?? $_b['BracketStyle']) . ' — ' . ($methodLabelMap[$_bBr['Method'] ?? ''] ?? '')) ?>"><?= tnBracketNumHtml($_bNum) ?><?= htmlspecialchars($styleLabelMap[$_b['BracketStyle']] ?? $_b['BracketStyle']) ?><?php if (isset($methodShortMap[$_bBr['Method'] ?? ''])): ?><span class="tn-chip-fmt"><?= $methodShortMap[$_bBr['Method']] ?></span><?php endif; ?></span><?php endforeach; ?>
<?php else: ?>
									<span class="tn-reg-unassigned">Unassigned</span>
<?php endif; ?>
								</td>
<?php if ($canManage): ?>								<td class="tn-actcell"><div class="tn-reg-actions" data-pnum="<?= $_pnum ?>"></div></td>
<?php endif; ?>							</tr>
<?php endforeach; ?>
						</tbody>
					</table>
<?php endif; ?>
				</div>
				</div>
				<div id="tn-subpanel-teams" role="tabpanel" aria-labelledby="tn-subtab-teams" tabindex="0" style="display:none">
					<div id="tn-teams-table-wrap">
<?php if (empty($registered_teams)): ?>
						<div class="tn-empty">No teams yet.</div>
<?php else: ?>
						<table class="tn-table" id="tn-teams-table">
							<thead>
								<tr>
									<th>Team</th>
									<th>Members</th>
									<th>Brackets</th>
<?php if ($canManage): ?>								<th class="no-export"></th>
<?php endif; ?>							</tr>
							</thead>
							<tbody>
<?php foreach ($registered_teams as $_t): ?>
<?php $_tnum = (int)($_t['TeamNumber'] ?? 0); $_members = $_t['Members'] ?? []; $_mcount = count($_members); ?>
								<tr data-tnum="<?= $_tnum ?>">
									<td style="font-weight:600" data-label="Team"><?= htmlspecialchars($_t['Name'] ?? '') ?: '&mdash;' ?>
										<span style="display:inline-flex;gap:3px;margin-left:4px;vertical-align:middle"><span class="tn-pill tn-pill-team-wl" data-tip="Team warrior level: members’ Warrior levels added up">Lv <?= (int)($_t['WarriorLevel'] ?? 0) ?></span></span>
									</td>
									<td data-order="<?= $_mcount ?>" data-label="Members">
<?php if ($_mcount): ?>
										<button type="button" class="tn-team-roster-btn" onclick="tnToggleRoster(this)" data-roster-count="<?= (int)($_mcount) ?>" aria-expanded="false" data-tip="Show or hide who is on this team"><?= tnRosterBtnHtml((int)($_mcount), false) ?></button><template class="tn-team-roster-src"><?php foreach ($_members as $_tm): ?><span class="tn-roster-member"><?= htmlspecialchars($_tm['Persona'] ?? '') ?><span class="tn-pill tn-pill-team-wl" data-tip="Warrior level" style="margin-left:3px">Lv <?= (int)($_tm['WarriorLevel'] ?? 0) ?></span></span><?php endforeach; ?></template>
<?php else: ?>
										<span class="tn-muted">&mdash;</span>
<?php endif; ?>
									</td>
									<td data-label="Brackets">
<?php if (!empty($_t['Brackets'])): ?>
<?php foreach ($_t['Brackets'] as $_b): $_bNum = $bracketNum[(int)$_b['BracketId']] ?? 0; $_bBr = $bracketData[(int)$_b['BracketId']]['Bracket'] ?? []; ?><span class="tn-reg-chip tn-team-chip" data-tip="<?= htmlspecialchars('Bracket ' . $_bNum . ': ' . ($styleLabelMap[$_b['BracketStyle']] ?? $_b['BracketStyle']) . ' — ' . ($methodLabelMap[$_bBr['Method'] ?? ''] ?? '')) ?>"><?= tnBracketNumHtml($_bNum) ?><?= htmlspecialchars($styleLabelMap[$_b['BracketStyle']] ?? $_b['BracketStyle']) ?><?php if (isset($methodShortMap[$_bBr['Method'] ?? ''])): ?><span class="tn-chip-fmt"><?= $methodShortMap[$_bBr['Method']] ?></span><?php endif; ?></span><?php endforeach; ?>
<?php else: ?>
										<span class="tn-reg-unassigned">Unassigned</span>
<?php endif; ?>
									</td>
<?php if ($canManage): ?>								<td class="tn-actcell"><div class="tn-team-actions" data-tnum="<?= $_tnum ?>"></div></td>
<?php endif; ?>							</tr>
<?php endforeach; ?>
							</tbody>
						</table>
<?php endif; ?>
					</div>
				</div>
			</div>

			<!-- Run Tournament Tab -->
			<div class="tn-tab-panel" id="tn-tab-bracketviz" role="tabpanel" aria-labelledby="tn-tabhdr-bracketviz" tabindex="0" style="display:none">
				<?php if ($showFirstRun): ?><?= tnFirstRunHtml($firstRunStep, $totalBrackets) ?><?php endif; ?>
				<?php if ($totalBrackets === 0): ?>
				<?php if (!$showFirstRun): ?><div class="tn-bv-empty">No brackets yet.<?= $canManage ? ' Use Add Bracket or Quick Bracket at the top of the page to create one.' : '' ?></div><?php endif; ?>
				<?php else: ?>
				<input type="hidden" id="tn-bv-bracket-select" value="<?= array_key_first($bracketData) ?? 0 ?>">
				<?php if ($totalBrackets > 1): ?>
				<div class="tn-bk-pills">
					<?php $bvFirst = true; foreach ($bracketData as $bvid => $bvd): $bvb = $bvd['Bracket']; ?>
					<button class="tn-bk-pill<?= $bvFirst ? ' tn-bk-pill-active' : '' ?>" data-bid="<?= $bvid ?>" data-status="<?= htmlspecialchars($bvb['Status'] ?: 'setup') ?>" onclick="tnBracketPillClick(this, <?= $bvid ?>)"><?= tnBracketNumHtml($bracketNum[$bvid] ?? 0) ?><?= htmlspecialchars($styleLabelMap[$bvb['Style']] ?? $bvb['Style']) ?><?= trim($bvb['StyleNote'] ?? '') !== '' ? ' (' . htmlspecialchars(trim($bvb['StyleNote'])) . ')' : '' ?> &mdash; <?= htmlspecialchars($methodLabelMap[$bvb['Method']] ?? $bvb['Method']) ?><?= tnBracketMarkersHtml($bvb) ?></button>
					<?php $bvFirst = false; endforeach; ?>
				</div>
				<?php endif; ?>
				<?php if ($canRecordResult): ?><div id="tn-nextup"></div><?php endif; ?>
				<div id="tn-bv-container"></div>
				<?php endif; ?>
			</div>

			<!-- Standings Tab -->
			<div class="tn-tab-panel" id="tn-tab-standings" role="tabpanel" aria-labelledby="tn-tabhdr-standings" tabindex="0" style="display:none">
<?php
			// #58: a workbook is only meaningful once there is standings data to export.
			// With no completed/finalized bracket AND no recorded matches the export is an
			// empty file, so gate the link the same way the leaderboard empty-states gate.
			$hasStandingsData = ($totalMatches > 0);
			if (!$hasStandingsData && !empty($bracketData)) {
				foreach ($bracketData as $__exBid => $__exBd) {
					$__exSt = $__exBd['Bracket']['Status'] ?? '';
					if (in_array($__exSt, ['complete', 'finalized'], true) || !empty($standingsData[$__exBid])) {
						$hasStandingsData = true;
						break;
					}
				}
			}
?>
				<!-- Pills row + gear icon -->
				<div class="tn-standings-toolbar" style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:4px">
					<div class="tn-bk-pills" id="tn-standings-pills" style="flex:1;flex-wrap:wrap">
						<button class="tn-bk-pill tn-bk-pill-active" data-bid="leaderboard" onclick="tnStandingsPillClick(this,'leaderboard')">
							<i class="fas fa-trophy" style="margin-right:5px;color:#d69e2e"></i>Leaderboard
						</button>
					</div>
					<button class="tn-btn tn-btn-ghost tn-btn-sm" id="tn-standings-refresh" onclick="tnRefreshStandings(this)" data-tip="Recalculate standings from the latest results" aria-label="Recalculate standings" data-tip-right style="padding:6px 10px;flex-shrink:0">
						<i class="fas fa-sync-alt"></i>
					</button>
<?php if ($hasStandingsData): ?>
					<a class="tn-btn tn-btn-ghost tn-btn-sm" href="<?= UIR ?>Tournament/export/<?= (int)$tournament['TournamentId'] ?>" data-tip="Download an .xlsx workbook of every bracket" data-tip-right style="flex-shrink:0;display:inline-flex;align-items:center;gap:6px;text-decoration:none">
						<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
						Export Results
					</a>
<?php else: ?>
					<span class="tn-btn tn-btn-ghost tn-btn-sm" id="tn-export-disabled" data-href="<?= UIR ?>Tournament/export/<?= (int)$tournament['TournamentId'] ?>" aria-disabled="true" data-tip="Nothing to export yet — record match results or complete a bracket first" data-tip-right style="flex-shrink:0;display:inline-flex;align-items:center;gap:6px;opacity:.5;cursor:not-allowed">
						<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
						Export Results
					</span>
<?php endif; ?>
					<?php if ($canManage): ?>
					<button class="tn-btn tn-btn-ghost tn-btn-sm" onclick="tnOpenConfigStandingsModal()" data-tip="Configure standings points" aria-label="Configure standings points" style="padding:6px 10px;flex-shrink:0">
						<i class="fas fa-cog"></i>
					</button>
					<?php endif; ?>
				</div>

				<!-- Leaderboard section (default) -->
				<div class="tn-standings-section" data-stbid="leaderboard">
					<div class="tn-muted" style="margin-bottom:10px;font-size:12px">
						Points awarded by final bracket placement: <span id="tn-ldb-pts-summary" class="tn-std-placepts" style="font-weight:600"></span>
					</div>
<?php $tnHasTeamBracketTop = false; foreach ($brackets as $_tb) { if (($_tb['Participants'] ?? 'individual') === 'team') { $tnHasTeamBracketTop = true; break; } } ?>
<?php if ($tnHasTeamBracketTop): ?>
					<h2 class="tn-lb-heading" id="tn-lb-heading">Fighters</h2>
<?php endif; ?>
					<table class="tn-table" id="tn-leaderboard-table">
						<thead>
							<tr>
								<th>Rank</th>
								<th>Participant</th>
								<th>Park</th>
								<th style="text-align:center">Brackets</th>
								<th style="text-align:right">Total Pts</th>
								<?php if ($canRecommend): ?>
								<th class="no-export" style="text-align:center">Recommend for&hellip;</th>
								<?php endif; ?>
							</tr>
						</thead>
						<tbody id="tn-leaderboard-body">
							<tr><td colspan="<?= $canRecommend ? 6 : 5 ?>" class="tn-muted" style="text-align:center;padding:20px">Computing leaderboard…</td></tr>
						</tbody>
					</table>
<?php
	$tnHasTeamBracket = false;
	foreach ($brackets as $_tb) { if (($_tb['Participants'] ?? 'individual') === 'team') { $tnHasTeamBracket = true; break; } }
?>
<?php if ($tnHasTeamBracket): ?>
					<h2 class="tn-lb-heading" id="tn-team-lb-heading">Teams</h2>
					<p class="tn-muted" style="margin:0 0 10px;font-size:12px">Team brackets are ranked here, separately from individual fighters.</p>
					<table class="tn-table" id="tn-team-leaderboard-table" aria-labelledby="tn-team-lb-heading">
						<thead>
							<tr>
								<th>Rank</th>
								<th>Team</th>
								<th style="text-align:center">Brackets</th>
								<th style="text-align:right">Total Pts</th>
							</tr>
						</thead>
						<tbody id="tn-team-leaderboard-body">
							<tr><td colspan="4" class="tn-muted" style="text-align:center;padding:20px">Computing leaderboard…</td></tr>
						</tbody>
					</table>
<?php endif; ?>
				</div>

				<!-- Per-bracket standings sections (JS-rendered from TnConfig.standingsData) -->
				<div id="tn-standings-sections"></div>
			</div>

		</div><!-- /.tn-tabs -->
	</div><!-- /.tn-main -->

</div><!-- /.tn-layout -->

</div><!-- /#tn-root -->


<?php if ($canManage): ?>
<!-- =============================================
     Add Bracket Modal
     ============================================= -->
<div class="tn-overlay" id="tn-addbracket-overlay">
	<div class="tn-modal-box" style="width:520px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-sitemap tn-mt-icon" aria-hidden="true"></i>Add Bracket</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-addbracket-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-addbracket-feedback" class="tn-feedback"></div>
			<div class="tn-field-row">
				<div class="tn-field">
					<label for="tn-addbracket-style">Weapon Style <span style="color:#e53e3e">*</span></label>
					<select id="tn-addbracket-style">
						<option value="Single Sword">Single Sword</option>
						<option value="Florentine">Florentine</option>
						<option value="Sword and Shield">Sword &amp; Shield</option>
						<option value="Great Weapon">Great Weapon</option>
						<option value="Missile">Missile</option>
						<option value="Jugging">Jugging</option>
						<option value="Battlegame">Battlegame</option>
						<option value="Quest">Quest</option>
						<option value="Open Weapons">Open Weapons</option>
						<option value="Other">Other</option>
					</select>
				</div>
				<div class="tn-field">
					<label for="tn-addbracket-method">Format <span style="color:#e53e3e">*</span></label>
					<select id="tn-addbracket-method">
						<option value="single">Single Elimination</option>
						<option value="double">Double Elimination</option>
						<option value="swiss">Swiss</option>
						<option value="round-robin">Round Robin</option>
						<option value="ironman">Ironman</option>
						<option value="points">Points</option>
					</select>
					<div class="tn-field-hint tn-hint" id="tn-addbracket-method-hint" aria-live="polite"></div>
				</div>
			</div>
			<div id="tn-addbracket-points-config" class="tn-field-row" style="display:none">
				<div class="tn-field">
					<label for="tn-addbracket-point-rounds">Rounds <span style="color:#e53e3e">*</span></label>
					<input type="number" id="tn-addbracket-point-rounds" value="3" min="1" max="32">
				</div>
				<div class="tn-field">
					<label>Point Mode <span style="color:#e53e3e">*</span></label>
					<div style="display:flex;gap:12px;align-items:center;padding-top:6px">
						<label style="display:flex;gap:4px;align-items:center;font-weight:400;cursor:pointer">
							<input type="radio" name="tn-addbracket-point-mode" value="fixed" checked> Fixed Points
						</label>
						<label style="display:flex;gap:4px;align-items:center;font-weight:400;cursor:pointer">
							<input type="radio" name="tn-addbracket-point-mode" value="open"> Open Points
						</label>
					</div>
				</div>
			</div>
			<div id="tn-addbracket-point-scale-row" class="tn-field-row" style="display:none">
				<div class="tn-field" style="flex:1">
					<label for="tn-addbracket-point-scale">Point Scale <span style="color:#e53e3e">*</span></label>
					<input type="text" id="tn-addbracket-point-scale" value="5,3,1,0" placeholder="e.g. 5,3,1,0">
					<div class="tn-muted" style="font-size:12px;margin-top:4px">Comma-separated values shown as clickable pips. First value is highest.</div>
					<div id="tn-addbracket-point-scale-preview" style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap"></div>
					<div id="tn-addbracket-point-scale-err" style="display:none;color:#e53e3e;font-size:12px;margin-top:4px"></div>
				</div>
			</div>
			<div id="tn-addbracket-advanced">
				<div class="tn-field-row">
					<div class="tn-field">
						<label for="tn-addbracket-participants">Participants</label>
						<div class="tn-seg" id="tn-addbracket-participants">
							<button type="button" class="tn-seg-btn tn-seg-active" data-val="individual">Individual</button>
							<button type="button" class="tn-seg-btn" data-val="team">Team</button>
						</div>
					</div>
					<div class="tn-field" id="tn-addbracket-rings-field">
						<label for="tn-addbracket-rings" id="tn-addbracket-rings-label">Matches at once</label>
						<input type="number" id="tn-addbracket-rings" value="1" min="1" max="20">
						<div class="tn-field-hint tn-hint" id="tn-addbracket-rings-hint"></div>
					</div>
				</div>
				<div class="tn-field-row">
					<div class="tn-field">
						<label for="tn-addbracket-seeding">Seeding</label>
						<select id="tn-addbracket-seeding">
							<option value="random">Random</option>
							<option value="manual">Manual</option>
							<option value="warrior">Orders of the Warrior</option>
							<option value="random-manual">Random + Manual Adjust</option>
						</select>
						<div class="tn-field-hint tn-hint" id="tn-addbracket-seeding-hint" aria-live="polite"></div>
					</div>
					<div class="tn-field" id="tn-addbracket-bestof-field">
						<label for="tn-addbracket-bestof">Bouts per match</label>
						<select id="tn-addbracket-bestof">
							<option value="1" selected>Single bout</option>
							<option value="3">Best of 3</option>
							<option value="5">Best of 5</option>
							<option value="7">Best of 7</option>
							<option value="9">Best of 9</option>
						</select>
					</div>
				</div>
				<div class="tn-field" id="tn-addbracket-duration-field" style="display:none">
					<label for="tn-addbracket-duration">Max Duration <span class="tn-muted" style="font-size:12px;font-weight:400">(minutes, 0 = unlimited)</span></label>
					<input type="number" id="tn-addbracket-duration" value="0" min="0" max="480">
				</div>
				<div class="tn-field">
					<label for="tn-addbracket-stylenote">Style Note <span class="tn-muted" style="font-size:12px;font-weight:400">(optional)</span></label>
					<input type="text" id="tn-addbracket-stylenote" placeholder="e.g. No shields allowed, florentine only…" maxlength="255">
				</div>
			</div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-addbracket-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-addbracket-submit">
				<i class="fas fa-plus"></i> Add Bracket
			</button>
		</div>
	</div>
</div>

<?php if ($canManage): ?>
<!-- =============================================
     Quick Bracket Modal (spec 2026-10-02)
     ============================================= -->
<div class="tn-overlay" id="tn-quickbracket-overlay" role="dialog" aria-modal="true" aria-labelledby="tn-qb-title">
	<div class="tn-modal-box" style="max-width:440px">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title" id="tn-qb-title"><i class="fas fa-bolt" style="margin-right:8px;color:#b7791f"></i>Quick Bracket</h3>
			<button class="tn-modal-close" type="button" aria-label="Close" onclick="tnCloseModal('tn-quickbracket-overlay')">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div class="tn-feedback" id="tn-qb-feedback" style="display:none"></div>
			<p class="tn-qb-intro">An empty single or double elimination draw. You type fighters straight into the seats in seed order, then start it. Use <strong>Add Bracket</strong> for Swiss, round robin, ironman, points, teams, or seeding by rank.</p>
			<div class="tn-qb-field">
				<label class="tn-qb-field-label" for="tn-qb-style">Weapon style</label>
				<select id="tn-qb-style" class="tn-qb-select">
					<?php foreach ($styleLabelMap as $_qsv => $_qsl): ?>
					<option value="<?= htmlspecialchars($_qsv) ?>"<?= $_qsv === 'Open Weapons' ? ' selected' : '' ?>><?= htmlspecialchars($_qsl) ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="tn-qb-field">
				<span class="tn-qb-field-label" id="tn-qb-method-lbl">Format</span>
				<div class="tn-qb-chips" id="tn-qb-method" role="radiogroup" aria-labelledby="tn-qb-method-lbl">
					<button type="button" class="tn-qb-chip" role="radio" data-value="single">Single Elimination</button>
					<button type="button" class="tn-qb-chip" role="radio" data-value="double">Double Elimination</button>
				</div>
			</div>
			<div class="tn-qb-field">
				<span class="tn-qb-field-label" id="tn-qb-size-lbl">Starting Size</span>
				<div class="tn-qb-chips" id="tn-qb-size" role="radiogroup" aria-labelledby="tn-qb-size-lbl">
					<?php foreach ([4, 8, 12, 16, 24, 32] as $_qbs): ?>
					<button type="button" class="tn-qb-chip" role="radio" data-value="<?= $_qbs ?>"><?= $_qbs ?></button>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" type="button" onclick="tnCloseModal('tn-quickbracket-overlay')">Cancel</button>
			<button class="tn-btn tn-btn-primary" type="button" id="tn-qb-generate"><i class="fas fa-bolt"></i> Generate</button>
		</div>
	</div>
</div>
<?php endif; ?>

<!-- =============================================
     Edit Bracket Modal
     ============================================= -->
<div class="tn-overlay" id="tn-editbracket-overlay">
	<div class="tn-modal-box" style="width:520px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-pencil-alt tn-mt-icon" aria-hidden="true"></i>Edit Bracket</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-editbracket-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-editbracket-feedback" class="tn-feedback"></div>
			<input type="hidden" id="tn-editbracket-bid">
			<div class="tn-field-row">
				<div class="tn-field">
					<label for="tn-editbracket-style">Weapon Style <span style="color:#e53e3e">*</span></label>
					<select id="tn-editbracket-style">
						<option value="Single Sword">Single Sword</option>
						<option value="Florentine">Florentine</option>
						<option value="Sword and Shield">Sword &amp; Shield</option>
						<option value="Great Weapon">Great Weapon</option>
						<option value="Missile">Missile</option>
						<option value="Jugging">Jugging</option>
						<option value="Battlegame">Battlegame</option>
						<option value="Quest">Quest</option>
						<option value="Open Weapons">Open Weapons</option>
						<option value="Other">Other</option>
					</select>
				</div>
				<div class="tn-field">
					<label for="tn-editbracket-method">Format <span style="color:#e53e3e">*</span></label>
					<select id="tn-editbracket-method">
						<option value="single">Single Elimination</option>
						<option value="double">Double Elimination</option>
						<option value="swiss">Swiss</option>
						<option value="round-robin">Round Robin</option>
						<option value="ironman">Ironman</option>
						<option value="points">Points</option>
					</select>
					<div class="tn-field-hint tn-hint" id="tn-editbracket-method-hint" aria-live="polite"></div>
				</div>
			</div>
			<div id="tn-editbracket-points-config" class="tn-field-row" style="display:none">
				<div class="tn-field">
					<label for="tn-editbracket-point-rounds">Rounds <span style="color:#e53e3e">*</span></label>
					<input type="number" id="tn-editbracket-point-rounds" value="3" min="1" max="32">
				</div>
				<div class="tn-field">
					<label>Point Mode <span style="color:#e53e3e">*</span></label>
					<div style="display:flex;gap:12px;align-items:center;padding-top:6px">
						<label style="display:flex;gap:4px;align-items:center;font-weight:400;cursor:pointer">
							<input type="radio" name="tn-editbracket-point-mode" value="fixed" checked> Fixed Points
						</label>
						<label style="display:flex;gap:4px;align-items:center;font-weight:400;cursor:pointer">
							<input type="radio" name="tn-editbracket-point-mode" value="open"> Open Points
						</label>
					</div>
				</div>
			</div>
			<p id="tn-editbracket-points-lock" class="tn-points-lock-note" hidden></p>
			<div id="tn-editbracket-point-scale-row" class="tn-field-row" style="display:none">
				<div class="tn-field" style="flex:1">
					<label for="tn-editbracket-point-scale">Point Scale <span style="color:#e53e3e">*</span></label>
					<input type="text" id="tn-editbracket-point-scale" value="5,3,1,0" placeholder="e.g. 5,3,1,0">
					<div class="tn-muted" style="font-size:12px;margin-top:4px">Comma-separated values shown as clickable pips. First value is highest.</div>
					<div id="tn-editbracket-point-scale-preview" style="display:flex;gap:6px;margin-top:8px;flex-wrap:wrap"></div>
					<div id="tn-editbracket-point-scale-err" style="display:none;color:#e53e3e;font-size:12px;margin-top:4px"></div>
				</div>
			</div>
			<p id="tn-editbracket-draw-lock" class="tn-points-lock-note" hidden></p>
			<div id="tn-editbracket-advanced">
				<div class="tn-field-row">
					<div class="tn-field">
						<label for="tn-editbracket-participants">Participants</label>
						<div class="tn-seg" id="tn-editbracket-participants">
							<button type="button" class="tn-seg-btn tn-seg-active" data-val="individual">Individual</button>
							<button type="button" class="tn-seg-btn" data-val="team">Team</button>
						</div>
					</div>
					<div class="tn-field" id="tn-editbracket-rings-field">
						<label for="tn-editbracket-rings" id="tn-editbracket-rings-label">Matches at once</label>
						<input type="number" id="tn-editbracket-rings" value="1" min="1" max="20">
						<div class="tn-field-hint tn-hint" id="tn-editbracket-rings-hint"></div>
					</div>
				</div>
				<div class="tn-field-row">
					<div class="tn-field">
						<label for="tn-editbracket-seeding">Seeding</label>
						<select id="tn-editbracket-seeding">
							<option value="random">Random</option>
							<option value="manual">Manual</option>
							<option value="warrior">Orders of the Warrior</option>
							<option value="random-manual">Random + Manual Adjust</option>
							<?php /* Performance Score is no longer offered (no ratings exist); shown only for a bracket already set to it. */ ?>
							<option value="glicko2" data-tn-legacy hidden disabled>Entry order (was Performance Score)</option>
							<option value="glicko2-manual" data-tn-legacy hidden disabled>Entry order + Manual Adjust (was Performance Score)</option>
						</select>
						<div class="tn-field-hint tn-hint" id="tn-editbracket-seeding-hint" aria-live="polite"></div>
					</div>
					<div class="tn-field" id="tn-editbracket-bestof-field">
						<label for="tn-editbracket-bestof">Bouts per match</label>
						<select id="tn-editbracket-bestof">
							<option value="1">Single bout</option>
							<option value="3">Best of 3</option>
							<option value="5">Best of 5</option>
							<option value="7">Best of 7</option>
							<option value="9">Best of 9</option>
						</select>
					</div>
				</div>
				<div class="tn-field" id="tn-editbracket-duration-field" style="display:none">
					<label for="tn-editbracket-duration">Max Duration <span class="tn-muted" style="font-size:12px;font-weight:400">(minutes, 0 = unlimited)</span></label>
					<input type="number" id="tn-editbracket-duration" value="0" min="0" max="480">
				</div>
				<div class="tn-field">
					<label for="tn-editbracket-stylenote">Style Note <span class="tn-muted" style="font-size:12px;font-weight:400">(optional)</span></label>
					<input type="text" id="tn-editbracket-stylenote" placeholder="e.g. No shields allowed, florentine only…" maxlength="255">
				</div>
				<div class="tn-field" id="tn-editbracket-firstround-field" style="display:none">
					<label>How to handle the first round?</label>
					<div class="tn-seg" id="tn-editbracket-firstround">
						<button type="button" class="tn-seg-btn" data-val="play-in">Play-In for First Round Position</button>
						<button type="button" class="tn-seg-btn" data-val="byes">Assign Byes for First Round</button>
					</div>
					<div class="tn-field-hint" id="tn-editbracket-firstround-hint"></div>
				</div>
			</div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-editbracket-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-editbracket-submit">
				<i class="fas fa-save"></i> Save Changes
			</button>
		</div>
	</div>
</div>

<!-- =============================================
     Add Participant Modal
     ============================================= -->
<div class="tn-overlay" id="tn-addparticipant-overlay">
	<div class="tn-modal-box" style="width:480px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-user-plus tn-mt-icon" aria-hidden="true"></i>Add Participant</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-addparticipant-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-addparticipant-feedback" class="tn-feedback"></div>
			<input type="hidden" id="tn-addparticipant-bracket-id" value="">
			<input type="hidden" id="tn-addparticipant-tournament-id" value="<?= $tid ?>">
			<div class="tn-field">
				<label>Player <span class="tn-muted" style="font-size:12px;font-weight:400">(search to auto-fill name)</span></label>
				<div style="position:relative">
					<input type="text" id="tn-addparticipant-player-text" placeholder="Search by persona…" autocomplete="off">
					<input type="hidden" id="tn-addparticipant-player-id" value="0">
					<div id="tn-addparticipant-player-results" class="kn-ac-results"></div>
				</div>
			</div>
			<div class="tn-field">
				<label for="tn-addparticipant-alias">Alias / Fighter Name <span style="color:#e53e3e">*</span></label>
				<input type="text" id="tn-addparticipant-alias" placeholder="Name as it appears in the bracket" maxlength="100">
				<div id="tn-addparticipant-alias-warn" class="tn-alias-warn" style="display:none">For best display, we recommend choosing a shorter alias for this player. Don't worry, they will still be tied to the correct ORK persona.</div>
			</div>
		</div>
		<div id="tn-quickadd-section" style="display:none;margin-top:0;border-top:1px solid var(--ork-border);padding:12px 20px 4px">
			<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px">
				<div class="tn-muted" style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px">Quick Add from other brackets</div>
				<button id="tn-quickadd-addall" class="tn-btn tn-btn-outline tn-btn-sm" style="padding:2px 10px"><i class="fas fa-users"></i> Add All</button>
			</div>
			<div id="tn-quickadd-list" style="max-height:180px;overflow-y:auto"></div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-addparticipant-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-addparticipant-submit">
				<i class="fas fa-user-plus"></i> Add Participant
			</button>
		</div>
	</div>
</div>

<!-- =============================================
     Register Participant Modal (tournament-level roster)
     ============================================= -->
<?php if ($canManage): ?>
<div class="tn-overlay" id="tn-register-overlay">
	<div class="tn-modal-box" style="width:480px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-user-plus tn-mt-icon" aria-hidden="true"></i>Register Participant</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-register-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-register-feedback" class="tn-feedback"></div>
			<div class="tn-field">
				<label>Player <span class="tn-muted" style="font-size:12px;font-weight:400">(search to auto-fill name)</span></label>
				<div style="position:relative">
					<input type="text" id="tn-register-player-text" placeholder="Search by persona…" autocomplete="off">
					<input type="hidden" id="tn-register-player-id" value="0">
					<div id="tn-register-player-results" class="kn-ac-results"></div>
				</div>
			</div>
			<div class="tn-field">
				<label for="tn-register-alias">Alias / Fighter Name <span style="color:#e53e3e">*</span></label>
				<input type="text" id="tn-register-alias" placeholder="Name as it appears in standings" maxlength="100">
			</div>
		</div>
		<div class="tn-modal-footer">
			<button type="button" class="tn-btn tn-btn-outline" id="tn-register-another">
				<i class="fas fa-user-plus"></i> Save and Add Another
			</button>
			<button type="button" class="tn-btn tn-btn-primary" id="tn-register-submit">
				<i class="fas fa-check"></i> Save and Close
			</button>
		</div>
	</div>
</div>

<!-- =============================================
     Link a name-only entrant to their ORK player (TD-F13)
     ============================================= -->
<div class="tn-overlay" id="tn-linkplayer-overlay">
	<div class="tn-modal-box" style="width:460px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-link tn-mt-icon" aria-hidden="true"></i>Link to ORK Player</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-linkplayer-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-linkplayer-feedback" class="tn-feedback"></div>
			<p class="tn-muted" id="tn-linkplayer-sub" style="margin:0 0 12px;font-size:13px"></p>
			<div class="tn-field">
				<label for="tn-linkplayer-text">ORK player</label>
				<div style="position:relative">
					<input type="text" id="tn-linkplayer-text" placeholder="Search by persona…" autocomplete="off">
					<input type="hidden" id="tn-linkplayer-id" value="0">
					<div id="tn-linkplayer-results" class="kn-ac-results"></div>
				</div>
			</div>
		</div>
		<div class="tn-modal-footer">
			<button type="button" class="tn-btn tn-btn-ghost" id="tn-linkplayer-cancel">Cancel</button>
			<button type="button" class="tn-btn tn-btn-primary" id="tn-linkplayer-submit"><i class="fas fa-link"></i> Link player</button>
		</div>
	</div>
</div>

<!-- =============================================
     Assign Registrant to Brackets Modal (tournament-level roster)
     ============================================= -->
<div class="tn-overlay" id="tn-assign-overlay">
	<div class="tn-modal-box" style="width:480px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-sitemap tn-mt-icon" aria-hidden="true"></i>Assign to Brackets</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-assign-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-assign-feedback" class="tn-feedback"></div>
			<div id="tn-assign-subtitle" class="tn-muted" style="font-size:13px;margin-bottom:12px"></div>
			<div class="tn-assign-list" id="tn-assign-list"></div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-assign-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-assign-submit">
				<i class="fas fa-check"></i> Save
			</button>
		</div>
	</div>
</div>

<!-- =============================================
     Assign Team to Brackets Modal — team-level
     ============================================= -->
<div class="tn-overlay" id="tn-teamassign-overlay">
	<div class="tn-modal-box" style="width:480px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-sitemap tn-mt-icon" aria-hidden="true"></i>Assign Team to Brackets</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-teamassign-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-teamassign-feedback" class="tn-feedback"></div>
			<div id="tn-teamassign-subtitle" class="tn-muted" style="font-size:13px;margin-bottom:12px"></div>
			<div class="tn-assign-list" id="tn-teamassign-list"></div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-teamassign-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-teamassign-submit">
				<i class="fas fa-check"></i> Save
			</button>
		</div>
	</div>
</div>

<!-- =============================================
     Assign Participants (bulk) Modal — bracket-level
     ============================================= -->
<div class="tn-overlay" id="tn-assignparts-overlay">
	<div class="tn-modal-box" style="width:520px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-user-check tn-mt-icon" aria-hidden="true"></i>Assign Participants</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-assignparts-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-assignparts-feedback" class="tn-feedback"></div>
			<div id="tn-assignparts-subtitle" class="tn-muted" style="font-size:13px;margin-bottom:10px"></div>
			<div id="tn-assignparts-controls" style="display:flex;align-items:center;gap:8px;margin-bottom:10px">
				<input type="text" id="tn-assignparts-filter" class="tn-assignparts-filter" placeholder="Filter by alias or persona…" autocomplete="off">
				<button type="button" class="tn-btn tn-btn-ghost tn-btn-sm" id="tn-assignparts-selectall">Select all</button>
				<button type="button" class="tn-btn tn-btn-ghost tn-btn-sm" id="tn-assignparts-clear">Clear</button>
			</div>
			<div class="tn-assignparts-list" id="tn-assignparts-list"></div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-assignparts-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-assignparts-submit">
				<i class="fas fa-check"></i> Save
			</button>
		</div>
	</div>
</div>

<!-- =============================================
     Assign Teams (bulk) Modal — bracket-level (team brackets)
     ============================================= -->
<div class="tn-overlay" id="tn-assignteams-overlay">
	<div class="tn-modal-box" style="width:520px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-users tn-mt-icon" aria-hidden="true"></i>Assign Teams</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-assignteams-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-assignteams-feedback" class="tn-feedback"></div>
			<div id="tn-assignteams-subtitle" class="tn-muted" style="font-size:13px;margin-bottom:10px"></div>
			<div id="tn-assignteams-controls" style="display:flex;align-items:center;gap:8px;margin-bottom:10px">
				<input type="text" id="tn-assignteams-filter" class="tn-assignparts-filter" placeholder="Filter by team name…" autocomplete="off">
				<button type="button" class="tn-btn tn-btn-ghost tn-btn-sm" id="tn-assignteams-selectall">Select all</button>
				<button type="button" class="tn-btn tn-btn-ghost tn-btn-sm" id="tn-assignteams-clear">Clear</button>
			</div>
			<div class="tn-assignparts-list" id="tn-assignteams-list"></div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-assignteams-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-assignteams-submit">
				<i class="fas fa-check"></i> Save
			</button>
		</div>
	</div>
</div>
<?php endif; ?>

<!-- =============================================
     Bulk Add (Paste Roster) Modal — one alias per line
     ============================================= -->
<div class="tn-overlay" id="tn-bulkadd-overlay">
	<div class="tn-modal-box" style="width:520px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-clipboard-list tn-mt-icon" aria-hidden="true"></i>Paste Roster</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-bulkadd-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-bulkadd-feedback" class="tn-feedback"></div>
			<input type="hidden" id="tn-bulkadd-bracket-id" value="">
			<input type="hidden" id="tn-bulkadd-tournament-id" value="<?= $tid ?>">
			<p class="tn-muted" style="margin:0 0 10px;font-size:12px;line-height:1.5">
				One fighter per line. Paste from a signup sheet or type as fast as you can.
				Fighters won't be linked to player profiles, but you can fix that later from the bracket card.
			</p>
			<div class="tn-field">
				<label for="tn-bulkadd-text">ALIASES <span style="color:#e53e3e">*</span></label>
				<textarea id="tn-bulkadd-text" rows="10" placeholder="Sir Galahad&#10;Morgana&#10;The Grey Wolf&#10;..." style="font-family:ui-monospace,Menlo,Consolas,monospace;font-size:13px;line-height:1.5"></textarea>
			</div>
			<div id="tn-bulkadd-progress" class="tn-muted" style="display:none;font-size:12px;margin-top:4px"></div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-bulkadd-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-bulkadd-submit">
				<i class="fas fa-users"></i> Add All
			</button>
		</div>
	</div>
</div>
<?php endif; ?>

<!-- =============================================
     Add Team Modal (for team brackets)
     ============================================= -->
<?php if ($canManage): ?>
<div class="tn-overlay" id="tn-addteam-overlay">
	<div class="tn-modal-box" style="width:520px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-users" style="margin-right:8px;color:#3182ce"></i>Add Team</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-addteam-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-addteam-feedback" class="tn-feedback"></div>
			<input type="hidden" id="tn-addteam-bracket-id" value="">
			<input type="hidden" id="tn-addteam-tournament-id" value="<?= $tid ?>">
			<!-- Step 1: Team Name -->
			<div id="tn-addteam-step1">
				<div class="tn-field">
					<label for="tn-addteam-name">Team Name <span style="color:#e53e3e">*</span></label>
					<input type="text" id="tn-addteam-name" placeholder="Enter team name" maxlength="100">
				</div>
			</div>
			<!-- Step 2: Add Members (hidden until team name set) -->
			<div id="tn-addteam-step2" style="display:none">
				<div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
					<span style="font-size:13px;font-weight:700" class="tn-addteam-label" id="tn-addteam-label"></span>
					<span class="tn-muted" style="font-size:12px">&mdash; add members below</span>
				</div>
				<div id="tn-addteam-members" style="margin-bottom:12px"></div>
				<div class="tn-field" style="margin-bottom:0">
					<label>Add Member <span class="tn-muted" style="font-size:12px;font-weight:400">(search by persona)</span></label>
					<div style="position:relative">
						<input type="text" id="tn-addteam-player-text" placeholder="Search by persona…" autocomplete="off">
						<div id="tn-addteam-player-results" class="kn-ac-results"></div>
					</div>
				</div>
			</div>
		</div>
		<!-- Quick add from other brackets -->
		<div id="tn-teamquickadd-section" style="display:none;margin-top:0;border-top:1px solid var(--ork-border);padding:12px 20px 4px">
			<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px">
				<div class="tn-muted" style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px">Quick Add from other brackets</div>
			</div>
			<div id="tn-teamquickadd-list" style="max-height:180px;overflow-y:auto"></div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-addteam-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-addteam-next">
				Next: Add Members <i class="fas fa-arrow-right"></i>
			</button>
			<button class="tn-btn tn-btn-primary" id="tn-addteam-submit" style="display:none">
				<i class="fas fa-check"></i> Save Team
			</button>
		</div>
	</div>
</div>
<?php endif; ?>

<!-- =============================================
     Create / Edit Team Modal (tournament-level roster)
     ============================================= -->
<?php if ($canManage): ?>
<div class="tn-overlay" id="tn-createteam-overlay">
	<div class="tn-modal-box" style="width:520px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title" id="tn-createteam-title"><i class="fas fa-users" style="margin-right:8px;color:#3182ce"></i>Create Team</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-createteam-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-createteam-feedback" class="tn-feedback"></div>
			<input type="hidden" id="tn-createteam-number" value="">
			<div class="tn-field">
				<label for="tn-createteam-name">Team Name <span style="color:#e53e3e">*</span></label>
				<input type="text" id="tn-createteam-name" placeholder="Enter team name" maxlength="100" autocomplete="off">
			</div>
			<div class="tn-field" style="margin-bottom:8px">
				<label>Members <span class="tn-muted" style="font-size:12px;font-weight:400">(at least one required)</span></label>
				<div id="tn-createteam-members" style="margin-bottom:10px"></div>
				<div style="position:relative">
					<input type="text" id="tn-createteam-player-text" placeholder="Search by persona…" autocomplete="off">
					<div id="tn-createteam-player-results" class="kn-ac-results"></div>
				</div>
			</div>
			<div id="tn-createteam-regsection" style="margin-top:4px">
				<div class="tn-muted" style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:6px">Add from registered individuals</div>
				<div id="tn-createteam-reglist" class="tn-createteam-reglist"></div>
			</div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-createteam-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-createteam-submit">
				<i class="fas fa-check"></i> Save Team
			</button>
		</div>
	</div>
</div>
<?php endif; ?>


<!-- =============================================
     Configure Standings Modal
     ============================================= -->
<?php if ($canManage): ?>
<div class="tn-overlay" id="tn-configstandings-overlay">
	<div class="tn-modal-box" style="width:420px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-cog tn-mt-icon" aria-hidden="true"></i>Configure Standings</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-cs-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-cs-feedback" class="tn-feedback"></div>
			<p class="tn-muted" style="font-size:13px;margin:0 0 16px">Points awarded for each final placement across all brackets.</p>
			<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
				<?php
				$_ordinals = ['1st','2nd','3rd','4th','5th','6th','7th','8th'];
				foreach ($_ordinals as $_oi => $_oLabel):
				?>
				<div class="tn-field" style="margin:0">
					<label style="font-size:12px"><?= $_oLabel ?> Place</label>
					<input type="number" class="tn-cs-pts-input" data-idx="<?= $_oi ?>" min="0" max="999" step="0.5" value="<?= (float)($standingsPoints[$_oi] ?? 0) ?>" style="text-align:center">
				</div>
				<?php endforeach; ?>
			</div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-cs-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-cs-submit">
				<i class="fas fa-save"></i> Save
			</button>
		</div>
	</div>
</div>

<!-- Pools to Brackets modal -->
<div class="tn-overlay" id="tn-poolstobrackets-overlay">
	<div class="tn-modal-box" style="width:420px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-sitemap tn-mt-icon" aria-hidden="true"></i>Pools to Brackets</h3>
			<button class="tn-modal-close" id="tn-p2b-close" aria-label="Close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-p2b-feedback" class="tn-feedback"></div>
			<p class="tn-muted" style="font-size:13px;margin:0 0 16px">Create a new elimination bracket seeded from the top finishers of this Ironman pool.</p>
			<input type="hidden" id="tn-p2b-source-bid" value="">
			<div class="tn-field">
				<label for="tn-p2b-method">Bracket Type</label>
				<select id="tn-p2b-method">
					<option value="single">Single Elimination</option>
					<option value="double">Double Elimination</option>
				</select>
			</div>
			<div class="tn-field">
				<label for="tn-p2b-topx">Take Top <span id="tn-p2b-pool-note" class="tn-muted" style="font-size:12px;font-weight:400"></span></label>
				<input type="number" id="tn-p2b-topx" min="2" value="8" style="text-align:center">
			</div>
			<div class="tn-field">
				<label for="tn-p2b-seed">Seed By</label>
				<select id="tn-p2b-seed">
					<option value="standing">Ironman Standing</option>
					<option value="warrior">Orders of the Warrior</option>
					<option value="random">Random</option>
				</select>
			</div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-p2b-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-p2b-submit">
				<i class="fas fa-sitemap"></i> Create Bracket
			</button>
		</div>
	</div>
</div>
<?php endif; ?>


<!-- =============================================
     Edit Tournament Modal
     ============================================= -->
<?php if ($canManage): ?>
<div class="tn-overlay" id="tn-edittournament-overlay">
	<div class="tn-modal-box" style="width:520px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-pencil-alt tn-mt-icon" aria-hidden="true"></i>Edit Tournament</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-edittournament-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-edittournament-feedback" class="tn-feedback"></div>
			<div class="tn-field">
				<label for="tn-et-name">NAME <span style="color:#e53e3e">*</span></label>
				<input type="text" id="tn-et-name" maxlength="50" placeholder="Tournament name">
			</div>
			<div class="tn-field">
				<label for="tn-et-description">ABOUT</label>
				<textarea id="tn-et-description" rows="4" placeholder="Description (optional)"></textarea>
			</div>
			<div style="display:flex;gap:14px">
				<div class="tn-field" style="flex:1">
					<label for="tn-et-date">DATE</label>
					<input type="text" id="tn-et-date" placeholder="Select a date">
				</div>
				<div class="tn-field" style="flex:1">
					<label for="tn-et-url">URL</label>
					<input type="url" id="tn-et-url" maxlength="255" placeholder="https://...">
				</div>
			</div>
			<div class="tn-field" style="position:relative">
				<label for="tn-et-park-text">HOST PARK</label>
				<input type="text" id="tn-et-park-text" autocomplete="off" placeholder="Search for a park...">
				<input type="hidden" id="tn-et-park-id" value="0">
				<input type="hidden" id="tn-et-kingdom-id" value="0">
				<div id="tn-et-park-results" class="kn-ac-results"></div>
				<div id="tn-et-kingdom-display" class="tn-muted" style="margin-top:4px;font-size:12px"></div>
			</div>
			<div class="tn-field" style="position:relative">
				<label>EVENT <span class="tn-muted" style="font-weight:400">(optional)</span></label>
				<div style="display:flex;gap:8px;align-items:center">
					<input type="text" id="tn-et-event-text" autocomplete="off" placeholder="Search by event name..." style="flex:1">
					<button type="button" id="tn-et-event-clear" class="tn-btn tn-btn-ghost" style="padding:6px 10px;white-space:nowrap;font-size:12px">Clear</button>
				</div>
				<input type="hidden" id="tn-et-ecd-id" value="0">
				<div id="tn-et-event-results" class="kn-ac-results"></div>
			</div>
			<?php if (!empty($CanDeleteTournament)): ?>
			<?php /* Delete tournament (TD-F12): two steps — open the panel, then type the name. Kingdom, park or event officers only. */ ?>
			<div class="tn-et-danger">
				<button type="button" class="tn-btn tn-btn-danger tn-btn-sm" id="tn-et-delete-open" aria-expanded="false" aria-controls="tn-et-delete-panel"><i class="fas fa-trash" aria-hidden="true"></i> Delete tournament&hellip;</button>
				<div id="tn-et-delete-panel" class="tn-et-delete-panel" hidden>
					<p><strong>This deletes the whole tournament:</strong> every bracket, match, score and result, and the roster. Fighters' profiles lose these results. It cannot be undone.</p>
					<label for="tn-et-delete-name">Type the tournament name to confirm</label>
					<input type="text" id="tn-et-delete-name" autocomplete="off" spellcheck="false">
					<div class="tn-et-delete-actions">
						<button type="button" class="tn-btn tn-btn-ghost tn-btn-sm" id="tn-et-delete-cancel">Keep it</button>
						<button type="button" class="tn-btn tn-btn-danger tn-btn-sm" id="tn-et-delete-go" disabled><i class="fas fa-trash" aria-hidden="true"></i> Delete forever</button>
					</div>
				</div>
			</div>
			<?php endif; ?>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-edittournament-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-edittournament-submit">
				<i class="fas fa-save"></i> Save Changes
			</button>
		</div>
	</div>
</div>
<?php endif; ?>


<!-- =============================================
     Add Reeve Modal (Feature 2)
     ============================================= -->
<?php if ($canManageReeves): ?>
<div class="tn-overlay" id="tn-addreeve-overlay">
	<div class="tn-modal-box" style="width:460px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-user-shield tn-mt-icon" aria-hidden="true"></i>Add Reeve</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-addreeve-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-addreeve-feedback" class="tn-feedback"></div>
			<div class="tn-field" style="position:relative">
				<label for="tn-addreeve-player-text">PLAYER <span style="color:#e53e3e">*</span></label>
				<input type="text" id="tn-addreeve-player-text" autocomplete="off" placeholder="Search by persona...">
				<input type="hidden" id="tn-addreeve-player-id" value="0">
				<div id="tn-addreeve-results" class="kn-ac-results"></div>
			</div>
			<div class="tn-field">
				<label for="tn-addreeve-role">ROLE</label>
				<select id="tn-addreeve-role">
					<option value="bracket_runner">Bracket Runner &mdash; record match results only</option>
					<option value="organizer">Organizer &mdash; full tournament management</option>
				</select>
			</div>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-addreeve-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-addreeve-submit" disabled>
				<i class="fas fa-plus"></i> Add Reeve
			</button>
		</div>
	</div>
</div>
<?php endif; ?>


<!-- =============================================
     Record Result Modal
     ============================================= -->
<?php if ($canRecordResult): ?>
<div class="tn-overlay" id="tn-recordresult-overlay">
	<div class="tn-modal-box" style="width:460px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-check-circle tn-mt-icon" aria-hidden="true"></i>Record Result</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-recordresult-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-recordresult-feedback" class="tn-feedback"></div>
			<div id="tn-rr-edit-note" class="tn-rr-edit-note" hidden>
				<p><i class="fas fa-info-circle" aria-hidden="true"></i> <span id="tn-rr-edit-text">This match already has a result.</span></p>
				<button type="button" class="tn-btn tn-btn-outline tn-btn-sm" id="tn-rr-edit-reset"><i class="fas fa-undo-alt" aria-hidden="true"></i> Reset result</button>
			</div>
			<input type="hidden" id="tn-recordresult-match-id" value="">
			<input type="hidden" id="tn-recordresult-tournament-id" value="<?= $tid ?>">
			<div class="tn-rr-box">
				<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px">
					<div style="flex:1;text-align:center">
						<div id="tn-rr-p1-name" class="tn-rr-pname">—</div>
						<div class="tn-bout-pips" id="tn-rr-pips-1"><?php for ($__i = 0; $__i < 9; $__i++): ?>

							<button class="tn-bout-pip" type="button" data-side="1" data-idx="<?= $__i ?>" aria-pressed="false"></button><?php endfor; ?>

						</div>
					</div>
					<div class="tn-muted" style="font-size:12px;font-weight:600;padding-top:4px;flex-shrink:0">vs</div>
					<div style="flex:1;text-align:center">
						<div id="tn-rr-p2-name" class="tn-rr-pname">—</div>
						<div class="tn-bout-pips" id="tn-rr-pips-2"><?php for ($__i = 0; $__i < 9; $__i++): ?>

							<button class="tn-bout-pip" type="button" data-side="2" data-idx="<?= $__i ?>" aria-pressed="false"></button><?php endfor; ?>

						</div>
					</div>
				</div>
				<div id="tn-rr-bout-score" class="tn-bout-score"></div>
				<div id="tn-rr-round-info" class="tn-muted" style="text-align:center;font-size:12px;margin-top:4px"></div>
			</div>
			<div class="tn-winpick" role="group" aria-label="Who won?">
				<span class="tn-winpick-lbl">Who won?</span>
				<div class="tn-winpick-btns">
					<button type="button" class="tn-win" data-val="1-wins" aria-pressed="false"><i class="fas fa-trophy" aria-hidden="true"></i><span id="tn-win1-name">—</span></button>
					<button type="button" class="tn-win" data-val="2-wins" aria-pressed="false"><i class="fas fa-trophy" aria-hidden="true"></i><span id="tn-win2-name">—</span></button>
				</div>
			</div>
			<details class="tn-rr-more" id="tn-rr-more">
				<summary>Forfeit, disqualification<span id="tn-rr-tie-lbl"> or tie</span></summary>
			<div class="tn-field">
				<label for="tn-rr-result">Other result</label>
				<!-- Winners are picked with the two buttons above only; the "wins" values stay
				     as hidden options so the one select still carries the saved result. -->
				<select id="tn-rr-result">
					<option value="">Choose…</option>
					<option value="1-wins" id="tn-rr-opt-p1wins" hidden>— wins</option>
					<option value="2-wins" id="tn-rr-opt-p2wins" hidden>— wins</option>
					<option value="tie" id="tn-rr-opt-tie" disabled>Tie</option>
					<option value="1-forfeits" id="tn-rr-opt-p1ff">— forfeits</option>
					<option value="2-forfeits" id="tn-rr-opt-p2ff">— forfeits</option>
					<option value="1-is-disqualified" id="tn-rr-opt-p1dq">— disqualified</option>
					<option value="2-is-disqualified" id="tn-rr-opt-p2dq">— disqualified</option>
				</select>
			</div>
			</details>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-recordresult-cancel">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-recordresult-submit">
				<i class="fas fa-check"></i> Save Result
			</button>
		</div>
	</div>
</div>
<?php endif; ?>


<?php if ($canRecommend): ?>
<!-- =============================================
     Recommend Award Modal (Feature 3)
     ============================================= -->
<div class="tn-overlay" id="tn-rec-overlay">
	<div class="tn-modal-box" style="width:460px;max-width:calc(100vw - 40px)">
		<div class="tn-modal-header">
			<h3 class="tn-modal-title"><i class="fas fa-star" style="margin-right:8px;color:#d69e2e"></i>Recommend an Award</h3>
			<button class="tn-modal-close" aria-label="Close" id="tn-rec-close">&times;</button>
		</div>
		<div class="tn-modal-body">
			<div id="tn-rec-feedback" class="tn-feedback"></div>
			<form id="tn-rec-form" method="post" action="">
				<input type="hidden" name="AwardId" id="tn-rec-award-id" value="">
				<p class="tn-rec-target">Recommending <strong id="tn-rec-persona"></strong> for <strong id="tn-rec-award-name"></strong>.</p>
				<div class="tn-field" id="tn-rec-rank-row">
					<label>Rank <span class="tn-muted" style="font-weight:400;font-size:12px">&mdash; click to select</span></label>
					<div class="tn-rec-standing" id="tn-rec-standing"></div>
					<div class="tn-rank-pills" id="tn-rec-rank-pills" role="group" aria-label="Rank"></div>
					<input type="hidden" name="Rank" id="tn-rec-rank-val" value="">
				</div>
				<div class="tn-field">
					<label for="tn-rec-reason">Reason <span style="color:#e53e3e">*</span></label>
					<input type="text" name="Reason" id="tn-rec-reason" maxlength="400" placeholder="Why should this player receive this award?">
					<span class="tn-char-count" id="tn-rec-char-count">400 characters remaining</span>
				</div>
			</form>
		</div>
		<div class="tn-modal-footer">
			<button class="tn-btn tn-btn-ghost" id="tn-rec-cancel" type="button">Cancel</button>
			<button class="tn-btn tn-btn-primary" id="tn-rec-submit" type="button"><i class="fas fa-paper-plane"></i> Submit Recommendation</button>
		</div>
	</div>
</div>
<?php endif; ?>


<!-- =============================================
     Config + Scripts
     ============================================= -->
<script>
<?php
// #63 — Lazy-load the heaviest per-tab payload (BracketViz/Run match data).
// The full match set for EVERY bracket is the largest chunk embedded here and is
// only needed once the BracketViz/Run tab is opened. Ship bracketData WITHOUT the
// per-bracket Matches arrays (keeping keys, Bracket meta, and Participants that the
// collab loop, leaderboard, quick-add, and seeding read synchronously at load), plus
// a lightweight `_hasMatches` flag so the "default to Run tab" heuristic and
// firstBracketId() still work. Matches are fetched per bracket on first render via
// the existing refresh helper (see tnRenderBracketViz lazy-load guard) and cached.
$bracketDataLite = [];
foreach (($bracketData ?? []) as $__bid => $__bd) {
    $__copy = $__bd;
    $__copy['_hasMatches'] = !empty($__bd['Matches']) && count($__bd['Matches']) > 0;
    unset($__copy['Matches']);
    $bracketDataLite[$__bid] = $__copy;
}
?>
var TnConfig = {
	methodShort: <?= json_encode($methodShortMap) ?>,
	uir:                  <?= json_encode(UIR, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	httpService:          <?= json_encode(HTTP_SERVICE, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	tournamentId:         <?= $tid ?>,
	kingdomId:            <?= $tKingdomId ?>,
	searchKingdomId:      <?= $tSearchKingdomId ?>,
	kingdomName:          <?= json_encode($tKingdomName, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	parkId:               <?= $tParkId ?>,
	parkName:             <?= json_encode($tParkName, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	tournamentName:       <?= json_encode($tName, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	tournamentDescription:<?= json_encode($tDescription, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	tournamentDate:       <?= json_encode(($tDate && substr($tDate,0,10) !== '0000-00-00') ? substr($tDate,0,10) : '', JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	tournamentUrl:        <?= json_encode($tUrl, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	ecdId:                <?= $tECDId ?>,
	eventLabel:           <?= json_encode($tEventLabel, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	eventName:            <?= json_encode($tEventName, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	canManage:            <?= $canManage ? 'true' : 'false' ?>,
	canManageReeves:      <?= $canManageReeves ? 'true' : 'false' ?>,
	isOrganizerReeve:     <?= $isOrganizerReeve ? 'true' : 'false' ?>,
	isBracketRunner:      <?= $isBracketRunner ? 'true' : 'false' ?>,
	canRecommend:         <?= $canRecommend ? 'true' : 'false' ?>,
	canRecordResult:      <?= $canRecordResult ? 'true' : 'false' ?>,
	hasActiveBracket:     <?= $hasActiveBracket ? 'true' : 'false' ?>,
	spectator:            <?= $isSpectator ? 'true' : 'false' ?>,
	currentUserId:        <?= $tCurrentUserId ?>,
	loggedIn:             <?= $loggedIn ? 'true' : 'false' ?>,
	bracketData:          <?= json_encode($bracketDataLite, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	seedOrders:           <?= json_encode((object)($draw_seed_orders ?? []), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	methodLabels:         <?= json_encode($methodLabelMap, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	styleLabels:          <?= json_encode($styleLabelMap, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	standingsData:        <?= json_encode($standingsData, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	standingsPoints:      <?= json_encode($standingsPoints, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	leaderboard:          <?= json_encode($leaderboard ?? null, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	registrants:          <?= json_encode($registrants ?? [], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	registeredTeams:      <?= json_encode($registered_teams ?? [], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>,
	bracketNum:         <?= json_encode((object)$bracketNum) ?>,
};
</script>

<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/tournament/mobile.js?v=<?= filemtime(__DIR__ . '/script/tournament/mobile.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/revised.js?v=<?= filemtime(__DIR__ . '/script/revised.js') ?>"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/tournament-ironman.js?v=<?= filemtime(__DIR__ . '/script/tournament-ironman.js') ?>"></script>
<?php foreach ([
	'requests',
	'core',
	'standings',
	'bracket-forms',
	'autocomplete',
	'tournament-form',
	'roster',
	'assign',
	'bracket-cards',
	'bracket-view',
	'record-result',
	'next-up',
	'feedback',
	'sync',
	'people',
	'points',
	'bracket-actions',
	'enhance',
] as $tnScript): ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/tournament/<?= $tnScript ?>.js?v=<?= filemtime(__DIR__ . '/script/tournament/' . $tnScript . '.js') ?>"></script>
<?php endforeach; ?>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/tournament-quickbracket.js?v=<?= filemtime(__DIR__ . '/script/tournament-quickbracket.js') ?>"></script>
