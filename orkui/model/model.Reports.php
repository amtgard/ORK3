<?php

class Model_Reports extends Model
{
    public function __construct()
    {
        parent::__construct();
        $this->Report = new APIModel('Report');
        $this->PopulationExplorer = new APIModel('PopulationExplorer');
        $this->AwardExplorer = new APIModel('AwardExplorer');
        $this->ReleaseUtilization = new APIModel('ReleaseUtilization');
    }

    /**
     * Access gate for a Population Explorer scope: null = allowed (any logged-in
     * viewer, any existing kingdom or park), else an error Status array.
     */
    public function population_authorize(string $token, string $scopeType, int $scopeId): ?array
    {
        return $this->PopulationExplorer->AuthorizeScope($token, $scopeType, $scopeId);
    }

    // ---------------------------------------------------------------- Award Explorer

    /** Login gate only: award data is public, the report is not open to anonymous callers. */
    public function award_authorize(string $token): ?array
    {
        return $this->AwardExplorer->Authorize($token);
    }

    /** Criteria + columns. [] when the viewer is not logged in or the DB could not be read. */
    public function award_registry(string $token): array
    {
        if ($this->award_authorize($token) !== null) {
            return [];
        }
        try {
            return $this->AwardExplorer->Registry($this->AwardExplorer->LoadKnown());
        } catch (Throwable $e) {
            return [];
        }
    }

    /** Display name for the opening scope; '' when the id names nothing. */
    public function award_scope_name(string $scopeType, int $scopeId): string
    {
        return (string)$this->AwardExplorer->ScopeName($scopeType, $scopeId);
    }

    public function award_run(array $request): array
    {
        return $this->AwardExplorer->Run($request);
    }

    /** Whether the viewer is an officer of the scope (unlocks restricted criteria). Fails closed. */
    public function population_is_officer(string $token, string $scopeType, int $scopeId): bool
    {
        return $this->PopulationExplorer->IsScopeOfficer($token, $scopeType, $scopeId);
    }

    /** Registry + option lists for a scope ([] when denied or the DB could not be read). */
    public function population_registry(string $token, string $scopeType, int $scopeId): array
    {
        $denied = $this->population_authorize($token, $scopeType, $scopeId);
        if ($denied !== null) {
            return [];
        }
        try {
            $officer = $this->population_is_officer($token, $scopeType, $scopeId);
            return $this->PopulationExplorer->PublicRegistry($scopeType, $scopeId, $officer);
        } catch (Throwable $e) {
            // A DB failure must not render a builder with empty pickers; the page shows an error.
            logtrace('Model_Reports::population_registry failure', $e->getMessage());
            return [];
        }
    }

    public function population_run(array $request): array
    {
        return $this->PopulationExplorer->Run($request);
    }

    public function population_export(array $request): array
    {
        return $this->PopulationExplorer->BuildExport($request);
    }

    /**
     * Decode and re-validate a share-link payload (see PopulationExplorer::DecodeLink)
     * for this viewer and scope, so restricted criteria are checked exactly as on Run.
     */
    public function population_decode_link(string $q, string $token, string $scopeType, int $scopeId): array
    {
        try {
            $known = $this->PopulationExplorer->LoadKnownForScope($token, $scopeType, $scopeId);
        } catch (Throwable $e) {
            logtrace('Model_Reports::population_decode_link failure', $e->getMessage());
            return ['ok' => false, 'state' => null, 'error' => 'That link could not be opened.'];
        }
        return PopulationExplorer::DecodeLink($q, $known);
    }

    /** Every release and card on the Release Feature Utilization page, without running a query. */
    public function release_utilization_outline(): array
    {
        return $this->ReleaseUtilization->Outline();
    }

    /** One card's numbers, or null when there is no such card. */
    public function release_utilization_card(string $key): ?array
    {
        return $this->ReleaseUtilization->Card($key);
    }

    public function release_utilization_totals(): array
    {
        return $this->ReleaseUtilization->Totals();
    }

