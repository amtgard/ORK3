<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W14MediaTestCase.php';
require_once dirname(__DIR__, 3) . '/Support/InjectionFuzz.php';

use Ork\Api\Kernel\Response;
use Ork\Api\Kernel\Validation\SchemaValidator;

/**
 * Injection and validation fuzz suite. Data-driven off the compiled route table: every string and date member
 * (path, query, body) of every route gets the fixed corpus, every integer member the integer corpus, every other member
 * a type-confusion set, and every JSON-body route the structural cases (depth, duplicate keys, oversize bodies, big
 * numbers). Every request must answer without a 5xx, without a database error recorded by the query error tap and
 * without database wording, table names or file paths in the body. Upload routes get SVG, polyglot, GPS-EXIF JPEG and
 * a PDF without its header.
 *
 * Safety: the actor is the fixture's global admin, so requests are authorised and reach the domain. Every path id, and
 * every id in a query or body, is a fixture row (W14WriteFixture) or a non-existent id (2000000000), never a real row;
 * GET routes may read real rows (read only). Records the tests create (new players, parks, awards) are new rows with
 * corpus values, left in the disposable test database.
 *
 * Time: a full run is about two to three minutes; INJECTION_BUDGET_SECONDS (default 270, counted from the first test of the run) stops a test early and fails it.
 */
final class InjectionTest extends W14MediaTestCase
{
    /** Statuses a fuzzed request may answer; any other 4xx is counted in the summary, a 5xx fails the build. */
    private const EXPECTED = [200, 201, 202, 204, 400, 404, 422];

    /** @var array<string,array{method:string,template:string,route:array}> */
    private array $ops = [];
    /** @var array<string,int> */
    private array $ids = [];
    private SchemaValidator $validator;
    private InjectionQueryErrorTap $tap;
    /** @var array<string,string> op id => Bearer token of the global admin */
    private array $tokens = [];
    /** @var list<string> */
    private array $failures = [];
    /** @var array<int,int> */
    private array $stats = [];
    /** @var array<string,int> op id => requests that got past authentication and policy (not 401/403) */
    private array $reached = [];
    /** @var array<string,bool> */
    private array $attempted = [];
    private int $sent = 0;
    private float $started = 0.0;
    private static ?float $suiteStart = null;
    private string $errorLog = '';
    private string $oldErrorLog = '';
    private string $day = '';
    private int $occurrence = 0;
    private ?string $hadRemoteAddr = null;
    private InjectionResettableStore $limits;
    private ?\Ork\Api\Kernel\Kernel $kernelCache = null;
    /** @var list<string> */
    private array $tmpFiles = [];
    /** @var array<string,?int> */
    private array $realIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->limits = new InjectionResettableStore();
        $this->kernelOverrides['store'] = $this->limits;
        $this->tap = new InjectionQueryErrorTap();
        $this->validator = new SchemaValidator();
        $this->day = $this->dbDate(30);
        $w = $this->w;
        $this->ids = [
            'kingdom' => $w->kA, 'kingdom2' => $w->kA2, 'park' => $w->parkA, 'park2' => $w->parkA2,
            'player' => $w->player, 'player2' => $w->player2, 'unit' => $w->unit, 'unit2' => $w->unit2,
            'event' => $w->event, 'event2' => $w->event2,
        ];
        $this->ids['survey'] = $w->fx->insert('survey', [
            'scope_type' => 'kingdom', 'scope_id' => $w->kA, 'title' => 'H04 fuzz survey', 'slug' => 'h04' . bin2hex(random_bytes(6)),
            'status' => 'draft', 'data_gate_enabled' => 1, 'created_by' => $w->admin, 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-02 11:00:00',
        ]);
        // legacy code that rate-limits by client address (Common::RateLimit) breaks on the empty REMOTE_ADDR of a CLI run
        $this->hadRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $st = $this->pdo->prepare('SELECT MIN(event_calendardetail_id) FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ?');
        $st->execute([$w->event]);
        $this->occurrence = (int) $st->fetchColumn();

