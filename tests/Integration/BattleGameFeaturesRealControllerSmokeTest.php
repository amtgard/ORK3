<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'controller/controller.BattleGameAjax.php';
require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'controller/controller.BattleGameXAjax.php';

/**
 * Real-constructor smoke test (final pass). The other suites build controllers with newInstanceWithoutConstructor() and wire the
 * models by hand, so a constructor or wiring bug (Controller_BattleGameXAjax never loaded Model_BattleGameX) passed every test and
 * fataled on a real server. This class runs every public page route and every Ajax action of all four battle game controllers in a
 * child php process through tests/Support/bgl_controller_driver.php, which dispatches exactly as orkui/index.php does (real
 * constructor, real action, real `$C->view()` for pages), for five viewer types (signed out, normal player, owner, officer, admin)
 * with every creative addition on and with BGL_CA_OFF=1.
 *
 * It asserts: exit code 0, no fatal, no uncaught throwable, no PHP warning or notice raised after boot, a JSON envelope with a sane
 * status for Ajax, a sane HTTP status and no diagnostic text in the body for pages. It also asserts that across the pages every
 * BattleGame*.tpl was rendered with real controller data, and that the attendance page's battle game panel renders without warnings.
 * Adding a route or an action without a smoke argument here fails the "covered" tests on purpose.
 */
final class BattleGameFeaturesRealControllerSmokeTest extends TestCase
{
    use BattleGameFieldFixture;

    private const CSRF = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    /** Warnings that exist without any battle game code (message regex). */
    private const BASELINE = ['/Allocation of JIT memory failed/'];

