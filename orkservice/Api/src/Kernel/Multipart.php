<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

/**
 * Strict, bounded RFC 7578 `multipart/form-data` parser (W-00.1, P3-02).
 *
 * PHP 8.1 fills `$_FILES`/`$_POST` only for POST; a PUT or PATCH upload arrives unparsed in `Request::rawBody`.
 * This parses that body and nothing else. It is deliberately stricter than RFC 2046 so that every reader of the
 * body (this parser, PHP, a proxy) agrees on where each part starts and ends:
 *
 * - the boundary comes from the `Content-Type` parameter only (1 to 70 RFC 2046 `bchars`, not ending in a space);
 * - the body starts with the first delimiter (no preamble) and ends with the close delimiter, optionally followed
 *   by one CRLF (no epilogue); no transport padding after a delimiter;
 * - a delimiter that is followed by anything other than CRLF or `--` is malformed (no boundary-prefix games);
 * - at most MAX_PARTS parts, MAX_HEADERS_PER_PART header lines per part, each at most MAX_HEADER_LINE bytes,
 *   terminated by CRLF; bare CR, bare LF, NUL, control characters and folded lines are refused;
 * - every part has exactly one `Content-Disposition: form-data` with a `name` matching NAME_PATTERN; duplicate
 *   parameters and duplicate part names are refused. A part is a file part (`is_file`) when it carries `filename`
 *   or `filename*` (.NET's MultipartFormDataContent sends both); the `filename*` value is never decoded or used;
 * - a part whose `Content-Type` is `multipart/*` (nested multipart) or whose `Content-Transfer-Encoding` is not
 *   7bit, 8bit or binary is 415.
 *
 * Malformed input is 400 `bad_request`; client text (names, filenames) is never echoed into a Problem. The body is
 * already capped by `BodyCap`/`BodyLimits` before this runs, so the parser copies each part's content once and
 * never more than the body itself. The client's filename and part `Content-Type` are returned for completeness;
 * callers must never trust either (UploadReader sniffs the bytes).
 */
final class Multipart
{
    public const MAX_PARTS = 8;
    public const MAX_HEADER_LINE = 1024;
    public const MAX_HEADERS_PER_PART = 8;
    /** Part names: plain identifiers only, so a name can be named safely in a validation error. */
    public const NAME_PATTERN = '/^[A-Za-z0-9_.\-]{1,64}$/';

    private const TOKEN = '[!#$%&\'*+.^_`|~0-9A-Za-z\-]+';

    /** True when the request's media type is multipart/form-data (parameters ignored). */
    public static function isFormData(string $contentType): bool
    {
        return strtolower(trim(explode(';', $contentType, 2)[0])) === 'multipart/form-data';
    }

    /**
     * @return string the boundary declared by a `multipart/form-data` Content-Type
     * @throws Problem 415 when the type is not multipart/form-data, 400 when the boundary is missing or invalid
     */
    public static function boundary(string $contentType): string
    {
        if (!self::isFormData($contentType)) {
            throw new Problem(415, ErrorCodes::UNSUPPORTED_MEDIA_TYPE, 'Unsupported media type', 'This operation expects multipart/form-data.');
        }
        $semi = strpos($contentType, ';');
        $params = self::params($semi === false ? '' : substr($contentType, $semi));
        $boundary = $params['boundary'] ?? null;
        if (
            !is_string($boundary)
            || preg_match('/^[0-9A-Za-z\'()+_,\-.\/:=? ]{1,70}$/D', $boundary) !== 1
            || str_ends_with($boundary, ' ')
        ) {
            throw self::bad('The multipart boundary is missing or invalid.');
        }
        return $boundary;
    }

    /**
     * Parses a whole multipart/form-data body.
     *
     * @return list<array{name: string, is_file: bool, filename: ?string, type: ?string, body: string}> in body order;
     *         `filename` is the plain `filename` parameter (null when absent, even if `filename*` was sent)
     * @throws Problem 400 for any malformed or over-limit body, 415 for nested multipart or an encoded part
     */
    public static function parse(string $contentType, string $body, int $maxParts = self::MAX_PARTS): array
    {
        $delimiter = '--' . self::boundary($contentType);
        $dLen = strlen($delimiter);
        if (strncmp($body, $delimiter, $dLen) !== 0) {
            throw self::bad('The multipart body must begin with its boundary.');
        }
        $pos = $dLen;
        $separator = "\r\n" . $delimiter;
        $parts = [];
        $names = [];
        while (true) {
            $after = substr($body, $pos, 2);
            if ($after === '--') {
                $rest = strlen($body) - ($pos + 2);
                if ($rest !== 0 && !($rest === 2 && substr($body, $pos + 2) === "\r\n")) {
                    throw self::bad('Data follows the closing multipart boundary.');
                }
                return $parts;
            }
            if ($after !== "\r\n") {
                throw self::bad('A multipart boundary must be followed by CRLF or "--".');
            }
            $start = $pos + 2;
            if (count($parts) >= $maxParts) {
                throw self::bad('The multipart body has more than ' . $maxParts . ' parts.');
            }
            $end = strpos($body, $separator, $start);
            if ($end === false) {
                throw self::bad('The multipart body is not terminated by its closing boundary.');
            }
            $part = self::part($body, $start, $end);
            if (isset($names[$part['name']])) {
                throw self::bad('A part name is repeated.');
            }
            $names[$part['name']] = true;
            $parts[] = $part;
            $pos = $end + strlen($separator);
        }
    }

