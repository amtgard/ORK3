<?php
/*
 * The Amtgard home page. Renders the ordered, enabled $FrontDoor blocks through
 * the shared frontdoor/render_blocks.tpl, in the same clean shell as every other
 * public page (Controller::_usePublicShell).
 *
 * The menu and the signed-in bar are blocks here, not chrome, so the leading run
 * of them is rendered before <main>: "Skip to content" has to land after them.
 */
$fdDir       = DIR_TEMPLATE . 'default/frontdoor/';
$fdAssetBase = HTTP_TEMPLATE . 'default/frontdoor/';
require_once $fdDir . '_helpers.tpl';
$fdBlocks    = isset($FrontDoor) && is_array($FrontDoor) ? array_values($FrontDoor) : [];
$fdBody      = $fdBlocks;
$fdBlocks    = [];
while ($fdBody && (empty($fdBody[0]['enabled']) || in_array($fdBody[0]['type'] ?? '', ['marketing_nav', 'member_bar'], true))) {
    $fdBlocks[] = array_shift($fdBody);
}
include $fdDir . '_assets_public.tpl';
include $fdDir . '_assets_site.tpl';
?>
<div class="fd-page fd-org">
<?php include $fdDir . 'render_blocks.tpl'; ?>
<main id="fd-main" class="fd-main" tabindex="-1">
<?php $fdBlocks = $fdBody; ?>
<?php if (!fdBlocksHaveH1($fdBlocks)) : ?>
    <h1 class="fd-sr-only">Amtgard</h1>
<?php endif; ?>
<?php include $fdDir . 'render_blocks.tpl'; ?>
</main>
<?php include $fdDir . 'site_footer.tpl'; ?>
</div>
<script src="<?= $fdAssetBase ?>js/frontdoor.js?v=<?= @filemtime($fdDir . 'js/frontdoor.js') ?>"></script>
