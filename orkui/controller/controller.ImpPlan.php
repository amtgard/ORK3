<?php

require_once __DIR__ . '/imp_page.php';

/**
 * Controller_ImpPlan — Marketing Planner page routes (IMP suite module 'planner').
 *
 * Route=ImpPlan[/index]                    no scope: the viewer's first Planner page, else the Marketing landing
 * Route=ImpPlan/index/{s}                  the calendar (page 'plan')
 *     [&view=month|week|list] [&date=Y-m-d] [&rollup=1] [&new=1] [&item={id}]
 *     [&event={event_id}]  opens that event's next occurrence with Plan promotion
 *     [&detail={occurrence id}] [&promote=1]
 * Route=ImpPlan/item/{s}&id={itemId}[&kit=1]                       one item
 *     [&go=image]  straight on to Image Studio for it (a new post saved by Make the image)
 * Route=ImpPlan/item/{s}&new=1[&date][&type][&detail][&campaign]   a new item
 *     [&parkday={id}&day=Y-m-d]  a post about that park day, its words filled in
 * Route=ImpPlan/campaigns/{s}              the scope's campaigns (page 'campaigns')
 * Route=ImpPlan/campaign/{s}&id={id}       one campaign
 * Route=ImpPlan/channels/{s}               the scope's channels and settings (page 'channels', managers)
 * Route=ImpPlan/mine/{s}                   my items in every group (page 'mine'); {s} draws the header
 * Route=ImpPlan/csv/{s}&from=&to=[&status=][&type=][&channel_id=][&assignee_id=][&campaign_id=][&event_detail_id=]
 *                                          the plan as a CSV download (UTF-8 BOM, formula-safe cells)
 * Route=ImpPlan/file/{assetId}.{thumb|full}[&dl=1]   an attachment's bytes
 * Route=ImpPlan/feed/{token40}.ics         a private calendar feed; no login (the token is the key);
 *                                          every refusal is the same bare 404
 *
 * {s} is one route segment: 'a' (Amtgard), 'k{id}' or 'p{id}'. Every page
 * goes through the shared ImpPage::impGate(); this controller has no gate of
 * its own and holds no rules: every decision is the lib's, reached through
 * Model_ImpPlan. Mutations live in Controller_ImpPlanAjax. Every helper is
 * protected or private: the router calls any public method as an action.
 */
class Controller_ImpPlan extends Controller
{
    use ImpPage;

    /** {assetId}.{thumb|full} */
    public const FILE_ARG = '/^([1-9][0-9]{0,9})\.(thumb|full)$/';

    /** {token40}.ics — the lib re-checks everything; this only keeps junk away from it. */
    public const FEED_ARG = '/^[0-9a-f]{40}\.ics$/';

    /** The statuses the CSV route's &status= may name (comma-separated). */
    private const STATUSES = ['draft', 'awaiting_ok', 'ready', 'scheduled', 'posted', 'todo', 'in_progress', 'done', 'skipped'];

    private const VIEWS = ['month', 'week', 'list'];

    private const TYPES = ['social', 'print', 'press', 'listing', 'newsletter', 'in_person', 'other'];

    private const E_ITEM_GONE = 'This item is no longer available.';
    private const E_CAMPAIGN_GONE = 'This campaign is no longer available.';