    public function get_tournaments($limit = 10, $kingdom_id = null, $park_id = null, $event_id = null, $event_calendardetail_id = null)
    {
        return $this->Report->TournamentReport(array(
            'KingdomId' => $kingdom_id,
            'ParkId' => $park_id,
            'EventId' => $event_id,
            'EventCalendarDetailId' => $event_calendardetail_id,
            'Limit' => $limit
        ));
    }

    public function get_heraldry_report($request)
    {
        return $this->Report->HeraldryReport($request);
    }

    public function guilds($request)
    {
        logtrace("guilds()", $request);
        $r = $this->Report->Guilds($request);
        if ($r['Status']['Status'] == 0) {
            return $r['Guilds'];
        }
        return false;
    }

    public function kingdom_awards($request)
    {
        logtrace("kingdom_awards($kingdom_id, $park_id)", null);
        $r = $this->Report->PlayerAwards($request);
        if ($r['Status']['Status'] == 0) {
            return $r['Awards'];
        }
        return false;
    }

    public function recommended_awards($request)
    {
        $r = $this->Report->PlayerAwardRecommendations($request);
        if ($r['Status']['Status'] == 0) {
            return $r['AwardRecommendations'];
        }
        return false;
    }

    // Collapse parallel recommendations into one row per (recipient, kingdomaward, rank)
    // cluster. Thin passthrough to the shared transform in class.Report.php.
    public function group_recommendations($recs)
    {
        return $this->Report->groupRecommendations($recs);
    }

    // One 500-row paged batch of grouped Recommendations-Manager rows.
    // Thin passthrough to the shared paging query in class.Report.php.
    public function recommended_awards_page($request)
    {
        return $this->Report->PlayerAwardRecommendationsPage($request);
    }

    // Cheap count for the Kingdom profile's "Recommendations (N)" tab badge —
    // avoids hydrating every rec just to size the list.
    public function recommended_awards_count($request)
    {
        return (int)$this->Report->PlayerAwardRecommendationsCount($request);
    }

    // Accepts Limit (default 200) / Offset — dismissals are never purged, so the
    // underlying query is paged rather than unbounded.
    public function deleted_recommended_awards($request)
    {
        $r = $this->Report->DeletedAwardRecommendations($request);
        if (isset($r['Status']['Status']) && $r['Status']['Status'] == 0) {
            return $r['AwardRecommendations'];
        }
        return [];
    }

    public function custom_awards($request)
    {
        $r = $this->Report->CustomAwards($request);
        if ($r['Status']['Status'] == 0) {
            return $r['Awards'];
        }
        return false;
    }

    public function crown_qualed($request)
    {
        logtrace("crown_qualed($kingdom_id, $park_id)", null);
        $r = $this->Report->CrownQualed($request['KingdomId']);
        if ($r['Status']['Status'] == 0) {
            return $r['Awards'];
        }
        return false;
    }

    public function class_masters($request)
    {
        logtrace("class_masters($kingdom_id, $park_id)", null);
        $r = $this->Report->ClassMasters($request);
        if ($r['Status']['Status'] == 0) {
            return $r['Awards'];
        }
        return false;
    }

    public function knights_and_masters($request)
    {
        logtrace("knights_and_masters()", $request);
        $r = $this->Report->PlayerAwards($request);
        if ($r['Status']['Status'] == 0) {
            return $r['Awards'];
        }
        return false;
    }

    /** True when an attendance query in this request was ended for running too long. */
    public function attendance_timed_out(): bool
    {
        return (bool)$this->Report->AttendanceTimedOut();
    }

    /** A recently finished copy of a heavy report, or false. */
    public function heavy_report_cached(string $key)
    {
        return $this->Report->HeavyReportCached($key);
    }

    /** False when another request is already building the same heavy report. */
    public function heavy_report_begin(string $key): bool
    {
        return (bool)$this->Report->HeavyReportBegin($key);
    }

    /** Release the build claim; with $data, keep the finished report for reuse. */
    public function heavy_report_finish(string $key, ?array $data = null): void
    {
        $this->Report->HeavyReportFinish($key, $data);
    }

