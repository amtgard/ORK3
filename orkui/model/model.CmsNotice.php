<?php

/** Model_CmsNotice — thin pass-through to the CmsNotice lib (one-line site notice). */
class Model_CmsNotice extends Model
{
    public function get($scopeType, $scopeId)
    {
        return $this->CmsNotice->Get($scopeType, $scopeId);
    }

    public function save($scopeType, $scopeId, $text, $days, $actorId)
    {
        return $this->CmsNotice->Save($scopeType, $scopeId, $text, $days, $actorId);
    }
}
