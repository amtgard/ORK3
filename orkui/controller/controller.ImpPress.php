<?php

require_once __DIR__ . '/imp_page.php';

/**
 * Controller_ImpPress — Press Kit & Downloads page routes (IMP suite module 'press').
 *
 * Team pages (the shared ImpPage::impGate(): login, module shipped, role at the scope, IMP on):
 *   Route=ImpPress[/index]                    no scope: the viewer's first Press page, else the Marketing landing
 *   Route=ImpPress/index/{s}                  the team view (page 'kit')
 *   Route=ImpPress/edit/{s}&item={id}         one item (the hidden 'edit' page; the sub-nav shows Kit)
 *   Route=ImpPress/edit/{s}&new={factsheet|release|statement}[&date=Y-m-d][&plan={id}][&event={id}]
 *                                             &plan= (the Planner's press deep link) carries the
 *                                             Planner's handoff when the Planner is shipped;
 *                                             &event= starts a release about one of the scope's
 *                                             events (S-SHOULD-4)
 *
 * Public pages (no login; anything short of a live page is the bare 404):
 *   Route=ImpPress/kit/{s}                    the public press page
 *   Route=ImpPress/read/{itemId}[&preview=1]  one release, statement or fact sheet, per its audience
 *   Route=ImpPress/downloads/{s}              Players downloads: any signed-in player. A viewer with a
 *                                             role at the scope sees it in the Marketing shell; anyone
 *                                             else gets the public page chrome (ImpPublicChrome)
 *   Route=ImpPress/pressuse                   the Press Use text
 *
 * Bytes (access-checked by ImpPressPublic; every refusal is the same bare 404):
 *   Route=ImpPress/file/{itemId}[.v{n}]       a document or graphic version
 *   Route=ImpPress/photo/{itemId}.{thumb|web|hires}
 *   Route=ImpPress/logo/{s}.{logoKey}.{variantKey}
 *
 * {s} is one route segment: 'a' (Amtgard), 'k{id}' or 'p{id}'. There is no
 * ImpPress/pdf route (spec §5.6: no generated PDF in this release).
 *
 * The controller holds no rules: every decision is the lib's, reached through
 * Model_ImpPress. Mutations live in Controller_ImpPressAjax. Every helper is
 * protected or private: the router calls any public method as an action.
 */
class Controller_ImpPress extends Controller
{
    use ImpPage;

    /** {itemId} or {itemId}.v{n} */
    public const FILE_ARG = '/^([1-9][0-9]{0,9})(?:\.v([1-9][0-9]{0,4}))?$/';

    /** {itemId}.{thumb|web|hires} */
    public const PHOTO_ARG = '/^([1-9][0-9]{0,9})\.(thumb|web|hires)$/';

    /** {scope token}.{logoKey}.{variantKey} */
    public const LOGO_ARG = '/^(a|[kp][1-9][0-9]{0,9})\.([a-z0-9-]{1,40})\.([a-z0-9-]{1,40})$/';

    private const ITEM_ARG = '/^[1-9][0-9]{0,9}$/';

    /** Text types the editor makes. There is no About item: About is Brand's (spec §5.6). */
    private const NEW_TYPES = ['factsheet', 'release', 'statement'];

    private const E_GONE = 'This item is no longer available.';
    private const E_NEW = 'That kind of press kit item cannot be made here.';
    private const E_NO_DOWNLOADS = 'There are no downloads here.';

