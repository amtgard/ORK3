<?php
/**
 * seed-demo-park.php: LOCAL DEV ONLY
 *
 * Builds the fictional Kingdom of the Silver Reach and its park, Willowmere, so
 * help videos never show a real player. Every persona here is invented. Re-run it
 * before each recording: it deletes the demo kingdom and rebuilds it from scratch.
 *
 * SAFETY: refuses to run unless the database host is a local dev one.
 *
 * Run from the repo root (docker: inside ork3-php8-app; see README.md here):
 *   php tools/help-videos/seed-demo-park.php
 * Prints the JSON the recorder needs: park id, login, and the two dates used on camera.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
set_error_handler(static fn (int $n): bool => $n === E_DEPRECATED || $n === E_USER_DEPRECATED);

define('DONOTWEBSERVICE', true);
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost:19080';
chdir(dirname(__DIR__, 2) . '/orkui');
ob_start(); require dirname(__DIR__, 2) . '/startup.php'; ob_end_clean();
if (!in_array(DB_HOSTNAME, ['ork3-php8-db', '127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSING TO RUN: local dev databases only.\n"); exit(1);
}
ini_set('display_errors', 'stderr');

const KINGDOM = 'Kingdom of the Silver Reach';
const PARK = 'Willowmere';

global $DB;
function rows($sql) { global $DB; $DB->Clear(); $r = $DB->DataSet($sql); $o = []; while ($r && $r->Next()) { $o[] = clone $r; } return $o; }
function val($sql, $f) { global $DB; $DB->Clear(); $r = $DB->DataSet($sql); return ($r && $r->Next()) ? $r->$f : null; }
function run($sql) { global $DB; $DB->Clear(); $DB->Execute($sql); }
function ok($label, $r) {
    $s = is_array($r['Status'] ?? null) ? $r['Status'] : $r;
    // SetOfficer answers [] on success
    if ($s !== [] && ($s['Status'] ?? 1) != 0) { fwrite(STDERR, "$label: " . json_encode($r) . "\n"); exit(1); }
    return $r['Detail'] ?? ($s['Detail'] ?? null);
}

// ---- remove the previous run -------------------------------------------------
$kid = (int) val("SELECT kingdom_id FROM ork_kingdom WHERE name = '" . KINGDOM . "'", 'kingdom_id');
$ids = [];
foreach (['kingdom_id', 'park_id', 'mundane_id'] as $col) {
    $ids[$col] = [0];
}
if ($kid) {
    $ids['kingdom_id'][] = $kid;
    foreach (['park_id' => 'ork_park', 'mundane_id' => 'ork_mundane'] as $col => $table) {
        $list = val("SELECT GROUP_CONCAT($col) v FROM $table WHERE kingdom_id = $kid", 'v');
        if ($list) { $ids[$col] = array_map('intval', explode(',', $list)); }
    }
}
foreach (['kingdom_id' => DIR_KINGDOM_HERALDRY . '%04d', 'park_id' => DIR_PARK_HERALDRY . '%05d'] as $col => $f) {
    foreach (array_filter($ids[$col]) as $id) { foreach (['.png', '.jpg'] as $ext) { @unlink(sprintf($f, $id) . $ext); } }
}
if ($kid) {
    $pairs = val("SELECT GROUP_CONCAT(CONCAT(c.table_name, ':', c.column_name)) v FROM information_schema.columns c
        JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE'
        WHERE c.table_schema = DATABASE() AND c.table_name LIKE 'ork\\_%' AND c.column_name IN ('kingdom_id', 'park_id', 'mundane_id')", 'v');
    foreach (explode(',', $pairs) as $pair) {
        [$t, $col] = explode(':', $pair);
        $in = implode(',', array_filter($ids[$col]));
        if ($in !== '') { run("DELETE FROM `$t` WHERE `$col` IN ($in)"); }
    }
}

// ---- a throwaway administrator to create things with ---------------------------
$salt = md5('demo'); $far = date('Y-m-d H:i:s', time() + 31536000);
run("DELETE FROM ork_mundane WHERE username = 'demo.stagehand'");
run("INSERT INTO ork_mundane (given_name, surname, other_name, username, persona, email, park_id, kingdom_id, token, waiver_ext, password_expires, password_salt, xtoken, reeve_qualified_until)
     VALUES ('', '', '', 'demo.stagehand', 'Stagehand', '', 0, 0, '', '', '$far', '$salt', '', '0000-00-00')");
$admin = (int) val("SELECT mundane_id FROM ork_mundane WHERE username = 'demo.stagehand'", 'mundane_id');
run("INSERT INTO ork_authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES ($admin, 0, 0, 0, 0, 'admin')");
$T = Ork3::$Lib->authorization->CreateSession($admin, 'help video seed');
$T = is_array($T) ? ($T['Token'] ?? reset($T)) : $T;

// Invented heraldry: a two-colour shield with one simple charge.
function shield(array $a, array $b, string $charge): array {
    $im = imagecreatetruecolor(400, 400); imagesavealpha($im, true); imageantialias($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    $c = fn ($x) => imagecolorallocate($im, ...$x);
    $outline = function (int $in) { $o = [[40 + $in, 24 + $in], [360 - $in, 24 + $in]];
        for ($t = 0; $t <= 40; $t++) { $y = 200 + (176 - $in) * $t / 40; $o[] = [200 + (160 - $in) * cos($t / 40 * M_PI / 2) ** 0.8, $y]; }
        for ($t = 40; $t >= 0; $t--) { $y = 200 + (176 - $in) * $t / 40; $o[] = [200 - (160 - $in) * cos($t / 40 * M_PI / 2) ** 0.8, $y]; }
        return array_merge(...$o); };
    imagefilledpolygon($im, $outline(0), $c([238, 232, 213]));
    imagefilledpolygon($im, $outline(10), $c($a));
    if ($charge === 'tower') {
        imagefilledrectangle($im, 150, 140, 250, 300, $c($b));
        foreach ([138, 184, 230] as $x) { imagefilledrectangle($im, $x, 104, $x + 32, 140, $c($b)); }
        imagefilledrectangle($im, 138, 132, 262, 150, $c($b)); imagefilledellipse($im, 200, 250, 44, 50, $c($a)); imagefilledrectangle($im, 178, 250, 222, 300, $c($a));
    } else { // a willow leaf over water
        imagefilledellipse($im, 200, 160, 74, 190, $c($b)); imagesetthickness($im, 6); imageline($im, 200, 90, 200, 280, $c($a));
        imagesetthickness($im, 10);
        for ($x = 112; $x < 288; $x++) { $y = 300 + 9 * sin($x / 12); imagefilledellipse($im, $x, (int) $y, 10, 10, $c($b)); }
    }
    ob_start(); imagepng($im); return ['Heraldry' => base64_encode(ob_get_clean()), 'HeraldryMimeType' => 'image/png'];
}

// ---- kingdom and park ----------------------------------------------------------
$lib = Ork3::$Lib;
$kid = (int) ok('kingdom', $lib->kingdom->CreateKingdom(['Token' => $T, 'Name' => KINGDOM, 'Abbreviation' => 'SVR', 'ParentKingdomId' => 0,
    'AttendancePeriodType' => 'month', 'AttendancePeriod' => 6, 'AttendanceWeeklyMinimum' => 2, 'AttendanceDailyMinimum' => 6,
    'AttendanceCreditMinimum' => 9, 'MonthlyCreditMaximum' => 6, 'DuesPeriodType' => 'month', 'DuesPeriod' => 6, 'DuesAmount' => 6, 'KingdomDuesTake' => 3, 'Heraldry' => '']));
$title = (int) val("SELECT parktitle_id FROM ork_parktitle WHERE kingdom_id = $kid AND title = 'Shire'", 'parktitle_id')
    ?: (int) val("SELECT parktitle_id FROM ork_parktitle WHERE kingdom_id = $kid ORDER BY class LIMIT 1", 'parktitle_id');
$mk = fn ($name, $abbr) => (int) ok('park', $lib->park->CreatePark(['Token' => $T, 'KingdomId' => $kid, 'Name' => $name, 'Abbreviation' => $abbr, 'ParkTitleId' => $title, 'Heraldry' => '']));
$pid = $mk(PARK, 'WM');
$pid2 = $mk('Foxglove Hollow', 'FH');
ok('kingdom heraldry', $lib->heraldry->SetKingdomHeraldry(['Token' => $T, 'KingdomId' => $kid] + shield([43, 58, 103], [203, 213, 225], 'tower')));
ok('park heraldry', $lib->heraldry->SetParkHeraldry(['Token' => $T, 'ParkId' => $pid] + shield([22, 101, 82], [240, 199, 94], 'leaf')));
run("UPDATE ork_park SET city = 'Willowmere', province = 'Silver Reach', address = '12 Old Mill Green',
     description = 'A friendly park on the old mill green. New players are always welcome, and we have loaner gear for everyone.',
     directions = 'Park by the boathouse and look for the blue pavilion.' WHERE park_id = $pid");
run("INSERT INTO ork_parkday (park_id, recurrence, week_of_month, week_day, month_day, time, purpose, description, address, city, province, postal_code, google_geocode, latitude, longitude, location, map_url, location_url)
     VALUES ($pid, 'weekly', 0, 'Saturday', 0, '13:00:00', 'park-day', '', '12 Old Mill Green', 'Willowmere', 'Silver Reach', '', '', 0, 0, '', '', '')");

// ---- players -------------------------------------------------------------------
$personas = ['Maren Thistledown', 'Osric Fennwick', 'Tamsin Greywater', 'Bram Oakenhollow', 'Isolde Marrowind', 'Corvin Ashlocke', 'Perrin Duskmantle',
    'Lysa Bellweather', 'Hob Underbramble', 'Sable Wintermoor', 'Jorund Stonekettle', 'Wren Hallowfen', 'Edda Copperleaf', 'Thane Briarwick', 'Nim Fogwhistle', 'Galen Rooksbane'];
$p = [];
foreach ($personas as $name) {
    $first = strtolower(strtok($name, ' '));
    $r = $lib->player->CreatePlayer(['Token' => $T, 'GivenName' => '', 'Surname' => '', 'OtherName' => '', 'UserName' => "demo.$first", 'Persona' => $name, 'Email' => "$first@example.com",
        'ParkId' => $pid, 'KingdomId' => $kid, 'Restricted' => 0, 'Waivered' => 1, 'Waiver' => '', 'WaiverMimeType' => '', 'HasImage' => 0, 'Image' => '', 'ImageMimeType' => '', 'IsActive' => 1, 'Password' => 'password']);
    ok($name, $r);
    $p[$first] = (int) val("SELECT MAX(mundane_id) v FROM ork_mundane WHERE park_id = $pid AND persona = '$name'", 'v');
}
foreach (['Monarch' => 'maren', 'Regent' => 'osric', 'Prime Minister' => 'tamsin', 'Champion' => 'bram', 'GMR' => 'isolde'] as $role => $who) {
    ok($role, $lib->park->SetOfficer(['Token' => $T, 'ParkId' => $pid, 'KingdomId' => $kid, 'MundaneId' => $p[$who], 'Role' => $role]));
}

// Someone from another park, for the "played before?" search.
ok('Briony', $lib->player->CreatePlayer(['Token' => $T, 'GivenName' => '', 'Surname' => '', 'OtherName' => '', 'UserName' => 'demo.briony', 'Persona' => 'Briony Tarnwick', 'Email' => 'briony@example.com',
    'ParkId' => $pid2, 'KingdomId' => $kid, 'Restricted' => 0, 'Waivered' => 1, 'Waiver' => '', 'WaiverMimeType' => '', 'HasImage' => 0, 'Image' => '', 'ImageMimeType' => '', 'IsActive' => 1, 'Password' => 'password']));

// ---- a season of Saturdays -----------------------------------------------------
mt_srand(7);
$classes = [];
foreach (rows("SELECT class_id, name FROM ork_class") as $c) { $classes[] = (int) $c->class_id; }
$i = 0; $last = strtotime('last saturday');
foreach ($p as $who => $id) {
    $class = $classes[(3 + 5 * $i++) % count($classes)];
    for ($w = 1; $w <= 30; $w++) {
        if (mt_rand(0, 99) < ($i < 9 ? 82 : 58)) {
            ok('attendance', $lib->attendance->AddAttendance(['Token' => $T, 'ParkId' => $pid, 'MundaneId' => $id, 'ClassId' => $class, 'Date' => date('Y-m-d', $last - $w * 604800), 'Credits' => 1]));
        }
    }
}

// ---- awards and recommendations --------------------------------------------------
$aw = fn ($n) => (int) val("SELECT award_id FROM ork_award WHERE name = '$n'", 'award_id');
foreach ([['wren', 'Order of the Rose', 2], ['corvin', 'Order of the Warrior', 3], ['lysa', 'Order of the Dragon', 2], ['hob', 'Order of the Smith', 1]] as [$who, $name, $max]) {
    for ($r = 1; $r <= $max; $r++) {
        ok($name, $lib->player->AddAward(['Token' => $T, 'RecipientId' => $p[$who], 'AwardId' => $aw($name), 'Rank' => $r, 'Date' => date('Y-m-d', strtotime('-' . (24 - 4 * $r) . ' weeks')),
            'GivenById' => $p['maren'], 'Note' => '', 'ParkId' => $pid, 'KingdomId' => 0, 'EventId' => 0, 'CustomName' => '']));
    }
}
foreach ([
    ['lysa', 'Order of the Dragon', 3, 'osric', 'Painted the new park banner and taught two beginners how to do it.'],
    ['hob', 'Order of the Smith', 2, 'tamsin', 'Organized the autumn quest day from start to finish.'],
    ['corvin', 'Order of the Warrior', 4, 'bram', 'Won the sword and board ladder three weeks running.'],
    ['edda', 'Order of the Rose', 1, 'isolde', 'Brings water and snacks for everyone, every single week.'],
] as [$who, $name, $rank, $by, $why]) {
    $S = $lib->authorization->CreateSession($p[$by], 'help video seed'); $S = is_array($S) ? ($S['Token'] ?? reset($S)) : $S;
    unset($_SESSION['is_authorized_mundane_id']);
    ok('recommendation', $lib->player->AddAwardRecommendation(['Token' => $S, 'MundaneId' => $p[$who], 'AwardId' => $aw($name), 'Rank' => $rank, 'Reason' => $why]));
}

run("DELETE FROM ork_authorization WHERE mundane_id = $admin");
run("DELETE FROM ork_session WHERE mundane_id = $admin");
run("DELETE FROM ork_mundane WHERE mundane_id = $admin");
echo json_encode(['park_id' => $pid, 'kingdom_id' => $kid, 'username' => 'demo.maren', 'password' => 'password',
    'park_day' => (int) date('j', $last), 'court_date' => date('F j, Y', strtotime('next saturday')), 'court_name' => date('F', strtotime('next saturday')) . ' Park Court']), "\n";
