<?php

declare(strict_types=1);

/**
 * CL-P3B item 3: GET /v2/reports/rosters/authorizations reads the bound `ApiDataGrants::roster_authorizations` instead of
 * `Report::GetAuthorizations` (which concatenated the id through the no-op escape). Parity: on fixture data covering
 * every case the legacy query distinguishes, the new rows equal the legacy rows as the old handler mapped them, for each
 * scope type and for a viewer with and without edit authority over the org. The legacy order is `<scope name>, o.role`
 * with no tie-break, so rows are compared as a multiset and the office order separately.
 */
final class RosterAuthorizationsParityTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['reports:read']];

    private ApiFactsFixture $fx;
    private string $t;
    private int $kingdom;
    private int $park;
    private int $event;
    private int $unit;
    /** @var array<string,int> */
    private array $p = [];
    /** @var array<string,int> */
    private array $g = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $t = $this->t = strtoupper(bin2hex(random_bytes(3)));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "PK$t", 'abbreviation' => 'PK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "PKpark$t", 'abbreviation' => 'PP', 'active' => 'Active']);
        $this->event = $this->fx->insert('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => 0, 'unit_id' => 0, 'name' => "PKevent$t"]);
        $this->unit = $this->fx->insert('unit', ['name' => "PKunit$t", 'type' => 'Household', 'active' => 'Active', 'description' => '', 'history' => '', 'url' => '', 'has_heraldry' => 0]);

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'is_legend' => 0, 'penalty_box' => 0, 'suspended_at' => null];
        foreach (['plain' => 0, 'quiet' => 1, 'monarch' => 0, 'multi' => 0, 'kmulti' => 0, 'scoped' => 0, 'unitmgr' => 0, 'eventmgr' => 0] as $key => $restricted) {
            $this->p[$key] = $this->fx->player(['persona' => "PA$t $key", 'restricted' => $restricted] + $home);
            $this->fx->updatePlayer($this->p[$key], ['given_name' => "Given$key$t", 'surname' => "Sur$key$t", 'username' => "pa$key$t"]);
        }
        $this->p['viewer'] = $this->fx->player(['persona' => "PV$t viewer", 'kingdom_id' => 0, 'park_id' => 0, 'restricted' => 0]);
        $this->p['noauth'] = $this->fx->player(['persona' => "PV$t noauth", 'kingdom_id' => 0, 'park_id' => 0, 'restricted' => 0]);
        $grant = fn (int $pl, array $scope, string $role) => $this->fx->insert('authorization', $scope + ['mundane_id' => $pl, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $this->fx->insert('authorization', ['mundane_id' => $this->p['viewer'], 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'admin']);

        $this->g['plain'] = $grant($this->p['plain'], ['park_id' => $this->park], 'create');
        $this->g['quiet'] = $grant($this->p['quiet'], ['park_id' => $this->park], 'edit');            // restricted: names blank
        $this->g['monarch'] = $grant($this->p['monarch'], ['park_id' => $this->park], 'create');      // backs two offices: two rows
        $this->g['multi'] = $grant($this->p['multi'], ['park_id' => $this->park, 'event_id' => $this->event], 'edit'); // park AND event
        $this->g['kmulti'] = $grant($this->p['kmulti'], ['kingdom_id' => $this->kingdom, 'park_id' => $this->park], 'edit'); // kingdom AND park
        $this->g['scoped'] = $grant($this->p['scoped'], ['park_id' => $this->park], 'admin');         // a legacy scoped admin row
        $this->g['holderless'] = $grant(0, ['park_id' => $this->park], 'edit');                         // no holder: left out
        $this->g['unit'] = $grant($this->p['unitmgr'], ['unit_id' => $this->unit], 'create');
        $this->g['event'] = $grant($this->p['eventmgr'], ['event_id' => $this->event], 'create');
        $office = fn (int $pl, int $pid, string $role, int $auth) => $this->fx->insert('officer', ['kingdom_id' => $this->kingdom, 'park_id' => $pid, 'mundane_id' => $pl, 'role' => $role, 'system' => 0, 'authorization_id' => $auth]);
        $office($this->p['monarch'], $this->park, 'Monarch', $this->g['monarch']);
        $office($this->p['monarch'], $this->park, 'Regent', $this->g['monarch']);
        $office($this->p['kmulti'], 0, 'Prime Minister', $this->g['kmulti']);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    /** The legacy source as the old handler mapped it (RostersReportsResource before CL-P3B). @return list<array<string,mixed>> */
    private function legacy(string $type, int $id, int $viewer): array
    {
        $authType = ['park' => AUTH_PARK, 'kingdom' => AUTH_KINGDOM, 'event' => AUTH_EVENT, 'unit' => AUTH_UNIT][$type];
        $out = (new Report())->GetAuthorizations(['Type' => $authType, 'Id' => $id, 'Officers' => 'Both', 'Token' => $this->sessions->seedSession($viewer)]);
        $items = [];
        foreach ((array) ($out['Authorizations'] ?? []) as $a) {
            $playerId = (int) ($a['MundaneId'] ?? 0);
            $role = (string) ($a['Role'] ?? '');
            if ($playerId <= 0 || !in_array($role, ['edit', 'create', 'admin'], true)) {
                continue;
            }
            $items[] = [
                'authorization_id' => (int) $a['AuthorizationId'], 'player_id' => $playerId, 'role' => $role,
                'persona' => (string) ($a['Persona'] ?? ''), 'officer_role' => $a['OfficerRole'] ?? null,
                'given_name' => (string) ($a['GivenName'] ?? ''), 'surname' => (string) ($a['Surname'] ?? ''),
            ];
        }
        return $items;
    }

    private static function sorted(array $rows): array
    {
        usort($rows, fn (array $a, array $b): int => [$a['authorization_id'], (string) $a['officer_role']] <=> [$b['authorization_id'], (string) $b['officer_role']]);
        return $rows;
    }

    public static function scopes(): array
    {
        return [['park'], ['kingdom'], ['event'], ['unit']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scopes')]
    public function testTheBoundQueryMatchesTheLegacyReport(string $type): void
    {
        $id = ['park' => $this->park, 'kingdom' => $this->kingdom, 'event' => $this->event, 'unit' => $this->unit][$type];
        foreach (['viewer', 'noauth'] as $who) {
            $old = $this->legacy($type, $id, $this->p[$who]);
            $new = (new ApiDataGrants())->roster_authorizations($type, $id, $this->p[$who]);
            $this->assertNotSame([], $old, "$type has fixture rows");
            $this->assertSame(self::sorted($old), self::sorted($new), "$type as $who: the same rows");
            $this->assertSame(array_column($old, 'officer_role'), array_column($new, 'officer_role'), "$type as $who: the same office order");
        }
    }

    public function testTheReportKeepsItsOwnSemantics(): void
    {
        $park = (new ApiDataGrants())->roster_authorizations('park', $this->park, $this->p['viewer']);
        $ids = array_column($park, 'authorization_id');
        $this->assertSame(2, count(array_keys($ids, $this->g['monarch'])), 'one row per office the grant backs');
        $this->assertContains($this->g['multi'], $ids, 'a park-plus-event row is in the park report');
        $this->assertContains($this->g['multi'], array_column((new ApiDataGrants())->roster_authorizations('event', $this->event, $this->p['viewer']), 'authorization_id'), '... and in the event report');
        $this->assertContains($this->g['kmulti'], $ids);
        $this->assertContains($this->g['kmulti'], array_column((new ApiDataGrants())->roster_authorizations('kingdom', $this->kingdom, $this->p['viewer']), 'authorization_id'));
        $this->assertNotContains($this->g['holderless'], $ids);
        $byId = array_column($park, null, 'authorization_id');
        $this->assertSame(["Givenplain{$this->t}", "Surplain{$this->t}"], [$byId[$this->g['plain']]['given_name'], $byId[$this->g['plain']]['surname']]);
        $this->assertSame(['', ''], [$byId[$this->g['quiet']]['given_name'], $byId[$this->g['quiet']]['surname']], 'a restricted holder never shows a name');
        $blind = array_column((new ApiDataGrants())->roster_authorizations('park', $this->park, $this->p['noauth']), null, 'authorization_id');
        $this->assertSame('', $blind[$this->g['plain']]['given_name'], 'a viewer without edit over the org sees no names');
    }

    public function testTheRouteAnswersFromTheBoundQuery(): void
    {
        $r = $this->call('GET', '/v2/reports/rosters/authorizations', ['key' => self::KEY, 'actor' => $this->p['viewer'], 'query' => ['scope_type' => 'park', 'scope_id' => $this->park]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'RosterAuthorization');
        $data = $this->json($r)['data'];
        $expected = array_map(fn (array $a): array => [
            'authorization_id' => $a['authorization_id'], 'role' => $a['role'], 'player_id' => $a['player_id'], 'persona' => $a['persona'],
            'officer_role' => \Ork\Api\V2\Support\OfficerRoles::map($a['officer_role']),
            'given_name' => $a['given_name'] === '' ? null : $a['given_name'], 'surname' => $a['surname'] === '' ? null : $a['surname'],
        ], $this->legacy('park', $this->park, $this->p['viewer']));
        $this->assertSame(self::sorted($expected), self::sorted($data));
        $this->assertSame(count($expected), $this->json($r)['meta']['count']);
        $this->assertStringNotContainsString('"username"', (string) $r->body);
        $this->assertStringNotContainsString("paplain{$this->t}", (string) $r->body, 'no username value either');
    }
}
