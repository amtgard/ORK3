<?php

class Model_TreasuryTransfer extends Model
{
    public function __construct()
    {
        parent::__construct();
        $this->TreasuryTransfer = new APIModel('TreasuryTransfer');
    }

    public function get_park_owed($token, $park_id)
    {
        return $this->TreasuryTransfer->GetParkOwed($token, $park_id);
    }
    public function get_kingdom_owed($token, $kingdom_id)
    {
        return $this->TreasuryTransfer->GetKingdomOwed($token, $kingdom_id);
    }
    public function confirm_receipt($token, $kingdom_id, $data)
    {
        return $this->TreasuryTransfer->ConfirmReceipt($token, $kingdom_id, $data);
    }
}
