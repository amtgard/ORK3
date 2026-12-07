<?php
/*
 * Profile hero: current org-structure seats as read-only pills, plus the
 * delegate entry link to the org tool (own profile only; the controller
 * decides via Controller_Player::org_profile_data()). Renders nothing when
 * there is neither. Vars: $OrgSeats (list of ['body','title']),
 * $OrgToolLink (bool). Seat membership only; no names or consent state.
 */
$_orgSeats = (!empty($OrgSeats) && is_array($OrgSeats)) ? $OrgSeats : [];
$_orgLink  = !empty($OrgToolLink);
?>
<?php foreach ($_orgSeats as $_os): ?>
	<span class="pn-badge pn-badge-org-seat"><i class="fas fa-sitemap"></i> <?= htmlspecialchars((string)($_os['body'] ?? ''), ENT_QUOTES, 'UTF-8') ?> &middot; <?= htmlspecialchars((string)($_os['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
<?php endforeach; ?>
<?php if ($_orgLink): ?>
	<a class="pn-badge pn-badge-org-manage" href="<?= UIR ?>Admin/orgstructure" data-tip="Open the org structure tool to edit the seats you manage"><i class="fas fa-edit"></i> Manage org structure</a>
<?php endif; ?>
