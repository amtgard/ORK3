<?php

/**
 * Seed the Privacy Policy and Terms of Service pages the site footer links to,
 * at the slugs amtgard.com serves them on. Text copied from amtgard.com.
 *
 * Create-only: a page that already exists (any status) is left alone, so edits
 * made in OGRE are never overwritten. Run once per environment:
 *   docker exec ork3-php8-app php /var/www/ork.amtgard.com/db-migrations/2026-12-23-cms-seed-legal.php
 */

require_once __DIR__ . '/_cms_cli_bootstrap.php';

$cms = new CmsPage();
$now = date('Y-m-d H:i:s');
$by  = 1;

foreach (array('privacy-policy', 'terms-of-service') as $slug) {
    if (!empty($cms->GetPageBySlug($slug, 'global', 0, false))) {
        echo "$slug: exists, left alone\n";
        continue;
    }
    $spec = json_decode((string) file_get_contents(__DIR__ . "/amtgard-specs/legal/$slug.json"), true);
    if (!is_array($spec) || empty($spec['body'])) {
        fwrite(STDERR, "$slug: missing or unreadable spec\n");
        exit(1);
    }
    $pid = (int) $cms->CreatePage(array(
        'slug' => $slug, 'type' => 'article', 'title' => $spec['title'],
        'meta_description' => $spec['meta_description'], 'status' => 'published', 'published_at' => $now,
        'scope_type' => 'global', 'scope_id' => 0, 'is_system' => 0,
        'created_by' => $by, 'created_at' => $now, 'updated_by' => $by, 'updated_at' => $now,
    ));
    if ($pid <= 0) {
        fwrite(STDERR, "$slug: FAILED to create\n");
        exit(1);
    }
    $cms->SetStatus($pid, 'published', $by);
    $n = $cms->ReplaceBlocks('page', $pid, array(
        array('type' => 'heading', 'enabled' => 1, 'order' => 0, 'source' => 'authored',
            'fields' => array('text' => $spec['title'], 'level' => 1, 'align' => 'center')),
        array('type' => 'rich_text', 'enabled' => 1, 'order' => 1, 'source' => 'authored',
            'fields' => array('align' => 'left', 'body' => $spec['body'])),
    ));
    echo "$slug: page_id=$pid, blocks=$n\n";
}
