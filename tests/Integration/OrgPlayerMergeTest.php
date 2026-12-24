<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Player::MergePlayer deletes the merged-away ork_mundane row, and
 * ork_org_holder / ork_org_consent reference it ON DELETE CASCADE. Before
 * the delete, MergePlayer must hand the source player's seat terms and
 * consent to the destination (through OrgStore::_MergePlayer), so no seat
 * or term history is silently wiped.
 *
 * Driven end to end through Player::MergePlayer with a real admin session
 * token on the disposable test DB, plus direct store tests for the
 * overlap rules.
 */
final class OrgPlayerMergeTest extends TestCase
{
    private OrgFixture $fixture;

    private OrgStore $store;

    private int $admin;

    /** @var array<string, int> */
    private array $seat = [];

    /** @var list<int> merged-away player ids (their audit rows are removed in tearDown) */
    private array $mergedFrom = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = OrgFixture::create();
        $this->store = new OrgStore();
        $this->admin = $this->fixture->createAdmin('mgadmin');

        $scope = $this->fixture->scope();
        $body = $this->store->_SaveBody(['scope_type' => $scope['type'], 'scope_id' => $scope['id'], 'name' => 'Merge Board', 'slug' => 'merge-board']);
        $this->assertGreaterThan(0, $body);
        foreach (['a', 'b', 'c', 'd'] as $k) {
            $this->seat[$k] = $this->store->_InsertSeat(['body_id' => $body, 'title' => 'Seat ' . strtoupper($k)]);
            $this->assertGreaterThan(0, $this->seat[$k]);
        }
    }

    protected function tearDown(): void
    {
        if (!isset($this->fixture)) {
            return;
        }
        $pdo = $this->fixture->pdo();
        foreach ($this->mergedFrom as $id) {
            $pdo->prepare('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Player::MergePlayer%' AND entity_id = ?")
                ->execute([$id]);
        }
        $this->fixture->cleanup();
    }

    private function hold(string $seat, int $mundaneId, string $start, ?string $end = null, array $extra = []): int
    {
        $row = array_merge($extra, ['seat_id' => $this->seat[$seat], 'mundane_id' => $mundaneId, 'start_date' => $start]);
        if ($end !== null) {
            $row['end_date'] = $end;
        }
        $id = $this->store->_InsertHolder($row);
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    /** @return list<array<string, mixed>> the player's holder rows, by seat then start */
    private function rowsFor(int $mundaneId): array
    {
        $stmt = $this->fixture->pdo()->prepare(
            'SELECT holder_id, seat_id, start_date, end_date, bio FROM ' . DB_PREFIX . 'org_holder WHERE mundane_id = ? ORDER BY seat_id, start_date, holder_id'
        );
        $stmt->execute([$mundaneId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function merge(int $from, int $to): array
    {
        $token = Ork3::$Lib->authorization->CreateSession($this->admin);
        $this->assertNotSame('', $token);
        $this->mergedFrom[] = $from;

        return Ork3::$Lib->player->MergePlayer(['FromMundaneId' => $from, 'ToMundaneId' => $to, 'Token' => $token]);
    }

    public function testMergeKeepsSeatHoldingsHistoryAndConsent(): void
    {
        $from = $this->fixture->createPlayer('mgfrom');
        $to = $this->fixture->createPlayer('mgto');

        $cur = $this->hold('a', $from, '2021-01-01', null, ['bio' => 'Seat A bio']);
        $past = $this->hold('b', $from, '2015-01-01', '2016-12-31');
        // Same seat for both, overlapping: the terms are one term of one person.
        $this->hold('c', $from, '2010-01-01', '2019-12-31');
        $toC = $this->hold('c', $to, '2018-01-01');
        $this->assertTrue($this->store->_SetConsent($from, 1, 0));

        $r = $this->merge($from, $to);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertNull($this->fixture->rawConsent($from) ?? null);

        $this->assertSame([], $this->rowsFor($from), 'nothing left on the merged-away id');
        $rows = $this->rowsFor($to);
        $this->assertCount(3, $rows, 'A and B moved, C collapsed into one term: ' . json_encode($rows));
        $byHolder = array_column($rows, null, 'holder_id');

        $this->assertArrayHasKey($cur, $byHolder, 'current term moved, same row');
        $this->assertSame('2021-01-01', $byHolder[$cur]['start_date']);
        $this->assertNull($byHolder[$cur]['end_date']);
        $this->assertSame('Seat A bio', $byHolder[$cur]['bio']);
        $this->assertArrayHasKey($past, $byHolder, 'history moved intact');
        $this->assertSame(['2015-01-01', '2016-12-31'], [$byHolder[$past]['start_date'], $byHolder[$past]['end_date']]);
        $this->assertArrayHasKey($toC, $byHolder, 'destination term kept');
        $this->assertSame('2010-01-01', $byHolder[$toC]['start_date'], 'widened to cover the source term');
        $this->assertNull($byHolder[$toC]['end_date']);

        $this->assertContains($this->seat['a'], $this->store->_CurrentSeatIdsForPlayer($to));
        $this->assertSame(['name_consent' => 1, 'email_consent' => 0], array_map('intval', (array) $this->fixture->rawConsent($to)));

        // Recorded: what moved, what merged.
        $stmt = $this->fixture->pdo()->prepare(
            'SELECT post_state FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Player::MergePlayer:OrgHoldings' AND entity_id = ? ORDER BY danger_audit_id DESC LIMIT 1"
        );
        $stmt->execute([$from]);
        $post = json_decode((string) $stmt->fetchColumn(), true);
        $this->assertIsArray($post, 'org part of the merge is audited');
        $this->assertEqualsCanonicalizing([$cur, $past], $post['moved']);
        $this->assertCount(1, $post['merged']);
        $this->assertSame($toC, $post['merged'][0]['into_holder_id']);
    }

    public function testDestinationConsentWins(): void
    {
        $from = $this->fixture->createPlayer('mgfrom2');
        $to = $this->fixture->createPlayer('mgto2');
        $this->assertTrue($this->store->_SetConsent($from, 1, 1));
        $this->assertTrue($this->store->_SetConsent($to, 0, null));

        $res = $this->store->_MergePlayer($from, $to);
        $this->assertTrue($res['ok']);
        $this->assertNull($this->fixture->rawConsent($from));
        $this->assertSame(['name' => 0, 'email' => null], $this->store->_GetConsent([$to])[$to]);
    }

    public function testSourceTermSpanningTwoDestinationTermsIsDroppedAndRecorded(): void
    {
        $from = $this->fixture->createPlayer('mgfrom3');
        $to = $this->fixture->createPlayer('mgto3');
        $src = $this->hold('d', $from, '2010-01-01', '2020-12-31');
        $t1 = $this->hold('d', $to, '2011-01-01', '2012-12-31');
        $t2 = $this->hold('d', $to, '2015-01-01', '2016-12-31');
        $other = $this->hold('a', $from, '2019-01-01', '2019-12-31');

        $res = $this->store->_MergePlayer($from, $to);
        $this->assertTrue($res['ok'], json_encode($res));
        $this->assertSame([$other], $res['moved']);
        $this->assertCount(1, $res['dropped']);
        $this->assertSame($src, $res['dropped'][0]['holder_id']);
        $this->assertSame('2010-01-01', $res['dropped'][0]['start_date']);
        $this->assertNull($this->store->_GetHolder($src));
        $this->assertEqualsCanonicalizing([$t1, $t2, $other], array_map('intval', array_column($this->rowsFor($to), 'holder_id')));
    }

    public function testMergeRejectsBadIds(): void
    {
        $p = $this->fixture->createPlayer('mgsame');
        $this->assertFalse($this->store->_MergePlayer($p, $p)['ok']);
        $this->assertFalse($this->store->_MergePlayer(0, $p)['ok']);
    }

    public function testMergePlayerRemapsOrgRowsBeforeDeletingTheSource(): void
    {
        $src = (string) file_get_contents(ORK3_ROOT . '/system/lib/ork3/class.Player.php');
        $start = strpos($src, 'public function MergePlayer(');
        $this->assertNotFalse($start);
        $body = substr($src, $start, 20000);
        $remap = strpos($body, '->orgstore->_MergePlayer(');
        $delete = strpos($body, 'delete from " . DB_PREFIX ."mundane where');
        $this->assertNotFalse($remap, 'MergePlayer calls OrgStore::_MergePlayer');
        $this->assertNotFalse($delete);
        $this->assertLessThan($delete, $remap, 'org rows move before the cascading delete');
        $this->assertStringContainsString("BustOrg('global', 0)", $body);
    }
}
