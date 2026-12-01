<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;
use Ork\Api\V2\Support\EventVisibility;

/**
 * Live family (catalog section 15): the rolling 24-hour attendance feeds behind the website's live page. Both
 * are park-level and event-level aggregates; the domain strips the player id before the answer leaves it, and no
 * player is named here. The domain keeps its own short server-side cache (60 s and 20 s), which holds the raw
 * answer for every caller alike; the draft rule (P2-28) is applied AFTER that cache is read.
 */
final class LiveResource
{
    #[OA\Get(
        path: '/v2/live/stats',
        operationId: 'getLiveStats',
        summary: 'Get live attendance counts',
        description: 'Returns sign-in counts for the last 24 hours, the last 3 hours and the last 30 minutes, per park and per event, with the '
            . 'park or event place and each park\'s current weather from the ORK weather cache. No player is named. The name of an event that is '
            . 'not published (a draft) is null. Anyone may call it, with or without a key.',
        tags: ['Live'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The live counts.', content: new OA\JsonContent(ref: '#/components/schemas/LiveStatsEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 30, 'ork-person-level' => false, 'ork-replaces' => ['Live/GetStats']]
    )]
    public function stats(Request $request, Context $ctx): Result
    {
        $s = (array) $ctx->domain(\LiveService::class)->GetStats();
        $published = $this->publishedChecker($ctx, array_keys((array) ($s['events'] ?? [])));

        $parks = [];
        foreach ((array) ($s['parks'] ?? []) as $pid => $p) {
            if (!isset($p['name'])) {
                continue; // a park since removed: no name, nothing to show
            }
            $wx = $p['weather'] ?? null;
            $parks[] = [
                'park_id' => (int) $pid,
                'name' => (string) $p['name'],
                'kingdom_name' => self::text($p['kingdom'] ?? null),
                'city' => self::text($p['city'] ?? null),
                'province' => self::text($p['province'] ?? null),
                'title' => self::text($p['title'] ?? null),
                'tier' => (int) ($p['tier'] ?? 0),
                'lat' => self::coord($p['lat'] ?? null),
                'lng' => self::coord($p['lng'] ?? null),
                'day' => (int) $p['day'],
                'h3' => (int) $p['h3'],
                'm30' => (int) $p['m30'],
                'weather' => !is_array($wx) ? null : [
                    'temp_f' => self::num($wx['temp_f'] ?? null),
                    'code' => isset($wx['code']) ? (int) $wx['code'] : null,
                    'is_day' => isset($wx['is_day']) ? (bool) $wx['is_day'] : null,
                    'wind_mph' => self::num($wx['wind_mph'] ?? null),
                    'hi_f' => self::num($wx['hi_f'] ?? null),
                    'lo_f' => self::num($wx['lo_f'] ?? null),
                    'precip_pct' => isset($wx['precip_pct']) ? (int) $wx['precip_pct'] : null,
                ],
            ];
        }
        $events = [];
        foreach ((array) ($s['events'] ?? []) as $eid => $e) {
            $cd = (int) ($e['calendar_detail_id'] ?? 0);
            $events[] = [
                'event_id' => (int) $eid,
                'occurrence_id' => $cd > 0 ? $cd : null,
                'name' => $published((int) $eid) ? self::text($e['name'] ?? null) : null,
                'kingdom_name' => self::text($e['kingdom'] ?? null),
                'lat' => self::coord($e['lat'] ?? null),
                'lng' => self::coord($e['lng'] ?? null),
                'coord_source' => (string) ($e['coord_source'] ?? 'none'),
                'day' => (int) $e['day'],
                'h3' => (int) $e['h3'],
                'm30' => (int) $e['m30'],
            ];
        }
        return Result::ok([
            'now' => self::localDateTime($s['now'] ?? null) ?? date('Y-m-d\TH:i:s'),
            'active_3h' => (int) ($s['active_3h'] ?? 0),
            'parks' => $parks,
            'events' => $events,
        ], 'LiveStats');
    }

    #[OA\Get(
        path: '/v2/live/recent',
        operationId: 'listLiveRecent',
        summary: 'List the most recent sign-ins',
        description: 'Returns up to 50 of the latest sign-ins of the last 24 hours, newest first, for a live ticker: when, where, whether it was the '
            . 'player\'s first ever and whether they signed in themself or online. The player is never named. The name of an event that is not '
            . 'published (a draft) is null. Anyone may call it, with or without a key.',
        tags: ['Live'],
        security: [[], ['orkKey' => []]],
        responses: [
            new OA\Response(response: 200, description: 'The recent sign-ins.', content: new OA\JsonContent(ref: '#/components/schemas/LiveSigninListEnvelope')),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: ['ork-scope' => 'public', 'ork-policy' => ['name' => 'public'], 'ork-cost' => 1, 'ork-cache' => 10, 'ork-person-level' => false, 'ork-replaces' => ['Live/GetRecent']]
    )]
    public function recent(Request $request, Context $ctx): Result
    {
        $s = (array) $ctx->domain(\LiveService::class)->GetRecent();
        $published = $this->publishedChecker($ctx, array_map(static fn ($t): int => (int) (array_values((array) $t)[2] ?? 0), (array) ($s['signins'] ?? [])));
        $parks = (array) ($s['parks'] ?? []);
        $events = (array) ($s['events'] ?? []);
        $items = [];
        // Each row is the compact tuple [iso_time, park_id, event_id, calendar_detail_id, first_ever, self, online].
        foreach ((array) ($s['signins'] ?? []) as $t) {
            [$at, $pid, $eid, $cd, $first, $self, $online] = array_values((array) $t) + [null, 0, 0, 0, 0, 0, 0];
            $items[] = [
                'entered_at' => (string) $at,
                'park_id' => (int) $pid > 0 ? (int) $pid : null,
                'park_name' => self::text($parks[$pid]['name'] ?? null),
                'park_title' => self::text($parks[$pid]['title'] ?? null),
                'event_id' => (int) $eid > 0 ? (int) $eid : null,
                'occurrence_id' => (int) $cd > 0 ? (int) $cd : null,
                'event_name' => (int) $eid > 0 && $published((int) $eid) ? self::text($events[$eid]['name'] ?? null) : null,
                'first_ever' => (int) $first === 1,
                'self_service' => (int) $self === 1,
                'online' => (int) $online === 1,
            ];
        }
        return Result::collection($items, 'LiveSignin', null, null, ['count' => count($items)]);
    }

    /**
     * P2-28: a closure answering whether an event id is published, from one batched EventVisibility::publishedOnly
     * over the ids the answer mentions (at most 200 per call, so chunked). A missing event is not published (its name
     * is never shown).
     *
     * @param list<int|string> $eventIds
     */
    private function publishedChecker(Context $ctx, array $eventIds): \Closure
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $eventIds), static fn (int $i): bool => $i > 0)));
        $published = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach (EventVisibility::publishedOnly($ctx, $chunk) as $id) {
                $published[$id] = true;
            }
        }
        return static fn (int $eventId): bool => isset($published[$eventId]);
    }

    private static function text(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }

    private static function num(mixed $v): ?float
    {
        return $v === null || $v === '' ? null : (float) $v;
    }

    /** The domain stores "unknown" as 0: a coordinate of exactly 0 is null. */
    private static function coord(mixed $v): ?float
    {
        return $v === null || (float) $v == 0.0 ? null : (float) $v;
    }

    private static function localDateTime(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? str_replace(' ', 'T', substr($v, 0, 19)) : null;
    }
}
