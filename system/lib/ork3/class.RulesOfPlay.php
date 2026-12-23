<?php

/**
 * Rules of Play reference data: classes, abilities, spell lists, Archetypes.
 *
 * PUBLIC and read-only. The rulebook is not player data, so no token is needed
 * and one is ignored if sent. Every statement here is a SELECT on the
 * ork_rop_* tables.
 *
 * Every public method takes the $request array, which is what makes it callable
 * through orkservice/Json (see JsonServer::IsExposed). Helpers are private.
 *
 * Request values, all optional unless a method says otherwise:
 *   Edition   'V8.08' or '8.08', or its EditionId; default is the edition marked current
 *   Class     slug or name of a class: 'anti-paladin', 'Anti-Paladin'
 *   ClassId   ork_class id, in place of Class
 *   AbilityId the permanent Amtgard ID of an ability, the same in every edition; Ability, a slug or name, in place of it
 *   Level     1 to 6
 *
 * ork_rop_ability has one row per ability per edition. ability_id is the Amtgard
 * ID and links them; rop_ability_id is only the key of the row and never leaves here.
 *
 * The version goes out as 'V8.08', never '8.08': JsonServer::Encode uses
 * JSON_NUMERIC_CHECK, which would send edition '8.10' as the number 8.1.
 *
 * Frequency null means always on. Frequency.Carry is how many balls or arrows
 * may be brought to the field, not a number of uses.
 */
class RulesOfPlay extends Ork3
{
    private const MAX_LEVEL = 6;

    private const CLASS_ABILITY_SQL =
        'SELECT r.*, a.ability_id, a.slug AS ability_slug, a.name AS ability_name, a.type, a.school, p.slug AS choice_slug, '
        . 'c.class_id, c.slug AS class_slug, c.name AS class_name '
        . 'FROM ' . DB_PREFIX . 'rop_class_ability r '
        . 'JOIN ' . DB_PREFIX . 'rop_class c ON c.rop_class_id = r.rop_class_id '
        . 'JOIN ' . DB_PREFIX . 'rop_ability a ON a.rop_ability_id = r.rop_ability_id '
        . 'LEFT JOIN ' . DB_PREFIX . 'rop_class_choice p ON p.class_choice_id = r.class_choice_id ';

    /** Every edition loaded, newest first, with its magic point rules. */
    public function GetEditions($request = [])
    {
        $editions = [];
        foreach ($this->rows('SELECT * FROM ' . DB_PREFIX . 'rop_edition ORDER BY release_date DESC, edition_id DESC') as $row) {
            $editions[] = $this->editionOut($row);
        }
        if ($editions === []) {
            return ['Status' => ProcessingError(null, 'No Rules of Play data is loaded.')];
        }
        return ['Status' => Success(), 'Editions' => $editions];
    }

    /** The playable classes of an edition: garb, equipment and Look The Part, without their abilities. */
    public function GetClasses($request = [])
    {
        [$edition, $error] = $this->edition($request);
        if ($error !== null) {
            return $error;
        }
        $weapons = [];
        $rows = $this->rows(
            'SELECT w.rop_class_id, w.weapon FROM ' . DB_PREFIX . 'rop_class_weapon w '
            . 'JOIN ' . DB_PREFIX . 'rop_class c ON c.rop_class_id = w.rop_class_id '
            . 'WHERE c.edition_id = :edition_id ORDER BY w.rop_class_id, w.sort_order',
            ['edition_id' => $edition['edition_id']]
        );
        foreach ($rows as $row) {
            $weapons[$row['rop_class_id']][] = $row['weapon'];
        }
        $classes = [];
        $rows = $this->rows(
            'SELECT * FROM ' . DB_PREFIX . 'rop_class WHERE edition_id = :edition_id ORDER BY sort_order',
            ['edition_id' => $edition['edition_id']]
        );
        foreach ($rows as $row) {
            $classes[] = $this->classOut($row, $weapons[$row['rop_class_id']] ?? []);
        }
        return ['Status' => Success(), 'Edition' => $this->editionOut($edition), 'Classes' => $classes];
    }

