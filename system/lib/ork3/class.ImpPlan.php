<?php

require_once __DIR__ . '/imp_db.php';

/**
 * The Marketing Planner's face to the IMP suite shell (spec §4.2, §5.7):
 * Ork3::$Lib->impplan. Thin adapters over the Planner's own classes —
 * ImpPlanReminder (This week, the nav count), ImpPlanItem (Mark posted, the
 * handoff context, park transfer), ImpPlanAsset (takedowns) and
 * ImpPlanAnchor (planned events) — that turn their answers into the shell's
 * suite* shapes. Every call checks the actor's access to [k, p] through
 * those classes; routes are returned without UIR.
 *
 * Two reads have no home in the Planner classes yet and run here, each one
 * indexed query: suiteRecent() (the actor's latest saved items) and the
 * context's PhotoId (an active library photo behind the item's attachments).
 *
 * The provider constants (SUITE_MODULE, SUITE_PAGES) ship the Planner: the
 * shell finds this class through ImpSuite::shipped('planner') and draws its
 * nav entry and sub-nav (Plan, Campaigns, My items, and Channels for
 * managers).
 *
 * Second wave: sign-off reaches the one pending count and Needs you
 * (suitePendingCount / suitePendingItems, from ImpPlanReminder::needsYou),
 * a parent scope's asks to share reach the hub (suiteSharedDown, from
 * ImpPlanItem::asks) and a studio's context chip (suiteContext answers
 * Origin 'shared'), and csv() writes the plan export for the CSV route.
 */
class ImpPlan
{
    use ImpDb;

    /** The Planner is live in the suite (ImpSuite::shipped('planner')). */
    public const SUITE_MODULE = 'planner';

    /**
     * The sub-nav pages: the calendar, campaigns, my items in every group
     * (everyone; PL-S5, plan Ruling P10) and channels (managers only).
     */
    public const SUITE_PAGES = [
        'plan' => ['label' => 'Plan', 'icon' => 'fa-calendar-days', 'route' => 'ImpPlan/index'],
        'campaigns' => ['label' => 'Campaigns', 'icon' => 'fa-bullhorn', 'route' => 'ImpPlan/campaigns'],
        'mine' => ['label' => 'My items', 'icon' => 'fa-user-check', 'route' => 'ImpPlan/mine'],
        'channels' => ['label' => 'Channels', 'icon' => 'fa-share-nodes', 'route' => 'ImpPlan/channels', 'manager' => true],
    ];

    /** The hub's sentence when one tap can't mark every place a post went. */
    public const E_MANY_CHANNELS = 'This post goes to more than one place. Open it to mark each one.';

    /** Most rows suiteRecent() returns. */
    private const RECENT_MAX = 50;

    /** Most rows suitePendingItems() and suiteSharedDown() return. */
    private const SUITE_LIST_MAX = 100;

    /** A sign-off request is urgent when the item is due within this many hours (or past due). */
    private const OK_URGENT_HOURS = 24;

    /** The plan export's columns (planner design §7.1). */
    public const CSV_COLUMNS = ['Date', 'Time', 'Title', 'Type', 'Channels', 'Status', 'Assignee', 'Campaign', 'Event', 'Group'];

    /** Social platforms the hub draws with their own icon; everything else is 'other'. */
    private const HUB_CHANNELS = [
        'facebook_page' => 'facebook',
        'facebook_group' => 'facebook',
        'instagram' => 'instagram',
    ];

    /** Work-type labels (planner design §4.1): a context's ChannelLabel for work that is not a social post. */
    private const TYPE_LABELS = [
        'social' => 'Social post',
        'print' => 'Print run',
        'press' => 'Press outreach',
        'listing' => 'Event listing',
        'newsletter' => 'Newsletter / announcement',
        'in_person' => 'In person',
        'other' => 'Other',
    ];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Hub: nav count, This week, Mark posted
    // -----------------------------------------------------------------------

    /** The actor's own open items due within ImpPlanReminder::BADGE_HOURS, plus past due; 0 without a role. */
    public function suiteNavCount(int $k, int $p): int
    {
        if ($this->actor <= 0) {
            return 0;
        }
        return $this->reminder()->badge($this->actor, $k, $p);
    }

