<?php
/**
 * Cms_preview.tpl — CMS draft preview.
 * PLAIN PHP (extract()+include), NEVER Smarty. Use <?php ?>/<?= ?> only.
 *
 * Renders a page's or post's CURRENT (draft) enabled blocks through the shared
 * frontdoor/render_blocks.tpl, behind an "Unpublished · Preview" banner that
 * carries a Publish button when the viewer may publish.
 *
 * Receives (from Controller_Cms::preview / CmsAjax::previewblocks):
 *   $FrontDoor   array   ordered enabled blocks to render
 *   $PreviewPage array   the page/post row, or null when it was not found
 *   $PreviewKind string  'postrow' for a blog post; anything else = a page
 *   $PreviewLive bool    true when rendering the editor's UNSAVED blocks
 *   $CanPublish  bool    whether the viewer may publish this row
 *   $HasDraft    bool    the row is public and has changes waiting
 *   $PreviewRevisionDate string set when an earlier version is shown
 *   $Message     string  set when the row was not found
 *   $CmsCsrf     string  CSRF token for the inline Publish POST
 *   $CmsScopeQuery string '&scope=k:5' (or '') appended to the publish endpoint
 */
$h = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};

$fdDir       = DIR_TEMPLATE . 'default/frontdoor/';
$fdAssetBase = HTTP_TEMPLATE . 'default/frontdoor/';
$fdBlocks    = isset($FrontDoor) && is_array($FrontDoor) ? $FrontDoor : array();
$pvTitle     = (!empty($PreviewPage) && isset($PreviewPage['title'])) ? (string)$PreviewPage['title'] : '';
$pvStatus    = (!empty($PreviewPage) && isset($PreviewPage['status'])) ? (string)$PreviewPage['status'] : 'draft';
$pvPending   = !empty($HasDraft);
$pvRevision  = isset($PreviewRevisionDate) ? (string)$PreviewRevisionDate : '';
$pvCanPublish = !empty($CanPublish) && ($pvStatus !== 'published' || $pvPending);
$pvKind       = (isset($PreviewKind) && $PreviewKind === 'postrow') ? 'post' : 'page';
$pvId         = ($pvKind === 'post') ? (int)($PreviewPage['post_id'] ?? 0) : (int)($PreviewPage['page_id'] ?? 0);
$pvScopeQuery = isset($CmsScopeQuery) ? (string)$CmsScopeQuery : '';
// Set by CmsAjax/previewblocks, which renders the editor's UNSAVED blocks.
// The badge has to say so — "Unpublished · Preview" reads as "this is the draft
// on record", and it isn't; nothing on screen has been saved yet.
$pvLive       = !empty($PreviewLive);
$pvPublishUrl = UIR . ($pvKind === 'post' ? 'CmsAjax/publishpost' : 'CmsAjax/publish') . $pvScopeQuery;
$pvIdField    = ($pvKind === 'post') ? 'post_id' : 'page_id';
?>
<?php include $fdDir . '_assets_public.tpl'; ?>
<?php include $fdDir . '_assets_site.tpl'; ?>
<?php
// .cms-preview-* styling lives in frontdoor/css/blocks.css, which the
// _assets_public.tpl include above links.
?>

<div class="cms-preview-banner">
    <span class="cms-preview-badge"><?php
        if ($pvLive) {
            echo 'Unsaved · Live preview';
        } elseif ($pvRevision !== '') {
            echo 'Earlier version · ' . $h(date('M j, Y g:i A', strtotime($pvRevision)));
        } elseif ($pvPending) {
            echo 'Changes not live yet · Preview';
        } else {
            echo ($pvStatus === 'published' ? 'Published' : 'Unpublished') . ' · Preview';
        }
    ?></span>
    <?php if ($pvTitle !== '') : ?><span class="cms-preview-title"><?= $h($pvTitle) ?></span><?php endif; ?>
    <?php if ($pvCanPublish && $pvId > 0) : ?>
        <button type="button" class="cms-preview-publish" id="cmsPreviewPublish"
            data-endpoint="<?= $h($pvPublishUrl) ?>"
            data-field="<?= $h($pvIdField) ?>"
            data-id="<?= $pvId ?>"><i class="fas fa-globe"></i> <?= $pvPending && $pvStatus === 'published' ? 'Update live ' . $pvKind : 'Publish' ?></button>
    <?php endif; ?>
</div>

<?php if (!empty($Message) && empty($fdBlocks)) : ?>
<div class="fd-page fd-org">
    <p style="padding:2rem;text-align:center;"><?= $h($Message) ?></p>
</div>
<?php else : ?>
<?php
// The title is printed exactly as the published page prints it: once, unless a
// block already supplies the heading. A home page never shows "Home".
require_once $fdDir . '_helpers.tpl';
$pvIsHome = $pvKind === 'page' && (string) ($PreviewPage['slug'] ?? '') === 'home';
$pvShowH1 = $pvTitle !== '' && !$pvIsHome
    && !fdBlocksHaveH1($fdBlocks, (string) ($SiteNavScopeType ?? ''), (int) ($SiteNavScopeId ?? 0));
?>
<div class="fd-page fd-org">
<main id="fd-main" class="fd-main" tabindex="-1">
<?php if ($pvShowH1) : ?>
<?php $fdBlocks = $pvKind === 'page' ? fdDropRepeatedTitle($fdBlocks, $pvTitle) : $fdBlocks; ?>
<div class="org-page-title-wrap"><h1 class="org-page-title"><?= $h($pvTitle) ?></h1></div>
<?php endif; ?>
<?php include $fdDir . 'render_blocks.tpl'; ?>
</main>
</div>
<script src="<?= $fdAssetBase ?>js/frontdoor.js?v=<?= @filemtime($fdDir . 'js/frontdoor.js') ?>"></script>
<?php endif; ?>

<?php if ($pvCanPublish && $pvId > 0) : ?>
<script>
window.CMS_CSRF = "<?= $h($CmsCsrf ?? '') ?>";
(function () {
    var btn = document.getElementById('cmsPreviewPublish');
    if (!btn) { return; }
    btn.addEventListener('click', function () {
        var endpoint = btn.getAttribute('data-endpoint');
        var field    = btn.getAttribute('data-field');
        var id       = btn.getAttribute('data-id');
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Publishing\u2026';
        fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': (window.CMS_CSRF || '') },
            body: field + '=' + encodeURIComponent(id)
        }).then(function (r) {
            if (!r.ok) { throw new Error('HTTP ' + r.status); }
            return r.json();
        }).then(function (d) {
            if (d && d.ok === true) { location.reload(); }
            else { throw new Error('publish failed'); }
        }).catch(function () {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-globe"></i> Publish \u2014 retry';
        });
    });
})();
</script>
<?php endif; ?>
