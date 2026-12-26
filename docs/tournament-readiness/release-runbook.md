# Tournament module release runbook (database)

For the release that ships the tournament module. Production has never run any of these migrations. They exist only on `feature/tournament-module`, so production is running each one for the first time.

**Order (required):** read-only pre-checks → backup → migrations in filename order → reload php-fpm → deploy code → post-checks.

---

## 1. What runs

These are 37 files in `db-migrations/`. Run them in this order, which is filename order:

```
2026-03-18-participant-number.sql
2026-03-18-tournament-module-additions.sql
2026-03-23-match-bouts.sql
2026-03-23-warrior-seeding.sql
2026-03-24-fix-match-score-column.sql
2026-03-25-add-standings-points.sql
2026-03-30-participant-teams.sql
2026-03-30-tournament-live-ops.sql
2026-04-06-bracket-side-tiebreaker-enum.sql
2026-04-06-bracket-status-finalized-enum.sql
2026-04-14-bracket-best-of.sql
2026-05-06-rr-tiebreaker.sql
2026-05-19-bracket-side-rr-tiebreaker-enum.sql
2026-05-19-match-bracket-side-round-index.sql
2026-05-19-match-result-forfeit-disqualified-enum.sql
2026-05-20-ironman-denormalized-stats.sql
2026-05-20-match-bracket-order-index.sql
2026-05-22-participant-warrior-level.sql
2026-05-23-tournament-reeves.sql
2026-05-24-bracket-first-round-mode.sql
2026-05-28-add-points-bracket.sql
2026-05-28-dedup-score-into-points.sql
2026-05-31-participant-registration-indexes.sql
2026-06-01-bracket-style-open-weapons.sql
2026-06-01-participant-griffon-level.sql
2026-06-01-team-registration.sql
2026-06-01-tournament-withdrawal-resolution.sql
2026-06-05-tournament-realtime-events.sql
2026-07-14-backfill-tiebreaker-bracket-side.sql
2026-07-14-tournament-foreign-keys.sql
2026-07-14-tournament-unique-constraints.sql
2026-07-22-participant-status-enum.sql
2026-07-22-tournament-indexes.sql
2026-07-22-tournament-innodb-conversion.sql
2026-10-02-bracket-draw-size.sql
2026-12-05-participant-mundane-participant-index.sql
2026-12-25-participant-links-innodb.sql
```

These 37 are not the whole deploy. Every migration that production has not run yet goes into **one** list, sorted by filename. That includes non-tournament files in the same release, such as `2026-03-18-event-external-links.sql`, and any master migrations not yet applied. The 37 tournament files are interleaved by date with the others. Section 4 shows how to build that list.

**Re-running is safe.** Every file can run a second time without changing data. This was checked by replaying the first 36 files into a scratch database seeded with deliberately dirty legacy rows, then replaying them twice more: the data was identical after each extra replay, and the final schema matched dev `ork`. `2026-12-25-participant-links-innodb.sql` was added later; it was run twice on two development databases, where the second run changed nothing. If a run stops part-way, fix the cause and start again from the file that failed.

### What changes existing (legacy) rows

| File | What it does to existing rows |
|---|---|
| `03-18-participant-number` | **Only on the first apply** (the column did not exist before the file ran; any re-run skips the backfill). Gives every legacy participant row in an individual bracket a number. A player's entries across brackets share a number. If the same player was entered twice in one bracket, the second entry gets its own number. Rows in legacy team brackets keep `0`, the module's convention for team rows. Because the module's "this player already has a number" lookup skips `0`, a team member who registers later gets a fresh number instead of the team's. |
| `03-18-tournament-module-additions` | Adds columns with defaults. Every legacy match gets `bracket_side = ''`. `result` becomes nullable, but only while it is still NOT NULL. |
| `03-24-fix-match-score-column` | Changes `score` from DOUBLE to VARCHAR, so legacy scores become text such as `2.5000` and `0.0000`. |
| `05-28-dedup-score-into-points` | Legacy brackets with method `score` become `points`. Their old matches stay, but they have no per-round score cells. |
| `06-01-bracket-style-open-weapons` | Changes `Other` brackets to `Open Weapons` **only** when the style note is exactly `open`, `opens`, `open weapon` or `open weapons` (case and surrounding spaces are ignored). Every other `Other` bracket stays `Other`. |
| `06-01-team-registration` | Numbers `ork_participant_teams` rows still at `team_number = 0`. These have to be distinct, because `uq_pteams_bracket_number` covers `0` too. Production has none, because the table is new. |
| `07-14-backfill-tiebreaker-bracket-side` | Labels tiebreakers that the module stored as `''` (see below). Production has none, so it changes **0** rows there. |
| `07-14-tournament-foreign-keys`, `07-22-tournament-innodb-conversion` | Delete orphans only: roster, score, event and seq rows whose parent row is gone. These are all new tables, so production has none. |
| `07-14-tournament-unique-constraints` | Deletes nothing. It checks for duplicate rows first, and refuses before changing anything if it finds any (see section 5). |
| `12-25-participant-links-innodb` | Deletes `ork_participant_mundane` rows whose participant row does not exist (P8 counts them). They belong to nobody's entry: every report reaches them through the participant. All other legacy links stay. |

