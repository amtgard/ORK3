<?php

require_once __DIR__ . '/imp_ajax.php';

/**
 * Controller_ImpPressAjax — JSON actions for Press Kit & Downloads (IMP suite module 'press').
 *
 * Envelope (ImpAjaxBase): {status:0, ...} on success; {status:1, error}
 * invalid input; {status:3, error} denied; {status:5, error:'Not logged in.'}.
 * Top-level keys are lowercase; nested lib payloads pass through as returned.
 *
 * Every action is POST, needs login and the session token (Model_Imp::
 * csrf_token()) in the X-CSRF-Token header (none is exempt). Actions taking
 * `scope` ('a' | 'k{id}' | 'p{id}') need a role there with IMP on; the lib
 * checks again, and item actions (no scope) are checked by the lib against
 * the item's own scope. Payloads are presskit-design §7.2, first wave:
 *
 *   summary         scope                                  -> {kit, checklist, attention, public_url}
 *   list            scope                                  -> {items, inherited}
 *   item            scope, item_id                         -> {item}
 *   savecontact     scope, name, email, phone, reply       -> {contact, checklist}
 *   confirmcontact  scope                                  -> {contact}
 *   savetext        scope, item_id (0 = new), type, title, summary, body (JSON object),
 *                   show_until, review_by, names_officers, rev (the draft as loaded; a
 *                   stale one answers {status:1, conflict:true, rev}),
 *                   event_id, event_detail_id (a new release started from an event;
 *                   passed on as EventId/EventDetailId — the lib checks the scope)
 *                                                          -> {item_id, rev, warnings}
 *   publish         item_id, audience, publish_at ('Y-m-d H:i' or '': a manager schedules a
 *                   release or statement), tz (the browser's IANA zone the time is
 *                   in; the lib stores UTC, an unknown zone = the server's)
 *                                                          -> {item}
 *   requestpublic / unpublish / archive / restore / markreviewed
 *                   item_id                                -> {item}
 *   delete          item_id                                -> {}
 *   setmeta         item_id + any of title, summary, show_until, review_by, names_officers,
 *                   show_below, caption                    -> {item}
 *   upload          multipart file + scope, title, summary, audience, attest, show_until
 *                                                          -> {item_id, version, audience, notice}
 *   replace         multipart file + item_id, note, attest -> {item_id, version}
 *   deleteversion   item_id, version                       -> {freed_bytes}
 *   photopick       scope, q, page                         -> {photos:[{id, title, credit, credit_required,
 *                                                              thumb, press}], total, page, per}
 *   addphoto        scope, photo_id, caption, audience     -> {item_id, audience, notice}
 *   consent         photo_id, on                           -> {press:{Granted, Version, ChangedAt, CanSet, InKits}}
 *   setquota        scope, mb                              -> {quota_bytes} (the lib refuses non-admins)
 *
 * Second wave (S-SHOULD-1, -2, -4, -5, -6):
 *
 *   facts           scope (manage)                         -> {counts, lines, as_of, token}
 *   approvefacts    scope (manage), token                  -> {item_id, facts}
 *   hide            scope (manage), item_id, hidden        -> {hidden}
 *   events          scope                                  -> {events:[{id, name, date, place}]}
 *   publishdesign   multipart file (PDF) + scope, design_id, design_rev, photo_ids (JSON list),
 *                   item_id, title, summary, audience, note -> {item_id, version, url, edit_url,
 *                                                              audience, notice}
 *   designitems     scope, design_id                       -> {items:[{item_id, title, audience, version}]}
 *
 * Dates arrive as Y-m-d (Flatpickr's real value); '' clears.
 */
class Controller_ImpPressAjax extends Controller
{
    use ImpAjaxBase;

    /** Actions that skip the CSRF check: none (every action changes or reads team data). */
    public const CSRF_EXEMPT = [];

    private const PICK_PER = 48;

    /** How many upcoming events "Press release for an event" offers. */
    private const EVENTS_MAX = 10;

    private const MB = 1048576;

