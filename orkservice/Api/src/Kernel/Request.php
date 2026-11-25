<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class Request
{
    /** @var array path params, cast and range-checked by the Router (F-04); never coerced again */
    public array $params = [];
    /** @var array validated input (F-05); policy refs query.<name> / body.<name> read these halves */
    public array $input = ['query' => [], 'body' => []];
    /** @var array|null matched entry of routes.v2.php 'ops' */
    public ?array $route = null;
    /** Set by KeyAuth/BearerAuth (F-17); read by Cors, RateLimit, ScopeCheck, PolicyCheck, Context. */
    public ?\Ork\Api\Auth\Principal $principal = null;
    /** Parsed, unvalidated JSON body (BodyLimits, F-10); InputValidation validates it into $input['body']. */
    public mixed $body = null;
    /** Credential-like query names fromGlobals found; CredentialsInQuery throws the 400. */
    public array $queryCredentials = [];

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $headers,
        public readonly string $rawBody,
        public readonly array $files,
        public readonly string $clientIp,
        public readonly string $requestId
    ) {
    }

    public static function fromGlobals(): self
    {
        throw new \LogicException('not implemented');
    }

    public function header(string $name): ?string
    {
        throw new \LogicException('not implemented');
    }
}
