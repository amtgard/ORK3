<?php

/**
 * Player-facing digital waiver flows: sign (from profile, self-registration or a
 * per-player QR link), the post-sign landing page, the poll/attest endpoints and
 * the provider webhook. All business logic lives in the Waiver domain class
 * (reached through Model_Waiver); this controller only routes and renders.
 */
class Controller_Waiver extends Controller
{
    public function __construct($call = null, $method = null)
    {
        parent::__construct($call, $method);
        $this->data['page_title'] = 'Sign Your Waiver';
        $this->load_model('Waiver');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function noCacheHeaders(): void
    {
        if (!headers_sent()) {
            header('Cache-Control: no-store');
            header('Referrer-Policy: no-referrer');
        }
    }

    /**
     * The player acting on this request. A valid QR sign token wins over the
     * logged-in user; a token that no longer verifies is dropped.
     *
     * @return array{MundaneId:int, ViaToken:bool}|null
     */
    private function resolvePlayer(): ?array
    {
        $tok = (string)($this->session->waiver_token ?? '');
        if ($tok !== '') {
            $t = $this->Waiver->verify_sign_token($tok);
            if ($t !== null) {
                return ['MundaneId' => (int)$t['MundaneId'], 'ViaToken' => true];
            }
            unset($this->session->waiver_token);
        }
        $uid = (int)($this->session->user_id ?? 0);
        if ($uid > 0) {
            return ['MundaneId' => $uid, 'ViaToken' => false];
        }
        return null;
    }

    private function jsonOut(array $payload): void
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($payload);
        exit;
    }

    private function profileUrl(int $mid): string
    {
        return UIR . 'Player/profile/' . $mid;
    }

    private function attestCsrf(): string
    {
        $t = (string)($this->session->waiver_attest_csrf ?? '');
        if ($t === '') {
            $t = bin2hex(random_bytes(16));
            $this->session->waiver_attest_csrf = $t;
        }
        return $t;
    }

    // ------------------------------------------------------------------
    // Routes
    // ------------------------------------------------------------------

    /** Route: Waiver/sign (optional &first=1 right after self-registration) */
    public function sign($p = null)
    {
        $this->noCacheHeaders();
        $player = $this->resolvePlayer();
        if ($player === null) {
            header('Location: ' . UIR . 'Login/login/Waiver/sign');
            exit;
        }
        $mid = $player['MundaneId'];
        $first = !empty($_GET['first']);
        $via = $player['ViaToken'] ? 'qr_player' : ($first ? 'selfreg' : 'profile');

        $this->template = '../revised-frontend/Waiver_sign.tpl';
        $this->data['Sign'] = $this->Waiver->begin_signing($mid, $via);
        $this->data['Status'] = $this->Waiver->status_for($mid);
        $this->data['First'] = $first;
        $this->data['StatusMode'] = false;
        $this->data['ProfileUrl'] = $this->profileUrl($mid);
        $this->data['CheckUrl'] = UIR . 'Waiver/check';
        $this->data['AttestUrl'] = UIR . 'Waiver/attest';
        $this->data['AttestCsrf'] = $this->attestCsrf();
        $this->data['Flash'] = (string)($this->session->waiver_flash ?? '');
        unset($this->session->waiver_flash);
    }

    /** Route: Waiver/t/{token} — a per-player QR link. */
    public function t($p = null)
    {
        $this->noCacheHeaders();
        $token = $this->Waiver->clean_token((string)($p ?? ''));
        if ($token !== '' && $this->Waiver->verify_sign_token($token) !== null) {
            $this->session->waiver_token = $token;
            header('Location: ' . UIR . 'Waiver/sign');
            exit;
        }
        $this->template = '../revised-frontend/Waiver_sign.tpl';
        $this->data['Sign'] = [
            'Status' => 1,
            'Error' => 'This waiver code has expired. Ask an officer for a new one, or sign in and sign from your profile.',
        ];
        $this->data['Status'] = null;
        $this->data['First'] = false;
        $this->data['StatusMode'] = false;
        $this->data['ProfileUrl'] = UIR;
        $this->data['CheckUrl'] = '';
        $this->data['AttestUrl'] = '';
        $this->data['AttestCsrf'] = '';
        $this->data['Flash'] = '';
    }

