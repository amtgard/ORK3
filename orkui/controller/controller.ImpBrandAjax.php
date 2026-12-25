<?php

require_once __DIR__ . '/imp_ajax.php';

/**
 * Controller_ImpBrandAjax — JSON actions for Brand Guidelines (IMP suite module 'brand').
 *
 * Envelope (ImpAjaxBase): {status:0, ...} on success; {status:1, error}
 * invalid input; {status:3, error} denied; {status:5, error:'Not logged in.'}.
 *
 * Every action is POST, needs login and the session token (Model_Imp::
 * csrf_token()) in the X-CSRF-Token header (none is exempt), and takes
 * `scope` ('a' | 'k{id}' | 'p{id}'). `get` needs a role at the scope ('view');
 * the rest need a manager ('manage'), so a member gets {status:3} before the
 * lib is reached; the lib checks again.
 *
 * Actions:
 *   get         scope, etag?                         -> {brand}; etag current: {changed:false, etag};
 *                                                       etag stale: {changed:true, brand}
 *   save        scope, element, value                -> {saved, brand, own}
 *               value: plain text for short_name, font_title, font_body, font_note, website;
 *               a JSON string for the rest ('null' clears fill)
 *   reset       scope, element                       -> {saved, brand, own}
 *   markupload  multipart: scope, mark (file), mark_id (0 new, -1 ORK heraldry), version,
 *               Name, Kind, Internal, attest ('1')    -> {mark_id, file_id, brand, own}
 *   marksave    scope, mark_id, fields (JSON object of Name, Kind, ClearSpace, MinPx, MinIn,
 *               Blazon, Internal)                    -> {brand, own}
 *   markremove  scope, mark_id, version?             -> {brand, own}
 *   public      scope, on, listed                    -> {public:{on, listed, url}, brand, own}
 *   log         scope, limit?                        -> {entries:[{at, persona, element, summary, before, after}]}
 *
 * After every write the action re-reads the member brand and the scope's own
 * values and returns both, so the page re-renders from one source.
 */
class Controller_ImpBrandAjax extends Controller
{
    use ImpAjaxBase;

    /** Elements whose value is posted as plain text; every other element posts JSON. */
    private const TEXT_ELEMENTS = ['short_name', 'font_title', 'font_body', 'font_note', 'website'];

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Imp');
        $this->load_model('ImpBrand');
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

    /** The re-read after a write: the member brand and the own values. */
    private function reread(array $scope): array
    {
        [$k, $p] = $this->kp($scope);
        $brand = $this->ok($this->ImpBrand->brand_resolve($k, $p, 'member'));
        $own = $this->ok($this->ImpBrand->brand_own($k, $p));
        return ['brand' => $brand['Brand'], 'own' => $own['Own']];
    }

    /** @return mixed the posted value for $element */
    private function postedValue(string $element)
    {
        if (in_array($element, self::TEXT_ELEMENTS, true)) {
            return $this->strPost('value');
        }
        if (($_POST['value'] ?? null) === 'null') {
            return null;
        }
        return $this->jsonPost('value', [], 20000);
    }

