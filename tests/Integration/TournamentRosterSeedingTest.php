<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Tournament roster, seeding and search behaviour behind the tournament page:
 *  - a team entered in a bracket is not listed as an individual registrant;
 *  - "Random + Manual Adjust" draws in the order the reeve dragged, once they have;
 *  - the Add Tournament event search can be limited to recent and upcoming events;
 *  - Quick Bracket keeps the weapon style it was given.
 */
final class TournamentRosterSeedingTest extends TestCase
{
    private LegendFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;
    private string $token = '';
    private int $tournament = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture    = LegendFixture::create();
        $this->park       = $this->fixture->firstParkId();
        $this->kingdom    = $this->fixture->kingdomIdForPark($this->park);
        $this->token      = $this->fixture->addSession($this->fixture->addOrkAdmin($this->park));
        $this->tournament = $this->fixture->addTournament($this->kingdom, $this->park, date('Y-m-d H:i:s', strtotime('+2 days')));
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $pdo = $this->fixture->pdo();
            $tid = (int) $this->tournament;
            $pdo->exec('DELETE ptm FROM ' . DB_PREFIX . 'participant_team_members ptm JOIN ' . DB_PREFIX . 'participant_teams pt ON pt.team_id = ptm.team_id WHERE pt.tournament_id = ' . $tid);
            foreach (['participant_teams', 'match', 'tournament_event', 'tournament_seq', 'bracket'] as $table) {
                $pdo->exec('DELETE FROM ' . DB_PREFIX . $table . ' WHERE tournament_id = ' . $tid);
            }
            $this->fixture->cleanup();
        }
    }

    private function lib(): Tournament
    {
        return new Tournament();
    }

    private function addBracket(string $seeding, string $participants = 'individual', string $method = 'single'): int
    {
        $r = $this->lib()->AddBracket([
            'Token' => $this->token, 'TournamentId' => $this->tournament, 'Style' => 'Single Sword', 'StyleNote' => '',
            'Method' => $method, 'Rings' => 1, 'Participants' => $participants, 'Seeding' => $seeding,
            'DurationMinutes' => 0, 'BestOf' => 1,
        ]);
        $this->assertSame(0, $r['Status'], 'AddBracket: ' . json_encode($r));

        return (int) $r['Detail'];
    }

    /** @param array<string, mixed> $extra */
    private function addEntrant(int $bracket, string $alias, array $extra = []): int
    {
        $r = $this->lib()->AddParticipant(array_merge([
            'Token' => $this->token, 'TournamentId' => $this->tournament, 'BracketId' => $bracket,
            'ParticipantId' => 0, 'Alias' => $alias, 'MundaneId' => 0,
        ], $extra));
        $this->assertSame(0, $r['Status'], 'AddParticipant: ' . json_encode($r));

        return (int) $r['Detail']['ParticipantId'];
    }

    /** @return list<string> */
    private function registrantAliases(): array
    {
        $r = $this->lib()->GetRegistrants(['TournamentId' => $this->tournament]);
        $this->assertSame(0, $r['Status']);

        return array_map(fn ($row) => (string) $row['Alias'], $r['Detail']);
    }

    /** Round-1 pairings as sorted alias pairs, e.g. ['A|H', 'B|G']. @return list<string> */
    private function roundOnePairs(int $bracket): array
    {
        $r = $this->lib()->GetMatches(['BracketId' => $bracket]);
        $this->assertSame(0, $r['Status']);
        $pairs = [];
        foreach ($r['Detail'] as $m) {
            if ((int) $m['Round'] !== 1) {
                continue;
            }
            $pair = [(string) $m['Participant1Alias'], (string) $m['Participant2Alias']];
            sort($pair);
            $pairs[] = implode('|', $pair);
        }
        sort($pairs);

        return $pairs;
    }

    /** @return array<string, mixed> */
    private function register(string $alias, int $mundane = 0): array
    {
        return $this->lib()->RegisterParticipant([
            'Token' => $this->token, 'TournamentId' => $this->tournament, 'Alias' => $alias, 'MundaneId' => $mundane,
        ]);
    }

    public function test_registering_the_same_fighter_twice_keeps_one_row(): void
    {
        $mid = $this->fixture->addPlayer($this->park, 'reg-twice')['mundane_id'];
        foreach ([['Linked Fighter', $mid], ['Walk In', 0]] as [$alias, $mundane]) {
            $first  = $this->register($alias, $mundane);
            $second = $this->register($mundane ? 'Another Name' : '  walk in ', $mundane);
            $this->assertSame(0, $second['Status'], json_encode($second));
            $this->assertTrue($second['Detail']['AlreadyRegistered']);
            $this->assertSame($first['Detail']['ParticipantNumber'], $second['Detail']['ParticipantNumber']);
        }
        $this->assertSame(['Linked Fighter', 'Walk In'], $this->registrantAliases());
    }

    public function test_linked_and_unlinked_entries_cannot_share_a_name(): void
    {
        $one = $this->fixture->addPlayer($this->park, 'reg-one')['mundane_id'];
        $two = $this->fixture->addPlayer($this->park, 'reg-two')['mundane_id'];
        $this->assertSame(0, $this->register('Sir Typed')['Status']);
        $this->assertSame(0, $this->register('Sir Searched', $one)['Status']);

        foreach ([$this->register('sir typed', $two), $this->register('Sir Searched')] as $refused) {
            $this->assertNotSame(0, $refused['Status']);
            $this->assertStringContainsString('already registered as #', (string) $refused['Detail']);
        }
        $this->assertSame(['Sir Typed', 'Sir Searched'], $this->registrantAliases());
    }

    public function test_two_different_players_may_share_a_name(): void
    {
        $one = $this->fixture->addPlayer($this->park, 'reg-same-a')['mundane_id'];
        $two = $this->fixture->addPlayer($this->park, 'reg-same-b')['mundane_id'];
        $this->assertSame(0, $this->register('Twin', $one)['Status']);
        $this->assertSame(0, $this->register('Twin', $two)['Status']);
        $this->assertSame(['Twin', 'Twin'], $this->registrantAliases());
    }

    public function test_team_entered_in_a_bracket_is_not_an_individual_registrant(): void
    {
        $bracket = $this->addBracket('manual', 'team');
        $red     = $this->fixture->addPlayer($this->park, 'team-red')['mundane_id'];
        $blue    = $this->fixture->addPlayer($this->park, 'team-blue')['mundane_id'];
        $this->addEntrant($bracket, 'Red & Blue', ['Members' => [['MundaneId' => $red], ['MundaneId' => $blue]]]);

        $aliases = $this->registrantAliases();

        $this->assertNotContains('Red & Blue', $aliases, 'a team is listed under Teams, not as a person');
        $this->assertCount(2, $aliases, 'both members are registered individuals');
        $teamEntrant = (int) $this->fixture->value('participant', 'participant_number', 'bracket_id = ' . $bracket . " AND alias = 'Red & Blue'");
        $this->assertSame(0, $teamEntrant, 'a team carries no player number');
    }

    public function test_legacy_team_registration_row_is_not_listed_as_a_person(): void
    {
        // Before the fix, Add Team also wrote a person-style registration row carrying
        // the team's name and the number of the team's bracket entrant.
        $bracket = $this->addBracket('manual', 'team');
        $pdo     = $this->fixture->pdo();
        $pdo->prepare('INSERT INTO ' . DB_PREFIX . 'participant (tournament_id, bracket_id, alias, unit_id, park_id, kingdom_id, participant_number) VALUES (?, NULL, ?, 0, 0, 0, 901)')
            ->execute([$this->tournament, 'Old & Team']);
        $pdo->prepare('INSERT INTO ' . DB_PREFIX . 'participant (tournament_id, bracket_id, alias, unit_id, park_id, kingdom_id, participant_number) VALUES (?, ?, ?, 0, 0, 0, 901)')
            ->execute([$this->tournament, $bracket, 'Old & Team']);
        $entrant = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO ' . DB_PREFIX . 'participant_teams (tournament_id, bracket_id, participant_id, name, team_number) VALUES (?, ?, ?, ?, 1)')
            ->execute([$this->tournament, $bracket, $entrant, 'Old & Team']);
        $pdo->prepare('INSERT INTO ' . DB_PREFIX . 'participant (tournament_id, bracket_id, alias, unit_id, park_id, kingdom_id, participant_number) VALUES (?, NULL, ?, 0, 0, 0, 902)')
            ->execute([$this->tournament, 'Walk-in Fighter']);

        $this->assertSame(['Walk-in Fighter'], $this->registrantAliases());
    }

    public function test_random_manual_draws_in_the_dragged_order(): void
    {
        $names  = ['Alder', 'Birch', 'Cedar', 'Dogwood', 'Elm', 'Fir', 'Ginkgo', 'Hazel'];
        $manual = $this->addBracket('manual');
        $mixed  = $this->addBracket('random-manual');
        $ids    = ['manual' => [], 'mixed' => []];
        foreach ($names as $name) {
            $ids['manual'][] = $this->addEntrant($manual, $name);
            $ids['mixed'][]  = $this->addEntrant($mixed, $name);
        }
        // The reeve drags both rosters into the same, non-alphabetical order.
        $order = [5, 2, 7, 0, 3, 6, 1, 4];
        foreach (['manual' => $manual, 'mixed' => $mixed] as $key => $bracket) {
            $r = $this->lib()->ReorderSeeds([
                'Token' => $this->token, 'TournamentId' => $this->tournament, 'BracketId' => $bracket,
                'Order' => array_map(fn ($i) => $ids[$key][$i], $order),
            ]);
            $this->assertSame(0, $r['Status'], 'ReorderSeeds: ' . json_encode($r));
        }
        foreach ([$manual, $mixed] as $bracket) {
            $g = $this->lib()->GenerateMatches(['Token' => $this->token, 'TournamentId' => $this->tournament, 'BracketId' => $bracket]);
            $this->assertSame(0, $g['Status'], 'GenerateMatches: ' . json_encode($g));
        }

        $this->assertSame($this->roundOnePairs($manual), $this->roundOnePairs($mixed), 'the dragged order is the draw');
        $this->assertCount(4, $this->roundOnePairs($mixed));
    }

    public function test_random_manual_without_a_dragged_order_still_draws(): void
    {
        $bracket = $this->addBracket('random-manual');
        foreach (['Alder', 'Birch', 'Cedar', 'Dogwood'] as $name) {
            $this->addEntrant($bracket, $name);
        }
        $g = $this->lib()->GenerateMatches(['Token' => $this->token, 'TournamentId' => $this->tournament, 'BracketId' => $bracket]);

        $this->assertSame(0, $g['Status']);
        $this->assertCount(2, $this->roundOnePairs($bracket));
    }

    public function test_event_search_can_be_limited_to_recent_and_upcoming_events(): void
    {
        $recent = $this->fixture->pastEvent($this->park, 'tnsearch-recent');      // 30 days ago
        $old    = $this->fixture->pastEvent($this->park, 'tnsearch-old');
        $this->fixture->pdo()->prepare(
            'UPDATE ' . DB_PREFIX . 'event_calendardetail SET event_start = NOW() - INTERVAL 400 DAY, event_end = NOW() - INTERVAL 399 DAY WHERE event_calendardetail_id = ?'
        )->execute([$old]);
        $name = (string) $this->fixture->value('event', 'name', 'event_id = ' . $this->fixture->eventIdForDetail($recent));
        $term = substr($name, 0, max(2, (int) strpos($name, 'tnsearch')));
        $ids  = fn (array $r) => array_map(fn ($row) => (int) $row['EcdId'], $r['Detail']);

        $all    = $ids($this->lib()->SearchEvents($term, $this->kingdom));
        $window = $ids($this->lib()->SearchEvents($term, $this->kingdom, 60));

        $this->assertContains($old, $all, 'without a window, old events can still be linked');
        $this->assertContains($recent, $window);
        $this->assertNotContains($old, $window, 'a 400-day-old event is outside a 60-day window');
    }

    public function test_quick_bracket_keeps_its_weapon_style(): void
    {
        $r = $this->lib()->CreateQuickBracket(['Token' => $this->token, 'TournamentId' => $this->tournament, 'Method' => 'single', 'DrawSize' => 8, 'Style' => 'Florentine']);
        if (($r['Status'] ?? 1) !== 0 && str_contains((string) ($r['Error'] ?? $r['Detail'] ?? ''), 'migration')) {
            $this->markTestSkipped('draw_size migration not applied to the test database.');
        }
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame('Florentine', (string) $this->fixture->value('bracket', 'style', 'bracket_id = ' . (int) $r['Detail']));

        $default = $this->lib()->CreateQuickBracket(['Token' => $this->token, 'TournamentId' => $this->tournament, 'Method' => 'double', 'DrawSize' => 4]);
        $this->assertSame('Open Weapons', (string) $this->fixture->value('bracket', 'style', 'bracket_id = ' . (int) $default['Detail']));

        $bad = $this->lib()->CreateQuickBracket(['Token' => $this->token, 'TournamentId' => $this->tournament, 'Method' => 'single', 'DrawSize' => 8, 'Style' => 'Laser Sword']);
        $this->assertNotSame(0, $bad['Status'], 'an unknown style is refused');
    }
}
