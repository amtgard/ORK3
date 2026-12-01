<?php

/**
 * Park queries for API v2 (orkservice/Api/src/V2/Resources/ParksResource.php). New SQL for the Parks family lives
 * here, never in the API layer: bound parameters or (int) casts only (gate 5), public methods have an underscore
 * in their name, the constructor does no I/O.
 */
class ApiDataParks extends Ork3
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Parks whose name contains $q (case-insensitive), optionally of one kingdom or outside one kingdom, ordered
     * by name then id and capped at $limit. Replaces SearchService::Park, whose cache key collided between names
     * sharing a two-letter prefix and which had no cap. Retired parks are included (the row carries `active`).
     *
     * LIKE wildcards in $q are escaped, so a `%` or `_` in the text matches itself.
     *
     * @return list<array{park_id:int,name:string,abbreviation:string,kingdom_id:int,kingdom_name:?string,active:string}>
     */
    public function park_search(?string $q, ?int $kingdom_id, ?int $exclude_kingdom_id, int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $where = [];
        $this->db->Clear();
        if ($q !== null && $q !== '') {
            $this->db->q = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where[] = 'p.name LIKE :q';
        }
        if ($kingdom_id !== null) {
            $this->db->kid = $kingdom_id;
            $where[] = 'p.kingdom_id = :kid';
        }
        if ($exclude_kingdom_id !== null) {
            $this->db->xkid = $exclude_kingdom_id;
            $where[] = 'p.kingdom_id <> :xkid';
        }
        $rs = $this->db->DataSet(
            'SELECT p.park_id, p.name, p.abbreviation, p.kingdom_id, p.active, k.name AS kingdom_name'
            . ' FROM ' . DB_PREFIX . 'park p'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = p.kingdom_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY p.name, p.park_id'
            . ' LIMIT ' . (int)$limit
        );
        $this->assertOk($rs, 'park_search');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = [
                'park_id' => (int)$rs->park_id,
                'name' => (string)$rs->name,
                'abbreviation' => (string)$rs->abbreviation,
                'kingdom_id' => (int)$rs->kingdom_id,
                'kingdom_name' => $rs->kingdom_name === null ? null : (string)$rs->kingdom_name,
                'active' => (string)$rs->active,
            ];
        }
        return $rows;
    }

    /** A failed query never returns false (db->query() contract): read the SQLSTATE and throw. */
    private function assertOk($rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataParks::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
