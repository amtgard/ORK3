<?php

/**
 * Controller_Imp — IMP (Integrated Marketing Platform) page routes.
 *
 * Route=Imp/index[/{scope}]        photo library (no scope: the viewer's first scope)
 * Route=Imp/upload/{scope}         upload form
 * Route=Imp/studio/{scope}&photo={id}[&event={id}]  post studio
 * Route=Imp/queues/{scope}         share and takedown queues (managers)
 * Route=Imp/access/{scope}         members and, on [k,0], the enable switch (managers)
 * Route=Imp/tags                   tag vocabulary (ORK admins)
 * Route=Imp/file/{photoId}.{size}  photo bytes; size thumb|display|master
 *
 * {scope} is one route segment: 'a' (Amtgard), 'k{id}' or 'p{id}'.
 *
 * Every page needs login and a role (manager or member) at the scope, and the
 * scope must have IMP turned on. The one exception is the access page of a
 * disabled scope: it opens for a manager of that kingdom-level scope
 * (ImpAccess::canToggle) or an ORK admin, so they can turn IMP on.
 *
 * Every page sets $ImpScope (the resolved scope + 'enabled'), $ImpScopes (the
 * viewer's scopes, for the switcher), $ImpRole ('manager'|'member'), $ImpIsAdmin
 * and $ImpCsrf (send as X-CSRF-Token to ImpAjax). Refusals render
 * Imp_denied.tpl with $Error.
 *
 * Mutations live in Controller_ImpAjax; this controller renders pages and
 * streams files.
 */