    public function get_attendance_summary($type, $id, $period, $num_periods, $from_date = null)
    {
        logtrace("get_attendance_summary($type, $id, $period, $num_periods)", null);
        $report_from = $from_date ?? date('Y-m-d');
        if ('All' == $period) {
            $r = $this->Report->AttendanceSummary(array('KingdomId' => $type == 'Kingdom' ? $id : null, 'ParkId' => $type == 'Park' ? $id : null, 'PrincipalityId' => $type == 'Principality' ? $id : null, 'EventId' => $type == 'Event' ? $id : null, 'ReportFromDate' => $report_from, 'Periods' => 360, 'PerWeeks' => 0, 'PerMonths' => 1));
        } else {
            $r = $this->Report->AttendanceSummary(array('KingdomId' => $type == 'Kingdom' ? $id : null, 'ParkId' => $type == 'Park' ? $id : null, 'PrincipalityId' => $type == 'Principality' ? $id : null, 'EventId' => $type == 'Event' ? $id : null, 'ReportFromDate' => $report_from, 'Periods' => $num_periods, 'PerWeeks' => $period == 'Weeks' ? 1 : 0, 'PerMonths' => $period == 'Months' ? 1 : 0));
        }
        return $r;
    }

    public function get_periodical_summary($type, $id, $period, $num_periods, $by_period, $from_date = null)
    {
        logtrace("get_periodical_summary($type, $id, $period, $num_periods, $by_period)", null);
        $report_from = $from_date ?? date('Y-m-d');
        if ('All' == $period) {
            $r = $this->Report->AttendanceSummary(array('KingdomId' => $type == 'Kingdom' ? $id : null, 'ParkId' => $type == 'Park' ? $id : null, 'PrincipalityId' => $type == 'Principality' ? $id : null, 'EventId' => $type == 'Event' ? $id : null, 'ReportFromDate' => $report_from, 'Periods' => 360, 'PerWeeks' => 0, 'PerMonths' => 1, 'ByPeriod' => 'week'));
        } else {
            $r = $this->Report->AttendanceSummary(array('KingdomId' => $type == 'Kingdom' ? $id : null, 'ParkId' => $type == 'Park' ? $id : null, 'PrincipalityId' => $type == 'Principality' ? $id : null, 'EventId' => $type == 'Event' ? $id : null, 'ReportFromDate' => $report_from, 'Periods' => $num_periods, 'PerWeeks' => $period == 'Weeks' ? 1 : 0, 'PerMonths' => $period == 'Months' ? 1 : 0, 'ByPeriod' => 'week'));
        }
        return $r;
    }

    public function get_attendance_dates($type, $id)
    {
        $r = $this->_report_domain()->GetAttendanceDates([
            'Type' => $type,
            'Id' => (int) $id,
            'Token' => $this->session->token ?? '',
        ]);

        return $r['Dates'] ?? [];
    }

    public function get_distinct_player_stats($type, $id, $period, $num_periods, $from_date = null)
    {
        $report_from = $from_date ?? date('Y-m-d');
        if ('All' == $period) {
            $r = $this->Report->GetDistinctPlayerStats(array('KingdomId' => $type == 'Kingdom' ? $id : null, 'ParkId' => $type == 'Park' ? $id : null, 'PrincipalityId' => $type == 'Principality' ? $id : null, 'EventId' => $type == 'Event' ? $id : null, 'Periods' => 360, 'PerWeeks' => 0, 'PerMonths' => 1));
        } else {
            $r = $this->Report->GetDistinctPlayerStats(array('KingdomId' => $type == 'Kingdom' ? $id : null, 'ParkId' => $type == 'Park' ? $id : null, 'PrincipalityId' => $type == 'Principality' ? $id : null, 'EventId' => $type == 'Event' ? $id : null, 'Periods' => $num_periods, 'PerWeeks' => $period == 'Weeks' ? 1 : 0, 'PerMonths' => $period == 'Months' ? 1 : 0));
        }
        return $r;
    }

