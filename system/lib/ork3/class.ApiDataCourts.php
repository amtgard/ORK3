<?php

/**
 * Court writes for API v2 (orkservice/Api/src/V2/Resources/CourtsWriteResource.php, CourtLinesWriteResource.php; W-16, and W-17
 * after it). The one place the court write guards live: the `Court` domain checks no authorisation at all (the route's policy
 * `court.manage` / `court.scope` is the whole gate) and lacks several state checks, so every write goes through this class.
 *
 * The guards (P3-39a), applied to EVERY child write and to status, mode and printed changes:
 *   - a `complete` (finalized) court is never changed again: 409 (Status 3). Its lines are the permanent record of a ceremony.
 *   - an unknown court, line, note or artisan: Status -1 (404).
 *
 * Every method returns the standard FLAT shape [Status, Error, Detail, ...] (P3-06): 0 success (the new id or the post-state in
 * `Detail`), -1 not found, 3 state conflict (409), 4 invalid (422). A method that must report a moved line version adds
 * `Stale => true` to a Status 3 answer; the handler turns that into 412. Nothing here reports 5: the policy is the gate.
 *
 * Error texts are written to survive DomainResult::sanitise: no "update ", "select ", "insert ", "where " or "from " followed by a
 * word, no SQL, no table names.
 *
 * New SQL lives here, never in the API layer: bound parameters or (int) casts only, public methods have an underscore in their
 * name, the constructor does no I/O.
 */
class ApiDataCourts extends Ork3
{
    /** Longest court name the column holds. */
    public const NAME_MAX = 100;

    public function __construct()
    {
        parent::__construct();
    }

    // ---------------------------------------------------------------------------------------------------------
    // Reads
    // ---------------------------------------------------------------------------------------------------------

    /**
     * The court as the guards and the domain need it, read through a bound query; null for an unknown court.
     *
     * @return array{court_id:int,kingdom_id:int,park_id:int,name:string,court_date:?string,event_calendardetail_id:int,status:string,mode:string,recorder_mundane_id:int,created_by:int}|null
     */
    public function court_row(int $court_id): ?array
    {
        $this->db->Clear();
        $this->db->cid = $court_id;
        $rs = $this->db->DataSet(
            'SELECT court_id, kingdom_id, park_id, name, court_date, event_calendardetail_id, status, mode, recorder_mundane_id, created_by FROM '
            . DB_PREFIX . 'court WHERE court_id = :cid'
        );
        $this->assertOk($rs, 'court_row');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return [
            'court_id' => (int)$rs->court_id,
            'kingdom_id' => (int)$rs->kingdom_id,
            'park_id' => (int)$rs->park_id,
            'name' => (string)$rs->name,
            'court_date' => $rs->court_date === null ? null : (string)$rs->court_date,
            'event_calendardetail_id' => (int)$rs->event_calendardetail_id,
            'status' => (string)$rs->status,
            'mode' => (string)$rs->mode,
            'recorder_mundane_id' => (int)$rs->recorder_mundane_id,
            'created_by' => (int)$rs->created_by,
        ];
    }

    /**
     * The court as `GET /courts/{id}` shows it, in the domain's own shapes, read through the uncached domain getters (P3-14): the
     * header (`Court::getCourtDetail`), the live state (`getCourtState`, for the mode), the lines as $viewer_id may see them
     * (`getCourtAwards`, hidden recommendation text withheld) and the notes. Null for an unknown court.
     *
     * @return array{detail:array<string,mixed>,state:array<string,mixed>,lines:list<array<string,mixed>>,notes:list<array<string,mixed>>}|null
     */
    public function court_agenda(int $court_id, int $viewer_id): ?array
    {
        $court = new Court();
        $detail = $court->getCourtDetail($court_id);
        if ($detail === null) {
            return null;
        }
        return [
            'detail' => $detail,
            'state' => $court->getCourtState($court_id),
            'lines' => $this->withhold_deleted_recs(array_values($court->getCourtAwards($court_id, $viewer_id))),
            'notes' => array_values($court->getCourtNotes($court_id)),
        ];
    }

    /**
     * `getCourtAwards` joins recommendations with no deleted filter, so a line whose recommendation was soft-deleted would show its
     * reason and recommender. The API read-back blanks both (and the Monarchy Only flag) for such a line, like a hidden one, and the
     * line's citation when it is that reason word for word and the line is not given.
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    private function withhold_deleted_recs(array $lines): array
    {
        $vis = Ork3::$Lib->recommendationvisibility;
        $dead = [];
        foreach ($lines as $i => $row) {
            $rid = (int)($row['RecommendationsId'] ?? 0);
            if ($rid <= 0) {
                continue;
            }
            if (!array_key_exists($rid, $dead)) {
                $rec = $vis->loadRec($rid);
                $dead[$rid] = $rec !== null && $rec['Deleted'];
            }
            if ($dead[$rid]) {
                // A citation copied word for word from that reason goes too while the line is not given (CL-P3C item 1); a given
                // line's citation is what was read aloud and stays. (A Monarchy Only reason is already withheld by the domain.)
                $reason = trim((string)($row['RecReason'] ?? ''));
                if ($reason !== '' && (string)($row['Status'] ?? '') !== 'given' && trim((string)($row['PublicComment'] ?? '')) === $reason) {
                    $lines[$i]['PublicComment'] = '';
                }
                $lines[$i]['RecReason'] = '';
                $lines[$i]['RecByPersona'] = null;
                $lines[$i]['RecMonarchyOnly'] = false;
            }
        }
        return $lines;
    }

    // ---------------------------------------------------------------------------------------------------------
    // Court header writes (W-16.1)
    // ---------------------------------------------------------------------------------------------------------

    /**
     * `Court::createCourt` (returns the new id, or 0 for a malformed date) then `setCourtMode`. $f: `kingdom_id`, `park_id` (0 for a
     * kingdom court; the caller derived the kingdom from the park, so the pair is consistent), `name`, `court_date` ('' for
     * undated), `occurrence_id` (0 for none; the caller checked it belongs to the kingdom) and `mode` (`run`|`plan`). The new
     * court is a draft created by $actor_id. The new id is in `Detail`.
     *
     * @param array<string,mixed> $f
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function create_court(int $actor_id, array $f): array
    {
        $name = trim((string)$f['name']);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
            return self::fail(4, 'The name must be 1 to ' . self::NAME_MAX . ' characters.');
        }
        $date = trim((string)($f['court_date'] ?? ''));
        if (!self::valid_date($date)) {
            return self::fail(4, 'The court date is not a real date.');
        }
        $mode = (string)($f['mode'] ?? 'run');
        if (!in_array($mode, ['run', 'plan'], true)) {
            return self::fail(4, 'The mode must be run or plan.');
        }
        $court = new Court();
        $id = (int)$court->createCourt((int)$f['kingdom_id'], (int)($f['park_id'] ?? 0), $name, $date, (int)($f['occurrence_id'] ?? 0), $actor_id);
        if ($id <= 0) {
            return self::fail(4, 'The court could not be created.');
        }
        $court->setCourtMode($id, $mode);
        return self::ok($id);
    }

    /**
     * PATCH over `Court::updateCourt`, which writes only the keys it is given. $changes holds any of `name`, `court_date` (null
     * clears), `occurrence_id` (null clears; the caller checked it belongs to the kingdom) and `recorder_id` (null clears). A
     * recorder must be able to manage this court and must not be a Legend (P3-39c). A complete court is Status 3.
     *
     * @param array<string,mixed> $changes
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function update_court(int $court_id, array $changes): array
    {
        $row = $this->court_row($court_id);
        if ($row === null) {
            return self::fail(-1, 'Not found');
        }
        if ($row['status'] === 'complete') {
            return self::complete();
        }
        $fields = [];
        if (array_key_exists('name', $changes)) {
            $name = trim((string)$changes['name']);
            if ($name === '' || mb_strlen($name) > self::NAME_MAX) {
                return self::fail(4, 'The name must be 1 to ' . self::NAME_MAX . ' characters.');
            }
            $fields['Name'] = $name;
        }
        if (array_key_exists('court_date', $changes)) {
            $date = trim((string)($changes['court_date'] ?? ''));
            if (!self::valid_date($date)) {
                return self::fail(4, 'The court date is not a real date.');
            }
            $fields['CourtDate'] = $date;
        }
        if (array_key_exists('occurrence_id', $changes)) {
            $fields['EventCalendarDetailId'] = (int)($changes['occurrence_id'] ?? 0);
        }
        if (array_key_exists('recorder_id', $changes)) {
            $recorder = (int)($changes['recorder_id'] ?? 0);
            if ($recorder > 0) {
                if (\Legend::isLegend($recorder)) {
                    return self::fail(4, 'A Legend cannot be the recorder of a court.');
                }
                if (!Ork3::$Lib->court->canManage($recorder, $row['kingdom_id'], $row['park_id'])) {
                    return self::fail(4, 'That player cannot record this court: the recorder must be an officer who can manage courts here.');
                }
            }
            $fields['RecorderMundaneId'] = $recorder;
        }
        if ($fields === []) {
            return self::fail(4, 'There is nothing to change.');
        }
        if (!(new Court())->updateCourt($court_id, $fields)) {
            return self::fail(4, 'The court could not be changed.');
        }
        return self::ok($court_id);
    }

    /**
     * The website's status change (`CourtAjax.update_court_status`): `draft` or `published`, never `complete` (only finalize
     * completes a court) and never on a complete court (the domain would reopen it). Publishing also sets the mode when
     * $mode is given, fills an empty recorder with the default recorder (else $actor_id) and freezes the Crown that will confer the
     * honours (`snapshotCourtGivers`, first write wins).
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function set_status(int $actor_id, int $court_id, string $status, ?string $mode): array
    {
        if (!in_array($status, ['draft', 'published'], true)) {
            return self::fail(4, 'The status must be draft or published; a court is completed by finalizing it.');
        }
        if ($mode !== null && !in_array($mode, ['run', 'plan'], true)) {
            return self::fail(4, 'The mode must be run or plan.');
        }
        $row = $this->court_row($court_id);
        if ($row === null) {
            return self::fail(-1, 'Not found');
        }
        if ($row['status'] === 'complete') {
            return self::complete();
        }
        $court = new Court();
        if ($status === 'published') {
            // The recorder first, so a refusal leaves the court exactly as it was: the default recorder (a Legend is refused by the
            // domain), then the actor; with neither possible the court is not published without a recorder.
            if ($row['recorder_mundane_id'] <= 0) {
                $default = (int)$court->getDefaultRecorder($row['kingdom_id'], $row['park_id']);
                $set = $default > 0 && $court->updateCourt($court_id, ['RecorderMundaneId' => $default]);
                if (!$set && !$court->updateCourt($court_id, ['RecorderMundaneId' => $actor_id])) {
                    return self::fail(3, 'No recorder can be set for this court: the default recorder and the caller cannot record it. Choose a recorder first.');
                }
            }
            if ($mode !== null) {
                $court->setCourtMode($court_id, $mode);
            }
            $court->snapshotCourtGivers($court_id);
        }
        $court->updateCourtStatus($court_id, $status);
        return self::ok($court_id);
    }

    /**
     * `Court::setCourtMode` (`run` or `plan`). A complete court is Status 3.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function set_mode(int $court_id, string $mode): array
    {
        if (!in_array($mode, ['run', 'plan'], true)) {
            return self::fail(4, 'The mode must be run or plan.');
        }
        $row = $this->court_row($court_id);
        if ($row === null) {
            return self::fail(-1, 'Not found');
        }
        if ($row['status'] === 'complete') {
            return self::complete();
        }
        (new Court())->setCourtMode($court_id, $mode);
        return self::ok($court_id);
    }

    /**
     * `Court::markCourtPrinted`: stamps the print time and the line count and freezes the giver roster. A complete court is Status
     * 3. The domain counts CHANGED rows, so a second print in the same second reports false; the court is known to exist here, so
     * that is still a success.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function mark_printed(int $court_id): array
    {
        $row = $this->court_row($court_id);
        if ($row === null) {
            return self::fail(-1, 'Not found');
        }
        if ($row['status'] === 'complete') {
            return self::complete();
        }
        (new Court())->markCourtPrinted($court_id);
        return self::ok($court_id);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Presence and lines (W-16.2)
    // ---------------------------------------------------------------------------------------------------------

    /** Seconds a presence heartbeat stays on the roster (the website's `CourtAjax.presence` TTL). */
    public const PRESENCE_TTL = 45;

