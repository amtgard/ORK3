<?php

/**
 * Controller_ApiKeyOwner - the page where a player confirms, declines or revokes the
 * "acts as owner" API keys an ORK admin requested for them (F-32).
 *
 * Route=ApiKeyOwner                          the page (any logged-in player)
 * Route=ApiKeyOwner/ajax/{action}[/{id}]
 *   list                                     (GET)
 *   confirm  (password), decline (reason?), revoke   (POST + X-CSRF-Token)
 *
 * Envelope: {status:0, ...} ok; {status:1, error, detail?} refused; {status:5, error} not
 * logged in, bad CSRF token or step-up failure. The HTTP code follows the error (404 for a
 * key that is not the viewer's). Every response is Cache-Control: no-store. The key secret
 * leaves only in the confirm response, once, to the owner. Step-up is the shared
 * Model_KeyPageSecurity (bound to the player, 5 failures per 15 minutes); confirm needs the
 * password in the same request, so no earlier step-up can be reused.
 */
class Controller_ApiKeyOwner extends Controller
{
    private const MUTATIONS = ['confirm', 'decline', 'revoke'];
    private const READS = ['list'];
    private const HTTP = [
        'not_found' => 404, 'forbidden' => 403, 'owner_restricted' => 403, 'conflict' => 409,
        'validation_failed' => 422, 'method_not_allowed' => 405, 'unknown_action' => 404,
        'csrf_invalid' => 403, 'step_up_failed' => 403, 'step_up_locked' => 429, 'internal_error' => 500,
        'pepper_unavailable' => 503,
    ];

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('ApiKeyOwner');
        $this->load_model('KeyPageSecurity');
    }

    public function index($p = null)
    {
        if (!$this->require_login('ApiKeyOwner')) {
            return;
        }
        $this->template = '../revised-frontend/ApiKeyOwner_index.tpl';
        $this->data['page_title'] = 'My acting API keys';
        // No third-party script (spec U18): the shell drops its tag-manager and analytics blocks.
        $this->data['suppress_third_party_scripts'] = true;
        if (!headers_sent()) {
            header('Cache-Control: no-store');
            header("Content-Security-Policy: frame-ancestors 'none'; connect-src 'self'");
        }
        $uid = (int)$this->session->user_id;
        $this->data['KeyPageCsrf'] = $this->KeyPageSecurity->csrf_token();
        $this->data['KeyPageAjax'] = UIR . 'ApiKeyOwner/ajax/';
        $this->data['OwnerKeys'] = $this->ApiKeyOwner->list_for_owner($uid);
    }

    public function ajax($p = null)
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        $out = $this->dispatch(
            (string)$p,
            strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $this->read_input(),
            $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null
        );
        $code = (int)($out['http'] ?? 200);
        unset($out['http']);
        if (!headers_sent() && $code !== 200) {
            http_response_code($code);
        }
        echo json_encode($out);
        exit;
    }

    /** The whole request decision, without exit(), so tests can drive it. Not routable (protected). */
    protected function dispatch(string $path, string $verb, array $input, $csrf): array
    {
        $uid = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        if ($uid <= 0) {
            return ['status' => 5, 'error' => 'Not logged in.', 'http' => 401];
        }
        $parts = explode('/', trim($path, '/'), 2);
        $action = strtolower($parts[0]);
        $id = (int)($parts[1] ?? ($input['id'] ?? 0));
        $isMutation = in_array($action, self::MUTATIONS, true);
        if (!$isMutation && !in_array($action, self::READS, true)) {
            return $this->err(1, 'unknown_action');
        }
        if ($isMutation && $verb !== 'POST') {
            return $this->err(1, 'method_not_allowed', $action . ' needs POST');
        }
        if (!$isMutation && $verb !== 'GET') {
            return $this->err(1, 'method_not_allowed', $action . ' needs GET');
        }
        if ($isMutation && !$this->KeyPageSecurity->csrf_valid($csrf)) {
            $o = $this->err(5, 'csrf_invalid', 'Your security token expired. Reload the page and try again.');
            $o['csrf'] = true;
            return $o;
        }
        if ($action === 'list') {
            return ['status' => 0, 'keys' => $this->ApiKeyOwner->list_for_owner($uid)];
        }
        if ($id <= 0 || !$this->ApiKeyOwner->owns($id, $uid)) {
            return $this->err(1, 'not_found', 'No such key.');   // before any password check or write
        }
        switch ($action) {
            case 'confirm':
                return $this->act_confirm($uid, $id, $input);
            case 'decline':
                $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
                return $this->result($this->ApiKeyOwner->decline($id, $uid, $reason));
            case 'revoke':
                return $this->result($this->ApiKeyOwner->revoke($id, $uid));
        }
        return $this->err(1, 'unknown_action');
    }

    private function act_confirm(int $uid, int $id, array $input): array
    {
        if ($this->KeyPageSecurity->step_up_locked($uid)) {
            return $this->err(5, 'step_up_locked', 'Too many wrong passwords. Try again in 15 minutes.');
        }
        $pw = is_string($input['password'] ?? null) ? $input['password'] : '';
        if ($pw === '' || !$this->KeyPageSecurity->step_up($uid, $pw)) {
            return $this->err(1, 'step_up_failed', 'That password is not right.');
        }
        $r = $this->ApiKeyOwner->confirm($id, $uid);
        if (empty($r['ok'])) {
            return $this->result($r);
        }
        // The key is shown once, here, to the owner only.
        return ['status' => 0, 'key' => $r['key'], 'record' => $r['record']];
    }

    private function result(array $r): array
    {
        if (empty($r['ok'])) {
            return $this->err(1, (string)($r['error'] ?? 'internal_error'), (string)($r['detail'] ?? ''));
        }
        return ['status' => 0, 'record' => $r['record'] ?? null];
    }

    private function err(int $status, string $error, string $detail = ''): array
    {
        $o = ['status' => $status, 'error' => $error, 'http' => self::HTTP[$error] ?? 400];
        if ($detail !== '') {
            $o['detail'] = $detail;
        }
        return $o;
    }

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
}
