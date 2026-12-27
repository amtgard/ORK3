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
        $out = [
            'type' => 'https://ork.amtgard.com/api/v2/problems/' . $this->errorCode,
            'title' => ErrorCodes::TITLES[$this->errorCode] ?? ErrorCodes::TITLES[ErrorCodes::INTERNAL_ERROR],
            'status' => $this->status,
            'code' => $this->errorCode,
        ];
        if ($this->detail !== null && $this->detail !== '') {
            $out['detail'] = $this->detail;
        }
        if ($this->errors !== []) {
            $out['errors'] = $this->errors;
        }
        $out['request_id'] = $requestId;
        return $out;
    }

    /** A 422 naming one input: `$field` is the full name, `body.<name>`, `query.<name>` or `body`. */
    public static function field(string $field, string $code, string $message): self
    {
        return new self(422, ErrorCodes::VALIDATION_FAILED, 'Validation failed', null, [['field' => $field, 'code' => $code, 'message' => $message]]);
    }

    /** The API's one answer to a lock that was not granted in time. */
    public static function busy(string $detail, int $retryAfter): self
    {
        return new self(503, ErrorCodes::BUSY, 'Busy', $detail, [], ['Retry-After' => (string) $retryAfter]);
    }
}
