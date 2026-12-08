<?php
/*
 * Org Structure admin tool (Admin/orgstructure).
 *
 * Who sees this page: ORK admins and delegated editors (current holders of a
 * can_edit_subtree seat); Controller_Admin::orgstructure() redirects anyone
 * else. Admin-only controls (bodies, Sync kingdoms, holder mode / officer /
 * can_edit_subtree / public_office fields) are not RENDERED for delegates;
 * OrgManage still enforces every rule server-side.
 *
 * Page data: $OrgIsAdmin, $OrgScope, $OrgForest (seat forest, emails already
 * stripped by the controller), $OrgBodies, $OrgKingdoms (admin only), $OrgCsrf,
 * $OrgToday (server org date, Y-m-d).
 * The tree, the holders dock (bottom-right panel) and the modals are driven by
 * default/script/org-structure.js.
 */
$osIsAdmin  = !empty($OrgIsAdmin);
$osForest   = is_array($OrgForest ?? null) ? $OrgForest : [];
$osBodies   = is_array($OrgBodies ?? null) ? $OrgBodies : [];
$osKingdoms = ($osIsAdmin && is_array($OrgKingdoms ?? null)) ? $OrgKingdoms : [];
$osScope    = is_array($OrgScope ?? null) ? $OrgScope : ['type' => 'global', 'id' => 0];
$osJson     = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$osH        = static function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};
$osConfig = [
    'uir'      => UIR,
    'csrf'     => (string)($OrgCsrf ?? ''),
    'isAdmin'  => $osIsAdmin,
    'scope'    => ['type' => (string)($osScope['type'] ?? 'global'), 'id' => (int)($osScope['id'] ?? 0)],
    'forest'   => $osForest,
    'bodies'   => $osBodies,
    'kingdoms' => $osKingdoms,
    // The server's org "today" (OrgStore::Today()): the JS status badges and
    // date defaults use it, never the browser's clock or timezone.
    'today'    => (string)($OrgToday ?? date('Y-m-d')),
];
?>
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/reports.css?v=<?= filemtime(DIR_TEMPLATE . 'default/style/reports.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>revised-frontend/style/revised.css?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/style/revised.css') ?>">
<link rel="stylesheet" href="<?= HTTP_TEMPLATE ?>default/style/org-structure.css?v=<?= filemtime(DIR_TEMPLATE . 'default/style/org-structure.css') ?>">
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">

