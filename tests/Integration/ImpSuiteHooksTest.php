<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ImpSuite's cross-module hooks (imp_suite_hooks.php): the takedown push, the
 * park-transfer loop through ImpAccess::onParkTransferred() and
 * finishParkMove(), profile links and the event page's Promote rows.
 * Org tree: kingdom K with park Y; kingdom K2 is where Y moves. Providers are
 * fakes set through ImpSuite::setProviders() and reset in tearDown.
 */
final class ImpSuiteHooksTest extends TestCase
{
    use ImpOrgFixture;

    private int $K = 0;

    private int $K2 = 0;

    private int $Y = 0;

    /** Park officer of Y (a manager of [K,Y]). */
    private int $yOfficer = 0;

    /** Member at [K,Y]. */
    private int $memberY = 0;

    /** No IMP role anywhere. */
    private int $stranger = 0;

    /** ORK admin: the transferring admin. */
    private int $admin = 0;

    /** @var list<int> */
    private array $events = [];

    private int $prevAccessActor = 0;

    private int $prevSuiteActor = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('impHkK');
        $this->K2 = $this->kingdom('impHkK2');
        $this->Y = $this->park($this->K, 'impHkY');
        $this->yOfficer = $this->player('impHkYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('impHkM', $this->Y, $this->K);
        $this->stranger = $this->player('impHkS', $this->Y, $this->K);
        $this->admin = $this->player('impHkA', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->impEnable($this->K);
        $this->impEnable($this->K2);
        $this->prevAccessActor = Ork3::$Lib->impaccess->actor();
        $this->prevSuiteActor = Ork3::$Lib->impsuite->actor();
        Ork3::$Lib->impaccess->setActor($this->admin);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        if (isset($this->pdo)) {
            Ork3::$Lib->impaccess->setActor($this->prevAccessActor);
            Ork3::$Lib->impsuite->setActor($this->prevSuiteActor);
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $pk = implode(',', array_map('intval', $this->fx['park'] ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND (by_whom_id IN ({$m}) OR entity_id IN ({$pk}))");
            foreach ($this->events as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int) $id);
            }
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Takedown push
    // -----------------------------------------------------------------------

    public function testTakedownPushReachesEveryProviderAndNeverBlocks(): void
    {
        $seen = new ArrayObject();
        ImpSuite::setProviders([
            'planner' => new class ($seen) {
                public function __construct(public ArrayObject $s)
                {
                }

                public function suitePhotoStatus(int $id, string $st): void
                {
                    $this->s[] = [$id, $st];
                }
            },
            'print' => new class () {
                public function suitePhotoStatus(int $id, string $st): void
                {
                    throw new RuntimeException('boom');
                }
            },
        ]);
        $this->grantMember($this->K, $this->Y, $this->memberY);
        $photoId = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $r = $this->takedownAs($this->memberY)->request($photoId, 'minor', '');      // a hide reason
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame([[$photoId, 'hidden']], $seen->getArrayCopy());
    }

    public function testANonHidingReportPushesNothing(): void
    {
        $seen = $this->recordingPlanner();
        $this->grantMember($this->K, $this->Y, $this->memberY);
        $photoId = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $this->assertSame(0, $this->takedownAs($this->memberY)->request($photoId, 'inappropriate', '')['Status']);
        $this->assertSame([], $seen->getArrayCopy());
    }

    public function testDirectRemovalAndDecisionsPushThePhotosNewStatus(): void
    {
        $seen = $this->recordingPlanner();
        $this->grantMember($this->K, $this->Y, $this->memberY);
        $removed = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $this->assertSame(0, $this->takedownAs($this->yOfficer)->direct($removed, 'inappropriate', 'Gone')['Status']);
        $this->assertSame([[$removed, 'removed']], $seen->getArrayCopy());

        $back = $this->makePhoto($this->K, $this->Y, $this->memberY);
        $t = $this->takedownAs($this->memberY)->request($back, 'minor', '');
        $this->assertSame(0, $t['Status']);
        $d = $this->takedownAs($this->yOfficer)->decide((int) $t['TakedownId'], 'reinstate', 'Checked: everyone is an adult.');
        $this->assertSame(0, $d['Status'], (string) $d['Error']);
        $this->assertSame([[$removed, 'removed'], [$back, 'hidden'], [$back, 'active']], $seen->getArrayCopy());
    }

    // -----------------------------------------------------------------------
    // Park transfer
    // -----------------------------------------------------------------------

    public function testAProviderFailureRollsEveryMarketingRowBack(): void
    {
        ImpSuite::setProviders(['print' => new class () {
            public function suiteParkRows(int $p, int $k): int
            {
                return 1;
            }

            public function suiteParkTransferred(int $p, int $k): bool
            {
                return false;
            }
        }]);
        $this->grantMember($this->K, $this->Y, $this->memberY);
        $this->mark($this->K, $this->Y);
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertNotSame(0, $r['Status']);
        $this->assertSame(
            "The park's Marketing data couldn't be moved. Open Marketing → Team for this park to finish the move.",
            $r['Error']
        );
        $this->assertSame($this->K, $this->memberRowKingdom($this->Y, $this->memberY));   // IMP's own rows did not move
        $this->assertSame(1, $this->markCount($this->Y), 'the mark delete rolled back too');
    }

    public function testAProviderThatThrowsWhileCountingFailsTheMoveWithoutAnException(): void
    {
        ImpSuite::setProviders(['print' => new class () {
            public function suiteParkRows(int $p, int $k): int
            {
                throw new RuntimeException('boom');
            }

            public function suiteParkTransferred(int $p, int $k): bool
            {
                return true;
            }
        }]);
        $this->grantMember($this->K, $this->Y, $this->memberY);
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);      // must not throw
        $this->assertSame(1, $r['Status']);
        $this->assertSame($this->K, $this->memberRowKingdom($this->Y, $this->memberY));
    }

    public function testAProviderThatThrowsWhileMovingRollsBack(): void
    {
        ImpSuite::setProviders(['print' => new class () {
            public function suiteParkRows(int $p, int $k): int
            {
                return 0;
            }

            public function suiteParkTransferred(int $p, int $k): bool
            {
                throw new RuntimeException('boom');
            }
        }]);
        $this->grantMember($this->K, $this->Y, $this->memberY);
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(1, $r['Status']);
        $this->assertSame($this->K, $this->memberRowKingdom($this->Y, $this->memberY));
    }

    public function testParkTransferDeletesTheParksScopeMarks(): void
    {
        ImpSuite::setProviders(['planner' => null, 'print' => null, 'press' => null, 'brand' => null]);
        $this->mark($this->K, $this->Y);
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(1, $r['Marks']);
        $this->assertSame(0, $r['Modules']);
        $this->assertSame(0, $this->markCount($this->Y));
    }

    public function testFinishParkMoveOnAParkThatNeverMovedKeepsItsLiveMarks(): void
    {
        ImpSuite::setProviders(['planner' => null, 'print' => null, 'press' => null, 'brand' => null]);
        $this->mark($this->K, $this->Y);
        $r = $this->accessAs($this->yOfficer)->finishParkMove($this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame([0, 0, 0, 0, 0], [$r['Photos'], $r['Members'], $r['Shares'], $r['Marks'], $r['Modules']]);
        $this->assertSame(1, $this->markCount($this->Y));
        $this->assertSame(0, $this->parkTransferAudits($this->Y));
    }

    public function testParkTransferKeepsAMarkAlreadyUnderTheNewKingdom(): void
    {
        ImpSuite::setProviders(['planner' => null, 'print' => null, 'press' => null, 'brand' => null]);
        $this->mark($this->K, $this->Y);
        $this->mark($this->K2, $this->Y);
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(1, $r['Marks']);
        $this->assertSame(1, $this->markCount($this->Y));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_scope_mark WHERE park_id = {$this->Y} AND kingdom_id = {$this->K2}"));
    }

    public function testAParkWithOnlyProviderRowsStillMoves(): void
    {
        $calls = new ArrayObject();
        ImpSuite::setProviders(['print' => new class ($calls) {
            public function __construct(public ArrayObject $c)
            {
            }

            public function suiteParkRows(int $p, int $k): int
            {
                return 3;
            }

            public function suiteParkTransferred(int $p, int $k): bool
            {
                $this->c[] = [$p, $k];
                return true;
            }
        }]);
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame([[$this->Y, $this->K2]], $calls->getArrayCopy());
        $this->assertSame(3, $r['Modules']);
        $this->assertSame([0, 0, 0, 0], [$r['Photos'], $r['Members'], $r['Shares'], $r['Marks']]);
    }

    public function testParkRowsSumsEveryShippedProvider(): void
    {
        $rows = static fn (int $n): object => new class ($n) {
            public function __construct(private int $n)
            {
            }

            public function suiteParkRows(int $p, int $k): int
            {
                return $this->n;
            }
        };
        ImpSuite::setProviders(['planner' => $rows(2), 'print' => $rows(5), 'press' => null, 'brand' => new stdClass()]);
        $this->assertSame(7, Ork3::$Lib->impsuite->parkRows($this->Y, $this->K2));
    }

    public function testFinishParkMoveMovesEveryRowOnceTheProviderWorks(): void
    {
        $failing = new class () {
            public function suiteParkRows(int $p, int $k): int
            {
                return 1;
            }

            public function suiteParkTransferred(int $p, int $k): bool
            {
                return false;
            }
        };
        $this->grantMember($this->K, $this->Y, $this->memberY);
        $this->makePhoto($this->K, $this->Y, $this->memberY);
        $this->mark($this->K, $this->Y);
        // The park row already names K2 (Park::TransferPark committed it); the hook failed.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "park SET kingdom_id = {$this->K2} WHERE park_id = {$this->Y}");
        ImpSuite::setProviders(['print' => $failing]);
        $this->assertSame(1, Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2)['Status']);
        $this->assertSame($this->K, $this->memberRowKingdom($this->Y, $this->memberY));

        // Rows of its own until it has moved them; none after.
        $moved = new ArrayObject();
        ImpSuite::setProviders(['planner' => null, 'press' => null, 'brand' => null, 'print' => new class ($moved) {
            public function __construct(public ArrayObject $moved)
            {
            }

            public function suiteParkRows(int $p, int $k): int
            {
                return count($this->moved) > 0 ? 0 : 1;
            }

            public function suiteParkTransferred(int $p, int $k): bool
            {
                $this->moved[] = [$p, $k];
                return true;
            }
        }]);
        // A mark left under the old kingdom is orphaned; one under the new kingdom is live.
        $this->mark($this->K2, $this->Y);
        $yOfficer = $this->accessAs($this->yOfficer);
        $r = $yOfficer->finishParkMove($this->Y);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(1, $r['Members']);
        $this->assertSame(1, $r['Photos']);
        $this->assertSame(1, $r['Marks']);
        $this->assertSame(1, $r['Modules']);
        $this->assertSame($this->K2, $this->memberRowKingdom($this->Y, $this->memberY));
        $this->assertSame(1, $this->markCount($this->Y));
        $audits = $this->parkTransferAudits($this->Y);

        $again = $yOfficer->finishParkMove($this->Y);
        $this->assertSame(0, $again['Status'], (string) $again['Error']);
        $this->assertSame(
            [0, 0, 0, 0, 0],
            [$again['Photos'], $again['Members'], $again['Shares'], $again['Marks'], $again['Modules']]
        );
        $this->assertCount(1, $moved, 'the no-op call must not run the move again');
        $this->assertSame(1, $this->markCount($this->Y));
        $this->assertSame($audits, $this->parkTransferAudits($this->Y), 'the no-op call writes no audit row');

        $this->assertSame(3, $this->accessAs($this->memberY)->finishParkMove($this->Y)['Status']);
        $this->assertSame(3, $this->accessAs($this->stranger)->finishParkMove($this->Y)['Status']);
        $this->assertSame(1, $yOfficer->finishParkMove(999999999)['Status']);
    }

    public function testHooksRunProvidersAsTheTransferringAdminAndRestoreTheirActor(): void
    {
        $provider = new class () {
            use ImpDb;

            public int $seenCounting = -1;

            public int $seenMoving = -1;

            public function suiteParkRows(int $p, int $k): int
            {
                $this->seenCounting = $this->actor();
                return 1;
            }

            public function suiteParkTransferred(int $p, int $k): bool
            {
                $this->seenMoving = $this->actor();
                return true;
            }
        };
        $provider->setActor(777);
        ImpSuite::setProviders(['print' => $provider]);
        Ork3::$Lib->impsuite->setActor(555);
        $access = $this->accessAs($this->yOfficer);
        $r = $access->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame($this->yOfficer, $provider->seenCounting);
        $this->assertSame($this->yOfficer, $provider->seenMoving);
        $this->assertSame(777, $provider->actor(), "the provider's actor is restored");
        $this->assertSame(555, Ork3::$Lib->impsuite->actor(), "the suite's actor is restored");
    }

    // -----------------------------------------------------------------------
    // Event actions and profile links
    // -----------------------------------------------------------------------

    public function testEventActionsListOnlyShippedModulesForAMemberOfTheHost(): void
    {
        $this->grantMember($this->K, $this->Y, $this->memberY);
        ImpSuite::setProviders(['planner' => null, 'print' => null]);
        $a = $this->suiteAs($this->memberY)->eventActions($this->eventAt($this->K, $this->Y, 'published'));
        $this->assertSame(['post'], array_column($a, 'Key'));
        $this->assertSame([], $this->suiteAs($this->stranger)->eventActions($this->eventAt($this->K, $this->Y, 'published')));
        $this->assertSame([], $this->suiteAs($this->memberY)->eventActions($this->eventAt($this->K, $this->Y, 'draft')));
    }

    public function testEventActionsForAManagerListEveryShippedModuleInOrder(): void
    {
        ImpSuite::setProviders(['planner' => new stdClass(), 'print' => new stdClass()]);
        $ev = $this->eventAt($this->K, $this->Y, 'draft');
        $a = $this->suiteAs($this->yOfficer)->eventActions($ev);
        $s = 'p' . $this->Y;
        $this->assertSame([
            ['Key' => 'plan', 'Label' => 'Plan promotion', 'Icon' => 'fa-calendar-plus', 'Route' => ImpSuite::route('planner', $s, ['event' => $ev])],
            ['Key' => 'post', 'Label' => 'Make a post', 'Icon' => 'fa-wand-magic-sparkles', 'Route' => 'Imp/studio/' . $s . '&event=' . $ev],
            ['Key' => 'flyer', 'Label' => 'Make a flyer', 'Icon' => 'fa-print', 'Route' => ImpSuite::route('print', $s, ['event' => $ev, 'job' => 'event_poster'])],
        ], $a);
        $this->assertStringContainsString('&event=' . $ev, $a[0]['Route']);
        $this->assertStringContainsString('&job=event_poster', $a[2]['Route']);
    }

    public function testEventActionsUseTheKingdomScopeForAKingdomEventAndNeedItEnabled(): void
    {
        $kOfficer = $this->player('impHkKO', $this->Y, $this->K);
        $this->officer($kOfficer, AUTH_KINGDOM, $this->K, AUTH_CREATE);
        ImpSuite::setProviders(['planner' => null, 'print' => null]);
        $ev = $this->eventAt($this->K, 0, 'published');
        $this->assertSame([['Key' => 'post', 'Label' => 'Make a post', 'Icon' => 'fa-wand-magic-sparkles',
            'Route' => 'Imp/studio/k' . $this->K . '&event=' . $ev]], $this->suiteAs($kOfficer)->eventActions($ev));
        $this->assertSame([], $this->suiteAs($this->memberY)->eventActions($ev), 'a park member has no role at the kingdom');

        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $this->K);
        $this->assertSame([], $this->suiteAs($kOfficer)->eventActions($ev), 'Marketing off');
        $this->assertSame([], $this->suiteAs($kOfficer)->eventActions(999999999), 'unknown event');
    }

    public function testProfileLinksMergeProviderRowsWithoutAnActor(): void
    {
        $press = new class () {
            public array $args = [];

            public function suiteProfileLinks(int $k, int $p, int $uid): array
            {
                $this->args = [$k, $p, $uid];
                return [
                    ['Key' => 'press', 'Label' => 'Press', 'Icon' => 'fa-newspaper', 'Route' => 'ImpPress/kit/p1'],
                    ['Label' => 'No key', 'Icon' => 'fa-x', 'Route' => 'x'],
                    ['Key' => 'downloads', 'Label' => 'Downloads', 'Icon' => 'fa-download', 'Route' => 'ImpPress/downloads/p1', 'Extra' => 1],
                ];
            }
        };
        $brand = new class () {
            public function suiteProfileLinks(int $k, int $p, int $uid): array
            {
                return [['Key' => 'brand', 'Label' => 'Brand', 'Icon' => 'fa-palette', 'Route' => 'ImpBrand/public/p1'], 'junk'];
            }
        };
        ImpSuite::setProviders(['press' => $press, 'brand' => $brand]);
        $suite = new ImpSuite();       // no actor
        $links = $suite->profileLinks($this->K, $this->Y, 0);
        $this->assertSame(['press', 'downloads', 'brand'], array_column($links, 'Key'));
        $this->assertSame(['Key', 'Label', 'Icon', 'Route'], array_keys($links[1]));
        $this->assertSame([$this->K, $this->Y, 0], $press->args);

        ImpSuite::setProviders(['press' => null, 'brand' => $brand]);
        $this->assertSame(['brand'], array_column($suite->profileLinks($this->K, $this->Y, 0), 'Key'));
        ImpSuite::setProviders(['press' => null, 'brand' => null]);
        $this->assertSame([], $suite->profileLinks($this->K, $this->Y, 0));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function recordingPlanner(): ArrayObject
    {
        $seen = new ArrayObject();
        ImpSuite::setProviders(['planner' => new class ($seen) {
            public function __construct(public ArrayObject $s)
            {
            }

            public function suitePhotoStatus(int $id, string $st): void
            {
                $this->s[] = [$id, $st];
            }
        }, 'print' => null, 'press' => null, 'brand' => null]);
        return $seen;
    }

    private function grantMember(int $k, int $p, int $uid): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at) VALUES (?, ?, ?, 'member', 0, NOW())")
            ->execute([$k, $p, $uid]);
    }

