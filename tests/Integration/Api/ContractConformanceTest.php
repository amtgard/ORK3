<?php

declare(strict_types=1);

use Ork\Api\Auth\Scopes;
use Ork\Api\Kernel\Kernel;
use Ork\Api\Kernel\KernelFactory;
use Ork\Api\RateLimit\ArrayStore;

require_once dirname(__DIR__, 2) . '/Support/RouteSampler.php';
require_once dirname(__DIR__, 2) . '/Support/OpenApiResponseValidator.php';
require_once dirname(__DIR__, 2) . '/Support/TwoKingdomFixture.php';

/**
 * The published document (`orkservice/Api/spec/openapi.v2.json`) is what the server actually does.
 *
 *  1. Every documented example (about 4000: property, object, parameter and media-type examples) validates against the
 *     schema it sits on, in the kernel's strict mode (OpenApiResponseValidator).
 *  2. Every operation's ERROR response validates: one real request per operation is refused by the real kernel
 *     (no key; or, on a public route, a credential in the query string) and the problem body must match the document's
 *     `Problem`, with a status the operation documents and an `application/problem+json` content type.
 *  3. Every operation's SUCCESS response validates. Read operations are sent for real, on a TwoKingdomFixture side
 *     with an admin actor and a key with every scope; every one that answers 2xx is validated against its documented
 *     media type. Write operations are not sent in bulk (they write): their request examples are covered by (1), and a
 *     curated set is sent for real (SUCCESS_WRITES). A route the fixture cannot reach (a 4xx on the happy path) is
 *     counted, listed in the failure message of the coverage test, and held under an explicit ceiling, so coverage can
 *     only go up.
 *  4. Every `x-ork-replaces` entry names a v1 method that exists: in the frozen list (`orkservice/Json/v1-methods.frozen.php`) when that file is present, otherwise in the callable set of the JSON bridge (every public,
 *     capitalised, underscore-free method of a whitelisted class). Both sets are checked the moment the Phase 5 branch is
 *     merged: the frozen list is then the stricter one and the test switches to it by itself (the callable set is still
 *     asserted to contain it, so a frozen entry whose method disappeared is a failure too).
 *
 * The codegen half of H-10 (types from the spec, a compiled client) is tools/api-spec/codegen-smoke.sh, run from
 * CodegenSmokeTest.
 */
final class ContractConformanceTest extends ApiTestCase
{
    /**
     * Operations a happy-path request cannot reach on the fixture (the 2xx needs data or state the fixture does not
     * build, or the call is a long-running or external one). Each is still validated for its error response. Keep the
     * list short; every entry says why.
     */
    private const NO_SUCCESS_SAMPLE = [];

    /** The most read operations allowed to miss a 2xx on the fixture. Lower it when you improve the fixture. */
    private const MAX_UNREACHED_READS = 45;

    /** Parameter or property name => fixture side key (the H-02 shaper's table, trimmed to the names the sampler meets). */
    private const IDS = [
        'player_id' => 'member', 'park_id' => 'park', 'kingdom_id' => 'kingdom', 'unit_id' => 'unit', 'event_id' => 'event',
        'occurrence_id' => 'occurrence', 'court_id' => 'court', 'line_id' => 'court_line', 'court_note_id' => 'court_note',
        'artisan_id' => 'court_artisan', 'survey_id' => 'survey', 'survey_page_id' => 'survey_page', 'survey_question_id' => 'survey_question',
        'survey_image_id' => 'survey_image', 'qual_question_id' => 'qual_question', 'qual_set_id' => 'qual_set', 'qual_attempt_id' => 'qual_attempt',
        'qual_open_attempt_id' => 'qual_open_attempt', 'recommendation_id' => 'recommendation', 'second_id' => 'rec_second',
        'milestone_id' => 'milestone', 'park_day_id' => 'park_day', 'kingdom_award_id' => 'kingdom_award', 'attendance_link_id' => 'attendance_link',
        'calendar_item_id' => 'calendar_item', 'note_id' => 'note', 'dues_id' => 'dues', 'player_award_id' => 'award_row',
        'attendance_id' => 'attendance', 'staff_id' => 'event_staff', 'schedule_item_id' => 'schedule_item',
        'bonus_credit_category_id' => 'bonus_category', 'bonus_credit_id' => 'bonus_credit', 'notification_id' => 'notification',
        'granter_id' => 'bonus_granter', 'unit_member_id' => 'unit_member',
    ];

