<?php

/** Model_CmsHealth — thin pass-through to the CmsHealth lib (the dashboard's to-do list). */
class Model_CmsHealth extends Model
{
    public function report($scopeType, $scopeId)
    {
        return $this->CmsHealth->Report($scopeType, $scopeId);
    }
}
