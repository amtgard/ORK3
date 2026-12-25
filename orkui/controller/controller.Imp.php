<?php

require_once __DIR__ . '/imp_page.php';

/**
 * Controller_Imp — IMP (Integrated Marketing Platform) page routes.
 *
 * Route=Imp[/index]                no scope: the viewer's Marketing landing (first enabled scope's home)
 * Route=Imp/home/{scope}           Marketing home page (hub)
 * Route=Imp/index/{scope}[&photo={id}][&album={id}|&event={id}][&q=...][&reports=1]  photo library
 * Route=Imp/upload/{scope}[&album={id}|&event={id}]  upload form (one photo or many)
 * Route=Imp/studio/{scope}[&photo={id}][&event={id}][&plan={id}[&replace={assetId}]][&size={key}][&design={id}]  Posts
 * Route=Imp/queues/{scope}         share and takedown queues (managers)
 * Route=Imp/access/{scope}         members and, on [k,0], the enable switch (managers)
 * Route=Imp/tags                   tag vocabulary (ORK admins)
 * Route=Imp/file/{photoId}.{size}  photo bytes; size thumb|display|master
 * Route=Imp/download/{photoId}     the full-size photo as a download, credit drawn on it when credit is required
 *
 * {scope} is one route segment: 'a' (Amtgard), 'k{id}' or 'p{id}'.
 *
 * Every page needs login and a role (manager or member) at the scope, and the
 * scope must have IMP turned on. The one exception is the access page of a
 * disabled scope: it opens for a manager of that kingdom-level scope
 * (ImpAccess::canToggle) or an ORK admin, so they can turn IMP on. The rule
 * lives in ImpAccess::checkScope(); the shared ImpPage::impGate() only
 * translates its answer.
 *
 * Every page sets $ImpScope (the resolved scope + 'enabled'), $ImpShell (the
 * suite header: module, page, nav, switcher, help), $ImpScopes (the
 * switcher rows), $ImpRole ('manager'|'member'), $ImpIsAdmin, $ImpPending
 * (managers: ['Shares','Takedowns','Modules','Total'], else null), $ImpContext
 * (the handoff chip, or null), $ImpBrand and $ImpCsrf (send as X-CSRF-Token to
 * ImpAjax). Refusals render Imp_denied.tpl with $Error.
 *
 * Mutations live in Controller_ImpAjax; this controller renders pages and
 * streams files.
 */
class Controller_Imp extends Controller
{
    use ImpPage;

    private const SIZES = ['thumb', 'display', 'master'];

    /**
     * Needs-you items read for the Approvals page's "Other approvals": high
     * enough that no real queue reaches it (the hub's list stops at 20), finite
     * so a provider can bind it into a SQL LIMIT.
     */
    private const OTHER_APPROVALS_LIMIT = 10000;

