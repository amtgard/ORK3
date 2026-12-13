<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\EventDraftRule;
use Ork\Api\Policy\PolicySupport;

/**
 * Shared body of park / kingdom / event / unit / org: AuthorizationGate::check on
 * the named scope. The row must exist (404); HasAuthority walks park to kingdom,
 * principality to parent kingdom and event to its owner.
 *
 * Draft rule (W-00.2, P3-04, P2-28): for the Event type only (`event`, and `org` with type event), a refusal for a
 * DRAFT event the actor may not see is 404, the answer for a missing row, so no refused caller learns that the draft
 * exists. Exactly EventCapPolicy's rule (EventDraftRule); whoever may see the draft keeps the plain 403.
 */
abstract class ScopeAuthorityPolicy extends ActorPolicy
{
    /** @return array{0:string,1:string}|null gate type and ApiFacts method; null when the scope type is not usable */
    abstract protected function target(array $args): ?array;

    final protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $target = $this->target($args);
        $role = PolicySupport::role($args);
        if ($target === null || $role === '') {
            return Decision::deny();
        }
        [$type, $factMethod] = $target;
        $id = PolicySupport::id($args, 'id');
        if ($type === 'ork') {
            return self::allowIf(PolicySupport::isAdmin($actor));
        }
        $scope = $id > 0 ? PolicySupport::facts()->$factMethod($id) : null;
        if ($scope === null) {
            return Decision::notFound();
        }
        if (PolicySupport::gate($actor, $type, $id, $role)) {
            return Decision::allow();
        }
        if ($type === 'Event' && !EventDraftRule::isPublished($scope['status'] ?? null) && !EventDraftRule::draftVisibleTo($actor, $id, $scope)) {
            return Decision::notFound();
        }
        return Decision::deny();
    }
}