class Controller_Imp extends Controller
{
    private const SIZES = ['thumb', 'display', 'master'];

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Imp');
        $this->data['ImpCsrf'] = $this->Imp->csrf_token();
        $this->data['page_title'] = 'Photo Library';
    }

    private function uid(): int
    {
        return isset($this->session->user_id) ? (int) $this->session->user_id : 0;
    }

    private function deny(string $route, string $message): void
    {
        $this->no_authorization($route, $message);
        $this->template = '../revised-frontend/Imp_denied.tpl';
    }

    /**
     * Log-in, resolve, role and enable checks for a scoped page. Sets the shared
     * page data and returns the scope, or renders the refusal and returns null.
     *
     * @return array{kingdom_id:int, park_id:int, name:string, token:string, enabled:bool}|null
     */
    private function gate(string $action, $token, bool $managerOnly = false, bool $isAccessPage = false): ?array
    {
        $token = trim((string) $token, '/');
        $route = 'Imp/' . $action . ($token !== '' ? '/' . $token : '');
        $this->require_login($route);
        $uid = $this->uid();

        $scope = $token === '' ? null : $this->Imp->access_resolve_scope($token);
        if ($scope === null) {
            $this->deny($route, 'That photo library could not be found.');
            return null;
        }
        $k = (int) $scope['kingdom_id'];
        $p = (int) $scope['park_id'];
        $role = $this->Imp->access_role_for($uid, $k, $p);
        if ($role === null) {
            $this->deny($route, 'You do not have access to the photo library for ' . $scope['name'] . '.');
            return null;
        }
        $isAdmin = $this->Imp->access_is_admin($uid);
        $enabled = $this->Imp->access_is_enabled($k, $p);
        // A disabled scope opens only on the access page, and only to someone
        // who may switch it on there: a manager of [k,0] (canToggle) or an ORK admin.
        $mayOpenDisabled = $isAccessPage && ($isAdmin || $this->Imp->access_can_toggle($uid, $k, $p));
        if (!$enabled && !$mayOpenDisabled) {
            $this->deny($route, 'The photo library is not turned on for ' . $scope['name'] . '.');
            return null;
        }
        if ($managerOnly && $role !== 'manager') {
            $this->deny($route, 'Only officers of ' . $scope['name'] . ' can open this page.');
            return null;
        }

        $scope['enabled'] = $enabled;
        $this->data['ImpScope']   = $scope;
        $this->data['ImpScopes']  = $this->Imp->access_my_scopes($uid);
        $this->data['ImpRole']    = $role;
        $this->data['ImpIsAdmin'] = $isAdmin;
        $this->template = '../revised-frontend/Imp_' . $action . '.tpl';
        return $scope;
    }

    // -----------------------------------------------------------------------
    // index — the library
    // -----------------------------------------------------------------------
    public function index($token = null)
    {
        $token = trim((string) $token, '/');
        if ($token === '') {
            $this->require_login('Imp/index');
            $scopes = $this->Imp->access_my_scopes($this->uid());
            foreach ($scopes as $s) {
                if ($s['enabled']) {
                    header('Location: ' . UIR . 'Imp/index/' . $s['token']);
                    exit;
                }
            }
            // Only an ORK admin can hold scopes none of which is on: send them where IMP is turned on.
            if ($scopes) {
                header('Location: ' . UIR . 'Imp/access/' . $scopes[0]['token']);
                exit;
            }
            $this->data['ImpNoAccess'] = true;
            $this->deny('Imp/index', 'The photo library is for officers of kingdoms and parks where it is turned on, '
                . 'and for the members they add. Ask an officer of your park or kingdom to add you.');
            return;
        }
        $this->gate('index', $token);
    }

    // -----------------------------------------------------------------------
    // upload
    // -----------------------------------------------------------------------
    public function upload($token = null)
    {
        if ($this->gate('upload', $token) === null) {
            return;
        }
        $this->data['Attestation']    = $this->Imp->photo_attestation_text();
        $this->data['ReleaseVersion'] = $this->Imp->photo_release_version();
        // Prefills the credit for "I took this photo"; the session carries no persona.
        $this->load_model('Player');
        $player = $this->Player->fetch_player($this->uid());
        $this->data['UploaderPersona'] = is_array($player) ? trim((string) ($player['Persona'] ?? '')) : '';
    }

    // -----------------------------------------------------------------------
    // studio — &photo={id} (optional), &event={id} (optional)
    // -----------------------------------------------------------------------
    public function studio($token = null)
    {
        $scope = $this->gate('studio', $token);
        if ($scope === null) {
            return;
        }
        $k = (int) $scope['kingdom_id'];
        $p = (int) $scope['park_id'];
        $photoId = (int) ($_GET['photo'] ?? 0);
        $photo = null;
        if ($photoId > 0) {
            $photo = $this->Imp->photo_get($photoId, $k, $p);
            // A manager can still read a hidden photo, but nobody posts one.
            if ($photo === null || $photo['Status'] !== 'active') {
                $this->deny('Imp/studio/' . $scope['token'], 'This photo is no longer available.');
                return;
            }
        }
        $this->data['Photo']   = $photo;
        $this->data['EventId'] = max(0, (int) ($_GET['event'] ?? 0));
        $this->data['Badge']   = $this->studioBadge($k, $p);

        // "Make a post for…": the scope's next events. Amtgard has no calendar of its own.
        $events = [];
        if ($k > 0 || $p > 0) {
            foreach ($this->Imp->events_upcoming($k, $p, 10) as $e) {
                $date = substr((string) ($e['NextDate'] ?? ''), 0, 10);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    continue;
                }
                // The place line: the host park, else the occurrence's city and province.
                $place = trim((string) ($e['AtParkName'] ?? ''));
                if ($place === '') {
                    $place = implode(', ', array_filter([trim((string) ($e['City'] ?? '')), trim((string) ($e['Province'] ?? ''))], 'strlen'));
                }
                $events[] = ['id' => (int) $e['EventId'], 'name' => (string) $e['Name'], 'date' => $date, 'place' => $place];
            }
        }
        $this->data['UpcomingEvents'] = $events;
        // The group lockup beside the badge: rank line + name line.
        $this->data['Wordmark'] = $this->Imp->access_wordmark($k, $p);
    }

    /**
     * The studio's badge: the park's heraldry, else its kingdom's, else the
     * Amtgard phoenix (also used for the Amtgard scope). Root-relative, so the
     * canvas always loads it same-origin and never taints.
     */
    private function studioBadge(int $k, int $p): string
    {
        $candidates = [];
        if ($p > 0) {
            $candidates[] = ['Park', $p];
        }
        if ($k > 0) {
            $candidates[] = ['Kingdom', $k];
        }
        foreach ($candidates as [$type, $id]) {
            $url = $this->Imp->scope_heraldry_url($type, $id);
            if (strpos($url, '?v=') !== false) {
                return $this->rootRelative($url);
            }
        }
        return $this->rootRelative(HTTP_ASSETS . 'images/clippy_large.png');
    }

    private function rootRelative(string $url): string
    {
        $parts = parse_url($url);
        $path = (string) ($parts['path'] ?? '');
        return $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    // -----------------------------------------------------------------------
    // queues — managers: share requests (kingdom-level scopes) and takedowns
    // -----------------------------------------------------------------------
    public function queues($token = null)
    {
        $scope = $this->gate('queues', $token, true);
        if ($scope === null) {
            return;
        }
        $k = (int) $scope['kingdom_id'];
        $p = (int) $scope['park_id'];
        $this->data['Shares'] = null;
        if ($p === 0) {
            $r = $this->Imp->share_queue($k);
            $this->data['Shares'] = (int) $r['Status'] === 0 ? $r['Shares'] : [];
        }
        $r = $this->Imp->takedown_queue($k, $p);
        $this->data['Takedowns'] = (int) $r['Status'] === 0 ? $r['Takedowns'] : [];
    }

    // -----------------------------------------------------------------------
    // access — managers: members; on [k,0] the enable switch
    // -----------------------------------------------------------------------
    public function access($token = null)
    {
        $scope = $this->gate('access', $token, true, true);
        if ($scope === null) {
            return;
        }
        $k = (int) $scope['kingdom_id'];
        $p = (int) $scope['park_id'];
        $this->data['Members'] = $this->Imp->access_members($k, $p);
        // The switch is per kingdom/principality (and Amtgard); a park follows its kingdom.
        $this->data['ShowEnableToggle'] = $this->Imp->access_can_toggle($this->uid(), $k, $p);
        $this->data['Enabled'] = (bool) $scope['enabled'];
    }

    // -----------------------------------------------------------------------
    // tags — ORK admins: the tag vocabulary
    // -----------------------------------------------------------------------
    public function tags($p = null)
    {
        $this->require_login('Imp/tags');
        $uid = $this->uid();
        if (!$this->Imp->access_is_admin($uid)) {
            $this->deny('Imp/tags', 'Only ORK administrators can manage photo tags.');
            return;
        }
        $r = $this->Imp->tag_admin_list();
        $this->data['Tags']       = (int) $r['Status'] === 0 ? $r['Tags'] : [];
        $this->data['ImpScope']   = $this->Imp->access_resolve_scope('a') + ['enabled' => $this->Imp->access_is_enabled(0, 0)];
        $this->data['ImpScopes']  = $this->Imp->access_my_scopes($uid);
        $this->data['ImpRole']    = 'manager';
        $this->data['ImpIsAdmin'] = true;
        $this->template = '../revised-frontend/Imp_tags.tpl';
    }

    // -----------------------------------------------------------------------
    // release — the Amtgard Media Release, public (no login), so a photographer
    // can read it before agreeing. docs/legal/amtgard-media-release-v1.md is the
    // single source; while it opens with the DRAFT banner, that banner shows.
    // -----------------------------------------------------------------------
    public function release($p = null)
    {
        $this->data['page_title'] = 'Amtgard Media Release';
        $path = DIR_BASENAME . 'docs/legal/amtgard-media-release-v1.md';
        if (!is_readable($path)) {
            $this->data['ReleaseHtml'] = '';
            $this->data['ReleaseToc']  = [];
            $this->data['Error']       = 'The release text is missing from this installation.';
        } else {
            require_once DIR_SYSTEM . 'lib/ork3/class.GuideDoc.php';
            $doc = GuideDoc::render((string) file_get_contents($path));
            $this->data['ReleaseHtml'] = $doc['html'];
            $this->data['ReleaseToc']  = $doc['toc'];
        }
        $this->data['ReleaseVersion'] = $this->Imp->photo_release_version();
        $this->template = '../revised-frontend/Imp_release.tpl';
    }

    // -----------------------------------------------------------------------
    // file — Imp/file/{photoId}.{size}
    //
    // Streams the bytes only when ImpPhoto::canServe() says the viewer may see
    // them. Every refusal (logged out, bad argument, no access, hidden,
    // removed, missing file) is the same bare 404, so the endpoint never
    // reveals whether a photo exists.
    // -----------------------------------------------------------------------
    public function file($arg = null)
    {
        $uid = $this->uid();
        $path = null;
        if ($uid > 0 && preg_match('/^([1-9][0-9]{0,9})\.(thumb|display|master)$/', trim((string) $arg, '/'), $m)
            && in_array($m[2], self::SIZES, true)) {
            $photoId = (int) $m[1];
            if ($this->Imp->photo_can_serve($uid, $photoId)) {
                $key = $this->Imp->photo_file_key($photoId);
                $path = $key === null ? null : $this->Imp->media_path($key, $m[2]);
            }
        }

        // Release the session lock so a grid of thumbnails loads in parallel.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if ($path === null || !is_file($path) || !is_readable($path)) {
            http_response_code(404);
            header('Cache-Control: no-store');
            header('Content-Length: 0');
            exit;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        header('Content-Type: ' . ($ext === 'webp' ? 'image/webp' : 'image/jpeg'));
        header('Content-Length: ' . filesize($path));
        // Revalidate the full-size images on every use, so a hidden or removed
        // photo stops showing at once; a grid of thumbnails may cache briefly.
        header('Cache-Control: ' . ($m[2] === 'thumb' ? 'private, max-age=60' : 'private, no-cache'));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }
}
