<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/**
 * Thrown from a report's compute closure to say "answer with this value, but do not store it": `Context::cached()` stores
 * only what its closure returns, so an exception leaves the cache untouched. Used when a legacy method's empty answer is
 * ambiguous (no rows and a failed query look the same), so one database blip is never served for the cache lifetime.
 */
final class NotCacheable extends \RuntimeException
{
    /** @param array<mixed> $value */
    public function __construct(public readonly array $value)
    {
        parent::__construct('not cacheable');
    }
}
