<?php

declare(strict_types=1);

namespace Ork\Api\Kernel;

/** Closed list of error codes (plan 3.7); one fixed title per code (spec section 7). */
final class ErrorCodes
{
    public const BAD_REQUEST = 'bad_request';
    public const CREDENTIALS_IN_QUERY = 'credentials_in_query';
    public const INVALID_CURSOR = 'invalid_cursor';
    public const UNSUPPORTED_MEDIA_TYPE = 'unsupported_media_type';
    public const PAYLOAD_TOO_LARGE = 'payload_too_large';
    public const KEY_REQUIRED = 'key_required';
    public const INVALID_KEY = 'invalid_key';
    public const KEY_REVOKED = 'key_revoked';
    public const KEY_EXPIRED = 'key_expired';
    public const KEY_SUSPENDED = 'key_suspended';
    public const ORIGIN_NOT_ALLOWED = 'origin_not_allowed';
    public const IP_NOT_ALLOWED = 'ip_not_allowed';
    public const INVALID_TOKEN = 'invalid_token';
    public const TOKEN_EXPIRED = 'token_expired';
    public const ACTOR_REQUIRED = 'actor_required';
    public const INVALID_CREDENTIALS = 'invalid_credentials';
    public const ACCOUNT_RESTRICTED = 'account_restricted';
    public const INSUFFICIENT_SCOPE = 'insufficient_scope';
    public const FORBIDDEN = 'forbidden';
    public const NOT_FOUND = 'not_found';
    public const METHOD_NOT_ALLOWED = 'method_not_allowed';
    public const CONFLICT = 'conflict';
    public const STALE_RESOURCE = 'stale_resource';
    public const PRECONDITION_REQUIRED = 'precondition_required';
    public const VALIDATION_FAILED = 'validation_failed';
    public const IDEMPOTENCY_KEY_REQUIRED = 'idempotency_key_required';
    public const IDEMPOTENCY_KEY_REUSE = 'idempotency_key_reuse';
    public const IDEMPOTENCY_IN_PROGRESS = 'idempotency_in_progress';
    public const IDEMPOTENCY_OUTCOME_UNKNOWN = 'idempotency_outcome_unknown';
    public const RATE_LIMITED = 'rate_limited';
    public const QUOTA_EXCEEDED = 'quota_exceeded';
    public const BUSY = 'busy';
    public const TIMEOUT = 'timeout';
    public const INTERNAL_ERROR = 'internal_error';
    public const UNAVAILABLE = 'unavailable';
    public const GONE = 'gone';

    /** code => fixed human title; F-16 emits the same map into the spec. */
    public const TITLES = [
        'bad_request' => 'Bad request',
        'credentials_in_query' => 'Credentials in query string',
        'invalid_cursor' => 'Invalid cursor',
        'unsupported_media_type' => 'Unsupported media type',
        'payload_too_large' => 'Payload too large',
        'key_required' => 'API key required',
        'invalid_key' => 'Invalid API key',
        'key_revoked' => 'API key revoked',
        'key_expired' => 'API key expired',
        'key_suspended' => 'API key suspended',
        'origin_not_allowed' => 'Origin not allowed',
        'ip_not_allowed' => 'IP address not allowed',
        'invalid_token' => 'Invalid token',
        'token_expired' => 'Token expired',
        'actor_required' => 'Signed-in user required',
        'invalid_credentials' => 'Invalid credentials',
        'account_restricted' => 'Account restricted',
        'insufficient_scope' => 'Insufficient scope',
        'forbidden' => 'Forbidden',
        'not_found' => 'Not found',
        'method_not_allowed' => 'Method not allowed',
        'conflict' => 'Conflict',
        'stale_resource' => 'Stale resource',
        'precondition_required' => 'Precondition required',
        'validation_failed' => 'Validation failed',
        'idempotency_key_required' => 'Idempotency key required',
        'idempotency_key_reuse' => 'Idempotency key reused',
        'idempotency_in_progress' => 'Idempotent request in progress',
        'idempotency_outcome_unknown' => 'Outcome of the first request unknown',
        'rate_limited' => 'Rate limit exceeded',
        'quota_exceeded' => 'Quota exceeded',
        'busy' => 'Service busy',
        'timeout' => 'Request timed out',
        'internal_error' => 'Internal error',
        'unavailable' => 'Service unavailable',
        'gone' => 'Gone',
    ];
}
