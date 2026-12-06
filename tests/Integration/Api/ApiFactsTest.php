<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ApiFactsTest extends TestCase
{
    use ApiReleasesConnections;

    private const MISS = 2147000000;

    private ApiFactsFixture $fx;
    private ApiFacts $facts;
    private int $kingdom;
    private int $park;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fx = ApiFactsFixture::create();
        $this->facts = new ApiFacts();
        $this->kingdom = $this->fx->firstKingdomId();
        $this->park = $this->fx->firstParkId($this->kingdom);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
    }

    private function player(array $o = []): int
    {
        return $this->fx->player($o + ['kingdom_id' => $this->kingdom, 'park_id' => $this->park]);
    }

    public function testPublicMethodsAllHaveUnderscores(): void
    {
        foreach ((new ReflectionClass(ApiFacts::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->isConstructor() || $m->getDeclaringClass()->getName() !== ApiFacts::class) {
                continue;
            }
            $this->assertStringContainsString('_', $m->getName());
        }
    }

    public function testAccountStateHitAndMiss(): void
    {
        $id = $this->player();
        $s = $this->facts->account_state($id);
        $this->assertSame(
            ['active' => true, 'suspended' => false, 'suspended_until' => null, 'penalty_box' => false,
                'is_legend' => false, 'restricted_now' => false, 'park_id' => $this->park, 'kingdom_id' => $this->kingdom],
            $s
        );
        $this->assertNull($this->facts->account_state(self::MISS));
    }

    public function testRestrictedNowCases(): void
    {
        $cases = [
            'past' => [['suspended' => 1, 'suspended_until' => date('Y-m-d', strtotime('-3 days'))], false],
            'future' => [['suspended' => 1, 'suspended_until' => date('Y-m-d', strtotime('+3 days'))], true],
            'today' => [['suspended' => 1, 'suspended_until' => date('Y-m-d')], true],
            'null until' => [['suspended' => 1, 'suspended_until' => null], true],
            'zero until' => [['suspended' => 1, 'suspended_until' => '0000-00-00'], true],
            'not suspended, future date' => [['suspended' => 0, 'suspended_until' => date('Y-m-d', strtotime('+3 days'))], false],
            'penalty box' => [['penalty_box' => 1], true],
            'legend' => [['is_legend' => 1], true],
            'inactive only' => [['active' => 0], false],
        ];
        foreach ($cases as $label => [$set, $expected]) {
            $id = $this->player($set);
            $this->assertSame($expected, $this->facts->account_state($id)['restricted_now'], $label);
        }
        $inactive = $this->facts->account_state($this->player(['active' => 0]));
        $this->assertFalse($inactive['active']);
    }

    public function testSessionMetaFindsDigestAndNotRaw(): void
    {
        $p = $this->player();
        $stored = bin2hex(random_bytes(16));
        $rawOnly = bin2hex(random_bytes(16));
        $this->fx->session($p, $stored);
        $this->fx->session($p, $rawOnly, true);
        $m = $this->facts->session_meta($stored);
        $this->assertSame(['created' => '2026-01-02 03:04:05', 'user_agent' => 'ApiFactsTest/1.0'], $m);
        $this->assertNull($this->facts->session_meta($rawOnly));
        $this->assertNull($this->facts->session_meta(bin2hex(random_bytes(16))));
        $this->assertNull($this->facts->session_meta(''));
    }

    public function testPlayerScope(): void
    {
        $id = $this->player(['restricted' => 1]);
        $this->fx->insert('mundane_design', ['mundane_id' => $id, 'show_mundane_first' => 1, 'show_email' => 1]);
        $this->assertSame(
            ['park_id' => $this->park, 'kingdom_id' => $this->kingdom, 'restricted' => true, 'is_legend' => false,
                'show_given' => true, 'show_surname' => false, 'show_email' => true],
            $this->facts->player_scope($id)
        );
        $plain = $this->facts->player_scope($this->player());
        $this->assertFalse($plain['show_given']);
        $this->assertTrue($this->facts->player_scope($this->player(['is_legend' => 1]))['is_legend']);
        $this->assertNull($this->facts->player_scope(self::MISS));
    }

    /** H-08: the batch read answers exactly what player_scope answers per id, and primes its memo. */
    public function testPlayerScopesBatchMatchesPlayerScope(): void
    {
        $designed = $this->player(['restricted' => 1]);
        $this->fx->insert('mundane_design', ['mundane_id' => $designed, 'show_mundane_last' => 1, 'show_email' => 1]);
        $plain = $this->player();
        $legend = $this->player(['is_legend' => 1]);
        $ids = [$designed, $plain, $legend, self::MISS, $plain, 0, -4];

        $batch = $this->facts->player_scopes($ids);
        $this->assertSame([$designed, $plain, $legend, self::MISS], array_keys($batch));
        $fresh = new ApiFacts();
        foreach ([$designed, $plain, $legend, self::MISS] as $id) {
            $this->assertSame($fresh->player_scope($id), $batch[$id], "player $id");
        }
        $this->assertSame([], $this->facts->player_scopes([]));

        // The batch primed the per-id memo: a later change is not seen within the request.
        $this->fx->updatePlayer($plain, ['restricted' => 1]);
        $this->assertFalse($this->facts->player_scope($plain)['restricted']);
        $this->assertTrue((new ApiFacts())->player_scope($plain)['restricted']);
    }

    public function testParkAndKingdomScope(): void
    {
        $this->assertSame(['kingdom_id' => $this->kingdom, 'active' => true], $this->facts->park_scope($this->park));
        $this->assertNull($this->facts->park_scope(self::MISS));
        $k = $this->facts->kingdom_scope($this->kingdom);
        $this->assertIsInt($k['parent_kingdom_id']);
        $this->assertTrue($k['active']);
        $this->assertNull($this->facts->kingdom_scope(self::MISS));
    }

    public function testUnitScope(): void
    {
        $u = $this->fx->insert('unit', ['type' => 'Company', 'name' => 'ApiFacts unit']);
        $this->assertSame(['type' => 'Company', 'active' => true], $this->facts->unit_scope($u));
        $this->assertNull($this->facts->unit_scope(self::MISS));
    }

    public function testEventAndOccurrenceScope(): void
    {
        $owner = $this->player();
        $e = $this->fx->insert('event', [
            'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'unit_id' => 0,
            'mundane_id' => $owner, 'name' => 'ApiFacts event', 'status' => 'draft',
        ]);
        $o = $this->fx->insert('event_calendardetail', ['event_id' => $e]);
        $expected = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'unit_id' => 0, 'owner_player_id' => $owner, 'status' => 'draft'];
        $this->assertSame($expected, $this->facts->event_scope($e));
        $this->assertSame(['event_id' => $e] + $expected, $this->facts->occurrence_scope($o));
        $this->assertNull($this->facts->event_scope(self::MISS));
        $this->assertNull($this->facts->occurrence_scope(self::MISS));
    }

    public function testAttendanceScope(): void
    {
        $p = $this->player();
        $a = $this->fx->insert('attendance', [
            'mundane_id' => $p, 'park_id' => $this->park, 'kingdom_id' => $this->kingdom,
            'event_id' => 7, 'event_calendardetail_id' => 9, 'date' => '2026-01-01',
        ]);
        $this->assertSame(
            ['player_id' => $p, 'park_id' => $this->park, 'kingdom_id' => $this->kingdom, 'event_id' => 7, 'occurrence_id' => 9],
            $this->facts->attendance_scope($a)
        );
        $this->assertNull($this->facts->attendance_scope(self::MISS));
    }

    public function testPlayerOwnedRows(): void
    {
        $p = $this->player();
        $award = $this->fx->insert('awards', ['mundane_id' => $p]);
        $note = $this->fx->insert('mundane_note', ['mundane_id' => $p]);
        $dues = $this->fx->insert('dues', ['mundane_id' => $p, 'kingdom_id' => $this->kingdom, 'park_id' => $this->park]);
        $this->assertSame(['player_id' => $p, 'owner_id' => $p], $this->facts->award_row_scope($award));
        $this->assertSame(['player_id' => $p], $this->facts->note_scope($note));
        $this->assertSame(['player_id' => $p], $this->facts->dues_scope($dues));
        $this->assertNull($this->facts->award_row_scope(self::MISS));
        $this->assertNull($this->facts->note_scope(self::MISS));
        $this->assertNull($this->facts->dues_scope(self::MISS));
    }

    /**
     * CL-P3A (W-03 C-1): a revoked award is held by nobody (mundane_id 0), so its owner falls back to stripped_from, the
     * player it was taken from. player_id stays the holder, so a revoked row is never "held" by the fallback.
     */
    public function testAwardRowOwnerFallsBackToStrippedFrom(): void
    {
        $p = $this->player();
        $revoked = $this->fx->insert('awards', ['mundane_id' => 0, 'stripped_from' => $p, 'revoked' => 1]);
        $orphan = $this->fx->insert('awards', ['mundane_id' => 0, 'stripped_from' => null]);
        $held = $this->fx->insert('awards', ['mundane_id' => $p, 'stripped_from' => 0]);
        $this->assertSame(['player_id' => 0, 'owner_id' => $p], $this->facts->award_row_scope($revoked));
        $this->assertSame(['player_id' => 0, 'owner_id' => 0], $this->facts->award_row_scope($orphan));
        $this->assertSame(['player_id' => $p, 'owner_id' => $p], $this->facts->award_row_scope($held));
    }

    public function testCourtScopeAndChildren(): void
    {
        $c = $this->fx->insert('court', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'status' => 'published', 'name' => 'ApiFacts court']);
        $this->assertSame(['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'status' => 'published'], $this->facts->court_scope($c));
        $this->assertNull($this->facts->court_scope(self::MISS));

        $line = $this->fx->insert('court_award', ['court_id' => $c, 'mundane_id' => $this->player()]);
        $note = $this->fx->insert('court_note', ['court_id' => $c]);
        $art = $this->fx->insert('court_award_artisan', ['court_award_id' => $line, 'mundane_id' => $this->player()]);
        foreach (['line' => $line, 'note' => $note] as $kind => $id) {
            $this->assertSame(['court_id' => $c], $this->facts->court_child_scope($kind, $id), $kind);
            $this->assertNull($this->facts->court_child_scope($kind, self::MISS), $kind);
        }
        // W-00.2 (P3-05): an artisan also names its line, so /courts/{c}/lines/{l}/artisans/{a} can prove a belongs to l.
        $this->assertSame(['court_id' => $c, 'line_id' => $line], $this->facts->court_child_scope('artisan', $art));
        $this->assertNull($this->facts->court_child_scope('artisan', self::MISS));
        $this->expectException(InvalidArgumentException::class);
        $this->facts->court_child_scope('bogus', 1);
    }

    public function testRecommendationScope(): void
    {
        $recipient = $this->player();
        $author = $this->player();
        $r = $this->fx->insert('recommendations', ['mundane_id' => $recipient, 'recommended_by_id' => $author]);
        $this->assertSame(
            ['recipient_id' => $recipient, 'author_id' => $author, 'kingdom_id' => $this->kingdom, 'park_id' => $this->park],
            $this->facts->recommendation_scope($r)
        );
        $this->assertNull($this->facts->recommendation_scope(self::MISS));
    }

    public function testCalendarItemScope(): void
    {
        $i = $this->fx->insert('calendar_item', [
            'kingdom_id' => $this->kingdom, 'park_id' => 0, 'name' => 'ApiFacts', 'is_officer_only' => 1, 'is_locals_only' => 0,
        ]);
        $this->assertSame(
            ['kingdom_id' => $this->kingdom, 'park_id' => 0, 'officer_only' => true, 'locals_only' => false],
            $this->facts->calendar_item_scope($i)
        );
        $this->assertNull($this->facts->calendar_item_scope(self::MISS));
    }

    public function testQualScope(): void
    {
        $q = $this->fx->insert('qual_question', ['kingdom_id' => $this->kingdom]);
        $s = $this->fx->insert('qual_question_set', ['kingdom_id' => $this->kingdom]);
        $p = $this->player();
        $a = $this->fx->insert('qual_attempt', ['kingdom_id' => $this->kingdom, 'player_id' => $p]);
        $this->assertSame(['kingdom_id' => $this->kingdom], $this->facts->qual_scope('question', $q));
        $this->assertSame(['kingdom_id' => $this->kingdom], $this->facts->qual_scope('set', $s));
        $this->assertSame(['kingdom_id' => $this->kingdom, 'player_id' => $p], $this->facts->qual_scope('attempt', $a));
        foreach (['question', 'set', 'attempt'] as $kind) {
            $this->assertNull($this->facts->qual_scope($kind, self::MISS), $kind);
        }
        $this->expectException(InvalidArgumentException::class);
        $this->facts->qual_scope('bogus', 1);
    }

    public function testBonusCreditScope(): void
    {
        $p = $this->player();
        $cat = $this->fx->insert('bonus_credit_category', ['scope_type' => 'kingdom', 'scope_id' => $this->kingdom, 'name' => 'ApiFacts']);
        $b = $this->fx->insert('bonus_credit', ['mundane_id' => $p, 'category_id' => $cat]);
        $this->assertSame(
            ['player_id' => $p, 'category_id' => $cat, 'scope_type' => 'kingdom', 'scope_id' => $this->kingdom],
            $this->facts->bonus_credit_scope($b)
        );
        $this->assertNull($this->facts->bonus_credit_scope(self::MISS));
    }

    public function testChildScopeHitAndMissForEveryKind(): void
    {
        $p = $this->player();
        $author = $this->player();
        $e = $this->fx->insert('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => $p, 'name' => 'ApiFacts']);
        $o = $this->fx->insert('event_calendardetail', ['event_id' => $e]);
        $rec = $this->fx->insert('recommendations', ['mundane_id' => $p, 'recommended_by_id' => $author]);
        $u = $this->fx->insert('unit', ['name' => 'ApiFacts unit']);
        $sv = 4242;
        $cases = [
            'milestone' => [$this->fx->insert('player_milestones', ['mundane_id' => $p]), ['player_id' => $p]],
            'park_day' => [$this->fx->insert('parkday', ['park_id' => $this->park]), ['park_id' => $this->park]],
            'unit_member' => [$this->fx->insert('unit_mundane', ['unit_id' => $u, 'mundane_id' => $p]), ['unit_id' => $u]],
            'grant' => [
                $this->fx->insert('authorization', ['mundane_id' => $p, 'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']),
                ['scope_type' => 'park', 'scope_id' => $this->park, 'park_id' => $this->park, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0],
            ],
            'schedule_item' => [$this->fx->insert('event_schedule', ['event_calendardetail_id' => $o]), ['event_id' => $e, 'occurrence_id' => $o]],
            'event_staff' => [$this->fx->insert('event_staff', ['event_calendardetail_id' => $o, 'mundane_id' => $p]), ['event_id' => $e, 'occurrence_id' => $o]],
            'rec_second' => [
                $this->fx->insert('recommendation_seconds', ['recommendations_id' => $rec, 'supporter_mundane_id' => $author]),
                ['rec_id' => $rec, 'author_id' => $author],
            ],
            'attendance_link' => [
                $this->fx->insert('attendance_link', ['token' => bin2hex(random_bytes(8)), 'park_id' => $this->park, 'kingdom_id' => $this->kingdom, 'event_id' => $e, 'event_calendardetail_id' => $o]),
                ['scope_type' => 'event', 'scope_id' => $e, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => $e, 'unit_id' => 0, 'occurrence_id' => $o],
            ],
            'survey_page' => [$this->fx->insert('survey_page', ['survey_id' => $sv]), ['survey_id' => $sv]],
            'survey_question' => [$this->fx->insert('survey_question', ['survey_id' => $sv, 'page_id' => 1]), ['survey_id' => $sv]],
            'survey_image' => [$this->fx->insert('survey_image', ['survey_id' => $sv, 'token' => bin2hex(random_bytes(8))]), ['survey_id' => $sv]],
            'kingdom_award' => [$this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'name' => 'ApiFacts']), ['kingdom_id' => $this->kingdom]],
            'bonus_category' => [
                $this->fx->insert('bonus_credit_category', ['scope_type' => 'ork', 'scope_id' => 0, 'name' => 'ApiFacts']),
                ['scope_type' => 'ork', 'scope_id' => 0, 'kingdom_id' => 0],
            ],
            'notification' => [$this->fx->insert('notification', ['mundane_id' => $p]), ['player_id' => $p]],
            // W-00.2 (P3-05): a kingdom's bonus-credit granter row.
            'bonus_granter' => [
                $this->fx->insert('bonus_credit_granter', ['kingdom_id' => $this->kingdom, 'mundane_id' => $p, 'category_id' => 0, 'added_by' => $author, 'added_at' => '2026-12-01 00:00:00']),
                ['kingdom_id' => $this->kingdom, 'player_id' => $p],
            ],
        ];
        $this->assertCount(15, $cases);
        foreach ($cases as $kind => [$id, $expected]) {
            $this->assertSame($expected, $this->facts->child_scope($kind, $id), $kind);
            $this->assertNull($this->facts->child_scope($kind, self::MISS), $kind . ' miss');
        }
    }

    public function testChildScopeGrantPicksTheMostSpecificColumn(): void
    {
        $p = $this->player();
        $k = $this->fx->insert('authorization', ['mundane_id' => $p, 'kingdom_id' => $this->kingdom, 'park_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'admin']);
        $this->assertSame(
            ['scope_type' => 'kingdom', 'scope_id' => $this->kingdom, 'park_id' => 0, 'kingdom_id' => $this->kingdom, 'event_id' => 0, 'unit_id' => 0],
            $this->facts->child_scope('grant', $k)
        );
    }

    public function testGrantAndLinkTypedIdsDoNotCollideAcrossTypes(): void
    {
        $p = $this->player();
        // A park whose id equals a kingdom id, and a kingdom whose id equals a park id.
        $parkGrant = $this->fx->insert('authorization', ['mundane_id' => $p, 'kingdom_id' => 0, 'park_id' => 7, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $kingdomGrant = $this->fx->insert('authorization', ['mundane_id' => $p, 'kingdom_id' => 7, 'park_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $pg = $this->facts->child_scope('grant', $parkGrant);
        $kg = $this->facts->child_scope('grant', $kingdomGrant);
        $this->assertSame([7, 0], [$pg['park_id'], $pg['kingdom_id']]);
        $this->assertSame([0, 7], [$kg['park_id'], $kg['kingdom_id']]);

        $parkLink = $this->fx->insert('attendance_link', ['token' => bin2hex(random_bytes(8)), 'park_id' => 7, 'kingdom_id' => 0, 'event_id' => null]);
        $kingdomLink = $this->fx->insert('attendance_link', ['token' => bin2hex(random_bytes(8)), 'park_id' => 0, 'kingdom_id' => 7, 'event_id' => null]);
        $pl = $this->facts->child_scope('attendance_link', $parkLink);
        $kl = $this->facts->child_scope('attendance_link', $kingdomLink);
        $this->assertSame([7, 0], [$pl['park_id'], $pl['kingdom_id']]);
        $this->assertSame([0, 7], [$kl['park_id'], $kl['kingdom_id']]);
        // CL-P3A: only an event link carries its occurrence; a park or kingdom link reads 0, as do its other typed ids.
        $this->assertSame([0, 0], [$pl['occurrence_id'], $kl['occurrence_id']]);

        // A grant carrying both ids is a park grant: the kingdom id must read 0.
        $both = $this->fx->insert('authorization', ['mundane_id' => $p, 'kingdom_id' => 3, 'park_id' => 7, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $b = $this->facts->child_scope('grant', $both);
        $this->assertSame([7, 0], [$b['park_id'], $b['kingdom_id']]);
    }

    public function testChildScopeUnknownKindThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->facts->child_scope('bogus', 1);
    }

    public function testMemoisesWithinTheRequest(): void
    {
        $id = $this->player();
        $first = $this->facts->player_scope($id);
        $this->fx->updatePlayer($id, ['restricted' => 1]);
        $this->assertSame($first, $this->facts->player_scope($id));
        $this->assertTrue((new ApiFacts())->player_scope($id)['restricted']);
    }
}
