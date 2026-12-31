<?php

class Model_Player extends Model
{
    public function __construct()
    {
        parent::__construct();
        $this->Player = new APIModel('Player');
        $this->Award = new APIModel('Award');
    }

    public function remove_note($request)
    {
        return $this->Player->RemoveNote($request);
    }

    public function clear_notes($request)
    {
        return $this->Player->ClearNotes($request);
    }

    public function edit_note($request)
    {
        return $this->_player()->EditNote($request);
    }

    public function get_notes($id)
    {
        return $this->Player->GetNotes(array('MundaneId' => $id));
    }

    public function update_class_reconciliation($request)
    {
        return $this->Player->SetPlayerReconciledCredits($request);
    }

    public function fetch_player($mundane_id)
    {
        $player = $this->Player->GetPlayer(array( 'MundaneId' => $mundane_id, 'Token' => $this->session->token ));
        if ($player['Status']['Status'] != 0) {
            return false;
        }
        $player = $player['Player'];
        return $player;
    }

    public function fetch_player_details($mundane_id)
    {
        $details = $this->_player()->GetPlayerProfileDetails((int) $mundane_id);
        // Scrollery: whether each row may offer a Print control is the domain's
        // answer (Scroll::IsPrintableRow(): not revoked, and has art once the
        // dangling-officer correction has run), surfaced here once per row so the
        // profile template never reaches into Scroll itself.
        if (is_array($details) && is_array($details['Awards'] ?? null)) {
            foreach ($details['Awards'] as $i => $row) {
                if (is_array($row)) {
                    $row                    = Award::correct_dangling_officer_role($row);
                    $row['CanPrintScroll']  = Scroll::IsPrintableRow($row);
                    $details['Awards'][$i]  = $row;
                }
            }
        }

        return $details;
    }

    public function fetch_player_attendance($mundane_id)
    {
        return $this->_player()->GetPlayerAttendanceList((int) $mundane_id);
    }

    private function bust_player_details_cache($request)
    {
        $mundane_id = $request['RecipientId'] ?? $request['MundaneId'] ?? null;
        if (!$mundane_id) {
            return;
        }
        $this->_player()->bustPlayerProfileCaches((int) $mundane_id);
    }

    // Bust the kingdom + park roster caches for the player's current home.
    // Roster JSON is cached for 20 minutes and was previously never invalidated when a
    // player's name, persona, or restricted flag changed — leading to stale rosters
    // (e.g. a restricted player still showed up in client-side searches by mundane name
    // for up to 20 minutes after the toggle).
    private function bust_player_roster_caches($request)
    {
        $mundane_id = (int)($request['RecipientId'] ?? $request['MundaneId'] ?? 0);
        if (!$mundane_id) {
            return;
        }
        $this->_player()->bustRosterCachesForPlayer($mundane_id);
    }

    public function delete_player_award($request)
    {
        $r = $this->Player->RemoveAward($request);
        if ($r['Status']['Status'] == 0) {
            $this->bust_player_details_cache($request);
        }
        return $r;
    }

    public function revoke_player_award($request)
    {
        $r = $this->Player->RevokeAward($request);
        if ($r['Status']['Status'] == 0) {
            $this->bust_player_details_cache($request);
        }
        return $r;
    }

    public function reactivate_player_award($request)
    {
        $r = $this->Player->ReactivateAward($request);
        if ($r['Status']['Status'] == 0) {
            $this->bust_player_details_cache($request);
        }
        return $r;
    }

    public function add_note($request)
    {
        return $this->Player->AddNote($request);
    }

    public function revoke_all_awards($request)
    {
        $r = $this->Player->RevokeAllAwards($request);
        if ($r['Status']['Status'] == 0) {
            $this->bust_player_details_cache($request);
        }
        return $r;
    }

    public function add_player_award($request)
    {
        $r = $this->Player->AddAward($request);
        if ($r['Status']['Status'] == 0) {
            $this->bust_player_details_cache($request);
        }
        return $r;
    }

    public function update_player_award($request)
    {
        $r = $this->Player->UpdateAward($request);
        if ($r['Status']['Status'] == 0) {
            $this->bust_player_details_cache($request);
        }
        return $r;
    }

