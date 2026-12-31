<?php

/**
 * Event Mode JSON endpoints: poll snapshot and prompt dismissal.
 * Skipped by the base controller's session-token redirect (class.Controller.php), so
 * a replaced session answers JSON status 5 here instead of a 302.
 */
class Controller_EventModeAjax extends Controller
{
    // GET EventModeAjax/snapshot/{event}/{detail}&rev={Rev}&rrev={RosterRev}
    // Contract: EventMode::GetSnapshot.
    public function snapshot($p = null)
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        if (!$this->session_token_owner_ok()) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $uid   = (int)$this->session->user_id;
        $token = (string)$this->session->token;
        session_write_close();

        $params   = explode('/', (string)($p ?? ''));
        $eventId  = (int)preg_replace('/[^0-9]/', '', $params[0] ?? '');
        $detailId = (int)preg_replace('/[^0-9]/', '', $params[1] ?? '');
        if ($eventId <= 0 || $detailId <= 0) {
            echo json_encode(['status' => 1, 'error' => 'Invalid parameters']);
            exit;
        }

        $this->load_model('EventMode');
        $snap = $this->EventMode->get_snapshot($eventId, $detailId, $uid, $token, self::rev_param('rev'), self::rev_param('rrev'));
        if ($snap['Result'] !== 'ok') {
            echo json_encode(['status' => 3, 'error' => 'Not available']);
            exit;
        }
        unset($snap['Result']);
        echo json_encode(['status' => 0] + $snap);
        exit;
    }

    /** A Rev/RosterRev query value: hex only, at most 40 chars ('' when absent). */
    private static function rev_param(string $name): string
    {
        $v = $_GET[$name] ?? '';
        return is_string($v) ? substr(preg_replace('/[^a-f0-9]/', '', $v), 0, 40) : '';
    }

    // POST EventModeAjax/dismiss  (Key = "{detailId}:{board day Y-m-d}")
    // Same-origin POST with X-Requested-With only (a cross-site form cannot set the
    // header). The key must name one of the viewer's current prompt candidates. Stored
    // in the PHP session under the viewer's uid; cleared on login and logout.
    public function dismiss($p = null)
    {
        header('Content-Type: application/json');
        if (!$this->session_token_owner_ok()) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            echo json_encode(['status' => 1, 'error' => 'This request must be a POST.']);
            exit;
        }
        if (!$this->same_origin($_SERVER) || trim((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === '') {
            echo json_encode(['status' => 3, 'error' => 'This request came from another site.']);
            exit;
        }
        $uid = (int)$this->session->user_id;
        $key = (string)($_POST['Key'] ?? '');
        $candidates = EventMode::IsValidPromptKey($key) ? $this->event_mode_prompt_candidates($uid) : null;
        if ($candidates === null || !EventMode::IsDismissableKey($key, $candidates, date('Y-m-d H:i'))) {
            echo json_encode(['status' => 1, 'error' => 'Invalid parameters']);
            exit;
        }
        $this->session->{EventMode::PROMPT_DISMISSED_KEY} = EventMode::StoreDismissed($this->session->{EventMode::PROMPT_DISMISSED_KEY}, $uid, $key);
        echo json_encode(['status' => 0]);
        exit;
    }

    // POST EventModeAjax/clear
    // "Clear saved event data": empty the viewer's dismissed-banner list and the prompt
    // memo so the banner can return. Same guards as dismiss (POST, same-origin, header).
    public function clear($p = null)
    {
        header('Content-Type: application/json');
        if (!$this->session_token_owner_ok()) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            echo json_encode(['status' => 1, 'error' => 'This request must be a POST.']);
            exit;
        }
        if (!$this->same_origin($_SERVER) || trim((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === '') {
            echo json_encode(['status' => 3, 'error' => 'This request came from another site.']);
            exit;
        }
        $this->clear_event_mode_prompt_state();
        echo json_encode(['status' => 0]);
        exit;
    }

    /**
     * Refuse a browser request that says it is cross-site (Sec-Fetch-Site) or whose
     * Origin host differs from Host. Same rule as ScrolleryAjax / Population Explorer.
     */
    private function same_origin(array $server): bool
    {
        if (strtolower(trim((string)($server['HTTP_SEC_FETCH_SITE'] ?? ''))) === 'cross-site') {
            return false;
        }
        $origin = trim((string)($server['HTTP_ORIGIN'] ?? ''));
        if ($origin === '') {
            return true;
        }
        $host = parse_url($origin, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        $port = parse_url($origin, PHP_URL_PORT);
        return strtolower($host . ($port ? ':' . $port : '')) === strtolower(trim((string)($server['HTTP_HOST'] ?? '')));
    }
}
