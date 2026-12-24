<?php

/**
 * CmsSeo — what search engines and link previews are told about a site, built
 * from ORK records so nobody has to type it or keep it up to date.
 */
class CmsSeo extends CmsBase
{
    /**
     * Where and when a park meets, in words.
     *
     * @return array{town:string,summary:string} summary is '' when the ORK holds neither
     */
    public function ParkSummary($parkId, $name)
    {
        $park = Ork3::$Lib->park->GetParkDetails(array('ParkId' => (int)$parkId));
        $town = implode(', ', array_filter(array(
            trim((string)($park['City'] ?? '')), trim((string)($park['Province'] ?? '')),
        ), 'strlen'));
        $when = '';
        $meet = Ork3::$Lib->park->GetPublicMeetingSchedule(array('ParkId' => (int)$parkId));
        foreach ($meet['Meetings'] ?? array() as $day) {
            if (empty($day['Online']) && $day['WhenLabel'] !== '') {
                $when = 'Meets ' . lcfirst($day['WhenLabel']) . ($day['TimeLabel'] !== '' ? ' at ' . $day['TimeLabel'] : '')
                    . ($day['VenueName'] !== '' ? ', ' . $day['VenueName'] : '') . '.';
                break;
            }
        }
        if ($town === '' && $when === '') {
            return array('town' => '', 'summary' => '');
        }
        return array(
            'town'    => $town,
            'summary' => trim($name . ' is an Amtgard live-action roleplaying (LARP) group' . ($town !== '' ? ' in ' . $town : '') . '. ' . $when),
        );
    }

    /**
     * schema.org facts for the front of a site: the group, and for a park its
     * next game days.
     *
     * @param array $site ['scope_type','scope_id','name','url','logo','description']
     * @return array a list of items, possibly empty
     */
    public function SiteFacts(array $site)
    {
        $amtgard = array('@type' => 'Organization', 'name' => 'Amtgard International', 'url' => 'https://www.amtgard.com/');
        $item = array_filter(array(
            '@context'    => 'https://schema.org',
            '@type'       => 'Organization',
            'name'        => $site['name'],
            'url'         => $site['url'],
            'logo'        => $site['logo'] ?? '',
            'description' => $site['description'] ?? '',
        ), 'strlen');
        if ($site['scope_type'] === 'global') {
            return array($item, array(
                '@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => $site['name'], 'url' => $site['url'],
            ));
        }
        $item['parentOrganization'] = $amtgard;
        if ($site['scope_type'] !== 'park') {
            return array($item);
        }

        $parkId = (int)$site['scope_id'];
        $park   = Ork3::$Lib->park->GetParkDetails(array('ParkId' => $parkId));
        $info   = Ork3::$Lib->park->GetParkShortInfo(array('ParkId' => $parkId));
        $kingdom = trim((string)($info['KingdomInfo']['KingdomName'] ?? ''));
        if ($kingdom !== '') {
            $item['parentOrganization'] = array('@type' => 'Organization', 'name' => $kingdom, 'parentOrganization' => $amtgard);
        }
        $address = array_filter(array(
            '@type'           => 'PostalAddress',
            'streetAddress'   => trim((string)($park['Address'] ?? '')),
            'addressLocality' => trim((string)($park['City'] ?? '')),
            'addressRegion'   => trim((string)($park['Province'] ?? '')),
            'postalCode'      => trim((string)($park['PostalCode'] ?? '')),
        ), 'strlen');
        if (count($address) > 1) {
            $item['location'] = array('@type' => 'Place', 'name' => $site['name'], 'address' => $address);
        }
        return array_merge(array($item), $this->_gameDays($site, $park, $kingdom));
    }

    /** The next few in-person park days, as events. */
    private function _gameDays(array $site, $park, $kingdom)
    {
        $days = Ork3::$Lib->park->GetParkDays(array('ParkId' => (int)$site['scope_id']));
        $out  = array();
        foreach ($days['ParkDays'] ?? array() as $day) {
            if (!empty($day['Online'])) {
                continue;
            }
            $own   = !empty($day['AlternateLocation']) && trim((string)($day['Address'] ?? '')) !== '' ? $day : $park;
            $time  = trim((string)($day['Time'] ?? ''));
            $timed = $time !== '' && $time !== '00:00:00';
            foreach (array_slice(ork_parkday_next_occurrences($day), 0, 2) as $date) {
                $event = ork_event_jsonld(array(
                    'name'      => $site['name'] . ' park day',
                    'start'     => $date . ($timed ? ' ' . $time : ''),
                    'all_day'   => !$timed,
                    'image'     => $site['logo'] ?? '',
                    'venue'     => $site['name'],
                    'street'    => (string)($own['Address'] ?? ''),
                    'city'      => (string)($own['City'] ?? ''),
                    'province'  => (string)($own['Province'] ?? ''),
                    'postal'    => (string)($own['PostalCode'] ?? ''),
                    'organizer' => $kingdom,
                    'url'       => $site['url'],
                ));
                if ($event !== array()) {
                    $out[$event['startDate']] = $event;
                }
            }
        }
        ksort($out);
        return array_slice(array_values($out), 0, 4);
    }

    /** schema.org facts for a news post. */
    public function PostFacts(array $post, $url, $image, $publisher)
    {
        return array(array_filter(array(
            '@context'      => 'https://schema.org',
            '@type'         => 'NewsArticle',
            'headline'      => mb_substr((string)$post['title'], 0, 110, 'UTF-8'),
            'url'           => $url,
            'image'         => $image,
            'datePublished' => substr((string)($post['published_at'] ?? ''), 0, 10),
            'dateModified'  => substr((string)($post['updated_at'] ?? ''), 0, 10),
            'publisher'     => array('@type' => 'Organization', 'name' => $publisher),
        )));
    }

    /**
     * The first photo a page shows, for its link preview when the author chose none.
     *
     * @param array $blocks render-shape blocks
     */
    public function FirstPhoto($blocks)
    {
        foreach ((array)$blocks as $value) {
            if (!is_array($value)) {
                continue;
            }
            if (!empty($value['src']) && is_string($value['src']) && (isset($value['thumb']) || isset($value['alt']))) {
                return (string)($value['display'] ?? $value['src']);
            }
            $found = $this->FirstPhoto($value);
            if ($found !== '') {
                return $found;
            }
        }
        return '';
    }
}
