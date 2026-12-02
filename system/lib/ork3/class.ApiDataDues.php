<?php

/**
 * Dues writes for API v2 (orkservice/Api/src/V2/Resources/PlayerDuesWriteResource.php, task W-04, ruling P3-27).
 * Dues live in `ork_dues` (the GetDuesPaidList source), never the legacy `ork_split`. The two write wrappers guard
 * what `Player::AddDues` and `Player::RevokeDues` do not check, then call them once; both return the standard FLAT
 * status (0; 3 -> 409; 4 -> 422; 5 -> 403; P3-06). New SQL here uses bound parameters only; public methods have an
 * underscore in their name. No authorization logic: the route policy and the domain's own token check decide.
 */
class ApiDataDues extends Ork3
{
    /** Seconds a revocation waits for another revocation of the same row before giving up (503 `busy`). */
    public const BUSY_RETRY_AFTER = 5;
    private const LOCK_WAIT = 5;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Adds one dues record through `Player::AddDues` (which authorizes on the player's own park, refuses a Legend
     * and stamps the row with the player's park and kingdom). `$basis` is how the period is measured:
     *   'terms'  $count kingdom dues periods (the kingdom's `DuesPeriod`, e.g. 6 months each);
     *   'months' $count calendar months (`DuesPeriodType` fixed to `month`, never a request value);
     *   'life'   dues for life ($count ignored). Sent as `Terms: 0, Months: 0`, as the website does; it needs no
     *            kingdom period (the domain's `dues_until` is then `dues_from` or unset, which is meaningless for a
     *            lifetime record and which every reader ignores because it ORs in `dues_for_life`).
     * A kingdom without a usable `DuesPeriod` answers status 3 for 'terms' only (P3-27): the domain would date the
     * row from an empty period (1970-01-01, or `dues_until` equal to `dues_from`).
     *
     * @param string $dues_from `Y-m-d`, already validated by the caller
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function add_dues(string $token, int $player_id, string $dues_from, string $basis, int $count): array
    {
        if (!in_array($basis, ['terms', 'months', 'life'], true) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $dues_from) !== 1) {
            throw new \InvalidArgumentException('add_dues: bad basis or date');
        }
        if ($basis === 'terms') {
            $period = $this->dues_period($player_id);
            if ($period !== null && ($period['type'] === null || $period['period'] === null)) {
                return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => "The player's kingdom has no dues period configured."];
            }
        }
        // The explicit allow-list (P3-12): every key the domain reads, from validated values; nothing else.
        $request = [
            'Token' => $token,
            'MundaneId' => $player_id,
            'DuesFrom' => $dues_from,
            'Terms' => $basis === 'terms' ? $count : 0,
            'Months' => $basis === 'months' ? $count : 0,
            'DuesPeriodType' => 'month',
            'DuesForLife' => $basis === 'life' ? 1 : 0,
        ];
        $r = (new Player())->AddDues($request);
        return is_array($r) ? $r : ['Status' => 1, 'Error' => 'Internal error', 'Detail' => null];
    }

