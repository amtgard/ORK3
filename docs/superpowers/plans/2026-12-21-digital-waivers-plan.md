# Digital Waivers Implementation Plan

> **For agentic workers:** this plan is split into **work packages** for parallel builder agents. Package 1 runs first and alone. Once it is merged, Packages 2–5 run **concurrently**: each owns its own set of files, no file has two owners, and every package codes against the Package 1 API frozen below. Steps use checkbox (`- [ ]`) syntax.

**Goal:**
- Kingdoms pick a waiver mode (`none | manual | link | smartwaiver`).
- Players sign from their profile, from the step after self-registration, and from QR codes.
- Waivers expire after a per-kingdom number of days, or never.
- MyAmtgard alerts and bell notifications warn players before and after expiry.
- The all-or-nothing Reset Waivers button becomes a selective **Expire Waivers** tool (filter by parks, last sign-in, waiver signed date; preview, then execute).
- `ork_mundane.waivered` stays correct for every existing report.

**Architecture:**
- **Domain.** The static class `Waiver` (`system/lib/ork3/class.Waiver.php`) is built like `AccountRecovery`/`Legend`: `global $DB`, and the acting uid passed in. It owns three new tables and is the **only** writer of `ork_mundane.waivered` (`Waiver::recompute`, plus the set-based `Waiver::expireWaivers`).
- **Providers** implement `WaiverProvider` and live in `system/lib/ork3/waiver/`, which startup does not scan.
- **Helpers.** `SecretBox` (sodium); `WaiverNotice` (pure, mirrors `DuesNotice`); `WaiverBulkFilter` (pure SQL builder) and `WaiverBulkExpire` (bulk domain) for the Expire Waivers tool.
- **Membrane.** `Model_Waiver` and `Model_WaiverBulkExpire` are pass-throughs.
- **Controllers.**
  - New: `Controller_Waiver` (player flows, webhook), `Controller_WaiverAjax` (officer JSON).
  - Edited: `Controller_QR`, `Controller_SelfReg`, `KingdomAjax`/`ParkAjax` (expire actions).
  - The `Player` lib's waiver writers are rerouted through `Waiver`.

**Tech stack:** PHP 8.3 (sodium, curl, `hash_hkdf`), MariaDB, plain-PHP `.tpl`, phpqrcode, PHPUnit against `ork_test`.

**Spec:** `docs/superpowers/specs/2026-12-21-digital-waivers-design.md`. "Spec §N" below means a section of that spec. Read the spec's Current-State Constraints before you start any package.

## Global Constraints (every package)

- **Startup instantiates every top-level lib file.** `startup.php:77-106` runs `new ClassName()` for each `system/lib/ork3/class.*.php`, so only classes constructible with no arguments may live there. Interfaces, value classes with constructors, and adapters go in `system/lib/ork3/waiver/` and are loaded with `require_once`.
- **Layering and SQL.**
  - SQL lives only in `system/lib/ork3/`. Controllers and templates go through `orkui/model/`.
  - Bind with `$DB->name = ...` and `:name`, cast ints with `(int)`, call `$DB->Clear()` before every raw `Execute`/`DataSet`, and call `->Next()` on DataSets. `mysql_real_escape_string()` is a no-op.
  - Get dates from PHP `date('Y-m-d')` (America/Chicago), never from `CURDATE()`.
- **No new API surface.** Never add `Waiver*` (or any new class) to `orkservice/Json/index.php`. Never add a new **public** method to `Player`: `JsonServerExposureTest` guards that surface, so new Player helpers are `private`.
- **Secrets.** Never log, audit or return in JSON an API key or the webhook token. Audit payloads use `SecretsChanged: [...]`.
- **UI rules.**
  - Support dark mode (`html[data-theme="dark"]`) and mobile widths.
  - Tooltips use `data-tip`, never `title`.
  - No native `alert`/`confirm`/`prompt`: use `knConfirm`, `pnConfirm` or `orkConfirm`, whichever the surrounding page uses.
  - Run all output through `htmlspecialchars`.
  - Make no changes in `orkui/template/default/`.
  - No package owns `orkui/template/revised-frontend/style/revised.css`. Put styles in the owning template's own `<style>` block.
- **Routes.** Every new controller action is declared `($p = null)` (`orkui/index.php:80-110`).
- **Commits.** At least one commit per package, prefixed `Enhancement: Digital waivers — <package>`, ending with the session's attribution lines. Stage your own files only (`git add <paths>`, never `git add -A`), and check `git diff --cached --stat` before committing.
- **DB discipline.**
  - Only Package 1 changes the schema or runs `ork-db-schema --reset`.
  - Packages 2–5 **must not** reset or migrate `ork_test`. They run concurrently, and a reset drops the other builders' fixtures.
  - Integration tests insert their own kingdom, park and players through `tests/Support/WaiverFixture.php` and remove them in `tearDown`. The local `ork_test` has no seed rows (0 kingdoms, parks and mundanes).
- **Test command:**
  ```
  cd /home/user/ORK3 && ORK3_TEST_DB_HOST=127.0.0.1 ORK3_TEST_DB_PORT=3306 \
    php -d memory_limit=-1 vendor/bin/phpunit -c phpunit.xml.dist --no-coverage <path>
  ```
  - Do **not** use `bin/run-unit-tests.sh`. Its `drift-check --strict` already fails here (missing extracted catalogs, one unclassified pre-existing migration).
  - Before this feature the unit suite stands at **1648 tests, 4 errors, 30 failures**, all pre-existing.
  - When your package is done, re-run `--testsuite unit` and confirm the error and failure counts did not grow, and that none of the failures mention Waiver, SecretBox or SmartWaiver.
- **SmartWaiver.** Never call an authenticated `api.smartwaiver.com` endpoint; there is no test account. All SmartWaiver code is exercised through `FakeWaiverTransport` and fixtures.

## Work packages and file ownership

| Pkg | Name | Runs | Owns (**C** create / **E** edit) |
|---|---|---|---|
| 1 | Foundation | first, alone | C `db-migrations/2026-12-21-digital-waivers.sql`; C `db-migrations/2026-12-21b-digital-waivers-legacy-backfill.sql`; E `tools/ork-db/manifests/migration-classification.json5`; E `config.dist.php`; E `config.dev.php`; E `config.test.php`; C `system/lib/ork3/class.SecretBox.php`; C `system/lib/ork3/class.WaiverNotice.php`; C `system/lib/ork3/class.Waiver.php`; C `system/lib/ork3/waiver/WaiverProvider.php`; C `system/lib/ork3/waiver/SignedWaiver.php`; C `system/lib/ork3/waiver/WaiverProviders.php`; C `orkui/model/model.Waiver.php`; C `tests/Support/WaiverFixture.php`; C `tests/Support/FakeWaiverProvider.php`; C `tests/Unit/SecretBoxTest.php`; C `tests/Unit/WaiverNoticeTest.php`; C `tests/Unit/WaiverTokenTest.php`; C `tests/Integration/WaiverRecomputeTest.php`; C `tests/Integration/WaiverConfigTest.php`; C `tests/Integration/WaiverIngestTest.php`; C `tests/Integration/WaiverSweepTest.php` |
| 2 | Providers + sweep cron | after 1, parallel | C `system/lib/ork3/waiver/WaiverHttpTransport.php`; C `system/lib/ork3/waiver/CurlWaiverTransport.php`; C `system/lib/ork3/waiver/SmartWaiverClient.php`; C `system/lib/ork3/waiver/SmartWaiverProvider.php`; C `system/lib/ork3/waiver/LinkProvider.php`; C `bin/waiver-sweep.php`; C `tests/Support/FakeWaiverTransport.php`; C `tests/fixtures/smartwaiver/` (all files); C `tests/Unit/SmartWaiverClientTest.php`; C `tests/Unit/SmartWaiverProviderTest.php`; C `tests/Unit/LinkProviderTest.php`; C `tests/Unit/WaiverProvidersRegistryTest.php` |
| 3 | Player signing flow, QR, SelfReg | after 1, parallel | C `orkui/controller/controller.Waiver.php`; C `orkui/template/revised-frontend/Waiver_sign.tpl`; C `orkui/template/revised-frontend/Waiver_start.tpl`; E `orkui/controller/controller.QR.php`; E `orkui/controller/controller.SelfReg.php`; E `orkui/template/revised-frontend/SelfReg_form.tpl`; C `tests/Unit/WaiverRoutesTest.php` |
| 4 | Kingdom/park admin: waiver config panel, officer JSON, **Expire Waivers tool**, park QR | after 1, parallel | C `system/lib/ork3/class.WaiverBulkFilter.php`; C `system/lib/ork3/class.WaiverBulkExpire.php`; C `orkui/model/model.WaiverBulkExpire.php`; C `orkui/controller/controller.WaiverAjax.php`; E `orkui/controller/controller.KingdomAjax.php`; E `orkui/controller/controller.ParkAjax.php`; E `orkui/template/revised-frontend/Kingdomnew_index.tpl`; E `orkui/template/revised-frontend/Parknew_index.tpl`; C `orkui/template/revised-frontend/script/waiver-admin.js`; E `orkui/template/revised-frontend/script/revised.js`; C `tests/Unit/WaiverBulkFilterTest.php`; C `tests/Unit/WaiverAjaxRoutesTest.php`; C `tests/Integration/WaiverBulkExpireTest.php` |
| 5 | Player profile + legacy flag sync | after 1, parallel | E `system/lib/ork3/class.Player.php`; E `orkui/controller/controller.Player.php`; E `orkui/template/revised-frontend/Playernew_index.tpl`; C `orkui/template/revised-frontend/script/waiver-profile.js`; C `tests/Integration/WaiverLegacySyncTest.php` |

Each hot file has exactly one owner:

| File | Owner |
|---|---|
| `Playernew_index.tpl` | P5 |
| `class.Player.php` | P5 |
| `revised.js` | P4 |
| `Kingdomnew_index.tpl` | P4 |
| `Parknew_index.tpl` | P4 |
| `controller.KingdomAjax.php` | P4 |
| `controller.ParkAjax.php` | P4 |
| `controller.SelfReg.php` | P3 |
| `SelfReg_form.tpl` | P3 |
| `controller.QR.php` | P3 |

**No package edits** `controller.PlayerAjax.php`, `controller.Kingdom.php`, `controller.Park.php`, `revised.css` or anything under `orkservice/`.

**Cross-package contracts.** Packages call each other only through URLs and JSON, so they can be built in parallel:

