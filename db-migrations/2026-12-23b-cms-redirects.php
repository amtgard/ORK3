<?php

/**
 * Load the site-wide 301 redirects listed in amtgard-specs/redirects.json.
 * Re-runnable: an entry for the same old path is replaced.
 *   docker exec ork3-php8-app php /var/www/ork.amtgard.com/db-migrations/2026-12-23b-cms-redirects.php
 */

require_once __DIR__ . '/_cms_cli_bootstrap.php';

$spec = json_decode((string) file_get_contents(__DIR__ . '/amtgard-specs/redirects.json'), true);
if (!is_array($spec) || !isset($spec['redirects'])) {
    fwrite(STDERR, "redirects.json is missing or not valid JSON\n");
    exit(1);
}

$cms  = new CmsPage();
$done = 0;
foreach ($spec['redirects'] as $r) {
    $from = strtolower(trim((string) ($r['from'] ?? ''), '/'));
    $to   = (string) ($r['to'] ?? '');
    // RecordRedirect drops an unsafe target but still writes the row, so check first.
    if ($from === '' || $to === '' || !CmsSanitizer::IsSafeUrl($to) || !$cms->RecordRedirect('global', 0, $from, null, $to, 1)) {
        fwrite(STDERR, "skipped: '$from' -> '$to'\n");
        continue;
    }
    $done++;
}
echo "$done redirect(s) loaded\n";
