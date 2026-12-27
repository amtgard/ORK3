<?php

require_once __DIR__ . '/imp_ajax.php';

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
 * setenabled, and managers of a disabled [k,0] setenabled alone, so it can be
 * set up and turned on), and only translate its answer. The lib's
 * reads (search, get, members, history) check the viewer again themselves.
 *
 * Field encodings (multipart or x-www-form-urlencoded POST):
 *   - booleans: '1' or '0'
 *   - Tags, tags, source_ids, tag_ids: a JSON array string, e.g. '["warrior","battle-game"]'
 *   - Players, players, photo_ids: a JSON array of ids
 *   - Attest: a JSON object string of four booleans,
 *     '{"permission":true,"consent":true,"no_minors":true,"release":true}'
 *
 * Actions (POST unless noted):
 *   upload           multipart photo + scope, Title, Description, Tags, CreditRequired,
 *                    PhotographerIsUploader, PhotographerCredit, Attest, FocalX, FocalY[, AlbumId, Players, PressUse]
 *                    -> {photo_id, album_id[, press_error]} (a Press Use failure never fails the upload)
 *   donate           as upload, from any player (ImpDonation::gate, no role): no Tags or AlbumId;
 *                    EventId, DetailId name the event           -> {photo_id[, press_error]}
 *   donationdecide   photo_ids (at most BULK_MAX), accept[, reason, note] -> {done, failed}
 *   donationwithdraw photo_id (its donor, while it waits)   -> {}
 *   untagme          photo_id                               -> {} (the caller's name comes off the photo for good)
 *   tagoptout        off ('1' = nobody may tag the caller)  -> {opted_out}
 *   playersuggest    GET q[, scope]                         -> {players:[{Id, Name, Where}]}
 *   search           scope, q, players, tags, credit, level, mine, press, shape, sort, album, event, page, per
 *                    -> {photos, total, page, per, players:[{Id, Name}] (the ones filtered by)}
 *   tagsuggest       GET q[, limit]                         -> {tags:[{name,uses}]}
 *   photo            scope, photo_id                        -> {photo, history, press, urls, plan_uses}
 *                    (plan_uses: Model_ImpPlan::asset_uses_of_photo(), the plan items the viewer
 *                    may read that use the photo, [{ItemId, Token, ScopeName, Title, Date, Status}];
 *                    [] when the Planner is not shipped or fails)
 *   update           photo_id + any of Title, Description, Tags, Players, FocalX, FocalY, AlbumId -> {photo_id}
 *   bulk             photo_ids (at most BULK_MAX), op 'tags' (Tags are added) | 'album' (AlbumId, 0 = none) |
 *                    'share' | 'remove' (reason, note)      -> {done:[id], failed:[{id, error}]}
 *   albums           scope[, event]                         -> {albums}
 *   albumchoices     scope                                  -> {events, albums} (where an uploader here can file photos)
 *   albumensure      scope, event_id + detail_id | name     -> {album_id, name} (found or created)
 *   albumrename      album_id, name                         -> {album_id, name}
 *   sharerequest     photo_id                               -> {share_id, target}
 *   sharedecide      share_id, approve, reason              -> {share_status}
 *   shareapprove     share_ids (at most BULK_MAX)           -> {done:[id], failed:[{id, error}]}
 *   takedownrequest  photo_id, reason, details              -> {takedown_id, hidden}
 *   takedowndirect   photo_id, reason, note[, requester_name, requester_contact,
 *                    received_at ('Y-m-d')]                 -> {takedown_id}
 *   creditcorrect    photo_id, credit, reason               -> {credit}
 *   takedowndecide   takedown_id, outcome, note             -> {takedown_status, photo_status}
 *   queue            scope                                  -> {shares|null, takedowns, donations}
 *   members          scope                                  -> {members}
 *   grant / revoke   scope, mundane_id                      -> {}
 *   setenabled       scope ('a' or 'k{id}'), enabled        -> {enabled}
 *   myreports        (none)                                 -> {reports} (and marks the outcomes seen)
 *   taglist          (none, admin)                          -> {tags}
 *   tagrename        tag_id, name                           -> {id, name, merged}
 *   tagmerge         source_ids, target_id                  -> {target_id, merged}
 *   tagdelete        tag_ids                                -> {deleted}
 *   posts            scope                                  -> {posts} saved posts, newest first
 *   postsave         scope, design_id (0 = new), name, doc (JSON), rev -> {design_id, rev, dropped, updated_at};
 *                    a stale rev -> {status:1, conflict:true, rev, error}
 *   postcopy         scope, design_id                       -> {design_id}
 *   postdelete       design_id                              -> {}
 *   help             Doc (an ImpSuite::HELP_FILES key)      -> {html, key, title, release}
 *   hubmarkposted    scope, item_id                         -> {item_id, status_label}
 *   hubdismiss       scope, what ('checklist' | 'reports')  -> {}
 *   teamreviewed     scope (managers)                       -> {}
 *
 * The helpers (jsonOut, requireLogin, requireCsrf, requireScope, fail, ok,
 * intPost, strPost, boolPost, jsonPost, stringList, intList) are the shared
 * trait ImpAjaxBase (imp_ajax.php).
 */
class Controller_ImpAjax extends Controller
{
    use ImpAjaxBase;

    /** Read-only, GET, and called from a debounced typeahead: no token. */
    private const CSRF_EXEMPT = ['tagsuggest', 'playersuggest'];

    /** Most photos or requests one bulk action takes. */
    private const BULK_MAX = 100;

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Imp');
        // Press Use (presskit-design S3/S4): consent on upload and in the photo payload.
        $this->load_model('ImpPress');
        $this->requireCsrf(strtolower((string) $this->method), self::CSRF_EXEMPT);
    }

    // -----------------------------------------------------------------------
    // Helpers (the rest come from ImpAjaxBase)
    // -----------------------------------------------------------------------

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
        $this->receive(fn (): array => $this->requireScope($uid), false);
    }

    /** donate — the same form, from a player with no role there; the photo waits for the group's managers. */
    public function donate($p = null)
    {
        $uid = $this->requireLogin();
        $this->receive(function () use ($uid): array {
            $scope = $this->Imp->access_resolve_scope(trim($this->strPost('scope')));
            if ($scope === null) {
                $this->jsonOut(['status' => 1, 'error' => 'Unknown group.']);
            }
            // Before the file is read: refuse early, and only once (the lib checks again).
            $this->ok($this->Imp->donation_gate($uid, (int) $scope['kingdom_id'], (int) $scope['park_id']));
            return $scope;
        }, true);
    }

    /** One posted photo and its form, into the scope $scopeOf() allows. */
    private function receive(callable $scopeOf, bool $donated): void
    {
        $sizeError = $this->Imp->media_size_error();
        $this->bodyNotDropped('photo', $sizeError);
        $scope = $scopeOf();
        $file = $this->uploadedFile('photo', $sizeError, 'Choose a photo to upload.');

        $in = [
            'Title'                  => $this->strPost('Title'),
            'Description'            => $this->strPost('Description'),
            'Tags'                   => $donated ? [] : $this->postedTags(),
            'Players'                => $this->intList('Players'),
            'CreditRequired'         => $_POST['CreditRequired'] ?? null,
            'PhotographerIsUploader' => $_POST['PhotographerIsUploader'] ?? '0',
            'PhotographerCredit'     => $this->strPost('PhotographerCredit'),
            'Attest'                 => $this->jsonPost('Attest'),
            'FocalX'                 => $_POST['FocalX'] ?? null,
            'FocalY'                 => $_POST['FocalY'] ?? null,
            'AlbumId'                => $this->intPost('AlbumId'),
            'EventId'                => $this->intPost('EventId'),
            'DetailId'               => $this->intPost('DetailId'),
        ];
        $args = [(int) $scope['kingdom_id'], (int) $scope['park_id'], $in, $file['tmp'], $file['type']];
        $r = $this->ok($donated ? $this->Imp->donation_create(...$args) : $this->Imp->photo_create(...$args));
        $photoId = (int) $r['PhotoId'];
        $out = ['status' => 0, 'photo_id' => $photoId, 'album_id' => (int) ($r['AlbumId'] ?? 0)];
        // Optional Press Use: a consent failure never fails the upload; it rides beside photo_id.
        if ($this->boolPost('PressUse')) {
            $c = $this->ImpPress->consent_set($photoId, true);
            if ((int) ($c['Status'] ?? 1) !== 0) {
                $out['press_error'] = (string) (($c['Error'] ?? '') !== '' ? $c['Error'] : 'Press use could not be saved. You can allow it from the photo.');
            }
        }
        $this->jsonOut($out);
    }

    // -----------------------------------------------------------------------
    // Donated photos: the managers' decision, the donor's change of mind
    // -----------------------------------------------------------------------
    public function donationdecide($p = null)
    {
        $this->requireLogin();
        $accept = $this->boolPost('accept');
        $reason = $this->strPost('reason');
        $note = $this->strPost('note');
        $this->each('photo_ids', fn (int $id): array => $this->Imp->donation_decide($id, $accept, $reason, $note));
    }

    public function donationwithdraw($p = null)
    {
        $this->requireLogin();
        $this->ok($this->Imp->donation_withdraw($this->intPost('photo_id')));
        $this->jsonOut(['status' => 0]);
    }

    // -----------------------------------------------------------------------
    // Players in photos: the picker, and the tagged player's own controls
    // -----------------------------------------------------------------------

    /** GET (CSRF-exempt): personas only, from any signed-in player. */
    public function playersuggest($p = null)
    {
        $this->requireLogin();
        $q = $_GET['q'] ?? '';
        $token = $_GET['scope'] ?? '';
        $scope = is_string($token) ? $this->Imp->access_resolve_scope($token) : null;
        $this->jsonOut(['status' => 0, 'players' => $this->Imp->players_suggest(
            is_string($q) ? mb_substr($q, 0, 60) : '',
            (int) ($scope['kingdom_id'] ?? 0),
            (int) ($scope['park_id'] ?? 0)
        )]);
    }

    public function untagme($p = null)
    {
        $this->requireLogin();
        $this->ok($this->Imp->players_untag($this->intPost('photo_id')));
        $this->jsonOut(['status' => 0]);
    }

    public function tagoptout($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->players_opt_out($this->boolPost('off')));
        $this->jsonOut(['status' => 0, 'opted_out' => (bool) $r['OptedOut']]);
    }

    // -----------------------------------------------------------------------
    // search — active photos visible from the scope
    // -----------------------------------------------------------------------
    public function search($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'library');
        $page = max(1, $this->intPost('page'));
        $per = $this->intPost('per');
        $per = $per > 0 ? min(100, $per) : 48;
        $players = $this->intList('players');
        $r = $this->ok($this->Imp->photo_search((int) $scope['kingdom_id'], (int) $scope['park_id'], [
            'q'      => $this->strPost('q'),
            'tags'   => $this->stringList('tags'),
            'players' => $players,
            'credit' => $this->strPost('credit'),
            'level'  => $this->strPost('level'),
            'mine'   => $this->boolPost('mine'),
            'press'  => $this->boolPost('press'),
            'shape'  => $this->strPost('shape'),
            'sort'   => $this->strPost('sort'),
            'album'  => $this->intPost('album'),
            'event'  => $this->intPost('event'),
        ], $page, $per));
        $photos = array_map(fn (array $ph): array => [
            'id'              => (int) $ph['PhotoId'],
            'title'           => (string) $ph['Title'],
            'credit'          => (string) $ph['Credit'],
            'credit_required' => (bool) $ph['CreditRequired'],
            'thumb'           => $this->fileUrl((int) $ph['PhotoId'], 'thumb'),
            'owner'           => (string) $ph['OwnerToken'],
        ], $r['Photos']);
        $this->jsonOut(['status' => 0, 'photos' => $photos, 'total' => (int) $r['Total'], 'page' => $page, 'per' => $per,
            'players' => $this->Imp->players_named($players)]);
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
        $scope = $this->requireScope($uid, 'library');
        $photoId = $this->intPost('photo_id');
        $photo = $this->Imp->photo_get($photoId, (int) $scope['kingdom_id'], (int) $scope['park_id']);
        if ($photo === null) {
            $this->jsonOut(['status' => 1, 'error' => 'This photo is no longer available.']);
        }
        $this->jsonOut([
            'status'  => 0,
            'photo'   => $photo,
            'history' => $this->Imp->share_history_for($photoId),
            'press'   => $this->ImpPress->consent_state($photoId),
            'urls'    => [
                'thumb'   => $this->fileUrl($photoId, 'thumb'),
                'display' => $this->fileUrl($photoId, 'display'),
                'master'  => $this->fileUrl($photoId, 'master'),
            ],
            'plan_uses' => $this->planUses($photoId),
        ]);
    }

    /**
     * "Used in the plan" (spec §5.2, planner-design §10.1 C): the plan items
     * the viewer may read that use $photoId. [] when the Planner is not
     * shipped, and when it fails: the panel never depends on it.
     */
    private function planUses(int $photoId): array
    {
        if ($photoId <= 0 || !$this->Imp->suite_shipped('planner')) {
            return [];
        }
        try {
            if (!isset($this->ImpPlan)) {
                $this->load_model('ImpPlan');
            }
            return array_values($this->ImpPlan->asset_uses_of_photo($photoId));
        } catch (\Throwable $e) {
            error_log('Controller_ImpAjax::planUses: ' . $e->getMessage());
            return [];
        }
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
        if (array_key_exists('Players', $_POST)) {
            $in['Players'] = $this->intList('Players');
        }
        if (array_key_exists('AlbumId', $_POST)) {
            $in['AlbumId'] = $this->intPost('AlbumId');
        }
        $this->ok($this->Imp->photo_update($photoId, $in));
        $this->jsonOut(['status' => 0, 'photo_id' => $photoId]);
    }

    // -----------------------------------------------------------------------
    // bulk — the library's Select mode. Each photo goes through the same lib
    // call, with the same permission checks, as the one-photo action.
    // -----------------------------------------------------------------------
    public function bulk($p = null)
    {
        $this->requireLogin();
        $op = $this->strPost('op');
        if (!in_array($op, ['tags', 'album', 'share', 'remove'], true)) {
            $this->jsonOut(['status' => 1, 'error' => 'Unknown action.']);
        }
        $tags = $op === 'tags' ? $this->postedTags() : [];
        if ($op === 'tags' && $tags === []) {
            $this->jsonOut(['status' => 1, 'error' => 'Add at least one tag.']);
        }
        $this->each('photo_ids', fn (int $id): array => match ($op) {
            'tags'   => $this->Imp->photo_update($id, ['AddTags' => $tags]),
            'album'  => $this->Imp->photo_update($id, ['AlbumId' => $this->intPost('AlbumId')]),
            'share'  => $this->Imp->share_request($id),
            'remove' => $this->Imp->takedown_direct($id, $this->strPost('reason'), $this->strPost('note')),
        });
    }

    /** Run $act on every id in $_POST[$key] (at most BULK_MAX) and answer {done, failed}. */
    private function each(string $key, callable $act): void
    {
        $ids = array_values(array_unique($this->intList($key)));
        if ($ids === [] || count($ids) > self::BULK_MAX) {
            $this->jsonOut(['status' => 1, 'error' => $ids === [] ? 'Pick at least one.' : 'Pick ' . self::BULK_MAX . ' or fewer at a time.']);
        }
        $done = [];
        $failed = [];
        foreach ($ids as $id) {
            $r = $act($id);
            if ((int) ($r['Status'] ?? 1) === 0) {
                $done[] = $id;
            } else {
                $error = (int) ($r['Status'] ?? 1) === 3 && in_array($r['Error'] ?? '', ['', 'Not permitted.'], true)
                    ? "You can't change this one." : (string) ($r['Error'] ?? 'The request failed.');
                $failed[] = ['id' => $id, 'error' => $error];
            }
        }
        $this->jsonOut(['status' => 0, 'done' => $done, 'failed' => $failed]);
    }

    // -----------------------------------------------------------------------
    // Albums
    // -----------------------------------------------------------------------
    public function albums($p = null)
    {
        $scope = $this->requireScope($this->requireLogin(), 'library');
        $r = $this->ok($this->Imp->album_visible((int) $scope['kingdom_id'], (int) $scope['park_id'], $this->intPost('event')));
        $this->jsonOut(['status' => 0, 'albums' => array_map(fn (array $a): array => $a
            + ['Cover' => $this->fileUrl((int) $a['CoverId'], 'thumb')], $r['Albums'])]);
    }

    public function albumchoices($p = null)
    {
        $scope = $this->requireScope($this->requireLogin(), 'library');
        $r = $this->ok($this->Imp->album_choices((int) $scope['kingdom_id'], (int) $scope['park_id']));
        $this->jsonOut(['status' => 0, 'events' => $r['Events'], 'albums' => $r['Albums']]);
    }

    public function albumensure($p = null)
    {
        $scope = $this->requireScope($this->requireLogin(), 'library');
        $r = $this->ok($this->Imp->album_ensure((int) $scope['kingdom_id'], (int) $scope['park_id'], [
            'EventId'  => $this->intPost('event_id'),
            'DetailId' => $this->intPost('detail_id'),
            'Name'     => $this->strPost('name'),
        ]));
        $this->jsonOut(['status' => 0, 'album_id' => (int) $r['AlbumId'], 'name' => (string) $r['Name']]);
    }

    public function albumrename($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->Imp->album_rename($this->intPost('album_id'), $this->strPost('name')));
        $this->jsonOut(['status' => 0, 'album_id' => (int) $r['AlbumId'], 'name' => (string) $r['Name']]);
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

    /** Approve several requests at once (rejecting stays one at a time: it needs a reason). */
    public function shareapprove($p = null)
    {
        $this->requireLogin();
        $this->each('share_ids', fn (int $id): array => $this->Imp->share_decide($id, true, ''));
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
        // The viewer has now seen the outcomes: the hub stops calling them news.
        $this->Imp->suite_reports_seen();
        $this->jsonOut(['status' => 0, 'reports' => $r['Reports']]);
    }

    // -----------------------------------------------------------------------
    // Queues (managers) — the same data the queues page renders, for refresh
    // -----------------------------------------------------------------------
    public function queue($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'review');
        $k = (int) $scope['kingdom_id'];
        $pk = (int) $scope['park_id'];
        $shares = null;
        if ($pk === 0 && !empty($scope['enabled'])) {
            $shares = $this->ok($this->Imp->share_queue($k))['Shares'];
        }
        $takedowns = $this->ok($this->Imp->takedown_queue($k, $pk))['Takedowns'];
        $donations = $this->ok($this->Imp->donation_queue($k, $pk))['Donations'];
        $this->jsonOut(['status' => 0, 'shares' => $shares, 'takedowns' => $takedowns, 'donations' => $donations]);
    }

    // -----------------------------------------------------------------------
    // Access (managers): members, grant, revoke, enable switch
    // -----------------------------------------------------------------------
    public function members($p = null)
    {
        $uid = $this->requireLogin();
        // On a disabled scope, ORK admins only (the access page hides the list there for anyone else).
        $scope = $this->requireScope($uid, 'membership');
        $this->jsonOut(['status' => 0, 'members' => $this->Imp->access_members((int) $scope['kingdom_id'], (int) $scope['park_id'])]);
    }

    public function grant($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'membership');
        $this->ok($this->Imp->access_grant((int) $scope['kingdom_id'], (int) $scope['park_id'], $this->intPost('mundane_id'), $this->strPost('role') ?: 'member'));
        $this->jsonOut(['status' => 0]);
    }

    /** Make a team member a lead, or a lead a member (officers; ImpAccess::setRole checks). */
    public function memberrole($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'membership');
        $this->ok($this->Imp->access_set_role((int) $scope['kingdom_id'], (int) $scope['park_id'], $this->intPost('mundane_id'), $this->strPost('role')));
        $this->jsonOut(['status' => 0]);
    }

    /** ORK admins: delete what a park left behind in the closed tools, while Marketing is off (ImpAccess checks). */
    public function clearpark($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'membership');
        $r = $this->ok($this->Imp->access_clear_park((int) $scope['park_id']));
        $this->jsonOut(['status' => 0, 'left' => (string) $r['Left']]);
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
    // Hub (home page) actions
    // -----------------------------------------------------------------------

    /** Mark a Planner item posted from the hub (the Overdue row's "Did this go out?"). */
    public function hubmarkposted($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid);
        $itemId = $this->intPost('item_id');
        $r = $this->ok($this->Imp->suite_mark_posted((int) $scope['kingdom_id'], (int) $scope['park_id'], $itemId));
        $this->jsonOut(['status' => 0, 'item_id' => $itemId, 'status_label' => (string) ($r['StatusLabel'] ?? '')]);
    }

    /** Dismiss a hub nudge for this person: the first-run checklist, or the My-reports news. */
    public function hubdismiss($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid);
        $what = $this->strPost('what');
        if (!in_array($what, ['checklist', 'reports'], true)) {
            $this->jsonOut(['status' => 1, 'error' => 'Unknown item to dismiss.']);
        }
        $this->ok($this->Imp->suite_dismiss((int) $scope['kingdom_id'], (int) $scope['park_id'], $what));
        $this->jsonOut(['status' => 0]);
    }

    /** A manager confirms the scope's member list (the Team page's review prompt). */
    public function teamreviewed($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'manage');
        $this->ok($this->Imp->suite_team_reviewed((int) $scope['kingdom_id'], (int) $scope['park_id']));
        $this->jsonOut(['status' => 0]);
    }

    // -----------------------------------------------------------------------
    // posts — saved posts of a scope (Imp/studio)
    // -----------------------------------------------------------------------
    public function posts($p = null)
    {
        $scope = $this->requireScope($this->requireLogin());
        $r = $this->ok($this->Imp->post_list((int) $scope['kingdom_id'], (int) $scope['park_id']));
        $this->jsonOut(['status' => 0, 'posts' => array_map(static fn (array $d): array => [
            'id'         => (int) $d['DesignId'],
            'name'       => (string) $d['Name'],
            'job'        => (string) $d['Job'],
            'size'       => (string) $d['Product'],
            'updated_at' => (string) $d['UpdatedAt'],
            'updated_by' => (string) $d['UpdatedBy'],
            'can_delete' => (bool) $d['Can']['Delete'],
            // For its card: the photo (its file answers only while the viewer may see it), else the words on a color.
            'photo'      => (int) ($d['Doc']['photos'][0]['id'] ?? 0),
            'color'      => preg_match('/^#[0-9a-f]{6}$/i', (string) ($d['Doc']['post']['fill']['c1'] ?? '')) ? (string) $d['Doc']['post']['fill']['c1'] : '',
        ], array_slice($r['Designs'], 0, 60))]);
    }

    public function postsave($p = null)
    {
        $scope = $this->requireScope($this->requireLogin());
        $r = $this->Imp->post_save((int) $scope['kingdom_id'], (int) $scope['park_id'], [
            'DesignId' => $this->intPost('design_id'),
            'Name'     => $this->strPost('name'),
            'Doc'      => $this->jsonPost('doc', [], 65535),
            'Rev'      => $this->intPost('rev'),
        ]);
        if (!empty($r['Conflict'])) {
            $this->jsonOut(['status' => 1, 'conflict' => true, 'rev' => (int) $r['Rev'], 'error' => (string) $r['Error']]);
        }
        $r = $this->ok($r);
        $this->jsonOut([
            'status'     => 0,
            'design_id'  => (int) $r['DesignId'],
            'rev'        => (int) $r['Rev'],
            'dropped'    => array_values(array_map('intval', (array) $r['Dropped'])),
            'updated_at' => (string) $r['UpdatedAt'],
        ]);
    }

    public function postcopy($p = null)
    {
        $scope = $this->requireScope($this->requireLogin());
        $r = $this->ok($this->Imp->post_duplicate($this->intPost('design_id'), (int) $scope['kingdom_id'], (int) $scope['park_id']));
        $this->jsonOut(['status' => 0, 'design_id' => (int) $r['DesignId']]);
    }

    public function postdelete($p = null)
    {
        $this->requireLogin();
        $this->ok($this->Imp->post_delete($this->intPost('design_id')));
        $this->jsonOut(['status' => 0]);
    }

    // -----------------------------------------------------------------------
    // help — render a module's guide for the Help sheet in the IMP header
    // POST: Doc (an ImpSuite::HELP_FILES key)
    // -----------------------------------------------------------------------
    public function help($p = null)
    {
        $this->requireLogin();

        // WHITELIST, not a path: suite_help_doc() only answers for a HELP_FILES
        // key whose file is readable; user input never reaches a filename.
        $key = $this->strPost('Doc');
        $doc = $this->Imp->suite_help_doc($key);
        if ($doc === null) {
            if (!$this->Imp->suite_help_known($key)) {
                $this->jsonOut(['status' => 1, 'error' => 'Unknown help topic.']);
            }
            // A known topic whose guide is not written yet opens the overview.
            $doc = $this->Imp->suite_help_doc('imp');
            if ($doc === null) {
                $this->jsonOut(['status' => 1, 'error' => 'Help document is missing.']);
            }
        }

        require_once DIR_SYSTEM . 'lib/Parsedown.php';
        $pd = new Parsedown();
        $pd->setSafeMode(true);
        $pd->setBreaksEnabled(false);

        $this->jsonOut([
            'status'  => 0,
            'html'    => $pd->text((string) file_get_contents(DIR_BASENAME . 'docs/' . $doc['file'])),
            'key'     => (string) $doc['key'],
            'title'   => (string) $doc['title'],
            'release' => (bool) $doc['release'],
        ]);
    }
}