    /**
     * The hub's This week for [k, p]. $today is the hub's server-local date
     * (Ruling R30): the Planner places each item by the local date its author
     * typed, so an item near midnight is listed once, on that day. Week holds
     * items dated $today … $today + $days − 1 ($days 1–7), Overdue the open
     * items dated before $today. Both lists are empty for a viewer the
     * Planner refuses.
     *
     * @return array{Overdue: list<array>, Week: list<array>}
     */
    public function suiteWeek(int $k, int $p, string $today, int $days): array
    {
        $out = ['Overdue' => [], 'Week' => []];
        $d = DateTime::createFromFormat('!Y-m-d', $today);
        if ($d === false || $d->format('Y-m-d') !== $today) {
            $today = date('Y-m-d');
        }
        $days = max(1, min(ImpSuite::WEEK_DAYS, $days));
        $until = gmdate('Y-m-d', (int) strtotime($today . ' 00:00:00 UTC') + $days * 86400);
        $w = $this->reminder()->week($k, $p, null, $today);
        if ((int) ($w['Status'] ?? 1) !== 0) {
            return $out;
        }
        $token = ImpAccess::scopeToken($k, $p);
        foreach (['Overdue', 'Week'] as $list) {
            foreach ($w[$list] ?? [] as $r) {
                if ($list === 'Week' && (string) $r['Date'] >= $until) {
                    continue;
                }
                $out[$list][] = $this->weekRow($r, $token);
            }
        }
        return $out;
    }

    /**
     * "Did this go out? Mark posted" from the hub. A post with one channel
     * still pending marks that channel posted (the item closes by the
     * Planner's rule 7); with none pending, the item itself moves to Posted
     * (Done for other work). Status 1 E_MANY_CHANNELS when more than one
     * channel is pending; refused for an item outside [k, p] or one the actor
     * can't open.
     *
     * @return array{Status:int, Error:string, StatusLabel:string}
     */
    public function suiteMarkPosted(int $itemId, int $k, int $p): array
    {
        $item = $this->itemAt($itemId, $k, $p);
        if (!isset($item['Item'])) {
            return ['Status' => (int) $item['Status'], 'Error' => (string) $item['Error'], 'StatusLabel' => ''];
        }
        $it = $item['Item'];
        $pending = array_values(array_filter($it['Channels'], static fn (array $c): bool => $c['State'] === 'pending'));
        if (count($pending) > 1) {
            return $this->fail(self::E_MANY_CHANNELS) + ['StatusLabel' => ''];
        }
        $items = $this->items();
        if (count($pending) === 1) {
            $r = $items->markChannel($itemId, (int) $pending[0]['ChannelId'], 'posted', '', 'hub');
        } else {
            $r = $items->setStatus($itemId, $it['Type'] === 'social' ? 'posted' : 'done', false, 'hub');
        }
        if ((int) $r['Status'] !== 0) {
            return ['Status' => (int) $r['Status'], 'Error' => (string) $r['Error'], 'StatusLabel' => ''];
        }
        return $this->ok(['StatusLabel' => ImpPlanItem::statusLabel((string) $r['ItemStatus'])]);
    }

    // -----------------------------------------------------------------------
    // Sign-off (the one pending count, Needs you) and asks shared down
    // -----------------------------------------------------------------------

    /** How many items of [k, p] wait for a manager's OK; 0 for anyone who doesn't manage [k, p]. */
    public function suitePendingCount(int $k, int $p): int
    {
        return count($this->reminder()->needsYou($k, $p));
    }

