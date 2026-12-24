<?php

/**
 * CmsLinks — finds links on a site that lead nowhere: to a page that is not
 * published or no longer exists, to a missing file, or to the old amtgard.com
 * site that is being switched off. Links to other people's websites are not
 * followed; this never makes a network request.
 */
class CmsLinks extends CmsBase
{
    /** Hosts of the old Wix site and the files it served. */
    private const OLD_SITE = '~(^|\.)(wixsite\.com|wixstatic\.com|usrfiles\.com|filesusr\.com|editorx\.io)$~i';

    /** @var array<string,string> verdicts already reached in this request */
    private $_seen = array();

    /**
     * Every broken link in a site's live pages, posts and menus.
     *
     * @return array list of ['kind' page|post|menu, 'id', 'where', 'label', 'href', 'problem']
     */
    public function Report($scopeType, $scopeId)
    {
        $scopeType = $this->_normalizeScopeType($scopeType);
        $scopeId   = (int)$scopeId;
        $out       = array();

        foreach (array('page', 'post') as $kind) {
            foreach ($this->_liveBlocks($kind, $scopeType, $scopeId) as $row) {
                foreach ($this->LinksIn(json_decode((string)$row['fields_json'], true)) as $link) {
                    $problem = $this->Problem($link['href'], $scopeType, $scopeId);
                    if ($problem !== '') {
                        $out[] = array('kind' => $kind, 'id' => (int)$row['id'], 'where' => (string)$row['title'],
                            'label' => $link['label'], 'href' => $link['href'], 'problem' => $problem);
                    }
                }
            }
        }
        $nav = new CmsNav();
        foreach (array('header', 'footer') as $menu) {
            foreach ($nav->ListItems($menu, $scopeType, $scopeId) as $item) {
                $href = (string)$item['href'];
                // '#' is a heading over a group of links, which is allowed.
                $problem = empty($item['enabled']) || $href === '#' ? '' : $this->Problem($href, $scopeType, $scopeId);
                if ($problem !== '') {
                    $out[] = array('kind' => 'menu', 'id' => (int)$item['nav_id'], 'where' => 'Menu',
                        'label' => (string)$item['label'], 'href' => $href, 'problem' => $problem);
                }
            }
        }
        return $out;
    }

    /** Enabled blocks of every published page or post in a site. */
    private function _liveBlocks($kind, $scopeType, $scopeId)
    {
        global $DB;
        $DB->Clear();
        $DB->kind       = $kind;
        $DB->scope_type = $scopeType;
        $DB->scope_id   = $scopeId;
        $out = array();
        foreach ($this->_eachRow($DB->DataSet(
            'SELECT o.' . $kind . '_id AS id, o.title, b.fields_json FROM ' . DB_PREFIX . 'cms_block b'
            . ' JOIN ' . DB_PREFIX . 'cms_' . $kind . ' o ON o.' . $kind . '_id = b.owner_id'
            . ' WHERE b.owner_type = :kind AND b.enabled = 1 AND o.scope_type = :scope_type AND o.scope_id = :scope_id'
            . " AND o.status = 'published' AND o.deleted_at IS NULL"
            . ' ORDER BY o.title, b.ordering'
        )) as $row) {
            $out[] = $row;
        }
        return $out;
    }

    /**
     * The links in a block's fields, at any depth: link fields, and anchors in
     * formatted text.
     *
     * @return array list of ['href','label']
     */
    public function LinksIn($fields, $label = '')
    {
        $out = array();
        if (!is_array($fields)) {
            return $out;
        }
        foreach (array('label', 'cta_label', 'button_label', 'title', 'heading', 'name') as $key) {
            if (isset($fields[$key]) && is_string($fields[$key]) && trim($fields[$key]) !== '') {
                $label = trim(strip_tags($fields[$key]));
                break;
            }
        }
        foreach ($fields as $key => $value) {
            if (is_array($value)) {
                // A photo reference carries its own file addresses; not links.
                if (!isset($value['media_id'])) {
                    $out = array_merge($out, $this->LinksIn($value, $label));
                }
            } elseif (is_string($value) && preg_match('/(^|_)(href|url|link)$/', (string)$key)) {
                // A button with no words on it is not drawn, so its blank address is no fault.
                $unused = trim($value) === '#' && isset($fields['label']) && trim((string)$fields['label']) === '';
                if (trim($value) !== '' && !$unused) {
                    $out[] = array('href' => trim($value), 'label' => $label);
                }
            } elseif (is_string($value) && stripos($value, 'href=') !== false
                && preg_match_all('~<a\b[^>]*\shref=(["\'])(.*?)\1[^>]*>(.*?)</a>~is', $value, $found, PREG_SET_ORDER)) {
                foreach ($found as $m) {
                    $out[] = array('href' => trim(html_entity_decode($m[2], ENT_QUOTES)), 'label' => trim(strip_tags($m[3])));
                }
            }
        }
        return $out;
    }

