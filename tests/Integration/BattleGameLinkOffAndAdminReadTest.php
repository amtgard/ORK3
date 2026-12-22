<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Review gatekeeper-07: officers of a game's or field's keeper, and ORK admins, may switch off the share link of a private game
 * they do not keep (only the link, logged). Review gatekeeper-10: every admin remove, read and restore of a game or field that is
 * not active (private ones included) is in its history.
 */
final class BattleGameLinkOffAndAdminReadTest extends TestCase
{
    use BattleGameFieldFixture;

    private const SLUG = 'bgltestlinkoff01';
    private const FIELD_SLUG = 'bgltestlinkoff02';

    /** @var array<string, int> */
    private array $o;

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        $this->o['a2Officer'] = $this->player('a2off', $this->o['XP'], $this->o['X']);
        $this->officer($this->o['a2Officer'], 'park', $this->o['A2']);
        $this->o['xOfficer'] = $this->player('xoff', $this->o['XP'], $this->o['X']);
        $this->officer($this->o['xOfficer'], 'kingdom', $this->o['X']);
        $this->pdo->exec("UPDATE ork_battlegame SET share_slug = NULL WHERE share_slug IN ('" . self::SLUG . "')");
        $this->pdo->exec("UPDATE ork_battlegame_field SET share_slug = NULL WHERE share_slug IN ('" . self::FIELD_SLUG . "')");
    }

    protected function tearDown(): void
    {
        $this->tearDownBattleGameFieldFixture();
    }

    private function bg(): BattleGame
    {
        return new BattleGame();
    }

    /** The owner's private game (owner lives in park A of kingdom K) with its share link on. */
    private function linkedGame(array $set = []): int
    {
        return $this->completeGame($this->o['owner'], [], ['share_slug' => self::SLUG] + $set);
    }

    /** @return list<array{action: string, detail: ?string, mundane_id: int}> */
    private function log(string $subject, int $id): array
    {
        $st = $this->pdo->query("SELECT action, detail, mundane_id FROM ork_battlegame_activity WHERE subject_type = '$subject' AND subject_id = $id ORDER BY activity_id");
        return array_map(static fn ($r) => ['action' => (string) $r['action'], 'detail' => $r['detail'], 'mundane_id' => (int) $r['mundane_id']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    // ------------------------------------------------------------------ link off (games)

    public function testAnOfficerOfTheOwnersHomeParkTurnsOffOnlyTheLink(): void
    {
        $id = $this->linkedGame();
        $g = $this->bg()->get($id, $this->o['parkOfficer'], self::SLUG);
        $this->assertSame(0, $g['Status']);
        $this->assertTrue($g['Game']['can_link_off'], 'offered on the page reached by the link');
        $this->assertArrayHasKey('reason', $this->bg()->linkOff($id, $this->o['parkOfficer'], '   ')['Errors'] ?? [], 'a reason is required');
        $this->assertSame(self::SLUG, $this->gameRow($id)['share_slug']);

        $r = $this->bg()->linkOff($id, $this->o['parkOfficer'], 'Posted in the wrong chat');
        $this->assertSame([0, null], [$r['Status'], $r['Slug']], json_encode($r));
        $row = $this->gameRow($id);
        $this->assertNull($row['share_slug']);
        $this->assertSame(['private', null, 'active'], [$row['visibility'], $row['hold_by'], $row['status']], 'nothing else changes and no hold is placed');
        $this->assertSame(['action' => 'mod_link_off', 'detail' => 'Posted in the wrong chat', 'mundane_id' => $this->o['parkOfficer']], array_slice($this->log('game', $id), -1)[0]);
        $this->assertSame(1, $this->bg()->get($id, $this->o['parkOfficer'], self::SLUG)['Status'], 'the old link no longer opens it');
        // The keeper may make a new link straight away.
        $on = $this->bg()->setShareLink($id, $this->o['owner'], 'on');
        $this->assertSame(0, $on['Status'], json_encode($on));
        $this->assertNotNull($on['Slug']);
        $this->trackGame($id);
    }

    public function testKingdomOfficersAndAdminsMayButNobodyElse(): void
    {
        foreach (['kingOfficer', 'admin'] as $who) {
            $id = $this->linkedGame();
            $r  = $this->bg()->linkOff($id, $this->o[$who], 'Reason');
            $this->assertSame(0, $r['Status'], $who . ' ' . json_encode($r));
            $this->assertNull($this->gameRow($id)['share_slug'], $who);
        }
        $id = $this->linkedGame();
        foreach (['a2Officer', 'xOfficer', 'outsider', 'aMate'] as $who) {
            $r = $this->bg()->linkOff($id, $this->o[$who], 'Reason');
            $this->assertSame([1, 'Battle game not found.'], [$r['Status'], $r['Error']], $who);
            $this->assertFalse($this->bg()->get($id, $this->o[$who], self::SLUG)['Game']['can_link_off'], $who);
        }
        $r = $this->bg()->linkOff($id, $this->o['owner'], 'Reason');
        $this->assertSame(3, $r['Status'], 'the keeper uses their own switch');
        $this->assertFalse($this->bg()->get($id, $this->o['owner'])['Game']['can_link_off']);
        $this->assertSame(1, $this->bg()->linkOff($id, 0, 'Reason')['Status'], 'signed out: not found');
        $this->assertSame(self::SLUG, $this->gameRow($id)['share_slug'], 'none of them changed it');
    }

    public function testAReadOnlyOfficerMayNot(): void
    {
        $id = $this->linkedGame();
        $this->pdo->exec('UPDATE ork_mundane SET penalty_box = 1 WHERE mundane_id = ' . $this->o['parkOfficer']);
        $this->assertNotSame(0, $this->bg()->linkOff($id, $this->o['parkOfficer'], 'Reason')['Status']);
        $this->assertSame(self::SLUG, $this->gameRow($id)['share_slug']);
    }

    public function testAGameKeptByAParkIsReachedByOfficersOfItsKingdomOnlyAsKeepersAndByAdmins(): void
    {
        $id = $this->completeOrgGame('park', $this->o['A'], $this->o['owner'], [], ['share_slug' => self::SLUG]);
        $this->assertFalse($this->bg()->get($id, $this->o['parkOfficer'])['Game']['can_link_off'], 'the park officer keeps it: their own switch');
        $this->assertSame(3, $this->bg()->linkOff($id, $this->o['kingOfficer'], 'Reason')['Status'], 'a kingdom officer keeps it too');
        $this->assertSame([1, 'Battle game not found.'], array_values(array_intersect_key($this->bg()->linkOff($id, $this->o['a2Officer'], 'Reason'), ['Status' => 1, 'Error' => 1])));
        $this->assertSame(0, $this->bg()->linkOff($id, $this->o['admin'], 'Reason')['Status']);
        $this->assertNull($this->gameRow($id)['share_slug']);
    }

    public function testNoLinkMeansNothingToDo(): void
    {
        $id = $this->completeGame($this->o['owner'], [], ['visibility' => 'public']);
        $r = $this->bg()->linkOff($id, $this->o['admin'], 'Reason');
        $this->assertSame([0, null], [$r['Status'], $r['Slug']]);
        $this->assertNotContains('mod_link_off', array_column($this->log('game', $id), 'action'));
    }

    // ------------------------------------------------------------------ link off (fields)

    public function testFieldLinkOffFollowsTheSameRules(): void
    {
        $id = $this->fieldRowInsert($this->o['owner'], ['share_slug' => self::FIELD_SLUG]);
        $f = (new BattleGameField())->get($id, $this->o['parkOfficer'], self::FIELD_SLUG);
        $this->assertSame(0, $f['Status'], json_encode($f));
        $this->assertTrue($f['Field']['can_link_off']);
        $this->assertSame(1, $this->bg()->linkOff($id, $this->o['a2Officer'], 'Reason', 'field')['Status']);
        $this->assertSame(3, $this->bg()->linkOff($id, $this->o['owner'], 'Reason', 'field')['Status']);
        $r = $this->bg()->linkOff($id, $this->o['parkOfficer'], 'Not for the chat', 'field');
        $this->assertSame([0, null], [$r['Status'], $r['Slug']], json_encode($r));
        $row = $this->fieldRow($id);
        $this->assertNull($row['share_slug']);
        $this->assertSame(['private', null], [$row['visibility'], $row['hold_by']]);
        $this->assertSame('mod_link_off', array_slice($this->log('field', $id), -1)[0]['action']);
        $this->assertSame('Not for the chat', array_slice($this->log('field', $id), -1)[0]['detail']);
    }

    // ------------------------------------------------------------------ admin reads are on the record

    public function testRemoveReadAndRestoreOfAPrivateGameAreAllInItsHistory(): void
    {
        $id = $this->completeGame($this->o['owner']);   // private, no link
        $this->assertSame(1, $this->bg()->get($id, $this->o['admin'])['Status'], 'an active private game stays closed to an admin');
        $this->assertSame([], array_column($this->log('game', $id), 'action'), 'and that attempt is not a read');
        $this->assertSame(0, $this->bg()->remove($id, $this->o['admin'], 'Reported')['Status']);
        $bg = $this->bg();
        $this->assertSame(0, $bg->get($id, $this->o['admin'])['Status']);
        $this->assertSame(0, $bg->get($id, $this->o['admin'])['Status']);
        $this->assertSame(0, $this->bg()->get($id, $this->o['admin'])['Status'], 'a second request');
        $this->assertSame(0, $this->bg()->restore($id, $this->o['admin'])['Status']);
        $log = $this->log('game', $id);
        $this->assertSame(['remove', 'admin_read', 'admin_read', 'restore'], array_column($log, 'action'), 'one read entry per request');
        $this->assertSame([$this->o['admin']], array_values(array_unique(array_column($log, 'mundane_id'))));
        $this->assertSame('removed, private', $log[1]['detail']);
        // The owner reads it all in the history once the game is back.
        $h = $this->bg()->activity($id, $this->o['owner']);
        $this->assertSame(0, $h['Status']);
        $this->assertSame(['restore', 'admin_read', 'admin_read', 'remove'], array_column($h['Rows'], 'action'));
        $this->assertNotSame('', (string) $h['Rows'][1]['at']);
    }

    public function testOnlyAdminReadsOfInactiveRowsAreRecorded(): void
    {
        $pub = $this->completeGame($this->o['owner'], [], ['visibility' => 'public']);
        $this->bg()->get($pub, $this->o['admin']);
        $this->assertNotContains('admin_read', array_column($this->log('game', $pub), 'action'), 'an active public game is an ordinary read');
        // An admin who keeps a game and deletes it is reading their own game.
        $own = $this->completeGame($this->o['admin'], [], ['status' => 'deleted']);
        $this->assertSame(0, $this->bg()->get($own, $this->o['admin'])['Status']);
        $this->assertNotContains('admin_read', array_column($this->log('game', $own), 'action'));
        $del = $this->completeGame($this->o['owner'], [], ['status' => 'deleted']);
        $this->assertSame(0, $this->bg()->get($del, $this->o['admin'])['Status']);
        $this->assertSame(['admin_read'], array_column($this->log('game', $del), 'action'), 'a deleted game read by an admin is recorded');
    }

    public function testAnAdminReadingARemovedFieldIsRecorded(): void
    {
        $id = $this->fieldRowInsert($this->o['owner']);
        $this->assertSame(0, $this->bg()->remove($id, $this->o['admin'], 'Reported', 'field')['Status']);
        $this->assertSame(0, (new BattleGameField())->get($id, $this->o['admin'])['Status']);
        $this->assertSame(1, (new BattleGameField())->get($id, $this->o['owner'])['Status']);
        $this->assertSame(0, $this->bg()->restore($id, $this->o['admin'], 'field')['Status']);
        $this->assertSame(['remove', 'admin_read', 'restore'], array_column($this->log('field', $id), 'action'));
    }
}
