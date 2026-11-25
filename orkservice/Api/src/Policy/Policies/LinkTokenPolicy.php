<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Request;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\Policy;

/**
 * Possession of the capability token in the path. The token's validity is the
 * handler's lookup (an unknown token is its 404); this policy only refuses a
 * missing or malformed one, so a probe never reaches a domain lookup.
 */
final class LinkTokenPolicy implements Policy
{
    public const NAME = 'link_token';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['token'], 'optional' => []];

    public function decide(Principal $principal, array $args, Request $request): Decision
    {
        $token = $args['token'] ?? null;
        if (!is_string($token) || preg_match('/^[A-Za-z0-9_-]{1,128}$/', $token) !== 1) {
            return Decision::notFound();
        }
        return Decision::allow();
    }
}
