<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Report::GetAuthorizations is reachable through the public JSON gateway with
 * no sign-in. A list scoped to one park, kingdom, event or unit stays public
 * (the unit page shows managers to visitors). The system-wide list, which names
 * every permission holder and the site admins, is for a site admin only.
 */
final class ReportGetAuthorizationsGateTest extends TestCase
{
    private AdminDashboardFixture $fixture;
    private Report $report;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = AdminDashboardFixture::create();
        $this->report = new Report();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function call(array $request): array
    {
        unset($_SESSION['is_authorized_mundane_id']);
        return $this->report->GetAuthorizations($request);
    }

    private function assertRefused(array $response, string $why): void
    {
        $this->assertNotSame(0, (int)($response['Status']['Status'] ?? 0), $why);
        $this->assertSame(array(), $response['Authorizations'] ?? null, $why);
    }

    public static function unscopedRequests(): array
    {
        return [
            'no type'                 => [[]],
            'unknown type'            => [['Type' => 'zzz']],
            'type admin'              => [['Type' => AUTH_ADMIN]],
            'the Admin page shape'    => [['Type' => 'ALL', 'Id' => 0, 'Officers' => 'NonOfficers']],
            'park with id zero'       => [['Type' => AUTH_PARK, 'Id' => 0]],
            'unit with a word for id' => [['Type' => AUTH_UNIT, 'Id' => 'abc']],
            'kingdom with no id'      => [['Type' => AUTH_KINGDOM]],
            'id that is not a number' => [['Type' => AUTH_PARK, 'Id' => '1 or 1=1']],
            'type sent as an array'   => [['Type' => [AUTH_PARK], 'Id' => 1]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unscopedRequests')]
    public function testSystemWideListIsRefusedWithoutASiteAdminToken(array $request): void
    {
        $parkId = $this->fixture->firstParkId();
        $holder = $this->fixture->createPlayer($parkId, 'ga-holder');
        $this->fixture->insertParkAuth($holder['mundane_id'], $parkId, AUTH_CREATE);

        $this->assertRefused($this->call($request), 'no token');
        $this->assertRefused($this->call($request + ['Token' => 'not-a-token']), 'bad token');
        // A park officer is signed in but is not a site admin.
        $this->assertRefused($this->call($request + ['Token' => $holder['token']]), 'park officer token');
    }

    public function testSiteAdminGetsTheSystemWideList(): void
    {
        $parkId = $this->fixture->firstParkId();
        $admin = $this->fixture->createPlayer($parkId, 'ga-admin');
        $this->fixture->insertGlobalAdmin($admin['mundane_id']);
        $holder = $this->fixture->createPlayer($parkId, 'ga-holder2');
        $this->fixture->insertParkAuth($holder['mundane_id'], $parkId, AUTH_CREATE);

        $r = $this->call(['Type' => 'ALL', 'Id' => 0, 'Token' => $admin['token']]);

        $this->assertSame(0, (int)$r['Status']['Status']);
        $ids = array_map(static fn ($row) => (int)$row['MundaneId'], $r['Authorizations']);
        $this->assertContains($admin['mundane_id'], $ids, 'the site admin grant is listed');
        $this->assertContains($holder['mundane_id'], $ids, 'a park grant is listed');
    }

    public function testListForOneParkStaysPublic(): void
    {
        $parkId = $this->fixture->firstParkId();
        $holder = $this->fixture->createPlayer($parkId, 'ga-public');
        $this->fixture->insertParkAuth($holder['mundane_id'], $parkId, AUTH_CREATE);
        $admin = $this->fixture->createPlayer($parkId, 'ga-admin2');
        $this->fixture->insertGlobalAdmin($admin['mundane_id']);

        $r = $this->call(['Type' => AUTH_PARK, 'Id' => $parkId]);

        $this->assertSame(0, (int)$r['Status']['Status']);
        $ids = array_map(static fn ($row) => (int)$row['MundaneId'], $r['Authorizations']);
        $this->assertContains($holder['mundane_id'], $ids);
        $this->assertNotContains($admin['mundane_id'], $ids, 'a site admin grant is not part of a park list');
        foreach ($r['Authorizations'] as $row) {
            $this->assertSame($parkId, (int)$row['ParkId']);
            $this->assertSame('', $row['GivenName'], 'legal names stay hidden without a token');
            $this->assertSame('', $row['Surname']);
        }
    }
}
