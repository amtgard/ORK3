# IMP Stock Library + Post Studio Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A production-grade IMP module. Officers and the members they grant access can:
- upload stock photos released to Amtgard under the Amtgard Media Release (credit required or not);
- tag, search and share them up the park → kingdom → Amtgard ladder with approval at each step;
- take photos down;
- turn any visible photo into credited, branded, platform-sized post images in a browser-canvas studio.

**Architecture:**
- **Domain classes.** Six classes in `system/lib/ork3/class.Imp*.php` hold all SQL and rules. Each is auto-registered as `Ork3::$Lib->imp*`. They share a DB/envelope trait.
- **Thin layers above them.** `Model_Imp` is a facade. `Controller_Imp` serves pages and photo bytes. `Controller_ImpAjax` serves JSON actions with CSRF.
- **Front end.** The UI is `revised-frontend` templates plus `style/imp.css` and `script/imp/*.js`. The studio's math, filters, layout and zip writer live in a pure, Node-tested `imp-core.js`. `imp-studio.js` only wires canvas and DOM.

**Tech Stack:** PHP 8 / MariaDB, yapo DB layer, GD for upload processing, Canvas 2D + FontFace API, PHPUnit (unit + integration on `ork_test`), `node --test`, and Playwright.

**Spec:** `docs/superpowers/specs/2026-12-07-imp-stock-library-post-studio-design.md`

## Global Constraints

- SQL only in `system/lib/ork3/`. Controllers and templates call `Model_Imp` only (`$this->load_model('Imp')`).
- Templates are in `orkui/template/revised-frontend/` and are selected with `$this->template = '../revised-frontend/Imp_x.tpl'`. **Never** add files under `template/default/`.
- `.tpl` files are plain PHP, not Smarty.
- Use `--ork-*` tokens and verify light and dark mode (`html[data-theme="dark"]`). Must work at phone width: 44px touch targets and text of at least 12px.
- No native `alert`/`confirm`/`prompt`. Confirm consequential actions with in-page UI that says what will happen.
- Tooltips use `data-tip`, never `title`. Tables use DataTables. Icons use FontAwesome 7 (`fas fa-*`).
- DB idioms:
  - Call `$this->db->Clear()` before every query.
  - `DataSet()` results iterate with `->Next()`.
  - Writes use `ExecuteChecked()` with bound `:params` set as `$this->db->name = value`.
  - `null` is never assigned; use `''` or `0`.
  - Transactions use `BeginTrans/CommitTrans/RollbackTrans`.
- Lib envelopes: `['Status'=>0,'Error'=>''] + payload`. Status `1` = invalid input, `3` = denied.
- Ajax JSON uses lowercase keys:
  - success: `{status:0,...}`
  - `{status:1,error}` invalid input
  - `{status:3,error}` denied
  - `{status:5,error:'Not logged in.'}`
- Scope tuple everywhere is `(int $kingdomId, int $parkId)`:
  - Amtgard = `(0,0)`
  - kingdom or principality = `(k,0)`
  - park = `(k,p)`, using the park's own `kingdom_id`
- Scope route token: `a`, `k{id}` or `p{id}` (one route segment, because routes collapse past the third segment).
- A **manager** of a scope is defined as:
  - park: `HasAuthority($uid, AUTH_PARK, $p, AUTH_CREATE)`
  - kingdom: `HasAuthority($uid, AUTH_KINGDOM, $k, AUTH_CREATE)`
  - Amtgard: `HasAuthority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)`
  - ORK admins are managers everywhere.
- Release: every photo is under the **Amtgard Media Release** (`docs/legal/amtgard-media-release-v1.md`, DRAFT until legal review). Release version constant: `ImpPhoto::RELEASE_VERSION = 'amr-1.0'`. Each photo stores `release_version` and `credit_required` (0/1). **Both are immutable after upload.** There are no CC0 or CC BY licenses anywhere in IMP.
- Copy for the credit choice: "Credit required" ("Every post shows the photographer's credit") / "Credit not required" ("Posts may show the credit, but don't have to").
- Status values:
  - photos: `active|hidden|removed`
  - shares: `pending|approved|rejected`
  - takedowns: `open|reinstated|removed`
- Exact copy of the no-minors rule, shown on the upload form, the library header and the takedown form: **"Photos may never show anyone under 18."**
- Sizes (exact):
  - `ig_square` 1080×1080
  - `ig_portrait` 1080×1350
  - `story` 1080×1920
  - `landscape` 1200×630
- Default banner color is navy `#14285a`.
- Export format: JPEG quality 0.92.
- Size ceiling: **5 MB** for every uploaded and stored image. Oversized images are downsized automatically in the browser before upload; the server enforces the same ceiling.
- Credit format:
  - on the image: `Photo: {credit}`
  - caption text: `Photo: {credit}` (offered for every photo; the release has no license link to carry)

## Review Focus

1. **Camera-original uploads.** For example a 6000×4000 phone JPEG with an EXIF rotation, a CMYK JPEG, or a transparent PNG.
   - **Expected:** stored upright at a long edge of ≤4000px, with no EXIF data. Unsupported or undecodable files get a plain error message, not a 500.
   - **Pinned in:** Task 4.
2. **A long title on the short landscape size.** For example an 80-character title on the 1200×630 image.
   - **Expected:** the title wraps to two lines and shrinks; it never overflows the banner or covers the credit.
   - **Pinned in:** Task 11 (`fitText`).
3. **A photo hidden or removed while someone still holds its URL or has the studio open.**
   - **Expected:** the file endpoint returns 404 to everyone except managers (for review). Studio export fails with a message instead of exporting.
   - **Pinned in:** Task 8 (file access test) and Task 12 (export error path).
4. **A person who holds roles at several scopes.** For example a park officer who is also a member at kingdom level.
   - **Expected:** the scope switcher lists both. Visibility and queue rights follow the selected scope only; membership never grants queue rights.
   - **Pinned in:** Task 2.
5. **A tag merge or rename where a photo already carries both tags.**
   - **Expected:** the result is one tag on the photo, with no duplicate-key failure and nothing lost.
   - **Pinned in:** Task 3.

---

## File map

