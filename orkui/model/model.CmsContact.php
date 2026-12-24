<?php

/** Model_CmsContact — thin pass-through to the CmsContact lib (site contact form). */
class Model_CmsContact extends Model
{
    public function send($siteSlug, $message, $ip)
    {
        return $this->CmsContact->Send($siteSlug, $message, $ip);
    }
}
