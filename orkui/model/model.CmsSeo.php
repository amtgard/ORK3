<?php

/** Model_CmsSeo — thin pass-through to the CmsSeo lib (search and link-preview facts). */
class Model_CmsSeo extends Model
{
    public function park_summary($parkId, $name)
    {
        return $this->CmsSeo->ParkSummary($parkId, $name);
    }

    public function site_facts($site)
    {
        return $this->CmsSeo->SiteFacts($site);
    }

    public function post_facts($post, $url, $image, $publisher)
    {
        return $this->CmsSeo->PostFacts($post, $url, $image, $publisher);
    }

    public function first_photo($blocks)
    {
        return $this->CmsSeo->FirstPhoto($blocks);
    }
}
