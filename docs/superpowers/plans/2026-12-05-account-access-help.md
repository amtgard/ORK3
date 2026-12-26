# Account Access Help Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An officer issues a 15-minute QR code from the Update Account modal; the player scans it and, on a logged-out tokenized page, resets their password, optionally renames their username, and must register an email.

**Architecture:** A static domain class `AccountRecovery` (`system/lib/ork3/`, shaped like `Legend`: static methods, `global $DB`, acting user id passed in) owns a new `ork_account_recovery` table. `Model_AccountRecovery` is a pass-through. `PlayerAjax` issues codes and renders the QR; a new public `Controller_Recovery` serves the player page. Mirrors the SelfReg flow (`Controller_SelfReg`, `Player::SelfRegister`).

**Tech Stack:** PHP 8 / MariaDB, `system/lib/phpqrcode` (server-side QR, as `controller.QR.php`), plain-PHP `.tpl` (not Smarty), PHPUnit integration tests against `ork_test` (port 19307).

**Spec:** `docs/superpowers/specs/2026-12-05-account-access-help-design.md`

## Global Constraints

- Work only in `.worktrees/account-access-help` on branch `feature/account-access-help`. Never stage `system/lib/ork3/class.Authorization.php`; never `git add -A`; `git diff --cached --stat` before each commit.
- Code lifetime exactly 15 minutes; token is 48 hex chars from `random_bytes(24)`; only `hash('sha256', $token)` is stored (CHAR(64)).
- Exact copy, top of recovery page: `This recovery tool is tied to {Persona} ({Real Name}). If that isn't you, please tell the officer that gave you this code.` (real name = `GivenName Surname`, HTML-escaped).
- Exact copy, email hint: `To help with future account recovery, please provide an email address.`
- Exact copy, email error: `To complete account recovery, you are required to provide a valid email address.`
- Username field carries the hint `You can change this`. Password min 8 chars, entered twice; username min 4 chars (only checked when changed) and must not be in use by another player.
- Button label: QR icon (`fa-qrcode`) + `Account Helper`, bottom-left of the Update Account footer (the `margin-right:auto` slot Move Player uses).
- Button shows only for `$canEditAdmin && !$isOwnProfile`, target not a Legend, target not an ORK admin unless viewer is one. The server enforces the identical rule in `AccountRecovery::mayIssue`.
- SQL only in `system/lib/ork3/`; controllers go through `orkui/model/`. Never add `AccountRecovery` to `orkservice/Json/index.php`. `mysql_real_escape_string()` is a no-op: bind with `$DB->name = ...` + `:name`, `(int)` ints; `$DB->Clear()` before every raw Execute/DataSet and `->Next()` on DataSets.
- Dark mode (`html[data-theme="dark"]`), mobile width, tooltips via `data-tip` (never `title`), no native `alert/confirm/prompt`, no entry points in `template/default/`.
- Commits end with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`.

## Review Focus

- Expired or already-used code scanned: friendly "ask the officer for a new code" page, no form (Task 2, Task 4).
- Officer loses authority between issue and redeem: redeem refused, nothing changed (Task 2).
- Double submit / back-button resubmit after success: second call refused, password changed once (Task 2).
- Issuing a new code kills the previous QR (Task 1).
- Player keeps their own username (any case/whitespace variant): not reported "in use", not renamed to a mangled value (Task 2).
- Suspended / penalty-box player redeems: credentials updated but no session issued, standard restriction message shown (Task 2).
- Whitespace-only or malformed email rejected with the exact error copy (Task 2, Task 4).

---

### Task 1: Table, migration, issue and describe

**Files:**
- Create: `db-migrations/2026-12-05-account-recovery.sql`
- Modify: `tools/ork-db/manifests/migration-classification.json5` (add `"2026-12-05-account-recovery.sql": { "class": "S", "render": "full", "notes": "..." }` as the last entry)
- Create: `system/lib/ork3/class.AccountRecovery.php`
- Create: `orkui/model/model.AccountRecovery.php`
- Test: `tests/Integration/AccountRecoveryTest.php`

**Interfaces:**
- Produces (static, `AccountRecovery`):
  - `const TTL_SECONDS = 900;`
  - `mayIssue(int $uid, int $mundaneId): bool`: `$uid > 0`, `$uid !== $mundaneId`, target exists and not Legend, `HasAuthority($uid, AUTH_PARK, <target park_id>, AUTH_EDIT)` (or ORK admin), and if target is an ORK admin then `Legend::isOrkAdmin($uid)`.
  - `issue(int $uid, int $mundaneId): array` returns `['Status'=>0,'Token'=>string,'ExpiresAt'=>'Y-m-d H:i:s','SecondsRemaining'=>int]`, or `['Status'=>3,'Error'=>string]` when `!mayIssue`. Deletes the player's open (unused, unexpired) rows first.
  - `describe(string $token): array` returns `['Status'=>0,'MundaneId'=>int,'Persona'=>string,'RealName'=>string,'UserName'=>string,'Email'=>string,'SecondsRemaining'=>int]`, or `['Status'=>1,'Error'=>string]` (invalid / expired / used / issuer no longer authorized / target now Legend).
- Table `ork_account_recovery`: `recovery_id` PK AI, `mundane_id` INT UNSIGNED, `token_hash` CHAR(64) UNIQUE, `created_by` INT UNSIGNED, `created_at` DATETIME, `expires_at` DATETIME, `used_at` DATETIME NULL, KEY on `(mundane_id, used_at, expires_at)`; InnoDB utf8mb4; `CREATE TABLE IF NOT EXISTS`.
- `Model_AccountRecovery` (extends `Model`): `may_issue(int $uid, int $mundaneId): bool`, `issue(int $uid, int $mundaneId): array`, `describe(string $token): array`, `redeem(array $request): array`. Pass-through only.

- [ ] **Step 1:** Write the migration and classification entry; apply to both DBs (`ork` and `ork_test`) with `docker exec -i <db container> mariadb ...` (see memory `reference_startup_commands`); confirm `SHOW CREATE TABLE ork_account_recovery` in both.
- [ ] **Step 2: Write failing tests** in `AccountRecoveryTest.php` (skip when `!ork3_test_db_available()`; use `AttendanceFixture` for the park officer and players, a direct PDO like `AttendanceFixture::create` for expiry edits, and delete `ork_account_recovery` rows for fixture players before `$fixture->cleanup()`): `testOfficerOfPlayersParkMayIssue`, `testOfficerOfOtherParkMayNotIssue`, `testNobodyMayIssueForThemselves`, `testIssueStoresHashNotToken` (row's `token_hash === hash('sha256',$token)`, no column equals the raw token), `testExpiryIsFifteenMinutes` (`SecondsRemaining` between 895 and 900), `testNewCodeInvalidatesOldCode` (`describe(old)['Status'] === 1`, `describe(new)['Status'] === 0`), `testDescribeReturnsPersonaAndRealName`, `testDescribeRejectsExpired`, `testDescribeRejectsGarbage` (empty, 47 chars, non-hex), `testLegendTargetRefused`.
- [ ] **Step 3:** Run `cd .worktrees/account-access-help && php -d memory_limit=-1 ../../vendor/bin/phpunit tests/Integration/AccountRecoveryTest.php`; expect failures (class not found).
- [ ] **Step 4:** Implement `class.AccountRecovery.php` (`issue`, `describe`, `mayIssue`) and `model.AccountRecovery.php`. Reuse `Legend::isLegend`, `Legend::isOrkAdmin`; sanitize tokens with `preg_replace('/[^a-f0-9]/','',...)` and require length 48. `describe` re-runs `mayIssue($created_by, $mundane_id)` form of the check against the stored `created_by` (without the `$uid !== $mundaneId` clause being a problem: issuer is never the target).
- [ ] **Step 5:** Re-run the test file; expect all PASS.
- [ ] **Step 6:** Commit (`git add` the five paths; `git diff --cached --stat`): `Enhancement: Account Helper — recovery code table, issue and describe`.

---

### Task 2: Redeem (set credentials, single use, sign-in)

**Files:**
- Modify: `system/lib/ork3/class.AccountRecovery.php`
- Test: `tests/Integration/AccountRecoveryTest.php`

**Interfaces:**
- Consumes: `describe`, `mayIssue` (Task 1); `Authorization::SaltPassword`, `Authorization::KeyExists`, `Ork3::$Lib->authorization->CreateSession`, `Legend::purgeSessions`, `Player::CheckUsernameAvailable($username, $excludeMundaneId)` (read it to learn its return shape), `Ork3::$Lib->dangeraudit->audit($call,$params,$entity,$entity_id,$prior,$post)`.
- Produces: `redeem(array $request): array`, request keys `Token, Password, PasswordAgain, UserName, Email`. Returns `['Status'=>0,'MundaneId'=>int,'UserName'=>string,'LoggedIn'=>bool,'SessionToken'=>string,'ParkId'=>int,'ParkName'=>string,'KingdomId'=>int,'KingdomName'=>string,'Notice'=>string]` (`LoggedIn=false`, empty `SessionToken` and a `Notice` of `Your access to the ORK has been restricted. If you believe this is a mistake, contact your kingdom's officers.` when the player is `penalty_box`/`suspended`), or `['Status'=>1,'Field'=>'Password'|'UserName'|'Email'|'Token','Error'=>string]`.
- Also produces `checkUsername(string $token, string $candidate): array` returning the same payload shape as `Model_Player::username_check_payload_for` but treating the token owner's own current username as available.

