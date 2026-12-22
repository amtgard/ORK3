<?php

/**
 * Controller_BattleGameX — the creative additions' pages (phase 9, spec 17).
 *
 * Route=BattleGameX/<route>/...  Each route belongs to one addition (ROUTES) and starts with requireFeature('<name>'): with the
 * addition off, or the library off, the page is "Not found." and never indexed (README 11.2: there is no standard not-found page).
 * One delimited method group per addition ("---- CA-nn ... ---- end CA-nn ----"); cutting an addition deletes its group and its
 * ROUTES line. Never name a route `view` (it would override Controller::view(), the page renderer).
 */
class Controller_BattleGameX extends Controller
{
    /** route => feature */
    public const ROUTES = [
        // ---- CA-01 card ----
        'card' => 'card',
        // ---- end CA-01 ----
        // ---- CA-04 runner ----
        'run' => 'runner',
        // ---- end CA-04 ----
        // ---- CA-05 plan ----
        'plans' => 'plan', 'plan' => 'plan',
        // ---- end CA-05 ----
        // ---- CA-06 collections ----
        'collections' => 'collections', 'collection' => 'collections', 'c' => 'collections',
        // ---- end CA-06 ----
        // ---- CA-09 kit ----
        'kit' => 'kit',
        // ---- end CA-09 ----
        // ---- CA-10 export ----
        'export' => 'export',
        // ---- end CA-10 ----
    ];

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);   // loads Model_BattleGameX as $this->BattleGameX
        $this->load_model('BattleGame');
        $this->data['BglEnabled'] = $this->BattleGame->enabled();
        $this->data['BglUid']     = $this->uid();
        if ($this->data['BglEnabled']) {
            $this->data['BglNav'] = $this->BattleGame->nav($this->uid());   // BattleGame_shell.tpl
        }
        if ($this->uid() > 0) {
            $this->data['BattleGameCsrf'] = $this->BattleGame->csrf_token();
        }
    }

    // -----------------------------------------------------------------------
    // Helpers (private: Controller::__call swallows a route to any of them)
    // -----------------------------------------------------------------------

    private function uid(): int
    {
        return isset($this->session->user_id) ? (int) $this->session->user_id : 0;
    }

    /** The theme echoes page_title unescaped and ucwords()es it; a game title is user input (README 5.8). */
    private function setPageTitle(string $title): void
    {
        $this->data['page_title']          = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $this->data['page_title_verbatim'] = true;
    }

    /**
     * True when the addition and the library are on. Otherwise the page becomes "Not found." (library off) or, with the library on and only
     * this addition off, says so and, for a route that names a game the viewer may see ($gameRoute: `12`, `12/...` or `s/{slug}`), links to
     * the game itself (newcomer-advocate-16). A game the viewer cannot see gets the plain not-found text.
     */
    private function requireFeature(string $feature, $gameRoute = null): bool
    {
        if ($this->BattleGame->enabled() && $this->BattleGameX->on($feature)) {
            return true;
        }
        $this->template         = 'BattleGameX_notfound.tpl';
        $this->data['Error']    = 'Not found.';
        $this->data['no_index'] = true;
        $this->setPageTitle('Not found');
        if ($gameRoute !== null && $this->BattleGame->enabled()) {
            $slug = self::slugParam($gameRoute);
            if ($slug !== null) {
                $row = $this->BattleGame->get_by_slug($slug);
                $id  = $row === null ? 0 : (int) $row['battlegame_id'];
            } else {
                $id = self::idParam($gameRoute);
            }
            if ($id > 0) {
                $r = $this->BattleGame->get($id, $this->uid(), $slug);
                if ((int) $r['Status'] === 0) {
                    $this->data['Error']    = 'This part of the battle game library is switched off right now.';
                    $this->data['OpenGame'] = UIR . 'BattleGame/' . ($slug !== null ? 's/' . rawurlencode($slug) : 'game/' . (int) $id);
                }
            }
        }
        return false;
    }

    /** A share-link address must not leak its slug in a Referer header (gatekeeper-17). */
    private function noReferrer(): void
    {
        if (!headers_sent()) {
            header('Referrer-Policy: no-referrer');
        }
    }

    /** A game the viewer cannot see is answered exactly as a missing one. */
    private function notFound(string $what = 'Battle game not found.'): void
    {
        $this->template         = 'BattleGameX_notfound.tpl';
        $this->data['Error']    = $what;
        $this->data['no_index'] = true;
        $this->setPageTitle('Not found');
    }

    /** The leading digits of `12` or `12/anything`; 0 when there are none. */
    private static function idParam($p): int
    {
        return (int) strtok((string) $p, '/');
    }

    /** `s/{slug}` -> the 16-character share slug, else null. */
    private static function slugParam($p): ?string
    {
        $parts = explode('/', trim((string) $p, '/'));
        return count($parts) === 2 && $parts[0] === 's' && preg_match('/^[a-z0-9]{16}$/', $parts[1]) ? $parts[1] : null;
    }

    // ---- CA-01 card ----
    /** Route=BattleGameX/card/{id} or card/s/{slug}; ?mode=<mode key>&layout=<layout id>. The game card and briefing sheet (CA-01). */
    public function card($p = null)
    {
        $slug = self::slugParam($p);
        if ($slug !== null) {
            $this->noReferrer();
        }
        if (!$this->requireFeature('card', $p)) {
            return;
        }
        $id   = 0;
        if ($slug !== null) {
            $row = $this->BattleGame->get_by_slug($slug);
            $id  = $row === null ? 0 : (int) $row['battlegame_id'];
        } else {
            $id = self::idParam($p);
        }
        $mode   = isset($_GET['mode']) && is_string($_GET['mode']) ? $_GET['mode'] : '';
        $layout = isset($_GET['layout']) ? (int) $_GET['layout'] : 0;
        $r = $this->BattleGameX->card_page($id, $this->uid(), $slug, $mode, $layout);
        if ((int) $r['Status'] !== 0) {
            $this->notFound();
            return;
        }
        $this->template            = 'BattleGameX_card.tpl';
        $this->data['no_index']    = true;
        $this->data['Card']        = $r;
        $this->data['CardMapCatalog'] = $this->BattleGame->catalog()['map'];
        $this->data['CardRoute']   = 'BattleGameX/card/' . ($slug !== null ? 's/' . rawurlencode($slug) : (int) $r['Game']['id']);
        $this->data['CardBack']    = UIR . 'BattleGame/' . ($slug !== null ? 's/' . rawurlencode($slug) : 'game/' . (int) $r['Game']['id']);
        $this->setPageTitle((string) $r['Game']['core']['title'] . ' card');
    }
    // ---- end CA-01 ----

    // ---- CA-04 runner ----
    /** Route=BattleGameX/run/{id} or run/s/{slug}; ?mode=<mode key>. The game runner (CA-04): no server writes, the run lives in the browser. */
    public function run($p = null)
    {
        $slug = self::slugParam($p);
        if ($slug !== null) {
            $this->noReferrer();
        }
        if (!$this->requireFeature('runner', $p)) {
            return;
        }
        if ($slug !== null) {
            $row = $this->BattleGame->get_by_slug($slug);
            $id  = $row === null ? 0 : (int) $row['battlegame_id'];
        } else {
            $id = self::idParam($p);
        }
        $uid = $this->uid();
        $r   = $this->BattleGame->get($id, $uid, $slug);
        if ((int) $r['Status'] !== 0) {
            $this->notFound();
            return;
        }
        $game   = $r['Game'];
        $labels = BattleGameRunner::modeLabels($game);
        $mode   = isset($_GET['mode']) && is_string($_GET['mode']) && isset($labels[$_GET['mode']]) ? $_GET['mode'] : '';
        $this->template         = 'BattleGameX_run.tpl';
        $this->data['no_index'] = true;
        $this->data['Run'] = [
            'title' => (string) $game['core']['title'], 'mode' => $mode, 'modes' => $labels,
            'back'  => UIR . 'BattleGame/' . ($slug !== null ? 's/' . rawurlencode($slug) : 'game/' . (int) $game['id']),
            'route' => 'BattleGameX/run/' . ($slug !== null ? 's/' . rawurlencode($slug) : (int) $game['id']),
        ];
        $this->data['RunConfig'] = [
            'uir' => UIR, 'csrf' => $uid > 0 ? ($this->data['BattleGameCsrf'] ?? '') : '', 'gameId' => (int) $game['id'], 'slug' => $slug,
            'mode' => $mode, 'modes' => $labels, 'today' => date('Y-m-d'), 'game' => BattleGameRunner::payload($game),
            // The card's front as plain text for the "Quick reference" under the clock (head-reeve-14); none when the card addition is cut.
            'ref' => method_exists($this->BattleGameX, 'card_front') ? $this->BattleGameX->card_front($game, $mode) : null,
            'feedback' => $this->BattleGameX->on('feedback'),
            'layoutId' => isset($_GET['layout']) ? max(0, (int) $_GET['layout']) : 0,
        ];
        $this->setPageTitle((string) $game['core']['title'] . ' runner');
    }
    // ---- end CA-04 ----

    // ---- CA-05 plan ----
    /** Whether a plan may link to the cards: the card addition is on AND its route still exists (it does not after CA-01 is cut). */
    private function cardLinks(): bool
    {
        return isset(self::ROUTES['card']) && $this->BattleGameX->on('card');
    }

    /** The same for the runner (CA-04). */
    private function runnerLinks(): bool
    {
        return isset(self::ROUTES['run']) && $this->BattleGameX->on('runner');
    }

    /** The viewer's home park when it is one of $parks (a new plan starts there), else 0. */
    private function homePark(int $uid, array $parks): int
    {
        $home = (int) $this->BattleGame->viewer($uid)['park_id'];
        return in_array($home, array_map('intval', array_column($parks, 'id')), true) ? $home : 0;
    }

    /** Route=BattleGameX/plans. The caller's game-day plans (signed in only). */
    public function plans($p = null)
    {
        if (!$this->requireFeature('plan') || !$this->planLogin('BattleGameX/plans')) {
            return;
        }
        $uid = $this->uid();
        $r   = $this->BattleGameX->plan_list($uid);
        $parks                  = $this->BattleGameX->plan_parks($uid);
        $this->template         = 'BattleGameX_plans.tpl';
        $this->data['no_index'] = true;
        $this->data['PlanConfig'] = [
            'uir' => UIR, 'csrf' => $this->data['BattleGameCsrf'] ?? '', 'today' => date('Y-m-d'), 'parks' => $parks, 'homePark' => $this->homePark($uid, $parks),
            'initial' => ['plans' => (int) $r['Status'] === 0 ? $r['Plans'] : []], 'cards' => $this->cardLinks(), 'runner' => $this->runnerLinks(),
        ];
        $this->setPageTitle('Plans');
    }

    /** Route=BattleGameX/plan/{id}. One plan; officers of the park may read a shared one. */
    public function plan($p = null)
    {
        $id = self::idParam($p);
        if (!$this->requireFeature('plan') || !$this->planLogin('BattleGameX/plan/' . $id)) {
            return;
        }
        $uid = $this->uid();
        $r   = $this->BattleGameX->plan_get($uid, $id);
        if ((int) $r['Status'] !== 0) {
            $this->notFound();
            return;
        }
        $parks                  = $this->BattleGameX->plan_parks($uid);
        $this->template         = 'BattleGameX_plan.tpl';
        $this->data['no_index'] = true;
        $this->data['PlanConfig'] = [
            'uir' => UIR, 'csrf' => $this->data['BattleGameCsrf'] ?? '', 'today' => date('Y-m-d'), 'parks' => $parks, 'homePark' => $this->homePark($uid, $parks),
            'initial' => ['plan' => $r['Plan'], 'items' => $r['Items'], 'analysis' => $r['Analysis']], 'cards' => $this->cardLinks(), 'runner' => $this->runnerLinks(),
        ];
        $this->setPageTitle((string) $r['Plan']['title']);
    }

    /** Sign-in gate for the plan pages: sends a visitor to log in and back. */
    private function planLogin(string $back): bool
    {
        return (bool) $this->require_login($back);
    }
    // ---- end CA-05 ----

    // ---- CA-06 collections ----
    /** Route=BattleGameX/collections. Collections by tab (mine, park, kingdom, public); the public tab is open to everyone. */
    public function collections($p = null)
    {
        if (!$this->requireFeature('collections')) {
            return;
        }
        $uid = $this->uid();
        $tab = isset($_GET['tab']) && is_string($_GET['tab']) ? $_GET['tab'] : ($uid > 0 ? 'mine' : 'public');
        if (!in_array($tab, BattleGameCollection::TABS, true)) {
            $tab = $uid > 0 ? 'mine' : 'public';
        }
        $r = $this->BattleGameX->collection_list($uid, $tab, 0);
        if ($tab !== 'public' && $uid <= 0) {
            $tab = 'public';
            $r   = $this->BattleGameX->collection_list($uid, $tab, 0);
        }
        $this->template         = 'BattleGameX_collections.tpl';
        $this->data['no_index'] = true;
        $this->data['ColConfig'] = [
            'uir' => UIR, 'csrf' => $uid > 0 ? ($this->data['BattleGameCsrf'] ?? '') : '', 'signedIn' => $uid > 0, 'tab' => $tab,
            'initial' => ['collections' => (int) $r['Status'] === 0 ? $r['Collections'] : [], 'has_more' => (int) $r['Status'] === 0 && !empty($r['HasMore'])],
        ];
        $this->setPageTitle('Collections');
    }

    /** Route=BattleGameX/collection/{id}. */
    public function collection($p = null)
    {
        $this->collectionPage(self::idParam($p), null);
    }

    /** Route=BattleGameX/c/{slug}. A collection by its share link; not indexed. */
    public function c($p = null)
    {
        $slug = trim((string) strtok((string) $p, '/'));
        $this->noReferrer();
        $this->collectionPage(0, preg_match('/^[a-z0-9]{16}$/', $slug) ? $slug : '');
    }

    private function collectionPage(int $id, ?string $slug): void
    {
        if (!$this->requireFeature('collections')) {
            return;
        }
        $uid = $this->uid();
        $r   = $slug === '' ? ['Status' => 1] : $this->BattleGameX->collection_get($uid, $id, $slug);
        if ((int) $r['Status'] !== 0) {
            $this->notFound('Collection not found.');
            return;
        }
        $this->template = 'BattleGameX_collection.tpl';
        // Only a public collection opened by its own address is indexed.
        if ($slug !== null || $r['Collection']['visibility'] !== 'public') {
            $this->data['no_index'] = true;
        }
        $this->data['ColConfig'] = [
            'uir' => UIR, 'csrf' => $uid > 0 ? ($this->data['BattleGameCsrf'] ?? '') : '', 'signedIn' => $uid > 0, 'isAdmin' => !empty($r['Collection']['can_remove']),
            'initial' => ['collection' => $r['Collection'], 'items' => $r['Items']],
        ];
        $this->setPageTitle((string) $r['Collection']['title']);
    }
    // ---- end CA-06 ----

    // ---- CA-09 kit ----
    /** Route=BattleGameX/kit/{park_id}. A park's prop kit: everyone signed in reads it, officers of the park edit it. */
    public function kit($p = null)
    {
        $id = self::idParam($p);
        if (!$this->requireFeature('kit') || !$this->require_login('BattleGameX/kit/' . $id)) {
            return;
        }
        $uid = $this->uid();
        $r   = $this->BattleGameX->kit_get($uid, $id);
        if ((int) $r['Status'] !== 0) {
            $this->notFound('Park not found.');
            return;
        }
        $this->template         = 'BattleGameX_kit.tpl';
        $this->data['no_index'] = true;
        $this->data['KitConfig'] = [
            'uir' => UIR, 'csrf' => $this->data['BattleGameCsrf'] ?? '', 'park' => $r['Park'], 'canEdit' => $r['CanEdit'], 'items' => $r['Items'],
            'kinds' => array_map(static fn ($k, $v) => [$k, $v], array_keys(BattleGameCatalog::PROP_KINDS), array_values(BattleGameCatalog::PROP_KINDS)),
            'max' => BattleGameKit::MAX_ROWS,
        ];
        $this->setPageTitle((string) $r['Park']['name'] . ' prop kit');
    }
    // ---- end CA-09 ----

    // ---- CA-10 export ----
    /** Route=BattleGameX/export/{id}/{md|json|easygard} or export/s/{slug}/{format}. A download: reads only, writes nothing. */
    public function export($p = null)
    {
        if (!$this->requireFeature('export')) {
            return;
        }
        $parts  = explode('/', trim((string) $p, '/'));
        $slug   = null;
        if (($parts[0] ?? '') === 's') {
            $slug = isset($parts[1]) && preg_match('/^[a-z0-9]{16}$/', $parts[1]) ? $parts[1] : '';
            $id   = 0;
            if ($slug !== '') {
                $row = $this->BattleGame->get_by_slug($slug);
                $id  = $row === null ? 0 : (int) $row['battlegame_id'];
            }
            $format = (string) ($parts[2] ?? '');
        } else {
            $id     = (int) ($parts[0] ?? 0);
            $format = (string) ($parts[1] ?? '');
        }
        $r = $this->BattleGameX->export_get($id, $this->uid(), $slug, $format);
        if ((int) $r['Status'] !== 0) {
            $this->notFound();
            return;
        }
        header('Content-Type: ' . $r['Type']);
        header('Content-Disposition: attachment; filename="' . $r['File'] . '"');
        header('X-Robots-Tag: noindex');
        header('Cache-Control: private, no-store');
        echo $r['Body'];
        exit;
    }
    // ---- end CA-10 ----
}
