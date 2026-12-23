<?php

/**
 * Give the site-wide pages their final addresses: amtgard.com's own where it has
 * one, a short one otherwise. Every other seeded page already matches.
 *
 * Re-runnable: a page is renamed only while the old address exists and the new
 * one is free. The rename goes through CmsPage, which records the 301.
 *   docker exec ork3-php8-app php /var/www/ork.amtgard.com/db-migrations/2026-12-23c-cms-page-addresses.php
 */

require_once __DIR__ . '/_cms_cli_bootstrap.php';

$renames = array(
    'board-of-directors' => 'bod',        // amtgard.com/bod
    'team-leads'         => 'teamleads',  // amtgard.com/teamleads
    'test-cms'           => 'test-page',  // amtgard.com/test-page
    'media-gallery'      => 'photos',
    'catalog-demo'       => 'catalog',
);

$cms = new CmsPage();
foreach ($renames as $old => $new) {
    $page = $cms->GetPageBySlug($old, 'global', 0, false);
    if (empty($page)) {
        echo "$old: not here\n";
        continue;
    }
    if (!empty($cms->GetPageBySlug($new, 'global', 0, false))) {
        echo "$old: '$new' is already taken, left alone\n";
        continue;
    }
    $ok = $cms->UpdatePage((int) $page['page_id'], array('slug' => $new, 'updated_by' => 1, 'updated_at' => date('Y-m-d H:i:s')));
    $done = $ok && !empty($cms->GetPageBySlug($new, 'global', 0, false));
    echo $done ? "$old -> $new\n" : "$old: rename FAILED\n";
}
