<?php

class Controller_PlayerAjax extends Controller
{
    // Generic username-availability probe. Used by the SelfReg form, the
    // Park/Kingdom "Create Player" modals, and profile edit so we can warn the
    // user up-front instead of silently mangling their chosen name with a
    // -xxxxx suffix at SelfRegister/CreatePlayer time. Requires a logged-in
    // session — the SelfReg public path has its own token-gated equivalent
    // in Controller_SelfReg::check_username().
    public function check_username($p = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $this->load_model('Player');
        $candidate = trim($_POST['UserName'] ?? '');
        echo json_encode(self::username_check_payload($candidate, $this->Player));
        exit;
    }

    // In-person account recovery: issue a one-time code for $p (mundane id) and
    // return it as a QR PNG. POST only -- issuing invalidates any earlier code.
    // The token is in the "url" field of the success response, and in the QR's
    // link: that link reaches the server once, in the access log, when the player
    // scans it, and is moved into their session by an immediate redirect.
    public function recovery_code($p = null)
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/json');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            echo json_encode(['status' => 1, 'error' => 'POST required']);
            exit;
        }
        // Cross-site forms cannot set this header, so a page on another site
        // cannot make an officer's browser replace the code on screen.
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
            echo json_encode(['status' => 1, 'error' => 'Bad request']);
            exit;
        }
        if (!isset($this->session->user_id) || (int)$this->session->user_id <= 0) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $mundaneId = (int)$p;
        if ($mundaneId <= 0) {
            echo json_encode(['status' => 1, 'error' => 'Invalid player']);
            exit;
        }
        $this->load_model('AccountRecovery');
        // PlayerAjax skips the per-request token check, so confirm the session
        // token is still live (not revoked or expired) before minting a code.
        $uid = $this->AccountRecovery->session_uid((string)($this->session->token ?? ''));
        if ($uid <= 0 || $uid !== (int)$this->session->user_id) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $r = $this->AccountRecovery->issue($uid, $mundaneId);
        $st = (int)($r['Status'] ?? 1);
        if ($st === 3) {
            echo json_encode(['status' => 3, 'error' => $r['Error'] ?? 'Not authorized']);
            exit;
        }
        if ($st !== 0 || empty($r['Token'])) {
            echo json_encode(['status' => 1, 'error' => 'Could not issue a recovery code']);
            exit;
        }
        $url = HTTP_UI_REMOTE . 'index.php?Route=Recovery/index/' . $r['Token'];

        require_once(DIR_LIB . 'phpqrcode/phpqrcode.php');
        $base = tempnam(sys_get_temp_dir(), 'ork_qr_');
        $tmpfile = $base . '.png';
        QRcode::png($url, $tmpfile, QR_ECLEVEL_M, 6, 2);
        $png = (file_exists($tmpfile) && filesize($tmpfile) > 0) ? file_get_contents($tmpfile) : false;
        @unlink($tmpfile);
        @unlink($base);
        while (ob_get_level()) {
            ob_end_clean();
        }
        if (!$png) {
            echo json_encode(['status' => 1, 'error' => 'QR generation failed']);
            exit;
        }
        echo json_encode([
            'status'            => 0,
            'data'              => base64_encode($png),
            'url'               => $url,
            'expires_at'        => $r['ExpiresAt'] ?? '',
            'seconds_remaining' => (int)($r['SecondsRemaining'] ?? 0),
        ]);
        exit;
    }

    // Shared helper — used by check_username() above AND by
    // Controller_SelfReg::check_username(). Same JSON contract so the JS
    // helper (initUsernameAvailabilityCheck in revised.js) works with both.
    public static function username_check_payload($candidate, $player = null)
    {
        return Model_Player::username_check_payload_for($candidate, $player);
    }

    public function park($p = null)
    {
        header('Content-Type: application/json');
        $parts   = explode('/', $p ?? '');
        $park_id = (int)preg_replace('/[^0-9]/', '', $parts[0] ?? '');
        $action  = $parts[1] ?? '';

        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }

        if (!valid_id($park_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid park ID']);
            exit;
        }

        if ($action === 'create') {
            $this->load_model('Player');
            $persona    = trim($_POST['Persona']    ?? '');
            $givenName  = trim($_POST['GivenName']  ?? '');
            $surname    = trim($_POST['Surname']    ?? '');
            $email      = trim($_POST['Email']      ?? '');
            $userName   = trim($_POST['UserName']   ?? '');
            $password   = $_POST['Password'] ?? '';
            $restricted    = (int)($_POST['Restricted']   ?? 0);
            $waivered      = (int)($_POST['Waivered']     ?? 0);
            $pronounId     = (int)($_POST['PronounId']    ?? 0);
            $pronounCustom = trim($_POST['PronounCustom'] ?? '');

            if (!strlen($persona)) {
                echo json_encode(['status' => 1, 'error' => 'Persona is required.']);
                exit;
            }
            if (!strlen($userName)) {
                echo json_encode(['status' => 1, 'error' => 'Username is required.']);
                exit;
            }
            if (strlen($userName) < 4) {
                echo json_encode(['status' => 1, 'error' => 'Username must be at least 4 characters.']);
                exit;
            }
            $request = [
                'Token'         => $this->session->token,
                'ParkId'        => $park_id,
                'GivenName'     => $givenName,
                'Surname'       => $surname,
                'OtherName'     => '',
                'UserName'      => $userName,
                'Persona'       => $persona,
                'Email'         => $email,
                'Password'      => $password,
                'Restricted'    => $restricted,
                'Waivered'      => $waivered,
                'HasImage'      => 0,
                'Image'         => '',
                'IsActive'      => 1,
                'PronounId'     => $pronounId > 0 ? $pronounId : null,
                'PronounCustom' => strlen($pronounCustom) ? $pronounCustom : null,
            ];

            if (!empty($_FILES['Waiver']['tmp_name']) && is_uploaded_file($_FILES['Waiver']['tmp_name'])) {
                $allowed = ['image/png', 'image/jpeg', 'image/gif', 'application/pdf'];
                if (in_array($_FILES['Waiver']['type'], $allowed)) {
                    $ext = pathinfo($_FILES['Waiver']['name'], PATHINFO_EXTENSION);
                    $request['Waiver']    = base64_encode(file_get_contents($_FILES['Waiver']['tmp_name']));
                    $request['WaiverExt'] = strtolower($ext);
                }
            }

            $r = $this->Player->create_player($request);
            if ($r['Status'] == 0) {
                echo json_encode(['status' => 0, 'mundaneId' => (int)($r['Detail'] ?? 0)]);
            } else {
                echo json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);
            }

        } else {
            echo json_encode(['status' => 1, 'error' => 'Unknown action']);
        }
        exit;
    }

    public function player($p = null)
    {
        header('Content-Type: application/json');
        $parts     = explode('/', $p ?? '');
        $player_id = (int)preg_replace('/[^0-9]/', '', $parts[0] ?? '');
        $action    = $parts[1] ?? '';

        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }

        if (!valid_id($player_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid player ID']);
            exit;
        }

        $this->load_model('Player');

        if ($action === 'addaward') {
            // Powers the Add Award modal on the CRM player profile
            // (Playernew_index.tpl / pnOpenAwardModal). Unlike Admin/player's
            // legacy 'addaward' case, this is a pure JSON endpoint so the modal
            // can read back the new row's id and offer a "Print certificate"
            // link without re-rendering the whole admin page.
            $kingdom_award_id = (int)($_POST['KingdomAwardId'] ?? 0);
            $given_by_id      = (int)($_POST['GivenById']      ?? 0);
            $date             = trim($_POST['Date']            ?? '');
            if (!valid_id($kingdom_award_id)) {
                echo json_encode(['status' => 1, 'error' => 'Please select an award.']);
                exit;
            }
            if (!valid_id($given_by_id)) {
                echo json_encode(['status' => 1, 'error' => 'Please select who gave this award.']);
                exit;
            }
            if (!strlen($date)) {
                echo json_encode(['status' => 1, 'error' => 'Please enter the award date.']);
                exit;
            }
            // "Where given" is required. Player::AddAward enforces it for every grant
            // path; this pre-check only gives the modal a friendlier message.
            $at_park_id    = valid_id($_POST['ParkId']    ?? 0) ? (int)$_POST['ParkId'] : 0;
            $at_kingdom_id = valid_id($_POST['KingdomId'] ?? 0) ? (int)$_POST['KingdomId'] : 0;
            if ($at_park_id <= 0 && $at_kingdom_id <= 0) {
                echo json_encode(['status' => 1, 'error' => 'Please choose where this award was given.']);
                exit;
            }
            // Admin/player's addaward read these through $this->request, which strips
            // tags; $_POST does not. The profile prints an award's note as HTML, so
            // they are stripped here the same way.
            $award_note  = strip_tags((string)($_POST['Note']      ?? ''));
            $custom_name = strip_tags((string)($_POST['AwardName'] ?? ''));
            // "Give from rec" sends the source rec. A Monarchy Only rec's reason is
            // never a public award note (same gate as Admin/player's addaward): a tab
            // opened while the rec was public pre-filled it, so it is blanked here and
            // the header lets the modal say so (orkMonarchyOnlyCheckWithheld).
            $source_rec    = (int)($_POST['RecommendationsId'] ?? 0);
            $note_withheld = false;
            if ($source_rec > 0 && trim($award_note) !== '') {
                $gated_note = $this->Player->publishable_award_note($award_note, $source_rec, (int)$player_id);
                if ($gated_note !== $award_note) {
                    $note_withheld = true;
                    $award_note    = $gated_note;
                }
            }
            $r = $this->Player->add_player_award([
                'Token'          => $this->session->token,
                'RecipientId'    => $player_id,
                'KingdomAwardId' => $kingdom_award_id,
                'CustomName'     => $custom_name,
                'AliasAwardId'   => (int)($_POST['AliasAwardId'] ?? 0),
                'Rank'           => $_POST['Rank']          ?? '',
                'Date'           => $date,
                'GivenById'      => $given_by_id,
                'Note'           => $award_note,
                'ParkId'         => $at_park_id,
                'KingdomId'      => $at_kingdom_id,
                'EventId'        => valid_id($_POST['EventId']   ?? 0) ? (int)$_POST['EventId'] : 0,
                'RecommendationsId' => $source_rec,
            ]);
            if ($note_withheld && ($r['Status'] ?? 1) == 0 && !headers_sent()) {
                header('X-Ork-Note-Withheld: 1');
            }
            if (($r['Status'] ?? 1) == 0) {
                $awards_id = (int)($r['AwardsId'] ?? 0);
                $this->load_model('Scrollery');
                $printable = $awards_id > 0 && $this->Scrollery->award_is_printable($awards_id, (int)$this->session->user_id);
                $out = ['status' => 0, 'awardsId' => $awards_id, 'printable' => $printable];
                // Opened from a recommendation ("Give from rec"): Player::AddAward closed
                // it as GRANTED. A failure there never undoes the award; relay it.
                if (array_key_exists('RecClosed', $r)) {
                    $out['recClosed'] = (bool)$r['RecClosed'];
                    if (!$r['RecClosed']) {
                        $out['recError'] = 'The award was recorded, but its recommendation could not be closed (' . ($r['RecError'] ?? 'error') . '). Close it from the Recommendations tab.';
                    }
                }
                echo json_encode($out);
            } else {
                echo json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);
            }

        } elseif ($action === 'revokeaward') {
            $awards_id  = (int)($_POST['AwardsId']   ?? 0);
            $revocation = trim($_POST['Revocation'] ?? '');
            if (!valid_id($awards_id)) {
                echo json_encode(['status' => 1, 'error' => 'Invalid award ID.']);
                exit;
            }
            if (!strlen($revocation)) {
                echo json_encode(['status' => 1, 'error' => 'Revocation reason is required.']);
                exit;
            }
            $r = $this->Player->revoke_player_award([
                'Token'       => $this->session->token,
                'AwardsId'    => $awards_id,
                'RecipientId' => $player_id,
                'Revocation'  => $revocation,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'reactivateaward') {
            $awards_id = (int)($_POST['AwardsId'] ?? 0);
            if (!valid_id($awards_id)) {
                echo json_encode(['status' => 1, 'error' => 'Invalid award ID.']);
                exit;
            }
            $r = $this->Player->reactivate_player_award([
                'Token'       => $this->session->token,
                'AwardsId'    => $awards_id,
                'RecipientId' => $player_id,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'grantaward') {
            // JSON grant path for the Recommendations Manager's Grant Award modal.
            // Thin wrapper over add_player_award so the modal can surface real
            // validation/auth errors instead of the HTML Admin/addaward page.
            $kingdomaward_id = (int)($_POST['KingdomAwardId'] ?? 0);
            $given_by_id     = (int)($_POST['GivenById']      ?? 0);
            $rank            = (int)($_POST['Rank']           ?? 0);
            $date            = trim($_POST['Date'] ?? '');
            $note            = trim($_POST['Note'] ?? '');
            if (!valid_id($kingdomaward_id)) {
                echo json_encode(['status' => 1, 'error' => 'Invalid award.']);
                exit;
            }
            if (!valid_id($given_by_id)) {
                echo json_encode(['status' => 1, 'error' => 'Choose who granted this award.']);
                exit;
            }
            if ($date === '') {
                echo json_encode(['status' => 1, 'error' => 'A date is required.']);
                exit;
            }
            // Ledger duplicate probe. The Manager's Grant has no guard at all, and its
            // rows are stale 500-row batches, so two officers triaging the same backlog
            // write two identical ork_awards rows. Predicate: same kingdomaward, same
            // normalized rank, same date, and the award is non-repeatable (ladder or
            // title) — a CUSTOM award (neither flag) is legitimately repeatable and is
            // never flagged.
            //
            // ADVISORY ONLY — this can never refuse a grant. It is read BEFORE the
            // write (afterwards the new row would match itself) and reported ALONGSIDE
            // the successful grant on the normal status:0 payload, exactly like
            // courtWarning below. There is deliberately NO confirm flag: a two-step
            // "grant anyway?" needs a client that can send the override, and any path
            // where the client cannot is a hard block sitting on the correction path
            // (grant -> revoke a typo -> re-grant on the same date). Advisory keeps the
            // officer informed without a dead end, and needs nothing from the client.
            $dupDate = $this->ledgerDuplicateAwardDate($player_id, $kingdomaward_id, $rank, $date);
            // A Monarchy Only rec's reason is never a public note. A Manager tab opened
            // while the rec was public may still post it (its pre-fill); the one
            // court-citation gate blanks it if the rec is hidden now.
            $noteWithheld = false;
            if ((int)($_POST['RecommendationsId'] ?? 0) > 0 && $note !== '') {
                $gatedNote    = $this->Player->publishable_award_note($note, (int)$_POST['RecommendationsId'], $player_id);
                $noteWithheld = $gatedNote !== $note;
                $note         = $gatedNote;
            }
            $r = $this->Player->add_player_award([
                'Token'          => $this->session->token,
                'RecipientId'    => $player_id,
                'KingdomAwardId' => $kingdomaward_id,
                'CustomName'     => '',
                'AliasAwardId'   => 0,
                'Rank'           => $rank,
                'Date'           => $date,
                'GivenById'      => $given_by_id,
                'Note'           => $note,
                'ParkId'         => (int)($_POST['ParkId']    ?? 0),
                'KingdomId'      => (int)($_POST['KingdomId'] ?? 0),
                'EventId'        => (int)($_POST['EventId']   ?? 0),
            ]);
            // add_player_award returns the flat SOAP status shape ($r['Status'] int,
            // 0 = success), mirroring CourtAjax::grant_award.
            if (($r['Status'] ?? 1) != 0) {
                echo json_encode(['status' => (int)($r['Status'] ?? 1), 'error' => rtrim(($r['Error'] ?? 'Could not grant the award.') . ': ' . ($r['Detail'] ?? ''), ': ')]);
                exit;
            }
            // S1 cross-path reconcile: mark/link any court line still OPEN for this
            // recommendation 'given' + award_id in the SAME request, so a later
            // finalize sees it committed and cannot re-grant it. Tolerates a missing
            // RecommendationsId (rec_id 0 => skip) — the Recs-Manager Grant modal
            // starts POSTing it in Phase 3.
            $new_award_id = (int)($r['AwardId'] ?? 0);
            $rec_id       = (int)($_POST['RecommendationsId'] ?? 0);
            // The officer's "leave on court" / "remove from court" choice decides the
            // terminal status of the reconciled lines. Whitelisted; anything else
            // (including a missing value) means leave-on-court.
            $court_action = ($_POST['CourtAction'] ?? '') === 'remove' ? 'remove' : 'leave';
            $court_lines  = 0;
            $courtWarning = '';
            if ($rec_id > 0) {
                // Best-effort reconcile: the permanent ork_awards row is ALREADY
                // committed above. If this throws the request would 500, the client
                // would never set its `granted` flag, the modal would say "Grant
                // failed." and re-enable Submit — and AddAward has no duplicate guard,
                // so the second click writes a SECOND permanent award row. Swallow it
                // (mirroring the audit try/catch inside AddAward), report the money
                // write as the success it was, and surface the court miss separately.
                try {
                    // Inside the try: load_model can itself throw, and a throw here is
                    // the same 500-after-the-money-write this catch exists to prevent.
                    // Pass the cluster key too so a court line under a sibling/older
                    // representative rec id (or an ad-hoc line for the same
                    // person+award+rank) is still reconciled and can't re-grant.
                    $this->load_model('Court');
                    // The acting officer's id scopes the reconcile: only court lines on
                    // courts they can manage, and never on a completed court.
                    $court_lines = $this->Court->reconcile_grant_for_recommendation($rec_id, $new_award_id, $given_by_id, $rank, $player_id, $kingdomaward_id, $court_action, (int)$this->session->user_id);
                } catch (\Throwable $e) {
                    error_log('PlayerAjax::grantaward court reconcile failed (award ' . $new_award_id . ', rec ' . $rec_id . '): ' . $e->getMessage());
                    $courtWarning = 'The award was recorded, but its court line could not be updated. Check the court plan.';
                }
            }
            // courtLines lets the client repaint the row's court badges from what the
            // server actually did, instead of issuing its own follow-up court calls.
            $out = ['status' => 0, 'awardId' => $new_award_id, 'courtLines' => $court_lines, 'courtAction' => $court_action];
            // Print-after-grant, the same contract as the profile's addaward: awardsId +
            // printable for THIS officer (the render route's own gate), so the Manager's
            // toast never offers a dead link. Best-effort like the reconcile above — the
            // award row is already committed, and a throw would invite a double grant.
            $printable = false;
            if ($new_award_id > 0) {
                try {
                    $this->load_model('Scrollery');
                    $printable = $this->Scrollery->award_is_printable($new_award_id, (int)$this->session->user_id);
                } catch (\Throwable $e) {
                    error_log('PlayerAjax::grantaward printable check failed (award ' . $new_award_id . '): ' . $e->getMessage());
                }
            }
            $out['awardsId']  = $new_award_id;
            $out['printable'] = $printable;
            if ($noteWithheld) {
                $out['noteWithheld'] = true;
                $out['noteWithheldMessage'] = "The note matched a Monarchy Only recommendation's reason and was not saved.";
            }
            if ($courtWarning !== '') {
                $out['courtWarning'] = $courtWarning;
            }
            // Advisory, not a refusal: the grant above already succeeded. The client
            // shows this next to the confirmation so the officer can revoke the
            // duplicate if it really was one.
            if ($dupDate !== '') {
                $out['duplicateDate']    = $dupDate;
                $out['duplicateWarning'] = 'Heads up: this player already had this award recorded on ' . $dupDate . '. The grant was saved — revoke one of them if it is a duplicate.';
            }
            echo json_encode($out);
            exit;

        } elseif ($action === 'addnote') {
            $note     = trim($_POST['Note']         ?? '');
            $desc     = trim($_POST['Description']  ?? '');
            $date     = trim($_POST['Date']         ?? '');
            $dateComp = trim($_POST['DateComplete'] ?? '');
            if (!strlen($note)) {
                echo json_encode(['status' => 1, 'error' => 'Note title is required.']);
                exit;
            }
            if (!strlen($date)) {
                echo json_encode(['status' => 1, 'error' => 'Date is required.']);
                exit;
            }
            $r = $this->Player->add_note([
                'Token'        => $this->session->token,
                'MundaneId'    => $player_id,
                'Note'         => $note,
                'Description'  => $desc,
                'Date'         => $date,
                'DateComplete' => $dateComp,
                'GivenBy'      => (int)$this->session->user_id,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0, 'notesId' => (int)($r['Detail'] ?? 0)])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'deletenote') {
            $notes_id = (int)($_POST['NotesId'] ?? 0);
            if (!valid_id($notes_id)) {
                echo json_encode(['status' => 1, 'error' => 'Invalid note ID.']);
                exit;
            }
            $r = $this->Player->remove_note([
                'Token'     => $this->session->token,
                'NotesId'   => $notes_id,
                'MundaneId' => $player_id,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'editnote') {
            $notes_id = (int)($_POST['NotesId']    ?? 0);
            $note     = trim($_POST['Note']         ?? '');
            $desc     = trim($_POST['Description']  ?? '');
            $date     = trim($_POST['Date']         ?? '');
            $dateComp = trim($_POST['DateComplete'] ?? '');
            if (!valid_id($notes_id)) {
                echo json_encode(['status' => 1, 'error' => 'Invalid note ID.']);
                exit;
            }
            if (!strlen($note)) {
                echo json_encode(['status' => 1, 'error' => 'Note title is required.']);
                exit;
            }
            if (!strlen($date)) {
                echo json_encode(['status' => 1, 'error' => 'Date is required.']);
                exit;
            }
            $r = $this->Player->edit_note([
                'Token'        => $this->session->token,
                'NotesId'      => $notes_id,
                'MundaneId'    => $player_id,
                'Note'         => $note,
                'Description'  => $desc,
                'Date'         => $date,
                'DateComplete' => $dateComp,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'clearnotes') {
            $r = $this->Player->clear_notes([
                'Token'     => $this->session->token,
                'MundaneId' => $player_id,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'moveplayer') {
            $dest_park_id = (int)($_POST['ParkId'] ?? 0);
            if (!valid_id($dest_park_id)) {
                echo json_encode(['status' => 1, 'error' => 'Invalid park ID.']);
                exit;
            }
            $r = $this->Player->move_player([
                'Token'     => $this->session->token,
                'MundaneId' => $player_id,
                'ParkId'    => $dest_park_id,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'deleteaward') {
            $awards_id = (int)($_POST['AwardsId'] ?? 0);
            if (!valid_id($awards_id)) {
                echo json_encode(['status' => 1, 'error' => 'Invalid award ID.']);
                exit;
            }
            $r = $this->Player->delete_player_award([
                'Token'       => $this->session->token,
                'AwardsId'    => $awards_id,
                'RecipientId' => $player_id,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

		} elseif ($action === 'beltline_playersearch') {
			// Scoped player search for the Take Associate modal.
			// Priority: session user's park > kingdom > everywhere else.
			global $DB;
			$q = trim($_GET['q'] ?? '');
			if (strlen($q) < 2) {
				echo json_encode([]);
				exit;
			}
			$uid      = (int)$this->session->user_id;
			$actorPid = 0;
			$actorKid = 0;
			$DB->Clear();
			$urs = $DB->DataSet("SELECT park_id, kingdom_id FROM ork_mundane WHERE mundane_id = {$uid} LIMIT 1");
			if ($urs && $urs->Next()) {
				$actorPid = (int)$urs->park_id;
				$actorKid = (int)$urs->kingdom_id;
			}
			$DB->Clear();

			// Optional "KK:PP search term" abbreviation prefix.
			$filterKid = 0;
			$filterPid = 0;
			$searchQ   = $q;
			if (preg_match('/^([a-z0-9]{2,3}):([a-z0-9]{2,3}|\*)?\s+(.+)$/i', $q, $mm)) {
				$kAbbr = str_replace(["'", '%', '_', '\\'], ["''", '\\%', '\\_', '\\\\'], $mm[1]);
				$DB->Clear();
				$kRs = $DB->DataSet("SELECT kingdom_id FROM ork_kingdom WHERE abbreviation = '{$kAbbr}' LIMIT 1");
				if ($kRs && $kRs->Next()) $filterKid = (int)$kRs->kingdom_id;
				$DB->Clear();
				if ($filterKid > 0 && !empty($mm[2]) && $mm[2] !== '*') {
					$pAbbr = str_replace(["'", '%', '_', '\\'], ["''", '\\%', '\\_', '\\\\'], $mm[2]);
					$pRs = $DB->DataSet("SELECT park_id FROM ork_park WHERE abbreviation = '{$pAbbr}' AND kingdom_id = {$filterKid} LIMIT 1");
					if ($pRs && $pRs->Next()) $filterPid = (int)$pRs->park_id;
					$DB->Clear();
				}
				$searchQ = trim($mm[3]);
			}
			$term = str_replace(["'", '%', '_', '\\'], ["''", '\\%', '\\_', '\\\\'], $searchQ);

			if ($filterPid > 0) {
				$scope_clause = "AND m.park_id = {$filterPid}";
			} elseif ($filterKid > 0) {
				$scope_clause = "AND m.kingdom_id = {$filterKid}";
			} else {
				$scope_clause = '';
			}

			$order_priority = ($actorPid > 0 || $actorKid > 0)
				? "CASE WHEN m.park_id = {$actorPid} THEN 0 WHEN m.kingdom_id = {$actorKid} THEN 1 ELSE 2 END,"
				: "";

			$DB->Clear();
			$sql = "
				SELECT m.mundane_id, m.persona,
				       k.name AS kingdom_name, p.name AS park_name,
				       p.abbreviation AS p_abbr, k.abbreviation AS k_abbr
				FROM ork_mundane m
				LEFT JOIN ork_kingdom k ON k.kingdom_id = m.kingdom_id
				LEFT JOIN ork_park p ON p.park_id = m.park_id
				WHERE LENGTH(m.persona) > 0
				  AND m.suspended = 0
				  AND m.active = 1
				  AND m.mundane_id != {$uid}
				  {$scope_clause}
				  AND (m.persona LIKE '%{$term}%'
				    OR m.given_name LIKE '%{$term}%'
				    OR m.surname LIKE '%{$term}%'
				    OR m.username LIKE '%{$term}%')
				ORDER BY {$order_priority} m.persona ASC
				LIMIT 15";
			$rs = $DB->DataSet($sql);
			$results = [];
			while ($rs && $rs->Next()) {
				$results[] = [
					'MundaneId'    => (int)$rs->mundane_id,
					'Persona'      => $rs->persona,
					'KingdomName'  => $rs->kingdom_name,
					'ParkName'     => $rs->park_name,
					'p_abbr'       => $rs->p_abbr,
					'k_abbr'       => $rs->k_abbr,
				];
			}
			$DB->Clear();
			echo json_encode($results);

		} elseif ($action === 'beltline_take') {
			// Self-service: create a beltline association.
			// Actor = session user; target = posted MundaneId.
			global $DB;
			$uid     = (int)$this->session->user_id;
			$target  = (int)($_POST['MundaneId']      ?? 0);
			$awardId = (int)($_POST['AwardId']        ?? 0);
			$kaId    = (int)($_POST['KingdomAwardId'] ?? 0);
			$date    = trim($_POST['Date']            ?? '');
			$note    = trim($_POST['Note']            ?? '');
			$coreIds = [13, 14, 15, 16];

			if (!valid_id($target) || $target === $uid) {
				echo json_encode(['status' => 1, 'error' => 'Please select a valid person (not yourself).']);
				exit;
			}
			if (!strlen($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
				echo json_encode(['status' => 1, 'error' => 'A valid start date is required.']);
				exit;
			}
			if (strtotime($date) > strtotime('today')) {
				echo json_encode(['status' => 1, 'error' => 'Start date cannot be in the future.']);
				exit;
			}

			// Resolve: alias overrides award_id if present.
			$resolvedAwardId    = 0;
			$resolvedKaId       = 0;
			if ($kaId > 0) {
				$DB->Clear();
				$kaRs = $DB->DataSet("SELECT award_id, kingdom_id FROM ork_kingdomaward WHERE kingdomaward_id = {$kaId} LIMIT 1");
				if (!$kaRs || !$kaRs->Next()) {
					echo json_encode(['status' => 1, 'error' => 'Invalid kingdom-award alias.']);
					exit;
				}
				$resolvedAwardId = (int)$kaRs->award_id;
				$resolvedKaId    = $kaId;
				$DB->Clear();
				if (!in_array($resolvedAwardId, $coreIds, true)) {
					echo json_encode(['status' => 1, 'error' => 'That title is not a recognized associate title.']);
					exit;
				}
			} else {
				if (!in_array($awardId, $coreIds, true)) {
					echo json_encode(['status' => 1, 'error' => 'Please pick a valid associate title.']);
					exit;
				}
				$resolvedAwardId = $awardId;
				$resolvedKaId    = 0;
			}

			// Duplicate active row check.
			$DB->Clear();
			$dupSql = "SELECT awards_id FROM ork_awards
				WHERE given_by_id = {$uid}
				  AND mundane_id = {$target}
				  AND award_id = {$resolvedAwardId}
				  AND kingdomaward_id = {$resolvedKaId}
				  AND (revoked = 0 OR revoked IS NULL)
				LIMIT 1";
			$dupRs = $DB->DataSet($dupSql);
			if ($dupRs && $dupRs->Next()) {
				$DB->Clear();
				echo json_encode(['status' => 1, 'error' => 'An active association with this person and title already exists.']);
				exit;
			}
			$DB->Clear();

			$safeNote = str_replace(["'", '\\'], ["''", '\\\\'], substr($note, 0, 400));

			$DB->Clear();
			$insSql = "INSERT INTO ork_awards
				(kingdomaward_id, mundane_id, stripped_from, unit_id, park_id, kingdom_id, team_id,
				 rank, date, given_by_id, note, at_park_id, at_kingdom_id, at_event_id,
				 custom_name, alias_award_id, award_id, by_whom_id, entered_at,
				 revoked, revoked_at, revocation, revoked_by_id)
				VALUES
				({$resolvedKaId}, {$target}, NULL, 0, 0, 0, 0,
				 0, '{$date}', {$uid}, '{$safeNote}', 0, 0, 0,
				 '', NULL, {$resolvedAwardId}, {$uid}, NOW(),
				 0, NULL, '', 0)";
			$DB->Execute($insSql);
			$DB->Clear();

			// Fetch the new row for UI injection.
			$DB->Clear();
			$newRs = $DB->DataSet("SELECT ma.awards_id, ma.date, m.persona, IFNULL(ka.name, a.name) AS title_name, a.peerage
				FROM ork_awards ma
				JOIN ork_award a ON a.award_id = ma.award_id
				LEFT JOIN ork_kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
				JOIN ork_mundane m ON m.mundane_id = ma.mundane_id
				WHERE ma.given_by_id = {$uid}
				  AND ma.mundane_id = {$target}
				  AND ma.award_id = {$resolvedAwardId}
				  AND ma.kingdomaward_id = {$resolvedKaId}
				  AND (ma.revoked = 0 OR ma.revoked IS NULL)
				ORDER BY ma.awards_id DESC LIMIT 1");
			$rowData = null;
			if ($newRs && $newRs->Next()) {
				$rowData = [
					'AwardsId'    => (int)$newRs->awards_id,
					'RecipientId' => $target,
					'Persona'     => $newRs->persona,
					'TitleName'   => $newRs->title_name,
					'Peerage'     => $newRs->peerage,
					'Date'        => $newRs->date,
				];
			}
			$DB->Clear();

			echo json_encode(['status' => 0, 'row' => $rowData]);

		} elseif ($action === 'beltline_end') {
			// Self-service: end an active beltline association.
			// Either party may end; recorded with revocation='ended' sentinel.
			global $DB;
			$uid      = (int)$this->session->user_id;
			$awardsId = (int)($_POST['AwardsId'] ?? 0);
			$coreIds  = [13, 14, 15, 16];

			if (!valid_id($awardsId)) {
				echo json_encode(['status' => 1, 'error' => 'Invalid association id.']);
				exit;
			}
			$DB->Clear();
			$rowRs = $DB->DataSet("SELECT ma.awards_id, ma.given_by_id, ma.mundane_id, ma.award_id, ma.kingdomaward_id, ma.revoked,
					ka.award_id AS ka_award_id
				FROM ork_awards ma
				LEFT JOIN ork_kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
				WHERE ma.awards_id = {$awardsId} LIMIT 1");
			if (!$rowRs || !$rowRs->Next()) {
				$DB->Clear();
				echo json_encode(['status' => 1, 'error' => 'Association not found.']);
				exit;
			}
			$givenBy      = (int)$rowRs->given_by_id;
			$mundaneId    = (int)$rowRs->mundane_id;
			$coreAwardId  = (int)$rowRs->award_id;
			$aliasAwardId = (int)$rowRs->ka_award_id;
			$isRevoked    = (int)$rowRs->revoked;
			$DB->Clear();

			if ($uid !== $givenBy && $uid !== $mundaneId) {
				echo json_encode(['status' => 1, 'error' => 'You are not part of this association.']);
				exit;
			}
			// Defense-in-depth: ensure the row is actually a beltline associate row.
			if (!in_array($coreAwardId, $coreIds, true) && !in_array($aliasAwardId, $coreIds, true)) {
				echo json_encode(['status' => 1, 'error' => 'That is not a beltline association.']);
				exit;
			}
			if ($isRevoked === 1) {
				echo json_encode(['status' => 1, 'error' => 'This association has already ended.']);
				exit;
			}

			// Mirror the officer revoke pattern so the ended row also disappears
			// from the associate's visible awards list (which joins on mundane_id)
			// while preserving lineage via stripped_from. Sentinel 'ended' marks
			// the row as a mutual end rather than a disciplinary strip.
			$DB->Clear();
			$DB->Execute("UPDATE ork_awards
				SET revoked = 1,
				    revoked_at = CURDATE(),
				    revoked_by_id = {$uid},
				    revocation = 'ended',
				    stripped_from = mundane_id,
				    mundane_id = 0
				WHERE awards_id = {$awardsId} AND (revoked = 0 OR revoked IS NULL)");
			$DB->Clear();

			echo json_encode(['status' => 0, 'AwardsId' => $awardsId]);

        } elseif ($action === 'removeimage') {
            $r = $this->Player->remove_image([
                'Token'     => $this->session->token,
                'MundaneId' => $player_id,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'removeheraldry') {
            $r = $this->Player->remove_heraldry([
                'Token'     => $this->session->token,
                'MundaneId' => $player_id,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'revokeallawards') {
            $revocation = trim($_POST['Revocation'] ?? '');
            if (!strlen($revocation)) {
                echo json_encode(['status' => 1, 'error' => 'Revocation reason is required.']);
                exit;
            }
            $r = $this->Player->revoke_all_awards([
                'Token'      => $this->session->token,
                'MundaneId'  => $player_id,
                'Revocation' => $revocation,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'reconcileaward') {
            $awards_id        = (int)($_POST['AwardsId']        ?? 0);
            $kingdom_award_id = (int)($_POST['KingdomAwardId'] ?? 0);
            $rank             = (int)($_POST['Rank']           ?? 0);
            $date             = trim($_POST['Date']            ?? '');
            $given_by_id      = (int)($_POST['GivenById']      ?? 0);
            $note             = trim($_POST['Note']            ?? '');
            $park_id          = (int)($_POST['ParkId']         ?? 0);
            $kingdom_id       = (int)($_POST['KingdomId']      ?? 0);
            $event_id         = (int)($_POST['EventId']        ?? 0);
            if (!valid_id($awards_id)) {
                echo json_encode(['status' => 1, 'error' => 'Invalid award ID.']);
                exit;
            }
            if (!valid_id($kingdom_award_id)) {
                echo json_encode(['status' => 1, 'error' => 'A target award is required.']);
                exit;
            }
            $r = $this->Player->reconcile_player_award([
                'Token'          => $this->session->token,
                'AwardsId'       => $awards_id,
                'KingdomAwardId' => $kingdom_award_id,
                'Rank'           => $rank,
                'Date'           => $date,
                'GivenById'      => $given_by_id,
                'Note'           => $note,
                'ParkId'         => valid_id($park_id) ? $park_id : 0,
                'KingdomId'      => valid_id($kingdom_id) ? $kingdom_id : 0,
                'EventId'        => valid_id($event_id) ? $event_id : 0,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'updateclasses') {
            $reconcile_raw = $_POST['Reconciled'] ?? [];
            if (!is_array($reconcile_raw)) {
                echo json_encode(['status' => 1, 'error' => 'Invalid reconciliation data.']);
                exit;
            }
            $reconcile = [];
            foreach ($reconcile_raw as $class_id => $qty) {
                $reconcile[] = ['ClassId' => (int)$class_id, 'Quantity' => (int)$qty];
            }
            $r = $this->Player->update_class_reconciliation([
                'Token'     => $this->session->token,
                'MundaneId' => $player_id,
                'ParkId'    => (int)($_POST['ParkId'] ?? 0),
                'Reconcile' => $reconcile,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'awardranks') {
            $ranks = $this->Player->get_award_max_ranks((int)$player_id);
            echo json_encode($ranks);

        } elseif ($action === 'info') {
            $player = $this->Player->fetch_player($player_id);
            if ($player) {
                echo json_encode(['status' => 0, 'MundaneId' => $player_id, 'Persona' => $player['Persona']]);
            } else {
                echo json_encode(['status' => 1, 'error' => 'Player not found']);
            }
            exit;

        } elseif ($action === 'deletedrecommendations' || $action === 'restorerecommendation') {
            // Profile twin of the Kingdom/Park closed-recs panel endpoints. Authority
            // is the one Player::RestoreAwardRecommendation enforces: park CREATE over
            // the recipient's home park. The recipient never sees their own closed
            // recs here, even as an officer of their own park.
            $uid = (int)$this->session->user_id;
            $recipient = $this->Player->player_info($player_id);
            $recip_park_id = is_array($recipient) ? (int)$recipient['ParkId'] : 0;
            if ($uid === $player_id || !valid_id($recip_park_id)
                || !$this->Authorization->has_authority($uid, AUTH_PARK, $recip_park_id, AUTH_CREATE)) {
                echo json_encode(['status' => 5, 'error' => 'Not authorized.']);
                exit;
            }
            if ($action === 'deletedrecommendations') {
                $this->load_model('Reports');
                // Paged like the Kingdom/Park panels (dismissals are never purged).
                $limit  = (int)($_POST['Limit'] ?? $_GET['Limit'] ?? 200);
                $limit  = ($limit > 0 && $limit <= 500) ? $limit : 200;
                $offset = max(0, (int)($_POST['Offset'] ?? $_GET['Offset'] ?? 0));
                $recs = $this->Reports->deleted_recommended_awards(['PlayerId' => $player_id, 'KingdomId' => 0, 'ParkId' => 0, 'Limit' => $limit, 'Offset' => $offset, 'Token' => $this->session->token]);
                $recs = is_array($recs) ? array_values($recs) : [];
                // Granted rows offer View/Print scroll only where this viewer may print it.
                $this->load_model('Scrollery');
                $recs = $this->Scrollery->flag_printable_granted_recs($recs, $uid);
                echo json_encode([
                    'status'          => 0,
                    'recommendations' => $recs,
                    'offset'          => $offset + count($recs),
                    'hasMore'         => count($recs) >= $limit,
                ]);
                exit;
            }
            $rec_id = (int)($_POST['RecommendationsId'] ?? 0);
            // Scoped to this player: the self check above only holds if the rec is
            // really about $player_id.
            if (!valid_id($rec_id) || $this->Player->recommendation_recipient_id($rec_id) !== $player_id) {
                echo json_encode(['status' => 1, 'error' => 'Invalid recommendation.']);
                exit;
            }
            $r = $this->Player->restore_player_recommendation([
                'Token'             => $this->session->token,
                'RecommendationsId' => $rec_id,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } elseif ($action === 'updateprofile') {
            // Own-profile customization: about, colors, name prefix/suffix, photo focus.
            // ORK admins may also edit any player's profile (e.g. to remove inappropriate content).
            $uid = (int)$this->session->user_id;
            $_isOrkAdmin = $uid > 0 && $this->Authorization->has_authority($uid, AUTH_ADMIN, null, null);
            if ($uid !== $player_id && !$_isOrkAdmin) {
                echo json_encode(['status' => 5, 'error' => 'You can only customize your own profile.']);
                exit;
            }
            $fields = [
                'Token'         => $this->session->token,
                'MundaneId'     => $player_id,
                'AboutPersona'  => isset($_POST['AboutPersona']) ? $_POST['AboutPersona'] : null,
                'AboutStory'    => isset($_POST['AboutStory']) ? $_POST['AboutStory'] : null,
                'ColorPrimary'  => (isset($_POST['ColorPrimary']) && preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['ColorPrimary'])) ? $_POST['ColorPrimary'] : null,
                'ColorAccent'   => (isset($_POST['ColorAccent']) && preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['ColorAccent'])) ? $_POST['ColorAccent'] : null,
                'ColorSecondary' => isset($_POST['ColorSecondary']) ? (preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['ColorSecondary']) ? $_POST['ColorSecondary'] : '') : null,
                'HeroGradient'  => isset($_POST['HeroGradient']) ? substr(trim((string)$_POST['HeroGradient']), 0, 32) : null,
                'HeroOverlay'   => isset($_POST['HeroOverlay']) ? $_POST['HeroOverlay'] : null,
                'NamePrefix'    => isset($_POST['NamePrefix']) ? trim($_POST['NamePrefix']) : null,
                'NameSuffix'    => isset($_POST['NameSuffix']) ? trim($_POST['NameSuffix']) : null,
                'SuffixComma'   => isset($_POST['SuffixComma']) ? (int)$_POST['SuffixComma'] : null,
                'Persona'       => isset($_POST['Persona']) ? trim($_POST['Persona']) : null,
                'PhotoFocusX'   => isset($_POST['PhotoFocusX']) ? (int)$_POST['PhotoFocusX'] : null,
                'PhotoFocusY'   => isset($_POST['PhotoFocusY']) ? (int)$_POST['PhotoFocusY'] : null,
                'PhotoFocusSize' => isset($_POST['PhotoFocusSize']) ? (int)$_POST['PhotoFocusSize'] : null,
                'ShowBeltline'  => isset($_POST['ShowBeltline']) ? (int)$_POST['ShowBeltline'] : null,
                'ShowFeastPrefs' => isset($_POST['ShowFeastPrefs']) ? (int)$_POST['ShowFeastPrefs'] : null,
                'PronunciationGuide' => isset($_POST['PronunciationGuide']) ? trim($_POST['PronunciationGuide']) : null,
                'ShowMundaneFirst' => isset($_POST['ShowMundaneFirst']) ? (int)$_POST['ShowMundaneFirst'] : null,
                'ShowMundaneLast'  => isset($_POST['ShowMundaneLast']) ? (int)$_POST['ShowMundaneLast'] : null,
                'ShowEmail'        => isset($_POST['ShowEmail']) ? (int)$_POST['ShowEmail'] : null,
                'MilestoneConfig'  => isset($_POST['MilestoneConfig']) ? $_POST['MilestoneConfig'] : null,
                'NameFont'         => (isset($_POST['NameFont']) && in_array($_POST['NameFont'], ['','Cinzel','Cinzel Decorative','IM Fell English','UnifrakturMaguntia','Metamorphous','Uncial Antiqua','Pirata One','Almendra','Pinyon Script','Great Vibes'])) ? $_POST['NameFont'] : null,
                'NameShadow'       => isset($_POST['NameShadow']) ? (int)$_POST['NameShadow'] : null,
                'BeltDisplay'      => (isset($_POST['BeltDisplay']) && in_array($_POST['BeltDisplay'], ['white','own','none'])) ? $_POST['BeltDisplay'] : null,
                // Administrative fields — UpdatePlayer gates these behind HasAuthority,
                // so non-officers sending them have no effect.
                'Active'           => isset($_POST['Active']) ? (int)$_POST['Active'] : null,
                'Waivered'         => isset($_POST['Waivered']) ? (int)$_POST['Waivered'] : null,
                'ParkMemberSince'  => isset($_POST['ParkMemberSince']) ? trim($_POST['ParkMemberSince']) : null,
            ];
            $r = $this->Player->update_player($fields);
            $_isProf = ($r['Status'] != 0 && ($r['Error'] ?? '') === ProfanityFilter::ERROR_MESSAGE);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : ($_isProf
                    ? json_encode(['status' => $r['Status'], 'error' => $r['Error'], 'field' => $r['Detail'] ?? ''])
                    : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]));

        } elseif ($action === 'addmilestone') {
            $description = trim($_POST['Description'] ?? '');
            $icon        = trim($_POST['Icon'] ?? 'fa-star');
            $msDate      = trim($_POST['MilestoneDate'] ?? '');
            if (!strlen($description)) {
                echo json_encode(['status' => 1, 'error' => 'Description is required.']);
                exit;
            }
            if (!strlen($msDate) || !strtotime($msDate)) {
                echo json_encode(['status' => 1, 'error' => 'A valid date is required.']);
                exit;
            }
            $r = $this->Player->add_custom_milestone([
                'Token'         => $this->session->token,
                'MundaneId'     => $player_id,
                'Icon'          => $icon,
                'Description'   => $description,
                'MilestoneDate' => $msDate,
            ]);
            $_isProf = ($r['Status'] != 0 && ($r['Error'] ?? '') === ProfanityFilter::ERROR_MESSAGE);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0, 'milestoneId' => (int)($r['Detail'] ?? 0)])
                : ($_isProf
                    ? json_encode(['status' => $r['Status'], 'error' => $r['Error'], 'field' => $r['Detail'] ?? ''])
                    : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]));

        } elseif ($action === 'updatemilestone') {
            $milestone_id = (int)($_POST['MilestoneId'] ?? 0);
            $description  = trim($_POST['Description'] ?? '');
            $icon         = trim($_POST['Icon'] ?? '');
            $msDate       = trim($_POST['MilestoneDate'] ?? '');
            if (!valid_id($milestone_id)) {
                echo json_encode(['status' => 1, 'error' => 'Invalid milestone ID.']);
                exit;
            }
            $r = $this->Player->update_custom_milestone([
                'Token'         => $this->session->token,
                'MundaneId'     => $player_id,
                'MilestoneId'   => $milestone_id,
                'Icon'          => $icon,
                'Description'   => $description,
                'MilestoneDate' => $msDate,
            ]);
            $_isProf = ($r['Status'] != 0 && ($r['Error'] ?? '') === ProfanityFilter::ERROR_MESSAGE);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : ($_isProf
                    ? json_encode(['status' => $r['Status'], 'error' => $r['Error'], 'field' => $r['Detail'] ?? ''])
                    : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]));

        } elseif ($action === 'deletemilestone') {
            $milestone_id = (int)($_POST['MilestoneId'] ?? 0);
            if (!valid_id($milestone_id)) {
                echo json_encode(['status' => 1, 'error' => 'Invalid milestone ID.']);
                exit;
            }
            $r = $this->Player->delete_custom_milestone([
                'Token'         => $this->session->token,
                'MundaneId'     => $player_id,
                'MilestoneId'   => $milestone_id,
            ]);
            echo ($r['Status'] == 0)
                ? json_encode(['status' => 0])
                : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);

        } else {
            echo json_encode(['status' => 1, 'error' => 'Unknown action']);
        }
        exit;
    }

    public function merge($p = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $uid     = (int)$this->session->user_id;
        $from_id = (int)($_POST['FromMundaneId'] ?? 0);
        $to_id   = (int)($_POST['ToMundaneId']   ?? 0);
        if (!valid_id($from_id) || !valid_id($to_id)) {
            echo json_encode(['status' => 1, 'error' => 'Both player IDs are required.']);
            exit;
        }
        if ($from_id === $to_id) {
            echo json_encode(['status' => 1, 'error' => 'Cannot merge a player with themselves.']);
            exit;
        }
        $this->load_model('Player');
        $r = $this->Player->merge_player([
            'Token'         => $this->session->token,
            'FromMundaneId' => $from_id,
            'ToMundaneId'   => $to_id,
        ]);
        echo ($r['Status'] == 0)
            ? json_encode(['status' => 0])
            : json_encode(['status' => $r['Status'], 'error' => rtrim(($r['Error'] ?? 'Error') . ': ' . ($r['Detail'] ?? ''), ': ')]);
        exit;
    }
    public function voting_eligible($p = null)
    {
        header('Content-Type: application/json');
        $mundane_id = (int)($p ?? 0);
        if (!valid_id($mundane_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid player ID']);
            exit;
        }
        $this->load_model('Reports');
        $lookup = $this->Reports->get_voting_eligible_for_player($mundane_id, 0);
        if (($lookup['Status']['Status'] ?? 1) != 0 && ($lookup['KingdomId'] ?? 0) <= 0) {
            echo json_encode(['status' => 1, 'error' => 'Player not found']);
            exit;
        }
        $kingdom_id = (int)($lookup['KingdomId'] ?? 0);
        if (!in_array($kingdom_id, $this->Reports->supported_voting_kingdom_ids(), true)) {
            echo json_encode(['status' => 0, 'eligible' => false]);
            exit;
        }
        $player = $lookup['Players'][0] ?? [];
        echo json_encode([
            'status'           => 0,
            'eligible'         => !empty($player['VotingEligible']),
            'province_mode'    => !empty($lookup['ProvinceMode']),
            'province_eligible' => !empty($player['ProvinceEligible']),
            'active_knight'    => !empty($player['ActiveKnight']),
            'active_member'    => $player['ActiveMember'] ?? null,
            'exclude_online'   => !empty($lookup['ExcludeOnline']),
        ]);
        exit;
    }

    public function attendance($p = null)
    {
        header('Content-Type: application/json');
        $mundane_id = (int)($p ?? 0);
        if (!valid_id($mundane_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid player ID']);
            exit;
        }
        $this->load_model('Player');
        $attendance = $this->Player->fetch_player_attendance($mundane_id);
        $parkEditAuth = [];
        // A park officer reads a Legend's attendance; only those who may edit the Legend correct it.
        $this->load_model('Legend');
        if (isset($this->session->user_id) && !$this->Legend->blocks_edit((int)$this->session->user_id, $mundane_id)) {
            $uid = (int)$this->session->user_id;
            $uniqueParkIds = array_unique(array_filter(array_column(
                array_filter($attendance, fn ($a) => (int)($a['EventId'] ?? 0) === 0),
                'ParkId'
            )));
            foreach ($uniqueParkIds as $pid) {
                if (valid_id($pid)) {
                    $parkEditAuth[(int)$pid] = (bool)$this->Authorization->has_authority($uid, AUTH_PARK, (int)$pid, AUTH_EDIT);
                }
            }
        }
        echo json_encode([
            'status'               => 0,
            'attendance'           => $attendance,
            'parkEditAuth'         => $parkEditAuth,
            'canEditAnyAttendance' => !empty(array_filter($parkEditAuth)),
            'total'                => count($attendance),
            'lastClass'            => !empty($attendance[0]['ClassName']) ? $attendance[0]['ClassName'] : '',
        ]);
        exit;
    }

    public function all_dues($p = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $mundane_id = (int)($p ?? 0);
        if (!valid_id($mundane_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid player ID']);
            exit;
        }
        $this->load_model('Player');
        $dues = $this->Player->get_dues($mundane_id, 0, false);
        echo json_encode(['status' => 0, 'dues' => is_array($dues) ? $dues : []]);
        exit;
    }

    public function notes($p = null)
    {
        header('Content-Type: application/json');
        $mundane_id = (int)($p ?? 0);
        if (!valid_id($mundane_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid player ID']);
            exit;
        }
        $this->load_model('Player');
        $notes = $this->Player->get_notes($mundane_id);
        echo json_encode(['status' => 0, 'notes' => is_array($notes) ? $notes : []]);
        exit;
    }

    // GET PlayerAjax/award_info/{awards_id} — the profile's (i) award-info modal.
    // Open to every viewer, anonymous included: AwardProvenance filters for the
    // session user (recs need a login and the profile's own recs gate; court data
    // mirrors the login-free court report, except Court.InternalNote, which is
    // private to the court's managers). The viewer is never taken from input.
    public function award_info($p = null)
    {
        header('Content-Type: application/json');
        $awards_id = (int)preg_replace('/[^0-9]/', '', (string)($p ?? ''));
        if (!valid_id($awards_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid award']);
            exit;
        }
        $viewer = isset($this->session->user_id) ? (int)$this->session->user_id : 0;
        $this->load_model('Award');
        $info = $this->Award->award_provenance($awards_id, $viewer);
        if ($info === null) {
            echo json_encode(['status' => 1, 'error' => 'Award not found']);
            exit;
        }
        // The render route's own gate (where the award was GIVEN, or the recipient),
        // so the modal's View/Print links never open a refusal. Anonymous: false.
        $info['CanPrint'] = false;
        if ($viewer > 0) {
            $this->load_model('Scrollery');
            $info['CanPrint'] = $this->Scrollery->award_is_printable($awards_id, $viewer);
        }
        echo json_encode(['status' => 0, 'info' => $info]);
        exit;
    }

    public function recommendations($p = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $mundane_id = (int)($p ?? 0);
        if (!valid_id($mundane_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid player ID']);
            exit;
        }
        $this->load_model('Reports');
        $recs = $this->Reports->recommended_awards([
            'PlayerId' => $mundane_id, 'KingdomId' => 0, 'ParkId' => 0,
            'IncludeKnights' => 1, 'IncludeMasters' => 1, 'IncludeLadder' => 1, 'LadderMinimum' => 0,
            'RequestedBy' => (int)$this->session->user_id,
            'Token' => $this->session->token,
        ]);
        echo json_encode(['status' => 0, 'recs' => is_array($recs) ? $recs : []]);
        exit;
    }

    public function save_my_email()
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $email = trim($_POST['email'] ?? '');
        if (!strlen($email)) {
            echo json_encode(['status' => 1, 'error' => 'Email address is required.']);
            exit;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['status' => 1, 'error' => 'Please enter a valid email address.']);
            exit;
        }
        $this->load_model('Player');
        $r = $this->Player->save_own_email($email);
        echo json_encode(['status' => (int)($r['Status'] ?? 1), 'error' => $r['Error'] ?? '']);
        exit;
    }

    // ---- Recommendation seconds ----

    public function add_second($p = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $rec_id = (int)($p ?? 0);
        if (!valid_id($rec_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid recommendation']);
            exit;
        }
        $notes = isset($_POST['notes']) ? (string)$_POST['notes'] : '';
        $this->load_model('Player');
        $r = $this->Player->add_second_to_recommendation([
            'Token' => $this->session->token,
            'RecommendationsId' => $rec_id,
            'Notes' => $notes,
        ]);
        $persona = (int)($r['Status'] ?? 1) === 0 ? (string)($r['SupporterPersona'] ?? '') : '';
        echo json_encode(['status' => (int)($r['Status'] ?? 1), 'error' => $r['Error'] ?? '', 'detail' => $r['Detail'] ?? '', 'supporter_persona' => $persona]);
        exit;
    }

    /**
     * Ledger duplicate probe for the Recs Manager's Grant Award path.
     *
     * Reads the recipient's committed awards through the existing model membrane
     * (Model_Player::fetch_player_details) — no SQL here — and applies the same
     * predicate the Court path's private ledger probe uses: a non-repeatable award
     * (ladder or title) already recorded for this kingdomaward at this normalized
     * rank on this exact date. Returns the matching date, or '' when clear.
     *
     * REVOKED ROWS: Player::revoke_award moves the row off the player entirely
     * (mundane_id = 0, stripped_from = the original recipient), so a revoked award is
     * already absent from this seam — 2,797 of the 2,856 revoked rows on the
     * prod-derived DB. The remaining 59 are legacy rows that kept mundane_id with
     * stripped_from = 0; AwardsForPlayer emits no `revoked` key and no other
     * controller-reachable seam exposes them, so those can still produce a stale
     * notice. Harmless here precisely BECAUSE this is advisory: the caller has already
     * committed the grant when it reads this, so a grant -> revoke -> re-grant
     * correction on the same date always goes through. Filtering them exactly needs
     * the court predicate (oa.revoked = 0 OR oa.revoked IS NULL) pushed into the lib
     * query, which is outside this change's file scope.
     */
    private function ledgerDuplicateAwardDate($mundane_id, $kingdomaward_id, $rank, $date)
    {
        $mundane_id      = (int)$mundane_id;
        $kingdomaward_id = (int)$kingdomaward_id;
        $rank            = (int)$rank;
        $date            = trim((string)$date);
        if ($mundane_id <= 0 || $kingdomaward_id <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return '';
        }
        $details = $this->Player->fetch_player_details($mundane_id);
        foreach ((array)($details['Awards'] ?? []) as $a) {
            if ((int)($a['KingdomAwardId'] ?? 0) !== $kingdomaward_id) {
                continue;
            }
            if ((int)($a['Rank'] ?? 0) !== $rank) {
                continue;
            }
            // Custom award (neither ladder nor title) is legitimately repeatable.
            if (empty($a['IsLadder']) && empty($a['IsTitle'])) {
                continue;
            }
            if (trim((string)($a['Date'] ?? '')) === $date) {
                return $date;
            }
        }
        return '';
    }

    public function dismiss_notification($p = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $nid = (int)($_POST['NotificationId'] ?? $p ?? 0);
        if (!valid_id($nid)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid notification']);
            exit;
        }
        $this->load_model('Notification');
        $this->Notification->dismiss($nid, (int)$this->session->user_id);
        echo json_encode(['status' => 0]);
        exit;
    }

    public function dismiss_all_notifications($p = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $this->load_model('Notification');
        $this->Notification->dismiss_all((int)$this->session->user_id);
        echo json_encode(['status' => 0]);
        exit;
    }

    public function edit_second_notes($p = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $sid = (int)($p ?? 0);
        if (!valid_id($sid)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid second']);
            exit;
        }
        $notes = isset($_POST['notes']) ? (string)$_POST['notes'] : '';
        $this->load_model('Player');
        $r = $this->Player->edit_second_notes([
            'Token' => $this->session->token,
            'RecommendationSecondsId' => $sid,
            'Notes' => $notes,
        ]);
        echo json_encode(['status' => (int)($r['Status'] ?? 1), 'error' => $r['Error'] ?? '', 'detail' => $r['Detail'] ?? '']);
        exit;
    }

    public function withdraw_second($p = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $sid = (int)($p ?? 0);
        if (!valid_id($sid)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid second']);
            exit;
        }
        $this->load_model('Player');
        $r = $this->Player->withdraw_second([
            'Token' => $this->session->token,
            'RecommendationSecondsId' => $sid,
        ]);
        echo json_encode(['status' => (int)($r['Status'] ?? 1), 'error' => $r['Error'] ?? '', 'detail' => $r['Detail'] ?? '']);
        exit;
    }

    public function edit_recommendation_reason($p = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $rec_id = (int)($p ?? 0);
        if (!valid_id($rec_id)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid recommendation']);
            exit;
        }
        $reason = isset($_POST['reason']) ? (string)$_POST['reason'] : '';
        $this->load_model('Player');
        $r = $this->Player->edit_award_recommendation_reason([
            'Token' => $this->session->token,
            'RecommendationsId' => $rec_id,
            'Reason' => $reason,
        ]);
        echo json_encode(['status' => (int)($r['Status'] ?? 1), 'error' => $r['Error'] ?? '', 'detail' => $r['Detail'] ?? '']);
        exit;
    }

    public function banner($p = null)
    {
        header('Content-Type: application/json');

        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }

        $params  = explode('/', $p ?? '');
        $mundane_id_target = (int)preg_replace('/[^0-9]/', '', $params[0] ?? '');
        $action  = $params[1] ?? '';

        if (!valid_id($mundane_id_target)) {
            echo json_encode(['status' => 1, 'error' => 'Invalid Player ID.']);
            exit;
        }

        $this->load_model('Banner');
        $this->Banner->handle_ajax(
            'Player',
            $action,
            $mundane_id_target,
            $this->session->token,
            $_POST,
            $_FILES,
        );
    }

    public function dietary_preferences($p = null)
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $mundane_id = (int)($p ?? 0);
        if (!valid_id($mundane_id) || (int)$mundane_id !== (int)$this->session->user_id) {
            echo json_encode(['status' => 1, 'error' => 'Access denied']);
            exit;
        }
        $this->load_model('Player');
        $prefs = $this->Player->get_dietary_preferences($mundane_id);
        echo json_encode(['status' => 0, 'prefs' => $prefs ?: []]);
        exit;
    }

    public function save_dietary_preferences()
    {
        header('Content-Type: application/json');
        if (!isset($this->session->user_id)) {
            echo json_encode(['status' => 5, 'error' => 'Not logged in']);
            exit;
        }
        $mundane_id = (int)$this->session->user_id;
        $data = [
            'IsAnonymous'       => (int)!empty($_POST['IsAnonymous']),
            'NoRestrictions'    => (int)!empty($_POST['NoRestrictions']),
            'DietVegetarian'    => (int)!empty($_POST['DietVegetarian']),
            'DietVegan'         => (int)!empty($_POST['DietVegan']),
            'DietHalal'         => (int)!empty($_POST['DietHalal']),
            'DietKosher'        => (int)!empty($_POST['DietKosher']),
            'DietKeto'          => (int)!empty($_POST['DietKeto']),
            'DietPaleo'         => (int)!empty($_POST['DietPaleo']),
            'RestrictDairy'     => (int)!empty($_POST['RestrictDairy']),
            'RestrictEggs'      => (int)!empty($_POST['RestrictEggs']),
            'RestrictFish'      => (int)!empty($_POST['RestrictFish']),
            'RestrictHoney'     => (int)!empty($_POST['RestrictHoney']),
            'RestrictPoultry'   => (int)!empty($_POST['RestrictPoultry']),
            'RestrictBeef'      => (int)!empty($_POST['RestrictBeef']),
            'RestrictPork'      => (int)!empty($_POST['RestrictPork']),
            'RestrictShellfish' => (int)!empty($_POST['RestrictShellfish']),
            'AllergenMilk'      => max(0, min(2, (int)($_POST['AllergenMilk']      ?? 0))),
            'AllergenEggs'      => max(0, min(2, (int)($_POST['AllergenEggs']      ?? 0))),
            'AllergenFish'      => max(0, min(2, (int)($_POST['AllergenFish']      ?? 0))),
            'AllergenShellfish' => max(0, min(2, (int)($_POST['AllergenShellfish'] ?? 0))),
            'AllergenTreenuts'  => max(0, min(2, (int)($_POST['AllergenTreenuts']  ?? 0))),
            'AllergenPeanuts'   => max(0, min(2, (int)($_POST['AllergenPeanuts']   ?? 0))),
            'AllergenWheat'     => max(0, min(2, (int)($_POST['AllergenWheat']     ?? 0))),
            'AllergenSoy'       => max(0, min(2, (int)($_POST['AllergenSoy']       ?? 0))),
            'AllergenSesame'    => max(0, min(2, (int)($_POST['AllergenSesame']    ?? 0))),
            'AllergenGarlic'    => max(0, min(2, (int)($_POST['AllergenGarlic']    ?? 0))),
            'AllergenGluten'    => max(0, min(2, (int)($_POST['AllergenGluten']    ?? 0))),
            'AllergenOnion'     => max(0, min(2, (int)($_POST['AllergenOnion']     ?? 0))),
            'AllergenMushroom'  => max(0, min(2, (int)($_POST['AllergenMushroom']  ?? 0))),
            'AllergenCorn'      => max(0, min(2, (int)($_POST['AllergenCorn']      ?? 0))),
            'AllergenCoconut'   => max(0, min(2, (int)($_POST['AllergenCoconut']   ?? 0))),
            'AllergenCocoa'       => max(0, min(2, (int)($_POST['AllergenCocoa']       ?? 0))),
            'AllergenNightshades' => max(0, min(2, (int)($_POST['AllergenNightshades'] ?? 0))),
        ];
        $this->load_model('Player');
        $this->Player->save_dietary_preferences($mundane_id, $data);
        echo json_encode(['status' => 0]);
        exit;
    }

}
