<?php

/**
 * Imports the starter battle games (tools/battlegame/starter-games.json) into the library: public, origin
 * "Amtgard standard", kept by nobody. Re-running never duplicates. A game already there (same title, owner-less
 * Amtgard standard) is updated as follows; one an admin removed is skipped and not brought back.
 *
 *   Overwritten from the file: every core field (BattleGameCatalog::CORE_FIELDS: summary, rules, setup, win and safety
 *   text, player counts, lives and respawn, filters such as siege or youth, durations and so on). A core field the file
 *   does not give is reset to empty. When any differs, the totals, rev and updated_at / updated_by change too.
 *   Added: the file's map, only when the game has no map at all and its teams, objectives and zones still match the file
 *   in number (a NOTE line says so otherwise).
 *   Never touched: modes, purposes, tags, teams, roles, objectives, restrictions, props, variants, credits, zones, other
 *   child rows, existing maps, visibility and any moderation hold.
 *
 *   docker exec ork3-php8-app php /var/www/ork.amtgard.com/tools/battlegame/import-starter-games.php [--dry-run] [--file=path.json] [--admin=MUNDANE_ID]
 *   php tools/battlegame/import-starter-games.php --test ...   (the ork_test database, through tests/bootstrap.php)
 *
 * Without --test it loads startup.php with the ambient ENVIRONMENT (the site's own config and database).
 * --dry-run  validates every game and says whether it would be created, updated or skipped, and whether a map would be
 *            added. Reads the database, writes nothing.
 * --admin    the ORK admin recorded in the activity log as the importer (default 0, "the system").
 * Exit code 1 when any game fails validation or a write fails; 0 otherwise.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
// startup.php and the test bootstrap set globals of their own: keep every name here prefixed.
$bglImportOpts  = getopt('', ['dry-run', 'file:', 'admin:', 'test']);
$bglImportFile  = (string) ($bglImportOpts['file'] ?? __DIR__ . '/starter-games.json');
$bglImportDry   = array_key_exists('dry-run', $bglImportOpts);
$bglImportAdmin = (int) ($bglImportOpts['admin'] ?? 0);

$_SERVER['HTTP_HOST'] ??= 'localhost';
if (array_key_exists('test', $bglImportOpts)) {
    require dirname(__DIR__, 2) . '/tests/bootstrap.php';
} else {
    require_once dirname(__DIR__, 2) . '/startup.php';
}

$bglImportData = json_decode((string) @file_get_contents($bglImportFile), true);
if (!is_array($bglImportData) || !is_array($bglImportData['games'] ?? null)) {
    fwrite(STDERR, "Cannot read games from $bglImportFile\n");
    exit(1);
}
$bglImporter = new BattleGame();
$bglImportFailed = 0;
foreach ($bglImportData['games'] as $bglImportEntry) {
    $doc  = is_array($bglImportEntry['doc'] ?? null) ? $bglImportEntry['doc'] : [];
    $name = (string) ($bglImportEntry['name'] ?? ($doc['core']['title'] ?? '?'));
    $map  = is_array($bglImportEntry['map'] ?? null) ? $bglImportEntry['map'] : null;
    $r = $bglImportDry
        ? $bglImporter->previewStandard($doc, $bglImportAdmin, $map)
        : $bglImporter->importStandard($doc, $bglImportAdmin, $map);
    if ((int) $r['Status'] !== 0) {
        $bglImportFailed++;
        echo ($bglImportDry ? 'INVALID  ' : 'FAILED   ') . "$name: " . $r['Error'] . (isset($r['Errors']) ? ' ' . json_encode($r['Errors']) : '') . "\n";
        continue;
    }
    if ($bglImportDry) {
        $map = $r['AddMap'] ? 'adds a map' : 'adds no map';
        echo "OK       $name: would " . match (true) {
            $r['Action'] === 'create' => "CREATE, $map",
            $r['Action'] === 'update' => 'UPDATE #' . $r['Id'] . ", $map",
            default                   => 'SKIP #' . $r['Id'] . ($r['Removed'] ? ' (removed)' : ' (nothing to change)'),
        } . "\n";
    } elseif (!empty($r['Updated'])) {
        echo "UPDATED  $name (#" . $r['Id'] . ")\n";
    } elseif (!empty($r['Skipped'])) {
        echo "SKIPPED  $name (already #" . $r['Id'] . ")\n";
    } else {
        echo "CREATED  $name (#" . $r['Id'] . ")\n";
    }
    if (!empty($r['MapNote'])) {
        echo "NOTE     $name: " . $r['MapNote'] . "\n";
    }
}
exit($bglImportFailed > 0 ? 1 : 0);
