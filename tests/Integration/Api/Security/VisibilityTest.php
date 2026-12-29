<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/SurveysReadFixture.php';
require_once dirname(__DIR__, 3) . '/Support/VisibilityCanaryFixture.php';

use Ork\Api\Kernel\Response;
use Ork\Api\RateLimit\ArrayStore;

/**
 * The visibility suite. Where F-28 tests prove one route at a time, this sweeps the whole compiled API.
 *
 *   1. Static, over every compiled schema (generated/schemas.v2.php): each response property names a known tier or
 *      registered rule, and no property named like a personal field is declared less strictly than its floor. A new
 *      schema is covered the day it is compiled.
 *   2. Dynamic, over every GET route the fixture can fill: each route is called as anonymous key, stranger, self,
 *      home officer, foreign officer and admin (per persona on player routes), and the body is searched for canary
 *      strings planted in the fixture. A canary may appear only where the tier table says; credentials, hashes,
 *      session tokens and waiver URLs never appear at all. Person items must not carry a property the tier table
 *      does not grant that viewer (the property set is a subset of the prediction; GET /players/{id} is checked for
 *      equality).
 *   3. Restricted players are never hidden, and survey respondent identity follows stored consent.
 *
 * The tier table below is written independently of the Presenter and RuleRegistry: it must be re-derived from
 * J-5 (docs/api-v2/plan/02-phase-2-read-fanout.md section 1.2a), not copied from the code.
 */
final class VisibilityTest extends ApiTestCase
{
    private const TIERS = ['anon', 'stranger', 'self', 'home', 'foreign', 'admin'];

    /** Visibility values a response property may declare: tier names and the registered named rules. */
    private const KNOWN_VISIBILITY = ['public', 'authenticated', 'self', 'officer', 'admin', 'player.given_name', 'player.surname', 'player.email', 'player.self_or_officer'];

    /**
     * Property-name floors (J-5 and catalog): the visibilities such a property may declare in a response schema.
     * Anything else is a leak waiting for a viewer. A property that really is public elsewhere must be listed in
     * FLOOR_EXCEPTIONS with its reason.
     */
    private const FLOOR = [
        'given_name' => ['player.given_name', 'officer', 'self', 'admin', 'player.self_or_officer'],
        'surname' => ['player.surname', 'officer', 'self', 'admin', 'player.self_or_officer'],
        'email' => ['player.email', 'officer', 'self', 'admin', 'player.self_or_officer'],
        'other_name' => ['player.self_or_officer', 'officer', 'self', 'admin'],
        'waivered' => ['player.self_or_officer', 'officer', 'self', 'admin'],
        'restricted' => ['player.self_or_officer', 'officer', 'self', 'admin'],
        'suspended_at' => ['player.self_or_officer', 'officer', 'self', 'admin'],
        'suspension_reason' => ['player.self_or_officer', 'officer', 'self', 'admin'],
        'username' => ['officer', 'self', 'admin'],
        'password' => ['admin'],
        'password_salt' => [],
        'xtoken' => [],
        'waiver_url' => [],
        'waiver_ext' => [],
        'dues_until' => ['player.self_or_officer', 'officer', 'self', 'admin'],
        'dues_for_life' => ['player.self_or_officer', 'officer', 'self', 'admin'],
    ];

    /** "Schema.path" => reason, for properties whose name matches a floor but that are a different thing. */
    private const FLOOR_EXCEPTIONS = [
        'SelfRegistration.username' => 'the keyless registration body field echoes the NEW account\'s username, chosen by the registrant themselves; it is a request-side field, not a person-level disclosure of another player',
        'EventRsvp.waivered' => 'the RSVP list route is gated to event staff with the attendance capability (catalog section 7), who check waivers at the gate; the property is looser than the player rule but unreachable to anyone else',
    ];

