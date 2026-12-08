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
 *                   show_until, review_by, names_officers  -> {item_id, warnings}
 *   publish         item_id, audience                      -> {item}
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
 * Scheduled publishing (publish_at) is not in this wave: the lib publishes now.
 * Dates arrive as Y-m-d (Flatpickr's real value); '' clears.
 */
class Controller_ImpPressAjax extends Controller
{
    use ImpAjaxBase;

    private const PICK_PER = 48;

    private const MB = 1048576;

    private const E_GONE = 'This item is no longer available.';
    private const E_NO_FILE = 'Choose a file to upload.';
    private const E_UPLOAD = 'The upload failed. Please try again.';

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Imp');
        $this->load_model('ImpPress');
        $this->requireCsrf(strtolower((string) $this->method));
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
        $file = $_FILES['file'] ?? null;
        // Over post_max_size PHP drops the whole body: say why first.
        if (!is_array($file) && empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $this->jsonOut(['status' => 1, 'error' => $this->ImpPress->media_size_error()]);
        }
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
        $r = $this->ok($this->ImpPress->item_save_text($k, $pk, $this->intPost('item_id'), $this->strPost('type'), $in));
        $this->jsonOut(['status' => 0, 'item_id' => (int) $r['ItemId'], 'warnings' => array_values($r['Warnings'] ?? [])]);
    }

    // -----------------------------------------------------------------------
    // Lifecycle — the lib checks the role at the item's own scope
    // -----------------------------------------------------------------------
    public function publish($p = null)
    {
        $this->requireLogin();
        $this->itemOut($this->ImpPress->item_publish($this->intPost('item_id'), $this->strPost('audience')));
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
}
