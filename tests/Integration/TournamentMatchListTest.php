<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * GetMatches returns one row per match, however many fighters sit behind each
 * side. A team links several players to one participant, which must not repeat
 * the match.
 */
final class TournamentMatchListTest extends TestCase
{
    private LegendFixture $fixture;
    private int $park = 0;
    private int $tournament = 0;

    /** No bracket row is needed: GetMatches filters on the id alone. */
    private int $bracket = 987654;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture    = LegendFixture::create();
        $this->park       = $this->fixture->firstParkId();
        $this->tournament = $this->fixture->addTournament($this->fixture->kingdomIdForPark($this->park), $this->park, date('Y-m-d H:i:s'));
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'match WHERE tournament_id = ' . $this->tournament);
            $this->fixture->cleanup();
        }
    }

    /** @param list<int> $mundaneIds */
    private function entrant(string $alias, array $mundaneIds): int
    {
        $pdo = $this->fixture->pdo();
        $pdo->prepare('INSERT INTO ' . DB_PREFIX . 'participant (tournament_id, bracket_id, alias, unit_id, park_id, kingdom_id) VALUES (?, ?, ?, 0, 0, 0)')
            ->execute([$this->tournament, $this->bracket, $alias]);
        $participantId = (int) $pdo->lastInsertId();
        foreach ($mundaneIds as $mundaneId) {
            $pdo->prepare('INSERT INTO ' . DB_PREFIX . 'participant_mundane (participant_id, mundane_id, tournament_id, bracket_id) VALUES (?, ?, ?, ?)')
                ->execute([$participantId, $mundaneId, $this->tournament, $this->bracket]);
        }

        return $participantId;
    }

    private function addMatch(int $p1, int $p2, int $order): void
    {
        $this->fixture->pdo()->prepare('INSERT INTO ' . DB_PREFIX . "match (tournament_id, bracket_id, round, `match`, `order`, participant_1_id, participant_2_id, result, score) VALUES (?, ?, 1, ?, ?, ?, ?, '', '')")
            ->execute([$this->tournament, $this->bracket, $order, $order, $p1, $p2]);
    }

    private function player(string $suffix): int
    {
        return $this->fixture->addPlayer($this->park, $suffix)['mundane_id'];
    }

    /** @return list<array<string, mixed>> */
    private function listMatches(): array
    {
        $r = (new Tournament())->GetMatches(['BracketId' => $this->bracket]);
        $this->assertSame(0, $r['Status']);

        return $r['Detail'];
    }

    public function test_team_match_is_listed_once(): void
    {
        $red  = $this->entrant('Red Team', [$this->player('r1'), $this->player('r2'), $this->player('r3')]);
        $blue = $this->entrant('Blue Team', [$this->player('b1'), $this->player('b2')]);
        $this->addMatch($red, $blue, 1);
        $this->addMatch($blue, $red, 2);

        $matches = $this->listMatches();

        $this->assertCount(2, $matches);
        $this->assertSame(['Red Team', 'Blue Team'], [$matches[0]['Participant1Alias'], $matches[0]['Participant2Alias']]);
    }

    public function test_linked_player_with_empty_alias_is_named_by_persona(): void
    {
        $fighter = $this->player('named');
        $persona = (string) $this->fixture->value('mundane', 'persona', 'mundane_id = ' . $fighter);
        $this->addMatch($this->entrant('', [$fighter]), $this->entrant('Walk-in', []), 1);

        $matches = $this->listMatches();

        $this->assertCount(1, $matches);
        $this->assertSame($persona, $matches[0]['Participant1Alias']);
        $this->assertSame('Walk-in', $matches[0]['Participant2Alias']);
    }
}
