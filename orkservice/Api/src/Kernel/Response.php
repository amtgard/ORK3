<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class Response
{
    /** Streaming emitter (set by stream()); the body stays null and Emitter calls this. */
    public mixed $emit = null;

    /**
     * Kernel-internal notes that never reach the wire (Emitter ignores them): the handler's Result
     * ('result', set by the Kernel terminal), and what Present learned ('person', 'privileged').
     * Read by Present and WriteAudit.
     *
     * @var array<string,mixed>
     */
    public array $internal = [];

    public function __construct(public int $status, public array $headers = [], public ?string $body = null)
    {
    }

    public static function json(mixed $payload, int $status = 200, array $headers = []): self
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $r = new self($status, [], $body);
        $r->headers = self::merge(['Content-Type' => 'application/json; charset=utf-8'], $headers);
        return $r;
    }

    public static function noContent(array $headers = []): self
    {
        return new self(204, $headers, null);
    }

    public static function stream(string $contentType, callable $emit, array $headers = []): self
    {
        $r = new self(200, self::merge(['Content-Type' => $contentType], $headers), null);
        $r->emit = $emit;
        return $r;
    }

    /** Returns a copy with the header set (replacing any same-named header, case-insensitively). */
    public function withHeader(string $name, string $value): self
    {
        $copy = clone $this;
        $copy->headers = self::merge($this->headers, [$name => $value]);
        return $copy;
    }

    /** @param array<string,string> $base @param array<string,string> $over */
    private static function merge(array $base, array $over): array
    {
        foreach ($over as $name => $value) {
            foreach (array_keys($base) as $existing) {
                if (strcasecmp((string) $existing, (string) $name) === 0) {
                    unset($base[$existing]);
                }
            }
            $base[$name] = $value;
        }
        return $base;
    }
}
