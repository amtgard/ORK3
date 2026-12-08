<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Store whose connection can report how many statements it has run, so the
 * projection's query count can be compared across data sizes (no N+1).
 */
final class OrgPublicCountingStore extends OrgStore
{
    public function questions(): int
    {
        $this->db->Clear();
        $row = $this->_firstRow($this->db->DataSet("SHOW SESSION STATUS LIKE 'Questions'"));

        return $row === null ? -1 : (int) $row['Value'];
    }
}

/**
 * OrgPublic: the anonymous-safe read projection behind the org_roster /
 * org_chart blocks and the profile pill. Everything here goes through the
 * real data path (OrgStore + ork_mundane + ork_org_consent + ork_officer).
 */
final class OrgPublicTest extends TestCase
{
    private const HOLDER_KEYS = ['primary', 'secondary', 'photo', 'bio', 'contact', 'profile_url'];

    private OrgFixture $fixture;

    private OrgPublicCountingStore $store;

    private OrgPublic $public;

    /** @var array{type: string, id: int} */
    private array $scope;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }

        $this->fixture = OrgFixture::create();
        $this->store = new OrgPublicCountingStore();
        $this->public = new OrgPublic($this->store);
        $this->scope = $this->fixture->scope();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    /* ---------------------------------------------------------------- helpers */

    private function makeBody(string $slug, string $name, int $sort = 0): int
    {
        $id = $this->store->_SaveBody([
            'scope_type' => $this->scope['type'],
            'scope_id' => $this->scope['id'],
            'name' => $name,
            'slug' => $slug,
            'sort' => $sort,
        ]);
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function makeSeat(int $bodyId, string $title, ?int $parentId = null, array $extra = []): int
    {
        $id = $this->store->_InsertSeat(array_merge([
            'body_id' => $bodyId,
            'parent_seat_id' => $parentId,
            'title' => $title,
        ], $extra));
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function monarchSeat(int $bodyId, string $title, int $kingdomId, ?int $parentId = null, array $extra = []): int
    {
        return $this->makeSeat($bodyId, $title, $parentId, array_merge([
            'holder_mode' => 'officer',
            'officer_role' => 'Monarch',
            'officer_kingdom_id' => $kingdomId,
        ], $extra));
    }

    private function hold(int $seatId, int $mundaneId, array $extra = [], string $start = '2020-01-01'): int
    {
        $id = $this->store->_InsertHolder(array_merge(
            ['seat_id' => $seatId, 'mundane_id' => $mundaneId, 'start_date' => $start],
            $extra
        ));
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function roster(array $opts = []): array
    {
        return $this->public->Roster($this->scope['type'], $this->scope['id'], $opts);
    }

    private function chart(array $opts = []): array
    {
        return $this->public->Chart($this->scope['type'], $this->scope['id'], $opts);
    }

    /** @return array<string, array> seat title => seat entry, across every body */
    private function seatsByTitle(array $roster): array
    {
        $out = [];
        foreach ($roster as $group) {
            foreach ($group['seats'] as $seat) {
                $out[$seat['title']] = $seat;
            }
        }

        return $out;
    }

    /** Every string anywhere in the structure, plus every key, for leak checks. */
    private function dump(array $data): string
    {
        return serialize($data) . "\n" . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /* --------------------------------------------------------- name disclosure */

    /**
     * consent (unset / no / yes) x public_office (0 / 1) x persona (set / empty),
     * each combination a seat of its own holding one player.
     */
    public function testNameConsentMatrixThroughTheRealDataPath(): void
    {
        $body = $this->makeBody('matrix', 'Matrix');
        $expect = [];
        foreach ([null, 0, 1] as $consent) {
            foreach ([0, 1] as $po) {
                foreach ([true, false] as $hasPersona) {
                    $tag = 'c' . ($consent === null ? 'u' : (string) $consent) . '-po' . $po . '-' . ($hasPersona ? 'p' : 'np');
                    $seat = $this->makeSeat($body, 'Seat ' . $tag, null, ['public_office' => $po]);
                    $pid = $this->fixture->createPlayer($tag);
                    $this->fixture->updatePlayer($pid, [
                        'persona' => $hasPersona ? 'Persona ' . $tag : '',
                        'given_name' => 'Given' . $tag,
                        'surname' => 'Sur' . $tag,
                    ]);
                    if ($consent !== null) {
                        $this->assertTrue($this->store->_SetConsent($pid, $consent, null));
                    }
                    $this->hold($seat, $pid);

                    $shared = $consent === null ? $po === 1 : $consent === 1;
                    $real = 'Given' . $tag . ' Sur' . $tag;
                    if ($hasPersona) {
                        $expect['Seat ' . $tag] = $shared ? ['Persona ' . $tag, $real] : ['Persona ' . $tag, ''];
                    } else {
                        $expect['Seat ' . $tag] = $shared ? [$real, ''] : null;   // null = dropped
                    }
                }
            }
        }

        $seats = $this->seatsByTitle($this->roster(['show_vacant' => true]));
        $dump = $this->dump($this->roster(['show_vacant' => true]));
        foreach ($expect as $title => $names) {
            $this->assertArrayHasKey($title, $seats);
            if ($names === null) {
                $this->assertSame([], $seats[$title]['holders'], $title . ': no publishable name, holder dropped');
                $this->assertTrue($seats[$title]['vacant'], $title . ': seat reads vacant');
                continue;
            }
            $this->assertCount(1, $seats[$title]['holders'], $title);
            $h = $seats[$title]['holders'][0];
            $this->assertSame(self::HOLDER_KEYS, array_keys($h));
            $this->assertSame($names[0], $h['primary'], $title . ' primary');
            $this->assertSame($names[1], $h['secondary'], $title . ' secondary');
            $this->assertFalse($seats[$title]['vacant']);
        }
        // Withheld real names appear nowhere in the payload.
        foreach ($expect as $title => $names) {
            $tag = substr($title, 5);
            $shownReal = $names !== null && ($names[1] !== '' || str_starts_with($names[0], 'Given'));
            if (!$shownReal) {
                $this->assertStringNotContainsString('Sur' . $tag, $dump, $title . ' surname leaked');
            }
        }

        // Without show_vacant the dropped-name seats disappear entirely.
        $hidden = $this->seatsByTitle($this->roster());
        foreach ($expect as $title => $names) {
            $this->assertSame($names !== null, isset($hidden[$title]), $title);
        }
    }

    /* ----------------------------------------------------------------- contact */

    public function testPersonalEmailIsAbsentUnlessOptedInAndThenOnlyEncoded(): void
    {
        $body = $this->makeBody('contact', 'Contact');
        $seat = $this->makeSeat($body, 'Webmaster', null, ['contact_email' => 'webmaster@example.test']);
        $bare = $this->makeSeat($body, 'Scribe');

        $unset = $this->fixture->createPlayer('mailunset');
        $refused = $this->fixture->createPlayer('mailno');
        $agreed = $this->fixture->createPlayer('mailyes');
        $this->assertTrue($this->store->_SetConsent($refused, null, 0));
        $this->assertTrue($this->store->_SetConsent($agreed, null, 1));
        $this->hold($seat, $unset, ['contact_mode' => 'personal']);
        $this->hold($seat, $refused, ['contact_mode' => 'personal'], '2020-02-01');
        $this->hold($bare, $agreed, ['contact_mode' => 'personal']);

        $roster = $this->roster();
        $dump = $this->dump($roster) . $this->dump($this->chart()) . $this->dump($this->public->SeatsForPlayer($unset));
        foreach ([$unset, $refused] as $pid) {
            $email = $this->fixture->playerEmail($pid);
            $this->assertNotSame('', $email);
            $this->assertStringNotContainsString($email, $dump);
            $this->assertStringNotContainsString(OrgDisclosure::EncodeEmail($email), $dump);
        }
        $this->assertStringNotContainsString('mundane_id', $dump);
        $this->assertStringNotContainsString('restricted', $dump);
        $this->assertStringNotContainsString('consent', $dump);
        $this->assertStringNotContainsString('@', $dump, 'no literal address of any kind');

        $seats = $this->seatsByTitle($roster);
        $encodedSeat = OrgDisclosure::EncodeEmail('webmaster@example.test');
        $this->assertSame($encodedSeat, $seats['Webmaster']['contact']);
        // Not opted in: falls back to the seat address, never the player's own.
        foreach ($seats['Webmaster']['holders'] as $h) {
            $this->assertSame($encodedSeat, $h['contact']);
        }
        // Opted in: the player's own address, encoded.
        $this->assertSame('', $seats['Scribe']['contact']);
        $this->assertSame(
            OrgDisclosure::EncodeEmail($this->fixture->playerEmail($agreed)),
            $seats['Scribe']['holders'][0]['contact']
        );
    }

    public function testContactModeNoneAndSeatWithoutAddressPublishNothing(): void
    {
        $body = $this->makeBody('quiet', 'Quiet');
        $seat = $this->makeSeat($body, 'Quiet Seat');
        $p = $this->fixture->createPlayer('quiet');
        $this->assertTrue($this->store->_SetConsent($p, null, 1));
        $this->hold($seat, $p, ['contact_mode' => 'none']);

        $h = $this->seatsByTitle($this->roster())['Quiet Seat']['holders'][0];
        $this->assertSame('', $h['contact']);
        $this->assertStringNotContainsString($this->fixture->playerEmail($p), $this->dump($this->roster()));
    }

    /* --------------------------------------------------------------- restricted */

    public function testRestrictedHolderIsOmittedEverywhere(): void
    {
        $body = $this->makeBody('restr', 'Restricted Body');
        $seat = $this->makeSeat($body, 'Hidden Seat');
        $mixed = $this->makeSeat($body, 'Mixed Seat');
        $r = $this->fixture->createPlayer('restricted', 1);
        $ok = $this->fixture->createPlayer('visible');
        $this->assertTrue($this->store->_SetConsent($r, 1, 1));
        $this->hold($seat, $r, ['contact_mode' => 'personal']);
        $this->hold($mixed, $r);
        $this->hold($mixed, $ok);

        $seats = $this->seatsByTitle($this->roster());
        $this->assertArrayNotHasKey('Hidden Seat', $seats, 'only holder restricted => vacant => hidden');
        $this->assertCount(1, $seats['Mixed Seat']['holders']);
        $this->assertSame('T3ORG visible', $seats['Mixed Seat']['holders'][0]['primary']);
        $this->assertSame('Player/profile/' . $ok, $seats['Mixed Seat']['holders'][0]['profile_url']);

        $withVacant = $this->seatsByTitle($this->roster(['show_vacant' => true]));
        $this->assertTrue($withVacant['Hidden Seat']['vacant']);
        $this->assertSame([], $withVacant['Hidden Seat']['holders']);

        $dump = $this->dump($this->roster(['show_vacant' => true])) . $this->dump($this->chart(['show_vacant' => true]));
        $this->assertStringNotContainsString('T3ORG restricted', $dump);
        $this->assertStringNotContainsString('Givenrestricted', $dump);
        $this->assertStringNotContainsString('Player/profile/' . $r . '"', $dump);
        $this->assertStringNotContainsString($this->fixture->playerEmail($r), $dump);
        $this->assertSame([], $this->public->SeatsForPlayer($r));
    }

    /* ------------------------------------------------------------ derived seats */

    public function testDerivedMonarchSeatsResolveVacateAndHide(): void
    {
        $body = $this->makeBody('aicom', 'AICOM');
        $root = $this->makeSeat($body, 'AICOM');

        $kA = $this->fixture->createKingdom('Alpha');
        $kB = $this->fixture->createKingdom('Bravo');          // no officer row
        $kC = $this->fixture->createKingdom('Charlie');        // restricted monarch
        $kD = $this->fixture->createKingdom('Delta');          // vacant office row
        $kP = $this->fixture->createKingdom('Principality', $kA);

        $mA = $this->fixture->createPlayer('monarcha');
        $mC = $this->fixture->createPlayer('monarchc', 1);
        $mP = $this->fixture->createPlayer('monarchp');
        $this->fixture->makeMonarch($kA, $mA);
        $this->fixture->makeMonarch($kC, $mC);
        $this->fixture->makeMonarch($kD, 0);
        $this->fixture->makeMonarch($kP, $mP);

        $this->monarchSeat($body, 'Alpha Monarch', $kA, $root, ['contact_email' => 'alpha@example.test']);
        $this->monarchSeat($body, 'Bravo Monarch', $kB, $root);
        $this->monarchSeat($body, 'Charlie Monarch', $kC, $root);
        $this->monarchSeat($body, 'Delta Monarch', $kD, $root);
        $this->monarchSeat($body, 'Principality Monarch', $kP, $root);

        $seats = $this->seatsByTitle($this->roster());
        $this->assertSame(['Alpha Monarch'], array_keys($seats), 'vacant derived seats hidden by default');
        $alpha = $seats['Alpha Monarch'];
        $this->assertFalse($alpha['vacant']);
        $this->assertSame(OrgDisclosure::EncodeEmail('alpha@example.test'), $alpha['contact']);
        $this->assertCount(1, $alpha['holders']);
        $this->assertSame('T3ORG monarcha', $alpha['holders'][0]['primary']);
        $this->assertSame('', $alpha['holders'][0]['secondary'], 'unset consent, no public_office');
        $this->assertSame('', $alpha['holders'][0]['contact'], 'derived holders publish no personal contact');
        $this->assertSame('Player/profile/' . $mA, $alpha['holders'][0]['profile_url']);

        $all = $this->seatsByTitle($this->roster(['show_vacant' => true]));
        foreach (['Bravo Monarch', 'Charlie Monarch', 'Delta Monarch', 'AICOM'] as $t) {
            $this->assertArrayHasKey($t, $all, $t);
            $this->assertTrue($all[$t]['vacant'], $t . ' vacant');
            $this->assertSame([], $all[$t]['holders'], $t);
        }
        $this->assertArrayNotHasKey('Principality Monarch', $all, 'principality is not an AICOM kingdom');

        $dump = $this->dump($this->roster(['show_vacant' => true])) . $this->dump($this->chart(['show_vacant' => true]));
        $this->assertStringNotContainsString('T3ORG monarchc', $dump, 'restricted monarch');
        $this->assertStringNotContainsString('T3ORG monarchp', $dump, 'principality monarch');
        $this->assertStringNotContainsString('Principality Monarch', $dump);
        $this->assertStringNotContainsString($this->fixture->playerEmail($mA), $dump);

        // Derived seats never feed the profile pill.
        $this->assertSame([], $this->public->SeatsForPlayer($mA));
    }

    public function testDerivedMonarchHonoursConsentAndPublicOffice(): void
    {
        $body = $this->makeBody('aicom', 'AICOM');
        $k = $this->fixture->createKingdom('Echo');
        $m = $this->fixture->createPlayer('monarche');
        $this->fixture->makeMonarch($k, $m);
        $this->monarchSeat($body, 'Echo Monarch', $k, null, ['public_office' => 1]);

        $h = $this->seatsByTitle($this->roster())['Echo Monarch']['holders'][0];
        $this->assertSame('T3ORG monarche', $h['primary']);
        $this->assertSame('Givenmonarche Surmonarche', $h['secondary'], 'public_office: unset resolves to shared');

        $this->assertTrue($this->store->_SetConsent($m, 0, null));
        $h = $this->seatsByTitle($this->roster())['Echo Monarch']['holders'][0];
        $this->assertSame('', $h['secondary'], 'explicit no always wins');
    }

    /* -------------------------------------------------------- options / shape */

    public function testShapeOrderingFiltersAndEmptyBodies(): void
    {
        $board = $this->makeBody('board', 'Board of Directors', 1);
        $team = $this->makeBody('team', 'Team', 2);
        $empty = $this->makeBody('empty', 'Empty Body', 3);
        $this->makeSeat($empty, 'Nobody Here');

        $zeta = $this->makeSeat($board, 'Zeta', null, ['sort' => 1]);
        $alpha = $this->makeSeat($board, 'Alpha', null, ['sort' => 1]);
        $first = $this->makeSeat($board, 'Zzz First', null, ['sort' => 0]);
        $lead = $this->makeSeat($team, 'Lead');

        $p1 = $this->fixture->createPlayer('bbb');
        $p2 = $this->fixture->createPlayer('aaa');
        $p3 = $this->fixture->createPlayer('ccc');
        $this->hold($zeta, $p1, [], '2021-01-01');
        $this->hold($zeta, $p2, [], '2021-01-01');
        $this->hold($zeta, $p3, [], '2019-01-01');
        $this->hold($alpha, $p1);
        $this->hold($first, $p2);
        $this->hold($lead, $p3);

        $roster = $this->roster(['junk' => 'ignored']);
        $this->assertSame(['body', 'seats'], array_keys($roster[0]));
        $this->assertSame(['name', 'slug'], array_keys($roster[0]['body']));
        $this->assertSame(['seat_id', 'title', 'contact', 'vacant', 'has_children', 'holders'], array_keys($roster[0]['seats'][0]));
        $this->assertSame(['board', 'team'], array_column(array_column($roster, 'body'), 'slug'), 'empty body omitted');
        $this->assertSame(['Zzz First', 'Alpha', 'Zeta'], array_column($roster[0]['seats'], 'title'), 'sort then title');
        $this->assertSame(
            ['T3ORG ccc', 'T3ORG aaa', 'T3ORG bbb'],
            array_column($roster[0]['seats'][2]['holders'], 'primary'),
            'start_date then persona'
        );

        $onlyTeam = $this->roster(['body_slugs' => [' TEAM ']]);
        $this->assertSame(['team'], array_column(array_column($onlyTeam, 'body'), 'slug'));
        $this->assertSame([], $this->roster(['body_slugs' => ['no-such-body']]));
        $this->assertSame(
            ['board', 'team', 'empty'],
            array_column(array_column($this->roster(['show_vacant' => 1]), 'body'), 'slug')
        );
    }

    public function testEndedAndFutureEndedHolders(): void
    {
        $body = $this->makeBody('terms', 'Terms');
        $seat = $this->makeSeat($body, 'Chair');
        $old = $this->fixture->createPlayer('oldchair');
        $cur = $this->fixture->createPlayer('curchair');
        $this->hold($seat, $old, ['end_date' => '2021-01-01'], '2020-01-01');
        $this->hold($seat, $cur, ['end_date' => date('Y-m-d', strtotime('+30 days'))], '2021-01-02');

        $holders = $this->seatsByTitle($this->roster())['Chair']['holders'];
        $this->assertSame(['T3ORG curchair'], array_column($holders, 'primary'));
        $this->assertStringNotContainsString('T3ORG oldchair', $this->dump($this->roster()));
    }

    public function testFutureStartHolderIsNotPublicYetAndTodayIs(): void
    {
        $body = $this->makeBody('sched', 'Scheduled');
        $seat = $this->makeSeat($body, 'Herald');
        $soon = $this->makeSeat($body, 'Soon Seat');
        $future = $this->fixture->createPlayer('futureherald');
        $today = $this->fixture->createPlayer('todayherald');
        $this->hold($seat, $future, [], date('Y-m-d', strtotime('+1 day')));
        $this->hold($soon, $future, [], date('Y-m-d', strtotime('+30 days')));
        $this->hold($seat, $today, [], OrgStore::Today());

        $seats = $this->seatsByTitle($this->roster());
        $this->assertSame(['T3ORG todayherald'], array_column($seats['Herald']['holders'], 'primary'), 'start today is current');
        $this->assertArrayNotHasKey('Soon Seat', $seats, 'only a scheduled holder: vacant, hidden');

        $dump = $this->dump($this->roster(['show_vacant' => true])) . $this->dump($this->chart(['show_vacant' => true]));
        $this->assertStringNotContainsString('T3ORG futureherald', $dump);
        $this->assertStringNotContainsString('Player/profile/' . $future . '"', $dump);
        $this->assertSame([], $this->public->SeatsForPlayer($future));
        $this->assertSame([['body' => 'Scheduled', 'title' => 'Herald']], $this->public->SeatsForPlayer($today));
    }

    public function testPublicOfficeDoesNotTurnOnPersonalEmail(): void
    {
        $body = $this->makeBody('board', 'Board of Directors');
        $seat = $this->makeSeat($body, 'Director', null, ['public_office' => 1]);
        $p = $this->fixture->createPlayer('director');   // email consent left unset
        $this->hold($seat, $p, ['contact_mode' => 'personal']);

        $roster = $this->roster();
        $h = $this->seatsByTitle($roster)['Director']['holders'][0];
        $this->assertSame('Givendirector Surdirector', $h['secondary'], 'public_office shares the name');
        $this->assertSame('', $h['contact'], 'but never the personal address');

        $email = $this->fixture->playerEmail($p);
        $dump = $this->dump($roster) . $this->dump($this->chart()) . $this->dump($this->public->SeatsForPlayer($p));
        $this->assertStringNotContainsString($email, $dump);
        $this->assertStringNotContainsString(OrgDisclosure::EncodeEmail($email), $dump);
        $this->assertStringNotContainsString('@', $dump);
    }

    public function testPhotoUrlsAreRestrictedToSafeForms(): void
    {
        $body = $this->makeBody('photos', 'Photos');
        $cases = [
            '/media/a.png' => '/media/a.png',
            'media/b.png' => 'media/b.png',
            'https://cdn.example.test/c.png' => 'https://cdn.example.test/c.png',
            'HTTP://cdn.example.test/d.png' => 'HTTP://cdn.example.test/d.png',
            '//evil.example/x.png' => '',
            '/\\evil.example/x.png' => '',
            '\\\\evil.example\\x.png' => '',
            "java\tscript:alert(1)" => '',
            "/media/a.png\nX" => '',
            "/media/\x00a.png" => '',
            "/media/\x7Fa.png" => '',
            'javascript:alert(1)' => '',
            'data:image/png;base64,AAAA' => '',
            'JaVaScRiPt:alert(1)' => '',
        ];
        $i = 0;
        $expect = [];
        foreach ($cases as $url => $want) {
            $seat = $this->makeSeat($body, sprintf('Photo %02d', $i));
            $pid = $this->fixture->createPlayer('photo' . $i);
            $this->hold($seat, $pid);
            // Raw write: the store trims, and control characters must reach the projection intact.
            $this->fixture->pdo()->prepare(
                'UPDATE ' . DB_PREFIX . 'org_holder SET photo_url = ? WHERE seat_id = ?'
            )->execute([$url, $seat]);
            $expect[sprintf('Photo %02d', $i)] = [$url, $want];
            $i++;
        }

        $seats = $this->seatsByTitle($this->roster());
        foreach ($expect as $title => [$url, $want]) {
            $this->assertSame($want, $seats[$title]['holders'][0]['photo'], 'photo ' . json_encode($url));
        }
    }

    /* ------------------------------------------------------------------ chart */

    public function testChartIsAPrunedForestOfPublicNodes(): void
    {
        $board = $this->makeBody('board', 'Board of Directors');
        $staff = $this->makeBody('staff', 'Staff');
        $root = $this->makeSeat($board, 'Board');                       // vacant, has children
        $ed = $this->makeSeat($staff, 'Executive Director', $root);
        $this->makeSeat($staff, 'Empty Leaf', $ed);                      // vacant leaf
        $other = $this->makeSeat($staff, 'Other Root');                  // vacant root leaf

        $p = $this->fixture->createPlayer('edholder');
        $this->assertTrue($this->store->_SetConsent($p, 1, 1));
        $this->hold($ed, $p, ['contact_mode' => 'personal', 'bio' => 'Bio text', 'photo_url' => '/x.png']);

        $chart = $this->chart();
        $this->assertCount(1, $chart, 'vacant root leaf pruned');
        $node = $chart[0];
        $this->assertSame(['seat_id', 'title', 'body', 'contact', 'holders', 'children'], array_keys($node));
        $this->assertSame('Board', $node['title']);
        $this->assertSame('Board of Directors', $node['body']);
        $this->assertSame([], $node['holders']);
        $this->assertCount(1, $node['children']);
        $edNode = $node['children'][0];
        $this->assertSame('Executive Director', $edNode['title']);
        $this->assertSame('Staff', $edNode['body']);
        $this->assertCount(1, $edNode['holders']);
        $this->assertSame(self::HOLDER_KEYS, array_keys($edNode['holders'][0]), 'the roster holder shape, for the contact card');
        $this->assertSame('T3ORG edholder', $edNode['holders'][0]['primary']);
        $this->assertSame('Givenedholder Suredholder', $edNode['holders'][0]['secondary']);
        $this->assertSame('Bio text', $edNode['holders'][0]['bio']);
        $this->assertSame('Player/profile/' . $p, $edNode['holders'][0]['profile_url']);
        $this->assertSame('', $edNode['holders'][0]['contact'], 'no contact without show_contact');
        $this->assertSame('', $edNode['contact']);
        $this->assertSame([], $edNode['children'], 'vacant leaf pruned');

        $full = $this->chart(['show_vacant' => true]);
        $this->assertCount(2, $full);
        $this->assertSame(['Board', 'Other Root'], array_column($full, 'title'));
        $this->assertSame('Empty Leaf', $full[0]['children'][0]['children'][0]['title']);

        $dump = $this->dump($full);
        $this->assertStringNotContainsString($this->fixture->playerEmail($p), $dump);
        $this->assertStringNotContainsString(OrgDisclosure::EncodeEmail($this->fixture->playerEmail($p)), $dump, 'no contact without show_contact');

        $withContact = $this->chart(['show_contact' => true]);
        $edWith = $withContact[0]['children'][0];
        $this->assertSame(OrgDisclosure::EncodeEmail($this->fixture->playerEmail($p)), $edWith['holders'][0]['contact'], 'opted-in personal address, encoded');
        $this->assertStringNotContainsString($this->fixture->playerEmail($p), $this->dump($withContact), 'never the raw address');

        // Seat role mailbox on the node, only with show_contact.
        $this->store->_UpdateSeat($ed, ['contact_email' => 'ed@example.test']);
        $this->assertSame('', $this->chart()[0]['children'][0]['contact']);
        $this->assertSame(OrgDisclosure::EncodeEmail('ed@example.test'), $this->chart(['show_contact' => true])[0]['children'][0]['contact']);

        // body_slugs filter: a parent outside the filter leaves its child a root.
        $staffOnly = $this->chart(['body_slugs' => ['staff']]);
        $this->assertSame(['Executive Director'], array_column($staffOnly, 'title'));
    }

    public function testRosterFlagsSeatsThatHeadOtherSeats(): void
    {
        $board = $this->makeBody('board', 'Board of Directors');
        $staff = $this->makeBody('staff', 'Staff');
        $group = $this->makeSeat($board, 'Board');
        $this->makeSeat($board, 'Member', $group);
        $ed = $this->makeSeat($staff, 'Executive Director', $group);
        $this->makeSeat($staff, 'Assistant', $ed);

        $seats = $this->seatsByTitle($this->roster(['show_vacant' => true]));
        $this->assertTrue($seats['Board']['has_children']);
        $this->assertFalse($seats['Member']['has_children']);
        $this->assertTrue($seats['Executive Director']['has_children']);
        $this->assertFalse($seats['Assistant']['has_children']);

        // Children in a body the filter leaves out still make a seat a group.
        $only = $this->seatsByTitle($this->roster(['show_vacant' => true, 'body_slugs' => ['board']]));
        $this->assertTrue($only['Board']['has_children']);
    }

    /* ------------------------------------------------------- profile pill */

    public function testSeatsForPlayerListsManualCurrentSeatsOnly(): void
    {
        $board = $this->makeBody('board', 'Board of Directors', 1);
        $team = $this->makeBody('team', 'Team', 2);
        $treasurer = $this->makeSeat($board, 'Treasurer');
        $member = $this->makeSeat($team, 'Volunteer');
        $past = $this->makeSeat($board, 'Former Chair');

        $p = $this->fixture->createPlayer('pill');
        $this->fixture->updatePlayer($p, ['persona' => '']);   // no public name: still their own pill
        $this->hold($member, $p);
        $this->hold($treasurer, $p, ['contact_mode' => 'personal']);
        $this->hold($past, $p, ['end_date' => '2020-06-01'], '2020-01-01');

        $seats = $this->public->SeatsForPlayer($p);
        $this->assertSame([
            ['body' => 'Board of Directors', 'title' => 'Treasurer'],
            ['body' => 'Team', 'title' => 'Volunteer'],
        ], $seats);
        $this->assertSame([], $this->public->SeatsForPlayer(0));
        $this->assertSame([], $this->public->SeatsForPlayer(-5));
    }

    public function testSeatsForPlayerOmitsTheExecutiveDirectorStaffBodyName(): void
    {
        $staff = $this->makeBody('executive-director-staff', "Executive Director's Staff", 1);
        $board = $this->makeBody('board', 'Board of Directors', 2);
        $ad = $this->makeSeat($staff, 'Assistant Director - Outreach');
        $member = $this->makeSeat($board, 'Member At Large');

        $p = $this->fixture->createPlayer('pilltitle');
        $this->hold($ad, $p);
        $this->hold($member, $p);

        $this->assertSame([
            ['body' => '', 'title' => 'Assistant Director - Outreach'],
            ['body' => 'Board of Directors', 'title' => 'Member At Large'],
        ], $this->public->SeatsForPlayer($p));
    }

    /* ------------------------------------------------------- query bound */

    public function testQueryCountDoesNotGrowWithBodiesSeatsOrHolders(): void
    {
        $aicom = $this->makeBody('aicom', 'AICOM');
        $seats = [];
        $kingdoms = 0;
        // Grow every dimension a per-row query could hide behind: bodies,
        // manual seats (nested), derived seats, and holders.
        $grow = function (int $bodies, int $seatsPerBody, int $monarchSeats) use ($aicom, &$seats, &$kingdoms): void {
            for ($b = 0; $b < $bodies; $b++) {
                $tag = count($seats) . '-' . $b;
                $body = $this->makeBody('bulk-' . $tag, 'Bulk ' . $tag, count($seats) + $b);
                $parent = null;
                for ($s = 0; $s < $seatsPerBody; $s++) {
                    $parent = $this->makeSeat($body, 'Bulk ' . $tag . ' seat ' . $s, $parent);
                    $seats[] = $parent;
                }
            }
            for ($i = 0; $i < $monarchSeats; $i++) {
                $k = $this->fixture->createKingdom('Bulk' . $kingdoms);
                $m = $this->fixture->createPlayer('bulkmonarch' . $kingdoms);
                $this->fixture->makeMonarch($k, $m);
                $this->monarchSeat($aicom, 'Bulk Monarch ' . $kingdoms, $k);
                $kingdoms++;
            }
        };
        $add = function (int $n) use (&$seats): void {
            for ($i = 0; $i < $n; $i++) {
                $pid = $this->fixture->createPlayer('bulk' . $i . '_' . bin2hex(random_bytes(2)));
                if ($i % 2 === 0) {
                    $this->assertTrue($this->store->_SetConsent($pid, 1, 1));
                }
                $this->hold($seats[$i % count($seats)], $pid, ['contact_mode' => 'personal']);
            }
        };
        $countHolders = function (array $roster): int {
            $n = 0;
            foreach ($roster as $g) {
                foreach ($g['seats'] as $s) {
                    $n += count($s['holders']);
                }
            }

            return $n;
        };

        $measure = function (callable $fn): int {
            $before = $this->store->questions();
            $fn();
            // The second questions() call is itself one statement.
            return $this->store->questions() - $before - 1;
        };

        $grow(1, 2, 1);
        $add(3);
        $rosterSmall = $measure(fn () => $this->roster());
        $chartSmall = $measure(fn () => $this->chart());
        $small = $this->roster();
        $this->assertCount(2, $small, 'AICOM + 1 bulk body');
        $this->assertSame(4, $countHolders($small), '3 holders + 1 monarch');

        $grow(5, 4, 4);
        $add(40);
        $rosterBig = $measure(fn () => $this->roster());
        $chartBig = $measure(fn () => $this->chart());
        $big = $this->roster();
        $this->assertCount(7, $big, 'AICOM + 6 bulk bodies');
        $this->assertSame(48, $countHolders($big), '43 holders + 5 monarchs');

        $this->assertGreaterThan(0, $rosterSmall);
        $this->assertSame($rosterSmall, $rosterBig, 'Roster statement count is independent of bodies/seats/holders');
        $this->assertSame($chartSmall, $chartBig, 'Chart statement count is independent of bodies/seats/holders');
        $this->assertLessThanOrEqual(5, $rosterBig, 'bodies, seats, holders, monarchs, consent');

        $p = $this->fixture->createPlayer('bulkpill');
        foreach ($seats as $s) {
            $this->hold($s, $p);
        }
        $this->assertLessThanOrEqual(1, $measure(fn () => $this->public->SeatsForPlayer($p)));
    }

    /* ------------------------------------------------------- exposure surface */

    public function testPublicSurfaceIsOnlyTheProjection(): void
    {
        $methods = [];
        foreach ((new ReflectionClass(OrgPublic::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() === OrgPublic::class) {
                $methods[] = $m->getName();
            }
        }
        sort($methods);
        $this->assertSame(['Bodies', 'Chart', 'Roster', 'SeatsForPlayer', '__construct'], $methods);
        $this->assertFalse(is_subclass_of(OrgPublic::class, 'Ork3'), 'no inherited public DB surface');
    }
}