    /** Action => [module, page] in the suite shell; index's page is 'reports' with &reports=1. */
    private const SHELL_PAGES = [
        'home'   => ['home', 'home'],
        'index'  => ['library', 'browse'],
        'upload' => ['library', 'upload'],
        'studio' => ['image', 'studio'],
        'queues' => ['team', 'approvals'],
        'access' => ['team', 'team'],
    ];

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->impBoot();
    }

    /**
     * impGate() for one of this controller's actions (module and page from
     * SHELL_PAGES), then the action's template. Returns the scope, or null
     * after rendering the refusal.
     *
     * @return array{kingdom_id:int, park_id:int, name:string, token:string, enabled:bool}|null
     */
    private function gate(string $action, $token, bool $managerOnly = false, bool $isAccessPage = false): ?array
    {
        [$module, $page] = self::SHELL_PAGES[$action];
        if ($action === 'index' && !empty($_GET['reports'])) {
            $page = 'reports';
        }
        $need = $isAccessPage ? 'access-page' : ($managerOnly ? 'manage' : 'view');
        $scope = $this->impGate('Imp/' . $action, $token, $module, $page, $need);
        if ($scope === null) {
            return null;
        }
        $this->template = '../revised-frontend/Imp_' . $action . '.tpl';
        return $scope;
    }

    // -----------------------------------------------------------------------
    // home — the Marketing home page (hub). No token: the viewer's landing.
    // -----------------------------------------------------------------------
    public function home($token = null)
    {
        if (trim((string) $token, '/') === '') {
            $this->impLanding('home');
            return;
        }
        $scope = $this->gate('home', $token);
        if ($scope === null) {
            return;
        }
        $hub = $this->Imp->suite_hub((int) $scope['kingdom_id'], (int) $scope['park_id']);
        $this->data['Hub'] = $hub;
        // Needs you, the nav count and the hero badge are one number.
        if (is_array($hub['NeedsYou'] ?? null) && is_array($hub['NeedsYou']['Counts'] ?? null)) {
            $this->data['ImpPending'] = $hub['NeedsYou']['Counts'];
            $this->data['ImpShell']['Pending'] = $hub['NeedsYou']['Counts'];
        }
    }

    // -----------------------------------------------------------------------
    // index — the library (&reports=1 opens My reports). No token: the
    // viewer's Marketing landing, like bare Imp.
    // -----------------------------------------------------------------------
    public function index($token = null)
    {
        if (trim((string) $token, '/') === '') {
            $this->impLanding('home');
            return;
        }
        $this->gate('index', $token);
    }

    // -----------------------------------------------------------------------
    // upload
    // -----------------------------------------------------------------------
    public function upload($token = null)
    {
        $scope = $this->gate('upload', $token);
        if ($scope === null) {
            return;
        }
        // Where the photos can be filed: recent events, and this group's albums.
        $choices = $this->Imp->album_choices((int) $scope['kingdom_id'], (int) $scope['park_id']);
        $this->uploadForm((int) $choices['Status'] === 0 ? $choices : ['Events' => [], 'Albums' => []], $this->Imp->photo_upload_cap());
    }

    /** The form's data, shared by upload and donate. */
    private function uploadForm(array $choices, int $cap): void
    {
        $this->data['AlbumChoices']   = $choices;
        $this->data['UploadCap']      = $cap;
        $this->data['Attestation']    = $this->Imp->photo_attestation_text();
        $this->data['ReleaseVersion'] = $this->Imp->photo_release_version();
        // The optional Press Use checkbox names the terms version it grants (presskit-design S6).
        $this->load_model('ImpPress');
        $this->data['PressUseVersion'] = $this->ImpPress->consent_version();
        // Prefills the credit for "I took this photo"; the session carries no persona.
        $this->load_model('Player');
        $player = $this->Player->fetch_player($this->impUid());
        $this->data['UploaderPersona'] = is_array($player) ? trim((string) ($player['Persona'] ?? '')) : '';
    }

    // -----------------------------------------------------------------------
    // donate — any signed-in player: give photos to a group where Marketing is
    // on. No token: their own park, else the next group up. Someone on that
    // group's Marketing team has the upload page instead. &event={id}
    // -----------------------------------------------------------------------
    public function donate($token = null)
    {
        $token = trim((string) $token, '/');
        $event = is_scalar($_GET['event'] ?? null) ? max(0, (int) $_GET['event']) : 0;
        $back = 'Imp/donate' . ($token !== '' ? '/' . $token : '') . ($event > 0 ? '&event=' . $event : '');
        if (!$this->require_login($back)) {
            return;
        }
        $uid = $this->impUid();
        $groups = $this->Imp->donation_groups($uid);
        if ($token === '') {
            if ($groups === []) {
                $this->impDeny('Imp/donate', "Your park and kingdom aren't taking photos through the ORK yet. An officer can turn Marketing on for your kingdom.");
                return;
            }
            $token = $groups[0]['Token'];
        }
        $scope = $this->Imp->access_resolve_scope($token);
        $gate = $scope === null ? ['Status' => 1, 'Error' => 'Unknown group.']
            : $this->Imp->donation_gate($uid, (int) $scope['kingdom_id'], (int) $scope['park_id']);
        if ((int) $gate['Status'] !== 0) {
            $this->impDeny('Imp/donate', (string) $gate['Error']);
            return;
        }
        $k = (int) $scope['kingdom_id'];
        $p = (int) $scope['park_id'];
        if ($this->Imp->access_role_for($uid, $k, $p) !== null) {
            header('Location: ' . UIR . 'Imp/upload/' . $scope['token'] . ($event > 0 ? '&event=' . $event : ''));
            exit;
        }
        if (!in_array($scope['token'], array_column($groups, 'Token'), true)) {
            array_unshift($groups, ['Token' => $scope['token'], 'Name' => $scope['name'], 'KingdomId' => $k, 'ParkId' => $p]);
        }
        $this->data['Donate'] = true;
        $this->data['DonateGroups'] = $groups;
        $this->data['ImpScope'] = $scope;
        $this->uploadForm(['Events' => $this->Imp->donation_events($k, $p), 'Albums' => []], $this->Imp->donation_cap());
        $this->data['page_title'] = 'Share your photos';
        $this->template = '../revised-frontend/Imp_upload.tpl';
    }

    // -----------------------------------------------------------------------
    // myphotos — any signed-in player: photos they donated, photos they are
    // tagged in, their takedown requests, and the switch that stops tagging
    // -----------------------------------------------------------------------
    public function myphotos($p = null)
    {
        if (!$this->require_login('Imp/myphotos')) {
            return;
        }
        $this->data['Donated'] = $this->Imp->donation_mine();
        $this->data['TaggedIn'] = $this->Imp->players_mine();
        $this->data['OptedOut'] = $this->Imp->players_opted_out($this->impUid());
        $this->data['CanDonate'] = $this->Imp->donation_groups($this->impUid()) !== [];
        $r = $this->Imp->takedown_mine();
        $this->data['Reports'] = (int) $r['Status'] === 0 ? $r['Reports'] : [];
        $this->data['page_title'] = 'My photos';
        $this->template = '../revised-frontend/Imp_myphotos.tpl';
    }

    // -----------------------------------------------------------------------
    // studio — &photo={id}, &event={id}, &plan={id}, &size={key} (all optional)
    // -----------------------------------------------------------------------
    public function studio($token = null)
    {
        $scope = $this->gate('studio', $token);
        if ($scope === null) {
            return;
        }
        $k = (int) $scope['kingdom_id'];
        $p = (int) $scope['park_id'];
        // The handoff (a plan item or a library photo) fills what the URL leaves out.
        $ctx = $this->impContext($scope, 'image');
        $photoId = (int) ($_GET['photo'] ?? 0);
        if ($photoId <= 0 && (int) ($ctx['PhotoId'] ?? 0) > 0) {
            $photoId = (int) $ctx['PhotoId'];
        }
        $photo = null;
        if ($photoId > 0) {
            $photo = $this->Imp->photo_get($photoId, $k, $p);
            // A manager can still read a hidden photo, but nobody posts one.
            if ($photo === null || empty($photo['CanPost'])) {
                $this->impDeny('Imp/studio/' . $scope['token'], 'This photo is no longer available.');
                return;
            }
        }
        $this->data['Photo']   = $photo;
        // A saved post to reopen; gone or not this scope's: the studio says so and opens empty.
        $this->data['SavedPost'] = null;
        $designId = is_scalar($_GET['design'] ?? null) ? (int) $_GET['design'] : 0;
        if ($designId > 0) {
            $saved = $this->Imp->post_get($designId, $k, $p);
            $this->data['SavedPost'] = (int) $saved['Status'] === 0 ? $saved : ['Missing' => true];
        }
        $eventId = max(0, (int) ($_GET['event'] ?? 0));
        if ($eventId === 0 && (int) ($ctx['EventId'] ?? 0) > 0) {
            $eventId = (int) $ctx['EventId'];
        }
        $this->data['EventId'] = $eventId;
        $size = $_GET['size'] ?? '';
        if (is_string($size) && preg_match('/^[a-z0-9_]{1,24}$/', $size)) {
            $this->data['SizeKey'] = $size;
        } else {
            $this->data['SizeKey'] = (string) ($ctx['SizeKey'] ?? '');
        }
        // The no-brand mark (Ruling R44); a brand object on the page wins over it.
        $this->data['Badge']   = $this->studioBadge($k, $p);

        // "Make a post for…": the scope's next events. Amtgard has no calendar of its own.
        $events = [];
        if ($k > 0 || $p > 0) {
            foreach ($this->Imp->events_upcoming($k, $p, 25) as $e) {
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
        $this->studioFacts($k, $p, $eventId);
        // The group lockup beside the badge: rank line + name line.
        $this->data['Wordmark'] = $this->Imp->access_wordmark($k, $p);
        $this->studioPlan($k, $p, array_column($events, 'id'));
    }

    /**
     * What a post can be filled from (Print Studio's own reads): the &event='s
     * facts, whatever its date (EventFacts, or null), and the park with its
     * park days (ParkFacts, or null). Any failure leaves the fields to type in.
     */
    private function studioFacts(int $k, int $p, int $eventId): void
    {
        $this->data['EventFacts'] = null;
        $this->data['ParkFacts'] = null;
        try {
            $this->load_model('ImpPrint');
            if ($eventId > 0) {
                $r = $this->ImpPrint->print_event($k, $p, $eventId);
                $this->data['EventFacts'] = (int) $r['Status'] === 0 ? $r['Event'] : null;
            }
            if ($p > 0) {
                $r = $this->ImpPrint->print_park($k, $p);
                $this->data['ParkFacts'] = (int) $r['Status'] === 0 ? $r['Park'] : null;
            }
        } catch (\Throwable $e) {
            error_log('Posts: no facts to fill from: ' . $e->getMessage());
        }
    }

    /**
     * The Planner's seam into the studio (suite spec §7.4): with &plan= the
     * item's handoff (ImpConfig.plan; null when the item is not attachable
     * from this scope by this viewer), and the scope's planned-item counts
     * for "Make a post for…". The Planner is optional: not shipped, or any
     * failure in it, leaves the studio exactly as it is without a plan.
     *
     * @param list<int> $eventIds
     */
    private function studioPlan(int $k, int $p, array $eventIds): void
    {
        $this->data['PlanHandoff'] = null;
        $this->data['PlannedCounts'] = [];
        if (!$this->Imp->suite_shipped('planner')) {
            return;
        }
        try {
            if (!isset($this->ImpPlan)) {
                $this->load_model('ImpPlan');
            }
            $planId = is_scalar($_GET['plan'] ?? null) ? (int) $_GET['plan'] : 0;
            if ($planId > 0) {
                $replace = is_scalar($_GET['replace'] ?? null) ? max(0, (int) $_GET['replace']) : 0;
                $this->data['PlanHandoff'] = $this->ImpPlan->item_handoff($planId, $k, $p, $replace);
            }
            if ($eventIds !== []) {
                $this->data['PlannedCounts'] = $this->ImpPlan->anchor_planned_counts($k, $p, $eventIds);
            }
        } catch (\Throwable $e) {
            $this->data['PlanHandoff'] = null;
            $this->data['PlannedCounts'] = [];
        }
    }

    /**
     * The studio's badge: the park's heraldry, else its kingdom's, else the
     * Amtgard phoenix (also used for the Amtgard scope). Root-relative, so the
     * canvas always loads it same-origin and never taints.
     *
     * Kept as the no-brand fallback (spec Ruling R44): when the page has a
     * brand object (window.ImpBrand), the studio uses the brand's marks and
     * ignores this; when Brand's resolve failed or Brand is not shipped, the
     * studio opens exactly as before on this badge.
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
    // queues — managers: donated photos, share requests (kingdom-level scopes) and takedowns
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
        $r = $this->Imp->donation_queue($k, $p);
        $this->data['Donations'] = (int) $r['Status'] === 0 ? $r['Donations'] : [];
        $this->data['DeclineReasons'] = $this->Imp->donation_reasons();
        // What other modules (Planner sign-off, Press Kit publish) wait on. No
        // 20-item cut: the page's own three kinds are dropped after the merge, so a
        // capped list could lose every module item behind a long queue.
        $r = $this->Imp->suite_needs_you($k, $p, self::OTHER_APPROVALS_LIMIT);
        $this->data['OtherApprovals'] = (int) $r['Status'] === 0
            ? array_values(array_filter($r['Items'], static fn (array $i): bool => !in_array($i['Kind'], ['share', 'takedown', 'donation'], true)))
            : [];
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
        // A park move whose Marketing rows were left behind finishes here
        // (idempotent; nothing to move is a no-op). It never blocks the page.
        $this->data['ParkMove'] = null;
        if ($p > 0 && $this->data['ImpRole'] === 'manager') {
            $r = $this->Imp->access_finish_park_move($p);
            if ((int) $r['Status'] !== 0) {
                $this->data['ParkMove'] = ['Error' => (string) $r['Error']];
            }
        }
        $this->data['Members'] = $this->Imp->access_members($k, $p);
        // The switch is per kingdom/principality (and Amtgard); a park follows its kingdom.
        $this->data['ShowEnableToggle'] = $this->Imp->access_can_toggle($this->impUid(), $k, $p);
        $this->data['Enabled'] = (bool) $scope['enabled'];
        // ORK admins, on Amtgard's page: the server setting every printed QR code depends on.
        $this->data['UnfixedBase'] = $k === 0 && $this->data['ImpIsAdmin'] ? $this->Imp->suite_unfixed_base() : null;
        $review = null;
        if (!empty($scope['enabled'])) {
            $r = $this->Imp->suite_team_review($k, $p);
            if ((int) $r['Status'] === 0) {
                unset($r['Status'], $r['Error']);
                $review = $r;
            }
        }
        $this->data['TeamReview'] = $review;
    }

    // -----------------------------------------------------------------------
    // tags — ORK admins: the tag vocabulary
    // -----------------------------------------------------------------------
    public function tags($p = null)
    {
        if (!$this->require_login('Imp/tags')) {
            return;
        }
        $uid = $this->impUid();
        if (!$this->Imp->access_is_admin($uid)) {
            $this->impDeny('Imp/tags', 'Only ORK administrators can manage photo tags.');
            return;
        }
        $r = $this->Imp->tag_admin_list();
        $scope = $this->Imp->access_resolve_scope('a') + ['enabled' => $this->Imp->access_is_enabled(0, 0)];
        $shell = $this->Imp->suite_page($scope, 'manager', true, 'team', 'tags');
        $this->data['Tags']       = (int) $r['Status'] === 0 ? $r['Tags'] : [];
        $this->data['ImpScope']   = $scope;
        $this->data['ImpRole']    = 'manager';
        $this->data['ImpIsAdmin'] = true;
        $this->data['ImpShell']   = $shell;
        $this->data['ImpScopes']  = $shell['Scopes'];
        $this->data['ImpPending'] = $shell['Pending'];
        $this->data['ImpContext'] = null;
        $this->data['ImpBrand']   = $scope['enabled'] ? $this->Imp->suite_brand(0, 0) : null;
        $this->data['page_title'] = $shell['PageTitle'];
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
    // download — Imp/download/{photoId}
    //
    // The full-size JPEG as an attachment, under file()'s access rule, for
    // active photos only. A credit-required photo leaves with its credit drawn
    // on it, or not at all; any other goes out clean with the credit in the
    // file name. Refusals are the same bare 404 as file().
    // -----------------------------------------------------------------------
    public function download($arg = null)
    {
        $uid = $this->impUid();
        $photoId = preg_match('/^[1-9][0-9]{0,9}$/', trim((string) $arg, '/')) === 1 ? (int) trim((string) $arg, '/') : 0;
        $info = $uid > 0 && $photoId > 0 && $this->Imp->photo_can_serve($uid, $photoId) ? $this->Imp->photo_download_info($photoId) : null;
        $bytes = null;
        if ($info !== null) {
            if ($info['CreditRequired']) {
                $bytes = $this->Imp->media_credited($info['FileKey'], $info['Credit']);
            } else {
                $path = $this->Imp->media_path($info['FileKey'], 'master');
                $data = $path === null ? false : file_get_contents($path);
                $bytes = $data === false ? null : $data;
            }
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Cache-Control: private, no-store');
        if ($bytes === null) {
            http_response_code(404);
            header('Content-Length: 0');
            exit;
        }
        // Letters, digits, spaces and dashes survive; the plain name is for old clients, filename* for the rest.
        $name = trim(mb_substr((string) preg_replace('/[^\p{L}\p{M}\p{N} _-]+/u', '', $info['Title'] . ' - Photo ' . $info['Credit']), 0, 140));
        $name = ($name === '' ? 'photo-' . $photoId : $name) . '.jpg';
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . strlen($bytes));
        header('Content-Disposition: attachment; filename="photo-' . $photoId . '.jpg"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('X-Content-Type-Options: nosniff');
        echo $bytes;
        exit;
    }

    // -----------------------------------------------------------------------
    // file — Imp/file/{photoId}.{size}
    //
    // Streams the bytes only when ImpPhoto::canServe() says the viewer may see
    // them; the thumb and display sizes also go to a photo's donor and the players
    // tagged in it (canServeOwn). Every refusal (logged out, bad argument, no access, hidden,
    // removed, missing file) is the same bare 404, so the endpoint never
    // reveals whether a photo exists.
    // -----------------------------------------------------------------------
    public function file($arg = null)
    {
        $uid = $this->impUid();
        $path = null;
        if ($uid > 0 && preg_match('/^([1-9][0-9]{0,9})\.(thumb|display|master)$/', trim((string) $arg, '/'), $m)
            && in_array($m[2], self::SIZES, true)) {
            $photoId = (int) $m[1];
            if ($this->Imp->photo_can_serve($uid, $photoId)
                || ($m[2] !== 'master' && $this->Imp->photo_can_serve_own($uid, $photoId))) {
                $key = $this->Imp->photo_file_key($photoId);
                $path = $key === null ? null : $this->Imp->media_path($key, $m[2]);
            }
        }

        if ($path === null || !is_file($path) || !is_readable($path)) {
            $this->releaseOutput();
            http_response_code(404);
            header('Cache-Control: no-store');
            header('Content-Length: 0');
            exit;
        }
        // Revalidate the full-size images on every use, so a hidden or removed
        // photo stops showing at once; a grid of thumbnails may cache briefly.
        $cache = $m[2] === 'thumb' ? 'private, max-age=60' : 'private, no-cache';
        $etag = $this->fileEtag($path);
        if ($this->browserHas($etag)) {
            $this->sendNotModified($etag, $cache);
        }
        $this->releaseOutput();
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        header('Content-Type: ' . ($ext === 'webp' ? 'image/webp' : 'image/jpeg'));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: ' . $cache);
        header('ETag: ' . $etag);
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }
}
