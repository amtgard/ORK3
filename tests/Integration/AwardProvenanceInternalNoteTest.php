<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The (i) award-info modal's Officer Only note: Court.InternalNote reaches only a
 * viewer who passes Court::canManage for the conferring court. Everyone else
 * (anonymous, the recipient, another park's officer) gets no key at all.
 */
final class AwardProvenanceInternalNoteTest extends TestCase
{
    private CourtFixture $fx;
    private int $k = 0;
    private int $p = 0;
    private int $recipient = 0;
    private int $awardsId = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fx = CourtFixture::create();
        $this->k  = $this->fx->firstKingdomId();
        $this->p  = $this->fx->firstParkId($this->k);
        $this->recipient = $this->fx->createPlayer('ain-recip', $this->k, $this->p)['mundane_id'];
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
    }

    /** A finalized park court that gave the recipient one award, with these notes. */
    private function givenAward(string $notes, string $courtStatus = 'complete'): int
    {
        $ka    = $this->fx->firstKingdomAwardId($this->k);
        $court = $this->fx->createCourt(['kingdom_id' => $this->k, 'park_id' => $this->p, 'status' => $courtStatus, 'court_date' => date('Y-m-d')]);
        $line  = $this->fx->createAward($court, $this->recipient, [
            'kingdomaward_id' => (int) $ka['kingdomaward_id'],
            'status'          => 'given',
            'notes'           => $notes,
            'public_comment'  => 'For valour',
        ]);
        $awardsId = $this->fx->createLedgerAward($this->recipient, (int) $ka['kingdomaward_id'], (int) $ka['award_id'], 0);
        $this->fx->pdo()->prepare('UPDATE ' . DB_PREFIX . 'court_award SET award_id = ? WHERE court_award_id = ?')
            ->execute([$awardsId, $line]);

        return $awardsId;
    }

    private function courtFor(int $awardsId, int $viewer): array
    {
        $info = (new \AwardProvenance())->award_provenance($awardsId, $viewer);
        $this->assertIsArray($info);
        $this->assertIsArray($info['Court'], 'The finalized court line is found.');

        return $info['Court'];
    }

    public function testParkManagerSeesTheTrimmedNote(): void
    {
        $id  = $this->givenAward("  Regent objects\n<b>hold</b>  ");
        $mgr = $this->fx->createPlayer('ain-mgr', $this->k, $this->p)['mundane_id'];
        $this->fx->insertScopedAuth($mgr, $this->p, 0, 'edit');

        $this->assertSame("Regent objects\n<b>hold</b>", $this->courtFor($id, $mgr)['InternalNote'] ?? null);
    }

    public function testKingdomManagerSeesTheNote(): void
    {
        $id  = $this->givenAward('Regent objects');
        $mgr = $this->fx->createPlayer('ain-kmgr', $this->k, $this->p)['mundane_id'];
        $this->fx->insertScopedAuth($mgr, 0, $this->k, 'edit');

        $this->assertSame('Regent objects', $this->courtFor($id, $mgr)['InternalNote'] ?? null);
    }

    public function testAnonymousRecipientAndOtherParkOfficerGetNoKey(): void
    {
        $id = $this->givenAward('Regent objects');
        $other = $this->fx->createPlayer('ain-other', $this->k, $this->p)['mundane_id'];
        $otherPark = $this->fx->secondParkId($this->k, $this->p);
        $this->assertGreaterThan(0, $otherPark, 'This case needs a second park.');
        $this->fx->insertScopedAuth($other, $otherPark, 0, 'edit');

        foreach (['anonymous' => 0, 'recipient' => $this->recipient, 'other park officer' => $other] as $who => $viewer) {
            $court = $this->courtFor($id, $viewer);
            $this->assertArrayNotHasKey('InternalNote', $court, $who . ' must not get the internal note.');
            $this->assertStringNotContainsString('Regent objects', json_encode($court), $who);
        }
    }

    public function testARecipientWhoManagesTheCourtGetsNoKey(): void
    {
        $id = $this->givenAward('Regent objects');
        $this->fx->insertScopedAuth($this->recipient, $this->p, 0, 'edit');

        $this->assertArrayNotHasKey('InternalNote', $this->courtFor($id, $this->recipient));
    }

    public function testAHiddenRecReasonCopiedIntoNotesNeedsRecVisibility(): void
    {
        // A kingdom-level hide on a PARK court: the park manager may not see the rec,
        // but "Add to Court" on the profile copies its reason into the line's notes.
        $ka  = $this->fx->firstKingdomAwardId($this->k);
        $rec = $this->fx->createRecommendation($this->recipient, (int) $ka['kingdomaward_id'], (int) $ka['award_id'], ['monarchy_only' => 2, 'reason' => 'secret reason']);
        $id  = $this->givenAward(' secret reason ');
        $this->fx->pdo()->prepare('UPDATE ' . DB_PREFIX . 'court_award SET recommendations_id = ? WHERE award_id = ?')
            ->execute([$rec, $id]);
        $park = $this->fx->createPlayer('ain-hpark', $this->k, $this->p)['mundane_id'];
        $this->fx->insertScopedAuth($park, $this->p, 0, 'edit');
        $kingdom = $this->fx->createPlayer('ain-hking', $this->k, $this->p)['mundane_id'];
        $this->fx->insertScopedAuth($kingdom, 0, $this->k, 'edit');

        $this->assertArrayNotHasKey('InternalNote', $this->courtFor($id, $park));
        $this->assertSame('secret reason', $this->courtFor($id, $kingdom)['InternalNote'] ?? null);
    }

    public function testBlankNoteGivesNoKeyEvenToAManager(): void
    {
        $id  = $this->givenAward("  \n ");
        $mgr = $this->fx->createPlayer('ain-mgr2', $this->k, $this->p)['mundane_id'];
        $this->fx->insertScopedAuth($mgr, $this->p, 0, 'edit');

        $this->assertArrayNotHasKey('InternalNote', $this->courtFor($id, $mgr));
    }

    public function testUnfinalizedCourtShowsNoCourtLineAtAll(): void
    {
        $id  = $this->givenAward('Regent objects', 'published');
        $mgr = $this->fx->createPlayer('ain-mgr3', $this->k, $this->p)['mundane_id'];
        $this->fx->insertScopedAuth($mgr, $this->p, 0, 'edit');

        $info = (new \AwardProvenance())->award_provenance($id, $mgr);
        $this->assertNull($info['Court']);
    }
}
