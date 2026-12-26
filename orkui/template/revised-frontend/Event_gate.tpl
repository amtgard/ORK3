<?php
/**
 * Gate Mode (Event/gate/{event}/{occurrence}). script/event-gate.js draws everything below
 * the header; it is given the fixed facts here and asks EventGateAjax/state for the rest.
 */
$ev = $Gate['Event'];
$gateClasses = array_values(array_filter($GateClasses ?? [], fn ($c) => is_array($c) && !empty($c['ClassId']) && !empty($c['Active'])));
$gateConfig = [
	'uir' => UIR,
	'path' => $ev['EventId'] . '/' . $ev['DetailId'],
	'eventName' => $ev['Name'],
	'eventDate' => date('Y-m-d', strtotime($ev['EventStart'])),
	'ended' => $ev['Ended'],
	'checkinOpen' => $ev['CheckinOpen'],
	'checkinOpensLabel' => $ev['CheckinOpensLabel'],
	'ticketTypes' => $Gate['TicketTypes'],
	'parks' => $Gate['Parks'],
	'classes' => array_map(fn ($c) => ['id' => (int)$c['ClassId'], 'name' => (string)$c['Name']], $gateClasses),
];
$eventUrl = UIR . 'Event/detail/' . $ev['EventId'] . '/' . $ev['DetailId'];
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(__DIR__ . '/../default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/event-gate.css?v=<?= filemtime(__DIR__ . '/style/event-gate.css') ?>">
<div class="rp-root gt" id="gt">
	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-door-open rp-header-icon" aria-hidden="true"></i>
				<h1 class="rp-header-title">Gate Mode</h1>
			</div>
			<div class="rp-header-scope">
				<a class="rp-scope-chip" href="<?= $eventUrl ?>"><i class="fas fa-calendar-day" aria-hidden="true"></i> <span><span class="rp-scope-chip-label">Event:</span> <?= htmlspecialchars($ev['Name']) ?></span></a>
				<span class="rp-scope-chip gt-sync" id="gt-sync" role="status">Loading…</span>
			</div>
		</div>
		<div class="rp-header-actions">
			<a class="rp-btn-ghost" href="<?= $eventUrl ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back</a>
			<button type="button" class="rp-btn-ghost" id="gt-newcomer"><i class="fas fa-user-plus" aria-hidden="true"></i> New player</button>
			<button type="button" class="rp-btn-ghost" data-tip="Learn more about Gate Mode in the ORK help library." aria-label="Learn more about Gate Mode in the ORK help library." onclick="if(window.orkDocOpen)orkDocOpen('gate-mode')"><i class="fa-brands fa-readme" aria-hidden="true"></i> Help</button>
		</div>
	</div>
	<div class="rp-context" id="gt-context">
		<i class="fas fa-info-circle rp-context-icon" aria-hidden="true"></i>
		<span id="gt-hint">Open someone's card to check them in or record what they paid. Every device at the gate stays in step.</span>
		<span id="gt-notice" role="status" hidden></span>
	</div>
	<div class="rp-stats-row" id="gt-counts">
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-user-check" aria-hidden="true"></i></div>
			<div class="rp-stat-number" id="gt-n-here">&mdash;</div>
			<div class="rp-stat-label">Here</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-hourglass-half" aria-hidden="true"></i></div>
			<div class="rp-stat-number" id="gt-n-due">&mdash;</div>
			<div class="rp-stat-label">Expected</div>
		</div>
		<div class="rp-stat-card">
			<div class="rp-stat-icon"><i class="fas fa-receipt" aria-hidden="true"></i></div>
			<div class="rp-stat-number" id="gt-n-paid">&mdash;</div>
			<div class="rp-stat-label">Recorded</div>
		</div>
	</div>
	<div class="rp-body">
		<div class="rp-table-area">
		<div class="gt-tabs" role="tablist">
			<button type="button" role="tab" data-tab="arrivals" aria-selected="true"><i class="fas fa-users" aria-hidden="true"></i> Arrivals</button>
			<button type="button" role="tab" data-tab="payments" aria-selected="false"><i class="fas fa-receipt" aria-hidden="true"></i> Payments</button>
		</div>
		<section id="gt-arrivals">
			<div class="gt-search">
				<i class="fas fa-search" aria-hidden="true"></i>
				<input type="search" id="gt-q" placeholder="Find anyone by name" aria-label="Find anyone by name" autocomplete="off" autocapitalize="off" spellcheck="false">
			</div>
			<div class="rp-filter-pills gt-filters" id="gt-filters">
				<button type="button" class="rp-filter-pill active" data-filter="due" aria-pressed="true">Not here yet</button>
				<button type="button" class="rp-filter-pill" data-filter="here" aria-pressed="false">Here</button>
				<button type="button" class="rp-filter-pill" data-filter="all" aria-pressed="false">Everyone</button>
			</div>
			<div class="gt-rows" id="gt-rows"></div>
			<div class="gt-rows" id="gt-others"></div>
		</section>
		<section id="gt-payments" hidden></section>
		</div>
		<aside class="rp-sidebar rp-sidebar-wide gt-card" id="gt-card" aria-live="polite" hidden></aside>
	</div>
	<div class="gt-toast" id="gt-toast" role="status" hidden></div>
	<div class="gt-modal" id="gt-modal" role="dialog" aria-modal="true" aria-labelledby="gt-modal-title" hidden></div>
</div>
<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script>window.GateConfig = <?= json_encode($gateConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-gate.js?v=<?= filemtime(__DIR__ . '/script/event-gate.js') ?>"></script>
