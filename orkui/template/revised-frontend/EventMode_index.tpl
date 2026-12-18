<?php
/**
 * Event Mode shell (DESIGN §5–§10, §14). Server renders every section for the no-JS
 * case; evm-app.js replaces the content of each `.evm-body-{tab}` container and keeps
 * the heading. All organiser text goes through htmlspecialchars; the description is the
 * pre-rendered, sanitised DescriptionHtml.
 */
if (!function_exists('evm_h')) {
	function evm_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
	function evm_ts($naive) { $t = strtotime((string)$naive); return $t ? $t : 0; }
	function evm_time($naive) { $t = evm_ts($naive); return $t ? strtolower(date('g:ia', $t)) : ''; }
	function evm_day($naive) { $t = evm_ts($naive); return $t ? date('D j M', $t) : ''; }
	function evm_money($c) { return ((float)$c) > 0 ? '$' . rtrim(rtrim(number_format((float)$c, 2), '0'), '.') : 'Free'; }
	function evm_cat_style($cats, $name) {
		if (!isset($cats[$name])) { return ''; }
		$c = $cats[$name];
		return ' style="--cat:' . evm_h($c['Color']) . ';--cat-bg:' . evm_h($c['Bg']) . ';--cat-dark:' . evm_h($c['ColorDark'])
			. ';--cat-bg-dark:' . evm_h($c['BgDark']) . ';--cat-bold:' . evm_h($c['Bold']) . '"';
	}
	function evm_empty($icon, $title, $text = '') {
		echo '<div class="evm-empty"><i class="fas ' . evm_h($icon) . ' evm-empty-icon" aria-hidden="true"></i>'
			. '<div class="evm-empty-title">' . evm_h($title) . '</div>'
			. ($text !== '' ? '<div class="evm-empty-text">' . evm_h($text) . '</div>' : '') . '</div>';
	}
}

$P       = is_array($EventMode ?? null) ? $EventMode : [];
$ev      = $P['Event']    ?? [];
$venue   = $P['Venue']    ?? [];
$sched   = $P['Schedule'] ?? [];
$cats    = (array)($P['Categories'] ?? []);
$staff   = $P['Staff']    ?? [];
$fees    = $P['Fees']     ?? [];
$links   = $P['Links']    ?? [];
$counts  = $P['Counts']   ?? ['Going' => 0, 'Interested' => 0, 'Here' => 0];
$roster  = $P['Roster']   ?? [];
$me      = $P['Me']       ?? [];
$isDraft = ($ev['Status'] ?? 'published') !== 'published';

// Server clock: only the initial pill / default day. JS corrects with the device clock.
$state = EventMode::State($ev['Start'] ?? '', $ev['End'] ?? '', date('Y-m-d H:i'));
$pillText = $state === 'live' ? 'LIVE' : ($state === 'ended' ? 'ENDED' : 'UPCOMING');
$sub = $state === 'ended' ? 'Ended ' . evm_day($ev['End'] ?? '') : ($state === 'live' ? 'Happening now' : 'Starts ' . evm_day($ev['Start'] ?? '') . ', ' . evm_time($ev['Start'] ?? ''));

$detailKey = (int)($ev['DetailId'] ?? 0);
$exitUrl   = UIR . 'Event/detail/' . (int)($ev['EventId'] ?? 0) . '/' . $detailKey;
$assetVer  = function ($rel) { $f = DIR_TEMPLATE . 'revised-frontend/script/' . $rel; return file_exists($f) ? filemtime($f) : 0; };

