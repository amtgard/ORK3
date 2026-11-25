<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/**
 * Create authority on the item's park (else kingdom). `item` names an existing row;
 * without it (a create) `park` or `kingdom` name the scope. The item's own scope is
 * used, never a request value, when both are present.
 */
final class CalendarItemManagePolicy extends ActorPolicy
{
    public const NAME = 'calendar_item.manage';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => [], 'optional' => ['item', 'kingdom', 'park']];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $facts = PolicySupport::facts();
        $item = PolicySupport::id($args, 'item');
        if ($item > 0) {
            $row = $facts->calendar_item_scope($item);
            if ($row === null) {
                return Decision::notFound();
            }
            $park = $row['park_id'];
            $kingdom = $row['kingdom_id'];
        } else {
            $park = PolicySupport::id($args, 'park');
            $kingdom = PolicySupport::id($args, 'kingdom');
            if (($park > 0 && $facts->park_scope($park) === null) || ($park <= 0 && ($kingdom <= 0 || $facts->kingdom_scope($kingdom) === null))) {
                return Decision::notFound();
            }
        }
        // CalendarItem::canManage: a park item is judged on its park, otherwise on its kingdom.
        return $park > 0
            ? self::allowIf(PolicySupport::gate($actor, 'Park', $park, 'create'))
            : self::allowIf($kingdom > 0 && PolicySupport::gate($actor, 'Kingdom', $kingdom, 'create'));
    }
}
