<?php

// tests/cms-theme/presets_test.php — run: php tests/cms-theme/presets_test.php
//
// A ready-made look must be readable everywhere and must survive the save path
// unchanged.

require_once __DIR__ . '/../../system/lib/ork3/class.CmsThemeTokens.php';

$fails = 0;
$check = function ($label, $ok) use (&$fails) {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $label . "\n";
    $fails += $ok ? 0 : 1;
};

foreach (CmsThemeTokens::Presets() as $preset) {
    $bad = array_map(function ($i) {
        return "{$i['mode']}: {$i['label']} {$i['ratio']}";
    }, CmsThemeTokens::ContrastIssues($preset['tokens']));
    $check("{$preset['name']}: every text pairing reaches 4.5:1" . ($bad ? ' [' . implode('; ', $bad) . ']' : ''), !$bad);
    $kept = CmsThemeTokens::Validate($preset['tokens']);
    ksort($kept);
    $want = $preset['tokens'];
    ksort($want);
    $check("{$preset['name']}: the save path keeps every value", $kept == $want);
}

$labels = array_column(CmsThemeTokens::ContrastIssues(array('--fd-primary' => '#ffee88', '--fd-text' => '#cccccc')), 'label');
$check('a pale primary is reported for links', in_array('Links on the page', $labels, true));
$check('pale body text is reported', in_array('Body text on the page', $labels, true));

exit($fails ? 1 : 0);
