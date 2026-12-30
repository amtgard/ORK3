<?php
/* Court Report — list of courts (with given awards) in a date range. */
$scope_qs = ($ScopeType === 'park')
	? ('ParkId=' . (int)$ParkId . ($KingdomId ? '&KingdomId=' . (int)$KingdomId : ''))
	: ('KingdomId=' . (int)$KingdomId);
?>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>

<style>
.cr-wrap { max-width: 980px; margin: 0 auto; padding: 16px; }
.cr-head { margin-bottom: 16px; }
.cr-head h1 { background: transparent; border: none; padding: 0; border-radius: 0; text-shadow: none; font-size: var(--ork-font-size-4xl); margin: 0 0 4px; color: var(--ork-text); }
.cr-sub { color: var(--ork-text-muted); font-size: var(--ork-font-size-base); }
.cr-filter { display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; background: var(--ork-bg-secondary); border: 1px solid var(--ork-divider); border-radius: var(--ork-radius-lg); padding: 12px 14px; margin-bottom: 18px; }
.cr-filter label { display: block; font-size: var(--ork-font-size-sm); color: var(--ork-text-secondary); margin-bottom: 4px; }
.cr-filter input[type=text] { padding: 7px 10px; border: 1px solid var(--ork-border-dark); border-radius: var(--ork-radius-md); font-size: var(--ork-font-size-md); }
.cr-btn { padding: 8px 16px; border: none; border-radius: var(--ork-radius-md); background: var(--ork-btn-primary-bg); color: var(--ork-text-on-accent); font-size: var(--ork-font-size-md); cursor: pointer; }
.cr-list { list-style: none; margin: 0; padding: 0; }
.cr-court { display: block; border: 1px solid var(--ork-divider); border-radius: var(--ork-radius-lg); padding: 14px 16px; margin-bottom: 10px; text-decoration: none; color: inherit; transition: box-shadow .15s, border-color .15s; }
.cr-court:hover { border-color: var(--ork-link); box-shadow: var(--ork-shadow-card-hover); }
.cr-court-top { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; }
.cr-court-name { font-weight: 600; font-size: var(--ork-font-size-xl); }
.cr-court-date { color: var(--ork-text-muted); font-size: var(--ork-font-size-base); white-space: nowrap; }
.cr-court-meta { color: var(--ork-text-muted); font-size: var(--ork-font-size-base); margin-top: 4px; }
.cr-badge { display: inline-block; background: var(--ork-alert-info-bg); color: var(--ork-text-info); border-radius: var(--ork-radius-2xl); padding: 2px 10px; font-size: var(--ork-font-size-sm); font-weight: 600; }
.cr-empty { text-align: center; color: var(--ork-text-muted); padding: 40px 20px; border: 1px dashed var(--ork-border-dark); border-radius: var(--ork-radius-lg); }
html[data-theme="dark"] .cr-sub, html[data-theme="dark"] .cr-court-date, html[data-theme="dark"] .cr-court-meta { color: var(--ork-text-muted); }
html[data-theme="dark"] .cr-filter { background: var(--ork-bg-secondary); border-color: var(--ork-divider); }
html[data-theme="dark"] .cr-filter label { color: var(--ork-text-secondary); }
html[data-theme="dark"] .cr-filter input[type=text] { background: var(--ork-input-bg); border-color: var(--ork-input-border); color: var(--ork-text-strong); }
html[data-theme="dark"] .cr-court { border-color: var(--ork-divider); background: var(--ork-card-bg); }
html[data-theme="dark"] .cr-court:hover { border-color: var(--ork-link); }
html[data-theme="dark"] .cr-badge { background: var(--ork-bg-tertiary); color: var(--ork-text-info); }
html[data-theme="dark"] .cr-empty { border-color: var(--ork-divider); color: var(--ork-text-muted); }
/* orkui.css ships html[data-theme="dark"] h1 (0,1,2) with a #374151 pill box, which
   outranks a plain .cr-head h1 (0,1,1) — so the reset has to be repeated here with the
   extra class component or the public title renders boxed in dark mode. */