How the tiebreaker backfill avoids legacy matches: a match qualifies only if (1) its bracket has at least one match with `bracket_side` set to `winners`, `losers` or `grand-final`, which only the module writes, and (2) it was created after that bracket's first such match (a higher `match_id`). Legacy brackets fail test 1. A legacy match in a bracket the module later used fails test 2.

---

## 2. Read-only pre-checks (production, before the window)

Run these against the production database. None of them write.

**P1. Server.**
```sql
SELECT VERSION(), @@GLOBAL.sql_mode;
```
- **MariaDB 10.2 or later is required:** the files use window functions, indexed PERSISTENT generated columns, `ADD ... IF NOT EXISTS`, and `SIGNAL` inside `PREPARE`. Replays were run on MariaDB 12.2.
- The rehearsal (P7) runs on the same server version as production, which covers older versions.
- The files were written for an empty `sql_mode`, as on dev. Strict mode is also fine: anything that would have stored a bad value fails loudly instead.

**P2. Confirm nothing has run yet.**
```sql
SELECT table_name FROM information_schema.tables
 WHERE table_schema = DATABASE()
   AND table_name IN ('ork_participant_teams','ork_participant_team_members','ork_point_score',
                      'ork_tournament_event','ork_tournament_seq','ork_tournament_reeve');
SELECT column_name FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'ork_participant'
   AND column_name IN ('participant_number','status','entrant_number_uk');
```
- **Expected:** both return no rows.
- **If rows come back:** part of the release has already been applied. The files still re-run safely, but find out who applied it and when before you continue.
- **If `participant_number` already exists:** the legacy numbering backfill will not run. Legacy rows still at `0` then stay at `0`, and the module treats them as unnumbered. Ask before you continue.

**P3. Size and engine (sets the length of the maintenance window).**
```sql
SELECT table_name, engine, table_rows,
       ROUND((data_length + index_length) / 1048576, 1) AS mb
  FROM information_schema.tables
 WHERE table_schema = DATABASE()
   AND table_name IN ('ork_tournament','ork_bracket','ork_participant','ork_participant_mundane',
                      'ork_match','ork_seed','ork_bracket_officiant');
```
- These are the legacy tables that get rewritten. Each `ALTER` on a MyISAM table copies the whole table and blocks writes while it runs.
- Record the numbers. The window length comes from the rehearsal (P7), not from these sizes.

**P4. Legacy brackets that change label or method.**
```sql
SELECT method, COUNT(*) FROM ork_bracket GROUP BY method;
SELECT style_note, COUNT(*) AS n FROM ork_bracket WHERE style = 'Other'
 GROUP BY style_note ORDER BY n DESC;
```
- **Method `score`:** those brackets become `points`.
- **Style `Other`:** only the notes listed in section 1 become `Open Weapons`. If you see other notes that clearly mean open weapons (for example "Open Weapons Tourney"), you can relabel those brackets by hand after the release with a reviewed `UPDATE ... WHERE bracket_id IN (...)`. Doing that is a judgment call, not a requirement.

**P5. Same player entered twice in one bracket (for information; now handled).**
```sql
SELECT p.tournament_id, p.bracket_id, pm.mundane_id, COUNT(DISTINCT p.participant_id) AS entries
  FROM ork_participant p
  JOIN ork_participant_mundane pm ON pm.participant_id = p.participant_id
  JOIN ork_bracket b ON b.bracket_id = p.bracket_id AND b.participants = 'individual'
 WHERE pm.mundane_id > 0
 GROUP BY p.tournament_id, p.bracket_id, pm.mundane_id
HAVING COUNT(DISTINCT p.participant_id) > 1;
```
- Each row listed here is a player whose second entry in that bracket will get its own `participant_number`.
- Before the fix, these rows made the unique-constraints file abort.

