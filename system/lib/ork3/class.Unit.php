<?php

class Unit extends Ork3
{
    public function __construct()
    {
        parent::__construct();
        $this->unit = new yapo($this->db, DB_PREFIX . 'unit');
        $this->members = new yapo($this->db, DB_PREFIX . 'unit_mundane');
    }

    public function MergeUnits($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) === 0) {
            return NoAuthorization();
        }
        if (!Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'unit.edit', 'unit', $request['FromUnitId'], AUTH_CREATE)
            || !Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'unit.edit', 'unit', $request['ToUnitId'], AUTH_CREATE)) {
            return NoAuthorization();
        }

        $to   = (int)$request['ToUnitId'];
        $from = (int)$request['FromUnitId'];

        if (!valid_id($to) || !valid_id($from) || $to === $from) {
            return InvalidParameter('Invalid unit IDs for merge.');
        }

        // Snapshot the unit row before deleting it -- this hard-delete previously
        // ran with no audit call at all, so a merged-away unit left no record of
        // what it had been.
        $this->unit->clear();
        $this->unit->unit_id = $from;
        if (!$this->unit->find()) {
            return InvalidParameter('Source unit not found.');
        }
        $prior_state = [
            'unit_id'     => (int)$this->unit->unit_id,
            'name'        => $this->unit->name,
            'type'        => $this->unit->type,
            'description' => $this->unit->description,
            'history'     => $this->unit->history,
            'url'         => $this->unit->url,
            'active'      => $this->unit->active,
        ];
        $member_ids = array_keys($this->_active_member_roles($from));

        // BeginTrans/CommitTrans/RollbackTrans did not exist on the DB layer at
        // all, so this method fataled on line one with "Call to undefined method
        // YapoMysql::BeginTrans()" and had never executed. They are implemented
        // on YapoMysql now. The old guards used query(), which always returns a
        // YapoResultSet object and is therefore always truthy -- so even once the
        // transaction worked, a failed statement would have gone unnoticed.
        // ExecuteChecked reports real failure.
        $statements = [
            'unit_mundane update' => "update " . DB_PREFIX . "unit_mundane set unit_id = " . $to . " where unit_id = " . $from,
            'authorization update' => "update `" . DB_PREFIX . "authorization` set unit_id = " . $to . " where unit_id = " . $from,
            'awards update' => "update " . DB_PREFIX . "awards set unit_id = " . $to . " where unit_id = " . $from,
            'event update' => "update " . DB_PREFIX . "event set unit_id = " . $to . " where unit_id = " . $from,
            'participant update' => "update " . DB_PREFIX . "participant set unit_id = " . $to . " where unit_id = " . $from,
            'mundane update' => "update " . DB_PREFIX . "mundane set company_id = " . $to . " where company_id = " . $from,
            'unit delete' => "delete from " . DB_PREFIX . "unit where unit_id = " . $from,
        ];

        $this->db->BeginTrans();
        try {
            foreach ($statements as $label => $sql) {
                $this->db->Clear();
                if (!$this->db->ExecuteChecked($sql)) {
                    throw new Exception($label . ' failed');
                }
            }
            $this->db->CommitTrans();
        } catch (Exception $e) {
            $this->db->RollbackTrans();
            return array('Status' => 1, 'Error' => 'MergeUnits failed', 'Detail' => $e->getMessage());
        }

        Ork3::$Lib->dangeraudit->audit(
            __CLASS__ . '::' . __FUNCTION__,
            $request,
            'Unit',
            $from,
            $prior_state,
            ['merged_into_unit_id' => $to, 'members_moved' => count($member_ids)]
        );

        foreach ($member_ids as $mid) {
            $ck = Ork3::$Lib->ghettocache->key(['MundaneId' => $mid, 'IncludeCompanies' => 1, 'IncludeHouseHolds' => 1, 'IncludeEvents' => 1, 'ActiveOnly' => 1, 'Lightweight' => 1]);
            Ork3::$Lib->ghettocache->bust('Report.UnitSummary', $ck);
        }
        return Success();
    }

    public function ConvertToHousehold($request)
    {
        logtrace('ConvertToHousehold', $request);
        // The officer arm is resolved from the TARGET unit's roster scope, not from
        // the requester's own kingdom record.
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
            && (Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'unit.convert', 'unit', $request['UnitId'], AUTH_CREATE)
                || Ork3::$Lib->authorization->HasUnitOfficerAuthority($mundane_id, (int)$request['UnitId']))) {

            $this->unit->clear();
            $this->unit->unit_id = $request['UnitId'];
            if ($this->unit->find() && $this->unit->type == 'Company') {
                $this->unit->type = 'Household';
                $this->unit->save();
                return Success();
            } else {
                return InvalidParameter();
            }
        }
        return NoAuthorization();
    }

    public function ConvertToCompany($request)
    {
        logtrace('ConvertToCompany', $request);
        // The officer arm is resolved from the TARGET unit's roster scope, not from
        // the requester's own kingdom record.
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
            && (Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'unit.convert', 'unit', $request['UnitId'], AUTH_CREATE)
                || Ork3::$Lib->authorization->HasUnitOfficerAuthority($mundane_id, (int)$request['UnitId']))) {

            $this->unit->clear();
            $this->unit->unit_id = $request['UnitId'];
            if ($this->unit->find() && $this->unit->type == 'Household') {
                $this->unit->type = 'Company';
                $this->unit->save();
                return Success();
            } else {
                return InvalidParameter();
            }
        }
        return NoAuthorization();
    }

    public function AddAward($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) === 0) {
            return NoAuthorization();
        }

        $mundane = new yapo($this->db, DB_PREFIX . 'mundane');
        $mundane->clear();
        $mundane->mundane_id = $mundane_id;
        if (!$mundane->find()) {
            return InvalidParameter();
        }
        $authorizer = array( 'KingdomId' => $mundane->kingdom_id, 'ParkId' => $mundane->park_id );

        if (valid_id($request['AwardId'])) {
            list($request['KingdomAwardId'], $request['AwardId']) = Ork3::$Lib->award->LookupAward(array('KingdomId' => $request['KingdomId'], 'AwardId' => $request['AwardId']));
        } elseif (valid_id($request['KingdomAwardId'])) {
            list($kingdom_id, $request['AwardId']) = Ork3::$Lib->award->LookupKingdomAward(array('KingdomAwardId' => $request['KingdomAwardId']));
        }
        if (valid_id($mundane_id)
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'player.award.manage', 'park', $authorizer['ParkId'], AUTH_EDIT)) {
            $given_by = null;
            if (valid_id($request['GivenById'])) {
                $given_by = $this->GetPlayer(array('MundaneId' => $request['GivenById']));
                if (empty($given_by['Player'])) {
                    $given_by = null;
                }
            }
            if (valid_id($request['ParkId']) && valid_id($request['GivenById']) && !empty($given_by['Player']['ParkId'])) {
                $Park = new Park();
                $park_info = $Park->GetParkShortInfo(array( 'ParkId' => $given_by['Player']['ParkId'] ));
                if ($park_info['Status']['Status'] != 0) {
                    return InvalidParameter('Invalid Parameter 2');
                }
            }
            $awards = new yapo($this->db, DB_PREFIX . 'awards');
            $awards->clear();
            $awards->kingdomaward_id = $request['KingdomAwardId'];
            $awards->award_id = $request['AwardId'];
            $awards->custom_name = $request['CustomName'];
            $awards->unit_id = $request['RecipientId'];
            $awards->rank = $request['Rank'];
            $awards->date = $request['Date'];
            $awards->given_by_id = $request['GivenById'];
            $awards->at_park_id = valid_id($request['ParkId']) ? $request['ParkId'] : 0;
            $awards->at_kingdom_id = valid_id($request['KingdomId']) ? $request['KingdomId'] : 0;
            $awards->at_event_id = valid_id($request['EventId']) ? $request['EventId'] : 0;
            $awards->note = $request['Note'];
            // If no event, then go Park!
            if ($given_by !== null) {
                $awards->park_id = valid_id($given_by['Player']['ParkId']) ? $given_by['Player']['ParkId'] : 0;
                // If no event and valid parkid, go Park! Otherwise, go Kingdom.  Unless it's an event.  Then go ... ZERO!
                $awards->kingdom_id = valid_id($given_by['Player']['KingdomId']) ? $given_by['Player']['KingdomId'] : 0;
            }
            // Events are awesome.
            $awards->save();
            return Success($awards->awards_id);
        } else {
            return NoAuthorization('No Authorization');
        }
    }

    public function GetUnit($request)
    {
        $this->unit->clear();
        $this->unit->unit_id = $request['UnitId'];
        $response = array();
        if (valid_id($request['UnitId']) && $this->unit->find()) {
            $response['Status'] = Success();
            $response['Unit'] = array(
                    'UnitId' => $this->unit->unit_id,
                    'Type' => $this->unit->type,
                    'HasHeraldry' => $this->unit->has_heraldry,
                    'Name' => $this->unit->name,
                    'Description' => $this->unit->description,
                    'Url' => $this->unit->url,
                    'History' => $this->unit->history,
                    'Active' => $this->unit->active
                );
            // Hydrate banner fields via raw DataSet (avoids Yapo schema-cache misses)
            global $DB;
            $DB->Clear();
            $_bn = $DB->DataSet('SELECT has_banner, banner_show_logo, banner_vignette, banner_offset_x, banner_offset_y FROM ork_unit WHERE unit_id = ' . (int)$this->unit->unit_id);
            if ($_bn && $_bn->Next()) {
                $response['Unit']['HasBanner']      = (int)$_bn->has_banner;
                $response['Unit']['BannerShowLogo'] = (int)$_bn->banner_show_logo;
                $response['Unit']['BannerVignette'] = (int)$_bn->banner_vignette;
                $response['Unit']['BannerOffsetX']  = (int)$_bn->banner_offset_x;
                $response['Unit']['BannerOffsetY']  = (int)$_bn->banner_offset_y;
            }
        } else {
            $response['Status'] = InvalidParameter();
        }
        return $response;
    }

    public function AddMember($request)
    {
        if (!valid_id($request['MundaneId'])) {
            return InvalidParameter();
        }
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        // The officer arm is resolved from the TARGET unit's roster scope, not from
        // the requester's own kingdom record.
        if ($mundane_id > 0
                && (Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'unit.member.manage', 'unit', $request['UnitId'], AUTH_CREATE)
                    || Ork3::$Lib->authorization->HasUnitOfficerAuthority($mundane_id, (int)$request['UnitId']))) {
            logtrace("AddMember", $request);
            return $this->add_member_h($request);
        }
        return NoAuthorization();
    }

    public function SetMember($request)
    {
        $this->members->clear();
        $this->members->unit_mundane_id = $request['UnitMundaneId'];
        if (valid_id($request['UnitMundaneId']) && $this->members->find()) {
            $unit_id = $this->members->unit_id;
            if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                    && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'unit.member.manage', 'unit', $unit_id, AUTH_CREATE)) {
                $this->members->clear();
                $this->members->unit_mundane_id = $request['UnitMundaneId'];
                $this->members->find();
                // A Legend's active state is frozen; an unchanged save (role, title) still works.
                if ($request['Active'] !== $this->members->active
                        && Legend::isLegend((int)$this->members->mundane_id)) {
                    return NoAuthorization(Legend::REFUSED);
                }
                $this->members->active = $request['Active'];
                $this->members->role = $request['Role'];
                $this->members->title = $request['Title'];
                $this->members->save();
                return Success();
            }
            return NoAuthorization();
        }
        return InvalidParameter();
    }

    public function _translate_unitmundane($unit_mundane_id)
    {
        $this->members->clear();
        $this->members->unit_mundane_id = $unit_mundane_id;
        if ($this->members->find()) {
            return array($this->members->mundane_id, $this->members->unit_id);
        }
        return array(0,0);
    }

    public function RetireMember($request)
    {
        logtrace("RetireMember", $request);
        list($member_id, $unit_id) = $this->_translate_unitmundane($request['UnitMundaneId']);
        logtrace('Retire Member:', array($member_id, $unit_id));
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && (Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'unit.member.manage', 'unit', $unit_id, AUTH_CREATE)
                    || $mundane_id == $member_id)) {
            $this->members->clear();
            $this->members->unit_mundane_id = $request['UnitMundaneId'];
            if (!$this->members->find()) {
                return InvalidParameter();
            }
            // Spec: a Legend's unit memberships stay; nobody retires or removes one.
            if (Legend::isLegend((int)$this->members->mundane_id)) {
                return NoAuthorization(Legend::REFUSED);
            }
            $mundane_id = $this->members->mundane_id;
            $unit_id = $this->members->unit_id;
            logtrace("RetireMember()", array($mundane_id, $unit_id));
            $prior_state = [
                'unit_mundane_id' => (int)$this->members->unit_mundane_id,
                'unit_id'         => (int)$unit_id,
                'mundane_id'      => (int)$mundane_id,
                'role'            => $this->members->role,
                'title'           => $this->members->title,
                'active'          => $this->members->active,
            ];
            $this->members->active = 'Retired';
            $this->members->save();
            logtrace("RetireMember()", $this->members->lastSql());
            // Retiring a member also strips their unit authority below, and wrote
            // no audit row at all.
            Ork3::$Lib->dangeraudit->audit(
                __CLASS__ . '::' . __FUNCTION__,
                $request,
                'Unit',
                (int)$unit_id,
                $prior_state,
                ['unit_id' => (int)$unit_id, 'mundane_id' => (int)$mundane_id, 'active' => 'Retired']
            );
            $auths = Ork3::$Lib->authorization->GetAuthorizations(array('MundaneId' => $mundane_id));
            foreach ($auths['Authorizations'] as $k => $auth) {
                if ($auth['Type'] == AUTH_UNIT && $auth['Id'] == $unit_id) {
                    Ork3::$Lib->authorization->remove_auth_h(array('AuthorizationId' => $auth['AuthorizationId']));
                    break;
                }
            }
            return Success();
        }
        return NoAuthorization();
    }

    public function RemoveMember($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'unit.member.manage', 'unit', $request['UnitId'], AUTH_CREATE)) {
            $this->members->clear();
            $this->members->unit_mundane_id = $request['UnitMundaneId'];
            if (!$this->members->find()) {
                return InvalidParameter();
            }
            // Spec: a Legend's unit memberships stay; nobody retires or removes one.
            if (Legend::isLegend((int)$this->members->mundane_id)) {
                return NoAuthorization(Legend::REFUSED);
            }
            $mundane_id = $this->members->mundane_id;
            $unit_id = $this->members->unit_id;
            if ($this->members->unit_id != $request['UnitId']) {
                return NoAuthorization();
            }
            // Hard-deleting a roster row wrote no audit record of who was removed.
            $prior_state = [
                'unit_mundane_id' => (int)$this->members->unit_mundane_id,
                'unit_id'         => (int)$unit_id,
                'mundane_id'      => (int)$mundane_id,
                'role'            => $this->members->role,
                'title'           => $this->members->title,
                'active'          => $this->members->active,
            ];
            $this->members->delete();
            Ork3::$Lib->dangeraudit->audit(
                __CLASS__ . '::' . __FUNCTION__,
                $request,
                'Unit',
                (int)$unit_id,
                $prior_state,
                null
            );
            $auths = Ork3::$Lib->authorization->GetAuthorizations(array('MundaneId' => $mundane_id));
            foreach ($auths['Authorizations'] as $k => $auth) {
                if ($auth['Type'] == AUTH_UNIT && $auth['Id'] == $unit_id) {
                    Ork3::$Lib->authorization->remove_auth_h(array('AuthorizationId' => $auth['AuthorizationId']));
                    break;
                }
            }
            return Success();
        }
        return NoAuthorization();
    }

    public function CreateUnit($request)
    {
        logtrace("CreateUnit()", $request);
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0) {

            $this->unit->clear();
            if (!in_array($request['Type'], array('Company', 'Household', 'Event'))) {
                return InvalidParameter('Invalid unit type.');
            }
            if (!empty($request['Url']) && !preg_match('#^https?://#i', $request['Url'])) {
                return InvalidParameter('Invalid URL.');
            }
            $this->unit->name = $request['Name'];
            $this->unit->type = $request['Type'];
            $this->unit->description = trim($request['Description']);
            $this->unit->history = trim($request['History']);
            $this->unit->url = $request['Url'];
            $this->unit->modified = date("Y-m-d H:i:s");
            $this->unit->save();
            $request['UnitId'] = $this->unit->unit_id;

            // Unit creation wrote no audit row. Placed here so it fires on every
            // path, including the Anonymous early return below. Heraldry is a
            // base64 image blob and is deliberately kept out of the audit payload.
            $_audit_req = $request;
            unset($_audit_req['Heraldry']);
            Ork3::$Lib->dangeraudit->audit(
                __CLASS__ . '::' . __FUNCTION__,
                $_audit_req,
                'Unit',
                (int)$this->unit->unit_id,
                null,
                [
                    'unit_id'     => (int)$this->unit->unit_id,
                    'name'        => $this->unit->name,
                    'type'        => $this->unit->type,
                    'url'         => $this->unit->url,
                    'created_by'  => (int)$mundane_id,
                ]
            );

            if (strlen($request['Heraldry']) > 0) {
                logtrace("CreateUnit() :2", $request);
                Ork3::$Lib->heraldry->SetUnitHeraldry($request);
            }

            if ($request['Anonymous']
                    && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, 0, AUTH_CREATE)) {
                return Success($request['UnitId']);
            }
            if ($this->unit->type == 'Company') {
                $mundane = new yapo($this->db, DB_PREFIX . 'mundane');
                $mundane->mundane_id = $mundane_id;
                $mundane->find();
                $mundane->company_id = $this->unit->unit_id;
                $mundane->save();
            }

            Ork3::$Lib->authorization->add_auth_h(array('MundaneId' => $mundane_id, 'Type' => AUTH_UNIT, 'Id' => $this->unit->unit_id, 'Role' => AUTH_CREATE));

            $request['MundaneId'] = $mundane_id;
            switch ($this->unit->type) {
                case 'Company': $request['Role'] = 'captain';
                    break;
                case 'Household': $request['Role'] = 'lord';
                    break;
                case 'Event': $request['Role'] = 'organizer';
                    break;
                default: $request['Role'] = 'member';
                    break;
            }
            $request['Title'] = 'Founder';
            $request['Active'] = 1;
            $this->add_member_h($request);

            return Success($request['UnitId']);

        } else {
            return NoAuthorization();
        }
    }

    public function SetUnit($request)
    {
        logtrace("SetUnit()", $request);
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'unit.edit', 'unit', $request['UnitId'], AUTH_CREATE)) {
            logtrace("SetUnit() :Secure", null);
            $this->unit->clear();
            $this->unit->unit_id = $request['UnitId'];
            $this->unit->find();
            if (!empty($request['Url']) && !preg_match('#^https?://#i', $request['Url'])) {
                return InvalidParameter('Invalid URL.');
            }
            $this->unit->name = $request['Name'];
            $this->unit->description = trim($request['Description']);
            $this->unit->history = trim($request['History']);
            $this->unit->url = $request['Url'];
            $this->unit->save();
            if (strlen($request['Heraldry'])) {
                logtrace("SetUnit() :SetUnitHeraldry()", null);
                Ork3::$Lib->heraldry->SetUnitHeraldry($request);
            }
            return Success();
        }
        return NoAuthorization();
    }

    public function add_member_h($request)
    {
        logtrace("add_member_h", $request);
        $this->unit->clear();
        $this->unit->unit_id = $request['UnitId'];

        if ($this->unit->find()) {
            $this->members->clear();
            $this->members->unit_id = $request['UnitId'];
            $this->members->mundane_id = $request['MundaneId'];
            $this->members->active = 'Active';
            if ($this->members->find()) {
                return InvalidParameter('Player is already an active member of this ' . $this->unit->type . '.');
            }
            // Existing active rows are untouched above; a new add or a revival is what is refused.
            if (Legend::isLegend((int)$request['MundaneId'])) {
                return NoAuthorization(Legend::REFUSED);
            }
            $this->members->clear();
            $this->members->mundane_id = $request['MundaneId'];
            $this->members->unit_id = $request['UnitId'];
            $this->members->active = 'Retired';
            if ($this->members->find()) {
                $this->members->active = 'Active';
                $this->members->role = $request['Role'];
                $this->members->title = $request['Title'];
                $this->members->save();
                return Success($this->members->unit_mundane_id);
            }

            // Brand new member — unit exists but was neither active nor retired
            $this->members->clear();
            $this->members->unit_id = $request['UnitId'];
            $this->members->mundane_id = $request['MundaneId'];
            $this->members->role = $request['Role'];
            $this->members->title = $request['Title'];
            $this->members->active = $request['Active'];
            $this->members->save();
            return Success($this->members->unit_mundane_id);
        } else {
            return InvalidParameter('Unit not found.');
        }
    }

    /* ── Retire / Restore / Claim / Transfer ───────────────────────
     * Soft-delete support for units (see 2026-05-26-add-unit-active migration).
     * Retired units are hidden from unit lists and player search; only a
     * kingdom officer (monarchy) can restore them. */

    private function _unit_manager_ids($unit_id)
    {
        $auth = new yapo($this->db, DB_PREFIX . 'authorization');
        $auth->clear();
        $auth->unit_id = $unit_id;
        $ids = array();
        if (valid_id($unit_id) && $auth->find()) {
            do {
                $ids[] = (int)$auth->mundane_id;
            } while ($auth->next());
        }
        return array_values(array_unique($ids));
    }

    private function _active_member_roles($unit_id)
    {
        $this->members->clear();
        $this->members->unit_id = $unit_id;
        $this->members->active = 'Active';
        $roles = array();
        if (valid_id($unit_id) && $this->members->find()) {
            do {
                $roles[(int)$this->members->mundane_id] = $this->members->role;
            } while ($this->members->next());
        }
        return $roles;
    }

    private function _remove_unit_auth_for($mundane_id, $unit_id)
    {
        $auths = Ork3::$Lib->authorization->GetAuthorizations(array('MundaneId' => $mundane_id));
        foreach ($auths['Authorizations'] as $auth) {
            if ($auth['Type'] == AUTH_UNIT && $auth['Id'] == $unit_id) {
                Ork3::$Lib->authorization->remove_auth_h(array('AuthorizationId' => $auth['AuthorizationId']));
            }
        }
    }

    // Grant unit-manager authority via the raw helper (callers below have
    // already done their own permission checks, so we bypass add_authorization's
    // HasAuthority gate — a claimant has no authority yet by definition). Audited
    // to the grantee so the change surfaces on their player audit history.
    private function _grant_unit_manager($grantee_id, $unit_id)
    {
        $r = Ork3::$Lib->authorization->add_auth_h(array('MundaneId' => $grantee_id, 'Type' => AUTH_UNIT, 'Id' => $unit_id, 'Role' => AUTH_CREATE));
        Ork3::$Lib->dangeraudit->audit(
            'Authorization::AddAuthorization',
            array('MundaneId' => $grantee_id, 'Type' => AUTH_UNIT, 'Id' => $unit_id, 'Role' => AUTH_CREATE),
            'Player',
            $grantee_id,
            null,
            array(
                'authorization_id' => (int)($r['Detail'] ?? 0),
                'mundane_id'       => $grantee_id,
                'park_id'          => 0,
                'kingdom_id'       => 0,
                'event_id'         => 0,
                'unit_id'          => $unit_id,
                'role'             => AUTH_CREATE,
            )
        );
        return $r;
    }

    public function WaffleUnit($request, $waffle)
    {
        $this->unit->clear();
        $this->unit->unit_id = $request['UnitId'];
        if (!valid_id($request['UnitId']) || !$this->unit->find()) {
            return InvalidParameter();
        }
        $unit_id    = (int)$request['UnitId'];
        $prior_active = $this->unit->active;
        $member_ids = array_keys($this->_active_member_roles($unit_id));
        $this->unit->active = $waffle;
        $this->unit->save();
        // The actor was previously passed in the prior_state slot, which both
        // lost the real prior state and duplicated by_whom_id.
        Ork3::$Lib->dangeraudit->audit(
            'Unit::' . ($waffle === 'Retired' ? 'RetireUnit' : 'RestoreUnit'),
            $request,
            'Unit',
            $unit_id,
            ['unit_id' => $unit_id, 'active' => $prior_active],
            ['unit_id' => $unit_id, 'active' => $waffle]
        );
        foreach ($member_ids as $mid) {
            $ck = Ork3::$Lib->ghettocache->key(['MundaneId' => $mid, 'IncludeCompanies' => 1, 'IncludeHouseHolds' => 1, 'IncludeEvents' => 1, 'ActiveOnly' => 1, 'Lightweight' => 1]);
            Ork3::$Lib->ghettocache->bust('Report.UnitSummary', $ck);
        }
        return Success();
    }

    public function RetireUnit($request)
    {
        logtrace('RetireUnit', $request);
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if ($mundane_id === 0) {
            return NoAuthorization();
        }
        $unit_id  = (int)$request['UnitId'];

        $is_manager = Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'unit.lifecycle.manage', 'unit', $unit_id, AUTH_CREATE);
        // Officer authority is evaluated against the parks/kingdoms the unit's
        // roster actually sits in. It used to be evaluated against the
        // requester's own park/kingdom, so any park monarch anywhere could
        // retire any unit in the world.
        $is_officer = Ork3::$Lib->authorization->HasUnitOfficerAuthority($mundane_id, $unit_id);
        // Sole-member exception: the only remaining active roster member may
        // retire even without management rights. A Legend stays on the roster but
        // does not count; their membership row is left as it is.
        $members = array_filter($this->_active_member_roles($unit_id), function ($member_id) {
            return !Legend::isLegend((int)$member_id);
        }, ARRAY_FILTER_USE_KEY);
        $is_sole_member = (count($members) === 1 && isset($members[$mundane_id]));

        if ($is_manager || $is_officer || $is_sole_member) {
            return $this->WaffleUnit($request + ['ActorId' => $mundane_id], 'Retired');
        }
        return NoAuthorization();
    }

    public function RestoreUnit($request)
    {
        logtrace('RestoreUnit', $request);
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if ($mundane_id === 0) {
            return NoAuthorization();
        }
        // Reactivation is monarchy-only — mirrors the KPM unit-auth bypass scope,
        // evaluated against the unit's own roster scope rather than the
        // requester's park/kingdom. unit.lifecycle.manage is the delegable form of the
        // same capability, so a role holding it reaches this too.
        if (Ork3::$Lib->authorizationgate->checkPermission($mundane_id, 'unit.lifecycle.manage', 'unit', (int)$request['UnitId'])
            || Ork3::$Lib->authorization->HasUnitOfficerAuthority($mundane_id, (int)$request['UnitId'])) {
            return $this->WaffleUnit($request + ['ActorId' => $mundane_id], 'Active');
        }
        return NoAuthorization();
    }

    public function ClaimUnit($request)
    {
        logtrace('ClaimUnit', $request);
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if ($mundane_id === 0) {
            return NoAuthorization();
        }
        $unit_id = (int)$request['UnitId'];

        // Only claimable when the unit currently has no managers.
        if (count($this->_unit_manager_ids($unit_id)) > 0) {
            return NoAuthorization('This unit already has a manager.');
        }
        // Claimant must be an active roster member holding a leadership role
        // (captain / lord / organizer) — plain members cannot self-claim.
        $members = $this->_active_member_roles($unit_id);
        $role = isset($members[$mundane_id]) ? strtolower($members[$mundane_id]) : null;
        if (!in_array($role, array('captain', 'lord', 'organizer'), true)) {
            return NoAuthorization('Only a leader of this unit may claim it.');
        }
        $this->_grant_unit_manager($mundane_id, $unit_id);
        Ork3::$Lib->dangeraudit->audit(
            'Unit::ClaimUnit',
            $request,
            'Unit',
            $unit_id,
            $mundane_id,
            ['unit_id' => $unit_id, 'mundane_id' => $mundane_id]
        );
        return Success();
    }

    public function TransferOwnership($request)
    {
        logtrace('TransferOwnership', $request);
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        if ($mundane_id === 0) {
            return NoAuthorization();
        }
        $unit_id   = (int)$request['UnitId'];
        $target_id = (int)$request['MundaneId'];
        if (!valid_id($target_id)) {
            return InvalidParameter();
        }
        if (Legend::isLegend($target_id)) {
            return NoAuthorization(Legend::REFUSED);
        }

        $is_manager = Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'unit.lifecycle.manage', 'unit', $unit_id, AUTH_CREATE);
        // Officer authority is evaluated against the parks/kingdoms the unit's
        // roster actually sits in (as RetireUnit does). It used to be evaluated
        // against the requester's OWN park/kingdom, so a park-scope role holder
        // in one kingdom could transfer any unit in the world to themselves.
        $is_officer = Ork3::$Lib->authorization->HasUnitOfficerAuthority($mundane_id, $unit_id);
        if (!$is_manager && !$is_officer) {
            return NoAuthorization();
        }

        // Grant the target manager rights (skip if they already hold them).
        if (!in_array($target_id, $this->_unit_manager_ids($unit_id), true)) {
            $this->_grant_unit_manager($target_id, $unit_id);
        }
        // Ensure the new owner is on the active roster (no-op / preserves role if
        // they already are a member).
        $this->add_member_h(array('UnitId' => $unit_id, 'MundaneId' => $target_id, 'Role' => 'member', 'Title' => '', 'Active' => 'Active'));
        // Acting manager steps down. Officers performing the transfer have no unit
        // auth row, so this is a no-op for them.
        if ($mundane_id !== $target_id) {
            $this->_remove_unit_auth_for($mundane_id, $unit_id);
        }
        Ork3::$Lib->dangeraudit->audit(
            'Unit::TransferOwnership',
            $request,
            'Unit',
            $unit_id,
            $mundane_id,
            ['unit_id' => $unit_id, 'from_mundane_id' => $mundane_id, 'to_mundane_id' => $target_id]
        );
        return Success();
    }

}
