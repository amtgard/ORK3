<?php
/*
 * CMS page view — renders a published page's blocks through the shared
 * frontdoor/render_blocks.tpl partial, so CMS pages inherit front-door styling.
 * $FrontDoor = ordered enabled blocks (from Controller_Page::view).
 * $Message   = set (e.g. "Page not found.") when there is no page to render.
 */
$fdDir       = DIR_TEMPLATE . 'default/frontdoor/';
$fdAssetBase = HTTP_TEMPLATE . 'default/frontdoor/';
$fdBlocks    = isset( $FrontDoor ) && is_array( $FrontDoor ) ? $FrontDoor : [];
?>
<?php include $fdDir . '_assets_public.tpl'; ?>
<?php include $fdDir . '_assets_inshell.tpl'; ?>

<?php if ( ! empty( $Message ) && empty( $fdBlocks ) ) : ?>
<div class="fd-page">
<?php include $fdDir . 'site_header.tpl'; ?>
	<p class="fd-empty-page"><?= htmlspecialchars((string) $Message, ENT_QUOTES) ?></p>
</div>
<?php else : ?>
<div class="fd-page">
<?php include $fdDir . 'site_header.tpl'; ?>
<?php
// Wayfinding breadcrumbs: Home › ancestors › current (current is plain text).
$fdCrumbAncestors = (isset($PageAncestors) && is_array($PageAncestors)) ? $PageAncestors : [];
$fdCrumbCurrent   = (isset($CurrentPage) && is_array($CurrentPage)) ? (string) ($CurrentPage['title'] ?? '') : '';
if ($fdCrumbCurrent !== ''):
?>
<nav class="fd-breadcrumbs" aria-label="Breadcrumb">
	<?php // On the ORK's own host the site root is the Kingdoms Directory, so "Home" names the landing page there (class.HostSplit.php). ?>
	<a href="<?= htmlspecialchars(class_exists('HostSplit') ? HostSplit::navHref(UIR, (string) ($_SERVER['HTTP_HOST'] ?? ''), HostSplit::appHost(), HostSplit::frontDoorHost()) : UIR, ENT_QUOTES) ?>">Home</a>
	<?php foreach ($fdCrumbAncestors as $fdAnc): ?>
		<?php if (!is_array($fdAnc)) { continue; } ?>
		<span class="fd-crumb-sep" aria-hidden="true">&rsaquo;</span>
		<?php if (trim((string) ($fdAnc['slug'] ?? '')) !== ''): ?>
			<a href="<?= htmlspecialchars(UIR . 'Page/view/' . rawurlencode((string) ($fdAnc['slug'] ?? '')), ENT_QUOTES) ?>"><?= htmlspecialchars((string) ($fdAnc['title'] ?? ''), ENT_QUOTES) ?></a>
		<?php else: ?>
			<span class="fd-crumb-private"><?= htmlspecialchars((string) ($fdAnc['title'] ?? ''), ENT_QUOTES) ?></span>
		<?php endif; ?>
	<?php endforeach; ?>
	<span class="fd-crumb-sep" aria-hidden="true">&rsaquo;</span>
	<span class="fd-crumb-current" aria-current="page"><?= htmlspecialchars($fdCrumbCurrent, ENT_QUOTES) ?></span>
</nav>
<?php endif; ?>
<?php include $fdDir . 'render_blocks.tpl'; ?>
</div>
<?php endif; ?>
<script src="<?= $fdAssetBase ?>js/frontdoor.js?v=<?= @filemtime($fdDir . 'js/frontdoor.js') ?>"></script>
