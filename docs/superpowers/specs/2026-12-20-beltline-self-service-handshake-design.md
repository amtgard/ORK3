# Beltline Self-Service + Confirmation Handshake — Design

**Branch:** `feature/manage-beltline` (after merging `feature/paragon-apprentice-chain`)
**Date:** 2026-12-20
**Supersedes:** `docs/superpowers/specs/2026-04-23-manage-beltline-design.md` (Option A, trust-based, no handshake). That spec's "revocation = 'ended'" sentinel, hidden-from-officer-list rule and hardcoded award ids are replaced here.
**Input:** Fable design brief `/private/tmp/claude-501/beltline-design-ideation.md` (findings F1–F12, P1–P4, surface table, Q1–Q14). This spec adopts its architecture; corrections are listed in §15.
**Plan:** `docs/superpowers/plans/2026-12-20-beltline-self-service-handshake.md`

Terms: **sponsor** = belt giver (`ork_awards.given_by_id`); **associate** (also "recipient") = belt wearer (`ork_awards.mundane_id`). **Protégé peerages** = `Award::ProtegePeerages()` = `['Squire', 'Man-At-Arms', 'Lords-Page', 'Page', 'Apprentice']` (display order; all five are *displayed* everywhere). **Self-service ranks** = the keys of `Award::BeltlineSponsorMatrix()` = `['Squire', 'Man-At-Arms', 'Page', 'Apprentice']` (Lord's Page is display-and-end only). **Requester** = the player who created a pending request; **responder** = the other party.

> **Product-owner answers folded in (2026-12-20):** Q1 (Paragons only take Apprentices; Masters are not a beltline stage anywhere), the sponsor-eligibility matrix (§7.1), Q2/Q3 (an association is a permanent historical fact; promotions never touch it; the only exit is a self-service **Relinquish**/**Release**, recorded as a revocation), Q7 (public-card gating is intentional) and Q8 (expiry + card + a server-rendered nav dot as a separate, droppable chunk). See §16.

---

## 1. Goals and non-goals

### Goals

1. Paragons can take Apprentices (award 203, peerage `Apprentice`, plus kingdom aliases such as Blackspire's "Protégé").
2. Self-service association requests follow **exactly** these sponsor → recipient pathways (the sponsor must currently hold the left-hand peerage): Knight → Squire, Knight → Man-at-Arms, Knight → Page, Squire → Man-at-Arms, Squire → Page, Man-at-Arms → Page, Paragon → Apprentice. Eligibility is checked server-side in both directions of the handshake and again at confirm (§7.1).
3. Every confirmed association, of any of the five protégé peerages (Lord's Page included), can be ended by either party from the own-profile My Amtgard tab ("My Beltline" card): the recipient **Relinquishes** it, the sponsor **Releases** it. Ending is a **revocation** (`revoked = 1`, reason, who, when, danger-audit), restorable by an officer from Revoked Titles.
4. Promotions never alter links: granting Knight/Paragon (or anything else) to a recipient leaves their earlier beltline rows, profile cards and explorer lineage intact. No code path in this work writes to a beltline row except `confirm()` (insert) and `end()` (revoke).
5. A self-service association, in either direction, is a **pending request** until the other party confirms it. Pending requests never appear on any profile, report, explorer, API response, scroll or timeline.
6. The other party is told through the existing My Amtgard notification card, with inline **Confirm** / **Decline** buttons; the same pending request is also on the My Beltline card so dismissing the notification cannot lose it. A small server-rendered dot on the nav avatar shows waiting requests / unread notices (separate, droppable chunk; §10.8).
7. All beltline SQL lives in `system/lib/ork3/` (new static domain class `Beltline`, plus shared SQL helpers and the sponsor matrix on `Award`). The controller SQL added by the manage-beltline branch is deleted.
8. Every surface that shows associations includes Apprentice where it belongs and excludes it where it doesn't (§11). Revoked links (any reason, incl. Relinquish/Release) are excluded from every active view and explorer and stay in the officer Revoked Titles list.
9. Fix the manage-beltline defects: stored XSS in notes (F1), `kingdomaward_id = 0` writes (F2), hardcoded ids (F3), controller SQL (F4), missing alias-aware peerage (F5), bespoke search (F6), unguarded other party (F7), no POST/origin check (F8), title list from the wrong kingdom (F9), private autocomplete positioner (F10), dead vars (F11), `tnConfirm` reliance (F12); and the paragon-branch defects P1–P4.

### Non-goals

- No change to the officer award modal ("Given By"). Officers record any of the five ranks with no confirmation and no notification (Q14).
- No backfill: every existing `ork_awards` row stands as confirmed (Q2).
- **Masters are not a beltline stage anywhere.** No Master sponsor path, no Master gating, and holding a Master award grants no beltline rights (Q1).
- **Lord's Page is not self-service.** It is never offered in the Add modal and no noble-title sponsor path is added (some kingdoms let noble-titled players take Pages; out of scope). Existing Lord's Page rows keep displaying everywhere they do today and can be Relinquished/Released like any other row.
- No "completed/elevated" state: there is nothing to complete, because promotions never touch a link (Q2/Q3).
- No email and no polling (Q8). The nav dot is rendered server-side on page load only.
- No change to `ork_notification` schema, no use of the `title/body/icon/link_url/payload/created_by` columns that exist only on the local `ork` DB.
- No Court Planner self-service hook; Court Planner only learns to group Apprentice (P4).
- **No change to `Player::GetBeltlineForPlayer`'s visibility rules** (Q7, answered: the `_authorizePlayerProfileViewer` gate is intentional). Only its data source changes (§11 #18).
- No change to how award notes are printed on the Awards tab (raw `<?= $detail['Note'] ?>`); the fix for F1 is to never store tags (§12).

---

## 2. Current state (verified 2026-12-19 against `acfe65e1e` and `feature/paragon-apprentice-chain` `13e94f10a`)

- `feature/manage-beltline` = `upstream/master` `65e45f688` + 4 files: `controller.Player.php` (+114, raw-SQL block in `profile()` building `MyAssociates`, `MySponsors`, `BeltlineTitleOptions`), `controller.PlayerAjax.php` (+259, actions `beltline_playersearch`, `beltline_take`, `beltline_end` inside `player()`'s `elseif` chain, lines 575–833), `Playernew_index.tpl` (+665: CSS ≈462–559, card ≈2143–2222, Take modal ≈4674–4740, End modal ≈4741–4760, JS IIFE ≈8875–9253), and the 2026-04-23 spec/plan.
- `feature/paragon-apprentice-chain` adds `Award::ProtegePeerages()` (`class.Award.php:108`), Apprentice in `OptionGroupLabelFor`, `Player::GetBeltlineForPlayer` built on `ProtegePeerages()` + `COALESCE(alias.peerage, a.peerage)`, Apprentice milestone labels (`class.Player.php` ≈1721), `Report::BeltlineData` Mode `Knight`|`Paragon`, Population Explorer `lesser_peerage` incl. Apprentice, migration `db-migrations/2026-12-19-apprentice-award.sql` (classified `RC`), Kingdom reports menu links, label maps in `Playernew_index.tpl`.
- Trial merge (`git merge-tree --write-tree HEAD feature/paragon-apprentice-chain`) conflicts **only** in `Playernew_index.tpl`, one hunk at the old "My Associates" card (`$_maPeerageLabels`), which manage-beltline replaced with the My Beltline card.
- `Notification` (`system/lib/ork3/class.Notification.php`) is an **instance** class: `Add($mundaneId, $type, $message, $link = null)` returns `1`/`0` (0 for invalid id or Legend) and builds SQL with a quote-escaper, not bound params. `GetForUser`, `CountUnread`, `MarkAllRead`, `Dismiss($notificationId, $mundaneId)`, `DismissAll`. **`AddWithId` and `Retire` do not exist** and are added by this work.
- `Legend` (`class.Legend.php`) is the static-class pattern: constants, `private static function rows()` (Clear → DataSet → SQLSTATE check → `Next()` loop, throws on failure), `private static function transaction()` on `$DB->BeginTrans()`/`CommitTrans()`/`RollbackTrans()` (these live on `YapoMysql`; nested calls are tolerated), `refuse(int $status, string $error)`, `ExecuteChecked()` for writes, `SELECT LAST_INSERT_ID()` read-back. `startup.php` instantiates every class in `system/lib/ork3/` (`Ork3::$Lib->legend`), so a static class must keep a public no-arg constructor (i.e. declare none).
- JSON gateway: `orkservice/Json/index.php` whitelists classes (Award, Player, Report … not Notification, not Legend). `JsonServer::IsExposed()` (`system/lib/system/class.JsonServer.php:320`) exposes a method only if its class is in `EXPOSED_CLASSES`, it's in `EXPOSED_METHODS`, or its first parameter is named `$request`.
- `ork_awards` is InnoDB (row locks work); `ork_kingdomaward` is MyISAM (read-only here); `ork_notification` is InnoDB `utf8mb3`.
- Local DB `ork` on container `ork3-php8-db` (host port 19306); test DB `ork_test` on container `ork3-php8-test-db` (host port 19307). `ork_test` already has award 203 as peerage `Apprentice`.
- Dedicated test accounts (both `active = 0`, not suspended/penalty/Legend; login allowed): `testuo` = 17967 (kingdom 21, park 84; Squire ka 3572, Apprentice ka 7560) and `testaccount` = 69194 (kingdom 1, park 1; Squire ka 16, Apprentice ka 7558).
- `bin/check-layering.sh` is **not** on this branch or on `upstream/master`; it exists on local branch `enforcement/layering-gate-on-master`.

---

## 3. Architecture

```
Playernew_index.tpl ── includes ─┬─ _beltline_card.tpl     (My Beltline card markup)
                                 ├─ _beltline_modals.tpl   (Add + Relinquish/Release modals)
                                 └─ _beltline_assets.tpl   (CSS + JS; delegated actions incl. notification buttons)
          │ fetch (same-origin, POST for writes)
          ▼
orkui/controller/controller.BeltlineAjax.php  (session uid, POST + same-origin, JSON envelope)
orkui/controller/controller.Player.php        (own-profile render data)
          │
          ▼
orkui/model/model.Beltline.php   (thin pass-through, snake_case)
          │
          ▼
system/lib/ork3/class.Beltline.php  (static; all rules + SQL; ork_beltline_request; writes ork_awards on confirm/end)
   ├─ uses Award::sqlProtegePredicate / sqlProtegePeerage / sqlProtegeOrder / ProtegePeerageLabels (class.Award.php)
   ├─ uses Notification::AddWithId / Retire (class.Notification.php)
   ├─ uses Legend::isLegend / Legend::blocksEdit, Ork3::$Lib->dangeraudit->audit, Ork3::$Lib->player->bustPlayerProfileCaches
   └─ called by Player::GetBeltlineForPlayer (forPlayer) and Player::MergePlayer (onMerge)
```

Pending requests live only in `ork_beltline_request`. `ork_awards` holds confirmed associations only, so none of the ~100 existing `ork_awards` readers change: "pending never appears anywhere" holds by construction.

---

## 4. Data model

### 4.1 Migration `db-migrations/2026-12-20-beltline-request.sql` (exact contents)

```sql
-- Beltline self-service: pending association requests (Squire, Man-at-Arms,
-- Lord's Page, Page, Apprentice and their kingdom aliases). A player names
-- someone as their sponsor or associate; the other party confirms or declines
-- from My Amtgard. ork_awards only ever holds confirmed associations: confirm()
-- writes the award row and links it here (awards_id). pending_key is
-- 'sponsor:associate:award' while pending and NULL afterwards, so the unique
-- index allows one open request per pair and rank in either direction.
-- Existing ork_awards rows stand as confirmed; nothing is backfilled.
CREATE TABLE IF NOT EXISTS ork_beltline_request (
    beltline_request_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    sponsor_id          INT UNSIGNED NOT NULL,
    associate_id        INT UNSIGNED NOT NULL,
    requested_by_id     INT UNSIGNED NOT NULL,
    award_id            INT UNSIGNED NOT NULL,
    kingdomaward_id     INT UNSIGNED NOT NULL,
    start_date          DATE NOT NULL,
    note                VARCHAR(400) NOT NULL DEFAULT '',
    status              ENUM('pending','confirmed','declined','withdrawn','expired') NOT NULL DEFAULT 'pending',
    pending_key         VARCHAR(48) NULL DEFAULT NULL,
    notification_id     INT UNSIGNED NULL DEFAULT NULL,
    awards_id           INT NULL DEFAULT NULL,
    created_at          DATETIME NOT NULL,
    expires_at          DATETIME NOT NULL,
    resolved_at         DATETIME NULL DEFAULT NULL,
    resolved_by_id      INT UNSIGNED NULL DEFAULT NULL,
    PRIMARY KEY (beltline_request_id),
    UNIQUE KEY uq_pending (pending_key),
    KEY idx_sponsor_status (sponsor_id, status),
    KEY idx_associate_status (associate_id, status),
    KEY idx_status_expires (status, expires_at),
    KEY idx_requester_created (requested_by_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

- `pending_key` format: `sprintf('%d:%d:%d', $sponsorId, $associateId, $awardId)` — **direction-independent** (sponsor first, always). Man-at-Arms and Woman-at-Arms share award 14 and therefore one key. Set to `NULL` on every transition out of `pending`.
- `award_id` = the base protégé award (`ork_kingdomaward.award_id` of `kingdomaward_id`): 13, 14, 15, 16 or 203 today.
- `kingdomaward_id` = a title in the **associate's** kingdom; never 0.
- No change to `ork_awards` or `ork_notification`. Idempotent (re-running is a no-op). Must be applied to `ork` **and** `ork_test` before code deploys.

### 4.2 Classification entry

Append to `tools/ork-db/manifests/migration-classification.json5` (after the `2026-12-19-apprentice-award.sql` entry that arrives with the merge; add a comma to the previous last entry):

```json5
    "2026-12-20-beltline-request.sql": { "class": "S", "render": "full", "notes": "ork_beltline_request: pending/confirmed/declined/withdrawn/expired self-service beltline association requests (sponsor_id, associate_id, requested_by_id, award_id, kingdomaward_id, start_date, note, status, pending_key unique, notification_id, awards_id, created/expires/resolved); CREATE TABLE IF NOT EXISTS, DDL only, idempotent" }
```

### 4.3 The award row `confirm()` writes (mirrors `Player::AddAward`)

| `ork_awards` column | Value |
|---|---|
| `kingdomaward_id`, `award_id` | From the request, re-validated (§6.4) |
| `mundane_id` / `given_by_id` | associate_id / sponsor_id |
| `date` | `start_date` |
| `note` | request `note` (already `strip_tags`'d and ≤400 chars at request time) |
| `park_id`, `kingdom_id` | sponsor's `ork_mundane.park_id` / `kingdom_id` |
| `at_park_id`, `at_kingdom_id` | associate's `ork_mundane.park_id` / `kingdom_id` (Q5) |
| `at_event_id`, `rank`, `unit_id`, `team_id`, `revoked`, `revoked_by_id`, `zodiac_month` | `0` |
| `by_whom_id` | `requested_by_id` |
| `entered_at` | `NOW()` |
| `custom_name`, `revocation` | `''` |
| `alias_award_id`, `stripped_from`, `revoked_at`, `court_award_id`, `source_reason` | `NULL` (omit from the INSERT column list) |

---

## 5. State machine

```
             request()                 confirm()  by responder
  (none) ───────────────► pending ───────────────────────────► confirmed  (awards_id set)
                             │ decline()  by responder ───────► declined
                             │ withdraw() by requester ───────► withdrawn
                             │ sweep (expires_at <= NOW(),
                             │        or either party is_legend) ► expired
                             └ onMerge (party merged away) ───► withdrawn
```

All five end states are final; a new request is a new row. Every exit from `pending` sets `pending_key = NULL`, `resolved_at = NOW()`, `resolved_by_id` (the actor; for sweep and merge see §6), and retires the responder's `beltline_request` notification.

| Transition | Actor | Side effects after commit |
|---|---|---|
| request | requester | `beltline_request` notice to responder (`notification_id` stored) |
| confirm | responder only | award row written or linked; danger-audit; retire notice; `beltline_confirmed` to requester; bust both profile caches |
| decline | responder only | retire notice; `beltline_declined` to requester |
| withdraw | requester only | retire notice; no message |
| expire (sweep) | system (`resolved_by_id = NULL`) | retire notice; `beltline_expired` to requester |
| end (confirmed association): **Relinquish** by the associate / **Release** by the sponsor | sponsor or associate | revocation write (`revocation` = `Relinquished by recipient` or `Released by sponsor`, `revoked_by_id`, `revoked_at`); danger-audit; bust both caches; `beltline_relinquished` / `beltline_released` to the other party |

Confirmed associations (`ork_awards` rows) have exactly two states: **active** and **revoked**. Nothing else (no promotion, no award grant, no merge) changes a beltline row; a revoked row is restored only by an officer's Reactivate.

---

## 6. Domain API — `system/lib/ork3/class.Beltline.php`

### 6.1 Shape rules

- `class Beltline` with **no constructor** (startup instantiates it). All public methods `public static`. **No public method's first parameter may be named `$request`.** Do **not** add `Beltline` to `orkservice/Json/index.php`.
- Private helpers copied in style from `Legend`: `rows(string $sql, array $bind = []): array` (sets `$DB->Clear()`, assigns each `$bind` key with `$DB->$k = $v`, `DataSet`, checks `$rs->__ERROR[0][1]` ∈ `['00000', null]`, throws `RuntimeException` on failure, loops `Next()`, returns list of assoc arrays built from the selected column aliases), `exec(string $sql, array $bind = []): void` (Clear, bind, `ExecuteChecked`, Clear, throw on false), `transaction(callable $work): array` (BeginTrans; `$work()`; Status≠0 → Rollback and return; Commit or throw; on Throwable Rollback, `error_log('Beltline: ' . $e->getMessage())`, return `self::refuse(1, self::SAVE_FAILED, 'save_failed')`), `refuse(int $status, string $error, string $code, array $extra = []): array` → `['Status' => $status, 'Error' => $error, 'Code' => $code] + $extra`.
- `rows()` reads column values from the YapoResultSet by alias name: select every column with an explicit alias and read `$rs->{$alias}` for the list of aliases passed in — simplest: give `rows()` a third parameter `array $cols` (list of alias names) and build each row as `[$c => $rs->$c]`. This avoids any dependency on result-set internals.
- Ids that are interpolated into SQL are `(int)`-cast first; every string value goes through a bound `:name` placeholder. Peerage literals reach SQL only from `Award::ProtegePeerages()`.
- Results: `['Status' => 0, ...]` or `['Status' => 1|3|5, 'Error' => <user-safe text>, 'Code' => <machine code>]`. 1 = bad request, 3 = not allowed, 5 = not signed in.
- Reads (`forPlayer`, `pendingFor`, `options`, `holdsPeerage`) catch `Throwable` and return their empty shape, so a profile renders if the table is missing. `private static function tableReady(): bool` (memoised `SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '<DB_PREFIX>beltline_request'`) gates `pendingFor` (returns empty) and writes (return `save_failed`).

### 6.2 Constants

```php
public const EXPIRY_DAYS            = 60;
public const MAX_PENDING_OUTGOING   = 10;
public const MAX_REQUESTS_PER_DAY   = 10;
public const DECLINE_COOLDOWN_DAYS  = 30;
public const MAX_NOTE_CHARS         = 400;
public const MIN_DATE               = '1983-01-01';   // Legend::MIN_YEAR
/** ork_awards.revocation (varchar 50) for a self-service end, by the actor's side. */
public const RELINQUISHED_REASON    = 'Relinquished by recipient';
public const RELEASED_REASON        = 'Released by sponsor';
public const SAVE_FAILED            = 'That could not be saved, so nothing was changed. Please try again.';
```

There is **no** eligibility constant on `Beltline`: the sponsor matrix lives in one place, `Award::BeltlineSponsorMatrix()` (§7.1).

### 6.3 Public methods (exact signatures)

| Method | Returns |
|---|---|
| `forPlayer(int $mundaneId): array` | `['Peers' => list<PeerRow>, 'Associates' => list<AssocRow>]` — confirmed (= active `ork_awards`) rows only |
| `pendingFor(int $uid): array` | runs `sweep($uid)` first, then `['Incoming' => list<PendingRow>, 'Outgoing' => list<PendingRow>]` |
| `options(int $uid, string $otherIs, int $otherId): array` | §6.5 |
| `request(int $uid, string $otherIs, int $otherId, int $kingdomAwardId, string $date, string $note): array` | `['Status' => 0, 'Request' => PendingRow]` (Direction `outgoing`) |
| `confirm(int $uid, int $requestId): array` | `['Status' => 0, 'RequestId' => int, 'OtherIs' => 'peer'\|'associate', 'Association' => PeerRow\|AssocRow]` |
| `decline(int $uid, int $requestId): array` | `['Status' => 0, 'RequestId' => int]` |
| `withdraw(int $uid, int $requestId): array` | `['Status' => 0, 'RequestId' => int]` |
| `end(int $uid, int $awardsId): array` | `['Status' => 0, 'AwardsId' => int, 'Side' => 'recipient'\|'sponsor', 'Reason' => RELINQUISHED_REASON\|RELEASED_REASON]` |
| `holdsPeerage(int $mundaneId, string $peerage): bool` | true when the player holds an active (non-revoked) award whose effective peerage is `$peerage` (§7.1 "hold"); `$peerage` must be in `AwardExplorer::PEERAGE` else false |
| `sponsorRanks(int $sponsorId): array` | list of self-service ranks this player may give now, in matrix order, e.g. a Squire → `['Man-At-Arms', 'Page']`; a Knight → `['Squire', 'Man-At-Arms', 'Page']`; a Paragon → `['Apprentice']`; a Master or Lord's Page only → `[]` |
| `pendingIncomingCount(int $uid): int` | pending, unexpired requests waiting on `$uid` as responder; 0 on any failure or missing table. No sweep (cheap; used by the nav dot) |
| `onMerge(int $fromId, int $toId): bool` | §6.9; true on success or when the table is missing |
| `checkDate(string $date): ?string` | normalised `Y-m-d`, or null when not `YYYY-MM-DD`, not a real date, before `MIN_DATE`, or after tomorrow (server clock) |
| `noticeText(string $type, array $p): string` | §9 message, ≤400 chars (`mb_substr`) |

`$otherIs` reads from the caller's side: `'associate'` = "they serve me, I am the sponsor"; `'peer'` = "I serve them, I am the associate". Any other value → `bad_direction`.

**Row shapes** (keys exact, PascalCase):

- **PeerRow** (viewer is associate): `AwardsId` int, `PeerId` int (sponsor), `Persona` string, `TitleName` string, `Peerage` string (protégé peerage), `Date` `Y-m-d`.
- **AssocRow** (viewer is sponsor): `AwardsId` int, `RecipientId` int (associate), `Persona`, `TitleName`, `Peerage`, `Date`.
- **PendingRow**: `RequestId` int, `Direction` `'incoming'|'outgoing'`, `OtherIs` `'peer'|'associate'` (from the viewer's side), `OtherId` int, `OtherPersona` string, `KingdomAwardId` int, `AwardId` int, `TitleName` string (`ork_kingdomaward.name`), `Peerage` string (`ork_award.peerage` of `award_id`), `StartDate` `Y-m-d`, `Note` string, `CreatedAt` `Y-m-d H:i:s`, `ExpiresAt` `Y-m-d H:i:s`, `NotificationId` int (0 when none).

`forPlayer` SQL (Peers; Associates mirrors it with `ma.given_by_id = :id`, `JOIN mundane m ON m.mundane_id = ma.mundane_id`, `ma.awards_id, ma.mundane_id AS RecipientId`):

```sql
SELECT ma.awards_id AS AwardsId, ma.given_by_id AS PeerId, m.persona AS Persona,
       COALESCE(NULLIF(ma.custom_name,''), ka.name, a.name) AS TitleName,
       {Award::sqlProtegePeerage()} AS Peerage, ma.date AS Date
FROM ork_awards ma
JOIN ork_award a ON a.award_id = ma.award_id
LEFT JOIN ork_award alias ON alias.award_id = ma.alias_award_id
LEFT JOIN ork_kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
JOIN ork_mundane m ON m.mundane_id = ma.given_by_id
WHERE ma.mundane_id = {id} AND ma.given_by_id > 0
  AND {Award::sqlProtegePredicate()}
  AND (ma.revoked = 0 OR ma.revoked IS NULL)
ORDER BY {Award::sqlProtegeOrder()}, m.persona ASC
```

### 6.4 `request()` — validation order (first failure wins)

| # | Check | Status / Code | Error text |
|---|---|---|---|
| 1 | `$uid <= 0` | 5 `not_logged_in` | `Not logged in` |
| 2 | requester row missing, or `suspended`/`penalty_box`/`is_legend` ≠ 0 | 3 `account_restricted` | `Your account cannot send beltline requests right now.` |
| 3 | `$otherIs` not `peer`/`associate` | 1 `bad_direction` | `Choose whether they are your peer or your associate.` |
| 4 | `$otherId === $uid` | 1 `self` | `You can't name yourself.` |
| 5 | other row missing (`$otherId <= 0` included) | 1 `player_not_found` | `Player not found.` |
| 6 | other is Legend, suspended or penalty box | 1 `unavailable` | `{Persona} can't confirm requests in the ORK. A kingdom officer can record this for you.` |
| 7 | title: `ork_kingdomaward` row `kingdomaward_id = :ka` missing, or `ka.kingdom_id ≠ associate.kingdom_id`, or `ka.is_title ≠ 1`, or base `ork_award.peerage` ∉ `Award::BeltlineSelfServiceRanks()` (so Lord's Page, award 13, is refused here) | 1 `bad_title` | `That title can't be used for this association.` |
| 8 | `!in_array($peerage, self::sponsorRanks($sponsorId), true)` — applies identically whichever side sent the request (sponsor naming a recipient, or recipient naming a sponsor) | 1 `sponsor_not_eligible` | `Award::BeltlineSponsorIneligibleText(peerage, SponsorPersona)` (§7.1) |
| 9 | `checkDate($date) === null` | 1 `bad_date` | `Enter a start date from January 1, 1983 through today.` |
| 10 | note: `trim(strip_tags($note))`; invalid UTF-8 or `mb_strlen > 400` | 1 `note_too_long` | `The note can be at most 400 characters.` |
| 11 | active award row exists: `ma.mundane_id = associate AND ma.given_by_id = sponsor AND not revoked AND {sqlProtegePredicate} AND {sqlProtegePeerage} = :peerage` | 1 `already_recorded` | `{Persona} is already recorded as your {PeerageOne}.` (associate side) / `You are already recorded as {Persona}'s {PeerageOne}.` (peer side) |
| 12 | pending row with `pending_key = :key`: `requested_by_id = uid` | 1 `already_pending` | `You already asked {Persona} about this. Waiting for their answer.` |
| 12b | … `requested_by_id ≠ uid` | 1 `incoming_exists` + `'RequestId' => id` | `{Persona} already asked you to confirm this.` |
| 13 | a `declined` row with same sponsor, associate, award_id, `requested_by_id = uid`, `resolved_at > NOW() - INTERVAL 30 DAY` | 1 `cooldown` | `{Persona} declined this recently. You can ask again after {Mon j, Y}.` |
| 14 | `COUNT(*) pending WHERE requested_by_id = uid` ≥ 10 | 1 `limit_pending` | `You have 10 requests waiting. Withdraw one or wait for an answer.` |
| 15 | `COUNT(*) WHERE requested_by_id = uid AND created_at > NOW() - INTERVAL 24 HOUR` ≥ 10 | 1 `limit_daily` | `You've sent 10 requests today. Please try again tomorrow.` |
| 16 | `!tableReady()` | 1 `save_failed` | `SAVE_FAILED` |

Then: INSERT (`created_at = NOW()`, `expires_at = NOW() + INTERVAL 60 DAY`, `status = 'pending'`, `pending_key`). If `ExecuteChecked` returns false, re-read by `pending_key` (do not trust `lastInsertId()`): found → step 12/12b codes; else `save_failed`. Read id with `SELECT LAST_INSERT_ID() AS id`. Then `(new Notification())->AddWithId($responderId, 'beltline_request', noticeText(...), $responderProfileLink)`; if > 0, `UPDATE ... SET notification_id = :nid WHERE beltline_request_id = :id`. Return the PendingRow for the requester.

`{Persona}` is always the **other** party's persona; `{PeerageOne}` = `Award::ProtegePeerageLabels()[peerage]['one']`.

### 6.5 `options()`

Returns `['Status' => 0, 'Other' => ['MundaneId' => int, 'Persona' => string], 'Sponsor' => ['MundaneId', 'Persona'], 'Associate' => ['MundaneId', 'Persona'], 'Titles' => list<Title>, 'Blocked' => null|string]`.

- Errors: checks 1, 3, 5 of §6.4 return their refusal; check 4 and 6 return Status 0 with `Titles = []` and `Blocked` = that check's error text.
- **Title** = `['KingdomAwardId' => int, 'AwardId' => int, 'Label' => ka.name, 'Peerage' => a.peerage, 'IsAlias' => bool (ka.name !== a.name), 'CountsAs' => ProtegePeerageLabels()[peerage]['one'], 'Allowed' => bool, 'Reason' => string ('' when allowed)]`.
- Source: `SELECT ka.kingdomaward_id, ka.award_id, ka.name, a.name AS award_name, a.peerage FROM ork_kingdomaward ka JOIN ork_award a ON a.award_id = ka.award_id WHERE ka.kingdom_id = {associate kingdom} AND ka.is_title = 1 AND a.peerage IN ({BeltlineSelfServiceRanks literals})`, ordered by matrix position then non-alias first then `ka.name`. Lord's Page titles never appear.
- The sponsor is the viewer when `$otherIs = 'associate'` and the named player when `$otherIs = 'peer'`; eligibility is evaluated for **that** sponsor in both cases.
- Every self-service rank is listed (not silently hidden): `Allowed = false` with `Reason` = `Award::BeltlineSponsorIneligibleText(peerage, SponsorPersona)` when the sponsor cannot give it.
- When the sponsor can give **no** rank (`sponsorRanks()` empty), `Blocked` = `"{SponsorPersona} has no Knight, Squire, Person-at-Arms or Paragon award on record, so they can't take an associate here. A kingdom officer can record an association for you."` and `Titles = []`.

### 6.6 `confirm()`

One `transaction()`:
1. `SELECT ... FROM ork_beltline_request WHERE beltline_request_id = {id} FOR UPDATE`. Missing → 1 `not_found` (`That request no longer exists.`).
2. `$uid` not sponsor_id/associate_id → 3 `not_yours` (`That request isn't addressed to you.`). `$uid === requested_by_id` → 3 `not_yours` (`{Persona} has to confirm this request, not you.`).
3. `status ≠ 'pending'` or `expires_at <= NOW()` → 1 `not_open` (`This request is no longer open.`).
4. Either party `is_legend = 1` → 1 `not_open`.
5. Re-validate title (check 7, against the associate's **current** kingdom is NOT required — validate only that ka exists, `ka.award_id = request.award_id`, `ka.is_title = 1`, peerage in `BeltlineSelfServiceRanks()`) → `bad_title`; re-check sponsor eligibility (the sponsor may have lost the qualifying award, e.g. it was revoked) → 1 `sponsor_not_eligible` with error `"{SponsorPersona} no longer has an award on record that lets them take a {RankOne}, so this can't be confirmed. A kingdom officer can record it."`. The request stays `pending` (rolled back) so it can still be declined/withdrawn or expire.
6. Existing active matching award row (check 11 query) → link its `awards_id` (idempotent: officer recorded it meanwhile). Else INSERT the §4.3 row; `SELECT LAST_INSERT_ID() AS id`; 0 → throw.
7. `UPDATE ork_beltline_request SET status='confirmed', pending_key=NULL, awards_id=:aid, resolved_at=NOW(), resolved_by_id=:uid WHERE beltline_request_id=:id`.

After commit, each in its own `try/catch (Throwable)` that only `error_log`s: `Ork3::$Lib->dangeraudit->audit('Beltline::confirm', ['by_whom_id' => $uid, 'RequestId' => $id], 'Player', $associateId, null, $awardRowArray)`; `(new Notification())->Retire($notificationId)`; `AddWithId($requesterId, 'beltline_confirmed', ...)`; `Ork3::$Lib->player->bustPlayerProfileCaches()` for sponsor and associate. Return the Association row from the confirmer's side (`OtherIs = 'peer'` with PeerRow if the confirmer is the associate, else `'associate'` with AssocRow).

### 6.7 `decline()` / `withdraw()`

Transaction with the row lock as in §6.6 steps 1–3. Decline: actor must be the responder (else 3 `not_yours`). Withdraw: actor must be `requested_by_id` (else 3 `not_yours`, `Only the person who sent a request can withdraw it.`). Expired-but-pending rows are still withdrawable/declinable (no harm). UPDATE status (`declined`/`withdrawn`), `pending_key = NULL`, `resolved_at`, `resolved_by_id = $uid`. After commit: Retire notice; decline also sends `beltline_declined` to the requester.

### 6.8 `end()`

Transaction:
1. `SELECT ma.awards_id, ma.mundane_id, ma.given_by_id, ma.revoked, ma.kingdomaward_id, ma.award_id, ma.date, ma.note, COALESCE(NULLIF(ma.custom_name,''), ka.name, a.name) AS title_name, {sqlProtegePeerage} AS peerage, ({sqlProtegePredicate}) AS is_assoc FROM ork_awards ma JOIN ork_award a … LEFT JOIN ork_award alias … LEFT JOIN ork_kingdomaward ka … WHERE ma.awards_id = {id} FOR UPDATE`.
2. Missing → 1 `not_found` (`That association no longer exists.`). `revoked = 1` → 1 `already_ended` (`That association has already ended.`). `is_assoc = 0` → 1 `not_association` (`That is not a beltline association.`). `$uid` ∉ {mundane_id, given_by_id} or `given_by_id = 0` → 3 `not_yours`. Either party `Legend::isLegend()` → 3 `legend` (`Legend::REFUSED`). Any of the five protégé peerages may be ended (Lord's Page included); eligibility (§7.1) is **not** checked on end.
3. Side: `$uid === mundane_id` → `recipient`, reason `RELINQUISHED_REASON`; else `sponsor`, reason `RELEASED_REASON`. `UPDATE ork_awards SET stripped_from = mundane_id, mundane_id = 0, revoked = 1, revoked_at = CURDATE(), revocation = :reason, revoked_by_id = :uid WHERE awards_id = {id}` — exactly the officer revoke pattern (`Player::revoke_award`) with a self-service reason. Who = `revoked_by_id`, when = `revoked_at`, plus the danger-audit row.

After commit: audit `('Beltline::end', ['by_whom_id' => $uid, 'AwardsId' => $id, 'Side' => $side, 'Reason' => $reason], 'Player', $associateId, $priorRow, null)`; bust both caches; `beltline_relinquished` (recipient ended it) or `beltline_released` (sponsor ended it) to the other party. The row then shows in the officer Revoked Titles list with its reason; officers restore it with the existing Reactivate (`Player::ReactivateAward`), which clears `revocation`.

**Explorers and revoked links (decision):** a Relinquished/Released row is a revocation like any other, so — exactly as every reader already filters `(ma.revoked = 0 OR ma.revoked IS NULL)` — it is **excluded** from the Knight and Paragon Beltline Explorers, the profile Peers/Associates cards, My Beltline, the timeline, the API and reports. It is **included** only in the officer Revoked Titles list (with reason), which is the restore path. Active links are never touched by promotions, so the explorer shows the full historical chain (a Knight who was once a Squire still appears as Squire to their Knight *and* as a Knight with their own Squires).

### 6.9 `sweep()` (private) and `onMerge()`

`private static function sweep(int $uid): void` — in a transaction: `SELECT r.beltline_request_id, r.requested_by_id, r.sponsor_id, r.associate_id, r.notification_id, r.kingdomaward_id FROM ork_beltline_request r JOIN ork_mundane s ON s.mundane_id = r.sponsor_id JOIN ork_mundane a ON a.mundane_id = r.associate_id WHERE r.status = 'pending' AND (r.sponsor_id = {uid} OR r.associate_id = {uid}) AND (r.expires_at <= NOW() OR s.is_legend = 1 OR a.is_legend = 1) FOR UPDATE`; UPDATE those ids `status='expired', pending_key=NULL, resolved_at=NOW(), resolved_by_id=NULL`. After commit, per row: Retire notice; `beltline_expired` to requester (Notification skips Legends itself). Exceptions are swallowed (logged).

`onMerge(int $fromId, int $toId): bool` — returns true at once if `!tableReady()`. Collect `notification_id`s of pending rows involving `$fromId`; `UPDATE … SET status='withdrawn', pending_key=NULL, resolved_at=NOW(), resolved_by_id={toId} WHERE status='pending' AND (sponsor_id={from} OR associate_id={from})`; then four UPDATEs re-pointing `sponsor_id`, `associate_id`, `requested_by_id`, `resolved_by_id` from `$fromId` to `$toId`. Any `ExecuteChecked` false → return false. Retire collected notices; return true. Called by `Player::MergePlayer` right after its `$_rehome` loop: `if (!Beltline::onMerge($_lf, $_lt)) { return ProcessingError('The merge was stopped before the player was removed: beltline requests could not be moved.'); }`.

---

## 7. Shared SQL helpers on `Award` (`system/lib/ork3/class.Award.php`)

All `public static`, first parameter never `$request` (hidden from the gateway even though `Award` is whitelisted).

```php
/** @return array<string, array{one: string, many: string, to: string}> keyed by ProtegePeerages() order */
public static function ProtegePeerageLabels(): array
{
    return [
        'Squire'      => ['one' => 'Squire',         'many' => 'Squires',        'to' => 'Squire to'],
        'Man-At-Arms' => ['one' => 'Person-at-Arms', 'many' => 'People-at-Arms', 'to' => 'Person-at-Arms to'],
        'Lords-Page'  => ['one' => "Lord's Page",    'many' => 'Lords-Pages',    'to' => "Lord's Page to"],
        'Page'        => ['one' => 'Page',           'many' => 'Pages',          'to' => 'Page to'],
        'Apprentice'  => ['one' => 'Apprentice',     'many' => 'Apprentices',    'to' => 'Apprentice to'],
    ];
}

public static function sqlProtegePredicate(string $ma = 'ma', string $a = 'a', string $alias = 'alias', string $ka = 'ka', ?array $peerages = null): string;
public static function sqlProtegePeerage(string $ma = 'ma', string $a = 'a', string $alias = 'alias', string $ka = 'ka', ?array $peerages = null): string;
public static function sqlProtegeOrder(string $ma = 'ma', string $a = 'a', string $alias = 'alias', string $ka = 'ka', ?array $peerages = null): string;
```

- `$peerages` null = all of `ProtegePeerages()`; otherwise it is intersected with `ProtegePeerages()` **keeping canonical order**, and only literals from `ProtegePeerages()` are emitted. Empty after intersection → predicate `'(1 = 0)'`, peerage `'NULL'`, order `'1'`.
- Table alias arguments must match `/^[a-z_][a-z0-9_]*$/i`; otherwise throw `InvalidArgumentException`.
- Let `EFF = COALESCE({alias}.peerage, {a}.peerage)`, `IN = 'Squire','Man-At-Arms',…` (the list), `NAME = LOWER(COALESCE(NULLIF({ma}.custom_name,''), {ka}.name, {a}.name))`, and `WAA = "{NAME} LIKE '%woman%at%arms%'"` — the legacy Woman-at-Arms name match, included **only when `Man-At-Arms` is in the list**.
- **Predicate** (exact): `((EFF IN (IN) AND ({ka}.kingdomaward_id IS NULL OR {ka}.is_title = 1 OR {alias}.award_id IS NOT NULL)) OR WAA)` (without `OR WAA` when excluded). The `is_title` guard stops non-title custom kingdom awards mapped to award 203 ("Kingdom Cryer", "Rainbow Fae", "Chocobo Wrangler", "Apprentice Healer", "Apprentice Walker") from reading as associations (P3). It is deliberately **not** applied to the WAA branch: the 12 local legacy "Woman at Arms" rows sit on kingdom award "Custom Award", `is_title = 0`. An explicit `alias_award_id` (Custom Title aliased to a belt rank, e.g. "Valkyrie-at-Arms" → 14) is an explicit opt-in.
- **Peerage** (exact): `(CASE WHEN EFF IN (IN) THEN EFF WHEN WAA THEN 'Man-At-Arms' ELSE EFF END)` (drop the `WHEN WAA` arm when excluded). Legacy Woman-at-Arms rows (effective peerage `None`) now group under Man-At-Arms instead of a raw "None" heading (F5).
- **Order** (exact): `(CASE {Peerage expr} WHEN 'Squire' THEN 1 WHEN 'Man-At-Arms' THEN 2 … ELSE n+1 END)` following the (intersected) list.

Consumers: `Beltline` (all reads, check 11, `end`, `heldPeerages`), `Player::GetBeltlineForPlayer` (via `Beltline::forPlayer`), the Titles query (§11 #6), `Report::BeltlineData` (Knight: `['Squire','Man-At-Arms','Page','Lords-Page']`; Paragon: `['Apprentice']`).

### 7.1 Sponsor-eligibility matrix (the single source of truth)

```php
/**
 * Self-service beltline pathways: recipient rank => peerages the SPONSOR must
 * currently hold (any one). Lord's Page and every Master/noble path are
 * deliberately absent. Officers recording through the award modal are not bound by this.
 * @return array<string, list<string>>
 */
public static function BeltlineSponsorMatrix(): array
{
    return [
        'Squire'      => ['Knight'],
        'Man-At-Arms' => ['Knight', 'Squire'],
        'Page'        => ['Knight', 'Squire', 'Man-At-Arms'],
        'Apprentice'  => ['Paragon'],
    ];
}

/** @return list<string> ['Squire', 'Man-At-Arms', 'Page', 'Apprentice'] */
public static function BeltlineSelfServiceRanks(): array { return array_keys(self::BeltlineSponsorMatrix()); }

/** Pure: which self-service ranks a sponsor holding $held peerages may give, in matrix order. */
public static function BeltlineSponsorRanksFor(array $held): array;   // array_values(array_filter(ranks, fn ($r) => array_intersect(matrix[$r], $held) !== []))

/** Plain-language refusal for a rank the sponsor can't give. */
public static function BeltlineSponsorIneligibleText(string $rank, string $sponsorPersona): string;
```

`BeltlineSponsorIneligibleText` (exact copy; `{One}` = `ProtegePeerageLabels()[$rank]['one']`; holder names: Knight → "Knight", Squire → "Squire", Man-At-Arms → "Person-at-Arms", Paragon → "Paragon"; joined "A", "A or B", "A, B or C"):

- `"A {One} is taken by a {Holders}. No such award is on record for {Sponsor}, so they can't take one here. A kingdom officer can record it."`
  - Squire → "A Squire is taken by a Knight. …"; Man-At-Arms → "A Person-at-Arms is taken by a Knight or Squire. …"; Page → "A Page is taken by a Knight, Squire or Person-at-Arms. …"; Apprentice → "An Apprentice is taken by a Paragon. …" (use "An" before a vowel sound: Apprentice).
- Unknown rank → `"That title can't be used for this association."`.

**Hold** (server-side, `Beltline::heldPeerages(int $mundaneId): array`, private): the distinct effective peerages, restricted to the matrix's holder set `['Knight', 'Squire', 'Man-At-Arms', 'Paragon']`, of the player's **active** awards:

```sql
SELECT DISTINCT {Award::sqlProtegePeerage()} AS peerage
FROM ork_awards ma JOIN ork_award a ON a.award_id = ma.award_id
LEFT JOIN ork_award alias ON alias.award_id = ma.alias_award_id
LEFT JOIN ork_kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
WHERE ma.mundane_id = {id} AND (ma.revoked = 0 OR ma.revoked IS NULL)
  AND (COALESCE(alias.peerage, a.peerage) IN ('Knight','Paragon') OR {Award::sqlProtegePredicate('ma','a','alias','ka',['Squire','Man-At-Arms'])})
```

So kingdom aliases (Woman-at-Arms, Esquire, Custom Titles aliased to a rank, legacy "Woman at Arms" custom awards) count through the effective peerage; a revoked award does not. Holding Squire means the sponsor is the *recipient* of an active Squire row (they are a Squire). A Squire later knighted still holds the Squire row (links are permanent), so they may give Squire, Man-at-Arms and Page. Master, Lord's Page, Page and Apprentice confer **no** sponsor rights. `sponsorRanks($id) = Award::BeltlineSponsorRanksFor(self::heldPeerages($id))`.

Pathway table (✓ allowed self-service, ✗ refused with `sponsor_not_eligible` or, for Lord's Page, `bad_title`):

| Sponsor holds ↓ / recipient rank → | Squire | Man-at-Arms | Page | Lord's Page | Apprentice |
|---|---|---|---|---|---|
| Knight | ✓ | ✓ | ✓ | ✗ | ✗ |
| Squire | ✗ | ✓ | ✓ | ✗ | ✗ |
| Man-at-Arms | ✗ | ✗ | ✓ | ✗ | ✗ |
| Page / Lord's Page / Apprentice | ✗ | ✗ | ✗ | ✗ | ✗ |
| Paragon | ✗ | ✗ | ✗ | ✗ | ✓ |
| Master / noble title / nothing | ✗ | ✗ | ✗ | ✗ | ✗ |

---

## 8. Model, controllers, AJAX contract

### 8.1 `orkui/model/model.Beltline.php`

```php
class Model_Beltline extends Model
{
    public function for_player(int $mundaneId): array { return Beltline::forPlayer($mundaneId); }
    public function pending_for(int $uid): array { return Beltline::pendingFor($uid); }
    public function options(int $uid, string $otherIs, int $otherId): array { return Beltline::options($uid, $otherIs, $otherId); }
    public function request(int $uid, string $otherIs, int $otherId, int $kingdomAwardId, string $date, string $note): array { return Beltline::request($uid, $otherIs, $otherId, $kingdomAwardId, $date, $note); }
    public function confirm(int $uid, int $requestId): array { return Beltline::confirm($uid, $requestId); }
    public function decline(int $uid, int $requestId): array { return Beltline::decline($uid, $requestId); }
    public function withdraw(int $uid, int $requestId): array { return Beltline::withdraw($uid, $requestId); }
    public function end(int $uid, int $awardsId): array { return Beltline::end($uid, $awardsId); }
    public function holds_peerage(int $mundaneId, string $peerage): bool { return Beltline::holdsPeerage($mundaneId, $peerage); }
    public function sponsor_ranks(int $mundaneId): array { return Beltline::sponsorRanks($mundaneId); }
    public function guidance(): string { return Beltline::KINGDOM_GUIDANCE; }
    public function labels(): array { return Award::ProtegePeerageLabels(); }
    public function peerages(): array { return Award::ProtegePeerages(); }
}
```

### 8.2 `orkui/controller/controller.BeltlineAjax.php`

`class Controller_BeltlineAjax extends Controller`; constructor `parent::__construct($call, $id); $this->load_model('Beltline');`. Private helpers copied from `Controller_LegendAjax` verbatim: `requireLogin(): int`, `requirePost(): int`, `sameOrigin(array $server): bool`, `jsonOut(array $payload): void`; plus `idArg($p): int` (`ctype_digit((string) $p) ? (int) $p : 0`), `field(string $k): string` (`$_POST[$k]` if string else `''`; for GET routes `$_GET`), and an `envelope(array $r, array $extra)` that on failure emits `{status, error, code}` plus `requestId` when `$r['RequestId']` is set.

| Route (`index.php?Route=…`) | HTTP | Input | Success JSON |
|---|---|---|---|
| `BeltlineAjax/options` | GET (requireLogin) | `&OtherIs=associate\|peer&OtherId=<int>` | `{"status":0,"other":{MundaneId,Persona},"sponsor":{…},"associate":{…},"titles":[Title…],"blocked":null\|"text"}` |
| `BeltlineAjax/request` | POST | `OtherIs`, `OtherId`, `KingdomAwardId`, `Date` (`Y-m-d`), `Note` | `{"status":0,"request":PendingRow}` |
| `BeltlineAjax/confirm/{requestId}` | POST | — | `{"status":0,"requestId":n,"otherIs":"peer"\|"associate","association":PeerRow\|AssocRow}` |
| `BeltlineAjax/decline/{requestId}` | POST | — | `{"status":0,"requestId":n}` |
| `BeltlineAjax/withdraw/{requestId}` | POST | — | `{"status":0,"requestId":n}` |
| `BeltlineAjax/end/{awardsId}` | POST | — | `{"status":0,"awardsId":n,"side":"recipient"\|"sponsor","reason":"Relinquished by recipient"\|"Released by sponsor"}` |

Errors: `{"status":1|3|5,"error":"…","code":"…"}` (+ `"requestId":n` for `incoming_exists`). Transport-level refusals from the helpers: not logged in → `{"status":5,"error":"Not logged in"}`; not POST → `{"status":1,"error":"This request must be a POST."}`; foreign Origin/Referer → `{"status":3,"error":"This request came from another site."}` (these have no `code`; the UI treats a missing code as generic). Inner row keys stay PascalCase exactly as the domain returns them (LegendAjax convention). The actor is always `(int) $this->session->user_id`; no route accepts an actor id.

### 8.3 `orkui/controller/controller.Player.php` (`profile()`)

- At the notifications block (≈line 360): inside `if ($uid > 0 && $uid === (int)$id)`, **before** `get_for_user`, add `$this->load_model('Beltline'); $this->data['BeltlinePending'] = $this->Beltline->pending_for($uid);` (the sweep may create `beltline_expired` notices, which must show in the same render). Outside the `if`, default `$this->data['BeltlinePending'] = ['Incoming' => [], 'Outgoing' => []];` (set the default before the `if`).
- Replace the whole `if ($uid === (int)$id) { … }` raw-SQL block after `$this->data['BeltlineAssociates'] = $beltline['Associates'];` with:

```php
        $this->load_model('Beltline');
        $this->data['BeltlineLabels']   = $this->Beltline->labels();
        $this->data['ProtegePeerages']  = $this->Beltline->peerages();
        $this->data['BeltlineGuidance'] = $this->Beltline->guidance();
        $this->data['MyBeltline']       = ['Peers' => [], 'Associates' => []];
        $this->data['BeltlineMyRanks']  = [];
        if ($uid > 0 && $uid === (int)$id) {
            $this->data['MyBeltline']      = $this->Beltline->for_player($uid);
            $this->data['BeltlineMyRanks'] = $this->Beltline->sponsor_ranks($uid);
        }
```

- `MySponsors`, `MyAssociates` (controller data key) and `BeltlineTitleOptions` are no longer set. Public `BeltlinePeers`/`BeltlineAssociates` still come from `get_beltline_for_player` (gate unchanged).

### 8.4 `orkui/controller/controller.PlayerAjax.php`

Delete the three branches `beltline_playersearch`, `beltline_take`, `beltline_end`: from the line `} elseif ($action === 'beltline_playersearch') {` up to (not including) `} elseif ($action === 'removeimage') {`. Nothing else changes.

### 8.5 Player search

No new endpoint. The Add modal calls `ParkAjax/park/{PnConfig.parkId}/playersearch&scope=all&prioritize=1&include_inactive=1&q=<term>` (own profile, so `PnConfig.parkId` is the viewer's park). Legends and suspended players are hidden by omission of `include_legend` / `include_suspended`. Response: JSON array of `{MundaneId, Persona, KAbbr, PAbbr, Active, Suspended, Legend, …}`. The client filters out `MundaneId === PnConfig.playerId`. This is a sixth deliberate global player search (alongside award "Given By", Unit member add, Officer History holder, API key owner, IMP member grant).

---

## 9. Notifications

### 9.1 Lib additions (`class.Notification.php`)

```php
/** Insert one notification and return its id; 0 when the target is invalid, a Legend, or the write failed. */
public function AddWithId($mundaneId, $type, $message, $link = null): int
/** Unchanged contract: 1 on insert, 0 otherwise. Court sums this value. */
public function Add($mundaneId, $type, $message, $link = null)   // body: return $this->AddWithId($mundaneId, $type, $message, $link) > 0 ? 1 : 0;
/** Dismiss by id with no owner check. Domain code only (a resolved beltline request retires its notice). */
public function Retire($notificationId): void
```

`AddWithId`: `(int)` id; `<= 0` or `Legend::isLegend()` → 0; `$this->db->Clear()`; bind `:type` (`mb_substr($type,0,40)`), `:message` (`mb_substr($message,0,400)`), `:link` (or literal `NULL` when empty); `ExecuteChecked('INSERT INTO ' . DB_PREFIX . 'notification (mundane_id, type, message, link, created_at) VALUES (' . $id . ', :type, :message, ' . ($link ? ':link' : 'NULL') . ', NOW())')`; false → 0; then Clear + `DataSet('SELECT LAST_INSERT_ID() AS id')` + `Next()` → `(int)`. `Retire`: `(int)`; `<= 0` → return; `UPDATE … SET dismissed_at = NOW() WHERE notification_id = {id} AND dismissed_at IS NULL`.

### 9.2 Types and copy (built by `Beltline::noticeText()`)

`$p` keys: `Sponsor`, `Associate`, `Other` (personas, each `mb_substr(…, 0, 80)`), `Title` (TitleName), `Since` (`date('M Y', strtotime(start_date))`), `AskedBy` (`'sponsor'|'associate'`).

| Type | To | Message |
|---|---|---|
| `beltline_request` (AskedBy sponsor) | associate | `{Sponsor} has named you as their {Title} (since {Since}). Confirm or decline on your My Beltline card.` |
| `beltline_request` (AskedBy associate) | sponsor | `{Associate} has named you as the peer they serve as {Title} (since {Since}). Confirm or decline on your My Beltline card.` |
| `beltline_confirmed` | requester | `{Other} confirmed your beltline request. {Associate} is now recorded as {Title} to {Sponsor}.` |
| `beltline_declined` | requester | `{Other} declined your beltline request ({Title}).` |
| `beltline_expired` | requester | `Your beltline request to {Other} ({Title}) expired without an answer. You can send it again.` |
| `beltline_relinquished` | sponsor | `{Associate} relinquished their {Title} belt to you. It is recorded as a revocation; a park or kingdom officer can restore it.` |
| `beltline_released` | associate | `{Sponsor} released you as their {Title}. It is recorded as a revocation; a park or kingdom officer can restore it.` |

Link on every notice: `(defined('UIR') ? UIR : '') . 'Player/profile/' . $recipientId` (the recipient's own profile). The note never goes into a notification. Unknown `$type` → `''`.

### 9.3 Rendering (in `Playernew_index.tpl` notification loop)

- Before the loop: `$pnaBlByNid = []; foreach (($BeltlinePending['Incoming'] ?? []) as $_r) { if ((int)$_r['NotificationId'] > 0) $pnaBlByNid[(int)$_r['NotificationId']] = $_r; }` and `$pnaNotifIcons = ['beltline_request' => 'fa-link', 'beltline_confirmed' => 'fa-link', 'beltline_declined' => 'fa-link-slash', 'beltline_expired' => 'fa-hourglass-end', 'beltline_relinquished' => 'fa-link-slash', 'beltline_released' => 'fa-link-slash'];`.
- Icon: `fas <?= $pnaNotifIcons[$n['type']] ?? 'fa-award' ?> pna-notif-icon` with `aria-hidden="true"`.
- When `$n['type'] === 'beltline_request'` and `isset($pnaBlByNid[$nid])`: add class `pna-notif-actionable` to the `<li>` (keeps a highlight while pending, independent of read state) and, after the message, render:

```html
<div class="pna-notif-actions">
  <button type="button" class="pn-bl-btn pn-bl-btn-confirm" data-bl-action="confirm" data-request-id="{RequestId}" aria-label="Confirm {OtherPersona} as your {peer|associate}"><i class="fas fa-check" aria-hidden="true"></i> Confirm</button>
  <button type="button" class="pn-bl-btn pn-bl-btn-decline" data-bl-action="decline" data-request-id="{RequestId}" aria-label="Decline {OtherPersona}'s request"><i class="fas fa-xmark" aria-hidden="true"></i> Decline</button>
</div>
```

  ("your peer" when the request row's `OtherIs` is `peer`, else "your associate"). All personas `htmlspecialchars`.
- Without a live map entry the item is plain text as today. Dismiss/Clear all hide only the nudge; the request stays on the card.

---

## 10. UI

### 10.1 Files

- `orkui/template/revised-frontend/_beltline_card.tpl` — the My Beltline card (own profile only; rendered by the include at the old card's spot in the My Amtgard feed).
- `orkui/template/revised-frontend/_beltline_modals.tpl` — Add modal and the Relinquish/Release modal (included where the old Take/End modals were, ≈4674–4760).
- `orkui/template/revised-frontend/_beltline_assets.tpl` — one `<style>` block + one `<script>` block, plus `<script>window.PnBeltline = {...}</script>` config. Included immediately after the `</script>` that closes the script block which contained the old beltline IIFE (≈line 9278). All three partials start with `<?php if (empty($isOwnProfile)) return; ?>`.
- All three are plain PHP (not Smarty). Every dynamic string is `htmlspecialchars`'d in PHP or set via `textContent` in JS.

`window.PnBeltline` (JSON-encoded in `_beltline_assets.tpl`):

```js
window.PnBeltline = {
  uir: <?= json_encode(UIR) ?>,
  playerId: <?= (int)$Player['MundaneId'] ?>,
  parkId: <?= (int)($Player['ParkId'] ?? 0) ?>,
  labels: <?= json_encode($BeltlineLabels ?? []) ?>,        // Award::ProtegePeerageLabels()
  peerages: <?= json_encode($ProtegePeerages ?? []) ?>,     // Award::ProtegePeerages()
  myRanks: <?= json_encode($BeltlineMyRanks ?? []) ?>       // Beltline::sponsorRanks(viewer): ranks the viewer may give
};
```

The JS IIFE starts `if (!window.PnConfig || !PnConfig.isOwnProfile || !window.PnBeltline) return;` (PnConfig flag guard, not `getElementById`).

### 10.2 My Beltline card (always shown on own profile, My Amtgard tab)

```
┌ 🔗 My Beltline ────────────────────────────────────────────────────────────┐
│ Waiting for you (2)                                                         │
│   Sir Alric names you as their Squire · since May 2019                      │
│   “Taken at Spring War”                              [✓ Confirm] [✕ Decline]│
├───────────────────────────────────┬─────────────────────────────────────────┤
│ MY PEERS           [+ Add a peer] │ MY ASSOCIATES       [+ Add an associate]│
│ Squire to                         │ Squires                                 │
│  Sir Alric · Since May 2019       │  Jayne · Since Mar 2022                 │
│                      [Relinquish] │                               [Release] │
│ Apprentice to                     │ Apprentices                             │
│  ⧗ Dame Wren · Awaiting their     │  ⧗ Riven · Awaiting their confirmation  │
│    confirmation · sent 3 days ago │    · sent today              [Withdraw] │
│                        [Withdraw] │                                         │
└───────────────────────────────────┴─────────────────────────────────────────┘
<div id="pn-bl-live" class="pn-bl-sr" aria-live="polite"></div>
```

Markup contract (ids/classes the JS relies on):

| Element | Selector |
|---|---|
| card | `section#pn-bl-card.pna-card.pn-bl-card` with `aria-labelledby="pn-bl-title"`, title `h3#pn-bl-title` |
| live region | `#pn-bl-live` (visually hidden class `pn-bl-sr`) |
| incoming band | `#pn-bl-incoming` (omitted entirely when no incoming), count `#pn-bl-incoming-count`, list `ul#pn-bl-incoming-list` of `li.pn-bl-incoming-row[data-request-id]` |
| columns | `#pn-bl-col-peers`, `#pn-bl-col-associates` (each `.pn-bl-col`), heading `.pn-bl-col-title` ("My Peers" / "My Associates") |
| add buttons | `button.pn-bl-add[data-bl-action="add"][data-direction="peer"]` ("Add a peer", always shown) / `[data-direction="associate"]` ("Add an associate"; shown only when `PnBeltline.myRanks` is non-empty — otherwise a one-line `p.pn-bl-hint` "Knights, Squires, People-at-Arms and Paragons can add associates here." replaces it) |
| group | `.pn-bl-group[data-peerage="Squire"]` containing heading `.pn-bl-group-title` (`labels[p].to` in Peers, `labels[p].many` in Associates) and `ul.pn-bl-list` |
| confirmed row | `li.pn-bl-row[data-awards-id]` → link `a.pn-bl-name` to `Player/profile/{id}`, `span.pn-bl-title` (TitleName), `span.pn-bl-since` ("Since M Y"; omitted for 0000-00-00), and in My Peers `button.pn-bl-btn.pn-bl-btn-end[data-bl-action="relinquish"][data-awards-id][data-persona][data-title]` labelled "Relinquish" (`aria-label="Relinquish your {Title} belt to {Persona}"`), in My Associates `button.pn-bl-btn.pn-bl-btn-end[data-bl-action="release"][…]` labelled "Release" (`aria-label="Release {Persona} as your {Title}"`). Shown on every confirmed row, Lord's Page included |
| pending row | `li.pn-bl-row.pn-bl-row-pending[data-request-id]` → `i.fas.fa-hourglass-half` + persona + "Awaiting their confirmation · sent {relative}" + `button.pn-bl-btn.pn-bl-btn-withdraw[data-bl-action="withdraw"][data-request-id]` |
| empty column | `p.pn-bl-empty` "None on record yet." (rendered when a column has no confirmed and no pending rows; JS toggles it) |

- Groups render in `ProtegePeerages()` order; only groups with rows render. Confirmed rows come from `$MyBeltline`, pending outgoing from `$BeltlinePending['Outgoing']` placed in the column it would join (`OtherIs = 'peer'` → My Peers; `'associate'` → My Associates) and the group for its `Peerage`.
- Incoming row text: `OtherIs = 'peer'` (they are the sponsor) → "{Other} names you as their {TitleName} · since {M Y}"; `OtherIs = 'associate'` → "{Other} names you as the peer they serve as {TitleName} · since {M Y}". Note (if non-empty) on a second line in quotes. Buttons identical to §9.3.
- Relative time for "sent …": PHP `pnaRelTime($CreatedAt)` (already defined in the template).

### 10.3 Add modal (`#pn-bl-add-overlay.pn-overlay`, `role="dialog" aria-modal="true" aria-labelledby="pn-bl-add-title"`)

1. Direction radio group `fieldset` + `legend` "Who are they to you?": `input[name="pn-bl-direction"][value="associate"]` "They are my associate (I took them)" and `[value="peer"]` "They are my peer (they took me)". Preset from the clicked add button. Changing direction re-runs `options` if a person is picked.
2. Person: `input#pn-bl-person` (type text, `autocomplete="off"`, `role="combobox"`, `aria-controls="pn-bl-person-results"`, `aria-expanded`), hidden `#pn-bl-person-id`, results `div#pn-bl-person-results.kn-ac-results` (`role="listbox"`), items `div.kn-ac-item[data-id][data-name]` `role="option"` with persona + `(KAbbr:PAbbr)` + "(Inactive)" pill when `Active === 0`. Min 2 chars, 250 ms debounce, `AbortController` for stale requests, positioned with `tnPositionAcFixed(input, results)` (guarded `typeof tnPositionAcFixed === 'function'`), opened with class `kn-ac-open`. Arrow keys/Enter/Escape navigate.
3. On pick: GET `BeltlineAjax/options&OtherIs=…&OtherId=…`. `blocked` non-null → show it in the banner, disable submit, empty titles. Else render `#pn-bl-titles` as a radio list `input[name="pn-bl-title"][value=KingdomAwardId]` grouped by peerage (Squire, Man-at-Arms, Page, Apprentice — Lord's Page never appears); label = `Label` + (IsAlias ? ` (counts as {CountsAs})` : ''). The server evaluates the **sponsor** for the chosen direction (the viewer when "They are my associate", the named person when "They are my peer"), so the list only enables ranks that sponsor can give. `Allowed === false` → input `disabled`, wrapper `.pn-bl-title-disabled` with `data-tip="{Reason}"` and the reason also as visible small text (`.pn-bl-title-reason`) for touch/screen readers (plain-language copy from §7.1, never silently hidden).
4. Start date `input#pn-bl-date` with Flatpickr (`dateFormat: 'Y-m-d'`, `altInput: true`, `altFormat: 'F j, Y'`, `minDate: '1983-01-01'`, `maxDate: 'today'`), required.
5. Note `textarea#pn-bl-note` `maxlength="400"`, counter `#pn-bl-note-count` ("0 / 400").
6. Consent line `p#pn-bl-add-consent`: "{Persona} will be asked to confirm. Nothing shows on either profile until they do." (filled when a person is picked).
7. **Kingdom-guidance note (product-owner requirement, verbatim, always visible):** directly above the button row, render
   ```html
   <div class="pn-bl-guidance" id="pn-bl-guidance" role="note"><i class="fas fa-circle-info" aria-hidden="true"></i><p><?= htmlspecialchars($BeltlineGuidance ?? '') ?></p></div>
   ```
   where `$BeltlineGuidance` = `Beltline::KINGDOM_GUIDANCE`:
   ```php
   /** Shown verbatim wherever a player creates a self-association request (owner wording, incl. "permissable"). */
   public const KINGDOM_GUIDANCE = "Every kingdom has different traditions or guidelines on which associations are permissable. Your kingdom may not allow At-Arms to take Pages, for example. Ensure you are following your kingdom's standards for belted association.";
   ```
   It is one constant rendered in one place: the single Add modal serves **both** directions ("They are my associate" and "They are my peer"), so the note shows identically for both and is never toggled by the direction radios, never collapsed, never a tooltip. Any future request-creating screen must render the same constant. Style: light informational note — light `background:#ebf8ff; border:1px solid #bee3f8; color:#2c5282;` icon `#3182ce`; dark `background: rgba(66,153,225,.12); border-color: rgba(66,153,225,.35); color: var(--ork-text);` icon `#63b3ed`; `font-size:13px; line-height:1.45; padding:10px 12px; border-radius:6px; display:flex; gap:8px;` text wraps normally on mobile (no `white-space: nowrap`, no truncation).
8. Banner `div#pn-bl-add-banner` (`role="alert"`, hidden when empty). Buttons: `#pn-bl-add-cancel` "Cancel", `#pn-bl-add-submit` "Send request" (disabled until person + title + date). Close `#pn-bl-add-close` (`aria-label="Close"`).

Submit → POST `BeltlineAjax/request`. Success: close modal, insert pending row into the right column/group, focus back to the add button that opened it, live region "Request sent to {Persona}." Error codes → banner text from `error`; for `incoming_exists` the banner also shows a `button[data-bl-action="confirm"][data-request-id={requestId}]` "Confirm theirs" which, on success, closes the modal.

### 10.4 Relinquish / Release modal (`#pn-bl-end-overlay`, same dialog attributes, `aria-labelledby="pn-bl-end-title"`)

One modal, two wordings, chosen by the clicked button's `data-bl-action`:

| | Relinquish (from My Peers; viewer is the recipient) | Release (from My Associates; viewer is the sponsor) |
|---|---|---|
| Title `#pn-bl-end-title` | "Relinquish your belt" | "Release your associate" |
| Sentence `#pn-bl-end-sentence` | "Relinquish your **{Title}** belt to **{Persona}**?" | "Release **{Persona}** as your **{Title}**?" |
| Note `#pn-bl-end-note` | "This is recorded as a revocation, with your name and today's date. It comes off both profiles and the Beltline Explorer, and {Persona} will be told. A park or kingdom officer can restore it." | same text |
| Confirm button `#pn-bl-end-confirm` | "Relinquish" | "Release" |

- No "elevation" warning: promotions never affect a link, so there is nothing to warn about.
- Build sentences with DOM nodes (`<strong>` + `textContent`), never innerHTML with personas.
- Banner `#pn-bl-end-banner`; buttons `#pn-bl-end-cancel` ("Cancel", focused first), `#pn-bl-end-confirm` (danger style), close `#pn-bl-end-close`. Both actions POST `BeltlineAjax/end/{awardsId}`; the server derives the side and reason.
- Success: remove the row (fade, skipped under `prefers-reduced-motion`), re-evaluate empty state, live region "Relinquished." / "Released."

### 10.5 Shared JS behaviour (`_beltline_assets.tpl`)

- One delegated `document.addEventListener('click', …)` on `[data-bl-action]` handling `add`, `confirm`, `decline`, `withdraw`, `relinquish`, `release` — so the notification buttons (§9.3) and card buttons share code.
- `confirm`/`decline`/`withdraw` are single clicks (no modal, no native dialogs). Disable the clicked button and its sibling during the request. On success:
  - **confirm**: remove every `[data-request-id=X]` row/notification action; the notification `li` gets its actions replaced by `span.pna-notif-result` "Confirmed." and loses `pna-notif-actionable`; insert the returned `association` as a confirmed row into My Peers (`otherIs === 'peer'`) or My Associates; decrement/remove the incoming band; live "Confirmed {Persona}.".
  - **decline**: same removal; result text "Declined."; live "Declined.".
  - **withdraw**: remove the pending row; live "Request withdrawn.".
- Error `code === 'not_open'` or `'not_found'`: replace the actions with "This request is no longer open." and remove the card row. Network failure (fetch rejects or non-JSON): banner/inline text "That didn't go through. Please try again." and re-enable buttons.
- POST helper: `fetch(url, {method: 'POST', body: FormData, credentials: 'same-origin'})`. URLs: `PnBeltline.uir + 'BeltlineAjax/confirm/' + id` etc.
- Modals: open adds `pn-open` to the overlay, stores `document.activeElement`, moves focus to the first field; Escape and the backdrop click close; close restores focus. Tab focus stays inside the open dialog (simple first/last trap).
- No `alert`, `confirm`, `prompt`, `tnConfirm`.

### 10.6 States

| State | Behaviour |
|---|---|
| Nothing on record, nothing pending | Each column shows "None on record yet." with its add button |
| Request sent | Modal closes; pending row appears; focus returns to the add button |
| `already_recorded` / `already_pending` / `cooldown` / `limit_pending` / `limit_daily` / `bad_date` / `note_too_long` / `bad_title` / `sponsor_not_eligible` / `unavailable` | Banner in the Add modal with the server `error` text |
| `incoming_exists` | Banner text + "Confirm theirs" button |
| Sponsor not eligible for a rank | That rank's option disabled with tip + visible plain-language reason (§7.1); server returns the same text if forced |
| Sponsor eligible for no rank | `blocked` banner; submit disabled |
| Confirm after the sponsor lost the qualifying award | Inline error from `confirm` (`sponsor_not_eligible`); buttons re-enable so Decline still works |
| Confirm on a closed request | "This request is no longer open." inline; buttons go |
| Network failure | "That didn't go through. Please try again." Buttons re-enable |
| Table not deployed | Card renders confirmed rows; pending lists empty; Send returns `save_failed` text |

### 10.7 Styling, dark mode, mobile, a11y

- New classes: `pn-bl-card`, `pn-bl-sr`, `pn-bl-incoming`, `pn-bl-incoming-row`, `pn-bl-col`, `pn-bl-col-title`, `pn-bl-add`, `pn-bl-group`, `pn-bl-group-title`, `pn-bl-list`, `pn-bl-row`, `pn-bl-row-pending`, `pn-bl-name`, `pn-bl-title`, `pn-bl-since`, `pn-bl-empty`, `pn-bl-btn`, `pn-bl-btn-confirm`, `pn-bl-btn-decline`, `pn-bl-btn-withdraw`, `pn-bl-btn-end`, `pn-bl-direction`, `pn-bl-title-option`, `pn-bl-title-disabled`, `pn-bl-title-reason`, `pn-bl-banner`, `pna-notif-actions`, `pna-notif-actionable`, `pna-notif-result`. Each gets an `html[data-theme="dark"]` rule using `--ork-*` variables (`--ork-card-bg`, `--ork-bg-secondary`, `--ork-border`, `--ork-text`, `--ork-text-secondary`, `--ork-text-muted`).
- Pending rows: dashed left border + hourglass icon + the words "Awaiting their confirmation" (not colour alone).
- Headings inside the card use classes on `h3`/`div` and set `font-size`, `color`, `margin` explicitly (global `orkui.css` h1–h6 rules otherwise win); verify computed styles in both themes.
- Columns stack below 700px; at ≤480px request rows wrap with buttons full-width below the text; `.pna-notif-item` gets `flex-wrap: wrap` and `.pna-notif-actions` takes `flex-basis: 100%` at ≤480px; tap targets ≥40px tall (`min-height: 40px` on `.pn-bl-btn`, `.pn-bl-add`).
- Tooltips via `data-tip` only (never `title`). Icons FontAwesome 7 class names (`fa-link`, `fa-link-slash`, `fa-hourglass-half`, `fa-hourglass-end`, `fa-check`, `fa-xmark`, `fa-plus`).
- New classes `pn-bl-hint` and `pn-bl-guidance` too (dark rules included).
- Remove from `Playernew_index.tpl`: the old `.pn-beltline-*` CSS (≈462–559), old card, old modals, old JS IIFE incl. `pnFixedAcPosition`, `PnConfig.beltlineTitleOptions`, the unused `$_blPeerageLabels`. Remove `PnConfig.sessionUserId` only if a grep shows its only uses were the deleted beltline JS.

### 10.8 Nav pending dot (separate, droppable chunk; Q8)

Server-rendered on every page load for a signed-in viewer; no polling, no JS fetch. The owner notes My Amtgard is already the default landing tab on one's own profile, so this is a small nudge only and can be dropped without affecting anything else.

- `system/lib/ork3/nav_view_helpers.php`: add
  ```php
  if (!function_exists('nav_attention_count')) {
      /** Beltline requests waiting on this player + their unread notifications. 0 on any failure. */
      function nav_attention_count(int $mundaneId): int
      {
          if ($mundaneId <= 0) { return 0; }
          try {
              return Beltline::pendingIncomingCount($mundaneId) + (int) (new Notification())->CountUnread($mundaneId);
          } catch (Throwable $e) {
              return 0;
          }
      }
  }
  ```
- `Beltline::pendingIncomingCount` SQL (two index-backed counts, no sweep): `SELECT (SELECT COUNT(*) FROM ork_beltline_request WHERE sponsor_id = {u} AND requested_by_id <> {u} AND status = 'pending' AND expires_at > NOW()) + (SELECT COUNT(*) FROM ork_beltline_request WHERE associate_id = {u} AND requested_by_id <> {u} AND status = 'pending' AND expires_at > NOW()) AS n`.
- `orkui/template/default/default.theme` (the global nav; editing an existing element, not adding an entry point): after `$__navPersona = …` add `$__navAttention = nav_attention_count($__navUid);`. Inside `button.nav-avatar-btn`, after `span.nav-avatar-img-wrap`, render when `$__navAttention > 0`: `<span class="nav-attention-dot" aria-hidden="true"></span><span class="nav-sr-only"><?= (int)$__navAttention ?> waiting on My Amtgard</span>`. On the "View Profile" link append `<span class="nav-attention-count"><?= (int)$__navAttention ?></span>` when > 0.
- `orkui/template/default/style/orkui.css`: `.nav-avatar-btn { position: relative; }` (if not already), `.nav-attention-dot` (8px red circle `#c53030`, absolutely positioned top-right of the avatar, 2px ring in the nav background colour), `.nav-attention-count` (small pill), `.nav-sr-only` (visually hidden; reuse an existing sr-only class if one exists — grep `sr-only` first), and `html[data-theme="dark"]` variants (ring colour `var(--ork-card-bg)`).
- Cost: two indexed `COUNT(*)` queries per signed-in page view. Notification `CountUnread` uses the existing `(mundane_id, dismissed_at, read_at, created_at)` index. The own-profile render marks notifications read, so the dot clears after a visit unless beltline requests are still waiting.

---

## 11. Representation audit (surface by surface)

| # | Surface | File(s) | Decision | Work |
|---|---|---|---|---|
| 1 | Profile About "Peers" card | `Playernew_index.tpl` ≈2436 | Include Apprentice | Heading label `$BeltlineLabels[$p]['to'] ?? $p`; drop `$_blPeerLabels` literal |
| 2 | Profile About "Associates" card | ≈2454 | Include | `$BeltlineLabels[$p]['many'] ?? $p`; drop `$_blAssocLabels` |
| 3 | My Beltline card | new partials | Include; pending both directions | §10 |
| 4 | Add modal title list | `Beltline::options` | Squire, Man-at-Arms, Page, Apprentice only (no Lord's Page); each gated by §7.1 for the sponsor | associate's kingdom, `ka.is_title = 1` |
| 5 | Awards tab "Given By unknown" tip | ≈2855 | Include | `in_array($detail['Peerage'] ?? '', $ProtegePeerages ?? [], true)`. Accepted cosmetic gap: a non-title custom award mapped to 203 with a blank Given By also shows the tip |
| 6 | Profile Titles list (`GetBeltlineForPlayer` Titles) | `class.Player.php` | Include, P3 guard | Replace `OR COALESCE(alias.peerage, a.peerage) NOT IN ('None','')` with `OR (COALESCE(alias.peerage, a.peerage) NOT IN ('None','') AND (COALESCE(alias.peerage, a.peerage) NOT IN (<protégé literals>) OR <sqlProtegePredicate>))` |
| 7 | Timeline milestones | `class.Player.php` `GetPlayerMilestones` | Include | `$peerLabels` literal → `array_map(fn ($l) => $l['one'], Award::ProtegePeerageLabels())`; output text unchanged |
| 8 | Award grant modal "Associate Titles" | `Award::OptionGroupLabelFor` | Include | PAC done; add test case "Protégé" with peerage Apprentice |
| 9 | Custom title "Alias of" dropdown | `class.Award.php` | Include | PAC done (no work) |
| 10 | Court Planner grouping | `orkui/template/default/Court_detail.tpl:3857` | Grouping only | add `'Apprentice'` to the JS list. No handshake |
| 11 | Knight Beltline Explorer | `Report::BeltlineData` Mode Knight | **Exclude** Apprentice; revoked links excluded; promoted members keep their links | use `sqlProtegePredicate/Peerage` with the four classic ranks |
| 12 | Paragon Beltline Explorer | Mode Paragon | Apprentice only; revoked excluded | `['Apprentice']` predicate (P3 guard) |
| 13 | Kingdom reports menu | `Kingdomnew_index.tpl` | Both links | PAC done |
| 14 | Award Explorer group | `class.AwardExplorer.php` ≈1092 | Include | add `case 'Apprentice':` to the Associate Titles cases (so "Protégé" isn't "Other"); keep the name fallback |
| 15 | Population Explorer | `class.PopulationExplorer.php`, `Reports_populationexplorer.tpl:366,388-389`, `tests/Unit/PopulationExplorerTest.php` | Include Apprentice (Lords-Page still excluded) | fix stale comment, help text, test (P1, P2). `populationexplorer-help.js` is registry-driven: **no change** |
| 16 | Officer Revoked Titles | `class.Player.php` `GetRevokedAwardsForPlayer` | Include | Relinquished/Released rows show their reason ("Relinquished by recipient" / "Released by sponsor"); Reactivate is the undo. No code change |
| 17 | Notifications card | `Playernew_index.tpl` ≈2001 | Include | §9.3 |
| 18 | API `Player/GetBeltlineForPlayer` | `class.Player.php` | Include | Peers/Associates from `Beltline::forPlayer` (+`AwardsId` key; non-title 203 customs drop out; legacy WAA rows report `Man-At-Arms`) |
| 19 | Kingdom award management | `class.Kingdom.php` | Include | Auto (migration rows) |
| 20 | Player merge | `class.Player.php` `MergePlayer` | n/a | `Beltline::onMerge` |
| 21 | Scroll wording | `class.Scroll.php` | Auto | none |
| 22 | Knights & Masters report, Knights/Masters/Class Masters/Paragons lists | `Reports_kam.tpl`, `class.Report.php` | **Exclude** | none |
| 23 | State of Amtgard peerage sections | `class.StateOfAmtgard.php` | **Exclude** | none |
| 24 | Recap (Knightings, Masterhoods, Paragons) | `class.Report.php` | **Exclude** | none |
| 25 | Peerage voting circles | `controller.Park.php`, `controller.Kingdom.php` | **Exclude** | none |
| 26 | Roster peerage filter | `class.Report.php` | No change | none |
| 27 | Legend memorial | — | No change | Cards stay; no self-service with a Legend (refused) |
| 28 | ORKremental text | `orkremental/game.js` | **Exclude** | none |
| 29 | Release Feature Utilization | `class.Report.php` | Defer | not in this build |
| 30 | What's New + in-app docs | `orkui/whats_new_content.php`, `orkui/template/default/docs_modal.tpl` | Include | one entry each |
| 31 | Global nav avatar | `default.theme`, `nav_view_helpers.php`, `orkui.css` | Include (droppable) | §10.8 dot |
| 32 | Award grants generally (Knight, Paragon, Master …) | `Player::AddAward`, Court Planner, etc. | **No interaction** | promotions never touch beltline rows; proven by test |

---

## 12. Security

- **XSS:** `request()` stores `trim(strip_tags($note))` (≤400 chars). The Awards tab prints notes raw (pre-existing officer-path convention, which also strips tags) — so no tags can arrive by this path. Personas/titles are `htmlspecialchars` in PHP and `textContent` in JS; notification messages are already `htmlspecialchars` at render. The JS never assigns server strings to `innerHTML`.
- **AuthZ:** the actor is the session uid; every rule is in `Beltline` (§6). Matrix:

| Action | Sponsor | Associate | Requester | Responder | Third party | Officer (non-party) |
|---|---|---|---|---|---|---|
| request | ✓ (as `associate` side) if the sponsor matrix allows the rank for them | ✓ (as `peer` side) if the matrix allows the rank for the named sponsor | — | — | — | only for themselves |
| confirm | if responder, and sponsor still eligible | if responder, and sponsor still eligible | ✗ 3 | ✓ | ✗ 3 | ✗ 3 |
| decline | if responder | if responder | ✗ 3 | ✓ | ✗ 3 | ✗ 3 |
| withdraw | if requester | if requester | ✓ | ✗ 3 | ✗ 3 | ✗ 3 |
| end | ✓ **Release** | ✓ **Relinquish** | — | — | ✗ 3 | ✗ 3 (uses officer revoke instead) |
| see pending | own only | own only | | | ✗ | ✗ (Q9) |

Sponsor eligibility (both directions, request **and** confirm) = §7.1 pathway table: Knight→Squire/Man-at-Arms/Page, Squire→Man-at-Arms/Page, Man-at-Arms→Page, Paragon→Apprentice. Nothing else; Masters, Lord's Pages, Pages, Apprentices and noble titles have no sponsor rights; Lord's Page can't be requested. Ending needs no eligibility (any party to any of the five ranks). Officers using the award modal are not bound by the matrix.

- **CSRF/session:** writes require POST and pass `sameOrigin()` (Origin/Referer host must equal `HTTP_HOST` when present), copied from `LegendAjax`. Session cookies are the only credential.
- **JSON gateway:** `Beltline` is not in `orkservice/Json/index.php`; no public method takes `$request`; `Notification` is not whitelisted and its new methods take positional ids; new `Award::sqlProtege*`/`ProtegePeerageLabels` take strings/none. `JsonServerExposureTest::testInternalHelpersAreHidden` gains `Beltline/request`, `Beltline/confirm`, `Beltline/decline`, `Beltline/withdraw`, `Beltline/end`, `Beltline/options`, `Beltline/forPlayer`, `Beltline/pendingFor`, `Beltline/onMerge`, `Notification/AddWithId`, `Notification/Retire`, `Award/sqlProtegePredicate`, `Award/sqlProtegePeerage`, `Award/sqlProtegeOrder`, `Award/ProtegePeerageLabels`, `Award/BeltlineSponsorMatrix`, `Award/BeltlineSelfServiceRanks`, `Award/BeltlineSponsorRanksFor`, `Award/BeltlineSponsorIneligibleText`, `Beltline/sponsorRanks`, `Beltline/pendingIncomingCount`.
- **SQL:** ids `(int)`; strings bound; peerage literals only from `ProtegePeerages()`; table aliases regex-checked.
- **Abuse:** limits §6.4 rows 13–15; responder can decline; unavailable parties refused with a message that does not say which flag.
- **Charset (known limit):** the shared connection is `utf8`; a 4-byte emoji in a note is stored as `?` (same as the officer path). Not worked around.

---

## 13. Rollout

1. Merge `feature/paragon-apprentice-chain` (Chunk 0 of the plan).
2. Apply `2026-12-19-apprentice-award.sql` then `2026-12-20-beltline-request.sql` to production **before** code deploys (the code fails soft without the table: reads empty, writes refuse). Locally apply both to `ork` and `ork_test`.
3. New table, not ADD COLUMN — but reload php-fpm anyway after creating it locally (yapo caches DESCRIBE in APCu; `Beltline` uses raw SQL so it is not affected, but the reload is cheap): `docker exec ork3-php8-app sh -c 'kill -USR2 $(ps -eo pid,args | grep "php-fpm: master" | grep -v grep | awk "{print \$1}")'`.
4. Flush memcache after migrations and after first deploy (profile caches ≤60 s; GhettoCache reports ≤1800 s).
5. Existing `ork_awards` rows stand as confirmed. Before release, run on production: `SELECT ka.kingdom_id, ka.name, ka.is_title, COUNT(ma.awards_id) FROM ork_kingdomaward ka LEFT JOIN ork_awards ma ON ma.kingdomaward_id = ka.kingdomaward_id AND ma.revoked = 0 WHERE ka.award_id = 203 AND ka.is_title = 0 GROUP BY ka.kingdomaward_id;` to size P3 (the predicate guard covers them either way).
6. Release note: "Run the migration first."

---

## 14. Test strategy

- **Unit (no DB):** `AwardBeltlineMatrixTest` (exact matrix; self-service ranks exclude Lords-Page; `BeltlineSponsorRanksFor` for every holder set incl. `['Master']`, `['Lords-Page']`, `['Page']`, `['Apprentice']`, `[]` → `[]`, `['Squire','Knight']` → all three; ineligible copy for each rank); `AwardProtegeSqlTest` (labels keys; predicate literals only from the list; `is_title` guard present; WAA only with Man-At-Arms; intersection keeps canonical order; empty → `(1 = 0)`; bad alias throws; order CASE); `AwardOptionGroupLabelTest` (+"Protégé"/Apprentice); `PopulationExplorerTest` (label/list); `BeltlineTextTest` (`checkDate`, `noticeText` for all seven messages, 400-char cap); `JsonServerExposureTest` (hidden list); `BeltlineAjaxGuardTest` (helpers private; `idArg`; envelope shape via reflection on a stub — see plan); `PlayerMilestonesTest` (+Apprentice peer → "Became Apprentice to …", duplicate title suppressed).
- **Integration (`ork_test` @ 127.0.0.1:19307, skip when `!ork3_test_db_available()`):** `NotificationAddWithIdTest`, `BeltlineRequestTest`, `BeltlineEligibilityTest` (one test per allowed pathway in both directions — Knight→Squire, Knight→Man-at-Arms, Knight→Page, Squire→Man-at-Arms, Squire→Page, Man-at-Arms→Page, Paragon→Apprentice — plus disallowed: Page→Squire, Squire→Squire, Man-at-Arms→Squire, non-Paragon (Knight)→Apprentice, Master→anything, Lord's-Page holder→Page, revoked Knight award→Squire, any Lord's Page request → `bad_title`, and confirm after the sponsor's qualifying award is revoked → `sponsor_not_eligible`), `BeltlineResolveTest`, `BeltlineEndTest` (Relinquish/Release reasons, who, when, audit; Lord's Page row endable; revoked row gone from `forPlayer`/`GetBeltlineForPlayer`/both explorers but present in `GetRevokedAwardsForPlayer` with its reason; Reactivate restores), `BeltlinePromotionTest` (granting Knight, Paragon or Master to an associate leaves their Squire/Apprentice row unchanged — same `awards_id`, `revoked = 0`, same `given_by_id` — and both `forPlayer` and `Report::BeltlineData` still show the link; the now-Knight appears in the Knights list *and* still as a Squire), `BeltlineReadersTest`, `BeltlineMergeTest` — cases enumerated in the plan, built on `tests/Support/BeltlineFixture.php` (wraps `LegendFixture`).
- **Kingdom-guidance note:** `BeltlineTextTest` pins `Beltline::KINGDOM_GUIDANCE` to the exact owner string; `BeltlineModalsRenderTest` (unit) renders `_beltline_modals.tpl` with output buffering and asserts `htmlspecialchars(Beltline::KINGDOM_GUIDANCE)` appears exactly once, inside `#pn-bl-add-overlay`, inside an element with `role="note"`, before `id="pn-bl-add-submit"`, and not inside any `data-direction`-conditional wrapper (so both directions show it); curl/browser checks confirm it in the rendered profile for both direction presets.
- **Nav dot (droppable chunk):** `NavAttentionCountTest` (integration): 0 for a stranger, counts a pending incoming request and an unread notice, excludes the viewer's own outgoing request and expired ones.
- **Endpoint (curl):** two dedicated accounts `testuo` (17967) and `testaccount` (69194), one cookie jar each; never `heraldsbridge`/`admin`; never the user's browser session.
- **Browser:** test account only; light + dark; desktop + 390px (iframe harness); the automation tab forced visible.
- Full e2e only near merge.

---

## 15. Corrections to the Fable brief

1. **`JsonServerExposureTest::testEveryHiddenMethodLacksARequestArray` does not protect `Beltline`.** It only iterates `GATEWAY_CLASSES` and asserts that `$request`-first methods *are* exposed. What keeps `Beltline` off the gateway is (a) its absence from the `orkservice/Json/index.php` class list and (b) no `$request` first parameter. The hidden-list assertions still work because `IsExposed()` checks reflection, not the class list.
2. **The `is_title` guard must not apply to the legacy Woman-at-Arms name match.** Locally 12 active "Woman at Arms" rows sit on kingdom award "Custom Award" with `is_title = 0`; the brief's predicate ("**and** the kingdom award is absent or `is_title = 1`") would have dropped them from every profile and the Knight explorer. The guard also exempts rows with an explicit `alias_award_id`.
3. **`populationexplorer-help.js` needs no change** (it renders from the registry); only `Reports_populationexplorer.tpl:366` and `:388-389` carry the stale text. The PAC code comment "Exactly these three (spec §4)" in `class.PopulationExplorer.php` is also stale.
4. **Three partials, not two.** The modals get their own `_beltline_modals.tpl` so the overlays are not nested inside the card (a fixed overlay inside a hidden tab panel cannot show), and the assets partial must be included outside the existing big `<script>` block (≈8310–9278) because it opens its own `<script>`.
5. **`pendingFor` must run before notifications are loaded** in `controller.Player.php`, otherwise `beltline_expired` notices created by the sweep miss the render that created them. `profile()` loads notifications (≈line 360) well before the beltline block (≈line 615).
6. **`Notification::Add` currently returns 1 even when the INSERT fails**; built on `AddWithId` it now returns 0 on a failed write. `Court` sums the value, so the only change is a more accurate count.
7. **`ork_test`** is container `ork3-php8-test-db` on host port 19307 (the brief said only "not on `ork3-php8-db`"); `ork` is host port 19306.
8. **`bin/check-layering.sh` is not on this branch** (nor on `upstream/master`); the plan uses it from `enforcement/layering-gate-on-master` via `git show` into `/tmp`, plus explicit greps.
9. **`end()` also refuses when the sponsor is a Legend**, not only the associate (safest, most reversible: an officer can still revoke).
10. `confirm()` does not require the title to still be in the associate's *current* kingdom (a move between request and confirm should not void it); it re-checks only that the kingdom award exists, maps to the request's award, is a title and is a self-service rank.
11. **Superseded by the product owner (2026-12-20):** the brief's "End erases lineage, warn about elevation" design, its `revocation = 'Association ended'` reason and its "four ranks trust-based, only Apprentice gated" rule are replaced by: promotions never touch links; ending is a Relinquish/Release revocation with distinct reasons; and every self-service rank is gated by the §7.1 matrix, Lord's Page excluded from self-service.

---

## 16. Open product questions & assumed defaults

Q1, Q2, Q3, Q7 and Q8 are **ANSWERED** by the product owner; the rest use the default, each reversible as noted.

| # | Question | Answer / assumed default (built) | Why / how to reverse |
|---|---|---|---|
| Q1 | Must an Apprentice's sponsor hold a Paragon? Masters too? | **ANSWERED:** Paragons only take Apprentices. Masters are not a beltline stage anywhere. Full self-service matrix: Knight→Squire/Man-at-Arms/Page, Squire→Man-at-Arms/Page, Man-at-Arms→Page, Paragon→Apprentice; Lord's Page not self-service. Officers ungated | `Award::BeltlineSponsorMatrix()` (§7.1) |
| Q2 | Which ranks/directions need confirmation? Existing rows? Lineage on promotion? | **ANSWERED:** self-service ranks, both directions; existing and officer-entered rows stand as confirmed. An association is a permanent historical fact: promotions never alter or remove it | No backfill to undo |
| Q3 | How does an association end? | **ANSWERED:** only by either party dropping the belt — **Relinquish** (recipient) / **Release** (sponsor) — recorded as a revocation (`revoked = 1`, reason, who, when, audit), excluded from active views and explorers, restorable from Revoked Titles | Officer Reactivate |
| Q4 | Expiry and limits | 60-day expiry; 10 pending; 10/day; 30-day cool-down after a decline (requester only) | Class constants |
| Q5 | "Where given" on a self-service row | Associate's home park and kingdom | Officers can edit the row |
| Q6 | Column names | "My Peers" / "My Associates" (matches public cards and timeline) | Template strings |
| Q7 | Ordinary players can't see others' Peers/Associates cards (gate). Intended? | **ANSWERED:** intentional; `GetBeltlineForPlayer` visibility untouched (non-goal) | — |
| Q8 | Nav badge or email for requests | **ANSWERED:** 60-day expiry + My Beltline card + a server-rendered nav dot (no polling), built as its own droppable chunk; no email | Drop the nav chunk |
| Q9 | Should officers see pending requests? | No | Read-only query could be added later |
| Q10 | Non-title custom kingdom awards mapped to Apprentice | Not associations (guard); no data migration; a kingdom opts in by flagging the award as a title | Safest: hides 5 odd rows from beltline readers, deletes nothing |
| Q11 | Is the requester told about a decline? | Yes, neutral wording | Remove one `AddWithId` call |
| Q12 | Requests involving a Legend | Refused (and pending ones expire); officers record it; Relinquish/Release refused when either party is a Legend | Officer path unaffected |
| Q13 | Mirror requests: auto-confirm? | No; point to the existing request with a "Confirm theirs" button | Date/title may differ |
| Q14 | Should the officer award modal notify the two players? | No | Out of scope |

## Addendum: custom alias write-in

A player choosing an association may type their own title (for example "Valkyrie-at-Arms") when the associate's kingdom list lacks what they want. No officer is involved, and it works in both directions of the handshake.

**Storage.** ork_awards holds it exactly as an officer-entered Custom Title row: `award_id` = the shared `Custom Title` award (`name='Custom Title' AND officer_role='none'`), `kingdomaward_id` = the associate kingdom's Custom Title kingdomaward, `custom_name` = the write-in, `alias_award_id` = the base rank award (the global `is_title = 1` award for Squire, Man-At-Arms, Page or Apprentice; never Lord's Page). Readers already use `COALESCE(alias.peerage, a.peerage)` and show `custom_name`, so none changed. `ork_beltline_request` gains `custom_name VARCHAR(100) NOT NULL DEFAULT ''` and `alias_award_id INT NULL` (`2026-12-20b-beltline-request-alias.sql`, idempotent).

**options().** The response carries `customAlias`: `{available, minLength: 3, maxLength: 60, ranks: [{Peerage, Label, BaseAwardId, Allowed, Reason}]}`, one entry per self-service rank with the same eligibility and Reason text as the kingdom titles. `available` is false when the associate's kingdom has no Custom Title or the sponsor has no eligible rank; the block is present (unavailable) in the shell and blocked cases too. `Label` is the app's rank label (`Person-at-Arms` for Man-At-Arms).

**request().** Two modes, exactly one per call: `KingdomAwardId > 0` with no `CustomName`/`AliasPeerage`, or `KingdomAwardId` absent/0 with `CustomName` + `AliasPeerage` (Squire|Man-At-Arms|Page|Apprentice). Mixed or neither is `bad_title`. `Beltline::cleanCustomName()` strips tags, collapses whitespace, trims, and accepts 3-60 characters of letters (any language), digits, space, `-`, `'`, `’`, `.`, `,`, `&` with at least one letter; anything else is `bad_custom_name`. A kingdom without a Custom Title is `no_custom_title`. Sponsor eligibility is the normal matrix by `AliasPeerage` (`sponsor_not_eligible`), checked again at confirm, where the write-in, base rank and Custom Title are also re-validated. `pending_key` is `sponsor:associate:customTitleAwardId:` plus the first 8 hex of `md5(lower(name)|peerage)`: a different name for the same pair is a separate request, an identical one is `already_pending`/`incoming_exists`. A confirmed association of the same rank between the pair is `already_recorded`, custom or not. The decline cooldown applies per write-in name.

**Payloads.** Request rows gain `CustomName` ('' when none) and `AliasPeerage` ('' when none); `TitleName` is the write-in and `Peerage` the base rank. Notifications, decline/expiry notices and the end() notice use the write-in as the title. Revocation reason strings and promotion behaviour are unchanged.

**Local note.** `ork_kingdomaward.disabled` exists only in some databases (not in `ork_test`), so the Custom Title lookup adds `disabled = 0` only when the column is present.