    /**
     * Records $actor_id on the court's roster of managers currently looking at it and returns the roster (P3-39d). It is the SAME
     * GhettoCache entry the website's court heartbeat writes (call `CourtAjax.presence`, key = the court id, 45 s), so API clients
     * and website managers see each other. Best-effort exactly like the website: the read-modify-write is not compare-and-swap, so a
     * rare concurrent heartbeat can drop a peer for one beat, and with no cache the roster degrades to the caller alone. Does not go
     * through `orkui/model`. The caller has already proved the court exists and is managed by the actor.
     *
     * @return list<array{uid:int,name:string,last_seen:int}>
     */
    public function touch_presence(int $court_id, int $actor_id): array
    {
        $now = time();
        $call = 'CourtAjax.presence';
        $key = (string)$court_id;
        $cache = Ork3::$Lib->ghettocache;
        // get() also arms cache() to use the TTL as the write expiration (the GhettoCache lifetime API is inverted).
        $roster = $cache->get($call, $key, self::PRESENCE_TTL);
        if (!is_array($roster)) {
            $roster = [];
        }
        foreach ($roster as $id => $entry) {
            if (!isset($entry['last_seen']) || ($now - (int)$entry['last_seen']) > self::PRESENCE_TTL) {
                unset($roster[$id]);
            }
        }
        $roster[$actor_id] = ['uid' => $actor_id, 'name' => (string)Ork3::$Lib->player->GetPersona($actor_id), 'last_seen' => $now];
        $cache->cache($call, $key, $roster);
        return array_values($roster);
    }

    /**
     * One line with the facts the guards need, read through a bound query; null when there is no such line ON THIS COURT (a line of
     * another court is not found, whatever the policy proved).
     *
     * @return array{court_award_id:int,court_id:int,status:string,row_version:int,recommendations_id:int,mundane_id:int,kingdomaward_id:int,rank:int,public_comment:string,award_id:int,court_status:string,kingdom_id:int,park_id:int,court_date:?string}|null
     */
    public function line_row(int $court_id, int $line_id): ?array
    {
        $this->db->Clear();
        $this->db->cid = $court_id;
        $this->db->lid = $line_id;
        $rs = $this->db->DataSet(
            'SELECT ca.court_award_id, ca.court_id, ca.status, ca.row_version, ca.recommendations_id, ca.mundane_id, ca.kingdomaward_id,'
            . ' ca.rank, ca.public_comment, ca.award_id, c.status AS court_status, c.kingdom_id, c.park_id, c.court_date FROM '
            . DB_PREFIX . 'court_award ca JOIN ' . DB_PREFIX
            . 'court c ON c.court_id = ca.court_id WHERE ca.court_award_id = :lid AND ca.court_id = :cid'
        );
        $this->assertOk($rs, 'line_row');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return [
            'court_award_id' => (int)$rs->court_award_id,
            'court_id' => (int)$rs->court_id,
            'status' => (string)$rs->status,
            'row_version' => (int)$rs->row_version,
            'recommendations_id' => (int)$rs->recommendations_id,
            'mundane_id' => (int)$rs->mundane_id,
            'kingdomaward_id' => (int)$rs->kingdomaward_id,
            'rank' => (int)$rs->rank,
            'public_comment' => (string)($rs->public_comment ?? ''),
            'award_id' => (int)$rs->award_id,
            'court_status' => (string)$rs->court_status,
            'kingdom_id' => (int)$rs->kingdom_id,
            'park_id' => (int)$rs->park_id,
            'court_date' => $rs->court_date === null ? null : (string)$rs->court_date,
        ];
    }

    /** Whether a player row exists (a reference in a body: an unknown player is a 422, not a 404). */
    public function player_exists(int $player_id): bool
    {
        if ($player_id <= 0) {
            return false;
        }
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet('SELECT 1 AS ok FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :pid');
        $this->assertOk($rs, 'player_exists');
        return (bool)($rs && $rs->Next());
    }

    /**
     * Adds a line (`Court::addAward`). $f: `recipient_id`, `kingdom_award_id`, `rank`, `recommendation_id` (0 for a walk-on),
     * `pass_to_local`, `notes`, `public_comment`. The checks the website leaves to the domain's bare `false` are made here so each
     * has its own answer: an unknown recipient, an award of another kingdom than the court's, a recommendation that is not about the
     * recipient or that the actor may not see, one the recipient's private kingdom keeps from the actor, or one for another award or a
     * higher rank than the line (one message for all, `rec_fits_line`, so a hidden recommendation never shows), and a citation that is
     * the text of a hidden recommendation (P3-39, the controller's rule) are all Status 4. A complete court is Status 3.
     *
     * On success `Detail` is the line id and `AlreadyOnCourt` is true when the recommendation (or its honour: the same recipient,
     * award and rank) was already on the court: that live line is returned unchanged and nothing is written (the domain's own
     * idempotent add, so a double submit is safe).
     *
     * @param array<string,mixed> $f
     * @return array<string,mixed>
     */
    public function add_line(int $actor_id, int $court_id, array $f): array
    {
        $court = $this->court_row($court_id);
        if ($court === null) {
            return self::fail(-1, 'Not found');
        }
        if ($court['status'] === 'complete') {
            return self::complete();
        }
        $recipient = (int)$f['recipient_id'];
        $award = (int)$f['kingdom_award_id'];
        $rec = (int)($f['recommendation_id'] ?? 0);
        $comment = trim((string)($f['public_comment'] ?? ''));
        if (!$this->player_exists($recipient)) {
            return self::fail(4, 'There is no such recipient.');
        }
        if (!$this->kingdom_award_in($award, $court['kingdom_id'])) {
            return self::fail(4, 'That award does not belong to this court\'s kingdom, so it cannot be added to this court.');
        }
        $domain = new Court();
        if ($rec > 0 && !$this->rec_fits_line($actor_id, $rec, $recipient, $award, (int)$f['rank'], $domain)) {
            return self::fail(4, 'That recommendation cannot be added to this court.');
        }
        if ($rec > 0 && $comment !== '' && $domain->publishableCitationForRec($comment, $rec) === '') {
            return self::fail(4, Court::HIDDEN_CITATION_MESSAGE);
        }
        $line = $domain->addAward(
            $court_id,
            $court['kingdom_id'],
            $recipient,
            $award,
            (int)$f['rank'],
            $rec,
            ($f['pass_to_local'] ?? false) === true ? 1 : 0,
            trim((string)($f['notes'] ?? '')),
            $comment,
            false,
            $actor_id
        );
        if ($line === false || (int)($line['CourtAwardId'] ?? 0) <= 0) {
            return self::fail(4, 'The line could not be added to this court.');
        }
        return ['Status' => 0, 'Error' => '', 'Detail' => (int)$line['CourtAwardId'], 'AlreadyOnCourt' => (bool)($line['AlreadyOnCourt'] ?? false)];
    }

