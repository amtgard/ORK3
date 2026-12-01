<?php

/**
 * Report queries for API v2 (R-13, orkservice/Api/src/V2/Resources/Reports*Resource.php). New SQL for the aggregate
 * reports B lives here, never in the API layer: bound parameters or (int) casts only (gate 5), public methods have an
 * underscore in their name, the constructor does no I/O.
 */
class ApiDataReports extends Ork3
{
    /** Scope columns each heraldry type can be filtered by. */
    private const HERALDRY_SCOPES = ['player' => ['kingdom_id', 'park_id'], 'park' => ['kingdom_id', 'park_id'], 'kingdom' => ['kingdom_id'], 'unit' => [], 'event' => ['kingdom_id', 'park_id']];

    public function __construct()
    {
        parent::__construct();
    }

    /** Which scope columns a heraldry type can be filtered by. @return list<string> */
    public function heraldry_scopes(string $type): array
    {
        return self::HERALDRY_SCOPES[$type] ?? [];
    }

    /**
     * The heraldry report (replaces Report::HeraldryReport, which turns its Type into a table name, lists draft
     * events and runs one query per player). $type is one of player, park, kingdom, unit, event; $show is
     * `with` (has heraldry), `all` or `missing`. Players: not suspended. Parks: not retired. Events: published
     * only (P2-28). Ordered by name then id, at most $limit rows.
     *
     * @return list<array{id:int,name:string,has_heraldry:bool,heraldry_url:?string}>
     */
    public function heraldry_rows(string $type, string $show, int $kingdom_id, int $park_id, int $limit): array
    {
        if (!isset(self::HERALDRY_SCOPES[$type])) {
            throw new \InvalidArgumentException('heraldry type');
        }
        switch ($type) {
            case 'player':
                $cols = 'm.mundane_id AS id, m.persona AS name, m.has_heraldry AS has_heraldry';
                $from = DB_PREFIX . 'mundane m';
                $extra = 'm.suspended = 0';
                $order = 'm.persona, m.mundane_id';
                $kind = 'Player';
                break;
            case 'park':
                $cols = 'm.park_id AS id, m.name AS name, m.has_heraldry AS has_heraldry';
                $from = DB_PREFIX . 'park m';
                $extra = "m.active <> 'Retired'";
                $order = 'm.name, m.park_id';
                $kind = 'Park';
                break;
            case 'kingdom':
                $cols = 'm.kingdom_id AS id, m.name AS name, m.has_heraldry AS has_heraldry';
                $from = DB_PREFIX . 'kingdom m';
                $extra = '1 = 1';
                $order = 'm.name, m.kingdom_id';
                $kind = 'Kingdom';
                break;
            case 'unit':
                $cols = 'm.unit_id AS id, m.name AS name, m.has_heraldry AS has_heraldry';
                $from = DB_PREFIX . 'unit m';
                $extra = '1 = 1';
                $order = 'm.name, m.unit_id';
                $kind = 'Unit';
                break;
            default:
                $cols = 'm.event_id AS id, m.name AS name, m.has_heraldry AS has_heraldry';
                $from = DB_PREFIX . 'event m';
                $extra = "COALESCE(m.status, 'published') = 'published'";
                $order = 'm.name, m.event_id';
                $kind = 'Event';
                break;
        }
        $scopes = self::HERALDRY_SCOPES[$type];
        $limit = max(1, min(5000, $limit));
        $where = [$extra];
        $this->db->Clear();
        if ($show === 'with') {
            $where[] = 'm.has_heraldry = 1';
        } elseif ($show === 'missing') {
            $where[] = 'm.has_heraldry = 0';
        }
        if ($kingdom_id > 0 && in_array('kingdom_id', $scopes, true)) {
            $this->db->kid = $kingdom_id;
            $where[] = 'm.kingdom_id = :kid';
        }
        if ($park_id > 0 && in_array('park_id', $scopes, true)) {
            $this->db->pid = $park_id;
            $where[] = 'm.park_id = :pid';
        }
        $rs = $this->db->DataSet(
            'SELECT ' . $cols . ' FROM ' . $from . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY ' . $order . ' LIMIT ' . (int)$limit
        );
        $this->assertOk($rs, 'heraldry_rows');
        $rows = [];
        while ($rs && $rs->Next()) {
            $has = (int)$rs->has_heraldry === 1;
            $url = null;
            if ($has) {
                $u = Ork3::$Lib->heraldry->GetHeraldryUrl(['Type' => $kind, 'Id' => (int)$rs->id]);
                $url = is_array($u) && trim((string)($u['Url'] ?? '')) !== '' ? (string)$u['Url'] : null;
            }
            $rows[] = ['id' => (int)$rs->id, 'name' => (string)$rs->name, 'has_heraldry' => $has, 'heraldry_url' => $url];
        }

        return $rows;
    }

    /** A failed query never returns false (db->query() contract): read the SQLSTATE and throw. */
    private function assertOk($rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataReports::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
