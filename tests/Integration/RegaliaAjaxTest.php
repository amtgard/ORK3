<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.Regalia.php';
require_once DIR_UI . 'controller/controller.Regalia.php';
require_once DIR_UI . 'controller/controller.RegaliaAjax.php';
require_once DIR_UI . 'controller/controller.Player.php';
require_once DIR_UI . 'controller/controller.Kingdom.php';

/** The JSON reply of an action, thrown where the real endpoint would exit. */
final class RegaliaAjaxReply extends RuntimeException
{
    public function __construct(public readonly array $payload)
    {
        parent::__construct('reply');
    }
}

class RegaliaAjaxHarness extends Controller_RegaliaAjax
{
    protected function jsonOut(array $payload): void
    {
        throw new RegaliaAjaxReply($payload);
    }
}

/**
 * The Regalia pages and POST endpoints. The controllers are built without their
 * constructor (it reads the live session and can exit); only the session and the
 * model are supplied. Routing is checked with curl against the running stack.
 */
final class RegaliaAjaxTest extends TestCase
{
    private const WRITES = ['save', 'recheck', 'clearall', 'hidecard', 'addmaker', 'removemaker', 'assign', 'renew', 'remove', 'done',
        'started', 'decline', 'ask', 'send', 'stopsharing', 'addcoordinator', 'removecoordinator'];

