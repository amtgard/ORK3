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
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/event-gate.css?v=<?= filemtime(__DIR__ . '/style/event-gate.css') ?>">
<div class="gt" id="gt">
	<header class="gt-head">
		<div class="gt-title">
			<a href="<?= UIR ?>Event/detail/<?= $ev['EventId'] ?>/<?= $ev['DetailId'] ?>" aria-label="Back to the event"><i class="fas fa-arrow-left"></i></a>
			<h1><?= htmlspecialchars($ev['Name']) ?></h1>
			<span class="gt-sync" id="gt-sync" role="status">Loading…</span>
		</div>
		<div class="gt-counts" id="gt-counts"></div>
		<div class="gt-notice" id="gt-notice" hidden></div>
	</header>
	<nav class="gt-tabs" role="tablist">
		<button type="button" role="tab" data-tab="arrivals" aria-selected="true"><i class="fas fa-users"></i> Arrivals</button>
		<button type="button" role="tab" data-tab="payments" aria-selected="false"><i class="fas fa-receipt"></i> Payments</button>
		<button type="button" class="gt-new" id="gt-newcomer"><i class="fas fa-user-plus"></i> New player</button>
	</nav>
	<div class="gt-body">
		<section class="gt-list" id="gt-arrivals">
			<div class="gt-search">
				<i class="fas fa-search" aria-hidden="true"></i>
				<input type="search" id="gt-q" placeholder="Find anyone by name" aria-label="Find anyone by name" autocomplete="off" autocapitalize="off" spellcheck="false">
			</div>
			<div class="gt-filters" id="gt-filters">
				<button type="button" data-filter="due" aria-pressed="true">Not here yet</button>
				<button type="button" data-filter="here" aria-pressed="false">Here</button>
				<button type="button" data-filter="all" aria-pressed="false">Everyone</button>
			</div>
			<div class="gt-rows" id="gt-rows"></div>
			<div class="gt-rows" id="gt-others"></div>
		</section>
		<section class="gt-list" id="gt-payments" hidden></section>
		<aside class="gt-card" id="gt-card" aria-live="polite" hidden></aside>
	</div>
	<div class="gt-toast" id="gt-toast" role="status" hidden></div>
	<div class="gt-modal" id="gt-modal" role="dialog" aria-modal="true" aria-labelledby="gt-modal-title" hidden></div>
</div>
<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script>window.GateConfig = <?= json_encode($gateConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/event-gate.js?v=<?= filemtime(__DIR__ . '/script/event-gate.js') ?>"></script>
