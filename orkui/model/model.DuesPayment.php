<?php

class Model_DuesPayment extends Model
{
    public function __construct()
    {
        parent::__construct();
        $this->DuesPayment = new APIModel('DuesPayment');
    }

    public function get_player_context($token, $mundane_id)
    {
        return $this->DuesPayment->GetPlayerContext($token, $mundane_id);
    }
    public function get_ledger_context($token, $lt, $lid)
    {
        return $this->DuesPayment->GetLedgerContext($token, $lt, $lid);
    }
    public function get_share_settings($token, $kingdom_id)
    {
        return $this->DuesPayment->GetShareSettings($token, $kingdom_id);
    }
    public function save_share_settings($token, $kingdom_id, $data)
    {
        return $this->DuesPayment->SaveShareSettings($token, $kingdom_id, $data);
    }
    public function record_dues($token, $data)
    {
        return $this->DuesPayment->RecordDues($token, $data);
    }
    public function get_payment($token, $dues_id)
    {
        return $this->DuesPayment->GetPayment($token, $dues_id);
    }
    public function revoke_dues($token, $data)
    {
        return $this->DuesPayment->RevokeDues($token, $data);
    }
    public function void_entry($token, $lt, $lid, $entry_id, $also_revoke)
    {
        return $this->DuesPayment->VoidEntry($token, $lt, $lid, $entry_id, $also_revoke);
    }
    public function restore_entry($token, $lt, $lid, $entry_id)
    {
        return $this->DuesPayment->RestoreEntry($token, $lt, $lid, $entry_id);
    }
    public function keep_as_is($token, $lt, $lid, $dues_id)
    {
        return $this->DuesPayment->KeepAsIs($token, $lt, $lid, $dues_id);
    }
    public function get_attention($token, $lt, $lid)
    {
        return $this->DuesPayment->GetAttention($token, $lt, $lid);
    }
    public function book_dues($token, $lt, $lid, $data)
    {
        return $this->DuesPayment->BookDues($token, $lt, $lid, $data);
    }
    public function settle_without_entry($token, $lt, $lid, $dues_ids, $reason)
    {
        return $this->DuesPayment->SettleWithoutEntry($token, $lt, $lid, $dues_ids, $reason);
    }
}