| File | Responsibility |
|---|---|
| `db-migrations/2026-12-07-imp-foundation.sql` | All IMP tables + 50 seed tags |
| `tools/ork-db/manifests/migration-classification.json5` | Classification entry |
| `nginx.ork3.config` | Deny direct web access to `/assets/imp/` |
| `.gitignore`, `assets/imp/.gitkeep` | Storage dir |
| `system/lib/ork3/trait.ImpDb.php` | Shared DB helpers + envelopes (not auto-registered) |
| `system/lib/ork3/class.ImpAccess.php` | Scopes, ancestors, roles, enable flag, memberships |
| `system/lib/ork3/class.ImpTag.php` | Tag normalize/suggest/attach + admin rename/merge/delete |
| `system/lib/ork3/class.ImpMedia.php` | GD decode/orient/re-encode, renditions, paths, delete |
| `system/lib/ork3/class.ImpPhoto.php` | Upload with attestation, get, search with visibility, edit |
| `system/lib/ork3/class.ImpShare.php` | Share-up rungs, queue, decide |
| `system/lib/ork3/class.ImpTakedown.php` | Requests, direct takedown, queue, decide |
| `orkui/model/model.Imp.php` | Facade + CSRF |
| `orkui/controller/controller.Imp.php` | Pages + `file` byte endpoint |
| `orkui/controller/controller.ImpAjax.php` | JSON actions |
| `orkui/template/revised-frontend/Imp_*.tpl` | `_header`, `index`, `upload`, `studio`, `queues`, `access`, `tags` |
| `orkui/template/revised-frontend/style/imp.css` | All IMP styles |
| `orkui/template/revised-frontend/script/imp/imp-core.js` | Pure: crop, filters, fitText, credit, zip, tag normalize (UMD) |
| `orkui/template/revised-frontend/script/imp/imp-tags.js` | Chip/typeahead tag input |
| `orkui/template/revised-frontend/script/imp/imp-library.js`, `imp-upload.js`, `imp-studio.js`, `imp-admin.js` | Page wiring |
| `tests/Support/ImpOrgFixture.php` | Fixture trait (uses `SurveyOrgFixture`) |
| `tests/Integration/Imp*Test.php`, `tests/Unit/ImpPureTest.php`, `tests/js/imp-core.*.test.js`, `tests/e2e/imp.spec.ts` | Tests |
| `docs/imp-guide.md` | In-app guide |

Commands used throughout:
- PHP test: `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist <file>`
- JS test: `node --no-maglev --test tests/js/imp-core.*.test.js`
- Migration: `docker exec -i ork3-php8-db mariadb -uroot -proot ork < <file>`, and the same command with `ork3-php8-test-db` / `ork_test`.
- After any migration, reload php-fpm, because yapo caches column lists in APCu: `docker exec ork3-php8-app sh -c 'kill -USR2 1'`. If PID 1 is not fpm, restart the container.

---

### Task 1: Schema, seed tags, storage

**Files:**
- Create: `db-migrations/2026-12-07-imp-foundation.sql`, `assets/imp/.gitkeep`
- Modify: `tools/ork-db/manifests/migration-classification.json5`, `nginx.ork3.config` (before the image regex location at ~L148), `.gitignore`

**Interfaces:**
- Produces these tables (prefix `ork_`):
  - `imp_photo`: `imp_photo_id` PK AI, `owner_kingdom_id` INT NOT NULL DEFAULT 0, `owner_park_id` INT NOT NULL DEFAULT 0, `uploader_id` INT NOT NULL, `title` VARCHAR(120) NOT NULL, `description` TEXT NOT NULL, `release_version` VARCHAR(20) NOT NULL, `credit_required` TINYINT(1) NOT NULL, `photographer_is_uploader` TINYINT(1) NOT NULL, `photographer_credit` VARCHAR(120) NOT NULL, `attested_at` DATETIME NOT NULL, `focal_x` DECIMAL(5,4) NOT NULL DEFAULT 0.5, `focal_y` DECIMAL(5,4) NOT NULL DEFAULT 0.5, `width` INT NOT NULL, `height` INT NOT NULL, `file_key` CHAR(32) NOT NULL UNIQUE, `status` ENUM('active','hidden','removed') NOT NULL DEFAULT 'active', `created_at` DATETIME NOT NULL, `updated_at` DATETIME NOT NULL. Indexes: (`owner_kingdom_id`,`owner_park_id`,`status`) and (`uploader_id`).
  - `imp_tag`: `imp_tag_id` PK AI, `name` VARCHAR(40) NOT NULL UNIQUE, `created_by` INT NOT NULL DEFAULT 0, `created_at` DATETIME NOT NULL.
  - `imp_photo_tag`: PK (`imp_photo_id`,`imp_tag_id`), plus an index on `imp_tag_id`.
  - `imp_share`: `imp_share_id` PK AI, `imp_photo_id`, `target_kingdom_id` INT NOT NULL (0 = Amtgard), `status` ENUM('pending','approved','rejected') NOT NULL, `requested_by`, `requested_at`, `decided_by` INT NOT NULL DEFAULT 0, `decided_at` DATETIME NULL, `reason` VARCHAR(500) NOT NULL DEFAULT ''. Index: (`target_kingdom_id`,`status`), (`imp_photo_id`).
  - `imp_takedown`: `imp_takedown_id` PK AI, `imp_photo_id`, `kind` ENUM('request','direct'), `reason` ENUM('no_consent','photographer','minor','inappropriate','other'), `details` VARCHAR(1000) NOT NULL DEFAULT '', `filed_by`, `filed_at`, `status` ENUM('open','reinstated','removed'), `decided_by` INT NOT NULL DEFAULT 0, `decided_at` DATETIME NULL, `decision_note` VARCHAR(500) NOT NULL DEFAULT ''.
  - `imp_member`: `imp_member_id` PK AI, `kingdom_id`, `park_id`, `mundane_id`, `role` ENUM('member') NOT NULL DEFAULT 'member' (left open so a future `uploader` role needs no new table), `granted_by`, `granted_at`. UNIQUE (`kingdom_id`,`park_id`,`mundane_id`).
  - `imp_enabled`: `kingdom_id` INT PK (0 = Amtgard), `enabled_by`, `enabled_at`. A row present means IMP is on.

- [ ] **Step 1: Write the migration.**
  - Header comment in the house style: purpose, then "Idempotent: CREATE TABLE IF NOT EXISTS; INSERT IGNORE seeds. Safe to re-run."
  - Every table is `CREATE TABLE IF NOT EXISTS`, InnoDB, utf8mb4.
  - Seed exactly these 50 names: `INSERT IGNORE INTO ork_imp_tag (name, created_by, created_at) VALUES (…, 0, NOW())`:
    `swordfighting spellball archery shield polearm florentine single-combat melee ditch-battle battlegame class-battle quest tournament flag-capture warrior barbarian monk scout assassin paladin anti-paladin druid healer wizard bard monster reeve arts-and-sciences garb armor weapon-making sewing leatherwork crafting performance music heraldry court awards knighting coronation midreign feast park-day camping newcomers demo group-photo action-shot portrait`
- [ ] **Step 2: Classify the migration.**
  - Add `"2026-12-07-imp-foundation.sql": { "class": "S", "render": "full", "notes": "IMP foundation: ork_imp_* tables (photo, tag, photo_tag, share, takedown, member, enabled) + 50 seed tags via INSERT IGNORE; idempotent" }`.
  - The seed is reference data inside a schema migration. If `drift-check --strict` rejects class S with inserts, split the seed into `2026-12-07b-imp-seed-tags.sql` with class `RC`.
- [ ] **Step 3: Set up storage.**
  - `.gitignore`: add `assets/imp/*` and `!assets/imp/.gitkeep`.
  - `nginx.ork3.config`: add, before the image regex location, `location ^~ /assets/imp/ { return 404; }` with a comment explaining that IMP originals are served only via `Imp/file` with access checks.
