<?php

/**
 * Event Mode JSON endpoints: poll snapshot and prompt dismissal.
 * Skipped by the base controller's session-token redirect (class.Controller.php), so
 * a replaced session answers JSON status 5 here instead of a 302.
 */
class Controller_EventModeAjax extends Controller
{
    /** user_id set and the session token still belongs to that user. */
    private function session_ok(): bool
    {
        if (!isset($this->session->user_id) || !isset($this->session->token)) {
            return false;
        }
        $owner = Ork3::$Lib->authorization->ValidateSessionByToken((string)$this->session->token);
        return $owner !== 0 && (int)$owner === (int)$this->session->user_id;
    }

    // GET EventModeAjax/snapshot/{event}/{detail}&rev={Rev}
    public function snapshot($p = null)
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        if (!$this->session_ok()) {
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
        $shared = $this->EventMode->get_shared($eventId, $detailId, $token);
        if (($shared['Result'] ?? '') !== 'ok') {
            echo json_encode(['status' => 3, 'error' => 'Not available']);
            exit;
        }
        unset($shared['Result']);
        $personal = $this->EventMode->get_personal($eventId, $detailId, $uid, $token, $shared);

        $rev = (string)($_GET['rev'] ?? '');
        if ($rev !== '' && $rev === (string)$shared['Rev']) {
            echo json_encode([
                'status' => 0, 'Full' => false, 'Rev' => $shared['Rev'],
                'Counts' => $shared['Counts'], 'Me' => $personal['Me'], 'Others' => $personal['Others'],
            ]);
        } else {
            echo json_encode([
                'status' => 0, 'Full' => true, 'Rev' => $shared['Rev'],
                'Payload' => $shared + $personal,
            ]);
        }
        exit;
    }

    // POST EventModeAjax/dismiss  (Key = "{detailId}:{Y-m-d}")
    public function dismiss($p = null)
    {
        header('Content-Type: application/json');
        if (!$this->session_ok()) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $key = (string)($_POST['Key'] ?? '');
        if (!EventMode::IsValidPromptKey($key)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid parameters']);
            exit;
        }
        $list = $this->session->{EventMode::PROMPT_DISMISSED_KEY} ?? [];
        $this->session->{EventMode::PROMPT_DISMISSED_KEY} = EventMode::AddDismissedKey(is_array($list) ? $list : [], $key);
        echo json_encode(['status' => 0]);
        exit;
    }
}
