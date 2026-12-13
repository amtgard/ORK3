<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * Park presentation shared by the read routes (ParksResource) and the write routes (ParksWriteResource): the one place
 * a park, a park day and a park's officers are loaded from the domain and mapped to the API shape (Phase 3 P3-14:
 * moved verbatim out of ParksResource so a write answers with exactly what the matching GET returns; Phase 2 tests are
 * unchanged). Every loader reads uncached domain getters (GetParkDetails, GetParkDays, GetOfficers are direct reads),
 * so a write's read-back never shows stale data.
 */
final class ParkMapping
{
    /**
     * One park as `GET /v2/parks/{park_id}` presents it. 404 when the park does not exist.
     *
     * @return array<string,mixed>
     */
    public static function park(Context $ctx, int $parkId): array
    {
        if ($ctx->domain(\ApiFacts::class)->park_scope($parkId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
        }
        $park = $ctx->domain(\Park::class);
        // Both return a NESTED status; a failure after the existence check is a real error, not a 404.
        $d = DomainResult::nested($park->GetParkDetails(['ParkId' => $parkId]))->orThrow()->payload();
        $short = DomainResult::nested($park->GetParkShortInfo(['ParkId' => $parkId]))->orThrow()->payload();
        $kingdom = (array) ($short['KingdomInfo'] ?? []);
        $heraldry = '';
        if ((int) ($d['HasHeraldry'] ?? 0) === 1) {
            $heraldry = (string) ($ctx->domain(\Heraldry::class)->GetHeraldryUrl(['Type' => 'Park', 'Id' => $parkId])['Url'] ?? '');
        }
        [$lat, $lng] = self::latLng($d['Location'] ?? null);

        return [
            'park_id' => $parkId,
            'name' => (string) ($d['ParkName'] ?? ''),
            'abbreviation' => Values::text($d['Abbreviation'] ?? null),
            'kingdom_id' => Values::id($d['KingdomId'] ?? null),
            'kingdom_name' => Values::text($kingdom['KingdomName'] ?? null),
            'active' => ($d['Active'] ?? '') === 'Active',
            'park_title' => Values::text($d['ParkTitle'] ?? null),
            'heraldry_url' => Values::text($heraldry),
            'website_url' => Values::text($d['Url'] ?? null),
            'address' => Values::text($d['Address'] ?? null),
            'city' => Values::text($d['City'] ?? null),
            'province' => Values::text($d['Province'] ?? null),
            'postal_code' => Values::text($d['PostalCode'] ?? null),
            'map_url' => Values::text($d['MapUrl'] ?? null),
            'latitude' => $lat,
            'longitude' => $lng,
            'directions' => self::plain($d['Directions'] ?? null),
            'description' => self::plain($d['Description'] ?? null),
        ];
    }

    /**
     * The park's recurring days, mapped, in the domain's order.
     *
     * @return list<array<string,mixed>>
     */
    public static function days(Context $ctx, int $parkId): array
    {
        // GetParkDays answers status 4 (InvalidParameter) when the park has no days; the caller has checked that the
        // park exists, so that is an empty list. Any other non-zero status is a real failure.
        $raw = $ctx->domain(\Park::class)->GetParkDays(['ParkId' => $parkId]);
        $days = [];
        if ((int) ($raw['Status']['Status'] ?? 1) === 0) {
            $days = (array) ($raw['ParkDays'] ?? []);
        } elseif ((int) ($raw['Status']['Status'] ?? 1) !== 4) {
            DomainResult::nested($raw)->orThrow();
        }

        return array_map(self::day(...), $days);
    }

    /**
     * The park's officers in the five shared roles (J-2), as `GET /v2/parks/{park_id}/officers` lists them.
     *
     * @return list<array<string,mixed>>
     */
    public static function officers(Context $ctx, int $parkId): array
    {
        // GetOfficers answers status 4 when the park has no officers (a vacant park): an empty list, since the park
        // exists. The token lets the domain blank the real names for a caller without authority; the Presenter
        // applies the officer tier again per person.
        $raw = $ctx->domain(\Park::class)->GetOfficers(['ParkId' => $parkId, 'Token' => $ctx->token()]);
        $officers = (array) ($raw['Officers'] ?? []);
        if ($officers !== [] || (int) ($raw['Status']['Status'] ?? 1) !== 4) {
            $officers = (array) (DomainResult::nested($raw)->orThrow()->payload()['Officers'] ?? []);
        }
        $items = [];
        foreach ($officers as $o) {
            $role = OfficerRoles::map($o['OfficerRole'] ?? null);
            if ($role === null || (int) ($o['MundaneId'] ?? 0) <= 0) {
                continue;
            }
            $items[] = [
                'role' => $role,
                'player_id' => (int) $o['MundaneId'],
                'persona' => (string) ($o['Persona'] ?? ''),
                'given_name' => Values::text($o['GivenName'] ?? null),
                'surname' => Values::text($o['Surname'] ?? null),
            ];
        }

        return $items;
    }

    /**
     * One park day from a GetParkDays row.
     *
     * @param array<string,mixed> $d
     * @return array<string,mixed>
     */
    public static function day(array $d): array
    {
        $weekDay = (string) ($d['WeekDay'] ?? '');
        [$lat, $lng] = (int) ($d['AlternateLocation'] ?? 0) === 1 ? self::latLng($d['Location'] ?? null) : [null, null];
        $start = (string) ($d['StartDate'] ?? '');

        return [
            'park_day_id' => (int) $d['ParkDayId'],
            'park_id' => (int) $d['ParkId'],
            'recurrence' => str_replace('-', '_', (string) $d['Recurrence']),
            'week_day' => in_array($weekDay, ['', 'None'], true) ? null : strtolower($weekDay),
            'week_of_month' => Values::id($d['WeekOfMonth'] ?? null),
            'month_day' => Values::id($d['MonthDay'] ?? null),
            'week_interval' => Values::id($d['WeekInterval'] ?? null),
            'start_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) === 1 && $start > '1000-01-01' ? $start : null,
            'time' => self::clock($d['Time'] ?? null),
            'purpose' => str_replace('-', '_', (string) $d['Purpose']),
            'description' => Values::text($d['Description'] ?? null),
            'online' => (int) ($d['Online'] ?? 0) === 1,
            'alternate_location' => (int) ($d['AlternateLocation'] ?? 0) === 1,
            'address' => Values::text($d['Address'] ?? null),
            'city' => Values::text($d['City'] ?? null),
            'province' => Values::text($d['Province'] ?? null),
            'postal_code' => Values::text($d['PostalCode'] ?? null),
            'map_url' => Values::text($d['MapUrl'] ?? null),
            'location_url' => Values::text($d['LocationUrl'] ?? null),
            'latitude' => $lat,
            'longitude' => $lng,
        ];
    }

    /** `HH:MM:SS` to `HH:MM`; the wall-clock time is never converted. */
    private static function clock(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^(\d{2}):(\d{2})/', $v, $m) === 1 ? $m[1] . ':' . $m[2] : null;
    }

    /**
     * The geocoder JSON the park and park-day tables store: `{"location":{"lat":..,"lng":..}}`, or only bounds
     * (the website reads the north-east corner then). Anything else is "no coordinates".
     *
     * @return array{0:?float,1:?float}
     */
    private static function latLng(mixed $json): array
    {
        if (!is_string($json) || trim($json) === '') {
            return [null, null];
        }
        $loc = json_decode(stripslashes($json), true);
        if (!is_array($loc)) {
            return [null, null];
        }
        $pt = $loc['location'] ?? ($loc['bounds']['northeast'] ?? null);
        if (!is_array($pt) || !is_numeric($pt['lat'] ?? null) || !is_numeric($pt['lng'] ?? null)) {
            return [null, null];
        }

        return [(float) $pt['lat'], (float) $pt['lng']];
    }

    /** Domain text that went through nl2br: back to plain text with line breaks. */
    private static function plain(mixed $v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $s = trim(preg_replace('#<br\s*/?>#i', '', $v) ?? $v);

        return $s === '' ? null : $s;
    }
}
