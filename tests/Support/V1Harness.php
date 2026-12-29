<?php

declare(strict_types=1);

/**
 * V-01 v1 characterization harness.
 *
 * Runs the v1 JSON-RPC bridge (`JsonServer::RunServer`, configured exactly as
 * `orkservice/Json/index.php` configures it) and the JSONService endpoints
 * (`JSONService::Service` with each entry file's registrations) in-process with
 * a faked `$_GET`/`$_POST`/`$_REQUEST`, and captures the raw body.
 *
 * PHP's CLI SAPI never records headers (`headers_list()` is always empty), so
 * headers and the HTTP status are captured by `http()`, which runs the real
 * entry file under `php-cgi` against the same test database.
 *
 * Recorded envelopes live in `tests/fixtures/v1/<name>.json`. Volatile values
 * (ids of rows the test created, tokens, the run tag, timestamps) are masked
 * before comparison. Re-record with `V1_CHARACTERIZE_RECORD=1`; review the diff
 * for personal data before committing (fixture players only).
 *
 * This file only observes v1. It must never change v1 behaviour.
 */
final class V1Harness
{
    /** JSONService entry directories and their registration files. */
    public const SERVICES = [
        'Search' => 'orkservice/Search/SearchService.registration.php',
        'Live' => 'orkservice/Live/LiveService.registration.php',
        'Weather' => 'orkservice/Weather/WeatherService.registration.php',
        'EraPhoenice' => 'orkservice/EraPhoenice/EraPhoeniceService.registration.php',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * The bridge whitelist, read from the live entry file so the harness can
     * never drift from what production constructs.
     *
     * @return list<string>
     */
    public static function whitelist(): array
    {
        $src = (string)file_get_contents(self::root() . '/orkservice/Json/index.php');
        if (!preg_match('/new\s+JsonServer\(\s*array\(\s*(.*?)\)\s*\)\s*;/s', $src, $m)) {
            throw new RuntimeException('JsonServer whitelist not found in orkservice/Json/index.php');
        }
        preg_match_all("/'([A-Za-z0-9_]+)'/", $m[1], $names);
        return $names[1];
    }

    /**
     * One bridge request, in-process.
     *
     * @param array<string,mixed> $params query (GET) or form body (POST) parameters
     * @param array{method?:string, trace?:string, server?:array<string,string>, whitelist?:list<string>} $opts
     * @return array{body:string, json:mixed, threw:?string}
     */
    public static function bridge(array $params, array $opts = []): array
    {
        return self::sandboxed($params, $opts, static function () use ($opts): void {
            $J = new JsonServer($opts['whitelist'] ?? self::whitelist());
            if (isset($opts['trace'])) {
                $J->TRACE = $opts['trace'];
            }
            $J->RunServer();
        });
    }

    /**
     * One JSONService request, in-process. `$service` is the entry directory
     * (`Search`, `Live`, `Weather`, `EraPhoenice`); `Action` goes in `$get`.
     *
     * @param array<string,mixed> $get
     * @param array<string,mixed> $post
     * @return array{body:string, json:mixed, threw:?string}
     */
    public static function service(string $service, array $get, array $post = []): array
    {
        $file = self::root() . '/' . self::SERVICES[$service];
        $opts = ['method' => $post === [] ? 'GET' : 'POST', 'get' => $get, 'post' => $post];
        return self::sandboxed($get + $post, $opts, static function () use ($file): void {
            $server = self::registered($file);
            $server->Service();
        });
    }

    /** A JSONService with one entry file's registrations, as the entry file builds it. */
    public static function registered(string $file): JSONService
    {
        $server = new JSONService();
        require $file;
        return $server;
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $opts
     * @return array{body:string, json:mixed, threw:?string}
     */
    private static function sandboxed(array $params, array $opts, callable $run): array
    {
        $saved = [$_GET, $_POST, $_REQUEST, $_SERVER, $_SESSION ?? null, Ork3::$Lib->Request ?? null];
        $method = strtoupper($opts['method'] ?? 'GET');
        if (isset($opts['get']) || isset($opts['post'])) {
            $_GET = $opts['get'] ?? [];
            $_POST = $opts['post'] ?? [];
        } else {
            $_GET = $method === 'GET' ? $params : [];
            $_POST = $method === 'GET' ? [] : $params;
        }
        $_REQUEST = $_GET + $_POST;
        $_SERVER['REQUEST_METHOD'] = $method;
        foreach ($opts['server'] ?? [] as $k => $v) {
            $_SERVER[$k] = $v;
        }
        $_SESSION = [];

        // orkservice/svcutil.php: production runs with nothing reported.
        $level = error_reporting(0);
        $depth = ob_get_level();
        ob_start();
        $threw = null;
        try {
            $run();
        } catch (Throwable $e) {
            // Without file paths and line numbers: records must not move when v1 code is edited.
            $threw = get_class($e) . ': ' . preg_replace('/ (?:called )?in \S+ on line \d+/', '', $e->getMessage());
        } finally {
            $body = '';
            while (ob_get_level() > $depth) {
                $body = (string)ob_get_clean() . $body;
            }
            error_reporting($level);
            [$_GET, $_POST, $_REQUEST, $_SERVER, $session, $request] = $saved;
            if ($session === null) {
                unset($_SESSION);
            } else {
                $_SESSION = $session;
            }
            if (isset(Ork3::$Lib)) {
                Ork3::$Lib->Request = $request;
            }
        }
        $json = json_decode($body, true);
        return ['body' => $body, 'json' => ($body !== '' && json_last_error() === JSON_ERROR_NONE) ? $json : null, 'threw' => $threw];
    }

    /** Whether the php-cgi binary used by http() is available. */
    public static function cgiAvailable(): bool
    {
        return self::cgiBinary() !== null;
    }

    private static function cgiBinary(): ?string
    {
        $bin = getenv('V1_PHP_CGI') ?: trim((string)shell_exec('command -v php-cgi 2>/dev/null'));
        return $bin !== '' && is_executable($bin) ? $bin : null;
    }

    /**
     * One request through a real entry file under php-cgi, to observe the
     * HTTP status line and headers the CLI SAPI cannot record.
     *
     * @param string $entry entry file relative to the repository root
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public static function http(string $entry, string $query, string $method = 'GET', string $body = '', array $extraEnv = []): array
    {
        $bin = self::cgiBinary();
        if ($bin === null) {
            throw new RuntimeException('php-cgi not available');
        }
        $script = self::root() . '/' . $entry;
        $prepend = sys_get_temp_dir() . '/v1-harness-prepend.php';
        if (!is_file($prepend)) {
            // Host php has no memcached extension; tests/bootstrap.php stubs it the same way.
            file_put_contents($prepend, "<?php\nif (!class_exists('Memcached', false)) { class Memcached {"
                . " function addServer(\$h, \$p) { return true; } function get(\$k) { return false; }"
                . " function set(\$k, \$v, \$e = 0) { return true; } function delete(\$k) { return true; }"
                . " function add(\$k, \$v, \$e = 0) { return true; } function increment(\$k, \$o = 1) { return false; }"
                . " function decrement(\$k, \$o = 1) { return false; } function getStats() { return []; } } }\n");
        }
        $env = [
            'ENVIRONMENT' => 'TEST',
            'REDIRECT_STATUS' => '200',
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SCRIPT_FILENAME' => $script,
            'SCRIPT_NAME' => '/' . $entry,
            'REQUEST_METHOD' => $method,
            'QUERY_STRING' => $query,
            'HTTP_HOST' => 'localhost',
            'PATH' => (string)getenv('PATH'),
        ];
        foreach (['ORK3_TEST_DB_HOST', 'ORK3_TEST_DB_PORT'] as $k) {
            if (getenv($k) !== false) {
                $env[$k] = (string)getenv($k);
            }
        }
        // V1_OUTPUT_BUFFERING is an ini override, not an environment value: 0
        // makes the first echo send the headers, as on a server without php.ini's 4096.
        $ini = ['-d', 'display_errors=stderr', '-d', 'auto_prepend_file=' . $prepend];
        if (isset($extraEnv['V1_OUTPUT_BUFFERING'])) {
            $ini = [...$ini, '-d', 'output_buffering=' . (int)$extraEnv['V1_OUTPUT_BUFFERING']];
            unset($extraEnv['V1_OUTPUT_BUFFERING']);
        }
        $env = $extraEnv + $env;
        if ($method !== 'GET') {
            $env['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
            $env['CONTENT_LENGTH'] = (string)strlen($body);
        }
        $proc = proc_open(
            [$bin, ...$ini],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
            $pipes,
            dirname($script),
            $env
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('php-cgi did not start');
        }
        fwrite($pipes[0], $body);
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);

        $split = strpos($out, "\r\n\r\n");
        $head = $split === false ? $out : substr($out, 0, $split);
        $payload = $split === false ? '' : substr($out, $split + 4);
        $headers = [];
        foreach (preg_split('/\r\n/', $head) ?: [] as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }
        $status = isset($headers['status']) ? (int)$headers['status'] : 200;
        unset($headers['status'], $headers['x-powered-by']);
        ksort($headers);
        return ['status' => $status, 'headers' => $headers, 'body' => $payload];
    }

    /**
     * Mask volatile values. `ids` maps fixture row ids to names: an integer (or
     * digit string) equal to one becomes `{int:name}` (`{str:name}`), keeping
     * the JSON type on record. `strings` are replaced inside every string.
     * `volatile` names keys whose values always become `{volatile}`.
     *
     * @param array{ids?:array<int,string>, strings?:array<string,string>, volatile?:list<string>} $subs
     */
    public static function mask(mixed $data, array $subs): mixed
    {
        $ids = $subs['ids'] ?? [];
        $strings = $subs['strings'] ?? [];
        uksort($strings, static fn ($a, $b) => strlen((string)$b) <=> strlen((string)$a));
        $volatile = array_flip($subs['volatile'] ?? []);
        $walk = static function (mixed $v, int|string|null $key) use (&$walk, $ids, $strings, $volatile): mixed {
            if ($key !== null && isset($volatile[(string)$key])) {
                return '{volatile}';
            }
            if (is_array($v)) {
                $out = [];
                $isList = array_is_list($v);
                foreach ($v as $k => $item) {
                    $nk = $k;
                    if (!$isList) {
                        if ((is_int($k) || ctype_digit((string)$k)) && isset($ids[(int)$k])) {
                            $nk = '{key:' . $ids[(int)$k] . '}';
                        } elseif (is_string($k) && $strings !== []) {
                            $nk = strtr($k, $strings);
                        }
                    }
                    $out[$nk] = $walk($item, $k);
                }
                return $out;
            }
            if (is_int($v) && isset($ids[$v])) {
                return '{int:' . $ids[$v] . '}';
            }
            if (is_string($v)) {
                if (ctype_digit($v) && $v !== '' && $v[0] !== '0' && isset($ids[(int)$v])) {
                    return '{str:' . $ids[(int)$v] . '}';
                }
                $v = $strings === [] ? $v : strtr($v, $strings);
                // Ids inside text (image URLs, "Detail" texts) and the
                // time()-based cache-buster on image URLs.
                if ($ids !== [] && preg_match('/\d{4,}/', $v)) {
                    $v = (string)preg_replace_callback('/(?<!\d)\d{4,}(?!\d)/', static fn (array $m) => isset($ids[(int)$m[0]]) && $m[0][0] !== '0' ? '{id:' . $ids[(int)$m[0]] . '}' : $m[0], $v);
                }
                return (string)preg_replace('/(\.(?:jpg|jpeg|png|gif|webp))\?\d{9,}/', '$1?{time}', $v);
            }
            return $v;
        };
        return $walk($data, null);
    }

    /**
     * Structure only, for responses over shared, changing data (all kingdoms,
     * officer lists, live feeds): object keys and scalar types to $depth
     * levels; a list is `<list>` and an id-keyed map `<map>` whatever their
     * rows, so other agents' rows can never change the record. With $rows, a
     * non-empty list of objects also records its first row's keys (built by
     * code, so stable), but not their types (which follow the data).
     */
    public static function outline(mixed $v, int $depth = 3, bool $rows = false): mixed
    {
        if (is_array($v)) {
            if (array_is_list($v)) {
                return $rows && $v !== [] && is_array($v[0]) && !array_is_list($v[0]) ? ['<list of rows with keys>' => array_keys($v[0])] : '<list>';
            }
            $keys = array_keys($v);
            if (count(array_filter($keys, static fn ($k) => is_int($k) || ctype_digit((string)$k))) === count($keys)) {
                return '<map>';
            }
            if ($depth === 0) {
                return '<object>';
            }
            $out = [];
            foreach ($v as $k => $item) {
                $out[$k] = self::outline($item, $depth - 1, $rows);
            }
            return $out;
        }
        return '<' . get_debug_type($v) . '>';
    }

    /**
     * Compare (or, with V1_CHARACTERIZE_RECORD=1, write) a recorded envelope.
     * Returns the expected and actual pretty JSON for assertSame.
     *
     * @return array{0:string,1:string}
     */
    public static function fixture(string $name, mixed $record): array
    {
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
            throw new InvalidArgumentException("bad fixture name $name");
        }
        $path = self::root() . '/tests/fixtures/v1/' . $name . '.json';
        $actual = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n";
        if (getenv('V1_CHARACTERIZE_RECORD') === '1') {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0775, true);
            }
            file_put_contents($path, $actual);
        }
        $expected = is_file($path) ? (string)file_get_contents($path) : "(no fixture $name.json; record with V1_CHARACTERIZE_RECORD=1)\n";
        return [$expected, $actual];
    }
}

