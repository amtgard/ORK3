<?php

/**
 * Controller_BattleGame — battle game library page routes (spec 5, README 5.1).
 *
 * Route=BattleGame/index           the library: tabs, search and filters from the query string
 * Route=BattleGame/s/{slug}        the game page through its share link
 * Route=BattleGame/create          quick add: one screen (BattleGame_new.tpl)
 * Route=BattleGame/create/full     the full form, empty
 * Route=BattleGame/edit/{id}       the form, loaded
 * Route=BattleGame/game/{id}       the read view (never an action named `view`: that overrides
 *                                  Controller::view(), the page renderer)
 * Route=BattleGame/fields          field bases (phase 5): the list, tabs Mine / My park's / My kingdom's / Public
 * Route=BattleGame/field/{id}      one field base, read-only map, rules, versions, sharing
 * Route=BattleGame/f/{slug}        the same page through a share link
 * Route=BattleGame/fieldedit/{id}  the map editor; fieldedit/new starts a new field
 *
 * Every mutation lives in Controller_BattleGameAjax; this controller only renders pages. A game the
 * caller may not view is shown exactly as a missing one ("Battle game not found.").
 */
class Controller_BattleGame extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('BattleGame');
        $this->data['BglEnabled'] = $this->BattleGame->enabled();
        $this->data['BglUid']     = $this->uid();   // for the creative-addition slots (README D67)
        $this->data['SignedIn']   = $this->uid() > 0;   // the not-found pages offer a sign-in when this is false
        if ($this->data['BglEnabled']) {
            $this->data['BglNav'] = $this->BattleGame->nav($this->uid());   // BattleGame_shell.tpl
        }
        // Only signed-in visitors can mutate, so only they get a token (and a session).
        if ($this->uid() > 0) {
            $this->data['BattleGameCsrf'] = $this->BattleGame->csrf_token();
        }
    }

    /**
     * The theme echoes page_title into <title> unescaped and ucwords()es it, and a game title is
     * user input: escape here and ask the theme to leave the case alone.
     */
    private function setPageTitle(string $title): void
    {
        $this->data['page_title']          = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $this->data['page_title_verbatim'] = true;
    }

    /** The `page` query parameter as a safe page number (private: a public static would be a routable page method, review n-1): 1 to 100000 (a huge value once overflowed into a float). */
    private static function pageParam($raw): int
    {
        return max(1, min(100000, is_scalar($raw) ? (int) $raw : 1));
    }

    /** The id in `BattleGame/game/12` or `BattleGame/edit/12/anything`: the leading digits only, else 0. */
    private static function idParam($p): int
    {
        return (int) strtok((string) $p, '/');
    }

    private function uid(): int
    {
        return isset($this->session->user_id) ? (int) $this->session->user_id : 0;
    }

    /** True (after saying so) when the kill switch is off. */
    private function disabled(): bool
    {
        if ($this->BattleGame->enabled()) {
            return false;
        }
        $this->data['Error']    = 'The battle game library is not available.';
        $this->data['no_index'] = true;
        $this->setPageTitle('Battle Game Library');
        return true;
    }

    // -----------------------------------------------------------------------
    // index: the library. Server-rendered from $_GET (README D15); the JS only enhances.
    // -----------------------------------------------------------------------
    public function index($action = null)
    {
        $this->template = 'BattleGame_index.tpl';
        $this->setPageTitle('Battle Game Library');
        if ($this->disabled()) {
            return;
        }
        // Scope routes: index/Park/{id} and index/Kingdom/{id} are the library with a fixed scope.
        $route = null;
        $raw   = trim((string) $action, '/');
        if ($raw !== '') {
            $parts = explode('/', $raw);
            $kind  = strtolower($parts[0]);
            $sid   = count($parts) === 2 && ctype_digit($parts[1]) && strlen($parts[1]) < 10 ? (int) $parts[1] : 0;
            if (($kind !== 'park' && $kind !== 'kingdom') || $sid <= 0) {
                $this->data['Error']    = 'Page not found.';
                $this->data['no_index'] = true;
                return;
            }
            if (!$this->require_login('BattleGame/index/' . ($kind === 'park' ? 'Park' : 'Kingdom') . '/' . $sid)) {
                return;
            }
            $name = $kind === 'park' ? $this->BattleGame->park_name($sid) : $this->BattleGame->kingdom_name($sid);
            if ($name === null) {
                $this->data['Error']    = ($kind === 'park' ? 'Park' : 'Kingdom') . ' not found.';
                $this->data['no_index'] = true;
                return;
            }
            $route = ['kind' => $kind, 'id' => $sid, 'name' => $name, 'path' => 'BattleGame/index/' . ($kind === 'park' ? 'Park' : 'Kingdom') . '/' . $sid];
            $this->setPageTitle('Battle games of ' . $name);
        }
        $uid    = $this->uid();
        $viewer = $this->BattleGame->viewer($uid);
        $f      = $this->BattleGame->normalize_filters($_GET);
        $f['page'] = self::pageParam($_GET['page'] ?? 1);
        // Tabs: All everywhere; My park, My kingdom and Mine need a signed-in player with a home.
        $tabs = [['scope' => 'all', 'label' => 'All']];
        if ($uid > 0 && $viewer['park_id'] > 0) {
            $tabs[] = ['scope' => 'park', 'label' => 'My park'];
        }
        if ($uid > 0 && $viewer['kingdom_id'] > 0) {
            $tabs[] = ['scope' => 'kingdom', 'label' => 'My kingdom'];
        }
        // Our games: only for someone who keeps games for a park or kingdom (phase 11). One org names the tab.
        $orgOwners = $uid > 0 ? $this->orgOwners($uid) : [];
        if ($orgOwners) {
            $tabs[] = ['scope' => 'ours', 'label' => count($orgOwners) === 1 ? $orgOwners[0]['label'] . "'s games" : 'Our games'];
        }
        if ($uid > 0) {
            $tabs[] = ['scope' => 'mine', 'label' => 'Mine'];
            $tabs[] = ['scope' => 'saved', 'label' => 'Saved'];
        }
        if (!empty($viewer['is_admin'])) {
            $tabs[] = ['scope' => 'removed', 'label' => 'Removed'];
            $tabs[] = ['scope' => 'held', 'label' => 'Held'];
        }
        if (!in_array($f['scope'], array_column($tabs, 'scope'), true) && $f['scope'] !== 'public') {
            $f['scope'] = 'all';
        }
        if ($route !== null) {
            // A scope route fixes the scope; the page is never for search engines.
            $f['scope'] = $route['kind'];
            $f['scope_park_id']    = $route['kind'] === 'park' ? $route['id'] : 0;
            $f['scope_kingdom_id'] = $route['kind'] === 'kingdom' ? $route['id'] : 0;
            $tabs = [];
            $this->data['no_index'] = true;
            $this->data['Heading']  = 'Battle games of ' . $route['name'];
            $this->data['RoutePath'] = $route['path'];
        }
        // Only the unfiltered library is for search engines (README 5.8).
        $defaults = $this->BattleGame->normalize_filters([]);
        $f2 = $f;
        unset($f2['page']);
        $d2 = $defaults;
        unset($d2['page']);
        if ($f2 !== $d2 || $route !== null) {
            $this->data['no_index'] = true;
        }
        $this->data['SignedIn']  = $uid > 0;
        $this->data['CanCreate'] = $uid > 0 && !$viewer['read_only'];
        $this->data['Filters']   = $f;
        $this->data['Defaults']  = $defaults;
        $this->data['Tabs']      = $tabs;
        $this->data['OrgOwners'] = $orgOwners;
        $result = $this->BattleGame->search($viewer, $f);
        // Credits naming the signed-in player that wait for their yes or no (review gatekeeper-18).
        $waiting = $uid > 0 ? $this->BattleGame->credits_waiting($uid) : ['Status' => 1];
        $this->data['CreditsWaiting'] = (int) $waiting['Status'] === 0 ? $waiting['Rows'] : [];
        $this->data['Result']    = (int) $result['Status'] === 0 ? $result : ['Rows' => [], 'Total' => 0, 'UnsetCount' => null, 'Page' => 1, 'PerPage' => $f['per_page']];
        $this->data['Catalog']   = $this->BattleGame->catalog();
        $this->data['Classes']   = $this->BattleGame->active_classes();
        $this->data['BglConfig'] = ['uir' => UIR, 'csrf' => $this->data['BattleGameCsrf'] ?? ''];
    }

    // -----------------------------------------------------------------------
    // create — quick add; create/full is the form, empty
    // -----------------------------------------------------------------------
    public function create($p = null)
    {
        $full = strtok((string) $p, '/') === 'full';
        $this->template = $full ? 'BattleGame_edit.tpl' : 'BattleGame_new.tpl';
        $this->data['no_index'] = true;
        $this->setPageTitle('New Battle Game');
        if ($this->disabled()) {
            return;
        }
        if (!$this->require_login($full ? 'BattleGame/create/full' : 'BattleGame/create')) {
            return;
        }
        $uid    = $this->uid();
        $viewer = $this->BattleGame->viewer($uid);
        if ($viewer['read_only']) {
            $this->data['Error'] = "Your account can't create battle games right now.";
            return;
        }
        $config = $this->formConfig($uid, null);
        // "New game for <park>" links carry owner=park:12; only an owner the caller may keep games for is taken.
        $preset = null;
        $want   = is_string($_GET['owner'] ?? null) ? $_GET['owner'] : '';
        if (preg_match('/^(park|kingdom):([1-9][0-9]{0,9})$/', $want, $m)) {
            foreach ($config['owners'] as $o) {
                if ($o['type'] === $m[1] && (int) $o['id'] === (int) $m[2]) {
                    $preset = ['type' => $o['type'], 'id' => (int) $o['id']];
                }
            }
        }
        $config['preset_owner'] = $preset;
        if (!$full) {
            $park = (int) $viewer['park_id'];
            $name = $park > 0 ? $this->BattleGame->park_name($park) : null;
            $config['starters']  = $this->BattleGame->starters();
            $config['home_park'] = $name === null ? null : ['id' => $park, 'name' => $name];
        }
        $this->data['BglConfig'] = $config;
    }

    // -----------------------------------------------------------------------
    // edit — the form, loaded. Route: BattleGame/edit/{id}
    // -----------------------------------------------------------------------
    public function edit($p = null)
    {
        $this->template = 'BattleGame_edit.tpl';
        $this->data['no_index'] = true;
        $this->setPageTitle('Edit Battle Game');
        if ($this->disabled()) {
            return;
        }
        $id = self::idParam($p);
        if (!$this->require_login('BattleGame/edit/' . $id)) {
            return;
        }
        $uid = $this->uid();
        $r   = $this->BattleGame->get($id, $uid);
        if ((int) $r['Status'] !== 0) {
            $this->data['Error'] = 'Battle game not found.';
            return;
        }
        if (empty($r['Game']['can_edit'])) {
            $this->data['Error'] = "You can't edit this game.";
            $this->data['ErrorGameId'] = $id;   // the page links to the read view instead
            return;
        }
        $this->setPageTitle('Edit: ' . (string) $r['Game']['core']['title']);
        $this->data['BglConfig'] = $this->formConfig($uid, $r['Game']);
    }

    // -----------------------------------------------------------------------
    // game: the read view. Route: BattleGame/game/{id}
    // s: the same page through a share link. Route: BattleGame/s/{slug}
    // -----------------------------------------------------------------------
    public function game($p = null)
    {
        $this->showGame(self::idParam($p), null);
    }

    public function s($p = null)
    {
        $slug = (string) strtok((string) $p, '/');
        $row  = preg_match('/^[a-z0-9]{16}$/', $slug) ? $this->BattleGame->get_by_slug($slug) : null;
        $this->showGame($row === null ? 0 : (int) $row['battlegame_id'], $row === null ? null : $slug);
    }

    private function showGame(int $id, ?string $slug): void
    {
        $this->template = 'BattleGame_game.tpl';
        $this->data['no_index'] = true;
        $this->setPageTitle('Battle Game');
        if ($this->disabled()) {
            return;
        }
        if ($slug !== null) {
            header('Referrer-Policy: no-referrer');   // the link is the secret: keep it out of outbound referrers (review gatekeeper-17)
        }
        $uid = $this->uid();
        $r   = $this->BattleGame->get($id, $uid, $slug);
        if ((int) $r['Status'] !== 0) {
            $this->data['Error'] = 'Battle game not found.';
            if ($uid <= 0) {
                // Same wording for every missing game; the template offers a sign-in that returns here.
                $this->session->location = $slug !== null ? 'BattleGame/s/' . $slug : 'BattleGame/game/' . $id;
            }
            return;
        }
        $game = $r['Game'];
        // Only a public, active game opened by its id is for search engines (README 5.8).
        if ($game['visibility'] === 'public' && $game['status'] === 'active' && empty($game['via_slug'])) {
            unset($this->data['no_index']);
        }
        $this->setPageTitle((string) $game['core']['title']);
        $objectiveTypes = $this->BattleGame->catalog()['OBJECTIVE_TYPES'] ?? [];
        $config = [
            'uir'  => UIR,
            'csrf' => $this->data['BattleGameCsrf'] ?? '',
            'game' => [
                'id' => $game['id'], 'html' => $game['html'], 'can_edit' => $game['can_edit'],
                'can_moderate' => !empty($game['can_moderate']), 'can_unshare' => !empty($game['can_unshare']), 'can_release' => !empty($game['can_release']),
                'can_remove' => !empty($game['can_remove']), 'can_restore' => !empty($game['can_restore']),
                'can_link_off' => !empty($game['can_link_off']), 'my_credits' => $game['my_credits'] ?? [],
                'can_copy' => $game['can_copy'], 'can_save' => $game['can_save'], 'saved' => $game['saved'], 'save_count' => $game['save_count'],
                // The slug the visitor already presented, so copy and save can send it back. Never a stored slug.
                'slug' => !empty($game['via_slug']) ? $slug : null,
                'layout_count' => count($game['layouts_summary']),
                'players_max' => $game['totals']['max'],
                'teams' => array_map(static fn ($i, $t) => ['id' => $t['id'], 'name' => $t['name'], 'color' => $t['color'] ?? '', 'sort' => $i], array_keys($game['teams']), $game['teams']),
                'objectives' => array_map(static fn ($o) => ['id' => $o['id'], 'label' => (string) ($o['label'] ?? ''), 'name' => (string) (($o['label'] ?? '') !== '' ? $o['label'] : ($objectiveTypes[$o['type']]['label'] ?? 'Objective'))], $game['objectives']),
                'zones' => array_map(static fn ($z) => ['id' => $z['id'], 'name' => (string) ($z['name'] ?? '')], $game['zones'] ?? []),
            ],
            'mapCatalog'    => $this->BattleGame->catalog()['map'],
            'layoutsOwner'  => !empty($game['can_edit']),
            // The server's today (its own timezone): the "We played this" date picker and the server judge the same day (review phase 8 M2).
            'today'         => date('Y-m-d'),
        ];
        if (!empty($game['can_edit'])) {
            $slugOut = $game['share_slug'] ?? null;
            unset($game['share_slug']);
            $game['share_url'] = is_string($slugOut) && $slugOut !== '' ? $this->BattleGame->share_url($slugOut) : null;
            $viewer = $this->BattleGame->viewer($uid);
            $names  = $this->BattleGame->home_names($uid);
            $config['share'] = [
                'visibility'    => $game['visibility'],
                'scope_label'   => $game['scope_label'],
                'share_url'     => $game['share_url'],
                'park_name'     => $names['park'],
                'kingdom_name'  => $names['kingdom'],
                'has_park'      => $viewer['park_id'] > 0,
                'has_kingdom'   => $viewer['kingdom_id'] > 0,
                'hold'          => $game['hold'] ?? null,
                'options'       => $this->BattleGame->share_options($game['owner'], $uid),
            ];
            $config['game']['owner']        = $game['owner'];
            $config['game']['can_transfer'] = !empty($game['can_transfer']);
            if (!empty($game['can_transfer'])) {
                $config['transfer'] = ['owners' => $this->BattleGame->owners_for($uid)];
            }
        }
        $config['game']['owner']             = $game['owner'];
        $config['game']['is_personal_owner'] = !empty($game['is_personal_owner']);
        if ($uid > 0 && !empty($game['can_copy'])) {
            $config['copy_owners'] = $this->BattleGame->owners_for($uid);
        }
        $this->data['Game']      = $game;
        $this->data['Catalog']   = $this->BattleGame->catalog();
        $this->data['BglConfig'] = $config;
    }

    // -----------------------------------------------------------------------
    // Field bases (phase 5)
    // -----------------------------------------------------------------------

    /** BattleGame/fields: the field list, server-rendered from $_GET like the library (README D15). */
    public function fields($p = null)
    {
        $this->template = 'BattleGame_fields.tpl';
        $this->data['no_index'] = true;
        $this->setPageTitle('Fields');
        if ($this->disabled()) {
            return;
        }
        if (!$this->require_login('BattleGame/fields')) {
            return;
        }
        $uid    = $this->uid();
        $viewer = $this->BattleGame->viewer($uid);
        $tabs   = [['scope' => 'mine', 'label' => 'Mine']];
        if ($viewer['park_id'] > 0) {
            $tabs[] = ['scope' => 'park', 'label' => "My park's"];
        }
        if ($viewer['kingdom_id'] > 0) {
            $tabs[] = ['scope' => 'kingdom', 'label' => "My kingdom's"];
        }
        $tabs[] = ['scope' => 'public', 'label' => 'Public'];
        if (!empty($viewer['is_admin'])) {
            $tabs[] = ['scope' => 'removed', 'label' => 'Removed'];
            $tabs[] = ['scope' => 'held', 'label' => 'Held'];
        }
        $scope = is_string($_GET['scope'] ?? null) ? $_GET['scope'] : 'mine';
        // 'all' is the Reports-tab link's scope (every field the caller may see, for one park or kingdom): no tab of its own.
        $kingdomId = (int) ($_GET['scope_kingdom_id'] ?? 0);
        if (!in_array($scope, array_column($tabs, 'scope'), true) && $scope !== 'all' && !($scope === 'kingdom' && $kingdomId > 0)) {
            $scope = 'mine';
        }
        $page = self::pageParam($_GET['page'] ?? 1);
        $per  = (int) $this->BattleGame->limits()['page_size'];
        $q    = is_string($_GET['q'] ?? null) ? $_GET['q'] : '';
        $parkId = (int) ($_GET['park_id'] ?? 0);
        $r = $this->BattleGame->field_list($viewer, ['scope' => $scope, 'q' => $q, 'park_id' => $parkId, 'scope_kingdom_id' => $kingdomId], ($page - 1) * $per, $per);
        $this->data['Tabs']      = $tabs;
        $this->data['Scope']     = $scope;
        $this->data['Query']     = mb_substr($q, 0, (int) $this->BattleGame->limits()['q_chars']);
        $this->data['ParkId']    = $parkId;
        $this->data['KingdomId'] = $kingdomId;
        $this->data['KingdomName'] = $kingdomId > 0 ? (string) ($this->BattleGame->kingdom_name($kingdomId) ?? '') : '';
        $this->data['ParkName']  = $parkId > 0 ? (string) ($this->BattleGame->park_name($parkId) ?? '') : '';
        $this->data['Page']      = $page;
        $this->data['PerPage']   = $per;
        $this->data['Result']    = (int) $r['Status'] === 0 ? $r : ['Rows' => [], 'Total' => 0];
        $this->data['CanCreate'] = !$viewer['read_only'];
    }

    /** BattleGame/field/{id} */
    public function field($p = null)
    {
        $this->showField(self::idParam($p), null);
    }

    /** BattleGame/f/{slug}: the field page through a share link. */
    public function f($p = null)
    {
        $slug = (string) strtok((string) $p, '/');
        $row  = preg_match('/^[a-z0-9]{16}$/', $slug) ? $this->BattleGame->field_get_by_slug($slug) : null;
        $this->showField($row === null ? 0 : (int) $row['field_id'], $row === null ? null : $slug);
    }

    private function showField(int $id, ?string $slug): void
    {
        $this->template = 'BattleGame_field.tpl';
        $this->data['no_index'] = true;
        $this->setPageTitle('Field');
        if ($this->disabled()) {
            return;
        }
        if ($slug !== null) {
            header('Referrer-Policy: no-referrer');
        }
        $uid = $this->uid();
        // An older version is read by its managers only (the domain says not found to anyone else).
        $version = isset($_GET['version']) && ctype_digit((string) $_GET['version']) && strlen((string) $_GET['version']) < 9 ? (int) $_GET['version'] : null;
        $r   = $this->BattleGame->field_get($id, $uid, $slug, $version);
        if ((int) $r['Status'] !== 0) {
            $this->data['Error'] = 'Field not found.';
            return;
        }
        $field = $r['Field'];
        if ($field['visibility'] === 'public' && $field['status'] === 'active' && empty($field['via_slug'])) {
            unset($this->data['no_index']);
        }
        $this->setPageTitle((string) $field['meta']['name']);
        if (array_key_exists('share_slug', $field)) {
            $own = $field['share_slug'];
            unset($field['share_slug']);
            $field['share_url'] = is_string($own) && $own !== '' ? $this->BattleGame->field_share_url($own) : null;
        }
        $config = [
            'uir' => UIR, 'csrf' => $this->data['BattleGameCsrf'] ?? '', 'catalog' => $this->BattleGame->catalog(),
            'mode' => 'view', 'field' => $field, 'signed_in' => $uid > 0,
            // The slug the visitor already presented, so a clone can send it back. Never a stored slug.
            'slug' => !empty($field['via_slug']) ? $slug : null,
            'owners' => $uid > 0 && ($field['can_manage'] || $field['can_clone']) ? $this->BattleGame->field_owners($uid) : [],
            'persona' => $uid > 0 ? $this->BattleGame->persona($uid) : '',
        ];
        $names = $uid > 0 ? $this->BattleGame->home_names($uid) : ['park' => '', 'kingdom' => ''];
        $viewer = $this->BattleGame->viewer($uid);
        $config['share'] = ['park_name' => $names['park'], 'kingdom_name' => $names['kingdom'], 'has_park' => $viewer['park_id'] > 0, 'has_kingdom' => $viewer['kingdom_id'] > 0];
        $this->data['Field']     = $field;
        $this->data['BglConfig'] = $config;
    }

    /** BattleGame/fieldedit/{id} or fieldedit/new: the map editor (base mode). */
    public function fieldedit($p = null)
    {
        $this->template = 'BattleGame_map.tpl';
        $this->data['no_index'] = true;
        $this->setPageTitle('Field Editor');
        if ($this->disabled()) {
            return;
        }
        $seg = strtolower((string) strtok((string) $p, '/'));
        $id  = $seg === 'new' ? 0 : self::idParam($p);
        if (!$this->require_login('BattleGame/fieldedit/' . ($seg === 'new' ? 'new' : $id))) {
            return;
        }
        $uid    = $this->uid();
        $viewer = $this->BattleGame->viewer($uid);
        $config = [
            'uir' => UIR, 'csrf' => $this->data['BattleGameCsrf'] ?? '', 'catalog' => $this->BattleGame->catalog(),
            'mode' => 'base', 'field' => null, 'persona' => $this->BattleGame->persona($uid), 'uid' => $uid,
        ];
        if ($seg === 'new') {
            if ($viewer['read_only']) {
                $this->data['Error'] = "Your account can't make fields right now.";
                return;
            }
            $config['owners'] = $this->BattleGame->field_owners($uid);
            $this->setPageTitle('New field');
        } else {
            $r = $this->BattleGame->field_get($id, $uid);
            if ((int) $r['Status'] !== 0) {
                $this->data['Error'] = 'Field not found.';
                return;
            }
            if (empty($r['Field']['can_manage'])) {
                $this->data['Error'] = "You can't edit this field.";
                return;
            }
            $field = $r['Field'];
            unset($field['share_slug']);
            $config['field'] = $field;
            // Where this field could live (Personal, parks and kingdoms the editor officers): drives the Ownership box.
            $config['owners'] = $this->BattleGame->field_owners($uid);
            $this->setPageTitle('Edit: ' . (string) $field['meta']['name']);
        }
        $this->data['BglConfig'] = $config;
    }

    // -----------------------------------------------------------------------
    // Layouts (phase 6)
    // -----------------------------------------------------------------------

    /** BattleGame/layout/{layoutId}: the map editor. The game's owner only; anyone else gets the same "not found". */
    public function layout($p = null)
    {
        $this->template = 'BattleGame_map.tpl';
        $this->data['no_index'] = true;
        $this->setPageTitle('Map editor');
        if ($this->disabled()) {
            return;
        }
        $id = self::idParam($p);
        if (!$this->require_login('BattleGame/layout/' . $id)) {
            return;
        }
        $uid = $this->uid();
        $row = $this->BattleGame->layout_row($id);
        $r   = $row === null ? ['Status' => 1] : $this->BattleGame->get((int) $row['battlegame_id'], $uid);
        if ($row === null || (int) $r['Status'] !== 0 || empty($r['Game']['can_edit'])) {
            $this->data['Error'] = 'Map not found.';
            return;
        }
        $game = $r['Game'];
        $list = $this->BattleGame->layout_list((int) $row['battlegame_id'], $uid);
        $entry = null;
        foreach ($list['Layouts'] ?? [] as $l) {
            if ($l['id'] === $id) {
                $entry = $l;
            }
        }
        $ctx = $this->BattleGame->layout_context($id, $uid);
        if ($entry === null || $ctx === null) {
            $this->data['Error'] = 'Map not found.';
            return;
        }
        $teams = [];
        foreach ($game['teams'] as $i => $t) {
            $teams[] = ['id' => $t['id'], 'name' => $t['name'], 'color' => $t['color'] ?? '', 'sort' => $i, 'side' => $t['side'] ?? null];
        }
        $objectives = [];
        foreach ($game['objectives'] as $i => $o) {
            $objectives[] = ['id' => $o['id'], 'type' => $o['type'], 'label' => $o['label'] ?? '', 'sort' => $i, 'team_id' => $o['team_id'] ?? null,
                'stage' => isset($o['stage']) && (int) $o['stage'] > 0 ? (int) $o['stage'] : null];
        }
        $zones = [];
        foreach ($game['zones'] as $z) {
            $zones[] = ['id' => $z['id'], 'kind' => $z['kind'], 'name' => $z['name'], 'team_id' => $z['team_id'] ?? null];
        }
        $this->setPageTitle('Map: ' . (string) $entry['name']);
        $this->data['BglConfig'] = [
            'uir' => UIR, 'csrf' => $this->data['BattleGameCsrf'] ?? '', 'catalog' => $this->BattleGame->catalog(),
            'mode' => 'layout', 'layout' => $entry,
            'game' => [
                'id' => $game['id'], 'title' => (string) $game['core']['title'], 'team_structure' => $game['core']['team_structure'] ?? null, 'teams' => $teams, 'objectives' => $objectives, 'zones' => $zones,
                'players_max' => $ctx['players_max'], 'suitability' => $ctx['suitability'], 'props' => $ctx['props'],
            ],
            'site' => $ctx['site'], 'conflicts' => $ctx['conflicts'], 'persona' => $this->BattleGame->persona($uid), 'uid' => $uid,
        ];
    }

    // -----------------------------------------------------------------------
    // Use a game at my field (phase 7)
    // -----------------------------------------------------------------------

    /**
     * BattleGame/fit/{gameId}?slug=&layout=&field=: check a game's maps against one of the caller's fields, then adopt one or
     * continue without a map. Signed in; the game must be viewable (a share slug is honoured); never indexed.
     */
    public function fit($p = null)
    {
        $this->template = 'BattleGame_fit.tpl';
        $this->data['no_index'] = true;
        $this->setPageTitle('Use at my field');
        if ($this->disabled()) {
            return;
        }
        $id   = self::idParam($p);
        $slug = is_string($_GET['slug'] ?? null) && preg_match('/^[a-z0-9]{16}$/', $_GET['slug']) ? $_GET['slug'] : null;
        // The login redirect is UIR . location, so extra parameters ride on '&' (a '?' would end up inside the Route value) and the
        // chosen field and layout survive it (review phase 8 M6).
        $back = 'BattleGame/fit/' . $id . ($slug !== null ? '&slug=' . $slug : '');
        foreach (['layout', 'field'] as $k) {
            if ((int) ($_GET[$k] ?? 0) > 0) {
                $back .= '&' . $k . '=' . (int) $_GET[$k];
            }
        }
        if (!$this->require_login($back)) {
            return;
        }
        $uid = $this->uid();
        $r   = $this->BattleGame->get($id, $uid, $slug);
        if ((int) $r['Status'] !== 0) {
            $this->data['Error'] = 'Battle game not found.';
            return;
        }
        $game = $r['Game'];
        $list = $this->BattleGame->layout_list($id, $uid, $slug);
        $layouts = [];
        foreach ($list['Layouts'] ?? [] as $l) {
            $rules = null;
            if (!empty($l['base']['can_view'])) {
                $fr = $this->BattleGame->field_get((int) $l['base']['field_id'], $uid);
                if ((int) $fr['Status'] === 0) {
                    $rules = array_map(static fn ($x) => ['rule' => $x['rule'], 'value_int' => $x['value_int'], 'value_text' => $x['value_text']], $fr['Field']['rules']);
                }
            }
            $l['base_rules'] = $rules;
            $layouts[] = $l;
        }
        if (!$layouts) {
            $this->data['Error'] = 'This game has no maps, so there is nothing to check against your field. You can copy the game from its page.';
            return;
        }
        $objectiveTypes = $this->BattleGame->catalog()['OBJECTIVE_TYPES'] ?? [];
        $core = $game['core'];
        $fitGame = $this->BattleGame->fit_context($game);
        $teams = array_map(static fn ($i, $t) => ['id' => $t['id'], 'name' => (string) $t['name'], 'color' => $t['color'] ?? '', 'sort' => $i], array_keys($game['teams']), $game['teams']);
        $objectives = array_map(static fn ($o) => ['id' => $o['id'], 'name' => (string) (($o['label'] ?? '') !== '' ? $o['label'] : ($objectiveTypes[$o['type']]['label'] ?? 'Objective'))], $game['objectives']);
        $viewer = $this->BattleGame->viewer($uid);
        $this->setPageTitle('Use at my field: ' . (string) $core['title']);
        $this->data['BglConfig'] = [
            'uir' => UIR, 'csrf' => $this->data['BattleGameCsrf'] ?? '', 'catalog' => $this->BattleGame->catalog()['map'],
            'game' => [
                'id' => $game['id'], 'title' => (string) $core['title'], 'slug' => !empty($game['via_slug']) ? $slug : null,
                'can_edit' => !empty($game['can_edit']), 'can_copy' => !empty($game['can_copy']),
                'teams' => $teams, 'objectives' => $objectives,
                'zones' => array_map(static fn ($z) => ['id' => $z['id'], 'name' => (string) ($z['name'] ?? '')], $game['zones'] ?? []),
                'fit' => $fitGame,
            ],
            'layouts' => $layouts,
            'preselect' => ['layout_id' => (int) ($_GET['layout'] ?? 0), 'field_id' => (int) ($_GET['field'] ?? 0)],
            'park_id' => (int) $viewer['park_id'],
            'uid' => $uid,
        ];
    }

    /** The window.BglConfig of the form page. */
    private function formConfig(int $uid, ?array $game): array
    {
        return [
            'uir'     => UIR,
            'csrf'    => $this->data['BattleGameCsrf'] ?? '',
            'catalog' => $this->BattleGame->catalog(),
            'game'    => $game,
            'classes' => $this->BattleGame->active_classes(),
            'persona' => $this->BattleGame->persona($uid),
            'uid'     => $uid,
            'limits'  => $this->BattleGame->limits(),
            // Who may keep the game: the caller, and each park or kingdom they are an officer of (only 'Me' while org games are off).
            'owners'  => $this->BattleGame->owners_for($uid),
            'owner'   => $game['owner'] ?? null,
        ];
    }

    /** The parks and kingdoms the caller keeps games for ("Our games"); [] while org games are off. */
    private function orgOwners(int $uid): array
    {
        return array_values(array_filter($this->BattleGame->owners_for($uid), static fn ($o) => $o['type'] !== 'player'));
    }
}
