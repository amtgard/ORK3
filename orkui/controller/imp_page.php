<?php

/**
 * trait ImpPage — the shared page gate for every IMP page controller
 * (Controller_Imp and each sub-module's page controller), with the helpers
 * they share for sending stored bytes (ETags, 304, 404, files) and for reading
 * query parameters.
 *
 * Named without the `controller.` prefix so the router can never load it as
 * a route. Every method is protected: the router calls any public controller
 * method as an action, so a public helper would be a route on every module
 * controller.
 *
 * Needs a Model_Imp in $this->Imp (impBoot() loads it). Talks to the lib only
 * through that model.
 */
trait ImpPage
{
    /** load_model('Imp'), the session's CSRF token for ImpAjax, and the default title. No login needed. */
    protected function impBoot(): void
    {
        $this->load_model('Imp');
        $this->data['ImpCsrf'] = $this->Imp->csrf_token();
        $this->data['page_title'] = 'Marketing';
    }

    protected function impUid(): int
    {
        return isset($this->session->user_id) ? (int) $this->session->user_id : 0;
    }

    /** Render the refusal page with $message (a logged-out viewer is sent to log in instead). */
    protected function impDeny(string $route, string $message): void
    {
        $this->no_authorization($route, $message);
        $this->template = '../revised-frontend/Imp_denied.tpl';
    }

    /**
     * Log-in, module, scope, role and enable checks for a scoped page.
     * $route is 'Controller/action'; the token is appended for the login
     * return and refusals. $need is an ImpAccess::NEED_* value ('view' |
     * 'manage' | 'access-page' | ...). On success sets the shell data
     * (ImpScope, ImpRole, ImpIsAdmin, ImpShell, ImpScopes, ImpPending,
     * ImpContext = null, ImpBrand, page_title) and returns the scope; else
     * renders the refusal and returns null. Never sets the template.
     *
     * @return array{kingdom_id:int, park_id:int, name:string, token:string, enabled:bool}|null
     */
    protected function impGate(string $route, $token, string $moduleKey, string $pageKey = '', string $need = 'view'): ?array
    {
        $token = trim((string) $token, '/');
        $full = $route . ($token !== '' ? '/' . $token : '');
        if (!$this->require_login($full)) {
            return null;
        }
        $uid = $this->impUid();

        if (!$this->Imp->suite_shipped($moduleKey)) {
            $this->impDeny($full, "That page isn't available.");
            return null;
        }
        $check = $this->Imp->access_check_scope($uid, $token, $need);
        if ((int) $check['Status'] !== 0) {
            $this->impDeny($full, (string) $check['Error']);
            return null;
        }
        $scope = $check['Scope'];
        $role = (string) $check['Role'];
        $isAdmin = (bool) $check['IsAdmin'];
        $shell = $this->Imp->suite_page($scope, $role, $isAdmin, $moduleKey, $pageKey);

        $this->data['ImpScope']   = $scope;
        $this->data['ImpRole']    = $role;
        $this->data['ImpIsAdmin'] = $isAdmin;
        // Role 'manager' covers officers and Marketing leads; this is officers (and ORK admins) only.
        $this->data['ImpIsOfficer'] = !empty($check['IsOfficer']);
        $this->data['ImpShell']   = $shell;
        $this->data['ImpScopes']  = $shell['Scopes'];
        $this->data['ImpPending'] = $shell['Pending'];
        $this->data['ImpContext'] = null;
        $this->data['ImpBrand']   = !empty($scope['enabled'])
            ? $this->Imp->suite_brand((int) $scope['kingdom_id'], (int) $scope['park_id'])
            : null;
        $this->data['page_title'] = $shell['PageTitle'];
        return $scope;
    }

