<?php
/**
 * API v1 reference (V-08). Backend: Controller_ApiDocs::legacy. The hand-written reference is
 * docs/api/v1-reference.md (rendered by GuideDoc); below it, a DataTables list of the v1 methods
 * that have a v2 successor or recorded traffic. The list carries no parameter detail and says
 * nothing about methods without a successor beyond their name. No third-party script: DataTables
 * comes from the pinned local copy (spec U18).
 *
 * Variables: $GuideHtml, $GuideToc, $GuideUpdated, $Error, $Deprecation, $Methods
 *   $Methods: list of {method, successors: [{label, operation}], traffic: bool, section: string}
 */
$ad_title = 'API v1 reference';
$ad_sub = 'How the original ORK service behaves, and where each call went in v2';
$ad_icon = 'history';
$ad_slot_toc = ['id' => 'v1-methods', 'text' => 'Method list'];
$ad_methods = is_array($Methods ?? null) ? $Methods : [];
$ad_slot = static function () use ($ad_methods) {
    $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
    ?>
<h2 id="v1-methods">Method list</h2>
<p>v1 methods that have a v2 replacement or that recent traffic still uses. Each is <span class="ad-pill ad-pill-dep" data-tip="v1 is deprecated. It keeps working; no retirement date has been set.">deprecated</span>. Follow the link in the last column for the field-by-field comparison.</p>
<table id="ad-methods" class="ad-dt" style="width:100%">
	<thead>
		<tr><th>v1 method</th><th>Replaced by (v2)</th><th>Status</th><th>Seen in use</th><th class="ad-col-guide">Comparison</th></tr>
	</thead>
	<tbody>
<?php foreach ($ad_methods as $m) : ?>
		<tr>
			<td><code><?= $e($m['method']) ?></code></td>
			<td data-order="<?= $e($m['successors'][0]['label'] ?? 'zzz') ?>">
<?php if ($m['successors'] === []) : ?>
				<span class="ad-none">No v2 replacement yet</span>
<?php else : foreach ($m['successors'] as $s) : ?>
				<div><code><?= $e($s['label']) ?></code></div>
<?php endforeach; endif; ?>
			</td>
			<td><span class="ad-pill ad-pill-dep" data-tip="v1 is deprecated. It keeps working; no retirement date has been set.">deprecated</span></td>
			<td><?= $m['traffic'] ? '<span class="ad-chip">yes</span>' : '<span class="ad-none">no</span>' ?></td>
			<td class="ad-col-guide"><?php if ($m['section'] !== '') : ?><a href="<?= UIR ?>ApiDocs/migration#<?= $e($m['section']) ?>">Field changes</a><?php else : ?><span class="ad-none">-</span><?php endif; ?></td>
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
.ad-pill { display: inline-block; padding: 2px 9px; border-radius: 10px; font-size: 11px; font-weight: 700; white-space: nowrap; position: relative; }
.ad-pill-dep { background: var(--ork-badge-orange-bg); color: var(--ork-badge-orange-text); }
.ad-chip { display: inline-block; padding: 1px 7px; border-radius: 4px; font-size: 11px; background: var(--ork-badge-blue-bg); color: var(--ork-badge-blue-text); }
.ad-none { color: var(--ork-text-secondary); font-size: 12px; }
/* data-tip: wrapping, anchored left so it stays on screen on a phone */
.ad-pill[data-tip]:hover::after, .ad-pill[data-tip]:focus-visible::after {
    content: attr(data-tip); position: absolute; left: 0; top: calc(100% + 6px); width: 220px; white-space: normal; z-index: 50;
    background: #1a202c; color: #fff; font-size: 11px; font-weight: 400; line-height: 1.4; padding: 6px 8px; border-radius: 4px; pointer-events: none; text-align: left;
}
#ad-methods td { vertical-align: top; }
#ad-methods td code { white-space: normal; overflow-wrap: anywhere; }
.ad-slot .dataTables_wrapper { color: var(--ork-text-secondary); }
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
.ad-slot .table-scroll { overflow-x: auto; }
@media (max-width: 700px) { .ad-slot .dataTables_filter, .ad-slot .dataTables_length { float: none; text-align: left; } }
</style>
<script>
(function () {
	if (!window.jQuery || !jQuery.fn.DataTable || !document.getElementById('ad-methods')) return;
	jQuery('#ad-methods').DataTable({
		order: [[0, 'asc']],
		pageLength: 25,
		autoWidth: false,
		scrollX: false,
		language: { emptyTable: 'No v1 methods to list.', zeroRecords: 'No methods match.' },
		columnDefs: [{ targets: ['ad-col-guide'], orderable: false, searchable: false }]
	});
})();
</script>
