<?php

require_once __DIR__ . '/imp_plan_base.php';

/**
 * Marketing Planner campaigns (planner-design §5.5, spec PL-M9): a named push
 * with a goal, an optional target, a date range, a color, hashtags, an owner
 * and linked event occurrences. The campaign page shows its items with
 * counts by status, the channel mix and the gaps (runs of at least seven
 * quiet days); after the end date it asks how it went (the retro note and
 * the result against the target); Copy campaign re-dates every item by its
 * offset from a new start, for next year's edition.
 *
 * Campaigns belong to the scope: any member creates and edits; deleting is
 * for the creator or a manager, and keeps the items (they lose the link).
 * A member of an ancestor scope reads a campaign but does not edit it
 * (Access 'read'); private items reach readers as a reduced chip
 * {Private, Date} (Ruling A11).
 *
 * Content saves carry the version the editor loaded and a stale one is
 * refused with Conflict (Ruling A9). Every write is logged in
 * ork_imp_plan_log under entity 'campaign'.
 *
 * results() (PL-S9) shows what the ORK already knows, as counts only:
 * attendance at the linked events and first-time players at the scope,
 * against the same range a year earlier.
 */
class ImpPlanCampaign
{
    use ImpPlanBase;

    public const GAP_DAYS = 7;

    public const NAME_MAX = 120;
    public const GOAL_MAX = 200;
    public const UNIT_MAX = 40;
    public const RETRO_MAX = 2000;
    public const HASHTAGS_MAX = 10;
    public const EVENTS_MAX = 20;
    public const SPAN_MAX_DAYS = 366;
    public const DEFAULT_COLOR = '#14285a';

    /** Upper bound for a target or result: a number a group could really reach. */
    private const VALUE_MAX = 1000000;
    /** The hashtags column is VARCHAR(255). */
    private const HASHTAGS_CHARS = 255;
    /** Items one Copy campaign will carry. */
    private const COPY_MAX = 500;
    /** Items one campaign page shows. */
    private const ITEMS_MAX = 500;
    private const NO_DATE = '1000-01-01';
    private const NO_DATETIME = '1000-01-01 00:00:00';
    private const DEFAULT_TIME = '18:00';
    /** Seconds the first-timer counts stay in Ghettocache. */
    private const RESULTS_CACHE_SECONDS = 1800;

    /** Per-call cache of exact-team answers. @var array<string, bool> */
    private array $exactTeam = [];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    public function setActor(int $uid): void
    {
        $this->actor = $uid;
        $this->exactTeam = [];
    }

    // -----------------------------------------------------------------------
    // Writes
    // -----------------------------------------------------------------------

    /**
     * Need view at [k,p]. Create (CampaignId 0 or absent) or update a
     * campaign of [k,p]. $in: Name (required, ≤120), Goal (≤200), TargetValue
     * (≥0), TargetUnit (≤40), StartDate, EndDate (on or after the start; a
     * year at most), Color (#rrggbb; default navy), Hashtags (list or
     * space-separated; '#' optional; each A–Z a–z 0–9 _ up to 60, at most 10),
     * OwnerId (someone with Marketing access here, 0 = nobody),
     * EventDetailIds (at most 20 occurrences visible from [k,p] as anchors;
     * links already stored are kept without a new check). On update an
     * absent key keeps its value and a stale $version is refused with
     * Conflict (By, At, Version) unless $force. → CampaignId, Version.
     */
    public function save(int $k, int $p, array $in, int $version = 0, bool $force = false): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $id = is_numeric($in['CampaignId'] ?? 0) ? (int) ($in['CampaignId'] ?? 0) : -1;
        if ($id < 0) {
            return $this->fail('Unknown campaign.');
        }
        $px = DB_PREFIX;
        $old = null;
        if ($id > 0) {
            $old = $this->row(
                "SELECT * FROM {$px}imp_plan_campaign WHERE imp_plan_campaign_id = :id AND kingdom_id = :k AND park_id = :p",
                ['id' => $id, 'k' => $k, 'p' => $p]
            );
            if ($old === null) {
                return $this->fail('Unknown campaign.');
            }
        }
        $links = $old === null ? [] : $this->linkedEvents($id);
        $prep = $this->prepare($in, $old, $links, $k, $p);
        if (isset($prep['Error'])) {
            return $this->fail($prep['Error']);
        }
        $cols = $prep['cols'];
        $events = $prep['events'];   // null = unchanged; else [detailId => eventId]
        $now = gmdate('Y-m-d H:i:s');

