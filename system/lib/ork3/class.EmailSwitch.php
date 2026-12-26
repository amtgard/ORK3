<?php

/**
 * Which emails are turned on: for the whole ORK (kingdom 0), set in the Email
 * Console, and for one kingdom's players, set by its officers in Email Settings.
 *
 * Both have to be on, so a kingdom can turn an email off for its own players but
 * not turn on one the ORK has turned off. This is separate from what a player
 * chooses in Email Preferences, which always applies as well.
 */
class EmailSwitch
{
    /** Everything except ACCOUNT, including emails added later. */
    public const ALL = '*';

    /** What people need to get into their account. ALL and kingdoms do not cover these. */
    public const ACCOUNT = ['password_reset', 'sign_in_code'];

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /**
     * Whether an email is turned on, for a kingdom's players or in general. When
     * the switches cannot be read, only essential mail is.
     */
    public function On(string $type, int $kingdomId = 0): bool
    {
        $off = $this->read($kingdomId);
        if ($off === null) {
            return EmailPreference::BuiltIn($type)['essential'] ?? false;
        }
        if (in_array($type, self::ACCOUNT, true)) {
            return !isset($off[0][$type]);
        }

        return !isset($off[0][$type]) && !isset($off[0][self::ALL]) && !isset($off[$kingdomId][$type]) && !isset($off[$kingdomId][self::ALL]);
    }

    /** Whether the ORK has turned an email off for certain: false also when that cannot be read. */
    public function TurnedOff(string $type): bool
    {
        return $this->read(0) !== null && !$this->On($type);
    }

    /**
     * What is turned off for the ORK or for a kingdom, each switch as it was set.
     *
     * @return list<string>|null null when it cannot be read
     */
    public function Off(int $kingdomId = 0): ?array
    {
        $off = $this->read($kingdomId);

        return $off === null ? null : array_map('strval', array_keys($off[$kingdomId] ?? []));
    }

    /**
     * Who turned off what a kingdom has turned off, and when.
     *
     * @return array<string, array{by: string, at: string}> type => persona and time
     */
    public function Changes(int $kingdomId): array
    {
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT s.type, s.changed_at, m.persona FROM ' . DB_PREFIX . 'email_switch s LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = s.changed_by'
            . ' WHERE s.enabled = 0 AND s.kingdom_id = ' . $kingdomId
        );
        $out = [];
        while ($rows && $rows->Next()) {
            $out[(string) $rows->type] = ['by' => (string) $rows->persona, 'at' => (string) $rows->changed_at];
        }

        return $out;
    }

    /**
     * Kingdoms that have turned something off, by name.
     *
     * @return list<array{id: int, name: string, off: list<string>}>
     */
    public function Kingdoms(): array
    {
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT k.kingdom_id, k.name, s.type FROM ' . DB_PREFIX . 'email_switch s JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = s.kingdom_id'
            . ' WHERE s.enabled = 0 ORDER BY k.name, k.kingdom_id, s.type'
        );
        $out = [];
        while ($rows && $rows->Next()) {
            $id = (int) $rows->kingdom_id;
            $out[$id] ??= ['id' => $id, 'name' => (string) $rows->name, 'off' => []];
            $out[$id]['off'][] = (string) $rows->type;
        }

        return array_values($out);
    }

    /**
     * Turn an email on or off. Copies already queued are not sent once it is off.
     *
     * @param int    $kingdomId 0 for the whole ORK
     * @param string $type      a type in EmailPreference, or ALL
     */
    public function Set(int $kingdomId, string $type, bool $on, int $uid): bool
    {
        if ($type !== self::ALL && !EmailPreference::Known($type) || $kingdomId < 0
            || ($kingdomId > 0 && in_array($type, self::ACCOUNT, true))) {
            return false;
        }
        $this->db->Clear();
        $this->db->type = $type;
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'email_switch (kingdom_id, type, enabled, changed_by, changed_at)'
            . ' VALUES (' . $kingdomId . ', :type, ' . (int) $on . ', ' . $uid . ', NOW())'
            . ' ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), changed_by = VALUES(changed_by), changed_at = VALUES(changed_at)'
        );
        $this->db->Clear();
        if ($ok) {
            Ork3::$Lib->dangeraudit->audit(
                __CLASS__ . '::' . __FUNCTION__,
                ['kingdom_id' => $kingdomId, 'type' => $type, 'by_whom_id' => $uid],
                'EmailSwitch',
                $kingdomId,
                null,
                ['enabled' => $on]
            );
        }

        return $ok;
    }

    /** SQL that is true when a kingdom has turned a type off for its own players. $kingdom is a column. */
    public static function KingdomOffSql(string $kingdom, string $type): string
    {
        return 'EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'email_switch w WHERE w.kingdom_id = ' . $kingdom
            . " AND w.kingdom_id > 0 AND w.enabled = 0 AND w.type IN ('" . self::ALL . "', '" . $type . "'))";
    }

    /** @return array<int, array<string, bool>>|null kingdom => type => true, for what is off */
    private function read(int $kingdomId): ?array
    {
        $this->db->Clear();
        // The count is there so that no rows can be told from a query that failed.
        $rows = $this->db->DataSet(
            'SELECT c.n, s.kingdom_id, s.type FROM (SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'email_switch) c'
            . ' LEFT JOIN ' . DB_PREFIX . 'email_switch s ON s.enabled = 0 AND s.kingdom_id IN (0, ' . $kingdomId . ')'
        );
        $off = null;
        while ($rows && $rows->Next()) {
            $off ??= [];
            if ($rows->type !== null) {
                $off[(int) $rows->kingdom_id][(string) $rows->type] = true;
            }
        }
        $this->db->Clear();

        return $off;
    }
}