    public function reconcile_player_award($request)
    {
        return $this->Player->ReconcileAward($request);
    }

    public function add_dues($request)
    {
        return $this->Player->AddDues($request);
    }

    public function get_dues($id, $exclude_revoked = 0, $active = false)
    {
        return $this->Player->GetDues(array('MundaneId' => $id, 'ExcludeRevoked' => $exclude_revoked, 'Active' => $active));
    }

    public function revoke_dues($request)
    {
        return $this->Player->RevokeDues($request);
    }

    public function one_shot($request)
    {
        return $this->Player->AddOneShotFaceImage($request);
    }

    public function update_player($request)
    {
        $r = $this->Player->UpdatePlayer($request);
        $this->bust_player_details_cache($request);
        $this->bust_player_roster_caches($request);
        return $r;
    }

    public function set_ban($request)
    {
        $r = $this->Player->SetBan($request);
        return $r;
    }
    /** "How did you find us?" code for the Account modal; null when the viewer may not see it. */
    public function get_recruitment_source($mundane_id, $viewer_id)
    {
        return $this->Player->get_recruitment_source($mundane_id, $viewer_id);
    }

    /**
     * Options, label, placeholder and hint for a "How did you find us?" field
     * (templates render it with _recruitment_source_select.tpl).
     * $audience: 'officer' for the create-player modals, 'self' for player-facing forms.
     */
    public function recruitment_source_field($audience)
    {
        return RecruitmentSource::field($audience);
    }

    public function create_player($request)
    {
        return $this->Player->CreatePlayer($request);
    }
    public function create_selfreg_link($request)
    {
        return $this->Player->CreateSelfRegLink($request);
    }
    public function validate_selfreg_link($token)
    {
        return $this->Player->ValidateSelfRegLink(['SelfRegToken' => $token]);
    }
    public function self_register($request)
    {
        return $this->Player->SelfRegister($request);
    }
    public function move_player($request)
    {
        // Bust source kingdom/park caches BEFORE the move (player still has old park_id),
        // and again AFTER so the destination's caches refresh too.
        $this->bust_player_roster_caches($request);
        $r = $this->Player->MovePlayer($request);
        $this->bust_player_roster_caches($request);
        $this->bust_player_details_cache($request);
        return $r;
    }

    public function suspend_player($request)
    {
        $r = $this->Player->SetPlayerSuspension($request);
        $this->bust_player_roster_caches($request);
        $this->bust_player_details_cache($request);
        return $r;
    }

    public function merge_player($request)
    {
        $r = $this->Player->MergePlayer($request);
        $this->bust_player_roster_caches($request);
        $this->bust_player_details_cache($request);
        return $r;
    }

    public function reset_waivers($request)
    {
        return $this->Player->ResetWaivers($request);
    }

    public function add_player_recommendation($request)
    {
        return $this->Player->AddAwardRecommendation($request);
    }

    public function resolve_player_recommendation_cluster($request)
    {
        return $this->Player->ResolveRecommendationCluster($request);
    }

    public function snooze_recommendation($request)
    {
        return $this->Player->SnoozeAwardRecommendation($request);
    }

    public function unsnooze_recommendation($request)
    {
        return $this->Player->UnsnoozeAwardRecommendation($request);
    }

    public function set_recommendation_passed_to_local($request)
    {
        return $this->Player->SetRecommendationPassedToLocal($request);
    }

    public function set_recommendation_monarchy_only($request)
    {
        return $this->Player->SetRecommendationMonarchyOnly($request);
    }

    // Officer level for the Add Rec modal's Monarchy Only checkbox: 2 kingdom, 1 park, 0 none.
    public function monarchy_only_level($uid, $kingdom_id, $park_id)
    {
        return (int) $this->_recommendation_visibility()->officerLevel((int)$uid, (int)$kingdom_id, (int)$park_id);
    }