/**
 * The fixture world the characterization suites call v1 against. Every name,
 * email and username is generated (no personal data). Two kingdoms:
 *
 * - the read kingdom (`kingdom`/`park`): officer, member, a unit, an event,
 *   attendance and awards; read cases only, so their records never depend on
 *   the order the write cases ran in;
 * - the write kingdom (`writeKingdom`/`writePark`): the clerk (create rights)
 *   and the subject player every write case changes.
 *
 * Every row is removed by cleanup(). Ids reach V1Harness::mask() by name.
 */
final class V1CharacterizationWorld
{
    public const DATE = '2025-03-15';
    public const PASSWORD = 'V1c-Fixture-Pass-9';

    public ApiFactsFixture $fx;
    public PDO $pdo;
    /** Upper-case run marker, e.g. V1C0A1B2C3D; lower-cased in usernames and emails. */
    public string $tag;
    public int $kingdom;
    public int $park;
    public int $writeKingdom;
    public int $writePark;
    public int $officer;
    public int $member;
    public int $clerk;
    public int $subject;
    public int $event;
    public int $detail;
    public int $attendance;
    public int $eventAttendance;
    public int $recentAttendance;
    public int $award;
    public int $paragonAward;
    public int $kingdomAward;
    public int $paragonKingdomAward;
    public int $parkday;
    public int $unit;
    public int $unitMember;
    public int $authorization;
    public int $clerkAuthorization;
    public int $kingdomOfficer;
    public int $parkOfficer;
    public string $officerToken;
    public string $memberToken;
    public string $clerkToken;
    public string $memberUser;
    /** @var array<int,string> ids of rows a test or a v1 call created */
    public array $extraIds = [];
    /** @var array<string,string> */
    public array $extraStrings = [];
    /** @var list<string> credential keys to remove */
    private array $credentials = [];