<div class="rp-root os-root" id="os-root">

	<div class="rp-header">
		<div class="rp-header-left">
			<div class="rp-header-icon-title">
				<i class="fas fa-sitemap rp-header-icon"></i>
				<h1 class="rp-header-title">Org Structure</h1>
			</div>
			<div class="rp-header-scope">
				<span class="rp-scope-chip"><i class="fas fa-globe"></i> <span class="rp-scope-chip-label">Scope:</span> Amtgard (global)</span>
				<?php if (!$osIsAdmin) { ?>
				<span class="rp-scope-chip"><i class="fas fa-user-shield"></i> Delegated editor</span>
				<?php } ?>
			</div>
		</div>
		<div class="rp-header-actions">
			<?php if ($osIsAdmin) { ?>
			<button type="button" class="rp-btn-ghost" id="os-add-root" data-tip="Create a seat at the top of the chart"><i class="fas fa-plus"></i> Top-level seat</button>
			<button type="button" class="rp-btn-ghost" id="os-sync" data-tip="Create a Monarch seat under the AICOM root for every active kingdom that lacks one"><i class="fas fa-sync-alt"></i> Sync kingdoms</button>
			<?php } ?>
			<a class="rp-btn-ghost" href="<?= $osH(UIR . ($osIsAdmin ? 'Admin' : '')) ?>"><i class="fas fa-arrow-left"></i> Back</a>
		</div>
	</div>

	<div class="rp-context">
		<i class="fas fa-info-circle rp-context-icon"></i>
		<span>
		<?php if ($osIsAdmin) { ?>
			Define the bodies and seats of the organisation, who holds each seat and when. Reporting lines come from each seat's parent. A seat flagged <strong>Delegates subtree</strong> lets its current holders manage the seats beneath it. Derived seats take their holder from ORK officer data.
		<?php } else { ?>
			You can manage the seats beneath the seat you hold: add, rename, reorder and remove them, and assign or end their holders. Greyed seats are shown for context and cannot be edited here.
		<?php } ?>
		</span>
	</div>

	<div class="os-msg" id="os-page-msg" role="status" aria-live="polite" style="margin-top:8px"></div>

	<div class="rp-body" style="margin-top:10px">

		<div class="rp-sidebar">
			<?php if ($osIsAdmin) { ?>
			<div class="rp-filter-card" id="os-bodies-card">
				<div class="rp-filter-card-header"><i class="fas fa-layer-group"></i> Bodies</div>
				<div class="rp-filter-card-body">
					<ul class="os-body-list" id="os-body-list"></ul>
					<button type="button" class="os-btn" id="os-add-body"><i class="fas fa-plus"></i> New body</button>
				</div>
			</div>
			<?php } ?>
			<div class="rp-filter-card">
				<div class="rp-filter-card-header"><i class="fas fa-book-open"></i> About This Tool</div>
				<div class="rp-filter-card-body">
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name"><span class="os-flag"><i class="fas fa-user-shield"></i></span> Delegates</span>
						<span class="rp-col-guide-desc">Current holders may edit the seats beneath this one.</span>
					</div>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name"><span class="os-flag"><i class="fas fa-landmark"></i></span> Public</span>
						<span class="rp-col-guide-desc">Holders' real names are shown unless they have opted out.</span>
					</div>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name"><span class="os-hname os-hname-derived"><i class="fas fa-crown"></i> From ORK officers</span></span>
						<span class="rp-col-guide-desc">Derived seat: the holder is the kingdom's current Monarch, read from ORK.</span>
					</div>
					<div class="rp-col-guide-item">
						<span class="rp-col-guide-name"><span class="os-hname os-hname-sched"><i class="far fa-clock"></i> Scheduled</span></span>
						<span class="rp-col-guide-desc">A holder whose term has not started yet.</span>
					</div>
				</div>
			</div>
		</div>

		<div class="os-main">
			<div class="os-card" id="os-tree-card">
				<div class="os-card-head">
					<div class="os-card-title"><i class="fas fa-sitemap"></i> Seats</div>
					<div style="display:flex;gap:6px">
						<button type="button" class="os-btn" id="os-expand-all"><i class="fas fa-angle-double-down"></i> Expand</button>
						<button type="button" class="os-btn" id="os-collapse-all"><i class="fas fa-angle-double-up"></i> Collapse</button>
					</div>
				</div>
				<div class="os-grid">
					<div class="os-grid-head">
						<div class="os-cell os-c-seat"><span class="os-head-tip" tabindex="0" data-tip="A position in the organisation. Indentation shows who reports to whom; top-level rows are organisational subdivisions, not seats.">Seat</span></div>
						<div class="os-cell os-c-body"><span class="os-head-tip" tabindex="0" data-tip="The governing body the seat belongs to, such as the Board of Directors or the Executive Director's Staff.">Body</span></div>
						<div class="os-cell os-c-holders"><span class="os-head-tip" tabindex="0" data-tip="Who holds the seat now. A clock marks a holder whose term has not started; a crown marks a Monarch read from ORK officer data.">Holders</span></div>
						<div class="os-cell os-c-flag"><span class="os-head-tip" tabindex="0" data-tip="Public office: holders' real names are shown publicly unless they have opted out.">Public</span></div>
						<div class="os-cell os-c-flag"><span class="os-head-tip" tabindex="0" data-tip="Delegates subtree: the seat's current holders may manage the seats beneath it.">Delegates</span></div>
						<div class="os-cell os-node-actions"><span class="os-sr">Actions</span></div>
					</div>
					<ul class="os-tree" id="os-tree" role="tree" aria-label="Seats"></ul>
				</div>
			</div>

		</div>
	</div>


	<!-- ============ Holders dock (Gmail-style panel, bottom right) ============
	     Opened by a seat row's "Manage holders" button; the holder/vacate
	     modals open above it. -->
	<section class="os-dock" id="os-dock" role="dialog" aria-modal="false" aria-labelledby="os-holders-title" hidden>
		<div class="os-dock-head" id="os-dock-head">
			<div class="os-dock-titles">
				<div class="os-dock-title"><i class="fas fa-users"></i> <span id="os-holders-title">Holders</span></div>
				<div class="os-dock-sub" id="os-holders-sub"></div>
			</div>
			<div class="os-dock-ctrls">
				<button type="button" class="os-dock-ctrl" id="os-dock-min" aria-expanded="true" aria-controls="os-dock-body" aria-label="Minimise"><i class="fas fa-minus"></i></button>
				<button type="button" class="os-dock-ctrl" id="os-dock-close" aria-label="Close holders panel"><i class="fas fa-times"></i></button>
			</div>
		</div>
		<div class="os-dock-body" id="os-dock-body">
			<div class="os-dock-bar">
				<div class="rp-view-toggle os-view-toggle" id="os-view-toggle">
					<button type="button" class="rp-view-btn rp-view-btn-active" data-view="current">Current &amp; scheduled</button>
					<button type="button" class="rp-view-btn" data-view="history">History</button>
				</div>
				<button type="button" class="os-btn os-btn-primary" id="os-assign" style="display:none"><i class="fas fa-user-plus"></i> Assign holder</button>
			</div>
			<div class="os-holders-area" id="os-holders-area">
				<table class="display os-holders-table" id="os-holders-table">
					<thead>
						<tr>
							<th class="os-col-player">Player</th>
							<th class="os-col-start">Start</th>
							<th class="os-col-end">End</th>
							<th class="os-col-contact">Contact</th>
							<th class="os-col-status">Status</th>
							<th class="os-col-actions">Actions</th>
						</tr>
					</thead>
					<tbody></tbody>
				</table>
			</div>
			<div class="os-dock-empty" id="os-dock-empty" hidden>
				<i class="fas fa-user-slash" aria-hidden="true"></i>
				<span id="os-dock-empty-text">Nobody holds this seat.</span>
			</div>
			<p class="os-card-sub" id="os-history-note" style="display:none;margin:6px 0 0"></p>
		</div>
	</section>

	<!-- ============ Seat modal (add / edit) ============ -->
	<div class="os-overlay" id="os-seat-overlay" role="dialog" aria-modal="true" aria-labelledby="os-seat-title">
		<div class="os-modal">
			<div class="os-modal-head">
				<span class="os-modal-title" id="os-seat-title">Seat</span>
				<button type="button" class="os-modal-close" data-os-close aria-label="Close"><i class="fas fa-times"></i></button>
			</div>
			<form class="os-modal-body" id="os-seat-form" autocomplete="off">
				<div class="os-msg os-msg-error" id="os-seat-msg"></div>
				<input type="hidden" name="seat_id" value="">
				<input type="hidden" name="parent_seat_id" value="">
				<div class="os-field" id="os-seat-parent-row">
					<span class="os-label">Reports to</span>
					<span id="os-seat-parent-label"></span>
				</div>
				<div class="os-field">
					<label for="os-seat-title-input">Title</label>
					<input type="text" class="os-input" id="os-seat-title-input" name="title" maxlength="160" required>
				</div>
				<div class="os-field-row">
					<div class="os-field">
						<label for="os-seat-sort">Sort order</label>
						<input type="number" class="os-input" id="os-seat-sort" name="sort" step="1" value="0">
						<span class="os-hint">Lower numbers list first among siblings.</span>
					</div>
					<div class="os-field">
						<label for="os-seat-email">Seat contact email</label>
						<input type="email" class="os-input" id="os-seat-email" name="contact_email" maxlength="190" placeholder="role@example.org">
						<span class="os-hint">A role address that stays with the seat. Optional.</span>
					</div>
				</div>
				<?php if ($osIsAdmin) { ?>
				<div class="os-admin-fields" id="os-seat-admin">
					<div class="os-admin-fields-title"><i class="fas fa-lock"></i> Administrator settings</div>
					<div class="os-field">
						<label for="os-seat-body">Body</label>
						<select class="os-input" id="os-seat-body" name="body_id"></select>
						<span class="os-hint">A seat with seats beneath it cannot change body.</span>
					</div>
					<div class="os-field-row">
						<div class="os-field">
							<label for="os-seat-mode">Holder</label>
							<select class="os-input" id="os-seat-mode" name="holder_mode">
								<option value="manual">Assigned here</option>
								<option value="officer">From ORK officers (derived)</option>
							</select>
						</div>
						<div class="os-field" id="os-seat-kingdom-row">
							<label for="os-seat-kingdom">Kingdom Monarch</label>
							<select class="os-input" id="os-seat-kingdom" name="officer_kingdom_id"></select>
						</div>
					</div>
					<label class="os-check"><input type="checkbox" name="can_edit_subtree" value="1" id="os-seat-flag"> <span><strong>Delegates subtree</strong> &mdash; current holders may edit the seats beneath this one</span></label>
					<label class="os-check"><input type="checkbox" name="public_office" value="1" id="os-seat-public"> <span><strong>Public office</strong> &mdash; holders' real names show unless they opt out</span></label>
				</div>
				<?php } ?>
			</form>
			<div class="os-modal-foot">
				<button type="button" class="os-btn" data-os-close>Cancel</button>
				<button type="button" class="os-btn os-btn-primary" id="os-seat-save"><i class="fas fa-save"></i> Save</button>
			</div>
		</div>
	</div>

	<!-- ============ Move modal ============ -->
	<div class="os-overlay" id="os-move-overlay" role="dialog" aria-modal="true" aria-labelledby="os-move-title">
		<div class="os-modal">
			<div class="os-modal-head">
				<span class="os-modal-title" id="os-move-title">Move seat</span>
				<button type="button" class="os-modal-close" data-os-close aria-label="Close"><i class="fas fa-times"></i></button>
			</div>
			<div class="os-modal-body">
				<div class="os-msg os-msg-error" id="os-move-msg"></div>
				<p class="os-confirm-text" style="margin-bottom:10px">Move <strong id="os-move-name"></strong> to report to:</p>
				<div class="os-field">
					<label for="os-move-parent">New parent seat</label>
					<select class="os-input" id="os-move-parent"></select>
				</div>
			</div>
			<div class="os-modal-foot">
				<button type="button" class="os-btn" data-os-close>Cancel</button>
				<button type="button" class="os-btn os-btn-primary" id="os-move-save"><i class="fas fa-arrows-alt"></i> Move</button>
			</div>
		</div>
	</div>

	<!-- ============ Holder modal (assign / edit) ============ -->
	<div class="os-overlay" id="os-holder-overlay" role="dialog" aria-modal="true" aria-labelledby="os-holder-title">
		<div class="os-modal">
			<div class="os-modal-head">
				<span class="os-modal-title" id="os-holder-title">Assign holder</span>
				<button type="button" class="os-modal-close" data-os-close aria-label="Close"><i class="fas fa-times"></i></button>
			</div>
			<form class="os-modal-body" id="os-holder-form" autocomplete="off">
				<div class="os-msg os-msg-error" id="os-holder-msg"></div>
				<input type="hidden" name="holder_id" value="">
				<div class="os-field" id="os-holder-player-row">
					<label for="os-holder-player">Player</label>
					<div class="os-ac-wrap">
						<input type="text" class="os-input" id="os-holder-player" placeholder="Search by persona (any kingdom)" autocomplete="off">
						<input type="hidden" id="os-holder-player-id" value="">
						<div class="kn-ac-results" id="os-holder-player-results"></div>
					</div>
				</div>
				<div class="os-field" id="os-holder-player-static" style="display:none">
					<span class="os-label">Player</span>
					<span id="os-holder-player-name" class="os-holder-name"></span>
				</div>
				<div class="os-field-row">
					<div class="os-field">
						<label for="os-holder-start">Start date</label>
						<input type="text" class="os-input" id="os-holder-start" placeholder="Choose a date">
					</div>
					<div class="os-field">
						<label for="os-holder-end">End date <span class="os-hint" style="display:inline">(optional)</span></label>
						<input type="text" class="os-input" id="os-holder-end" placeholder="Open-ended">
						<button type="button" class="os-link-btn" id="os-holder-end-clear">Clear end date</button>
					</div>
				</div>
				<div class="os-field">
					<label for="os-holder-contact">Public contact</label>
					<select class="os-input" id="os-holder-contact" name="contact_mode">
						<option value="none">None</option>
						<option value="seat">The seat's contact address</option>
						<option value="personal">The player's own email (only if they opted in)</option>
					</select>
				</div>
				<div class="os-field">
					<label for="os-holder-photo">Photo URL</label>
					<input type="url" class="os-input" id="os-holder-photo" name="photo_url" maxlength="255" placeholder="https://...">
				</div>
				<div class="os-field">
					<label for="os-holder-bio">Short bio</label>
					<textarea class="os-input" id="os-holder-bio" name="bio" maxlength="2000" rows="3"></textarea>
				</div>
			</form>
			<div class="os-modal-foot">
				<button type="button" class="os-btn" data-os-close>Cancel</button>
				<button type="button" class="os-btn os-btn-primary" id="os-holder-save"><i class="fas fa-save"></i> Save</button>
			</div>
		</div>
	</div>

	<!-- ============ Vacate modal ============ -->
	<div class="os-overlay" id="os-vacate-overlay" role="dialog" aria-modal="true" aria-labelledby="os-vacate-title">
		<div class="os-modal">
			<div class="os-modal-head">
				<span class="os-modal-title" id="os-vacate-title">End term</span>
				<button type="button" class="os-modal-close" data-os-close aria-label="Close"><i class="fas fa-times"></i></button>
			</div>
			<div class="os-modal-body">
				<div class="os-msg os-msg-error" id="os-vacate-msg"></div>
				<p class="os-confirm-text" style="margin-bottom:10px">End <strong id="os-vacate-name"></strong>'s term in this seat. Their history is kept.</p>
				<div class="os-field">
					<label for="os-vacate-date">Last day in the seat</label>
					<input type="text" class="os-input" id="os-vacate-date">
				</div>
			</div>
			<div class="os-modal-foot">
				<button type="button" class="os-btn" data-os-close>Cancel</button>
				<button type="button" class="os-btn os-btn-solid-danger" id="os-vacate-save"><i class="fas fa-user-minus"></i> End term</button>
			</div>
		</div>
	</div>

	<?php if ($osIsAdmin) { ?>
	<!-- ============ Body modal (admin) ============ -->
	<div class="os-overlay" id="os-body-overlay" role="dialog" aria-modal="true" aria-labelledby="os-body-title">
		<div class="os-modal">
			<div class="os-modal-head">
				<span class="os-modal-title" id="os-body-title">Body</span>
				<button type="button" class="os-modal-close" data-os-close aria-label="Close"><i class="fas fa-times"></i></button>
			</div>
			<form class="os-modal-body" id="os-body-form" autocomplete="off">
				<div class="os-msg os-msg-error" id="os-body-msg"></div>
				<input type="hidden" name="body_id" value="">
				<div class="os-field">
					<label for="os-body-name">Name</label>
					<input type="text" class="os-input" id="os-body-name" name="name" maxlength="160" required>
				</div>
				<div class="os-field-row">
					<div class="os-field">
						<label for="os-body-slug">Slug</label>
						<input type="text" class="os-input" id="os-body-slug" name="slug" maxlength="160" placeholder="e.g. board">
						<span class="os-hint">Unique; used in page addresses. AICOM uses <code>aicom</code>.</span>
					</div>
					<div class="os-field">
						<label for="os-body-sort">Sort order</label>
						<input type="number" class="os-input" id="os-body-sort" name="sort" step="1" value="0">
					</div>
				</div>
			</form>
			<div class="os-modal-foot">
				<button type="button" class="os-btn" data-os-close>Cancel</button>
				<button type="button" class="os-btn os-btn-primary" id="os-body-save"><i class="fas fa-save"></i> Save</button>
			</div>
		</div>
	</div>
	<?php } ?>

	<!-- ============ Confirm modal (destructive actions) ============ -->
	<div class="os-overlay" id="os-confirm-overlay" role="alertdialog" aria-modal="true" aria-labelledby="os-confirm-title">
		<div class="os-modal" style="max-width:420px">
			<div class="os-modal-head">
				<span class="os-modal-title" id="os-confirm-title">Are you sure?</span>
				<button type="button" class="os-modal-close" data-os-close aria-label="Close"><i class="fas fa-times"></i></button>
			</div>
			<div class="os-modal-body">
				<div class="os-msg os-msg-error" id="os-confirm-msg"></div>
				<div class="os-confirm-text" id="os-confirm-text"></div>
			</div>
			<div class="os-modal-foot">
				<button type="button" class="os-btn" data-os-close>Cancel</button>
				<button type="button" class="os-btn os-btn-solid-danger" id="os-confirm-ok">Delete</button>
			</div>
		</div>
	</div>

</div>

<script>
window.OsConfig = <?= json_encode($osConfig, $osJson) ?>;
</script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="<?= HTTP_TEMPLATE ?>revised-frontend/script/revised.js?v=<?= filemtime(DIR_TEMPLATE . 'revised-frontend/script/revised.js') ?>"></script>
<script src="<?= HTTP_TEMPLATE ?>default/script/org-structure.js?v=<?= filemtime(DIR_TEMPLATE . 'default/script/org-structure.js') ?>"></script>
