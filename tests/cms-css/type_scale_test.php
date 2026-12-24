<?php

// tests/cms-css/type_scale_test.php — run: php tests/cms-css/type_scale_test.php
//
// The public pages use seven text sizes. This reads the public stylesheets and
// block templates and fails on a fixed size outside the list, or on a typeface
// written out by name where the theme's own should be used.

const SCALE = array('12px', '14px', '16px', '20px', '26px', '32px', '42px');
// The home page headline (it steps down on a phone) is the one larger size.
const DISPLAY = array('58px');

$dir   = __DIR__ . '/../../orkui/template/default/frontdoor/';
$files = array_merge(
    array($dir . 'css/frontdoor.css', $dir . 'css/blocks.css', $dir . 'css/blog.css', $dir . 'css/orgsite.css'),
    glob($dir . '*.tpl'),
    glob($dir . 'blocks/*.tpl'),
    glob($dir . 'blocks/_shared/*.tpl')
);

$fails = 0;
foreach ($files as $file) {
    $text = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($file));
    preg_match_all('/font-size:\s*(\d*\.?\d+(?:px|rem))/', $text, $m);
    foreach (array_unique($m[1]) as $size) {
        if (!in_array($size, SCALE, true) && !in_array($size, DISPLAY, true)) {
            echo 'FAIL  ' . basename($file) . ": font-size $size is not one of the seven sizes\n";
            $fails++;
        }
    }
    preg_match_all('/font-family:\s*([^;"}]+)/', $text, $m);
    foreach (array_unique($m[1]) as $face) {
        if (!preg_match('/^(var\(--fd-font|inherit|"?$|monospace|ui-monospace)/', trim($face)) && strpos($face, 'Font Awesome') === false) {
            echo 'FAIL  ' . basename($file) . ': font-family ' . trim($face) . " bypasses the theme\n";
            $fails++;
        }
    }
}
echo $fails ? "\n$fails FAILED\n" : 'PASS  ' . count($files) . " public files keep to the text scale\n";
exit($fails ? 1 : 0);
