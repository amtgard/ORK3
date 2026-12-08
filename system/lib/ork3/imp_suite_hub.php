<?php

/**
 * ImpSuite's hub aggregate, handoff context and Mark posted (part of class
 * ImpSuite; see class.ImpSuite.php). Named without a second dot on purpose:
 * startup.php instantiates `class.X.php` files by name, and a trait cannot be
 * instantiated.
 *
 * The hub is a to-do list rendered from one call: This week (or Coming up
 * until the Planner ships), Needs you, report news and quick actions. The
 * second-wave keys (Unplanned, Brand, Checklist, TeamReview, FromAbove,
 * Recent) are present and empty until the hub's second-wave task fills them.
 */
trait ImpSuiteHub
{
    /** Overdue rows shown on the hub, provider order. */
    private static int $hubOverdueMax = 10;

    /** Coming-up events shown when there is no Planner. */
    private static int $hubComingUpMax = 5;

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
        if ($isManager) {
            $n = $this->needsYou($k, $p);
            if ((int) $n['Status'] === 0) {
                unset($n['Status'], $n['Error']);
                $needs = $n;
            }
        }

        return $this->ok([
            'Today' => $today,
            'Role' => $role,
            'Week' => $week,
            'ComingUp' => $week === null ? $this->hubComingUp($k, $p, $token) : [],
            'Unplanned' => [],
            'NeedsYou' => $needs,
            'ReportNews' => $this->hubReportNews(),
            'Actions' => self::hubActions($token, $isManager),
            'Brand' => null,
            'Checklist' => null,
            'TeamReview' => null,
            'FromAbove' => null,
            'Recent' => [],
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
        $openAction = ['Kind' => 'link', 'Label' => 'Open', 'Route' => $open, 'ItemId' => $id];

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
    // Coming up (no Planner)
    // -----------------------------------------------------------------------

    /** The scope's next events, each with "Make a post"; [] for Amtgard, which has no calendar of its own. */
    private function hubComingUp(int $k, int $p, string $token): array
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
            10,
            null,
            true,
            date('Y-m-d')
        );
        $out = [];
        foreach (is_array($found) ? $found : [] as $e) {
            // The studio controller's normalisation: a real date, and the host park else city, province.
            $date = substr((string) ($e['NextDate'] ?? ''), 0, 10);
            $label = self::dayLabel($date);
            if ($label === '') {
                continue;
            }
            $place = trim((string) ($e['AtParkName'] ?? ''));
            if ($place === '') {
                $place = implode(', ', array_filter([trim((string) ($e['City'] ?? '')), trim((string) ($e['Province'] ?? ''))], 'strlen'));
            }
            $id = (int) ($e['EventId'] ?? 0);
            $out[] = [
                'EventId' => $id,
                'Name' => (string) ($e['Name'] ?? ''),
                'Date' => $date,
                'DayLabel' => $label,
                'Place' => $place,
                'Route' => self::route('image', $token, ['event' => $id]),
            ];
            if (count($out) >= self::$hubComingUpMax) {
                break;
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
        $prev = $photos->actor();
        $photos->setActor($this->actor);
        try {
            $ph = $photos->get($photo, $k, $p);
        } finally {
            $photos->setActor($prev);
        }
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
