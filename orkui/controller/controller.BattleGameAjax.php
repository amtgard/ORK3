<?php

/**
 * Controller_BattleGameAjax — JSON contract for the battle game library (README 5.4).
 *
 * Bodies: {status:0, ...} success; {status:1, error, errors?, stale?, problems?} bad request,
 * validation or not found; {status:3, error, csrf?} not authorized or bad CSRF token;
 * {status:5, error} login required. Keys are lower snake_case; the domain's PascalCase
 * payload is mapped by wireFromDomain().
 *
 * Every action but the read-only ones needs the session token in X-CSRF-Token. The domain
 * methods trust the uid they are given, so this controller passes the SESSION user and never
 * a uid from the request.
 */
class Controller_BattleGameAjax extends Controller
{
    /** Read-only actions, exempt from the CSRF check. BattleGamePureTest pins this list. */
    private const CSRF_EXEMPT = ['get', 'preview_md', 'search', 'tags', 'activity', 'field_list', 'field_get', 'field_owners', 'layout_list', 'layout_rebase_preview', 'suggest', 'plays', 'play_parks'];

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('BattleGame');
        if (!$this->BattleGame->enabled()) {
            $this->jsonOut(['status' => 1, 'error' => 'Not available.']);
        }
        $verdict = $this->decideCsrf(
            strtolower((string) $this->method),
            $this->sessionUid(),
            $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null,
            $this->BattleGame->csrf_current()
        );
        if ($verdict !== null) {
            // A stale token (a new session, a second tab) gets a fresh one with the refusal so the page can retry once.
            if (!empty($verdict['csrf']) && $this->sessionUid() > 0) {
                $verdict['csrf_token'] = $this->BattleGame->csrf_token();
            }
            $this->jsonOut($verdict);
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
     * The CSRF decision as plain values. Null means carry on; an array is the body to send.
     * A signed-out caller of a non-exempt action passes here and gets status 5 from requireLogin().
     */
    private function decideCsrf(string $action, int $uid, ?string $header, string $token): ?array
    {
        if (in_array($action, self::CSRF_EXEMPT, true)) {
            return null;
        }
        if ($uid <= 0) {
            return null;
        }
        if ($token !== '' && is_string($header) && hash_equals($token, $header)) {
            return null;
        }
        return ['status' => 3, 'csrf' => true, 'error' => 'Your security token expired. Reload the page and try again.'];
    }

    /**
     * A domain envelope as the wire body: Status and Error first, every other top-level key
     * snake_cased (Errors -> errors, Stale -> stale, Ids -> ids, LayoutRefsCleared -> layout_refs_cleared).
     * A success carries no error key.
     */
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

    /**
     * Decode the posted game document. Over the cap or not valid JSON ends the request;
     * the cap is checked on the raw string before json_decode.
     */
    private function gameField(): array
    {
        $raw = $_POST['game'] ?? null;
        if ($raw === null || $raw === '') {
            return [];
        }
        if (!is_string($raw)) {
            $this->jsonOut(['status' => 1, 'error' => 'Bad request.']);
        }
        if (strlen($raw) > $this->BattleGame->limits()['game_json_bytes']) {
            $this->jsonOut(['status' => 1, 'error' => 'That game is too large to save.']);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $this->jsonOut(['status' => 1, 'error' => 'Bad request.']);
        }
        return $decoded;
    }

    // -----------------------------------------------------------------------
    // Actions
    // -----------------------------------------------------------------------

    /**
     * POST id or slug. Read-only: anyone who may view the game. A slug opens the game through its share
     * link. The owner's payload carries share_url (never the bare slug); nobody else gets either.
     */
    public function get($p = null)
    {
        $this->jsonOut($this->getBody());
    }

    private function getBody(): array
    {
        $id   = (int) ($_POST['id'] ?? 0);
        $slug = null;
        $raw  = $_POST['slug'] ?? null;
        if (is_string($raw) && $raw !== '') {
            $row = $this->BattleGame->get_by_slug($raw);
            if ($row === null) {
                return ['status' => 1, 'error' => 'Battle game not found.'];
            }
            $id   = (int) $row['battlegame_id'];
            $slug = $raw;
        }
        $body = $this->wireFromDomain($this->BattleGame->get($id, $this->sessionUid(), $slug));
        if (($body['status'] ?? 1) === 0) {
            $own = $body['game']['share_slug'] ?? null;
            if (array_key_exists('share_slug', $body['game'])) {
                $body['game']['share_url'] = is_string($own) && $own !== '' ? $this->BattleGame->share_url($own) : null;
                unset($body['game']['share_slug']);
            }
        }
        return $body;
    }

    /** POST the library filters (README names), page, per_page. Read-only. */
    public function search($p = null)
    {
        $this->jsonOut($this->searchBody());
    }

    private function searchBody(): array
    {
        $viewer = $this->BattleGame->viewer($this->sessionUid());
        return $this->wireFromDomain($this->BattleGame->search($viewer, $_POST));
    }

    /**
     * POST park_id, date, n?, ... Read-only: ranked games for today's headcount at a park. Never writes, never names a player.
     * A signed-in caller also gets the CSRF token for the "We played this" button.
     */
    public function suggest($p = null)
    {
        $uid  = $this->sessionUid();
        $body = $this->wireFromDomain($this->BattleGame->suggest($this->BattleGame->viewer($uid), $_POST));
        if ($uid > 0 && ($body['status'] ?? 1) === 0) {
            $body['csrf'] = $this->BattleGame->csrf_token();
        }
        $this->jsonOut($body);
    }

    /** POST park_id, from?, to?. Officers of the park only: the plays logged there. */
    public function plays($p = null)
    {
        $uid = $this->requireLogin();
        $from = is_string($_POST['from'] ?? null) ? $_POST['from'] : null;
        $to   = is_string($_POST['to'] ?? null) ? $_POST['to'] : null;
        $this->jsonOut($this->wireFromDomain($this->BattleGame->plays($uid, (int) ($_POST['park_id'] ?? 0), $from, $to)));
    }

    /** POST. The parks the caller may log a play at. */
    public function play_parks($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain(['Status' => 0, 'Error' => '', 'Parks' => $this->BattleGame->play_parks($uid)]));
    }

