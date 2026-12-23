<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Converting a player to a Legend, the preview of it, undoing it and editing
 * the year. Conversion deletes data, so these pin what goes, what stays and who
 * may do it, against the real tables.
 */
final class LegendConversionTest extends TestCase
{
    private LegendFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;
    private int $officer = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture = LegendFixture::create();
        $this->park    = $this->fixture->firstParkId();
        $this->kingdom = $this->fixture->kingdomIdForPark($this->park);
        $this->officer = $this->fixture->addKingdomOfficer($this->kingdom, $this->park);
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    private function player(string $suffix = 'target'): int
    {
        return $this->fixture->addPlayer($this->park, $suffix)['mundane_id'];
    }

    private function isLegendInDb(int $mundaneId): bool
    {
        return (int) $this->fixture->value('mundane', 'is_legend', 'mundane_id = ' . $mundaneId) === 1;
    }

    /** @return list<array<string, mixed>> the player's log rows, oldest first */
    private function logRows(int $mundaneId): array
    {
        return $this->fixture->pdo()
            ->query('SELECT * FROM ' . DB_PREFIX . 'legend_log WHERE mundane_id = ' . $mundaneId . ' ORDER BY legend_log_id')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<array{Type: string, Label: string, Id: int}> $items
     * @return list<string>
     */
    private function typesOf(array $items): array
    {
        $types = array_values(array_unique(array_column($items, 'Type')));
        sort($types);

        return $types;
    }

    // ---- Who may convert, and what is refused ------------------------------

    public function test_convert_refused_for_park_officer(): void
    {
        $target = $this->player();
        $parkOfficer = $this->fixture->addParkOfficer($this->park);

        $r = Legend::convert($parkOfficer, $target, 2020);

        $this->assertSame(3, $r['Status']);
        $this->assertFalse($this->isLegendInDb($target));
    }

    public function test_convert_refused_for_other_kingdom_officer(): void
    {
        $otherPark = $this->fixture->parkOutsideKingdom($this->kingdom);
        $this->assertGreaterThan(0, $otherPark);
        $stranger = $this->fixture->addKingdomOfficer($this->fixture->kingdomIdForPark($otherPark), $otherPark, 'stranger');
        $target = $this->player();

        $r = Legend::convert($stranger, $target, 2020);

        $this->assertSame(3, $r['Status']);
        $this->assertFalse($this->isLegendInDb($target));
    }

    public function test_convert_rejects_year_before_1983_and_future_year(): void
    {
        $target = $this->player();
        foreach ([0, 1982, (int) date('Y') + 1] as $year) {
            $this->assertSame(1, Legend::convert($this->officer, $target, $year)['Status'], "year $year");
        }
        $this->assertFalse($this->isLegendInDb($target));

        $this->assertSame(0, Legend::convert($this->officer, $target, 1983)['Status']);
        $other = $this->player('thisyear');
        $this->assertSame(0, Legend::convert($this->officer, $other, (int) date('Y'))['Status']);
    }

    public function test_convert_rejects_player_one_and_self(): void
    {
        $this->assertSame(1, Legend::convert($this->officer, 1, 2020)['Status']);
        $admin = $this->fixture->addOrkAdmin($this->park);
        $this->assertSame(1, Legend::convert($admin, 1, 2020)['Status']);
        $this->assertSame(1, Legend::convert($admin, $admin, 2020)['Status']);
        $this->assertSame(1, Legend::convert($this->officer, $this->officer, 2020)['Status']);
        $this->assertFalse($this->isLegendInDb(1));
        $this->assertFalse($this->isLegendInDb($this->officer));
    }

    public function test_convert_rejects_already_legend(): void
    {
        $target = $this->player();
        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $r = Legend::convert($this->officer, $target, 2021);

        $this->assertSame(1, $r['Status']);
        $this->assertSame(2020, (int) $this->fixture->value('mundane', 'legend_year', 'mundane_id = ' . $target));
        $this->assertCount(1, $this->logRows($target));
    }

    public function test_convert_by_parent_kingdom_officer_on_a_principality_player(): void
    {
        $rows = $this->fixture->pdo()->query(
            'SELECT k.kingdom_id, k.parent_kingdom_id, MIN(p.park_id) AS park_id FROM ' . DB_PREFIX . 'kingdom k
             JOIN ' . DB_PREFIX . "park p ON p.kingdom_id = k.kingdom_id AND p.active = 'Active'
             WHERE k.parent_kingdom_id > 0 GROUP BY k.kingdom_id, k.parent_kingdom_id LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$rows) {
            $this->markTestSkipped('The sandbox has no principality with a park.');
        }
        $target = $this->fixture->addPlayer((int) $rows['park_id'], 'principality')['mundane_id'];
        $parentOfficer = $this->fixture->addKingdomOfficer((int) $rows['parent_kingdom_id'], $this->park, 'parent');

        $this->assertSame(0, Legend::convert($parentOfficer, $target, 2020)['Status']);
        $this->assertTrue($this->isLegendInDb($target));
    }

    public function test_convert_by_a_park_officer_who_is_also_a_kingdom_officer(): void
    {
        $target = $this->player();
        $both = $this->fixture->addParkOfficer($this->park, 'both');
        $this->fixture->addAuthorization($both, ['kingdom_id' => $this->kingdom]);

        $this->assertSame(0, Legend::convert($both, $target, 2020)['Status']);
    }

    public function test_convert_a_player_with_no_park_and_an_ork_admin(): void
    {
        $noPark = $this->player('nopark');
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET park_id = 0 WHERE mundane_id = ' . $noPark);
        $admin = $this->fixture->addOrkAdmin($this->park, 'targetadmin');
        $actor = $this->fixture->addOrkAdmin($this->park, 'actoradmin');

        $this->assertSame(0, Legend::convert($this->officer, $noPark, 2020)['Status']);
        $preview = Legend::preview($actor, $admin);
        $this->assertContains('ORK admin', array_column($preview['Items'], 'Label'));
        $this->assertSame(0, Legend::convert($actor, $admin, 2020)['Status']);

        $this->assertFalse(Legend::isOrkAdmin($admin));
    }

    public function test_convert_rejects_unknown_player(): void
    {
        $admin = $this->fixture->addOrkAdmin($this->park);

        $this->assertSame(1, Legend::convert($admin, 0, 2020)['Status']);
        $this->assertSame(1, Legend::convert($admin, 2147483000, 2020)['Status']);
    }

    // ---- What goes ---------------------------------------------------------

    public function test_convert_clears_future_rsvp_keeps_past_rsvp(): void
    {
        $target = $this->player();
        $future = $this->fixture->futureEvent($this->park);
        $past = $this->fixture->pastEvent($this->park);
        $futureRsvp = $this->fixture->addRsvp($future, $target);
        $pastRsvp = $this->fixture->addRsvp($past, $target);
        $otherRsvp = $this->fixture->addRsvp($future, $this->officer);

        $r = Legend::convert($this->officer, $target, 2020);

        $this->assertSame(0, $r['Status']);
        $this->assertSame(0, $this->fixture->count('event_rsvp', 'rsvp_id = ' . $futureRsvp));
        $this->assertSame(1, $this->fixture->count('event_rsvp', 'rsvp_id = ' . $pastRsvp));
        $this->assertSame(1, $this->fixture->count('event_rsvp', 'rsvp_id = ' . $otherRsvp));
    }

    public function test_convert_clears_roles_on_an_event_under_way(): void
    {
        $target = $this->player();
        $running = $this->fixture->runningEvent($this->park);
        $rsvp = $this->fixture->addRsvp($running, $target);
        $staff = $this->fixture->addEventStaff($running, $target);
        $lead = $this->fixture->addScheduleLead($running, $target);

        $preview = Legend::preview($this->officer, $target);
        $this->assertSame(['event_staff', 'rsvp', 'schedule_lead'], $this->typesOf($preview['Items']));
        $r = Legend::convert($this->officer, $target, 2020);

        $this->assertSame(0, $r['Status']);
        $this->assertSame(0, $this->fixture->count('event_rsvp', 'rsvp_id = ' . $rsvp));
        $this->assertSame(0, $this->fixture->count('event_staff', 'event_staff_id = ' . $staff));
        $this->assertSame(0, $this->fixture->count('event_schedule_lead', 'event_schedule_lead_id = ' . $lead));
    }

    public function test_convert_treats_a_zero_end_date_as_ending_at_its_start(): void
    {
        $target = $this->player();
        $zeroEnd = $this->fixture->futureEventWithZeroEnd($this->park);
        $rsvp = $this->fixture->addRsvp($zeroEnd, $target);
        $staff = $this->fixture->addEventStaff($zeroEnd, $target);
        $lead = $this->fixture->addScheduleLead($zeroEnd, $target);

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $this->assertSame(0, $this->fixture->count('event_rsvp', 'rsvp_id = ' . $rsvp));
        $this->assertSame(0, $this->fixture->count('event_staff', 'event_staff_id = ' . $staff));
        $this->assertSame(0, $this->fixture->count('event_schedule_lead', 'event_schedule_lead_id = ' . $lead));
    }

    public function test_convert_clears_future_staff_and_leads_keeps_past(): void
    {
        $target = $this->player();
        $future = $this->fixture->futureEvent($this->park);
        $past = $this->fixture->pastEvent($this->park);
        $futureStaff = $this->fixture->addEventStaff($future, $target);
        $pastStaff = $this->fixture->addEventStaff($past, $target);
        $futureLead = $this->fixture->addScheduleLead($future, $target);
        $pastLead = $this->fixture->addScheduleLead($past, $target);

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $this->assertSame(0, $this->fixture->count('event_staff', 'event_staff_id = ' . $futureStaff));
        $this->assertSame(1, $this->fixture->count('event_staff', 'event_staff_id = ' . $pastStaff));
        $this->assertSame(0, $this->fixture->count('event_schedule_lead', 'event_schedule_lead_id = ' . $futureLead));
        $this->assertSame(1, $this->fixture->count('event_schedule_lead', 'event_schedule_lead_id = ' . $pastLead));
    }

    public function test_convert_vacates_officer_seat_and_deletes_authorization(): void
    {
        $target = $this->player();
        $kingdomSeat = $this->fixture->addSeat($this->kingdom, 0, 'Regent', $target);
        $parkSeat = $this->fixture->addSeat($this->kingdom, $this->park, 'Prime Minister', $target);
        $unit = $this->fixture->addUnit();
        $event = $this->fixture->eventIdForDetail($this->fixture->futureEvent($this->park));
        $unitAuth = $this->fixture->addAuthorization($target, ['unit_id' => $unit], AUTH_CREATE);
        $eventAuth = $this->fixture->addAuthorization($target, ['event_id' => $event]);
        $parkAuth = $this->fixture->addAuthorization($target, ['park_id' => $this->park]);

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        foreach ([$kingdomSeat, $parkSeat] as $seat) {
            $this->assertSame(0, (int) $this->fixture->value('officer', 'mundane_id', 'officer_id = ' . $seat['officer_id']));
            // The seat keeps its own authorization row, held by nobody, ready for the next officer.
            $this->assertSame(1, $this->fixture->count('authorization', 'mundane_id = 0 AND authorization_id = ' . $seat['authorization_id']));
        }
        $this->assertSame(0, $this->fixture->count('authorization', 'mundane_id = ' . $target));
        foreach ([$unitAuth, $eventAuth, $parkAuth] as $id) {
            $this->assertSame(0, $this->fixture->count('authorization', 'authorization_id = ' . $id));
        }
        $this->assertSame(1, $this->fixture->count('danger_audit', "entity = 'Kingdom' AND entity_id = " . $this->kingdom . " AND method_call = 'Legend::convert' AND by_whom_id = " . $this->officer));
        $this->assertSame(1, $this->fixture->count('danger_audit', "entity = 'Park' AND entity_id = " . $this->park . " AND method_call = 'Legend::convert' AND by_whom_id = " . $this->officer));
    }

    public function test_convert_vacates_seats_set_officer_would_skip(): void
    {
        // A seat with no live authorization link: set_officer finds it and silently does nothing.
        $target = $this->player();
        $unlinked = $this->fixture->addSeat($this->kingdom, 0, 'Monarch', $target, false);
        // A Champion keeps no seat authorization, but a stray row must still go.
        $champion = $this->fixture->addSeat($this->kingdom, 0, 'Champion', $target);

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $this->assertSame(0, (int) $this->fixture->value('officer', 'mundane_id', 'officer_id = ' . $unlinked['officer_id']));
        $this->assertSame(0, (int) $this->fixture->value('officer', 'mundane_id', 'officer_id = ' . $champion['officer_id']));
        $this->assertSame(0, $this->fixture->count('authorization', 'mundane_id = ' . $target));
    }

    public function test_convert_vacates_every_seat_with_its_own_kingdom_and_park(): void
    {
        $target = $this->player();
        $otherPark = $this->fixture->parkOutsideKingdom($this->kingdom);
        $otherKingdom = $this->fixture->kingdomIdForPark($otherPark);
        $home = $this->fixture->addSeat($this->kingdom, $this->park, 'Regent', $target);
        $away = $this->fixture->addSeat($otherKingdom, $otherPark, 'Regent', $target);
        $bystander = $this->player('bystander');
        $sameRoleElsewhere = $this->fixture->addSeat($this->kingdom, 0, 'Regent', $bystander);
        $admin = $this->fixture->addOrkAdmin($this->park);

        $this->assertSame(0, Legend::convert($admin, $target, 2020)['Status']);

        $this->assertSame(0, (int) $this->fixture->value('officer', 'mundane_id', 'officer_id = ' . $home['officer_id']));
        $this->assertSame(0, (int) $this->fixture->value('officer', 'mundane_id', 'officer_id = ' . $away['officer_id']));
        $this->assertSame($bystander, (int) $this->fixture->value('officer', 'mundane_id', 'officer_id = ' . $sameRoleElsewhere['officer_id']));
        $this->assertSame($bystander, (int) $this->fixture->value('authorization', 'mundane_id', 'authorization_id = ' . $sameRoleElsewhere['authorization_id']));
    }

    public function test_convert_clears_recorder_and_given_by_keeps_recipient_and_artisan(): void
    {
        $target = $this->player();
        $recipient = $this->player('recipient');
        $court = $this->fixture->addCourt($this->kingdom, 0, 'draft', $target);
        $published = $this->fixture->addCourt($this->kingdom, 0, 'published', $target);
        $givenLine = $this->fixture->addCourtLine($court, $recipient, $target);
        $ownLine = $this->fixture->addCourtLine($court, $target, $recipient);
        $artisan = $this->fixture->addCourtArtisan($givenLine, $target);

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $this->assertNull($this->fixture->value('court', 'recorder_mundane_id', 'court_id = ' . $court));
        $this->assertNull($this->fixture->value('court', 'recorder_mundane_id', 'court_id = ' . $published));
        $this->assertNull($this->fixture->value('court_award', 'given_by_mundane_id', 'court_award_id = ' . $givenLine));
        // A posthumous award line and an artisan credit both stay.
        $this->assertSame($target, (int) $this->fixture->value('court_award', 'mundane_id', 'court_award_id = ' . $ownLine));
        $this->assertSame($recipient, (int) $this->fixture->value('court_award', 'given_by_mundane_id', 'court_award_id = ' . $ownLine));
        $this->assertSame($target, (int) $this->fixture->value('court_award_artisan', 'mundane_id', 'court_award_artisan_id = ' . $artisan));
    }

    public function test_convert_leaves_finalized_courts_and_conferred_lines_alone(): void
    {
        $target = $this->player();
        $recipient = $this->player('recipient');
        $finalized = $this->fixture->addCourt($this->kingdom, 0, 'complete', $target);
        $finalizedLine = $this->fixture->addCourtLine($finalized, $recipient, $target);
        $open = $this->fixture->addCourt($this->kingdom, 0, 'published');
        $conferredLine = $this->fixture->addCourtLine($open, $recipient, $target, 'given');

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $this->assertSame($target, (int) $this->fixture->value('court', 'recorder_mundane_id', 'court_id = ' . $finalized));
        $this->assertSame($target, (int) $this->fixture->value('court_award', 'given_by_mundane_id', 'court_award_id = ' . $finalizedLine));
        $this->assertSame($target, (int) $this->fixture->value('court_award', 'given_by_mundane_id', 'court_award_id = ' . $conferredLine));
    }

    public function test_convert_clears_only_tournaments_that_have_not_started(): void
    {
        $target = $this->player();
        $future = $this->fixture->addTournament($this->kingdom, $this->park, date('Y-m-d H:i:s', strtotime('+7 days')));
        $past = $this->fixture->addTournament($this->kingdom, $this->park, date('Y-m-d H:i:s', strtotime('-7 days')));
        $futureEntry = $this->fixture->addTournamentEntry($future, $target);
        $pastEntry = $this->fixture->addTournamentEntry($past, $target);

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $this->assertSame(0, $this->fixture->count('participant_mundane', 'participant_mundane_id = ' . $futureEntry));
        $this->assertSame(1, $this->fixture->count('participant_mundane', 'participant_mundane_id = ' . $pastEntry));
    }

    public function test_convert_clears_qual_manager_and_bonus_credit_granter(): void
    {
        $target = $this->player();
        $qual = $this->fixture->addQualManager($this->kingdom, $target);
        $granter = $this->fixture->addBonusCreditGranter($this->kingdom, $target, $this->officer);

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $this->assertSame(0, $this->fixture->count('qual_manager', 'qual_manager_id = ' . $qual));
        $this->assertSame(0, $this->fixture->count('bonus_credit_granter', 'granter_id = ' . $granter));
    }

    public function test_convert_purges_sessions_and_tokens(): void
    {
        $target = $this->player();
        $bystander = $this->player('bystander');
        $sessionToken = $this->fixture->addSession($target);
        $this->fixture->addSession($target);
        $bystanderToken = $this->fixture->addSession($bystander);
        $appRow = $this->fixture->addAppToken($target);
        $this->assertSame($target, Ork3::$Lib->authorization->ValidateSessionByToken($sessionToken));

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $this->assertSame(0, $this->fixture->count('session', 'mundane_id = ' . $target));
        $this->assertSame(0, Ork3::$Lib->authorization->ValidateSessionByToken($sessionToken));
        $this->assertSame('', (string) $this->fixture->value('mundane', 'token', 'mundane_id = ' . $target));
        $this->assertSame('', (string) $this->fixture->value('application_auth', 'token', 'application_auth_id = ' . $appRow));
        $this->assertSame($bystander, Ork3::$Lib->authorization->ValidateSessionByToken($bystanderToken));
    }

    // ---- What stays ---------------------------------------------------------

    public function test_convert_keeps_unit_membership_and_dues(): void
    {
        $target = $this->player();
        $unit = $this->fixture->addUnit();
        $membership = $this->fixture->addUnitMember($unit, $target, true);
        $dues = $this->fixture->addDues($target, $this->kingdom, $this->park);
        $attendance = $this->fixture->addAttendance($this->park, $this->kingdom, $target);

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $this->assertSame(1, $this->fixture->count('unit_mundane', 'unit_mundane_id = ' . $membership));
        $this->assertSame(1, $this->fixture->count('dues', 'dues_id = ' . $dues));
        $this->assertSame(1, $this->fixture->count('attendance', 'attendance_id = ' . $attendance));
        // Their authority over the unit goes; the membership does not.
        $this->assertSame(0, $this->fixture->count('authorization', 'unit_id = ' . $unit));
    }

    // ---- Status, log and undo ----------------------------------------------

    public function test_convert_sets_inactive_and_undo_restores_prior_value(): void
    {
        $wasActive = $this->player('active');
        $wasInactive = $this->player('inactive');
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET active = 0 WHERE mundane_id = ' . $wasInactive);

        foreach ([$wasActive => 1, $wasInactive => 0] as $target => $prior) {
            $this->assertSame(0, Legend::convert($this->officer, $target, 2015)['Status']);
            $this->assertTrue(Legend::isLegend($target));
            $this->assertSame(0, (int) $this->fixture->value('mundane', 'active', 'mundane_id = ' . $target));
            $this->assertSame(2015, (int) $this->fixture->value('mundane', 'legend_year', 'mundane_id = ' . $target));
            $this->assertSame($prior, (int) $this->logRows($target)[0]['prior_active']);

            $this->assertSame(0, Legend::undo($this->officer, $target)['Status']);

            $this->assertFalse(Legend::isLegend($target));
            $this->assertSame($prior, (int) $this->fixture->value('mundane', 'active', 'mundane_id = ' . $target));
            $this->assertSame(0, (int) $this->fixture->value('mundane', 'legend_year', 'mundane_id = ' . $target));
        }
    }

    public function test_convert_rolls_back_everything_when_a_step_fails(): void
    {
        $target = $this->player();
        $rsvp = $this->fixture->addRsvp($this->fixture->futureEvent($this->park), $target);
        $seat = $this->fixture->addSeat($this->kingdom, $this->park, 'Regent', $target);
        $auth = $this->fixture->addAuthorization($target, ['park_id' => $this->park]);
        $court = $this->fixture->addCourt($this->kingdom, 0, 'draft', $target);
        $token = $this->fixture->addSession($target);
        $entry = $this->fixture->addTournamentEntry(
            $this->fixture->addTournament($this->kingdom, $this->park, date('Y-m-d H:i:s', strtotime('+7 days'))),
            $target
        );
        $appRow = $this->fixture->addAppToken($target);
        $before = $this->fixture->checksums();
        // The log write comes after all the clearing and before the writes that can't roll back.
        $pdo = $this->fixture->pdo();
        $trigger = 'legend_test_refuse_log';
        $pdo->exec('DROP TRIGGER IF EXISTS ' . $trigger);
        $pdo->exec('CREATE TRIGGER ' . $trigger . ' BEFORE INSERT ON ' . DB_PREFIX . "legend_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused for the test'");

        $errorLog = ini_set('error_log', '/dev/null');

        try {
            $r = Legend::convert($this->officer, $target, 2020);
        } finally {
            ini_set('error_log', (string) $errorLog);
            $pdo->exec('DROP TRIGGER IF EXISTS ' . $trigger);
        }

        $this->assertSame(1, $r['Status']);
        $this->assertSame($before, $this->fixture->checksums());
        $this->assertFalse(Legend::isLegend($target));
        $this->assertSame(1, $this->fixture->count('event_rsvp', 'rsvp_id = ' . $rsvp));
        $this->assertSame($target, (int) $this->fixture->value('officer', 'mundane_id', 'officer_id = ' . $seat['officer_id']));
        $this->assertSame(1, $this->fixture->count('authorization', 'authorization_id = ' . $auth));
        $this->assertSame($target, (int) $this->fixture->value('court', 'recorder_mundane_id', 'court_id = ' . $court));
        $this->assertSame($target, Ork3::$Lib->authorization->ValidateSessionByToken($token));
        // The two MyISAM tables can't roll back; they are written after everything that can fail.
        $this->assertSame(1, $this->fixture->count('participant_mundane', 'participant_mundane_id = ' . $entry));
        $this->assertNotSame('', (string) $this->fixture->value('application_auth', 'token', 'application_auth_id = ' . $appRow));
    }

    public function test_undo_returns_snapshot_and_keeps_memories(): void
    {
        $target = $this->player();
        $this->fixture->addRsvp($this->fixture->futureEvent($this->park), $target);
        $this->fixture->addSeat($this->kingdom, $this->park, 'Regent', $target);
        $this->fixture->addQualManager($this->kingdom, $target);
        $this->assertSame(0, Legend::convert($this->officer, $target, 2018)['Status']);
        $memory = $this->fixture->addMemory($target, $this->officer);

        $r = Legend::undo($this->officer, $target);

        $this->assertSame(0, $r['Status']);
        $this->assertSame(['officer', 'qual_manager', 'rsvp'], $this->typesOf($r['Cleared']));
        foreach ($r['Cleared'] as $item) {
            $this->assertNotSame('', $item['Label']);
            $this->assertGreaterThan(0, $item['Id']);
        }
        $this->assertSame(1, $this->fixture->count('legend_memory', 'legend_memory_id = ' . $memory . ' AND removed_by_id = 0'));
        $rows = $this->logRows($target);
        $this->assertSame(['convert', 'undo'], array_column($rows, 'action'));
        $this->assertSame(2018, (int) $rows[1]['legend_year']);
        $this->assertSame($this->officer, (int) $rows[1]['actor_id']);
    }

    public function test_undo_rejects_non_legend(): void
    {
        $target = $this->player();

        $r = Legend::undo($this->officer, $target);

        $this->assertSame(1, $r['Status']);
        $this->assertCount(0, $this->logRows($target));
        $this->assertSame(1, (int) $this->fixture->value('mundane', 'active', 'mundane_id = ' . $target));
    }

    public function test_undo_refused_for_park_officer(): void
    {
        $target = $this->player();
        $parkOfficer = $this->fixture->addParkOfficer($this->park);
        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $this->assertSame(3, Legend::undo($parkOfficer, $target)['Status']);

        $this->assertTrue($this->isLegendInDb($target));
    }

    public function test_cleared_lists_the_snapshot_without_changing_anything(): void
    {
        $target = $this->player();
        $this->fixture->addRsvp($this->fixture->futureEvent($this->park), $target);
        $this->assertSame(0, Legend::convert($this->officer, $target, 2018)['Status']);

        $r = Legend::cleared($this->officer, $target);

        $this->assertSame(0, $r['Status']);
        $this->assertSame(['rsvp'], $this->typesOf($r['Cleared']));
        $this->assertSame($r['Cleared'], Legend::undo($this->officer, $target)['Cleared'], 'what is shown is what undo reports');
    }

    public function test_cleared_writes_nothing(): void
    {
        $target = $this->player();
        $this->assertSame(0, Legend::convert($this->officer, $target, 2018)['Status']);
        $before = $this->fixture->checksums();
        $logs   = count($this->logRows($target));

        Legend::cleared($this->officer, $target);

        $this->assertSame($before, $this->fixture->checksums());
        $this->assertCount($logs, $this->logRows($target));
        $this->assertTrue($this->isLegendInDb($target));
    }

    public function test_cleared_skips_a_merge_rehomed_row_and_takes_the_latest_conversion(): void
    {
        $target = $this->player();
        $this->fixture->addRsvp($this->fixture->futureEvent($this->park), $target);
        $this->assertSame(0, Legend::convert($this->officer, $target, 2018)['Status']);
        $this->fixture->pdo()->exec(
            'INSERT INTO ' . DB_PREFIX . "legend_log (mundane_id, action, legend_year, prior_active, cleared_json, warnings_json, actor_id)
             VALUES ({$target}, 'convert', 2018, 1, '{\"MergedFrom\":1}', '[]', {$this->officer})"
        );

        $this->assertSame(['rsvp'], $this->typesOf(Legend::cleared($this->officer, $target)['Cleared']));
    }

    public function test_cleared_refused_for_park_officer_and_non_legend(): void
    {
        $target = $this->player();
        $living = $this->player('living');
        $parkOfficer = $this->fixture->addParkOfficer($this->park);
        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $refused = Legend::cleared($parkOfficer, $target);
        $this->assertSame(3, $refused['Status']);
        $this->assertArrayNotHasKey('Cleared', $refused);
        $this->assertSame(1, Legend::cleared($this->officer, $living)['Status']);
        $this->assertSame(3, Legend::cleared(0, $target)['Status']);
    }

    public function test_reconvert_writes_a_second_snapshot(): void
    {
        $target = $this->player();
        $firstRsvp = $this->fixture->addRsvp($this->fixture->futureEvent($this->park), $target);
        $this->assertSame(0, Legend::convert($this->officer, $target, 2018)['Status']);
        $this->assertSame(0, Legend::undo($this->officer, $target)['Status']);
        $this->fixture->addQualManager($this->kingdom, $target);

        $this->assertSame(0, Legend::convert($this->officer, $target, 2019)['Status']);

        $rows = $this->logRows($target);
        $this->assertSame(['convert', 'undo', 'convert'], array_column($rows, 'action'));
        $this->assertSame([$firstRsvp], array_column(json_decode($rows[0]['cleared_json'], true), 'Id'));
        $this->assertSame(['qual_manager'], $this->typesOf(json_decode($rows[2]['cleared_json'], true)));
        // The second conversion's prior_active is the one undo restores, and undo restored it to 1.
        $this->assertSame(1, (int) $rows[2]['prior_active']);

        $r = Legend::undo($this->officer, $target);

        $this->assertSame(['qual_manager'], $this->typesOf($r['Cleared']));
    }

    public function test_snapshot_survives_a_hostile_or_unicode_name(): void
    {
        $target = $this->player();
        $detail = $this->fixture->futureEvent($this->park);
        $this->fixture->addRsvp($detail, $target);
        $name = "<script>alert('x')</script> \"Fête\"";
        $this->fixture->pdo()->prepare(
            'UPDATE ' . DB_PREFIX . 'event SET name = ? WHERE event_id = ?'
        )->execute([$name, $this->fixture->eventIdForDetail($detail)]);

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $json = (string) $this->logRows($target)[0]['cleared_json'];
        $items = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString($name, $items[0]['Label']);
    }

    // ---- Preview -------------------------------------------------------------

    public function test_preview_warns_on_officer_seat_and_sole_unit_manager(): void
    {
        $target = $this->player();
        $this->fixture->addSeat($this->kingdom, 0, 'Regent', $target);
        $soleUnit = $this->fixture->addUnit('Sole Manager Company');
        $this->fixture->addUnitMember($soleUnit, $target, true);
        $sharedUnit = $this->fixture->addUnit('Shared Manager Company');
        $this->fixture->addUnitMember($sharedUnit, $target, true);
        $this->fixture->addUnitMember($sharedUnit, $this->officer, true);

        $r = Legend::preview($this->officer, $target);

        $this->assertSame(0, $r['Status']);
        $warnings = implode("\n", $r['Warnings']);
        $this->assertStringContainsString('Regent', $warnings);
        $this->assertStringContainsString('Sole Manager Company', $warnings);
        $this->assertStringNotContainsString('Shared Manager Company', $warnings);
        $this->assertCount(2, $r['Warnings']);
    }

    public function test_preview_counts_a_legend_as_no_manager(): void
    {
        $target = $this->player();
        $unit = $this->fixture->addUnit('Departed Managers Company');
        $this->fixture->addUnitMember($unit, $target, true);
        $other = $this->fixture->addPlayer($this->park, 'otherlegend', 2010)['mundane_id'];
        $this->fixture->addUnitMember($unit, $other, true);

        $r = Legend::preview($this->officer, $target);

        $this->assertStringContainsString('Departed Managers Company', implode("\n", $r['Warnings']));
    }

    public function test_preview_lists_what_convert_clears(): void
    {
        $target = $this->player();
        $recipient = $this->player('recipient');
        $future = $this->fixture->futureEvent($this->park);
        $this->fixture->addRsvp($future, $target);
        $this->fixture->addEventStaff($future, $target);
        $this->fixture->addScheduleLead($future, $target);
        $this->fixture->addSeat($this->kingdom, $this->park, 'Regent', $target);
        $this->fixture->addAuthorization($target, ['unit_id' => $this->fixture->addUnit()], AUTH_CREATE);
        $this->fixture->addTournamentEntry(
            $this->fixture->addTournament($this->kingdom, $this->park, date('Y-m-d H:i:s', strtotime('+7 days'))),
            $target
        );
        $court = $this->fixture->addCourt($this->kingdom, 0, 'draft', $target);
        $this->fixture->addCourtLine($court, $recipient, $target);
        $this->fixture->addQualManager($this->kingdom, $target);
        $this->fixture->addBonusCreditGranter($this->kingdom, $target, $this->officer);

        $preview = Legend::preview($this->officer, $target);
        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        $this->assertSame(
            ['authorization', 'bonus_credit_granter', 'court_given_by', 'court_recorder', 'event_staff', 'officer', 'qual_manager', 'rsvp', 'schedule_lead', 'tournament'],
            $this->typesOf($preview['Items'])
        );
        // The seat's own authorization row goes with the seat, so it isn't listed twice.
        $this->assertCount(10, $preview['Items']);
        $this->assertSame($preview['Items'], json_decode($this->logRows($target)[0]['cleared_json'], true));
    }

    public function test_preview_changes_nothing(): void
    {
        $target = $this->player();
        $this->fixture->addRsvp($this->fixture->futureEvent($this->park), $target);
        $this->fixture->addSeat($this->kingdom, 0, 'Regent', $target);
        $this->fixture->addSession($target);
        $before = $this->fixture->checksums();

        $r = Legend::preview($this->officer, $target);

        $this->assertSame(0, $r['Status']);
        $this->assertNotEmpty($r['Items']);
        $this->assertSame($before, $this->fixture->checksums());
    }

    public function test_preview_refuses_what_convert_refuses(): void
    {
        $target = $this->player();
        $parkOfficer = $this->fixture->addParkOfficer($this->park);

        $this->assertSame(3, Legend::preview($parkOfficer, $target)['Status']);
        $this->assertSame(1, Legend::preview($this->officer, 1)['Status']);
        $this->assertSame(1, Legend::preview($this->officer, $this->officer)['Status']);
        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);
        $this->assertSame(1, Legend::preview($this->officer, $target)['Status']);
    }

