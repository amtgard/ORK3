<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W01WriteFixture.php';

/**
 * Wave 3B fix (W-09 review ruling) of the canonical `ApiDataPlayerModeration::authority_covered`, through the strict
 * caller `PUT /players/{id}/credentials`. A unit grant counts as covered when the actor holds unit-officer authority
 * over that unit (`Authorization::HasUnitOfficerAuthority`), so a unit grant planted on a player (create a unit, add
 * them, hand them ownership) no longer locks the player's own park officer out of their credentials. Uses W-01's
 * fixture read-only, for its credential-row cleanup.
 */
final class PlayerAuthorityCoverTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read', 'players:write', 'players:sensitive', 'account']];
    private const NEW = 'Cover-canary-pw-5e1a';

    private W01WriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W01WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    /** A unit whose active roster is the given players, and a unit grant on `$holder`. */
    private function unitWith(array $members, int $holder): int
    {
        $unit = $this->w->fx->insert('unit', ['name' => 'Cover unit ' . bin2hex(random_bytes(3)), 'type' => 'Company', 'description' => '', 'history' => '', 'url' => '']);
        foreach ($members as $m) {
            $this->w->fx->insert('unit_mundane', ['unit_id' => $unit, 'mundane_id' => $m, 'role' => 'member', 'title' => '', 'active' => 'Active']);
        }
        $this->w->grant($holder, ['unit_id' => $unit], 'create');
        return $unit;
    }

    private function reset(int $player, int $actor): \Ork\Api\Kernel\Response
    {
        return $this->call('PUT', '/v2/players/' . $player . '/credentials', ['key' => self::KEY, 'actor' => $actor, 'body' => ['password' => self::NEW]]);
    }

    public function testAParkOfficerResetsAPlayerCarryingAPlantedUnitGrant(): void
    {
        // the victim is homed in the officer's park and on the unit's roster: the officer has unit-officer authority
        $victim = $this->w->officerHomedInPark([]);
        $this->w->setPassword($victim, 'Old-cover-pw-77aa');
        $this->unitWith([$victim], $victim);
        $r = $this->reset($victim, $this->w->officer);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->w->trackCredential($victim, self::NEW);
        $this->assertTrue((new ApiDataAccount())->verify_password($victim, self::NEW));
    }

    public function testAParkOfficerOfAnUnrelatedParkIsStillRefusedForAUnitLeader(): void
    {
        // the leader is homed in the officer's park, but the unit's roster sits in another kingdom's park
        $leader = $this->w->officerHomedInPark([]);
        $this->w->setPassword($leader, 'Old-cover-pw-88bb');
        $farMember = $this->w->player(['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark]);
        $this->unitWith([$farMember], $leader);
        $this->assertProblem($this->reset($leader, $this->w->officer), 403, 'forbidden');
        $this->assertTrue((new ApiDataAccount())->verify_password($leader, 'Old-cover-pw-88bb'), 'unchanged');
        // the far park's officer covers the unit but is not the leader's officer: the route policy refuses
        $this->assertProblem($this->reset($leader, $this->w->farOfficer), 403, 'forbidden');
    }

    public function testTheHelperDirectly(): void
    {
        $m = new ApiDataPlayerModeration();
        $victim = $this->w->officerHomedInPark([]);
        $this->unitWith([$victim], $victim);
        $this->assertTrue($m->authority_covered($this->w->officer, $victim, true), 'unit-officer authority covers the grant');
        $leader = $this->w->officerHomedInPark([]);
        $farMember = $this->w->player(['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark]);
        $this->unitWith([$farMember], $leader);
        $this->assertFalse($m->authority_covered($this->w->officer, $leader, true));
        $this->assertTrue($m->authority_covered($this->w->officer, $leader, false), 'the lenient set never counts unit grants');
    }

    // ---- W-08 review: I-1 (a foreign grant in the lenient set), I-2 (a personal event grant in the strict set) -------

    private function suspend(int $player, int $actor): \Ork\Api\Kernel\Response
    {
        return $this->call('PUT', '/v2/players/' . $player . '/suspension', ['key' => self::KEY, 'actor' => $actor, 'body' => ['suspended' => true]]);
    }

    private function kingdomOfficer(int $kingdom, int $park, string $role): int
    {
        $id = $this->w->player(['kingdom_id' => $kingdom, 'park_id' => $park]);
        $this->w->grant($id, ['kingdom_id' => $kingdom], $role);
        return $id;
    }

    public function testAForeignGrantDoesNotShieldAPlayerFromTheirOwnMonarch(): void
    {
        // a kingdom-B player holds edit on a park of kingdom A (granted by someone in A)
        $player = $this->w->player(['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark]);
        $this->w->setPassword($player, 'Old-foreign-pw-31cc');
        $this->w->grant($player, ['park_id' => $this->w->park], 'edit');
        $monarchB = $this->kingdomOfficer($this->w->farKingdom, $this->w->farPark, 'create');
        $editB = $this->kingdomOfficer($this->w->farKingdom, $this->w->farPark, 'edit');

        $r = $this->suspend($player, $monarchB);
        $this->assertSame(200, $r->status, 'kingdom B create covers the foreign grant for moderation: ' . $r->body);
        $this->assertSame(1, (int) $this->w->column($player, 'suspended'));

        // strict set unchanged: a credential takeover must not hand over kingdom A's park
        $this->assertProblem($this->reset($player, $monarchB), 403, 'forbidden');
        $this->assertTrue((new ApiDataAccount())->verify_password($player, 'Old-foreign-pw-31cc'));

        // edit over kingdom B is not enough
        $other = $this->w->player(['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark]);
        $this->w->grant($other, ['park_id' => $this->w->park], 'edit');
        $this->assertProblem($this->suspend($other, $editB), 403, 'forbidden');
        $this->assertSame(0, (int) $this->w->column($other, 'suspended'));
    }

    public function testAPlantedPersonalEventGrantYieldsToTheHomeMonarch(): void
    {
        $event = $this->w->fx->insert('event', ['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark, 'mundane_id' => $this->w->farOfficer, 'unit_id' => 0, 'name' => 'Cover personal event']);
        $victim = $this->w->officerHomedInPark([]);
        $this->w->setPassword($victim, 'Old-event-pw-42dd');
        $this->w->grant($victim, ['event_id' => $event], 'edit');

        // the home park officer still cannot (Monarch level only)
        $this->assertProblem($this->reset($victim, $this->w->officer), 403, 'forbidden');
        $this->assertTrue((new ApiDataAccount())->verify_password($victim, 'Old-event-pw-42dd'));

        $monarch = $this->kingdomOfficer($this->w->kingdom, $this->w->park, 'create');
        $r = $this->reset($victim, $monarch);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->w->trackCredential($victim, self::NEW);
        $this->assertTrue((new ApiDataAccount())->verify_password($victim, self::NEW));
    }

    // ---- CL-P3B: managing event staff count in the strict set ------------------------------------------------------

    /** An occurrence of an event of the far kingdom (not the victim's), with $player on its staff with the given flags. */
    private function staffOnForeignEvent(int $player, array $flags): int
    {
        $event = $this->w->fx->insert('event', ['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark, 'mundane_id' => 0, 'unit_id' => 0, 'name' => 'Cover staffed event ' . bin2hex(random_bytes(3))]);
        $detail = $this->w->fx->insert('event_calendardetail', ['event_id' => $event, 'event_start' => '2027-06-01 09:00:00', 'event_end' => '2027-06-03 17:00:00', 'current' => 1]);
        $this->w->fx->insert('event_staff', $flags + ['event_calendardetail_id' => $detail, 'mundane_id' => $player, 'role_name' => 'Staff', 'can_manage' => 0, 'can_attendance' => 0, 'can_schedule' => 0, 'can_feast' => 0]);
        return $event;
    }

    public function testAManagingStafferOfAnotherKingdomsEventIsCoveredOnlyByTheHomeMonarch(): void
    {
        $victim = $this->w->officerHomedInPark([]);
        $this->w->setPassword($victim, 'Old-staff-pw-61ee');
        $this->staffOnForeignEvent($victim, ['can_manage' => 1]);

        // a credential takeover would hand the park officer that event's management
        $this->assertProblem($this->reset($victim, $this->w->officer), 403, 'forbidden');
        $this->assertTrue((new ApiDataAccount())->verify_password($victim, 'Old-staff-pw-61ee'), 'unchanged');
        $m = new ApiDataPlayerModeration();
        $this->assertFalse($m->authority_covered($this->w->officer, $victim, true));
        $this->assertTrue($m->authority_covered($this->w->officer, $victim, false), 'the lenient set never counts staff');

        $monarch = $this->kingdomOfficer($this->w->kingdom, $this->w->park, 'create');
        $r = $this->reset($victim, $monarch);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->w->trackCredential($victim, self::NEW);
        $this->assertTrue((new ApiDataAccount())->verify_password($victim, self::NEW));
    }

    public function testAnEventEditorCoversTheManagingStafferOfTheirEvent(): void
    {
        $victim = $this->w->officerHomedInPark([]);
        $event = $this->staffOnForeignEvent($victim, ['can_manage' => 1]);
        $editor = $this->w->officerHomedInPark(['event_id' => $event]);
        $m = new ApiDataPlayerModeration();
        $this->assertTrue($m->authority_covered($editor, $victim, true), 'edit on the event covers its managing staff');
        $this->assertFalse($m->authority_covered($this->w->stranger, $victim, true));
    }

    public function testScheduleAndFeastStaffAreNotCounted(): void
    {
        $victim = $this->w->officerHomedInPark([]);
        $this->w->setPassword($victim, 'Old-staff-pw-72ff');
        $this->staffOnForeignEvent($victim, ['can_schedule' => 1, 'can_feast' => 1]);
        $r = $this->reset($victim, $this->w->officer);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->w->trackCredential($victim, self::NEW);
        $this->assertTrue((new ApiDataPlayerModeration())->authority_covered($this->w->officer, $victim, true));
    }

    // ---- Wave 3B fix, part 3: owned events and attendance staff in the strict set ----------------------------------

    public function testAnAttendanceStafferOfAnotherKingdomsEventIsCoveredOnlyByTheHomeMonarch(): void
    {
        // `can_attendance` staff record attendance credits: counted like managing staff
        $victim = $this->w->officerHomedInPark([]);
        $this->w->setPassword($victim, 'Old-att-pw-83a1');
        $event = $this->staffOnForeignEvent($victim, ['can_attendance' => 1]);

        $this->assertProblem($this->reset($victim, $this->w->officer), 403, 'forbidden');
        $this->assertTrue((new ApiDataAccount())->verify_password($victim, 'Old-att-pw-83a1'), 'unchanged');
        $m = new ApiDataPlayerModeration();
        $this->assertTrue($m->authority_covered($this->w->officer, $victim, false), 'the lenient set never counts staff');
        $editor = $this->w->officerHomedInPark(['event_id' => $event]);
        $this->assertTrue($m->authority_covered($editor, $victim, true), 'edit on the event covers its attendance staff');

        $monarch = $this->kingdomOfficer($this->w->kingdom, $this->w->park, 'create');
        $r = $this->reset($victim, $monarch);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->w->trackCredential($victim, self::NEW);
        $this->assertTrue((new ApiDataAccount())->verify_password($victim, self::NEW));
    }

    public function testAPersonalEventOwnerYieldsToTheHomeMonarch(): void
    {
        // a legacy personal event of another kingdom, owned by the target
        $owner = $this->w->officerHomedInPark([]);
        $this->w->setPassword($owner, 'Old-owner-pw-94b2');
        $this->w->fx->insert('event', ['kingdom_id' => $this->w->farKingdom, 'park_id' => 0, 'mundane_id' => $owner, 'unit_id' => 0, 'name' => 'Cover personal event ' . bin2hex(random_bytes(3))]);

        $this->assertProblem($this->reset($owner, $this->w->officer), 403, 'forbidden');
        $this->assertTrue((new ApiDataAccount())->verify_password($owner, 'Old-owner-pw-94b2'), 'unchanged');
        $this->assertTrue((new ApiDataPlayerModeration())->authority_covered($this->w->officer, $owner, false), 'the lenient set never counts ownership');

        $monarch = $this->kingdomOfficer($this->w->kingdom, $this->w->park, 'create');
        $r = $this->reset($owner, $monarch);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->w->trackCredential($owner, self::NEW);
        $this->assertTrue((new ApiDataAccount())->verify_password($owner, self::NEW));
    }
}
