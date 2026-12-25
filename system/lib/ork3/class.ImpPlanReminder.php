<?php

require_once __DIR__ . '/imp_plan_base.php';

/**
 * Marketing Planner reminders: the in-app bell only (ork_notification, type
 * 'imp_plan'). No email, ever.
 *
 * Every notice is claimed in the ledger (ork_imp_plan_notice, unique on item,
 * kind, ref and person) before it is sent: the row is inserted with a random
 * claim, read back by its unique key, and the bell row is written only when
 * the stored claim is ours (planner design Ruling A12; LAST_INSERT_ID() after
 * INSERT IGNORE is not trusted). Two page loads racing on one notice send it
 * once.
 *
 * Bell links are stored for other people, so they are built with
 * ImpSuite::publicUrl(), never with UIR: a crafted Host header cannot put a
 * foreign address in someone else's bell.
 *
 * Nothing runs on a clock (spec Ruling R39): sweepFor() is called when a
 * page is read, and plan() — pure — decides what is due for whom at that
 * moment. Every window compares the item's UTC columns (due_utc,
 * overdue_utc, followup_utc) with the given UTC now, never with NOW().
 *
 * Caps: nothing for an item more than LOOKBACK_DAYS past due; more than
 * BUNDLE_OVER due notices of one kind (due_soon or due_now) for one person
 * on one local date in one scope become one bundled notice; a Legend, a
 * person who lost their role and a scope with IMP turned off get nothing.
 *
 * week() is the hub's list (today … today + 6, with an Overdue group
 * first), one next action per row; upNext() and badge() feed the Planner's
 * "Up next" strip and its nav count; needsYou() lists the items waiting for
 * a manager's OK (the shell's Needs you, through ImpPlan).
 */
class ImpPlanReminder
{
    use ImpPlanBase;

    /** Nothing is sent for an item more than this many days past overdue (Ruling A18). */
    public const LOOKBACK_DAYS = 14;

    /** More than this many due notices on one local date in one scope become one bundle. */
    public const BUNDLE_OVER = 3;

    /** Ledger kinds tied to an item's dates; clearDue() drops these after a move. */
    public const DUE_KINDS = ['due_soon', 'due_now', 'overdue', 'overdue_creator', 'followup_soon', 'followup_overdue'];

    /** The "Up next" strip looks this many days ahead. */
    public const UPNEXT_DAYS = 7;

    /** The badge counts items due within this many hours (plus past due). */
    public const BADGE_HOURS = 48;

    /** Most chips in one upNext() list. */
    private const UPNEXT_MAX = 50;

    /** Most rows week() reads. */
    private const WEEK_MAX = 300;

    /** Most rows needsYou() lists. */
    private const NEEDS_MAX = 200;

    /** Upnext's Asks counts the asks dated today … today + this many days. */
    private const ASKS_DAYS = 6;

    /** Most candidate items one sweep reads. */
    private const SWEEP_MAX = 500;

    /** The sweep reads items this many days back (the cap plus the creator's 48 hours). */
    private const SWEEP_BACK_DAYS = 16;

    private const OPEN = ['draft', 'awaiting_ok', 'ready', 'scheduled', 'todo', 'in_progress'];
    private const NOT_READY = ['draft', 'awaiting_ok', 'todo', 'in_progress'];
    private const NO_DATETIME = '1000-01-01 00:00:00';

    /** Type labels (planner design §4.1): a week row's ChannelLabel for work that is not a social post. */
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

    /**
     * Claim the ledger row for (item, kind, ref, person) and send the bell
     * notice only when this call made the claim. Returns whether it sent.
     * $itemId 0 is a bundle (no single item).
     */
    public function notifyOnce(int $itemId, string $kind, int $ref, int $mundaneId, string $message, string $link): bool
    {
        if (!$this->claim($itemId, $kind, $ref, $mundaneId)) {
            return false;
        }
        return (int) Ork3::$Lib->notification->Add($mundaneId, 'imp_plan', $message, $link) > 0;
    }

    /**
     * The 'assigned' notice to a new assignee: "You're down for: {title} ·
     * {date} ({group})". Never sent to the actor themself, nor for an unknown
     * item. Once per (item, assignee).
     */
    public function notifyAssigned(int $itemId, int $assigneeId): bool
    {
        if ($itemId <= 0 || $assigneeId <= 0 || $assigneeId === $this->actor) {
            return false;
        }
        $item = $this->row(
            'SELECT imp_plan_item_id, kingdom_id, park_id, title, plan_date
               FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = :id',
            ['id' => $itemId]
        );
        if ($item === null) {
            return false;
        }
        $k = (int) $item['kingdom_id'];
        $p = (int) $item['park_id'];
        $ts = strtotime((string) $item['plan_date'] . ' 00:00:00 UTC');
        $date = $ts === false ? (string) $item['plan_date'] : gmdate('D j M', $ts);
        $message = "You're down for: " . (string) $item['title'] . ' · ' . $date . ' (' . $this->scopeName($k, $p) . ')';
        return $this->notifyOnce($itemId, 'assigned', 0, $assigneeId, $message, $this->itemLink($k, $p, $itemId));
    }

