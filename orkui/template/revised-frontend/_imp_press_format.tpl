<?php
/**
 * How the Press pages print a day and a file size. Include it, then use
 * $impLongDate($ymd) and $impBytes($n).
 */
/** 'YYYY-MM-DD…' to 'December 7, 2026'; '' when it is not a date. */
$impLongDate = static function ($ymd): string {
    $s = is_scalar($ymd) ? substr((string) $ymd, 0, 10) : '';
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return '';
    }
    return date('F j, Y', (int) mktime(12, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]));
};
/** 1024-based, as ImpPressCore.formatBytes: "812 KB", "2.4 MB". */
$impBytes = static function ($n): string {
    $n = max(0, (int) $n);
    $trim = static function (float $v): string {
        $s = number_format($v, 1, '.', '');
        return substr($s, -2) === '.0' ? substr($s, 0, -2) : $s;
    };
    if ($n < 1024) {
        return $n . ($n === 1 ? ' byte' : ' bytes');
    }
    if ($n < 1048576) {
        return (int) round($n / 1024) . ' KB';
    }
    if ($n < 1073741824) {
        return $trim($n / 1048576) . ' MB';
    }
    return $trim($n / 1073741824) . ' GB';
};
