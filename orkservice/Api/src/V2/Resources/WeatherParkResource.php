<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\DomainResult;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\RateLimit\Limits;

/**
 * Weather family, place-specific reads (catalog section 15): one park's cached forecast, and archived (past)
 * weather for a park or for coordinates.
 *
 * P2-23: the forecast route reads `ork_park_weather` through `ApiDataWeather::park_forecast_cached` and never calls
 * `Weather::for_park` / `for_parks` (they refresh inline: an upstream request and an upsert). The archive routes can
 * cost an upstream request, so they are signed-in only, peek the cache first (`archive_cache_peek`: free) and, only on
 * a miss, charge the caller's daily allowance and then the site-wide one before `Weather::GetArchiveForCoords`.
 */
final class WeatherParkResource extends WeatherMapping
{
    private const TTL = 300;

    #[OA\Get(
        path: '/v2/parks/{park_id}/weather',
        operationId: 'getParkWeather',
        summary: 'Get the cached weather forecast of a park',
        description: 'Returns the forecast for one day at the park, and the safety badges of that forecast, from the ORK weather cache that a '
            . 'scheduled job refreshes. It never asks a weather service, so the forecast can be a little old, and is null when the cache '
            . 'has none for that park and day (no row yet, a park with no recent sign-ins, or a day outside the cached week). The date '
            . 'defaults to today. Anyone may call it, with or without a key.',
        tags: ['Weather'],
        security: [[], ['orkKey' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/ParkId'),
            new OA\Parameter(name: 'date', in: 'query', required: false, description: 'The day; defaults to today.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-12-05')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The park forecast.', content: new OA\JsonContent(ref: '#/components/schemas/WeatherParkEnvelope')),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 300, 'ork-person-level' => false, 'ork-replaces' => ['Weather/GetForecastForPark']]
    )]
    public function parkWeather(Request $request, Context $ctx): Result
    {
        $parkId = (int) $request->params['park_id'];
        $this->requirePark($ctx, $parkId);
        $date = (string) ($request->input['query']['date'] ?? date('Y-m-d'));
        $data = $ctx->cached(['park_id' => $parkId, 'date' => $date], self::TTL, function () use ($ctx, $parkId, $date): array {
            $r = $ctx->domain(\ApiDataWeather::class)->park_forecast_cached($parkId, $date);
            return [
                'park_id' => $parkId,
                'date' => $date,
                'forecast' => self::mapForecast($r['forecast']),
                'badges' => self::mapBadges($r['badges']),
            ];
        });
        return Result::ok($data, 'WeatherPark');
    }

