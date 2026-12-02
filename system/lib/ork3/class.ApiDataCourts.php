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
    public function agenda(int $court_id, int $viewer_id): ?array
    {
        $court = new Court();
        $detail = $court->getCourtDetail($court_id);
        if ($detail === null) {
            return null;
        }
        return [
            'detail' => $detail,
            'state' => $court->getCourtState($court_id),
            'lines' => array_values($court->getCourtAwards($court_id, $viewer_id)),
            'notes' => array_values($court->getCourtNotes($court_id)),
        ];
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
            if ($mode !== null) {
                $court->setCourtMode($court_id, $mode);
            }
            if ($row['recorder_mundane_id'] <= 0) {
                $recorder = (int)$court->getDefaultRecorder($row['kingdom_id'], $row['park_id']);
                $court->updateCourt($court_id, ['RecorderMundaneId' => $recorder > 0 ? $recorder : $actor_id]);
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