    /**
     * The items of [k, p] waiting for a manager's OK, in the shell's Needs-you
     * shape, oldest request first: Id, What ('Post waiting for your OK:
     * “{Title}”'), Who (who asked), Since (server-local, like every other
     * provider's), Urgent (due within OK_URGENT_HOURS or past due) with
     * UrgentLabel, Route 'ImpPlan/item/<token>&id=<id>'. [] for anyone who
     * doesn't manage [k, p].
     *
     * @return list<array{Id:int, What:string, Who:string, Since:string, Urgent:bool, UrgentLabel:string, Route:string}>
     */
    public function suitePendingItems(int $k, int $p, int $limit): array
    {
        $rows = array_slice($this->reminder()->needsYou($k, $p), 0, max(1, min($limit, self::SUITE_LIST_MAX)));
        if ($rows === []) {
            return [];
        }
        $due = [];
        $ids = implode(',', array_map(static fn (array $r): int => (int) $r['ItemId'], $rows));
        foreach ($this->rows('SELECT imp_plan_item_id, due_utc FROM ' . DB_PREFIX . "imp_plan_item WHERE imp_plan_item_id IN ({$ids})") as $r) {
            $due[(int) $r['imp_plan_item_id']] = (string) $r['due_utc'];
        }
        $soon = gmdate('Y-m-d H:i:s', time() + self::OK_URGENT_HOURS * 3600);
        $now = gmdate('Y-m-d H:i:s');
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['ItemId'];
            $at = $due[$id] ?? '';
            $urgent = $at !== '' && $at < $soon;
            $since = strtotime((string) $r['Since'] . ' UTC');
            $out[] = [
                'Id' => $id,
                'What' => 'Post waiting for your OK: “' . $r['Title'] . '”',
                'Who' => (string) $r['WhoPersona'],
                'Since' => $since === false ? (string) $r['Since'] : date('Y-m-d H:i:s', $since),
                'Urgent' => $urgent,
                'UrgentLabel' => $urgent ? ($at < $now ? 'Past due' : 'Due within a day') : '',
                'Route' => 'ImpPlan/item/' . (string) $r['Token'] . '&id=' . $id,
            ];
        }
        return $out;
    }

    /**
     * The asks to share that scopes above [k, p] offer it, dated $from …
     * $to, soonest first (ImpPlanItem::asks: not private, not skipped, not
     * yet adopted or declined by [k, p]): ItemId, Date, Title, Channel (the
     * hub's coarse channel), SourceName (the asking scope), Kind ('print' for
     * a print item, else 'image'). [] for a viewer the Planner refuses or a
     * bad range.
     *
     * @return list<array{ItemId:int, Date:string, Title:string, Channel:string, SourceName:string, Kind:string}>
     */
    public function suiteSharedDown(int $k, int $p, string $from, string $to, int $limit): array
    {
        $asks = $this->items()->asks($k, $p, $from, $to);
        if ((int) ($asks['Status'] ?? 1) !== 0 || $asks['Asks'] === []) {
            return [];
        }
        $rows = array_slice($asks['Asks'], 0, max(1, min($limit, self::SUITE_LIST_MAX)));
        $facts = $this->typeAndPlatform(array_map(static fn (array $a): int => (int) $a['SourceItemId'], $rows));
        $out = [];
        foreach ($rows as $a) {
            $id = (int) $a['SourceItemId'];
            [$type, $platform] = $facts[$id] ?? ['social', ''];
            $out[] = [
                'ItemId' => $id,
                'Date' => (string) $a['Date'],
                'Title' => (string) $a['Title'],
                'Channel' => self::hubChannel($type, $platform),
                'SourceName' => (string) $a['FromName'],
                'Kind' => $type === 'print' ? 'print' : 'image',
            ];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Handoff context, planned events, recent work
    // -----------------------------------------------------------------------

    /**
     * The facts a studio's context chip needs for an item of [k, p], or for
     * an ask to share that a scope above offers [k, p] (Origin 'shared',
     * SourceName = the asking scope; the shell then offers no "Attach to
     * plan" and goes back to the Marketing home). null when the item is
     * neither, or the actor can't open it. A shared item names no PhotoId:
     * whether a parent's photo may be placed from [k, p] is the studio's
     * own check when the user picks it.
     */
    public function suiteContext(int $itemId, int $k, int $p): ?array
    {
        $item = $this->itemAt($itemId, $k, $p);
        $shared = false;
        if (!isset($item['Item'])) {
            $item = $this->askAt($itemId, $k, $p);
            if ($item === null) {
                return null;
            }
            $shared = true;
        }
        $it = $item['Item'];
        $type = (string) $it['Type'];
        $platform = '';
        $names = [];
        foreach ($it['Channels'] as $c) {
            if ($platform === '') {
                $platform = (string) $c['Platform'];
            }
            $names[] = (string) $c['Name'];
        }
        return [
            'ItemId' => $itemId,
            'Title' => (string) $it['Title'],
            'Date' => (string) $it['Date'],
            'Channel' => self::hubChannel($type, $platform),
            'ChannelLabel' => $type === 'social' ? implode(', ', $names) : (self::TYPE_LABELS[$type] ?? ''),
            'Origin' => $shared ? 'shared' : 'own',
            'SourceName' => $shared ? (string) $it['ScopeName'] : '',
            'EventId' => (int) $it['EventId'],
            'PhotoId' => $shared ? 0 : $this->photoOf($itemId),
            'SizeKey' => self::sizeKeyOf($type, is_array($it['Details']) ? $it['Details'] : [], $it['Channels']),
            'OpenRoute' => $shared
                ? 'ImpPlan/item/' . ImpAccess::scopeToken($k, $p) . '&id=' . $itemId
                : self::openRoute(ImpAccess::scopeToken($k, $p), $itemId),
        ];
    }

    /**
     * The subset of $eventIds (ork_event.event_id) that at least one item of
     * [k, p] is linked to, in the order asked; [] for a viewer the Planner
     * refuses.
     *
     * @param list<int> $eventIds
     * @return list<int>
     */
    public function suitePlannedEventIds(int $k, int $p, array $eventIds): array
    {
        $anchor = new ImpPlanAnchor();
        $anchor->setActor($this->actor);
        $counts = $anchor->plannedCounts($k, $p, $eventIds);
        $out = [];
        foreach ($eventIds as $id) {
            $id = is_numeric($id) ? (int) $id : 0;
            if ($id > 0 && ($counts[$id] ?? 0) > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * The actor's latest saved items at [k, p], newest first, for the hub's
     * "Recently made": [Title, UpdatedAt (server-local, like every other
     * provider's), Route 'ImpPlan/index/<token>&item=<id>']. [] for anyone
     * who can't use the scope.
     *
     * @return list<array{Title:string, UpdatedAt:string, Route:string}>
     */
    public function suiteRecent(int $k, int $p, int $limit): array
    {
        if ($this->actor <= 0 || $k < 0 || $p < 0
            || (int) Ork3::$Lib->impaccess->checkScopeAt($this->actor, $k, $p, ImpAccess::NEED_VIEW)['Status'] !== 0) {
            return [];
        }
        $limit = max(1, min($limit, self::RECENT_MAX));
        $rows = $this->rows(
            'SELECT imp_plan_item_id, title, updated_at, is_private, created_by, assignee_id
               FROM ' . DB_PREFIX . 'imp_plan_item
              WHERE kingdom_id = :k AND park_id = :p AND updated_by = :uid
              ORDER BY updated_at DESC, imp_plan_item_id DESC
              LIMIT ' . $limit,
            ['k' => $k, 'p' => $p, 'uid' => $this->actor]
        );
        $token = ImpAccess::scopeToken($k, $p);
        $items = null;
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['imp_plan_item_id'];
            if ((int) $r['is_private'] === 1) {
                $items ??= $this->items();
                if ($items->accessFor($id, $this->actor) !== 'edit') {
                    continue;
                }
            }
            $t = strtotime((string) $r['updated_at'] . ' UTC');
            $out[] = [
                'Title' => (string) $r['title'],
                'UpdatedAt' => $t === false ? (string) $r['updated_at'] : date('Y-m-d H:i:s', $t),
                'Route' => self::openRoute($token, $id),
            ];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // The plan export (route ImpPlan/csv)
    // -----------------------------------------------------------------------

    /**
     * The plan of [k, p] as CSV text (planner design §7.1): a UTF-8 BOM, the
     * CSV_COLUMNS header, then one row per item ImpPlanItem::listing() finds
     * for $filter (from, to, status[], type[], channel_id, assignee_id,
     * campaign_id, event_detail_id; from/to default to today − 7 … today +
     * 60, UTC). A private item the actor can't open is left out. Every cell
     * is quoted and passed through csvSafe(). CRLF line ends.
     * → Csv, Filename ('plan-{token}-{from}-{to}.csv'), Truncated; the
     * listing's refusal otherwise.
     *
     * @return array{Status:int, Error:string, Csv?:string, Filename?:string, Truncated?:bool}
     */
    public function csv(int $k, int $p, array $filter): array
    {
        $today = gmdate('Y-m-d');
        $from = is_string($filter['from'] ?? null) && $filter['from'] !== '' ? $filter['from'] : gmdate('Y-m-d', (int) strtotime($today . ' UTC') - 7 * 86400);
        $to = is_string($filter['to'] ?? null) && $filter['to'] !== '' ? $filter['to'] : gmdate('Y-m-d', (int) strtotime($today . ' UTC') + 60 * 86400);
        $filter['from'] = $from;
        $filter['to'] = $to;
        $r = $this->items()->listing($k, $p, $filter);
        if ((int) ($r['Status'] ?? 1) !== 0) {
            return $r;
        }
        $out = "\xEF\xBB\xBF" . self::csvLine(self::CSV_COLUMNS);
        foreach ($r['Items'] as $c) {
            if (!isset($c['ItemId'])) {
                continue;   // the reduced chip of a private item the actor can't open
            }
            $type = (string) $c['Type'];
            $out .= self::csvLine([
                (string) $c['Date'],
                (string) $c['Time'],
                (string) $c['Title'],
                self::TYPE_LABELS[$type] ?? $type,
                implode(', ', array_map('strval', $c['ChannelNames'] ?? [])),
                ImpPlanItem::statusLabel((string) $c['Status']),
                (string) $c['AssigneePersona'],
                (string) ($c['CampaignName'] ?? ''),
                (string) ($c['EventName'] ?? ''),
                (string) $c['ScopeName'],
            ]);
        }
        return $this->ok([
            'Csv' => $out,
            'Filename' => 'plan-' . ImpAccess::scopeToken($k, $p) . '-' . $from . '-' . $to . '.csv',
            'Truncated' => (bool) $r['Truncated'],
        ]);
    }

    /**
     * One CSV cell made safe from spreadsheet formula injection: text that
     * starts with =, +, -, @, a tab or a carriage return gets a leading
     * apostrophe; plain numbers (e.g. -5) are left alone.
     */
    public static function csvSafe(string $v): string
    {
        if ($v === '' || is_numeric($v)) {
            return $v;
        }
        return strpos("=+-@\t\r", $v[0]) !== false ? "'" . $v : $v;
    }

    // -----------------------------------------------------------------------
    // Hooks: takedown push, park transfer
    // -----------------------------------------------------------------------

    /** A library photo changed status: block or free the attachments made from it (ImpPlanAsset::onPhotoStatus). */
    public function suitePhotoStatus(int $photoId, string $status): void
    {
        $asset = new ImpPlanAsset();
        $asset->setActor($this->actor);
        $asset->onPhotoStatus($photoId, $status);
    }

    /** A library photo's credit was corrected: rewrite the credit of the attachments made from it (ImpPlanAsset::onPhotoCredit). */
    public function suitePhotoCredit(int $photoId): void
    {
        $asset = new ImpPlanAsset();
        $asset->setActor($this->actor);
        $asset->onPhotoCredit($photoId);
    }

    /** How many Planner rows of the park would take $newKingdomId. */
    public function suiteParkRows(int $parkId, int $newKingdomId): int
    {
        return $this->items()->parkRowCount($parkId, $newKingdomId);
    }

    /** Re-home the park's Planner rows inside the caller's transaction; false when any did not move. */
    public function suiteParkTransferred(int $parkId, int $newKingdomId): bool
    {
        return $this->items()->onParkTransferred($parkId, $newKingdomId);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /** One ImpPlanReminder::week() row in the shell's shape. */
    private function weekRow(array $r, string $token): array
    {
        $id = (int) $r['ItemId'];
        return [
            'ItemId' => $id,
            'Date' => (string) $r['Date'],
            'Time' => (string) $r['Time'],
            'Channel' => self::hubChannel((string) ($r['Type'] ?? ''), (string) ($r['Platform'] ?? '')),
            'ChannelLabel' => (string) $r['ChannelLabel'],
            'Title' => (string) $r['Title'],
            'OwnerPersona' => (string) $r['OwnerPersona'],
            'Status' => (string) $r['Status'],
            'StatusLabel' => (string) $r['StatusLabel'],
            'Next' => (string) $r['Next'],
            'MarkPosted' => ($r['MarkPosted'] ?? false) === true,
            'EventId' => (int) $r['EventId'],
            'PhotoId' => (int) $r['PhotoId'],
            'SizeKey' => (string) $r['SizeKey'],
            'OpenRoute' => self::openRoute($token, $id),
            'KitRoute' => 'ImpPlan/item/' . $token . '&id=' . $id . '&kit=1',
        ];
    }

    /** ImpPlanItem::get() for an item that is at exactly [k, p]; the refusal envelope otherwise. */
    private function itemAt(int $itemId, int $k, int $p): array
    {
        if ($itemId <= 0) {
            return $this->fail('Choose a plan item.');
        }
        $r = $this->items()->get($itemId);
        if ((int) $r['Status'] !== 0) {
            return $r;
        }
        if ((int) $r['Item']['KingdomId'] !== $k || (int) $r['Item']['ParkId'] !== $p) {
            return $this->fail('That item could not be found.');
        }
        return $r;
    }

    /**
     * ImpPlanItem::get() for an ask to share that a scope above [k, p]
     * offers it and [k, p] has neither adopted nor declined (the asks of the
     * item's own date); null otherwise.
     */
    private function askAt(int $itemId, int $k, int $p): ?array
    {
        if ($itemId <= 0 || $k < 0 || $p < 0) {
            return null;
        }
        $row = $this->row(
            'SELECT plan_date FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = :id AND ask_share = 1',
            ['id' => $itemId]
        );
        if ($row === null) {
            return null;
        }
        $items = $this->items();
        $date = (string) $row['plan_date'];
        $asks = $items->asks($k, $p, $date, $date);
        if ((int) ($asks['Status'] ?? 1) !== 0
            || !in_array($itemId, array_map(static fn (array $a): int => (int) $a['SourceItemId'], $asks['Asks']), true)) {
            return null;
        }
        $r = $items->get($itemId);
        return (int) $r['Status'] === 0 ? $r : null;
    }

    /**
     * Each item's type and its first channel's platform (by the channels'
     * order), in one read.
     *
     * @param list<int> $ids
     * @return array<int, array{0:string, 1:string}>
     */
    private function typeAndPlatform(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0));
        if ($ids === []) {
            return [];
        }
        $px = DB_PREFIX;
        $out = [];
        foreach ($this->rows(
            "SELECT i.imp_plan_item_id, i.type, c.platform
               FROM {$px}imp_plan_item i
               LEFT JOIN {$px}imp_plan_item_channel ic ON ic.imp_plan_item_id = i.imp_plan_item_id
               LEFT JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
              WHERE i.imp_plan_item_id IN (" . implode(',', $ids) . ')
              ORDER BY i.imp_plan_item_id, c.sort_order, c.name, c.imp_plan_channel_id'
        ) as $r) {
            $id = (int) $r['imp_plan_item_id'];
            if (!isset($out[$id])) {
                $out[$id] = [(string) $r['type'], (string) ($r['platform'] ?? '')];
            }
        }
        return $out;
    }

    /** @param list<string> $cells one quoted, formula-safe CSV line with CRLF */
    private static function csvLine(array $cells): string
    {
        return implode(',', array_map(
            static fn (string $v): string => '"' . str_replace('"', '""', self::csvSafe($v)) . '"',
            $cells
        )) . "\r\n";
    }

    /** The lowest-numbered active library photo behind the item's live attachments; 0 for none. */
    private function photoOf(int $itemId): int
    {
        $px = DB_PREFIX;
        $r = $this->row(
            "SELECT MIN(ap.imp_photo_id) AS photo_id
               FROM {$px}imp_plan_asset a
               JOIN {$px}imp_plan_asset_photo ap ON ap.imp_plan_asset_id = a.imp_plan_asset_id
               JOIN {$px}imp_photo ph ON ph.imp_photo_id = ap.imp_photo_id AND ph.status = 'active'
              WHERE a.imp_plan_item_id = :id AND a.gone = 0",
            ['id' => $itemId]
        );
        return $r === null ? 0 : (int) $r['photo_id'];
    }

    private function items(): ImpPlanItem
    {
        $i = new ImpPlanItem();
        $i->setActor($this->actor);
        return $i;
    }

    private function reminder(): ImpPlanReminder
    {
        $r = new ImpPlanReminder();
        $r->setActor($this->actor);
        return $r;
    }

    /** The hub's coarse channel: facebook | instagram for those social platforms, print, press, else other. */
    private static function hubChannel(string $type, string $platform): string
    {
        if ($type === 'social') {
            return self::HUB_CHANNELS[$platform] ?? 'other';
        }
        return ($type === 'print' || $type === 'press') ? $type : 'other';
    }

    /**
     * The image size a studio starts from (ImpPlanReminder's rule): the
     * item's own size, else its first image channel's size, else ''.
     */
    private static function sizeKeyOf(string $type, array $details, array $channels): string
    {
        $size = (string) ($details['size'] ?? '');
        if (in_array($size, ImpPlanChannel::SIZE_KEYS, true)) {
            return $size;
        }
        if ($type !== 'social') {
            return '';
        }
        foreach ($channels as $c) {
            $meta = ImpPlanChannel::PLATFORMS[(string) $c['Platform']] ?? null;
            if ($meta === null || !$meta['needs_image']) {
                continue;
            }
            $own = (string) $c['DefaultSize'];
            return in_array($own, ImpPlanChannel::SIZE_KEYS, true) ? $own : (string) $meta['default_size'];
        }
        return '';
    }

    /** The Planner landing with the item open. */
    private static function openRoute(string $token, int $itemId): string
    {
        return 'ImpPlan/index/' . $token . '&item=' . $itemId;
    }
}
