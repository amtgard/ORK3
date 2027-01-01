<?php

declare(strict_types=1);

namespace Tests\Integration;

use CourtFixture;
use EventRsvpFixture;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Release Feature Utilization: the 3.5.9 Hydra II cards, and what the page relies
 * on to load cards one at a time (the outline, placeholders and failed queries).
 *
 * Counts are asserted as deltas around rows this test creates, all removed again
 * in tearDown.
 */
final class ReleaseUtilizationHydraIITest extends TestCase
{
    private EventRsvpFixture $fixture;
    private PDO $pdo;
    /** @var list<array{string, string, int}> table, key column, id */
    private array $rows = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Sandbox database not reachable.');
        }
        $this->fixture = EventRsvpFixture::create();
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    protected function tearDown(): void
    {
        if (!isset($this->fixture)) {
            return;
        }
        foreach (array_reverse($this->rows) as [$table, $key, $id]) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "{$table} WHERE {$key} = {$id}");
        }
        $this->fixture->cleanup();
    }

    /** @param array<string, scalar|null> $row */
    private function insert(string $table, string $key, array $row): void
    {
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . $table . ' (' . implode(',', array_keys($row)) . ') VALUES ('
            . implode(',', array_fill(0, count($row), '?')) . ')'
        )->execute(array_values($row));
        $this->rows[] = [$table, $key, (int) $this->pdo->lastInsertId()];
    }

    private function requireTable(string $table): void
    {
        if (!$this->pdo->query("SHOW TABLES LIKE '" . DB_PREFIX . $table . "'")->fetchColumn()) {
            $this->markTestSkipped("The sandbox has no {$table} table; apply its migration.");
        }
    }

    /** @return array<string, int|float|string|null> KPI label => value */
    private function kpis(string $key): array
    {
        $card = (new \ReleaseUtilization())->Card($key);
        $this->assertFalse($card['unavailable'], "{$key} could not be read.");

        return array_column($card['kpis'], 'value', 'label');
    }

    /** @param array<string, int> $expected KPI label => how much it should have grown */
    private function assertGrew(array $expected, array $before, array $after): void
    {
        foreach ($expected as $label => $by) {
            $this->assertArrayHasKey($label, $after);
            $this->assertSame($by, (int) $after[$label] - (int) $before[$label], $label);
        }
    }

    public function testOutlineNamesEveryCardOnceAndKnowsItsPlaceholders(): void
    {
        $releases = (new \ReleaseUtilization())->Outline();
        $this->assertSame('3.5.9', $releases[0]['version']);

        $keys = [];
        foreach ($releases as $release) {
            foreach ($release['features'] as $feature) {
                $keys[] = $feature['key'];
                $this->assertCount(3, $feature['shape'], $feature['key']);
                $this->assertGreaterThan(0, $feature['shape'][0], $feature['key'] . ' has no placeholder tiles');
            }
        }
        $this->assertSame($keys, array_unique($keys));
    }

    public function testEveryCardHasTheTilesItsPlaceholderPromised(): void
    {
        $report = new \ReleaseUtilization();
        foreach ($report->Outline() as $release) {
            foreach ($release['features'] as $feature) {
                $card = $report->Card($feature['key']);
                if ($card['unavailable']) {
                    continue; // its migration is not in this sandbox
                }
                $this->assertCount($feature['shape'][0], $card['kpis'], $feature['key']);
                $ids = array_column($card['charts'], 'id');
                $this->assertSame($ids, array_unique($ids), $feature['key']);
            }
        }
    }

    public function testUnknownCardIsNull(): void
    {
        $this->assertNull((new \ReleaseUtilization())->Card('no_such_card'));
        $this->assertNull((new \ReleaseUtilization())->Card(''));
    }

    public function testAFailedQueryIsUnavailableNotZero(): void
    {
        $report = new \ReleaseUtilization();
        $report->db = new class () {
            public function Clear(): void
            {
            }
            public function query($sql)
            {
                return false;
            }
        };

        $card = $report->Card('surveys_created');
        $this->assertTrue($card['unavailable']);
        $this->assertSame([], $card['kpis']);
        $this->assertNotSame('', $card['title']);
        $this->assertNull($report->Totals()['active_recommendations']);
    }

    public function testVoidedTicketsAreCountedApart(): void
    {
        $this->requireTable('event_payment');
        $event  = $this->fixture->createPastOccurrence('rfupay');
        $before = $this->kpis('gate_payments');
        foreach ([['cash', null], ['card', null], ['cash', date('Y-m-d H:i:s')]] as $line => [$method, $voided]) {
            $this->insert('event_payment', 'event_payment_id', [
                'event_calendardetail_id' => $event['detail_id'], 'mundane_id' => $event['mundane_id'],
                'ticket_type' => 'Weekend', 'amount' => 10, 'method' => $method, 'note' => '',
                'recorded_by' => 1, 'recorded_at' => date('Y-m-d H:i:s'), 'voided_at' => $voided,
                'request_token' => md5('rfu' . $event['detail_id']), 'line' => $line,
            ]);
        }
        $this->assertGrew(
            ['Events recording payments' => 1, 'Players with a ticket' => 1, 'Tickets voided' => 1],
            $before,
            $this->kpis('gate_payments')
        );
    }

    public function testACancelledEventIsCountedAndLeavesTheShowRate(): void
    {
        $event = $this->fixture->createPastOccurrence('rfucancel');
        $this->fixture->insertRsvp($event['detail_id'], $event['mundane_id'], 'going');
        $status  = $this->kpis('event_status');
        $noShows = $this->rsvpChart();

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "event_calendardetail SET occurrence_status = 'cancelled', status_note = 'Storm'
             WHERE event_calendardetail_id = {$event['detail_id']}");

        $this->assertGrew(['Events cancelled' => 1, 'Events postponed' => 0, 'Included a note' => 1], $status, $this->kpis('event_status'));
        $after = $this->rsvpChart();
        $this->assertSame($noShows[0], $after[0], 'attended');
        $this->assertSame($noShows[1] - 1, $after[1], 'a cancelled event has no no-shows');
    }

    /** @return array{int, int} attended, no-show */
    private function rsvpChart(): array
    {
        $charts = array_column((new \ReleaseUtilization())->Card('event_rsvp')['charts'], null, 'id');

        return $charts['rfu-rsvp-show']['data'] ?? [0, 0];
    }

    /** Switching the helper off keeps the instructions on file, but members no longer see a Pay dues button. */
    public function testAParkWithDuesSwitchedOffIsNotSetUp(): void
    {
        if (!$this->pdo->query('SHOW COLUMNS FROM ' . DB_PREFIX . "park LIKE 'dues_cta_type'")->fetchColumn()) {
            $this->markTestSkipped('The sandbox has no dues_cta_type column; apply its migration.');
        }
        $park = $this->pdo->query('SELECT park_id, dues_cta_type, dues_instructions FROM ' . DB_PREFIX . "park WHERE active = 'Active' LIMIT 1")->fetch(PDO::FETCH_NUM);
        $set  = $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park SET dues_cta_type = ?, dues_instructions = ? WHERE park_id = ?');
        try {
            $set->execute(['None', null, $park[0]]);
            $before = $this->kpis('dues_setup');
            $set->execute(['None', 'Pay at the gate', $park[0]]);
            $this->assertSame($before, $this->kpis('dues_setup'), 'switched off, instructions kept');
            $set->execute(['PayPal', 'Pay at the gate', $park[0]]);
            $this->assertGrew(['Parks with dues set up' => 1, 'Parks with a payment link' => 1], $before, $this->kpis('dues_setup'));
        } finally {
            $set->execute([$park[1], $park[2], $park[0]]);
        }
    }

    public function testSkippedAwardsLeaveTheRegaliaShare(): void
    {
        $this->requireTable('court_regalia_item');
        $court  = CourtFixture::create();
        $share  = static fn (): array => array_column((new \ReleaseUtilization())->Card('regalia_court')['kpis'], null, 'label')['Court awards with pieces'];
        $before = $share();
        try {
            $player  = $court->createPlayer('rfureg', $court->firstKingdomId())['mundane_id'];
            $courtId = $court->createCourt();
            foreach (['staged', 'cancelled'] as $status) {
                $this->insert('court_regalia_item', 'item_id', [
                    'court_award_id' => $court->createAward($courtId, $player, ['status' => $status]), 'piece' => 'belt',
                ]);
            }
            $after = $share();
            $this->assertSame(1, $after['value'] - $before['value']);
            $this->assertSame(1, $after['denom'] - $before['denom'], 'a skipped award is in neither half of the share');
        } finally {
            $court->cleanup();
        }
    }

    public function testDuesPanelOpensAndPresses(): void
    {
        $this->requireTable('dues_pay_click');
        $player = $this->fixture->createPastOccurrence('rfudues')['mundane_id'];
        $before = $this->kpis('dues_results');
        foreach (['open', 'open', 'cta'] as $what) {
            $this->insert('dues_pay_click', 'click_id', [
                'mundane_id' => $player, 'park_id' => 1, 'event' => $what, 'source' => 'profile',
                'cta_type' => 'PayPal', 'clicked_at' => date('Y-m-d H:i:s'),
            ]);
        }
        $this->assertGrew(
            ['Pay dues panel opened' => 2, 'Payment button pressed' => 1, 'Players who pressed it' => 1, 'Dues recorded afterwards' => 0],
            $before,
            $this->kpis('dues_results')
        );
    }

    /** Nothing marks a lapsed request until someone looks at it, so a stale pending one is expired. */
    public function testALapsedBeltlineRequestCountsAsExpired(): void
    {
        $this->requireTable('beltline_request');
        $player = $this->fixture->createPastOccurrence('rfubelt')['mundane_id'];
        $before = $this->kpis('beltline_requests');
        foreach ([['confirmed', '+90 days'], ['declined', '+90 days'], ['pending', '-1 day'], ['pending', '+90 days']] as [$status, $expires]) {
            $this->insert('beltline_request', 'beltline_request_id', [
                'sponsor_id' => 1, 'associate_id' => $player, 'requested_by_id' => $player, 'award_id' => 1, 'kingdomaward_id' => 1,
                'custom_name' => '', 'start_date' => date('Y-m-d'), 'note' => '', 'status' => $status,
                'created_at' => date('Y-m-d H:i:s', strtotime('-9 days')), 'expires_at' => date('Y-m-d H:i:s', strtotime($expires)),
                'resolved_at' => $status === 'pending' ? null : date('Y-m-d H:i:s'),
            ]);
        }
        $this->assertGrew(
            ['Requests sent' => 4, 'Players sending requests' => 1, 'Confirmed' => 1, 'Declined' => 1, 'Expired unanswered' => 1],
            $before,
            $this->kpis('beltline_requests')
        );
    }

    public function testRegaliaCardNeverCarriesAMeasurement(): void
    {
        $this->requireTable('regalia_value');
        $card = (new \ReleaseUtilization())->Card('regalia_preferences');
        $this->assertSame([], $card['links'], 'no player is named on this card');
        foreach ($card['kpis'] as $kpi) {
            $this->assertIsInt($kpi['value'], $kpi['label'] . ' is a head count');
        }
    }
}