- [ ] **Step 1: Write failing tests:** `testRedeemSetsPasswordUsernameEmail` (after redeem, `Authorization::KeyExists($salt, strtoupper($newUser).$pw)` is true and the old password no longer is), `testRedeemRejectsShortPassword`, `testRedeemRejectsMismatchedPasswords`, `testRedeemRejectsMissingEmail` and `testRedeemRejectsMalformedEmail` and `testRedeemRejectsWhitespaceEmail` (each `Field==='Email'`, `Error === 'To complete account recovery, you are required to provide a valid email address.'`, and the password is NOT changed), `testRedeemKeepsOwnUsernameWhenUnchangedOrCaseChanged`, `testRedeemRejectsUsernameInUse`, `testRedeemRejectsShortChangedUsername`, `testSecondRedeemRefused` (same token twice; second `Status===1`, password from first still works), `testRedeemRefusedWhenIssuerLostAuthority` (delete the officer's authorization row between issue and redeem), `testRedeemRefusedWhenExpired`, `testRedeemPurgesOtherSessions` (insert a session row for the player first), `testRedeemReturnsSessionForNormalPlayer`, `testRedeemWithholdsSessionForSuspendedPlayer` (`suspended=1`: credentials changed, `LoggedIn===false`, `Notice` as above), `testRedeemWritesAuditWithoutPassword` (latest dangeraudit row for the call contains no password string).
- [ ] **Step 2:** Run the file; new tests fail.
- [ ] **Step 3: Implement `redeem` and `checkUsername`.** Order: validate inputs (Email first so its message wins on an otherwise-valid form is NOT required, but each failure must leave data untouched) → `START TRANSACTION`, `SELECT ... FOR UPDATE` on the row by `token_hash` → re-check unused/unexpired/`mayIssue(created_by, mundane_id)`/not Legend → username check → write: new salt `md5(rand().microtime().$email)`, `password_expires = +2 years`, `SaltPassword($salt, strtoupper(trim($username)).trim($password), $expires)`, update `ork_mundane` (username, email, password_salt, password_expires, modified) with bound params → `UPDATE ork_account_recovery SET used_at=NOW() WHERE recovery_id=? AND used_at IS NULL`, require 1 affected row else rollback → `COMMIT` → `Legend::purgeSessions` → if not restricted, `CreateSession` and set the vestigial `mundane.token` the way `SelfRegister` does → audit `AccountRecovery::Redeem` with `by_whom_id = created_by`, IP, `PasswordChanged=1`, `UsernameChanged`, `EmailChanged` flags. Keep the password out of every log/audit payload.
- [ ] **Step 4:** Run the file; expect all PASS. Then run `php -d memory_limit=-1 ../../vendor/bin/phpunit tests/Integration/AuthorizationLibTest.php` to confirm login hashing still passes.
- [ ] **Step 5:** Commit: `Enhancement: Account Helper — redeem recovery code (password, username, email)`.

---

### Task 3: Issue endpoint and QR image

**Files:**
- Modify: `orkui/controller/controller.PlayerAjax.php` (new action `recovery_code($p)`, route `PlayerAjax/recovery_code/{mundane_id}`)
- Modify: `orkui/controller/controller.Player.php` (profile action: set `$this->data['canIssueRecovery']`, using `Model_AccountRecovery::may_issue($uid, $id)`; also hide for own profile)
- Test: `tests/Integration/AccountRecoveryTest.php` (controller-free: assert `may_issue` model wrapper agrees with the domain), plus a curl check in Step 4.

**Interfaces:**
- Consumes: `Model_AccountRecovery::issue` / `may_issue`.
- Produces: JSON `{status:0, data:"<base64 PNG>", url:string, expires_at:string, seconds_remaining:int}` or `{status:5|3|1, error:string}` (5 not logged in, 3 not authorized), `Content-Type: application/json`, output buffers discarded before echo (copy the pattern in `controller.QR.php`). QR content is `HTTP_UI_REMOTE . 'index.php?Route=Recovery/index/' . $token`, `QRcode::png($url, $tmp, QR_ECLEVEL_M, 6, 2)`. Only POST is accepted (issuing invalidates a previous code).

- [ ] **Step 1:** Add `canIssueRecovery` to the profile data and `recovery_code` to `PlayerAjax`, with `$this->load_model('AccountRecovery')`.
- [ ] **Step 2:** `php -l` both controllers.
- [ ] **Step 3:** Commit: `Enhancement: Account Helper — issue endpoint and QR image`.
- [ ] **Step 4 (verify after Task 5 wires the UI, with a dedicated test account, never the user's own session):** `curl` POST as an officer returns `status:0` and decodes to a PNG; as an unrelated player returns `status:3`; GET returns an error.

---

### Task 4: Public recovery page

**Files:**
- Create: `orkui/controller/controller.Recovery.php` (`Controller_Recovery`: `index($token)`, `check_username($token)`)
- Create: `orkui/template/revised-frontend/Recovery_index.tpl`
- Modify: `orkui/template/revised-frontend/style/revised.css` (a clearly-delimited `.rc-*` block; dark-mode variants under `html[data-theme="dark"]`)
- Test: browser check in Task 6; unit-level behavior is covered by Tasks 1-2.

**Interfaces:**
- Consumes: `Model_AccountRecovery::describe/redeem/checkUsername`.
- Produces: routes `Recovery/index/{token}` (GET form, POST submit) and `Recovery/check_username/{token}` (POST `UserName`, JSON, same contract as `SelfReg::check_username`).

- [ ] **Step 1:** Implement `Controller_Recovery` after `Controller_SelfReg` (set `$this->template = '../revised-frontend/Recovery_index.tpl'`; no `require_login`; works whether or not the visitor has a session). GET: `describe`; invalid/expired/used shows an error panel with `Ask the officer for a new code.` and no form. POST: call `redeem`; on field error re-render with values preserved (never the passwords) and the error under the right field; on success, if `LoggedIn`, set `$this->session->user_id, user_name, token, timeout (date('Y:m:d H:i:s', time()+LOGIN_TIMEOUT)), park_id, park_name, kingdom_id, kingdom_name` as `SelfReg` does and redirect to `Player/profile/{id}`; if not `LoggedIn`, redirect to `Login/login` carrying the `Notice` on the page (render a success panel with the notice instead of redirecting).
- [ ] **Step 2:** Template (plain PHP, `htmlspecialchars` everything): the exact top line from Global Constraints, a countdown from `SecondsRemaining`, new password + confirm, username prefilled with the `You can change this` hint and live availability check (reuse `initUsernameAvailabilityCheck` from `revised.js` if it can point at a token URL; otherwise a small inline script), email prefilled with the exact hint. Email field has `type="email" required`, but server copy is authoritative: add `novalidate` so the exact error copy shows instead of the browser bubble, and show it client-side too before submit when empty or malformed.
- [ ] **Step 3:** `php -l`, then load `index.php?Route=Recovery/index/<bad token>` and confirm the friendly error page renders logged out.
- [ ] **Step 4:** Commit: `Enhancement: Account Helper — tokenized recovery page`.

---

### Task 5: Account Helper button and code dialog

**Files:**
- Modify: `orkui/template/revised-frontend/Playernew_index.tpl` (footer button near line 3235; a new `pn-recovery-overlay` modal after the account modal; `PnConfig.canIssueRecovery`)
- Modify: `orkui/template/revised-frontend/script/revised.js` (handler beside `#pn-acct-move-player-btn`, ~line 15788)
- Modify: `orkui/template/revised-frontend/style/revised.css` (`.pn-recovery-*`, dark mode)

**Interfaces:**
- Consumes: `canIssueRecovery` (Task 3), `PlayerAjax/recovery_code/{id}` JSON (Task 3).
- Produces: `pnOpenRecoveryModal()`.

- [ ] **Step 1:** Footer: `<?php if ($canIssueRecovery): ?><button class="pn-btn pn-btn-ghost" id="pn-acct-recovery-btn" style="margin-right:auto"><i class="fas fa-qrcode"></i> Account Helper</button><?php endif; ?>` placed before Move Player; when both show, the first keeps `margin-right:auto` and Move Player keeps a small left margin instead so the pair stays bottom-left (adjust the Move Player inline style accordingly).
- [ ] **Step 2:** Modal (use the existing `.pn-overlay` / `.pn-modal-box` conventions): heading `Account Helper`, one-line explanation for the officer, the QR `<img>` (base64 from the endpoint), a `data-tip` for the officer-facing note, a mm:ss countdown that flips to "Code expired" with a `Generate a new code` button, a `Generate new code` action (POST again; warns inline in text that the previous code stops working), Close button. Opening the modal closes the account modal first (mirror the Move Player handler) and generates a code on open. No native dialogs.
- [ ] **Step 3:** CSS with dark-mode rules; check computed styles in both themes (global `orkui.css` control rules can win).
- [ ] **Step 4:** Commit: `Enhancement: Account Helper — officer button and QR dialog`.

---

### Task 6: End-to-end verification and cleanup

- [ ] **Step 1:** Run the new test file plus `AuthorizationLibTest`, `AdminPermissionsTest`, and the unit suite: `php -d memory_limit=-1 ../../vendor/bin/phpunit` scoped to those files, then the repo's unit suite; expect no new failures.
- [ ] **Step 2:** Run the layering and drift gates that exist in the repo (`bin/` layer check if present; `drift-check` alone, NOT `run-ork-db-checks.sh`, per `reference_ork_db_checks_redeploys_sandbox`); confirm the new migration is classified and no SQL leaked outside `system/lib/ork3/`.
- [ ] **Step 3:** Browser walk-through through the worktree host proxy `127.0.0.1:19081` (worktrees are not served by :19080): create/reuse a dedicated test officer and test player (never the user's `heraldsbridge`/`admin` session); issue a code, scan-equivalent by opening the URL in a second tab, confirm banner copy, password mismatch, missing-email error copy, username change, success + automatic login, old password rejected, reused code shows the friendly page, expired code (shorten `expires_at` in the DB) shows the friendly page; check dark mode and a phone-width iframe for both the modal and the recovery page.
- [ ] **Step 4:** Run `/code-review` against `master...HEAD`; fix real findings.
- [ ] **Step 5:** Commit any fixes; report outcome. Do not push or open a PR unless asked.
