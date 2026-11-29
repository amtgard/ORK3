<?php

/**
 * Make the park finder the front door's main action.
 *
 * The seeded front door sent "Find Amtgard Near You" / "Find a Chapter" to the
 * Atlas (the full map). The park finder block (blocks/park_finder.tpl) answers
 * the newcomer's actual question — who plays near me, when, and where — so this
 * points the stored content at it. Content lives in the database, so shipping
 * the block alone changes nothing a visitor sees; this is the content half.
 *
 * What it does, each step skipped when already true:
 *   1. A published site-wide page `find-a-park` holding the finder exists.
 *   2. The home page has a finder block, directly under its hero.
 *   3. Every button, card and menu link to the Atlas, in any page or post,
 *      points at `find-a-park` instead. The finder itself still offers "Browse
 *      every park on the map". A link written INTO body text is left alone and
 *      listed: its wording usually names the Atlas, and that sentence is an
 *      editor's to reword, not a script's.
 *   4. The home page has a description for search results and link previews,
 *      if it had none.
 *   5. A published `faq` page is in the menu (under Join when that item
 *      exists), if no menu item pointed at it.
 *
 * Every write goes through CmsPage / CmsNav, so revisions are recorded and the
 * render caches are busted exactly as an edit in OGRE would. Links are written
 * host-agnostic ('/orkui/index.php?Route=…'), like every other seed.
 *
 * Idempotent: a second run reports nothing to do.
 *
 * Run (add --dry-run to list the changes without making them):
 *   docker exec ork3-php8-app php \
 *     /var/www/ork.amtgard.com/db-migrations/2026-11-28-cms-front-door-finder.php
 */

require_once __DIR__ . '/_cms_cli_bootstrap.php';

$dryRun = in_array('--dry-run', $argv ?? array(), true);

const FINDER_SLUG = CmsPage::FINDER_SLUG;
const FINDER_HREF = '/orkui/index.php?Route=Page/view/' . FINDER_SLUG;
// Kept under ~155 characters, the length search results show before cutting off.
const HOME_DESCRIPTION = 'Amtgard is a medieval fantasy combat sport played with foam-padded weapons. '
    . 'Hundreds of chapters meet weekly in public parks. Find one near you.';

// A link to the Atlas itself, with or without a baked scheme+host, and not a
// longer route that merely starts with "Atlas".
const ATLAS_LINK = '#(?:https?://[^/\s"\'()<>]+)?(?:/orkui/)?index\.php\?Route=Atlas(?![A-Za-z0-9_/])#i';

global $DB;
$cms     = new CmsPage();
$nav     = new CmsNav();
$report  = array('dry_run' => $dryRun, 'changes' => array(), 'left_for_an_editor' => array());
$note    = function ($line) use (&$report) {
    $report['changes'][] = $line;
};

// YapoDb hands back the first row pre-fetched; Next() advances (Size() is unreliable on PDO).
$rows = function ($sql) use ($DB) {
    $DB->Clear();
    $rs  = $DB->DataSet($sql);
    $out = array();
    if ($rs) {
        $first = $rs->CurrentFieldSet();
        if (!empty($first)) {
            $out[] = $first;
        }
        while ($rs->Next()) {
            $row = $rs->CurrentFieldSet();
            if (!empty($row)) {
                $out[] = $row;
            }
        }
    }
    return $out;
};

// ---- 1. The finder page -----------------------------------------------------
$finderPage = $cms->GetPageBySlug(FINDER_SLUG, 'global', 0, true);
if (empty($finderPage)) {
    $note("create published page '" . FINDER_SLUG . "' with the park finder");
    if (!$dryRun) {
        $pageId = (int) $cms->CreatePage(array(
            'slug'             => FINDER_SLUG,
            'title'            => 'Find a Park',
            'status'           => 'published',
            'meta_description' => 'Find the Amtgard park nearest you: when and where it meets, and the forecast for the day.',
            'scope_type'       => 'global',
            'scope_id'         => 0,
        ));
        if ($pageId <= 0) {
            fwrite(STDERR, "Could not create the '" . FINDER_SLUG . "' page (is the slug held by a draft or trashed page?).\n");
            exit(1);
        }
        $cms->ReplaceBlocks('page', $pageId, array(
            array('type' => 'park_finder', 'enabled' => true, 'order' => 10, 'source' => 'dynamic', 'fields' => array(
                'kicker'  => 'Use your own location or type a place',
                'heading' => 'Find Amtgard Near You',
                'intro'   => '',
            )),
        ));
    }
}