    /**
     * One class with everything it gets: what a class sheet or spell list
     * needs. Class or ClassId is required. With Level, only rows a player of
     * that level can have.
     *
     * Abilities are gained (only if picked, when Choice is set), LookThePart
     * needs Look The Part, and Purchases are a Magic User's spell list.
     */
    public function GetClass($request = [])
    {
        [$edition, $error] = $this->edition($request);
        if ($error !== null) {
            return $error;
        }
        [$class, $error] = $this->findClass($request, $edition);
        if ($error !== null) {
            return $error;
        }
        if ($class === null) {
            return ['Status' => InvalidParameter(null, 'Class or ClassId is required.')];
        }
        $level = self::MAX_LEVEL;
        if ($this->given($request, 'Level')) {
            $level = filter_var($request['Level'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_LEVEL]]);
            if ($level === false) {
                return ['Status' => InvalidParameter(null, 'Level must be a number from 1 to ' . self::MAX_LEVEL . '.')];
            }
        }

        $where = ['rop_class_id' => $class['rop_class_id'], 'level' => $level];
        $lists = ['class' => [], 'look_the_part' => [], 'purchase' => []];
        $options = [];
        $rows = $this->rows(
            self::CLASS_ABILITY_SQL . 'WHERE r.rop_class_id = :rop_class_id AND r.level <= :level ORDER BY r.source, r.sort_order',
            $where
        );
        foreach ($rows as $row) {
            $lists[$row['source']][] = $this->classAbilityOut($row);
            if ($row['choice_slug'] !== null) {
                $options[$row['choice_slug']][] = $row['slug'];
            }
        }
        $choices = [];
        $rows = $this->rows(
            'SELECT * FROM ' . DB_PREFIX . 'rop_class_choice WHERE rop_class_id = :rop_class_id AND level <= :level ORDER BY sort_order',
            $where
        );
        foreach ($rows as $row) {
            $choices[] = [
                'Choice'     => $row['slug'],
                'Level'      => (int) $row['level'],
                'Choose'     => (int) $row['choose_count'],
                'IsOptional' => (bool) $row['is_optional'],
                'Options'    => $options[$row['slug']] ?? [],
            ];
        }
        $weapons = array_column($this->rows(
            'SELECT weapon FROM ' . DB_PREFIX . 'rop_class_weapon WHERE rop_class_id = :rop_class_id ORDER BY sort_order',
            ['rop_class_id' => $class['rop_class_id']]
        ), 'weapon');

