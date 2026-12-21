# Digital Waivers, Round 2: Implementation Plan (WaiverForever, persona round-trip, expiry without a job)

> **For agentic workers:** this plan is split into **work packages** for builder agents. **Package A runs first and alone.** Once the orchestrator has committed it, Packages **B, C, D1 and D2 run concurrently**: each owns its own files, no file has two owners, and every package codes against the API frozen in §A.1. (Optional speed-up: B may start as soon as A reports step A-1 done, because B needs only the contract files.) Steps use checkbox (`- [ ]`) syntax.

**Goal:**
- A second provider mode, `waiverforever`, built on `requestWaiver` + `tracking_id` (spec §15).
- The ORK player id round-trips through both providers, and ORK records and shows officers the template, template version, signer name, channel and provider state of each waiver (spec §16).
- Expiry needs no job: `ork_mundane.waiver_expires` plus one predicate that every reader uses; warnings are read-time only, with a fixed 15-day window; no expiry bells; `bin/waiver-sweep.php` is an optional, manually run provider reconcile (spec §17, decisions D29-D30, D36).
- Provider-side revocation and expiry reach ORK (D27).

**Spec:** `docs/superpowers/specs/2026-12-21-digital-waivers-design.md`. Read its "Round 2: current state" block and §15-§17 first; decisions D23-D36 say what is owner-confirmed and what is still a pending default. Round 1 plan: `docs/superpowers/plans/2026-12-21-digital-waivers-plan.md` (its Global Constraints still apply except where this plan overrides them).

## Global constraints (every package)