    private VisibilityCanaryFixture $vf;
    /** @var array<int,string> actor id => bearer token */
    private array $bearer = [];
    /** @var array<string,array{key:string,row:array}> */
    private array $keyCache = [];
    /** @var list<string> every secret that must never appear: tokens, digests, keys */
    private array $secrets = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->vf = new VisibilityCanaryFixture($this->pdo);
        $this->vf->build();
    }

    protected function tearDown(): void
    {
        if (isset($this->vf)) {
            $this->vf->cleanup();
            unset($this->vf);
        }
        parent::tearDown();
    }

    // ---- shared plumbing ------------------------------------------------------------------------------------

    private static function schemas(): array
    {
        static $s = null;
        return $s ??= require dirname(__DIR__, 4) . '/orkservice/Api/generated/schemas.v2.php';
    }

    private static function routes(): array
    {
        static $r = null;
        return $r ??= require dirname(__DIR__, 4) . '/orkservice/Api/generated/routes.v2.php';
    }

    /** Every GET operation: [op id => [path template with {param} placeholders, op]]. */
    private static function getOps(): array
    {
        static $out = null;
        if ($out !== null) {
            return $out;
        }
        $routes = self::routes();
        $out = [];
        foreach ($routes['static'] as $key => $idx) {
            if (str_starts_with($key, 'GET ')) {
                foreach (RouteSampler::perType($routes['ops'][$idx]) as $op) {
                    $out[$op['id']] = [self::typed(substr($key, 4), $op), $op];
                }
            }
        }
        foreach ($routes['dynamic']['GET'] ?? [] as [$regex, $names, $idx]) {
            $path = substr($regex, 2, -3); // strip #^ and $#D
            $path = str_replace(['\\/', '\\-', '\\.'], ['/', '-', '.'], $path);
            $i = 0;
            $path = preg_replace_callback('/\((?:\\\\d\+|\[\^\/\]\+)\)/', function () use ($names, &$i) {
                return '{' . $names[$i++] . '}';
            }, $path);
            foreach (RouteSampler::perType($routes['ops'][$idx]) as $op) {
                $out[$op['id']] = [self::typed($path, $op), $op];
            }
        }
        ksort($out);
        return $out;
    }

    /** `/v2/officers/{org_type}/{org_id}` of a perType() entry as `/v2/officers/park/{park_id}`. */
    private static function typed(string $path, array $op): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+)\}/', static function (array $m) use ($op): string {
            $enum = $op['params']['properties'][$m[1]]['enum'] ?? [];
            return str_ends_with($m[1], '_type') && count($enum) === 1 ? $enum[0] : '{' . RouteSampler::idName($op, $m[1]) . '}';
        }, $path);
    }

    /** Fills a path template, or null when a parameter has no fixture value. */
    private function fill(string $template, array $params): ?string
    {
        $ok = true;
        $path = preg_replace_callback('/\{([a-z_]+)\}/', function (array $m) use ($params, &$ok) {
            if (!array_key_exists($m[1], $params)) {
                $ok = false;
                return '';
            }
            return rawurlencode((string) $params[$m[1]]);
        }, $template);
        return $ok ? $path : null;
    }

    private function sweepParams(): array
    {
        return $this->vf->ids + ['week_start' => '2026-11-30', 'date' => '2026-12-01', 'type' => 'reeve'];
    }

    /** Operations whose query has a one-of rule or a minimum the schema's `required` list does not name. */
    private function queryHints(): array
    {
        return [
            'getReportsParkAttendance' => ['park_id' => $this->vf->p1],
            'listPlayers' => ['q' => 'Persona'],
            'listRecommendations' => ['park_id' => $this->vf->p1],
            'listReportsActivePlayers' => ['park_id' => $this->vf->p1],
            'listEventsNearby' => ['lat' => '30.27', 'lng' => '-97.74'],
        ];
    }

    /** Best-effort values for required query parameters. */
    private function requiredQuery(array $op): array
    {
        $q = $this->queryHints()[$op['id']] ?? [];
        foreach ($op['query']['required'] ?? [] as $name) {
            $def = $op['query']['properties'][$name] ?? [];
            if (isset($q[$name])) {
                continue;
            }
            $q[$name] = match (true) {
                $name === 'scope_type' => 'park',
                $name === 'scope_id' => $this->vf->p1,
                isset($def['enum']) => $def['enum'][0],
                ($def['format'] ?? '') === 'date' => $name === 'to' ? '2026-12-01' : '2026-01-01',
                ($def['type'] ?? '') === 'integer' => 1,
                default => 'a',
            };
        }
        return $q;
    }

    /** The viewer's actor id for a tier; $self is the persona's own id. */
    private function actorFor(string $tier, int $self): ?int
    {
        return match ($tier) {
            'anon' => null,
            'stranger' => $this->vf->stranger,
            'self' => $self,
            'home' => $this->vf->home,
            'foreign' => $this->vf->foreign,
            'admin' => $this->vf->admin,
        };
    }

    /** One request as a tier; returns [Response, body string]. */
    private function probe(string $path, array $op, string $tier, int $selfId, array $query = []): array
    {
        $this->store = new ArrayStore(); // a sweep of thousands of calls must not trip per-key or per-IP limits
        $scope = (string) $op['scope'];
        $scopes = $scope === 'public' ? ['players:read'] : [$scope];
        if ($tier === 'admin') {
            $scopes[] = 'admin:read';
        }
        sort($scopes);
        $sig = implode(',', $scopes);
        $this->keyCache[$sig] ??= $this->seedKey(['key_type' => 'secret', 'scopes' => $scopes]);
        $key = $this->keyCache[$sig]['key'];
        $this->secrets[$key] = true;
        $headers = [];
        $actor = $this->actorFor($tier, $selfId);
        if ($actor !== null) {
            $tok = $this->bearer[$actor] ??= $this->sessions->seedSession($actor);
            $headers['authorization'] = 'Bearer ' . $tok;
            $this->secrets[$tok] = true;
            $this->secrets[SessionTokenDigest::digest_token($tok)] = true;
        }
        $r = $this->call('GET', $path, ['key' => $key, 'headers' => $headers, 'query' => $query]);
        return [$r, $this->bodyOf($r)];
    }

    private function bodyOf(Response $r): string
    {
        if ($r->emit !== null) {
            ob_start();
            ($r->emit)();
            return (string) ob_get_clean();
        }
        return (string) $r->body;
    }

    // ---- the tier table (independent of the Presenter) ------------------------------------------------------

    /** The tier set a viewer holds over a persona: J-5 on a player Subject. */
    private static function tierSet(string $tier, bool $isSelfOfPersona): array
    {
        return match (true) {
            $tier === 'anon' => ['public'],
            $tier === 'admin' => ['public', 'authenticated', 'self', 'officer', 'admin'],
            $tier === 'home' => ['public', 'authenticated', 'officer'],
            $tier === 'self' && $isSelfOfPersona => ['public', 'authenticated', 'self'],
            default => ['public', 'authenticated'], // stranger, foreign officer, a signed-in player viewing someone else
        };
    }

    /** Does a viewer holding $set see a property declared $vis of a persona? */
    private static function sees(string $vis, array $set, array $persona): bool
    {
        $in = static fn (string ...$t) => array_intersect($t, $set) !== [];
        $authed = in_array('authenticated', $set, true);
        $private = $in('self', 'officer', 'admin');
        return match ($vis) {
            'public' => true,
            'authenticated' => $authed,
            'self' => $in('self', 'admin'),
            'officer' => $in('officer', 'admin'),
            'admin' => $in('admin'),
            'player.self_or_officer' => $private,
            'player.given_name' => $private || ($authed && !$persona['restricted'] && in_array('given', $persona['opt'], true)),
            'player.surname' => $private || ($authed && !$persona['restricted'] && in_array('surname', $persona['opt'], true)),
            'player.email' => $private || ($authed && !$persona['restricted'] && in_array('email', $persona['opt'], true)),
            default => false,
        };
    }

    /** May this canary kind of $persona appear in a body seen by this viewer? */
    private function canaryAllowed(string $kind, array $persona, string $tier, ?int $actor): bool
    {
        $self = $actor !== null && $actor === $persona['id'];
        $home = $tier === 'home';
        $admin = $tier === 'admin';
        $authed = $tier !== 'anon';
        return match ($kind) {
            'salt', 'token', 'xtoken' => false,
            'username' => $home || $admin,
            'other', 'suspension' => $self || $home || $admin,
            'note', 'attnote', 'reason' => $home || $admin,
            'given', 'surname' => $self || $home || $admin || ($authed && !$persona['restricted'] && in_array($kind, $persona['opt'], true)),
            'email' => $self || $home || $admin || ($authed && !$persona['restricted'] && in_array('email', $persona['opt'], true)),
            default => false,
        };
    }

    // ---- 1. static ------------------------------------------------------------------------------------------

    /** Every response property of every compiled schema (input schemas carry no visibility and are skipped). */
    private static function responseProperties(): array
    {
        $out = [];
        $walk = function (array $node, string $path, string $schema) use (&$walk, &$out): void {
            foreach ($node['properties'] ?? [] as $name => $def) {
                $out[] = [$schema, $path . $name, $name, $def['visibility'] ?? null, $def];
                $walk($def, $path . $name . '.', $schema);
            }
            if (isset($node['items']) && is_array($node['items'])) {
                $walk($node['items'], $path . '[].', $schema);
            }
        };
        foreach (self::schemas() as $name => $schema) {
            if (!str_ends_with((string) $name, 'Input') && !str_ends_with((string) $name, 'Request')) {
                $walk($schema, '', (string) $name);
            }
        }
        return $out;
    }

    public function testEveryDeclaredVisibilityIsAKnownTierOrRule(): void
    {
        $bad = [];
        $seen = 0;
        foreach (self::responseProperties() as [$schema, $path, , $vis, $def]) {
            if ($vis === null) {
                continue; // an input property (no visibility) or a container the Presenter walks through
            }
            $seen++;
            if (!in_array($vis, self::KNOWN_VISIBILITY, true)) {
                $bad[] = "$schema.$path = " . json_encode($vis);
            }
        }
        $this->assertGreaterThan(1000, $seen, 'the schema walk found no properties: the compiled file changed shape');
        $this->assertSame([], $bad, 'unknown visibility values (the Presenter fails closed on them, so the data silently vanishes)');
    }

    public function testNoPersonalPropertyIsDeclaredLessStrictlyThanItsFloor(): void
    {
        $bad = [];
        foreach (self::responseProperties() as [$schema, $path, $name, $vis, ]) {
            if ($vis === null || !isset(self::FLOOR[$name])) {
                continue;
            }
            if (isset(self::FLOOR_EXCEPTIONS["$schema.$path"])) {
                continue;
            }
            if (!in_array($vis, self::FLOOR[$name], true)) {
                $bad[] = "$schema.$path declares '$vis'; floor is [" . implode(', ', self::FLOOR[$name]) . ']';
            }
        }
        $this->assertSame([], $bad);
    }

    public function testNoResponseSchemaCarriesACredentialOrWaiverProperty(): void
    {
        // Names that mean a secret or a waiver image. Output schemas only: Session.token (the sign-in response, issued once to
        // its owner) is the single allowed output of a credential and is listed so a second one fails the build.
        $allowed = ['Session.token' => 'POST /sessions answers the token it just minted, to its owner', 'AttendanceLink.link_token' => 'the sign-in link token an officer shares', 'SelfRegistrationLink.link_token' => 'the QR-code capability, returned only by POST /parks/{id}/self-registration-links to an officer with create authority over that park (there is no list route)'];
        $bad = [];
        foreach (self::responseProperties() as [$schema, $path, $name, $vis, ]) {
            if ($vis === null) {
                continue;
            }
            if (preg_match('/(^|_)(password|salt|xtoken|secret|digest|hash)(_|$)|^token$|waiver_(url|path|file|image|ext)|_token$/i', $name) === 1 && !isset($allowed["$schema.$path"])) {
                $bad[] = "$schema.$path ($vis)";
            }
        }
        $this->assertSame([], $bad);
    }

    // ---- 2. dynamic sweep ------------------------------------------------------------------------------------

    /**
     * @return array{leaks:list<string>,ok200:array<string,true>,tried:int,unresolved:list<string>}
     */
    private function sweep(): array
    {
        $leaks = [];
        $ok200 = [];
        $unresolved = [];
        $tried = 0;
        $params = $this->sweepParams();
        foreach (self::getOps() as $id => [$template, $op]) {
            if (str_contains($template, '{survey_id}') || str_contains($template, '{slug}')) {
                continue; // surveys have their own test (consent-based identity)
            }
            $usesPlayer = str_contains($template, '{player_id}');
            $personas = $usesPlayer ? array_values($this->vf->personas) : [$this->vf->personas['closed']];
            foreach ($personas as $persona) {
                $path = $this->fill($template, ['player_id' => $persona['id']] + $params);
                if ($path === null) {
                    $unresolved[$id] = $template;
                    continue 2;
                }
                foreach (self::TIERS as $tier) {
                    if ($tier === 'self' && $persona['name'] === 'suspended') {
                        // a suspended account cannot sign in (403 account_restricted): its own view is not reachable
                        continue;
                    }
                    [$r, $body] = $this->probe($path, $op, $tier, $persona['id'], $this->requiredQuery($op));
                    $tried++;
                    $actor = $this->actorFor($tier, $persona['id']);
                    if ($r->status >= 500) {
                        $leaks[] = "$id [$tier, {$persona['name']}] answered {$r->status}";
                    }
                    if ($r->status === 200) {
                        $ok200[$id] = true;
                    }
                    foreach ($this->findLeaks($id, $body, $tier, $actor, $usesPlayer ? $persona['id'] : null) as $leak) {
                        $leaks[] = "$id [$tier, persona {$persona['name']}] $leak";
                    }
                    if ($r->status === 200) {
                        foreach ($this->keySetLeaks($op, $body, $tier, $actor) as $leak) {
                            $leaks[] = "$id [$tier, persona {$persona['name']}] $leak";
                        }
                    }
                }
            }
        }
        return ['leaks' => array_values(array_unique($leaks)), 'ok200' => $ok200, 'tried' => $tried, 'unresolved' => $unresolved];
    }

    /** @return list<string> */
    private function findLeaks(string $opId, string $body, string $tier, ?int $actor, ?int $pathPlayer): array
    {
        $leaks = [];
        foreach ($this->vf->personas as $persona) {
            foreach ($persona['canary'] as $kind => $value) {
                if ($kind === 'dues') {
                    $found = str_contains($body, (string) $value);
                    $allowed = $actor === $persona['id'] || in_array($tier, ['home', 'admin'], true);
                    if ($found && !$allowed) {
                        $leaks[] = "dues date canary of {$persona['name']} ($value)";
                    }
                    continue;
                }
                if (!str_contains($body, (string) $value)) {
                    continue;
                }
                if (!$this->canaryAllowed($kind, $persona, $tier, $actor)) {
                    $leaks[] = "canary '$kind' of persona {$persona['name']}";
                }
            }
        }
        foreach (array_keys($this->secrets) as $secret) {
            if ($secret !== '' && str_contains($body, (string) $secret)) {
                $leaks[] = 'a credential presented in the request (key, bearer token or its digest) is echoed in the body';
                break;
            }
        }
        if (preg_match('/waivers?[^"\s]{0,80}\.(jpe?g|png|gif|pdf|webp)/i', $body) === 1 || preg_match('/"waiver[a-z_]*_(url|path|file|image)"/i', $body) === 1) {
            $leaks[] = 'a waiver file URL or path';
        }
        // dietary flags: the signed-in player's own dietary route is the only place a person's flags appear
        if ($opId !== 'getOpenApiDocument' && preg_match('/"(diet_[a-z]+|restrict_[a-z]+|allergen_[a-z]+|no_restrictions)"\s*:/', $body) === 1) {
            // two routes carry per-person flags by design: the owner's own preferences, and the feast manager's occurrence summary
            // (event.cap(feast): the park officer and admin tiers stand in for the feast manager; anonymous rows are collapsed)
            $own = ($opId === 'getPlayerDietaryPreferences' && $tier === 'self' && $actor === $pathPlayer)
                || ($opId === 'listEventOccurrenceDietarySummary' && in_array($tier, ['home', 'admin'], true));
            if (!$own) {
                $leaks[] = 'dietary flag keys (diet_*, restrict_*, allergen_*) outside the owner\'s own dietary route';
            }
        }
        return $leaks;
    }

    /**
     * Person items (an object with a player_id of a fixture persona) in a 200 body must not carry a property the tier
     * table does not grant the viewer. Judged against the route's response schema: actual keys subset of predicted.
     *
     * @return list<string>
     */
    private function keySetLeaks(array $op, string $body, string $tier, ?int $actor): array
    {
        $schemaName = $op['response']['schema'] ?? null;
        $schema = $schemaName !== null ? (self::schemas()[$schemaName] ?? null) : null;
        $json = json_decode($body, true);
        if (!is_array($json) || !isset($json['data']) || $schema === null) {
            return [];
        }
        $items = ($op['response']['collection'] ?? false) ? ($json['data'] ?? []) : [$json['data']];
        $leaks = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['player_id']) || !is_int($item['player_id'])) {
                continue;
            }
            $persona = $this->vf->personaById($item['player_id']);
            if ($persona === null) {
                continue;
            }
            $set = self::tierSet($tier, $actor === $persona['id']);
            foreach (array_keys($item) as $key) {
                $def = $schema['properties'][$key] ?? null;
                if ($def === null) {
                    $leaks[] = "item property '$key' is not in schema $schemaName";
                } elseif (!self::sees((string) ($def['visibility'] ?? ''), $set, $persona)) {
                    $leaks[] = "property '$key' (" . ($def['visibility'] ?? '?') . ") present for persona {$persona['name']} but the tier table grants it only to a higher tier";
                }
            }
        }
        return $leaks;
    }

    public function testNoGetRouteLeaksACanaryAtAnyTier(): void
    {
        $s = $this->sweep();
        $this->assertSame([], $s['leaks'], count($s['leaks']) . " leak findings over {$s['tried']} calls");
        $this->assertGreaterThan(40, count($s['ok200']), 'the sweep reached too few routes with a 200: the fixture or the resolver regressed');
        $this->assertSame([], $this->personLevelRoutesNeverReached($s['ok200']), 'person-level GET routes the sweep never got a 200 from: seed the fixture for them or list them in NOT_SWEPT with a reason');
    }

    /** The detector must see what it is built to see: a planted leak is reported, an allowed appearance is not. */
    public function testTheDetectorCatchesAPlantedLeakAndAllowsTheTableCases(): void
    {
        $closed = $this->vf->personas['closed'];
        $open = $this->vf->personas['open'];
        $body = json_encode(['data' => ['surname' => $closed['canary']['surname'], 'given_name' => $open['canary']['given']]]);
        $this->assertNotSame([], $this->findLeaks('getPlayer', $body, 'anon', null, null), 'an anonymous viewer must not see any real name');
        $this->assertNotSame([], $this->findLeaks('getPlayer', $body, 'stranger', $this->vf->stranger, null), 'a stranger must not see the closed persona\'s surname');
        $this->assertSame([], $this->findLeaks('getPlayer', json_encode(['given_name' => $open['canary']['given']]), 'stranger', $this->vf->stranger, null), 'an opted-in given name is visible to a signed-in stranger');
        $this->assertSame([], $this->findLeaks('getPlayer', $body, 'home', $this->vf->home, null), 'a home officer sees names');
        $this->assertNotSame([], $this->findLeaks('getPlayer', json_encode(['x' => $closed['canary']['salt']]), 'admin', $this->vf->admin, null), 'a password salt is never visible, admin included');
        $this->assertNotSame([], $this->findLeaks('getPlayer', json_encode(['u' => 'https://ork.example/waivers/12.jpg']), 'admin', $this->vf->admin, null), 'a waiver URL is never visible');
        $op = self::getOps()['getPlayer'][1];
        $this->assertNotSame([], $this->keySetLeaks($op, json_encode(['data' => ['player_id' => $closed['id'], 'persona' => 'x', 'other_name' => 'y']]), 'stranger', $this->vf->stranger), 'other_name is not granted to a stranger');
        $this->assertSame([], $this->keySetLeaks($op, json_encode(['data' => ['player_id' => $closed['id'], 'persona' => 'x', 'other_name' => 'y']]), 'home', $this->vf->home));
    }

    /**
     * Coverage guard: every GET operation whose response schema holds a personal property (a named rule, officer or
     * self) either got a 200 in the sweep or is listed here with the reason it cannot be reached by this fixture.
     * A new such route must be probed, or be added here deliberately; it cannot slip in unseen.
     */
    private const NOT_SWEPT = [
        'getMyAttendanceLinkSignIn' => 'answers only the signed-in player\'s own sign-in through a link (404 for anyone else), so no other person can be exposed; needs a sign-in row tied to the actor',
    ];

    /** @param array<string,true> $ok200 @return list<string> */
    private function personLevelRoutesNeverReached(array $ok200): array
    {
        $missing = [];
        foreach (self::getOps() as $id => [$template, $op]) {
            if (isset($ok200[$id]) || str_contains($template, '{survey_id}') || isset(self::NOT_SWEPT[$id])) {
                continue;
            }
            $schema = self::schemas()[$op['response']['schema'] ?? ''] ?? null;
            if ($schema === null) {
                continue;
            }
            $personal = false;
            $walk = function (array $node) use (&$walk, &$personal): void {
                foreach ($node['properties'] ?? [] as $def) {
                    if (str_contains((string) ($def['visibility'] ?? ''), '.') || in_array($def['visibility'] ?? '', ['self', 'officer'], true)) {
                        $personal = true;
                    }
                    $walk($def);
                }
                if (isset($node['items']) && is_array($node['items'])) {
                    $walk($node['items']);
                }
            };
            $walk($schema);
            if ($personal) {
                $missing[] = $id . ' (' . $template . ')';
            }
        }
        return $missing;
    }

    /** J-5 written out literally, so the exact-set test below cannot agree with a schema that drifted. */
    public function testThePlayerSchemaDeclaresTheJ5Tiers(): void
    {
        $expected = [
            'given_name' => 'player.given_name', 'surname' => 'player.surname', 'email' => 'player.email',
            'other_name' => 'player.self_or_officer', 'waivered' => 'player.self_or_officer', 'restricted' => 'player.self_or_officer',
            'suspended_at' => 'player.self_or_officer', 'suspension_reason' => 'player.self_or_officer',
            'suspended' => 'public', 'suspended_until' => 'public', 'persona' => 'public',
        ];
        $actual = array_map(static fn (array $d) => $d['visibility'], array_intersect_key(self::schemas()['Player']['properties'], $expected));
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
        $this->assertArrayNotHasKey('username', self::schemas()['Player']['properties'], 'usernames are never in the player profile');
    }

    // ---- 3. exact property sets on the profile -------------------------------------------------------------

    public function testProfilePropertySetEqualsTheTierTablePrediction(): void
    {
        $op = self::getOps()['getPlayer'][1];
        $schema = self::schemas()['Player'];
        $mismatch = [];
        foreach ($this->vf->personas as $persona) {
            foreach (self::TIERS as $tier) {
                if ($tier === 'self' && $persona['name'] === 'suspended') {
                    continue;
                }
                [$r, $body] = $this->probe('/v2/players/' . $persona['id'], $op, $tier, $persona['id']);
                $this->assertSame(200, $r->status, "$tier / {$persona['name']}: $body");
                $actual = array_keys(json_decode($body, true)['data']);
                $set = self::tierSet($tier, $this->actorFor($tier, $persona['id']) === $persona['id']);
                $expected = [];
                foreach ($schema['properties'] as $name => $def) {
                    if (self::sees((string) $def['visibility'], $set, $persona)) {
                        $expected[] = $name;
                    }
                }
                sort($actual);
                sort($expected);
                if ($actual !== $expected) {
                    $mismatch[] = "$tier / {$persona['name']}: extra [" . implode(',', array_diff($actual, $expected)) . '] missing [' . implode(',', array_diff($expected, $actual)) . ']';
                }
            }
        }
        $this->assertSame([], $mismatch);
    }

    // ---- 4. restricted players are never hidden ----------------------------------------------------

    public function testRestrictedPlayerIsNeverHiddenAndNamesFollowTheirRules(): void
    {
        $restricted = $this->vf->personas['restricted'];
        $reached = 0;
        foreach (self::getOps() as $id => [$template, $op]) {
            if (!str_contains($template, '{player_id}') || !$this->policyIncludesKey($op['policy']) || ($op['query']['required'] ?? []) !== []) {
                continue;
            }
            $path = $this->fill($template, ['player_id' => $restricted['id']] + $this->sweepParams());
            if ($path === null) {
                continue;
            }
            foreach (['anon', 'stranger', 'foreign'] as $tier) {
                [$r, $body] = $this->probe($path, $op, $tier, $restricted['id']);
                $this->assertNotContains($r->status, [404, 403], "$id as $tier: a restricted player is never hidden ($body)");
                $this->assertStringNotContainsString($restricted['canary']['given'], $body, "$id as $tier");
                $this->assertStringNotContainsString($restricted['canary']['surname'], $body, "$id as $tier");
                $this->assertStringNotContainsString($restricted['canary']['email'], $body, "$id as $tier");
                $reached++;
            }
        }
        $this->assertGreaterThan(3, $reached, 'no person-level key route was exercised');

        $op = self::getOps()['getPlayer'][1];
        foreach (['anon', 'stranger', 'foreign'] as $tier) {
            [, $body] = $this->probe('/v2/players/' . $restricted['id'], $op, $tier, $restricted['id']);
            $d = json_decode($body, true)['data'];
            $this->assertArrayNotHasKey('given_name', $d, $tier);
            $this->assertArrayNotHasKey('surname', $d, $tier);
            $this->assertArrayNotHasKey('email', $d, $tier);
        }
        foreach (['self', 'home', 'admin'] as $tier) {
            [, $body] = $this->probe('/v2/players/' . $restricted['id'], $op, $tier, $restricted['id']);
            $d = json_decode($body, true)['data'];
            $this->assertSame($restricted['canary']['given'], $d['given_name'] ?? null, $tier);
            $this->assertSame($restricted['canary']['surname'], $d['surname'] ?? null, $tier);
            $this->assertSame($restricted['canary']['email'], $d['email'] ?? null, $tier);
        }
        // the roster lists a restricted player too (not hidden), without names for a stranger
        $rosterOp = null;
        foreach (self::getOps() as [$template, $o]) {
            if ($template === '/v2/rosters/park/{park_id}') {
                $rosterOp = $o;
            }
        }
        $this->assertNotNull($rosterOp, 'the park roster route moved');
        [$r, $body] = $this->probe('/v2/rosters/park/' . $this->vf->p1, $rosterOp, 'anon', $restricted['id']);
        $this->assertSame(200, $r->status, $body);
        $ids = array_column(json_decode($body, true)['data'], 'player_id');
        $this->assertContains($restricted['id'], $ids, 'a restricted player stays on the park roster');
    }

    private function policyIncludesKey(mixed $node): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (($node['name'] ?? null) === 'key') {
            return true;
        }
        foreach (['all', 'any'] as $c) {
            foreach ($node[$c] ?? [] as $child) {
                if ($this->policyIncludesKey($child)) {
                    return true;
                }
            }
        }
        return false;
    }

    // ---- 5. suspension: the flag and date are public, the reason and start are not ------------------------

    public function testSuspensionReasonAndStartAreNeverPublic(): void
    {
        $p = $this->vf->personas['suspended'];
        $op = self::getOps()['getPlayer'][1];
        foreach (['anon', 'stranger', 'foreign'] as $tier) {
            [, $body] = $this->probe('/v2/players/' . $p['id'], $op, $tier, $p['id']);
            $d = json_decode($body, true)['data'];
            $this->assertTrue($d['suspended'], $tier);
            $this->assertSame('2037-01-01', $d['suspended_until'], "$tier: suspended_until is public (J-5)");
            $this->assertArrayNotHasKey('suspension_reason', $d, $tier);
            $this->assertArrayNotHasKey('suspended_at', $d, $tier);
        }
        foreach (['home', 'admin'] as $tier) {
            [, $body] = $this->probe('/v2/players/' . $p['id'], $op, $tier, $p['id']);
            $d = json_decode($body, true)['data'];
            $this->assertSame($p['canary']['suspension'], $d['suspension_reason'] ?? null, $tier);
        }
    }

    // ---- 6. survey anonymity is consent-based -------------------------------------------------------

    public function testSurveyRespondentIdentityFollowsStoredConsent(): void
    {
        [$findings, $manageSeen] = $this->surveyIdentityFindings();
        $this->assertSame([], $findings);
        $this->assertTrue($manageSeen, 'the full-consent respondent was never shown to a manager: the control case did not run, so the zero-leak result above proves nothing');
    }

    /**
     * H03-1 (ruled TIGHTEN, 2026-12-06). On a survey with the data gate off no respondent identity appears at any tier,
     * admin included. The domain stores every NEW response of such a survey as anonymous, but the gate can be switched off
     * after `full` responses exist (Survey::update has no guard); the API shows identity only when the stored consent AND
     * the gate as it is now both allow it (SurveyReport's $identityNeedsGate path plus SurveyResultsMapping::row's
     * $gateOn), so those rows stay hidden on listSurveyResponses and getSurveyExportCsv. The website still follows the
     * stored consent alone.
     */
    public function testGateOffSurveyHidesIdentityOfResponsesStoredFullBeforeTheGateWasSwitchedOff(): void
    {
        [$findings] = $this->surveyIdentityFindings();
        $this->assertSame([], array_values(array_filter($findings, static fn (string $f) => str_contains($f, "'legacyfull'"))));
    }

    /** @return array{0:list<string>,1:bool} findings and whether the full-consent control case appeared */
    private function surveyIdentityFindings(): array
    {
        $sf = $this->vf->sf;
        $t = $this->vf->tag;
        $k1 = $this->vf->k1;
        $mgr = $this->vf->fx->player(['kingdom_id' => $k1, 'park_id' => $this->vf->p1, 'has_heraldry' => 0, 'has_image' => 0]);
        $sf->grant($mgr, 'kingdom', $k1);
        // respondents, each with an identity string the suite can search for
        $who = [];
        foreach (['full', 'partial', 'anonymous', 'gateoff', 'legacyfull'] as $name) {
            $id = $this->vf->fx->player(['kingdom_id' => $k1, 'park_id' => $this->vf->p1, 'persona' => "Resp{$name}{$t}", 'given_name' => "RGiven{$name}{$t}", 'surname' => "RSur{$name}{$t}", 'has_heraldry' => 0, 'has_image' => 0]);
            $who[$name] = ['id' => $id, 'persona' => "Resp{$name}{$t}"];
        }

        // Gated survey: a full-consent response (identity kept), then a partial and an anonymous response whose rows were
        // (wrongly) stored with an identity: the API must still withhold it, because it follows the consent, not the column.
        $gated = $sf->survey($mgr, ['scope_id' => $k1, 'title' => "{$t} gated"]);
        $page = $sf->page($gated);
        $q = $sf->question($gated, $page, 'paragraph', 'Say more');
        foreach (['full', 'partial', 'anonymous'] as $consent) {
            $resp = $sf->response($gated, $consent, $who[$consent]['id'], $k1, ['tenure_months' => 40, 'submitted_at' => '2026-11-10 14:30:00']);
            $sf->answer($resp, $q, ['value_text' => "text from {$consent}"]);
        }
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "survey SET response_count = 3 WHERE survey_id = $gated");
        // Gate off: every response is anonymous by definition (the domain stores them so), even if a row carried an id.
        $off = $sf->survey($mgr, ['scope_id' => $k1, 'title' => "{$t} gate off", 'data_gate_enabled' => 0]);
        $offQ = $sf->question($off, $sf->page($off), 'paragraph', 'Say more');
        $resp = $sf->response($off, 'anonymous', $who['gateoff']['id'], $k1, ['tenure_months' => 40]);
        $sf->answer($resp, $offQ, ['value_text' => 'gate off text']);
        $resp = $sf->response($off, 'full', $who['legacyfull']['id'], $k1, ['tenure_months' => 40]);
        $sf->answer($resp, $offQ, ['value_text' => 'legacy full text']);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "survey SET response_count = 2 WHERE survey_id = $off");

        $viewers = ['anon' => null, 'stranger' => $this->vf->stranger, 'home' => $this->vf->home, 'manager' => $mgr, 'foreign' => $this->vf->foreign, 'admin' => $this->vf->admin];
        $findings = [];
        $manageSeen = false;
        foreach (self::getOps() as $id => [$template, $op]) {
            if (!str_contains($template, '{survey_id}')) {
                continue;
            }
            foreach (['gated' => $gated, 'off' => $off] as $label => $sid) {
                $path = $this->fill($template, ['survey_id' => $sid] + $this->sweepParams());
                if ($path === null) {
                    continue;
                }
                $manageRoute = $this->policyNamed($op['policy'], 'survey.manage');
                foreach ($viewers as $vname => $actorId) {
                    $tier = $vname === 'manager' ? 'stranger' : $vname; // probe() maps tiers to actors; the manager is overridden below
                    $this->store = new ArrayStore();
                    $scopes = [(string) $op['scope'] === 'public' ? 'surveys:read' : (string) $op['scope']];
                    if ($vname === 'admin') {
                        $scopes[] = 'admin:read';
                    }
                    $headers = [];
                    if ($actorId !== null) {
                        $headers['authorization'] = 'Bearer ' . ($this->bearer[$actorId] ??= $this->sessions->seedSession($actorId));
                    }
                    $r = $this->call('GET', $path, ['key' => ['key_type' => 'secret', 'scopes' => $scopes], 'headers' => $headers, 'query' => $this->requiredQuery($op)]);
                    $body = $this->bodyOf($r);
                    if ($r->status >= 500) {
                        $findings[] = "$id $label as $vname answered {$r->status}";
                    }
                    foreach ($who as $name => $w) {
                        $hit = str_contains($body, $w['persona']) || str_contains($body, "RGiven{$name}{$t}") || str_contains($body, "RSur{$name}{$t}")
                            || $this->hasPlayerId(json_decode($body, true), $w['id']);
                        if (!$hit) {
                            continue;
                        }
                        // the only allowed appearance: the full-consent respondent of the gated survey, to a manager or admin, on a manage route that is not a results route
                        $allowed = $name === 'full' && $label === 'gated' && in_array($vname, ['manager', 'admin'], true) && $manageRoute && !str_contains($id, 'Result');
                        if ($allowed) {
                            $manageSeen = true;
                            continue;
                        }
                        $findings[] = "$id on $label survey as $vname: identity of the '$name' respondent appears";
                    }
                }
            }
        }
        return [array_values(array_unique($findings)), $manageSeen];
    }

    private function policyNamed(mixed $node, string $name): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (($node['name'] ?? null) === $name) {
            return true;
        }
        foreach (['all', 'any'] as $c) {
            foreach ($node[$c] ?? [] as $child) {
                if ($this->policyNamed($child, $name)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** True when any `player_id` or `mundane_id` member anywhere in the decoded body equals $id. */
    private function hasPlayerId(mixed $node, int $id): bool
    {
        if (!is_array($node)) {
            return false;
        }
        foreach ($node as $k => $v) {
            if (($k === 'player_id' || $k === 'mundane_id' || $k === 'respondent_id') && $v === $id) {
                return true;
            }
            if (is_array($v) && $this->hasPlayerId($v, $id)) {
                return true;
            }
        }
        return false;
    }

    // ---- 7. dietary summary collapses anonymous rows; name search never matches hidden real names --------------

    public function testFeastSummaryNeverListsAPlayerWhoAskedToBeAnonymous(): void
    {
        $op = self::getOps()['listEventOccurrenceDietarySummary'][1];
        $path = $this->fill('/v2/events/{event_id}/occurrences/{occurrence_id}/dietary-summary', $this->sweepParams());
        $anonymous = $this->vf->personas['restricted']['id'];
        $listed = $this->vf->personas['closed']['id'];
        foreach (['home', 'admin'] as $tier) {
            [$r, $body] = $this->probe($path, $op, $tier, $listed);
            $this->assertSame(200, $r->status, "$tier: $body");
            $ids = array_column(json_decode($body, true)['data'], 'player_id');
            $this->assertContains($listed, $ids, "$tier: the control row (not anonymous) is listed");
            $this->assertNotContains($anonymous, $ids, "$tier: an is_anonymous row is collapsed into the aggregate");
            $this->assertStringNotContainsString($this->vf->personas['restricted']['canary']['given'], $body);
        }
    }

    public function testNameSearchNeverMatchesARealNameTheViewerMaySeeNoSuchName(): void
    {
        $op = self::getOps()['listPlayers'][1];
        $closed = $this->vf->personas['closed']['canary'];
        $restricted = $this->vf->personas['restricted']['canary'];
        foreach (['anon', 'stranger', 'foreign'] as $tier) {
            foreach ([$closed['given'], $closed['surname'], $restricted['given'], $restricted['surname'], $closed['email'], $closed['username']] as $needle) {
                [$r, $body] = $this->probe('/v2/players', $op, $tier, 0, ['q' => $needle]);
                if ($r->status === 200) {
                    $this->assertSame([], json_decode($body, true)['data'], "$tier searching for a name that is not visible to them must find nobody ($needle)");
                }
                $this->assertStringNotContainsString($needle, (string) json_encode(json_decode($body, true)['data'] ?? []), 'the body names nothing the viewer may not see');
            }
        }
        // the control: an officer of the home park finds the closed player by real surname
        foreach (['home' => ['scope' => 'park_all', 'park_id' => $this->vf->p1], 'admin' => []] as $tier => $scope) {
            foreach (['surname' => $closed['surname'], 'username' => $closed['username']] as $what => $needle) {
                [$r, $body] = $this->probe('/v2/players', $op, $tier, 0, ['q' => $needle] + $scope);
                $this->assertSame(200, $r->status, $body);
                $this->assertContains($this->vf->personas['closed']['id'], array_column(json_decode($body, true)['data'], 'player_id'), "$tier may search by $what");
            }
        }
    }
}