- [ ] **Step 4: Apply and verify.**
  - Run the migration on `ork` and `ork_test`, then reload php-fpm.
  - Run: `docker exec ork3-php8-db mariadb -uroot -proot ork -e "SELECT COUNT(*) FROM ork_imp_tag; SHOW TABLES LIKE 'ork_imp_%'"`. Expected: `50` and 7 tables.
  - Run: `php tools/ork-db/cli.php drift-check --strict`. Expected: no IMP findings. Run drift-check alone, never `bin/run-ork-db-checks.sh`, which redeploys `ork_test`.
  - Run: `docker exec ork3-php8-app nginx -t`. Expected: ok.
  - Then reload nginx, and confirm `curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:19080/assets/imp/.gitkeep` returns `404`.
- [ ] **Step 5: Commit** (stage only these files): `Enhancement: IMP — schema, 50 seed tags, protected storage`.

---

### Task 2: Shared trait + ImpAccess (scopes, roles, enable, members)

**Files:**
- Create: `system/lib/ork3/trait.ImpDb.php`, `system/lib/ork3/class.ImpAccess.php`, `tests/Support/ImpOrgFixture.php`, `tests/Integration/ImpAccessTest.php`, `tests/Unit/ImpPureTest.php`

**Interfaces:**
- `trait ImpDb` provides:
  - `private $db` and `private int $actor = 0`
  - `public function setActor(int $uid): void`
  - `private function rows(string $sql): array`, `private function row(string $sql): ?array`, `private function exec(string $sql): bool` (wraps `ExecuteChecked`)
  - `private function lastId(): int` (uses `SELECT LAST_INSERT_ID()`)
  - `private function ok(array $p = []): array`, `private function fail(string $e): array`, `private function denied(string $e = 'Not permitted.'): array`
  - `private function audit(string $action, array $params, string $entity, int $id, $prior = null, $post = null): void`, which calls `Ork3::$Lib->dangeraudit->audit('Imp::' . $action, $params + ['by_whom_id' => $this->actor], $entity, $id, $prior, $post)`
  - Constructor body for using classes: `global $DB; $this->db = $DB;`
  - Each `class.Imp*.php` does `require_once __DIR__ . '/trait.ImpDb.php';`.
- `class ImpAccess` (`Ork3::$Lib->impaccess`):
  - `public static function parseScope(string $token): ?array` takes `'a'|'k12'|'p34'` and returns `['type'=>'amtgard'|'kingdom'|'park','id'=>int]`, or null. This is the route token only; resolve it with `resolveScope`.
  - `public static function scopeToken(int $k, int $p): string`
  - `public function resolveScope(string $token): ?array` returns `['kingdom_id'=>int,'park_id'=>int,'name'=>string,'token'=>string]`. It looks up a park's kingdom and checks the row exists.
  - `public function ancestors(int $k, int $p): array` returns a list of `[k,p]` pairs, self first. Order: park → its kingdom → that kingdom's `parent_kingdom_id` (if >0) → `[0,0]`.
  - `public function parentRung(int $k, int $p): ?array` returns the next scope up: park→`[k,0]`; principality→`[parent,0]`; kingdom→`[0,0]`; Amtgard→null.
  - `public function isManager(int $uid, int $k, int $p): bool`
  - `public function roleFor(int $uid, int $k, int $p): ?string` returns `'manager'`, `'member'` or null. Membership is an exact-scope row in `imp_member`.
  - `public function isEnabled(int $k, int $p): bool`. A park uses its kingdom's row. Amtgard uses row 0. A principality uses its own row.
  - `public function setEnabled(int $k, bool $on): array`. Requires manager of `[k,0]`. Audited.
  - `public function myScopes(int $uid): array` returns a list of `['kingdom_id','park_id','name','token','role']`. It covers every scope where the user is a manager (from `ork_authorization` rows with AUTH_CREATE at park/kingdom, plus Amtgard for admins) or a member. Only enabled scopes are included; admins also see disabled kingdoms they manage, flagged `'enabled'=>false`.
  - `public function grant(int $k, int $p, int $mundaneId): array`, `public function revoke(int $k, int $p, int $mundaneId): array`, `public function members(int $k, int $p): array` returns `[['mundane_id','persona','granted_by_persona','granted_at']]`.
  - Grant and revoke require manager and are audited.

- [ ] **Step 1: Write the failing tests.**
  - `ImpPureTest`:
    - `parseScope('a')===['type'=>'amtgard','id'=>0]`
    - `parseScope('k12')===['type'=>'kingdom','id'=>12]`
    - `parseScope('p0')===null`
    - `parseScope('x9')===null`
    - `scopeToken(5,0)==='k5'`, `scopeToken(5,9)==='p9'`, `scopeToken(0,0)==='a'`
  - `ImpOrgFixture`: `trait ImpOrgFixture { use SurveyOrgFixture; }`, adding `impCleanup()`, which deletes `ork_imp_*` rows tied to fixture kingdoms, parks and mundanes. Call it from tearDown before `tearDownFixture()`.
  - `ImpAccessTest`, using a principality P whose parent is kingdom K, park X in P, park Y in K:
    - `test_ancestors_climb_park_principality_kingdom_amtgard`: `ancestors(P,X) === [[P,X],[P,0],[K,0],[0,0]]`.
    - `test_parent_rung`: `parentRung(P,X)===[P,0]`, `parentRung(P,0)===[K,0]`, `parentRung(K,0)===[0,0]`, `parentRung(0,0)===null`.
    - `test_officer_is_manager_member_is_not` (Review Focus 4):
      - Player U is an AUTH_CREATE officer of park Y and holds a member grant at `[K,0]`.
      - `roleFor(U,K,Y)==='manager'`
      - `roleFor(U,K,0)==='member'`
      - `isManager(U,K,0)===false`
      - with K enabled, `myScopes(U)` contains both tokens with those roles.
    - `test_disabled_kingdom_hides_scopes`: with no `imp_enabled` row for K, `myScopes(U)` has no K-tree entries.
    - `test_grant_requires_manager`: a non-manager actor calling `grant` gets `Status 3`.
- [ ] **Step 2: Run and confirm the tests fail.** Run: `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist tests/Unit/ImpPureTest.php tests/Integration/ImpAccessTest.php`. Expected: FAIL, class not found.
- [ ] **Step 3: Implement the trait and `ImpAccess`** per the Interfaces above. Officer lookup goes through `Ork3::$Lib->authorization->HasAuthority`. `myScopes` reads `ork_authorization` directly for candidate scopes, then confirms each with `isManager`.
- [ ] **Step 4: Run and confirm the tests pass.** Same command. Expected: PASS.
- [ ] **Step 5: Commit**: `Enhancement: IMP — scopes, roles, enable flag, memberships`.

---

### Task 3: ImpTag

**Files:**
- Create: `system/lib/ork3/class.ImpTag.php`, `tests/Integration/ImpTagTest.php`
- Modify: `tests/Unit/ImpPureTest.php`

**Interfaces:**
- `public static function normalize(string $raw): string`:
  - trim and lowercase;
  - runs of whitespace or underscores become `-`;
  - strip everything except `[a-z0-9-]`;
  - collapse repeated `-` and trim `-` from both ends;
  - cut to 40 characters;
  - may return `''`.
