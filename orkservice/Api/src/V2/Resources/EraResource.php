<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/**
 * Era Phoenice family (catalog section 15): Amtgard's in-world calendar. Pure date arithmetic over a constant
 * holiday list: no database, no cache, nothing viewer-specific. Thin wrappers over EraPhoeniceService.
 */
final class EraResource
{
    #[OA\Get(
        path: '/v2/era-phoenice/today',
        operationId: 'getEraPhoeniceToday',
        summary: 'Get today in Era Phoenice',
        description: 'Returns today\'s date written in Era Phoenice and Era Imperium, the holiday that falls today if any, and the nearest holidays '
            . 'before and after. "Today" is the ORK server\'s calendar day (US Central). Anyone may call it, with or without a key.',
        tags: ['Era Phoenice'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Today in the in-world calendars.', content: new OA\JsonContent(ref: '#/components/schemas/EraPhoeniceDateEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['EraPhoenice/GetToday']]
    )]
    public function today(Request $request, Context $ctx): Result
    {
        return Result::ok(self::mapDate((array) $ctx->domain(\EraPhoeniceService::class)->GetToday()), 'EraPhoeniceDate');
    }

    #[OA\Get(
        path: '/v2/era-phoenice/dates/{date}',
        operationId: 'getEraPhoeniceDate',
        summary: 'Get a date in Era Phoenice',
        description: 'Returns the given calendar date written in Era Phoenice and Era Imperium, the holiday that falls on it if any, and the '
            . 'nearest holidays before and after. The answer for a date never changes. Anyone may call it, with or without a key.',
        tags: ['Era Phoenice'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/Date'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The date in the in-world calendars.', content: new OA\JsonContent(ref: '#/components/schemas/EraPhoeniceDateEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 86400, 'ork-person-level' => false, 'ork-replaces' => ['EraPhoenice/GetDate']]
    )]
    public function date(Request $request, Context $ctx): Result
    {
        $date = (string) $request->params['date'];
        $r = (array) $ctx->domain(\EraPhoeniceService::class)->GetDate($date);
        if (($r['ok'] ?? false) !== true) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Date not found', 'Not a calendar date (YYYY-MM-DD).');
        }
        return Result::ok(self::mapDate($r), 'EraPhoeniceDate');
    }

    #[OA\Get(
        path: '/v2/era-phoenice/holidays',
        operationId: 'listEraPhoeniceHolidays',
        summary: 'List the Amtgard holidays',
        description: 'Returns the canonical list of Amtgard holidays in calendar order. Each is anchored to a civil month and day, so it falls on the '
            . 'same Gregorian date every year. Anyone may call it, with or without a key.',
        tags: ['Era Phoenice'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The holidays.', content: new OA\JsonContent(ref: '#/components/schemas/EraPhoeniceHolidayListEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 86400, 'ork-person-level' => false, 'ork-replaces' => ['EraPhoenice/GetHolidays']]
    )]
    public function holidays(Request $request, Context $ctx): Result
    {
        $r = (array) $ctx->domain(\EraPhoeniceService::class)->GetHolidays();
        $items = [];
        foreach ((array) ($r['holidays'] ?? []) as $monthDay => $name) {
            $items[] = ['month_day' => (string) $monthDay, 'name' => (string) $name];
        }
        return Result::collection($items, 'EraPhoeniceHoliday', null, null, ['count' => count($items)]);
    }

    /** @param array<string,mixed> $p the service's payload */
    private static function mapDate(array $p): array
    {
        $holiday = static fn ($h): ?array => is_array($h) ? ['name' => (string) $h['name'], 'date' => (string) $h['date'], 'civil' => (string) $h['civil']] : null;
        $ep = static fn (array $x): array => ['year' => (int) $x['year'], 'month' => (string) $x['month'], 'day' => (int) $x['day'], 'formatted' => (string) $x['formatted']];
        return [
            'date' => (string) $p['date'],
            'ep' => $ep((array) $p['ep']),
            'imperium' => $ep((array) $p['imperium']),
            'holiday' => isset($p['holiday']) && $p['holiday'] !== '' ? (string) $p['holiday'] : null,
            'last_holiday' => $holiday($p['last_holiday'] ?? null),
            'next_holiday' => $holiday($p['next_holiday'] ?? null),
        ];
    }
}
