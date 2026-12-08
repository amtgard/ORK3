<?php
/**
 * dev-set-test-logins.php  —  LOCAL DEV ONLY
 *
 * Sets a known, simple password on one representative account per permission tier
 * (ORK admin / kingdom officer / park officer / regular player) so developers can
 * log in and exercise every access level. Re-run after each fresh database import.
 *
 * The park-officer tier exists because authority does not simply cascade down: a
 * park Monarch/Regent/PM may manage that PARK's courts and recommendations but
 * not the kingdom's (see Court::canManage). Neither the kingdom officer (who
 * passes every check) nor the regular player (who passes none) can exercise that
 * boundary, so it needs an account of its own.
 *
 * SAFETY: refuses to run unless it detects the local dev database
 * (DB_HOSTNAME === 'ork3-php8-db'), so it can never touch production even if
 * committed. It only changes passwords; it does not alter roles/authority.
 *
 * Passwords are set through the app's own Authorization::SaltPassword(), so the
 * SHA-512 salted-crypt hash (stored in ork_credential) is always correct, and the
 * login string it hashes is  strtoupper(username) . password.
 *
 * Run (from the repo root, dev containers up):
 *   docker exec ork3-php8-app php /var/www/ork.amtgard.com/db-migrations/dev-set-test-logins.php
 *
 * Options (env):
 *   DEV_PASSWORD=secret   password to set   (default: "password")
 *   DEV_KINGDOM=31        kingdom to source the officer/regular accounts from
 *   DEV_PARK=277          park to source the park-officer account from (Felfrost)
 *   DEV_TIERS=imp         instead of the tiers above, pick the IMP e2e tiers
 *                         (tests/e2e/imp.spec.ts) around DEV_PARK: a park officer
 *                         (CREATE on the park), a kingdom officer (CREATE on the
 *                         park's own kingdom, not an ORK admin) and a plain player
 *                         of the park, plus a sibling park of the same kingdom. It
 *                         leaves the ORK admin tier alone and prints the
 *                         ORK3_E2E_* exports the spec reads. DEV_KINGDOM is unused:
 *                         the kingdom is the park's.
 *
 *   docker exec -e DEV_TIERS=imp -e DEV_PARK=<park id> ork3-php8-app \
 *     php /var/www/ork.amtgard.com/db-migrations/dev-set-test-logins.php
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

define('DONOTWEBSERVICE', true);
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost:19080';
chdir('/var/www/ork.amtgard.com/orkui');
ob_start(); require('/var/www/ork.amtgard.com/startup.php'); ob_end_clean();

// ---- SAFETY GUARD: local dev database only --------------------------------
if (!defined('DB_HOSTNAME') || DB_HOSTNAME !== 'ork3-php8-db') {
    fwrite(STDERR, "REFUSING TO RUN: local-dev only.\n"
        . "  DB_HOSTNAME is '" . (defined('DB_HOSTNAME') ? DB_HOSTNAME : '(undefined)') . "', expected 'ork3-php8-db'.\n");
    exit(1);
}

$PASSWORD = getenv('DEV_PASSWORD') ?: 'password';
$KID      = (int)(getenv('DEV_KINGDOM') ?: 31);
$PID      = (int)(getenv('DEV_PARK') ?: 277);

$TIERS    = getenv('DEV_TIERS') ?: '';

global $DB;
function firstRow($sql) { global $DB; $DB->Clear(); $r = $DB->DataSet($sql); return ($r && $r->Next()) ? $r : null; }

// One representative account per tier, chosen dynamically so it survives a fresh
// import. Each query requires a non-empty username (login needs it).
$ORK_ADMIN_IDS = "SELECT mundane_id FROM ork_authorization
                  WHERE role='admin' AND park_id=0 AND kingdom_id=0 AND unit_id=0 AND event_id=0";
$impPark = null;
if ($TIERS === 'imp') {
    $impPark = firstRow("SELECT p.park_id, p.kingdom_id, p.name FROM ork_park p WHERE p.park_id=$PID");
    if ($impPark === null || (int)$impPark->kingdom_id <= 0) {
        fwrite(STDERR, "DEV_PARK=$PID is not a park with a kingdom.\n");
        exit(1);
    }
    $KID = (int)$impPark->kingdom_id;
    // IMP managers are CREATE (or ADMIN) authority holders, not ork_officer rows.
    // The three tiers must be three different people, or the spec stops testing
    // separation of duties: the park officer holds no kingdom authority, the
    // kingdom officer is not the park officer, and the player holds no IMP grant.
    $KINGDOM_CREATE_IDS = "SELECT mundane_id FROM ork_authorization
                           WHERE kingdom_id=$KID AND park_id=0 AND event_id=0 AND unit_id=0 AND role IN ('create','admin')";
    $parkOfficer = firstRow(
        "SELECT m.mundane_id, m.persona, m.username, 'park CREATE' AS scope
         FROM ork_authorization a JOIN ork_mundane m ON m.mundane_id = a.mundane_id
         WHERE a.park_id=$PID AND a.role IN ('create','admin') AND LENGTH(m.username) > 0
           AND m.mundane_id NOT IN ($ORK_ADMIN_IDS)
           AND m.mundane_id NOT IN ($KINGDOM_CREATE_IDS)
         ORDER BY m.mundane_id LIMIT 1");
    $parkOfficerId = $parkOfficer === null ? 0 : (int)$parkOfficer->mundane_id;
    $targets = array(
        'IMP Park Officer' => $parkOfficer,
        'IMP Kingdom Officer' => firstRow(
            "SELECT m.mundane_id, m.persona, m.username, 'kingdom CREATE' AS scope
             FROM ork_authorization a JOIN ork_mundane m ON m.mundane_id = a.mundane_id
             WHERE a.kingdom_id=$KID AND a.park_id=0 AND a.event_id=0 AND a.unit_id=0
               AND a.role IN ('create','admin') AND LENGTH(m.username) > 0
               AND m.mundane_id NOT IN ($ORK_ADMIN_IDS)
               AND m.mundane_id <> $parkOfficerId
             ORDER BY m.mundane_id LIMIT 1"),
        'IMP Player' => firstRow(
            "SELECT m.mundane_id, m.persona, m.username, 'plain player' AS scope
             FROM ork_mundane m
             WHERE m.park_id=$PID AND m.active=1 AND m.suspended=0 AND LENGTH(m.username) > 0
               AND m.mundane_id NOT IN (SELECT mundane_id FROM ork_authorization)
               AND m.mundane_id NOT IN (SELECT mundane_id FROM ork_officer)
               AND m.mundane_id NOT IN (SELECT mundane_id FROM ork_imp_member)
             ORDER BY m.mundane_id LIMIT 1"),
    );
} else {
    $targets = array(
        'ORK Admin' => firstRow(
            "SELECT m.mundane_id, m.persona, m.username, 'global' AS scope
             FROM ork_authorization a JOIN ork_mundane m ON m.mundane_id = a.mundane_id
             WHERE a.role='admin' AND a.park_id=0 AND a.kingdom_id=0 AND a.unit_id=0 AND a.event_id=0
               AND LENGTH(m.username) > 0 LIMIT 1"),
        'Kingdom Officer' => firstRow(
            "SELECT m.mundane_id, m.persona, m.username, o.role AS scope
             FROM ork_officer o JOIN ork_mundane m ON m.mundane_id = o.mundane_id
             WHERE o.kingdom_id=$KID AND o.park_id=0 AND o.role IN ('Monarch','Regent','Prime Minister')
               AND LENGTH(m.username) > 0 LIMIT 1"),
        // ORDER BY, unlike the tiers above: the Monarch is the one worth having, and
        // an unordered LIMIT 1 would return whichever row the engine reached first.
        'Park Officer' => firstRow(
            "SELECT m.mundane_id, m.persona, m.username, CONCAT(p.name, ' ', o.role) AS scope
             FROM ork_officer o
               JOIN ork_mundane m ON m.mundane_id = o.mundane_id
               JOIN ork_park p ON p.park_id = o.park_id
             WHERE o.park_id=$PID AND o.role IN ('Monarch','Regent','Prime Minister')
               AND LENGTH(m.username) > 0
             ORDER BY FIELD(o.role,'Monarch','Regent','Prime Minister') LIMIT 1"),
        'Regular Player' => firstRow(
            "SELECT m.mundane_id, m.persona, m.username, p.name AS scope
             FROM ork_mundane m LEFT JOIN ork_park p ON p.park_id = m.park_id
             WHERE m.kingdom_id=$KID AND m.active=1 AND LENGTH(m.username) > 0
               AND m.mundane_id NOT IN (SELECT mundane_id FROM ork_authorization)
               AND m.mundane_id NOT IN (SELECT mundane_id FROM ork_officer) LIMIT 1"),
    );
}

function setPassword($mundane_id, $password) {
    global $DB;
    $m = new yapo($DB, DB_PREFIX . 'mundane');
    $m->clear();
    $m->mundane_id = (int)$mundane_id;
    if (!$m->find()) { return null; }
    $username = trim($m->username);
    // Fresh salt = old password (and any stale credentials) stop matching.
    $m->password_salt    = md5(mt_rand() . microtime());
    // Far-future expiry so the UI doesn't force a password change on login.
    $m->password_expires = date('Y-m-d H:i:s', time() + 60 * 60 * 24 * 365);
    $m->save();
    // Same hash + login-string the login path uses: strtoupper(username) . password.
    Authorization::SaltPassword($m->password_salt, strtoupper($username) . $password, $m->password_expires, 0);
    // Self-check: does the login verifier accept it now?
    $ok = Authorization::KeyExists($m->password_salt, strtoupper($username) . $password);
    return array('username' => $username, 'ok' => $ok);
}

printf("\nLOCAL DEV test logins  (password: \"%s\",  kingdom id: %d,  park id: %d)\n", $PASSWORD, $KID, $PID);
printf("%-20s %-22s %-16s %-8s %s\n", 'Tier', 'Persona', 'Username', 'Login', 'Scope');
printf("%s\n", str_repeat('-', 78));
foreach ($targets as $tier => $row) {
    if ($row === null) {
        printf("%-20s %-22s (no matching account found)\n", $tier, '-');
        continue;
    }
    $res = setPassword($row->mundane_id, $PASSWORD);
    if ($res === null) {
        printf("%-20s %-22s FAILED to load mundane #%d\n", $tier, $row->persona, $row->mundane_id);
        continue;
    }
    printf("%-20s %-22s %-16s %-8s %s\n",
        $tier,
        mb_strimwidth((string)$row->persona, 0, 22),
        $res['username'],
        $res['ok'] ? 'OK' : 'FAIL',
        (string)$row->scope);
}
printf("\nLog in at http://localhost:19080/orkui/  with the Username above + the password.\n\n");

if ($TIERS === 'imp') {
    $sib = firstRow("SELECT park_id FROM ork_park WHERE kingdom_id=$KID AND park_id<>$PID AND active='Active'
                     ORDER BY park_id LIMIT 1");
    $u = function ($tier) use ($targets) { return $targets[$tier] === null ? '' : trim((string)$targets[$tier]->username); };
    printf("# tests/e2e/imp.spec.ts\n");
    printf("export ORK3_E2E_PASSWORD='%s'\n", $PASSWORD);
    printf("export ORK3_E2E_IMP_PARK_OFFICER='%s'\n", $u('IMP Park Officer'));
    printf("export ORK3_E2E_IMP_KINGDOM_OFFICER='%s'\n", $u('IMP Kingdom Officer'));
    printf("export ORK3_E2E_IMP_PLAYER='%s'\n", $u('IMP Player'));
    printf("export ORK3_E2E_IMP_KINGDOM=%d ORK3_E2E_IMP_PARK=%d ORK3_E2E_IMP_SIBLING_PARK=%d\n\n",
        $KID, $PID, $sib === null ? 0 : (int)$sib->park_id);
}