- `public function suggest(string $q, int $limit = 10): array` returns `[['id','name','uses']]`. Prefix matches come first, then substring matches; within each group, more uses come first.
- `public function ensure(array $names): array` returns a list of tag ids. It normalizes, drops empties, de-duplicates, and inserts missing tags with `created_by=actor`.
- `public function setPhotoTags(int $photoId, array $names): void` replaces the photo's tags.
- `public function tagsFor(array $photoIds): array` returns `photoId => list<name>`.
- Admin methods. All require `AUTH_ADMIN` and are audited:
  - `adminList(): array` returns `[['id','name','uses','created_at']]`
  - `rename(int $id, string $newName): array`. If the new name exists, it delegates to `merge([$id], existingId)`.
  - `merge(array $sourceIds, int $targetId): array`. In a transaction: `INSERT IGNORE INTO imp_photo_tag (photo, target) SELECT photo, target … WHERE imp_tag_id IN (sources)`, then delete the source rows and source tags.
  - `delete(array $ids): array`

- [ ] **Step 1: Write the failing tests.**
  - Unit:
    - `normalize('  Ditch Battle ')==='ditch-battle'`
    - `normalize('Arts_&_Sciences')==='arts-sciences'`
    - `normalize('--')===''`
    - `normalize(str_repeat('a',60))` has length 40
  - Integration:
    - `test_suggest_prefix_before_substring`: with `war` → `warrior` ranked before `anti-paladin`-style substring hits (create `swarm-x` with a marker).
    - `test_merge_when_photo_has_both` (Review Focus 5): photo carries A and B; `merge([A],B)` leaves the photo with exactly one row, for B, and A no longer exists.
    - `test_rename_onto_existing_merges`.
    - `test_admin_ops_denied_for_non_admin` → Status 3.
- [ ] **Step 2: Run and confirm the tests fail.** Expected: FAIL.
- [ ] **Step 3: Implement `ImpTag`.**
- [ ] **Step 4: Run and confirm the tests pass.**
- [ ] **Step 5: Commit**: `Enhancement: IMP — tag vocabulary and admin tag operations`.

---

### Task 4: ImpMedia (upload processing and storage)

**Files:**
- Create: `system/lib/ork3/class.ImpMedia.php`, `tests/Integration/ImpMediaTest.php`, `tests/fixtures/imp/` (generate fixtures in test setUp with GD; commit only `exif-rotated.jpg`, a small JPEG with Orientation=6, made once with `magick` and kept under 30 KB)
- Modify: `config.dist.php`, `config.dev.php`, `config.test.php`: `define('DIR_IMP', DIR_ASSETS . 'imp/');` (the test config points to a temp dir)

**Interfaces:**
- `const MAX_EDGE = 4000; const THUMB_EDGE = 400; const DISPLAY_EDGE = 1600; const MAX_BYTES = 5242880;` (5 MB: the ceiling for the upload **and** for every stored file)
- `public function process(string $tmpPath, string $clientMime): array`:
  - On success: `['Status'=>0,'FileKey'=>string(32 hex),'Width'=>int,'Height'=>int]`.
  - Rejects with `fail()` for:
    - a file over `MAX_BYTES`: "Photos must be 5 MB or smaller." (only reachable if the browser downsizing in Task 9 was bypassed)
    - a mime outside `image/jpeg|png|webp`: "Upload a JPEG, PNG or WebP photo."
    - an undecodable file: "That file couldn't be read as an image."
  - Steps:
    1. Decode with `imagecreatefromstring`.
    2. For JPEG, apply EXIF orientation via `exif_read_data` (`Orientation` 3/6/8 → rotate 180/−90/90; the mirrored 2/4/5/7 cases are handled too).
    3. Flatten any alpha onto white.
    4. Downscale to `MAX_EDGE` on the long edge.
    5. Write the master `DIR_IMP . {yyyymm}/{key}.jpg` at quality 90. If it encodes over `MAX_BYTES`, re-encode at quality 85, 80 and 75, then shrink by ×0.85 and repeat until it fits. Write plus `{key}_thumb.webp` and `{key}_display.webp` at quality 82 (`_thumb.jpg`/`_display.jpg` when `imagewebp` is missing).
  - Re-encoding drops EXIF.
- `public function path(string $fileKey, string $size): ?string` takes `master|display|thumb`. It finds the yyyymm dir by glob on the key, prefers webp for renditions, and returns null when missing.
- `public function delete(string $fileKey): void` removes all variants.

- [ ] **Step 1: Write the failing tests** (Review Focus 1):
  - `test_rotated_jpeg_stored_upright`: the 60×30 fixture with Orientation=6 yields `Width===30, Height===60`.
  - `test_large_image_downscaled`: a GD-generated 6000×4000 JPEG yields `Width===4000, Height===2667`.
  - `test_master_never_exceeds_5mb`: a 4000×3000 GD image filled with random-noise pixels (which compresses badly) is stored with `filesize(master) <= 5242880`.
  - `test_over_5mb_upload_rejected`: a 5.1 MB file → `Status===1`, `Error==='Photos must be 5 MB or smaller.'`.
  - `test_master_has_no_exif`: `exif_read_data(master)` has no `Orientation` and no `GPSLatitude` keys.
  - `test_png_alpha_flattened`: the master is a JPEG and the corner pixel is white.
  - `test_garbage_rejected`: random bytes with `image/jpeg` → `Status===1` and `Error==="That file couldn't be read as an image."`.
  - `test_delete_removes_all_variants`.
- [ ] **Step 2: Run and confirm the tests fail.**
- [ ] **Step 3: Implement `ImpMedia`.** Key = `bin2hex(random_bytes(16))`. Create directories `0775`.
- [ ] **Step 4: Run and confirm the tests pass.**
- [ ] **Step 5: Commit**: `Enhancement: IMP — upload processing with orientation, downscale, EXIF strip, renditions`.

---

### Task 5: ImpPhoto (create with release, get, search, edit)

**Files:**
- Create: `system/lib/ork3/class.ImpPhoto.php`, `tests/Integration/ImpPhotoTest.php`

**Interfaces:**
- `const RELEASE_VERSION = 'amr-1.0';`
- `public static function attestationText(): array` returns the four statements (they restate §7 of the release; the stored `release_version` is their version), exact copy:
  1. "I took this photo, or I have the photographer's permission to share it."
  2. "Every identifiable person in this photo agreed to its use."
  3. "No one in this photo is under 18."
  4. "I grant the Amtgard Media Release for this photo, with the credit choice selected above."
- `public function create(int $k, int $p, array $in, string $tmpPath, string $mime): array` returns `ok(['PhotoId'=>int])`.
  - `$in` keys: `Title`, `Description`, `CreditRequired` (bool, must be present), `PhotographerIsUploader` (bool), `PhotographerCredit`, `Attest` (array of four truthy flags `permission`, `consent`, `no_minors`, `release`), `FocalX`, `FocalY` (0–1), `Tags` (list of strings).
  - The actor must have a role at `[k,p]`, and IMP must be enabled there.
  - Validation failures, with these exact messages:
    - "Add a title."
    - "Choose whether credit is required."
    - "Enter the photographer's name or handle." (when not the uploader and the credit is blank)
    - "Confirm all four statements to upload."
  - When `PhotographerIsUploader` is true and the credit is blank, the credit defaults to the actor's persona.
  - Calls `impmedia->process`, then inserts the row and sets tags. If the insert fails, the media is deleted.