    /**
     * Whether a recommendation may back a new line (one neutral refusal for every reason, so none is an oracle): it exists, is
     * live and about the recipient, the actor may use it (`Court::canUseRecForLine`: Monarchy Only), the recipient's kingdom does
     * not keep it private from the actor (`ApiDataRecommendations::private_gate_allows`, the gate GET /recommendations/{id}
     * applies; wave 3C review I-2), and the line is for its kingdom award at its rank or higher (`rank_fulfils`, I-1): committing
     * the line closes it as granted, so a line for another award or a lower rank would close it falsely.
     */
    private function rec_fits_line(int $actor_id, int $rec_id, int $recipient, int $kingdom_award_id, int $rank, Court $domain): bool
    {
        $vis = Ork3::$Lib->recommendationvisibility->loadRec($rec_id);
        if ($vis === null || $vis['Deleted'] || !$domain->canUseRecForLine($rec_id, $recipient, $actor_id)) {
            return false;
        }
        $recs = new ApiDataRecommendations();
        $row = $recs->rec_row($rec_id);
        return $row !== null && $row['recipient_id'] === $recipient && $row['kingdom_award_id'] === $kingdom_award_id
            && ApiDataRecommendations::rank_fulfils($rank, $row['rank'])
            && $recs->private_gate_allows($actor_id, $recipient);
    }

    /**
     * PATCH over `Court::updateAward` (field edits only, never the status), with the caller's version `$expected_rv`. $changes holds any
     * of `notes`, `public_comment`, `public_comment_cleared`, `pass_to_local`, `scroll_maker_id` and `regalia_maker_id` (null or 0
     * clears a maker; a maker must be a real player). Status 3 with `Stale => true` when the line's version moved since the caller
     * read it (the handler answers 412); Status 3 without it for a complete court or a line already given (a committed line is the
     * record of an honour and is never edited); Status 4 for a citation that is a hidden recommendation's text.
     *
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    public function update_line(int $court_id, int $line_id, array $changes, int $expected_rv): array
    {
        $line = $this->line_row($court_id, $line_id);
        if ($line === null) {
            return self::fail(-1, 'Not found');
        }
        $closed = $this->line_closed($line);
        if ($closed !== null) {
            return $closed;
        }
        $fields = [];
        if (array_key_exists('notes', $changes)) {
            $fields['Notes'] = trim((string)$changes['notes']);
        }
        if (array_key_exists('public_comment', $changes)) {
            $comment = trim((string)$changes['public_comment']);
            if ((new Court())->isHiddenRecCitation($line_id, $comment)) {
                return self::fail(4, Court::HIDDEN_CITATION_MESSAGE);
            }
            $fields['PublicComment'] = $comment;
        }
        if (array_key_exists('public_comment_cleared', $changes)) {
            $fields['PublicCommentCleared'] = $changes['public_comment_cleared'] === true ? 1 : 0;
        }
        if (array_key_exists('pass_to_local', $changes)) {
            $fields['PassToLocal'] = $changes['pass_to_local'] === true ? 1 : 0;
        }
        foreach (['scroll_maker_id' => 'ScrollMakerId', 'regalia_maker_id' => 'RegaliaMakerId'] as $key => $domainKey) {
            if (!array_key_exists($key, $changes)) {
                continue;
            }
            $maker = (int)($changes[$key] ?? 0);
            if ($maker > 0 && !$this->player_exists($maker)) {
                return self::fail(4, 'There is no such maker.');
            }
            $fields[$domainKey] = $maker;
        }
        if ($fields === []) {
            return self::fail(4, 'There is nothing to change.');
        }
        if (!(new Court())->updateAward($line_id, $fields, $expected_rv)) {
            return $this->write_refused($court_id, $line_id, $expected_rv, 'The line could not be changed.');
        }
        return self::ok($line_id);
    }

    /**
     * `Court::setAwardStatus` with the caller's version. The status is `planned`, `announced` or `cancelled`: `staged` only through
     * staging (it captures the giver, rank and citation) and `given` only by finalizing (it links the award). Same refusals as
     * update_line.
     *
     * @return array<string,mixed>
     */
    public function set_line_status(int $court_id, int $line_id, string $status, int $expected_rv): array
    {
        if (!in_array($status, ['planned', 'announced', 'cancelled'], true)) {
            return self::fail(4, 'The status must be planned, announced or cancelled.');
        }
        $line = $this->line_row($court_id, $line_id);
        if ($line === null) {
            return self::fail(-1, 'Not found');
        }
        $closed = $this->line_closed($line);
        if ($closed !== null) {
            return $closed;
        }
        if (!(new Court())->setAwardStatus($line_id, $status, $expected_rv)) {
            return $this->write_refused($court_id, $line_id, $expected_rv, 'The line status could not be changed.');
        }
        return self::ok($line_id);
    }

    /**
     * `Court::removeAward` (the line and its artisans). The domain has no version, so the handler compares the line's version just
     * before this call (P3-16, residual race documented). A line that was given is never removed (Status 3).
     *
     * @return array<string,mixed>
     */
    public function delete_line(int $court_id, int $line_id): array
    {
        $line = $this->line_row($court_id, $line_id);
        if ($line === null) {
            return self::fail(-1, 'Not found');
        }
        $closed = $this->line_closed($line);
        if ($closed !== null) {
            return $closed;
        }
        if (!(new Court())->removeAward($line_id)) {
            return self::fail(3, 'A line that was given cannot be removed.');
        }
        return self::ok($line_id);
    }

    /** The refusal for a line the court's state no longer lets anyone change (a complete court, or a line already given); else null. */
    private function line_closed(array $line): ?array
    {
        if ($line['court_status'] === 'complete') {
            return self::complete();
        }
        if ($line['status'] === 'given') {
            return self::fail(3, 'This line was already given, so it can no longer be changed.');
        }
        return null;
    }

    /** A versioned domain write that changed no row: the line is gone, its version moved (stale), or the domain refused for another reason. */
    private function write_refused(int $court_id, int $line_id, int $expected_rv, string $otherwise): array
    {
        $now = $this->line_row($court_id, $line_id);
        if ($now === null) {
            return self::fail(-1, 'Not found');
        }
        if ($now['row_version'] !== $expected_rv) {
            return ['Status' => 3, 'Error' => 'The line changed since it was read.', 'Detail' => null, 'Stale' => true];
        }
        return self::fail(3, $otherwise);
    }

    /** Whether the kingdom award exists and belongs to the kingdom (the domain's own cross-kingdom guard, made visible). */
    private function kingdom_award_in(int $kingdomaward_id, int $kingdom_id): bool
    {
        $this->db->Clear();
        $this->db->kaid = $kingdomaward_id;
        $this->db->kid = $kingdom_id;
        $rs = $this->db->DataSet('SELECT 1 AS ok FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = :kaid AND kingdom_id = :kid');
        $this->assertOk($rs, 'kingdom_award_in');
        return (bool)($rs && $rs->Next());
    }

    // ---------------------------------------------------------------------------------------------------------
    // Order, tracking and artisans (W-16.3)
    // ---------------------------------------------------------------------------------------------------------

    /** Most artisans one line can credit (the schema's `maxItems`). */
    public const ARTISANS_MAX = 50;

    /** Longest contribution text the column holds. */
    public const CONTRIBUTION_MAX = 255;