    // The profile's recs gate (Recommendations tab and award info modal), measured
    // against the recipient's kingdom and home park.
    // Park ids (0 = no park) among $recs whose "passed to local" marker $uid may
    // see, as a set. One officerLevel() lookup per distinct park, memoized.
    public function passed_to_local_visible_parks($uid, $kingdom_id, array $recs)
    {
        $uid = (int)$uid;
        $out = array();
        if ($uid <= 0) {
            return $out;
        }
        $vis = Ork3::$Lib->recommendationvisibility;
        foreach ($recs as $rec) {
            if (empty($rec['PassedToLocal'])) {
                continue;
            }
            $pid = (int)($rec['ParkId'] ?? 0);
            if (!array_key_exists($pid, $out)) {
                $out[$pid] = $vis->canSeePassedToLocal($uid, (int)($rec['KingdomId'] ?? $kingdom_id), $pid);
            }
        }
        return array_filter($out);
    }

    public function profile_recs_visible($uid, $kingdom_id, $park_id)
    {
        return Ork3::$Lib->recommendationvisibility->profileRecsVisible((int)$uid, (int)$kingdom_id, (int)$park_id);
    }

    // Kingdom page Add Rec modal: offer the Monarchy Only checkbox to an officer of the
    // kingdom or of any park in it. The recipient check is monarchy_only_level_for().
    public function monarchy_only_eligible_in_kingdom($uid, $kingdom_id)
    {
        return $this->_recommendation_visibility()->isOfficerInKingdom((int)$uid, (int)$kingdom_id);
    }

    // The level $uid would set marking a rec about $recipient_id Monarchy Only (0 = may
    // not), measured against the RECIPIENT exactly as the create path measures it.
    public function monarchy_only_level_for($uid, $recipient_id)
    {
        return (int) $this->_recommendation_visibility()->creatorLevel((int)$uid, (int)$recipient_id);
    }

    // Recipient (mundane_id) of a rec, live or closed; 0 when it does not exist.
    // Lets a per-player endpoint refuse a rec id that is not about that player.
    public function recommendation_recipient_id($rec_id)
    {
        $rec = Ork3::$Lib->recommendationvisibility->loadRec((int)$rec_id);
        return $rec === null ? 0 : (int)$rec['MundaneId'];
    }

    // Award note from a "Give from rec" form: '' when it is the reason of a rec that
    // is Monarchy Only now (a tab opened while it was public pre-filled it). A rec id
    // not about $recipient_id is ignored. The one publishing gate.
    public function publishable_award_note($note, $rec_id, $recipient_id)
    {
        return $this->_recommendation_visibility()->publishable_text_for_rec((string)$note, (int)$rec_id, (int)$recipient_id);
    }

    public function delete_player_recommendation($request)
    {
        return $this->Player->DeleteAwardRecommendation($request);
    }

    public function get_peer_award_recommendations($mundane_id, $kingdomaward_id, $rank, $exclude_mundane_id, $token = '')
    {
        return $this->_player()->GetPeerAwardRecommendations($mundane_id, $kingdomaward_id, $rank, $exclude_mundane_id, $token);
    }

    public function restore_player_recommendation($request)
    {
        return $this->Player->RestoreAwardRecommendation($request);
    }

    public function remove_heraldry($request)
    {
        return $this->Player->RemoveHeraldry($request);
    }

    public function remove_image($request)
    {
        return $this->Player->RemoveImage($request);
    }

    public function get_circle_award_ids($mundane_id)
    {
        return $this->_player()->GetCircleAwardIds($mundane_id);
    }

    public function player_info($token_or_id)
    {
        return $this->_player()->player_info($token_or_id);
    }

    public function get_custom_milestones($mundane_id)
    {
        return $this->_player()->GetCustomMilestones($mundane_id);
    }

    public function add_custom_milestone($request)
    {
        return $this->_player()->AddCustomMilestone($request);
    }

    public function update_custom_milestone($request)
    {
        return $this->_player()->UpdateCustomMilestone($request);
    }

    public function delete_custom_milestone($request)
    {
        return $this->_player()->DeleteCustomMilestone($request);
    }

    public function get_latest_attendance_date($mundane_id)
    {
        return $this->_player()->get_latest_attendance_date($mundane_id);
    }

    public function get_earliest_attendance_date($mundane_id)
    {
        return $this->_player()->get_earliest_attendance_date($mundane_id);
    }

    public function get_earliest_park_attendance_date($mundane_id, $park_id)
    {
        return $this->_player()->get_earliest_park_attendance_date($mundane_id, $park_id);
    }

