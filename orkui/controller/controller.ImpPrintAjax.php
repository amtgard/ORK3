<?php

require_once __DIR__ . '/imp_ajax.php';

/**
 * Controller_ImpPrintAjax — JSON actions for Print Studio (IMP suite module 'print').
 *
 * Envelope (ImpAjaxBase): {status:0, ...} on success; {status:1, error}
 * invalid input; {status:3, error} denied; {status:5, error:'Not logged in.'}.
 *
 * Every action is POST, needs login and the session token (Model_Imp::
 * csrf_token()) in the X-CSRF-Token header (none is exempt). Actions that
 * take `scope` ('a' | 'k{id}' | 'p{id}') need a role there with IMP on; the
 * lib checks again, and rename / delete (no scope) are checked by the lib
 * against the design's own scope. Payloads are print-design §7.2:
 *
 *   events     scope                              -> {events:[{id, detail_id, name, start, end, draft, place}]}
 *   event      scope, event_id, detail_id         -> {event:{id, detail_id, name, draft, past, start, end,
 *                                                     start_time, end_time, place:{name, address, city, province},
 *                                                     fee, host:{park, kingdom, line}, qr_url, heraldry,
 *                                                     next:{detail_id, start}|null, snapshot:{...}}}
 *   park       scope                              -> {park:{id, name, address, city, province, website, ork_url,
 *                                                     days:[{id, recurrence, week_day, week_of_month, month_day,
 *                                                     week_interval, time, purpose, description, online,
 *                                                     alternate, place}]}}
 *   photos     scope, q, page, per (48, max 100)  -> {photos:[{id, title, credit, credit_required, w, h, focal_x,
 *                                                     focal_y, thumb}], total, page, per} (active, visible from scope)
 *   qr         scope, target (JSON object)        -> {qr:{kind, payload, opens, display, fields,
 *                                                     matrix:{q:{n, rows}, m:{n, rows}}, warnings:[{code, message}]}}
 *   link       scope, target, design_id (0 = not saved)
 *                                                 -> {qr:{... as qr, payload: the counted short link, code}, scans}
 *   save       scope, design_id, name, doc (JSON, <= 65535 bytes), rev, template_source_id,
 *              links (JSON: codes made before the first save)
 *                                                 -> {design_id, rev, dropped:[int], updated_at};
 *                                                    a stale rev: {status:1, conflict:true, rev, error}
 *   get        scope, design_id                   -> {design:{id, name, rev, job, product, layout, is_template,
 *                                                     template_source_id, scope, scope_name, updated_at, updated_by,
 *                                                     is_copy, can:{save, rename, delete, template}}, doc,
 *                                                     photos:{"id":{ImpPhoto::get keys}}, dropped:[int],
 *                                                     event|null, event_gone, event_changes:[{field, from, to}], scans}
 *   list       scope                              -> {designs:[{id, name, job, product, layout, event_id, event_name,
 *                                                     is_template, updated_at, updated_by, rev, scans, doc,
 *                                                     can:{rename, delete, template}}]}
 *   templates  scope                              -> {templates:[{id, name, job, product, layout, doc, from_token,
 *                                                     from_name, own}]} (enabled ancestors' first, nearest first,
 *                                                     then the scope's own)
 *   rename     design_id, name                    -> {name}
 *   delete     design_id                          -> {}
 *   template   design_id, on (1|0)                -> {is_template} (managers of the design's scope)
 *   duplicate  scope, design_id                   -> {design_id, next:{detail_id, start}|null}
 *
 * Photo detail and the export-time availability check reuse ImpAjax/photo;
 * photo bytes come from Imp/file/{id}.{thumb|display|master}.
 */
class Controller_ImpPrintAjax extends Controller
{
    use ImpAjaxBase;

    private const PER_DEFAULT = 48;

