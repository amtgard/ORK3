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
 * The kingdom's subscribable ICS feed (catalog section 5). Source: ApiDataCalendar::published_events_for_ics, so a
 * draft event is never listed (P2-28), and the ETag hashes the newest modification AND the row count of the
 * published set, so a deletion changes it (P2-29). The body is built only when the answer is not a 304.
 */
final class CalendarIcsResource
{
    #[OA\Get(
        path: '/v2/kingdoms/{kingdom_id}/events.ics',
        operationId: 'getKingdomEventsIcs',
        summary: 'Get a kingdom\'s events as an ICS feed',
        description: 'Returns an iCalendar (RFC 5545) feed of the kingdom\'s published events, and those of its counted principalities, that start from '
            . 'today to twelve months ahead, soonest first: title, start and end (wall-clock, no zone), description, location and link. '
            . 'Draft events are never listed. The answer carries an `ETag` (send it back as `If-None-Match` for a 304) that changes when an event '
            . 'is added, edited or removed, and is cached for fifteen minutes. Any application key may call it.',
        tags: ['Calendar'],
        security: [[], ['orkKey' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/KingdomId')],
        responses: [
            new OA\Response(response: 200, description: 'The iCalendar feed.', content: new OA\MediaType(mediaType: 'text/calendar', schema: new OA\Schema(type: 'string'))),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'public',
            'ork-policy' => ['name' => 'public'],
            'ork-cost' => 1,
            'ork-cache' => 900,
            'ork-stream' => true,
            'ork-person-level' => false,
            'ork-replaces' => ['KingdomProfile/ExportKingdomEventsIcs'],
        ]
    )]
    public function ics(Request $request, Context $ctx): Result
    {
        $kingdomId = (int) $request->params['kingdom_id'];
        $data = $ctx->domain(\ApiDataCalendar::class);
        $name = $data->kingdom_name($kingdomId);
        if ($name === null) {
            throw new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found');
        }
        $fp = $data->ics_fingerprint($kingdomId);
        $etag = '"' . hash('sha256', 'ics|' . $kingdomId . '|' . $fp['count'] . '|' . $fp['max_modified'] . '|' . gmdate('Y-m-d')) . '"';

        return Result::stream('text/calendar; charset=utf-8', static function () use ($data, $kingdomId, $name): void {
            echo self::build($name, $data->published_events_for_ics($kingdomId));
        })->withEtag($etag);
    }

    /**
     * @param list<array<string,mixed>> $rows
     */
    private static function build(string $kingdomName, array $rows): string
    {
        $name = trim($kingdomName) === '' ? 'Kingdom' : $kingdomName;
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//ORK3//Amtgard ORK//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
            self::fold('X-WR-CALNAME:' . self::escape($name . ' Events'))];
        foreach ($rows as $r) {
            $start = self::local((string) ($r['event_start'] ?? ''));
            if ($start === null || (int) ($r['event_calendardetail_id'] ?? 0) === 0) {
                continue;
            }
            $end = self::local((string) ($r['event_end'] ?? '')) ?? gmdate('Ymd\THis', strtotime((string) $r['event_start'] . ' UTC') + 3600);
            $stamp = strtotime((string) ($r['modified'] ?? '') . ' UTC');
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = self::fold('UID:event-' . (int) $r['event_id'] . '-' . (int) $r['event_calendardetail_id'] . '@ork3');
            $lines[] = 'DTSTAMP:' . gmdate('Ymd\THis\Z', $stamp !== false ? $stamp : 0);
            $lines[] = 'DTSTART:' . $start;
            $lines[] = 'DTEND:' . $end;
            $lines[] = self::fold('SUMMARY:' . self::escape((string) $r['name']));
            $desc = trim(strip_tags((string) ($r['description'] ?? '')));
            if ($desc !== '') {
                $lines[] = self::fold('DESCRIPTION:' . self::escape($desc));
            }
            $loc = implode(', ', array_filter([$r['address'] ?? '', $r['city'] ?? '', $r['province'] ?? '', $r['postal_code'] ?? '', $r['country'] ?? ''], static fn ($p): bool => trim((string) $p) !== ''));
            if ($loc !== '') {
                $lines[] = self::fold('LOCATION:' . self::escape($loc));
            }
            $url = trim((string) preg_replace('/[\r\n]/', '', (string) ($r['url'] ?? '')));
            if ($url !== '') {
                $lines[] = self::fold('URL:' . $url); // a URI value, not TEXT: no backslash escaping
            }
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", $lines) . "\r\n";
    }

    /** RFC 5545 3.3.11 TEXT: backslash, semicolon, comma and line breaks. */
    private static function escape(string $s): string
    {
        $s = str_replace('\\', '\\\\', $s);
        $s = str_replace([';', ','], ['\\;', '\\,'], $s);
        return str_replace(["\r\n", "\r", "\n"], '\\n', $s);
    }

    /** RFC 5545 3.1: lines of at most 75 octets, continued with CRLF and a space; never splits a UTF-8 character. */
    private static function fold(string $line): string
    {
        $out = '';
        $limit = 75;
        while (strlen($line) > $limit) {
            $cut = $limit;
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--;
            }
            $out .= substr($line, 0, $cut) . "\r\n ";
            $line = substr($line, $cut);
            $limit = 74; // the continuation's leading space counts
        }
        return $out . $line;
    }

    /** Floating local time, 'YYYYMMDDTHHMMSS'; null for an empty or zero date. */
    private static function local(string $s): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', $s, $m) !== 1 || $m[1] === '0000') {
            return null;
        }
        return $m[1] . $m[2] . $m[3] . 'T' . $m[4] . $m[5] . $m[6];
    }
}