| Consumer | Calls | Provider |
|---|---|---|
| P5 alert and card | link to `Waiver/sign`; fetch `QR/waiver/player/{mid}` | P3 |
| P5 alert and card | POST `WaiverAjax/waiver/{id}/approve` and `reject` | P4 |
| P4 park modal and kingdom panel | fetch `QR/waiver/park/{pid}` and `QR/waiver/kingdom/{kid}` | P3 |

---

## Package 1 — Foundation (runs first)

**Goal:** everything the other packages build on:
- schema and config constants
- `SecretBox`, `WaiverNotice`, the provider interface and the registry
- the complete `Waiver` domain class: config, rows, recompute, status, signing orchestration, ingest, webhook, tokens, sweep, officer lists, scope and bulk expiry primitives
- `Model_Waiver`, the test fixture and the fake provider
- unit and integration tests for all of the above

### 1.1 Frozen public API

Later packages code against this API. Change it only by recording the change in "API deviations" at the end of this plan.

**Return convention.** A method that can refuse returns `['Status'=>0, ...]` on success, or `['Status'=>1|3, 'Error'=>string]` (1 = invalid or not possible, 3 = not authorized). Methods marked **trusted** do no authorization (the caller already did); they are **not** exposed through `Model_Waiver`.

#### `system/lib/ork3/class.SecretBox.php` — `final class SecretBox` (static)
```php
public const KEY_HEX_LENGTH = 64;
public static function isConfigured(): bool;                 // WAIVER_SECRET_KEY const, else getenv('WAIVER_SECRET_KEY'); must be 64 hex chars
public static function deriveKey(string $context): string;   // 32 raw bytes = hash_hkdf('sha256', hex2bin(master), 32, $context); LogicException if !isConfigured()
public static function encrypt(string $plaintext, string $context): string;  // base64(nonce24 . sodium_crypto_secretbox(pt, nonce, deriveKey('ork-waiver-secrets:' . $context)))
public static function decrypt(string $blob, string $context): ?string;      // null on any failure (bad base64, short, MAC fail, unconfigured)
public static function mask(string $secret): string;         // '' → ''; strlen<=4 → '••••'; else '••••' . substr($secret, -4)
```
Contexts in use:
- `'kingdom:{id}'` for secrets
- `deriveKey('ork-waiver-sign-token')`
- `deriveKey('ork-waiver-webhook')`

#### `system/lib/ork3/class.WaiverNotice.php` — `final class WaiverNotice` (static, pure)
```php
/** @return array{State:'none'|'pending'|'expiring'|'expired', Days:int, Until:string, Level:'info'|'warning'|'danger', Mode:string}|null */
public static function classify(string $state, ?string $expiresOn, string $mode, int $warnDays, ?string $today = null): ?array;
public static function message(array $notice): string;                      // exact copy: spec §7 table
public static function actionLabel(array $notice, bool $canSign): ?string;  // 'Sign your waiver' | 'Renew now' | 'Sign again' | null
public static function icon(array $notice): string;                         // 'fa-file-signature' (none/pending/expiring) | 'fa-exclamation-circle' (expired)
public static function dismissKey(array $notice): string;                   // State . ':' . Until
public static function stageFor(?array $notice): int;                       // 0 nothing; 1 expiring Days>7; 2 expiring Days<=7; 3 expired
public static function bellMessage(array $notice): ?string;                 // stage 1/2: "Your waiver expires in N days. Renew it from your profile." (N=0 "expires today.", N=1 "expires tomorrow.")
                                                                            // stage 3: "Your waiver has expired. Sign a new one from your profile."  else null
```
`classify` rules. `$state` is the value of `statusFor()['State']`. A malformed date counts as none. `Until` is `Y-m-d` or `''`.

| `$state` | Condition (`delta` = days from today to the expiry date) | Result |
|---|---|---|
| `active` | no expiry date | `null` |
| `active` | `0 <= delta <= warnDays` | `expiring`, `Days = delta`, warning |
| `active` | `delta > warnDays` | `null` |
| `active` | `delta < 0` | `expired`, `Days = -delta`, danger |
| `expired` | date in the past | `expired`, `Days` = days since, danger |
| `expired` | no date, or a date not yet past (bulk expire) | `expired`, `Days = 0`, danger ("Your waiver has expired.") |
| `pending` | — | `pending`, info |
| `none` | — | `none`; info when `$mode` is `none`/`manual`, otherwise warning |

#### `system/lib/ork3/waiver/WaiverProvider.php`

`interface WaiverProvider`, exactly as in spec §3. Methods: `id`, `label`, `settingsSchema`, `validateSettings`, `testConnection(array $settings, array $secrets, array $kingdomConfig)`, `beginSigning(array $settings, array $secrets, array $signer, array $intent)`, `supportsPull`, `fetchWaiver`, `findByReference`, `listSince`, `parseWebhook(string $rawBody, array $post)`, `consoleUrl`.

The network methods may throw `RuntimeException`; `Waiver` catches it.

#### `system/lib/ork3/waiver/SignedWaiver.php`
```php
final class SignedWaiver {
    public function __construct(
        public readonly string  $providerWaiverId,
        public readonly string  $templateId,
        public readonly ?string $reference,                 // 'ork_123_0123456789abcdef'
        public readonly string  $signedAt,                  // 'Y-m-d H:i:s' America/Chicago
        public readonly ?string $providerExpiresOn = null,  // 'Y-m-d'
        public readonly bool    $providerExpired = false,
        public readonly bool    $verified = true,
        public readonly bool    $isMinor = false,
        public readonly bool    $minorExpired = false,
        public readonly string  $signerName = '',
        public readonly ?string $guardianName = null,
    ) {}
}
```

#### `system/lib/ork3/waiver/WaiverProviders.php` — `final class WaiverProviders` (static)
```php
public static function get(string $mode): ?WaiverProvider;
    // 'link' → new LinkProvider(); 'smartwaiver' → new SmartWaiverProvider(); otherwise null.
    // Lazily require_once __DIR__.'/LinkProvider.php', or, for smartwaiver, WaiverHttpTransport.php,
    // CurlWaiverTransport.php, SmartWaiverClient.php and SmartWaiverProvider.php.
    // Returns null when a file or class is missing (before Package 2 merges). An override wins.
public static function override(string $mode, ?WaiverProvider $provider): void;  // tests; null removes the override
public static function reset(): void;                                            // clears all overrides
/** @return list<array{Id:string,Label:string,HasProvider:bool}> in order: none, manual, link, smartwaiver */
public static function modes(): array;
```
Package 2 must use these class names: `LinkProvider`; `SmartWaiverProvider` (constructor `(?WaiverHttpTransport $transport = null)`); `SmartWaiverClient`; `SmartWaiverException`; the interface `WaiverHttpTransport`; `CurlWaiverTransport`.

#### `system/lib/ork3/class.Waiver.php` — `final class Waiver` (static)

The top of the file `require_once`s `waiver/WaiverProvider.php`, `waiver/SignedWaiver.php` and `waiver/WaiverProviders.php`.

```php
public const MODES = ['none', 'manual', 'link', 'smartwaiver'];
public const TOKEN_TTL_SELF = 2592000;        // 30 days
public const TOKEN_TTL_OFFICER = 86400;       // 24 h
public const PREFILL_TTL = 86400;
public const INTENT_REUSE_MIN_SECONDS = 600;
public const INTENT_COOLDOWN_SECONDS = 60;
public const MSG_PROVIDER_DOWN = "We couldn't reach the waiver provider — please try again in a minute.";
public const MSG_COOLDOWN = 'Please wait a minute and try again.';
public const MSG_NO_SECRET_KEY = 'The ORK administrator must set WAIVER_SECRET_KEY before a provider can be connected.';

public static function uiRoute(string $route): string;   // HTTP_UI_REMOTE . 'index.php?Route=' . $route   (CLI-safe; never UIR)
```

**Config**
```php
public static function canConfigure(int $uid, int $kingdomId): bool;   // HasAuthority(uid, AUTH_KINGDOM, kid, AUTH_EDIT) || HasAuthority(uid, AUTH_ADMIN, 0, AUTH_ADMIN)
/** Resolved config (principality → parent when it has no row of its own, spec D1). Never contains secrets.
 * @return array{KingdomId:int, OwnerKingdomId:int, Inherited:bool, HasRow:bool, Mode:string, ExpireDays:?int, WarnDays:int,
 *   ParkMovePolicy:'keep'|'clear', Instructions:string, Settings:array<string,mixed>, SecretMasks:array<string,string>,
 *   WebhookUrl:?string, LastSyncAt:?string, LastError:?string, LastErrorAt:?string, LegacyDatedAt:?string,
 *   SecretKeyConfigured:bool, ProviderLabel:string, Ready:bool} */
public static function getConfig(int $kingdomId): array;
public static function saveConfig(int $uid, int $kingdomId, array $in): array;   // → {Status:0, Config, LegacyDated:int} | {Status:1|3, Error}
public static function testConnection(int $uid, int $kingdomId, array $in): array; // → {Status:0, Ok:bool, Message, Templates:list<{Id,Title}>, Warnings:list<string>} | error
public static function rotateWebhook(int $uid, int $kingdomId): array;           // → {Status:0, WebhookUrl} | error; webhook_nonce+1; audit 'Waiver::RotateWebhook'
public static function webhookToken(string $mode, int $kingdomId, int $nonce): string; // substr(hash_hmac('sha256', "webhook:$mode:$kid:$nonce", SecretBox::deriveKey('ork-waiver-webhook')), 0, 40)
/** @return list<array{Id:string,Label:string,Schema:list<array>}>   Schema is [] for none/manual */
public static function modesForUi(): array;
public static function signingAvailable(int $kingdomId): bool;                   // Ready && Mode in (link, smartwaiver)
public static function previewLinkUrl(int $uid, int $kingdomId, string $urlTemplate): array; // → {Status:0, Url} | error; rendered with the officer's own record
```