**P6. Legacy matches (for information).**
```sql
SELECT COUNT(*) AS matches, SUM(score <> 0) AS nonzero_scores FROM ork_match;
SELECT result, COUNT(*) FROM ork_match GROUP BY result;
```
- **Bracket side:** after the release, every one of these matches has `bracket_side = ''`. None of them may become a tiebreaker (post-check Q3).
- **Scores:** they become text (`2.5000`).
- **Results:** every legacy `result` value is still valid in the new enum.

**P7. Rehearsal on a restored production backup (REQUIRED before production).**

Do not schedule the production window until this has passed. Dev data is no guide: dev has no legacy match history, so its timings say nothing about production.

1. Restore last night's full production backup into a scratch database on a server with production's MariaDB version and similar hardware.
2. Run P1–P6 and P8 against it and keep the output.
3. Build the pending-migration list exactly as in section 4 step 2, and run it with the same loop, wrapped in timing:
   ```sh
   for f in $(cat pending-migrations.txt); do
     start=$(date +%s)
     mariadb rehearsal_db < "db-migrations/$f" || { echo "STOPPED at $f"; break; }
     echo "$f $(( $(date +%s) - start ))s" | tee -a rehearsal-timings.txt
   done
   ```
4. Record the following in the release ticket:
   - **Server:** version and `sql_mode`.
   - **Before:** P3 sizes.
   - **Timings:** seconds for every file, especially the ones that rewrite large legacy tables: `03-18-*`, `03-23-match-bouts`, `03-24-fix-match-score-column`, `03-30-tournament-live-ops`, `05-19-*`, `05-20-*`, `05-31-participant-registration-indexes`, `07-14-tournament-unique-constraints`, `07-22-tournament-indexes`, `07-22-tournament-innodb-conversion`, `12-05-participant-mundane-participant-index` and `12-25-participant-links-innodb`.
   - **Totals:** the backup time (section 4 step 1) and the total migration time.
   - **Reload:** how long the php-fpm reload takes.
   - **Pre-flight:** whether the unique-constraints pre-flight passed. If it refused, record the listed rows and how you fixed them, then repeat the rehearsal from a fresh restore.
   - **After:** the results of the post-checks (section 6).
5. **Window length:** total migration time + backup time + php-fpm reload + code deploy + post-checks, then add at least 50%.

**P8. Player links without a participant.**
```sql
SELECT COUNT(*) FROM ork_participant_mundane pm
LEFT JOIN ork_participant p ON p.participant_id = pm.participant_id
WHERE p.participant_id IS NULL;
```
- `2026-12-25-participant-links-innodb` deletes exactly these rows. Record the number. If it is more than a handful, look at the rows before the window.

---

## 3. Maintenance window

- **Why a window is needed:**
  - Nearly every file `ALTER`s a legacy table: `ork_match`, `ork_participant`, `ork_bracket`, `ork_tournament` and `ork_participant_mundane`.
  - On MyISAM, each `ALTER` copies the table and holds a write lock while it runs.
  - `2026-07-22-tournament-innodb-conversion` rebuilds `ork_tournament`, `ork_bracket`, `ork_participant`, `ork_match` and `ork_seed` as InnoDB, holding a lock the whole time. It is not an online operation.
  - `2026-12-25-participant-links-innodb` does the same for `ork_participant_mundane` and `ork_bracket_officiant`, then deletes player links whose participant row does not exist (P8 counts them).
- **Stop tournament writes for the duration:**
  - Put the site in maintenance mode, or at least keep everyone out of tournament pages.
  - Do not let the **old** code keep running against the **new** schema for long. For example, old code that creates a `score` bracket stores `method = ''`, because `score` is gone from the enum.
- **Length:** taken from the rehearsal timings (P7). There is no estimate without that rehearsal.

---

## 4. Deploy sequence

1. **Backup** the seven legacy tables listed in P3 (plus the nightly full backup):
   ```sh
   mariadb-dump --lock-tables --add-drop-table ork \
     ork_tournament ork_bracket ork_participant ork_participant_mundane ork_match ork_seed \
     ork_bracket_officiant \
     > tournament-legacy-pre-release.sql
   ```