    /** @return array{name: string, is_file: bool, filename: ?string, type: ?string, body: string} */
    private static function part(string $body, int $start, int $end): array
    {
        // The header block is bounded: never search further than the most headers a part may carry.
        $limit = min($end - $start, self::MAX_HEADERS_PER_PART * (self::MAX_HEADER_LINE + 2) + 2);
        $window = substr($body, $start, $limit);
        $hEnd = strpos($window, "\r\n\r\n");
        if ($hEnd === false || $hEnd === 0) {
            throw self::bad('A multipart part has no headers, or they are not terminated.');
        }
        $lines = explode("\r\n", substr($window, 0, $hEnd));
        if (count($lines) > self::MAX_HEADERS_PER_PART) {
            throw self::bad('A multipart part has more than ' . self::MAX_HEADERS_PER_PART . ' header lines.');
        }
        $headers = [];
        foreach ($lines as $line) {
            if (strlen($line) > self::MAX_HEADER_LINE) {
                throw self::bad('A multipart header line is longer than ' . self::MAX_HEADER_LINE . ' bytes.');
            }
            // No folding, no bare CR/LF (header injection), no NUL or other controls except HT.
            if (preg_match('/^(' . self::TOKEN . '):[ \t]*([^\x00-\x08\x0A-\x1F\x7F]*?)[ \t]*$/D', $line, $m) !== 1) {
                throw self::bad('A multipart header line is malformed.');
            }
            $name = strtolower($m[1]);
            if (isset($headers[$name])) {
                throw self::bad('A multipart header is repeated.');
            }
            $headers[$name] = $m[2];
        }

        $disposition = $headers['content-disposition'] ?? null;
        if ($disposition === null) {
            throw self::bad('A multipart part has no Content-Disposition.');
        }
        $semi = strpos($disposition, ';');
        if (strtolower(trim($semi === false ? $disposition : substr($disposition, 0, $semi))) !== 'form-data') {
            throw self::bad('A multipart part is not form-data.');
        }
        $params = self::params($semi === false ? '' : substr($disposition, $semi));
        $partName = $params['name'] ?? null;
        if (!is_string($partName) || preg_match(self::NAME_PATTERN, $partName) !== 1) {
            throw self::bad('A multipart part has a missing or invalid name.');
        }

        $type = null;
        if (isset($headers['content-type'])) {
            $type = strtolower(trim(explode(';', $headers['content-type'], 2)[0]));
            if (strncmp($type, 'multipart/', 10) === 0) {
                throw new Problem(415, ErrorCodes::UNSUPPORTED_MEDIA_TYPE, 'Unsupported media type', 'Nested multipart parts are not accepted.');
            }
        }
        $cte = strtolower(trim($headers['content-transfer-encoding'] ?? 'binary'));
        if (!in_array($cte, ['7bit', '8bit', 'binary'], true)) {
            throw new Problem(415, ErrorCodes::UNSUPPORTED_MEDIA_TYPE, 'Unsupported media type', 'Encoded multipart parts are not accepted; send the raw bytes.');
        }

        $contentStart = $start + $hEnd + 4;
        return [
            'name' => $partName,
            'is_file' => array_key_exists('filename', $params) || array_key_exists('filename*', $params),
            'filename' => $params['filename'] ?? null,
            'type' => $type,
            'body' => $contentStart >= $end ? '' : substr($body, $contentStart, $end - $contentStart),
        ];
    }

    /**
     * `; name=value` parameters (value a token or a quoted-string); names lower-cased.
     *
     * @return array<string, string>
     * @throws Problem 400 on a malformed list or a repeated parameter
     */
    private static function params(string $s): array
    {
        $out = [];
        $offset = 0;
        $len = strlen($s);
        $re = '/\G[ \t]*;[ \t]*(' . self::TOKEN . ')[ \t]*=[ \t]*("(?:[^"\\\\\x00-\x08\x0A-\x1F\x7F]|\\\\[^\x00-\x08\x0A-\x1F\x7F])*"|' . self::TOKEN . ')[ \t]*/';
        while ($offset < $len) {
            if (preg_match($re, $s, $m, 0, $offset) !== 1) {
                throw self::bad('A multipart header parameter is malformed.');
            }
            $offset += strlen($m[0]);
            $key = strtolower($m[1]);
            if (array_key_exists($key, $out)) {
                throw self::bad('A multipart header parameter is repeated.');
            }
            $value = $m[2];
            if ($value !== '' && $value[0] === '"') {
                $value = (string) preg_replace('/\\\\(.)/s', '$1', substr($value, 1, -1));
            }
            $out[$key] = $value;
        }
        return $out;
    }

    private static function bad(string $detail): Problem
    {
        return new Problem(400, ErrorCodes::BAD_REQUEST, 'Bad request', $detail);
    }
}