- `public function get(int $photoId, int $viewerK, int $viewerP): ?array` returns the photo array (`PhotoId, Title, Description, ReleaseVersion, CreditRequired, Credit, FocalX, FocalY, Width, Height, Status, OwnerToken, OwnerName, UploaderId, Tags, Reach` (a list of scope names), `CanEdit, CanManage`), or null if not visible.
- `public function placements(int $photoId): array` returns `[k,p]` pairs: the owner plus each approved share as `[target_kingdom_id,0]`.
- `public function isVisible(int $photoId, int $k, int $p, bool $includeHidden = false): bool`. Visible when any placement is in `ancestors(k,p)` and the status is `active` (or `hidden` when `$includeHidden`).
- `public function search(int $k, int $p, array $f, int $page = 1, int $per = 48): array` returns `['Photos'=>[...thumb rows], 'Total'=>int]`.
  - `$f` keys: `q`, `tags` (list), `credit` (`required|optional|''`), `level` (`amtgard|kingdom|park|''`), `mine` (bool).
  - Visibility is done in SQL: `(owner pair IN ancestors) OR EXISTS approved share with target_kingdom_id IN ancestor kingdom ids where pair park=0`.
  - Only active photos are returned. Ordered `created_at DESC`.
- `public function update(int $photoId, array $in): array`. Only `Title`, `Description`, `Tags` and `FocalX/Y` can change; any `CreditRequired` or release key is ignored. Allowed for the uploader, or a manager of any placement.

- [ ] **Step 1: Write the failing tests.**
  - `test_create_requires_all_attestations`: three of four ticked → the exact message.
  - `test_not_uploader_requires_credit`
  - `test_uploader_credit_defaults_to_persona`
  - `test_member_of_disabled_scope_denied`
  - `test_visibility_flows_down_not_up`: a photo owned at `[K,0]` is visible from `[K,Y]` but not from `[0,0]`; a park photo is not visible from its sibling park.
  - `test_release_terms_immutable`: `update` with `CreditRequired=>false` on a credit-required photo leaves `credit_required=1`, and `release_version` stays `amr-1.0`.
  - `test_search_filters`: `q` matches title, tag and credit; `level=park` returns only park-owned; `mine` returns only the actor's.
  - `test_hidden_excluded_from_search`
- [ ] **Step 2: Run and confirm the tests fail.**
- [ ] **Step 3: Implement `ImpPhoto`.**
- [ ] **Step 4: Run and confirm the tests pass.**
- [ ] **Step 5: Commit**: `Enhancement: IMP — photo upload with release attestation, visibility, search`.

---

### Task 6: ImpShare (approval at every rung)

**Files:**
- Create: `system/lib/ork3/class.ImpShare.php`, `tests/Integration/ImpShareTest.php`

**Interfaces:**
- `public function request(int $photoId): array` returns `ok(['ShareId'=>int,'Target'=>token])`.
  - The target is `parentRung` of the photo's **highest current placement**. Highest means the furthest along the owner's ancestors list.
  - Allowed for the uploader or a manager of the highest placement.
  - Fails with:
    - "Already shared Amtgard-wide." when the highest placement is `[0,0]`
    - "A share request is already waiting." when a pending request exists
    - "Only active photos can be shared." when the photo is not active
  - Re-requesting after a rejection is allowed.
- `public function queue(int $k): array` returns pending shares whose `target_kingdom_id = k` (0 = Amtgard): `[['ShareId','PhotoId','Title','ThumbUrl','From','RequestedBy','RequestedAt','CreditRequired','Credit']]`. Allowed only for a manager of `[k,0]`.
- `public function decide(int $shareId, bool $approve, string $reason): array`.
  - Allowed for a manager of the target.
  - A rejection requires a reason: "Give the uploader a reason."
  - Re-check `status='pending'` inside a transaction. A second decider gets "This request was already decided."
  - Audited.
- `public function historyFor(int $photoId): array` returns all share rows, so the uploader sees rejection reasons.

- [ ] **Step 1: Write the failing tests.**
  - `test_park_photo_climbs_one_rung_at_a_time`:
    1. A request on a park photo in principality P targets `[P,0]`.
    2. Approve it; the next request targets `[K,0]`.
    3. Approve it; the next request targets `[0,0]`, which only an admin can approve.
    4. After that approval, the next request fails with "Already shared Amtgard-wide."
  - `test_member_cannot_decide`: a member of `[K,0]` deciding → Status 3.
  - `test_reject_needs_reason_and_is_visible_to_uploader`
  - `test_double_decide_second_fails`
  - `test_approved_share_makes_photo_visible_in_sibling_park`: after `[K,0]` approves a park-X photo, it is visible from park Y in K.
- [ ] **Step 2: Run and confirm the tests fail.**
- [ ] **Step 3: Implement `ImpShare`.**
- [ ] **Step 4: Run and confirm the tests pass.**
- [ ] **Step 5: Commit**: `Enhancement: IMP — share-up approvals at every rung`.

---

### Task 7: ImpTakedown

**Files:**
- Create: `system/lib/ork3/class.ImpTakedown.php`, `tests/Integration/ImpTakedownTest.php`

**Interfaces:**
- `const HIDE_REASONS = ['no_consent','photographer','minor'];`
- `public function request(int $photoId, string $reason, string $details): array`.
  - Allowed for any role at a scope that can see the photo.
  - `other` requires details: "Tell the reviewers what's wrong."
  - A HIDE_REASONS request sets the photo to `hidden` in the same transaction.
- `public function direct(int $photoId, string $reason, string $note): array`.
  - Allowed for a manager of any scope that can see the photo, judged from that manager's own scopes via `myScopes`.
  - Inserts `kind='direct', status='removed'`, sets the photo to `removed`, calls `impmedia->delete`, and closes any open requests on the photo as `removed`.
  - Audited.
- `public function queue(int $k, int $p): array` returns open requests on photos with a placement equal to `[k,p]`. It is for managers of `[k,p]`; admins at `[0,0]` see all.
- `public function decide(int $takedownId, string $outcome, string $note): array`, where outcome is `'reinstate'|'remove'`.
  - Allowed for a manager of any placement, or an admin.
  - `reinstate` sets the photo back to `active`, but only if no other open HIDE_REASONS request remains.
  - `remove` behaves like `direct`.
  - Audited.
- `public function mine(): array` returns the actor's requests with their outcomes.

- [ ] **Step 1: Write the failing tests.**
  - `test_minor_request_hides_immediately`
  - `test_inappropriate_request_leaves_visible`
  - `test_direct_takedown_by_downstream_manager`: a manager of park Y in K removes a K-owned photo, the files are gone, and the row is kept with status `removed`.
  - `test_member_cannot_direct`
  - `test_reinstate_blocked_while_other_hide_request_open`
  - `test_requester_sees_outcome`
- [ ] **Step 2: Run and confirm the tests fail.**
- [ ] **Step 3: Implement `ImpTakedown`.**
- [ ] **Step 4: Run and confirm the tests pass.**
- [ ] **Step 5: Commit**: `Enhancement: IMP — takedown requests and direct takedowns`.

