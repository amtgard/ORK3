<?php

require_once __DIR__ . '/BattleGameDb.php';

/**
 * BattleGamePlan — CA-05: game-day plans (run sheets). All SQL of the addition lives here (ork_battlegame_plan, ork_battlegame_plan_item,
 * db-migrations/2026-12-15e). Reads the library only through its public API (get / visibleWhere / suggest / search); writes only its own
 * tables. Cuttable with CA-05. Envelope as README 5.3: Status 0 ok; 1 bad request or not found; 3 not allowed.
 *
 * Who sees what: the owner reads and writes. With shared_with_park = 1 the officers of park_id (the bar "We played this" uses) read it, never write.
 * A game the reader may not see is "A game you cannot see" with its minutes: its id and title never leave this class.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with no arguments: public no-arg constructor, no I/O beyond `global $DB`.
 */
class BattleGamePlan
{
    use BattleGameDb;

    public const MAX_PLANS = 50;
    public const MAX_ITEMS = 20;
    public const MAX_TITLE = 120;
    public const MAX_NOTE  = 200;
    public const MAX_MINUTES = 600;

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
    // Reads
    // -----------------------------------------------------------------------

    /**
     * The caller's own plans, plus plans shared with a park the caller may log plays at.
     *
     * @return array Status, Plans list<{id, title, plan_date, park_id, park_name, shared_with_park, item_count, mine, owner}>
     */
    public function listFor(int $uid): array
    {
        if ($uid <= 0) {
            return $this->denied('Sign in to see your plans.');
        }
        $rows = $this->fetchAll('SELECT p.*, (SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_plan_item i WHERE i.plan_id = p.plan_id) AS item_count FROM '
            . DB_PREFIX . 'battlegame_plan p WHERE p.owner_mundane_id = ' . (int) $uid . ' ORDER BY (p.plan_date IS NULL), p.plan_date DESC, p.plan_id DESC LIMIT ' . self::MAX_PLANS);
        $parks = [];
        foreach ((new BattleGamePlay())->parksFor($uid) as $p) {
            $parks[(int) $p['id']] = true;
        }
        if ($parks) {
            $rows = array_merge($rows, $this->fetchAll('SELECT p.*, (SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_plan_item i WHERE i.plan_id = p.plan_id) AS item_count FROM '
                . DB_PREFIX . 'battlegame_plan p WHERE p.shared_with_park = 1 AND p.owner_mundane_id <> ' . (int) $uid . ' AND p.park_id IN (' . implode(',', array_keys($parks))
                . ') ORDER BY (p.plan_date IS NULL), p.plan_date DESC, p.plan_id DESC LIMIT ' . self::MAX_PLANS));
        }
        $owners = $this->personas(array_map(static fn ($r) => (int) $r['owner_mundane_id'], $rows));
        $out = [];
        foreach ($rows as $r) {
            $mine = (int) $r['owner_mundane_id'] === $uid;
            $out[] = [
                'id' => (int) $r['plan_id'], 'title' => (string) $r['title'], 'plan_date' => $r['plan_date'] === null ? null : (string) $r['plan_date'],
                'park_id' => (int) $r['park_id'], 'park_name' => (int) $r['park_id'] > 0 ? (string) ($this->game()->parkName((int) $r['park_id']) ?? '') : '',
                'shared_with_park' => (int) $r['shared_with_park'] === 1, 'item_count' => (int) $r['item_count'], 'mine' => $mine,
                'owner' => $mine ? '' : (string) ($owners[(int) $r['owner_mundane_id']] ?? ''),
            ];
        }
        return $this->ok(['Plans' => $out]);
    }

