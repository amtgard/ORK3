<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class Response
{
    public function __construct(public int $status, public array $headers = [], public ?string $body = null)
    {
    }

    public static function json(mixed $payload, int $status = 200, array $headers = []): self
    {
        throw new \LogicException('not implemented');
    }

    public static function noContent(array $headers = []): self
    {
        throw new \LogicException('not implemented');
    }

    public static function stream(string $contentType, callable $emit, array $headers = []): self
    {
        throw new \LogicException('not implemented');
    }

    public function withHeader(string $name, string $value): self
    {
        throw new \LogicException('not implemented');
    }
}