    /**
     * What is wrong with a link, in words for the author; '' when nothing is.
     */
    public function Problem($href, $scopeType, $scopeId)
    {
        $key = $scopeType . ':' . (int)$scopeId . ' ' . $href;
        if (!isset($this->_seen[$key])) {
            $this->_seen[$key] = $this->_problem((string)$href, $scopeType, (int)$scopeId);
        }
        return $this->_seen[$key];
    }

    private function _problem($href, $scopeType, $scopeId)
    {
        if ($href === '#') {
            return 'This link has no address yet.';
        }
        if ($href === '' || $href[0] === '#' || preg_match('/^(mailto|tel):/i', $href)) {
            return '';
        }
        $url  = parse_url($href);
        $host = strtolower((string)($url['host'] ?? ''));
        $path = rawurldecode(trim((string)($url['path'] ?? ''), '/'));
        if (preg_match(self::OLD_SITE, $host)) {
            return 'This is on the old Wix site and stops working when that is switched off.';
        }
        // Pages of the front door itself, however the address is written.
        if ($host === 'amtgard.com' || $host === 'www.amtgard.com') {
            return $path === '' || $this->_pathWorks('global', 0, $path) ? ''
                : 'This is an old amtgard.com address that leads nowhere on the new site.';
        }
        if ($host !== '' && !in_array($host, $this->_ownHosts(), true)) {
            return '';
        }
        if (strpos($path, 'cms-media/') !== false) {
            $file = rtrim(DIR_ASSETS, '/') . '/' . substr($path, strpos($path, 'cms-media/'));
            return is_file($file) ? '' : 'The file no longer exists.';
        }
        if (preg_match('~(?:^|&)Route=([^&#]*)~i', (string)($url['query'] ?? ''), $m)) {
            return $this->_routeProblem(rawurldecode($m[1]), $scopeType, $scopeId);
        }
        if (preg_match('~^[kp]/([^/]+)(?:/(.*))?$~', $path, $m)) {
            return $this->_routeProblem(
                isset($m[2]) && $m[2] !== '' ? 'Site/page/' . $m[1] . '/' . $m[2] : 'Site/view/' . $m[1],
                $scopeType,
                $scopeId
            );
        }
        return '';
    }

    private function _routeProblem($route, $scopeType, $scopeId)
    {
        $parts  = explode('/', trim($route, '/'), 3);
        $action = strtolower($parts[0] . '/' . ($parts[1] ?? ''));
        $tail   = trim($parts[2] ?? '', '/');
        if ($action === 'page/view') {
            return $this->_pathWorks($scopeType, $scopeId, $tail) ? '' : 'The page is not published or no longer exists.';
        }
        if ($action === 'blog/post') {
            return (new CmsPost())->GetPostBySlug($tail, $scopeType, $scopeId) !== null
                ? '' : 'The news post is not published or no longer exists.';
        }
        if (in_array($action, array('site/view', 'site/page', 'site/post', 'site/blog'), true)) {
            $below = explode('/', $tail, 2);
            $sites = new CmsSite();
            $site  = $sites->GetSiteBySlug($below[0]);
            if (empty($site)) {
                $site = $sites->GetSiteByAliasSlug($below[0]);
            }
            if (empty($site) || (string)$site['status'] !== 'published') {
                return 'That website is not published.';
            }
            if ($action === 'site/page' && !preg_match('~^(blog|rss|post/)~', $below[1] ?? '')
                && !$this->_pathWorks((string)$site['scope_type'], (int)$site['scope_id'], $below[1] ?? '')) {
                return 'The page is not published or no longer exists.';
            }
        }
        return '';
    }

    /** Does this address show a page, or forward to something? */
    private function _pathWorks($scopeType, $scopeId, $path)
    {
        $path  = strtolower(trim($path, '/'));
        $pages = new CmsPage();
        if ($path === '' || $pages->GetPageBySlug(basename($path), $scopeType, $scopeId) !== null) {
            return true;
        }
        // The front door's own short addresses that are not pages.
        if ($scopeType === 'global' && preg_match('~^(home|blog|post/.+)$~', $path)) {
            return true;
        }
        return $pages->LookupRedirect($scopeType, $scopeId, $path) !== null;
    }

    private function _ownHosts()
    {
        $hosts = array(HostSplit::appHost(), HostSplit::frontDoorHost(), (string)parse_url(HTTP_UI_REMOTE, PHP_URL_HOST));
        foreach ($hosts as $i => $host) {
            $hosts[$i] = strtolower((string)preg_replace('/:\d+$/', '', (string)$host));
        }
        return array_filter($hosts, 'strlen');
    }
}
