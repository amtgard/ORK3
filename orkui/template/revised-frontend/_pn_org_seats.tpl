<?php
/*
 * Profile hero: current org-structure seats as read-only pills, plus the
 * delegate entry link to the org tool (own profile only; the controller
 * decides via Controller_Player::org_profile_data()). Renders nothing when
 * there is neither. Vars: $OrgSeats (list of ['body','title']),
 * $OrgToolLink (bool), $Player['Persona'] (for the thank-you tooltip).
 * Seat membership only; no consent state.
 */
$_orgSeats = (!empty($OrgSeats) && is_array($OrgSeats)) ? $OrgSeats : [];
$_orgLink  = !empty($OrgToolLink);
$_osName  = trim((string)($Player['Persona'] ?? ''));
$_osThank = htmlspecialchars('Amtgard International thanks ' . ($_osName !== '' ? $_osName : 'this player') . ' for serving Amtgard at large in this position!', ENT_QUOTES, 'UTF-8');
?>
<?php foreach ($_orgSeats as $_os): ?>
	<?php $_osBody = (string)($_os['body'] ?? ''); ?>
	<span class="pn-badge pn-badge-org-seat" data-tip="<?= $_osThank ?>"><i class="fas fa-landmark" aria-hidden="true"></i> <?php if ($_osBody !== ''): ?><?= htmlspecialchars($_osBody, ENT_QUOTES, 'UTF-8') ?> &middot; <?php endif; ?><?= htmlspecialchars((string)($_os['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
<?php endforeach; ?>
<?php if ($_orgLink): ?>
	<a class="pn-badge pn-badge-org-manage" href="<?= UIR ?>Admin/orgstructure" data-tip="Open the org structure tool to edit the seats you manage"><i class="fas fa-edit"></i> Manage org structure</a>
<?php endif; ?>
