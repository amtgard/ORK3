<?php

require_once __DIR__ . '/imp_plan_base.php';

/**
 * Marketing Planner items (planner-design §5.3, spec PL-M2 / PL-M10 /
 * PL-M14): the social posts, print runs, press outreach, listings,
 * newsletters and in-person work on a scope's calendar.
 *
 * Items belong to the scope, not to a person: any member creates and edits;
 * deleting is for the creator or a manager of the scope. Content saves carry
 * the version the editor loaded and a stale one is refused with Conflict (no
 * silent overwrite, Ruling A9); move and assign are single-field writes that
 * still bump the version, so a stale card can't quietly put the old date or
 * person back.
 *
 * Times (Ruling A4): the item keeps its wall-clock date, time and the IANA
 * zone of the browser that set it; the lib stores due_utc / overdue_utc
 * beside them and every reminder compares those with UTC_TIMESTAMP().
 *
 * An item links to an ORK event by both ids (event_id and
 * event_calendardetail_id) and remembers the event's start date and its own
 * offset from it, so a moved event can shift its plan.
 *
 * Every write is logged in ork_imp_plan_log; the delete row outlives the item.
 *
 * Statuses follow §4.1 (setStatus, markChannel): Posted is set only by a
 * person — a channel marked posted records who and when, and nothing moves an
 * item to Posted because its date has passed.
 *
 * Roll-up (spec PL-M12, Ruling R28): a kingdom-level or Amtgard calendar can
 * show its child scopes' items read-only, and get() answers 'read' to someone
 * with a role at an ancestor scope. Officers keep the climbing authority
 * ImpAccess gives them, so a kingdom officer still edits a park's item — by
 * its own scope, never through the roll-up.
 *
 * Officer sign-off (spec PL-S7): when the scope's settings say needs_ok, a
 * member's Ready is stored as Waiting for OK until a manager approves it or
 * sends it back with a note. Ruling G04: the OK covers the content it saw —
 * when a member (not a manager there) changes the caption, the channels, a
 * channel caption or the image-elsewhere tick of a Ready or Scheduled item
 * while needs_ok is on, update() returns it to Waiting for OK, clears
 * approved_by / approved_at and logs the status change (reason 'edited').
 * Images attached or removed through ImpPlanAsset are not update() edits.
 * reassignAll hands a person's open items to
 * someone else (PL-S12); mine lists the actor's items in every group
 * (PL-S5); history reads the item's log (PL-S14).
 *
 * Private items (PL-S2, Ruling A11) open in full only for the exact-scope
 * team, the creator, the assignee and ORK admins; everyone else with a role
 * there, an officer who only climbs included, sees the reduced chip.
 *
 * Ask parks to share (spec PL-S1): a kingdom-level or Amtgard item with
 * ask_share set is offered to every descendant scope (asks). Someone with a
 * role there opens it as a 'suggestion' and either adopts it — a Draft copy
 * in their own scope that links back (source_item_id), with the images their
 * scope may use — or dismisses it for their whole scope. get()'s ShareStats
 * counts the direct child scopes whose copy is Posted.
 */
class ImpPlanItem
{
    use ImpPlanBase;

    public const TYPES = ['social', 'print', 'press', 'listing', 'newsletter', 'in_person', 'other'];

    /** Type labels (planner design §4.1). */
    public const TYPE_LABELS = [
        'social' => 'Social post',
        'print' => 'Flyers or posters',
        'press' => 'Contact the press',
        'listing' => 'Event page or listing',
        'newsletter' => 'Newsletter / announcement',
        'in_person' => 'In-person demo or visit',
        'other' => 'Other',
    ];

    /** Status labels (planner design §4.1). */
    public const STATUS_LABELS = [
        'draft' => 'Draft',
        'awaiting_ok' => 'Waiting for OK',
        'ready' => 'Ready',
        'scheduled' => 'Scheduled',
        'posted' => 'Posted',
        'todo' => 'To do',
        'in_progress' => 'In progress',
        'done' => 'Done',
        'skipped' => 'Skipped',
    ];

    public const POST_STATUSES = ['draft', 'awaiting_ok', 'ready', 'scheduled', 'posted', 'skipped'];
    public const TASK_STATUSES = ['todo', 'in_progress', 'done', 'skipped'];
    public const OPEN = ['draft', 'awaiting_ok', 'ready', 'scheduled', 'todo', 'in_progress'];
    public const CLOSED = ['posted', 'done', 'skipped'];
    public const LOCKED = ['posted', 'done'];

    /** Statuses a post only reaches with the officer's OK when the scope asks for one. */
    private const OK_GIVEN = ['ready', 'scheduled', 'posted'];

    private const NEEDS_OK_FIRST = "This post needs an officer's OK before it goes out. Mark it Ready to ask for one.";

    public const TITLE_MAX = 160;
    public const CAPTION_MAX = 5000;
    public const NOTES_MAX = 2000;
    public const MAX_CHANNELS = 12;
    public const RANGE_MAX_DAYS = 366;
    public const LIST_MAX = 500;

    /** Longest calendar() range, in days. */
    private const CALENDAR_MAX_DAYS = 62;

    /** Most chips calendar() returns. */
    private const CALENDAR_MAX = 600;

    /** Most items one bulkCampaign() call changes. */
    private const BULK_MAX = 200;

    /** Most people people() lists. */
    private const PEOPLE_MAX = 200;

    /** Most log rows history() returns. */
    private const HISTORY_MAX = 200;

    /** Press Kit links per item, and the longest link label. */
    private const KIT_MAX = 10;
    private const KIT_LABEL_MAX = 160;

    /** Most items kitUses() lists. */
    private const KIT_USES_MAX = 200;

    private const ASK_NOTE_MAX = 200;

    /** Most asks asks() returns; most names ShareStats lists as Missing. */
    private const ASKS_MAX = 200;
    private const MISSING_MAX = 60;
    private const ANCHOR_NAME_MAX = 100;
    private const NO_DATE = '1000-01-01';
    private const NO_DATETIME = '1000-01-01 00:00:00';

    /** Statuses a social item leaves for Draft when it is no longer ready. */
    private const READY_FAMILY = ['ready', 'scheduled', 'awaiting_ok'];

    /**
     * The details JSON per type (§4.3); '*' applies to every type. Rule:
     * [str, max] | [int, min, max] | [enum, values] | [url, max] | [date] |
     * [set, values] | [size].
     */
    private const DETAIL_SCHEMA = [
        'print' => [
            'quantity' => ['int', 0, 100000],
            'places' => ['str', 500],
            'cost' => ['str', 60],
            'format' => ['str', 24],
            'hang_by' => ['date'],
        ],
        'press' => [
            'outlet' => ['str', 120],
            'contact' => ['str', 200],
            'outcome' => ['enum', ['', 'no_reply', 'declined', 'interested', 'covered']],
            'coverage_url' => ['url', 500],
        ],
        'listing' => [
            'venue' => ['enum', ['facebook_event', 'meetup', 'community_calendar', 'store_board', 'other']],
            'venue_name' => ['str', 120],
            'link' => ['url', 500],
        ],
        'in_person' => [
            'place' => ['str', 160],
            'staffing' => ['str', 300],
            'bring' => ['set', ['flyers', 'loaner_gear', 'signup_sheet']],
            'bring_other' => ['str', 200],
        ],
        '*' => [
            'size' => ['size'],
            'hint' => ['enum', ['', 'library_upload']],
            'assign_hint' => ['str', 60],
        ],
    ];

    /** Input key => the columns it writes (for the change log). */
    private const FIELD_COLUMNS = [
        'Type' => ['type'],
        'Title' => ['title'],
        'Caption' => ['caption'],
        'Notes' => ['notes'],
        'Details' => ['details'],
        'ImageElsewhere' => ['image_elsewhere'],
        'CampaignId' => ['imp_plan_campaign_id'],
        'EventDetailId' => ['event_calendardetail_id', 'event_id'],
        'FollowupDate' => ['followup_date'],
        'Private' => ['is_private'],
        'AskShare' => ['ask_share'],
        'AskShareNote' => ['ask_share_note'],
        'TemplateKey' => ['template_key'],
        'SeriesId' => ['imp_plan_series_id'],
    ];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Writes
    // -----------------------------------------------------------------------

    /**
     * Need view at [k,p]. $in: Title and Date required; Type (default
     * social), Time ('H:i' or '' = any time), Tz, ChannelIds, ChannelCaptions
     * {channelId: text}, Caption, Notes, Details, ImageElsewhere, AssigneeId,
     * CampaignId, EventDetailId, FollowupDate, Private, AskShare (kingdom and
     * Amtgard items only), AskShareNote, TemplateKey, SeriesId. Starts as
     * Draft (social) or To do. → ItemId, Version (1), ItemStatus.
     */
    public function create(int $k, int $p, array $in): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $prep = $this->prepare($in, null, $k, $p);
        if (isset($prep['Error'])) {
            return $this->fail($prep['Error']);
        }
        $cols = $prep['cols'];
        $cols['status'] = self::familyOf($cols['type']) === 'post' ? 'draft' : 'todo';
        $now = gmdate('Y-m-d H:i:s');
        $cols += [
            'kingdom_id' => $k, 'park_id' => $p, 'version' => 1,
            'created_by' => $this->actor, 'created_at' => $now, 'updated_by' => $this->actor, 'updated_at' => $now,
        ];

