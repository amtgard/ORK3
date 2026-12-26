<?php

/**
 * The page behind the Unsubscribe link in optional email. Public: the token in
 * the link is the only credential, and all it can do is turn email off.
 *
 * Opening the link changes nothing, because mail scanners open every link they
 * see. It takes a POST: the button on the page, or the one-click request a mail
 * app sends itself (List-Unsubscribe-Post, RFC 8058).
 */
class Controller_Unsubscribe extends Controller
{
    public function __construct($call = null, $method = null)
    {
        parent::__construct($call, $method);
        $this->data['page_title'] = 'Unsubscribe';
    }

    /** @param string|null $p token/type */
    public function index($p = null)
    {
        header('Cache-Control: no-store, max-age=0');
        header('Referrer-Policy: no-referrer');

        $parts = explode('/', (string) $p);
        $token = preg_replace('/[^a-f0-9]/', '', $parts[0]);
        $type = preg_replace('/[^a-z0-9_]/', '', $parts[1] ?? '');
        $this->load_model('EmailPreference');

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $all = ($_POST['Scope'] ?? '') === 'all';
            $ok = $all ? $this->EmailPreference->unsubscribe_all($token) : $this->EmailPreference->unsubscribe($token, $type);
            if (isset($_POST['List-Unsubscribe'])) {
                http_response_code($ok ? 200 : 400);
                header('Content-Type: text/plain');
                echo $ok ? "Unsubscribed.\n" : "This link is not valid.\n";
                exit;
            }
            $this->data['done'] = $ok ? ($all ? 'all' : 'type') : '';
            $this->data['failed'] = !$ok;
        }

        $this->template = '../revised-frontend/Unsubscribe_index.tpl';
        $this->data['link'] = $this->EmailPreference->describe($token, $type);
        $this->data['action'] = UIR . 'Unsubscribe/index/' . $token . '/' . $type;
        $this->data['essential'] = $this->EmailPreference->listed((int) ($this->data['link']['MundaneId'] ?? 0), true);
    }
}
