<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Middleware\Preconditions;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;

/**
 * The shared write helpers (Phase 3 W-00, ruling P3-08). Every write task calls these; none keeps a private copy
 * (standard section 4). Static, no SQL, no Context: each takes the validated body or the Request and either returns
 * or throws the Problem the plan fixes for it.
 *
 *   exactlyOne($body, $keys)        one of several alternative fields: 422 `required` on the first key when none is
 *                                   sent, 422 `conflict` on the second sent key (in $keys order) when several are.
 *   bothOrNeither($body, $keys)     a pair that travels together (M-7: `grantor_type`/`grantor_id`, `scope_type`/
 *                                   `scope_id`): 422 `required` on the missing half; returns whether the pair was sent.
 *   requireConfirm($request)        mass-destructive routes (P3-17): the validated query must hold `confirm=true`
 *                                   (declare the shared `Confirm` parameter), else 422 `required` on `query.confirm`.
 *   ifMatch($request, $current)     `If-Match` against the row's current tag, strong comparison (P3-16): missing is 428,
 *                                   stale or weak is 412 `stale_resource`.
 *   parseRv($tag)                   court line versions `"rv-<n>"` -> n, else null.
 *   parseQuotedTime($tag)           schedule item versions `"Y-m-d H:i:s"` -> the domain's `Seen` string, else null.
 *   fieldTiers($body, $map, $holds) `x-ork-writable`: 403 `forbidden` naming the first field (in $map order) whose tier
 *                                   the caller does not hold.
 *
 * Absent and null: for exactlyOne and bothOrNeither a key whose value is null counts as not sent (a nullable
 * alternative left empty). For fieldTiers a null value IS sent: it clears the field, which is a change.
 */
final class WriteSupport
{
    /**
     * Exactly one of $keys must be sent (non-null) in $body; returns that key.
     *
     * @param array<string,mixed> $body the validated body
     * @param list<string> $keys at least two alternatives; the error names follow this order
     * @throws Problem 422
     */
    public static function exactlyOne(array $body, array $keys): string
    {
        if (count($keys) < 2) {
            throw new \LogicException('exactlyOne needs at least two keys');
        }
        $sent = self::sent($body, $keys);
        $list = self::names($keys);
        if ($sent === []) {
            throw self::invalid('body.' . $keys[0], 'required', 'Give exactly one of ' . $list . '.');
        }
        if (count($sent) > 1) {
            throw self::invalid('body.' . $sent[1], 'conflict', 'Give only one of ' . $list . '.');
        }
        return $sent[0];
    }

    /**
     * Either every key of the pair (or group) is sent (non-null) or none is. Returns true when all were sent.
     *
     * @param array<string,mixed> $body
     * @param list<string> $keys
     * @throws Problem 422 `required` on the first missing key
     */
    public static function bothOrNeither(array $body, array $keys): bool
    {
        if (count($keys) < 2) {
            throw new \LogicException('bothOrNeither needs at least two keys');
        }
        $sent = self::sent($body, $keys);
        if ($sent === []) {
            return false;
        }
        if (count($sent) === count($keys)) {
            return true;
        }
        $missing = array_values(array_diff($keys, $sent));
        throw self::invalid('body.' . $missing[0], 'required', 'Give ' . self::names($keys) . ' together, or none of them.');
    }

    /**
     * The validated query must carry `confirm=true` (the boolean, or the string `true` where a route declared it as
     * text). A raw query value the route never declared does not count.
     *
     * @throws Problem 422
     */
    public static function requireConfirm(Request $request): void
    {
        $v = $request->input['query']['confirm'] ?? null;
        if ($v === true || $v === 'true') {
            return;
        }
        throw self::invalid('query.confirm', 'required', 'This operation changes or removes many records; repeat it with ?confirm=true.');
    }