    public static function create(): self
    {
        $w = new self();
        $w->fx = ApiFactsFixture::create();
        $w->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $w->tag = 'V1C' . strtoupper(bin2hex(random_bytes(4)));
        $w->build();
        return $w;
    }

    private function build(): void
    {
        $t = $this->tag;
        $fx = $this->fx;
        $this->kingdom = $fx->insert('kingdom', ['name' => "$t Kingdom", 'abbreviation' => 'VK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "$t Park", 'abbreviation' => 'VP', 'active' => 'Active', 'city' => 'Fixtureville', 'province' => 'Testshire']);
        $this->writeKingdom = $fx->insert('kingdom', ['name' => "$t Writes", 'abbreviation' => 'VW', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->writePark = $fx->insert('park', ['kingdom_id' => $this->writeKingdom, 'name' => "$t Write Park", 'abbreviation' => 'WP', 'active' => 'Active']);

        $this->officer = $this->player('Officer');
        $this->member = $this->player('Member');
        $this->clerk = $this->player('Clerk', ['park_id' => $this->writePark, 'kingdom_id' => $this->writeKingdom]);
        $this->subject = $this->player('Subject', ['park_id' => $this->writePark, 'kingdom_id' => $this->writeKingdom]);

        $this->authorization = $fx->insert('authorization', ['mundane_id' => $this->officer, 'kingdom_id' => $this->kingdom, 'park_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'create']);
        $this->clerkAuthorization = $fx->insert('authorization', ['mundane_id' => $this->clerk, 'kingdom_id' => $this->writeKingdom, 'park_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'create']);
        $this->kingdomOfficer = $fx->insert('officer', ['kingdom_id' => $this->kingdom, 'park_id' => 0, 'mundane_id' => $this->officer, 'role' => 'Monarch', 'system' => 0, 'authorization_id' => $this->authorization]);
        $this->parkOfficer = $fx->insert('officer', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => $this->officer, 'role' => 'Monarch', 'system' => 0, 'authorization_id' => 0]);

        $this->officerToken = $this->token($this->officer);
        $this->memberToken = $this->token($this->member);
        $this->clerkToken = $this->token($this->clerk);

        $this->memberUser = strtolower($t) . 'member';
        $this->setPassword($this->member, $this->memberUser);

        $this->event = $fx->insert('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => 0, 'unit_id' => 0, 'name' => "$t Event", 'status' => 'published']);
        $this->detail = $fx->insert('event_calendardetail', [
            'event_id' => $this->event, 'at_park_id' => $this->park, 'current' => 1, 'price' => 5,
            'event_start' => self::DATE . ' 10:00:00', 'event_end' => self::DATE . ' 18:00:00',
            'description' => "$t description", 'city' => 'Fixtureville', 'province' => 'Testshire', 'country' => 'US',
        ]);
        $this->attendance = $this->attend($this->member, self::DATE);
        $this->eventAttendance = $this->attend($this->member, '2025-03-16', 5, $this->event, $this->detail);
        // RecentParkAttendees looks back 90 days from NOW().
        $this->recentAttendance = $this->attend($this->officer, (string)$this->pdo->query('SELECT CURDATE() - INTERVAL 1 DAY')->fetchColumn(), 4);

        $this->kingdomAward = $fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $this->awardId("name = 'Master Rose'"), 'name' => "$t Award"]);
        $this->award = $this->grant($this->kingdomAward, $this->awardId("name = 'Master Rose'"));
        $this->paragonKingdomAward = $fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $this->awardId("peerage = 'Paragon'"), 'name' => "$t Paragon"]);
        $this->paragonAward = $this->grant($this->paragonKingdomAward, $this->awardId("peerage = 'Paragon'"));

        $this->unit = $fx->insert('unit', ['type' => 'Company', 'name' => "$t Unit", 'description' => '', 'history' => '', 'url' => '', 'active' => 'Active']);
        $this->unitMember = $fx->insert('unit_mundane', ['unit_id' => $this->unit, 'mundane_id' => $this->member, 'role' => 'captain', 'title' => '', 'active' => 'Active']);

        // Far from every real park, so a nearby search finds only this one.
        $this->parkday = $fx->insert('parkday', [
            'park_id' => $this->park, 'recurrence' => 'weekly', 'week_day' => 'Saturday', 'time' => '11:00:00',
            'purpose' => 'park-day', 'description' => "$t day", 'latitude' => -54.28, 'longitude' => -36.5,
        ]);

        $ids = [];
        foreach (self::NAMES as $name) {
            $ids[] = $this->$name;
        }
        if (count($ids) !== count(array_unique($ids))) {
            throw new RuntimeException('V1 fixture ids collide across tables; rerun');
        }
    }

    private const NAMES = [
        'kingdom', 'park', 'writeKingdom', 'writePark', 'officer', 'member', 'clerk', 'subject', 'event', 'detail',
        'attendance', 'eventAttendance', 'recentAttendance', 'award', 'paragonAward', 'kingdomAward',
        'paragonKingdomAward', 'parkday', 'unit', 'unitMember', 'authorization', 'clerkAuthorization',
        'kingdomOfficer', 'parkOfficer',
    ];

    private function awardId(string $where): int
    {
        return (int)$this->pdo->query('SELECT award_id FROM ' . DB_PREFIX . "award WHERE $where ORDER BY award_id LIMIT 1")->fetchColumn();
    }

    private function grant(int $kingdomAward, int $awardId): int
    {
        return $this->fx->insert('awards', [
            'kingdomaward_id' => $kingdomAward, 'mundane_id' => $this->member, 'award_id' => $awardId,
            'rank' => 1, 'date' => self::DATE, 'given_by_id' => $this->officer, 'at_park_id' => $this->park,
            'at_kingdom_id' => $this->kingdom, 'at_event_id' => 0, 'by_whom_id' => $this->officer,
            'entered_at' => self::DATE . ' 12:00:00', 'park_id' => $this->park, 'kingdom_id' => $this->kingdom,
        ]);
    }

    /** A synthetic player (read park unless overridden). */
    public function player(string $role, array $overrides = []): int
    {
        $t = $this->tag;
        return $this->fx->insert('mundane', $overrides + [
            'username' => strtolower($t) . strtolower($role),
            'persona' => "$t $role",
            'given_name' => 'Fixture',
            'surname' => $role,
            'other_name' => '',
            'email' => strtolower($t) . '.' . strtolower($role) . '@example.invalid',
            'park_id' => $this->park,
            'kingdom_id' => $this->kingdom,
            'active' => 1,
            'suspended' => 0,
            'penalty_box' => 0,
            'restricted' => 0,
            'waivered' => 0,
            'password_expires' => '2030-01-01 00:00:00',
            'modified' => self::DATE . ' 00:00:00',
            'park_member_since' => '2020-01-01',
        ]);
    }

    public function attend(int $player, string $date, int $class = 1, int $event = 0, int $detail = 0, ?int $park = null): int
    {
        $ts = strtotime($date);
        $park ??= $this->park;
        return $this->fx->insert('attendance', [
            'mundane_id' => $player, 'class_id' => $class, 'date' => $date,
            'date_year' => (int)date('Y', $ts), 'date_month' => (int)date('n', $ts),
            'date_week3' => (int)date('W', $ts), 'date_week6' => (int)date('W', $ts),
            'park_id' => $park, 'kingdom_id' => $park === $this->park ? $this->kingdom : $this->writeKingdom,
            'event_id' => $event, 'event_calendardetail_id' => $detail,
            'credits' => 1, 'persona' => '', 'flavor' => '', 'note' => '', 'by_whom_id' => $this->officer,
            'entered_at' => $date . ' 12:00:00',
        ]);
    }

    private function setPassword(int $player, string $username): void
    {
        $salt = 'v1c' . bin2hex(random_bytes(8));
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET password_salt = ? WHERE mundane_id = ?')->execute([$salt, $player]);
        $secret = strtoupper($username) . self::PASSWORD;
        Authorization::SaltPassword($salt, $secret, time() + 2 * 365 * 86400);
        $this->credentials[] = Authorization::CryptStrip512(trim($salt) . trim($secret), $salt);
    }

    /** A fresh session token for a player (32 hex characters, the v1 length). */
    public function token(int $player): string
    {
        $token = bin2hex(random_bytes(16));
        $this->fx->session($player, $token);
        return $token;
    }

    /** @return array<int,string> */
    public function ids(): array
    {
        $ids = [];
        foreach (self::NAMES as $name) {
            $ids[$this->$name] = $name;
        }
        return $this->extraIds + $ids;
    }

    /** @return array{ids:array<int,string>, strings:array<string,string>, volatile:list<string>} */
    public function subs(array $volatile = []): array
    {
        return [
            'ids' => $this->ids(),
            'strings' => $this->extraStrings + [
                $this->officerToken => '{token:officer}',
                $this->memberToken => '{token:member}',
                $this->clerkToken => '{token:clerk}',
                $this->tag => '{TAG}',
                strtolower($this->tag) => '{tag}',
            ],
            'volatile' => $volatile,
        ];
    }

    public function cleanup(): void
    {
        $players = array_merge([$this->officer, $this->member, $this->clerk, $this->subject], array_keys(array_filter($this->extraIds, static fn ($w) => str_contains($w, 'player'))));
        $in = implode(',', array_map('intval', $players));
        // Rows v1 itself wrote for fixture players (sessions minted by Authorize).
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "session WHERE mundane_id IN ($in)");
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'attendance WHERE park_id IN (?, ?)')->execute([$this->park, $this->writePark]);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'idp_mailbox_challenge WHERE idp_user_id LIKE ?')->execute([strtolower($this->tag) . '%']);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'idp_auth WHERE idp_user_id LIKE ?')->execute([strtolower($this->tag) . '%']);
        foreach ($this->extraIds as $id => $what) {
            if (str_starts_with($what, 'created.player')) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ? AND park_id = ?')->execute([$id, $this->writePark]);
            }
        }
        foreach ($this->credentials as $key) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'credential WHERE `key` = ?')->execute([$key]);
        }
        $this->fx->cleanup();
    }
}