    public function get_monthly_chart_data($type, $id, $period, $num_periods, $from_date = null)
    {
        $report_from = $from_date ?? date('Y-m-d');
        if ('All' == $period) {
            return $this->Report->GetMonthlyChartData(['KingdomId' => $type == 'Kingdom' ? $id : null, 'ParkId' => $type == 'Park' ? $id : null, 'PrincipalityId' => $type == 'Principality' ? $id : null, 'ReportFromDate' => $report_from, 'Periods' => 360, 'PerWeeks' => 0, 'PerMonths' => 1]);
        } else {
            return $this->Report->GetMonthlyChartData(['KingdomId' => $type == 'Kingdom' ? $id : null, 'ParkId' => $type == 'Park' ? $id : null, 'PrincipalityId' => $type == 'Principality' ? $id : null, 'ReportFromDate' => $report_from, 'Periods' => $num_periods, 'PerWeeks' => $period == 'Weeks' ? 1 : 0, 'PerMonths' => $period == 'Months' ? 1 : 0]);
        }
    }

    public function get_authorization_list($type, $id, $officers)
    {
        $request = array(
                'Token' => $this->session->token,
                'Type' => $type,
                'Id' => $id,
                'Officers' => $officers
            );
        logtrace('Model_Reports: get_authorization_list()', $request);
        $r = $this->Report->GetAuthorizations($request);
        logtrace('Model_Reports: get_authorization_list()', $r);
        return $r;
    }

    public function active_players($type, $id, $period_type, $period, $minimum_weekly_attendance, $minimum_credits, $duespaid = false, $waivered = null, $minimum_daily_attendance = null, $montly_credit_maximum = null, $peerage = null)
    {
        $request = array(
                'ReportFromDate' => null,
                'MinimumWeeklyAttendance' => null == $minimum_weekly_attendance ? null : $minimum_weekly_attendance,
                'MinimumCredits' => null == $minimum_credits ? null : $minimum_credits,
                'PerWeeks' => null,
                'PerMonths' => null,
                'KingdomId' => null,
                'ParkId' => null,
                'DuesPaid' => $duespaid,
                'Waivered' => !is_null($waivered) && $waivered ? true : false,
                'UnWaivered' => !is_null($waivered) && !$waivered ? true : false,
                'MinimumDailyAttendance' => null == $minimum_daily_attendance ? null : $minimum_daily_attendance,
                'MonthlyCreditMaximum' => null == $montly_credit_maximum ? null : $montly_credit_maximum,
                'Peerage' => $peerage
            );
        switch ($type) {
            case 'Kingdom':
                $request['KingdomId'] = $id;
                break;
            case 'Park':
                $request['ParkId'] = $id;
                break;
        }
        switch ($period_type) {
            case 'Months':
                $request['PerWeeks'] = $period;
                break;
            case 'Weeks':
                $request['PerMonths'] = $period;
                break;
        }
        logtrace('Model_Reports: active_players()', $request);
        $r = $this->Report->GetActivePlayers($request);

        return $r['ActivePlayerSummary'];
    }

    public function player_roster($type, $id, $waivered, $duespaid = 0, $banned = 0, $active = 1, $suspended = 0)
    {
        $request = array(
                'Type' => $type,
                'Id' => $id,
                'Active' => $active == 1,
                'InActive' => $active == 0,
                'Waivered' => !is_null($waivered) && 1 == $waivered ? 1 : 0,
                'UnWaivered' => !is_null($waivered) && 0 == $waivered ? 1 : 0,
                'Token' => $this->session->token,
                'DuesPaid' => $duespaid,
                'Banned' => $banned == 1 ? true : false,
                'Suspended' => $suspended
            );

        $r = $this->Report->GetPlayerRoster($request);

        return $r['Roster'];
    }

    public function reeve_qualified($kingdom_id, $park_id = null)
    {
        $request = array(
                'KingdomId' => $kingdom_id,
                'ParkId' => $park_id
            );

        $r = $this->Report->GetReeveQualified($request);

        return $r['ReeveQualified'];
    }

    public function corpora_qualified($kingdom_id, $park_id = null)
    {
        $request = array(
                'KingdomId' => $kingdom_id,
                'ParkId' => $park_id
            );

        $r = $this->Report->GetCorporaQualified($request);

        return $r['CorporaQualified'];
    }

