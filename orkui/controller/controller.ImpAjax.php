<?php

/**
 * Controller_ImpAjax — JSON actions for IMP (Integrated Marketing Platform).
 *
 * Envelope: {status:0, ...} on success; {status:1, error} invalid input;
 * {status:3, error} denied; {status:5, error:'Not logged in.'}. A lib
 * envelope's Status 1 or 3 passes through as JSON status 1 or 3.
 *
 * CSRF: every action except `tagsuggest` needs the session token (Model_Imp::
 * csrf_token(), handed to pages as $ImpCsrf) in the X-CSRF-Token header. A bad
 * token answers {status:3, csrf:true, error}.
 *
 * Scope: actions that take `scope` (route token 'a' | 'k{id}' | 'p{id}') ask
 * ImpAccess::checkScope() whether the viewer may use it (a role there, IMP on;
 * on a disabled scope ORK admins may still use members/grant/revoke/
 * setenabled, and managers of a disabled [k,0] members and setenabled, as on
 * its access page, so it can be set up and turned on), and only translate
 * its answer. The lib's
 * reads (search, get, members, history) check the viewer again themselves.
 *
 * Field encodings (multipart or x-www-form-urlencoded POST):
 *   - booleans: '1' or '0'
 *   - Tags, tags, source_ids, tag_ids: a JSON array string, e.g. '["warrior","battle-game"]'
 *   - Attest: a JSON object string of four booleans,
 *     '{"permission":true,"consent":true,"no_minors":true,"release":true}'
 *
 * Actions (POST unless noted):
 *   upload           multipart photo + scope, Title, Description, Tags, CreditRequired,
 *                    PhotographerIsUploader, PhotographerCredit, Attest, FocalX, FocalY -> {photo_id}
 *   search           scope, q, tags, credit, level, mine, page, per -> {photos, total, page, per}
 *   tagsuggest       GET q[, limit]                         -> {tags:[{name,uses}]}
 *   photo            scope, photo_id                        -> {photo, history, urls}
 *   update           photo_id + any of Title, Description, Tags, FocalX, FocalY -> {photo_id}
 *   sharerequest     photo_id                               -> {share_id, target}
 *   sharedecide      share_id, approve, reason              -> {share_status}
 *   takedownrequest  photo_id, reason, details              -> {takedown_id, hidden}
 *   takedowndirect   photo_id, reason, note[, requester_name, requester_contact,
 *                    received_at ('Y-m-d')]                 -> {takedown_id}
 *   creditcorrect    photo_id, credit, reason               -> {credit}
 *   takedowndecide   takedown_id, outcome, note             -> {takedown_status, photo_status}
 *   queue            scope                                  -> {shares|null, takedowns}
 *   members          scope                                  -> {members}
 *   grant / revoke   scope, mundane_id                      -> {}
 *   setenabled       scope ('a' or 'k{id}'), enabled        -> {enabled}
 *   myreports        (none)                                 -> {reports}
 *   taglist          (none, admin)                          -> {tags}
 *   tagrename        tag_id, name                           -> {id, name, merged}
 *   tagmerge         source_ids, target_id                  -> {target_id, merged}
 *   tagdelete        tag_ids                                -> {deleted}
 *   help             Doc ('imp')                            -> {html} (docs/imp-guide.md)
 */
