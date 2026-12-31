<?php

class Controller_SelfReg extends Controller
{
    public function __construct($call = null, $method = null)
    {
        parent::__construct($call, $method);
        $this->data['page_title'] = 'Self Registration';
    }

    public function form($token = null)
    {
        $this->template = '../revised-frontend/SelfReg_form.tpl';
        $token = preg_replace('/[^a-f0-9]/', '', (string)($token ?? ''));

        $this->load_model('Player');

        // Already-logged-in short-circuit. A self-reg link is for people who
        // DON'T have an account yet; letting a signed-in player submit the
        // form would create a duplicate account under a fresh username.
        // Surface a friendly "you're already registered" page with a link to
        // their profile instead of the form. Token still validated so an
        // already-expired link gets the "invalid" page consistently.
        if (isset($this->session->user_id) && (int)$this->session->user_id > 0) {
            $this->data['token']            = $token;
            $this->data['already_logged_in'] = true;
            $this->data['current_user'] = [
                'mundane_id'   => (int)$this->session->user_id,
                'persona'      => (string)($this->session->user_name ?? ''),
                'park_name'    => (string)($this->session->park_name ?? ''),
                'kingdom_name' => (string)($this->session->kingdom_name ?? ''),
            ];
            $_pl = $this->Player->fetch_player((int)$this->session->user_id);
            if (is_array($_pl) && !empty($_pl['Persona'])) {
                $this->data['current_user']['persona'] = (string)$_pl['Persona'];
            }
            return;
        }

        // Validate the token
        $link_result = $this->Player->validate_selfreg_link($token);
        if ($link_result['Status'] != 0) {
            $this->data['error'] = $link_result['Detail'] ?? 'This registration link is invalid or has expired.';
            $this->data['token'] = $token;
            return;
        }

        $link = $link_result['Detail'];

        // A5: Compute TTL seconds for client-side countdown timer
        $ttl_seconds = max(0, strtotime($link['expires_at']) - time());

        // Get park name for display
        $this->load_model('Park');
        $park_name = $this->Park->get_park_name($link['park_id']) ?: 'your group';

        // Handle form submission
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $persona   = trim($_POST['Persona']   ?? '');
            $givenName = trim($_POST['GivenName'] ?? '');
            $surname   = trim($_POST['Surname']   ?? '');
            $email     = trim($_POST['Email']      ?? '');
            $userName  = trim($_POST['UserName']   ?? '');
            $password  = $_POST['Password']        ?? '';
            $confirm   = $_POST['ConfirmPassword'] ?? '';
            // "How did you find us?" — optional; Player::SelfRegister normalizes it.
            $recruitmentSource = is_string($_POST['RecruitmentSource'] ?? null) ? trim($_POST['RecruitmentSource']) : '';

            // Client-side validations repeated server-side
            if (!strlen($persona)) {
                $this->data['error'] = 'Persona is required.';
            } elseif (!strlen($email)) {
                $this->data['error'] = 'Email is required.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->data['error'] = 'Please enter a valid email address.';
            } elseif (strlen($userName) < 4) {
                $this->data['error'] = 'Username must be at least 4 characters.';
            } elseif (!strlen($password)) {
                $this->data['error'] = 'Password is required.';
            } elseif (strlen($password) < 8) {
                $this->data['error'] = 'Password must be at least 8 characters.';
            } elseif ($password !== $confirm) {
                $this->data['error'] = 'Passwords do not match.';
            } else {
                $r = $this->Player->self_register([
                    'SelfRegToken' => $token,
                    'Persona'      => $persona,
                    'GivenName'    => $givenName,
                    'Surname'      => $surname,
                    'Email'        => $email,
                    'UserName'     => $userName,
                    'Password'     => $password,
                    'RecruitmentSource' => $recruitmentSource,
                ]);

                if ($r['Status'] == 0) {
                    $detail = $r['Detail'];
                    // Log the user in
                    $this->session->user_id   = $detail['mundane_id'];
                    $this->session->user_name = $detail['username'];
                    $this->session->token     = $detail['token'];
                    $this->session->timeout   = date('Y:m:d H:i:s', time() + LOGIN_TIMEOUT);

                    // A9: Set park/kingdom context in session
                    $this->session->park_id      = $detail['park_id'];
                    $this->session->park_name    = $detail['park_name'];
                    $this->session->kingdom_id   = $detail['kingdom_id'];
                    $this->session->kingdom_name = $detail['kingdom_name'];

                    // Registered at an event's gate: back to the gate, not to a profile.
                    $this->load_model('EventGate');
                    $atGate = $this->EventGate->newcomer_welcome($token, (int)$detail['mundane_id']) !== null;
                    header('Location: ' . UIR . ($atGate ? 'SelfReg/welcome/' . $token : 'Player/profile/' . (int)$detail['mundane_id']));
                    exit;
                } else {
                    $this->data['error'] = $r['Detail'] ?? $r['Error'] ?? 'Registration failed.';
                }
            }

            // Preserve form values on error
            $this->data['form'] = [
                'Persona'   => $persona,
                'GivenName' => $givenName,
                'Surname'   => $surname,
                'Email'     => $email,
                'UserName'  => $userName,
                'RecruitmentSource' => $recruitmentSource,
            ];
        }

        $this->data['token']       = $token;
        $this->data['park_name']   = $park_name;
        $this->data['link']        = $link;
        $this->data['ttl_seconds'] = $ttl_seconds;
        $this->data['RecruitmentSourceField'] = $this->Player->recruitment_source_field('self');
    }

    // What a newcomer who registered at an event's gate shows to the gate staff.
    public function welcome($token = null)
    {
        $uid = (int)($this->session->user_id ?? 0);
        $this->load_model('EventGate');
        $welcome = $this->EventGate->newcomer_welcome((string)($token ?? ''), $uid);
        if ($welcome === null) {
            header('Location: ' . UIR . ($uid > 0 ? 'Player/profile/' . $uid : ''));
            exit;
        }
        $this->load_model('Player');
        $player = $this->Player->fetch_player($uid);
        $this->data['welcome'] = $welcome + ['Persona' => (string)($player['Persona'] ?? ''), 'ParkName' => (string)($this->session->park_name ?? '')];
        // The gate staff read this page off the newcomer's phone: What's New can wait for the next one.
        $this->data['ShowWhatsNew'] = false;
        $this->data['page_title'] = 'Welcome';
        $this->template = '../revised-frontend/SelfReg_form.tpl';
    }

    // Live username-availability check used by the SelfReg form. The selfreg
    // token gates the endpoint (15-min TTL, one-time use) so this is not a
    // general username-enumeration oracle.
    public function check_username($token = null)
    {
        header('Content-Type: application/json');
        $token = preg_replace('/[^a-f0-9]/', '', (string)($token ?? ''));
        $this->load_model('Player');
        $link_result = $this->Player->validate_selfreg_link($token);
        if ($link_result['Status'] != 0) {
            echo json_encode(['status' => 5, 'error' => 'Invalid or expired link.']);
            exit;
        }
        require_once __DIR__ . '/controller.PlayerAjax.php';
        echo json_encode(Controller_PlayerAjax::username_check_payload($_POST['UserName'] ?? ''));
        exit;
    }
}
