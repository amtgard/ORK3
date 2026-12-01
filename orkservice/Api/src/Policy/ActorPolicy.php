<?php

declare(strict_types=1);

namespace Ork\Api\Policy;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Request;

/**
 * Base of every policy that needs an actor. A missing actor is 401; a restricted
 * actor (penalty box, effective suspension, Legend, plan 3.5 account_state) holds no
 * authority beyond public and is refused with account_restricted.
 *
 * PolicyEngine turns a refusal into 404 when a parentless fact was read (plan 3.6), so a
 * policy never needs to know where its arguments came from.
 */
abstract class ActorPolicy implements Policy
{
    final public function decide(Principal $principal, array $args, Request $request): Decision
    {
        if (!$principal->hasActor()) {
            return Decision::unauthenticated();
        }
        $restricted = PolicySupport::restricted($principal->actorId);
        if ($restricted === null) {
            return Decision::unauthenticated();
        }
        if ($restricted) {
            return Decision::deny('account_restricted');
        }
        return $this->authorize($principal->actorId, $args, $request);
    }

    abstract protected function authorize(int $actor, array $args, Request $request): Decision;

    protected static function allowIf(bool $ok): Decision
    {
        return $ok ? Decision::allow() : Decision::deny();
    }
}
