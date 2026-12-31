<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Court::moveAward — moving an open line to another court of the same kingdom.
 */
final class CourtMoveAwardTest extends TestCase
{
    private CourtFixture $fixture;
    private Court $court;
    private int $kid;
    private int $from;
    private int $to;
    private int $playerId;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture  = CourtFixture::create();
        $this->court    = new Court();
        $this->kid      = $this->fixture->firstKingdomId();
        $this->from     = $this->fixture->createCourt(['kingdom_id' => $this->kid, 'status' => 'draft']);
        $this->to       = $this->fixture->createCourt(['kingdom_id' => $this->kid, 'status' => 'draft']);
        $this->playerId = $this->fixture->createPlayer('move', $this->kid)['mundane_id'];
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    public function testMoveLandsAtTheBottomOfTheTargetAndKeepsItsArtisans(): void
    {
        $existing = $this->fixture->createAward($this->to, $this->playerId, ['sort_order' => 40, 'rank' => 9]);
        $line     = $this->fixture->createAward($this->from, $this->playerId, ['sort_order' => 10, 'rank' => 1, 'notes' => 'keep me']);
        $this->fixture->pdo()->exec(
            'INSERT INTO ' . DB_PREFIX . 'court_award_artisan (court_award_id, mundane_id) VALUES (' . $line . ', ' . $this->playerId . ')'
        );
        $before = $this->fixture->fetchAward($line);

        $res = $this->court->moveAward($line, $this->to);

        $this->assertTrue($res['ok'], $res['error'] ?? '');
        $after = $this->fixture->fetchAward($line);
        $this->assertSame($this->to, (int)$after['court_id']);
        $this->assertSame('planned', $after['status']);
        $this->assertSame('keep me', $after['notes']);
        $this->assertSame((int)$before['row_version'] + 1, (int)$after['row_version']);
        $this->assertSame(["a:$existing", "a:$line"], $this->fixture->lineOrder($this->to));
        $this->assertSame([], $this->fixture->lineOrder($this->from));
        $artisans = (int)$this->fixture->pdo()->query(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'court_award_artisan WHERE court_award_id = ' . $line
        )->fetchColumn();
        $this->assertSame(1, $artisans);
    }

    public function testAnnouncedLineMovesButStagedAndGivenDoNot(): void
    {
        $announced = $this->fixture->createAward($this->from, $this->playerId, ['status' => 'announced', 'rank' => 1]);
        $staged    = $this->fixture->createAward($this->from, $this->playerId, ['status' => 'staged', 'rank' => 2]);
        $given     = $this->fixture->createAward($this->from, $this->playerId, ['status' => 'given', 'rank' => 3]);

        $this->assertTrue($this->court->moveAward($announced, $this->to)['ok']);
        foreach ([$staged, $given] as $id) {
            $res = $this->court->moveAward($id, $this->to);
            $this->assertFalse($res['ok']);
            $this->assertStringContainsString('planned or announced', $res['error']);
            $this->assertSame($this->from, (int)$this->fixture->fetchAward($id)['court_id']);
        }
    }

    public function testRefusesTheSameCourtACompleteCourtAndAnotherKingdom(): void
    {
        $line     = $this->fixture->createAward($this->from, $this->playerId, ['rank' => 1]);
        $complete = $this->fixture->createCourt(['kingdom_id' => $this->kid, 'status' => 'complete']);
        $foreign  = $this->fixture->createCourt(['kingdom_id' => $this->fixture->otherKingdomId($this->kid), 'status' => 'draft']);

        $this->assertStringContainsString('already on this court', $this->court->moveAward($line, $this->from)['error']);
        $this->assertStringContainsString('complete', $this->court->moveAward($line, $complete)['error']);
        $this->assertStringContainsString('same kingdom', $this->court->moveAward($line, $foreign)['error']);
        $this->assertStringContainsString('not found', $this->court->moveAward($line, 999999999)['error']);
        $this->assertStringContainsString('not found', $this->court->moveAward(999999999, $this->to)['error']);
        $this->assertSame($this->from, (int)$this->fixture->fetchAward($line)['court_id']);
    }

    public function testRefusesWhenTheTargetAlreadyHasTheAwardOrTheRecommendation(): void
    {
        $ka   = $this->fixture->firstKingdomAwardId($this->kid);
        $rec  = $this->fixture->createRecommendation($this->playerId, $ka['kingdomaward_id'], $ka['award_id']);
        $this->fixture->createAward($this->to, $this->playerId, ['kingdomaward_id' => $ka['kingdomaward_id'], 'rank' => 2]);
        $dupAward = $this->fixture->createAward($this->from, $this->playerId, ['kingdomaward_id' => $ka['kingdomaward_id'], 'rank' => 2]);

        $res = $this->court->moveAward($dupAward, $this->to);
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('already has this award', $res['error']);

        $this->fixture->createAward($this->to, $this->playerId, ['kingdomaward_id' => $ka['kingdomaward_id'], 'rank' => 5, 'recommendations_id' => $rec]);
        $dupRec = $this->fixture->createAward($this->from, $this->playerId, ['kingdomaward_id' => $ka['kingdomaward_id'], 'rank' => 6, 'recommendations_id' => $rec]);

        $res = $this->court->moveAward($dupRec, $this->to);
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('recommendation', $res['error']);
        $this->assertSame($this->from, (int)$this->fixture->fetchAward($dupRec)['court_id']);
    }
}