    public function dues_paid_list($type, $id)
    {
        $request = array(
            'Token' => $this->session->token,
            'Type' => $type,
            'Id' => $id
        );
        $r = $this->Report->GetDuesPaidList($request);

        return $r;
    }

    public function park_attendance_all_parks($request)
    {
        $r = $this->Report->ParkAttendanceAllParks($request);
        if ($r['Status']['Status'] == 0) {
            return array('Attendance' => $r['Attendance'], 'Summary' => $r['Summary'] ?? array());
        }
        return false;
    }

    public function park_attendance_single_park($request)
    {
        $r = $this->Report->ParkAttendanceSinglePark($request);
        if ($r['Status']['Status'] == 0) {
            return $r['Attendance'];
        }
        return false;
    }

    public function new_player_attendance($request)
    {
        $r = $this->Report->GetNewPlayerAttendance($request);
        if ($r['Status']['Status'] == 0) {
            return array(
                'Summary'       => $r['Summary'],
                'PlayerDetails' => $r['PlayerDetails']
            );
        }
        return false;
    }

    /**
     * Player Recruitment Report: one call returns every section (stat cards,
     * per-source table, monthly series, Sankey flows, funnel, early-award
     * comparison, detail rows) plus the scope's park list. The domain checks
     * the token and the officer gate itself; read Status before anything else.
     */
    public function player_recruitment(string $token, array $request): array
    {
        $r = (new RecruitmentReport())->Run(['Token' => $token] + $request);
        return is_array($r) ? $r : ['Status' => ProcessingError()];
    }

    /**
     * Who may open the Player Recruitment Report for a scope. The one gate for
     * both the report itself and the Reports-tab links. $scopeType: 'Kingdom' | 'Park'.
     */
    public function can_view_recruitment($uid, string $scopeType, $scopeId): bool
    {
        return (bool)(new RecruitmentReport())->CanView_Scope((int)$uid, $scopeType, (int)$scopeId);
    }

    /** Ordered code => label for the recruitment source filter, plus the "not answered" key/label. */
    public function recruitment_sources(): array
    {
        return [
            'Codes'           => RecruitmentSource::CODES,
            'NoneKey'         => RecruitmentReport::SOURCE_NONE,
            'NoneLabel'       => RecruitmentSource::NOT_ANSWERED_LABEL,
            'AwardWindows'    => RecruitmentReport::AWARD_WINDOWS,
            'DefaultWindow'   => RecruitmentReport::DEFAULT_AWARD_WINDOW,
            'MinN'            => RecruitmentReport::MIN_N,
            'MaxYears'        => RecruitmentReport::MAX_RANGE_YEARS,
            'DefaultRange'    => RecruitmentReport::defaultRange(),
        ];
    }

    // Public: the list of kingdom IDs that have voting-eligibility rules defined.
    public function supported_voting_kingdom_ids()
    {
        return VotingRules::supportedKingdomIds();
    }

    public function get_park_kingdom_id($park_id)
    {
        return $this->_kingdom_profile()->GetParkKingdomId((int) $park_id);
    }

    public function get_voting_eligible($type, $id)
    {
        $kingdom_id = $type === 'Kingdom' ? (int) $id : 0;
        $park_id = $type === 'Park' ? (int) $id : 0;
        if ($type === 'Park' && $park_id && !$kingdom_id) {
            $kingdom_id = (int) $this->_park()->GetParkKingdomId($park_id);
        }

        return $this->_report_domain()->GetVotingEligible([
            'KingdomId' => $kingdom_id,
            'ParkId' => $park_id,
        ]);
    }

    public function get_voting_eligible_for_player($mundane_id, $kingdom_id)
    {
        return $this->_report_domain()->GetVotingEligibleForPlayer([
            'MundaneId' => (int) $mundane_id,
            'KingdomId' => (int) $kingdom_id,
            'Token' => $this->session->token ?? '',
        ]);
    }

