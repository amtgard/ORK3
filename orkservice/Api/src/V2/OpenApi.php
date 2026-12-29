<?php

declare(strict_types=1);

namespace Ork\Api\V2;

use OpenApi\Attributes as OA;

/**
 * Document-level OpenAPI declarations for API v2: info, servers, security
 * schemes, the shared path/query/header parameters, the shared problem
 * responses and the shared schemas Problem, ProblemFieldError and
 * BatchItemResult. Complete on day one: fan-out tasks never edit it.
 * Tags come from the navigation manifest in tools/api-spec/nav (DOC-IA).
 *
 * Inert metadata at runtime: nothing in the request path loads this class.
 * The build (tools/api-spec) reads the attributes and the helpers below.
 *
 * Envelopes are never written by hand. A success response refers to
 * `<Name>Envelope` or `<Name>ListEnvelope` (use the ENVELOPE/LIST_ENVELOPE
 * helpers below) and the build synthesises those components from the data
 * schema `<Name>`.
 */
#[OA\OpenApi(openapi: OpenApi::OPENAPI)]
#[OA\Info(
    version: OpenApi::VERSION,
    title: 'ORK API',
    description: OpenApi::DESCRIPTION,
    contact: new OA\Contact(name: 'ORK maintainers', url: 'https://github.com/amtgard/ORK3')
)]
#[OA\Server(url: 'https://ork.amtgard.com/api', description: 'Production. The in-app explorer sends Try-it calls to the origin it is served from.')]
// Tags, their descriptions, their order and the explorer's sections (x-tagGroups) live in the navigation manifest,
// tools/api-spec/nav (DOC-IA). No #[OA\Tag] here and no `tags` on an operation attribute (lint OP-17).
#[OA\SecurityScheme(
    securityScheme: 'orkKey',
    type: 'apiKey',
    in: 'header',
    name: 'X-Ork-Key',
    description: 'Application key issued by an ORK admin: `ork_pk_…` (publishable, for browsers and mobile apps, origin-locked) or `ork_sk_…` (secret, server side only). Never put a key in a URL.'
)]
#[OA\SecurityScheme(
    securityScheme: 'bearer',
    type: 'http',
    scheme: 'bearer',
    description: 'Session token of the signed-in player, from `POST /v2/sessions`. Always sent together with an application key.'
)]
// Shared path parameters: one per canonical name (catalog section 0).
#[OA\Parameter(parameter: 'PlayerId', name: 'player_id', in: 'path', required: true, description: 'Player id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'KingdomId', name: 'kingdom_id', in: 'path', required: true, description: 'Kingdom or principality id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'ParkId', name: 'park_id', in: 'path', required: true, description: 'Park id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'UnitId', name: 'unit_id', in: 'path', required: true, description: 'Unit id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'EventId', name: 'event_id', in: 'path', required: true, description: 'Event id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'OwnerType', name: 'owner_type', in: 'path', required: true, description: 'What the image belongs to: a `player`, `park`, `kingdom` (or principality), `unit` or `event`.', schema: new OA\Schema(type: 'string', enum: ['player', 'park', 'kingdom', 'unit', 'event'], example: 'park'))]
#[OA\Parameter(parameter: 'OwnerId', name: 'owner_id', in: 'path', required: true, description: 'Id of that player, park, kingdom, unit or event.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'OrgType', name: 'org_type', in: 'path', required: true, description: 'A `park` or a `kingdom` (or principality).', schema: new OA\Schema(type: 'string', enum: ['park', 'kingdom'], example: 'park'))]
#[OA\Parameter(parameter: 'OrgId', name: 'org_id', in: 'path', required: true, description: 'Id of that park or kingdom.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'ScopeType', name: 'scope_type', in: 'path', required: true, description: 'What the grant is over: a `kingdom` (or principality), `park`, `event` or `unit`.', schema: new OA\Schema(type: 'string', enum: ['kingdom', 'park', 'event', 'unit'], example: 'park'))]
#[OA\Parameter(parameter: 'ScopeId', name: 'scope_id', in: 'path', required: true, description: 'Id of the entity that `scope_type` names.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'OccurrenceId', name: 'occurrence_id', in: 'path', required: true, description: 'Event occurrence id (one dated instance of an event).', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'CourtId', name: 'court_id', in: 'path', required: true, description: 'Court id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'LineId', name: 'line_id', in: 'path', required: true, description: 'Court line id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'CourtNoteId', name: 'court_note_id', in: 'path', required: true, description: 'Court note id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'ArtisanId', name: 'artisan_id', in: 'path', required: true, description: 'Court artisan id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'MilestoneId', name: 'milestone_id', in: 'path', required: true, description: 'Player milestone id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'DuesId', name: 'dues_id', in: 'path', required: true, description: 'Dues record id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'ParkDayId', name: 'park_day_id', in: 'path', required: true, description: 'Park day id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'KingdomAwardId', name: 'kingdom_award_id', in: 'path', required: true, description: 'Kingdom award id (a kingdom\'s own award definition).', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'AwardId', name: 'award_id', in: 'path', required: true, description: 'Award definition id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'PlayerAwardId', name: 'player_award_id', in: 'path', required: true, description: 'Id of one award held by a player (a row of the player\'s awards).', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'NotificationId', name: 'notification_id', in: 'path', required: true, description: 'Notification id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'GranterId', name: 'granter_id', in: 'path', required: true, description: 'Granter id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'SecondId', name: 'second_id', in: 'path', required: true, description: 'Recommendation second id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'StaffId', name: 'staff_id', in: 'path', required: true, description: 'Event staff entry id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'RecommendationId', name: 'recommendation_id', in: 'path', required: true, description: 'Award recommendation id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'NoteId', name: 'note_id', in: 'path', required: true, description: 'Officer note id (under a player).', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'ScheduleItemId', name: 'schedule_item_id', in: 'path', required: true, description: 'Event schedule item id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'CalendarItemId', name: 'calendar_item_id', in: 'path', required: true, description: 'Calendar item id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'UnitMemberId', name: 'unit_member_id', in: 'path', required: true, description: 'Unit membership id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'AuthorizationId', name: 'authorization_id', in: 'path', required: true, description: 'Authorization (officer grant) id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'AttendanceId', name: 'attendance_id', in: 'path', required: true, description: 'Attendance (sign-in) record id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'AttendanceLinkId', name: 'attendance_link_id', in: 'path', required: true, description: 'Attendance link id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'SurveyId', name: 'survey_id', in: 'path', required: true, description: 'Survey id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'SurveyPageId', name: 'survey_page_id', in: 'path', required: true, description: 'Survey page id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'SurveyQuestionId', name: 'survey_question_id', in: 'path', required: true, description: 'Survey question id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'SurveyImageId', name: 'survey_image_id', in: 'path', required: true, description: 'Survey image id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'QualQuestionId', name: 'qual_question_id', in: 'path', required: true, description: 'Qualification test question id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'QualSetId', name: 'qual_set_id', in: 'path', required: true, description: 'Qualification test question set id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'QualAttemptId', name: 'qual_attempt_id', in: 'path', required: true, description: 'Qualification test attempt id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'QualOpenAttemptId', name: 'qual_open_attempt_id', in: 'path', required: true, description: 'Id of a qualification test the player has started and not yet submitted (an open attempt). A submitted attempt has a `qual_attempt_id` instead.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'BonusCreditCategoryId', name: 'bonus_credit_category_id', in: 'path', required: true, description: 'Bonus credit category id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'BonusCreditId', name: 'bonus_credit_id', in: 'path', required: true, description: 'Bonus credit id.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 12))]
#[OA\Parameter(parameter: 'LinkToken', name: 'link_token', in: 'path', required: true, description: 'Capability token of a self-registration or attendance link. Possession is the authorization; it is not a credential and never identifies a player.', schema: new OA\Schema(type: 'string', minLength: 8, maxLength: 128, pattern: '^[A-Za-z0-9_-]{8,128}$', example: 'k3J9x0QmZr7Tq2Lw'))]
#[OA\Parameter(parameter: 'Role', name: 'role', in: 'path', required: true, description: 'Officer role of a kingdom or park.', schema: new OA\Schema(type: 'string', enum: ['monarch', 'regent', 'prime_minister', 'champion', 'gmr'], example: 'monarch'))]
#[OA\Parameter(parameter: 'OptionRole', name: 'option_role', in: 'path', required: true, description: 'Role of a survey question\'s option list (matrix questions have rows and columns). `choice` for the options of single, multi, dropdown, yes/no, ranking and pairwise questions; `row` or `column` for a matrix question.', schema: new OA\Schema(type: 'string', enum: ['choice', 'row', 'column'], example: 'choice'))]
#[OA\Parameter(parameter: 'Type', name: 'type', in: 'path', required: true, description: 'Qualification test type.', schema: new OA\Schema(type: 'string', enum: ['reeve', 'corpora'], example: 'reeve'))]
#[OA\Parameter(parameter: 'Kind', name: 'kind', in: 'path', required: true, description: 'Court line tracking kind.', schema: new OA\Schema(type: 'string', enum: ['scroll', 'regalia'], example: 'scroll'))]
#[OA\Parameter(parameter: 'Section', name: 'section', in: 'path', required: true, description: 'Section of the State of Amtgard report.', schema: new OA\Schema(type: 'string', enum: ['kingdoms', 'classes', 'parks', 'players', 'cohorts', 'longevity', 'retention', 'awards'], example: 'kingdoms'))]
#[OA\Parameter(parameter: 'Series', name: 'series', in: 'path', required: true, description: 'Name of a stored recap trend series; the operation lists the valid names and answers 404 for any other.', schema: new OA\Schema(type: 'string', maxLength: 40, pattern: '^[a-z][a-z0-9_]{0,39}$', example: 'weekly_active_players'))]
#[OA\Parameter(parameter: 'Slug', name: 'slug', in: 'path', required: true, description: 'URL slug.', schema: new OA\Schema(type: 'string', maxLength: 100, pattern: '^[a-z0-9][a-z0-9-]{0,99}$', example: 'spring-war'))]
#[OA\Parameter(parameter: 'Username', name: 'username', in: 'path', required: true, description: 'ORK username, percent-encoded (usernames may contain spaces, non-ASCII characters and `/`, sent as `%2F`); the handler decodes it once. The decoded name is at most 200 characters, the width of the column, so the encoded segment is at most 600 characters.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: 600, pattern: '^[^/]{1,600}$', example: 'sir_bob'))]
#[OA\Parameter(parameter: 'KeyPrefix', name: 'key_prefix', in: 'path', required: true, description: 'The 12-character public prefix of an application key.', schema: new OA\Schema(type: 'string', minLength: 12, maxLength: 12, pattern: '^[A-Za-z0-9]{12}$', example: 'a1B2c3D4e5F6'))]
#[OA\Parameter(parameter: 'WeekStart', name: 'week_start', in: 'path', required: true, description: 'First day (Monday) of a recap week.', schema: new OA\Schema(type: 'string', format: 'date', pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', example: '2026-11-23'))]
#[OA\Parameter(parameter: 'Date', name: 'date', in: 'path', required: true, description: 'A calendar date.', schema: new OA\Schema(type: 'string', format: 'date', pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', example: '2026-11-24'))]
// Shared query and header parameters.
#[OA\Parameter(parameter: 'Limit', name: 'limit', in: 'query', required: false, description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 200, default: 50, example: 50))]
#[OA\Parameter(parameter: 'Cursor', name: 'cursor', in: 'query', required: false, description: 'Opaque cursor from `meta.next_cursor` of the previous page. Bound to the operation and its filters; reusing it elsewhere is `400 invalid_cursor`.', schema: new OA\Schema(type: 'string', maxLength: 1024, example: 'eyJwIjpbMTJdfQ.c2ln'))]
#[OA\Parameter(parameter: 'IdempotencyKey', name: 'Idempotency-Key', in: 'header', required: true, description: 'Client-chosen unique key for this write (a UUID is ideal). A retry with the same key and body replays the stored response with `Idempotent-Replayed: true`; a different body is `422 idempotency_key_reuse`. Records are kept 24 hours, except a survey answer\'s (the respondent routes): kept up to about an hour (purged hourly), with no body, key, player or survey stored (a refusal replays its status and problem type only), so only its time remains.', schema: new OA\Schema(type: 'string', minLength: 8, maxLength: 128, example: '6f1c2a5e-4b7d-4c1e-9a3f-2d8e7b6c5a41'))]
#[OA\Parameter(parameter: 'IdempotencyKeyOptional', name: 'Idempotency-Key', in: 'header', required: false, description: 'Optional on this write: without it, a retried call may write twice. Client-chosen unique key for this write (a UUID is ideal). A retry with the same key and body replays the stored response with `Idempotent-Replayed: true`; a different body is `422 idempotency_key_reuse`. Records are kept 24 hours, except a survey answer\'s (the respondent routes): kept up to about an hour (purged hourly), with no body, key, player or survey stored (a refusal replays its status and problem type only), so only its time remains.', schema: new OA\Schema(type: 'string', minLength: 8, maxLength: 128, example: '6f1c2a5e-4b7d-4c1e-9a3f-2d8e7b6c5a41'))]
#[OA\Parameter(parameter: 'IfMatch', name: 'If-Match', in: 'header', required: true, description: 'The resource\'s current `etag` (from its body or `ETag` header). Missing is `428`, stale is `412`.', schema: new OA\Schema(type: 'string', maxLength: 255, example: '"rv-42"'))]
#[OA\Parameter(parameter: 'Confirm', name: 'confirm', in: 'query', required: true, description: 'Must be `true`: this operation changes or removes many records at once. Anything else is `422`.', schema: new OA\Schema(type: 'boolean', example: true))]
#[OA\Parameter(parameter: 'ConfirmOptional', name: 'confirm', in: 'query', required: false, description: 'Send `true` to carry out a change that affects many records; without it the operation only reports what it would do (a dry run).', schema: new OA\Schema(type: 'boolean', default: false, example: true))]
#[OA\Parameter(parameter: 'IfNoneMatch', name: 'If-None-Match', in: 'header', required: false, description: 'An `ETag` from an earlier response; the server answers `304 Not Modified` when it still matches.', schema: new OA\Schema(type: 'string', maxLength: 255, example: 'W/"5d41402abc4b2a76"'))]
// Shared problem responses (RFC 9457 application/problem+json).
#[OA\Response(response: 'Problem400', description: 'Malformed request (`bad_request`, `credentials_in_query`, `invalid_cursor`, ...).', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem401', description: 'Missing or invalid credentials: no or bad application key, or no or bad session token where a signed-in user is needed.', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem403', description: 'The credentials are valid but not enough: missing scope, origin or IP not allowed, account restricted, or no authority over this resource.', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem404', description: 'Not found, or hidden from this caller.', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem405', description: 'Method not allowed on this path; the `Allow` header lists the allowed methods.', headers: [new OA\Header(header: 'Allow', description: 'Allowed methods.', schema: new OA\Schema(type: 'string'))], content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem409', description: 'The request conflicts with the current state of the resource (`conflict`, `idempotency_in_progress`, `idempotency_outcome_unknown`).', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem410', description: 'Gone: the operation or resource no longer exists.', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem412', description: '`If-Match` no longer matches the resource (`stale_resource`); fetch it again and retry.', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem413', description: 'The request body is larger than this operation accepts.', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem415', description: 'Unsupported media type, or a body sent to an operation that takes none.', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem422', description: 'Validation failed; `errors` lists each field (`body.items[2].name`, `query.limit`) with a code and message.', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem428', description: 'A precondition header is required (`If-Match`).', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem429', description: 'Rate limit or daily quota exceeded; retry after `Retry-After` seconds.', headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before retrying.', schema: new OA\Schema(type: 'integer'))], content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem500', description: 'Internal error. Quote `request_id` when reporting it.', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
#[OA\Response(response: 'Problem503', description: 'Temporarily unavailable, busy or timed out; retry later.', headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before retrying, when known.', schema: new OA\Schema(type: 'integer'))], content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
// Shared schemas. Declared through Components: a class-level #[OA\Schema] beside #[OA\Parameter]
// attributes would be merged into a parameter by swagger-php instead of becoming a component.
#[OA\Components(schemas: [
    new OA\Schema(
        schema: 'Problem',
        type: 'object',
        description: 'RFC 9457 problem details. `code` is the stable machine-readable value; `title` is fixed per code; `detail` describes this occurrence.',
        required: ['type', 'title', 'status', 'code', 'request_id'],
        properties: [
            new OA\Property(property: 'type', type: 'string', format: 'uri', description: 'Always `https://ork.amtgard.com/api/v2/problems/<code>`.', example: 'https://ork.amtgard.com/api/v2/problems/not_found', x: ['ork-visibility' => 'public']),
            new OA\Property(property: 'title', type: 'string', description: 'Fixed human title of the code (listed under `code`).', example: 'Not found', x: ['ork-visibility' => 'public']),
            new OA\Property(property: 'status', type: 'integer', minimum: 400, maximum: 599, description: 'HTTP status code.', example: 404, x: ['ork-visibility' => 'public']),
            new OA\Property(property: 'code', type: 'string', description: 'Stable error code. Clients must tolerate codes added later.', example: 'not_found', x: ['ork-visibility' => 'public']),
            new OA\Property(property: 'detail', type: 'string', description: 'What went wrong in this occurrence. Omitted when there is nothing to add.', example: 'No player with that id.', x: ['ork-visibility' => 'public']),
            new OA\Property(property: 'errors', type: 'array', maxItems: 100, description: 'Per-field validation errors (422 only).', items: new OA\Items(ref: OpenApi::SCHEMA . 'ProblemFieldError'), x: ['ork-visibility' => 'public']),
            new OA\Property(property: 'request_id', type: 'string', minLength: 26, maxLength: 26, description: 'Id of this request (also in the `X-Request-Id` header).', example: '01JD3Q9T8V6W4X2Y0Z1A2B3C4D', x: ['ork-visibility' => 'public']),
        ]
    ),
    new OA\Schema(
        schema: 'ProblemFieldError',
        type: 'object',
        description: 'One field that failed validation.',
        required: ['field', 'code', 'message'],
        properties: [
            new OA\Property(property: 'field', type: 'string', description: 'Location plus dotted path: `body.items[2].name`, `query.limit`, `path.player_id`.', example: 'body.park_id', x: ['ork-visibility' => 'public']),
            new OA\Property(property: 'code', type: 'string', description: 'Validation rule that failed (`required`, `type`, `enum`, `max_length`, ...).', example: 'required', x: ['ork-visibility' => 'public']),
            new OA\Property(property: 'message', type: 'string', description: 'Human-readable message.', example: 'This field is required.', x: ['ork-visibility' => 'public']),
        ]
    ),
    new OA\Schema(
        schema: 'BatchItemResult',
        type: 'object',
        description: 'Outcome of one item of a batch (recommendation batches, court finalize, question imports, schedule batches).',
        required: ['id', 'status', 'code', 'detail'],
        properties: [
            new OA\Property(property: 'id', type: ['integer', 'null'], description: 'Id of the item the outcome is for; null when the item failed before it got an id.', example: 42, x: ['ork-visibility' => 'public']),
            new OA\Property(property: 'status', type: 'string', enum: ['ok', 'noop', 'duplicate', 'error'], description: '`ok` applied, `noop` nothing to change, `duplicate` already present, `error` refused (see `code`).', example: 'ok', x: ['ork-visibility' => 'public']),
            new OA\Property(property: 'code', type: ['string', 'null'], description: 'Error code when `status` is `error`, otherwise null.', example: null, x: ['ork-visibility' => 'public']),
            new OA\Property(property: 'detail', type: ['string', 'null'], description: 'What happened to this item, when there is more to say.', example: null, x: ['ork-visibility' => 'public']),
        ]
    ),
])]
final class OpenApi
{
    /** info.version. Owned by the orchestrator (DOC-02): 2.0.0 until T0, then one minor bump per merged change set that adds operations or properties. */
    public const VERSION = '2.0.0';

