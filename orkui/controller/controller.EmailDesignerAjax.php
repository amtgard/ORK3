<?php

/** The buttons of the Email Designer and the Email Console, and the live preview. ORK admins only. */
class Controller_EmailDesignerAjax extends Controller
{
    private int $uid = 0;

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        header('Content-Type: application/json');
        // Cross-site forms cannot set this header.
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
            $this->reply(['status' => 1, 'error' => 'Bad request']);
        }
        $this->load_model('AccountRecovery');
        $this->uid = $this->AccountRecovery->session_uid((string) ($this->session->token ?? ''));
        if ($this->uid <= 0 || $this->uid !== (int) ($this->session->user_id ?? 0)) {
            $this->reply(['status' => 5, 'error' => 'Please sign in again.']);
        }
        if (!$this->Authorization->has_authority($this->uid, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            $this->reply(['status' => 5, 'error' => 'Only ORK admins can do this.']);
        }
        $this->load_model('EmailDesign');
        $this->load_model('EmailMailing');
        $this->load_model('EmailConsole');
    }

    public function preview($p = null)
    {
        $result = $this->EmailDesign->preview($this->text('Type'), $this->design(), $this->text('As'), $this->uid);
        $this->reply($result === null ? ['status' => 1, 'error' => 'That player could not be read.'] : ['status' => 0] + $result);
    }

    /** Email the design to the addresses in To, separated by commas. */
    public function test($p = null)
    {
        $r = $this->EmailDesign->test($this->text('Type'), $this->design(), $this->text('As'), $this->text('To'), $this->uid);
        $this->reply($r['error'] === '' ? ['status' => 0, 'sent' => $r['sent'], 'failed' => (object) $r['failed']] : ['status' => 1, 'error' => $r['error']]);
    }

    public function create($p = null)
    {
        $type = $this->EmailDesign->create($this->text('Name'), $this->text('From'), $this->uid);
        $this->reply($type === null ? ['status' => 1, 'error' => 'The email could not be created. It needs a name.'] : ['status' => 0, 'type' => $type]);
    }

    public function save($p = null)
    {
        $this->changed($this->EmailDesign->save($this->text('Type'), (int) $this->text('Revision'), $this->design(), $this->uid));
    }

    public function publish($p = null)
    {
        $result = $this->EmailDesign->publish($this->text('Type'), (int) $this->text('Revision'), $this->uid);
        if ($result['problems'] !== []) {
            $this->reply(['status' => 1, 'error' => 'Fix what is marked before publishing.', 'problems' => $result['problems']]);
        }
        if ($result['revision'] !== null) {
            // Everything can be off in the Email Console.
            $this->reply(['status' => 0, 'revision' => $result['revision'], 'live' => $this->EmailDesign->load($this->text('Type'))['live']]);
        }
        $this->changed(null);
    }

    /** Turn an email on or off for the whole ORK. */
    public function turn($p = null)
    {
        $ok = $this->EmailConsole->turn($this->text('Type'), $this->text('On') === '1', $this->uid);
        $this->reply($ok ? ['status' => 0] : ['status' => 1, 'error' => 'That could not be saved. Try again.']);
    }

    /** What one player was sent, or why not. */
    public function player($p = null)
    {
        $player = $this->EmailConsole->player((int) $this->text('Player'));
        $this->reply($player === null ? ['status' => 1, 'error' => 'That player could not be read.'] : ['status' => 0, 'player' => $player]);
    }

    public function delete($p = null)
    {
        $ok = $this->EmailDesign->delete($this->text('Type'));
        $this->reply($ok ? ['status' => 0] : ['status' => 1, 'error' => 'Only an email that was never published or sent can be deleted.']);
    }

    public function image($p = null)
    {
        $file = $_FILES['Image'] ?? null;
        $ok = is_array($file) && ($file['error'] ?? null) === UPLOAD_ERR_OK && is_uploaded_file((string) $file['tmp_name']);
        $result = $this->EmailDesign->image($ok ? (string) $file['tmp_name'] : '');
        $this->reply($result['error'] === '' ? ['status' => 0, 'url' => $result['url']] : ['status' => 1, 'error' => $result['error']]);
    }

    /** How many people an audience takes in. */
    public function audience($p = null)
    {
        $r = $this->EmailMailing->count($this->text('Type'), $this->json('Audience'), $this->text('Again') === '1');
        $this->reply($r['error'] === '' ? ['status' => 0, 'count' => $r['count']] : ['status' => 1, 'error' => $r['error']]);
    }

    public function send($p = null)
    {
        $error = $this->EmailMailing->start($this->text('Type'), (int) $this->text('Revision'), $this->json('Audience'), $this->text('Again') === '1', $this->uid);
        $this->reply($error === '' ? ['status' => 0] : ['status' => 1, 'error' => $error]);
    }

    public function halt($p = null)
    {
        $ok = $this->EmailMailing->stop((int) $this->text('Mailing'), $this->uid);
        $this->reply($ok ? ['status' => 0] : ['status' => 1, 'error' => 'It could not be stopped. It may have just finished.']);
    }

    public function mailings($p = null)
    {
        $history = $this->EmailMailing->history($this->text('Type'));
        $this->reply($history === null ? ['status' => 1, 'error' => 'Not available'] : ['status' => 0, 'history' => $history]);
    }

    private function changed(?int $revision): void
    {
        $this->reply($revision !== null ? ['status' => 0, 'revision' => $revision] : ['status' => 1,
            'error' => 'Not saved. Someone else may have changed this email. Copy anything you want to keep, then reload the page.']);
    }

    private function text(string $key): string
    {
        return is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
    }

    private function design(): array
    {
        return $this->json('Design');
    }

    private function json(string $key): array
    {
        $value = json_decode($this->text($key), true);
        if (!is_array($value)) {
            $this->reply(['status' => 1, 'error' => 'Bad request']);
        }

        return $value;
    }

    private function reply(array $result): never
    {
        echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