---

### Task 8: Model + controllers + file endpoint

**Files:**
- Create: `orkui/model/model.Imp.php`, `orkui/controller/controller.Imp.php`, `orkui/controller/controller.ImpAjax.php`, `tests/Integration/ImpFileAccessTest.php`

**Interfaces:**
- `Model_Imp extends Model`: one-line snake_case pass-throughs for every public lib method above, each calling `setActor($this->session->user_id)` first. Also `csrf_token(): string` and `csrf_valid(string $t): bool`, using `session->imp_csrf` and `hash_equals`.
- `Controller_Imp` (template override `../revised-frontend/Imp_{action}.tpl`). Every action requires login. A scope token that can't be resolved, or a viewer with no role, gets `no_authorization`.
  - `index($token = null)`: the library. With no token, redirect to the first entry of `myScopes`. If there is none, show an explanation of how to get access.
  - `upload($token)`, `studio($token)` (photo id via `&photo=` query; optional `&event=`), `queues($token)` (managers only), `access($token)` (managers only; includes the enable toggle when the scope is `[k,0]`).
  - `tags()`: ORK admin only.
  - `file($arg)`: `$arg` = `{photoId}.{size}`, where size is `thumb|display|master`.
    - Streams with `readfile` and the right Content-Type, plus `Cache-Control: private, max-age=300`.
    - Serves the bytes only if the viewer has a role at some scope from which `isVisible` is true. Hidden photos are also served to managers of a placement (for review).
    - Otherwise returns 404 with no body.
  - Every page sets `$ImpScope`, `$ImpScopes` (for the switcher), `$ImpRole`, `$ImpCsrf`.
- `Controller_ImpAjax`: the CSRF header `X-CSRF-Token` is required on every action except `tagsuggest`. Actions read `$_POST`, return the JSON shapes in Global Constraints, and map lib Status 1/3 to JSON 1/3.
  - `upload` (multipart: `photo` file + fields + `scope`) → `{status:0, photo_id}`
  - `search` → `{status:0, photos, total}`. Each photo is `{id,title,credit,credit_required,thumb,owner}`, and `thumb` = `UIR.'Imp/file/{id}.thumb'`.
  - `tagsuggest` (GET `&q=`) → `{status:0, tags:[{name,uses}]}`
  - `photo` → the `get` payload
  - `update`, `sharerequest`, `sharedecide`, `takedownrequest`, `takedowndirect`, `takedowndecide`, `grant`, `revoke`, `setenabled`
  - `myreports` → `{status:0, reports}`
  - `tagrename`, `tagmerge`, `tagdelete` (admin)

- [ ] **Step 1: Write the failing test** (Review Focus 3).
  - `ImpFileAccessTest` drives `ImpPhoto` and `ImpTakedown`.
  - Put the decision logic in `public function canServe(int $uid, int $photoId): bool` on `ImpPhoto` and test it there:
    - active and visible → true;
    - after a `minor` request → false for a member, true for the owner-scope manager;
    - after removal → false for everyone.
- [ ] **Step 2: Run and confirm it fails.**
- [ ] **Step 3: Implement** `ImpPhoto::canServe`, the model and both controllers.
- [ ] **Step 4: Run the tests and smoke-test.**
  - Run the PHPUnit file. Expected: PASS.
  - Smoke-test with curl as the dedicated test account, never the user's session: `curl -b jar 'http://127.0.0.1:19080/orkui/index.php?Route=ImpAjax/tagsuggest&q=war'`. Expected: JSON with `warrior`.
- [ ] **Step 5: Commit**: `Enhancement: IMP — model, page and JSON controllers, access-checked file endpoint`.

---

### Task 9: Library + upload UI (with the tag chip input)

**Files:**
- Create: `Imp_header.tpl` (scope switcher, tabs Library · Upload · Studio · Queues · Access, the no-minors line), `Imp_index.tpl`, `Imp_upload.tpl`, `style/imp.css`, `script/imp/imp-tags.js`, `script/imp/imp-library.js`, `script/imp/imp-upload.js`

**Interfaces:**
- `ImpTags.attach(inputEl, {allowCreate: bool, onChange: fn(list<string>)})` returns `{get(): list<string>, set(list): void}`.
  - Uses a `.kn-ac-results` dropdown, positioned with `tnPositionAcFixed`, with keyboard navigation through `acKeyNav` from `revised.js`.
  - Fetches `ImpAjax/tagsuggest&q=` with a debounce of `AUTOCOMPLETE_DEBOUNCE_MS`.
  - When `allowCreate` is on and no exact match exists (after `ImpCore.normalizeTag`), the last row is `Create "…"`.
  - **Enter** adds the highlighted row, or creates the tag. The input then clears and keeps focus.
  - **Backspace** on an empty input removes the last chip.
  - Chips are `<span class="imp-chip">name<button aria-label="Remove name">×</button></span>`.
- Library: a search box plus a tag filter (`allowCreate:false`), credit (required / optional), level and "Mine" filters, and a responsive thumbnail grid, paginated by "Load more".
  - Clicking a tile opens the detail view inline, in an expanded panel rather than a modal. The panel shows: large display image, title, credit, a credit badge ("Credit required" / "Credit optional") and a link to the release, tags, the reach list, share history, and buttons for Make a post, Edit, Request share up, Report, and Take down (managers).
  - The Report and Take down forms are inline, with reason radios and the no-minors line. Take down confirms in-page: "This removes the photo for every group. Downloads already made can't be recalled."
  - A "My reports" link in the library header lists the viewer's takedown requests and their outcomes (`ImpTakedown::mine`, through a `myreports` Ajax action added to Task 8's list).
  - Empty state: "No photos yet. Upload the first one, or ask another group to share theirs up."
- **Automatic downsizing (browser, before upload).** In `imp-upload.js`, any picked file that is over 5 MB **or** has a long edge over 4000px is redrawn on a canvas (`createImageBitmap(file, {imageOrientation:'from-image'})`) at a long edge of at most 4000px. It is encoded as JPEG at 0.9, stepping down to 0.85, 0.8, 0.75, 0.7, then shrinking by ×0.85 until it is ≤5 MB. Show inline: "We downsized this photo to fit the 5 MB limit (now 3.8 MB)." The step-down loop lives in `ImpCore.downsizePlan(bytes, w, h)` (pure: returns the next `{quality, scale}` step, so it can be unit-tested in Task 11). The canvas encode stays in `imp-upload.js`.
- Upload: file pick or drop, then a preview in which a click or tap sets the focal point (marked with a crosshair).
  - Fields: title, description, tags (`allowCreate:true`).
  - Photographer radio: "I took this photo" or "Someone else took it" (which shows the required credit field). When the uploader took it, the credit field is optional and prefilled with their persona.
  - Credit radio cards with the exact copy from Global Constraints, under the heading "Amtgard Media Release" and a "Read the release" link to `Imp/release`. Under the cards, a one-line statement: "This release lets Amtgard and its kingdoms, parks and events use the photo. It gives no rights to anyone else."
  - The four attestation checkboxes, with the copy from `ImpPhoto::attestationText()` rendered server-side.
  - The submit button stays disabled until every required field is filled.
  - On success, go to the library with the new photo's panel open.