    /**
     * One plan with its items and the analysis, as the caller may see it. $opts (headcount, changeover) are passed to the check; the stored plan
     * has no column for them, so the page keeps them on the client.
     *
     * @return array Status, Plan, Items, Analysis | Status 1 not found (also for a plan the caller may not read)
     */
    public function get(int $planId, int $uid, array $opts = []): array
    {
        $row = $this->readable($planId, $uid);
        if ($row === null) {
            return $this->fail('Plan not found.');
        }
        $viewer  = $this->game()->viewer($uid);
        $owner   = (int) $row['owner_mundane_id'] === $uid;
        $canEdit = $owner && empty($viewer['read_only']);
        $items   = $this->itemsFor($planId, $viewer);
        $forCheck = [];
        foreach ($items as $it) {
            $forCheck[] = ['sort' => $it['sort'], 'minutes' => $it['minutes'], 'players' => $it['players'], 'game' => $it['facts']];
        }
        $outItems = [];
        foreach ($items as $it) {
            unset($it['facts']);
            $outItems[] = $it;
        }
        $names = $this->personas([(int) $row['owner_mundane_id']]);
        return $this->ok([
            'Plan' => [
                'id' => (int) $row['plan_id'], 'title' => (string) $row['title'], 'plan_date' => $row['plan_date'] === null ? null : (string) $row['plan_date'],
                'park_id' => (int) $row['park_id'], 'park_name' => (int) $row['park_id'] > 0 ? (string) ($this->game()->parkName((int) $row['park_id']) ?? '') : '',
                'shared_with_park' => (int) $row['shared_with_park'] === 1, 'mine' => $owner, 'can_edit' => $canEdit,
                'owner' => $owner ? '' : (string) ($names[(int) $row['owner_mundane_id']] ?? ''),
            ],
            'Items'    => $outItems,
            'Analysis' => BattleGamePlanCheck::analyze($forCheck, $opts),
        ]);
    }

    /**
     * "Fill it for me": proposals only, nothing is added. A warm-up, the best main game and a filler for $n players, from the suggestions
     * ranking when a park and day are given, else the library's "for N players" order. Games already in the plan are left out.
     *
     * @return array Status, Proposals list<{slot, game{id,title,summary_line,total_min,total_max,tier}}>
     */
    public function fill(int $uid, int $n, int $parkId = 0, ?string $date = null, int $planId = 0): array
    {
        if ($uid <= 0) {
            return $this->denied('Sign in to plan a day.');
        }
        if ($n < 1 || $n > (int) BattleGameCatalog::LIMITS['players_max']) {
            return $this->fail('Enter how many are playing.');
        }
        $viewer = $this->game()->viewer($uid);
        $skip = [];
        if ($planId > 0 && $this->readable($planId, $uid) !== null) {
            foreach ($this->fetchAll('SELECT battlegame_id FROM ' . DB_PREFIX . 'battlegame_plan_item WHERE plan_id = ' . (int) $planId) as $r) {
                $skip[(int) $r['battlegame_id']] = true;
            }
        }
        $rows = [];
        if ($parkId > 0) {
            $day = BattleGamePlay::validDate($date) ?? date('Y-m-d');
            $r = $this->game()->suggest($viewer, BattleGame::normalizeSuggest(['park_id' => $parkId, 'date' => $day, 'n' => $n]));
            if ((int) ($r['Status'] ?? 1) !== 0) {
                return $this->fail((string) ($r['Error'] ?? 'Could not suggest games.'));
            }
            foreach (['great', 'fits'] as $tier) {
                foreach ((array) ($r['Tiers'][$tier] ?? []) as $row) {
                    $rows[] = $row;
                }
            }
        } else {
            $r = $this->game()->search($viewer, ['sort' => 'fit', 'players' => $n], 0, 100);
            if ((int) ($r['Status'] ?? 1) !== 0) {
                return $this->fail((string) ($r['Error'] ?? 'Could not search.'));
            }
            $rows = (array) ($r['Rows'] ?? []);
        }
        $rows = array_values(array_filter($rows, static fn ($x) => !isset($skip[(int) ($x['id'] ?? 0)])));
        return $this->ok(['Proposals' => self::proposals($rows)]);
    }

