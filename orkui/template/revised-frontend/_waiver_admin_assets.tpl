<?php /* Digital waivers admin assets. Set $wvScope ('kingdom'|'park') before including; include AFTER revised.js.
         Provides the Expire Waivers modal, the printable QR modal, the page config and script/waiver-admin.js. */
$wvScope = $wvScope ?? 'kingdom';
$wvParks = [];
if ($wvScope === 'kingdom') {
	foreach (($park_edit_lookup ?? []) as $_p) {
		if (($_p['Active'] ?? '') === 'Active') {
			$wvParks[] = ['ParkId' => (int)$_p['ParkId'], 'Name' => (string)$_p['Name']];
		}
	}
	usort($wvParks, function ($a, $b) { return strcasecmp($a['Name'], $b['Name']); });
}
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/waiver-admin.css?v=<?= filemtime(__DIR__ . '/style/waiver-admin.css') ?>">
<?php include __DIR__ . '/_waiver_admin_expire_modal.tpl'; ?>
<?php include __DIR__ . '/_waiver_admin_qr_modal.tpl'; ?>
<script>
window.WvAdminConfig = {
	uir:        '<?= UIR ?>',
	scope:      <?= json_encode($wvScope) ?>,
	scopeId:    <?= (int)($wvScope === 'park' ? ($park_id ?? 0) : ($kingdom_id ?? 0)) ?>,
	kingdomId:  <?= (int)($kingdom_id ?? 0) ?>,
	scopeName:  <?= json_encode($wvScope === 'park' ? ($park_name ?? '') : ($kingdom_name ?? '')) ?>,
	canConfig:  <?= !empty($CanEditKingdom) ? 'true' : 'false' ?>,
	parks:      <?= json_encode($wvParks, JSON_HEX_TAG | JSON_HEX_AMP) ?>
};
</script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/waiver-admin.js?v=<?= filemtime(__DIR__ . '/script/waiver-admin.js') ?>"></script>
