# Beltline Self-Service + Confirmation Handshake — Implementation Plan

> **For builders (Sonnet):** You execute ONE chunk. Read the spec first: `docs/superpowers/specs/2026-12-20-beltline-self-service-handshake-design.md` (§ references below point into it). Names, columns, JSON keys, ids and copy in the spec are exact — do not rename anything. TDD: write the failing test, run it and see it fail, implement, run it green, commit. If something in the spec is impossible as written, stop and report it instead of improvising.

**Repo:** `/Users/averykrouse/GitHub/ORK-tobias/ORK3-tobias` · **Branch:** `feature/manage-beltline` (after Chunk 0) · PHP 8.5 host, MariaDB in Docker.

---

## Rules every builder follows

1. **Never stage `system/lib/ork3/class.Authorization.php`** (it carries the local `true ||` login bypass). **Never `git add -A` / `git add .` / `git commit -a`.** Stage explicit paths only, from your chunk's owner list. Before every commit run `git diff --cached --stat` and confirm only your files are listed; after `git add`, run `git status --short` (a single missing path makes `git add` stage nothing).
2. Never stage untracked clutter: `assets/imp/`, `.ork3-db.local`, `build/`, `test-results/`, `tools/fuzzy-validator/` output, `/tmp` scripts.
3. Edit only the files in your chunk's **Owns** list. If you need a change elsewhere, report it.
4. No `git stash`, `checkout`, `reset`, `rebase`, `merge`, or `--force` (Chunk 0 is the orchestrator's merge).
5. **Layers:** SQL only in `system/lib/ork3/`. No `$DB->` or `Ork3::$Lib` under `orkui/`. Models are thin pass-throughs; controllers read request + session only.
6. `.tpl` files are **plain PHP**, not Smarty (`{$var}` prints literally). Escape with `htmlspecialchars()`; in JS use `textContent`, never `innerHTML` with server strings.
7. DB code: `$DB->Clear()` before every `Execute`/`ExecuteChecked`/`DataSet`; bind strings with `$DB->name = $value` + `:name`; `(int)`-cast ids before interpolating; writes use `ExecuteChecked()` and check its boolean; `DataSet()` results are read with `while ($rs->Next())`; check `$rs->__ERROR[0][1]` ∈ `['00000', null]`. `mysql_real_escape_string()` is a no-op — never rely on it. yapo drops `null` assignments (use `''` for NOT NULL strings). Do not trust `lastInsertId()==0` as dup-key; read back by the unique value.
8. No native `alert`/`confirm`/`prompt`/`tnConfirm`. Tooltips `data-tip`, never `title`. Dark mode via `html[data-theme="dark"]` + `--ork-*` vars. FontAwesome 7 names.
9. **Never log in as `heraldsbridge` or `admin`, never touch the user's browser session.** curl uses only the dedicated accounts `testuo` (17967; kingdom 21, park 84) and `testaccount` (69194; kingdom 1, park 1), each with its own cookie jar under `/tmp`. The local login bypass accepts any password. Do one login per jar, then only `-b` (never `-c` again).
10. DBs: app DB `ork` = container `ork3-php8-db` (host 19306); PHPUnit DB `ork_test` = container `ork3-php8-test-db` (host **19307**). Migrations go to BOTH via `docker exec -i <container> mariadb -u root -proot <db> < file.sql`.
11. After a schema change locally: reload php-fpm (`docker exec ork3-php8-app sh -c 'kill -USR2 $(ps -eo pid,args | grep "php-fpm: master" | grep -v grep | awk "{print \$1}")'`) and flush memcache (`docker exec ork3-php8-app php -r '$m=new Memcached();$m->addServer("localhost",11211);$m->flush();echo "flushed\n";'`).
12. Commands: `php -l <file>` on every PHP/.tpl you touch; tests with `vendor/bin/phpunit -d memory_limit=-1 --no-coverage <file>` (a "No code coverage driver" warning is harmless). The pre-commit hook auto-formats staged PHP to PSR-12 — that is expected for normal commits.
13. **Commit message format** (heredoc, one commit per chunk unless the chunk says otherwise):
    ```
    git commit -F - <<'EOF'
    Enhancement: <imperative summary, ≤72 chars>

    <2–5 lines: what and why, spec §refs>

    Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>
    EOF
    ```
    Use `Bugfix:` instead of `Enhancement:` only for chunk-internal fixes in Chunk 9.
14. Full e2e suites are NOT run during buildout — only your chunk's tests (+ the listed regressions).

---

## Chunks, ownership and order

| Chunk | Owner | Owns (exclusive) | Depends on |
|---|---|---|---|
| 0 Merge | **ORCHESTRATOR** | merge commit; migrations applied | — |
| 1 Protégé foundation + matrix | builder | `system/lib/ork3/class.Award.php`, `system/lib/ork3/class.AwardExplorer.php`, `system/lib/ork3/class.Report.php` (BeltlineData only), `system/lib/ork3/class.PopulationExplorer.php` (one comment), `orkui/template/default/Reports_populationexplorer.tpl`, `orkui/template/default/Court_detail.tpl` (one line), `tests/Unit/AwardProtegeSqlTest.php` (new), `tests/Unit/AwardBeltlineMatrixTest.php` (new), `tests/Unit/AwardOptionGroupLabelTest.php`, `tests/Unit/PopulationExplorerTest.php` | 0 |
| 2 Migration + Notification | builder | `db-migrations/2026-12-20-beltline-request.sql` (new), `tools/ork-db/manifests/migration-classification.json5`, `system/lib/ork3/class.Notification.php`, `tests/Integration/NotificationAddWithIdTest.php` (new) | 0 |
| 3 Beltline domain | builder | `system/lib/ork3/class.Beltline.php` (new), `tests/Support/BeltlineFixture.php` (new), `tests/Unit/BeltlineTextTest.php` (new), `tests/Integration/BeltlineRequestTest.php`, `tests/Integration/BeltlineEligibilityTest.php`, `tests/Integration/BeltlineResolveTest.php`, `tests/Integration/BeltlineEndTest.php` (all new) | 1, 2 |
| 4 Player lib integration | builder | `system/lib/ork3/class.Player.php`, `tests/Unit/PlayerMilestonesTest.php`, `tests/Unit/JsonServerExposureTest.php`, `tests/Integration/BeltlineReadersTest.php`, `tests/Integration/BeltlinePromotionTest.php`, `tests/Integration/BeltlineMergeTest.php` (new) | 3 |
| 5 Model + controllers | builder | `orkui/model/model.Beltline.php` (new), `orkui/controller/controller.BeltlineAjax.php` (new), `orkui/controller/controller.Player.php`, `orkui/controller/controller.PlayerAjax.php`, `tests/Unit/BeltlineAjaxGuardTest.php` (new) | 3 |
| 6 UI | builder | `orkui/template/revised-frontend/_beltline_card.tpl`, `_beltline_modals.tpl`, `_beltline_assets.tpl` (new), `orkui/template/revised-frontend/Playernew_index.tpl`, `tests/Unit/BeltlineModalsRenderTest.php` (new) | 3 (shapes); live check needs 5 |
| 7 Nav dot (droppable) | builder | `system/lib/ork3/nav_view_helpers.php`, `orkui/template/default/default.theme`, `orkui/template/default/style/orkui.css`, `tests/Integration/NavAttentionCountTest.php` (new) | 3 |
| 8 Release text | builder | `orkui/whats_new_content.php`, `orkui/template/default/docs_modal.tpl` | 6 |
| 9 Integration & verification | ORCHESTRATOR (or one builder it names) | fixes anywhere, one owner at a time | 4, 5, 6, (7), 8 |

```
0 ──► 1 ─┐
0 ──► 2 ─┴─► 3 ──► 4 ─┐
              ├──► 5 ─┼──► (6 live check) ──► 8 ──► 9
              ├──► 6 ─┘
              └──► 7 (optional; may be dropped)
```

- **Parallel:** 1 ∥ 2. After 3: 4 ∥ 5 ∥ 6 ∥ 7 (disjoint files). 6 builds markup/JS against the spec contract immediately; its curl/HTML checks (step 6.9) wait until 5 is committed.
- **Sequential:** 0 → {1,2} → 3 → {4,5,6,7} → 8 → 9.
- Parallel builders share one working tree: commit only your own paths, and re-run `git diff --cached --stat` right before committing.

---

## Chunk 0 — Merge `feature/paragon-apprentice-chain` (ORCHESTRATOR ONLY)

Builders do not run this.

1. `git status --short` — expect only ` M system/lib/ork3/class.Authorization.php` and `?? assets/imp/`. Leave both alone.
2. Preview: `git merge-tree --write-tree --name-only HEAD feature/paragon-apprentice-chain` → expect exactly one conflict: `orkui/template/revised-frontend/Playernew_index.tpl`.
3. `git merge --no-ff --no-commit feature/paragon-apprentice-chain`.
4. Resolve `Playernew_index.tpl`: the single conflict hunk (≈2143–2237) is the old "My Associates" card (`$_maPeerageLabels`) on the PAC side vs the My Beltline card on HEAD. **Keep the HEAD (manage-beltline) side entirely; drop the PAC side** (its only change there was adding `'Apprentice' => 'Apprentices'` to a card that no longer exists). Confirm the three PAC hunks that auto-merged are present: `grep -n "'Apprentice' => 'Apprentice to'\|'Apprentice' => 'Apprentices'\|'Lords-Page', 'Page', 'Apprentice'\]" orkui/template/revised-frontend/Playernew_index.tpl` → 3 lines (`$_blPeerLabels`, `$_blAssocLabels`, `$_isPeerageTitleRow`). No conflict markers: `grep -c '^<<<<<<<\|^>>>>>>>' …` → 0.
5. `git add orkui/template/revised-frontend/Playernew_index.tpl` plus the auto-merged PAC paths (`git diff --cached --name-only` should list the 15 PAC files). Verify `class.Authorization.php` is **not** staged.
6. Compare to merge-tree: `git diff --cached --stat` vs `git merge-tree --write-tree HEAD feature/paragon-apprentice-chain` tree for every file except the resolved template (`git diff <merge-tree-oid> --cached -- . ':!orkui/template/revised-frontend/Playernew_index.tpl'` → empty).
7. `git commit --no-verify -m "Merge feature/paragon-apprentice-chain into feature/manage-beltline"` (`--no-verify`: the hook would reformat upstream PHP).
8. Apply the Apprentice migration to both DBs (idempotent):
   `docker exec -i ork3-php8-db mariadb -u root -proot ork < db-migrations/2026-12-19-apprentice-award.sql`
   `docker exec -i ork3-php8-test-db mariadb -u root -proot ork_test < db-migrations/2026-12-19-apprentice-award.sql`
9. Baseline: `vendor/bin/phpunit -d memory_limit=-1 --no-coverage tests/Unit/PopulationExplorerTest.php` → **expect 1 failure** (`testLesserPeerageLabelNamesItsThreeOrders`, P1) — Chunk 1 fixes it.

---

## Chunk 1 — Protégé foundation + sponsor matrix (`class.Award.php` & friends)

Spec: §7, §7.1, §11 rows 10–15.

**1.1 Failing tests.** Create `tests/Unit/AwardBeltlineMatrixTest.php`:

```php
<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class AwardBeltlineMatrixTest extends TestCase
{
    public function testMatrixIsExactlyTheSevenPathways(): void
    {
        $this->assertSame([
            'Squire'      => ['Knight'],
            'Man-At-Arms' => ['Knight', 'Squire'],
            'Page'        => ['Knight', 'Squire', 'Man-At-Arms'],
            'Apprentice'  => ['Paragon'],
        ], Award::BeltlineSponsorMatrix());
    }

    public function testSelfServiceRanksExcludeLordsPage(): void
    {
        $this->assertSame(['Squire', 'Man-At-Arms', 'Page', 'Apprentice'], Award::BeltlineSelfServiceRanks());
        $this->assertNotContains('Lords-Page', Award::BeltlineSelfServiceRanks());
    }

    /** @return array<string, array{0: list<string>, 1: list<string>}> */
    public static function holders(): array
    {
        return [
            'knight'          => [['Knight'], ['Squire', 'Man-At-Arms', 'Page']],
            'squire'          => [['Squire'], ['Man-At-Arms', 'Page']],
            'man-at-arms'     => [['Man-At-Arms'], ['Page']],
            'paragon'         => [['Paragon'], ['Apprentice']],
            'knighted squire' => [['Squire', 'Knight'], ['Squire', 'Man-At-Arms', 'Page']],
            'knight+paragon'  => [['Knight', 'Paragon'], ['Squire', 'Man-At-Arms', 'Page', 'Apprentice']],
            'master'          => [['Master'], []],
            'lords page'      => [['Lords-Page'], []],
            'page'            => [['Page'], []],
            'apprentice'      => [['Apprentice'], []],
            'nothing'         => [[], []],
        ];
    }

    /** @dataProvider holders */
    #[\PHPUnit\Framework\Attributes\DataProvider('holders')]
    public function testSponsorRanksFor(array $held, array $expected): void
    {
        $this->assertSame($expected, Award::BeltlineSponsorRanksFor($held));
    }

    public function testIneligibleCopy(): void
    {
        $this->assertSame('A Squire is taken by a Knight. No such award is on record for Jo, so they can\'t take one here. A kingdom officer can record it.', Award::BeltlineSponsorIneligibleText('Squire', 'Jo'));
        $this->assertStringStartsWith('A Person-at-Arms is taken by a Knight or Squire.', Award::BeltlineSponsorIneligibleText('Man-At-Arms', 'Jo'));
        $this->assertStringStartsWith('A Page is taken by a Knight, Squire or Person-at-Arms.', Award::BeltlineSponsorIneligibleText('Page', 'Jo'));
        $this->assertStringStartsWith('An Apprentice is taken by a Paragon.', Award::BeltlineSponsorIneligibleText('Apprentice', 'Jo'));
        $this->assertSame("That title can't be used for this association.", Award::BeltlineSponsorIneligibleText('Lords-Page', 'Jo'));
    }
}
```

Create `tests/Unit/AwardProtegeSqlTest.php` with these assertions (one test method each):
- `ProtegePeerageLabels()` keys `=== Award::ProtegePeerages()` and every value has exactly keys `one`, `many`, `to`; `['Man-At-Arms']['one'] === 'Person-at-Arms'`, `['Apprentice']['to'] === 'Apprentice to'`.
- `sqlProtegePredicate()` default contains `"COALESCE(alias.peerage, a.peerage) IN ('Squire','Man-At-Arms','Lords-Page','Page','Apprentice')"`, contains `'ka.kingdomaward_id IS NULL OR ka.is_title = 1 OR alias.award_id IS NOT NULL'`, contains `"LIKE '%woman%at%arms%'"`.
- `sqlProtegePredicate('ma','a','alias','ka',['Apprentice'])` contains `IN ('Apprentice')` and does **not** contain `woman`.
- `sqlProtegePredicate('ma','a','alias','ka',['Page','Squire','Bogus'])` contains `IN ('Squire','Page')` (canonical order, unknown dropped).
- `sqlProtegePredicate('ma','a','alias','ka',[])` `=== '(1 = 0)'`; `sqlProtegePeerage(..., [])` `=== 'NULL'`; `sqlProtegeOrder(..., [])` `=== '1'`.
- `sqlProtegePeerage()` contains `"THEN 'Man-At-Arms'"`; with `['Apprentice']` it does not.
- `sqlProtegeOrder()` contains `"WHEN 'Squire' THEN 1"` and `"WHEN 'Apprentice' THEN 5"` and `'ELSE 6'`.
- `sqlProtegePredicate('m a')` throws `InvalidArgumentException`.
- `sqlProtegePredicate('x','y','z','w')` uses `x.custom_name`, `y.peerage`, `z.award_id`, `w.is_title`.

Add to `tests/Unit/AwardOptionGroupLabelTest.php` one test: `$this->assertSame('Associate Titles', Award::OptionGroupLabelFor($this->row(['KingdomAwardName' => 'Protégé', 'AwardName' => 'Protégé', 'Peerage' => 'Apprentice', 'IsTitle' => 1]), $this->pseudo));`.

In `tests/Unit/PopulationExplorerTest.php::testLesserPeerageLabelNamesItsThreeOrders` change the two asserts to `'Squire / Page / Man-At-Arms / Apprentice held'` and `['Squire', 'Page', 'Man-At-Arms', 'Apprentice']`, and rename the method `testLesserPeerageLabelNamesItsFourOrders`.

Run: `vendor/bin/phpunit -d memory_limit=-1 --no-coverage tests/Unit/AwardBeltlineMatrixTest.php` → fails (undefined method). Same for `AwardProtegeSqlTest.php`. (`PopulationExplorerTest` now passes; `AwardOptionGroupLabelTest` passes already — keep it as a regression pin.)

**1.2 Implement in `class.Award.php`** (next to `ProtegePeerages()`), exactly as spec §7/§7.1: `ProtegePeerageLabels()`, private `protegeList(?array $peerages): array` (null → full list; else `array_values(array_filter(self::ProtegePeerages(), fn ($p) => in_array($p, $peerages, true)))`), private `assertSqlAlias(string ...$aliases): void` (regex `/^[a-z_][a-z0-9_]*$/i`, else `throw new InvalidArgumentException('Bad SQL alias')`), `sqlProtegePredicate`, `sqlProtegePeerage`, `sqlProtegeOrder`, `BeltlineSponsorMatrix`, `BeltlineSelfServiceRanks`, `BeltlineSponsorRanksFor`, `BeltlineSponsorIneligibleText`. Use the exact SQL text forms from spec §7 (spacing as in the test strings: `IN ('A','B')` with no spaces after commas; `COALESCE(alias.peerage, a.peerage)` with one space after the comma). Holder display names: `['Knight' => 'Knight', 'Squire' => 'Squire', 'Man-At-Arms' => 'Person-at-Arms', 'Paragon' => 'Paragon']`; join: 1 → `A`, 2 → `A or B`, 3 → `A, B or C`; article `An` when `{One}` starts with a vowel letter, else `A`. Update the `ProtegePeerages()` docblock to mention the new helpers.

**1.3 `class.AwardExplorer.php`** (≈1092 switch): add `case 'Apprentice':` with the other Associate Titles cases.

**1.4 `class.Report.php` `BeltlineData`:** replace the `$beltWhere` strings with
```php
$ranks = $mode === 'Paragon' ? ['Apprentice'] : ['Squire', 'Man-At-Arms', 'Page', 'Lords-Page'];
$beltWhere = Award::sqlProtegePredicate('ma', 'a', 'alias', 'ka', $ranks);
```
and the selected `COALESCE(alias.peerage, a.peerage) AS peerage` in the relationships query with `Award::sqlProtegePeerage('ma', 'a', 'alias', 'ka', $ranks) . ' AS peerage'`. Do not touch anything else in `class.Report.php` (revoked filter stays).

**1.5 Text fixes:** `class.PopulationExplorer.php` comment above `'lesser_peerage'` → `// Squire, Page, Man-At-Arms and Apprentice (spec 2026-12-20): Lords-Page is not included, hence the explicit label.` `Reports_populationexplorer.tpl:366` and `:388` → `Squire / Page / Man-At-Arms / Apprentice held`; `:389` `<dd>` → `Squire, Page, Man-At-Arms and Apprentice. Lords-Page is not included.` `Court_detail.tpl:3857` → `['Squire', 'Man-At-Arms', 'Page', 'Lords-Page', 'Apprentice']`.

**1.6 Verify:** `php -l` each PHP file; run `AwardBeltlineMatrixTest`, `AwardProtegeSqlTest`, `AwardOptionGroupLabelTest`, `PopulationExplorerTest`, `AwardCatalogueMapsTest`, `AwardOptionGroupsTest` → all green. Integration regression: `vendor/bin/phpunit -d memory_limit=-1 --no-coverage tests/Integration/AwardExplorerTest.php` green.

**1.7 Commit** the 10 owned paths: `Enhancement: Protégé SQL helpers, beltline sponsor matrix, Apprentice grouping`.

---

## Chunk 2 — Migration + `Notification::AddWithId` / `Retire`

Spec: §4.1, §4.2, §9.1.

**2.1 Migration.** Create `db-migrations/2026-12-20-beltline-request.sql` with the exact contents of spec §4.1. Append the §4.2 entry to `tools/ork-db/manifests/migration-classification.json5` after the `2026-12-19-apprentice-award.sql` line (add the comma to that line; the file must still end `  }\n}`). Apply twice to each DB (idempotency):
```
for i in 1 2; do docker exec -i ork3-php8-db mariadb -u root -proot ork < db-migrations/2026-12-20-beltline-request.sql; done
for i in 1 2; do docker exec -i ork3-php8-test-db mariadb -u root -proot ork_test < db-migrations/2026-12-20-beltline-request.sql; done
docker exec ork3-php8-db mariadb -u root -proot ork -e "SHOW CREATE TABLE ork_beltline_request\G" | grep -c uq_pending   # 1
docker exec ork3-php8-test-db mariadb -u root -proot ork_test -e "SHOW TABLES LIKE 'ork_beltline_request'"     # 1 row
```
Then php-fpm reload + memcache flush (Rule 11). Drift check alone: `php tools/ork-db/cli.php drift-check --strict` → exit 0 (do **not** run `bin/run-ork-db-checks.sh`; it redeploys `ork_test`).

**2.2 Failing test** `tests/Integration/NotificationAddWithIdTest.php` (copy setUp/tearDown style of `tests/Integration/LegendNotificationTest.php`: skip if `!ork3_test_db_available()`, `LegendFixture::create()`, track people, delete their `notification` rows, `cleanup()`):
- `test_add_with_id_returns_new_id`: `$id = (new Notification())->AddWithId($p, 'beltline_request', "O'Brien <b>x</b>", '/x')`; `assertGreaterThan(0, $id)`; `fixture->value('notification', 'message', 'notification_id = '.$id)` `=== "O'Brien <b>x</b>"`; type and link match.
- `test_add_with_id_skips_legend`: Legend player (`addPlayer($park, 'lg', 2020)`) → `0`, and `count('notification', 'mundane_id = '.$legend) === 0`.
- `test_add_with_id_rejects_bad_id`: `AddWithId(0, ...)` → 0.
- `test_add_keeps_one_or_zero_contract`: `Add($p, 't', 'm')` `=== 1`; `Add(0, 't', 'm')` `=== 0`.
- `test_message_cut_to_400`: message of 450 `é` → stored `mb_strlen === 400`.
- `test_retire_dismisses_without_owner`: id from AddWithId; `Retire($id)`; `dismissed_at` not null; `Retire(0)` no exception.
Run → fails (undefined method).

**2.3 Implement** in `class.Notification.php` per spec §9.1 (`AddWithId`, `Add` as wrapper, `Retire`). Keep `esc()` (used by the recommendation helpers). Run the test green, plus `tests/Integration/LegendNotificationTest.php` and `tests/Integration/PassDownNotificationTest.php` green.

**2.4 Commit** 4 paths: `Enhancement: ork_beltline_request migration; Notification AddWithId and Retire`.

---

## Chunk 3 — `Beltline` domain class

Spec: §5, §6 (all), §7.1 (hold), §9.2. Read `system/lib/ork3/class.Legend.php` first (`rows`, `transaction`, `refuse`, `asUtf8mb4` NOT needed).

**3.1 Fixture** `tests/Support/BeltlineFixture.php` (check how `tests/bootstrap.php` loads `tests/Support/*.php`; if it requires them by glob nothing else is needed, otherwise add `require_once __DIR__ . '/../Support/BeltlineFixture.php';` at the top of each Beltline test):

```php
final class BeltlineFixture
{
    public LegendFixture $legend;
    public int $park; public int $kingdom;
    /** @var list<int> */ private array $people = [];
    /** @var list<int> */ private array $awardIds = [];
    public static function create(): self;              // LegendFixture::create(); park = firstParkId(); kingdom = kingdomIdForPark(park)
    public function pdo(): PDO;                          // $this->legend->pdo()
    public function player(string $suffix, int $legendYear = 0): int;   // addPlayer($this->park, ...)['mundane_id'], tracked
    public function ka(int $awardId, bool $titleOnly = true): int;       // kingdomaward_id in $this->kingdom for award_id (is_title = 1 when $titleOnly), 0 if none
    public function awardIdFor(string $peerage): int;    // SELECT MIN(award_id) FROM ork_award WHERE peerage = ?
    /** Insert an active ork_awards row (holder = $mundaneId). Returns awards_id. */
    public function grant(int $mundaneId, int $awardId, int $givenById = 0, string $date = '2015-06-01', int $kaId = -1): int;
    public function revoke(int $awardsId): void;         // UPDATE ork_awards SET revoked=1, stripped_from=mundane_id, mundane_id=0, revocation='Test revoke'
    public function setFlag(int $mundaneId, string $col, int $v): void;  // col ∈ suspended|penalty_box|is_legend|active; Legend::clearMemo()
    public function awardRow(int $awardsId): array;      // SELECT * FROM ork_awards WHERE awards_id = ?
    public function requestRow(int $requestId): array;   // SELECT * FROM ork_beltline_request WHERE beltline_request_id = ?
    public function notices(int $mundaneId, string $type): array;  // rows of ork_notification for that user/type
    public function cleanup(): void;
}
```
`grant()` inserts `kingdomaward_id` = `$kaId >= 0 ? $kaId : ka($awardId, false)`, `mundane_id`, `award_id`, `given_by_id`, `date`, `note = ''`, `at_park_id = park`, `at_kingdom_id = kingdom`, `at_event_id = 0`, `custom_name = ''`, `by_whom_id = 0`, `entered_at = NOW()`, `park_id`, `kingdom_id`; tracks the id. `cleanup()` (ids from `$people` imploded): `DELETE FROM ork_beltline_request WHERE sponsor_id IN (…) OR associate_id IN (…)`; `DELETE FROM ork_notification WHERE mundane_id IN (…)`; `DELETE FROM ork_awards WHERE mundane_id IN (…) OR stripped_from IN (…) OR given_by_id IN (…)` plus `awards_id IN (tracked)`; `DELETE FROM ork_danger_audit WHERE method_call LIKE 'Beltline::%'`; then `$this->legend->cleanup()`. Every DB call uses `DB_PREFIX`.

Standard test skeleton (all Beltline integration tests):
```php
protected function setUp(): void
{
    if (!ork3_test_db_available()) { $this->markTestSkipped('Test database is not available.'); }
    Legend::clearMemo();
    $this->f = BeltlineFixture::create();
    if ($this->f->ka(16) === 0 || $this->f->ka(203) === 0 || $this->f->ka(14) === 0 || $this->f->ka(15) === 0) {
        $this->markTestSkipped('Sandbox kingdom lacks belt title kingdom awards.');
    }
}
protected function tearDown(): void { if (isset($this->f)) { $this->f->cleanup(); } }
/** A Knight sponsor and a plain associate. */
private function knightAndPlayer(): array { $k = $this->f->player('bk'); $this->f->grant($k, $this->f->awardIdFor('Knight')); return [$k, $this->f->player('bp')]; }
```

**3.2 Failing unit test** `tests/Unit/BeltlineTextTest.php`:
- `Beltline::checkDate('2020-02-29') === '2020-02-29'`; `checkDate('2019-02-29') === null`; `'1982-12-31'` → null; `'1983-01-01'` → same; `date('Y-m-d', strtotime('+1 day'))` → same; `+2 day` → null; `'05/01/2020'` → null; `''` → null.
- `noticeText('beltline_request', ['Sponsor' => 'Sir A', 'Associate' => 'Jay', 'Other' => 'Sir A', 'Title' => 'Squire', 'Since' => 'May 2019', 'AskedBy' => 'sponsor']) === 'Sir A has named you as their Squire (since May 2019). Confirm or decline on your My Beltline card.'`; the `AskedBy => 'associate'` variant and each of `beltline_confirmed`, `beltline_declined`, `beltline_expired`, `beltline_relinquished`, `beltline_released` match spec §9.2 exactly; unknown type → `''`; a 500-char persona yields `mb_strlen(...) <= 400`.
- `Beltline::RELINQUISHED_REASON === 'Relinquished by recipient'`, `RELEASED_REASON === 'Released by sponsor'`, both `strlen <= 50`.
- `Beltline::KINGDOM_GUIDANCE === "Every kingdom has different traditions or guidelines on which associations are permissable. Your kingdom may not allow At-Arms to take Pages, for example. Ensure you are following your kingdom's standards for belted association."` (verbatim, including "permissable"; do not "fix" the spelling).

**3.3 Failing integration tests.** One method per bullet; assert `Status` and `Code` exactly.

`tests/Integration/BeltlineRequestTest.php`:
- request as sponsor (`'associate'` side, Knight → Squire ka): Status 0; `Request.Direction === 'outgoing'`, `OtherIs === 'associate'`; one `pending` row with `pending_key === "$k:$p:16"`, `requested_by_id = $k`; one `beltline_request` notice for `$p`, its id `=== notification_id`; **zero** new `ork_awards` rows for `$p`.
- request as associate (`'peer'` side naming the Knight): Status 0; `pending_key === "$k:$p:16"`; notice goes to `$k`.
- note `'<script>alert(1)</script>Hi'` stored as `'alert(1)Hi'`.
- refusals: uid 0 → 5 `not_logged_in`; suspended requester → 3 `account_restricted`; `'friend'` → `bad_direction`; self → `self`; unknown id → `player_not_found`; other is Legend / suspended / penalty_box → `unavailable` and no notice row; ka of another kingdom (pick any ka with `kingdom_id <> $this->f->kingdom` and award 16) → `bad_title`; a non-title ka (`ka(203, false)` where `is_title = 0`, skip if none) → `bad_title`; Lord's Page ka (`ka(13)`) → `bad_title`; dates `'1982-01-01'` and `+3 days` → `bad_date`; 401-char note → `note_too_long`.
- duplicates: existing active Squire row given by `$k` to `$p` (fixture `grant($p, 16, $k)`) → `already_recorded`; second identical request → `already_pending`; mirror (other side asks while first pending) → `incoming_exists` with `RequestId` = first id.
- cooldown: decline then re-request by same requester → `cooldown`; responder can still request the mirror → Status 0.
- limits: with 10 pending outgoing (10 different associates) the 11th → `limit_pending`; 10 created in 24 h (withdraw each after creating, to stay under the pending cap) → 11th `limit_daily`.

`tests/Integration/BeltlineEligibilityTest.php` (spec §7.1; build each sponsor with `grant($sponsor, awardIdFor(<peerage>))` — for Squire/Man-At-Arms/Page holders grant award 16/14/15 directly):
- Allowed, sponsor-initiated (`'associate'` side) **and** recipient-initiated (`'peer'` side), each → Status 0: Knight→Squire(16), Knight→Man-at-Arms(14), Knight→Page(15), Squire→Man-at-Arms, Squire→Page, Man-at-Arms→Page, Paragon→Apprentice(203). (Use a data provider: `[holderPeerageOrAwardId, kaAwardId]` × `['associate', 'peer']`.)
- Refused `sponsor_not_eligible` in both directions: Page→Squire, Squire→Squire, Man-at-Arms→Squire, Man-at-Arms→Man-at-Arms, Knight→Apprentice, Master→Squire/Page/Apprentice (`awardIdFor('Master')`), Lord's-Page holder (award 13)→Page, Apprentice holder→Page, Paragon→Squire, no awards→Page.
- Revoked qualifying award: `grant` Knight then `revoke` → Squire request `sponsor_not_eligible`.
- Alias counts: grant the sponsor a Man-at-Arms via a kingdom alias ka mapped to award 14 whose name ≠ base name (query `SELECT kingdomaward_id FROM ork_kingdomaward WHERE kingdom_id = ? AND award_id = 14 AND name <> 'Man-at-Arms' AND is_title = 1 LIMIT 1`, skip if none) → Page request Status 0.
- `options()` for a Squire sponsor (`'associate'` side): Titles contain no award 13; Squire and Apprentice titles `Allowed === false` with `Reason === Award::BeltlineSponsorIneligibleText(<rank>, <persona>)`; Man-at-Arms and Page `Allowed === true`. For `'peer'` side naming a Page-only holder: `Blocked` non-null, `Titles === []`.
- Confirm after loss: Squire sponsor requests Page; revoke the sponsor's Squire row; responder `confirm` → `sponsor_not_eligible`; request row still `pending`; no new award row.
- `Beltline::sponsorRanks()` for a Knight who also holds a Squire row → `['Squire','Man-At-Arms','Page']`; for a Master → `[]`.

`tests/Integration/BeltlineResolveTest.php`:
- confirm by responder: Status 0, `OtherIs` correct for the confirmer's side; exactly one new active `ork_awards` row with `kingdomaward_id` = request ka (≠ 0), `mundane_id = associate`, `given_by_id = sponsor`, `note` stripped, `at_park_id`/`at_kingdom_id` = associate's, `by_whom_id = requester`; request `confirmed`, `pending_key` NULL, `awards_id` set; responder's notice `dismissed_at` not null; requester has one `beltline_confirmed` notice; one `danger_audit` row `method_call = 'Beltline::confirm'`.
- confirm by requester → 3 `not_yours`; by stranger → 3 `not_yours`; second confirm → `not_open` and still one award row.
- idempotent: officer row added (`grant($p, 16, $k)`) while pending → confirm links that `awards_id`, no second row.
- decline by responder: `declined`, notice retired, `beltline_declined` to requester, no award row; decline by requester → 3. withdraw by requester: `withdrawn`, notice retired, no message to responder; withdraw by responder → 3.
- expiry: set `expires_at = NOW() - INTERVAL 1 DAY` via PDO; `pendingFor($p)` returns no Incoming; row `expired`; requester has `beltline_expired`; `confirm` → `not_open`.
- Legend sweep: make sponsor a Legend (`setFlag`) → `pendingFor($p)` expires the request.
- `pendingFor` shapes: Incoming row keys exactly the spec PendingRow keys; `NotificationId` matches.
- `pendingIncomingCount($p)` = 1 while pending; 0 for the requester; 0 after expiry.

`tests/Integration/BeltlineEndTest.php`:
- associate ends a confirmed Squire link: Status 0, `Side === 'recipient'`, `Reason === 'Relinquished by recipient'`; row `revoked = 1`, `mundane_id = 0`, `stripped_from = associate`, `revoked_by_id = associate`, `revoked_at = CURDATE()`, `revocation = 'Relinquished by recipient'`; sponsor has `beltline_relinquished`; audit row `Beltline::end`.
- sponsor ends one: `Released by sponsor`, associate gets `beltline_released`.
- Lord's Page row (`grant($p, 13, $k)`) can be ended by either party.
- stranger → 3 `not_yours`; a non-belt award (grant Knight to `$p`, end it) → `not_association`; second end → `already_ended`; either party Legend → 3 `legend`.
- After end: `Beltline::forPlayer($p)['Peers'] === []`; `Report::BeltlineData(['KingdomId' => $kingdom])['Relationships']` has no row with `RecipientId == $p`; `(new Player())->GetRevokedAwardsForPlayer(['Token' => <park officer session token>, 'MundaneId' => $p])` lists the row with `revocation`/reason text `Relinquished by recipient` (inspect the returned keys and assert on the reason field; officer via `$this->f->legend->addParkOfficer($this->f->park)` and `addSession()`; `unset($_SESSION['is_authorized_mundane_id'])` before the call).
- `(new Player())->ReactivateAward(['Token' => <officer token>, 'AwardsId' => $id])` restores: `revoked = 0`, `mundane_id = $p`, `revocation = ''`; `forPlayer` shows it again.

Run each → fails (`Class "Beltline" not found`).

**3.4 Implement `system/lib/ork3/class.Beltline.php`** exactly per spec §6 (signatures §6.3, validation order §6.4, options §6.5, confirm §6.6, decline/withdraw §6.7, end §6.8, sweep/onMerge §6.9, heldPeerages/sponsorRanks §7.1, noticeText §9.2, pendingIncomingCount §10.8). Implementation notes:
- Class docblock like `Legend`'s, stating it must never be added to `orkservice/Json/index.php`. No constructor.
- `persona(int $id): string` and `player(int $id): ?array` (`mundane_id, persona, park_id, kingdom_id, suspended, penalty_box, is_legend`) private helpers.
- Use `NOW()`/`CURDATE()`/`INTERVAL` on the DB clock for every time comparison (never PHP `date()` for those), except `checkDate()`, which uses PHP's date for "tomorrow".
- After every committed transition, side effects in individual `try { … } catch (Throwable $e) { error_log('Beltline: ' . $e->getMessage()); }`.
- `pendingFor` calls `sweep()` then two SELECTs (`requested_by_id <> uid` = Incoming, `= uid` = Outgoing) joined to `ork_mundane` (other persona) and `ork_kingdomaward`/`ork_award` (TitleName, Peerage), `ORDER BY created_at DESC`.

**3.5 Verify:** `php -l system/lib/ork3/class.Beltline.php`; run the 5 new test files green; `tests/Unit/DataSetClearLintTest.php` green (it lints `system/lib/ork3/*.php`); `tests/Unit/JsonServerExposureTest.php` still green.

**3.6 Commit** 7 paths: `Enhancement: Beltline domain — requests, eligibility matrix, confirm, relinquish/release`.

---

## Chunk 4 — Player lib integration (`class.Player.php`)

Spec: §6.9 (merge hook), §11 rows 5–7, 18, 32; §12 hidden list.

**4.1 Failing tests.**
- `tests/Unit/JsonServerExposureTest.php::testInternalHelpersAreHidden`: append to `$hidden` every name listed in spec §12 "JSON gateway" bullet (`Beltline/*`, `Notification/AddWithId`, `Notification/Retire`, `Award/sqlProtege*`, `Award/ProtegePeerageLabels`, `Award/Beltline*`). Run → green already (that's fine: it pins them).
- `tests/Unit/PlayerMilestonesTest.php`: add `testApprenticePeerGivesBecameApprenticeMilestone` mirroring `testSuppressesBeltlineAliasedTitleWhenPeerMilestoneExists` with `BeltlinePeers => [['PeerId' => 9, 'Persona' => 'Dame Wren', 'TitleName' => 'Apprentice', 'Peerage' => 'Apprentice', 'Date' => '2021-03-04']]` → a milestone `description === 'Became Apprentice to Dame Wren'`, and an Apprentice title award row with `AliasPeerage`/`Peerage` `Apprentice` produces no "Earned the title" duplicate.
- `tests/Integration/BeltlineReadersTest.php` (BeltlineFixture skeleton):
  - pending request (either direction) is invisible: `Beltline::forPlayer` both parties empty; `GetBeltlineForPlayer(['Token' => <self session token>, 'MundaneId' => $p])['Peers'] === []`; `Report::BeltlineData` has no row for `$p`.
  - after confirm: `GetBeltlineForPlayer` Peers row has keys `AwardsId, PeerId, Persona, TitleName, Peerage, Date` and `AwardsId` = the new row; sponsor's `Associates` has `RecipientId = $p`; `MyAssociates` still de-duplicated.
  - P3: a non-title ka mapped to 203 (`ka(203, false)` with `is_title = 0`; skip if none) granted with `given_by_id = $k` does **not** appear in `forPlayer`, `GetBeltlineForPlayer` Peers, `Titles`, nor Paragon-mode `BeltlineData`.
  - legacy WAA: `grant($p, <Custom Award award_id>, $k, kaId: <its ka>)` then `UPDATE ork_awards SET custom_name = 'Woman at Arms'` → appears in `forPlayer` Peers with `Peerage === 'Man-At-Arms'`.
- `tests/Integration/BeltlinePromotionTest.php`:
  - confirmed Squire link `$k`→`$p`; snapshot `awardRow($id)`; grant `$p` a Knight award, then a Paragon, then a Master (`grant($p, awardIdFor(...))`); `awardRow($id)` unchanged (`awards_id`, `mundane_id`, `given_by_id`, `revoked = 0`, `revocation`, `date`); `forPlayer($p)['Peers']` still lists `$k`; `BeltlineData(['KingdomId' => $kingdom])` still has `RecipientId == $p, GiverId == $k`; and `$p` is in `AllKnightIds`.
  - same for an Apprentice link after the Apprentice gets a Paragon award (`BeltlineData(['KingdomId' => …, 'Mode' => 'Paragon'])` still shows it).
  - also grant through the real officer path once: `(new Player())->AddAward([...])` as a park officer of `$p`'s park (Token, RecipientId `$p`, `AwardId` = Knight award id, `Date`, `ParkId` = park, `GivenById` 0, `Rank` 0, `Note` '') → link row unchanged.
- `tests/Integration/BeltlineMergeTest.php`: `$a` has a pending outgoing request and a confirmed link (via confirm); `MergePlayer` `$a` into `$b` (read `MergePlayer`'s request keys and auth at `class.Player.php` `function MergePlayer`; call it as an ORK admin from `addOrkAdmin()` + `addSession()`): the pending request is `withdrawn` with `pending_key` NULL; the confirmed request row now has `sponsor_id`/`associate_id`/`requested_by_id` = `$b`; responder's notice retired.

Run → readers/merge tests fail.

**4.2 Implement in `class.Player.php`:**
- `GetBeltlineForPlayer`: keep the auth gate, `ViewerMundaneId` logic, `MyAssociates` de-dup and the Titles block. Replace the two peer/associate queries (and `$peerCase/$peerOrder/$peerFilter`) with `$bl = Beltline::forPlayer($mundaneId); $peers = $bl['Peers']; $associates = $bl['Associates'];`.
- Titles query: apply spec §11 row 6 replacement exactly, building the protégé literal list from `Award::ProtegePeerages()` and `Award::sqlProtegePredicate()`.
- `GetPlayerMilestones`: `$peerLabels = array_map(static fn (array $l): string => $l['one'], Award::ProtegePeerageLabels());` (outputs unchanged).
- `MergePlayer`: immediately after the `foreach ($_rehome as $_q) { … }` loop insert the `Beltline::onMerge($_lf, $_lt)` guard from spec §6.9.
- No other Player changes (do not touch `_authorizePlayerProfileViewer`, `AddAward`, `revoke_award`, `ReactivateAward`).

**4.3 Verify:** `php -l`; run the 5 test files + `tests/Integration/PlayerProfileTest.php` + `tests/Integration/PlayerMergeReconciliationTest.php` + `tests/Unit/PlayerMilestonesTest.php` green.

**4.4 Commit** 6 paths: `Enhancement: Player beltline readers via Beltline::forPlayer; merge re-homes requests`.

---

## Chunk 5 — Model + controllers

Spec: §8.

**5.1 Failing test** `tests/Unit/BeltlineAjaxGuardTest.php` (pattern: `tests/Integration/LegendAjaxOriginTest.php`; `require_once DIR_UI . 'controller/controller.BeltlineAjax.php';`, instantiate with `newInstanceWithoutConstructor()`):
- `requireLogin`, `requirePost`, `sameOrigin`, `envelope`, `jsonOut`, `idArg`, `field` are all `private`.
- `idArg('12') === 12`, `idArg('12a') === 0`, `idArg('-3') === 0`, `idArg(null) === 0`.
- `sameOrigin` cases copied from `LegendAjaxOriginTest` (same expectations).
- Public methods of the class (excluding constructor and inherited) are exactly `['options', 'request', 'confirm', 'decline', 'withdraw', 'end']` (sorted compare).
- `Model_Beltline` (require `DIR_UI . 'model/model.Beltline.php'`) has public methods exactly `for_player, pending_for, options, request, confirm, decline, withdraw, end, holds_peerage, sponsor_ranks, guidance, labels, peerages`, and `(new ReflectionClass(Model_Beltline::class))->newInstanceWithoutConstructor()->guidance() === Beltline::KINGDOM_GUIDANCE`.
Run → fails (file missing).

**5.2 Implement** `orkui/model/model.Beltline.php` (spec §8.1 verbatim + docblock like `Model_Legend`) and `orkui/controller/controller.BeltlineAjax.php` (spec §8.2). Each action:
```php
public function confirm($p = null)
{
    $uid = $this->requirePost();
    $r = $this->Beltline->confirm($uid, $this->idArg($p));
    $this->envelope($r, ['requestId' => $r['RequestId'] ?? 0, 'otherIs' => $r['OtherIs'] ?? '', 'association' => $r['Association'] ?? null]);
}
```
`options`: `requireLogin()`, reads `$_GET['OtherIs']`, `$_GET['OtherId']` (`idArg`), extra = `other, sponsor, associate, titles, blocked`. `request`: `requirePost()`, `$_POST` fields `OtherIs`, `OtherId`, `KingdomAwardId`, `Date`, `Note`; extra = `request`. `decline`/`withdraw`: extra `requestId`. `end`: extra `awardsId, side, reason`. `envelope()` failure payload: `['status' => …, 'error' => …, 'code' => (string) ($r['Code'] ?? '')]` + `['requestId' => (int) $r['RequestId']]` when set.

**5.3 `controller.Player.php`:** apply spec §8.3 exactly (pending before notifications; replace the raw-SQL block). Confirm afterwards: `grep -n "global \$DB\|\$DB->\|MySponsors\|BeltlineTitleOptions" orkui/controller/controller.Player.php` → no output.

**5.4 `controller.PlayerAjax.php`:** delete the three branches (spec §8.4). `grep -n "beltline" orkui/controller/controller.PlayerAjax.php` → no output. `php -l` both controllers.

**5.5 Verify (unit):** `BeltlineAjaxGuardTest`, `tests/Integration/LegendAjaxOriginTest.php`, `tests/Unit/PlayerAjaxAddAwardTest.php`, `tests/Integration/PlayerAjaxTest.php` green.

**5.6 Verify (curl)** — Chunk 2's table must exist. Save as `/tmp/bl-curl.sh` (`#!/bin/bash`, run with `bash /tmp/bl-curl.sh`):
```bash
#!/bin/bash
set -u
B='http://localhost:19080/orkui/index.php?Route='
SQL() { docker exec ork3-php8-db mariadb -u root -proot ork -N -e "$1"; }
rm -f /tmp/bl-a.txt /tmp/bl-b.txt
# Fixture: make testuo (17967) a Knight for the duration
KNIGHT=$(SQL "SELECT MIN(award_id) FROM ork_award WHERE peerage='Knight'")
SQL "INSERT INTO ork_awards (kingdomaward_id,mundane_id,award_id,given_by_id,date,note,at_park_id,at_kingdom_id,at_event_id,custom_name,by_whom_id,entered_at,park_id,kingdom_id) VALUES (0,17967,$KNIGHT,0,'2010-01-01','',84,21,0,'',0,NOW(),84,21)"
KAW=$(SQL "SELECT LAST_INSERT_ID()")   # NOTE: separate connection — re-read instead:
KAW=$(SQL "SELECT MAX(awards_id) FROM ork_awards WHERE mundane_id=17967 AND award_id=$KNIGHT AND entered_at > NOW() - INTERVAL 5 MINUTE")
curl -s -c /tmp/bl-a.txt "${B}Login/login" --data "username=testuo&password=x" -o /dev/null
curl -s -c /tmp/bl-b.txt "${B}Login/login" --data "username=testaccount&password=x" -o /dev/null
echo "-- options (A sponsor, B associate) — expect Squire(16) Allowed true, Apprentice Allowed false, no award 13"
curl -s -b /tmp/bl-a.txt "${B}BeltlineAjax/options&OtherIs=associate&OtherId=69194"; echo
echo "-- options (B names A as peer) — same titles, evaluated for A"
curl -s -b /tmp/bl-b.txt "${B}BeltlineAjax/options&OtherIs=peer&OtherId=17967"; echo
echo "-- GET on a write route — expect status 1 must be a POST"
curl -s -b /tmp/bl-a.txt "${B}BeltlineAjax/request"; echo
echo "-- foreign Origin — expect status 3"
curl -s -b /tmp/bl-a.txt -H 'Origin: https://evil.example' -X POST "${B}BeltlineAjax/request" --data OtherIs=associate; echo
echo "-- no session — expect status 5"
curl -s -X POST "${B}BeltlineAjax/request" --data OtherIs=associate; echo
echo "-- Lord's Page — expect bad_title"
LP=$(SQL "SELECT kingdomaward_id FROM ork_kingdomaward WHERE kingdom_id=1 AND award_id=13 AND is_title=1 LIMIT 1")
curl -s -b /tmp/bl-a.txt -X POST "${B}BeltlineAjax/request" --data OtherIs=associate --data OtherId=69194 --data KingdomAwardId=$LP --data Date=2020-05-01; echo
echo "-- Apprentice by a non-Paragon — expect sponsor_not_eligible"
curl -s -b /tmp/bl-a.txt -X POST "${B}BeltlineAjax/request" --data OtherIs=associate --data OtherId=69194 --data KingdomAwardId=7558 --data Date=2020-05-01; echo
echo "-- request Squire (ka 16 = kingdom 1 Squire) — expect status 0"
R=$(curl -s -b /tmp/bl-a.txt -X POST "${B}BeltlineAjax/request" --data OtherIs=associate --data OtherId=69194 --data KingdomAwardId=16 --data Date=2020-05-01 --data-urlencode 'Note=<b>Spring</b> War'); echo "$R"
RID=$(echo "$R" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["request"]["RequestId"] ?? 0;')
SQL "SELECT note, status, pending_key FROM ork_beltline_request WHERE beltline_request_id=$RID"   # expect 'Spring War' pending 17967:69194:16
echo "-- confirm as requester — expect status 3 not_yours"
curl -s -b /tmp/bl-a.txt -X POST "${B}BeltlineAjax/confirm/$RID"; echo
echo "-- confirm as B — expect status 0, otherIs peer"
C=$(curl -s -b /tmp/bl-b.txt -X POST "${B}BeltlineAjax/confirm/$RID"); echo "$C"
AID=$(echo "$C" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["association"]["AwardsId"] ?? 0;')
SQL "SELECT kingdomaward_id, mundane_id, given_by_id, note, revoked FROM ork_awards WHERE awards_id=$AID"   # 16 69194 17967 'Spring War' 0
echo "-- release as A — expect status 0, reason Released by sponsor"
curl -s -b /tmp/bl-a.txt -X POST "${B}BeltlineAjax/end/$AID"; echo
SQL "SELECT revoked, mundane_id, stripped_from, revocation, revoked_by_id FROM ork_awards WHERE awards_id=$AID"   # 1 0 69194 'Released by sponsor' 17967
SQL "SELECT type FROM ork_notification WHERE mundane_id IN (17967,69194) AND type LIKE 'beltline_%' ORDER BY notification_id"
# Cleanup
SQL "DELETE FROM ork_awards WHERE awards_id IN ($KAW,$AID)"
SQL "DELETE FROM ork_beltline_request WHERE sponsor_id IN (17967,69194) OR associate_id IN (17967,69194)"
SQL "DELETE FROM ork_notification WHERE mundane_id IN (17967,69194) AND type LIKE 'beltline_%'"
```
Expected output is annotated in the script. If a step returns `{"status":5}` mid-run, a concurrent login stole the session: re-run the whole script.

**5.7 Commit** 5 paths: `Enhancement: BeltlineAjax endpoints and model; drop controller beltline SQL`.

---

## Chunk 6 — UI (`Playernew_index.tpl` + three partials)

Spec: §9.3, §10.1–§10.7, §11 rows 1, 2, 5, 17. Template data available (from Chunk 5): `$MyBeltline`, `$BeltlinePending`, `$BeltlineLabels`, `$ProtegePeerages`, `$BeltlineMyRanks`, `$Notifications`, `$isOwnProfile`, `$Player`.

The template is tab-indented: check with `awk '/^\t/{c++} END{print c+0}' <file>`; if the Edit tool fails to match, do the edit with a small Python script anchored on unique lines (`python3 -I`), applying edits bottom-to-top so line numbers stay valid.

**6.1 Create `_beltline_card.tpl`** per spec §10.2 markup contract (first line `<?php if (empty($isOwnProfile)) return; ?>`). Local helper closures prefixed `$_bl…`; `$_blSince = fn ($d) => ($d && $d !== '0000-00-00' && strtotime($d)) ? date('M Y', strtotime($d)) : '';`. Group rows by `Peerage` in `$ProtegePeerages` order. The live region `#pn-bl-live` is inside the card.

**6.2a Failing render test** `tests/Unit/BeltlineModalsRenderTest.php`:
```php
<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class BeltlineModalsRenderTest extends TestCase
{
    private function render(): string
    {
        $isOwnProfile = true;
        $BeltlineGuidance = Beltline::KINGDOM_GUIDANCE;
        $BeltlineLabels = Award::ProtegePeerageLabels();
        $ProtegePeerages = Award::ProtegePeerages();
        $BeltlineMyRanks = ['Squire', 'Man-At-Arms', 'Page'];
        $Player = ['MundaneId' => 5, 'ParkId' => 1, 'Persona' => 'Tester'];
        ob_start();
        include ORK3_ROOT . '/orkui/template/revised-frontend/_beltline_modals.tpl';
        return (string) ob_get_clean();
    }

    public function testGuidanceIsVerbatimVisibleAndBeforeSubmit(): void
    {
        $html = $this->render();
        $needle = htmlspecialchars(Beltline::KINGDOM_GUIDANCE);   // apostrophe renders as &#039;
        $this->assertSame(1, substr_count($html, $needle), 'guidance rendered exactly once');
        $add = strpos($html, 'id="pn-bl-add-overlay"');
        $note = strpos($html, $needle);
        $submit = strpos($html, 'id="pn-bl-add-submit"');
        $this->assertNotFalse($add);
        $this->assertNotFalse($submit);
        $this->assertTrue($add < $note && $note < $submit, 'inside the Add modal, above the submit button');
        $this->assertMatchesRegularExpression('/<div class="pn-bl-guidance" id="pn-bl-guidance" role="note">\s*<i class="fas fa-circle-info" aria-hidden="true"><\/i>/', $html);
        // Not hidden, not a tooltip, not tied to one direction:
        $tag = substr($html, strrpos(substr($html, 0, $note), '<div class="pn-bl-guidance"'), 200);
        $this->assertStringNotContainsString('hidden', $tag);
        $this->assertStringNotContainsString('data-direction', $tag);
        $this->assertStringNotContainsString('data-tip', $tag);
    }

    public function testNotOwnProfileRendersNothing(): void
    {
        $isOwnProfile = false;
        ob_start();
        include ORK3_ROOT . '/orkui/template/revised-frontend/_beltline_modals.tpl';
        $this->assertSame('', trim((string) ob_get_clean()));
    }
}
```
The partial must therefore depend only on these variables (plus `UIR`). Run → fails (file missing).

**6.2 Create `_beltline_modals.tpl`** per §10.3/§10.4 (Add modal with direction radios, person combobox, titles container, date, note, consent line, **the kingdom-guidance note (spec §10.3 item 7, exact markup, rendered from `$BeltlineGuidance` only — never retype the string in the template or JS)**, banner, buttons; Relinquish/Release modal). Both overlays `class="pn-overlay"`, `role="dialog" aria-modal="true"`, `hidden`-free (visibility via `pn-open`). The direction radios must not show/hide the guidance note. Add the `.pn-bl-guidance` light + dark styles from spec §10.3 to `_beltline_assets.tpl`. Run 6.2a green.

**6.3 Create `_beltline_assets.tpl`**: `<style>` with every class in §10.7 + dark rules + the 700px/480px media queries + `prefers-reduced-motion`; `<script>window.PnBeltline = …</script>` (§10.1); `<script>` IIFE implementing §10.5 (delegated actions, add modal flow, options fetch, search with `tnPositionAcFixed`, Flatpickr init, note counter, focus management, Escape/backdrop close, live region, error/network handling). No `innerHTML` with server data; build nodes with `document.createElement` + `textContent`.

**6.4 Edit `Playernew_index.tpl`** (find by content, not by line number):
1. Delete the `/* My Beltline card */` CSS block (the `.pn-beltline-*` rules ≈462–559, including their dark overrides; stop before the next unrelated section comment).
2. Replace the old My Beltline card (from `<!-- My Beltline -->` through its closing `</div>` before the next section) with `<?php include __DIR__ . '/_beltline_card.tpl'; ?>`.
3. Replace the Take Associate + End Association modal block (from `<!-- … Take Associate Modal` comment through the `<?php endif; // isOwnProfile ?>` that closes it) with `<?php include __DIR__ . '/_beltline_modals.tpl'; ?>`.
4. Delete the JS IIFE from the `// My Beltline — self-service associations` banner comment through its closing `})();` (the one immediately before `// Username availability check`). Then insert `<?php include __DIR__ . '/_beltline_assets.tpl'; ?>` on the line right after the `</script>` that closes that script block (≈9278 before edits).
5. In `PnConfig`, delete `beltlineTitleOptions: …,`. `grep -n "sessionUserId" Playernew_index.tpl`: if the only remaining line is the PnConfig key, delete it too.
6. About-tab Peers card: delete the `$_blPeerLabels = [...]` line; heading becomes `htmlspecialchars($BeltlineLabels[$_bp['Peerage']]['to'] ?? $_bp['Peerage'])`. Associates card: delete `$_blAssocLabels`; heading `htmlspecialchars($BeltlineLabels[$_ba['Peerage']]['many'] ?? $_ba['Peerage'])`.
7. Awards tab: `$_isPeerageTitleRow = in_array($detail['Peerage'] ?? '', $ProtegePeerages ?? [], true);`.
8. Notification loop: spec §9.3 (map + icon map before the loop; icon; `pna-notif-actionable`; actions block). Add CSS for `.pna-notif-actionable` (light: `background:#fffaf0; box-shadow: inset 3px 0 0 #b7791f;` dark: `background: rgba(183,121,31,.15)`), `.pna-notif-item { flex-wrap: wrap; }`, `.pna-notif-actions`, `.pna-notif-result` to the existing `.pna-notif-*` CSS block (light + dark).
9. Delete the now-unused `$_blPeerageLabels` if it survived.

**6.5 Static checks:**
```
php -l orkui/template/revised-frontend/Playernew_index.tpl
for f in orkui/template/revised-frontend/_beltline_*.tpl; do php -l "$f"; done
grep -n "pn-beltline\|pnFixedAcPosition\|beltline_take\|beltline_end\|beltline_playersearch\|BeltlineTitleOptions\|MySponsors\|tnConfirm" orkui/template/revised-frontend/Playernew_index.tpl orkui/template/revised-frontend/_beltline_*.tpl
#   → only the pre-existing pnaDismissAllNotifs tnConfirm guard may remain; nothing else
grep -n "innerHTML" orkui/template/revised-frontend/_beltline_assets.tpl          # → none (or only clearing: el.innerHTML = '')
grep -nE "\balert\(|\bconfirm\(|\bprompt\(" orkui/template/revised-frontend/_beltline_assets.tpl   # → none
grep -n ' title="' orkui/template/revised-frontend/_beltline_*.tpl                 # → none
```
Extract and syntax-check the JS: `python3 -I -c "import re,sys;s=open(sys.argv[1]).read();b=re.findall(r'<script>(.*?)</script>',s,re.S);open('/tmp/bl.js','w').write('\n'.join(re.sub(r'<\?=.*?\?>','0',x) for x in b))" orkui/template/revised-frontend/_beltline_assets.tpl && node --check /tmp/bl.js`.

**6.6–6.8 Rendering checks (after Chunk 5 is committed).** Reuse `/tmp/bl-curl.sh` steps up to the request (stop before confirm), then:
```
curl -s -b /tmp/bl-b.txt "${B}Player/profile/69194" > /tmp/bl-b.html
grep -c 'data-bl-action="confirm"' /tmp/bl-b.html     # 2 (notification + Waiting for you)
grep -c 'pn-bl-incoming-row' /tmp/bl-b.html           # 1
curl -s -b /tmp/bl-a.txt "${B}Player/profile/17967" > /tmp/bl-a.html
grep -c 'pn-bl-row-pending' /tmp/bl-a.html            # 1
grep -c 'data-bl-action="withdraw"' /tmp/bl-a.html    # 1
grep -c 'Awaiting their confirmation' /tmp/bl-a.html  # 1
curl -s -b /tmp/bl-a.txt "${B}Player/profile/69194" | grep -c 'pn-bl-card'    # 0 (not own profile)
```
After confirming as B: A's profile has `data-bl-action="release"` once; B's has `data-bl-action="relinquish"` once. Guidance note in the rendered page: `grep -c 'permissable. Your kingdom may not allow At-Arms to take Pages' /tmp/bl-a.html` → 1 and `grep -c 'role="note"' /tmp/bl-a.html` ≥ 1. Run the script's cleanup lines afterwards.

**6.9 Browser check** (test account only, never the user's session): in a new Chrome tab, log in as `testuo` (any password), open `Player/profile/17967`, force the tab visible, and check light + dark (`html[data-theme]` toggle) at desktop width and at 390px via the iframe harness (`resize_window` is a no-op). Verify: card, add modal (both directions, disabled options show reasons; the kingdom-guidance note is visible above "Send request" when opened from "Add a peer" AND from "Add an associate", and stays visible after toggling the direction radios; readable and wrapping at 390px in light and dark), notification buttons, relinquish/release modal, focus return, Escape, no console errors, computed heading colours in dark mode. If Chrome is unavailable, report it and skip.

**6.10 Commit** 5 paths: `Enhancement: My Beltline card with pending requests, notification Confirm/Decline, relinquish/release`.

---

## Chunk 7 — Nav attention dot (separate; may be dropped)

Spec: §10.8.

**7.1 Failing test** `tests/Integration/NavAttentionCountTest.php` (BeltlineFixture skeleton): stranger → 0; after a Knight requests `$p` as Squire: `nav_attention_count($p) >= 1` (pending + unread notice = 2), `nav_attention_count($k) === 0` until a notice is added; after `MarkAllRead($p)` → 1 (pending only); after expiry (`expires_at` in the past) and MarkAllRead → 0; `nav_attention_count(0) === 0`.

**7.2 Implement:** the helper in `system/lib/ork3/nav_view_helpers.php` (spec §10.8, exact); `default.theme` changes (spec §10.8); `orkui.css` classes (grep `sr-only` first; reuse an existing visually-hidden class if present, else add `.nav-sr-only`). Keep the nav markup otherwise byte-identical.

**7.3 Verify:** test green; `php -l system/lib/ork3/nav_view_helpers.php orkui/template/default/default.theme`; `curl -s -b /tmp/bl-b.txt "${B}Player/profile/69194" | grep -c nav-attention-dot` → 1 while B has a waiting request, 0 after it resolves (use the Chunk 5 script steps + cleanup). Page logged out: `curl -s "${B}Kingdom/profile/1" | grep -c nav-attention` → 0.

**7.4 Commit** 4 paths: `Enhancement: Nav dot for waiting beltline requests and unread notices`.

---

## Chunk 8 — Release text

1. `orkui/whats_new_content.php`: add one item to the newest unreleased entry if one exists for the upcoming release (look at the top of `$WHATS_NEW_ITEMS`); otherwise do **not** bump `WHATS_NEW_VERSION`/`ORK_VERSION` — add a commented `// TODO(release): ` block with the item and report it. Item: `['icon' => 'fas fa-link', 'title' => 'Manage your beltline', 'body' => 'Add your peers and associates from My Amtgard. The other person confirms before anything shows on a profile. Knights take Squires, People-at-Arms and Pages; Squires take People-at-Arms and Pages; People-at-Arms take Pages; Paragons take Apprentices. Either of you can relinquish or release a belt later; it is kept as a revocation an officer can restore.']`.
2. `orkui/template/default/docs_modal.tpl`: add one article (id `my-beltline`, title `My Beltline`) to the section that documents the player profile / My Amtgard (find it by `grep -n "My Amtgard" docs_modal.tpl`), same content in HTML. Follow the in-file quoting rules (body is innerHTML: escape `'` as `\'`, use `&amp;`). Validate: extract the `<script>`, `node --check`; extract `var ORKDOC_DATA = {…};`, append `module.exports=ORKDOC_DATA;`, `node -e "const d=require('/tmp/docs.js');const ids=d.sections.flatMap(s=>s.articles.map(a=>a.id));if(new Set(ids).size!==ids.length)throw 'dup';console.log(ids.includes('my-beltline'))"` → `true`.
3. `php -l orkui/whats_new_content.php`. Commit 2 paths: `Enhancement: What's New and docs for My Beltline`.

---

## Chunk 9 — Integration & verification (ORCHESTRATOR)

1. `git log --oneline master..HEAD` shows the merge + chunks 1–8 (7 optional). `git status --short` shows only the Authorization bypass and untracked clutter.
2. **Tests:**
   ```
   vendor/bin/phpunit -d memory_limit=-1 --no-coverage --testsuite unit
   vendor/bin/phpunit -d memory_limit=-1 --no-coverage tests/Integration/NotificationAddWithIdTest.php tests/Integration/BeltlineRequestTest.php
   ```
   then each of `BeltlineEligibilityTest`, `BeltlineResolveTest`, `BeltlineEndTest`, `BeltlineReadersTest`, `BeltlinePromotionTest`, `BeltlineMergeTest`, `NavAttentionCountTest`, `PlayerProfileTest`, `PlayerMergeReconciliationTest`, `LegendNotificationTest`, `PassDownNotificationTest`, `AwardExplorerTest`, `PopulationExplorerRunTest`, `PlayerAjaxTest`, `LegendAjaxOriginTest` (one file per run if the suite runner rejects multiple paths). All green; zero skipped Beltline tests (a skip means `ork_test` lacks the table or belt kas — fix the sandbox, don't accept the skip).
3. **Layering:** `git show enforcement/layering-gate-on-master:bin/check-layering.sh > /tmp/check-layering.sh && sh /tmp/check-layering.sh --range master..HEAD` → exit 0 (if the script can't run outside its branch, fall back to the greps). Greps (all → no output):
   ```
   grep -nE '\$DB->|Ork3::\$Lib|global \$DB' orkui/controller/controller.BeltlineAjax.php orkui/model/model.Beltline.php orkui/template/revised-frontend/_beltline_*.tpl
   grep -n 'global \$DB' orkui/controller/controller.Player.php
   grep -rn "beltline_take\|beltline_end\|beltline_playersearch\|MySponsors\|BeltlineTitleOptions\|pnFixedAcPosition" orkui system
   grep -rnE "IN \(13, ?14, ?15, ?16\)|\[13, ?14, ?15, ?16\]|award_id IN \(13" orkui system/lib/ork3
   grep -n "Beltline" orkservice/Json/index.php
   ```
4. **Representation audit re-grep** (spec §11): `grep -rn "'Squire', 'Man-At-Arms'" system/lib/ork3 orkui` — every hit is either `Award::ProtegePeerages()`/`BeltlineSponsorMatrix()`, `AwardExplorer::PEERAGE`, the PopulationExplorer `lesser_peerage` list, `Report::BeltlineData`'s Knight list, or `Court_detail.tpl`; any other literal list is a miss to fix. `grep -rn "Lords-Pages\|People-at-Arms\|Person-at-Arms to" orkui system/lib/ork3` → only `ProtegePeerageLabels()`.
5. **DB:** both migrations present in `ork` and `ork_test` (`SHOW TABLES LIKE 'ork_beltline_request'` on both; `SELECT peerage FROM ork_award WHERE award_id=203` = `Apprentice` on both); re-apply both files once more to each DB (idempotent, no errors); classification entry present (`grep -n 2026-12-20-beltline-request tools/ork-db/manifests/migration-classification.json5`); `php tools/ork-db/cli.php drift-check --strict` exit 0. php-fpm reload + memcache flush.
6. **End-to-end curl:** `bash /tmp/bl-curl.sh` (Chunk 5) — all annotated expectations hold; then the Chunk 6.6 HTML checks.
7. **Officer path unchanged:** in `ork`, as a park officer test session (create one with SQL only if the test accounts lack authority — never use the user's account), or by reading the code path: `Player::AddAward` with `GivenById` writes immediately, no `ork_beltline_request` row. Revoked Titles shows "Released by sponsor"/"Relinquished by recipient" rows and Reactivate restores (covered by `BeltlineEndTest`).
8. **Explorers:** `curl -s -b /tmp/bl-a.txt "${B}Reports/beltline_explorer&KingdomId=21"` contains no Apprentice rows; the Paragon mode URL (find it in `Kingdomnew_index.tpl`) contains Apprentices and none of "Kingdom Cryer", "Rainbow Fae", "Chocobo Wrangler", "Apprentice Healer".
9. **Dark mode + mobile checklist** (browser, test account, both themes, desktop + 390px): **kingdom-guidance note shown verbatim (incl. "permissable") above Send request in BOTH directions** ("Add a peer" and "Add an associate", and after toggling the radios), `role="note"`, info icon, readable contrast in light and dark, wraps at 390px; `grep -rn "permissable" orkui system/lib/ork3` → exactly one hit, the `Beltline::KINGDOM_GUIDANCE` constant; `tests/Unit/BeltlineModalsRenderTest.php` green; card columns stack < 700px; buttons ≥ 40px; notification actions wrap; no horizontal scroll (`document.documentElement.scrollWidth <= innerWidth`); pending rows read without colour; disabled title options show their reason; modals fit and trap focus; headings' computed colours readable in dark; nav dot visible and ringed in both themes (if Chunk 7 shipped).
10. Update `docs/superpowers/specs/2026-04-23-manage-beltline-design.md` header with one line: `**Superseded by** docs/superpowers/specs/2026-12-20-beltline-self-service-handshake-design.md.` (orchestrator commit). Record the sixth deliberate global player search (spec §8.5) in the project memory index (orchestrator, not a builder).

## Addendum: custom alias write-in

Backend half (this chunk): migration `db-migrations/2026-12-20b-beltline-request-alias.sql` (+ classification entry), `Beltline::request()` trailing `$customName`/`$aliasPeerage` (model and `BeltlineAjax/request` pass `CustomName`/`AliasPeerage` through), `Beltline::cleanCustomName()`, `customAlias` in the options payload (`CustomAlias` in the domain result), request rows with `CustomName`/`AliasPeerage`, and confirm writing the Custom Title row. Tests: `tests/Integration/BeltlineCustomAliasTest.php`, `cleanCustomName` cases in `tests/Unit/BeltlineTextTest.php`, pass-through guard in `tests/Unit/BeltlineAjaxGuardTest.php`; `BeltlineResolveTest` expects the two new request-row keys. Design: see the spec's "Addendum: custom alias write-in". The UI half (`_beltline_*.tpl`, `Playernew_index.tpl`) is a separate chunk coded against that contract.

After the migration, apply it to both DBs, reload php-fpm and flush memcache (rule 11) before running the tests or curl checks.
