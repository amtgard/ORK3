<?php

/**
 * Controller_BattleGameXAjax — JSON endpoints of the creative additions (phase 9). Same contract as BattleGameAjax
 * (README 5.4): {status:0, ...} success, {status:1, error} bad request or not available, {status:3, error, csrf?} bad token,
 * {status:5, error} login required; keys lower snake_case.
 *
 * An action that is not in ACTIONS, or whose addition is off, or while the library is off, answers {status:1, error:'Not available.'}
 * before anything else runs. Every action but the read-only ones (CSRF_EXEMPT) needs the session token in X-CSRF-Token; the domain
 * methods trust the uid they are given, so this controller passes the SESSION user, never one from the request.
 * One delimited method group per addition; cutting one deletes its group and its ACTIONS lines.
 */
class Controller_BattleGameXAjax extends Controller
{
    /** action => feature. Anything not listed answers 'Not available.' */
    public const ACTIONS = [
        // ---- CA-02 narrate ----
        'pitch_get' => 'narrate', 'pitch_save' => 'narrate',
        // ---- end CA-02 ----
        // ---- CA-03 random ----
        'random' => 'random',
        // ---- end CA-03 ----
        // ---- CA-04 runner ----
        // ---- end CA-04 ----
        // ---- CA-05 plan ----
        'plan_list' => 'plan', 'plan_get' => 'plan', 'plan_fill' => 'plan', 'plan_create' => 'plan', 'plan_update' => 'plan',
        'plan_delete' => 'plan', 'plan_items_save' => 'plan',
        // ---- end CA-05 ----
        // ---- CA-06 collections ----
        'collection_list' => 'collections', 'collection_get' => 'collections', 'collection_create' => 'collections', 'collection_update' => 'collections',
        'collection_visibility' => 'collections', 'collection_share_link' => 'collections', 'collection_items_save' => 'collections',
        'collection_add' => 'collections', 'collection_delete' => 'collections', 'collection_remove' => 'collections',
        // ---- end CA-06 ----
        // ---- CA-07 feedback ----
        'feedback_save' => 'feedback', 'feedback_mine' => 'feedback', 'feedback_summary' => 'feedback',
        // ---- end CA-07 ----
        // ---- CA-08 hints ----
        'hints' => 'hints',
        // ---- end CA-08 ----
        // ---- CA-09 kit ----
        'kit_get' => 'kit', 'kit_save' => 'kit',
        // ---- end CA-09 ----
    ];

