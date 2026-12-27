<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Brand rows follow a park to its new kingdom through the shell's
 * park-transfer loop (ImpAccess::onParkTransferred -> ImpSuite ->
 * ImpBrand::suiteParkRows / suiteParkTransferred).
 *
 * Org tree: kingdoms K and K2 (IMP on for both); park Y starts in K. The
 * test moves ork_park.kingdom_id itself first, as Park::TransferPark does
 * before it calls the hook. Brand is reached through ImpSuite::setProviders()
 * until its go-live task declares SUITE_MODULE.
 */
final class ImpBrandTransferTest extends TestCase
{
    use ImpBrandFixture;

    private int $K = 0;

    private int $K2 = 0;

    private int $Y = 0;

    private int $yOfficer = 0;

    private int $admin = 0;

    private int $prevAccessActor = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('brTrK');
        $this->K2 = $this->kingdom('brTrK2');
        $this->Y = $this->park($this->K, 'brTrY');
        $this->impEnable($this->K);
        $this->impEnable($this->K2);
        $this->yOfficer = $this->player('brTrYO', $this->Y, $this->K);
        $this->officer($this->yOfficer, AUTH_PARK, $this->Y, AUTH_CREATE);
        $this->admin = $this->player('brTrA', $this->Y, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->prevAccessActor = Ork3::$Lib->impaccess->actor();
        Ork3::$Lib->impaccess->setActor($this->admin);
        ImpSuite::setProviders(['brand' => new ImpBrand(), 'planner' => null, 'print' => null, 'press' => null]);
    }

    protected function tearDown(): void
    {
        ImpSuite::setProviders(null);
        if (isset($this->pdo)) {
            Ork3::$Lib->impaccess->setActor($this->prevAccessActor);
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $pk = implode(',', array_map('intval', $this->fx['park'] ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%' AND (by_whom_id IN ({$m}) OR entity_id IN ({$pk}))");
        }
        $this->impBrandCleanup();
        $this->tearDownFixture();
    }

    private function brandAs(int $uid): ImpBrand
    {
        $b = new ImpBrand();
        $b->setActor($uid);
        return $b;
    }

    private function moveParkRow(): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET kingdom_id = ? WHERE park_id = ?')->execute([$this->K2, $this->Y]);
    }

    private function kingdomsOf(string $table): array
    {
        $st = $this->pdo->prepare('SELECT DISTINCT kingdom_id FROM ' . DB_PREFIX . $table . ' WHERE park_id = ? ORDER BY kingdom_id');
        $st->execute([$this->Y]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testBrandFollowsAParkToItsNewKingdom(): void
    {
        $this->brandSet($this->K, 0, ['rules_json' => [['kind' => 'do', 'text' => 'Old kingdom rule', 'below' => true]]]);
        $this->brandSet($this->K2, 0, ['rules_json' => [['kind' => 'do', 'text' => 'New kingdom rule', 'below' => true]]]);
        $own = $this->brandAs($this->yOfficer);
        $this->assertSame(0, $own->save($this->K, $this->Y, 'palette', [['name' => 'Royal', 'hex' => '#5e2d79', 'role' => 'primary']])['Status']);
        $logo = $this->brandMark($this->K, $this->Y, ['name' => 'Logo'], [['version' => 'full']]);
        $this->assertSame(0, $own->save($this->K, $this->Y, 'primary_mark', ['kind' => 'mark', 'id' => $logo])['Status']);
        $rev = (int) $this->pdo->query('SELECT rev FROM ' . DB_PREFIX . 'imp_brand WHERE park_id = ' . $this->Y)->fetchColumn();

        $before = $this->brandAs($this->yOfficer)->resolve($this->K, $this->Y)['Brand'];
        $this->assertContains('Old kingdom rule', array_column($before['voice']['rules'], 'text'));

        // brand row + mark row are counted; the log rows move with them.
        $this->assertSame(2, (new ImpBrand())->suiteParkRows($this->Y, $this->K2));
        $this->assertSame(0, (new ImpBrand())->suiteParkRows($this->Y, $this->K));

        $this->moveParkRow();
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(2, $r['Modules']);

        $this->assertSame([$this->K2], $this->kingdomsOf('imp_brand'));
        $this->assertSame([$this->K2], $this->kingdomsOf('imp_brand_mark'));
        $this->assertSame([$this->K2], $this->kingdomsOf('imp_brand_log'));
        $this->assertSame($rev + 1, (int) $this->pdo->query('SELECT rev FROM ' . DB_PREFIX . 'imp_brand WHERE park_id = ' . $this->Y)->fetchColumn());

        $after = $this->brandAs($this->yOfficer)->resolve($this->K2, $this->Y);
        $this->assertSame(0, $after['Status'], (string) $after['Error']);
        $b = $after['Brand'];
        $this->assertSame('#5e2d79', $b['palette'][0]['hex']);
        $this->assertSame('p' . $this->Y, $b['palette'][0]['from']);
        $this->assertSame($logo, $b['marks'][0]['id']);
        $rules = array_column($b['voice']['rules'], 'text');
        $this->assertContains('New kingdom rule', $rules);
        $this->assertNotContains('Old kingdom rule', $rules);
        $this->assertNotEmpty($this->brandAs($this->yOfficer)->log($this->K2, $this->Y)['Entries']);

        // Nothing left to move: a second run is a no-op.
        $again = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(0, $again['Status']);
        $this->assertSame(0, $again['Modules']);
    }

    public function testAParkWithOnlyBrandRowsStillMoves(): void
    {
        // No IMP members, photos, shares or marks: only the brand row.
        $this->brandSet($this->K, $this->Y, ['short_name' => 'Ambient']);
        $this->moveParkRow();
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(0, $r['Status'], (string) $r['Error']);
        $this->assertSame(1, $r['Modules']);
        $this->assertSame([$this->K2], $this->kingdomsOf('imp_brand'));
    }

    public function testAnotherModuleFailingRollsTheBrandRowsBack(): void
    {
        $this->brandSet($this->K, $this->Y, ['short_name' => 'Ambient']);
        ImpSuite::setProviders([
            'brand' => new ImpBrand(),
            'planner' => null,
            'press' => null,
            'print' => new class () {
                public function suiteParkRows(int $p, int $k): int
                {
                    return 1;
                }

                public function suiteParkTransferred(int $p, int $k): bool
                {
                    return false;
                }
            },
        ]);
        $this->moveParkRow();
        $r = Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2);
        $this->assertSame(1, $r['Status']);
        $this->assertSame([$this->K], $this->kingdomsOf('imp_brand'));
    }

    public function testProvidersRunAsTheTransferringAdmin(): void
    {
        $brand = new ImpBrand();
        $brand->setActor(12345);
        ImpSuite::setProviders(['brand' => $brand, 'planner' => null, 'print' => null, 'press' => null]);
        $this->brandSet($this->K, $this->Y, ['short_name' => 'Ambient']);
        $this->moveParkRow();
        $this->assertSame(0, Ork3::$Lib->impaccess->onParkTransferred($this->Y, $this->K2)['Status']);
        $this->assertSame(12345, $brand->actor());
    }
}
