<?php

/**
 * trait ImpAjaxBase — the shared JSON helpers for every IMP Ajax controller
 * (Controller_ImpAjax and each sub-module's Ajax controller).
 *
 * Named without the `controller.` prefix so the router can never load it as
 * a route. Every method is protected: the router calls any public controller
 * method as an action, so a public helper would be a route.
 *
 * Envelope: {status:0, ...} on success; {status:1, error} invalid input;
 * {status:3, error} denied; {status:5, error:'Not logged in.'}. A lib
 * envelope's Status 1 or 3 passes through as JSON status 1 or 3.
 *
 * Needs a Model_Imp in $this->Imp.
 */
trait ImpAjaxBase
{
    protected function jsonOut(array $data): void
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data);
        exit;
    }

    protected function requireLogin(): int
    {
        if (!isset($this->session->user_id) || (int) $this->session->user_id <= 0) {
            $this->jsonOut(['status' => 5, 'error' => 'Not logged in.']);
        }
        return (int) $this->session->user_id;
    }

    /**
     * The session token (Model_Imp::csrf_token()) in the X-CSRF-Token header,
     * for every action not in $exempt. Logged-out callers fall through to
     * requireLogin() and get status 5, not a token error.
     */
    protected function requireCsrf(string $action, array $exempt = []): void
    {
        if (in_array($action, $exempt, true)) {
            return;
        }
        if (!isset($this->session->user_id) || (int) $this->session->user_id <= 0) {
            return;
        }
        if (!$this->Imp->csrf_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
            $this->jsonOut([
                'status' => 3,
                'csrf'   => true,
                'error'  => 'Your security token expired. Reload the page and try again.',
            ]);
        }
    }

    /**
     * POST `scope` -> the resolved scope (with 'enabled' and 'role'), when
     * ImpAccess::checkScope() lets the viewer use it for $need ('view' |
     * 'manage' | 'access-page' | 'membership' | 'toggle'). Its refusal passes through as
     * status 1 (unknown scope) or 3 (no role, IMP off, not a manager).
     */
    protected function requireScope(int $uid, string $need = 'view'): array
    {
        $r = $this->ok($this->Imp->access_check_scope($uid, trim((string) ($_POST['scope'] ?? '')), $need));
        return $r['Scope'];
    }

    /** A lib envelope that failed -> {status:1|3, error}. */
    protected function fail(array $r): void
    {
        $status = (int) ($r['Status'] ?? 1);
        $this->jsonOut([
            'status' => $status === 3 ? 3 : 1,
            'error'  => (string) (($r['Error'] ?? '') !== '' ? $r['Error'] : 'The request failed.'),
        ]);
    }

    /** Pass a lib envelope through: fail on non-zero, else return it. */
    protected function ok(array $r): array
    {
        if ((int) ($r['Status'] ?? 1) !== 0) {
            $this->fail($r);
        }
        return $r;
    }

    protected function intPost(string $key): int
    {
        return (int) ($_POST[$key] ?? 0);
    }

    protected function strPost(string $key): string
    {
        $v = $_POST[$key] ?? '';
        return is_scalar($v) ? (string) $v : '';
    }

    protected function boolPost(string $key): bool
    {
        $v = $_POST[$key] ?? '';
        return $v === '1' || $v === 'true' || $v === 'on';
    }

    /** A JSON-bearing POST field decoded to an array, or status 1. Absent/empty -> $default. */
    protected function jsonPost(string $key, array $default = [], int $maxBytes = 20000): array
    {
        $raw = $_POST[$key] ?? null;
        if ($raw === null || $raw === '') {
            return $default;
        }
        if (!is_string($raw) || strlen($raw) > $maxBytes) {
            $this->jsonOut(['status' => 1, 'error' => $key . ' is too large.']);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $this->jsonOut(['status' => 1, 'error' => $key . ' must be valid JSON.']);
        }
        return $decoded;
    }

    /** @return list<string> */
    protected function stringList(string $key): array
    {
        return array_values(array_map('strval', array_filter($this->jsonPost($key), 'is_scalar')));
    }

    /** @return list<int> */
    protected function intList(string $key): array
    {
        return array_values(array_filter(array_map('intval', array_filter($this->jsonPost($key), 'is_scalar')), static fn (int $i): bool => $i > 0));
    }

    /** Over post_max_size PHP drops the whole body, scope included: say why before reading any field. */
    protected function bodyNotDropped(string $field, string $sizeError): void
    {
        if (!is_array($_FILES[$field] ?? null) && empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $this->jsonOut(['status' => 1, 'error' => $sizeError]);
        }
    }

    /**
     * The file uploaded as $field of a multipart action; answers status 1 when
     * it is too large ($sizeError), failed, or is missing ($chooseError).
     *
     * @return array{tmp:string, name:string, type:string} name and type as the browser sent them
     */
    protected function uploadedFile(string $field, string $sizeError, string $chooseError): array
    {
        $this->bodyNotDropped($field, $sizeError);
        $file = $_FILES[$field] ?? null;
        $err = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_OK) : UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            $this->jsonOut(['status' => 1, 'error' => $sizeError]);
        }
        if ($err !== UPLOAD_ERR_OK && $err !== UPLOAD_ERR_NO_FILE) {
            $this->jsonOut(['status' => 1, 'error' => 'The upload failed. Please try again.']);
        }
        if ($err === UPLOAD_ERR_NO_FILE || !is_array($file) || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            $this->jsonOut(['status' => 1, 'error' => $chooseError]);
        }
        return [
            'tmp'  => (string) $file['tmp_name'],
            'name' => is_string($file['name'] ?? null) ? $file['name'] : '',
            'type' => (string) ($file['type'] ?? ''),
        ];
    }
}
