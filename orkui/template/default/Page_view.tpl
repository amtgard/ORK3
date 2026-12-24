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
<?php include $fdDir . '_assets_site.tpl'; ?>
<?php require_once $fdDir . '_helpers.tpl'; ?>

<div class="fd-page fd-org">
<?php include $fdDir . 'site_header.tpl'; ?>
<main id="fd-main" class="fd-main" tabindex="-1">
<?php if ( ! empty( $Message ) && empty( $fdBlocks ) ) : ?>
	<section class="org-notice">
		<div class="org-notice-card">
			<h1 class="org-notice-title"><?= htmlspecialchars(trim((string) ($page_title ?? '')) ?: 'Page not found', ENT_QUOTES) ?></h1>
			<p class="org-notice-text"><?= htmlspecialchars((string) $Message, ENT_QUOTES) ?></p>
			<a class="org-btn" href="<?= htmlspecialchars(UIR, ENT_QUOTES) ?>">Back to home</a>
		</div>
	</section>
<?php else : ?>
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
<?php if ( $fdCrumbCurrent !== '' && ! fdBlocksHaveH1( $fdBlocks ) ) : ?>
<?php $fdBlocks = fdDropRepeatedTitle( $fdBlocks, $fdCrumbCurrent ); ?>
<div class="org-page-title-wrap">
	<h1 class="org-page-title"><?= htmlspecialchars($fdCrumbCurrent, ENT_QUOTES) ?></h1>
</div>
<?php endif; ?>
<?php include $fdDir . 'render_blocks.tpl'; ?>
<?php endif; ?>
</main>
<?php include $fdDir . 'site_footer.tpl'; ?>
</div>
<script src="<?= $fdAssetBase ?>js/frontdoor.js?v=<?= @filemtime($fdDir . 'js/frontdoor.js') ?>"></script>