    /** An event release stays on the press page this long after the event ends (presskit-design §7.1). */
    private const EVENT_SHOW_DAYS = 30;

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id); // loads Model_ImpPress into $this->ImpPress
        $this->impBoot();
    }

    // -----------------------------------------------------------------------
    // index — the team view. No token: the module's landing.
    // -----------------------------------------------------------------------
    public function index($token = null)
    {
        if (trim((string) $token, '/') === '') {
            $this->impLanding('press');
            return;
        }
        $scope = $this->impGate('ImpPress/index', $token, 'press', 'kit');
        if ($scope === null) {
            return;
        }
        [$k, $p] = [(int) $scope['kingdom_id'], (int) $scope['park_id']];
        $t = (string) $scope['token'];

        // Before listing (spec §7.8, R46): a design PDF whose photo was removed while the
        // takedown hook missed it loses its file now; and a reign change since the last
        // visit is recorded (R20), so items naming officers come up for review. Neither
        // may stop the page.
        try {
            $this->ImpPress->item_reconcile_removed($k, $p);
        } catch (\Throwable $e) {
            error_log('Controller_ImpPress::index reconcile: ' . $e->getMessage());
        }
        try {
            $this->ImpPress->kit_sync_officers($k, $p);
        } catch (\Throwable $e) {
            error_log('Controller_ImpPress::index officers: ' . $e->getMessage());
        }

        $list = $this->ImpPress->item_team_list($k, $p);
        if ((int) $list['Status'] !== 0) {
            $this->impDeny('ImpPress/index/' . $t, (string) $list['Error']);
            return;
        }
        $kit = $this->ImpPress->kit_get($k, $p);
        if ((int) $kit['Status'] !== 0) {
            $this->impDeny('ImpPress/index/' . $t, (string) $kit['Error']);
            return;
        }
        unset($kit['Status'], $kit['Error']);

        $this->template = '../revised-frontend/ImpPress_index.tpl';
        $this->data['Kit']               = $kit;
        $this->data['Checklist']         = $this->ImpPress->kit_checklist($k, $p);
        $this->data['Items']             = $list['Items'];
        $this->data['Inherited']         = $list['Inherited'];
        $this->data['ImpPressAttention'] = $this->ImpPress->item_attention($k, $p);
        $this->data['PublicUrl']         = $this->Imp->suite_public_url('ImpPress/kit/' . $t);
        $this->data['DownloadsUrl']      = $this->Imp->suite_public_url('ImpPress/downloads/' . $t);
        $this->data['PressUseVersion']   = $this->ImpPress->consent_version();
        $this->data['Assets']            = $this->ImpPress->press_assets($k, $p);
        $this->data['IsManager']         = ($this->data['ImpRole'] ?? '') === 'manager';
    }

    // -----------------------------------------------------------------------
    // edit — one item, or a new text item (the hidden 'edit' page)
    // -----------------------------------------------------------------------
    public function edit($token = null)
    {
        $scope = $this->impGate('ImpPress/edit', $token, 'press', 'kit');
        if ($scope === null) {
            return;
        }
        $this->impContext($scope, 'press');
        [$k, $p] = [(int) $scope['kingdom_id'], (int) $scope['park_id']];
        $back = 'ImpPress/edit/' . $scope['token'];

        $item = null;
        $type = '';
        $itemId = $this->queryInt('item');
        if ($itemId > 0) {
            $item = $this->ImpPress->item_get($itemId, $k, $p);
            if ($item === null) {
                $this->impDeny($back, self::E_GONE);
                return;
            }
            $type = (string) $item['Type'];
        } else {
            $type = $this->queryStr('new');
            if (!in_array($type, self::NEW_TYPES, true)) {
                $this->impDeny($back, $itemId === 0 && $type === '' ? self::E_GONE : self::E_NEW);
                return;
            }
            // A singleton that already exists opens in place of a second one.
            $item = $this->existingSingleton($k, $p, $type);
        }

        // A release about one of the scope's events: its starter words (S-SHOULD-4).
        $prefill = null;
        $prefillError = '';
        $eventId = $this->queryInt('event');
        if ($item === null && $type === 'release' && $eventId > 0) {
            $ev = $this->ImpPress->kit_event_prefill($k, $p, $eventId);
            if ((int) $ev['Status'] === 0 && is_array($ev['Event'] ?? null)) {
                $prefill = self::releasePrefill($ev['Event']);
            } else {
                $prefillError = (string) $ev['Error'];
            }
        }

        $this->template = '../revised-frontend/ImpPress_edit.tpl';
        $this->data['Prefill']      = $prefill;
        $this->data['PrefillError'] = $prefillError;
        $this->data['Email']        = $item !== null && $type === 'release' ? $this->ImpPress->item_email((int) $item['ItemId']) : null;
        $this->data['Item']      = $item;
        $this->data['Type']      = $type;
        $this->data['IsNew']     = $item === null;
        $this->data['Date']      = $this->queryDate('date');
        $this->data['Plan']      = $this->queryInt('plan');
        $this->data['PlanHandoff'] = $this->planHandoff($this->data['Plan'], $k, $p);
        $this->data['PlanUses']  = $item !== null ? $this->planUses((int) $item['ItemId']) : [];
        $this->data['IsManager'] = ($this->data['ImpRole'] ?? '') === 'manager';
        $this->data['PressUseVersion'] = $this->ImpPress->consent_version();
    }

    // -----------------------------------------------------------------------
    // kit — the public press page. No login.
    // -----------------------------------------------------------------------
    public function kit($token = null)
    {
        $scope = $this->Imp->access_resolve_scope(trim((string) $token, '/'));
        $kit = $scope === null ? null : $this->ImpPress->public_kit((int) $scope['kingdom_id'], (int) $scope['park_id']);
        if ($kit === null) {
            $this->notFound();
            return;
        }
        $this->template = '../revised-frontend/ImpPress_kit.tpl';
        $this->data['Kit'] = $kit;
        $this->data['og'] = is_array($kit['Og'] ?? null) ? $kit['Og'] : [];
        $this->data['page_title'] = (string) ($kit['Scope']['name'] ?? '') . ' — Press kit';
    }

    // -----------------------------------------------------------------------
    // read — one release, statement or fact sheet, per its audience
    // -----------------------------------------------------------------------
    public function read($itemId = null)
    {
        $arg = trim((string) $itemId, '/');
        $read = preg_match(self::ITEM_ARG, $arg) === 1
            ? $this->ImpPress->public_item((int) $arg, $this->queryStr('preview') === '1')
            : null;
        if ($read === null) {
            $this->notFound();
            return;
        }
        $this->template = '../revised-frontend/ImpPress_read.tpl';
        $this->data['Read'] = $read;
        $this->data['og'] = is_array($read['Og'] ?? null) ? $read['Og'] : [];
        $this->data['page_title'] = (string) ($read['Item']['Title'] ?? 'Press kit');
        // Plan Ruling P16: only a public, published read page may be indexed.
        $this->data['no_index'] = !empty($read['Preview']) || (string) ($read['Item']['Audience'] ?? '') !== 'public';
    }

    // -----------------------------------------------------------------------
    // downloads — Players downloads: any signed-in player, two frames
    // -----------------------------------------------------------------------
    public function downloads($token = null)
    {
        $t = trim((string) $token, '/');
        $route = 'ImpPress/downloads' . ($t !== '' ? '/' . $t : '');
        if (!$this->require_login($route)) {
            return;
        }
        $uid = $this->impUid();
        $scope = $this->Imp->access_resolve_scope($t);
        if ($scope === null || !$this->Imp->suite_shipped('press')) {
            $this->impDeny($route, self::E_NO_DOWNLOADS);
            return;
        }
        $dl = $this->ImpPress->public_downloads((int) $scope['kingdom_id'], (int) $scope['park_id']);
        if ((int) $dl['Status'] !== 0) {
            $this->impDeny($route, self::E_NO_DOWNLOADS);
            return;
        }

        $role = $this->Imp->access_check_scope($uid, $t, 'view');
        if ((int) $role['Status'] === 0) {
            if ($this->impGate('ImpPress/downloads', $t, 'press', 'downloads') === null) {
                return;
            }
        } else {
            $this->data['ImpPublicChrome'] = true;
            $this->data['page_title'] = (string) ($dl['Scope']['name'] ?? '') . ' — Downloads';
        }
        unset($dl['Status'], $dl['Error']);
        $this->template = '../revised-frontend/ImpPress_downloads.tpl';
        $this->data['Downloads'] = $dl;
        $this->data['no_index'] = true;
    }

    // -----------------------------------------------------------------------
    // pressuse — the Press Use text (mirrors Imp/release)
    // -----------------------------------------------------------------------
    public function pressuse($p = null)
    {
        $this->data['page_title'] = 'Amtgard Press Use';
        $path = DIR_BASENAME . 'docs/legal/amtgard-press-use-v1.md';
        if (!is_readable($path)) {
            $this->data['PressUseHtml'] = '';
            $this->data['PressUseToc']  = [];
            $this->data['Error']        = 'The press use text is missing from this installation.';
        } else {
            require_once DIR_SYSTEM . 'lib/ork3/class.GuideDoc.php';
            $doc = GuideDoc::render((string) file_get_contents($path));
            $this->data['PressUseHtml'] = $doc['html'];
            $this->data['PressUseToc']  = $doc['toc'];
        }
        $this->data['PressUseVersion'] = $this->ImpPress->consent_version();
        $this->template = '../revised-frontend/ImpPress_pressuse.tpl';
    }

    // -----------------------------------------------------------------------
    // file — {itemId}[.v{n}]: a document or graphic version
    // -----------------------------------------------------------------------
    public function file($arg = null)
    {
        $f = null;
        if (preg_match(self::FILE_ARG, trim((string) $arg, '/'), $m)) {
            $f = $this->ImpPress->file_for((int) $m[1], isset($m[2]) ? (int) $m[2] : 0);
        }
        if ($f === null || !is_file((string) $f['Path']) || !is_readable((string) $f['Path'])) {
            $this->notFound();
            return;
        }
        $this->ImpPress->count_download((int) $f['ItemId'], (int) $f['VersionNo'], $this->userAgent());
        $this->sendFile(
            $this->ImpPress->media_headers((string) $f['Kind'], (string) $f['Name'], (int) filesize((string) $f['Path'])),
            (string) $f['Path']
        );
    }

    // -----------------------------------------------------------------------
    // photo — {itemId}.{thumb|web|hires}: a press photo's bytes
    // -----------------------------------------------------------------------
    public function photo($arg = null)
    {
        $ph = null;
        $variant = '';
        if (preg_match(self::PHOTO_ARG, trim((string) $arg, '/'), $m)) {
            $variant = $m[2];
            $ph = $this->ImpPress->photo_for((int) $m[1], $variant);
        }
        if ($ph === null) {
            $this->notFound();
            return;
        }
        if ($variant !== 'thumb') {
            $this->ImpPress->count_download((int) $ph['ItemId'], 0, $this->userAgent());
        }
        $bytes = (string) $ph['Bytes'];
        $headers = [
            'Content-Type: ' . (string) $ph['Mime'],
            'Content-Length: ' . strlen($bytes),
            'X-Content-Type-Options: nosniff',
            'Cache-Control: no-cache',
        ];
        if (empty($ph['Inline'])) {
            $headers[] = 'Content-Disposition: attachment; filename="' . self::safeName((string) $ph['Name']) . '"';
        }
        $this->sendBytes($headers, $bytes);
    }

    // -----------------------------------------------------------------------
    // logo — {s}.{logoKey}.{variantKey}: one logo variant the press page shows
    // -----------------------------------------------------------------------
    public function logo($arg = null)
    {
        $l = null;
        if (preg_match(self::LOGO_ARG, trim((string) $arg, '/'), $m)) {
            $scope = $this->Imp->access_resolve_scope($m[1]);
            if ($scope !== null) {
                $l = $this->ImpPress->logo_for((int) $scope['kingdom_id'], (int) $scope['park_id'], $m[2], $m[3]);
            }
        }
        if ($l === null || !is_file((string) $l['Path']) || !is_readable((string) $l['Path'])) {
            $this->notFound();
            return;
        }
        $this->sendFile([
            'Content-Type: ' . (string) $l['Mime'],
            'Content-Length: ' . (int) filesize((string) $l['Path']),
            'X-Content-Type-Options: nosniff',
            'Cache-Control: no-cache',
            'Content-Disposition: attachment; filename="' . self::safeName((string) $l['Name']) . '"',
        ], (string) $l['Path']);
    }

    // -----------------------------------------------------------------------
    // Responses (protected: a test probe replaces them; never a route)
    // -----------------------------------------------------------------------

    /** The one refusal of every public and byte route: a bare 404 that says nothing. */
    protected function notFound(): void
    {
        $this->releaseOutput();
        http_response_code(404);
        header('Cache-Control: no-store');
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not found.';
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

    /** Release the session lock, clear buffers, send $headers and $bytes. */
    protected function sendBytes(array $headers, string $bytes): void
    {
        $this->releaseOutput();
        foreach ($headers as $h) {
            header((string) $h);
        }
        echo $bytes;
        exit;
    }

    // -----------------------------------------------------------------------
    // Helpers (private: never a route)
    // -----------------------------------------------------------------------

    private function releaseOutput(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }

    private function userAgent(): string
    {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        return is_string($ua) ? $ua : '';
    }

    /**
     * The Planner's handoff for plan item $planId opened at [k,p] (spec §7.4,
     * Press deep link): Model_ImpPlan::item_handoff() when the Planner is
     * shipped, else null. Null too when the item is not attachable from here
     * or the Planner fails: the editor then works as it does without a plan.
     */
    private function planHandoff(int $planId, int $k, int $p): ?array
    {
        if ($planId <= 0 || !$this->Imp->suite_shipped('planner')) {
            return null;
        }
        try {
            if (!isset($this->ImpPlan)) {
                $this->load_model('ImpPlan');
            }
            return $this->ImpPlan->item_handoff($planId, $k, $p);
        } catch (\Throwable $e) {
            error_log('Controller_ImpPress::planHandoff: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * "Used in: Pitch to {outlet}, {date}" (spec §7.7, planner-design §10.1
     * D): Model_ImpPlan::item_kit_uses() — the plan items the viewer may read
     * that link kit item $kitItemId. [] when the Planner is not shipped, and
     * when it fails: the editor never depends on it.
     *
     * @return list<array{ItemId:int, Token:string, Title:string, Outlet:string, Date:string}>
     */
    private function planUses(int $kitItemId): array
    {
        if ($kitItemId <= 0 || !$this->Imp->suite_shipped('planner')) {
            return [];
        }
        try {
            if (!isset($this->ImpPlan)) {
                $this->load_model('ImpPlan');
            }
            return array_values($this->ImpPlan->item_kit_uses($kitItemId));
        } catch (\Throwable $e) {
            error_log('Controller_ImpPress::planUses: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * The starter of a release about $event (ImpPressKit::eventPrefill's
     * Event): headline "{Name} comes to {Place}", dateline today, a first
     * paragraph "{Name} takes place {dates} at {Place}[, {Address}].", and
     * Show until 30 days after the event ends.
     *
     * @return array{EventId:int, DetailId:int, Name:string, FactStrings:list<string>, Headline:string, Date:string, City:string, Body:string, ShowUntil:string}
     */
    private static function releasePrefill(array $event): array
    {
        $name = trim((string) ($event['Name'] ?? ''));
        $place = trim((string) ($event['Place'] ?? ''));
        $address = trim((string) ($event['Address'] ?? ''));
        $start = (string) ($event['Start'] ?? '');
        $end = (string) ($event['End'] ?? '');
        $where = $place !== '' ? ' at ' . $place . ($address !== '' ? ', ' . $address : '') : '';
        $dates = self::dateRange($start, $end);
        $endTs = strtotime($end) ?: 0;
        $startTs = strtotime($start) ?: 0;
        $last = $endTs > $startTs ? $endTs : $startTs;
        return [
            'EventId' => (int) ($event['EventId'] ?? 0),
            // An event IS an event: the release keeps a link to this occurrence.
            'DetailId' => (int) ($event['DetailId'] ?? 0),
            'Name' => $name,
            // The words that came from the ORK, for the editor's highlight layer.
            'FactStrings' => array_values(array_filter([$name, $place, $address, $dates], static fn (string $x): bool => $x !== '')),
            'Headline' => $place !== '' ? $name . ' comes to ' . $place : $name,
            'Date' => date('Y-m-d'),
            'City' => trim((string) ($event['City'] ?? '')),
            'Body' => $name . ' takes place' . ($dates !== '' ? ' ' . $dates : '') . $where . '.',
            'ShowUntil' => $last > 0 ? date('Y-m-d', strtotime('+' . self::EVENT_SHOW_DAYS . ' days', $last)) : '',
        ];
    }

    /**
     * "May 1, 2027", "May 1–3, 2027", "May 30 – June 2, 2027",
     * "December 31, 2027 – January 2, 2028"; '' when the start doesn't parse.
     * An end that doesn't parse or is before the start reads as one day.
     */
    private static function dateRange(string $start, string $end): string
    {
        $s = strtotime($start);
        if ($s === false || $s <= 0 || substr($start, 0, 4) === '0000') {
            return '';
        }
        $e = substr($end, 0, 4) === '0000' ? false : strtotime($end);
        if ($e === false || date('Y-m-d', $e) <= date('Y-m-d', $s)) {
            return date('F j, Y', $s);
        }
        if (date('Y', $s) !== date('Y', $e)) {
            return date('F j, Y', $s) . ' – ' . date('F j, Y', $e);
        }
        if (date('n', $s) !== date('n', $e)) {
            return date('F j', $s) . ' – ' . date('F j, Y', $e);
        }
        return date('F j', $s) . '–' . date('j, Y', $e);
    }

    /** The scope's existing item of a singleton type (the fact sheet), else null. */
    private function existingSingleton(int $k, int $p, string $type): ?array
    {
        if ($type !== 'factsheet') {
            return null;
        }
        $list = $this->ImpPress->item_team_list($k, $p);
        foreach ((int) $list['Status'] === 0 ? $list['Items'] : [] as $row) {
            if ((string) ($row['Type'] ?? '') === $type) {
                return $this->ImpPress->item_get((int) $row['ItemId'], $k, $p);
            }
        }
        return null;
    }

    /** A quoted-filename-safe name: printable ASCII without quotes or backslashes. */
    private static function safeName(string $name): string
    {
        $clean = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
        return $clean === '' ? 'download' : $clean;
    }

    private function queryInt(string $key): int
    {
        $v = $_GET[$key] ?? null;
        if (!is_scalar($v) || !preg_match('/^[0-9]{1,10}$/', trim((string) $v))) {
            return 0;
        }
        return max(0, (int) $v);
    }

    private function queryStr(string $key): string
    {
        $v = $_GET[$key] ?? null;
        return is_scalar($v) ? trim((string) $v) : '';
    }

    /** A real Y-m-d date from the query, else ''. */
    private function queryDate(string $key): string
    {
        $v = $this->queryStr($key);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return '';
        }
        return $v;
    }
}