    public function get_custom_title_award_id()
    {
        return $this->_player()->getCustomTitleAwardId();
    }

    public function has_notes($mundane_id)
    {
        return $this->_player()->GetNotesCount($mundane_id);
    }

    public function get_officer_roles($mundane_id)
    {
        $r = $this->_player()->GetOfficerRoles([
            'Token' => $this->session->token ?? '',
            'MundaneId' => (int) $mundane_id,
        ]);
        if (isset($r['Status'])) {
            return [];
        }

        return $r;
    }

    public function get_display_grants($mundane_id)
    {
        $r = $this->_player()->GetDisplayGrants([
            'Token' => $this->session->token ?? '',
            'MundaneId' => (int) $mundane_id,
        ]);
        if (isset($r['Status'])) {
            return ['IsOrkAdmin' => false, 'AdminGrants' => []];
        }

        return $r;
    }

    public function get_beltline_for_player($mundane_id, $viewer_mundane_id = 0)
    {
        $r = $this->_player()->GetBeltlineForPlayer([
            'Token' => $this->session->token ?? '',
            'MundaneId' => (int) $mundane_id,
            'ViewerMundaneId' => (int) $viewer_mundane_id,
        ]);
        if (isset($r['Status'])) {
            return [
                'Peers' => [],
                'Associates' => [],
                'MyAssociates' => [],
                'Titles' => [],
            ];
        }

        return $r;
    }

    public function get_reconcile_award_map($kingdom_id)
    {
        return $this->_player()->GetReconcileAwardMap($kingdom_id);
    }

    /**
     * Pure historical partition + smart-rank (no kingdom map / no DB).
     *
     * @param list<array<string, mixed>> $awards
     * @return array{
     *   HistoricalAwards: list<array<string, mixed>>,
     *   RankSuggestions: array<int, int>,
     *   RealRanksByAwardId: array<int, list<int>>,
     *   Summary: array{AwardTypeCount: int, TotalCount: int},
     *   HasHistoricalLadder: bool
     * }
     */
    public function get_reconcile_suggestions(array $awards): array
    {
        return $this->_player()->GetReconcileSuggestions($awards);
    }

    /**
     * @param array<string, mixed> $request
     * @return array{
     *   HistoricalAwards: list<array<string, mixed>>,
     *   RankSuggestions: array<int, int>,
     *   RealRanksByAwardId: array<int, list<int>>,
     *   AwardIdToKingdomAwardId: array<int, int>,
     *   Summary: array{AwardTypeCount: int, TotalCount: int},
     *   HasHistoricalLadder: bool
     * }
     */
    public function get_reconcile_page_data(array $request): array
    {
        $empty = [
            'HistoricalAwards' => [],
            'RankSuggestions' => [],
            'RealRanksByAwardId' => [],
            'AwardIdToKingdomAwardId' => [],
            'Summary' => ['AwardTypeCount' => 0, 'TotalCount' => 0],
            'HasHistoricalLadder' => false,
        ];
        $response = $this->_player()->GetReconcilePageData($request);
        if (($response['Status'] ?? 1) != 0) {
            return $empty;
        }
        $detail = $response['Detail'] ?? null;

        return is_array($detail) ? array_merge($empty, $detail) : $empty;
    }

    public function get_highest_class_level(int $mundane_id): int
    {
        return $this->_player()->GetHighestClassLevel($mundane_id);
    }

    /**
     * ClassLevel::THRESHOLDS for client UX (PnConfig) — single source, no UI copy.
     *
     * @return list<float|int>
     */
    public function get_class_level_thresholds(): array
    {
        return ClassLevel::THRESHOLDS;
    }

    /**
     * @return array{Level: int, ToNext: ?float}
     */
    public function compute_class_level(float $credits): array
    {
        return ClassLevel::computeClassLevel($credits);
    }

    public function get_class_paragon_map(): array
    {
        return Award::GetClassParagonMap();
    }

    public function get_ladder_master_map(): array
    {
        return Award::GetLadderMasterMap();
    }

    public function get_knight_award_map(): array
    {
        return Award::GetKnightAwardMap();
    }

