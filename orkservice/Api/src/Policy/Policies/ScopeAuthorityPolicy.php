<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/**
 * Shared body of park / kingdom / event / unit / org: AuthorizationGate::check on
 * the named scope. The row must exist (404); HasAuthority walks park to kingdom,
 * principality to parent kingdom and event to its owner.
 */
abstract class ScopeAuthorityPolicy extends ActorPolicy
{
    /** @return array{0:string,1:string} gate type and ApiFacts method */
    abstract protected function target(array $args): array;

    final protected function authorize(int $actor, array $args, Request $request): Decision
    {
        [$type, $factMethod] = $this->target($args);
        $id = PolicySupport::id($args, 'id');
        $role = PolicySupport::role($args);
        if ($type === 'ork') {
            return self::allowIf(PolicySupport::isAdmin($actor));
        }
        if ($id <= 0 || PolicySupport::facts()->$factMethod($id) === null) {
            return Decision::notFound();
        }
        return self::allowIf(PolicySupport::gate($actor, $type, $id, $role));
    }
}