`getConfig` details:
- **No row:** Mode `none`, ExpireDays 365, WarnDays 30, ParkMovePolicy `clear` (matches today's clear-on-every-move), HasRow false.
- **`Ready`:**
  - `link`: `url_template` set and the provider available.
  - `smartwaiver`: SecretBox configured, `api_key` stored, `template_id` set, and the provider available.
  - `none`/`manual`: false.
- **`WebhookUrl`:** only for `smartwaiver` when SecretBox is configured: `uiRoute("Waiver/webhook/smartwaiver/{owner}/" . webhookToken('smartwaiver', owner, nonce))`.

`saveConfig` input (`$in`):
- `Mode`
- `ExpireDays` (int 1..3650; `null` or `''` means never)
- `WarnDays` (0..365)
- `ParkMovePolicy`
- `Instructions` (at most 1000 characters, tags stripped)
- `Settings` (keyed by schema `Key`; an empty value for a `secret` field keeps the stored secret)

`saveConfig` behaviour:
- **Validation:** checks the input through `provider->validateSettings()`. Mode `smartwaiver` is refused with `MSG_NO_SECRET_KEY` when `!SecretBox::isConfigured()`.
- **Principalities:** a principality that saves gets its own row and stops inheriting.
- **D2 dating:** when Mode is not `none`, `ExpireDays !== null` and `legacy_dated_at IS NULL`, run `UPDATE ork_waiver SET expires_on = today+ExpireDays, updated_at = NOW() WHERE kingdom_id = kid AND status = 'active' AND expires_on IS NULL`, then set `legacy_dated_at`. Flags do not change.
- **Audit:** `dangeraudit->audit('Waiver::SaveConfig', [KingdomId, Mode, ExpireDays, WarnDays, ParkMovePolicy, SecretsChanged, by_whom_id], 'Kingdom', kid, priorPublic, postPublic)`.

`testConnection` takes the same input; a blank secret falls back to the stored one.

**Flag, status and trusted writes**
```php
public static function recompute(int $mundaneId): int;      // trusted; returns 0|1
/** @return array{MundaneId:int, KingdomId:int, Mode:string, State:'none'|'pending'|'active'|'expired', WaiverId:?int,
 *   PendingWaiverId:?int, Source:?string, ConfirmMethod:?string, SignedAt:?string, ExpiresOn:?string, WarnDays:int,
 *   CanSign:bool, ProviderLabel:string, Instructions:string, Waivered:int} */
public static function statusFor(int $mundaneId, bool $repair = false): array;
/** @return array{State,Days,Until,Level,Message,ActionLabel:?string,ActionHref:?string,Icon,DismissKey}|null */
public static function noticeFor(array $status, ?string $today = null): ?array;  // ActionHref = uiRoute('Waiver/sign') when ActionLabel is set
public static function canVerifyPlayer(int $uid, int $mundaneId): bool;          // AUTH_PARK EDIT on the player's park, AUTH_KINGDOM EDIT on the player's kingdom, or admin
/** statusFor + {ConsoleUrl:?string, ProviderWaiverId:?string, CanVerify:bool,
 *   History:list<{WaiverId,Source,Status,ConfirmMethod,SignedAt,ExpiresOn,CreatedAt}> (newest first, max 10)}; null when !canVerifyPlayer */
public static function officerView(int $uid, int $mundaneId): ?array;
public static function recordManual(int $byUid, int $mundaneId, string $confirmMethod): int;  // trusted; 'officer'|'upload'; returns waiver_id
public static function revokeAll(int $byUid, int $mundaneId, string $reason): int;            // trusted; returns count
/** @return array{Count:int, WaiverIds:list<int>, MundaneIds:list<int>} */
public static function expireWaivers(array $waiverIds, int $byUid, string $reason, bool $notify = false): array;  // trusted
/** @return array{Count:int, WaiverIds:list<int>, MundaneIds:list<int>} */
public static function expireScope(string $scopeCol, int $scopeId, int $byUid, string $reason): array;            // trusted
public static function onPlayerMoved(int $mundaneId, int $oldKingdomId, int $oldParkId, int $newKingdomId, int $newParkId, int $byUid): int; // trusted; returns flag
public static function onPlayersMerged(int $fromMundaneId, int $toMundaneId): int;                                // trusted; returns flag(to)
```

- **`recompute`.**
  1. **Self-heal:** if the player has no waiver row in any kingdom and `waivered = 1`, insert a legacy row for the current kingdom.
  2. **Flag:** compute it per spec §1 (active row in the current kingdom with no expiry date, or an expiry of today or later).
  3. **Write:** write only on change, together with `modified`.
  4. **Caches:** after a write, bust them through `Ork3::$Lib->player->bustRosterCachesForPlayer($mid)` and `->bustPlayerProfileCaches($mid)`.
- **`statusFor`** reads the player's **current** kingdom only. With `$repair` it calls `recompute` when the stored flag disagrees. `Waivered` is the flag after any repair.
- **`recordManual`** creates an active row: `signed_at = NOW()`, `expires_on` per the config (NULL in mode `none`). It supersedes the previous row, then recomputes.
- **`revokeAll`** turns active and pending rows (current kingdom) into `revoked` with `status_reason`, then recomputes.
- **`expireWaivers`.** Only rows with `status = 'active'` are touched, in one transaction:
  - each row: status `expired`, `status_reason = $reason`, `updated_at = NOW()`
  - when `!$notify`: also `notified_stage = 3`
  - the affected mundanes: set `ork_mundane.waivered = 0` set-based, then bust each player's caches

  This is safe because each player has exactly one active row per kingdom and the rows belong to the player's current kingdom (the caller guarantees that). The method returns the ids it actually changed.
- **`expireScope`** (behind `Player::ResetWaivers`).
  - **Scope:** `$scopeCol` is `'kingdom_id'` or `'park_id'` of `ork_mundane`, non-Legend players only.
  - **Steps:**
    1. Self-heal: `recompute` each in-scope player who has `waivered = 1` and no rows.
    2. Collect the active rows of each player's current kingdom.
    3. Call `expireWaivers(…, false)`.
- **`onPlayerMoved`** revokes with reason `park_move` when the move stays in the same kingdom and the policy is `clear` (or the kingdom has no config row), then recomputes.
- **`onPlayersMerged`** re-points `ork_waiver` and `ork_waiver_intent` to the surviving player, keeps the newest-expiry active row per kingdom (the others become `superseded`), then runs `recompute(to)`.

**Signing**
```php
/** @return array{MundaneId,KingdomId,ParkId,Persona,GivenName,Surname,Email,KingdomName,ParkName}|null  (null: missing, Legend, suspended) */
public static function resolveSigner(int $mundaneId): ?array;
/** $via in ('profile','selfreg','qr_player','qr_static')
 * @return array{Status:0, Kind:'info'|'redirect', Mode, Url:?string, ConfirmKind:?'provider'|'attest', Persona, KingdomName,
 *   Instructions, ProviderLabel, SendsName:bool, SendsEmail:bool, State:string}|array{Status:1, Error:string} */
public static function beginSigning(int $mundaneId, string $via): array;
/** @return array{Status:0, State:string, ExpiresOn:?string, Ingested:int} */
public static function checkPending(int $mundaneId): array;
/** link mode only: confirm 'officer' → pending (one at most; a repeat returns it), 'self_attest' → active */
public static function attest(int $mundaneId, int $actorUid, string $via): array;   // → {Status:0, State, WaiverId} | {Status:1, Error}
public static function approve(int $uid, int $waiverId): array;                      // pending → active; Status 3 unless canVerifyPlayer
public static function reject(int $uid, int $waiverId, string $reason): array;       // pending → rejected; status_reason = substr(reason, 0, 40)
/** @return array{Result:'created'|'duplicate'|'unmatched'|'rejected', WaiverId:?int, Reason:?string} */
public static function ingest(int $ownerKingdomId, SignedWaiver $w, string $via): array;   // rules in spec §6 Ingest; sends Notification 'waiver_received'
/** @return array{Result:'ignored'|'duplicate'|'created'|'unmatched'|'rejected'|'error'} */
public static function handleWebhook(string $mode, int $kingdomId, string $token, string $rawBody, array $post): array;
```

- **`beginSigning`:**
  - **No flow:** mode `none` or `manual`, or a config that is not Ready, returns Kind `info`.
  - **Renewal:** an already-active player may still sign.
  - **Intent selection:**
    - Reuse the newest open intent that has a `redirect_url` with more than `INTENT_REUSE_MIN_SECONDS` left.
    - If an intent for this player was created less than `INTENT_COOLDOWN_SECONDS` ago, return Status 1 with `MSG_COOLDOWN`.
    - Otherwise create a new intent with nonce `bin2hex(random_bytes(8))`.
  - **Provider call:** `provider->beginSigning` with intent `{IntentId, Nonce, Reference: "ork_{mid}_{nonce}", ReturnUrl: uiRoute('Waiver/done')}`; store the returned redirect URL and its expiry.
  - **Provider failure:** an exception from the provider returns Status 1 with `MSG_PROVIDER_DOWN` and stores the error in `last_error` (at most 255 characters, no secrets).
- **`checkPending`** looks at open intents from the last 7 days, calls `findByReference` for each and ingests what it finds. Provider errors are swallowed (`Ingested` 0).
- **`approve`** sets `verified_by`/`verified_at`, `signed_at = created_at`, `expires_on` per the config, supersedes the older row and recomputes.

**Tokens**
```php
public static function signToken(int $mundaneId, int $kingdomId, int $expiresAt, string $key): string; // pure: "{mid}.{kid}.{exp}." . substr(hash_hmac('sha256', "waiver-sign:$mid:$kid:$exp", $key), 0, 32)
/** @return array{MundaneId:int,KingdomId:int,ExpiresAt:int}|null */
public static function parseSignToken(string $token, string $key, int $now): ?array;   // pure: /^\d+\.\d+\.\d+\.[0-9a-f]{32}$/, hash_equals, exp > now
public static function cleanToken(string $raw): string;                                 // preg_replace('/[^0-9a-f.]/', '', strtolower($raw)), at most 80 chars
public static function issueSignToken(int $uid, int $mundaneId): array;  // → {Status:0, Token, Url: uiRoute('Waiver/t/'.$t), ExpiresAt:'Y-m-d H:i:s'} | error
public static function verifySignToken(string $token): ?array;          // parseSignToken(deriveKey('ork-waiver-sign-token')) + current kingdom == token kid + resolveSigner not null
```
`issueSignToken` TTL: the player themselves gets `TTL_SELF`; an officer who passes `canVerifyPlayer` gets `TTL_OFFICER`; anyone else gets Status 3. It returns Status 1 when `!SecretBox::isConfigured()` or `!signingAvailable`.

**Sweep, reconcile and officer lists**
```php
public static function sweepExpiry(string $today): array;   // → {Expired:int, Notified:int, Recomputed:int}; spec §6; skips Legends; no notifications for mode-none kingdoms
public static function reconcileAll(int $now): array;       // → list<{KingdomId, Fetched, Created, Unmatched, Error:?string}>; on 429, sleep(min(60, retryAfter)) once, then stop that kingdom
public static function pendingForKingdom(int $uid, int $kingdomId): array;  // → {Status:0, Rows:list<{WaiverId,MundaneId,Persona,ParkId,ParkName,Source,ConfirmMethod,CreatedAt}>} | {Status:3}
public static function roster(int $uid, int $kingdomId, string $filter, int $parkId = 0): array;  // filter pending|expiring|expired → {Status:0, Rows:list<{MundaneId,Persona,ParkId,ParkName,State,ExpiresOn,Source,WaiverId}>}; max 500
public static function counts(int $kingdomId): array;       // → {Pending:int, Expiring:int, Expired:int}
```
`pendingForKingdom` and `roster` require `canConfigure`.

#### `orkui/model/model.Waiver.php` — `class Model_Waiver extends Model`

Pure pass-through; each method forwards to the `Waiver::` method of the same meaning:

| Area | Methods |
|---|---|
| Config | `get_config(int $kid)`, `can_configure(int $uid, int $kid)`, `save_config(int $uid, int $kid, array $in)`, `test_connection(int $uid, int $kid, array $in)`, `rotate_webhook(int $uid, int $kid)`, `modes_for_ui()`, `signing_available(int $kid)`, `preview_link_url(int $uid, int $kid, string $tpl)` |
| Status | `status_for(int $mid, bool $repair = false)`, `notice_for(array $status)`, `officer_view(int $uid, int $mid)`, `can_verify_player(int $uid, int $mid)` |
| Signing | `begin_signing(int $mid, string $via)`, `check_pending(int $mid)`, `attest(int $mid, int $actorUid, string $via)`, `approve(int $uid, int $wid)`, `reject(int $uid, int $wid, string $reason)`, `handle_webhook(string $mode, int $kid, string $token, string $raw, array $post)` |
| Tokens | `issue_sign_token(int $uid, int $mid)`, `verify_sign_token(string $t)`, `clean_token(string $t)` |
| Officer lists | `pending_for_kingdom(int $uid, int $kid)`, `roster(int $uid, int $kid, string $filter, int $parkId = 0)`, `counts(int $kid)` |
| URLs | `ui_route(string $r)` |

Trusted methods and `ingest` are **not** exposed.

#### `tests/Support/WaiverFixture.php` — `final class WaiverFixture`
- **Construction:** `create(): self` (PDO from the `DB_*` constants, `ERRMODE_EXCEPTION`); `pdo(): PDO`.
- **Org rows:** `createKingdom(string $suffix = 'k', int $parentKingdomId = 0): int`; `createPark(int $kingdomId, string $suffix = 'p'): int`.
- **People:**
  - `createPlayer(int $parkId, string $suffix = 'pl', int $waivered = 0): array{mundane_id:int, token:string, park_id:int, kingdom_id:int}`
  - `createParkOfficer(int $parkId, string $suffix = 'po')`: same shape, plus an `AUTH_PARK`/`AUTH_EDIT` row
  - `createKingdomOfficer(int $kingdomId, string $suffix = 'ko')`: plus an `AUTH_KINGDOM`/`AUTH_EDIT` row
  - `setLegend(int $mid): void`
- **Attendance and reads:** `addAttendance(int $mid, int $parkId, string $date): void` (a minimal `ork_attendance` row for the bulk-expire tests; track it for cleanup); `waiverRows(int $mid): list<array>`; `flag(int $mid): int`.
- **Cleanup:** `cleanup(): void` deletes the fixture's rows from `ork_waiver`, `ork_waiver_intent`, `ork_waiver_config`, `ork_notification`, `ork_attendance`, `ork_authorization`, `ork_mundane`, `ork_park` and `ork_kingdom`. It also deletes `ork_dangeraudit` rows whose entity ids are the fixture's.
- **Insert rules:** set every NOT NULL column explicitly. Copy the mundane and authorization columns from `AttendanceFixture::insertMundane`/`insertAuthorization`. Every test's `setUp` must `unset($_SESSION['is_authorized_mundane_id'])` and call `Legend::clearMemo()`, as `AccountRecoveryTest` does.

#### `tests/Support/FakeWaiverProvider.php`

`final class FakeWaiverProvider implements WaiverProvider`. Public properties hold the canned returns: `$schema`, `$errors`, `$testResult`, `$beginResult`, `?SignedWaiver $fetchResult`, `?SignedWaiver $findResult`, `$listResult`, `?string $webhookId`, `?Throwable $throwOnBegin`. `$calls` collects every call as `[method, args]`.

### 1.2 Tasks

- [ ] **Step 1 — Migrations.**
  1. Write both SQL files verbatim from spec §1.
  2. Append to `migration-classification.json5`, as its last entries:
     - `"2026-12-21-digital-waivers.sql": { "class": "S", "render": "full", "notes": "Digital waivers: ork_waiver_config (per-kingdom mode/expiry/provider settings, sodium-encrypted secrets), ork_waiver (one row per signing event), ork_waiver_intent (prefill/sign intents); CREATE TABLE IF NOT EXISTS, DDL only, idempotent" }`
     - `"2026-12-21b-digital-waivers-legacy-backfill.sql": { "class": "PB", "render": "skip", "notes": "One undated legacy ork_waiver row per waivered=1 player with no waiver row; NOT EXISTS-guarded, re-runnable" }`
  3. Run `ork-db-schema /home/user/ORK3 --reset`, then `mariadb -uork -psecret -h127.0.0.1 ork_test -e "SHOW TABLES LIKE 'ork_waiver%'"`: you must see 3 tables. If they are missing, apply the DDL file directly with `mariadb -uroot ork_test < db-migrations/2026-12-21-digital-waivers.sql`.
  4. Run the backfill twice against `ork_test`; it must not error.
- [ ] **Step 2 — Config.** Add `WAIVER_SECRET_KEY` to each config file:
  - `config.dist.php`: `''`, directly after `SURVEY_EDIT_SECRET`, with a comment in the same style saying what it keys, how to generate one (`php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`), and that leaving it empty turns off provider modes, per-player QR and webhooks.
  - `config.dev.php`: `getenv('WAIVER_SECRET_KEY') ?: '<64 hex dev>'`.
  - `config.test.php`: a fixed 64-hex value.
- [ ] **Step 3 — Failing unit tests:**
  - `SecretBoxTest`:
    - round trip
    - a different context fails
    - a tampered blob gives null
    - garbage base64 gives null
    - `mask` cases
    - `isConfigured` is true under the test config
  - `WaiverNoticeTest`:
    - every row of the `classify` table above
    - boundaries: Days 0, 1, `warn_days` and `warn_days+1`
    - expired yesterday, N days ago, no date, and a future date (bulk) → Days 0
    - malformed dates
    - `none` is info or warning by mode
    - `actionLabel` with `canSign=false`
    - `stageFor` 0–3, `bellMessage`, `dismissKey`
  - `WaiverTokenTest`:
    - `signToken`/`parseSignToken` round trip
    - a wrong key
    - a flipped digit in each field
    - an expired token
    - malformed shapes
    - `cleanToken`
- [ ] **Step 4 — Implement** `SecretBox`, `WaiverNotice` and the three `waiver/` files. Run the unit tests; they must pass.
- [ ] **Step 5 — Failing integration tests.** Each skips when `!ork3_test_db_available()`. Use `WaiverProviders::override('smartwaiver', new FakeWaiverProvider())` and `override('link', …)` where a provider is needed.
  - **`WaiverRecomputeTest`:**
    - `testNoRowsWaiveredSelfHealsLegacyRow`
    - `testActiveUndatedRowSetsFlag`
    - `testExpiredDateClearsFlagWithoutSweep`
    - `testPendingDoesNotSetFlag`
    - `testOtherKingdomRowDoesNotCount`
    - `testRecordManualSupersedesPreviousActive` (exactly one active row afterwards)
    - `testRevokeAllClearsFlag`
    - `testExpireWaiversSetsExpiredReasonAndClearsFlag`
    - `testExpireWaiversSuppressesBellUnlessNotify` (checks `notified_stage`)
    - `testExpireWaiversIgnoresNonActiveIds`
    - `testExpireScopeSelfHealsAndExpiresKingdomAndParkSkippingLegends`
    - `testOnPlayerMovedSameKingdomKeepVsClearVsNoConfig`
    - `testOnPlayerMovedCrossKingdomUnwaivers`
    - `testOnPlayersMergedRepointsAndKeepsOneActive`
    - `testStatusForRepairFixesStaleFlag`
  - **`WaiverConfigTest`:**
    - `testOnlyKingdomEditMaySave` (a park officer gets 3)
    - `testDefaultsWhenNoRow`
    - `testPrincipalityInheritsParent`
    - `testSecretEncryptedNeverReturned`: `secrets_enc` does not contain the key, `getConfig` returns only the mask, and the audit row does not contain the key
    - `testBlankSecretKeepsStored`
    - `testLegacyRowsDatedFromTodayOnFirstExpiryEnable` (expiry is today+365; `LegacyDated` count is right; a second save dates nothing)
    - `testModeNoneDoesNotDate`
    - `testWebhookUrlRotates`
  - **`WaiverIngestTest`:**
    - `testBeginSigningCreatesIntentAndReusesLiveOne`
    - `testCooldownRefusesSecondIntentWithinMinute`
    - `testProviderExceptionGivesFriendlyMessageAndLastError`
    - `testIngestCreatesActiveRowAndNotification`
    - `testIngestIdempotent`
    - `testIngestRejectsWrongTemplate`
    - `testIngestUnmatchedWithoutReference`
    - `testIngestRejectsNonceOfOtherPlayer`
    - `testIngestRejectsUnverifiedWhenConfigured`
    - `testMinorExpiredStoredExpired`
    - `testProviderExpiryCapsOrkExpiry`
    - `testHandleWebhookBadTokenIgnored`
    - `testHandleWebhookRefetchesAndIngests` (only `fetchResult` is trusted, never the body)
    - `testCheckPendingIngestsViaFindByReference`
    - `testAttestOfficerPendingThenApprove`
    - `testAttestSelfAttestActive`
    - `testRejectByUnrelatedOfficerRefused`
    - `testIssueAndVerifySignToken` (self 30 d; officer 24 h; unrelated user gets 3; after a kingdom move, verify returns null)
  - **`WaiverSweepTest`:**
    - `testSweepFlipsExpiredAndClearsFlag`
    - `testSweepNotifiesStageOnceEach` (run twice; one notification per stage)
    - `testSweepSkipsLegends`
    - `testSweepSkipsModeNoneNotifications`
    - `testSweepDoesNotNotifyBulkExpiredRows`
- [ ] **Step 6 — Implement** `class.Waiver.php` and `model.Waiver.php`. Multi-row writes (supersede, merge, approve, expireWaivers) run inside `START TRANSACTION` … `COMMIT`, with a rollback on failure. Run the four integration files; they must pass.
- [ ] **Step 7 — Lint and regression.**
  - `php -l` on every new PHP file.
  - `--testsuite unit` shows no new failures.
  - `ENVIRONMENT=TEST php -r 'require "startup.php";'` from the repo root exits 0 with no output, which proves startup still instantiates every class.
- [ ] **Step 8 — Commit:** `Enhancement: Digital waivers — foundation (schema, SecretBox, Waiver domain, WaiverNotice)`.

### 1.3 Done when

- [ ] Three `ork_waiver*` tables exist after `ork-db-schema /home/user/ORK3 --reset`, and the backfill runs twice cleanly.
- [ ] These pass with the test command: `tests/Unit/SecretBoxTest.php`, `tests/Unit/WaiverNoticeTest.php`, `tests/Unit/WaiverTokenTest.php`, `tests/Integration/WaiverRecomputeTest.php`, `tests/Integration/WaiverConfigTest.php`, `tests/Integration/WaiverIngestTest.php`, `tests/Integration/WaiverSweepTest.php`.
- [ ] `--testsuite unit` shows no new failures; `JsonServerExposureTest` and `DuesNoticeTest` pass; `grep -n Waiver orkservice/Json/index.php` returns nothing.
- [ ] The code matches §1.1 exactly (names, parameter order, return keys). Any difference is recorded under "API deviations" before Packages 2–5 start.

---

## Package 2 — Providers (SmartWaiver + Link) and sweep cron

**Goal:** a fully mockable SmartWaiver v4 adapter and a link-mode provider, both implementing `WaiverProvider`, plus `bin/waiver-sweep.php`.

**Consumes:** `WaiverProvider`, `SignedWaiver`, `WaiverProviders`, `Waiver::sweepExpiry`, `Waiver::reconcileAll` (P1).
**Provides:** the classes named in §1.1, which `WaiverProviders::get` discovers automatically.

### Signatures
```php
interface WaiverHttpTransport {
    /** @return array{Status:int, Headers:array<string,string>, Body:string, Error:?string}   lowercased header names; Status 0 + Error on transport failure */
    public function request(string $method, string $url, array $headers, ?string $body): array;
}
final class CurlWaiverTransport implements WaiverHttpTransport {}   // CURLOPT_CONNECTTIMEOUT 5, CURLOPT_TIMEOUT 10, CURLOPT_HEADERFUNCTION collects headers
class SmartWaiverException extends RuntimeException {
    public function __construct(string $message, public readonly int $httpStatus = 0, public readonly string $type = '', public readonly ?int $retryAfter = null) { parent::__construct($message, $httpStatus); }
}
final class SmartWaiverClient {
    public const DEFAULT_BASE_URL = 'https://api.smartwaiver.com';
    public function __construct(string $apiKey, WaiverHttpTransport $transport, string $baseUrl = self::DEFAULT_BASE_URL);  // InvalidArgumentException when !isAllowedBaseUrl
    public static function isAllowedBaseUrl(string $url): bool;    // https; host is smartwaiver.com or *.smartwaiver.com; no userinfo, no port
    public function templates(bool $publishedOnly = true): array;  // ['templates']
    public function settings(): array;                              // ['settings'] (holds rollingExpiration)
    public function prefill(string $templateId, array $body): array;// ['prefill'] {uuid, expiration, url}
    public function waivers(array $query): array;                   // ['waivers']; query keys: templateId, externalId, fromDts, limit, offset
    public function waiver(string $waiverId): array;                // ['waiver']; always pdf=false
}
final class SmartWaiverProvider implements WaiverProvider { public function __construct(?WaiverHttpTransport $transport = null); }
final class LinkProvider implements WaiverProvider {
    public const PLACEHOLDERS = ['mundane_id','persona','given_name','surname','email','kingdom_id','kingdom_name','park_id','park_name','ork_ref','return_url'];
    public function render(string $template, array $signer, array $intent): string;
}
```
Ids (`templateId`, `waiverId`) must match `/^[A-Za-z0-9]{1,64}$/`, checked before any request goes out. Every query value is passed through `rawurlencode`.

### Tasks

- [ ] **Step 1 — Fixtures** in `tests/fixtures/smartwaiver/`. Copy each from the docs example JSON, and add a `README.md` listing the source docs line of each file:

  | File | Source and changes |
  |---|---|
  | `templates.json` | SW ~L4800-4830 |
  | `settings.json` | `v4/settings` near L5667; set `rollingExpiration` to `"365D"` |
  | `prefill.json` | ~L3375-3385 |
  | `waivers-list.json` | ~L5880-5925; add `"externalId": "ork_123_0123456789abcdef"` and `prefillId`, which the field list documents at L6259-6267 |
  | `waiver.json` | ~L6302-6400; add `externalId`; set `verified:true` |
  | `waiver-minor.json` | as `waiver.json` with `participants[0].isMinor:true`, `minorExpired:true` and a guardian |
  | `error-404.json`, `error-400.json`, `error-429.json` | error bodies; the test supplies the `Retry-After: 17` header |
  | `webhook-form.txt` | `unique_id=6jebdfxzvrdkd&event=new-waiver&credential=x` |
  | `webhook.json` | — |
- [ ] **Step 2 — `FakeWaiverTransport`.** It queues `(method, urlPrefix) → response`, records each request, and fails the test on any unexpected request.
- [ ] **Step 3 — Failing tests.**
  - **`SmartWaiverClientTest`:**
    - Bearer and JSON headers are sent
    - the base URL guard refuses `http://`, `evil.com`, `smartwaiver.com.evil.com`, userinfo and a port
    - `pdf=false` is sent
    - query values are encoded
    - 404 raises an exception carrying `type`
    - 429 sets `retryAfter = 17`
    - a transport failure (Status 0) is reported
    - a non-JSON body is handled
    - an invalid id is refused before any request
  - **`SmartWaiverProviderTest`:**
    - schema per spec §4
    - `validateSettings`
    - `testConnection`: template found and not found; the rolling-expiry warning (`365D` vs `expire_days = 300` warns, `never` does not); a `settings()` failure is only a warning
    - `beginSigning`: the exact prefill body; participants omitted when there are no names; email sent only with `prefill_email`; a `prefill.url` on another host raises an exception
    - `fetchWaiver` mapping for both fixtures, including the UTC→America/Chicago conversion of a fixed `createdOn`
    - `findByReference` takes the newest match and fetches it
    - `listSince` query and `More`
    - `parseWebhook`: form body, JSON body, wrong event, bad id, empty body
    - `consoleUrl`
  - **`LinkProviderTest`:**
    - every placeholder
    - encoding of `& = # space` and unicode
    - placeholders that are absent send nothing
    - an unknown `{foo}` is a `validateSettings` error
    - a non-http(s) URL is refused
    - `ConfirmKind` is `attest`
    - `supportsPull()` is false
  - **`WaiverProvidersRegistryTest`:**
    - `get` returns the right types; `manual` and `none` give null
    - an override wins over the default
    - `reset()` clears overrides
    - `modes()` reports `HasProvider`
- [ ] **Step 4 — Implement** per spec §4–5. Parse `createdOn` as UTC with `new DateTime($s, new DateTimeZone('UTC'))`, then convert with `->setTimezone(new DateTimeZone('America/Chicago'))`. Exception messages are plain text and never contain the key.
- [ ] **Step 5 — `bin/waiver-sweep.php`.**
  - Copy the guard, shim and header of `bin/survey-credit-sweep.php`, with the cron line from spec §11.
  - Call `Waiver::sweepExpiry(date('Y-m-d'))`, then `Waiver::reconcileAll(time())`.
  - Print one summary line and one line per kingdom that had a change, then exit 0.
- [ ] **Step 6 — Verify.**
  - The four test files pass.
  - `php -l` on each file.
  - `ENVIRONMENT=TEST php bin/waiver-sweep.php` exits 0 without making any network call.
- [ ] **Step 7 — Commit:** `Enhancement: Digital waivers — SmartWaiver and link providers, sweep cron`.

### Done when

- [ ] The four unit tests pass, and the P1 integration tests still pass (without a DB reset).
- [ ] Every SmartWaiver test uses `FakeWaiverTransport` (grep to confirm), and no test opens a socket.
- [ ] `--testsuite unit` shows no new failures.

---

## Package 3 — Player signing flow, QR, SelfReg

**Goal:** every place a player starts or finishes signing.

**Consumes:**
- `Model_Waiver`: `begin_signing`, `check_pending`, `attest`, `status_for`, `verify_sign_token`, `clean_token`, `issue_sign_token`, `handle_webhook`, `signing_available`, `get_config`, `ui_route`
- `Model_Park::get_park_name` / `get_park_info` (read their return shapes before you use them)

**Provides:**
- Routes: `Waiver/sign`, `Waiver/t/{token}`, `Waiver/start/{park|kingdom}/{id}`, `Waiver/done`, `Waiver/check`, `Waiver/attest`, `Waiver/webhook/{mode}/{kid}/{token}`.
- `QR/waiver/{player|park|kingdom}/{id}`, returning `{status:0, data:"<base64 PNG>", url:string, expires_at:?string}` or `{status:1|3|5, error}`. `expires_at` is null for park and kingdom codes.

### Tasks

- [ ] **Step 1 — `controller.Waiver.php`** (`Controller_Waiver extends Controller`; every action `($p = null)`; loads the `Waiver` model).
  - **`private resolvePlayer(): ?array{MundaneId:int, ViaToken:bool}`.** A `session->waiver_token` that passes `verify_sign_token` wins over `session->user_id`. Clear a token that no longer verifies.
  - **`sign`:**
    1. Send `Cache-Control: no-store` and `Referrer-Policy: no-referrer`.
    2. With no player, redirect to `Login/login/Waiver/sign`.
    3. Otherwise call `begin_signing($mid, $via)`, where `$via` is `qr_player` for a token, `selfreg` when `$_GET['first']` is set, else `profile`.
    4. Render `../revised-frontend/Waiver_sign.tpl` with `Sign`, `Status`, `First`, `ProfileUrl`, `CheckUrl` and `AttestUrl`.
  - **`t`:**
    - Clean the token into `session->waiver_token` and redirect to `Waiver/sign` before anything renders. Send the same two headers.
    - When the token fails to verify, render `Waiver_sign.tpl` with `Sign = ['Status'=>1, 'Error'=>'This waiver code has expired. Ask an officer for a new one, or sign in and sign from your profile.']`.
  - **`check`:**
    - POST only.
    - JSON, with output buffers cleared first (as `controller.QR.php` does).
    - Returns `{status:0, state, expires_on, ingested}`, or `{status:5, error:'Not signed in'}`.
  - **`attest`:**
    - POST only.
    - Calls `attest($mid, (int)($this->session->user_id ?? 0), $via)`.
    - Puts a flash message in `session->waiver_flash` and redirects to `Waiver/sign`.
  - **`done`:** call `check_pending`, then render the template in status mode.
  - **`start`:**
    - Parse `park|kingdom/{id}`; an unknown target redirects home.
    - A logged-in player is redirected to `Waiver/sign`.
    - Otherwise render `Waiver_start.tpl` with the org name, a **Log in to sign** link (`UIR.'Login/login/Waiver/sign'`) and "New player? Ask a park officer for a registration link."
  - **`webhook`:**
    1. Parse `{mode}/{kid}/{token}`.
    2. Read `php://input` (cap 64 KB) and `$_POST`, and call `handle_webhook`.
    3. Always clear the buffers, send `http_response_code(200)` with `Content-Type: text/plain`, echo `ok` and exit. This applies to every method and every outcome.
- [ ] **Step 2 — `Waiver_sign.tpl`.** Self-contained `<style>`, with dark-mode support.
  - **Error state:** the message plus a profile link.
  - **Info state:** "Your kingdom records waivers in person." plus the kingdom's instructions.
  - **Redirect state:**
    - "Signing for {Persona}", then the instructions.
    - A privacy line: "Your legal name will be sent to {KingdomName}'s waiver provider ({ProviderLabel})." When the email is sent too, add "…and your email".
    - **Open waiver** (`target=_blank rel="noopener noreferrer"`).
    - When `ConfirmKind` is `provider`: an **I've signed — check now** button that POSTs `CheckUrl`, and an auto-poll every 10 s for 10 minutes. On `active` it shows "Waiver received — valid until {date}" (or "does not expire") and a profile link.
    - When `ConfirmKind` is `attest`: an **I've submitted my waiver** form.
  - **Status state:** the current state and the expiry date.
  - **`First`:** adds "One more step: sign the {Kingdom} waiver" and **Skip for now**, which goes to the profile.
- [ ] **Step 3 — `Waiver_start.tpl`:** the page `start` renders.
- [ ] **Step 4 — `controller.QR.php`.**
  - Extract `private function pngFor(string $url): ?string` from `link()`. `link()` keeps its exact current behaviour.
  - Add `public function waiver($p = null)`:
    - `player/{mid}` requires a session: call `issue_sign_token($uid, $mid)` and encode the returned `Url`.
    - `park/{pid}` and `kingdom/{kid}`: the org must exist. When `!signing_available(kingdom)`, return `{status:1, error:'Your kingdom has not set up digital waivers yet.'}`. Otherwise encode `ui_route("Waiver/start/park/{pid}")` or `ui_route("Waiver/start/kingdom/{kid}")`.
- [ ] **Step 5 — SelfReg.**
  - In `controller.SelfReg.php`:
    - On success, when `signing_available((int)$detail['kingdom_id'])`, redirect to `UIR . 'Waiver/sign&first=1'` instead of the profile.
    - On render, set `$this->data['waiver_next'] = ['KingdomName' => …]` when the link's park belongs to a kingdom with signing available; otherwise set it to null.
  - In `SelfReg_form.tpl`, add one escaped line under the submit button when `waiver_next` is set: "After you register you'll be asked to sign the {KingdomName} waiver."
- [ ] **Step 6 — `tests/Unit/WaiverRoutesTest.php`:**
  - every `Controller_Waiver` action, and `Controller_QR::waiver`, has 0 required parameters (the `HttpRouteHardeningTest` pattern)
  - the source of `t` and `sign` contains `Referrer-Policy: no-referrer`
  - the source of `webhook` contains `http_response_code(200)`
- [ ] **Step 7 — Manual checks** (local app, test accounts only, a kingdom set to link mode through SQL or P4's panel):
  - profile → `Waiver/sign` → **Open waiver** → attest → the page shows pending
  - `Waiver/t/<garbage>` shows the friendly error
  - SelfReg ends on `Waiver/sign&first=1`
  - `QR/waiver/park/{id}` decodes to `Waiver/start/park/{id}`
  - `curl -X POST '.../index.php?Route=Waiver/webhook/smartwaiver/1/bad'` returns `200 ok`
- [ ] **Step 8 — Commit:** `Enhancement: Digital waivers — signing flow, QR, SelfReg step`.

### Done when

- [ ] `php -l` is clean on every file, and both `WaiverRoutesTest` and `HttpRouteHardeningTest` pass.
- [ ] The JSON returned by `QR/link/{token}` is unchanged.
- [ ] For an unconfigured kingdom, SelfReg still redirects to `Player/profile/{id}`.

---

## Package 4 — Kingdom/park admin: config panel, officer JSON, Expire Waivers tool, park QR

**Goal:**
- Kingdom officers configure the mode, expiry and provider; test the connection; copy and rotate the webhook; verify pending link-mode waivers; and see the roster.
- Kingdom and park officers use the selective **Expire Waivers** tool (spec §14) in place of Reset Waivers.
- Park officers get a printable waiver QR.

**Consumes:**
- `Model_Waiver`: `get_config`, `can_configure`, `save_config`, `test_connection`, `rotate_webhook`, `modes_for_ui`, `preview_link_url`, `pending_for_kingdom`, `roster`, `counts`, `approve`, `reject`
- trusted statics `Waiver::recompute` and `Waiver::expireWaivers` (called from `WaiverBulkExpire`)
- `Authorization` (`Ork3::$Lib->authorization->HasAuthority`)
- the P3 contracts `QR/waiver/kingdom/{kid}` and `QR/waiver/park/{pid}`

**Provides (P5 relies on the `waiver` approve/reject endpoints):**
```
WaiverAjax/kingdom/{kid}/config         GET   → {status:0, config:<getConfig>, modes:<modesForUi>, counts:<counts>}
WaiverAjax/kingdom/{kid}/saveconfig     POST  Mode, ExpireDays ('' = never), WarnDays, ParkMovePolicy, Instructions, Settings[<key>] → {status:0, config, legacyDated:int}
WaiverAjax/kingdom/{kid}/test           POST  (same fields) → {status:0, ok, message, templates:[{Id,Title}], warnings:[...]}
WaiverAjax/kingdom/{kid}/rotatewebhook  POST  → {status:0, webhookUrl}
WaiverAjax/kingdom/{kid}/preview        POST  UrlTemplate → {status:0, url}
WaiverAjax/kingdom/{kid}/pending        GET   → {status:0, rows:[...]}
WaiverAjax/kingdom/{kid}/roster         GET   filter=pending|expiring|expired, park_id → {status:0, rows:[...]}
WaiverAjax/waiver/{waiverId}/approve    POST  → {status:0}
WaiverAjax/waiver/{waiverId}/reject     POST  Reason → {status:0}
KingdomAjax/kingdom/{kid}/expirewaiverspreview  POST  ParkIds[] , SigninBefore, IncludeNeverSignedIn(0|1), SignedBefore, IncludeLegacyUnsigned(0|1)
                                                      → {status:0, count:int, sample:[{MundaneId,Persona,ParkName,LastSignIn:?string,SignedAt:?string,Source}], filters:<normalized>}
KingdomAjax/kingdom/{kid}/expirewaivers         POST  (same) + Notify(0|1) + ExpectedCount → {status:0, count:int, message}
ParkAjax/park/{pid}/expirewaiverspreview        POST  (same, no ParkIds)
ParkAjax/park/{pid}/expirewaivers               POST  (same, no ParkIds)
KingdomAjax resetwaivers / ParkAjax resetwaivers (existing, kept as compatibility) → execute with all parks, no filters, no ExpectedCount check
```
Errors: `{status:5, error:'Not logged in'}`, `{status:3, error}`, `{status:1, error}`. Mutations are POST-only. Domain arrays pass through with their key names unchanged.

### Bulk expire domain (owned by this package)

**`system/lib/ork3/class.WaiverBulkFilter.php` — `final class WaiverBulkFilter` (static, pure, no DB)**
```php
/** $in keys: ParkIds (list<int>, kingdom scope only), SigninBefore ('Y-m-d'|''), IncludeNeverSignedIn (bool, default true),
 *  SignedBefore ('Y-m-d'|''), IncludeLegacyUnsigned (bool, default true), Notify (bool, default false).
 *  $scope 'kingdom'|'park'; $allowedParkIds = the scope's active park ids (park scope: [$parkId]).
 * @return array{Status:0, Filter:array{Scope:string, ScopeId:int, ParkIds:list<int>, SigninBefore:?string, IncludeNeverSignedIn:bool,
 *   SignedBefore:?string, IncludeLegacyUnsigned:bool, Notify:bool}}|array{Status:1, Error:string} */
public static function normalize(array $in, string $scope, int $scopeId, array $allowedParkIds, string $today): array;
/** SELECT m.mundane_id, m.persona, m.park_id, w.waiver_id, w.signed_at, w.source, a.last_date ... (spec §14)
 *  $mode 'count' → SELECT COUNT(*) AS n; 'sample' → ORDER BY m.persona LIMIT 50; 'all' → every row.
 * @return array{Sql:string, Binds:array<string,string>} binds only for dates; park ids and scope id cast to int and inlined */
public static function toSql(array $filter, string $mode): array;
```
`normalize` errors:
- a date that is not `Y-m-d`
- a date after `$today`
- a park id not in `$allowedParkIds`
- an empty park list ("Select at least one park.")
- an unknown scope

Park scope ignores `ParkIds` and uses `[$scopeId]`.

**`system/lib/ork3/class.WaiverBulkExpire.php` — `final class WaiverBulkExpire` (static)**
```php
public static function canRun(int $uid, string $scope, int $scopeId): bool;   // kingdom: AUTH_KINGDOM EDIT; park: AUTH_PARK EDIT; or admin
/** @return array{Status:0, Count:int, Sample:list<array{MundaneId,Persona,ParkName,LastSignIn:?string,SignedAt:?string,Source}>, Filter:array}|array{Status:1|3, Error:string} */
public static function preview(int $uid, string $scope, int $scopeId, array $in): array;
/** $expectedCount null = skip the stale check (legacy resetwaivers path only).
 * @return array{Status:0, Count:int, Message:string}|array{Status:1|3, Error:string} */
public static function execute(int $uid, string $scope, int $scopeId, array $in, ?int $expectedCount): array;
```

**`preview` and `execute`:**
1. Check `canRun`; failing it returns Status 3.
2. Load the scope's active park ids: kingdom → `ork_park WHERE kingdom_id = K AND active = 'Active'`; park → `[P]`.
3. Run `normalize`.
4. **Self-heal:** call `Waiver::recompute` for every in-scope non-Legend player who has `waivered = 1` and no `ork_waiver` row at all (one query to find them).
5. Build the queries with `toSql`.
6. `preview` returns the count and a sample of 50, with park names joined.

**`execute` continues:**
1. Fetch the `all` rows.
2. When the count differs from `$expectedCount`, return Status 1 with "The selection changed — preview again."
3. Call `Waiver::expireWaivers(waiverIds, $uid, 'bulk_expire', Filter.Notify)`.
4. Write one `dangeraudit->audit('WaiverBulkExpire::Execute', ['Scope'=>…, 'ScopeId'=>…, 'Filters'=>Filter, 'Count'=>n, 'MundaneIds'=>[…], 'by_whom_id'=>$uid], 'Kingdom'|'Park', scopeId, ['waiver_ids'=>[…]], ['status'=>'expired', 'reason'=>'bulk_expire'])`.
5. Return `Message`: "Expired N waivers."

**`orkui/model/model.WaiverBulkExpire.php` — `Model_WaiverBulkExpire`:** pass-through `can_run`, `preview`, `execute`.

### Tasks

- [ ] **Step 1 — Failing tests.**
  - **`tests/Unit/WaiverBulkFilterTest.php`:**
    - each `normalize` error case
    - defaults
    - park scope forces `[$scopeId]`
    - `toSql` for every filter combination: no filters; parks only; sign-in with and without never-attended (`OR a.last_date IS NULL` present only when included); signed date with and without legacy (`OR w.signed_at IS NULL`); all combined (AND)
    - binds contain only the date keys
    - ints inlined; an injected string park id cannot appear in the SQL
    - `count`, `sample` and `all` modes
    - `m.is_legend = 0` and `w.status = 'active'` always present
  - **`tests/Integration/WaiverBulkExpireTest.php`** (`WaiverFixture` with `addAttendance`):
    - `testParkSelection`
    - `testSigninBeforeExcludesRecentAttendees`
    - `testNeverSignedInToggle`
    - `testSignedBeforeWithAndWithoutLegacy`
    - `testFiltersCombineWithAnd`
    - `testPreviewCountEqualsExecuteCount`
    - `testStaleExpectedCountRefused`
    - `testLegendsAndPendingUntouched`
    - `testFlagEqualsRecomputeAfterExecute`
    - `testSingleAuditRowListsMundaneIds`
    - `testParkOfficerRefusedAtKingdomScope`
    - `testParkScopeIgnoresParkIds`
    - `testLegacyFlagWithoutRowsSelfHealedAndExpired`
    - `testNotifyToggleControlsNotifiedStage`
    - `testAllParksNoFiltersEqualsFullReset`
- [ ] **Step 2 — Implement** `WaiverBulkFilter`, `WaiverBulkExpire` and the model. Run both test files; they must pass.
- [ ] **Step 3 — `controller.WaiverAjax.php`** with actions `kingdom($p = null)` and `waiver($p = null)`, modelled on `controller.KingdomAjax.php:5-20`. It never echoes secrets (the domain already masks them).
- [ ] **Step 4 — `controller.KingdomAjax.php` and `controller.ParkAjax.php`.**
  - Add `expirewaiverspreview` and `expirewaivers` next to `resetwaivers` (`KingdomAjax:304`, `ParkAjax:243`). Both load `WaiverBulkExpire` and are POST-only.
  - Parse `ParkIds[]` as ints. Pass dates as strings and booleans as `!empty(...)`. Read `ExpectedCount` as an int, which is required for `expirewaivers`.
  - Reroute the existing `resetwaivers` bodies to `execute($uid, scope, id, ['ParkIds' => <all>], null)` with the same JSON reply shape (`{status:0, message}`).
  - Read the uid from `$this->session->user_id`.
- [ ] **Step 5 — Kingdom panel** in `Kingdomnew_index.tpl`.
  - Add a `kn-admin-panel` "Digital Waivers" (`fa-file-signature`) **before** Operations (`:2297`), gated `<?php if (!empty($CanEditKingdom)): ?>`. It contains:
    - a status line
    - mode select
    - expiry radio (`Expires after [n] days` / `Never expires`), warn days, park-move policy, instructions
    - `#kn-waiver-mode-fields` (rendered from the schema)
    - **Test connection** and **Save**
    - the webhook URL with **Copy** and **Rotate** (SmartWaiver)
    - link preview
    - the pending table
    - the roster (filter pills, park select, a link to `Reports/unwaivered/Kingdom&id={kid}`)
    - **Printable kingdom QR** (a modal that fetches `QR/waiver/kingdom/{kid}`)
    - SmartWaiver help: "Paste the webhook URL in SmartWaiver → Settings → Webhooks. Optional: set your template's after-signing redirect to {Waiver/done URL}."
  - In the Operations panel, replace the **Reset Waivers** row (`:2306-2314`) with **Expire Waivers…** (same danger style; keep the id `kn-admin-reset-waivers-btn` so the existing wiring point stays). Its explanation reads "Expire waivers by park, last sign-in date or waiver signed date. You'll see who is affected before anything changes."
  - Add the **Expire Waivers modal** markup:
    - a park checkbox list built from the page's parks data (look at how the parks admin table at `:2271` is populated), with **All** / **None**
    - the two date inputs, each with its include checkbox (defaults ticked)
    - **Notify affected players** (unchecked)
    - **Preview** and a results area (count, sample table, "and N more")
    - **Expire N waivers**, disabled until a preview has run; changing any filter disables it again
  - Add a `<style>` block with dark-mode support. Include `script/waiver-admin.js` after `revised.js` (`:3580`), with a `filemtime` cache-buster.
- [ ] **Step 6 — Park admin** in `Parknew_index.tpl`.
  - Replace the Reset Waivers row (`~:3658`) with **Expire Waivers…**, keeping id `pk-admin-reset-waivers-btn`. Its modal has the date filters, the toggles and Notify, with the park fixed.
  - Add a **Waiver QR** row and modal (copy the "Scan to Sign In" modal markup at `~:2414`). It fetches `QR/waiver/park/{ParkId}` and offers print; when `status != 0` it shows the error text.
  - The template's JS stays inline, or include `waiver-admin.js` (it must detect which page it is on).
- [ ] **Step 7 — `waiver-admin.js`** (an IIFE). It reads the kingdom or park id from the existing page config (`Kingdomnew_index.tpl:1385-1400`; check the Park page's equivalent). Features:
  - **Config panel:**
    - lazy-load `config`; render schema fields (`secret` → password with the mask as placeholder; `bool` → checkbox; `select`; `template_id` options filled by **Test connection**)
    - after a save, show "N existing waivers were dated from today and now expire on {date}." when `legacyDated > 0`
    - `knConfirm` before switching from a provider mode to `none`
    - copy; rotate with confirmation ("The old webhook URL stops working immediately.")
    - approve/reject (the reject reason comes from an inline input, never `prompt()`)
    - roster filters; debounced link preview
  - **Expire Waivers:**
    - **Preview** posts to `…/expirewaiverspreview` and renders the count and sample with `textContent`.
    - **Expire** asks `knConfirm("Expire N waivers? Those players will be asked to sign again. This cannot be undone.")`, then posts `…/expirewaivers` with `ExpectedCount = N`.
    - When the server says the selection changed, show that message and re-enable Preview.
  - Never use native dialogs.
- [ ] **Step 8 — `revised.js`.** Remove the old `confirm`-and-post handlers for `kn-admin-reset-waivers-btn` (`:7126-7140`) and `pk-admin-reset-waivers-btn` (`:15634-15645`); `waiver-admin.js` now binds those buttons to open the modal. Leave a one-line comment pointing to `waiver-admin.js`. Make no other edits.
- [ ] **Step 9 — `tests/Unit/WaiverAjaxRoutesTest.php`:**
  - `Controller_WaiverAjax::kingdom` and `::waiver` have 0 required parameters
  - a source check that every listed action string is handled, and that mutations check `$_SERVER['REQUEST_METHOD'] === 'POST'`
  - the `KingdomAjax` and `ParkAjax` sources contain `expirewaiverspreview` and `expirewaivers`
- [ ] **Step 10 — Manual checks** (local app, test officer accounts only; never use a real SmartWaiver key):
  - link mode with `https://example.org/form?id={mundane_id}`: the preview shows your id
  - a save with 365 days dates the legacy rows (check in SQL)
  - smartwaiver Test connection with a dummy key fails with the friendly message
  - Rotate changes the URL; approve and reject work
  - a park officer cannot see the config panel and gets `status:3` from `saveconfig`
  - **Expire Waivers:**
    - preview with two of three parks
    - preview with a sign-in date
    - expire
    - SQL confirms `bulk_expire` rows and flags 0
    - one audit row
  - the park-scope tool works
  - the park QR modal works
  - dark mode and mobile widths
- [ ] **Step 11 — Commit** as two commits:
  - `Enhancement: Digital waivers — Expire Waivers tool (park, last sign-in, signed-date filters)`
  - `Enhancement: Digital waivers — kingdom admin panel, officer endpoints, park QR`

### Done when

- [ ] `tests/Unit/WaiverBulkFilterTest.php`, `tests/Integration/WaiverBulkExpireTest.php` and `tests/Unit/WaiverAjaxRoutesTest.php` pass.
- [ ] `tests/Integration/KingdomAjaxTest.php` and `tests/Integration/ParkAjaxTest.php` still pass, or fail only as they did at baseline (record the baseline before editing).
- [ ] `php -l` is clean; `node --check` passes on `waiver-admin.js` and `revised.js` (when node is present).
- [ ] `git diff …/revised.js` touches only the two Reset Waivers handlers.
- [ ] No JSON reply contains an API key: after saving a dummy key, the `config` reply shows only `SecretMasks`.

---

## Package 5 — Player profile and legacy flag sync

**Goal:** every legacy `waivered` writer goes through `Waiver`, and the profile shows the waiver alert, badge and card.

**Consumes:**
- trusted statics `Waiver::recompute`, `recordManual`, `revokeAll`, `expireScope`, `onPlayerMoved`, `onPlayersMerged`
- `Model_Waiver`: `status_for`, `notice_for`, `officer_view`, `signing_available`, `ui_route`
- URL contracts: `Waiver/sign` and `QR/waiver/player/{mid}` (P3); `WaiverAjax/waiver/{id}/approve|reject` (P4)

### Tasks

- [ ] **Step 1 — Failing tests in `tests/Integration/WaiverLegacySyncTest.php`** (`WaiverFixture`; the officer's token is the fixture `token`; read each method's authorization and grant the fixture officer what it needs):
  - `testSetWaiverSameValueIsNoOp`
  - `testSetWaiverCheckCreatesManualRow`
  - `testSetWaiverUncheckRevokes`
  - `testSetWaiverUploadAlwaysCreatesUploadRow` (a tiny valid PNG as base64)
  - `testUpdatePlayerRepostOfFlagDoesNotMintWaiver` (two `UpdatePlayer` calls with `Waivered=1` leave one row)
  - `testCreatePlayerWaiveredCreatesManualRow`
  - `testMovePlayerSameKingdomKeepsWithConfigRow`
  - `testMovePlayerSameKingdomClearsWithoutConfigRow`
  - `testMovePlayerCrossKingdomUnwaivers` (the old row stays active, in the old kingdom)
  - `testMovePlayerLegacyFlagWithoutRowsSelfHealsInOldKingdom`
  - `testResetWaiversExpiresRowsAndClearsFlagsExceptLegends` (rows `expired`/`bulk_expire`; the audit has `expired_waiver_ids`)
  - `testMergePlayerRepointsWaivers`
  - `testFlagAlwaysEqualsRecompute`
- [ ] **Step 2 — `class.Player.php`** (private helpers only).
  - **`CreatePlayer`:** after the final `$this->mundane->save()` (`~:2206`), when `$this->mundane->waivered == 1`, call `Waiver::recordManual($mundane_id, $new_mundane_id, $fileStored ? 'upload' : 'officer')`. Track `$fileStored` in the two upload branches.
  - **`set_waiver`:** keep the authorization, the `media_fetch` call and the file writes. Replace the flag decisions with this order:
    1. `$prior = (int)$this->mundane->waivered`.
    2. A file was stored → `recordManual($uid, $mid, 'upload')`.
    3. Otherwise, `Waivered` is truthy and `$prior === 0` → `recordManual(…, 'officer')`. Keep the bad-file notice.
    4. Otherwise, `Waivered` is falsy and `$prior === 1` → `revokeAll($uid, $mid, 'officer')`.
    5. Otherwise, write nothing.
    6. Always end with `$this->mundane->waivered = Waiver::recompute($mid);`. The callers save the yapo object afterwards, and without this the save would overwrite the recomputed flag.
  - **`MovePlayer`:**
    1. Before the park and kingdom are reassigned: `$this->mundane->waivered = Waiver::recompute($mid);`.
    2. Delete the line at `:2942`.
    3. After `save()`: `$this->mundane->waivered = Waiver::onPlayerMoved($mid, $_oldKid, $_oldPid, (int)$park->kingdom_id, (int)$park->park_id, $mundane_id);`, then `save()` again.
  - **`MergePlayer`:** call `Waiver::onPlayersMerged($fromId, $toId)` after the existing re-points.
  - **`ResetWaivers`:** before the bulk UPDATE, call `$ex = Waiver::expireScope($scope_col, $scope_id, $mundane_id, 'bulk_expire');`. Keep the UPDATE, add `'expired_waiver_ids' => $ex['WaiverIds']` to the audit prior state, and leave the messages unchanged.
- [ ] **Step 3 — `controller.Player.php::profile()`.** Once `IsOwnProfile` (`:583`) and `canEditAdmin` (`:744`) are known, and the view is not a Legend view:
  - Load the `Waiver` model.
  - For the own profile or `canEditAdmin`:
    - `$ws = status_for($id, true)`
    - `$this->data['WaiverStatus'] = $ws`
    - `$this->data['Player']['Waivered'] = $ws['Waivered']`
  - For the own profile: `$this->data['WaiverNotice'] = notice_for($ws)`.
  - For `canEditAdmin`: `$this->data['WaiverOfficer'] = officer_view($uid, $id)`.
- [ ] **Step 4 — `Playernew_index.tpl`.**
  - **Alert.** Replace `:238-239`: when `$WaiverNotice` is set, push `['type'=>Level, 'icon'=>Icon, 'msg'=>htmlspecialchars(Message), 'actionLabel'=>ActionLabel, 'actionHref'=>ActionHref]`. When it is not set, fall back to today's line if `empty($Player['Waivered'])`.
  - **Alert render (`:1804`).** When `actionHref` is set, render `<a class="pna-alert-action" href="…">`. The onclick behaviour stays unchanged for other alerts.
  - **Badges (`:1308-1312`).**
    - The Waivered badge gets a `data-tip`: "Valid until {Mon j, Y}" or "Does not expire".
    - "Needs Waiver" becomes "Waiver Expired" (red) when expired, "Waiver Pending" (gray) when pending, and keeps today's wording otherwise.
  - **Waiver card.** On the own profile it sits in the MyAmtgard sidebar; for officers, in the officer details area (look around `:1450-1480` and `:1810+`). It shows:
    - **Status line:** status, signed and expiry dates, and the source: legacy → "On file", manual → "Recorded by an officer", link → "Online form", smartwaiver → "SmartWaiver".
    - **Sign / Renew** (`ui_route('Waiver/sign')`) when `CanSign`.
    - **Printable waiver QR** on the own profile.
    - **For officers:** **Show waiver QR**; **Approve / Reject** for `PendingWaiverId`; **Open in SmartWaiver** (`ConsoleUrl`, `rel=noopener`); and the collapsible history.
  - **QR modal.** Copy the Account Helper modal markup at `~:7853`.
  - **Script.** Include `script/waiver-profile.js` after `revised.js` (`:4859`), and emit `window.PnWaiver = {mid, qrUrl, approveUrl, rejectUrl}`.
- [ ] **Step 5 — `waiver-profile.js`.**
  - The QR fetch renders a data-URI image with its expiry text and a print button.
  - Approve and reject use `pnConfirm` (the reason comes from an inline input), then reload the page.
  - Errors are shown inline.
- [ ] **Step 6 — Run** `WaiverLegacySyncTest`, the P1 integration tests (no reset), `tests/Integration/PlayerMergeReconciliationTest.php`, `tests/Integration/PlayerServiceTest.php` and `tests/Unit/JsonServerExposureTest.php`.
- [ ] **Step 7 — Manual checks** (test accounts):
  - a link-mode kingdom player without a waiver sees a warning with **Sign your waiver** → `Waiver/sign`
  - a waiver expiring in 5 days (set in SQL) shows "expires in 5 days" and **Renew now**
  - an expired waiver shows the danger alert; a pending one shows info
  - in mode `none` the text is exactly "No waiver on file at your park."
  - the officer card, QR and approve all work
  - saving the Update Account modal twice adds no rows
  - dark mode and mobile widths
- [ ] **Step 8 — Commit:** `Enhancement: Digital waivers — profile alerts and card, legacy flag sync`.

### Done when

- [ ] `WaiverLegacySyncTest`, `PlayerMergeReconciliationTest`, `PlayerServiceTest` and `JsonServerExposureTest` pass, and `--testsuite unit` shows no new failures.
- [ ] `grep -n "waivered *=" system/lib/ork3/class.Player.php` lists only:
  - assignments from `Waiver::` results
  - CreatePlayer's request value (followed by `recordManual`)
  - SelfRegister's `= 0`
  - the upload branches, which `recompute` overwrites

  Any other assignment is justified in the commit message.
- [ ] `php -l` is clean, and `node --check waiver-profile.js` passes when node is present.

---

## Concurrency

```
Package 1 (Foundation) ──► merge ──┬─► Package 2 (Providers + cron)
                                   ├─► Package 3 (Signing flow, QR, SelfReg)
                                   ├─► Package 4 (Admin panel, officer JSON, Expire Waivers, park QR)
                                   └─► Package 5 (Profile + legacy sync)
```

Packages 2–5 share no files and talk only through the P1 API and the URL/JSON contracts. Two things only resolve once everything is merged:
- **Providers.** Until P2 merges, `WaiverProviders::get()` returns null and `Ready` is false. Every package must handle this as the "not set up" path.
- **Cross-package links.** Until P3 and P4 merge, P5's buttons and P4's QR buttons return 404. That is acceptable during the build; the Final Integration checks run after every merge.

## Final Integration (after all merges)

- [ ] Run every new test file and `--testsuite unit`; there must be no new failures against the baseline.
- [ ] Run `ork-db-schema /home/user/ORK3 --reset`, then the whole Waiver integration set (a clean-DB proof).
- [ ] **End-to-end with a fake SmartWaiver**, in a throwaway scratchpad script that is not committed:
  1. Set `WaiverProviders::override('smartwaiver', new SmartWaiverProvider(new FakeWaiverTransport(...)))`, loaded with the fixtures.
  2. Call `beginSigning`.
  3. Call `handleWebhook` with the correct token.
  4. Assert the flag is 1, the notification exists, and `noticeFor` returns null.
- [ ] **Release note:**
  - Apply `2026-12-21-digital-waivers.sql`, then `2026-12-21b-digital-waivers-legacy-backfill.sql`.
  - Set `WAIVER_SECRET_KEY` (64 hex) in production `config.php` or the environment.
  - Allow outbound HTTPS to `api.smartwaiver.com`.
  - Install the `bin/waiver-sweep.php` cron (spec §11).
  - Each SmartWaiver kingdom pastes its webhook URL into SmartWaiver.
  - The Reset Waivers button is now **Expire Waivers**; all parks with no filters is the old full reset.
- [ ] Owner questions are listed in the spec's decisions table: D2, D4 (park moves keep the waiver in configured kingdoms, where today every move clears it), D13, D14, D17, D18 (the meaning of "last sign-in"), D19, and D20 (bells suppressed by default).

## API deviations

(Package 1, and Package 4 for `WaiverBulk*`, records any deviation from the signatures above here, before dependants start.)
