<?php

/**
 * ImpSuite's hub aggregate, handoff context and Mark posted (part of class
 * ImpSuite; see class.ImpSuite.php). Named without a second dot on purpose:
 * startup.php instantiates `class.X.php` files by name, and a trait cannot be
 * instantiated.
 *
 * The hub is a to-do list rendered from one call: This week (or Coming up
 * until the Planner ships), Needs you, report news and quick actions, then
 * the second wave: Our brand, the getting-started checklist, the team review
 * nudge, events with nothing planned, From your kingdom and Recently made.
 * Every provider question goes through ask(), so a missing or throwing
 * provider leaves its block empty instead of breaking the page.
 */
trait ImpSuiteHub
{
    /** Overdue rows shown on the hub, provider order. */
    private static int $hubOverdueMax = 10;

    /** Coming-up events shown when there is no Planner. */
    private static int $hubComingUpMax = 5;

    /** Rows asked of the Planner for From your kingdom. */
    private static int $hubAboveMax = 10;

    /** Rows in Recently made (and asked of each provider). */
    private static int $hubRecentMax = 6;

    /** Swatches on the Our brand card. */
    private static int $hubSwatchMax = 6;

    /** Hub channel => FontAwesome classes; anything else is 'other'. */
    private static array $hubChannelIcons = [
        'instagram' => 'fab fa-instagram',
        'facebook' => 'fab fa-facebook',
        'print' => 'fas fa-print',
        'press' => 'fas fa-newspaper',
        'other' => 'fas fa-bullhorn',
    ];

    /** The Marketing home page for [k, p], in one call. */
    public function hub(int $k, int $p): array
    {
        $gate = Ork3::$Lib->impaccess;
        $gate->setActor($this->actor);
        $g = $gate->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_VIEW);
        if ((int) $g['Status'] !== 0) {
            return ['Status' => (int) $g['Status'], 'Error' => (string) $g['Error']];
        }
        $role = (string) $g['Role'];
        $isManager = $role === 'manager';
        $token = ImpAccess::scopeToken($k, $p);
        // "This week" uses the server's local date (spec Ruling R30).
        $today = date('Y-m-d');

        $week = $this->hubWeek($k, $p, $token, $today);
        $needs = null;
        $team = null;
        if ($isManager) {
            $n = $this->needsYou($k, $p);
            if ((int) $n['Status'] === 0) {
                unset($n['Status'], $n['Error']);
                $needs = $n;
            }
            $t = $this->teamReview($k, $p);
            if ((int) $t['Status'] === 0 && $t['Due'] === true) {
                unset($t['Status'], $t['Error']);
                $team = $t;
            }
        }

        // One event search and one Planner question serve Coming up, Unplanned and the checklist.
        $events = $this->hubEvents($k, $p);
        $planned = $this->hubPlannedIds($k, $p, $events);
        $brand = self::shipped('brand') ? $this->brand($k, $p) : null;

