<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class WaiverBulkFilterTest extends TestCase
{
    private const TODAY = '2026-12-21';

    private function norm(array $in, string $scope = 'kingdom', int $id = 5, array $allowed = [10, 11, 12]): array
    {
        return WaiverBulkFilter::normalize($in, $scope, $id, $allowed, self::TODAY);
    }

    public function testDefaults(): void
    {
        $r = $this->norm(['ParkIds' => ['10', 11]]);
        $this->assertSame(0, $r['Status']);
        $f = $r['Filter'];
        $this->assertSame([10, 11], $f['ParkIds']);
        $this->assertNull($f['SigninBefore']);
        $this->assertNull($f['SignedBefore']);
        $this->assertTrue($f['IncludeNeverSignedIn']);
        $this->assertTrue($f['IncludeLegacyUnsigned']);
        $this->assertFalse($f['Notify']);
        $this->assertSame('kingdom', $f['Scope']);
        $this->assertSame(5, $f['ScopeId']);
        $this->assertSame(self::TODAY, $f['Today']);
    }

    public function testExplicitFalseBooleans(): void
    {
        $f = $this->norm(['ParkIds' => [10], 'IncludeNeverSignedIn' => '0', 'IncludeLegacyUnsigned' => false, 'Notify' => '1'])['Filter'];
        $this->assertFalse($f['IncludeNeverSignedIn']);
        $this->assertFalse($f['IncludeLegacyUnsigned']);
        $this->assertTrue($f['Notify']);
    }

    public function testErrors(): void
    {
        $this->assertSame(1, $this->norm(['ParkIds' => [10], 'SigninBefore' => '12/01/2026'])['Status']);
        $this->assertSame(1, $this->norm(['ParkIds' => [10], 'SignedBefore' => '2026-02-30'])['Status']);
        $this->assertSame(1, $this->norm(['ParkIds' => [10], 'SigninBefore' => '2026-12-22'])['Status']);
        $this->assertSame(0, $this->norm(['ParkIds' => [10], 'SigninBefore' => '2026-12-21'])['Status']);
        $this->assertSame(1, $this->norm(['ParkIds' => [99]])['Status']);
        $this->assertSame(1, $this->norm(['ParkIds' => ['10; DROP']])['Status']);
        $r = $this->norm(['ParkIds' => []]);
        $this->assertSame('Select at least one park.', $r['Error']);
        $this->assertSame(1, $this->norm([])['Status']);
        $this->assertSame(1, $this->norm(['ParkIds' => [10]], 'event')['Status']);
        $this->assertSame(1, $this->norm(['ParkIds' => [10]], 'kingdom', 0)['Status']);
    }

    public function testNoParkOtherAndAllParks(): void
    {
        $r = $this->norm(['ParkIds' => [0]]);
        $this->assertSame(0, $r['Status']);
        $this->assertSame([], $r['Filter']['ParkIds']);
        $this->assertTrue($r['Filter']['IncludeOther']);
        $q = WaiverBulkFilter::toSql($r['Filter'], 'count')['Sql'];
        $this->assertStringContainsString('m.park_id NOT IN (SELECT kp.park_id FROM ' . DB_PREFIX . 'park kp WHERE kp.kingdom_id = 5)', $q);
        $this->assertStringNotContainsString('m.park_id IN (', $q);

        $both = $this->norm(['ParkIds' => ['11', 0]])['Filter'];
        $sql = WaiverBulkFilter::toSql($both, 'count')['Sql'];
        $this->assertStringContainsString('(m.park_id IN (11) OR m.park_id NOT IN (SELECT', $sql);

        $all = $this->norm(['AllParks' => 1]);
        $this->assertSame(0, $all['Status']);
        $this->assertTrue($all['Filter']['AllParks']);
        $allSql = WaiverBulkFilter::toSql($all['Filter'], 'count')['Sql'];
        $this->assertStringContainsString('m.kingdom_id = 5', $allSql);
        $this->assertStringNotContainsString('park_id IN', $allSql);
        $this->assertStringNotContainsString('park_id NOT IN', $allSql);
    }

    public function testParkScopeForcesOwnPark(): void
    {
        $r = $this->norm(['ParkIds' => [99, 100]], 'park', 77, [77]);
        $this->assertSame(0, $r['Status']);
        $this->assertSame([77], $r['Filter']['ParkIds']);
    }

    private function sql(array $in, string $mode = 'count', string $scope = 'kingdom'): array
    {
        $r = $this->norm($in, $scope, $scope === 'park' ? 10 : 5);
        $this->assertSame(0, $r['Status']);
        return WaiverBulkFilter::toSql($r['Filter'], $mode);
    }

    public function testNoFilters(): void
    {
        $q = $this->sql(['ParkIds' => [10, 11, 12]]);
        $this->assertStringContainsString('m.is_legend = 0', $q['Sql']);
        $this->assertStringContainsString("w.status = 'active'", $q['Sql']);
        $this->assertStringContainsString('m.park_id IN (10,11,12)', $q['Sql']);
        $this->assertStringContainsString('m.kingdom_id = 5', $q['Sql']);
        $this->assertStringNotContainsString(':signin_before', $q['Sql']);
        $this->assertStringNotContainsString(':signed_before', $q['Sql']);
        $this->assertSame(['today' => self::TODAY], $q['Binds']);
        $this->assertStringContainsString('(w.expires_on IS NULL OR w.expires_on >= :today)', $q['Sql']);
        $this->assertStringStartsWith('SELECT COUNT(*) AS n', $q['Sql']);
    }

    public function testParksOnly(): void
    {
        $q = $this->sql(['ParkIds' => [11]]);
        $this->assertStringContainsString('m.park_id IN (11)', $q['Sql']);
        $this->assertSame(['today' => self::TODAY], $q['Binds']);
    }

    public function testSigninNeverSignedInToggle(): void
    {
        $with = $this->sql(['ParkIds' => [10], 'SigninBefore' => '2026-01-01']);
        $this->assertStringContainsString('(a.last_date < :signin_before OR a.last_date IS NULL)', $with['Sql']);
        $this->assertSame(['today' => self::TODAY, 'signin_before' => '2026-01-01'], $with['Binds']);
        $without = $this->sql(['ParkIds' => [10], 'SigninBefore' => '2026-01-01', 'IncludeNeverSignedIn' => false]);
        $this->assertStringContainsString('(a.last_date < :signin_before)', $without['Sql']);
        $this->assertStringNotContainsString('a.last_date IS NULL', $without['Sql']);
    }

    public function testSignedLegacyToggle(): void
    {
        $with = $this->sql(['ParkIds' => [10], 'SignedBefore' => '2026-02-03']);
        $this->assertStringContainsString('(w.signed_at < :signed_before OR w.signed_at IS NULL)', $with['Sql']);
        $this->assertSame(['today' => self::TODAY, 'signed_before' => '2026-02-03 00:00:00'], $with['Binds']);
        $without = $this->sql(['ParkIds' => [10], 'SignedBefore' => '2026-02-03', 'IncludeLegacyUnsigned' => false]);
        $this->assertStringContainsString('(w.signed_at < :signed_before)', $without['Sql']);
        $this->assertStringNotContainsString('w.signed_at IS NULL', $without['Sql']);
    }

    public function testAllCombined(): void
    {
        $q = $this->sql(['ParkIds' => [10, 12], 'SigninBefore' => '2026-01-01', 'SignedBefore' => '2026-02-03']);
        $this->assertStringContainsString(':signin_before', $q['Sql']);
        $this->assertStringContainsString(':signed_before', $q['Sql']);
        $this->assertMatchesRegularExpression('/a\.last_date < :signin_before.*\) AND \(w\.signed_at < :signed_before/', $q['Sql']);
        $this->assertSame(['today', 'signin_before', 'signed_before'], array_keys($q['Binds']));
    }

    public function testModes(): void
    {
        $this->assertStringContainsString('LIMIT 50', $this->sql(['ParkIds' => [10]], 'sample')['Sql']);
        $this->assertStringContainsString('ORDER BY m.persona', $this->sql(['ParkIds' => [10]], 'sample')['Sql']);
        $all = $this->sql(['ParkIds' => [10]], 'all')['Sql'];
        $this->assertStringNotContainsString('LIMIT', $all);
        $this->assertStringContainsString('w.waiver_id', $all);
    }

    public function testParkScopeSql(): void
    {
        $q = $this->sql(['ParkIds' => [11]], 'count', 'park');
        $this->assertStringContainsString('m.park_id = 10', $q['Sql']);
        $this->assertStringNotContainsString('park_id IN (11)', $q['Sql']);
    }

    public function testInjectedParkIdCannotReachSql(): void
    {
        $filter = ['Scope' => 'kingdom', 'ScopeId' => '5; DROP TABLE x', 'ParkIds' => ["10); DROP TABLE y; --", 11],
            'SigninBefore' => null, 'SignedBefore' => null, 'IncludeNeverSignedIn' => true, 'IncludeLegacyUnsigned' => true, 'Notify' => false];
        $sql = WaiverBulkFilter::toSql($filter, 'count')['Sql'];
        $this->assertStringNotContainsString('DROP', $sql);
        $this->assertStringContainsString('m.kingdom_id = 5', $sql);
    }
}