        $this->db->BeginTrans();
        try {
            $id = $this->insertItem($cols);
            $ok = $id > 0 && $this->writeChannels($id, $prep['channels'] ?? [], $prep['captions'] ?? [], []);
            if ($ok) {
                $this->planLog('item', $id, 'create', ['title' => $cols['title'], 'type' => $cols['type']], $k, $p);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The item couldn't be saved. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanItem::create: ' . $e->getMessage());
            return $this->fail("The item couldn't be saved. Please try again.");
        }
        if ((int) $cols['assignee_id'] > 0) {
            $this->reminder()->notifyAssigned($id, (int) $cols['assignee_id']);
        }
        return $this->ok(['ItemId' => $id, 'Version' => 1, 'ItemStatus' => $cols['status']]);
    }

    /**
     * Edit an item: the keys of create(), only those present change. A
     * locked item (posted, done) needs $unlock; a $version other than the
     * stored one is refused with Conflict (By, At, Version) unless $force.
     * A social item that was Ready / Scheduled / Waiting for OK drops to Draft
     * when it is no longer ready; a type change is allowed only from Draft or
     * To do and maps the status across families. → ItemId, Version,
     * ItemStatus.
     */
    public function update(int $itemId, array $in, int $version, bool $force = false, bool $unlock = false): array
    {
        [$row, $refusal] = $this->editable($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];

        $this->db->BeginTrans();
        try {
            $row = $this->row(
                'SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE',
                ['id' => $itemId]
            );
            if ($row === null) {
                $this->db->RollbackTrans();
                return $this->fail('That item could not be found.');
            }
            $status = (string) $row['status'];
            if (in_array($status, self::LOCKED, true) && !$unlock) {
                $this->db->RollbackTrans();
                return $this->fail('This item is done. Choose Edit anyway to change it.');
            }
            $current = (int) $row['version'];
            if ($version !== $current && !$force) {
                $this->db->RollbackTrans();
                return $this->conflict($row);
            }
            $prep = $this->prepare($in, $row, $k, $p);
            if (isset($prep['Error'])) {
                $this->db->RollbackTrans();
                return $this->fail($prep['Error']);
            }
            $cols = $prep['cols'];

            // A type change: only from Draft / To do; the status follows the family.
            $newStatus = $status;
            if ($cols['type'] !== (string) $row['type']) {
                if (!in_array($status, ['draft', 'todo'], true)) {
                    $this->db->RollbackTrans();
                    return $this->fail('The type can change only while the item is a Draft or To do.');
                }
                $newStatus = self::familyOf($cols['type']) === 'post' ? 'draft' : 'todo';
            }

            // The channel set after this save.
            $existing = $this->channelStates($itemId);
            $finalIds = $prep['channels'] ?? array_keys($existing);
            if (isset($prep['channels'])) {
                foreach ($existing as $cid => $state) {
                    if ($state === 'posted' && !in_array($cid, $finalIds, true)) {
                        $finalIds[] = $cid;   // posted rows stay
                    }
                }
            }

            // Ready -> Draft when a social item is no longer ready.
            if ($cols['type'] === 'social' && in_array($newStatus, self::READY_FAMILY, true)) {
                $problems = self::readyProblems(
                    (string) $cols['caption'],
                    $this->platformsOf($finalIds),
                    $this->usableImages($itemId),
                    (int) $cols['image_elsewhere'] === 1
                );
                if ($problems !== []) {
                    $newStatus = 'draft';
                }
            }

            // Ruling G04: a member's content edit on an OK'd item asks for the OK again.
            $reOk = in_array($newStatus, ['ready', 'scheduled'], true)
                && self::familyOf((string) $cols['type']) === 'post'
                && ((string) $cols['caption'] !== (string) $row['caption']
                    || (int) $cols['image_elsewhere'] !== (int) $row['image_elsewhere']
                    || $this->channelContentDiffers($itemId, $existing, $prep['channels'] ?? null, $prep['captions'] ?? []))
                && !$this->isManagerHere($k, $p)
                && $this->needsOk($k, $p);
            if ($reOk) {
                $newStatus = 'awaiting_ok';
            }

            $changed = [];
            foreach ($cols as $c => $v) {
                if ((string) $row[$c] !== (string) $v) {
                    $changed[$c] = $v;
                }
            }
            if ($newStatus !== $status) {
                $changed['status'] = $newStatus;
            }
            if ($reOk) {
                $changed += ['ok_requested_by' => $this->actor, 'approved_by' => 0, 'sendback_note' => ''];
            }
            $channelsChanged = $this->channelsDiffer($existing, $prep['channels'] ?? null, $prep['captions'] ?? []);
            if ($changed === [] && !$channelsChanged) {
                $this->db->RollbackTrans();
                return $this->ok(['ItemId' => $itemId, 'Version' => $current, 'ItemStatus' => $status]);
            }

            $ok = $this->updateItem($itemId, $changed)
                && $this->writeChannels($itemId, $prep['channels'] ?? null, $prep['captions'] ?? [], $existing)
                && (!$reOk || $this->exec(
                    'UPDATE ' . DB_PREFIX . 'imp_plan_item SET approved_at = NULL WHERE imp_plan_item_id = :id',
                    ['id' => $itemId]
                ));
            if ($ok) {
                $this->logUpdate($itemId, $row, $changed, $channelsChanged, $k, $p, (string) $cols['title']);
                if ($reOk) {
                    $this->planLog('item', $itemId, 'status', [
                        'title' => (string) $cols['title'], 'from' => $status, 'to' => 'awaiting_ok', 'via' => 'item', 'reason' => 'edited',
                    ], $k, $p);
                }
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The item couldn't be saved. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanItem::update: ' . $e->getMessage());
            return $this->fail("The item couldn't be saved. Please try again.");
        }
        if (isset($changed['plan_date']) || isset($changed['plan_time']) || isset($changed['has_time']) || isset($changed['tz'])) {
            $this->reminder()->clearDue($itemId);
        }
        if (isset($changed['assignee_id']) && (int) $changed['assignee_id'] > 0) {
            $this->reminder()->notifyAssigned($itemId, (int) $changed['assignee_id']);
        }
        return $this->ok(['ItemId' => $itemId, 'Version' => $current + 1, 'ItemStatus' => $newStatus]);
    }

    /**
     * Move an item to $date. $time: null keeps the time, '' clears it, 'H:i'
     * sets it; $tz '' keeps the stored zone. Refused for locked items.
     * Recomputes the UTC columns and the event offset and drops the item's
     * due-reminder ledger rows, so the new date reminds again. → ItemId,
     * Version, Date.
     */
    public function move(int $itemId, string $date, ?string $time = null, string $tz = ''): array
    {
        [$row, $refusal] = $this->editable($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        if (in_array((string) $row['status'], self::LOCKED, true)) {
            return $this->fail('This item is done. Choose Edit anyway to change it.');
        }
        $date = trim($date);
        if (!$this->validDate($date)) {
            return $this->fail('Choose a date.');
        }
        $hasTime = (int) $row['has_time'] === 1;
        $planTime = substr((string) $row['plan_time'], 0, 5);
        if ($time !== null) {
            $time = trim($time);
            if ($time === '') {
                $hasTime = false;
                $planTime = '00:00';
            } elseif ($this->validTime($time)) {
                $hasTime = true;
                $planTime = $time;
            } else {
                return $this->fail('Choose a valid time.');
            }
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        $due = self::dueUtc($date, $hasTime, $planTime, trim($tz) !== '' ? trim($tz) : (string) $row['tz'], $this->defaultTime($k, $p));
        $set = [
            'plan_date' => $date,
            'has_time' => $hasTime ? 1 : 0,
            'plan_time' => $planTime . ':00',
            'tz' => $due['Tz'],
            'due_utc' => $due['DueUtc'],
            'overdue_utc' => $due['OverdueUtc'],
        ];
        if ((int) $row['event_calendardetail_id'] > 0 && $this->validDate((string) $row['anchor_date'])) {
            $set['anchor_offset_days'] = self::daysBetween((string) $row['anchor_date'], $date);
        }
        $from = $this->whenLabel($row);
        if (!$this->updateItem($itemId, $set)) {
            return $this->fail("The item couldn't be moved. Please try again.");
        }
        $this->reminder()->clearDue($itemId);
        $this->planLog('item', $itemId, 'move', [
            'title' => (string) $row['title'], 'from' => $from, 'to' => $this->whenLabel($set),
        ], $k, $p);
        return $this->ok(['ItemId' => $itemId, 'Version' => (int) $row['version'] + 1, 'Date' => $date]);
    }

    /**
     * Assign the item ($assigneeId 0 = nobody). The person needs a Marketing
     * role at the item's scope; a new assignee other than the actor gets the
     * 'assigned' bell notice. → ItemId, Version, AssigneeId.
     */
    public function assign(int $itemId, int $assigneeId): array
    {
        [$row, $refusal] = $this->editable($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($assigneeId < 0) {
            return $this->fail('Choose a person.');
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        $old = (int) $row['assignee_id'];
        if ($old === $assigneeId) {
            return $this->ok(['ItemId' => $itemId, 'Version' => (int) $row['version'], 'AssigneeId' => $assigneeId]);
        }
        if ($assigneeId > 0 && ($err = $this->assigneeError($assigneeId, $k, $p)) !== '') {
            return $this->fail($err);
        }
        if (!$this->updateItem($itemId, ['assignee_id' => $assigneeId])) {
            return $this->fail("The item couldn't be saved. Please try again.");
        }
        $this->planLog('item', $itemId, 'assign', ['title' => (string) $row['title'], 'from' => $old, 'to' => $assigneeId], $k, $p);
        if ($assigneeId > 0) {
            $this->reminder()->notifyAssigned($itemId, $assigneeId);
        }
        return $this->ok(['ItemId' => $itemId, 'Version' => (int) $row['version'] + 1, 'AssigneeId' => $assigneeId]);
    }

    /**
     * Copy an item in the same scope, $shiftDays later (7 = "Duplicate to
     * next week"): its content, active channels with their captions,
     * campaign, event link (offset recomputed), details, privacy and
     * ask-to-share. Not copied: status (back to Draft / To do), posted
     * states, attachments, Press Kit links, approval, assignee, adoption
     * source, series and template key. → ItemId, Version (1), ItemStatus.
     */
    public function duplicate(int $itemId, int $shiftDays = 0): array
    {
        [$row, $refusal] = $this->editable($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($shiftDays < -self::RANGE_MAX_DAYS || $shiftDays > self::RANGE_MAX_DAYS) {
            return $this->fail('Choose a shift of a year or less.');
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        $date = self::addDays((string) $row['plan_date'], $shiftDays);
        if (!$this->validDate($date)) {
            return $this->fail('Choose a date.');
        }
        $hasTime = (int) $row['has_time'] === 1;
        $defaultTime = $this->defaultTime($k, $p);
        $due = self::dueUtc($date, $hasTime, substr((string) $row['plan_time'], 0, 5), (string) $row['tz'], $defaultTime);
        $followup = self::NO_DATE;
        $followupUtc = self::NO_DATETIME;
        if ($this->validDate((string) $row['followup_date'])) {
            $followup = self::addDays((string) $row['followup_date'], $shiftDays);
            if ($this->validDate($followup)) {
                $followupUtc = self::dueUtc($followup, false, '', $due['Tz'], $defaultTime)['DueUtc'];
            } else {
                $followup = self::NO_DATE;
            }
        }
        $linked = (int) $row['event_calendardetail_id'] > 0 && $this->validDate((string) $row['anchor_date']);
        $now = gmdate('Y-m-d H:i:s');
        $cols = [
            'kingdom_id' => $k,
            'park_id' => $p,
            'type' => (string) $row['type'],
            'title' => (string) $row['title'],
            'status' => self::familyOf((string) $row['type']) === 'post' ? 'draft' : 'todo',
            'plan_date' => $date,
            'has_time' => $hasTime ? 1 : 0,
            'plan_time' => (string) $row['plan_time'],
            'tz' => $due['Tz'],
            'due_utc' => $due['DueUtc'],
            'overdue_utc' => $due['OverdueUtc'],
            'caption' => (string) $row['caption'],
            'notes' => (string) $row['notes'],
            'details' => self::copiedDetails((string) $row['details']),
            'image_elsewhere' => (int) $row['image_elsewhere'],
            'assignee_id' => 0,
            'imp_plan_campaign_id' => (int) $row['imp_plan_campaign_id'],
            'event_id' => $linked ? (int) $row['event_id'] : 0,
            'event_calendardetail_id' => $linked ? (int) $row['event_calendardetail_id'] : 0,
            'anchor_date' => $linked ? (string) $row['anchor_date'] : self::NO_DATE,
            'anchor_offset_days' => $linked ? self::daysBetween((string) $row['anchor_date'], $date) : 0,
            'anchor_name' => $linked ? (string) $row['anchor_name'] : '',
            'anchor_published' => $linked ? (int) $row['anchor_published'] : 0,
            'followup_date' => $followup,
            'followup_utc' => $followupUtc,
            'is_private' => (int) $row['is_private'],
            'ask_share' => (int) $row['ask_share'],
            'ask_share_note' => (string) $row['ask_share_note'],
            'version' => 1,
            'created_by' => $this->actor,
            'created_at' => $now,
            'updated_by' => $this->actor,
            'updated_at' => $now,
        ];
        $channels = [];
        $captions = [];
        foreach ($this->rows(
            'SELECT ic.imp_plan_channel_id, ic.caption_override
               FROM ' . DB_PREFIX . 'imp_plan_item_channel ic
               JOIN ' . DB_PREFIX . 'imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
              WHERE ic.imp_plan_item_id = :id AND c.active = 1 AND c.kingdom_id = :k AND c.park_id = :p
              ORDER BY ic.imp_plan_channel_id',
            ['id' => $itemId, 'k' => $k, 'p' => $p]
        ) as $c) {
            $cid = (int) $c['imp_plan_channel_id'];
            $channels[] = $cid;
            $captions[$cid] = (string) $c['caption_override'];
        }

        $this->db->BeginTrans();
        try {
            $id = $this->insertItem($cols);
            $ok = $id > 0 && $this->writeChannels($id, $channels, $captions, []);
            if ($ok) {
                $this->planLog('item', $id, 'create', ['title' => $cols['title'], 'type' => $cols['type'], 'duplicate_of' => $itemId], $k, $p);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The copy couldn't be saved. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanItem::duplicate: ' . $e->getMessage());
            return $this->fail("The copy couldn't be saved. Please try again.");
        }
        return $this->ok(['ItemId' => $id, 'Version' => 1, 'ItemStatus' => $cols['status']]);
    }

    /**
     * Delete an item: its creator or a manager of the scope. One
     * transaction removes the channel rows, Press Kit links, reminder ledger
     * rows, dismissals naming it as their source, attachment rows and photo
     * links, and the item; the attachment files are unlinked after the
     * commit. Series occurrence rows stay (a deleted occurrence is not made
     * again). The log row (with the title) outlives the item.
     */
    public function delete(int $itemId): array
    {
        // An ORK admin may clear what a park left behind while Marketing is off (ImpAccess::clearParkLeftovers).
        $row = $itemId > 0 && Ork3::$Lib->impaccess->isOrkAdmin($this->actor) ? $this->loadRow($itemId) : null;
        if ($row === null) {
            [$row, $refusal] = $this->editable($itemId);
            if ($refusal !== null) {
                return $refusal;
            }
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        if (!$this->canDelete($row)) {
            return $this->denied('Only the person who made this item or an officer can delete it.');
        }
        $px = DB_PREFIX;
        $assets = new ImpPlanAsset();
        $assets->setActor($this->actor);
        $keys = [];
        $this->db->BeginTrans();
        try {
            $locked = $this->row("SELECT imp_plan_item_id FROM {$px}imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE", ['id' => $itemId]);
            if ($locked === null) {
                $this->db->RollbackTrans();
                return $this->fail('That item could not be found.');
            }
            $bind = ['id' => $itemId];
            $gone = $assets->deleteForItem($itemId);
            $ok = (int) $gone['Status'] === 0
                && $this->exec("DELETE FROM {$px}imp_plan_item_channel WHERE imp_plan_item_id = :id", $bind)
                && $this->exec("DELETE FROM {$px}imp_plan_send WHERE imp_plan_item_id = :id", $bind)
                && $this->exec("DELETE FROM {$px}imp_plan_item_kit WHERE imp_plan_item_id = :id", $bind)
                && $this->exec("DELETE FROM {$px}imp_plan_notice WHERE imp_plan_item_id = :id", $bind)
                && $this->exec("DELETE FROM {$px}imp_plan_dismissal WHERE source_item_id = :id", $bind)
                && $this->exec("DELETE FROM {$px}imp_plan_item WHERE imp_plan_item_id = :id", $bind);
            if ($ok) {
                $keys = (array) ($gone['FileKeys'] ?? []);
                $this->planLog('item', $itemId, 'delete', ['title' => (string) $row['title'], 'type' => (string) $row['type']], $k, $p);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The item couldn't be deleted. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanItem::delete: ' . $e->getMessage());
            return $this->fail("The item couldn't be deleted. Please try again.");
        }
        if ($keys !== []) {
            $files = new ImpPlanFile();
            foreach ($keys as $key) {
                $left = $files->delete((string) $key);
                if ($left !== []) {
                    error_log('ImpPlanItem::delete: could not remove ' . implode(', ', $left));
                }
            }
        }
        return $this->ok(['ItemId' => $itemId]);
    }

    /**
     * Set ($campaignId > 0, a campaign of this scope) or clear (0) the
     * campaign on up to 200 items of [k,p]. Ids of other scopes, and private
     * items the actor can't open, are skipped. → Changed.
     *
     * @param list<int> $itemIds
     */
    public function bulkCampaign(int $k, int $p, array $itemIds, int $campaignId): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $ids = [];
        foreach ($itemIds as $v) {
            if (is_numeric($v) && (int) $v > 0) {
                $ids[(int) $v] = true;
            }
        }
        $ids = array_keys($ids);
        if (count($ids) > self::BULK_MAX) {
            return $this->fail('Choose up to ' . self::BULK_MAX . ' items.');
        }
        if ($campaignId < 0 || ($campaignId > 0 && !$this->campaignIn($campaignId, $k, $p))) {
            return $this->fail('Unknown campaign.');
        }
        if ($ids === []) {
            return $this->ok(['Changed' => 0]);
        }
        $rows = $this->rows(
            'SELECT imp_plan_item_id, title, is_private, created_by, assignee_id
               FROM ' . DB_PREFIX . 'imp_plan_item
              WHERE kingdom_id = :k AND park_id = :p AND imp_plan_campaign_id <> :c
                AND imp_plan_item_id IN (' . implode(',', $ids) . ')',
            ['k' => $k, 'p' => $p, 'c' => $campaignId]
        );
        $changed = 0;
        foreach ($rows as $r) {
            if (!$this->canSeeItem($r, $k, $p)) {
                continue;
            }
            $id = (int) $r['imp_plan_item_id'];
            if ($this->updateItem($id, ['imp_plan_campaign_id' => $campaignId])) {
                $changed++;
                $this->planLog('item', $id, 'update', ['title' => (string) $r['title'], 'fields' => ['CampaignId']], $k, $p);
            }
        }
        return $this->ok(['Changed' => $changed]);
    }

    // -----------------------------------------------------------------------
    // Officer sign-off (PL-S7) and hand-over (PL-S12)
    // -----------------------------------------------------------------------

    /**
     * A manager of the item's scope gives the OK: a Waiting for OK item
     * becomes Ready, with approved_by / approved_at and the old send-back
     * note cleared. Logs 'ok'. → ItemId, Version, ItemStatus.
     */
    public function approve(int $itemId): array
    {
        return $this->decideOk($itemId, true, '');
    }

    /**
     * A manager of the item's scope sends a Waiting for OK item back to
     * Draft with a note (required, at most 300 characters); the person who
     * asked for the OK gets the 'sent_back' bell notice. Logs 'sent_back'.
     * → ItemId, Version, ItemStatus.
     */
    public function sendBack(int $itemId, string $note): array
    {
        return $this->decideOk($itemId, false, $note);
    }

    /**
     * Need manage at [k,p]. Hand every open item of the scope assigned to
     * $fromId to $toId (0 = nobody: the items wait for an owner; else the
     * person needs a Marketing role there). A private item the actor can't
     * open is left alone, so handing over never opens one to a climbing
     * officer. $dryRun (the default) only counts. Applying logs 'assign' per
     * item and sends the new person one 'assigned_bulk' notice.
     * → Count, DryRun.
     */
    public function reassignAll(int $k, int $p, int $fromId, int $toId, bool $dryRun = true): array
    {
        $gate = $this->need($k, $p, ImpAccess::NEED_MANAGE);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        if ($fromId <= 0) {
            return $this->fail('Choose whose items to hand over.');
        }
        if ($toId < 0) {
            return $this->fail('Choose a person.');
        }
        if ($toId === $fromId) {
            return $this->fail('Choose someone else to take the items.');
        }
        if ($toId > 0 && ($err = $this->assigneeError($toId, $k, $p)) !== '') {
            return $this->fail($err);
        }
        $rows = array_values(array_filter(
            $this->openRowsOf($k, $p, $fromId),
            fn (array $r): bool => $this->canSeeItem($r, $k, $p)
        ));
        if ($dryRun || $rows === []) {
            return $this->ok(['Count' => count($rows), 'DryRun' => $dryRun]);
        }

        $this->db->BeginTrans();
        try {
            $ok = true;
            foreach ($rows as $r) {
                $id = (int) $r['imp_plan_item_id'];
                $ok = $this->exec(
                    'UPDATE ' . DB_PREFIX . 'imp_plan_item
                        SET assignee_id = :to, version = version + 1, updated_by = :u_by, updated_at = :u_at
                      WHERE imp_plan_item_id = :id AND assignee_id = :from',
                    ['to' => $toId, 'u_by' => $this->actor, 'u_at' => gmdate('Y-m-d H:i:s'), 'id' => $id, 'from' => $fromId]
                );
                if (!$ok) {
                    break;
                }
                $this->planLog('item', $id, 'assign', [
                    'title' => (string) $r['title'], 'from' => $fromId, 'to' => $toId, 'via' => 'handover',
                ], $k, $p);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The items couldn't be handed over. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanItem::reassignAll: ' . $e->getMessage());
            return $this->fail("The items couldn't be handed over. Please try again.");
        }
        $n = count($rows);
        if ($toId > 0 && $toId !== $this->actor) {
            $token = ImpAccess::scopeToken($k, $p);
            $this->reminder()->notifyOnce(
                0,
                'assigned_bulk:' . $token,
                (int) gmdate('Ymd'),
                $toId,
                "You're down for " . $n . ($n === 1 ? ' item' : ' items') . ' in ' . $this->scopeName($k, $p),
                ImpSuite::publicUrl('ImpPlan/index/' . $token . '&view=list&mine=1')
            );
        }
        return $this->ok(['Count' => $n, 'DryRun' => false]);
    }

    /**
     * Need view at [k,p] (PL-S1). The source must be an ask offered to [k,p]
     * (ask_share, not private, not Skipped, at an ancestor scope where IMP is
     * on) that [k,p] has not adopted yet. Makes a Draft (To do for a task
     * type) at [k,p] that links back: title, type, caption, date, time and
     * zone, details, and the event link when the occurrence is an anchor
     * visible from [k,p]; assigned to the actor; no channels, notes or campaign. Each
     * image the scope may use is copied (ImpPlanAsset::copyToItem); the rest
     * are counted in SkippedAssets. Logs adopt. → ItemId, SkippedAssets,
     * ItemStatus.
     */
    public function adopt(int $sourceItemId, int $k, int $p): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $src = $sourceItemId > 0 ? $this->loadRow($sourceItemId) : null;
        if ($src === null || !$this->isAskFor($src, $k, $p) || (string) $src['status'] === 'skipped') {
            return $this->fail('That ask could not be found.');
        }
        $type = (string) $src['type'];
        $date = (string) $src['plan_date'];
        $hasTime = (int) $src['has_time'] === 1;
        $due = self::dueUtc($date, $hasTime, substr((string) $src['plan_time'], 0, 5), (string) $src['tz'], $this->defaultTime($k, $p));
        $event = (int) $src['event_calendardetail_id'] > 0
            ? $this->anchor()->visibleEvent((int) $src['event_calendardetail_id'], $k, $p)
            : null;
        $anchorDate = $event !== null ? substr((string) $event['Start'], 0, 10) : self::NO_DATE;
        $now = gmdate('Y-m-d H:i:s');
        $cols = [
            'kingdom_id' => $k,
            'park_id' => $p,
            'type' => $type,
            'title' => (string) $src['title'],
            'status' => self::familyOf($type) === 'post' ? 'draft' : 'todo',
            'plan_date' => $date,
            'has_time' => $hasTime ? 1 : 0,
            'plan_time' => (string) $src['plan_time'],
            'tz' => $due['Tz'],
            'due_utc' => $due['DueUtc'],
            'overdue_utc' => $due['OverdueUtc'],
            'caption' => (string) $src['caption'],
            'notes' => '',
            'details' => (string) $src['details'],
            'event_id' => $event !== null ? (int) $event['EventId'] : 0,
            'event_calendardetail_id' => $event !== null ? (int) $src['event_calendardetail_id'] : 0,
            'anchor_date' => $anchorDate,
            'anchor_offset_days' => $event !== null && $this->validDate($anchorDate) ? self::daysBetween($anchorDate, $date) : 0,
            'anchor_name' => $event !== null ? $this->clip((string) $event['Name'], self::ANCHOR_NAME_MAX) : '',
            'anchor_published' => $event !== null && empty($event['Draft']) ? 1 : 0,
            'source_item_id' => $sourceItemId,
            'assignee_id' => $this->ownerHere($k, $p),
            'version' => 1,
            'created_by' => $this->actor,
            'created_at' => $now,
            'updated_by' => $this->actor,
            'updated_at' => $now,
        ];
        $this->db->BeginTrans();
        try {
            // The ask's row is locked before the look for an earlier copy, so
            // two people adding it at once can't both pass.
            $px = DB_PREFIX;
            $locked = $this->row("SELECT imp_plan_item_id FROM {$px}imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE", ['id' => $sourceItemId]);
            if ($locked === null) {
                $this->db->RollbackTrans();
                return $this->fail('That ask could not be found.');
            }
            if ($this->row(
                "SELECT 1 AS hit FROM {$px}imp_plan_item WHERE kingdom_id = :k AND park_id = :p AND source_item_id = :s LIMIT 1",
                ['k' => $k, 'p' => $p, 's' => $sourceItemId]
            ) !== null) {
                $this->db->RollbackTrans();
                return $this->fail('This is already on your plan.');
            }
            $id = $this->insertItem($cols);
            if ($id > 0) {
                $this->planLog('item', $id, 'adopt', ['title' => $cols['title'], 'source_item_id' => $sourceItemId], $k, $p);
            }
            if ($id <= 0 || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The item couldn't be added. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanItem::adopt: ' . $e->getMessage());
            return $this->fail("The item couldn't be added. Please try again.");
        }
        // Images: each copied as the new item's own file, when [k,p] may use it.
        $assets = new ImpPlanAsset();
        $assets->setActor($this->actor);
        $skipped = 0;
        foreach ($assets->forItem($sourceItemId) as $a) {
            if ($a['Kind'] !== 'image') {
                continue;
            }
            if (!$assets->copyToItem((int) $a['AssetId'], $id, $k, $p)) {
                $skipped++;
            }
        }
        return $this->ok(['ItemId' => $id, 'SkippedAssets' => $skipped, 'ItemStatus' => $cols['status']]);
    }

    /**
     * Need view at [k,p] (PL-S1): "no thanks" to an ask offered to [k,p], for
     * the whole scope. Saying it twice is harmless. Status 1 when the item is
     * not an ask offered to [k,p].
     */
    public function dismissAsk(int $sourceItemId, int $k, int $p): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $src = $sourceItemId > 0 ? $this->loadRow($sourceItemId) : null;
        if ($src === null || !$this->isAskFor($src, $k, $p)) {
            return $this->fail('That ask could not be found.');
        }
        $ok = $this->exec(
            'INSERT IGNORE INTO ' . DB_PREFIX . 'imp_plan_dismissal (kingdom_id, park_id, source_item_id, dismissed_by, dismissed_at)
             VALUES (:k, :p, :s, :by, :at)',
            ['k' => $k, 'p' => $p, 's' => $sourceItemId, 'by' => $this->actor, 'at' => gmdate('Y-m-d H:i:s')]
        );
        return $ok ? $this->ok() : $this->fail("That couldn't be saved. Please try again.");
    }

    /** approve ($ok) or sendBack (!$ok, with $note): the shared checks and the write. */
    private function decideOk(int $itemId, bool $ok, string $note): array
    {
        [$row, $refusal] = $this->editable($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        if (!$this->isManagerHere($k, $p)) {
            return $this->denied('Only an officer can give the OK.');
        }
        $note = $this->clip($note, 300);
        if (!$ok && $note === '') {
            return $this->fail('Say what needs changing.');
        }
        $to = $ok ? 'ready' : 'draft';
        $this->db->BeginTrans();
        try {
            $row = $this->row(
                'SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE',
                ['id' => $itemId]
            );
            if ($row === null || (string) $row['status'] !== 'awaiting_ok') {
                $this->db->RollbackTrans();
                return $this->fail($row === null ? 'That item could not be found.' : 'This item is not waiting for an OK.');
            }
            $extra = $ok
                ? ['approved_by' => $this->actor, 'approved_at' => gmdate('Y-m-d H:i:s'), 'sendback_note' => '']
                : ['sendback_note' => $note];
            $written = $this->writeStatus($itemId, 'awaiting_ok', $to, $extra);
            if ($written) {
                $detail = ['title' => (string) $row['title']] + ($ok ? [] : ['note' => $note]);
                $this->planLog('item', $itemId, $ok ? 'ok' : 'sent_back', $detail, $k, $p);
            }
            if (!$written || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The item couldn't be saved. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanItem::' . ($ok ? 'approve' : 'sendBack') . ': ' . $e->getMessage());
            return $this->fail("The item couldn't be saved. Please try again.");
        }
        $version = (int) $row['version'] + 1;
        $asker = (int) $row['ok_requested_by'];
        if (!$ok && $asker > 0 && $asker !== $this->actor && Ork3::$Lib->impaccess->roleFor($asker, $k, $p) !== null) {
            $this->reminder()->notifyOnce(
                $itemId,
                'sent_back',
                $version,
                $asker,
                mb_substr('Sent back: ' . (string) $row['title'] . ' — ' . $note, 0, 400),
                ImpSuite::publicUrl('ImpPlan/item/' . ImpAccess::scopeToken($k, $p) . '&id=' . $itemId)
            );
        }
        return $this->ok(['ItemId' => $itemId, 'Version' => $version, 'ItemStatus' => $to]);
    }

    /** @return list<array<string, mixed>> open item rows of [k,p] assigned to $uid */
    private function openRowsOf(int $k, int $p, int $uid): array
    {
        return $this->rows(
            'SELECT imp_plan_item_id, title, is_private, created_by, assignee_id
               FROM ' . DB_PREFIX . "imp_plan_item
              WHERE kingdom_id = :k AND park_id = :p AND assignee_id = :uid
                AND status IN ('" . implode("', '", self::OPEN) . "')
              ORDER BY imp_plan_item_id",
            ['k' => $k, 'p' => $p, 'uid' => $uid]
        );
    }

    // -----------------------------------------------------------------------
    // Status (planner-design §4.1; Posted is set only by a person)
    // -----------------------------------------------------------------------

    /**
     * Move an item to $status (§4.1 rules 1–6, 8): the status must belong to
     * the item's family; leaving Posted / Done needs $unlock ("Edit
     * anyway"); Ready needs readyProblems() empty (social); Scheduled only
     * from Ready; Waiting for OK is never set by a caller. Posted on an item
     * with channels marks every pending channel posted by the actor. Into a
     * closed status stamps closed_at, out of one clears it. $via names the
     * surface for the log (item | chip | list | kit | hub). Officer sign-off
     * (rule 3's second half): when the scope needs an OK and the actor is not
     * a manager there, Ready is stored as Waiting for OK with ok_requested_by
     * = the actor (and any old send-back note cleared); asking again changes
     * nothing, Scheduled from Waiting for OK is refused, and so is Posted
     * from anything that never got the OK (Draft, Waiting, Skipped). A manager's
     * Ready on a waiting item is the OK (approved_by / approved_at).
     * → ItemId, Version, ItemStatus, AwaitingOk.
     */
    public function setStatus(int $itemId, string $status, bool $unlock = false, string $via = 'item'): array
    {
        [$row, $refusal] = $this->editable($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        $status = trim($status);
        $via = self::via($via);
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];

        $this->db->BeginTrans();
        try {
            $row = $this->row(
                'SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE',
                ['id' => $itemId]
            );
            if ($row === null) {
                $this->db->RollbackTrans();
                return $this->fail('That item could not be found.');
            }
            $from = (string) $row['status'];
            $type = (string) $row['type'];
            $family = self::familyOf($type);
            $error = $this->transitionError($row, $from, $status, $family, $unlock);
            $gated = $family === 'post' && !$this->isManagerHere($k, $p) && $this->needsOk($k, $p);
            if ($gated && $from === 'awaiting_ok' && $status === 'scheduled') {
                $error = 'Only an officer can skip the OK.';
            }
            if ($gated && $status === 'posted' && !in_array($from, self::OK_GIVEN, true)) {
                $error = self::NEEDS_OK_FIRST;
            }
            if ($error !== null) {
                $this->db->RollbackTrans();
                return $this->fail($error);
            }
            // Rule 3, second half: a member's Ready waits for an officer's OK.
            // An item already Ready or Scheduled was OK'd (or got there before sign-off began).
            if ($status === 'ready' && $gated && !in_array($from, ['ready', 'scheduled'], true)) {
                $status = 'awaiting_ok';
            }
            if ($status === $from) {
                $this->db->RollbackTrans();
                return $this->ok(['ItemId' => $itemId, 'Version' => (int) $row['version'], 'ItemStatus' => $from, 'AwaitingOk' => $from === 'awaiting_ok']);
            }
            $extra = [];
            if ($status === 'awaiting_ok') {
                $extra = ['ok_requested_by' => $this->actor, 'sendback_note' => ''];
            } elseif ($status === 'ready' && $from === 'awaiting_ok') {
                $extra = ['approved_by' => $this->actor, 'approved_at' => gmdate('Y-m-d H:i:s')];
            }
            $ok = $this->writeStatus($itemId, $from, $status, $extra);
            if ($ok && $status === 'posted') {
                // Rule 5: the person who says it went out posted every channel still pending.
                $ok = $this->exec(
                    'UPDATE ' . DB_PREFIX . "imp_plan_item_channel
                        SET state = 'posted', posted_by = :actor, posted_at = UTC_TIMESTAMP(), post_url = ''
                      WHERE imp_plan_item_id = :id AND state = 'pending'",
                    ['id' => $itemId, 'actor' => $this->actor]
                );
            }
            if ($ok) {
                $this->planLog('item', $itemId, 'status', ['title' => (string) $row['title'], 'from' => $from, 'to' => $status, 'via' => $via], $k, $p);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The status couldn't be saved. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanItem::setStatus: ' . $e->getMessage());
            return $this->fail("The status couldn't be saved. Please try again.");
        }
        return $this->ok(['ItemId' => $itemId, 'Version' => (int) $row['version'] + 1, 'ItemStatus' => $status, 'AwaitingOk' => $status === 'awaiting_ok']);
    }

    /**
     * Mark one channel of the item: $state posted (posted_by = the actor,
     * posted_at = now, post_url = an http(s) $url or ''), skipped, or pending
     * (undo). Allowed from any open status, Draft included (Ruling C1) unless
     * an officer's OK is needed and this post has not had it, and
     * on a Skipped item; a Posted / Done item takes only pending, which
     * reopens it. Then rule 7: when no channel is pending, one posted closes
     * the item as Posted (Done for other work), all skipped as Skipped; undoing
     * a channel (posted/skipped back to pending) on a closed item reopens it to
     * Ready when it passes rule 3, else Draft (In progress for other work).
     * Any other mark leaves a closed item closed, and a mark that leaves the
     * channel's state as it was (a link added to a posted channel) leaves the
     * item's status alone. Every channel change bumps the version. → ItemId, Version, ItemStatus, ChannelState.
     */
    public function markChannel(int $itemId, int $channelId, string $state, string $url = '', string $via = 'item'): array
    {
        [$row, $refusal] = $this->editable($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        $state = trim($state);
        if (!in_array($state, ['posted', 'skipped', 'pending'], true)) {
            return $this->fail('Choose posted, skipped or not yet.');
        }
        $via = self::via($via);
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        $px = DB_PREFIX;

        $this->db->BeginTrans();
        try {
            $row = $this->row("SELECT * FROM {$px}imp_plan_item WHERE imp_plan_item_id = :id FOR UPDATE", ['id' => $itemId]);
            if ($row === null) {
                $this->db->RollbackTrans();
                return $this->fail('That item could not be found.');
            }
            $from = (string) $row['status'];
            $family = self::familyOf((string) $row['type']);
            if (in_array($from, self::LOCKED, true) && $state !== 'pending') {
                $this->db->RollbackTrans();
                return $this->fail('This item is done. Choose Edit anyway to change it.');
            }
            $ch = $this->row(
                "SELECT ic.state, ic.post_url, c.name
                   FROM {$px}imp_plan_item_channel ic
                   JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
                  WHERE ic.imp_plan_item_id = :id AND ic.imp_plan_channel_id = :c",
                ['id' => $itemId, 'c' => $channelId]
            );
            if ($ch === null) {
                $this->db->RollbackTrans();
                return $this->fail('That channel is not on this item.');
            }
            $was = (string) $ch['state'];
            $gated = $family === 'post' && !$this->isManagerHere($k, $p) && $this->needsOk($k, $p);
            if ($gated && $state === 'posted' && $was !== 'posted' && !in_array($from, self::OK_GIVEN, true)) {
                $this->db->RollbackTrans();
                return $this->fail(self::NEEDS_OK_FIRST);
            }
            $link = $this->httpUrl($url, 500);
            $bind = ['id' => $itemId, 'c' => $channelId];
            if ($state === 'posted' && $was === 'posted') {
                // Already posted: keep who and when; a new link may be added.
                $ok = $link === '' || $this->exec(
                    "UPDATE {$px}imp_plan_item_channel SET post_url = :u WHERE imp_plan_item_id = :id AND imp_plan_channel_id = :c",
                    $bind + ['u' => $link]
                );
            } elseif ($state === 'posted') {
                $ok = $this->exec(
                    "UPDATE {$px}imp_plan_item_channel
                        SET state = 'posted', posted_by = :actor, posted_at = UTC_TIMESTAMP(), post_url = :u
                      WHERE imp_plan_item_id = :id AND imp_plan_channel_id = :c",
                    $bind + ['actor' => $this->actor, 'u' => $link]
                );
            } else {
                $ok = $this->exec(
                    "UPDATE {$px}imp_plan_item_channel
                        SET state = :s, posted_by = 0, posted_at = NULL, post_url = ''
                      WHERE imp_plan_item_id = :id AND imp_plan_channel_id = :c",
                    $bind + ['s' => $state]
                );
            }

            // Rule 7: the channels decide the item — only when this channel's state
            // changed, so a link added to a posted channel can't re-close a reopened item.
            $to = $from;
            if ($ok && $state !== $was) {
                $states = array_values($this->channelStates($itemId));
                if (!in_array('pending', $states, true)) {
                    if (in_array('posted', $states, true)) {
                        $to = $family === 'post' ? 'posted' : 'done';
                    } elseif ($states !== []) {
                        $to = 'skipped';
                    }
                } elseif ($state === 'pending' && $was !== 'pending' && in_array($from, self::CLOSED, true)) {
                    // Only an undo reopens a closed item; a post goes back to Ready
                    // only when it still passes rule 3, else to Draft.
                    if ($family !== 'post') {
                        $to = 'in_progress';
                    } else {
                        // Undoing a skip is not an OK: with sign-off on, only a post that went out returns to Ready.
                        $okd = !$gated || $from === 'posted';
                        $to = $okd && $this->readyProblemsOf($row) === [] ? 'ready' : 'draft';
                    }
                }
            }
            // A changed channel bumps the version even when the item's status stays,
            // so a card open elsewhere sees it is stale.
            $channelChanged = $state !== $was
                || ($state === 'posted' && $link !== '' && $link !== (string) $ch['post_url']);
            if ($ok && $state !== $was) {
                $action = ['posted' => 'channel_posted', 'skipped' => 'channel_skipped', 'pending' => 'channel_reset'][$state];
                $this->planLog('item', $itemId, $action, [
                    'title' => (string) $row['title'], 'channel' => (string) $ch['name'], 'channel_id' => $channelId, 'via' => $via,
                ], $k, $p);
            }
            if ($ok && $to !== $from) {
                $ok = $this->writeStatus($itemId, $from, $to);
                if ($ok) {
                    $this->planLog('item', $itemId, 'status', ['title' => (string) $row['title'], 'from' => $from, 'to' => $to, 'via' => $via], $k, $p);
                }
            } elseif ($ok && $channelChanged) {
                $ok = $this->exec(
                    "UPDATE {$px}imp_plan_item
                        SET version = version + 1, updated_by = :u_by, updated_at = :u_at
                      WHERE imp_plan_item_id = :id",
                    ['u_by' => $this->actor, 'u_at' => gmdate('Y-m-d H:i:s'), 'id' => $itemId]
                );
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The channel couldn't be marked. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanItem::markChannel: ' . $e->getMessage());
            return $this->fail("The channel couldn't be marked. Please try again.");
        }
        $version = (int) $row['version'] + ($to !== $from || $channelChanged ? 1 : 0);
        return $this->ok(['ItemId' => $itemId, 'Version' => $version, 'ItemStatus' => $to, 'ChannelState' => $state]);
    }

    /**
     * What Send delivers for one channel of a post, as saved at $version, when
     * the actor could mark that channel posted: the item is open and theirs to
     * edit, the channel is still pending, and an officer's OK was given where
     * one is needed. The image is the one the post-now kit offers (kitImage in
     * imp-plan-item.js): the channel's usual size, else the first usable one.
     * → ItemId, ChannelId, KingdomId, ParkId, Title, Caption, Date, Time, Tz,
     * ChannelName, Platform, Link, Image (an asset row | null), ImageProblem
     * (why the image can't go; '' = nothing wrong).
     */
    public function outgoing(int $itemId, int $channelId, int $version): array
    {
        [$row, $refusal] = $this->editable($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        $status = (string) $row['status'];
        if ((string) $row['type'] !== 'social') {
            return $this->fail('Only a social post can be sent.');
        }
        if (in_array($status, self::CLOSED, true)) {
            return $this->fail('This item is done. Reopen it to send it.');
        }
        if ((int) $row['version'] !== $version) {
            return $this->fail('This item changed since you opened it. Reload the page and check it before you send it.');
        }
        if (!in_array($status, self::OK_GIVEN, true) && !$this->isManagerHere($k, $p) && $this->needsOk($k, $p)) {
            return $this->fail(self::NEEDS_OK_FIRST);
        }
        $px = DB_PREFIX;
        $ch = $this->row(
            "SELECT ic.state, ic.caption_override, c.name, c.platform, c.link, c.default_size, c.active
               FROM {$px}imp_plan_item_channel ic
               JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
              WHERE ic.imp_plan_item_id = :id AND ic.imp_plan_channel_id = :c",
            ['id' => $itemId, 'c' => $channelId]
        );
        if ($ch === null) {
            return $this->fail('That channel is not on this item.');
        }
        if ((string) $ch['state'] !== 'pending') {
            return $this->fail('This post is already marked ' . $ch['state'] . ' on ' . $ch['name'] . '.');
        }
        if ((int) $ch['active'] !== 1) {
            return $this->fail($ch['name'] . ' is archived. An officer can bring it back.');
        }
        $images = array_values(array_filter((new ImpPlanAsset())->forItem($itemId), static fn (array $a): bool => $a['Kind'] === 'image'));
        $usable = array_values(array_filter($images, static fn (array $a): bool => !$a['Blocked']));
        $sized = array_values(array_filter($usable, static fn (array $a): bool => $a['SizeKey'] !== '' && $a['SizeKey'] === (string) $ch['default_size']));
        $image = $sized[0] ?? $usable[0] ?? null;
        $problem = '';
        if ($image === null) {
            if ($images !== []) {
                $problem = 'The photo in this image was taken down. Make a new image.';
            } elseif ((int) $row['image_elsewhere'] === 1) {
                $problem = "This post's image is somewhere else, so the ORK can't send it. Attach the image, or post it yourself.";
            } elseif (!empty(ImpPlanChannel::PLATFORMS[(string) $ch['platform']]['needs_image'])) {
                $problem = $ch['name'] . ' needs an image. Make one first.';
            }
        }
        $own = (string) $ch['caption_override'];
        return $this->ok([
            'ItemId' => $itemId,
            'ChannelId' => $channelId,
            'KingdomId' => $k,
            'ParkId' => $p,
            'Title' => (string) $row['title'],
            'Caption' => trim($own) !== '' ? $own : (string) $row['caption'],
            'Date' => (string) $row['plan_date'],
            'Time' => (int) $row['has_time'] === 1 ? substr((string) $row['plan_time'], 0, 5) : '',
            'Tz' => (string) $row['tz'],
            'ChannelName' => (string) $ch['name'],
            'Platform' => (string) $ch['platform'],
            'Link' => ImpPlanChannel::openUrl((string) $ch['platform'], (string) $ch['link']),
            'Image' => $image,
            'ImageProblem' => $problem,
        ]);
    }

    /** The label of a status key (§4.1); '' for an unknown key. */
    public static function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? '';
    }

    /** Why $from -> $to is refused for the row (rules 1–4, 6); null when allowed. */
    private function transitionError(array $row, string $from, string $to, string $family, bool $unlock): ?string
    {
        $allowed = $family === 'post' ? self::POST_STATUSES : self::TASK_STATUSES;
        if (!in_array($to, $allowed, true)) {
            return $family === 'post' ? 'Choose a status for a post.' : 'Choose a status for this kind of work.';
        }
        if ($to === $from) {
            return null;
        }
        if ($to === 'awaiting_ok') {
            return 'Choose Ready; an officer gives the OK.';
        }
        if (in_array($from, self::LOCKED, true) && !$unlock) {
            return 'This item is done. Choose Edit anyway to change it.';
        }
        if ($to === 'ready' && (string) $row['type'] === 'social') {
            $problems = $this->readyProblemsOf($row);
            if ($problems !== []) {
                return $problems[0];
            }
        }
        if ($to === 'scheduled' && $from !== 'ready') {
            return 'Mark it Ready first.';
        }
        return null;
    }

    /**
     * The item's attachments changed (ImpPlanAsset, inside its transaction,
     * with $row the item as locked there). A post already Ready, Scheduled or
     * Waiting for OK drops to Draft when it no longer has what it needs, and,
     * as for a caption edit (ruling G04), a member's change to an OK'd post
     * asks an officer for the OK again. False: the write failed, roll back.
     */
    public function assetsChanged(array $row): bool
    {
        $from = (string) $row['status'];
        if ((string) $row['type'] !== 'social' || !in_array($from, self::READY_FAMILY, true)) {
            return true;
        }
        $itemId = (int) $row['imp_plan_item_id'];
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        if ($this->readyProblemsOf($row) !== []) {
            $to = 'draft';
            $cols = ['status' => $to];
        } elseif ($from !== 'awaiting_ok' && !$this->isManagerHere($k, $p) && $this->needsOk($k, $p)) {
            $to = 'awaiting_ok';
            $cols = ['status' => $to, 'ok_requested_by' => $this->actor, 'approved_by' => 0, 'sendback_note' => ''];
        } else {
            return true;
        }
        if (!$this->updateItem($itemId, $cols) || ($to === 'awaiting_ok' && !$this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_plan_item SET approved_at = NULL WHERE imp_plan_item_id = :id',
            ['id' => $itemId]
        ))) {
            return false;
        }
        $this->planLog('item', $itemId, 'status', [
            'title' => (string) $row['title'], 'from' => $from, 'to' => $to, 'via' => 'item', 'reason' => 'edited',
        ], $k, $p);
        return true;
    }

    /** Rule 3's problems for an item row (readyProblems over its stored fields). */
    private function readyProblemsOf(array $row): array
    {
        $itemId = (int) $row['imp_plan_item_id'];
        return self::readyProblems(
            (string) $row['caption'],
            $this->platformsOf(array_keys($this->channelStates($itemId))),
            $this->usableImages($itemId),
            (int) $row['image_elsewhere'] === 1
        );
    }

    /**
     * Write $to over $from, bump the version; closed_at follows rule 8: any
     * change into a closed status stamps it (closed to another closed status
     * too, so it records the latest close), out of one clears it.
     */
    private function writeStatus(int $itemId, string $from, string $to, array $extra = []): bool
    {
        $wasClosed = in_array($from, self::CLOSED, true);
        $isClosed = in_array($to, self::CLOSED, true);
        $closed = '';
        if ($isClosed && $to !== $from) {
            $closed = ', closed_at = UTC_TIMESTAMP()';
        } elseif (!$isClosed && $wasClosed) {
            $closed = ', closed_at = NULL';
        }
        $bind = ['s' => $to, 'u_by' => $this->actor, 'u_at' => gmdate('Y-m-d H:i:s'), 'id' => $itemId];
        // $extra: fixed column names from this class only (sign-off columns).
        foreach ($extra as $col => $val) {
            if (preg_match('/^[a-z_]+$/', (string) $col) !== 1) {
                return false;
            }
            $closed .= ', ' . $col . ' = :x_' . $col;
            $bind['x_' . $col] = $val;
        }
        return $this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_plan_item
                SET status = :s, version = version + 1, updated_by = :u_by, updated_at = :u_at' . $closed . '
              WHERE imp_plan_item_id = :id',
            $bind
        );
    }

    /** The scope's settings ask for an officer's OK before Ready (needs_ok = 1). */
    private function needsOk(int $k, int $p): bool
    {
        $r = $this->row(
            'SELECT needs_ok FROM ' . DB_PREFIX . 'imp_plan_setting WHERE kingdom_id = :k AND park_id = :p',
            ['k' => $k, 'p' => $p]
        );
        return $r !== null && (int) $r['needs_ok'] === 1;
    }

    /** The log's surface name: item | chip | list | kit | hub | send; anything else is item. */
    private static function via(string $via): string
    {
        $via = trim($via);
        return in_array($via, ['item', 'chip', 'list', 'kit', 'hub', 'send'], true) ? $via : 'item';
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /**
     * One item for the card. → Item (planner-design §5.3 shape), Access,
     * CanDelete. Access is 'edit' (a role at the item's scope, climbed
     * officer authority included) or 'read' (a role at an ancestor scope
     * where IMP is on, the item's own scope on too and the item not private:
     * the roll-up) or 'suggestion' (an ask to share, PL-S1: the item asks to
     * be shared, is not private, and the actor has a role at a descendant
     * scope). A reader gets Notes '' and CanDelete false. An editor of an
     * ask gets ShareStats. Unknown item = Status 1; anyone else = Status 3.
     */
    public function get(int $itemId): array
    {
        $row = $itemId > 0 ? $this->loadRow($itemId) : null;
        if ($row === null) {
            return $this->fail('That item could not be found.');
        }
        $access = $this->accessOf($row, $this->actor);
        if ($access === '' && $this->readsThroughRollup($row, $this->actor)) {
            $access = 'read';
        }
        if ($access === '' && $this->suggestsTo($row, $this->actor)) {
            $access = 'suggestion';
        }
        if ($access === '') {
            $gate = $this->need((int) $row['kingdom_id'], (int) $row['park_id']);
            return (int) $gate['Status'] !== 0 ? $gate : $this->denied('This item is private to its team.');
        }
        $item = $this->shapeItem($row);
        if ($access !== 'edit') {
            $item['Notes'] = '';
        } elseif ((int) $row['ask_share'] === 1 && (int) $row['park_id'] === 0) {
            $item['ShareStats'] = $this->shareStatsOf($row);
        }
        return $this->ok([
            'Item' => $item,
            'Access' => $access,
            'CanDelete' => $access === 'edit' && $this->canDelete($row),
        ]);
    }

    /**
     * $uid's access to the item: 'edit' with a Marketing role at the item's
     * scope (climbed officer authority counts) where IMP is on, except that a
     * private item opens only for its exact-scope team, creator and assignee
     * (Ruling A11); 'read' through the roll-up and 'suggestion' for an ask
     * to share (see get()); '' otherwise.
     */
    public function accessFor(int $itemId, int $uid): string
    {
        $row = $itemId > 0 ? $this->loadRow($itemId) : null;
        if ($row === null || $uid <= 0) {
            return '';
        }
        $access = $this->accessOf($row, $uid);
        if ($access === '' && $this->readsThroughRollup($row, $uid)) {
            $access = 'read';
        }
        if ($access === '' && $this->suggestsTo($row, $uid)) {
            $access = 'suggestion';
        }
        return $access;
    }

    /**
     * Need view at [k,p]. The asks to share offered to [k,p] (PL-S1): items
     * of its ancestor scopes (not its own) where IMP is on, with ask_share
     * set, not private, not Skipped, dated in [$from, $to] (a year or less),
     * that [k,p] has neither dismissed nor adopted. Soonest first, at most
     * 200. → Asks [{SourceItemId, FromToken, FromName, Title, Date, Note,
     * HasImage}].
     */
    public function asks(int $k, int $p, string $from, string $to): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        if (!$this->validDate($from) || !$this->validDate($to) || $to < $from) {
            return $this->fail('Choose a valid date range.');
        }
        if (self::daysBetween($from, $to) > self::RANGE_MAX_DAYS) {
            return $this->fail('Choose a range of a year or less.');
        }
        $access = Ork3::$Lib->impaccess;
        $scopes = [];
        $bind = ['f' => $from, 't' => $to, 'dk' => $k, 'dp' => $p, 'ck' => $k, 'cp' => $p];
        foreach (array_slice($access->ancestors($k, $p), 1) as $n => [$ak, $ap]) {
            if (!$access->isEnabled((int) $ak, (int) $ap)) {
                continue;
            }
            $scopes[] = "(i.kingdom_id = :ak{$n} AND i.park_id = :ap{$n})";
            $bind['ak' . $n] = (int) $ak;
            $bind['ap' . $n] = (int) $ap;
        }
        if ($scopes === []) {
            return $this->ok(['Asks' => []]);
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT i.imp_plan_item_id, i.kingdom_id, i.park_id, i.title, i.plan_date, i.ask_share_note
               FROM {$px}imp_plan_item i
              WHERE (" . implode(' OR ', $scopes) . ")
                AND i.ask_share = 1 AND i.is_private = 0 AND i.status <> 'skipped'
                AND i.plan_date BETWEEN :f AND :t
                AND NOT EXISTS (SELECT 1 FROM {$px}imp_plan_dismissal d
                                 WHERE d.kingdom_id = :dk AND d.park_id = :dp AND d.source_item_id = i.imp_plan_item_id)
                AND NOT EXISTS (SELECT 1 FROM {$px}imp_plan_item c
                                 WHERE c.kingdom_id = :ck AND c.park_id = :cp AND c.source_item_id = i.imp_plan_item_id)
              ORDER BY i.plan_date, i.has_time, i.plan_time, i.imp_plan_item_id
              LIMIT " . self::ASKS_MAX,
            $bind
        );
        $names = [];
        $out = [];
        foreach ($rows as $r) {
            $rk = (int) $r['kingdom_id'];
            $rp = (int) $r['park_id'];
            $token = ImpAccess::scopeToken($rk, $rp);
            $names[$token] ??= $this->scopeName($rk, $rp);
            $out[] = [
                'SourceItemId' => (int) $r['imp_plan_item_id'],
                'FromToken' => $token,
                'FromName' => $names[$token],
                'Title' => (string) $r['title'],
                'Date' => (string) $r['plan_date'],
                'Note' => (string) $r['ask_share_note'],
                'HasImage' => $this->usableImages((int) $r['imp_plan_item_id']) > 0,
            ];
        }
        return $this->ok(['Asks' => $out]);
    }

    /**
     * Need view. The scope's items dated in [$from, $to] (at most 62 days),
     * soonest first, as chips; a private item the actor can't open is the
     * reduced chip {Private, Date, Token, ScopeName}. $opt: now (UTC
     * override); rollup — 'none' (default), true or 'children', 'all'.
     * With roll-up, Rollup holds the child scopes' items in the same range
     * as read-only chips, each with its own Token and ScopeName: a kingdom
     * or principality rolls up its parks, its principalities and their
     * parks; Amtgard rolls up every kingdom and principality ('all' adds
     * their parks). Parks ignore roll-up; only scopes where IMP is on are
     * included. → Items, Rollup, Truncated (either list over 600).
     */
    public function calendar(int $k, int $p, string $from, string $to, array $opt = []): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        if (!$this->validDate($from) || !$this->validDate($to) || $to < $from) {
            return $this->fail('Choose a valid date range.');
        }
        if (self::daysBetween($from, $to) > self::CALENDAR_MAX_DAYS) {
            return $this->fail('Choose a range of ' . self::CALENDAR_MAX_DAYS . ' days or less.');
        }
        $now = $this->nowUtc(isset($opt['now']) && is_string($opt['now']) ? $opt['now'] : null);
        $rows = $this->rows(
            'SELECT * FROM ' . DB_PREFIX . 'imp_plan_item
              WHERE kingdom_id = :k AND park_id = :p AND plan_date BETWEEN :f AND :t
              ORDER BY plan_date, has_time, plan_time, imp_plan_item_id
              LIMIT ' . (self::CALENDAR_MAX + 1),
            ['k' => $k, 'p' => $p, 'f' => $from, 't' => $to]
        );
        $truncated = count($rows) > self::CALENDAR_MAX;
        $rows = array_slice($rows, 0, self::CALENDAR_MAX);
        $mode = $opt['rollup'] ?? 'none';
        $mode = $mode === true ? 'children' : (is_string($mode) && in_array($mode, ['children', 'all'], true) ? $mode : 'none');
        $rollup = [];
        if ($mode !== 'none' && $p === 0) {
            [$rollup, $cut] = $this->rollupChips($k, $mode, $from, $to, $now);
            $truncated = $truncated || $cut;
        }
        return $this->ok([
            'Items' => $this->chips($rows, $k, $p, $now),
            'Rollup' => $rollup,
            'Truncated' => $truncated,
        ]);
    }

    /** Need view. Has [k,p] ever planned anything (any date, any status)? → Any. */
    public function anyItems(int $k, int $p): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $hit = $this->row('SELECT 1 AS hit FROM ' . DB_PREFIX . 'imp_plan_item WHERE kingdom_id = :k AND park_id = :p LIMIT 1', ['k' => $k, 'p' => $p]);
        return $this->ok(['Any' => $hit !== null]);
    }

    /**
     * Need view. The scope's items as list rows (chip + CampaignName,
     * EventName), soonest first, at most 500. $filter: from, to (default
     * today − 7 … today + 60; at most 366 days), status[], type[], channel_id,
     * assignee_id (−1 = the actor, 0 = nobody), campaign_id, event_detail_id,
     * now. A private item the actor can't open is a reduced chip, and is
     * left out whenever a filter other than the dates is set. → Items,
     * Truncated.
     */
    public function listing(int $k, int $p, array $filter): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $now = $this->nowUtc(isset($filter['now']) && is_string($filter['now']) ? $filter['now'] : null);
        $today = substr($now, 0, 10);
        $from = isset($filter['from']) && is_string($filter['from']) && $filter['from'] !== '' ? $filter['from'] : self::addDays($today, -7);
        $to = isset($filter['to']) && is_string($filter['to']) && $filter['to'] !== '' ? $filter['to'] : self::addDays($today, 60);
        if (!$this->validDate($from) || !$this->validDate($to) || $to < $from) {
            return $this->fail('Choose a valid date range.');
        }
        if (self::daysBetween($from, $to) > self::RANGE_MAX_DAYS) {
            return $this->fail('Choose a range of a year or less.');
        }
        $where = ['i.kingdom_id = :k', 'i.park_id = :p', 'i.plan_date BETWEEN :f AND :t'];
        $bind = ['k' => $k, 'p' => $p, 'f' => $from, 't' => $to];
        $filtered = false;

        $statuses = array_values(array_unique(array_merge(self::POST_STATUSES, self::TASK_STATUSES)));
        foreach (['status' => $statuses, 'type' => self::TYPES] as $key => $allowed) {
            if (!isset($filter[$key]) || !is_array($filter[$key]) || $filter[$key] === []) {
                continue;
            }
            $vals = array_values(array_intersect($allowed, array_map(static fn ($v): string => is_scalar($v) ? (string) $v : '', $filter[$key])));
            $where[] = $vals === [] ? '0 = 1' : 'i.' . $key . " IN ('" . implode("','", $vals) . "')";
            $filtered = true;
        }
        if (isset($filter['channel_id']) && (int) $filter['channel_id'] > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'imp_plan_item_channel fc
                                 WHERE fc.imp_plan_item_id = i.imp_plan_item_id AND fc.imp_plan_channel_id = :fch)';
            $bind['fch'] = (int) $filter['channel_id'];
            $filtered = true;
        }
        if (isset($filter['assignee_id']) && is_numeric($filter['assignee_id']) && (int) $filter['assignee_id'] >= -1) {
            $a = (int) $filter['assignee_id'];
            $where[] = 'i.assignee_id = :fas';
            $bind['fas'] = $a === -1 ? $this->actor : $a;
            $filtered = true;
        }
        foreach (['campaign_id' => 'imp_plan_campaign_id', 'event_detail_id' => 'event_calendardetail_id'] as $key => $col) {
            if (isset($filter[$key]) && is_numeric($filter[$key]) && (int) $filter[$key] >= 0 && (string) $filter[$key] !== '') {
                $where[] = 'i.' . $col . ' = :f' . $key;
                $bind['f' . $key] = (int) $filter[$key];
                $filtered = true;
            }
        }
        $rows = $this->rows(
            'SELECT i.*, COALESCE(c.name, \'\') AS campaign_name
               FROM ' . DB_PREFIX . 'imp_plan_item i
               LEFT JOIN ' . DB_PREFIX . 'imp_plan_campaign c ON c.imp_plan_campaign_id = i.imp_plan_campaign_id
              WHERE ' . implode(' AND ', $where) . '
              ORDER BY i.plan_date, i.has_time, i.plan_time, i.imp_plan_item_id
              LIMIT ' . (self::LIST_MAX + 1),
            $bind
        );
        $truncated = count($rows) > self::LIST_MAX;
        $rows = array_slice($rows, 0, self::LIST_MAX);
        return $this->ok(['Items' => $this->chips($rows, $k, $p, $now, true, $filtered), 'Truncated' => $truncated]);
    }

    /**
     * Need view. Who can be assigned at [k,p]: the scope's ork_imp_member
     * rows plus its exact-scope officers (for Amtgard, ORK admins), each kept
     * only while they hold a role there, sorted by persona, at most 200.
     * → People [{MundaneId, Persona, Role}].
     */
    public function people(int $k, int $p): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $px = DB_PREFIX;
        $found = [];
        foreach ($this->rows(
            "SELECT im.mundane_id, m.persona FROM {$px}imp_member im
               JOIN {$px}mundane m ON m.mundane_id = im.mundane_id
              WHERE im.kingdom_id = :k AND im.park_id = :p",
            ['k' => $k, 'p' => $p]
        ) as $r) {
            $found[(int) $r['mundane_id']] = trim((string) $r['persona']);
        }
        if ($p > 0) {
            $scope = 'a.park_id = :p';
            $bind = ['p' => $p];
        } elseif ($k > 0) {
            $scope = 'a.kingdom_id = :k AND a.park_id = 0';
            $bind = ['k' => $k];
        } else {
            $scope = "a.role = 'admin' AND a.kingdom_id = 0 AND a.park_id = 0";
            $bind = [];
        }
        foreach ($this->rows(
            "SELECT DISTINCT a.mundane_id, m.persona FROM {$px}authorization a
               JOIN {$px}mundane m ON m.mundane_id = a.mundane_id
              WHERE a.role IN ('create', 'admin') AND a.unit_id = 0 AND a.event_id = 0 AND {$scope}
              LIMIT 1000",
            $bind
        ) as $r) {
            $found[(int) $r['mundane_id']] = trim((string) $r['persona']);
        }
        uasort($found, static fn (string $a, string $b): int => strcasecmp($a, $b));
        $out = [];
        foreach ($found as $uid => $persona) {
            if ($uid <= 0) {
                continue;
            }
            $role = Ork3::$Lib->impaccess->roleFor($uid, $k, $p);
            if ($role === null) {
                continue;
            }
            $out[] = ['MundaneId' => $uid, 'Persona' => $persona, 'Role' => $role];
            if (count($out) >= self::PEOPLE_MAX) {
                break;
            }
        }
        return $this->ok(['People' => $out]);
    }

    /**
     * The actor's items in every group (spec PL-S5): assigned to them, open
     * or closed in the 7 days before $nowUtc, in each scope where IMP is on
     * and they still hold a role (their own scopes and the scopes of the
     * items, each re-checked, so an officer's climbed parks count). Groups
     * come in myScopes order (Amtgard, kingdoms, parks, by name); empty
     * groups are left out. → Groups [{Token, ScopeName, Items: [chip]}],
     * Truncated (over 500 items).
     */
    public function mine(?string $nowUtc = null): array
    {
        if ($this->actor <= 0) {
            return $this->denied('Log in to see your items.');
        }
        $now = $this->nowUtc($nowUtc);
        $ts = strtotime($now . ' UTC');
        $since = gmdate('Y-m-d H:i:s', ($ts === false ? time() : $ts) - 7 * 86400);
        $rows = $this->rows(
            'SELECT * FROM ' . DB_PREFIX . "imp_plan_item
              WHERE assignee_id = :me
                AND (status IN ('" . implode("', '", self::OPEN) . "') OR closed_at >= :since)
              ORDER BY plan_date, has_time, plan_time, imp_plan_item_id
              LIMIT " . (self::LIST_MAX + 1),
            ['me' => $this->actor, 'since' => $since]
        );
        $truncated = count($rows) > self::LIST_MAX;
        $rows = array_slice($rows, 0, self::LIST_MAX);
        $byScope = [];
        foreach ($rows as $r) {
            $byScope[ImpAccess::scopeToken((int) $r['kingdom_id'], (int) $r['park_id'])][] = $r;
        }
        if ($byScope === []) {
            return $this->ok(['Groups' => [], 'Truncated' => false]);
        }
        $access = Ork3::$Lib->impaccess;
        $order = [];
        foreach ($access->myScopes($this->actor) as $s) {
            $order[(string) $s['token']] = count($order);
        }
        $groups = [];
        foreach ($byScope as $token => $scopeRows) {
            $k = (int) $scopeRows[0]['kingdom_id'];
            $p = (int) $scopeRows[0]['park_id'];
            if (!$access->isEnabled($k, $p) || $access->roleFor($this->actor, $k, $p) === null) {
                continue;
            }
            $groups[] = [
                'Token' => (string) $token,
                'ScopeName' => $this->scopeName($k, $p),
                'Items' => $this->chips($scopeRows, $k, $p, $now),
                'Sort' => [isset($order[$token]) ? 0 : 1, $order[$token] ?? 0, $k > 0, $p > 0],
            ];
        }
        usort($groups, static fn (array $a, array $b): int => [$a['Sort'], $a['ScopeName']] <=> [$b['Sort'], $b['ScopeName']]);
        foreach ($groups as &$g) {
            unset($g['Sort']);
        }
        unset($g);
        return $this->ok(['Groups' => $groups, 'Truncated' => $truncated]);
    }

    /**
     * The item's log (spec PL-S14), newest first, at most 200 rows; only
     * with 'edit' access (a roll-up reader is refused). → Entries [{At (UTC),
     * ActorId, ActorPersona, Action, Detail{}}].
     */
    public function history(int $itemId): array
    {
        $row = $itemId > 0 ? $this->loadRow($itemId) : null;
        if ($row === null) {
            return $this->fail('That item could not be found.');
        }
        if ($this->accessOf($row, $this->actor) !== 'edit') {
            if ($this->readsThroughRollup($row, $this->actor)) {
                return $this->denied("An item's history stays with its own group.");
            }
            $gate = $this->need((int) $row['kingdom_id'], (int) $row['park_id']);
            return (int) $gate['Status'] !== 0 ? $gate : $this->denied('This item is private to its team.');
        }
        $personas = [];
        $out = [];
        foreach ($this->rows(
            'SELECT actor_id, action, logged_at, detail FROM ' . DB_PREFIX . "imp_plan_log
              WHERE entity = 'item' AND entity_id = :id
              ORDER BY imp_plan_log_id DESC
              LIMIT " . self::HISTORY_MAX,
            ['id' => $itemId]
        ) as $r) {
            $uid = (int) $r['actor_id'];
            if (!isset($personas[$uid])) {
                $personas[$uid] = $this->personaOf($uid);
            }
            $detail = json_decode((string) $r['detail'], true);
            $out[] = [
                'At' => (string) $r['logged_at'],
                'ActorId' => $uid,
                'ActorPersona' => $personas[$uid],
                'Action' => (string) $r['action'],
                'Detail' => is_array($detail) ? $detail : [],
            ];
        }
        return $this->ok(['Entries' => $out]);
    }

    // -----------------------------------------------------------------------
    // Studio handoff (planner-design §10.1 A, spec §7.4 item 3)
    // -----------------------------------------------------------------------

    /**
     * What a studio needs to make work for an item and attach it back; null
     * when the item is not in scope [k,p], the actor can't edit it (a
     * roll-up reader can't), or it is locked (Posted, Done).
     *
     * Kind: 'print' for a print item, 'press' for a press item, else
     * 'image'. Sizes (image kind only): details.size first, then a listing's
     * Facebook event size, then each channel's size (its own default, else
     * its platform's), distinct, each with the names of the channels that
     * want it. Format: a print item's details.format ('' = the studio's
     * default). Remaining: image slots left (10 less the item's images; the
     * asset being replaced does not count). ReplaceAssetId: the given asset
     * when it is one of this item's images, else 0 (the studios replace
     * images only). BackRoute: the item card's route
     * (the model turns it into BackUrl).
     *
     * @return array{ItemId:int, Title:string, DateLabel:string, ChannelsLabel:string, Kind:string, Sizes:list<array{Key:string, Channels:list<string>}>, Format:string, EventId:int, EventDetailId:int, ReplaceAssetId:int, Remaining:int, BackRoute:string}|null
     */
    public function handoff(int $itemId, int $k, int $p, int $replaceAssetId = 0): ?array
    {
        $row = $itemId > 0 ? $this->loadRow($itemId) : null;
        if ($row === null || (int) $row['kingdom_id'] !== $k || (int) $row['park_id'] !== $p) {
            return null;
        }
        if (in_array((string) $row['status'], self::LOCKED, true) || $this->accessOf($row, $this->actor) !== 'edit') {
            return null;
        }
        $px = DB_PREFIX;
        $type = (string) $row['type'];
        $details = self::cleanDetails($type, self::decodeDetails((string) $row['details']));
        $kind = $type === 'print' || $type === 'press' ? $type : 'image';

        $channels = $this->rows(
            "SELECT c.name, c.platform, c.default_size
               FROM {$px}imp_plan_item_channel ic
               JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
              WHERE ic.imp_plan_item_id = :id
              ORDER BY c.sort_order, c.name, c.imp_plan_channel_id",
            ['id' => $itemId]
        );
        $sizes = [];
        if ($kind === 'image') {
            $want = static function (string $key) use (&$sizes): void {
                if ($key !== '' && in_array($key, ImpPlanChannel::SIZE_KEYS, true) && !isset($sizes[$key])) {
                    $sizes[$key] = [];
                }
            };
            $want((string) ($details['size'] ?? ''));
            if ($type === 'listing' && ($details['venue'] ?? '') === 'facebook_event') {
                $want('fb_event');
            }
            foreach ($channels as $c) {
                $key = (string) $c['default_size'];
                if ($key === '') {
                    $key = (string) (ImpPlanChannel::PLATFORMS[(string) $c['platform']]['default_size'] ?? '');
                }
                $want($key);
                if (isset($sizes[$key])) {
                    $sizes[$key][] = (string) $c['name'];
                }
            }
        }
        $sizeList = [];
        foreach ($sizes as $key => $names) {
            $sizeList[] = ['Key' => (string) $key, 'Channels' => $names];
        }

        $replace = 0;
        if ($replaceAssetId > 0) {
            $a = $this->row(
                "SELECT imp_plan_asset_id FROM {$px}imp_plan_asset WHERE imp_plan_asset_id = :a AND imp_plan_item_id = :id AND kind = 'image'",
                ['a' => $replaceAssetId, 'id' => $itemId]
            );
            $replace = $a === null ? 0 : $replaceAssetId;
        }
        $n = $this->row(
            "SELECT COUNT(*) AS n FROM {$px}imp_plan_asset WHERE imp_plan_item_id = :id AND kind = 'image' AND imp_plan_asset_id <> :except",
            ['id' => $itemId, 'except' => $replace]
        );
        $remaining = max(0, ImpPlanAsset::MAX_IMAGES - ($n === null ? 0 : (int) $n['n']));

        return [
            'ItemId' => $itemId,
            'Title' => (string) $row['title'],
            'DateLabel' => self::dateLabel((string) $row['plan_date'], (int) $row['has_time'] === 1 ? (string) $row['plan_time'] : ''),
            'ChannelsLabel' => implode(', ', array_map(static fn (array $c): string => (string) $c['name'], $channels)),
            'Kind' => $kind,
            'Sizes' => $sizeList,
            'Format' => $type === 'print' ? (string) ($details['format'] ?? '') : '',
            'EventId' => (int) $row['event_id'],
            'EventDetailId' => (int) $row['event_calendardetail_id'],
            'ReplaceAssetId' => $replace,
            'Remaining' => $remaining,
            'BackRoute' => 'ImpPlan/item/' . ImpAccess::scopeToken($k, $p) . '&id=' . $itemId,
        ];
    }

    // -----------------------------------------------------------------------
    // Press Kit links (spec §7.7, planner-design §10.1 D)
    // -----------------------------------------------------------------------

    /**
     * Edit access; any item type and status. Replaces the item's set of
     * Press Kit links with $kit ([{Id, Label}], at most 10; a repeated Id
     * keeps its last Label). A new link must name an entry the actor can see
     * (ImpPress::itemRef); a link already on the item is kept as it is even
     * if that entry has since gone out of sight. Label is clipped to 160
     * characters; '' keeps the current label, or takes the entry's title for
     * a new link. Content version is not bumped (a link made from the Press
     * Kit editor must not conflict with an open card). → Kit [{Id, Label}].
     *
     * @param list<array{Id:int, Label?:string}> $kit
     */
    public function linkKit(int $itemId, array $kit): array
    {
        [$row, $refusal] = $this->editable($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        $want = [];
        foreach ($kit as $e) {
            $id = is_array($e) && isset($e['Id']) && is_numeric($e['Id']) ? (int) $e['Id'] : 0;
            if ($id <= 0) {
                return $this->fail('That Press Kit entry could not be found.');
            }
            unset($want[$id]);
            $want[$id] = self::kitLabel($e['Label'] ?? '');
        }
        if (count($want) > self::KIT_MAX) {
            return $this->fail('An item can link ' . self::KIT_MAX . ' Press Kit entries.');
        }
        $current = $this->kitLabels($itemId);
        foreach ($want as $id => $label) {
            if (isset($current[$id])) {
                if ($label === '') {
                    $want[$id] = $current[$id];
                }
                continue;
            }
            $ref = $this->kitRef($id);
            if ($ref === null) {
                return $this->fail('That Press Kit entry could not be found.');
            }
            if ($label === '') {
                $want[$id] = self::kitLabel($ref['Title']);
            }
        }
        $px = DB_PREFIX;
        $this->db->BeginTrans();
        try {
            $ok = true;
            $drop = array_diff(array_keys($current), array_keys($want));
            $changed = $drop !== [];
            if ($drop !== []) {
                $ok = $this->exec(
                    "DELETE FROM {$px}imp_plan_item_kit WHERE imp_plan_item_id = :id AND kit_item_id IN (" . implode(',', array_map('intval', $drop)) . ')',
                    ['id' => $itemId]
                );
            }
            foreach ($want as $id => $label) {
                if (!$ok) {
                    break;
                }
                if (isset($current[$id]) && $current[$id] === $label) {
                    continue;
                }
                $ok = $this->writeKit($itemId, (int) $id, $label);
                $changed = true;
            }
            if ($ok && $changed) {
                $this->planLog('item', $itemId, 'update', ['title' => (string) $row['title'], 'fields' => ['Kit']], (int) $row['kingdom_id'], (int) $row['park_id']);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The Press Kit links couldn't be saved. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanItem::linkKit: ' . $e->getMessage());
            return $this->fail("The Press Kit links couldn't be saved. Please try again.");
        }
        return $this->ok(['Kit' => $this->kitOf($itemId)]);
    }

    /**
     * Edit access. Adds one Press Kit link, or relabels it when the item
     * already has it ('' keeps the label). A new link must name an entry the
     * actor can see and fit under the cap of 10. → Kit [{Id, Label}].
     */
    public function addKit(int $itemId, int $kitItemId, string $label): array
    {
        [$row, $refusal] = $this->editable($itemId);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($kitItemId <= 0) {
            return $this->fail('That Press Kit entry could not be found.');
        }
        $label = self::kitLabel($label);
        $current = $this->kitLabels($itemId);
        if (isset($current[$kitItemId])) {
            if ($label === '' || $label === $current[$kitItemId]) {
                return $this->ok(['Kit' => $this->kitOf($itemId)]);
            }
        } else {
            if (count($current) >= self::KIT_MAX) {
                return $this->fail('An item can link ' . self::KIT_MAX . ' Press Kit entries.');
            }
            $ref = $this->kitRef($kitItemId);
            if ($ref === null) {
                return $this->fail('That Press Kit entry could not be found.');
            }
            if ($label === '') {
                $label = self::kitLabel($ref['Title']);
            }
        }
        if (!$this->writeKit($itemId, $kitItemId, $label)) {
            return $this->fail("The Press Kit link couldn't be saved. Please try again.");
        }
        $this->planLog('item', $itemId, 'update', ['title' => (string) $row['title'], 'fields' => ['Kit']], (int) $row['kingdom_id'], (int) $row['park_id']);
        return $this->ok(['Kit' => $this->kitOf($itemId)]);
    }

    /**
     * The plan items that link Press Kit entry $kitItemId and that the actor
     * may open (edit or roll-up read), soonest first, at most 200: for the
     * kit's "Used in: Pitch to {outlet}, {date}". Outlet is a press item's
     * details.outlet ('' otherwise).
     *
     * @return list<array{ItemId:int, Token:string, Title:string, Outlet:string, Date:string}>
     */
    public function kitUses(int $kitItemId): array
    {
        if ($kitItemId <= 0 || $this->actor <= 0) {
            return [];
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT i.* FROM {$px}imp_plan_item_kit k
               JOIN {$px}imp_plan_item i ON i.imp_plan_item_id = k.imp_plan_item_id
              WHERE k.kit_item_id = :kit
              ORDER BY i.plan_date, i.imp_plan_item_id
              LIMIT " . self::KIT_USES_MAX,
            ['kit' => $kitItemId]
        );
        $out = [];
        foreach ($rows as $r) {
            if ($this->accessOf($r, $this->actor) === '' && !$this->readsThroughRollup($r, $this->actor)) {
                continue;
            }
            $type = (string) $r['type'];
            $details = $type === 'press' ? self::cleanDetails($type, self::decodeDetails((string) $r['details'])) : [];
            $out[] = [
                'ItemId' => (int) $r['imp_plan_item_id'],
                'Token' => ImpAccess::scopeToken((int) $r['kingdom_id'], (int) $r['park_id']),
                'Title' => (string) $r['title'],
                'Outlet' => (string) ($details['outlet'] ?? ''),
                'Date' => (string) $r['plan_date'],
            ];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Park transfer
    // -----------------------------------------------------------------------

    /**
     * A park moved kingdoms: its Planner rows (settings, channels, campaigns,
     * items, series, log, dismissals, scope feeds) take the new kingdom id.
     * Opens no transaction (the caller holds one); false when any UPDATE
     * failed.
     */
    public function onParkTransferred(int $parkId, int $newKingdomId): bool
    {
        if ($parkId <= 0 || $newKingdomId <= 0) {
            return false;
        }
        foreach (self::parkTables() as $t) {
            if (!$this->exec(
                'UPDATE ' . DB_PREFIX . $t . ' SET kingdom_id = :k WHERE park_id = :p AND kingdom_id <> :k2',
                ['k' => $newKingdomId, 'p' => $parkId, 'k2' => $newKingdomId]
            )) {
                return false;
            }
        }
        return true;
    }

    /** How many Planner rows of the park onParkTransferred() would re-home into $newKingdomId. */
    public function parkRowCount(int $parkId, int $newKingdomId): int
    {
        if ($parkId <= 0) {
            return 0;
        }
        $n = 0;
        foreach (self::parkTables() as $t) {
            $r = $this->row(
                'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . $t . ' WHERE park_id = :p AND kingdom_id <> :k',
                ['p' => $parkId, 'k' => $newKingdomId]
            );
            $n += $r === null ? 0 : (int) $r['n'];
        }
        return $n;
    }

    // -----------------------------------------------------------------------
    // Pure
    // -----------------------------------------------------------------------

    /**
     * The UTC due and overdue times of a local date. Zone: $tz when it is a
     * valid zone name, else UTC (returned as Tz). Due = the date at $time
     * (timed) or at $defaultTime (untimed; '18:00' when that is not a time);
     * Overdue = Due when timed, else the next local midnight.
     *
     * @return array{DueUtc:string, OverdueUtc:string, Tz:string}
     */
    public static function dueUtc(string $date, bool $hasTime, string $time, string $tz, string $defaultTime): array
    {
        $zoneName = self::zoneName($tz);
        $zone = new DateTimeZone($zoneName);
        $utc = new DateTimeZone('UTC');
        $default = self::hhmm($defaultTime) ?? ImpPlanChannel::DEFAULT_POST_TIME;
        $at = $hasTime ? (self::hhmm($time) ?? $default) : $default;
        $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $at, $zone);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
        if ($local === false || $day === false || $local->format('Y-m-d') !== $date && $day->format('Y-m-d') !== $date) {
            return ['DueUtc' => self::NO_DATETIME, 'OverdueUtc' => self::NO_DATETIME, 'Tz' => $zoneName];
        }
        $due = $local->setTimezone($utc)->format('Y-m-d H:i:s');
        $overdue = $hasTime ? $due : $day->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        return ['DueUtc' => $due, 'OverdueUtc' => $overdue, 'Tz' => $zoneName];
    }

    /**
     * The one thing to do next with an item: '' (closed), 'do' (work that is
     * not a post), 'ok' (an officer's turn), 'post' (Ready or Scheduled), else
     * what a Draft still needs: 'caption', 'image' or, with nothing missing,
     * 'ready'. Mirrored by ImpPlanCore.nextStep.
     *
     * @param list<string> $platforms platform keys of the selected channels
     */
    public static function nextStep(string $type, string $status, string $caption, array $platforms, int $usableImages, bool $imageElsewhere): string
    {
        if (in_array($status, self::CLOSED, true)) {
            return '';
        }
        if ($type !== 'social') {
            return 'do';
        }
        if ($status === 'awaiting_ok') {
            return 'ok';
        }
        if ($status !== 'draft') {
            return 'post';
        }
        if (trim($caption) === '') {
            return 'caption';
        }
        return self::readyProblems($caption, $platforms, $usableImages, $imageElsewhere) === [] ? 'ready' : 'image';
    }

    /**
     * What stops a social item from being Ready: a blank caption (PHP trim
     * set), and — when any channel's platform needs an image — no usable
     * image and no "Image ready elsewhere". Caption first. Shared with
     * imp-plan-core.js through tests/js/fixtures/imp-plan-ready.json.
     *
     * @param list<string> $platforms platform keys of the selected channels
     * @return list<string>
     */
    public static function readyProblems(string $caption, array $platforms, int $usableImages, bool $imageElsewhere): array
    {
        $out = [];
        if (trim($caption) === '') {
            $out[] = 'Add a caption first.';
        }
        $needsImage = false;
        foreach ($platforms as $key) {
            if (is_string($key) && (ImpPlanChannel::PLATFORMS[$key]['needs_image'] ?? false) === true) {
                $needsImage = true;
                break;
            }
        }
        if ($needsImage && $usableImages < 1 && !$imageElsewhere) {
            $out[] = 'Add the image, or tick "Our image is somewhere else".';
        }
        return $out;
    }

    /**
     * The details JSON for a type (§4.3): only the type's keys and the
     * shared ones (size, hint, assign_hint), strings trimmed and clipped,
     * numbers clamped; an invalid value (a non-http(s) URL, an unknown
     * choice, a bad date, a non-scalar) drops its key.
     */
    public static function cleanDetails(string $type, array $in): array
    {
        $schema = (self::DETAIL_SCHEMA[$type] ?? []) + self::DETAIL_SCHEMA['*'];
        $out = [];
        foreach ($schema as $key => $rule) {
            if (!array_key_exists($key, $in)) {
                continue;
            }
            $v = $in[$key];
            $kind = $rule[0];
            if ($kind === 'set') {
                if (is_array($v)) {
                    $given = array_map(static fn ($x): string => is_scalar($x) ? (string) $x : '', $v);
                    $out[$key] = array_values(array_intersect($rule[1], $given));
                }
                continue;
            }
            if (!is_scalar($v) || is_bool($v)) {
                continue;
            }
            $s = trim((string) $v);
            switch ($kind) {
                case 'str':
                    $out[$key] = mb_substr($s, 0, $rule[1]);
                    break;
                case 'int':
                    if (preg_match('/^-?\d{1,12}$/', $s) === 1) {
                        $out[$key] = max($rule[1], min($rule[2], (int) $s));
                    }
                    break;
                case 'enum':
                    if (in_array($s, $rule[1], true)) {
                        $out[$key] = $s;
                    }
                    break;
                case 'size':
                    if ($s === '' || in_array($s, ImpPlanChannel::SIZE_KEYS, true)) {
                        $out[$key] = $s;
                    }
                    break;
                case 'url':
                    if ($s === '' || self::httpUrl($s, $rule[1]) !== '') {
                        $out[$key] = $s;
                    }
                    break;
                case 'date':
                    if ($s === '' || self::validDate($s)) {
                        $out[$key] = $s;
                    }
                    break;
            }
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Input
    // -----------------------------------------------------------------------

    /**
     * Validate $in over the current row ($old; null = create) and compute
     * every column it decides, the UTC columns and event offset included.
     *
     * @return array{cols: array<string, mixed>, channels?: list<int>, captions?: array<int, string>}|array{Error: string}
     */
    private function prepare(array $in, ?array $old, int $k, int $p): array
    {
        $c = $old !== null ? [
            'type' => (string) $old['type'],
            'title' => (string) $old['title'],
            'plan_date' => (string) $old['plan_date'],
            'has_time' => (int) $old['has_time'],
            'plan_time' => (string) $old['plan_time'],
            'tz' => (string) $old['tz'],
            'caption' => (string) $old['caption'],
            'notes' => (string) $old['notes'],
            'details' => (string) $old['details'],
            'image_elsewhere' => (int) $old['image_elsewhere'],
            'assignee_id' => (int) $old['assignee_id'],
            'imp_plan_campaign_id' => (int) $old['imp_plan_campaign_id'],
            'event_id' => (int) $old['event_id'],
            'event_calendardetail_id' => (int) $old['event_calendardetail_id'],
            'anchor_date' => (string) $old['anchor_date'],
            'anchor_offset_days' => (int) $old['anchor_offset_days'],
            'anchor_name' => (string) $old['anchor_name'],
            'anchor_published' => (int) $old['anchor_published'],
            'followup_date' => (string) $old['followup_date'],
            'is_private' => (int) $old['is_private'],
            'ask_share' => (int) $old['ask_share'],
            'ask_share_note' => (string) $old['ask_share_note'],
            'template_key' => (string) $old['template_key'],
            'imp_plan_series_id' => (int) $old['imp_plan_series_id'],
        ] : [
            'type' => 'social', 'title' => '', 'plan_date' => '', 'has_time' => 0, 'plan_time' => '00:00:00', 'tz' => '',
            'caption' => '', 'notes' => '', 'details' => '{}', 'image_elsewhere' => 0, 'assignee_id' => 0,
            'imp_plan_campaign_id' => 0, 'event_id' => 0, 'event_calendardetail_id' => 0, 'anchor_date' => self::NO_DATE,
            'anchor_offset_days' => 0, 'anchor_name' => '', 'anchor_published' => 0, 'followup_date' => self::NO_DATE,
            'is_private' => 0, 'ask_share' => 0, 'ask_share_note' => '', 'template_key' => '', 'imp_plan_series_id' => 0,
        ];
        $has = static fn (string $key): bool => array_key_exists($key, $in);

        if ($has('Type')) {
            $type = trim(self::str($in['Type']));
            if (!in_array($type, self::TYPES, true)) {
                return ['Error' => 'Choose a type.'];
            }
            $c['type'] = $type;
        }
        if ($has('Title') || $old === null) {
            $c['title'] = $this->clip(self::str($in['Title'] ?? ''), self::TITLE_MAX);
            if ($c['title'] === '') {
                return ['Error' => 'Give the item a title.'];
            }
        }
        if ($has('Date') || $old === null) {
            $date = trim(self::str($in['Date'] ?? ''));
            if (!$this->validDate($date)) {
                return ['Error' => 'Choose a date.'];
            }
            $c['plan_date'] = $date;
        }
        if ($has('Time')) {
            $time = trim(self::str($in['Time']));
            if ($time === '') {
                $c['has_time'] = 0;
                $c['plan_time'] = '00:00:00';
            } elseif ($this->validTime($time)) {
                $c['has_time'] = 1;
                $c['plan_time'] = $time . ':00';
            } else {
                return ['Error' => 'Choose a valid time.'];
            }
        }
        if ($has('Tz')) {
            $c['tz'] = trim(self::str($in['Tz']));
        }
        if ($has('Caption')) {
            $c['caption'] = $this->clip(self::str($in['Caption']), self::CAPTION_MAX);
        }
        if ($has('Notes')) {
            $c['notes'] = $this->clip(self::str($in['Notes']), self::NOTES_MAX);
        }
        if ($has('Details') || $has('Type')) {
            $source = $has('Details') && is_array($in['Details']) ? $in['Details'] : self::decodeDetails((string) $c['details']);
            $json = json_encode((object) self::cleanDetails($c['type'], $source), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $c['details'] = $json === false ? '{}' : $json;
        }
        if ($has('ImageElsewhere')) {
            $c['image_elsewhere'] = self::flag($in['ImageElsewhere']) ? 1 : 0;
        }
        if ($has('AssigneeId')) {
            $a = (int) (is_numeric($in['AssigneeId']) ? $in['AssigneeId'] : -1);
            if ($a < 0) {
                return ['Error' => 'Choose a person.'];
            }
            if ($a > 0 && $a !== (int) $c['assignee_id'] && ($err = $this->assigneeError($a, $k, $p)) !== '') {
                return ['Error' => $err];
            }
            $c['assignee_id'] = $a;
        }
        if ($has('CampaignId')) {
            $cid = (int) (is_numeric($in['CampaignId']) ? $in['CampaignId'] : -1);
            if ($cid < 0 || ($cid > 0 && $cid !== (int) $c['imp_plan_campaign_id'] && !$this->campaignIn($cid, $k, $p))) {
                return ['Error' => 'Unknown campaign.'];
            }
            $c['imp_plan_campaign_id'] = $cid;
        }
        if ($has('EventDetailId')) {
            $did = (int) (is_numeric($in['EventDetailId']) ? $in['EventDetailId'] : -1);
            if ($did < 0) {
                return ['Error' => 'Unknown event.'];
            }
            if ($did === 0) {
                $c['event_id'] = 0;
                $c['event_calendardetail_id'] = 0;
                $c['anchor_date'] = self::NO_DATE;
                $c['anchor_name'] = '';
                $c['anchor_published'] = 0;
            } elseif ($did !== (int) $c['event_calendardetail_id']) {
                $e = $this->anchor()->visibleEvent($did, $k, $p);
                if ($e === null) {
                    return ['Error' => 'Unknown event.'];
                }
                $c['event_id'] = (int) $e['EventId'];
                $c['event_calendardetail_id'] = $did;
                $c['anchor_date'] = substr((string) $e['Start'], 0, 10);
                $c['anchor_name'] = $this->clip((string) $e['Name'], self::ANCHOR_NAME_MAX);
                $c['anchor_published'] = !empty($e['Draft']) ? 0 : 1;
            }
        }
        if ($has('FollowupDate')) {
            $f = trim(self::str($in['FollowupDate']));
            if ($f !== '' && !$this->validDate($f)) {
                return ['Error' => 'Choose a valid follow-up date.'];
            }
            $c['followup_date'] = $f === '' ? self::NO_DATE : $f;
        }
        if ($has('Private')) {
            $c['is_private'] = self::flag($in['Private']) ? 1 : 0;
        }
        if ($has('AskShare')) {
            $c['ask_share'] = self::flag($in['AskShare']) ? 1 : 0;
        }
        if ($p > 0) {
            $c['ask_share'] = 0;   // ask-to-share is for kingdom-level and Amtgard items
        }
        if ($has('AskShareNote')) {
            $c['ask_share_note'] = $this->clip(self::str($in['AskShareNote']), self::ASK_NOTE_MAX);
        }
        if ($has('TemplateKey')) {
            $key = trim(self::str($in['TemplateKey']));
            $c['template_key'] = preg_match('/^[a-z0-9_.\-]{0,32}$/', $key) === 1 ? $key : '';
        }
        if ($has('SeriesId')) {
            $c['imp_plan_series_id'] = max(0, (int) (is_numeric($in['SeriesId']) ? $in['SeriesId'] : 0));
        }

        // Derived: UTC columns, follow-up time, event offset.
        $defaultTime = $this->defaultTime($k, $p);
        $due = self::dueUtc($c['plan_date'], (int) $c['has_time'] === 1, substr((string) $c['plan_time'], 0, 5), (string) $c['tz'], $defaultTime);
        $c['tz'] = $due['Tz'];
        $c['due_utc'] = $due['DueUtc'];
        $c['overdue_utc'] = $due['OverdueUtc'];
        $c['followup_utc'] = $this->validDate((string) $c['followup_date'])
            ? self::dueUtc((string) $c['followup_date'], false, '', $due['Tz'], $defaultTime)['DueUtc']
            : self::NO_DATETIME;
        $c['anchor_offset_days'] = (int) $c['event_calendardetail_id'] > 0 && $this->validDate((string) $c['anchor_date'])
            ? self::daysBetween((string) $c['anchor_date'], (string) $c['plan_date'])
            : 0;

        $out = ['cols' => $c];

        // Channels: active channels of this scope (or already on the item), at most 12.
        $captionsIn = $has('ChannelCaptions') && is_array($in['ChannelCaptions']) ? $in['ChannelCaptions'] : null;
        if ($has('ChannelIds')) {
            if (!is_array($in['ChannelIds'])) {
                return ['Error' => 'Unknown channel.'];
            }
            $ids = [];
            foreach ($in['ChannelIds'] as $v) {
                if (!is_numeric($v) || (int) $v <= 0) {
                    return ['Error' => 'Unknown channel.'];
                }
                $ids[(int) $v] = true;
            }
            $ids = array_keys($ids);
            if (count($ids) > self::MAX_CHANNELS) {
                return ['Error' => 'Choose up to ' . self::MAX_CHANNELS . ' channels.'];
            }
            $onItem = $old !== null ? $this->channelStates((int) $old['imp_plan_item_id']) : [];
            $scopeChannels = $this->scopeChannels($k, $p);
            foreach ($ids as $id) {
                $known = $scopeChannels[$id] ?? null;
                if ($known === null || (!$known['Active'] && !isset($onItem[$id]))) {
                    return ['Error' => 'Unknown channel.'];
                }
            }
            $out['channels'] = $ids;
        }
        if ($captionsIn !== null) {
            $caps = [];
            foreach ($captionsIn as $id => $text) {
                if (is_numeric($id) && (int) $id > 0) {
                    $caps[(int) $id] = $this->clip(self::str($text), self::CAPTION_MAX);
                }
            }
            $out['captions'] = $caps;
        }
        return $out;
    }

    /** '' when $uid may be assigned at [k,p]; else the refusal. */
    private function assigneeError(int $uid, int $k, int $p): string
    {
        if (Ork3::$Lib->impaccess->roleFor($uid, $k, $p) !== null) {
            return '';
        }
        $persona = $this->personaOf($uid);
        return ($persona !== '' ? $persona : 'That person') . " doesn't have Marketing access for " . $this->scopeName($k, $p) . '.';
    }

    /**
     * What a new post at [k,p] starts with: the channels of the actor's last
     * social post here (else the group's last one, else every feed and
     * Discord channel), the default post time, and the actor as its owner.
     * Need view (empty without it).
     *
     * @return array{ChannelIds:list<int>, Time:string, AssigneeId:int}
     */
    public function newDefaults(int $k, int $p): array
    {
        if ((int) $this->need($k, $p)['Status'] !== 0) {
            return ['ChannelIds' => [], 'Time' => '', 'AssigneeId' => 0];
        }
        $active = array_filter($this->scopeChannels($k, $p), static fn (array $c): bool => (bool) $c['Active']);
        $px = DB_PREFIX;
        $last = $this->row(
            "SELECT i.imp_plan_item_id AS id FROM {$px}imp_plan_item i
              WHERE i.kingdom_id = :k AND i.park_id = :p AND i.type = 'social'
                AND EXISTS (SELECT 1 FROM {$px}imp_plan_item_channel ic
                              JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id AND c.active = 1
                             WHERE ic.imp_plan_item_id = i.imp_plan_item_id)
              ORDER BY i.created_by = :me DESC, i.imp_plan_item_id DESC LIMIT 1",
            ['k' => $k, 'p' => $p, 'me' => $this->actor]
        );
        $ids = $last !== null
            ? array_values(array_intersect(array_keys($this->channelStates((int) $last['id'])), array_keys($active)))
            : ImpPlanTemplate::resolveChannels('feed+discord', array_values($active));
        return ['ChannelIds' => $ids, 'Time' => $this->defaultTime($k, $p), 'AssigneeId' => $this->ownerHere($k, $p)];
    }

    private function campaignIn(int $campaignId, int $k, int $p): bool
    {
        return $this->row(
            'SELECT 1 AS hit FROM ' . DB_PREFIX . 'imp_plan_campaign
              WHERE imp_plan_campaign_id = :c AND kingdom_id = :k AND park_id = :p',
            ['c' => $campaignId, 'k' => $k, 'p' => $p]
        ) !== null;
    }

    // -----------------------------------------------------------------------
    // Rows and writes
    // -----------------------------------------------------------------------

    private function loadRow(int $itemId): ?array
    {
        return $this->row('SELECT * FROM ' . DB_PREFIX . 'imp_plan_item WHERE imp_plan_item_id = :id', ['id' => $itemId]);
    }

    /**
     * The item row when the actor may edit it, else the refusal: [row, null]
     * or [null, envelope]. Unknown item = Status 1; no access = Status 3.
     *
     * @return array{0: ?array, 1: ?array}
     */
    private function editable(int $itemId): array
    {
        $row = $itemId > 0 ? $this->loadRow($itemId) : null;
        if ($row === null) {
            return [null, $this->fail('That item could not be found.')];
        }
        $gate = $this->need((int) $row['kingdom_id'], (int) $row['park_id']);
        if ((int) $gate['Status'] !== 0) {
            return [null, $gate];
        }
        if ($this->accessOf($row, $this->actor) !== 'edit') {
            return [null, $this->denied('This item is private to its team.')];
        }
        return [$row, null];
    }

    private function accessOf(array $row, int $uid): string
    {
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        if ((int) Ork3::$Lib->impaccess->checkScopeAt($uid, $k, $p, ImpAccess::NEED_VIEW)['Status'] !== 0) {
            return '';
        }
        if ((int) $row['is_private'] === 1 && !$this->privateOpensFor($row, $uid, $k, $p)) {
            return '';
        }
        return 'edit';
    }

    private function canDelete(array $row): bool
    {
        return (int) $row['created_by'] === $this->actor
            || $this->isManagerHere((int) $row['kingdom_id'], (int) $row['park_id']);
    }

    /**
     * An item's details JSON for a copy of it: a press pitch's result (outcome,
     * coverage_url) belongs to the pitch that got it, and a copy that kept it
     * would never be followed up.
     */
    public static function copiedDetails(string $json): string
    {
        $d = json_decode($json, true);
        if (!is_array($d) || (!isset($d['outcome']) && !isset($d['coverage_url']))) {
            return $json;
        }
        unset($d['outcome'], $d['coverage_url']);
        return $d === [] ? '' : (string) json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Insert an item row; → the new id or 0. */
    private function insertItem(array $cols): int
    {
        $bind = [];
        foreach ($cols as $c => $v) {
            $bind['c_' . $c] = $v;
        }
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'imp_plan_item (' . implode(', ', array_keys($cols)) . ')
             VALUES (:c_' . implode(', :c_', array_keys($cols)) . ')',
            $bind
        );
        return $ok ? $this->lastId() : 0;
    }

    /** UPDATE the given columns, bump the version and stamp updated_by/at. */
    private function updateItem(int $itemId, array $cols): bool
    {
        $set = [];
        $bind = ['id' => $itemId, 'u_by' => $this->actor, 'u_at' => gmdate('Y-m-d H:i:s')];
        foreach ($cols as $c => $v) {
            if (preg_match('/^[a-z_]+$/', (string) $c) !== 1) {
                return false;
            }
            $set[] = $c . ' = :c_' . $c;
            $bind['c_' . $c] = $v;
        }
        $set[] = 'version = version + 1';
        $set[] = 'updated_by = :u_by';
        $set[] = 'updated_at = :u_at';
        return $this->exec(
            'UPDATE ' . DB_PREFIX . 'imp_plan_item SET ' . implode(', ', $set) . ' WHERE imp_plan_item_id = :id',
            $bind
        );
    }

    /** @return array<int, string> channel id => state, for the item's channel rows */
    private function channelStates(int $itemId): array
    {
        $out = [];
        foreach ($this->rows(
            'SELECT imp_plan_channel_id, state, caption_override FROM ' . DB_PREFIX . 'imp_plan_item_channel
              WHERE imp_plan_item_id = :id ORDER BY imp_plan_channel_id',
            ['id' => $itemId]
        ) as $r) {
            $out[(int) $r['imp_plan_channel_id']] = (string) $r['state'];
        }
        return $out;
    }

    /** Whether a save of $ids / $captions would change the item's channel rows. */
    private function channelsDiffer(array $existing, ?array $ids, array $captions): bool
    {
        if ($ids !== null) {
            $keep = array_keys($existing);
            foreach ($existing as $cid => $state) {
                if (!in_array($cid, $ids, true) && $state !== 'posted') {
                    return true;
                }
            }
            if (array_diff($ids, $keep) !== []) {
                return true;
            }
        }
        return $captions !== [];
    }

    /**
     * Whether a save of $ids / $captions really changes what goes out: a
     * channel added or removed, or a caption override with new text (the
     * editor resends unchanged overrides, which channelsDiffer counts).
     *
     * @param array<int, string> $existing channel id => state before the save
     */
    private function channelContentDiffers(int $itemId, array $existing, ?array $ids, array $captions): bool
    {
        if ($this->channelsDiffer($existing, $ids, [])) {
            return true;
        }
        if ($captions === []) {
            return false;
        }
        $stored = [];
        foreach ($this->rows(
            'SELECT imp_plan_channel_id, caption_override FROM ' . DB_PREFIX . 'imp_plan_item_channel WHERE imp_plan_item_id = :id',
            ['id' => $itemId]
        ) as $r) {
            $stored[(int) $r['imp_plan_channel_id']] = (string) $r['caption_override'];
        }
        foreach ($captions as $cid => $text) {
            if (isset($stored[$cid]) && $stored[$cid] !== (string) $text) {
                return true;
            }
        }
        return false;
    }

    /**
     * Write the item's channel rows. $ids null = the set stays (only the
     * captions given change); otherwise added ids become 'pending' rows and
     * removed ones are deleted unless posted. $captions sets caption_override
     * on rows in the final set.
     *
     * @param array<int, string> $existing channel id => state before the save
     */
    private function writeChannels(int $itemId, ?array $ids, array $captions, array $existing): bool
    {
        $px = DB_PREFIX;
        if ($ids !== null) {
            foreach ($existing as $cid => $state) {
                if (!in_array($cid, $ids, true) && $state !== 'posted'
                    && !$this->exec(
                        "DELETE FROM {$px}imp_plan_item_channel WHERE imp_plan_item_id = :id AND imp_plan_channel_id = :c",
                        ['id' => $itemId, 'c' => $cid]
                    )) {
                    return false;
                }
            }
            foreach ($ids as $cid) {
                if (isset($existing[$cid])) {
                    continue;
                }
                if (!$this->exec(
                    "INSERT INTO {$px}imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override, state)
                     VALUES (:id, :c, :cap, 'pending')",
                    ['id' => $itemId, 'c' => $cid, 'cap' => $captions[$cid] ?? '']
                )) {
                    return false;
                }
                unset($captions[$cid]);
            }
        }
        foreach ($captions as $cid => $text) {
            if (!$this->exec(
                "UPDATE {$px}imp_plan_item_channel SET caption_override = :cap WHERE imp_plan_item_id = :id AND imp_plan_channel_id = :c",
                ['id' => $itemId, 'c' => $cid, 'cap' => $text]
            )) {
                return false;
            }
        }
        return true;
    }

    /** The update / move / assign log rows for one content save. */
    private function logUpdate(int $itemId, array $row, array $changed, bool $channelsChanged, int $k, int $p, string $title): void
    {
        if (isset($changed['assignee_id'])) {
            $this->planLog('item', $itemId, 'assign', ['title' => $title, 'from' => (int) $row['assignee_id'], 'to' => (int) $changed['assignee_id']], $k, $p);
        }
        $whenCols = ['plan_date', 'has_time', 'plan_time'];
        if (array_intersect(array_keys($changed), $whenCols) !== []) {
            $after = $changed + $row;
            $this->planLog('item', $itemId, 'move', ['title' => $title, 'from' => $this->whenLabel($row), 'to' => $this->whenLabel($after)], $k, $p);
        }
        $fields = [];
        foreach (self::FIELD_COLUMNS as $field => $cols) {
            foreach ($cols as $col) {
                if (array_key_exists($col, $changed)) {
                    $fields[] = $field;
                    break;
                }
            }
        }
        if (isset($changed['tz']) && !array_intersect(array_keys($changed), $whenCols)) {
            $fields[] = 'Tz';
        }
        if ($channelsChanged) {
            $fields[] = 'Channels';
        }
        if (isset($changed['status'])) {
            $fields[] = 'Status';
        }
        if ($fields !== []) {
            $this->planLog('item', $itemId, 'update', ['title' => $title, 'fields' => $fields], $k, $p);
        }
    }

    /** 'Y-m-d' or 'Y-m-d H:i' for a row (or a partial column set). */
    private function whenLabel(array $r): string
    {
        $date = (string) ($r['plan_date'] ?? '');
        return (int) ($r['has_time'] ?? 0) === 1 ? $date . ' ' . substr((string) ($r['plan_time'] ?? ''), 0, 5) : $date;
    }

    // -----------------------------------------------------------------------
    // Shapes
    // -----------------------------------------------------------------------

    /** The full Item shape of planner-design §5.3 for one row. */
    private function shapeItem(array $row): array
    {
        $id = (int) $row['imp_plan_item_id'];
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        $px = DB_PREFIX;
        $status = (string) $row['status'];
        $assets = (new ImpPlanAsset())->forItem($id);
        $usable = 0;
        foreach ($assets as $a) {
            if ($a['Kind'] === 'image' && !$a['Blocked']) {
                $usable++;
            }
        }
        $channels = [];
        $sends = (new ImpPlanConnection())->forItem($id);
        foreach ($this->rows(
            "SELECT ic.imp_plan_channel_id, ic.caption_override, ic.state, ic.posted_by, ic.posted_at, ic.post_url,
                    c.name, c.platform, c.link, c.default_size, c.active
               FROM {$px}imp_plan_item_channel ic
               JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
              WHERE ic.imp_plan_item_id = :id
              ORDER BY c.sort_order, c.name, c.imp_plan_channel_id",
            ['id' => $id]
        ) as $c) {
            $platform = (string) $c['platform'];
            $meta = ImpPlanChannel::PLATFORMS[$platform] ?? null;
            $channels[] = [
                'ChannelId' => (int) $c['imp_plan_channel_id'],
                'Name' => (string) $c['name'],
                'Platform' => $platform,
                'Icon' => (string) ($meta['icon'] ?? 'fas fa-bullhorn'),
                'OpenUrl' => ImpPlanChannel::openUrl($platform, (string) $c['link']),
                'DefaultSize' => (string) $c['default_size'],
                'NeedsImage' => (bool) ($meta['needs_image'] ?? false),
                'Active' => (int) $c['active'] === 1,
                'CaptionOverride' => (string) $c['caption_override'],
                'State' => (string) $c['state'],
                'PostedBy' => (int) $c['posted_by'],
                'PostedByPersona' => $this->personaOf((int) $c['posted_by']),
                'PostedAt' => (string) ($c['posted_at'] ?? ''),
                'PostUrl' => (string) $c['post_url'],
                'Connection' => $sends[(int) $c['imp_plan_channel_id']]['Kind'] ?? '',
                'LastSend' => $sends[(int) $c['imp_plan_channel_id']]['LastSend'] ?? null,
            ];
        }
        $campaign = (int) $row['imp_plan_campaign_id'] > 0
            ? $this->row("SELECT name, color, hashtags FROM {$px}imp_plan_campaign WHERE imp_plan_campaign_id = :c", ['c' => (int) $row['imp_plan_campaign_id']])
            : null;
        $kit = $this->kitOf($id);
        $sourceName = '';
        if ((int) $row['source_item_id'] > 0) {
            $src = $this->row("SELECT kingdom_id, park_id FROM {$px}imp_plan_item WHERE imp_plan_item_id = :s", ['s' => (int) $row['source_item_id']]);
            $sourceName = $src === null ? '' : $this->scopeName((int) $src['kingdom_id'], (int) $src['park_id']);
        }
        $assignee = (int) $row['assignee_id'];
        $now = $this->nowUtc();
        return [
            'ItemId' => $id,
            'Token' => ImpAccess::scopeToken($k, $p),
            'ScopeName' => $this->scopeName($k, $p),
            'KingdomId' => $k,
            'ParkId' => $p,
            'Type' => (string) $row['type'],
            'Title' => (string) $row['title'],
            'Status' => $status,
            'Locked' => in_array($status, self::LOCKED, true),
            'Date' => (string) $row['plan_date'],
            'HasTime' => (int) $row['has_time'] === 1,
            'Time' => (int) $row['has_time'] === 1 ? substr((string) $row['plan_time'], 0, 5) : '',
            'Tz' => (string) $row['tz'],
            'DueUtc' => (string) $row['due_utc'],
            'OverdueUtc' => (string) $row['overdue_utc'],
            'PastDue' => in_array($status, self::OPEN, true) && $now >= (string) $row['overdue_utc'],
            'Caption' => (string) $row['caption'],
            'Notes' => (string) $row['notes'],
            'Details' => self::cleanDetails((string) $row['type'], self::decodeDetails((string) $row['details'])),
            'ImageElsewhere' => (int) $row['image_elsewhere'] === 1,
            'ReadyProblems' => (string) $row['type'] === 'social'
                ? self::readyProblems((string) $row['caption'], array_column($channels, 'Platform'), $usable, (int) $row['image_elsewhere'] === 1)
                : [],
            'AssigneeId' => $assignee,
            'AssigneePersona' => $this->personaOf($assignee),
            'AssigneeLost' => $assignee > 0 && Ork3::$Lib->impaccess->roleFor($assignee, $k, $p) === null,
            'CampaignId' => (int) $row['imp_plan_campaign_id'],
            'CampaignName' => $campaign === null ? '' : (string) $campaign['name'],
            'CampaignColor' => $campaign === null ? '' : (string) $campaign['color'],
            'CampaignHashtags' => $campaign === null ? [] : array_values(array_filter(preg_split('/\s+/', trim((string) $campaign['hashtags'])) ?: [], static fn (string $h): bool => $h !== '')),
            'EventId' => (int) $row['event_id'],
            'EventDetailId' => (int) $row['event_calendardetail_id'],
            'AnchorDate' => (string) $row['anchor_date'] === self::NO_DATE ? '' : (string) $row['anchor_date'],
            'AnchorOffsetDays' => (int) $row['anchor_offset_days'],
            'AnchorName' => (string) $row['anchor_name'],
            'TemplateKey' => (string) $row['template_key'],
            'Event' => $this->eventOf($row),
            'FollowupDate' => (string) $row['followup_date'] === self::NO_DATE ? '' : (string) $row['followup_date'],
            'FollowupDone' => (int) $row['followup_done'] === 1,
            'Private' => (int) $row['is_private'] === 1,
            'AskShare' => (int) $row['ask_share'] === 1,
            'AskShareNote' => (string) $row['ask_share_note'],
            'ShareStats' => null,
            'SourceItemId' => (int) $row['source_item_id'],
            'SourceName' => $sourceName,
            'SeriesId' => (int) $row['imp_plan_series_id'],
            'OkRequestedBy' => (int) $row['ok_requested_by'],
            'ApprovedBy' => (int) $row['approved_by'],
            'ApprovedByPersona' => $this->personaOf((int) $row['approved_by']),
            'ApprovedAt' => (string) ($row['approved_at'] ?? ''),
            'SendbackNote' => (string) $row['sendback_note'],
            'Version' => (int) $row['version'],
            'CreatedBy' => (int) $row['created_by'],
            'CreatedByPersona' => $this->personaOf((int) $row['created_by']),
            'CreatedAt' => (string) $row['created_at'],
            'UpdatedBy' => (int) $row['updated_by'],
            'UpdatedByPersona' => $this->personaOf((int) $row['updated_by']),
            'UpdatedAt' => (string) $row['updated_at'],
            'Channels' => $channels,
            'Assets' => $assets,
            'Kit' => $kit,
        ];
    }

    /** Item.Event: null when unlinked; the anchor (or what the item remembers of it) with drift. */
    private function eventOf(array $row): ?array
    {
        $detailId = (int) $row['event_calendardetail_id'];
        if ($detailId <= 0) {
            return null;
        }
        $anchor = $this->anchor();
        $drift = $anchor->drift($row);
        $moved = $drift['Moved'] ? ['Old' => $drift['Old'], 'New' => $drift['New'], 'Days' => $drift['Days']] : null;
        $e = $anchor->visibleEvent($detailId, (int) $row['kingdom_id'], (int) $row['park_id']);
        return [
            'Name' => $e === null ? (string) $row['anchor_name'] : (string) $e['Name'],
            'Start' => $e === null ? '' : (string) $e['Start'],
            'End' => $e === null ? '' : (string) $e['End'],
            'Place' => $e === null ? '' : (string) $e['Place'],
            'Url' => $e === null ? '' : (string) $e['Url'],
            'Draft' => $e === null ? false : (bool) $e['Draft'],
            'Moved' => $moved,
            'Cancelled' => (bool) $drift['Cancelled'],
        ];
    }

    /**
     * Chips for item rows of [k,p] (§5.3 chip). With $list, the list extras
     * (CampaignName, EventName). A private row the actor can't open becomes
     * the reduced chip {Private, Date, Token, ScopeName}, or is left out when
     * $filtered. No scope check: the caller has already checked view at [k,p].
     *
     * @return list<array<string, mixed>>
     */
    public function chips(array $rows, int $k, int $p, string $now, bool $list = false, bool $filtered = false): array
    {
        if ($rows === []) {
            return [];
        }
        $px = DB_PREFIX;
        $ids = implode(',', array_map(static fn (array $r): int => (int) $r['imp_plan_item_id'], $rows));
        $channels = [];
        foreach ($this->rows(
            "SELECT ic.imp_plan_item_id, c.platform, c.name
               FROM {$px}imp_plan_item_channel ic
               JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
              WHERE ic.imp_plan_item_id IN ({$ids})
              ORDER BY c.sort_order, c.name, c.imp_plan_channel_id"
        ) as $c) {
            $channels[(int) $c['imp_plan_item_id']][] = [(string) $c['platform'], (string) $c['name']];
        }
        // An image counts when it is not gone and every library photo it
        // places is still active (a removed or hidden photo is not usable).
        $images = [];
        foreach ($this->rows(
            "SELECT a.imp_plan_item_id, a.imp_plan_asset_id FROM {$px}imp_plan_asset a
              WHERE a.imp_plan_item_id IN ({$ids}) AND a.kind = 'image' AND a.gone = 0
                AND NOT EXISTS (SELECT 1 FROM {$px}imp_plan_asset_photo ap
                                  LEFT JOIN {$px}imp_photo ph ON ph.imp_photo_id = ap.imp_photo_id
                                 WHERE ap.imp_plan_asset_id = a.imp_plan_asset_id
                                   AND (ph.imp_photo_id IS NULL OR ph.status <> 'active'))"
        ) as $a) {
            $images[(int) $a['imp_plan_item_id']] = true;
        }
        $token = ImpAccess::scopeToken($k, $p);
        $scopeName = $this->scopeName($k, $p);
        $personas = [];
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['imp_plan_item_id'];
            $private = (int) $r['is_private'] === 1;
            if (!$this->canSeeItem($r, $k, $p)) {
                if (!$filtered) {
                    $out[] = ['Private' => true, 'Date' => (string) $r['plan_date'], 'Token' => $token, 'ScopeName' => $scopeName];
                }
                continue;
            }
            $assignee = (int) $r['assignee_id'];
            if ($assignee > 0 && !isset($personas[$assignee])) {
                $personas[$assignee] = $this->personaOf($assignee);
            }
            $status = (string) $r['status'];
            $chip = [
                'ItemId' => $id,
                'Token' => $token,
                'ScopeName' => $scopeName,
                'Type' => (string) $r['type'],
                'Title' => (string) $r['title'],
                'Status' => $status,
                'Date' => (string) $r['plan_date'],
                'HasTime' => (int) $r['has_time'] === 1,
                'Time' => (int) $r['has_time'] === 1 ? substr((string) $r['plan_time'], 0, 5) : '',
                'Tz' => (string) $r['tz'],
                'DueUtc' => (string) $r['due_utc'],
                'OverdueUtc' => (string) $r['overdue_utc'],
                'PastDue' => in_array($status, self::OPEN, true) && $now >= (string) $r['overdue_utc'],
                'AssigneeId' => $assignee,
                'AssigneePersona' => $assignee > 0 ? $personas[$assignee] : '',
                'Mine' => $assignee > 0 && $assignee === $this->actor,
                'CampaignId' => (int) $r['imp_plan_campaign_id'],
                'EventDetailId' => (int) $r['event_calendardetail_id'],
                'Platforms' => array_values(array_unique(array_column($channels[$id] ?? [], 0))),
                'ChannelNames' => array_column($channels[$id] ?? [], 1),
                'HasImage' => isset($images[$id]),
                'Next' => self::nextStep((string) $r['type'], $status, (string) $r['caption'], array_column($channels[$id] ?? [], 0), isset($images[$id]) ? 1 : 0, (int) $r['image_elsewhere'] === 1),
                'Private' => $private,
                'AskShare' => (int) $r['ask_share'] === 1,
                'SourceItemId' => (int) $r['source_item_id'],
            ];
            if ($list) {
                $chip['CampaignName'] = (string) ($r['campaign_name'] ?? '');
                $chip['EventName'] = (string) $r['anchor_name'];
            }
            $out[] = $chip;
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Roll-up and Press Kit helpers
    // -----------------------------------------------------------------------

    /**
     * $uid reads the item through the roll-up: it is not private, its own
     * scope has IMP on, and $uid has a role at an ancestor scope (not the
     * item's own) where IMP is on.
     */
    private function readsThroughRollup(array $row, int $uid): bool
    {
        if ($uid <= 0 || (int) $row['is_private'] === 1) {
            return false;
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        $access = Ork3::$Lib->impaccess;
        if (!$access->isEnabled($k, $p)) {
            return false;
        }
        foreach (array_slice($access->ancestors($k, $p), 1) as [$ak, $ap]) {
            if ((int) $access->checkScopeAt($uid, (int) $ak, (int) $ap, ImpAccess::NEED_VIEW)['Status'] === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The item is an ask to share offered to [k,p]: ask_share set, not
     * private, its scope an ancestor of [k,p] (not [k,p] itself) where IMP
     * is on.
     */
    private function isAskFor(array $row, int $k, int $p): bool
    {
        if ((int) $row['ask_share'] !== 1 || (int) $row['is_private'] === 1) {
            return false;
        }
        $rk = (int) $row['kingdom_id'];
        $rp = (int) $row['park_id'];
        $access = Ork3::$Lib->impaccess;
        if (!$access->isEnabled($rk, $rp)) {
            return false;
        }
        foreach (array_slice($access->ancestors($k, $p), 1) as [$ak, $ap]) {
            if ((int) $ak === $rk && (int) $ap === $rp) {
                return true;
            }
        }
        return false;
    }

    /**
     * $uid may open the item as a suggestion (PL-S1): it is an ask offered to
     * one of the scopes where $uid holds a role (and IMP is on).
     */
    private function suggestsTo(array $row, int $uid): bool
    {
        if ($uid <= 0 || (int) $row['ask_share'] !== 1 || (int) $row['is_private'] === 1) {
            return false;
        }
        $access = Ork3::$Lib->impaccess;
        foreach ($access->myScopes($uid) as $s) {
            $sk = (int) $s['kingdom_id'];
            $sp = (int) $s['park_id'];
            if (!empty($s['enabled']) && $this->isAskFor($row, $sk, $sp)
                && (int) $access->checkScopeAt($uid, $sk, $sp, ImpAccess::NEED_VIEW)['Status'] === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * ShareStats for an ask at [k,0] or Amtgard: the direct child scopes
     * (a kingdom's active parks and its principalities where IMP is on;
     * Amtgard's kingdoms and principalities where IMP is on), and which of
     * them have a Posted copy — a principality or kingdom counts when a copy
     * anywhere inside it is Posted.
     *
     * @return array{Shared:int, Of:int, Missing:list<string>}
     */
    private function shareStatsOf(array $row): array
    {
        $px = DB_PREFIX;
        $k = (int) $row['kingdom_id'];
        $children = [];   // [kingdom_id, park_id, name]
        if ($k > 0) {
            foreach ($this->rows(
                "SELECT park_id, name FROM {$px}park WHERE kingdom_id = :k AND active = 'Active' ORDER BY name",
                ['k' => $k]
            ) as $r) {
                $children[] = [$k, (int) $r['park_id'], (string) $r['name']];
            }
            $kingdoms = $this->rows(
                "SELECT kc.kingdom_id, kc.name FROM {$px}kingdom kc
                  WHERE kc.parent_kingdom_id = :k AND kc.kingdom_id <> :k2 AND kc.active = 'Active'
                    AND EXISTS (SELECT 1 FROM {$px}imp_enabled e WHERE e.kingdom_id = kc.kingdom_id)
                  ORDER BY kc.name",
                ['k' => $k, 'k2' => $k]
            );
        } else {
            $kingdoms = $this->rows(
                "SELECT kc.kingdom_id, kc.name FROM {$px}kingdom kc
                  WHERE kc.kingdom_id > 0 AND kc.active = 'Active'
                    AND EXISTS (SELECT 1 FROM {$px}imp_enabled e WHERE e.kingdom_id = kc.kingdom_id)
                  ORDER BY kc.name"
            );
        }
        foreach ($kingdoms as $r) {
            $children[] = [(int) $r['kingdom_id'], 0, (string) $r['name']];
        }
        $postedParks = [];
        $postedKingdoms = [];
        foreach ($this->rows(
            "SELECT DISTINCT kingdom_id, park_id FROM {$px}imp_plan_item WHERE source_item_id = :s AND status = 'posted'",
            ['s' => (int) $row['imp_plan_item_id']]
        ) as $r) {
            $postedKingdoms[(int) $r['kingdom_id']] = true;
            if ((int) $r['park_id'] > 0) {
                $postedParks[(int) $r['park_id']] = true;
            }
        }
        $shared = 0;
        $missing = [];
        foreach ($children as [$ck, $cp, $name]) {
            $done = $cp > 0 ? isset($postedParks[$cp]) : isset($postedKingdoms[$ck]);
            if ($done) {
                $shared++;
            } elseif (count($missing) < self::MISSING_MAX) {
                $missing[] = trim($name);
            }
        }
        return ['Shared' => $shared, 'Of' => count($children), 'Missing' => $missing];
    }

    /**
     * Read-only chips for the child scopes of [k,0] dated in [$from, $to],
     * soonest first, at most 600 ($mode 'children' | 'all'; see calendar()).
     * A private item is the reduced chip unless it opens for the actor.
     *
     * @return array{0: list<array<string, mixed>>, 1: bool} [chips, truncated]
     */
    private function rollupChips(int $k, string $mode, string $from, string $to, string $now): array
    {
        $px = DB_PREFIX;
        $bind = ['f' => $from, 't' => $to];
        if ($k > 0) {
            $where = "((i.kingdom_id = :rk AND i.park_id > 0)
                       OR i.kingdom_id IN (SELECT kc.kingdom_id FROM {$px}kingdom kc
                                            WHERE kc.parent_kingdom_id = :rk2 AND kc.kingdom_id <> :rk3))";
            $bind += ['rk' => $k, 'rk2' => $k, 'rk3' => $k];
        } else {
            $where = $mode === 'all' ? 'i.kingdom_id > 0' : 'i.kingdom_id > 0 AND i.park_id = 0';
        }
        $rows = $this->rows(
            "SELECT i.* FROM {$px}imp_plan_item i
              WHERE {$where}
                AND i.plan_date BETWEEN :f AND :t
                AND EXISTS (SELECT 1 FROM {$px}imp_enabled e WHERE e.kingdom_id = i.kingdom_id)
              ORDER BY i.plan_date, i.has_time, i.plan_time, i.imp_plan_item_id
              LIMIT " . (self::CALENDAR_MAX + 1),
            $bind
        );
        $truncated = count($rows) > self::CALENDAR_MAX;
        $rows = array_slice($rows, 0, self::CALENDAR_MAX);
        // chips() works one scope at a time and keeps row order (unfiltered),
        // so chip each scope's rows and put them back in date order.
        $groups = [];
        foreach ($rows as $i => $r) {
            $groups[(int) $r['kingdom_id'] . ':' . (int) $r['park_id']][$i] = $r;
        }
        $out = [];
        foreach ($groups as $key => $group) {
            [$gk, $gp] = array_map('intval', explode(':', (string) $key));
            $chips = $this->chips(array_values($group), $gk, $gp, $now);
            foreach (array_keys($group) as $n => $i) {
                $out[$i] = $chips[$n];
            }
        }
        ksort($out);
        return [array_values($out), $truncated];
    }

    /** @return array<int, string> kit item id => label, in link order */
    private function kitLabels(int $itemId): array
    {
        $out = [];
        foreach ($this->rows(
            'SELECT kit_item_id, label FROM ' . DB_PREFIX . 'imp_plan_item_kit WHERE imp_plan_item_id = :id ORDER BY added_at, kit_item_id',
            ['id' => $itemId]
        ) as $r) {
            $out[(int) $r['kit_item_id']] = (string) $r['label'];
        }
        return $out;
    }

    /** @return list<array{Id:int, Label:string}> Item.Kit */
    private function kitOf(int $itemId): array
    {
        $out = [];
        foreach ($this->kitLabels($itemId) as $id => $label) {
            $out[] = ['Id' => $id, 'Label' => $label];
        }
        return $out;
    }

    /** Insert or relabel one link row. */
    private function writeKit(int $itemId, int $kitItemId, string $label): bool
    {
        return $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'imp_plan_item_kit (imp_plan_item_id, kit_item_id, label, added_by, added_at)
             VALUES (:id, :kit, :label, :by, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE label = VALUES(label)',
            ['id' => $itemId, 'kit' => $kitItemId, 'label' => $label, 'by' => $this->actor]
        );
    }

    /** The Press Kit entry as the actor sees it (ImpPress::itemRef), or null. */
    private function kitRef(int $kitItemId): ?array
    {
        $press = new ImpPress();
        $press->setActor($this->actor);
        return $press->itemRef($kitItemId);
    }

    private static function kitLabel($v): string
    {
        $s = trim(is_scalar($v) ? (string) $v : '');
        return mb_substr($s, 0, self::KIT_LABEL_MAX);
    }

    /** 'Thu, Dec 17 · 7:00 PM' (timed) or 'Thu, Dec 17', from the wall-clock date and time. */
    private static function dateLabel(string $date, string $time): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false) {
            return '';
        }
        $label = $d->format('D, M j');
        $t = $time !== '' ? DateTimeImmutable::createFromFormat('!H:i', substr($time, 0, 5)) : false;
        return $t === false ? $label : $label . ' · ' . $t->format('g:i A');
    }

    // -----------------------------------------------------------------------
    // Collaborators
    // -----------------------------------------------------------------------

    private function anchor(): ImpPlanAnchor
    {
        $a = new ImpPlanAnchor();
        $a->setActor($this->actor);
        return $a;
    }

    private function reminder(): ImpPlanReminder
    {
        $r = new ImpPlanReminder();
        $r->setActor($this->actor);
        return $r;
    }

    /** @return array<int, array{Platform:string, Active:bool}> the scope's channels, archived included */
    private function scopeChannels(int $k, int $p): array
    {
        $ch = new ImpPlanChannel();
        $ch->setActor($this->actor);
        $r = $ch->listing($k, $p, true);
        $out = [];
        foreach ((array) ($r['Channels'] ?? []) as $c) {
            $out[(int) $c['ChannelId']] = ['Platform' => (string) $c['Platform'], 'Active' => (bool) $c['Active']];
        }
        return $out;
    }

    /** @param list<int> $channelIds @return list<string> their platform keys */
    private function platformsOf(array $channelIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $channelIds), static fn (int $i): bool => $i > 0));
        if ($ids === []) {
            return [];
        }
        return array_map(
            static fn (array $r): string => (string) $r['platform'],
            $this->rows('SELECT platform FROM ' . DB_PREFIX . 'imp_plan_channel WHERE imp_plan_channel_id IN (' . implode(',', $ids) . ')')
        );
    }

    private function usableImages(int $itemId): int
    {
        $n = 0;
        foreach ((new ImpPlanAsset())->forItem($itemId) as $a) {
            if ($a['Kind'] === 'image' && !$a['Blocked']) {
                $n++;
            }
        }
        return $n;
    }

    /** @return list<string> */
    private static function parkTables(): array
    {
        return [
            'imp_plan_setting', 'imp_plan_channel', 'imp_plan_campaign', 'imp_plan_item',
            'imp_plan_series', 'imp_plan_log', 'imp_plan_dismissal', 'imp_plan_feed',
        ];
    }

    // -----------------------------------------------------------------------
    // Static helpers
    // -----------------------------------------------------------------------

    private static function familyOf(string $type): string
    {
        return $type === 'social' ? 'post' : 'task';
    }

    /** A valid zone name for $tz, else 'UTC'. */
    private static function zoneName(string $tz): string
    {
        $tz = trim($tz);
        if ($tz === '' || preg_match('#^[A-Za-z][A-Za-z0-9_+\-]*(/[A-Za-z0-9_+\-]+){0,2}$#', $tz) !== 1) {
            return 'UTC';
        }
        try {
            return (new DateTimeZone($tz))->getName();
        } catch (Throwable $e) {
            return 'UTC';
        }
    }

    /** 'H:i' from 'H:i' or 'H:i:s'; null when it is not a time. */
    private static function hhmm(string $t): ?string
    {
        return preg_match('/^((?:[01]\d|2[0-3]):[0-5]\d)(?::[0-5]\d)?$/', trim($t), $m) === 1 ? $m[1] : null;
    }

    private static function decodeDetails(string $json): array
    {
        $d = json_decode($json, true);
        return is_array($d) ? $d : [];
    }

    private static function str($v): string
    {
        return is_scalar($v) && !is_bool($v) ? (string) $v : '';
    }

    private static function flag($v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v)) {
            return $v === 1;
        }
        return is_string($v) && in_array(strtolower(trim($v)), ['1', 'true', 'on', 'yes'], true);
    }
}
