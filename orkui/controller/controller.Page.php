<?php

require_once __DIR__ . '/trait.CmsScope.php';

/**
 * Controller_Page — renders a published CMS page through the shared block renderer.
 *
 * Route: Page/view/{slug}  →  Controller_Page::view($slug)
 * (the framework passes the route's 3rd segment as the action arg).
 *
 * view() here is a plain action: the framework's render step is $C->render()
 * (base Controller), so an action named view() no longer collides with it.
 *
 * Published global pages only (v2 scope). Blocks come from the CmsPage lib and
 * render via the same frontdoor/render_blocks.tpl partial the home page uses, so
 * CMS pages inherit the front-door block styling.
 */
class Controller_Page extends Controller
{
    use CmsScopeContext;

    /** v2 scope: org-wide. */
    private static $SCOPE = array('type' => 'global', 'id' => 0);

    public function __construct($call = null, $method = null)
    {
        parent::__construct($call, $method);
        unset($this->data['menu']['kingdom'], $this->data['menu']['park']);
    }

    public function view($slug = null)
    {
        $this->template = 'Page_view.tpl';
        $this->data['IsFrontDoor'] = false;
        // Distinct from the front-door home: still a CMS-styled public page, so the
        // brand serif (MedievalSharp) must load (default.theme gates on this flag).
        $this->data['IsCmsPage'] = true;
        $this->_usePublicShell();
        // Global-scope CMS pages are the Amtgard-level site, so the tab reads
        // "Amtgard - About" / "Amtgard - Mission" rather than the in-app "ORK 3:".
        $this->data['SiteTitleOrg'] = self::PUBLIC_SITE_BRAND;

        $slug = trim((string) $slug);
        $this->load_model('CmsPage');
        // One GhettoCache-backed bundle (page row + its enabled blocks) instead
        // of a separate GetPageBySlug() + GetPageBlocks() pair.
        $bundle = ($slug !== '') ? $this->CmsPage->get_page_with_blocks('global', 0, $slug) : null;
        $page   = (is_array($bundle) && !empty($bundle['page'])) ? $bundle['page'] : null;

        if (empty($page)) {
            $this->_redirectRetired($slug);
            http_response_code(404);
            $this->data['Message']    = 'Page not found.';
            $this->data['page_title'] = 'Page not found';
            $this->data['FrontDoor']  = [];
            $this->data['no_index']   = true;
            return;
        }

        $this->data['FrontDoor']  = (is_array($bundle) && isset($bundle['blocks']) && is_array($bundle['blocks']))
            ? $bundle['blocks'] : array();
        $this->_attachFrontDoorTheme();
        $this->data['page_title'] = $page['title'];

        // Per-page canonical + Open Graph (mirrors Controller_Site::_setPageMeta)
        // so a shared CMS page carries its own canonical/og:* instead of leaking the
        // global front-door defaults.
        $this->_setPageMeta($page, $slug);

        // Wayfinding: breadcrumbs (root → current) + active-nav matching.
        $this->data['CurrentSlug']  = $slug;
        $this->data['CurrentPage']  = $page;
        $this->data['PageAncestors'] = $this->CmsPage->GetPageAncestors((int) $page['page_id']);

        // Show the floating editor FAB to CMS editors (rendered by default.theme).
        // Single shared edit-scope gate (CmsCan-backed). No new-post FAB here
        // — a page surface never offers one.
        $this->_cmsFabData(
            $this->_uid(),
            self::$SCOPE,
            UIR . 'Cms/edit/' . (int) $page['page_id'],
            'Edit this page'
        );
    }

    /**
     * A renamed or retired address → 301. Also flattens /parent/child onto the
     * child's own address. Returns when there is nowhere to send the visitor.
     */
    private function _redirectRetired($path)
    {
        $path = strtolower(trim((string) $path, '/'));
        if ($path === '') {
            return;
        }
        $to   = $this->CmsPage->lookup_redirect('global', 0, $path);
        $slug = '';
        if (is_array($to) && !empty($to['to_page_id'])) {
            $target = $this->CmsPage->get_page((int) $to['to_page_id']);
            $slug   = (string) ($target['slug'] ?? '');
        } elseif (!is_array($to) && strpos($path, '/') !== false) {
            $slug = basename($path);
            if (empty($this->CmsPage->get_page_with_blocks('global', 0, $slug))) {
                return;
            }
        }
        $url = (string) ($to['url'] ?? '');
        if ($slug !== '') {
            // Straight to the short address where there is one: a single hop.
            $route = 'Page/view/' . rawurlencode($slug);
            $url   = PublicUrl::urlFor($route, PublicUrl::config(), CmsMeta::Scheme(), fn () => null) ?? UIR . $route;
        }
        if ($url === '' || $slug === $path) {
            return;
        }
        http_response_code(301);
        header('Location: ' . $url, true, 301);
        exit;
    }

    /**
     * Publish a per-page $PageMeta (canonical + og:*) for a global CMS page,
     * mirroring Controller_Site::_setPageMeta. Canonical is the page's public
     * Page/view URL (built from UIR); og:image comes from the page's hero_media_id
     * when set (else default.theme's ORK fallback applies).
     *
     * @param array  $page page row (title, meta_description, hero_media_id, slug)
     * @param string $slug the requested slug
     */
    private function _setPageMeta($page, $slug)
    {
        $slug = trim((string) $slug);
        $canon = ($slug === 'home' || $slug === '')
            ? UIR
            : UIR . 'Page/view/' . rawurlencode($slug);

        // og:image ← hero (absolute); relative media urls get the request origin.
        $ogImage = '';
        $mediaId = (int) ($page['hero_media_id'] ?? 0);
        if ($mediaId > 0) {
            $this->load_model('CmsMedia');
            $hm = $this->CmsMedia->get_media($mediaId);
            if (is_array($hm) && !empty($hm['url'])) {
                $ogImage = CmsMeta::Absolutize((string) $hm['url'], CmsMeta::Origin());
            }
        }

        $blocks = $this->data['FrontDoor'] ?? array();
        $this->load_model('CmsSeo');
        if ($ogImage === '') {
            $ogImage = CmsMeta::Absolutize($this->CmsSeo->first_photo($blocks), CmsMeta::Origin());
        }
        if (!empty($page['noindex'])) {
            $this->data['no_index'] = true;
        }

        // NOTE: a GLOBAL CMS page falls back to the application brand, where an
        // org-site page falls back to that site's NAME (Controller_Site). Keep both
        // fallbacks at their call sites — CmsMeta must not homogenize them.
        // default.theme takes <meta name="description"> from $meta_description,
        // not from PageMeta; without this every page shows the stock ORK line.
        $desc                           = trim((string) ($page['meta_description'] ?? ''));
        $this->data['meta_description'] = $desc;

        $title = trim((string) ($page['title'] ?? ''));
        $this->data['PageMeta'] = CmsMeta::Build(array(
            'canonical'   => $canon,
            'og_type'     => 'article',
            'og_title'    => ($title !== '' ? $title : self::APP_BRAND),
            'og_desc'     => $desc,
            'og_image'    => $ogImage,
            'og_sitename' => self::APP_BRAND,
        ));
    }
}