- [ ] **Step 1: Build the pages and script files.** `imp.css` follows the `--ork-*` tokens with dark-mode rules under `html[data-theme="dark"]`. Read `DESIGN.md` and the impeccable craft floor first.
- [ ] **Step 2: Verify in Chrome** (separate tab; test account).
  - Upload a photo with tags `warrior`, then a new `test-tag-xyz` typed and committed with Enter, typing continuing without a click.
  - The search finds it by tag and by credit.
  - Check light and dark mode, at desktop and at 390px wide through the iframe harness.
- [ ] **Step 3: Commit**: `Enhancement: IMP — library, upload with release, typeahead tag chips`.

---

### Task 10: Queues, Access, enable toggle, admin Tag management

**Files:**
- Create: `Imp_queues.tpl`, `Imp_access.tpl`, `Imp_tags.tpl`, `script/imp/imp-admin.js`

**Interfaces:** These pages use the Ajax actions from Task 8.
- **Queues:** two DataTables.
  - *Share requests* (only on `[k,0]` and `a` scopes): thumbnail, title, from, requested by and when, credit and credit requirement, and Approve / Reject. Reject opens an inline reason field.
  - *Takedown requests*: thumbnail, reason, details, filed by and when, and Reinstate / Remove.
- **Access:**
  - A member list (DataTable) with Revoke.
  - Add member, through a player search scoped to the kingdom. It follows the playersearch pattern: `KingdomAjax/playersearch/{k}&q=` for kingdom and park scopes, and the global search for Amtgard.
  - On `[k,0]`, an "IMP is on/off for {kingdom} and its parks" switch with an in-page confirmation.
- **Tags (admin):** a DataTable of every tag with name, uses and created date, row checkboxes, and an "Unused only" filter.
  - Bulk actions: Delete selected, Merge selected into…, where the target is picked with `ImpTags.attach(..., {allowCreate:true})` limited to one chip.
  - Row actions: Rename inline.
  - Every destructive action confirms in-page with the count of affected photos.
  - DataTables `columnDefs` targets are bare class names.

- [ ] **Step 1: Build the pages.**
- [ ] **Step 2: Verify in Chrome.**
  - Request a share from a park photo, approve it as a kingdom officer, then see it from a sibling park.
  - Reject with a reason, and confirm the uploader sees the reason in the photo panel.
  - Merge two tags where one photo carries both.
  - Toggle IMP off for a kingdom; its IMP pages refuse access and its profile link disappears.
- [ ] **Step 3: Commit**: `Enhancement: IMP — approval queues, access grants, enable switch, admin tag management`.

---

### Task 11: imp-core.js (pure studio logic)

**Files:**
- Create: `orkui/template/revised-frontend/script/imp/imp-core.js` (UMD, like `evb-core.js`: `module.exports` or `root.ImpCore`), `tests/js/imp-core.crop.test.js`, `tests/js/imp-core.filters.test.js`, `tests/js/imp-core.text.test.js`, `tests/js/imp-core.zip.test.js`