    /** Read-only actions, exempt from the CSRF check. BattleGameFeaturesTest pins this list. */
    public const CSRF_EXEMPT = [
        // ---- CA-02 narrate ----
        'pitch_get',
        // ---- end CA-02 ----
        // ---- CA-03 random ----
        'random',
        // ---- end CA-03 ----
        // ---- CA-05 plan ----
        'plan_list', 'plan_get', 'plan_fill',
        // ---- end CA-05 ----
        // ---- CA-06 collections ----
        'collection_list', 'collection_get',
        // ---- end CA-06 ----
        // ---- CA-07 feedback ----
        'feedback_mine', 'feedback_summary',
        // ---- end CA-07 ----
        // ---- CA-08 hints ----
        'hints',
        // ---- end CA-08 ----
        // ---- CA-09 kit ----
        'kit_get',
        // ---- end CA-09 ----
    ];

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);   // loads model.BattleGameXAjax.php, which does not exist, so load the real ones explicitly
        $this->load_model('BattleGameX');
        $this->load_model('BattleGame');
        $body = $this->gate(strtolower((string) $this->method), $this->sessionUid(), $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null, $this->BattleGame->csrf_current());
        if ($body !== null) {
            // A stale token on a signed-in session: hand the page a fresh one so it can retry without a reload (map-engineer-09).
            if (($body['status'] ?? 0) === 3 && $this->sessionUid() > 0) {
                $body['csrf_token'] = $this->BattleGame->csrf_token();
            }
            $this->jsonOut($body);
        }
    }

    // -----------------------------------------------------------------------
    // Helpers (private: Controller::__call swallows a route to any of them)
    // -----------------------------------------------------------------------

    private function jsonOut($data)
    {
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }

    private function sessionUid(): int
    {
        return isset($this->session->user_id) ? max(0, (int) $this->session->user_id) : 0;
    }

    private function requireLogin(): int
    {
        $uid = $this->sessionUid();
        if ($uid <= 0) {
            $this->jsonOut(['status' => 5, 'error' => 'Not logged in.']);
        }
        return $uid;
    }

    /**
     * The gate as plain values: null means carry on, an array is the body to send. Off or unknown is "Not available."; then the CSRF
     * decision exactly as BattleGameAjax makes it (a signed-out caller of a non-exempt action passes and gets status 5 from requireLogin()).
     */
    private function gate(string $action, int $uid, ?string $header, string $token): ?array
    {
        $feature = self::ACTIONS[$action] ?? null;
        if ($feature === null || !$this->BattleGame->enabled() || !$this->BattleGameX->on($feature)) {
            return ['status' => 1, 'error' => 'Not available.'];
        }
        if (in_array($action, self::CSRF_EXEMPT, true) || $uid <= 0) {
            return null;
        }
        if ($token !== '' && is_string($header) && hash_equals($token, $header)) {
            return null;
        }
        return ['status' => 3, 'csrf' => true, 'error' => 'Your security token expired. Reload the page and try again.'];
    }

    /** A domain envelope as the wire body: Status and Error first, every other top-level key snake_cased. */
    private function wireFromDomain(array $r): array
    {
        $status = (int) ($r['Status'] ?? 1);
        $out    = ['status' => $status];
        if ($status !== 0) {
            $out['error'] = (string) ($r['Error'] ?? 'Request failed.');
        }
        foreach ($r as $k => $v) {
            if ($k === 'Status' || $k === 'Error') {
                continue;
            }
            $out[strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', (string) $k))] = $v;
        }
        return $out;
    }

    /** A posted JSON string as an array, capped before json_decode. Over the cap or not JSON ends the request. */
    private function jsonField(string $key, int $maxBytes): array
    {
        $raw = $_POST[$key] ?? null;
        if ($raw === null || $raw === '') {
            return [];
        }
        if (!is_string($raw) || strlen($raw) > $maxBytes) {
            $this->jsonOut(['status' => 1, 'error' => 'Bad request.']);
        }
        $decoded = json_decode($raw, true, 12);
        if (!is_array($decoded)) {
            $this->jsonOut(['status' => 1, 'error' => 'Bad request.']);
        }
        return $decoded;
    }

    private function textField(string $name, int $max = 2000): string
    {
        $raw = $_POST[$name] ?? '';
        return is_string($raw) ? mb_substr($raw, 0, $max) : '';
    }

    /** The optional concurrency `token` of a save (the version the page read), or null; the domain answers a stale one with Stale. */
    private function tokenField(): ?string
    {
        $t = $_POST['token'] ?? null;
        return is_string($t) && $t !== '' ? mb_substr($t, 0, 128) : null;
    }

    // ---- CA-02 narrate ----
    /** POST id, slug?. Read-only: the automatic summary, the author's pitch and teaching tips (anyone who may see the game). */
    public function pitch_get($p = null)
    {
        $slug = $_POST['slug'] ?? null;
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->pitch_get($this->sessionUid(), (int) ($_POST['id'] ?? 0), is_string($slug) ? $slug : null)));
    }

    /** POST id, pitch_md, teach_md, reset?, token?. The game's owner only. */
    public function pitch_save($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->pitch_save(
            $uid,
            (int) ($_POST['id'] ?? 0),
            $this->textField('pitch_md', 6000),
            $this->textField('teach_md', 6000),
            !empty($_POST['reset']),
            $this->tokenField()
        )));
    }
    // ---- end CA-02 ----

    // ---- CA-03 random ----
    /**
     * POST mode (library|suggest), filters (JSON, library mode), the suggestion request fields (suggest mode), exclude[] (ids already shown).
     * Read-only: one game the caller may see, or null.
     */
    public function random($p = null)
    {
        $mode    = is_string($_POST['mode'] ?? null) ? $_POST['mode'] : '';
        $filters = $mode === 'library' ? $this->jsonField('filters', 4000) : $_POST;
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->random(
            $this->BattleGame->viewer($this->sessionUid()),
            $mode,
            $filters,
            BattleGameRandom::cleanExclude($_POST['exclude'] ?? [])
        )));
    }
    // ---- end CA-03 ----

    // ---- CA-04 runner ----
    // ---- end CA-04 ----

    // ---- CA-05 plan ----
    /** POST. The caller's plans and those shared with their parks. */
    public function plan_list($p = null)
    {
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->plan_list($this->requireLogin())));
    }

    /** POST id. One plan (own, or a park-shared one for an officer) with its analysis. */
    public function plan_get($p = null)
    {
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->plan_get($this->requireLogin(), (int) ($_POST['id'] ?? 0))));
    }

    /** POST n, park_id?, date?, plan_id?. Read-only: proposals, nothing is added. */
    public function plan_fill($p = null)
    {
        $date = is_string($_POST['date'] ?? null) && $_POST['date'] !== '' ? $_POST['date'] : null;
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->plan_fill(
            $this->requireLogin(),
            (int) ($_POST['n'] ?? 0),
            (int) ($_POST['park_id'] ?? 0),
            $date,
            (int) ($_POST['plan_id'] ?? 0)
        )));
    }

    /** POST title, plan_date?, park_id?, shared_with_park?. */
    public function plan_create($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->plan_create(
            $uid,
            $this->textField('title', 300),
            (int) ($_POST['park_id'] ?? 0),
            $this->dateField(),
            !empty($_POST['shared_with_park'])
        )));
    }

    /** POST id, title, plan_date?, park_id?, shared_with_park?. Owner only. */
    public function plan_update($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->plan_update(
            $uid,
            (int) ($_POST['id'] ?? 0),
            $this->textField('title', 300),
            (int) ($_POST['park_id'] ?? 0),
            $this->dateField(),
            !empty($_POST['shared_with_park'])
        )));
    }

    /** POST id. Owner only. */
    public function plan_delete($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->plan_delete($uid, (int) ($_POST['id'] ?? 0))));
    }

    /** POST id, items (JSON list of {game_id, minutes?, note?}). Owner only; replaces the whole list. */
    public function plan_items_save($p = null)
    {
        $uid   = $this->requireLogin();
        $items = $this->jsonField('items', 20000);
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->plan_items_save($uid, (int) ($_POST['id'] ?? 0), $items)));
    }

    private function dateField(): ?string
    {
        $d = $_POST['plan_date'] ?? '';
        return is_string($d) && $d !== '' ? mb_substr($d, 0, 20) : null;
    }
    // ---- end CA-05 ----

    // ---- CA-06 collections ----
    /** POST tab (mine|park|kingdom|public), offset?. Read-only. */
    public function collection_list($p = null)
    {
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->collection_list($this->sessionUid(), $this->textField('tab', 12), (int) ($_POST['offset'] ?? 0))));
    }

    /** POST id, or slug. Read-only: the collection with the members the caller may see. */
    public function collection_get($p = null)
    {
        $slug = $_POST['slug'] ?? null;
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->collection_get($this->sessionUid(), (int) ($_POST['id'] ?? 0), is_string($slug) && $slug !== '' ? $slug : null)));
    }

    /** POST title, description?. */
    public function collection_create($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->collection_create($uid, $this->textField('title', 300), $this->textField('description', 1500))));
    }

    /** POST id, title, description?. Owner only. */
    public function collection_update($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->collection_update($uid, (int) ($_POST['id'] ?? 0), $this->textField('title', 300), $this->textField('description', 1500))));
    }

    /** POST id, visibility. Owner only. */
    public function collection_visibility($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->collection_visibility($uid, (int) ($_POST['id'] ?? 0), $this->textField('visibility', 12))));
    }

    /** POST id, mode (on|off|regenerate). Owner only. */
    public function collection_share_link($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->collection_share_link($uid, (int) ($_POST['id'] ?? 0), $this->textField('mode', 12))));
    }

    /** POST id, items (JSON list of {game_id, note?}). Owner only; replaces the visible list. */
    public function collection_items_save($p = null)
    {
        $uid   = $this->requireLogin();
        $items = $this->jsonField('items', 40000);
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->collection_items_save($uid, (int) ($_POST['id'] ?? 0), $items)));
    }

    /** POST id, game_id. Owner only: one game, from the game page. */
    public function collection_add($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->collection_add($uid, (int) ($_POST['id'] ?? 0), (int) ($_POST['game_id'] ?? 0))));
    }

    /** POST id. Owner only. */
    public function collection_delete($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->collection_delete($uid, (int) ($_POST['id'] ?? 0))));
    }

    /** POST id. ORK admins only. */
    public function collection_remove($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->collection_remove($uid, (int) ($_POST['id'] ?? 0))));
    }
    // ---- end CA-06 ----

    // ---- CA-07 feedback ----
    /** POST play_id, verdict?, balanced?, minutes?, note?. Only the person who logged the play; the whole entry is replaced. */
    public function feedback_save($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->feedback_save($uid, (int) ($_POST['play_id'] ?? 0), [
            'verdict' => $this->textField('verdict', 12), 'balanced' => $this->textField('balanced', 12),
            'minutes' => $this->textField('minutes', 6), 'note' => $this->textField('note', 400),
        ])));
    }

    /** POST play_id. Read-only: the logger's own entry, note included. */
    public function feedback_mine($p = null)
    {
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->feedback_mine($this->requireLogin(), (int) ($_POST['play_id'] ?? 0))));
    }

    /** POST id, slug?. Read-only: aggregates for a game the caller may see ({} below 3 plays); never a note. */
    public function feedback_summary($p = null)
    {
        $slug = $_POST['slug'] ?? null;
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->feedback_summary($this->sessionUid(), (int) ($_POST['id'] ?? 0), is_string($slug) && $slug !== '' ? $slug : null)));
    }
    // ---- end CA-07 ----

    // ---- CA-08 hints ----
    /** POST game (JSON, the form's current document, at most 512 KB). Read-only, signed in: advisory hints, nothing is stored. */
    public function hints($p = null)
    {
        $this->requireLogin();
        $this->jsonOut(['status' => 0, 'hints' => $this->BattleGameX->hints($this->jsonField('game', 524288))]);
    }
    // ---- end CA-08 ----

    // ---- CA-09 kit ----
    /** POST park_id. Read-only, signed in: the park's kit and whether the caller may edit it. */
    public function kit_get($p = null)
    {
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->kit_get($this->requireLogin(), (int) ($_POST['park_id'] ?? 0))));
    }

    /** POST park_id, token?, items (JSON list of {kind, label, quantity?, note?}). Officers who may sign players in at the park; replaces the list. */
    public function kit_save($p = null)
    {
        $uid   = $this->requireLogin();
        $items = $this->jsonField('items', 40000);
        $this->jsonOut($this->wireFromDomain($this->BattleGameX->kit_save($uid, (int) ($_POST['park_id'] ?? 0), $items, $this->tokenField())));
    }
    // ---- end CA-09 ----
}