class Controller_ImpAjax extends Controller
{
    /** Read-only, GET, and called from a debounced typeahead: no token. */
    private const CSRF_EXEMPT = ['tagsuggest'];

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Imp');
        $this->requireCsrf(strtolower((string) $this->method));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function jsonOut(array $data): void
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data);
        exit;
    }

    private function requireLogin(): int
    {
        if (!isset($this->session->user_id) || (int) $this->session->user_id <= 0) {
            $this->jsonOut(['status' => 5, 'error' => 'Not logged in.']);
        }
        return (int) $this->session->user_id;
    }

    /** Logged-out callers fall through to requireLogin() and get status 5, not a token error. */
    private function requireCsrf(string $action): void
    {
        if (in_array($action, self::CSRF_EXEMPT, true)) {
            return;
        }
        if (!isset($this->session->user_id) || (int) $this->session->user_id <= 0) {
            return;
        }
        if (!$this->Imp->csrf_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
            $this->jsonOut([
                'status' => 3,
                'csrf'   => true,
                'error'  => 'Your security token expired. Reload the page and try again.',
            ]);
        }
    }

    /**
     * POST `scope` -> the resolved scope (with 'enabled' and 'role'), when
     * ImpAccess::checkScope() lets the viewer use it for $need ('view' |
     * 'manage' | 'access-page' | 'membership' | 'toggle'). Its refusal passes through as
     * status 1 (unknown scope) or 3 (no role, IMP off, not a manager).
     */
    private function requireScope(int $uid, string $need = 'view'): array
    {
        $r = $this->ok($this->Imp->access_check_scope($uid, trim((string) ($_POST['scope'] ?? '')), $need));
        return $r['Scope'];
    }

    /** A lib envelope that failed -> {status:1|3, error}. */
    private function fail(array $r): void
    {
        $status = (int) ($r['Status'] ?? 1);
        $this->jsonOut([
            'status' => $status === 3 ? 3 : 1,
            'error'  => (string) (($r['Error'] ?? '') !== '' ? $r['Error'] : 'The request failed.'),
        ]);
    }

    /** Pass a lib envelope through: fail on non-zero, else return it. */
    private function ok(array $r): array
    {
        if ((int) ($r['Status'] ?? 1) !== 0) {
            $this->fail($r);
        }
        return $r;
    }

    private function intPost(string $key): int
    {
        return (int) ($_POST[$key] ?? 0);
    }

    private function strPost(string $key): string
    {
        $v = $_POST[$key] ?? '';
        return is_scalar($v) ? (string) $v : '';
    }

    private function boolPost(string $key): bool
    {
        $v = $_POST[$key] ?? '';
        return $v === '1' || $v === 'true' || $v === 'on';
    }

    /** A JSON-bearing POST field decoded to an array, or status 1. Absent/empty -> $default. */
    private function jsonPost(string $key, array $default = [], int $maxBytes = 20000): array
    {
        $raw = $_POST[$key] ?? null;
        if ($raw === null || $raw === '') {
            return $default;
        }
        if (!is_string($raw) || strlen($raw) > $maxBytes) {
            $this->jsonOut(['status' => 1, 'error' => $key . ' is too large.']);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $this->jsonOut(['status' => 1, 'error' => $key . ' must be valid JSON.']);
        }
        return $decoded;
    }

    /** @return list<string> */
    private function stringList(string $key): array
    {
        return array_values(array_map('strval', array_filter($this->jsonPost($key), 'is_scalar')));
    }

    /** The Tags field: a JSON list of at most a photo's tag cap (the lib re-checks after normalizing). */
    private function postedTags(): array
    {
        // 20 tags of 40 characters, quoted and comma-separated, fit well under 2 KB.
        $tags = array_values(array_map('strval', array_filter($this->jsonPost('Tags', [], 2000), 'is_scalar')));
        if (count($tags) > $this->Imp->photo_max_tags()) {
            $this->jsonOut(['status' => 1, 'error' => 'Use ' . $this->Imp->photo_max_tags() . ' tags or fewer.']);
        }
        return $tags;
    }

    /** @return list<int> */
    private function intList(string $key): array
    {
        return array_values(array_filter(array_map('intval', array_filter($this->jsonPost($key), 'is_scalar')), static fn (int $i): bool => $i > 0));
    }

    private function fileUrl(int $photoId, string $size): string
    {
        return UIR . 'Imp/file/' . $photoId . '.' . $size;
    }

    // -----------------------------------------------------------------------
    // upload — multipart: `photo` file + fields + scope
    // -----------------------------------------------------------------------
    public function upload($p = null)
    {
        $uid = $this->requireLogin();
        $file = $_FILES['photo'] ?? null;
        // Over post_max_size PHP drops the whole body, scope included: say why first.
        if (!is_array($file) && empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $this->jsonOut(['status' => 1, 'error' => $this->Imp->media_size_error()]);
        }
        $scope = $this->requireScope($uid);

        $err = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_OK) : UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            $this->jsonOut(['status' => 1, 'error' => $this->Imp->media_size_error()]);
        }
        if ($err !== UPLOAD_ERR_OK && $err !== UPLOAD_ERR_NO_FILE) {
            $this->jsonOut(['status' => 1, 'error' => 'The upload failed. Please try again.']);
        }
        if ($err === UPLOAD_ERR_NO_FILE || !is_array($file) || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            $this->jsonOut(['status' => 1, 'error' => 'Choose a photo to upload.']);
        }

        $in = [
            'Title'                  => $this->strPost('Title'),
            'Description'            => $this->strPost('Description'),
            'Tags'                   => $this->postedTags(),
            'CreditRequired'         => $_POST['CreditRequired'] ?? null,
            'PhotographerIsUploader' => $_POST['PhotographerIsUploader'] ?? '0',
            'PhotographerCredit'     => $this->strPost('PhotographerCredit'),
            'Attest'                 => $this->jsonPost('Attest'),
            'FocalX'                 => $_POST['FocalX'] ?? null,
            'FocalY'                 => $_POST['FocalY'] ?? null,
        ];
        $r = $this->ok($this->Imp->photo_create(
            (int) $scope['kingdom_id'],
            (int) $scope['park_id'],
            $in,
            (string) $file['tmp_name'],
            (string) ($file['type'] ?? '')
        ));
        $this->jsonOut(['status' => 0, 'photo_id' => (int) $r['PhotoId']]);
    }

    // -----------------------------------------------------------------------
    // search — active photos visible from the scope
    // -----------------------------------------------------------------------
    public function search($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid);
        $page = max(1, $this->intPost('page'));
        $per = $this->intPost('per');
        $per = $per > 0 ? min(100, $per) : 48;
        $r = $this->ok($this->Imp->photo_search((int) $scope['kingdom_id'], (int) $scope['park_id'], [
            'q'      => $this->strPost('q'),
            'tags'   => $this->stringList('tags'),
            'credit' => $this->strPost('credit'),
            'level'  => $this->strPost('level'),
            'mine'   => $this->boolPost('mine'),
        ], $page, $per));
        $photos = array_map(fn (array $ph): array => [
            'id'              => (int) $ph['PhotoId'],
            'title'           => (string) $ph['Title'],
            'credit'          => (string) $ph['Credit'],
            'credit_required' => (bool) $ph['CreditRequired'],
            'thumb'           => $this->fileUrl((int) $ph['PhotoId'], 'thumb'),
            'owner'           => (string) $ph['OwnerToken'],
        ], $r['Photos']);
        $this->jsonOut(['status' => 0, 'photos' => $photos, 'total' => (int) $r['Total'], 'page' => $page, 'per' => $per]);
    }

    // -----------------------------------------------------------------------
    // tagsuggest — GET &q= (CSRF-exempt); needs any IMP role
    // -----------------------------------------------------------------------
    public function tagsuggest($p = null)
    {
        $uid = $this->requireLogin();
        if (!$this->Imp->access_my_scopes($uid)) {
            $this->jsonOut(['status' => 3, 'error' => 'You do not have access to the photo library.']);
        }
        $limit = (int) ($_GET['limit'] ?? 10);
        $rows = $this->Imp->tag_suggest((string) ($_GET['q'] ?? ''), $limit > 0 ? min(25, $limit) : 10);
        $this->jsonOut(['status' => 0, 'tags' => array_map(static fn (array $t): array => [
            'name' => (string) $t['name'],
            'uses' => (int) $t['uses'],
        ], $rows)]);
    }

    // -----------------------------------------------------------------------
    // photo — the detail payload as seen from the scope
    // -----------------------------------------------------------------------
    public function photo($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid);
        $photoId = $this->intPost('photo_id');
        $photo = $this->Imp->photo_get($photoId, (int) $scope['kingdom_id'], (int) $scope['park_id']);
        if ($photo === null) {
            $this->jsonOut(['status' => 1, 'error' => 'This photo is no longer available.']);
        }
        $this->jsonOut([
            'status'  => 0,
            'photo'   => $photo,
            'history' => $this->Imp->share_history_for($photoId),
            'urls'    => [
                'thumb'   => $this->fileUrl($photoId, 'thumb'),
                'display' => $this->fileUrl($photoId, 'display'),
                'master'  => $this->fileUrl($photoId, 'master'),
            ],
        ]);
    }

    // -----------------------------------------------------------------------
    // update — uploader or a placement manager (checked in ImpPhoto)
    // -----------------------------------------------------------------------
    public function update($p = null)
    {
        $this->requireLogin();
        $photoId = $this->intPost('photo_id');
        $in = [];
        foreach (['Title', 'Description', 'FocalX', 'FocalY'] as $key) {
            if (array_key_exists($key, $_POST)) {
                $in[$key] = $this->strPost($key);
            }
        }
        if (array_key_exists('Tags', $_POST)) {
            $in['Tags'] = $this->postedTags();
        }
        $this->ok($this->Imp->photo_update($photoId, $in));
        $this->jsonOut(['status' => 0, 'photo_id' => $photoId]);
    }

    // -----------------------------------------------------------------------
    // Share-up
    // -----------------------------------------------------------------------
    public function sharerequest($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->share_request($this->intPost('photo_id')));
        $this->jsonOut(['status' => 0, 'share_id' => (int) $r['ShareId'], 'target' => (string) $r['Target']]);
    }

    public function sharedecide($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->share_decide($this->intPost('share_id'), $this->boolPost('approve'), $this->strPost('reason')));
        $this->jsonOut(['status' => 0, 'share_status' => (string) $r['ShareStatus']]);
    }

    // -----------------------------------------------------------------------
    // Takedowns
    // -----------------------------------------------------------------------
    public function takedownrequest($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->takedown_request($this->intPost('photo_id'), $this->strPost('reason'), $this->strPost('details')));
        $this->jsonOut(['status' => 0, 'takedown_id' => (int) $r['TakedownId'], 'hidden' => (bool) $r['Hidden']]);
    }

    public function takedowndirect($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->takedown_direct($this->intPost('photo_id'), $this->strPost('reason'), $this->strPost('note'), [
            'RequesterName'    => $this->strPost('requester_name'),
            'RequesterContact' => $this->strPost('requester_contact'),
            'ReceivedAt'       => $this->strPost('received_at'),
        ]));
        $this->jsonOut(['status' => 0, 'takedown_id' => (int) $r['TakedownId']]);
    }

    // -----------------------------------------------------------------------
    // creditcorrect — placement managers and ORK admins (checked in ImpPhoto)
    // -----------------------------------------------------------------------
    public function creditcorrect($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->photo_correct_credit($this->intPost('photo_id'), $this->strPost('credit'), $this->strPost('reason')));
        $this->jsonOut(['status' => 0, 'credit' => (string) $r['Credit']]);
    }

    public function takedowndecide($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->takedown_decide($this->intPost('takedown_id'), $this->strPost('outcome'), $this->strPost('note')));
        $this->jsonOut([
            'status'          => 0,
            'takedown_status' => (string) $r['TakedownStatus'],
            'photo_status'    => (string) $r['PhotoStatus'],
        ]);
    }

    public function myreports($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->takedown_mine());
        $this->jsonOut(['status' => 0, 'reports' => $r['Reports']]);
    }

    // -----------------------------------------------------------------------
    // Queues (managers) — the same data the queues page renders, for refresh
    // -----------------------------------------------------------------------
    public function queue($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'manage');
        $k = (int) $scope['kingdom_id'];
        $pk = (int) $scope['park_id'];
        $shares = null;
        if ($pk === 0) {
            $shares = $this->ok($this->Imp->share_queue($k))['Shares'];
        }
        $takedowns = $this->ok($this->Imp->takedown_queue($k, $pk))['Takedowns'];
        $this->jsonOut(['status' => 0, 'shares' => $shares, 'takedowns' => $takedowns]);
    }

    // -----------------------------------------------------------------------
    // Access (managers): members, grant, revoke, enable switch
    // -----------------------------------------------------------------------
    public function members($p = null)
    {
        $uid = $this->requireLogin();
        // The same rule as the access page that lists them (and as ImpAccess::members()).
        $scope = $this->requireScope($uid, 'access-page');
        $this->jsonOut(['status' => 0, 'members' => $this->Imp->access_members((int) $scope['kingdom_id'], (int) $scope['park_id'])]);
    }

    public function grant($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'membership');
        $this->ok($this->Imp->access_grant((int) $scope['kingdom_id'], (int) $scope['park_id'], $this->intPost('mundane_id')));
        $this->jsonOut(['status' => 0]);
    }

    public function revoke($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'membership');
        $this->ok($this->Imp->access_revoke((int) $scope['kingdom_id'], (int) $scope['park_id'], $this->intPost('mundane_id')));
        $this->jsonOut(['status' => 0]);
    }

    /**
     * Turn IMP on or off for a kingdom/principality ('k{id}') or Amtgard ('a').
     * Open whatever the current state to managers of that [k,0] scope
     * (ImpAccess::canToggle) and ORK admins, so a kingdom can switch itself on.
     */
    public function setenabled($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'toggle');
        if ((int) $scope['park_id'] !== 0) {
            $this->jsonOut(['status' => 1, 'error' => 'Parks follow their kingdom: turn the library on or off for the kingdom.']);
        }
        $r = $this->ok($this->Imp->access_set_enabled((int) $scope['kingdom_id'], $this->boolPost('enabled')));
        $this->jsonOut(['status' => 0, 'enabled' => (bool) $r['Enabled']]);
    }

    // -----------------------------------------------------------------------
    // Tag vocabulary (ORK admins; ImpTag checks)
    // -----------------------------------------------------------------------
    public function taglist($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->tag_admin_list());
        $this->jsonOut(['status' => 0, 'tags' => $r['Tags']]);
    }

    public function tagrename($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->tag_rename($this->intPost('tag_id'), $this->strPost('name')));
        $this->jsonOut(['status' => 0, 'id' => (int) $r['Id'], 'name' => (string) $r['Name'], 'merged' => !empty($r['Merged'])]);
    }

    public function tagmerge($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->tag_merge($this->intList('source_ids'), $this->intPost('target_id')));
        $this->jsonOut(['status' => 0, 'target_id' => (int) $r['TargetId'], 'merged' => (int) $r['Merged']]);
    }

    public function tagdelete($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->tag_delete($this->intList('tag_ids')));
        $this->jsonOut(['status' => 0, 'deleted' => (int) $r['Deleted']]);
    }

    // -----------------------------------------------------------------------
    // help — render docs/imp-guide.md for the Help sheet in the IMP header
    // POST: Doc ('imp')
    // -----------------------------------------------------------------------
    public function help($p = null)
    {
        $this->requireLogin();

        // WHITELIST, not a path — never interpolate user input into a filename.
        $docs = [
            'imp' => 'imp-guide.md',
        ];
        $key = (string) ($_POST['Doc'] ?? '');
        if (!isset($docs[$key])) {
            $this->jsonOut(['status' => 1, 'error' => 'Unknown help topic.']);
        }

        $path = DIR_BASENAME . 'docs/' . $docs[$key];
        if (!is_readable($path)) {
            $this->jsonOut(['status' => 1, 'error' => 'Help document is missing.']);
        }

        require_once DIR_SYSTEM . 'lib/Parsedown.php';
        $pd = new Parsedown();
        $pd->setSafeMode(true);
        $pd->setBreaksEnabled(false);

        $this->jsonOut(['status' => 0, 'html' => $pd->text(file_get_contents($path))]);
    }
}