    /**
     * Compares the request's `If-Match` with the current tag of the row, strongly (RFC 9110 13.1.1): a `W/` tag never
     * matches; `*` matches any row that has a tag. $currentEtag may be quoted (`"rv-4"`) or bare (`rv-4`).
     *
     * @throws Problem 428 when the header is missing, 412 `stale_resource` when it does not match
     */
    public static function ifMatch(Request $request, string $currentEtag): void
    {
        $header = $request->header('if-match');
        if ($header === null || trim($header) === '') {
            throw new Problem(428, ErrorCodes::PRECONDITION_REQUIRED, 'If-Match required', 'This operation requires an If-Match header carrying the current ETag.');
        }
        $current = trim($currentEtag);
        if ($current !== '' && !str_starts_with($current, '"') && !str_starts_with($current, 'W/')) {
            $current = '"' . $current . '"';
        }
        if (!Preconditions::etagMatches($header, $current)) {
            throw new Problem(412, ErrorCodes::STALE_RESOURCE, 'Stale resource', 'The resource changed since you read it; fetch it again and retry.');
        }
    }

    /** `"rv-<n>"` (quotes optional, surrounding spaces ignored) -> n; anything else, a weak tag or a list -> null. */
    public static function parseRv(string $tag): ?int
    {
        $t = self::unquote($tag);
        if ($t === null || preg_match('/^rv-(0|[1-9][0-9]{0,9})$/D', $t, $m) !== 1) {
            return null;
        }
        return (int) $m[1];
    }

    /**
     * A schedule item's tag, `"Y-m-d H:i:s"` (quotes optional; the `T` form is accepted), as the domain's `Seen` string
     * `Y-m-d H:i:s`; null for anything that is not a real date and time.
     */
    public static function parseQuotedTime(string $tag): ?string
    {
        $t = self::unquote($tag);
        if ($t === null || preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/D', $t) !== 1) {
            return null;
        }
        $dt = Values::dateTime($t);
        return $dt === null ? null : str_replace('T', ' ', $dt);
    }

    /**
     * `x-ork-writable`: every key of $body must be in $tierMap. A tier of null means the route's policy is enough; any
     * other tier is checked with $holds(tier), once per tier, and only a strict `true` holds it. The first field in
     * $tierMap order that is sent (a null value counts) and not held is refused with 403 naming it, never ignored.
     *
     * @param array<string,mixed> $body the validated body
     * @param array<string,?string> $tierMap field => tier (`self`, `officer`, `admin`, `kingdom`, ...) or null
     * @param callable(string):bool $holds
     * @throws Problem 403
     */
    public static function fieldTiers(array $body, array $tierMap, callable $holds): void
    {
        $untiered = array_diff(array_keys($body), array_keys($tierMap));
        if ($untiered !== []) {
            throw new \LogicException('fieldTiers: no tier for body key(s) ' . implode(', ', $untiered));
        }
        $held = [];
        foreach ($tierMap as $field => $tier) {
            if ($tier === null || !array_key_exists($field, $body)) {
                continue;
            }
            $held[$tier] ??= $holds($tier) === true;
            if (!$held[$tier]) {
                $msg = 'You may not change `' . $field . '`.';
                throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden', $msg, [
                    ['field' => 'body.' . $field, 'code' => 'forbidden', 'message' => $msg],
                ]);
            }
        }
    }

    /** @return list<string> the keys of $keys sent with a non-null value, in $keys order */
    private static function sent(array $body, array $keys): array
    {
        return array_values(array_filter($keys, static fn (string $k): bool => array_key_exists($k, $body) && $body[$k] !== null));
    }

    /** @param list<string> $keys */
    private static function names(array $keys): string
    {
        return implode(', ', array_map(static fn (string $k): string => '`' . $k . '`', $keys));
    }

    /** One strong tag, quotes optional: the inner text, or null for a weak tag, a list or unbalanced quotes. */
    private static function unquote(string $tag): ?string
    {
        $t = trim($tag, ' ');
        if (str_starts_with($t, '"') || str_ends_with($t, '"')) {
            if (strlen($t) < 2 || !str_starts_with($t, '"') || !str_ends_with($t, '"')) {
                return null;
            }
            $t = substr($t, 1, -1);
        }
        return str_contains($t, '"') ? null : $t;
    }

    private static function invalid(string $field, string $code, string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => $field, 'code' => $code, 'message' => $message],
        ]);
    }
}
