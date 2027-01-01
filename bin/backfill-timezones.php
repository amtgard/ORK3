#!/usr/bin/env php
<?php

/**
 * Fill in the timezone of every kingdom, park, park day and event date
 * (class.Timezone.php has the rules). Works offline.
 *
 *     php bin/backfill-timezones.php              # show what would change, write nothing
 *     php bin/backfill-timezones.php --write      # save it
 *     php bin/backfill-timezones.php --refresh    # also work out again every timezone
 *                                                 # that a person did not choose
 *     php bin/backfill-timezones.php --list       # also list what was left or rejected
 *
 * Apply db-migrations/2027-01-01-timezones.sql first. On production, run it inside
 * the live app container with the prod environment selected:
 *
 *     sudo docker exec -e ENVIRONMENT=PROD -e HTTP_HOST=ork.amtgard.com <app> \
 *         php /var/www/ork.amtgard.com/bin/backfill-timezones.php
 *
 * Safe to run again: without --refresh it only fills in what is empty. --refresh also
 * covers past event dates, so one that used its park's timezone follows a park that has
 * since moved.
 */

$args    = array_slice($argv, 1);
$unknown = array_diff($args, array('--write', '--refresh', '--list'));
if ($unknown) {
    fwrite(STDERR, 'Unknown option ' . implode(' ', $unknown) . ". Expected --write, --refresh or --list.\n");
    exit(1);
}

ob_start();
require(__DIR__ . '/../startup.php');
ob_end_clean();

$backfill = new Timezone();
$data     = $backfill->read();
if (in_array(array(), $data, true)) {
    fwrite(STDERR, "A table came back empty. Has db-migrations/2027-01-01-timezones.sql been applied?\n");
    exit(1);
}
$plan = $backfill->plan(...array_merge($data, array(in_array('--refresh', $args, true) ? Timezone::EVERY_KIND : array())));

printf("Boundaries: timezone-boundary-builder %s\n\n", TimezoneLookup::release());
foreach (array('kingdom' => 'Kingdoms', 'park' => 'Parks', 'event' => 'Event dates', 'parkday' => 'Park days') as $kind => $label) {
    $sources = $plan['sources'][$kind];
    if ($kind === 'parkday') {
        $sources["uses its park's"] = $sources['none'] ?? 0;
        unset($sources['none']);
    }
    $parts = array();
    foreach ($sources as $source => $n) {
        $parts[] = "$source $n";
    }
    printf("%-12s %5d  (%s)  to change: %d\n", $label, array_sum($sources), implode(', ', $parts), count($plan['changes'][$kind]));
}
printf("\nLeft without a timezone: %d. Coordinates rejected: %d.\n", count($plan['unresolved']), count($plan['rejected']));
foreach ($plan['skipped'] as $note) {
    echo "Skipped: $note\n";
}
if (in_array('--list', $args, true)) {
    foreach (array('unresolved' => 'left', 'rejected' => 'rejected') as $key => $label) {
        foreach ($plan[$key] as [$kind, $id, $note]) {
            echo "$label\t$kind\t$id\t$note\n";
        }
    }
}

if (!in_array('--write', $args, true)) {
    echo "\nNothing written. Add --write to save.\n";
    exit(0);
}
$backfill->write($plan);
echo "\nSaved.\n";
