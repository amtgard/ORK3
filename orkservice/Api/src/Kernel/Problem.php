<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class Problem extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $title,
        public readonly ?string $detail = null,
        public readonly array $errors = [],
        public readonly array $headers = []
    ) {
        parent::__construct($title);
    }

    /** title = ErrorCodes::TITLES[$errorCode] (fixed per code, spec section 7) */
    public function toArray(string $requestId): array
    {
        throw new \LogicException('not implemented');
    }
}