    // -----------------------------------------------------------------------
    // get — the member brand, or "unchanged" for a current etag
    // -----------------------------------------------------------------------
    public function get($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'view');
        [$k, $pk] = $this->kp($scope);
        $brand = $this->ok($this->ImpBrand->brand_resolve($k, $pk, 'member'))['Brand'];
        $etag = $this->strPost('etag');
        if ($etag === '') {
            $this->jsonOut(['status' => 0, 'brand' => $brand]);
        }
        if ($etag === (string) ($brand['etag'] ?? '')) {
            $this->jsonOut(['status' => 0, 'changed' => false, 'etag' => $etag]);
        }
        $this->jsonOut(['status' => 0, 'changed' => true, 'brand' => $brand]);
    }

    // -----------------------------------------------------------------------
    // save / reset — one brand element
    // -----------------------------------------------------------------------
    public function save($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'manage');
        [$k, $pk] = $this->kp($scope);
        $element = $this->strPost('element');
        $r = $this->ok($this->ImpBrand->brand_save($k, $pk, $element, $this->postedValue($element)));
        $this->jsonOut(['status' => 0, 'saved' => (string) ($r['Summary'] ?? '')] + $this->reread($scope));
    }

    public function reset($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'manage');
        [$k, $pk] = $this->kp($scope);
        $r = $this->ok($this->ImpBrand->brand_reset($k, $pk, $this->strPost('element')));
        $this->jsonOut(['status' => 0, 'saved' => (string) ($r['Summary'] ?? '')] + $this->reread($scope));
    }

    // -----------------------------------------------------------------------
    // markupload — multipart: `mark` file + fields + scope
    // -----------------------------------------------------------------------
    public function markupload($p = null)
    {
        $uid = $this->requireLogin();
        $file = $_FILES['mark'] ?? null;
        // Over post_max_size PHP drops the whole body, scope included: say why first.
        if (!is_array($file) && empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $this->jsonOut(['status' => 1, 'error' => $this->ImpBrand->brand_mark_size_error()]);
        }
        $scope = $this->requireScope($uid, 'manage');

        $err = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_OK) : UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            $this->jsonOut(['status' => 1, 'error' => $this->ImpBrand->brand_mark_size_error()]);
        }
        if ($err !== UPLOAD_ERR_OK && $err !== UPLOAD_ERR_NO_FILE) {
            $this->jsonOut(['status' => 1, 'error' => 'The upload failed. Please try again.']);
        }
        if ($err === UPLOAD_ERR_NO_FILE || !is_array($file) || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            $this->jsonOut(['status' => 1, 'error' => 'Choose an image to upload.']);
        }

        [$k, $pk] = $this->kp($scope);
        $in = [
            'Name'     => $this->strPost('Name'),
            'Kind'     => isset($_POST['Kind']) ? $this->strPost('Kind') : 'logo',
            'Internal' => isset($_POST['Internal']) ? $this->strPost('Internal') : null,
            'Attest'   => $this->boolPost('attest'),
        ];
        $r = $this->ok($this->ImpBrand->brand_mark_upload(
            $k,
            $pk,
            $this->intPost('mark_id'),
            $this->strPost('version'),
            $in,
            (string) $file['tmp_name'],
            (string) ($file['type'] ?? '')
        ));
        $this->jsonOut([
            'status'  => 0,
            'mark_id' => (int) ($r['MarkId'] ?? 0),
            'file_id' => (int) ($r['FileId'] ?? 0),
        ] + $this->reread($scope));
    }

    // -----------------------------------------------------------------------
    // marksave / markremove
    // -----------------------------------------------------------------------
    public function marksave($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'manage');
        [$k, $pk] = $this->kp($scope);
        $this->ok($this->ImpBrand->brand_mark_save($k, $pk, $this->intPost('mark_id'), $this->jsonPost('fields', [], 5000)));
        $this->jsonOut(['status' => 0] + $this->reread($scope));
    }

    public function markremove($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'manage');
        [$k, $pk] = $this->kp($scope);
        $this->ok($this->ImpBrand->brand_mark_remove($k, $pk, $this->intPost('mark_id'), $this->strPost('version')));
        $this->jsonOut(['status' => 0] + $this->reread($scope));
    }

    // -----------------------------------------------------------------------
    // public — the public brand page switch
    // -----------------------------------------------------------------------
    public function public($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'manage');
        [$k, $pk] = $this->kp($scope);
        $r = $this->ok($this->ImpBrand->brand_set_public($k, $pk, $this->boolPost('on'), $this->boolPost('listed')));
        $this->jsonOut([
            'status' => 0,
            'public' => ['on' => (bool) $r['On'], 'listed' => (bool) $r['Listed'], 'url' => (string) $r['Url']],
        ] + $this->reread($scope));
    }

    // -----------------------------------------------------------------------
    // log — the change list, newest first
    // -----------------------------------------------------------------------
    public function log($p = null)
    {
        $uid = $this->requireLogin();
        $scope = $this->requireScope($uid, 'manage');
        [$k, $pk] = $this->kp($scope);
        $limit = $this->intPost('limit');
        $r = $this->ok($this->ImpBrand->brand_log($k, $pk, $limit > 0 ? $limit : 50));
        $this->jsonOut(['status' => 0, 'entries' => $r['Entries']]);
    }
}
