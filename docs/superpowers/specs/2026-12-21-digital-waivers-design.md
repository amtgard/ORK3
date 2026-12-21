# Digital Waivers: Provider Integrations, Expiry and MyAmtgard Alerts (Design Spec)

**Date:** 2026-12-21
**Status:** Design ready for implementation plan; the decisions table holds product defaults the owner has not confirmed yet
**Branch:** `claude/festive-dirac-judpo1`
**Plan:** `docs/superpowers/plans/2026-12-21-digital-waivers-plan.md`
**Scope:**
1. Each kingdom picks one **waiver mode**: `none` (today's behaviour), `manual` (officer checkbox or upload, now with an expiry date), `link` (any online form or hosted PDF, with optional per-player URL placeholders), or a named **provider mode**. The first provider is `smartwaiver` (SmartWaiver API v4). Every kingdom using a provider mode supplies its own API key, template and URL settings to the same adapter.
2. A player can sign from their **profile**, from the step after **self-registration** (SelfReg), and from **QR codes**: a static park or kingdom QR, and a per-player QR whose URL carries a signed player token.
3. Waivers have an **expiry date**. Kingdoms set auto-expiry after X days (default 365) or "never expires".
4. A missing, expiring, expired or pending waiver shows an **alert on MyAmtgard** (the player's own profile dashboard). The sweep also sends **bell notifications** when a waiver is nearing expiry or has expired.
5. Waivers are stored in a new `ork_waiver` table. The legacy flag `ork_mundane.waivered` is kept in sync from that table by one function, so every report that reads the flag keeps working unchanged.
6. **Expire Waivers tool.** The all-or-nothing **Reset Waivers** button becomes a selective tool (§14). Officers filter by a checkbox list of parks, by the player's last sign-in date and by the waiver's signed date, see a server-side preview, then confirm. The old full reset is still reachable: all parks, no date filters.

Ideation input: `/tmp/claude-0/s/429254677264/scratchpad/waiver-ideation.md`. SmartWaiver claims cite line numbers in the saved v4 docs, `/tmp/claude-0/s/429254677264/scratchpad/sw/docs.txt` (written "SW L*n*").

## Problem

Today ORK records a waiver as one bit, `ork_mundane.waivered`, optionally with an image or PDF uploaded by an officer. Nothing records when the waiver was signed or when it lapses. A player cannot sign a waiver themselves. Kingdoms that already collect waivers in SmartWaiver, Google Forms, JotForm or a fillable PDF re-key the result into ORK by hand, or never do. The MyAmtgard dashboard shows one static line, "No waiver on file at your park.", and says nothing about expiry.

## Decisions (defaults, pending owner confirmation)

| # | Question | Default adopted | Configurable per kingdom? |
|---|---|---|---|
| D1 | Who owns the waiver configuration? | **Kingdom only**, with no park override in v1. A principality with no config row of its own uses its parent kingdom's config (`OwnerKingdomId`). | — |
| D2 | What happens to existing `waivered=1` players when a kingdom turns expiry on? | The migration gives each of them a **`legacy` waiver row** with no dates. When a kingdom first saves a mode other than `none` with expiry enabled, every active row of that kingdom that has no expiry date is **dated from today**: `signed_at` keeps its value (NULL for legacy rows), and `expires_on = today + expire_days`. A kingdom-level choice between keep, grace and expire-now is deferred. | Deferred |
| D3 | Does a link-mode submission count as waivered? | **No.** Link mode never records a waiver (see D21); the `pending` status is no longer written. | — |
| D4 | Does a waiver follow a transfer? | **Kingdom transfer: no.** The row stays as history; recompute only counts rows for the player's current kingdom, so the player becomes unwaivered. **Park move inside a kingdom (revised 2026-12-21, owner):** the default is now **keep**. The waiver is cleared only when the kingdom has a config row with `park_move_policy='clear'` (admin checkbox "Require a new waiver when a player changes parks within the kingdom", unchecked by default). A kingdom with no config row keeps the waiver. Originally a missing row cleared it, matching how `MovePlayer` behaved: `MovePlayer` writes `waivered = $request['Waivered']`, and no caller sends that key (`class.Player.php:2942`; callers at `controller.KingdomAjax.php:393`, `controller.ParkAjax.php:269`, `controller.PlayerAjax.php:551`, `controller.Admin.php:1462,1537`). | Yes: `park_move_policy` |
| D5 | Minors and guardians | **One waiver per player, no minor handling (owner, 2026-12-21).** The ORK does not know who minors are. Kingdoms put minor details inside the same waiver an adult signs, so one waiver ID comes back from the provider. `is_minor`/`guardian_name` columns stay but are always written as 0/NULL. A SmartWaiver `minorExpired` flag never expires the waiver; only the provider's expiration and the ORK expiry policy apply. Prefill sends `anyoneElseHidden=false` so a parent can add children to the same waiver; it still links only to the initiating ORK player. | — |
| D6 | Does a missing waiver block anything? | **Alert only.** Attendance and sign-in are unchanged. | — |
| D7 | Can the per-player QR be used without an ORK login? | **Yes.** It carries a short-lived HMAC token: 24 h when an officer generates it, 30 days for the player's own printable copy. | — |
| D8 | There is no SmartWaiver test account | The SmartWaiver client takes an injected HTTP transport. It is covered by unit tests whose fixture JSON is copied from the docs examples. The build never calls an authenticated SmartWaiver endpoint. | — |
| D9 | autoTag fallback | **Out of v1.** Only Prefill with `externalId` is built. | — |
| D10 | Webhook trust | The webhook body is an **untrusted hint**. ORK re-fetches the waiver with the kingdom's own key. ORK **never** calls `PUT v4/webhooks/configure`; the admin panel shows the URL to paste instead. | — |
| D11 | Expiry arithmetic | `expires_on = signed date (America/Chicago) + expire_days`, or the provider's `expirationDate` when that is earlier. `expire_days` NULL means never. Defaults are `expire_days=365` and `warn_days=30`. A change to `expire_days` applies only to new signings (there is no "recalculate existing" in v1). | Yes: `expire_days`, `warn_days` |
| D12 | Other channels | No email reminders, no site-wide banner (the dues banner in `system/lib/system/class.Controller.php:230` is not extended), no officer "pending" digest. | — |
| D13 | Confirming link-mode waivers | **Removed (see D21).** There is no attest, `self_attest`, `confirm` setting or officer approval queue. Link mode only sends the player to the kingdom's URL. | — |
| D14 | SmartWaiver email verification | `accept_unverified_email` defaults on: a waiver whose `verified=false` is still accepted. | Yes |
| D15 | Legends (In Memoriam) | Excluded from the sweep and from notifications. Their flag is left as it is. `Notification::Add` already refuses Legends (`class.Notification.php:22-27`). | — |
| D16 | Mode `none` and `manual` | Rows are still written (legacy, officer checkbox, upload). In mode `none` they carry no expiry, and the MyAmtgard text keeps today's copy. In mode `manual` they expire per the config. | — |
| D17 | Email in SmartWaiver prefill | Off by default (`prefill_email=false`). Legal first and last name are sent when known; the interstitial says so. | Yes |
| D18 | Expire Waivers: what does "last player sign-in date" mean? | The player's most recent `ork_attendance.date` (any park, kingdom or event), compared **strictly before** the chosen date. Players with no attendance at all match only when **Include players who never signed in** is ticked (default ticked). | Per run (form fields) |
| D19 | Expire Waivers: what does "waiver signed date" mean? | `ork_waiver.signed_at` of the player's active waiver in their current kingdom, compared strictly before the chosen date. Legacy waivers (`signed_at` NULL) match only when **Include legacy waivers with no signed date** is ticked (default ticked). | Per run |
| D20 | Expire Waivers: result and notifications | Matching active rows become `expired` with `status_reason='bulk_expire'`; legacy pending rows are left alone. Their bell notifications are suppressed (`notified_stage=3`) unless **Notify affected players** is ticked (default off). The MyAmtgard alert shows "Your waiver has expired." either way. The SOAP/JSON `Player.ResetWaivers` keeps its signature, does the same thing for its whole scope, and also uses `bulk_expire`. | Per run |
| D21 | Which waivers count? | **Only waivers digitally verified by a 3P integration count; link mode never records a waiver (owner, 2026-12-21).** Clicking out to a Google Form, JotForm or PDF does not put a waiver on file, and there is no pending record, self-attest or approval queue for link submissions. Officer-recorded manual waivers (manual mode, officer upload, legacy) are unchanged. | — |
| D22 | One waiver per player | See D5 (owner, 2026-12-21). | — |

## Current-State Constraints (verified)

- **Startup instantiates every top-level lib file.** `startup.php:77-106` `require_once`s every `*.php` in `system/lib/ork3/`, then runs `new $class_name()` for each `class.X.php`. That has two consequences. First, interfaces, abstract classes and classes whose constructors take arguments **must not** live at the top level of `system/lib/ork3/`. They go in a new subdirectory, `system/lib/ork3/waiver/`, which the scan skips (no extension), and are `require_once`d from `class.Waiver.php`. Second, `class.Waiver.php`, `class.SecretBox.php` and `class.WaiverNotice.php` must have no-argument constructors (all-static classes are fine; `DuesNotice` is the precedent).
- **The legacy flag and its writers** (all in `system/lib/ork3/class.Player.php`):
  - `CreatePlayer` sets `waivered` from the request at `:2117` and on upload at `:2145-2177`. There is a pre-existing typo, `saivered`, at `:2168`.
  - `SelfRegister` sets `waivered = 0` at `:2434`.
  - `MovePlayer` (`:2869`) sets `waivered = $request['Waivered'] ? 1 : 0` at `:2942`, so every move clears it today.
  - `UpdatePlayer` (`:3129`) calls `set_waiver` whenever `Waivered` is non-null (`:3333-3335`).
  - `set_waiver` (`:3550-3617`) sets `$this->mundane->waivered`. It does not save; callers save the yapo object afterwards (`SetWaiver` `:3702-3726` saves at `:3717`).
  - `ResetWaivers` (`:3818-3871`) runs a bulk `UPDATE ... SET waivered = 0`, excludes `is_legend`, and writes a dangeraudit row.
  - `MergePlayer` (`:2654`) moves child tables to the surviving player and deletes the other mundane row. It never reads `waivered`.
- **Readers of the flag** (left unchanged): `class.Report.php` (`:2158, 2617-2620, 2798, 3067, 3447-3449, 5300`), `class.PopulationExplorer.php:968`, `class.SearchService.php:368`, `class.Event.php:478-500`, `class.VotingRules.php`, and the `Reports/waivered|unwaivered` links (`Kingdomnew_index.tpl:845-849`). `GetPlayer` returns `Waivered`, `Waiver` (a public URL `HTTP_WAIVERS/%06d.ext`) and `WaiverExt` (`class.Player.php:1100-1102`).
- **The officer account modal re-posts the flag on every save.** `Playernew_index.tpl:3233-3239` shows the radio, and `:3417` holds a hidden copy. `revised.js:2040-2090` posts every input to `Admin/player/{id}/update`, which maps the value to `Waivered` (`controller.Admin.php:1124`). `set_waiver` must therefore treat "same value as the current flag" as a no-op, or each save would mint a waiver.
- **MyAmtgard alerts** are built in `Playernew_index.tpl:229-254` (`$_maAlerts`) and rendered at `:1800-1807`. The render supports only `actionLabel` plus `actionOnclick` (with `href="#"`). The waiver line is `:238-239`. The profile badges are at `:1308-1312`. The dues notice precedent is `DuesNotice::classify` at `:169-170`; it is a pure helper (`system/lib/ork3/class.DuesNotice.php`) with `tests/Unit/DuesNoticeTest.php`.
- **Profile data** comes from `controller.Player.php::profile` (`:292`). `IsOwnProfile` is set at `:583` and `canEditAdmin` (AUTH_PARK EDIT on the player's park, or higher) at `:744`.
- **Bell notifications:** `Notification::Add($mundaneId, $type, $message, $link = null)` (`class.Notification.php:22`). `type` is `varchar(40)` and `message` is `varchar(400)`. Links are absolute (`UIR . ...`, `:157`). `UIR` is undefined in CLI runs, so a cron script builds links from `HTTP_UI_REMOTE . 'index.php?Route='`.
- **Kingdom admin UI:** the admin modal's panels are `kn-admin-panel` blocks. The Operations panel holding Reset Waivers is at `Kingdomnew_index.tpl:2297-2316` and is gated `$CanManageKingdom` (AUTH_CREATE). `CanEditKingdom` (AUTH_KINGDOM EDIT) is set in `controller.Kingdom.php:387-388`. The Reset Waivers JS is at `revised.js:7126-7140` (kingdom) and `revised.js:15634-15645` (park). `revised.js` is loaded at `Kingdomnew_index.tpl:3580`.
- **KingdomAjax** is one `action` switch (`controller.KingdomAjax.php:5-...`, `resetwaivers` at `:304`). Waiver endpoints go in a **new** `controller.WaiverAjax.php` so this hot file is not edited.
- **SelfReg** (`controller.SelfReg.php:11-130`) validates the token, calls `self_register`, logs the player in and redirects to `Player/profile/{id}` (`:107`). Given and surname are optional (`:59-60`).
- **QR:** `controller.QR.php` renders a URL with phpqrcode to a temporary PNG and returns `{status:0,data:base64}` after clearing output buffers (`:31-52`).
- **Public token pages:** `controller.Recovery.php:23-36` moves a URL token into the session and redirects to the bare route before rendering, with `Cache-Control: no-store` and `Referrer-Policy: no-referrer`. The per-player waiver QR does the same.
- **Routing:** `index.php?Route=Ctl/method/a/b` calls `$C->method('a/b')`. A method with required parameters reached with fewer segments redirects home (`orkui/index.php:80-110`), so every new action declares `$p = null`.
- **Secrets pattern:** `SURVEY_EDIT_SECRET` is defined as `''` in `config.dist.php:127-134`, as `getenv(...) ?: 'dev-only-…'` in `config.dev.php:193` and as a fixed value in `config.test.php:136`, and is read through a private getter with an environment fallback (`class.SurveyResponse.php:704-711`). PHP 8.3 has `sodium`, `curl` and `hash_hkdf` available.
- **Audit redaction:** `DangerAudit::scrub` redacts keys `apikey`, `secret`, `token`, etc. (`class.DangerAudit.php:19-24`). Audit payloads use `ApiKey`, never a raw webhook token.
- **The JSON gateway** lists services explicitly (`orkservice/Json/index.php:19-44`). `Waiver` is **not** added.
- **Migrations:** `db-migrations/YYYY-MM-DD-name.sql`, each classified in `tools/ork-db/manifests/migration-classification.json5`: `S` with `render: full` for DDL, `PB` with `render: skip` for production backfills. `ork-db-schema <repo> --reset` rebuilds `ork_test` from the render and also applies unclassified migrations. The local `ork_test` has **no seed data** (0 kingdoms, parks and mundanes), so integration tests must insert their own kingdom, park and players. `sql_mode` is `''`.
- **The test harness:** `bin/run-unit-tests.sh` runs `drift-check --strict` first, and in this environment that already FAILS (missing extracted catalogs, one unclassified migration). Use `php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage <path>` with `ORK3_TEST_DB_HOST=127.0.0.1 ORK3_TEST_DB_PORT=3306`.
- **Cron precedent:** `bin/survey-credit-sweep.php` (CLI-only guard, `HTTP_HOST` shim, cron line in the header).
- **Pre-existing problems noticed, out of scope:**
  - `PlayerAjax` `create` sends `WaiverExt` while `CreatePlayer` tests `WaiverMimeType`, so uploads from the Add Player modals are silently dropped (`controller.PlayerAjax.php:167-173` vs `class.Player.php:2145`).
  - Uploaded waivers are public, sequential URLs (`class.Player.php:1101`).
- **SmartWaiver v4 facts relied on:**
  - Base URL `https://api.smartwaiver.com`.
  - Auth `Authorization: Bearer <key>`, or the legacy `sw-api-key` header (SW L193, L201).
  - 100 requests/minute per account, fixed window; 429 with `Retry-After` (SW L171-173).
  - `POST v4/templates/{templateId}/prefill` (SW L3395) takes:
    - `expiration`, 300–2592000 seconds (SW L3424)
    - `lockdownPrefill`, standard fields only and never the DOB (SW L3434)
    - `adult`, `anyoneElseHidden`, `participants[]{firstName,lastName,…}`, `email`
    - `externalId`: alphanumerics and underscores only, at most 128 characters (SW L3698)

    It returns `prefill.uuid` and `prefill.url` (SW L3722-3742). Prefill has **no return-redirect parameter**; that exists only on dynamic templates (SW L1358-1392).
  - `GET v4/waivers` (SW L6025) filters on `templateId`, `prefillId` and `externalId` (SW L6084). It also takes `fromDts`, which "must not be within the current hour" (SW L6090); `limit` 1-300 (SW L6048); and `offset`, which counts in pages. List items carry `externalId` (SW L6267); the example JSON omits it.
  - `GET v4/waivers/{waiverId}?pdf=false` (SW L6488, L6518) returns `createdOn` (example `"2017-01-24 13:12:29"`, no zone given), `expirationDate` (empty unless the account sets days-to-expiration, SW L6578), `expired`, `verified`, `externalId` (SW L6628), `participants[]{isMinor, minorExpired}` (SW L6787) and `guardian{firstName,lastName,…}`.
  - `GET v4/templates` (SW L4959, `published` filter at L4988) returns `templates[]{templateId,title,webUrl,…}`.
  - `GET v4/settings` (SW L5667) returns `rollingExpiration` (`never|#D|#M`, SW L5723).
  - The webhook event is `new-waiver` with `unique_id` (queue example, SW L7835). **The docs saved here do not describe the direct POST encoding or any signature** (the support article is network-blocked), so the endpoint accepts `unique_id` either form-encoded or as JSON, and verifies nothing about the body.

## Design

### 1. Data model

Two migration files:

**`db-migrations/2026-12-21-digital-waivers.sql`** (class `S`, render `full`, idempotent DDL):

```sql
-- Digital waivers: per-kingdom provider configuration, one row per signing
-- event (history kept), and the short-lived sign intents that tie a provider
-- waiver back to an ORK player. ork_mundane.waivered stays the flag every
-- report reads; Waiver::recompute() is its only writer.
CREATE TABLE IF NOT EXISTS ork_waiver_config (
    kingdom_id        INT NOT NULL,
    mode              ENUM('none','manual','link','smartwaiver') NOT NULL DEFAULT 'none',
    expire_days       SMALLINT UNSIGNED NULL DEFAULT 365,      -- NULL = never expires
    warn_days         SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    park_move_policy  ENUM('keep','clear') NOT NULL DEFAULT 'keep',
    instructions      VARCHAR(1000) NOT NULL DEFAULT '',
    settings_json     TEXT NULL,                               -- non-secret per-mode settings
    secrets_enc       TEXT NULL,                               -- SecretBox blob of the secret settings
    webhook_nonce     INT UNSIGNED NOT NULL DEFAULT 1,         -- bump to rotate the webhook URL
    legacy_dated_at   DATETIME NULL,                           -- when undated rows were dated from today (D2)
    last_sync_at      DATETIME NULL,
    last_error        VARCHAR(255) NULL,
    last_error_at     DATETIME NULL,
    updated_by        INT NOT NULL DEFAULT 0,
    created_at        DATETIME NOT NULL,
    updated_at        DATETIME NOT NULL,
    PRIMARY KEY (kingdom_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ork_waiver (
    waiver_id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    mundane_id          INT NOT NULL,
    kingdom_id          INT NOT NULL,                          -- the player's kingdom when recorded
    park_id             INT NOT NULL DEFAULT 0,
    source              ENUM('legacy','manual','link','smartwaiver') NOT NULL,
    status              ENUM('pending','active','superseded','expired','revoked','rejected') NOT NULL,
    confirm_method      ENUM('legacy','officer','upload','self_attest','provider') NOT NULL,
    provider_waiver_id  VARCHAR(64) NULL,
    reference           VARCHAR(128) NULL,                     -- e.g. SmartWaiver externalId ork_{mid}_{nonce}
    intent_id           INT UNSIGNED NULL,
    signed_at           DATETIME NULL,                         -- NULL for legacy rows
    expires_on          DATE NULL,                             -- NULL = never
    is_minor            TINYINT(1) NOT NULL DEFAULT 0,
    guardian_name       VARCHAR(100) NULL,
    verified_by         INT NULL,
    verified_at         DATETIME NULL,
    status_reason       VARCHAR(40) NULL,                      -- revoke/reject reason: officer|reset|park_move|minor_expired|...
    notified_stage      TINYINT UNSIGNED NOT NULL DEFAULT 0,   -- WaiverNotice::stageFor() last notified
    created_by          INT NOT NULL DEFAULT 0,                -- 0 = system/provider/token
    created_at          DATETIME NOT NULL,
    updated_at          DATETIME NOT NULL,
    PRIMARY KEY (waiver_id),
    UNIQUE KEY uq_provider_waiver (source, provider_waiver_id),
    KEY idx_player (mundane_id, kingdom_id, status, expires_on),
    KEY idx_kingdom_status (kingdom_id, status, expires_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ork_waiver_intent (
    intent_id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nonce                CHAR(16) NOT NULL,                    -- bin2hex(random_bytes(8))
    mundane_id           INT NOT NULL,
    kingdom_id           INT NOT NULL,
    park_id              INT NOT NULL DEFAULT 0,
    provider             VARCHAR(20) NOT NULL,
    template_id          VARCHAR(64) NOT NULL DEFAULT '',
    redirect_url         VARCHAR(512) NULL,
    redirect_expires_at  DATETIME NULL,
    via                  ENUM('profile','selfreg','qr_player','qr_static') NOT NULL DEFAULT 'profile',
    completed_waiver_id  INT UNSIGNED NULL,
    created_at           DATETIME NOT NULL,
    PRIMARY KEY (intent_id),
    UNIQUE KEY uq_nonce (nonce),
    KEY idx_player_open (mundane_id, kingdom_id, completed_waiver_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

**`db-migrations/2026-12-21b-digital-waivers-legacy-backfill.sql`** (class `PB`, render `skip`, re-runnable):

```sql
-- One undated 'legacy' waiver row per player who is waivered today and has no
-- waiver row yet. Re-runnable: NOT EXISTS skips anyone already backfilled.
INSERT INTO ork_waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method,
                        signed_at, expires_on, created_by, created_at, updated_at)
SELECT m.mundane_id, m.kingdom_id, m.park_id, 'legacy', 'active', 'legacy', NULL, NULL, 0, NOW(), NOW()
  FROM ork_mundane m
 WHERE m.waivered = 1
   AND NOT EXISTS (SELECT 1 FROM ork_waiver w WHERE w.mundane_id = m.mundane_id);
```

**Invariants** (enforced in `Waiver`, covered by tests):
- At most one `active` row per `(mundane_id, kingdom_id)`. Creating an active row turns any other `active` or `pending` row for that pair into `superseded`, in the same transaction.
- `waivered = 1` exactly when the player has an `active` row for their **current** `kingdom_id` and that row's `expires_on` is NULL or on/after today (PHP `date('Y-m-d')`, never `CURDATE()`).
- **Self-heal:** if `recompute` finds `waivered = 1` and the player has **no** waiver row in any kingdom, it inserts a `legacy` row for the current kingdom before computing. This catches old code paths and the gap between the migration and the deploy.

### 2. Secrets (`class.SecretBox.php`)

- `WAIVER_SECRET_KEY` holds 64 hex characters (32 bytes). It is defined in:
  - `config.dist.php` as `''`, with a comment and the generation command `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`
  - `config.dev.php` as `getenv('WAIVER_SECRET_KEY') ?: '<fixed 64-hex dev value>'`
  - `config.test.php` as a fixed 64-hex test value

  The getter falls back to `getenv('WAIVER_SECRET_KEY')` when the constant is empty, the same pattern as `SURVEY_EDIT_SECRET`.
- Keys are derived with `hash_hkdf('sha256', hex2bin(master), 32, $context)`. The contexts are:
  - `'ork-waiver-secrets'`: encryption
  - `'ork-waiver-sign-token'`: player QR tokens
  - `'ork-waiver-webhook'`: webhook URL tokens
- Encryption uses `sodium_crypto_secretbox` with a random 24-byte nonce, stored as `base64(nonce || ciphertext)`. The additional context, `"kingdom:{id}"`, is mixed into the key (`hash_hkdf(..., 'ork-waiver-secrets:kingdom:'.$id)`), so a blob copied to another kingdom's row will not decrypt.
- With an empty or malformed key, `SecretBox::isConfigured()` is false. The `smartwaiver` mode cannot then be saved ("The ORK administrator must set WAIVER_SECRET_KEY"), and per-player tokens and webhook URLs are unavailable. Link mode, manual mode and static QRs still work.
- Secrets are write-only. The admin JSON returns only `SecretMasks` (`'••••' . last 4`). Secrets are never written to `logtrace`, audit rows or `ork_configuration`. Audit payloads carry `SecretsChanged: ['api_key']`.

### 3. Provider abstraction

All files sit in `system/lib/ork3/waiver/` (not scanned by startup), loaded by `class.Waiver.php`.

```php
interface WaiverProvider
{
    public function id(): string;        // 'link' | 'smartwaiver'
    public function label(): string;     // 'Online form or PDF link' | 'SmartWaiver'
    /** @return list<array{Key:string,Label:string,Type:'text'|'url'|'secret'|'bool'|'select'|'textarea',
     *                     Required:bool,Default:mixed,Help:string,Options?:list<array{Value:string,Label:string}>}> */
    public function settingsSchema(): array;
    /** @return list<string> human-readable errors, empty when valid */
    public function validateSettings(array $settings, array $secrets): array;
    /** @return array{Ok:bool,Message:string,Templates:list<array{Id:string,Title:string}>,Warnings:list<string>} */
    public function testConnection(array $settings, array $secrets, array $kingdomConfig): array;
    /** @param array{MundaneId:int,KingdomId:int,ParkId:int,Persona:string,GivenName:string,Surname:string,
     *               Email:string,KingdomName:string,ParkName:string} $signer
     *  @param array{IntentId:int,Nonce:string,Reference:string,ReturnUrl:string} $intent
     *  @return array{Url:string,ExpiresAt:?string,ConfirmKind:'provider'|'link'} */
    public function beginSigning(array $settings, array $secrets, array $signer, array $intent): array;
    public function supportsPull(): bool;   // false for link
    public function fetchWaiver(array $settings, array $secrets, string $providerWaiverId): ?SignedWaiver;
    public function findByReference(array $settings, array $secrets, string $reference): ?SignedWaiver;
    /** @return array{Waivers:list<SignedWaiver>,More:bool} */
    public function listSince(array $settings, array $secrets, string $fromDtsIso, int $page): array;
    /** @return string|null the provider waiver id the webhook names, or null to ignore */
    public function parseWebhook(string $rawBody, array $post): ?string;
    /** Officer deep link to the signed document, or null. */
    public function consoleUrl(string $providerWaiverId): ?string;
}
```

`SignedWaiver` (`waiver/SignedWaiver.php`) is a `final` class of public readonly properties: `providerWaiverId`, `templateId`, `reference` (?string), `signedAt` (`Y-m-d H:i:s`, America/Chicago), `providerExpiresOn` (?`Y-m-d`), `providerExpired` (bool), `verified` (bool), `signerName`. It is built through a named-argument constructor.

`WaiverProviders` (`waiver/WaiverProviders.php`) is the registry:
- `get(string $mode): ?WaiverProvider` lazily `require_once`s `LinkProvider.php` or `SmartWaiverProvider.php` + `SmartWaiverClient.php` + `CurlWaiverTransport.php`, and returns null if a file is missing.
- `override(string $mode, ?WaiverProvider $p)` is for tests.
- `modes(): list<array{Id,Label}>` returns `none`, `manual`, `link` and `smartwaiver`.

Adding WaiverForever, WaiverSign or the JotForm API later means one class plus a registry line.

### 4. SmartWaiver adapter

**Files:**
- `waiver/WaiverHttpTransport.php`: interface `request(string $method, string $url, array $headers, ?string $body): array{Status:int,Headers:array<string,string>,Body:string,Error:?string}`. Header names are lowercased.
- `waiver/CurlWaiverTransport.php`: curl with a 5 s connect and 10 s total timeout. It honours the proxy and CA environment curl already uses.
- `waiver/SmartWaiverClient.php`: `__construct(string $apiKey, WaiverHttpTransport $t, string $baseUrl = 'https://api.smartwaiver.com')`, with methods `templates()`, `settings()`, `prefill(string $templateId, array $body)`, `waivers(array $query)` and `waiver(string $id)`. On a non-2xx response, unparseable JSON or a transport error it throws `SmartWaiverException` (`httpStatus`, `type`, `retryAfter`, defined in the same file). It sends `Authorization: Bearer <key>`, `Accept: application/json` and `Content-Type: application/json`.
- `waiver/SmartWaiverProvider.php`: implements `WaiverProvider`. Its constructor is `__construct(?WaiverHttpTransport $t = null)`, defaulting to `CurlWaiverTransport`.

**Settings schema:**

| Key | Type | Required | Default | Notes |
|---|---|---|---|---|
| `api_key` | secret | yes | — | Stored only in `secrets_enc` |
| `template_id` | select or text | yes | — | Options filled by Test connection; must be in `[A-Za-z0-9]{1,64}` |
| `api_base_url` | url | no | `https://api.smartwaiver.com` | Must be `https://` and its host must be `smartwaiver.com` or end in `.smartwaiver.com` (SSRF guard) |
| `lock_prefill` | bool | no | true | |
| `accept_unverified_email` | bool | no | true | D14 |
| `prefill_email` | bool | no | false | D17 |

**Test connection.**
1. `GET v4/templates?published=true` → `Templates`.
2. If `template_id` is set and missing from the list → `Ok=false`, "Template not found in this SmartWaiver account".
3. `GET v4/settings`: when `rollingExpiration` is not `never` and differs from ORK's `expire_days` (`#D` compared with days, `#M` × 30), add a warning. Failure of this call is a warning only.

**Begin signing.** `POST v4/templates/{template_id}/prefill` with:
```json
{ "expiration": 86400, "lockdownPrefill": <lock_prefill && given && surname>, "anyoneElseHidden": true,
  "participants": [{"firstName": "<given>", "lastName": "<surname>"}],   // omitted when either is empty
  "email": "<email>",                                                    // only when prefill_email
  "externalId": "ork_<mundaneId>_<nonce>" }
```
It returns `Url = prefill.url` and `ExpiresAt = now + 86400 s`. The URL must be `https` on a `smartwaiver.com` host, otherwise the call is an error (open-redirect guard). `adult` is not sent: SmartWaiver's own age question routes the signer (D5).

**Mapping a waiver** (`waiver(id)`'s `waiver` object → `SignedWaiver`):
- `providerWaiverId` ← `waiverId`; `templateId` ← `templateId`
- `reference` ← `externalId` (null or '' → null)
- `signedAt` ← `createdOn`, **assumed UTC** (the docs give no zone; responses' `ts` are `+00:00`), converted to America/Chicago
- `providerExpiresOn` ← date part of `expirationDate` ('' → null); `providerExpired` ← `expired`; `verified` ← `verified`
- Minor fields (`isMinor`, `minorExpired`, `guardian`) are ignored (D5).
- `signerName` ← `firstName . ' ' . lastName`

**Find by reference.** `GET v4/waivers?externalId=<ref>&limit=5`. Take the item with the newest `createdOn` and return `fetchWaiver(item.waiverId)`, because list items lack the participants and guardian.

**List since.** `GET v4/waivers?templateId=<t>&fromDts=<iso>&limit=300&offset=<page>`. `More` is true when 300 items came back. The caller passes a `fromDts` at least one hour before now (SW L6090).

**Parse webhook.** Take `unique_id` from `$post` or from the decoded JSON body. If an `event` is present it must be `new-waiver`. The id must match `/^[A-Za-z0-9]{1,64}$/`; otherwise return null.

**Console URL.** `https://app.smartwaiver.com/console?id=<id>` (SW L179). It needs a SmartWaiver login, and only officers are shown it.

**Rate limits.**
- A live intent's prefill URL is reused while it has more than 10 minutes left.
- A new intent is refused when the player created one in the last 60 s ("Please wait a minute and try again.").
- On a 429 the error and `Retry-After` are recorded in `last_error`. The sweep sleeps `Retry-After` seconds (capped at 60) once, then stops that kingdom for the run.

### 5. Link and manual modes

**`link`** (`waiver/LinkProvider.php`):
- **Settings:** `url_template` (url, required, `https://` or `http://`, at most 1000 characters). There is no confirm setting (D21); signing only redirects to the URL, and the sign page says the form is completed outside the ORK and does not by itself put a waiver on file.
- **Placeholders:** each is opt-in, URL-encoded and replaced only where it appears.

  | Placeholder | Value |
  |---|---|
  | `{mundane_id}` | the player's ORK id |
  | `{persona}`, `{given_name}`, `{surname}`, `{email}` | from the mundane record |
  | `{kingdom_id}`, `{kingdom_name}` | the player's kingdom |
  | `{park_id}`, `{park_name}` | the player's park |
  | `{ork_ref}` | `ork_{mid}_{nonce}` |
  | `{return_url}` | ORK's `Waiver/done` URL |

  This covers a Google Forms prefill (`…/viewform?usp=pp_url&entry.123={persona}&entry.456={mundane_id}`), JotForm (`?orkId={mundane_id}`) and a plain hosted PDF (no placeholders).
- **Validation and preview:** `validateSettings` rejects unknown `{…}` tokens. The admin panel shows a preview rendered with the officer's own record.
- **Interface methods:** `beginSigning` returns `ConfirmKind='link'`; `supportsPull()` is false; fetch, find and list return null or empty; `parseWebhook` returns null.

**`manual`.** There is no provider object. `Waiver/sign` shows the kingdom's `instructions` and "Your officers record waivers in person." Officer checkbox and upload rows expire per the config (D16).

**`none`.** The same page with today's wording. Rows carry no expiry.

### 6. Domain: `class.Waiver.php` (all static; `global $DB`; acting user id passed in)

The precise public API is in the plan, under Package 1. Behaviour:

- **Config.**
  - `getConfig($kid)` resolves the owner (D1) and returns public fields plus `SecretMasks`.
  - `saveConfig($uid, $kid, $in)` requires `HasAuthority($uid, AUTH_KINGDOM, $kid, AUTH_EDIT)` (or ORK admin). It validates the mode, `expire_days` (1–3650 or null), `warn_days` (0–365) and the provider settings, and encrypts the secret settings. A blank secret keeps the stored one.
  - It audits through `dangeraudit->audit('Waiver::SaveConfig', {KingdomId, Mode, ExpireDays, WarnDays, ParkMovePolicy, SecretsChanged}, 'Kingdom', $kid, prior, post)`.
  - When the saved mode is not `none`, `expire_days` is not null and `legacy_dated_at` is NULL, it dates the kingdom's undated active rows (D2) and sets `legacy_dated_at`. The count is returned as `LegacyDated`.
- **Recompute** (`recompute($mid): int`). It runs the self-heal, computes the flag per the invariant, and writes `ork_mundane.waivered` (and `modified`) only on change. On a change it busts `Ork3::$Lib->player->bustRosterCachesForPlayer($mid)` and `bustPlayerProfileCaches($mid)`. It returns the flag.
- **Status** (`statusFor($mid, $repair=false)`). It looks only at rows for the player's current kingdom:
  - `active`: an active row with `expires_on` NULL or on/after today
  - else `pending`: a pending row exists
  - else `expired`: the newest non-pending row is `active`/`expired` and past its date, or is `expired`
  - else `none`

  With `$repair=true` it also calls `recompute` when the flag disagrees (profile views use this, so the officer radio never shows a stale value).
- **Writes:**
  - `recordManual` (officer checkbox or upload): source `manual`, status `active`, `signed_at=now`, `expires_on` per the config (NULL in mode `none`). Requires park EDIT on the player's park.
  - `revokeAll` (officer unchecks): active and pending → `revoked`, with `status_reason`.
  - `expireScope` (the `Player.ResetWaivers` API) and `expireWaivers($ids, …)` (the primitive behind the Expire Waivers tool, §14): active → `expired`, reason `bulk_expire`, bells suppressed unless notify, set-based flag clear.
  - `onPlayerMoved`: cross-kingdom → nothing to do but recompute; same kingdom → `clear` revokes with reason `park_move` (no config row means `clear`), `keep` → nothing to do.
  - `onPlayersMerged`: re-point `ork_waiver` and `ork_waiver_intent` rows, keep one active row per kingdom (the newest `expires_on` wins; the others become `superseded`), then recompute.

  Every write ends with `recompute`.
- **Signing:**
  - `beginSigning($mid, $via)`: resolve the config. For `none` or `manual` return `Kind='info'`. For `link` or `smartwaiver`: check that secrets are configured when needed, reuse or open an intent, call the provider, store `redirect_url`/`redirect_expires_at` and return `Kind='redirect'` with `Url` and `ConfirmKind`. A provider exception becomes `Status=1` with the friendly message "We couldn't reach the waiver provider — please try again in a minute." and sets `last_error`.
  - `checkPending($mid)`: for each open intent of the last 7 days, `findByReference` → `ingest`.
  - (`attest`, `approve`, `reject` and `pendingForKingdom` were removed under D21.)
  - `approve($uid, $waiverId)` and `reject($uid, $waiverId, $reason)` require kingdom EDIT, or park EDIT on the player's current park.
- **Ingest** (`ingest($ownerKid, SignedWaiver $w, $via)`). Idempotent on `uq_provider_waiver`. It accepts only when all of these hold:
  1. `templateId` equals the kingdom's `template_id`.
  2. `reference` parses as `ork_(\d+)_([0-9a-f]{16})`, an intent with that nonce exists for that mundane, and that intent's kingdom resolves to `$ownerKid`.
  3. `verified` is true, or `accept_unverified_email` is on.

  A waiver with no reference, or an unknown one, returns `unmatched` and is **not stored** (manual attach comes later). On success:
  - status `active`, or `expired` when `providerExpired` only
  - `expires_on = min(signed date + expire_days, providerExpiresOn)`
  - mark the intent completed, supersede older rows, recompute
  - `Notification::Add($mid, 'waiver_received', 'Your waiver was received. It is valid until {Mon j, Y}.' | '… It does not expire.', profile link)`
- **Webhook** (`handleWebhook($mode, $kid, $token, $raw, $post)`). The token must equal `substr(hash_hmac('sha256', "webhook:{$mode}:{$kid}:{$nonce}", deriveKey('ork-waiver-webhook')), 0, 40)`, compared with `hash_equals`. Any mismatch, a mode mismatch or a disabled provider returns `ignored`. Otherwise: `parseWebhook` → skip when the row already exists (`duplicate`) → `fetchWaiver` with the owner kingdom's key → `ingest`. The controller always answers HTTP 200 `ok`.
- **Tokens** (per-player QR):
  - **Format:** `{mid}.{kid}.{exp}.{sig}`, where `sig = substr(hash_hmac('sha256', "waiver-sign:{mid}:{kid}:{exp}", deriveKey('ork-waiver-sign-token')), 0, 32)`.
  - **Issuing:** `issueSignToken($uid, $mid, $ttl)` allows the player themselves (TTL 30 days) or a park EDIT officer (TTL 24 h).
  - **Verifying:** `verifySignToken` checks the signature, that `exp` is in the future, and that the player's current kingdom is still `kid`. It carries ids and an expiry only, never a name or email.
- **Sweep:**
  - `sweepExpiry($today)`:
    - flips `active → expired` where `expires_on < today`, for non-Legend players
    - recomputes each affected player
    - for every active or expired row in the player's current kingdom whose `WaiverNotice::stageFor()` is greater than `notified_stage`, sends one bell notification and stores the stage
    - skips kingdoms in mode `none`
  - `reconcileAll($now)`: for each `smartwaiver` kingdom with secrets:
    - `fromDts` = the later of `last_sync_at − 1 day` and `now − 30 days`, capped at the start of the current hour minus one hour, in ISO 8601
    - pages through `listSince` (at most 10 pages), fetches and ingests each item whose `reference` starts with `ork_` and is not yet stored
    - sets `last_sync_at` (or `last_error`)
- **Officer views:**
  - `roster($uid, $kid, $filter, $parkId)`, where `$filter` is `expiring|expired` (unwaivered players already have `Reports/unwaivered`)
  - `officerView($uid, $mid)`: status, source, dates, `ConsoleUrl`, `CanVerify`

### 7. WaiverNotice (`class.WaiverNotice.php`, pure, mirrors DuesNotice)

| State | When | Level (alert type) | Message | Action label |
|---|---|---|---|---|
| `none` | no active or pending row; mode `none`/`manual` | info | `No waiver on file at your park.` (today's copy) | none |
| `none` | no active or pending row; mode `link`/`smartwaiver` | warning | `No waiver on file. Your kingdom asks every player to sign its waiver.` | `Sign your waiver` |
| `expiring` | active, 0 ≤ days ≤ `warn_days` | warning | `Your waiver expires today.` / `…tomorrow (Mon j).` / `…in N days (Mon j).` | `Renew now` |
| `expired` | past `expires_on`, or state `expired` | danger | `Your waiver expired yesterday (Mon j).` / `…N days ago (Mon j).` / `Your waiver has expired.` (no date, or a date not yet past, e.g. after a bulk expire) | `Sign again` |

- An active waiver outside the warning window, or one with no expiry date, returns null and shows no alert.
- Action labels appear only when `CanSign` (mode `link`/`smartwaiver`, ready). They are rendered as a link to `Waiver/sign`.
- `dismissKey = State . ':' . Until` is kept for a future banner. On MyAmtgard the `none` and `expired` notices cannot be dismissed (there is no dismiss UI today).
- `stageFor(?array $notice): int` drives the bell:
  - 0: no notice to send
  - 1: expiring with more than 7 days left
  - 2: expiring with 7 or fewer days left
  - 3: expired

  The sweep sends the stage text:
  - stage 1: `Your waiver expires in N days. Renew it from your profile.`
  - stage 2: same as stage 1
  - stage 3: `Your waiver has expired. Sign a new one from your profile.`

  Each notification has type `waiver_expiring` or `waiver_expired` and a link to `Player/profile/{mid}`.

### 8. Routes and controllers

| Route | Controller (new unless noted) | Who | Behaviour |
|---|---|---|---|
| `Waiver/sign` (GET) | `controller.Waiver.php::sign` | logged-in player, or a session waiver token | Resolve the player (session token first, else `session->user_id`). Call `beginSigning`. Render `Waiver_sign.tpl`: "Signing for {Persona}"; the kingdom's instructions; a privacy line; an **Open waiver** button (new tab, the provider URL); **I've signed — check now** (POST `Waiver/check`; auto-polls every 10 s for 10 minutes on provider modes); and for link mode **I've submitted my waiver** (POST `Waiver/attest`). `&first=1` adds "One more step" and **Skip for now** (→ profile). |
| `Waiver/t/{token}` | `::t` | anyone | Move the token into `session->waiver_token` and redirect to `Waiver/sign` (the Recovery pattern; `no-store`, `no-referrer`). An invalid or expired token shows a friendly "ask for a new code" page. |
| `Waiver/check` (POST, JSON) | `::check` | as sign | `checkPending` → `{status:0, state, expires_on}` |
| `Waiver/done` | `::done` | as sign | Optional return landing (officers can set it as the SmartWaiver template's redirect, and `{return_url}` points here): runs `checkPending` and shows status. |
| `Waiver/start/{park\|kingdom}/{id}` | `::start` | anyone | Static QR landing. Logged in → `Waiver/sign`. Not logged in → a page with **Log in** (`Login/login/Waiver/sign`) and "New player? Ask a park officer for a registration link." |
| `Waiver/webhook/{mode}/{kingdomId}/{token}` (POST) | `::webhook` | SmartWaiver | `handleWebhook`; always 200 `ok`, `text/plain`. |
| `WaiverAjax/kingdom/{kid}/{config\|saveconfig\|test\|rotatewebhook\|roster}` | `controller.WaiverAjax.php::kingdom` | kingdom EDIT | JSON as specified in the plan, Package 4 |
| `QR/waiver/{player\|park\|kingdom}/{id}` | `controller.QR.php::waiver` (edit) | player: self or park EDIT; park and kingdom: anyone | `{status:0, data:base64png, url, expires_at}`. Player QRs encode `Waiver/t/{token}`; static ones encode `Waiver/start/…`. |

### 9. UI changes

- **Kingdom admin.** A new panel, **Digital Waivers**, in the `Kingdomnew_index.tpl` admin modal, placed before Operations and gated `!empty($CanEditKingdom)`. Its JS is in a new `script/waiver-admin.js`. It contains:
  - mode select
  - expiry (`Expires after [365] days` or `Never expires`), warning days, park-move policy and instructions
  - mode fields built from the provider's `Schema` (secret fields as password inputs with a mask placeholder)
  - **Test connection**, which fills the template select
  - the webhook URL with **Copy** and **Rotate**
  - last sync and last error
  - for link mode, a URL preview
  - a **Waiver status** roster (expiring, expired; park filter; a link to `Reports/unwaivered`)
  - a printable kingdom QR

  The Reset Waivers row in Operations becomes **Expire Waivers…** (§14).
- **Park admin.** `Parknew_index.tpl` gets a **Waiver QR** button that opens a modal with `QR/waiver/park/{pid}` and print.
- **Player profile** (`Playernew_index.tpl`):
  - The waiver alert at `:238-239` is replaced with `WaiverNotice`.
  - The render loop at `:1804` gains `actionHref` (an anchor with a real `href`).
  - The Waivered badge gains a `data-tip` "Valid until {date}" / "Does not expire", and the "Needs Waiver" badge becomes "Waiver Expired" or "Waiver Pending" by state.
  - A **Waiver** card (own profile, and officers with `canEditAdmin`) shows status, dates and source. It has **Sign / Renew** (→ `Waiver/sign`) when `CanSign`, and **Printable waiver QR** (own profile, 30-day token). Officers also see **Show waiver QR** (24 h), **Approve / Reject** for a pending row, and **Open in SmartWaiver** (console URL). Its JS is in a new `script/waiver-profile.js`.
- **SelfReg.** When `Waiver::signingAvailable($kingdomId)`, the success redirect at `controller.SelfReg.php:107` goes to `Waiver/sign&first=1`, and the form shows "After you register you'll be asked to sign the {Kingdom} waiver."
- **House rules:**
  - dark mode (`html[data-theme="dark"]`) and mobile widths
  - tooltips via `data-tip`
  - no native `alert/confirm/prompt` (use `knConfirm`/`pnConfirm`)
  - all text through `htmlspecialchars`
  - no entry points in `template/default/`

### 10. Legacy flag sync

Every legacy writer funnels into `Waiver`:

| Path | New behaviour |
|---|---|
| `CreatePlayer` with `Waivered=1` (with or without a file) | after the final save, `Waiver::recordManual(newId, officerId, file ? 'upload' : 'officer')` |
| `set_waiver` (from `UpdatePlayer` and `SetWaiver`) | A file upload always records a `manual`/`upload` row. Otherwise compare the request with the **current flag**: equal → no write; `1` over `0` → `recordManual(…,'officer')`; `0` over `1` → `revokeAll(…,'officer')`. Then `$this->mundane->waivered = Waiver::recompute($mid)`, because the caller saves the yapo object afterwards and would otherwise overwrite the recomputed flag. The "force waivered" notice for bad files stays. |
| `MovePlayer` | Before the kingdom/park change: `Waiver::recompute($mid)` (self-heals in the old kingdom). Drop the `waivered = $request['Waivered']` line. After the save: `Waiver::onPlayerMoved(...)`, then `$this->mundane->waivered` equals its result. |
| `MergePlayer` | After the existing re-points: `Waiver::onPlayersMerged($from, $to)` |
| `ResetWaivers` (the SOAP/JSON API; the UI no longer calls it, see §14) | `Waiver::expireScope($scopeCol, $scopeId, $uid, 'bulk_expire')` self-heals the legacy flags in scope, expires the active rows of non-Legend players in scope (reason `bulk_expire`, with bells suppressed), then runs today's bulk flag UPDATE and audit (the audit gains `expired_waiver_ids`). |
| `SelfRegister` | unchanged (the flag is 0 and there are no rows) |

### 11. Expiry sweep cron

`bin/waiver-sweep.php` is CLI-only, with the same guard and `HTTP_HOST` shim as `bin/survey-credit-sweep.php`. It runs `Waiver::sweepExpiry(date('Y-m-d'))`, then `Waiver::reconcileAll(time())`, and prints one line per kingdom with any change. Suggested cron, daily at 03:17 Central:

```
17 3 * * * www-data /usr/bin/php /var/www/ORK3/bin/waiver-sweep.php >> /var/log/ork-waiver-sweep.log 2>&1
```

The MyAmtgard alert is computed at read time, so a missed run leaves only the legacy flag and the bell stale, never the player's own alert.

### 12. Security

- **Secrets:** SecretBox, write-only, masked (§2).
- **Config authorization:** kingdom EDIT; dangeraudit on every save and on rotation.
- **Webhook:** unguessable per-kingdom HMAC path token (rotatable by bumping `webhook_nonce`); body treated as a hint; re-fetched with the kingdom's key; template allow-list; idempotent ingest; always answers 200.
- **Matching:** only server-minted `externalId`s that match an intent are accepted. There is no name or email matching.
- **Tokens:** HMAC, short TTL, ids only, kingdom re-checked. Moved into the session before render, `no-store`, `no-referrer`.
- **Open redirect:** `Waiver/sign` redirects only to a provider URL that passes the host check (SmartWaiver) or the stored link template (written by a kingdom EDIT officer).
- **Outbound:** an `https` host allow-list for `api_base_url`, curl timeouts, and failures degrade to a friendly message.
- **PII:** ORK stores the waiver id, dates, the minor flag and the guardian name, never PDFs, DOB, signatures, photos or IPs. Prefill sends the legal name (and the email only when enabled) to the kingdom's own SmartWaiver account; the interstitial says so.
- **Visibility:** the player sees their own status. Officers with edit authority see the queue, the roster and the console link. Everyone else sees only the existing badge.
- **Never exposed:** `Waiver` is never added to `orkservice/Json/index.php`.

### 13. Testing strategy

- **Unit, no DB:**
  - `tests/Unit/SecretBoxTest.php`: round trip; the context binds; tampering, a wrong key, an unconfigured key; mask
  - `tests/Unit/WaiverNoticeTest.php`: every table row above, boundaries 0/1/`warn_days`/`warn_days+1`, garbage dates, `stageFor`
  - `tests/Unit/WaiverTokenTest.php`: the token format, signature, expiry and tamper checks of the pure helpers `Waiver::signToken` and `Waiver::parseSignToken`
  - `tests/Unit/SmartWaiverClientTest.php` and `tests/Unit/SmartWaiverProviderTest.php`: a `FakeWaiverTransport` replays fixture JSON in `tests/fixtures/smartwaiver/` (copied from the docs examples, with `externalId` added where the field list documents it); asserts URLs, headers, the prefill body, the mapping, the 429 `Retry-After`, the 404 and transport errors, the SSRF guard and webhook parsing
  - `tests/Unit/LinkProviderTest.php`: placeholders, encoding, unknown-token rejection
- **Integration** (`ork_test`; self-contained `tests/Support/WaiverFixture.php` inserts its own kingdom, park, players and authorizations, because the local DB has no seed):
  - `WaiverRecomputeTest`: the invariant, self-heal, supersede, cross-kingdom
  - `WaiverConfigTest`: authorization, secrets never echoed, D2 dating, audit
  - `WaiverIngestTest`: a fake provider via `WaiverProviders::override`; matching rules, idempotency, minorExpired, the webhook token
  - `WaiverSweepTest`: expiry flip, stages, Legends skipped
  - `WaiverLegacySyncTest`: `set_waiver` same-value no-op, check, uncheck, upload, `MovePlayer` keep/clear/cross-kingdom, `ResetWaivers`, `MergePlayer`
  - `WaiverBulkFilterTest` (unit) and `WaiverBulkExpireTest` (integration), per §14
- **Manual:** the browser flows in the plan's final checklist. No authenticated SmartWaiver call is ever made.

### 14. Expire Waivers tool (replaces the Reset Waivers button)

**Today.** One button runs an all-or-nothing reset. It sits in the kingdom Operations panel (`Kingdomnew_index.tpl:2306-2314`, JS `revised.js:7126-7140`) and the park admin (`Parknew_index.tpl:~3658`, JS `revised.js:15634-15645`), and posts `KingdomAjax resetwaivers` (`controller.KingdomAjax.php:304-316`) or `ParkAjax resetwaivers` (`controller.ParkAjax.php:243-255`). Both call `Player::ResetWaivers`, which runs `UPDATE … SET waivered = 0` across the scope, excluding Legends.

**New flow.** The button opens an **Expire Waivers** modal with these controls:

| Control | Kingdom scope | Park scope |
|---|---|---|
| Parks | A checkbox list of the kingdom's active parks (the page's parks data), with **All** / **None** toggles. Default: all checked. | Fixed to that park (shown, not editable). |
| Last sign-in before | An optional date, plus **Include players who never signed in** (default ticked) | same |
| Waiver signed before | An optional date, plus **Include legacy waivers with no signed date** (default ticked) | same |
| Notify affected players | A checkbox (default off) | same |

**Preview, then execute.** Filters combine with AND. **Preview** is mandatory: the server returns the count and the first 50 players (persona, park, last sign-in, waiver signed date, source). **Expire N waivers** is enabled only after a preview. The final confirmation uses `knConfirm` and states the count. Execute re-runs the same query inside the request and refuses when the count no longer equals the previewed `ExpectedCount` ("The selection changed — preview again."). All parks with no date filters is the old full reset.

**Candidates.** Non-Legend players with `ork_mundane.kingdom_id = K` (kingdom scope) and `park_id IN (selected)`, or `park_id = P` (park scope), who have an `active` `ork_waiver` row for their current kingdom. Before the query runs, every in-scope player with `waivered=1` and no waiver row at all is self-healed into a legacy row (`Waiver::recompute`), so legacy flags are covered.

**Filter SQL.** A pure builder, `WaiverBulkFilter`:
- `normalize()` validates the input:
  - dates as `Y-m-d`, not in the future
  - park ids must belong to the scope; an empty park list is an error, "Select at least one park."
  - booleans
- `toSql()` emits a single SELECT over `ork_mundane m JOIN ork_waiver w ON w.mundane_id = m.mundane_id AND w.kingdom_id = m.kingdom_id AND w.status = 'active'`, adding:
  - the scope and park predicate (ints cast and inlined)
  - `m.is_legend = 0`
  - last sign-in: `LEFT JOIN (SELECT mundane_id, MAX(date) AS last_date FROM ork_attendance WHERE mundane_id IN (<scope subquery>) GROUP BY mundane_id) a ON a.mundane_id = m.mundane_id` with `(a.last_date < :signin_before [OR a.last_date IS NULL])`
  - signed date: `(w.signed_at < :signed_before [OR w.signed_at IS NULL])`

  `:signed_before` is bound as `Y-m-d 00:00:00`. `toSql()` returns the SQL and its bind map for `$DB->name` binding.

**Execute.**
1. Run `Waiver::expireWaivers($ids, $uid, 'bulk_expire', $notify)`: status `expired`, `status_reason='bulk_expire'`, `notified_stage=3` unless notify, `updated_at`.
2. Set `ork_mundane.waivered = 0` set-based for the affected players, then bust the roster and profile caches. This is equivalent to recompute, because each player had exactly one active row.
3. Write **one** dangeraudit row: `WaiverBulkExpire::Execute` with `{Scope, ScopeId, Filters (normalized), Count, MundaneIds}`, entity `Kingdom`/`Park`, prior `{waiver_ids}`, post `{status:'expired', reason:'bulk_expire'}`.

**Authorization.** Unchanged: kingdom scope needs `AUTH_KINGDOM` EDIT, park scope `AUTH_PARK` EDIT, or ORK admin.

**Endpoints.** The existing controllers keep their switch style:
- `KingdomAjax/kingdom/{kid}/expirewaiverspreview` and `/expirewaivers`
- `ParkAjax/park/{pid}/expirewaiverspreview` and `/expirewaivers`

The legacy `resetwaivers` actions stay as a compatibility path. They call the new execute with all parks, no filters and no expected-count check, so old clients keep working.

**Domain.** `WaiverBulkExpire` (static) has `preview($uid, $scope, $scopeId, $in)` and `execute($uid, $scope, $scopeId, $in, $expectedCount)`. `Model_WaiverBulkExpire` passes through to it.

**Tests.**
- Unit `WaiverBulkFilterTest`: normalize errors; SQL shape for each filter combination; binds; park ids inlined as ints only; never-attended and legacy toggles.
- Integration `WaiverBulkExpireTest`:
  - park selection
  - last sign-in before a date, with and without never-attended
  - signed before a date, with and without legacy
  - AND combination
  - preview count equals execute count
  - stale `ExpectedCount` refused
  - Legends untouched; pending rows untouched
  - flag equals recompute afterwards
  - one audit row with the ids
  - park officer refused at kingdom scope
  - notify toggle

## Later

autoTag fallback; "Install webhook for me" (GET first, install only into an empty slot); an unmatched-waiver attach list; a generic signed-callback provider (Apps Script, JotForm webhook); upload-to-confirm in link mode; a guardian signing for several children; park overrides; kiosk mode; email reminders; a site-wide banner; an officer pending digest; protected serving of uploaded waivers; a post-sign-in nudge on `SignIn/index/{token}`; recalculating existing expiries when `expire_days` changes; the legacy keep/grace/expire-now choice.
