<?php
/* One card's body on the Release Feature Utilization page, rendered by
   Controller_Reports::release_utilization_card(). In: $card (ReleaseUtilization::Card()).
   Out: $rfu_charts, the chart specs the page's script draws into the empty divs here. */
$_kpis   = $card['kpis'];
$_charts = $card['charts'];
/* Drop tiles with no items so the grid never renders empty. */
$_links  = array_values(array_filter($card['links'], static fn ($_l) => !empty($_l['items'])));
?>
<?php if (!empty($_kpis)): ?>
<div class="rfu-kpis">
<?php foreach ($_kpis as $_kpi): ?>
<?php
	$_val   = $_kpi['value'] ?? 0;
	$_pct   = array_key_exists('pct', $_kpi) ? $_kpi['pct'] : null;
	$_sfx   = (isset($_kpi['suffix']) && $_kpi['suffix'] !== '') ? $_kpi['suffix'] : '';
	$_plbl  = (isset($_kpi['pctLabel']) && $_kpi['pctLabel'] !== '') ? $_kpi['pctLabel'] : 'of active players';
	$_hint  = $_kpi['hint'] ?? null;
	$_delta = (isset($_kpi['delta']) && $_kpi['delta'] !== '') ? $_kpi['delta'] : null;
	$_ddir  = $_kpi['deltaDir'] ?? null;
	$_dcls  = ($_ddir === 'up' || $_ddir === 'down') ? $_ddir : 'flat';
	$_dicon = $_ddir === 'up' ? 'fa-arrow-up' : ($_ddir === 'down' ? 'fa-arrow-down' : 'fa-minus');
	/* Rates/averages opt into a decimal place; counts stay whole. */
	$_vdec  = (int)($_kpi['decimals'] ?? 0);
?>
	<div class="rfu-kpi">
		<div class="rfu-kpi-value"><?=(is_numeric($_val) ? number_format((float)$_val, $_vdec) : htmlspecialchars((string)$_val)) . htmlspecialchars($_sfx)?></div>
		<div class="rfu-kpi-label">
			<span><?=htmlspecialchars($_kpi['label'] ?? '')?></span>
<?php if ($_hint !== null && $_hint !== ''): ?>
			<i class="rfu-hint" data-tip="<?=htmlspecialchars($_hint)?>">i</i>
<?php endif; ?>
		</div>
<?php if ($_pct !== null): ?>
<?php $_pctClamped = max(0, min(100, (float)$_pct)); ?>
		<div class="rfu-kpi-pct"><?=rtrim(rtrim(number_format((float)$_pct, 1), '0'), '.')?>% <?=htmlspecialchars($_plbl)?></div>
		<div class="rfu-bar"><div class="rfu-bar-fill" style="width:<?=$_pctClamped?>%;"></div></div>
<?php endif; ?>
<?php if ($_delta !== null): ?>
		<div class="rfu-delta rfu-delta-<?=$_dcls?>"><i class="fas <?=$_dicon?>"></i><?=htmlspecialchars((string)$_delta)?></div>
<?php endif; ?>
	</div>
<?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!empty($_charts)): ?>
<div class="rfu-charts">
<?php foreach ($_charts as $_ci => $_chart): ?>
<?php
	$_cid = $_chart['id'] ?? ('rfu-chart-' . $card['key'] . '-' . $_ci);
	/* Determine emptiness for graceful placeholder. */
	$_type   = $_chart['type'] ?? 'column';
	$_hasData = false;
	if ($_type === 'pie') {
	$_hasData = !empty($_chart['data']) && array_sum(array_map('floatval', $_chart['data'])) > 0;
	} else {
	foreach (($_chart['series'] ?? []) as $_s) {
	if (!empty($_s['data']) && array_sum(array_map('floatval', $_s['data'])) > 0) { $_hasData = true; break; }
	}
	}
	if ($_hasData) {
	$rfu_charts[] = $_chart + ['id' => $_cid];
	}
?>
	<div>
<?php if (!empty($_chart['title'])): ?>
		<div class="rfu-chart-title"><?=htmlspecialchars($_chart['title'])?></div>
<?php endif; ?>
<?php if ($_hasData): ?>
		<div id="<?=htmlspecialchars($_cid)?>" style="height:320px;"></div>
<?php else: ?>
		<div class="rfu-chart-empty"><i class="far fa-chart-bar"></i> No data yet</div>
<?php endif; ?>
	</div>
<?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!empty($_links)): ?>
	<div class="rfu-links">
<?php foreach ($_links as $_link): ?>
<?php
	$_items = (isset($_link['items']) && is_array($_link['items'])) ? $_link['items'] : [];
?>
		<div class="rfu-link-tile">
<?php if (!empty($_link['title'])): ?>
			<div class="rfu-link-title"><?=htmlspecialchars($_link['title'])?></div>
<?php endif; ?>
<?php foreach ($_items as $_item): ?>
<?php
	$_route = (string)($_item['route'] ?? '');
	$_lbl   = (string)($_item['label'] ?? '');
	$_sub   = isset($_item['sub']) ? trim((string)$_item['sub']) : '';
?>
			<div class="rfu-link-item">
				<a class="rfu-link-a" href="<?=htmlspecialchars(UIR . $_route)?>" target="_blank" rel="noopener">
					<span><?=htmlspecialchars($_lbl)?></span>
					<i class="fas fa-external-link-alt"></i>
				</a>
<?php if ($_sub !== ''): ?>
				<div class="rfu-link-sub"><?=htmlspecialchars($_sub)?></div>
<?php endif; ?>
			</div>
<?php endforeach; ?>
		</div>
<?php endforeach; ?>
	</div>
<?php endif; ?>
