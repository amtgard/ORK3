<?php

/** Model_CmsDraft — thin pass-through to the CmsDraft lib (private working copies). */
class Model_CmsDraft extends Model
{
    public function get($ownerType, $ownerId)
    {
        return $this->CmsDraft->Get($ownerType, $ownerId);
    }

    public function save($ownerType, $ownerId, $meta, $blocks, $uid)
    {
        return $this->CmsDraft->Save($ownerType, $ownerId, $meta, $blocks, $uid);
    }

    public function discard($ownerType, $ownerId)
    {
        return $this->CmsDraft->Discard($ownerType, $ownerId);
    }

    public function apply($ownerType, $ownerId, $uid)
    {
        return $this->CmsDraft->Apply($ownerType, $ownerId, $uid);
    }

    public function token($ownerType, $ownerId)
    {
        return $this->CmsDraft->Token($ownerType, $ownerId);
    }

    public function pending_ids($ownerType, $scopeType, $scopeId)
    {
        return $this->CmsDraft->PendingIds($ownerType, $scopeType, $scopeId);
    }
}
