<?php

class Park extends Ork3
{
    /**
     * Per-request memo for GetParkDetails(), keyed by park id.
     *
     * STATIC on purpose. APIModel::__construct() is `new $APISource`, so every
     * `new APIModel('Park')` a template writes builds a FRESH Park object — an
     * INSTANCE memo is therefore never hit twice and buys nothing. A park
     * org-site page reads this payload from three independently-cached places
     * (park_hero, park_meeting via GetPublicMeetingSchedule, and _park_strip,
     * which renders on every page of the site), and GetParkDetails is itself
     * three queries.
     *
     * PHP statics live for exactly one request under mod_php/FPM, so this is a
     * per-request memo, NOT a cross-request cache. It is cross-instance though,
     * so EVERY writer that mutates an ork_park row must call BustParkMemo() —
     * including writers outside this class (Banner, Heraldry).
     *
     * @var array<int,array>
     */
    private static $parkDetailsMemo = [ ];

    /**
     * Per-request memo for GetParkDays(), keyed by park id. Same rules as
     * $parkDetailsMemo; busted by every ork_parkday writer.
     *
     * @var array<int,array>
     */
    private static $parkDaysMemo = [ ];

    /**
     * Drop the per-request park memo so the next read re-queries.
     *
     * MUST be called by anything that writes an ork_park or ork_parkday row,
     * wherever it lives, or the rest of the request serves the pre-write row.
     *
     * @param int|null $park_id one park, or null for every memoized park
     * @return void
     */
    public static function BustParkMemo($park_id = null)
    {
        if (null === $park_id) {
            self::$parkDetailsMemo = [ ];
            self::$parkDaysMemo    = [ ];
            return;
        }
        $park_id = (int) $park_id;
        unset(self::$parkDetailsMemo[ $park_id ], self::$parkDaysMemo[ $park_id ]);
    }

    public function __construct()
    {
        parent::__construct();
        $this->park = new yapo($this->db, DB_PREFIX . 'park');
        $this->parkday = new yapo($this->db, DB_PREFIX . 'parkday');
    }

    public function GetParkByAbbreviation($request)
    {
        if (trimlen($request['Abbreviation']) < 2 || trimlen($request['Abbreviation']) > 3) {
            return null;
        }

        $this->park->clear();
        $this->park->abbreviation = strtoupper(trim($request['Abbreviation']));
        if ($this->park->find()) {
            return $this->park->park_id;
        }
        return null;
    }

    public function GetParkInKingdomByAbbreviation($request, $kingdom_id)
    {
        if (trimlen($request['Abbreviation']) < 2 || trimlen($request['Abbreviation']) > 3) {
            return null;
        }

        $this->park->clear();
        $this->park->abbreviation = strtoupper(trim($request['Abbreviation']));
        $this->park->kingdom_id = $kingdom_id;

        if ($this->park->find()) {
            return $this->park->park_id;
        }
        return null;
    }

