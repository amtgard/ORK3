<?php

/**
 * XML sitemaps for the public, index-worthy surface (2026-08-23, Ken's plan).
 * See Controller_Sitemap for the routes and the inclusion/exclusion rationale.
 * Each section is a couple of cheap indexed SELECTs (~70ms for all of players
 * on prod) behind a 24h ghettocache; the only regular consumer is Googlebot a
 * few times a day.
 */
class Sitemap extends Ork3
{
    public const CACHE_TTL = 86400;

    // Sitemap protocol caps a file at 50,000 URLs; players (~68k) shard into
    // pages of this size. 40k leaves growth headroom before a third page.
    public const PLAYERS_PER_PAGE = 40000;

    public function IndexXml()
    {
        $key = Ork3::$Lib->ghettocache->key(array('sitemap-index'));
        if (($cache = Ork3::$Lib->ghettocache->get(__CLASS__ . '.index', $key, self::CACHE_TTL)) !== false) {
            return $cache;
        }

        $app = self::Bases()['app'];
        $sitemaps = array($app . 'Sitemap/site', $app . 'Sitemap/core');
        for ($p = 1; $p <= $this->PlayersPageCount(); $p++) {
            $sitemaps[] = $app . 'Sitemap/players/' . $p;
        }

        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.index', $key, ork_sitemap_index_xml($sitemaps));
    }

    public function PlayersPageCount()
    {
        $this->db->Clear();
        $rs = $this->db->DataSet("SELECT COUNT(*) AS c FROM " . DB_PREFIX . "mundane WHERE active = 1");
        $count = ($rs && $rs->Size() > 0 && $rs->Next()) ? (int)$rs->c : 0;
        return max(1, (int)ceil($count / self::PLAYERS_PER_PAGE));
    }

    /**
     * Where each half of the site is addressed. On a split deployment
     * (class.HostSplit.php) the front door and the ORK answer on different
     * hostnames, and a sitemap must name each page on the hostname that serves
     * it, whichever hostname the crawler fetched the sitemap from. That also
     * keeps these cached documents the same for every requester.
     *
     * @return array{app:string,front:string,origin:string} route bases ending in
     *         "Route=", and the front door's scheme+host ('' when UIR is relative)
     */
    public static function Bases($uir = null, $appHost = null, $frontHost = null)
    {
        $uir       = $uir ?? (defined('UIR') ? UIR : '/orkui/index.php?Route=');
        $appHost   = $appHost ?? HostSplit::appHost();
        $frontHost = $frontHost ?? HostSplit::frontDoorHost();

        $onHost = function ($host) use ($uir) {
            return (string)preg_replace('#^(https?://)[^/]+#i', '${1}' . $host, $uir);
        };
        $split = $appHost !== '' && $frontHost !== ''
            && HostSplit::normalize($appHost) !== HostSplit::normalize($frontHost);
        $front = $split ? $onHost($frontHost) : $uir;

        return array(
            'app'    => $split ? $onHost($appHost) : $uir,
            'front'  => $front,
            'origin' => preg_match('#^https?://[^/]+#i', $front, $m) ? $m[0] : '',
        );
    }

    /**
     * The front door: the home page, every published site-wide page, the news
     * index and its posts, and the home of each published kingdom or park site.
     * These are the pages a newcomer is meant to land on.
     */
    public function SiteXml()
    {
        $key = Ork3::$Lib->ghettocache->key(array('sitemap-site'));
        if (($cache = Ork3::$Lib->ghettocache->get(__CLASS__ . '.site', $key, self::CACHE_TTL)) !== false) {
            return $cache;
        }

        $bases = self::Bases();
        $urls  = array();

        try {
            $cms  = new CmsPage();
            $home = $cms->GetHomePage();
            if (!empty($home)) {
                $urls[] = array('loc' => $bases['front'], 'lastmod' => (string)($home['updated_at'] ?? ''));
            }
            $pages = $cms->ListPages(array('status' => 'published', 'scope_type' => 'global', 'scope_id' => 0, 'limit' => 1000));
            foreach ((array)$pages as $pg) {
                $slug = trim((string)($pg['slug'] ?? ''));
                if ($slug === '' || $slug === 'home' || !empty($pg['noindex'])) {
                    continue;
                }
                $urls[] = array(
                    'loc'     => $bases['front'] . 'Page/view/' . rawurlencode($slug),
                    'lastmod' => (string)($pg['updated_at'] ?? ''),
                );
            }

            $posts = (new CmsPost())->ListPosts(array('scope_type' => 'global', 'scope_id' => 0, 'limit' => 1000));
            $rows  = is_array($posts['rows'] ?? null) ? $posts['rows'] : array();
            if (!empty($rows)) {
                $urls[] = array('loc' => $bases['front'] . 'Blog', 'lastmod' => (string)($rows[0]['updated_at'] ?? ''));
            }
            foreach ($rows as $po) {
                $slug = trim((string)($po['slug'] ?? ''));
                if ($slug !== '') {
                    $urls[] = array(
                        'loc'     => $bases['front'] . 'Blog/post/' . rawurlencode($slug),
                        'lastmod' => (string)($po['updated_at'] ?? ($po['published_at'] ?? '')),
                    );
                }
            }

            // Kingdom and park sites live at /k/{slug} and /p/{slug}; without a
            // known origin (a relative UIR) there is no address to give.
            if ($bases['origin'] !== '') {
                $sites = new CmsSite();
                foreach (array('kingdom' => 'k', 'park' => 'p') as $scope => $prefix) {
                    foreach ($sites->PublishedSlugMapByScope($scope) as $slug) {
                        $urls[] = array('loc' => $bases['origin'] . '/' . $prefix . '/' . rawurlencode((string)$slug));
                    }
                }
            }
            // Name each page by its short address where one is configured.
            $cfg    = PublicUrl::config();
            $scheme = strncmp($bases['origin'], 'https', 5) === 0 ? 'https' : 'http';
            $info   = array(new CmsSite(), 'AddressInfo');
            foreach ($urls as &$u) {
                if (strpos($u['loc'], $bases['front']) === 0) {
                    $route = rawurldecode(substr($u['loc'], strlen($bases['front'])));
                    $u['loc'] = PublicUrl::urlFor($route, $cfg, $scheme, $info) ?? $u['loc'];
                } elseif (preg_match('#/[kp]/([a-z0-9-]+)$#', $u['loc'], $m)) {
                    $u['loc'] = PublicUrl::siteUrl($m[1], '', $cfg, $scheme, $info) ?? $u['loc'];
                }
            }
            unset($u);
        } catch (\Throwable $e) {
            // No CMS tables on this deployment yet: an empty, valid sitemap.
            $urls = array();
        }

        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.site', $key, ork_sitemap_xml($urls));
    }

