<?php
/**
 * v1 to v2 migration guide (V-09). Backend: Controller_ApiDocs::migration. The hand-written guide
 * is docs/api/v2-migration.md (rendered by GuideDoc: status, keys, tokens, time, envelope, the
 * table of every v1 call consumers make, and a field-difference table per method). Below it, the
 * complete mapping rendered live from the generated v1-map.json as a DataTables list. No
 * third-party script: DataTables comes from the pinned local copy (spec U18).
 *
 * Section ids of the method headings are lower-case "class-method" (non-alphanumerics to "-"),
 * the same anchors the v1 deprecation Link header emits.
 *
 * Variables: $GuideHtml, $GuideToc, $GuideUpdated, $Error, $Deprecation, $Mapping
 *   $Mapping: list of {method, successors: [{label, operation}], section: string}
 */
$ad_title = 'Migrating from v1 to v2';
$ad_sub = 'Keys, tokens, the new envelope, and every v1 call mapped field by field';
$ad_icon = 'route';
$ad_toc_h2_only = true;
$ad_slot_toc = ['id' => 'full-mapping', 'text' => 'Complete mapping'];
$ad_mapping = is_array($Mapping ?? null) ? $Mapping : [];
$ad_slot = static function () use ($ad_mapping) {
    $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
    ?>
<h2 id="full-mapping">Complete mapping</h2>
<p>Every v1 method that has a v2 replacement, taken from the generated map. A method that a v2 route does not cover one for one lists every route that does. Paths are relative to <code>/api/v2</code>.</p>
<table id="ad-mapping" class="ad-dt" style="width:100%">
	<thead>
		<tr><th>v1 method</th><th>v2 route</th><th>Operation</th><th class="ad-col-guide">Comparison</th></tr>
	</thead>
	<tbody>
<?php foreach ($ad_mapping as $m) : $anchor = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $m['method'])); ?>
		<tr data-anchor="<?= $e($anchor) ?>"<?= $m['section'] === '' ? ' id="' . $e($anchor) . '"' : '' ?>>
			<td><code><?= $e($m['method']) ?></code></td>
			<td data-order="<?= $e($m['successors'][0]['label'] ?? '') ?>">
<?php foreach ($m['successors'] as $s) : ?>
				<div><code><?= $e($s['label']) ?></code></div>
<?php endforeach; ?>
			</td>
			<td>
<?php foreach ($m['successors'] as $s) : ?>
				<div><?= $e($s['operation']) ?></div>
<?php endforeach; ?>
			</td>
			<td class="ad-col-guide"><?php if ($m['section'] !== '') : ?><a href="#<?= $e($m['section']) ?>">Field changes</a><?php else : ?><span class="ad-none">-</span><?php endif; ?></td>
		</tr>
<?php endforeach; ?>
	</tbody>
</table>
<?php
};
include __DIR__ . '/_key_page_vendor_assets.tpl';
include __DIR__ . '/_ApiDocs_guide.tpl';
?>
<style>
.ad-none { color: var(--ork-text-secondary); font-size: 12px; }
#ad-mapping td { vertical-align: top; }
#ad-mapping td code { white-space: normal; overflow-wrap: anywhere; }
.ad-slot .dataTables_wrapper .dataTables_filter, .ad-slot .dataTables_wrapper .dataTables_length,
.ad-slot .dataTables_wrapper .dataTables_info, .ad-slot .dataTables_wrapper .dataTables_paginate { color: var(--ork-text-secondary); }
.ad-slot .dataTables_filter input, .ad-slot .dataTables_length select {
    background: var(--ork-input-bg); color: var(--ork-text); border: 1px solid var(--ork-input-border); border-radius: 6px; padding: 5px 8px; font-size: 13px;
}
.ad-slot .dataTables_paginate .paginate_button { color: var(--ork-text-secondary) !important; }
.ad-slot .dataTables_paginate .paginate_button.disabled, .ad-slot .dataTables_paginate .paginate_button.disabled:hover { color: var(--ork-text-secondary) !important; opacity: .5; background: transparent !important; }
.ad-slot .dataTables_paginate .paginate_button.current { background: var(--ork-bg-tertiary) !important; border-color: var(--ork-border) !important; color: var(--ork-text) !important; }
.ad-slot table.dataTable { background: transparent; color: var(--ork-text); border-collapse: collapse; }
.ad-slot table.dataTable tbody tr > .sorting_1, .ad-slot table.dataTable tbody tr > .sorting_2 { box-shadow: none !important; }
.ad-slot table.dataTable thead th { background: var(--ork-bg-secondary); color: var(--ork-text); border-bottom: 1px solid var(--ork-border); text-align: left; }
.ad-slot table.dataTable tbody td, .ad-slot table.dataTable tbody tr { background: transparent; color: var(--ork-text); border-top: 1px solid var(--ork-border); }
html[data-theme="dark"] .ad-slot table.dataTable tbody tr, html[data-theme="dark"] .ad-slot table.dataTable tbody td { background: transparent; color: var(--ork-text); }
html[data-theme="dark"] .ad-slot table.dataTable.no-footer { border-bottom-color: var(--ork-border); }
@media (max-width: 700px) { .ad-slot .dataTables_filter, .ad-slot .dataTables_length { float: none; text-align: left; } }
</style>
<script>
(function () {
	if (!window.jQuery || !jQuery.fn.DataTable || !document.getElementById('ad-mapping')) return;
	var table = jQuery('#ad-mapping').DataTable({
		order: [[0, 'asc']],
		pageLength: 25,
		autoWidth: false,
		language: { emptyTable: 'No mapping available.', zeroRecords: 'No methods match.' },
		columnDefs: [{ targets: ['ad-col-guide'], orderable: false, searchable: false }]
	});
	// A method without its own section is a row of this table, and the deprecation Link header
	// points at "#class-method". A row on another page is not in the DOM, so find it, turn to its
	// page and scroll to it.
	function gotoRow() {
		var id = decodeURIComponent((location.hash || '').slice(1));
		if (!id || document.getElementById(id)) return;
		var idx = -1;
		table.rows().every(function (i) { if (idx < 0 && this.node().getAttribute('data-anchor') === id) idx = i; });
		if (idx < 0) return;
		var order = table.rows({ order: 'current' }).indexes().toArray();
		table.page(Math.floor(order.indexOf(idx) / table.page.len())).draw('page');
		var node = table.row(idx).node();
		if (node) { node.id = id; node.scrollIntoView(); }
	}
	gotoRow();
	window.addEventListener('hashchange', gotoRow);
})();
</script>
