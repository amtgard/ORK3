# Phase 1 — Foundation

Builds the shared kernel, the key system, session-token hashing at rest, the spec pipeline, the docs explorer, the two shared-shell edits and one fully worked reference resource. Nothing in Phases 2 and 3 starts until the review gate F-30 passes.

- Integration branch: `api-v2/phase-1` off `refactor/api-reconstruction`. Exception: F-31 is a single focused PR against `master` (it changes v1 too and ships on its own); the orchestrator merges `master` into the phase branch once it lands.
- 33 tasks (F-01 to F-33), 6 waves. Tasks inside a wave run in parallel, each in its own worktree; file ownership is exclusive per task.
- Model tier is Sonnet unless the task says Opus. Size is the expected changed lines including tests (vendored third-party files are not counted).
- Sub-tasks: a task larger than about five routes or 400 changed lines is dispatched as sequential sub-tasks `F-NN.1`, `F-NN.2`, … in the task's one worktree, each with its own commit and diff review (overview section 11). Each sub-task brief carries the whole task entry plus a line naming which part it does; sub-tasks never run in parallel and never change task ids or the dependency graph.
- The pre-flight scan of 2026-11-24 amended this file; the list of rulings and where each landed is at the end ("Pre-flight amendments").

## 1. Rules every task brief must repeat

