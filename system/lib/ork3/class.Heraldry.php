<?php

class Heraldry extends Ork3
{
    public function __construct()
    {
        parent::__construct();
        $this->mundane = new yapo($this->db, DB_PREFIX . 'mundane');
        $this->kingdom = new yapo($this->db, DB_PREFIX . 'kingdom');
        $this->park = new yapo($this->db, DB_PREFIX . 'park');
        $this->unit = new yapo($this->db, DB_PREFIX . 'unit');
        $this->event = new yapo($this->db, DB_PREFIX . 'event');
    }

    public function GetHeraldry($request)
    {
        $response = array('Heraldry' => '');
        switch ($request['Type']) {
            case 'Player':
                $name = sprintf('%06d', $request['Id']);
                $path = file_exists(DIR_PLAYER_HERALDRY . $name . '.png')
                    ? DIR_PLAYER_HERALDRY . $name . '.png'
                    : DIR_PLAYER_HERALDRY . $name . '.jpg';
                $response['Heraldry'] = base64_encode(file_get_contents($path));
                break;
        }
        return $response;
    }

    public function GetHeraldryUrl($request)
    {
        $response = array('Url' => '');
        switch ($request['Type']) {
            case 'Player': $response['Url'] = $this->resolve_heraldry_url(HTTP_PLAYER_HERALDRY, DIR_PLAYER_HERALDRY, 6, $request['Id']);
                break;
            case 'Park': $response['Url'] = $this->resolve_heraldry_url(HTTP_PARK_HERALDRY, DIR_PARK_HERALDRY, 5, $request['Id']);
                break;
            case 'Kingdom': $response['Url'] = $this->resolve_heraldry_url(HTTP_KINGDOM_HERALDRY, DIR_KINGDOM_HERALDRY, 4, $request['Id']);
                break;
            case 'Unit': $response['Url'] = $this->resolve_heraldry_url(HTTP_UNIT_HERALDRY, DIR_UNIT_HERALDRY, 5, $request['Id']);
                break;
            case 'Event': $response['Url'] = $this->resolve_heraldry_url(HTTP_EVENT_HERALDRY, DIR_EVENT_HERALDRY, 5, $request['Id']);
                break;
        }
        return $response;
    }

    private function resolve_heraldry_url($http_base, $dir_base, $pad_len, $id)
    {
        $name = sprintf("%0" . $pad_len . "d", $id);
        // filemtime()-based cache buster so re-uploads always show fresh —
        // the URL was previously bare and relied on browser cache expiring
        // on its own.
        if (file_exists($dir_base . $name . '.png')) {
            return $http_base . $name . '.png?v=' . filemtime($dir_base . $name . '.png');
        }
        if (file_exists($dir_base . $name . '.jpg')) {
            return $http_base . $name . '.jpg?v=' . filemtime($dir_base . $name . '.jpg');
        }
        return $http_base . $name . '.jpg';
    }

