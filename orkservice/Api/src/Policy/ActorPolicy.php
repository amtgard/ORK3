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
 * When any argument came from a fact reference (the engine lists those in `_facts`), the
 * subject is a row the caller named only by its id, so a refusal answers 404, not 403: a
 * refused caller cannot tell someone else's row from a missing one or from a child under the
 * wrong parent (overview 6.1, F-30 G-05).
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
        $decision = $this->authorize($principal->actorId, $args, $request);
        if ($decision->outcome === 'deny' && ($args['_facts'] ?? []) !== []) {
            return Decision::notFound();
        }
        return $decision;
    }

    abstract protected function authorize(int $actor, array $args, Request $request): Decision;

    protected static function allowIf(bool $ok): Decision
    {
        return $ok ? Decision::allow() : Decision::deny();
    }
}
