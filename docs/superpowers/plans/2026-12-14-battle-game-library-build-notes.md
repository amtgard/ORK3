# Battle game library: build notes

Running log of deviations from the plan and README, and of facts found while building.
Where the plan and README disagree the README wins; where either disagrees with the real code, the real code wins and the difference is recorded here.

## Phase 1: write and keep

### Deviations from the plan or README

1. **DB helpers are depth-counted.** The README says the `Survey`-style helpers (`fetchAll`, `fetchRow`, `exec`, `abort`) do not count transaction depth. In `YapoMysql`, `BeginTrans`/`CommitTrans` are depth-counted. The README's rule was followed anyway (callees never begin or commit; only `create`/`update`/`delete` own the transaction), so the difference changes nothing observable.
2. **Validation error keys.** `BattleGameCatalog::validateCore` keys errors `core.<field>`; list rows are `<list>.<i>.<field>`, row-level `<list>.<i>`, list-level (row cap) `<list>`. The JS form resolves an error by trimming trailing segments until it finds a control.
3. **`team_count_*` of 0 are treated as unset** by `deriveTotals` (PHP and JS), so "0 teams" cannot zero a total.
4. **Kingdom-share officer rule follows README 5.7**, not the plan's matrix: a park officer does not see a kingdom-visible row; the kingdom share needs `officer_kingdom_ids`. The viewer test matrix reflects the README.
5. **Extra model delegates.** `Model_BattleGame` gained `persona()`, `limits()` and `csrf_current()` so controllers never reference domain classes directly (`orkui/` talks only to the model).
6. **Card `url`** is the literal `index.php?Route=BattleGame/game/{id}` built in the domain (no `UIR` in `system/lib`); the template prefixes nothing.
7. **Fixture facts are illustrative.** Some `research-examples.json` entries carry invented but plausible details (for example Elfland `secret_timing` text, an example.org rules URL for Phoenix Ball). They exercise the schema; they are not claims about those games.
8. **Empty-parameter objectives** are returned by the catalogue as an empty object (`(object)[]`) so they encode as `{}`; JSON read back from older rows may still arrive as `[]`, and the form treats an array as `{}`.
9. **`get()` returns rendered HTML for all eight Markdown fields**, and the source Markdown only when the caller can edit.
10. **Duplicate set rows.** A duplicate mode is a validation error; duplicate purposes and tags are silently deduplicated.
11. **Markdown links.** The Parsedown subclass keeps an anchor only for http, https and mailto (`rel="noopener nofollow ugc"`); other schemes become plain text, and images become their alt text.
12. **Seeding teams** (`seedTeams`) rekeys seeded rows against keys already in the document (`rekey` in `battlegame-edit.js`) so a seeded team can never share a key with another row.
13. **Nav kill switch** reads `BGL_ENABLED` with `!defined(...) ||`, so an install whose `config.php` predates the define keeps the feature on. Only `config.dist.php` was edited.
14. **Colours** for the team swatches in `battlegame.css` are copied from `BattleGameCatalog::TEAM_COLORS` (light and dark). Change one, change the other.

### Not verifiable in this environment

- Playwright specs cannot run here (they need the docker stack at 127.0.0.1:19080).
- The pages were rendered through a throwaway PHP script (controller plus template, output scanned for warnings) and the form was driven in headless Chrome against a stubbed endpoint (load, edit, save payload, server errors on a 390px viewport). The real site CSS tokens (`--ork-*`) were not loaded there, so colours and spacing need a look by eye, including the dark theme.
- The migration is applied to the local `ork_test` only. The docker `ork` and `ork_test` databases need it applied, and `ork3-php8-app` needs a restart, before the pages work there.

### Known gaps

- Class restrictions show as "Class" plus the (empty) subject on the read view; the class name is not resolved there. The form picks the class from a list.
- The view page has an empty `#bgl-layouts` container for phase 6.
- `layoutRefsCleared()` returns 0 until phase 6.