    /** Pure: the warm-up, then the highest ranked game that is neither warm-up nor filler, then a filler; each game once. */
    public static function proposals(array $rows): array
    {
        $has = static fn (array $r, string $p): bool => in_array($p, (array) ($r['purposes'] ?? []), true);
        $out = [];
        $used = [];
        $take = static function (string $slot, ?array $r) use (&$out, &$used): void {
            if ($r === null) {
                return;
            }
            $used[(int) $r['id']] = true;
            $out[] = ['slot' => $slot, 'game' => [
                'id' => (int) $r['id'], 'title' => (string) ($r['title'] ?? ''), 'summary_line' => (string) ($r['summary_line'] ?? ''),
                'total_min' => $r['total_min'] ?? null, 'total_max' => $r['total_max'] ?? null, 'tier' => (string) ($r['tier'] ?? ''),
            ]];
        };
        $first = static function (array $rows, callable $pred) use (&$used): ?array {
            foreach ($rows as $r) {
                if (!isset($used[(int) ($r['id'] ?? 0)]) && $pred($r)) {
                    return $r;
                }
            }
            return null;
        };
        $take('warm_up', $first($rows, static fn ($r) => $has($r, 'warm_up')));
        $take('main', $first($rows, static fn ($r) => !$has($r, 'warm_up') && !$has($r, 'filler')));
        $take('filler', $first($rows, static fn ($r) => $has($r, 'filler')));
        return $out;
    }

    // -----------------------------------------------------------------------
    // Writes (owner only)
    // -----------------------------------------------------------------------

    /** @return array Status, PlanId */
    public function create(int $uid, string $title, int $parkId, ?string $date, bool $shared): array
    {
        $bad = $this->mayWrite($uid);
        if ($bad !== null) {
            return $bad;
        }
        $clean = $this->cleanFields($uid, $title, $parkId, $date, $shared, []);
        if (isset($clean['Status'])) {
            return $clean;
        }
        // The count and the insert share one transaction behind a lock on the owner's row, so two tabs cannot both slip under the cap.
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save. Try again.');
        }
        if ($this->fetchRow('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . (int) $uid . ' FOR UPDATE') === null) {
            return $this->abort('Could not save. Try again.');
        }
        $mine = $this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame_plan WHERE owner_mundane_id = ' . (int) $uid);
        if ((int) ($mine['n'] ?? 0) >= self::MAX_PLANS) {
            return $this->abort('You have ' . self::MAX_PLANS . ' plans. Delete one first.');
        }
        $now = $this->now();
        if (!$this->exec('INSERT INTO ' . DB_PREFIX . 'battlegame_plan (owner_mundane_id, park_id, plan_date, title, shared_with_park, created_at, updated_at) VALUES ('
            . (int) $uid . ', ' . $clean['park_id'] . ', ' . $this->val($clean['date']) . ', ' . $this->val($clean['title']) . ', ' . ($clean['shared'] ? 1 : 0) . ', ' . $now . ', ' . $now . ')')) {
            return $this->abort('Could not save. Try again.');
        }
        $id = $this->lastInsertId();
        if ($id <= 0) {
            return $this->abort('Could not save. Try again.');
        }
        if (!$this->exec('COMMIT')) {
            return $this->abort('Could not save. Try again.');
        }
        return $this->ok(['PlanId' => $id]);
    }

    /** Change title, park, day or sharing. */
    public function update(int $uid, int $planId, string $title, int $parkId, ?string $date, bool $shared): array
    {
        $row = $this->ownedBy($planId, $uid);
        if (isset($row['Status'])) {
            return $row;
        }
        $clean = $this->cleanFields($uid, $title, $parkId, $date, $shared, $shared ? $this->storedNotes($planId) : []);
        if (isset($clean['Status'])) {
            return $clean;
        }
        $ok = $this->exec('UPDATE ' . DB_PREFIX . 'battlegame_plan SET title = ' . $this->val($clean['title']) . ', park_id = ' . $clean['park_id'] . ', plan_date = ' . $this->val($clean['date'])
            . ', shared_with_park = ' . ($clean['shared'] ? 1 : 0) . ', updated_at = ' . $this->now() . ' WHERE plan_id = ' . (int) $planId);
        return $ok ? $this->ok() : $this->fail('Could not save. Try again.');
    }

    public function delete(int $uid, int $planId): array
    {
        $row = $this->ownedBy($planId, $uid);
        if (isset($row['Status'])) {
            return $row;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not delete. Try again.');
        }
        if (!$this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_plan_item WHERE plan_id = ' . (int) $planId)
            || !$this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_plan WHERE plan_id = ' . (int) $planId)) {
            return $this->abort('Could not delete. Try again.');
        }
        if (!$this->exec('COMMIT')) {
            return $this->abort('Could not delete. Try again.');
        }
        return $this->ok();
    }

