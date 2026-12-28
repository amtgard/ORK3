#!/usr/bin/env php
<?php

/**
 * IMP file sweep: brings the stored photo files (DIR_IMP, default assets/imp/)
 * back in line with the ork_imp_photo rows (ImpPhoto::fileSweep()).
 *
 *   - files of photos whose row is 'removed' (a takedown whose file delete
 *     failed, or a file backup restored over a newer database) are deleted;
 *   - files no row names, older than 24 hours (an upload that crashed between
 *     writing its files and saving its row) are deleted;
 *   - active or hidden photos whose master file is missing are reported, since
 *     only a restore can bring them back.
 *
 * Dry run by default: it prints what it would do and deletes nothing. Add
 * --apply to delete. Exit status: 0 clean, 1 something is left to look at
 * (a missing master, or a file that could not be deleted), 2 refused.
 *
 *     php bin/imp-sweep-files.php            # report only
 *     php bin/imp-sweep-files.php --apply    # delete removed and orphaned files
 *
 * Run it as the web user (www-data, uid 33), which owns the files. Optional cron
 * (see docs/imp-deploy.md):
 *
 *     # /etc/cron.d/ork-imp-sweep-files
 *     40 3 * * * www-data /usr/bin/php /var/www/ORK3/bin/imp-sweep-files.php --apply >> /var/log/ork-imp-sweep-files.log 2>&1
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
    fwrite(STDERR, 'Unknown option: ' . implode(' ', $unknown) . "\nUsage: php bin/imp-sweep-files.php [--apply]\n");
    exit(2);
}
$apply = in_array('--apply', $args, true);

// The site config reads $_SERVER['HTTP_HOST'] for its URL constants; a CLI run
// has none. Nothing here builds a URL, so any well-formed value will do.
if (empty($_SERVER['HTTP_HOST'])) {
    $_SERVER['HTTP_HOST'] = (string) (getenv('HTTP_HOST') ?: 'localhost');
}

require_once dirname(__DIR__) . '/startup.php';

$r = Ork3::$Lib->impphoto->fileSweep($apply);
if ((int) $r['Status'] !== 0) {
    fwrite(STDERR, 'Refused: ' . $r['Error'] . "\n");
    exit(2);
}

$stamp = date('Y-m-d H:i:s');
$verb = $apply ? 'deleted' : 'would delete';
foreach ($r['Removed'] as $x) {
    printf("[%s] removed photo %d: %s %d file(s) of %s\n", $stamp, $x['PhotoId'], $verb, $x['Files'], $x['FileKey']);
}
foreach ($r['Orphans'] as $x) {
    printf("[%s] orphan (no photo row, over %dh old): %s %d file(s) of %s\n", $stamp, ImpPhoto::ORPHAN_MIN_AGE_HOURS, $verb, $x['Files'], $x['FileKey']);
}
foreach ($r['Missing'] as $x) {
    printf("[%s] MISSING master for %s photo %d (%s): restore it from the file backup\n", $stamp, $x['Status'], $x['PhotoId'], $x['FileKey']);
}
foreach ($r['Failed'] as $path) {
    printf("[%s] FAILED to delete %s: check its owner and permissions\n", $stamp, $path);
}
printf(
    "[%s] %s: %d removed-photo key(s), %d orphan key(s), %d missing master(s), %d failed delete(s)%s\n",
    $stamp,
    $apply ? 'applied' : 'dry run',
    count($r['Removed']),
    count($r['Orphans']),
    count($r['Missing']),
    count($r['Failed']),
    $apply || (!$r['Removed'] && !$r['Orphans']) ? '' : ' (run with --apply to delete)'
);
exit($r['Missing'] || $r['Failed'] ? 1 : 0);