    /**
     * Drop the item's date-bound ledger rows (due_*, overdue*, followup_*) so
     * a moved item can be reminded again. 'assigned', 'takedown' and
     * 'sent_back' rows are kept.
     */
    public function clearDue(int $itemId): void
    {
        if ($itemId <= 0) {
            return;
        }
        $this->exec(
            'DELETE FROM ' . DB_PREFIX . "imp_plan_notice
              WHERE imp_plan_item_id = :id
                AND kind IN ('" . implode("', '", self::DUE_KINDS) . "')",
            ['id' => $itemId]
        );
    }

    // -----------------------------------------------------------------------
    // The decision (pure)
    // -----------------------------------------------------------------------

    /**
     * What is due for $uid at $nowUtc (planner design §4.6). $items rows carry
     * ItemId, Status, Type, Title, DueUtc, OverdueUtc, FollowupUtc,
     * FollowupDone, AssigneeId, CreatedBy, Token, ScopeName, LocalDate.
     *
     * → [['ItemId', 'Kind', 'Ref', 'Message', 'Link']]. When more than
     * BUNDLE_OVER decisions of one kind (due_soon, or due_now) fall on one
     * local date in one scope they become one ['ItemId' => 0, 'Kind' =>
     * 'bundle', 'Of' => 'due_soon'|'due_now', 'Ref' => YYYYMMDD, 'Token',
     * 'Covers' => [['ItemId', 'Kind']], ...] decision: "You have N items due
     * tomorrow in {scope}" for due_soon, "… due today in {scope}" for
     * due_now. The two kinds are bundled apart, so the day-before bundle
     * never stands in for the "Time to post" one.
     * Rules: closed items get nothing; nothing more than LOOKBACK_DAYS past
     * due; due_soon and due_now are never sent late; Scheduled gets no
     * due_now; a post still in Draft or Waiting gets one that says so (not
     * when it was added after it was due: optional row key CreatedUtc); the
     * creator hears separately only when somebody else is the assignee, and
     * stands in for the assignee while nobody is.
     *
     * Sign-off (PL-S7): a due_soon for an item Waiting for OK says so
     * ("— waiting for an officer's OK"), and one for an item a manager sent
     * back carries the note (optional row key SendbackNote: "— sent back:
     * {note}"); otherwise "— not ready yet".
     */
    public static function plan(array $items, int $uid, string $nowUtc): array
    {
        $now = self::ts($nowUtc);
        if ($uid <= 0 || $now === null) {
            return [];
        }
        $day = 86400;
        $cap = self::LOOKBACK_DAYS * $day;
        $out = [];
        $groups = [];
        foreach ($items as $it) {
            $id = (int) ($it['ItemId'] ?? 0);
            $status = (string) ($it['Status'] ?? '');
            // A pitch is Done once it is sent, but its follow-up is still to come until an outcome is chosen.
            $awaitsReply = $status === 'done' && (string) ($it['Type'] ?? '') === 'press' && (string) ($it['Outcome'] ?? '') === '';
            if ($id <= 0 || (!in_array($status, self::OPEN, true) && !$awaitsReply)) {
                continue;
            }
            $title = (string) ($it['Title'] ?? '');
            $token = (string) ($it['Token'] ?? '');
            $assignee = (int) ($it['AssigneeId'] ?? 0);
            $creator = (int) ($it['CreatedBy'] ?? 0);
            if ($assignee === 0) {
                $assignee = $creator;
            }
            $toAssignee = $assignee === $uid;
            $toCreator = $creator === $uid && $creator !== $assignee;
            if (!$toAssignee && !$toCreator) {
                continue;
            }
            $link = self::itemUrl($token, $id, false);
            $kit = self::itemUrl($token, $id, true);
            $due = self::ts((string) ($it['DueUtc'] ?? ''));
            $over = self::ts((string) ($it['OverdueUtc'] ?? '')) ?? $due;
            if (!$awaitsReply && $due !== null && $over !== null && $now <= $over + $cap) {
                $soon = null;
                if ($toAssignee) {
                    if (in_array($status, self::NOT_READY, true) && $due - $day <= $now && $now < $due) {
                        $soon = ['due_soon', mb_substr('Due ' . self::dayWord($due, $now, (string) ($it['Tz'] ?? '')) . ': ' . $title . ' — ' . self::notReadyWhy($status, (string) ($it['SendbackNote'] ?? '')), 0, 400), $link];
                    } elseif ($status === 'ready' && $due <= $now && $now < $due + $day) {
                        $soon = ['due_now', 'Time to post: ' . $title, $kit];
                    } elseif (in_array($status, ['draft', 'awaiting_ok'], true) && $due <= $now && $now < $due + $day
                        && (self::ts((string) ($it['CreatedUtc'] ?? '')) ?? 0) < $due) {
                        $soon = ['due_now', mb_substr('Due now: ' . $title . ' — ' . self::notReadyWhy($status, (string) ($it['SendbackNote'] ?? '')), 0, 400), $link];
                    }
                    if ($soon !== null) {
                        $local = (string) ($it['LocalDate'] ?? '');
                        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $local) !== 1) {
                            $local = gmdate('Y-m-d', $due);
                        }
                        $groups[$token . '|' . $local . '|' . $soon[0]][] = count($out);
                        $out[] = self::decision($id, $soon[0], $soon[1], $soon[2]) + ['_g' => [$token, $local, (string) ($it['ScopeName'] ?? ''),
                            $soon[0] === 'due_soon' ? self::dayWord($due, $now, (string) ($it['Tz'] ?? '')) : 'today']];
                    }
                    if ($now >= $over + $day) {
                        $out[] = self::decision($id, 'overdue', 'Did this go out? ' . $title, $kit);
                    }
                }
                if ($toCreator && $now >= $over + 2 * $day) {
                    $out[] = self::decision($id, 'overdue_creator', 'Did this go out? ' . $title, $kit);
                }
            }
            $fu = self::ts((string) ($it['FollowupUtc'] ?? ''));
            if ($toAssignee && (string) ($it['Type'] ?? '') === 'press' && (int) ($it['FollowupDone'] ?? 0) === 0
                && (string) ($it['Outcome'] ?? '') === ''
                && $fu !== null && (string) $it['FollowupUtc'] !== self::NO_DATETIME) {
                if ($fu - $day <= $now && $now < $fu) {
                    $out[] = self::decision($id, 'followup_soon', 'Follow up ' . self::dayWord($fu, $now, (string) ($it['Tz'] ?? '')) . ': ' . $title, $link);
                } elseif ($now >= $fu + $day && $now <= $fu + $cap) {
                    $out[] = self::decision($id, 'followup_overdue', 'Did you follow up? ' . $title, $link);
                }
            }
        }

        // Bundling: more than BUNDLE_OVER due notices of one kind on one date in one scope.
        $bundleAt = [];
        $skip = [];
        foreach ($groups as $idx) {
            if (count($idx) <= self::BUNDLE_OVER) {
                continue;
            }
            [$token, $local, $scopeName, $dayWord] = $out[$idx[0]]['_g'];
            $of = (string) $out[$idx[0]]['Kind'];
            $bundleAt[$idx[0]] = [
                'ItemId' => 0,
                'Kind' => 'bundle',
                'Of' => $of,
                'Ref' => (int) str_replace('-', '', $local),
                'Message' => 'You have ' . count($idx) . ' items due ' . $dayWord . ' in ' . $scopeName,
                'Link' => ImpSuite::publicUrl('ImpPlan/index/' . $token . '&view=list&mine=1'),
                'Token' => $token,
                'Covers' => array_map(static fn (int $i): array => ['ItemId' => $out[$i]['ItemId'], 'Kind' => $out[$i]['Kind']], $idx),
            ];
            foreach ($idx as $i) {
                $skip[$i] = true;
            }
        }
        $final = [];
        foreach ($out as $i => $d) {
            if (isset($bundleAt[$i])) {
                $final[] = $bundleAt[$i];
            }
            if (isset($skip[$i])) {
                continue;
            }
            unset($d['_g']);
            $final[] = $d;
        }
        return $final;
    }

    /** 'today' when $at falls on the current date in the item's own zone, else 'tomorrow'. */
    private static function dayWord(int $at, int $now, string $tz): string
    {
        try {
            $zone = new DateTimeZone($tz !== '' ? $tz : date_default_timezone_get());
        } catch (Throwable $e) {
            $zone = new DateTimeZone(date_default_timezone_get());
        }
        $day = static fn (int $t): string => (new DateTimeImmutable('@' . $t))->setTimezone($zone)->format('Y-m-d');
        return $day($at) === $day($now) ? 'today' : 'tomorrow';
    }

    /** The outcome chosen for a press pitch, from the item's details JSON; '' = not yet. */
    private static function outcomeOf(string $details): string
    {
        $d = json_decode($details, true);
        return is_array($d) && is_scalar($d['outcome'] ?? null) ? (string) $d['outcome'] : '';
    }

    // -----------------------------------------------------------------------
    // The sweep (on read)
    // -----------------------------------------------------------------------

    /**
     * Send $uid what is due for them now. No scope check: it acts only for
     * $uid, over their open items (assigned or created) in scopes where IMP
     * is on and they still have a role. A Legend gets nothing. A bundle first
     * claims the ledger rows of the items it covers, so they never go out
     * singly, then sends one notice keyed by its kind — 'bundle_soon:{token}'
     * or 'bundle_now:{token}' — and the date, so the day-before bundle and
     * the "Time to post" bundle for the same date are each sent once.
     *
     * @return array{Status:int, Error:string, Sent:int}
     */
    public function sweepFor(int $uid, ?string $nowUtc = null): array
    {
        $now = $this->nowUtc($nowUtc);
        if ($uid <= 0 || Legend::isLegend($uid)) {
            return $this->ok(['Sent' => 0]);
        }
        $t = (int) strtotime($now . ' UTC');
        $lo = gmdate('Y-m-d H:i:s', $t - self::SWEEP_BACK_DAYS * 86400);
        $hi = gmdate('Y-m-d H:i:s', $t + 86400);
        $rows = $this->rows(
            'SELECT imp_plan_item_id, kingdom_id, park_id, type, title, status, plan_date, due_utc, overdue_utc,
                    followup_utc, followup_done, assignee_id, created_by, created_at, sendback_note, tz, details
               FROM ' . DB_PREFIX . 'imp_plan_item
              WHERE (assignee_id = :a OR created_by = :c)
                AND ((status IN (' . self::quoted(self::OPEN) . ')
                      AND (due_utc BETWEEN :lo1 AND :hi1 OR overdue_utc BETWEEN :lo2 AND :hi2))
                     OR (type = \'press\' AND status IN (' . self::quoted(array_merge(self::OPEN, ['done'])) . ')
                      AND followup_done = 0 AND followup_utc BETWEEN :lo3 AND :hi3))
              ORDER BY due_utc, imp_plan_item_id
              LIMIT ' . self::SWEEP_MAX,
            ['a' => $uid, 'c' => $uid, 'lo1' => $lo, 'hi1' => $hi, 'lo2' => $lo, 'hi2' => $hi, 'lo3' => $lo, 'hi3' => $hi]
        );
        $open = [];
        $items = [];
        foreach ($rows as $r) {
            $k = (int) $r['kingdom_id'];
            $p = (int) $r['park_id'];
            $key = $k . ':' . $p;
            if (!isset($open[$key])) {
                $open[$key] = Ork3::$Lib->impaccess->isEnabled($k, $p)
                    && Ork3::$Lib->impaccess->roleFor($uid, $k, $p) !== null;
            }
            if (!$open[$key]) {
                continue;
            }
            $items[] = [
                'ItemId' => (int) $r['imp_plan_item_id'],
                'Status' => (string) $r['status'],
                'Type' => (string) $r['type'],
                'Title' => (string) $r['title'],
                'DueUtc' => (string) $r['due_utc'],
                'OverdueUtc' => (string) $r['overdue_utc'],
                'FollowupUtc' => (string) $r['followup_utc'],
                'FollowupDone' => (int) $r['followup_done'],
                'AssigneeId' => (int) $r['assignee_id'],
                'CreatedBy' => (int) $r['created_by'],
                'CreatedUtc' => (string) $r['created_at'],
                'Token' => ImpAccess::scopeToken($k, $p),
                'ScopeName' => $this->scopeName($k, $p),
                'LocalDate' => (string) $r['plan_date'],
                'SendbackNote' => (string) $r['sendback_note'],
                'Tz' => (string) $r['tz'],
                'Outcome' => self::outcomeOf((string) $r['details']),
            ];
        }
        $sent = 0;
        foreach (self::plan($items, $uid, $now) as $d) {
            if ($d['Kind'] === 'bundle') {
                foreach ($d['Covers'] as $c) {
                    $this->claim((int) $c['ItemId'], (string) $c['Kind'], 0, $uid);
                }
                $kind = ($d['Of'] === 'due_soon' ? 'bundle_soon:' : 'bundle_now:') . $d['Token'];
                $ok = $this->notifyOnce(0, $kind, (int) $d['Ref'], $uid, (string) $d['Message'], (string) $d['Link']);
            } else {
                $ok = $this->notifyOnce((int) $d['ItemId'], (string) $d['Kind'], (int) $d['Ref'], $uid, (string) $d['Message'], (string) $d['Link']);
            }
            if ($ok) {
                $sent++;
            }
        }
        return $this->ok(['Sent' => $sent]);
    }

    // -----------------------------------------------------------------------
    // Reads: up next, badge, the week
    // -----------------------------------------------------------------------

    /**
     * The Planner's "Up next" strip for the actor at [k,p] (need view).
     * Yours: open items assigned to the actor, due within UPNEXT_DAYS or past
     * due, soonest first. Managers also get Nobody (open items due within
     * UPNEXT_DAYS and no more than LOOKBACK_DAYS ago with no assignee, or an
     * assignee who has lost access) and AwaitingOk; for others both are [].
     * Asks (everyone, PL-S1): how many asks to share from the scopes above
     * are dated today … today + 6 (UTC) and not yet adopted or declined.
     *
     * @return array{Status:int, Error:string, Yours?:list<array>, Nobody?:list<array>, AwaitingOk?:list<array>, Asks?:int}
     */
    public function upNext(int $k, int $p, ?string $nowUtc = null): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return ['Status' => (int) $gate['Status'], 'Error' => (string) $gate['Error']];
        }
        $now = $this->nowUtc($nowUtc);
        $t = (int) strtotime($now . ' UTC');
        $ahead = gmdate('Y-m-d H:i:s', $t + self::UPNEXT_DAYS * 86400);
        $back = gmdate('Y-m-d H:i:s', $t - self::LOOKBACK_DAYS * 86400);
        $cols = 'imp_plan_item_id, type, title, status, plan_date, has_time, plan_time, due_utc, overdue_utc,
                 assignee_id, created_by, is_private';
        $from = ' FROM ' . DB_PREFIX . 'imp_plan_item WHERE kingdom_id = :k AND park_id = :p ';
        $yours = $this->rows(
            "SELECT {$cols}{$from} AND assignee_id = :uid AND status IN (" . self::quoted(self::OPEN) . ")
                AND due_utc < :ahead ORDER BY due_utc, imp_plan_item_id LIMIT " . self::UPNEXT_MAX,
            ['k' => $k, 'p' => $p, 'uid' => $this->actor, 'ahead' => $ahead]
        );
        $nobody = [];
        $awaiting = [];
        if ($this->isManagerHere($k, $p)) {
            $roles = [];
            foreach ($this->rows(
                "SELECT {$cols}{$from} AND status IN (" . self::quoted(self::OPEN) . ")
                    AND due_utc >= :back AND due_utc < :ahead ORDER BY due_utc, imp_plan_item_id LIMIT " . self::WEEK_MAX,
                ['k' => $k, 'p' => $p, 'back' => $back, 'ahead' => $ahead]
            ) as $r) {
                $a = (int) $r['assignee_id'];
                if ($a > 0 && !isset($roles[$a])) {
                    $roles[$a] = Ork3::$Lib->impaccess->roleFor($a, $k, $p) !== null;
                }
                if ($a === 0 || !$roles[$a]) {
                    $nobody[] = $r;
                    if (count($nobody) >= self::UPNEXT_MAX) {
                        break;
                    }
                }
            }
            $awaiting = $this->rows(
                "SELECT {$cols}{$from} AND status = 'awaiting_ok' ORDER BY due_utc, imp_plan_item_id LIMIT " . self::UPNEXT_MAX,
                ['k' => $k, 'p' => $p]
            );
        }
        $chips = fn (array $rows): array => array_map(fn (array $r): array => $this->chip($r, $k, $p, $now), $rows);
        return $this->ok([
            'Yours' => $chips($yours),
            'Nobody' => $chips($nobody),
            'AwaitingOk' => $chips($awaiting),
            'Asks' => $this->askCount($k, $p, substr($now, 0, 10)),
        ]);
    }

    /**
     * The hub's Needs you rows for [k,p] (planner design §5.7, §10.1 B):
     * the scope's items Waiting for OK, oldest request first, for a manager
     * of the scope; [] for anyone else. A private item the manager can't
     * open is left out (they can't approve it). Since is the UTC time the
     * item was last saved — the moment it was put up for the OK.
     *
     * @return list<array{Kind:string, ItemId:int, Title:string, WhoPersona:string, Since:string, Token:string}>
     */
    public function needsYou(int $k, int $p): array
    {
        if ($this->actor <= 0 || $k < 0 || $p < 0
            || (int) $this->need($k, $p)['Status'] !== 0 || !$this->isManagerHere($k, $p)) {
            return [];
        }
        $token = ImpAccess::scopeToken($k, $p);
        $team = null;
        $personas = [];
        $out = [];
        foreach ($this->rows(
            'SELECT imp_plan_item_id, title, ok_requested_by, assignee_id, created_by, is_private, updated_at
               FROM ' . DB_PREFIX . "imp_plan_item
              WHERE kingdom_id = :k AND park_id = :p AND status = 'awaiting_ok'
              ORDER BY updated_at, imp_plan_item_id
              LIMIT " . self::NEEDS_MAX,
            ['k' => $k, 'p' => $p]
        ) as $r) {
            if ((int) $r['is_private'] === 1 && $this->actor !== (int) $r['assignee_id'] && $this->actor !== (int) $r['created_by']) {
                $team ??= $this->isExactTeam($this->actor, $k, $p);
                if (!$team) {
                    continue;
                }
            }
            $who = (int) $r['ok_requested_by'];
            if ($who > 0 && !isset($personas[$who])) {
                $personas[$who] = $this->personaOf($who);
            }
            $out[] = [
                'Kind' => 'plan_ok',
                'ItemId' => (int) $r['imp_plan_item_id'],
                'Title' => (string) $r['title'],
                'WhoPersona' => $who > 0 ? $personas[$who] : '',
                'Since' => (string) $r['updated_at'],
                'Token' => $token,
            ];
        }
        return $out;
    }

    /**
     * The count on the Planner's nav entry for $uid at [k,p]: their open
     * items due within BADGE_HOURS or past due. 0 when they have no role
     * there or IMP is off.
     */
    public function badge(int $uid, int $k, int $p, ?string $nowUtc = null): int
    {
        if ($uid <= 0 || $k < 0 || $p < 0 || !Ork3::$Lib->impaccess->isEnabled($k, $p)
            || Ork3::$Lib->impaccess->roleFor($uid, $k, $p) === null) {
            return 0;
        }
        $t = (int) strtotime($this->nowUtc($nowUtc) . ' UTC');
        $r = $this->row(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'imp_plan_item
              WHERE kingdom_id = :k AND park_id = :p AND assignee_id = :uid
                AND status IN (' . self::quoted(self::OPEN) . ') AND due_utc < :until',
            ['k' => $k, 'p' => $p, 'uid' => $uid, 'until' => gmdate('Y-m-d H:i:s', $t + self::BADGE_HOURS * 3600)]
        );
        return $r === null ? 0 : (int) $r['n'];
    }

    /**
     * The hub's "This week" for [k,p] (need view): open items dated $today …
     * $today + 6 in Week, and open items dated before $today (no more than
     * LOOKBACK_DAYS back) in Overdue. $today is the caller's local date
     * (spec Ruling R30); without it, the UTC date of $nowUtc. Items are
     * placed by their own local date (plan_date), so an item near midnight
     * is listed once.
     *
     * Next, one per row: an open social item whose channels need an image,
     * with no usable image and no "image ready elsewhere" → make_image; a
     * print item with no design or PDF → make_flyer; a press item with no
     * Press Kit link → add_press; a Ready or Scheduled item dated today or
     * earlier → post_now (the post-now kit; Ruling R42); otherwise open.
     * MarkPosted is true only for a Ready or Scheduled row in Overdue.
     *
     * @return array{Status:int, Error:string, Overdue?:list<array>, Week?:list<array>}
     */
    public function week(int $k, int $p, ?string $nowUtc = null, ?string $today = null): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return ['Status' => (int) $gate['Status'], 'Error' => (string) $gate['Error']];
        }
        $now = $this->nowUtc($nowUtc);
        $today = ($today !== null && $this->validDate($today)) ? $today : substr($now, 0, 10);
        $t = (int) strtotime($today . ' 00:00:00 UTC');
        $rows = $this->rows(
            'SELECT imp_plan_item_id, type, title, status, plan_date, has_time, plan_time, details, image_elsewhere,
                    assignee_id, created_by, is_private, event_id
               FROM ' . DB_PREFIX . 'imp_plan_item
              WHERE kingdom_id = :k AND park_id = :p AND status IN (' . self::quoted(self::OPEN) . ')
                AND plan_date BETWEEN :from AND :to
              ORDER BY plan_date, has_time, plan_time, imp_plan_item_id
              LIMIT ' . self::WEEK_MAX,
            ['k' => $k, 'p' => $p, 'from' => gmdate('Y-m-d', $t - self::LOOKBACK_DAYS * 86400), 'to' => gmdate('Y-m-d', $t + 6 * 86400)]
        );
        $out = ['Overdue' => [], 'Week' => []];
        if ($rows === []) {
            return $this->ok($out);
        }
        $px = DB_PREFIX;
        $ids = implode(',', array_map(static fn (array $r): int => (int) $r['imp_plan_item_id'], $rows));
        $channels = [];
        foreach ($this->rows(
            "SELECT ic.imp_plan_item_id, c.platform, c.name, c.default_size
               FROM {$px}imp_plan_item_channel ic
               JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
              WHERE ic.imp_plan_item_id IN ({$ids})
              ORDER BY c.sort_order, c.name, c.imp_plan_channel_id"
        ) as $c) {
            $channels[(int) $c['imp_plan_item_id']][] = $c;
        }
        $images = $this->idSet(
            "SELECT a.imp_plan_item_id FROM {$px}imp_plan_asset a
              WHERE a.imp_plan_item_id IN ({$ids}) AND a.kind = 'image' AND a.gone = 0
                AND NOT EXISTS (SELECT 1 FROM {$px}imp_plan_asset_photo ap
                                  LEFT JOIN {$px}imp_photo ph ON ph.imp_photo_id = ap.imp_photo_id
                                 WHERE ap.imp_plan_asset_id = a.imp_plan_asset_id
                                   AND (ph.imp_photo_id IS NULL OR ph.status <> 'active'))"
        );
        $designs = $this->idSet(
            "SELECT imp_plan_item_id FROM {$px}imp_plan_asset
              WHERE imp_plan_item_id IN ({$ids}) AND kind IN ('design', 'pdf') AND gone = 0"
        );
        $kits = $this->idSet("SELECT imp_plan_item_id FROM {$px}imp_plan_item_kit WHERE imp_plan_item_id IN ({$ids})");
        $photos = [];
        foreach ($this->rows(
            "SELECT a.imp_plan_item_id, MIN(ap.imp_photo_id) AS photo_id
               FROM {$px}imp_plan_asset a
               JOIN {$px}imp_plan_asset_photo ap ON ap.imp_plan_asset_id = a.imp_plan_asset_id
               JOIN {$px}imp_photo ph ON ph.imp_photo_id = ap.imp_photo_id AND ph.status = 'active'
              WHERE a.imp_plan_item_id IN ({$ids}) AND a.gone = 0
              GROUP BY a.imp_plan_item_id"
        ) as $ph) {
            $photos[(int) $ph['imp_plan_item_id']] = (int) $ph['photo_id'];
        }
        $personas = [];
        $team = null;
        foreach ($rows as $r) {
            $id = (int) $r['imp_plan_item_id'];
            $type = (string) $r['type'];
            $status = (string) $r['status'];
            $date = (string) $r['plan_date'];
            $overdue = $date < $today;
            $assignee = (int) $r['assignee_id'];
            $canSee = true;
            if ((int) $r['is_private'] === 1 && $this->actor !== $assignee && $this->actor !== (int) $r['created_by']) {
                $team ??= $this->isExactTeam($this->actor, $k, $p);
                $canSee = $team;
            }
            $chs = $channels[$id] ?? [];
            $needsImage = false;
            foreach ($chs as $c) {
                if (!empty(ImpPlanChannel::PLATFORMS[(string) $c['platform']]['needs_image'])) {
                    $needsImage = true;
                    break;
                }
            }
            if ($type === 'social' && $needsImage && !isset($images[$id]) && (int) $r['image_elsewhere'] !== 1) {
                $next = 'make_image';
            } elseif ($type === 'print' && !isset($designs[$id])) {
                $next = 'make_flyer';
            } elseif ($type === 'press' && !isset($kits[$id])) {
                $next = 'add_press';
            } elseif (($status === 'ready' || $status === 'scheduled') && $date <= $today) {
                $next = 'post_now';
            } else {
                $next = 'open';
            }
            if ($assignee > 0 && !isset($personas[$assignee])) {
                $personas[$assignee] = $this->personaOf($assignee);
            }
            $row = [
                'ItemId' => $id,
                'Date' => $date,
                'Time' => (int) $r['has_time'] === 1 ? substr((string) $r['plan_time'], 0, 5) : '',
                'Platform' => $type === 'social' && $chs !== [] ? (string) $chs[0]['platform'] : '',
                'ChannelLabel' => $type === 'social'
                    ? implode(', ', array_map(static fn (array $c): string => (string) $c['name'], $chs))
                    : (self::TYPE_LABELS[$type] ?? ''),
                'Type' => $type,
                'Title' => $canSee ? (string) $r['title'] : 'Private item',
                'OwnerPersona' => $canSee && $assignee > 0 ? $personas[$assignee] : '',
                'Status' => $status,
                'StatusLabel' => ImpPlanItem::statusLabel($status),
                'Next' => $canSee ? $next : 'open',
                'MarkPosted' => $overdue && ($status === 'ready' || $status === 'scheduled'),
                'EventId' => $canSee ? (int) $r['event_id'] : 0,
                'PhotoId' => $canSee ? ($photos[$id] ?? 0) : 0,
                'SizeKey' => $canSee ? $this->sizeKeyOf((string) $r['details'], $type, $chs) : '',
            ];
            $out[$overdue ? 'Overdue' : 'Week'][] = $row;
        }
        return $this->ok($out);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Claim the ledger row for (item, kind, ref, person) without sending.
     * True only when this call made the claim (Ruling A12).
     */
    private function claim(int $itemId, string $kind, int $ref, int $mundaneId): bool
    {
        if ($itemId < 0 || $mundaneId <= 0 || $kind === '' || strlen($kind) > 32) {
            return false;
        }
        $key = ['item' => $itemId, 'kind' => $kind, 'ref' => $ref, 'uid' => $mundaneId];
        $claim = bin2hex(random_bytes(8));
        $this->exec(
            'INSERT IGNORE INTO ' . DB_PREFIX . 'imp_plan_notice
                (imp_plan_item_id, kind, ref, mundane_id, claim, sent_at)
             VALUES (:item, :kind, :ref, :uid, :claim, :at)',
            $key + ['claim' => $claim, 'at' => gmdate('Y-m-d H:i:s')]
        );
        $row = $this->row(
            'SELECT claim FROM ' . DB_PREFIX . 'imp_plan_notice
              WHERE imp_plan_item_id = :item AND kind = :kind AND ref = :ref AND mundane_id = :uid',
            $key
        );
        return $row !== null && (string) $row['claim'] === $claim;
    }

    /** An "Up next" chip; a private item the actor can't open shows as "Private item". */
    private function chip(array $r, int $k, int $p, string $now): array
    {
        $status = (string) $r['status'];
        $assignee = (int) $r['assignee_id'];
        $canSee = (int) $r['is_private'] !== 1 || $this->actor === $assignee || $this->actor === (int) $r['created_by']
            || $this->isExactTeam($this->actor, $k, $p);
        return [
            'ItemId' => (int) $r['imp_plan_item_id'],
            'Token' => ImpAccess::scopeToken($k, $p),
            'Type' => (string) $r['type'],
            'Title' => $canSee ? (string) $r['title'] : 'Private item',
            'Status' => $status,
            'StatusLabel' => ImpPlanItem::statusLabel($status),
            'Date' => (string) $r['plan_date'],
            'Time' => (int) $r['has_time'] === 1 ? substr((string) $r['plan_time'], 0, 5) : '',
            'DueUtc' => (string) $r['due_utc'],
            'PastDue' => $now >= (string) $r['overdue_utc'],
            'AssigneeId' => $assignee,
            'AssigneePersona' => $canSee ? $this->personaOf($assignee) : '',
        ];
    }

    /** The image size a row's next step starts from: details.size, else its first image channel's size. */
    private function sizeKeyOf(string $detailsJson, string $type, array $channels): string
    {
        $d = json_decode($detailsJson, true);
        $size = is_array($d) ? (string) ($d['size'] ?? '') : '';
        if (in_array($size, ImpPlanChannel::SIZE_KEYS, true)) {
            return $size;
        }
        if ($type !== 'social') {
            return '';
        }
        foreach ($channels as $c) {
            $meta = ImpPlanChannel::PLATFORMS[(string) $c['platform']] ?? null;
            if ($meta === null || !$meta['needs_image']) {
                continue;
            }
            $own = (string) $c['default_size'];
            return in_array($own, ImpPlanChannel::SIZE_KEYS, true) ? $own : (string) $meta['default_size'];
        }
        return '';
    }

    /** Open asks to share offered to [k,p] dated $today … $today + ASKS_DAYS; 0 when the read is refused. */
    private function askCount(int $k, int $p, string $today): int
    {
        $t = strtotime($today . ' 00:00:00 UTC');
        if ($t === false) {
            return 0;
        }
        $items = new ImpPlanItem();
        $items->setActor($this->actor);
        $r = $items->asks($k, $p, $today, gmdate('Y-m-d', $t + self::ASKS_DAYS * 86400));
        return (int) ($r['Status'] ?? 1) === 0 ? count($r['Asks']) : 0;
    }

    /** Why a due_soon item isn't ready: waiting for the OK, sent back (with the note), or simply not ready. */
    private static function notReadyWhy(string $status, string $sendbackNote): string
    {
        if ($status === 'awaiting_ok') {
            return "waiting for an officer's OK";
        }
        $note = trim($sendbackNote);
        return $note !== '' ? 'sent back: ' . $note : 'not ready yet';
    }

    /** @return array<int, true> the first column of $sql's rows, as a set */
    private function idSet(string $sql): array
    {
        $set = [];
        foreach ($this->rows($sql) as $r) {
            $set[(int) reset($r)] = true;
        }
        return $set;
    }

    private static function decision(int $itemId, string $kind, string $message, string $link): array
    {
        return ['ItemId' => $itemId, 'Kind' => $kind, 'Ref' => 0, 'Message' => $message, 'Link' => $link];
    }

    /** A UTC 'Y-m-d H:i:s' as a timestamp; null when it is not one. */
    private static function ts(string $utc): ?int
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $utc) !== 1) {
            return null;
        }
        $t = strtotime($utc . ' UTC');
        return $t === false ? null : $t;
    }

    /** @param list<string> $keys fixed keys only (class constants) */
    private static function quoted(array $keys): string
    {
        return "'" . implode("', '", $keys) . "'";
    }

    /** The absolute link to an item card by scope token; $kit adds &kit=1. */
    private static function itemUrl(string $token, int $itemId, bool $kit): string
    {
        return ImpSuite::publicUrl('ImpPlan/item/' . $token . '&id=' . $itemId . ($kit ? '&kit=1' : ''));
    }

    /** The absolute, Host-independent link to an item card; $kit adds &kit=1 (the post-now kit). */
    private function itemLink(int $k, int $p, int $itemId, bool $kit = false): string
    {
        return self::itemUrl(ImpAccess::scopeToken($k, $p), $itemId, $kit);
    }
}