// ---- 2. The finder on the home page -----------------------------------------
$home = $cms->GetHomePage();
if (!empty($home['page_id'])) {
    $homeId = (int) $home['page_id'];
    // ALL blocks, disabled ones included: ReplaceBlocks stores exactly the set it is given.
    $blocks = $cms->GetBlocksForEditor('page', $homeId);
    $has    = false;
    foreach ($blocks as $b) {
        $has = $has || $b['type'] === 'park_finder';
    }
    if (!$has && !empty($blocks)) {
        $finder = array('type' => 'park_finder', 'enabled' => true, 'source' => 'dynamic', 'fields' => array(
            'kicker'  => 'Hundreds of parks. One is near you.',
            'heading' => 'Find Amtgard Near You',
            'intro'   => 'Share your location or type a city to see who plays closest to you, when they next meet, and how to get there.',
        ));
        // Directly under the hero; under the nav/member strip when there is no hero.
        $after = -1;
        foreach ($blocks as $i => $b) {
            if ($b['type'] === 'hero_carousel') {
                $after = $i;
                break;
            }
            if (in_array($b['type'], array('marketing_nav', 'member_bar'), true)) {
                $after = $i;
            }
        }
        array_splice($blocks, $after + 1, 0, array($finder));
        // Renumber so the stored order is the list order.
        foreach ($blocks as $i => $b) {
            unset($blocks[$i]['ordering']);
            $blocks[$i]['order'] = ($i + 1) * 10;
        }
        $note("home page #$homeId: add the park finder under the hero");
        if (!$dryRun && $cms->ReplaceBlocks('page', $homeId, $blocks) < 0) {
            fwrite(STDERR, "Home page #$homeId: the block save did not verify and was rolled back.\n");
            exit(1);
        }
    }

    // ---- 4. The home page's description ------------------------------------
    if (trim((string) ($home['meta_description'] ?? '')) === '') {
        $note("home page #$homeId: set the search/link-preview description");
        if (!$dryRun) {
            $cms->UpdatePage($homeId, array('meta_description' => HOME_DESCRIPTION));
        }
    }
} else {
    $note('no published home page: steps 2 and 4 skipped');
}

// ---- 3. Atlas links -> the finder -------------------------------------------
// Link fields only (a button's or card's href, a "more" link, a menu url).
$linkKeys = array('href' => 1, 'more_href' => 1, 'url' => 1);
$relink = function ($value, $isLink = false) use (&$relink, $linkKeys) {
    if (is_array($value)) {
        $n = 0;
        $prose = 0;
        foreach ($value as $k => $v) {
            list($value[$k], $c, $p) = $relink($v, is_string($k) && isset($linkKeys[$k]));
            $n += $c;
            $prose += $p;
        }
        return array($value, $n, $prose);
    }
    if (!is_string($value) || stripos($value, 'Route=Atlas') === false) {
        return array($value, 0, 0);
    }
    if (!$isLink) {
        return array($value, 0, (int) preg_match_all(ATLAS_LINK, $value));
    }
    $new = preg_replace(ATLAS_LINK, FINDER_HREF, $value, -1, $count);
    return array($new === null ? $value : $new, (int) $count, 0);
};

$owners = $rows(
    'SELECT DISTINCT owner_type, owner_id FROM ' . DB_PREFIX . "cms_block"
    . " WHERE fields_json LIKE '%Route=Atlas%' ORDER BY owner_type, owner_id"
);
foreach ($owners as $owner) {
    $ownerType = (string) $owner['owner_type'];
    $ownerId   = (int) $owner['owner_id'];
    $blocks    = $cms->GetBlocksForEditor($ownerType, $ownerId);
    $total     = 0;
    foreach ($blocks as $i => $b) {
        list($fields, $n, $prose) = $relink(is_array($b['fields']) ? $b['fields'] : array());
        if ($n > 0) {
            $blocks[$i]['fields'] = $fields;
            $total += $n;
            $note(sprintf('%s #%d block #%d (%s): %d Atlas link%s -> %s', $ownerType, $ownerId, (int) $b['id'], $b['type'], $n, $n === 1 ? '' : 's', FINDER_SLUG));
        }
        if ($prose > 0) {
            $report['left_for_an_editor'][] = sprintf('%s #%d block #%d (%s): %d Atlas link%s inside body text', $ownerType, $ownerId, (int) $b['id'], $b['type'], $prose, $prose === 1 ? '' : 's');
        }
    }
    if ($total > 0 && !$dryRun && $cms->ReplaceBlocks($ownerType, $ownerId, $blocks) < 0) {
        fwrite(STDERR, "$ownerType #$ownerId: the block save did not verify and was rolled back.\n");
        exit(1);
    }
}

// ---- 5. FAQ in the menu -------------------------------------------------------
$faq = $cms->GetPageBySlug('faq', 'global', 0, true);
if (!empty($faq['page_id'])) {
    $faqId  = (int) $faq['page_id'];
    $items  = $nav->ListItems('marketing', 'global', 0);
    $linked = false;
    $joinId = null;
    $last   = 0;
    foreach ($items as $item) {
        $linked = $linked || (int) ($item['page_id'] ?? 0) === $faqId;
        if ($item['parent_id'] === null && strcasecmp(trim((string) ($item['label'] ?? '')), 'Join') === 0) {
            $joinId = (int) ($item['nav_id'] ?? ($item['id'] ?? 0));
        }
    }
    if (!$linked && !empty($items)) {
        foreach ($items as $item) {
            if ($item['parent_id'] === ($joinId ?: null)) {
                $last = max($last, (int) $item['ordering']);
            }
        }
        $note('menu: add "FAQ"' . ($joinId ? ' under Join' : ' as a top-level item'));
        if (!$dryRun) {
            $nav->CreateItem(array(
                'menu'       => 'marketing',
                'label'      => 'FAQ',
                'link_type'  => 'page',
                'page_id'    => $faqId,
                'parent_id'  => $joinId ?: null,
                'ordering'   => $last + 10,
                'enabled'    => 1,
                'scope_type' => 'global',
                'scope_id'   => 0,
            ));
        }
    }
}

if (empty($report['changes'])) {
    $report['note'] = 'nothing to do (already applied?)';
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
