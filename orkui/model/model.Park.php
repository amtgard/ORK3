<?php

class Model_Park extends Model
{
    public function __construct()
    {
        parent::__construct();
        $this->Park = new APIModel('Park');
        $this->Report = new APIModel('Report');
        $this->Event = new APIModel('Event');
        $this->Heraldry = new APIModel('Heraldry');
        $this->Search = new JSONModel('Search');
    }

    public function mergeparks($request)
    {
        return $this->Park->MergeParks($request);
    }

    public function add_park_day($request)
    {
        return $this->Park->AddParkDay($request);
    }

    public function edit_park_day($request)
    {
        return $this->Park->EditParkDay($request);
    }

    public function delete_park_day($request)
    {
        return $this->Park->RemoveParkDay($request);
    }

    public function get_park_details($park_id)
    {
        $request = array( 'ParkId' => $park_id );
        return array('ParkConfiguration' => $this->Park->GetParkConfiguration($request),
                        'ParkDays' => $this->Park->GetParkDays($request),
                        'ParkInfo' => $this->Park->GetParkDetails($request),
                        'Heraldry' => $this->Heraldry->GetHeraldryUrl(array('Type' => 'Park', 'Id' => $park_id )));
    }

    public function get_officers($park_id, $token)
    {
        $r = $this->Park->GetOfficers(array( 'ParkId' => $park_id, 'Token' => $token ));
        logtrace("get_officers($park_id)", $r);
        if ($r['Status']['Status'] == 0) {
            return $r['Officers'];
        }
        return false;
    }

    public function set_officers($token, $park_id, $request)
    {
        $r = array();
        foreach ($request as $k => $officer_request) {
            $officer_request['Token'] = $token;
            $officer_request['ParkId'] = $park_id;
            $r[] = $this->Park->SetOfficer($officer_request);
        }
        return $r;
    }

    public function vacate_officer($park_id, $role, $token)
    {
        return $this->Park->VacateOfficer(array('ParkId' => $park_id, 'Role' => $role, 'Token' => $token));
    }

    public function create_park($request)
    {
        logtrace("create_park", $request);
        $r = $this->Park->CreatePark($request);
        return $r;
    }

    public function set_park_details($request)
    {
        logtrace("set_park_details", $request);
        return $this->Park->SetParkDetails($request);
    }

    public function RemoveParkHeraldry($request)
    {
        return $this->Heraldry->RemoveParkHeraldry($request);
    }

    /** Active parks near a point, nearest first: see Park::NearbyParks(). */
    public function nearby_parks(array $request): array
    {
        return (array) $this->Park->NearbyParks($request);
    }

    /** The finder for a typed province or state, or null when the text is a place to look up. */
    public function parks_in_region(string $text, int $limit): ?array
    {
        if (Park::FinderRegion($text) === null) {
            return null;
        }
        return (array) $this->Park->ParksInRegion(array('region' => $text, 'limit' => $limit));
    }

    /** Count one park finder search (a coarse map cell only): see FinderStats::Record(). */
    public function record_finder_search(string $method, float $lat, float $lng, ?float $nearestMiles): void
    {
        (new APIModel('FinderStats'))->Record($method, $lat, $lng, $nearestMiles);
    }

    /** A typed place to coordinates: see Map::LocatePlace(). */
    public function locate_place(string $place): array
    {
        return (array) (new APIModel('Map'))->LocatePlace(array('place' => $place));
    }

    public function get_parkday_type_for_date(int $park_id, string $date): array
    {
        return $this->Park->GetParkDayTypeForDate($park_id, $date);
    }

    public function get_park_info($park_id)
    {
        return $this->Park->GetParkShortInfo(array('ParkId' => $park_id));
    }

    public function get_park_name($park_id)
    {
        $r = $this->Park->GetParkShortInfo(array('ParkId' => $park_id));
        return $r['ParkInfo']['ParkName'];
    }

    public function get_park_events($park_id)
    {
        $r = $this->Search->Search_Event(null, null, $park_id, null, null, null);
        return $r;
    }

    public function get_park_parkdays($park_id)
    {
        return $this->Park->GetParkDays(array('ParkId' => $park_id));
    }

}
