<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;

/**
 * Input helpers shared by the schedule write resources (W-11): the body's times and categories in the domain's form, the
 * order check, and the `If-Match` check of a schedule item (P3-16). Static, no SQL, no Context.
 */
final class EventScheduleInput
{
    /**
     * The validated body with the times in the domain's form and the categories checked against the reference list. A start or end
     * absent stays absent.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public static function prepared(array $body, string $path = 'body'): array
    {
        foreach (['start', 'end'] as $k) {
            if (isset($body[$k])) {
                $body[$k] = EventMapping::domainDateTime((string) $body[$k]);
            }
        }
        $known = \EventPlanning::ScheduleCategories();
        foreach (['category', 'secondary_category'] as $k) {
            if (isset($body[$k]) && !isset($known[(string) $body[$k]])) {
                throw self::invalid($path . '.' . $k, 'enum', 'Not a schedule category; see the schedule categories reference list.');
            }
        }

        return $body;
    }

    /** 422 naming `$field` when the end is before the start (both 'Y-m-d H:i:s', so a string comparison orders them). */
    public static function orderedTimes(string $start, string $end, string $field = 'body.end'): void
    {
        if ($end < $start) {
            throw self::invalid($field, 'minimum', '`end` must not be before `start`.');
        }
    }

    /**
     * The `If-Match` check of an item (P3-16): 428 when missing, 412 when it is not the item's current `etag`; returns the version the
     * domain takes as `Seen`. `*` matches any item and is passed as the version just read.
     *
     * @param array<string,mixed> $cur the stored item (ApiDataEventSchedule::item_row)
     */
    public static function seen(Request $request, array $cur): string
    {
        $modified = (string) $cur['modified'];
        WriteSupport::ifMatch($request, '"' . $modified . '"');

        return WriteSupport::parseQuotedTime((string) $request->header('if-match')) ?? $modified;
    }

    public static function stale(): Problem
    {
        return new Problem(412, ErrorCodes::STALE_RESOURCE, 'Stale resource', 'The resource changed since you read it; fetch it again and retry.');
    }

    public static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => $field, 'code' => $code, 'message' => $message],
        ]);
    }

    /**
     * The domain's BatchToken / RequestToken for this request (P3-15): derived from the key, the actor, the operation and the
     * `Idempotency-Key`, 64 hex characters, so two clients that pick the same key never collide in the domain's per-occurrence table.
     */
    public static function derivedToken(Request $request, \Ork\Api\Kernel\Context $ctx): string
    {
        $key = $ctx->principal->keyId() . ':' . $ctx->actorId() . ':' . (string) ($request->route['id'] ?? '') . ':' . (string) $request->header('idempotency-key');

        return substr(hash('sha256', $key), 0, 64);
    }
}