// Agenda: all days flat, grouped by day then start time.
$byDay = [];
foreach ($sched as $it) { $byDay[substr((string)$it['StartTime'], 0, 10)][] = $it; }
ksort($byDay);
$meals = array_values(array_filter($sched, function ($it) {
	return trim((string)$it['Menu']) !== '' || $it['Category'] === 'Feast and Food' || $it['SecondaryCategory'] === 'Feast and Food';
}));
?>
<?php
$hasBanner = !empty($ev['BannerUrl']);
$hasMast   = $hasBanner || !empty($ev['HeraldryUrl']);
$mastDates = evm_day($ev['Start'] ?? '') . ' ' . evm_time($ev['Start'] ?? '') . ' – ' . evm_day($ev['End'] ?? '') . ' ' . evm_time($ev['End'] ?? '');
?>
<header class="evm-appbar">
	<div class="evm-appbar-inner">
		<a class="evm-appbar-back" href="<?= evm_h(UIR) ?>" aria-label="Back to the ORK"><i class="fas fa-chevron-left" aria-hidden="true"></i><span>ORK</span></a>
		<div class="evm-appbar-title">
			<span class="evm-appbar-name"><?= evm_h($ev['Name'] ?? '') ?></span>
			<span class="evm-appbar-sub"><?= evm_h($sub) ?></span>
		</div>
		<span class="evm-pill evm-pill-<?= evm_h($state) ?>"><?php if ($state === 'live') : ?><span class="evm-live-dot" aria-hidden="true"></span><?php endif; ?><?= evm_h($pillText) ?></span>
		<button type="button" class="evm-appbar-menu" aria-haspopup="menu" aria-expanded="false" aria-label="Event Mode menu"><i class="fas fa-ellipsis-vertical" aria-hidden="true"></i></button>
	</div>
</header>

<div id="evm-status" class="evm-status<?= $isDraft ? ' evm-is-draft' : '' ?>" role="status" aria-live="polite"><?php if ($isDraft) : ?>Draft &mdash; only staff can see this event<?php endif; ?></div>

