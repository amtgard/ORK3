<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Spec §17.5: nothing outside Waiver may read ork_mundane.waivered raw. The flag is only a cache;
 * the truth is Waiver::activeSql/activeExpr/isActive. Every token containing the word `waivered`
 * in the five trees must match an allow-list entry [file, needle (a substring of the source line),
 * reason], and every entry must still match something.
 */
final class WaiverRawFlagGuardTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';
    private const TREES = ['system/lib/ork3', 'orkservice', 'orkui/controller', 'orkui/model', 'bin'];
    private const EXEMPT = ['system/lib/ork3/class.Waiver.php'];

    /** @return list<array{0:string,1:string,2:string}> */
    private static function allowList(): array
    {
        $write = 'write';
        $var = 'variable/parameter';
        $key = 'key/case label/registration';
        $alias = 'aliased read of activeExpr';
        $raw = 'deliberate raw read';
        return [
            ['system/lib/ork3/class.Report.php', '\'m.mundane_id\',\'m.persona\',\'m.park_id\',\'m.kingdom_id\',\'m.restricted\',W', $alias],
            ['system/lib/ork3/class.Report.php', '\'Waivered\' => $r->waivered,', $alias],
            ['system/lib/ork3/class.Report.php', '$waivered = $request[\'Waivered\'] ? Waiver::activeSql(\'m\') . " and" : "', $var],
            ['system/lib/ork3/class.Report.php', '$mundane_join = (!empty($native_populace) || !empty($waivered))', $var],
            ['system/lib/ork3/class.Report.php', '$waivered', $var],
            ['system/lib/ork3/class.Report.php', '$peer_field count(week) as weeks_attended, sum(weekly_attendance) as p', $var],
            ['system/lib/ork3/class.Report.php', 'a.date_week3 as week, a.date_year as year, a.kingdom_id, a.park_id, ma', $alias],
            ['system/lib/ork3/class.Report.php', '\'Waivered\' => $r->waivered', $alias],
            ['system/lib/ork3/class.Report.php', '" . Waiver::activeExpr(\'m\') . " AS waivered,', $alias],
            ['system/lib/ork3/class.Report.php', 'm.mundane_id, m.persona, " . Waiver::activeExpr(\'m\') . " AS waivered, ', $alias],
            ['system/lib/ork3/class.Report.php', '$base_ok         = !$suspended && $r->waivered == 1 && $dues_ok && $me', $alias],
            ['system/lib/ork3/class.Report.php', '\'Waivered\'        => (int)$r->waivered,', $alias],
            ['system/lib/ork3/class.Event.php', '"SELECT m.mundane_id, m.persona, m.is_legend, er.status, " . Waiver::a', $alias],
            ['system/lib/ork3/class.Event.php', '\'Waivered\' => (bool)$r->waivered,', $alias],
            ['system/lib/ork3/class.Player.php', '\'Waivered\' => Waiver::isActive($this->mundane->waivered, $this->mundan', $key],
            ['system/lib/ork3/class.Player.php', '$this->mundane->waivered = $request[\'Waivered\'] ? 1 : 0;', $write],
            ['system/lib/ork3/class.Player.php', '$this->mundane->waivered = 1;', $write],
            ['system/lib/ork3/class.Player.php', 'if ((int)$this->mundane->waivered === 1) {', $write],
            ['system/lib/ork3/class.Player.php', '$this->mundane->waivered          = 0;', $write],
            ['system/lib/ork3/class.Player.php', '$this->mundane->waivered = Waiver::onPlayerMoved((int)$request[\'Mundan', $write],
            ['system/lib/ork3/class.Player.php', 'logtrace("set_waiver() - force waivered", $request);', $key],
            ['system/lib/ork3/class.Player.php', 'logtrace("set_waiver() - force waivered (false)", $request);', $key],
            ['system/lib/ork3/class.Player.php', '"SELECT mundane_id FROM " . DB_PREFIX . "mundane WHERE " . $scope_col ', $raw],
            ['system/lib/ork3/class.Player.php', '$this->db->query("UPDATE " . DB_PREFIX . "mundane SET waivered = 0, wa', $write],
            ['system/lib/ork3/class.Player.php', '[\'waivered\' => 0]', $key],
            ['system/lib/ork3/class.PopulationExplorer.php', '\'waivered\'              => $this->_crit(\'Waivered\', \'Status\', \'bool\'),', $key],
            ['system/lib/ork3/class.PopulationExplorer.php', '\'waivered\'          => $this->_col(\'Waivered\', \'Status\', \'bool\'),', $key],
            ['system/lib/ork3/class.PopulationExplorer.php', 'case \'waivered\':', $key],
            ['system/lib/ork3/class.WaiverBulkExpire.php', '\'SELECT m.mundane_id FROM \' . DB_PREFIX . \'mundane m WHERE \' . $pred .', $raw],
            ['system/lib/ork3/class.SearchService.php', 'public function Player($type, $search, $limit = 15, $kingdom_id = null', $var],
            ['system/lib/ork3/class.SearchService.php', 'if (is_numeric($waivered) && $waivered > 0) {', $var],
            ['system/lib/ork3/class.SearchService.php', '`restricted`, `suspended`, `suspended_at`, `suspended_until`, " . Waiv', $alias],
            ['system/lib/ork3/class.SearchService.php', '\'Waivered\' => $q->waivered,', $alias],
            ['orkservice/Search/SearchService.registration.php', 'array( \'waivered\',\'request\',true,\'int\',true ),', $key],
            ['orkui/controller/controller.Admin.php', '$waivered = !empty($this->request->Waivered);', $var],
            ['orkui/controller/controller.Admin.php', '$result = $this->Admin->get_top_parks_by_attendance($limit, $start_dat', $var],
            ['orkui/controller/controller.Admin.php', '$this->data[\'Waivered\'] = $waivered;', $var],
            ['orkui/controller/controller.Reports.php', 'private function _peerage_waivered_duespaid($peerage, $type = null, $d', $var],
            ['orkui/controller/controller.Reports.php', '$waivered,', $var],
            ['orkui/controller/controller.Reports.php', 'public function waivered($type = null)', $key],
            ['orkui/controller/controller.PlayerAjax.php', '$waivered      = (int)($_POST[\'Waivered\']     ?? 0);', $var],
            ['orkui/controller/controller.PlayerAjax.php', '\'Waivered\'      => $waivered,', $var],
            ['orkui/model/model.Admin.php', 'public function get_top_parks_by_attendance($limit = 25, $start_date =', $var],
            ['orkui/model/model.Admin.php', 'return $this->Report->GetTopParksByAttendance(array(\'Limit\' => $limit,', $var],
            ['orkui/model/model.Reports.php', 'public function active_players($type, $id, $period_type, $period, $min', $var],
            ['orkui/model/model.Reports.php', '\'Waivered\' => !is_null($waivered) && $waivered ? true : false,', $var],
            ['orkui/model/model.Reports.php', '\'UnWaivered\' => !is_null($waivered) && !$waivered ? true : false,', $var],
            ['orkui/model/model.Reports.php', 'public function player_roster($type, $id, $waivered, $duespaid = 0, $b', $var],
            ['orkui/model/model.Reports.php', '\'Waivered\' => !is_null($waivered) && 1 == $waivered ? 1 : 0,', $var],
            ['orkui/model/model.Reports.php', '\'UnWaivered\' => !is_null($waivered) && 0 == $waivered ? 1 : 0,', $var],
        ];
    }

    /** @return list<array{0:string,1:int,2:string}> [relative path, line, trimmed source line] */
    private static function hits(): array
    {
        $out = [];
        foreach (self::TREES as $tree) {
            $dir = realpath(self::ROOT . '/' . $tree);
            if ($dir === false) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (!$file->isFile() || substr($file->getFilename(), -4) !== '.php') {
                    continue;
                }
                $rel = $tree . substr($file->getPathname(), strlen($dir));
                if (in_array($rel, self::EXEMPT, true)) {
                    continue;
                }
                $src = (string) file_get_contents($file->getPathname());
                $lines = explode("\n", $src);
                foreach (token_get_all($src) as $t) {
                    if (!is_array($t) || $t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
                        continue;
                    }
                    if (preg_match('/(?<![A-Za-z0-9_-])waivered(?![A-Za-z0-9_])/', $t[1])) {
                        $out[$rel . ':' . $t[2]] = [$rel, (int) $t[2], trim($lines[$t[2] - 1] ?? '')];
                    }
                }
            }
        }
        return array_values($out);
    }

    public function testNoUnlistedRawWaiveredReaders(): void
    {
        $allow = self::allowList();
        $bad = [];
        foreach (self::hits() as [$rel, $line, $text]) {
            $ok = false;
            foreach ($allow as [$file, $needle]) {
                if ($file === $rel && strpos($text, $needle) !== false) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                $bad[] = "$rel:$line: $text";
            }
        }
        $this->assertSame([], $bad, "Unlisted use of `waivered`. Read it through Waiver::activeSql/inactiveSql/activeExpr/isActive:\n" . implode("\n", $bad));
    }

    public function testEveryAllowListEntryStillMatches(): void
    {
        $hits = self::hits();
        $stale = [];
        foreach (self::allowList() as [$file, $needle, $reason]) {
            $found = false;
            foreach ($hits as [$rel, , $text]) {
                if ($rel === $file && strpos($text, $needle) !== false) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $stale[] = "$file: $needle ($reason)";
            }
        }
        $this->assertSame([], $stale, "Stale allow-list entries:\n" . implode("\n", $stale));
    }
}