    /**
     * @return array{ScopeName: string, LadderAwards: array<int, array<string, mixed>>, GridRows: list<array<string, mixed>>}
     */
    public function ladder_award_grid(string $type, int $kingdomId, int $parkId): array
    {
        $r = $this->_report_domain()->GetLadderAwardGrid([
            'KingdomId' => $kingdomId,
            'ParkId' => $parkId,
            'Token' => $this->session->token ?? '',
        ]);
        if (isset($r['Status']) && is_array($r['Status']) && ($r['Status']['Status'] ?? 0) !== 0) {
            return ['ScopeName' => '', 'LadderAwards' => [], 'GridRows' => []];
        }

        return $r;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function ladder_grid_new_players(int $kingdomId, int $parkId): array
    {
        $r = $this->_report_domain()->GetLadderGridNewPlayers([
            'KingdomId' => $kingdomId,
            'ParkId' => $parkId,
            'Token' => $this->session->token ?? '',
        ]);
        if (isset($r['Status']) && is_array($r['Status']) && ($r['Status']['Status'] ?? 0) !== 0) {
            return [];
        }

        return $r['Players'] ?? [];
    }

    public function get_kingdom_parks($kingdom_id)
    {
        $kingdom = new APIModel('Kingdom');
        $r = $kingdom->GetParks(array('KingdomId' => $kingdom_id));
        if ($r['Status']['Status'] == 0) {
            return $r['Parks'];
        }
        return array();
    }

    public function kingdom_officer_directory($kingdom_id = null)
    {
        $r = $this->_report_domain()->GetKingdomOfficerDirectoryMerged([
            'KingdomId' => $kingdom_id,
            'Token' => $this->session->token ?? '',
        ]);
        if (($r['Status']['Status'] ?? 1) != 0) {
            return ['Rows' => [], 'Mode' => 'kingdoms', 'Principalities' => []];
        }

        return [
            'Rows' => $r['Rows'],
            'Mode' => $r['Mode'],
            'Principalities' => $r['Principalities'],
        ];
    }
    public function event_attendance($request)
    {
        $r = $this->Report->EventAttendanceReport($request);
        if (isset($r['Status']['Status']) && $r['Status']['Status'] == 0) {
            return $r['Events'];
        }
        return array();
    }

    public function beltline_data($request)
    {
        $r = $this->Report->BeltlineData($request);
        if ($r['Status']['Status'] == 0) {
            return array(
                'Relationships' => $r['Relationships'],
                'Knights'       => $r['Knights'],
                'AllKnightIds'  => $r['AllKnightIds'],
                'KnightTypes'   => $r['KnightTypes'],
                'Mode'          => $r['Mode'] ?? 'Knight',
            );
        }
        return array('Relationships' => array(), 'Knights' => array(), 'AllKnightIds' => array(), 'KnightTypes' => array());
    }

    public function park_distance_matrix($request)
    {
        $r = $this->Report->GetParkDistanceMatrix($request);
        return array(
            'Parks'  => isset($r['Parks']) ? $r['Parks'] : array(),
            'Matrix' => isset($r['Matrix']) ? $r['Matrix'] : array(),
        );
    }

    public function closest_parks($request)
    {
        $r = $this->Report->GetClosestParks($request);
        return array(
            'Parks'      => isset($r['Parks']) ? $r['Parks'] : array(),
            'OriginPark' => isset($r['OriginPark']) ? $r['OriginPark'] : null,
        );
    }

    public function player_status_reconciliation($type, $id)
    {
        $request = array();
        if ($type === 'Park') {
            $request['ParkId'] = $id;
        } else {
            $request['KingdomId'] = $id;
        }
        $r = $this->Report->GetPlayerStatusReconciliation($request);
        if ($r['Status']['Status'] == 0) {
            return array(
                'InactiveWithAttendance' => $r['InactiveWithAttendance'],
                'ActiveNoAttendance'     => $r['ActiveNoAttendance'],
            );
        }
        return false;
    }

    public function set_player_active_status($token, $mundane_id, $active)
    {
        return $this->Report->SetPlayerActiveStatus(array(
            'Token'     => $token,
            'MundaneId' => $mundane_id,
            'Active'    => $active,
        ));
    }

    private function _report_domain(): Report
    {
        return new Report();
    }

    private function _kingdom_profile(): KingdomProfile
    {
        return new KingdomProfile();
    }

    private function _park(): APIModel
    {
        return new APIModel('Park');
    }
}