    public function CoreXml()
    {
        $key = Ork3::$Lib->ghettocache->key(array('sitemap-core'));
        if (($cache = Ork3::$Lib->ghettocache->get(__CLASS__ . '.core', $key, self::CACHE_TTL)) !== false) {
            return $cache;
        }

        $uir = self::Bases()['app'];
        $urls = array(
            array('loc' => $uir . 'Recap/trends'),
        );

        $this->db->Clear();
        $rs = $this->db->DataSet("SELECT park_id, modified FROM " . DB_PREFIX . "park WHERE active = 'Active'");
        if ($rs && $rs->Size() > 0) {
            while ($rs->Next()) {
                $urls[] = array('loc' => $uir . 'Park/profile/' . (int)$rs->park_id, 'lastmod' => $rs->modified);
            }
        }

        $this->db->Clear();
        $rs = $this->db->DataSet("SELECT kingdom_id, modified FROM " . DB_PREFIX . "kingdom WHERE active = 'Active'");
        if ($rs && $rs->Size() > 0) {
            while ($rs->Next()) {
                $urls[] = array('loc' => $uir . 'Kingdom/profile/' . (int)$rs->kingdom_id, 'lastmod' => $rs->modified);
            }
        }

        // Occurrence URLs match the pages' own canonicals. Published events
        // only; recent past kept so just-finished events stay crawl-fresh,
        // ancient history left to organic discovery.
        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT cd.event_id, cd.event_calendardetail_id, cd.modified
			   FROM " . DB_PREFIX . "event_calendardetail cd
			   JOIN " . DB_PREFIX . "event e ON e.event_id = cd.event_id AND e.status = 'published'
			  WHERE cd.event_start >= DATE_SUB(NOW(), INTERVAL 12 MONTH)"
        );
        if ($rs && $rs->Size() > 0) {
            while ($rs->Next()) {
                $urls[] = array(
                    'loc' => $uir . 'Event/detail/' . (int)$rs->event_id . '/' . (int)$rs->event_calendardetail_id,
                    'lastmod' => $rs->modified,
                );
            }
        }

        $this->db->Clear();
        $rs = $this->db->DataSet("SELECT week_start, computed_at FROM " . DB_PREFIX . "weekly_recap");
        if ($rs && $rs->Size() > 0) {
            while ($rs->Next()) {
                $urls[] = array('loc' => $uir . 'Recap/index/' . $rs->week_start, 'lastmod' => $rs->computed_at);
            }
        }

        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.core', $key, ork_sitemap_xml($urls));
    }

    public function PlayersXml($page = 1)
    {
        $page = max(1, (int)$page);
        $key = Ork3::$Lib->ghettocache->key(array('sitemap-players-' . $page));
        if (($cache = Ork3::$Lib->ghettocache->get(__CLASS__ . '.players', $key, self::CACHE_TTL)) !== false) {
            return $cache;
        }

        // No lastmod on players, deliberately: ork_mundane.modified is
        // ON UPDATE CURRENT_TIMESTAMP and bumps on ANY row write — bulk
        // migrations and the suspension-expiry sweep stamp thousands of rows
        // at once with zero content change. A lying lastmod teaches Google to
        // ignore lastmod site-wide; a bare <loc> is honest.
        // ORDER BY keeps page boundaries stable between the pages' separate
        // cache fills; a player created mid-day shifts pages at worst, and a
        // sitemap is a hint, not a contract.
        $uir = self::Bases()['app'];
        $urls = array();
        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT mundane_id FROM " . DB_PREFIX . "mundane WHERE active = 1
			  ORDER BY mundane_id
			  LIMIT " . self::PLAYERS_PER_PAGE . " OFFSET " . (($page - 1) * self::PLAYERS_PER_PAGE)
        );
        if ($rs && $rs->Size() > 0) {
            while ($rs->Next()) {
                $urls[] = array('loc' => $uir . 'Player/profile/' . (int)$rs->mundane_id);
            }
        }

        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.players', $key, ork_sitemap_xml($urls));
    }
}