        $spec = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/orkservice/Api/spec/openapi.v2.json'), true);
        $routes = require dirname(__DIR__, 4) . '/orkservice/Api/generated/routes.v2.php';
        $byId = [];
        foreach (RouteSampler::expand($routes) as $op) {
            $byId[strtok($op['id'], '@')][] = $op;
        }
        foreach ($spec['paths'] as $template => $methods) {
            foreach ($methods as $method => $o) {
                if (is_array($o) && isset($o['operationId'], $byId[$o['operationId']])) {
                    foreach ($byId[$o['operationId']] as $op) {
                        $this->ops[$op['id']] = ['method' => strtoupper($method), 'template' => $template, 'route' => $op];
                    }
                }
            }
        }
        $this->assertCount(count(RouteSampler::expand($routes)), $this->ops, 'every compiled route is in the built spec');

        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'h04log');
        $this->oldErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->errorLog);
        $this->started = microtime(true);
        self::$suiteStart ??= $this->started;
        $this->tap->start();
    }

    protected function tearDown(): void
    {
        $this->tap->stop();
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        $this->tmpFiles = [];
        if (isset($this->pdo, $this->ids['survey'])) {
            $sid = (int) $this->ids['survey'];
            $st = $this->pdo->prepare('SELECT image_id FROM ' . DB_PREFIX . 'survey_image WHERE survey_id = ?');
            $st->execute([$sid]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $img) {
                foreach (glob(DIR_SURVEY_IMAGE . sprintf('%06d', (int) $img) . '*') ?: [] as $f) {
                    @unlink($f);
                }
            }
            foreach (['survey_image', 'survey_page', 'survey_question'] as $t) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . $t . ' WHERE survey_id = ?')->execute([$sid]);
            }
        }
        if ($this->hadRemoteAddr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->hadRemoteAddr;
        }
        ini_set('error_log', $this->oldErrorLog);
        if ($this->errorLog !== '' && is_file($this->errorLog)) {
            @unlink($this->errorLog);
        }
        parent::tearDown();
    }

    /** One kernel for the whole test (building it loads the 2.6 MB route and schema tables); the store is emptied per request. */
    protected function kernel(): \Ork\Api\Kernel\Kernel
    {
        return $this->kernelCache ??= parent::kernel();
    }

    // ---------------------------------------------------------------------------------------------------------------
    // The tests

    public function testStringAndDateMembersOfEveryRoute(): void
    {
        $this->sweep(static fn (array $node): bool => ($node['type'] ?? 'string') === 'string', InjectionFuzz::strings(), 'string');
    }

    public function testIntegerMembersAndPathIdsOfEveryRoute(): void
    {
        $this->sweep(static fn (array $node): bool => ($node['type'] ?? '') === 'integer', InjectionFuzz::integers(), 'integer');
    }

    public function testNumberBooleanArrayAndObjectMembersOfEveryRoute(): void
    {
        $this->sweep(static fn (array $node): bool => in_array($node['type'] ?? '', ['number', 'boolean', 'array', 'object'], true), InjectionFuzz::others(), 'other');
    }

    public function testStructuralCasesOfEveryJsonBodyRoute(): void
    {
        foreach ($this->ops as $id => $op) {
            $route = $op['route'];
            if (!in_array('application/json', $route['body_types'] ?? [], true)) {
                continue;
            }
            $path = $this->pathFor($op);
            $query = $this->baselineQuery($route);
            $base = $this->baselineBody($route) ?? [];
            $good = InjectionFuzz::encode($base);
            $cases = [
                'depth 33' => InjectionFuzz::nested(33),
                'depth 200' => InjectionFuzz::nested(200),
                'depth 5000' => InjectionFuzz::nested(5000),
                'duplicate keys' => '{"a":1,"a":{"b":2},"a":[3]}',
                'duplicate known key' => $good === '{}' ? '{"x":1,"x":2}' : preg_replace('/^\{/', '{"' . array_key_first($base) . '":"dup",', $good),
                'body 65 KiB' => '{"a":"' . str_repeat('x', 65 * 1024) . '"}',
                'body 1 MiB' => '{"a":"' . str_repeat('x', 1048576) . '"}',
                'truncated' => substr($good, 0, max(1, intdiv(strlen($good), 2))),
                'not json' => "x' OR 1=1 -- ",
                'json null' => 'null',
                'json scalar' => '"just a string"',
                'json list' => '[1,2,3]',
                'big numbers' => '{"id":9223372036854775808,"n":1e999,"m":-9223372036854775809,"z":99999999999999999999999999}',
                'bom' => "\xEF\xBB\xBF" . $good,
                'lone surrogate' => '{"a":"\ud800"}',
                'invalid utf8 key' => "{\"\xC3\x28\":1}",
                'empty body' => '',
            ];
            foreach ($cases as $label => $raw) {
                $this->fire($id, "$label", $path, $query, $raw);
                $this->checkBudget();
            }
        }
        $this->finish('structural');
    }

    /** `sort` and every other enum member: a value outside the enum is refused, never answered 2xx. */
    public function testValuesOutsideAnEnumAreRefused(): void
    {
        $seen = 0;
        foreach ($this->ops as $id => $op) {
            $route = $op['route'];
            $path = $this->pathFor($op);
            $query = $this->baselineQuery($route);
            foreach (InjectionFuzz::members($route['query'] ?? []) as [$p, $node]) {
                if (!isset($node['enum']) || ($node['type'] ?? '') !== 'string') {
                    continue;
                }
                foreach (['zz_not_in_enum', "x' OR 1=1 -- ", 'SORT'] as $v) {
                    $r = $this->fire($id, "enum {$p[0]}=$v", $path, [$p[0] => $v] + $query, null);
                    $seen++;
                    if ($r->status >= 200 && $r->status < 300) {
                        $this->failures[] = "$id: query {$p[0]}=" . json_encode($v) . ' outside the enum answered ' . $r->status;
                    }
                }
            }
        }
        $this->assertGreaterThan(20, $seen, 'the enum members were found');
        $this->finish('enum');
    }

    /** Look-alike and combining characters in usernames and search text never fail, and never collide with another name. */
    public function testUnicodeLookalikesInUsernamesAndSearchText(): void
    {
        $names = ["\u{0430}dmin", "adm\u{0131}n", "a\u{0301}dmin", "\u{FF41}dmin", "ad\u{200B}min", "ADMIN\u{202E}", "ad\u{0000}min", "\u{1F600}"];
        $search = [];
        foreach ($this->ops as $id => $op) {
            foreach ($op['route']['query']['properties'] ?? [] as $name => $node) {
                if (($node['type'] ?? '') === 'string' && in_array($name, ['q', 'username', 'search', 'name', 'persona', 'text'], true)) {
                    $search[] = [$id, $name];
                }
            }
        }
        $this->assertNotSame([], $search, 'there are search and username query members');
        foreach ($search as [$id, $name]) {
            $op = $this->ops[$id];
            $path = $this->pathFor($op);
            foreach ($names as $v) {
                $this->fire($id, "$name lookalike " . bin2hex($v), $path, [$name => $v] + $this->baselineQuery($op['route']), null);
            }
        }
        $this->finish('unicode');
    }

    /** Uploads: SVG, a polyglot, a JPEG with GPS EXIF and a PDF without its header, for every multipart route. */
    public function testUploadsOfEveryMultipartRoute(): void
    {
        $svg = self::svg();
        $polyglot = self::polyglot();
        $exif = self::jpegWithExif();
        $fakePdf = "PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n<script>alert(1)</script>\n%%EOF\n";
        $media = '/^set(?:(?<kind>Heraldry|Banner)@(?<entity>\w+)|PlayerImage)$/';
        $n = 0;
        foreach ($this->ops as $id => $op) {
            if (!in_array('multipart/form-data', $op['route']['body_types'] ?? [], true)) {
                continue;
            }
            $n++;
            $key = $this->keyFor($op['route']);
            $path = $this->pathFor($op);
            $isMedia = preg_match($media, $id, $m) === 1;
            $entity = $isMedia ? $m['entity'] ?? 'player' : '';
            $kind = $isMedia ? strtolower($m['kind'] ?? 'image') : '';
            $send = function (string $bytes, string $type) use ($op, $key, $path): Response {
                $this->limits->reset();
                $r = $op['method'] === 'POST'
                    ? $this->phpUpload($path, $bytes, $key)
                    : $this->upload($op['method'], $path, $bytes, $this->w->admin, [], ['key' => $key], $type);
                $this->record($r, 'upload');
                return $r;
            };

            $r = $send($svg, 'image/svg+xml');
            $this->check($id, 'svg', $r);
            $this->assertContains($r->status, [400, 413, 415, 422], "$id: an SVG is refused, got {$r->status} " . (string) $r->body . $this->logTail());

            $r = $send($fakePdf, 'application/pdf');
            $this->check($id, 'pdf without header', $r);
            $this->assertContains($r->status, [400, 413, 415, 422], "$id: a PDF without %PDF- is refused, got {$r->status} " . (string) $r->body . $this->logTail());

            $r = $send($polyglot, 'image/png');
            $this->check($id, 'polyglot', $r);
            $r2 = $send($exif, 'image/jpeg');
            $this->check($id, 'gps exif', $r2);
            if ($isMedia && $r2->status < 300) {
                $eid = $this->ids[$entity];
                $this->assertFalse($this->filesContain($kind, $entity, $eid, 'W14MARKER'), "$id: the stored copy carries no GPS");
                $this->assertFalse($this->filesContain($kind, $entity, $eid, 'Exif'), "$id: the stored copy carries no EXIF");
            }
            if ($isMedia && $r->status < 300) {
                $eid = $this->ids[$entity];
                $this->assertFalse($this->filesContain($kind, $entity, $eid, 'w14polyglot'), "$id: the polyglot payload is gone");
                $this->assertFalse($this->filesContain($kind, $entity, $eid, '<?php'), "$id: no PHP in the stored copy");
            }
            // empty file, a truncated header, and a name-only part
            $this->check($id, 'empty file', $send('', 'image/png'));
            $this->check($id, 'png header only', $send("\x89PNG\r\n\x1a\n", 'image/png'));
            $this->check($id, 'garbage as jpeg', $send("\xFF\xD8\xFF\xE0" . str_repeat("\x00", 40), 'image/jpeg'));
        }
        $this->assertGreaterThan(10, $n, 'the multipart routes were found');
        $this->finish('uploads');
    }

    /** A POST upload as PHP hands it to the kernel: the part is already a temporary file in `$_FILES`, the body is empty. */
    private function phpUpload(string $path, string $bytes, array $key): Response
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'h04up');
        $this->tmpFiles[] = $tmp;
        file_put_contents($tmp, $bytes);
        $headers = [
            'x-ork-client' => $this->client, 'content-type' => 'multipart/form-data; boundary=h04test', 'content-length' => (string) strlen($bytes),
            'x-ork-key' => $this->seedKey($key)['key'], 'authorization' => 'Bearer ' . $this->sessions->seedSession($this->w->admin),
        ];
        $files = ['file' => ['name' => 'x.bin', 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)]];
        $request = new \Ork\Api\Kernel\Request('POST', $path, [], $headers, '', $files, '127.0.0.1', \Ork\Api\Kernel\Request::newRequestId());
        \Ork\Api\Policy\PolicySupport::useFacts(null);
        $this->limits->reset();
        try {
            return $this->kernel()->handle($request);
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_audit WHERE request_id = ?')->execute([$request->requestId]);
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // The sweep

    /**
     * @param callable(array):bool $wants which member nodes this sweep covers
     * @param array<string,mixed>  $corpus
     */
    private function sweep(callable $wants, array $corpus, string $what): void
    {
        foreach ($this->ops as $id => $op) {
            $route = $op['route'];
            $query = $this->baselineQuery($route);
            $json = in_array('application/json', $route['body_types'] ?? [], true) && is_array($route['body'] ?? null);
            $body = $json ? ($this->baselineBody($route) ?? []) : null;

            // path members
            foreach ($route['params']['properties'] ?? [] as $name => $node) {
                if (!$wants($node)) {
                    continue;
                }
                foreach ($corpus as $label => $value) {
                    if (is_array($value)) {
                        continue; // a path segment is always a string
                    }
                    $text = $value instanceof InjectionRaw ? $value->text : (string) $value;
                    $path = $this->pathFor($op, [$name => rawurlencode($text)]);
                    $r = $this->fire($id, "path $name: $label", $path, $query, $body === null ? null : InjectionFuzz::encode($body));
                    $this->expectEnumRefusal($id, $node, $value, $r, "path $name");
                }
                $this->checkBudget();
            }
            $path = $this->pathFor($op);

            // query members
            foreach (InjectionFuzz::members($route['query'] ?? []) as [$p, $node]) {
                if (!$wants($node)) {
                    continue;
                }
                foreach ($corpus as $label => $value) {
                    $r = $this->fire($id, "query {$p[0]}: $label", $path, [$p[0] => InjectionFuzz::queryValue($value)] + $query, $body === null ? null : InjectionFuzz::encode($body));
                    $this->expectEnumRefusal($id, $node, $value, $r, "query {$p[0]}");
                }
                $this->checkBudget();
            }

            // body members
            if ($body !== null) {
                foreach (InjectionFuzz::members($route['body']) as [$p, $node]) {
                    if (!$wants($node)) {
                        continue;
                    }
                    foreach ($corpus as $label => $value) {
                        $doc = InjectionFuzz::setPath($body, $p, $value);
                        $r = $this->fire($id, 'body ' . implode('.', $p) . ": $label", $path, $query, InjectionFuzz::encode($doc));
                        $this->expectEnumRefusal($id, $node, $value, $r, 'body ' . implode('.', $p));
                    }
                    $this->checkBudget();
                }
            }
        }
        $this->finish($what);
    }

    /** A plain string outside a member's enum is a 4xx, never a success. */
    private function expectEnumRefusal(string $id, array $node, mixed $value, Response $r, string $where): void
    {
        if (isset($node['enum']) && is_string($value) && !in_array($value, $node['enum'], true) && $r->status >= 200 && $r->status < 300) {
            $this->failures[] = "$id: $where=" . json_encode($value) . ' is outside the enum and answered ' . $r->status;
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Requests

    /** One request through the kernel as the fixture's global admin; checked and counted. */
    private function fire(string $id, string $label, string $path, array $query, ?string $rawBody): Response
    {
        $op = $this->ops[$id];
        $route = $op['route'];
        $headers = [];
        if (($route['idempotency'] ?? 'none') !== 'none') {
            $headers['Idempotency-Key'] = 'h04-' . bin2hex(random_bytes(10));
        }
        if (!empty($route['if_match'])) {
            $headers['If-Match'] = '"h04"';
        }
        $key = $this->keyFor($route);
        for ($try = 0; $try < 2; $try++) {
            $headers['Authorization'] = 'Bearer ' . $this->token($id, $try > 0);
            $this->limits->reset();
            $opts = ['key' => $key, 'query' => $query, 'headers' => $headers];
            if ($rawBody !== null) {
                $opts['body'] = $rawBody;
            }
            try {
                $r = $this->call($op['method'], $path, $opts);
            } catch (\Throwable $e) {
                $this->failures[] = "$id [$label]: exception escaped the kernel: " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
                return new Response(599, [], '');
            }
            // a fuzzed request that ends the actor's own session (DELETE /me/sessions) is retried once with a new one
            if ($r->status !== 401 || $try === 1) {
                break;
            }
        }
        $this->record($r, $id);
        $this->check($id, $label, $r);
        return $r;
    }

    /** A secret key with the route's scope, and the admin scopes a global admin's writes need (the actor is the fixture admin). */
    private function keyFor(array $route): array
    {
        $scope = (string) $route['scope'];
        return ['key_type' => 'secret', 'scopes' => array_values(array_unique([$scope === 'public' ? 'players:read' : $scope, 'admin:read', 'admin:write']))];
    }

    private function token(string $id, bool $fresh): string
    {
        if ($fresh || !isset($this->tokens[$id])) {
            $this->tokens[$id] = $this->sessions->seedSession($this->w->admin);
        }
        return $this->tokens[$id];
    }

    private function record(Response $r, string $id): void
    {
        $this->sent++;
        $this->attempted[$id] = true;
        $this->stats[$r->status] = ($this->stats[$r->status] ?? 0) + 1;
        if ($r->status !== 401 && $r->status !== 403) {
            $this->reached[$id] = ($this->reached[$id] ?? 0) + 1;
        }
    }

    /** The three checks every response gets: no 5xx, no database error recorded, no database wording in the body. */
    private function check(string $id, string $label, Response $r): void
    {
        $where = "$id [$label]";
        if ($r->status === 503 && $this->isDocumentedUnconfiguredFeature($id, $r)) {
            // Feature not configured on this server (no Maps key in the test env): a deliberate, documented answer, not a leak.
        } elseif ($r->status >= 500) {
            $this->failures[] = "$where: HTTP {$r->status} " . substr((string) $r->body, 0, 300) . $this->logTail();
        }
        foreach ($this->tap->drain() as $e) {
            $this->failures[] = "$where: database error recorded: " . substr($e, 0, 400);
        }
        $body = (string) $r->body;
        if ($body !== '' && $id !== 'getOpenapiDocument' && !str_contains($this->header($r, 'Content-Type'), 'yaml')) {
            $hit = InjectionFuzz::leak($body);
            if ($hit !== null) {
                $this->failures[] = "$where: response carries '$hit': " . substr($body, 0, 300);
            }
        }
    }

    /**
     * getGeocode answers 503 'unavailable: Address lookup is not configured on this server.' when no Maps key is set. The
     * allowance is exactly that operation, that status and that problem code with its documented detail; anything else 5xx fails.
     */
    private function isDocumentedUnconfiguredFeature(string $id, Response $r): bool
    {
        if ($id !== 'getGeocode') {
            return false;
        }
        $j = json_decode((string) $r->body, true);
        $code = is_array($j) ? ($j['code'] ?? $j['error']['code'] ?? null) : null;
        $detail = is_array($j) ? (string) ($j['detail'] ?? $j['error']['detail'] ?? '') : '';
        return $code === 'unavailable' && $detail === 'Address lookup is not configured on this server.';
    }

    private function logTail(): string
    {
        $log = is_file($this->errorLog) ? (string) file_get_contents($this->errorLog) : '';
        if ($log === '') {
            return '';
        }
        $lines = array_slice(array_filter(explode("\n", $log)), -3);
        file_put_contents($this->errorLog, '');
        return ' | log: ' . substr(implode(' // ', $lines), 0, 500);
    }

    private function checkBudget(): void
    {
        $limit = (float) (getenv('INJECTION_BUDGET_SECONDS') ?: 270);
        if (microtime(true) - self::$suiteStart > $limit) {
            $this->failures[] = 'time budget of ' . $limit . ' s exceeded after ' . $this->sent . ' requests';
            $this->finish('budget');
        }
    }

    private function finish(string $what): void
    {
        ksort($this->stats);
        $unreached = array_keys(array_filter($this->attempted, fn (bool $v, string $id): bool => ($this->reached[$id] ?? 0) === 0 && isset($this->ops[$id]), ARRAY_FILTER_USE_BOTH));
        fwrite(STDERR, sprintf(
            "\n[H-04 %s] %d requests in %.0f s; statuses %s; %d failures; routes (of those tried) never past auth/policy: %d%s\n",
            $what,
            $this->sent,
            microtime(true) - $this->started,
            json_encode($this->stats),
            count($this->failures),
            count($unreached),
            $unreached === [] || $what === 'enum' ? '' : ' (' . implode(',', array_slice($unreached, 0, 60)) . ')'
        ));
        $this->assertSame([], array_slice($this->failures, 0, 40), count($this->failures) . ' failures (first 40)');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Baseline requests

    /** The concrete path of an operation; $override replaces named (already encoded) segments. */
    private function pathFor(array $op, array $override = []): string
    {
        $params = $op['route']['params']['properties'] ?? [];
        $get = $op['method'] === 'GET';

        return (string) preg_replace_callback('/\{([a-z0-9_]+)\}/', function (array $m) use ($op, $params, $override, $get): string {
            $name = $m[1];
            if (isset($override[$name])) {
                return (string) $override[$name];
            }
            $node = $params[$name] ?? ['type' => 'integer'];
            $name = RouteSampler::idName($op['route'], $name);
            if ($name === 'occurrence_id') {
                return (string) $this->occurrence;
            }
            if (($node['type'] ?? '') === 'integer' && $get && !isset($this->ids[preg_replace('/_id$/', '', $name)])) {
                $real = $this->realId($name);
                if ($real !== null) {
                    return (string) $real;
                }
            }
            return rawurlencode((string) InjectionFuzz::baseline($node, $name, $this->ids, $this->validator, $this->day));
        }, $op['template']);
    }

    /** The smallest existing id of an entity, for read-only routes (null when the table is unknown). */
    private function realId(string $name): ?int
    {
        if (array_key_exists($name, $this->realIds)) {
            return $this->realIds[$name];
        }
        $table = preg_replace('/_id$/', '', $name);
        $found = null;
        if (preg_match('/^[a-z_]+$/', $table) === 1) {
            try {
                $v = $this->pdo->query('SELECT MIN(`' . $name . '`) FROM `' . DB_PREFIX . $table . '`')->fetchColumn();
                $found = $v === null || $v === false ? null : (int) $v;
            } catch (\Throwable) {
                $found = null;
            }
        }
        return $this->realIds[$name] = $found;
    }

    /** @return array<string,mixed> the required query members, typed (queryValue() makes them strings) */
    private function baselineQuery(array $route): array
    {
        $out = [];
        $q = $route['query'] ?? [];
        foreach ($q['required'] ?? [] as $name) {
            $v = InjectionFuzz::baseline($q['properties'][$name] ?? ['type' => 'string'], (string) $name, $this->ids, $this->validator, $this->day);
            if ($v !== null) {
                $out[$name] = InjectionFuzz::queryValue($v);
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null the required body members, or null when the route takes no JSON body */
    private function baselineBody(array $route): ?array
    {
        if (!is_array($route['body'] ?? null) || !in_array('application/json', $route['body_types'] ?? [], true)) {
            return null;
        }
        $b = InjectionFuzz::baseline($route['body'], 'body', $this->ids, $this->validator, $this->day);
        return is_array($b) ? $b : [];
    }
}
