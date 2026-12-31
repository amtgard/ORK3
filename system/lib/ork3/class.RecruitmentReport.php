<?php

/**
 * Player Recruitment Report: where new players came from ("How did you find
 * us?", ork_mundane.recruitment_source) and how each source's recruits
 * stuck around.
 *
 * Not JSON-whitelisted (orkservice/Json/index.php) and Run() checks the token
 * itself anyway. Reached only through orkui/model/model.Reports.php.
 *
 * Cohort = the New Player Attendance cohort (Report::GetNewPlayerAttendance
 * summary), so the two reports agree on the count for the same range and
 * scope: a player whose first-ever sign-in (mundane_id > 0, park_id > 0) is
 * in the range and who has no sign-in of any kind before it, credited to the
 * lowest park_id among their in-range sign-ins, counted when that park is an
 * active park in scope. Everything else is computed per player from there.
 */
class RecruitmentReport extends Ork3
{
    /** Retention milestones, in days after the first sign-in. */
    public const MILESTONES = [30, 60, 90, 180, 365];
    /**
     * "Still playing at day N" = at least one sign-in dated in [first+N, first+N+PLAY_WINDOW).
     * A player is eligible for day N once that whole window is over.
     */
    public const PLAY_WINDOW = 30;
    /** Sankey stages after "Came back"; each stage only follows players still playing at the one before. */
    public const FLOW_MILESTONES = [30, 60, 90, 180];
    /** Return funnel: reached the Nth distinct sign-in date within FUNNEL_DAYS of the first. */
    public const FUNNEL = [2, 3, 5, 10, 25];
    public const FUNNEL_DAYS = 180;
    /**
     * Came back = a second distinct sign-in date within this many days of the first.
     * Players younger than this are "not back yet" and sit out of the came-back % denominator.
     */
    public const COME_BACK_DAYS = 30;
    /** Dues paid = a payment dated within this many days of the first sign-in. */
    public const DUES_DAYS = 90;
    public const AWARD_WINDOWS = [14, 30, 60, 90];
    public const DEFAULT_AWARD_WINDOW = 30;
    /** Below this many eligible players a percentage is shown muted as "too few". */
    public const MIN_N = 10;
    /** Longest date range one run may cover. */
    public const MAX_RANGE_YEARS = 5;
    /** Range a run covers when no dates are given: the last this many months. */
    public const DEFAULT_RANGE_MONTHS = 12;
    /** Source filter value meaning "not answered" (recruitment_source = ''). */
    public const SOURCE_NONE = 'none';
    /** Answers filter: every answer, or only answers given at registration. */
    public const ANSWERS_ALL = 'all';
    public const ANSWERS_REGISTRATION = 'registration';
    public const CACHE_SECONDS = 300;

    public function __construct()
    {
        parent::__construct();
    }

    /** The default reporting window as ['StartDate' => Y-m-d, 'EndDate' => Y-m-d]. */
    public static function defaultRange(): array
    {
        return [
            'StartDate' => date('Y-m-d', strtotime('-' . self::DEFAULT_RANGE_MONTHS . ' months')),
            'EndDate'   => date('Y-m-d'),
        ];
    }

