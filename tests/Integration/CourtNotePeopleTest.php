<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A court note's associated people (ork_court_note_person): the players a non-award
 * line is about. Optional, several per note, kept in the order they were picked.
 */
final class CourtNotePeopleTest extends TestCase
{
    private CourtFixture $fixture;
    private Court $court;
    private int $courtId;
    /** @var list<int> */
    private array $people = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = CourtFixture::create();
        $this->court   = new Court();
        $kid           = $this->fixture->firstKingdomId();
        $this->courtId = $this->fixture->createCourt(['kingdom_id' => $kid, 'status' => 'draft']);
        foreach (['outgoing', 'incoming', 'autocrat'] as $tag) {
            $this->people[] = (int) $this->fixture->createPlayer($tag, $kid)['mundane_id'];
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /** @return list<int> the note's people as read back through getCourtNotes() */
    private function peopleOf(int $noteId): array
    {
        foreach ($this->court->getCourtNotes($this->courtId) as $note) {
            if ($note['CourtNoteId'] === $noteId) {
                return array_column($note['People'], 'MundaneId');
            }
        }
        $this->fail('The note is missing.');
    }

    public function testANoteKeepsItsPeopleInTheOrderTheyWerePicked(): void
    {
        [$a, $b] = $this->people;
        $note = $this->court->addNote($this->courtId, 'Champion changeover', '', 'bottom', 0, [$b, $a]);

        $this->assertSame([$b, $a], array_column($note['People'], 'MundaneId'), 'the add returns the people it stored');
        $this->assertSame([$b, $a], $this->peopleOf($note['CourtNoteId']));
        $this->assertNotSame('', $note['People'][0]['Persona']);
    }

    public function testPeopleAreOptional(): void
    {
        $note = $this->court->addNote($this->courtId, 'Announcements', '', 'bottom', 0);

        $this->assertSame([], $note['People']);
        $this->assertSame([], $this->peopleOf($note['CourtNoteId']));
    }

    public function testRepeatsAndIdsThatAreNotPlayersAreDropped(): void
    {
        [$a] = $this->people;
        $note = $this->court->addNote($this->courtId, 'Changeover', '', 'bottom', 0, [$a, $a, 0, -3, 999999999]);

        $this->assertSame([$a], $this->peopleOf($note['CourtNoteId']));
    }

    public function testAnEditReplacesThePeopleAndNullLeavesThemAlone(): void
    {
        [$a, $b, $c] = $this->people;
        $id = $this->court->addNote($this->courtId, 'Changeover', '', 'bottom', 0, [$a, $b])['CourtNoteId'];

        $this->assertTrue($this->court->updateNote($id, 'Changeover', 'Swords', [$c]));
        $this->assertSame([$c], $this->peopleOf($id));

        $this->assertTrue($this->court->updateNote($id, 'Changeover', 'Swords again'));
        $this->assertSame([$c], $this->peopleOf($id), 'an edit that sends no people keeps them');

        $this->assertTrue($this->court->updateNote($id, 'Changeover', 'Swords again', []));
        $this->assertSame([], $this->peopleOf($id), 'an empty list clears them');
    }

    public function testRemovingTheNoteRemovesItsPeople(): void
    {
        [$a] = $this->people;
        $id = $this->court->addNote($this->courtId, 'Changeover', '', 'bottom', 0, [$a])['CourtNoteId'];
        $this->court->removeNote($id);

        $left = (int) $this->fixture->pdo()->query(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'court_note_person WHERE court_note_id = ' . $id
        )->fetchColumn();
        $this->assertSame(0, $left);
    }
}