    // Migrate every member of one park into another, and clear the source park's
    // officer roster and park-scoped permission grants.
    //
    // This deliberately migrates MEMBERSHIP ONLY. It is not a park merge:
    // attendance, awards, event details, parkdays, tournaments and glicko2
    // ratings stay with the source park, which also stays active. The function
    // used to carry a large block of commented-out statements for those tables,
    // which read as an unfinished merge; they are gone, because the half that
    // was live (move players + destroy the officer roster) is the whole of what
    // the UI offers and promises. Anyone wanting a true merge should build it
    // deliberately rather than uncomment that block.
    //
    // Hardened here: the whole migration runs in one transaction, source and
    // destination must differ and must both exist, and every officer and
    // authorization row about to be deleted is captured into the audit
    // prior_state first -- previously they were destroyed with no record of
    // what had been there.
    public function MergeParks($request)
    {
        logtrace("MergeParks", $request);

        $from_park_id = (int)($request['FromParkId'] ?? 0);
        $to_park_id   = (int)($request['ToParkId'] ?? 0);

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) <= 0
            || !Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, $from_park_id, AUTH_CREATE)
            || !Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, $to_park_id, AUTH_CREATE)
        ) {
            logtrace("Parks NOT Merged", null);
            return NoAuthorization();
        }

        if (!valid_id($from_park_id) || !valid_id($to_park_id)) {
            return InvalidParameter('Both a source and a destination park are required.');
        }
        if ($from_park_id === $to_park_id) {
            return InvalidParameter('Cannot migrate a park into itself.');
        }

        $from_kingdom_id = $this->GetParkKingdomId($from_park_id);
        $to_kingdom_id   = $this->GetParkKingdomId($to_park_id);
        if (!valid_id($from_kingdom_id) || !valid_id($to_kingdom_id)) {
            return InvalidParameter('Source or destination park could not be found.');
        }

        // Snapshot what is about to be destroyed or moved, before touching it.
        $prior_state = [
            'from_park_id'    => $from_park_id,
            'from_kingdom_id' => (int)$from_kingdom_id,
            'to_park_id'      => $to_park_id,
            'to_kingdom_id'   => (int)$to_kingdom_id,
            'members'         => $this->snapshot_rows(
                "SELECT mundane_id, park_id, kingdom_id FROM " . DB_PREFIX . "mundane WHERE park_id = " . $from_park_id
            ),
            'officers'        => $this->snapshot_rows(
                "SELECT * FROM " . DB_PREFIX . "officer WHERE park_id = " . $from_park_id
            ),
            'authorizations'  => $this->snapshot_rows(
                "SELECT * FROM `" . DB_PREFIX . "authorization` WHERE park_id = " . $from_park_id
                . " OR authorization_id IN (SELECT authorization_id FROM `" . DB_PREFIX . "officer` WHERE park_id = " . $from_park_id . ")"
            ),
        ];

        $this->db->BeginTrans();
        try {
            $sql = "delete from `" . DB_PREFIX . "authorization` where authorization_id in (select authorization_id from `" . DB_PREFIX . "officer` where park_id = " . $from_park_id . ")";
            $this->db->Clear();
            if (!$this->db->ExecuteChecked($sql)) {
                throw new Exception('statement failed: ' . $sql);
            }

            $sql = "delete from " . DB_PREFIX . "officer where park_id = " . $from_park_id;
            $this->db->Clear();
            if (!$this->db->ExecuteChecked($sql)) {
                throw new Exception('statement failed: ' . $sql);
            }

            $sql = "delete from `" . DB_PREFIX . "authorization` where park_id = " . $from_park_id;
            $this->db->Clear();
            if (!$this->db->ExecuteChecked($sql)) {
                throw new Exception('statement failed: ' . $sql);
            }

            $sql = "update " . DB_PREFIX . "mundane set park_id = " . $to_park_id . ", kingdom_id = " . (int)$to_kingdom_id . " where park_id = " . $from_park_id;
            $this->db->Clear();
            if (!$this->db->ExecuteChecked($sql)) {
                throw new Exception('statement failed: ' . $sql);
            }

            $this->db->CommitTrans();
        } catch (Exception $e) {
            $this->db->RollbackTrans();
            logtrace("Parks NOT Merged: " . $e->getMessage(), null);
            // Persist the pre-merge snapshot on the FAILURE path too. This is the
            // one scenario where the snapshot is needed for recovery — a partial
            // merge may have destroyed officer/authorization rows — and it was
            // previously discarded here (only the success path audited).
            Ork3::$Lib->dangeraudit->audit(
                __CLASS__ . "::" . __FUNCTION__,
                $request,
                'Park',
                $from_park_id,
                $prior_state,
                [
                    'outcome' => 'FAILED — rolled back',
                    'error'   => $e->getMessage(),
                ]
            );
            return ProcessingError('The migration failed and was rolled back: ' . $e->getMessage());
        }

        self::BustParkMemo($from_park_id);
        self::BustParkMemo($to_park_id);
        logtrace("Parks Merged", null);
        Ork3::$Lib->dangeraudit->audit(
            __CLASS__ . "::" . __FUNCTION__,
            $request,
            'Park',
            $from_park_id,
            $prior_state,
            [
                'from_park_id'      => $from_park_id,
                'to_park_id'        => $to_park_id,
                'to_kingdom_id'     => (int)$to_kingdom_id,
                'members_moved'     => count($prior_state['members']),
                'officers_removed'  => count($prior_state['officers']),
                'grants_removed'    => count($prior_state['authorizations']),
            ]
        );
        return Success();
    }

    // Read a result set fully into an array of associative rows. Used to capture
    // audit snapshots before a destructive statement runs.
    private function snapshot_rows($sql)
    {
        $rows = array();
        $this->db->Clear();
        $rs = $this->db->DataSet($sql);
        if ($rs) {
            while ($rs->Next()) {
                $rows[] = $rs->CurrentFieldSet();
            }
        }
        $this->db->Clear();
        return $rows;
    }

    public function TransferPark($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request[ 'Token' ])) > 0
            && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, $request[ 'KingdomId' ], AUTH_CREATE)
        ) {
            $this->park->clear();
            $this->park->park_id = $request[ 'ParkId' ];
            if ($this->park->find() && $this->park->park_id == $request[ 'ParkId' ]) {
                $old_kingdom_id = (int)$this->park->kingdom_id;
                $new_kingdom_id = (int)$request[ 'KingdomId' ];
                $this->park->kingdom_id = $request[ 'KingdomId' ];
                if (!empty($request[ 'Abbreviation' ])) {
                    $this->park->abbreviation = strtoupper($request[ 'Abbreviation' ]);
                }
                $this->park->save();
                self::BustParkMemo($request[ 'ParkId' ]);
                // Move all players in the park to the new kingdom
                $sql = "update " . DB_PREFIX . "mundane set kingdom_id = '" . mysql_real_escape_string($request[ 'KingdomId' ]) . "' where park_id = '" . mysql_real_escape_string($request[ 'ParkId' ]) . "'";
                $this->db->query($sql);
                // Move all officers in the park to the new kingdom
                $sql = "update " . DB_PREFIX . "officer set kingdom_id = '" . mysql_real_escape_string($request[ 'KingdomId' ]) . "' where park_id = '" . mysql_real_escape_string($request[ 'ParkId' ]) . "'";
                $this->db->query($sql);
                // Bust park averages cache for both old and new kingdoms
                $report = Ork3::$Lib->report;
                foreach ([ $old_kingdom_id, $new_kingdom_id ] as $_kid) {
                    $report->bustKingdomParkAverageCaches((int) $_kid);
                }
                Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . __FUNCTION__, $request, 'Park', (int)$request['ParkId'], [
                    'park_id'        => (int)$request['ParkId'],
                    'old_kingdom_id' => $old_kingdom_id,
                    'new_kingdom_id' => $new_kingdom_id,
                ]);
                return Success();
            } else {
                return InvalidParameter(null, 'There was an issue accessing the park.');
            }
        } else {
            return NoAuthorization();
        }
    }

    public function AddParkDay($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request[ 'Token' ])) > 0
            && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $request[ 'ParkId' ], AUTH_EDIT)
        ) {
            $this->parkday->clear();
            $this->parkday->park_id = $request[ 'ParkId' ];
            $this->parkday->recurrence = $request[ 'Recurrence' ];
            $this->parkday->week_of_month = $request[ 'WeekOfMonth' ];
            $this->parkday->week_day = $request[ 'WeekDay' ];
            $this->parkday->month_day = $request[ 'MonthDay' ];
            $this->parkday->start_date = (!empty($request[ 'StartDate' ])) ? substr($request[ 'StartDate' ], 0, 10) : '1000-01-01';
            $this->parkday->week_interval = (int)($request[ 'WeekInterval' ] ?? 0);
            if ($request[ 'Recurrence' ] === 'every-x-weeks' && !empty($request[ 'StartDate' ])) {
                $this->parkday->week_day = date('l', strtotime(substr($request[ 'StartDate' ], 0, 10)));
            }
            $this->parkday->time = $request[ 'Time' ];
            $this->parkday->purpose = $request[ 'Purpose' ];
            $this->parkday->description = $request[ 'Description' ];
            $this->parkday->alternate_location = $request[ 'AlternateLocation' ];
            $this->parkday->online = (int)($request[ 'Online' ] ?? 0);

            if (!empty($request[ 'Online' ])) {
                logtrace('AddParkDay.Online', null);
                // Online/virtual park day — no physical location
                $this->parkday->address = '';
                $this->parkday->city = '';
                $this->parkday->province = '';
                $this->parkday->postal_code = '';
                $this->parkday->latitude = 0;
                $this->parkday->longitude = 0;
                $this->parkday->google_geocode = '';
                $this->parkday->location = '';
                $this->parkday->map_url = '';
            } elseif ($request[ 'AlternateLocation' ] > 0) {
                logtrace('AddParkDay.AlternateLocation', null);
                $this->parkday->address = $request[ 'Address' ];
                $this->parkday->city = $request[ 'City' ];
                $this->parkday->province = $request[ 'Province' ];
                $this->parkday->postal_code = $request[ 'PostalCode' ];
                $this->parkday->map_url = $request[ 'MapUrl' ];
                logtrace('AddParkDay', array( $this->parkday, $request ));
                $this->park_geocode_h(null, $this->parkday);
            } else {
                logtrace('AddParkDay.NormalLocation', null);
                $this->park->clear();
                $this->park->park_id = $request[ 'ParkId' ];
                $this->park->find();
                $this->parkday->address = $this->park->address;
                $this->parkday->city = $this->park->city;
                $this->parkday->province = $this->park->province;
                $this->parkday->postal_code = $this->park->postal_code;
                $this->parkday->latitude = $this->park->latitude;
                $this->parkday->longitude = $this->park->longitude;
                $this->parkday->google_geocode = $this->park->google_geocode;
                $this->parkday->location = $this->park->location;
                $this->parkday->map_url = $this->park->map_url;
            }
            $this->parkday->location_url = $request[ 'LocationUrl' ];
            $this->parkday->save();
            self::BustParkMemo($request[ 'ParkId' ]);
            $_audit_req = $request;
            unset($_audit_req[ 'Token' ]);
            Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . __FUNCTION__, $_audit_req, 'Park', (int)$request[ 'ParkId' ], null, [
                'parkday_id'         => (int)$this->parkday->parkday_id,
                'park_id'            => (int)$this->parkday->park_id,
                'recurrence'         => $this->parkday->recurrence,
                'week_of_month'      => $this->parkday->week_of_month,
                'week_day'           => $this->parkday->week_day,
                'month_day'          => $this->parkday->month_day,
                'time'               => $this->parkday->time,
                'purpose'            => $this->parkday->purpose,
                'description'        => $this->parkday->description,
                'alternate_location' => (int)$this->parkday->alternate_location,
                'online'             => (int)$this->parkday->online,
                'address'            => $this->parkday->address,
                'city'               => $this->parkday->city,
            ]);
        } else {
            return NoAuthorization();
        }
    }

    public function EditParkDay($request)
    {
        $this->parkday->clear();
        $this->parkday->parkday_id = $request[ 'ParkDayId' ];
        if (!valid_id($request[ 'ParkDayId' ]) || !$this->parkday->find()) {
            return InvalidParameter();
        }
        $park_id = $this->parkday->park_id;
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request[ 'Token' ])) > 0
            && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $park_id, AUTH_EDIT)
        ) {
            // Snapshot the parkday before mutations so the audit log can show a diff.
            $_audit_prior = [
                'parkday_id'         => (int)$this->parkday->parkday_id,
                'park_id'            => (int)$this->parkday->park_id,
                'recurrence'         => $this->parkday->recurrence,
                'week_of_month'      => $this->parkday->week_of_month,
                'week_day'           => $this->parkday->week_day,
                'month_day'          => $this->parkday->month_day,
                'time'               => $this->parkday->time,
                'purpose'            => $this->parkday->purpose,
                'description'        => $this->parkday->description,
                'alternate_location' => (int)$this->parkday->alternate_location,
                'online'             => (int)$this->parkday->online,
                'address'            => $this->parkday->address,
                'city'               => $this->parkday->city,
            ];
            $this->parkday->recurrence = $request[ 'Recurrence' ];
            $this->parkday->week_of_month = $request[ 'WeekOfMonth' ];
            $this->parkday->week_day = $request[ 'WeekDay' ];
            $this->parkday->month_day = $request[ 'MonthDay' ];
            $this->parkday->start_date = (!empty($request[ 'StartDate' ])) ? substr($request[ 'StartDate' ], 0, 10) : '1000-01-01';
            $this->parkday->week_interval = (int)($request[ 'WeekInterval' ] ?? 0);
            if ($request[ 'Recurrence' ] === 'every-x-weeks' && !empty($request[ 'StartDate' ])) {
                $this->parkday->week_day = date('l', strtotime(substr($request[ 'StartDate' ], 0, 10)));
            }
            $this->parkday->time = $request[ 'Time' ];
            $this->parkday->purpose = $request[ 'Purpose' ];
            $this->parkday->description = $request[ 'Description' ];
            $this->parkday->alternate_location = $request[ 'AlternateLocation' ];
            $this->parkday->online = (int)($request[ 'Online' ] ?? 0);

            if (!empty($request[ 'Online' ])) {
                $this->parkday->address = '';
                $this->parkday->city = '';
                $this->parkday->province = '';
                $this->parkday->postal_code = '';
                $this->parkday->latitude = 0;
                $this->parkday->longitude = 0;
                $this->parkday->google_geocode = '';
                $this->parkday->location = '';
                $this->parkday->map_url = '';
            } elseif ($request[ 'AlternateLocation' ] > 0) {
                $this->parkday->address = $request[ 'Address' ];
                $this->parkday->city = $request[ 'City' ];
                $this->parkday->province = $request[ 'Province' ];
                $this->parkday->postal_code = $request[ 'PostalCode' ];
                $this->parkday->map_url = $request[ 'MapUrl' ];
                $this->park_geocode_h(null, $this->parkday);
            } else {
                $this->park->clear();
                $this->park->park_id = $park_id;
                $this->park->find();
                $this->parkday->address = $this->park->address;
                $this->parkday->city = $this->park->city;
                $this->parkday->province = $this->park->province;
                $this->parkday->postal_code = $this->park->postal_code;
                $this->parkday->latitude = $this->park->latitude;
                $this->parkday->longitude = $this->park->longitude;
                $this->parkday->google_geocode = $this->park->google_geocode;
                $this->parkday->location = $this->park->location;
                $this->parkday->map_url = $this->park->map_url;
            }
            $this->parkday->location_url = $request[ 'LocationUrl' ];
            $this->parkday->save();
            self::BustParkMemo($park_id);
            $_audit_req = $request;
            unset($_audit_req[ 'Token' ]);
            Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . __FUNCTION__, $_audit_req, 'Park', (int)$park_id, $_audit_prior, [
                'parkday_id'         => (int)$this->parkday->parkday_id,
                'park_id'            => (int)$this->parkday->park_id,
                'recurrence'         => $this->parkday->recurrence,
                'week_of_month'      => $this->parkday->week_of_month,
                'week_day'           => $this->parkday->week_day,
                'month_day'          => $this->parkday->month_day,
                'time'               => $this->parkday->time,
                'purpose'            => $this->parkday->purpose,
                'description'        => $this->parkday->description,
                'alternate_location' => (int)$this->parkday->alternate_location,
                'online'             => (int)$this->parkday->online,
                'address'            => $this->parkday->address,
                'city'               => $this->parkday->city,
            ]);
            return Success();
        } else {
            return NoAuthorization();
        }
    }

    public function RemoveParkDay($request)
    {
        $this->parkday->clear();
        $this->parkday->parkday_id = $request[ 'ParkDayId' ];
        if (!valid_id($request[ 'ParkDayId' ] && $this->parkday->find())) {
            $park_id = $this->parkday->park_id;
        } else {
            return InvalidParameter();
        }
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request[ 'Token' ])) > 0
            && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $park_id, AUTH_EDIT)
        ) {
            $_audit_prior = [
                'parkday_id'         => (int)$this->parkday->parkday_id,
                'park_id'            => (int)$this->parkday->park_id,
                'recurrence'         => $this->parkday->recurrence,
                'week_day'           => $this->parkday->week_day,
                'time'               => $this->parkday->time,
                'purpose'            => $this->parkday->purpose,
                'description'        => $this->parkday->description,
            ];
            $this->parkday->parkday_id = $request[ 'ParkDayId' ];
            $this->parkday->delete();
            self::BustParkMemo($park_id);
            $_audit_req = $request;
            unset($_audit_req[ 'Token' ]);
            Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . __FUNCTION__, $_audit_req, 'Park', (int)$park_id, $_audit_prior, null);
            return Success();
        }
        return NoAuthorization();
    }

    public function GetParks($request)
    {
        $sql = "select *
					from " . DB_PREFIX . "park p
						left join " . DB_PREFIX . "parktitle pt on pt.parktitle_id = p.parktitle_id
					where p.park_id = '" . mysql_real_escape_string($request[ 'ParkId' ]) . "' and p.parent_park_id > 0
					order by pt.class desc, p.name asc";
        $r = $this->db->query($sql);
        if ($r !== false && $r->size() > 0) {
            $response = [ 'Status' => Success(), 'Parks' => [ ] ];
            while ($r->next()) {
                $response[ 'Parks' ][] = [
                    'ParkId'       => $r->park_id,
                    'KingdomId'    => $r->kingdom_id,
                    'ParentParkId' => $r->parent_park_id,
                    'Name'         => $r->name,
                    'Abbreviation' => $r->abbreviation,
                    'Url'          => $r->url,
                    'Directions'   => stripslashes(nl2br($r->directions)),
                    'Location'     => $r->location,
                    'ParkTitleId'  => $r->parktitle_id,
                    'Active'       => $r->active,
                    'Title'        => $r->title,
                    'Class'        => $r->class,
                    'ParentOf'     => ($r->is_principality == 1 && !array_search($r->park_id, $request[ 'Stack' ])) ? $this->GetParks([ 'ParkId' => $r->park_id, 'Stack' => push_stack($request[ 'Stack' ], $r->park_id) ]) : null,
                ];
            }
        } else {
            $response[ 'Status' ] = InvalidParameter();
        }
        return $response;
    }

    public function GetOfficers($request)
    {
        $park_id = mysql_real_escape_string($request['ParkId']);
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $is_authorized = Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $park_id, AUTH_EDIT);

        $sql = "select a.*, p.name as park_name, k.name as kingdom_name, e.name as event_name, u.name as unit_name, m.mundane_id as m_mundane_id, m.username, m.given_name, m.surname, m.persona, m.restricted, o.role as officer_role, o.officer_id
					from " . DB_PREFIX . "officer o
						left join " . DB_PREFIX . "mundane m on o.mundane_id = m.mundane_id
						left join " . DB_PREFIX . "authorization a on a.authorization_id = o.authorization_id
							left join " . DB_PREFIX . "park p on a.park_id = p.park_id
							left join " . DB_PREFIX . "kingdom k on a.kingdom_id = k.kingdom_id
							left join " . DB_PREFIX . "event e on a.event_id = e.event_id
							left join " . DB_PREFIX . "unit u on a.unit_id = u.unit_id
				where o.park_id = '" . $park_id . "' and o.kingdom_id > 0
				order by FIELD(o.role, 'Monarch', 'Regent', 'Prime Minister', 'Champion', 'GMR'), o.role
			";
        $r = $this->db->query($sql);
        $response = [ ];
        $response[ 'Officers' ] = [ ];
        if ($r !== false && $r->size() > 0) {
            $response[ 'Status' ] = Success();
            while ($r->next()) {
                $fetchprivate = true;
                if ($mundane_id > 0 && $is_authorized) {
                    $fetchprivate = false;
                }
                $response[ 'Officers' ][] = [
                    'AuthorizationId' => $r->authorization_id,
                    'MundaneId'       => $r->m_mundane_id,
                    'ParkId'          => $r->park_id,
                    'KingdomId'       => $r->kingdom_id,
                    'EventId'         => $r->event_id,
                    'UnitId'          => $r->unit_id,
                    'Role'            => $r->role,
                    'ParkName'        => $r->park_name,
                    'KingdomName'     => $r->kingdom_name,
                    'EventName'       => $r->event_name,
                    'UnitName'        => $r->unit_name,
                    'Restricted'      => $r->restricted,
                    'UserName'        => $r->username,
                    'GivenName'       => $fetchprivate ? "" : $r->given_name,
                    'Surname'         => $fetchprivate ? "" : $r->surname,
                    'Persona'         => $r->persona,
                    'OfficerId'       => $r->officer_id,
                    'OfficerRole'     => $r->officer_role,
                ];
            }
            $response[ 'Status' ] = Success();
        } else {
            $response[ 'Status' ] = InvalidParameter();
        }
        return $response;
    }

    /**
     * PUBLIC (anonymous) park officer roster, ready to render.
     *
     * Thin adapter: the officer vocabulary and the whole public projection live on
     * Officer, which owns them for both org scopes — ork_officer.role carries the
     * same canonical vocabulary at park level as at kingdom level. This stays
     * because it is the model membrane's entry point and the front-door officer
     * block calls it.
     *
     * @param array $request { ParkId: int, Limit?: int }
     * @return array list of array{persona:string,role:string,mundane_id:int,avatar:string}
     */
    public function GetPublicOfficers($request)
    {
        return Officer::PublicRoster('park', (int)($request[ 'ParkId' ] ?? 0), (int)($request[ 'Limit' ] ?? 0));
    }

    public function GetParkKingdomId($pid)
    {
        $this->park->clear();
        $this->park->park_id = $pid;
        if ($this->park->find()) {
            return $this->park->kingdom_id;
        }

        return false;
    }
    public function GetParkShortInfo($request)
    {
        $this->park->clear();
        $this->park->park_id = $request[ 'ParkId' ];
        $response = [ ];
        if ($this->park->find()) {
            $response[ 'Status' ] = Success();
            $response[ 'ParkInfo' ] = [ ];
            $response[ 'ParkInfo' ][ 'KingdomId' ] = $this->park->kingdom_id;
            $response[ 'ParkInfo' ][ 'ParkId' ] = $this->park->park_id;
            $response[ 'ParkInfo' ][ 'ParkName' ] = $this->park->name;
            $response[ 'ParkInfo' ][ 'Abbreviation' ] = $this->park->abbreviation;
            $response[ 'ParkInfo' ][ 'HasHeraldry' ] = $this->park->has_heraldry;
            $response[ 'ParkInfo' ][ 'Url' ] = $this->park->url;
            $response[ 'ParkInfo' ][ 'Location' ] = $this->park->location;
            $response[ 'ParkInfo' ][ 'Active' ] = $this->park->active;
            $k = Ork3::$Lib->kingdom->GetKingdomShortInfo([ 'KingdomId' => $this->park->kingdom_id ]);
            if (0 == $k[ 'Status' ][ 'Status' ]) {
                $response[ 'KingdomInfo' ] = $k[ 'KingdomInfo' ];
            }
        } else {
            $response[ 'Status' ] = InvalidParameter();
        }
        return $response;
    }

    public function GetParkDetails($request)
    {
        $memo_id = (int) ($request[ 'ParkId' ] ?? 0);
        // A memo hit returns without loading $this->park. No caller relies on that
        // side effect today; anything that starts to must re-find() for itself.
        if ($memo_id > 0 && isset(self::$parkDetailsMemo[ $memo_id ])) {
            return self::$parkDetailsMemo[ $memo_id ];
        }
        $this->park->clear();
        $this->park->park_id = $request[ 'ParkId' ];
        $response = [ ];
        if ($this->park->find()) {
            $response[ 'Status' ] = Success();
            $response[ 'KingdomId' ] = $this->park->kingdom_id;
            $response[ 'ParkId' ] = $this->park->park_id;
            $response[ 'ParkName' ] = $this->park->name;
            $response[ 'Abbreviation' ] = $this->park->abbreviation;
            $response[ 'HasHeraldry' ] = $this->park->has_heraldry;
            global $DB;
            $DB->Clear();
            $_bn = $DB->DataSet("SELECT has_banner, banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y FROM ork_park WHERE park_id = " . (int)$request['ParkId']);
            if ($_bn && $_bn->Next()) {
                $response['HasBanner']      = (int)$_bn->has_banner;
                $response['BannerShowLogo'] = (int)$_bn->banner_show_logo;
                $response['BannerVignette'] = (int)$_bn->banner_vignette;
                $response['BannerOffsetX']  = (int)$_bn->banner_offset_x;
                $response['BannerOffsetY']  = (int)$_bn->banner_offset_y;
            }
            $response[ 'ParkTitleId' ] = $this->park->parktitle_id;
            $parktitle = new yapo($this->db, DB_PREFIX . 'parktitle');
            $parktitle->parktitle_id = $this->park->parktitle_id;
            $parktitle->find();
            $response[ 'ParkTitle' ] = $parktitle->title;
            $response[ 'Active' ] = $this->park->active;
            $response[ 'Address' ] = $this->park->address;
            $response[ 'City' ] = $this->park->city;
            $response[ 'Province' ] = $this->park->province;
            $response[ 'PostalCode' ] = $this->park->postal_code;
            $response[ 'Url' ] = $this->park->url;
            $response[ 'MapUrl' ] = $this->park->map_url;
            $response[ 'Directions' ] = stripslashes(nl2br($this->park->directions));
            $response[ 'Description' ] = stripslashes(nl2br($this->park->description));
            $response[ 'GoogleGeocode' ] = $this->park->google_geocode;
            $response[ 'Location' ] = $this->park->location;
            // Memoize successes only: a transient find() failure (PDO runs in
            // warning mode, so a blip returns false rather than throwing) must
            // not be pinned for the rest of the request across every consumer.
            if ($memo_id > 0) {
                self::$parkDetailsMemo[ $memo_id ] = $response;
            }
        } else {
            $response[ 'Status' ] = InvalidParameter();
        }
        return $response;
    }

    public function GetParkConfiguration($request)
    {
        return Common::get_configs($request[ 'ParkId' ], CFG_PARK);
    }

    public static function ExpandEveryXWeeks($start_date, $week_interval, DateTime $range_start, DateTime $range_end)
    {
        // Returns Y-m-d occurrences in [range_start, range_end) on the
        // "every X weeks" cadence anchored at $start_date. Half-open interval:
        // includes range_start, excludes range_end.
        $out = [];
        $interval = (int)$week_interval;
        if ($interval < 1) {
            return $out;
        }
        $step   = $interval * 7;
        $anchor = DateTime::createFromFormat('Y-m-d', substr((string)$start_date, 0, 10));
        if (!$anchor) {
            return $out;
        }
        $anchor->setTime(0, 0, 0);
        $rs = clone $range_start;
        $rs->setTime(0, 0, 0);
        $re = clone $range_end;
        $re->setTime(0, 0, 0);
        $cur = clone $anchor;
        if ($cur < $rs) {
            $daysBehind  = (int)$cur->diff($rs)->days;
            $stepsToSkip = intdiv($daysBehind, $step) * $step;
            if ($stepsToSkip > 0) {
                $cur->modify("+{$stepsToSkip} days");
            }
            while ($cur < $rs) {
                $cur->modify("+{$step} days");
            }
        }
        while ($cur < $re) {
            $out[] = $cur->format('Y-m-d');
            $cur->modify("+{$step} days");
        }
        return $out;
    }

    public static function CalculateNextParkDay($recurrence, $week_of_month, $month_day, $week_day, $from_date = null, $start_date = null, $week_interval = 0)
    {
        if (is_null($from_date)) {
            $from_date = strtotime(date("Y-m-d"));
        }
        switch ($recurrence) {
            case 'weekly':
                return date("Y-m-d", strtotime("next $week_day", $from_date));
            case 'week-of-month':
                switch ($week_of_month) {
                    case 1:
                        return date("Y-m-d", strtotime("first $week_day of " . date("F Y", $from_date), $from_date));
                    case 2:
                        return date("Y-m-d", strtotime("second $week_day of " . date("F Y", $from_date), $from_date));
                    case 3:
                        return date("Y-m-d", strtotime("third $week_day of " . date("F Y", $from_date), $from_date));
                    case 4:
                        return date("Y-m-d", strtotime("fourth $week_day of " . date("F Y", $from_date), $from_date));
                    case 5:
                        return date("Y-m-d", strtotime("fifth $week_day of " . date("F Y", $from_date), $from_date));
                }
                // no break
            case 'monthly':
                return date("Y-m-d", strtotime(date("F $month_day, Y", $from_date), $from_date));
            case 'every-x-weeks':
                $interval = max(1, (int)$week_interval);
                $step     = $interval * 7;
                $anchor   = strtotime(substr((string)$start_date, 0, 10));
                if ($anchor === false) {
                    return date("Y-m-d", $from_date);
                }
                if ($anchor >= $from_date) {
                    return date("Y-m-d", $anchor);
                }
                $daysBehind = floor(($from_date - $anchor) / 86400);
                $cycles     = (int)ceil($daysBehind / $step);
                return date("Y-m-d", strtotime("+" . ($cycles * $step) . " days", $anchor));
        }
    }

    public function GetParkDays($request)
    {
        $memo_id = (int) ($request[ 'ParkId' ] ?? 0);
        if ($memo_id > 0 && isset(self::$parkDaysMemo[ $memo_id ])) {
            return self::$parkDaysMemo[ $memo_id ];
        }
        $parkday = new yapo($this->db, DB_PREFIX . 'parkday');
        $parkday->clear();
        $parkday->park_id = $request[ 'ParkId' ];
        $response = [ 'Status' => Success(), 'ParkDays' => [ ] ];
        if (valid_id($request[ 'ParkId' ]) && $parkday->find()) {
            do {
                $response[ 'ParkDays' ][] = [
                    'ParkDayId'         => $parkday->parkday_id,
                    'ParkId'            => $parkday->park_id,
                    'Recurrence'        => $parkday->recurrence,
                    'WeekOfMonth'       => $parkday->week_of_month,
                    'WeekDay'           => $parkday->week_day,
                    'MonthDay'          => $parkday->month_day,
                    'StartDate'         => $parkday->start_date,
                    'WeekInterval'      => (int)$parkday->week_interval,
                    'Time'              => $parkday->time,
                    'Purpose'           => $parkday->purpose,
                    'Description'       => $parkday->description,
                    'AlternateLocation' => $parkday->alternate_location,
                    'Address'           => $parkday->address,
                    'City'              => $parkday->city,
                    'Province'          => $parkday->province,
                    'PostalCode'        => $parkday->postal_code,
                    'GoogleGeocode'     => $parkday->google_geocode,
                    'Location'          => $parkday->location,
                    'MapUrl'            => $parkday->map_url,
                    'LocationUrl'       => $parkday->location_url,
                    'Online'            => (int)$parkday->online,
                ];
            } while ($parkday->next());
            // Memoize successes only — see GetParkDetails.
            if ($memo_id > 0) {
                self::$parkDaysMemo[ $memo_id ] = $response;
            }
        } else {
            $response[ 'Status' ] = InvalidParameter();
        }
        return $response;
    }

    /**
     * Plain-English recurrence for one park-day row, e.g. "Every Saturday" or
     * "2nd Sunday of the month". This is the meaning of the recurrence columns
     * (Recurrence / WeekDay / WeekOfMonth / WeekInterval / MonthDay), so it lives
     * here rather than in whatever surface happens to be rendering the schedule.
     */
    public static function MeetingWhenLabel(array $d)
    {
        $day = trim((string) ($d[ 'WeekDay' ] ?? ''));
        if ('None' == $day) {
            $day = '';
        }
        $recurrence = (string) ($d[ 'Recurrence' ] ?? 'weekly');
        $ordinals   = [ 1 => '1st', 2 => '2nd', 3 => '3rd', 4 => '4th', 5 => '5th' ];

        switch ($recurrence) {
            case 'monthly':
                $md = (int) ($d[ 'MonthDay' ] ?? 0);
                return $md > 0 ? ('Monthly, on the ' . $md . date('S', mktime(0, 0, 0, 1, $md, 2000))) : 'Monthly';
            case 'week-of-month':
                $wom = (int) ($d[ 'WeekOfMonth' ] ?? 0);
                $ord = $ordinals[ $wom ] ?? '';
                if ('' !== $ord && '' !== $day) {
                    return $ord . ' ' . $day . ' of the month';
                }
                return '' !== $day ? ('Monthly on ' . $day) : 'Monthly';
            case 'every-x-weeks':
                $iv = (int) ($d[ 'WeekInterval' ] ?? 0);
                if ($iv > 1 && '' !== $day) {
                    return 'Every ' . $iv . ' weeks on ' . $day;
                }
                return '' !== $day ? ('Every ' . $day) : '';
            case 'weekly':
            default:
                return '' !== $day ? ('Every ' . $day) : 'Weekly';
        }
    }

    /** "6:00 PM" from a MySQL TIME. Returns '' for the unset 00:00:00 sentinel. */
    public static function MeetingTimeLabel($raw)
    {
        $raw = trim((string) $raw);
        if ('' === $raw || '00:00:00' === $raw) {
            return '';
        }
        $ts = strtotime('1970-01-01 ' . $raw . ' UTC');
        return (false === $ts) ? '' : gmdate('g:i A', $ts);
    }

    /**
     * The venue NAME is the one genuinely unreliable column here, so it gets its own
     * guard. Three traps, all hit on live data:
     *
     *  1. `alternate_location` is a tinyint FLAG (0/1) — "this park day meets somewhere
     *     other than the park's usual spot" — NOT a name. Reading it as one printed a
     *     literal "0", because trim((string) 0) is "0", which is non-empty.
     *  2. `location` is nominally a venue name but is in practice a geocode cache: of
     *     806 ork_parkday rows, 522 hold a raw JSON blob ({"location":{"lat":…}) and
     *     only 33 hold anything human. ork_park.location is worse — 781 JSON to 267
     *     human. Emitting it verbatim dumps that JSON onto the page.
     *  3. The column also holds the literal four-character string "null" — a
     *     stringified null from whatever wrote the row, not a venue called "null". It
     *     is non-empty, does not start with { or [, and carries no "key": pair, so it
     *     passes every guard above. 33 ork_parkday and 267 ork_park rows hold it.
     *
     * So: take the name from `location` only when it does not look like serialized
     * data or a stringified empty, rather than migrating 300 rows.
     */
    public static function CleanVenueName($raw)
    {
        $v = trim((string) $raw);
        if ('' === $v || '{' === $v[ 0 ] || '[' === $v[ 0 ]) {
            return '';
        }
        if (in_array(strtolower($v), [ 'null', 'nil', 'none', 'undefined', 'n/a' ], true)) {
            return '';
        }
        return preg_match('/"[a-z_]+"\s*:/i', $v) ? '' : $v;
    }

    /**
     * Best available address for a park day, falling back to the park's own record.
     * Returns [ 'VenueName' => string, 'AddressLine' => string, 'MapUrl' => string ].
     * Pass an empty $d to resolve the park's own address on its own.
     */
    public static function MeetingPlace(array $d, array $park)
    {
        $street = trim((string) ($d[ 'Address' ] ?? ''));
        $city   = trim((string) ($d[ 'City' ] ?? ''));
        $prov   = trim((string) ($d[ 'Province' ] ?? ''));
        $post   = trim((string) ($d[ 'PostalCode' ] ?? ''));
        $name   = self::CleanVenueName($d[ 'Location' ] ?? '');

        // A park day with no address of its own inherits the park's — UNLESS it is
        // flagged as meeting somewhere else, in which case the park's address is the
        // wrong answer and no address at all is the honest one.
        $is_alternate = !empty($d[ 'AlternateLocation' ]);
        if ('' === $street && '' === $city && !$is_alternate) {
            $street = trim((string) ($park[ 'Address' ] ?? ''));
            $city   = trim((string) ($park[ 'City' ] ?? ''));
            $prov   = trim((string) ($park[ 'Province' ] ?? ''));
            $post   = trim((string) ($park[ 'PostalCode' ] ?? ''));
            if ('' === $name) {
                $name = self::CleanVenueName($park[ 'Location' ] ?? '');
            }
        }

        // Many rows hold the whole postal address in the street field ("600 Hog's
        // Back Rd, Ottawa, ON K1V 1H8, Canada") AND the city, province and postal
        // code in their own columns; joining them all printed the city twice. When
        // the street already names the city or the postal code it IS the full
        // address, and is used as it stands.
        $inStreet = static function ($part) use ($street) {
            return '' !== $part && '' !== $street
                && (bool) preg_match('/(^|[^\p{L}\p{N}])' . preg_quote($part, '/') . '($|[^\p{L}\p{N}])/iu', $street);
        };
        if ($inStreet($city) || $inStreet($post)) {
            $line = $street;
        } else {
            $city_bits = array_filter([ $city, $prov ]);
            $line      = implode(', ', array_filter([ $street, implode(', ', $city_bits), $post ]));
        }

        $map = trim((string) ($d[ 'MapUrl' ] ?? ''));
        if ('' === $map) {
            $map = trim((string) ($park[ 'MapUrl' ] ?? ''));
        }
        // No stored map link → build a Google Maps search from whatever address we have.
        if ('' === $map && '' !== $line) {
            $map = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($line);
        }
        // Only ever emit http(s) — a stored javascript: URL must not become an href.
        if ('' !== $map && !preg_match('#^https?://#i', $map)) {
            $map = '';
        }

        return [ 'VenueName' => $name, 'AddressLine' => $line, 'MapUrl' => $map ];
    }

    /**
     * The link to an online meeting, or ''. Officers put it in whichever field
     * was to hand: the location link, the map link, or the description text.
     */
    public static function MeetingJoinUrl(array $d)
    {
        foreach ([ 'LocationUrl', 'MapUrl', 'Description' ] as $field) {
            $text = html_entity_decode(strip_tags((string) ($d[ $field ] ?? '')), ENT_QUOTES);
            if (preg_match('#https?://[^\s<>"\']+#i', $text, $m)
                && !preg_match('#^https?://(www\.)?(google\.[a-z.]+/maps|maps\.)#i', $m[ 0 ])
            ) {
                return rtrim($m[ 0 ], '.,;)');
            }
        }
        return '';
    }

    /**
     * A park's own website field as a link that is safe to publish, or ''.
     *
     * The field is free text typed by officers: most hold a full address, some
     * leave the scheme off ("www.golden-plains.com", "linktr.ee/Seaside_Keep").
     * A bare host gets https://; anything that is then not a plain http(s) URL
     * with a real-looking host is dropped, so a stored "javascript:" or stray
     * note never becomes an href.
     */
    public static function PublicWebsiteUrl($raw)
    {
        $url = trim((string) $raw);
        if ('' === $url || strlen($url) > 300 || preg_match('/[\s<>"\'`]/', $url)) {
            return '';
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            $url = 'https://' . ltrim($url, '/');
        }
        if (!preg_match('#^https?://#i', $url) || false === filter_var($url, FILTER_VALIDATE_URL)) {
            return '';
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        return preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/i', $host) ? $url : '';
    }

    /** Miles a "parks near here" search may reach, and how many parks it may return. */
    public const NEARBY_DISTANCE_DEFAULT = 100;
    public const NEARBY_DISTANCE_MAX     = 500;
    public const NEARBY_LIMIT_DEFAULT    = 12;
    public const NEARBY_LIMIT_MAX        = 24;

    /**
     * Whole regions a visitor may type into the park finder instead of a town:
     * a Canadian province or territory, a US state, or "Canada". Each maps to
     * every spelling a park record may hold for it (full name and postal
     * abbreviation). "New York" is left out on purpose: typed alone it almost
     * always means the city, which the ordinary place lookup handles.
     */
    private const FINDER_REGIONS = [
        'CA' => [
            'Alberta' => 'AB', 'British Columbia' => 'BC', 'Manitoba' => 'MB', 'New Brunswick' => 'NB',
            'Newfoundland and Labrador' => 'NL', 'Northwest Territories' => 'NT', 'Nova Scotia' => 'NS',
            'Nunavut' => 'NU', 'Ontario' => 'ON', 'Prince Edward Island' => 'PE', 'Quebec' => 'QC',
            'Saskatchewan' => 'SK', 'Yukon' => 'YT',
        ],
        'US' => [
            'Alabama' => 'AL', 'Alaska' => 'AK', 'Arizona' => 'AZ', 'Arkansas' => 'AR', 'California' => 'CA',
            'Colorado' => 'CO', 'Connecticut' => 'CT', 'Delaware' => 'DE', 'Florida' => 'FL', 'Georgia' => 'GA',
            'Hawaii' => 'HI', 'Idaho' => 'ID', 'Illinois' => 'IL', 'Indiana' => 'IN', 'Iowa' => 'IA',
            'Kansas' => 'KS', 'Kentucky' => 'KY', 'Louisiana' => 'LA', 'Maine' => 'ME', 'Maryland' => 'MD',
            'Massachusetts' => 'MA', 'Michigan' => 'MI', 'Minnesota' => 'MN', 'Mississippi' => 'MS',
            'Missouri' => 'MO', 'Montana' => 'MT', 'Nebraska' => 'NE', 'Nevada' => 'NV', 'New Hampshire' => 'NH',
            'New Jersey' => 'NJ', 'New Mexico' => 'NM', 'North Carolina' => 'NC', 'North Dakota' => 'ND',
            'Ohio' => 'OH', 'Oklahoma' => 'OK', 'Oregon' => 'OR', 'Pennsylvania' => 'PA', 'Rhode Island' => 'RI',
            'South Carolina' => 'SC', 'South Dakota' => 'SD', 'Tennessee' => 'TN', 'Texas' => 'TX', 'Utah' => 'UT',
            'Vermont' => 'VT', 'Virginia' => 'VA', 'Washington' => 'WA', 'West Virginia' => 'WV',
            'Wisconsin' => 'WI', 'Wyoming' => 'WY',
        ],
    ];

    /** Other ways people write a region's name. */
    private const FINDER_REGION_ALIASES = [
        'québec' => 'Quebec', 'newfoundland' => 'Newfoundland and Labrador', 'pei' => 'Prince Edward Island',
        'yukon territory' => 'Yukon', 'washington state' => 'Washington', 'new york state' => 'New York State',
    ];

    /**
     * The region a typed finder search names, or null when it names a place to
     * look up instead. Matches whole names only ("Ontario", "ontario, canada"),
     * never a two-letter code: "LA", "IN" and "OR" mean other things to someone
     * typing where they live.
     *
     * @return array{Label: string, Names: list<string>}|null Names are the
     *         lowercase province values a park in that region may carry
     */
    public static function FinderRegion(string $text): ?array
    {
        $text = strtolower(trim((string) preg_replace('/\s+/', ' ', $text)));
        $text = (string) preg_replace('/\s*,\s*(canada|usa|us|u\.s\.a?\.?|united states)$/', '', $text);
        if ($text === '') {
            return null;
        }
        if ($text === 'canada') {
            $names = [ 'québec' ];
            foreach (self::FINDER_REGIONS[ 'CA' ] as $name => $abbr) {
                $names[] = strtolower($name);
                $names[] = strtolower($abbr);
            }
            return [ 'Label' => 'Canada', 'Names' => $names ];
        }
        $wanted = strtolower(self::FINDER_REGION_ALIASES[ $text ] ?? $text);
        if ($wanted === 'new york state') {
            return [ 'Label' => 'New York, US', 'Names' => [ 'new york', 'ny' ] ];
        }
        foreach (self::FINDER_REGIONS as $country => $regions) {
            foreach ($regions as $name => $abbr) {
                if (strtolower($name) !== $wanted) {
                    continue;
                }
                $names = [ strtolower($name), strtolower($abbr) ];
                if ($name === 'Quebec') {
                    $names[] = 'québec';
                }
                return [ 'Label' => $name . ($country === 'CA' ? ', Canada' : ', US'), 'Names' => $names ];
            }
        }
        return null;
    }

    /**
     * The park finder, for a whole region: active parks whose record places them
     * in the province or state named (see FinderRegion), by city. Same cards as
     * NearbyParks, with no distance, since a region has no single point to
     * measure from.
     *
     * @param array $request region (the typed text), limit (1..NEARBY_LIMIT_MAX)
     * @return array{Status: array, Region: string, Total: int, Parks: array}
     *         Total is every matching park; Parks is at most `limit` of them
     */
    public function ParksInRegion($request)
    {
        $region = self::FinderRegion((string) ($request[ 'region' ] ?? ''));
        if ($region === null) {
            return [ 'Status' => InvalidParameter('That is not a province or state.'), 'Region' => '', 'Total' => 0, 'Parks' => [ ] ];
        }
        if (isset($request[ 'limit' ]) && !is_numeric($request[ 'limit' ])) {
            return [ 'Status' => InvalidParameter('Limit must be a number.'), 'Region' => '', 'Total' => 0, 'Parks' => [ ] ];
        }
        $limit = min(self::NEARBY_LIMIT_MAX, max(1, (int) ($request[ 'limit' ] ?? self::NEARBY_LIMIT_MAX)));
        // Names come from the constant table above, never from the request.
        $in = implode(',', array_map(function ($name) {
            return "'" . mysql_real_escape_string($name) . "'";
        }, $region[ 'Names' ]));
        $where = " FROM " . DB_PREFIX . "park p
                   LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = p.kingdom_id
                  WHERE p.active = 'Active' AND LOWER(TRIM(p.province)) IN ($in)";

        $this->db->Clear();
        $rs = $this->db->query("SELECT COUNT(*) AS total" . $where);
        $total = ($rs !== false && $rs->size() > 0 && $rs->next()) ? (int) $rs->total : 0;

        $rows = [ ];
        if ($total > 0) {
            $this->db->Clear();
            $rs = $this->db->query(
                "SELECT p.park_id, p.name, p.kingdom_id, k.name AS kingdom_name, p.city, p.province,
                        p.latitude, p.longitude, p.has_heraldry, p.url" . $where . "
                  ORDER BY p.city ASC, p.name ASC, p.park_id ASC
                  LIMIT $limit"
            );
            if ($rs !== false && $rs->size() > 0) {
                while ($rs->next()) {
                    $rows[] = [
                        'ParkId'        => (int) $rs->park_id,
                        'ParkName'      => (string) $rs->name,
                        'KingdomId'     => (int) $rs->kingdom_id,
                        'KingdomName'   => (string) $rs->kingdom_name,
                        'City'          => trim((string) $rs->city),
                        'Province'      => trim((string) $rs->province),
                        'Latitude'      => (float) $rs->latitude,
                        'Longitude'     => (float) $rs->longitude,
                        'DistanceMiles' => null,
                        'HasHeraldry'   => (int) $rs->has_heraldry === 1,
                        'Website'       => self::PublicWebsiteUrl($rs->url),
                    ];
                }
            }
        }

        return [ 'Status' => Success(), 'Region' => $region[ 'Label' ], 'Total' => $total, 'Parks' => $this->_finderCards($rows) ];
    }

    /**
     * Active parks near a point, nearest first, each with what a newcomer needs
     * to turn up: where it is, how far, when it next meets and where, and the
     * forecast for that day when one is on file. Public data; no token.
     *
     * One row per PARK (PlayAmtgard, the older call, returns one per park DAY
     * and assumes every day is weekly). The next meeting honours the real
     * recurrence through ork_parkday_next_occurrences(), and the place through
     * MeetingPlace(), so this agrees with the park's own page.
     *
     * Request: latitude, longitude (required, numeric, on the globe),
     *          distance (miles, default 100, 1..500), limit (default 12, 1..24).
     * Returns: Status, Parks[] of ParkId, ParkName, KingdomId, KingdomName, City,
     *          Province, Latitude, Longitude, DistanceMiles, HeraldryUrl, Website
     *          (the park's own site or social page, '' when none is usable),
     *          Next (null, or Date, TimeLabel, Purpose, VenueName, AddressLine,
     *          MapUrl, Online) and Weather (null, or HighF, LowF, PrecipPct).
     *
     * Every request value is forced to a bounded number before it reaches SQL.
     */
    public function NearbyParks($request)
    {
        foreach ([ 'latitude', 'longitude' ] as $coord) {
            if (!isset($request[ $coord ]) || !is_numeric($request[ $coord ])) {
                return [ 'Status' => InvalidParameter('A numeric latitude and longitude are required.'), 'Parks' => [ ] ];
            }
        }
        $lat = (float) $request[ 'latitude' ];
        $lng = (float) $request[ 'longitude' ];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return [ 'Status' => InvalidParameter('Latitude or longitude is out of range.'), 'Parks' => [ ] ];
        }
        foreach ([ 'distance', 'limit' ] as $num) {
            if (isset($request[ $num ]) && !is_numeric($request[ $num ])) {
                return [ 'Status' => InvalidParameter('Distance and limit must be numbers.'), 'Parks' => [ ] ];
            }
        }
        $distance = min(self::NEARBY_DISTANCE_MAX, max(1, (int) ($request[ 'distance' ] ?? self::NEARBY_DISTANCE_DEFAULT)));
        $limit    = min(self::NEARBY_LIMIT_MAX, max(1, (int) ($request[ 'limit' ] ?? self::NEARBY_LIMIT_DEFAULT)));
        // Fixed-point text so no locale or exponent form can reach the query.
        $latSql = number_format($lat, 6, '.', '');
        $lngSql = number_format($lng, 6, '.', '');

        // LEAST(1, ...) keeps acos() in its domain when rounding pushes the
        // cosine of a zero distance a hair over 1 (acos(1.0000001) is NULL).
        $sql = "SELECT * FROM (
                    SELECT p.park_id, p.name, p.kingdom_id, k.name AS kingdom_name, p.city, p.province,
                           p.latitude, p.longitude, p.has_heraldry, p.url,
                           3959 * ACOS(LEAST(1, COS(RADIANS($latSql)) * COS(RADIANS(p.latitude))
                               * COS(RADIANS(p.longitude) - RADIANS($lngSql))
                               + SIN(RADIANS($latSql)) * SIN(RADIANS(p.latitude)))) AS distance_mi
                      FROM " . DB_PREFIX . "park p
                      LEFT JOIN " . DB_PREFIX . "kingdom k ON k.kingdom_id = p.kingdom_id
                     WHERE p.active = 'Active' AND p.latitude <> 0 AND p.longitude <> 0
                ) near
                WHERE distance_mi <= $distance
                ORDER BY distance_mi ASC, park_id ASC
                LIMIT $limit";
        $this->db->Clear();
        $rs = $this->db->query($sql);
        $rows = [ ];
        if ($rs !== false && $rs->size() > 0) {
            while ($rs->next()) {
                $rows[] = [
                    'ParkId'        => (int) $rs->park_id,
                    'ParkName'      => (string) $rs->name,
                    'KingdomId'     => (int) $rs->kingdom_id,
                    'KingdomName'   => (string) $rs->kingdom_name,
                    'City'          => trim((string) $rs->city),
                    'Province'      => trim((string) $rs->province),
                    'Latitude'      => (float) $rs->latitude,
                    'Longitude'     => (float) $rs->longitude,
                    'DistanceMiles' => round((float) $rs->distance_mi, 1),
                    'HasHeraldry'   => (int) $rs->has_heraldry === 1,
                    'Website'       => self::PublicWebsiteUrl($rs->url),
                ];
            }
        }

        return [ 'Status' => Success(), 'Parks' => $this->_finderCards($rows) ];
    }

    /** The finder's activity figure looks back this many weeks... */
    public const FINDER_PLAYER_WEEKS = 13;

    /** ...and is left off a card below this many players. */
    public const FINDER_MIN_PLAYERS = 5;

    /**
     * The figure a finder card shows for a count of recent players: nothing
     * below FINDER_MIN_PLAYERS, the count itself up to 19, and the nearest five
     * from 20 up (the card says "about").
     */
    public static function FinderPlayersFigure(int $count): ?int
    {
        if ($count < self::FINDER_MIN_PLAYERS) {
            return null;
        }
        return $count >= 20 ? (int) (round($count / 5) * 5) : $count;
    }

    /**
     * How many different players signed in at each park in the last
     * FINDER_PLAYER_WEEKS weeks. One indexed query for the parks not already
     * remembered; each park's figure is kept for a day.
     *
     * @param array $parkIds
     * @return array<int,int> park_id => players (0 for a park with none)
     */
    public function RecentPlayerCounts(array $parkIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $parkIds), function ($id) {
            return $id > 0;
        })));
        $cache  = isset(Ork3::$Lib->ghettocache) ? Ork3::$Lib->ghettocache : null;
        $call   = __CLASS__ . '.' . __FUNCTION__;
        $counts = [ ];
        $need   = [ ];
        foreach ($ids as $id) {
            $hit = $cache !== null ? $cache->get($call, $cache->key([ $id ]), 86400) : false;
            if ($hit !== false && is_numeric($hit)) {
                $counts[ $id ] = (int) $hit;
            } else {
                $need[] = $id;
            }
        }
        if (empty($need)) {
            return $counts;
        }

        // PHP's date, not CURDATE(): PHP runs on Central time and MySQL on UTC.
        $since = date('Y-m-d', strtotime('-' . self::FINDER_PLAYER_WEEKS . ' weeks'));
        $found = array_fill_keys($need, 0);
        $this->db->Clear();
        $rs = $this->db->query(
            "SELECT park_id, COUNT(DISTINCT mundane_id) AS players
               FROM " . DB_PREFIX . "attendance
              WHERE park_id IN (" . implode(',', $need) . ") AND date >= '$since' AND mundane_id > 0
              GROUP BY park_id"
        );
        if ($rs === false) {
            return $counts;
        }
        if ($rs->size() > 0) {
            while ($rs->next()) {
                if (isset($found[ (int) $rs->park_id ])) {
                    $found[ (int) $rs->park_id ] = (int) $rs->players;
                }
            }
        }
        foreach ($found as $id => $n) {
            $counts[ $id ] = $n;
            if ($cache !== null) {
                // Stored as a string: a cached 0 must not read back as "nothing cached".
                $cache->get($call, $cache->key([ $id ]), 86400);
                $cache->cache($call, $cache->key([ $id ]), (string) $n);
            }
        }
        return $counts;
    }

    /**
     * Turn finder rows (ParkId, ParkName, ..., HasHeraldry, Website) into what a
     * result card shows: heraldry, the soonest upcoming meeting and where it is,
     * and the forecast for that day when a recent one is on file.
     */
    private function _finderCards(array $rows): array
    {
        $players = $this->RecentPlayerCounts(array_column($rows, 'ParkId'));
        $ids = array_column($rows, 'ParkId');
        $weather = [ ];
        if (!empty($ids)) {
            try {
                $weather = (new Weather())->stored_for_parks($ids);
            } catch (\Throwable $e) {
                $weather = [ ];
            }
        }
        $today    = date('Y-m-d');
        // As old as a park page will show (Weather::presentable_row). The cron
        // refreshes a park every 1 to 12 hours depending on how soon it next
        // meets; a shorter window here would blank the forecast for exactly the
        // parks whose next day is furthest out.
        $freshAt  = time() - Weather::SERVE_MAX_AGE_MIN * 60;

        $parks = [ ];
        foreach ($rows as $row) {
            $parkId = $row[ 'ParkId' ];

            $row[ 'HeraldryUrl' ] = '';
            if ($row[ 'HasHeraldry' ]) {
                $h = Ork3::$Lib->heraldry->GetHeraldryUrl([ 'Type' => 'Park', 'Id' => $parkId ]);
                $row[ 'HeraldryUrl' ] = is_array($h) ? (string) ($h[ 'Url' ] ?? '') : '';
            }
            unset($row[ 'HasHeraldry' ]);

            // The soonest upcoming meeting across the park's days.
            $row[ 'Next' ] = null;
            $days = $this->GetParkDays([ 'ParkId' => $parkId ]);
            $soonest = null;
            foreach ((array) ($days[ 'ParkDays' ] ?? [ ]) as $day) {
                if (!is_array($day)) {
                    continue;
                }
                $dates = ork_parkday_next_occurrences($day, $today, 1);
                if (empty($dates)) {
                    continue;
                }
                $key = $dates[ 0 ] . ' ' . (string) ($day[ 'Time' ] ?? '');
                if ($soonest === null || $key < $soonest[ 'key' ]) {
                    $soonest = [ 'key' => $key, 'date' => $dates[ 0 ], 'day' => $day ];
                }
            }
            if ($soonest !== null) {
                $details = $this->GetParkDetails([ 'ParkId' => $parkId ]);
                $place   = self::MeetingPlace($soonest[ 'day' ], is_array($details) ? $details : [ ]);
                $row[ 'Next' ] = [
                    'Date'        => $soonest[ 'date' ],
                    'TimeLabel'   => self::MeetingTimeLabel($soonest[ 'day' ][ 'Time' ] ?? ''),
                    'Purpose'     => trim((string) ($soonest[ 'day' ][ 'Purpose' ] ?? '')),
                    'VenueName'   => $place[ 'VenueName' ],
                    'AddressLine' => $place[ 'AddressLine' ],
                    'MapUrl'      => $place[ 'MapUrl' ],
                    'Online'      => !empty($soonest[ 'day' ][ 'Online' ]),
                ];
            }

            // The forecast for that day, when a recent one is on file.
            $row[ 'Weather' ] = null;
            $wxRow = $weather[ $parkId ] ?? null;
            if ($row[ 'Next' ] !== null && is_array($wxRow) && strtotime((string) ($wxRow[ 'fetched_at' ] ?? '')) >= $freshAt) {
                $f = Weather::forecast_from_row($wxRow, $row[ 'Next' ][ 'Date' ]);
                if (is_array($f) && $f[ 'hi_f' ] !== null) {
                    $row[ 'Weather' ] = [
                        'HighF'     => (int) round($f[ 'hi_f' ]),
                        'LowF'      => $f[ 'lo_f' ] !== null ? (int) round($f[ 'lo_f' ]) : null,
                        'PrecipPct' => $f[ 'precip_pct' ],
                    ];
                }
            }

            // How busy the park is, as a rounded figure; nothing at all for a
            // handful, which says more about record keeping than about the park.
            $row[ 'RecentPlayers' ] = self::FinderPlayersFigure((int) ($players[ $parkId ] ?? 0));
            // With no figure, a card still tells "a few" from "nobody at all".
            $row[ 'RecentSignIns' ] = (int) ($players[ $parkId ] ?? 0) > 0;

            $parks[] = $row;
        }

        return $parks;
    }

    /**
     * "When and where does this park meet", already resolved: recurrence rendered to
     * plain English, times formatted, venue names cleaned and addresses inherited from
     * the park record where the park day has none of its own. Any public surface — the
     * front door's park_meeting block, a mobile app, the SOAP API — gets the same
     * answer without re-deriving what an ork_parkday row means.
     *
     * Request: [ 'ParkId' => int, 'Limit' => int (optional, 0 = all) ].
     * Returns Meetings (resolved rows), Fallback (the park's own address, for a park
     * with no park-day records) and Directions (nl2br'd, NOT escaped — see
     * GetParkDetails).
     */
    public function GetPublicMeetingSchedule($request)
    {
        $park_id = (int) ($request[ 'ParkId' ] ?? 0);
        $limit   = (int) ($request[ 'Limit' ] ?? 0);
        $response = [ 'Status' => Success(), 'Meetings' => [ ], 'Fallback' => [ ], 'Directions' => '' ];
        if (!valid_id($park_id)) {
            $response[ 'Status' ] = InvalidParameter();
            return $response;
        }

        $park = $this->GetParkDetails([ 'ParkId' => $park_id ]);
        if (!is_array($park)) {
            $park = [ ];
        }

        $days = $this->GetParkDays([ 'ParkId' => $park_id ]);
        $days = (is_array($days) && is_array($days[ 'ParkDays' ] ?? null)) ? $days[ 'ParkDays' ] : [ ];
        $days = array_values(array_filter($days, 'is_array'));
        // In person first (usort is stable, so the ORK's own order holds within
        // each half): a newcomer is looking for somewhere to turn up, and with a
        // limit an online call must never push out the field meeting.
        usort($days, static function ($a, $b) {
            return (int) !empty($a[ 'Online' ]) <=> (int) !empty($b[ 'Online' ]);
        });
        if ($limit > 0) {
            $days = array_slice($days, 0, $limit);
        }

        foreach ($days as $day) {
            // An online meeting has no place to go to: no venue, no address (it
            // would otherwise inherit the park's) and no directions.
            $online = !empty($day[ 'Online' ]);
            $place  = $online
                ? [ 'VenueName' => '', 'AddressLine' => '', 'MapUrl' => '' ]
                : self::MeetingPlace($day, $park);
            $response[ 'Meetings' ][] = [
                'WhenLabel'   => self::MeetingWhenLabel($day),
                'TimeLabel'   => self::MeetingTimeLabel($day[ 'Time' ] ?? ''),
                'VenueName'   => $place[ 'VenueName' ],
                'AddressLine' => $place[ 'AddressLine' ],
                'MapUrl'      => $place[ 'MapUrl' ],
                'Purpose'     => trim((string) ($day[ 'Purpose' ] ?? '')),
                'Description' => trim((string) ($day[ 'Description' ] ?? '')),
                'Online'      => $online,
                'JoinUrl'     => $online ? self::MeetingJoinUrl($day) : '',
            ];
        }

        $response[ 'Fallback' ]   = self::MeetingPlace([ ], $park);
        $response[ 'Directions' ] = trim((string) ($park[ 'Directions' ] ?? ''));
        return $response;
    }

    /**
     * Which kinds of park day (online / in-person) fall on a date for a park.
     * Park days are public data. Uses the canonical recurrence math.
     */
    public function GetParkDayTypeForDate(int $parkId, string $date): array
    {
        $out = ['Status' => Success(), 'Online' => false, 'InPerson' => false];
        $dt = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$dt || $dt->format('Y-m-d') !== $date || !valid_id($parkId)) {
            $out['Status'] = InvalidParameter();
            return $out;
        }
        $days = $this->GetParkDays(['ParkId' => $parkId]);
        foreach ($days['ParkDays'] ?? [] as $pd) {
            if (ork_parkday_next_occurrences($pd, $date, 1, 1) !== [$date]) {
                continue;
            }
            if ((int)($pd['Online'] ?? 0) === 1) {
                $out['Online'] = true;
            } else {
                $out['InPerson'] = true;
            }
        }
        return $out;
    }

    public function PlayAmtgard($request)
    {
        $key = Ork3::$Lib->ghettocache->key($request);
        if (false && ($cache = Ork3::$Lib->ghettocache->get(__CLASS__ . '.' . __FUNCTION__, $key, 60)) !== false) {
            return $cache;
        }

        // This call is public (play.amtgard.com uses it without a token) and every
        // one of these values goes into the SQL text below, so each is forced to
        // the type it is meant to be before it gets there: coordinates and distance
        // to bounded numbers, limit to a bounded integer, dates to Y-m-d. Anything
        // that is not a number or a date is refused. Same treatment as
        // Event::PlayAmtgard.
        foreach (['latitude', 'longitude'] as $_coord) {
            if (!isset($request[$_coord]) || !is_numeric($request[$_coord])) {
                return ['Status' => InvalidParameter('A numeric latitude and longitude are required.')];
            }
        }
        $latitude  = (float) $request['latitude'];
        $longitude = (float) $request['longitude'];
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            return ['Status' => InvalidParameter('Latitude or longitude is out of range.')];
        }
        foreach (['distance', 'limit'] as $_num) {
            if (isset($request[$_num]) && !is_numeric($request[$_num])) {
                return ['Status' => InvalidParameter('Distance and limit must be numbers.')];
            }
        }
        $_start_ts = isset($request['start']) ? strtotime((string) $request['start']) : time();
        // No end date used to mean 1970, which matched nothing; a week ahead is
        // what the one known caller asks for.
        $_end_ts = isset($request['end']) ? strtotime((string) $request['end']) : strtotime('+1 week', (int) $_start_ts);
        if ($_start_ts === false || $_end_ts === false) {
            return ['Status' => InvalidParameter('Invalid date range.')];
        }
        $start = date("Y-m-d", $_start_ts);
        $end = date("Y-m-d", $_end_ts);
        // Miles. 3959 * acos(...) below never exceeds half the globe (~12,450).
        $distance = min(12500.0, max(1.0, (float) ($request['distance'] ?? 25)));
        $limit = min(100, max(1, (int) ($request['limit'] ?? 12)));

        $sql = "select * 
              from (
                SELECT 
                  d.*, p.kingdom_id, p.name park_name, k.name kingdom_name,
                  '$start' + interval mod(((c.day - weekday('$start')) + 7), 7) day next_day,
                  ( 3959 * acos( cos( radians($latitude) ) * cos( radians( d.latitude_d ) ) * cos( radians( d.longitude_d ) - radians($longitude) ) + sin( radians($latitude) ) * sin(radians(d.latitude_d)) ) ) AS distance 
                from 
                  ( select 
                      case sd.latitude when 0 then sp.latitude else sd.latitude end latitude_d,
                      case sd.longitude when 0 then sp.longitude else sd.longitude end longitude_d,
                      sd.*
                    from ork_parkday sd left join ork_park sp on sd.park_id = sp.park_id ) d
                  left join ork_day_convert c on d.week_day = c.dayname 
                  left join ork_park p on d.park_id = p.park_id
                    left join ork_kingdom k on p.kingdom_id = k.kingdom_id
                where
                  p.active = 'Active'
                having
                  next_day < '$end' and distance < $distance
                order by next_day asc, distance asc limit $limit) date_src";

        $r = $this->db->query($sql);
        $response = array();
        if ($r !== false && $r->size() > 0) {
            $response['ParkDays'] = array();
            while ($r->next()) {
                $response['ParkDays'][] = array(
                        'ParkdayId' => $r->parkday_id,
                        'KingdomId' => $r->kingdom_id,
                        'ParkId' => $r->park_id,
                        'ParkName' => $r->park_name,
                        'KingdomName' => $r->kingdom_name,
                        'Recurrence' => $r->recurrence,
                        'WeekOfMonth' => $r->week_of_month,
                        'WeekDay' => $r->week_day,
                        'MonthDay' => $r->month_day,
                        'Time' => $r->time,
                        'Purpose' => $r->purpose,
                        'Description' => $r->description,
                        'AlternateLocation' => $r->alternate_location,
                        'Address' => $r->address,
                        'City' => $r->city,
                        'Province' => $r->province,
                        'PostalCode' => $r->postal_code,
                        'GoogleGeocode' => $r->google_geocode,
                        'Latitude' => $r->latitude_d,
                        'Longitude' => $r->longitude_d,
                        'Location' => $r->location,
                        'MapUrl' => $r->map_url,
                        'LocationUrl' => $r->location_url,
                        'Distance' => $r->distance,
                        'NextDay' => $r->next_day
                    );
            }
            $response['Status'] = Success();
        } else {
            $response['Status'] = InvalidParameter();
        }
        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.' . __FUNCTION__, $key, $response);
    }

    public function GetParkAuthorizations($request)
    {
        $sql = "select authorization_id, username, a.mundane_id, role from " . DB_PREFIX . "authorization a left join " . DB_PREFIX . "mundane m on a.mundane_id = m.mundane_id where a.park_id = '" . mysql_real_escape_string($request[ 'ParkId' ]) . "' and system=0";
        $r = $this->db->query($sql);
        $response = [ ];
        $response[ 'Authorizations' ] = [ ];
        if ($r !== false && $r->size() > 0) {
            $response[ 'Status' ] = Success();
            while ($r->next()) {
                $response[ 'Authorizations' ][] = [
                    'AuthorizationId' => $r->authorization_id,
                    'UserName'        => $r->username,
                    'MundaneId'       => $r->mundane_id,
                    'Role'            => $r->role,
                ];
            }
        } else {
            $response[ 'Status' ] = InvalidParameter(null, 'Problem processing request.');
        }
        return $response;
    }

    public function park_geocode_h($geocode = null, & $parkobject = null)
    {
        $parkobject = is_null($parkobject) ? $this->park : $parkobject;
        logtrace('park_geocode_h', $parkobject);

        if (trimlen($geocode) > 0) {
            $details = Common::Geocode(null, null, null, null, $geocode);
        } else {
            $details = Common::Geocode($parkobject->address, $parkobject->city, $parkobject->province, $parkobject->postal_code);
        }
        if ($details[ 'status' ] == 'OVER_QUERY_LIMIT') {
            return;
        }
        $geocode = json_decode($details[ 'Geocode' ]);
        $parkobject->latitude = $geocode->results[ 0 ]->geometry->location->lat;
        $parkobject->longitude = $geocode->results[ 0 ]->geometry->location->lng;
        $parkobject->google_geocode = $details[ 'Geocode' ];
        $parkobject->location = $details[ 'Location' ];
        $parkobject->address = $details[ 'Address' ];
        if (isset($details[ 'City' ])) {
            $parkobject->city = $details[ 'City' ];
        }
        if (isset($details[ 'Province' ])) {
            $parkobject->province = $details[ 'Province' ];
        }
        if (isset($details[ 'PostalCode' ])) {
            $parkobject->postal_code = $details[ 'PostalCode' ];
        }
    }

    public function ParkGeocode($park_id)
    {
        $parkobject = is_null($parkobject) ? $this->park : $parkobject;

        $parkobject->clear();
        $parkobject->park_id = $park_id;
        if ($parkobject->find()) {
            do {
                if ($parkobject->park_id == $park_id && $this->park_geocode_h(null, $parkobject)) {
                    $parkobject->save();
                }
            } while ($parkobject->next());
        }
        self::BustParkMemo($park_id);
    }

    public function unique_username($name)
    {
        $srcname = $name;
        $found = false;
        while (!$found) {
            $this->park->clear();
            $this->park->name = $name;
            if ($this->park->find()) {
                $name = $srcname . '-' . substr(md5(microtime()), 0, 3);
            } else {
                $found = true;
            }
        }
        return $name;
    }

    public function CreatePark($request)
    {
        // Park creation is GLOBAL ADMIN ONLY, by design. Kingdom monarchy does not
        // create parks; neither do park-level officers. Cross-kingdom park
        // operations (TransferPark, MergeParks) are likewise admin-only.
        //
        // The scope id is passed as 0 deliberately. HasAuthority ignores the id for
        // AUTH_ADMIN -- only all-zero-scope admin grants ever match it -- so passing
        // a KingdomId here (as this call previously did) reads as a per-kingdom
        // check that does not exist. The explicit 0 states the actual semantics.
        $kingdom_id = (int)($request['KingdomId'] ?? 0);
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if ($mundane_id > 0 && valid_id($kingdom_id)
            && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, 0, AUTH_CREATE)
        ) {
            $this->log->Write('Park', $mundane_id, LOG_ADD, $request);
            $request[ 'Name' ] = $this->unique_username(trim($request[ 'Name' ]));
            $this->park->clear();
            $this->park->kingdom_id     = $request[ 'KingdomId' ];
            $this->park->name           = $request[ 'Name' ];
            $this->park->abbreviation   = strtoupper($request[ 'Abbreviation' ]);
            $this->park->active         = 'Active';
            $this->park->modified       = date("Y-m-d H:i:s", time());
            $this->park->parktitle_id   = $request[ 'ParkTitleId' ];
            $this->park->url            = '';
            $this->park->address        = '';
            $this->park->city           = '';
            $this->park->province       = '';
            $this->park->postal_code    = '';
            $this->park->google_geocode = '';
            $this->park->latitude       = 0;
            $this->park->longitude      = 0;
            $this->park->location       = '';
            $this->park->map_url        = '';
            $this->park->description    = '';
            $this->park->directions     = '';
            $this->park->save();
            $new_park_id = (int)$this->park->park_id;
            self::BustParkMemo($new_park_id);
            $t = new Treasury();
            $t->create_accounts($mundane_id, 'park', $new_park_id, $request[ 'KingdomId' ]);
            $c = new Common();
            // Auths for a pricipality's officers travel with the mundane record, so we have to handle that @ the SetOfficer level
            $c->create_officers($request[ 'KingdomId' ], $new_park_id, 0);
            $c->create_events($request[ 'KingdomId' ], $new_park_id);
            if (strlen($request[ 'Heraldry' ])) {
                Ork3::$Lib->heraldry->SetParkHeraldry($request);
            }
            Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . __FUNCTION__, $request, 'Park', $new_park_id, null, [
                'park_id'      => $new_park_id,
                'kingdom_id'   => (int)$request['KingdomId'],
                'name'         => $request['Name'],
                'abbreviation' => strtoupper($request['Abbreviation']),
                'parktitle_id' => (int)$request['ParkTitleId'],
            ]);
            Ork3::$Lib->report->bustKingdomParkAverageCaches((int) $request['KingdomId']);
            $response = Success($new_park_id);
        } else {
            $response = NoAuthorization();
        }
        return $response;
    }

    public function SetParkDetails($request)
    {
        logtrace("SetParkDetails", $request);
        $this->park->clear();
        if (trimlen($request[ 'Name' ]) > 0) {
            $this->park->name = trim($request[ 'Name' ]);
            if ($this->park->find()) {
                if ($this->park->park_id != $request[ 'ParkId' ]) {
                    return InvalidParameter('This park name already exists.');
                }
            }
        }
        $this->park->clear();
        $this->park->park_id = $request[ 'ParkId' ];
        if ($this->park->find()) {
            if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request[ 'Token' ])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $request[ 'ParkId' ], AUTH_EDIT)
            ) {
                // Snapshot prior park state for the audit log before any field changes.
                $_audit_prior = [
                    'name'         => $this->park->name,
                    'abbreviation' => $this->park->abbreviation,
                    'parktitle_id' => (int)$this->park->parktitle_id,
                    'kingdom_id'   => (int)$this->park->kingdom_id,
                    'active'       => $this->park->active,
                    'url'          => $this->park->url,
                    'address'      => $this->park->address,
                    'city'         => $this->park->city,
                    'province'     => $this->park->province,
                    'postal_code'  => $this->park->postal_code,
                    'directions'   => $this->park->directions,
                    'description'  => $this->park->description,
                    'map_url'      => $this->park->map_url,
                ];
                $this->log->Write('Park', $mundane_id, LOG_EDIT, $request);
                $this->park->modified = date("Y-m-d H:i:s", time());

                if (Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $this->park->kingdom_id, AUTH_EDIT)) {
                    $this->park->name = trimlen($request[ 'Name' ]) == 0 ? $this->park->name : $request[ 'Name' ];
                    $this->park->abbreviation = trimlen($request[ 'Abbreviation' ]) == 0 ? strtoupper($this->park->abbreviation) : strtoupper($request[ 'Abbreviation' ]);
                    $parktitle = new yapo($this->db, DB_PREFIX . 'parktitle');
                    $parktitle->clear();
                    if (isset($request[ 'ParkTitleId' ]) && $request[ 'ParkTitleId' ] != $this->park->parktitle_id) {
                        $parktitle->parktitle_id = $request[ 'ParkTitleId' ];
                        if ($parktitle->find()) {
                            $this->park->parktitle_id = $request[ 'ParkTitleId' ];
                        }
                    }
                    $this->park->active = trimlen($request[ 'Active' ]) == 0 ? $this->park->active : $request[ 'Active' ];
                }

                $address_change = false;

                if (isset($request[ 'Address' ]) && ($this->park->address != $request[ 'Address' ] || trimlen($this->park->location) == 0)) {
                    $address_change = true;
                }

                $this->park->url = isset($request[ 'Url' ]) ? ($request[ 'Url' ]) : $this->park->url;
                $this->park->address = isset($request[ 'Address' ]) ? ($request[ 'Address' ]) : $this->park->address;
                $this->park->city = isset($request[ 'City' ]) ? ($request[ 'City' ]) : $this->park->city;
                $this->park->province = isset($request[ 'Province' ]) ? ($request[ 'Province' ]) : $this->park->province;
                $this->park->postal_code = isset($request[ 'PostalCode' ]) ? ($request[ 'PostalCode' ]) : $this->park->postal_code;
                $this->park->directions = isset($request[ 'Directions' ]) ? ($request[ 'Directions' ]) : $this->park->directions;
                $this->park->description = isset($request[ 'Description' ]) ? ($request[ 'Description' ]) : $this->park->description;
                $this->park->map_url = isset($request[ 'MapUrl' ]) ? ($request[ 'MapUrl' ]) : $this->park->map_url;

                $this->park->save();
                self::BustParkMemo($request[ 'ParkId' ]);
                $this->park->clear();
                $this->park->park_id = $request[ 'ParkId' ];
                if ($this->park->find()) {

                    if ($address_change) {
                        if (isset($request[ 'GeoCode' ]) && trimlen($request[ 'GeoCode' ]) > 0) {
                            $this->park_geocode_h($request[ 'GeoCode' ]);
                        } else {
                            $this->park_geocode_h();
                        }
                    }

                    if ($request[ 'KingdomId' ] > 0 && $this->park->kingdom_id != $request[ 'KingdomId' ]) {
                        // Seriously? You couldn't work it out somehow?
                        // AKA Blackspire Code, AKA Golden Plains Exception
                        if (Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, $request[ 'KingdomId' ], AUTH_ADMIN)) {
                            $this->park->kingdom_id = $request[ 'KingdomId' ];
                        } else {
                            $response = Warning('You do not have permissions to move this Park [' . $this->park->park_id . ', ' . $this->park->kingdom_id . '] to another Kingdom [' . $request[ 'KingdomId' ] . '].');
                        }
                    }

                    if (strlen($request[ 'Heraldry' ])) {
                        Ork3::$Lib->heraldry->SetParkHeraldry($request);
                    }

                    $this->park->save();
                    self::BustParkMemo($request[ 'ParkId' ]);
                    $_audit_post = [
                        'name'         => $this->park->name,
                        'abbreviation' => $this->park->abbreviation,
                        'parktitle_id' => (int)$this->park->parktitle_id,
                        'kingdom_id'   => (int)$this->park->kingdom_id,
                        'active'       => $this->park->active,
                        'url'          => $this->park->url,
                        'address'      => $this->park->address,
                        'city'         => $this->park->city,
                        'province'     => $this->park->province,
                        'postal_code'  => $this->park->postal_code,
                        'directions'   => $this->park->directions,
                        'description'  => $this->park->description,
                        'map_url'      => $this->park->map_url,
                    ];
                    $_audit_req = $request;
                    unset($_audit_req[ 'Token' ], $_audit_req[ 'GeoCode' ]);
                    $_heraldry_uploaded = !empty($request[ 'Heraldry' ]);
                    if ($_heraldry_uploaded) {
                        $_audit_req[ 'Heraldry' ] = [ 'uploaded' => true, 'bytes' => strlen((string)$request[ 'Heraldry' ]) ];
                    } else {
                        unset($_audit_req[ 'Heraldry' ]);
                    }
                    // Skip the audit row when nothing actually changed. The Kingdom Park
                    // configuration page POSTs SetParkDetails for every park on save,
                    // not just the one the user touched — without this suppression that
                    // produces N rows per click for N parks.
                    $_changed = $_heraldry_uploaded;
                    if (!$_changed) {
                        foreach ($_audit_prior as $_k => $_v) {
                            if ((string)($_audit_post[ $_k ] ?? '') !== (string)$_v) {
                                $_changed = true;
                                break;
                            }
                        }
                    }
                    if ($_changed) {
                        Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . __FUNCTION__, $_audit_req, 'Park', (int)$this->park->park_id, $_audit_prior, $_audit_post);
                    }
                    $response = Success($this->park->park_id);
                } else {
                    $response = InvalidParameter('ParkId could not be found.');
                }
            } else {
                $response = NoAuthorization('You do not have permissions to perform this action: ' . $mundane_id);
            }
        } else {
            $response = InvalidParameter('ParkId could not be found.');
        }
        return $response;
    }

    public function SetOfficer($request)
    {
        // Check for Principality Details, and create auths for Principality concurrently
        $response = [ ];
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request[ 'Token' ])) > 0
            && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $request[ 'ParkId' ], AUTH_EDIT)
        ) {
            if (Legend::isLegend((int)($request['MundaneId'] ?? 0))) {
                return NoAuthorization(Legend::REFUSED);
            }
            if (!isset($request['KingdomId'])) {
                if (!isset($request['ParkId'])) {
                    return InvalidParameter('Either ParkId or KingdomId must be set to update officers.');
                }
                $kingdomId = $this->GetParkKingdomId($request[ 'ParkId' ]);
            } else {
                $kingdomId = $request['KingdomId'];
            }
            // Look up the current officer first so we can suppress the audit when
            // the UI re-submits an unchanged assignment (the Bellhollow form fires
            // SetOfficer once per role on every save).
            $_priorOfficer = new yapo($this->db, DB_PREFIX . 'officer');
            $_priorOfficer->clear();
            $_priorOfficer->park_id = (int)$request[ 'ParkId' ];
            $_priorOfficer->role    = $request[ 'Role' ];
            $_priorMundaneId = $_priorOfficer->find() ? (int)$_priorOfficer->mundane_id : 0;

            $c = new Common();
            $c->set_officer($kingdomId, $request[ 'ParkId' ], $request[ 'MundaneId' ], $request[ 'Role' ]);

            if ($_priorMundaneId !== (int)$request[ 'MundaneId' ]) {
                $_audit_req = $request;
                unset($_audit_req[ 'Token' ]);
                Ork3::$Lib->dangeraudit->audit(
                    __CLASS__ . '::' . __FUNCTION__,
                    $_audit_req,
                    'Park',
                    (int)$request[ 'ParkId' ],
                    [ 'MundaneId' => $_priorMundaneId, 'Role' => $request[ 'Role' ] ],
                    [
                        'ParkId'    => (int)$request[ 'ParkId' ],
                        'KingdomId' => (int)$kingdomId,
                        'MundaneId' => (int)$request[ 'MundaneId' ],
                        'Role'      => $request[ 'Role' ],
                    ]
                );
            }
        } else {
            $response = NoAuthorization();
        }
        return $response;
    }

    public function VacateOfficer($request)
    {
        $response = [ ];
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request[ 'Token' ])) > 0
            && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $request[ 'ParkId' ], AUTH_EDIT)
        ) {
            $kingdomId = $this->GetParkKingdomId($request[ 'ParkId' ]);
            $_priorOfficer = new yapo($this->db, DB_PREFIX . 'officer');
            $_priorOfficer->clear();
            $_priorOfficer->park_id = (int)$request[ 'ParkId' ];
            $_priorOfficer->role    = $request[ 'Role' ];
            $_priorMundaneId = $_priorOfficer->find() ? (int)$_priorOfficer->mundane_id : 0;

            $c = new Common();
            $c->set_officer($kingdomId, $request[ 'ParkId' ], 0, $request[ 'Role' ]);

            if ($_priorMundaneId > 0) {
                $_audit_req = $request;
                unset($_audit_req[ 'Token' ]);
                Ork3::$Lib->dangeraudit->audit(
                    __CLASS__ . '::' . __FUNCTION__,
                    $_audit_req,
                    'Park',
                    (int)$request[ 'ParkId' ],
                    [ 'MundaneId' => $_priorMundaneId, 'Role' => $request[ 'Role' ] ],
                    [
                        'ParkId'    => (int)$request[ 'ParkId' ],
                        'KingdomId' => (int)$kingdomId,
                        'Role'      => $request[ 'Role' ],
                    ]
                );
            }
        } else {
            $response = NoAuthorization();
        }
        return $response;
    }

    public function RetirePark($request)
    {
        return $this->WafflePark($request, 'Retired');
    }

    public function RestorePark($request)
    {
        return $this->WafflePark($request, 'Active');
    }

    public function WafflePark($request, $waffle)
    {
        $response = [ ];
        $this->park->clear();
        $this->park->park_id = $request[ 'ParkId' ];
        if ($this->park->find()) {
            if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request[ 'Token' ])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $this->park->kingdom_id, AUTH_EDIT)
            ) {
                $_prior_active = $this->park->active;
                $this->log->Write('Park', $mundane_id, 'Active' == $waffle ? LOG_RESTORE : LOG_RETIRE, $request);
                $this->park->active = $waffle;
                $this->park->save();
                self::BustParkMemo($request[ 'ParkId' ]);
                $_audit_req = $request;
                unset($_audit_req[ 'Token' ]);
                // Synthetic method name so the audit log distinguishes Retire from Restore.
                $_call = ('Active' == $waffle) ? (__CLASS__ . '::RestorePark') : (__CLASS__ . '::RetirePark');
                Ork3::$Lib->dangeraudit->audit($_call, $_audit_req, 'Park', (int)$request[ 'ParkId' ], [ 'active' => $_prior_active ], [ 'active' => $waffle ]);
                $response = Success();
            } else {
                $response = NoAuthorization();
            }
        } else {
            $response = InvalidParameter(null, 'Problem processing request.');
        }
        return $response;
    }
}