    /**
     * @param array $request Token, ScopeType ('Kingdom'|'Park'), ScopeId,
     *   StartDate, EndDate (Y-m-d; empty = defaultRange()), FilterParkId (kingdom scope only, 0 = all),
     *   Source ('' = all, a RecruitmentSource code, or 'none'), AwardWindow,
     *   Answers ('all' | 'registration').
     */
    public function Run($request)
    {
        $scopeType = (string)($request['ScopeType'] ?? '');
        $scopeId = (int)($request['ScopeId'] ?? 0);
        if (($scopeType !== 'Kingdom' && $scopeType !== 'Park') || !valid_id($scopeId)) {
            return ['Status' => InvalidParameter('A kingdom or park is required.')];
        }
        $uid = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        if (!valid_id($uid)) {
            return ['Status' => BadToken()];
        }
        if (!$this->CanView_Scope($uid, $scopeType, $scopeId)) {
            return ['Status' => NoAuthorization('Only officers of this ' . strtolower($scopeType) . ' can view its recruitment report.')];
        }

        $start = (string)($request['StartDate'] ?? '');
        $end = (string)($request['EndDate'] ?? '');
        $defaults = self::defaultRange();
        if ($start === '') {
            $start = $defaults['StartDate'];
        }
        if ($end === '') {
            $end = $defaults['EndDate'];
        }
        if (!self::_validDate($start) || !self::_validDate($end) || $start > $end) {
            return ['Status' => InvalidParameter('Pick a valid date range.')];
        }
        if ($start < self::_rangeFloor($end)) {
            return ['Status' => InvalidParameter('The date range can cover at most ' . self::MAX_RANGE_YEARS . ' years. Pick a later start date and run it again.')];
        }
        $window = (int)($request['AwardWindow'] ?? self::DEFAULT_AWARD_WINDOW);
        if (!in_array($window, self::AWARD_WINDOWS, true)) {
            $window = self::DEFAULT_AWARD_WINDOW;
        }
        $source = (string)($request['Source'] ?? '');
        if ($source !== self::SOURCE_NONE && RecruitmentSource::normalize($source) !== $source) {
            $source = ''; // unknown code reads as "all"
        }
        $answers = ($request['Answers'] ?? '') === self::ANSWERS_REGISTRATION ? self::ANSWERS_REGISTRATION : self::ANSWERS_ALL;

        $kingdomIds = $scopeType === 'Kingdom'
            ? array_map('intval', Ork3::$Lib->kingdom->GetStatsKingdomIds($scopeId))
            : [];
        $parks = $scopeType === 'Kingdom' ? $this->_scopeParks($kingdomIds) : [];
        $filterPark = (int)($request['FilterParkId'] ?? 0);
        if ($scopeType !== 'Kingdom' || !isset($parks[$filterPark])) {
            $filterPark = 0;
        }

        $t0 = microtime(true);
        $rows = $this->_cohort($scopeType, $scopeId, $kingdomIds, $start, $end);
        if ($rows === null) {
            return ['Status' => ProcessingError('The report could not be read. Please try again.')];
        }
        if ($filterPark > 0) {
            $rows = array_values(array_filter($rows, function ($p) use ($filterPark) {
                return $p['ParkId'] === $filterPark;
            }));
        }
        // Answers and personas are read fresh every run (never cached), so a backfill
        // made in the Account modal shows up on the very next run.
        $fresh = $this->_freshAnswers(array_column($rows, 'MundaneId'));
        if ($fresh === null) {
            return ['Status' => ProcessingError('The report could not be read. Please try again.')];
        }

        $players = [];
        foreach ($rows as $p) {
            $f = $fresh[$p['MundaneId']] ?? ['Persona' => '', 'Source' => '', 'Via' => ''];
            $p['Persona'] = $f['Persona'];
            $p['Source'] = $f['Source'];
            $p['Via'] = $f['Via'];
            // The key the source breakdowns use. "At registration only" sets later answers aside as not answered.
            $p['Key'] = ($p['Source'] === '' || ($answers === self::ANSWERS_REGISTRATION && $p['Via'] !== RecruitmentSource::VIA_REGISTRATION))
                ? self::SOURCE_NONE : $p['Source'];
            if ($source !== '' && $p['Key'] !== $source) {
                continue;
            }
            $players[] = $p;
        }

        $today = date('Y-m-d');
        $response = $this->_aggregate($players, $start, $end, $window, $today);
        $response['Status'] = Success();
        $response['Parks'] = array_values($parks);
        $response['Filters'] = [
            'StartDate'    => $start,
            'EndDate'      => $end,
            'FilterParkId' => $filterPark,
            'Source'       => $source,
            'AwardWindow'  => $window,
            'Answers'      => $answers,
        ];
        $response['AsOf'] = $today;
        $response['ElapsedMs'] = (int)round((microtime(true) - $t0) * 1000);
        return $response;
    }

    /** Earliest start date allowed for a given end date (MAX_RANGE_YEARS back). */
    private static function _rangeFloor($end)
    {
        return date('Y-m-d', strtotime($end . ' -' . self::MAX_RANGE_YEARS . ' years'));
    }