    // ---- Year ----------------------------------------------------------------

    public function test_set_year_updates_and_logs(): void
    {
        $target = $this->player();
        $this->assertSame(0, Legend::convert($this->officer, $target, 2018)['Status']);

        $this->assertSame(0, Legend::setYear($this->officer, $target, 2019)['Status']);

        $this->assertSame(2019, (int) $this->fixture->value('mundane', 'legend_year', 'mundane_id = ' . $target));
        $rows = $this->logRows($target);
        $this->assertSame(['convert', 'year'], array_column($rows, 'action'));
        $this->assertSame(2019, (int) $rows[1]['legend_year']);
        $this->assertSame($this->officer, (int) $rows[1]['actor_id']);
        // A year edit leaves the last conversion's snapshot as the one undo returns.
        $this->assertSame(0, Legend::undo($this->officer, $target)['Status']);
        $this->assertSame(1, (int) $this->fixture->value('mundane', 'active', 'mundane_id = ' . $target));
    }

    public function test_set_year_refuses_bad_year_non_legend_and_park_officer(): void
    {
        $target = $this->player();
        $parkOfficer = $this->fixture->addParkOfficer($this->park);

        $this->assertSame(1, Legend::setYear($this->officer, $target, 2019)['Status']);
        $this->assertSame(0, Legend::convert($this->officer, $target, 2018)['Status']);
        $this->assertSame(1, Legend::setYear($this->officer, $target, 1982)['Status']);
        $this->assertSame(1, Legend::setYear($this->officer, $target, (int) date('Y') + 1)['Status']);
        $this->assertSame(3, Legend::setYear($parkOfficer, $target, 2019)['Status']);

        $this->assertSame(2018, (int) $this->fixture->value('mundane', 'legend_year', 'mundane_id = ' . $target));
        $this->assertCount(1, $this->logRows($target));
    }

