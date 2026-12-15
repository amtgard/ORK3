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

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        try {
            $this->ids = $this->makeData();
        } catch (Throwable $e) {
            $this->tearDown();   // PHPUnit does not call tearDown() when setUp() throws: do not leak the org rows
            throw $e;
        }
    }

    protected function tearDown(): void
    {
        $p = DB_PREFIX;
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
        return ['signed out' => 0, 'player' => $this->o['aMate'], 'owner' => $this->o['owner'], 'officer' => $this->o['parkOfficer'], 'admin' => $this->o['admin']];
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
    private function runCases(array $cases, bool $off): array
    {
        $driver = ORK3_ROOT . '/tests/Support/bgl_controller_driver.php';
        $env = array_merge(getenv(), ['ENVIRONMENT' => 'TEST', 'BGL_CA_OFF' => $off ? '1' : '0']);
        $results = [];
        $running = [];
        $i = 0;
        $n = count($cases);
        while ($i < $n || $running) {
            while ($i < $n && count($running) < 4) {
                $c = $cases[$i];
                $in = ['route' => $c['route'], 'uid' => $c['uid'], 'csrf' => $c['uid'] > 0 ? self::CSRF : '', 'header' => $c['header'] ?? ($c['uid'] > 0 ? self::CSRF : null),
                    'post' => $c['post'] ?? [], 'get' => $c['get'] ?? [], 'view' => $c['view'] ?? false];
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
        $bad = array_values(array_filter(array_map(fn($r) => $this->problems($r, $kind), $results)));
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
            'BattleGame/index' => '', 'BattleGame/create' => '', 'BattleGame/edit' => (string) $i['game'], 'BattleGame/game' => (string) $i['game'],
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
        $this->assertSame([], array_values(array_diff(array_keys($args), $found)), 'pageArgs() names a route that no longer exists');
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
            ] as [$r, $get]) {
                $cases[] = ['label' => "uid $uid GET $r ?" . http_build_query($get), 'route' => $r, 'uid' => $uid, 'get' => $get, 'view' => true];
            }
        }
        // The attendance page and its battle game panel, and the park profile whose template carries a battle game link.
        foreach ($this->viewers() as $vl => $uid) {
            $cases[] = ['label' => "$vl GET Attendance/park/{$this->o['A']}", 'route' => 'Attendance/park/' . $this->o['A'], 'uid' => $uid, 'view' => true];
            $cases[] = ['label' => "$vl GET Park/profile/{$this->o['A']}", 'route' => 'Park/profile/' . $this->o['A'], 'uid' => $uid, 'view' => true];
        }
        return $cases;
    }

    /** Destructive actions run in a second wave, so the first wave sees the fixture whole. */
    private const DESTRUCTIVE = ['delete', 'remove', 'release', 'unshare', 'field_delete', 'plan_delete', 'collection_delete', 'collection_remove',
        'layout_delete', 'field_transfer', 'play_undo', 'restore', 'field_clone'];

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
        $order = $destructive ? ['signed out' => 0, 'player' => $this->o['aMate'], 'officer' => $this->o['parkOfficer'], 'admin' => $this->o['admin'], 'owner' => $this->o['owner']] : $this->viewers();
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
                $cases[] = ['label' => "owner $ctl/$a with array values", 'route' => "$ctl/$a", 'uid' => $uid, 'post' => array_map(static fn($v) => [$v, ['x' => 1]], $post)];
                $cases[] = ['label' => "owner $ctl/$a with long strings", 'route' => "$ctl/$a", 'uid' => $uid, 'post' => array_map(static fn($v) => is_string($v) ? str_repeat('é', 60000) : $v, $post)];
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
