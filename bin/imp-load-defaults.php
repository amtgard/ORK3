#!/usr/bin/env php
<?php

/**
 * IMP default photos: puts the photos in tools/imp-defaults/ into the Amtgard
 * library, where every kingdom and park with Marketing on can use them.
 *
 * Run by hand, once, after the migrations. It needs an ORK admin's player id:
 * that person is recorded as the uploader, so they must be able to confirm the
 * same four statements the upload page asks for. Without --confirm it lists the
 * photos and the statements, and writes nothing.
 *
 *     php bin/imp-load-defaults.php                       # list only
 *     php bin/imp-load-defaults.php --as=123 --confirm    # load them
 *
 * Safe to run again: a photo already loaded is skipped, and one that has been
 * taken down stays down. Run it as the web user (www-data, uid 33), which owns
 * the stored files. Exit status: 0 done, 1 a photo failed, 2 refused.
 *
 * CLI only: bin/ sits under the web docroot.
 */

if ('cli' !== PHP_SAPI) {
    header('HTTP/1.1 404 Not Found');
    exit(2);
}

$as = 0;
$confirm = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--confirm') {
        $confirm = true;
    } elseif (preg_match('/^--as=([1-9]\d*)$/', $arg, $m) === 1) {
        $as = (int) $m[1];
    } else {
        fwrite(STDERR, "Unknown option: {$arg}\nUsage: php bin/imp-load-defaults.php [--as=<admin player id> --confirm]\n");
        exit(2);
    }
}
if ($confirm && $as === 0) {
    fwrite(STDERR, "Refused: --confirm needs --as=<admin player id>.\n");
    exit(2);
}

// The site config reads $_SERVER['HTTP_HOST'] for its URL constants; a CLI run
// has none. Nothing here builds a URL, so any well-formed value will do.
if (empty($_SERVER['HTTP_HOST'])) {
    $_SERVER['HTTP_HOST'] = (string) (getenv('HTTP_HOST') ?: 'localhost');
}

require_once dirname(__DIR__) . '/startup.php';

$dir = dirname(__DIR__) . '/tools/imp-defaults/';
$set = json_decode((string) file_get_contents($dir . 'photos.json'), true);
if (!is_array($set) || empty($set['photos'])) {
    fwrite(STDERR, "Refused: {$dir}photos.json could not be read.\n");
    exit(2);
}

if (!$confirm) {
    foreach ($set['photos'] as $ph) {
        printf("%s: %s [%s]\n", $ph['file'], $ph['title'], implode(', ', $ph['tags']));
    }
    echo "\nNothing was written. Look at each photo in {$dir} first. Adding --as=<admin player id> --confirm\n"
        . "loads them and records that this admin confirms, for every photo:\n";
    foreach (ImpPhoto::attestationText() as $line) {
        echo '  - ' . $line . "\n";
    }
    exit(0);
}

// One run at a time: two would race for the same stored files.
$lock = fopen(__FILE__, 'r');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Refused: another run is loading the photos.\n");
    exit(2);
}

$photos = Ork3::$Lib->impphoto;
$photos->setActor($as);
$failed = 0;
foreach ($set['photos'] as $ph) {
    $r = $photos->addDefault((string) $ph['file'], [
        'Title' => $ph['title'],
        'Description' => $ph['description'],
        'CreditRequired' => $set['credit_required'],
        'PhotographerIsUploader' => false,
        'PhotographerCredit' => $set['credit'],
        'PhotographerUrl' => $set['photographer_url'],
        'FocalX' => $ph['focal'][0],
        'FocalY' => $ph['focal'][1],
        'Tags' => $ph['tags'],
        'Attest' => array_fill_keys(array_keys(ImpPhoto::attestationText()), true),
    ], $dir . $ph['file']);
    if ((int) $r['Status'] === 3) {
        fwrite(STDERR, 'Refused: ' . $r['Error'] . "\n");
        exit(2);
    }
    if ((int) $r['Status'] !== 0) {
        $failed++;
        echo "FAILED {$ph['file']}: {$r['Error']}\n";
        continue;
    }
    echo $r['Added'] ? "added {$ph['file']} as photo {$r['PhotoId']}\n"
        : "skipped {$ph['file']}: already photo {$r['PhotoId']} ({$r['PhotoStatus']})\n";
}
exit($failed ? 1 : 0);
