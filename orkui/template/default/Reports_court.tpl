<?php
/* Court Report — one court's confirmed (given) awards. */
$c = $Court;
?>
<style>
.cr-wrap { max-width: 980px; margin: 0 auto; padding: 16px; }
.cr-back { display: inline-block; margin-bottom: 14px; color: var(--ork-link); text-decoration: none; font-size: var(--ork-font-size-base); }
.cr-back:hover { text-decoration: underline; }
.cr-head h1 { background: transparent; border: none; padding: 0; border-radius: 0; text-shadow: none; font-size: var(--ork-font-size-4xl); margin: 0 0 4px; color: var(--ork-text); }
.cr-sub { color: var(--ork-text-muted); font-size: var(--ork-font-size-base); margin-bottom: 18px; }
.cr-table { width: 100%; border-collapse: collapse; }
.cr-table th { text-align: left; font-size: var(--ork-font-size-sm); text-transform: uppercase; letter-spacing: .04em; color: var(--ork-text-muted); border-bottom: 2px solid var(--ork-divider); padding: 8px 10px; }
.cr-table td { padding: 10px; border-bottom: 1px solid var(--ork-divider); font-size: var(--ork-font-size-md); vertical-align: top; }
.cr-recipient a { color: var(--ork-text); font-weight: 600; text-decoration: none; }
.cr-recipient a:hover { text-decoration: underline; }
.cr-giver a { color: var(--ork-text); text-decoration: none; }
.cr-giver a:hover { text-decoration: underline; }
.cr-rank { color: var(--ork-text-muted); font-size: var(--ork-font-size-sm); margin-left: 6px; }
.cr-comment { color: var(--ork-text-secondary); }
.cr-artisan { display: block; font-size: var(--ork-font-size-base); }
.cr-artisan-role { color: var(--ork-text-muted); }
.cr-maker { display: block; font-size: var(--ork-font-size-sm); color: var(--ork-text-muted); }
.cr-none { color: var(--ork-text-hint); font-style: italic; }
.cr-empty { text-align: center; color: var(--ork-text-muted); padding: 40px 20px; border: 1px dashed var(--ork-border-dark); border-radius: var(--ork-radius-lg); }
html[data-theme="dark"] .cr-sub, html[data-theme="dark"] .cr-rank, html[data-theme="dark"] .cr-maker, html[data-theme="dark"] .cr-artisan-role { color: var(--ork-text-muted); }
html[data-theme="dark"] .cr-table th { color: var(--ork-text-muted); border-color: var(--ork-divider); }
html[data-theme="dark"] .cr-back { color: var(--ork-link); }
html[data-theme="dark"] .cr-table td { border-color: var(--ork-divider); }
/* Qualified with #theme_container so these outrank default.theme's
   `html[data-theme="dark"] #theme_container a { color:#63b3ed }` (1,1,2) — an
   unqualified `html[data-theme="dark"] .cr-giver a` is only (0,2,2) and loses,
   same gotcha reports.css records at its .rp-scope-chip dark rule. */
html[data-theme="dark"] #theme_container .cr-recipient a { color: var(--ork-text-strong); }
html[data-theme="dark"] #theme_container .cr-giver a { color: var(--ork-text-strong); }
html[data-theme="dark"] .cr-comment { color: var(--ork-text-secondary); }
html[data-theme="dark"] .cr-none { color: var(--ork-text-muted); }
html[data-theme="dark"] .cr-empty { border-color: var(--ork-divider); color: var(--ork-text-muted); }
/* orkui.css ships html[data-theme="dark"] h1 (0,1,2) with a #374151 pill box, which
   outranks a plain .cr-head h1 (0,1,1) — so the reset has to be repeated here with the
   extra class component or the public title renders boxed in dark mode. */
html[data-theme="dark"] .cr-head h1 { background: none; border: none; padding: 0; border-radius: 0; text-shadow: none; color: var(--ork-text-strong); }

/* Phones: the 4-column table squeezed the award name over five lines and the citation
   into a ~6-character ribbon. Stack each row into a labelled card instead. */
