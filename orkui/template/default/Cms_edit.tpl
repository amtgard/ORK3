<?php
/**
 * Cms_edit.tpl — CMS block editor. PLAIN PHP (extract()+include), NEVER Smarty.
 *
 * Receives (from Controller_Cms::edit):
 *   $Page         ['page_id','slug','type','title','status','published_at',
 *                  'hero_media_id','meta_description','is_system','scope_type','scope_id']
 *   $Blocks       list of ['id','type','enabled','order','source','fields'=>[...]]
 *   $IsNew        bool
 *   $BlockCatalog list of ['type','label','group','dynamic','available']
 *   $PageTypes    list of ['type','label','blocks'=>[default block types]]
 *   $Caps         ['create','edit','publish','delete','media','nav','roles' => bool]
 *   UIR, HTTP_TEMPLATE (constants)
 *
 * Posts to CmsAjax: savepage, publish, unpublish, deletepage, mediaupload, medialist.
 */

$page    = isset($Page) && is_array($Page) ? $Page : array();
$blocks  = isset($Blocks) && is_array($Blocks) ? $Blocks : array();
$isNew   = !empty($IsNew);
$catalog = isset($BlockCatalog) && is_array($BlockCatalog) ? $BlockCatalog : array();
$blockAllow = isset($BlockAllow) && is_array($BlockAllow) ? $BlockAllow : array();
$allTags = isset($AllTags) && is_array($AllTags) ? $AllTags : array();
$orgBodies = isset($OrgBodies) && is_array($OrgBodies) ? $OrgBodies : array();
$caps    = isset($Caps) && is_array($Caps) ? $Caps : array();
// Active scope query ('&scope=k:5' or '') threaded onto every intra-admin link
// so breadcrumbs + post-save redirects stay in the current org scope.
$scopeQ  = isset($CmsScopeQuery) ? (string)$CmsScopeQuery : '';

// Page-type enum the meta form offers (mirror controller _pageTypes()).
$pageTypes = isset($PageTypes) && is_array($PageTypes) ? $PageTypes : array(
    array('type' => 'composed',   'label' => 'Landing page'),
    array('type' => 'article',    'label' => 'Article'),
    array('type' => 'media',      'label' => 'Photo gallery'),
    array('type' => 'resource',   'label' => 'Documents & downloads'),
    array('type' => 'blog_index', 'label' => 'News index'),
    array('type' => 'dynamic',    'label' => 'Live ORK data'),
);

// type key => one-line author-facing description (CmsBlockRegistry::PageTypeDefs).
// Rendered under the Type select and swapped on change, so the author reads what
// a type MAKES at the moment they pick it.
$pageTypeDesc = array();
foreach ($pageTypes as $pt) {
    if (!empty($pt['description'])) {
        $pageTypeDesc[(string)$pt['type']] = (string)$pt['description'];
    }
}

// A "type=" hint may arrive on the New-page URL — seed the meta form's type.
// Only honor it if it matches a known page type (allowlist) to avoid
// reflecting an attacker-controlled value into the inline <script> block.
$urlType = isset($_GET['type']) ? trim((string)$_GET['type']) : '';
if ($urlType !== '') {
    $allowedTypes = array_column($pageTypes, 'type');
    if (!in_array($urlType, $allowedTypes, true)) {
        $urlType = '';
    }
}

// "Blank page" from the New-page chooser: a new page of its type that is NOT
// seeded with that type's starter blocks. Only meaningful on a new page.
$isBlank = $isNew && !empty($_GET['blank']);

$pageId       = (int)($page['page_id'] ?? 0);
$pTitle       = (string)($page['title'] ?? '');
$pSlug        = (string)($page['slug'] ?? '');
$pType        = ($isNew && $urlType !== '') ? $urlType : (string)($page['type'] ?? 'composed');
$pMeta        = (string)($page['meta_description'] ?? '');
$pStatus      = (string)($page['status'] ?? 'draft');
$pIsSystem    = !empty($page['is_system']);

// The system/front-door page (is_system, or slug 'home') renders as the public
// cinematic landing — flag it so the editor shows an identity banner.
$isFrontDoor  = ($pIsSystem || strtolower($pSlug) === 'home');


$h = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};

// Catalog used by JS for labels + the Add-block chooser (only `available` blocks
// are offered for adding, but we keep a full label map for any existing block).
$catalogLabels = array();
foreach ($catalog as $c) {
    $catalogLabels[$c['type']] = $c['label'];
}
?>