    /**
     * Revokes one dues record through `Player::RevokeDues`, unless it is already revoked: then status 3, never a
     * second success that overwrites `revoked_on`/`revoked_by` (P3-27). A named lock on the row serialises two
     * concurrent revocations, so the check and the domain write cannot interleave. Unknown id: status -1. When the
     * lock is not granted within LOCK_WAIT seconds the result carries `Busy => true` (the handler answers 503).
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function revoke_dues(string $token, int $dues_id): array
    {
        $lock = 'ork_api_dues_revoke_' . (int)$dues_id;
        if (!$this->lock($lock)) {
            return ['Status' => 1, 'Error' => 'Busy', 'Detail' => null, 'Busy' => true];
        }
        $inFlight = null;
        try {
            $row = $this->dues_entry($dues_id);
            if ($row === null) {
                return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
            }
            if ((int)$row['revoked'] === 1) {
                return ['Status' => 3, 'Error' => 'Conflict', 'Detail' => 'These dues were already revoked.'];
            }
            $r = (new Player())->RevokeDues(['Token' => $token, 'DuesId' => $dues_id]);
            return is_array($r) ? $r : ['Status' => 1, 'Error' => 'Internal error', 'Detail' => null];
        } catch (\Throwable $e) {
            $inFlight = $e;
            throw $e;
        } finally {
            try {
                $this->unlock($lock);
            } catch (\Throwable $u) {
                if ($inFlight === null) {
                    throw $u; // never mask the exception already in flight
                }
                error_log('ApiDataDues::revoke_dues: unlock failed after an earlier error: ' . $u->getMessage());
            }
        }
    }

    /**
     * One dues record with the names the `PlayerDuesEntry` mapper reads (the columns of
     * `ApiDataPlayerRecords::dues_list`), read straight from the table: the write read-back never goes through a
     * cache. Served by the primary key.
     *
     * @return array<string,mixed>|null
     */
    public function dues_entry(int $dues_id): ?array
    {
        $this->db->Clear();
        $this->db->did = $dues_id;
        $rs = $this->db->DataSet(
            'SELECT d.dues_id, d.mundane_id, d.kingdom_id, d.park_id, d.created_on, d.dues_from, d.terms, d.dues_until, d.dues_for_life,'
            . ' d.revoked, d.revoked_on, k.name AS kingdom_name, p.name AS park_name'
            . ' FROM ' . DB_PREFIX . 'dues d'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = d.kingdom_id AND d.kingdom_id > 0'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = d.park_id AND d.park_id > 0'
            . ' WHERE d.dues_id = :did'
        );
        $this->assertOk($rs, 'dues_entry');
        return ($rs && $rs->Next()) ? $rs->CurrentFieldSet() : null;
    }

    /**
     * The `DuesPeriod` of the player's kingdom (`ork_mundane.kingdom_id`, the kingdom `AddDues` dates with), read the
     * way `Common::get_configs` decodes it. `type` is `month` or `week` (case-folded) or null when unusable; `period`
     * is a positive integer or null. Null when the player does not exist (the domain then answers for itself).
     *
     * @return array{type:?string,period:?int}|null
     */
    public function dues_period(int $player_id): ?array
    {
        $this->db->Clear();
        $this->db->pid = $player_id;
        $rs = $this->db->DataSet(
            'SELECT m.kingdom_id, c.value'
            . ' FROM ' . DB_PREFIX . 'mundane m'
            . ' LEFT JOIN ' . DB_PREFIX . "configuration c ON c.type = 'Kingdom' AND c.id = m.kingdom_id AND c.`key` = 'DuesPeriod'"
            . ' WHERE m.mundane_id = :pid'
        );
        $this->assertOk($rs, 'dues_period');
        if (!($rs && $rs->Next())) {
            return null;
        }
        $row = $rs->CurrentFieldSet();
        $value = $row['value'] === null ? null : json_decode(stripslashes((string)$row['value']));
        $type = is_object($value) && isset($value->Type) && is_string($value->Type) ? strtolower(trim($value->Type)) : '';
        $period = is_object($value) && isset($value->Period) && is_numeric($value->Period) ? (int)$value->Period : 0;
        return [
            'type' => in_array($type, ['month', 'week'], true) ? $type : null,
            'period' => $period >= 1 ? $period : null,
        ];
    }

    private function lock(string $name): bool
    {
        $this->db->Clear();
        $this->db->lname = $name;
        $rs = $this->db->DataSet('SELECT GET_LOCK(:lname, ' . (int)self::LOCK_WAIT . ') AS got');
        $this->assertOk($rs, 'lock');
        return $rs && $rs->Next() && (int)$rs->CurrentFieldSet()['got'] === 1;
    }

    private function unlock(string $name): void
    {
        $this->db->Clear();
        $this->db->lname = $name;
        $rs = $this->db->DataSet('SELECT RELEASE_LOCK(:lname) AS released');
        $this->assertOk($rs, 'unlock');
        if ($rs) {
            $rs->Next();
        }
    }

    private function assertOk($rs, string $method): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataDues::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
