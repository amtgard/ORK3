<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The park finder for a typed province or state: Park::FinderRegion decides
 * whether the text names a region, and Park::ParksInRegion lists its parks.
 */
final class ParkFinderRegionTest extends TestCase
{
    public function testAProvinceOrStateNameIsARegionHoweverItIsTyped(): void
    {
        $ontario = Park::FinderRegion('Ontario');
        $this->assertSame('Ontario, Canada', $ontario['Label']);
        $this->assertSame(['ontario', 'on'], $ontario['Names']);
        foreach (['ontario', '  ONTARIO ', 'Ontario, Canada', 'ontario,canada'] as $typed) {
            $this->assertSame($ontario, Park::FinderRegion($typed), $typed);
        }

        $this->assertSame('Texas, US', Park::FinderRegion('texas, usa')['Label']);
        $this->assertSame('Washington, US', Park::FinderRegion('Washington State')['Label']);
        $this->assertSame('Newfoundland and Labrador, Canada', Park::FinderRegion('Newfoundland')['Label']);
        $this->assertContains('québec', Park::FinderRegion('Quebec')['Names']);
        $this->assertSame(Park::FinderRegion('Quebec'), Park::FinderRegion('Québec'));
    }

    public function testCanadaIsEveryProvinceAndTerritory(): void
    {
        $canada = Park::FinderRegion('Canada');
        $this->assertSame('Canada', $canada['Label']);
        foreach (['ontario', 'on', 'british columbia', 'yukon', 'québec'] as $name) {
            $this->assertContains($name, $canada['Names']);
        }
        $this->assertNotContains('texas', $canada['Names']);
    }

    public function testATownAPostalCodeOrATwoLetterCodeIsNotARegion(): void
    {
        foreach (['Ottawa', 'Ottawa, Ontario', 'K1S 4Z4', '90210', 'ON', 'LA', 'CA', 'New York', 'Ontario Street', ''] as $typed) {
            $this->assertNull(Park::FinderRegion($typed), $typed);
        }
        $this->assertSame(['new york', 'ny'], Park::FinderRegion('New York State')['Names']);
    }

    public function testParksInARegionAreTheActiveOnesRecordedThereByCity(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        // Move three active parks to the Yukon for the length of the test: two by
        // name, one by postal abbreviation, each in a different town.
        $pdo  = ReportsFixture::create()->pdo();
        $park = DB_PREFIX . 'park';
        $was  = $pdo->query("SELECT park_id, province, city FROM $park WHERE active = 'Active' ORDER BY park_id LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(3, $was, 'the test database needs three active parks');
        $set = $pdo->prepare("UPDATE $park SET province = ?, city = ? WHERE park_id = ?");
        try {
            $set->execute([' Yukon', 'Whitehorse', $was[0]['park_id']]);
            $set->execute(['YT', 'Dawson City', $was[1]['park_id']]);
            $set->execute(['yukon', 'Carmacks', $was[2]['park_id']]);

            $r = (new Park())->ParksInRegion(['region' => 'yukon, canada', 'limit' => 2]);

            $this->assertSame(0, (int) $r['Status']['Status']);
            $this->assertSame('Yukon, Canada', $r['Region']);
            $this->assertSame(3, $r['Total'], 'the total is every park there, not only the ones returned');
            $this->assertSame(['Carmacks', 'Dawson City'], array_column($r['Parks'], 'City'), 'by city, cut to the limit');
            foreach ($r['Parks'] as $p) {
                $this->assertNull($p['DistanceMiles']);
                $this->assertArrayHasKey('Next', $p);
                $this->assertArrayHasKey('Weather', $p);
                $this->assertArrayNotHasKey('HasHeraldry', $p);
            }

            $pdo->prepare("UPDATE $park SET active = 'Retired' WHERE park_id = ?")->execute([$was[2]['park_id']]);
            $this->assertSame(2, (new Park())->ParksInRegion(['region' => 'Yukon'])['Total'], 'a retired park is not listed');
        } finally {
            $pdo->prepare("UPDATE $park SET active = 'Active' WHERE park_id = ?")->execute([$was[2]['park_id']]);
            foreach ($was as $row) {
                $set->execute([$row['province'], $row['city'], $row['park_id']]);
            }
        }
    }

    public function testTextThatIsNotARegionIsRefused(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $park = new Park();
        foreach ([[], ['region' => 'Ottawa'], ['region' => "Texas' OR '1'='1"], ['region' => 'Texas', 'limit' => 'all']] as $request) {
            $r = $park->ParksInRegion($request);
            $this->assertNotSame(0, (int) $r['Status']['Status']);
            $this->assertSame([], $r['Parks']);
        }
    }
}