@media (max-width: 600px) {
	.cr-wrap { padding: 12px; }
	.cr-back { padding: 12px 0; margin-bottom: 4px; }
	.cr-head h1 { font-size: var(--ork-font-size-3xl); }
	.cr-table thead { display: none; }
	.cr-table tr { display: block; border: 1px solid var(--ork-divider); border-radius: var(--ork-radius-lg); padding: 12px 14px; margin-bottom: 10px; }
	.cr-table td { display: block; width: auto; padding: 0; border-bottom: none; }
	.cr-table td.cr-recipient { font-size: var(--ork-font-size-xl); line-height: 1.4; }
	.cr-table td.cr-award { font-size: var(--ork-font-size-lg); line-height: 1.4; margin-top: 2px; }
	.cr-table td.cr-comment, .cr-table td.cr-giver, .cr-table td.cr-artisans { margin-top: 9px; font-size: var(--ork-font-size-md); line-height: 1.5; }
	.cr-table td[data-label]::before { content: attr(data-label); display: block; font-size: var(--ork-font-size-xs); text-transform: uppercase; letter-spacing: .04em; color: var(--ork-text-muted); margin-bottom: 2px; }
	html[data-theme="dark"] .cr-table tr { border-color: var(--ork-divider); }
	html[data-theme="dark"] .cr-table td[data-label]::before { color: var(--ork-text-muted); }
}
</style>

<div class="cr-wrap">
	<a class="cr-back" href="<?= htmlspecialchars($BackUrl) ?>"><i class="fas fa-arrow-left" style="margin-right:5px"></i>Back to Court Report</a>
	<div class="cr-head">
		<h1><i class="fas fa-gavel" style="margin-right:8px;color:var(--ork-link)"></i><?= htmlspecialchars($c['Name']) ?></h1>
	</div>
	<div class="cr-sub">
		<?= $c['CourtDate'] ? date('F j, Y', strtotime($c['CourtDate'])) : 'Date TBD' ?>
		· <?= $c['ParkId'] > 0 ? htmlspecialchars($c['ParkName'] ?? 'Park') : htmlspecialchars($c['KingdomName'] ?? 'Kingdom') ?>
		<?php if (!empty($c['EventName'])): ?> · <?= htmlspecialchars($c['EventName']) ?><?php endif; ?>
	</div>

	<?php if (empty($Awards)): ?>
		<div class="cr-empty">No confirmed awards recorded for this court.</div>
	<?php else: ?>
		<table class="cr-table">
			<thead>
				<tr><th>Recipient</th><th>Award</th><th>Granted By</th><th>Comments</th><th>Artisans</th></tr>
			</thead>
			<tbody>
				<?php foreach ($Awards as $a): ?>
				<tr>
					<td class="cr-recipient">
						<a href="<?= UIR ?>Player/profile/<?= (int)$a['MundaneId'] ?>"><?= htmlspecialchars($a['Persona']) ?></a>
						<?php if (!empty($a['ParkAbbrev'])): ?><span class="cr-rank"><?= htmlspecialchars($a['ParkAbbrev']) ?></span><?php endif; ?>
					</td>
					<td class="cr-award">
						<?= htmlspecialchars($a['AwardName']) ?>
						<?php if ($a['IsLadder'] && $a['Rank'] > 0): ?><span class="cr-rank">Rank <?= (int)$a['Rank'] ?></span><?php endif; ?>
					</td>
					<td class="cr-giver" data-label="Granted By">
						<?php if (!empty($a['GivenByPersona'])): ?>
							<?php if (!empty($a['GivenByMundaneId'])): ?>
								<a href="<?= UIR ?>Player/profile/<?= (int)$a['GivenByMundaneId'] ?>"><?= htmlspecialchars($a['GivenByPersona']) ?></a>
							<?php else: ?>
								<?= htmlspecialchars($a['GivenByPersona']) ?>
							<?php endif; ?>
						<?php else: ?><span class="cr-none">—</span><?php endif; ?>
					</td>
					<td class="cr-comment" data-label="Citation">
						<?= !empty($a['PublicComment']) ? nl2br(htmlspecialchars($a['PublicComment'])) : '<span class="cr-none">—</span>' ?>
					</td>
					<td class="cr-artisans" data-label="Artisans">
						<?php
							$has = false;
							if (!empty($a['ScrollMakerPersona'])): $has = true; ?>
							<span class="cr-maker">Scroll: <?= htmlspecialchars($a['ScrollMakerPersona']) ?></span>
						<?php endif; ?>
						<?php if (!empty($a['RegaliaMakerPersona'])): $has = true; ?>
							<span class="cr-maker">Regalia: <?= htmlspecialchars($a['RegaliaMakerPersona']) ?></span>
						<?php endif; ?>
						<?php foreach ($a['Artisans'] as $ar): $has = true; ?>
							<span class="cr-artisan"><?= htmlspecialchars($ar['Persona']) ?><?php if (!empty($ar['Contribution'])): ?><span class="cr-artisan-role"> — <?= htmlspecialchars($ar['Contribution']) ?></span><?php endif; ?></span>
						<?php endforeach; ?>
						<?php if (!$has): ?><span class="cr-none">—</span><?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>
