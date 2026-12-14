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
    private const CSRF_EXEMPT = ['get', 'preview_md', 'search', 'tags', 'activity'];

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
        $body = $this->wireFromDomain($this->BattleGame->copy((int) ($_POST['id'] ?? 0), $uid, $this->slugField()));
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
        return $this->wireFromDomain($this->BattleGame->activity((int) ($_POST['id'] ?? 0), $uid));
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
        $this->jsonOut($this->wireFromDomain($this->BattleGame->create($uid, $this->gameField())));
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
}