    private const E_GONE = 'This item is no longer available.';
    private const E_NO_FILE = 'Choose a file to upload.';
    private const E_UPLOAD = 'The upload failed. Please try again.';
    private const E_DESIGN_SAVE = 'Save the design first.';

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Imp');
        $this->load_model('ImpPress');
        $this->requireCsrf(strtolower((string) $this->method), self::CSRF_EXEMPT);
    }

    // -----------------------------------------------------------------------
    // Helpers (the rest come from ImpAjaxBase)
    // -----------------------------------------------------------------------

    /** The scope as [k, p]. */
    private function kp(array $scope): array
    {
        return [(int) $scope['kingdom_id'], (int) $scope['park_id']];
    }

    /** A lib envelope without its Status and Error. */
    private static function payload(array $r): array
    {
        unset($r['Status'], $r['Error']);
        return $r;
    }

    /**
     * The uploaded `file` of a multipart action, after ImpAjax::upload's
     * guards in the same order; answers status 1 and exits on any of them.
     */
    private function uploadedFile(): array
    {
        $this->bodyNotDropped();
        $file = $_FILES['file'] ?? null;
        $err = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_OK) : UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            $this->jsonOut(['status' => 1, 'error' => $this->ImpPress->media_size_error()]);
        }
        if ($err !== UPLOAD_ERR_OK && $err !== UPLOAD_ERR_NO_FILE) {
            $this->jsonOut(['status' => 1, 'error' => self::E_UPLOAD]);
        }
        if ($err === UPLOAD_ERR_NO_FILE || !is_array($file) || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            $this->jsonOut(['status' => 1, 'error' => self::E_NO_FILE]);
        }
        return ['tmp' => (string) $file['tmp_name'], 'name' => is_string($file['name'] ?? null) ? $file['name'] : ''];
    }

    /** Over post_max_size PHP drops the whole body: say why before reading any field. */
    private function bodyNotDropped(): void
    {
        if (!is_array($_FILES['file'] ?? null) && empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $this->jsonOut(['status' => 1, 'error' => $this->ImpPress->media_size_error()]);
        }
    }

    /** {item} from a lifecycle envelope. */
    private function itemOut(array $r): void
    {
        $r = $this->ok($r);
        $this->jsonOut(['status' => 0, 'item' => $r['Item'] ?? null]);
    }

    // -----------------------------------------------------------------------
    // summary / list / item — reads
    // -----------------------------------------------------------------------
    public function summary($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid);
        [$k, $pk] = $this->kp($scope);
        $kit = $this->ok($this->ImpPress->kit_get($k, $pk));
        $this->jsonOut([
            'status'     => 0,
            'kit'        => self::payload($kit),
            'checklist'  => $this->ImpPress->kit_checklist($k, $pk),
            'attention'  => $this->ImpPress->item_attention($k, $pk),
            'public_url' => $this->Imp->suite_public_url('ImpPress/kit/' . $scope['token']),
        ]);
    }

    public function list($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $r = $this->ok($this->ImpPress->item_team_list($k, $pk));
        $this->jsonOut(['status' => 0, 'items' => $r['Items'], 'inherited' => $r['Inherited']]);
    }

    public function item($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $item = $this->ImpPress->item_get($this->intPost('item_id'), $k, $pk);
        if ($item === null) {
            $this->jsonOut(['status' => 1, 'error' => self::E_GONE]);
        }
        $this->jsonOut(['status' => 0, 'item' => $item]);
    }

    // -----------------------------------------------------------------------
    // savecontact / confirmcontact / setquota — the kit row
    // -----------------------------------------------------------------------
    public function savecontact($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $r = $this->ok($this->ImpPress->kit_save_contact($k, $pk, [
            'Name'  => $this->strPost('name'),
            'Email' => $this->strPost('email'),
            'Phone' => $this->strPost('phone'),
            'Reply' => $this->strPost('reply'),
        ]));
        $this->jsonOut(['status' => 0, 'contact' => $r['Contact'], 'checklist' => $this->ImpPress->kit_checklist($k, $pk)]);
    }

    public function confirmcontact($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $r = $this->ok($this->ImpPress->kit_confirm_contact($k, $pk));
        $this->jsonOut(['status' => 0, 'contact' => $r['Contact']]);
    }

    public function setquota($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $mb = $this->intPost('mb');
        $r = $this->ok($this->ImpPress->kit_set_quota($k, $pk, $mb > 0 ? $mb * self::MB : 0));
        $this->jsonOut(['status' => 0, 'quota_bytes' => (int) $r['QuotaBytes']]);
    }

    // -----------------------------------------------------------------------
    // savetext — create or update a text draft
    // -----------------------------------------------------------------------
    public function savetext($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $in = [
            'Title'   => $this->strPost('title'),
            'Summary' => $this->strPost('summary'),
            'Body'    => $this->jsonPost('body', [], 200000),
        ];
        foreach (['show_until' => 'ShowUntil', 'review_by' => 'ReviewBy'] as $field => $key) {
            if (array_key_exists($field, $_POST)) {
                $in[$key] = $this->strPost($field);
            }
        }
        if (array_key_exists('names_officers', $_POST)) {
            $in['NamesOfficers'] = $this->boolPost('names_officers');
        }
        if (array_key_exists('audience', $_POST)) {
            $in['Audience'] = $this->strPost('audience');
        }
        foreach (['event_id' => 'EventId', 'event_detail_id' => 'EventDetailId'] as $field => $key) {
            if ($this->intPost($field) > 0) {
                $in[$key] = $this->intPost($field);
            }
        }
        if (array_key_exists('rev', $_POST)) {
            $in['Rev'] = $this->strPost('rev');
        }
        $r = $this->ImpPress->item_save_text($k, $pk, $this->intPost('item_id'), $this->strPost('type'), $in);
        if (!empty($r['Conflict'])) {
            $this->jsonOut(['status' => 1, 'conflict' => true, 'rev' => (string) $r['Rev'], 'error' => (string) $r['Error']]);
        }
        $r = $this->ok($r);
        $this->jsonOut(['status' => 0, 'item_id' => (int) $r['ItemId'], 'rev' => (string) $r['Rev'], 'warnings' => array_values($r['Warnings'] ?? [])]);
    }

    // -----------------------------------------------------------------------
    // Lifecycle — the lib checks the role at the item's own scope
    // -----------------------------------------------------------------------
    /**
     * publish_at ('Y-m-d H:i'): a manager's release or statement goes live then; '' publishes now.
     * tz: the browser's zone for that wall-clock time. It rides after the time
     * ('Y-m-d H:i Zone/Name'), the form ImpPress::publish reads it in through
     * the model's three arguments; the lib validates it and converts to UTC.
     */
    public function publish($p = null)
    {
        $this->requireLogin();
        $at = trim($this->strPost('publish_at'));
        $tz = trim($this->strPost('tz'));
        if ($at !== '' && $tz !== '' && preg_match('#^[A-Za-z][A-Za-z0-9_+\-/]{0,63}$#', $tz) === 1) {
            $at .= ' ' . $tz;
        }
        $this->itemOut($this->ImpPress->item_publish(
            $this->intPost('item_id'),
            $this->strPost('audience'),
            $at
        ));
    }

    public function requestpublic($p = null)
    {
        $this->requireLogin();
        $this->itemOut($this->ImpPress->item_request_public($this->intPost('item_id')));
    }

    public function unpublish($p = null)
    {
        $this->requireLogin();
        $this->itemOut($this->ImpPress->item_unpublish($this->intPost('item_id')));
    }

    public function archive($p = null)
    {
        $this->requireLogin();
        $this->itemOut($this->ImpPress->item_archive($this->intPost('item_id')));
    }

    public function restore($p = null)
    {
        $this->requireLogin();
        $this->itemOut($this->ImpPress->item_restore($this->intPost('item_id')));
    }

    public function markreviewed($p = null)
    {
        $this->requireLogin();
        $this->itemOut($this->ImpPress->item_mark_reviewed($this->intPost('item_id')));
    }

    public function delete($p = null)
    {
        $this->requireLogin();
        $this->ok($this->ImpPress->item_delete($this->intPost('item_id')));
        $this->jsonOut(['status' => 0]);
    }

    /** Only the fields that were posted change. */
    public function setmeta($p = null)
    {
        $this->requireLogin();
        $in = [];
        foreach (['title' => 'Title', 'summary' => 'Summary', 'show_until' => 'ShowUntil', 'review_by' => 'ReviewBy', 'caption' => 'Caption'] as $field => $key) {
            if (array_key_exists($field, $_POST)) {
                $in[$key] = $this->strPost($field);
            }
        }
        foreach (['names_officers' => 'NamesOfficers', 'show_below' => 'ShowBelow'] as $field => $key) {
            if (array_key_exists($field, $_POST)) {
                $in[$key] = $this->boolPost($field);
            }
        }
        $this->itemOut($this->ImpPress->item_set_meta($this->intPost('item_id'), $in));
    }

    // -----------------------------------------------------------------------
    // upload / replace / deleteversion — files
    // -----------------------------------------------------------------------
    public function upload($p = null)
    {
        $uid = $this->requireLogin();
        $file = $this->uploadedFile();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $in = [
            'Title'    => $this->strPost('title'),
            'Summary'  => $this->strPost('summary'),
            'Audience' => $this->strPost('audience') !== '' ? $this->strPost('audience') : 'team',
            'Attest'   => $this->boolPost('attest'),
        ];
        if (array_key_exists('show_until', $_POST)) {
            $in['ShowUntil'] = $this->strPost('show_until');
        }
        $r = $this->ok($this->ImpPress->item_create_file($k, $pk, $in, $file['tmp'], $file['name']));
        $this->jsonOut([
            'status'   => 0,
            'item_id'  => (int) $r['ItemId'],
            'version'  => (int) $r['Version'],
            'audience' => (string) $r['Audience'],
            'notice'   => (string) ($r['Notice'] ?? ''),
        ]);
    }

    public function replace($p = null)
    {
        $this->requireLogin();
        $file = $this->uploadedFile();
        $r = $this->ok($this->ImpPress->item_add_version(
            $this->intPost('item_id'),
            $this->strPost('note'),
            $this->boolPost('attest'),
            $file['tmp'],
            $file['name']
        ));
        $this->jsonOut(['status' => 0, 'item_id' => (int) $r['ItemId'], 'version' => (int) $r['Version']]);
    }

    public function deleteversion($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->ImpPress->item_delete_version($this->intPost('item_id'), $this->intPost('version')));
        $this->jsonOut(['status' => 0, 'freed_bytes' => (int) $r['FreedBytes']]);
    }

    // -----------------------------------------------------------------------
    // photopick / addphoto / consent — press photos linked from the library
    // -----------------------------------------------------------------------
    public function photopick($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $page = max(1, $this->intPost('page'));
        $r = $this->ok($this->Imp->photo_search($k, $pk, ['q' => $this->strPost('q')], $page, self::PICK_PER));
        $press = $this->ImpPress->consent_map(array_map(static fn (array $ph): int => (int) $ph['PhotoId'], $r['Photos']));
        $photos = array_map(fn (array $ph): array => [
            'id'              => (int) $ph['PhotoId'],
            'title'           => (string) $ph['Title'],
            'credit'          => (string) $ph['Credit'],
            'credit_required' => (bool) $ph['CreditRequired'],
            'thumb'           => UIR . 'Imp/file/' . (int) $ph['PhotoId'] . '.thumb',
            'press'           => (bool) ($press[(int) $ph['PhotoId']] ?? false),
        ], $r['Photos']);
        $this->jsonOut(['status' => 0, 'photos' => $photos, 'total' => (int) $r['Total'], 'page' => $page, 'per' => self::PICK_PER]);
    }

    public function addphoto($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $r = $this->ok($this->ImpPress->item_add_photo(
            $k,
            $pk,
            $this->intPost('photo_id'),
            $this->strPost('caption'),
            $this->strPost('audience') !== '' ? $this->strPost('audience') : 'team'
        ));
        $this->jsonOut([
            'status'   => 0,
            'item_id'  => (int) $r['ItemId'],
            'audience' => (string) $r['Audience'],
            'notice'   => (string) ($r['Notice'] ?? ''),
        ]);
    }

    /** The uploader grants or withdraws Press Use (the lib refuses anyone else). */
    public function consent($p = null)
    {
        $this->requireLogin();
        $photoId = $this->intPost('photo_id');
        $this->ok($this->ImpPress->consent_set($photoId, $this->boolPost('on')));
        $this->jsonOut(['status' => 0, 'press' => $this->ImpPress->consent_state($photoId)]);
    }

    // -----------------------------------------------------------------------
    // facts / approvefacts — live ORK numbers for the fact sheet (managers)
    // -----------------------------------------------------------------------
    public function facts($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid, 'manage'));
        $r = $this->ok($this->ImpPress->kit_ork_facts($k, $pk));
        $this->jsonOut([
            'status' => 0,
            'counts' => $r['Counts'],
            'lines'  => array_values($r['Lines']),
            'as_of'  => (string) $r['AsOf'],
            'token'  => (string) $r['Token'],
        ]);
    }

    public function approvefacts($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid, 'manage'));
        $r = $this->ok($this->ImpPress->item_approve_facts($k, $pk, trim($this->strPost('token'))));
        $this->jsonOut(['status' => 0, 'item_id' => (int) $r['ItemId'], 'facts' => $r['Facts']]);
    }

    // -----------------------------------------------------------------------
    // hide — an inherited item on this scope's public page (managers)
    // -----------------------------------------------------------------------
    public function hide($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid, 'manage'));
        $r = $this->ok($this->ImpPress->kit_hide($k, $pk, $this->intPost('item_id'), $this->boolPost('hidden')));
        $this->jsonOut(['status' => 0, 'hidden' => (bool) $r['Hidden']]);
    }

    // -----------------------------------------------------------------------
    // events — "Press release for an event" (shaped as Controller_Imp::studio)
    // -----------------------------------------------------------------------
    public function events($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid);
        [$k, $pk] = $this->kp($scope);
        $events = [];
        // Amtgard has no calendar of its own.
        if ($k > 0 || $pk > 0) {
            foreach ($this->Imp->events_upcoming($k, $pk, self::EVENTS_MAX) as $e) {
                $date = substr((string) ($e['NextDate'] ?? ''), 0, 10);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    continue;
                }
                $place = trim((string) ($e['AtParkName'] ?? ''));
                if ($place === '') {
                    $place = implode(', ', array_filter([trim((string) ($e['City'] ?? '')), trim((string) ($e['Province'] ?? ''))], 'strlen'));
                }
                $events[] = ['id' => (int) $e['EventId'], 'name' => (string) $e['Name'], 'date' => $date, 'place' => $place];
            }
        }
        $this->jsonOut(['status' => 0, 'events' => $events]);
    }

    // -----------------------------------------------------------------------
    // publishdesign / designitems — Print Studio's "Publish to Downloads"
    // -----------------------------------------------------------------------

    /**
     * A PDF of a saved design. design_rev is the revision the PDF was drawn
     * from; the lib refuses one that is not the stored revision, and a
     * missing one is refused here, with the same words.
     */
    public function publishdesign($p = null)
    {
        $uid = $this->requireLogin();
        $this->bodyNotDropped();
        $scope = $this->requireScope($uid);
        [$k, $pk] = $this->kp($scope);
        $designId = $this->intPost('design_id');
        $rev = $this->intPost('design_rev');
        if ($designId <= 0 || $rev <= 0) {
            $this->jsonOut(['status' => 1, 'error' => self::E_DESIGN_SAVE]);
        }
        $file = $this->uploadedFile();
        $in = [
            'ItemId'   => $this->intPost('item_id'),
            'Title'    => $this->strPost('title'),
            'Summary'  => $this->strPost('summary'),
            'Audience' => $this->strPost('audience') !== '' ? $this->strPost('audience') : 'team',
            'Note'     => $this->strPost('note'),
        ];
        $r = $this->ok($this->ImpPress->item_publish_from_design($k, $pk, $designId, $rev, $this->intList('photo_ids'), $in, $file['tmp']));
        $itemId = (int) $r['ItemId'];
        $this->jsonOut([
            'status'   => 0,
            'item_id'  => $itemId,
            'version'  => (int) $r['Version'],
            'url'      => UIR . (string) $r['Url'],
            'edit_url' => UIR . 'ImpPress/edit/' . $scope['token'] . '&item=' . $itemId,
            'audience' => (string) ($r['Audience'] ?? ''),
            'notice'   => (string) ($r['Notice'] ?? ''),
        ]);
    }

    public function designitems($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $items = array_map(static fn (array $i): array => [
            'item_id'  => (int) $i['ItemId'],
            'title'    => (string) $i['Title'],
            'audience' => (string) $i['Audience'],
            'version'  => (int) $i['CurrentVersion'],
        ], $this->ImpPress->item_design_items($k, $pk, $this->intPost('design_id')));
        $this->jsonOut(['status' => 0, 'items' => array_values($items)]);
    }
}
