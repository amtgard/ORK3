#!/usr/bin/env php
<?php

/**
 * IMP Press Kit file sweep: brings the stored press files
 * (DIR_IMP . 'press/', default assets/imp/press/) back in line with the
 * ork_imp_press_version rows (ImpPress::fileSweep()).
 *
 *   - files of versions stamped deleted, or of items that are deleted (an
 *     unlink that failed, or a file backup restored over a newer database),
 *     are deleted;
 *   - files no version row names, older than 24 hours (an upload that crashed
 *     between storing its file and saving its row) are deleted;
 *   - live versions whose file is missing are reported, since only a restore
 *     can bring them back.
 *
 * Dry run by default: it prints what it would do and deletes nothing. Add
 * --apply to delete. Exit status: 0 clean, 1 something is left to look at
 * (a missing file, or a file that could not be deleted), 2 refused.
 *
 *     php bin/imp-press-sweep-files.php            # report only
 *     php bin/imp-press-sweep-files.php --apply    # delete dead and orphaned files
 *
 * Run it as the web user (www-data, uid 33), which owns the files. Optional cron
 * (see docs/imp-deploy.md):
 *
 *     # /etc/cron.d/ork-imp-press-sweep-files
 *     50 3 * * * www-data /usr/bin/php /var/www/ORK3/bin/imp-press-sweep-files.php --apply >> /var/log/ork-imp-press-sweep-files.log 2>&1
 *
 * CLI only: bin/ sits under the web docroot.
 */

if ('cli' !== PHP_SAPI) {
    header('HTTP/1.1 404 Not Found');
    exit(2);
}

$args = array_slice($argv, 1);
$unknown = array_diff($args, ['--apply']);
if ($unknown) {
    fwrite(STDERR, 'Unknown option: ' . implode(' ', $unknown) . "\nUsage: php bin/imp-press-sweep-files.php [--apply]\n");
    exit(2);
}
$apply = in_array('--apply', $args, true);

// The site config reads $_SERVER['HTTP_HOST'] for its URL constants; a CLI run
// has none. Nothing here builds a URL, so any well-formed value will do.
if (empty($_SERVER['HTTP_HOST'])) {
    $_SERVER['HTTP_HOST'] = (string) (getenv('HTTP_HOST') ?: 'localhost');
}

require_once dirname(__DIR__) . '/startup.php';

$r = Ork3::$Lib->imppress->fileSweep($apply);
if ((int) $r['Status'] !== 0) {
    fwrite(STDERR, 'Refused: ' . $r['Error'] . "\n");
    exit(2);
}

$stamp = date('Y-m-d H:i:s');
$verb = $apply ? 'deleted' : 'would delete';
foreach ($r['Removed'] as $x) {
    printf("[%s] deleted version %d of item %d: %s %s\n", $stamp, $x['Version'], $x['ItemId'], $verb, $x['FileKey']);
}
foreach ($r['Orphans'] as $x) {
    printf("[%s] orphan (no version row, over %dh old): %s %s\n", $stamp, ImpPress::ORPHAN_MIN_AGE_HOURS, $verb, $x['FileKey']);
}
foreach ($r['Missing'] as $x) {
    printf("[%s] MISSING file for version %d of item %d (%s): restore it from the file backup\n", $stamp, $x['Version'], $x['ItemId'], $x['FileKey']);
}
foreach ($r['Failed'] as $path) {
    printf("[%s] FAILED to delete %s: check its owner and permissions\n", $stamp, $path);
}
printf(
    "[%s] %s: %d dead-version file(s), %d orphan file(s), %d missing file(s), %d failed delete(s)%s\n",
    $stamp,
    $apply ? 'applied' : 'dry run',
    count($r['Removed']),
    count($r['Orphans']),
    count($r['Missing']),
    count($r['Failed']),
    $apply || (!$r['Removed'] && !$r['Orphans']) ? '' : ' (run with --apply to delete)'
);
exit($r['Missing'] || $r['Failed'] ? 1 : 0);