    /** The build forces this version whatever is declared here. */
    public const OPENAPI = '3.1.0';

    /** `ref:` prefixes, usable in attribute arguments: `ref: OpenApi::SCHEMA . 'Player'`. */
    public const SCHEMA = '#/components/schemas/';

    /** Base of every Problem `type` URI; the code is appended. */
    public const PROBLEM_TYPE_BASE = 'https://ork.amtgard.com/api/v2/problems/';

    public const TOLERANCE = ' Clients must tolerate unknown properties and unknown enum values: adding either is not a breaking change.';

    public const DESCRIPTION = "The ORK REST API, version 2.\n\n"
        . "**Keys.** Every call that is not public sends an application key in `X-Ork-Key`. ORK administrators issue keys on the website's API "
        . "key pages; the API itself cannot create, list or revoke keys. A key is publishable (`ork_pk_…`, for browsers and mobile apps, locked "
        . "to the origins it lists) or secret (`ork_sk_…`, for servers only; a secret key sent from a browser is refused). Each key holds scopes, "
        . "and every operation's Access table names the one it needs: a key without it gets `403 insufficient_scope`. Ask the administrator for "
        . "the scopes your app's operations name. A publishable key never holds `admin:read`, `admin:write` or `idp:integration`. Credentials "
        . "are never accepted in the query string (`400 credentials_in_query`).\n\n"
        . "**Signed-in players.** Calls made for a player also send `Authorization: Bearer <token>`, the token from `POST /v2/sessions`. "
        . "An *acting key* (also called \"a key that acts as its owner\", or a service key: `acting_via: service_key` in `GET /v2/me`) is a secret key "
        . "that acts as one player without a token. An ORK administrator requests it on the website, and it works only after that player "
        . "confirms it there with their password and sees it once; the administrator never sees it. It is locked to IP ranges, expires within "
        . "a year and never holds `admin:write` or `idp:integration`. Operations that refuse an acting key say so (answering surveys, changing "
        . "credentials or email, for example). It is sent in `X-Ork-Key` alone, with no Bearer token.\n\n"
        . "**Scopes.** `account` (the signed-in player's own account, sessions and notifications); `players:read`, `players:write`, "
        . "`players:sensitive` (profiles, accounts, notes and other officer-only player data); `attendance:read`, `attendance:write` (sign-ins "
        . "and sign-in links); `awards:write` (awards on player records); `recommendations:read`, `recommendations:write`; `courts:read`, "
        . "`courts:write`; `org:write` (kingdoms, parks, units, officers, grants and award catalogues); `events:write` (events, schedules, staff, "
        . "calendar); `rsvps:write` (the player's own RSVPs); `media:write` (heraldry, banners, photos); `reports:read`; `explorers:run`; "
        . "`surveys:read`, `surveys:write`, `surveys:respond`; `qualtests:manage`, `qualtests:take`; `credits:read`, `credits:write` (bonus "
        . "credits); `dues:write`; `admin:read`, `admin:write` (ORK administrators); `idp:integration` (the Amtgard identity provider only).\n\n"
        . "**Who may call.** Authority comes from grants over a kingdom, park, event or unit: `edit` (\"edit authority\": sign players in, "
        . "keep records) and `create` (\"create authority\": everything `edit` allows, plus officer-level changes). Seating a Monarch, Regent or "
        . "Prime Minister gives that office's `create` grant; \"officer\" in these descriptions means a holder of such a grant, and a unit's "
        . "\"managers\" hold `create` over it. `GET /v2/me/authorizations` lists the caller's own. When the Access table's Policy row says \"a signed-in "
        . "user\" and the description names an authority, the route checks that authority itself. An ORK admin passes every rule, but admin "
        . "reads need `admin:read`, and a write that rests only on the admin grant needs a secret key with `admin:write`. Something the caller "
        . "may not see usually answers 404 rather than 403; descriptions name the exceptions.\n\n"
        . "**Public operations.** An Access table with Scope `none (public)` needs no credentials; a key, when sent, raises the rate limit. "
        . "The self-registration and sign-in link routes that take a `link_token` also work with no key, although their security list shows one.\n\n"
        . "**Client label.** Send `X-ORK-Client: <App>/<version> (<platform>)` on every call, so usage can be attributed and problems traced to a client version.\n\n"
        . "**Responses.** Success bodies are an envelope: `{data, meta?, links: {self}}` for one resource and "
        . "`{data: [...], meta: {next_cursor, count?}, links: {self, next}}` for a list (`links` are paths from the server root). "
        . "Errors are RFC 9457 `application/problem+json` with a stable `code` (the `Problem` schema lists them). Every operation's description "
        . "ends with an Access table stating the scope, policy, cost and caching the server enforces.\n\n"
        . "**Pagination.** `?limit=&cursor=`; follow `links.next` until it is null. A list whose description says \"at most N\" comes in one "
        . "response, with `meta.count` or `meta.truncated` saying whether it was cut.\n\n"
        . "**Limits.** Each call is charged its cost (1, 5 or 25, in the Access table's Cost row) against the key's per-minute and daily allowances; calls "
        . "with no key are limited per address. Responses carry `RateLimit-Limit`, `RateLimit-Remaining` and `RateLimit-Reset`; a `429` "
        . "carries `Retry-After`, and so does a `503 busy`.\n\n"
        . "**Retries.** Where the Access table lists `Idempotency-Key` as required, send a fresh random key (a UUID) per write: a retry with the "
        . "same key and body replays the first answer instead of writing twice, and a call without one is refused (`idempotency_key_required`). If the first request failed with a 500, the retry is `409 idempotency_outcome_unknown`: look whether the write was made before sending it with a new key. "
        . "Where it says optional, a key makes a retry safe; without one, a retried call may write twice.\n\n"
        . "**Concurrent changes.** Resources that carry an `etag` take it back in `If-Match` on the writes that declare that header: a missing "
        . "one is `428`, a stale one `412` (someone else changed it first; read it again). Writes without it say \"There is no If-Match\".\n\n"
        . "**Times.** Instants (`format: date-time`) are UTC, with `Z`. Times people entered for a place (event, occurrence and schedule times, "
        . "park days) are `format: local-date-time`, `YYYY-MM-DDTHH:MM:SS` with no offset, local to that place and never converted. Dates "
        . "are `YYYY-MM-DD`. \"Today\" in a write's date checks is the server's UTC date, so early in the day a client east of UTC may see its own today refused as a future date.\n\n"
        . "**Compatibility.** Within v2 changes are additive only. Clients must tolerate unknown properties and unknown enum values.";

