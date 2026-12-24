<?php

/**
 * CmsHealth — the dashboard's to-do list: things on a site that a visitor would
 * notice, each with the one screen that fixes it. Reads only.
 */
class CmsHealth extends CmsBase
{
    /** Text older starter pages left for the webmaster, which visitors can read. */
    private const LEFTOVER = '/replace this placeholder|lorem ipsum/i';

    /**
     * @return array list of ['title','detail','route' (the screen that fixes it),'fix' (its button)]
     */
    public function Report($scopeType, $scopeId)
    {
        $scopeType = $this->_normalizeScopeType($scopeType);
        $scopeId   = (int)$scopeId;
        $out = $this->_meetingTime($scopeType, $scopeId);
        if ($scopeType !== 'global') {
            $out = array_merge($out, $this->_homePage($scopeType, $scopeId));
        }
        return array_merge(
            $out,
            $this->_pages($scopeType, $scopeId),
            $this->_links($scopeType, $scopeId),
            $this->_photos($scopeType, $scopeId)
        );
    }

    /** A park nobody can find the time of is a park nobody visits. */
    private function _meetingTime($scopeType, $scopeId)
    {
        global $DB;
        if ($scopeType !== 'park') {
            return array();
        }
        $DB->Clear();
        $DB->park_id = $scopeId;
        $row = $this->_firstRow($DB->DataSet(
            'SELECT COUNT(*) AS days FROM ' . DB_PREFIX . 'parkday WHERE park_id = :park_id'
        ));
        if ($row === null || (int)$row['days'] > 0) {
            return array();
        }
        return array(array(
            'title'  => 'No meeting time',
            'detail' => 'The ORK has no park day for this park, so visitors cannot tell when to come.',
            'route'  => 'Park/profile/' . $scopeId,
            'fix'    => 'Add a park day',
        ));
    }

    private function _homePage($scopeType, $scopeId)
    {
        $site = (new CmsSite())->GetSiteForScope($scopeType, $scopeId);
        if (empty($site)) {
            return array();
        }
        $home = (int)$site['home_page_id'] > 0 ? (new CmsPage())->GetPage((int)$site['home_page_id']) : null;
        if ($home !== null && $home['status'] === 'published') {
            return array();
        }
        return array(array(
            'title'  => $home === null ? 'No home page' : 'The home page is not published',
            'detail' => 'Visitors to the front of your site see "This site is being built".',
            'route'  => $home === null ? 'Cms/settings' : 'Cms/edit/' . (int)$home['page_id'],
            'fix'    => $home === null ? 'Choose one' : 'Open it',
        ));
    }

    /** Pages still holding starter text, showing nothing, or carrying a note to the webmaster. */
    private function _pages($scopeType, $scopeId)
    {
        global $DB;
        $found = array();
        if ($scopeType !== 'global') {
            foreach ((new CmsSite())->SeedContentStatus($scopeType, $scopeId)['pages'] as $page) {
                if ($page['renders_nothing']) {
                    $found[$page['page_id']] = array($page['title'], 'Nothing on this page shows up on your site yet.');
                } elseif ($page['is_untouched']) {
                    $found[$page['page_id']] = array($page['title'], 'Still the starter text from when your site was created.');
                }
            }
        }
        $DB->Clear();
        $DB->scope_type = $scopeType;
        $DB->scope_id   = $scopeId;
        foreach ($this->_eachRow($DB->DataSet(
            'SELECT p.page_id, p.title, b.fields_json FROM ' . DB_PREFIX . 'cms_page p'
            . ' JOIN ' . DB_PREFIX . "cms_block b ON b.owner_type = 'page' AND b.owner_id = p.page_id AND b.enabled = 1"
            . ' WHERE p.scope_type = :scope_type AND p.scope_id = :scope_id AND p.deleted_at IS NULL'
            . " AND p.status = 'published'"
            . " AND (b.fields_json LIKE '%eplace this placeholder%' OR b.fields_json LIKE '%orem ipsum%')"
        )) as $row) {
            if (preg_match(self::LEFTOVER, strip_tags((string)$row['fields_json']))) {
                $found[(int)$row['page_id']] = array($row['title'], 'Visitors can read instructions that were meant for you, such as "Replace this placeholder".');
            }
        }
        $out = array();
        foreach ($found as $pageId => $item) {
            $out[] = array('title' => $item[0], 'detail' => $item[1], 'route' => 'Cms/edit/' . $pageId, 'fix' => 'Edit');
        }
        return $out;
    }

    /** One line per page, however many of its links are broken. */
    private function _links($scopeType, $scopeId)
    {
        $routes = array('page' => 'Cms/edit/', 'post' => 'Cms/editpost/');
        $group  = array();
        foreach ((new CmsLinks())->Report($scopeType, $scopeId) as $link) {
            $group[$link['kind'] . ($link['kind'] === 'menu' ? '' : $link['id'])][] = $link;
        }
        $out = array();
        foreach ($group as $links) {
            $first = $links[0];
            $names = array();
            foreach ($links as $link) {
                $names[] = '“' . ($link['label'] !== '' ? $link['label'] : $link['href']) . '”';
            }
            $names = array_values(array_unique($names));
            $more  = count($names) - 3;
            $out[] = array(
                'title'  => $first['where'] . ': ' . (count($links) === 1 ? 'a link does not work' : count($links) . ' links do not work'),
                'detail' => implode(', ', array_slice($names, 0, 3)) . ($more > 0 ? ' and ' . $more . ' more' : '') . '. ' . $first['problem'],
                'route'  => $first['kind'] === 'menu' ? 'Cms/nav' : $routes[$first['kind']] . $first['id'],
                'fix'    => $first['kind'] === 'menu' ? 'Open the menu' : 'Edit',
            );
        }
        return $out;
    }

    private function _photos($scopeType, $scopeId)
    {
        $count = (int)((new CmsMedia())->CountMedia(array('type' => $scopeType, 'id' => $scopeId))['no_alt'] ?? 0);
        if ($count === 0) {
            return array();
        }
        return array(array(
            'title'  => $count === 1 ? 'A photo has no description' : $count . ' photos have no description',
            'detail' => 'People who use a screen reader are told nothing about them.',
            'route'  => 'Cms/media',
            'fix'    => 'Describe them',
        ));
    }
}
