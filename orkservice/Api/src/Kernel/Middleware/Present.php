<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Auth\PrincipalFactory;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Env;
use Ork\Api\Kernel\Middleware;
use Ork\Api\Kernel\Presenter;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\Kernel\Tier;

/**
 * 3.10 layer 19: turns the handler's Result into a Response through the Presenter, per item for a
 * collection. The viewer's tier set comes from Context::tierFor(subject) (one authority check per distinct
 * home park per request); rule facts for the named player rules come from ApiFacts::player_scope of a
 * `player` subject. Records on the response whether it is person-level and whether a presented tier set held
 * officer or admin (WriteAudit reads it).
 */
final class Present implements Middleware
{
    /**
     * Wave-2A routes that emitted undeclared meta before A-1 existed. Each is removed when its task declares the keys
     * with `x-ork-list-meta` (B-3 for the calendar lists, the RSVP task for the dietary summary); nothing is added.
     */
    private const UNDECLARED_META_DEBT = ['listCalendar', 'listKingdomCalendar', 'listParkCalendar', 'listEventOccurrenceDietarySummary'];

    public function __construct(private readonly Presenter $presenter)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        $response = $next($request);
        $result = $response->internal['result'] ?? null;
        if (!$result instanceof Result) {
            return $response; // the handler answered with a Response of its own
        }
        $ctx = new Context($request, $request->principal ?? PrincipalFactory::anonymous());
        $out = $this->build($request, $ctx, $result);
        $carried = $response->internal;
        unset($carried['result']);
        $out->internal = $out->internal + $carried;
        return $out;
    }

    private function build(Request $request, Context $ctx, Result $result): Response
    {
        $note = ['person' => false, 'privileged' => false];
        $headers = ($result->etag !== null ? ['ETag' => $result->etag] : []) + $result->headers;

        switch ($result->kind) {
            case 'noContent':
                return Response::noContent($headers);
            case 'stream':
                if ($result->filename !== '') {
                    $headers['Content-Disposition'] = 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $result->filename) . '"';
                }
                return Response::stream((string) $result->contentType, $result->emit, $headers);
            case 'collection':
                $this->assertMetaDeclared($request, $result);
                $items = [];
                foreach ($result->data ?? [] as $item) {
                    $items[] = $this->item($ctx, (array) $item, (string) $result->schema, $this->subjectOfItem($result, $item), $note);
                }
                $self = $this->selfLink($request, null);
                $body = [
                    'data' => $items,
                    'meta' => ['next_cursor' => $result->nextCursor] + $result->meta,
                    'links' => ['self' => $self, 'next' => $result->nextCursor === null ? null : $this->selfLink($request, $result->nextCursor)],
                ];
                $response = Response::json($body, 200, $headers);
                break;
            case 'created':
                $data = $this->item($ctx, (array) $result->data, (string) $result->schema, $result->subject ?? Subject::none(), $note);
                $headers['Location'] = (string) $result->location;
                $response = Response::json(['data' => $data, 'links' => ['self' => (string) $result->location]], 201, $headers);
                break;
            default: // ok
                $data = $this->item($ctx, (array) $result->data, (string) $result->schema, $result->subject ?? Subject::none(), $note);
                $response = Response::json(['data' => $data, 'links' => ['self' => $this->selfLink($request, null)]], 200, $headers);
        }
        $response->internal = $note;
        return $response;
    }

    /**
     * A-1: a list's `meta` carries `next_cursor` and `count` plus the keys the operation declares with
     * `x-ork-list-meta` (compiled to `response.meta`); any other key would be published nowhere. A contract bug,
     * so DEV and TEST throw and production only logs, as the Presenter does.
     */
    private function assertMetaDeclared(Request $request, Result $result): void
    {
        if (in_array($request->route['id'] ?? '', self::UNDECLARED_META_DEBT, true)) {
            return;
        }
        $declared = (array) ($request->route['response']['meta'] ?? []);
        $undeclared = array_diff(array_map('strval', array_keys($result->meta)), Result::BASE_LIST_META, $declared);
        if ($undeclared === []) {
            return;
        }
        $message = 'list meta key(s) ' . implode(', ', $undeclared) . ' of ' . ($request->route['id'] ?? '?') . ' are not declared with x-ork-list-meta';
        if (Env::isDevOrTest()) {
            throw new \LogicException('List meta contract bug: ' . $message);
        }
        error_log('List meta contract bug: ' . $message);
    }

    private function subjectOfItem(Result $result, mixed $item): Subject
    {
        if (!is_callable($result->subjectOf)) {
            return Subject::none();
        }
        $s = ($result->subjectOf)($item);
        return $s instanceof Subject ? $s : Subject::none();
    }

    private function item(Context $ctx, array $data, string $schema, Subject $subject, array &$note): array
    {
        $tiers = $ctx->tierFor($subject);
        $facts = [];
        if ($subject->kind === 'player') {
            $note['person'] = true;
            $facts = $ctx->playerScope($subject->id) ?? [];
            if (array_intersect([Tier::OFFICER, Tier::ADMIN], $tiers) !== []) {
                $note['privileged'] = true;
            }
        }
        return $this->presenter->present($data, $schema, $tiers, $facts);
    }

    /** Path of this response from the server root; the dev-only _path fallback is never part of it. */
    private function selfLink(Request $request, ?string $cursor): string
    {
        $query = $request->query;
        unset($query['_path']);
        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }
        $clean = [];
        foreach ($query as $k => $v) {
            if (is_scalar($v)) {
                $clean[(string) $k] = $v;
            }
        }
        $qs = $clean === [] ? '' : '?' . http_build_query($clean, '', '&', PHP_QUERY_RFC3986);
        // A capability token in the path is never echoed: `links.self` shows the route's own placeholder instead.
        $path = $request->path;
        $token = $request->params['link_token'] ?? null;
        if (is_string($token) && $token !== '') {
            $path = str_replace([$token, rawurlencode($token)], '{link_token}', $path);
        }
        return '/api' . $path . $qs;
    }
}
