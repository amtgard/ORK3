<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

/** Writes a Response to the SAPI. The only place in the kernel that touches header() and echo. */
final class Emitter
{
    public function emit(Response $response): void
    {
        if (!headers_sent()) {
            http_response_code($response->status);
            foreach ($response->headers as $name => $value) {
                header($name . ': ' . $value, true);
            }
        }
        if ($response->emit !== null) {
            ($response->emit)();
            return;
        }
        if ($response->body !== null && $response->status !== 204 && $response->status !== 304) {
            echo $response->body;
        }
    }
}