    private RegaliaFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;
    /** @var array{0: array, 1: array} */
    private array $globals = [[], []];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->globals = [$_SERVER, $_POST];
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture = RegaliaFixture::create();
        $this->park = $this->fixture->firstParkId();
        $this->kingdom = $this->fixture->kingdomIdForPark($this->park);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            [$_SERVER, $_POST] = $this->globals;
            $this->fixture->cleanup();
        }
    }

    public function test_helpers_are_not_public(): void
    {
        foreach (['requirePost', 'requireLogin', 'isSameOrigin', 'jsonOut', 'envelope'] as $helper) {
            $this->assertFalse((new ReflectionMethod(Controller_RegaliaAjax::class, $helper))->isPublic(), $helper);
        }
    }

    public function test_every_write_needs_a_login(): void
    {
        foreach (self::WRITES as $action) {
            $this->assertSame(5, $this->call(0, $action, '1')['status'], $action);
        }
    }

    public function test_every_write_refuses_get_and_another_site(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        $post = ['MakerId' => (string) $maker, 'Fields' => ['sash_loop' => '60']];
        foreach (self::WRITES as $action) {
            $get = $this->call($me, $action, (string) $me, $post, ['REQUEST_METHOD' => 'GET']);
            $this->assertSame(1, $get['status'], $action);
            $this->assertStringContainsString('POST', $get['error'], $action);
            $foreign = $this->call($me, $action, (string) $me, $post, ['HTTP_ORIGIN' => 'https://evil.example']);
            $this->assertSame(3, $foreign['status'], $action);
        }
        $this->assertSame(0, $this->fixture->count('regalia_value', "mundane_id = {$me}"));
        $this->assertSame(0, $this->fixture->count('regalia_maker', "mundane_id = {$me}"));
    }

    public function test_save_is_the_owners_alone(): void
    {
        $me = $this->player();
        $officer = $this->fixture->addParkOfficer($this->park);
        $input = ['Silhouette' => 'curved', 'Unit' => 'cm', 'Fields' => ['sash_loop' => '158.75']];

        $this->assertSame(3, $this->call($officer, 'save', (string) $me, $input)['status']);
        $this->assertSame(3, $this->call($me, 'save', 'junk', $input)['status']);
        $saved = $this->call($me, 'save', (string) $me, $input);
        $this->assertSame(0, $saved['status']);
        $this->assertSame(['status', 'values', 'readiness', 'next', 'unlocked', 'lost'], array_keys($saved));
        $this->assertSame('158.75', $saved['values']['sash_loop']['Value']);
        $this->assertSame(['sash', 'baldric'], $saved['unlocked']);

        $view = Regalia::view($me, $me);
        $this->assertSame('curved', $view['Silhouette']);
        $this->assertSame('cm', $view['Unit']);
        $this->assertSame('158.75', $view['Values']['sash_loop']['Value']);
    }

    public function test_save_reports_bad_input(): void
    {
        $me = $this->player();

        $string = $this->call($me, 'save', (string) $me, ['Fields' => 'sash_loop']);
        $this->assertSame(1, $string['status']);
        $this->assertSame('Fields', $string['field']);

        $bad = $this->call($me, 'save', (string) $me, ['Fields' => ['chest' => '40', 'waist' => 'abc']]);
        $this->assertSame(1, $bad['status']);
        $this->assertSame('waist', $bad['field']);
        $this->assertNotSame('', $bad['error']);
        $this->assertSame(0, $this->fixture->count('regalia_value', "mundane_id = {$me}"));
    }

    public function test_save_asks_for_a_second_look_and_takes_a_confirmation(): void
    {
        $me = $this->player();

        $asked = $this->call($me, 'save', (string) $me, ['Fields' => ['head' => '57']]);
        $this->assertSame(['status' => 2, 'field' => 'head', 'question' => 'unit', 'typed' => '57 in', 'suggest' => '57 cm'], $asked);
        $this->assertSame(['status' => 2, 'field' => 'head', 'question' => 'range', 'typed' => '230 in'], $this->call($me, 'save', (string) $me, ['Fields' => ['head' => '230']]));
        $this->assertSame(0, $this->fixture->count('regalia_value', "mundane_id = {$me}"));

        $this->assertSame(0, $this->call($me, 'save', (string) $me, ['Fields' => ['head' => '230'], 'Confirm' => ['head']])['status']);
    }

    public function test_recheck_clearall_and_hidecard(): void
    {
        $me = $this->player();
        $this->call($me, 'save', (string) $me, ['Fields' => ['head' => '22']]);

        $this->assertSame('22', $this->call($me, 'recheck')['values']['head']['Value']);
        $cleared = $this->call($me, 'clearall');
        $this->assertSame(['status', 'values', 'readiness', 'next'], array_keys($cleared));
        $this->assertSame([], (array) $cleared['values']);
        $this->assertSame(0, $this->fixture->count('regalia_value', "mundane_id = {$me}"));
        $this->assertSame(['status' => 0], $this->call($me, 'hidecard'));
        $this->assertNull(Regalia::starterCard($me));
    }

    /** The page posts its own player's id, so a tab left open under another login changes nothing. */
    public function test_recheck_and_clearall_refuse_anyone_but_the_player(): void
    {
        $me = $this->player();
        $officer = $this->fixture->addParkOfficer($this->park);
        foreach ([$me, $officer] as $id) {
            $this->assertSame(0, $this->call($id, 'save', (string) $id, ['Fields' => ['head' => '22']])['status']);
        }
        $old = 'UPDATE ' . DB_PREFIX . "regalia_value SET checked_at = NOW() - INTERVAL 2 YEAR WHERE mundane_id IN ({$me}, {$officer})";
        $this->fixture->pdo()->exec($old);

        foreach (['recheck', 'clearall'] as $action) {
            $refused = $this->call($officer, $action, (string) $me);
            $this->assertSame(['status', 'error'], array_keys($refused), $action);
            $this->assertSame(3, $refused['status'], $action);
            $this->assertSame(3, $this->call($officer, $action, 'junk')['status'], $action);
        }
        $this->assertSame(2, $this->fixture->count('regalia_value', "mundane_id IN ({$me}, {$officer}) AND checked_at < NOW() - INTERVAL 1 YEAR"));

        $this->assertSame(['status', 'values'], array_keys($this->call($me, 'recheck', (string) $me)));
        $this->assertSame(0, $this->call($me, 'clearall', (string) $me)['status']);
        $this->assertSame(0, $this->fixture->count('regalia_value', "mundane_id = {$me}"));
        $this->assertSame(1, $this->fixture->count('regalia_value', "mundane_id = {$officer}"));
    }

    /** What the page reads from each kind of save reply. */
    public function test_save_reply_shape_for_each_status(): void
    {
        $me = $this->player();

        $saved = $this->call($me, 'save', (string) $me, ['Fields' => ['head' => '22 1/2']]);
        $this->assertSame(['status', 'values', 'readiness', 'next', 'unlocked', 'lost'], array_keys($saved));
        $this->assertSame(['Value', 'Cm', 'Other', 'UpdatedAt', 'CheckedAt', 'Confirmed'], array_keys($saved['values']['head']));
        $this->assertSame(['22 1/2', '57.15'], [$saved['values']['head']['Value'], $saved['values']['head']['Other']]);
        $this->assertSame(['headband', 'circlet', 'coronet', 'crown', 'hat'], $saved['unlocked']);
        $this->assertSame([], $saved['lost']);
        $this->assertSame('hood_drape', $saved['next']);
        $this->assertSame(array_keys(RegaliaCatalog::PIECES), array_keys($saved['readiness']));
        $this->assertSame(['State', 'Set', 'Missing', 'Nice'], array_keys($saved['readiness']['hood']));

        $removed = $this->call($me, 'save', (string) $me, ['Fields' => ['head' => '']]);
        $this->assertSame([], (array) $removed['values']);
        $this->assertSame(['headband', 'circlet', 'coronet', 'crown', 'hat'], $removed['lost']);

        $unread = $this->call($me, 'save', (string) $me, ['Fields' => ['head' => '221/2']]);
        $this->assertSame(['status' => 1, 'error' => 'Put a space before the fraction, like 22 1/2.', 'field' => 'head'], $unread);
        $this->assertSame(['status', 'field', 'question', 'typed', 'suggest'], array_keys($this->call($me, 'save', (string) $me, ['Fields' => ['head' => '57']])));
        $this->assertSame(['status', 'field', 'question', 'typed'], array_keys($this->call($me, 'save', (string) $me, ['Fields' => ['head' => '230']])));
    }

    public function test_picking_and_dropping_a_maker(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');

        $this->assertSame(1, $this->call($me, 'addmaker', null, ['MakerId' => ['x']])['status']);
        $this->assertSame(['status' => 0], $this->call($me, 'addmaker', null, ['MakerId' => (string) $maker]));
        $this->assertSame([$maker], array_column(Regalia::makers($me), 'MundaneId'));
        $this->assertSame(['status' => 0], $this->call($me, 'removemaker', null, ['MakerId' => (string) $maker]));
        $this->assertSame([], Regalia::makers($me));
    }

    /** A tab left open while somebody else signed in must not share their sizes. */
    public function test_picking_a_maker_from_another_players_page_is_refused(): void
    {
        [$me, $previous, $maker] = [$this->player('me'), $this->player('previous'), $this->player('maker')];
        $this->assertSame(3, $this->call($me, 'addmaker', (string) $previous, ['MakerId' => (string) $maker])['status']);
        $this->assertSame('none', Regalia::access($maker, $me)['Level']);
        $this->assertSame(0, $this->call($me, 'addmaker', (string) $me, ['MakerId' => (string) $maker])['status']);
        $this->assertSame(3, $this->call($me, 'removemaker', (string) $previous, ['MakerId' => (string) $maker])['status']);
        $this->assertSame('full', Regalia::access($maker, $me)['Level']);
    }

    public function test_assigning_renewing_removing_and_finishing(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        $officer = $this->fixture->addParkOfficer($this->park);
        $post = ['MakerId' => (string) $maker, 'Piece' => 'sash'];

        $this->assertSame(3, $this->call($maker, 'assign', (string) $me, $post)['status']);
        $this->assertSame(1, $this->call($officer, 'assign', (string) $me, ['MakerId' => (string) $maker, 'Piece' => ['sash']])['status']);

        $made = $this->call($officer, 'assign', (string) $me, $post);
        $this->assertSame(0, $made['status']);
        $id = $made['assignmentId'];
        $this->assertGreaterThan(0, $id);
        $row = "assignment_id = {$id}";

        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "regalia_assignment SET expires_at = NOW() - INTERVAL 1 DAY WHERE {$row}");
        $this->assertSame(3, $this->call($maker, 'renew', (string) $id)['status']);
        $this->assertSame(['status' => 0], $this->call($officer, 'renew', (string) $id));
        $this->assertSame(1, $this->fixture->count('regalia_assignment', "{$row} AND expires_at > NOW()"));

        $this->assertSame(3, $this->call($officer, 'done', (string) $id)['status']);
        $this->assertSame(['status' => 0], $this->call($maker, 'done', (string) $id));
        $this->assertSame('done', $this->fixture->value('regalia_assignment', 'end_reason', $row));

        $second = $this->call($officer, 'assign', (string) $me, $post)['assignmentId'];
        $this->assertSame(3, $this->call($maker, 'remove', (string) $second)['status']);
        $this->assertSame(['status' => 0], $this->call($officer, 'remove', (string) $second));
        $this->assertSame('removed', $this->fixture->value('regalia_assignment', 'end_reason', "assignment_id = {$second}"));
    }

    public function test_appointing_and_removing_a_coordinator(): void
    {
        $officer = $this->fixture->addKingdomOfficer($this->kingdom, $this->park);
        $appointee = $this->player('coord');
        $post = ['MundaneId' => (string) $appointee];
        $where = "kingdom_id = {$this->kingdom} AND mundane_id = {$appointee}";

        $this->assertSame(3, $this->call($appointee, 'addcoordinator', (string) $this->kingdom, $post)['status']);
        $this->assertSame(['status' => 0, 'active' => true, 'inactive' => ''], $this->call($officer, 'addcoordinator', (string) $this->kingdom, $post));
        $this->assertSame(1, $this->fixture->count('regalia_coordinator', $where));
        $this->assertSame(3, $this->call($appointee, 'removecoordinator', (string) $this->kingdom, $post)['status']);
        $this->assertSame(['status' => 0], $this->call($officer, 'removecoordinator', (string) $this->kingdom, $post));
        $this->assertSame(0, $this->fixture->count('regalia_coordinator', $where));
    }

    public function test_can_open(): void
    {
        $me = $this->player();
        $officer = $this->fixture->addParkOfficer($this->park);
        $stranger = $this->player('stranger');
        $model = new Model_Regalia();

        $this->assertTrue($model->can_open($me, $me));
        $this->assertTrue($model->can_open($officer, $me));
        $this->assertFalse($model->can_open($stranger, $me));
        $this->assertFalse($model->can_open(0, $me));
    }

    /**
     * The player profile asks whether to show its Regalia entry on every view;
     * a failing regalia read (tables not deployed, a dropped connection) must
     * hide the entry, never break the profile.
     */
    public function test_player_profile_entry_survives_a_failing_regalia_read(): void
    {
        $controller = (new ReflectionClass(Controller_Player::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(Controller_Player::class, 'regaliaEntry');
        $this->assertFalse($method->isPublic(), 'not a route');

        $controller->Regalia = new class () {
            public function can_open(int $uid, int $playerId): bool
            {
                throw new RuntimeException('read failed: SELECT 1 FROM ork_regalia_assignment');
            }
        };
        $this->assertFalse($method->invoke($controller, 5, 6));

        $controller->Regalia = new class () {
            public function can_open(int $uid, int $playerId): bool
            {
                return $uid === $playerId;
            }
        };
        $this->assertTrue($method->invoke($controller, 6, 6));
        $this->assertFalse($method->invoke($controller, 0, 6), 'logged out');
    }

    /**
     * The kingdom page's coordinator panel: shown only when the viewer gets a
     * list (null means they may not manage coordinators), and a failing regalia
     * read hides the panel instead of breaking the kingdom page.
     */
    public function test_kingdom_coordinator_panel_is_for_managers_and_never_breaks_the_page(): void
    {
        $controller = (new ReflectionClass(Controller_Kingdom::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(Controller_Kingdom::class, 'regaliaPanel');
        $this->assertFalse($method->isPublic(), 'not a route');
        $hidden = ['CanManage' => false, 'Coordinators' => []];

        // The panel, and whatever it logged while being built.
        $panel = static function (int $uid, int $kingdomId) use ($controller, $method): array {
            $log = (string) tempnam(sys_get_temp_dir(), 'regalia-log');
            $previous = ini_set('error_log', $log);
            try {
                return [$method->invoke($controller, $uid, $kingdomId), (string) file_get_contents($log)];
            } finally {
                ini_set('error_log', (string) $previous);
                unlink($log);
            }
        };

        $controller->Regalia = new class () {
            public function coordinators(int $uid, int $kingdomId): ?array
            {
                throw new RuntimeException('read failed: SELECT m.persona FROM ork_regalia_coordinator');
            }
        };
        [$result, $logged] = $panel(5, 1);
        $this->assertSame($hidden, $result);
        $this->assertStringContainsString('regalia coordinator panel failed (RuntimeException)', $logged);
        $this->assertStringNotContainsString('SELECT', $logged);

        $list = [['MundaneId' => 7, 'Persona' => 'A', 'Active' => true, 'Inactive' => '']];
        $controller->Regalia = new class ($list) {
            /** @var list<array{int, int}> */
            public array $calls = [];

            public function __construct(private array $list)
            {
            }

            public function coordinators(int $uid, int $kingdomId): ?array
            {
                $this->calls[] = [$uid, $kingdomId];

                return $uid === 5 && $kingdomId === 1 ? $this->list : null;
            }
        };
        $this->assertSame([['CanManage' => true, 'Coordinators' => $list], ''], $panel(5, 1));
        $this->assertSame([$hidden, ''], $panel(6, 1), 'not a manager');
        $this->assertSame([$hidden, ''], $panel(5, 2), 'not a manager of this kingdom');
        $this->assertSame([$hidden, ''], $panel(0, 1), 'logged out');
        $this->assertSame([[5, 1], [6, 1], [5, 2]], $controller->Regalia->calls, 'nothing is read for a logged-out viewer');

        // A manager of a kingdom with nobody appointed still gets the panel.
        $controller->Regalia = new class () {
            public function coordinators(int $uid, int $kingdomId): ?array
            {
                return [];
            }
        };
        $this->assertSame([['CanManage' => true, 'Coordinators' => []], ''], $panel(5, 1));
    }

    /** A coordinator appointed while suspended is shown as inactive straight away. */
    public function test_adding_a_suspended_coordinator_says_it_grants_nothing_yet(): void
    {
        $officer = $this->fixture->addKingdomOfficer($this->kingdom, $this->park);
        $appointee = $this->player('coord');
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET suspended = 1 WHERE mundane_id = {$appointee}");

        $this->assertSame(
            ['status' => 0, 'active' => false, 'inactive' => 'standing'],
            $this->call($officer, 'addcoordinator', (string) $this->kingdom, ['MundaneId' => (string) $appointee])
        );
    }

    /** A failing read on either page shows a plain message: no SQL, no stack. */
    public function test_regalia_pages_survive_a_failing_read(): void
    {
        $failing = new class () {
            public function view(int $viewer, int $playerId): array
            {
                throw new RuntimeException('read failed: SELECT silhouette, unit FROM ork_regalia_profile');
            }

            public function work_for(int $uid): array
            {
                throw new RuntimeException('read failed: SELECT a.assignment_id FROM ork_regalia_assignment');
            }

            public function pieces(): array
            {
                return RegaliaCatalog::PIECES;
            }
        };
        $errorLog = ini_set('error_log', '/dev/null');
        try {
            foreach (['profile' => '5', 'work' => null] as $action => $id) {
                $controller = $this->controller(Controller_Regalia::class, 5);
                $controller->Regalia = $failing;
                $controller->$action($id);

                $this->assertNotSame('', $controller->data['Error'] ?? '', $action);
                $this->assertArrayNotHasKey('Regalia', $controller->data, $action);
                $this->assertArrayNotHasKey('Work', $controller->data, $action);
                $html = $this->render($controller);
                $this->assertStringContainsString(htmlspecialchars($controller->data['Error']), $html, $action);
                $this->assertStringNotContainsString('SELECT', $html, $action);
                $this->assertStringNotContainsString('ork_regalia', $html, $action);
            }
        } finally {
            ini_set('error_log', (string) $errorLog);
        }
    }

    /** The base Model would forward any name to the domain; view() must stay the only read path. */
    public function test_model_forwards_only_declared_methods(): void
    {
        $model = new Model_Regalia();
        // Nor through the domain proxy the base constructor leaves on the model.
        $this->assertFalse(isset($model->Regalia));
        $this->assertFalse(property_exists($model, 'Regalia'));
        foreach (['load', 'mergePlayers', 'endAllForLegend', 'syncLines', 'moveItems'] as $method) {
            try {
                $model->$method(1);
                $this->fail($method . ' was forwarded to the domain');
            } catch (BadMethodCallException $e) {
                $this->assertStringContainsString($method, $e->getMessage());
            }
        }
    }

    public function test_owner_profile_page(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        Regalia::addMaker($me, $maker);
        Regalia::save($me, $me, ['Fields' => ['sash_loop' => '60']]);

        $page = $this->page($me, 'profile', (string) $me);

        $this->assertSame('../revised-frontend/Regalia_profile.tpl', $page->template);
        $this->assertTrue($page->data['no_index']);
        $this->assertSame('owner', $page->data['Regalia']['Access']['Level']);
        $this->assertSame($me, $page->data['Regalia']['Player']['MundaneId']);
        $this->assertSame($this->kingdom, $page->data['Regalia']['Player']['KingdomId']);
        $this->assertSame([$maker], array_column($page->data['Makers'], 'MundaneId'));
        $this->assertArrayNotHasKey('Assignments', $page->data);
        $html = $this->render($page);
        $this->assertStringContainsString('data-measure="sash_loop"', $html);
        $this->assertStringContainsString('<strong>60 in</strong>', $html);
        $this->assertStringNotContainsString('rg-assignments', $html);
        $this->assertSame(RegaliaCatalog::fields(), $page->data['Fields']);
        $this->assertSame(RegaliaCatalog::PIECES, $page->data['Pieces']);
        $this->assertSame(RegaliaCatalog::MEASURES, $page->data['Measures']);
        $this->assertSame(RegaliaCatalog::SILHOUETTES, $page->data['Silhouettes']);
        $this->assertSame(Regalia::MAX_TEXT_CHARS, $page->data['MaxTextChars']);
    }

    /** A player whose own sizes cannot be read is told nothing was lost, and can try again. */
    public function test_owner_is_told_nothing_was_lost_when_the_page_cannot_load(): void
    {
        $failing = new class () {
            public function view(int $viewer, int $playerId): array
            {
                throw new RuntimeException('read failed: SELECT 1');
            }
        };
        $errorLog = ini_set('error_log', '/dev/null');
        try {
            foreach ([5 => true, 6 => false] as $playerId => $own) {
                $controller = $this->controller(Controller_Regalia::class, 5);
                $controller->Regalia = $failing;
                $controller->profile((string) $playerId);
                $this->assertSame($own, str_contains($this->render($controller), 'Nothing has been lost.'));
            }
        } finally {
            ini_set('error_log', (string) $errorLog);
        }
    }

    public function test_officer_and_maker_profile_pages(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        $officer = $this->fixture->addParkOfficer($this->park);
        Regalia::addMaker($me, $this->player('picked'));
        Regalia::save($me, $me, ['Fields' => ['sash_loop' => '60', 'chest' => '40']]);
        Regalia::assign($officer, $me, $maker, 'sash');

        $officers = $this->page($officer, 'profile', (string) $me);
        $this->assertSame('../revised-frontend/Regalia_sheet.tpl', $officers->template);
        $html = $this->render($officers);
        $this->assertStringContainsString('data-measure="sash_loop"', $html);
        $this->assertStringContainsString('id="rg-assignments"', $html);
        $this->assertSame([$maker], array_column($officers->data['Assignments'], 'MakerId'));
        $this->assertArrayNotHasKey('Makers', $officers->data);

        $makers = $this->page($maker, 'profile', (string) $me);
        $this->assertSame('../revised-frontend/Regalia_sheet.tpl', $makers->template);
        $html = $this->render($makers);
        $this->assertStringNotContainsString('id="rg-assignments"', $html);
        $this->assertStringNotContainsString('data-measure="chest"', $html);
        $this->assertSame(['sash_loop'], array_keys($makers->data['Regalia']['Values']));
        $this->assertArrayNotHasKey('Assignments', $makers->data);
        $this->assertArrayNotHasKey('Makers', $makers->data);
    }

    public function test_owner_who_is_an_officer_sees_no_assignments(): void
    {
        $officer = $this->fixture->addParkOfficer($this->park);
        $page = $this->page($officer, 'profile', (string) $officer);

        $this->assertSame('owner', $page->data['Regalia']['Access']['Level']);
        $this->assertArrayNotHasKey('Assignments', $page->data);
    }

    public function test_profile_page_refuses_a_stranger_and_a_bad_route(): void
    {
        $me = $this->player();
        $stranger = $this->player('stranger');
        Regalia::save($me, $me, ['Fields' => ['sash_loop' => '60']]);

        foreach ([[$stranger, (string) $me], [$me, $me . '/extra'], [$me, null]] as [$viewer, $id]) {
            $page = $this->page($viewer, 'profile', $id);
            $this->assertNotSame('', $page->data['Error']);
            foreach (['Regalia', 'Makers', 'Assignments'] as $key) {
                $this->assertArrayNotHasKey($key, $page->data);
            }
            $this->assertStringContainsString(htmlspecialchars($page->data['Error']), $this->render($page));
        }
    }

    public function test_work_page_and_escaped_headings(): void
    {
        $me = $this->player();
        $maker = $this->player('maker');
        $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'mundane SET persona = ? WHERE mundane_id = ?')
            ->execute(['<b>Sir</b>', $me]);
        Regalia::addMaker($me, $maker);
        $officer = $this->fixture->addParkOfficer($this->park);
        $assigned = Regalia::assign($officer, $me, $maker, 'belt');
        $this->assertSame(0, $assigned['Status']);

        $work = $this->page($maker, 'work', null);
        $this->assertSame('../revised-frontend/Regalia_work.tpl', $work->template);
        $this->assertTrue($work->data['no_index']);
        $this->assertSame($maker, $work->data['ViewerId']);
        $this->assertSame([$me], array_column($work->data['Work']['PickedBy'], 'MundaneId'));
        $html = $this->render($work);
        $this->assertStringContainsString('&lt;b&gt;Sir&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>', $html);
        // The sheet opens on the assigned piece; the row can be marked done.
        $this->assertStringContainsString('Regalia/profile/' . $me . '#piece-belt', $html);
        $this->assertMatchesRegularExpression('/data-assignment-id="' . $assigned['AssignmentId'] . '"/', $html);
        $this->assertStringContainsString('Mark piece done', $html);
        $this->assertStringContainsString('Regalia/profile/' . $maker, $html, 'their own regalia page');

        // Nothing to show: both empty states.
        $empty = $this->render($this->page($this->player('idle'), 'work', null));
        $this->assertStringContainsString('Nothing is assigned to you right now.', $empty);
        $this->assertStringContainsString('No one has picked you as a maker yet.', $empty);

        $profile = $this->page($me, 'profile', (string) $me);
        $this->assertStringNotContainsString('<b>', $profile->data['page_title']);
        $html = $this->render($profile);
        $this->assertStringContainsString('&lt;b&gt;Sir&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    private function player(string $suffix = 'wearer'): int
    {
        $id = $this->fixture->addPlayer($this->park, $suffix)['mundane_id'];
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET penalty_box = 0, suspended = 0 WHERE mundane_id = {$id}");

        return $id;
    }

    /** A same-site POST by $uid (0 is logged out) unless $server says otherwise. */
    private function call(int $uid, string $action, ?string $id = null, array $post = [], array $server = []): array
    {
        unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER']);
        $_SERVER = $server + ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'localhost'] + $_SERVER;
        $_SERVER['REQUEST_METHOD'] = $server['REQUEST_METHOD'] ?? 'POST';
        $_POST = $post;
        $controller = $this->controller(RegaliaAjaxHarness::class, $uid);
        try {
            $controller->$action($id);
        } catch (RegaliaAjaxReply $reply) {
            return $reply->payload;
        }
        $this->fail($action . ' did not reply');
    }

    private function page(int $uid, string $action, ?string $id): Controller_Regalia
    {
        $controller = $this->controller(Controller_Regalia::class, $uid);
        $controller->$action($id);

        return $controller;
    }

    private function controller(string $class, int $uid): Controller
    {
        $controller = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $controller->session = $uid > 0 ? (object) ['user_id' => $uid] : new stdClass();
        $controller->data = [];
        $controller->Regalia = new Model_Regalia();

        return $controller;
    }

    private function render(Controller_Regalia $page): string
    {
        return (static function (string $tpl, array $data): string {
            extract($data);
            ob_start();
            include $tpl;

            return (string) ob_get_clean();
        })(DIR_UI . 'template/revised-frontend/' . basename($page->template ?: 'Regalia_profile.tpl'), $page->data);
    }
}
