<?php

require_once __DIR__ . '/imp_plan_base.php';

/**
 * Marketing Planner channels and per-scope settings (planner-design §5.2,
 * spec PL-M3).
 *
 * A channel is one of the group's own accounts (a Facebook group, an
 * Instagram handle, a Discord server): a name, a platform, a link or handle,
 * the image size it usually wants and a weekly target. Managers set them up;
 * members see them. The ORK never posts for a group and never holds a
 * password or token: no such column exists, and save()/addStarters() read
 * only the keys they name, so anything else a caller sends is dropped.
 *
 * Settings are one row per scope (absent = defaults): the default post time,
 * whether posts need an officer's OK before Ready, and whether the onboarding
 * card was dismissed.
 *
 * Brand handles and Planner channels stay two lists (spec Ruling R32): the
 * page may prefill the starter tick-list from Brand once, which is why a
 * starter row may carry a Link.
 *
 * Cadence (PL-S8): a channel's optional weekly target, and the weeks of a
 * range where the scope has planned fewer posts on it than that.
 */
class ImpPlanChannel
{
    use ImpPlanBase;

    /**
     * The one limits table (§4.2). imp-plan-core.js carries the same table as
     * JSON between its PLATFORMS markers; ImpPlanParityTest compares them key
     * for key, in order. limit 0 = no practical limit.
     */
    public const PLATFORMS = [
        'facebook_page' => ['label' => 'Facebook page', 'icon' => 'fab fa-facebook', 'limit' => 0, 'fold' => 0, 'hashtag_max' => 0, 'needs_image' => true, 'default_size' => 'ig_portrait', 'feed' => true, 'story' => true, 'link_hint' => false],
        'facebook_group' => ['label' => 'Facebook group', 'icon' => 'fab fa-facebook', 'limit' => 0, 'fold' => 0, 'hashtag_max' => 0, 'needs_image' => true, 'default_size' => 'ig_portrait', 'feed' => true, 'story' => false, 'link_hint' => false],
        'instagram' => ['label' => 'Instagram', 'icon' => 'fab fa-instagram', 'limit' => 2200, 'fold' => 125, 'hashtag_max' => 30, 'needs_image' => true, 'default_size' => 'ig_portrait', 'feed' => true, 'story' => true, 'link_hint' => true],
        'x' => ['label' => 'X', 'icon' => 'fab fa-x-twitter', 'limit' => 280, 'fold' => 0, 'hashtag_max' => 0, 'needs_image' => true, 'default_size' => 'landscape', 'feed' => true, 'story' => false, 'link_hint' => false],
        'bluesky' => ['label' => 'Bluesky', 'icon' => 'fab fa-bluesky', 'limit' => 300, 'fold' => 0, 'hashtag_max' => 0, 'needs_image' => true, 'default_size' => 'landscape', 'feed' => true, 'story' => false, 'link_hint' => false],
        'threads' => ['label' => 'Threads', 'icon' => 'fab fa-threads', 'limit' => 500, 'fold' => 0, 'hashtag_max' => 0, 'needs_image' => true, 'default_size' => 'landscape', 'feed' => true, 'story' => false, 'link_hint' => false],
        'tiktok' => ['label' => 'TikTok', 'icon' => 'fab fa-tiktok', 'limit' => 2200, 'fold' => 0, 'hashtag_max' => 0, 'needs_image' => true, 'default_size' => 'story', 'feed' => false, 'story' => true, 'link_hint' => false],
        'discord' => ['label' => 'Discord', 'icon' => 'fab fa-discord', 'limit' => 2000, 'fold' => 0, 'hashtag_max' => 0, 'needs_image' => false, 'default_size' => 'landscape', 'feed' => false, 'story' => false, 'link_hint' => false],
        'youtube' => ['label' => 'YouTube', 'icon' => 'fab fa-youtube', 'limit' => 5000, 'fold' => 0, 'hashtag_max' => 0, 'needs_image' => true, 'default_size' => 'landscape', 'feed' => false, 'story' => false, 'link_hint' => false],
        'website' => ['label' => 'Website', 'icon' => 'fas fa-globe', 'limit' => 0, 'fold' => 0, 'hashtag_max' => 0, 'needs_image' => false, 'default_size' => 'landscape', 'feed' => false, 'story' => false, 'link_hint' => false],
        'newsletter' => ['label' => 'Newsletter / email list', 'icon' => 'fas fa-envelope', 'limit' => 0, 'fold' => 0, 'hashtag_max' => 0, 'needs_image' => false, 'default_size' => '', 'feed' => false, 'story' => false, 'link_hint' => false],
        'meetup' => ['label' => 'Meetup', 'icon' => 'fab fa-meetup', 'limit' => 0, 'fold' => 0, 'hashtag_max' => 0, 'needs_image' => true, 'default_size' => 'landscape', 'feed' => false, 'story' => false, 'link_hint' => false],
        'other' => ['label' => 'Other', 'icon' => 'fas fa-bullhorn', 'limit' => 0, 'fold' => 0, 'hashtag_max' => 0, 'needs_image' => false, 'default_size' => '', 'feed' => false, 'story' => false, 'link_hint' => false],
    ];

