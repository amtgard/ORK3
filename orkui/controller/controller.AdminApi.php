<?php

/**
 * Controller_AdminApi - ORK-Admin-only backend for API v2 key management (F-22).
 *
 * Route=AdminApi/keys                    the key management page (template by F-23)
 * Route=AdminApi/keysajax/{action}[/{id}] JSON actions:
 *   reads      list, audit, ownersearch          (GET)
 *   mutations  stepup, issue, request, update, rotate, suspend, resume, revoke   (POST + X-CSRF-Token)
 *
 * Envelope: {status:0, ...payload} ok; {status:1, error, detail?, field?} refused or invalid;
 * {status:5, error} not logged in, not an ORK admin, bad CSRF token, or step-up needed
 * (error step_up_required / step_up_locked). Every response is Cache-Control: no-store.
 *
 * Step-up (password re-entry through Model_KeyPageSecurity, F-32 reuses it) is required
 * within the last 10 minutes before issue, request, rotate, and an update that adds scopes,
 * origins or IPs. Acting keys are only ever requested here (state 'pending'); the admin
 * never sees or sets their secret. Route arguments past the third segment arrive as one
 * string ("update/12"), so the action and id are split here.
 */
class Controller_AdminApi extends Controller
{
    private const MUTATIONS = ['stepup', 'issue', 'request', 'update', 'rotate', 'suspend', 'resume', 'revoke'];
    private const READS = ['list', 'audit', 'ownersearch'];
    private const STEP_UP_ACTIONS = ['issue', 'request', 'rotate'];

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('AdminApi');
        $this->load_model('KeyPageSecurity');
    }

    // -----------------------------------------------------------------------
    // Page
    // -----------------------------------------------------------------------

    public function keys($p = null)
    {
        if (!$this->require_login('AdminApi/keys')) {
            return;
        }
        $this->template = '../revised-frontend/AdminApi_keys.tpl';
        $this->data['page_title'] = 'API Keys';
        // The key pages load no third-party script (spec U18): the shell drops its tag-manager
        // and analytics blocks, and the CSP below refuses anything not served from this host.
        $this->data['suppress_third_party_scripts'] = true;
        if (!headers_sent()) {
            header('Cache-Control: no-store');
            header("Content-Security-Policy: frame-ancestors 'none'; connect-src 'self'");
        }
        if (!$this->is_admin()) {
            $this->data['KeysDenied'] = true;
            $this->data['Error'] = 'Only ORK admins can manage API keys.';
            return;
        }
        $this->data['KeysDenied'] = false;
        $this->data['KeyPageCsrf'] = $this->KeyPageSecurity->csrf_token();
        $this->data['KeyPageAjax'] = UIR . 'AdminApi/keysajax/';
    }

    /** Route=AdminApi/usage: usage dashboards and the needs-attention panel (H-06, H-07). */
    public function usage($p = null)
    {
        if (!$this->require_login('AdminApi/usage')) {
            return;
        }
        $this->template = '../revised-frontend/AdminApi_usage.tpl';
        $this->data['page_title'] = 'API Usage';
        $this->data['suppress_third_party_scripts'] = true;
        if (!headers_sent()) {
            header('Cache-Control: no-store');
            header("Content-Security-Policy: frame-ancestors 'none'; connect-src 'self'");
        }
        if (!$this->is_admin()) {
            $this->data['UsageDenied'] = true;
            $this->data['Error'] = 'Only ORK admins can view API usage.';
            return;
        }
        $this->data['UsageDenied'] = false;
        $this->data['UsageAjax'] = UIR . 'AdminApi/usageajax/';
        $this->data['UsageKeysUrl'] = UIR . 'AdminApi/keys';
    }

    /** Route=AdminApi/usageajax/{overview|key/{id}|attention}?days=1|7|30|90 (GET, admin only). */
    public function usageajax($p = null)
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($this->usage_dispatch((string)$p, strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')), $this->read_input()));
        exit;
    }

    /** The usageajax decision without exit(), for tests. Not routable (protected). */
    protected function usage_dispatch(string $path, string $verb, array $input): array
    {
        $uid = (isset($this->session->user_id)) ? (int)$this->session->user_id : 0;
        if ($uid <= 0) {
            return ['status' => 5, 'error' => 'Not logged in.'];
        }
        if (!$this->is_admin()) {
            return ['status' => 5, 'error' => 'Not authorized.'];
        }
        if ($verb !== 'GET') {
            return ['status' => 1, 'error' => 'method_not_allowed', 'detail' => 'usage reads need GET'];
        }
        $parts = explode('/', trim($path, '/'), 2);
        $action = strtolower($parts[0]);
        $days = (int)($input['days'] ?? 7);
        switch ($action) {
            case 'overview':
                return ['status' => 0] + $this->AdminApi->usage_overview($days);
            case 'key':
                $id = (int)($parts[1] ?? ($input['id'] ?? 0));
                $r = $id > 0 ? $this->AdminApi->usage_key_detail($id, $days) : null;
                return $r === null ? ['status' => 1, 'error' => 'not_found', 'detail' => 'No such key.'] : ['status' => 0] + $r;
            case 'attention':
                return ['status' => 0, 'items' => $this->AdminApi->attention_items()];
        }
        return ['status' => 1, 'error' => 'unknown_action'];
    }

    // -----------------------------------------------------------------------
    // JSON actions
    // -----------------------------------------------------------------------

    public function keysajax($p = null)
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        $out = $this->dispatch(
            (string)$p,
            strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $this->read_input(),
            $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null
        );
        echo json_encode($out);
        exit;
    }

    /**
     * The whole request decision, with no I/O of its own beyond the models, so it can be
     * tested without exit(). Not routable (protected).
     *
     * @param string $path "action" or "action/id" as the router hands it over
     * @param array $input POST fields or JSON body, merged over the query string for reads
     * @return array the JSON envelope
     */
    protected function dispatch(string $path, string $verb, array $input, $csrf): array
    {
        $uid = (isset($this->session->user_id)) ? (int)$this->session->user_id : 0;
        if ($uid <= 0) {
            return ['status' => 5, 'error' => 'Not logged in.'];
        }
        if (!$this->is_admin()) {
            return ['status' => 5, 'error' => 'Not authorized.'];
        }

        $parts = explode('/', trim($path, '/'), 2);
        $action = strtolower($parts[0]);
        $id = (int)($parts[1] ?? ($input['id'] ?? 0));
        $isMutation = in_array($action, self::MUTATIONS, true);
        if (!$isMutation && !in_array($action, self::READS, true)) {
            return ['status' => 1, 'error' => 'unknown_action'];
        }
        if ($isMutation && $verb !== 'POST') {
            return ['status' => 1, 'error' => 'method_not_allowed', 'detail' => $action . ' needs POST'];
        }
        if (!$isMutation && $verb !== 'GET') {
            return ['status' => 1, 'error' => 'method_not_allowed', 'detail' => $action . ' needs GET'];
        }
        if ($isMutation && !$this->KeyPageSecurity->csrf_valid($csrf)) {
            return ['status' => 5, 'csrf' => true, 'error' => 'csrf_invalid', 'detail' => 'Your security token expired. Reload the page and try again.'];
        }

        if ($action === 'stepup') {
            return $this->act_stepup($uid, $input);
        }
        if ($isMutation) {
            $gate = $this->step_up_gate($action, $id, $input);
            if ($gate !== null) {
                return $gate;
            }
        }

        switch ($action) {
            case 'list':
                return $this->act_list($input);
            case 'audit':
                return $this->act_audit($id, $input);
            case 'ownersearch':
                return $this->act_ownersearch($uid, $input);
            case 'issue':
                return $this->act_issue($uid, $input);
            case 'request':
                return $this->act_request($uid, $input);
            case 'update':
                return $this->act_update($uid, $id, $input);
            case 'rotate':
                return $this->act_rotate($uid, $id, $input);
            case 'suspend':
            case 'resume':
            case 'revoke':
                return $this->act_status($uid, $id, $action, $input);
        }
        return ['status' => 1, 'error' => 'unknown_action'];
    }

    // ---- gate helpers -------------------------------------------------------

    private function is_admin(): bool
    {
        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        return $uid > 0 && $this->Authorization->has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    /** @return array|null an error envelope, or null when the action may go ahead */
    private function step_up_gate(string $action, int $id, array $input): ?array
    {
        $needs = in_array($action, self::STEP_UP_ACTIONS, true);
        if ($action === 'update' && $id > 0) {
            $needs = $this->AdminApi->update_widens($id, $this->AdminApi->shape_changes($input));
        }
        if ($needs && !$this->KeyPageSecurity->step_up_fresh(10)) {
            return ['status' => 5, 'error' => 'step_up_required', 'detail' => 'Re-enter your password to continue.'];
        }
        return null;
    }

    private function fail(array $r): array
    {
        $out = ['status' => 1, 'error' => (string)($r['error'] ?? 'internal_error')];
        foreach (['detail', 'field'] as $k) {
            if (isset($r[$k]) && $r[$k] !== '') {
                $out[$k] = $r[$k];
            }
        }
        return $out;
    }

    // ---- actions ------------------------------------------------------------

    private function act_stepup(int $uid, array $input): array
    {
        if ($this->KeyPageSecurity->step_up_locked($uid)) {
            return ['status' => 5, 'error' => 'step_up_locked', 'detail' => 'Too many wrong passwords. Try again in 15 minutes.'];
        }
        $pw = is_string($input['password'] ?? null) ? $input['password'] : '';
        if ($pw === '' || !$this->KeyPageSecurity->step_up($uid, $pw)) {
            return ['status' => 1, 'error' => 'step_up_failed', 'detail' => 'That password is not right.'];
        }
        return ['status' => 0, 'fresh_minutes' => 10];
    }

    private function act_list(array $in): array
    {
        $filters = [];
        foreach (['status', 'owner_id', 'key_type', 'environment', 'q'] as $f) {
            if (isset($in[$f]) && is_scalar($in[$f]) && $in[$f] !== '') {
                $filters[$f] = (string)$in[$f];
            }
        }
        if (isset($in['acts_as_owner']) && $in['acts_as_owner'] !== '') {
            $filters['acts_as_owner'] = (bool)(int)$in['acts_as_owner'];
        }
        $limit = max(1, min(500, (int)($in['limit'] ?? 200)));
        $rows = $this->AdminApi->list_keys($filters, $limit, (int)($in['after_id'] ?? 0));
        return ['status' => 0, 'keys' => $rows];
    }

    private function act_audit(int $id, array $in): array
    {
        $filters = [];
        if ($id > 0 || (int)($in['key_id'] ?? 0) > 0) {
            $filters['key_id'] = $id > 0 ? $id : (int)$in['key_id'];
        }
        foreach (['event', 'from', 'to', 'request_id'] as $f) {
            if (isset($in[$f]) && is_string($in[$f]) && $in[$f] !== '') {
                $filters[$f] = $in[$f];
            }
        }
        if ((int)($in['actor_id'] ?? 0) > 0) {
            $filters['actor_id'] = (int)$in['actor_id'];
        }
        $limit = max(1, min(500, (int)($in['limit'] ?? 100)));
        $out = ['status' => 0, 'events' => $this->AdminApi->audit_events($filters, $limit, (int)($in['before_id'] ?? 0))];
        $out['usage'] = $this->AdminApi->usage_for_key((int)($filters['key_id'] ?? 0), (string)($filters['from'] ?? ''), (string)($filters['to'] ?? ''));
        return $out;
    }

    private function act_ownersearch(int $uid, array $in): array
    {
        $q = trim((string)($in['q'] ?? ''));
        if (strlen($q) < 2) {
            return ['status' => 0, 'results' => []];
        }
        return ['status' => 0, 'results' => $this->AdminApi->owner_search($q, $uid)];
    }

    private function act_issue(int $uid, array $in): array
    {
        if (!empty($in['acts_as_owner'])) {
            return ['status' => 1, 'error' => 'acts_as_owner_requires_request', 'field' => 'acts_as_owner',
                'detail' => 'Acting keys are created with request, and the owner confirms them.'];
        }
        $r = $this->AdminApi->issue($this->AdminApi->shape_spec($in), $uid);
        if (empty($r['ok'])) {
            return $this->fail($r);
        }
        // The key is shown once, here, to the admin who issued it.
        return ['status' => 0, 'key' => $r['key'], 'record' => $r['record']];
    }

    private function act_request(int $uid, array $in): array
    {
        $r = $this->AdminApi->request($this->AdminApi->shape_spec($in), $uid);
        return empty($r['ok']) ? $this->fail($r) : ['status' => 0, 'record' => $r['record']];
    }

    private function act_update(int $uid, int $id, array $in): array
    {
        if ($id <= 0) {
            return ['status' => 1, 'error' => 'validation_failed', 'field' => 'id', 'detail' => 'A key id is required.'];
        }
        $r = $this->AdminApi->update($id, $this->AdminApi->shape_changes($in), $uid);
        return empty($r['ok']) ? $this->fail($r) : ['status' => 0, 'record' => $r['record']];
    }

    private function act_rotate(int $uid, int $id, array $in): array
    {
        if ($id <= 0) {
            return ['status' => 1, 'error' => 'validation_failed', 'field' => 'id', 'detail' => 'A key id is required.'];
        }
        $grace = $in['grace_days'] ?? Model_AdminApi::DEFAULT_GRACE_DAYS;
        if (!is_numeric($grace) || (int)$grace != $grace || $grace < 0 || $grace > 30) {
            return ['status' => 1, 'error' => 'validation_failed', 'field' => 'grace_days', 'detail' => 'Grace is 0 to 30 days.'];
        }
        $r = $this->AdminApi->rotate($id, (int)$grace, $uid);
        if (empty($r['ok'])) {
            return $this->fail($r);
        }
        $out = ['status' => 0, 'record' => $r['record']];
        if (isset($r['key'])) {
            $out['key'] = $r['key'];
        }
        if (isset($r['previous'])) {
            $out['previous'] = $r['previous'];
        }
        return $out;
    }

    private function act_status(int $uid, int $id, string $action, array $in): array
    {
        if ($id <= 0) {
            return ['status' => 1, 'error' => 'validation_failed', 'field' => 'id', 'detail' => 'A key id is required.'];
        }
        $to = ['suspend' => 'suspended', 'resume' => 'active', 'revoke' => 'revoked'][$action];
        $reason = is_string($in['reason'] ?? null) ? trim($in['reason']) : '';
        if ($action === 'revoke' && $reason === '') {
            return ['status' => 1, 'error' => 'validation_failed', 'field' => 'reason', 'detail' => 'A reason is required to revoke a key.'];
        }
        $r = $this->AdminApi->set_status($id, $to, $reason, $uid);
        return empty($r['ok']) ? $this->fail($r) : ['status' => 0, 'record' => $r['record']];
    }

    // ---- input ---------------------------------------------------------------

    /** JSON body when sent as application/json, else POST fields; GET reads use the query string. */
    private function read_input(): array
    {
        $in = $_GET;
        unset($in['Route']);
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            $ct = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
            if (strpos($ct, 'application/json') !== false) {
                $j = json_decode((string)file_get_contents('php://input'), true);
                return is_array($j) ? $j : [];
            }
            return $_POST;
        }
        return $in;
    }

    // -----------------------------------------------------------------------
    // v1 usage and readiness dashboard (V-10)
    // -----------------------------------------------------------------------

    /** Route=AdminApi/v1: how much v1 is still used and where the Phase 7 numbers stand. Measures only. */
    public function v1($p = null)
    {
        if (!$this->require_login('AdminApi/v1')) {
            return;
        }
        $this->template = '../revised-frontend/AdminApi_v1.tpl';
        $this->data['page_title'] = 'API v1 Readiness';
        $this->data['suppress_third_party_scripts'] = true;
        if (!headers_sent()) {
            header('Cache-Control: no-store');
            header("Content-Security-Policy: frame-ancestors 'none'; connect-src 'self'");
        }
        if (!$this->is_admin()) {
            $this->data['V1Denied'] = true;
            $this->data['Error'] = 'Only ORK admins can view v1 usage.';
            return;
        }
        $this->data['V1Denied'] = false;
        $this->data['V1Ajax'] = UIR . 'AdminApi/v1ajax/';
        $this->data['V1KeysUrl'] = UIR . 'AdminApi/keys';
    }

    /** Route=AdminApi/v1ajax/readiness (GET, admin only). */
    public function v1ajax($p = null)
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($this->v1_dispatch((string)$p, strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'))));
        exit;
    }

    /** The v1ajax decision without exit(), for tests. Not routable (protected). */
    protected function v1_dispatch(string $path, string $verb): array
    {
        $uid = (isset($this->session->user_id)) ? (int)$this->session->user_id : 0;
        if ($uid <= 0) {
            return ['status' => 5, 'error' => 'Not logged in.'];
        }
        if (!$this->is_admin()) {
            return ['status' => 5, 'error' => 'Not authorized.'];
        }
        if ($verb !== 'GET') {
            return ['status' => 1, 'error' => 'method_not_allowed', 'detail' => 'v1 reads need GET'];
        }
        if (strtolower(trim($path, '/')) !== 'readiness') {
            return ['status' => 1, 'error' => 'unknown_action'];
        }
        return ['status' => 0] + $this->AdminApi->v1_dashboard();
    }
}