    // ---- Roles outside the officer's authority ------------------------------

    private function assertRefusedAsOutsideAuthority(int $target, int $actor): void
    {
        $before = $this->fixture->checksums();

        $preview = Legend::preview($actor, $target);
        $convert = Legend::convert($actor, $target, 2020);

        $this->assertSame(3, $preview['Status']);
        $this->assertSame(3, $convert['Status']);
        $this->assertStringContainsString('ask an ORK admin', $convert['Error']);
        $this->assertSame($before, $this->fixture->checksums(), 'a refusal writes nothing');
    }

    public function test_ork_admin_target_needs_an_ork_admin(): void
    {
        $target = $this->fixture->addOrkAdmin($this->park, 'targetadmin');

        $this->assertRefusedAsOutsideAuthority($target, $this->officer);

        $admin = $this->fixture->addOrkAdmin($this->park);
        $this->assertSame(0, Legend::preview($admin, $target)['Status']);
        $this->assertSame(0, Legend::convert($admin, $target, 2020)['Status']);
        $this->assertTrue($this->isLegendInDb($target));
    }

    public function test_moved_in_monarch_of_another_kingdom_is_refused(): void
    {
        $otherPark = $this->fixture->parkOutsideKingdom($this->kingdom);
        $this->assertGreaterThan(0, $otherPark);
        $target = $this->player('movedin');
        $this->fixture->addSeat($this->fixture->kingdomIdForPark($otherPark), 0, 'Monarch', $target);

        $this->assertRefusedAsOutsideAuthority($target, $this->officer);
    }