    /** The keys of ImpCore.SIZES in imp-core.js, in order (ImpPlanParityTest). */
    public const SIZE_KEYS = [
        'ig_square', 'ig_portrait', 'story', 'landscape', 'ig_landscape', 'pinterest', 'fb_cover',
        'fb_event', 'fb_group', 'x_header', 'linkedin_banner', 'yt_banner', 'discord_banner', 'profile',
    ];

    /** Offered to a manager whose group has no channels yet. */
    public const STARTERS = ['facebook_group', 'facebook_page', 'instagram', 'discord', 'x', 'tiktok'];

    /** 0 = Sunday. */
    public const WEEK_START = 0;

    /** Active channels per scope; archived ones do not count. */
    public const MAX_PER_SCOPE = 40;

    public const NAME_MAX = 80;
    public const LINK_MAX = 255;
    public const CADENCE_MAX = 21;
    public const DEFAULT_POST_TIME = '18:00';

    /** Longest range cadence() reads, in days. */
    public const CADENCE_SPAN_MAX_DAYS = 366;

    /** Profile URL patterns for a bare handle; other platforms need a full link. */
    private const HANDLE_URLS = [
        'instagram' => 'https://www.instagram.com/%s',
        'x' => 'https://x.com/%s',
        'bluesky' => 'https://bsky.app/profile/%s',
        'threads' => 'https://www.threads.net/@%s',
        'tiktok' => 'https://www.tiktok.com/@%s',
    ];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Channels
    // -----------------------------------------------------------------------

