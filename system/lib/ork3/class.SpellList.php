<?php

/**
 * Spell lists from third-party generators: check one against the rules, and
 * report a finished one so that Amtgard can see which spells people take.
 *
 * PUBLIC, no token. A report holds nothing about the player: no mundane_id,
 * token or IP address, and the list's name is not stored. Same principle as
 * ork_api_tally.
 *
 * Both methods take request[List], as fields or as one JSON string:
 *   Format       1
 *   Edition      'V8.08'; default is the current edition
 *   Class        slug or name
 *   Level        1 to 6
 *   LookThePart  true or false
 *   Picks        what the player bought or chose, a list of
 *                  AbilityId      the permanent Amtgard ID of the ability
 *                  Level          1 to 6 or 'ltp', needed if the class has the ability more than once
 *                  Row, Ability   in place of AbilityId, for an app without the IDs: 'wizard/4/fireball', or a slug or name
 *                  Count          how many were bought, default 1
 *                  Experienced    how many of those Experienced is used on, default 0
 *
 * The rules come from RulesOfPlay's own public methods, so an app can do the
 * same check with what the API gives it.
 */
class SpellList extends Ork3
{
    private const FORMAT = 1;
    private const MAX_PICKS = 100;
    private const MAX_COUNT = 99;
    private const MAX_JSON_BYTES = 20000;
    /** New reports taken in a day, from all apps together, so a runaway client cannot fill the table. */
    private const MAX_REPORTS_PER_DAY = 20000;

    /** Is this list legal? Stores nothing. */
    public function CheckList($request = [])
    {
        [$result, $error] = $this->check($request);
        return $error ?? $result;
    }

    /**
     * The same check, and a legal list is stored. Also required:
     *   ListKey  a random id the app keeps with the list. The same key again replaces the earlier report.
     *   Client   the app's name, unless it sends the X-ORK-Client header.
     */
    public function SubmitList($request = [])
    {
        $key = is_array($request) && is_string($request['ListKey'] ?? null) ? $request['ListKey'] : '';
        if (!preg_match('/^[A-Za-z0-9._-]{8,64}$/D', $key)) {
            return ['Status' => InvalidParameter(null, 'ListKey is required: 8 to 64 letters, digits, dots, dashes or underscores. Use a random id, such as a UUID.')];
        }
        $client = $this->client($request);
        if ($client === '') {
            return ['Status' => InvalidParameter(null, 'Name your app in the X-ORK-Client header or in Client.')];
        }
        [$result, $error] = $this->check($request);
        if ($error !== null) {
            return $error;
        }
        $result['Stored'] = false;
        if (!$result['Legal']) {
            return $result;
        }
        // A Magic User with nothing bought has not made a list yet, and would lower every percentage
        if ($result['MagicPoints'] !== null && $result['List']['Picks'] === []) {
            $result['NotStoredReason'] = 'The list is empty.';
            return $result;
        }
        $problem = $this->store($result['List'], $client, hash('sha256', $key));
        if ($problem !== null) {
            return ['Status' => ProcessingError(null, $problem)];
        }
        $result['Stored'] = true;
        return $result;
    }

    // -----------------------------------------------------------------------
    // The check. Each step returns [value, null] or [null, response with an error]
    // -----------------------------------------------------------------------

    private function check($request): array
    {
        [$list, $error] = $this->read($request);
        if ($error !== null) {
            return [null, ['Status' => InvalidParameter(null, $error)]];
        }
        $rules = new RulesOfPlay();
        $which = ['Edition' => $list['Edition'], 'Class' => $list['Class']];
        $class = $rules->GetClass($which);
        if ($class['Status']['Status'] !== ServiceErrorIds::Success) {
            return [null, ['Status' => $class['Status']]];
        }
        $which['Edition'] = $class['Edition']['Edition'];
        $modifiers = $rules->GetModifiers($which);

        $problems = [];
        $picks = $this->findRows($list['Picks'], $class, $problems);
        $this->checkPicks($picks, $class, $list['Level'], $list['LookThePart'], $problems);
        $costs = $this->applyModifiers($picks, $modifiers['Modifiers'], $class, $problems);
        $points = null;
        if ($class['Class']['Kind'] === 'magic-user') {
            $points = $this->checkPoints($picks, $costs, $class, $list['Level'], $list['LookThePart'], $problems);
        }

        $out = [];
        foreach ($picks as $row => $pick) {
            $out[] = [
                'AbilityId'   => $pick['Line']['AbilityId'],
                'Row'         => $row,
                'Ability'     => $pick['Line']['Ability'],
                'Name'        => $pick['Line']['Name'],
                'Level'       => $this->levelOf($pick['Line']),
                'Count'       => $pick['Count'],
                'Experienced' => $pick['Experienced'],
            ];
        }
        return [[
            'Status'      => Success(),
            'Legal'       => $problems === [],
            'Problems'    => $problems,
            'MagicPoints' => $points,
            'List'        => [
                'Format'      => self::FORMAT,
                'Edition'     => $class['Edition']['Edition'],
                'Class'       => $class['Class']['Class'],
                'Level'       => $list['Level'],
                'LookThePart' => $list['LookThePart'],
                'Picks'       => $out,
            ],
        ], null];
    }

