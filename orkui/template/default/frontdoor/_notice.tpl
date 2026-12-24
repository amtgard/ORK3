<?php
/**
 * _notice.tpl — the one-line notice across the top of a site, when one is up.
 * Included under the site header by site_header.tpl and Site_shell.tpl.
 * Written in OGRE → Quick update (CmsNotice).
 */
$fdNotice = '';
if (class_exists('APIModel')) {
    try {
        $fdNotice = (string) (new APIModel('CmsNotice'))->Current($SiteNavScopeType ?? 'global', $SiteNavScopeId ?? 0);
    } catch (\Throwable $e) {
        $fdNotice = '';
    }
}
if ($fdNotice !== ''): ?>
<div class="fd-notice" role="status"><?= htmlspecialchars($fdNotice, ENT_QUOTES) ?></div>
<?php endif; ?>