    /**
     * A landing action called without a scope token: the module's first page
     * in the viewer's first enabled scope, else the Marketing landing (the
     * first enabled scope's hub, or an admin's access page), else the "ask an
     * officer" refusal.
     */
    protected function impLanding(string $moduleKey): void
    {
        $back = rtrim($this->Imp->suite_route($moduleKey, ''), '/');
        $back = $back !== '' ? $back : 'Imp';
        if (!$this->require_login($back)) {
            return;
        }
        $uid = $this->impUid();
        $route = $this->Imp->suite_module_route($moduleKey, $uid) ?? $this->Imp->suite_landing_route($uid);
        if ($route !== null && $route !== '') {
            header('Location: ' . UIR . $route);
            exit;
        }
        $this->data['ImpNoAccess'] = true;
        $this->data['ImpCanDonate'] = $this->Imp->donation_groups($uid) !== [];
        $this->impDeny($back, 'Marketing tools are for officers of kingdoms and parks where they are turned on, '
            . 'and for the members they add. Ask an officer of your park or kingdom to add you.');
    }

    /**
     * The handoff context chip for a page of $moduleKey opened with &plan= or
     * &photo= (null = no chip). Stored in $this->data['ImpContext'] and returned.
     */
    protected function impContext(array $scope, string $moduleKey): ?array
    {
        $int = static fn (string $key): int => is_scalar($_GET[$key] ?? null) ? (int) $_GET[$key] : 0;
        $ctx = $this->Imp->suite_context((int) $scope['kingdom_id'], (int) $scope['park_id'], $moduleKey, [
            'plan'  => $int('plan'),
            'photo' => $int('photo'),
        ]);
        $this->data['ImpContext'] = $ctx;
        return $ctx;
    }

    /**
     * An ETag for a stored file: its (random, never reused) name, size and
     * time, plus $extra for bytes built from it. Call after the access check.
     */
    protected function fileEtag(string $path, string $extra = ''): string
    {
        return '"' . md5(basename($path) . '|' . (int) @filesize($path) . '|' . (int) @filemtime($path) . '|' . $extra) . '"';
    }

    /** True when the browser already holds the version $etag names (If-None-Match). */
    protected function browserHas(string $etag): bool
    {
        $sent = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
        if (!is_string($sent) || $sent === '') {
            return false;
        }
        foreach (explode(',', $sent) as $tag) {
            if (preg_replace('~^W/~', '', trim($tag)) === $etag) {
                return true;
            }
        }
        return false;
    }

    /** 304: no body. Always sent after the access check, so a photo since hidden answers 404 instead. */
    protected function sendNotModified(string $etag, string $cacheControl = 'private, no-cache'): void
    {
        $this->releaseOutput();
        http_response_code(304);
        header('ETag: ' . $etag);
        header('Cache-Control: ' . $cacheControl);
        exit;
    }

    /**
     * Before streaming bytes: release the session lock, so a grid of images
     * loads in parallel, and drop anything already buffered.
     */
    protected function releaseOutput(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }

    /** Every refusal of a byte route: a bare 404 that says nothing. */
    protected function notFound(): void
    {
        $this->releaseOutput();
        http_response_code(404);
        header('Cache-Control: no-store');
        header('Content-Length: 0');
        exit;
    }

    /** Release the session lock, clear buffers, send $headers and the file at $path. */
    protected function sendFile(array $headers, string $path): void
    {
        $this->releaseOutput();
        foreach ($headers as $h) {
            header((string) $h);
        }
        readfile($path);
        exit;
    }

    /** A quoted-filename-safe name: printable ASCII without quotes or backslashes. */
    protected static function safeName(string $name): string
    {
        $clean = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
        return $clean === '' ? 'download' : $clean;
    }

    /** A whole number of up to 10 digits from the query, else 0. */
    protected function queryInt(string $key): int
    {
        $v = $_GET[$key] ?? null;
        if (!is_scalar($v) || !preg_match('/^[0-9]{1,10}$/', trim((string) $v))) {
            return 0;
        }
        return max(0, (int) $v);
    }

    /** A trimmed string from the query, else ''. */
    protected function queryStr(string $key): string
    {
        $v = $_GET[$key] ?? null;
        return is_scalar($v) ? trim((string) $v) : '';
    }

    /** $value when it is one of $allowed, else ''. */
    protected static function member(string $value, array $allowed): string
    {
        return in_array($value, $allowed, true) ? $value : '';
    }
}