    /** Need view. → Channels[], ordered sort_order, name; archived ones only with $includeArchived. */
    public function listing(int $k, int $p, bool $includeArchived = false): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT c.*, EXISTS(SELECT 1 FROM {$px}imp_plan_item_channel ic WHERE ic.imp_plan_channel_id = c.imp_plan_channel_id) AS in_use
               FROM {$px}imp_plan_channel c
              WHERE c.kingdom_id = :k AND c.park_id = :p" . ($includeArchived ? '' : ' AND c.active = 1') . '
              ORDER BY c.sort_order, c.name, c.imp_plan_channel_id',
            ['k' => $k, 'p' => $p]
        );
        return $this->ok(['Channels' => array_map([$this, 'shape'], $rows)]);
    }

    /**
     * Need manage. Create (ChannelId 0 or absent) or update a channel. Only
     * Name, Platform, Link, DefaultSize, CadencePerWeek and SortOrder are
     * read; on update an absent key keeps its value. → ChannelId.
     */
    public function save(int $k, int $p, array $in): array
    {
        $gate = $this->need($k, $p, ImpAccess::NEED_MANAGE);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $id = (int) ($in['ChannelId'] ?? 0);
        $old = null;
        if ($id > 0) {
            $old = $this->channelAt($k, $p, $id);
            if ($old === null) {
                return $this->fail('Unknown channel.');
            }
        }
        $clean = $this->clean($in, $old);
        if (isset($clean['Error'])) {
            return $this->fail($clean['Error']);
        }
        $now = gmdate('Y-m-d H:i:s');
        $px = DB_PREFIX;

        if ($old === null) {
            // Count and insert under one lock on the scope's active rows, so
            // two managers saving at once can't push the scope past the cap.
            $this->db->BeginTrans();
            try {
                if ($this->activeCount($k, $p, true) >= self::MAX_PER_SCOPE) {
                    $this->db->RollbackTrans();
                    return $this->fail($this->fullError());
                }
                $id = $this->insert($k, $p, $clean, $now);
                if ($id <= 0 || !$this->db->CommitTrans()) {
                    $this->db->RollbackTrans();
                    return $this->fail("The channel couldn't be saved. Please try again.");
                }
            } catch (Throwable $e) {
                $this->db->RollbackTrans();
                return $this->fail("The channel couldn't be saved. Please try again.");
            }
            $this->planLog('channel', $id, 'channel_create', ['title' => $clean['name'], 'platform' => $clean['platform']], $k, $p);
            return $this->ok(['ChannelId' => $id]);
        }

        $changed = [];
        foreach (['name', 'platform', 'link', 'default_size', 'cadence_per_week', 'sort_order'] as $col) {
            if ((string) $old[$col] !== (string) $clean[$col]) {
                $changed[] = $col;
            }
        }
        if ($changed === []) {
            return $this->ok(['ChannelId' => $id]);
        }
        $ok = $this->exec(
            "UPDATE {$px}imp_plan_channel
                SET name = :name, platform = :platform, link = :link, default_size = :size,
                    cadence_per_week = :cadence, sort_order = :sort, updated_at = :now
              WHERE imp_plan_channel_id = :id AND kingdom_id = :k AND park_id = :p",
            [
                'name' => $clean['name'], 'platform' => $clean['platform'], 'link' => $clean['link'],
                'size' => $clean['default_size'], 'cadence' => $clean['cadence_per_week'], 'sort' => $clean['sort_order'],
                'now' => $now, 'id' => $id, 'k' => $k, 'p' => $p,
            ]
        );
        if (!$ok) {
            return $this->fail("The channel couldn't be saved. Please try again.");
        }
        if (in_array('platform', $changed, true)) {
            // A connection posts to one place; a channel that is now for another site must not keep it.
            (new ImpPlanConnection())->forget($id);
        }
        $this->planLog('channel', $id, 'channel_update', ['title' => $clean['name'], 'fields' => $changed], $k, $p);
        return $this->ok(['ChannelId' => $id]);
    }

    /**
     * Need manage. The starter tick-list: rows [{Platform, Name, Link?}], 1..6,
     * platforms from STARTERS. A blank name takes the platform's label. All
     * or nothing. → Created.
     */
    public function addStarters(int $k, int $p, array $rows): array
    {
        $gate = $this->need($k, $p, ImpAccess::NEED_MANAGE);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $rows = array_values($rows);
        if ($rows === [] || count($rows) > count(self::STARTERS)) {
            return $this->fail('Choose up to ' . count(self::STARTERS) . ' starter channels.');
        }
        $clean = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                return $this->fail('Choose a site or app.');
            }
            $platform = $this->str($row['Platform'] ?? '');
            if (!in_array($platform, self::STARTERS, true)) {
                return $this->fail('Choose a site or app.');
            }
            $name = $this->str($row['Name'] ?? '');
            $in = [
                'Platform' => $platform,
                'Name' => trim($name) === '' ? self::PLATFORMS[$platform]['label'] : $name,
                'Link' => $row['Link'] ?? '',
            ];
            $c = $this->clean($in, null);
            if (isset($c['Error'])) {
                return $this->fail($c['Error']);
            }
            $clean[] = $c;
        }
        $now = gmdate('Y-m-d H:i:s');
        $ids = [];
        $this->db->BeginTrans();
        try {
            if ($this->activeCount($k, $p, true) + count($clean) > self::MAX_PER_SCOPE) {
                $this->db->RollbackTrans();
                return $this->fail($this->fullError());
            }
            foreach ($clean as $c) {
                $id = $this->insert($k, $p, $c, $now);
                if ($id <= 0) {
                    $this->db->RollbackTrans();
                    return $this->fail("The channels couldn't be saved. Please try again.");
                }
                $ids[] = [$id, $c];
            }
            if (!$this->db->CommitTrans()) {
                return $this->fail("The channels couldn't be saved. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            return $this->fail("The channels couldn't be saved. Please try again.");
        }
        foreach ($ids as [$id, $c]) {
            $this->planLog('channel', $id, 'channel_create', ['title' => $c['name'], 'platform' => $c['platform'], 'via' => 'starters'], $k, $p);
        }
        return $this->ok(['Created' => count($ids)]);
    }

    /** Need manage. Archive (hide from pickers, keep on items) or bring back. */
    public function setArchived(int $k, int $p, int $channelId, bool $archived): array
    {
        $gate = $this->need($k, $p, ImpAccess::NEED_MANAGE);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $row = $this->channelAt($k, $p, $channelId);
        if ($row === null) {
            return $this->fail('Unknown channel.');
        }
        $wasActive = (int) $row['active'] === 1;
        if ($wasActive === !$archived) {
            return $this->ok();
        }
        $this->db->BeginTrans();
        try {
            // Bringing one back counts against the cap: same lock as save().
            if (!$archived && $this->activeCount($k, $p, true) >= self::MAX_PER_SCOPE) {
                $this->db->RollbackTrans();
                return $this->fail($this->fullError());
            }
            $ok = $this->exec(
                'UPDATE ' . DB_PREFIX . 'imp_plan_channel SET active = :active, updated_at = :now
                  WHERE imp_plan_channel_id = :id AND kingdom_id = :k AND park_id = :p',
                ['active' => $archived ? 0 : 1, 'now' => gmdate('Y-m-d H:i:s'), 'id' => $channelId, 'k' => $k, 'p' => $p]
            );
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                $ok = false;
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            $ok = false;
        }
        if (!$ok) {
            return $this->fail("The channel couldn't be saved. Please try again.");
        }
        $this->planLog('channel', $channelId, 'channel_archive', ['title' => (string) $row['name'], 'archived' => $archived], $k, $p);
        return $this->ok();
    }

    /** Need manage. Delete a channel no item has ever named; otherwise refuse (archive instead). */
    public function remove(int $k, int $p, int $channelId): array
    {
        $gate = $this->need($k, $p, ImpAccess::NEED_MANAGE);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $row = $this->channelAt($k, $p, $channelId);
        if ($row === null) {
            return $this->fail('Unknown channel.');
        }
        if ($this->inUse($channelId)) {
            return $this->fail('This channel is on past items. Archive it instead.');
        }
        $px = DB_PREFIX;
        // The NOT EXISTS guard closes the race with an item saved in between.
        $ok = $this->exec(
            "DELETE FROM {$px}imp_plan_channel
              WHERE imp_plan_channel_id = :id AND kingdom_id = :k AND park_id = :p
                AND NOT EXISTS (SELECT 1 FROM {$px}imp_plan_item_channel ic WHERE ic.imp_plan_channel_id = :id2)",
            ['id' => $channelId, 'k' => $k, 'p' => $p, 'id2' => $channelId]
        );
        if (!$ok) {
            return $this->fail("The channel couldn't be removed. Please try again.");
        }
        if ($this->channelAt($k, $p, $channelId) !== null) {
            return $this->fail('This channel is on past items. Archive it instead.');
        }
        (new ImpPlanConnection())->forget($channelId);
        $this->planLog('channel', $channelId, 'channel_remove', ['title' => (string) $row['name']], $k, $p);
        return $this->ok();
    }

    // -----------------------------------------------------------------------
    // Settings
    // -----------------------------------------------------------------------

    /** Need view. → Settings {DefaultPostTime 'HH:MM', NeedsOk, OnboardingDismissed}; defaults when no row. */
    public function settings(int $k, int $p): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        return $this->ok(['Settings' => $this->readSettings($k, $p)]);
    }

    /** Need manage. In: DefaultPostTime ('H:i'), NeedsOk; absent keys keep their value. Upsert. → Settings. */
    public function saveSettings(int $k, int $p, array $in): array
    {
        $gate = $this->need($k, $p, ImpAccess::NEED_MANAGE);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $cur = $this->readSettings($k, $p);
        $time = $cur['DefaultPostTime'];
        if (array_key_exists('DefaultPostTime', $in)) {
            $time = trim($this->str($in['DefaultPostTime']));
            if (!$this->validTime($time)) {
                return $this->fail('Choose a default post time.');
            }
        }
        $needsOk = array_key_exists('NeedsOk', $in) ? $this->flag($in['NeedsOk']) : $cur['NeedsOk'];
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'imp_plan_setting
                (kingdom_id, park_id, default_post_time, needs_ok, onboarding_dismissed, updated_by, updated_at)
             VALUES (:k, :p, :t, :ok, 0, :actor, :now)
             ON DUPLICATE KEY UPDATE default_post_time = VALUES(default_post_time), needs_ok = VALUES(needs_ok),
                                     updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
            ['k' => $k, 'p' => $p, 't' => $time . ':00', 'ok' => $needsOk ? 1 : 0, 'actor' => $this->actor, 'now' => gmdate('Y-m-d H:i:s')]
        );
        if (!$ok) {
            return $this->fail("The settings couldn't be saved. Please try again.");
        }
        $this->planLog('setting', 0, 'settings', [
            'title' => $this->scopeName($k, $p), 'DefaultPostTime' => $time, 'NeedsOk' => $needsOk,
        ], $k, $p);
        return $this->ok(['Settings' => $this->readSettings($k, $p)]);
    }

    /**
     * Need view (any role; PL-S15). The getting-started card is put away for
     * the scope and does not come back: onboarding_dismissed = 1, upserted
     * with the defaults when the scope has no settings row yet. Other
     * settings are untouched. → Settings.
     */
    public function dismissOnboarding(int $k, int $p): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'imp_plan_setting
                (kingdom_id, park_id, default_post_time, needs_ok, onboarding_dismissed, updated_by, updated_at)
             VALUES (:k, :p, :t, 0, 1, :actor, :now)
             ON DUPLICATE KEY UPDATE onboarding_dismissed = 1',
            ['k' => $k, 'p' => $p, 't' => self::DEFAULT_POST_TIME . ':00', 'actor' => $this->actor, 'now' => gmdate('Y-m-d H:i:s')]
        );
        if (!$ok) {
            return $this->fail("That couldn't be saved. Please try again.");
        }
        return $this->ok(['Settings' => $this->readSettings($k, $p)]);
    }

    // -----------------------------------------------------------------------
    // Cadence (PL-S8)
    // -----------------------------------------------------------------------

    /**
     * Need view. The weeks (Sunday start, WEEK_START) overlapping [$from,
     * $to] in which an active channel with a weekly target has fewer planned
     * posts than the target: Weeks [{WeekStart, ChannelId, Name, Platform,
     * Planned, Target}], by week, then the channels' order. A whole week
     * counts even when the range cuts it. Planned counts the channel rows of
     * the scope's items dated in that week, except skipped items and rows
     * skipped on that channel. Counts only (a private item counts like any
     * other; nothing about it is shown). The range is a year at most.
     */
    public function cadence(int $k, int $p, string $from, string $to): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $from = trim($from);
        $to = trim($to);
        if (!$this->validDate($from) || !$this->validDate($to) || $to < $from) {
            return $this->fail('Choose a valid date range.');
        }
        $utc = new DateTimeZone('UTC');
        $first = new DateTimeImmutable($from . ' 00:00:00', $utc);
        $last = new DateTimeImmutable($to . ' 00:00:00', $utc);
        if ((int) $first->diff($last)->format('%a') > self::CADENCE_SPAN_MAX_DAYS) {
            return $this->fail('Choose a range of a year or less.');
        }
        $px = DB_PREFIX;
        $channels = $this->rows(
            "SELECT imp_plan_channel_id, name, platform, cadence_per_week FROM {$px}imp_plan_channel
              WHERE kingdom_id = :k AND park_id = :p AND active = 1 AND cadence_per_week > 0
              ORDER BY sort_order, name, imp_plan_channel_id",
            ['k' => $k, 'p' => $p]
        );
        if ($channels === []) {
            return $this->ok(['Weeks' => []]);
        }
        $back = ((int) $first->format('w') - self::WEEK_START + 7) % 7;
        $weekStart = $first->modify('-' . $back . ' days');
        $weekEnd = $last->modify('+' . ((self::WEEK_START + 6 - (int) $last->format('w') + 7) % 7) . ' days');

        $planned = [];
        foreach ($this->rows(
            "SELECT ic.imp_plan_channel_id AS ch, i.plan_date AS d, COUNT(*) AS n
               FROM {$px}imp_plan_item i
               JOIN {$px}imp_plan_item_channel ic ON ic.imp_plan_item_id = i.imp_plan_item_id
              WHERE i.kingdom_id = :k AND i.park_id = :p AND i.plan_date BETWEEN :f AND :t
                AND i.status <> 'skipped' AND ic.state <> 'skipped'
              GROUP BY ic.imp_plan_channel_id, i.plan_date",
            ['k' => $k, 'p' => $p, 'f' => $weekStart->format('Y-m-d'), 't' => $weekEnd->format('Y-m-d')]
        ) as $r) {
            $d = new DateTimeImmutable((string) $r['d'] . ' 00:00:00', $utc);
            $wk = $d->modify('-' . (((int) $d->format('w') - self::WEEK_START + 7) % 7) . ' days')->format('Y-m-d');
            $key = (int) $r['ch'] . '|' . $wk;
            $planned[$key] = ($planned[$key] ?? 0) + (int) $r['n'];
        }

        $weeks = [];
        for ($w = $weekStart; $w <= $weekEnd; $w = $w->modify('+7 days')) {
            $wk = $w->format('Y-m-d');
            foreach ($channels as $c) {
                $id = (int) $c['imp_plan_channel_id'];
                $target = (int) $c['cadence_per_week'];
                $n = $planned[$id . '|' . $wk] ?? 0;
                if ($n < $target) {
                    $weeks[] = [
                        'WeekStart' => $wk,
                        'ChannelId' => $id,
                        'Name' => (string) $c['name'],
                        'Platform' => (string) $c['platform'],
                        'Planned' => $n,
                        'Target' => $target,
                    ];
                }
            }
        }
        return $this->ok(['Weeks' => $weeks]);
    }

    // -----------------------------------------------------------------------
    // Pure
    // -----------------------------------------------------------------------

    /**
     * Where "Open {channel}" goes: an http(s) link as given; a handle
     * (@name or a bare [A-Za-z0-9_.]{1,60}) on Instagram, X, Bluesky, Threads
     * or TikTok becomes its profile URL; anything else is ''. Never returns
     * any other scheme.
     */
    public static function openUrl(string $platform, string $link): string
    {
        if (!isset(self::PLATFORMS[$platform])) {
            return '';
        }
        $link = trim($link);
        if ($link === '' || mb_strlen($link) > self::LINK_MAX) {
            return '';
        }
        if (preg_match('#^https?://#i', $link) === 1) {
            if (preg_match('/[\s<>"\'\\\\\x00-\x1f\x7f]/', $link) === 1) {
                return '';
            }
            $parts = parse_url($link);
            if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
                || (string) ($parts['host'] ?? '') === '') {
                return '';
            }
            return $link;
        }
        if (isset(self::HANDLE_URLS[$platform]) && preg_match('/^@?([A-Za-z0-9_.]{1,60})$/', $link, $m) === 1) {
            return sprintf(self::HANDLE_URLS[$platform], $m[1]);
        }
        return '';
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Validate a channel's fields over its current row (null = create).
     *
     * @return array{name:string, platform:string, link:string, default_size:string, cadence_per_week:int, sort_order:int}|array{Error:string}
     */
    private function clean(array $in, ?array $old): array
    {
        $name = array_key_exists('Name', $in) ? $this->clip($this->text($in['Name']), self::NAME_MAX) : (string) ($old['name'] ?? '');
        if ($name === '') {
            return ['Error' => 'Give the channel a name.'];
        }
        $platform = array_key_exists('Platform', $in) ? trim($this->str($in['Platform'])) : (string) ($old['platform'] ?? '');
        if (!isset(self::PLATFORMS[$platform])) {
            return ['Error' => 'Choose a site or app.'];
        }
        $link = array_key_exists('Link', $in) ? $this->clip($this->text($in['Link']), self::LINK_MAX) : (string) ($old['link'] ?? '');
        if (array_key_exists('DefaultSize', $in)) {
            $size = trim($this->str($in['DefaultSize']));
            if ($size !== '' && !in_array($size, self::SIZE_KEYS, true)) {
                return ['Error' => 'Unknown image size.'];
            }
        } else {
            $size = $old !== null ? (string) $old['default_size'] : self::PLATFORMS[$platform]['default_size'];
        }
        $cadence = (int) ($old['cadence_per_week'] ?? 0);
        if (array_key_exists('CadencePerWeek', $in)) {
            $v = $in['CadencePerWeek'];
            if ($v === '' || $v === null) {
                $v = 0;
            }
            if (!is_numeric($v) || (int) $v != $v || (int) $v < 0 || (int) $v > self::CADENCE_MAX) {
                return ['Error' => 'Choose 0 to ' . self::CADENCE_MAX . ' posts a week.'];
            }
            $cadence = (int) $v;
        }
        $sort = $old !== null ? (int) $old['sort_order'] : -1;
        if (array_key_exists('SortOrder', $in) && is_numeric($in['SortOrder'])) {
            $sort = max(0, min(100000, (int) $in['SortOrder']));
        }
        return [
            'name' => $name, 'platform' => $platform, 'link' => $link, 'default_size' => $size,
            'cadence_per_week' => $cadence, 'sort_order' => $sort,
        ];
    }

    /** Insert a cleaned channel; sort_order -1 = after the last one. → new id or 0. */
    private function insert(int $k, int $p, array $c, string $now): int
    {
        $px = DB_PREFIX;
        $sort = (int) $c['sort_order'];
        if ($sort < 0) {
            $r = $this->row("SELECT COALESCE(MAX(sort_order), -1) + 1 AS n FROM {$px}imp_plan_channel WHERE kingdom_id = :k AND park_id = :p", ['k' => $k, 'p' => $p]);
            $sort = $r === null ? 0 : (int) $r['n'];
        }
        $ok = $this->exec(
            "INSERT INTO {$px}imp_plan_channel
                (kingdom_id, park_id, name, platform, link, default_size, cadence_per_week, active, sort_order, created_by, created_at, updated_at)
             VALUES (:k, :p, :name, :platform, :link, :size, :cadence, 1, :sort, :actor, :now, :now2)",
            [
                'k' => $k, 'p' => $p, 'name' => $c['name'], 'platform' => $c['platform'], 'link' => $c['link'],
                'size' => $c['default_size'], 'cadence' => $c['cadence_per_week'], 'sort' => $sort,
                'actor' => $this->actor, 'now' => $now, 'now2' => $now,
            ]
        );
        return $ok ? $this->lastId() : 0;
    }

    /** The row of channel $id when it belongs to [k,p]. */
    private function channelAt(int $k, int $p, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        return $this->row(
            'SELECT * FROM ' . DB_PREFIX . 'imp_plan_channel WHERE imp_plan_channel_id = :id AND kingdom_id = :k AND park_id = :p',
            ['id' => $id, 'k' => $k, 'p' => $p]
        );
    }

    /**
     * Active channels in [k,p]. With $lock (inside a transaction) the scope's
     * active index range is locked FOR UPDATE, so a concurrent insert or
     * un-archive into the scope waits until this transaction ends.
     */
    private function activeCount(int $k, int $p, bool $lock = false): int
    {
        $r = $this->row(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'imp_plan_channel WHERE kingdom_id = :k AND park_id = :p AND active = 1'
                . ($lock ? ' FOR UPDATE' : ''),
            ['k' => $k, 'p' => $p]
        );
        return $r === null ? 0 : (int) $r['n'];
    }

    private function inUse(int $channelId): bool
    {
        return $this->row(
            'SELECT 1 AS hit FROM ' . DB_PREFIX . 'imp_plan_item_channel WHERE imp_plan_channel_id = :id LIMIT 1',
            ['id' => $channelId]
        ) !== null;
    }

    private function fullError(): string
    {
        return 'This group already has ' . self::MAX_PER_SCOPE . ' channels.';
    }

    /** @return array{DefaultPostTime:string, NeedsOk:bool, OnboardingDismissed:bool} */
    private function readSettings(int $k, int $p): array
    {
        $r = $this->row(
            'SELECT default_post_time, needs_ok, onboarding_dismissed FROM ' . DB_PREFIX . 'imp_plan_setting
              WHERE kingdom_id = :k AND park_id = :p',
            ['k' => $k, 'p' => $p]
        );
        if ($r === null) {
            return ['DefaultPostTime' => self::DEFAULT_POST_TIME, 'NeedsOk' => false, 'OnboardingDismissed' => false];
        }
        $t = substr((string) $r['default_post_time'], 0, 5);
        return [
            'DefaultPostTime' => $this->validTime($t) ? $t : self::DEFAULT_POST_TIME,
            'NeedsOk' => (int) $r['needs_ok'] === 1,
            'OnboardingDismissed' => (int) $r['onboarding_dismissed'] === 1,
        ];
    }

    /** One DB row as the Channels[] entry. */
    private function shape(array $r): array
    {
        $platform = (string) $r['platform'];
        $meta = self::PLATFORMS[$platform] ?? null;
        return [
            'ChannelId' => (int) $r['imp_plan_channel_id'],
            'Name' => (string) $r['name'],
            'Platform' => $platform,
            'PlatformLabel' => $meta === null ? $platform : $meta['label'],
            'Icon' => $meta === null ? 'fas fa-bullhorn' : $meta['icon'],
            'Link' => (string) $r['link'],
            'OpenUrl' => self::openUrl($platform, (string) $r['link']),
            'DefaultSize' => (string) $r['default_size'],
            'CadencePerWeek' => (int) $r['cadence_per_week'],
            'Active' => (int) $r['active'] === 1,
            'SortOrder' => (int) $r['sort_order'],
            'NeedsImage' => $meta !== null && $meta['needs_image'],
            'InUse' => (int) $r['in_use'] === 1,
        ];
    }

    /** A scalar as a string; arrays and objects become ''. */
    private function str($v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    /** A scalar as one line of text: control characters become spaces. */
    private function text($v): string
    {
        return (string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $this->str($v));
    }

    private function flag($v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        return is_scalar($v) && filter_var($v, FILTER_VALIDATE_BOOLEAN);
    }
}
