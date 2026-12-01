<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Middleware;

use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Middleware as MiddlewareContract;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Kernel\Validation\SchemaValidator;

/**
 * Validates the matched route's path params, query and body against the compiled
 * nodes (plan 3.13) and writes the results to $request->input['query'] and
 * $request->input['body']. All failures are reported in one 422 validation_failed.
 */
final class InputValidation implements MiddlewareContract
{
    private SchemaValidator $validator;

    public function __construct(?SchemaValidator $validator = null)
    {
        $this->validator = $validator ?? new SchemaValidator();
    }

    public function handle(Request $request, callable $next): Response
    {
        $route = $request->route;
        if ($route === null) {
            return $next($request);
        }
        $errors = [];

        $paramsNode = $route['params'] ?? null;
        if (is_array($paramsNode)) {
            array_push($errors, ...$this->validator->validateParams($request->params, $paramsNode));
        }

        $query = [];
        $queryNode = $route['query'] ?? null;
        if (is_array($queryNode)) {
            [$query, $qErrors] = $this->validator->validateQuery($request->query, $queryNode);
            array_push($errors, ...$qErrors);
        }

        $body = [];
        $bodyNode = $route['body'] ?? null;
        if (is_array($bodyNode)) {
            [$body, $bErrors] = $this->validator->validateBody($request->body, $bodyNode);
            array_push($errors, ...$bErrors);
        }

        if ($errors !== []) {
            throw new Problem(
                422,
                ErrorCodes::VALIDATION_FAILED,
                'Validation failed',
                count($errors) === 1 ? '1 field failed validation.' : count($errors) . ' fields failed validation.',
                $errors
            );
        }

        $request->input = ['query' => $query, 'body' => $body];
        return $next($request);
    }
}