    /**
     * ORK admin; kingdom officer (edit) for a kingdom scope; park officer (edit)
     * or an officer of its kingdom for a park scope. HasAuthority walks
     * park -> kingdom -> parent kingdom (principalities) itself.
     * Underscored: token-free, never callable over the JSON service.
     */
    public function CanView_Scope($uid, $scopeType, $scopeId)
    {
        $uid = (int)$uid;
        $scopeId = (int)$scopeId;
        if (!valid_id($uid) || !valid_id($scopeId)) {
            return false;
        }
        $auth = Ork3::$Lib->authorization;
        if ($auth->HasAuthority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)) {
            return true;
        }
        $type = $scopeType === 'Park' ? AUTH_PARK : AUTH_KINGDOM;
        return (bool)$auth->HasAuthority($uid, $type, $scopeId, AUTH_EDIT);
    }

    private static function _validDate($d)
    {
        if (!is_string($d) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
            return false;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && (int)$m[1] >= 1990;
    }

    /** Active parks of the scope's kingdoms, park_id => [ParkId, Name]. */
    private function _scopeParks(array $kingdomIds)
    {
        $out = [];
        if (!$kingdomIds) {
            return $out;
        }
        $kids = implode(',', array_map('intval', $kingdomIds));
        $r = $this->db->query("SELECT park_id, name FROM " . DB_PREFIX . "park
            WHERE kingdom_id IN ($kids) AND active = 'Active' AND name IS NOT NULL AND name != ''
            ORDER BY name");
        // $DB is YapoMysql: the cursor starts before the first row, so next() first.
        while ($r && $r->size() > 0 && $r->next()) {
            $id = (int)$r->park_id;
            $out[$id] = ['ParkId' => $id, 'Name' => stripslashes((string)$r->name)];
        }
        return $out;
    }

    /**
     * One row per new player with the numeric facts the aggregates need. Cached
     * per scope + range (filters and the award window are applied in PHP), so
     * changing them re-renders without re-querying. Answers and personas are NOT
     * here: they change through the Account modal and are read fresh by
     * _freshAnswers. null on a DB failure.
     */
    private function _cohort($scopeType, $scopeId, array $kingdomIds, $start, $end)
    {
        $cacheKey = Ork3::$Lib->ghettocache->key([$scopeType, (int)$scopeId, implode('-', $kingdomIds), $start, $end]);
        $cached = Ork3::$Lib->ghettocache->get(__CLASS__ . '.Cohort2', $cacheKey, self::CACHE_SECONDS);
        if (is_array($cached)) {
            return $cached;
        }

        $A = DB_PREFIX . 'attendance';
        $P = DB_PREFIX . 'park';
        if ($scopeType === 'Park') {
            $pid = (int)$scopeId;
            $candScope = "a_k.park_id = $pid";
            $parkScope = "p.park_id = $pid";
        } else {
            $kids = implode(',', array_map('intval', $kingdomIds));
            $candScope = "a_k.park_id IN (SELECT pk.park_id FROM $P pk WHERE pk.kingdom_id IN ($kids))";
            $parkScope = "p.kingdom_id IN ($kids)";
        }
        // $start/$end are regex + checkdate validated above (mysql_real_escape_string is a no-op).
        // Candidates first: the distinct players who signed in somewhere in scope during
        // the range (anyone credited to an in-scope park must have done so), then their
        // in-range sign-ins by player. Written as a derived table rather than IN(): the
        // optimizer turns the IN() into a semi-join that probes a_in once per candidate
        // sign-in (~59k probes for ~5k candidates on a 5-year kingdom run), which was
        // ~90% of the run time. Same rows either way.
        // Credit = MIN(park_id) over the in-range sign-ins, exactly as New Player Attendance.
        // "No sign-in before the range" is a correlated MIN(date) per candidate: a NOT EXISTS
        // here gets materialized as an anti-join over the whole attendance index.
        // Each player's attendance is read once, as the sorted distinct dates; counts,
        // last sign-in and every windowed milestone are derived from that in PHP.
        $sql = "SELECT np.mundane_id, np.first_date, p.park_id, p.name AS park_name,
                (SELECT GROUP_CONCAT(DISTINCT a.date ORDER BY a.date SEPARATOR ',')
                    FROM $A a WHERE a.mundane_id = np.mundane_id) AS dates,
                (SELECT MIN(aw.date) FROM " . DB_PREFIX . "awards aw
                    WHERE aw.mundane_id = np.mundane_id AND aw.revoked = 0 AND aw.date >= np.first_date) AS first_award,
                (SELECT MIN(COALESCE(d.created_on, d.dues_from)) FROM " . DB_PREFIX . "dues d
                    WHERE d.mundane_id = np.mundane_id AND d.revoked = 0
                      AND COALESCE(d.created_on, d.dues_from) >= np.first_date) AS first_dues
            FROM (
                SELECT c.mundane_id, MIN(a_in.park_id) AS first_park_id, MIN(a_in.date) AS first_date
                FROM (
                    SELECT DISTINCT a_k.mundane_id FROM $A a_k
                    WHERE $candScope AND a_k.date >= '$start' AND a_k.date <= '$end' AND a_k.mundane_id > 0
                ) c
                INNER JOIN $A a_in ON a_in.mundane_id = c.mundane_id
                  AND a_in.park_id > 0
                  AND a_in.date >= '$start'
                  AND a_in.date <= '$end'
                WHERE (SELECT MIN(a_pre.date) FROM $A a_pre WHERE a_pre.mundane_id = c.mundane_id) >= '$start'
                GROUP BY c.mundane_id
            ) np
            INNER JOIN $P p ON p.park_id = np.first_park_id
                AND p.active = 'Active' AND p.name IS NOT NULL AND p.name != '' AND $parkScope";

        $r = $this->db->query($sql);
        if (!empty($r->__ERROR[0][1]) && $r->__ERROR[0][1] !== '00000') {
            logtrace('RecruitmentReport cohort query failed', $r->__ERROR);
            return null;
        }
        $rows = [];
        // $DB is YapoMysql: the cursor starts before the first row, so next() first.
        while ($r && $r->size() > 0 && $r->next()) {
            $first = (string)$r->first_date;
            $dates = array_values(array_filter(explode(',', (string)$r->dates)));
            if (!$dates) {
                $dates = [$first];
            }
            // Day offsets from the first sign-in, ascending, first = 0. Stored as a
            // string to keep the cache entry small on multi-year kingdom runs.
            $offsets = [];
            foreach ($dates as $d) {
                $offsets[] = self::_days($first, $d);
            }
            $rows[] = [
                'MundaneId'  => (int)$r->mundane_id,
                'ParkId'     => (int)$r->park_id,
                'ParkName'   => stripslashes((string)$r->park_name),
                'FirstDate'  => $first,
                'Offsets'    => implode(',', $offsets),
                'LastDate'   => (string)end($dates),
                'FirstAward' => $r->first_award ? (string)$r->first_award : null,
                'FirstDues'  => $r->first_dues ? (string)$r->first_dues : null,
            ];
        }
        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.Cohort2', $cacheKey, $rows);
    }

    /**
     * mundane_id => [Persona, Source, Via], read fresh (uncached) in chunks of
     * int-cast ids. null on a DB failure.
     */
    private function _freshAnswers(array $ids)
    {
        $out = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), 'valid_id')));
        foreach (array_chunk($ids, 1000) as $chunk) {
            $in = implode(',', $chunk);
            $r = $this->db->query("SELECT mundane_id, persona, recruitment_source, recruitment_source_via
                FROM " . DB_PREFIX . "mundane WHERE mundane_id IN ($in)");
            if (!empty($r->__ERROR[0][1]) && $r->__ERROR[0][1] !== '00000') {
                logtrace('RecruitmentReport answers query failed', $r->__ERROR);
                return null;
            }
            while ($r && $r->size() > 0 && $r->next()) {
                $out[(int)$r->mundane_id] = [
                    'Persona' => stripslashes((string)$r->persona),
                    'Source'  => RecruitmentSource::normalize((string)$r->recruitment_source),
                    'Via'     => (string)$r->recruitment_source_via,
                ];
            }
        }
        return $out;
    }

    private static function _days($from, $to)
    {
        return (int)round((strtotime($to . ' 00:00:00 UTC') - strtotime($from . ' 00:00:00 UTC')) / 86400);
    }

    private static function _pct($num, $den)
    {
        return $den > 0 ? round($num * 100 / $den, 1) : null;
    }

    /** Any sign-in offset in [$lo, $hi). Offsets are ascending. */
    private static function _hasIn(array $offsets, $lo, $hi)
    {
        foreach ($offsets as $o) {
            if ($o >= $hi) {
                return false;
            }
            if ($o >= $lo) {
                return true;
            }
        }
        return false;
    }

    /**
     * Per-player facts every bucket tallies, computed once. Each fact is
     * null when the player is too recent to tell, else true/false.
     */
    private static function _facts(array $p, $today)
    {
        $offsets = array_map('intval', explode(',', $p['Offsets']));
        $age = self::_days($p['FirstDate'], $today);
        $f = [
            'Age'     => $age,
            'Offsets' => $offsets,
            'SignIns' => count($offsets),
            'Back'    => $age >= self::COME_BACK_DAYS ? self::_hasIn($offsets, 1, self::COME_BACK_DAYS + 1) : null,
            'Dues'    => null,
            'Funnel'  => null,
            'Play'    => [],
        ];
        if ($age >= self::DUES_DAYS) {
            $f['Dues'] = $p['FirstDues'] !== null && self::_days($p['FirstDate'], $p['FirstDues']) <= self::DUES_DAYS;
        }
        if ($age >= self::FUNNEL_DAYS) {
            $within = 0;
            foreach ($offsets as $o) {
                if ($o <= self::FUNNEL_DAYS) {
                    $within++;
                }
            }
            $f['Funnel'] = $within;
        }
        foreach (self::MILESTONES as $m) {
            $f['Play'][$m] = $age >= $m + self::PLAY_WINDOW ? self::_hasIn($offsets, $m, $m + self::PLAY_WINDOW) : null;
        }
        return $f;
    }

    private static function _blank()
    {
        $b = ['N' => 0, 'Back' => 0, 'BackElig' => 0, 'Dues' => 0, 'DuesElig' => 0,
            'FunnelElig' => 0, 'Funnel' => array_fill_keys(self::FUNNEL, 0), 'Elig' => [], 'Play' => []];
        foreach (self::MILESTONES as $m) {
            $b['Elig'][$m] = 0;
            $b['Play'][$m] = 0;
        }
        return $b;
    }

    private static function _tally(array &$b, array $f)
    {
        $b['N']++;
        if ($f['Back'] !== null) {
            $b['BackElig']++;
            $b['Back'] += $f['Back'] ? 1 : 0;
        }
        if ($f['Dues'] !== null) {
            $b['DuesElig']++;
            $b['Dues'] += $f['Dues'] ? 1 : 0;
        }
        if ($f['Funnel'] !== null) {
            $b['FunnelElig']++;
            foreach (self::FUNNEL as $k) {
                $b['Funnel'][$k] += $f['Funnel'] >= $k ? 1 : 0;
            }
        }
        foreach (self::MILESTONES as $m) {
            if ($f['Play'][$m] !== null) {
                $b['Elig'][$m]++;
                $b['Play'][$m] += $f['Play'][$m] ? 1 : 0;
            }
        }
    }

    /** Every aggregate the page renders, from the (already filtered) player rows. */
    private function _aggregate(array $players, $start, $end, $window, $today)
    {
        $sourceKeys = array_merge(array_keys(RecruitmentSource::CODES), [self::SOURCE_NONE]);
        $labels = RecruitmentSource::CODES + [self::SOURCE_NONE => RecruitmentSource::NOT_ANSWERED_LABEL];
        $shorts = RecruitmentSource::SHORT + [self::SOURCE_NONE => RecruitmentSource::NOT_ANSWERED_LABEL];

        // Month buckets for the whole range, so empty months still show.
        $months = [];
        $cur = substr($start, 0, 7) . '-01';
        $last = substr($end, 0, 7) . '-01';
        while ($cur <= $last && count($months) < 600) {
            $months[] = substr($cur, 0, 7);
            $cur = date('Y-m-01', strtotime($cur . ' +1 month'));
        }
        $monthIdx = array_flip($months);
        $monthly = [];
        foreach ($sourceKeys as $k) {
            $monthly[$k] = array_fill(0, count($months), 0);
        }

        $bySource = [];
        $flows = ['all' => []];
        foreach ($sourceKeys as $k) {
            $bySource[$k] = self::_blank();
            $flows[$k] = [];
        }
        $all = self::_blank();
        $award = ['with' => self::_blank(), 'without' => self::_blank()];
        $awardTooRecent = 0;
        $awardInactive = 0;
        $detail = [];
        $answered = 0;
        $answeredReg = 0;

        foreach ($players as $p) {
            $key = $p['Key'];
            $f = self::_facts($p, $today);
            if ($p['Source'] !== '') {
                $answered++;
                $answeredReg += $p['Via'] === RecruitmentSource::VIA_REGISTRATION ? 1 : 0;
            }

            $mi = $monthIdx[substr($p['FirstDate'], 0, 7)] ?? null;
            if ($mi !== null) {
                $monthly[$key][$mi]++;
            }

            self::_tally($all, $f);
            self::_tally($bySource[$key], $f);

            // Retention flow: the path this player takes through the Sankey.
            $path = self::_flowPath($f);
            foreach (['all', $key] as $fk) {
                $prev = 'New players';
                foreach ($path as $node) {
                    $flows[$fk][$prev][$node] = ($flows[$fk][$prev][$node] ?? 0) + 1;
                    $prev = $node;
                }
            }

            // Early award, landmark style: only players whose window is over AND who
            // still signed in on/after its last day are compared, so an award can't
            // stand in for "was still around". Milestones inside the window are not compared.
            $daysToAward = $p['FirstAward'] !== null ? self::_days($p['FirstDate'], $p['FirstAward']) : null;
            if ($f['Age'] < $window) {
                $awardTooRecent++;
            } elseif (!self::_hasIn($f['Offsets'], $window, PHP_INT_MAX)) {
                $awardInactive++;
            } else {
                self::_tally($award[$daysToAward !== null && $daysToAward <= $window ? 'with' : 'without'], $f);
            }

            $detail[] = [
                'MundaneId'  => $p['MundaneId'],
                'Persona'    => $p['Persona'],
                'ParkId'     => $p['ParkId'],
                'ParkName'   => $p['ParkName'],
                'FirstDate'  => $p['FirstDate'],
                'Source'     => $labels[$p['Source'] === '' ? self::SOURCE_NONE : $p['Source']],
                'SourceKey'  => $p['Source'] === '' ? self::SOURCE_NONE : $p['Source'],
                'Later'      => $p['Source'] !== '' && $p['Via'] !== RecruitmentSource::VIA_REGISTRATION,
                'SignIns'    => $f['SignIns'],
                'LastDate'   => $p['LastDate'],
                'FirstAward' => $p['FirstAward'],
                'DuesPaid'   => $p['FirstDues'] !== null,
            ];
        }

        $n = $all['N'];
        $sources = [];
        foreach ($sourceKeys as $k) {
            $b = $bySource[$k];
            $sources[] = [
                'Key'        => $k,
                'Label'      => $labels[$k],
                'Short'      => $shorts[$k],
                'N'          => $b['N'],
                'Few'        => $b['N'] < self::MIN_N,
                'PctOfTotal' => self::_pct($b['N'], $n),
            ] + self::_rates($b);
        }

        $funnel = [];
        foreach (self::FUNNEL as $k) {
            $funnel[] = ['Reached' => $k, 'N' => $all['Funnel'][$k], 'Pct' => self::_pct($all['Funnel'][$k], $all['FunnelElig'])];
        }

        $sankey = [];
        foreach ($flows as $fk => $edges) {
            $links = [];
            foreach ($edges as $from => $tos) {
                foreach ($tos as $to => $v) {
                    $links[] = ['source' => $from, 'target' => $to, 'value' => $v];
                }
            }
            $sankey[$fk] = $links;
        }

        $overall = ['N' => $n] + self::_rates($all);
        $comparable = [];
        foreach (self::MILESTONES as $m) {
            $comparable[$m] = $m > $window;
        }
        return [
            'Stats' => [
                'NewPlayers'    => $n,
                'Answered'      => $answered,
                'AnsweredReg'   => $answeredReg,
                'AnsweredLater' => $answered - $answeredReg,
                'AnsweredPct'   => self::_pct($answered, $n),
                'Back'          => $all['Back'],
                'BackElig'      => $all['BackElig'],
                'BackPct'       => $overall['BackPct'],
                'Day90'         => $overall['Retention'][90],
            ],
            'Sources'  => $sources,
            'Overall'  => $overall,
            'Monthly'  => ['Months' => $months, 'Series' => $monthly],
            'Sankey'   => $sankey,
            'Funnel'   => ['Days' => self::FUNNEL_DAYS, 'Eligible' => $all['FunnelElig'], 'Few' => $all['FunnelElig'] > 0 && $all['FunnelElig'] < self::MIN_N, 'TooRecent' => $n - $all['FunnelElig'], 'Steps' => $funnel],
            'EarlyAward' => [
                'Window'     => $window,
                'TooRecent'  => $awardTooRecent,
                'Inactive'   => $awardInactive,
                'Comparable' => $comparable,
                'With'       => ['N' => $award['with']['N'], 'Retention' => self::_retention($award['with'])],
                'Without'    => ['N' => $award['without']['N'], 'Retention' => self::_retention($award['without'])],
            ],
            'Players'  => $detail,
            'Milestones' => self::MILESTONES,
            'Rules' => [
                'MinN'         => self::MIN_N,
                'PlayWindow'   => self::PLAY_WINDOW,
                'ComeBackDays' => self::COME_BACK_DAYS,
                'DuesDays'     => self::DUES_DAYS,
                'FunnelDays'   => self::FUNNEL_DAYS,
                'MaxYears'     => self::MAX_RANGE_YEARS,
            ],
        ];
    }

    /** Came back, retention and dues rates for one bucket, each with its eligible n. */
    private static function _rates(array $b)
    {
        return [
            'Back'      => $b['Back'],
            'BackElig'  => $b['BackElig'],
            'BackPct'   => self::_pct($b['Back'], $b['BackElig']),
            'BackFew'   => $b['BackElig'] > 0 && $b['BackElig'] < self::MIN_N,
            'Retention' => self::_retention($b),
            'Dues'      => $b['Dues'],
            'DuesElig'  => $b['DuesElig'],
            'DuesPct'   => self::_pct($b['Dues'], $b['DuesElig']),
            'DuesFew'   => $b['DuesElig'] > 0 && $b['DuesElig'] < self::MIN_N,
        ];
    }

    /** milestone => [Eligible, Playing, Pct, Few, TooRecent]. */
    private static function _retention(array $b)
    {
        $out = [];
        foreach (self::MILESTONES as $m) {
            $out[$m] = [
                'Eligible'  => $b['Elig'][$m],
                'Playing'   => $b['Play'][$m],
                'Pct'       => self::_pct($b['Play'][$m], $b['Elig'][$m]),
                'Few'       => $b['Elig'][$m] > 0 && $b['Elig'][$m] < self::MIN_N,
                'TooRecent' => $b['N'] - $b['Elig'][$m],
            ];
        }
        return $out;
    }

    /**
     * Sankey nodes after "New players". Each stage only follows the players who
     * were still playing at the one before; "not back yet", "lapsed" and "too
     * recent" are sinks. Uses the same per-player facts as the stat cards, so a
     * node and the card with the same name agree.
     */
    private static function _flowPath(array $f)
    {
        if ($f['Back'] === null) {
            return ['Not back yet'];
        }
        if (!$f['Back']) {
            return ['Not back within 30 days'];
        }
        $path = ['Came back'];
        foreach (self::FLOW_MILESTONES as $m) {
            if ($f['Play'][$m] === null) {
                $path[] = "Day $m: too recent";
                break;
            }
            if (!$f['Play'][$m]) {
                $path[] = "Day $m: lapsed";
                break;
            }
            $path[] = "Day $m: still playing";
        }
        return $path;
    }
}