**Interfaces:**
- `SIZES`: `{ig_square:{w:1080,h:1080,label:'Instagram square'}, ig_portrait:{w:1080,h:1350,label:'Instagram portrait'}, story:{w:1080,h:1920,label:'Story / Reel'}, landscape:{w:1200,h:630,label:'Facebook / X landscape'}}`
- `initialCrop(imgW, imgH, outW, outH, fx, fy) → {x,y,w,h}`: the largest source rectangle with the output's aspect ratio, centered on the focal point and clamped inside the image.
- `panCrop(crop, dx, dy, imgW, imgH)` and `zoomCrop(crop, factor, cx, cy, imgW, imgH, outW, outH)` both return a clamped crop. Zoom-out is capped at the full image; zoom-in is capped so that `crop.w >= outW/4`.
- `applyLook(data:Uint8ClampedArray, look:{kind:'none'|'sepia'|'bw'|'tint', tint:'#rrggbb', strength:0..1, brightness:-1..1, contrast:-1..1})` mutates the data in place.
  - Sepia uses the standard matrix (r' = .393r+.769g+.189b; g' = .349r+.686g+.168b; b' = .272r+.534g+.131b).
  - B&W uses luminance .2126/.7152/.0722.
  - Tint mixes toward the tint color by `strength` on luminance.
  - Brightness and contrast are applied after the look.
- `fitText(measure:fn(text,px)→width, text, maxW, maxLines, startPx, minPx) → {px, lines:list<string>}`: greedy word wrap, stepping the font size down 2px at a time until the text fits in `maxLines`. If it still doesn't fit at `minPx`, the last line is ellipsized.
- `creditRequired(photo) → bool` (true when `photo.credit_required` is truthy).
- `creditLine(credit) → 'Photo: ' + credit`.
- `captionText(credit)`, exact string per Global Constraints.
- `normalizeTag(raw)`: the same rules as `ImpTag::normalize`.
- `downsizePlan(attempt:int) → {quality:number, scale:number}`: attempt 0..4 → quality 0.9, 0.85, 0.8, 0.75, 0.7 with scale 1. Then each further attempt keeps quality 0.7 and multiplies scale by 0.85 (attempt 5 → 0.85, attempt 6 → 0.7225, …).
- `zipStore(files:list<{name:string, data:Uint8Array}>) → Uint8Array`: a store-only (method 0) zip with CRC-32. Used for "Download all sizes"; JPEGs are already compressed, so no library is needed.

- [ ] **Step 1: Write the failing tests.**
  - crop:
    - a 4000×3000 image to `ig_square` with focal (0.5,0.5) gives `{x:500,y:0,w:3000,h:3000}`;
    - focal (0,0) clamps to x=0;
    - `story` from a landscape image keeps the 9:16 ratio within 1px.
  - filters:
    - sepia of pure white `[255,255,255]` → `[255,255,239]` (clamped and rounded);
    - bw of `[255,0,0]` → all channels 54;
    - `none` with brightness 0 and contrast 0 leaves the pixels unchanged.
  - text (Review Focus 2): with a fake `measure = (t,px)=>t.length*px*0.5`, an 80-character title at maxW 760, maxLines 2, startPx 64, minPx 28 returns 2 lines, and `px*0.5*longestLineLen <= 760`.
  - credit and caption: `creditRequired({credit_required:1})===true`, `creditRequired({credit_required:0})===false`, and `captionText('@JennaPhotos')==='Photo: @JennaPhotos'`.
  - zip: unzipping the output with `node:zlib`-free parsing (read the local headers) yields the same names and bytes; the CRC of `'abc'` is `0x352441c2`.
  - normalizeTag: the same four cases as the PHP unit test.
  - downsizePlan: `downsizePlan(0)` → `{quality:0.9,scale:1}`; `downsizePlan(4).quality===0.7`; `downsizePlan(6).scale` ≈ 0.7225.
- [ ] **Step 2: Run and confirm they fail.** Run: `node --no-maglev --test tests/js/imp-core.*.test.js`. Expected: FAIL.
- [ ] **Step 3: Implement `imp-core.js`.**
- [ ] **Step 4: Run and confirm they pass.** Same command. Expected: PASS.
- [ ] **Step 5: Commit**: `Enhancement: IMP — studio core: crop, looks, text fit, credit rules, zip`.

---

### Task 12: Post studio

**Files:**
- Create: `Imp_studio.tpl`, `script/imp/imp-studio.js` (and extend `imp.css`)
- Modify: `orkui/controller/controller.Imp.php::studio`. It provides `$Photo` (from `get`), `$Badge` (heraldry master URL for the scope via `GetHeraldryUrl` with `Size=>'master'` if supported, else the default; Amtgard → `UIR` assets path to `assets/images/clippy_large.png`), and `$UpcomingEvents` (the next 10 events for the scope with name and date, for "Make a post for…").

**Interfaces:**
- Layout:
  - Desktop: a filmstrip (a compact search plus thumbnails) at the left edge, the canvas in the center, and a toolbar above the canvas with Size · Look · Frame · Font · Banner color, plus the Download, Download all sizes and Share buttons.
  - Phone: the canvas is full width and the toolbar becomes a bottom sheet.
  - No side settings panel.
- On-canvas editing:
  - drag to pan the crop (`panCrop`), and wheel or pinch to zoom it (`zoomCrop`);
  - tap the banner title region to edit, through a positioned `contenteditable` overlay that matches the canvas text box;
  - tap the badge to flip it left or right;
  - each size keeps its own crop, starting from `initialCrop` with the photo's focal point.
- Frames: `banner_left`, `banner_crest_right`, `watermark`, `none`, all drawn on the canvas.
  - The banner sits across the lower third and its title uses `fitText`.
  - The credit line sits under the title in the banner frames, at the corner in `watermark`, and as a small corner line in `none`.
  - For a credit-required photo the credit has no off switch (the control is absent, not just disabled, and a `data-tip` says "This photo's release requires credit on every post"). For other photos it is a toggle that starts on.
- Banner color: navy `#14285a` by default. A picker offers Solid / Gradient; the gradient takes two colors and a direction (`→` or `↘`).
- Fonts: Open Sans (already on the page), Cinzel, Grenze Gotisch, IM Fell English, and Pirata One. Load the woff2 files from `style/fonts/` via `FontFace` and `await document.fonts.load` before drawing.
  - Before including each face, the implementer confirms it is SIL OFL-licensed (all four are Google Fonts OFL faces). If one isn't, drop it.
- Export:
  - Render at full size from the **master** (`Imp/file/{id}.master`, loaded on the first export).
  - If the master fetch fails (403/404, Review Focus 3), show the inline error "This photo is no longer available." and export nothing.
  - **Download** → `{slug(title)}-{size}.jpg` via `canvas.toBlob('image/jpeg', 0.92)`.
  - **Download all sizes** renders the four sizes with their crops into `zipStore` → `{slug}-all-sizes.zip`.
  - **Share** is shown only when `navigator.canShare({files:[file]})` is true.
  - After any export, show the caption text with a Copy button.
- "Make a post for…" fills the title with `{event name} · {Mon D}`.

- [ ] **Step 1: Build the studio.**
- [ ] **Step 2: Verify in Chrome**, comparing against the user's examples (`/private/tmp/claude-501/-Users-averykrouse-GitHub-ORK-tobias-ORK3-tobias/f30ce7fc-357b-4eac-ae7e-12216ae5ff67/images/14.png` and `15.png`; copy them into the scratchpad first if they are gone):
  - Each frame at each size: the title wraps, the credit stays visible, and the badge breaks out above the banner in `banner_crest_right`.
  - For a credit-required photo there is no credit toggle.
  - Sepia, B&W and tint look the same in the preview and in the downloaded file.
  - The zip opens with 4 JPEGs at the exact pixel sizes; check with `sips -g pixelWidth -g pixelHeight`.
  - Take the photo down in another tab, then export → the inline error appears.
  - Run at 390px wide.
- [ ] **Step 3: Commit**: `Enhancement: IMP — post studio with on-canvas editing, frames, looks, exports`.

---

### Task 13: Entry points, docs, What's New, e2e

**Files:**
- Modify: `orkui/controller/controller.Kingdom.php` (~L386) and `controller.Park.php` (~L312) to set `$ImpRole` via `Model_Imp::role_for` and `$ImpEnabled`.
- Modify: `Kingdomnew_index.tpl` and `Parknew_index.tpl`:
  - a hero action button `<i class="fas fa-bullhorn"></i> Marketing` → `Imp/index/k{id}` (or `p{id}`), shown when IMP is enabled and `$ImpRole` is set;
  - for managers when IMP is disabled, a `kn-report-group` "Marketing (IMP)" entry in the admin tab → `Imp/access/k{id}`, to turn it on.
- Modify: `Admin_index.tpl` (near L334), adding two `cp-report-list` items: "Marketing (IMP)" → `Imp/index/a` ("Amtgard stock library, share approvals and takedowns") and "IMP tags" → `Imp/tags` ("Rename, merge and clean up stock photo tags").
- Create: `docs/imp-guide.md` (the Amtgard Media Release in plain words, the credit choice, that forks and other ORK installations get no rights to library photos, the no-minors rule, sharing rungs, takedowns, the studio, access).
- Modify: `controller.ImpAjax.php`, adding a `help` action mapping `'imp' => 'imp-guide.md'` (the `SurveyAjax::help` pattern) and a Help button in `Imp_header.tpl`.
- Add a public `release()` action on `Controller_Imp` (no login required) that renders `docs/legal/amtgard-media-release-v1.md` through `GuideDoc::render` in `Imp_release.tpl`. While the file starts with the DRAFT banner, it shows as-is.
- Modify: `NOTICE`, adding a section: "IMP stock photo library content (photos, renditions and their database records) is not part of this repository and is not licensed under the Apache License 2.0. Photos are released only to Amtgard International and its recognized groups under the Amtgard Media Release (docs/legal/amtgard-media-release-v1.md). Installations, forks and derivatives of this software receive no rights to them."
- Modify: `orkui/whats_new_content.php`, adding an entry for IMP. Use the **current** `ORK_VERSION` value; do not bump versions or dates. That happens at release.
- Create: `tests/e2e/imp.spec.ts`.

- [ ] **Step 1: Write the e2e spec**: upload (all attestations) → request share → approve as a kingdom officer → visible from a sibling park → open the studio → download (assert the download file name `*-ig_square.jpg`) → file a `minor` report → the photo disappears from the library search.
- [ ] **Step 2: Run the spec**: `npx playwright test tests/e2e/imp.spec.ts`. Expected: PASS.
- [ ] **Step 3: Add the entry points, guide, help and What's New entry; verify each link in Chrome as an officer, a member and a plain player.** The plain player sees no Marketing button.
- [ ] **Step 4: Run the full PHP and JS suites.**
  - Run: `sh bin/run-unit-tests.sh` (with `-d memory_limit=-1` if needed) and `node --no-maglev --test tests/js/imp-core.*.test.js`.
  - Expected: all pass, including drift-check.
- [ ] **Step 5: Commit**: `Enhancement: IMP — entry points, guide, What's New, e2e`.
