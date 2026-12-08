<?php

/**
 * Model_OrgStructure — thin pass-through to the org-structure libs.
 *
 * There is no class.OrgStructure.php, so the base Model constructor
 * instantiates nothing; this model wires the two libs it fronts:
 *   - OrgManage — the gated write path and the actor-filtered admin tree
 *     (the lib is the real permission gate; callers pass the SESSION user
 *     as the actor, never a request value);
 *   - OrgPublic — the anonymous-safe roster/chart/pill projection.
 * org_version() forwards to CmsRenderCache::OrgVersion(), the stamp OGRE
 * blocks read BEFORE Roster/Chart to key their cached payloads.
 *
 * Every method is a pure forward (no business logic, no SQL here).
 * Templates and controllers reach the org libs ONLY through this model.
 */
class Model_OrgStructure extends Model
{
    public function __construct()
    {
        parent::__construct();
        $this->OrgManage = new APIModel('OrgManage');
        $this->OrgPublic = new APIModel('OrgPublic');
    }

    /* ---- rights ---- */

    public function can_admin($actorId)
    {
        return $this->OrgManage->CanAdmin((int)$actorId);
    }

    public function editable_seat_ids($actorId)
    {
        return $this->OrgManage->EditableSeatIds((int)$actorId);
    }

    public function has_tool_access($actorId)
    {
        return $this->OrgManage->HasToolAccess((int)$actorId);
    }

    /* ---- admin tool ---- */

    public function today()
    {
        return $this->OrgManage->Today();
    }

    public function forest($actorId, array $scope = array('type' => 'global', 'id' => 0))
    {
        return $this->OrgManage->Forest((int)$actorId, $scope);
    }

    public function bodies($actorId, array $scope = array('type' => 'global', 'id' => 0))
    {
        return $this->OrgManage->Bodies((int)$actorId, $scope);
    }

    public function officer_kingdoms($actorId)
    {
        return $this->OrgManage->OfficerKingdoms((int)$actorId);
    }

    public function save_body($actorId, array $data)
    {
        return $this->OrgManage->SaveBody((int)$actorId, $data);
    }

    public function save_seat($actorId, array $data)
    {
        return $this->OrgManage->SaveSeat((int)$actorId, $data);
    }

    public function move_seat($actorId, $seatId, $newParentId)
    {
        return $this->OrgManage->MoveSeat((int)$actorId, (int)$seatId, (int)$newParentId);
    }

    public function delete_seat($actorId, $seatId)
    {
        return $this->OrgManage->DeleteSeat((int)$actorId, (int)$seatId);
    }

    public function assign_holder($actorId, $seatId, $mundaneId, $startDate, array $opts = array())
    {
        return $this->OrgManage->AssignHolder((int)$actorId, (int)$seatId, (int)$mundaneId, (string)$startDate, $opts);
    }

    public function update_holder($actorId, $holderId, array $fields)
    {
        return $this->OrgManage->UpdateHolder((int)$actorId, (int)$holderId, $fields);
    }

    public function vacate_holder($actorId, $holderId, $endDate)
    {
        return $this->OrgManage->VacateHolder((int)$actorId, (int)$holderId, (string)$endDate);
    }

    public function sync_kingdom_seats($actorId, array $scope = array('type' => 'global', 'id' => 0))
    {
        return $this->OrgManage->SyncKingdomSeats((int)$actorId, $scope);
    }

    /* ---- the caller's own consent (pass the session user) ---- */

    public function set_own_consent($mundaneId, $name, $email)
    {
        return $this->OrgManage->SetOwnConsent((int)$mundaneId, $name, $email);
    }

    public function set_own_consent_fields($mundaneId, array $fields)
    {
        return $this->OrgManage->SetOwnConsentFields((int)$mundaneId, $fields);
    }

    public function own_consent($mundaneId)
    {
        return $this->OrgManage->OwnConsent((int)$mundaneId);
    }

    /* ---- public projection (OGRE blocks, profile pill) ---- */

    public function public_roster($scopeType = 'global', $scopeId = 0, array $opts = array())
    {
        return $this->OrgPublic->Roster((string)$scopeType, (int)$scopeId, $opts);
    }

    public function public_chart($scopeType = 'global', $scopeId = 0, array $opts = array())
    {
        return $this->OrgPublic->Chart((string)$scopeType, (int)$scopeId, $opts);
    }

    public function public_bodies($scopeType = 'global', $scopeId = 0)
    {
        return $this->OrgPublic->Bodies((string)$scopeType, (int)$scopeId);
    }

    public function seats_for_player($mundaneId)
    {
        return $this->OrgPublic->SeatsForPlayer((int)$mundaneId);
    }

    public function org_version($scopeType = 'global', $scopeId = 0)
    {
        return CmsRenderCache::OrgVersion($scopeType, $scopeId);
    }
}