        return $this->ok([
            'Today' => $today,
            'Role' => $role,
            'Week' => $week,
            'ComingUp' => $week === null ? self::hubComingUp($events, $token) : [],
            'Unplanned' => self::hubUnplanned($events, $planned, $token, $today),
            'NeedsYou' => $needs,
            'ReportNews' => $this->hubReportNews(),
            'Actions' => self::hubActions($token, $isManager),
            'Brand' => self::hubBrand($brand, $token, $isManager),
            'Checklist' => $this->hubChecklist($k, $p, $token, $isManager, $brand, $events, $planned),
            'TeamReview' => $team,
            'FromAbove' => $this->hubFromAbove($k, $p, $token, $today),
            'Recent' => $this->hubRecent($k, $p),
        ]);
    }

    /**
     * The handoff context chip for a page of $targetModule opened with
     * handoff parameters ($params: plan, photo, event, size). null = no chip.
     * A plan item that resolves wins over a photo; an id that does not
     * resolve from the scope silently drops the chip.
     */
    public function context(int $k, int $p, string $targetModule, array $params): ?array
    {
        $plan = is_numeric($params['plan'] ?? null) ? (int) $params['plan'] : 0;
        $photo = is_numeric($params['photo'] ?? null) ? (int) $params['photo'] : 0;
        if ($plan <= 0 && $photo <= 0) {
            return null;
        }
        $gate = Ork3::$Lib->impaccess;
        $gate->setActor($this->actor);
        if ((int) $gate->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_VIEW)['Status'] !== 0) {
            return null;
        }
        $token = ImpAccess::scopeToken($k, $p);
        if ($plan > 0) {
            $c = $this->ask('planner', 'suiteContext', [$plan, $k, $p], null);
            if (is_array($c)) {
                return self::planContext($plan, $c, $targetModule, $token);
            }
        }
        return $photo > 0 ? $this->photoContext($photo, $k, $p, $targetModule, $token) : null;
    }

    /** Mark a Planner item posted from the hub (delegates to the Planner). */
    public function markPosted(int $k, int $p, int $itemId): array
    {
        $gate = Ork3::$Lib->impaccess;
        $gate->setActor($this->actor);
        $g = $gate->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_VIEW);
        if ((int) $g['Status'] !== 0) {
            return ['Status' => (int) $g['Status'], 'Error' => (string) $g['Error'], 'StatusLabel' => ''];
        }
        $missing = $this->fail("The Planner isn't available.") + ['StatusLabel' => ''];
        if (!self::shipped('planner')) {
            return $missing;
        }
        if ($itemId <= 0) {
            return $this->fail('Choose a plan item.') + ['StatusLabel' => ''];
        }
        $r = $this->ask('planner', 'suiteMarkPosted', [$itemId, $k, $p], $missing);
        if (!is_array($r)) {
            return $missing;
        }
        return [
            'Status' => is_numeric($r['Status'] ?? null) ? (int) $r['Status'] : 1,
            'Error' => is_scalar($r['Error'] ?? null) ? (string) $r['Error'] : '',
            'StatusLabel' => is_scalar($r['StatusLabel'] ?? null) ? (string) $r['StatusLabel'] : '',
        ];
    }

    // -----------------------------------------------------------------------
    // This week
    // -----------------------------------------------------------------------

    /** The Planner's week for [k, p] as hub rows; null when the Planner is not shipped or fails. */
    private function hubWeek(int $k, int $p, string $token, string $today): ?array
    {
        if (!self::shipped('planner')) {
            return null;
        }
        $w = $this->ask('planner', 'suiteWeek', [$k, $p, $today, self::WEEK_DAYS], null);
        if (!is_array($w)) {
            return null;
        }
        $overdue = [];
        foreach (is_array($w['Overdue'] ?? null) ? $w['Overdue'] : [] as $r) {
            if (is_array($r)) {
                $overdue[] = $this->hubRow($r, $token, $today, true);
            }
            if (count($overdue) >= self::$hubOverdueMax) {
                break;
            }
        }
        $days = [];
        foreach (is_array($w['Week'] ?? null) ? $w['Week'] : [] as $r) {
            if (is_array($r)) {
                $days[] = $this->hubRow($r, $token, $today, false);
            }
        }
        // Date, then time ('' = no time, first); stable for equal keys.
        $order = array_keys($days);
        array_multisort(array_column($days, 'Date'), SORT_STRING, array_column($days, 'Time'), SORT_STRING, $order, SORT_NUMERIC, $days);

        return [
            'Overdue' => $overdue,
            'Days' => $days,
            'PlanRoute' => self::route('planner', $token),
            'NewRoute' => self::route('planner', $token, ['new' => 1]),
        ];
    }

    /** One provider week row, shape-checked, with its one primary action and the Overdue-only Mark posted. */
    private function hubRow(array $r, string $token, string $today, bool $overdue): array
    {
        $str = static fn ($v): string => is_scalar($v) ? (string) $v : '';
        $int = static fn ($v): int => is_numeric($v) ? (int) $v : 0;

        $id = $int($r['ItemId'] ?? 0);
        $date = $str($r['Date'] ?? '');
        $label = self::dayLabel($date);
        if ($label === '') {
            $date = '';
        }
        $time = $str($r['Time'] ?? '');
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            $time = '';
        }
        $channel = $str($r['Channel'] ?? '');
        if (!isset(self::$hubChannelIcons[$channel])) {
            $channel = 'other';
        }
        $open = $str($r['OpenRoute'] ?? '');
        $openAction = ['Kind' => 'link', 'Label' => 'See what to do', 'Route' => $open, 'ItemId' => $id];

        $action = $openAction;
        switch ($str($r['Next'] ?? '')) {
            case 'make_image':
                $route = self::route('image', $token, [
                    'plan' => $id,
                    'size' => $str($r['SizeKey'] ?? ''),
                    'event' => $int($r['EventId'] ?? 0),
                    'photo' => $int($r['PhotoId'] ?? 0),
                ]);
                if ($route !== '') {
                    $action = ['Kind' => 'link', 'Label' => 'Make the image', 'Route' => $route, 'ItemId' => $id];
                }
                break;
            case 'make_flyer':
                $route = self::route('print', $token, ['plan' => $id, 'event' => $int($r['EventId'] ?? 0)]);
                if ($route !== '') {
                    $action = ['Kind' => 'link', 'Label' => 'Make the flyer', 'Route' => $route, 'ItemId' => $id];
                }
                break;
            case 'add_press':
                $route = self::route('press', $token, ['new' => 'release', 'date' => $date, 'plan' => $id], 'edit');
                if ($route !== '') {
                    $action = ['Kind' => 'link', 'Label' => 'Add the press letter', 'Route' => $route, 'ItemId' => $id];
                }
                break;
            case 'post_now':
                $kit = $str($r['KitRoute'] ?? '');
                if ($kit !== '') {
                    $action = ['Kind' => 'link', 'Label' => 'Post now', 'Route' => $kit, 'ItemId' => $id];
                }
                break;
        }

        return [
            'ItemId' => $id,
            'Date' => $date,
            'DayLabel' => $label,
            'IsToday' => $date === $today,
            'Time' => $time,
            'Channel' => $channel,
            'ChannelIcon' => self::$hubChannelIcons[$channel],
            'ChannelLabel' => $str($r['ChannelLabel'] ?? ''),
            'Title' => $str($r['Title'] ?? ''),
            'Owner' => $str($r['OwnerPersona'] ?? ''),
            'Status' => $str($r['Status'] ?? ''),
            'StatusLabel' => $str($r['StatusLabel'] ?? ''),
            'Action' => $action,
            // Marking posted is the record after posting: overdue rows only, never the primary action (R42).
            'Secondary' => ($overdue && ($r['MarkPosted'] ?? false) === true)
                ? ['Kind' => 'post', 'Label' => 'Did this go out? Mark posted', 'Route' => '']
                : null,
            'OpenRoute' => $open,
        ];
    }

    // -----------------------------------------------------------------------
    // Events: Coming up (no Planner), Unplanned
    // -----------------------------------------------------------------------

    /**
     * The scope's next published events, soonest first: the ones with a real
     * date; place is the host park, else the occurrence's city and province.
     * [] for Amtgard, which has no calendar of its own.
     *
     * @return list<array{id:int, name:string, date:string, place:string}>
     */
    public function upcomingEvents(int $k, int $p, int $limit): array
    {
        if ($k <= 0 && $p <= 0) {
            return [];
        }
        $found = Ork3::$Lib->searchservice->Event(
            null,
            $p > 0 ? null : $k,
            $p > 0 ? $p : null,
            null,
            null,
            $limit,
            null,
            true,
            date('Y-m-d')
        );
        $out = [];
        foreach (is_array($found) ? $found : [] as $e) {
            $date = substr((string) ($e['NextDate'] ?? ''), 0, 10);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                continue;
            }
            $place = trim((string) ($e['AtParkName'] ?? ''));
            if ($place === '') {
                $place = implode(', ', array_filter([trim((string) ($e['City'] ?? '')), trim((string) ($e['Province'] ?? ''))], 'strlen'));
            }
            $out[] = ['id' => (int) $e['EventId'], 'name' => (string) $e['Name'], 'date' => $date, 'place' => $place];
        }
        return $out;
    }

    /**
     * upcomingEvents() as the hub shows them, each with its day label.
     *
     * @return list<array{EventId:int, Name:string, Date:string, DayLabel:string, Place:string}>
     */
    private function hubEvents(int $k, int $p): array
    {
        $out = [];
        foreach ($this->upcomingEvents($k, $p, 10) as $e) {
            $label = self::dayLabel($e['date']);
            if ($label === '' || $e['id'] <= 0) {
                continue;
            }
            $out[] = [
                'EventId' => $e['id'],
                'Name' => $e['name'],
                'Date' => $e['date'],
                'DayLabel' => $label,
                'Place' => $e['place'],
            ];
        }
        return $out;
    }

    /**
     * The event ids the Planner says at least one plan item references; null
     * when there is no Planner, no answer, or nothing to ask about (the
     * checklist's plan step and Unplanned are then left out).
     *
     * @return list<int>|null
     */
    private function hubPlannedIds(int $k, int $p, array $events): ?array
    {
        if ($events === [] || !self::shipped('planner')) {
            return null;
        }
        $r = $this->ask('planner', 'suitePlannedEventIds', [$k, $p, array_column($events, 'EventId')], null);
        return is_array($r) ? array_values(array_map('intval', array_filter($r, 'is_numeric'))) : null;
    }

    /** Coming up: the first events, each with "Make a post". */
    private static function hubComingUp(array $events, string $token): array
    {
        $out = [];
        foreach (array_slice($events, 0, self::$hubComingUpMax) as $e) {
            $out[] = $e + ['Route' => self::route('image', $token, ['event' => $e['EventId']])];
        }
        return $out;
    }

    /** Events within GAP_DAYS that no plan item references, each with "Plan promotion". */
    private static function hubUnplanned(array $events, ?array $planned, string $token, string $today): array
    {
        if ($planned === null) {
            return [];
        }
        $until = date('Y-m-d', strtotime($today . ' +' . self::GAP_DAYS . ' days'));
        $out = [];
        foreach ($events as $e) {
            if ($e['Date'] > $until || in_array($e['EventId'], $planned, true)) {
                continue;
            }
            $route = self::route('planner', $token, ['event' => $e['EventId']]);
            if ($route !== '') {
                $out[] = $e + ['Route' => $route];
            }
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Report news, quick actions
    // -----------------------------------------------------------------------

    /** The actor's decided takedown reports newer than their reports_seen mark and REPORT_NEWS_DAYS. */
    private function hubReportNews(): array
    {
        if ($this->actor <= 0) {
            return [];
        }
        $t = Ork3::$Lib->imptakedown;
        $t->setActor($this->actor);
        $mine = $t->mine();
        if ((int) ($mine['Status'] ?? 1) !== 0 || empty($mine['Reports'])) {
            return [];
        }
        // The DB clock stamped decided_at and the mark, so the cutoff comes from it too.
        $cut = $this->row('SELECT DATE_SUB(NOW(), INTERVAL ' . (int) self::REPORT_NEWS_DAYS . ' DAY) AS cutoff');
        $after = $cut !== null ? (string) $cut['cutoff'] : date('Y-m-d H:i:s', strtotime('-' . self::REPORT_NEWS_DAYS . ' days'));
        $seen = $this->userMarkAt('reports_seen');
        if ($seen > $after) {
            $after = $seen;
        }
        $out = [];
        foreach ($mine['Reports'] as $r) {
            $status = (string) $r['Status'];
            $at = (string) $r['DecidedAt'];
            if (($status !== 'removed' && $status !== 'reinstated') || $at === '' || $at <= $after) {
                continue;
            }
            $out[] = [
                'TakedownId' => (int) $r['TakedownId'],
                'Title' => (string) $r['Title'],
                'Status' => $status,
                'StatusLabel' => $status === 'removed' ? 'Photo removed' : 'Photo kept',
                'DecidedAt' => $at,
                'DayLabel' => self::dayLabel(substr($at, 0, 10)),
                'Note' => (string) $r['DecisionNote'],
            ];
        }
        return $out;
    }

    /**
     * At most six quick actions, in spec order, each only when its module is
     * shipped and its landing page opens for this viewer.
     */
    private static function hubActions(string $token, bool $isManager): array
    {
        $list = [
            ['post', 'Make a post', 'fa-wand-magic-sparkles', 'image', [], ''],
            ['flyer', 'Make a flyer', 'fa-print', 'print', [], ''],
            ['upload', 'Upload photos', 'fa-upload', 'library', [], 'upload'],
            ['plan', 'Plan something', 'fa-calendar-plus', 'planner', ['new' => 1], ''],
            ['brand', 'Get our logo & colors', 'fa-palette', 'brand', [], ''],
            ['press', 'Press kit', 'fa-newspaper', 'press', [], ''],
        ];
        $out = [];
        foreach ($list as [$key, $label, $icon, $module, $query, $page]) {
            $m = self::module($module);
            if ($m === null) {
                continue;
            }
            if ($page === '') {
                // The module's first page this viewer may open; a member never gets a refusal.
                foreach ($m['pages'] as $pk => $row) {
                    if ($row['nav'] && $row['scoped'] && !$row['admin'] && (!$row['manager'] || $isManager)) {
                        $page = (string) $pk;
                        break;
                    }
                }
                if ($page === '') {
                    continue;
                }
            }
            $route = self::route($module, $token, $query, $page);
            if ($route !== '') {
                $out[] = ['Key' => $key, 'Label' => $label, 'Icon' => $icon, 'Route' => $route];
            }
        }
        return array_slice($out, 0, 6);
    }

    // -----------------------------------------------------------------------
    // Our brand, getting started
    // -----------------------------------------------------------------------

    /**
     * The Our brand card from the member brand. "Saved" is brand.own.any (the
     * scope saved something of its own; spec 5.1). Not saved: managers get
     * the setup card, members nothing.
     */
    private static function hubBrand(?array $brand, string $token, bool $isManager): ?array
    {
        if ($brand === null) {
            return null;
        }
        $route = self::route('brand', $token);
        if (($brand['own']['any'] ?? false) !== true) {
            return $isManager && $route !== ''
                ? ['State' => 'setup', 'Route' => $route, 'Logo' => null, 'Swatches' => [], 'Fonts' => ['Title' => '', 'Body' => '']]
                : null;
        }
        $str = static fn ($v): string => is_scalar($v) ? (string) $v : '';
        $swatches = [];
        foreach (is_array($brand['palette'] ?? null) ? $brand['palette'] : [] as $c) {
            $hex = is_array($c) ? $str($c['hex'] ?? '') : '';
            if (preg_match('/^#[0-9a-f]{6}$/i', $hex) === 1) {
                $swatches[] = ['Hex' => $hex, 'Name' => $str($c['name'] ?? '')];
            }
            if (count($swatches) >= self::$hubSwatchMax) {
                break;
            }
        }
        $logo = null;
        $mark = $brand['marks'][0] ?? null;
        $full = is_array($mark) ? ($mark['versions']['full'] ?? null) : null;
        if (is_array($full) && $str($full['url'] ?? '') !== '') {
            $logo = ['Url' => $str($full['url']), 'Name' => $str($mark['name'] ?? '')];
        }
        $fonts = is_array($brand['fonts'] ?? null) ? $brand['fonts'] : [];
        return [
            'State' => 'ready',
            'Route' => $route,
            'Logo' => $logo,
            'Swatches' => $swatches,
            'Fonts' => [
                'Title' => $str($fonts['title']['label'] ?? ''),
                'Body' => $str($fonts['body']['label'] ?? ''),
            ],
        ];
    }

    /**
     * The first-run checklist; null when the actor dismissed it for this
     * scope or every step they can see is done. Steps in order: team and
     * brand (managers), photos (everyone), plan (Planner shipped and an
     * upcoming event at the scope).
     */
    private function hubChecklist(int $k, int $p, string $token, bool $isManager, ?array $brand, array $events, ?array $planned): ?array
    {
        if ($this->hasScopeMark($k, $p, 'checklist_dismissed')) {
            return null;
        }
        $px = DB_PREFIX;
        $steps = [];
        if ($isManager) {
            $steps[] = [
                'Key' => 'team',
                'Label' => 'Add your social media volunteer',
                'Done' => $this->row("SELECT 1 AS hit FROM {$px}imp_member WHERE kingdom_id = :k AND park_id = :p LIMIT 1", ['k' => $k, 'p' => $p]) !== null,
                'Detail' => '',
                'Route' => self::route('team', $token, [], 'team'),
            ];
            if (self::shipped('brand')) {
                $steps[] = [
                    'Key' => 'brand',
                    'Label' => 'Set your colors and logo',
                    'Done' => $brand !== null && self::brandOwnIdentity($brand, $token),
                    'Detail' => '',
                    'Route' => self::route('brand', $token),
                ];
            }
        }
        $n = $this->row(
            "SELECT COUNT(*) AS n FROM {$px}imp_photo WHERE owner_kingdom_id = :k AND owner_park_id = :p AND status = 'active'",
            ['k' => $k, 'p' => $p]
        );
        $photos = $n === null ? 0 : (int) $n['n'];
        $steps[] = [
            'Key' => 'photos',
            'Label' => 'Upload your first ' . self::CHECKLIST_PHOTOS . ' photos',
            'Done' => $photos >= self::CHECKLIST_PHOTOS,
            'Detail' => min($photos, self::CHECKLIST_PHOTOS) . ' of ' . self::CHECKLIST_PHOTOS,
            'Route' => self::route('library', $token, [], 'upload'),
        ];
        if ($planned !== null && $events !== []) {
            $first = (int) $events[0]['EventId'];
            $route = self::route('planner', $token, ['event' => $first]);
            if ($route !== '') {
                $steps[] = [
                    'Key' => 'plan',
                    'Label' => "Plan your next event's posts",
                    'Done' => in_array($first, $planned, true),
                    'Detail' => '',
                    'Route' => $route,
                ];
            }
        }
        $done = count(array_filter(array_column($steps, 'Done')));
        if ($done === count($steps)) {
            return null;
        }
        return ['Steps' => $steps, 'DoneCount' => $done, 'Total' => count($steps)];
    }

    /** Has the scope set its own colors, a non-linked mark or a font? (checklist "brand" step) */
    private static function brandOwnIdentity(array $brand, string $token): bool
    {
        foreach (is_array($brand['palette'] ?? null) ? $brand['palette'] : [] as $c) {
            if (is_array($c) && ($c['from'] ?? '') === $token) {
                return true;
            }
        }
        foreach (is_array($brand['marks'] ?? null) ? $brand['marks'] : [] as $m) {
            if (is_array($m) && ($m['linked'] ?? true) === false && ($m['from'] ?? '') === $token) {
                return true;
            }
        }
        foreach (['title', 'body'] as $f) {
            if (($brand['fonts'][$f]['from'] ?? '') === $token) {
                return true;
            }
        }
        return false;
    }

    // -----------------------------------------------------------------------
    // From your kingdom, Recently made
    // -----------------------------------------------------------------------

    /** Ancestor items shared down to this scope for this week; null for Amtgard or with no rows. */
    private function hubFromAbove(int $k, int $p, string $token, string $today): ?array
    {
        if (($k <= 0 && $p <= 0) || !self::shipped('planner')) {
            return null;
        }
        $to = date('Y-m-d', strtotime($today . ' +' . (self::WEEK_DAYS - 1) . ' days'));
        $rows = $this->ask('planner', 'suiteSharedDown', [$k, $p, $today, $to, self::$hubAboveMax], []);
        $str = static fn ($v): string => is_scalar($v) ? (string) $v : '';
        $print = self::shipped('print');
        $items = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $id = is_array($r) && is_numeric($r['ItemId'] ?? null) ? (int) $r['ItemId'] : 0;
            if ($id <= 0) {
                continue;
            }
            $date = $str($r['Date'] ?? '');
            $label = self::dayLabel($date);
            $channel = $str($r['Channel'] ?? '');
            if (!isset(self::$hubChannelIcons[$channel])) {
                $channel = 'other';
            }
            $route = ($print && $str($r['Kind'] ?? '') === 'print')
                ? self::route('print', $token, ['plan' => $id])
                : self::route('image', $token, ['plan' => $id]);
            $items[] = [
                'ItemId' => $id,
                'Date' => $label === '' ? '' : $date,
                'DayLabel' => $label,
                'Title' => $str($r['Title'] ?? ''),
                'Channel' => $channel,
                'ChannelIcon' => self::$hubChannelIcons[$channel],
                'SourceName' => $str($r['SourceName'] ?? ''),
                'Route' => $route,
            ];
            if (count($items) >= self::$hubAboveMax) {
                break;
            }
        }
        if ($items === []) {
            return null;
        }
        if ($p > 0) {
            $heading = 'From your kingdom';
        } else {
            $access = $this->access();
            $up = $access->parentRung($k, $p);
            $scope = $up === null ? null : $access->resolveScope(ImpAccess::scopeToken($up[0], $up[1]));
            $heading = 'From ' . ($scope !== null ? (string) $scope['name'] : 'Amtgard');
        }
        return ['Heading' => $heading, 'Items' => $items];
    }

    /** The actor's latest saved work across every shipped provider, newest first, at most six. */
    private function hubRecent(int $k, int $p): array
    {
        $str = static fn ($v): string => is_scalar($v) ? (string) $v : '';
        $out = [];
        foreach ($this->providerKeys() as $key) {
            // Plan items have their own block (This week); here they bury what was made.
            if ($key === 'planner') {
                continue;
            }
            $rows = $this->ask($key, 'suiteRecent', [$k, $p, self::$hubRecentMax], []);
            foreach (is_array($rows) ? $rows : [] as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $at = $str($r['UpdatedAt'] ?? '');
                $route = $str($r['Route'] ?? '');
                if ($route === '' || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) !== 1) {
                    continue;
                }
                $out[] = [
                    'Module' => $key,
                    'Icon' => 'fas ' . self::MODULES[$key]['icon'],
                    'Title' => $str($r['Title'] ?? ''),
                    'UpdatedAt' => $at,
                    'DayLabel' => self::dayLabel(substr($at, 0, 10)),
                    'Route' => $route,
                ];
            }
        }
        // Newest first; ties keep provider (display) order.
        $order = array_keys($out);
        array_multisort(array_column($out, 'UpdatedAt'), SORT_DESC, SORT_STRING, $order, SORT_ASC, SORT_NUMERIC, $out);
        return array_slice($out, 0, self::$hubRecentMax);
    }

    // -----------------------------------------------------------------------
    // Context chip
    // -----------------------------------------------------------------------

    private static function planContext(int $plan, array $c, string $targetModule, string $token): array
    {
        $str = static fn ($v): string => is_scalar($v) ? (string) $v : '';
        $int = static fn ($v): int => is_numeric($v) ? (int) $v : 0;
        $title = $str($c['Title'] ?? '');
        $date = $str($c['Date'] ?? '');
        $day = self::dayLabel($date);
        $label = $day !== '' ? $title . ' · ' . $day : $title;
        $shared = $str($c['Origin'] ?? '') === 'shared';
        if ($shared) {
            $source = $str($c['SourceName'] ?? '');
            if ($source !== '') {
                $label .= ' (' . $source . ')';
            }
            $verb = 'Making our version of';
            $back = self::route('home', $token);
            $backLabel = 'Back to Marketing home';
        } else {
            $verb = match ($targetModule) {
                'image' => 'Making the image for',
                'print' => 'Making the flyer for',
                'press' => 'Adding the press letter for',
                default => 'Working on',
            };
            $back = $str($c['OpenRoute'] ?? '');
            if ($back === '') {
                $back = self::route('planner', $token, ['item' => $plan]);
            }
            $backLabel = 'Back to plan';
        }
        return [
            'Kind' => 'plan',
            'Id' => $plan,
            'Origin' => $shared ? 'shared' : 'own',
            'Verb' => $verb,
            'Label' => $label,
            'BackRoute' => $back,
            'BackLabel' => $backLabel,
            'Title' => $title,
            'Date' => $day !== '' ? $date : '',
            'Channel' => $str($c['Channel'] ?? ''),
            'EventId' => $int($c['EventId'] ?? 0),
            'PhotoId' => $int($c['PhotoId'] ?? 0),
            'SizeKey' => $str($c['SizeKey'] ?? ''),
            'CanAttach' => !$shared,
        ];
    }

    /** A library photo the viewer may place from [k, p]; null when unknown, not visible or not active. */
    private function photoContext(int $photo, int $k, int $p, string $targetModule, string $token): ?array
    {
        $photos = Ork3::$Lib->impphoto;
        $ph = $this->asSuiteActor($photos, static fn (): ?array => $photos->get($photo, $k, $p));
        if (!is_array($ph) || empty($ph['CanPost'])) {
            return null;
        }
        return [
            'Kind' => 'photo',
            'Id' => $photo,
            'Origin' => 'own',
            'Verb' => $targetModule === 'print' ? 'Making a flyer with' : ($targetModule === 'image' ? 'Making a post with' : 'Working with'),
            'Label' => (string) $ph['Title'],
            'BackRoute' => self::route('library', $token, ['photo' => $photo], 'browse'),
            'BackLabel' => 'Back to photo',
            'Title' => (string) $ph['Title'],
            'Date' => '',
            'Channel' => '',
            'EventId' => 0,
            'PhotoId' => $photo,
            'SizeKey' => '',
            'CanAttach' => false,
        ];
    }
}
