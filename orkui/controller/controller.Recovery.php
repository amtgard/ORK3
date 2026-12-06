<?php

/**
 * Account Helper: the page a player reaches by scanning the recovery QR an
 * officer issued for them (Update Account > Account Helper). Public: it needs
 * no login, and a visitor who is signed in (say, on a shared phone) still sees
 * it. On success the phone is signed in as the recovered player, as SelfReg
 * does for a new one.
 *
 * Every rule lives in AccountRecovery (system/lib/ork3), reached through
 * Model_AccountRecovery. The token is the only credential, so it is reduced to
 * hex, moved from the QR URL into the session by an immediate redirect, never
 * rendered into the page, and the page is never cached or referred.
 */
class Controller_Recovery extends Controller
{
    public function __construct($call = null, $method = null)
    {
        parent::__construct($call, $method);
        $this->data['page_title'] = 'Account Recovery';
    }

    public function index($token = null)
    {
        header('Cache-Control: no-store, max-age=0');
        header('Referrer-Policy: no-referrer');

        // The QR link carries the code in the URL. Move it into the session and
        // redirect to the bare page before anything renders, so the analytics in
        // the layout never see a live code in location or history.
        if ($token !== null && (string) $token !== '') {
            $this->session->recovery_token = self::cleanToken($token);
            header('Location: ' . UIR . 'Recovery/index');
            exit;
        }

        $this->template = '../revised-frontend/Recovery_index.tpl';
        $this->load_model('AccountRecovery');
        $rules = $this->AccountRecovery->rules();
        $this->data['rules'] = $rules;
        $token = self::sessionToken($this->session);
        if ($token === '') {
            unset($this->session->recovery_token);
            $this->data['dead_code'] = $rules['Invalid'];
            return;
        }

        $code = $this->AccountRecovery->describe($token);
        if ((int) $code['Status'] !== 0) {
            unset($this->session->recovery_token);
            $this->data['dead_code'] = (string) ($code['Error'] ?? $rules['Invalid']);
            return;
        }

        $form = [
            'UserName' => (string) $code['UserName'],
            'Email'    => (string) $code['Email'],
        ];
        $fieldErrors = [];
        $formError = '';

        // Per-render form nonce (CSRF). The code is not in the URL any more, so
        // without this a page on another site could POST to this endpoint and set
        // the player's credentials while their code is live in the session.
        // It survives a reload or a second tab; only a POST uses it up.
        $expectedNonce = isset($this->session->recovery_nonce) ? (string) $this->session->recovery_nonce : '';
        $nonceOk = $expectedNonce !== ''
            && hash_equals($expectedNonce, (string) ($_POST['Nonce'] ?? ''));
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            unset($this->session->recovery_nonce);
            $expectedNonce = '';
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$nonceOk) {
            $form['UserName'] = (string) ($_POST['UserName'] ?? '');
            $form['Email'] = trim((string) ($_POST['Email'] ?? ''));
            $formError = 'This page timed out. Please check your details and save again.';
        } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $form['UserName'] = (string) ($_POST['UserName'] ?? '');
            $form['Email'] = trim((string) ($_POST['Email'] ?? ''));

            $r = $this->AccountRecovery->redeem([
                'Token'         => $token,
                'Password'      => (string) ($_POST['Password'] ?? ''),
                'PasswordAgain' => (string) ($_POST['PasswordAgain'] ?? ''),
                'UserName'      => $form['UserName'],
                'Email'         => $form['Email'],
            ]);

            if ((int) $r['Status'] === 0) {
                unset($this->session->recovery_token);
                if (!empty($r['LoggedIn'])) {
                    // As Authorization::Authorize does on a normal login, so
                    // DangerAudit cannot stamp a previous user as the actor.
                    unset($_SESSION['is_authorized_mundane_id']);
                    $this->session->user_id      = (int) $r['MundaneId'];
                    $this->session->user_name    = (string) $r['UserName'];
                    $this->session->token        = (string) $r['SessionToken'];
                    $this->session->timeout      = date('Y:m:d H:i:s', time() + LOGIN_TIMEOUT);
                    $this->session->park_id      = (int) $r['ParkId'];
                    $this->session->park_name    = (string) $r['ParkName'];
                    $this->session->kingdom_id   = (int) $r['KingdomId'];
                    $this->session->kingdom_name = (string) $r['KingdomName'];

                    header('Location: ' . UIR . 'Player/profile/' . (int) $r['MundaneId']);
                    exit;
                }
                // Credentials were saved but no session was issued (suspended or
                // penalty box): say so here rather than bouncing to a bare login.
                $this->data['saved'] = [
                    'UserName' => (string) $r['UserName'],
                    'Notice'   => (string) ($r['Notice'] ?? ''),
                ];
                return;
            }

            $field = (string) ($r['Field'] ?? '');
            $error = (string) ($r['Error'] ?? $rules['SaveFailed']);
            if ($field === 'Token') {
                // The code died while the form was open (expired, used, revoked).
                unset($this->session->recovery_token);
                $this->data['dead_code'] = $error;
                return;
            }
            if (in_array($field, ['Password', 'UserName', 'Email'], true)) {
                $fieldErrors[$field] = $error;
            } else {
                $formError = $error;
            }
        }

        $nonce = $expectedNonce !== '' ? $expectedNonce : bin2hex(random_bytes(16));
        $this->session->recovery_nonce = $nonce;
        $this->data['nonce']             = $nonce;
        $this->data['persona']           = (string) $code['Persona'];
        $this->data['real_name']         = (string) $code['RealName'];
        $this->data['current_username']  = (string) $code['UserName'];
        $this->data['seconds_remaining'] = (int) $code['SecondsRemaining'];
        $this->data['form']              = $form;
        $this->data['field_errors']      = $fieldErrors;
        $this->data['form_error']        = $formError;
    }

    /**
     * Live username check for the recovery form (POST UserName). Gated by the
     * code held in the session (never the URL), so it is not an open
     * enumeration oracle; the same JSON contract as SelfReg::check_username,
     * with the player's own username reported free.
     */
    public function check_username($unused = null)
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store, max-age=0');
        $this->load_model('AccountRecovery');
        echo json_encode($this->AccountRecovery->check_username(
            self::sessionToken($this->session),
            (string) ($_POST['UserName'] ?? '')
        ));
        exit;
    }

    private static function sessionToken($session): string
    {
        return isset($session->recovery_token) ? self::cleanToken($session->recovery_token) : '';
    }

    private static function cleanToken($token): string
    {
        return preg_replace('/[^a-f0-9]/', '', strtolower((string) ($token ?? '')));
    }
}
