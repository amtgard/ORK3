<?php

/**
 * BattleGameKit — CA-09: a park's shared prop inventory (ork_battlegame_park_kit, db-migrations/2026-12-15h) and the pure check "can we run
 * this game with what we have". Reads the library only through its public API (parkName, viewer, profanityErrors) and the play bar
 * (BattleGamePlay::mayLogAt = HasAuthority AUTH_PARK AUTH_EDIT); writes only its own table. Cuttable with CA-09.
 * Envelope as README 5.3: Status 0 ok; 1 bad request or not found; 3 not allowed.
 *
 * Who: anyone signed in reads any park's kit items (a list of cones and flags, and the attendance page it serves is open to all);
 * signed out reads nothing. The notes ("in the shed behind the pavilion") are for the park's own players and its officers only.
 * Officers who may sign players in at the park edit it (60 rows).
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with no arguments: public no-arg constructor, no I/O beyond `global $DB`.
 */
class BattleGameKit
{
    public const MAX_ROWS     = 60;
    public const MAX_LABEL    = 60;
    public const MAX_NOTE     = 200;
    public const MAX_QUANTITY = 9999;

    private $db;
    private ?BattleGame $game = null;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    private function game(): BattleGame
    {
        return $this->game ??= new BattleGame();
    }

    // -----------------------------------------------------------------------
    // Pure
    // -----------------------------------------------------------------------

    /**
     * Can a park with $kit run a game that needs $props for $teams teams and $players players?
     *
     * Each REQUIRED prop needs `quantity` (null: 1) times 1 for `game`, $teams for `team`, $players for `player`. The park has the sum of its
     * kit quantities of the same kind (a kit row with no quantity is "some": it covers any number). Two props of one kind draw on the same
     * stock, in order. A prop the park is short of is listed with its declared substitute; one that has a substitute does not make `ok`
     * false (a substitute is free text and cannot be matched to the kit). Optional props never block and are never listed.
     *
     * @param list<array> $props {kind, label, quantity, quantity_per, substitute, required}
     * @param list<array> $kit   {kind, label, quantity}
     * @return array{ok: bool, missing: list<array{kind: string, label: string, need: int, have: int, substitute: string}>}
     */
    public static function canRun(array $props, array $kit, int $teams, int $players): array
    {
        $stock = [];
        $some  = [];
        foreach ($kit as $k) {
            $kind = (string) ($k['kind'] ?? '');
            if ($kind === '') {
                continue;
            }
            if (!isset($k['quantity']) || $k['quantity'] === null || $k['quantity'] === '') {
                $some[$kind] = true;
            } else {
                $stock[$kind] = ($stock[$kind] ?? 0) + max(0, (int) $k['quantity']);
            }
        }
        $missing = [];
        $ok = true;
        foreach ($props as $p) {
            if (!is_array($p)) {
                continue;
            }
            if (!self::isRequired($p)) {
                continue;
            }
            $kind = (string) ($p['kind'] ?? '');
            $q    = isset($p['quantity']) && $p['quantity'] !== null && $p['quantity'] !== '' ? max(0, (int) $p['quantity']) : 1;
            $per  = (string) ($p['quantity_per'] ?? 'game');
            $need = $q * ($per === 'team' ? max(0, $teams) : ($per === 'player' ? max(0, $players) : 1));
            if ($need <= 0 || isset($some[$kind])) {
                continue;
            }
            $have = $stock[$kind] ?? 0;
            $stock[$kind] = max(0, $have - $need);
            if ($have >= $need) {
                continue;
            }
            $sub = trim((string) ($p['substitute'] ?? ''));
            $missing[] = ['kind' => $kind, 'label' => (string) ($p['label'] ?? ''), 'need' => $need, 'have' => $have, 'substitute' => $sub];
            if ($sub === '') {
                $ok = false;
            }
        }
        return ['ok' => $ok, 'missing' => $missing];
    }

