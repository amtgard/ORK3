<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The Tournament Report and the xlsx export read places from
 * Tournament::GetStandings, and name nobody champion of an unfinished bracket.
 */
final class TournamentReportsTest extends TestCase
{
    private LegendFixture $fixture;
    private int $park = 0;
    private int $tournament = 0;
    private string $when = '';
    private int $order = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = LegendFixture::create();
        $this->park    = $this->fixture->firstParkId();
        // A date nothing else uses, so report scopes (and their cache keys) hold only this test.
        $this->when       = sprintf('%04d-%02d-%02d', random_int(1971, 1999), random_int(1, 12), random_int(1, 28));
        $this->tournament = $this->fixture->addTournament($this->fixture->kingdomIdForPark($this->park), $this->park, $this->when . ' 12:00:00');
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $pdo = $this->fixture->pdo();
            $tid = (int)$this->tournament;
            $pdo->exec('DELETE FROM ' . DB_PREFIX . 'point_score WHERE bracket_id IN (SELECT bracket_id FROM ' . DB_PREFIX . 'bracket WHERE tournament_id = ' . $tid . ')');
            foreach (['match', 'participant_team_members', 'participant_teams', 'bracket'] as $table) {
                $pdo->exec('DELETE FROM ' . DB_PREFIX . $table . ' WHERE tournament_id = ' . $tid);
            }
            $this->fixture->cleanup();
        }
    }

    // ---- builders --------------------------------------------------------

    /** @param array<string, mixed> $values */
    private function insert(string $table, array $values): int
    {
        $pdo  = $this->fixture->pdo();
        $cols = implode(', ', array_map(fn ($c) => "`$c`", array_keys($values)));
        $pdo->prepare('INSERT INTO ' . DB_PREFIX . "$table ($cols) VALUES (" . implode(', ', array_fill(0, count($values), '?')) . ')')
            ->execute(array_values($values));

        return (int)$pdo->lastInsertId();
    }

    private function bracket(string $method, string $status = 'complete', string $participants = 'individual', string $note = ''): int
    {
        return $this->insert('bracket', [
            'tournament_id' => $this->tournament, 'style' => 'Single Sword', 'style_note' => $note,
            'method' => $method, 'rings' => 1, 'participants' => $participants, 'status' => $status,
            'point_rounds' => $method === 'points' ? 1 : null,
        ]);
    }

    private function entrant(int $bracket, string $alias, int $number, string $status = 'active', int $mundane = 0): int
    {
        $pid = $this->insert('participant', [
            'tournament_id' => $this->tournament, 'bracket_id' => $bracket ?: null, 'alias' => $alias, 'unit_id' => 0,
            'park_id' => $this->park, 'kingdom_id' => 0, 'participant_number' => $number, 'status' => $status,
        ]);
        if ($mundane > 0) {
            $this->insert('participant_mundane', [
                'participant_id' => $pid, 'mundane_id' => $mundane, 'tournament_id' => $this->tournament, 'bracket_id' => $bracket,
            ]);
        }

        return $pid;
    }

    /** @param list<int> $members */
    private function team(int $bracket, string $name, int $teamNumber, array $members): int
    {
        $pid  = $this->entrant($bracket, $name, 0);
        $team = $this->insert('participant_teams', [
            'tournament_id' => $this->tournament, 'bracket_id' => $bracket, 'participant_id' => $pid,
            'name' => $name, 'team_number' => $teamNumber,
        ]);
        foreach ($members as $mid) {
            $this->insert('participant_team_members', ['team_id' => $team, 'mundane_id' => $mid, 'tournament_id' => $this->tournament]);
            $this->insert('participant_mundane', [
                'participant_id' => $pid, 'mundane_id' => $mid, 'tournament_id' => $this->tournament, 'bracket_id' => $bracket,
            ]);
        }

        return $pid;
    }

    private function fight(int $bracket, int $p1, int $p2, ?string $result, int $round = 1, string $side = 'winners', int $voided = 0, int $match = 0): void
    {
        $this->order++;
        $this->insert('match', [
            'tournament_id' => $this->tournament, 'bracket_id' => $bracket, 'round' => $round, 'match' => $match ?: $this->order,
            'order' => $this->order, 'resolution_order' => 0, 'participant_1_id' => $p1, 'participant_2_id' => $p2,
            'result' => $result, 'score' => '', 'bouts' => '', 'bracket_side' => $side, 'voided' => $voided,
            'created' => date('Y-m-d H:i:s'),
        ]);
    }

    private function player(string $suffix): int
    {
        return $this->fixture->addPlayer($this->park, $suffix)['mundane_id'];
    }

    private function persona(int $mundane): string
    {
        return (string)$this->fixture->value('mundane', 'persona', 'mundane_id = ' . $mundane);
    }

    /** Four fighters, no 3rd place match. Complete: all fought. Otherwise only the first semifinal. */
    private function singleOfFour(string $status = 'complete', string $note = ''): int
    {
        $b = $this->bracket('single', $status, 'individual', $note);
        [$a, $bb, $c, $d] = [$this->entrant($b, 'Ann', 1), $this->entrant($b, 'Bob', 2), $this->entrant($b, 'Cat', 3), $this->entrant($b, 'Dan', 4)];
        $live = $status !== 'complete';
        $this->fight($b, $a, $c, '1-wins', 1, 'winners', 0, 1);
        $this->fight($b, $bb, $d, $live ? null : '1-wins', 1, 'winners', 0, 2);
        $this->fight($b, $a, $live ? 0 : $bb, $live ? null : '1-wins', 2, 'winners', 0, 1);

        return $b;
    }

    /** @return list<string> "place:alias", sorted */
    private function places(int $bracket): array
    {
        $r   = (new TournamentReport())->GetBracketPlacements(['BracketId' => $bracket]);
        $out = array_map(fn ($p) => $p['Place'] . ':' . $p['Alias'], $r['Placements']);
        sort($out);

        return $out;
    }

    /** @return array<string, list<list<string>>> sheet name => rows of cell text */
    private function workbook(): array
    {
        $r = (new TournamentExport())->BuildWorkbook(['TournamentId' => $this->tournament]);
        $this->assertSame(0, $r['Status']['Status']);
        $bytes = (string)file_get_contents($r['Path']);
        $parts = [];
        // SimpleXlsx writes stored (uncompressed) zip entries.
        for ($at = 0; substr($bytes, $at, 4) === "PK\x03\x04";) {
            $h    = unpack('Vsize', substr($bytes, $at + 18, 4));
            $n    = unpack('vname/vextra', substr($bytes, $at + 26, 4));
            $name = substr($bytes, $at + 30, $n['name']);
            $from = $at + 30 + $n['name'] + $n['extra'];
            $parts[$name] = substr($bytes, $from, $h['size']);
            $at = $from + $h['size'];
        }
        $book   = simplexml_load_string($parts['xl/workbook.xml']);
        $shared = [];
        if (isset($parts['xl/sharedStrings.xml'])) {
            foreach (simplexml_load_string($parts['xl/sharedStrings.xml'])->si as $si) {
                $shared[] = (string)$si->t;
            }
        }
        $sheets = [];
        $i      = 0;
        foreach ($book->sheets->sheet as $sheet) {
            $xml  = simplexml_load_string($parts['xl/worksheets/sheet' . (++$i) . '.xml']);
            $rows = [];
            foreach ($xml->sheetData->row as $row) {
                $cells = [];
                foreach ($row->c as $c) {
                    preg_match('/^[A-Z]+/', (string)$c['r'], $m);
                    $col = 0;
                    foreach (str_split($m[0]) as $letter) {
                        $col = $col * 26 + ord($letter) - 64;
                    }
                    while (count($cells) < $col - 1) {
                        $cells[] = '';
                    }
                    $type = (string)$c['t'];
                    $cells[] = $type === 'inlineStr' ? (string)$c->is->t : ($type === 's' ? $shared[(int)$c->v] : (string)$c->v);
                }
                $rows[] = $cells;
            }
            $sheets[(string)$sheet['name']] = $rows;
        }

        return $sheets;
    }

    /**
     * @param list<list<string>> $rows
     * @return list<list<string>> rows whose first cell is $first
     */
    private function rowsStarting(array $rows, string $first): array
    {
        return array_values(array_filter($rows, fn ($r) => ($r[0] ?? '') === $first));
    }

    /** @param array<string, mixed> $extra */
    private function scope(array $extra = []): array
    {
        return $extra + ['ParkId' => $this->park, 'DateFrom' => $this->when, 'DateTo' => $this->when, 'Nonce' => uniqid('', true)];
    }

    // ---- placements ------------------------------------------------------

    public function test_both_semifinal_losers_are_third(): void
    {
        $this->assertSame(['1:Ann', '2:Bob', '3:Cat', '3:Dan'], $this->places($this->singleOfFour()));
    }

    public function test_unfinished_bracket_has_no_places(): void
    {
        $this->assertSame([], $this->places($this->singleOfFour('active')));
    }

    public function test_disqualified_points_fighter_takes_no_place(): void
    {
        $b = $this->bracket('points', 'finalized');
        foreach (['Ann' => [10, 'active'], 'Bob' => [5, 'active'], 'Cheat' => [100, 'disqualified']] as $alias => [$score, $status]) {
            $pid = $this->entrant($b, $alias, ++$this->order, $status);
            $this->insert('point_score', ['bracket_id' => $b, 'participant_id' => $pid, 'round' => 1, 'points' => $score]);
        }

        $this->assertSame(['1:Ann', '2:Bob'], $this->places($b));
    }

    public function test_linked_player_with_empty_alias_is_named_on_the_podium(): void
    {
        $mid = $this->player('champ');
        $b   = $this->bracket('single');
        $this->fight($b, $this->entrant($b, '', 1, 'active', $mid), $this->entrant($b, 'Bob', 2), '1-wins');

        $this->assertSame(['1:' . $this->persona($mid), '2:Bob'], $this->places($b));
    }

    // ---- report ----------------------------------------------------------

    public function test_team_champions_lists_every_joint_champion(): void
    {
        $b     = $this->bracket('round-robin', 'finalized', 'team');
        $red   = $this->team($b, 'Red', 1, [$this->player('t1')]);
        $blue  = $this->team($b, 'Blue', 2, [$this->player('t2')]);
        $green = $this->team($b, 'Green', 3, [$this->player('t3')]);
        $this->fight($b, $red, $blue, '1-wins');
        $this->fight($b, $blue, $green, '1-wins');
        $this->fight($b, $green, $red, '1-wins');

        $detail = (new TournamentReport())->GetTeamChampions($this->scope())['Detail'];

        $this->assertCount(1, $detail);
        $names = array_column($detail[0]['Champions'], 'TeamName');
        sort($names);
        $this->assertSame(['Blue', 'Green', 'Red'], $names);
        $this->assertCount(1, $detail[0]['Champions'][0]['Members']);
        $this->assertSame([], $detail[0]['RunnersUp']);
    }

    public function test_ironman_only_record_has_no_win_rate_and_replayed_streak(): void
    {
        $mid = $this->player('iron');
        $b   = $this->bracket('ironman', 'finalized');
        $p   = $this->entrant($b, 'Iron', 1, 'active', $mid);
        $this->fight($b, $p, 0, '1-wins');
        $this->fight($b, $p, 0, '1-wins');
        // The stored column runs one high until something replays the fights.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'participant SET im_max_streak = 3 WHERE participant_id = ' . $p);

        $fighters = array_column((new TournamentReport())->GetFighterLeaderboard($this->scope())['Fighters'], null, 'MundaneId');
        $list     = (new TournamentReport())->GetTournamentList($this->scope())['Tournaments'];

        $this->assertSame(2, $fighters[$mid]['Wins']);
        $this->assertNull($fighters[$mid]['WinPct']);
        $this->assertSame(2, $fighters[$mid]['MaxStreak']);
        $this->assertNull($list[0]['TopParticipants'][0]['WinPct']);
    }

    public function test_ironman_fights_do_not_inflate_win_rate_elsewhere(): void
    {
        $mid = $this->player('mixed');
        $s   = $this->bracket('single');
        $this->fight($s, $this->entrant($s, '', 1, 'active', $mid), $this->entrant($s, 'Bob', 2), '2-wins');
        $i = $this->bracket('ironman', 'finalized');
        $this->fight($i, $this->entrant($i, '', 1, 'active', $mid), 0, '1-wins');

        $fighters = array_column((new TournamentReport())->GetFighterLeaderboard($this->scope())['Fighters'], null, 'MundaneId');

        $this->assertSame(1, $fighters[$mid]['Wins']);
        $this->assertSame(1, $fighters[$mid]['Losses']);
        $this->assertSame(0, (int)$fighters[$mid]['WinPct']);
        $this->assertNotNull($fighters[$mid]['WinPct']);
    }

    public function test_fighter_without_ironman_has_no_streak(): void
    {
        $mid = $this->player('nostreak');
        $s   = $this->bracket('single');
        $this->fight($s, $this->entrant($s, '', 1, 'active', $mid), $this->entrant($s, 'Bob', 2), '1-wins');

        $fighters = array_column((new TournamentReport())->GetFighterLeaderboard($this->scope())['Fighters'], null, 'MundaneId');

        $this->assertNull($fighters[$mid]['MaxStreak']);
        $this->assertSame(1, $fighters[$mid]['Championships']);
    }

    // ---- agreement with GetStandings -------------------------------------

    /** @return list<array<string, mixed>> */
    private function standings(int $bracket): array
    {
        return (new Tournament())->GetStandings(['BracketId' => $bracket])['Detail'];
    }

    /** Three-way cycle, then Ann wins a tiebreaker fight against Bob. */
    private function cycleWithTiebreaker(string $method, int $mundane): int
    {
        $b = $this->bracket($method);
        $a = $this->entrant($b, '', 1, 'active', $mundane);
        $o = $this->entrant($b, 'Bob', 2);
        $c = $this->entrant($b, 'Cat', 3);
        $this->fight($b, $a, $o, '1-wins');
        $this->fight($b, $o, $c, '1-wins');
        $this->fight($b, $c, $a, '1-wins');
        $this->fight($b, $a, $o, '1-wins', 2, 'tiebreaker');

        return $b;
    }

    public function test_tiebreaker_fights_stay_out_of_report_wins_and_losses(): void
    {
        $mid = $this->player('tb');
        $b   = $this->cycleWithTiebreaker('round-robin', $mid);
        $row = array_column($this->standings($b), null, 'MundaneId')[$mid];

        $f    = array_column((new TournamentReport())->GetFighterLeaderboard($this->scope())['Fighters'], null, 'MundaneId')[$mid];
        $list = (new TournamentReport())->GetTournamentList($this->scope())['Tournaments'][0]['TopParticipants'][0];

        $this->assertSame([1, 1], [$row['Wins'], $row['Losses']]);
        $this->assertSame([1, 1], [$f['Wins'], $f['Losses']]);
        $this->assertSame([1, 1], [$list['Wins'], $list['Losses']]);
        $this->assertSame(1, $f['Championships']);
    }

    public function test_swiss_export_shows_tiebreak_values_and_tiebreaker_grid(): void
    {
        $b    = $this->cycleWithTiebreaker('swiss', $this->player('sw'));
        $rows = $this->workbook()['#1 Single Sword'];
        $head = $this->rowsStarting($rows, 'Rank')[0];
        $top  = $rows[array_search($head, $rows, true) + 1];
        $first = $this->standings($b)[0];

        foreach (['Buchholz' => 'Buchholz', 'Sonneborn-Berger' => 'SonnebornBerger', 'Fought Wins' => 'FoughtWins', 'Head-to-head' => 'HeadToHead', 'Tiebreaker Pts' => 'TiebreakPoints', 'Points' => 'Points'] as $label => $key) {
            $at = array_search($label, $head, true);
            $this->assertNotFalse($at, $label);
            $this->assertEquals((float)$first[$key], (float)$top[$at], $label);
        }
        $this->assertContains(['Tiebreaker Grid'], $rows);
    }

    public function test_swiss_players_level_on_every_tiebreak_share_the_place(): void
    {
        $b = $this->bracket('swiss');
        [$a, $o, $c, $d] = [$this->entrant($b, 'Ann', 1), $this->entrant($b, 'Bob', 2), $this->entrant($b, 'Cat', 3), $this->entrant($b, 'Dan', 4)];
        $this->fight($b, $a, $c, '1-wins');
        $this->fight($b, $o, $d, '1-wins');

        $this->assertSame(['1:Ann', '1:Bob', '3:Cat', '3:Dan'], $this->places($b));
    }

    public function test_withdrawn_finalist_keeps_second_place(): void
    {
        $b = $this->bracket('single');
        [$a, $o, $c, $d] = [$this->entrant($b, 'Ann', 1), $this->entrant($b, 'Bob', 2, 'withdrawn'), $this->entrant($b, 'Cat', 3), $this->entrant($b, 'Dan', 4)];
        $this->fight($b, $a, $c, '1-wins', 1, 'winners', 0, 1);
        $this->fight($b, $o, $d, '1-wins', 1, 'winners', 0, 2);
        $this->fight($b, $a, $o, '1-wins', 2, 'winners', 0, 1);

        $this->assertSame(['1:Ann', '2:Bob', '3:Cat', '3:Dan'], $this->places($b));
    }

    public function test_winless_ironman_fighter_still_places(): void
    {
        $b = $this->bracket('ironman', 'finalized');
        $p = $this->entrant($b, 'Ann', 1);
        $this->entrant($b, 'Bob', 2);
        $this->fight($b, $p, 0, '1-wins');

        $this->assertSame(['1:Ann', '2:Bob'], $this->places($b));
    }

    public function test_team_points_export_marks_unscored_and_lists_members(): void
    {
        $member = $this->player('pm');
        $b      = $this->bracket('points', 'finalized', 'team');
        $red    = $this->team($b, 'Red', 1, [$member]);
        $this->team($b, 'Blue', 2, [$this->player('pm2')]);
        $this->insert('point_score', ['bracket_id' => $b, 'participant_id' => $red, 'round' => 1, 'points' => 4]);

        $rows = $this->workbook()['#1 Single Sword'];
        $by   = array_column(array_filter($rows, fn ($r) => count($r) > 2), null, 1);

        $this->assertSame(['1:Red'], $this->places($b));
        $this->assertStringContainsString($this->persona($member), $by['Red'][2]);
        $this->assertSame('-', $by['Blue'][0]);
        $this->assertContains('No score', $by['Blue']);
    }

    // ---- page ------------------------------------------------------------

    /** @param array<string, mixed> $data */
    private function render(string $template, array $data): string
    {
        defined('HTTP_TEMPLATE') || define('HTTP_TEMPLATE', '/orkui/template/');
        defined('DIR_TEMPLATE') || define('DIR_TEMPLATE', dirname(__DIR__, 2) . '/orkui/template/');
        defined('UIR') || define('UIR', '/orkui/index.php?Route=');
        extract($data);
        ob_start();
        include dirname(__DIR__, 2) . '/orkui/template/default/' . $template;

        return (string)ob_get_clean();
    }

    public function test_date_filter_stays_on_the_report(): void
    {
        $html = $this->render('Reports_tournaments.tpl', [
            'ProgramStats' => [], 'ScopeType' => 'kingdom', 'ScopeId' => 7, 'DateFrom' => '', 'DateTo' => '',
        ]);
        preg_match('/<form class="tnr-filter".*?<\/form>/s', $html, $form);

        $this->assertStringContainsString('name="Route" value="Reports/tournaments"', $form[0]);
        $this->assertStringContainsString('name="KingdomId" value="7"', $form[0]);
    }

    public function test_team_champions_tab_shows_every_joint_champion(): void
    {
        $team = fn (string $name) => ['TeamName' => $name, 'Members' => []];
        $html = $this->render('Reports_tournaments_section.tpl', ['Section' => 'teams', 'ScopeType' => 'kingdom', 'TeamChampions' => [[
            'TournamentId' => 1, 'TournamentName' => 'Open', 'TournamentDate' => '2026-01-01', 'ParkName' => '', 'Style' => 'Single Sword', 'Method' => 'round-robin',
            'Champion' => $team('Red'), 'RunnerUp' => null, 'Champions' => [$team('Red'), $team('Blue')], 'RunnersUp' => [],
        ]]]);

        $this->assertSame(2, substr_count($html, 'Joint Champion'));
        $this->assertStringContainsString('Blue', $html);
    }

    // ---- export ----------------------------------------------------------

    public function test_export_lists_joint_third_and_labels_with_number_and_note(): void
    {
        $this->singleOfFour('complete', 'morning');
        $sheets  = $this->workbook();
        $summary = $this->rowsStarting($sheets['Summary & Standings'], '#1 Single Sword (morning)');

        $this->assertCount(1, $summary);
        $this->assertSame(['Ann', 'Bob'], array_slice($summary[0], 6, 2));
        $this->assertSame(['Cat', 'Dan'], $this->sortedNames($summary[0][8]));
        $this->assertArrayHasKey('#1 Single Sword (morning)', $sheets);
        $this->assertSame(['Cat', 'Dan'], $this->sortedNames($this->rowsStarting($sheets['#1 Single Sword (morning)'], '3rd')[0][1]));
    }

    /** @return list<string> */
    private function sortedNames(string $cell): array
    {
        $names = explode(', ', $cell);
        sort($names);

        return $names;
    }

    public function test_export_names_no_champion_for_a_live_bracket_and_prints_tbd(): void
    {
        $this->singleOfFour('active');
        $sheets  = $this->workbook();
        $summary = $this->rowsStarting($sheets['Summary & Standings'], '#1 Single Sword')[0];
        $rows    = $sheets['#1 Single Sword'];

        $this->assertSame(['In progress', 'In progress', 'In progress'], array_slice($summary, 6, 3));
        $this->assertSame([], $this->rowsStarting($rows, 'Podium'));
        $results = array_slice($rows, array_search(['Bracket Results'], $rows, true));
        $this->assertSame(['Ann', 'TBD'], array_slice($this->rowsStarting($results, '2')[0], 2, 2));
        $this->assertStringNotContainsString('BYE', json_encode($rows));
    }

    public function test_export_marks_a_disqualified_fighter_unplaced(): void
    {
        $b = $this->bracket('points', 'finalized');
        foreach (['Ann' => [10, 'active'], 'Cheat' => [100, 'disqualified']] as $alias => [$score, $status]) {
            $pid = $this->entrant($b, $alias, ++$this->order, $status);
            $this->insert('point_score', ['bracket_id' => $b, 'participant_id' => $pid, 'round' => 1, 'points' => $score]);
        }

        $rows  = $this->workbook()['#1 Single Sword'];
        $cheat = array_values(array_filter($rows, fn ($r) => ($r[1] ?? '') === 'Cheat'))[0];

        $this->assertSame('-', $cheat[0]);
        $this->assertContains('Disqualified', $cheat);
    }

    public function test_export_participants_are_people_and_same_alias_numbers_stay_apart(): void
    {
        $member = $this->player('member');
        $t      = $this->bracket('single', 'active', 'team');
        $this->team($t, 'Red', 1, [$member]);
        // Tournament-level team identity row (never a person).
        $this->entrant(0, 'Red', 0);
        $i = $this->bracket('single', 'active');
        $this->entrant($i, 'Sam', 1);
        $this->entrant($i, 'Sam', 2);
        $this->entrant(0, 'Sam', 1);
        $this->entrant(0, 'Sam', 2);

        $rows  = $this->workbook()['Participants'];
        $names = array_column(array_slice($rows, 3), 0);
        sort($names);
        $expected = ['Sam', 'Sam', $this->persona($member)];
        sort($expected);

        $this->assertSame($expected, $names);
    }

    public function test_export_grid_skips_annulled_and_keeps_tiebreakers_apart(): void
    {
        $b = $this->bracket('round-robin', 'complete');
        $a = $this->entrant($b, 'Ann', 1);
        $o = $this->entrant($b, 'Bob', 2);
        $c = $this->entrant($b, 'Cat', 3);
        $x = $this->entrant($b, 'Xed', 4, 'disqualified');
        $this->fight($b, $a, $o, '1-wins');
        $this->fight($b, $o, $c, '1-wins');
        $this->fight($b, $c, $a, '1-wins');
        $this->fight($b, $x, $a, '1-wins', 1, 'winners', 1);
        $this->fight($b, $a, $c, '1-wins', 2, 'tiebreaker');

        $rows = $this->workbook()['#1 Single Sword'];
        $at   = array_search(['Results Grid'], $rows, true);
        $tb   = array_search(['Tiebreaker Grid'], $rows, true);
        $this->assertNotFalse($at);
        $this->assertNotFalse($tb);
        $grid = function (int $from) use ($rows): array {
            $head = $rows[$from + 1];
            $out  = [];
            for ($i = $from + 2; $i < count($rows) && count($rows[$i]) > 1; $i++) {
                foreach ($head as $k => $col) {
                    if ($k > 0) {
                        $out[$rows[$i][0]][$col] = $rows[$i][$k] ?? '';
                    }
                }
            }

            return $out;
        };

        $this->assertSame('L', $grid($at)['Ann']['Cat'], 'the regular result survives the tiebreaker');
        $this->assertSame('W', $grid($tb)['Ann']['Cat']);
        $this->assertSame('Void', $grid($at)['Xed']['Ann']);
        $this->assertSame('Void', $grid($at)['Ann']['Xed']);
    }
}
