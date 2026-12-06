<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\RateLimit\Limits;

/**
 * GET /v2/geocode (W-23.1, P3-46e): an address to coordinates, for a park or event location picker.
 *
 * Geocoding is a paid upstream, so the order is fixed (P3-46e): a server with no upstream configured answers 503 first and
 * charges nothing (CL-P3D); then the caller's daily allowance (Limits::GEOCODE_PER_ACTOR_DAY)
 * is charged on EVERY lookup, cached or not, so a caller cannot use the route to learn which addresses others asked for at
 * no cost; then the cache (ApiDataGeocode, 30 days per normalised address); then, on a miss only, the site-wide upstream
 * allowance (ORK_API_GEOCODE_DAILY_GLOBAL) and one upstream call. The route answers only the fields it publishes, never
 * the upstream's raw text, and the address travels only as one URL-encoded parameter of that call (no other upstream
 * parameter is reachable). Only the route's own address text reaches the upstream: no reverse geocoding, no URL.
 */
final class GeocodeResource
{
    #[OA\Get(
        path: '/v2/geocode',
        operationId: 'getGeocode',
        summary: 'Find the coordinates of an address',
        description: 'Returns the place an address resolves to: coordinates, the formatted address, city, state or province and postal code, as a '
            . 'park or event location picker needs them. Each signed-in player may look up 20 addresses a day (429 after that), cached or not. '
            . 'Answers are cached by address (letter case and spacing ignored) for 30 days, and an address that matched nothing for a day; '
            . 'an uncached lookup also counts against a site-wide daily allowance of outside geocoding (503 when it is spent, or when the '
            . 'geocoder is unavailable). An address that matches nothing is 404. A server with no geocoder configured answers 503 and counts '
            . 'nothing against the allowance. Charged 25. When the rate store is unavailable the per-player allowance is not enforced (it fails open).',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'address', in: 'query', required: true, description: 'The address or place name to look up, 3 to 200 characters, no control characters.', schema: new OA\Schema(type: 'string', minLength: 3, maxLength: 200, example: '1600 Pennsylvania Ave NW, Washington DC')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The place.', content: new OA\JsonContent(ref: '#/components/schemas/GeocodePlaceEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 25, 'ork-replaces' => ['Map/Geocode']]
    )]
    public function lookup(Request $request, Context $ctx): Result
    {
        $address = trim((string) $request->input['query']['address']);
        $normal = \ApiDataGeocode::normalise_address($address);
        if (preg_match('/[\x00-\x1F\x7F]/', $address) === 1 || mb_strlen($normal, 'UTF-8') < 3) {
            throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
                ['field' => 'query.address', 'code' => 'invalid', 'message' => 'Give an address of at least 3 visible characters, with no control characters.'],
            ]);
        }

        $geo = $ctx->domain(\ApiDataGeocode::class);
        // A server without a Maps key answers 503 before anything is charged (CL-P3D, W-23 review minor 2): otherwise each
        // caller's daily allowance would be spent on lookups that cannot happen, and stay spent once the key is set.
        if (!$geo->upstream_configured()) {
            throw self::unavailable('Address lookup is not configured on this server.', 3600);
        }

        $day = $ctx->limiter()->hitDay('geocode', (string) $ctx->actorId(), Limits::GEOCODE_PER_ACTOR_DAY);
        if (!$day['allowed']) {
            throw new Problem(429, ErrorCodes::RATE_LIMITED, 'Daily geocoding allowance spent', 'You have used today\'s allowance of address lookups.', [], ['Retry-After' => (string) max(1, (int) $day['reset'])]);
        }

        $hit = $geo->cached_place($address);
        if (!$hit['hit']) {
            if (!$ctx->limiter()->consumeUpstream('geocode')) {
                throw self::unavailable('The site-wide daily allowance of address lookups is spent; try again tomorrow.', 3600);
            }
            $found = $geo->lookup_place($address);
            if ($found['outcome'] === 'failed') {
                throw self::unavailable('The geocoder did not answer; try again shortly.', 60);
            }
            $hit = ['hit' => true, 'place' => $found['place']];
        }
        $place = $hit['place'];
        if (!is_array($place)) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'No place found', 'No place matches that address.');
        }

        return Result::ok([
            'address' => $place['address'] ?? null,
            'latitude' => (float) $place['latitude'],
            'longitude' => (float) $place['longitude'],
            'location_type' => $place['location_type'] ?? null,
            'city' => $place['city'] ?? null,
            'province' => $place['province'] ?? null,
            'postal_code' => $place['postal_code'] ?? null,
        ], 'GeocodePlace');
    }

    private static function unavailable(string $detail, int $retryAfter): Problem
    {
        return new Problem(503, ErrorCodes::UNAVAILABLE, 'Geocoding unavailable', $detail, [], ['Retry-After' => (string) $retryAfter]);
    }
}
