<?php

/** The Email Designer's buttons and live preview. ORK admins only. */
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
    }

    public function preview($p = null)
    {
        $result = $this->EmailDesign->preview($this->text('Type'), $this->design(), $this->text('As'), $this->uid);
        $this->reply($result === null ? ['status' => 1, 'error' => 'That player could not be read.'] : ['status' => 0] + $result);
    }

    public function test($p = null)
    {
        $error = $this->EmailDesign->test($this->text('Type'), $this->design(), $this->text('As'), $this->uid);
        $this->reply($error === '' ? ['status' => 0] : ['status' => 1, 'error' => $error]);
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
        $this->changed($result['revision']);
    }

    public function stop($p = null)
    {
        $this->changed($this->EmailDesign->stop($this->text('Type'), (int) $this->text('Revision'), $this->uid));
    }

    public function delete($p = null)
    {
        $ok = $this->EmailDesign->delete($this->text('Type'));
        $this->reply($ok ? ['status' => 0] : ['status' => 1, 'error' => 'Only an email that was never published can be deleted.']);
    }

    public function image($p = null)
    {
        $file = $_FILES['Image'] ?? null;
        $ok = is_array($file) && ($file['error'] ?? null) === UPLOAD_ERR_OK && is_uploaded_file((string) $file['tmp_name']);
        $result = $this->EmailDesign->image($ok ? (string) $file['tmp_name'] : '');
        $this->reply($result['error'] === '' ? ['status' => 0, 'url' => $result['url']] : ['status' => 1, 'error' => $result['error']]);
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
        $design = json_decode($this->text('Design'), true);
        if (!is_array($design)) {
            $this->reply(['status' => 1, 'error' => 'Bad request']);
        }

        return $design;
    }

    private function reply(array $result): never
    {
        echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
