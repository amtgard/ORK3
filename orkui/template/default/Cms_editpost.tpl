<?php
/**
 * Cms_editpost.tpl — CMS blog-post editor. PLAIN PHP (extract()+include), NEVER Smarty.
 *
 * Reuses the SHARED block-body editor (cms/_block_editor.tpl) — the SAME engine
 * the page editor uses — for the post BODY, and adds a post-specific META form
 * (title→auto-slug, excerpt, hero image via the shared media picker, tags as a
 * comma input, status + Save/Publish/Delete). Saves via CmsAjax/savepost.
 *
 * Receives (from Controller_Cms::editpost):
 *   $Post         ['post_id','slug','title','excerpt','status','published_at',
 *                  'hero_media_id','author_id','author_name','scope_type',
 *                  'scope_id','tags'=>[['name','slug'],...]]
 *   $Blocks       list of ['id','type','enabled','order','source','fields'=>[...]]
 *   $IsNew        bool
 *   $HeroRef      media-ref ['media_id','src','thumb','alt',...] or null
 *   $BlockCatalog list of ['type','label','group','dynamic','available']
 *   $Caps         ['create','edit','publish','delete','media','nav','roles' => bool]
 *   UIR, HTTP_TEMPLATE (constants)
 *
 * Posts to CmsAjax: savepost, publishpost, unpublishpost, deletepost, mediaupload, medialist.
 */

$post    = isset($Post) && is_array($Post) ? $Post : array();
$blocks  = isset($Blocks) && is_array($Blocks) ? $Blocks : array();
$isNew   = !empty($IsNew);
$catalog = isset($BlockCatalog) && is_array($BlockCatalog) ? $BlockCatalog : array();
$blockAllow = isset($BlockAllow) && is_array($BlockAllow) ? $BlockAllow : array();
$allTags = isset($AllTags) && is_array($AllTags) ? $AllTags : array();
$orgBodies = isset($OrgBodies) && is_array($OrgBodies) ? $OrgBodies : array();
$caps    = isset($Caps) && is_array($Caps) ? $Caps : array();
$heroRef = (isset($HeroRef) && is_array($HeroRef)) ? $HeroRef : null;
// Active scope query ('&scope=k:5' or '') threaded onto every intra-admin link
// so breadcrumbs + post-save redirects stay in the current org scope.
$scopeQ  = isset($CmsScopeQuery) ? (string)$CmsScopeQuery : '';

$postId      = (int)($post['post_id'] ?? 0);
$pTitle      = (string)($post['title'] ?? '');
$pSlug       = (string)($post['slug'] ?? '');
$pExcerpt    = (string)($post['excerpt'] ?? '');
$pStatus     = (string)($post['status'] ?? 'draft');
$pAuthor     = trim((string)($post['author_name'] ?? ''));

$tags = (isset($post['tags']) && is_array($post['tags'])) ? $post['tags'] : array();
$tagNames = array();
foreach ($tags as $tg) {
    $n = trim((string)($tg['name'] ?? ''));
    if ($n !== '') {
        $tagNames[] = $n;
    }
}
$tagStr = implode(', ', $tagNames);


$h = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};

// Catalog label map (for the shared engine).
$catalogLabels = array();
foreach ($catalog as $c) {
    $catalogLabels[$c['type']] = $c['label'];
}
?>

<?php
/* ---- CMS shell setup (persistent rail + masthead) ---- */
$cmsActive  = 'posts';
$cmsTitle   = $isNew ? 'New Post' : 'Edit: ' . $pTitle;
$cmsCrumbs  = array(
    array('label' => 'Dashboard', 'href' => UIR . 'Cms/dashboard' . $scopeQ),
    array('label' => 'Posts',           'href' => UIR . 'Cms/posts' . $scopeQ),
    array('label' => $isNew ? 'New Post' : $pTitle),
);
$cmsSub     = $pAuthor !== '' ? 'By ' . $pAuthor : '';
$cmsActions = '';
include __DIR__ . '/cms/_shell_top.tpl';

ob_start();
?>
<div class="cms-field">
    <label class="cms-label" for="cmsExcerpt">Summary</label>
    <textarea class="cms-textarea cms-textarea-short" id="cmsExcerpt" data-param="excerpt" aria-describedby="cmsExcerptHelp"><?= $h($pExcerpt) ?></textarea>
    <div class="cms-help" id="cmsExcerptHelp">One or two sentences, shown in the list of posts and in search results.</div>
</div>
<?php
$mpLabel = 'Main photo';
$mpHelp  = 'Shown at the top of the post, in the list of posts and on shared links.';
$mpName  = 'hero_media_id';
$mpRef   = $heroRef;
include __DIR__ . '/cms/_media_param.tpl';
?>
<div class="cms-field">
    <label class="cms-label" for="cmsTags">Topics</label>
    <input type="text" class="cms-input" id="cmsTags" data-param="tags" value="<?= $h($tagStr) ?>" aria-describedby="cmsTagsHelp">
    <div class="cms-help" id="cmsTagsHelp">Separate topics with commas, for example: news, tournament.</div>
</div>
<?php
$edSettings = ob_get_clean();

$ed = array(
    'kind'         => 'post',
    'id'           => $postId,
    'isNew'        => $isNew,
    'title'        => $pTitle,
    'slug'         => $pSlug,
    'slugLocked'   => false,
    'slugPrefix'   => '/post/',
    'status'       => $pStatus,
    'publishedAt'  => (string)($post['published_at'] ?? ''),
    'hasDraft'     => !empty($HasDraft),
    'version'      => isset($VersionToken) ? (string)$VersionToken : '',
    'canEdit'      => !empty($caps['edit']) || !empty($caps['create']),
    'canPublish'   => !empty($caps['publish']),
    'canDelete'    => !empty($caps['delete']) && !$isNew,
    'settings'     => $edSettings,
    'blockHeading' => 'Post content',
    'seed'         => false,
    'boot'         => array(
        'blocks' => $blocks, 'catalog' => $catalog, 'labels' => (object)$catalogLabels, 'pageTypes' => array(),
        'blockAllow' => (object)$blockAllow, 'tags' => $allTags, 'orgBodies' => $orgBodies, 'pageType' => 'post',
    ),
);
include __DIR__ . '/cms/_editor_frame.tpl';
