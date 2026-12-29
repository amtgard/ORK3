<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Request;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\Policy;
use Ork\Api\Policy\PolicySupport;

/**
 * CalendarItem::CanSee for `item`. A hidden item is 404, never 403. No actor (or a restricted
 * one) sees only items that are neither officer-only nor locals-only.
 */
final class CalendarItemViewPolicy implements Policy
{
    public const NAME = 'calendar_item.view';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['item'], 'optional' => []];

    public function decide(Principal $principal, array $args, Request $request): Decision
    {
        $id = PolicySupport::id($args, 'item');
        $item = $id > 0 ? PolicySupport::facts()->calendar_item_scope($id) : null;
        if ($item === null) {
            return Decision::notFound();
        }
        $actor = $principal->actorId;
        if ($actor <= 0 || PolicySupport::restricted($actor) !== false) {
            return ($item['officer_only'] || $item['locals_only']) ? Decision::notFound() : Decision::allow();
        }
        $visible = \CalendarItem::CanSee($actor, $item['kingdom_id'], $item['park_id'], $item['officer_only'], $item['locals_only']);
        return $visible ? Decision::allow() : Decision::notFound();
    }
}
