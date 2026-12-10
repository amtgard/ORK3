<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/**
 * Account flows (catalog section 2; task W-23): username availability.
 *
 * Enumeration. Whether a username is taken says that an account exists, and usernames are never shown to anyone but the
 * player and their officers, so the probe is rationed before anything is looked up: `Limiter::usernameAvailabilityGate`
 * (5 an hour per IP and 30 an hour per actor; it fails closed, 503, when the limiter store is down) runs first, for every
 * request that reached the handler, valid or not. The route needs a signed-in player (the website's own check needs a
 * login too). The answer is the domain's (`Player::CheckUsernameAvailable`, the same lookup CreatePlayer and SelfRegister
 * use to decide on a suffix), with the caller as the excluded player (P3-10), so your own name reads as available.
 */
final class AccountFlowsResource
{
    /** Longest username, in characters: the width of ork_mundane.username. */
    private const MAX_USERNAME = 200;

    #[OA\Get(
        path: '/v2/usernames/{username}/availability',
        operationId: 'getUsernameAvailability',
        summary: 'Check whether a username is free',
        description: 'Says whether a username can still be taken, so a signed-in player\'s username change can warn before it is sent (a change '
            . 'to a taken name is refused with 409). A newcomer signing up has no session, so cannot call it: self-registration gives a taken '
            . 'name a short suffix instead. Names that differ only in letter case or trailing spaces '
            . 'are the same name; your own current username reads as available. The name is 4 to 200 characters with visible characters. '
            . 'Rationed because it reveals whether an account exists: 5 checks an hour per IP address and 30 an hour per player (429 after '
            . 'that), and 503 when the limit cannot be checked. The address limit counts every device behind one public address together '
            . '(shared Wi-Fi, a carrier gateway). Needs a signed-in player.',
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/Username')],
        responses: [
            new OA\Response(response: 200, description: 'Whether the name is free.', content: new OA\JsonContent(ref: '#/components/schemas/UsernameAvailabilityEnvelope')),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
            new OA\Response(response: 503, ref: '#/components/responses/Problem503'),
        ],
        x: ['ork-scope' => 'account', 'ork-policy' => ['name' => 'authenticated'], 'ork-cost' => 1, 'ork-replaces' => ['Player/CheckUsernameAvailable']]
    )]
    public function usernameAvailability(Request $request, Context $ctx): Result
    {
        // First, before the name is even read: every probe that reaches the handler spends the allowance (fails closed).
        $ctx->limiter()->usernameAvailabilityGate($request->clientIp, $ctx->actorId());

        $name = trim(rawurldecode((string) $request->params['username']));
        if (!mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $name) === 1
            || strlen($name) < 4 || mb_strlen($name, 'UTF-8') > self::MAX_USERNAME) {
            throw self::invalid('A username has 4 to ' . self::MAX_USERNAME . ' characters and no control characters.');
        }
        // The login's own notion of "the same name" (collation weight); '' is a name of invisible characters only.
        $weight = $ctx->domain(\ApiDataAccount::class)->username_weight($name);
        if ($weight === null) {
            throw new Problem(503, ErrorCodes::UNAVAILABLE, 'username check unavailable', 'The service is temporarily unavailable.', [], ['Retry-After' => '5']);
        }
        if ($weight === '') {
            throw self::invalid('The username needs visible characters.');
        }

        // Player::CheckUsernameAvailable answers a bare bool (true: free, or the caller's own name).
        $available = $ctx->domain(\Player::class)->CheckUsernameAvailable($name, $ctx->actorId()) === true;

        return Result::ok(['available' => $available], 'UsernameAvailability');
    }

    private static function invalid(string $message): Problem
    {
        return new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [
            ['field' => 'path.username', 'code' => 'invalid', 'message' => $message],
        ]);
    }
}