    /** POST id, park_id, date, count?, layout_id?, slug?. Logs "we played this" (officers of the park). */
    public function play_log($p = null)
    {
        $uid = $this->requireLogin();
        $n   = $_POST['count'] ?? null;
        $lid = $_POST['layout_id'] ?? null;
        $slug = $_POST['slug'] ?? null;
        $this->jsonOut($this->wireFromDomain($this->BattleGame->play_log(
            $uid,
            (int) ($_POST['id'] ?? 0),
            (int) ($_POST['park_id'] ?? 0),
            is_string($_POST['date'] ?? null) ? $_POST['date'] : '',
            is_scalar($n) && (int) $n > 0 ? (int) $n : null,
            is_scalar($lid) && (int) $lid > 0 ? (int) $lid : null,
            is_string($slug) ? $slug : null
        )));
    }

    /** POST play_id. The logger, the same day. */
    public function play_undo($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGame->play_undo($uid, (int) ($_POST['play_id'] ?? 0))));
    }

    /** POST prefix. Read-only: tags of games the caller can see. */
    public function tags($p = null)
    {
        $this->jsonOut($this->tagsBody());
    }

    private function tagsBody(): array
    {
        $prefix = $_POST['prefix'] ?? '';
        $viewer = $this->BattleGame->viewer($this->sessionUid());
        return $this->wireFromDomain($this->BattleGame->tag_suggest($viewer, is_string($prefix) ? $prefix : ''));
    }

    /** POST id, visibility. Owner only. A refused share answers {status:1, error, problems} or {errors}. */
    public function set_visibility($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->setVisibilityBody($uid));
    }

    private function setVisibilityBody(int $uid): array
    {
        $vis = $_POST['visibility'] ?? '';
        return $this->wireFromDomain($this->BattleGame->set_visibility((int) ($_POST['id'] ?? 0), $uid, is_string($vis) ? $vis : ''));
    }

    /** POST id, mode (on | off | regenerate). Owner only. Answers share_url, null when off. */
    public function share_link($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->shareLinkBody($uid));
    }

    private function shareLinkBody(int $uid): array
    {
        $mode = $_POST['mode'] ?? '';
        $body = $this->wireFromDomain($this->BattleGame->set_share_link((int) ($_POST['id'] ?? 0), $uid, is_string($mode) ? $mode : ''));
        if (($body['status'] ?? 1) === 0) {
            $slug = $body['slug'] ?? null;
            unset($body['slug']);
            $body['share_url'] = is_string($slug) && $slug !== '' ? $this->BattleGame->share_url($slug) : null;
        }
        return $body;
    }

    /** POST id, slug (optional). Copies a game the caller can see into a private game of their own. Answers id and url (the editor). */
    public function copy($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->copyBody($uid));
    }

    private function copyBody(int $uid): array
    {
        $opts = !empty($_POST['no_layouts']) ? ['with_layouts' => false] : [];
        if (isset($_POST['owner_type'])) {
            // Where the copy goes (phase 11): a player, or a park or kingdom the caller keeps games for. The domain checks it.
            $opts['owner_type'] = $this->ownerTypeField();
            $opts['owner_id']   = (int) ($_POST['owner_id'] ?? 0);
        }
        $body = $this->wireFromDomain($this->BattleGame->copy((int) ($_POST['id'] ?? 0), $uid, $this->slugField(), $opts));
        unset($body['maps']);   // the id maps are for adopt; a plain copy does not publish them
        if (($body['status'] ?? 1) === 0) {
            $body['url'] = (defined('UIR') ? UIR : 'index.php?Route=') . 'BattleGame/edit/' . (int) $body['id'];
        }
        return $body;
    }

    /** POST id, slug (optional). Bookmarks a game the caller can see. Answers saved and save_count. */
    public function save($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->saveBody($uid));
    }

    private function saveBody(int $uid): array
    {
        return $this->wireFromDomain($this->BattleGame->save((int) ($_POST['id'] ?? 0), $uid, $this->slugField()));
    }

    /** POST id. Drops the caller's own bookmark (always allowed). */
    public function unsave($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->unsaveBody($uid));
    }

    private function unsaveBody(int $uid): array
    {
        return $this->wireFromDomain($this->BattleGame->unsave((int) ($_POST['id'] ?? 0), $uid));
    }

    // ---- moderation (phase 4) ---------------------------------------------------------------

    /**
     * The `subject` of a moderation action: 'game' (the default) or 'field'. Anything else ends the
     * request as a bad request; 'field' reaches the domain, which answers "Not available." until phase 5.
     */
    private function subjectField(): string
    {
        $raw = $_POST['subject'] ?? 'game';
        if (!is_string($raw) || !in_array($raw, ['game', 'field'], true)) {
            $this->jsonOut(['status' => 1, 'error' => 'Bad request.']);
        }
        return $raw;
    }

    private function textField(string $name): string
    {
        $raw = $_POST[$name] ?? '';
        return is_string($raw) ? $raw : '';
    }

    /** A moderation result as the wire body: visibility, game_status (the envelope already owns `status`). */
    private function moderationBody(array $domain): array
    {
        return $this->wireFromDomain($domain);
    }

    /** POST id, reason, subject. An officer of the game's scope, or an admin. Answers visibility and game_status. */
    public function unshare($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->unshareBody($uid));
    }

    private function unshareBody(int $uid): array
    {
        return $this->moderationBody($this->BattleGame->unshare((int) ($_POST['id'] ?? 0), $uid, $this->textField('reason'), $this->subjectField()));
    }

    /**
     * POST id, reason, subject. Switch off the share link of a game or field the caller does not keep: an officer of its keeper or
     * an ORK admin (review gatekeeper-07). Never turns a link on. Answers slug (null).
     */
    public function link_off($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->linkOffBody($uid));
    }

    private function linkOffBody(int $uid): array
    {
        return $this->moderationBody($this->BattleGame->link_off((int) ($_POST['id'] ?? 0), $uid, $this->textField('reason'), $this->subjectField()));
    }

    /** POST credit_id. The player a credit names confirms it (review gatekeeper-18). */
    public function credit_confirm($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGame->confirm_credit((int) ($_POST['credit_id'] ?? 0), $uid)));
    }

    /** POST credit_id. The player a credit names takes it off the game, at any time. */
    public function credit_remove($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGame->remove_credit((int) ($_POST['credit_id'] ?? 0), $uid)));
    }

    /** POST id, subject. Whoever may release the hold. */
    public function release($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->releaseBody($uid));
    }

    private function releaseBody(int $uid): array
    {
        return $this->moderationBody($this->BattleGame->release((int) ($_POST['id'] ?? 0), $uid, $this->subjectField()));
    }

    /** POST id, reason, subject. ORK admins only. */
    public function remove($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->removeBody($uid));
    }

    private function removeBody(int $uid): array
    {
        return $this->moderationBody($this->BattleGame->remove((int) ($_POST['id'] ?? 0), $uid, $this->textField('reason'), $this->subjectField()));
    }

    /** POST id, subject. ORK admins only. */
    public function restore($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->restoreBody($uid));
    }

    private function restoreBody(int $uid): array
    {
        return $this->moderationBody($this->BattleGame->restore((int) ($_POST['id'] ?? 0), $uid, $this->subjectField()));
    }

    /** POST id. The game's sharing and moderation history, for its owner and moderators. Read-only (no CSRF token needed). */
    public function activity($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->activityBody($uid));
    }

    private function activityBody(int $uid): array
    {
        return $this->wireFromDomain($this->BattleGame->activity((int) ($_POST['id'] ?? 0), $uid, $this->subjectField()));
    }

    /** The optional posted share slug, or null. */
    private function slugField(): ?string
    {
        $raw = $_POST['slug'] ?? null;
        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    /** POST md: Markdown to HTML for the editor's preview. Signed in; capped at md_chars. */
    public function preview_md($p = null)
    {
        $this->requireLogin();
        $md = $_POST['md'] ?? '';
        if (!is_string($md)) {
            $this->jsonOut(['status' => 1, 'error' => 'Bad request.']);
        }
        if (mb_strlen($md) > $this->BattleGame->limits()['md_chars']) {
            $this->jsonOut(['status' => 1, 'error' => 'That text is too long to preview.']);
        }
        $this->jsonOut(['status' => 0, 'html' => $this->BattleGame->render_markdown($md)]);
    }

    /** POST game (JSON string). */
    public function create($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGame->create($uid, $this->gameField(), $this->ownerTypeField(), (int) ($_POST['owner_id'] ?? 0))));
    }

    /** POST id, owner_type, owner_id. Moves a game the caller keeps to a player, park or kingdom. CSRF required. */
    public function transfer($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGame->transfer((int) ($_POST['id'] ?? 0), $uid, $this->ownerTypeField(), (int) ($_POST['owner_id'] ?? 0))));
    }

    /** POST id, rev, game (JSON string). */
    public function update($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain(
            $this->BattleGame->update((int) ($_POST['id'] ?? 0), $uid, $this->gameField(), (int) ($_POST['rev'] ?? 0))
        ));
    }

    /** POST id. */
    public function delete($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGame->delete((int) ($_POST['id'] ?? 0), $uid)));
    }

    // ---- field bases (phase 5) -------------------------------------------------------------

    /**
     * A posted JSON string, length-capped BEFORE json_decode, decoded to a list or object.
     * Returns [value, null] or [[], error body] when it is over the cap or malformed.
     *
     * @return array{0: array, 1: ?array}
     */
    private function jsonListOrError(string $name, int $maxBytes): array
    {
        $raw = $_POST[$name] ?? null;
        if ($raw === null || $raw === '') {
            return [[], null];
        }
        if (!is_string($raw)) {
            return [[], ['status' => 1, 'error' => 'Bad request.']];
        }
        if (strlen($raw) > $maxBytes) {
            return [[], ['status' => 1, 'error' => 'That is too large to save.']];
        }
        $decoded = json_decode($raw, true, 6);
        if (!is_array($decoded)) {
            return [[], ['status' => 1, 'error' => 'Bad request.']];
        }
        return [$decoded, null];
    }

    /**
     * The posted drawing, still a string: capped at map_doc_bytes before anything decodes it. The domain
     * decodes it again under the same caps (BattleGameMap::decode) and stores only what it re-encodes.
     *
     * @return array{0: string, 1: ?array}
     */
    private function docOrError(): array
    {
        $raw = $_POST['doc'] ?? '';
        if (!is_string($raw)) {
            return ['', ['status' => 1, 'error' => 'Bad request.']];
        }
        if (strlen($raw) > (int) $this->BattleGame->limits()['map_doc_bytes']) {
            return ['', ['status' => 1, 'error' => 'That drawing is too large to save.']];
        }
        return [$raw, null];
    }

    private function ownerTypeField(): string
    {
        $raw = $_POST['owner_type'] ?? 'player';
        return is_string($raw) ? $raw : '';
    }

    /** POST q, scope, park_id, page. Read-only: the fields the caller may see. */
    public function field_list($p = null)
    {
        $this->jsonOut($this->fieldListBody());
    }

    private function fieldListBody(): array
    {
        $per  = (int) $this->BattleGame->limits()['page_size'];
        $page = max(1, min(100000, (int) ($_POST['page'] ?? 1)));
        $viewer = $this->BattleGame->viewer($this->sessionUid());
        $filters = [
            'q' => is_string($_POST['q'] ?? null) ? $_POST['q'] : '',
            'scope' => is_string($_POST['scope'] ?? null) ? $_POST['scope'] : 'all',
            'park_id' => (int) ($_POST['park_id'] ?? 0),
        ];
        $r = $this->BattleGame->field_list($viewer, $filters, ($page - 1) * $per, $per);
        if ((int) $r['Status'] !== 0) {
            return $this->wireFromDomain($r);
        }
        $rows = [];
        foreach ($r['Rows'] as $row) {
            $rows[] = [
                'id' => $row['id'], 'name' => $row['name'], 'owner_label' => $row['owner_label'], 'owner_type' => $row['owner_type'],
                'grid' => ['w' => $row['grid_w'], 'h' => $row['grid_h']], 'playable_sqft' => $row['playable_sqft'],
                'visibility' => $row['visibility'], 'version' => $row['version'], 'updated_at' => $row['updated_at'], 'is_mine' => $row['is_mine'], 'url' => $row['url'],
            ];
        }
        return ['status' => 0, 'total' => $r['Total'], 'page' => $page, 'per_page' => $per, 'rows' => $rows];
    }

    /** POST id or slug, version (optional). Read-only. A manager's payload carries share_url (never the bare slug). */
    public function field_get($p = null)
    {
        $this->jsonOut($this->fieldGetBody());
    }

    private function fieldGetBody(): array
    {
        $id = (int) ($_POST['id'] ?? 0);
        $slug = null;
        $raw = $_POST['slug'] ?? null;
        if (is_string($raw) && $raw !== '') {
            $row = $this->BattleGame->field_get_by_slug($raw);
            if ($row === null) {
                return ['status' => 1, 'error' => 'Field not found.'];
            }
            $id = (int) $row['field_id'];
            $slug = $raw;
        }
        $version = isset($_POST['version']) && $_POST['version'] !== '' ? (int) $_POST['version'] : null;
        $body = $this->wireFromDomain($this->BattleGame->field_get($id, $this->sessionUid(), $slug, $version));
        if (($body['status'] ?? 1) === 0 && array_key_exists('share_slug', $body['field'])) {
            $own = $body['field']['share_slug'];
            $body['field']['share_url'] = is_string($own) && $own !== '' ? $this->BattleGame->field_share_url($own) : null;
            unset($body['field']['share_slug']);
        }
        return $body;
    }

    /** POST (signed in). Where the caller may put a field: themselves, and the parks and kingdoms they officer. */
    public function field_owners($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut(['status' => 0, 'owners' => $this->BattleGame->field_owners($uid)]);
    }

    /** POST owner_type, owner_id, meta (JSON), doc (JSON string). */
    public function field_create($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->fieldCreateBody($uid));
    }

    private function fieldCreateBody(int $uid): array
    {
        [$meta, $bad] = $this->jsonListOrError('meta', 16384);
        [$doc, $badDoc] = $this->docOrError();
        if (($bad ?? $badDoc) !== null) {
            return $bad ?? $badDoc;
        }
        return $this->wireFromDomain($this->BattleGame->field_create($uid, $this->ownerTypeField(), (int) ($_POST['owner_id'] ?? 0), $meta, $doc));
    }

    /** POST id, rev (the revision the editor loaded or last saved), doc (JSON string), note. */
    public function field_save($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->fieldSaveBody($uid));
    }

    private function fieldSaveBody(int $uid): array
    {
        [$doc, $bad] = $this->docOrError();
        if ($bad !== null) {
            return $bad;
        }
        $note = is_string($_POST['note'] ?? null) ? $_POST['note'] : '';
        return $this->wireFromDomain($this->BattleGame->field_save((int) ($_POST['id'] ?? 0), $uid, $doc, (int) ($_POST['rev'] ?? 0), $note));
    }

    /** POST id, meta (JSON). */
    public function field_meta($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->fieldMetaBody($uid));
    }

    private function fieldMetaBody(int $uid): array
    {
        [$meta, $bad] = $this->jsonListOrError('meta', 16384);
        return $bad ?? $this->wireFromDomain($this->BattleGame->field_meta((int) ($_POST['id'] ?? 0), $uid, $meta));
    }

    /** POST id, rules (JSON list). Answers the cleaned rules and how many layouts it touched (0 until phase 6). */
    public function field_rules($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->fieldRulesBody($uid));
    }

    private function fieldRulesBody(int $uid): array
    {
        [$rules, $bad] = $this->jsonListOrError('rules', 32768);
        return $bad ?? $this->wireFromDomain($this->BattleGame->field_rules((int) ($_POST['id'] ?? 0), $uid, $rules));
    }

    /** POST id, visibility. */
    public function field_visibility($p = null)
    {
        $uid = $this->requireLogin();
        $vis = $_POST['visibility'] ?? '';
        $this->jsonOut($this->wireFromDomain($this->BattleGame->field_visibility((int) ($_POST['id'] ?? 0), $uid, is_string($vis) ? $vis : '')));
    }

    /** POST id, mode (on | off | regenerate). Answers share_url, null when off. */
    public function field_share_link($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->fieldShareLinkBody($uid));
    }

    private function fieldShareLinkBody(int $uid): array
    {
        $mode = $_POST['mode'] ?? '';
        $body = $this->wireFromDomain($this->BattleGame->field_share_link((int) ($_POST['id'] ?? 0), $uid, is_string($mode) ? $mode : ''));
        if (($body['status'] ?? 1) === 0) {
            $slug = $body['slug'] ?? null;
            unset($body['slug']);
            $body['share_url'] = is_string($slug) && $slug !== '' ? $this->BattleGame->field_share_url($slug) : null;
        }
        return $body;
    }

    /** POST id, slug (optional), owner_type, owner_id. Answers the new id and its url. */
    public function field_clone($p = null)
    {
        $uid = $this->requireLogin();
        $body = $this->wireFromDomain($this->BattleGame->field_clone((int) ($_POST['id'] ?? 0), $uid, $this->ownerTypeField(), (int) ($_POST['owner_id'] ?? $uid), $this->slugField()));
        if (($body['status'] ?? 1) === 0) {
            $body['url'] = (defined('UIR') ? UIR : 'index.php?Route=') . 'BattleGame/field/' . (int) $body['id'];
        }
        $this->jsonOut($body);
    }

    /** POST id, owner_type, owner_id. */
    public function field_transfer($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGame->field_transfer((int) ($_POST['id'] ?? 0), $uid, $this->ownerTypeField(), (int) ($_POST['owner_id'] ?? 0))));
    }

    /** POST id. */
    public function field_delete($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->wireFromDomain($this->BattleGame->field_delete((int) ($_POST['id'] ?? 0), $uid)));
    }

    // -----------------------------------------------------------------------
    // Layouts (phase 6)
    // -----------------------------------------------------------------------

    /** POST game_id or slug. Read-only: the layouts of a game the caller may view (a slug opens it through its share link). */
    public function layout_list($p = null)
    {
        $this->jsonOut($this->layoutListBody());
    }

    private function layoutListBody(): array
    {
        $id   = (int) ($_POST['game_id'] ?? 0);
        $slug = null;
        $raw  = $_POST['slug'] ?? null;
        if (is_string($raw) && $raw !== '') {
            $row = $this->BattleGame->get_by_slug($raw);
            if ($row === null) {
                return ['status' => 1, 'error' => 'Game not found.'];
            }
            $id   = (int) $row['battlegame_id'];
            $slug = $raw;
        }
        return $this->wireFromDomain($this->BattleGame->layout_list($id, $this->sessionUid(), $slug));
    }

    /** POST game_id, name, kind, base_field_id?, grid? (JSON {w, h}), variant_id?. */
    public function layout_create($p = null)
    {
        $uid = $this->requireLogin();
        $this->jsonOut($this->layoutCreateBody($uid));
    }

    private function layoutCreateBody(int $uid): array
    {
        [$grid, $bad] = $this->jsonListOrError('grid', 256);
        if ($bad !== null) {
            return $bad;
        }
        $base    = isset($_POST['base_field_id']) && $_POST['base_field_id'] !== '' ? (int) $_POST['base_field_id'] : null;
        $variant = isset($_POST['variant_id']) && $_POST['variant_id'] !== '' ? (int) $_POST['variant_id'] : null;
        $name    = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
        $kind    = is_string($_POST['kind'] ?? null) ? $_POST['kind'] : 'site';
        return $this->wireFromDomain($this->BattleGame->layout_create((int) ($_POST['game_id'] ?? 0), $uid, $name, $kind, $base, $grid ?: null, $variant));
    }

    /**
     * POST game_id, layout_id, slug?, field_id, transform (JSON {rot, mirror, dx, dy}), tray (JSON list of element ids), acks (JSON list of rule keys).
     * Uses a layout at one of the caller's fields: the caller's own game gains a layout, anyone else's game is copied with just that layout.
     */
    public function layout_adopt($p = null)
    {
        $this->jsonOut($this->layoutAdoptBody($this->requireLogin()));
    }

    private function layoutAdoptBody(int $uid): array
    {
        [$t, $bad] = $this->jsonListOrError('transform', 512);
        if ($bad !== null) {
            return $bad;
        }
        [$tray, $bad] = $this->jsonListOrError('tray', 8192);
        if ($bad !== null) {
            return $bad;
        }
        [$acks, $bad] = $this->jsonListOrError('acks', 2048);
        if ($bad !== null) {
            return $bad;
        }
        $r = $this->BattleGame->layout_adopt((int) ($_POST['game_id'] ?? 0), (int) ($_POST['layout_id'] ?? 0), $uid, (int) ($_POST['field_id'] ?? 0), $t, array_values($tray), $this->slugField(), array_values($acks));
        $body = $this->wireFromDomain($r);
        if (isset($body['maps']) && is_array($body['maps'])) {
            // id => id maps must stay JSON objects even when empty.
            $body['maps'] = array_map(static fn ($m) => (object) $m, $body['maps']);
        }
        return $body;
    }

    /** POST id, rev, doc (JSON string). */
    public function layout_save($p = null)
    {
        $this->jsonOut($this->layoutSaveBody($this->requireLogin()));
    }

    private function layoutSaveBody(int $uid): array
    {
        [$doc, $bad] = $this->docOrError();
        return $bad ?? $this->wireFromDomain($this->BattleGame->layout_save((int) ($_POST['id'] ?? 0), $uid, $doc, (int) ($_POST['rev'] ?? 0)));
    }

    /** POST id, version. Writes nothing; no CSRF token needed. */
    public function layout_rebase_preview($p = null)
    {
        $this->jsonOut($this->layoutRebasePreviewBody($this->requireLogin()));
    }

    private function layoutRebasePreviewBody(int $uid): array
    {
        return $this->wireFromDomain($this->BattleGame->layout_rebase_preview((int) ($_POST['id'] ?? 0), $uid, (int) ($_POST['version'] ?? 0)));
    }

    /** POST id, version, rev, doc (JSON string). */
    public function layout_rebase($p = null)
    {
        $this->jsonOut($this->layoutRebaseBody($this->requireLogin()));
    }

    private function layoutRebaseBody(int $uid): array
    {
        [$doc, $bad] = $this->docOrError();
        return $bad ?? $this->wireFromDomain($this->BattleGame->layout_rebase((int) ($_POST['id'] ?? 0), $uid, (int) ($_POST['version'] ?? 0), $doc, (int) ($_POST['rev'] ?? 0)));
    }

    /** POST id. */
    public function layout_dismiss_rebase($p = null)
    {
        $this->jsonOut($this->layoutDismissRebaseBody($this->requireLogin()));
    }

    private function layoutDismissRebaseBody(int $uid): array
    {
        return $this->wireFromDomain($this->BattleGame->layout_dismiss_rebase((int) ($_POST['id'] ?? 0), $uid));
    }

    /** POST id, name. */
    public function layout_rename($p = null)
    {
        $this->jsonOut($this->layoutRenameBody($this->requireLogin()));
    }

    private function layoutRenameBody(int $uid): array
    {
        $name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
        return $this->wireFromDomain($this->BattleGame->layout_rename((int) ($_POST['id'] ?? 0), $uid, $name));
    }

    /** POST game_id, ids (JSON list of layout ids). */
    public function layout_reorder($p = null)
    {
        $this->jsonOut($this->layoutReorderBody($this->requireLogin()));
    }

    private function layoutReorderBody(int $uid): array
    {
        [$ids, $bad] = $this->jsonListOrError('ids', 1024);
        return $bad ?? $this->wireFromDomain($this->BattleGame->layout_reorder((int) ($_POST['game_id'] ?? 0), $uid, $ids));
    }

    /** POST id. */
    public function layout_delete($p = null)
    {
        $this->jsonOut($this->layoutDeleteBody($this->requireLogin()));
    }

    private function layoutDeleteBody(int $uid): array
    {
        return $this->wireFromDomain($this->BattleGame->layout_delete((int) ($_POST['id'] ?? 0), $uid));
    }

    /** POST id, rule, ack (0|1). */
    public function layout_ack($p = null)
    {
        $this->jsonOut($this->layoutAckBody($this->requireLogin()));
    }

    private function layoutAckBody(int $uid): array
    {
        $rule = is_string($_POST['rule'] ?? null) ? $_POST['rule'] : '';
        $on   = ($_POST['ack'] ?? '0') === '1' || ($_POST['ack'] ?? false) === 1;
        return $this->wireFromDomain($this->BattleGame->layout_ack((int) ($_POST['id'] ?? 0), $uid, $rule, $on));
    }
}
