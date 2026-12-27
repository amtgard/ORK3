<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Park transfer across every module (Task 88; spec §7.9, §11 "Contract
 * tests"): a park with rows in IMP itself, Brand, Print Studio, the Press
 * Kit and the Planner moves whole into its new kingdom through
 * ImpAccess::onParkTransferred() with the real providers; one failing
 * provider (a false or a throw) rolls every Marketing row back without an
 * exception, and finishParkMove() then moves every row once the real
 * providers are back.
 *
 * Org tree: kingdoms K and K2 (IMP on in both); Y is a park of K that moves
 * to K2, Z a park of K that stays.
 */
final class ImpSuiteTransferTest extends TestCase
{
    use ImpBrandFixture;
    use ImpPrintFixture;
    use ImpPressFixture;
    use ImpPlanFixture;

    /** Park-keyed tables => [kingdom column, park column]. */
    private const PARK_ROWS = [
        'imp_photo' => ['owner_kingdom_id', 'owner_park_id'],
        'imp_album' => ['kingdom_id', 'park_id'],
        'imp_member' => ['kingdom_id', 'park_id'],
        'imp_brand' => ['kingdom_id', 'park_id'],
        'imp_brand_mark' => ['kingdom_id', 'park_id'],
        'imp_brand_log' => ['kingdom_id', 'park_id'],
        'imp_design' => ['kingdom_id', 'park_id'],
        'imp_press_kit' => ['kingdom_id', 'park_id'],
        'imp_press_item' => ['kingdom_id', 'park_id'],
        'imp_press_hide' => ['kingdom_id', 'park_id'],
        'imp_plan_setting' => ['kingdom_id', 'park_id'],
        'imp_plan_channel' => ['kingdom_id', 'park_id'],
        'imp_plan_campaign' => ['kingdom_id', 'park_id'],
        'imp_plan_item' => ['kingdom_id', 'park_id'],
        'imp_plan_series' => ['kingdom_id', 'park_id'],
        'imp_plan_log' => ['kingdom_id', 'park_id'],
    ];

    private int $K = 0;
    private int $K2 = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $admin = 0;
    private int $yOfficer = 0;
    private int $memberY = 0;
    private int $zItem = 0;

    private int $prevAccessActor = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        ImpSuite::setProviders(null);
        $this->K = $this->kingdom('sTrK');
        $this->K2 = $this->kingdom('sTrK2');
        $this->Y = $this->park($this->K, 'sTrY');
        $this->Z = $this->park($this->K, 'sTrZ');
        $this->impEnable($this->K);
        $this->impEnable($this->K2);
        $this->admin = $this->player('sTrAdm', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->yOfficer = $this->player('sTrYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->memberY = $this->player('sTrMY', $this->Y, $this->K);
        $this->impMember($this->K, $this->Y, $this->memberY);
        $this->prevAccessActor = Ork3::$Lib->impaccess->actor();

        $this->seedEveryModule($this->K, $this->Y);
        $this->zItem = $this->planItem($this->K, $this->Z, $this->memberY, ['title' => 'Stays at Z']);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        if (isset($this->pdo)) {
            Ork3::$Lib->impaccess->setActor($this->prevAccessActor);
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $pk = implode(',', array_map('intval', $this->fx['park'] ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND (by_whom_id IN ({$m}) OR entity_id IN ({$pk}))");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_press_hide WHERE park_id IN ({$pk})");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_plan_campaign WHERE park_id IN ({$pk})");
        }
        $this->impBrandCleanup();
        $this->printCleanup();
        $this->pressCleanup();
        $this->planCleanup();
        if (isset($this->pdo)) {
            $this->tearDownFixture();
        }
    }

    public function testAParkWithRowsInEveryModuleMovesWhole(): void
    {
        $before = $this->rowsUnder($this->K, $this->Y);
        foreach (self::PARK_ROWS as $table => $_) {
            $this->assertGreaterThan(0, $before[$table], $table . ' has a row to move');
        }
        $this->assertSame(1, $this->markCount($this->Y));
        $this->assertGreaterThan(0, Ork3::$Lib->impsuite->parkRows($this->Y, $this->K2), 'every module counts its rows');

        $this->parkNowIn($this->Y, $this->K2);
        $r = $this->accessAs($this->admin)->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(1, $r['Photos']);
        $this->assertSame(1, $r['Albums']);
        $this->assertSame(1, $r['Members']);
        $audit = (string) $this->pdo->query('SELECT CONCAT_WS(\' \', prior_state, post_state) FROM ' . DB_PREFIX . "danger_audit
            WHERE method_call = 'Imp::parkTransferred' AND entity_id = {$this->Y} ORDER BY danger_audit_id DESC LIMIT 1")->fetchColumn();
        $this->assertStringContainsString('albums', $audit);
        $this->assertSame(1, $r['Marks']);

        $after = $this->rowsUnder($this->K2, $this->Y);
        foreach (self::PARK_ROWS as $table => $_) {
            $this->assertSame($before[$table], $after[$table], $table . ': every row follows the park');
            $this->assertSame(0, $this->rowsUnder($this->K, $this->Y)[$table], $table . ': nothing is left under the old kingdom');
        }
        $this->assertSame(0, $this->markCount($this->Y), "the park's scope marks are deleted");
        $this->assertSame(0, Ork3::$Lib->impsuite->parkRows($this->Y, $this->K2), 'no module has rows left to move');
        $this->assertSame($this->K, $this->itemKingdom($this->zItem), 'a sibling park stays put');
        $this->assertGreaterThan(0, $r['Modules']);
    }

    public function testOneProviderFailureRollsEveryMarketingRowBackAndTheMoveCanBeFinished(): void
    {
        $before = $this->rowsUnder($this->K, $this->Y);
        $this->parkNowIn($this->Y, $this->K2);
        // The Press Kit runs after the Planner and Print Studio: their updates must roll back too.
        ImpSuite::setProviders(['press' => $this->refusingProvider()]);
        $r = $this->accessAs($this->admin)->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(1, $r['Status']);
        $this->assertSame(
            "The park's Marketing data couldn't be moved. Open Marketing → Team for this park to finish the move.",
            $r['Error']
        );
        $this->assertSame($before, $this->rowsUnder($this->K, $this->Y), 'nothing moved in any module');
        $this->assertSame(1, $this->markCount($this->Y));

        ImpSuite::setProviders(null);
        $done = $this->accessAs($this->yOfficer)->finishParkMove($this->Y);
        $this->assertSame(0, $done['Status'], (string) $done['Error']);
        $this->assertSame($before, $this->rowsUnder($this->K2, $this->Y), 'finishParkMove moves every row');
        $this->assertSame(0, $this->markCount($this->Y));
        $this->assertSame(0, Ork3::$Lib->impsuite->parkRows($this->Y, $this->K2));
    }

    public function testAProviderThatThrowsRollsEveryRowBackWithoutAnException(): void
    {
        $before = $this->rowsUnder($this->K, $this->Y);
        $this->parkNowIn($this->Y, $this->K2);
        ImpSuite::setProviders(['brand' => new class () {
            public function suiteParkRows(int $p, int $k): int
            {
                return 1;
            }

            public function suiteParkTransferred(int $p, int $k): bool
            {
                throw new RuntimeException('boom');
            }
        }]);
        $r = $this->accessAs($this->admin)->onParkTransferred($this->Y, $this->K2);   // must not throw
        $this->assertSame(1, $r['Status']);
        $this->assertSame($before, $this->rowsUnder($this->K, $this->Y));
        $this->assertSame(1, $this->markCount($this->Y));

        ImpSuite::setProviders(null);
        $this->assertSame(0, $this->accessAs($this->yOfficer)->finishParkMove($this->Y)['Status']);
        $this->assertSame($before, $this->rowsUnder($this->K2, $this->Y));
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** One row (or more) in every park-keyed Marketing table at [k,p], and one scope mark. */
    private function seedEveryModule(int $k, int $p): void
    {
        $px = DB_PREFIX;
        $now = date('Y-m-d H:i:s');
        // IMP itself: a photo (the membership is made in setUp) and a scope mark.
        $this->pdo->prepare("INSERT INTO {$px}imp_photo
            (owner_kingdom_id, owner_park_id, uploader_id, title, description, release_version, credit_required,
             photographer_is_uploader, photographer_credit, attested_at, width, height, file_key, status, created_at, updated_at)
            VALUES (?, ?, ?, 'Transfer', '', 'amr-1.0', 0, 0, 'Lens', NOW(), 10, 10, ?, 'active', NOW(), NOW())")
            ->execute([$k, $p, $this->memberY, md5(random_bytes(8))]);
        $this->pdo->prepare("INSERT INTO {$px}imp_album (kingdom_id, park_id, name, created_by, created_at, updated_at) VALUES (?, ?, 'Transfer album', ?, NOW(), NOW())")
            ->execute([$k, $p, $this->memberY]);
        $this->pdo->prepare("INSERT INTO {$px}imp_scope_mark (kingdom_id, park_id, mundane_id, mark, detail, marked_at) VALUES (?, ?, ?, 'team_reviewed', '', NOW())")
            ->execute([$k, $p, $this->yOfficer]);

        // Brand: the row, a mark, a log line.
        $this->brandSet($k, $p, ['about_one' => 'Transfer park']);
        $this->brandMark($k, $p, ['name' => 'Transfer mark']);
        $this->pdo->prepare("INSERT INTO {$px}imp_brand_log (kingdom_id, park_id, actor_id, element, summary, before_json, after_json, created_at)
                             VALUES (?, ?, ?, 'palette', 'Changed', '{}', '{}', ?)")->execute([$k, $p, $this->yOfficer, $now]);

        // Print Studio: a saved design.
        $this->printDesign($k, $p, $this->memberY, ['name' => 'Transfer flyer']);

        // Press Kit: the kit row, an item, a hide of an inherited item.
        $this->pressKitRow($k, $p);
        $this->pressItem($k, $p, ['title' => 'Transfer fact sheet']);
        $inherited = $this->pressItem($k, 0, ['title' => 'Kingdom sheet']);
        $this->pdo->prepare("INSERT INTO {$px}imp_press_hide (kingdom_id, park_id, imp_press_item_id, hidden_by, hidden_at) VALUES (?, ?, ?, ?, ?)")
            ->execute([$k, $p, $inherited, $this->yOfficer, $now]);

        // Planner: settings, a channel, a campaign, an item, a series, a log line.
        $this->pdo->prepare("INSERT INTO {$px}imp_plan_setting (kingdom_id, park_id, updated_by, updated_at) VALUES (?, ?, ?, ?)")
            ->execute([$k, $p, $this->yOfficer, $now]);
        $this->planChannel($k, $p, 'instagram', 'Instagram @transfer');
        $this->pdo->prepare("INSERT INTO {$px}imp_plan_campaign (kingdom_id, park_id, name, start_date, end_date, retro_note, created_by, created_at, updated_at)
                             VALUES (?, ?, 'Spring push', ?, ?, '', ?, ?, ?)")
            ->execute([$k, $p, date('Y-m-d'), date('Y-m-d', strtotime('+30 days')), $this->yOfficer, $now, $now]);
        $this->planItem($k, $p, $this->memberY, ['title' => 'Transfer post']);
        $this->pdo->prepare("INSERT INTO {$px}imp_plan_series (kingdom_id, park_id, rule, start_date, until_date, template, created_by, created_at)
                             VALUES (?, ?, 'weekly', ?, ?, '{}', ?, ?)")
            ->execute([$k, $p, date('Y-m-d'), date('Y-m-d', strtotime('+60 days')), $this->memberY, $now]);
        $this->pdo->prepare("INSERT INTO {$px}imp_plan_log (kingdom_id, park_id, entity, entity_id, action, actor_id, logged_at, detail)
                             VALUES (?, ?, 'item', 0, 'create', ?, ?, '{}')")->execute([$k, $p, $this->memberY, $now]);
    }

    /** @return array<string, int> table => rows of park $p under kingdom $k */
    private function rowsUnder(int $k, int $p): array
    {
        $out = [];
        foreach (self::PARK_ROWS as $table => [$kc, $pc]) {
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "{$table} WHERE {$pc} = ? AND {$kc} = ?");
            $st->execute([$p, $k]);
            $out[$table] = (int) $st->fetchColumn();
        }
        return $out;
    }

    /** The park row already names the new kingdom (Park::TransferPark committed it). */
    private function parkNowIn(int $p, int $k): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET kingdom_id = ? WHERE park_id = ?')->execute([$k, $p]);
    }

    private function markCount(int $p): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "imp_scope_mark WHERE park_id = {$p}")->fetchColumn();
    }

    private function itemKingdom(int $itemId): int
    {
        return (int) $this->pdo->query('SELECT kingdom_id FROM ' . DB_PREFIX . "imp_plan_item WHERE imp_plan_item_id = {$itemId}")->fetchColumn();
    }

    private function refusingProvider(): object
    {
        return new class () {
            public function suiteParkRows(int $p, int $k): int
            {
                return 1;
            }

            public function suiteParkTransferred(int $p, int $k): bool
            {
                return false;
            }
        };
    }

    private function accessAs(int $uid): ImpAccess
    {
        $a = new ImpAccess();
        $a->setActor($uid);
        return $a;
    }
}