    /**
     * Envelope component for data schema $name (plan F-16): single
     * `{data, meta?, links: {self}}`, list `{data: [], meta: {next_cursor, count?}, links: {self, next}}`.
     * What every envelope has in common is in envelopeParts(), so an envelope only names its data schema.
     * Bodies carry no volatile value (no request id, no call timestamp), so a weak ETag over the body is stable.
     */
    public static function envelopeSchema(string $name, bool $list): array
    {
        $part = static fn (string $n): array => ['$ref' => self::SCHEMA . $n];
        return $list ? [
            'type' => 'object',
            'description' => "Envelope of a list of `$name`.",
            'required' => ['data', 'meta', 'links'],
            'properties' => [
                'data' => ['type' => 'array', 'items' => $part($name)],
                'meta' => $part('ListMeta'),
                'links' => $part('ListLinks'),
            ],
        ] : [
            'type' => 'object',
            'description' => "Envelope of one `$name`.",
            'required' => ['data', 'links'],
            'properties' => [
                'data' => $part($name),
                'meta' => $part('ItemMeta'),
                'links' => $part('ItemLinks'),
            ],
        ];
    }

    /**
     * The components every envelope shares, by name. The build adds them beside the envelopes.
     *
     * @return array<string,array>
     */
    public static function envelopeParts(): array
    {
        $self = ['type' => 'string', 'description' => 'Path of this response from the server root.', 'example' => '/api/v2/…'];
        return [
            'ItemLinks' => [
                'type' => 'object',
                'description' => 'Related paths.',
                'required' => ['self'],
                'properties' => ['self' => $self],
            ],
            'ItemMeta' => ['type' => 'object', 'description' => 'Operation-specific metadata, when the operation documents any.'],
            'ListLinks' => [
                'type' => 'object',
                'description' => 'Related paths.',
                'required' => ['self', 'next'],
                'properties' => [
                    'self' => $self,
                    'next' => ['type' => ['string', 'null'], 'description' => 'Path of the next page; null on the last page.', 'example' => null],
                ],
            ],
            'ListMeta' => [
                'type' => 'object',
                'description' => 'Paging metadata.',
                'required' => ['next_cursor'],
                'properties' => [
                    'next_cursor' => ['type' => ['string', 'null'], 'description' => 'Cursor of the next page; null on the last page.', 'example' => null],
                    'count' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Total number of items, on bounded collections that return everything.', 'example' => 12],
                ],
            ],
        ];
    }

    /**
     * The extra-meta member a list operation adds to its `<Name>ListEnvelope` (`x-ork-list-meta`). The build
     * publishes the operation's 200 schema as `allOf: [{$ref: <Name>ListEnvelope}, <this>]`, so `meta` is the base
     * paging meta plus the declared keys. $declared is `key => property schema` (type, description, example).
     * `Present` refuses, in DEV and TEST, a list response whose meta carries a key that is neither base nor declared.
     */
    public static function listMetaExtension(array $declared): array
    {
        return [
            'type' => 'object',
            'description' => 'Adds this operation\'s own `meta` keys to the list envelope.',
            'properties' => [
                'meta' => [
                    'type' => 'object',
                    'description' => 'Paging metadata plus the keys this operation documents.',
                    'properties' => $declared,
                ],
            ],
        ];
    }
}