<main id="evm-main" class="evm-main" data-uir="<?= evm_h(UIR) ?>" data-detail="<?= $detailKey ?>"<?= !empty($EventModeWelcome) ? ' data-welcome="1"' : '' ?>>

	<?php if ($hasMast) : ?>
	<div class="evm-masthead <?= $hasBanner ? 'evm-masthead-banner' : 'evm-masthead-plate' ?>"<?php if ($hasBanner) : ?> style="background-image:url('<?= evm_h($ev['BannerUrl']) ?>');background-position:<?= (int)($ev['BannerOffsetX'] ?? 50) ?>% <?= (int)($ev['BannerOffsetY'] ?? 50) ?>%"<?php endif; ?>>
		<?php if (!empty($ev['HeraldryUrl'])) : ?><img class="evm-masthead-heraldry" src="<?= evm_h($ev['HeraldryUrl']) ?>" alt="" width="72" height="72"><?php endif; ?>
		<div class="evm-masthead-text">
			<div class="evm-masthead-name"><?= evm_h($ev['Name'] ?? '') ?></div>
			<div class="evm-masthead-meta"><?= evm_h($mastDates) ?></div>
		</div>
	</div>
	<?php endif; ?>

	<section id="evm-sec-today" class="evm-section" aria-labelledby="evm-h-today">
		<h2 id="evm-h-today" class="evm-section-title" tabindex="-1">Today</h2>
		<div class="evm-body-today">
			<?php if (!$hasMast) : ?>
			<div class="evm-hero"<?php if (!empty($ev['BannerUrl'])) : ?> style="background-image:url('<?= evm_h($ev['BannerUrl']) ?>');background-position:<?= (int)$ev['BannerOffsetX'] ?>% <?= (int)$ev['BannerOffsetY'] ?>%"<?php endif; ?>>
				<?php if (!empty($ev['HeraldryUrl'])) : ?><img class="evm-hero-heraldry" src="<?= evm_h($ev['HeraldryUrl']) ?>" alt="" width="64" height="64"><?php endif; ?>
				<div class="evm-hero-name"><?= evm_h($ev['Name'] ?? '') ?></div>
				<div class="evm-hero-meta"><?= evm_h(evm_day($ev['Start'] ?? '') . ' ' . evm_time($ev['Start'] ?? '') . ' – ' . evm_day($ev['End'] ?? '') . ' ' . evm_time($ev['End'] ?? '')) ?></div>
			</div>
			<?php endif; ?>

			<div class="evm-card evm-status-card">
				<?php if (!empty($me['SignedIn'])) : ?>
					<div class="evm-status-row">Signed in<?= !empty($me['ClassName']) ? ' as ' . evm_h($me['ClassName']) : '' ?></div>
				<?php else : ?>
					<div class="evm-status-row">Not signed in yet</div>
					<div class="evm-empty-text">Scan the sign-in code at gate, or ask a staffer.</div>
				<?php endif; ?>
				<?php if (empty($me['Waivered'])) : ?><div class="evm-status-row">No waiver on file &mdash; ask at gate</div><?php endif; ?>
				<?php if (!empty($me['IsStaff'])) : ?><div class="evm-status-row">You&rsquo;re staff: <?= evm_h($me['StaffRole']) ?></div><?php endif; ?>
				<div class="evm-rsvp">
					<?php foreach (['going' => 'Going', 'interested' => 'Interested', '' => 'Not going'] as $k => $label) : ?>
						<button type="button" class="evm-rsvp-opt" disabled aria-pressed="<?= ($me['Rsvp'] ?? '') === (string)$k ? 'true' : 'false' ?>"><?= evm_h($label) ?></button>
					<?php endforeach; ?>
				</div>
				<noscript><div class="evm-empty-text">Turn on JavaScript to change your RSVP &mdash; or use the <a href="<?= evm_h($exitUrl) ?>">event page</a>.</div></noscript>
			</div>
			<div class="evm-counts"><span><?= (int)$counts['Going'] ?> going</span> &middot; <span><?= (int)$counts['Interested'] ?> interested</span> &middot; <span><?= (int)$counts['Here'] ?> here</span></div>
		</div>
	</section>

	<section id="evm-sec-agenda" class="evm-section" aria-labelledby="evm-h-agenda">
		<h2 id="evm-h-agenda" class="evm-section-title" tabindex="-1">Agenda</h2>
		<div class="evm-body-agenda">
			<?php if (!$sched) : evm_empty('fa-calendar', 'The schedule hasn\'t been posted yet.', 'Organisers add it on the event page. Check back soon.'); endif; ?>
			<?php foreach ($byDay as $day => $items) : ?>
				<div class="evm-group">
					<div class="evm-group-time"><?= evm_h(evm_day($day . ' 00:00')) ?></div>
					<?php foreach ($items as $it) : ?>
						<div class="evm-item" data-id="<?= (int)$it['EventScheduleId'] ?>"<?= evm_cat_style($cats, $it['Category']) ?>>
							<span class="evm-item-bar"></span>
							<div class="evm-item-open">
								<span class="evm-item-title"><?= evm_h($it['Title']) ?></span>
								<span class="evm-item-meta"><?= evm_h(evm_time($it['StartTime']) . ' – ' . evm_time($it['EndTime'])) ?><?= $it['Location'] !== '' ? ' &middot; ' . evm_h($it['Location']) : '' ?></span>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endforeach; ?>
		</div>
	</section>

	<section id="evm-sec-feast" class="evm-section" aria-labelledby="evm-h-feast">
		<h2 id="evm-h-feast" class="evm-section-title" tabindex="-1">Feast</h2>
		<div class="evm-body-feast">
			<?php if (!$meals) : evm_empty('fa-utensils', 'No meals posted for this event.'); endif; ?>
			<?php foreach ($meals as $m) : ?>
				<div class="evm-card evm-meal"<?= evm_cat_style($cats, 'Feast and Food') ?>>
					<h3 class="evm-card-title"><?= evm_h($m['Title']) ?></h3>
					<div class="evm-item-meta"><?= evm_h(evm_day($m['StartTime']) . ' ' . evm_time($m['StartTime']) . ' – ' . evm_time($m['EndTime'])) ?><?= $m['Location'] !== '' ? ' &middot; ' . evm_h($m['Location']) : '' ?> &middot; <?= evm_h(evm_money($m['Cost'])) ?></div>
					<?php if (trim($m['Menu']) !== '') : ?><div class="evm-meal-menu"><?= nl2br(evm_h($m['Menu'])) ?></div><?php endif; ?>
					<?php if (trim($m['Dietary']) !== '') : ?><div class="evm-meal-row">Dietary: <?= evm_h($m['Dietary']) ?></div><?php endif; ?>
					<?php if (trim($m['Allergens']) !== '') : ?><div class="evm-meal-allergens">Allergens: <?= evm_h($m['Allergens']) ?></div><?php endif; ?>
				</div>
			<?php endforeach; ?>
			<?php if ($meals) : ?><p class="evm-empty-text">Allergen notes come from the feast staff. If in doubt, ask them before you eat.</p><?php endif; ?>
			<?php $labels = $me['Dietary']['Labels'] ?? []; ?>
			<div class="evm-card evm-diet">
				<h3 class="evm-card-title">Your dietary profile</h3>
				<?php if ($labels) : ?><div><?= evm_h(implode(' · ', $labels)) ?></div>
				<?php else : ?><div>You haven&rsquo;t set dietary preferences.</div><?php endif; ?>
				<a href="<?= evm_h(UIR . 'Player/profile/' . (int)($me['MundaneId'] ?? 0)) ?>">Edit on your profile</a>
			</div>
		</div>
	</section>

	<section id="evm-sec-people" class="evm-section" aria-labelledby="evm-h-people">
		<h2 id="evm-h-people" class="evm-section-title" tabindex="-1">People</h2>
		<div class="evm-body-people">
			<h3 class="evm-card-title">Who&rsquo;s here (<?= count($roster) ?>)</h3>
			<?php if (!$roster) : evm_empty('fa-users', 'No one\'s signed in yet.'); endif; ?>
			<?php foreach ($roster as $r) : ?>
				<div class="evm-person">
					<span class="evm-person-name"><?= evm_h($r['Persona']) ?></span>
					<span class="evm-person-meta"><?= evm_h(trim($r['KingdomAbbr'] . ($r['ParkAbbr'] !== '' ? ' · ' . $r['ParkAbbr'] : '') . ($r['ClassName'] !== '' ? ' · ' . $r['ClassName'] : ''), ' ·')) ?></span>
					<?php if (!empty($r['IsStaff'])) : ?><span class="evm-badge evm-badge-staff">STAFF</span><?php endif; ?>
				</div>
			<?php endforeach; ?>
			<p class="evm-empty-text">Only players signed in to this event are listed. Visible to logged-in ORK players.</p>
			<h3 class="evm-card-title">Staff</h3>
			<?php if (!$staff) : evm_empty('fa-user-shield', 'No staff listed.'); endif; ?>
			<?php foreach ($staff as $s) : ?>
				<div class="evm-person"><span class="evm-person-name"><?= evm_h($s['Persona']) ?></span> <span class="evm-staff-role"><?= evm_h($s['RoleName']) ?></span></div>
			<?php endforeach; ?>
		</div>
	</section>

	<section id="evm-sec-info" class="evm-section" aria-labelledby="evm-h-info">
		<h2 id="evm-h-info" class="evm-section-title" tabindex="-1">Info</h2>
		<div class="evm-body-info">
			<?php if (trim((string)($ev['DescriptionHtml'] ?? '')) !== '') : ?>
				<div class="evm-card evm-info-about"><h3 class="evm-card-title">About</h3><div><?= $ev['DescriptionHtml'] /* pre-sanitised by ork_markdown_safe */ ?></div></div>
			<?php endif; ?>
			<div class="evm-card evm-info-when"><h3 class="evm-card-title">When</h3>
				<div><?= evm_h(evm_day($ev['Start'] ?? '') . ' ' . evm_time($ev['Start'] ?? '') . ' – ' . evm_day($ev['End'] ?? '') . ' ' . evm_time($ev['End'] ?? '')) ?></div></div>
			<?php
			$addr = trim(implode(', ', array_filter([$venue['Address'] ?? '', $venue['City'] ?? '', trim(($venue['Province'] ?? '') . ' ' . ($venue['PostalCode'] ?? ''))])));
			$mapHref = !empty($venue['MapLink']) ? $venue['MapLink'] : ($addr !== '' ? 'https://maps.google.com/maps?q=' . rawurlencode($addr) : '');
			?>
			<div class="evm-card evm-info-where"><h3 class="evm-card-title">Where</h3>
				<?php if (($venue['AtParkName'] ?? '') === '' && $addr === '') : ?><div>Location not posted.</div><?php else : ?>
					<?php if (($venue['AtParkName'] ?? '') !== '') : ?><strong><?= evm_h($venue['AtParkName']) ?></strong><br><?php endif; ?>
					<?= evm_h($addr) ?>
				<?php endif; ?>
				<div class="evm-sheet-actions">
					<?php if ($mapHref !== '') : ?><a class="evm-btn" href="<?= evm_h($mapHref) ?>" target="_blank" rel="noopener">Open in Maps</a><?php endif; ?>
					<?php if (!empty($venue['MapUrl'])) : ?><a class="evm-btn" href="<?= evm_h($venue['MapUrl']) ?>" target="_blank" rel="noopener"><?= evm_h($venue['MapUrlName'] !== '' ? $venue['MapUrlName'] : 'Site map') ?></a><?php endif; ?>
				</div>
			</div>
			<?php if ($fees || (float)($ev['Price'] ?? 0) > 0) : ?>
				<div class="evm-card evm-info-fees"><h3 class="evm-card-title">Admission</h3>
					<?php if ($fees) : foreach ($fees as $f) : ?><div class="evm-meal-row"><span><?= evm_h($f['AdmissionType']) ?></span> <span><?= evm_h(evm_money($f['Cost'])) ?></span></div><?php endforeach;
					else : ?><div class="evm-meal-row"><span>Admission</span> <span><?= evm_h(evm_money($ev['Price'])) ?></span></div><?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ($links || !empty($ev['Url'])) : ?>
				<div class="evm-card evm-info-links"><h3 class="evm-card-title">Links</h3>
					<?php if (!empty($ev['Url'])) : ?><a href="<?= evm_h($ev['Url']) ?>" target="_blank" rel="noopener noreferrer"><i class="fas fa-link" aria-hidden="true"></i> <?= evm_h($ev['UrlName'] !== '' ? $ev['UrlName'] : 'Event website') ?></a><br><?php endif; ?>
					<?php foreach ($links as $l) : ?><a href="<?= evm_h($l['Url']) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= evm_h($l['Title']) ?> (opens in a new tab)"><i class="fas <?= evm_h($l['Icon']) ?>" aria-hidden="true"></i> <?= evm_h($l['Title']) ?></a><br><?php endforeach; ?>
				</div>
			<?php endif; ?>
			<div class="evm-card evm-info-host"><h3 class="evm-card-title">Hosted by</h3>
				<?php if (!empty($ev['Kingdom']['Id'])) : ?><a href="<?= evm_h(UIR . 'Kingdom/profile/' . (int)$ev['Kingdom']['Id']) ?>"><?= evm_h($ev['Kingdom']['Name']) ?></a><?php endif; ?>
				<?php if (!empty($ev['Park']['Id'])) : ?> &middot; <a href="<?= evm_h(UIR . 'Park/profile/' . (int)$ev['Park']['Id']) ?>"><?= evm_h($ev['Park']['Name']) ?></a><?php endif; ?>
			</div>
			<div class="evm-sheet-actions"><a class="evm-btn" href="<?= evm_h($exitUrl) ?>">Open full event page</a></div>
		</div>
	</section>