    /** Route: Waiver/check (POST) — poll the provider for a pending signature. */
    public function check($p = null)
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->jsonOut(['status' => 1, 'error' => 'POST required']);
        }
        $player = $this->resolvePlayer();
        if ($player === null) {
            $this->jsonOut(['status' => 5, 'error' => 'Not signed in']);
        }
        $r = $this->Waiver->check_pending($player['MundaneId']);
        $this->jsonOut([
            'status' => 0,
            'state' => (string)($r['State'] ?? 'none'),
            'expires_on' => $r['ExpiresOn'] ?? null,
            'ingested' => (int)($r['Ingested'] ?? 0),
        ]);
    }

    /** Route: Waiver/attest (POST) — "I've submitted my waiver" for link mode. */
    public function attest($p = null)
    {
        $this->noCacheHeaders();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Location: ' . UIR . 'Waiver/sign');
            exit;
        }
        $player = $this->resolvePlayer();
        if ($player === null) {
            header('Location: ' . UIR . 'Login/login/Waiver/sign');
            exit;
        }
        $expected = (string)($this->session->waiver_attest_csrf ?? '');
        $given = (string)($_POST['csrf'] ?? '');
        if ($expected === '' || !hash_equals($expected, $given)) {
            $this->session->waiver_flash = 'Your session expired. Please try again.';
            header('Location: ' . UIR . 'Waiver/sign');
            exit;
        }
        $via = $player['ViaToken'] ? 'qr_player' : (!empty($_POST['first']) ? 'selfreg' : 'profile');
        $r = $this->Waiver->attest($player['MundaneId'], (int)($this->session->user_id ?? 0), $via);
        if (($r['Status'] ?? 1) == 0) {
            $this->session->waiver_flash = ($r['State'] ?? '') === 'active'
                ? 'Thanks! Your waiver is on file.'
                : 'Thanks! An officer will verify your waiver shortly.';
        } else {
            $this->session->waiver_flash = (string)($r['Error'] ?? 'Your waiver could not be recorded.');
        }
        header('Location: ' . UIR . 'Waiver/sign');
        exit;
    }

    /** Route: Waiver/done — the provider's return page. */
    public function done($p = null)
    {
        $this->noCacheHeaders();
        $player = $this->resolvePlayer();
        if ($player === null) {
            header('Location: ' . UIR . 'Login/login/Waiver/done');
            exit;
        }
        $mid = $player['MundaneId'];
        $this->Waiver->check_pending($mid);
        $this->template = '../revised-frontend/Waiver_sign.tpl';
        $this->data['Sign'] = null;
        $this->data['Status'] = $this->Waiver->status_for($mid);
        $this->data['First'] = false;
        $this->data['StatusMode'] = true;
        $this->data['ProfileUrl'] = $this->profileUrl($mid);
        $this->data['CheckUrl'] = UIR . 'Waiver/check';
        $this->data['AttestUrl'] = '';
        $this->data['AttestCsrf'] = '';
        $this->data['Flash'] = '';
    }

    /** Route: Waiver/start/{park|kingdom}/{id} — the static (printed) QR landing page. */
    public function start($p = null)
    {
        $this->noCacheHeaders();
        if (!preg_match('#^(park|kingdom)/(\d+)$#', trim((string)($p ?? '')), $m)) {
            header('Location: ' . UIR);
            exit;
        }
        $kind = $m[1];
        $id = (int)$m[2];
        $org = $this->orgFor($kind, $id);
        if ($org === null) {
            header('Location: ' . UIR);
            exit;
        }
        if ((int)($this->session->user_id ?? 0) > 0) {
            header('Location: ' . UIR . 'Waiver/sign');
            exit;
        }
        $this->template = '../revised-frontend/Waiver_start.tpl';
        $this->data['OrgName'] = $org['Name'];
        $this->data['KingdomName'] = $org['KingdomName'];
        $this->data['LoginUrl'] = UIR . 'Login/login/Waiver/sign';
    }

    /** Route: Waiver/webhook/{mode}/{kid}/{token} — provider callback; always 200 ok. */
    public function webhook($p = null)
    {
        try {
            if (preg_match('#^([a-z_]+)/(\d+)/([A-Za-z0-9._-]+)$#', trim((string)($p ?? '')), $m)) {
                $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
                $post = is_array($_POST) ? $_POST : [];
                $this->Waiver->handle_webhook($m[1], (int)$m[2], $m[3], $raw, $post);
            }
        } catch (Throwable $e) {
            // The provider must never see an error, and nothing here is worth leaking.
        }
        while (ob_get_level()) {
            ob_end_clean();
        }
        http_response_code(200);
        header('Content-Type: text/plain');
        echo 'ok';
        exit;
    }

    /**
     * @return array{Name:string, KingdomName:string}|null
     */
    private function orgFor(string $kind, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        if ($kind === 'park') {
            $this->load_model('Park');
            $info = $this->Park->get_park_info($id);
            if (!is_array($info) || empty($info['ParkInfo']['ParkName'])) {
                return null;
            }
            return [
                'Name' => (string)$info['ParkInfo']['ParkName'],
                'KingdomName' => (string)($info['KingdomInfo']['KingdomName'] ?? ''),
            ];
        }
        $this->load_model('Kingdom');
        $info = $this->Kingdom->get_kingdom_info($id);
        if (!is_array($info) || empty($info['KingdomInfo']['KingdomName'])) {
            return null;
        }
        $n = (string)$info['KingdomInfo']['KingdomName'];
        return ['Name' => $n, 'KingdomName' => $n];
    }
}
