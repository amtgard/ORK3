<?php

/**
 * Kingdom queries for API v2 (orkservice/Api/src/V2/Resources/KingdomsResource.php). New SQL for the Kingdoms
 * family lives here, never in the API layer: bound parameters or (int) casts only (gate 5), public methods have an
 * underscore in their name, the constructor does no I/O.
 */
class ApiDataKingdoms extends Ork3
{
    /** Hard cap on one list response; the production catalogue is far below it (kingdoms: tens, awards per kingdom: low hundreds). */
    public const MAX_ROWS = 1000;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Kingdoms and principalities for GET /kingdoms, ordered by name. `Kingdom::GetKingdoms` is active-only, has no
     * name filter and runs one configuration read per kingdom, so it cannot serve this route.
     *
     * @param string|null $q   case-insensitive substring of the name or abbreviation (LIKE wildcards in it are literal)
     * @param bool|null   $active true = active only, false = retired only, null = both
     * @return list<array<string,mixed>> at most MAX_ROWS rows: kingdom_id, name, abbreviation, parent_kingdom_id, active
     */
    public function kingdom_list(?string $q, ?bool $active): array
    {
        $this->db->Clear();
        $where = [];
        if ($q !== null && $q !== '') {
            // A named placeholder may appear once per statement (native prepares), hence q1 and q2.
            $this->db->q1 = '%' . addcslashes($q, '\\%_') . '%';
            $this->db->q2 = '%' . addcslashes($q, '\\%_') . '%';
            $where[] = '(name LIKE :q1 OR abbreviation LIKE :q2)';
        }
        if ($active !== null) {
            $this->db->st = $active ? 'Active' : 'Retired';
            $where[] = 'active = :st';
        }
        $rs = $this->db->DataSet(
            'SELECT kingdom_id, name, abbreviation, parent_kingdom_id, active FROM ' . DB_PREFIX . 'kingdom'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY name ASC, kingdom_id ASC LIMIT ' . (int)self::MAX_ROWS
        );
        return $this->rows($rs, 'kingdom_list');
    }

    /**
     * One kingdom's row for GET /kingdoms/{kingdom_id} (the columns GetKingdomShortInfo reads, without the banner
     * columns, which belong to the image routes), or null when there is none.
     *
     * @return array<string,mixed>|null
     */
    public function kingdom_row(int $kingdom_id): ?array
    {
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $rs = $this->db->DataSet(
            'SELECT kingdom_id, name, abbreviation, parent_kingdom_id, active, description, url, has_heraldry'
            . ' FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :kid'
        );
        $rows = $this->rows($rs, 'kingdom_row');
        return $rows[0] ?? null;
    }

    /**
     * The configuration rows of one kingdom whose key is in $keys (the public allow-list). Values are the stored JSON
     * text. A kingdom has a few dozen rows, so the allow-list is applied here after a bound read of its rows, which
     * keeps the SQL free of caller-shaped placeholders.
     *
     * @param list<string> $keys exact key names
     * @return array<string,string> key => stored value text
     */
    public function public_configuration(int $kingdom_id, array $keys): array
    {
        $allowed = array_flip(array_map('strval', $keys));
        $out = [];
        foreach ($this->full_configuration($kingdom_id) as $row) {
            if (isset($allowed[$row['key']])) {
                $out[$row['key']] = $row['value'];
            }
        }
        return $out;
    }

    /**
     * Every configuration row of one kingdom (the officer view), ordered by key. Reads only; no row id is returned.
     *
     * @return list<array{key:string,var_type:string,value:string,user_setting:int,allowed_values:string}>
     */
    public function full_configuration(int $kingdom_id): array
    {
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $rs = $this->db->DataSet(
            'SELECT `key`, var_type, `value`, user_setting, allowed_values FROM ' . DB_PREFIX
            . "configuration WHERE type = 'Kingdom' AND id = :kid ORDER BY `key` ASC LIMIT " . (int)self::MAX_ROWS
        );
        $out = [];
        foreach ($this->rows($rs, 'full_configuration') as $row) {
            $out[] = [
                'key' => (string)$row['key'],
                'var_type' => (string)$row['var_type'],
                'value' => (string)$row['value'],
                'user_setting' => (int)$row['user_setting'],
                'allowed_values' => (string)$row['allowed_values'],
            ];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function rows($rs, string $method): array
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataKingdoms::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }
}
