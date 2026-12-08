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
 * nav entry and sub-nav (Plan, Campaigns, and Channels for managers). Sign-off
 * (suitePendingCount/Items) and asks (suiteSharedDown) arrive with the second
 * wave.
 */
class ImpPlan
{
    use ImpDb;

    /** The Planner is live in the suite (ImpSuite::shipped('planner')). */
    public const SUITE_MODULE = 'planner';

    /** The sub-nav pages: the calendar, campaigns, and channels (managers only). */
    public const SUITE_PAGES = [
        'plan' => ['label' => 'Plan', 'icon' => 'fa-calendar-days', 'route' => 'ImpPlan/index'],
        'campaigns' => ['label' => 'Campaigns', 'icon' => 'fa-bullhorn', 'route' => 'ImpPlan/campaigns'],
        'channels' => ['label' => 'Channels', 'icon' => 'fa-share-nodes', 'route' => 'ImpPlan/channels', 'manager' => true],
    ];

    /** The hub's sentence when one tap can't mark every place a post went. */
    public const E_MANY_CHANNELS = 'This post goes to more than one place. Open it to mark each one.';

    /** Most rows suiteRecent() returns. */
    private const RECENT_MAX = 50;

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
    // Handoff context, planned events, recent work
    // -----------------------------------------------------------------------

    /**
     * The facts a studio's context chip needs for an item of [k, p]; null
     * when the item is elsewhere or the actor can't open it. (Items offered
     * down from a parent scope arrive with the second wave.)
     */
    public function suiteContext(int $itemId, int $k, int $p): ?array
    {
        $item = $this->itemAt($itemId, $k, $p);
        if (!isset($item['Item'])) {
            return null;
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
            'Origin' => 'own',
            'SourceName' => '',
            'EventId' => (int) $it['EventId'],
            'PhotoId' => $this->photoOf($itemId),
            'SizeKey' => self::sizeKeyOf($type, is_array($it['Details']) ? $it['Details'] : [], $it['Channels']),
            'OpenRoute' => self::openRoute(ImpAccess::scopeToken($k, $p), $itemId),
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
    // Hooks: takedown push, park transfer
    // -----------------------------------------------------------------------

    /** A library photo changed status: block or free the attachments made from it (ImpPlanAsset::onPhotoStatus). */
    public function suitePhotoStatus(int $photoId, string $status): void
    {
        $asset = new ImpPlanAsset();
        $asset->setActor($this->actor);
        $asset->onPhotoStatus($photoId, $status);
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
