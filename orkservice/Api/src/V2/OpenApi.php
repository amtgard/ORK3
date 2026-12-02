<?php

declare(strict_types=1);

namespace Ork\Api\V2;

use OpenApi\Attributes as OA;

/**
 * Document-level OpenAPI declarations for API v2: info, servers, tags, security
 * schemes, the shared path/query/header parameters, the shared problem
 * responses and the shared schemas Problem, ProblemFieldError and
 * BatchItemResult. Complete on day one (F-16): fan-out tasks never edit it.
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
#[OA\Tag(name: 'Meta', description: 'Service health, version and the OpenAPI document itself.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Reference', description: 'Reference data that changes rarely: award definitions, classes, park titles and similar lists.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Sessions', description: 'Sign in and sign out. A session token is sent as `Authorization: Bearer <token>`, never in a URL.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Me', description: 'The signed-in player: profile, notifications and the sessions of the current account.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Players', description: 'Player profiles, classes, attendance summaries and officer notes. Real names and emails follow the website rules.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Kingdoms', description: 'Kingdoms and principalities: details, officers, parks, players, awards and configuration.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Parks', description: 'Parks: details, officers, park days, players and the park map.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Units', description: 'Companies, households and other units, their members and officers.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Events', description: 'Events, occurrences, schedules, staff and RSVPs. Event times are local to the event, without an offset.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Calendar', description: 'Calendar listings and calendar items for kingdoms and parks.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Attendance', description: 'Sign-ins at parks and events, and attendance links.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Recommendations', description: 'Award recommendations, seconds and moderation.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Courts', description: 'Court planning: courts, lines, notes, artisans and finalization. Court lines use If-Match.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Reports', description: 'Read-only reports over attendance, awards, dues and activity.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Recap', description: 'The stored weekly recap and its trend series.' . OpenApi::TOLERANCE)]
// J-6 exception to "tag = path root": the explorer routes (/reports/population/*, /reports/awards/* explorer queries and
// registries) are tagged Explorers, not Reports. Player awards and Player records were removed (unused; R-09 uses Players).
#[OA\Tag(name: 'Explorers', description: 'Population and award explorers: registries and bounded queries.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Search', description: 'Search across players, parks, kingdoms, units and events.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Weather', description: 'Weather for parks and events, from the ORK weather cache.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Era Phoenice', description: 'The Era Phoenice calendar: today, dates and holidays.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Live', description: 'Live activity feeds.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Surveys', description: 'Surveys: structure, responses and results.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Qualification tests', description: 'Reeve and Corpora qualification tests: questions, sets and attempts.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Bonus credits', description: 'Bonus credit categories and grants.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'IdP', description: 'Integration with the Amtgard identity provider. Secret keys only.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Usernames', description: 'Whether a username is free to register. Rate limited per address and per signed-in player.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Self-registration links', description: 'Capability links a park hands out so new players can register themselves. Possession of the link is the authorization; it never signs anyone in.' . OpenApi::TOLERANCE)]
#[OA\Tag(name: 'Geocode', description: 'Address lookup for park and event forms, cached and capped per player per day.' . OpenApi::TOLERANCE)]
// Tag = path root (J-4), with the rules for the roots Phase 3 adds (W-00.2, P3-07, CO-6). Family tasks follow these and
// never edit this file:
//   /attendance, /attendance-links                                              -> Attendance
//   /survey-pages, /survey-questions, /survey-images, /survey-markdown-previews -> Surveys
//   /bonus-credits                                                              -> Bonus credits
//   /qual-open-attempts                                                         -> Qualification tests
//   /awards (reads and writes)                                                  -> Reference
//   /usernames                                                                  -> Usernames
//   /self-registration-links                                                    -> Self-registration links
//   /geocode                                                                    -> Geocode
//   media writes under an entity (/players/{player_id}/heraldry, /parks/{park_id}/banner, ...) take the entity's tag;
//   POST /parks/{park_id}/self-registration-links is Parks. The `Media` and `Account` tags are gone.
#[OA\Tag(name: 'Admin', description: 'ORK administration for global admins: usage, audit and global settings.' . OpenApi::TOLERANCE)]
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
#[OA\Parameter(parameter: 'OptionRole', name: 'option_role', in: 'path', required: true, description: 'Role of a survey question\'s option list (matrix questions have rows and columns). Declared for the survey option routes, whose catalog path still says `{role}`, which names the officer role everywhere else.', schema: new OA\Schema(type: 'string', enum: ['choice', 'row', 'column'], example: 'choice'))]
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
#[OA\Parameter(parameter: 'IdempotencyKey', name: 'Idempotency-Key', in: 'header', required: true, description: 'Client-chosen unique key for this write (a UUID is ideal). A retry with the same key and body replays the stored response with `Idempotent-Replayed: true`; a different body is `422 idempotency_key_reuse`.', schema: new OA\Schema(type: 'string', minLength: 8, maxLength: 128, example: '6f1c2a5e-4b7d-4c1e-9a3f-2d8e7b6c5a41'))]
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
#[OA\Response(response: 'Problem409', description: 'The request conflicts with the current state of the resource (`conflict`, `idempotency_in_progress`).', content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: OpenApi::SCHEMA . 'Problem')))]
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
    public const PARAMETER = '#/components/parameters/';
    public const RESPONSE = '#/components/responses/';

    /** Envelope name suffixes: `ref: OpenApi::SCHEMA . 'Player' . OpenApi::ENVELOPE`. */
    public const ENVELOPE = 'Envelope';
    public const LIST_ENVELOPE = 'ListEnvelope';

    /** Base of every Problem `type` URI; the code is appended. */
    public const PROBLEM_TYPE_BASE = 'https://ork.amtgard.com/api/v2/problems/';

    public const TOLERANCE = ' Clients must tolerate unknown properties and unknown enum values: adding either is not a breaking change.';

    public const DESCRIPTION = "The ORK REST API, version 2.\n\n"
        . "**Credentials.** Every call that is not public sends an application key in `X-Ork-Key`. Calls made for a signed-in player also send "
        . "`Authorization: Bearer <session token>`. Credentials are never accepted in the query string (`400 credentials_in_query`).\n\n"
        . "**Client label.** Send `X-ORK-Client: <App>/<version> (<platform>)` on every call, so usage can be attributed and problems traced to a client version.\n\n"
        . "**Responses.** Success bodies are an envelope: `{data, meta?, links: {self}}` for one resource and "
        . "`{data: [...], meta: {next_cursor, count?}, links: {self, next}}` for a list (`links` are paths from the server root). "
        . "Errors are RFC 9457 `application/problem+json` with a stable `code`. Every operation's description ends with an `Access:` line "
        . "stating the scope, policy, cost and caching the server enforces.\n\n"
        . "**Pagination.** `?limit=&cursor=`; follow `links.next` until it is null.\n\n"
        . "**Compatibility.** Within v2 changes are additive only. Clients must tolerate unknown properties and unknown enum values.";

    /**
     * Envelope component for data schema $name (plan F-16): single
     * `{data, meta?, links: {self}}`, list `{data: [], meta: {next_cursor, count?}, links: {self, next}}`.
     * Bodies carry no volatile value (no request id, no call timestamp), so a weak ETag over the body is stable.
     */
    public static function envelopeSchema(string $name, bool $list): array
    {
        $self = ['type' => 'string', 'description' => 'Path of this response from the server root.', 'example' => '/api/v2/…'];
        if (!$list) {
            return [
                'type' => 'object',
                'description' => "Envelope of one `$name`.",
                'required' => ['data', 'links'],
                'properties' => [
                    'data' => ['$ref' => self::SCHEMA . $name],
                    'meta' => ['type' => 'object', 'description' => 'Operation-specific metadata, when the operation documents any.'],
                    'links' => [
                        'type' => 'object',
                        'description' => 'Related paths.',
                        'required' => ['self'],
                        'properties' => ['self' => $self],
                    ],
                ],
            ];
        }
        return [
            'type' => 'object',
            'description' => "Envelope of a list of `$name`.",
            'required' => ['data', 'meta', 'links'],
            'properties' => [
                'data' => ['type' => 'array', 'description' => "The `$name` items of this page.", 'items' => ['$ref' => self::SCHEMA . $name]],
                'meta' => [
                    'type' => 'object',
                    'description' => 'Paging metadata.',
                    'required' => ['next_cursor'],
                    'properties' => [
                        'next_cursor' => ['type' => ['string', 'null'], 'description' => 'Cursor of the next page; null on the last page.', 'example' => null],
                        'count' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Total number of items, on bounded collections that return everything.', 'example' => 12],
                    ],
                ],
                'links' => [
                    'type' => 'object',
                    'description' => 'Related paths.',
                    'required' => ['self', 'next'],
                    'properties' => [
                        'self' => $self,
                        'next' => ['type' => ['string', 'null'], 'description' => 'Path of the next page; null on the last page.', 'example' => null],
                    ],
                ],
            ],
        ];
    }

    /**
     * A-1: the extra-meta member a list operation adds to its `<Name>ListEnvelope` (`x-ork-list-meta`). The build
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