    public function RemovePlayerHeraldry($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        $mundane = Ork3::$Lib->player->player_info($request['MundaneId']);

        if ((($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $mundane['ParkId'], AUTH_EDIT))
            || $mundane_id == $request['MundaneId']) {
            $this->mundane->clear();
            $this->mundane->mundane_id = $request['MundaneId'];
            if ($this->mundane->find()) {
                $base = DIR_PLAYER_HERALDRY . sprintf('%06d', $request['MundaneId']);
                if (file_exists($base . '.jpg')) {
                    unlink($base . '.jpg');
                }
                if (file_exists($base . '.png')) {
                    unlink($base . '.png');
                }
                $this->mundane->has_heraldry = 0;
                $this->mundane->save();
                return Success();
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function SetPlayerHeraldry($request)
    {
        if (Legend::blocksEdit((int) Ork3::$Lib->authorization->IsAuthorized($request['Token']), (int) $request['MundaneId'])) {
            return NoAuthorization(Legend::REFUSED);
        }
        $mundane = Ork3::$Lib->player->player_info($request['MundaneId']);

        if ((($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $mundane['ParkId'], AUTH_EDIT))
            || $mundane_id == $request['MundaneId']) {
            $this->mundane->clear();
            $this->mundane->mundane_id = $request['MundaneId'];
            if ($this->mundane->find()) {
                $request = $this->fetch_url_heraldry($request);
                $stored = $this->store_heraldry($request, DIR_PLAYER_HERALDRY, 6, 'mundane');
                $this->mundane->save();
                return $stored;
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    /**
     * Store the request's heraldry, if it carries one, and flag the record.
     * No image is a success: profile saves come through here without one.
     *
     * @return array a service status
     */
    private function store_heraldry($request, $path, $img_len, $table)
    {
        $data = (string) ($request['Heraldry'] ?? '');
        if ($data === '') {
            return Success();
        }
        if (Common::is_pdf_mime_type((string) ($request['HeraldryMimeType'] ?? ''))) {
            return InvalidParameter('Heraldry must be a JPEG, PNG or GIF image.');
        }
        $src_id = ucwords($table) . 'Id';
        $stored = ImageUpload::store($data, $path . sprintf("%0" . $img_len . "d", $request[$src_id]), ['gif' => true, 'trim' => true]);
        if ($stored['Status'] == ServiceErrorIds::Success) {
            $this->$table->has_heraldry = 1;
        }

        return $stored;
    }

    private function fetch_url_heraldry($request)
    {
        $url = (string) ($request['HeraldryUrl'] ?? '');
        if ($url !== '' && Common::url_exists($url)) {
            // One byte over the limit is enough for ImageUpload to refuse it.
            $request['Heraldry'] = base64_encode((string) file_get_contents($url, false, null, 0, ImageUpload::MAX_BYTES + 1));
        }
        return $request;
    }

    public function SetPrincipalityHeraldry($request)
    {
        $request['KingdomId'] = $request['PrincipalityId'];
        return $this->SetKingdomHeraldry($request);
    }

    public function SetKingdomHeraldry($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $request['KingdomId'], AUTH_EDIT)) {
            $this->kingdom->clear();
            $this->kingdom->kingdom_id = $request['KingdomId'];
            if ($this->kingdom->find()) {
                $request = $this->fetch_url_heraldry($request);
                $stored = $this->store_heraldry($request, DIR_KINGDOM_HERALDRY, 4, 'kingdom');
                $this->kingdom->save();
                return $stored;
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function RemoveKingdomHeraldry($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_KINGDOM, $request['KingdomId'], AUTH_EDIT)) {
            $this->kingdom->clear();
            $this->kingdom->kingdom_id = $request['KingdomId'];
            if ($this->kingdom->find()) {
                $base = DIR_KINGDOM_HERALDRY . sprintf('%04d', $request['KingdomId']);
                if (file_exists($base . '.jpg')) {
                    unlink($base . '.jpg');
                }
                if (file_exists($base . '.png')) {
                    unlink($base . '.png');
                }
                $this->kingdom->has_heraldry = 0;
                $this->kingdom->save();
                // Removing heraldry unlinks a file from disk; it wrote no audit row.
                Ork3::$Lib->dangeraudit->audit(
                    __CLASS__ . '::' . __FUNCTION__,
                    $request,
                    'Kingdom',
                    (int)$request['KingdomId'],
                    ['has_heraldry' => 1],
                    ['has_heraldry' => 0]
                );
                return Success();
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function SetParkHeraldry($request)
    {

        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
            && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $request['ParkId'], AUTH_EDIT)) {
            $this->park->clear();
            $this->park->park_id = $request['ParkId'];
            if ($this->park->find()) {
                $request = $this->fetch_url_heraldry($request);
                $stored = $this->store_heraldry($request, DIR_PARK_HERALDRY, 5, 'park');
                $this->park->save();
                return $stored;
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function RemoveParkHeraldry($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_PARK, $request['ParkId'], AUTH_EDIT)) {
            $this->park->clear();
            $this->park->park_id = $request['ParkId'];
            if ($this->park->find()) {
                $base = DIR_PARK_HERALDRY . sprintf('%05d', $request['ParkId']);
                if (file_exists($base . '.jpg')) {
                    unlink($base . '.jpg');
                }
                if (file_exists($base . '.png')) {
                    unlink($base . '.png');
                }
                $this->park->has_heraldry = 0;
                $this->park->save();
                // Removing heraldry unlinks a file from disk; it wrote no audit row.
                Ork3::$Lib->dangeraudit->audit(
                    __CLASS__ . '::' . __FUNCTION__,
                    $request,
                    'Park',
                    (int)$request['ParkId'],
                    ['has_heraldry' => 1],
                    ['has_heraldry' => 0]
                );
                return Success();
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function SetUnitHeraldry($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_UNIT, $request['UnitId'], AUTH_EDIT)) {
            //			logtrace("SetUnitHeraldry() :1", $request);
            $this->unit->clear();
            $this->unit->unit_id = $request['UnitId'];
            if ($this->unit->find()) {
                $request = $this->fetch_url_heraldry($request);
                $stored = $this->store_heraldry($request, DIR_UNIT_HERALDRY, 5, 'unit');
                $this->unit->save();
                return $stored;
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function RemoveUnitHeraldry($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_UNIT, $request['UnitId'], AUTH_EDIT)) {
            $this->unit->clear();
            $this->unit->unit_id = $request['UnitId'];
            if ($this->unit->find()) {
                $base = DIR_UNIT_HERALDRY . sprintf('%05d', $request['UnitId']);
                if (file_exists($base . '.jpg')) {
                    unlink($base . '.jpg');
                }
                if (file_exists($base . '.png')) {
                    unlink($base . '.png');
                }
                $this->unit->has_heraldry = 0;
                $this->unit->save();
                // Removing heraldry unlinks a file from disk; it wrote no audit row.
                Ork3::$Lib->dangeraudit->audit(
                    __CLASS__ . '::' . __FUNCTION__,
                    $request,
                    'Unit',
                    (int)$request['UnitId'],
                    ['has_heraldry' => 1],
                    ['has_heraldry' => 0]
                );
                return Success();
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function RemoveEventHeraldry($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'] ?? '');
        $eventId = (int)($request['EventId'] ?? 0);
        if ($mundane_id <= 0) {
            return BadToken();
        }
        if (!valid_id($eventId)) {
            return InvalidParameter();
        }

        $planning = new EventPlanning();
        if (!Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_EVENT, $eventId, AUTH_EDIT)
                && !$planning->CanManageEventDetail($mundane_id, $eventId, 0, 'manage')) {
            return NoAuthorization();
        }

        $this->event->clear();
        $this->event->event_id = $eventId;
        if (!$this->event->find()) {
            return InvalidParameter();
        }

        $base = DIR_EVENT_HERALDRY . sprintf('%05d', $eventId);
        if (file_exists($base . '.jpg')) {
            @unlink($base . '.jpg');
        }
        if (file_exists($base . '.png')) {
            @unlink($base . '.png');
        }
        $this->event->has_heraldry = 0;
        $this->event->save();
        Ork3::$Lib->ghettocache->bust_event_search($eventId);

        return Success();
    }

    public function SetEventHeraldry($request)
    {
        $mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token']);
        $eventId = (int)($request['EventId'] ?? 0);
        // Same authority rule as RemoveEventHeraldry below: an ork_authorization
        // event grant OR event-staff can_manage. The staff path was missing here,
        // so a fully-granted event staffer could remove the event's logo (and set
        // its banner — class.Banner accepts staff) but not upload a logo.
        $planning = new EventPlanning();
        if ($mundane_id > 0
                && (Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_EVENT, $eventId, AUTH_EDIT)
                    || $planning->CanManageEventDetail($mundane_id, $eventId, 0, 'manage'))) {
            $this->event->clear();
            $this->event->event_id = $request['EventId'];
            if ($this->event->find()) {
                $request = $this->fetch_url_heraldry($request);
                $stored = $this->store_heraldry($request, DIR_EVENT_HERALDRY, 5, 'event');
                $this->event->save();
                Ork3::$Lib->ghettocache->bust_event_search((int) $request['EventId']);
                return $stored;
            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

}
