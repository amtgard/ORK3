<?php

/**
 * The front door's park finder (frontdoor/blocks/park_finder.tpl): active
 * parks near a point, as JSON. Public, read-only, GET.
 *
 *   FinderAjax/near&lat=45.42&lng=-75.69        the visitor's own location
 *   FinderAjax/near&q=Ottawa                    a typed place, looked up first
 *   FinderAjax/near&q=Ontario                   a province or state: its parks, by city
 *   optional: &miles=100 (1..500)  &limit=12 (1..24)
 *
 * An *Ajax controller, so it answers on either hostname of a split deployment
 * (class.HostSplit.php) and the block can call it from wherever it is shown.
 * Coordinates are used for the one query. The only trace kept is a per-day
 * count against a coarse map cell (about 35 miles across) and how near the
 * closest park was: see FinderStats. Nothing precise and nothing per visitor.
 */
class Controller_FinderAjax extends Controller
{
    // Every branch exits: returning would let the framework wrap the JSON in the page shell.
    public function near($p = null)
    {
        header('Content-Type: application/json');
        header('Cache-Control: private, no-store');

        $this->load_model('Park');

        $limit = is_numeric($_GET['limit'] ?? null) ? (int) $_GET['limit'] : Park::NEARBY_LIMIT_DEFAULT;

        $origin = null;
        $q = trim((string) ($_GET['q'] ?? ''));
        // A province or state is answered with the parks in it, not with a radius
        // around whichever town happens to share its name.
        // As many as a search may show: with no "nearest" to rank by, a short list would hide most of a big state.
        $region = $q !== '' ? $this->Park->parks_in_region($q, Park::NEARBY_LIMIT_MAX) : null;
        if ($region !== null && (int) ($region['Status']['Status'] ?? 1) !== 0) {
            $region = null;
        }
        if ($region !== null) {
            $origin = array('lat' => null, 'lng' => null, 'label' => (string) $region['Region']);
        } elseif ($q !== '') {
            $place = $this->Park->locate_place($q);
            if ((int) ($place['Status']['Status'] ?? 1) !== 0) {
                $this->fail((string) ($place['Status']['Detail'] ?? 'We could not find that place.'));
            }
            $origin = array('lat' => (float) $place['Latitude'], 'lng' => (float) $place['Longitude'], 'label' => (string) $place['Label']);
        } elseif (is_numeric($_GET['lat'] ?? null) && is_numeric($_GET['lng'] ?? null)) {
            // Three decimals is about 100 m: plenty for "parks near me", and less than the browser sent.
            $origin = array('lat' => round((float) $_GET['lat'], 3), 'lng' => round((float) $_GET['lng'], 3), 'label' => '');
        } else {
            $this->fail('Share your location or enter a place to search near.');
        }

        $miles = is_numeric($_GET['miles'] ?? null) ? (int) $_GET['miles'] : Park::NEARBY_DISTANCE_DEFAULT;
        $miles = min(Park::NEARBY_DISTANCE_MAX, max(1, $miles));

        $near = $region !== null ? $region : $this->Park->nearby_parks(array(
            'latitude' => $origin['lat'], 'longitude' => $origin['lng'], 'distance' => $miles, 'limit' => $limit,
        ));
        if ((int) ($near['Status']['Status'] ?? 1) !== 0) {
            $this->fail((string) ($near['Status']['Detail'] ?? 'That search could not be run.'));
        }

        // A park with its own published OGRE site gets a link to it.
        $sites = array();
        try {
            $this->load_model('CmsSite');
            $map = $this->CmsSite->published_slug_map_by_scope('park');
            $sites = is_array($map) ? $map : array();
        } catch (\Throwable $e) {
            $sites = array();
        }
        $siteBase = preg_replace('#/orkui/.*$#', '', (string) HTTP_UI_REMOTE);

        $parks = array();
        foreach ((array) ($near['Parks'] ?? array()) as $row) {
            $id   = (int) $row['ParkId'];
            $next = is_array($row['Next'] ?? null) ? $row['Next'] : null;
            $wx   = is_array($row['Weather'] ?? null) ? $row['Weather'] : null;
            $parks[] = array(
                'id'         => $id,
                'name'       => (string) $row['ParkName'],
                'kingdom'    => (string) $row['KingdomName'],
                'place'      => implode(', ', array_filter(array((string) $row['City'], (string) $row['Province']), 'strlen')),
                // No distance on a region search: there is no single point to measure from.
                'miles'      => $row['DistanceMiles'] === null ? null : (float) $row['DistanceMiles'],
                'km'         => $row['DistanceMiles'] === null ? null : round((float) $row['DistanceMiles'] * 1.609344, 1),
                'heraldry'   => (string) $row['HeraldryUrl'],
                // Different players signed in over the last few months, rounded; null when too few to say.
                'players'    => isset($row['RecentPlayers']) ? (int) $row['RecentPlayers'] : null,
                'playerWeeks' => Park::FINDER_PLAYER_WEEKS,
                // Whether anyone at all signed in over that time (the small count itself is never sent).
                'anySignIns' => !empty($row['RecentSignIns']),
                'profileUrl' => UIR . 'Park/profile/' . $id,
                'siteUrl'    => !empty($sites[$id]) ? $siteBase . '/p/' . rawurlencode((string) $sites[$id]) : '',
                // The park's own site or social page, from its ORK record.
                'websiteUrl'   => (string) ($row['Website'] ?? ''),
                'websiteLabel' => self::websiteLabel((string) ($row['Website'] ?? '')),
                'next'       => $next === null ? null : array(
                    'dateLabel' => date('l, F j', strtotime((string) $next['Date'])),
                    'isToday'   => (string) $next['Date'] === date('Y-m-d'),
                    'time'      => (string) $next['TimeLabel'],
                    'venue'     => (string) $next['VenueName'],
                    'address'   => (string) $next['AddressLine'],
                    'mapUrl'    => (string) $next['MapUrl'],
                    'online'    => !empty($next['Online']),
                ),
                'weather'    => $wx === null ? null : array(
                    'highF'  => (int) $wx['HighF'],
                    'highC'  => (int) round(((int) $wx['HighF'] - 32) * 5 / 9),
                    'lowF'   => $wx['LowF'] === null ? null : (int) $wx['LowF'],
                    'lowC'   => $wx['LowF'] === null ? null : (int) round(((int) $wx['LowF'] - 32) * 5 / 9),
                    'precip' => $wx['PrecipPct'] === null ? null : (int) $wx['PrecipPct'],
                ),
            );
        }

        echo json_encode(array(
            'ok' => true, 'origin' => $origin, 'miles' => $miles, 'parks' => $parks,
            'region' => $region !== null ? (string) $region['Region'] : '',
            'total'  => $region !== null ? (int) $region['Total'] : count($parks),
        ));
        if ($region !== null) {
            // A region has no map cell, so it is not part of the demand tally.
            exit;
        }

        // Tally the search for the recruitment report. Never allowed to break the answer.
        try {
            $this->Park->record_finder_search($q !== '' ? 'typed' : 'locate', $origin['lat'], $origin['lng'], empty($parks) ? null : (float) $parks[0]['miles']);
        } catch (\Throwable $e) {
        }
        exit;
    }

    /** What to call a park's own link: most are a website, many are a social page. */
    private static function websiteLabel(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = preg_replace('/^(www|m)\./', '', $host);
        if ($host === 'facebook.com' || $host === 'fb.com' || $host === 'fb.me') {
            return 'Facebook';
        }
        if ($host === 'discord.gg' || $host === 'discord.com') {
            return 'Discord';
        }
        if ($host === 'instagram.com') {
            return 'Instagram';
        }
        return 'Website';
    }

    private function fail(string $message): void
    {
        echo json_encode(array('ok' => false, 'error' => $message));
        exit;
    }
}