2. **Run every pending migration** in one list, sorted by filename. Do not run only the tournament files.
   - **Client names:**
     - MariaDB 10.5 and later ship `mariadb` and `mariadb-dump`.
     - Older servers, and hosts without the newer names, use `mysql` and `mysqldump`.
     - Check which you have with `mariadb --version || mysql --version`. Confirm that the server is MariaDB 10.2 or later with `SELECT VERSION();` (P1).
     - The commands below use the `mariadb` names; substitute the `mysql` names if needed.
   - **Build the list** from the commit production runs now (`<prod-commit>`) and the release commit (`<release-commit>`). It takes every migration file added in between, tournament or not, in filename order:
     ```sh
     git diff --name-only --diff-filter=A <prod-commit> <release-commit> -- db-migrations/ \
       | xargs -n1 basename | grep -v -- '-rollback' | sort > pending-migrations.txt
     ```
     Check this list by hand against what production is known to have run: there is no tracking table. It should contain the 37 files of section 1 plus every other new file, for example `2026-03-18-event-external-links.sql`.
   - **Run each file once**, without `--force`, and stop at the first error:
     ```sh
     for f in $(cat pending-migrations.txt); do
       echo "== $f"
       mariadb ork < "db-migrations/$f" || { echo "STOPPED at $f"; break; }
     done
     ```
   - Each `note` line is normal output.
   - `REFUSED, NOTHING CHANGED` from `2026-07-14-tournament-unique-constraints.sql` means the file found duplicates and refused. See section 5.
3. **Reload php-fpm** (graceful reload, for example `systemctl reload php8.x-fpm`, `kill -USR2` the fpm master, or restart the app container):
   - **Why:** yapo caches each table's column list in APCu for 24 hours (`yapo_schema_<table>`). Without the reload, the web app keeps using the old column lists and quietly drops `best_of`, `points`, `first_round_mode`, `draw_size` and the other new columns on read.
   - **Not enough:** a memcache flush does not clear APCu.
   - **Still required if the code deploy restarts fpm:** do this step anyway, so no request caches a column list between the migrations and the new code.
4. **Deploy the code.**
5. **Optional:** flush memcache (GhettoCache, ≤ 30 min) so cached tournament pages refresh.
6. **Run the post-checks** (section 6) and smoke-test one tournament page: list, bracket view and create.

**If the code is deployed before the migrations:**
- Every checked-transaction write throws, because the seq and event tables are missing.
- Pages that read missing columns come back empty.
- New enum values are stored as `''`.
- Reeves get no rights (this one fails safe).

---

## 5. If the unique-constraints pre-flight refuses

`2026-07-14-tournament-unique-constraints.sql` starts by listing every row that would break one of its unique keys, with these columns:

| Column | Meaning |
|---|---|
| `check_name` | Which key: **A** point-score cell, **B** two bracket entrants with the same number in one bracket, **C** two tournament registrations with the same number, **D** two teams with the same `team_number` in one bracket (`0` counts), **E** two registration teams with the same `team_number`. |
| `row_id` | The `participant_id`, `team_id` or `point_score_id`. |
| `referenced` | Whether matches, seeds, scores or roster members point at the row. |

When it refuses it has changed nothing. Fix the rows, then run that file again and continue with the rest of the list. You should not see a refusal on production (see the reasoning in the file header). It can happen on dev or staging databases that ran older module code. Fix rows by hand:

- **B or C, a row that nothing references (`no`):**
  - If it is the same player twice, delete the extra row and its `ork_participant_mundane` rows.
  - If it is a different player who raced to the same number, give it a fresh number instead:
    ```sql
    UPDATE ork_participant SET participant_number =
      (SELECT n FROM (SELECT MAX(participant_number) + 1 AS n FROM ork_participant WHERE tournament_id = <t>) x)
     WHERE participant_id = <row_id>;
    ```
  - Keep a player's registration row (bracket NULL) and that player's bracket rows on the **same** number.
- **B or C, both rows referenced:**
  - Do not delete either row.
  - Renumber one of them as above, or merge them: repoint `ork_match.participant_1_id`/`participant_2_id`, `ork_seed` and `ork_point_score` to the row you keep, then delete the other.
- **D or E:**
  - Give the team a fresh number: `UPDATE ork_participant_teams SET team_number = <max+1> WHERE team_id = <row_id>`.
  - Or delete a copy with no roster members (`referenced = no`).
- **A:** keep the score cell that has the correct points and delete the other by `point_score_id`.

