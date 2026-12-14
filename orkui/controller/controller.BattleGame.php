<?php

/**
 * Controller_BattleGame — battle game library page routes (spec 5, README 5.1).
 *
 * Route=BattleGame/index           the library (phase 1: "Mine")
 * Route=BattleGame/create          the form, empty
 * Route=BattleGame/edit/{id}       the form, loaded
 * Route=BattleGame/game/{id}       the read view (never an action named `view`: that overrides
 *                                  Controller::view(), the page renderer)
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

    /** The `page` query parameter as a safe page number: 1 to 100000 (a huge value once overflowed into a float). */
    public static function pageParam($raw): int
    {
        return max(1, min(100000, is_scalar($raw) ? (int) $raw : 1));
    }

    /** The id in `BattleGame/game/12` or `BattleGame/edit/12/anything`: the leading digits only, else 0. */
    public static function idParam($p): int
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
    // index — the library. Phase 1: the signed-in player's own games.
    // -----------------------------------------------------------------------
    public function index($action = null)
    {
        $this->template = 'BattleGame_index.tpl';
        $this->setPageTitle('Battle Game Library');
        if ($this->disabled()) {
            return;
        }
        $uid = $this->uid();
        $this->data['SignedIn'] = $uid > 0;
        if ($uid <= 0) {
            return;
        }
        $limit = $this->BattleGame->limits()['page_size'];
        $page  = self::pageParam($_GET['page'] ?? 1);
        $mine  = $this->BattleGame->list_mine($uid, ($page - 1) * $limit, $limit);
        $this->data['Mine']     = (int) $mine['Status'] === 0 ? $mine : ['Rows' => [], 'Total' => 0];
        $this->data['Page']     = $page;
        $this->data['PageSize'] = $limit;
        $this->data['CanCreate'] = !$this->BattleGame->viewer($uid)['read_only'];
    }

    // -----------------------------------------------------------------------
    // create — the form, empty
    // -----------------------------------------------------------------------
    public function create($p = null)
    {
        $this->template = 'BattleGame_edit.tpl';
        $this->data['no_index'] = true;
        $this->setPageTitle('New Battle Game');
        if ($this->disabled()) {
            return;
        }
        if (!$this->require_login('BattleGame/create')) {
            return;
        }
        $uid = $this->uid();
        if ($this->BattleGame->viewer($uid)['read_only']) {
            $this->data['Error'] = "Your account can't create battle games right now.";
            return;
        }
        $this->data['BglConfig'] = $this->formConfig($uid, null);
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
            return;
        }
        $this->setPageTitle('Edit: ' . (string) $r['Game']['core']['title']);
        $this->data['BglConfig'] = $this->formConfig($uid, $r['Game']);
    }

    // -----------------------------------------------------------------------
    // game — the read view. Route: BattleGame/game/{id}
    // -----------------------------------------------------------------------
    public function game($p = null)
    {
        $this->template = 'BattleGame_game.tpl';
        $this->data['no_index'] = true; // nothing is public yet (phase 2 lifts this for public games opened by id)
        $this->setPageTitle('Battle Game');
        if ($this->disabled()) {
            return;
        }
        $id = self::idParam($p);
        $r  = $this->BattleGame->get($id, $this->uid());
        if ((int) $r['Status'] !== 0) {
            $this->data['Error'] = 'Battle game not found.';
            return;
        }
        $game = $r['Game'];
        $this->setPageTitle((string) $game['core']['title']);
        $this->data['Game']    = $game;
        $this->data['Catalog'] = $this->BattleGame->catalog();
        $this->data['BglConfig'] = [
            'uir'  => UIR,
            'csrf' => $this->data['BattleGameCsrf'] ?? '',
            'game' => ['id' => $game['id'], 'html' => $game['html'], 'can_edit' => $game['can_edit']],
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
        ];
    }
}
