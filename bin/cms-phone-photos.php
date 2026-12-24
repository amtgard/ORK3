<?php

/**
 * Make the phone-sized copy of every photo in the CMS media library that was
 * uploaded before the site made one. New uploads get theirs as they arrive.
 * Safe to run again: photos that have a copy are skipped.
 *
 *   docker exec ork3-php8-app php /var/www/ork.amtgard.com/bin/cms-phone-photos.php
 */

require_once __DIR__ . '/../db-migrations/_cms_cli_bootstrap.php';

$media = new CmsMedia();
$last  = 0;
$made  = 0;
$seen  = 0;
do {
    $r     = $media->BackfillPhoneRenditions($last, 50);
    $last  = $r['last'];
    $made += $r['made'];
    $seen += $r['seen'];
} while ($r['seen'] > 0);
echo "photos checked: $seen, phone copies made: $made\n";
