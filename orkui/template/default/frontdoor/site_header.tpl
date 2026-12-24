<?php
/**
 * Partial: site_header.tpl  (PLAIN PHP — extract()+include; never Smarty)
 *
 * SITE CHROME — the public navigation bar shared by every front-end page that
 * belongs to the Amtgard site (CMS pages via Page_view, blog index/post). The
 * nav is a property of the SITE, not of any single page, so it is rendered here
 * once as chrome rather than authored into each page's block list.
 *
 * It reuses frontdoor/blocks/marketing_nav.tpl, which is the single renderer of
 * the marketing nav. That partial sources its links from the editable CMS nav
 * store (ork_cms_nav_item, the 'marketing' menu).
 *
 * The logo, the call-to-action button and the login link are the SITE's too, and
 * they are edited in one place: the home page's own nav block. This header reads
 * them from there (CmsPage::SiteNavChrome), so a logo uploaded on the home page
 * is the logo everywhere. The shipped values below are only what a site with no
 * home page falls back to.
 *
 * FUTURE — per-site scoping: today there is exactly one site (Amtgard, global
 * scope), so marketing_nav.tpl resolves GetMenu('marketing', 'global', 0). When
 * the CMS gains kingdom/park sites (the ork_cms_* tables already carry
 * scope_type/scope_id), the owning controller will resolve the current site and
 * pass $siteScopeType / $siteScopeId through here; marketing_nav's GetMenu call
 * becomes scope-aware and the logo/CTA/login below come from per-site settings.
 * The render path does not change — only the menu/settings resolver gains scope.
 */
$siteLogoBase = HTTP_TEMPLATE . 'default/img/frontdoor/';
$siteUir      = defined('UIR') ? UIR : 'index.php?Route=';
$blockFields = [
    'logo'  => ['key' => 'logo', 'src' => $siteLogoBase . 'amtgard-logo.png', 'alt' => 'Amtgard'],
    // Find a Chapter -> the chapter directory (Atlas); ORK Login -> the ORK
    // proper (the Kingdoms Directory). Internal routes resolve through UIR.
    'cta'   => ['label' => 'Find a Chapter', 'href' => $siteUir . 'Atlas'],
    'login' => ['label' => 'ORK Login', 'href' => $siteUir . 'Directory'],
];
if (class_exists('APIModel')) {
    try {
        $siteChrome = (new APIModel('CmsPage'))->SiteNavChrome();
        if (is_array($siteChrome)) {
            $blockFields = $siteChrome + $blockFields;
        }
    } catch (\Throwable $e) {
        // Keep the shipped chrome.
    }
}
include DIR_TEMPLATE . 'default/frontdoor/blocks/marketing_nav.tpl';
include __DIR__ . '/_notice.tpl';