    public function test_park_seat_or_role_in_another_kingdom_is_refused(): void
    {
        $otherPark = $this->fixture->parkOutsideKingdom($this->kingdom);
        $otherKingdom = $this->fixture->kingdomIdForPark($otherPark);

        $seated = $this->player('otherparkseat');
        $this->fixture->addSeat($otherKingdom, $otherPark, 'Regent', $seated, false);
        $this->assertRefusedAsOutsideAuthority($seated, $this->officer);

        $parkRole = $this->player('otherparkrole');
        $this->fixture->addAuthorization($parkRole, ['park_id' => $otherPark]);
        $this->assertRefusedAsOutsideAuthority($parkRole, $this->officer);

        $kingdomRole = $this->player('otherkingdomrole');
        $this->fixture->addAuthorization($kingdomRole, ['kingdom_id' => $otherKingdom]);
        $this->assertRefusedAsOutsideAuthority($kingdomRole, $this->officer);
    }

    public function test_own_kingdom_monarch_may_be_converted_by_a_kingdom_officer(): void
    {
        $target = $this->player('ownmonarch');
        $this->fixture->addSeat($this->kingdom, 0, 'Monarch', $target);

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);
        $this->assertTrue($this->isLegendInDb($target));
    }

    public function test_unit_and_event_roles_never_block(): void
    {
        $target = $this->player('captain');
        $this->fixture->addAuthorization($target, ['unit_id' => $this->fixture->addUnit()], AUTH_CREATE);
        $this->fixture->addAuthorization($target, ['event_id' => $this->fixture->eventIdForDetail($this->fixture->futureEvent($this->fixture->parkOutsideKingdom($this->kingdom)))]);

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);
    }

    // ---- Staged awards and past courts -------------------------------------

    public function test_convert_keeps_the_giver_on_a_staged_line_and_it_finalizes(): void
    {
        $target    = $this->player('crown');
        $recipient = $this->player('recipient');
        $kingdomAward = (int) $this->fixture->pdo()->query(
            'SELECT ka.kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward ka JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
             WHERE ka.kingdom_id = ' . $this->kingdom . ' AND a.is_ladder = 0 AND a.is_title = 0 AND ka.is_title = 0 LIMIT 1'
        )->fetchColumn();
        $this->assertGreaterThan(0, $kingdomAward);
        $court = $this->fixture->addCourt($this->kingdom, $this->park);
        $line  = $this->fixture->addCourtLine($court, $recipient);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'court_award SET kingdomaward_id = ' . $kingdomAward . ', rank = 0 WHERE court_award_id = ' . $line);
        $this->assertTrue((new Court())->stageAward($line, $target, '', 0));

        $r = Legend::convert($this->officer, $target, 2020);

        $this->assertSame(0, $r['Status']);
        $this->assertNotContains('court_given_by', array_column($r['Cleared'], 'Type'));
        $this->assertSame($target, (int) $this->fixture->value('court_award', 'given_by_mundane_id', 'court_award_id = ' . $line));

        $grantor = $this->fixture->addKingdomOfficer($this->kingdom, $this->park, 'grantor', AUTH_CREATE);
        $commit  = (new Court())->commitStagedAward($line, ['Token' => $this->fixture->addSession($grantor)]);
        $givenBy = $this->fixture->value('awards', 'given_by_id', 'mundane_id = ' . $recipient);
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'awards WHERE mundane_id = ' . $recipient);

        $this->assertSame('given', $this->fixture->value('court_award', 'status', 'court_award_id = ' . $line), json_encode($commit));
        $this->assertSame($target, (int) $givenBy);
    }

    public function test_a_staged_giver_clears_only_on_a_court_still_to_come(): void
    {
        $target    = $this->player('crown');
        $recipient = $this->player('recipient');
        $line = function (?string $date, string $status) use ($target, $recipient): int {
            $court = $this->fixture->addCourt($this->kingdom, $this->park);
            $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'court SET court_date = ? WHERE court_id = ?')->execute([$date, $court]);

            return $this->fixture->addCourtLine($court, $recipient, $target, $status);
        };
        $future    = date('Y-m-d', strtotime('+7 days'));
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $cleared = [$line($future, 'staged'), $line($future, 'planned'), $line($yesterday, 'planned'), $line($future, 'announced')];
        $kept    = [$line(date('Y-m-d'), 'staged'), $line($yesterday, 'staged'), $line(null, 'staged')];

        $this->assertSame(0, Legend::convert($this->officer, $target, 2020)['Status']);

        foreach ($cleared as $id) {
            $this->assertNull($this->fixture->value('court_award', 'given_by_mundane_id', 'court_award_id = ' . $id), 'line ' . $id);
        }
        foreach ($kept as $id) {
            $this->assertSame($target, (int) $this->fixture->value('court_award', 'given_by_mundane_id', 'court_award_id = ' . $id), 'line ' . $id);
        }
    }

    public function test_a_planned_grantor_clears_only_on_a_court_still_to_come(): void
    {
        $target    = $this->player('crown');
        $recipient = $this->player('recipient');
        $make = function (string $date) use ($target, $recipient): array {
            $court = $this->fixture->addCourt($this->kingdom, $this->park);
            $line  = $this->fixture->addCourtLine($court, $recipient);
            foreach (['court' => $court, 'court_award' => $line] as $table => $id) {
                $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . $table . " SET grantor_mundane_id = {$target}, grantor_scope = 'other' WHERE {$table}_id = {$id}");
            }
            $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'court SET court_date = ? WHERE court_id = ?')->execute([$date, $court]);

            return ['court' => $court, 'court_award' => $line];
        };
        $coming = $make(date('Y-m-d', strtotime('+7 days')));
        $held   = $make(date('Y-m-d', strtotime('-1 day')));

        $r = Legend::convert($this->officer, $target, 2020);

        $this->assertSame(['court_grantor', 'court_line_grantor'], array_column($r['Cleared'], 'Type'));
        foreach (['court', 'court_award'] as $table) {
            $this->assertNull($this->fixture->value($table, 'grantor_mundane_id', $table . '_id = ' . $coming[$table]));
            $this->assertSame($target, (int) $this->fixture->value($table, 'grantor_mundane_id', $table . '_id = ' . $held[$table]));
        }
    }

    /** The officer converting may be the recipient, and the log shows the labels again later. */
    public function test_court_labels_never_name_the_recipient(): void
    {
        $target = $this->player('crown');
        $date = date('Y-m-d', strtotime('+30 days'));
        $court = $this->fixture->addCourt($this->kingdom, $this->park);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court SET court_date = '{$date}' WHERE court_id = {$court}");
        $line = $this->fixture->addCourtLine($court, $this->officer, $target);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court_award SET grantor_mundane_id = {$target}, grantor_scope = 'other' WHERE court_award_id = {$line}");
        $persona = (string) $this->fixture->value('mundane', 'persona', 'mundane_id = ' . $this->officer);
        $at = " at Legend Fixture Court ({$date})";
        $want = ['court_given_by' => 'Giving an award' . $at, 'court_line_grantor' => 'Grantor of an award' . $at];

        $replies = [
            Legend::preview($this->officer, $target)['Items'],
            Legend::convert($this->officer, $target, 2020)['Cleared'],
            Legend::cleared($this->officer, $target)['Cleared'],
            Legend::undo($this->officer, $target)['Cleared'],
        ];

        foreach ($replies as $items) {
            $this->assertSame($want, array_column($items, 'Label', 'Type'));
            $this->assertStringNotContainsString($persona, (string) json_encode($items));
        }
    }

    public function test_only_a_court_dated_before_today_may_credit_a_legend_as_giver(): void
    {
        $legend = $this->fixture->addPlayer($this->park, 'oldcrown', 2020)['mundane_id'];
        $recipient = $this->player('recipient');
        $dated = function (?string $date) use ($recipient): array {
            $court = $this->fixture->addCourt($this->kingdom, $this->park);
            $this->fixture->pdo()->prepare('UPDATE ' . DB_PREFIX . 'court SET court_date = ? WHERE court_id = ?')->execute([$date, $court]);

            return [$court, $this->fixture->addCourtLine($court, $recipient)];
        };

        [$past, $pastLine] = $dated(date('Y-m-d', strtotime('-1 day')));
        $this->assertTrue((new Court())->stageAward($pastLine, $legend, '', 1));
        $this->assertSame($legend, (int) $this->fixture->value('court_award', 'given_by_mundane_id', 'court_award_id = ' . $pastLine));
        $this->fixture->addCourtLine($past, $recipient);
        $this->assertSame(1, (new Court())->bulkStagePlanned($past, $legend));

        foreach ([date('Y-m-d'), date('Y-m-d', strtotime('+7 days')), null] as $date) {
            [$court, $line] = $dated($date);
            $this->assertFalse((new Court())->stageAward($line, $legend, '', 1), 'court dated ' . var_export($date, true));
            $this->assertSame(0, (new Court())->bulkStagePlanned($court, $legend));
            $this->assertSame('planned', $this->fixture->value('court_award', 'status', 'court_award_id = ' . $line));
        }
    }

    // ---- Warnings, and what the officer gets back ---------------------------

    public function test_preview_returns_the_player_and_warns_on_recent_attendance_and_suspension(): void
    {
        $target = $this->player('recent');
        $this->fixture->addAttendance($this->park, $this->kingdom, $target);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET suspended = 1 WHERE mundane_id = ' . $target);

        $r = Legend::preview($this->officer, $target);

        $this->assertSame(0, $r['Status']);
        $this->assertSame(date('Y-m-d'), $r['Player']['LastAttendance']);
        $this->assertSame('', $r['Player']['LatestAward']);
        $this->assertTrue($r['Player']['Suspended']);
        $this->assertNotSame('', $r['Player']['Persona']);
        $this->assertNotSame('', $r['Player']['ParkName']);
        $this->assertNotSame('', $r['Player']['KingdomName']);
        $this->assertContains('Attended on ' . date('F j, Y') . ', within the last 90 days.', $r['Warnings']);
        $this->assertContains('This player is currently suspended or banned.', $r['Warnings']);
        $this->assertSame(0, Legend::convert($this->officer, $target, (int) date('Y'))['Status'], 'a suspended player can still be marked');
    }

    public function test_preview_warns_on_a_banned_player(): void
    {
        $target = $this->player('banned');
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET penalty_box = 1 WHERE mundane_id = ' . $target);

        $r = Legend::preview($this->officer, $target);

        $this->assertTrue($r['Player']['Suspended']);
        $this->assertContains('This player is currently suspended or banned.', $r['Warnings']);
    }

    public function test_preview_ignores_future_and_zero_dates_and_revoked_awards(): void
    {
        $target = $this->player('baddates');
        $attend = function (string $date) use ($target): void {
            $id = $this->fixture->addAttendance($this->park, $this->kingdom, $target);
            $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "attendance SET date = {$date} WHERE attendance_id = {$id}");
        };
        $award = function (string $date, int $revoked) use ($target): void {
            $this->fixture->pdo()->exec(
                'INSERT INTO ' . DB_PREFIX . "awards (kingdomaward_id, mundane_id, rank, date, given_by_id, note, at_park_id, at_kingdom_id, at_event_id, custom_name, award_id, by_whom_id, entered_at, revoked)
                 VALUES (0, {$target}, 0, {$date}, 0, '', 0, 0, 0, '', 0, 0, NOW(), {$revoked})"
            );
        };
        $attend('CURDATE() + INTERVAL 30 DAY');
        $attend("'0000-00-00'");
        $award('CURDATE() + INTERVAL 30 DAY', 0);
        $award("'0000-00-00'", 0);
        $award('CURDATE() - INTERVAL 1 DAY', 1);

        $none = Legend::preview($this->officer, $target);
        $longAgo = date('Y-m-d', strtotime('-200 days'));
        $attend("'{$longAgo}'");
        $award("'{$longAgo}'", 0);
        $real = Legend::preview($this->officer, $target);
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'awards WHERE mundane_id = ' . $target);

        $this->assertSame('', $none['Player']['LastAttendance']);
        $this->assertSame('', $none['Player']['LatestAward']);
        $this->assertSame([], $none['Warnings']);
        $this->assertSame($longAgo, $real['Player']['LastAttendance']);
        $this->assertSame($longAgo, $real['Player']['LatestAward']);
        $this->assertSame([], $real['Warnings']);
    }

    public function test_court_detail_says_whether_it_was_held_before_today(): void
    {
        $held = function (string $date): bool {
            $court = $this->fixture->addCourt($this->kingdom, $this->park);
            $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "court SET court_date = {$date} WHERE court_id = {$court}");
            return (new Court())->getCourtDetail($court)['HeldBeforeToday'];
        };

        $this->assertTrue($held("'" . date('Y-m-d', strtotime('-1 day')) . "'"));
        $this->assertFalse($held("'" . date('Y-m-d') . "'"));
        $this->assertFalse($held("'" . date('Y-m-d', strtotime('+1 day')) . "'"));
        $this->assertFalse($held('NULL'), 'an undated court counts as today');
    }

    public function test_preview_ignores_attendance_older_than_90_days_and_a_revoked_award(): void
    {
        $target = $this->player('longago');
        $attendance = $this->fixture->addAttendance($this->park, $this->kingdom, $target);
        $longAgo = date('Y-m-d', strtotime('-91 days'));
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "attendance SET date = '{$longAgo}' WHERE attendance_id = {$attendance}");
        $award = function (int $revoked) use ($target): void {
            $this->fixture->pdo()->exec(
                'INSERT INTO ' . DB_PREFIX . "awards (kingdomaward_id, mundane_id, rank, date, given_by_id, note, at_park_id, at_kingdom_id, at_event_id, custom_name, award_id, by_whom_id, entered_at, revoked)
                 VALUES (0, {$target}, 0, CURDATE() - INTERVAL {$revoked} DAY, 0, '', 0, 0, 0, '', 0, 0, NOW(), {$revoked})"
            );
        };
        $award(1);

        $r = Legend::preview($this->officer, $target);
        $this->fixture->pdo()->exec('DELETE FROM ' . DB_PREFIX . 'awards WHERE mundane_id = ' . $target);

        $this->assertSame($longAgo, $r['Player']['LastAttendance']);
        $this->assertSame('', $r['Player']['LatestAward'], 'a revoked award is no sign of anything');
        $this->assertSame([], $r['Warnings']);
    }

    public function test_convert_returns_and_stores_the_to_do_warnings_only(): void
    {
        $target = $this->player('todo');
        $this->fixture->addSeat($this->kingdom, $this->park, 'Regent', $target);
        $this->fixture->addAuthorization($target, ['unit_id' => $this->fixture->addUnit('Fixture Band')], AUTH_CREATE);
        $this->fixture->addAttendance($this->park, $this->kingdom, $target);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET suspended = 1 WHERE mundane_id = ' . $target);

        $r = Legend::convert($this->officer, $target, (int) date('Y'));

        $this->assertSame(0, $r['Status']);
        $this->assertCount(2, $r['Warnings']);
        $this->assertStringEndsWith(' will become vacant.', $r['Warnings'][0]);
        $this->assertSame('Fixture Band will have no manager.', $r['Warnings'][1]);
        $this->assertSame($r['Warnings'], json_decode($this->logRows($target)[0]['warnings_json'], true));

        $cleared = Legend::cleared($this->officer, $target);
        $this->assertSame($r['Warnings'], $cleared['Warnings']);
        $this->assertSame($this->dbDate('NOW()'), $cleared['ClearedOn']);
        $undo = Legend::undo($this->officer, $target);
        $this->assertSame($r['Warnings'], $undo['Warnings']);
        $this->assertSame($this->dbDate('NOW()'), $undo['ClearedOn']);
        $this->assertSame('[]', $this->logRows($target)[1]['warnings_json']);
    }

    public function test_undo_and_reconvert_keeps_the_restoration_list(): void
    {
        $target = $this->player('back');
        $this->fixture->addSeat($this->kingdom, 0, 'Regent', $target);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET active = 1 WHERE mundane_id = ' . $target);
        $first = Legend::convert($this->officer, $target, 2020);
        $this->assertNotEmpty($first['Cleared']);
        $this->assertSame(0, Legend::undo($this->officer, $target)['Status']);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'mundane SET active = 0 WHERE mundane_id = ' . $target);

        $this->assertSame([], Legend::convert($this->officer, $target, 2020)['Cleared']);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "legend_log SET created = NOW() - INTERVAL 3 DAY WHERE mundane_id = {$target} AND cleared_json <> '[]'");

        $cleared = Legend::cleared($this->officer, $target);
        $this->assertSame($first['Cleared'], $cleared['Cleared']);
        $this->assertSame($first['Warnings'], $cleared['Warnings']);
        $this->assertSame($this->dbDate('NOW() - INTERVAL 3 DAY'), $cleared['ClearedOn']);

        $undo = Legend::undo($this->officer, $target);
        $this->assertSame($first['Cleared'], $undo['Cleared']);
        $this->assertSame(0, (int) $this->fixture->value('mundane', 'active', 'mundane_id = ' . $target), 'prior_active is the newest conversion\'s');
    }

    public function test_cleared_on_is_empty_when_nothing_was_ever_cleared(): void
    {
        $target = $this->player('nothing');
        $this->assertSame([], Legend::convert($this->officer, $target, 2020)['Cleared']);

        $r = Legend::cleared($this->officer, $target);

        $this->assertSame(['Status' => 0, 'Cleared' => [], 'Warnings' => [], 'ClearedOn' => ''], $r);
    }

    /** The controller's year comes from a form field; anything but a whole number reads as 0, which is refused. */
    public function test_parse_year(): void
    {
        $this->assertSame(1999, Legend::parseYear('1999'));
        $this->assertSame(1999, Legend::parseYear(' 1999 '));
        foreach (['', 'abc', '1999abc', '1999.5', '19e2', null, []] as $raw) {
            $this->assertSame(0, Legend::parseYear($raw), var_export($raw, true));
        }
    }

    /** A date on the database's clock, for columns the code stamps with NOW(). */
    private function dbDate(string $expression): string
    {
        return (string) $this->fixture->pdo()->query("SELECT DATE({$expression})")->fetchColumn();
    }
}