    /**
     * Replace the whole ordered list. Each entry {game_id, minutes?, note?}. A game is added only if the owner can view it (one already in the plan may stay).
     *
     * @return array Status | 1 bad request
     */
    public function itemsSave(int $uid, int $planId, array $items): array
    {
        $row = $this->ownedBy($planId, $uid);
        if (isset($row['Status'])) {
            return $row;
        }
        if (count($items) > self::MAX_ITEMS) {
            return $this->fail('A plan holds at most ' . self::MAX_ITEMS . ' games.');
        }
        $existing = [];
        foreach ($this->fetchAll('SELECT battlegame_id FROM ' . DB_PREFIX . 'battlegame_plan_item WHERE plan_id = ' . (int) $planId) as $r) {
            $existing[(int) $r['battlegame_id']] = true;
        }
        $viewer = $this->game()->viewer($uid);
        $clean  = [];
        foreach (array_values($items) as $i => $it) {
            if (!is_array($it)) {
                return $this->fail('Bad request.');
            }
            $gid = (int) ($it['game_id'] ?? 0);
            $min = $it['minutes'] ?? null;
            if ($min === '' || $min === null) {
                $min = null;
            } elseif (!(is_int($min) || (is_string($min) && ctype_digit($min))) || (int) $min < 1 || (int) $min > self::MAX_MINUTES) {
                return $this->fail('Minutes must be between 1 and ' . self::MAX_MINUTES . '.');
            } else {
                $min = (int) $min;
            }
            $note = is_string($it['note'] ?? null) ? trim($it['note']) : '';
            if (mb_strlen($note) > self::MAX_NOTE) {
                return $this->fail('Keep each note under ' . self::MAX_NOTE . ' characters.');
            }
            if ($gid <= 0) {
                return $this->fail('Bad request.');
            }
            $clean[] = ['game_id' => $gid, 'minutes' => $min, 'note' => $note, 'sort' => $i];
        }
        if ((int) $row['shared_with_park'] === 1 && ($p = $this->profanity((string) $row['title'], array_column($clean, 'note'))) !== null) {
            return $this->fail($p);
        }
        $fresh = array_values(array_unique(array_filter(array_map(static fn ($c) => $c['game_id'], $clean), static fn ($g) => !isset($existing[$g]))));
        if ($fresh) {
            $seen = [];
            foreach ($this->fetchAll('SELECT g.battlegame_id FROM ' . DB_PREFIX . 'battlegame g WHERE g.battlegame_id IN (' . implode(',', $fresh) . ') AND ' . $this->game()->visibleWhere($viewer, 'g')) as $r) {
                $seen[(int) $r['battlegame_id']] = true;
            }
            foreach ($fresh as $g) {
                if (!isset($seen[$g])) {
                    return $this->fail('Battle game not found.');
                }
            }
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save. Try again.');
        }
        $ok = $this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_plan_item WHERE plan_id = ' . (int) $planId);
        foreach ($clean as $c) {
            $ok = $ok && $this->exec('INSERT INTO ' . DB_PREFIX . 'battlegame_plan_item (plan_id, sort, battlegame_id, minutes, note) VALUES ('
                . (int) $planId . ', ' . (int) $c['sort'] . ', ' . (int) $c['game_id'] . ', ' . ($c['minutes'] === null ? 'NULL' : (int) $c['minutes']) . ', ' . $this->val($c['note']) . ')');
        }
        $ok = $ok && $this->exec('UPDATE ' . DB_PREFIX . 'battlegame_plan SET updated_at = ' . $this->now() . ' WHERE plan_id = ' . (int) $planId);
        if (!$ok) {
            return $this->abort('Could not save. Try again.');
        }
        if (!$this->exec('COMMIT')) {
            return $this->abort('Could not save. Try again.');
        }
        return $this->ok();
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    private function mayWrite(int $uid): ?array
    {
        if ($uid <= 0) {
            return $this->denied('Sign in to plan a day.');
        }
        if (!empty($this->game()->viewer($uid)['read_only'])) {
            return $this->denied('Your account cannot make plans right now.');
        }
        return null;
    }

    /** The plan row if the caller owns it and may write, else an error envelope (always "not found" for a plan they cannot even read). */
    private function ownedBy(int $planId, int $uid): array
    {
        $bad = $this->mayWrite($uid);
        if ($bad !== null) {
            return $bad;
        }
        $row = $this->readable($planId, $uid);
        if ($row === null) {
            return $this->fail('Plan not found.');
        }
        if ((int) $row['owner_mundane_id'] !== $uid) {
            return $this->denied('Only the plan\'s owner can change it.');
        }
        return $row;
    }

    /** The plan row when the caller may read it (owner, or an officer of its park when it is shared), else null. */
    private function readable(int $planId, int $uid): ?array
    {
        if ($planId <= 0 || $uid <= 0) {
            return null;
        }
        $row = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_plan WHERE plan_id = ' . (int) $planId);
        if ($row === null) {
            return null;
        }
        if ((int) $row['owner_mundane_id'] === $uid) {
            return $row;
        }
        if ((int) $row['shared_with_park'] === 1 && (int) $row['park_id'] > 0 && (new BattleGamePlay())->mayLogAt($uid, (int) $row['park_id'])) {
            return $row;
        }
        return null;
    }

    /** @return array{title: string, park_id: int, date: ?string, shared: bool}|array error envelope */
    private function cleanFields(int $uid, string $title, int $parkId, ?string $date, bool $shared, array $notes): array
    {
        $title = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $title));
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            return $this->fail('Give the plan a name of up to ' . self::MAX_TITLE . ' characters.');
        }
        $day = null;
        if ($date !== null && $date !== '') {
            $day = BattleGamePlay::validDate($date);
            if ($day === null) {
                return $this->fail('Pick a valid date.');
            }
        }
        if ($parkId < 0 || ($parkId > 0 && $this->game()->parkName($parkId) === null)) {
            return $this->fail('Park not found.');
        }
        if ($shared && $parkId <= 0) {
            return $this->fail('Pick a park to share the plan with.');
        }
        if ($shared && !$this->playsAt($uid, $parkId)) {
            return $this->fail('You can only share a plan with a park you play at.');
        }
        if ($shared && ($p = $this->profanity($title, $notes)) !== null) {
            return $this->fail($p);
        }
        return ['title' => $title, 'park_id' => $parkId, 'date' => $day, 'shared' => $shared];
    }

    /** True when the player's home park is $parkId or they may log plays there (park or kingdom officer, admin). Only a shared plan needs it. */
    private function playsAt(int $uid, int $parkId): bool
    {
        return (int) ($this->game()->viewer($uid)['park_id'] ?? 0) === $parkId || (new BattleGamePlay())->mayLogAt($uid, $parkId);
    }

    /** The profanity message for the text a park's officers would read (title and every item note), or null. Same filter as a game's title. */
    private function profanity(string $title, array $notes): ?string
    {
        $e = BattleGame::profanityErrors(['core' => ['title' => $title, 'summary' => implode("\n", $notes)]]);
        return $e ? (string) reset($e) : null;
    }

    /** @return list<string> the notes stored on a plan's items */
    private function storedNotes(int $planId): array
    {
        return array_values(array_filter(array_map(static fn ($r) => (string) $r['note'], $this->fetchAll('SELECT note FROM ' . DB_PREFIX . 'battlegame_plan_item WHERE plan_id = ' . (int) $planId)), static fn ($n) => $n !== ''));
    }

    /**
     * The plan's items in order, each with what the reader may know: a game they cannot see has no id and no title.
     *
     * @return list<array>
     */
    private function itemsFor(int $planId, array $viewer): array
    {
        $rows = $this->fetchAll('SELECT * FROM ' . DB_PREFIX . 'battlegame_plan_item WHERE plan_id = ' . (int) $planId . ' ORDER BY sort, plan_item_id');
        if (!$rows) {
            return [];
        }
        $ids = array_values(array_unique(array_map(static fn ($r) => (int) $r['battlegame_id'], $rows)));
        $in  = implode(',', $ids);
        $games = [];
        foreach ($this->fetchAll('SELECT g.battlegame_id, g.title, g.intensity, g.newcomer_ok, g.duration_min, g.duration_max, g.setup_minutes, g.briefing_minutes, g.reeves_min, g.total_min, g.total_max FROM ' . DB_PREFIX
            . 'battlegame g WHERE g.battlegame_id IN (' . $in . ') AND ' . $this->game()->visibleWhere($viewer, 'g')) as $r) {
            $games[(int) $r['battlegame_id']] = $r;
        }
        $vis = $games ? implode(',', array_keys($games)) : '0';
        $props = $modes = $objs = [];
        foreach ($this->fetchAll('SELECT battlegame_id, kind, label FROM ' . DB_PREFIX . 'battlegame_prop WHERE battlegame_id IN (' . $vis . ') ORDER BY sort, prop_id') as $r) {
            $props[(int) $r['battlegame_id']][] = ['kind' => (string) $r['kind'], 'label' => (string) $r['label']];
        }
        foreach ($this->fetchAll('SELECT battlegame_id, mode FROM ' . DB_PREFIX . 'battlegame_mode WHERE battlegame_id IN (' . $vis . ')') as $r) {
            $modes[(int) $r['battlegame_id']][] = (string) $r['mode'];
        }
        foreach ($this->fetchAll('SELECT battlegame_id, type FROM ' . DB_PREFIX . 'battlegame_objective WHERE battlegame_id IN (' . $vis . ') AND role = \'win\'') as $r) {
            $objs[(int) $r['battlegame_id']][] = (string) $r['type'];
        }
        $out = [];
        foreach ($rows as $i => $r) {
            $gid = (int) $r['battlegame_id'];
            $g   = $games[$gid] ?? null;
            $minutes = $r['minutes'] === null ? null : (int) $r['minutes'];
            $facts = $g === null ? null : [
                'title' => (string) $g['title'], 'duration_min' => $g['duration_min'] === null ? null : (int) $g['duration_min'],
                'duration_max' => $g['duration_max'] === null ? null : (int) $g['duration_max'], 'briefing_minutes' => $g['briefing_minutes'] === null ? null : (int) $g['briefing_minutes'],
                'reeves_min' => $g['reeves_min'] === null ? null : (int) $g['reeves_min'], 'setup_minutes' => $g['setup_minutes'] === null ? null : (int) $g['setup_minutes'],
                'intensity' => $g['intensity'] === null ? null : (int) $g['intensity'], 'newcomer_ok' => $g['newcomer_ok'] === null ? null : (int) $g['newcomer_ok'],
                'modes' => $modes[$gid] ?? [], 'objective_types' => $objs[$gid] ?? [], 'props' => $props[$gid] ?? [],
            ];
            $out[] = [
                'id' => (int) $r['plan_item_id'], 'sort' => $i, 'game_id' => $g === null ? null : $gid, 'hidden' => $g === null,
                'title' => $g === null ? 'A game you cannot see' : (string) $g['title'],
                'minutes' => $minutes, 'default_minutes' => $facts === null ? null : BattleGamePlanCheck::minutesOf(['game' => $facts]),
                'default_minutes_max' => $facts === null ? null : BattleGamePlanCheck::minutesRange(['game' => $facts])[1],
                'reeves_min' => $facts === null ? null : $facts['reeves_min'],
                'note' => (string) $r['note'],
                'players' => $g === null ? null : ['min' => $g['total_min'] === null ? null : (int) $g['total_min'], 'max' => $g['total_max'] === null ? null : (int) $g['total_max']],
                'facts' => $facts,
            ];
        }
        return $out;
    }

    private function personas(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        $out = [];
        if ($ids) {
            foreach ($this->fetchAll('SELECT mundane_id, persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id IN (' . implode(',', $ids) . ')') as $r) {
                $out[(int) $r['mundane_id']] = (string) $r['persona'];
            }
        }
        return $out;
    }

    private function now(): string
    {
        return '\'' . date('Y-m-d H:i:s') . '\'';
    }

    private function val($s): string
    {
        return $s === null ? 'NULL' : '\'' . str_replace(["'", '\\'], ["''", '\\\\'], (string) $s) . '\'';
    }
}