---

## 6. Post-checks (after the migrations, before or right after the code)

```sql
-- Q1 engines: tournament, bracket, participant, match, seed, participant_mundane and
--    bracket_officiant are InnoDB (expect no MyISAM row)
SELECT table_name, engine FROM information_schema.tables
 WHERE table_schema = DATABASE()
   AND table_name IN ('ork_tournament','ork_bracket','ork_participant','ork_match','ork_seed',
                      'ork_participant_mundane','ork_bracket_officiant','ork_participant_teams','ork_point_score',
                      'ork_tournament_event','ork_tournament_seq','ork_tournament_reeve');
-- Q2 unique keys present (expect 5 rows)
SELECT table_name, index_name FROM information_schema.statistics
 WHERE table_schema = DATABASE() AND seq_in_index = 1
   AND index_name IN ('uq_cell','uq_participant_bracket_number','uq_participant_reg_number',
                      'uq_pteams_bracket_number','uq_pteams_reg_number');
-- Q3 no legacy match became a tiebreaker (expect 0 on production)
SELECT COUNT(*) FROM ork_match WHERE bracket_side IN ('tiebreaker','tiebreaker-3rd');
-- Q4 every legacy participant row in an individual bracket got a number (expect 0; team-bracket
--    rows keep 0 by design)
SELECT COUNT(*) FROM ork_participant p JOIN ork_bracket b ON b.bracket_id = p.bracket_id
 WHERE p.participant_number = 0 AND b.participants = 'individual';
-- Q5 relabels match P4
SELECT style, COUNT(*) FROM ork_bracket GROUP BY style;
SELECT method, COUNT(*) FROM ork_bracket GROUP BY method;
```

---

## 7. Rollback

- **No down-migrations exist, and these files cannot be reversed in place.** The enum changes, the InnoDB conversion, the `score` → `points` and `Other` → `Open Weapons` relabels and the participant numbering are all one-way.
- **The safe rollback is a restore:**
  1. Revert the code.
  2. Load `tournament-legacy-pre-release.sql`. Its `DROP TABLE`/`CREATE TABLE` brings back the old shape, the MyISAM engine and the old data.
  3. Remove the new tables: `ork_participant_teams`, `ork_participant_team_members`, `ork_point_score`, `ork_tournament_event`, `ork_tournament_seq` and `ork_tournament_reeve`. Drop `ork_participant_team_members` first, because of its foreign key. This step is destructive, and only for a real rollback.
  4. Reload php-fpm again.
- **Anything entered through the new code after the deploy is lost** by a restore. Decide on a rollback inside the window, or export the new rows first.
- **A code-only rollback (old code on the new schema) has not been verified.** Most legacy writes fit the new schema: there are defaults for the new columns, `result` is nullable, and `score` is text. Two known breaks:
  - Creating a `score` bracket stores `method = ''`.
  - The old code's style list has no `Open Weapons`, so it cannot offer or edit that value on relabelled brackets.
  
  Use a code-only rollback only as a stop-gap.

---

## 8. Dev and staging databases that ran older versions of these files

Run all 37 files again in order. The 2026-12-05 versions keep four things safe:
- A re-run no longer renumbers the module's team rows (`03-18-participant-number` backfills only on the first apply).
- A re-run no longer blanks `forfeit`/`disqualified` results (`03-18-tournament-module-additions`) or `tiebreaker` sides (`04-06-bracket-side-tiebreaker-enum`).
- The tiebreaker backfill no longer touches legacy matches.
- The unique-constraints file no longer deletes rows.

What they cannot do is repair damage from an older run. Under an older `07-14-backfill-tiebreaker-bracket-side`, a legacy match may already have been labelled `tiebreaker-3rd`/`tiebreaker`. Older `06-01-bracket-style-open-weapons` runs changed every `Other` bracket to `Open Weapons`. On a disposable dev database, reload it instead of repairing it.

---

## Note: test-sandbox render (not part of the production deploy)

On this branch, the `tools/ork-db` sandbox render (`MigrationClassifier::sanitizeMigrationSql`) strips every `x.` qualifier from migration SQL, so aliases such as `p.participant_id` and `information_schema.columns` lose their prefix. That breaks the full render of several tournament migrations into `ork_test`. Upstream commit `6217474dc` fixes it by stripping only `ork.` and `ork_test.`. This affects the test sandbox only. Production runs the files unchanged through the client.