    /** The request as clean values. Form posts send every value as a string, so '4' and 'true' are fine. */
    private function read($request): array
    {
        $list = is_array($request) ? ($request['List'] ?? null) : null;
        if (is_string($list)) {
            $list = strlen($list) > self::MAX_JSON_BYTES ? null : json_decode($list, true, 8);
        }
        if (!is_array($list)) {
            return [null, 'List is required, as fields or as a JSON object.'];
        }
        if ($this->whole($list['Format'] ?? self::FORMAT, 1, PHP_INT_MAX) !== self::FORMAT) {
            return [null, 'This ORK reads spell list Format ' . self::FORMAT . '.'];
        }
        foreach (['Edition', 'Class'] as $field) {
            if (isset($list[$field]) && !is_string($list[$field])) {
                return [null, "$field must be text."];
            }
        }
        if (trim($list['Class'] ?? '') === '') {
            return [null, 'Class is required.'];
        }
        $level = $this->whole($list['Level'] ?? null, 1, 6);
        if ($level === null) {
            return [null, 'Level is required, from 1 to 6.'];
        }
        $look = filter_var($list['LookThePart'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($look === null) {
            return [null, 'LookThePart must be true or false.'];
        }
        // An empty list disappears from a form post, and jQuery sends one as ''
        $sent = $list['Picks'] ?? [];
        $sent = $sent === '' ? [] : $sent;
        if (!is_array($sent) || count($sent) > self::MAX_PICKS) {
            return [null, 'Picks must be a list of at most ' . self::MAX_PICKS . '.'];
        }
        $picks = [];
        foreach ($sent as $pick) {
            $row = is_array($pick) ? ($pick['Row'] ?? '') : null;
            $ability = is_array($pick) ? ($pick['Ability'] ?? '') : null;
            $sentId = is_array($pick) ? ($pick['AbilityId'] ?? '') : '';
            $id = $sentId === '' ? null : $this->whole($sentId, 1, PHP_INT_MAX);
            if ($sentId !== '' && $id === null) {
                return [null, 'AbilityId must be a whole number.'];
            }
            if (!is_string($row) || !is_string($ability) || ($id === null && trim($row . $ability) === '')) {
                return [null, 'Every pick needs an AbilityId.'];
            }
            $at = $pick['Level'] ?? null;
            $at = is_string($at) && strtolower($at) === 'ltp' ? 'ltp' : $this->whole($at, 1, 6);
            if ($at === null && isset($pick['Level']) && $pick['Level'] !== '') {
                return [null, "The Level of a pick must be 1 to 6, or 'ltp'."];
            }
            $count = $this->whole($pick['Count'] ?? 1, 0, self::MAX_COUNT);
            $experienced = $this->whole($pick['Experienced'] ?? 0, 0, self::MAX_COUNT);
            if ($count === null || $experienced === null) {
                return [null, 'Count and Experienced must be numbers from 0 to ' . self::MAX_COUNT . '.'];
            }
            if ($count > 0) {
                // AbilityId wins: an app may send its own wording beside it
                $picks[] = ['AbilityId' => $id, 'Row' => $id === null ? trim($row) : '', 'Ability' => trim($ability), 'Level' => $at, 'Count' => $count, 'Experienced' => $experienced];
            }
        }
        return [[
            'Edition'     => trim($list['Edition'] ?? ''),
            'Class'       => trim($list['Class']),
            'Level'       => $level,
            'LookThePart' => $look,
            'Picks'       => $picks,
        ], null];
    }

    private function whole($value, int $min, int $max): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        return $number === false ? null : $number;
    }

    /** The class line each pick means: Row => [Line, Count, Experienced], in rulebook order. */
    private function findRows(array $sent, array $class, array &$problems): array
    {
        $lines = array_column(array_merge($class['Abilities'], $class['LookThePart'], $class['Purchases']), null, 'Row');
        $found = [];
        foreach ($sent as $pick) {
            $name = $pick['Row'] !== '' ? $pick['Row'] : $pick['Ability'];
            if ($pick['AbilityId'] !== null) {
                $name = 'Ability ' . $pick['AbilityId'] . ($name === '' ? '' : " ($name)");
            }
            if ($pick['Row'] !== '') {
                $matches = isset($lines[$pick['Row']]) ? [$lines[$pick['Row']]] : [];
            } else {
                $matches = array_filter($lines, function ($line) use ($pick) {
                    $same = $pick['AbilityId'] !== null
                        ? $line['AbilityId'] === $pick['AbilityId']
                        : in_array(mb_strtolower($pick['Ability']), [$line['Ability'], mb_strtolower($line['Name'])], true);
                    return $same && ($pick['Level'] === null || $pick['Level'] === $this->levelOf($line));
                });
                // A line the player always has cannot be what was picked, if there is another
                $matches = array_filter($matches, fn ($line) => !$this->alwaysHas($line, $class)) ?: $matches;
            }
            if ($matches === []) {
                $problems[] = $this->problem(null, $this->shorten($name) . ' is not on the ' . $class['Class']['Name'] . ' list.');
                continue;
            }
            if (count($matches) > 1) {
                $problems[] = $this->problem(null, $this->shorten($name) . ' is on the ' . $class['Class']['Name'] . ' list more than once: send its Level too.');
                continue;
            }
            $row = reset($matches)['Row'];
            $found[$row]['Count'] = ($found[$row]['Count'] ?? 0) + $pick['Count'];
            $found[$row]['Experienced'] = ($found[$row]['Experienced'] ?? 0) + $pick['Experienced'];
        }
        $picks = [];
        foreach ($lines as $row => $line) {
            if (isset($found[$row])) {
                $picks[$row] = ['Line' => $line] + $found[$row];
            }
        }
        return $picks;
    }

    /** @return int|string 1 to 6, or 'ltp' */
    private function levelOf(array $line)
    {
        return $line['Source'] === 'look_the_part' ? 'ltp' : $line['Level'];
    }

    private function alwaysHas(array $line, array $class): bool
    {
        return ($line['Source'] === 'class' && $line['Choice'] === null)
            || ($line['Source'] === 'look_the_part' && $class['Class']['LookThePart']['Choose'] === null);
    }

    private function checkPicks(array $picks, array $class, int $level, bool $look, array &$problems): void
    {
        $lookPicks = 0;
        $chosen = [];
        foreach ($picks as ['Line' => $line, 'Count' => $count]) {
            if ($line['Source'] === 'look_the_part') {
                $lookPicks++;
                if (!$look) {
                    $problems[] = $this->problem($line, $line['Name'] . ' needs Look The Part.');
                    continue;
                }
            }
            if ($this->alwaysHas($line, $class)) {
                $problems[] = $this->problem($line, $line['Name'] . ' is not a pick, the class always has it.');
            } elseif ($line['Level'] > $level) {
                $problems[] = $this->problem($line, $line['Name'] . ' needs level ' . $line['Level'] . '.');
            }
            if ($line['Source'] === 'purchase') {
                if ($line['MaxPurchases'] !== null && $count > $line['MaxPurchases']) {
                    $problems[] = $this->problem($line, $line['Name'] . ' was bought ' . $count . ' times, the most allowed is ' . $line['MaxPurchases'] . '.');
                }
            } elseif ($count > 1) {
                $problems[] = $this->problem($line, $line['Name'] . ' may only be picked once.');
            }
            if ($line['Choice'] !== null) {
                $chosen[$line['Choice']] = ($chosen[$line['Choice']] ?? 0) + 1;
            }
        }
        foreach ($class['Choices'] as $choice) {
            if (($chosen[$choice['Choice']] ?? 0) > $choice['Choose']) {
                $problems[] = $this->problem(null, 'Too many picked at level ' . $choice['Level'] . ': only ' . $choice['Choose'] . ' of ' . implode(', ', $choice['Options']) . '.');
            }
        }
        $most = $class['Class']['LookThePart']['Choose'];
        if ($look && $most !== null && $lookPicks > $most) {
            $problems[] = $this->problem(null, "Too many Look The Part abilities picked: only $most allowed.");
        }
    }

    /** What Archetypes forbid, what Experienced is used on, and the cost of each row afterwards. */
    private function applyModifiers(array $picks, array $modifiers, array $class, array &$problems): array
    {
        $costs = array_map(fn ($pick) => $pick['Line']['Cost'], $picks);
        $owned = [];
        foreach ($picks as $pick) {
            $owned[$pick['Line']['Ability']] = ($owned[$pick['Line']['Ability']] ?? 0) + $pick['Count'];
        }
        $slots = 0;
        $eligible = [];
        foreach ($modifiers as $modifier) {
            if (!isset($owned[$modifier['Ability']])) {
                continue;
            }
            foreach ($modifier['Effects'] as $effect) {
                if ($effect['PickRows'] !== null) {
                    $slots = $owned[$modifier['Ability']];
                    $eligible = array_merge($eligible, $effect['Rows']);
                    continue;
                }
                foreach (array_intersect($effect['Rows'], array_keys($picks)) as $row) {
                    $settings = (array) $effect['Settings'];
                    if ($effect['Op'] === 'forbid_purchase') {
                        $problems[] = $this->problem($picks[$row]['Line'], $modifier['Name'] . ' does not allow ' . $picks[$row]['Line']['Name'] . '.');
                    } elseif ($effect['Op'] === 'multiply' && $settings['field'] === 'cost') {
                        $costs[$row] *= $settings['by'];
                    } elseif ($effect['Op'] === 'set') {
                        $costs[$row] = ((array) $settings['values'])['cost'] ?? $costs[$row];
                    }
                }
            }
        }
        $used = 0;
        foreach ($picks as $row => $pick) {
            $used += $pick['Experienced'];
            if ($pick['Experienced'] > 0 && ($pick['Experienced'] > $pick['Count'] || !in_array($row, $eligible, true))) {
                $problems[] = $this->problem($pick['Line'], 'Experienced cannot be used on ' . $pick['Line']['Name'] . ' ' . $pick['Experienced'] . ' time(s).');
            }
        }
        if ($used !== $slots) {
            $problems[] = $this->problem(null, "Experienced was bought $slots time(s) and used $used time(s).");
        }
        return $costs;
    }

    /** Points of a level may be spent at that level or lower. */
    private function checkPoints(array $picks, array $costs, array $class, int $level, bool $look, array &$problems): array
    {
        $per = $class['Edition']['MagicPoints']['PerLevel'];
        $extra = $look ? (int) $class['Class']['LookThePart']['MagicPoints'] : 0;
        $spent = 0;
        $worst = null;
        for ($from = $level; $from >= 1; $from--) {
            $used = 0;
            foreach ($picks as $row => $pick) {
                $used += $pick['Line']['Level'] >= $from ? $costs[$row] * $pick['Count'] : 0;
            }
            $have = $per * ($level - $from + 1) + $extra;
            if ($used > $have) {
                $worst = "Level $from and higher costs $used points, and there are $have.";
            }
            $spent = $used;
        }
        if ($worst !== null) {
            $problems[] = $this->problem(null, $worst);
        }
        return ['Available' => $per * $level + $extra, 'Spent' => $spent];
    }

    private function problem(?array $line, string $text): array
    {
        return [
            'AbilityId' => $line['AbilityId'] ?? null,
            'Level'     => $line === null ? null : $this->levelOf($line),
            'Row'       => $line['Row'] ?? null,
            'Text'      => $text,
        ];
    }

    /** What the app sent, short enough to repeat in a message. */
    private function shorten(string $text): string
    {
        return mb_substr($text, 0, 80);
    }

    // -----------------------------------------------------------------------
    // Reports
    // -----------------------------------------------------------------------

    /** 'Swiftgard/2.1 (Android)' is 'Swiftgard', so that a new version of an app still replaces its own reports. */
    private function client($request): string
    {
        $label = $_SERVER['HTTP_X_ORK_CLIENT'] ?? '';
        if (is_array($request) && is_string($request['Client'] ?? null) && trim($request['Client']) !== '') {
            $label = $request['Client'];
        }
        $label = preg_replace('/[^\x20-\x7E]+/', ' ', (string) $label);
        return trim(substr(trim(preg_replace('~[/ ]v?\d.*$~i', '', trim($label))), 0, 40));
    }

    /** Null, or what went wrong. */
    private function store(array $list, string $client, string $keyHash): ?string
    {
        $table = DB_PREFIX . 'rop_list_report';
        $isNew = $this->reportId($client, $keyHash) === null;
        if ($isNew) {
            $this->db->Clear();
            $set = $this->db->DataSet("SELECT COUNT(*) AS reports FROM $table WHERE reported_on = CURDATE()");
            if ($set->Next() && (int) $set->CurrentFieldSet()['reports'] >= self::MAX_REPORTS_PER_DAY) {
                return 'No more lists can be stored today.';
            }
        }

        // Two reports at the same moment can deadlock; the loser is rolled back and tried again
        for ($try = 0; $try < 4; $try++) {
            if ($try > 0) {
                usleep(random_int(5000, 40000));
            }
            $this->db->BeginTrans();
            if ($this->writeReport($list, $client, $keyHash, $isNew)) {
                if ($this->db->CommitTrans()) {
                    return null;
                }
            } else {
                $this->db->RollbackTrans();
            }
        }
        return 'The list could not be stored. Try again later.';
    }

    private function writeReport(array $list, string $client, string $keyHash, bool $isNew): bool
    {
        $table = DB_PREFIX . 'rop_list_report';
        $report = [
            'edition'       => ltrim($list['Edition'], 'V'),
            'class_slug'    => $list['Class'],
            'level'         => $list['Level'],
            'look_the_part' => (int) $list['LookThePart'],
        ];
        $key = ['client' => $client, 'list_key_hash' => $keyHash];
        // IGNORE: the same key may have arrived in another request since
        if ($isNew && !$this->write(
            "INSERT IGNORE INTO $table (client, list_key_hash, edition, class_slug, level, look_the_part, reported_on) "
            . 'VALUES (:client, :list_key_hash, :edition, :class_slug, :level, :look_the_part, CURDATE())',
            $key + $report
        )) {
            return false;
        }
        // Locks the report, so that two versions of one list cannot mix. Nothing may be read before this:
        // the first SELECT fixes what the rest of the transaction sees
        $ok = $this->write(
            "UPDATE $table SET edition = :edition, class_slug = :class_slug, level = :level, look_the_part = :look_the_part, reported_on = CURDATE() "
            . 'WHERE client = :client AND list_key_hash = :list_key_hash',
            $key + $report
        );
        $id = $ok ? $this->reportId($client, $keyHash) : null;
        if ($id === null) {
            return false;
        }
        // Deleting rows that are not there would lock the end of the table for everyone
        $line = 'list_report_id = :id AND ability_id = :ability_id AND level = :level';
        foreach ($this->reportRows($id) as $old) {
            if (!$this->write("DELETE FROM {$table}_row WHERE $line", ['id' => $id] + $old)) {
                return false;
            }
        }
        foreach ($list['Picks'] as $pick) {
            $ok = $ok && $this->write(
                "INSERT INTO {$table}_row (list_report_id, ability_id, level, pick_count, experienced_count) "
                . 'VALUES (:id, :ability_id, :level, :pick_count, :experienced_count)',
                [
                    'id'                => $id,
                    'ability_id'        => $pick['AbilityId'],
                    'level'             => $pick['Level'] === 'ltp' ? 0 : $pick['Level'],
                    'pick_count'        => $pick['Count'],
                    'experienced_count' => $pick['Experienced'],
                ]
            );
        }
        return $ok;
    }

    /** @return list<array{ability_id: int, level: int}> */
    private function reportRows(int $id): array
    {
        $this->db->Clear();
        $this->db->id = $id;
        $set = $this->db->DataSet('SELECT ability_id, level FROM ' . DB_PREFIX . 'rop_list_report_row WHERE list_report_id = :id');
        $this->db->Clear();
        $rows = [];
        while ($set->Next()) {
            $row = $set->CurrentFieldSet();
            $rows[] = ['ability_id' => (int) $row['ability_id'], 'level' => (int) $row['level']];
        }
        return $rows;
    }

    private function reportId(string $client, string $keyHash): ?int
    {
        $this->db->Clear();
        $this->db->client = $client;
        $this->db->list_key_hash = $keyHash;
        $set = $this->db->DataSet('SELECT list_report_id FROM ' . DB_PREFIX . 'rop_list_report WHERE client = :client AND list_key_hash = :list_key_hash');
        $this->db->Clear();
        return $set->Next() ? (int) $set->CurrentFieldSet()['list_report_id'] : null;
    }

    private function write(string $sql, array $values): bool
    {
        $this->db->Clear();
        foreach ($values as $name => $value) {
            $this->db->$name = $value;
        }
        $ok = $this->db->ExecuteChecked($sql);
        $this->db->Clear();
        return $ok;
    }
}
