<?php

/*
 * Shared content-block renderer.
 * Expects $fdBlocks in scope: an ordered list of enabled content blocks.
 * Includes one "dumb" partial per block type from frontdoor/blocks/{type}.tpl.
 * Each partial renders $blockFields (+ shared $data + $blockMeta) and fetches nothing.
 *
 * Callers (home page, CMS pages, blog) set $fdBlocks then `include` this file.
 */
$fdBlocks    = isset($fdBlocks) && is_array($fdBlocks) ? $fdBlocks : [];
// Columns.tpl re-enters this renderer once per nested column, so a
// columns-in-columns chain recurses back through here. Thread a depth counter
// (shared across the whole include chain — same variable scope) and render
// nothing past a small max, so a pathological nesting can't overflow the PHP
// call stack. Checked BEFORE incrementing; decremented after the loop below.
$fdRenderDepth = isset($fdRenderDepth) ? (int) $fdRenderDepth : 0;
if ($fdRenderDepth >= 4) {
    return;
}
$fdRenderDepth++;
$fdBlockDir  = DIR_TEMPLATE . 'default/frontdoor/blocks/';
// Shared PLAIN-PHP helpers (fdFormatDate, …) — guarded, so a repeat include (e.g.
// columns.tpl re-entering render_blocks) is a no-op. Blocks below rely on these.
require_once DIR_TEMPLATE . 'default/frontdoor/_helpers.tpl';
// Preview/admin surfaces (an authorized officer previewing an unpublished
// site, or the CMS draft preview) get a visible placeholder when a block throws,
// so authors can see something is wrong. Public visitors keep the silent swallow.
$fdIsPreview = ! empty($SitePreview) || ! empty($PreviewPage);
// Photos come from the media library as it is now, not as it was when the page
// was saved: a corrected description reaches every page at once. Top level only;
// nested columns arrive here already refreshed.
if ($fdRenderDepth === 1 && $fdBlocks && class_exists('APIModel')) {
    try {
        $fdBlocks = (new APIModel('CmsMedia'))->HydrateBlocks($fdBlocks);
    } catch (\Throwable $e) {
        error_log('front-door photo refresh failed: ' . $e->getMessage());
    }
}
foreach ($fdBlocks as $fdBlockIndex => $block) {
    if (empty($block['enabled'])) {
        continue;
    }
    $type = preg_replace('/[^a-z_]/', '', (string) $block['type']);
    $partial = $fdBlockDir . $type . '.tpl';
    // The live preview opens a block in the editor when its section is clicked;
    // this comment is how the preview knows which block a click landed in.
    if (! empty($PreviewLive) && $fdRenderDepth === 1) {
        echo '<!--cms-block:' . (int) $fdBlockIndex . '-->';
    }
    if (! file_exists($partial)) {
        if ($fdIsPreview) {
            echo '<div class="fd-block-error"><strong>This kind of block is no longer supported.</strong>'
                . ' Visitors do not see it. Its content is kept until you delete the block.</div>';
        }
        continue;
    }
    $blockFields = isset($block['fields']) && is_array($block['fields']) ? $block['fields'] : [];
    // On a kingdom or park site, links to "a page" or "the news" mean this
    // site's own. Done here once so no block type can forget it.
    $blockFields = fdSiteLocalizeFields($blockFields, $SiteSlug ?? '');
    $blockMeta   = $block;
    // Contain a broken block: a fatal in one partial must not blank the whole
    // page — skip it and render the rest.
    // Buffer the partial's output so a throw AFTER it has already echoed markup
    // (e.g. an unclosed <div>) can be discarded instead of corrupting the page.
    $fdObLevel = ob_get_level();
    ob_start();
    try {
        include $partial;
        echo ob_get_clean();
    } catch (\Throwable $e) {
        // Discard whatever the failed partial emitted (plus any buffer it left open).
        while (ob_get_level() > $fdObLevel) {
            ob_end_clean();
        }
        // Give operators a signal: a systemically broken block type would
        // otherwise degrade every page silently. Never leak details to the page.
        error_log('front-door block render failed [' . $type . ']: ' . $e->getMessage());
        // Public visitors: intentionally swallow — one bad block shouldn't take
        // down the page. Preview/admin only: emit a small inline placeholder so
        // the author knows a block failed. Never leak exception details.
        if ($fdIsPreview) {
            echo '<div class="fd-block-error">'
                . '<strong>This block could not be rendered.</strong>'
                . ' It is hidden from public visitors.</div>';
        }
    }
}
// Balance the increment above so the shared counter reflects true nesting depth
// (columns.tpl re-enters this renderer in the same scope), not total invocations.
$fdRenderDepth--;
