<?php

/**
 * class.TournamentExport.php
 *
 * Read-only builder that composes a multi-tab .xlsx workbook for a single
 * tournament: a "Summary & Standings" tab followed by one tab per bracket,
 * formatted by the bracket's method.
 *
 * Reuses existing library methods (no new SQL):
 *   Ork3::$Lib->report->TournamentReport(['TournamentId'=>..])      -> tournament header
 *   Ork3::$Lib->tournament->GetBrackets(['TournamentId'=>..])       -> brackets
 *   Ork3::$Lib->tournament->GetStandings(['BracketId'=>..])         -> ranked standings (routes to points/ironman)
 *   Ork3::$Lib->tournament->GetMatches(['BracketId'=>..])           -> match records
 *   Ork3::$Lib->tournamentreport->GetBracketPlacements(['BracketId'=>..]) -> podium 1/2/3
 *     (derived from GetStandings; empty until the bracket is complete/finalized)
 *
 * Quick CLI check (from anywhere):
 *   docker exec -i ork3-php8-app php -r 'chdir("/var/www/ork.amtgard.com"); require "/var/www/ork.amtgard.com/startup.php";
 *     $r=(new TournamentExport())->BuildWorkbook(["TournamentId"=>14]);
 *     echo $r["Path"]."\n".$r["Filename"]."\n";'
 */
require_once(__DIR__ . '/../vendor/SimpleXlsx.php');

class TournamentExport extends Ork3
{
    /**
     * Mundane-id => home info, built once per workbook:
     *   [mundane_id => ['kingdom'=>name, 'park'=>name, 'abbr'=>"KCG:AR"]]
     * Used for team-member "(KINGDOM:PARK)" decoration and the Participants tab's
     * Home Kingdom / Home Park columns (which must reflect the person's HOME, not the
     * tournament-host kingdom that GetParticipants reports).
     */
    private $homeMap = [];

    /** Friendly labels for bracket methods. */
    private static $METHOD_LABELS = [
        'single'      => 'Single Elimination',
        'double'      => 'Double Elimination',
        'swiss'       => 'Swiss',
        'round-robin' => 'Round Robin',
        'ironman'     => 'Ironman',
        'points'      => "Judge's Score",
    ];

    /** Generic column widths used by every bracket sheet (extra entries are ignored). */
    private static $WIDTHS = [8, 26, 18, 30, 9, 9, 9, 9, 12, 12, 12, 12, 12, 12];

