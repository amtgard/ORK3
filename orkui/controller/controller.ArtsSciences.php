<?php

class Controller_ArtsSciences extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Kingdom');
        $this->load_model('Award');
    }

    // Make this the kingdom the session is in, as Controller_Kingdom does. Returns its name.
    private function enter_kingdom($kingdom_id)
    {
        if (($this->session->kingdom_id ?? null) != $kingdom_id) {
            unset($this->session->kingdom_name);
            unset($this->session->park_id);
            unset($this->session->park_name);
        }
        $this->session->kingdom_id = $kingdom_id;
        if (!isset($this->session->kingdom_name)) {
            $this->session->kingdom_name = $this->Kingdom->get_kingdom_name($kingdom_id);
        }
        return $this->session->kingdom_name;
    }

    // The competition and its results for a download only officers may have, or the end of the request.
    private function officer_results($competition_id)
    {
        $competition_id = (int) preg_replace('/[^0-9]/', '', (string)$competition_id);
        if (!$competition_id) {
            http_response_code(404);
            exit;
        }
        $ask  = ['CompetitionId' => $competition_id, 'Token' => $this->session->token];
        $comp = $this->ArtsSciences->get_competition($ask);
        if (!isset($comp['Status']) || $comp['Status'] != 0) {
            http_response_code(404);
            exit;
        }
        if (!$this->ArtsSciences->can_manage_kingdom($this->session->token, (int)$comp['Detail']['KingdomId'])) {
            http_response_code(403);
            echo 'Forbidden';
            exit;
        }
        $results = $this->ArtsSciences->compute_results($ask);
        if (!isset($results['Status']) || $results['Status'] != 0) {
            http_response_code(500);
            exit;
        }
        return [$comp['Detail'], $results['Detail']];
    }

    public function index($kingdom_id = null)
    {
        $kingdom_id = (int) preg_replace('/[^0-9]/', '', (string)$kingdom_id);
        $this->require_login('ArtsSciences/index/' . $kingdom_id);
        if (!$kingdom_id) {
            header('Location: ' . UIR);
            exit;
        }

        $kn = $this->enter_kingdom($kingdom_id);

        $this->template = '../revised-frontend/ArtsSciences_index.tpl';
        $this->data['page_title']     = 'A&S Competitions — ' . $kn;
        $this->data['kingdom_id']     = $kingdom_id;
        $this->data['kingdom_name']   = $kn;
        $this->data['menu']['kingdom'] = ['url' => UIR . 'Kingdom/profile/' . $kingdom_id, 'display' => $kn];
        $this->data['menu']['as']     = ['url' => UIR . 'ArtsSciences/index/' . $kingdom_id, 'display' => 'Arts &amp; Sciences'];

        $this->data['can_manage'] = $this->ArtsSciences->can_manage_kingdom($this->session->token, $kingdom_id);

        $this->data['AsCsrf'] = $this->_csrfToken();

        $resp = $this->ArtsSciences->list_competitions(['KingdomId' => $kingdom_id, 'Token' => $this->session->token]);
        $this->data['competitions'] = (isset($resp['Status']) && $resp['Status'] == 0) ? ($resp['Detail'] ?? []) : [];
    }

    public function competition($competition_id = null)
    {
        $competition_id = (int) preg_replace('/[^0-9]/', '', (string)$competition_id);
        $this->require_login('ArtsComp/' . $competition_id);
        if (!$competition_id) {
            header('Location: ' . UIR);
            exit;
        }

        $comp = $this->ArtsSciences->get_competition(['CompetitionId' => $competition_id, 'Token' => $this->session->token]);
        if (!isset($comp['Status']) || $comp['Status'] != 0) {
            header('Location: ' . UIR);
            exit;
        }
        $competition = $comp['Detail'];
        $kingdom_id = (int)$competition['KingdomId'];

        $kn = $this->enter_kingdom($kingdom_id);

        $this->template = '../revised-frontend/ArtsSciences_competition.tpl';
        // The layout prints page_title as it is.
        $this->data['page_title']    = htmlspecialchars($competition['Name'], ENT_QUOTES);
        $this->data['kingdom_id']    = $kingdom_id;
        $this->data['kingdom_name']  = $kn;
        $this->data['menu']['kingdom']     = ['url' => UIR . 'Kingdom/profile/' . $kingdom_id, 'display' => $kn];
        $this->data['menu']['as']          = ['url' => UIR . 'ArtsSciences/index/' . $kingdom_id, 'display' => 'Arts &amp; Sciences'];
        $this->data['menu']['competition'] = ['url' => UIR . 'ArtsComp/' . $competition_id, 'display' => htmlspecialchars($competition['Name'], ENT_QUOTES)];

        $isAdmin = $this->ArtsSciences->can_manage_kingdom($this->session->token, $kingdom_id);

        // Asked of the library, because the list of judges hides who they are when judging is anonymous.
        $selfJudgeId = (int)$this->ArtsSciences->self_judge_id($this->session->token, $competition_id);
        $isJudge     = $selfJudgeId > 0;

        // The library decides who may see them; anyone else gets the "not yet published" state.
        $results = $this->ArtsSciences->compute_results(['Token' => $this->session->token, 'CompetitionId' => $competition_id]);
        $bundle  = (isset($results['Status']) && $results['Status'] == 0) ? ($results['Detail'] ?? null) : null;

        $this->data['competition']       = $competition;
        $this->data['can_manage']        = $isAdmin;
        $this->data['is_judge']          = $isJudge;
        $this->data['self_judge_id']     = $isJudge ? $selfJudgeId : null;
        $this->data['results_bundle']    = $bundle;

        $mine = $this->ArtsSciences->get_my_competition_entries(['Token' => $this->session->token, 'CompetitionId' => $competition_id]);
        $this->data['my_entries'] = (isset($mine['Status']) && $mine['Status'] == 0) ? $mine['Detail'] : null;

        $this->data['AsCsrf'] = $this->_csrfToken();

        // Award option HTML for the in-judging recommendation form (only fetched when
        // the current user can use it — judges or admins). Cached server-side per kingdom.
        $this->data['rec_award_options_html'] = ($isJudge || $isAdmin)
            ? (string)$this->Award->fetch_award_option_list($kingdom_id, 'Awards')
            : '';
    }

    public function csv($competition_id = null)
    {
        [$competition, $bundle] = $this->officer_results($competition_id);
        $competition_id  = (int)$competition['CompetitionId'];
        $includeFeedback = !empty($this->request->IncludeFeedback);

        $criteria = $bundle['Criteria'];
        $entries  = $bundle['Entries'];
        $closed   = strtolower((string)$competition['Status']) === 'closed';

        // A cell starting with one of these would run as a formula in a spreadsheet.
        $csvSafe = function ($v) {
            $s = (string)$v;
            if ($s !== '' && preg_match('/^[=+\-@\t\r\n]/', $s)) {
                $s = "'" . $s;
            }
            return $s;
        };

        $filename = 'as-results-' . $competition_id . '-' . date('Ymd-His') . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');

        $header = ['Entry #', 'Title', 'Participant', 'Division', 'Field/Category', 'Final Score', 'Judges Finished', 'Judges Counted'];
        foreach ($criteria as $c) {
            $header[] = $csvSafe($c['Name']);
        }
        fputcsv($out, $header);

        foreach ($entries as $e) {
            $row = [
                $csvSafe($e['EntryNumber'] ?? ''),
                $csvSafe($e['Title']),
                $csvSafe($e['Persona']),
                $csvSafe($e['DivisionName'] ?? ''),
                $csvSafe($e['TaxonomyName']),
                $e['Aggregate'] !== null ? round((float)$e['Aggregate'], 3) : '',
                $e['JudgeCount'],
                $e['EffectiveCount'],
            ];
            $critAvgs = $e['CriterionAverages'] ?? [];
            foreach ($criteria as $c) {
                $cid = $c['CriterionId'];
                $row[] = (isset($critAvgs[$cid]) && $critAvgs[$cid] !== null) ? round((float)$critAvgs[$cid], 3) : '';
            }
            fputcsv($out, $row);
        }

        if ($includeFeedback) {
            // From the same results as the table above, so the two agree after a late correction.
            $scoresResp = $this->ArtsSciences->get_result_scores(['Token' => $this->session->token, 'CompetitionId' => $competition_id]);
            $rawScores  = (isset($scoresResp['Status']) && $scoresResp['Status'] == 0) ? ($scoresResp['Detail'] ?? []) : [];
            $judgesResp = $this->ArtsSciences->get_judges(['Token' => $this->session->token, 'CompetitionId' => $competition_id]);
            $judges     = (isset($judgesResp['Status']) && $judgesResp['Status'] == 0) ? ($judgesResp['Detail'] ?? []) : [];

            $judgeById = [];
            foreach ($judges as $j) {
                $judgeById[$j['JudgeId']] = $j;
            }
            $scoresByEntry = [];
            foreach ($rawScores as $s) {
                $scoresByEntry[$s['EntryId']][] = $s;
            }

            fputcsv($out, []);
            fputcsv($out, ['--- Judge Feedback ---']);
            fputcsv($out, ['Entry #', 'Title', 'Participant', 'Judge', 'Criterion', 'Score', 'Feedback']);
            foreach ($entries as $e) {
                foreach ($scoresByEntry[$e['EntryId']] ?? [] as $s) {
                    $j = $judgeById[$s['JudgeId']] ?? null;
                    fputcsv($out, [
                        $csvSafe($e['EntryNumber'] ?? ''),
                        $csvSafe($e['Title']),
                        $csvSafe($e['Persona']),
                        $csvSafe($j['Persona'] ?? ('Judge #' . $s['JudgeId'])),
                        $csvSafe($s['CriterionName'] !== '' ? $s['CriterionName'] : 'Criterion #' . $s['CriterionId']),
                        $s['Score'],
                        $csvSafe($s['Feedback'] ?? ''),
                    ]);
                }
            }
        }

        $awardResults = $bundle['Awards'] ?? [];
        if ($awardResults) {
            $entryNumberById = [];
            foreach ($entries as $e) {
                $entryNumberById[$e['EntryId']] = $csvSafe($e['EntryNumber'] ?? '');
            }
            fputcsv($out, []);
            fputcsv($out, ['--- Award Winners ---']);
            fputcsv($out, ['Award', 'Place', 'Entry #', 'Title', 'Participant', 'Score', 'Status', 'Warnings', 'Officer Note']);
            foreach ($awardResults as $ar) {
                $a       = $ar['Award'];
                $winners = $ar['Winners'] ?? [];
                $decision = $ar['Decision'] ?? [];
                $note     = $csvSafe($decision['Note'] ?? '');
                // Results closed before winners were confirmed one by one have no decision to report.
                $state    = !$decision ? '' : (($decision['Status'] ?? '') === 'confirmed' ? 'Confirmed' : 'Suggested, not confirmed');
                $warnText = '';
                foreach ($ar['Warnings'] ?? [] as $wn) {
                    if ($state === 'Confirmed' && ($wn['kind'] ?? '') === 'unresolved_tie') {
                        continue; // an officer has settled it
                    }
                    $warnText .= ($warnText === '' ? '' : ' ') . (string)($wn['message'] ?? '');
                }
                if (!$winners) {
                    fputcsv($out, [
                        $csvSafe($a['Name']),
                        '',
                        '',
                        $closed || $state === 'Confirmed' ? 'No winner.' : 'No qualifying winner yet.',
                        '',
                        '',
                        $state,
                        $csvSafe($warnText),
                        $note,
                    ]);
                    continue;
                }
                foreach ($winners as $wi => $win) {
                    $agg = ($win['Aggregate'] === null) ? '' : round((float)$win['Aggregate'], 3);
                    fputcsv($out, [
                        $csvSafe($a['Name']),
                        $win['Place'] ?? $wi + 1,
                        ($win['EntryId'] !== null) ? ($entryNumberById[$win['EntryId']] ?? '') : '',
                        $csvSafe($win['Title'] ?? ''),
                        $csvSafe($win['Persona'] ?? ''),
                        $agg,
                        $state,
                        // Warnings are per-award; emit on the first winner row only to avoid repeats.
                        $wi === 0 ? $csvSafe($warnText) : '',
                        $wi === 0 ? $note : '',
                    ]);
                }
            }
        }

        fclose($out);
        exit;
    }

    // A blank score sheet for every entry, to print and judge with on paper. Officers get the entries
    // with names, so an anonymous competition leaves them off here.
    public function sheet($competition_id = null)
    {
        [$competition, $bundle] = $this->officer_results($competition_id);
        $criteria = $bundle['Criteria'] ?? [];
        $entries  = $bundle['Entries'] ?? [];
        $anon     = !empty($competition['AnonymousJudging']);

        $trim = function ($n) {
            return rtrim(rtrim(number_format((float)$n, 2), '0'), '.');
        };
        $min   = $trim($competition['ScoringMin'] ?? 0);
        $max   = $trim($competition['ScoringMax'] ?? 5);
        $inc   = $trim($competition['ScoringIncrement'] ?? 0.5);
        $scale = $min . '&ndash;' . $max . ' (step ' . $inc . ')';
        $h     = function ($s) {
            return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        };

        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html><head><meta charset="utf-8">';
        echo '<title>Judge Score Sheet &mdash; ' . $h($competition['Name']) . '</title><style>';
        echo 'body{font:13px/1.4 Georgia,serif;color:#111;margin:24px;}';
        echo 'h1{font-size:18px;margin:0 0 2px;} .sub{color:#555;font-size:12px;margin-bottom:10px;}';
        echo '.jline{margin:6px 0 16px;font-size:12px;} .jline span{display:inline-block;border-bottom:1px solid #999;min-width:220px;}';
        echo '.entry{border:1px solid #bbb;border-radius:6px;padding:12px 14px;margin:0 0 14px;page-break-inside:avoid;}';
        echo '.entry h2{font-size:15px;margin:0 0 2px;} .meta{color:#555;font-size:12px;margin-bottom:8px;}';
        echo 'table{width:100%;border-collapse:collapse;} th,td{border:1px solid #ccc;padding:6px 8px;text-align:left;vertical-align:top;font-size:12px;}';
        echo 'th{background:#f2f2f2;font-size:11px;text-transform:uppercase;letter-spacing:.03em;}';
        echo '.scorebox{width:70px;text-align:center;color:#999;} .cmt{color:#bbb;}';
        echo '.tot{margin-top:6px;font-size:12px;color:#333;}';
        echo '@media print{body{margin:0;} .noprint{display:none;} .entry{border-color:#999;}}';
        echo '</style></head><body>';
        echo '<div class="noprint" style="font:12px sans-serif;margin-bottom:12px;color:#555">';
        echo 'Use your browser\'s Print (Ctrl/Cmd+P) to print or save as PDF.</div>';
        echo '<h1>' . $h($competition['Name']) . ' &mdash; Judge Score Sheet</h1>';
        echo '<div class="sub">Scale ' . $scale . ($anon ? ' &middot; <strong>Blind judging</strong> (entrant identity withheld)' : '') . '</div>';
        echo '<div class="jline">Judge: <span>&nbsp;</span> &nbsp; Field(s): <span>&nbsp;</span></div>';

        if (empty($entries)) {
            echo '<p>No active entries to judge yet.</p>';
        }
        foreach ($entries as $e) {
            $num   = $e['EntryNumber'] ?? '';
            $title = $e['Title'] ?? 'Untitled Entry';
            $cat   = $e['TaxonomyName'] ?? '';
            $who   = $anon ? 'Anonymous (blind)' : ($e['Persona'] ?? '&mdash;');
            echo '<div class="entry">';
            echo '<h2>' . ($num !== '' ? '#' . $h($num) . ' &mdash; ' : '') . $h($title) . '</h2>';
            echo '<div class="meta">' . ($cat !== '' ? $h($cat) . ' &middot; ' : '') . 'Artisan: ' . $h($who) . '</div>';
            echo '<table><thead><tr><th style="width:230px">Criterion</th><th style="width:56px">Weight</th><th style="width:104px">Scale</th><th style="width:60px">Score</th><th>Comments</th></tr></thead><tbody>';
            foreach ($criteria as $c) {
                echo '<tr><td>' . $h($c['Name']);
                if (!empty($c['Description'])) {
                    echo '<br><span style="color:#777;font-size:11px">' . $h($c['Description']) . '</span>';
                }
                echo '</td><td>' . $trim($c['Weight'] ?? 1) . '&times;</td><td>' . $scale . '</td>';
                echo '<td class="scorebox">____</td><td class="cmt">&nbsp;</td></tr>';
            }
            echo '</tbody></table>';
            echo '<div class="tot">Overall / weighted total: __________ &nbsp;&nbsp; Notes to entrant: ______________________________</div>';
            echo '</div>';
        }
        echo '</body></html>';
        exit;
    }
}