    private const PER_MAX = 100;

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Imp');
        $this->load_model('ImpPrint');
        $this->requireCsrf(strtolower((string) $this->method));
    }

    // -----------------------------------------------------------------------
    // Helpers (the rest come from ImpAjaxBase)
    // -----------------------------------------------------------------------

    /** The scope as [k, p]. */
    private function kp(array $scope): array
    {
        return [(int) $scope['kingdom_id'], (int) $scope['park_id']];
    }

    private function eventOut(array $e): array
    {
        $place = is_array($e['Place'] ?? null) ? $e['Place'] : [];
        $host = is_array($e['Host'] ?? null) ? $e['Host'] : [];
        $next = is_array($e['Next'] ?? null) ? $e['Next'] : null;
        return [
            'id'         => (int) ($e['EventId'] ?? 0),
            'detail_id'  => (int) ($e['DetailId'] ?? 0),
            'name'       => (string) ($e['Name'] ?? ''),
            'draft'      => (bool) ($e['IsDraft'] ?? false),
            'past'       => (bool) ($e['IsPast'] ?? false),
            'start'      => (string) ($e['Start'] ?? ''),
            'end'        => (string) ($e['End'] ?? ''),
            'start_time' => (string) ($e['StartTime'] ?? ''),
            'end_time'   => (string) ($e['EndTime'] ?? ''),
            'place'      => [
                'name'     => (string) ($place['Name'] ?? ''),
                'address'  => (string) ($place['Address'] ?? ''),
                'city'     => (string) ($place['City'] ?? ''),
                'province' => (string) ($place['Province'] ?? ''),
            ],
            'fee'        => isset($e['Fee']) ? (float) $e['Fee'] : null,
            'host'       => [
                'park'    => (string) ($host['Park'] ?? ''),
                'kingdom' => (string) ($host['Kingdom'] ?? ''),
                'line'    => (string) ($host['Line'] ?? ''),
            ],
            'qr_url'     => (string) ($e['QrUrl'] ?? ''),
            'heraldry'   => (string) ($e['Heraldry'] ?? ''),
            'next'       => $next === null ? null : ['detail_id' => (int) ($next['DetailId'] ?? 0), 'start' => (string) ($next['Start'] ?? '')],
            'snapshot'   => is_array($e['Snapshot'] ?? null) ? $e['Snapshot'] : (object) [],
        ];
    }

    private function thumbUrl(int $photoId): string
    {
        return UIR . 'Imp/file/' . $photoId . '.thumb';
    }

    // -----------------------------------------------------------------------
    // events / event / park — fill
    // -----------------------------------------------------------------------
    public function events($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $r = $this->ok($this->ImpPrint->print_events($k, $pk));
        $events = array_map(static fn (array $e): array => [
            'id'        => (int) $e['EventId'],
            'detail_id' => (int) $e['DetailId'],
            'name'      => (string) $e['Name'],
            'start'     => (string) $e['Start'],
            'end'       => (string) $e['End'],
            'draft'     => (bool) $e['IsDraft'],
            'place'     => (string) $e['Place'],
        ], $r['Events']);
        $this->jsonOut(['status' => 0, 'events' => $events]);
    }

    public function event($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $r = $this->ok($this->ImpPrint->print_event($k, $pk, $this->intPost('event_id'), $this->intPost('detail_id')));
        $this->jsonOut(['status' => 0, 'event' => $this->eventOut($r['Event'])]);
    }

    public function park($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $park = $this->ok($this->ImpPrint->print_park($k, $pk))['Park'];
        $days = array_map(static fn (array $d): array => [
            'id'            => (int) $d['ParkDayId'],
            'recurrence'    => (string) $d['Recurrence'],
            'week_day'      => (string) $d['WeekDay'],
            'week_of_month' => (int) $d['WeekOfMonth'],
            'month_day'     => (int) $d['MonthDay'],
            'week_interval' => (int) $d['WeekInterval'],
            'time'          => (string) $d['Time'],
            'purpose'       => (string) $d['Purpose'],
            'description'   => (string) $d['Description'],
            'online'        => (bool) $d['Online'],
            'alternate'     => (bool) $d['Alternate'],
            'place'         => (string) $d['Place'],
        ], $park['Days']);
        $this->jsonOut(['status' => 0, 'park' => [
            'id'       => (int) $park['ParkId'],
            'name'     => (string) $park['Name'],
            'address'  => (string) $park['Address'],
            'city'     => (string) $park['City'],
            'province' => (string) $park['Province'],
            'website'  => (string) $park['Website'],
            'ork_url'  => (string) $park['OrkUrl'],
            'days'     => $days,
        ]]);
    }

    // -----------------------------------------------------------------------
    // photos — active library photos visible from the scope
    // -----------------------------------------------------------------------
    public function photos($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $page = max(1, $this->intPost('page'));
        $per = $this->intPost('per');
        $per = $per > 0 ? min(self::PER_MAX, $per) : self::PER_DEFAULT;
        $r = $this->ok($this->Imp->photo_search($k, $pk, ['q' => $this->strPost('q')], $page, $per));
        $photos = array_map(fn (array $ph): array => [
            'id'              => (int) $ph['PhotoId'],
            'title'           => (string) $ph['Title'],
            'credit'          => (string) $ph['Credit'],
            'credit_required' => (bool) $ph['CreditRequired'],
            'w'               => (int) $ph['Width'],
            'h'               => (int) $ph['Height'],
            'focal_x'         => (float) $ph['FocalX'],
            'focal_y'         => (float) $ph['FocalY'],
            'thumb'           => $this->thumbUrl((int) $ph['PhotoId']),
        ], $r['Photos']);
        $this->jsonOut(['status' => 0, 'photos' => $photos, 'total' => (int) $r['Total'], 'page' => $page, 'per' => $per]);
    }

    // -----------------------------------------------------------------------
    // qr — the code for one target
    // -----------------------------------------------------------------------
    public function qr($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $this->jsonOut(['status' => 0, 'qr' => $this->qrOut($this->ok($this->ImpPrint->print_qr($k, $pk, $this->jsonPost('target', [], 2000)))['Qr'])]);
    }

    /** The code as it prints: a counted short link, made when a design is saved or downloaded. */
    public function link($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $r = $this->ok($this->ImpPrint->print_link($k, $pk, $this->jsonPost('target', [], 2000), $this->intPost('design_id')));
        $this->jsonOut(['status' => 0, 'qr' => $this->qrOut($r['Qr']), 'scans' => $r['Scans']]);
    }

    private function qrOut(array $q): array
    {
        $matrix = static fn (array $m): array => ['n' => (int) ($m['n'] ?? 0), 'rows' => array_values((array) ($m['rows'] ?? []))];
        $warnings = [];
        foreach ((array) ($q['Warnings'] ?? []) as $w) {
            $w = (array) $w;
            $warnings[] = ['code' => (string) ($w['Code'] ?? ''), 'message' => (string) ($w['Message'] ?? '')];
        }
        return [
            'kind'     => (string) $q['Kind'],
            'payload'  => (string) $q['Payload'],
            'opens'    => (string) $q['Opens'],
            'display'  => (string) $q['Display'],
            'fields'   => is_array($q['Fields'] ?? null) && $q['Fields'] !== [] ? $q['Fields'] : (object) [],
            'matrix'   => ['q' => $matrix((array) $q['Matrix']['q']), 'm' => $matrix((array) $q['Matrix']['m'])],
            'warnings' => $warnings,
            'code'     => (string) ($q['Code'] ?? ''),
        ];
    }

    // -----------------------------------------------------------------------
    // save — create or update; a stale rev is a conflict, never an overwrite
    // -----------------------------------------------------------------------
    public function save($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $r = $this->ImpPrint->design_save($k, $pk, [
            'DesignId'         => $this->intPost('design_id'),
            'Name'             => $this->strPost('name'),
            'Doc'              => $this->jsonPost('doc', [], 65535),
            'Rev'              => $this->intPost('rev'),
            'TemplateSourceId' => $this->intPost('template_source_id'),
            'Links'            => $this->jsonPost('links', [], 2000),
        ]);
        if (!empty($r['Conflict'])) {
            $this->jsonOut(['status' => 1, 'conflict' => true, 'rev' => (int) $r['Rev'], 'error' => (string) $r['Error']]);
        }
        $r = $this->ok($r);
        $this->jsonOut([
            'status'     => 0,
            'design_id'  => (int) $r['DesignId'],
            'rev'        => (int) $r['Rev'],
            'dropped'    => array_values(array_map('intval', (array) $r['Dropped'])),
            'updated_at' => (string) $r['UpdatedAt'],
        ]);
    }

    // -----------------------------------------------------------------------
    // get / list — reads
    // -----------------------------------------------------------------------
    public function get($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $r = $this->ok($this->ImpPrint->design_get($this->intPost('design_id'), $k, $pk));
        $d = $r['Design'];
        $photos = [];
        foreach ((array) $r['Photos'] as $id => $ph) {
            $photos[(string) $id] = $ph;
        }
        $changes = array_map(static fn (array $c): array => [
            'field' => (string) $c['Field'],
            'from'  => (string) $c['From'],
            'to'    => (string) $c['To'],
        ], (array) $r['EventChanges']);
        $this->jsonOut([
            'status'        => 0,
            'design'        => [
                'id'                 => (int) $d['DesignId'],
                'name'               => (string) $d['Name'],
                'rev'                => (int) $d['Rev'],
                'job'                => (string) $d['Job'],
                'product'            => (string) $d['Product'],
                'layout'             => (string) $d['Layout'],
                'is_template'        => (bool) $d['IsTemplate'],
                'template_source_id' => (int) $d['TemplateSourceId'],
                'scope'              => (string) $d['ScopeToken'],
                'scope_name'         => (string) $d['ScopeName'],
                'updated_at'         => (string) $d['UpdatedAt'],
                'updated_by'         => (string) $d['UpdatedBy'],
                'is_copy'            => (bool) $d['IsCopy'],
                'can'                => [
                    'save'     => (bool) $d['Can']['Save'],
                    'rename'   => (bool) $d['Can']['Rename'],
                    'delete'   => (bool) $d['Can']['Delete'],
                    'template' => (bool) $d['Can']['Template'],
                ],
            ],
            'doc'           => is_array($r['Doc']) && $r['Doc'] !== [] ? $r['Doc'] : (object) [],
            'photos'        => (object) $photos,
            'dropped'       => array_values(array_map('intval', (array) $r['Dropped'])),
            'event'         => is_array($r['Event'] ?? null) ? $this->eventOut($r['Event']) : null,
            'event_gone'    => (bool) $r['EventGone'],
            'event_changes' => $changes,
            'scans'         => $r['Scans'],
        ]);
    }

    public function list($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $r = $this->ok($this->ImpPrint->design_list($k, $pk));
        $designs = array_map(static fn (array $d): array => [
            'id'          => (int) $d['DesignId'],
            'name'        => (string) $d['Name'],
            'job'         => (string) $d['Job'],
            'product'     => (string) $d['Product'],
            'layout'      => (string) $d['Layout'],
            'event_id'    => (int) $d['EventId'],
            'event_name'  => (string) $d['EventName'],
            'is_template' => (bool) $d['IsTemplate'],
            'updated_at'  => (string) $d['UpdatedAt'],
            'updated_by'  => (string) $d['UpdatedBy'],
            'rev'         => (int) $d['Rev'],
            'scans'       => $d['Scans'],
            'doc'         => is_array($d['Doc']) && $d['Doc'] !== [] ? $d['Doc'] : (object) [],
            'can'         => [
                'rename'   => (bool) $d['Can']['Rename'],
                'delete'   => (bool) $d['Can']['Delete'],
                'template' => (bool) $d['Can']['Template'],
            ],
        ], $r['Designs']);
        $this->jsonOut(['status' => 0, 'designs' => $designs]);
    }

    public function templates($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $r = $this->ok($this->ImpPrint->design_templates($k, $pk));
        $templates = array_map(static fn (array $t): array => [
            'id'         => (int) $t['DesignId'],
            'name'       => (string) $t['Name'],
            'job'        => (string) $t['Job'],
            'product'    => (string) $t['Product'],
            'layout'     => (string) $t['Layout'],
            'doc'        => is_array($t['Doc']) && $t['Doc'] !== [] ? $t['Doc'] : (object) [],
            'from_token' => (string) $t['FromToken'],
            'from_name'  => (string) $t['FromName'],
            'own'        => (bool) $t['Own'],
        ], $r['Templates']);
        $this->jsonOut(['status' => 0, 'templates' => $templates]);
    }

    // -----------------------------------------------------------------------
    // rename / delete / template / duplicate
    // -----------------------------------------------------------------------
    public function rename($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->ImpPrint->design_rename($this->intPost('design_id'), $this->strPost('name')));
        $this->jsonOut(['status' => 0, 'name' => (string) $r['Name']]);
    }

    public function delete($p = null)
    {
        $this->requireLogin();
        $this->ok($this->ImpPrint->design_delete($this->intPost('design_id')));
        $this->jsonOut(['status' => 0]);
    }

    public function template($p = null)
    {
        $this->requireLogin();
        $r = $this->ok($this->ImpPrint->design_set_template($this->intPost('design_id'), $this->boolPost('on')));
        $this->jsonOut(['status' => 0, 'is_template' => (bool) $r['IsTemplate']]);
    }

    public function duplicate($p = null)
    {
        $uid = $this->requireLogin();
        [$k, $pk] = $this->kp($this->requireScope($uid));
        $r = $this->ok($this->ImpPrint->design_duplicate($this->intPost('design_id'), $k, $pk));
        $next = is_array($r['Next'] ?? null) ? $r['Next'] : null;
        $this->jsonOut([
            'status'    => 0,
            'design_id' => (int) $r['DesignId'],
            'next'      => $next === null ? null : ['detail_id' => (int) ($next['DetailId'] ?? 0), 'start' => (string) ($next['Start'] ?? '')],
        ]);
    }
}