    /** Days the month grid shows (six weeks). */
    private const GRID_DAYS = 42;

    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id); // loads Model_ImpPlan into $this->ImpPlan
        $this->impBoot();
        $this->data['page_title'] = 'Planner';
    }

    // -----------------------------------------------------------------------
    // index — the calendar. No token: the module's landing.
    // -----------------------------------------------------------------------
    public function index($token = null)
    {
        if (trim((string) $token, '/') === '') {
            $this->impLanding('planner');
            return;
        }
        $scope = $this->impGate('ImpPlan/index', $token, 'planner', 'plan');
        if ($scope === null) {
            return;
        }
        [$k, $p] = [(int) $scope['kingdom_id'], (int) $scope['park_id']];
        $t = (string) $scope['token'];
        $this->ImpPlan->page_boot($k, $p);
        $this->template = '../revised-frontend/ImpPlan_index.tpl';

        // The occurrence to open: &detail= as given, or &event= -> its next occurrence (with promotion).
        $anchor = $this->queryInt('detail');
        $anchorDate = '';
        $eventId = $this->queryInt('event');
        if ($anchor === 0 && $eventId > 0) {
            $next = $this->ImpPlan->event_next_detail($k, $p, $eventId);
            $anchor = (int) $next['DetailId'];
            $anchorDate = (string) $next['Date'];
        }
        $panel = null;
        if ($anchor > 0) {
            $r = $this->ImpPlan->anchor_panel($anchor, $k, $p);
            if ((int) $r['Status'] === 0) {
                $panel = $r['Panel'];
                if ($anchorDate === '' && is_array($panel['Event'] ?? null)) {
                    $anchorDate = substr((string) ($panel['Event']['Start'] ?? ''), 0, 10);
                }
            } else {
                $anchor = 0;
                $anchorDate = '';
            }
        }

        $date = $this->queryDate('date');
        if ($date === '') {
            $date = $anchorDate !== '' ? $anchorDate : date('Y-m-d');
        }
        [$from, $to] = self::gridRange($date);
        $canRollup = $p === 0;
        $rollup = $canRollup && $this->queryInt('rollup') === 1;

        $cal = $this->ImpPlan->calendar_page($k, $p, $from, $to, ['rollup' => $rollup]);
        $settings = $this->ImpPlan->channel_settings($k, $p);
        $settings = (int) $settings['Status'] === 0 ? $settings['Settings'] : null;
        $upNext = $this->ImpPlan->reminder_up_next($k, $p);

        $this->data['PlanBoot'] = [
            'Token'       => $t,
            'View'        => self::member($this->queryStr('view'), self::VIEWS),
            'Date'        => $date,
            'From'        => $from,
            'To'          => $to,
            'Rollup'      => $rollup,
            'CanRollup'   => $canRollup,
            'Calendar'    => (int) $cal['Status'] === 0 ? self::payload($cal) : null,
            'UpNext'      => (int) $upNext['Status'] === 0 ? self::payload($upNext) : null,
            'Settings'    => $settings,
            'Channels'    => $this->channelRows($k, $p, false),
            'People'      => $this->peopleRows($k, $p),
            'Campaigns'   => $this->campaignRows($k, $p),
            'Platforms'   => $this->ImpPlan->channel_platforms(),
            'Onboarding'  => $this->onboarding($k, $p, $settings, $cal),
            'Anchor'      => $anchor,
            'AnchorPanel' => $panel,
            'Promote'     => $anchor > 0 && ($eventId > 0 || $this->queryInt('promote') === 1),
            'NewItem'     => $this->queryInt('new') === 1,
            'OpenItem'    => $this->queryInt('item'),
            'Filters'     => [
                'Campaign' => $this->queryInt('campaign'),
                'Mine'     => $this->queryInt('mine') === 1,
                'Type'     => self::member($this->queryStr('type'), self::TYPES),
            ],
            'IsManager'   => ($this->data['ImpRole'] ?? '') === 'manager',
            'Uid'         => $this->impUid(),
            'Modules'     => $this->modules(),
            'Quiet'       => $rollup ? $this->quiet($k, $p) : null,
            'Feed'        => $this->feedStatus($k, $p),
        ];
    }

    // -----------------------------------------------------------------------
    // item — one item (&id=) or a new one (&new=1)
    // -----------------------------------------------------------------------
    public function item($token = null)
    {
        $scope = $this->impGate('ImpPlan/item', $token, 'planner', 'plan');
        if ($scope === null) {
            return;
        }
        [$k, $p] = [(int) $scope['kingdom_id'], (int) $scope['park_id']];
        $t = (string) $scope['token'];
        $this->ImpPlan->page_boot($k, $p);

        $item = null;
        $access = 'edit';
        $canDelete = false;
        $itemId = $this->queryInt('id');
        $newDefaults = null;
        if ($itemId > 0) {
            $r = $this->ImpPlan->item_get($itemId);
            if ((int) $r['Status'] !== 0) {
                $this->impDeny('ImpPlan/item/' . $t, self::E_ITEM_GONE);
                return;
            }
            $item = $r['Item'];
            $access = (string) $r['Access'];
            $canDelete = (bool) $r['CanDelete'];
            // Editing always happens in the record's own working scope.
            if ($access === 'edit' && ((int) $item['KingdomId'] !== $k || (int) $item['ParkId'] !== $p)) {
                $this->redirect('ImpPlan/item/' . $item['Token'] . '&id=' . $itemId . ($this->queryInt('kit') === 1 ? '&kit=1' : ''));
                return;
            }
        } elseif ($this->queryInt('new') === 1) {
            $newDefaults = [
                'Date'          => $this->queryDate('date'),
                'Type'          => self::member($this->queryStr('type'), self::TYPES),
                'EventDetailId' => $this->queryInt('detail'),
                'CampaignId'    => $this->queryInt('campaign'),
                'ParkdayId'     => 0,
            ] + $this->ImpPlan->item_new_defaults($k, $p);
            $parkday = $this->queryInt('parkday');
            $post = $parkday > 0 ? $this->ImpPlan->anchor_parkday_post($k, $p, $parkday, $this->queryDate('day'), date('Y-m-d')) : null;
            if ($post !== null) {
                $newDefaults = array_filter(['Date' => $newDefaults['Date']]) + $post + ['ParkdayId' => $parkday] + $newDefaults;
                $newDefaults['Type'] = 'social';
                $newDefaults['ParkdayId'] = $parkday;
            }
        } else {
            $this->impDeny('ImpPlan/item/' . $t, self::E_ITEM_GONE);
            return;
        }

        $detailId = $item !== null ? (int) $item['EventDetailId'] : (int) $newDefaults['EventDetailId'];
        $facts = null;
        if ($detailId > 0) {
            $f = $this->ImpPlan->anchor_event_facts($detailId, $k, $p);
            $facts = (int) $f['Status'] === 0 ? $f['Facts'] : null;
        }
        $settings = $this->ImpPlan->channel_settings($k, $p);

        $this->template = '../revised-frontend/ImpPlan_item.tpl';
        $this->data['Item']        = $item;
        $this->data['ItemAccess']  = $access;
        $this->data['CanDelete']   = $canDelete;
        $this->data['NewDefaults'] = $newDefaults;
        $this->data['OpenKit']     = $this->queryInt('kit') === 1;
        $this->data['Channels']    = $this->channelRows($k, $p, false);
        $this->data['People']      = $this->peopleRows($k, $p);
        $this->data['Campaigns']   = $this->campaignRows($k, $p);
        $this->data['Settings']    = (int) $settings['Status'] === 0 ? $settings['Settings'] : null;
        $this->data['EventFacts']  = $facts;
        $this->data['KitPicker']   = $this->ImpPlan->kit_picker($k, $p);
        $this->data['IsManager']   = ($this->data['ImpRole'] ?? '') === 'manager';
        $this->data['impShowRule'] = true;   // the item page shows and attaches images

        // The studio deep links (spec §7.4 item 1), only for an item this viewer can attach to.
        $this->data['StudioUrl'] = '';
        $this->data['PrintUrl']  = '';
        $this->data['PressUrl']  = '';
        $handoff = $item !== null && $access === 'edit' ? $this->ImpPlan->item_handoff($itemId, $k, $p) : null;
        if ($handoff !== null) {
            $size = (string) ($handoff['Sizes'][0]['Key'] ?? '');
            $event = (int) $handoff['EventId'];
            $this->data['StudioUrl'] = $this->url($this->Imp->suite_route('image', $t, ['plan' => $itemId, 'size' => $size, 'event' => $event]));
            $this->data['PrintUrl']  = $this->url($this->Imp->suite_route('print', $t, ['plan' => $itemId, 'format' => (string) $handoff['Format'], 'event' => $event]));
            $this->data['PressUrl']  = $this->url($this->Imp->suite_route('press', $t, [
                'new'  => 'release',
                'date' => (string) $item['Date'],
                'plan' => $itemId,
            ], 'edit'));
            if ($this->queryStr('go') === 'image' && $this->data['StudioUrl'] !== '' && $item['Type'] === 'social') {
                $this->redirect((string) $this->Imp->suite_route('image', $t, ['plan' => $itemId, 'size' => $size, 'event' => $event]));
                return;
            }
        }
        $this->data['EventChoices'] = $access === 'edit' ? $this->eventChoices($k, $p, $detailId, (string) ($facts['Name'] ?? $item['AnchorName'] ?? '')) : [];
    }

    /**
     * The events a post can be about: [{DetailId, Label}], those of the last
     * two weeks and the next six months, soonest first, and the one it is
     * linked to now wherever that falls.
     *
     * @return list<array{DetailId:int, Label:string}>
     */
    private function eventChoices(int $k, int $p, int $linked, string $linkedName): array
    {
        $r = $this->ImpPlan->anchor_list($k, $p, date('Y-m-d', strtotime('-14 days')), date('Y-m-d', strtotime('+183 days')));
        $out = [];
        $found = $linked <= 0;
        foreach ((int) $r['Status'] === 0 ? $r['Events'] : [] as $e) {
            $found = $found || (int) $e['DetailId'] === $linked;
            $out[] = ['DetailId' => (int) $e['DetailId'], 'Label' => $e['Name'] . ' · ' . date('D, M j', (int) strtotime((string) $e['Start']))];
        }
        if (!$found) {
            array_unshift($out, ['DetailId' => $linked, 'Label' => $linkedName !== '' ? $linkedName : 'The linked event']);
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // campaigns — the scope's campaigns
    // -----------------------------------------------------------------------
    public function campaigns($token = null)
    {
        $scope = $this->impGate('ImpPlan/campaigns', $token, 'planner', 'campaigns');
        if ($scope === null) {
            return;
        }
        [$k, $p] = [(int) $scope['kingdom_id'], (int) $scope['park_id']];
        $this->ImpPlan->page_boot($k, $p);
        $r = $this->ImpPlan->campaign_list($k, $p);
        if ((int) $r['Status'] !== 0) {
            $this->impDeny('ImpPlan/campaigns/' . $scope['token'], (string) $r['Error']);
            return;
        }
        $this->template = '../revised-frontend/ImpPlan_campaigns.tpl';
        $this->data['Campaigns'] = $r['Campaigns'];
        $this->data['People']    = $this->peopleRows($k, $p);
        $this->data['IsManager'] = ($this->data['ImpRole'] ?? '') === 'manager';
    }

    // -----------------------------------------------------------------------
    // campaign — one campaign (&id=)
    // -----------------------------------------------------------------------
    public function campaign($token = null)
    {
        $scope = $this->impGate('ImpPlan/campaign', $token, 'planner', 'campaigns');
        if ($scope === null) {
            return;
        }
        [$k, $p] = [(int) $scope['kingdom_id'], (int) $scope['park_id']];
        $t = (string) $scope['token'];
        $this->ImpPlan->page_boot($k, $p);
        $id = $this->queryInt('id');
        $r = $id > 0 ? $this->ImpPlan->campaign_get($id) : ['Status' => 1];
        if ((int) $r['Status'] !== 0) {
            $this->impDeny('ImpPlan/campaign/' . $t, self::E_CAMPAIGN_GONE);
            return;
        }
        $c = $r['Campaign'];
        $access = (string) $r['Access'];
        $own = (string) ($c['Token'] ?? $t);
        if ($access === 'edit' && $own !== $t) {
            $this->redirect('ImpPlan/campaign/' . $own . '&id=' . $id);
            return;
        }
        // The events around the campaign: its range +/- 30 days, a year at most.
        $events = [];
        $start = (string) ($c['StartDate'] ?? '');
        $end = (string) ($c['EndDate'] ?? '');
        if (self::isDate($start) && self::isDate($end)) {
            $from = self::addDays($start, -30);
            $to = min(self::addDays($end, 30), self::addDays($from, 365));
            $a = $this->ImpPlan->anchor_list($k, $p, $from, $to);
            $events = (int) $a['Status'] === 0 ? $a['Events'] : [];
        }
        $this->template = '../revised-frontend/ImpPlan_campaign.tpl';
        $this->data['Campaign']  = $c;
        $this->data['Access']    = $access;
        $results = $this->ImpPlan->campaign_results($id);
        $this->data['Results']   = (int) $results['Status'] === 0 ? self::payload($results) : null;
        $this->data['People']    = $this->peopleRows($k, $p);
        $this->data['Events']    = $events;
        $this->data['IsManager'] = ($this->data['ImpRole'] ?? '') === 'manager';
    }

    // -----------------------------------------------------------------------
    // channels — managers: channels and scope settings
    // -----------------------------------------------------------------------
    public function channels($token = null)
    {
        $scope = $this->impGate('ImpPlan/channels', $token, 'planner', 'channels', 'manage');
        if ($scope === null) {
            return;
        }
        [$k, $p] = [(int) $scope['kingdom_id'], (int) $scope['park_id']];
        $this->ImpPlan->page_boot($k, $p);
        $settings = $this->ImpPlan->channel_settings($k, $p);
        $this->template = '../revised-frontend/ImpPlan_channels.tpl';
        $this->data['Channels']  = $this->channelRows($k, $p, true);
        $this->data['Settings']  = (int) $settings['Status'] === 0 ? $settings['Settings'] : null;
        $this->data['Platforms'] = $this->ImpPlan->channel_platforms();
        $this->data['SizeKeys']  = $this->ImpPlan->channel_size_keys();
        $this->data['People']    = $this->peopleRows($k, $p);
        $series = $this->ImpPlan->series_list($k, $p);
        $this->data['Series']    = (int) $series['Status'] === 0 ? $series['Series'] : [];
    }

    // -----------------------------------------------------------------------
    // mine — my items in every group (PL-S5); {s} is the scope the header draws
    // -----------------------------------------------------------------------
    public function mine($token = null)
    {
        if (trim((string) $token, '/') === '') {
            $this->impLanding('planner');
            return;
        }
        $scope = $this->impGate('ImpPlan/mine', $token, 'planner', 'mine');
        if ($scope === null) {
            return;
        }
        [$k, $p] = [(int) $scope['kingdom_id'], (int) $scope['park_id']];
        $this->ImpPlan->page_boot($k, $p);
        $r = $this->ImpPlan->item_mine();
        $this->template = '../revised-frontend/ImpPlan_mine.tpl';
        $this->data['Groups']    = (int) $r['Status'] === 0 ? $r['Groups'] : [];
        $this->data['Truncated'] = (int) $r['Status'] === 0 && !empty($r['Truncated']);
        $feed = $this->feedStatus($k, $p);
        $this->data['Feed']      = $feed !== null ? $feed['Mine'] : ['On' => false, 'Url' => ''];
    }

    // -----------------------------------------------------------------------
    // csv — the plan of {s} as a download (same filters as the list view)
    // -----------------------------------------------------------------------
    public function csv($token = null)
    {
        $scope = $this->impGate('ImpPlan/csv', $token, 'planner', 'plan');
        if ($scope === null) {
            return;
        }
        [$k, $p] = [(int) $scope['kingdom_id'], (int) $scope['park_id']];
        $filter = [
            'from'   => $this->queryDate('from'),
            'to'     => $this->queryDate('to'),
            'status' => $this->queryList('status', self::STATUSES),
            'type'   => $this->queryList('type', self::TYPES),
        ];
        foreach (['channel_id', 'assignee_id', 'campaign_id', 'event_detail_id'] as $key) {
            if (isset($_GET[$key]) && is_scalar($_GET[$key]) && preg_match('/^-?[0-9]{1,10}$/', trim((string) $_GET[$key]))) {
                $filter[$key] = (int) $_GET[$key];
            }
        }
        $r = $this->ImpPlan->item_csv($k, $p, $filter);
        if ((int) $r['Status'] !== 0) {
            $this->impDeny('ImpPlan/csv/' . $scope['token'], (string) $r['Error']);
            return;
        }
        $this->sendText([
            'Content-Type: text/csv; charset=utf-8',
            'Content-Disposition: attachment; filename="' . self::safeName((string) $r['Filename']) . '"',
            'Cache-Control: private, no-store',
            'X-Content-Type-Options: nosniff',
        ], (string) $r['Csv']);
    }

    // -----------------------------------------------------------------------
    // feed — {token40}.ics: a private calendar feed, read by calendar apps (no session)
    // -----------------------------------------------------------------------
    public function feed($arg = null)
    {
        $arg = strtolower(trim((string) $arg, '/'));
        $ics = preg_match(self::FEED_ARG, $arg) === 1 ? $this->ImpPlan->feed_render($arg) : null;
        if ($ics === null) {
            $this->notFound();
            return;
        }
        $this->sendText([
            'Content-Type: text/calendar; charset=utf-8',
            'Content-Disposition: inline; filename="plan.ics"',
            'Cache-Control: private, no-cache',
            'X-Content-Type-Options: nosniff',
        ], $ics);
    }

    // -----------------------------------------------------------------------
    // file — {assetId}.{thumb|full}[&dl=1]: an attachment's bytes
    // -----------------------------------------------------------------------
    public function file($arg = null)
    {
        $uid = $this->impUid();
        $f = null;
        $m = self::fileArg((string) $arg);
        if ($uid > 0 && $m !== null && $this->ImpPlan->asset_can_serve($uid, $m[0])) {
            $f = $this->ImpPlan->asset_file($m[0], $m[1]);
        }
        if ($f === null || !is_file((string) $f['Path']) || !is_readable((string) $f['Path'])) {
            $this->notFound();
            return;
        }
        $headers = [
            'Content-Type: ' . (string) $f['Mime'],
            'Content-Length: ' . (int) filesize((string) $f['Path']),
            'Cache-Control: private, no-cache',
            'X-Content-Type-Options: nosniff',
        ];
        if ($this->queryInt('dl') === 1 || (string) $f['Mime'] === 'application/pdf') {
            $headers[] = 'Content-Disposition: attachment; filename="' . self::safeName((string) $f['Name']) . '"';
        }
        $this->sendFile($headers, (string) $f['Path']);
    }

    /** [assetId, variant] when $arg is {assetId}.{thumb|full}, else null. */
    protected static function fileArg(string $arg): ?array
    {
        if (preg_match(self::FILE_ARG, trim($arg, '/'), $m) !== 1) {
            return null;
        }
        return [(int) $m[1], $m[2]];
    }

    // -----------------------------------------------------------------------
    // Responses (protected: a test probe replaces them; never a route)
    // -----------------------------------------------------------------------

    /** Every refusal of the byte route: a bare 404 that says nothing. */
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

    /** Release the session lock, clear buffers, send $headers and $body. */
    protected function sendText(array $headers, string $body): void
    {
        $this->releaseOutput();
        foreach ($headers as $h) {
            header((string) $h);
        }
        header('Content-Length: ' . strlen($body));
        echo $body;
        exit;
    }

    /** Send the browser to UIR . $route. */
    protected function redirect(string $route): void
    {
        header('Location: ' . UIR . $route);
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

    /** UIR . $route, or '' for an empty route (the module is not shipped). */
    private function url(string $route): string
    {
        return $route === '' ? '' : UIR . $route;
    }

    private function channelRows(int $k, int $p, bool $archived): array
    {
        $r = $this->ImpPlan->channel_list($k, $p, $archived);
        return (int) $r['Status'] === 0 ? $r['Channels'] : [];
    }

    private function peopleRows(int $k, int $p): array
    {
        $r = $this->ImpPlan->item_people($k, $p);
        return (int) $r['Status'] === 0 ? $r['People'] : [];
    }

    /** @return list<array{CampaignId:int, Name:string, Color:string}> */
    private function campaignRows(int $k, int $p): array
    {
        $r = $this->ImpPlan->campaign_list($k, $p);
        if ((int) $r['Status'] !== 0) {
            return [];
        }
        return array_map(static fn (array $c): array => [
            'CampaignId' => (int) $c['CampaignId'],
            'Name'       => (string) $c['Name'],
            'Color'      => (string) $c['Color'],
        ], $r['Campaigns']);
    }

    /**
     * Getting started (PL-S15): {Events} of the scope's own events in the
     * next 90 days with nothing planned, while the scope has no items yet and
     * the managers have not dismissed it; else null.
     */
    private function onboarding(int $k, int $p, ?array $settings, array $cal): ?array
    {
        if ($settings === null || !empty($settings['OnboardingDismissed'])) {
            return null;
        }
        if ((int) $cal['Status'] !== 0 || $cal['Items'] !== []) {
            return null;
        }
        $list = $this->ImpPlan->item_list($k, $p, []);
        if ((int) $list['Status'] !== 0 || $list['Items'] !== []) {
            return null;
        }
        $u = $this->ImpPlan->anchor_unplanned($k, $p, 90);
        if ((int) $u['Status'] !== 0 || $u['Events'] === []) {
            return null;
        }
        return ['Events' => $u['Events']];
    }

    /** Quiet groups for the roll-up (PL-S8): Quiet, EventNoPlan, NotUsing; null when refused. */
    private function quiet(int $k, int $p): ?array
    {
        $r = $this->ImpPlan->anchor_quiet_groups($k, $p);
        return (int) $r['Status'] === 0 ? self::payload($r) : null;
    }

    /** The viewer's two calendar feeds as seen from [k,p]: Mine {On, Url}, Scope {On, Url}; null when refused. */
    private function feedStatus(int $k, int $p): ?array
    {
        $r = $this->ImpPlan->feed_status($k, $p);
        return (int) $r['Status'] === 0 ? self::payload($r) : null;
    }

    /** Which sibling modules exist in this build. */
    private function modules(): array
    {
        $out = [];
        foreach (['image', 'print', 'press', 'brand'] as $key) {
            $out[$key] = $this->Imp->suite_shipped($key);
        }
        return $out;
    }

    /** A lib envelope without its Status and Error. */
    private static function payload(array $r): array
    {
        unset($r['Status'], $r['Error']);
        return $r;
    }

    /** The month grid around $date: the Sunday on or before the 1st, and six weeks on. */
    private static function gridRange(string $date): array
    {
        $first = new DateTimeImmutable(substr($date, 0, 7) . '-01');
        $start = $first->modify('-' . (int) $first->format('w') . ' days');
        return [$start->format('Y-m-d'), $start->modify('+' . (self::GRID_DAYS - 1) . ' days')->format('Y-m-d')];
    }

    private static function isDate(string $s): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function addDays(string $ymd, int $days): string
    {
        return (new DateTimeImmutable($ymd))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    /** $value when it is one of $allowed, else ''. */
    private static function member(string $value, array $allowed): string
    {
        return in_array($value, $allowed, true) ? $value : '';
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

    /** The comma-separated values of &$key that are in $allowed. @return list<string> */
    private function queryList(string $key, array $allowed): array
    {
        $raw = $this->queryStr($key);
        if ($raw === '') {
            return [];
        }
        return array_values(array_intersect(array_map('trim', explode(',', $raw)), $allowed));
    }

    /** A real Y-m-d date (2000..2100) from the query, else ''. */
    private function queryDate(string $key): string
    {
        $v = $this->queryStr($key);
        if (!self::isDate($v) || (int) substr($v, 0, 4) < 2000 || (int) substr($v, 0, 4) > 2100) {
            return '';
        }
        return $v;
    }
}