        $this->db->BeginTrans();
        try {
            if ($old === null) {
                $cols += [
                    'kingdom_id' => $k, 'park_id' => $p, 'retro_note' => '', 'version' => 1,
                    'created_by' => $this->actor, 'created_at' => $now, 'updated_by' => $this->actor, 'updated_at' => $now,
                ];
                $id = $this->insertCampaign($cols);
                $ok = $id > 0 && $this->writeEvents($id, $events ?? []);
                if ($ok) {
                    $this->planLog('campaign', $id, 'campaign_create', ['title' => $cols['name']], $k, $p);
                }
                if (!$ok || !$this->db->CommitTrans()) {
                    $this->db->RollbackTrans();
                    return $this->fail("The campaign couldn't be saved. Please try again.");
                }
                return $this->ok(['CampaignId' => $id, 'Version' => 1]);
            }

            $row = $this->row("SELECT * FROM {$px}imp_plan_campaign WHERE imp_plan_campaign_id = :id FOR UPDATE", ['id' => $id]);
            if ($row === null) {
                $this->db->RollbackTrans();
                return $this->fail('Unknown campaign.');
            }
            $current = (int) $row['version'];
            if ($version !== $current && !$force) {
                $this->db->RollbackTrans();
                return $this->conflict($row);
            }
            $changed = [];
            foreach ($cols as $c => $v) {
                if ((string) $row[$c] !== (string) $v) {
                    $changed[$c] = $v;
                }
            }
            $eventsChanged = $events !== null && array_keys($events) != array_keys($links);
            if ($changed === [] && !$eventsChanged) {
                $this->db->RollbackTrans();
                return $this->ok(['CampaignId' => $id, 'Version' => $current]);
            }
            $ok = $this->updateCampaign($id, $changed) && (!$eventsChanged || $this->writeEvents($id, $events));
            if ($ok) {
                $fields = array_keys($changed);
                if ($eventsChanged) {
                    $fields[] = 'events';
                }
                $this->planLog('campaign', $id, 'campaign_update', ['title' => (string) $cols['name'], 'fields' => $fields], $k, $p);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The campaign couldn't be saved. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanCampaign::save: ' . $e->getMessage());
            return $this->fail("The campaign couldn't be saved. Please try again.");
        }
        return $this->ok(['CampaignId' => $id, 'Version' => $current + 1]);
    }

    /**
     * The campaign's creator or a manager of its scope. The items stay and
     * lose the link (imp_plan_campaign_id = 0); the event links go. The log
     * row (with the name) outlives the campaign. → CampaignId.
     */
    public function delete(int $campaignId): array
    {
        [$row, $refusal] = $this->editable($campaignId);
        if ($refusal !== null) {
            return $refusal;
        }
        if (!$this->canDelete($row)) {
            return $this->denied('Only the person who made this campaign or an officer can delete it.');
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        $px = DB_PREFIX;
        $bind = ['id' => $campaignId];
        $this->db->BeginTrans();
        try {
            $locked = $this->row("SELECT imp_plan_campaign_id FROM {$px}imp_plan_campaign WHERE imp_plan_campaign_id = :id FOR UPDATE", $bind);
            if ($locked === null) {
                $this->db->RollbackTrans();
                return $this->fail('That campaign could not be found.');
            }
            $ok = $this->exec("UPDATE {$px}imp_plan_item SET imp_plan_campaign_id = 0 WHERE imp_plan_campaign_id = :id", $bind)
                && $this->exec("DELETE FROM {$px}imp_plan_campaign_event WHERE imp_plan_campaign_id = :id", $bind)
                && $this->exec("DELETE FROM {$px}imp_plan_campaign WHERE imp_plan_campaign_id = :id", $bind);
            if ($ok) {
                $this->planLog('campaign', $campaignId, 'campaign_delete', ['title' => (string) $row['name'], 'name' => (string) $row['name']], $k, $p);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The campaign couldn't be deleted. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanCampaign::delete: ' . $e->getMessage());
            return $this->fail("The campaign couldn't be deleted. Please try again.");
        }
        return $this->ok(['CampaignId' => $campaignId]);
    }

    /**
     * "How did it go?" Any member of the campaign's scope, only after its end
     * date (UTC today > EndDate). $note: the retro note (≤2000, replaces the
     * stored one; empty leaves the stored note as it is, so a result-only
     * save keeps an earlier note); $result: the actual result against the
     * target, null to leave it as it is. A result stamps result_at. Both
     * empty is refused. → CampaignId, Version.
     */
    public function saveRetro(int $campaignId, string $note, ?int $result): array
    {
        [$row, $refusal] = $this->editable($campaignId);
        if ($refusal !== null) {
            return $refusal;
        }
        $today = gmdate('Y-m-d');
        if ($today <= (string) $row['end_date']) {
            return $this->fail('You can say how it went once the campaign has ended.');
        }
        $note = $this->clip($note, self::RETRO_MAX);
        if ($result !== null && ($result < 0 || $result > self::VALUE_MAX)) {
            return $this->fail('Enter the result as a whole number of zero or more.');
        }
        if ($note === '' && $result === null) {
            return $this->fail('Write how it went, or enter the result.');
        }
        $cols = [];
        if ($note !== '') {
            $cols['retro_note'] = $note;
        }
        if ($result !== null) {
            $cols['result_value'] = $result;
            $cols['result_at'] = gmdate('Y-m-d H:i:s');
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        if (!$this->updateCampaign($campaignId, $cols)) {
            return $this->fail("The note couldn't be saved. Please try again.");
        }
        $this->planLog('campaign', $campaignId, 'campaign_retro', ['title' => (string) $row['name'], 'result' => $result], $k, $p);
        $v = $this->row('SELECT version FROM ' . DB_PREFIX . 'imp_plan_campaign WHERE imp_plan_campaign_id = :id', ['id' => $campaignId]);
        return $this->ok(['CampaignId' => $campaignId, 'Version' => $v === null ? 0 : (int) $v['version']]);
    }

    /**
     * Copy campaign: any member of the campaign's scope. A new campaign of
     * the same length starting $newStart, named $newName or "{Name} (copy)",
     * with the goal, target, color, hashtags and owner (when they still have
     * access); copied_from_id points back. Event links are dropped (next
     * year's event is a different occurrence) and the retro note starts
     * empty: the source's note comes back as RetroNote for the page to show.
     *
     * Every item of the campaign is copied with Duplicate semantics, dated by
     * its offset from the old start: content, active channels with their
     * captions, details, privacy and ask-to-share; status back to Draft / To
     * do; no posted states, attachments, Press Kit links, approval, series,
     * template key or event link. An assignee who still has access stays.
     * A private item the copier can't open is left out (counted in Skipped).
     * → CampaignId, Items, Skipped, RetroNote.
     */
    public function copy(int $campaignId, string $newStart, string $newName = ''): array
    {
        [$src, $refusal] = $this->editable($campaignId);
        if ($refusal !== null) {
            return $refusal;
        }
        $k = (int) $src['kingdom_id'];
        $p = (int) $src['park_id'];
        $newStart = trim($newStart);
        if (!$this->validDate($newStart)) {
            return $this->fail('Choose a start date.');
        }
        $shift = self::daysBetween((string) $src['start_date'], $newStart);
        $newEnd = self::addDays((string) $src['end_date'], $shift);
        if (!$this->validDate($newEnd)) {
            return $this->fail('Choose a start date.');
        }
        $name = $this->clip($newName, self::NAME_MAX);
        if ($name === '') {
            $name = $this->clip((string) $src['name'] . ' (copy)', self::NAME_MAX);
        }
        $px = DB_PREFIX;
        $items = $this->rows(
            "SELECT * FROM {$px}imp_plan_item
              WHERE imp_plan_campaign_id = :c AND kingdom_id = :k AND park_id = :p
              ORDER BY plan_date, has_time, plan_time, imp_plan_item_id
              LIMIT " . (self::COPY_MAX + 1),
            ['c' => $campaignId, 'k' => $k, 'p' => $p]
        );
        if (count($items) > self::COPY_MAX) {
            return $this->fail('This campaign has more than ' . self::COPY_MAX . ' items, too many to copy at once.');
        }
        $owner = (int) $src['owner_id'];
        if ($owner > 0 && Ork3::$Lib->impaccess->roleFor($owner, $k, $p) === null) {
            $owner = 0;
        }
        $now = gmdate('Y-m-d H:i:s');
        $defaultTime = $this->defaultTime($k, $p);
        $access = [];
        $skipped = 0;
        $copied = 0;

        $this->db->BeginTrans();
        try {
            $newId = $this->insertCampaign([
                'kingdom_id' => $k,
                'park_id' => $p,
                'name' => $name,
                'goal' => (string) $src['goal'],
                'target_value' => (int) $src['target_value'],
                'target_unit' => (string) $src['target_unit'],
                'start_date' => $newStart,
                'end_date' => $newEnd,
                'color' => (string) $src['color'],
                'hashtags' => (string) $src['hashtags'],
                'owner_id' => $owner,
                'retro_note' => '',
                'copied_from_id' => $campaignId,
                'version' => 1,
                'created_by' => $this->actor,
                'created_at' => $now,
                'updated_by' => $this->actor,
                'updated_at' => $now,
            ]);
            $ok = $newId > 0;
            foreach ($items as $r) {
                if (!$ok) {
                    break;
                }
                if (!$this->canSee($r)) {
                    $skipped++;
                    continue;
                }
                $assignee = (int) $r['assignee_id'];
                if ($assignee > 0) {
                    if (!isset($access[$assignee])) {
                        $access[$assignee] = Ork3::$Lib->impaccess->roleFor($assignee, $k, $p) !== null;
                    }
                    if (!$access[$assignee]) {
                        $assignee = 0;
                    }
                }
                $itemId = $this->copyItem($r, $shift, $newId, $assignee, $defaultTime, $now);
                $ok = $itemId > 0;
                if ($ok) {
                    $copied++;
                    $this->planLog('item', $itemId, 'create', [
                        'title' => (string) $r['title'], 'type' => (string) $r['type'], 'copy_of' => (int) $r['imp_plan_item_id'],
                    ], $k, $p);
                }
            }
            if ($ok) {
                $this->planLog('campaign', $newId, 'campaign_create', ['title' => $name, 'copy_of' => $campaignId, 'items' => $copied], $k, $p);
            }
            if (!$ok || !$this->db->CommitTrans()) {
                $this->db->RollbackTrans();
                return $this->fail("The campaign couldn't be copied. Please try again.");
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpPlanCampaign::copy: ' . $e->getMessage());
            return $this->fail("The campaign couldn't be copied. Please try again.");
        }
        return $this->ok([
            'CampaignId' => $newId,
            'Items' => $copied,
            'Skipped' => $skipped,
            'RetroNote' => (string) $src['retro_note'],
        ]);
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /**
     * One campaign for its page. → Campaign (planner-design §5.5 shape),
     * Access ('edit' with a role at the campaign's scope; 'read' for a member
     * of an ancestor scope while IMP is on for the campaign's scope).
     * Items: §5.3 chips (the same keys and meanings as ImpPlanItem's
     * calendar chips; PastDue against $nowUtc); a private item the actor
     * can't open is the reduced chip {Private, Date, Token, ScopeName}.
     * Counts: Planned (every item, as every item shows as a chip), Posted
     * (posted + done), Skipped, Open; ChannelMix: channels of the items. A
     * private item the actor can't open counts only in Planned and is not
     * in ChannelMix (Ruling A11: its status and channels stay with its team).
     * Gaps: runs of GAP_DAYS or more quiet days inside the range (skipped
     * items don't fill a day; a private item the actor can't open always
     * does, so the gaps don't give its status away). RetroDue: today (UTC,
     * $nowUtc) is after the end and neither a note nor a result has been
     * saved.
     */
    public function get(int $campaignId, ?string $nowUtc = null): array
    {
        $row = $campaignId > 0 ? $this->loadRow($campaignId) : null;
        if ($row === null) {
            return $this->fail('That campaign could not be found.');
        }
        [$access, $refusal] = $this->accessOf($row);
        if ($refusal !== null) {
            return $refusal;
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        $id = (int) $row['imp_plan_campaign_id'];
        $now = $this->nowUtc($nowUtc);
        $today = substr($now, 0, 10);
        $px = DB_PREFIX;

        $rows = $this->rows(
            "SELECT * FROM {$px}imp_plan_item
              WHERE imp_plan_campaign_id = :c AND kingdom_id = :k AND park_id = :p
              ORDER BY plan_date, has_time, plan_time, imp_plan_item_id",
            ['c' => $id, 'k' => $k, 'p' => $p]
        );
        $counts = ['Planned' => 0, 'Posted' => 0, 'Skipped' => 0, 'Open' => 0];
        $dates = [];
        $openIds = [];
        foreach ($rows as $r) {
            $st = (string) $r['status'];
            $counts['Planned']++;
            if (!$this->canSee($r)) {
                $dates[] = (string) $r['plan_date'];
                continue;
            }
            $openIds[] = (int) $r['imp_plan_item_id'];
            if (in_array($st, ImpPlanItem::LOCKED, true)) {
                $counts['Posted']++;
            } elseif ($st === 'skipped') {
                $counts['Skipped']++;
            } elseif (in_array($st, ImpPlanItem::OPEN, true)) {
                $counts['Open']++;
            }
            if ($st !== 'skipped') {
                $dates[] = (string) $r['plan_date'];
            }
        }

        $mix = [];
        $openList = implode(',', $openIds);
        foreach ($openIds === [] ? [] : $this->rows(
            "SELECT c.imp_plan_channel_id, c.name, c.platform, COUNT(*) AS n
               FROM {$px}imp_plan_item i
               JOIN {$px}imp_plan_item_channel ic ON ic.imp_plan_item_id = i.imp_plan_item_id
               JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
              WHERE i.imp_plan_campaign_id = :c AND i.kingdom_id = :k AND i.park_id = :p
                AND i.imp_plan_item_id IN ({$openList})
              GROUP BY c.imp_plan_channel_id, c.name, c.platform
              ORDER BY n DESC, c.name, c.imp_plan_channel_id",
            ['c' => $id, 'k' => $k, 'p' => $p]
        ) as $m) {
            $mix[] = [
                'ChannelId' => (int) $m['imp_plan_channel_id'],
                'Name' => (string) $m['name'],
                'Platform' => (string) $m['platform'],
                'Count' => (int) $m['n'],
            ];
        }

        $gaps = [];
        foreach (self::gaps((string) $row['start_date'], (string) $row['end_date'], $dates) as $g) {
            $gaps[] = ['From' => $g['from'], 'To' => $g['to'], 'Days' => $g['days']];
        }

        $copiedFrom = (int) $row['copied_from_id'];
        $source = $copiedFrom > 0
            ? $this->row(
                "SELECT name, retro_note FROM {$px}imp_plan_campaign WHERE imp_plan_campaign_id = :id AND kingdom_id = :k AND park_id = :p",
                ['id' => $copiedFrom, 'k' => $k, 'p' => $p]
            )
            : null;
        $owner = (int) $row['owner_id'];
        $hasResult = $row['result_at'] !== null && (string) $row['result_at'] !== '';

        return $this->ok([
            'Campaign' => [
                'CampaignId' => $id,
                'Token' => ImpAccess::scopeToken($k, $p),
                'Name' => (string) $row['name'],
                'Goal' => (string) $row['goal'],
                'TargetValue' => (int) $row['target_value'],
                'TargetUnit' => (string) $row['target_unit'],
                'StartDate' => (string) $row['start_date'],
                'EndDate' => (string) $row['end_date'],
                'Color' => (string) $row['color'],
                'Hashtags' => self::hashtagList((string) $row['hashtags']),
                'OwnerId' => $owner,
                'OwnerPersona' => $this->personaOf($owner),
                'RetroNote' => (string) $row['retro_note'],
                'ResultValue' => $hasResult ? (int) $row['result_value'] : null,
                'ResultAt' => $hasResult ? (string) $row['result_at'] : '',
                'CopiedFromId' => $source !== null ? $copiedFrom : 0,
                'CopiedFromName' => $source !== null ? (string) $source['name'] : '',
                'CopiedFromRetro' => $source !== null ? (string) $source['retro_note'] : '',
                'Version' => (int) $row['version'],
                'CanDelete' => $access === 'edit' && $this->canDelete($row),
                'Events' => $this->eventsOf($id),
                'Items' => $this->chips(array_slice($rows, 0, self::ITEMS_MAX), $k, $p, $now),
                'Counts' => $counts,
                'ChannelMix' => $mix,
                'Gaps' => $gaps,
                'RetroDue' => self::retroDue($row, $today),
            ],
            'Access' => $access,
        ]);
    }

    /**
     * Need view. [k,p]'s campaigns: running first (soonest start), then
     * upcoming (soonest start), then ended (latest end first). → Campaigns:
     * [{CampaignId, Name, Goal, StartDate, EndDate, Color, OwnerPersona,
     * Counts, State ('upcoming'|'running'|'ended'), RetroDue}]. Counts
     * follow get(): a private item the actor can't open counts only in
     * Planned.
     */
    public function listing(int $k, int $p, ?string $nowUtc = null): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        $today = substr($this->nowUtc($nowUtc), 0, 10);
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT * FROM {$px}imp_plan_campaign WHERE kingdom_id = :k AND park_id = :p ORDER BY start_date, imp_plan_campaign_id",
            ['k' => $k, 'p' => $p]
        );
        if ($rows === []) {
            return $this->ok(['Campaigns' => []]);
        }
        // As in get(): a private item the actor can't open counts only in Planned.
        $team = $this->canSee(['is_private' => 1, 'created_by' => 0, 'assignee_id' => 0, 'kingdom_id' => $k, 'park_id' => $p]);
        $counts = [];
        foreach ($this->rows(
            "SELECT imp_plan_campaign_id, status,
                    (is_private = 1 AND created_by <> :ua AND assignee_id <> :ub) AS hidden,
                    COUNT(*) AS n
               FROM {$px}imp_plan_item
              WHERE kingdom_id = :k AND park_id = :p AND imp_plan_campaign_id > 0
              GROUP BY imp_plan_campaign_id, status, hidden",
            ['k' => $k, 'p' => $p, 'ua' => $this->actor, 'ub' => $this->actor]
        ) as $c) {
            $cid = (int) $c['imp_plan_campaign_id'];
            $counts[$cid] ??= ['Planned' => 0, 'Posted' => 0, 'Skipped' => 0, 'Open' => 0];
            $n = (int) $c['n'];
            $st = (string) $c['status'];
            $counts[$cid]['Planned'] += $n;
            if (!$team && (int) $c['hidden'] === 1) {
                continue;
            }
            if (in_array($st, ImpPlanItem::LOCKED, true)) {
                $counts[$cid]['Posted'] += $n;
            } elseif ($st === 'skipped') {
                $counts[$cid]['Skipped'] += $n;
            } elseif (in_array($st, ImpPlanItem::OPEN, true)) {
                $counts[$cid]['Open'] += $n;
            }
        }
        $personas = [];
        $groups = ['running' => [], 'upcoming' => [], 'ended' => []];
        foreach ($rows as $r) {
            $id = (int) $r['imp_plan_campaign_id'];
            $owner = (int) $r['owner_id'];
            if (!isset($personas[$owner])) {
                $personas[$owner] = $this->personaOf($owner);
            }
            $state = $today < (string) $r['start_date'] ? 'upcoming' : ($today > (string) $r['end_date'] ? 'ended' : 'running');
            $groups[$state][] = [
                'CampaignId' => $id,
                'Name' => (string) $r['name'],
                'Goal' => (string) $r['goal'],
                'StartDate' => (string) $r['start_date'],
                'EndDate' => (string) $r['end_date'],
                'Color' => (string) $r['color'],
                'OwnerPersona' => $personas[$owner],
                'Counts' => $counts[$id] ?? ['Planned' => 0, 'Posted' => 0, 'Skipped' => 0, 'Open' => 0],
                'State' => $state,
                'RetroDue' => self::retroDue($r, $today),
            ];
        }
        usort($groups['ended'], static fn (array $a, array $b): int => [$b['EndDate'], $b['CampaignId']] <=> [$a['EndDate'], $a['CampaignId']]);
        return $this->ok(['Campaigns' => array_merge($groups['running'], $groups['upcoming'], $groups['ended'])]);
    }

    /**
     * Need view. The campaign bands for [k,p]'s calendar: campaigns that
     * overlap [$from, $to] (a year at most), by start. → Bands: [{CampaignId,
     * Name, Color, StartDate, EndDate}].
     */
    public function bands(int $k, int $p, string $from, string $to): array
    {
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] !== 0) {
            return $gate;
        }
        if (!$this->validDate($from) || !$this->validDate($to) || $to < $from) {
            return $this->fail('Choose a valid date range.');
        }
        if (self::daysBetween($from, $to) > self::SPAN_MAX_DAYS) {
            return $this->fail('Choose a range of a year or less.');
        }
        $out = [];
        foreach ($this->rows(
            'SELECT imp_plan_campaign_id, name, color, start_date, end_date FROM ' . DB_PREFIX . 'imp_plan_campaign
              WHERE kingdom_id = :k AND park_id = :p AND start_date <= :t AND end_date >= :f
              ORDER BY start_date, imp_plan_campaign_id',
            ['k' => $k, 'p' => $p, 'f' => $from, 't' => $to]
        ) as $r) {
            $out[] = [
                'CampaignId' => (int) $r['imp_plan_campaign_id'],
                'Name' => (string) $r['name'],
                'Color' => (string) $r['color'],
                'StartDate' => (string) $r['start_date'],
                'EndDate' => (string) $r['end_date'],
            ];
        }
        return $this->ok(['Bands' => $out]);
    }

    /**
     * What the ORK saw (PL-S9), for anyone who may read the campaign (a role
     * at its scope, or at an ancestor scope). Counts only, never people.
     *
     * Started is true once today (UTC) is after StartDate; before that every
     * count is null and Through is ''. Through = the earlier of today and
     * EndDate. Attendance: players signed in at the linked occurrences (one
     * per player per occurrence); null when no event is linked.
     * FirstTimers: players whose first-ever attendance row anywhere falls in
     * [StartDate, Through] with a row at the scope in that range (park_id for
     * a park, kingdom_id for a kingdom or principality); null for Amtgard.
     * FirstTimersLastYear: the same for the range shifted back a year. The
     * first-timer counts are cached for 1800 s (Ghettocache).
     *
     * @return array{Status:int, Error:string, Started?:bool, Attendance?:?int, FirstTimers?:?int, FirstTimersLastYear?:?int, Through?:string}
     */
    public function results(int $campaignId, ?string $nowUtc = null): array
    {
        $row = $campaignId > 0 ? $this->loadRow($campaignId) : null;
        if ($row === null) {
            return $this->fail('That campaign could not be found.');
        }
        [, $refusal] = $this->accessOf($row);
        if ($refusal !== null) {
            return $refusal;
        }
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        $start = (string) $row['start_date'];
        $end = (string) $row['end_date'];
        $today = substr($this->nowUtc($nowUtc), 0, 10);
        if (!$this->validDate($start) || !$this->validDate($end) || $today <= $start) {
            return $this->ok([
                'Started' => false, 'Attendance' => null, 'FirstTimers' => null, 'FirstTimersLastYear' => null, 'Through' => '',
            ]);
        }
        $through = $today < $end ? $today : $end;

        $attendance = null;
        $linked = $this->row(
            'SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'imp_plan_campaign_event WHERE imp_plan_campaign_id = :id',
            ['id' => $campaignId]
        );
        if ($linked !== null && (int) $linked['n'] > 0) {
            $r = $this->row(
                'SELECT COUNT(DISTINCT a.event_calendardetail_id, a.mundane_id) AS n
                   FROM ' . DB_PREFIX . 'attendance a
                   JOIN ' . DB_PREFIX . 'imp_plan_campaign_event ce ON ce.event_calendardetail_id = a.event_calendardetail_id
                  WHERE ce.imp_plan_campaign_id = :id AND a.event_calendardetail_id > 0 AND a.mundane_id > 0',
                ['id' => $campaignId]
            );
            $attendance = $r === null ? 0 : (int) $r['n'];
        }

        $first = null;
        $firstLastYear = null;
        if ($k > 0 || $p > 0) {
            [$first, $firstLastYear] = $this->firstTimerCounts($k, $p, $start, $through);
        }
        return $this->ok([
            'Started' => true,
            'Attendance' => $attendance,
            'FirstTimers' => $first,
            'FirstTimersLastYear' => $firstLastYear,
            'Through' => $through,
        ]);
    }

    /**
     * Pure. The runs of at least $min consecutive days inside [$start, $end]
     * (inclusive) on which none of $dates falls, in order: [{from, to,
     * days}]. Dates outside the range are ignored; a bad or reversed range
     * has no gaps.
     *
     * @param list<string> $dates 'Y-m-d'
     * @return list<array{from:string, to:string, days:int}>
     */
    public static function gaps(string $start, string $end, array $dates, int $min = self::GAP_DAYS): array
    {
        $utc = new DateTimeZone('UTC');
        $s = DateTimeImmutable::createFromFormat('!Y-m-d', $start, $utc);
        $e = DateTimeImmutable::createFromFormat('!Y-m-d', $end, $utc);
        if ($s === false || $e === false || $s->format('Y-m-d') !== $start || $e->format('Y-m-d') !== $end || $end < $start) {
            return [];
        }
        $min = max(1, $min);
        $busy = [];
        foreach ($dates as $d) {
            if (is_string($d)) {
                $busy[$d] = true;
            }
        }
        $out = [];
        $runFrom = null;
        $runDays = 0;
        $prev = null;
        // Bounded by the range: callers keep it to a year.
        for ($day = $s; $day <= $e; $day = $day->modify('+1 day')) {
            $key = $day->format('Y-m-d');
            if (isset($busy[$key])) {
                if ($runFrom !== null && $runDays >= $min) {
                    $out[] = ['from' => $runFrom, 'to' => $prev, 'days' => $runDays];
                }
                $runFrom = null;
                $runDays = 0;
            } else {
                $runFrom ??= $key;
                $runDays++;
            }
            $prev = $key;
        }
        if ($runFrom !== null && $runDays >= $min) {
            $out[] = ['from' => $runFrom, 'to' => $prev, 'days' => $runDays];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Validation
    // -----------------------------------------------------------------------

    /**
     * Clean $in against the stored row ($old, null on create). → ['cols' =>
     * columns to write, 'events' => null (unchanged) | [detailId => eventId]]
     * or ['Error' => text].
     *
     * @param array<int, int> $links the stored links [detailId => eventId]
     */
    private function prepare(array $in, ?array $old, array $links, int $k, int $p): array
    {
        $c = $old !== null ? [
            'name' => (string) $old['name'],
            'goal' => (string) $old['goal'],
            'target_value' => (int) $old['target_value'],
            'target_unit' => (string) $old['target_unit'],
            'start_date' => (string) $old['start_date'],
            'end_date' => (string) $old['end_date'],
            'color' => (string) $old['color'],
            'hashtags' => (string) $old['hashtags'],
            'owner_id' => (int) $old['owner_id'],
        ] : [
            'name' => '', 'goal' => '', 'target_value' => 0, 'target_unit' => '', 'start_date' => '', 'end_date' => '',
            'color' => self::DEFAULT_COLOR, 'hashtags' => '', 'owner_id' => 0,
        ];
        $has = static fn (string $key): bool => array_key_exists($key, $in);
        $create = $old === null;

        if ($has('Name') || $create) {
            $c['name'] = $this->clip(self::str($in['Name'] ?? ''), self::NAME_MAX);
            if ($c['name'] === '') {
                return ['Error' => 'Give the campaign a name.'];
            }
        }
        if ($has('Goal')) {
            $c['goal'] = $this->clip(self::str($in['Goal']), self::GOAL_MAX);
        }
        if ($has('TargetValue')) {
            $v = $in['TargetValue'];
            if ($v === '' || $v === null) {
                $v = 0;
            }
            if (!is_numeric($v) || (int) $v != $v || (int) $v < 0 || (int) $v > self::VALUE_MAX) {
                return ['Error' => 'Enter the target as a whole number of zero or more.'];
            }
            $c['target_value'] = (int) $v;
        }
        if ($has('TargetUnit')) {
            $c['target_unit'] = $this->clip(self::str($in['TargetUnit']), self::UNIT_MAX);
        }
        foreach (['StartDate' => 'start_date', 'EndDate' => 'end_date'] as $key => $col) {
            if ($has($key) || $create) {
                $d = trim(self::str($in[$key] ?? ''));
                if (!$this->validDate($d)) {
                    return ['Error' => $key === 'StartDate' ? 'Choose a start date.' : 'Choose an end date.'];
                }
                $c[$col] = $d;
            }
        }
        if ($c['end_date'] < $c['start_date']) {
            return ['Error' => 'The end date must be on or after the start date.'];
        }
        if (self::daysBetween($c['start_date'], $c['end_date']) > self::SPAN_MAX_DAYS) {
            return ['Error' => 'A campaign can run for a year at most.'];
        }
        if ($has('Color')) {
            $color = strtolower(trim(self::str($in['Color'])));
            if ($color === '') {
                $color = self::DEFAULT_COLOR;
            }
            if (preg_match('/^#[0-9a-f]{6}$/', $color) !== 1) {
                return ['Error' => 'Choose a color.'];
            }
            $c['color'] = $color;
        }
        if ($has('Hashtags')) {
            $tags = self::cleanHashtags($in['Hashtags']);
            if (isset($tags['Error'])) {
                return $tags;
            }
            $c['hashtags'] = $tags['value'];
        }
        if ($has('OwnerId')) {
            $owner = is_numeric($in['OwnerId']) ? (int) $in['OwnerId'] : -1;
            if ($owner < 0) {
                return ['Error' => 'Unknown person.'];
            }
            if ($owner > 0 && $owner !== (int) $c['owner_id'] && Ork3::$Lib->impaccess->roleFor($owner, $k, $p) === null) {
                $persona = $this->personaOf($owner);
                return ['Error' => ($persona !== '' ? $persona : 'That person') . " doesn't have Marketing access for " . $this->scopeName($k, $p) . '.'];
            }
            $c['owner_id'] = $owner;
        }

        $events = null;
        if ($has('EventDetailIds')) {
            $list = is_array($in['EventDetailIds']) ? $in['EventDetailIds'] : [];
            $ids = [];
            foreach ($list as $v) {
                if (!is_numeric($v) || (int) $v <= 0) {
                    return ['Error' => 'Unknown event.'];
                }
                $ids[(int) $v] = true;
            }
            if (count($ids) > self::EVENTS_MAX) {
                return ['Error' => 'Link up to ' . self::EVENTS_MAX . ' events.'];
            }
            $events = [];
            $anchor = null;
            foreach (array_keys($ids) as $did) {
                if (isset($links[$did])) {
                    $events[$did] = $links[$did];
                    continue;
                }
                $anchor ??= $this->anchor();
                $e = $anchor->visibleEvent($did, $k, $p);
                if ($e === null) {
                    return ['Error' => 'Unknown event.'];
                }
                $events[$did] = (int) $e['EventId'];
            }
            ksort($events);
        }
        return ['cols' => $c, 'events' => $events];
    }

    /**
     * A list (or a space/comma-separated string) of hashtags → the stored
     * space-separated value, without '#', each once (first spelling wins,
     * case-insensitive). ['value' => string] or ['Error' => text].
     *
     * @param mixed $raw
     */
    private static function cleanHashtags($raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (!is_array($raw)) {
            return ['Error' => 'Check the hashtags.'];
        }
        $out = [];
        foreach ($raw as $t) {
            $t = ltrim(trim(self::str($t)), '#');
            if ($t === '') {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9_]{1,60}$/', $t) !== 1) {
                return ['Error' => 'A hashtag can use only letters, numbers and _ (up to 60): ' . mb_substr($t, 0, 60)];
            }
            $out[strtolower($t)] ??= $t;
        }
        if (count($out) > self::HASHTAGS_MAX) {
            return ['Error' => 'Use up to ' . self::HASHTAGS_MAX . ' hashtags.'];
        }
        $value = implode(' ', array_values($out));
        if (strlen($value) > self::HASHTAGS_CHARS) {
            return ['Error' => 'The hashtags are too long together. Use fewer or shorter ones.'];
        }
        return ['value' => $value];
    }

    // -----------------------------------------------------------------------
    // Access
    // -----------------------------------------------------------------------

    private function loadRow(int $campaignId): ?array
    {
        return $this->row('SELECT * FROM ' . DB_PREFIX . 'imp_plan_campaign WHERE imp_plan_campaign_id = :id', ['id' => $campaignId]);
    }

    /**
     * The actor's access to a campaign row: ['edit', null] with a role at its
     * scope; ['read', null] with a role at an ancestor scope while IMP is on
     * for the campaign's scope; else ['', refusal].
     *
     * @return array{0: string, 1: ?array}
     */
    private function accessOf(array $row): array
    {
        $k = (int) $row['kingdom_id'];
        $p = (int) $row['park_id'];
        $gate = $this->need($k, $p);
        if ((int) $gate['Status'] === 0) {
            return ['edit', null];
        }
        $ia = Ork3::$Lib->impaccess;
        if ($this->actor > 0 && $ia->isEnabled($k, $p)) {
            foreach (array_slice($ia->ancestors($k, $p), 1) as [$ak, $ap]) {
                if ((int) $this->need((int) $ak, (int) $ap)['Status'] === 0) {
                    return ['read', null];
                }
            }
        }
        return ['', $gate];
    }

    /**
     * The campaign row when the actor has a role at its scope, else the
     * refusal: [row, null] or [null, envelope]. Unknown = Status 1; a reader
     * from an ancestor scope or no access = Status 3.
     *
     * @return array{0: ?array, 1: ?array}
     */
    private function editable(int $campaignId): array
    {
        $row = $campaignId > 0 ? $this->loadRow($campaignId) : null;
        if ($row === null) {
            return [null, $this->fail('That campaign could not be found.')];
        }
        $gate = $this->need((int) $row['kingdom_id'], (int) $row['park_id']);
        if ((int) $gate['Status'] !== 0) {
            return [null, $gate];
        }
        return [$row, null];
    }

    private function canDelete(array $row): bool
    {
        return ((int) $row['created_by'] > 0 && (int) $row['created_by'] === $this->actor)
            || $this->isManagerHere((int) $row['kingdom_id'], (int) $row['park_id']);
    }

    /** The actor sees this item row in full: not private, or its creator, assignee or exact-scope team (Ruling A11). */
    private function canSee(array $r): bool
    {
        if ((int) $r['is_private'] !== 1) {
            return true;
        }
        if ($this->actor <= 0) {
            return false;
        }
        if ((int) $r['created_by'] === $this->actor || (int) $r['assignee_id'] === $this->actor) {
            return true;
        }
        $key = (int) $r['kingdom_id'] . ':' . (int) $r['park_id'];
        if (!isset($this->exactTeam[$key])) {
            $this->exactTeam[$key] = $this->isExactTeam($this->actor, (int) $r['kingdom_id'], (int) $r['park_id']);
        }
        return $this->exactTeam[$key];
    }

    // -----------------------------------------------------------------------
    // Rows and writes
    // -----------------------------------------------------------------------

    /** Insert a campaign row; → the new id or 0. */
    private function insertCampaign(array $cols): int
    {
        $bind = [];
        foreach ($cols as $c => $v) {
            $bind['c_' . $c] = $v;
        }
        $ok = $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'imp_plan_campaign (' . implode(', ', array_keys($cols)) . ')
             VALUES (:c_' . implode(', :c_', array_keys($cols)) . ')',
            $bind
        );
        return $ok ? $this->lastId() : 0;
    }

    /** UPDATE the given columns (may be none), bump the version and stamp updated_by/at. */
    private function updateCampaign(int $id, array $cols): bool
    {
        $set = [];
        $bind = ['id' => $id, 'u_by' => $this->actor, 'u_at' => gmdate('Y-m-d H:i:s')];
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
            'UPDATE ' . DB_PREFIX . 'imp_plan_campaign SET ' . implode(', ', $set) . ' WHERE imp_plan_campaign_id = :id',
            $bind
        );
    }

    /** @return array<int, int> the stored links [detailId => eventId], by detail id */
    private function linkedEvents(int $id): array
    {
        $out = [];
        foreach ($this->rows(
            'SELECT event_calendardetail_id, event_id FROM ' . DB_PREFIX . 'imp_plan_campaign_event
              WHERE imp_plan_campaign_id = :id ORDER BY event_calendardetail_id',
            ['id' => $id]
        ) as $r) {
            $out[(int) $r['event_calendardetail_id']] = (int) $r['event_id'];
        }
        return $out;
    }

    /** Replace the campaign's event links. @param array<int, int> $events [detailId => eventId] */
    private function writeEvents(int $id, array $events): bool
    {
        $px = DB_PREFIX;
        if (!$this->exec("DELETE FROM {$px}imp_plan_campaign_event WHERE imp_plan_campaign_id = :id", ['id' => $id])) {
            return false;
        }
        foreach ($events as $did => $eid) {
            if (!$this->exec(
                "INSERT INTO {$px}imp_plan_campaign_event (imp_plan_campaign_id, event_calendardetail_id, event_id) VALUES (:id, :d, :e)",
                ['id' => $id, 'd' => (int) $did, 'e' => (int) $eid]
            )) {
                return false;
            }
        }
        return true;
    }

    /**
     * Insert the copy of one item row $shift days later in campaign $newId:
     * ImpPlanItem::duplicate semantics with the event link dropped and the
     * assignee given. Its active channels come along, all pending. → new id
     * or 0.
     */
    private function copyItem(array $r, int $shift, int $newId, int $assignee, string $defaultTime, string $now): int
    {
        $date = self::addDays((string) $r['plan_date'], $shift);
        if (!$this->validDate($date)) {
            return 0;
        }
        $k = (int) $r['kingdom_id'];
        $p = (int) $r['park_id'];
        $hasTime = (int) $r['has_time'] === 1;
        $due = ImpPlanItem::dueUtc($date, $hasTime, substr((string) $r['plan_time'], 0, 5), (string) $r['tz'], $defaultTime);
        $followup = self::NO_DATE;
        $followupUtc = self::NO_DATETIME;
        if ($this->validDate((string) $r['followup_date'])) {
            $f = self::addDays((string) $r['followup_date'], $shift);
            if ($this->validDate($f)) {
                $followup = $f;
                $followupUtc = ImpPlanItem::dueUtc($f, false, '', $due['Tz'], $defaultTime)['DueUtc'];
            }
        }
        $cols = [
            'kingdom_id' => $k,
            'park_id' => $p,
            'type' => (string) $r['type'],
            'title' => (string) $r['title'],
            'status' => (string) $r['type'] === 'social' ? 'draft' : 'todo',
            'plan_date' => $date,
            'has_time' => $hasTime ? 1 : 0,
            'plan_time' => (string) $r['plan_time'],
            'tz' => $due['Tz'],
            'due_utc' => $due['DueUtc'],
            'overdue_utc' => $due['OverdueUtc'],
            'caption' => (string) $r['caption'],
            'notes' => (string) $r['notes'],
            'details' => (string) $r['details'],
            'image_elsewhere' => (int) $r['image_elsewhere'],
            'assignee_id' => $assignee,
            'imp_plan_campaign_id' => $newId,
            'followup_date' => $followup,
            'followup_utc' => $followupUtc,
            'is_private' => (int) $r['is_private'],
            'ask_share' => (int) $r['ask_share'],
            'ask_share_note' => (string) $r['ask_share_note'],
            'version' => 1,
            'created_by' => $this->actor,
            'created_at' => $now,
            'updated_by' => $this->actor,
            'updated_at' => $now,
        ];
        $bind = [];
        foreach ($cols as $c => $v) {
            $bind['c_' . $c] = $v;
        }
        $px = DB_PREFIX;
        if (!$this->exec(
            "INSERT INTO {$px}imp_plan_item (" . implode(', ', array_keys($cols)) . ')
             VALUES (:c_' . implode(', :c_', array_keys($cols)) . ')',
            $bind
        )) {
            return 0;
        }
        $id = $this->lastId();
        if ($id <= 0) {
            return 0;
        }
        $ok = $this->exec(
            "INSERT INTO {$px}imp_plan_item_channel (imp_plan_item_id, imp_plan_channel_id, caption_override, state)
             SELECT :new, ic.imp_plan_channel_id, ic.caption_override, 'pending'
               FROM {$px}imp_plan_item_channel ic
               JOIN {$px}imp_plan_channel c ON c.imp_plan_channel_id = ic.imp_plan_channel_id
              WHERE ic.imp_plan_item_id = :old AND c.active = 1 AND c.kingdom_id = :k AND c.park_id = :p",
            ['new' => $id, 'old' => (int) $r['imp_plan_item_id'], 'k' => $k, 'p' => $p]
        );
        return $ok ? $id : 0;
    }

    // -----------------------------------------------------------------------
    // Shapes
    // -----------------------------------------------------------------------

    /** @return list<array{DetailId:int, EventId:int, Name:string, Start:string}> the linked occurrences that still exist */
    private function eventsOf(int $id): array
    {
        $px = DB_PREFIX;
        $out = [];
        foreach ($this->rows(
            "SELECT ce.event_calendardetail_id, ce.event_id, e.name, cd.event_start
               FROM {$px}imp_plan_campaign_event ce
               JOIN {$px}event_calendardetail cd ON cd.event_calendardetail_id = ce.event_calendardetail_id
               JOIN {$px}event e ON e.event_id = cd.event_id
              WHERE ce.imp_plan_campaign_id = :id
              ORDER BY cd.event_start, ce.event_calendardetail_id",
            ['id' => $id]
        ) as $r) {
            $out[] = [
                'DetailId' => (int) $r['event_calendardetail_id'],
                'EventId' => (int) $r['event_id'],
                'Name' => (string) $r['name'],
                'Start' => (string) $r['event_start'],
            ];
        }
        return $out;
    }

    /**
     * Item chips of [k,p] for the campaign page: the §5.3 chip, with the same
     * keys and meanings as ImpPlanItem's calendar chips (kept in step with
     * ImpPlanItem::chips, which is private to that class). PastDue is
     * measured against $now (UTC 'Y-m-d H:i:s'). A private item the actor
     * can't open is the reduced chip {Private, Date, Token, ScopeName}.
     *
     * @return list<array<string, mixed>>
     */
    private function chips(array $rows, int $k, int $p, string $now): array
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
            if (!$this->canSee($r)) {
                $out[] = ['Private' => true, 'Date' => (string) $r['plan_date'], 'Token' => $token, 'ScopeName' => $scopeName];
                continue;
            }
            $assignee = (int) $r['assignee_id'];
            if ($assignee > 0 && !isset($personas[$assignee])) {
                $personas[$assignee] = $this->personaOf($assignee);
            }
            $status = (string) $r['status'];
            $out[] = [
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
                'PastDue' => in_array($status, ImpPlanItem::OPEN, true) && $now >= (string) $r['overdue_utc'],
                'AssigneeId' => $assignee,
                'AssigneePersona' => $assignee > 0 ? $personas[$assignee] : '',
                'Mine' => $assignee > 0 && $assignee === $this->actor,
                'CampaignId' => (int) $r['imp_plan_campaign_id'],
                'EventDetailId' => (int) $r['event_calendardetail_id'],
                'Platforms' => array_values(array_unique(array_column($channels[$id] ?? [], 0))),
                'ChannelNames' => array_column($channels[$id] ?? [], 1),
                'HasImage' => isset($images[$id]),
                'Next' => ImpPlanItem::nextStep((string) $r['type'], $status, (string) $r['caption'], array_column($channels[$id] ?? [], 0), isset($images[$id]) ? 1 : 0, (int) $r['image_elsewhere'] === 1),
                'Private' => (int) $r['is_private'] === 1,
                'AskShare' => (int) $r['ask_share'] === 1,
                'SourceItemId' => (int) $r['source_item_id'],
            ];
        }
        return $out;
    }

    /** Status 1 with Conflict, By, At (UTC) and the current Version. */
    private function conflict(array $row): array
    {
        $by = $this->personaOf((int) $row['updated_by']);
        $by = $by !== '' ? $by : 'Someone';
        $at = (string) $row['updated_at'];
        $ts = strtotime($at . ' UTC');
        $secs = $ts === false ? 0 : max(0, time() - $ts);
        if ($secs < 60) {
            $ago = 'a moment';
        } elseif ($secs < 3600) {
            $n = intdiv($secs, 60);
            $ago = $n . ' minute' . ($n === 1 ? '' : 's');
        } elseif ($secs < 86400) {
            $n = intdiv($secs, 3600);
            $ago = $n . ' hour' . ($n === 1 ? '' : 's');
        } else {
            $n = intdiv($secs, 86400);
            $ago = $n . ' day' . ($n === 1 ? '' : 's');
        }
        return [
            'Status' => 1,
            'Error' => $by . ' changed this campaign ' . $ago . ' ago.',
            'Conflict' => true,
            'By' => $by,
            'At' => $at,
            'Version' => (int) $row['version'],
        ];
    }

    // -----------------------------------------------------------------------
    // Collaborators and small helpers
    // -----------------------------------------------------------------------

    private function anchor(): ImpPlanAnchor
    {
        $a = new ImpPlanAnchor();
        $a->setActor($this->actor);
        return $a;
    }

    /** The scope's default post time ('H:i'), for the copied items' due times. */
    private function defaultTime(int $k, int $p): string
    {
        $ch = new ImpPlanChannel();
        $ch->setActor($this->actor);
        $t = substr((string) ($ch->settings($k, $p)['Settings']['DefaultPostTime'] ?? ''), 0, 5);
        return $this->validTime($t) ? $t : self::DEFAULT_TIME;
    }

    /**
     * First-time players at [k,p] in [$from, $to] and in the same range a
     * year earlier, through Ghettocache. @return array{0:int, 1:int}
     */
    private function firstTimerCounts(int $k, int $p, string $from, string $to): array
    {
        $cache = isset(Ork3::$Lib->ghettocache) ? Ork3::$Lib->ghettocache : null;
        $call = 'ImpPlanCampaign.results';
        $key = $k . '.' . $p . '.' . $from . '.' . $to;
        if ($cache !== null) {
            $hit = $cache->get($call, $key, self::RESULTS_CACHE_SECONDS);
            if (is_array($hit) && count($hit) === 2) {
                return [(int) $hit[0], (int) $hit[1]];
            }
        }
        $utc = new DateTimeZone('UTC');
        $yearBack = static fn (string $d): string => (new DateTimeImmutable($d . ' 00:00:00', $utc))->modify('-1 year')->format('Y-m-d');
        $out = [$this->firstTimers($k, $p, $from, $to), $this->firstTimers($k, $p, $yearBack($from), $yearBack($to))];
        if ($cache !== null) {
            $cache->cache($call, $key, $out);
        }
        return $out;
    }

    /**
     * Players with an attendance row at [k,p] dated in [$from, $to] and no
     * attendance row anywhere dated before $from: their first-ever sign-in.
     */
    private function firstTimers(int $k, int $p, string $from, string $to): int
    {
        $px = DB_PREFIX;
        $where = $p > 0 ? 'a.park_id = :s' : 'a.kingdom_id = :s';
        $r = $this->row(
            "SELECT COUNT(DISTINCT a.mundane_id) AS n
               FROM {$px}attendance a
              WHERE {$where} AND a.date BETWEEN :f AND :t AND a.mundane_id > 0
                AND NOT EXISTS (SELECT 1 FROM {$px}attendance b WHERE b.mundane_id = a.mundane_id AND b.date < :f2)",
            ['s' => $p > 0 ? $p : $k, 'f' => $from, 't' => $to, 'f2' => $from]
        );
        return $r === null ? 0 : (int) $r['n'];
    }

    /** After the end, with neither a note nor a result saved. */
    private static function retroDue(array $row, string $today): bool
    {
        return $today > (string) $row['end_date']
            && ($row['result_at'] === null || (string) $row['result_at'] === '')
            && trim((string) $row['retro_note']) === '';
    }

    /** @return list<string> */
    private static function hashtagList(string $stored): array
    {
        return preg_split('/\s+/', trim($stored), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function daysBetween(string $a, string $b): int
    {
        $utc = new DateTimeZone('UTC');
        return (int) (new DateTimeImmutable($a . ' 00:00:00', $utc))->diff(new DateTimeImmutable($b . ' 00:00:00', $utc))->format('%r%a');
    }

    private static function addDays(string $date, int $days): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        return $d === false ? '' : $d->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    private static function str($v): string
    {
        return is_scalar($v) && !is_bool($v) ? (string) $v : '';
    }
}