    private function memberRowKingdom(int $p, int $uid): int
    {
        return (int) $this->scalar('SELECT kingdom_id FROM ' . DB_PREFIX . "imp_member WHERE park_id = {$p} AND mundane_id = {$uid}");
    }

    private function mark(int $k, int $p): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_scope_mark (kingdom_id, park_id, mundane_id, mark, detail, marked_at) VALUES (?, ?, ?, 'team_reviewed', '', NOW())")
            ->execute([$k, $p, $this->yOfficer]);
    }

    private function parkTransferAudits(int $p): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::parkTransferred%' AND entity_id = {$p}");
    }

    private function markCount(int $p): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_scope_mark WHERE park_id = {$p}");
    }

    /** An active photo owned by [k,p] (a row only; no files). */
    private function makePhoto(int $k, int $p, int $uploader): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_photo
            (owner_kingdom_id, owner_park_id, uploader_id, title, description, release_version, credit_required,
             photographer_is_uploader, photographer_credit, attested_at, width, height, file_key, status, created_at, updated_at)
            VALUES (?, ?, ?, 'Hooks', '', 'amr-1.0', 0, 0, 'Lens', NOW(), 10, 10, ?, 'active', NOW(), NOW())")
            ->execute([$k, $p, $uploader, md5(random_bytes(8))]);
        return (int) $this->pdo->lastInsertId();
    }

    private function eventAt(int $k, int $p, string $status): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "event (kingdom_id, park_id, mundane_id, unit_id, name, status) VALUES (?, ?, 0, 0, 'T11SHARE hooks event', ?)")
            ->execute([$k, $p, $status]);
        return $this->events[] = (int) $this->pdo->lastInsertId();
    }

    private function takedownAs(int $uid): ImpTakedown
    {
        $t = new ImpTakedown();
        $t->setActor($uid);
        return $t;
    }

    private function accessAs(int $uid): ImpAccess
    {
        $a = new ImpAccess();
        $a->setActor($uid);
        return $a;
    }

    private function suiteAs(int $uid): ImpSuite
    {
        $s = new ImpSuite();
        $s->setActor($uid);
        return $s;
    }
}