- **Working tree.** Repo `/home/user/ORK3`, branch `claude/festive-dirac-judpo1`. Several builders share one working tree. Edit **only** the files your package owns (table below). Never run `git checkout`, `reset`, `stash`, `add` or `commit`: the orchestrator commits. Never reset or re-render the DB schema (`ork-db-schema --reset` is forbidden for everyone in round 2); only Package A applies the two new migration files, directly, as written in A-1.
- **Startup.** `startup.php` instantiates every top-level `system/lib/ork3/class.*.php` with no arguments. New interfaces and classes with constructor arguments go in `system/lib/ork3/waiver/`.
- **SQL.** SQL only in `system/lib/ork3/`. Bind with `$DB->name`/`:name`; PDO throws HY093 on an unused bound parameter, so bind only what each statement uses. Today is PHP `date('Y-m-d')` (America/Chicago), never `CURDATE()`/`NOW()` in code or in tests that backdate rows.
- **No new API surface.** Nothing is added to `orkservice/Json/index.php`. In `class.Player.php` add only `private` methods.
- **Secrets.** Never log, audit, echo or return a secret or webhook token. Audit payloads carry `SecretsChanged`/`SecretCaptured` flags only.
- **UI rules.** Dark mode and mobile; `data-tip` tooltips; no native `alert/confirm/prompt` (`knConfirm`/`pnConfirm`); `htmlspecialchars` on all output; no changes in `orkui/template/default/`; no edits to `revised.css` (styles go in the owning template's `<style>` block); every new action is declared `($p = null)`.
- **Network.** Never call an authenticated SmartWaiver or WaiverForever endpoint. All provider code is tested through `tests/Support/FakeWaiverTransport.php` and JSON fixtures copied from the saved docs (`/tmp/claude-0/s/429254677264/scratchpad/sw/docs.txt`, `/tmp/claude-0/s/429254677264/scratchpad/wf/docs.txt`).
- **MariaDB mode.** Before any DB test run: `mariadb -uroot -N -e "SELECT @@GLOBAL.sql_mode"` must print an empty line. If it does not, stop and report (do not change it yourself).
- **Test command.** DB tests share `ork_test`, and `WaiverFixture::cleanup()` deletes all `WVFX` rows, so every phpunit run that touches the DB holds the lock:
  ```
  cd /home/user/ORK3 && flock /tmp/claude-0/s/429254677264/scratchpad/waiver-db.lock \
    env ORK3_TEST_DB_HOST=127.0.0.1 ORK3_TEST_DB_PORT=3306 \
    php -d memory_limit=-1 vendor/bin/phpunit -c phpunit.xml.dist --no-coverage <path>
  ```
  Pure unit tests may run without `flock`. Test files `require_once` `tests/Support/WaiverFixture.php`, `FakeWaiverProvider.php` and `FakeWaiverTransport.php` themselves. Do not use `bin/run-unit-tests.sh` (its drift check fails here already).
- **Suite baseline.** The last full unit run after round 1 was **1672 tests, 4 errors, 27 failures** (pre-existing). Package A re-measures it before starting and reports the numbers; every package finishes with `--testsuite unit` showing no new errors or failures, and none mentioning Waiver, SecretBox, SmartWaiver or WaiverForever.
- **Lint.** `php -l` every PHP file you touch.
- **Final reply** (every builder): files created/edited, tests run with results, deviations from this plan, anything other packages or the orchestrator must know.

## Work packages and file ownership

| Package | Runs | Owns (create or edit; nobody else touches these) |
|---|---|---|
| **A: Foundation** (domain, contract, schema) | first, alone | `db-migrations/2026-12-21c-digital-waivers-round2.sql` (new); `db-migrations/2026-12-21d-digital-waivers-expiry-backfill.sql` (new); `tools/ork-db/manifests/migration-classification.json5`; `system/lib/ork3/class.Waiver.php`; `system/lib/ork3/class.WaiverNotice.php`; `system/lib/ork3/waiver/WaiverProvider.php`; `system/lib/ork3/waiver/SignedWaiver.php`; `system/lib/ork3/waiver/WaiverProviders.php`; `system/lib/ork3/waiver/WaiverProviderExtras.php` (new); `system/lib/ork3/waiver/LinkProvider.php`; `system/lib/ork3/waiver/SmartWaiverProvider.php`; `orkui/model/model.Waiver.php`; `bin/waiver-sweep.php`; `tests/Support/FakeWaiverProvider.php`; `tests/Support/WaiverFixture.php`; `tests/Integration/WaiverIngestTest.php`; `tests/Integration/WaiverRecomputeTest.php`; `tests/Integration/WaiverSweepTest.php` (rewritten as the reconcile test); `tests/Integration/WaiverConfigTest.php`; `tests/Unit/WaiverNoticeTest.php`; `tests/Unit/SmartWaiverProviderTest.php`; `tests/Unit/LinkProviderTest.php`; `tests/Unit/WaiverProvidersRegistryTest.php`; new `tests/Unit/WaiverFlagPredicateTest.php`; new `tests/Integration/WaiverExpiryColumnTest.php`; new `tests/Integration/WaiverRoundTripTest.php`; new `tests/Integration/WaiverProviderStateTest.php`; new `tests/Integration/WaiverWebhookInstallTest.php` |
| **B: WaiverForever adapter** | after A (or after A-1) | `system/lib/ork3/waiver/WaiverForeverClient.php` (new); `system/lib/ork3/waiver/WaiverForeverSignature.php` (new); `system/lib/ork3/waiver/WaiverForeverProvider.php` (new); `tests/fixtures/waiverforever/*.json` (new); new `tests/Unit/WaiverForeverClientTest.php`, `tests/Unit/WaiverForeverProviderTest.php`, `tests/Unit/WaiverForeverSignatureTest.php` |
| **C: Flag readers and legacy writers** | after A | `system/lib/ork3/class.Report.php`; `system/lib/ork3/class.PopulationExplorer.php`; `system/lib/ork3/class.SearchService.php`; `system/lib/ork3/class.Event.php`; `system/lib/ork3/class.Player.php`; `system/lib/ork3/class.WaiverBulkFilter.php`; `system/lib/ork3/class.WaiverBulkExpire.php`; `tests/Unit/PopulationExplorerTest.php`; `tests/Unit/WaiverBulkFilterTest.php`; `tests/Integration/WaiverBulkExpireTest.php`; `tests/Integration/WaiverLegacySyncTest.php`; new `tests/Unit/WaiverRawFlagGuardTest.php`; new `tests/Integration/WaiverExpiredReadersTest.php` |
| **D1: Kingdom admin UI** | after A | `orkui/controller/controller.WaiverAjax.php`; `orkui/template/revised-frontend/_waiver_admin_panel.tpl`; `orkui/template/revised-frontend/script/waiver-admin.js`; `tests/Unit/WaiverAjaxRoutesTest.php` |
| **D2: Player-facing UI and webhook route** | after A | `orkui/controller/controller.Waiver.php`; `orkui/template/revised-frontend/Waiver_sign.tpl`; `orkui/template/revised-frontend/Playernew_index.tpl` (waiver card, waiver badges and the `PnWaiver` JSON block only); `orkui/template/revised-frontend/script/waiver-profile.js`; `tests/Unit/WaiverRoutesTest.php` |

Files read but owned by nobody this round (do not edit): `tests/Support/FakeWaiverTransport.php`, `waiver/SmartWaiverClient.php`, `waiver/CurlWaiverTransport.php`, `waiver/WaiverHttpTransport.php`, `class.SecretBox.php`, `controller.Player.php`, `controller.SelfReg.php`, `controller.QR.php`, `controller.KingdomAjax.php`, `controller.ParkAjax.php`, `model.WaiverBulkExpire.php`, `Kingdomnew_index.tpl`, `_waiver_admin_expire_modal.tpl`, `revised.js`.

**Concurrency:** A → {B, C, D1, D2} in parallel. B's only dependency is A-1 (contract files). C, D1 and D2 depend on A's frozen `Waiver`/`Model_Waiver` methods. D1 and D2 agree only through the JSON contracts in §A.2. No package after A changes schema.

---

## Package A: Foundation (runs first, alone)

### A.1 Frozen API (other packages code against exactly this)

#### Schema (A-1 writes and applies)

`db-migrations/2026-12-21c-digital-waivers-round2.sql` (class `S`, render `full`; MariaDB-idempotent DDL; columns appended so the `ork_mundane` change is an instant ADD COLUMN):

```sql
-- Digital waivers, round 2 (spec §15-§17): stored waiver expiry beside the legacy
-- flag (read through Waiver::activeSql, no job needed), the WaiverForever mode,
-- and what ORK records about each provider waiver (template, version, signer,
-- channel, provider state) plus provider-minted intent references.
ALTER TABLE ork_mundane
  ADD COLUMN IF NOT EXISTS waiver_expires DATE NULL DEFAULT NULL;

ALTER TABLE ork_waiver_config
  MODIFY COLUMN mode ENUM('none','manual','link','smartwaiver','waiverforever') NOT NULL DEFAULT 'none',
  ADD COLUMN IF NOT EXISTS provider_meta_json TEXT NULL;          -- non-secret provider bookkeeping (webhook subscriptions, last delivery)

ALTER TABLE ork_waiver
  MODIFY COLUMN source ENUM('legacy','manual','link','smartwaiver','waiverforever') NOT NULL,
  ADD COLUMN IF NOT EXISTS template_id         VARCHAR(64)  NULL,
  ADD COLUMN IF NOT EXISTS template_version    VARCHAR(64)  NULL,
  ADD COLUMN IF NOT EXISTS signer_name         VARCHAR(100) NULL, -- officers only (D28)
  ADD COLUMN IF NOT EXISTS ingest_via          ENUM('webhook','poll','sweep','sync') NULL,
  ADD COLUMN IF NOT EXISTS provider_status     VARCHAR(16)  NULL, -- accepted|pending|revoked|missing
  ADD COLUMN IF NOT EXISTS provider_checked_at DATETIME     NULL;

ALTER TABLE ork_waiver_intent
  ADD COLUMN IF NOT EXISTS provider_ref VARCHAR(128) NULL,        -- provider-minted key, e.g. WaiverForever tracking_id
  ADD KEY IF NOT EXISTS idx_provider_ref (provider, provider_ref);
```

`db-migrations/2026-12-21d-digital-waivers-expiry-backfill.sql` (class `PB`, render `skip`; re-runnable):

```sql
-- waiver_expires from each waivered player's active row in their current kingdom
-- (NULL when that row never expires). Re-runnable: it recomputes the same value.
UPDATE ork_mundane m
   SET m.waiver_expires = (
         SELECT CASE WHEN SUM(w.expires_on IS NULL) > 0 THEN NULL ELSE MAX(w.expires_on) END
           FROM ork_waiver w
          WHERE w.mundane_id = m.mundane_id AND w.kingdom_id = m.kingdom_id AND w.status = 'active')
 WHERE m.waivered = 1 AND m.is_legend = 0
   AND EXISTS (SELECT 1 FROM ork_waiver w2
                WHERE w2.mundane_id = m.mundane_id AND w2.kingdom_id = m.kingdom_id AND w2.status = 'active');

-- Template id for provider rows recorded before round 2, from their intent.
UPDATE ork_waiver w
  JOIN ork_waiver_intent i ON i.intent_id = w.intent_id
   SET w.template_id = i.template_id
 WHERE w.template_id IS NULL AND i.template_id <> '';
```

Manifest entries (append to `tools/ork-db/manifests/migration-classification.json5`, after the `2026-12-21b` line, comma-correct):

```json5
    "2026-12-21c-digital-waivers-round2.sql": { "class": "S", "render": "full", "notes": "Digital waivers round 2: ork_mundane.waiver_expires; waiverforever in ork_waiver_config.mode and ork_waiver.source; ork_waiver template_id/template_version/signer_name/ingest_via/provider_status/provider_checked_at; ork_waiver_intent.provider_ref + idx_provider_ref; ork_waiver_config.provider_meta_json; ADD/MODIFY IF NOT EXISTS, idempotent" },
    "2026-12-21d-digital-waivers-expiry-backfill.sql": { "class": "PB", "render": "skip", "notes": "Backfill ork_mundane.waiver_expires from active waiver rows and ork_waiver.template_id from intents; re-runnable" }
```

**Deploy order:** run `2026-12-21c` before shipping the code, then `2026-12-21d`. Old code ignores the new nullable columns.

#### Provider contract (`waiver/`)

```php
// waiver/WaiverProvider.php
interface WaiverProvider
{
    public function id(): string;                    // 'link' | 'smartwaiver' | 'waiverforever'
    public function label(): string;
    public function settingsSchema(): array;         // shape unchanged
    public function validateSettings(array $settings, array $secrets): array;
    /** $kingdomConfig: {KingdomId, Mode, ExpireDays, WebhookUrl:?string} (WarnDays removed) */
    public function testConnection(array $settings, array $secrets, array $kingdomConfig): array;
    /** @return array{SendsName:bool, SendsEmail:bool} what beginSigning sends for this signer */
    public function disclosure(array $settings, array $signer): array;
    /** @return array{Url:string, ExpiresAt:?string, ConfirmKind:'provider'|'link', ProviderReference:?string} */
    public function beginSigning(array $settings, array $secrets, array $signer, array $intent): array;
    public function supportsPull(): bool;
    public function fetchWaiver(array $settings, array $secrets, string $providerWaiverId): ?SignedWaiver;   // 404 → null
    public function findByReference(array $settings, array $secrets, string $reference): ?SignedWaiver;    // not signed → null
    /** @return array{Waivers:list<SignedWaiver>, More:bool} */
    public function listSince(array $settings, array $secrets, string $fromDtsIso, int $page): array;
    /**
     * @param array<string,string> $headers request headers, names lowercased
     * @return array{Id:string, Verified:?bool, Waiver:?SignedWaiver}|null null = not for us / ignore
     *   Verified: null = provider has no signature or no secret stored; true/false = checked.
     *   Waiver: the body's own waiver, only when Verified === true.
     */
    public function parseWebhook(string $rawBody, array $post, array $headers, array $secrets): ?array;
    public function consoleUrl(string $providerWaiverId): ?string;
}

// waiver/WaiverProviderExtras.php (new; required by WaiverProviders.php)
interface WaiverWebhookInstaller
{
    /** @return list<string> */
    public function webhookEvents(): array;
    /** @return list<array{Id:string, Event:string, TemplateId:string, TargetUrl:string}> */
    public function listWebhooks(array $settings, array $secrets): array;
    /** @return array{Id:string, Event:string, TemplateId:string, SecretKey:?string} */
    public function subscribeWebhook(array $settings, array $secrets, string $event, string $targetUrl): array;
    public function unsubscribeWebhook(array $settings, array $secrets, string $subscriptionId): void;
}
interface WaiverAnnotator
{
    /** Best effort; true when the provider's copy now carries $marker. Never throws. */
    public function annotateWaiver(array $settings, array $secrets, string $providerWaiverId, string $marker): bool;
}

// waiver/SignedWaiver.php: two properties appended (existing named-argument callers unchanged)
final class SignedWaiver
{
    public const ACCEPTED = 'accepted';
    public const PENDING  = 'pending';
    public const REVOKED  = 'revoked';
    public function __construct(
        public readonly string  $providerWaiverId,
        public readonly string  $templateId,
        public readonly ?string $reference,
        public readonly string  $signedAt,                  // 'Y-m-d H:i:s' America/Chicago, or '' when unknown
        public readonly ?string $providerExpiresOn = null,
        public readonly bool    $providerExpired = false,
        public readonly bool    $verified = true,
        public readonly string  $signerName = '',
        public readonly string  $state = self::ACCEPTED,    // accepted | pending | revoked
        public readonly ?string $templateVersion = null,
    ) {}
}

// waiver/WaiverProviders.php
final class WaiverProviders
{
    public const PULL_MODES     = ['smartwaiver', 'waiverforever'];
    public const PROVIDER_MODES = ['link', 'smartwaiver', 'waiverforever'];
    public static function get(string $mode): ?WaiverProvider;
    // 'waiverforever' requires, each guarded by is_file (so A works before B lands, returning null):
    //   WaiverHttpTransport, CurlWaiverTransport, WaiverProviderExtras, WaiverForeverSignature,
    //   WaiverForeverClient, WaiverForeverProvider  → new WaiverForeverProvider()
    public static function override(string $mode, ?WaiverProvider $p): void;
    public static function reset(): void;
    /** none, manual, link, smartwaiver, waiverforever (label 'WaiverForever') */
    public static function modes(): array;
}
```

`LinkProvider`: `disclosure` = name when the template has `{persona}`, `{given_name}` or `{surname}`, email when `{email}`; `ProviderReference => null`; `parseWebhook` returns null. `SmartWaiverProvider`: `disclosure` = `{SendsName: given && surname, SendsEmail: prefill_email && email !== ''}`; `ProviderReference => null`; `parseWebhook` returns `['Id' => $id, 'Verified' => null, 'Waiver' => null]` (same parsing as today); `map()` sets `state: SignedWaiver::ACCEPTED`, `templateVersion: null`. Neither changes anything else.

#### `Waiver` (class.Waiver.php): new and changed public methods

```php
public const MODES = ['none', 'manual', 'link', 'smartwaiver', 'waiverforever'];
public const INGEST_VIAS = ['webhook', 'poll', 'sweep', 'sync'];      // anything else is stored as 'poll'
public const SYNC_KINGDOM_COOLDOWN = 300;                             // seconds since last_sync_at
public const MSG_SYNC_COOLDOWN = 'This kingdom was synced a few minutes ago. Please try again shortly.';
public const MSG_NOT_PULL = 'This kingdom does not use a waiver provider that ORK can check.';

// ---- Flag predicate (pure). $alias must match /^[A-Za-z_][A-Za-z0-9_]*$/ or be '' (unqualified);
//      otherwise InvalidArgumentException. $today defaults to date('Y-m-d') and must be Y-m-d. ----
public static function activeSql(string $alias = 'm', ?string $today = null): string;
//   "(m.waivered = 1 AND (m.waiver_expires IS NULL OR m.waiver_expires >= '2026-12-21'))"
public static function inactiveSql(string $alias = 'm', ?string $today = null): string;   // "(NOT " . activeSql . ")"
public static function activeExpr(string $alias = 'm', ?string $today = null): string;    // "(CASE WHEN " . activeSql . " THEN 1 ELSE 0 END)"
public static function isActive(mixed $waivered, mixed $waiverExpires, ?string $today = null): bool;
//   (int)$waivered === 1 && ($waiverExpires === null || $waiverExpires === '' || substr((string)$waiverExpires, 0, 10) >= $today)

// ---- Trusted ----
public static function recompute(int $mundaneId): int;                       // also writes waiver_expires (§17.4)
public static function recomputeInto(object $mundane, int $mundaneId): int;  // recompute, then $mundane->waivered = flag; never assigns waiver_expires
public static function expireWaivers(array $waiverIds, int $byUid, string $reason, bool $notify = false): array;
//   unchanged shape; also sets waiver_expires = NULL; $notify sends one 'waiver_expired' bell per player now (D36); never touches notified_stage
public static function ingest(int $ownerKingdomId, SignedWaiver $w, string $via): array;
//   Result ∈ created | duplicate | revoked | expired | pending | unmatched | rejected
public static function handleWebhook(string $mode, int $kingdomId, string $token, string $rawBody, array $post, array $headers = []): array;
//   Result ∈ ignored | duplicate | error | <ingest Result>
public static function reconcileAll(int $now): array;
//   list<array{KingdomId:int, Mode:string, Fetched:int, Created:int, Unmatched:int, Rechecked:int, Revoked:int, Expired:int, Error:?string}>

// ---- Authorized (Status 0 ok, 1 invalid, 3 not authorized) ----
public static function syncPlayer(int $uid, int $mundaneId): array;
//   canVerifyPlayer; {Status, State, ExpiresOn, Ingested:int, Rechecked:int, Changes:list<string>}
public static function syncKingdom(int $uid, int $kingdomId): array;
//   canConfigure; pull mode and Ready else MSG_NOT_PULL; cooldown else MSG_SYNC_COOLDOWN; {Status, Report: one reconcileAll row}
public static function installWebhook(int $uid, int $kingdomId): array;
//   {Status, Subscriptions:list<array{Id:string,Event:string}>, SecretCaptured:bool, Warnings:list<string>}
public static function removeWebhook(int $uid, int $kingdomId): array;      // {Status, Removed:int}

// ---- Removed: sweepExpiry(), and the bell loop. (WaiverNotice::stageFor/bellMessage removed too.) ----
```

Changed return shapes (additive unless stated):

- `getConfig()`: `WarnDays` is always `WaiverNotice::WARN_DAYS` (15). New key `Webhook`:
  `{Subscriptions: list<{Id, Event, TemplateId, Current:bool}>, LastAt:?string, LastSignature:?('verified'|'failed'|'unchecked'), CanInstall:bool, HasSecret:bool, Stale:bool}`.
  `CanInstall` = mode's provider implements `WaiverWebhookInstaller` and the config is Ready. `Stale` = some recorded subscription is not `Current` (target URL or template changed). `HasSecret` = a `webhook_secret` mask exists. `WebhookUrl` is now set for every pull mode.
- `saveConfig()`/`testConnection()`: `WarnDays` input is accepted and ignored; the stored column is never written by saves. The audit drops `WarnDays`.
- `statusFor()`: `WarnDays` is 15; `Waivered` = `isActive(raw flag, waiver_expires)`; new `OpenIntent:bool` (an uncompleted intent for the current kingdom and a pull mode, created in the last 7 days). `CanSign` = mode in `PROVIDER_MODES` and Ready. Never contains `SignerName`.
- `beginSigning()`: `SendsName`/`SendsEmail` from `disclosure()`; a reused intent's `ConfirmKind` follows `supportsPull()` (fixes reuse always saying `provider`).
- `officerView()`: adds for the current waiver `SignerName, TemplateId, TemplateVersion, IngestVia, ProviderStatus, ProviderCheckedAt`, and to each `History` row `ProviderWaiverId, TemplateId, TemplateVersion, SignerName, IngestVia, ProviderStatus, StatusReason`. `ConsoleUrl` for any provider source.
- `checkPending()`: unchanged shape; uses `provider_ref` when the intent has one; ingests with `via='poll'`.

`WaiverNotice` (class.WaiverNotice.php): `public const WARN_DAYS = 15;` `classify()` keeps its signature (callers pass `WaiverNotice::WARN_DAYS`). `stageFor()` and `bellMessage()` are deleted.

#### `Model_Waiver` additions (orkui/model/model.Waiver.php)

```php
public function handle_webhook(string $mode, int $kid, string $token, string $raw, array $post, array $headers = []): array; // → Waiver::handleWebhook
public function sync_player(int $uid, int $mid): array;        // → Waiver::syncPlayer
public function sync_kingdom(int $uid, int $kid): array;       // → Waiver::syncKingdom
public function install_webhook(int $uid, int $kid): array;    // → Waiver::installWebhook
public function remove_webhook(int $uid, int $kid): array;     // → Waiver::removeWebhook
```

### A.2 Cross-package JSON contracts (D1 builds the routes, D2's JS calls one)

All POST, session login required, replies through `Controller_WaiverAjax::reply()` (`{status, error}` on failure):

| Route | Auth | Success body |
|---|---|---|
| `WaiverAjax/kingdom/{kid}/syncnow` | kingdom EDIT | `{status:0, report:{KingdomId,Mode,Fetched,Created,Unmatched,Rechecked,Revoked,Expired,Error}, config}` |
| `WaiverAjax/kingdom/{kid}/installwebhook` | kingdom EDIT | `{status:0, subscriptions:[{Id,Event}], secretCaptured:bool, warnings:[string], config}` |
| `WaiverAjax/kingdom/{kid}/removewebhook` | kingdom EDIT | `{status:0, removed:int, config}` |
| `WaiverAjax/player/{mid}/sync` (new action method `player($p = null)`) | `canVerifyPlayer` | `{status:0, state, expiresOn, ingested, rechecked, changes:[string], officer:<officerView>}` |

`config` is `getConfig()`, which never carries secrets. The existing `Waiver/check` (POST, player) is unchanged and is what the profile's lazy poll calls.

### A.3 Tasks

- [ ] **A-1 Contract and schema.** Baseline: run `--testsuite unit` (no lock needed for pure units, but the suite has DB tests: use the lock) and record the counts. Write the two migration files and manifest entries exactly as above. Apply to `ork_test` **twice each** to prove idempotency: `mariadb -uroot ork_test < db-migrations/2026-12-21c-digital-waivers-round2.sql` (then `...21d...`), and check with `SHOW COLUMNS`. Write `WaiverProvider.php`, `WaiverProviderExtras.php`, `SignedWaiver.php`, `WaiverProviders.php` (with `PULL_MODES`, `PROVIDER_MODES`, the guarded `waiverforever` branch and the fifth mode), and adapt `LinkProvider.php`, `SmartWaiverProvider.php` and `tests/Support/FakeWaiverProvider.php` to the interface. The fake gains: a settable `disclosure` result, `beginSigning` returning a configurable `ProviderReference`, `parseWebhook` returning a configurable `{Id, Verified, Waiver}`, `fetchWaiver` able to throw or return null per id, and a recorded call log; and, in the same file, a second class `FakeWaiverForeverProvider` implementing `WaiverProvider, WaiverWebhookInstaller, WaiverAnnotator` with id `waiverforever` and in-memory subscriptions. *Report "A-1 done" to the orchestrator here (B may start).*
- [ ] **A-2 Predicate and expiry column.** Add `activeSql/inactiveSql/activeExpr/isActive/recomputeInto`. `recompute()` writes `waivered` and `waiver_expires` together (only on change of either; caches busted on change). Choose the expiry from the player's valid active row: `ORDER BY (expires_on IS NULL) DESC, expires_on DESC LIMIT 1`. `expireWaivers()` sets both columns (`0`, `NULL`) and, with `$notify`, adds one `waiver_expired` bell per player: "Your kingdom has expired your waiver. Sign a new one from your profile." linking `Player/profile/{mid}`; it no longer writes `notified_stage`. `saveConfig()` D2 step: select the affected `mundane_id`s first (active, `expires_on IS NULL`, `kingdom_id = :kid`), date their rows, then `UPDATE ork_mundane SET waiver_expires = :until WHERE mundane_id IN (...) AND kingdom_id = :kid AND waivered = 1 AND is_legend = 0` in chunks of 500, inside the same transaction. `statusAt()` reads `waiver_expires`, returns `Waivered = isActive(...)`, and repairs when the raw pair differs from what recompute would write.
- [ ] **A-3 Fixed warning window, no expiry job.** `WaiverNotice::WARN_DAYS = 15`; delete `stageFor`/`bellMessage`; `getConfig`/`statusFor`/`rosterQuery` use the constant. Delete `sweepExpiry()`. Rewrite `bin/waiver-sweep.php`: header says "optional, manually run provider reconciliation (missed webhooks, provider revocations); not scheduled; nothing depends on it; officers have Sync now", remove the cron line, call only `Waiver::reconcileAll(time())`, print one summary line plus one line per kingdom with any change or error.
- [ ] **A-4 De-hardcode the provider.** Replace every `'smartwaiver'` listed in the spec's Round 2 facts with `WaiverProviders::PULL_MODES`/`PROVIDER_MODES` or `supportsPull()`. Generic `Ready` (spec §15.3). `parseInput`: a provider with secret fields needs `SecretBox::isConfigured()`. Private `webhookUrlFor(string $mode, int $kid, int $nonce): string`; `testConnection` passes `WebhookUrl` for the mode under test.
- [ ] **A-5 Signing and matching.** `beginSigning`: after the provider call, validate `ProviderReference` (`/^[A-Za-z0-9_-]{1,128}$/`) and write it with `redirect_url`/`redirect_expires_at` in one UPDATE; if a reference was returned and that UPDATE fails, return `MSG_PROVIDER_DOWN` (an unmatched link must not be handed out). Private `resolveIntent(string $mode, string $reference): ?array` per spec §16.3. `checkPending` uses `provider_ref ?? 'ork_'.$mid.'_'.$nonce` and `via='poll'`.
- [ ] **A-6 Ingest and provider state.** `ingest()`: pull-mode check; existing row → private `applyProviderState(array $row, ?SignedWaiver $w, string $via): string` (spec §16.5 table; returns `revoked|expired|duplicate`); new row: `state=pending` → `pending` (not stored), `state=revoked` → `rejected`/`revoked` (not stored); then template, `resolveIntent`, the shared checks; insert with `template_id`, `template_version`, `signer_name` (`mb_substr` 100, NULL when ''), `ingest_via` (normalised to `INGEST_VIAS`, else `poll`), `provider_status='accepted'`, `provider_checked_at=now`. `signedAt` '' → now. After `created`, if the provider implements `WaiverAnnotator` and `Settings['write_ork_note']` is true, call `annotateWaiver(..., 'ORK player #' . $mid)` inside try/catch (D31).
- [ ] **A-7 Webhook.** `handleWebhook(..., array $headers = [])` per spec §15.5 steps 2-7 for every pull mode. Record `provider_meta_json.webhook = {last_at, last_signature}` (merge into the existing JSON; best effort) whenever `parseWebhook` returns non-null. `Verified === false` → `recordError` + `ignored`, no fetch.
- [ ] **A-8 Reconcile and Sync now.** Extract private `reconcileKingdom(array $cfgRow, int $now): array` from `reconcileAll` (which now loops `mode IN ('smartwaiver','waiverforever')` and uses each row's provider). Replace the `ork_` prefix skip with: skip null references; skip items already stored (they are re-checked below instead); fetch-and-ingest only items whose reference `resolveIntent` finds. Then re-check up to 25 stored `active` rows for that owner kingdom (its own kingdom plus principalities without their own config row), oldest `provider_checked_at` first (NULL first), through `fetchWaiver` + `applyProviderState(..., 'sweep')`. Keep the single 429 sleep-and-retry. `syncKingdom` and `syncPlayer` per §A.1; `syncPlayer` checks open intents from the last 30 days (`via='sync'`) and re-checks the player's active row for the current kingdom.
- [ ] **A-9 Webhook install.** `installWebhook`/`removeWebhook` per spec §15.6, with dangeraudit rows `Waiver::InstallWebhook` / `Waiver::RemoveWebhook` (no secrets, no URL token: audit `TargetUrlHash = substr(sha256(url),0,12)` if anything).
- [ ] **A-10 Officer view.** Extend `officerView` per §A.1.
- [ ] **A-11 Model.** Add the five `Model_Waiver` pass-throughs.
- [ ] **A-12 Tests** (below), `php -l`, suite.

### A.4 Tests

- `tests/Unit/WaiverFlagPredicateTest.php` (new, pure): exact strings of `activeSql('m', '2026-12-21')`, `activeSql('', …)`, `inactiveSql`, `activeExpr`; bad alias and bad date throw; `isActive` for `(1,null)`, `(1,'')`, `('1','2026-12-21')` on the 21st (true), the 22nd (false), `(0,null)`, `(1,'0000-00-00')` (false).
- `tests/Integration/WaiverExpiryColumnTest.php` (new): recompute writes the pair on record (dated and never-expiring kingdoms), on revoke (both cleared), on cross-kingdom move; recompute is a no-op when nothing changed (`modified` unchanged); a dated row past its date with the raw bit still 1 reads as not waivered through `statusFor`, while `recompute` tidies it; `expireWaivers` clears both and `$notify` adds exactly one bell per player; the D2 step sets `waiver_expires` only for the dated players; running both migration files twice leaves the same values (run the PB backfill SQL against fixture rows).
- `tests/Integration/WaiverRoundTripTest.php` (new): with `FakeWaiverForeverProvider` overriding `waiverforever`: `beginSigning` stores `provider_ref`; `checkPending` asks `findByReference` with that ref; ingest by tracking ref creates a row for the right player with `template_id`, `template_version`, `signer_name`, `ingest_via='poll'`; a ref for another kingdom's intent → `rejected/kingdom`; an unknown ref → `unmatched`; SmartWaiver `ork_` refs still work and store `template_id`/`signer_name`; `statusFor` never exposes `SignerName`, `officerView` does; `write_ork_note` on calls `annotateWaiver` once with `ORK player #<mid>`, off never; an annotate failure does not change the result.
- `tests/Integration/WaiverProviderStateTest.php` (new): stored active row + re-fetched `revoked` → `revoked/provider_revoked`, flag 0; SmartWaiver `providerExpired` → `expired/provider_expired`; null (404) → status unchanged, `provider_status='missing'`; earlier `providerExpiresOn` lowers `expires_on` and `waiver_expires`; new `pending` waiver not stored, later `accepted` stored; `syncPlayer` authorization (park officer yes, other player no) and its `Changes`; `syncKingdom` cooldown; `reconcileAll` re-checks at most 25 rows, oldest first, and does not fetch walk-in waivers.
- `tests/Integration/WaiverWebhookInstallTest.php` (new): install subscribes both events once, is idempotent, unsubscribes stale ones after Rotate, captures an identical `secret_key` only into an empty `webhook_secret`, warns on differing keys; remove clears; both audited without secrets; non-EDIT refused; SmartWaiver mode refused.
- Update `WaiverIngestTest` (webhook: `Verified=false` → ignored with no fetch; verified + fetch throws → body ingested; unverified + fetch throws → error; headers passed through; drop `WarnDays` from config input), `WaiverRecomputeTest` (no `notified_stage` assertions; pair assertions), `WaiverConfigTest` (`WarnDays` ignored and always 15; `Webhook` key; WF Ready rules; secrets never echoed), `WaiverSweepTest` (rewrite as reconcile-only tests across both pull modes; assert `Waiver` has no `sweepExpiry` method), `WaiverNoticeTest` (15-day window boundaries 0/1/15/16; stage tests removed), `SmartWaiverProviderTest` (`disclosure`, new `parseWebhook` shape, `state`), `LinkProviderTest` (`disclosure`), `WaiverProvidersRegistryTest` (five modes in order; `waiverforever` is `WaiverForeverProvider` when its files exist, else null).
- `tests/Support/WaiverFixture.php`: `createPlayer(..., ?string $waiverExpires = null)`, `waiverExpires(int $mid): ?string`, cleanup of `provider_meta_json`-bearing config rows stays as is (rows are keyed by fixture kingdoms).

### A.5 Done when

```
cd /home/user/ORK3
for f in system/lib/ork3/class.Waiver.php system/lib/ork3/class.WaiverNotice.php system/lib/ork3/waiver/*.php orkui/model/model.Waiver.php bin/waiver-sweep.php tests/Support/*Waiver*.php; do php -l "$f"; done
mariadb -uroot -N -e "SELECT @@GLOBAL.sql_mode"          # empty
mariadb -uroot -N -e "SHOW COLUMNS FROM ork_test.ork_mundane LIKE 'waiver_expires'"
php -d memory_limit=-1 vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Unit/WaiverFlagPredicateTest.php
flock /tmp/claude-0/s/429254677264/scratchpad/waiver-db.lock env ORK3_TEST_DB_HOST=127.0.0.1 ORK3_TEST_DB_PORT=3306 \
  php -d memory_limit=-1 vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --filter 'Waiver|SmartWaiver|LinkProvider'
flock /tmp/claude-0/s/429254677264/scratchpad/waiver-db.lock env ORK3_TEST_DB_HOST=127.0.0.1 ORK3_TEST_DB_PORT=3306 \
  php -d memory_limit=-1 vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --testsuite unit
grep -n "smartwaiver" system/lib/ork3/class.Waiver.php     # only inside constants/registry lookups, no mode branches
php bin/waiver-sweep.php                                    # runs, prints a summary, exits 0
```

All waiver tests pass except the ones owned by C (`WaiverLegacySyncTest`, `WaiverBulkExpireTest`, `WaiverBulkFilterTest`), which may fail until C lands; list any such failures in the report.

---

## Package B: WaiverForever adapter

Spec §15.1-§15.5. Code only against §A.1. Never call the real API.

### B.1 Signatures

```php
// waiver/WaiverForeverClient.php
class WaiverForeverException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 0, public readonly ?int $retryAfter = null) {}
}
final class WaiverForeverClient
{
    public const DEFAULT_BASE_URL = 'https://api.waiverforever.com';
    public const LOCAL_LIMIT = 270;   // per LOCAL_WINDOW seconds per key (docs: 300/min, WF L164)
    public const LOCAL_WINDOW = 60;
    public const ID_PATTERN = '/^[A-Za-z0-9]{1,64}$/';
    public const SUBSCRIPTION_ID_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';
    public const TRACKING_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/';
    public function __construct(string $apiKey, WaiverHttpTransport $t, string $baseUrl = self::DEFAULT_BASE_URL); // InvalidArgumentException on a bad base URL
    public static function isAllowedBaseUrl(string $url): bool;   // https, host waiverforever.com or *.waiverforever.com, no userinfo/port/path/query/fragment
    public static function isWaiverForeverUrl(string $url): bool; // https on waiverforever.com or a subdomain (any path) — signing-link guard
    public function userInfo(): array;                            // data
    public function templates(): array;                           // data (list)
    public function requestWaiver(string $templateId, int $ttl): array;   // data{tracking_id, request_waiver_url, ttl, ...}
    public function waiver(string $waiverId): array;              // Waiver object (data, or bare object with 'id')
    public function waiverByTracking(string $trackingId): ?array; // null on 404, result:false, or no 'id'
    public function search(array $body): array;                   // data{waivers, per_page, page, total}
    public function webhooks(): array;                            // data (list)
    public function subscribe(string $event, string $targetUrl, string $templateId): array; // data
    public function unsubscribe(string $subscriptionId): void;
    public function setNote(string $waiverId, string $note): void;
}

// waiver/WaiverForeverSignature.php (pure, static)
final class WaiverForeverSignature
{
    public const HEADER = 'x-waiverforever-signature';
    public const TOLERANCE = 600;
    /** @return array{T:int, Signature:string}|null */
    public static function parseHeader(string $header): ?array;
    public static function expected(int $t, string $rawBody, string $secret): string;   // hash('sha256', "$t,$rawBody,$secret")
    /** @return 'verified'|'failed' */
    public static function check(array $headers, string $rawBody, string $secret, int $now): string;
}

// waiver/WaiverForeverProvider.php
final class WaiverForeverProvider implements WaiverProvider, WaiverWebhookInstaller, WaiverAnnotator
{
    public const REQUEST_TTL = 86400;
    public const PAGE_SIZE = 100;
    public function __construct(?WaiverHttpTransport $transport = null);   // defaults to CurlWaiverTransport
}
```

### B.2 Tasks

- [ ] Fixtures in `tests/fixtures/waiverforever/`, copied from the docs with the line range in a `_source` key or a sibling `README` line: `userinfo.json` (WF L341-349), `templates.json` (WF L855-870, add a second disabled template), `request_waiver.json` (WF L992-1001, with `request_waiver_url` set to `https://app.waiverforever.com/pending/<tracking_id>` and a note that the URL shape comes from WF L4446), `waiver.json` (bare object, WF L1942-2097), `waiver_enveloped.json` (the same wrapped in `{result,msg,data}`), `waiver_pending.json`, `waiver_revoked.json`, `search_page1.json` (WF L2852-2895 with 2 waivers, `per_page: 100`, `total: 150`), `webhooks.json` (WF L498-506), `subscribe.json` (WF L647-656) and `subscribe_with_secret.json` (adds `secret_key`), `event_pdf_generated.json` (WF L5053-5210).
- [ ] `WaiverForeverClient`: headers (`X-API-Key`, `Accept`, `Content-Type` on POST), URLs exactly as spec §Round 2 facts, envelope handling, 403/404/429 (`Retry-After` → `retryAfter`)/5xx/transport errors/invalid JSON → exception without the key; local window; id validation before building any path.
- [ ] `WaiverForeverSignature` per spec §15.5.
- [ ] `WaiverForeverProvider`: every method in spec §15.4, the mapping, settings schema §15.2 (labels and help text in plain English; `webhook_secret` help: "Optional. Copy the app secret from WaiverForever → Webhooks. When set, ORK ignores webhook calls whose signature does not match."), `validateSettings` (key required, template pattern, base URL guard), `testConnection` warnings, `disclosure` → both false.

### B.3 Tests

- `WaiverForeverClientTest`: request lines and headers per method; envelope vs bare; `waiverByTracking` null cases; errors and messages free of the key; base-URL and id guards; local limit.
- `WaiverForeverSignatureTest`: a vector built with `expected()` verifies; altered body, wrong secret, missing header, malformed header, header with spaces and reversed order (verifies), `t` 601 s old or ahead (fails), uppercase hex (decide: lowercase only; document).
- `WaiverForeverProviderTest`: schema keys; validate; `testConnection` (ok, missing template, disabled template warning, no webhook warning, no-secret warning); `beginSigning` (URL guard rejects a non-WaiverForever host, returns `ProviderReference`, `ExpiresAt`); mapping (unix → Chicago, `received_at` fallback, name from `value` and from first/last, state mapping, `templateVersion`, '' tracking → null); `listSince` paging (`More` true on page 1 of 150 at 100, false on page 2); `parseWebhook` (accepted types, `waiver_checkin` ignored, bad `content_type`, no secret → `Verified=null`, good signature → `Verified=true` with `Waiver`, bad → `Verified=false` and no `Waiver`); install methods; `annotateWaiver` (skips when marker present, appends otherwise, false on error); registry returns this class for `waiverforever`.

### B.4 Done when

```
cd /home/user/ORK3
for f in system/lib/ork3/waiver/WaiverForever*.php; do php -l "$f"; done
php -d memory_limit=-1 vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --filter 'WaiverForever|WaiverProvidersRegistry'
grep -rn "api.waiverforever.com" tests/ | grep -v fixtures/   # only base-URL assertions, no live calls
```

---

## Package C: Flag readers and legacy writers

Spec §17.3-§17.5. Uses `Waiver::activeSql/inactiveSql/activeExpr/isActive/recomputeInto/statusFor` from §A.1.

### C.1 Tasks

- [ ] Change every reader in spec §17.3, keeping each output key and alias (`AS waivered`) so templates and `$r->waivered` keep working. In `GetPlayerRoster` check whether `$select_list` is reused (GROUP BY, column parsing) before inserting the expression. `SearchService:450` becomes `$opt[] = Waiver::activeSql('m');`, and its select list uses `Waiver::activeExpr('m') . ' AS waivered'`. `PopulationExplorer` `waivered is yes/no` → `activeSql`/`inactiveSql`; column → `activeExpr`.
- [ ] `class.Player.php`: `GetPlayer` `'Waivered' => Waiver::isActive($this->mundane->waivered, $this->mundane->waiver_expires) ? '1' : '0'`; `set_waiver` `$prior = Waiver::statusFor($_mid)['State'] === 'active' ? 1 : 0;` and end with `Waiver::recomputeInto($this->mundane, $_mid);`; `MovePlayer` line 2950 → `Waiver::recomputeInto(...)` (the `onPlayerMoved` assignment stays); `ResetWaivers` UPDATE → `SET waivered = 0, waiver_expires = NULL`. Never assign `waiver_expires` through yapo (it would be dropped when null; spec Round 2 facts).
- [ ] `WaiverBulkFilter::normalize` keeps `Today` in the returned filter; `toSql` always adds `AND (w.expires_on IS NULL OR w.expires_on >= :today)` to the candidate join and binds `:today`. `WaiverBulkExpire`: no logic change expected (its self-heal raw read is allow-listed); the Notify option now means "send the bell now" (D36) — no code change here, the behaviour is in `Waiver::expireWaivers`.
- [ ] `tests/Unit/WaiverRawFlagGuardTest.php` per spec §17.5: `token_get_all` over the five trees; skip `T_COMMENT`/`T_DOC_COMMENT`; match tokens with `/(?<![A-Za-z0-9_-])waivered(?![A-Za-z0-9_])/`; allow-list `[relative path, needle, reason]`; fail listing `file:line: source` for each unlisted hit; fail for each allow-list entry that matches nothing. `class.Waiver.php` exempt. Build the list after your edits; every entry needs a reason from: write, variable/parameter, key/case label/registration, aliased read of `activeExpr`, deliberate raw read (only `WaiverBulkExpire` self-heal and `ResetWaivers` audit capture).

### C.2 Tests

- `WaiverExpiredReadersTest` (new, integration): fixture kingdom/park with three players: valid (raw 1, expires tomorrow), lapsed (raw 1, expires yesterday), none (raw 0). Assert through each public reader: `Report::GetPlayerRoster` Waivered/UnWaivered filters and output column; `GetActivePlayers` filters (insert attendance through `WaiverFixture::addAttendance`); `GetVotingEligible` treats the lapsed player as not waivered (set up whatever VotingRules the method needs, or assert on the `Waivered` output key); `SearchService::Player` with `$waivered = 1`; `PopulationExplorer` criterion SQL executed against the fixture; `Event::GetRsvpList` `Waivered` (insert an RSVP row); `Player::GetPlayer` returns `'0'` for the lapsed player. Where a reader needs heavy setup, assert on the generated SQL containing `Waiver::activeSql('m')` instead, and say so in the report.
- `PopulationExplorerTest`: replace literal `m.waivered = 1` expectations with `Waiver::activeSql('m')`-built strings.
- `WaiverBulkFilterTest`: SQL shape now includes the date predicate and `:today` bind.
- `WaiverBulkExpireTest`: a lapsed active row is not a candidate; notify → one `waiver_expired` notification row per player (replace the `notified_stage` assertions at lines 245-246); no notify → none; both columns cleared.
- `WaiverLegacySyncTest`: the yapo hazard cases: (1) lapsed player, officer posts Waivered=1 via `UpdatePlayer` → new manual row, flag 1, `waiver_expires` = today + 365; (2) in a never-expire kingdom a dated player re-recorded → DB `waiver_expires` NULL after the yapo save; (3) officer posts 0 for a lapsed player → no row is relabelled `revoked`; (4) `MovePlayer` keep/clear/cross-kingdom leaves the DB pair equal to what `recompute` would write; (5) `ResetWaivers` clears both; (6) a later unrelated `UpdatePlayer` save does not touch `waiver_expires`.

### C.3 Done when

```
cd /home/user/ORK3
for f in system/lib/ork3/class.{Report,PopulationExplorer,SearchService,Event,Player,WaiverBulkFilter,WaiverBulkExpire}.php; do php -l "$f"; done
php -d memory_limit=-1 vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Unit/WaiverRawFlagGuardTest.php tests/Unit/PopulationExplorerTest.php tests/Unit/WaiverBulkFilterTest.php
flock /tmp/claude-0/s/429254677264/scratchpad/waiver-db.lock env ORK3_TEST_DB_HOST=127.0.0.1 ORK3_TEST_DB_PORT=3306 \
  php -d memory_limit=-1 vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --filter 'WaiverExpiredReaders|WaiverLegacySync|WaiverBulkExpire|JsonServerExposure'
flock /tmp/claude-0/s/429254677264/scratchpad/waiver-db.lock env ORK3_TEST_DB_HOST=127.0.0.1 ORK3_TEST_DB_PORT=3306 \
  php -d memory_limit=-1 vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --testsuite unit
```

---

## Package D1: Kingdom admin UI

Uses `getConfig()` (`Webhook` key, `WarnDays` fixed), the §A.2 routes it implements, and `Model_Waiver` from §A.1.

### D1.1 Tasks

- [ ] `controller.WaiverAjax.php`: actions `syncnow`, `installwebhook`, `removewebhook` in `kingdom()` (each `postOnly()` first, same style as `rotatewebhook`), and a new `public function player($p = null)` handling `player/{mid}/sync` (login check, `valid_id`, `postOnly`, `sync_player`, reply per §A.2 with `officer` from `officer_view`). Drop `WarnDays` from `configInput()`.
- [ ] `_waiver_admin_panel.tpl`: remove the warn-days field (replace with a one-line note "Players are warned 15 days before their waiver expires."); add, inside the webhook row, a **Webhook status** line (last delivery time and signature result), **Install webhook** / **Remove webhook** buttons (shown when `Webhook.CanInstall`), a stale-subscription warning, and a **Sync now** button with last sync time (shown for pull modes). Help text per mode: SmartWaiver keeps "Paste the webhook URL in SmartWaiver → Settings → Webhooks"; WaiverForever: "Install webhook subscribes ORK to new waivers for this template, or add the URL yourself in WaiverForever. Add the app secret so ORK can check each delivery."
- [ ] `waiver-admin.js`: replace every `'smartwaiver'` mode check with a pull-mode check (`['smartwaiver','waiverforever']`, or a `PullModes` list if the page provides one); stop sending `WarnDays`; wire the new buttons with `knConfirm` for install/remove ("ORK will create webhook subscriptions in your WaiverForever account.") and show `warnings`/`secretCaptured`; render `report` from Sync now as text ("Fetched N, recorded N new, re-checked N, revoked N, expired N."); show a warning when `Webhook.HasSecret` is false for WaiverForever. All server strings via `textContent`.

### D1.2 Tests

`WaiverAjaxRoutesTest`: new actions handled and POST-only; `player` takes no required parameters; `configInput` no longer lists `WarnDays`; the config reply still never reads secrets; JS contains no literal `=== 'smartwaiver'` mode branch (grep).

### D1.3 Done when

```
cd /home/user/ORK3
php -l orkui/controller/controller.WaiverAjax.php && php -l orkui/template/revised-frontend/_waiver_admin_panel.tpl
node --check orkui/template/revised-frontend/script/waiver-admin.js
php -d memory_limit=-1 vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Unit/WaiverAjaxRoutesTest.php
grep -n "warn-days\|WarnDays" orkui/template/revised-frontend/_waiver_admin_panel.tpl orkui/template/revised-frontend/script/waiver-admin.js   # none
```

---

## Package D2: Player-facing UI and webhook route

### D2.1 Tasks

- [ ] `controller.Waiver.php::webhook`: read up to 1 048 576 bytes; build `$headers` from `$_SERVER` (`HTTP_*` → lowercased, dash-separated names; also `CONTENT_TYPE`); call `handle_webhook($mode, $kid, $token, $raw, $post, $headers)`. Still always `200 ok`.
- [ ] `Waiver_sign.tpl`: the privacy line follows `SendsName`/`SendsEmail`: name (and email) sent → today's sentence; nothing sent → "Your kingdom's waiver opens on {ProviderLabel}. Type your own name on the form; ORK sends only a one-time link." 
- [ ] `Playernew_index.tpl` (waiver card closure at `:132-180`, badges at `:1368-1375`, `PnWaiver` block at `:4928-4933` only): `srcMap` gains `waiverforever => 'WaiverForever'`; officer card shows Signed by (`SignerName`), Template (id and version), Received via (`IngestVia` in words: webhook → "Provider notification", poll → "Player check", sweep → "Reconciliation", sync → "Officer sync"), Provider status (`missing` → "Not found at the provider at last check", with `ProviderCheckedAt`), and in each history row the provider id, signer and status reason; a **Sync now** button for officers when the mode is a pull mode. Badges: active with expiry within `WaiverNotice::WARN_DAYS` → yellow "Waiver expires {Mon j}" (instead of the blue Waivered badge); expired → red "Waiver Expired"; none → "Needs Waiver" (unchanged). `PnWaiver` gains `syncUrl` (`UIR . 'WaiverAjax/player/{mid}/sync'`, officers only), `checkUrl` (`UIR . 'Waiver/check'`, own profile only) and `openIntent` (`WaiverStatus.OpenIntent`, own profile only).
- [ ] `waiver-profile.js`: Sync now (POST, disable while running, show `changes` as text, then reload the page); on the player's own profile with `openIntent` true and state not `active`, POST `checkUrl` once after load, and reload when `ingested > 0`. No polling loop here.

### D2.2 Tests

`WaiverRoutesTest`: `webhook` passes headers (source contains `handle_webhook(` with six arguments) and the body limit is `1048576`; every action still takes no required parameters. Template sanity by grep: no `SignerName` outside the `$asOfficer` branch of the card.

### D2.3 Done when

```
cd /home/user/ORK3
php -l orkui/controller/controller.Waiver.php && php -l orkui/template/revised-frontend/Waiver_sign.tpl && php -l orkui/template/revised-frontend/Playernew_index.tpl
node --check orkui/template/revised-frontend/script/waiver-profile.js
php -d memory_limit=-1 vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Unit/WaiverRoutesTest.php
```

---

## Final integration (orchestrator, after all packages)

- [ ] `php -l` on every changed PHP file; `node --check` on both JS files.
- [ ] With the lock: `--filter 'Waiver|SmartWaiver|LinkProvider|PopulationExplorer|JsonServerExposure'`, then `--testsuite unit`; compare with A's baseline.
- [ ] `WaiverRawFlagGuardTest` passes on the merged tree (a reader added by another package would show up here).
- [ ] `grep -rn "sweepExpiry\|stageFor\|bellMessage\|notified_stage" system orkui bin` → only the migration-era column name in SQL that still exists in the table definition, if anywhere; no reads or writes.
- [ ] Manual (browser): WaiverForever admin panel (fields, Test connection against the fake is not possible in the browser; check that the panel renders, saves with a dummy key when `WAIVER_SECRET_KEY` is set, and that Install webhook shows a friendly provider error); profile officer card shows the new fields for a fixture waiver; the 15-day badge and MyAmtgard alert; a lapsed fixture player disappears from `Reports/waivered`.
- [ ] Before the first real WaiverForever kingdom goes live: one real delivery checked against `WaiverForeverSignature` (D25), one real `requestWaiver` URL host checked, one real unsigned `waiver/tracking/{id}` response checked, and the SmartWaiver `createdOn` zone checked (D35).

## Risks and open items

- **WaiverForever docs gaps** (each handled defensively, each needs one real account to confirm): the signature recipe (plain SHA-256, sample has undefined variables); whether `secret_key` is returned on subscribe and whether it is per subscription; the `GET waiver/{id}` envelope (examples bare, schema enveloped); what an unsigned tracking id returns; the `request_waiver_url` host; the maximum `per_page`; whether `start_timestamp` filters on `signed_at` or `received_at`; whether `new_waiver_accepted` fires for auto-accepted waivers.
- **404 never revokes** (D27): a deleted provider waiver stays valid in ORK until an officer acts; officers see "Not found at the provider".
- **Report caches** can show a lapsed waiver as valid for up to 30 minutes after midnight.
- **Direct database readers** outside the codebase see the raw bit (D34).
- **GetPlayer's `Waivered`** keeps its string type, but its meaning changes for lapsed waivers (now `'0'`); API clients that read it get the corrected value.
- **Webhook body cap** raised to 1 MiB; WaiverForever payloads carry every filled field.