    /**
     * `Court::reorderAwards`: the running order, lines and notes together, top to bottom. $entries is a list of
     * `['type' => 'line'|'note', 'id' => int]`; the domain gives the listed entries positions 10, 20, 30 and so on in that order and
     * leaves unlisted rows where they are. Every listed id must be a line or note of THIS court and none may repeat: a stray id is
     * Status 4 and nothing moves (the domain would silently skip it). Lines already given never move (the domain skips them, as the
     * website does). A complete court is Status 3.
     *
     * @param list<array{type:string,id:int}> $entries
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function reorder_agenda(int $court_id, array $entries): array
    {
        $court = $this->court_row($court_id);
        if ($court === null) {
            return self::fail(-1, 'Not found');
        }
        if ($court['status'] === 'complete') {
            return self::complete();
        }
        $seen = [];
        $order = [];
        foreach ($entries as $e) {
            $type = (string)($e['type'] ?? '');
            $id = (int)($e['id'] ?? 0);
            if (!in_array($type, ['line', 'note'], true) || $id <= 0) {
                return self::fail(4, 'Each entry needs a type of line or note and an id.');
            }
            if (isset($seen[$type . $id])) {
                return self::fail(4, 'An entry is listed twice.');
            }
            $seen[$type . $id] = true;
            $order[] = $type === 'note' ? 'n' . $id : $id;
        }
        if ($order === []) {
            return self::fail(4, 'The order is empty.');
        }
        $on = $this->ids_on_court($court_id);
        foreach ($entries as $e) {
            if (!in_array((int)$e['id'], $e['type'] === 'note' ? $on['notes'] : $on['lines'], true)) {
                return self::fail(4, 'The order names a ' . $e['type'] . ' that is not on this court.');
            }
        }
        (new Court())->reorderAwards($court_id, $order);
        return self::ok($court_id);
    }

    /**
     * Sets one tracking value by value (P3-39e), instead of the website's cycling toggle (`updateAwardTrackingStatus`, which computes
     * `(n + 1) % 3` and so cannot be retried safely). $kind is `scroll` or `regalia` and $status 0 (not started), 1 (in progress) or 2
     * (done). Does not bump the line's version, exactly like the website's toggle. True when the line exists and now holds the value,
     * false for an unknown line, kind or status. The guards (complete court, wrong court) are `set_line_tracking`.
     */
    public function set_tracking_status(int $line_id, string $kind, int $status): bool
    {
        if (!in_array($kind, ['scroll', 'regalia'], true) || $status < 0 || $status > 2 || $line_id <= 0) {
            return false;
        }
        // Two literal statements, one per column: a column name is never spliced into the SQL.
        $this->db->Clear();
        $this->db->lid = $line_id;
        $this->db->st = $status;
        if ($kind === 'scroll') {
            $this->db->Execute('UPDATE ' . DB_PREFIX . 'court_award SET scroll_status = :st WHERE court_award_id = :lid');
        } else {
            $this->db->Execute('UPDATE ' . DB_PREFIX . 'court_award SET regalia_status = :st WHERE court_award_id = :lid');
        }
        $this->db->Clear();
        $this->db->lid = $line_id;
        $rs = $this->db->DataSet('SELECT scroll_status, regalia_status FROM ' . DB_PREFIX . 'court_award WHERE court_award_id = :lid');
        $this->assertOk($rs, 'set_tracking_status');
        return (bool)($rs && $rs->Next() && (int)$rs->{$kind . '_status'} === $status);
    }

    /**
     * The guarded tracking write: the line must be on this court and the court not complete (Status 3); then `set_tracking_status`.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function set_line_tracking(int $court_id, int $line_id, string $kind, int $status): array
    {
        if (!in_array($kind, ['scroll', 'regalia'], true) || $status < 0 || $status > 2) {
            return self::fail(4, 'The kind must be scroll or regalia and the status 0, 1 or 2.');
        }
        $line = $this->line_row($court_id, $line_id);
        if ($line === null) {
            return self::fail(-1, 'Not found');
        }
        if ($line['court_status'] === 'complete') {
            return self::complete();
        }
        if (!$this->set_tracking_status($line_id, $kind, $status)) {
            return self::fail(3, 'The tracking status could not be set.');
        }
        return self::ok($line_id);
    }

    /**
     * `Court::addArtisan`: credits a player on the line. The player must exist (Status 4), the court must not be complete (Status
     * 3) and a line holds at most 50 artisans (Status 3). On success `Detail` is the new artisan id.
     *
     * @return array<string,mixed>
     */
    public function add_artisan(int $court_id, int $line_id, int $player_id, string $contribution): array
    {
        $line = $this->line_row($court_id, $line_id);
        if ($line === null) {
            return self::fail(-1, 'Not found');
        }
        if ($line['court_status'] === 'complete') {
            return self::complete();
        }
        $contribution = trim($contribution);
        if (mb_strlen($contribution) > self::CONTRIBUTION_MAX) {
            return self::fail(4, 'The contribution is too long.');
        }
        if (!$this->player_exists($player_id)) {
            return self::fail(4, 'There is no such artisan.');
        }
        if (count((new Court())->getArtisans($line_id)) >= self::ARTISANS_MAX) {
            return self::fail(3, 'This line already credits the most artisans it can.');
        }
        $a = (new Court())->addArtisan($line_id, $player_id, $contribution);
        $id = (int)($a['CourtAwardArtisanId'] ?? 0);
        if ($id <= 0) {
            return self::fail(4, 'The artisan could not be added.');
        }
        return self::ok($id);
    }

    /** One artisan of a line as the domain returns it (`CourtAwardArtisanId`, `MundaneId`, `Persona`, `Contribution`); null when it is not on the line. */
    public function artisan_view(int $line_id, int $artisan_id): ?array
    {
        foreach ((new Court())->getArtisans($line_id) as $a) {
            if ((int)$a['CourtAwardArtisanId'] === $artisan_id) {
                return $a + ['IsLegend' => $this->is_legend((int)$a['MundaneId'])];
            }
        }
        return null;
    }

    /**
     * `Court::removeArtisan`. The artisan must be credited on THIS line of THIS court (else Status -1: an artisan of another line is
     * not found, whatever the policy proved); a complete court is Status 3.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function delete_artisan(int $court_id, int $line_id, int $artisan_id): array
    {
        $line = $this->line_row($court_id, $line_id);
        if ($line === null || $this->artisan_view($line_id, $artisan_id) === null) {
            return self::fail(-1, 'Not found');
        }
        if ($line['court_status'] === 'complete') {
            return self::complete();
        }
        (new Court())->removeArtisan($artisan_id);
        return self::ok($artisan_id);
    }

    /** The ids of every line and note on the court. @return array{lines:list<int>,notes:list<int>} */
    private function ids_on_court(int $court_id): array
    {
        $out = ['lines' => [], 'notes' => []];
        $this->db->Clear();
        $this->db->cid = $court_id;
        $rs = $this->db->DataSet('SELECT court_award_id AS id FROM ' . DB_PREFIX . 'court_award WHERE court_id = :cid');
        $this->assertOk($rs, 'ids_on_court');
        while ($rs && $rs->Next()) {
            $out['lines'][] = (int)$rs->id;
        }
        $this->db->Clear();
        $this->db->cid = $court_id;
        $rs = $this->db->DataSet('SELECT court_note_id AS id FROM ' . DB_PREFIX . 'court_note WHERE court_id = :cid');
        $this->assertOk($rs, 'ids_on_court');
        while ($rs && $rs->Next()) {
            $out['notes'][] = (int)$rs->id;
        }
        return $out;
    }