1. Code under `orkservice/Api/` contains no SQL, no `$DB`, no `DB_PREFIX`, no `Ork3::$Lib->…->db`. This includes string literals and regular expressions: gate 1 (F-27) greps for `DB_PREFIX`, `SELECT `, `INSERT ` and `UPDATE `, so transport code never spells them out (F-08's sanitiser shows how). New SQL goes in the `system/lib/ork3/class.Api*.php` file the task owns, with bound parameters (`$DB->Clear(); $DB->name = $v; $DB->DataSet('… :name')`) or `(int)` casts. `mysql_real_escape_string` is forbidden (it is a no-op shim, `startup.php:11-14`).
2. Yapo gotchas apply to every domain class: `Clear()` before raw `Execute`/`DataSet`; `DataSet()` needs `->Next()`; assign `''` not `null`; a failed query does not return false, so check `SQLSTATE`; transactions are on `YapoMysql`; `lastInsertId() == 0` does not mean duplicate key, read back by the unique value.
3. Every public method on a new `system/lib/ork3/class.Api*.php` class has an underscore in its name (`find_by_prefix`). Constructors do no I/O.
4. Runtime code must parse and run on PHP 8.1: no `readonly class`, no DNF or standalone `true`/`false`/`null` types, no constants in traits, no `#[\SensitiveParameter]`. Readonly properties, enums, first-class callable syntax and `new` in attribute arguments are fine. Runtime code may not need the `intl` extension (the 8.1 images have none, `Dockerfile.prod:7`; `Normalizer` does not exist there); `iconv` and `mbstring` are available. Host PHP (8.5) has no `memcached` or `redis` extension: unit tests use `ArrayStore` or the `Memcached` stub in `tests/bootstrap.php`, and `composer` commands on the host need `--ignore-platform-req=ext-redis`.
5. Never edit, stage or commit `system/lib/ork3/class.Authorization.php`; the only exception is F-31, done by the procedure in its entry. Never add a class to the whitelist in `orkservice/Json/index.php`.
6. Stage explicit paths, run `git diff --cached`, never `git add -A`, never `git stash`. Commit with `ORK_API_SPEC_STAGE=0` once F-27 exists so generated files stay out of task branches.
7. Tests never log in as or reuse the sessions of `heraldsbridge` or `admin`. Use the public fixtures: `ApiSessionFixture::create()->seedSession(int $playerId): string` (digest-aware, created by F-15) and `ApiKeyFixture::create()->seedApiKey(array $overrides): array` (created by F-11). The `seedSession` methods inside the older fixtures under `tests/Support/` are `private` and cannot be called. V2 resource tests extend `tests/Support/ApiTestCase.php` (created by F-20).
8. UI work: `orkui/template/revised-frontend/` only (F-33 alone edits `orkui/template/default/default.theme`, a documented exception, overview D24); `.tpl` files are plain PHP; dark mode via `html[data-theme="dark"]` with existing `--ork-*` tokens; no native `confirm`/`alert`/`prompt`; tooltips `data-tip`; tables DataTables (`columnDefs` string targets are bare class names); player pickers use the `kn-ac-results` dropdown positioned with `tnPositionAcFixed()` in modals; dates human-readable (Flatpickr `altInput`). Key pages (F-22/F-23, F-32) and the explorer (F-26) load no third-party **script** (spec U18): they take DataTables and Flatpickr from the pinned copies F-33 vendors under `orkui/template/revised-frontend/script/vendor/` through `_key_page_vendor_assets.tpl`, never from `cdn.datatables.net` or `cdn.jsdelivr.net` as other house pages do. The shell's fonts and FontAwesome stylesheet are not scripts and stay.
9. Tool resolution in a worktree: `build.php`, `gates.sh` and the hook look for `vendor/` and `node_modules/.bin/redocly` under `ORK_API_TOOLS_ROOT` first, then the local checkout, then the main checkout. Every task brief sets `ORK_API_TOOLS_ROOT` to the phase worktree (`.worktrees/api-v2-phase-1`), where the orchestrator runs `composer install --ignore-platform-req=ext-redis` and `npm ci` after F-01 merges. The main checkout is on another branch and has neither swagger-php nor redocly.

## 2. Commands

| Purpose | Main checkout | Worktree `.worktrees/<wt>` |
|---|---|---|
| PHPUnit, one path | `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage <path>` | `ENVIRONMENT=TEST php "$ORK_API_TOOLS_ROOT"/vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory=<scratch> <path>` |
| PHPUnit, DB-free API suite | `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.api-unit.xml.dist --no-coverage` | same with `"$ORK_API_TOOLS_ROOT"/vendor/bin/phpunit` |
| Install tools (orchestrator, phase worktree, after F-01) | `composer install --ignore-platform-req=ext-redis` and `npm ci` | not run in task worktrees |
| PHP 8.1 syntax | `docker exec ork3-php8-app php -l /var/www/ork.amtgard.com/<file>` | `docker exec ork3-php8-app php -l /var/www/ork.amtgard.com/.worktrees/<wt>/<file>` |
| Build spec | `php tools/api-spec/build.php` | same (resolves tools through `ORK_API_TOOLS_ROOT`, rule 9) |
| Check spec | `php tools/api-spec/build.php --check` | same |
| Lint spec | `npx --no-install redocly lint orkservice/Api/spec/openapi.v2.json` | `"$ORK_API_TOOLS_ROOT"/node_modules/.bin/redocly lint orkservice/Api/spec/openapi.v2.json` (the task worktree has no `node_modules`) |
| Call the API before nginx is rebuilt | `curl -si 'http://localhost:19080/orkservice/Api/index.php?_path=/v2/ping'` | `curl -si 'http://localhost:19080/.worktrees/<wt>/orkservice/Api/index.php?_path=/v2/ping'` |
| Apply a migration | `docker exec -i ork3-php8-db mariadb -u root -proot ork < db-migrations/<file>.sql`, the same against the sandbox DB, then `php tools/ork-db/cli.php drift-check --strict` | same |

`_path` is a development fallback honoured only when `ENVIRONMENT` is `DEV` or `TEST` (read in `Request::fromGlobals`, F-03). Until F-20 wires the kernel, `index.php` is F-01's stub and answers a hard-coded JSON 404 for everything except `OPTIONS`. Do not run `bin/run-ork-db-checks.sh` (it redeploys the sandbox).

## 3. Interface contract

F-02 creates the files of 3.1 to 3.4 with exactly these signatures. Later tasks implement bodies and may add private members, but may not change a public signature without the orchestrator amending this section. The 3.5 domain classes are created by the domain tasks named there; their signatures are asserted by each task's own tests and re-checked at F-30. The compiled-schema shape in 3.13 is part of the contract.

### 3.1 HTTP primitives (`orkservice/Api/src/Kernel/`)

```php
namespace Ork\Api\Kernel;

final class Request
{
    public function __construct(
        public readonly string $method,      // upper-case
        public readonly string $path,        // e.g. "/v2/players/12", no query string
        public readonly array $query,        // raw
        public readonly array $headers,      // lower-case names => string
        public readonly string $rawBody,
        public readonly array $files,        // $_FILES shape
        public readonly string $clientIp,    // REMOTE_ADDR only
        public readonly string $requestId    // 26-char ULID
    ) {}
    public static function fromGlobals(): self; // path: REQUEST_URI minus a leading "/api", or `_path` in DEV/TEST only (F-03)
    public function header(string $name): ?string;
    public array $params = [];               // path params, cast and range-checked by the Router (F-04); never coerced again
    public array $input = ['query' => [], 'body' => []]; // validated input (F-05); 3.6 `query.<name>` / `body.<name>` read these halves
    public ?array $route = null;             // matched entry of routes.v2.php 'ops'
    public ?\Ork\Api\Auth\Principal $principal = null; // set by KeyAuth/BearerAuth (F-17); read by Cors, RateLimit, ScopeCheck, PolicyCheck, Context
    public mixed $body = null;               // parsed, unvalidated JSON body (BodyLimits, F-10); InputValidation validates it into $input['body']
    public array $queryCredentials = [];     // credential-like query names fromGlobals found (token, Token, key, x-ork-key); CredentialsInQuery throws the 400
}

final class Response
{
    public function __construct(public int $status, public array $headers = [], public ?string $body = null) {}
    public static function json(mixed $payload, int $status = 200, array $headers = []): self;
    public static function noContent(array $headers = []): self;
    public static function stream(string $contentType, callable $emit, array $headers = []): self;
    public function withHeader(string $name, string $value): self;
}

final class Problem extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,   // from ErrorCodes
        string $title,                       // exception message only (logs); never emitted
        public readonly ?string $detail = null,
        public readonly array $errors = [],  // [['field' => 'body.park_id', 'code' => 'required', 'message' => '…']]
        public readonly array $headers = []
    ) { parent::__construct($title); }
    public function toArray(string $requestId): array; // title = ErrorCodes::TITLES[$errorCode] (fixed per code, spec section 7)
}

final class ErrorCodes
{
    /* one string constant per code; closed list, section 3.7 */
    public const TITLES = [/* code => fixed human title, one entry per code; F-16 emits the same map into the spec */];
}

interface Middleware { public function handle(Request $request, callable $next): Response; }

final class Kernel
{
    /** @param Middleware[] $middleware */
    public function __construct(array $routes, array $schemas, array $middleware, callable $handlerFactory) {}
    public function handle(Request $request): Response;   // never throws
}
```

### 3.2 Principal and context (`src/Auth/`, `src/Kernel/`)

```php
namespace Ork\Api\Auth;

final class Principal
{
    public function __construct(
        public readonly ?array $key,          // ork_api_key row or null
        public readonly int $actorId,         // 0 = no actor
        public readonly string $actorVia,     // 'none' | 'session' | 'service_key'
        public readonly ?string $sessionToken,
        public readonly array $scopes         // effective scopes after 5.2 rules
    ) {}
    public function hasKey(): bool;
    public function hasActor(): bool;
    public function hasScope(string $scope): bool;
    public function keyId(): int;                // 0 when there is no key
}

final class Scopes
{
    public const ALL = [/* overview 5.4, WITHOUT the implicit `public`: account, players:read, … idp:integration */];
    public const PUBLISHABLE_FORBIDDEN = ['admin:read', 'admin:write', 'idp:integration'];
    public const ACTS_AS_OWNER_FORBIDDEN = ['admin:write'];
}

namespace Ork\Api\Kernel;

final class Context
{
    public function __construct(public readonly Request $request, public readonly \Ork\Api\Auth\Principal $principal) {}
    public function actorId(): int;
    public function token(): string;                       // session token to hand to domain methods; '' if none
    public function domain(string $class): object;         // new $class() for a system/lib/ork3 class
    public static function useLimiter(?\Ork\Api\RateLimit\Limiter $limiter): void; // F-24: KernelFactory::middleware wires the kernel's limiter
    public function limiter(): \Ork\Api\RateLimit\Limiter; // F-24: for handlers that own a bucket (login); LogicException when none is wired
    public function tierFor(Subject $subject): array;      // every Tier the principal holds for the subject, lower ones included (a set: `self` and `officer`
                                                           // never imply each other; an admin's set holds all five), e.g. ['public','authenticated','self'];
                                                           // resolves a player's home park/kingdom through ApiFacts (F-20)
}
```

### 3.3 Results, presenter, visibility

```php
namespace Ork\Api\Kernel;

final class Subject                                        // value object: kind + id only, no I/O
{
    public readonly string $kind;                          // none | player | park | kingdom | event | unit
    public readonly int $id;                               // 0 for none
    public static function none(): self;
    public static function player(int $playerId): self;    // home park/kingdom are resolved by Context::tierFor, not here
    public static function park(int $parkId): self;
    public static function kingdom(int $kingdomId): self;
    public static function event(int $eventId): self;
    public static function unit(int $unitId): self;
}

final class Tier { public const PUBLIC='public', AUTHENTICATED='authenticated', SELF='self', OFFICER='officer', ADMIN='admin'; }

final class Result
{
    public static function ok(array $data, string $schema, ?Subject $subject = null): self;
    /** @param array<int,array> $items; $subjectOf maps an item to its Subject (null = Subject::none) */
    public static function collection(array $items, string $schema, ?string $nextCursor = null, ?callable $subjectOf = null, array $meta = []): self;
    public static function created(array $data, string $schema, string $location, ?Subject $subject = null): self;
    public static function noContent(): self;
    public static function stream(string $contentType, callable $emit, string $filename = ''): self;
    public function withEtag(string $etag): self;          // returns a copy
    public function withHeader(string $name, string $value): self; // F-24: returns a copy carrying an extra response header (Present merges it; e.g. X-Robots-Tag on the spec)
    /* Read by Present, CacheHeaders, Idempotency and WriteAudit (bodies written by F-02):
       public readonly string $kind;       // ok | collection | created | noContent | stream
       public readonly ?array $data;       // ok/created payload, or the list of items for a collection
       public readonly ?string $schema;    // component name of the data (or of each item)
       public readonly ?Subject $subject;  // ok/created; null = Subject::none()
       public readonly mixed $subjectOf;   // collection: ?callable item => Subject
       public readonly ?string $nextCursor; public readonly array $meta;
       public readonly ?string $location;  // created
       public readonly ?string $etag;
       public readonly ?string $contentType; public readonly mixed $emit; public readonly string $filename; // stream
       public readonly array $headers;      // F-24: extra response headers set with withHeader, all kinds */
}

final class Presenter
{
    public function __construct(array $schemas) {}        // compiled schemas, shape in 3.13
    /** Emits only declared properties, cast to the declared type, filtered by the viewer's tier set. */
    public function present(array $data, string $schema, array $viewerTiers, array $ruleFacts = []): array;
}

final class DomainResult
{
    public static function nested(mixed $r): self;   // ['Status' => ['Status' => int, 'Error', 'Detail'], …payload]
    public static function flat(mixed $r): self;     // ['Status' => int, 'Error', 'Detail', …]   (e.g. AddAward)
    public static function raw(mixed $r): self;      // payload or null/false
    public function isOk(): bool;
    public function payload(): mixed;
    public function detail(): mixed;                 // Success() detail (new ids)
    public function orThrow(): self;                 // maps status to Problem (3.8)
}

final class Cursor
{
    /** base64url(json) + HMAC over position, operation id and a hash of the normalised filters and sort */
    public static function encode(array $position, string $operationId, array $filters): string;
    public static function decode(string $cursor, string $operationId, array $filters): array; // throws Problem 400 invalid_cursor on tamper or mismatch
}
```

Handlers always have this shape and are only ever reached through the compiled route table:

```php
public function get(Request $request, Context $ctx): Result
```

### 3.4 Policy (`src/Policy/`)

```php
namespace Ork\Api\Policy;

final class Decision                                                         // full body written by F-02
{
    public readonly string $outcome;                                         // allow | deny | not_found | unauthenticated
    public readonly string $errorCode;                                       // '' for allow
    public static function allow(): self;
    public static function deny(string $errorCode = 'forbidden'): self;      // -> 403
    public static function notFound(): self;                                 // -> 404
    public static function unauthenticated(string $errorCode = 'actor_required'): self; // -> 401
    public function isAllowed(): bool;
}

interface Policy
{
    public const NAME = '';
    /** $args are resolved from the route's x-ork-policy (path./query./body. references already substituted). */
    public function decide(\Ork\Api\Auth\Principal $principal, array $args, \Ork\Api\Kernel\Request $request): Decision;
}

final class PolicyEngine
{
    public function __construct(PolicyRegistry $registry) {}
    public function enforce(array $routePolicy, \Ork\Api\Auth\Principal $p, \Ork\Api\Kernel\Request $r): void; // throws Problem
}

final class PolicyRegistry
{
    public const NAMES = [/* the closed 3.6 list, in that order; usable without startup.php (the linter reads it) */];
    public function names(): array;                    // returns NAMES
    public function get(string $name): Policy;         // F-18 maps names to classes; unknown name -> \InvalidArgumentException
}
```

### 3.5 Domain support classes (`system/lib/ork3/`)

Return arrays, never objects. All methods snake_case. Owners: `ApiKey` F-11, `ApiUsage` and `ApiAudit` F-12, `ApiIdempotency` F-13, `ApiFacts` F-14, `ApiActorSession` F-15, `SessionTokenDigest` F-31.

```php
class ApiKey extends Ork3 {
    public static function parse_key(string $presented): ?array;          // ['type','env','prefix'] or null
    public static function hash_key(string $presented, int $version = ORK_API_KEY_PEPPER_VERSION): string; // HMAC-SHA256 hex; current version -> ORK_API_KEY_PEPPER, current-1 -> ORK_API_KEY_PEPPER_PREVIOUS
    public static function pepper_ok(): bool;                             // false outside DEV/TEST when the pepper is empty, under 32 bytes or equal to ORK_API_DEV_PEPPER; KeyAuth then answers 503 unavailable and bin/api-key refuses to run
    public static function generate_key(string $type, string $env, ?string $prefix = null): array; // ["key","prefix"] in the overview 5.1 format; $prefix (12 base62, validated) lets confirm_owner_key reuse the requested prefix (F-30 G-11); the only key generator (ApiKeyFixture uses it too); prefix uniqueness is checked by the caller
    public function issue_key(array $spec, int $actor_id): array;         // ['ok','error','key' (once),'record']; refuses acts_as_owner (use request_owner_key)
    public function request_owner_key(array $spec, int $actor_id): array; // acts_as_owner: 'pending' row, no secret generated; ['ok','error','record'] (overview 5.2)
    public function confirm_owner_key(int $id, int $owner_id): array;     // owner only, caller has verified the owner's password; generates the secret; ['ok','error','key' (once),'record']
    public function decline_owner_key(int $id, int $owner_id, string $reason): array;
    public function list_owner_keys(int $owner_id): array;                // pending and active acts_as_owner keys owned by this player, no key material; each row includes created_by and the requesting admin's persona
    public function expire_pending_requests(int $days = 7): int;          // daily job: pending requests older than $days become revoked ('request_expired')
    public function verify_key(string $presented): ?array;                // record with computed 'state': active|suspended|revoked|expired; null on a wrong secret whatever the state, and for any pending row;
                                                                          // a row at hash_version = ORK_API_KEY_PEPPER_VERSION - 1 verifies against ORK_API_KEY_PEPPER_PREVIOUS and is re-hashed to the current version;
                                                                          // callers check pepper_ok() first (verify_key cannot express the 503)
    public function find_by_id(int $id): ?array;
    public function find_by_prefix(string $prefix): ?array;
    public function list_keys(array $filters, int $limit, int $after_id): array;
    public function update_key(int $id, array $changes, int $actor_id): array;
    public function set_status(int $id, string $status, string $reason, int $actor_id): array; // no ownership check: a caller acting for an owner (F-32) verifies owner_mundane_id === actor first
    public function rotate_key(int $id, int $grace_days, int $actor_id): array; // $grace_days 0..30 (spec 5.5); for an acting key kept in rotation_grace_days until the successor is confirmed
    public function touch_last_used(int $id, string $client): void;       // at most once per 60 s per key; called by KeyAuth (F-17) after a successful verification
}
class ApiUsage extends Ork3 {
    public function record_call(int $api_version, int $key_id, string $client, string $endpoint, int $status, int $ms): void;
    public function calls_today(int $key_id): int;
    public function usage_summary(array $filters): array;
    public function usage_by_endpoint(array $filters, int $limit): array;
    public function usage_by_key(array $filters, int $limit): array;
    public function usage_by_client(array $filters, int $limit): array;
}
class ApiAudit extends Ork3 {
    public function write_event(string $event, array $fields): void;      // never throws
    public function list_events(array $filters, int $limit, int $before_id): array;
    public function purge_expired(int $days = 400, int $ip_truncate_days = 90): int; // retention, overview 6.6
}
class ApiIdempotency extends Ork3 {
    public function begin_request(int $key_id, int $actor_id, string $operation, string $idem_key, string $request_hash): array; // ['state' => new|replay|in_progress|unknown|mismatch, 'id', 'status', 'body', 'headers']
    public function complete_request(int $id, int $status, string $body, array $headers): void; // $headers: only Location and ETag, stored as JSON
    public function abandon_request(int $id): void;                       // deletes the record (5xx, 429 or exception) so the client can retry with the same key
    public function purge_expired(int $hours = 24): int;
}
class ApiFacts extends Ork3 {
    public function account_state(int $player_id): ?array;       // active, suspended, suspended_until, penalty_box, restricted_now (bool: penalty_box, or suspended and suspended_until empty or not past), park_id, kingdom_id
                                                                 // (restricted_now is the spec's effective-suspension rule; website login is stricter and refuses any suspended = 1)
    public function session_meta(string $token): ?array;         // created (for the absolute age check), user_agent; bound by SessionTokenDigest::digest_token($token) only (no raw-form fallback), no slide
    public function player_scope(int $player_id): ?array;        // park_id, kingdom_id, restricted, show_given, show_surname, show_email
    public function park_scope(int $park_id): ?array;            // kingdom_id, active
    public function kingdom_scope(int $kingdom_id): ?array;      // parent_kingdom_id, active
    public function unit_scope(int $unit_id): ?array;
    public function event_scope(int $event_id): ?array;          // kingdom_id, park_id, unit_id, owner_player_id, status
    public function occurrence_scope(int $occurrence_id): ?array;// event_id + event_scope fields
    public function attendance_scope(int $attendance_id): ?array;// player_id, park_id, kingdom_id, event_id, occurrence_id
    public function award_row_scope(int $awards_id): ?array;     // player_id
    public function note_scope(int $note_id): ?array;            // player_id
    public function dues_scope(int $dues_id): ?array;            // player_id
    public function court_scope(int $court_id): ?array;          // kingdom_id, park_id, status
    public function court_child_scope(string $kind, int $id): ?array; // kind: line|note|artisan -> court_id
    public function recommendation_scope(int $rec_id): ?array;   // recipient_id, author_id, kingdom_id, park_id
    public function calendar_item_scope(int $item_id): ?array;   // kingdom_id, park_id, officer_only, locals_only
    public function qual_scope(string $kind, int $id): ?array;   // kind: question|set|attempt -> kingdom_id (+ owner for attempt)
    public function bonus_credit_scope(int $id): ?array;
    /** Parent ids of a nested row, null when unknown. kind: milestone (player_id) | park_day (park_id) | unit_member (unit_id) |
     *  grant (scope type + id) | schedule_item (event_id, occurrence_id) | event_staff (event_id, occurrence_id) |
     *  rec_second (rec_id, author_id) | attendance_link (scope type + id, event_id) | survey_page | survey_question | survey_image (survey_id) |
     *  kingdom_award (kingdom_id) | bonus_category (scope type + id) | notification (player_id) */
    /* Multi-scope kinds (grant, attendance_link, bonus_category, any kind whose owner may be one of several entity
     * types) also return typed parent ids park_id, kingdom_id, event_id, unit_id (0 when the winning scope is not that
     * type) alongside scope_type/scope_id — F-14 review ruling, so a parent check can never match a same-numbered id
     * of a different entity type. account_state also returns is_legend; restricted_now includes Legends (v1 parity). */
    public function child_scope(string $kind, int $id): ?array;
}
// Survey rows (survey.manage / survey.results) are not an ApiFacts method: the survey policies load them with Survey::getRow (class.Survey.php:529).
class ApiActorSession extends Ork3 {
    public function begin_actor_session(array $key_record): string; // ephemeral ork_session row for the owner (overview 5.2); stores the digest, returns the raw token; '' when the owner cannot act
    public function end_actor_session(string $token): void;          // deletes that row by digest; called from the kernel's finally
    public function purge_stale(): int;                              // deletes ApiKey/% rows past expiry or older than 300 s (crashed requests); run at most hourly
}
class SessionTokenDigest {                                           // created by F-31; not whitelisted on the bridge; no I/O
    public static function digest_token(string $token): string;      // lower-case hex SHA-256 of the presented token; the only way any code turns a token into its stored form
}
```

Every reader or writer of `ork_session.token` and of the `ork_mundane.token` mirror (the auth class, `Player::SelfRegister` and `SessionToken::ValidateSessionToken` after F-31; `ApiFacts`, `ApiActorSession`; tests and fixtures) goes through `SessionTokenDigest::digest_token`. Code never compares a presented token with the column directly and never returns the column's value to a client. The transition dual read (raw 32-character form accepted and rewritten to its digest on a hit) exists in exactly one place, the auth class (F-31); every other reader binds the digest only, which is safe because v2 always calls `IsAuthorized` before any other session lookup.

### 3.6 Policy vocabulary (complete; fan-out tasks may not add to it)

`public`, `key`, `authenticated`, `self`, `self_or_officer`, `player.officer`, `park`, `kingdom`, `event`, `unit`, `org`, `unit.officer`, `event.cap`, `attendance.scope`, `court.manage`, `court.scope`, `calendar_item.manage`, `calendar_item.view`, `survey.manage`, `survey.create`, `survey.results`, `qualtest.manage`, `qualtest.attempt`, `domain`, `link_token`, `admin`. Semantics are in `01-resource-catalog.md` section 0. A route may combine two with `all` or `any`:

```php
x: ['ork-policy' => ['any' => [['name' => 'self', 'player' => 'path.player_id'], ['name' => 'admin']]]]
```

Argument values are literals, references `path.<name>` (`$request->params`), `query.<name>` and `body.<name>` (the two halves of `$request->input`), or a fact reference `{'fact': <kind>, 'id': <reference>, 'field': <name>, 'parent': <reference>}` that `PolicyEngine` resolves through the matching `ApiFacts` `*_scope` or `child_scope` method (an unknown row is `Decision::notFound()`). `parent` is optional: when present, the resolved `field` must equal the referenced value (for example `'parent' => 'path.player_id'` on a note under `/players/{player_id}/notes/{note_id}`), and a mismatch is `Decision::notFound()`. For multi-scope kinds the `field` must be the typed parent id matching the route's parent (`park_id` under `/parks/{park_id}/…`, `kingdom_id` under `/kingdoms/{kingdom_id}/…`), never the generic `scope_id`. Fact references are how "own row" rules and child-to-parent checks are expressed, so a handler never makes an ownership decision.

```php
x: ['ork-policy' => ['name' => 'self_or_officer', 'player' => ['fact' => 'note', 'id' => 'path.note_id', 'field' => 'player_id', 'parent' => 'path.player_id']]]
```

**Policy arguments (declared in each policy class as `ARGS`; `PolicyEngine` rejects others).** An unknown or missing argument, or a literal outside an enum, is a route-configuration error: `LogicException` in `DEV`/`TEST`, a denial in production (F-19 lints the same table). A value that comes from the request and is outside an enum is a plain denial (403), never an exception. The engine evaluates a tree so that a refused caller learns nothing about rows it may not see (F-30 G-05, amended 2026-12-01, fix round 1):

- **Actor first.** Before resolving anything, the engine checks each actor policy's leaf against the caller's actor. When no branch of the tree could allow the caller (no actor: 401 `actor_required`; an account that no longer exists: 401; a restricted account: 403 `account_restricted`), it answers there and resolves nothing, so a matching pair, a non-matching pair and a missing row all give the same status.
- **A fact WITH a `parent` is authorised on the parent and read last.** A row that belongs to its parent has exactly the parent's value, so the leaf is decided against the referenced parent value (for the note above, `player.officer` on `path.player_id`) and the child row is not read. A refused caller therefore gets the parent leaf's own status (403 `forbidden` for a signed-in caller who is not allowed, including the note's own player) and never causes a child lookup, so neither the status nor the time taken depends on the child. Only when the tree allows does the engine read every parent-bound fact, in every leaf of the tree (skipped leaves included), and a missing row or a mismatch is 404, even under `any` with an allowing sibling: nothing is allowed before the parents are verified (BOLA).
- **A fact WITHOUT a `parent` refuses with 404.** Here the subject comes from the row itself, so the row is read before the decision (an unknown row is 404). Once any such fact has been read, a denial of the tree is 404 rather than 403, whichever leaf refused, so the status does not tell an existing row from a missing one (overview 6.1). The lookup itself still takes measurably longer for an existing row: **a fact without a parent keeps an existence-timing channel**. Route authors use a `parent` wherever the path names one, and accept the channel only for top-level ids that are not sensitive to enumerate.
- A plain `path.`/`query.`/`body.` reference keeps 403, since the caller named the subject itself.

| Policy | Required | Optional |
|---|---|---|
| `public`, `authenticated`, `domain`, `admin` | none | none |
| `key` | none | `player` |
| `self`, `self_or_officer` | `player` | none |
| `player.officer` | `player` | `role` (`edit`, `create`; default `edit`) |
| `park`, `kingdom`, `event`, `unit` | `id` | `role` (`edit`, `create`, `admin`; default `edit`) |
| `org` | `type` (`park`, `kingdom`, `event`, `unit`, `ork`), `id` (0 for `ork`) | `role` |
| `unit.officer` | `id` | none |
| `event.cap` | `cap` (`manage`, `attendance`, `schedule`, `feast`, `create`, `edit`) | `event`, `occurrence` (at least one) |
| `attendance.scope` | none | `attendance`, `occurrence`, `event`, `park`, `kingdom` (first present wins in that order) |
| `court.manage` | `court` | none |
| `court.scope` | none | `kingdom`, `park` |
| `calendar_item.manage` | none | `item`, `kingdom`, `park` |
| `calendar_item.view` | `item` | none |
| `survey.manage` | `survey` | none |
| `survey.create` | `scope_type` (`ork`, `kingdom`, `park`), `scope_id` | none |
| `survey.results` | `survey` | `context_type`, `context_id` |
| `qualtest.manage` | `kingdom` | none |
| `qualtest.attempt` | `attempt` | none |
| `link_token` | `token` | none |

`key` does not hide restricted players: the website hides only the given name, surname, email and name search of a restricted player, and the presenter's named rules (`player.given_name`, `player.surname`, `player.email`) carry that.

### 3.7 Error codes

`bad_request`, `credentials_in_query`, `invalid_cursor`, `unsupported_media_type`, `payload_too_large`, `key_required`, `invalid_key`, `key_revoked`, `key_expired`, `key_suspended`, `origin_not_allowed`, `ip_not_allowed`, `invalid_token`, `token_expired`, `actor_required`, `invalid_credentials`, `account_restricted`, `insufficient_scope`, `forbidden`, `not_found`, `method_not_allowed`, `conflict`, `stale_resource`, `precondition_required`, `validation_failed`, `idempotency_key_required`, `idempotency_key_reuse`, `idempotency_in_progress`, `idempotency_outcome_unknown`, `rate_limited`, `quota_exceeded`, `busy`, `timeout`, `internal_error`, `unavailable`, `gone`.

Each code has exactly one fixed title in `ErrorCodes::TITLES` (spec section 7: `title` is fixed per code, `detail` varies). `Problem::toArray` (F-03) and the spec's `Problem` schema (F-16) both read that map; no other code chooses a title.

### 3.8 Domain status mapping (`DomainResult::orThrow`)

| Domain status | HTTP | code |
|---|---|---|
| 0 | - | ok |
| 1 unimplemented / unknown | 500 | `internal_error` |
| 2 bad token | 401 | `invalid_token` |
| 3 processing error | 409 | `conflict` (handler may override to 422) |
| 4 invalid parameter | 422 | `validation_failed` (domain `Error` text becomes `detail`) |
| 5 no authorization | 403 | `forbidden` |
| 6 deprecated | 410 | `gone` |

The handler picks `nested`, `flat` or `raw` explicitly for each call. There is no auto-detection: misreading the flat award status caused double grants in the past.

### 3.9 Compiled route entry (`generated/routes.v2.php`)

```php
return [
  'api_version' => '2.0.0',
  'static'  => ['GET /v2/ping' => 3],                               // method + exact path => op index
  'dynamic' => ['GET' => [['#^/v2/players/(\d+)$#', ['player_id'], 12]]],
  'ops' => [12 => [
     'id' => 'getPlayer', 'handler' => ['Ork\\Api\\V2\\Resources\\PlayersResource', 'get'],
     'scope' => 'players:read', 'policy' => ['name' => 'key'], 'cost' => 1,
     'cache' => 60,                      // seconds, or null
     'idempotency' => 'none',            // none | optional | required
     'if_match' => false, 'max_body' => 65536, 'body_types' => ['application/json'],
     'params' => [/* object node, 3.13 */], 'query' => [/* object node, 3.13 */], 'body' => null, // body: object node or null
     'response' => ['schema' => 'Player', 'collection' => false],   // or ['stream' => 'text/csv'] for x-ork-stream
     'replaces' => ['Player/GetPlayer'],
     'deprecated' => false, 'sunset' => null,   // from deprecated: true + x-ork-sunset
     'person_level' => true,             // optional: only when x-ork-person-level is declared (OP-13); the kernel treats a `key` route without it as person-level
     'successor' => '/v2/players/{player_id}', // optional: only when x-ork-successor is declared (OP-15, required on deprecated routes); the path of the replacement, sent as Link rel="successor-version"
  ]],
];
```

### 3.10 Middleware order (assembled in F-20)

The middleware list is an onion: each layer calls `$next($request)` and sees the response (or the exception) of every layer inside it. Listed outer to inner, with the owning task:

1. `RequestId` (F-03): assigns the id and sets `X-Request-Id` on whatever comes back.
2. `UsageRecorder`, `WriteAudit`, `EndActorSession` (F-20): each does its work in `finally`, so it sees the final status of every request, including a 401 from `KeyAuth` and the 500 that `ErrorBoundary` renders. `EndActorSession` calls `ApiActorSession::end_actor_session` when `$request->principal` carries a session begun for an `acts_as_owner` key. `WriteAudit` writes `request.write` only when `PolicyCheck` set `$request->policyReached` and the principal holds a verified key (ruling G-07); it also writes `request.read_sensitive` (overview 6.6).
3. `SecurityHeaders` (F-10), then `Cors` (F-10): decorate every response on the way out, rendered problems included. `Cors` decides `Access-Control-Allow-Origin` from `$request->principal` after `$next` returns, and never throws.
4. `ErrorBoundary` (F-03): converts a `Problem` to `application/problem+json` and any other `Throwable` to a 500; every problem response is `Cache-Control: no-store`. It never throws, so the layers outside it always receive a `Response`.
5. `CredentialsInQuery` (F-03): throws 400 `credentials_in_query` when `$request->queryCredentials` is not empty.
6. `BodyCap` (F-10): pre-route cap, 6 MiB, and only JSON or multipart content types are accepted at all (413, 415).
7. `RouteMatch` (F-04): 404/405; sets `$request->route` and the cast `$request->params`.
8. `BodyLimits` (F-10): the route's `max_body` and `body_types` (413, 415); parses JSON with depth 32 into `$request->body` (400 `bad_request` on malformed); exposes multipart files only on routes that declare `multipart/form-data`.
9. `AuthFailGuard` (F-09): per-IP failed-authentication bucket checked before any key or token lookup; every 401 from the layers inside increments it except a known non-credential refusal (`actor_required`: a keyed caller on an actor route without a token is not guessing). A 401 with an empty, unknown or unreadable code counts (F-30 G-18).
10. `KeyAuth` (F-17): `ApiKey::pepper_ok()` (503), key verification and state, IP and origin allow-lists (403 `origin_not_allowed`, `key.secret_in_browser`), `touch_last_used`; sets `$request->principal`.
11. `BearerAuth` (F-17): Bearer token, account state, session age; `begin_actor_session` for `acts_as_owner` keys; replaces `$request->principal`.
12. `RateLimit` (F-09): reads `$request->principal`.
13. `ScopeCheck` (F-17).
14. `InputValidation` (F-05): fills `$request->input['query']` and `$request->input['body']`.
15. `Preconditions` (F-13): header presence only (`Idempotency-Key` → 400, `If-Match` → 428).
15a. `IdempotencyReplay` (CL-P3B, as built): replays a COMPLETED record whose key id, actor, operation, key and request hash all match, before the policy, so the retry of a write that deleted its own path resource gets the stored answer instead of the policy's 404/403. Nothing else moves.
16. `PolicyCheck` (F-18).
17. `Idempotency` (F-13): begin / replay / mismatch / in-progress; stores the response produced by the layers inside it (status, body, `Location`, `ETag`), so a replay is byte-identical to the original.
18. `CacheHeaders` (F-20): `Cache-Control`, weak ETag over the presented body, 304, `Vary`, deprecation headers.
19. `Present` (F-20): turns the handler's `Result` into a `Response` through the `Presenter`.
20. The handler.

Idempotency records are opened only after the policy allowed the request, so a refused caller never creates one and cannot observe a replay, and a 403 that later becomes allowed is not frozen into the record. (CL-P3B: the one exception is the replay of the caller's own completed record, keyed by key id and actor, in `IdempotencyReplay`; a refused caller still never opens a record or sees anyone else's.)

`Kernel::handle` (F-20) wraps the whole chain in a last-resort `catch (\Throwable)` that answers a bare 500 problem, so it never throws even if an outer layer fails.

`OPTIONS` never reaches the kernel: `index.php` answers it with `Cors::preflight()` before loading `bootstrap.php` (F-20 owns the final `index.php`).

### 3.11 Tables (migration F-07)

```sql
CREATE TABLE IF NOT EXISTS ork_api_key (
  api_key_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  key_prefix CHAR(12) NOT NULL,
  key_type ENUM('publishable','secret') NOT NULL,
  environment ENUM('live','test') NOT NULL DEFAULT 'live',
  secret_hash CHAR(64) NOT NULL DEFAULT '',   -- '' while an acts_as_owner request is pending (no secret exists yet)
  hash_version TINYINT UNSIGNED NOT NULL DEFAULT 1,  -- ORK_API_KEY_PEPPER_VERSION in force when secret_hash was written; ApiKey always sets it explicitly (never relies on the default)
  name VARCHAR(100) NOT NULL,
  description VARCHAR(500) NOT NULL DEFAULT '',
  owner_mundane_id INT UNSIGNED NOT NULL,
  contact_email VARCHAR(165) NOT NULL DEFAULT '',
  scopes TEXT NOT NULL,                       -- JSON array
  acts_as_owner TINYINT(1) NOT NULL DEFAULT 0,
  allowed_origins TEXT NOT NULL,              -- JSON array, '[]' = any
  allowed_ips TEXT NOT NULL,                  -- JSON array of CIDR, '[]' = any
  rate_per_minute INT UNSIGNED NOT NULL DEFAULT 0,   -- 0 = tier default
  quota_per_day INT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('pending','active','suspended','revoked') NOT NULL DEFAULT 'active',  -- 'pending' = acts_as_owner request awaiting owner confirmation
  owner_confirmed_at DATETIME NULL,           -- set when the owner confirms an acts_as_owner key (F-32); NULL for every other key
  expires_at DATETIME NULL,
  rotated_from_id INT UNSIGNED NOT NULL DEFAULT 0,
  rotation_grace_days TINYINT UNSIGNED NOT NULL DEFAULT 0,  -- grace (0..30) to apply to the predecessor once an acting key's successor is confirmed (spec 5.5)
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  revoked_by INT UNSIGNED NOT NULL DEFAULT 0,
  revoked_at DATETIME NULL,
  status_reason VARCHAR(255) NOT NULL DEFAULT '',
  last_used_at DATETIME NULL,
  last_client VARCHAR(40) NOT NULL DEFAULT '',
  PRIMARY KEY (api_key_id), UNIQUE KEY uq_prefix (key_prefix),
  KEY ix_owner (owner_mundane_id), KEY ix_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ork_api_usage (
  day DATE NOT NULL, api_version TINYINT UNSIGNED NOT NULL, api_key_id INT UNSIGNED NOT NULL DEFAULT 0,
  client VARCHAR(40) NOT NULL DEFAULT '', endpoint VARCHAR(96) NOT NULL,
  calls INT UNSIGNED NOT NULL DEFAULT 0, errors_4xx INT UNSIGNED NOT NULL DEFAULT 0,
  errors_5xx INT UNSIGNED NOT NULL DEFAULT 0, limited_429 INT UNSIGNED NOT NULL DEFAULT 0,
  ms_total BIGINT UNSIGNED NOT NULL DEFAULT 0, ms_max INT UNSIGNED NOT NULL DEFAULT 0,
  b_lt100 INT UNSIGNED NOT NULL DEFAULT 0, b_lt300 INT UNSIGNED NOT NULL DEFAULT 0,
  b_lt1000 INT UNSIGNED NOT NULL DEFAULT 0, b_lt3000 INT UNSIGNED NOT NULL DEFAULT 0, b_ge3000 INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (day, api_version, api_key_id, client, endpoint),
  KEY ix_key_day (api_key_id, day), KEY ix_day_version (day, api_version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ork_api_audit (
  api_audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, created_at DATETIME NOT NULL,
  event VARCHAR(40) NOT NULL, api_key_id INT UNSIGNED NOT NULL DEFAULT 0,
  actor_mundane_id INT UNSIGNED NOT NULL DEFAULT 0, operation VARCHAR(96) NOT NULL DEFAULT '',
  target VARCHAR(190) NOT NULL DEFAULT '', status SMALLINT NOT NULL DEFAULT 0,
  request_id CHAR(26) NOT NULL DEFAULT '', ip VARCHAR(45) NOT NULL DEFAULT '', detail TEXT NOT NULL,
  PRIMARY KEY (api_audit_id), KEY ix_created (created_at), KEY ix_key (api_key_id, created_at),
  KEY ix_actor (actor_mundane_id, created_at), KEY ix_event (event, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ork_api_idempotency (
  api_idempotency_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  api_key_id INT UNSIGNED NOT NULL, actor_mundane_id INT UNSIGNED NOT NULL DEFAULT 0,
  operation VARCHAR(96) NOT NULL, idem_key_hash CHAR(64) NOT NULL, request_hash CHAR(64) NOT NULL,
  state ENUM('in_progress','done') NOT NULL DEFAULT 'in_progress',
  response_status SMALLINT NOT NULL DEFAULT 0, response_body MEDIUMTEXT NOT NULL,
  response_headers TEXT NOT NULL,             -- JSON object of the stored Location and ETag headers ('{}' when none)
  created_at DATETIME NOT NULL,
  PRIMARY KEY (api_idempotency_id),
  UNIQUE KEY uq_request (api_key_id, actor_mundane_id, operation, idem_key_hash), KEY ix_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

Audit events: `key.issued`, `key.requested` (acts_as_owner request created), `key.owner_confirmed`, `key.owner_declined`, `key.request_expired`, `key.rotated`, `key.updated`, `key.suspended`, `key.resumed`, `key.revoked` (detail records whether the admin or the owner revoked), `key.secret_in_browser`, `request.write`, `request.read_sensitive`, `auth.denied_burst`, `auth.login_failed`, `auth.login_locked` (a username bucket refused), `auth.login_ip_limited` (the per-IP login bucket refused), `authz.denied_burst`, `origin.denied`, `quota.upstream_exhausted`. Burst and failure events are aggregated per minute per (event, key, IP or username bucket), not written per request.

Responses that carry a credential (`POST /sessions`, `POST /me/sessions/current/rotate`) are never stored in `ork_api_idempotency`, and a stored body is capped at 64 KiB (for a larger response only the status and the `Location`/`ETag` headers are stored, and a replay answers with that status, those headers and an empty body). Database copies leaving production clear this table (overview 6.7).

### 3.12 Configuration constants

Added to `config.dist.php`, `config.dev.php`, `config.test.php` as `define('X', getenv('X') ?: <default>)`, and to the README table. That pattern exists today in `config.dev.php` (e.g. `:106-107`) and `config.test.php` (`:91-92`); `config.dist.php` has no `getenv` yet, so F-01 introduces it there for these constants only. Production `config.php` is outside the repo; F-25's runbook lists them.

The two non-secret dev strings live in exactly one place, `system/lib/ork3/api_dev_defaults.php` (F-01): `defined('ORK_API_DEV_PEPPER') || define('ORK_API_DEV_PEPPER', '…')` and the same for `ORK_API_DEV_CURSOR_SECRET`. The three configs `require_once` it before using the constants as defaults; `startup.php` also loads it (it requires every `.php` file in `system/lib/ork3/`, and a file whose name has no second dot is not instantiated), and `orkservice/Api/autoload.php` requires it so the DB-free suite and the spec build have it. `ApiKey::pepper_ok()` and `Cursor` compare against these constants; no other file repeats the literals.

Staging runs `ENVIRONMENT=DEV` (`Dockerfile.nginx-php8:10`, used by `docker-compose.staging.yml`), so the DEV exemptions below (the `_path` fallback and the pepper and cursor-secret fail-open) apply there; F-25's runbook covers it.

| Constant | Purpose | Dev/test default |
|---|---|---|
| `ORK_API_KEY_PEPPER` | HMAC pepper for key hashes. Outside `DEV`/`TEST`, a value that is empty, under 32 bytes or equal to `ORK_API_DEV_PEPPER` makes `ApiKey::pepper_ok()` false: key verification answers 503 `unavailable` and `bin/api-key` refuses to run (fail closed) | `ORK_API_DEV_PEPPER` |
| `ORK_API_KEY_PEPPER_VERSION` | Integer version of the current pepper. Each key row stores the version that hashed it; a row at version current − 1 verifies against the previous pepper and is re-hashed to the current version. Rotation: set `PREVIOUS` to the old pepper, set the new pepper, increment the version | `1` |
| `ORK_API_KEY_PEPPER_PREVIOUS` | Previous pepper during rotation (rows at `ORK_API_KEY_PEPPER_VERSION` − 1 verify against it and are re-hashed) | empty |
| `ORK_API_CURSOR_SECRET` | HMAC for cursors; same fail-closed rule as the pepper against `ORK_API_DEV_CURSOR_SECRET`: outside `DEV`/`TEST` an empty, short or dev-default secret makes every cursor encode and decode answer 400 `invalid_cursor` (F-08) | `ORK_API_DEV_CURSOR_SECRET` |
| `ORK_API_IDEMPOTENCY_SECRET` | (CL-IDEM, Phase 3.) HMAC for the stored idempotency request hash; same fail-closed rule against `ORK_API_DEV_IDEMPOTENCY_SECRET`: outside `DEV`/`TEST` an empty, short or dev-default secret makes every request carrying an `Idempotency-Key` answer 503 `unavailable` | `ORK_API_DEV_IDEMPOTENCY_SECRET` |
| `ORK_API_SESSION_MAX_AGE_DAYS` | Absolute session age accepted on v2 (U16); 0 = off | 180 |
| `ORK_API_GEOCODE_DAILY_GLOBAL`, `ORK_API_WEATHER_ARCHIVE_DAILY_GLOBAL` | Site-wide daily caps on paid upstreams (overview 6.4) | 500 / 1000 |
| `ORK_API_V2_ENABLED` | Kill switch; `0` answers 503 | `1` |
| `ORK_API_DOCS_KEY` | Publishable docs key shown to the explorer | empty (Try-it for public calls is keyless in dev) |
| `ORK_API_V1_DEPRECATION_DATE` | Phase 5 `Deprecation` header on v1; empty = header off. Set at T0 (U2). There is no Sunset constant in Phases 1 to 5: it belongs to deferred Phase 7 (X-02) | empty |

### 3.13 Compiled schema shape (`generated/schemas.v2.php`, route `params` / `query` / `body`)

Defined before wave 1B so that F-05 (validator) and F-06 (presenter) can be built and tested against hand-written arrays in this shape, and F-16 (wave 1C) must emit exactly this. `schemas.v2.php` returns `component name => node`; a route's `params` and `query` are object nodes whose `properties` are the parameters; `body` is an object node or `null`.

```php
// A node. Only `type` and `nullable` are always present; every other key appears only when the source declares it.
[
  'type'       => 'object',            // exactly one of string|integer|number|boolean|array|object (never a list)
  'nullable'   => false,               // true when the source type was [T, 'null']
  'format'     => 'date-time',         // date | date-time | local-date-time | time | email | uri | int32 | int64 | binary
  'enum'       => ['a', 'b'],  'const' => 'a',
  'pattern'    => '^[a-z]+$',          // PCRE/ECMA-262 common subset only (F-05's checker; the linter reuses it)
  'minimum'    => 1, 'maximum' => 200, 'minLength' => 1, 'maxLength' => 100,
  'minItems'   => 1, 'maxItems' => 50, 'uniqueItems' => true,
  'items'      => [/* node */],        // arrays
  'properties' => ['name' => [/* node */]],  // objects, in declared order
  'required'   => ['name'],            // objects; list of property names
  'additionalProperties' => false,     // objects; false is the only value emitted (request schemas must say it, lint)
  'default'    => 50,
  'visibility' => 'officer',           // response properties: the x-ork-visibility value, a Tier name or a named rule such as 'player.given_name'
]
```

`$ref`s are inlined: a property that references another component carries that component's full node (the compiler detects cycles and fails the build). Envelopes (`<Name>Envelope`, `<Name>ListEnvelope`) are not compiled; the `Presenter` is always called with the data schema `<Name>`. `SchemaValidator::SUPPORTED_KEYWORDS` (F-05) lists the request keywords above; the linter (F-19) imports that constant.

---

## 4. Dependency graph

```
1A  F-01 -> F-02          F-31 (independent; own PR against master, starts first because F-14 and F-15 use its digest helper;
                                F-31.1 -> F-31.2)
    after F-01 merges: orchestrator runs composer install + npm ci in the phase worktree (rule 9)
1B  F-03 F-04 F-05 F-06 F-07 F-08 F-09 F-10            (all need F-02)
1C  step 1: F-12 (F-07)  F-13 (F-07)  F-14 (F-07,F-31)  F-16 (F-02)  F-33 (independent)
    step 2, after F-12 and F-14 merge: F-11 (F-07,F-12,F-14)  F-15 (F-07,F-14,F-31)
1D  F-17 (F-11,F-14,F-15)  F-18 (F-14)  F-19 (F-16)  F-21 (F-11)  F-22 (F-11,F-12,F-15,F-33)
    when 1D merges: orchestrator adds the ApiIdempotency, ApiActorSession and ApiKey calls to bin/api-maintenance.php (F-12 entry)
1E  F-20 (F-03..F-06,F-08..F-10,F-12..F-15,F-17,F-18)   F-23 (F-22,F-33)   F-25 (F-01)   F-32 (F-11,F-12,F-15,F-22,F-33)
1F  F-24 (F-20,F-19)  F-26 (F-24,F-25,F-33)  F-27 (F-19)  F-28 (F-20,F-19)  F-29 (F-19, F-28 for the dry run)  ->  F-30 (all)
```

Resequencing from the pre-flight scan: wave 1C runs in two steps because `ApiKey` writes audit rows (F-12) and reads account state (F-14), and `ApiActorSession` reads account state (F-14) (R-22). F-32 moves from 1D to 1E because it reuses the CSRF and step-up helper F-22 creates (R-41). F-19 does not need F-18: it lints against `PolicyRegistry::NAMES`, which F-02 defines (R-04). F-07 no longer carries the key fixture (F-11 does, R-28). Tasks dispatched as sub-tasks: F-11, F-14, F-16, F-18, F-19 (if over 400 lines), F-22, F-23, F-24, F-28, F-31.

## 5. Tasks

### Wave 1A (F-01 then F-02; F-31 in parallel on its own branch)

**F-01 Scaffold and toolchain** · Sonnet · ~250 lines
- Goal: directory skeleton, autoloader, front controller stub, dev dependencies, test wiring.
- Create: `orkservice/Api/index.php` (stub, below), `orkservice/Api/autoload.php` (PSR-4 `Ork\Api\` → `orkservice/Api/src/` only, plus `require_once` of `system/lib/ork3/api_dev_defaults.php`; no other I/O, no `startup.php`; used by the spec build and the DB-free unit suite), `orkservice/Api/bootstrap.php` (requires `autoload.php`, `startup.php` and `orkservice/Common.definitions.php`; installs **no** error or exception handler, which is `index.php`'s job; never starts a session), `system/lib/ork3/api_dev_defaults.php` (the two dev constants of 3.12, each guarded with `defined() ||`; no class, so `startup.php` loads it without instantiating anything), `phpunit.api-unit.xml.dist` + `tests/Unit/Api/bootstrap.php` (loads `autoload.php` and the test config constants only; kernel unit tests must pass under both this config and `phpunit.xml.dist`), `orkservice/Api/src/.gitkeep`, `orkservice/Api/generated/.gitkeep`, `orkservice/Api/spec/.gitkeep`, `tools/api-spec/README.md`, `tests/Unit/Api/.gitkeep`, `tests/Integration/Api/.gitkeep`.
- Modify: `composer.json` (`require-dev` `zircote/swagger-php: ^5.8`) **and the tracked `composer.lock`**, both through `composer require --dev zircote/swagger-php:^5.8 --ignore-platform-req=ext-redis` (host PHP has no `redis`; `composer.json:6` requires `ext-redis`); `package.json` (`devDependencies`: `@redocly/cli` and `openapi-typescript` (for H-10; approved dev/CI-only tooling, decision E4), each an exact version at least 14 days old on the day of the task; `dependencies`: `rapidoc: 12.3.0` exact, decision U13); **`package-lock.json`**, generated by `npm install` and committed; `.gitignore` (remove the `package-lock.json` line, `.gitignore:2`, so 04-standards' `npm ci` works; the PR flags this change to the maintainer); `tests/bootstrap.php` (require **only** `orkservice/Api/autoload.php`: `startup.php` is already loaded there, and `orkservice/Api/bootstrap.php` must not replace the suite's deprecation-suppressing handler at `tests/bootstrap.php:19-25`; plus one loader line, `foreach (glob(__DIR__ . '/Support/Api*.php') ?: [] as $f) { require_once $f; }`, so the API fixtures and `ApiTestCase` that F-11, F-14, F-15 and F-20 add are registered without any of them editing this shared file); `config.dist.php`, `config.dev.php`, `config.test.php` (3.12: `require_once` of `api_dev_defaults.php`, then the constants; `config.dist.php` gains its first `getenv` calls here); README table.
- `index.php` stub (F-20 replaces it in wave 1E): sets its own error and exception handlers; `OPTIONS` → 204 with no body, exiting before anything else is loaded; every other request → a hard-coded JSON 404 problem body (`Content-Type: application/problem+json`, code `not_found`). It does not build a `Request`, run a kernel or call `Cors` (none exists yet), and it does not parse the path (that is `Request::fromGlobals`, F-03).
- Accept: `composer install --ignore-platform-req=ext-redis` succeeds on the host from the committed lock and installs swagger-php; `npm ci` succeeds from the committed `package-lock.json`; `php -l` of every new PHP file passes in the 8.1 container; requesting the dev URL returns the JSON 404; the existing unit suite still passes with the new `tests/bootstrap.php` line (proves no handler was replaced).
- Verify: syntax command; `curl -si '…/orkservice/Api/index.php?_path=/v2/ping'`; `git diff --cached --stat` lists `composer.lock`, `package-lock.json` and `.gitignore`.

**F-02 Contract classes** · Sonnet · ~450 lines
- Goal: create every class and interface in section 3.1 to 3.4 with the exact signatures (as amended by the pre-flight scan: `Request::$principal`, `$body`, `$queryCredentials` and the two-half `$input`; `ErrorCodes::TITLES`; tier sets in `Context::tierFor` and `Presenter::present`; `PolicyRegistry::NAMES`; the readable properties of `Result`, `Subject` and `Decision`).
- Full bodies here, because no later task owns them: `Result`, `Decision`, `Principal`, `Scopes` (`ALL` is overview 5.4 **without** the implicit `public`), `ErrorCodes` (one constant per 3.7 code plus `TITLES`, one fixed title per code), `Tier`, `PolicyRegistry::NAMES` and `names()` (the closed 3.6 list; must work without `startup.php` because the linter reads it). Every other body throws `\LogicException('not implemented')` until its owning task fills it.
- Create: `orkservice/Api/src/Kernel/{Request,Response,Problem,ErrorCodes,Middleware,Kernel,Context,Subject,Tier,Result,Presenter,DomainResult,Cursor}.php`, `src/Auth/{Principal,Scopes}.php`, `src/Policy/{Decision,Policy,PolicyEngine,PolicyRegistry}.php`.
- Accept: `tests/Unit/Api/ContractTest.php` reflects over the classes and asserts each public signature in sections 3.1 to 3.4 exists (3.5 domain classes are not created here and are not asserted; their tasks test them and F-30 re-checks); unit tests for the value classes (`Result` constructors and `withEtag` copy, `Decision` outcomes, `Principal` helpers, every 3.7 code has a title, `Scopes::ALL` has no `public`, `PolicyRegistry::NAMES` equals 3.6); all files pass the 8.1 syntax check.
- Verify: PHPUnit on `tests/Unit/Api/` with `phpunit.api-unit.xml.dist`.

**F-31 Session tokens hashed at rest, and the suspension check in `IsAuthorized`** · **Opus** · ~650, dispatched as two sequential sub-tasks in one worktree (below) · independent; one focused PR against `master` (decision U8, overview D23)
- Goal: `ork_session` stores a SHA-256 digest of each session token instead of the token; the vestigial `ork_mundane.token` mirror stops holding a usable token; `IsAuthorized` refuses an effectively suspended account. Clients notice nothing: the token they receive and send is the same opaque 32-hex string.
- Files: `system/lib/ork3/class.Authorization.php` (the one sanctioned edit of this file in the plan), `system/lib/ork3/class.SessionTokenDigest.php` (new, section 3.5; static methods only, no constructor work, not whitelisted), `system/lib/ork3/class.Player.php` (`SelfRegister` only), `system/lib/ork3/class.SessionToken.php` (`ValidateSessionToken` only), `db-migrations/<date>-session-token-widen.sql` and `db-migrations/<date>-session-token-digest.sql`, each with its entry in `tools/ork-db/manifests/migration-classification.json5` (`"class": "S", "render": "full"`), `tests/Integration/SessionTokenDigestTest.php`, `tests/Integration/AuthorizationSuspendedTest.php`, the existing tests that query `ork_session` by the raw token (`tests/Unit/SessionCapTest.php:62,82`, `tests/Unit/AuthorizeClientLabelTest.php:44`), and the 13 fixtures that insert into `ork_session` directly, switched to bind `SessionTokenDigest::digest_token($token)`: `AdminDashboardFixture`, `AttendanceFixture`, `AuthorizationAddFixture`, `BannerFixture`, `CourtFixture`, `EventPlanningFixture`, `EventRsvpFixture`, `InfrastructureFixture`, `KingdomProfileFixture`, `ParkProfileFixture`, `PlayerProfileFixture`, `ReportsFixture`, `SearchFixture` (all under `tests/Support/`; each has a `private seedSession` or an inline `INSERT`).
- Must, storage: every write of a token to `ork_session` stores `SessionTokenDigest::digest_token($token)` (`CreateSession`, `RotateSession`); every lookup binds the digest (`ValidateSessionByToken`, `RotateSession`, `WhoAmI`, `DestroySession`, `DestroySessionsForUser`, the `current` comparison in `ListSessionsForToken`, LRU eviction); the per-request token memo is keyed by digest, so eviction, which only sees stored values, still invalidates it; no code path reads the column and returns it to a client (where a response used the stored value, it uses the token generated in that call). The existing format check stays first and unchanged: a presented token must be exactly `TOKEN_LENGTH` (32) characters before any lookup. It is a length check only (`strlen($token) != self::TOKEN_LENGTH`, `class.Authorization.php:22,1066,1306,1335,1361,1390,1431`); there is no hex test today and this task adds none (that would be a behaviour change). A stored 64-character digest therefore can never be presented as a token.
- Must, transition: both token columns are `VARCHAR(35)` today (`db-migrations/2026-07-13-add-ork-session-table.sql:16`; `ork.sql:536` for `ork_mundane.token`), so the code cannot store a 64-character digest until they are widened. Deploy order (overview 11.1): (1) the widen migration, which is safe for the current 32-character tokens; (2) the code; (3) the digest migration. Between (2) and (3) a lookup accepts the digest or, for a stored value that is exactly 32 characters, the presented token itself (dual read), and a row found by the raw form is rewritten to its digest on that hit. The dual read lives only in the auth class; `ApiFacts::session_meta` (F-14) relies on that rewrite and binds the digest only. The PR notes a one-line follow-up to remove the dual read 30 days after the digest migration (the sliding session lifetime); this task does not make it.
- Migrations: read the real column definitions first (`SHOW CREATE TABLE`). `<date>-session-token-widen.sql` changes `ork_session.token` and `ork_mundane.token` to `VARCHAR(64)`, keeping every other attribute of each column (and its index); it runs **before** the code deploys. `<date>-session-token-digest.sql` runs `UPDATE … SET token = SHA2(token, 256) WHERE CHAR_LENGTH(token) = 32` on both tables, **after** the code deploys. Both are idempotent (a second widen is a no-op; digests are 64 characters and are never re-hashed). Both classified `S`/`full`. Applied to both local databases in order, then `drift-check --strict`.
- Must, `ork_mundane.token` mirror: `persistVestigialToken` writes the digest (and `token_expires` as today, which the admin last-login report reads); the clear-on-logout statements match the digest. `Player::SelfRegister` writes a **real** session token into the mirror (`$this->mundane->token = …CreateSession(…)`, `class.Player.php:2239`) and returns it (`:2260`): the mirror gets the digest and the response keeps the raw token from that call. The other two writes (`class.Player.php:1893`, `:2204`) are random placeholders, not tokens; the digest migration hashing them is harmless. `SessionToken::ValidateSessionToken` (`class.SessionToken.php:8-21`, used via `orkui/model/model.SessionToken.php:7`) compares the mirror with the presented token; it compares with `SessionTokenDigest::digest_token($token)` instead (`hash_equals`).
- Must, suspension: `IsAuthorized_h` returns 0 for `penalty_box = 1` or an effective suspension (`suspended = 1` and `suspended_until` empty, `'0000-00-00'`, or today or later), the effective-suspension rule of overview 5.2 and `ApiFacts::account_state.restricted_now`; `active = 0` is not a restriction; the memo entry is dropped when refusing. This is deliberately not the login rule: every login path refuses any `suspended = 1` whatever `suspended_until` says (`class.Authorization.php:291,319,374,419,478,535`), and that stays unchanged. A lapsed but uncleared suspension can therefore still use an existing token but cannot log in until the flag is cleared (past dates are cleared lazily elsewhere, `class.Player.php:2672`).
- Must, nothing else changes: no change to the password comparisons, login messages, the login suspension rule, sliding expiry, IdP token storage or any public method signature, and no new public method on the auth class.
- Sub-tasks (sequential, same worktree, one PR):
  - **F-31.1** `SessionTokenDigest`, the widen migration and its classification entry, every `class.Authorization.php` change (storage, dual read, memo, mirror via `persistVestigialToken`, suspension), `SessionTokenDigestTest` cases (a), (b), (d), (e), (f), (k) and `AuthorizationSuspendedTest` (g). Committed by the procedure below.
  - **F-31.2** `Player::SelfRegister`, `SessionToken::ValidateSessionToken`, the 13 fixtures, `SessionCapTest`, `AuthorizeClientLabelTest`, the digest migration and its classification entry, cases (c), (h), (i), (j). It does not touch the auth file, so it commits normally (the hook runs).
- v1 consumers: tokens are opaque, so `Authorize`, `WhoAmI`, `DestroySession` and every method taking `Token` behave as before for callers, and existing sessions survive the migration because their rows are hashed in place. The one intended behaviour change is that a suspended player's token stops working on v1, as it already does at the v2 boundary; the PR lists it for the consumer notes (V-09, V-11).
- Commit procedure (the deliberate override of the pre-commit hook, which normally unstages this file):
  1. Work in a dedicated worktree created from `master` (`git worktree add .worktrees/session-token-digest -b security/session-token-digest master`). The maintainer's local login bypass exists only in the main checkout's working tree, so it is absent here. Never copy the file from the main checkout.
  2. Before staging, prove the bypass is absent: `git diff master -- system/lib/ork3/class.Authorization.php` shows no change to either password comparison in the login path, and only the hunks this entry describes.
  3. Stage explicit paths only and read `git diff --cached` in full; `git diff --cached --stat` lists exactly this task's files.
  4. Commit F-31.1 with `git commit --no-verify`; the hook would otherwise unstage the file (its formatter is skipped too, which is wanted: the file must not be reformatted). The commit message states that the hook was bypassed on purpose for decision U8.
  5. Verify with `git show --stat HEAD` and `git show HEAD -- system/lib/ork3/class.Authorization.php`; any unexpected hunk means reset and redo.
  6. Open one focused PR (`Bugfix:` prefix) containing both sub-task commits and nothing else; its description states the three-step deploy order (widen migration, code, digest migration). An Opus reviewer reads the auth-class diff line by line before merge.
  7. After merge, the maintainer re-applies their local bypass to the main checkout if they still want it; agents never touch that copy.
- Accept: tests prove (a) after login the stored value is the digest and the returned token works; (b) a session row created before the migration works during the transition and is rewritten to its digest on use; (c) after the migration every row is 64 characters and the old tokens still validate; (d) presenting a stored digest as a token is refused; (e) `RotateSession`, `DestroySession`, `DestroySessionsForUser` and `ListSessionsForToken` (including `current`) work with digests; (f) eviction at the cap of six still invalidates the memo; (g) `IsAuthorized` refuses a suspended player with an empty or future `suspended_until`, accepts a past one, and accepts `active = 0`; (h) both migrations are idempotent; (i) `SelfRegister` stores the digest in the mirror and returns a raw token that `IsAuthorized` accepts; (j) `ValidateSessionToken` accepts the raw token against a digest mirror and refuses the digest itself; (k) after the widen migration alone, the old code path (32-character tokens) still logs in and validates. Login-related tests run in this clean worktree; the existing unit and integration suites pass, including `SessionCapTest` and `AuthorizeClientLabelTest`.

### Wave 1B (parallel, after F-02)

**F-03 HTTP primitives and error boundary** · Sonnet · ~350
- Files: bodies of `Request`, `Response`, `Problem`; new `src/Kernel/Emitter.php`, `src/Kernel/Middleware/{RequestId,ErrorBoundary,CredentialsInQuery}.php`; tests `tests/Unit/Api/Kernel/{RequestTest,ResponseTest,ProblemTest,ErrorBoundaryTest,CredentialsInQueryTest}.php`.
- Must: `fromGlobals` lower-cases header names, reads `Authorization` from `HTTP_AUTHORIZATION`, takes `clientIp` from `REMOTE_ADDR` only, and derives the path: `REQUEST_URI` without its query string and with a leading `/api` stripped (nginx sends `/api/v2/...`; routes are `/v2/...`, 3.9), or, only when `ENVIRONMENT` is `DEV` or `TEST`, the `_path` query parameter; otherwise the path stays as given and routing answers 404. `fromGlobals` never throws and never answers: when the query holds a parameter named `token`, `Token`, `key` or `x-ork-key` it records the names in `$request->queryCredentials`, and the `CredentialsInQuery` middleware (inside `ErrorBoundary`, 3.10) throws `400 credentials_in_query`, so that response gets a request id, a problem body and a usage row. `Response::json` encodes with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR` and never `JSON_NUMERIC_CHECK`. `Problem::toArray` emits `type` (`https://ork.amtgard.com/api/v2/problems/<code>`), `title` from `ErrorCodes::TITLES[$errorCode]` (the constructor's `$title` is only the exception message, for logs), `status`, `code`, `detail` when set, `errors` when not empty, and `request_id`. `ErrorBoundary` converts `Problem` to `application/problem+json` with the problem's headers and `Cache-Control: no-store` (errors are always `no-store`, overview 6.5), any other `Throwable` to a 500 with code `internal_error` and no message leakage, logging the original with the request id; it never throws.
- Accept: tests cover each rule; a thrown `\Error` yields a body with only `type,title,status,code,request_id`; two `Problem`s with the same code and different constructor titles emit the same `title`; `/api/v2/ping` and `_path=/v2/ping` (TEST) both give the path `/v2/ping`, and `_path` is ignored when `ENVIRONMENT` is unset; `?token=x` reaches the kernel and comes back as a 400 problem with `X-Request-Id`.

**F-04 Router** · Sonnet · ~250
- Files: `src/Kernel/Router.php`, `src/Kernel/Middleware/RouteMatch.php`, `tests/Unit/Api/Kernel/RouterTest.php` (uses a fixture route table in the 3.9 shape).
- Must: static lookup first, then the per-method regex list; `HEAD` falls back to `GET`; unknown path → 404 `not_found`; known path with another method → 405 with `Allow`; trailing slash is not equivalent (404); integer path params are cast to int only when they are 1 to 10 digits and within 1..4294967295, otherwise 404 (no float overflow, no id 0). The Router is the only place that casts or range-checks path params; it writes them typed into `$request->params`, and the validator (F-05) never coerces them again.
- Accept: 12+ table-driven cases including regex-meta characters in paths and a path longer than 2,000 bytes (404).

**F-05 Schema validator** · Sonnet · ~400
- Files: `src/Kernel/Validation/SchemaValidator.php`, `src/Kernel/Validation/PatternSubset.php` (the pattern-subset checker), `src/Kernel/Middleware/InputValidation.php`, `tests/Unit/Api/Kernel/SchemaValidatorTest.php`.
- Input: compiled nodes in the 3.13 shape (the route's `params`, `query` and `body`). F-16 builds the compiler a wave later, so every test uses hand-written arrays in exactly that shape.
- Supported keywords, published as `SchemaValidator::SUPPORTED_KEYWORDS` (the only ones the linter allows in request schemas; F-19 imports the constant and `PatternSubset` instead of keeping its own lists): `type` (string, integer, number, boolean, array, object, and `[T, 'null']`), `enum`, `const`, `format` (`date`, `date-time`, `local-date-time` (`YYYY-MM-DDTHH:MM[:SS]`, no offset), `time` (`HH:MM`), `email`, `uri` restricted to http/https/mailto, `int32`, `int64`), `pattern` limited to the subset PCRE and ECMA-262 agree on (no lookbehind, no possessive quantifiers, no `\A`/`\z`; the linter checks), `minimum`, `maximum`, `minLength`, `maxLength`, `pattern`, `minItems`, `maxItems`, `uniqueItems`, `items`, `properties`, `required`, `additionalProperties: false`, `default`.
- Must: query strings are coerced to the declared type (`"12"` → 12, `"true"` → true, comma lists → arrays when `items` is declared); path params arrive already cast by the Router (F-04) and are validated as typed values, never coerced again; body values (`$request->body`, parsed by `BodyLimits`) are never coerced; unknown body properties fail; unknown query parameters are ignored (browser libraries add cache-busters such as `_=`; the credential names are already refused by `CredentialsInQuery`, F-03); `InputValidation` writes the results to `$request->input['query']` and `$request->input['body']` (the two halves 3.6 references read); every failure becomes one entry in `Problem::errors` whose `field` is the location plus a dotted path (`path.player_id`, `query.limit`, `body.items[2].name`, `header.idempotency-key`); all failures reported, not just the first.
- Accept: 40+ cases; a 64 KiB body validates in under 5 ms.

**F-06 Presenter and visibility** · Sonnet · ~350 · Opus reviews at F-30
- Files: bodies of `Presenter`, `Subject` (`Tier` is a constants class written by F-02); `src/Kernel/Visibility/{RuleRegistry,Rules/PlayerRealName,Rules/PlayerEmail}.php`; `tests/Unit/Api/Kernel/PresenterTest.php`.
- Input: compiled schemas in the 3.13 shape (`visibility`, `nullable`, `required`, `format`, inlined `$ref`s); tests use hand-written arrays in that shape because F-16 comes a wave later. `Subject` holds kind and id only and does no I/O; the home park and kingdom of a player subject are resolved by `Context::tierFor` (F-20) through `ApiFacts`, so F-06 needs no facts.
- Must: `present()` receives the viewer's tier **set** (`array $viewerTiers`, from `Context::tierFor`); output contains exactly the schema's declared properties whose `visibility` is a tier in that set (the set already lists every lower tier the viewer holds, 3.2), or a named rule that returns true; undeclared input keys are dropped; a property hidden by tier is omitted (never `null`); a visible declared key missing from the input is emitted as `null` when the schema marks it nullable, and otherwise is a contract bug: throw in DEV/TEST, log and omit in production (lint SC-05 makes every `public` property `required`); `date-time` values are converted from the server time zone (`date_default_timezone_get()`) to UTC with `Z`, while `local-date-time`, `date` and `time` values pass through unchanged (standards section 3 of the agent text); values are cast to the declared type (a string property holding `"00123"` stays a string; an integer property holding `"12"` becomes 12); nested objects and arrays recurse; tier order `public < authenticated < self/officer < admin` with `self` and `officer` independent (a viewer may hold both, and holding one never implies the other); named rules receive the tier set and `ruleFacts` and return bool. `ruleFacts` are built by the `Present` middleware (F-20) from `ApiFacts::player_scope` of the response subject (for example `show_given`, `show_surname`, `show_email`, `restricted`); tests inject them.
- Accept: tests include a PII canary (input carries `password_salt`, `token`, `UserName`; none appear in output for any tier unless declared); a viewer holding `['self']` sees self-only fields but not officer-only ones, `['officer']` the reverse, and `['self','officer']` both.

**F-07 Migration** · Sonnet · ~150
- Files: `db-migrations/<commit-date>-api-v2-core.sql` (3.11 exactly, including `ork_api_key.rotation_grace_days` and `ork_api_idempotency.response_headers`; idempotent), entry in `tools/ork-db/manifests/migration-classification.json5` (`"class": "S", "render": "full"`). Nothing else: the key fixture belongs to F-11, which builds keys with `ApiKey`'s own code.
- Note: F-31 adds its own entries to the same classification file on `master`; when `master` is merged into the phase branch, keep both sides' entries.
- Accept: migration applies twice without error on both databases; `php tools/ork-db/cli.php drift-check --strict` shows no new failure (the known local catalog-hash failure on `ork_class` is pre-existing and must not be "fixed").

**F-08 Cursor codec and DomainResult** · Sonnet · ~250
- Files: bodies of `Cursor`, `DomainResult`; tests `tests/Unit/Api/Kernel/{CursorTest,DomainResultTest}.php`.
- Must: cursor = base64url of JSON plus a 16-byte HMAC with `ORK_API_CURSOR_SECRET`; tampering → 400 `invalid_cursor`. The signed payload includes the operation id and a hash of the normalised filter and sort parameters, so a cursor replayed against another endpoint or with changed filters is 400 `invalid_cursor` rather than a silently wrong page (signatures in 3.3). `DomainResult` implements 3.8 for the three shapes, including `Success()` detail extraction and `null`/`false` handling in `raw`. Domain `Error`/`Detail` text becomes a problem `detail` only after sanitising: dropped entirely (generic text instead, original logged with the request id) when it contains a newline, `<`, a table name (literal pattern `/\bork_[a-z_]+/`), a SQL keyword followed by whitespace, `Array (` or a 32-hex token; otherwise truncated to 200 characters. Some legacy methods put SQL text or request dumps in that field. Rule 1 and gate 1 apply to this file too: it never references `DB_PREFIX`, and the keywords are matched by one case-insensitive regex that contains none of gate 1's literals (for example `/\b(?:sel(?=ect\s)|ins(?=ert\s)|upd(?=ate\s)|fro(?=m\s)|whe(?=re\s))/i`), so the gate needs no exception.
- Must, cursor secret (3.12, fail closed): outside `DEV`/`TEST`, when `ORK_API_CURSOR_SECRET` is empty, shorter than 32 bytes or equal to `ORK_API_DEV_CURSOR_SECRET`, `Cursor::encode` and `Cursor::decode` throw 400 `invalid_cursor` and log once; in `DEV`/`TEST` the dev secret is accepted. F-30 checks this path.
- Accept: the flat/nested distinction is tested with the real shapes copied from `Player::AddAward` and `Kingdom::GetKingdomDetails` returns; the sanitiser drops text containing `ork_mundane`, `SELECT x`, `update y`; the cursor codec refuses with the dev secret when `ENVIRONMENT` is unset; `grep -E 'DB_PREFIX|SELECT |INSERT |UPDATE ' src/Kernel/DomainResult.php` finds nothing.

**F-09 Rate limiter** · Sonnet · ~400
- Files: `src/RateLimit/{Limiter,Store,MemcachedStore,ArrayStore,Limits,Semaphore,UsernameFold}.php`, `src/Kernel/Middleware/{RateLimit,AuthFailGuard}.php`, `tests/Unit/Api/RateLimit/LimiterTest.php`, and the `Memcached` stub in `tests/bootstrap.php` (lines 30-57: add `increment`, `decrement` and `add` with memcached semantics: `increment`/`decrement` return `false` on a missing key, `add` returns `false` when the key exists; the stub's other methods stay as they are).
- Must: fixed one-minute windows keyed `rl:{bucket}:{id}:{minute}` using memcached `increment` with a 120 s TTL (`MemcachedStore` reuses the `Memcached` instance on `Ork3::$Lib->ghettocache->memcache`; host PHP has no memcached extension, so unit tests use `ArrayStore`, and `KernelFactory` (F-20) picks `ArrayStore` when `ENVIRONMENT=TEST` unless a test injects a store); buckets and defaults from overview 6.4 held in `Limits`; the principal comes from `$request->principal` (set by `KeyAuth`/`BearerAuth`, F-17) and the key's own `rate_per_minute`/`quota_per_day` override the tier defaults when non-zero; cost-weighted consumption; daily quota per key through an **injected** callable `fn(int $keyId): int` cached 60 s (`ApiUsage::calls_today` arrives in F-12, a wave later; `KernelFactory` wires it; tests pass a fake); per-IP **daily** caps as memcached day-window counters in `Limits` (`rl:{bucket}:{id}:d{Ymd}`, TTL 2 days): anonymous 2,000/day per IP, and 5,000/day per IP inside a publishable key (overview 6.2 and 6.4); headers `RateLimit-Limit/Remaining/Reset`; 429 `rate_limited` with `Retry-After`; store failure → allow and log once per minute, except the buckets marked fail-closed in overview 6.4 (login, self-registration, failed authentication), which answer 503 `unavailable`. IP bucket ids: IPv4 as is, IPv6 truncated to its /64. Username bucket ids: F-24 uses `sha256` of the database collation weight of the trimmed username (`ApiDataAccount::username_weight`, trailing space weights stripped) for every attempt, whether or not the account exists, so a lockout reveals nothing; `UsernameFold::fold` (the earlier rule, kept as a utility) is: `trim`, then `iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', …)`, then `mb_strtolower` (no `intl`: `Normalizer` does not exist in the 8.1 images, rule 4; adding `php8.1-intl` to the images would be a deploy change and is not part of this task). Also: the `auth_fail` bucket used by `AuthFailGuard` (3.10); the per-key and site-wide login-failure counters (overview 5.3); site-wide daily upstream counters (`ORK_API_GEOCODE_DAILY_GLOBAL`, `ORK_API_WEATHER_ARCHIVE_DAILY_GLOBAL`); and a `Semaphore` (memcached `add`-based slots with a 30 s lease) used for the site-wide report and explorer concurrency limits, `503 busy` when no slot is free.
- Accept: deterministic tests on `ArrayStore` with an injected clock; a test proves two keys do not share a bucket and that the per-minute and per-day per-IP sub-limits inside a publishable key apply; the anonymous per-IP daily cap applies; the daily key quota uses the injected callable; `Bob`, `bob ` and `BÖB` share one username bucket, verified inside the 8.1 container (`docker exec ork3-php8-app php …`) as well as on the host, because `iconv` transliteration depends on the platform; two addresses in the same IPv6 /64 share a bucket; the login bucket answers 503 when the store throws; a test against the extended `Memcached` stub proves `increment`/`add` semantics.

**F-10 CORS, security headers, body limits** · Sonnet · ~300
- Files: `src/Kernel/Middleware/{Cors,SecurityHeaders,BodyCap,BodyLimits}.php`, a `Cors::preflight(): void` static (emits the preflight response; F-20 calls it from `index.php` before `bootstrap.php`, loaded through `autoload.php` only, so it may not touch `startup.php`, the database or `Ork3`), tests.
- Must: implement overview 6.5 for headers and preflight. `SecurityHeaders` and `Cors` decorate every response on the way out, rendered problems included (they sit outside `ErrorBoundary`, 3.10). Origin **refusal** is not decided here: `KeyAuth` (F-17) owns the 403 `origin_not_allowed` and the `key.secret_in_browser` event, because `Cors` runs before any key is verified. `Cors` reads `$request->principal` after `$next` returns and sets the header: keyless → `Access-Control-Allow-Origin: *`; publishable key with an allow-list → echo the request origin when it matches; secret key → no `Access-Control-Allow-Origin`; never `Access-Control-Allow-Credentials`. Body limits are split (3.10): `BodyCap` runs before routing, caps every body at 6 MiB and accepts only JSON or multipart content types (413, 415); `BodyLimits` runs right after `RouteMatch` and enforces the route's `max_body` and `body_types` (413, 415, spec 6.3), parses JSON with depth 32 into `$request->body` (400 `bad_request` on malformed), and exposes multipart files only on routes that declare `multipart/form-data`.
- Accept: tests (with a fake principal on the request) for keyless wildcard, matching origin echoed, non-matching origin with a publishable key gets no `Access-Control-Allow-Origin` (the 403 itself is F-17's test), no `Access-Control-Allow-Origin` on a secret-key response, headers present on a problem response, `Strict-Transport-Security` present, absence of `Access-Control-Allow-Credentials` in every case; a 7 MiB body is 413 before routing; a 70 KiB body on a 64 KiB route is 413 after routing; `Cors::preflight()` runs with only `autoload.php` loaded.

### Wave 1C (two steps: F-12, F-13, F-14, F-16 and F-33 in parallel first; F-11 and F-15 start after F-12 and F-14 have merged)

**F-11 ApiKey domain class and key fixture** · Sonnet · ~600, dispatched as two sequential sub-tasks in one worktree (F-11.1 format, hashing, pepper, issue, verify, finders, `touch_last_used` and the fixture; F-11.2 acting keys: request, confirm, decline, expiry, `list_owner_keys`, plus `update_key`, `rotate_key`, `set_status`) · wave 1C step 2 · needs F-07, F-12 (`ApiAudit::write_event`), F-14 (`ApiFacts::account_state`)
- Files: `system/lib/ork3/class.ApiKey.php`, `tests/Integration/Api/ApiKeyTest.php`, `tests/Support/ApiKeyFixture.php` (moved here from F-07; registered by F-01's `Support/Api*.php` loader, so this task does not edit `tests/bootstrap.php`).
- Must, fixture: `ApiKeyFixture::create()` (same shape as the other fixtures: `final class`, PDO constructor, static `create()`), `->seedApiKey(array $overrides): array` returning `['key' => <full key>, 'row' => <record>]`, `->cleanup()`. It builds keys only through `ApiKey::generate_key` and `ApiKey::hash_key` (no second copy of the format or the HMAC) and writes the row with the fixture's PDO.
- Must, pepper: `pepper_ok()` implements 3.12 (outside `DEV`/`TEST`, empty, under 32 bytes or equal to `ORK_API_DEV_PEPPER` → false); `hash_key` picks the pepper by version (`ORK_API_KEY_PEPPER_VERSION` → current pepper, one less → `ORK_API_KEY_PEPPER_PREVIOUS`); every write of `secret_hash` also writes `hash_version = ORK_API_KEY_PEPPER_VERSION` explicitly. `verify_key` assumes the caller checked `pepper_ok()` (KeyAuth answers 503; `bin/api-key` refuses), and returns null when it is false, as a second guard.
- Must: key format from overview 5.1 (`generate_key`); prefix generated until unique; `verify_key` parses, loads by prefix, compares with `hash_equals`, computes state (revoked > suspended > expired > active) and never returns `secret_hash`; `touch_last_used` updates `last_used_at` and `last_client` at most once per 60 s per key (F-17 calls it); `issue_key` validates scopes against `Scopes::ALL` and refuses `public` (implicit, not a storable scope, overview 5.4), forbids `Scopes::PUBLISHABLE_FORBIDDEN` on publishable keys, requires the owner to exist and be unrestricted through `ApiFacts::account_state(owner).restricted_now` (no second copy of the restriction rule), and for any `admin:*` scope requires the owner to be an ORK admin (`AuthorizationGate::check`); `issue_key` refuses `acts_as_owner`. Acting keys (overview 5.2) go through `request_owner_key`, which requires a secret key, a non-empty `allowed_ips`, an `expires_at` within 365 days and no `Scopes::ACTS_AS_OWNER_FORBIDDEN` scope, writes a `pending` row with an empty `secret_hash` and a `key.requested` audit row, and returns no key material whoever the caller is (the CLI included). `confirm_owner_key` succeeds only for the owner (`$owner_id === owner_mundane_id`), only on a `pending` row younger than 7 days, and only when the owner is not `restricted_now` (`ApiFacts::account_state`); it generates the secret, stores its hash, sets `status = 'active'` and `owner_confirmed_at`, writes `key.owner_confirmed`, and returns the key once. Password verification is the caller's job (F-32 calls `ApiDataAccount::verify_password` first). `decline_owner_key` (owner only) revokes a pending row (`key.owner_declined`); `expire_pending_requests` revokes stale ones (`key.request_expired`); `list_owner_keys` returns, for each pending or active acting key of the owner, the record without key material plus `created_by` and that admin's persona (F-32 shows "requested by"). `update_key` on an active acting key accepts only narrowing changes (fewer scopes, fewer IP ranges or origins, an earlier expiry) and refuses anything else; `rotate_key` validates `$grace_days` in 0..30 (spec 5.5; anything else is refused); on an acting key it creates the successor through `request_owner_key`, stores the grace days in the successor's `rotation_grace_days`, and leaves the old key active until the successor is confirmed, when `confirm_owner_key` sets the predecessor's `expires_at` to now + `rotation_grace_days`. `verify_key` returns null (caller answers `invalid_key`) on a wrong secret before looking at state, verifies a row at `ORK_API_KEY_PEPPER_VERSION` − 1 against `ORK_API_KEY_PEPPER_PREVIOUS` and re-hashes it to the current version; `rotate_key` on any other key copies settings, links `rotated_from_id`, sets the old key's `expires_at` to now + grace; every mutation writes `ApiAudit::write_event` (F-12) with before and after minus key material. `set_status` performs no ownership check (3.5); F-32's model checks ownership before calling it.
- Accept: tests for each rule, plus: the stored row never contains the secret; verifying with a wrong secret and a right prefix fails, and fails identically for a revoked key; a revoked key with the right secret reports `revoked`; `issue_key` with `acts_as_owner` is refused; a requested acting key has no usable secret and `verify_key` rejects anything presented for its prefix; only the owner can confirm it, a confirmation after 7 days or by a restricted owner fails, and a declined or lapsed request can never be confirmed; rotating an acting key leaves the old one working until the successor is confirmed; widening an active acting key is refused and narrowing it works; a publishable key cannot hold `admin:read`; `issue_key` with scope `public` is refused; a grace of 31 days is refused; a confirmed acting successor starts the predecessor's grace period from `rotation_grace_days`; a row hashed at the previous version verifies once and is stored at the current version, and a row two versions old does not verify; a new row carries the current `hash_version`; with the dev pepper and `ENVIRONMENT` unset, `pepper_ok()` is false and verification refuses; `touch_last_used` twice within 60 s writes once; a key built by `ApiKeyFixture` verifies through `verify_key`.

**F-12 ApiUsage and ApiAudit** · Sonnet · ~350 · wave 1C step 1 (F-11 waits for it) · needs F-07
- Files: `system/lib/ork3/class.ApiUsage.php`, `system/lib/ork3/class.ApiAudit.php`, `bin/api-maintenance.php`, `tests/Integration/Api/{ApiUsageTest,ApiAuditTest}.php`, and a minimal edit to `system/lib/ork3/class.DangerAudit.php`: `private static $REDACTED_KEYS` (`:19-24`) becomes `public const REDACTED_KEYS` (its one reader, `scrub()` at `:44`, switches to `self::REDACTED_KEYS`) and gains `authorization`, `xorkkey`, `secrethash`, `idempotencykey` (spec 6.6: "its redaction list gains the new header and field names"). `DangerAudit` is not on the JSON bridge whitelist and constants are not bridge-callable, so this exposes nothing on v1.
- Must: `record_call` is one `INSERT … ON DUPLICATE KEY UPDATE` with bucket increments, swallows all errors, sanitises `endpoint` to `[A-Za-z0-9_./:-]` and 96 chars, labels `client` with `ork_session_client_label()`. `write_event` JSON-encodes `detail` after removing any key whose normalised name (lower-cased, `_` and `-` removed, as `DangerAudit::scrub` compares) is in `DangerAudit::REDACTED_KEYS`; there is no second list. Burst events (3.11) are aggregated in memcached per minute per (event, key, IP or username bucket) and flushed as one row with a count: the first `write_event` for the same aggregate in a later minute writes the previous minute's row, and `bin/api-maintenance.php` flushes any left over. `purge_expired` implements the retention in overview 6.6. `bin/api-maintenance.php` (new, CLI only, refuses a web SAPI) calls only `ApiAudit::purge_expired` in this task, with no class-exists guards; when wave 1D merges, the orchestrator adds the `ApiIdempotency::purge_expired`, `ApiActorSession::purge_stale` and `ApiKey::expire_pending_requests` calls directly (all classes exist by then). The repo has no daily job runner (each `bin/*.php` job documents its own host cron line, e.g. `bin/refresh-weather.php:5-7`): the script's header comment carries its cron line, and F-25's runbook schedules it.
- Accept: concurrent-safe upsert test (two calls, one row, calls = 2); readers return typed arrays; a `detail` carrying `Authorization`, `X-Ork-Key`, `secret_hash`, `Idempotency-Key` or `current_password` is stored without them; the existing DangerAudit tests still pass after the constant change.

**F-13 Idempotency and preconditions** · Sonnet · ~350 · wave 1C step 1 · needs F-07
- Files: `system/lib/ork3/class.ApiIdempotency.php`, `src/Kernel/Middleware/{Preconditions,Idempotency}.php` (two middlewares at the positions in 3.10), tests (integration for the class, unit for the middlewares with a fake).
- Position (3.10): `Idempotency` wraps `CacheHeaders`, `Present` and the handler, so the response it receives from `$next` is the final presented one (status, body, `Location`, `ETag`), and that is what it stores and replays.
- Must: `required` routes without the header → 400 `idempotency_key_required`; key 8 to 128 visible ASCII chars; the request hash is SHA-256 over method, the matched path, the canonical JSON of the validated body (keys sorted) or the raw bytes for multipart (**as amended by CL-IDEM:** an HMAC-SHA256 under `ORK_API_IDEMPOTENCY_SECRET`, with credential-named fields replaced by a keyed digest first, and a response carrying a credential stored without its body); same key + same request hash → stored response (status, body and the `Location`/`ETag` headers, kept in `response_headers` through `complete_request(..., array $headers)`) replayed with `Idempotent-Replayed: true`; same key + different hash → 422 `idempotency_key_reuse`; in-progress → 409 `idempotency_in_progress` with `Retry-After: 1`; an unexpected failure, or an in-progress record older than its lease → 409 `idempotency_outcome_unknown` (never run again); stored outcomes are the handler's own: 2xx, and 409/410/422 raised by the handler or `DomainResult::orThrow`; on 503 or 429 the record is deleted with `ApiIdempotency::abandon_request($id)` so the client can retry with the same key; a body over 64 KiB stores only status and headers (3.11); routes with `if_match` and no `If-Match` → 428. Expose `$request->header('if-match')` parsing helper `Preconditions::etagMatches`.
- Accept: replay test proves the handler ran once and the replay carries the original `Location` and `ETag`; a handler exception leaves no record and a retry with the same key runs the handler again.

**F-14 ApiFacts** · Sonnet · ~700, dispatched as two sequential sub-tasks in one worktree (F-14.1 `account_state`, `session_meta` and every `*_scope` method; F-14.2 `child_scope`, all kinds) · wave 1C step 1 (F-11 and F-15 wait for it) · needs F-07 (for test DB state only) and F-31 (digest helper)
- Files: `system/lib/ork3/class.ApiFacts.php`, `tests/Integration/Api/ApiFactsTest.php`, `tests/Support/ApiFactsFixture.php` (new, same shape as the other fixtures, registered by F-01's `Support/Api*.php` loader; created in F-14.1, extended in F-14.2). Reuse the existing fixtures where they cover a table (`PlayerProfileFixture`, `CourtFixture`, `EventPlanningFixture`, `SurveyOrgFixture`); they do not seed units, qualification tests, bonus credits, calendar items, recommendations and their seconds, notifications, attendance links, park days or kingdom awards, so `ApiFactsFixture` seeds those.
- Must: every method in 3.5, one bound-parameter query each, per-request memo, `null` for unknown ids, integer and boolean typing of results. Read the real column names from the tables (`SHOW CREATE TABLE`) before writing each query. `account_state.restricted_now` follows overview 5.2 exactly (`penalty_box`, or `suspended` with `suspended_until` empty, `'0000-00-00'` or today or later); `active` is reported but never makes `restricted_now` true. This is the spec's effective-suspension rule for token checks, deliberately not the website-login rule (login refuses any `suspended = 1`, `class.Authorization.php:374` and the other login paths); do not describe it as "the same rule as login". `session_meta` reads `ork_session` by the bound digest (`SessionTokenDigest::digest_token`, F-31) only, without updating it. It has **no** raw-form fallback: v2 always calls `IsAuthorized` first (F-17), and F-31's dual read rewrites a raw-form row to its digest on that hit, so the one copy of the transition logic stays in the auth class. There is no `survey_scope`: the survey policies load the survey row with `Survey::getRow` (F-18). `child_scope` covers every kind listed in its doc comment with one `match` arm and one query each; an unknown kind throws `\InvalidArgumentException` (a programming error, not a 404).
- Accept: one test per method for hit and miss; for `child_scope`, one hit and one miss per kind; `restricted_now` cases for a past, a future and an empty `suspended_until`, and for `active = 0`; `session_meta` finds a row stored as the digest and does not find one stored raw.

**F-15 Actor sessions, session fixture and bridge isolation tests** · Sonnet · ~400 · wave 1C step 2 · needs F-07, F-14 (`ApiFacts::account_state`), F-31
- Files: `system/lib/ork3/class.ApiActorSession.php`, `system/lib/ork3/class.ApiDataAccount.php` (created here with only `verify_password(int $player_id, string $password): bool`; F-24 owns the file afterwards), `tests/Support/ApiSessionFixture.php` (rule 7's public session helper, registered by F-01's `Support/Api*.php` loader), `tests/Integration/Api/{ApiActorSessionTest,ApiDataAccountTest}.php`, `tests/Unit/Api/BridgeIsolationTest.php`, `tests/fixtures/api-bridge/` (the negative fixture class).
- Must, `ApiSessionFixture`: same shape as the other fixtures (`final class`, PDO constructor, static `create()`); `seedSession(int $playerId): string` generates a 32-hex token, inserts an `ork_session` row storing `SessionTokenDigest::digest_token($token)` (72-hour expiry, like the existing private helpers) and returns the raw token; `cleanup()` deletes its rows. F-17, F-20 and F-28 use it; nothing else in the API suites seeds sessions.
- Must, `verify_password`: checks a password without creating a session, writing a tally or changing any row. It accepts both forms the login accepts (`class.Authorization.php:369-374`): `Authorization::KeyExists($salt, strtoupper(trim($username)) . trim($password))` (current form) and the legacy `KeyExists($salt, trim($password))`. It is read-only: where the login re-salts a legacy password (`SaltPassword`, `:370`), `verify_password` does not. It does not judge account state (callers do). F-22's step-up and F-32's owner confirmation call it in waves 1D and 1E, before F-24 exists, so this is its full behaviour.
- Must: `begin_actor_session` returns `''` when the key is not `acts_as_owner` or `ApiFacts::account_state(owner).restricted_now` is true; otherwise it generates `bin2hex(random_bytes(16))`, inserts one `ork_session` row directly with bound parameters (`mundane_id` = owner, `token` = `SessionTokenDigest::digest_token(<generated>)`, `created` = `last_seen` = now, `expires` = now + 300 s, `user_agent` = `ApiKey/<prefix>`, `ip` = `REMOTE_ADDR`), reads it back by that digest (Yapo swallows insert errors), and returns the raw generated token. It never calls `Authorization::CreateSession`: that path evicts the owner's least-recently-used device sessions at the cap of 6 and writes the sign-in tally. `end_actor_session` deletes the row by digest; `purge_stale` deletes rows with `user_agent LIKE 'ApiKey/%'` and (`expires < NOW()` or `created` older than 300 s, DB clock: v1's `ValidateSessionByToken` slides `expires` to 30 days once a request outlives 60 s, so a crashed long request would otherwise survive); `begin_actor_session` also registers a shutdown function that ends its tokens (`end_actor_session` is idempotent), so fatals and timeouts clean up. The maintenance purge must run at most hourly, never more often than needed to bound leaked rows, and must not be run so often that it races live requests (the 300 s created-age rule already exceeds any request). `BridgeIsolationTest` asserts (a) the whitelist array in `orkservice/Json/index.php` (`:19-45`) equals the 25 known names, (b) for every class in `system/lib/ork3/class.Api*.php` no public method name passes the bridge's name rule (`class.JsonServer.php:397-410`) in any capitalisation (i.e. every public method contains `_`), (c) no `Api*` class is in the whitelist. It runs in the DB-free suite (`tests/Unit/Api`, no `startup.php`): it reads the whitelist by parsing the PHP source (no `include` of `index.php`) and loads `system/lib/ork3/class.Ork3.php` itself before requiring each `class.Api*.php` for reflection (their constructors do no I/O, rule 3). The checking logic is a function the test also runs against a committed negative fixture, `tests/fixtures/api-bridge/class.ApiBadExample.php` (an `Api*` class with one camelCase public method), and must reject it, so the negative path is tested in CI.
- Accept: tests pass in both `phpunit.xml.dist` and `phpunit.api-unit.xml.dist`; the isolation check rejects the committed negative fixture; `verify_password` accepts the current and the legacy password forms, rejects a wrong password, and leaves `ork_mundane` and `ork_session` unchanged (login-related assertions run in a clean worktree, the main checkout carries a local password bypass); a session from `ApiSessionFixture` is accepted by `IsAuthorized`; an owner already holding six sessions keeps all six after `begin_actor_session` and `end_actor_session`; the token is not valid after `end_actor_session`; the stored row holds the digest, never the returned token; a restricted owner gets `''`.

**F-16 Spec generator core** · **Opus** · ~600, dispatched as two sequential sub-tasks in one worktree (F-16.1 scanner, compilers and determinism; F-16.2 `OpenApi.php`, envelope synthesis and the access line) · needs F-02
- Files: `tools/api-spec/build.php`, `tools/api-spec/src/{Scanner,RouteCompiler,SchemaCompiler,SpecWriter}.php`, `.php-cs-fixer.dist.php` (add `->exclude('orkservice/Api/generated')` to its existing `exclude()` list, moved here from F-27 so the exclusion exists before the orchestrator commits the first regenerated PHP at the end of wave 1C; the hook's formatter, `.githooks/pre-commit:114-142`, would otherwise reformat it and every `--check` would report drift), `orkservice/Api/src/V2/OpenApi.php` (the `#[OA\Info]`, servers, tags, security schemes `orkKey` (apiKey header `X-Ork-Key`) and `bearer`, shared parameters and the shared problem responses `Problem400…Problem503`, envelope helpers), `tests/Unit/Api/Spec/CompilerTest.php` with fixture resources under `tests/fixtures/api-spec/`.
- `OpenApi.php` is complete on day one, so no fan-out task ever edits it (it is the one file every task would otherwise touch):
  - `servers`: one entry, `https://ork.amtgard.com/api` (spec paths start with `/v2/`). The explorer overrides it with the page's own origin (F-26), so Try-it on staging or a dev box never calls production.
  - Tags, one per catalog family, each with a description: Meta, Reference, Sessions, Me, Account, Players, Player awards, Player records, Kingdoms, Parks, Units, Events, Calendar, Attendance, Recommendations, Courts, Media, Reports, Recap, Explorers, Search, Weather, Era Phoenice, Live, Surveys, Qualification tests, Bonus credits, IdP, Admin.
  - Shared path parameters for every canonical name in catalog section 0 (`PlayerId` for `player_id`, `OccurrenceId`, `LinkToken`, …), plus `Limit` (default 50, 1 to 200), `Cursor`, `IdempotencyKey`, `IfMatch`, `IfNoneMatch`.
  - `Problem` schema with `code` as an `enum` generated from `ErrorCodes` (so generated clients get the closed list), and the fixed `type` URI `https://ork.amtgard.com/api/v2/problems/<code>`; `title` is fixed per code and its text comes from `ErrorCodes::TITLES` (the same map `Problem::toArray` emits, documented per code in the schema description), `detail` varies per occurrence.
  - Envelope synthesis: a response attribute refers to `<Name>Envelope` or `<Name>ListEnvelope`, and the `SpecWriter` creates those components from the data schema `<Name>`. Single: `{data: <Name>, meta?: object, links: {self}}`. List: `{data: <Name>[], meta: {next_cursor: string|null, count?: integer}, links: {self, next: string|null}}`, with `links` as paths from the server root (`/api/v2/…`). The `links` and `meta` shapes are components every envelope references (`ItemLinks`, `ItemMeta`, `ListLinks`, `ListMeta`; `OpenApi::envelopeParts()`). No volatile value (request id, timestamps of the call) is ever in a body, so a weak ETag over the body is stable.
  - Shared schemas `BatchItemResult` (`{id, status: ok|noop|duplicate|error, code?, detail?}`) for every per-item batch outcome (recommendation batches, court finalize, question imports, schedule batches).
- Must: scan `orkservice/Api/src/V2` with swagger-php, force `openapi: 3.1.0`, write `orkservice/Api/spec/openapi.v2.json` with stable key order and a trailing newline; compile `generated/routes.v2.php` (3.9) taking the handler from each operation's source context, and `generated/schemas.v2.php` in exactly the 3.13 shape (every validator keyword, `required`, nullability from `[T, 'null']`, `format`, `visibility` from `x-ork-visibility`, `$ref`s inlined, cycles fail the build), with route `params`/`query`/`body` compiled to the same node shape; F-05 and F-06 were built against hand-written arrays in that shape, so a fixture test feeds compiled output to both; compile `generated/v1-map.json` from `x-ork-replaces` (method → sorted list of operation ids). Output is deterministic (two runs are byte-identical); the PHP outputs are plain `var_export`-style arrays that php-cs-fixer never touches (this task adds the exclusion). `info.version` comes from a constant in `OpenApi.php`. The build never loads `startup.php`; it uses `orkservice/Api/autoload.php` and finds Composer's autoloader under `ORK_API_TOOLS_ROOT` first, then the local checkout, then the main checkout (rule 9; this extends the fallback in `04-standards.md` section 3, whose main-checkout step alone finds no swagger-php while the main checkout is on another branch). Because most viewers do not render `x-` extensions, the `SpecWriter` appends a generated line to every operation description, e.g. "Access: scope `players:sensitive`; policy officer with edit authority over the player's home park; cost 1; cached 60 s without a login", so the published page states the rule the router enforces.
- Accept: the fixture resource compiles to the expected arrays in the 3.13 shape; `SchemaValidator` and `Presenter` accept the compiled fixture schemas; the runtime never needs swagger-php (grep: no `OpenApi\` use outside attributes); the build runs on host PHP with `ORK_API_TOOLS_ROOT` set and prints the versions it used; `php-cs-fixer fix --dry-run --path-mode=intersection orkservice/Api/generated/routes.v2.php` (as the hook runs it) changes nothing.

**F-33 Shared-shell edits (docs link, third-party-script flag) and vendored key-page libraries** · Sonnet · ~200 plus vendored files · independent, wave 1C step 1 (decisions U6 and U18, overview D24; pre-flight R-40)
- Goal: the two decided edits to the live site shell, and nothing else under `template/default/`; plus pinned local copies of DataTables and Flatpickr so the key pages and the owner page load no third-party script.
- Files: `orkui/template/default/default.theme`; the one place the shell reads controller data from, only if the flag needs plumbing there; a test that renders the shell with and without the flag and logged in and out; `orkui/template/revised-frontend/script/vendor/` (new directory): DataTables 1.13.8 (`jquery.dataTables.min.js` and `.min.css`, the version the house already loads from `cdn.datatables.net`, e.g. `Kingdomnew_index.tpl:112`) and Flatpickr pinned to an exact release at least 14 days old (`flatpickr.min.js` and `.min.css`; the house loads an unpinned `cdn.jsdelivr.net/npm/flatpickr`, `Kingdomnew_index.tpl:1129-1130`), each file name carrying its version and each file downloaded from the package's published release and checked against the npm tarball; `orkui/template/revised-frontend/_key_page_vendor_assets.tpl` (new partial, same pattern as `_bonus_credit_assets.tpl`) that emits the four `<link>`/`<script>` tags with `integrity="sha384-…"` and a comment recording each file's source URL and version. jQuery itself is already local (bundled in `orkui/template/default/script/orkui.js`), so nothing else is needed. Other house pages keep their CDN tags; this task does not migrate them.
- Documented exception: this is the only task allowed to change `orkui/template/default/`. The PR description says the change was decided on 2026-11-24 (U6, U18) because `default.theme` is the live shell every page uses, not a legacy entry point, and that the "no entry points in `template/default/`" rule otherwise stands.
- Must, link (U6): one "API documentation" item in the header bar's Resources dropdown, linking to `Route=ApiDocs`, rendered only when a player is logged in (the same logged-in test the shell already uses for its account menu); logged-out visitors see no change.
- Must, flag (U18): a controller-set value `suppress_third_party_scripts` (boolean, default false) in the data the shell already receives. When true, the shell omits the tag-manager head snippet, the gtag block, the CDN analytics beacon and the tag-manager `noscript` iframe; nothing else changes. The shell's Google Fonts and cdnjs FontAwesome **stylesheets** (`default.theme:63-68`) stay: they are not scripts, and spec U18 covers scripts only. Pages that do not set it render exactly as today. A comment beside the guarded blocks names the flag and the pages that use it (F-22/F-23 key pages, F-26 explorer, F-32 owner confirmation); F-29 adds one line about it to `orkservice/Api/README.md`.
- Accept: a logged-in page shows the link and a logged-out page does not; a page with the flag makes no third-party **script** request (network panel, filter "JS"; font and FontAwesome stylesheet requests are expected) and a page without it is unchanged (rendered HTML identical apart from the link for logged-in viewers); the new menu item checked in both themes; a scratch page including `_key_page_vendor_assets.tpl` initialises a DataTable and a Flatpickr `altInput` with no request outside the origin, and every `integrity` value matches its file (`openssl dgst -sha384 -binary <file> | openssl base64 -A`).

### Wave 1D (parallel; F-32 moved to 1E because it reuses F-22's helper)

**F-17 Authenticators** · Sonnet · ~400 · needs F-11, F-14, F-15
- Files: `src/Auth/{KeyAuthenticator,BearerAuthenticator,PrincipalFactory}.php`, `src/Kernel/Middleware/{KeyAuth,BearerAuth,ScopeCheck}.php`, `tests/Integration/Api/AuthTest.php` (sessions from `ApiSessionFixture`, keys from `ApiKeyFixture`).
- Must: implement overview 5.2 exactly. The Principal is stored on `$request->principal` (3.1): `KeyAuth` sets it, `BearerAuth` replaces it; later middlewares and `Context` read it from there. `KeyAuth` first checks `ApiKey::pepper_ok()` whenever a key is presented and answers 503 `unavailable` when it is false (fail closed, 3.12; `verify_key` cannot express this). Key states map to 401 `invalid_key`, `key_revoked`, `key_expired`, 403 `key_suspended`; after a successful verification `KeyAuth` calls `ApiKey::touch_last_used($id, $client)` (the only caller; it rate-limits itself to once per 60 s). `KeyAuth` is the single owner of origin decisions (`Cors`, F-10, only sets response headers from the Principal): a publishable key with an `allowed_origins` list and a non-matching `Origin` → 403 `origin_not_allowed` (and an aggregated `origin.denied` event); IP allow-list mismatch → 403 `ip_not_allowed`. Bearer: 32 hex chars else 401 `invalid_token`; resolve with `Ork3::$Lib->authorization->IsAuthorized($token)`; then `ApiFacts::account_state`, rejecting `restricted_now` with 403 `account_restricted` (an inactive player is not restricted); then, when `ORK_API_SESSION_MAX_AGE_DAYS` > 0, `ApiFacts::session_meta` and 401 `token_expired` for a session created longer ago. Bearer without key → 401 `key_required`. `acts_as_owner` keys get the actor from `ApiActorSession::begin_actor_session` (the kernel ends it in `finally`); an `acts_as_owner` key with a Bearer token as well is 400 `bad_request`. A secret key presented with an `Origin` header → 403 `origin_not_allowed` plus a `key.secret_in_browser` event. `admin:*` scopes are dropped from the effective set unless the key's **owner** (`owner_mundane_id`) is an ORK admin on this request (spec 5.2: "the owner losing admin drops the scope's effect"; `AuthorizationGate::check`); admin routes additionally require the `admin` policy on the actor (F-18), so both must hold. Responses to 401 carry `WWW-Authenticate: Bearer` or `X-Ork-Key` as appropriate. `ScopeCheck` → 403 `insufficient_scope` naming the scope.
- Accept: matrix test over the six Principal rows of overview 5.2 plus each failure state, including: suspended with a future `suspended_until` refused, with a past one accepted; `penalty_box` refused; `active = 0` accepted; a session older than the maximum age refused; a secret key with `Origin` refused and `key.secret_in_browser` written; a publishable key with a non-matching origin refused with 403; with the dev pepper and `ENVIRONMENT` unset a keyed request is 503; `last_used_at` is set after a successful call; a key carrying `admin:read` whose owner has lost admin authority is refused on an `admin:read` route with 403 `insufficient_scope` even when the actor is an admin. Login-related assertions run in a clean worktree (the main checkout carries a local password bypass).

**F-18 Policy engine and policies** · Sonnet · ~650, dispatched as two sequential sub-tasks in one worktree (F-18.1 `PolicyEngine`, `get()` on the registry, combinators, fact references including `parent`, `PolicyCheck`, and every policy whose authority comes from the gate or `ApiFacts` alone; F-18.2 the policies that call a named domain predicate: courts, calendar items, surveys, qualification tests, event planning, `unit.officer`) · **Opus review before merge** · needs F-14
- Files: bodies of `PolicyEngine`, `PolicyRegistry::get()` (`NAMES` and `names()` are F-02's; this task maps each name to its class and does not change the list); `src/Policy/Policies/*.php` (one class per name in 3.6); `src/Kernel/Middleware/PolicyCheck.php`; `tests/Integration/Api/PolicyTest.php`.
- Must: the Principal comes from `$request->principal`; `path.`/`query.`/`body.` references read `$request->params`, `$request->input['query']` and `$request->input['body']`. Authority through `Ork3::$Lib->authorizationgate->check()`, whose only methods are `check()` and `HasAuthority()` (`class.AuthorizationGate.php:8,19`); the one exception is `unit.officer`, which the catalog (section 0) defines as `Authorization::HasUnitOfficerAuthority` (`class.Authorization.php:867`, called read-only through `Ork3::$Lib->authorization`; the auth file is not edited). Facts only through `ApiFacts` or the named existing domain predicates (`Court::canManage`, `EventPlanning::CanManageEventDetail`, `CalendarItem::CanSee`, `Survey::canManage/canCreate/resultsAccess`, `QualTest::canManage`); `survey.manage` and `survey.results` load the survey row with `Survey::getRow(int)` (`class.Survey.php:529`; there is no `ApiFacts::survey_scope`), an unknown survey → `notFound`; unknown resource → `Decision::notFound()`; missing actor where one is needed → `unauthenticated`; `all`/`any` combinators; fact references (3.6) resolved before the policy runs, with an unknown row → `notFound`, and, when the reference has `parent`, a resolved `field` that differs from the referenced value → `notFound`; the `key` policy, when its arguments name a player, returns `notFound` for a restricted player where the website hides that player from logged-out visitors (overview 6.2); every denial for an authenticated actor increments the `authz.denied_burst` counter; a test asserts every entry of `PolicyRegistry::NAMES` resolves through `get()` to a class whose `NAME` matches.
- Accept: for each policy a cross-tenant test (officer of kingdom A against a resource of kingdom B is denied) and a positive test; a fact-reference test where the path parent and the child's real parent differ (404); a principality test (officer of the parent kingdom allowed on the principality's park, officer of the principality refused on the parent's park unless the domain grants it).

**F-19 Spec linter and check mode** · Sonnet · ~350; if the estimate at dispatch passes 400 lines, dispatched as two sequential sub-tasks in one worktree (F-19.1 `Linter` and its fixtures; F-19.2 `--check` and `redocly.yaml`) · needs F-16 (not F-18: OP-06 reads `PolicyRegistry::NAMES` from F-02)
- Files: `tools/api-spec/src/Linter.php`, `--check` in `build.php`, `redocly.yaml` (Redocly CLI's current config name; `extends: [recommended-strict]`, with `operation-4xx-response` and `no-invalid-media-type-examples` as errors and `info-license` off), `tests/Unit/Api/Spec/LinterTest.php`.
- Must: implement every rule in `04-standards.md` section 3. No duplicated lists: OP-06 (known policy names) checks against `Ork\Api\Policy\PolicyRegistry::NAMES`; RB-02 (only validator-supported keywords in request schemas) checks against `SchemaValidator::SUPPORTED_KEYWORDS`; the pattern-subset rule calls F-05's `PatternSubset` checker; scopes are checked against `Scopes::ALL`. All four load through `orkservice/Api/autoload.php`, without `startup.php`. `--check` rebuilds to a temp dir and fails (exit 1, readable diff summary) when lint fails or any generated file differs from the file on disk; exit 2 on tool errors. `redocly` is found through `ORK_API_TOOLS_ROOT` first, then the local checkout, then the main checkout (rule 9).
- Accept: one failing fixture per lint rule.

**F-21 Key CLI** · Sonnet · ~200 · needs F-11
- Files: `bin/api-key` (PHP CLI: `issue`, `request-acting`, `list`, `revoke`, `rotate`; refuses to run under a web SAPI; prints a key once, except for acting keys), `tests/Integration/Api/ApiKeyCliTest.php`.
- Must: before any command, `ApiKey::pepper_ok()` must be true, otherwise the CLI prints why and exits non-zero without touching the database (3.12, overview 5.1: "`bin/api-key` refuses to issue"); `issue` refuses `--acts-as-owner`; `--scopes` takes names from `Scopes::ALL` only (`public` is implicit and refused, overview 5.4); `request-acting` calls `ApiKey::request_owner_key` and prints only the request id and prefix (the owner confirms in-app, F-32); `rotate` takes `--grace-days` (0 to 30, default 7) and, for an acting key, prints the successor request, never key material.
- Accept: `bin/api-key issue --name "dev" --type secret --owner <id> --scopes account` prints a key that `verify_key` accepts; `--scopes public,account` is refused with a message; `request-acting` output contains no secret and the row is `pending`; with the dev pepper and `ENVIRONMENT` unset the CLI refuses to run.

**F-22 Admin keys backend** · Sonnet · ~550, dispatched as two sequential sub-tasks in one worktree (F-22.1 controller and model skeleton, the gate, the verb rule, the shared `Model_KeyPageSecurity` helper, `stepup`, `list`, `audit`, `ownersearch`; F-22.2 the mutations `issue`, `request`, `update`, `rotate`, `suspend`, `resume`, `revoke` and the owner notifications) · needs F-11, F-12, F-15, F-33
- Files: `orkui/controller/controller.AdminApi.php` (`keys`, `keysajax`), `orkui/model/model.AdminApi.php` (the only place that touches `ApiKey`, `ApiUsage`, `ApiAudit`), `orkui/model/model.KeyPageSecurity.php` (new shared helper, below), `tests/Integration/Api/{AdminApiControllerTest,KeyPageSecurityTest}.php`.
- Must, shared helper `Model_KeyPageSecurity` (decided by the pre-flight scan; F-32 reuses it, and no other copy is written; the older copy in `Model_Survey::csrf_token/csrf_valid`, `model.Survey.php:321-337`, is left alone): `csrf_token(): string` mints `bin2hex(random_bytes(32))` once per PHP session and returns it; `csrf_valid($presented): bool` compares with `hash_equals` and never mints; `step_up(int $player_id, string $password): bool` verifies through `ApiDataAccount::verify_password` (F-15), counts failed attempts per player (not per PHP session, so a new session does not reset it; through the existing memcached instance, failing closed when it is unavailable), refuses after 5 failures in 15 minutes without checking the password, and on success records the time on the PHP session; `step_up_fresh(int $minutes = 10): bool`.
- Must: every action requires `has_authority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)`; `keysajax/{issue|request|update|rotate|suspend|resume|revoke|list|audit|ownersearch}` (`request` creates an acting-key request through `ApiKey::request_owner_key` and returns the record with no key material; `issue` with `acts_as_owner` is refused); mutations require `REQUEST_METHOD === 'POST'` and the per-session CSRF token from `Model_KeyPageSecurity`, sent as `X-CSRF-Token`; responses `{status:0,…}` / `{status:1,error}` / `{status:5}`; route arguments past the third segment arrive as one string and are split in the controller; session via `$this->session->user_id`; owner search goes through `Model_Search::scoped_player_search` with global scope and `&q=` (global by spec 5.5; the orchestrator records it as a fourth deliberate global player search in the maintainer's notes, outside the repo). Step-up (overview 5.5): `issue`, `request`, `rotate`, and an `update` that adds scopes, origins or IPs require a `keysajax/stepup` POST with the admin's password within the last 10 minutes (`Model_KeyPageSecurity::step_up` and `step_up_fresh`); otherwise `{status:5, error:'step_up_required'}`. `rotate` passes the admin's grace days (0 to 30, default 7) through to `ApiKey::rotate_key`. Every response is `Cache-Control: no-store`; the pages send `frame-ancestors 'none'; connect-src 'self'` and set the shell's third-party-script flag (F-33). Issue, acting-key request, rotate and revoke send the owner an in-app notification through the existing `Notification` domain class (no email); the request notification links to `Route=ApiKeyOwner` (F-32).
- Accept: tests for the gate, the verb rule, the CSRF rule, the step-up rule (missing, expired, wrong password, sixth attempt refused even with the right password, the count surviving a new PHP session) and one happy path per action; an acting-key request for another owner returns a `pending` record and no key material, and `issue` with `acts_as_owner` is refused.

### Wave 1E (parallel)

**F-20 Kernel assembly, usage recorder, write audit, test harness** · Sonnet · ~500 · Opus reviews at F-30 · needs F-03 to F-06, F-08 to F-10, F-12 to F-15, F-17, F-18
- Files: body of `Kernel`, `Context`; `src/Kernel/Middleware/{Present,CacheHeaders,UsageRecorder,WriteAudit,EndActorSession}.php`; `src/Kernel/KernelFactory.php`; the final `orkservice/Api/index.php` (replaces F-01's stub); `tests/Support/ApiTestCase.php` (moved here from F-28; registered by F-01's `Support/Api*.php` loader); `tests/Integration/Api/KernelTest.php` with a fixture route table and fixture resource.
- Must, `index.php`: sets its own error and exception handlers (`bootstrap.php` installs none); for `OPTIONS`, requires only `autoload.php`, calls `Cors::preflight()` and exits before `bootstrap.php`; otherwise requires `bootstrap.php`, builds `Request::fromGlobals()` (which derives the path, F-03), runs `KernelFactory::create()->handle($request)` and emits through `Emitter`.
- Must, `KernelFactory`: assembles the middleware onion exactly as 3.10 (outer to inner) and is the only place that wires dependencies: the rate-limit store (`ArrayStore` when `ENVIRONMENT=TEST`, unless a test injects one; `MemcachedStore` otherwise), the daily-quota callable `fn(int $keyId) => (new ApiUsage())->calls_today($keyId)` for `RateLimit` (F-09 takes it injected), the compiled routes and schemas.
- Must: `ORK_API_V2_ENABLED` off → 503 `unavailable`; `Kernel::handle` never throws (last-resort catch, 3.10). `Context::tierFor(Subject)` returns the viewer's tier **set** (3.2): for a `player` subject it resolves the home park and kingdom through `ApiFacts::player_scope` (`Subject` itself holds only kind and id), and it is memoised per request by (actor, home park id) so a page of 200 players costs one authority check per distinct park. `Present` computes `tierFor(subject)` per item and builds `ruleFacts` for named rules from `ApiFacts::player_scope` of a `player` subject (for example `show_given`, `show_surname`, `show_email`, `restricted`), then calls `Presenter::present($data, $schema, $tiers, $ruleFacts)`. `EndActorSession` calls `ApiActorSession::end_actor_session` in `finally` whenever `KeyAuth`/`BearerAuth` began one (read from `$request->principal`), even after an exception. `CacheHeaders` applies overview section 7: `public, max-age` only when the route has `cache`, its policy is `public`, **and the Principal has no actor** (an `acts_as_owner` secret key has an actor without sending `Authorization`, so testing the header is not enough); `key`-policy routes with `cache` get `private, max-age`; anything with a Bearer token gets `private, no-store` (overview section 7); problem responses are always `no-store` (set by `ErrorBoundary`, kept here); weak ETag = sha1 of body on every 200 JSON GET, `If-None-Match` → 304 on public and private responses alike, `Vary: Accept-Encoding, Origin, X-Ork-Key, Authorization`; routes marked deprecated get `Deprecation`, `Sunset` and `Link rel="successor-version"`. `UsageRecorder` always runs (including for 4xx and 5xx, and for a 401 from `KeyAuth` or a 500 rendered by `ErrorBoundary`, because it wraps them) with `endpoint` = operation id or `unmatched`. `WriteAudit` writes `request.write` for every non-GET with a matched route that reached `PolicyCheck` with a verified key (ruling G-07; earlier refusals are counted in usage only) and `request.read_sensitive` for the reads listed in overview 6.6: route scope `players:sensitive` or `admin:read`, export and explorer routes, or any 2xx whose response is **person-level** (the `Result`'s subject kind, or for a collection any item's subject kind, is `player`) and whose presented tier set contained `officer` or `admin`. `Ork-Api-Version` header on all responses.
- Must, `ApiTestCase` (the shared harness every V2 resource test extends, standard section 1): `call(string $method, string $path, array $opts = []): Response` through `Kernel::handle` built by `KernelFactory` with `ArrayStore`; seeds keys with `ApiKeyFixture` and sessions with `ApiSessionFixture` (opts select key type, scopes and actor); `assertMatchesSchema(Response $r, string $schema)` checks the body against the compiled schema. F-28 adds `assertBoundary`; F-24 and F-28 extend this class.
- Accept: end-to-end test through `Kernel::handle` for 200, 304, 401, 403, 404, 405, 422, 429 and a handler exception; the usage row exists for each (including the 401 and the 500); a test asserts the assembled middleware order equals 3.10; problem and Bearer responses carry `no-store`; an officer reading a player writes one `request.read_sensitive` row and an anonymous read writes none; `curl` through the dev URL reaches the kernel; `OPTIONS` answers without loading `startup.php`.

**F-23 Admin keys UI** · Sonnet · ~550, dispatched as two sequential sub-tasks in one worktree (F-23.1 page shell, grid, status pills, issue/edit modal, owner picker, dark mode, card link; F-23.2 reveal modal, step-up modal, acting-key option, revoke/suspend confirmations and the JS test) · needs F-22, F-33 (the shell flag and the vendored libraries)
- Files: `orkui/template/revised-frontend/AdminApi_keys.tpl` (page, modals, script), one card link added to `orkui/template/revised-frontend/Admin_index.tpl`, the reveal-once logic as a small module under `orkui/template/revised-frontend/script/` with `tests/js/admin-api-keys-reveal.test.js` (run by `npm run test:js`).
- Must: DataTables and Flatpickr only through `<?php include __DIR__ . '/_key_page_vendor_assets.tpl'; ?>` (F-33's pinned local copies with SRI); no `<script>` from any other host; `.rp-*` tool-page shell; DataTables grid; expiry picker with Flatpickr `altInput`; issue/edit modal with scope checkbox groups; once-only key reveal modal with copy button and an explicit "I have stored this key" confirmation before it closes, after which the key is removed from the DOM and every JS variable (never written to browser storage); a password step-up modal when the backend answers `step_up_required`; an "acts as its owner" option for any owner which, when ticked, forces a secret key, requires IP ranges and an expiry within 365 days, hides `admin:write`, explains that the owner must confirm with their password and will be the only one to see the key, and on submit shows "request sent" with no reveal modal; a "pending owner confirmation" status pill; edit of an active acting key offers narrowing only; in-product confirmation dialog for revoke and suspend (no native dialogs); owner picker per rule 8; status pills and all colours through `--ork-*` tokens with dark overrides; headings reset against the global `orkui.css` pill style.
- Accept: dark-mode checklist walked in both themes with computed-style checks; verified through the worktree proxy on `127.0.0.1:19081` with a dedicated admin test account; the network panel shows no third-party **script** request on the page (spec U18; the shell's fonts and FontAwesome stylesheet are expected); the JS test proves that after "I have stored this key" the key is in no DOM node and no reachable variable of the module, and nothing was written to `localStorage` or `sessionStorage`.

**F-25 nginx and edge runbook** · Sonnet · ~150 · needs F-01
- Files: `nginx.ork3.config`, `ops/nginx/README.md` (new "API v2" section). Not `staging/nginx-ork-staging.conf`: it is a host vhost that proxies everything (`location /` → `proxy_pass`, lines 45-51), and every image, staging included, bakes `nginx.ork3.config` (`Dockerfile.dev:25`, `Dockerfile.prod:28`, `Dockerfile.nginx-php8`), so the location below reaches staging with no staging edit.
- nginx block (no regex captures, because of the production capture bug noted in the file):
  ```nginx
  location ^~ /api/v2/ {
      add_header X-Content-Type-Options nosniff always;   # also stops inheritance of the server-level ACAO *
      client_max_body_size 6m;
      include fastcgi_params;
      fastcgi_param SCRIPT_FILENAME $document_root/orkservice/Api/index.php;
      fastcgi_param SCRIPT_NAME /orkservice/Api/index.php;
      fastcgi_pass unix:/var/run/php/php8.1-fpm.sock;
  }
  location = /api { return 302 /orkui/index.php?Route=ApiDocs; }
  ```
  PHP owns CORS for this location, including OPTIONS. The `nosniff` header is also sent by `SecurityHeaders`; the duplicate is harmless and accepted. PHP strips the leading `/api` from the path (F-03).
- Audience (decision U12): the runbook is handed to the upstream `amtgard/ORK3` infrastructure maintainer, who applies it; v2 GA waits on their written confirmation that origin ingress is Cloudflare-only (H-14). Agents change no edge rule.
- Runbook content: skip the browser challenge for `/api/v2/*` (the origin authenticates and rate limits); extend the "Allow CORS preflight" rule to `/api/v2/*`; add an edge rate-limit rule as an outer guard; `/api/v2/openapi.json` needs no edge rule of its own (the origin requires a key and a login for it, U9); leave the existing `X-Ork-Key` skip rules for `/orkservice/*` in place until v1 retirement; add a rule that lets `X-Ork-Key` values starting with `ork_` through to v1 only after V-03 ships (the origin then validates them); restrict origin ingress to Cloudflare ranges (or enable authenticated origin pulls) so forwarding headers cannot be forged, and report back whether it is done: this is a GA precondition in H-14 because nginx trusts `CF-Connecting-IP` from the host-proxy range, so every per-IP limit, login throttling included, depends on it; no "Cache Everything" or other edge cache rule anywhere on `/api/v2/*`, because Cloudflare ignores `Vary` other than `Accept-Encoding` and would serve one key's or one origin's response (including its `Access-Control-Allow-Origin`) to another; the nginx config is baked into the image, so the location goes live at the next blue/green rebuild; list of new config constants, how to generate the pepper and cursor secret (`openssl rand -base64 48`), and the pepper rotation steps (set `ORK_API_KEY_PEPPER_PREVIOUS` to the current pepper, set `ORK_API_KEY_PEPPER` to the new one and increment `ORK_API_KEY_PEPPER_VERSION`, deploy; rows re-hash to the new version on use; once no row older than the new version is still used (`SELECT COUNT(*) … WHERE hash_version < <new>` and their `last_used_at`), clear `PREVIOUS`; keys never used during the window must be rotated, because a row two versions old no longer verifies).
- Runbook, scheduled jobs: there is no daily job runner in the repo; each `bin/*.php` job carries its own host cron line (e.g. `bin/refresh-weather.php:5-7`). Add the cron line for `bin/api-maintenance.php` (daily, as `www-data`, output appended to a log), copied from the script's header comment (F-12).
- Runbook, staging: staging runs `ENVIRONMENT=DEV` (`Dockerfile.nginx-php8:10`, used by `docker-compose.staging.yml`) behind Cloudflare Access (an email allow-list, which also blocks API clients). The DEV exemptions therefore apply on a publicly reachable host: the `_path` fallback, and the pepper and cursor-secret fail-open. Recommended for whoever runs staging: set a real `ORK_API_KEY_PEPPER` and `ORK_API_CURSOR_SECRET` there, and consider making the DEV exemptions also require a non-staging host (`default.theme:23` already recognises `staging.amtgard.com` for its environment banner). This task changes no code for it.
- Incident section of the runbook (no edge access needed): **leaked key** (suspend in the Admin UI, read its usage and `ork_api_audit` rows by key id for the exposure window, rotate, tell the owner); **compromised player or officer account** (`DELETE` all sessions through the admin session tools or `DestroySessionsForUser`, review `request.write` and `request.read_sensitive` rows by actor, revoke keys they own); **database copy leaving production** (decision E1, for whoever produces the dump: the developers' copy of the nightly backup excludes `ork_session` rows and blanks `ork_mundane.token`, the password-verifier columns (`ork_credential`, and any password hash on `ork_mundane`), the IdP access and refresh tokens in `ork_idp_auth`, `ork_api_key.secret_hash` and `ork_api_idempotency` bodies; production disaster-recovery backups stay intact; local login then works through test accounts only); **audit shipping** (send the PHP error log and the `ork_api_audit` stream to storage the application user cannot modify).
- Accept: `nginx -t` passes in a rebuilt local image; `curl -si http://localhost:19080/api/v2/ping` reaches PHP after the rebuild (before F-20 merges it reaches F-01's stub and answers its JSON 404; after, the kernel's 200).

**F-32 Owner confirmation of acting keys** · Sonnet · ~400 · wave 1E (moved from 1D) · needs F-11, F-12, F-15 (`verify_password`), F-22 (the shared `Model_KeyPageSecurity` helper), F-33 (the shell flag and the vendored libraries)
- Goal: the page where a player confirms, declines or revokes the `acts_as_owner` keys an admin requested for them (overview 5.2 and 5.5, decisions U7 and U15).
- Files: `orkui/controller/controller.ApiKeyOwner.php` (`index`, `ajax`), `orkui/model/model.ApiKeyOwner.php` (the only place that touches `ApiKey` for this page), `orkui/template/revised-frontend/ApiKeyOwner_index.tpl`, `tests/Integration/Api/ApiKeyOwnerControllerTest.php`. Reuses, never copies: `Model_KeyPageSecurity` (F-22) for CSRF and the password throttle; `_key_page_vendor_assets.tpl` (F-33) for DataTables and Flatpickr.
- Must: any logged-in player (session via `$this->session->user_id`; logged out → the login page with a return route); lists only keys the viewer owns (`ApiKey::list_owner_keys`, whose rows carry `created_by` and the requesting admin's persona): pending requests (name, requesting admin, scopes in plain words, IP ranges, expiry, request date and lapse date) and active acting keys (the same plus last used); `ajax/{confirm|decline|revoke}` are POST-only and require `Model_KeyPageSecurity::csrf_valid` on `X-CSRF-Token`; `confirm` requires the owner's password in the same request (`Model_KeyPageSecurity::step_up`, which verifies through `ApiDataAccount::verify_password` and applies the 5-per-15-minutes per-player throttle), then calls `ApiKey::confirm_owner_key` and returns the key once in a `Cache-Control: no-store` response, shown with the same once-only reveal behaviour as F-23 (copy button, "I have stored this key", then removed from the DOM and every JS variable, never written to browser storage); `decline` takes an optional reason; `revoke` (active key, no password needed): the model first loads the key and checks `owner_mundane_id === ` the viewer (404 otherwise; `ApiKey::set_status` has no ownership check of its own), then calls `ApiKey::set_status` with the owner as actor and notifies the requesting admin; `confirm` and `decline` likewise answer 404 for a key the viewer does not own before calling `ApiKey`; a restricted owner sees the list but cannot confirm; the page sets the shell's third-party-script flag (F-33) and sends `frame-ancestors 'none'; connect-src 'self'`; `.rp-*` shell, dark mode, `data-tip`, no native dialogs (rule 8).
- Accept: tests for: another player's key id is 404; confirm without a password or with a wrong one leaves the row `pending`; confirm with the right password activates it and returns key material exactly once (a second confirm fails); confirm after the 7-day lapse fails; decline and revoke write their audit rows; a restricted owner cannot confirm; GET on the ajax actions is refused; revoking another player's key id is 404 and leaves it active. Browser check through the worktree proxy with dedicated test accounts in both themes, with no third-party **script** request in the network panel (the shell's fonts and FontAwesome stylesheet are expected).

### Wave 1F

**F-24 Meta, sessions and me** · Sonnet · ~600, dispatched as three sequential sub-tasks in one worktree (F-24.1 meta: `/`, `/ping`, `/openapi.json`; F-24.2 sessions: login, logout, rotate; F-24.3 `/me`, `/me/sessions*`, `/me/authorizations`, `/me/authorization-checks`) · needs F-20 (kernel and `ApiTestCase`), F-19
- Files: `src/V2/Resources/{MetaResource,SessionsResource,MeResource}.php`, `src/V2/Schemas/{ApiRoot,Session,Me,SessionEntry,Authorization}.php`, `system/lib/ork3/class.ApiDataAccount.php` (created by F-15 with `verify_password`; login throttle bookkeeping is in the limiter; this class holds only what needs SQL, e.g. own authorizations with scope names), `tests/Integration/Api/V2/{MetaTest,SessionsTest,MeTest}.php` (each extends `ApiTestCase` from F-20).
- Scope: catalog section 1 (`/`, `/ping`, `/openapi.json`) and section 2 rows for sessions, `/me`, `/me/sessions*`, `/me/authorizations`, `/me/authorization-checks`.
- Must: login failure is always 401 `invalid_credentials` with identical body and timing padding to a 300 ms floor, including a correct password on a restricted account; the per-username, per-IP, per-key and site-wide login buckets from overview 5.3 and 6.4 are consumed before the credential check and a refused attempt never reaches it; the domain is always called with `Token` absent (the legacy method rotates a token when one is present); a `client` beginning with `ApiKey/` is 422; the session label is `<client> via <key prefix>`; `ApiDataAccount::verify_password(int $player_id, string $password): bool` (written by F-15 and already used by the F-22/F-32 step-up) checks a password without creating a session or re-salting: it accepts both forms the login accepts, the current `KeyExists($salt, strtoupper(trim($username)) . trim($password))` and the legacy `KeyExists($salt, trim($password))` (`class.Authorization.php:369-374`); this task does not change it and uses it for W-01; a restricted account is judged by the login path itself, which refuses any `suspended = 1` whatever `suspended_until` says (`class.Authorization.php:374`), stricter than the token check's effective-suspension rule (overview 5.2); the token is returned only in the response body, never echoed in errors, and the response is `no-store`; `GET /me/sessions` never includes a token; `/openapi.json` streams the committed file with ETag, requires a key and a Bearer token (policy `authenticated`, any player; decision U9), is never `public`-cached, and sends `X-Robots-Tag: noindex`. The file is read through a constant path expression (`file_get_contents(__DIR__ . '/../../../spec/openapi.v2.json')` or a class constant built the same way), never through a `$`-leading argument, so F-27's gate 3 (`file_get_contents\(\s*\$`, `fopen\(\s*\$`) passes without an exception.
- Accept: tests per route for success, wrong scope, missing actor; login tests run in a clean worktree and cover: the same body and status for unknown user, wrong password and restricted account; lockout after five failures with case and whitespace variants of the username; a correct password during lockout still refused; `verify_password` leaves `ork_session` unchanged.

**F-26 Docs explorer** · Sonnet · ~400 · needs F-24 (the `/openapi.json` and `/ping` routes), F-25 (the nginx location, rebuilt locally) and F-33 (the shell flag); the page itself can be built after F-19, but its acceptance cannot pass before those three merge
- Files: `orkui/controller/controller.ApiDocs.php` (`index`, `spec`, `legacy`, `migration`; the last two render placeholders until Phase 5), `orkui/template/revised-frontend/ApiDocs_index.tpl`, `orkui/template/revised-frontend/script/vendor/rapidoc-12.3.0-min.js` (copied from `node_modules/rapidoc/dist/rapidoc-min.js`; record its SHA-384 in the template in a comment of the exact form `<!-- rapidoc-sha384: <base64> -->`, which F-27's CI step reads at run time, and load it with the same value in `integrity`), `package.json` script `copy-rapidoc`, card link on `Admin_index.tpl` (coordinate with F-23: F-23 owns that file; F-26 hands its one-line link to the orchestrator to apply at merge).
- Access (decision U9): every action of `controller.ApiDocs.php` requires an ORK login (any logged-in player; logged out → the login page with a return route), sends `X-Robots-Tag: noindex` and a `<meta name="robots" content="noindex">`, and sets the shell's third-party-script flag (F-33). `spec` streams the committed `orkservice/Api/spec/openapi.v2.json` to the logged-in viewer (same-origin, so the page needs no key or token to load the spec). The PR states plainly that this is a speed bump against drive-by scanning, not a security control.
- Must: `<rapi-doc spec-url=<Route=ApiDocs/spec> render-style="read" allow-spec-url-load="false" allow-spec-file-load="false" allow-server-selection="false" persist-auth="false" api-key-name="X-Ork-Key" api-key-location="header" allow-try="true">`; `api-key-value` = `ORK_API_DOCS_KEY` when set; theming for RapiDoc 12: map the page's computed `--ork-*` tokens onto RapiDoc's CSS custom properties on the `rapi-doc` element (`--background`, `--foreground`, `--primary`, the `--sidebar-*` group, `--font-sans`, `--font-mono`) and set its `color-scheme` attribute to `light` or `dark` from `html[data-theme="dark"]`, re-applied by a `MutationObserver` on `html[data-theme]`; a banner explains that Try-it calls live data and how to get a key; never print the session token into the page; the controller sends `Content-Security-Policy: frame-ancestors 'none'; connect-src 'self'`, so a pasted key can only be sent to this origin; `server-url` set to the page's own origin + `/api` (so Try-it on staging or a dev box calls that box, not the production URL in `servers`). The attribute names above come from the 9.x line and the attribute API changed in later majors: confirm each one, and the CSS variable names, against the 12.3.0 documentation before use, and stop and report if one has no equivalent.
- OpenAPI 3.1 rendering check (kept as a safeguard although 3.1 support arrived in 11.0): render a fixture spec containing `type: ['string', 'null']`, `const`, `examples` and `format: binary`, and record how each displays. If any is wrong or crashes the viewer, stop and report to the orchestrator with screenshots; the fallback options (a 3.0-downgraded copy emitted by the `SpecWriter` for the viewer only, or a different pinned viewer) are an orchestrator decision, not the implementer's.
- Accept: page renders the spec in light and dark; logged out, the page and `Route=ApiDocs/spec` redirect to login and `GET /v2/openapi.json` without a Bearer token is 401; Try-it on `GET /v2/ping` works; no third-party **script** request leaves the page (network panel; the shell's Google Fonts and cdnjs FontAwesome stylesheets are expected, spec U18 covers scripts), which proves the F-33 flag is honoured; the explorer needs neither DataTables nor Flatpickr, and if it ever does it uses F-33's `_key_page_vendor_assets.tpl`.

**F-27 Hook, CI and gates** · Sonnet · ~300 · needs F-19
- Files: `.githooks/pre-commit` (new step 1c), `.githooks/pre-push` (create if absent), `.github/workflows/api.yml`, `tools/api-spec/gates.sh`, `tools/api-spec/sql-gate.php` (gate 5, with fixtures under `tests/fixtures/api-spec/sql-gate/` and a unit test: one passing and one failing file per rule).
- Must: implement `04-standards.md` sections 4 and 5 exactly, including `ORK_API_SPEC_STAGE=0` and the skip-with-notice behaviour when php or vendor is missing. CI installs with `composer install` from the committed `composer.lock` and `npm ci --ignore-scripts` from the committed `package-lock.json` (both committed by F-01).
- Also: the `->exclude('orkservice/Api/generated')` line in `.php-cs-fixer.dist.php` that 04-standards section 4 assigns here already exists (F-16 added it, so it was in place before the first regenerated file was committed); verify it, do not add it twice. `gates.sh` and the hook resolve `vendor/` and `node_modules/.bin/redocly` from `ORK_API_TOOLS_ROOT` first, then the local checkout, then the main checkout (rule 9; the main checkout alone has neither tool while it is on another branch). Gate 3 stays as specified (`file_get_contents\(\s*\$`, `fopen\(\s*\$`); F-24 streams the spec through a constant path, so no exception is needed.
- RapiDoc integrity step in the CI `spec` job: no hard-coded hash. At run time it reads the value from the `<!-- rapidoc-sha384: … -->` comment in `orkui/template/revised-frontend/ApiDocs_index.tpl` (F-26, same wave) and compares it with the SHA-384 of `orkui/template/revised-frontend/script/vendor/rapidoc-12.3.0-min.js` and with the template's `integrity` attribute; it fails when they differ, or when the vendored file exists without the comment. While neither file exists (F-26 not merged yet) it prints a notice and passes; the orchestrator confirms it runs for real after F-26 merges.
- Accept: staging a resource file with a missing description blocks the commit; staging a correct one regenerates and stages the four outputs, and an immediate `build.php --check` is clean (proves the formatter did not touch them); the same commit attempted inside a worktree with `ORK_API_TOOLS_ROOT` set runs the gates rather than skipping them; with `ORK_API_SPEC_STAGE=0` nothing is staged but lint still runs; the RapiDoc step fails on a tampered copy of the vendored file.

**F-28 Reference resource: Players (profile, attendance, notes)** · **Opus** · ~550, dispatched as two sequential sub-tasks in one worktree (F-28.1 profile and attendance, `ApiDataPlayers`, `assertBoundary`; F-28.2 the five notes routes) · needs F-20 (kernel and `ApiTestCase`), F-19
- Files: `src/V2/Resources/PlayersResource.php`, `src/V2/Schemas/{Player,PlayerAttendanceEntry,PlayerNote,PlayerNoteInput}.php`, `system/lib/ork3/class.ApiDataPlayers.php` (`attendance_page(int $player_id, int $limit, ?array $after): array`), `tests/Integration/Api/V2/PlayersTest.php` (extends `ApiTestCase`), and one addition to `tests/Support/ApiTestCase.php` (created by F-20, registered by F-01's `Support/Api*.php` loader): `assertBoundary(string $operationId, array $pathParams, ?array $body = null)`, which reads the compiled route and runs the generic cases in one call: no key, key without the route's scope, missing actor where the policy needs one, credentials in the query, unknown body property. Fan-out tasks call it once per route instead of hand-writing those cases. Sessions come from `ApiSessionFixture`, keys from `ApiKeyFixture`.
- Scope: `GET /players/{player_id}`, `GET /players/{player_id}/attendance`, and the five notes routes from catalog section 3.
- Must: this is the template every fan-out task copies, so it demonstrates each pattern once: public read with tiered fields and a named rule; keyset pagination; an officer-only sub-resource; a write with domain delegation using the shape the domain method really returns: `Player::AddNote`, `RemoveNote`, `EditNote` and `ClearNotes` return a **flat** `Success()`/`NoAuthorization()`/`InvalidParameter()` (`class.Player.php:750-890`; `Success()` is flat, `orkservice/Common.definitions.php:10-17`), so the note writes use `DomainResult::flat(...)->orThrow()`; the resource shows `nested` only on a call whose return really is nested, or the PR states that none is in scope (never `nested` on a flat return: that misread caused double grants, 3.8); a note under the wrong player is refused by the policy's fact reference with `parent` (3.6), never in the handler; `x-ork-replaces`; a parity audit note in the PR description comparing each public field with `Playernew_index.tpl` as rendered logged out. No `cache` on the profile read: the catalog row for `GET /players/{player_id}` declares none, and the catalog wins; it is added only if the orchestrator first adds it to the catalog row.
- Accept: tests for each tier (anonymous key, authenticated stranger, self, home-park officer, other-kingdom officer, admin); notes routes answer, per principal: a key without `players:sensitive` → 403 `insufficient_scope` (scope check runs before the policy); a key with the scope but no actor → 401 `actor_required`; an authenticated stranger, self without edit authority, or an other-kingdom officer → 403 `forbidden`; a home-park officer or admin → success; an unknown player → 404; a note id belonging to another player under this player's path is 404 (fact reference with `parent`); a restricted player follows the website's logged-out rule for the profile and attendance; the profile response never contains a waiver URL; reading notes writes one `request.read_sensitive` row; attendance pages are stable across an insert between pages; a note write that the domain refuses maps to the 3.8 status through `flat`.

**F-29 Standards and agent instructions** · Sonnet · ~200
- Files: `agent-instructions/api-v2-standard.md` (text from `04-standards.md` section 2), section added to `agent-instructions/github-copilot-agent-instructions.md`, `orkservice/Api/README.md` (how to add an endpoint, in ten steps, pointing at F-28 as the example; plus one line on the shell's `suppress_third_party_scripts` flag from F-33, and on `_key_page_vendor_assets.tpl` for DataTables and Flatpickr, for any future page that reveals or accepts a key).
- Not in the repo: the orchestrator adds the memory index line and memory file from `04-standards.md` section 6 to the user's auto-memory and offers the local rule file from section 7.
- Accept: a Sonnet agent given only `orkservice/Api/README.md` and the catalog row for `GET /reference/class-levels` produces a passing endpoint (this is the dry run for the fan-out template; record any gap and fix the README). The dry run happens in a throwaway worktree after F-28 merges and is never merged: `ReferenceResource.php` belongs to R-01.

**F-30 Foundation review gate** · **Opus** (serial)
- Review checklist: every signature in section 3 intact, including the pre-flight amendments (the `Request` slots `principal`, `body`, `queryCredentials` and the two-half `input`; `ErrorCodes::TITLES`; tier sets in `Context::tierFor` and `Presenter::present`; `PolicyRegistry::NAMES`; `ApiKey::pepper_ok` and `generate_key`; `ApiIdempotency::abandon_request` and the headers argument; the 3.5 domain signatures, which `ContractTest` does not cover); generated schemas match the 3.13 shape; no SQL under `orkservice/Api/`; no `mysql_real_escape_string` in `class.Api*.php`; `BridgeIsolationTest` green, including its committed negative fixture; all files pass the 8.1 syntax check; `build.php --check` clean; Redocly lint clean; the middleware order test against the 3.10 onion (usage and audit outside `ErrorBoundary`, `Present` and `CacheHeaders` inside `Idempotency`); a manual read of F-06, F-09, F-11, F-15, F-17, F-18, F-20 for fail-open paths (pepper and cursor secret fail closed, login buckets fail closed, the actor session always ended, no tier above `public` reachable without a policy decision); the `acts_as_owner` rules in overview 5.2 enforced on request, confirmation, update and rotate, with no path that returns acting-key material to anyone but the owner; F-31 merged to `master` and into the phase branch, with every `ork_session` and `ork_mundane.token` reader and writer going through `SessionTokenDigest` and the dual read only in the auth class; F-33's flag honoured on every key page and the explorer, with no third-party script request on those pages (DataTables and Flatpickr from the vendored copies), and no other change under `template/default/`; one copy each of the CSRF/step-up helper (`Model_KeyPageSecurity`), the redaction list (`DangerAudit::REDACTED_KEYS`), the dev pepper and cursor literals (`api_dev_defaults.php`), the validator keyword list and the key format (`ApiKey::generate_key`); kernel overhead measured on `GET /v2/ping` and `GET /v2/players/{id}` (target: under 10 ms added to the startup cost).
- Smoke: issue a key with the CLI, log in, read a player as stranger and as officer, add and delete a note, replay a write with the same idempotency key, exceed the rate limit, request an acting key as an admin and confirm it as its owner (test accounts), load the explorer in both themes logged in and confirm it redirects logged out.
- Output: a findings list; every finding is fixed (by a Sonnet task in its own worktree) and re-reviewed before Phase 2 starts.

---

## Pre-flight amendments (2026-11-24)

The pre-flight conflict scan (`.superpowers/sdd/02-phase-1-foundation/preflight.md`) proposed rulings R-01 to R-50; all were approved as proposed, with three choices: R-14 commits `package-lock.json` (removed from `.gitignore` in F-01), R-20 folds usernames with `iconv` (no `intl`), R-40 vendors pinned DataTables and Flatpickr for the key pages. Where each landed:

| Ruling | Applied in |
|---|---|
| R-01 `Request::$principal`, `$body`, two-half `$input` | 3.1; 3.6; F-03, F-05, F-09, F-10, F-17, F-18 |
| R-02 tier sets | 3.2 `Context::tierFor`, 3.3 `Presenter::present`; F-06, F-20 |
| R-03 `ErrorCodes::TITLES`, fixed titles | 3.1, 3.7; F-02, F-03, F-16 |
| R-04 `PolicyRegistry::NAMES` | 3.4; F-02, F-18, F-19; section 4 |
| R-05 full bodies of value classes in F-02; `ContractTest` covers 3.1 to 3.4 | 3 intro, 3.3, 3.4; F-02, F-06, F-30 |
| R-06 `Scopes::ALL` without `public` | 3.2; F-02, F-11, F-21 |
| R-07 compiled schema shape | new 3.13; 3.3, 3.9; F-05, F-06, F-16, F-30 |
| R-08 onion middleware order | 3.10 (rewritten); F-03, F-13, F-20, F-30; overview 3.2 pointer. One adjustment: `SecurityHeaders` and `Cors` sit just outside `ErrorBoundary` instead of just inside it, so problem responses (a 401 from `KeyAuth`, a 500) also carry the security and CORS headers; `ErrorBoundary` never throws and `Kernel::handle` keeps a last-resort catch. Everything else is in R-08's order |
| R-09 pre-route `BodyCap` plus per-route `BodyLimits` | 3.10; F-10 |
| R-10 origin refusal owned by `KeyAuth`; `Cors` only sets headers | 3.10; F-10, F-17 |
| R-11 `CredentialsInQuery` middleware inside the kernel | 3.1 (`queryCredentials`), 3.10; F-03, F-05 |
| R-12 front controller ownership | section 2; 3.1; F-01 (stub), F-03 (path), F-10 (`Cors::preflight`), F-20 (final `index.php`), F-25 |
| R-13 no handlers in `bootstrap.php`; `tests/bootstrap.php` requires only `autoload.php` | F-01, F-20 |
| R-14 `composer.lock` updated; `package-lock.json` committed and un-ignored | rule 4; section 2; F-01, F-27 |
| R-15 `ORK_API_TOOLS_ROOT`, orchestrator installs tools in the phase worktree | rule 9; section 2; section 4; F-16, F-19, F-27 |
| R-16 formatter exclusion moved to F-16 | F-16, F-27 |
| R-17 sanitiser without gate-1 literals; cursor secret fails closed | rule 1; 3.12; F-08 |
| R-18 flat note writes, no profile cache, per-principal codes | F-28 |
| R-19 injected daily-quota callable; per-IP daily caps | F-09, F-20 |
| R-20 `iconv` username folding | rule 4; F-09 |
| R-21 `Memcached` stub gains `increment`/`decrement`/`add`; `ArrayStore` in TEST | rule 4; F-09, F-20 |
| R-22 wave 1C in two steps | section 4; wave 1C heading; F-11, F-12, F-14, F-15 |
| R-23 `Subject` is kind and id; facts resolved in `Context::tierFor` | 3.2, 3.3; F-06, F-20 |
| R-24 `ApiKey::pepper_ok()` | 3.5, 3.12; F-11, F-17, F-21 |
| R-25 `ORK_API_KEY_PEPPER_VERSION`; one dev-default constant | 3.5, 3.11, 3.12 (`api_dev_defaults.php`); F-01, F-11, F-25; overview 5.1 |
| R-26 `rotation_grace_days` | 3.5, 3.11; F-07, F-11 |
| R-27 `abandon_request`, stored headers, `response_headers` | 3.5, 3.11; F-07, F-13 |
| R-28 `ApiKeyFixture` moves to F-11, built on `ApiKey` code | rule 7; 3.5 (`generate_key`); F-07, F-11 |
| R-29 `KeyAuth` calls `touch_last_used` | 3.5, 3.10; F-11, F-17 |
| R-30 `admin:*` tied to the key owner's admin status | F-17 |
| R-31 `DangerAudit::REDACTED_KEYS` public and extended; one list | F-12 |
| R-32 maintenance script calls only the audit purge; orchestrator adds the rest after 1D; cron line in the runbook | section 4; F-12, F-25; overview 6.6 |
| R-33 no dual read in F-14; F-14 split; `ApiFactsFixture` | 3.5; F-14, F-31 |
| R-34 fact-reference `parent` | 3.6; F-18, F-28 |
| R-35 `HasUnitOfficerAuthority` for `unit.officer`; `Survey::getRow`; F-18 split | 3.5; F-18 |
| R-36 `ApiTestCase` moves to F-20 (registered through F-01's `tests/Support/Api*.php` loader, so parallel tasks never share `tests/bootstrap.php`) | rule 7; F-01, F-20, F-24, F-28 |
| R-37 public digest-aware `seedSession` (`ApiSessionFixture`) | rule 7; F-15, F-17, F-20, F-28 |
| R-38 constant-path spec streaming; `verify_password` accepts both forms, read-only; F-24 split | F-15 (which writes `verify_password`), F-24, F-27 |
| R-39 RapiDoc hash read at run time from the template comment | F-26, F-27 |
| R-40 "no third-party script"; vendored DataTables and Flatpickr | rule 8; F-23, F-26, F-32, F-33 (vendors them, `_key_page_vendor_assets.tpl`) |
| R-41 one shared CSRF and step-up helper (`Model_KeyPageSecurity`) | section 4 (F-32 moves to 1E); F-22, F-32 |
| R-42 F-31: two migrations (widen first), full file list, length-only check, classification, sub-tasks | F-31; overview 11.1 |
| R-43 login refuses any `suspended = 1`; effective suspension is the token rule | 3.5; F-14, F-24, F-31; overview 5.2 |
| R-44 person-level = subject kind `player`; `ruleFacts` from `player_scope` | F-06, F-20 |
| R-45 owner check before `set_status`; `list_owner_keys` returns the requesting admin | 3.5; F-11, F-32 |
| R-46 committed negative bridge fixture; DB-free loading | F-15, F-30 |
| R-47 sub-task splits | header; section 4; F-11, F-14, F-18, F-19 (conditional), F-22, F-23, F-24, F-28, F-31 |
| R-48 no staging vhost edit; staging runbook note; duplicate `nosniff` accepted | 3.12; F-25 |
| R-49 linter imports the validator's keyword list and pattern checker | F-05, F-19 |
| R-50 only the Router casts path params | 3.1; F-04, F-05 |

Also corrected from the scan's issue tables, without a separate ruling: errors and Bearer responses are always `no-store` (F-03, F-20); the burst-row flush trigger (F-12); one automated test for the reveal-once state (F-23, defect D12); the 13 fixtures and two tests that read `ork_session` by the raw token (F-31); `config.dist.php` has no `getenv` today (3.12).

Not changed here, for the orchestrator: `04-standards.md` section 3 still describes the main-checkout vendor fallback alone and section 4 still names F-27 for the formatter exclusion; rule 9 and F-16 supersede both for Phase 1 execution.