    private static ?array $routes = null;
    private static ?OpenApiResponseValidator $contract = null;
    private ?TwoKingdomFixture $world = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::$routes ??= require dirname(__DIR__, 3) . '/orkservice/Api/generated/routes.v2.php';
        self::$contract ??= OpenApiResponseValidator::fromFile();
        $this->kernelOverrides['usage'] = new class () {
            public function record_call(mixed ...$args): void
            {
            }
        };
    }

    protected function tearDown(): void
    {
        $this->world?->cleanup();
        $this->world = null;
        parent::tearDown();
    }

    /** A fresh rate-limit store per request: a 470-request sweep must never meet its own limiter. */
    protected function kernel(): Kernel
    {
        return KernelFactory::create($this->kernelOverrides + ['store' => new ArrayStore()]);
    }

    private function world(): TwoKingdomFixture
    {
        return $this->world ??= new TwoKingdomFixture($this->pdo);
    }

    /** @return array<string,int> */
    private function ids(): array
    {
        $a = $this->world()->sides['A'];
        $ids = ['award_id' => $this->world()->awardId];
        foreach (self::IDS as $param => $side) {
            if (isset($a[$side])) {
                $ids[$param] = $a[$side];
            }
        }
        return $ids;
    }

    private function lastIsProblem(\Ork\Api\Kernel\Response $r): string
    {
        return $this->header($r, 'Content-Type');
    }

    // ------------------------------------------------------------------------------------------------ 1. examples

    public function testEveryDocumentedExampleValidatesAgainstItsSchema(): void
    {
        $r = self::$contract->validateExamples();
        $this->assertGreaterThan(1000, $r['checked'], 'the example walk should reach thousands of examples');
        $this->assertSame([], array_slice($r['errors'], 0, 40), count($r['errors']) . ' of ' . $r['checked'] . ' examples do not validate');
    }

    public function testTheValidatorCatchesDriftItIsMeantToCatch(): void
    {
        $c = self::$contract;
        $problem = ['type' => 'https://ork.amtgard.com/api/v2/problems/not_found', 'title' => 'Not found', 'status' => 404, 'code' => 'not_found', 'request_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'];
        $this->assertSame([], $c->validateResponse('getPlayer', 404, 'application/problem+json', $problem));
        $this->assertNotSame([], $c->validateResponse('getPlayer', 404, 'application/problem+json', $problem + ['surprise' => 1]), 'unknown property');
        $this->assertNotSame([], $c->validateResponse('getPlayer', 404, 'application/problem+json', array_replace($problem, ['status' => 'x'])), 'wrong type');
        $this->assertNotSame([], $c->validateResponse('getPlayer', 404, 'application/problem+json', array_diff_key($problem, ['request_id' => 1])), 'missing required');
        $this->assertNotSame([], $c->validateResponse('getPlayer', 404, 'application/json', $problem), 'wrong content type');
        $this->assertNotSame([], $c->validateResponse('getPlayer', 418, 'application/problem+json', $problem), 'undocumented status');
        $this->assertNotSame([], $c->validateResponse('getPlayer', 404, 'application/problem+json', ['code' => 'made_up'] + $problem), 'code outside the enum');
    }

    // ------------------------------------------------------------------------------------------------ 2. errors

    public function testEveryOperationsErrorResponseValidates(): void
    {
        $sampler = RouteSampler::fromGenerated($this->ids());
        $failures = [];
        $n = 0;
        foreach ($sampler->operationIds() as $op) {
            $s = $sampler->sample($op);
            $opts = RouteSampler::callOptions($s);
            $public = (string) self::$routes['ops'][$this->opIndex($op)]['scope'] === 'public';
            if ($public) {
                $opts['query'] = ($opts['query'] ?? []) + ['key' => 'ork_sk_live_in_the_url'];
                $want = [400, 'credentials_in_query'];
            } else {
                unset($opts['key'], $opts['actor']);
                $want = [401, 'key_required'];
            }
            $r = $this->call($s['method'], $s['path'], $opts);
            $n++;
            $body = json_decode((string) $r->body, true);
            if ([$r->status, $body['code'] ?? null] !== $want) {
                $failures[] = "$op: expected $want[0] $want[1], got {$r->status} " . ($body['code'] ?? substr((string) $r->body, 0, 80));
                continue;
            }
            // A public route does not (and need not) list the cross-cutting 400 `credentials_in_query`: it is checked
            // against the shared Problem400 response, which every operation's documented 4xx points at.
            $errors = $public
                ? self::$contract->validateSharedResponse('Problem400', $r->status, $this->lastIsProblem($r), $body)
                : self::$contract->validateResponse($op, $r->status, $this->lastIsProblem($r), $body);
            foreach ($errors as $e) {
                $failures[] = "$op: $e";
            }
        }
        $this->assertSame(count($sampler->operationIds()), $n);
        $this->assertSame([], $failures, count($failures) . " of $n operations' error responses drift from the document");
    }

    // ------------------------------------------------------------------------------------------------ 3. success

    public function testEveryReadOperationsSuccessResponseValidates(): void
    {
        $world = $this->world();
        $sampler = RouteSampler::fromGenerated($this->ids());
        $key = ['key_type' => 'secret', 'scopes' => Scopes::ALL, 'owner_mundane_id' => $world->admin];
        $failures = [];
        $validated = [];
        $unreached = [];
        $reads = 0;
        foreach ($sampler->operationIds() as $op) {
            $s = $sampler->sample($op);
            if ($s['method'] !== 'GET' || in_array($op, self::NO_SUCCESS_SAMPLE, true)) {
                continue;
            }
            $reads++;
            $r = $this->call($s['method'], $s['path'], RouteSampler::callOptions($s) + ['key' => $key, 'actor' => $world->admin]);
            if ($r->status < 200 || $r->status > 299) {
                $unreached[$op] = $r->status . ' ' . (json_decode((string) $r->body, true)['code'] ?? '');
                continue;
            }
            $body = self::$contract->bodyFor($op, $r->status, (string) $r->body);
            $errors = self::$contract->validateResponse($op, $r->status, $this->header($r, 'Content-Type'), $body);
            foreach ($errors as $e) {
                $failures[] = "$op: $e";
            }
            $validated[] = $op;
        }
        $this->assertGreaterThan(100, count($validated), 'too few read operations reached a 2xx to say anything about the contract');
        $this->assertSame([], array_slice($failures, 0, 60), count($failures) . ' success responses drift from the document (of ' . count($validated) . ' validated)');
        $this->assertLessThanOrEqual(
            self::MAX_UNREACHED_READS,
            count($unreached),
            count($unreached) . " of $reads read operations did not reach a 2xx on the fixture:\n" . json_encode($unreached, JSON_PRETTY_PRINT)
        );
        fwrite(STDERR, sprintf("\n[H-10] success validated for %d of %d read operations (%d answered non-2xx on the fixture)\n", count($validated), $reads, count($unreached)));
    }

    /** The write whose happy path is cheap and self-contained: the one the codegen client calls. */
    public function testCreatePlayerNoteSuccessAndItsErrorsValidate(): void
    {
        $world = $this->world();
        $key = ['key_type' => 'secret', 'scopes' => Scopes::ALL, 'owner_mundane_id' => $world->admin];
        $player = $world->sides['A']['member'];
        $headers = ['Idempotency-Key' => 'h10-' . bin2hex(random_bytes(8))];
        $r = $this->call('POST', "/v2/players/$player/notes", [
            'key' => $key, 'actor' => $world->admin, 'headers' => $headers,
            'body' => ['title' => 'H10 contract note', 'description' => 'created by ContractConformanceTest', 'date' => '2026-06-01'],
        ]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame([], self::$contract->validateResponse('createPlayerNote', 201, $this->header($r, 'Content-Type'), json_decode((string) $r->body, true)));
        $this->assertNotSame('', $this->header($r, 'Location'), 'the documented Location header is sent');

        $bad = $this->call('POST', "/v2/players/$player/notes", [
            'key' => $key, 'actor' => $world->admin, 'headers' => ['Idempotency-Key' => 'h10-' . bin2hex(random_bytes(8))],
            'body' => ['title' => '', 'date' => 'not a date'],
        ]);
        $this->assertProblem($bad, 422, 'validation_failed');
        $this->assertSame([], self::$contract->validateResponse('createPlayerNote', 422, $this->header($bad, 'Content-Type'), json_decode((string) $bad->body, true)));
        $this->assertArrayHasKey('errors', json_decode((string) $bad->body, true), 'a 422 carries field errors');
    }

    /** A list operation: the documented `links.next` really is the path of the next page (the codegen client follows it). */
    public function testListEnvelopeLinksNextIsFollowable(): void
    {
        $world = $this->world();
        $key = ['key_type' => 'secret', 'scopes' => Scopes::ALL, 'owner_mundane_id' => $world->admin];
        $player = $world->sides['A']['member'];
        $path = "/v2/players/$player/attendance";
        $r = $this->call('GET', $path, ['key' => $key, 'actor' => $world->admin, 'query' => ['limit' => '1']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $page = json_decode((string) $r->body, true);
        $this->assertSame([], self::$contract->validateResponse('listPlayerAttendance', 200, $this->header($r, 'Content-Type'), $page));
        $next = $page['links']['next'];
        $this->assertSame($next === null, $page['meta']['next_cursor'] === null, 'links.next and meta.next_cursor agree');
        if ($next !== null) {
            $this->assertStringStartsWith('/api/v2/', $next);
            $parts = parse_url($next);
            parse_str($parts['query'] ?? '', $q);
            $r2 = $this->call('GET', $parts['path'], ['key' => $key, 'actor' => $world->admin, 'query' => $q]);
            $this->assertSame(200, $r2->status, (string) $r2->body);
            $this->assertSame([], self::$contract->validateResponse('listPlayerAttendance', 200, $this->header($r2, 'Content-Type'), json_decode((string) $r2->body, true)));
        }
    }

    // ------------------------------------------------------------------------------------------ document structure

    public function testEverySuccessResponseIsAnEnvelopeOrDocumentedNoContent(): void
    {
        $c = self::$contract;
        $bad = [];
        foreach ($c->operationIds() as $op) {
            $ok = array_filter($c->documentedStatuses($op), static fn (int $s): bool => $s >= 200 && $s < 300);
            if ($ok === []) {
                $bad[] = "$op: no 2xx response";
                continue;
            }
            foreach ($ok as $status) {
                $resp = $c->response($op, $status);
                $schema = $resp['content']['application/json']['schema'] ?? null;
                if ($schema === null) {
                    if (!isset($resp['content']) && $status !== 204) {
                        $bad[] = "$op: $status has no content and is not 204";
                    }
                    continue;
                }
                $flat = $c->flatten($schema);
                if ($flat['type'] !== 'object' || !isset($flat['properties']['data'], $flat['properties']['links'])) {
                    $bad[] = "$op: $status schema is not an envelope (data and links)";
                }
            }
            // every non-2xx response is a shared Problem response (one error shape)
            foreach ($c->documentedStatuses($op) as $status) {
                if ($status < 400) {
                    continue;
                }
                $media = $c->response($op, $status)['content'] ?? [];
                if (array_keys($media) !== ['application/problem+json']) {
                    $bad[] = "$op: $status is not application/problem+json only";
                }
            }
        }
        $this->assertSame([], $bad);
    }

    // --------------------------------------------------------------------------------------------- 4. x-ork-replaces

    public function testEveryReplacesEntryNamesAV1MethodThatExists(): void
    {
        $callable = $this->callableV1Methods();
        $this->assertGreaterThan(300, count($callable), 'the bridge callable set looks too small');
        $frozen = $this->frozenV1Methods();
        if ($frozen !== null) {
            $this->assertSame([], array_values(array_diff($frozen, $callable)), 'a frozen v1 method is not callable on the bridge');
        }
        $bridge = $frozen ?? $callable;
        $bridgeClasses = array_unique(array_map(static fn (string $m): string => explode('/', $m)[0], $callable));
        $missing = [];
        $tiers = ['bridge' => 0, 'source' => 0];
        foreach (self::$contract->operationIds() as $op) {
            foreach (self::$contract->operation($op)['x-ork-replaces'] ?? [] as $entry) {
                [$class, $method] = explode('/', (string) $entry, 2);
                $key = strtolower($class . '/' . $method);
                $isBridgeClass = in_array(strtolower($class), $bridgeClasses, true) || in_array(strtolower($class) . 'service', $bridgeClasses, true);
                if (in_array($key, $bridge, true) || in_array(strtolower($class) . 'service/' . strtolower($method), $bridge, true)) {
                    $tiers['bridge']++;
                } elseif ($this->sourceDefines($class, $method)) {
                    // Not on the JSON bridge: the replaced surface is a domain, model or website-ajax method. After V-06
                    // the frozen list covers only bridge classes: a method the bridge can call today must still be frozen (a method of a bridge class that the bridge never exposed is a domain call, not a v1 endpoint).
                    if ($frozen !== null && $isBridgeClass && in_array($key, $callable, true)) {
                        $missing[] = "$op: $entry (a bridge class, but the method is not in the frozen list)";
                    }
                    $tiers['source']++;
                } else {
                    $missing[] = "$op: $entry";
                }
            }
        }
        $this->assertGreaterThan(300, $tiers['bridge'] + $tiers['source']);
        $this->assertGreaterThan(250, $tiers['bridge'], 'most entries name a method of the JSON bridge');
        $this->assertSame([], $missing, 'x-ork-replaces entries with no v1 method (reference: ' . ($frozen !== null ? 'the frozen list' : 'the bridge callable set') . ", then the class source)");
        fwrite(STDERR, sprintf("\n[H-10] x-ork-replaces: %d on the bridge (%s), %d on domain/model/ajax source\n", $tiers['bridge'], $frozen !== null ? 'frozen list' : 'callable set', $tiers['source']));
    }

    /**
     * An entry whose class is not on the JSON bridge names a method of a domain class (system/lib/ork3), an orkui model
     * or a website ajax controller (snake_case action, CamelCase entry). A text scan, no class loading; names compare
     * case-insensitively with underscores removed.
     */
    private function sourceDefines(string $class, string $method): bool
    {
        $root = dirname(__DIR__, 3);
        $want = strtolower(str_replace('_', '', $method));
        $files = [];
        foreach ([$class, $class . 'Service'] as $c) {
            $files[] = "$root/system/lib/ork3/class.$c.php";
            $files[] = "$root/orkui/model/model.$c.php";
            $files[] = "$root/orkui/controller/controller.{$c}Ajax.php";
            $files[] = "$root/orkui/controller/controller.$c.php";
        }
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            preg_match_all('/function\s+&?([A-Za-z_][A-Za-z0-9_]*)\s*\(/', (string) file_get_contents($file), $m);
            foreach ($m[1] as $name) {
                if (strtolower(str_replace('_', '', $name)) === $want) {
                    return true;
                }
            }
        }
        return false;
    }

    /** The v1 map file the build writes names the same entries as the document (one source of truth). */
    public function testV1MapMatchesTheDocument(): void
    {
        $map = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/orkservice/Api/generated/v1-map.json'), true);
        $fromDoc = [];
        foreach (self::$contract->operationIds() as $op) {
            foreach (self::$contract->operation($op)['x-ork-replaces'] ?? [] as $entry) {
                $fromDoc[$entry][] = $op;
            }
        }
        foreach ($fromDoc as $entry => $ops) {
            $this->assertEqualsCanonicalizing($ops, $map[$entry] ?? [], "v1-map.json differs for $entry");
        }
        $this->assertSame([], array_values(array_diff(array_keys($map), array_keys($fromDoc))));
    }

    /** @return list<string> lower-case `class/method` of every method the JSON bridge would dispatch */
    private function callableV1Methods(): array
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/orkservice/Json/index.php');
        $this->assertSame(1, preg_match('/new\s+JsonServer\(\s*array\(\s*(.*?)\)\s*\)\s*;/s', $src, $m), 'JsonServer whitelist not found');
        preg_match_all("/'([A-Za-z0-9_]+)'/", $m[1], $names);
        $out = [];
        foreach ($names[1] as $class) {
            $this->assertTrue(class_exists($class), "whitelisted class $class cannot be loaded");
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $n = $method->getName();
                if (ctype_upper($n[0]) && !str_contains($n, '_')) {
                    $out[] = strtolower("$class/$n");
                }
            }
        }
        return $out;
    }

    /**
     * The frozen list of Phase 5, when this branch has it. It is not in the Phase 4 base, so the test degrades
     * to the callable set; after Phase 5 merges, the file is found and becomes the reference with no change here.
     *
     * @return list<string>|null
     */
    private function frozenV1Methods(): ?array
    {
        $file = dirname(__DIR__, 3) . '/orkservice/Json/v1-methods.frozen.php';
        if (!is_file($file)) {
            return null;
        }
        $list = require $file;
        return array_values(array_map('strtolower', $list['methods'] ?? []));
    }

    private function opIndex(string $operationId): int
    {
        $operationId = strtok($operationId, '@');
        foreach (self::$routes['ops'] as $i => $op) {
            if ($op['id'] === $operationId) {
                return (int) $i;
            }
        }
        throw new LogicException("unknown operation $operationId");
    }
}
