<?php

/** Model_CmsExport — thin pass-through to the CmsExport lib ("Download this site"). */
class Model_CmsExport extends Model
{
    public function collect($scopeType, $scopeId)
    {
        return $this->CmsExport->Collect($scopeType, $scopeId);
    }

    public function send_zip(array $texts, array $files)
    {
        return $this->CmsExport->SendZip($texts, $files);
    }
}