<?php
/* ---- CMS shell setup (persistent rail + masthead) ---- */
$cmsActive  = 'pages';
$cmsTitle   = $isNew ? 'New Page' : 'Edit: ' . $pTitle;
$cmsCrumbs  = array(
    array('label' => 'Dashboard', 'href' => UIR . 'Cms/dashboard' . $scopeQ),
    array('label' => 'Pages',           'href' => UIR . 'Cms/index' . $scopeQ),
    array('label' => $isNew ? 'New Page' : $pTitle),
);
$cmsActions = '';
include __DIR__ . '/cms/_shell_top.tpl';

ob_start();
?>
<div class="cms-field">
    <label class="cms-label" for="cmsType">Kind of page</label>
    <select class="cms-select" id="cmsType" data-param="type" aria-describedby="cmsTypeHelp">
        <?php foreach ($pageTypes as $pt): ?>
            <option value="<?= $h($pt['type']) ?>" data-help="<?= $h($pageTypeDesc[(string)$pt['type']] ?? '') ?>"<?= (string)$pt['type'] === $pType ? ' selected' : '' ?>><?= $h($pt['label']) ?></option>
        <?php endforeach; ?>
    </select>
    <div class="cms-help" id="cmsTypeHelp"><?= $h($pageTypeDesc[$pType] ?? '') ?></div>
</div>
<div class="cms-field">
    <label class="cms-label" for="cmsMeta">Description for search results</label>
    <textarea class="cms-textarea cms-textarea-short" id="cmsMeta" data-param="meta_description" maxlength="200" data-count="155" aria-describedby="cmsMetaHelp"><?= $h($pMeta) ?></textarea>
    <div class="cms-help cms-meta-help" id="cmsMetaHelp">
        <span>Shown by Google and when someone shares the link. Aim for about 155 characters.</span>
        <span class="cms-meta-count" data-count-for="cmsMeta"></span>
    </div>
</div>
<?php
$mpLabel = 'Photo for shared links';
$mpHelp  = 'Shown when someone posts this page on Discord or Facebook. Without one, the first photo on the page is used.';
$mpName  = 'hero_media_id';
$mpRef   = isset($HeroRef) ? $HeroRef : null;
include __DIR__ . '/cms/_media_param.tpl';
?>
<?php if (!empty($caps['nav']) && !$isFrontDoor): ?>
<label class="cms-check-inline"><input type="checkbox" id="cmsInMenu"<?= !empty($InMenu) ? ' checked' : '' ?>> Show in the menu</label>
<?php endif; ?>
<label class="cms-check-inline"><input type="checkbox" data-param="noindex"<?= !empty($page['noindex']) ? ' checked' : '' ?>> Hide from search engines</label>
<?php
$edSettings = ob_get_clean();

$edBefore = '';
if ($isFrontDoor) {
    $edBefore = '<div class="cms-frontdoor-banner" role="note"><span class="cms-frontdoor-mark"><i class="fas fa-home" aria-hidden="true"></i></span>'
        . '<div class="cms-frontdoor-text"><strong>This is the home page.</strong>'
        . '<span>It is the first thing visitors see.</span></div></div>';
}

$ed = array(
    'kind'         => 'page',
    'id'           => $pageId,
    'isNew'        => $isNew,
    'title'        => $pTitle,
    'slug'         => $pSlug,
    'slugLocked'   => $pIsSystem,
    'slugPrefix'   => (isset($page['scope_type']) && $page['scope_type'] !== 'global' ? '' : (PublicUrl::config()['front'] ?: '')) . '/',
    'status'       => $pStatus,
    'publishedAt'  => (string)($page['published_at'] ?? ''),
    'hasDraft'     => !empty($HasDraft),
    'version'      => isset($VersionToken) ? (string)$VersionToken : '',
    'canEdit'      => !empty($caps['edit']) || !empty($caps['create']),
    'canPublish'   => !empty($caps['publish']),
    'canDelete'    => !empty($caps['delete']) && !$pIsSystem && !$isNew,
    'settings'     => $edSettings,
    'before'       => $edBefore,
    'blockHeading' => 'Page content',
    'seed'         => $isNew && !$isBlank,
    'boot'         => array(
        'blocks' => $blocks, 'catalog' => $catalog, 'labels' => (object)$catalogLabels, 'pageTypes' => $pageTypes,
        'blockAllow' => (object)$blockAllow, 'tags' => $allTags, 'orgBodies' => $orgBodies, 'pageType' => $pType,
    ),
);
include __DIR__ . '/cms/_editor_frame.tpl';