    /**
     * @param array<string, mixed> $request
     * @return list<array<string, mixed>>
     */
    public function get_player_milestones(array $request): array
    {
        $response = $this->_player()->GetPlayerMilestones($request);
        if (($response['Status'] ?? 1) != 0) {
            return [];
        }

        return is_array($response['Detail'] ?? null) ? $response['Detail'] : [];
    }

    /**
     * @param array<string, mixed> $request
     * @return list<array<string, mixed>>
     */
    public function get_ladder_progress(array $request): array
    {
        $response = $this->_player()->GetLadderProgress($request);
        if (($response['Status'] ?? 1) != 0) {
            return [];
        }

        return is_array($response['Detail'] ?? null) ? $response['Detail'] : [];
    }

    public function dismiss_whats_new($mundane_id, $version)
    {
        return $this->_player()->DismissWhatsNew((int)$mundane_id, (string)$version);
    }

    /** @return array{BasicFonts: int, DyslexiaFonts: int} */
    public function get_viewer_preferences(int $mundane_id): array
    {
        return $this->_player()->GetViewerPreferences($mundane_id);
    }

    public function get_whats_new_seen(int $mundane_id, string $version): bool
    {
        return $this->_player()->GetWhatsNewSeen($mundane_id, $version);
    }

    /** @return array{DuesUntil: string, DuesForLife: int} */
    public function get_dues_standing(int $mundane_id): array
    {
        return $this->_player()->GetDuesStanding($mundane_id);
    }

    public function get_dues_payment_info(int $mundane_id): ?array
    {
        return $this->_player()->GetDuesPaymentInfo($mundane_id);
    }

    /** @return array{KingdomId: int, ParentKingdomId: int} */
    public function get_home_kingdom(int $mundane_id): array
    {
        return $this->_player()->GetHomeKingdom($mundane_id);
    }

    public function check_username_available($username, $exclude_mundane_id = 0)
    {
        return $this->_player()->CheckUsernameAvailable($username, $exclude_mundane_id);
    }

    public function username_check_payload($candidate)
    {
        $candidate = trim((string)$candidate);
        if (strlen($candidate) < 4) {
            return ['status' => 0, 'available' => false, 'reason' => 'too-short', 'username' => $candidate];
        }
        $available = $this->check_username_available($candidate);
        return ['status' => 0, 'available' => $available, 'username' => $candidate];
    }

    public static function username_check_payload_for($candidate, $player = null)
    {
        if ($player === null) {
            $player = new Model_Player();
        }
        return $player->username_check_payload($candidate);
    }

    public function add_second_to_recommendation($request)
    {
        return $this->_player()->AddSecondToRecommendation($request);
    }

    public function edit_second_notes($request)
    {
        return $this->_player()->EditSecondNotes($request);
    }

    public function withdraw_second($request)
    {
        return $this->_player()->WithdrawSecond($request);
    }

    public function edit_award_recommendation_reason($request)
    {
        return $this->_player()->EditAwardRecommendationReason($request);
    }

    public function get_dietary_preferences($mundane_id)
    {
        return $this->_player()->GetDietaryPreferences($mundane_id);
    }

    public function save_dietary_preferences($mundane_id, $data)
    {
        return $this->_player()->SaveDietaryPreferences($mundane_id, $data);
    }

    public function get_award_max_ranks($mundane_id)
    {
        return $this->_player()->GetAwardMaxRanks($mundane_id);
    }

    public function save_own_email($email)
    {
        return $this->_player()->SaveOwnEmail([
            'Token' => $this->session->token,
            'Email' => $email,
        ]);
    }

    public function get_persona(int $mundaneId): string
    {
        return $this->Player->GetPersona($mundaneId);
    }

    public function get_revoked_awards(int $mundaneId): array
    {
        $r = $this->Player->GetRevokedAwardsForPlayer([
            'Token' => $this->session->token ?? '',
            'MundaneId' => $mundaneId,
        ]);
        if (isset($r['Status'])) {
            return ['RevokedAwards' => [], 'RevokedTitles' => []];
        }

        return $r;
    }

    private function _player(): Player
    {
        return new Player();
    }

    private function _recommendation_visibility(): RecommendationVisibility
    {
        return new RecommendationVisibility();
    }
}