    private function is_legend(int $player_id): bool
    {
        return \Legend::isLegend($player_id);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Notes (W-16.4)
    // ---------------------------------------------------------------------------------------------------------

    /** Longest note title the column holds. */
    public const NOTE_TITLE_MAX = 150;

    /**
     * One note of THIS court as the domain returns it (`CourtNoteId`, `Title`, `Details`, `SortOrder`); null when the court has no
     * such note (a note of another court is not found), read through the uncached `Court::getCourtNotes`.
     *
     * @return array<string,mixed>|null
     */
    public function note_view(int $court_id, int $note_id): ?array
    {
        foreach ((new Court())->getCourtNotes($court_id) as $n) {
            if ((int)$n['CourtNoteId'] === $note_id) {
                return $n;
            }
        }
        return null;
    }

    /**
     * `Court::addNote`: a note at the `top` or `bottom` of the running order, created by $actor_id. The title is required (1 to 150
     * characters, Status 4); a complete court is Status 3. On success `Detail` is the new note id.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function add_note(int $actor_id, int $court_id, string $title, string $details, string $position): array
    {
        $court = $this->court_row($court_id);
        if ($court === null) {
            return self::fail(-1, 'Not found');
        }
        if ($court['status'] === 'complete') {
            return self::complete();
        }
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > self::NOTE_TITLE_MAX) {
            return self::fail(4, 'A note needs a title of 1 to ' . self::NOTE_TITLE_MAX . ' characters.');
        }
        $note = (new Court())->addNote($court_id, $title, $details, $position === 'top' ? 'top' : 'bottom', $actor_id);
        if ($note === false) {
            return self::fail(4, 'The note could not be added.');
        }
        return self::ok((int)$note['CourtNoteId']);
    }

    /**
     * PATCH over `Court::updateNote`, which rewrites the title and the details together: reads the note, overlays the keys in
     * $changes (`title`, `details`) and calls the domain once. Without If-Match the read-merge-write race is accepted. A note of
     * another court is Status -1; a complete court is Status 3; a blank or too long title is Status 4.
     *
     * @param array<string,mixed> $changes
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function update_note(int $court_id, int $note_id, array $changes): array
    {
        $court = $this->court_row($court_id);
        $note = $this->note_view($court_id, $note_id);
        if ($court === null || $note === null) {
            return self::fail(-1, 'Not found');
        }
        if ($court['status'] === 'complete') {
            return self::complete();
        }
        $title = array_key_exists('title', $changes) ? trim((string)$changes['title']) : (string)$note['Title'];
        $details = array_key_exists('details', $changes) ? (string)$changes['details'] : (string)$note['Details'];
        if ($title === '' || mb_strlen($title) > self::NOTE_TITLE_MAX) {
            return self::fail(4, 'A note needs a title of 1 to ' . self::NOTE_TITLE_MAX . ' characters.');
        }
        if (!(new Court())->updateNote($note_id, $title, $details)) {
            return self::fail(4, 'The note could not be changed.');
        }
        return self::ok($note_id);
    }

    /**
     * `Court::removeNote`. A note of another court is Status -1; a complete court is Status 3.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function delete_note(int $court_id, int $note_id): array
    {
        $court = $this->court_row($court_id);
        if ($court === null || $this->note_view($court_id, $note_id) === null) {
            return self::fail(-1, 'Not found');
        }
        if ($court['status'] === 'complete') {
            return self::complete();
        }
        (new Court())->removeNote($note_id);
        return self::ok($note_id);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Running court: stage, unstage, skip, pass to local (W-17.1)
    // ---------------------------------------------------------------------------------------------------------

    /**
     * The guard every run-of-court write shares (P3-40c): the line must be on this court (else Status -1), the court must not be
     * complete (Status 3, the one complete-court refusal) and must be published (Status 3: a draft is still being planned, and the
     * website refuses the same). Returns the refusal, or null when the write may go ahead.
     */
    private function run_closed(?array $line): ?array
    {
        if ($line === null) {
            return self::fail(-1, 'Not found');
        }
        if ($line['court_status'] === 'complete') {
            return self::complete();
        }
        if ($line['court_status'] !== 'published') {
            return self::fail(3, 'The court must be published before court is run.');
        }
        return null;
    }

    /**
     * Whether the line's recommendation was soft-deleted (granted elsewhere or dismissed) since the line was planned. Such a line is not
     * staged, passed to local or committed: the honour may already be on the player's record, and a dismissed recommendation's text is
     * withheld everywhere else. A walk-on (no recommendation) is never closed.
     */
    private function line_rec_closed(array $line): bool
    {
        $rid = (int)$line['recommendations_id'];
        if ($rid <= 0) {
            return false;
        }
        $rec = Ork3::$Lib->recommendationvisibility->loadRec($rid);
        return $rec === null || $rec['Deleted'];
    }

    /**
     * Whether $actor_id is the line's RECIPIENT and its recommendation is one they may not see (Monarchy Only). Such a caller is
     * answered exactly as for a walk-on, so nothing reveals that a hidden recommendation backs their own line (review M-3; the same
     * rule as `Court::withholdHiddenRecs`, which shows them the line as a walk-on).
     */
    private function rec_hidden_from(array $line, int $actor_id): bool
    {
        $rid = (int)$line['recommendations_id'];
        return $rid > 0 && $actor_id > 0 && $actor_id === (int)$line['mundane_id']
            && !Ork3::$Lib->recommendationvisibility->canSeeRecId($actor_id, $rid);
    }

    /** The refusal for a line whose recommendation is closed. */
    private static function rec_closed(): array
    {
        return self::fail(3, 'The recommendation behind this line was already granted or dismissed. Skip the line, or restore the recommendation first.');
    }

    /** Whether the court was dated before today (a Legend may then be credited as the giver; an undated court counts as today). */
    private static function held_before_today(?string $court_date): bool
    {
        $d = trim((string)$court_date);
        return $d !== '' && self::valid_date($d) && $d < date('Y-m-d');
    }

    /**
     * Stages a line (`Court::stageAward`, the website's "grant at court"): captures who gave it, the rank and the citation, and marks it
     * `staged`, with the caller's version `$expected_rv`. Nothing reaches the player's record until the court is finalized. $f holds
     * `given_by_id` (required), `rank` (null keeps the line's rank) and `public_comment` (null keeps the line's citation; a stored
     * citation that is a hidden recommendation's text is not carried over).
     *
     * The domain answers a bare false for every refusal, so each is made visible first: an unknown giver, a Legend giving at a court held
     * today or later, and a citation that is a Monarchy Only recommendation's text are Status 4; a line that is already staged, given or
     * skipped, or whose recommendation was closed, is Status 3 (except for the line's recipient when that recommendation is hidden
     * from them: they are answered as for a walk-on, M-3); a moved version is Status 3 with `Stale`.
     *
     * @param array{given_by_id:int,rank:?int,public_comment:?string} $f
     * @return array<string,mixed>
     */
    public function stage_line(int $actor_id, int $court_id, int $line_id, array $f, int $expected_rv): array
    {
        $line = $this->line_row($court_id, $line_id);
        $closed = $this->run_closed($line);
        if ($closed !== null) {
            return $closed;
        }
        if ($line['status'] === 'given') {
            return self::fail(3, 'This line was already given.');
        }
        if ($line['status'] === 'staged') {
            return self::fail(3, 'This line is already staged; unstage it first to change who gave it.');
        }
        if ($line['status'] === 'cancelled') {
            return self::fail(3, 'This line was skipped; set it back to planned before staging it.');
        }
        // A recipient who may not see the line's recommendation is treated as for a walk-on (M-3); finalize refuses neutrally.
        if (!$this->rec_hidden_from($line, $actor_id) && $this->line_rec_closed($line)) {
            return self::rec_closed();
        }
        $giver = (int)$f['given_by_id'];
        if (!$this->player_exists($giver)) {
            return self::fail(4, 'There is no such giver.');
        }
        if (\Legend::isLegend($giver) && !self::held_before_today($line['court_date'])) {
            return self::fail(4, 'A Legend cannot be credited as the giver at a court held today or later.');
        }
        $domain = new Court();
        if ($f['public_comment'] === null) {
            $comment = $line['public_comment'];
            if ($comment !== '' && $domain->isHiddenRecCitation($line_id, $comment)) {
                $comment = ''; // never carry a hidden recommendation's text forward as the citation
            }
        } else {
            $comment = trim((string)$f['public_comment']);
            if ($domain->isHiddenRecCitation($line_id, $comment)) {
                return self::fail(4, Court::HIDDEN_CITATION_MESSAGE);
            }
        }
        $rank = $f['rank'] === null ? $line['rank'] : (int)$f['rank'];
        // The one rank rule (wave 3C review I-1): a line drawn from a recommendation is given at its rank or higher, since
        // committing it closes the recommendation as granted. Not for a recipient the recommendation is hidden from (M-3).
        $recRank = $line['recommendations_id'] > 0 && !$this->rec_hidden_from($line, $actor_id)
            ? $this->rec_rank($line['recommendations_id'], $line['mundane_id']) : null;
        if ($recRank !== null && !ApiDataRecommendations::rank_fulfils($rank, $recRank)) {
            return self::fail(4, 'A line for a recommendation is given at the recommended rank or higher.');
        }
        if (!$domain->stageAward($line_id, $giver, $comment, $rank, $expected_rv)) {
            return $this->write_refused($court_id, $line_id, $expected_rv, 'The line could not be staged.');
        }
        return self::ok($line_id);
    }

    /**
     * Undoes a stage (`Court::unstageAward`): `staged` back to `planned`, clearing the captured giver and keeping the public comment, with the caller's
     * version. A line that is not staged is Status 3; a moved version is Status 3 with `Stale`.
     *
     * @return array<string,mixed>
     */
    public function unstage_line(int $court_id, int $line_id, int $expected_rv): array
    {
        $line = $this->line_row($court_id, $line_id);
        $closed = $this->run_closed($line);
        if ($closed !== null) {
            return $closed;
        }
        if ($line['status'] !== 'staged') {
            return self::fail(3, 'This line is not staged.');
        }
        if (!(new Court())->unstageAward($line_id, $expected_rv)) {
            return $this->write_refused($court_id, $line_id, $expected_rv, 'This line is no longer staged.');
        }
        return self::ok($line_id);
    }

    /**
     * Skips a line (`Court::skipAward`): it becomes `cancelled`, from any state but `given`, with the caller's version. A staged line can
     * be skipped (it then is not committed). A given line is Status 3; a moved version is Status 3 with `Stale`.
     *
     * @return array<string,mixed>
     */
    public function skip_line(int $court_id, int $line_id, int $expected_rv): array
    {
        $line = $this->line_row($court_id, $line_id);
        $closed = $this->run_closed($line);
        if ($closed !== null) {
            return $closed;
        }
        if ($line['status'] === 'given') {
            return self::fail(3, 'This line was already given and can no longer be skipped.');
        }
        if (!(new Court())->skipAward($line_id, $expected_rv)) {
            return $this->write_refused($court_id, $line_id, $expected_rv, 'This line can no longer be skipped.');
        }
        return self::ok($line_id);
    }

    /**
     * Hands a recommendation-backed line down to the recipient's local park (the website's `pass_award_to_local`): marks the
     * recommendation passed to local through `Player::SetRecommendationPassedToLocal` with the caller's token, then removes the line
     * (`Court::removeAward`). The recommendation's own rule stands: the caller needs kingdom create authority over the RECIPIENT's
     * kingdom (a park officer, or an officer of another kingdom, is Status 5), and a recommendation they may not see is Status 5 too, so
     * a hidden one never shows. A walk-on, a line already staged, given or skipped, and a line whose recommendation was closed are Status
     * 3, checked before anything is written; the line's recipient, when its recommendation is hidden from them, gets the walk-on
     * answer (M-3). A complete court is Status 3; a draft court may pass lines (website parity).
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function pass_line_to_local(int $actor_id, int $court_id, int $line_id, string $token): array
    {
        $line = $this->line_row($court_id, $line_id);
        if ($line === null) {
            return self::fail(-1, 'Not found');
        }
        if ($line['court_status'] === 'complete') {
            return self::complete();
        }
        // The recipient of a line whose recommendation is hidden from them gets the walk-on answer (M-3).
        if ($line['recommendations_id'] <= 0 || $this->rec_hidden_from($line, $actor_id)) {
            return self::fail(3, 'This line has no recommendation behind it, so it cannot be passed to the local park.');
        }
        if ($line['status'] === 'given') {
            return self::fail(3, 'This line was already given, so it cannot be passed to the local park.');
        }
        if (in_array($line['status'], ['staged', 'cancelled'], true)) {
            return self::fail(3, 'This line is already resolved on this court, so it cannot be passed to the local park.');
        }
        if ($this->line_rec_closed($line)) {
            return self::rec_closed();
        }
        $r = Ork3::$Lib->player->SetRecommendationPassedToLocal([
            'Token' => $token,
            'RecommendationsId' => $line['recommendations_id'],
            'Passed' => 1,
        ]);
        $status = is_array($r) && isset($r['Status']) && !is_array($r['Status']) ? (int)$r['Status'] : 1;
        if ($status === 5 || $status === 4) {
            // 4 is the domain's answer for a recommendation the caller may not see: answered like a refusal, so it never shows.
            return ['Status' => 5, 'Error' => 'No authorization', 'Detail' => 'Only an officer of the recipient\'s kingdom may pass this recommendation to the local park.'];
        }
        if ($status !== 0) {
            return self::fail(1, 'The recommendation could not be passed to the local park.');
        }
        if (!(new Court())->removeAward($line_id)) {
            return self::fail(3, 'This line was already given, so it stays on the court.');
        }
        return self::ok($line_id);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Bulk staging and prepopulation (W-17.2)
    // ---------------------------------------------------------------------------------------------------------

    /** The court-level guard of a run-of-court write (P3-40c): -1 unknown, 3 complete, 3 not published; else null. */
    private function court_run_closed(?array $court): ?array
    {
        if ($court === null) {
            return self::fail(-1, 'Not found');
        }
        if ($court['status'] === 'complete') {
            return self::complete();
        }
        if ($court['status'] !== 'published') {
            return self::fail(3, 'The court must be published before court is run.');
        }
        return null;
    }

    /**
     * Stages every `planned` line of the court at once (`Court::bulkStagePlanned`, the website's "record grants" in plan mode), crediting
     * the court's default giver (its Monarch: the park's for a park court, else the kingdom's; the giver roster frozen at publishing for
     * a court held before today) on every line that has no giver yet. Rank and citation stay as planned; `announced` lines are left
     * alone, as on the website. A court with no default giver is Status 3 (stage lines one by one instead), and so is a default giver
     * who is a Legend at a court held today or later (the domain would silently stage nothing). On success `Detail` holds `staged` (lines
     * staged now), `staged_count` (staged lines on the court) and `given_by_id`.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function bulk_stage(int $court_id): array
    {
        $court = $this->court_row($court_id);
        $closed = $this->court_run_closed($court);
        if ($closed !== null) {
            return $closed;
        }
        $domain = new Court();
        $givers = $domain->getCourtGiverOptions($court_id);
        $giver = (int)($givers['default']['mundane_id'] ?? 0);
        if ($giver <= 0) {
            return self::fail(3, 'This court has no Monarch to credit, so its lines cannot be staged together. Stage them one by one, choosing the giver.');
        }
        if (\Legend::isLegend($giver) && !self::held_before_today($court['court_date'])) {
            return self::fail(3, 'The court\'s Monarch is a Legend, who cannot be credited at a court held today or later. Stage the lines one by one.');
        }
        $staged = (int)$domain->bulkStagePlanned($court_id, $giver);
        return self::ok(['staged' => $staged, 'staged_count' => (int)$domain->countStagedAwards($court_id), 'given_by_id' => $giver]);
    }

    /**
     * Copies onto this court what the last completed court at the same level (the same kingdom, and the same park or none) left
     * ungiven (`Court::getUngrantedFromLastCourt`, the website's prepopulate): each line the recipient still does not hold, as `planned`,
     * through `Court::addAward` with the ACTOR as the caller (so a Monarchy Only recommendation they may not see is not copied). A line
     * already on this court (the same recipient, award and rank) is left alone; a line whose recommendation was since granted or
     * dismissed, or that the domain refuses, is skipped. Re-running adds nothing new. On success `Detail` holds `added` and `skipped`.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function prepopulate_court(int $actor_id, int $court_id): array
    {
        $court = $this->court_row($court_id);
        $closed = $this->court_run_closed($court);
        if ($closed !== null) {
            return $closed;
        }
        $domain = new Court();
        $rows = $domain->getUngrantedFromLastCourt($court['kingdom_id'], $court['park_id']);
        $existing = $domain->getCourtAwardKeys($court_id);
        $vis = Ork3::$Lib->recommendationvisibility;
        $added = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $key = (int)$row['MundaneId'] . ':' . (int)$row['KingdomAwardId'] . ':' . (int)$row['Rank'];
            if (isset($existing[$key])) {
                continue;
            }
            $rid = (int)$row['RecommendationsId'];
            if ($rid > 0) {
                $rec = $vis->loadRec($rid);
                if ($rec === null || $rec['Deleted']) {
                    $skipped++;
                    continue;
                }
            }
            $res = $domain->addAward(
                $court_id,
                $court['kingdom_id'],
                (int)$row['MundaneId'],
                (int)$row['KingdomAwardId'],
                (int)$row['Rank'],
                $rid,
                $row['PassToLocal'] ? 1 : 0,
                (string)$row['Notes'],
                (string)$row['PublicComment'],
                false,
                $actor_id
            );
            if ($res === false) {
                $skipped++;
                continue;
            }
            $existing[$key] = true;
            if (!empty($res['AlreadyOnCourt'])) {
                continue; // its recommendation was already on the court under another honor: nothing was added
            }
            $added++;
        }
        return self::ok(['added' => $added, 'skipped' => $skipped]);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Finalize (W-17.3)
    // ---------------------------------------------------------------------------------------------------------

    /** Seconds a finalize waits for a named lock (the court's, or an honour's) before giving up; the same as a W-03 grant. */
    public const LOCK_WAIT = 5;

    /** The fixed per-line texts of a finalize failure: the domain's own text can carry an exception message, so it is never echoed. */
    private const LINE_ERRORS = [
        'needs_review' => 'This line was marked given but no award is linked to it (an earlier finalize stopped part way). It is never granted again automatically: check the recipient\'s awards and resolve the line on the website.',
        'rank_changed' => 'The line was restaged at another rank while it was being committed, and the award was recorded at the rank it now shows. Check it on the recipient\'s record and resolve the line on the website.',
        'not_committable' => 'You cannot commit this line. Another court manager must finalize it, or skip it.',
        'busy' => 'Another grant of this honour was in progress. The line is still staged; finalize again.',
        'not_authorized' => 'You may not grant awards to this recipient (it needs authority over the recipient\'s home park). The line is still staged.',
        'no_giver' => 'No giver is recorded for this line. Unstage it and stage it again with the giver.',
        'recommendation_closed' => 'The recommendation behind this line was granted or dismissed since it was planned. Skip the line, or restore the recommendation.',
        'recommendation_mismatch' => 'This line does not match the recommendation it was planned for (another award, or a rank below the recommended one), so committing it would close that recommendation falsely. Skip the line, or plan a new one for the recommended award and rank.',
        'grant_failed' => 'The award could not be recorded. The line is still staged; finalize again.',
    ];

    /** The named lock that serialises two finalizes of one court (a second waits, then finds nothing left to commit). */
    public static function finalize_lock_name(int $court_id): string
    {
        return ApiNamedLock::lock_name('court_finalize:' . $court_id);
    }

    /** The court domain finalize commits through. A seam for the tests, which simulate a restage inside the domain's commit. */
    protected function court_domain(): Court
    {
        return new Court();
    }

    /** Seconds to wait for a lock. A seam for the tests, which never wait. */
    protected function lock_wait(): int
    {
        return self::LOCK_WAIT;
    }

    /**
     * Closes the granted honour's other recommendations through W-15's one close path (`ApiDataRecommendations::close_granted_cluster`:
     * visible, live, made on or before the grant, private-kingdom gate, liveness re-read). The caller holds the honour's lock. A seam for
     * the tests, which make it fail.
     *
     * @return array{Resolved:int,Remaining:int,Gated:bool}
     */
    protected function close_cluster(int $actor_id, string $token, array $line, string $granted): array
    {
        return (new ApiDataRecommendations())->close_granted_cluster($actor_id, $token, $line['mundane_id'], $line['kingdomaward_id'], $line['rank'], $granted);
    }

    /**
     * Finalizes a court: the website's `CourtAjax.finalize_court` sequence, here so no handler orchestrates it (P3-40, plan section 4
     * item 7). In order, under the court's own named lock (`finalize_lock_name`; a second finalize of the same court waits, and is
     * `Busy` after LOCK_WAIT seconds):
     *
     *   1. the court must exist (-1), be published (3; a draft is still planned), not complete (3: finalized already, so a re-run
     *      without the idempotency key grants nothing) and not dated after today (3: no award is granted with a future date, M-4);
     *   2. with $skip_remaining, every `planned` or `announced` line is cancelled first (`Court::cancelUnresolved`);
     *   3. a line left `given` with no award linked (a crash between the claim and the grant) is reported `error` / `needs_review` and is
     *      NEVER re-granted (P3-40a);
     *   4. every `staged` line in running order (`Court::getStagedAwards`, read once), each through `finalize_line`, which re-reads the
     *      line under its honour locks and re-locks once for a line restaged meanwhile (review I-1; a line given meanwhile is `noop`,
     *      unstaged or skipped meanwhile `skipped`, M-2); then:
     *        - the same honour (recipient, kingdom award, rank) already committed by an earlier line of THIS run: the line is skipped
     *          (`Court::skipAward`, cancelled) and reported `duplicate` / `same_court`;
     *        - a line whose recommendation was granted or dismissed since it was planned: `error` / `recommendation_closed`, left staged
     *          (the honour may already be on the record; nothing is claimed);
     *        - otherwise, under the honour's named lock (`ApiDataAwards::grant_lock_name` for the line's rank and, for a recommendation-
     *          backed line, the recommendation's own rank, taken in sorted order: exactly the locks a W-03 grant of that honour takes, so a
     *          finalize and an API grant of one honour never run at the same time), `Court::commitStagedAward`: the atomic claim (`staged`
     *          to `given`; a line another finalize claimed first is `noop`), the giver backstop (`no_giver`), the permanent-record
     *          duplicate guard (the same honour on the court's date: the line is cancelled, `duplicate` / `ledger`), `Player::AddAward`
     *          with the caller's token (it authorizes on the RECIPIENT's home park, so a recipient outside the caller's authority is
     *          `error` / `not_authorized`, website parity, P3-40b), the award linked to the line, and the line's own recommendation closed.
     *          A failed grant leaves the line staged, its reason recorded on the line by the domain. A lock not granted in time is
     *          `error` / `busy`, the line untouched;
     *   5. right after each successful commit, still under the honour's lock (never taken twice: GET_LOCK is re-entrant per connection),
     *      the honour's other recommendations are closed as granted through W-15's one close path,
     *      `ApiDataRecommendations::close_granted_cluster` (coordinator ruling, replacing the domain's unbounded
     *      `ResolveRecommendationCluster`): only live ones the caller may see, made on or before the new award's date, behind the
     *      private-kingdom gate, each re-read just before it is closed. It never undoes a grant: a failure (`failed`), or recommendations
     *      the caller may see still open afterwards (`remaining`, e.g. made after the court's date) is a `cluster_warnings` entry.
     *      Recommendations the caller may not see or close are never reported;
     *   6. the court is completed (`Court::setCourtFinalized`, by $actor_id) only when no line is `error`. Otherwise it stays published
     *      and finalize can run again: only lines still staged are tried.
     *
     * Status 0 even when lines failed (partial success is the documented outcome); `Detail` holds `completed`, `committed`,
     * `cancelled` (by $skip_remaining), `lines` (one entry per line considered: `line_id`, `recipient_id`, `kingdom_award_id`, `rank`,
     * `result` ok|noop|duplicate|skipped|error, `player_award_id`, `code`, `detail`, `duplicate_of_line_id`) and `cluster_warnings`
     * (`player_id`, `kingdom_award_id`, `rank`, `code` failed|remaining, `detail`).
     *
     * @return array<string,mixed>
     */
    public function finalize_court(int $court_id, int $actor_id, string $token, bool $skip_remaining): array
    {
        $locks = new ApiNamedLock();
        $courtLock = self::finalize_lock_name($court_id);
        if (!$locks->acquire_lock($courtLock, $this->lock_wait())) {
            return ['Status' => 1, 'Error' => 'Busy', 'Detail' => null, 'Busy' => true];
        }
        try {
            return $this->finalize_locked($court_id, $actor_id, $token, $skip_remaining);
        } finally {
            $locks->release_all([$courtLock]);
        }
    }

    /** Steps 1 to 6 of finalize_court, under the court's lock. */
    private function finalize_locked(int $court_id, int $actor_id, string $token, bool $skip_remaining): array
    {
        $court = $this->court_row($court_id);
        if ($court === null) {
            return self::fail(-1, 'Not found');
        }
        if ($court['status'] === 'complete') {
            return self::fail(3, 'This court is already finalized.');
        }
        if ($court['status'] !== 'published') {
            return self::fail(3, 'The court must be published before it is finalized.');
        }
        $date = trim((string)$court['court_date']);
        // Today on the database clock, the one clock for award dates (ApiDataAwards::db_today, CL-P3C).
        if ($date !== '' && self::valid_date($date) && $date > (new ApiDataAwards())->db_today()) {
            return self::fail(3, 'This court is dated after today. Finalize it on or after its date, so no award carries a future date.');
        }
        $domain = $this->court_domain();
        $cancelled = $skip_remaining ? (int)$domain->cancelUnresolved($court_id) : 0;

        $results = [];
        $committed = 0;
        $committedHonours = [];
        $warnings = [];
        $eventId = (int)$domain->getEventIdFromCalendarDetail($court['event_calendardetail_id']);
        foreach ($domain->getStagedAwards($court_id, $actor_id) as $row) {
            $result = $this->finalize_line($domain, $court_id, (int)$row['CourtAwardId'], $row, $actor_id, $token, $eventId, $committedHonours, $warnings);
            if ($result === null) {
                continue; // removed since the read: nothing to commit or report
            }
            if ($result['player_award_id'] !== null) {
                $committed++;
            }
            $results[] = $result;
        }
        foreach ($this->unlinked_given_lines($court_id) as $line) {
            $results[] = self::line_result($line, 'error', null, 'needs_review');
        }

        $completed = true;
        foreach ($results as $r) {
            if ($r['result'] === 'error') {
                $completed = false;
                break;
            }
        }
        if ($completed) {
            $domain->setCourtFinalized($court_id, $actor_id);
        }
        return self::ok([
            'completed' => $completed,
            'committed' => $committed,
            'cancelled' => $cancelled,
            'lines' => $results,
            'cluster_warnings' => $warnings,
        ]);
    }

    /**
     * Step 4 for one staged line (review I-1). The line is read, its honour locks are taken, and it is read AGAIN under the locks: the
     * honour (recipient, award, rank, recommendation) is what the locks were taken for, so if a co-manager restaged it at another rank
     * meanwhile, the locks are released and taken again for the new honour, once; a line that keeps changing is `error`/`busy`. A line
     * no longer staged is `noop` (given by someone else) or `skipped` (`unstaged`, or `cancelled`) (M-2). Everything after (the duplicate
     * key, the commit, the result's rank and the cluster close) uses the line as read under the locks. `commitStagedAward` re-reads the
     * rank itself with no version guard, so if the rank it granted still differs from the locked one (a restage in that last instant),
     * the line is `error`/`needs_review` with the award id and its own detail, and no cluster is closed for it. Returns null for a line that was removed.
     *
     * @param array<string,int> $committedHonours honour key => line id, this run
     * @param list<array<string,mixed>> $warnings cluster warnings, this run
     */
    private function finalize_line(Court $domain, int $court_id, int $lineId, array $row, int $actor_id, string $token, int $eventId, array &$committedHonours, array &$warnings): ?array
    {
        $line = $this->line_row($court_id, $lineId);
        $held = [];
        for ($attempt = 0; ; $attempt++) {
            if ($line === null) {
                return null;
            }
            if ($line['status'] !== 'staged') {
                return self::moved_result($line);
            }
            $held = $this->lock_honour($line);
            if ($held === null) {
                return self::line_result(self::base_of($line), 'error', null, 'busy');
            }
            $now = $this->line_row($court_id, $lineId);
            if ($now !== null && $now['status'] === 'staged' && self::same_honour($now, $line)) {
                $line = $now;
                break;
            }
            (new ApiNamedLock())->release_all($held);
            if ($now !== null && $now['status'] === 'staged' && $attempt >= 1) {
                return self::line_result(self::base_of($now), 'error', null, 'busy');
            }
            $line = $now; // gone, no longer staged, or restaged: decided above on the next pass
        }
        try {
            $base = self::base_of($line);
            $honour = $line['mundane_id'] . ':' . $line['kingdomaward_id'] . ':' . $line['rank'];
            if (isset($committedHonours[$honour])) {
                $domain->skipAward($lineId);
                return self::line_result($base, 'duplicate', null, 'same_court', $committedHonours[$honour]);
            }
            if ($this->line_rec_closed($line)) {
                // The recipient may not learn that a hidden recommendation backs their own line (M-3).
                return self::line_result($base, 'error', null, $this->rec_hidden_from($line, $actor_id) ? 'not_committable' : 'recommendation_closed');
            }
            // Re-review R-1: committing a line closes its recommendation as granted, so the line must fit it (its kingdom award,
            // at its rank or higher: the one rank rule). This one check covers lines made on the website, lines carried over by
            // prepopulation, older lines, and a recipient who staged their own line below a recommendation hidden from them.
            if (!$this->line_fits_rec($line)) {
                return self::line_result($base, 'error', null, $this->rec_hidden_from($line, $actor_id) ? 'not_committable' : 'recommendation_mismatch');
            }
            $res = $domain->commitStagedAward($lineId, ['Token' => $token, 'Row' => $row, 'EventId' => $eventId]);
            $status = (string)($res['status'] ?? 'error');
            if ($status === 'ok') {
                $award = (int)$res['award_id'];
                $granted = (int)($res['row']['Rank'] ?? $line['rank']);
                if ($granted !== $line['rank']) {
                    return self::line_result(['rank' => $granted] + $base, 'error', $award, 'needs_review', null, 'rank_changed');
                }
                $committedHonours[$honour] = $lineId;
                $warning = $this->close_honour($line, $award, $actor_id, $token);
                if ($warning !== null) {
                    $warnings[] = $warning;
                }
                return self::line_result($base, 'ok', $award);
            }
            if ($status === 'duplicate') {
                return self::line_result($base, 'duplicate', null, 'ledger');
            }
            if ($status === 'noop') {
                $now = $this->line_row($court_id, $lineId);
                return $now === null ? null : self::moved_result($now);
            }
            return self::line_result($base, 'error', null, self::commit_error_code((string)($res['error'] ?? '')));
        } finally {
            (new ApiNamedLock())->release_all($held);
        }
    }

    /**
     * Whether a line fits the recommendation behind it (true for a walk-on): the recommendation is about the line's recipient and for
     * its kingdom award, and the line's rank is at or above the recommended rank (`ApiDataRecommendations::rank_fulfils`). Read under
     * the honour lock, from the row itself (never through the viewer's visibility).
     */
    private function line_fits_rec(array $line): bool
    {
        if ($line['recommendations_id'] <= 0) {
            return true;
        }
        $rec = (new ApiDataRecommendations())->rec_row($line['recommendations_id']);
        return $rec !== null && $rec['recipient_id'] === $line['mundane_id'] && $rec['kingdom_award_id'] === $line['kingdomaward_id']
            && ApiDataRecommendations::rank_fulfils($line['rank'], $rec['rank']);
    }

    /** Whether two reads of a line name the same honour (the locks' key) and the same recommendation. */
    private static function same_honour(array $a, array $b): bool
    {
        return $a['mundane_id'] === $b['mundane_id'] && $a['kingdomaward_id'] === $b['kingdomaward_id']
            && $a['rank'] === $b['rank'] && $a['recommendations_id'] === $b['recommendations_id'];
    }

    /** @return array{line_id:int,recipient_id:int,kingdom_award_id:int,rank:int} */
    private static function base_of(array $line): array
    {
        return ['line_id' => $line['court_award_id'], 'recipient_id' => $line['mundane_id'], 'kingdom_award_id' => $line['kingdomaward_id'], 'rank' => $line['rank']];
    }

    /** A line that left `staged` under finalize (M-2): given meanwhile is `noop`; unstaged or skipped meanwhile is `skipped`. */
    private static function moved_result(array $line): array
    {
        if ($line['status'] === 'given') {
            return self::line_result(self::base_of($line), 'noop');
        }
        return self::line_result(self::base_of($line), 'skipped', null, $line['status'] === 'cancelled' ? 'cancelled' : 'unstaged');
    }

    /**
     * Takes the honour locks a W-03 grant of this line's honour would take: the line's rank and, for a recommendation-backed line, the
     * recommendation's own rank, in sorted order. Returns the names held, or null (nothing held) when one is not granted in time.
     *
     * @return list<string>|null
     */
    private function lock_honour(array $line): ?array
    {
        $ranks = [$line['rank']];
        $recRank = $this->rec_rank($line['recommendations_id'], $line['mundane_id']);
        if ($recRank !== null) {
            $ranks[] = $recRank;
        }
        $ranks = array_values(array_unique($ranks));
        sort($ranks);
        $locks = new ApiNamedLock();
        $held = [];
        foreach ($ranks as $rank) {
            $name = ApiDataAwards::grant_lock_name($line['mundane_id'], $line['kingdomaward_id'], $rank);
            if (!$locks->acquire_lock($name, $this->lock_wait())) {
                $locks->release_all($held);
                return null;
            }
            $held[] = $name;
        }
        return $held;
    }

    /** The rank of the line's recommendation when it is about the line's recipient; else null. */
    private function rec_rank(int $rec_id, int $recipient): ?int
    {
        if ($rec_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->rid = $rec_id;
        $rs = $this->db->DataSet('SELECT mundane_id, COALESCE(rank, 0) AS rec_rank FROM ' . DB_PREFIX . 'recommendations WHERE recommendations_id = :rid');
        $this->assertOk($rs, 'rec_rank');
        if (!$rs || !$rs->Next() || (int)$rs->mundane_id !== $recipient) {
            return null;
        }
        return (int)$rs->rec_rank;
    }

    /** Lines of the court left `given` with no award linked (P3-40a), in running order. @return list<array<string,int>> */
    private function unlinked_given_lines(int $court_id): array
    {
        $this->db->Clear();
        $this->db->cid = $court_id;
        $rs = $this->db->DataSet(
            'SELECT court_award_id, mundane_id, kingdomaward_id, rank FROM ' . DB_PREFIX . 'court_award'
            . " WHERE court_id = :cid AND status = 'given' AND (award_id IS NULL OR award_id = 0) ORDER BY sort_order, court_award_id"
        );
        $this->assertOk($rs, 'unlinked_given_lines');
        $out = [];
        while ($rs && $rs->Next()) {
            $out[] = ['line_id' => (int)$rs->court_award_id, 'recipient_id' => (int)$rs->mundane_id, 'kingdom_award_id' => (int)$rs->kingdomaward_id, 'rank' => (int)$rs->rank];
        }
        return $out;
    }

    /**
     * Step 5 for one committed honour, still under the honour's lock: its other recommendations made on or before the grant's date are
     * closed through the shared close path. Returns a warning (`failed`: the close threw; `remaining`: recommendations the caller may see
     * are still open, e.g. made after the court's date), or null. A private kingdom's recommendations a caller may not close are left
     * alone and never reported.
     */
    private function close_honour(array $line, int $award_id, int $actor_id, string $token): ?array
    {
        $base = ['player_id' => $line['mundane_id'], 'kingdom_award_id' => $line['kingdomaward_id'], 'rank' => $line['rank']];
        try {
            $granted = $this->award_date($award_id);
            if ($granted === null) {
                throw new \RuntimeException('the new award ' . $award_id . ' has no date');
            }
            $closed = $this->close_cluster($actor_id, $token, $line, $granted);
            if (empty($closed['Gated']) && (int)($closed['Remaining'] ?? 0) > 0) {
                return $base + ['code' => 'remaining', 'detail' => 'The award was recorded. Some of its recommendations stay open: they were made after the court, or could not be closed. Check them in the recommendations list.'];
            }
            return null;
        } catch (\Throwable $e) {
            error_log('ApiDataCourts::finalize_court cluster close failed (player ' . $line['mundane_id'] . ', award ' . $line['kingdomaward_id'] . '): ' . $e->getMessage());
            return $base + ['code' => 'failed', 'detail' => 'The award was recorded, but its other recommendations could not be closed. Close them in the recommendations list.'];
        }
    }

    /** The date (Y-m-d) of a player award, or null. */
    private function award_date(int $award_id): ?string
    {
        $this->db->Clear();
        $this->db->aid = $award_id;
        $rs = $this->db->DataSet('SELECT date FROM ' . DB_PREFIX . 'awards WHERE awards_id = :aid');
        $this->assertOk($rs, 'award_date');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $d = substr(trim((string)$rs->date), 0, 10);
        return $d === '' || $d === '0000-00-00' ? null : $d;
    }

    /** The finalize code of a `commitStagedAward` error, from the domain's text; the text itself is never echoed. */
    private static function commit_error_code(string $error): string
    {
        if (str_starts_with($error, 'No giver recorded')) {
            return 'no_giver';
        }
        $refused = class_exists('ServiceErrorMessages') ? \ServiceErrorMessages::NoAuthorization : 'You do not have privileges to perform this action.';
        if (str_starts_with($error, $refused)) {
            return 'not_authorized';
        }
        return 'grant_failed';
    }

    /** One `lines` entry of a finalize answer. */
    private static function line_result(array $base, string $result, ?int $award = null, ?string $code = null, ?int $duplicateOf = null, ?string $detailKey = null): array
    {
        return [
            'line_id' => (int)$base['line_id'],
            'recipient_id' => (int)$base['recipient_id'],
            'kingdom_award_id' => (int)$base['kingdom_award_id'],
            'rank' => (int)$base['rank'],
            'result' => $result,
            'player_award_id' => $award !== null && $award > 0 ? $award : null,
            'code' => $code,
            'detail' => $result === 'error' ? self::LINE_ERRORS[$detailKey ?? $code] : null,
            'duplicate_of_line_id' => $duplicateOf,
        ];
    }

    // ---------------------------------------------------------------------------------------------------------
    // Shared
    // ---------------------------------------------------------------------------------------------------------

    /** @return array{Status:int,Error:string,Detail:mixed} */
    protected static function ok(mixed $detail = null): array
    {
        return ['Status' => 0, 'Error' => '', 'Detail' => $detail];
    }

    /** @return array{Status:int,Error:string,Detail:mixed} */
    protected static function fail(int $status, string $error): array
    {
        return ['Status' => $status, 'Error' => $error, 'Detail' => null];
    }

    /** The one refusal of a write to a finalized court (P3-39a). */
    protected static function complete(): array
    {
        return self::fail(3, 'This court is complete, so it can no longer be changed.');
    }

    /** '' (undated) or a real calendar date `YYYY-MM-DD`. */
    protected static function valid_date(string $d): bool
    {
        if ($d === '') {
            return true;
        }
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /** A DataSet call never returns false: a failed query is visible only in its SQLSTATE (and would read as "no rows"). */
    protected function assertOk($rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataCourts::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
