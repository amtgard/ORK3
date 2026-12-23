<?php

class Controller_CourtAjax extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Court');
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function jsonOut($data)
    {
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }

    private function requireLogin()
    {
        if (!isset($this->session->user_id)) {
            $this->jsonOut(['status' => 5, 'error' => 'Not logged in']);
        }
        return (int)$this->session->user_id;
    }

    private function requireCourtAuth($court_id)
    {
        $uid   = $this->requireLogin();
        $court = $this->Court->get_court_detail($court_id);
        if (!$court) {
            $this->jsonOut(['status' => 1, 'error' => 'Court not found.']);
        }
        if (!$this->Court->can_manage($uid, $court['KingdomId'], $court['ParkId'])) {
            $this->jsonOut(['status' => 3, 'error' => 'Not authorized.']);
        }
        return [$uid, $court];
    }

    // Refusal copy for a viewer who manages the court but cannot issue from it.
    private function notIssuerMessage(array $court, $action)
    {
        return !empty($court['IsKingdomCourt'])
            ? 'This is a Kingdom Court: only kingdom officers can ' . $action . '.'
            : 'Not authorized.';
    }

    // Scrollery's issuing rule over the court's issuing scope (print preflight and
    // print completion). Managing the court is not enough for a Kingdom Court.
    private function requireScrolleryIssuer($uid, array $court)
    {
        $this->load_model('Scrollery');
        if (!$this->Scrollery->may_issue_for_court($uid, $court)) {
            $this->jsonOut([
                'status' => 3,
                'error'  => !empty($court['IsKingdomCourt'])
                    ? 'Kingdom Court scrolls are printed by kingdom officers.'
                    : 'Not authorized.',
            ]);
        }
    }

    /**
     * A court date is either empty ("undated") or a real calendar date.
     *
     * Not decoration: this value is copied verbatim onto every award the court
     * commits to the permanent record. Under this codebase's non-strict sql_mode
     * a malformed one is stored as '0000-00-00', which is shaped like a date and
     * is truthy — so it survived the commit-time fallback, became the awarded date
     * on players' permanent records, and printed as "December 31, 1969" on the
     * login-free public report. Court::createCourt/updateCourt re-check the same
     * rule so no future caller can bypass this.
     */
    private function validCourtDate($d)
    {
        $d = trim((string)$d);
        if ($d === '') {
            return true;
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
            return false;
        }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    // -----------------------------------------------------------------------
    // create_court
    // POST: KingdomId, ParkId, Name, CourtDate, EventCalendarDetailId
    // -----------------------------------------------------------------------
    public function create_court($p = null)
    {
        $uid = $this->requireLogin();

        $kingdom_id = (int)($_POST['KingdomId'] ?? 0);
        $park_id    = (int)($_POST['ParkId']    ?? 0);

        if (!valid_id($kingdom_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid kingdom.']);
        }

        if (!$this->Court->can_manage($uid, $kingdom_id, $park_id)) {
            $this->jsonOut(['status' => 3, 'error' => 'Not authorized.']);
        }

        $name       = trim($_POST['Name']       ?? '');
        $court_date = trim($_POST['CourtDate']  ?? '');
        $event_cd   = (int)($_POST['EventCalendarDetailId'] ?? 0);

        if (!$name) {
            $this->jsonOut(['status' => 1, 'error' => 'A name is required.']);
        }
        if (!$this->validCourtDate($court_date)) {
            $this->jsonOut(['status' => 1, 'error' => 'That court date is not a real date. Use YYYY-MM-DD, or leave it blank.']);
        }

        $court_id = $this->Court->create_court($kingdom_id, $park_id, $name, $court_date, $event_cd, $uid);
        if (!valid_id($court_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'This court could not be created.']);
        }

        // Optional initial run-vs-plan intent (spec 5.2); defaults to 'run'. The
        // lib rejects anything but run/plan, so an unexpected value is a no-op.
        $mode = ($_POST['Mode'] ?? 'run') === 'plan' ? 'plan' : 'run';
        $this->Court->set_court_mode($court_id, $mode);

        $this->jsonOut(['status' => 0, 'court_id' => $court_id, 'name' => $name, 'mode' => $mode]);
    }

    // -----------------------------------------------------------------------
    // smart_grid_state
    // POST: KingdomId, ParkId, CourtId, Fresh (optional, 1 reads past the rec cache)
    // Recommendation and court-line data for Smart Court on the ladder grid. A
    // court's own scope wins over anything posted. A park's kingdom always comes
    // from the park: canManage passes on either kingdom or park authority alone, and
    // neither a post nor a stored court pairs the two reliably, so a mismatched pair
    // would open another kingdom's lines. The resolved scope is what gets authorized.
    // -----------------------------------------------------------------------
    public function smart_grid_state($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? 0);
        if ($court_id > 0) {
            [$uid, $court] = $this->requireCourtAuth($court_id);
            $kingdom_id = (int)$court['KingdomId'];
            $park_id    = (int)$court['ParkId'];
        } else {
            $uid        = $this->requireLogin();
            $kingdom_id = (int)($_POST['KingdomId'] ?? 0);
            $park_id    = (int)($_POST['ParkId'] ?? 0);
        }
        if ($park_id > 0) {
            $kingdom_id = (int)$this->Court->get_park_kingdom_id($park_id);
        }
        if (!$this->Court->can_manage($uid, $kingdom_id, $park_id)) {
            $this->jsonOut(['status' => 3, 'error' => 'Not authorized.']);
        }

        $fresh = (int)($_POST['Fresh'] ?? 0) === 1;
        $state = $this->Court->get_smart_grid_state($kingdom_id, $park_id, $court_id, $uid, $this->session->token ?? '', $fresh);
        $this->jsonOut(['status' => 0, 'state' => $state]);
    }

    // -----------------------------------------------------------------------
    // update_court_status
    // POST: CourtId, Status
    // -----------------------------------------------------------------------
    public function update_court_status($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? 0);
        [$uid, $court] = $this->requireCourtAuth($court_id);

        $status = trim($_POST['Status'] ?? '');

        // QW#2: a court can ONLY reach 'complete' through finalize_court, which
        // batch-grants staged rows and stamps finalized_at/by. Rejecting 'complete'
        // here removes the bypass that could otherwise leave staged rows orphaned
        // (status='complete' with finalized_at IS NULL). Callers must finalize.
        if ($status === 'complete') {
            $this->jsonOut([
                'status' => 1,
                'error'  => 'A court is completed by finalizing its staged grants. Use "Complete Court", which records all staged awards and then marks the court complete.',
            ]);
        }

        $allowed = ['draft', 'published'];
        if (!in_array($status, $allowed)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid status.']);
        }

        // Leaving draft sets the run-vs-plan mode (spec 5.2); only run/plan are honored.
        if ($status === 'published') {
            $mode = ($_POST['Mode'] ?? 'run') === 'plan' ? 'plan' : 'run';
            $this->Court->set_court_mode($court_id, $mode);

            // Recording court is the Prime Minister's responsibility under Corpora
            // (spec 0.7). Resolve and store a recorder the first time this court is
            // published; a court returned to draft and republished, or one whose
            // recorder was set manually, is left alone by the empty() guard.
            if (empty($court['RecorderMundaneId'])) {
                [$scopeType, $scopeId] = $this->Court->issuing_scope($court);
                $recorder = $this->Court->get_default_recorder(
                    $court['KingdomId'],
                    $scopeType === 'park' ? $scopeId : 0
                );
                if ($recorder <= 0) {
                    $recorder = $uid;
                }
                $this->Court->update_court($court_id, ['RecorderMundaneId' => $recorder]);
            }

            // Freeze the Crown that will confer these honors. ork_officer is
            // replaced in place and keeps no history, so a court recorded after a
            // Coronation would otherwise credit the incoming monarch on every
            // line. First write wins; a republish leaves the original alone.
            $this->Court->snapshot_court_givers($court_id);
        }

        $this->Court->update_court_status($court_id, $status);
        $this->jsonOut(['status' => 0, 'new_status' => $status]);
    }

    // -----------------------------------------------------------------------
    // mark_printed
    // POST: CourtId
    // -----------------------------------------------------------------------
    public function mark_printed($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? 0);
        if (!valid_id($court_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid court.']);
        }

        $this->requireCourtAuth($court_id);

        if (!$this->Court->mark_court_printed($court_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Could not record the print.']);
        }

        $this->jsonOut(['status' => 0]);
    }

    // -----------------------------------------------------------------------
    // update_court
    // POST: CourtId, Name (opt), CourtDate (opt), EventCalendarDetailId (opt),
    //       RecorderMundaneId (opt), Grantor (opt; Court::resolveGrantor choice)
    //       — only the keys present are written.
    // -----------------------------------------------------------------------
    public function update_court($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? 0);
        if (!valid_id($court_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid court.']);
        }

        [$uid, $court] = $this->requireCourtAuth($court_id);

        // Partial: only the keys the client actually sent are written.
        $fields = [];
        foreach (['Name', 'CourtDate', 'EventCalendarDetailId', 'RecorderMundaneId', 'IssuedBy', 'Grantor'] as $key) {
            if (array_key_exists($key, $_POST)) {
                $fields[$key] = $_POST[$key];
            }
        }

        if (!$fields) {
            $this->jsonOut(['status' => 1, 'error' => 'Nothing to update.']);
        }

        // Only the kingdom may put awards in the kingdom's name, so managing the park
        // is not enough. A kingdom's own court has no park to issue from.
        if (array_key_exists('IssuedBy', $fields)) {
            if (!in_array($fields['IssuedBy'], ['local', 'kingdom'], true) || (int)$court['ParkId'] === 0) {
                $this->jsonOut(['status' => 1, 'error' => 'That court type cannot be set on this court.']);
            }
            if (!$this->Court->can_set_issued_by($uid, $court)) {
                $this->jsonOut(['status' => 1, 'error' => 'Only kingdom officers can change whether this is a Kingdom Court.']);
            }
        }

        if (array_key_exists('Grantor', $fields)) {
            if (array_key_exists('IssuedBy', $fields)) {
                $this->jsonOut(['status' => 1, 'error' => 'Save the court type first, then choose the grantor.']);
            }
            $this->requireGrantor($court_id, $fields['Grantor']);
        }

        if (array_key_exists('CourtDate', $fields) && !$this->validCourtDate($fields['CourtDate'])) {
            $this->jsonOut(['status' => 1, 'error' => 'That court date is not a real date. Use YYYY-MM-DD, or leave it blank.']);
        }

        // Spec 0.7: recording a court is an officer duty, so the recorder must
        // be someone who could manage this court themselves. Without this, any
        // player id at all could be parked in recorder_mundane_id — and that
        // person then receives the "not recorded yet" notifications for a court
        // they have no access to open. A zero clears the recorder, which the
        // publish-time default re-fills, so only a non-zero id is checked.
        $recorder = (int)($fields['RecorderMundaneId'] ?? 0);
        // Over the issuing scope: recording is granting, which a Kingdom Court's
        // host-park officers cannot do (grant_award / finalize_court).
        if ($recorder > 0 && !$this->Court->can_issue_for_court($recorder, $court)) {
            $this->jsonOut([
                'status' => 1,
                'error'  => 'That player cannot be the recorder for this court. The recorder has to be an officer '
                    . (!empty($court['IsKingdomCourt'])
                        ? 'of the kingdom, since this is a Kingdom Court — usually the kingdom Prime Minister, or the Monarch or Regent. '
                        : 'who can manage courts here — usually the Prime Minister, or a Monarch or Regent. ')
                    . 'Pick one of those officers, or ask your Prime Minister to record this court.',
            ]);
        }

        if (!$this->Court->update_court($court_id, $fields)) {
            $this->jsonOut(['status' => 1, 'error' => 'This court could not be updated. A completed court cannot be edited.']);
        }

        $this->jsonOut([
            'status'          => 0,
            'heldBeforeToday' => !empty($this->Court->get_court_detail($court_id)['HeldBeforeToday']),
            'giver_options'   => $this->Court->get_court_giver_options($court_id),
        ]);
    }

    /** Refuse a grantor choice Court would refuse, saying why; else its giver entry ([] = automatic). */
    private function requireGrantor($court_id, $choice)
    {
        $grantor = $this->Court->resolve_grantor($court_id, $choice);
        if ($grantor === null) {
            $this->jsonOut(['status' => 1, 'error' => 'That grantor could not be set. The office may have changed hands, or the player is a Legend and this court has not been held yet. Reload and choose again.']);
        }
        return $grantor;
    }

    // -----------------------------------------------------------------------
    // add_award
    // POST: CourtId, MundaneId, KingdomAwardId, Rank, RecommendationsId (opt),
    //       PassToLocal, Notes
    // -----------------------------------------------------------------------
    public function add_award($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? 0);
        [$uid, $court] = $this->requireCourtAuth($court_id);

        // INTERIM GATE. A completed court is finalized: Edit Details, Record Court
        // and Return to Planning are all closed off, and nothing in the UI can
        // surface a line added afterwards — it inserts as 'planned' and sits there
        // forever, invisible to the public report and to finalize alike. Refuse the
        // write rather than accept one that can never be seen or undone.
        // FOLLOW-UP: an explicit, AUDITED amend path (a late line committed
        // directly through commitStagedAward, and a 'given' line voided by
        // revoking its ork_awards row, both stamped with who and when) is the real
        // answer here. That is a product decision, not something to improvise.
        if ($court['Status'] === 'complete') {
            $this->jsonOut([
                'status' => 1,
                'error'  => 'This court is complete. Awards can no longer be added to it — record the honor from the recipient\'s profile, or on the next court.',
            ]);
        }

        $mundane_id      = (int)($_POST['MundaneId']         ?? 0);
        $kingdomaward_id = (int)($_POST['KingdomAwardId']    ?? 0);
        $rank            = (int)($_POST['Rank']               ?? 0);
        $rec_id          = (int)($_POST['RecommendationsId'] ?? 0);
        $pass_to_local   = (int)($_POST['PassToLocal']       ?? 0) ? 1 : 0;
        $notes           = trim($_POST['Notes']               ?? '');
        $public_comment  = trim($_POST['PublicComment']       ?? '');

        if (!valid_id($mundane_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Recipient required.']);
        }
        if (!valid_id($kingdomaward_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Award required.']);
        }

        // The lib enforces object-level auth: the kingdomaward must belong to this
        // court's own kingdom (else an officer could attach another kingdom's id),
        // and a recommendation must be about this recipient and, when Monarchy
        // Only, visible to this caller.
        $award = $this->Court->add_award(
            $court_id,
            (int)$court['KingdomId'],
            $mundane_id,
            $kingdomaward_id,
            $rank,
            $rec_id,
            $pass_to_local,
            $notes,
            $public_comment,
            true,
            $uid
        );
        if ($award === false && $rec_id > 0 && !$this->Court->can_use_rec_for_line($rec_id, $mundane_id, $uid)) {
            // One message for "not this player's rec" and "a hidden rec you cannot
            // see", so the answer never reveals that a hidden rec exists.
            $this->jsonOut(['status' => 1, 'error' => 'That recommendation cannot be added to this court.']);
        }
        if ($award === false) {
            // The usual cause is not a mistake by the officer: the pending list is
            // scoped to players in this kingdom, but a player who transferred carries
            // their old kingdom's open recommendations with them, and those name a
            // kingdomaward this court cannot grant. Say so, rather than leaving the
            // officer to wonder which of their picks was wrong.
            $this->jsonOut([
                'status' => 1,
                'error'  => 'That award belongs to a different kingdom, so it cannot be added to this court. '
                          . 'This usually means the player was recommended in another kingdom before transferring here.',
            ]);
        }

        // The planner builds the new row from this payload, so it carries the same
        // ScrolleryPrintable flag as the page render and the heartbeat.
        $this->load_model('Scrollery');
        $award = $this->Scrollery->flag_printable_court_lines([$award], (int)$court['KingdomId'])[0];

        $this->jsonOut(['status' => 0, 'award' => $award]);
    }

    // -----------------------------------------------------------------------
    // remove_award
    // POST: CourtAwardId
    // -----------------------------------------------------------------------
    public function remove_award($p = null)
    {
        $court_award_id = (int)($_POST['CourtAwardId'] ?? 0);
        if (!valid_id($court_award_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid award.']);
        }

        // Look up court_id for auth
        $court_id = $this->Court->get_court_award_court_id($court_award_id);
        if (!$court_id) {
            $this->jsonOut(['status' => 1, 'error' => 'Award not found.']);
        }

        $this->requireCourtAuth($court_id);

        // QW#5: removeAward refuses to hard-DELETE a committed ('given') row, so a
        // finalized grant's audit trace can't be destroyed. false => already granted.
        if (!$this->Court->remove_award($court_award_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Cannot remove a granted award.']);
        }

        $this->jsonOut(['status' => 0]);
    }

    // -----------------------------------------------------------------------
    // move_award
    // POST: CourtAwardId, TargetCourtId
    // Move an open (planned/announced) line to another court of the same kingdom.
    // The caller must be able to manage BOTH courts.
    // -----------------------------------------------------------------------
    public function move_award($p = null)
    {
        $court_award_id  = (int)($_POST['CourtAwardId'] ?? 0);
        $target_court_id = (int)($_POST['TargetCourtId'] ?? 0);
        if (!valid_id($court_award_id) || !valid_id($target_court_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid award or court.']);
        }
        $source_court_id = $this->Court->get_court_award_court_id($court_award_id);
        if (!$source_court_id) {
            $this->jsonOut(['status' => 1, 'error' => 'Award not found.']);
        }
        list(, $source) = $this->requireCourtAuth($source_court_id);
        list(, $target) = $this->requireCourtAuth($target_court_id);
        if ((int)$source['KingdomId'] !== (int)$target['KingdomId']) {
            $this->jsonOut(['status' => 1, 'error' => 'An award can only move to a court in the same kingdom.']);
        }

        $res = $this->Court->move_award($court_award_id, $target_court_id);
        if (empty($res['ok'])) {
            $this->jsonOut(['status' => 1, 'error' => $res['error'] ?? 'Could not move the award.']);
        }
        $this->jsonOut(['status' => 0, 'targetName' => $target['Name']]);
    }

    // -----------------------------------------------------------------------
    // pass_award_to_local
    // POST: CourtAwardId
    // Kingdom/principality-side action: hand a rec-backed award down to the
    // recipient's local park (sets recommendations.passed_to_local via the shared
    // pipe) and remove it from this court. Pipe runs first; delete only on success.
    // -----------------------------------------------------------------------
    public function pass_award_to_local($p = null)
    {
        $court_award_id = (int)($_POST['CourtAwardId'] ?? 0);
        if (!valid_id($court_award_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid award.']);
        }

        $info = $this->Court->get_court_award_for_pass($court_award_id);
        if (!$info) {
            $this->jsonOut(['status' => 1, 'error' => 'Award not found.']);
        }
        $court_id = $info['court_id'];
        $rec_id   = $info['recommendations_id'];

        $this->requireCourtAuth($court_id);

        if (!$rec_id) {
            $this->jsonOut(['status' => 1, 'error' => 'This award is not from a recommendation, so it cannot be passed to local.']);
        }

        // Refuse BEFORE the passed_to_local write, not after. This endpoint marks
        // the recommendation as deferred to the local park and only then calls
        // remove_award — and remove_award is the only step guarded against a
        // committed row. On an already-granted line the officer got "already
        // granted and cannot be removed" while the recommendation stayed durably,
        // wrongly flagged as passed down, with no rollback. A resolved line has
        // nothing to hand to the park: the honor was already conferred, skipped,
        // or is mid-commit.
        $ca_status = (string)($info['status'] ?? '');
        if (in_array($ca_status, ['given', 'staged', 'cancelled'], true)) {
            $this->jsonOut([
                'status' => 1,
                'error'  => $ca_status === 'given'
                    ? 'This award was already granted, so it cannot be passed to the local park.'
                    : 'This award is already resolved on this court, so it cannot be passed to the local park.',
            ]);
        }

        $this->load_model('Player');
        $res = $this->Player->set_recommendation_passed_to_local([
            'Token'             => $this->session->token,
            'RecommendationsId' => $rec_id,
            'Passed'            => 1,
        ]);
        if (($res['Status'] ?? 1) != 0) {
            $this->jsonOut(['status' => 3, 'error' => 'Could not pass this award to local: ' . ($res['Error'] ?? 'Not authorized.')]);
        }

        // QW#5: never hard-DELETE a committed ('given') row. false => already granted.
        if (!$this->Court->remove_award($court_award_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'This award was already granted and cannot be removed from the court.']);
        }

        $this->jsonOut(['status' => 0]);
    }

    // -----------------------------------------------------------------------
    // Status-only update (no field clobbering, unlike update_award). Used by the
    // Recommendations Manager's Grant Now flow to mark an already-on-court award
    // 'given' when the officer chooses "Grant & Leave on Court", which prevents a
    // later double-grant at court (grant_award guards against re-granting 'given').
    public function set_award_status($p = null)
    {
        $court_award_id = (int)($_POST['CourtAwardId'] ?? 0);
        $status         = trim($_POST['Status'] ?? '');
        // Neither 'given' nor 'staged' is client-settable.
        //
        // 'staged' because setAwardStatus() writes the status column and nothing else,
        // so it can move a row into the commit set WITHOUT the giver/rank/citation
        // capture that stageAward() performs. Combined with an earlier un-stage that
        // left stale values behind, that let finalize commit a giver the officer had
        // already withdrawn. Staging happens only through grant_award/bulk_record_grants.
        //
        // 'given' is deliberately NOT client-settable. setAwardStatus() only writes
        // the status column — it never links award_id — so a POST of Status=given
        // would produce `status='given' AND award_id IS NULL`, the one state the
        // grant-safety spec forbids outright. That row is then invisible to finalize
        // (getStagedAwards selects status='staged' only), so the recipient never gets
        // the ork_awards row, and setAwardStatus's own `AND status != 'given'` guard
        // means nothing can move it back. A line reaches 'given' only through
        // commitStagedAward() or reconcileGrantForRecommendation(), both of which
        // link the real awards id in the same statement.
        $allowed        = ['planned', 'announced', 'cancelled'];
        if (!valid_id($court_award_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid award.']);
        }
        if (!in_array($status, $allowed)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid status.']);
        }

        $court_id = $this->Court->get_court_award_court_id($court_award_id);
        if (!$court_id) {
            $this->jsonOut(['status' => 1, 'error' => 'Award not found.']);
        }

        $this->requireCourtAuth($court_id);

        // S5 optimistic lock: honor the client's row_version token when supplied.
        $expectedRowVersion = (isset($_POST['RowVersion']) && $_POST['RowVersion'] !== '')
            ? (int)$_POST['RowVersion'] : null;

        // QW#5: setAwardStatus refuses a committed ('given') row and returns false.
        if (!$this->Court->set_award_status($court_award_id, $status, $expectedRowVersion)) {
            if ($expectedRowVersion !== null) {
                // status 9 = optimistic-lock conflict (see update_award); the token
                // was stale (or the row is now given). Non-destructive reload.
                $this->jsonOut(['status' => 9, 'stale' => true, 'message' => 'This row changed — reload.']);
            }
            $this->jsonOut(['status' => 1, 'error' => 'This award was already granted and can no longer change status.']);
        }

        $this->jsonOut(['status' => 0, 'award_status' => $status]);
    }

    // -----------------------------------------------------------------------
    // update_award
    // POST: CourtAwardId, Notes, PublicComment, PublicCommentCleared,
    //       PassToLocal, ScrollMakerId, Grantor, RowVersion (opt). Field edits only — never status (QW#4).
    //       Regalia is saved by the regalia_item_* actions below.
    // -----------------------------------------------------------------------
    public function update_award($p = null)
    {
        $court_award_id = (int)($_POST['CourtAwardId'] ?? 0);
        if (!valid_id($court_award_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid award.']);
        }

        $court_id = $this->Court->get_court_award_court_id($court_award_id);
        if (!$court_id) {
            $this->jsonOut(['status' => 1, 'error' => 'Award not found.']);
        }

        [$uid] = $this->requireCourtAuth($court_id);

        // PARTIAL by design (spec 0.6): only keys present in $_POST are written —
        // an omitted key now means "leave that column alone", never "clear it".
        $fields = [];
        if (array_key_exists('Notes', $_POST)) {
            $fields['Notes'] = trim((string)$_POST['Notes']);
        }
        if (array_key_exists('PublicComment', $_POST)) {
            $fields['PublicComment'] = trim((string)$_POST['PublicComment']);
        }
        if (array_key_exists('PublicCommentCleared', $_POST)) {
            // The editor's "(Clear)" marker. Persisting the officer's explicit
            // intent is what lets commitStagedAward tell "blank because cleared"
            // (publish nothing) from "blank because untouched" (inherit the
            // recommendation's reason, as it always has).
            $fields['PublicCommentCleared'] = (int)$_POST['PublicCommentCleared'] ? 1 : 0;
        }
        if (array_key_exists('PassToLocal', $_POST)) {
            $fields['PassToLocal'] = (int)$_POST['PassToLocal'] ? 1 : 0;
        }
        if (array_key_exists('ScrollMakerId', $_POST)) {
            $fields['ScrollMakerId'] = (int)$_POST['ScrollMakerId'];
        }
        // Only a page from before regalia was a list of pieces still sends this, on
        // every save. Unchanged, it is ignored. Changed, nothing is saved: status 1,
        // because status 9 would make that page refresh and send it again for ever.
        if (array_key_exists('RegaliaMakerId', $_POST)
            && (int)$_POST['RegaliaMakerId'] !== $this->Court->get_court_award_regalia_maker($court_award_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'This page is out of date. Reload it to change regalia.']);
        }
        if (array_key_exists('Grantor', $_POST)) {
            $fields['Grantor'] = trim((string)$_POST['Grantor']);
            $this->requireGrantor($court_id, $fields['Grantor']);
        }

        if (!$fields) {
            $this->jsonOut(['status' => 1, 'error' => 'Nothing to update.']);
        }

        // A hidden rec's reason is never a citation. Its own honest answer, not the
        // reload status: reloading would never make this text acceptable.
        if (array_key_exists('PublicComment', $fields)
            && $this->Court->is_hidden_rec_citation($court_award_id, $fields['PublicComment'])) {
            $this->jsonOut(['status' => 1, 'hidden_citation' => true, 'error' => $this->Court->hidden_citation_message()]);
        }

        // QW#4: update_award writes editable FIELDS only — NEVER status. Lifecycle
        // moves solely through stage/unstage/skip/set-status/commit, so a stale
        // field-save can no longer drag a row's status backward.
        // S5 optimistic lock: honor the client's row_version token when supplied.
        $expectedRowVersion = (isset($_POST['RowVersion']) && $_POST['RowVersion'] !== '')
            ? (int)$_POST['RowVersion'] : null;

        // The write and the maker rule (a maker assigned to a Pending scroll makes it
        // Assigned; cleared from an Assigned one, Pending) are one domain call. When
        // the rule moves the status, the answer carries it and the line's new RowVersion.
        $result = $this->Court->update_award_with_maker_rule($court_award_id, $fields, $expectedRowVersion);
        if (!$result['ok'] && $expectedRowVersion !== null) {
            // status 9 = optimistic-lock conflict: the client's row_version was stale.
            // Non-destructive "this row changed — reload" toast.
            $this->jsonOut(['status' => 9, 'stale' => true, 'message' => 'This row changed — reload.']);
        }
        if (!$result['ok']) {
            // No token supplied but the guarded UPDATE still matched 0 rows — the row
            // is gone or otherwise unwritable. Never report a no-op as success.
            $this->jsonOut(['status' => 1, 'error' => 'This award could not be updated — it may have changed. Reload.']);
        }

        $this->jsonOut(array_merge(['status' => 0], $fields, $result['tracking'] ?? []));
    }

    // -----------------------------------------------------------------------
    // Court notes — non-award line items on the running order (announcements,
    // officer changeover). They share the order with awards but are never part
    // of the grant pipeline. All three writes are refused on a completed court,
    // like every other edit to its running order.
    // -----------------------------------------------------------------------
    private function requireNoteAuth()
    {
        $court_note_id = (int)($_POST['CourtNoteId'] ?? 0);
        $court_id      = valid_id($court_note_id) ? $this->Court->get_court_note_court_id($court_note_id) : 0;
        if (!$court_id) {
            $this->jsonOut(['status' => 1, 'error' => 'Note not found.']);
        }
        [, $court] = $this->requireCourtAuth($court_id);
        $this->refuseNoteOnCompleteCourt($court);
        return $court_note_id;
    }

    private function refuseNoteOnCompleteCourt($court)
    {
        if ($court['Status'] === 'complete') {
            $this->jsonOut([
                'status' => 1,
                'error'  => 'This court is complete. Its running order can no longer be changed.',
            ]);
        }
    }

    /**
     * A note's associated people from POST People: a comma-separated list of mundane
     * ids. null when the field was not sent at all (an older page), so an edit from
     * it leaves the people alone; [] when it was sent empty, which clears them.
     */
    private function postedNotePeople(): ?array
    {
        if (!isset($_POST['People'])) {
            return null;
        }
        $ids = [];
        foreach (explode(',', (string)$_POST['People']) as $id) {
            $id = (int)trim($id);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    // -----------------------------------------------------------------------
    // add_note
    // POST: CourtId, Title, Details (opt), Position ('top' | 'bottom'),
    //       People (opt, comma-separated mundane ids)
    // -----------------------------------------------------------------------
    public function add_note($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? 0);
        [$uid, $court] = $this->requireCourtAuth($court_id);
        $this->refuseNoteOnCompleteCourt($court);

        $note = $this->Court->add_note(
            $court_id,
            $_POST['Title'] ?? '',
            $_POST['Details'] ?? '',
            ($_POST['Position'] ?? '') === 'top' ? 'top' : 'bottom',
            $uid,
            $this->postedNotePeople() ?? []
        );
        if ($note === false) {
            $this->jsonOut(['status' => 1, 'error' => 'A note needs a title.']);
        }

        $this->jsonOut(['status' => 0, 'note' => $note]);
    }

    // -----------------------------------------------------------------------
    // update_note
    // POST: CourtNoteId, Title, Details, People (opt, comma-separated mundane ids)
    // -----------------------------------------------------------------------
    public function update_note($p = null)
    {
        $court_note_id = $this->requireNoteAuth();

        if (!$this->Court->update_note($court_note_id, $_POST['Title'] ?? '', $_POST['Details'] ?? '', $this->postedNotePeople())) {
            $this->jsonOut(['status' => 1, 'error' => 'A note needs a title.']);
        }

        $this->jsonOut(['status' => 0]);
    }

    // -----------------------------------------------------------------------
    // remove_note
    // POST: CourtNoteId
    // -----------------------------------------------------------------------
    public function remove_note($p = null)
    {
        $court_note_id = $this->requireNoteAuth();
        $this->Court->remove_note($court_note_id);
        $this->jsonOut(['status' => 0]);
    }

    // -----------------------------------------------------------------------
    // reorder_awards
    // POST: CourtId, Order (JSON array, display order: an integer is a
    //       court_award_id, a string 'n<id>' is a court_note_id)
    // -----------------------------------------------------------------------
    public function reorder_awards($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? 0);
        [, $court] = $this->requireCourtAuth($court_id);

        // INTERIM GATE. Reorder had no status check at all, so a completed court's
        // rows could still be resorted — silently changing the running order shown
        // on the login-free public Court Report for a ceremony that already
        // happened. reorderAwards additionally refuses to move any 'given' row.
        // FOLLOW-UP: the audited amend path described on add_award above is where
        // a legitimate post-finalize correction belongs.
        if ($court['Status'] === 'complete') {
            $this->jsonOut([
                'status' => 1,
                'error'  => 'This court is complete. Its running order is the public record of a ceremony that has already happened and can no longer be changed.',
            ]);
        }

        $order = json_decode($_POST['Order'] ?? '[]', true);
        if (!is_array($order)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid order.']);
        }

        $this->Court->reorder_awards($court_id, $order);
        $this->jsonOut(['status' => 0]);
    }

    // -----------------------------------------------------------------------
    // add_artisan
    // POST: CourtAwardId, MundaneId, Contribution
    // -----------------------------------------------------------------------
    public function add_artisan($p = null)
    {
        $court_award_id = (int)($_POST['CourtAwardId'] ?? 0);
        if (!valid_id($court_award_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid award.']);
        }

        $court_id = $this->Court->get_court_award_court_id($court_award_id);
        if (!$court_id) {
            $this->jsonOut(['status' => 1, 'error' => 'Award not found.']);
        }
        $this->requireCourtAuth($court_id);

        $mundane_id   = (int)($_POST['MundaneId']    ?? 0);
        $contribution = trim($_POST['Contribution']  ?? '');
        if (!valid_id($mundane_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Artisan required.']);
        }

        $artisan = $this->Court->add_artisan($court_award_id, $mundane_id, $contribution);

        $this->jsonOut(['status' => 0, 'artisan' => $artisan]);
    }

    // -----------------------------------------------------------------------
    // remove_artisan
    // POST: CourtAwardArtisanId
    // -----------------------------------------------------------------------
    public function remove_artisan($p = null)
    {
        $artisan_id = (int)($_POST['CourtAwardArtisanId'] ?? 0);
        if (!valid_id($artisan_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid artisan.']);
        }

        $court_id = $this->Court->get_artisan_court_id($artisan_id);
        if ($court_id === null) {
            $this->jsonOut(['status' => 1, 'error' => 'Artisan not found.']);
        }
        $this->requireCourtAuth((int)$court_id);

        $this->Court->remove_artisan($artisan_id);

        $this->jsonOut(['status' => 0]);
    }
    // -----------------------------------------------------------------------
    // grant_award  (STAGE — spec 5.1/7)
    // Granting at court now *stages* the row: captures giver/citation/rank and
    // marks it 'staged'. It does NOT touch the permanent player record — that
    // commit happens once, in finalize_court. No AddAward, no rec-cluster resolve
    // here (both move to finalize).
    // POST: CourtAwardId, GivenById (mundane_id of the giver), PublicComment, Rank
    // -----------------------------------------------------------------------
    public function grant_award($p = null)
    {
        $court_award_id = (int)($_POST['CourtAwardId'] ?? 0);
        if (!valid_id($court_award_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid award.']);
        }

        $ca = $this->Court->get_court_award_for_grant($court_award_id);
        if (!$ca) {
            $this->jsonOut(['status' => 1, 'error' => 'Award not found.']);
        }

        $uid = $this->requireLogin();
        // Over the ISSUING scope: a Kingdom Court held at a park grants in the
        // kingdom's name, so its host-park officers may not grant there.
        if (!$this->Court->can_issue_for_court($uid, $ca)) {
            $this->jsonOut(['status' => 3, 'error' => $this->notIssuerMessage($ca, 'grant its awards')]);
        }

        if ($ca['CourtStatus'] !== 'published') {
            $this->jsonOut(['status' => 1, 'error' => 'Court must be published to grant awards.']);
        }

        $given_by_id    = (int)($_POST['GivenById'] ?? 0);
        $public_comment = trim($_POST['PublicComment'] ?? '');
        $rank           = (int)($_POST['Rank'] ?? $ca['Rank']);

        // A hidden rec's reason is never a citation (see update_award).
        if ($this->Court->is_hidden_rec_citation($court_award_id, $public_comment)) {
            $this->jsonOut(['status' => 1, 'hidden_citation' => true, 'error' => $this->Court->hidden_citation_message()]);
        }

        // S5 optimistic lock: honor the client's row_version token when supplied.
        $expectedRowVersion = (isset($_POST['RowVersion']) && $_POST['RowVersion'] !== '')
            ? (int)$_POST['RowVersion'] : null;

        // Atomic stage: won't touch a row already given/cancelled/staged, so a
        // double-submit can't double-stage. Loser gets "already resolved" (or, with
        // a token present, status 9 — the two-officers-same-printout case).
        if (!$this->Court->stage_award($court_award_id, $given_by_id, $public_comment, $rank, $expectedRowVersion)) {
            if ($expectedRowVersion !== null) {
                $this->jsonOut(['status' => 9, 'stale' => true, 'message' => 'This row changed — reload.']);
            }
            $this->jsonOut(['status' => 1, 'error' => 'Award already resolved.']);
        }

        $court_id = $this->Court->get_court_award_court_id($court_award_id);
        $this->jsonOut([
            'status'       => 0,
            'award_status' => 'staged',
            'staged_count' => $this->Court->count_staged_awards($court_id),
        ]);
    }

    // -----------------------------------------------------------------------
    // unstage_award  (UNDO a stage — spec 6.3)
    // 'staged' -> 'planned'. Free; no player-record trace to reverse.
    // POST: CourtAwardId
    // -----------------------------------------------------------------------
    public function unstage_award($p = null)
    {
        $court_award_id = (int)($_POST['CourtAwardId'] ?? 0);
        if (!valid_id($court_award_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid award.']);
        }

        $court_id = $this->Court->get_court_award_court_id($court_award_id);
        if (!$court_id) {
            $this->jsonOut(['status' => 1, 'error' => 'Award not found.']);
        }

        [$uid, $court] = $this->requireCourtAuth($court_id);

        if ($court['Status'] !== 'published') {
            $this->jsonOut(['status' => 1, 'error' => 'Court must be published to un-stage awards.']);
        }

        // S5 optimistic lock: honor the client's row_version token when supplied.
        $expectedRowVersion = (isset($_POST['RowVersion']) && $_POST['RowVersion'] !== '')
            ? (int)$_POST['RowVersion'] : null;

        // Fix round 1 / Finding 2: unstageAward's WHERE guards on status = 'staged',
        // so a row a concurrent skip already moved to 'cancelled' (or a stale token)
        // matches nothing — false => not actually unstaged. Report that honestly
        // instead of synthesizing 'planned' the database doesn't hold.
        if (!$this->Court->unstage_award($court_award_id, $expectedRowVersion)) {
            if ($expectedRowVersion !== null) {
                // status 9 = optimistic-lock conflict; non-destructive reload.
                $this->jsonOut(['status' => 9, 'stale' => true, 'message' => 'This row changed — reload.']);
            }
            $this->jsonOut(['status' => 1, 'error' => 'This award is no longer staged and cannot be undone.']);
        }

        $this->jsonOut([
            'status'       => 0,
            'award_status' => 'planned',
            'staged_count' => $this->Court->count_staged_awards($court_id),
        ]);
    }

    // -----------------------------------------------------------------------
    // finalize_court  (THE single commit gate — spec 5.3 / 6.6)
    // Commits every 'staged' row on the court to the permanent player record via
    // add_player_award (using the captured giver), flips each to 'given', and — if
    // all succeed — completes the court with finalized_at/by. Idempotent: rows that
    // fail stay 'staged' so finalize can be re-run; already-'given' rows are ignored.
    // POST: CourtId, SkipRemaining (0/1)
    // -----------------------------------------------------------------------
    public function finalize_court($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? 0);
        [$uid, $court] = $this->requireCourtAuth($court_id);
        // Finalize writes the permanent record in the issuing body's name.
        if (!$this->Court->can_issue_for_court($uid, $court)) {
            $this->jsonOut(['status' => 3, 'error' => $this->notIssuerMessage($court, 'finalize it')]);
        }

        if ($court['Status'] !== 'published') {
            $this->jsonOut(['status' => 1, 'error' => 'Court must be published to finalize.']);
        }

        // Complete-court "Skip Remaining" path (spec 6.6): cancel every still-
        // unresolved row first, then finalize the staged ones.
        if ((int)($_POST['SkipRemaining'] ?? 0) === 1) {
            $this->Court->cancel_unresolved($court_id);
        }

        $this->load_model('Player');

        $staged    = $this->Court->get_staged_awards($court_id, $uid);
        $committed = 0;
        $failed    = [];
        // Second line of defence against committing one honor twice. addAward now
        // collapses sibling recommendations onto a single court line, but a court
        // planned before that fix — or two lines built by different routes — can still
        // carry the same (recipient, award, rank) twice. $staged is read once up
        // front, so the post-commit cluster resolve cannot stop the duplicate: it
        // soft-deletes the recommendations, not the already-loaded court line. Track
        // what this run has committed and cancel any later line for the same honor.
        $committedClusters = [];
        $duplicates        = [];
        // The event is a property of the COURT, so resolve it ONCE rather than
        // paying the identical lookup inside every commit.
        $event_id = $this->Court->get_event_id_from_calendar_detail(
            (int)($staged[0]['EventCalendarDetailId'] ?? 0)
        );
        // Recommendation-cluster resolves are collected here and run in one pass
        // AFTER the commit loop. Each is several queries plus notification writes,
        // and clusters repeat across sibling lines — running them inline made a
        // large court's finalize a timeout risk for work that is best-effort
        // cleanup, not part of the grant.
        $clusterResolves = [];

        foreach ($staged as $row) {
            $clusterKey = (int)$row['MundaneId'] . ':' . (int)$row['KingdomAwardId'] . ':' . (int)$row['Rank'];
            if (isset($committedClusters[$clusterKey])) {
                // Already committed under a sibling line in this same finalize. Cancel
                // rather than leave it staged, or it would simply commit on the next
                // finalize and produce the duplicate a run later.
                $this->Court->skip_award($row['CourtAwardId']);
                $duplicates[] = [
                    'court_award_id' => $row['CourtAwardId'],
                    'granted_as'     => $committedClusters[$clusterKey],
                ];
                continue;
            }

            // S1 single idempotent commit sink. commitStagedAward owns the whole
            // per-row flow: atomic claim 'staged'->'given' (court-line identity IS
            // the idempotency key), throw-safe AddAward, revert-on-failure, and
            // linking award_id from the RETURNED insert id (no date heuristic). The
            // giver backstop now lives inside it, so a double-click / concurrent
            // finalize is a safe no-op.
            // 'Row' and 'EventId' let the commit reuse what this loop already
            // bulk-loaded instead of re-fetching it per line; it still re-reads
            // the only fields that can change while a line sits 'staged'.
            $res = $this->Court->commit_staged_award(
                $row['CourtAwardId'],
                [
                    'Token'   => $this->session->token,
                    'Row'     => $row,
                    'EventId' => $event_id,
                ]
            );

            if ($res['status'] === 'ok') {
                $committed++;
                $committedClusters[$clusterKey] = $res['court_award_id'] ?? $row['CourtAwardId'];

                // Best-effort rec-cluster resolve: soft-delete parallel recs + notify
                // advocates. Fed from the committed row; never fails finalize.
                // Queued (deduped by cluster) and run after the commit loop.
                $crow = $res['row'];
                $clusterResolves[$clusterKey] = [
                    'MundaneId'      => $crow['MundaneId'],
                    'KingdomAwardId' => $crow['KingdomAwardId'],
                    'Rank'           => $crow['Rank'],
                ];
            } elseif ($res['status'] === 'duplicate') {
                // commitStagedAward found this honor already on the permanent record
                // (a retried finalize, or the same honor staged on another court) and
                // cancelled the line without writing a second ork_awards row. Report it
                // through the same channel as a same-run duplicate so the officer's
                // count matches the ledger. Tag it: the same-run copy says "already
                // been granted by another line in this court", which is WRONG here —
                // the other grant is on a different court or was entered manually.
                // No template reads any key but .length today, so this is inert
                // until the copy is split.
                $duplicates[] = [
                    'court_award_id' => $res['court_award_id'],
                    'granted_as'     => 0,
                    'reason'         => 'ledger',
                ];
            } elseif ($res['status'] === 'error') {
                $failed[] = [
                    'court_award_id' => $res['court_award_id'],
                    'error'          => $res['error'],
                ];
            }
            // 'noop' => already resolved (double-click / concurrent finalize); skip.
        }

        // One pass of recommendation cleanup after every grant has landed. Purely
        // best-effort: a failure here never affects what was committed.
        foreach ($clusterResolves as $cluster) {
            try {
                $this->Player->resolve_player_recommendation_cluster([
                    'Token'          => $this->session->token,
                    'MundaneId'      => $cluster['MundaneId'],
                    'KingdomAwardId' => $cluster['KingdomAwardId'],
                    'Rank'           => $cluster['Rank'],
                    'RequestedBy'    => $uid,
                ]);
            } catch (\Throwable $e) { /* recommendation cleanup is best-effort */
            }
        }

        // Complete only when nothing failed unrecoverably; else leave the court
        // published so the officer can retry the failed rows.
        $completed = empty($failed);
        if ($completed) {
            $this->Court->set_court_finalized($court_id, $uid);
        }

        $this->jsonOut([
            'status'     => 0,
            'committed'  => $committed,
            'failed'     => $failed,
            // Lines cancelled because a sibling line for the same honor committed in
            // this run. Surfaced so the count the officer sees matches the ledger.
            'duplicates' => $duplicates,
            'completed'  => $completed,
        ]);
    }

    // -----------------------------------------------------------------------
    // bulk_record_grants  (Plan-mode batch stage — spec 6)
    // Stages every 'planned' row under its planned grantor (its own, else the court's).
    // POST: CourtId
    // -----------------------------------------------------------------------
    public function bulk_record_grants($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? 0);
        [$uid, $court] = $this->requireCourtAuth($court_id);
        // Batch staging is granting, so it takes grant_award's issuing rule.
        if (!$this->Court->can_issue_for_court($uid, $court)) {
            $this->jsonOut(['status' => 3, 'error' => $this->notIssuerMessage($court, 'record its grants')]);
        }

        if ($court['Status'] !== 'published') {
            $this->jsonOut(['status' => 1, 'error' => 'Court must be published to record grants.']);
        }

        $givers        = $this->Court->get_court_giver_options($court_id);
        $default_giver = (int)($givers['default']['mundane_id'] ?? 0);

        if ($default_giver <= 0) {
            $this->jsonOut(['status' => 1, 'error' => 'No Monarch is set for this court, so awards can\'t be bulk-recorded under a giver. Choose a grantor for this court, grant awards individually (choosing a giver), or set the Monarch officer for this ' . ($court['ParkId'] ? 'park' : 'kingdom') . '.']);
        }

        $staged = $this->Court->bulk_stage_planned($court_id, $default_giver);

        $this->jsonOut([
            'status'       => 0,
            'staged'       => $staged,
            'staged_count' => $this->Court->count_staged_awards($court_id),
        ]);
    }

    // -----------------------------------------------------------------------
    // prepopulate_from_last_court  (spec 6.5)
    // Inserts still-awardable rows from the most recent completed court at this
    // level onto THIS court as 'planned', de-duplicated against rows already here.
    // POST: CourtId
    // -----------------------------------------------------------------------
    public function prepopulate_from_last_court($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? 0);
        [$uid, $court] = $this->requireCourtAuth($court_id);

        $rows = $this->Court->get_ungranted_from_last_court($court['KingdomId'], $court['ParkId']);

        // One up-front read of what this court already carries, filtered in PHP —
        // this used to be one probe per candidate row, on top of the ~7 queries
        // each add_award costs.
        $existing = $this->Court->get_court_award_keys($court_id);

        $added = 0;
        foreach ($rows as $row) {
            // Skip anything already carried on this court (same recipient/award/rank).
            $key = (int)$row['MundaneId'] . ':' . (int)$row['KingdomAwardId'] . ':' . (int)$row['Rank'];
            if (isset($existing[$key])) {
                continue;
            }
            // $enrich = false: this loop reads only the line's id and whether it is
            // new, so the per-row persona / award-name / rec-reason lookups are wasted work.
            $res = $this->Court->add_award(
                $court_id,
                (int)$court['KingdomId'],
                $row['MundaneId'],
                $row['KingdomAwardId'],
                $row['Rank'],
                $row['RecommendationsId'],
                $row['PassToLocal'] ? 1 : 0,
                $row['Notes'],
                $row['PublicComment'],
                false,
                $uid
            );
            // AlreadyOnCourt: this recommendation's line was here under another rank.
            if ($res === false || $res['AlreadyOnCourt']) {
                continue;
            }
            $added++;
            $existing[$key] = true;
            try {
                $this->Court->copy_regalia_items((int)$row['CourtAwardId'], (int)$res['CourtAwardId']);
            } catch (Throwable $e) {
                // The award is on the court; only its pieces of regalia are not.
                error_log('CourtAjax: regalia not carried to line ' . (int)$res['CourtAwardId'] . ' (' . get_class($e) . ')');
            }
        }

        $this->jsonOut(['status' => 0, 'added' => $added]);
    }

    // -----------------------------------------------------------------------
    // court_state  (live heartbeat read — spec 6.4 / S5)
    // Cheap poll (~15s). Returns:
    //   version      md5 stamp that flips on any mutating write (cheap change probe)
    //   mode         run|plan
    //   court_status draft|published|complete
    //   awards       light per-row state (court_award_id/status/sort_order/
    //                given_by/row_version) folded into the version stamp
    //   notes_full   the court's notes (non-award line items), sent with awards_full
    //   giver_options the court's grantor and officer roster, sent with awards_full
    //   awards_full  FULL per-award payload (same shape as the initial render) so the
    //                client can do a full-field reconcile — add/remove rows plus
    //                notes/public_comment/pass_to_local/makers/status/giver/row_version
    //   presence     roster of officers currently viewing (S5): [{uid,name,last_seen}]
    //   unchanged    true when SinceVersion matched, i.e. awards_full was skipped
    // POST/GET: CourtId, SinceVersion (opt)
    // -----------------------------------------------------------------------
    public function court_state($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? $_GET['CourtId'] ?? 0);
        [$uid, $court] = $this->requireCourtAuth($court_id);

        // get_court_state is the CHEAP probe (one light query over this court's
        // rows) and it already yields the md5 version stamp the client compares
        // against. Compute it FIRST: when the client tells us which version it is
        // holding and nothing has changed, there is no reason to build and
        // serialize the full 8-join award payload plus its batched artisan query.
        // Three reeves with the planner open for a two-hour event poll every 15s.
        $state = $this->Court->get_court_state($court_id);

        $since     = (string)($_POST['SinceVersion'] ?? $_GET['SinceVersion'] ?? '');
        $unchanged = ($since !== '' && $since === (string)($state['version'] ?? ''));

        // Full per-award payload for a FULL-FIELD client reconcile (the same shape
        // the initial page render uses), so the heartbeat can add/remove rows and
        // pick up field edits — not just status/giver/sort. Omitted only when the
        // client has confirmed it is already holding this exact version; a client
        // that sends no SinceVersion still gets the complete payload every poll.
        if (!$unchanged) {
            $this->load_model('Scrollery');
            $state['awards_full'] = $this->Scrollery->flag_printable_court_lines(
                $this->Court->get_court_awards($court_id, $uid),
                (int)$court['KingdomId']
            );
            $state['notes_full']  = $this->Court->get_court_notes($court_id);
            $state['giver_options'] = $this->Court->get_court_giver_options($court_id);
        }
        $state['unchanged'] = $unchanged;

        // Presence (S5): record this officer's heartbeat and return the roster.
        $state['presence'] = $this->recordCourtPresence($court_id, $uid);

        $this->jsonOut(array_merge(['status' => 0], $state));
    }

    // -----------------------------------------------------------------------
    // Presence roster (S5) — memcache-only (no schema). Stored in GhettoCache
    // (the app's Memcached wrapper, reached through Model_Court) keyed by court id as
    // an assoc map uid => {uid, name, last_seen(epoch)}, ~45s TTL. Every poll upserts
    // the calling officer and prunes anyone whose last heartbeat aged out, so a
    // departed officer drops off within one TTL window. Best-effort: the read-modify-
    // write is not CAS-guarded (a rare concurrent poll can transiently drop a peer,
    // who reappears next poll), and if Memcached is unavailable get() returns false
    // and presence simply degrades to "just me" without erroring the heartbeat.
    // -----------------------------------------------------------------------
    private function recordCourtPresence($court_id, $uid)
    {
        $ttl  = 45;
        $now  = time();
        $call = 'CourtAjax.presence';
        $key  = (string)(int)$court_id;

        // get() also arms cache() to use $ttl as the write expiration (the GhettoCache
        // lifetime API is inverted — the TTL is captured on the matching get()).
        $roster = $this->Court->presence_get($call, $key, $ttl);
        if (!is_array($roster)) {
            $roster = [];
        }

        // Prune officers whose last heartbeat has aged past the TTL window.
        foreach ($roster as $id => $ent) {
            if (!isset($ent['last_seen']) || ($now - (int)$ent['last_seen']) > $ttl) {
                unset($roster[$id]);
            }
        }

        // Upsert the calling officer (persona resolved once here).
        $roster[(int)$uid] = [
            'uid'       => (int)$uid,
            'name'      => $this->lookupPersona($uid),
            'last_seen' => $now,
        ];

        $this->Court->presence_put($call, $key, $roster);

        return array_values($roster);
    }

    /** Persona for a mundane id (presence display), or '' if unknown. */
    private function lookupPersona($uid)
    {
        return $this->Court->get_persona($uid);
    }

    // -----------------------------------------------------------------------
    // skip_award
    // POST: CourtAwardId
    // -----------------------------------------------------------------------
    public function skip_award($p = null)
    {
        $court_award_id = (int)($_POST['CourtAwardId'] ?? 0);
        if (!valid_id($court_award_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid award.']);
        }

        $court_id = $this->Court->get_court_award_court_id($court_award_id);
        if (!$court_id) {
            $this->jsonOut(['status' => 1, 'error' => 'Award not found.']);
        }

        [$uid, $court] = $this->requireCourtAuth($court_id);

        if ($court['Status'] !== 'published') {
            $this->jsonOut(['status' => 1, 'error' => 'Court must be published to skip awards.']);
        }

        // S5 optimistic lock: honor the client's row_version token when supplied.
        $expectedRowVersion = (isset($_POST['RowVersion']) && $_POST['RowVersion'] !== '')
            ? (int)$_POST['RowVersion'] : null;

        // QW#5: skipAward (soft-cancel) refuses a committed ('given') row and bumps
        // row_version on a match, so false => already granted / stale / gone.
        if (!$this->Court->skip_award($court_award_id, $expectedRowVersion)) {
            if ($expectedRowVersion !== null) {
                // status 9 = optimistic-lock conflict; non-destructive reload.
                $this->jsonOut(['status' => 9, 'stale' => true, 'message' => 'This row changed — reload.']);
            }
            $this->jsonOut(['status' => 1, 'error' => 'This award was already granted and can no longer be skipped.']);
        }

        // Fix round 1 / Finding 3: skip_award can move an already-staged row to
        // 'cancelled' too, changing the staged count — match grant_award/
        // unstage_award and report it, so the "N to record on Complete" indicator
        // stays correct without a reload.
        $this->jsonOut([
            'status'       => 0,
            'staged_count' => $this->Court->count_staged_awards($court_id),
        ]);
    }

    // -----------------------------------------------------------------------
    // set_award_tracking_status
    // POST: CourtAwardId, Type, Status, RowVersion
    // -----------------------------------------------------------------------
    public function set_award_tracking_status($p = null)
    {
        $court_award_id = (int)($_POST['CourtAwardId'] ?? 0);
        if (!valid_id($court_award_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid award.']);
        }

        $court_id = $this->Court->get_court_award_court_id($court_award_id);
        if (!$court_id) {
            $this->jsonOut(['status' => 1, 'error' => 'Award not found.']);
        }

        [$uid] = $this->requireCourtAuth($court_id);

        try {
            $result = $this->Court->set_award_tracking_status(
                $court_award_id,
                (string)($_POST['Type'] ?? ''),
                (int)($_POST['Status'] ?? -1),
                (int)($_POST['RowVersion'] ?? 0),
                $uid
            );
        } catch (Throwable $e) {
            $this->regaliaFailed($e);
        }
        $this->jsonOut($result);
    }

    // -----------------------------------------------------------------------
    // Pieces of regalia on a line. Each is a POST from this site by an officer who
    // may manage the item's own court. An item write replies with RowVersion,
    // message and Regalia, the line's whole regalia state; status 9 means the row
    // changed first and nothing was written.
    // -----------------------------------------------------------------------

    // POST: CourtAwardId, Piece, Label?, MakerId?, Notes?, RowVersion
    public function regalia_item_add($p = null)
    {
        $line = $this->postedId('CourtAwardId');
        $uid  = $this->requireRegaliaPost(fn () => $this->Court->get_court_award_court_id($line));
        $this->replyRegalia(fn () => $this->Court->add_regalia_item(
            $uid,
            $line,
            array_intersect_key($_POST, ['Piece' => 0, 'Label' => 0, 'MakerId' => 0, 'Notes' => 0]),
            (int)($_POST['RowVersion'] ?? -1)
        ));
    }

    // POST: ItemId, RowVersion and any of Piece, Label, MakerId, Status, Notes
    public function regalia_item_update($p = null)
    {
        $item = $this->postedId('ItemId');
        $uid  = $this->requireRegaliaPost(fn () => $this->Court->regalia_item_court_id($item));
        $this->replyRegalia(fn () => $this->Court->update_regalia_item(
            $uid,
            $item,
            array_intersect_key($_POST, ['Piece' => 0, 'Label' => 0, 'MakerId' => 0, 'Status' => 0, 'Notes' => 0]),
            (int)($_POST['RowVersion'] ?? -1)
        ));
    }

    // POST: ItemId, RowVersion
    public function regalia_item_remove($p = null)
    {
        $item = $this->postedId('ItemId');
        $uid  = $this->requireRegaliaPost(fn () => $this->Court->regalia_item_court_id($item));
        $this->replyRegalia(fn () => $this->Court->remove_regalia_item($uid, $item, (int)($_POST['RowVersion'] ?? -1)));
    }

    // POST: CourtId, Action ('add_suggested' | 'rest_not_needed'). Reply: Changed
    public function regalia_bulk($p = null)
    {
        $court_id = $this->postedId('CourtId');
        $uid      = $this->requireRegaliaPost(fn () => $court_id);
        $action   = is_string($_POST['Action'] ?? null) ? $_POST['Action'] : '';
        $this->replyRegalia(fn () => $this->Court->bulk_regalia($uid, $court_id, $action), ['Changed' => 'Changed']);
    }

    // POST: CourtAwardId. Reply: Pieces
    public function regalia_piece_options($p = null)
    {
        $line = $this->postedId('CourtAwardId');
        $uid  = $this->requireRegaliaPost(fn () => $this->Court->get_court_award_court_id($line));
        $this->replyRegalia(
            fn () => ['Status' => 0, 'Pieces' => $this->Court->regalia_piece_options($uid, $line)],
            ['Pieces' => 'Pieces']
        );
    }

    /** A posted id; anything but digits reads as 0. */
    private function postedId(string $key): int
    {
        $value = $_POST[$key] ?? '';
        return is_string($value) && ctype_digit($value) ? (int)$value : 0;
    }

    /** The officer making a regalia request, once it may touch the court $courtId finds. */
    private function requireRegaliaPost(callable $courtId): int
    {
        $this->requireLogin();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->jsonOut(['status' => 1, 'error' => 'This request must be a POST.']);
        }
        if (!$this->isSameOrigin()) {
            $this->jsonOut(['status' => 3, 'error' => 'This request came from another site.']);
        }
        try {
            $court_id = (int)$courtId();
        } catch (Throwable $e) {
            $this->regaliaFailed($e);
        }
        if ($court_id <= 0) {
            // Gone since the page was drawn: reload, as for any other change.
            $this->jsonOut(['status' => 9, 'error' => 'This row changed. Reload and try again.']);
        }
        return $this->requireCourtAuth($court_id)[0];
    }

    /**
     * Run a regalia call and send its reply.
     *
     * @param array<string, string> $extra reply key => domain result key, sent on success
     */
    private function replyRegalia(callable $call, array $extra = ['RowVersion' => 'RowVersion', 'message' => 'Message', 'Regalia' => 'Regalia']): void
    {
        try {
            $r = $call();
        } catch (Throwable $e) {
            $this->regaliaFailed($e);
        }
        $this->jsonOut($r['Status'] === 0
            ? ['status' => 0] + array_map(static fn (string $key) => $r[$key], $extra)
            : ['status' => $r['Status'], 'error' => $r['Error']]);
    }

    /** The exception's message carries SQL, so only its class is logged. */
    private function regaliaFailed(Throwable $e): never
    {
        error_log('CourtAjax: regalia request failed (' . get_class($e) . ')');
        $this->jsonOut(['status' => 1, 'error' => 'That did not work. Please try again.']);
        exit;
    }

    // -----------------------------------------------------------------------
    // complete_printed_scrolls
    // POST: CourtId, Lines (JSON: [{CourtAwardId, RowVersion}, ...]),
    //       RunStart (scrollery_print_plan's stamp), DryRun (optional: count only)
    // -----------------------------------------------------------------------
    public function complete_printed_scrolls($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? 0);
        if (!valid_id($court_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid court.']);
        }

        [$uid, $court] = $this->requireCourtAuth($court_id);
        $this->requireScrolleryIssuer($uid, $court);

        $lines = json_decode((string)($_POST['Lines'] ?? ''), true);
        if (!is_array($lines)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid lines.']);
        }

        // The domain refuses lines the print log does not show printed since the
        // run's preflight, and answers a DryRun (the bar's "K of N printed" poll)
        // with the same filter, nothing written.
        $result = $this->Court->complete_printed_scrolls(
            $court_id,
            $lines,
            (string)($_POST['RunStart'] ?? ''),
            !empty($_POST['DryRun'])
        );
        $this->jsonOut($result);
    }

    // -----------------------------------------------------------------------
    // scrollery_print_plan
    // POST: CourtId
    //
    // The planner's preflight for "Print Scrollery scrolls": which Scrollery Print
    // lines will print, which will not and why, and how many fall past the run
    // cap. Resolved by the SAME call the print route makes
    // (Model_Scrollery::scrolls_for_court_awards), so the two can never disagree
    // about what is printable. Read-only: nothing is written, and no print is
    // logged — the route logs when it actually renders.
    //
    // RowVersion travels with each printable line so complete_printed_scrolls can
    // refuse a line a peer changed while the print tab was open.
    // -----------------------------------------------------------------------
    public function scrollery_print_plan($p = null)
    {
        $court_id = (int)($_POST['CourtId'] ?? 0);
        if (!valid_id($court_id)) {
            $this->jsonOut(['status' => 1, 'error' => 'Invalid court.']);
        }

        [$uid, $court] = $this->requireCourtAuth($court_id);
        // The same gate as the Scrollery/court print route this preflight feeds.
        $this->requireScrolleryIssuer($uid, $court);

        $run = $this->Scrollery->scrolls_for_court_awards($court_id, [], $uid);

        $printable = [];
        foreach (array_keys($run['Scrolls']) as $caId) {
            $printable[] = [
                'CourtAwardId' => (int)$caId,
                'RowVersion'   => (int)($run['Lines'][$caId]['RowVersion'] ?? 0),
            ];
        }

        $skipped = [];
        foreach ($run['Skipped'] as $caId => $reason) {
            $skipped[] = [
                'CourtAwardId' => (int)$caId,
                'Persona'      => (string)($run['Lines'][$caId]['Persona'] ?? ''),
                'AwardName'    => (string)($run['Lines'][$caId]['AwardName'] ?? ''),
                'Reason'       => $reason,
            ];
        }

        $this->jsonOut([
            'status'    => 0,
            'Printable' => $printable,
            'Skipped'   => $skipped,
            'Dropped'   => (int)$run['Dropped'],
            // Captured here, before the print tab exists, and handed back to
            // complete_printed_scrolls: only lines printed since then complete.
            'RunStart'  => $this->Scrollery->print_run_stamp(),
        ]);
    }

}
