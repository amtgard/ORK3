<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

final class DomainResult
{
    private const GENERIC = 'The request could not be processed.';
    private const MAX_DETAIL = 200;

    private static string $requestId = '';

    private function __construct(
        private readonly int $status,
        private readonly string $error,
        private readonly mixed $detail,
        private readonly mixed $payload
    ) {
    }

    /** Request id that sanitiser log lines carry; set by the kernel per request. */
    public static function setRequestId(string $requestId): void
    {
        self::$requestId = $requestId;
    }

    /** ['Status' => ['Status' => int, 'Error', 'Detail'], ...payload] */
    public static function nested(mixed $r): self
    {
        if (!is_array($r) || !isset($r['Status']) || !is_array($r['Status']) || !isset($r['Status']['Status'])) {
            return new self(1, '', null, null);
        }
        $s = $r['Status'];
        unset($r['Status']);

        return new self(self::statusOf($s['Status']), (string) ($s['Error'] ?? ''), $s['Detail'] ?? null, $r);
    }

    /** ['Status' => int, 'Error', 'Detail', ...] (e.g. AddAward) */
    public static function flat(mixed $r): self
    {
        if (!is_array($r) || !isset($r['Status']) || is_array($r['Status'])) {
            return new self(1, '', null, null);
        }
        $status = self::statusOf($r['Status']);
        $error = (string) ($r['Error'] ?? '');
        $detail = $r['Detail'] ?? null;
        unset($r['Status'], $r['Error'], $r['Detail']);

        return new self($status, $error, $detail, $r);
    }

    /** An int, or a string of digits (optionally signed), is a status. Anything else is an internal error (1), never success. */
    private static function statusOf(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && preg_match('/^-?\d+$/', $v) === 1) {
            return (int) $v;
        }

        return 1;
    }

    /** payload or null/false */
    public static function raw(mixed $r): self
    {
        if ($r === null || $r === false) {
            return new self(-1, '', null, null);
        }

        return new self(0, '', null, $r);
    }

    public function isOk(): bool
    {
        return $this->status === 0;
    }

    public function payload(): mixed
    {
        return $this->payload;
    }

    /** Success() detail (new ids). */
    public function detail(): mixed
    {
        return $this->detail;
    }

    /** Maps status to Problem (plan 3.8). */
    public function orThrow(): self
    {
        if ($this->status === 0) {
            return $this;
        }
        switch ($this->status) {
            case -1:
                throw new Problem(404, ErrorCodes::NOT_FOUND, 'Not found');
            case 2:
                throw new Problem(401, ErrorCodes::INVALID_TOKEN, 'Invalid token');
            case 3:
                throw new Problem(409, ErrorCodes::CONFLICT, 'Conflict', $this->safeDetail());
            case 4:
                throw new Problem(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', $this->safeDetail());
            case 5:
                throw new Problem(403, ErrorCodes::FORBIDDEN, 'Forbidden');
            case 6:
                throw new Problem(410, ErrorCodes::GONE, 'Gone');
            default:
                $this->safeDetail(); // logs any unsafe legacy text
                throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'Internal error');
        }
    }

    private function safeDetail(): string
    {
        $text = is_string($this->detail) && trim($this->detail) !== '' ? $this->detail : $this->error;

        return self::sanitise($text);
    }

    /** Drops legacy text that may carry SQL, markup or dumps; otherwise truncates. */
    public static function sanitise(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return self::GENERIC;
        }
        $unsafe = preg_match('/[\r\n<]/', $text) === 1
            || preg_match('/\bork_[a-z_]+/', $text) === 1
            || preg_match('/\b(?:sel(?=ect\s)|ins(?=ert\s)|upd(?=ate\s)|fro(?=m\s)|whe(?=re\s))/i', $text) === 1
            || str_contains($text, 'Array (')
            || stripos($text, 'SQLSTATE[') !== false
            || stripos($text, 'Duplicate entry') !== false
            || preg_match('/\b[0-9a-f]{32}\b/i', $text) === 1;
        if ($unsafe) {
            error_log('ORK API domain detail dropped (request ' . (self::$requestId !== '' ? self::$requestId : '-') . '): ' . substr($text, 0, 500));

            return self::GENERIC;
        }

        return mb_strlen($text) > self::MAX_DETAIL ? mb_substr($text, 0, self::MAX_DETAIL) : $text;
    }
}