html[data-theme="dark"] .cr-head h1 { background: none; border: none; padding: 0; border-radius: 0; text-shadow: none; color: var(--ork-text-strong); }

/* Phones: the filter row's side-by-side fields and the court card's baseline-aligned
   name/date both overflow 390px. Stack them and give the controls a 44px hit area. */
@media (max-width: 600px) {
	.cr-wrap { padding: 12px; }
	.cr-head h1 { font-size: var(--ork-font-size-3xl); }
	.cr-filter { display: block; padding: 12px; }
	.cr-filter > div { margin-bottom: 10px; }
	.cr-filter input[type=text] { width: 100%; box-sizing: border-box; padding: 12px 10px; }
	.cr-btn { width: 100%; padding: 14px 16px; }
	.cr-court { padding: 13px 14px; }
	.cr-court-top { display: block; }
	.cr-court-date { display: block; white-space: normal; margin-top: 2px; }
	.cr-court-meta { margin-top: 6px; }
}
</style>

<div class="cr-wrap">
	<div class="cr-head">
		<h1><i class="fas fa-gavel" style="margin-right:8px;color:var(--ork-link)"></i>Court Report</h1>
		<div class="cr-sub"><?= htmlspecialchars($LocationName) ?> · confirmed awards given at court</div>
	</div>

	<form class="cr-filter" method="get" action="<?= UIR ?>Reports/courts">
		<input type="hidden" name="Route" value="Reports/courts">
		<?php if ($ScopeType === 'park'): ?>
			<input type="hidden" name="ParkId" value="<?= (int)$ParkId ?>">
			<?php if ($KingdomId): ?><input type="hidden" name="KingdomId" value="<?= (int)$KingdomId ?>"><?php endif; ?>
		<?php else: ?>
			<input type="hidden" name="KingdomId" value="<?= (int)$KingdomId ?>">
		<?php endif; ?>
		<div>
			<label>From</label>
			<input type="text" id="cr-from" name="From" autocomplete="off" value="<?= htmlspecialchars($From) ?>">
		</div>
		<div>
			<label>Until</label>
			<input type="text" id="cr-until" name="Until" autocomplete="off" value="<?= htmlspecialchars($Until) ?>">
		</div>
		<button type="submit" class="cr-btn"><i class="fas fa-search" style="margin-right:5px"></i>Search</button>
	</form>

	<?php if (empty($Courts)): ?>
		<div class="cr-empty">No courts with confirmed awards in this date range.</div>
	<?php else: ?>
		<ul class="cr-list">
			<?php foreach ($Courts as $c): ?>
				<?php
					$detail = UIR . 'Reports/court&CourtId=' . (int)$c['CourtId'] . '&' . $scope_qs;
					if ($From)  $detail .= '&From='  . rawurlencode($From);
					if ($Until) $detail .= '&Until=' . rawurlencode($Until);
					$court_scope = ($c['ParkId'] > 0) ? ($c['ParkName'] ?? 'Park court') : 'Kingdom court';
				?>
				<a class="cr-court" href="<?= htmlspecialchars($detail) ?>">
					<div class="cr-court-top">
						<span class="cr-court-name"><?= htmlspecialchars($c['Name']) ?></span>
						<span class="cr-court-date"><?= $c['CourtDate'] ? date('F j, Y', strtotime($c['CourtDate'])) : 'Date TBD' ?></span>
					</div>
					<div class="cr-court-meta">
						<span class="cr-badge"><?= (int)$c['GivenCount'] ?> award<?= $c['GivenCount'] == 1 ? '' : 's' ?></span>
						&nbsp; <?= htmlspecialchars($court_scope) ?>
						<?php if (!empty($c['EventName'])): ?> · <?= htmlspecialchars($c['EventName']) ?><?php endif; ?>
					</div>
				</a>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</div>

<script>
(function() {
	flatpickr('#cr-from',  { dateFormat: 'Y-m-d', altInput: true, altFormat: 'F j, Y' });
	flatpickr('#cr-until', { dateFormat: 'Y-m-d', altInput: true, altFormat: 'F j, Y' });
})();
</script>