    /**
     * Build the workbook for a tournament.
     * @return array ['Status'=>..., 'Path'=>tmpfile|null, 'Filename'=>name|null]
     */
    public function BuildWorkbook($request)
    {
        $tid = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tid)) {
            return ['Status' => InvalidParameter('TournamentId required'), 'Path' => null, 'Filename' => null];
        }

        // Header must be FRESH, not the 1800s-cached Report::TournamentReport() — a
        // rename / move / re-link between the last report view and the export would
        // otherwise stamp a stale name/date/location onto the workbook.
        $t = $this->freshTournamentHeader($tid);
        if (!$t) {
            return ['Status' => InvalidParameter('Tournament not found'), 'Path' => null, 'Filename' => null];
        }

        $br       = Ork3::$Lib->tournament->GetBrackets(['TournamentId' => $tid]);
        $brackets = $br['Detail'] ?? [];

        // Tournament-wide participant roster (all brackets), used for the
        // Participants tab and to collect mundane_ids for abbreviation decoration.
        $partsAll = Ork3::$Lib->tournament->GetParticipants(['TournamentId' => $tid]);
        $participants = $partsAll['Detail'] ?? [];

        // Team bracket-ids: a team's GetParticipants rows attach the team's SUMMED
        // snapshot + host kingdom to each member via the participant_mundane join, so
        // the Participants sheet must not read individual snapshots from them — those
        // people come through the dedicated team-member roster instead.
        $teamBracketIds = [];
        $bundles = [];
        $memberMids = [];
        // A linked player may be stored with an empty alias; name them by persona.
        $names = [];
        foreach ($participants as $p) {
            $names[(int)($p['ParticipantId'] ?? 0)] = $this->personaOrAlias($p);
        }
        $number = 0;
        foreach ($brackets as $b) {
            $number++; // the same #N the tournament page shows
            $b['Number'] = $number;
            $bid    = (int)$b['BracketId'];
            $method = (string)($b['Method'] ?? '');
            $st     = Ork3::$Lib->tournament->GetStandings(['BracketId' => $bid]);
            $pl     = Ork3::$Lib->tournamentreport->GetBracketPlacements(['BracketId' => $bid]);
            $mt     = Ork3::$Lib->tournament->GetMatches(['BracketId' => $bid]);
            $rows   = $st['Detail'] ?? [];
            foreach ($rows as &$sr) {
                if (trim((string)($sr['Alias'] ?? '')) === '') {
                    $sr['Alias'] = $names[(int)($sr['ParticipantId'] ?? 0)] ?? '';
                }
            }
            unset($sr);
            // Unplaced rows (disqualified, annulled) go last, in the order given.
            $rows = array_merge(
                array_values(array_filter($rows, fn ($x) => TournamentReport::IsPlaced($x))),
                array_values(array_filter($rows, fn ($x) => !TournamentReport::IsPlaced($x)))
            );
            foreach ($rows as $sr) {
                foreach (($sr['Members'] ?? []) as $mem) {
                    if (is_array($mem) && (int)($mem['MundaneId'] ?? 0) > 0) {
                        $memberMids[] = (int)$mem['MundaneId'];
                    }
                }
            }
            $isTeam = (($b['Participants'] ?? 'individual') === 'team');
            if ($isTeam) {
                $teamBracketIds[$bid] = true;
            }
            $bundles[] = [
                'Bracket'    => $b,
                'Method'     => $method,
                'IsTeam'     => $isTeam,
                'Final'      => TournamentReport::IsFinalStatus($b['Status'] ?? ''),
                'Standings'  => $rows,
                'Placements' => $pl['Placements'] ?? [],
                // Swiss rows voided with nobody in them are not matches.
                'Matches'    => array_values(array_filter($mt['Detail'] ?? [], fn ($m) => empty($m['Voided'])
                    || (int)($m['Participant1Id'] ?? 0) > 0 || (int)($m['Participant2Id'] ?? 0) > 0)),
            ];
        }

        // One abbreviation lookup for every mundane referenced anywhere in the workbook
        // (team members + tournament-wide participants).
        foreach ($participants as $p) {
            if ((int)($p['MundaneId'] ?? 0) > 0) {
                $memberMids[] = (int)$p['MundaneId'];
            }
        }
        $this->homeMap = $this->mundaneHomeMap($memberMids);

        $xlsx = new SimpleXlsx();
        $this->addSummarySheet($xlsx, $t, $bundles);
        $this->addParticipantsSheet($xlsx, $t, $participants, $teamBracketIds);
        foreach ($bundles as $bundle) {
            $this->addBracketSheet($xlsx, $bundle);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'tnxlsx');
        $xlsx->writeToFile($tmp);

        return ['Status' => Success(), 'Path' => $tmp, 'Filename' => $this->fileName($t)];
    }

    // ---- Summary sheet ---------------------------------------------------

    private function addSummarySheet($xlsx, $t, $bundles)
    {
        $rows = [];
        $rows[] = [['v' => (string)($t['Name'] ?? 'Tournament'), 's' => SimpleXlsx::S_TITLE]];
        $rows[] = [['v' => 'PLAYTEST RESULTS: the Tournament module is in open playtesting. Verify before relying on or sharing.', 's' => SimpleXlsx::S_LABEL]];

        $date = $this->fmtDate($t['DateTime'] ?? ($t['Date'] ?? ''));
        if ($date !== '') {
            $rows[] = [['v' => 'Date', 's' => SimpleXlsx::S_LABEL], $date];
        }

        $loc = (string)($t['KingdomName'] ?? '');
        if (!empty($t['ParkName'])) {
            $loc = trim($loc . ' / ' . $t['ParkName']);
        }
        if ($loc !== '') {
            $rows[] = [['v' => 'Location', 's' => SimpleXlsx::S_LABEL], $loc];
        }

        if (!empty($t['EventName'])) {
            $rows[] = [['v' => 'Event', 's' => SimpleXlsx::S_LABEL], (string)$t['EventName']];
        }

        $totParts = 0;
        $totMatches = 0;
        foreach ($bundles as $b) {
            $totParts += count($b['Standings']);
            $totMatches += $this->matchCount($b);
        }
        $rows[] = [['v' => 'Brackets', 's' => SimpleXlsx::S_LABEL], (int)count($bundles)];
        $rows[] = [['v' => 'Entries', 's' => SimpleXlsx::S_LABEL], (int)$totParts];
        $rows[] = [['v' => 'Matches', 's' => SimpleXlsx::S_LABEL], (int)$totMatches];
        $rows[] = [];

        $rows[] = $this->styleHeader(['Bracket', 'Format', 'Type', 'Entries', 'Matches', 'Status', 'Champion', '2nd', '3rd']);
        foreach ($bundles as $b) {
            $bk   = $b['Bracket'];
            $pods = $this->summaryPodium($b);
            $rows[] = [
                (string)$this->bracketLabel($bk),
                (string)$this->methodLabel($b['Method']),
                $b['IsTeam'] ? 'Team' : 'Individual',
                (int)count($b['Standings']),
                $this->matchCount($b),
                ucfirst((string)($bk['Status'] ?? '')),
                $pods['Final'] ? ['v' => $pods[1] ?? '', 's' => SimpleXlsx::S_GOLD] : $pods[1],
                $pods['Final'] ? ['v' => $pods[2] ?? '', 's' => SimpleXlsx::S_SILVER] : $pods[2],
                $pods['Final'] ? ['v' => $pods[3] ?? '', 's' => SimpleXlsx::S_BRONZE] : $pods[3],
            ];
        }

        $xlsx->addSheet('Summary & Standings', $rows, [
            'colWidths' => [34, 18, 12, 9, 9, 12, 28, 28, 28],
        ]);
    }

    // ---- Participants sheet ----------------------------------------------

    /**
     * Tournament-wide roster: one row per distinct person (deduped by mundane_id;
     * alias-only entrants kept individually). Team-bracket entrants are expanded to
     * their individual members. Warrior/Griffon "on Date" come from the
     * registration-time snapshot (warrior_level/griffon_level); "Today" is the live
     * ladder level computed from ork_awards. Active rows first, then withdrawn, then
     * disqualified — each group alpha by persona.
     */
    private function addParticipantsSheet($xlsx, $t, $participants, $teamBracketIds = [])
    {
        // Collapse to distinct people; a person in multiple brackets is one row.
        // Status precedence: a person is "active" if ANY of their entries is active.
        $byKey = [];
        $upsert = function ($mid, $name, $kingdom, $park, $wSnap, $gSnap, $status, $number = 0) use (&$byKey) {
            $mid    = (int)$mid;
            $status = strtolower(trim((string)$status)) ?: 'active';
            // Alias-only entrants are told apart by player number, not by name.
            $key    = $mid > 0 ? ('m' . $mid) : ((int)$number > 0 ? ('n' . (int)$number) : ('a' . strtolower(trim((string)$name))));
            if (!isset($byKey[$key])) {
                $byKey[$key] = [
                    'MundaneId'   => $mid,
                    'Name'        => (string)$name,
                    'KingdomName' => (string)$kingdom,
                    'ParkName'    => (string)$park,
                    'WarriorSnap' => (int)$wSnap,
                    'GriffonSnap' => (int)$gSnap,
                    'Status'      => $status,
                ];
            } else {
                // Most-active status wins; fill any home/snapshot fields a prior
                // (e.g. team-member) row left blank.
                if ($status === 'active') {
                    $byKey[$key]['Status'] = 'active';
                }
                if ($byKey[$key]['KingdomName'] === '' && $kingdom !== '') {
                    $byKey[$key]['KingdomName'] = (string)$kingdom;
                }
                if ($byKey[$key]['ParkName'] === '' && $park !== '') {
                    $byKey[$key]['ParkName']    = (string)$park;
                }
                if ($byKey[$key]['WarriorSnap'] === 0 && (int)$wSnap > 0) {
                    $byKey[$key]['WarriorSnap'] = (int)$wSnap;
                }
                if ($byKey[$key]['GriffonSnap'] === 0 && (int)$gSnap > 0) {
                    $byKey[$key]['GriffonSnap'] = (int)$gSnap;
                }
            }
        };

        foreach ($participants as $p) {
            // Skip any row from a team bracket: the team's collapsed row (MundaneId=0,
            // team alias) AND its members (which carry the team's SUMMED snapshot + host
            // kingdom via the participant_mundane join). Team members are folded in
            // cleanly below from teamMemberRoster. A bracket-less row without a player is
            // a team identity or a registration; registrations come from GetRegistrants.
            $bid = (int)($p['BracketId'] ?? 0);
            if (!empty($teamBracketIds[$bid]) || ($bid <= 0 && (int)($p['MundaneId'] ?? 0) <= 0)) {
                continue;
            }
            $name = $this->personaOrAlias($p);
            if ($name === '' && (int)($p['MundaneId'] ?? 0) <= 0) {
                continue;
            }
            $upsert(
                (int)($p['MundaneId'] ?? 0),
                $name,
                (string)($p['KingdomName'] ?? ''),
                (string)($p['ParkName'] ?? ''),
                (int)($p['WarriorLevel'] ?? 0),
                (int)($p['GriffonLevel'] ?? 0),
                (string)($p['Status'] ?? ''),
                (int)($p['ParticipantNumber'] ?? 0)
            );
        }

        // Expand team-bracket entrants into their individual members. Members have no
        // per-member snapshot (the team row carries the summed snapshot), so on-Date
        // shows 0 for them; Today is computed live like everyone else.
        foreach ($this->teamMemberRoster((int)($t['TournamentId'] ?? 0)) as $mem) {
            $upsert(
                (int)$mem['mundane_id'],
                (string)$mem['persona'],
                (string)$mem['kingdom_name'],
                (string)$mem['park_name'],
                0,
                0,
                (string)$mem['status']
            );
        }

        // Registered-but-unassigned individual registrants (participant.bracket_id IS
        // NULL): people who signed up but were never placed into a bracket. Fold them in
        // so they still appear on the roster; $upsert dedupes them by mundane_id/alias
        // against anyone already present from a bracket.
        $regs = Ork3::$Lib->tournament->GetRegistrants(['TournamentId' => (int)($t['TournamentId'] ?? 0)]);
        foreach (($regs['Detail'] ?? []) as $rg) {
            $name = $this->personaOrAlias($rg);
            if ($name === '' && (int)($rg['MundaneId'] ?? 0) <= 0) {
                continue;
            }
            $upsert(
                (int)($rg['MundaneId'] ?? 0),
                $name,
                (string)($rg['KingdomName'] ?? ''),
                (string)($rg['ParkName'] ?? ''),
                (int)($rg['WarriorLevel'] ?? 0),
                (int)($rg['GriffonLevel'] ?? 0),
                (string)($rg['Status'] ?? ''),
                (int)($rg['ParticipantNumber'] ?? 0)
            );
        }

        // Live "today" ladder levels for everyone with a mundane_id.
        $mids = [];
        foreach ($byKey as $row) {
            if ($row['MundaneId'] > 0) {
                $mids[] = $row['MundaneId'];
            }
        }
        $live = $this->liveLadderLevels($mids);

        // Sort: active(0) < withdrawn(1) < disqualified(2), then by name.
        $rank = ['active' => 0, '' => 0, 'withdrawn' => 1, 'disqualified' => 2];
        $list = array_values($byKey);
        usort($list, function ($a, $b) use ($rank) {
            $ra = $rank[$a['Status']] ?? 3;
            $rb = $rank[$b['Status']] ?? 3;
            if ($ra !== $rb) {
                return $ra - $rb;
            }
            return strcasecmp($a['Name'], $b['Name']);
        });

        $rows = [];
        $rows[] = [['v' => 'Participants', 's' => SimpleXlsx::S_TITLE]];
        $rows[] = [];
        $header = ['Persona', 'Home Kingdom', 'Home Park',
                   'Warriors on Date', 'Warriors Today', 'Griffons on Date', 'Griffons Today', 'Status'];
        $headerRow = count($rows) + 1;
        $rows[] = $this->styleHeader($header);

        foreach ($list as $row) {
            $mid = $row['MundaneId'];
            $wToday = isset($live[$mid]) ? $live[$mid]['warrior'] : 0;
            $gToday = isset($live[$mid]) ? $live[$mid]['griffon'] : 0;
            // Prefer the mundane's HOME kingdom/park (GetParticipants reports the
            // tournament-host kingdom for entrants with no park of their own).
            $home    = $this->homeMap[$mid] ?? null;
            $kingdom = ($home && $home['kingdom'] !== '') ? $home['kingdom'] : (string)$row['KingdomName'];
            $park    = ($home && $home['park'] !== '') ? $home['park'] : (string)$row['ParkName'];
            $rows[] = [
                (string)$row['Name'],
                $kingdom,
                $park,
                $this->fmtLevel($row['WarriorSnap'], true),
                $this->fmtLevel($wToday, true),
                $this->fmtLevel($row['GriffonSnap'], false),
                $this->fmtLevel($gToday, false),
                ucfirst($row['Status'] ?: 'active'),
            ];
        }

        $opts = [
            'colWidths' => [26, 20, 18, 15, 14, 15, 14, 13],
            'freezeRow' => $headerRow,
        ];
        if (count($list) > 0) {
            $opts['autoFilterRef'] = 'A' . $headerRow . ':' . SimpleXlsx::colName(count($header)) . count($rows);
        }
        $xlsx->addSheet('Participants', $rows, $opts);
    }

    /** Display name for a participant/registrant row: its Persona, else its Alias. */
    private function personaOrAlias($p)
    {
        return trim((string)($p['Persona'] ?? '')) !== '' ? (string)$p['Persona'] : (string)($p['Alias'] ?? '');
    }

    /**
     * Individual members of every team in a tournament, with home kingdom/park names
     * and the team's tournament status. One row per (team, member). The Participants
     * sheet dedupes these by mundane_id against individual-bracket entrants.
     * @return array of ['mundane_id','persona','kingdom_name','park_name','status']
     */
    private function teamMemberRoster($tournamentId)
    {
        $tid = (int)$tournamentId;
        $out = [];
        if ($tid <= 0) {
            return $out;
        }
        $r = $this->db->query(
            "SELECT ptm.mundane_id AS mundane_id, m.persona AS persona,
                    k.name AS kingdom_name, pk.name AS park_name, p.status AS status
             FROM " . DB_PREFIX . "participant_teams pt
                JOIN " . DB_PREFIX . "participant_team_members ptm ON ptm.team_id = pt.team_id
                JOIN " . DB_PREFIX . "participant p ON p.participant_id = pt.participant_id
                LEFT JOIN " . DB_PREFIX . "mundane m ON m.mundane_id = ptm.mundane_id
                LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = m.kingdom_id
                LEFT JOIN " . DB_PREFIX . "park pk ON pk.park_id = m.park_id
             WHERE pt.tournament_id = $tid AND pt.bracket_id IS NOT NULL",
            []
        );
        if ($r && $r->size() > 0) {
            while ($r->next()) {
                if ((int)$r->mundane_id <= 0) {
                    continue;
                }
                $out[] = [
                    'mundane_id'   => (int)$r->mundane_id,
                    'persona'      => (string)($r->persona ?? ''),
                    'kingdom_name' => (string)($r->kingdom_name ?? ''),
                    'park_name'    => (string)($r->park_name ?? ''),
                    'status'       => (string)($r->status ?? ''),
                ];
            }
        }
        return $out;
    }

    /**
     * Live ladder levels (0–12 warrior / 0–11 griffon) per mundane_id, computed
     * from current ork_awards. Mirrors Tournament::fetchAwardsForMundanes mapping:
     *   Warrior: 27=Order rank, 12=Warlord(→11), 20=Sword Knight(→12)
     *   Griffin: 33=Order rank, 11=Master Griffin(→11)
     * @return array [mundane_id => ['warrior'=>int, 'griffon'=>int]]
     */
    private function liveLadderLevels(array $mundaneIds)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $mundaneIds), fn ($x) => $x > 0)));
        $out = [];
        if (empty($ids)) {
            return $out;
        }
        $idList = implode(',', $ids);
        $r = $this->db->query(
            "SELECT mundane_id, award_id, IFNULL(MAX(`rank`), 0) AS rnk, COUNT(*) AS cnt
             FROM " . DB_PREFIX . "awards
             WHERE mundane_id IN ($idList)
               AND award_id IN (11, 12, 20, 27, 33)
               AND revoked = 0
             GROUP BY mundane_id, award_id"
        );
        // Accumulate per mundane: warrior rank + warlord/knight flags, griffon rank + master flag.
        $acc = [];
        if ($r && $r->size() > 0) {
            while ($r->next()) {
                $mid = (int)$r->mundane_id;
                $aid = (int)$r->award_id;
                $rnk = (int)$r->rnk;
                $cnt = (int)$r->cnt;
                if (!isset($acc[$mid])) {
                    $acc[$mid] = ['wr' => 0, 'warlord' => false, 'knight' => false, 'gr' => 0, 'master' => false];
                }
                if ($aid === 27) {
                    $acc[$mid]['wr'] = $rnk;
                } elseif ($aid === 12) {
                    $acc[$mid]['warlord'] = $cnt > 0;
                } elseif ($aid === 20) {
                    $acc[$mid]['knight'] = $cnt > 0;
                } elseif ($aid === 33) {
                    $acc[$mid]['gr'] = $rnk;
                } elseif ($aid === 11) {
                    $acc[$mid]['master'] = $cnt > 0;
                }
            }
        }
        foreach ($acc as $mid => $a) {
            $w = $a['knight'] ? 12 : ($a['warlord'] ? 11 : min(10, $a['wr']));
            $g = $a['master'] ? 11 : min(10, $a['gr']);
            $out[$mid] = ['warrior' => $w, 'griffon' => $g];
        }
        return $out;
    }

    /**
     * Render a 0–12 ladder level as a cell. 0–10 are emitted as real NUMBER cells
     * (so Excel doesn't flag "number stored as text"); 11 => "M" (Master/Warlord)
     * and 12 => "K" (Knight of the Sword, warrior ladder only) are text. Griffon
     * never reaches 12.
     */
    private function fmtLevel($level, $isWarrior)
    {
        $level = (int)$level;
        if ($isWarrior && $level >= 12) {
            return 'K';
        }
        if ($level >= 11) {
            return 'M';
        }
        return ['v' => max(0, $level), 't' => 'n'];
    }

    // ---- Per-bracket dispatch (by method) --------------------------------

    private function addBracketSheet($xlsx, $bundle)
    {
        $bk     = $bundle['Bracket'];
        $method = $bundle['Method'];
        $isTeam = $bundle['IsTeam'];

        $rows = [];
        $rows[] = [['v' => $this->bracketLabel($bk), 's' => SimpleXlsx::S_TITLE]];
        $meta   = $this->methodLabel($method) . ' · ' . ($isTeam ? 'Team' : 'Individual');
        if (!empty($bk['Style'])) {
            $meta .= ' · ' . $bk['Style'];
        }
        $rows[] = [['v' => $meta, 's' => SimpleXlsx::S_LABEL]];
        $rows[] = [];

        if (empty($bundle['Standings']) && empty($bundle['Matches'])) {
            $rows[] = [['v' => 'No matches recorded yet.', 's' => SimpleXlsx::S_DEFAULT]];
            $xlsx->addSheet($this->bracketLabel($bk), $rows, ['colWidths' => self::$WIDTHS]);
            return;
        }

        if ($method === 'points') {
            $info = $this->buildPointsRows($rows, $bundle, $isTeam);
        } elseif ($method === 'ironman') {
            $info = $this->buildIronmanRows($rows, $bundle, $isTeam);
        } elseif ($method === 'single' || $method === 'double') {
            $info = $this->buildEliminationRows($rows, $bundle, $isTeam);
        } else { // round-robin, swiss, and any unknown method
            $info = $this->buildStandingsRows($rows, $bundle, $isTeam, $method);
            if ($method === 'round-robin' || $method === 'swiss') {
                $this->buildResultGrids($rows, $bundle);
            }
        }

        $opts = ['colWidths' => self::$WIDTHS];
        if ($info && !empty($info['headerRow'])) {
            $opts['freezeRow'] = $info['headerRow'];
            if (!empty($info['autoFilter'])) {
                $opts['autoFilterRef'] = 'A' . $info['headerRow'] . ':'
                    . SimpleXlsx::colName($info['cols']) . $info['lastRow'];
            }
        }
        $xlsx->addSheet($this->bracketLabel($bk), $rows, $opts);
    }

    /**
     * Generic ranked standings table. Appends to $rows by reference.
     * @return array ['headerRow'=>int, 'lastRow'=>int, 'cols'=>int, 'autoFilter'=>bool]
     */
    private function buildStandingsRows(&$rows, $bundle, $isTeam, $method)
    {
        $includeByes = ($method === 'round-robin' || $method === 'swiss' || $method === '');
        $stats = $includeByes ? ['W', 'L', 'T', 'Byes', 'Points'] : ['W', 'L', 'T', 'Points'];
        // The values that order level fighters, in the order GetStandings applies them.
        // Head-to-head and tiebreaker fights show only when they came into play.
        $tiebreaks = [];
        foreach (['Buchholz' => 'Buchholz', 'SonnebornBerger' => 'Sonneborn-Berger', 'HeadToHead' => 'Head-to-head', 'FoughtWins' => 'Fought Wins', 'TiebreakPoints' => 'Tiebreaker Pts'] as $key => $label) {
            $values = array_filter(array_column($bundle['Standings'], $key), fn ($v) => $v !== null);
            if ($key === 'TiebreakPoints') {
                $values = array_filter($values); // all zero = no tiebreaker fought
            }
            if ($values) {
                $tiebreaks[$key] = $label;
            }
        }
        if ($method === 'swiss') {
            $rows[] = [['v' => 'Level points are split by Buchholz (opponents\' points), Sonneborn-Berger, head-to-head, then fought wins. A bye counts as a win and adds nothing to Buchholz or Sonneborn-Berger.', 's' => SimpleXlsx::S_DEFAULT]];
        }
        if (isset($tiebreaks['TiebreakPoints'])) {
            $rows[] = [['v' => 'Tiebreaker fights are not counted in W, L or Points; they only order fighters still level.', 's' => SimpleXlsx::S_DEFAULT]];
        }
        $statusColumn = $this->hasInactive($bundle);
        $header = $this->competitorHeader($bundle, array_merge($stats, array_values($tiebreaks), $statusColumn ? ['Status'] : []));

        $headerRow = count($rows) + 1;
        $rows[] = $this->styleHeader($header);
        foreach ($bundle['Standings'] as $s) {
            $row = $this->competitorCells($s, $isTeam);
            $row[] = (int)($s['Wins'] ?? 0);
            $row[] = (int)($s['Losses'] ?? 0);
            $row[] = (int)($s['Ties'] ?? 0);
            if ($includeByes) {
                $row[] = (int)($s['Byes'] ?? 0);
            }
            $row[] = (int)($s['Points'] ?? 0);
            foreach (array_keys($tiebreaks) as $key) {
                $row[] = isset($s[$key]) ? ['v' => (float)$s[$key], 't' => 'n'] : '';
            }
            if ($statusColumn) {
                $row[] = $this->statusLabel($s);
            }
            $rows[] = $this->tintRow($row, $this->tintRank($bundle, $s));
        }
        return ['headerRow' => $headerRow, 'lastRow' => count($rows), 'cols' => count($header), 'autoFilter' => true];
    }

    /** Points / Judge's Score: Place, Competitor, [Members], R1..Rn, Total. */
    private function buildPointsRows(&$rows, $bundle, $isTeam)
    {
        $st = $bundle['Standings'];
        $nr = 0;
        foreach ($st as $s) {
            $nr = max($nr, count($s['RoundScores'] ?? []));
        }

        $header = [$bundle['Final'] ? 'Place' : 'Current Place', 'Competitor'];
        if ($isTeam) {
            $header[] = 'Members';
        }
        for ($i = 1; $i <= $nr; $i++) {
            $header[] = 'R' . $i;
        }
        $header[] = 'Total';
        $statusColumn = $this->hasInactive($bundle);
        if ($statusColumn) {
            $header[] = 'Status';
        }

        $headerRow = count($rows) + 1;
        $rows[] = $this->styleHeader($header);
        foreach ($st as $s) {
            $row = [$this->rankCell($s), (string)($s['Alias'] ?? '')];
            if ($isTeam) {
                $row[] = $this->teamMembers($s);
            }
            $scores = $s['RoundScores'] ?? [];
            for ($i = 0; $i < $nr; $i++) {
                $v = $scores[$i] ?? null;
                $row[] = ($v === null || $v === '') ? '' : ['v' => (float)$v, 's' => SimpleXlsx::S_NUM2, 't' => 'n'];
            }
            $row[] = ['v' => (float)($s['Total'] ?? 0), 's' => SimpleXlsx::S_NUM2, 't' => 'n'];
            if ($statusColumn) {
                $row[] = $this->statusLabel($s);
            }
            $rows[] = $this->tintRow($row, $this->tintRank($bundle, $s));
        }
        return ['headerRow' => $headerRow, 'lastRow' => count($rows), 'cols' => count($header), 'autoFilter' => true];
    }

    /** Ironman: Rank, Competitor, Park, [Members], Wins, Max Streak, Current Streak, Points. */
    private function buildIronmanRows(&$rows, $bundle, $isTeam)
    {
        $statusColumn = $this->hasInactive($bundle);
        $header = $this->competitorHeader($bundle, array_merge(['Wins', 'Max Streak', 'Current Streak', 'Points'], $statusColumn ? ['Status'] : []));

        $headerRow = count($rows) + 1;
        $rows[] = $this->styleHeader($header);
        foreach ($bundle['Standings'] as $s) {
            $row = $this->competitorCells($s, $isTeam);
            $row[] = (int)($s['Wins'] ?? 0);
            $row[] = (int)($s['MaxStreak'] ?? ($s['ImMaxStreak'] ?? 0));
            $row[] = (int)($s['CurrentStreak'] ?? ($s['ImCurStreak'] ?? 0));
            $row[] = (int)($s['Points'] ?? 0);
            if ($statusColumn) {
                $row[] = $this->statusLabel($s);
            }
            $rows[] = $this->tintRow($row, $this->tintRank($bundle, $s));
        }
        return ['headerRow' => $headerRow, 'lastRow' => count($rows), 'cols' => count($header), 'autoFilter' => true];
    }

    /** Single/Double elimination: podium block, final standings, then bracket results. */
    private function buildEliminationRows(&$rows, $bundle, $isTeam)
    {
        $pods = $bundle['Final'] ? $this->podium($bundle['Placements']) : [];
        if ($pods) {
            $rows[] = [['v' => 'Podium', 's' => SimpleXlsx::S_LABEL]];
            $labels = [1 => '1st', 2 => '2nd', 3 => '3rd'];
            foreach ($labels as $p => $label) {
                if (isset($pods[$p])) {
                    $fill = $this->podiumFill($p);
                    $rows[] = [['v' => $label, 's' => $fill], ['v' => $pods[$p], 's' => $fill]];
                }
            }
            $rows[] = [];
        }

        // Ranked by GetStandings, the same rule as the Podium block above.
        $rows[] = [['v' => 'Match Record', 's' => SimpleXlsx::S_LABEL]];
        $statusColumn = $this->hasInactive($bundle);
        $header = $this->competitorHeader($bundle, array_merge(['W', 'L', 'Byes', 'Points'], $statusColumn ? ['Status'] : []));
        $headerRow = count($rows) + 1;
        $rows[] = $this->styleHeader($header);
        foreach ($bundle['Standings'] as $s) {
            $row = $this->competitorCells($s, $isTeam);
            $row[] = (int)($s['Wins'] ?? 0);
            $row[] = (int)($s['Losses'] ?? 0);
            $row[] = (int)($s['Byes'] ?? 0);
            $row[] = (int)($s['Points'] ?? 0);
            if ($statusColumn) {
                $row[] = $this->statusLabel($s);
            }
            $rows[] = $this->tintRow($row, $this->tintRank($bundle, $s));
        }

        $rows[] = [];
        $rows[] = [['v' => 'Bracket Results', 's' => SimpleXlsx::S_LABEL]];
        $rows[] = $this->styleHeader(['Round', 'Side', 'Competitor 1', 'Competitor 2', 'Winner']);
        foreach ($bundle['Matches'] as $m) {
            $played = (string)($m['Result'] ?? '') !== '';
            $empty1 = (int)($m['Participant1Id'] ?? 0) <= 0;
            $empty2 = (int)($m['Participant2Id'] ?? 0) <= 0;
            // A finished bracket's never-filled match (an unneeded slot) is left out.
            if ($bundle['Final'] && !$played && $empty1 && $empty2) {
                continue;
            }
            // An empty slot nobody will fill is a bye; one still waiting on its feeder is TBD.
            $decided = $played || $bundle['Final'] || !empty($m['Voided']);
            $p1 = $this->slotLabel($m, 1, $decided);
            $p2 = $this->slotLabel($m, 2, $decided);
            $rows[] = [
                (string)($m['Round'] ?? ''),
                $this->sideLabel((string)($m['BracketSide'] ?? '')),
                $p1,
                $p2,
                !empty($m['Voided']) ? 'Void' : $this->winnerLabel($m, $p1, $p2),
            ];
        }
        // autoFilter is omitted: this sheet has multiple tables (standings + results)
        // so a single filter range would wrongly span both. Freeze the standings header only.
        return ['headerRow' => $headerRow, 'lastRow' => count($rows), 'cols' => count($header), 'autoFilter' => false];
    }

    /**
     * Cross-tables, competitors on both axes, cell = W/L/T. Round robin gets the regular
     * results; round robin and Swiss show tiebreaker fights in their own grid so they never
     * overwrite a regular result. Annulled (voided) matches read "Void".
     */
    private function buildResultGrids(&$rows, $bundle)
    {
        if (count($bundle['Standings']) < 2) {
            return;
        }

        $labels = [];
        foreach ($bundle['Standings'] as $s) {
            $pid = (int)($s['ParticipantId'] ?? 0);
            if ($pid > 0) {
                $labels[$pid] = (string)($s['Alias'] ?? '');
            }
        }

        $regular = [];
        $tiebreak = [];
        foreach ($bundle['Matches'] as $m) {
            if (($m['BracketSide'] ?? '') === 'tiebreaker') {
                $tiebreak[] = $m;
            } else {
                $regular[] = $m;
            }
        }

        if ($bundle['Method'] !== 'swiss') {
            $rows[] = [];
            $this->appendGrid($rows, 'Results Grid', $labels, $regular);
        }
        if ($tiebreak) {
            $inIt = [];
            foreach ($tiebreak as $m) {
                $inIt[(int)($m['Participant1Id'] ?? 0)] = true;
                $inIt[(int)($m['Participant2Id'] ?? 0)] = true;
            }
            $rows[] = [];
            $this->appendGrid($rows, 'Tiebreaker Grid', array_intersect_key($labels, $inIt), $tiebreak);
        }
    }

    /** One titled cross-table over $labels (participant_id => name) for $matches. */
    private function appendGrid(&$rows, $title, array $labels, array $matches)
    {
        $results = [];
        $voided = [];
        foreach ($matches as $m) {
            $p1 = (int)($m['Participant1Id'] ?? 0);
            $p2 = (int)($m['Participant2Id'] ?? 0);
            $res = (string)($m['Result'] ?? '');
            if (!$p1 || !$p2) {
                continue;
            }
            if (!empty($m['Voided'])) {
                $voided["$p1:$p2"] = $voided["$p2:$p1"] = true;
                continue;
            }
            // Shared canonical resolver handles short + legacy long-form result enums.
            $w = TournamentReport::ResolveWinnerId($p1, $p2, $res);
            if ($w === $p1) {
                $results["$p1:$p2"][] = 'W';
                $results["$p2:$p1"][] = 'L';
            } elseif ($w === $p2) {
                $results["$p1:$p2"][] = 'L';
                $results["$p2:$p1"][] = 'W';
            } elseif ($res === 'tie') {
                $results["$p1:$p2"][] = 'T';
                $results["$p2:$p1"][] = 'T';
            }
        }

        $rows[] = [['v' => $title, 's' => SimpleXlsx::S_LABEL]];
        $head = [['v' => '', 's' => SimpleXlsx::S_HEADER]];
        foreach ($labels as $name) {
            $head[] = ['v' => $name, 's' => SimpleXlsx::S_HEADER];
        }
        $rows[] = $head;
        foreach ($labels as $r => $name) {
            $row = [['v' => $name, 's' => SimpleXlsx::S_HEADER]];
            foreach (array_keys($labels) as $c) {
                if ($r === $c) {
                    $row[] = ['v' => '—', 's' => SimpleXlsx::S_DEFAULT];
                } elseif (isset($results["$r:$c"])) {
                    $row[] = implode(' / ', $results["$r:$c"]);
                } else {
                    $row[] = isset($voided["$r:$c"]) ? 'Void' : '';
                }
            }
            $rows[] = $row;
        }
    }

    private function sideLabel($side)
    {
        switch ($side) {
            case 'winners':        return 'Winners';
            case 'losers':         return 'Losers';
            case 'grand-final':    return 'Grand Final';
            case 'tiebreaker-3rd': return '3rd Place';
            default:               return $side !== '' ? ucfirst($side) : '';
        }
    }

    /** Name in slot 1 or 2 of a match row: alias, else #id, else BYE / TBD. */
    private function slotLabel($m, $slot, $decided)
    {
        $alias = (string)($m['Participant' . $slot . 'Alias'] ?? '');
        if ($alias !== '') {
            return $alias;
        }
        $id = (int)($m['Participant' . $slot . 'Id'] ?? 0);
        if ($id > 0) {
            return '#' . $id;
        }
        return ($decided || ($m['Slot' . $slot . 'State'] ?? '') === 'bye') ? 'BYE' : 'TBD';
    }

    private function winnerLabel($m, $name1, $name2)
    {
        $res = (string)($m['Result'] ?? '');
        if ($res === 'tie') {
            return 'Tie';
        }
        // Shared canonical resolver (covers short + legacy long-form result enums), then
        // map the winning participant_id back to its name.
        $p1 = (int)($m['Participant1Id'] ?? 0);
        $p2 = (int)($m['Participant2Id'] ?? 0);
        $w  = TournamentReport::ResolveWinnerId($p1, $p2, $res);
        if ($w === $p1 && $p1 > 0) {
            return $name1;
        }
        if ($w === $p2 && $p2 > 0) {
            return $name2;
        }
        return '';
    }

    // ---- shared helpers --------------------------------------------------

    /** Header labels for a ranked table: Rank, Competitor, Park, [Members], then $statLabels. */
    private function competitorHeader($bundle, array $statLabels)
    {
        $header = [$bundle['Final'] ? 'Rank' : 'Current Rank', 'Competitor', 'Park'];
        if ($bundle['IsTeam']) {
            $header[] = 'Members';
        }
        return array_merge($header, $statLabels);
    }

    /** Leading cells of a ranked-table row, matching competitorHeader(): rank, alias, park, [members]. */
    private function competitorCells($s, $isTeam)
    {
        $row = [$this->rankCell($s), (string)($s['Alias'] ?? ''), (string)($s['ParkName'] ?? '')];
        if ($isTeam) {
            $row[] = $this->teamMembers($s);
        }
        return $row;
    }

    /** Matches of one bracket as the app counts them (GetMatches Counts: no byes, every ironman fight). */
    private function matchCount(array $bundle): int
    {
        return (int)array_sum(array_map(fn ($m) => (int)($m['Counts'] ?? 1), $bundle['Matches'] ?? []));
    }

    private function styleHeader(array $labels)
    {
        $out = [];
        foreach ($labels as $l) {
            $out[] = ['v' => $l, 's' => SimpleXlsx::S_HEADER];
        }
        return $out;
    }

    /** Tint the rank + competitor cells of a row for podium ranks 1-3. */
    private function tintRow(array $row, $rank)
    {
        $fill = $this->podiumFill($rank);
        if ($fill === null) {
            return $row;
        }
        foreach ([0, 1] as $i) {
            if (!array_key_exists($i, $row)) {
                continue;
            }
            $c = $row[$i];
            if (is_array($c)) {
                $c['s'] = $fill;
            } else {
                $c = ['v' => $c, 's' => $fill, 't' => (is_int($c) || is_float($c)) ? 'n' : 's'];
            }
            $row[$i] = $c;
        }
        return $row;
    }

    private function podiumFill($rank)
    {
        if ($rank === 1) {
            return SimpleXlsx::S_GOLD;
        }
        if ($rank === 2) {
            return SimpleXlsx::S_SILVER;
        }
        if ($rank === 3) {
            return SimpleXlsx::S_BRONZE;
        }
        return null;
    }

    /** The standings rank, or "-" for an unplaced (disqualified, annulled) entrant. */
    private function rankCell($s)
    {
        return TournamentReport::IsPlaced($s) ? (int)($s['Rank'] ?? 0) : '-';
    }

    /** Rank to tint a row by; only a finished bracket has medals. */
    private function tintRank($bundle, $s)
    {
        return ($bundle['Final'] && TournamentReport::IsPlaced($s)) ? (int)($s['Rank'] ?? 0) : 0;
    }

    private function hasInactive($bundle)
    {
        foreach ($bundle['Standings'] as $s) {
            if ($this->statusLabel($s) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * '' for a placed active entrant, else Withdrawn / Withdrawn (annulled) / Disqualified,
     * or why an active one holds no place (never scored, never drawn).
     */
    private function statusLabel($s)
    {
        $status = (string)($s['Status'] ?? '');
        if ($status === '' || $status === 'active') {
            if (TournamentReport::IsPlaced($s)) {
                return '';
            }
            return (($s['Scored'] ?? null) === false) ? 'No score' : 'Not in draw';
        }
        $annulled = $status === 'withdrawn' && ($s['WithdrawMode'] ?? '') === 'annul';
        return ucfirst($status) . ($annulled ? ' (annulled)' : '');
    }

    /** place => every name sharing it, for places 1..3. */
    private function podium($placements)
    {
        $names = [];
        foreach ($placements as $p) {
            $place = (int)($p['Place'] ?? 0);
            if ($place >= 1 && $place <= 3) {
                $names[$place][] = (string)($p['Alias'] ?? '');
            }
        }
        return array_map(fn ($n) => implode(', ', $n), $names);
    }

    /** The Summary sheet's Champion / 2nd / 3rd cells, plus 'Final'. */
    private function summaryPodium($bundle)
    {
        if (!$bundle['Final']) {
            $note = (($bundle['Bracket']['Status'] ?? '') === 'active') ? 'In progress' : 'Not started';
            return ['Final' => false, 1 => $note, 2 => $note, 3 => $note];
        }
        $pods = $this->podium($bundle['Placements']);
        return ['Final' => true] + ($pods ?: [1 => 'No contest']);
    }

    /**
     * Comma-separated team roster, each member as "Persona (KCG:RSS)" where the
     * parenthetical is the member's home kingdom:park abbreviation (omitted when
     * unknown). Roster members expose Persona + MundaneId (see Tournament::teamRoster).
     */
    private function teamMembers($s)
    {
        $m = $s['Members'] ?? [];
        if (!is_array($m) || !$m) {
            return '';
        }
        $names = [];
        foreach ($m as $mem) {
            if (is_array($mem)) {
                $persona = trim((string)($mem['Persona'] ?? ''));
                if ($persona === '') {
                    continue;
                }
                $abbr = $this->abbrFor((int)($mem['MundaneId'] ?? 0));
                $names[] = ($abbr !== '') ? ($persona . ' (' . $abbr . ')') : $persona;
            } else {
                $names[] = (string)$mem;
            }
        }
        return implode(', ', array_filter($names));
    }

    /**
     * Batched mundane_id => home info: kingdom name, park name, and the
     * "KINGABBR:PARKABBR" abbreviation (either side omitted when blank; abbr is ''
     * when neither is known). One query for every mundane referenced in the workbook.
     */
    private function mundaneHomeMap(array $mundaneIds)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $mundaneIds), fn ($x) => $x > 0)));
        $out = [];
        if (empty($ids)) {
            return $out;
        }
        $idList = implode(',', $ids);
        $r = $this->db->query(
            "SELECT m.mundane_id AS mundane_id,
                    k.name AS kname, p.name AS pname,
                    k.abbreviation AS kabbr, p.abbreviation AS pabbr
             FROM " . DB_PREFIX . "mundane m
                LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = m.kingdom_id
                LEFT JOIN " . DB_PREFIX . "park p ON p.park_id = m.park_id
             WHERE m.mundane_id IN ($idList)"
        );
        if ($r && $r->size() > 0) {
            while ($r->next()) {
                // "KINGABBR:PARKABBR", dropping whichever side is blank.
                $parts = array_filter(
                    [trim((string)($r->kabbr ?? '')), trim((string)($r->pabbr ?? ''))],
                    fn ($part) => $part !== ''
                );
                $out[(int)$r->mundane_id] = [
                    'kingdom' => trim((string)($r->kname ?? '')),
                    'park'    => trim((string)($r->pname ?? '')),
                    'abbr'    => implode(':', $parts),
                ];
            }
        }
        return $out;
    }

    /** "KINGDOM:PARK" abbreviation for a mundane, or '' if unknown. */
    private function abbrFor($mundaneId)
    {
        return $this->homeMap[(int)$mundaneId]['abbr'] ?? '';
    }

    /** "#2 Single Sword (morning)": the page's bracket number, style and note. */
    private function bracketLabel($bk)
    {
        $base = trim((string)($bk['Name'] ?? '')) ?: trim((string)($bk['Style'] ?? ''));
        $note = trim((string)($bk['StyleNote'] ?? ''));
        return '#' . (int)($bk['Number'] ?? 0) . ' ' . ($base !== '' ? $base : 'Bracket') . ($note !== '' ? " ($note)" : '');
    }

    private function methodLabel($m)
    {
        if (isset(self::$METHOD_LABELS[$m])) {
            return self::$METHOD_LABELS[$m];
        }
        return $m !== '' ? ucfirst($m) : '—';
    }

    /**
     * Fresh tournament header straight from the row (bypasses the cached
     * Report::TournamentReport). Returns the keys the summary/participants sheets read:
     * TournamentId, Name, DateTime, KingdomName, ParkName, EventName — or null if gone.
     */
    private function freshTournamentHeader($tid)
    {
        $tid = (int)$tid;
        if ($tid <= 0) {
            return null;
        }
        $r = $this->db->query(
            "SELECT t.tournament_id, t.name, t.date_time, t.kingdom_id, t.park_id, t.event_id,
                    k.name AS kingdom_name, pk.name AS park_name, e.name AS event_name
             FROM " . DB_PREFIX . "tournament t
                LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = t.kingdom_id
                LEFT JOIN " . DB_PREFIX . "park pk ON pk.park_id = t.park_id
                LEFT JOIN " . DB_PREFIX . "event e ON e.event_id = t.event_id
             WHERE t.tournament_id = $tid LIMIT 1"
        );
        if ($r === false || $r->size() === 0) {
            return null;
        }
        $r->next();
        return [
            'TournamentId' => (int)$r->tournament_id,
            'Name'         => (string)($r->name ?? ''),
            'DateTime'     => (string)($r->date_time ?? ''),
            'KingdomName'  => (string)($r->kingdom_name ?? ''),
            'ParkName'     => (string)($r->park_name ?? ''),
            'EventName'    => (string)($r->event_name ?? ''),
        ];
    }

    private function fmtDate($raw)
    {
        $raw = (string)$raw;
        if ($raw === '' || strpos($raw, '0000-00-00') === 0) {
            return '';
        }
        $ts = strtotime($raw);
        return $ts ? date('F j, Y', $ts) : $raw;
    }

    private function fileName($t)
    {
        $base = (string)($t['Name'] ?? 'tournament');
        $safe = preg_replace('/[^a-z0-9]/i', '-', $base);
        $safe = trim(preg_replace('/-+/', '-', $safe), '-');
        if ($safe === '') {
            $safe = 'tournament';
        }
        return $safe . '-results.xlsx';
    }
}