    /** The headcount the pure check searches up to; a kit that covers this many is "enough for any game". */
    public const MAX_HEADCOUNT = 2000;

    /**
     * The most players the kit covers for these props: the largest headcount for which canRun is ok. Null when even MAX_HEADCOUNT is
     * covered (nothing in the kit limits the game); 0 when a prop that does not depend on the headcount is already short.
     *
     * @param list<array> $props
     * @param list<array> $kit
     */
    public static function enoughFor(array $props, array $kit, int $teams): ?int
    {
        if (self::canRun($props, $kit, $teams, self::MAX_HEADCOUNT)['ok']) {
            return null;
        }
        if (!self::canRun($props, $kit, $teams, 0)['ok']) {
            return 0;
        }
        $lo = 0;
        $hi = self::MAX_HEADCOUNT;   // lo is covered, hi is not
        while ($hi - $lo > 1) {
            $mid = intdiv($lo + $hi, 2);
            if (self::canRun($props, $kit, $teams, $mid)['ok']) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }
        return $lo;
    }

    /** A prop is required unless its flag says 0 / false (a missing flag means required, as the column default does). */
    private static function isRequired(array $p): bool
    {
        $r = $p['required'] ?? 1;
        return !($r === 0 || $r === '0' || $r === false);
    }

    /**
     * The rows of a kit save, cleaned, or an error message.
     *
     * @return list<array{kind: string, label: string, quantity: ?int, note: string}>|string
     */
    public static function cleanRows(array $rows)
    {
        if (count($rows) > self::MAX_ROWS) {
            return 'A park kit holds at most ' . self::MAX_ROWS . ' rows.';
        }
        $out = [];
        foreach (array_values($rows) as $r) {
            if (!is_array($r)) {
                return 'Bad request.';
            }
            $kind = (string) ($r['kind'] ?? '');
            if (!isset(BattleGameCatalog::PROP_KINDS[$kind])) {
                return 'Pick what kind of prop each row is.';
            }
            $label = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', (string) ($r['label'] ?? '')));
            if ($label === '' || mb_strlen($label) > self::MAX_LABEL) {
                return 'Give each row a name of up to ' . self::MAX_LABEL . ' characters.';
            }
            $q = $r['quantity'] ?? null;
            if ($q === null || $q === '') {
                $q = null;
            } elseif (!(is_int($q) || (is_string($q) && ctype_digit($q))) || (int) $q < 1 || (int) $q > self::MAX_QUANTITY) {
                return 'A quantity is between 1 and ' . self::MAX_QUANTITY . ', or blank for "some".';
            } else {
                $q = (int) $q;
            }
            $note = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) ($r['note'] ?? '')));
            if (mb_strlen($note) > self::MAX_NOTE) {
                return 'Keep each note under ' . self::MAX_NOTE . ' characters.';
            }
            $out[] = ['kind' => $kind, 'label' => $label, 'quantity' => $q, 'note' => $note];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Reads and writes
    // -----------------------------------------------------------------------

    /**
     * The park's kit. Notes are returned only to the park's own players and to officers who may sign players in at it; everyone else
     * gets the items with an empty note. Token is the stale-edit token to send back with save.
     *
     * @return array Status, Park {id, name}, Items list<{kind, label, quantity, note}>, CanEdit, NotesVisible, Token
     */
    public function get(int $uid, int $parkId): array
    {
        if ($uid <= 0) {
            return $this->denied('Sign in to see the park\'s kit.');
        }
        $name = $this->game()->parkName($parkId);
        if ($parkId <= 0 || $name === null) {
            return $this->fail('Park not found.');
        }
        $canEdit = (new BattleGamePlay())->mayLogAt($uid, $parkId);
        $notes   = $canEdit || (int) ($this->game()->viewer($uid)['park_id'] ?? 0) === $parkId;
        $items = [];
        foreach ($this->fetchAll('SELECT kind, label, quantity, note FROM ' . DB_PREFIX . 'battlegame_park_kit WHERE park_id = ' . (int) $parkId . ' ORDER BY kind, label, kit_id') as $r) {
            $items[] = ['kind' => (string) $r['kind'], 'label' => (string) $r['label'], 'quantity' => $r['quantity'] === null ? null : (int) $r['quantity'], 'note' => $notes ? (string) $r['note'] : ''];
        }
        return $this->ok(['Park' => ['id' => $parkId, 'name' => $name], 'Items' => $items, 'CanEdit' => $canEdit, 'NotesVisible' => $notes, 'Token' => $this->tokenFor($this->kitState($parkId))]);
    }

    /** @return array{n: int, at: string, sum: int} what a kit's rows say about themselves: count, newest time, sum of ids (every save makes new ids) */
    private function kitState(int $parkId, bool $lock = false): array
    {
        $r = $this->fetchAll('SELECT COUNT(*) AS n, MAX(updated_at) AS last_at, COALESCE(SUM(kit_id), 0) AS id_sum FROM ' . DB_PREFIX . 'battlegame_park_kit WHERE park_id = ' . (int) $parkId . ($lock ? ' FOR UPDATE' : ''));
        return ['n' => (int) ($r[0]['n'] ?? 0), 'at' => (string) ($r[0]['last_at'] ?? ''), 'sum' => (int) ($r[0]['id_sum'] ?? 0)];
    }

    /** 'none' for a park with no kit yet, so two officers who both start from nothing are caught as well. */
    private function tokenFor(array $state): string
    {
        return $state['n'] === 0 ? 'none' : substr(sha1($state['n'] . '|' . $state['at'] . '|' . $state['sum']), 0, 16);
    }

    /**
     * Replace the whole list. Officers who may sign players in at the park only. $token (from get) makes it a compare-and-set: when the
     * kit was changed since, nothing is written and the answer is Status 1 with Stale true.
     *
     * @return array Status, Token
     */
    public function save(int $uid, int $parkId, array $rows, ?string $token = null): array
    {
        if ($uid <= 0) {
            return $this->denied('Sign in first.');
        }
        if ($parkId <= 0 || $this->game()->parkName($parkId) === null) {
            return $this->fail('Park not found.');
        }
        if (!(new BattleGamePlay())->mayLogAt($uid, $parkId)) {
            return $this->denied('Only people who can sign players in at this park can change its kit.');
        }
        $clean = self::cleanRows($rows);
        if (is_string($clean)) {
            return $this->fail($clean);
        }
        $bad = BattleGame::profanityErrors([
            'props' => array_map(static fn ($r) => ['label' => $r['label']], $clean),
            'core'  => ['summary' => implode("\n", array_column($clean, 'note'))],   // every signed-in user reads the notes too (review M3)
        ]);
        if ($bad) {
            return $this->fail((string) reset($bad));
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save. Try again.');
        }
        if ($token !== null && $token !== '' && !hash_equals($this->tokenFor($this->kitState((int) $parkId, true)), $token)) {
            $this->exec('ROLLBACK');
            return $this->fail('This kit was changed somewhere else. Reload to see it, then make your change again.') + ['Stale' => true];
        }
        $now = '\'' . date('Y-m-d H:i:s') . '\'';
        $ok  = $this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_park_kit WHERE park_id = ' . (int) $parkId);
        foreach ($clean as $r) {
            $ok = $ok && $this->exec('INSERT INTO ' . DB_PREFIX . 'battlegame_park_kit (park_id, kind, label, quantity, note, updated_by, updated_at) VALUES ('
                . (int) $parkId . ', ' . $this->val($r['kind']) . ', ' . $this->val($r['label']) . ', ' . ($r['quantity'] === null ? 'NULL' : (int) $r['quantity']) . ', '
                . $this->val($r['note']) . ', ' . (int) $uid . ', ' . $now . ')');
        }
        if (!$ok) {
            $this->exec('ROLLBACK');
            return $this->fail('Could not save. Try again.');
        }
        if (!$this->exec('COMMIT')) {
            $this->exec('ROLLBACK');
            return $this->fail('Could not save. Try again.');
        }
        return $this->ok(['Token' => $this->tokenFor($this->kitState((int) $parkId))]);
    }

    /**
     * "Can our park run this?" for a game payload (BattleGame::get): the viewer's home park kit against the game's props. Null when there is
     * nothing to say (signed out, no home park, an empty kit, or no required props).
     *
     * Per-player props are counted against the game's derived totals (game['totals'], which already allow for count_basis), or against
     * $headcount, today's count, when the caller has one. `ok` is judged at the headcount, else at the smallest size the game is played
     * at; `enough_for` is the most players the kit covers (null: no limit), which is what a reeve needs to know.
     *
     * @return array|null {park_id, park_name, ok, missing[], enough_for, players, headcount}
     */
    public function check(int $uid, array $game, ?int $headcount = null): ?array
    {
        if ($uid <= 0) {
            return null;
        }
        $parkId = (int) ($this->game()->viewer($uid)['park_id'] ?? 0);
        $name   = $parkId > 0 ? $this->game()->parkName($parkId) : null;
        if ($name === null) {
            return null;
        }
        $kit = $this->fetchAll('SELECT kind, label, quantity FROM ' . DB_PREFIX . 'battlegame_park_kit WHERE park_id = ' . (int) $parkId);
        $props = array_values(array_filter((array) ($game['props'] ?? []), 'is_array'));
        if (!$kit || !$props) {
            return null;
        }
        $core    = (array) ($game['core'] ?? []);
        $totals  = (array) ($game['totals'] ?? []);
        $teams   = (int) ($core['team_count_max'] ?? 0) ?: ((int) ($core['team_count_min'] ?? 0) ?: (count((array) ($game['teams'] ?? [])) ?: 2));
        $players = $headcount !== null && $headcount > 0 ? $headcount : ((int) ($totals['min'] ?? 0) ?: (int) ($totals['max'] ?? 0));
        if ($players <= 0) {
            $players = (int) ($core['players_min'] ?? 0) ?: (int) ($core['players_max'] ?? 0);
        }
        $r = self::canRun($props, $kit, $teams, $players);
        if (!array_filter($props, [self::class, 'isRequired'])) {
            return null;   // only optional props: nothing to promise
        }
        return [
            'park_id' => $parkId, 'park_name' => $name, 'ok' => $r['ok'], 'missing' => $r['missing'],
            'enough_for' => self::enoughFor($props, $kit, $teams), 'players' => $players, 'headcount' => $headcount !== null && $headcount > 0 ? $headcount : null,
        ];
    }

    // -----------------------------------------------------------------------
    // Plumbing
    // -----------------------------------------------------------------------

    private function val($s): string
    {
        return $s === null ? 'NULL' : '\'' . str_replace(["'", '\\'], ["''", '\\\\'], (string) $s) . '\'';
    }

    /** @return list<array<string, mixed>> */
    private function fetchAll(string $sql): array
    {
        $this->db->Clear();
        $rs  = $this->db->DataSet($sql);
        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[] = $rs->CurrentFieldSet();
            }
        }
        return $out;
    }

    private function exec(string $sql): bool
    {
        $this->db->Clear();
        if (method_exists($this->db, 'ExecuteChecked')) {
            return (bool) $this->db->ExecuteChecked($sql);
        }
        $this->db->Execute($sql);
        return true;
    }

    private function ok(array $payload = []): array
    {
        return ['Status' => 0, 'Error' => ''] + $payload;
    }

    private function fail(string $error): array
    {
        return ['Status' => 1, 'Error' => $error];
    }

    private function denied(string $error): array
    {
        return ['Status' => 3, 'Error' => $error];
    }
}
