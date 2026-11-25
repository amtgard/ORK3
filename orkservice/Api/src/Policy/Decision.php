<?php

declare(strict_types=1);

namespace Ork\Api\Policy;

final class Decision
{
    /** allow | deny | not_found | unauthenticated */
    public readonly string $outcome;
    /** '' for allow */
    public readonly string $errorCode;

    private function __construct(string $outcome, string $errorCode)
    {
        $this->outcome = $outcome;
        $this->errorCode = $errorCode;
    }

    public static function allow(): self
    {
        return new self('allow', '');
    }

    /** -> 403 */
    public static function deny(string $errorCode = 'forbidden'): self
    {
        return new self('deny', $errorCode);
    }

    /** -> 404 */
    public static function notFound(): self
    {
        return new self('not_found', 'not_found');
    }

    /** -> 401 */
    public static function unauthenticated(string $errorCode = 'actor_required'): self
    {
        return new self('unauthenticated', $errorCode);
    }

    public function isAllowed(): bool
    {
        return $this->outcome === 'allow';
    }
}
