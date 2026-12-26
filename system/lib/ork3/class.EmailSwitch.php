<?php

/**
 * Which emails are turned on: for the whole ORK (kingdom 0), set in the Email
 * Console, and for one kingdom's players, set by its officers in Email Settings.
 *
 * Both have to be on. An email starts on for the ORK and off for every kingdom, so
 * a kingdom's players get nothing but account mail until the kingdom turns it on.
 * Someone in no kingdom gets what the ORK has on. This is separate from what a
 * player chooses in Email Preferences, which always applies as well.
 */
class EmailSwitch
{
    /** Everything except ACCOUNT, including emails added later. Only the ORK has this switch. */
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
        $set = $this->read($kingdomId);
        if ($set === null) {
            return EmailPreference::BuiltIn($type)['essential'] ?? false;
        }
        $ork = $set[0][$type] ?? true;
        if (in_array($type, self::ACCOUNT, true)) {
            return $ork;
        }

        return $ork && ($set[0][self::ALL] ?? true) && ($kingdomId <= 0 || ($set[$kingdomId][$type] ?? false));
    }

    /** Whether the ORK has turned an email off for certain: false also when that cannot be read. */
    public function TurnedOff(string $type): bool
    {
        return $this->read(0) !== null && !$this->On($type);
    }

    /**
     * What the ORK has turned off, each switch as it was set.
     *
     * @return list<string>|null null when it cannot be read
     */
    public function Off(): ?array
    {
        $set = $this->read(0);

        return $set === null ? null : array_map('strval', array_keys($set[0] ?? [], false, true));
    }

    /**
     * What a kingdom has chosen. An email that is not listed is off and has not been reviewed.
     *
     * @return array<string, bool>|null null when it cannot be read
     */
    public function Choices(int $kingdomId): ?array
    {
        $set = $this->read($kingdomId);

        return $set === null ? null : $set[$kingdomId] ?? [];
    }

    /**
     * The emails a kingdom has not yet turned on or left off on purpose. One the ORK
     * has turned off can wait, so it is not listed.
     *
     * @return list<string> none when it cannot be read
     */
    public function Unreviewed(int $kingdomId): array
    {
        $set = $this->read($kingdomId);

        return $set === null || $kingdomId <= 0 ? [] : self::undecided($set[0] ?? [], $set[$kingdomId] ?? []);
    }

    /**
     * Who made each of a kingdom's choices, and when.
     *
     * @return array<string, array{by: string, at: string}> type => persona and time
     */
    public function Changes(int $kingdomId): array
    {
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT s.type, s.changed_at, m.persona FROM ' . DB_PREFIX . 'email_switch s LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = s.changed_by'
            . ' WHERE s.kingdom_id = ' . $kingdomId
        );
        $out = [];
        while ($rows && $rows->Next()) {
            $out[(string) $rows->type] = ['by' => (string) $rows->persona, 'at' => (string) $rows->changed_at];
        }

        return $out;
    }

    /**
     * Every active kingdom, by name: what it has turned on, and what it has not reviewed.
     *
     * @return list<array{id: int, name: string, on: list<string>, new: list<string>}>
     */
    public function Kingdoms(): array
    {
        $ork = $this->read(0)[0] ?? [];
        $this->db->Clear();
        $rows = $this->db->DataSet(
            'SELECT k.kingdom_id, k.name, s.type, s.enabled FROM ' . DB_PREFIX . 'kingdom k'
            . ' LEFT JOIN ' . DB_PREFIX . "email_switch s ON s.kingdom_id = k.kingdom_id WHERE k.active = 'Active' ORDER BY k.name, k.kingdom_id, s.type"
        );
        $names = $set = [];
        while ($rows && $rows->Next()) {
            $names[(int) $rows->kingdom_id] = (string) $rows->name;
            if ($rows->type !== null) {
                $set[(int) $rows->kingdom_id][(string) $rows->type] = (int) $rows->enabled === 1;
            }
        }
        $out = [];
        foreach ($names as $id => $name) {
            $out[] = [
                'id'   => $id,
                'name' => $name,
                'on'   => array_map('strval', array_keys($set[$id] ?? [], true, true)),
                'new'  => self::undecided($ork, $set[$id] ?? []),
            ];
        }

        return $out;
    }

    /**
     * Turn everything a kingdom can choose on or off, or only what it has not
     * reviewed. What the ORK has turned off is left as it is.
     */
    public function SetAll(int $kingdomId, bool $on, int $uid, bool $unreviewed = false): bool
    {
        $set = $this->read($kingdomId);
        if ($set === null || $kingdomId <= 0) {
            return false;
        }
        $ok = true;
        foreach (self::undecided($set[0] ?? [], $unreviewed ? $set[$kingdomId] ?? [] : []) as $type) {
            $ok = $this->Set($kingdomId, $type, $on, $uid) && $ok;
        }

        return $ok;
    }

    /**
     * Turn an email on or off. Copies already queued are not sent once it is off.
     *
     * @param int    $kingdomId 0 for the whole ORK
     * @param string $type      a type in EmailPreference, or ALL for the ORK
     */
    public function Set(int $kingdomId, string $type, bool $on, int $uid): bool
    {
        if ($type !== self::ALL && !EmailPreference::Known($type) || $kingdomId < 0
            || ($kingdomId > 0 && ($type === self::ALL || in_array($type, self::ACCOUNT, true)))) {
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

    /** SQL that is true when a player's kingdom has a type off. $kingdom is a column. */
    public static function KingdomOffSql(string $kingdom, string $type): string
    {
        return '(' . $kingdom . ' > 0 AND NOT EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'email_switch w WHERE w.kingdom_id = ' . $kingdom
            . " AND w.enabled = 1 AND w.type = '" . $type . "'))";
    }

    /**
     * @param array<string, bool> $ork    the ORK's switches
     * @param array<string, bool> $chosen a kingdom's
     *
     * @return list<string> what the kingdom can choose and has not
     */
    private static function undecided(array $ork, array $chosen): array
    {
        if (!($ork[self::ALL] ?? true)) {
            return [];
        }

        return array_values(array_filter(
            array_map('strval', array_keys(EmailPreference::Every())),
            static fn (string $type): bool => !in_array($type, self::ACCOUNT, true) && ($ork[$type] ?? true) && !isset($chosen[$type])
        ));
    }

    /** @return array<int, array<string, bool>>|null kingdom => type => whether it is on, for the ORK (0) and one kingdom */
    private function read(int $kingdomId): ?array
    {
        $this->db->Clear();
        // The count is there so that no rows can be told from a query that failed.
        $rows = $this->db->DataSet(
            'SELECT c.n, s.kingdom_id, s.type, s.enabled FROM (SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'email_switch) c'
            . ' LEFT JOIN ' . DB_PREFIX . 'email_switch s ON s.kingdom_id IN (0, ' . $kingdomId . ')'
        );
        $set = null;
        while ($rows && $rows->Next()) {
            $set ??= [];
            if ($rows->type !== null) {
                $set[(int) $rows->kingdom_id][(string) $rows->type] = (int) $rows->enabled === 1;
            }
        }
        $this->db->Clear();

        return $set;
    }
}