    /** @var array<string, int> */
    private array $o;
    /** @var array<string, mixed> */
    private array $ids = [];
    /** @var array<int, string> uid => the token of a real ork_session row (review I-B) */
    private array $tokens = [];
    /** @var list<string> every token this test inserted, for tearDown */
    private array $madeTokens = [];

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        try {
            $this->ids = $this->makeData();
            // The kingdom officer is no sweep viewer; the org-owned tests sign them in by hand.
            foreach (array_merge($this->viewers(), ['kingOfficer' => $this->o['kingOfficer']]) as $uid) {
                if ($uid > 0) {
                    $this->tokens[$uid] = $this->makeSession($uid, 3600);
                }
            }
        } catch (Throwable $e) {
            $this->tearDown();   // PHPUnit does not call tearDown() when setUp() throws: do not leak the org rows
            throw $e;
        }
    }

    /** A real ork_session row (what Login writes): the token the base Controller validates on every request. Times come from the database clock. */
    private function makeSession(int $uid, int $secondsToExpiry): string
    {
        $token = md5('bgltest' . $uid . $secondsToExpiry . microtime(true) . random_int(0, PHP_INT_MAX));
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "session (mundane_id, token, created, last_seen, expires, user_agent, ip) VALUES ($uid, '$token', NOW(), NOW(), NOW() + INTERVAL $secondsToExpiry SECOND, 'BGLTEST', '127.0.0.1')");
        $this->madeTokens[] = $token;
        return $token;
    }

    protected function tearDown(): void
    {
        $p = DB_PREFIX;
        if ($this->madeTokens) {
            $this->pdo->exec("DELETE FROM {$p}session WHERE token IN ('" . implode("','", $this->madeTokens) . "')");
            $this->madeTokens = [];
        }
        $owners = implode(',', array_map('intval', array_filter($this->fx['mundane'])));
        if ($owners !== '') {
            $this->pdo->exec("DELETE i FROM {$p}battlegame_plan_item i JOIN {$p}battlegame_plan pl ON pl.plan_id = i.plan_id WHERE pl.owner_mundane_id IN ($owners)");
            $this->pdo->exec("DELETE FROM {$p}battlegame_plan WHERE owner_mundane_id IN ($owners)");
            $this->pdo->exec("DELETE i FROM {$p}battlegame_collection_item i JOIN {$p}battlegame_collection c ON c.collection_id = i.collection_id WHERE c.owner_mundane_id IN ($owners)");
            $this->pdo->exec("DELETE FROM {$p}battlegame_collection WHERE owner_mundane_id IN ($owners)");
            $this->pdo->exec("DELETE f FROM {$p}battlegame_play_feedback f JOIN {$p}battlegame_play pl ON pl.play_id = f.play_id WHERE pl.logged_by IN ($owners)");
            // Feedback rows made through the actions (note 'BGLTEST ...') whose play the destructive wave already undid, plus any older orphan.
            $this->pdo->exec("DELETE FROM {$p}battlegame_play_feedback WHERE note LIKE 'BGLTEST%' OR play_id NOT IN (SELECT play_id FROM {$p}battlegame_play)");
            $this->pdo->exec("DELETE FROM {$p}battlegame_play WHERE logged_by IN ($owners)");
            $this->pdo->exec("DELETE FROM {$p}battlegame_park_kit WHERE updated_by IN ($owners)");
            $this->pdo->exec("DELETE FROM {$p}battlegame_pitch WHERE updated_by IN ($owners)");
            $this->pdo->exec("DELETE FROM {$p}battlegame_layout WHERE battlegame_id IN (SELECT battlegame_id FROM {$p}battlegame WHERE owner_mundane_id IN ($owners))");
        }
        if ($this->fx['park']) {
            $this->pdo->exec("DELETE FROM {$p}battlegame_park_kit WHERE park_id IN (" . implode(',', array_map('intval', $this->fx['park'])) . ')');
        }
        $this->tearDownBattleGameFieldFixture();
    }

    // -----------------------------------------------------------------------
    // Fixture data every route and action can be pointed at
    // -----------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function makeData(): array
    {
        $owner = $this->o['owner'];
        $p = DB_PREFIX;
        $now = date('Y-m-d H:i:s');
        $d = [];
        $d['slug'] = 'bgltestslug00001';
        $d['game'] = $this->completeGame($owner, [], ['visibility' => 'public', 'share_slug' => $d['slug']]);
        $d['other'] = $this->completeGame($owner, [], ['visibility' => 'public']);
        $d['private'] = $this->completeGame($owner, [], ['visibility' => 'private']);
        // Phase 11: games kept by the park and by the kingdom, authored by $owner (who keeps neither).
        $d['parkGame'] = $this->completeOrgGame('park', $this->o['A'], $owner, ['title' => 'BGLTEST smoke park game'], ['visibility' => 'private']);
        $d['kingdomGame'] = $this->completeOrgGame('kingdom', $this->o['K'], $owner, ['title' => 'BGLTEST smoke kingdom game'], ['visibility' => 'private']);
        $d['field'] = $this->fieldRowInsert($owner, ['visibility' => 'public']);
        $d['fieldSlug'] = 'bgltestfield0001';
        $this->pdo->exec("UPDATE {$p}battlegame_field SET share_slug = '{$d['fieldSlug']}' WHERE field_id = " . (int) $d['field']);
        $lay = (new BattleGameLayout())->create($d['game'], $owner, 'BGLTEST layout', 'site', null, ['w' => 12, 'h' => 8], null);
        $d['layout'] = (int) ($lay['Id'] ?? 0);
        (new BattleGameLayout())->create($d['game'], $owner, 'BGLTEST layout two', 'site', null, ['w' => 10, 'h' => 6], null);
        $this->assertGreaterThan(0, $d['layout'], 'fixture layout');
        $this->pdo->exec("INSERT INTO {$p}battlegame_pitch (battlegame_id, pitch_md, teach_md, updated_by, updated_at) VALUES ({$d['game']}, 'BGLTEST pitch', 'BGLTEST teach', $owner, '$now')");
        $this->pdo->exec("INSERT INTO {$p}battlegame_plan (owner_mundane_id, park_id, plan_date, title, shared_with_park, created_at, updated_at) VALUES ($owner, {$this->o['A']}, '2027-03-06', 'BGLTEST plan', 1, '$now', '$now')");
        $d['plan'] = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO {$p}battlegame_plan_item (plan_id, battlegame_id, sort, minutes, note) VALUES ({$d['plan']}, {$d['game']}, 1, 20, 'note')");
        $d['collectionSlug'] = 'bgltestcollect01';
        $this->pdo->exec("INSERT INTO {$p}battlegame_collection (owner_mundane_id, title, description, visibility, scope_park_id, scope_kingdom_id, share_slug, status, created_at, updated_at) VALUES ($owner, 'BGLTEST collection', 'd', 'public', 0, 0, '{$d['collectionSlug']}', 'active', '$now', '$now')");
        $d['collection'] = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO {$p}battlegame_collection_item (collection_id, battlegame_id, sort, note) VALUES ({$d['collection']}, {$d['game']}, 1, 'note')");
        $this->pdo->exec("INSERT INTO {$p}battlegame_park_kit (park_id, kind, label, quantity, note, updated_by, updated_at) VALUES ({$this->o['A']}, 'cones', 'BGLTEST cones', 8, 'n', $owner, '$now')");
        $this->pdo->exec("INSERT INTO {$p}battlegame_play (battlegame_id, park_id, played_on, player_count, layout_id, logged_by, created_at) VALUES ({$d['game']}, {$this->o['A']}, '" . date('Y-m-d') . "', 12, NULL, $owner, '$now')");
        $d['play'] = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO {$p}battlegame_play_feedback (play_id, verdict, balanced, minutes, note, created_at, updated_at) VALUES ({$d['play']}, 'worked', 'yes', 20, 'BGLTEST note', '$now', '$now')");
        return $d;
    }

    /** @return array<string, int> label => uid */
    private function viewers(): array
    {
        return ['signed out' => 0, 'player' => $this->o['aMate'], 'owner' => $this->o['owner'], 'officer' => $this->o['parkOfficer'], 'admin' => $this->o['admin'], 'outsider' => $this->o['outsider']];
    }

    // -----------------------------------------------------------------------
    // The child-process runner
    // -----------------------------------------------------------------------

    /**
     * Run the cases, up to four child processes at a time. A case is {label, route, uid, post?, get?, view?, header?}.
     *
     * @param list<array<string, mixed>> $cases
     * @return list<array<string, mixed>> one result per case: the driver's JSON plus exit, stderr, label
     */
    private function runCases(array $cases, bool $off, array $extraEnv = []): array
    {
        $driver = ORK3_ROOT . '/tests/Support/bgl_controller_driver.php';
        $env = array_merge(getenv(), ['ENVIRONMENT' => 'TEST', 'BGL_CA_OFF' => $off ? '1' : '0', 'BGL_LIB_OFF' => '0'], $extraEnv);
        $results = [];
        $running = [];
        $i = 0;
        $n = count($cases);
        while ($i < $n || $running) {
            while ($i < $n && count($running) < 4) {
                $c = $cases[$i];
                $in = ['route' => $c['route'], 'uid' => $c['uid'], 'csrf' => $c['uid'] > 0 ? self::CSRF : '', 'header' => $c['header'] ?? ($c['uid'] > 0 ? self::CSRF : null),
                    'post' => $c['post'] ?? [], 'get' => $c['get'] ?? [], 'view' => $c['view'] ?? false,
                    // A signed-in viewer carries the token of a real ork_session row, as a browser does (review I-B); a case can override it.
                    'session' => $c['session'] ?? ($c['uid'] > 0 ? ['token' => $this->tokens[$c['uid']] ?? '', 'user_name' => 'BGLTEST persona'] : [])];
                $proc = proc_open([PHP_BINARY, '-d', 'display_errors=0', $driver], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ORK3_ROOT, $env);
                fwrite($pipes[0], (string) json_encode($in));
                fclose($pipes[0]);
                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);
                $running[$i] = ['proc' => $proc, 'pipes' => $pipes, 'out' => '', 'err' => '', 'label' => $c['label']];
                $i++;
            }
            foreach ($running as $k => &$r) {
                $r['out'] .= (string) stream_get_contents($r['pipes'][1]);
                $r['err'] .= (string) stream_get_contents($r['pipes'][2]);
                $st = proc_get_status($r['proc']);
                if (!$st['running']) {
                    $r['out'] .= (string) stream_get_contents($r['pipes'][1]);
                    $r['err'] .= (string) stream_get_contents($r['pipes'][2]);
                    fclose($r['pipes'][1]);
                    fclose($r['pipes'][2]);
                    $exit = $st['exitcode'];
                    $code = proc_close($r['proc']);
                    $exit = $exit >= 0 ? $exit : $code;
                    $parts = explode('@@BGLSMOKE@@', $r['out']);
                    $res = count($parts) > 1 ? json_decode(trim((string) end($parts)), true) : null;
                    $results[$k] = (is_array($res) ? $res : ['unreadable' => true, 'out' => substr($r['out'], 0, 600)]) + ['exit' => $exit, 'stderr' => $r['err'], 'label' => $r['label']];
                    unset($running[$k]);
                }
            }
            unset($r);
            if ($running) {
                usleep(15000);
            }
        }
        ksort($results);
        // BGL_SMOKE_DUMP=/path writes one line per request (label, http, ajax status or template, body length) for eyeballing coverage.
        if (($dump = getenv('BGL_SMOKE_DUMP')) !== false && $dump !== '') {
            foreach ($results as $r) {
                $j = json_decode((string) ($r['body'] ?? ''), true);
                file_put_contents($dump, ($off ? 'OFF ' : 'ON  ') . ($r['label'] ?? '') . ' | http ' . ($r['http'] ?? '?') . ' | ' . (is_array($j) ? 'status ' . ($j['status'] ?? '?') . ' ' . ($j['error'] ?? '') : (string) ($r['template'] ?? '')) . ' | ' . ($r['body_len'] ?? 0) . "\n", FILE_APPEND);
            }
        }
        return array_values($results);
    }

    /** What is wrong with one result, or '' when it is sane. $kind is 'ajax' or 'page'. */
    private function problems(array $r, string $kind): string
    {
        $bad = [];
        if (!empty($r['unreadable'])) {
            return 'no result line: ' . ($r['out'] ?? '') . ' stderr=' . substr((string) $r['stderr'], 0, 400);
        }
        if ($r['exit'] !== 0) {
            $bad[] = 'exit ' . $r['exit'];
        }
        if (!empty($r['fatal'])) {
            $bad[] = 'fatal: ' . json_encode($r['fatal']);
        }
        if (!empty($r['exception'])) {
            $bad[] = 'exception: ' . json_encode($r['exception']);
        }
        if (preg_match('/(Fatal error|Uncaught|Parse error|Stack trace)/', (string) $r['stderr'] . (string) $r['body'], $m)) {
            $bad[] = 'diagnostic text: ' . $m[1];
        }
        foreach ($r['warnings'] as $w) {
            foreach (self::BASELINE as $re) {
                if (preg_match($re, (string) $w['message'])) {
                    continue 2;
                }
            }
            $bad[] = 'warning: ' . $w['message'] . ' @ ' . basename((string) $w['file']) . ':' . $w['line'] . ($w['bgl'] ? ' (via ' . $w['bgl'] . ')' : '');
        }
        if ($kind === 'ajax') {
            $j = json_decode((string) $r['body'], true);
            if (!is_array($j) || !isset($j['status']) || !in_array($j['status'], [0, 1, 3, 5], true)) {
                $bad[] = 'not a sane envelope: ' . substr((string) $r['body'], 0, 200);
            } elseif ($j['status'] !== 0 && !is_string($j['error'] ?? null)) {
                $bad[] = 'failure without an error text';
            }
        } else {
            if (!in_array($r['http'], [200, 302, 404], true)) {
                $bad[] = 'http ' . $r['http'];
            }
            if (preg_match('/(<b>)?(Warning|Notice|Deprecated)(<\/b>)?:\s/', (string) $r['body'], $m)) {
                $bad[] = 'diagnostic in the page: ' . $m[0];
            }
        }
        return $bad ? $r['label'] . ': ' . implode('; ', $bad) : '';
    }

    /** @param list<array<string, mixed>> $results */
    private function assertAllSane(array $results, string $kind): void
    {
        $bad = array_values(array_filter(array_map(fn ($r) => $this->problems($r, $kind), $results)));
        $this->assertSame([], array_slice($bad, 0, 25), count($bad) . ' of ' . count($results) . ' requests were not sane');
    }

    // -----------------------------------------------------------------------
    // Route and action tables
    // -----------------------------------------------------------------------

    /** Public page methods of a controller class, minus the constructor. */
    private function publicMethods(string $class): array
    {
        $out = [];
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->class === $class && !$m->isConstructor() && !$m->isStatic()) {
                $out[] = $m->getName();
            }
        }
        return $out;
    }

    /** @return array<string, string> "Controller/method" => the argument that points it at fixture data ('' for none) */
    private function pageArgs(): array
    {
        $i = $this->ids;
        return [
            'BattleGame/index' => '', 'BattleGame/create' => '', 'BattleGame/create/full' => '', 'BattleGame/edit' => (string) $i['game'], 'BattleGame/game' => (string) $i['game'],
            'BattleGame/s' => $i['slug'], 'BattleGame/fields' => '', 'BattleGame/field' => (string) $i['field'], 'BattleGame/f' => $i['fieldSlug'],
            'BattleGame/fieldedit' => (string) $i['field'], 'BattleGame/layout' => (string) $i['layout'], 'BattleGame/fit' => (string) $i['game'],
            'BattleGameX/card' => (string) $i['game'], 'BattleGameX/run' => (string) $i['game'], 'BattleGameX/plans' => '', 'BattleGameX/plan' => (string) $i['plan'],
            'BattleGameX/collections' => '', 'BattleGameX/collection' => (string) $i['collection'], 'BattleGameX/c' => $i['collectionSlug'],
            'BattleGameX/kit' => (string) $this->o['A'], 'BattleGameX/export' => $i['game'] . '/md',
        ];
    }

    /** @return list<array<string, mixed>> */
    private function pageCases(): array
    {
        $args = $this->pageArgs();
        $found = [];
        foreach (['BattleGame' => Controller_BattleGame::class, 'BattleGameX' => Controller_BattleGameX::class] as $ctl => $class) {
            foreach ($this->publicMethods($class) as $m) {
                $found[] = "$ctl/$m";
            }
        }
        $this->assertSame([], array_values(array_diff($found, array_keys($args))), 'a page route has no smoke argument: add it to pageArgs()');
        $this->assertSame([], array_values(array_diff(array_keys($args), $found, ['BattleGame/create/full'])), 'pageArgs() names a route that no longer exists');
        $cases = [];
        foreach ($this->viewers() as $vl => $uid) {
            foreach ($args as $route => $arg) {
                $r = $route . ($arg === '' ? '' : '/' . $arg);
                $cases[] = ['label' => "$vl GET $r", 'route' => $r, 'uid' => $uid, 'view' => true];
            }
        }
        // Missing and foreign data: the not-found renders; and GET parameters the templates read.
        foreach ([0, $this->o['owner']] as $uid) {
            foreach ($args as $route => $arg) {
                if ($arg === '') {
                    continue;
                }
                $r = $route . '/' . (ctype_digit(explode('/', $arg)[0]) ? '999999999' : 'zzzzzzzzzzzzzzzz') . (str_contains($arg, '/') ? '/' . explode('/', $arg, 2)[1] : '');
                $cases[] = ['label' => "uid $uid GET missing $r", 'route' => $r, 'uid' => $uid, 'view' => true];
            }
        }
        $g = (string) $this->ids['game'];
        foreach ([$this->o['owner'], $this->o['aMate'], 0] as $uid) {
            foreach ([
                ['BattleGame/index', ['q' => 'a', 'scope' => 'mine', 'players' => '12', 'sort' => 'fit', 'page' => '2', 'modes' => ['ditch']]],
                ['BattleGame/index', ['scope' => 'saved', 'tag' => 'x', 'per_page' => '500']],
                ['BattleGame/fields', ['q' => 'a', 'scope' => 'mine']],
                ['BattleGameX/card/' . $g, ['mode' => 'two_team', 'layout' => (string) $this->ids['layout'], 's' => $this->ids['slug']]],
                ['BattleGameX/card/' . $g, ['mode' => 'nonsense', 'layout' => 'x']],
                ['BattleGameX/run/' . $g, ['mode' => 'two_team', 's' => $this->ids['slug']]],
                ['BattleGameX/run/' . $g, ['mode' => ['x']]],
                ['BattleGameX/collections', ['tab' => 'saved', 'offset' => '5']],
                ['BattleGameX/plans', ['park' => (string) $this->o['A']]],
                ['BattleGameX/export/' . $g . '/json', []], ['BattleGameX/export/' . $g . '/easygard', []], ['BattleGameX/export/s/' . $this->ids['slug'] . '/md', []],
                ['BattleGame/fit/' . $g, ['field' => (string) $this->ids['field'], 'layout' => (string) $this->ids['layout']]],
                // Sub-routes: the park and kingdom library tabs, a new field, a field at a version, and the Reports-tab links.
                ['BattleGame/index/Park/' . $this->o['A'], []], ['BattleGame/index/Kingdom/' . $this->o['K'], []],
                ['BattleGame/fieldedit/new', []], ['BattleGame/field/' . $this->ids['field'], ['version' => '1']],
                ['BattleGame/fields', ['scope' => 'all', 'park_id' => (string) $this->o['A']]],
                ['BattleGame/fields', ['scope' => 'kingdom', 'scope_kingdom_id' => (string) $this->o['K']]],
            ] as [$r, $get]) {
                $cases[] = ['label' => "uid $uid GET $r ?" . http_build_query($get), 'route' => $r, 'uid' => $uid, 'get' => $get, 'view' => true];
            }
        }
        // The attendance page and its battle game panel, and the park profile whose template carries a battle game link.
        foreach ($this->viewers() as $vl => $uid) {
            $cases[] = ['label' => "$vl GET Attendance/park/{$this->o['A']}", 'route' => 'Attendance/park/' . $this->o['A'], 'uid' => $uid, 'view' => true];
            $cases[] = ['label' => "$vl GET Park/profile/{$this->o['A']}", 'route' => 'Park/profile/' . $this->o['A'], 'uid' => $uid, 'view' => true];
            $cases[] = ['label' => "$vl GET Kingdom/profile/{$this->o['K']}", 'route' => 'Kingdom/profile/' . $this->o['K'], 'uid' => $uid, 'view' => true];
        }
        return $cases;
    }

    /** Destructive actions run in a second wave, so the first wave sees the fixture whole. */
    private const DESTRUCTIVE = ['delete', 'remove', 'release', 'unshare', 'field_delete', 'plan_delete', 'collection_delete', 'collection_remove',
        'layout_delete', 'field_transfer', 'play_undo', 'restore', 'field_clone', 'transfer'];

    /** @return array<string, array<string, mixed>> action => post (viewer independent) */
    private function postFor(string $controller, string $action, int $uid): array
    {
        $i = $this->ids;
        $doc = json_encode(['core' => ['title' => 'BGLTEST smoke', 'summary' => 'x', 'players_min' => 6, 'team_structure' => 'two_team']]);
        $post = [
            'id' => $i['game'], 'game_id' => $i['game'], 'play_id' => $i['play'], 'park_id' => $this->o['A'], 'layout_id' => $i['layout'],
            'field_id' => $i['field'], 'version' => 1, 'rev' => 1, 'slug' => $i['slug'], 'q' => 'x', 'scope' => 'all', 'visibility' => 'public',
            'mode' => 'on', 'md' => '**hi**', 'reason' => 'BGLTEST reason', 'subject' => 'game', 'prefix' => 'ar', 'from' => '2027-01-01', 'to' => '2027-12-31',
            'date' => date('Y-m-d'), 'count' => 6, 'n' => 6, 'title' => 'BGLTEST t', 'description' => 'd', 'plan_date' => '2027-03-06', 'name' => 'BGLTEST n',
            'kind' => 'site', 'owner_type' => 'player', 'owner_id' => $uid, 'note' => 'BGLTEST n', 'pitch_md' => 'p', 'teach_md' => 't', 'verdict' => 'worked',
            'balanced' => 'yes', 'minutes' => '20', 'tab' => 'mine', 'ack' => '1', 'rule' => 'x', 'game' => $doc, 'page' => 1,
            'grid' => json_encode(['w' => 10, 'h' => 10]), 'meta' => json_encode($this->fieldMeta('BGLTEST smoke field')), 'doc' => $this->mapRaw(),
            'transform' => json_encode(['rot' => 0, 'mirror' => false, 'dx' => 0, 'dy' => 0]), 'tray' => '[]', 'acks' => '[]', 'ids' => '[]',
            'items' => json_encode([['game_id' => $i['game'], 'minutes' => 20, 'note' => 'n']]), 'filters' => json_encode(['players' => 12]), 'offset' => 0,
            'shared_with_park' => 1, 'plan_id' => $i['plan'], 'park' => $this->o['A'],
        ];
        if (str_starts_with($action, 'field_') && !in_array($action, ['field_list', 'field_create', 'field_owners'], true)) {
            $post['id'] = $i['field'];
        }
        if (str_starts_with($action, 'layout_') && !in_array($action, ['layout_list', 'layout_create', 'layout_adopt', 'layout_reorder'], true)) {
            $post['id'] = $i['layout'];
        }
        if (str_starts_with($action, 'plan_')) {
            $post['id'] = $i['plan'];
        }
        if (str_starts_with($action, 'collection_')) {
            $post['id'] = $i['collection'];
        }
        if ($action === 'random') {
            $post['mode'] = 'library';
        }
        if ($action === 'kit_save') {
            $post['items'] = json_encode([['kind' => 'cones', 'label' => 'BGLTEST cones', 'quantity' => 4, 'note' => 'n']]);
        }
        if ($action === 'collection_items_save') {
            $post['items'] = json_encode([['game_id' => $i['game'], 'note' => 'n']]);
        }
        if ($action === 'field_rules') {
            $post['rules'] = '[]';
        }
        return $post;
    }

    /** @return list<array<string, mixed>> */
    private function ajaxCases(bool $destructive): array
    {
        $actions = [];
        foreach ($this->publicMethods(Controller_BattleGameAjax::class) as $a) {
            $actions[] = ['BattleGameAjax', $a];
        }
        foreach (array_keys(Controller_BattleGameXAjax::ACTIONS) as $a) {
            $actions[] = ['BattleGameXAjax', $a];
        }
        $cases = [];
        $order = $destructive ? ['signed out' => 0, 'player' => $this->o['aMate'], 'outsider' => $this->o['outsider'], 'officer' => $this->o['parkOfficer'], 'admin' => $this->o['admin'], 'owner' => $this->o['owner']] : $this->viewers();
        foreach ($order as $vl => $uid) {
            foreach ($actions as [$ctl, $a]) {
                if (in_array($a, self::DESTRUCTIVE, true) !== $destructive) {
                    continue;
                }
                $cases[] = ['label' => "$vl $ctl/$a", 'route' => "$ctl/$a", 'uid' => $uid, 'post' => $this->postFor($ctl, $a, $uid)];
            }
        }
        if (!$destructive) {
            foreach ($actions as [$ctl, $a]) {
                if (in_array($a, self::DESTRUCTIVE, true)) {
                    continue;
                }
                $uid = $this->o['owner'];
                $post = $this->postFor($ctl, $a, $uid);
                $cases[] = ['label' => "owner $ctl/$a with no parameters", 'route' => "$ctl/$a", 'uid' => $uid, 'post' => ['x' => '1']];
                $cases[] = ['label' => "owner $ctl/$a without the token", 'route' => "$ctl/$a", 'uid' => $uid, 'post' => $post, 'header' => ''];
                // Hostile shapes: every value an array, then every value a very long string.
                $cases[] = ['label' => "owner $ctl/$a with array values", 'route' => "$ctl/$a", 'uid' => $uid, 'post' => array_map(static fn ($v) => [$v, ['x' => 1]], $post)];
                $cases[] = ['label' => "owner $ctl/$a with long strings", 'route' => "$ctl/$a", 'uid' => $uid, 'post' => array_map(static fn ($v) => is_string($v) ? str_repeat('é', 60000) : $v, $post)];
            }
        }
        return $cases;
    }

    /** The action tables are complete: every Ajax action of BattleGameXAjax is a public method, and the controllers' own list agrees. */
    public function testEveryCreativeActionIsAPublicMethod(): void
    {
        $methods = $this->publicMethods(Controller_BattleGameXAjax::class);
        $this->assertSame([], array_values(array_diff(array_keys(Controller_BattleGameXAjax::ACTIONS), $methods)), 'an ACTIONS entry has no method');
        $this->assertSame([], array_values(array_diff($methods, array_keys(Controller_BattleGameXAjax::ACTIONS))), 'a public method is not in ACTIONS (it would answer Not available.)');
    }

    // -----------------------------------------------------------------------
    // The smoke runs
    // -----------------------------------------------------------------------

    public function testEveryAjaxActionOfEveryControllerIsSaneForEveryViewerWithTheAdditionsOn(): void
    {
        $results = array_merge($this->runCases($this->ajaxCases(false), false), $this->runCases($this->ajaxCases(true), false));
        $this->assertGreaterThan(400, count($results));
        $this->assertAllSane($results, 'ajax');
        // The point of the class: the creative endpoint really answers, with every addition on.
        $ok = 0;
        foreach ($results as $r) {
            if (str_starts_with($r['label'], 'owner BattleGameXAjax/') && !str_contains($r['label'], 'with') && !str_contains($r['label'], 'without')) {
                $j = json_decode((string) $r['body'], true);
                $this->assertNotSame('Not available.', $j['error'] ?? null, $r['label']);
                $ok += ($j['status'] ?? 1) === 0 ? 1 : 0;
            }
        }
        $this->assertGreaterThan(10, $ok, 'the owner reaches a success on the creative endpoint');
    }

    public function testEveryAjaxActionIsSaneWithEveryAdditionOffAndTheCreativeOnesAreNotAvailable(): void
    {
        $results = array_merge($this->runCases($this->ajaxCases(false), true), $this->runCases($this->ajaxCases(true), true));
        $this->assertAllSane($results, 'ajax');
        foreach ($results as $r) {
            if (preg_match('/^(owner|admin|signed out) BattleGameXAjax\/\w+$/', $r['label'])) {
                $this->assertSame(['status' => 1, 'error' => 'Not available.'], json_decode((string) $r['body'], true), $r['label']);
            }
        }
    }

    public function testEveryPageRouteIsSaneForEveryViewerAndEveryBattleGameTemplateRenders(): void
    {
        $results = $this->runCases($this->pageCases(), false);
        $this->assertAllSane($results, 'page');
        $rendered = [];
        foreach ($results as $r) {
            if (!empty($r['template'])) {
                $rendered[$r['template']] = true;
            }
        }
        $all = array_map('basename', array_merge(glob(DIR_UI . 'template/default/BattleGame_*.tpl') ?: [], glob(DIR_UI . 'template/default/BattleGameX_*.tpl') ?: []));
        $all = array_diff($all, ['BattleGame_shell.tpl']);   // the header and navigation the others include, never a page itself
        $this->assertSame([], array_values(array_diff($all, array_keys($rendered))), 'every BattleGame*.tpl is rendered with real controller data');
        // A page that is not the not-found page carries real content for the owner.
        foreach ($results as $r) {
            if (preg_match('#^owner GET BattleGameX/(card|run|plan|kit|collection)/#', $r['label'])) {
                $this->assertGreaterThan(2000, $r['body_len'], $r['label']);
                $this->assertStringNotContainsString('Not found.', (string) $r['body'], $r['label']);
            }
        }
    }

    public function testTheAttendancePageBattleGamePanelRendersWithoutWarnings(): void
    {
        $cases = [];
        foreach ($this->viewers() as $vl => $uid) {
            $cases[] = ['label' => "$vl Attendance/park", 'route' => 'Attendance/park/' . $this->o['A'], 'uid' => $uid, 'view' => true];
        }
        foreach ([false, true] as $off) {
            $results = $this->runCases($cases, $off);
            $this->assertAllSane($results, 'page');
            foreach ($results as $r) {
                $this->assertStringContainsString('bgl-suggest', (string) $r['body'], $r['label'] . ' carries the panel');
            }
        }
    }

    public function testEveryPageRouteIsSaneWithEveryAdditionOffAndTheCreativePagesAreNotFound(): void
    {
        $results = $this->runCases($this->pageCases(), true);
        $this->assertAllSane($results, 'page');
        foreach ($results as $r) {
            if (preg_match('#^(owner|signed out|admin) GET BattleGameX/(card|run|plans|plan|collections|collection|c|kit)/?#', $r['label']) && !str_contains($r['label'], 'missing')) {
                $this->assertSame('BattleGameX_notfound.tpl', $r['template'] ?? ($r['http'] === 302 ? 'BattleGameX_notfound.tpl' : null), $r['label']);
            }
        }
    }

    /** Assert a page contains a string; the failure shows the message and a short excerpt, never the whole page. */
    private function has(string $needle, string $hay, string $msg): void
    {
        $this->assertTrue(str_contains($hay, $needle), $msg . ': missing ' . json_encode($needle) . ' in a ' . strlen($hay) . ' byte body');
    }

    /** The opposite: the string is absent (optionally ignoring case). */
    private function lacks(bool $ignoreCase, string $needle, string $hay, string $msg): void
    {
        $at = $ignoreCase ? stripos($hay, $needle) : strpos($hay, $needle);
        $this->assertFalse($at !== false, $msg . ': found ' . json_encode($needle) . ($at !== false ? ' near ' . json_encode(substr($hay, max(0, $at - 60), 140)) : ''));
    }

    // -----------------------------------------------------------------------
    // Real logged-in session (review I-B)
    // -----------------------------------------------------------------------

    /** The headers of a driver result as "Name: value" lines (the CLI keeps none, so a redirect shows as http 302 and an empty body). */
    private function redirected(array $r): bool
    {
        return $r['http'] === 302 && $r['body_len'] === 0 && !empty($r['exited']);
    }

    /**
     * A signed-in request carries the token of a real ork_session row, so the base Controller's per-request check and the theme's
     * logged-in branch (avatar menu, "Battle Games" entry) run for real, as do the logged-in Reports links of the park and kingdom pages.
     */
    public function testALoggedInViewerWithARealSessionGetsTheMenuTheNavEntryAndTheReportsLinks(): void
    {
        $A = (int) $this->o['A'];
        $K = (int) $this->o['K'];
        $routes = ['BattleGame/index', 'BattleGame/create', 'BattleGame/create/full', 'Attendance/park/' . $A, 'Park/profile/' . $A, 'Kingdom/profile/' . $K, 'Player/profile/' . $this->o['owner']];
        $cases = [];
        foreach (['signed out' => 0, 'owner' => $this->o['owner'], 'outsider' => $this->o['outsider']] as $vl => $uid) {
            foreach ($routes as $r) {
                $cases[] = ['label' => "$vl GET $r", 'route' => $r, 'uid' => $uid, 'view' => true];
            }
        }
        // Field templates live in Admin Tasks, so an officer of the park / kingdom views its page too.
        $cases[] = ['label' => "parkOfficer GET Park/profile/$A", 'route' => 'Park/profile/' . $A, 'uid' => $this->o['parkOfficer'], 'view' => true];
        $cases[] = ['label' => "kingOfficer GET Kingdom/profile/$K", 'route' => 'Kingdom/profile/' . $K, 'uid' => $this->o['kingOfficer'], 'view' => true];
        $results = $this->runCases($cases, false);
        // The Player page prints the word "Notice:" in its own copy, so the page-text diagnostic scan skips it; PHP warnings still count.
        $this->assertAllSane(array_values(array_filter($results, static fn ($r) => !str_contains($r['label'], 'Player/profile'))), 'page');
        foreach ($results as $r) {
            if (str_contains($r['label'], 'Player/profile')) {
                $this->assertSame([], $r['warnings'], $r['label']);
                $this->assertNull($r['fatal'], $r['label']);
            }
        }
        // The nav entry is matched by its link and label, not by the icon markup next to them (review release-warden-12).
        $navEntry = "~href='[^']*BattleGame/index'[^>]*>.*Battle Games~s";
        $by = [];
        foreach ($results as $r) {
            $by[$r['label']] = $r;
        }
        foreach ($routes as $route) {
            $out = (string) $by["signed out GET $route"]['body'];
            if (!str_starts_with($route, 'BattleGame/create')) {   // the create page asks a signed-out viewer to log in instead
                $this->has('nav-login-btn', $out, "signed out $route shows Login");
            }
            $this->lacks(false, 'nav-avatar-btn', $out, "signed out $route");
            $this->assertSame(0, preg_match($navEntry, $out), "signed out $route has no avatar menu");
            foreach (['owner', 'outsider'] as $vl) {
                $in = (string) $by["$vl GET $route"]['body'];
                $this->has('nav-avatar-btn', $in, "$vl $route renders the logged-in theme (the real session validated)");
                $this->assertSame(1, preg_match($navEntry, $in), "$vl $route has the Battle Games nav entry");
                $this->has('BattleGame/index\'>', $in, "$vl $route links the library");
            }
        }
        // A signed-in library page links the fields list; a signed-out one does not (the list needs a login).
        foreach (['owner', 'outsider'] as $vl) {
            $this->has('BattleGame/fields', (string) $by["$vl GET BattleGame/index"]['body'], "$vl library page links the fields");
        }
        $this->lacks(false, 'BattleGame/fields', (string) $by['signed out GET BattleGame/index']['body'], 'signed out library page');
        // Reports tab: the park and kingdom games links appear for any signed-in viewer; the library link is for everyone.
        // Field templates sit in Admin Tasks: an officer sees them, a member without admin rights does not.
        $park = (string) $by["owner GET Park/profile/$A"]['body'];
        $this->has("BattleGame/index/Park/$A", $park, 'park page: park games link');
        $this->lacks(false, "BattleGame/fields&amp;scope=all&amp;park_id=$A", $park, 'park page: fields link is in Admin Tasks');
        $kingdom = (string) $by["owner GET Kingdom/profile/$K"]['body'];
        $this->has("BattleGame/index/Kingdom/$K", $kingdom, 'kingdom page: games link');
        $this->lacks(false, "BattleGame/fields&amp;scope=kingdom&amp;scope_kingdom_id=$K", $kingdom, 'kingdom page: fields link is in Admin Tasks');
        $park = (string) $by["parkOfficer GET Park/profile/$A"]['body'];
        $this->has("BattleGame/index/Park/$A", $park, 'park page, officer: park games link');
        $this->has("BattleGame/fields&amp;scope=all&amp;park_id=$A", $park, 'park page, officer: park fields link');
        $kingdom = (string) $by["kingOfficer GET Kingdom/profile/$K"]['body'];
        $this->has("BattleGame/index/Kingdom/$K", $kingdom, 'kingdom page, officer: games link');
        $this->has("BattleGame/fields&amp;scope=kingdom&amp;scope_kingdom_id=$K", $kingdom, 'kingdom page, officer: fields link');
        foreach ([["Park/profile/$A", "BattleGame/index/Park/$A"], ["Kingdom/profile/$K", "BattleGame/index/Kingdom/$K"]] as [$route, $link]) {
            $out = (string) $by["signed out GET $route"]['body'];
            $this->has('Battle Game Library', $out, "$route: the library link is public");
            $this->lacks(false, $link, $out, "$route: the park/kingdom links need a login");
        }
        // The attendance panel is there for every viewer, and the links it loads come from the page, not from the session.
        foreach (['signed out', 'owner', 'outsider'] as $vl) {
            $this->has('bgl-suggest', (string) $by["$vl GET Attendance/park/$A"]['body'], "$vl attendance panel");
        }
    }

    /** The base Controller's per-request check: a token that is unknown, expired or another user's ends the session with a redirect. */
    public function testAStaleUnknownOrForeignSessionTokenIsRedirectedToLoginOnPagesAndAjax(): void
    {
        $owner = (int) $this->o['owner'];
        $expired = $this->makeSession($owner, -60);
        $foreign = $this->tokens[(int) $this->o['aMate']];
        $unknown = md5('no such session');
        $cases = [];
        foreach (['expired' => $expired, 'unknown' => $unknown, 'another user' => $foreign, 'empty' => ''] as $label => $tok) {
            foreach (['BattleGame/index' => true, 'BattleGameAjax/search' => false, 'BattleGameAjax/create' => false, 'BattleGameXAjax/hints' => false] as $route => $view) {
                $cases[] = ['label' => "$label token $route", 'route' => $route, 'uid' => $owner, 'view' => $view, 'post' => $view ? [] : ['id' => $this->ids['game']],
                    'session' => ['token' => $tok, 'user_name' => 'BGLTEST persona']];
            }
        }
        $cases[] = ['label' => 'good token BattleGame/index', 'route' => 'BattleGame/index', 'uid' => $owner, 'view' => true];
        $cases[] = ['label' => 'good token BattleGameAjax/search', 'route' => 'BattleGameAjax/search', 'uid' => $owner, 'post' => ['q' => 'x']];
        foreach ($this->runCases($cases, false) as $r) {
            if (str_starts_with($r['label'], 'good token')) {
                $this->assertFalse($this->redirected($r), $r['label']);
                continue;
            }
            $this->assertTrue($this->redirected($r), $r['label'] . ' ends the session with a redirect (http ' . $r['http'] . ', body ' . $r['body_len'] . ' bytes)');
            $this->assertNull($r['fatal'], $r['label']);
        }
    }

    // -----------------------------------------------------------------------
    // Authorization expectations per action (review m-3)
    // -----------------------------------------------------------------------

    /** @return array{0: list<string>, 1: list<string>} the exempt (read-only) and the protected actions as "Controller/action" */
    private function actionSplit(): array
    {
        $oldExempt = (new ReflectionClassConstant(Controller_BattleGameAjax::class, 'CSRF_EXEMPT'))->getValue();
        $exempt = [];
        $guarded = [];
        foreach ($this->publicMethods(Controller_BattleGameAjax::class) as $a) {
            if (in_array($a, $oldExempt, true)) {
                $exempt[] = 'BattleGameAjax/' . $a;
            } else {
                $guarded[] = 'BattleGameAjax/' . $a;
            }
        }
        foreach (array_keys(Controller_BattleGameXAjax::ACTIONS) as $a) {
            if (in_array($a, Controller_BattleGameXAjax::CSRF_EXEMPT, true)) {
                $exempt[] = 'BattleGameXAjax/' . $a;
            } else {
                $guarded[] = 'BattleGameXAjax/' . $a;
            }
        }
        return [$exempt, $guarded];
    }

    /** @return array<string, string> table => CHECKSUM of every battle game table */
    private function bglChecksums(): array
    {
        $out = [];
        foreach ($this->pdo->query("SHOW TABLES LIKE '" . DB_PREFIX . "battlegame%'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $out[$t] = (string) $this->pdo->query("CHECKSUM TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
        }
        ksort($out);
        return $out;
    }

    /**
     * Signed out, a protected action answers status 5; signed in with no token or a wrong one it answers 3 (and changes nothing). A new
     * action that skips requireLogin() or the CSRF gate fails here.
     */
    public function testEveryProtectedActionAnswersSignedOutWith5AndATokenlessOrWrongTokenCallWith3(): void
    {
        [, $guarded] = $this->actionSplit();
        $this->assertGreaterThan(40, count($guarded));
        $owner = (int) $this->o['owner'];
        $cases = [];
        foreach ($guarded as $route) {
            [$ctl, $a] = explode('/', $route);
            $cases[] = ['label' => "signed out $route", 'route' => $route, 'uid' => 0, 'post' => $this->postFor($ctl, $a, 0), 'header' => ''];
            $cases[] = ['label' => "signed out with a token $route", 'route' => $route, 'uid' => 0, 'post' => $this->postFor($ctl, $a, 0), 'header' => self::CSRF];
            $cases[] = ['label' => "no token $route", 'route' => $route, 'uid' => $owner, 'post' => $this->postFor($ctl, $a, $owner), 'header' => ''];
            $cases[] = ['label' => "wrong token $route", 'route' => $route, 'uid' => $owner, 'post' => $this->postFor($ctl, $a, $owner), 'header' => str_repeat('d', 64)];
        }
        $before = $this->bglChecksums();
        $results = $this->runCases($cases, false);
        $this->assertSame($before, $this->bglChecksums(), 'a refused call writes nothing');
        $want = ['signed out ' => 5, 'no token ' => 3, 'wrong token ' => 3];
        foreach ($results as $r) {
            $j = json_decode((string) $r['body'], true);
            $status = str_starts_with($r['label'], 'signed out with a token ') ? 5 : null;
            foreach ($want as $prefix => $w) {
                if ($status === null && str_starts_with($r['label'], $prefix)) {
                    $status = $w;
                }
            }
            $this->assertSame($status, $j['status'] ?? null, $r['label'] . ' ' . substr((string) $r['body'], 0, 120));
        }
    }

    /** A read-only (CSRF-exempt) action needs no token, and still writes no battle game table, for any viewer. */
    public function testEveryReadOnlyActionWritesNoTableForAnyViewerWithOrWithoutAToken(): void
    {
        [$exempt] = $this->actionSplit();
        $this->assertGreaterThan(15, count($exempt));
        $cases = [];
        foreach (['signed out' => 0, 'player' => $this->o['aMate'], 'owner' => $this->o['owner'], 'outsider' => $this->o['outsider']] as $vl => $uid) {
            foreach ($exempt as $route) {
                [$ctl, $a] = explode('/', $route);
                $cases[] = ['label' => "$vl $route", 'route' => $route, 'uid' => $uid, 'post' => $this->postFor($ctl, $a, $uid), 'header' => ''];
            }
        }
        $before = $this->bglChecksums();
        $results = $this->runCases($cases, false);
        $this->assertSame($before, $this->bglChecksums(), 'a read-only action changed a battle game table');
        $this->assertAllSane($results, 'ajax');
        foreach ($results as $r) {
            $j = json_decode((string) $r['body'], true);
            $this->assertNotSame(true, $j["csrf"] ?? false, $r['label'] . ': no token needed');
        }
    }

    // -----------------------------------------------------------------------
    // Phase 11: games kept by a park or a kingdom, through the real controllers
    // -----------------------------------------------------------------------

    /** A response body with what differs per request removed (tokens, timestamps, ids), so two "not found" pages compare equal. */
    private function plain(array $r): string
    {
        $b = (string) ($r['body'] ?? '');
        $b = str_replace(self::CSRF, 'CSRF', $b);
        return (string) preg_replace('/\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}|\b\d{6,}\b/', 'N', $b);
    }

    /** @param array<string, mixed> $post */
    private function one(string $label, string $route, int $uid, array $post = [], ?string $header = null, array $env = [], bool $view = false): array
    {
        $case = ['label' => $label, 'route' => $route, 'uid' => $uid, 'post' => $post, 'view' => $view];
        if ($header !== null) {
            $case['header'] = $header;
        }
        $r = $this->runCases([$case], false, $env)[0];
        $this->assertSame('', $this->problems($r, $view ? 'page' : 'ajax'), $label);
        return $r;
    }

    private function wire(array $r): int
    {
        return (int) (json_decode((string) $r['body'], true)['status'] ?? -1);
    }

    public function testOrgOwnedGamesThroughTheRealControllers(): void
    {
        $o = $this->o;
        $pg = (int) $this->ids['parkGame'];
        $missing = $this->one('missing game ajax', 'BattleGameAjax/get', $o['aMate'], ['id' => 999999999]);
        $this->assertSame(1, $this->wire($missing));
        foreach (['parkOfficer' => true, 'kingOfficer' => true, 'aMate' => false, 'owner' => false, 'admin' => false, 'outsider' => false, 'signed out' => false] as $who => $sees) {
            $uid = $who === 'signed out' ? 0 : $o[$who];
            $r = $this->one("$who get park game", 'BattleGameAjax/get', $uid, ['id' => $pg], '');
            $page = $this->one("$who park game page", 'BattleGame/game/' . $pg, $uid, [], null, [], true);
            $nf = $this->one("$who missing page", 'BattleGame/game/999999999', $uid, [], null, [], true);
            $edit = $this->one("$who park game edit", 'BattleGame/edit/' . $pg, $uid, [], null, [], true);
            $card = $this->one("$who park game card", 'BattleGameX/card/' . $pg, $uid, [], null, [], true);
            $run = $this->one("$who park game run", 'BattleGameX/run/' . $pg, $uid, [], null, [], true);
            if ($sees) {
                $this->assertSame(0, $this->wire($r), "$who reads the park's private game");
                $this->assertStringContainsString('BGLTEST smoke park game', (string) $page['body'], "$who page");
                $this->assertStringNotContainsString('Battle game not found.', (string) $edit['body'], "$who may edit it");
                $this->assertStringContainsString('BGLTEST smoke park game', (string) $card['body'], "$who card");
                $this->assertStringContainsString('BGLTEST smoke park game', (string) $run['body'], "$who runner");
            } else {
                $this->assertSame(1, $this->wire($r), "$who is told it is not found");
                $this->assertSame($this->plain($missing), $this->plain($r), "$who gets the missing-game envelope");
                $this->assertSame((string) json_decode((string) $missing['body'], true)['error'], (string) json_decode((string) $r['body'], true)['error'], "$who error text is the missing-game text");
                $this->assertStringNotContainsString('BGLTEST smoke park game', (string) $page['body'] . $edit['body'] . $card['body'] . $run['body'], "$who never sees the title");
                $this->assertSame($this->plain($nf), $this->plain($page), "$who park game page equals the missing page");
            }
        }
        // The author keeps nothing: the game they made for the park does not appear in their own list.
        $mine = json_decode((string) $this->one('author list', 'BattleGameAjax/search', $o['owner'], ['scope' => 'mine'])['body'], true);
        $this->assertNotContains($pg, array_map(static fn ($c) => (int) $c['id'], $mine['rows'] ?? []));
    }

    public function testTransferThroughTheRealControllers(): void
    {
        if (!BattleGame::orgGamesEnabled()) {
            $this->markTestSkipped('BGL_ORG_OFF: testOrgGamesSwitchedOffThroughTheRealControllers covers moves with the switch off.');
        }
        $o = $this->o;
        $pg = (int) $this->ids['parkGame'];
        $kg = (int) $this->ids['kingdomGame'];
        $post = ['id' => $pg, 'owner_type' => 'kingdom', 'owner_id' => $o['K']];
        $this->assertSame(5, $this->wire($this->one('signed out transfer', 'BattleGameAjax/transfer', 0, $post, '')));
        $this->assertSame(3, $this->wire($this->one('no token transfer', 'BattleGameAjax/transfer', $o['kingOfficer'], $post, '')));
        $this->assertSame(3, $this->wire($this->one('wrong token transfer', 'BattleGameAjax/transfer', $o['kingOfficer'], $post, str_repeat('d', 64))));
        $this->assertSame('park', $this->scalarStr("SELECT owner_type FROM ork_battlegame WHERE battlegame_id = $pg"), 'a refused call moves nothing');
        $gone = $this->wire($this->one('member transfer', 'BattleGameAjax/transfer', $o['aMate'], $post));
        $this->assertSame(1, $gone, 'a member cannot see the game, so it is not found');
        $this->assertSame(1, $this->wire($this->one('author transfer', 'BattleGameAjax/transfer', $o['owner'], $post)));
        $this->assertSame(1, $this->wire($this->one('admin transfer', 'BattleGameAjax/transfer', $o['admin'], $post)));
        // The park's officer may not hand it to the kingdom (authority flows down), the kingdom's officer may.
        $deny = $this->one('park officer to kingdom', 'BattleGameAjax/transfer', $o['parkOfficer'], $post);
        $this->assertSame(3, $this->wire($deny), (string) $deny['body']);
        $ok = $this->one('kingdom officer to kingdom', 'BattleGameAjax/transfer', $o['kingOfficer'], $post);
        $this->assertSame(0, $this->wire($ok), (string) $ok['body']);
        $this->assertSame('kingdom', $this->scalarStr("SELECT owner_type FROM ork_battlegame WHERE battlegame_id = $pg"));
        $this->assertSame((string) $o['owner'], $this->scalarStr("SELECT owner_mundane_id FROM ork_battlegame WHERE battlegame_id = $pg"), 'the author never changes');
        // Back to a park the kingdom officer keeps games for, and a transfer to oneself.
        $back = $this->one('kingdom officer to park', 'BattleGameAjax/transfer', $o['kingOfficer'], ['id' => $pg, 'owner_type' => 'park', 'owner_id' => $o['A']]);
        $this->assertSame(0, $this->wire($back), (string) $back['body']);
        $self = $this->one('kingdom officer to self', 'BattleGameAjax/transfer', $o['kingOfficer'], ['id' => $kg, 'owner_type' => 'player', 'owner_id' => $o['kingOfficer']]);
        $this->assertSame(0, $this->wire($self), (string) $self['body']);
        // What the page itself posts for "Me (a personal game)" is owner_id 0 (battlegame-view.js), not the uid (review 11, I-1).
        $pagePost = $this->one('page payload: move to me', 'BattleGameAjax/transfer', $o['kingOfficer'], ['id' => $pg, 'owner_type' => 'player', 'owner_id' => 0]);
        $this->assertSame(0, $this->wire($pagePost), (string) $pagePost['body']);
        $this->assertSame('player', $this->scalarStr("SELECT owner_type FROM ork_battlegame WHERE battlegame_id = $pg"));
        $this->assertSame((string) $o['kingOfficer'], $this->scalarStr("SELECT owner_id FROM ork_battlegame WHERE battlegame_id = $pg"));
    }

    /**
     * Review 11, m-3: who may WRITE, through the real controllers. A public game kept by the park is readable by everyone, so a
     * refused write is "not allowed" (3), never "not found". Skipping an owner check in the model (transfer, layouts, pitch,
     * update, delete, visibility, share link) turns one of these 3s into a 0 and fails here, not only in the domain suites.
     */
    public function testNonManagersAreRefusedEveryWriteThroughTheRealControllers(): void
    {
        $o  = $this->o;
        $id = $this->completeOrgGame('park', $o['A'], $o['owner'], ['title' => 'BGLTEST smoke public park game'], ['visibility' => 'public', 'scope_park_id' => $o['A'], 'scope_kingdom_id' => $o['K']]);
        $before = $this->pdo->query("SELECT title, owner_type, owner_id, visibility, share_slug, status, rev FROM ork_battlegame WHERE battlegame_id = $id")->fetch(PDO::FETCH_ASSOC);
        $writes = [
            'update'         => ['BattleGameAjax/update', ['id' => $id, 'rev' => (int) $before['rev'], 'game' => json_encode(['core' => ['title' => 'BGLTEST hijacked']])]],
            'delete'         => ['BattleGameAjax/delete', ['id' => $id]],
            'set_visibility' => ['BattleGameAjax/set_visibility', ['id' => $id, 'visibility' => 'private']],
            'share_link'     => ['BattleGameAjax/share_link', ['id' => $id, 'mode' => 'on']],
            'layout_create'  => ['BattleGameAjax/layout_create', ['game_id' => $id, 'name' => 'BGLTEST sneaky', 'kind' => 'site', 'grid' => json_encode(['w' => 10, 'h' => 8])]],
            'pitch_save'     => ['BattleGameXAjax/pitch_save', ['id' => $id, 'pitch_md' => 'BGLTEST sneaky pitch', 'teach_md' => '']],
        ];
        if (BattleGame::orgGamesEnabled()) {
            $writes['transfer to me'] = ['BattleGameAjax/transfer', ['id' => $id, 'owner_type' => 'player', 'owner_id' => 0]];
            $writes['transfer to my uid'] = ['BattleGameAjax/transfer', ['id' => $id, 'owner_type' => 'player', 'owner_id' => $o['aMate']]];
        }
        // Everyone below can read the game and keeps nothing: the author (an ex-keeper), a park member, an outsider, an admin.
        foreach (['aMate' => $o['aMate'], 'outsider' => $o['outsider'], 'author' => $o['owner'], 'admin' => $o['admin']] as $who => $uid) {
            foreach ($writes as $name => [$route, $post]) {
                if ($name === 'transfer to my uid') {
                    $post['owner_id'] = $uid;
                }
                $r = $this->one("$who $name", $route, $uid, $post);
                $this->assertSame(3, $this->wire($r), "$who $name must be refused as not allowed: " . $r['body']);
            }
        }
        $after = $this->pdo->query("SELECT title, owner_type, owner_id, visibility, share_slug, status, rev FROM ork_battlegame WHERE battlegame_id = $id")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($before, $after, 'every refused write left the game as it was');
        $this->assertSame(0, (int) $this->scalarStr("SELECT COUNT(*) FROM ork_battlegame_layout WHERE battlegame_id = $id"));
        $this->assertSame(0, (int) $this->scalarStr("SELECT COUNT(*) FROM ork_battlegame_pitch WHERE battlegame_id = $id"));
        // The same calls by the park's officer are the control: they are allowed, so the 3s above are the owner checks and nothing else.
        $off = $o['parkOfficer'];
        $this->assertSame(0, $this->wire($this->one('officer layout_create', 'BattleGameAjax/layout_create', $off, $writes['layout_create'][1])));
        $this->assertSame(0, $this->wire($this->one('officer pitch_save', 'BattleGameXAjax/pitch_save', $off, $writes['pitch_save'][1])));
        $this->assertSame(0, $this->wire($this->one('officer update', 'BattleGameAjax/update', $off, $writes['update'][1])));
        $this->assertSame(0, $this->wire($this->one('officer set_visibility', 'BattleGameAjax/set_visibility', $off, $writes['set_visibility'][1])));
        $this->assertSame(0, $this->wire($this->one('officer delete', 'BattleGameAjax/delete', $off, $writes['delete'][1])));
    }

    /** Review 11, m-5: "Our games" has an owner select when the viewer keeps games for more than one park or kingdom. */
    public function testOurGamesOffersAnOwnerSelectForSeveralOrgs(): void
    {
        if (!BattleGame::orgGamesEnabled()) {
            $this->markTestSkipped('BGL_ORG_OFF: no Our games tab.');
        }
        $o = $this->o;
        $two = $this->player('twoparks', $o['XP'], $o['X']);
        $this->officer($two, 'park', $o['A']);
        $this->officer($two, 'park', $o['A2']);
        $this->tokens[$two] = $this->makeSession($two, 3600);
        $r = $this->runCases([['label' => 'two orgs ours', 'route' => 'BattleGame/index', 'uid' => $two, 'get' => ['scope' => 'ours'], 'view' => true]], false)[0];
        $this->assertSame('', $this->problems($r, 'page'), 'two orgs ours');
        $this->assertMatchesRegularExpression('/<select id="bgl-owner-filter"[^>]*name="owner"/', (string) $r['body']);
        $this->assertStringContainsString('<option value="">All my parks and kingdoms</option>', (string) $r['body']);
        $this->assertStringContainsString('<option value="park:' . $o['A'] . '">', (string) $r['body']);
        $this->assertStringContainsString('<option value="park:' . $o['A2'] . '">', (string) $r['body']);
        // A chosen org is preselected, and no hidden duplicate of the filter is drawn.
        $f = $this->runCases([['label' => 'two orgs filtered', 'route' => 'BattleGame/index', 'uid' => $two, 'get' => ['scope' => 'ours', 'owner' => 'park:' . $o['A2']], 'view' => true]], false)[0];
        $this->assertStringContainsString('<option value="park:' . $o['A2'] . '" selected>', (string) $f['body']);
        $this->assertStringNotContainsString('<input type="hidden" name="owner"', (string) $f['body']);
        $all = $this->runCases([['label' => 'two orgs all', 'route' => 'BattleGame/index', 'uid' => $two, 'get' => ['scope' => 'ours', 'owner' => ''], 'view' => true]], false)[0];
        $this->assertSame('', $this->problems($all, 'page'), 'the empty choice (what the select submits) is the whole tab');
        $this->assertStringContainsString('id="bgl-owner-filter"', (string) $all['body']);
        // One org only: no select (nothing to choose between).
        $one = $this->runCases([['label' => 'one org ours', 'route' => 'BattleGame/index', 'uid' => $o['parkOfficer'], 'get' => ['scope' => 'ours'], 'view' => true]], false)[0];
        $this->assertSame('', $this->problems($one, 'page'), 'one org ours');
        $this->assertStringNotContainsString('id="bgl-owner-filter"', (string) $one['body']);
    }

    public function testOrgGamesSwitchedOffThroughTheRealControllers(): void
    {
        $o = $this->o;
        $pg = (int) $this->ids['parkGame'];
        $env = ['BGL_ORG_OFF' => '1'];
        // Reading and editing what the park keeps still work; moving and making games for an org do not.
        $this->assertSame(0, $this->wire($this->one('off: officer reads', 'BattleGameAjax/get', $o['parkOfficer'], ['id' => $pg], '', $env)));
        $t = $this->one('off: transfer', 'BattleGameAjax/transfer', $o['kingOfficer'], ['id' => $pg, 'owner_type' => 'kingdom', 'owner_id' => $o['K']], null, $env);
        $this->assertSame(1, $this->wire($t), (string) $t['body']);
        $c = $this->one('off: create for the park', 'BattleGameAjax/create', $o['parkOfficer'], ['game' => json_encode(['core' => ['title' => 'BGLTEST off park']]), 'owner_type' => 'park', 'owner_id' => $o['A']], null, $env);
        $this->assertSame(1, $this->wire($c), (string) $c['body']);
        $this->assertSame('park', $this->scalarStr("SELECT owner_type FROM ork_battlegame WHERE battlegame_id = $pg"));
        $page = $this->one('off: create page', 'BattleGame/create', $o['parkOfficer'], [], null, $env, true);
        $this->assertSame(200, $page['http']);
        $full = $this->one('off: full create page', 'BattleGame/create/full', $o['parkOfficer'], [], null, $env, true);
        $this->assertSame(200, $full['http']);
    }

    /** The first column of a one-row query as a string. */
    private function scalarStr(string $sql): string
    {
        return (string) $this->pdo->query($sql)->fetchColumn();
    }

    // -----------------------------------------------------------------------
    // The kill switch (review m-4)
    // -----------------------------------------------------------------------

    /** BGL_ENABLED false (BGL_LIB_OFF=1; every addition still on): no action answers, no page shows the library, no other page mentions it. */
    public function testWithTheLibraryOffNothingIsReachableAndNoOtherPageMentionsIt(): void
    {
        $env = ['BGL_LIB_OFF' => '1'];
        $results = array_merge($this->runCases($this->ajaxCases(false), false, $env), $this->runCases($this->ajaxCases(true), false, $env));
        $this->assertGreaterThan(400, count($results));
        $this->assertAllSane($results, 'ajax');
        foreach ($results as $r) {
            if (preg_match('/^(owner|signed out|admin|player|outsider|officer) (BattleGame(X?)Ajax\/\w+)$/', $r['label'])) {
                $this->assertSame(['status' => 1, 'error' => 'Not available.'], json_decode((string) $r['body'], true), $r['label']);
            }
        }
        foreach ($results as $r) {
            $this->assertSame(['status' => 1, 'error' => 'Not available.'], json_decode((string) $r['body'], true), $r['label'] . ': every variant, token or not');
        }

        $pages = $this->runCases($this->pageCases(), false, $env);
        $this->assertAllSane($pages, 'page');
        $this->assertGreaterThan(200, count($pages));
        foreach ($pages as $r) {
            $body = (string) $r['body'];
            if (preg_match('#GET (missing )?BattleGame(X)?/#', $r['label'])) {
                $this->lacks(false, 'BglConfig', $body, $r['label']);
                $this->assertSame(0, preg_match('#<script[^>]*battlegame#i', $body), $r['label'] . ' loads no battle game script');
                $this->assertTrue($r['body_len'] === 0 || preg_match('/not available|not found/i', $body) === 1, $r['label'] . ' says the library is not available');
            } else {
                // Attendance, Park, Kingdom: not a trace of the library in the page.
                foreach (['BattleGame/', 'bgl-suggest', 'battlegame', 'Battle Game'] as $needle) {
                    $this->lacks(true, $needle, $body, $r['label'] . ' mentions ' . $needle);
                }
            }
        }
        // The logged-in menu still renders (the real session), without the nav entry.
        $A = (int) $this->o['A'];
        $nav = $this->runCases([['label' => 'owner nav off', 'route' => 'Player/profile/' . $this->o['owner'], 'uid' => $this->o['owner'], 'view' => true]], false, $env)[0];
        $this->has('nav-avatar-btn', (string) $nav['body'], 'logged-in menu with the library off');
        $this->lacks(false, 'Battle Games', (string) $nav['body'], 'no nav entry with the library off');
    }

    /** The three checks of review blocker B1, through the real constructor. */
    public function testTheCreativeEndpointThroughItsRealConstructor(): void
    {
        $owner = $this->o['owner'];
        $read = ['label' => 'read', 'route' => 'BattleGameXAjax/hints', 'uid' => $owner, 'post' => ['id' => $this->ids['game']]];
        $write = ['label' => 'write without the token', 'route' => 'BattleGameXAjax/plan_create', 'uid' => $owner, 'post' => ['title' => 'BGLTEST x'], 'header' => ''];
        $on = $this->runCases([$read, $write], false);
        $this->assertAllSane($on, 'ajax');
        $this->assertSame(0, json_decode((string) $on[0]['body'], true)['status'], 'a read answers when the addition is on');
        $this->assertSame(3, json_decode((string) $on[1]['body'], true)['status'], 'a write without the token is refused');
        $off = $this->runCases([$read], true);
        $this->assertSame(['status' => 1, 'error' => 'Not available.'], json_decode((string) $off[0]['body'], true));
    }

    /**
     * Review I1: the "Played as", "Layout" and runner "Mode" forms are GET forms, and a GET submit replaces the query string, so each
     * needs the Route as a hidden input (and an action without a query string). Each form is read from the real page, submitted by
     * building the URL a browser builds (action + the form's fields), and the request is dispatched: it must land on the same page.
     */
    public function testTheCardAndRunnerFormsKeepTheirRouteWhenSubmitted(): void
    {
        $owner = $this->o['owner'];
        $g = (string) $this->ids['game'];
        foreach ([['BattleGameX/card/' . $g, 'BattleGameX_card.tpl', 2], ['BattleGameX/card/s/' . $this->ids['slug'], 'BattleGameX_card.tpl', 2], ['BattleGameX/run/' . $g, 'BattleGameX_run.tpl', 1], ['BattleGameX/run/s/' . $this->ids['slug'], 'BattleGameX_run.tpl', 1]] as [$route, $tpl, $forms]) {
            $page = $this->runCases([['label' => $route, 'route' => $route, 'uid' => $owner, 'view' => true]], false)[0];
            libxml_use_internal_errors(true);
            $dom = new DOMDocument();
            @$dom->loadHTML((string) $page['body']);
            $found = 0;
            foreach ((new DOMXPath($dom))->query('//form[contains(@class,"bgx-modeform")]') as $form) {
                $found++;
                $this->assertStringNotContainsString('?', $form->getAttribute('action'), "$route: the action has no query string a GET submit would drop");
                $fields = [];
                foreach ((new DOMXPath($dom))->query('.//input|.//select', $form) as $el) {
                    $name = $el->getAttribute('name');
                    if ($name === '') {
                        continue;
                    }
                    if ($el->nodeName === 'select') {
                        $opts = (new DOMXPath($dom))->query('.//option[@value!=""]', $el);
                        $fields[$name] = $opts->length ? $opts->item($opts->length - 1)->getAttribute('value') : '';
                    } else {
                        $fields[$name] = $el->getAttribute('value');
                    }
                }
                $this->assertArrayHasKey('Route', $fields, "$route: the form carries its Route");
                $this->assertSame($route, $fields['Route'], "$route: the Route is this page");
                // What the browser requests: the dispatch of the submitted query must land on the same template.
                $get = $fields;
                unset($get['Route']);
                $again = $this->runCases([['label' => 'submitted', 'route' => $fields['Route'], 'uid' => $owner, 'get' => $get, 'view' => true]], false)[0];
                $this->assertSame($tpl, $again['template'], "$route: submitting the form shows the page again");
            }
            $this->assertSame($forms, $found, "$route: forms on the page");
        }
    }
}