</main>

<div id="evm-sheet" class="evm-sheet" hidden></div>
<div id="evm-toast" class="evm-toast" role="status" aria-live="polite"></div>

<nav class="evm-tabbar" aria-label="Event Mode sections">
	<a class="evm-tab" href="#today" aria-current="page"><i class="fas fa-house evm-tab-icon" aria-hidden="true"></i><span class="evm-tab-label">Today</span></a>
	<a class="evm-tab" href="#agenda"><i class="fas fa-calendar-days evm-tab-icon" aria-hidden="true"></i><span class="evm-tab-label">Agenda</span></a>
	<a class="evm-tab" href="#feast"><i class="fas fa-utensils evm-tab-icon" aria-hidden="true"></i><span class="evm-tab-label">Feast</span></a>
	<a class="evm-tab" href="#people"><i class="fas fa-users evm-tab-icon" aria-hidden="true"></i><span class="evm-tab-label">People</span></a>
	<a class="evm-tab" href="#info"><i class="fas fa-circle-info evm-tab-icon" aria-hidden="true"></i><span class="evm-tab-label">Info</span></a>
</nav>

<script type="application/json" id="evm-data"><?= json_encode($P, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-board/evb-core.js?v=<?= $assetVer('event-board/evb-core.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-mode/evm-core.js?v=<?= $assetVer('event-mode/evm-core.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-mode/evm-app.js?v=<?= $assetVer('event-mode/evm-app.js') ?>" defer></script>
