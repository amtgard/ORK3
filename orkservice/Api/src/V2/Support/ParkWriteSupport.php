<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;

/**
 * Pieces the Parks write resources share (Phase 3 W-07). Static, no SQL, no Context.
 */
final class ParkWriteSupport
{
    /** A 422 naming one body field. The code is a short machine word (`not_found`, `invalid`, `conflict`, `required`). */
    public static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => $field, 'code' => $code, 'message' => $message],
        ]);
    }

    /** API role value => the domain's office name (the inverse of OfficerRoles::map). */
    private const DOMAIN_ROLES = ['monarch' => 'Monarch', 'regent' => 'Regent', 'prime_minister' => 'Prime Minister', 'champion' => 'Champion', 'gmr' => 'GMR'];

    /** The domain's office name for an API role value (`prime_minister` -> `Prime Minister`). */
    public static function domainRole(string $role): string
    {
        return self::DOMAIN_ROLES[$role] ?? throw new \InvalidArgumentException('unknown officer role ' . $role);
    }

    private const WEEK_DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /**
     * The final state of a park day (a POST body over the defaults, or a PATCH body over the stored day), checked and
     * cleaned: the fields its recurrence needs must be present (422 `required`), the ones it does not use are cleared,
     * and an alternate location needs an address or a city. Keys are the ParkDayInput properties.
     *
     *   weekly          week_day
     *   week_of_month   week_of_month, week_day
     *   monthly         month_day
     *   every_x_weeks   week_interval, start_date (the weekday is the start date's)
     *
     * @param array<string,mixed> $day
     * @return array<string,mixed>
     * @throws Problem 422
     */
    public static function normaliseDay(array $day): array
    {
        $day['purpose'] = $day['purpose'] ?? 'other';
        $day['online'] = ($day['online'] ?? false) === true;
        $day['alternate_location'] = !$day['online'] && ($day['alternate_location'] ?? false) === true;
        $need = static function (string $field) use (&$day): void {
            if (!isset($day[$field]) || $day[$field] === '') {
                throw self::invalid('body.' . $field, 'required', 'This recurrence needs `' . $field . '`.');
            }
        };
        $uses = [
            'weekly' => ['week_day'],
            'week_of_month' => ['week_of_month', 'week_day'],
            'monthly' => ['month_day'],
            'every_x_weeks' => ['week_interval', 'start_date'],
        ][$day['recurrence']] ?? throw self::invalid('body.recurrence', 'invalid', 'Unknown recurrence.');
        foreach ($uses as $field) {
            $need($field);
        }
        foreach (['week_day', 'week_of_month', 'month_day', 'week_interval', 'start_date'] as $field) {
            if (!in_array($field, $uses, true)) {
                $day[$field] = null;
            }
        }
        if ($day['recurrence'] === 'every_x_weeks') {
            $day['week_day'] = strtolower(date('l', (int) strtotime((string) $day['start_date'])));
        }
        if ($day['alternate_location'] && trim((string) ($day['address'] ?? '')) === '' && trim((string) ($day['city'] ?? '')) === '') {
            throw self::invalid('body.address', 'required', 'An alternate location needs an address or a city.');
        }
        if (!$day['alternate_location']) {
            foreach (['address', 'city', 'province', 'postal_code', 'map_url'] as $field) {
                $day[$field] = null;
            }
        }

        return $day;
    }

    /**
     * The domain request keys (without Token and ParkId/ParkDayId) for a normalised park day. Built key by key
     * (P3-12): the domain's own location copy for a day that meets at the park, its blanking for an online one.
     *
     * @param array<string,mixed> $day the result of normaliseDay()
     * @return array<string,mixed>
     */
    public static function dayRequest(array $day): array
    {
        $recurrence = str_replace('_', '-', (string) $day['recurrence']);

        return [
            'Recurrence' => $recurrence,
            'WeekDay' => isset($day['week_day']) ? ucfirst((string) $day['week_day']) : 'None',
            'WeekOfMonth' => (int) ($day['week_of_month'] ?? 0),
            'MonthDay' => (int) ($day['month_day'] ?? 0),
            'StartDate' => (string) ($day['start_date'] ?? ''),
            'WeekInterval' => (int) ($day['week_interval'] ?? 0),
            'Time' => (string) $day['time'] . ':00',
            'Purpose' => str_replace('_', '-', (string) $day['purpose']),
            'Description' => (string) ($day['description'] ?? ''),
            'Online' => $day['online'] ? 1 : 0,
            'AlternateLocation' => $day['alternate_location'] ? 1 : 0,
            'Address' => (string) ($day['address'] ?? ''),
            'City' => (string) ($day['city'] ?? ''),
            'Province' => (string) ($day['province'] ?? ''),
            'PostalCode' => (string) ($day['postal_code'] ?? ''),
            'MapUrl' => (string) ($day['map_url'] ?? ''),
            'LocationUrl' => (string) ($day['location_url'] ?? ''),
        ];
    }
}