        return [
            'Status'      => Success(),
            'Edition'     => $this->editionOut($edition),
            'Class'       => $this->classOut($class, $weapons),
            'Abilities'   => $lists['class'],
            'Choices'     => $choices,
            'LookThePart' => $lists['look_the_part'],
            'Purchases'   => $lists['purchase'],
        ];
    }

    /** Abilities with their full rule text, by name. Narrow with Class or ClassId, Type ('Verbal') and School ('Flame'). */
    public function GetAbilities($request = [])
    {
        [$edition, $error] = $this->edition($request);
        if ($error !== null) {
            return $error;
        }
        [$class, $error] = $this->findClass($request, $edition);
        if ($error !== null) {
            return $error;
        }
        $sql = 'SELECT a.* FROM ' . DB_PREFIX . 'rop_ability a WHERE a.edition_id = :edition_id';
        $values = ['edition_id' => $edition['edition_id']];
        foreach (['Type' => 'type', 'School' => 'school'] as $field => $column) {
            if ($this->given($request, $field)) {
                $sql .= " AND a.$column = :$column";
                $values[$column] = (string) $request[$field];
            }
        }
        if ($class !== null) {
            $sql .= ' AND a.rop_ability_id IN (SELECT r.rop_ability_id FROM ' . DB_PREFIX . 'rop_class_ability r WHERE r.rop_class_id = :rop_class_id)';
            $values['rop_class_id'] = $class['rop_class_id'];
        }
        $abilities = array_map([$this, 'abilityOut'], $this->rows($sql . ' ORDER BY a.slug', $values));
        return ['Status' => Success(), 'Edition' => $this->editionOut($edition), 'Abilities' => $abilities];
    }

    /** One ability in one edition, every class line that has it, and the Archetypes that give it. AbilityId or Ability is required. */
    public function GetAbility($request = [])
    {
        [$edition, $error] = $this->edition($request);
        if ($error !== null) {
            return $error;
        }
        $sql = 'SELECT * FROM ' . DB_PREFIX . 'rop_ability WHERE edition_id = :edition_id AND ';
        $values = ['edition_id' => $edition['edition_id']];
        if ($this->given($request, 'AbilityId')) {
            $rows = $this->rows($sql . 'ability_id = :ability_id', $values + ['ability_id' => (int) $request['AbilityId']]);
        } elseif ($this->given($request, 'Ability')) {
            $name = (string) $request['Ability'];
            $rows = $this->rows($sql . '(slug = :slug OR name = :name) LIMIT 1', $values + ['slug' => $name, 'name' => $name]);
        } else {
            return ['Status' => InvalidParameter(null, 'AbilityId or Ability is required.')];
        }
        if ($rows === []) {
            return ['Status' => InvalidParameter(null, 'There is no such ability in ' . $this->version($edition) . '.')];
        }
        return ['Status' => Success(), 'Edition' => $this->editionOut($edition)] + $this->abilityInFull($rows[0]);
    }

    /**
     * One ability in every edition since it first appeared, oldest first, and
     * what changed each time. AbilityId is required: it stays the same when an
     * ability is renamed or its rules change, so it is what links the versions.
     *
     * Ability is null for an edition that does not have it. Changes compares
     * with the version before: rule fields, and per class the lines that have it.
     */
    public function GetAbilityHistory($request = [])
    {
        if (!$this->given($request, 'AbilityId')) {
            return ['Status' => InvalidParameter(null, 'AbilityId is required.')];
        }
        $rows = $this->rows(
            'SELECT a.*, e.version, e.release_date, e.is_current FROM ' . DB_PREFIX . 'rop_edition e '
            . 'LEFT JOIN ' . DB_PREFIX . 'rop_ability a ON a.edition_id = e.edition_id AND a.ability_id = :ability_id '
            . 'ORDER BY e.release_date, e.edition_id',
            ['ability_id' => (int) $request['AbilityId']]
        );
        $versions = [];
        $before = null;
        foreach ($rows as $row) {
            if ($row['ability_id'] === null && $versions === []) {
                continue;
            }
            $now = $row['ability_id'] === null
                ? ['Ability' => null, 'Classes' => [], 'GrantedBy' => []]
                : $this->abilityInFull($row);
            $versions[] = [
                'Edition'     => $this->version($row),
                'ReleaseDate' => $row['release_date'],
                'IsCurrent'   => (bool) $row['is_current'],
            ] + $now + ['Changes' => $before === null ? [] : $this->changes($before, $now)];
            $before = $now;
        }
        if ($versions === []) {
            return ['Status' => InvalidParameter(null, 'There is no ability with that AbilityId.')];
        }
        return ['Status' => Success(), 'AbilityId' => (int) $request['AbilityId'], 'Versions' => $versions];
    }

    /** What is different between two results of abilityInFull. */
    private function changes(array $before, array $now): array
    {
        if ($before['Ability'] === null || $now['Ability'] === null) {
            return $before['Ability'] === $now['Ability'] ? [] : [
                ['Field' => 'Ability', 'Class' => null, 'From' => $before['Ability']['Name'] ?? null, 'To' => $now['Ability']['Name'] ?? null],
            ];
        }
        $changes = [];
        foreach (['Name', 'Type', 'School', 'Range', 'Incantation', 'Materials', 'Effect', 'Limitations', 'Note'] as $field) {
            if ($before['Ability'][$field] !== $now['Ability'][$field]) {
                $changes[] = ['Field' => $field, 'Class' => null, 'From' => $before['Ability'][$field], 'To' => $now['Ability'][$field]];
            }
        }
        $lines = [];
        foreach (['From' => $before, 'To' => $now] as $side => $version) {
            foreach ($version['Classes'] as $line) {
                $keep = ['Source', 'Level', 'Cost', 'MaxPurchases', 'Category', 'Frequency', 'Range', 'IsAmbulant', 'IsSwift'];
                $lines[$line['Class']][$side][] = array_intersect_key($line, array_flip($keep)) + ['IsChoice' => $line['Choice'] !== null];
            }
        }
        foreach ($lines as $class => $sides) {
            $from = $sides['From'] ?? [];
            $to = $sides['To'] ?? [];
            if ($from !== $to) {
                $changes[] = ['Field' => 'Classes', 'Class' => $class, 'From' => $from, 'To' => $to];
            }
        }
        return $changes;
    }

    private function abilityInFull(array $row): array
    {
        $where = ['rop_ability_id' => $row['rop_ability_id']];
        $classes = [];
        foreach ($this->rows(self::CLASS_ABILITY_SQL . 'WHERE r.rop_ability_id = :rop_ability_id ORDER BY c.sort_order, r.source, r.sort_order', $where) as $line) {
            $classes[] = [
                'ClassId'   => $this->int($line['class_id']),
                'Class'     => $line['class_slug'],
                'ClassName' => $line['class_name'],
            ] + $this->classAbilityOut($line);
        }
        $granted = [];
        $archetypes = $this->rows(
            'SELECT DISTINCT a.ability_id, a.slug, a.name FROM ' . DB_PREFIX . 'rop_modifier_effect x '
            . 'JOIN ' . DB_PREFIX . 'rop_modifier m ON m.modifier_id = x.modifier_id '
            . 'JOIN ' . DB_PREFIX . 'rop_ability a ON a.rop_ability_id = m.rop_ability_id '
            . 'WHERE x.rop_ability_id = :rop_ability_id ORDER BY a.slug',
            $where
        );
        foreach ($archetypes as $archetype) {
            $granted[] = ['AbilityId' => (int) $archetype['ability_id'], 'Ability' => $archetype['slug'], 'Name' => $archetype['name']];
        }
        return [
            'Ability'   => $this->abilityOut($row),
            'Classes'   => $classes,
            'GrantedBy' => $granted,
        ];
    }

    /**
     * What each Archetype, and Experienced, changes. Narrow with Class or
     * ClassId. Apply by Order, then Effects as listed; Rows are the Row values
     * of the class lines an effect applies to, and Settings has the keys for its
     * Op. PlayRules are for the player to read. Unclear is wording with two readings.
     */
    public function GetModifiers($request = [])
    {
        [$edition, $error] = $this->edition($request);
        if ($error !== null) {
            return $error;
        }
        [$class, $error] = $this->findClass($request, $edition);
        if ($error !== null) {
            return $error;
        }
        $from = 'FROM ' . DB_PREFIX . 'rop_modifier m JOIN ' . DB_PREFIX . 'rop_ability a ON a.rop_ability_id = m.rop_ability_id ';
        $where = ' WHERE a.edition_id = :edition_id';
        $values = ['edition_id' => $edition['edition_id']];
        if ($class !== null) {
            $where .= ' AND m.modifier_id IN (SELECT k.modifier_id FROM ' . DB_PREFIX . 'rop_modifier_class k WHERE k.rop_class_id = :rop_class_id)';
            $values['rop_class_id'] = $class['rop_class_id'];
        }

        $modifiers = [];
        foreach ($this->rows('SELECT m.*, a.ability_id, a.slug, a.name ' . $from . $where . ' ORDER BY m.apply_order, a.slug', $values) as $row) {
            $modifiers[$row['modifier_id']] = [
                'AbilityId' => (int) $row['ability_id'],
                'Ability'   => $row['slug'],
                'Name'      => $row['name'],
                'Order'     => (int) $row['apply_order'],
                'Classes'   => [],
                'Effects'   => [],
                'PlayRules' => [],
                'Unclear'   => [],
            ];
        }
        $rows = $this->rows(
            'SELECT k.modifier_id, c.slug ' . $from . 'JOIN ' . DB_PREFIX . 'rop_modifier_class k ON k.modifier_id = m.modifier_id '
            . 'JOIN ' . DB_PREFIX . 'rop_class c ON c.rop_class_id = k.rop_class_id' . $where . ' ORDER BY c.sort_order',
            $values
        );
        foreach ($rows as $row) {
            $modifiers[$row['modifier_id']]['Classes'][] = $row['slug'];
        }
        $affected = [];
        $rows = $this->rows(
            'SELECT x.modifier_effect_id, r.slug ' . $from . 'JOIN ' . DB_PREFIX . 'rop_modifier_effect x ON x.modifier_id = m.modifier_id '
            . 'JOIN ' . DB_PREFIX . 'rop_modifier_effect_row l ON l.modifier_effect_id = x.modifier_effect_id '
            . 'JOIN ' . DB_PREFIX . 'rop_class_ability r ON r.class_ability_id = l.class_ability_id' . $where . ' ORDER BY r.slug',
            $values
        );
        foreach ($rows as $row) {
            $affected[$row['modifier_effect_id']][] = $row['slug'];
        }
        $rows = $this->rows(
            'SELECT x.*, g.ability_id, g.slug AS given_slug, g.name AS given_name ' . $from
            . 'JOIN ' . DB_PREFIX . 'rop_modifier_effect x ON x.modifier_id = m.modifier_id '
            . 'LEFT JOIN ' . DB_PREFIX . 'rop_ability g ON g.rop_ability_id = x.rop_ability_id' . $where . ' ORDER BY x.modifier_id, x.sort_order',
            $values
        );
        foreach ($rows as $row) {
            $modifiers[$row['modifier_id']]['Effects'][] = [
                'Op'          => $row['op'],
                'Text'        => $row['rule_text'],
                'AbilityId'   => $this->int($row['ability_id']),
                'Ability'     => $row['given_slug'],
                'AbilityName' => $row['given_name'],
                'OptionGroup' => $row['option_group'],
                'PickRows'    => $this->int($row['pick_rows']),
                'Settings'    => json_decode($row['settings']),
                'Rows'        => $affected[$row['modifier_effect_id']] ?? [],
            ];
        }
        $rows = $this->rows(
            'SELECT n.* ' . $from . 'JOIN ' . DB_PREFIX . 'rop_modifier_note n ON n.modifier_id = m.modifier_id' . $where . ' ORDER BY n.modifier_id, n.sort_order',
            $values
        );
        foreach ($rows as $row) {
            $modifiers[$row['modifier_id']][$row['type'] === 'unclear' ? 'Unclear' : 'PlayRules'][] = $row['body'];
        }
        return ['Status' => Success(), 'Edition' => $this->editionOut($edition), 'Modifiers' => array_values($modifiers)];
    }

    // -----------------------------------------------------------------------
    // Finding things. Each returns [row, null] or [null, response with an error]
    // -----------------------------------------------------------------------

    private function edition($request): array
    {
        $sql = 'SELECT * FROM ' . DB_PREFIX . 'rop_edition WHERE ';
        if ($this->given($request, 'EditionId')) {
            $rows = $this->rows($sql . 'edition_id = :edition_id', ['edition_id' => (int) $request['EditionId']]);
        } elseif ($this->given($request, 'Edition')) {
            $rows = $this->rows($sql . 'version = :version', ['version' => ltrim(trim((string) $request['Edition']), 'Vv')]);
        } else {
            $rows = $this->rows($sql . 'is_current = 1 ORDER BY release_date DESC LIMIT 1');
            if ($rows === []) {
                return [null, ['Status' => ProcessingError(null, 'No Rules of Play edition is marked current.')]];
            }
        }
        return $rows === []
            ? [null, ['Status' => InvalidParameter(null, 'That Rules of Play edition is not loaded.')]]
            : [$rows[0], null];
    }

    /** [null, null] when the request names no class. */
    private function findClass($request, array $edition): array
    {
        $sql = 'SELECT * FROM ' . DB_PREFIX . 'rop_class WHERE edition_id = :edition_id AND ';
        $values = ['edition_id' => $edition['edition_id']];
        if ($this->given($request, 'ClassId')) {
            $rows = $this->rows($sql . 'class_id = :class_id', $values + ['class_id' => (int) $request['ClassId']]);
        } elseif ($this->given($request, 'Class')) {
            $class = (string) $request['Class'];
            $rows = $this->rows($sql . '(slug = :slug OR name = :name)', $values + ['slug' => $class, 'name' => $class]);
        } else {
            return [null, null];
        }
        return $rows === []
            ? [null, ['Status' => InvalidParameter(null, 'There is no such playable class in ' . $this->version($edition) . '.')]]
            : [$rows[0], null];
    }

    /** Sent, not blank, and a plain value: request[Class][]=x arrives as an array. */
    private function given($request, string $field): bool
    {
        return is_array($request) && isset($request[$field]) && is_scalar($request[$field]) && trim((string) $request[$field]) !== '';
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $values = []): array
    {
        $this->db->Clear();
        foreach ($values as $name => $value) {
            $this->db->$name = $value;
        }
        $set = $this->db->DataSet($sql);
        $this->db->Clear();
        $rows = [];
        while ($set->Next()) {
            $rows[] = $set->CurrentFieldSet();
        }
        return $rows;
    }

    // -----------------------------------------------------------------------
    // Rows to response fields
    // -----------------------------------------------------------------------

    private function int($value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private function version(array $edition): string
    {
        return 'V' . $edition['version'];
    }

    private function editionOut(array $row): array
    {
        return [
            'EditionId'         => (int) $row['edition_id'],
            'Edition'           => $this->version($row),
            'Name'              => $row['name'],
            'ReleaseDate'       => $row['release_date'],
            'IsCurrent'         => (bool) $row['is_current'],
            'DataVersion'       => $row['data_version'],
            'MagicPoints'       => [
                'PerLevel' => (int) $row['points_per_level'],
                'RollDown' => (bool) $row['points_roll_down'],
                'Text'     => $row['points_text'],
            ],
            'ChargeSpreadsText' => $row['charge_spreads_text'],
            'Copyright'         => $row['copyright'],
        ];
    }

    private function classOut(array $row, array $weapons): array
    {
        return [
            'ClassId'      => $this->int($row['class_id']),
            'Class'        => $row['slug'],
            'Name'         => $row['name'],
            'Kind'         => $row['kind'],
            'Description'  => $row['description'],
            'Examples'     => $row['examples'],
            'Garb'         => ['Text' => $row['garb_text'], 'SashColor' => $row['sash_color']],
            'Requirement'  => $row['requirement_text'] === null ? null : [
                'Text'               => $row['requirement_text'],
                'MinLevelInAnyClass' => $this->int($row['requirement_min_level']),
            ],
            'Equipment'    => [
                'ArmorMaxPoints' => (int) $row['armor_max_points'],
                'ShieldMaxSize'  => $row['shield_max_size'],
                'Weapons'        => $weapons,
            ],
            'LookThePart'  => [
                'Text'        => $row['ltp_text'],
                'MagicPoints' => $this->int($row['ltp_magic_points']),
                'Choose'      => $this->int($row['ltp_choose']),
            ],
            'PrintedPages' => $row['printed_pages'],
        ];
    }

    private function classAbilityOut(array $row): array
    {
        return [
            'Row'            => $row['slug'],
            'AbilityId'      => (int) $row['ability_id'],
            'Ability'        => $row['ability_slug'],
            'Name'           => $row['ability_name'],
            'Type'           => $row['type'],
            'School'         => $row['school'],
            'Source'         => $row['source'],
            'Level'          => (int) $row['level'],
            'Cost'           => $this->int($row['cost']),
            'MaxPurchases'   => $this->int($row['max_purchases']),
            'Choice'         => $row['choice_slug'],
            'Category'       => $row['category'],
            'Frequency'      => $row['freq_text'] === null ? null : [
                'Text'   => $row['freq_text'],
                'Per'    => $row['freq_per'],
                'Uses'   => $this->int($row['freq_uses']),
                'Charge' => $this->int($row['freq_charge']),
                'Carry'  => $row['carry_count'] === null ? null : ['Count' => (int) $row['carry_count'], 'Unit' => $row['carry_unit']],
            ],
            'Range'          => $row['range_text'],
            'IsAmbulant'     => (bool) $row['is_ambulant'],
            'IsSwift'        => (bool) $row['is_swift'],
        ];
    }

    private function abilityOut(array $row): array
    {
        return [
            'AbilityId'   => (int) $row['ability_id'],
            'Ability'     => $row['slug'],
            'Name'        => $row['name'],
            'Kind'        => $row['kind'],
            'Type'        => $row['type'],
            'School'      => $row['school'],
            'Range'       => $row['range_text'],
            'Incantation' => $row['incantation_raw'] === null ? null : [
                'Text'        => $row['incantation_text'],
                'Repetitions' => $this->int($row['incantation_repeat']),
                'Raw'         => $row['incantation_raw'],
            ],
            'Materials'   => $row['material_text'] === null ? null : [
                'Text'   => $row['material_text'],
                'Kind'   => $row['material_kind'],
                'Colors' => json_decode($row['material_colors'], true),
            ],
            'Effect'      => $row['effect'],
            'Limitations' => $row['limitations'],
            'Note'        => $row['note'],
            'PrintedPage' => $this->int($row['printed_page']),
        ];
    }
}
