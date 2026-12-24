# Org Structure Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** ORK-core bodies/seats/holders with an ORK Admin tool (plus delegated subtree editing), read live by two OGRE blocks (staff listing, org chart) and a profile pill.

**Architecture:** Five small libs in `system/lib/ork3/`: two pure (`OrgTree`, `OrgDisclosure`) so the hard rules are unit-testable without a DB; `OrgStore` (all SQL); `OrgManage` (actor-gated writes + audit); `OrgPublic` (anonymous-safe read projection). Controllers/templates reach them only through `Model_OrgStructure`. OGRE blocks self-source from `OrgPublic` through `CmsRenderCache`, like `kingdom_officers`.

**Tech Stack:** PHP 8 (legacy ORK3 MVC, Yapo), MariaDB, PHPUnit (`tests/Unit`, `tests/Integration`), `.tpl` plain PHP, DataTables, Flatpickr.

**Spec:** `docs/superpowers/specs/2026-12-06-org-structure-design.md`

## Global Constraints

- SQL only in `system/lib/ork3/`; `orkui/model` is the only membrane. `.tpl` is plain PHP, not Smarty.
- Real name is published only per `OrgDisclosure::ResolveName` (persona default; player-owned consent; `public_office` makes *unset* resolve to shared; explicit "do not share" always wins).
- Personal email is published only when the player opted in; `public_office` never defaults it on. Player avatar is never auto-published.
- `scope_type`/`scope_id` on every table; v1 data is `('global', 0)` only.
- Reporting hierarchy = `seat.parent_seat_id` only; bodies are display groups with no parent. Cross-body parents allowed.
- AICOM = one derived "Monarch" seat per kingdom under the AICOM root; principalities/Grand Duchies (`parent_kingdom_id > 0`) excluded; Senator is out of scope.
- Delegated editors: add/rename/reorder/move (within subtree)/delete seats and assign/vacate holders strictly **below** a flagged seat they currently hold. Never: their own seat, ancestors, siblings, `holder_mode`, `can_edit_subtree`, bodies. A derived seat cannot carry `can_edit_subtree`.
- Several holders per seat; current holders = rows whose `end_date` is NULL or today/later.
- `Clear()` before raw Execute/DataSet; `DataSet()` needs `->Next()`; yapo drops `null` on update (assign `''` / use raw SQL for NULLable columns); `(int)` every id (`mysql_real_escape_string` is a no-op).
- JSON service exposes every public method of whitelisted classes: none of the five classes may be whitelisted; raw `OrgStore` methods are `_`-prefixed anyway.
- Admin UI: `.rp-*` tool shell, DataTables, `data-tip` tooltips (never `title`), dark mode via `html[data-theme="dark"]`, custom `kn-ac-results` player search (global scope is intended, `&q=`, `tnPositionAcFixed()` in modals), no native confirm/alert/prompt, human-readable dates (Flatpickr `altInput`).
- New migrations are classified in `tools/ork-db/manifests/migration-classification.json5`; php-fpm reload after ADD COLUMN. Run `drift-check` alone (never the full `bin/run-ork-db-checks.sh`, which redeploys `ork_test`).
- Stage files by explicit path; never stage `class.Authorization.php`; `git diff --cached` before each commit. Commit messages end with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`.

## Review Focus

1. Reparenting a seat under its own descendant (or itself) — rejected, tree unchanged.
2. A delegate who holds two flagged seats, and a holder whose `end_date` has passed — rights follow only current holders, union of subtrees, never upward.
3. A kingdom with no Monarch, a restricted-player Monarch, or a principality — vacant/omitted per spec, never a leaked name or a fatal.
4. Deleting a seat that has children or current holders — refused with a message, nothing deleted.
5. Player with unset/share/do-not-share × `public_office` on/off × persona empty — correct display, and a card with no publishable name is skipped (heading not printed over an empty grid).
6. Emails: personal email for a non-opted-in holder never appears in HTML, `data-*`, or the profile pill.

---

### Task 1: Schema migration and classification

**Files:**
- Create: `db-migrations/2026-12-06-org-structure.sql`
- Modify: `tools/ork-db/manifests/migration-classification.json5`

**Interfaces:**
- Produces tables (prefix `ork_`): `org_body(body_id, scope_type, scope_id, name, slug, sort)`; `org_seat(seat_id, body_id, parent_seat_id NULL FK self RESTRICT, scope_type, scope_id, title, sort, holder_mode ENUM('manual','officer'), officer_role VARCHAR(40) NULL, officer_kingdom_id INT NULL, can_edit_subtree TINYINT, public_office TINYINT, contact_email VARCHAR(190) NULL)`; `org_holder(holder_id, seat_id FK CASCADE, mundane_id, start_date DATE, end_date DATE NULL, contact_mode ENUM('none','seat','personal'), photo_url VARCHAR(255), bio TEXT)`; `org_consent(mundane_id PK FK CASCADE, name_consent TINYINT NULL, email_consent TINYINT NULL)`. Unique `(scope_type,scope_id,slug)` on body; index `(seat_id,end_date)` on holder.
- `org_consent` is new (not `ork_mundane_design.show_*`, which are NOT NULL DEFAULT 0 and so cannot represent "unset" or the public-site audience). Absent row = unset.

- [ ] **Step 1:** Write the idempotent migration (`CREATE TABLE IF NOT EXISTS`, InnoDB utf8mb4, collation as the CMS foundation migration).
- [ ] **Step 2:** Add a `"2026-12-06-org-structure.sql": { "class": "S", "render": "full", "notes": "..." }` entry.
- [ ] **Step 3:** Apply to the local dev DB with `mariadb`, reload php-fpm, run `bin/` `drift-check` alone. Expected: no unclassified migration, no drift.
- [ ] **Step 4:** Commit (the two files by path).

### Task 2: Pure rules — `OrgTree` and `OrgDisclosure`

**Files:**
- Create: `system/lib/ork3/class.OrgTree.php`, `system/lib/ork3/class.OrgDisclosure.php`
- Test: `tests/Unit/OrgTreeTest.php`, `tests/Unit/OrgDisclosureTest.php`

**Interfaces (all `public static`, no DB, no `extends`):**
- `OrgTree::WouldCycle(array $parentById, int $seatId, int $newParentId): bool`
- `OrgTree::Descendants(array $parentById, int $seatId): array` (ids, excludes the seat)
- `OrgTree::IsStrictDescendant(array $parentById, int $rootId, int $seatId): bool`
- `OrgTree::Build(array $seats): array` — nested `children`, ordered by `sort` then `title`; orphans become roots.
- `OrgDisclosure::ResolveName(string $persona, string $given, string $surname, ?int $consent, bool $publicOffice): array{primary:string,secondary:string,real_shown:bool}` — consent `null`→shared iff `$publicOffice`; `0`→never; `1`→shared. Real name shown ⇒ persona primary, real secondary; no persona ⇒ real name primary if shown, else `primary===''` (caller skips the card).
- `OrgDisclosure::ResolveContact(string $mode, string $seatEmail, string $personalEmail, ?int $emailConsent): string` — `none`→`''`; `seat`→seat email; `personal`→personal email only if `$emailConsent===1`, else seat email (may be `''`).
- `OrgDisclosure::EncodeEmail(string $email): string` — entity-encoded address for HTML output.

- [ ] **Step 1:** Write failing tests: cycle self/descendant/valid move; `IsStrictDescendant` false for the root itself and siblings; `ResolveName` full matrix (null/0/1 × publicOffice × persona empty), explicit 0 beats `publicOffice`; `ResolveContact` personal-without-consent falls back and never returns the personal address; `EncodeEmail` contains no literal `@`.
- [ ] **Step 2:** `vendor/bin/phpunit -d memory_limit=-1 tests/Unit/OrgTreeTest.php tests/Unit/OrgDisclosureTest.php` — Expected: FAIL (classes missing).
- [ ] **Step 3:** Implement both classes.
- [ ] **Step 4:** Re-run — Expected: PASS.
- [ ] **Step 5:** Commit.

### Task 3: `OrgStore` — all SQL

**Files:**
- Create: `system/lib/ork3/class.OrgStore.php` (extends `Ork3`; follow `CmsBase`'s `_firstRow/_eachRow` Next()-driven idiom)
- Test: `tests/Integration/OrgStoreTest.php` (fixtures: follow `tests/Support/BannerFixture.php`; add `tests/Support/OrgFixture.php`)

**Interfaces (all `_`-prefixed instance methods; `$scope` = `['type'=>'global','id'=>0]`):**
- `_ListBodies(array $scope): array`, `_SaveBody(array $row): int`
- `_ListSeats(array $scope): array` (flat, with `parent_seat_id`), `_GetSeat(int $id): ?array`, `_InsertSeat(array $row): int`, `_UpdateSeat(int $id, array $fields): bool`, `_DeleteSeat(int $id): bool`, `_SeatHasChildren(int $id): bool`
- `_ListHolders(array $seatIds, bool $currentOnly): array` (joined to `ork_mundane` persona/given/surname/restricted/email), `_InsertHolder(array $row): int`, `_UpdateHolder(int $id, array $fields): bool`, `_EndHolder(int $id, string $endDate): bool`, `_CurrentSeatIdsForPlayer(int $mundaneId): array`
- `_GetConsent(array $mundaneIds): array` (id ⇒ `['name'=>?int,'email'=>?int]`), `_SetConsent(int $mundaneId, ?int $name, ?int $email): bool` (raw SQL; NULL must persist)
- `_ActiveKingdomMonarchs(): array` (kingdom_id ⇒ monarch row), excluding `parent_kingdom_id > 0` and inactive kingdoms; no monarch ⇒ key present with `null`.

- [ ] **Step 1:** Write failing integration tests: round-trip body/seat/holder; two current holders on one seat; ended holder excluded from `currentOnly`; `_SetConsent(…, null, 1)` stores NULL then reads back `null` (not 0); monarch map omits a principality and has `null` for a monarch-less kingdom.
- [ ] **Step 2:** Run `vendor/bin/phpunit -d memory_limit=-1 tests/Integration/OrgStoreTest.php` — Expected: FAIL.
- [ ] **Step 3:** Implement. Check SQLSTATE in `$r->__ERROR[0][1]` after writes (query never returns false); verify each insert by reading back (lastInsertId can be 0).
- [ ] **Step 4:** Re-run — Expected: PASS. Commit.

### Task 4: `OrgManage` — gated writes, delegation, audit, sync

**Files:**
- Create: `system/lib/ork3/class.OrgManage.php`
- Test: `tests/Integration/OrgManageTest.php`

**Interfaces** (public; each takes `int $actorId` first and returns `array{ok:bool,error?:string,id?:int}`):
- `CanAdmin(int $actorId): bool` — `HasAuthority($actorId, AUTH_ADMIN, 0, AUTH_ADMIN)`.
- `EditableSeatIds(int $actorId): array` — admin ⇒ all seats; else union of strict descendants of every seat with `can_edit_subtree=1` the actor currently holds (computed per call, no caching).
- `SaveBody(int $actorId, array $d)` admin only. `SaveSeat(int $actorId, array $d)` — create requires parent ∈ editable (or admin; roots admin-only); update requires target ∈ editable; non-admins cannot send `holder_mode`, `officer_*`, `can_edit_subtree`, `public_office`, `body_id` (silently dropped→ rejected with error); delegate-created seats inherit parent's `body_id`; `can_edit_subtree` on an `officer` seat rejected for everyone.
- `MoveSeat(int $actorId, int $seatId, int $newParentId)` — cycle check via `OrgTree::WouldCycle`; non-admin needs both seat and new parent ∈ editable.
- `DeleteSeat(int $actorId, int $seatId)` — refuses with children or current holders.
- `AssignHolder(int $actorId, int $seatId, int $mundaneId, string $startDate, array $opts)` (`opts`: `contact_mode`, `photo_url`, `bio`), `UpdateHolder`, `VacateHolder(int $actorId, int $holderId, string $endDate)` — seat must be `manual` and ∈ editable.
- `SetOwnConsent(int $mundaneId, ?int $name, ?int $email)` — caller passes the session user; no actor param, cannot target others.
- `SyncKingdomSeats(int $actorId)` — admin only; ensures one `officer` Monarch seat per active non-principality kingdom under the AICOM root seat (slug `aicom`), retires none destructively (reports orphaned seats instead).
- Every successful write calls `Ork3::$Lib->dangeraudit->audit(...)` and `CmsRenderCache` bust (Task 5 constants).

- [ ] **Step 1:** Write failing tests for the matrix: admin ok; ED-style delegate edits a grandchild; delegate cannot edit own seat, parent, sibling, flags, `holder_mode`; delegate holding two flagged seats gets the union; ended holder loses rights; non-holder outsider denied everything; reparent-under-descendant rejected; delete refused with children / current holders; `SetOwnConsent` for self only; every write produces an audit row.
- [ ] **Step 2:** Run `vendor/bin/phpunit -d memory_limit=-1 tests/Integration/OrgManageTest.php` — Expected: FAIL.
- [ ] **Step 3:** Implement on top of `OrgStore`/`OrgTree`. Gate in the lib, never only in the UI.
- [ ] **Step 4:** Re-run — Expected: PASS. Commit.

### Task 5: `OrgPublic` projection and render-cache wiring

**Files:**
- Create: `system/lib/ork3/class.OrgPublic.php`
- Modify: `system/lib/ork3/class.CmsRenderCache.php` (add `NS_ORG_ROSTER`, `NS_ORG_CHART`, key builders, bust helper), `orkui/controller/controller.CmsAjax.php` (`clearrendercache` enumerates the new namespaces)
- Test: `tests/Integration/OrgPublicTest.php`

**Interfaces:**
- `OrgPublic::Roster(string $scopeType = 'global', int $scopeId = 0, array $opts = []): array` — `opts`: `body_slugs` (empty = all), `show_vacant` (bool). Returns `[['body'=>['name','slug'], 'seats'=>[['seat_id','title','contact','vacant','holders'=>[['primary','secondary','photo','bio','contact','profile_url']]]]]]`. Derived seats resolve from `_ActiveKingdomMonarchs()`; restricted players omitted; a holder with `primary===''` is dropped. `profile_url` only when the player is not restricted.
- `OrgPublic::Chart(string $scopeType = 'global', int $scopeId = 0, array $opts = []): array` — forest from `OrgTree::Build`, each node `['seat_id','title','body','holders'=>[['primary','secondary']],'children'=>[...]]`.
- `OrgPublic::SeatsForPlayer(int $mundaneId): array` — `[['body','title']]`, manual current seats only.
- Output never contains `mundane_id`, personal email (unless consented → only the encoded string in `contact`), or `Token`-bearing fields.

- [ ] **Step 1:** Write failing tests covering Review Focus 3, 5 and 6 (consent × `public_office`, personal email absent from the array when not opted in, monarch-less kingdom vacant, restricted monarch omitted, principality absent).
- [ ] **Step 2:** Run it — Expected: FAIL. **Step 3:** Implement; confirm none of the five classes is reachable from `orkservice` JSON dispatch (add a test asserting the whitelist excludes them). **Step 4:** PASS. **Step 5:** Commit.

### Task 6: Model + admin backend

**Files:**
- Create: `orkui/model/model.OrgStructure.php` (pass-throughs, no logic; mirror `model.CmsNav.php`)
- Modify: `orkui/controller/controller.Admin.php` (`orgstructure()` page action + `org_*` cases in `ajax($action)`), `orkui/controller/controller.PlayerAjax.php` (`setorgconsent`)
- Test: `tests/Integration/OrgAdminAjaxTest.php`

**Interfaces:**
- `Model_OrgStructure` forwards: `can_admin`, `editable_seat_ids`, `forest($scope)` (store forest + current holders, for the admin tool only; actor-filtered), `save_body`, `save_seat`, `move_seat`, `delete_seat`, `assign_holder`, `update_holder`, `vacate_holder`, `sync_kingdom_seats`, `set_own_consent`.
- `Admin::orgstructure()` admits admins and any actor with ≥1 editable seat; others redirect to `Admin`. Ajax actions return JSON `{ok,error?,…}` and reuse the existing Admin ajax auth/CSRF path.

- [ ] **Step 1:** Write failing tests (curl-style via controller invocation as admin / delegate / outsider): outsider gets redirect/403; delegate's POST on a sibling seat returns `ok:false`; admin success; consent endpoint only changes the caller.
- [ ] **Step 2–4:** Run (FAIL), implement, run (PASS). **Step 5:** Commit.

### Task 7: Admin tool UI

**Files:**
- Create: `orkui/template/revised-frontend/Admin_orgstructure.tpl` (+ its JS/CSS following the neighbouring Admin tool-page assets and the `.rp-*` shell in `reports.css`)
- Modify: Admin landing/menu to link it (follow how `auditlog` is linked)

**Interfaces:** consumes Task 6 ajax actions. Shows an editable tree (seat title, body, holder count, flag badges), a holders DataTable with history/dates, add/rename/move/delete seat, assign holder (global player search, Flatpickr start date, `contact_mode`, photo, bio), "Sync kingdoms" (admin only), and hides admin-only controls from delegates (server still enforces).

- [ ] **Step 1:** Build the page; delegates see only their editable subtrees; destructive actions use an in-page confirm modal.
- [ ] **Step 2:** Verify in the browser via the worktree proxy `127.0.0.1:19081` (no login bypass: use the dedicated test account, not `heraldsbridge`): admin flow, delegate flow, dark mode, mobile width. Expected: no console errors; delegate cannot see/flip flags.
- [ ] **Step 3:** Commit.

### Task 8: Player-side consent settings

**Files:**
- Modify: the profile edit privacy section in `orkui/template/revised-frontend/Playernew_index.tpl` (+ its JS) to add two tri-state controls — "Share my real name on public staff pages" and "Share my email on public staff pages" (Default / Share / Don't share) — posting to `PlayerAjax/setorgconsent`; state read through the model.
- Test: extend `tests/Integration/OrgAdminAjaxTest.php`

- [ ] **Step 1:** Failing test: a player can set own consent to each state including back to "Default" (NULL); cannot set another player's. **Step 2–4:** implement, PASS, browser-verify in both themes. **Step 5:** Commit. Copy must say plainly that "Default" means shown for public offices like the Board and hidden otherwise.

### Task 9: OGRE blocks `org_roster` and `org_chart`

**Files:**
- Modify: `system/lib/ork3/class.CmsBlockRegistry.php` (two `BlockDefs()` entries: `dynamic=>true`, `addable=>true`, `scopes=>['global']`, group Content, with `starter_fields`), `orkui/template/default/cms/_block_editor.tpl` (field forms: kicker/heading/subheading, `body_slugs` multi-select, `show_vacant`/`show_contact` toggles)
- Create: `orkui/template/default/frontdoor/blocks/org_roster.tpl`, `orkui/template/default/frontdoor/blocks/org_chart.tpl`
- Modify: CSS per the CMS CSS separation rules (`docs/superpowers/specs/2026-08-21-cms-css-separation-design.md`, boundary gate) with dark-mode overrides.
- Test: `tests/Unit/OrgBlocksRenderTest.php`

**Interfaces:** partials self-source via `Model_OrgStructure`/`OrgPublic`, cached with `CmsRenderCache::Remember(NS_ORG_ROSTER|NS_ORG_CHART, …)` and a `$storeIf` veto on a caught Throwable (see `_shared/officers.tpl`). Roster reuses the `fd-roster-*` card + modal look and bails with `fdEmptyBlockNotice` (preview only) rather than printing a heading over nothing; chart renders both roots side by side as nested semantic lists (CSS tree, no JS dependency), keyboard-readable, collapsing to an indented list on mobile.

- [ ] **Step 1:** Failing render tests: empty forest renders nothing publicly; consented/non-consented holder markup (Review Focus 5/6 — assert the personal email string is absent from output); both roots present in the chart.
- [ ] **Step 2–4:** FAIL, implement, PASS. **Step 5:** Author a test page via the CMS editor on the proxy; verify light/dark/mobile; commit.

### Task 10: Profile pill

**Files:** Modify `orkui/template/revised-frontend/Playernew_index.tpl` (+ controller/model call to `OrgPublic::SeatsForPlayer`), CSS with dark-mode.
**Interfaces:** shows `"{Body} · {Seat}"` pills beside the existing officer badges using the existing pill/badge tokens; renders nothing when empty; one seat query per profile view.

- [ ] **Step 1:** Failing integration test for `SeatsForPlayer` via the model (manual current seats only; ended/derived excluded). **Step 2–4:** implement, PASS, verify visually both themes (pixel-diff before any "looks the same" claim). **Step 5:** Commit.

### Task 11: Seed skeleton

**Files:** Create `db-migrations/2026-12-06-org-structure-seed.php` (idempotent; add a classification entry, class `ES`, render `skip`); uses `_cms_cli_bootstrap.php`.
**Content:** bodies AICOM, Executive Committee, Board of Directors, Executive Director's Staff; root seats "Circle of Monarchs" (AICOM) and "Board of Directors"; "Executive Committee" seat under the AICOM root; "Executive Director" under the Board root with `can_edit_subtree=1`; Associate Director seats named from the existing Team Leads roster titles (no people assigned); `public_office=1` on the Board and Executive Director seats; then `SyncKingdomSeats`.

- [ ] **Step 1:** Run twice; second run changes nothing. **Step 2:** Confirm in the admin tool and on a test page that both blocks render the skeleton. **Step 3:** Commit.

### Task 12: Branch verification

- [ ] Run `vendor/bin/phpunit -d memory_limit=-1` for the new unit/integration tests and the existing CMS and officer tests (not the full e2e suite); `php -l` on every changed PHP/.tpl; run the layering gate and `drift-check` alone.
- [ ] Browser pass on the proxy (admin, delegate, outsider, player consent, blocks, profile pill) in light/dark; add a short in-app doc/What's New note if the branch ships user-facing admin features.
- [ ] Report anything not verified; do not claim done without the evidence above.