    #[OA\Get(
        path: '/v2/parks/{park_id}/weather/archive',
        operationId: 'getParkWeatherArchive',
        summary: 'Get the observed weather at a park on a past date',
        description: 'Returns the weather that was observed on a past day at the park\'s coordinates (rounded to two decimals). Archive data '
            . 'is published about five days late and starts in 1940, so a nearer or older date is rejected. An answer already held in the '
            . 'ORK cache is free; an uncached one asks an outside weather service, which counts against a per-player daily allowance and a '
            . 'site-wide daily allowance (429 or 503 when spent). Needs a key with the attendance:read scope and a session token.',
        tags: ['Weather'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/ParkId'),
            new OA\Parameter(name: 'date', in: 'query', required: true, description: 'The past day (YYYY-MM-DD), at least six days ago and not before 1940.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-02')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The observed weather.', content: new OA\JsonContent(ref: '#/components/schemas/WeatherArchiveEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'attendance:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 5, 'ork-person-level' => false, 'ork-replaces' => ['Weather/GetArchiveForPark']]
    )]
    public function parkArchive(Request $request, Context $ctx): Result
    {
        $parkId = (int) $request->params['park_id'];
        $this->requirePark($ctx, $parkId);
        $date = (string) $request->input['query']['date'];
        $this->requireArchivableDate($date);
        // The park's own coordinates (the domain's resolver, which also reads the legacy location blob), then the same
        // two-decimal rounding as the coordinate route so both routes share one cache entry per place and day.
        $coords = $ctx->domain(\Weather::class)->coords_for_park($parkId);
        if (!is_array($coords)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'No coordinates', 'The park has no known location, so there is no archive weather for it.');
        }
        return $this->archive($ctx, round((float) $coords[0], 2), round((float) $coords[1], 2), $date);
    }

    #[OA\Get(
        path: '/v2/weather/archive',
        operationId: 'getWeatherArchive',
        summary: 'Get the observed weather at coordinates on a past date',
        description: 'Returns the weather observed on a past day at a place, given as latitude and longitude (rounded to two decimals, about a '
            . 'kilometre, so nearby requests share one cached answer). Archive data is published about five days late and starts in 1940, so a '
            . 'nearer or older date is rejected. An answer already held in the ORK cache is free; an uncached one asks an outside weather '
            . 'service, which counts against a per-player daily allowance and a site-wide daily allowance (429 or 503 when spent). '
            . 'Needs a key with the attendance:read scope and a session token.',
        tags: ['Weather'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'lat', in: 'query', required: true, description: 'Latitude in degrees.', schema: new OA\Schema(type: 'number', minimum: -90, maximum: 90, example: 44.97)),
            new OA\Parameter(name: 'lng', in: 'query', required: true, description: 'Longitude in degrees.', schema: new OA\Schema(type: 'number', minimum: -180, maximum: 180, example: -93.26)),
            new OA\Parameter(name: 'date', in: 'query', required: true, description: 'The past day (YYYY-MM-DD), at least six days ago and not before 1940.', schema: new OA\Schema(type: 'string', format: 'date', maxLength: 10, example: '2026-11-02')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The observed weather.', content: new OA\JsonContent(ref: '#/components/schemas/WeatherArchiveEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'attendance:read', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 25, 'ork-person-level' => false, 'ork-replaces' => ['Weather/GetArchiveForCoords']]
    )]
    public function coordinateArchive(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $date = (string) $q['date'];
        $this->requireArchivableDate($date);
        return $this->archive($ctx, round((float) $q['lat'], 2), round((float) $q['lng'], 2), $date);
    }

    // ---- helpers ----------------------------------------------------------------------

    /** 404 for an unknown park (a public route has no fact reference to do it, so the handler checks the row). */
    private function requirePark(Context $ctx, int $parkId): void
    {
        if ($ctx->domain(\ApiFacts::class)->park_scope($parkId) === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Park not found');
        }
    }

    /** The domain refuses these dates with an empty answer before any request; say why instead, and charge nothing. */
    private function requireArchivableDate(string $date): void
    {
        $newest = date('Y-m-d', time() - \Weather::ARCHIVE_LAG_DAYS * 86400 - 86400);
        if ($date > $newest) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Date too recent', null, [
                ['field' => 'query.date', 'code' => 'too_recent', 'message' => 'Archive weather is published about ' . \Weather::ARCHIVE_LAG_DAYS . ' days late; ask for ' . $newest . ' or earlier.'],
            ]);
        }
        if ($date < '1940-01-01') {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Date too old', null, [
                ['field' => 'query.date', 'code' => 'too_old', 'message' => 'The archive starts on 1940-01-01.'],
            ]);
        }
    }

    /**
     * The shared archive path (P2-23). Order: peek the cache (free) -> the caller's daily allowance (429) -> the
     * site-wide daily allowance (503 unavailable) -> the domain fetch. A cache hit never touches either allowance.
     */
    private function archive(Context $ctx, float $lat, float $lng, string $date): Result
    {
        $data = $ctx->domain(\ApiDataWeather::class);
        $peek = $data->archive_cache_peek($lat, $lng, $date);
        if (!$peek['hit']) {
            $day = $ctx->limiter()->hitDay('weather_archive', (string) $ctx->actorId(), Limits::WEATHER_ARCHIVE_PER_ACTOR_DAY);
            if (!$day['allowed']) {
                throw new Problem(429, ErrorCodes::RATE_LIMITED, 'Daily archive allowance spent', 'You have used today\'s allowance of uncached archive lookups; repeat lookups of the same place and date are free.', [], ['Retry-After' => (string) max(1, (int) $day['reset'])]);
            }
            if (!$ctx->limiter()->consumeUpstream('weather_archive')) {
                throw new Problem(503, ErrorCodes::UNAVAILABLE, 'Archive weather unavailable', 'The site-wide daily allowance of archive lookups is spent; try again tomorrow, or ask for a place and date others have asked for.', [], ['Retry-After' => '3600']);
            }
            // FLAT Success([...]): status at the top, the answer in Detail; no token gate.
            $r = DomainResult::flat($ctx->domain(\Weather::class)->GetArchiveForCoords(['Lat' => $lat, 'Lng' => $lng, 'Date' => $date]))->orThrow();
            $peek = $data->archive_cache_peek($lat, $lng, $date);
            $weather = is_array($r->detail()) ? ($r->detail()['Weather'] ?? null) : null;
            if (!is_array($weather) && !$peek['hit']) {
                // Nothing came back and nothing was cached: the weather service failed (or is cooling down). Not cached, so a retry may succeed.
                throw new Problem(503, ErrorCodes::UNAVAILABLE, 'Archive weather unavailable', 'The weather service did not answer; try again shortly.', [], ['Retry-After' => '60']);
            }
            $peek = ['hit' => true, 'value' => is_array($weather) ? $weather : null];
        }
        $w = $peek['value'];
        if (!is_array($w)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'No archive weather', 'The weather service has no data for that place and date.');
        }
        return Result::ok([
            'lat' => $lat,
            'lng' => $lng,
            'date' => (string) $w['date'],
            'code' => isset($w['code']) ? (int) $w['code'] : null,
            'hi_f' => self::num($w['hi_f'] ?? null),
            'lo_f' => self::num($w['lo_f'] ?? null),
            'app_hi_f' => self::num($w['app_hi_f'] ?? null),
            'app_lo_f' => self::num($w['app_lo_f'] ?? null),
            'precip_inches' => self::num($w['precip_inches'] ?? null),
            'gusts_max' => self::num($w['gusts_max'] ?? null),
        ], 'WeatherArchive');
    }
}
