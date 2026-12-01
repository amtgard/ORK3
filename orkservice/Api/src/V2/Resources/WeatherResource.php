<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/**
 * Weather family (catalog section 15): the public weather page reads. Every route here serves only what the
 * cron-warmed `ork_park_weather` cache and the park-day and event tables already hold: no route can reach the
 * upstream weather service (P2-23). Park weather and the two archive routes are in WeatherParkResource.
 *
 * The answers do not depend on the viewer, so each is kept in the server-side result cache for 300 seconds
 * (`$ctx->cached`) and the Presenter has nothing to filter (every property is public, as on the website's
 * logged-out weather page).
 */
final class WeatherResource extends WeatherMapping
{
    private const TTL = 300;
    private const DEFAULT_DAYS = 7;

    #[OA\Get(
        path: '/v2/weather/summary',
        operationId: 'getWeatherSummary',
        summary: 'Get the weather rundown for a day',
        description: 'Returns the weather rundown the website shows at the top of its weather page: for the parks with an in-person park day '
            . 'on the date, how many carry each warning badge (extreme heat, frostbite risk, thunderstorms, severe wind, very high UV), '
            . 'the worst-hit park, and how many events in the next seven days are on or near a warning. It reads only the forecast cache '
            . 'and never contacts a weather service. The date defaults to today. Anyone may call it, with or without a key.',
        tags: ['Weather'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'date', in: 'query', required: false, description: 'The day to summarise; defaults to today.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-05')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The rundown.', content: new OA\JsonContent(ref: '#/components/schemas/WeatherSummaryEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['Weather/GetDailySummary']]
    )]
    public function summary(Request $request, Context $ctx): Result
    {
        $date = (string) ($request->input['query']['date'] ?? date('Y-m-d'));
        $data = $ctx->cached(['date' => $date], self::TTL, function () use ($ctx, $date): array {
            // GetDailySummary returns the plain summary array (no status wrapper) and reads only cached rows.
            return self::mapSummary((array) $ctx->domain(\WeatherService::class)->GetDailySummary('', $date));
        });
        return Result::ok($data, 'WeatherSummary');
    }

    #[OA\Get(
        path: '/v2/weather/play',
        operationId: 'listWeatherPlay',
        summary: 'List the parks playing on a day with their forecast',
        description: 'Returns every active park with an in-person park day on the date, each with its park days, the forecast for that day '
            . 'from the cache and its safety badges, worst weather first. A park whose forecast is missing says why in `forecast_status`. '
            . 'It reads only the forecast cache and never contacts a weather service. The date defaults to today. '
            . 'Anyone may call it, with or without a key.',
        tags: ['Weather'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'date', in: 'query', required: false, description: 'The day to list; defaults to today.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-05')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The parks playing that day.', content: new OA\JsonContent(ref: '#/components/schemas/WeatherPlayParkListEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['Weather/GetPlayForDate']]
    )]
    public function play(Request $request, Context $ctx): Result
    {
        $date = (string) ($request->input['query']['date'] ?? date('Y-m-d'));
        $rows = $ctx->cached(['date' => $date], self::TTL, function () use ($ctx, $date): array {
            $parks = (array) $ctx->domain(\WeatherService::class)->GetPlayForDate('', $date);
            return array_map([self::class, 'mapPlayPark'], array_values($parks));
        });
        return Result::collection($rows, 'WeatherPlayPark', null, null, ['count' => count($rows)]);
    }

    #[OA\Get(
        path: '/v2/weather/upcoming-events',
        operationId: 'listWeatherUpcomingEvents',
        summary: 'List upcoming events with their forecast',
        description: 'Returns the published events under way or starting in the next few days (seven by default), each with the forecast for its '
            . 'start day and the safety badges of that forecast, ordered by start. Draft events are never listed. A forecast is null when the '
            . 'cache has none for that place and day. It reads only the forecast cache and never contacts a weather service. '
            . 'Anyone may call it, with or without a key.',
        tags: ['Weather'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'days', in: 'query', required: false, description: 'How many days ahead to look.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 14, default: 7, example: 7)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The upcoming events.', content: new OA\JsonContent(ref: '#/components/schemas/WeatherUpcomingEventListEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['Weather/GetUpcomingEventsWithForecast']]
    )]
    public function upcomingEvents(Request $request, Context $ctx): Result
    {
        $days = (int) ($request->input['query']['days'] ?? self::DEFAULT_DAYS);
        $rows = $ctx->cached(['days' => $days], self::TTL, function () use ($ctx, $days): array {
            // The domain method has no draft filter (P2-28), so keep only the occurrences of published events.
            $published = array_flip($ctx->domain(\ApiDataWeather::class)->upcoming_published_events($days));
            $out = [];
            foreach ((array) $ctx->domain(\WeatherService::class)->GetUpcomingEventsWithForecast('', $days) as $e) {
                if (isset($published[(int) $e['event_calendardetail_id']])) {
                    $out[] = self::mapUpcomingEvent((array) $e);
                }
            }
            return $out;
        });
        return Result::collection($rows, 'WeatherUpcomingEvent', null, null, ['count' => count($rows)]);
    }

    #[OA\Get(
        path: '/v2/weather/freshness',
        operationId: 'getWeatherFreshness',
        summary: 'Get how fresh the cached forecasts are',
        description: 'Returns the sentence the website shows under its weather page header, such as "Forecasts updated within the last hour.", '
            . 'worked out from the median age of the cached park forecasts. The phrase is null when the cache holds no forecasts. '
            . 'Anyone may call it, with or without a key.',
        tags: ['Weather'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The freshness phrase.', content: new OA\JsonContent(ref: '#/components/schemas/WeatherFreshnessEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['Weather/GetFreshnessPhrase']]
    )]
    public function freshness(Request $request, Context $ctx): Result
    {
        $data = $ctx->cached([], self::TTL, function () use ($ctx): array {
            $phrase = (string) $ctx->domain(\WeatherService::class)->GetFreshnessPhrase();
            return ['phrase' => $phrase === '' ? null : $phrase];
        });
        return Result::ok($data, 'WeatherFreshness');
    }

    #[OA\Get(
        path: '/v2/weather/severities',
        operationId: 'listWeatherSeverities',
        summary: 'List the weather severity of several dates',
        description: 'Returns, for each date asked (at most 31), the worst safety badge among the parks playing in person that day: `none` when no '
            . 'park plays, `ok` when parks play and none carries a badge, else `caution` or `warning`. The website uses it for the warning dots on '
            . 'its date strip. Dates are answered in the order given, repeats once. It reads only the forecast cache. Anyone may call it, with or without a key.',
        tags: ['Weather'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(name: 'dates', in: 'query', required: true, description: 'Comma-separated dates (YYYY-MM-DD), at most 31.', style: 'form', explode: false, schema: new OA\Schema(type: 'array', minItems: 1, maxItems: 31, items: new OA\Items(type: 'string', format: 'date', maxLength: 10, example: '2026-12-05'))),
        ],
        responses: [
            new OA\Response(response: 200, description: 'One severity per date.', content: new OA\JsonContent(ref: '#/components/schemas/WeatherSeverityListEnvelope')),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['Weather/GetStripSeverities']]
    )]
    public function severities(Request $request, Context $ctx): Result
    {
        $dates = array_values(array_unique(array_map('strval', (array) ($request->input['query']['dates'] ?? []))));
        $rows = $ctx->cached(['dates' => $dates], self::TTL, function () use ($ctx, $dates): array {
            $by = (array) $ctx->domain(\WeatherService::class)->GetStripSeverities('', $dates);
            $out = [];
            foreach ($dates as $d) {
                $out[] = ['date' => $d, 'severity' => (string) ($by[$d] ?? 'none')];
            }
            return $out;
        });
        return Result::collection($rows, 'WeatherSeverity', null, null, ['count' => count($rows)]);
    }

    // ---- mapping ----------------------------------------------------------------------

    /** @param array<string,mixed> $s */
    private static function mapSummary(array $s): array
    {
        $kingdoms = (array) ($s['badge_kingdoms'] ?? []);
        $counts = [];
        foreach ((array) ($s['badge_counts'] ?? []) as $label => $n) {
            $by = [];
            foreach ((array) ($kingdoms[$label] ?? []) as $k => $c) {
                $by[] = ['kingdom_name' => (string) $k, 'count' => (int) $c];
            }
            $counts[] = ['label' => (string) $label, 'count' => (int) $n, 'kingdoms' => $by];
        }
        $sp = $s['standout_park'] ?? null;
        return [
            'date' => (string) ($s['date'] ?? date('Y-m-d')),
            'total_parks' => (int) ($s['total_parks'] ?? 0),
            'badge_counts' => $counts,
            'standout_park' => !is_array($sp) ? null : [
                'park_id' => (int) $sp['park_id'],
                'name' => (string) $sp['name'],
                'kingdom_name' => self::text($sp['kingdom'] ?? null),
                'flags' => array_map('strval', (array) ($sp['flags'] ?? [])),
                'app_hi_f' => self::num($sp['app_hi_f'] ?? null),
            ],
            'event_count' => (int) ($s['event_count'] ?? 0),
            'event_concerning' => (int) ($s['event_concerning'] ?? 0),
            'no_play_today' => (bool) ($s['no_play_today'] ?? false),
        ];
    }

    /** @param array<string,mixed> $p */
    private static function mapPlayPark(array $p): array
    {
        $schedules = [];
        foreach ((array) ($p['schedules'] ?? []) as $s) {
            $schedules[] = [
                'parkday_id' => (int) $s['parkday_id'],
                'purpose' => (string) $s['purpose'],
                'time' => self::clock($s['time'] ?? null),
                'description' => self::text($s['description'] ?? null),
            ];
        }
        return [
            'park_id' => (int) $p['park_id'],
            'park_name' => (string) $p['park_name'],
            'kingdom_name' => self::text($p['kingdom_name'] ?? null),
            'lat' => self::num($p['lat'] ?? null),
            'lng' => self::num($p['lng'] ?? null),
            'schedules' => $schedules,
            'forecast' => self::mapForecast($p['forecast'] ?? null),
            'forecast_status' => (string) $p['forecast_status'],
            'badges' => self::mapBadges($p['badges'] ?? []),
        ];
    }

    /** @param array<string,mixed> $e */
    private static function mapUpcomingEvent(array $e): array
    {
        $park = (int) ($e['park_id'] ?? 0);
        return [
            'event_id' => (int) $e['event_id'],
            'occurrence_id' => (int) $e['event_calendardetail_id'],
            'name' => (string) $e['name'],
            'park_id' => $park > 0 ? $park : null,
            'park_name' => self::text($e['park_name'] ?? null),
            'kingdom_name' => self::text($e['kingdom_name'] ?? null),
            'lat' => self::num($e['lat'] ?? null),
            'lng' => self::num($e['lng'] ?? null),
            'start' => self::localDateTime($e['event_start'] ?? null),
            'end' => self::localDateTime($e['event_end'] ?? null),
            'forecast' => self::mapForecast($e['forecast'] ?? null),
            'badges' => self::mapBadges($e['badges'] ?? []),
        ];
    }
}
