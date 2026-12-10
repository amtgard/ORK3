<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/TwoKingdomFixture.php';
require_once dirname(__DIR__, 3) . '/Support/RouteSampler.php';

use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Policy\PolicyEngine;
use Ork\Api\Policy\PolicyRegistry;
use Ork\Api\Policy\PolicySupport;

/**
 * H-02: authorization and object-reference suite (plan docs/api-v2/plan/02-phase-4-hardening.md, H-02).
 *
 * Data-driven off the compiled route table: every operation whose policy is not `public` or `key` is one case of
 * testRouteMatrix. On a TwoKingdomFixture (kingdoms A and B, principality P under A), each case builds a
 * schema-valid request on side A's objects and asserts:
 *
 *   1. foreign actors (B's member, park officer and kingdom officer, and P's kingdom officer: upward) are refused with
 *      the status the expectation tables give, through the REAL handler, and on a write nothing the fixture's scopes
 *      reach changed (TwoKingdomFixture::fingerprint);
 *   2. the correct actor passes the policy (a stub handler answers, so no write runs);
 *   3. same-side actors the policy must not admit (a plain member, a park officer on a kingdom route, ...) are refused;
 *   4. principality: A's kingdom officer passes on side P's objects (parent-kingdom officer allowed downward);
 *   5. object references: every fact reference of the policy, given side B's id under side A's parent path (or B's
 *      row for a parentless fact), is 404 for the correct actor.
 *
 * The expectations live in two tables: POLICIES (policy name => who is refused, with what status, who passes) and
 * OPS (by operation id, for every route whose policy is `domain`, uses a fact reference or combines policies; and
 * for the RT-table rulings). A new policy name, or a new domain / fact / combinator route, with no entry fails the
 * suite, and so does an OPS row for an operation that is not compiled. The RT rulings of the plan (RT-1 to RT-45)
 * are asserted by operation id in the testRt* methods (the suite asserts the ruling; it does not "fix" it); the rows
 * that are a race or a limit, not a refusal, are recorded where they would be asserted, with the reason.
 *
 * A `domain` write's refusal is the domain's own, so a request the domain cannot use would be refused for everyone and
 * still read as a correct 403. testDomainWritesAdmitTheCorrectActor (declared last: it changes the shared fixture)
 * therefore sends the same request as the row's correct actor through the real handler and expects it to pass.
 *
 * Requests are built by H-01's RouteSampler (tests/Support/RouteSampler.php) with side A's ids as its id map; this
 * suite adds only its per-route overrides (OPS `shape`, `fresh`) and the side swap of the object-reference probes.
 */
final class AuthorizationMatrixTest extends ApiTestCase
{
    /** Actors of other scopes, refused on side A's objects (P's kingdom officer: a principality officer going upward). */
    private const FOREIGN = ['B.member', 'B.parkOfficer', 'B.kingdomOfficer', 'P.kingdomOfficer'];

    /**
     * Policy name => expectation. Keys:
     *   matrix  false: no actor to refuse (the boundary suite H-01 owns it)
     *   status  the answer to a refused caller (403, 404), or null: the policy refuses nobody with an actor
     *   correct the actor that must pass on side A
     *   also    side-A actors that must be refused too (same status)
     *   down    A's kingdom officer passes on side P's objects (principality, parent allowed downward)
     *   per_op  every route with this policy needs its own OPS row
     */
    private const POLICIES = [
        'public' => ['matrix' => false, 'why' => 'no credentials needed (H-01)'],
        'key' => ['matrix' => false, 'why' => 'any valid key, no actor (H-01, H-03)'],
        'authenticated' => ['status' => null, 'correct' => 'B.member'],
        'link_token' => ['status' => null, 'correct' => 'B.member'],
        'self' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2', 'A.kingdomOfficer']],
        'self_or_officer' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member2'], 'down' => true],
        'player.officer' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member', 'A.member2'], 'down' => true],
        'park' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'kingdom' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member', 'A.parkOfficer'], 'down' => true],
        'event' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        // A unit has no parent scope: A's kingdom officer holds nothing over it.
        'unit' => ['status' => 403, 'correct' => 'A.unitOwner', 'also' => ['A.member', 'A.kingdomOfficer']],
        'org' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member', 'A.parkOfficer'], 'down' => true],
        'unit.officer' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'event.cap' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'attendance.scope' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'court.manage' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member', 'A.parkOfficer'], 'down' => true],
        'court.scope' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'calendar_item.manage' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member', 'A.parkOfficer'], 'down' => true],
        // An officer-only item is hidden from whoever may not see it: 404, never 403.
        'calendar_item.view' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member']],
        'survey.manage' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member', 'A.parkOfficer'], 'down' => true],
        'survey.create' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'survey.results' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member', 'A.parkOfficer'], 'down' => true],
        'qualtest.manage' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member', 'A.parkOfficer'], 'down' => true],
        'qualtest.attempt' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member2'], 'down' => true],
        // The domain enforces its own rule: every such route is listed in OPS with what it answers.
        'domain' => ['per_op' => true],
        'admin' => ['status' => 403, 'correct' => 'admin', 'also' => ['A.kingdomOfficer', 'A.member']],
    ];

    /**
     * Operation id => expectation (keys as POLICIES, plus):
     *   swap  what the correct actor gets when a fact reference's id is side B's: 404 (default) or 'allow' (a ruling)
     *   real  run the correct actor through the REAL handler and expect 2xx (domain reads)
     *   shape request overrides over RouteSampler's request (['body' => [...], 'query' => [...], 'path' => [...]]; null
     *         drops a field; '@key' is that side's id)
     *   fresh ids made new for each request (['path' => ['recommendation_id' => 'recommendation']]; a
     *         TwoKingdomFixture::fresh kind), for a write that consumes or changes its target
     *   ok    a `domain` write: what the correct actor gets through the real handler (default: any 2xx)
     *   rt    the RT row of the plan this row asserts
     *   gate  an `authenticated` route whose handler runs a policy check of its own (Context::authorize): the foreign
     *         callers go through the real handler and must be refused by that check
     * An OPS row may also only tune a policy-only route (its POLICIES row still applies under it).
     * Required for every `domain` route, every route whose policy uses a fact reference, and every any/all tree.
     * Parent-bound facts (`parent:`) are read only after the policy allows, so a refusal is the leaf's own 403;
     * parentless facts are read first, so any refusal is 404 (G-05).
     */
    private const OPS = [
        // --- combinators without facts -------------------------------------------------------------------------
        'listAdminPermissions' => ['status' => 403, 'correct' => 'admin', 'also' => ['A.kingdomOfficer']],
        'mergePlayer' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'createUnitMerge' => ['status' => 403, 'correct' => 'A.unitOwner', 'also' => ['A.kingdomOfficer']],
        'copyEventBanner' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'deleteEventBanner' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'setEventBanner' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'updateEventBanner' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'listEventOccurrenceRsvps' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'removeEventOccurrenceRsvp' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        // RT-18: the event.cap branch has no event, so a refusal is 404 even for a real park or kingdom.
        'createAttendanceLink' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true, 'rt' => 'RT-18',
            'shape' => ['body' => ['event_id' => null, 'occurrence_id' => null]]],
        'listAttendanceLinks' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true, 'rt' => 'RT-18',
            'shape' => ['query' => ['event_id' => null, 'occurrence_id' => null]]],
        'copyPlayerBanner' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2'], 'down' => true],
        'deletePlayerBanner' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2'], 'down' => true],
        'deletePlayerHeraldry' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2'], 'down' => true],
        'deletePlayerImage' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2'], 'down' => true],
        'setPlayerBanner' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2'], 'down' => true],
        'setPlayerHeraldry' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2'], 'down' => true],
        'setPlayerImage' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2'], 'down' => true],
        'updatePlayerBanner' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2'], 'down' => true],
        // RT-16: both branches deny for a real kingdom (403); see testRt16 for the unknown-kingdom 404.
        'listPlayerQualAttempts' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2', 'A.parkOfficer'], 'down' => true, 'rt' => 'RT-16'],
        'listPlayerQualResults' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2', 'A.parkOfficer'], 'down' => true, 'rt' => 'RT-16'],

        // --- parent-bound facts: refused 403 before the child row is read; B's child under A's parent 404 --------
        'deleteCourtLineArtisan' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'createCourtLineArtisan' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'deleteCourtLine' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'deleteCourtLineStage' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'passCourtLineToLocal' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'setCourtLineStatus' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'setCourtLineTracking' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'skipCourtLine' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'stageCourtLine' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'updateCourtLine' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'deleteCourtNote' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'updateCourtNote' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'deleteEventAuthorization' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'createEventOccurrenceAttendanceReconciliation' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'deleteEventOccurrence' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'setEventOccurrenceCurrent' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'deleteEventOccurrenceStaff' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'deleteEventOccurrenceScheduleItem' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'updateEventOccurrenceScheduleItem' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'deleteKingdomAuthorization' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'deleteKingdomAward' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'updateKingdomAward' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'deleteParkAuthorization' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'deleteParkDay' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'updateParkDay' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'deletePlayerAwardRevocation' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true,
            'shape' => ['path' => ['player_award_id' => '@revoked_award']]],
        'deletePlayerAward' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'setPlayerAwardRevocation' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'updatePlayerAward' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'setPlayerAwardReconciliation' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'setPlayerDuesRevocation' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'deletePlayerNote' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'updatePlayerNote' => ['status' => 403, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'deletePlayerMilestone' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2', 'A.kingdomOfficer']],
        'updatePlayerMilestone' => ['status' => 403, 'correct' => 'A.member', 'also' => ['A.member2', 'A.kingdomOfficer']],
        'deleteUnitAuthorization' => ['status' => 403, 'correct' => 'A.unitOwner', 'also' => ['A.kingdomOfficer']],
        'deleteUnitMember' => ['status' => 403, 'correct' => 'A.unitOwner', 'also' => ['A.kingdomOfficer']],
        'updateUnitMember' => ['status' => 403, 'correct' => 'A.unitOwner', 'also' => ['A.kingdomOfficer']],

        // --- parentless facts: the row is read first, so every refusal is 404 (G-05) ----------------------------
        'deleteAttendance' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        'updateAttendance' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true],
        // RT-24: a player may change the class on any of their own attendance rows.
        'updateMyAttendance' => ['status' => 404, 'correct' => 'A.member', 'also' => ['A.member2', 'A.kingdomOfficer'], 'rt' => 'RT-24'],
        'createQualOpenAttemptAnswer' => ['status' => 404, 'correct' => 'A.member', 'also' => ['A.member2', 'A.kingdomOfficer']],
        'createQualOpenAttemptCheck' => ['status' => 404, 'correct' => 'A.member', 'also' => ['A.member2', 'A.kingdomOfficer']],
        // RT-15: qual_question / qual_set are parentless facts and answer 404 on any refusal.
        'createQualQuestionDuplicate' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-15'],
        'createQualQuestionStatsReset' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-15'],
        'deleteQualQuestionReports' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-15'],
        'getQualQuestion' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-15'],
        'listQualQuestionReports' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-15'],
        'updateQualQuestion' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-15'],
        'deleteQualSet' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-15'],
        'deleteQualSetQuestion' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-15'],
        'getQualSetExportTxt' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-15'],
        'publishQualSet' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-15'],
        'setQualSetQuestion' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-15'],
        'updateQualSet' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-15'],
        'deleteSurveyImage' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'createSurveyQuestion' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'deleteSurveyPage' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'setSurveyQuestionOrder' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'updateSurveyPage' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'deleteSurveyQuestion' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'duplicateSurveyQuestion' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'moveSurveyQuestion' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'setSurveyQuestionOptions' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        'updateSurveyQuestion' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true],
        // RT-27: the subject is a parentless fact on a public row, so a refusal is 404 although the row visibly exists.
        'setParkActive' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-27'],
        'setPlayerSuspension' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-27'],
        'createRecommendationClusterResolution' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'also' => ['A.member'], 'down' => true, 'rt' => 'RT-27'],
        // RT-27 and RT-29: a park officer may move a player of ANY kingdom into their own park ('swap' => 'allow').
        'movePlayer' => ['status' => 404, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true, 'swap' => 'allow', 'rt' => 'RT-27, RT-29'],
        'deleteAttendanceLink' => ['status' => 404, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'deleteRecommendationSecond' => ['status' => 404, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],
        'updateRecommendationSecond' => ['status' => 404, 'correct' => 'A.parkOfficer', 'also' => ['A.member'], 'down' => true],

        // --- `domain`: the policy only needs an actor; the domain answers (real handler) ------------------------
        'createSurveyCreditReconciliation' => ['status' => 403, 'correct' => 'A.kingdomOfficer'],
        'deleteSurveyCredit' => ['status' => 403, 'correct' => 'A.kingdomOfficer'],
        'setSurveyCredit' => ['status' => 403, 'correct' => 'A.kingdomOfficer'],
        'getSurveyCredit' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'real' => true, 'rt' => 'RT-15'],
        // RT-23: the recommendation's author or recipient may dismiss it.
        'deleteRecommendation' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'rt' => 'RT-23', 'fresh' => ['path' => ['recommendation_id' => 'recommendation']]],
        'deleteRecommendationSnooze' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'fresh' => ['path' => ['recommendation_id' => 'recommendation']]],
        'passRecommendationToLocal' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'fresh' => ['path' => ['recommendation_id' => 'recommendation']],
            'shape' => ['body' => ['passed' => true]]],
        // A dismissed recommendation is hidden from whoever may not restore it: 404, not 403.
        'restoreRecommendation' => ['status' => 404, 'correct' => 'A.kingdomOfficer', 'fresh' => ['path' => ['recommendation_id' => 'dismissed_recommendation']]],
        // A snooze is pinned to a Crown: the kingdom's seated Monarch (with no scope, the recipient's park has none: 409).
        'setRecommendationSnooze' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'fresh' => ['path' => ['recommendation_id' => 'recommendation']],
            'shape' => ['body' => ['kingdom_id' => '@kingdom']]],
        'setRecommendationVisibility' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'fresh' => ['path' => ['recommendation_id' => 'recommendation']],
            'shape' => ['body' => ['monarchy_only' => true]]],
        // Only the recommender may change the reason. RT-44: an empty PATCH answers 200 to whoever may see the row (testRt44).
        'updateRecommendation' => ['status' => 403, 'correct' => 'A.author', 'fresh' => ['path' => ['recommendation_id' => 'recommendation']],
            'shape' => ['body' => ['reason' => 'H02 reason']], 'rt' => 'RT-44'],
        // RT-1, RT-2, RT-5: bonus credit reads.
        'getBonusCreditCategoryAllowance' => ['status' => 403, 'correct' => 'A.parkOfficer', 'real' => true, 'rt' => 'RT-1, RT-2, RT-5'],
        'listBonusCreditCategoryCredits' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'real' => true, 'rt' => 'RT-2, RT-5'],
        'getKingdomBonusCreditOutsideSetting' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'real' => true, 'rt' => 'RT-5'],
        'listKingdomBonusCreditGranters' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'real' => true, 'rt' => 'RT-5'],
        'listBonusCreditCategories' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'real' => true, 'rt' => 'RT-5'],

        // --- W-22 bonus credit writes (RT-21, RT-25, RT-30 .. RT-34) and W-25 ----------------------------------
        'createBonusCreditCategory' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'ok' => 201, 'rt' => 'RT-33'],
        'archiveBonusCreditCategory' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'rt' => 'RT-33, RT-34', 'fresh' => ['path' => ['bonus_credit_category_id' => 'bonus_category']]],
        'restoreBonusCreditCategory' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'rt' => 'RT-33, RT-34', 'fresh' => ['path' => ['bonus_credit_category_id' => 'archived_category']]],
        // A kingdom adopts only an Amtgard-wide (`ork`) category; its own kingdom category is 404 to its officer.
        'setKingdomBonusCreditAdoption' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'rt' => 'RT-33, RT-34', 'fresh' => ['path' => ['bonus_credit_category_id' => 'ork_category']]],
        'deleteKingdomBonusCreditAdoption' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'rt' => 'RT-33, RT-34', 'fresh' => ['path' => ['bonus_credit_category_id' => 'adopted_ork_category']]],
        'setKingdomBonusCreditOutsideSetting' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'rt' => 'RT-33', 'shape' => ['body' => ['accepts_outside' => true]]],
        'createKingdomBonusCreditGranter' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'ok' => 201, 'rt' => 'RT-33, RT-34', 'shape' => ['body' => ['player_id' => '@member2']]],
        // RT-33: kingdom(create) over a parent-bound fact, so a masked admin gets insufficient_scope here, not forbidden.
        'deleteKingdomBonusCreditGranter' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'also' => ['A.parkOfficer'], 'down' => true, 'rt' => 'RT-33'],
        // RT-21: from a park host a credit may go to any player of the credit's kingdom family. RT-30: also to oneself.
        'createPlayerBonusCredit' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'ok' => 201, 'rt' => 'RT-21, RT-22, RT-30, RT-31, RT-33, RT-34'],
        // RT-25, RT-32: the giver may edit (also move between classes) or revoke indefinitely.
        'updateBonusCredit' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'rt' => 'RT-25, RT-31, RT-32, RT-33, RT-34', 'fresh' => ['path' => ['bonus_credit_id' => 'bonus_credit']],
            'shape' => ['body' => ['class_id' => 2]]],
        'deleteBonusCredit' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'rt' => 'RT-25, RT-33, RT-34', 'fresh' => ['path' => ['bonus_credit_id' => 'bonus_credit']]],
        'deleteMyNotification' => ['status' => 404, 'correct' => 'A.member', 'also' => ['A.member2', 'A.kingdomOfficer']],

        // --- request shapes for policy-only routes (the POLICIES row still applies) -----------------------------
        // A kingdom-level item: its park officer holds nothing over it.
        'createCalendarItem' => ['shape' => ['body' => ['park_id' => null]]],
        'reorderCourtLines' => ['shape' => ['body' => ['order' => [['type' => 'line', 'id' => '@court_line']]]]],

        // --- handler-time gates on `authenticated` routes (Context::authorize in the handler; real handler) ------
        'createEvent' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'gate' => true, 'shape' => ['body' => ['kingdom_id' => '@kingdom']]],
        'createSurvey' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'gate' => true],
        'listSurveys' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'real' => true, 'gate' => true, 'shape' => ['query' => ['scope_type' => 'kingdom', 'scope_id' => '@kingdom']]],
        'getSurveyDefinition' => ['status' => 403, 'correct' => 'A.kingdomOfficer', 'real' => true, 'gate' => true, 'shape' => ['query' => ['preview' => 'true']], 'rt' => 'RT-15'],
    ];

    /**
     * Every kind of ApiFacts::child_scope => how to prove "B's child under A's parent is 404" against the policy engine
     * directly (a synthetic leaf: policy name, its argument, the fact field, the parent path parameter, the actor that
     * passes on side A). Route-driven cases come from the matrix as well; this table makes the rule hold for every kind,
     * including kinds no compiled route uses yet. A new kind without a row fails testChildScopeKindsAreAllProbed.
     */
    private const CHILD_KINDS = [
        'milestone' => ['self', 'player', 'player_id', 'member', 'A.member'],
        'park_day' => ['park', 'id', 'park_id', 'park', 'A.parkOfficer'],
        'unit_member' => ['unit', 'id', 'unit_id', 'unit', 'A.unitOwner'],
        'grant' => ['kingdom', 'id', 'kingdom_id', 'kingdom', 'A.kingdomOfficer', 'kingdom_grant'],
        'schedule_item' => ['event', 'id', 'event_id', 'event', 'A.kingdomOfficer'],
        'event_staff' => ['event', 'id', 'event_id', 'event', 'A.kingdomOfficer'],
        'rec_second' => ['self', 'player', 'author_id', 'author', 'A.author'],
        'attendance_link' => ['park', 'id', 'park_id', 'park', 'A.parkOfficer'],
        'survey_page' => ['survey.manage', 'survey', 'survey_id', 'survey', 'A.kingdomOfficer'],
        'survey_question' => ['survey.manage', 'survey', 'survey_id', 'survey', 'A.kingdomOfficer'],
        'survey_image' => ['survey.manage', 'survey', 'survey_id', 'survey', 'A.kingdomOfficer'],
        'kingdom_award' => ['kingdom', 'id', 'kingdom_id', 'kingdom', 'A.kingdomOfficer'],
        'bonus_category' => ['kingdom', 'id', 'kingdom_id', 'kingdom', 'A.kingdomOfficer'],
        'notification' => ['self', 'player', 'player_id', 'member', 'A.member'],
        'bonus_granter' => ['kingdom', 'id', 'kingdom_id', 'kingdom', 'A.kingdomOfficer'],
    ];

    /** Request parameter or property name => fixture side key (RouteSampler's id map for that side). */
    private const IDS = [
        'player_id' => 'member', 'park_id' => 'park', 'kingdom_id' => 'kingdom', 'unit_id' => 'unit', 'event_id' => 'event',
        'occurrence_id' => 'occurrence', 'court_id' => 'court', 'line_id' => 'court_line', 'court_note_id' => 'court_note',
        'artisan_id' => 'court_artisan', 'survey_id' => 'survey', 'survey_page_id' => 'survey_page', 'survey_question_id' => 'survey_question',
        'survey_image_id' => 'survey_image', 'qual_question_id' => 'qual_question', 'qual_set_id' => 'qual_set', 'qual_attempt_id' => 'qual_attempt',
        'qual_open_attempt_id' => 'qual_open_attempt', 'recommendation_id' => 'recommendation', 'second_id' => 'rec_second',
        'milestone_id' => 'milestone', 'park_day_id' => 'park_day', 'kingdom_award_id' => 'kingdom_award', 'attendance_link_id' => 'attendance_link',
        'calendar_item_id' => 'calendar_item', 'note_id' => 'note', 'dues_id' => 'dues', 'player_award_id' => 'award_row',
        'attendance_id' => 'attendance', 'staff_id' => 'event_staff', 'schedule_item_id' => 'schedule_item',
        'bonus_credit_category_id' => 'bonus_category', 'bonus_credit_id' => 'bonus_credit', 'notification_id' => 'notification',
        'granter_id' => 'bonus_granter', 'unit_member_id' => 'unit_member', 'recipient_id' => 'member', 'given_by_id' => 'member',
        'from_player_id' => 'member2', 'into_unit_id' => 'unit2', 'into_park_id' => 'park2', 'source_event_id' => 'event',
        'source_kingdom_id' => 'kingdom', 'source_park_id' => 'park', 'source_player_id' => 'member', 'source_unit_id' => 'unit',
        'source_occurrence_id' => 'occurrence', 'parent_kingdom_id' => 'kingdom', 'grantor_id' => 'kingdom',
    ];

    /** List-valued properties => the side key of their one item. */
    private const LISTS = [
        'recommendation_ids' => 'recommendation', 'survey_page_ids' => 'survey_page', 'survey_question_ids' => 'survey_question',
        'qual_question_ids' => 'qual_question',
    ];

    /** `*_type` enums prefer the kingdom (the officer the matrix expects is the kingdom officer). */
    private const SCOPE_PREFERENCE = ['kingdom', 'park', 'event', 'unit', 'ork'];

    private static ?TwoKingdomFixture $world = null;
    private static ?PDO $worldPdo = null;
    /** @var list<string> Idempotency-Keys sent through a stub handler (their stored records are removed) */
    private array $sentKeys = [];
    /** @var list<array> policy denials of the last send() (PolicyEngine's authz.denied_burst rows) */
    private array $denials = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!ork3_test_db_available()) {
            return;
        }
        self::$worldPdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        self::$world = new TwoKingdomFixture(self::$worldPdo);
    }

    public static function tearDownAfterClass(): void
    {
        self::$world?->cleanup();
        self::$world = null;
        self::$worldPdo = null;
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$world === null) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->sentKeys = [];
        // Every refusal the POLICY makes is recorded here (instead of the burst audit), so a test can tell a policy
        // refusal from one the handler or the domain made.
        $this->kernelOverrides['engine'] = (new PolicyEngine(new PolicyRegistry()))->onDenied(function ($d, $p, $r): void {
            $this->denials[] = PolicyEngine::denialAuditRow($d, $p, $r);
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ($this->sentKeys as $key) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $key)]);
            }
        }
        parent::tearDown();
    }

    // ===================================================================================================== tables

    public function testEveryPolicyNameHasAnExpectation(): void
    {
        $this->assertSame([], array_values(array_diff(PolicyRegistry::NAMES, array_keys(self::POLICIES))), 'a policy name without a row in POLICIES');
        $this->assertSame([], array_values(array_diff(array_keys(self::POLICIES), PolicyRegistry::NAMES)), 'a POLICIES row for a policy that no longer exists');
    }

    /** Every domain, fact-reference and combinator route has an OPS row; no OPS row names a route that is gone. */
    public function testEveryPerOperationRouteIsListed(): void
    {
        $compiled = [];
        $missing = [];
        foreach (self::compiledOps() as $op) {
            $compiled[] = $op['id'];
            if (self::needsOwnRow($op['policy']) && !isset(self::OPS[$op['id']])) {
                $missing[] = $op['id'];
            }
        }
        $this->assertSame([], $missing, 'routes whose policy is domain, uses a fact reference or combines policies need an OPS row');
        $stale = array_values(array_diff(array_keys(self::OPS), $compiled));
        $this->assertSame([], $stale, 'OPS rows for operations that are not compiled');
    }

    /** The kinds of ApiFacts::child_scope, read from its source, are exactly the probed kinds. */
    public function testChildScopeKindsAreAllProbed(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 4) . '/system/lib/ork3/class.ApiFacts.php');
        $this->assertSame(1, preg_match('/function child_scope\b.*?\$sql = match \(\$kind\) \{(.*?)default =>/s', $src, $m), 'child_scope match not found');
        preg_match_all("/^\s*'([a-z_]+)' =>/m", $m[1], $kinds);
        $this->assertEqualsCanonicalizing($kinds[1], array_keys(self::CHILD_KINDS), 'every ApiFacts::child_scope kind needs a CHILD_KINDS probe');
    }

    // ===================================================================================================== matrix

    /** @return array<string,array{string}> every compiled operation whose policy is not plain `public` or `key` */
    public static function routeProvider(): array
    {
        $out = [];
        foreach (self::compiledOps() as $op) {
            $name = $op['policy']['name'] ?? null;
            if ($name !== 'public' && $name !== 'key') {
                $out[$op['id']] = [$op['id']];
            }
        }
        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routeProvider')]
    public function testRouteMatrix(string $opId): void
    {
        $op = $this->compiledRoute($opId);
        $exp = $this->expectationFor($op);
        $isDomain = ($op['policy']['name'] ?? '') === 'domain' || $exp['gate'];
        // A domain route's refusal is the domain's; a handler-time gate (`gate`) is a policy check run by the handler.
        $by = ($op['policy']['name'] ?? '') === 'domain' ? 'handler' : 'policy';
        $req = $this->shapeOn($op, 'A', $exp);
        $before = $req['write'] ? self::$world->fingerprint() : null;

        // 1. foreign actors, through the real handler (the stub when the policy refuses nobody)
        foreach (self::FOREIGN as $who) {
            if ($exp['status'] === null) {
                $this->assertReached($this->send($op, $req, $who, true), "$opId: the policy must not refuse $who");
                continue;
            }
            $this->assertRefused($this->send($op, $req, $who, false), $exp['status'], "$opId as $who", $by);
        }
        // 3. same-side actors the policy must not admit
        foreach ($exp['also'] as $who) {
            $this->assertRefused($this->send($op, $req, $who, false), $exp['status'], "$opId as $who (same side)", $by);
        }
        if ($before !== null && $exp['status'] !== null) {
            $this->assertSame($before, self::$world->fingerprint(), "$opId: a refused write changed rows");
        }

        // 2. the correct actor
        if ($exp['correct'] !== null) {
            if ($exp['real']) {
                $r = $this->send($op, $req, $exp['correct'], false);
                $this->assertTrue($r->status >= 200 && $r->status < 300, "$opId as {$exp['correct']}: expected 2xx, got {$r->status} " . $r->body);
            } elseif (!$isDomain) {
                $this->assertReached($this->send($op, $req, $exp['correct'], true), "$opId as {$exp['correct']} (correct actor)");
            }
        }

        // 4. principality: the parent kingdom's officer passes on the principality's objects
        if ($exp['down']) {
            $this->assertReached($this->send($op, $this->shapeOn($op, 'P', $exp), 'A.kingdomOfficer', true), "$opId: A's kingdom officer on principality P");
        }

        // 5. object references: B's id where A's belongs is 404 for the correct actor (stub: nothing runs)
        if ($exp['correct'] !== null && !$isDomain) {
            foreach (self::factIds($op['policy']) as [$src, $name]) {
                $over = [$src => [$name => $this->sideValue($op, 'B', $src, $name)]];
                $r = $this->send($op, $this->shapeOn($op, 'A', $exp, $over), $exp['correct'], true);
                if ($exp['swap'] === 'allow') {
                    $this->assertReached($r, "$opId: side B's $src.$name for {$exp['correct']} (ruling {$exp['rt']})");
                } else {
                    $this->assertRefused($r, 404, "$opId: side B's $src.$name under side A for {$exp['correct']}", 'policy');
                }
            }
        }
    }

    /**
     * Every ApiFacts::child_scope kind, against the engine directly: side B's child under side A's parent is 404 for
     * the actor who passes on side A, and side A's own child passes. Covers kinds no compiled route uses yet.
     */
    public function testChildIdOfAnotherKingdomUnderAValidParentIs404(): void
    {
        $engine = new PolicyEngine(new PolicyRegistry());
        foreach (self::CHILD_KINDS as $kind => $probe) {
            [$policy, $arg, $field, $parentKey, $who] = $probe;
            $childKey = $probe[5] ?? $kind;
            $leaf = ['name' => $policy, $arg => ['fact' => $kind, 'id' => 'path.child', 'field' => $field, 'parent' => 'path.parent']];
            if (in_array($policy, ['park', 'kingdom', 'event', 'unit'], true)) {
                $leaf['role'] = 'edit';
            }
            $A = self::$world->sides['A'];
            $B = self::$world->sides['B'];
            $this->assertNull($this->decide($engine, $leaf, $who, ['parent' => $A[$parentKey], 'child' => $A[$childKey]]), "$kind: A's own child must pass for $who");
            $this->assertSame(404, $this->decide($engine, $leaf, $who, ['parent' => $A[$parentKey], 'child' => $B[$childKey]]), "$kind: B's child under A's parent");
            $this->assertSame(404, $this->decide($engine, $leaf, $who, ['parent' => $A[$parentKey], 'child' => 2147000000]), "$kind: unknown child");
        }
    }

    /** A refused authenticated actor is counted in `authz.denied_burst` (the aggregate ApiAudit writes); no actor, no count. */
    public function testRefusedActorIncrementsDeniedBurst(): void
    {
        $now = time();
        $store = new H02AuditStore();
        $audit = new ApiAudit($store, static function () use (&$now): int {
            return $now;
        });
        $rows = [];
        $engine = (new PolicyEngine(new PolicyRegistry()))->onDenied(static function ($d, $p, $r) use ($audit, &$rows): void {
            $rows[] = $row = PolicyEngine::denialAuditRow($d, $p, $r);
            $audit->write_event('authz.denied_burst', $row);
        });
        $this->kernelOverrides['engine'] = $engine;
        $A = self::$world->sides['A'];
        $who = self::$world->sides['B']['kingdomOfficer'];
        $key = ['key_type' => 'secret', 'scopes' => ['org:write'], 'owner_mundane_id' => self::$world->admin];

        $this->assertSame(403, $this->call('GET', "/v2/kingdoms/{$A['kingdom']}/configuration", ['key' => $key, 'actor' => $who])->status);
        $this->assertSame(404, $this->call('PUT', "/v2/parks/{$A['park']}/active", ['key' => $key, 'actor' => $who, 'body' => ['active' => true]])->status);
        $this->assertSame(401, $this->call('GET', "/v2/kingdoms/{$A['kingdom']}/configuration", ['key' => $key])->status);
        $this->assertCount(2, $rows, 'two refusals of an actor, none for the request without one');
        $this->assertSame([$who, $who], array_column($rows, 'actor_mundane_id'));
        $this->assertSame(['listKingdomConfiguration', 'setParkActive'], array_column($rows, 'operation'));
        $this->assertSame([403, 404], array_column($rows, 'status'));
        $this->assertSame("actor:$who", $rows[0]['bucket']);

        $now += 120;
        $marker = 'h02-' . bin2hex(random_bytes(4));
        try {
            $this->assertSame(1, $audit->flush_pending(), 'one aggregate (same key, same actor bucket)');
            $st = $this->pdo->prepare('SELECT detail FROM ' . DB_PREFIX . "api_audit WHERE event = 'authz.denied_burst' AND actor_mundane_id = ? ORDER BY api_audit_id DESC LIMIT 1");
            $st->execute([$who]);
            $detail = json_decode((string) $st->fetchColumn(), true);
            $this->assertSame(2, $detail['count'] ?? null, 'the burst counts both refusals');
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . "api_audit WHERE event = 'authz.denied_burst' AND actor_mundane_id = ?")->execute([$who]);
        }
        unset($marker);
    }


    // ===================================================================================================== RT rulings
    // The plan's refusal table (RT-1 .. RT-45): deliberate exceptions and ruled statuses, asserted by operation id.
    // Documented only, each with its reason (a race or a limit is not a refusal this suite can provoke):
    //   RT-22, RT-31  two concurrent grants of a once-only credit may over-grant: closed for API-vs-API by a named lock
    //                 (BonusCreditsWriteTest), still open when the website grants concurrently (no lock in BonusCredit).
    //   RT-36 (reuse) handing out another officer's live link never fires while PHP and the DB keep different clocks.
    //   RT-35, RT-37, RT-38 rate limits (per IP, per actor, per day; fail closed or open): RateLimitTest,
    //                 SelfRegistrationTest, AccountFlowsTest and GeocodeTest own the buckets; this suite asserts who is
    //                 admitted at all.
    //   RT-41 (caches) the website option lists and the GET /awards HTTP cache expire on their own (20 min, 1 h).
    //   RT-42         CLI jobs, not routes: asserted only as "no route reaches ApiDataJobs".
    //   RT-43 (usage) the no-key usage bucket for respondent calls: UsageRecorder's tests (CL-P3D); here the flag set.

    /** RT-1, RT-2, RT-3, RT-4, RT-5: bonus credit reads (website parity). */
    public function testRt01To05BonusCreditReads(): void
    {
        $A = self::$world->sides['A'];
        $B = self::$world->sides['B'];
        $unknown = 2147000000;
        // RT-1: any park officer of the DEFINING kingdom reads any player's holdings, even a player of another kingdom.
        $this->assertSame(200, $this->api('GET', "/v2/bonus-credit-categories/{$A['bonus_category']}/allowance", 'A.parkOfficer', 'credits:read', ['query' => ['player_id' => (string) $B['member']]])->status);
        // RT-2: an unknown category is 404 before authority; an existing one the caller may not read is 403.
        foreach (["/v2/bonus-credit-categories/%d/allowance", "/v2/bonus-credit-categories/%d/credits"] as $path) {
            $q = ['query' => ['player_id' => (string) $A['member']]];
            $this->assertSame(404, $this->api('GET', sprintf($path, $unknown), 'B.kingdomOfficer', 'credits:read', $q)->status, $path);
            $this->assertSame(403, $this->api('GET', sprintf($path, $A['bonus_category']), 'B.kingdomOfficer', 'credits:read', $q)->status, $path);
        }
        // RT-3: a granter of ONE category (A.author, no grant) reaches every category of the kingdom from its host page.
        $host = ['query' => ['kingdom_id' => (string) $A['kingdom']]];
        $this->assertSame(200, $this->api('GET', "/v2/bonus-credit-categories/{$A['bonus_category2']}/credits", 'A.author', 'credits:read', $host)->status);
        $this->assertSame(403, $this->api('GET', "/v2/bonus-credit-categories/{$A['bonus_category2']}/credits", 'A.member', 'credits:read', $host)->status);
        // RT-4: policy `admin` with scope credits:read: an ORK admin passes without admin:read.
        $op = $this->compiledRoute('listBonusCreditCategoryAdoptions');
        $this->assertSame(['credits:read', ['name' => 'admin']], [$op['scope'], $op['policy']]);
        $req = ['method' => 'GET', 'path' => "/v2/bonus-credit-categories/{$A['bonus_category']}/adoptions", 'query' => [], 'body' => null, 'headers' => [], 'write' => false];
        $this->assertReached($this->send($op, $req, 'admin', true, $this->key(['credits:read'])), 'RT-4 admin without admin:read');
        $this->assertRefused($this->send($op, $req, 'A.kingdomOfficer', false), 403, 'RT-4 a kingdom officer', 'policy');
        // RT-5: existence is checked after the gate: a refused caller gets 403 for a missing kingdom or player; an admin 404.
        foreach (["/v2/kingdoms/$unknown/bonus-credit-outside-setting", "/v2/kingdoms/$unknown/bonus-credit-granters"] as $path) {
            $this->assertSame(403, $this->api('GET', $path, 'B.member', 'credits:read')->status, $path);
            $this->assertSame(404, $this->api('GET', $path, 'admin', 'credits:read')->status, $path);
        }
        // A missing player, from a host page (without one, the domain needs the player's park and refuses everyone 403).
        $path = "/v2/bonus-credit-categories/{$A['bonus_category']}/allowance";
        $q = ['query' => ['player_id' => (string) $unknown, 'scope_type' => 'kingdom', 'scope_id' => (string) $A['kingdom']]];
        $this->assertSame(403, $this->api('GET', $path, 'B.kingdomOfficer', 'credits:read', $q)->status);
        $this->assertSame(404, $this->api('GET', $path, 'admin', 'credits:read', $q)->status);
        // RT-5 (H-02 finding 2, accepted): without a host page the domain judges authority from the player's park, so a
        // missing player is 403 for everyone, the admin and the defining kingdom's own officer included.
        $q = ['query' => ['player_id' => (string) $unknown]];
        foreach (['admin', 'A.kingdomOfficer', 'B.kingdomOfficer'] as $who) {
            $this->assertSame(403, $this->api('GET', $path, $who, 'credits:read', $q)->status, "RT-5 no host page, missing player, $who");
        }
    }

    /** RT-6: peers are ungated on a private kingdom. RT-7: a non-officer gets their own count there (mine_only). */
    public function testRt06Rt07PrivateKingdomRecommendations(): void
    {
        $q = self::$world->privateKingdom();
        $r = $this->api('GET', '/v2/recommendations/peers', 'B.member', 'recommendations:read', ['query' => ['player_id' => (string) $q['recipient'], 'kingdom_award_id' => (string) $q['kingdom_award']]]);
        $this->assertSame(200, $r->status, 'RT-6 ' . $r->body);
        $r = $this->api('GET', '/v2/recommendations/count', $q['member'], 'recommendations:read', ['query' => ['kingdom_id' => (string) $q['kingdom']]]);
        $this->assertSame(200, $r->status, 'RT-7 ' . $r->body);
        $this->assertTrue($this->json($r)['data']['mine_only'] ?? null, 'RT-7: mine_only');
    }

    /** RT-8: every kingdom's beltline report for any signed-in reports:read caller; one player's beltline is self_or_officer. */
    public function testRt08Beltline(): void
    {
        $A = self::$world->sides['A'];
        $this->assertSame('authenticated', $this->compiledRoute('getReportsBeltline')['policy']['name']);
        $this->assertSame(200, $this->api('GET', '/v2/reports/beltline', 'B.member', 'reports:read', ['query' => ['kingdom_id' => (string) $A['kingdom']]])->status);
        $this->assertSame('self_or_officer', $this->compiledRoute('getPlayerBeltline')['policy']['name']);
        $this->assertSame(403, $this->api('GET', "/v2/players/{$A['member']}/beltline", 'B.member', 'players:sensitive')->status);
    }

    /** RT-9: officer lists and the directory are public or key; one player's officer roles are self_or_officer. */
    public function testRt09OfficerLists(): void
    {
        $A = self::$world->sides['A'];
        foreach (['listKingdomOfficers' => 'public', 'listParkOfficers' => 'public', 'listReportsOfficerDirectory' => 'key', 'listPlayerOfficerRoles' => 'self_or_officer'] as $id => $policy) {
            $this->assertSame($policy, $this->compiledRoute($id)['policy']['name'], $id);
        }
        $this->assertSame(200, $this->call('GET', "/v2/kingdoms/{$A['kingdom']}/officers")->status);
        $this->assertSame(403, $this->api('GET', "/v2/players/{$A['member']}/officer-roles", 'B.member', 'players:sensitive')->status);
    }

    /** RT-10: listPlayerAwards lists revoked rows still held by the player (parity). */
    public function testRt10RevokedAwardsAreListed(): void
    {
        $A = self::$world->sides['A'];
        $r = $this->call('GET', "/v2/players/{$A['member']}/awards", ['key' => $this->key(['players:read'])]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertContains($A['revoked_award'], array_column($this->json($r)['data'], 'player_award_id'));
    }

    /** RT-11: /recap/* is public (it names draft events in its top and milestone lists; accepted, not asserted here). */
    public function testRt11RecapIsPublic(): void
    {
        $seen = 0;
        foreach (self::compiledOps() as $op) {
            if (str_starts_with(self::sampler()->template($op['id'])[1], '/v2/recap')) {
                $this->assertSame(['name' => 'public'], $op['policy'], $op['id']);
                $seen++;
            }
        }
        $this->assertGreaterThan(0, $seen);
    }

    /** RT-12: the population registry answers any signed-in caller for any existing kingdom. */
    public function testRt12PopulationRegistryAnyKingdom(): void
    {
        $A = self::$world->sides['A'];
        $r = $this->api('GET', '/v2/reports/population/registry', 'B.member', 'explorers:run', ['query' => ['scope_type' => 'kingdom', 'scope_id' => (string) $A['kingdom']]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('authenticated', $this->compiledRoute('queryReportsPopulation')['policy']['name']);
    }

    /** RT-13: an admin whose key lacks admin:read still sees a draft event; another kingdom's officer gets 404. */
    public function testRt13AdminSeesDraftsWithoutAdminRead(): void
    {
        $A = self::$world->sides['A'];
        $path = "/v2/events/{$A['draft_event']}";
        $this->assertSame(200, $this->api('GET', $path, 'admin', 'events:read')->status);
        $this->assertSame(200, $this->api('GET', $path, 'A.kingdomOfficer', 'events:read')->status);
        $this->assertSame(404, $this->api('GET', $path, 'B.kingdomOfficer', 'events:read')->status);
    }

    /**
     * RT-14: a mismatched event and occurrence is 404 even for a refused caller; every event-scoped write answers 404 to
     * a refused caller of a draft they may not see (policy routes and the self RSVP routes alike), and so does
     * POST /events with a hidden copy_from.
     */
    public function testRt14EventPairsAndDrafts(): void
    {
        $A = self::$world->sides['A'];
        $B = self::$world->sides['B'];
        $op = $this->compiledRoute('updateEventOccurrence');
        $pair = fn (int $occurrence): array => $this->shapeOn($op, 'A', ['shape' => ['path' => ['occurrence_id' => $occurrence]]]);
        $this->assertRefused($this->send($op, $pair($B['occurrence']), 'B.kingdomOfficer', false), 404, 'pair, refused caller', 'policy');
        $this->assertRefused($this->send($op, $pair($B['occurrence']), 'A.kingdomOfficer', false), 404, 'pair, A officer', 'policy');
        $this->assertRefused($this->send($op, $pair($A['occurrence']), 'B.kingdomOfficer', false), 403, 'published, refused caller', 'policy');

        $checked = [];
        foreach (self::compiledOps() as $op) {
            $props = $op['params']['properties'] ?? [];
            $name = $op['policy']['name'] ?? 'tree';
            if ((!isset($props['event_id']) && !isset($props['occurrence_id'])) || in_array($name, ['public', 'key', 'domain'], true)) {
                continue;
            }
            $exp = $this->expectationFor($op);
            $req = $this->shapeOn($op, 'A', $exp, ['path' => array_intersect_key(['event_id' => $A['draft_event'], 'occurrence_id' => $A['draft_occurrence']], $props)]);
            $before = $req['write'] ? self::$world->fingerprint() : null;
            foreach (self::FOREIGN as $who) {
                $this->assertRefused($this->send($op, $req, $who, false), 404, "{$op['id']} on a draft as $who");
            }
            if ($before !== null) {
                $this->assertSame($before, self::$world->fingerprint(), "{$op['id']}: a refused write on a draft changed rows");
            }
            if ($name !== 'authenticated' && self::factIds($op['policy']) === []) {
                $this->assertReached($this->send($op, $req, 'A.kingdomOfficer', true), "{$op['id']} on a draft as its manager");
            }
            $checked[] = $op['id'];
        }
        $this->assertContains('setMyEventOccurrenceRsvp', $checked, 'the self RSVP routes are among them');

        // POST /events copying a draft the caller may not see: 404, nothing created.
        $op = $this->compiledRoute('createEvent');
        $copy = ['event_id' => $A['draft_event'], 'start' => '2027-07-01T10:00:00', 'end' => '2027-07-02T16:00:00'];
        $req = $this->shapeOn($op, 'B', ['shape' => ['body' => ['kingdom_id' => $B['kingdom'], 'copy_from' => $copy]]]);
        $before = self::$world->fingerprint();
        $r = $this->send($op, $req, 'B.kingdomOfficer', false);
        $this->assertSame(404, $r->status, (string) $r->body);
        $this->assertSame($before, self::$world->fingerprint());
    }

    /** RT-15: a survey path reference is 403 for an existing (draft) survey and 404 for an unknown one. */
    public function testRt15SurveyReferences(): void
    {
        $A = self::$world->sides['A'];
        $unknown = 2147000000;
        foreach (['/v2/surveys/%d' => 'surveys:read', '/v2/surveys/%d/credit' => 'surveys:read'] as $path => $scope) {
            $this->assertSame(403, $this->api('GET', sprintf($path, $A['survey']), 'B.kingdomOfficer', $scope)->status, $path);
            $this->assertSame(404, $this->api('GET', sprintf($path, $unknown), 'B.kingdomOfficer', $scope)->status, $path);
        }
        $r = $this->api('GET', "/v2/surveys/{$A['survey']}/definition", 'B.kingdomOfficer', 'surveys:respond', ['query' => ['preview' => 'true']]);
        $this->assertSame(403, $r->status, (string) $r->body);
        // qual_question and qual_set: parentless facts, 404 on any refusal
        $this->assertSame(404, $this->api('GET', "/v2/qual-questions/{$A['qual_question']}", 'B.kingdomOfficer', 'qualtests:manage')->status);
    }

    /** RT-16: a non-manager gets 404 for an unknown kingdom_id and 403 for a real one (the any[...] branches); self passes. */
    public function testRt16PlayerQualResults(): void
    {
        $A = self::$world->sides['A'];
        foreach (['listPlayerQualResults', 'listPlayerQualAttempts'] as $id) {
            $op = $this->compiledRoute($id);
            $req = fn (int $kingdom): array => $this->shapeOn($op, 'A', ['shape' => ['query' => ['kingdom_id' => (string) $kingdom]]]);
            $this->assertRefused($this->send($op, $req(2147000000), 'B.member', false), 404, "$id unknown kingdom", 'policy');
            $this->assertRefused($this->send($op, $req($A['kingdom']), 'B.member', false), 403, "$id real kingdom", 'policy');
            $this->assertReached($this->send($op, $req(2147000000), 'A.member', true), "$id self, unknown kingdom");
        }
    }

    /** RT-17: listCourts with no scope is 404 from the policy. */
    public function testRt17CourtsWithoutScope(): void
    {
        $op = $this->compiledRoute('listCourts');
        $req = ['method' => 'GET', 'path' => '/v2/courts', 'query' => [], 'body' => null, 'headers' => [], 'write' => false];
        $this->assertRefused($this->send($op, $req, 'A.kingdomOfficer', false), 404, 'RT-17', 'policy');
    }

    /** RT-18: listAttendanceLinks gives a stranger 404 for a real park (stricter than the domain). */
    public function testRt18AttendanceLinksStranger(): void
    {
        $A = self::$world->sides['A'];
        $op = $this->compiledRoute('listAttendanceLinks');
        $req = $this->shapeOn($op, 'A', ['shape' => ['query' => ['scope_type' => 'park', 'scope_id' => (string) $A['park'], 'event_id' => null, 'occurrence_id' => null]]]);
        $this->assertRefused($this->send($op, $req, 'B.member', false), 404, 'RT-18', 'policy');
        $this->assertReached($this->send($op, $req, 'A.parkOfficer', true), 'RT-18 the park officer');
    }

    /** RT-19: every `admin` route needs its admin:* scope, so an admin on a key without it gets 403 insufficient_scope. */
    public function testRt19AdminRoutesNeedTheirScope(): void
    {
        $nonAdminScope = [];
        foreach (self::compiledOps() as $op) {
            if (!in_array('admin', self::leafNames($op['policy']), true)) {
                continue;
            }
            if (!str_starts_with((string) $op['scope'], 'admin:')) {
                $nonAdminScope[] = $op['id'];
                continue;
            }
            $req = $this->shapeOn($op, 'A', $this->expectationFor($op));
            $r = $this->send($op, $req, 'admin', true, $this->key(['players:read']));
            $this->assertSame(403, $r->status, "{$op['id']}: " . $r->body);
            $this->assertSame('insufficient_scope', $this->json($r)['code'] ?? null, $op['id']);
        }
        // RT-4 is the one admin route on a non-admin scope.
        $this->assertSame(['listBonusCreditCategoryAdoptions'], $nonAdminScope);
    }

    /** RT-20: only admin routes keep the domain's memcached flush; the kingdom configuration write goes through set_configuration. */
    public function testRt20NoFlushOnNonAdminRoutes(): void
    {
        foreach (['createKingdom', 'setKingdomParent', 'setKingdomActive'] as $id) {
            $this->assertSame(['name' => 'admin'], $this->compiledRoute($id)['policy'], $id);
        }
        $op = $this->compiledRoute('updateKingdomConfiguration');
        $this->assertSame('kingdom', $op['policy']['name']);
        $m = new ReflectionMethod($op['handler'][0], $op['handler'][1]);
        $src = implode('', array_slice(file((string) $m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
        $this->assertStringContainsString('set_configuration', $src);
        $this->assertStringNotContainsStringIgnoringCase('flush', $src);
    }

    /**
     * RT-21: from a park host page a credit may go to a player of the credit's kingdom family (a principality player).
     * RT-25, RT-32: the giver (no grant at all) may still edit the credit they gave, move it between classes again and
     * again, and revoke it.
     */
    public function testRt21Rt25Rt32BonusCreditWrites(): void
    {
        $A = self::$world->sides['A'];
        $P = self::$world->sides['P'];
        $r = $this->api('POST', "/v2/players/{$P['member']}/bonus-credits", 'A.parkOfficer', 'credits:write', [
            'headers' => ['Idempotency-Key' => 'h02-' . bin2hex(random_bytes(8))],
            'body' => ['bonus_credit_category_id' => $A['bonus_category'], 'class_id' => 1, 'scope_type' => 'park', 'scope_id' => $A['park']],
        ]);
        $this->assertSame(201, $r->status, 'RT-21 ' . $r->body);
        $credit = self::$world->fx->insert('bonus_credit', ['mundane_id' => $A['member'], 'class_id' => 1, 'credits' => 1, 'credit_date' => '2026-03-01', 'category_id' => $A['bonus_category'], 'note' => '', 'granted_by' => $A['author'], 'granted_at' => '2026-03-01 10:00:00']);
        foreach ([2, 3, 1] as $class) {
            $r = $this->api('PATCH', "/v2/bonus-credits/$credit", 'A.author', 'credits:write', ['body' => ['class_id' => $class]]);
            $this->assertSame(200, $r->status, "RT-25/RT-32 class $class: " . $r->body);
            $this->assertSame($class, (int) self::$world->row('bonus_credit', 'bonus_credit_id', $credit)['class_id'], 'RT-32: the class moved');
        }
        $this->assertSame(403, $this->api('PATCH', "/v2/bonus-credits/$credit", 'A.member2', 'credits:write', ['body' => ['class_id' => 2]])->status, 'not the giver');
        $this->assertSame(204, $this->api('DELETE', "/v2/bonus-credits/$credit", 'A.author', 'credits:write')->status, 'RT-25 revoke');
        $this->assertNotNull(self::$world->row('bonus_credit', 'bonus_credit_id', $credit)['revoked_at']);
    }

    /** RT-30: an officer or a granter may grant a bonus credit to themself (website parity). */
    public function testRt30SelfGrant(): void
    {
        $A = self::$world->sides['A'];
        foreach (['A.kingdomOfficer', 'A.author'] as $who) {
            $me = $this->actorId($who);
            $r = $this->api('POST', "/v2/players/$me/bonus-credits", $who, 'credits:write', [
                'headers' => ['Idempotency-Key' => 'h02-' . bin2hex(random_bytes(8))],
                'body' => ['bonus_credit_category_id' => $A['bonus_category'], 'class_id' => 1],
            ]);
            $this->assertSame(201, $r->status, "RT-30 $who: " . $r->body);
            $row = self::$world->row('bonus_credit', 'bonus_credit_id', (int) $this->json($r)['data']['bonus_credit_id']);
            $this->assertSame([$me, $me], [(int) $row['mundane_id'], (int) $row['granted_by']], "RT-30 $who granted to themself");
        }
        // A plain member is no granter, so not even to themself.
        $r = $this->api('POST', "/v2/players/{$A['member2']}/bonus-credits", 'A.member2', 'credits:write', [
            'headers' => ['Idempotency-Key' => 'h02-' . bin2hex(random_bytes(8))],
            'body' => ['bonus_credit_category_id' => $A['bonus_category'], 'class_id' => 1],
        ]);
        $this->assertSame(403, $r->status, (string) $r->body);
    }

    /**
     * RT-33: an ORK admin on a key without admin:write is judged by real grants: 403 insufficient_scope on the granter
     * DELETE (policy kingdom(create)), 403 forbidden on the ten bonus `domain` writes. Category and credit ids are
     * enumerable there (404 unknown, 403 existing, as RT-2); the granter DELETE is parent-bound, so a refused caller gets
     * 403 for any granter id, and a grant naming an unknown category is 422 on body.bonus_credit_category_id.
     */
    public function testRt33MaskedAdminAndEnumerableIds(): void
    {
        $A = self::$world->sides['A'];
        $unknown = 2147000000;
        $domainWrites = [];
        foreach (self::compiledOps() as $op) {
            if (($op['policy']['name'] ?? '') === 'domain' && $op['scope'] === 'credits:write') {
                $domainWrites[$op['id']] = [$op, $this->shapeOn($op, 'A', $this->expectationFor($op))];
            }
        }
        $before = self::$world->fingerprint();
        $r = $this->api('DELETE', "/v2/kingdoms/{$A['kingdom']}/bonus-credit-granters/{$A['bonus_granter']}", 'admin', 'credits:write');
        $this->assertSame([403, 'insufficient_scope'], [$r->status, $this->json($r)['code'] ?? null], (string) $r->body);
        foreach ($domainWrites as [$op, $req]) {
            $r = $this->send($op, $req, 'admin', false, $this->key(['credits:write']));
            $this->assertSame([403, 'forbidden'], [$r->status, $this->json($r)['code'] ?? null], "{$op['id']} masked admin: " . $r->body);
        }
        $this->assertCount(10, $domainWrites, 'the ten bonus domain writes: ' . implode(', ', array_keys($domainWrites)));
        $this->assertSame($before, self::$world->fingerprint(), 'a masked admin changed rows');

        $who = 'B.kingdomOfficer';
        $this->assertSame(404, $this->api('POST', "/v2/bonus-credit-categories/$unknown/archive", $who, 'credits:write')->status);
        $this->assertSame(403, $this->api('POST', "/v2/bonus-credit-categories/{$A['bonus_category']}/archive", $who, 'credits:write')->status);
        $this->assertSame(404, $this->api('PATCH', "/v2/bonus-credits/$unknown", $who, 'credits:write', ['body' => ['class_id' => 2]])->status);
        $this->assertSame(403, $this->api('PATCH', "/v2/bonus-credits/{$A['bonus_credit']}", $who, 'credits:write', ['body' => ['class_id' => 2]])->status);
        $this->assertSame(403, $this->api('DELETE', "/v2/kingdoms/{$A['kingdom']}/bonus-credit-granters/$unknown", $who, 'credits:write')->status, 'parent-bound: no enumeration');
        $r = $this->api('POST', "/v2/players/{$A['member']}/bonus-credits", $who, 'credits:write', [
            'headers' => ['Idempotency-Key' => 'h02-' . bin2hex(random_bytes(8))], 'body' => ['bonus_credit_category_id' => $unknown, 'class_id' => 1],
        ]);
        $this->assertSame(422, $r->status, (string) $r->body);
        $this->assertSame('body.bonus_credit_category_id', $this->json($r)['errors'][0]['field'] ?? null);
    }

    /**
     * RT-34: a category a survey owns is system-only: 409 on grant, PATCH, archive, restore and granter add, with no
     * row changed; revoke stays open, and so do adopting and withdrawing an Amtgard-wide one (withdraw is 409 only while
     * the survey's credit is on in the kingdom: BonusCreditSourceGuardTest).
     */
    public function testRt34SourceOwnedCategories(): void
    {
        $A = self::$world->sides['A'];
        $src = self::$world->fx->insert('bonus_credit_category', ['scope_type' => 'kingdom', 'scope_id' => $A['kingdom'], 'name' => self::$world->tag . ' Survey credit', 'default_credits' => 1, 'repeatable' => 1, 'source_type' => 'survey', 'source_id' => $A['survey'], 'created_by' => $A['kingdomOfficer'], 'created_at' => '2026-01-01 10:00:00']);
        $credit = self::$world->fx->insert('bonus_credit', ['mundane_id' => $A['member'], 'class_id' => 1, 'credits' => 1, 'credit_date' => '2026-03-01', 'category_id' => $src, 'note' => '', 'granted_by' => $A['kingdomOfficer'], 'granted_at' => '2026-03-01 10:00:00']);
        $idem = fn (): array => ['Idempotency-Key' => 'h02-' . bin2hex(random_bytes(8))];
        $before = self::$world->fingerprint();
        foreach ([
            'grant' => ['POST', "/v2/players/{$A['member']}/bonus-credits", ['headers' => $idem(), 'body' => ['bonus_credit_category_id' => $src, 'class_id' => 1]]],
            'patch' => ['PATCH', "/v2/bonus-credits/$credit", ['body' => ['class_id' => 2]]],
            'archive' => ['POST', "/v2/bonus-credit-categories/$src/archive", []],
            'restore' => ['POST', "/v2/bonus-credit-categories/$src/restore", []],
            'granter add' => ['POST', "/v2/kingdoms/{$A['kingdom']}/bonus-credit-granters", ['headers' => $idem(), 'body' => ['player_id' => $A['member2'], 'bonus_credit_category_id' => $src]]],
        ] as $what => [$method, $path, $opts]) {
            $r = $this->api($method, $path, 'A.kingdomOfficer', 'credits:write', $opts);
            $this->assertSame([409, 'conflict'], [$r->status, $this->json($r)['code'] ?? null], "RT-34 $what: " . $r->body);
            $this->assertStringContainsString('automated source', (string) ($this->json($r)['detail'] ?? ''), "RT-34 $what");
        }
        $this->assertSame($before, self::$world->fingerprint(), 'RT-34: a source-owned refusal changed rows');
        $this->assertSame(204, $this->api('DELETE', "/v2/bonus-credits/$credit", 'A.kingdomOfficer', 'credits:write')->status, 'RT-34: revoke stays open');
        $ork = self::$world->fx->insert('bonus_credit_category', ['scope_type' => 'ork', 'scope_id' => 0, 'name' => self::$world->tag . ' Survey credit (ork)', 'default_credits' => 1, 'repeatable' => 1, 'source_type' => 'survey', 'source_id' => $A['survey'], 'created_by' => self::$world->admin, 'created_at' => '2026-01-01 10:00:00']);
        $this->assertSame(204, $this->api('PUT', "/v2/kingdoms/{$A['kingdom']}/bonus-credit-adoptions/$ork", 'A.kingdomOfficer', 'credits:write')->status, 'RT-34: adoption stays open');
        $this->assertSame(204, $this->api('DELETE', "/v2/kingdoms/{$A['kingdom']}/bonus-credit-adoptions/$ork", 'A.kingdomOfficer', 'credits:write')->status, 'RT-34: withdraw while the credit is off');
    }

    /**
     * RT-35: the self-registration write takes no key at all; a signed-in caller is refused 409 before the link or the
     * body is looked at; a caller with neither key nor session reaches the link check (404 for a dead link).
     */
    public function testRt35SelfRegistrationIsKeyless(): void
    {
        $op = $this->compiledRoute('createSelfRegistration');
        $this->assertSame(['public', 'link_token'], [$op['scope'], $op['policy']['name']]);
        $s = self::sampler()->sample('createSelfRegistration', ['path' => ['link_token' => 'h02deadlink' . bin2hex(random_bytes(6))]]);
        $A = self::$world->sides['A'];
        $before = self::$world->fingerprint();
        $r = $this->call('POST', $s['path'], RouteSampler::callOptions($s) + ['key' => $this->key(['players:read']), 'actor' => $A['member'], 'ip' => '10.35.0.1']);
        $this->assertSame([409, 'conflict'], [$r->status, $this->json($r)['code'] ?? null], 'RT-35 signed in: ' . $r->body);
        $r = $this->call('POST', $s['path'], RouteSampler::callOptions($s) + ['ip' => '10.35.0.2']);
        $this->assertSame(404, $r->status, 'RT-35 keyless, dead link: ' . $r->body);
        $this->assertSame($before, self::$world->fingerprint());
    }

    /** RT-36: a retired park takes no self-registration link (409, stricter than the website); nothing is written. */
    public function testRt36RetiredParkLink(): void
    {
        $A = self::$world->sides['A'];
        $retired = self::$world->fx->insert('park', ['kingdom_id' => $A['kingdom'], 'name' => self::$world->tag . ' Retired', 'abbreviation' => 'HR', 'active' => 'Retired']);
        $r = $this->api('POST', "/v2/parks/$retired/self-registration-links", 'A.kingdomOfficer', 'players:write');
        $this->assertSame([409, 'conflict'], [$r->status, $this->json($r)['code'] ?? null], (string) $r->body);
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'selfreg_link WHERE park_id = ?');
        $st->execute([$retired]);
        $this->assertSame(0, (int) $st->fetchColumn());
    }

    /**
     * RT-37: the username check needs a signed-in caller; the caller's own name reads as available, another's as taken;
     * the answer's data does not echo the name (the self link is the request path and does carry it).
     */
    public function testRt37UsernameAvailability(): void
    {
        $A = self::$world->sides['A'];
        $name = (string) self::$world->row('mundane', 'mundane_id', $A['member'])['username'];
        $path = '/v2/usernames/' . rawurlencode($name) . '/availability';
        $r = $this->call('GET', $path, ['key' => $this->key(['account']), 'ip' => '10.37.0.1']);
        $this->assertSame([401, 'actor_required'], [$r->status, $this->json($r)['code'] ?? null]);
        foreach (['A.member' => true, 'A.member2' => false] as $who => $available) {
            $r = $this->api('GET', $path, $who, 'account', ['ip' => '10.37.0.2']);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertSame(['available' => $available], $this->json($r)['data'], "RT-37 $who");
        }
    }

    /** RT-38: geocoding needs a signed-in caller (the allowance is per actor); the buckets are GeocodeTest's. */
    public function testRt38GeocodeNeedsAnActor(): void
    {
        $this->assertSame('authenticated', $this->compiledRoute('getGeocode')['policy']['name']);
        $r = $this->call('GET', '/v2/geocode', ['key' => $this->key(['account']), 'query' => ['address' => 'H02 Street 1']]);
        $this->assertSame([401, 'actor_required'], [$r->status, $this->json($r)['code'] ?? null]);
    }

    /** RT-39: the IdP claim routes take the IdP's own key and no actor: a Bearer is 403; an acting key never holds the scope. */
    public function testRt39IdpClaimsRefuseActors(): void
    {
        $this->assertContains('idp:integration', \Ork\Api\Auth\Scopes::ACTS_AS_OWNER_FORBIDDEN);
        $A = self::$world->sides['A'];
        foreach (['createIdpClaim', 'verifyIdpClaim'] as $id) {
            $op = $this->compiledRoute($id);
            $this->assertSame(['idp:integration', ['name' => 'key']], [$op['scope'], $op['policy']], $id);
            $s = self::sampler()->sample($id, ['ids' => ['player_id' => $A['member']]]);
            $r = $this->call('POST', $s['path'], RouteSampler::callOptions($s) + ['key' => $this->key(['idp:integration']), 'actor' => $A['member']]);
            $this->assertSame([403, 'forbidden'], [$r->status, $this->json($r)['code'] ?? null], "$id with a Bearer: " . $r->body);
            $acting = ['key_type' => 'secret', 'scopes' => ['idp:integration'], 'owner_mundane_id' => self::$world->admin, 'acts_as_owner' => 1];
            $r = $this->call('POST', $s['path'], RouteSampler::callOptions($s) + ['key' => $acting]);
            $this->assertSame([403, 'insufficient_scope'], [$r->status, $this->json($r)['code'] ?? null], "$id with an acting key: " . $r->body);
        }
    }

    /** RT-40: DELETE /me/notifications dismisses all of the caller's own notifications without ?confirm=true, and no one else's. */
    public function testRt40DismissAllOwnNotifications(): void
    {
        $A = self::$world->sides['A'];
        $me = self::$world->player(['kingdom_id' => $A['kingdom'], 'park_id' => $A['park']], 'Notified');
        $mine = [];
        foreach ([1, 2] as $n) {
            $mine[] = self::$world->fx->insert('notification', ['mundane_id' => $me, 'type' => 'h02', 'message' => self::$world->tag . " mine $n", 'created_at' => '2026-01-01 10:00:00']);
        }
        $theirs = self::$world->fx->insert('notification', ['mundane_id' => $A['member2'], 'type' => 'h02', 'message' => self::$world->tag . ' theirs', 'created_at' => '2026-01-01 10:00:00']);
        $r = $this->api('DELETE', '/v2/me/notifications', $me, 'account');
        $this->assertSame(204, $r->status, (string) $r->body);
        foreach ($mine as $id) {
            $this->assertNotNull(self::$world->row('notification', 'notification_id', $id)['dismissed_at'], 'RT-40: own row dismissed');
        }
        $this->assertNull(self::$world->row('notification', 'notification_id', $theirs)['dismissed_at'], "RT-40: another player's row untouched");
    }

    /**
     * RT-41: the award catalogue is admin-only (admin:write); an award still referenced is not deleted; a reserved name
     * cannot be taken (case and spacing ignored); is_ladder is not writable after create. Each refusal changes nothing.
     */
    public function testRt41AwardCatalogue(): void
    {
        foreach (['createAward', 'updateAward', 'deleteAward'] as $id) {
            $op = $this->compiledRoute($id);
            $this->assertSame(['admin:write', ['name' => 'admin']], [$op['scope'], $op['policy']], $id);
        }
        $award = self::$world->awardId;
        $row = self::$world->row('award', 'award_id', $award);
        $key = ['key_type' => 'secret', 'scopes' => ['admin:write'], 'owner_mundane_id' => self::$world->admin];
        // The catalogue lock answers 503 busy while another test holds it: retry once.
        $call = function (string $method, string $path, array $opts) use ($key): Response {
            $opts += ['key' => $key, 'actor' => self::$world->admin];
            $r = $this->call($method, $path, $opts);
            return $r->status === 503 ? $this->call($method, $path, $opts) : $r;
        };
        $r = $call('DELETE', "/v2/awards/$award", []);
        $this->assertSame([409, 'conflict'], [$r->status, $this->json($r)['code'] ?? null], 'RT-41 referenced: ' . $r->body);
        $r = $call('POST', '/v2/awards', ['headers' => ['Idempotency-Key' => 'h02-' . bin2hex(random_bytes(8))], 'body' => ['name' => "custom \u{00A0} TITLE"]]);
        $this->assertSame([409, 'conflict'], [$r->status, $this->json($r)['code'] ?? null], 'RT-41 reserved name: ' . $r->body);
        $r = $call('PATCH', "/v2/awards/$award", ['body' => ['is_ladder' => !$row['is_ladder']]]);
        $this->assertSame(422, $r->status, 'RT-41 is_ladder is fixed after create: ' . $r->body);
        $this->assertSame($row, self::$world->row('award', 'award_id', $award), 'RT-41: the award row is unchanged');
    }

    /** RT-42: the two CLI jobs are reachable from no route (they run from bin/ only). */
    public function testRt42JobsAreNotRoutes(): void
    {
        $classes = [];
        foreach (self::compiledOps() as $op) {
            $classes[$op['handler'][0]] = true;
        }
        foreach (array_keys($classes) as $class) {
            $src = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());
            $this->assertStringNotContainsString('ApiDataJobs', $src, "$class reaches the CLI jobs");
        }
    }

    /** RT-43: exactly the 8 surveys:respond operations are respondent-audited (the no-key usage bucket, no last_used_at). */
    public function testRt43RespondentOperations(): void
    {
        $flagged = [];
        foreach (self::compiledOps() as $op) {
            if (($op['audit'] ?? null) === 'respondent') {
                $flagged[] = $op['id'];
                $this->assertSame('surveys:respond', $op['scope'], $op['id']);
            }
        }
        $this->assertEqualsCanonicalizing([
            'listMySurveysAvailable', 'getSurveyDefinition', 'setSurveyDraft', 'getSurveyEligibility', 'createSurveyResponse',
            'getSurveyResponsesMine', 'replaceSurveyResponsesMine', 'createSurveyStart',
        ], $flagged);
    }

    /**
     * RT-44 (H-02 finding 1, accepted): PATCH /recommendations/{id} with an empty body writes nothing and answers 200 with
     * the recommendation to any caller who may see it, even one with no edit right (the body is what GET shows them).
     * A field is judged as usual: the reason is the recommender's alone.
     */
    public function testRt44EmptyRecommendationPatch(): void
    {
        $rec = self::$world->fresh('recommendation', 'A');
        $before = self::$world->fingerprint();
        $r = $this->api('PATCH', "/v2/recommendations/$rec", 'B.member', 'recommendations:write', ['body' => '{}']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($rec, $this->json($r)['data']['recommendation_id'] ?? null);
        $this->assertSame($before, self::$world->fingerprint(), 'RT-44: nothing written');
        $r = $this->api('PATCH', "/v2/recommendations/$rec", 'B.member', 'recommendations:write', ['body' => ['reason' => 'H02 changed']]);
        $this->assertSame([403, 'forbidden'], [$r->status, $this->json($r)['code'] ?? null], (string) $r->body);
        $this->assertSame(200, $this->api('PATCH', "/v2/recommendations/$rec", 'A.author', 'recommendations:write', ['body' => ['reason' => 'H02 changed']])->status);
    }

    /**
     * RT-45 (H-13 R-1, accepted as website parity; W-03 ruling): the award writes (ApiDataAwards revoke, revoke-all,
     * delete, update) do not call authority_covered, so a park officer may strip the awards of a Monarch homed in their
     * park: an EDIT-level park officer revokes them all, a park officer with create revokes, changes and deletes single
     * records. The same officers are refused editing (updatePlayer) and deactivating (setPlayerActive) that Monarch (403).
     */
    public function testRt45ParkOfficerRevokesTheAwardsOfAMonarchHomedInTheirPark(): void
    {
        $A = self::$world->sides['A'];
        $home = ['kingdom_id' => $A['kingdom'], 'park_id' => $A['park']];
        $monarch = self::$world->player($home, 'RT45 Monarch');
        self::$world->grant($monarch, ['kingdom_id' => $A['kingdom']], 'create');
        $editOfficer = self::$world->player($home, 'RT45 EditOfficer');
        self::$world->grant($editOfficer, ['park_id' => $A['park']], 'edit');
        $award = fn (): int => self::$world->fx->insert('awards', [
            'mundane_id' => $monarch, 'kingdomaward_id' => $A['kingdom_award'], 'award_id' => self::$world->awardId, 'rank' => 1, 'date' => '2026-02-01',
            'given_by_id' => $A['kingdomOfficer'], 'by_whom_id' => $A['kingdomOfficer'], 'note' => '', 'at_park_id' => $A['park'], 'at_kingdom_id' => $A['kingdom'],
            'at_event_id' => 0, 'custom_name' => '', 'entered_at' => '2026-02-01 10:00:00', 'revoked' => 0, 'revocation' => '', 'revoked_by_id' => 0,
            'park_id' => $A['park'], 'kingdom_id' => $A['kingdom'],
        ]);
        $revoked = fn (int $id): int => (int) self::$world->row('awards', 'awards_id', $id)['revoked'];

        // both officers are refused editing and deactivating the Monarch (authority_covered, or park create for setPlayerActive)
        foreach ([$editOfficer, $A['parkOfficer']] as $officer) {
            $r = $this->api('PATCH', "/v2/players/$monarch", $officer, 'players:write', ['body' => ['persona' => 'RT45 renamed']]);
            $this->assertSame([403, 'forbidden'], [$r->status, $this->json($r)['code'] ?? null], 'RT-45 updatePlayer: ' . $r->body);
            $r = $this->api('PUT', "/v2/players/$monarch/active", $officer, 'players:write', ['body' => ['active' => false]]);
            $this->assertSame([403, 'forbidden'], [$r->status, $this->json($r)['code'] ?? null], 'RT-45 setPlayerActive: ' . $r->body);
        }
        $row = self::$world->row('mundane', 'mundane_id', $monarch);
        $this->assertSame(1, (int) $row['active'], 'RT-45: the Monarch stays active');
        $this->assertStringNotContainsString('renamed', (string) $row['persona'], 'RT-45: the Monarch is unchanged');

        // a park officer with create: single revoke, change and delete of the Monarch's records
        $one = $award();
        $r = $this->api('PUT', "/v2/players/$monarch/awards/$one/revocation", $A['parkOfficer'], 'awards:write', ['body' => ['revocation' => 'RT-45 single']]);
        $this->assertSame(204, $r->status, 'RT-45 setPlayerAwardRevocation: ' . $r->body);
        $this->assertSame(1, $revoked($one));
        $two = $award();
        $r = $this->api('PATCH', "/v2/players/$monarch/awards/$two", $A['parkOfficer'], 'awards:write', ['body' => ['note' => 'RT-45 note']]);
        $this->assertSame(200, $r->status, 'RT-45 updatePlayerAward: ' . $r->body);
        $this->assertSame('RT-45 note', self::$world->row('awards', 'awards_id', $two)['note']);
        $r = $this->api('DELETE', "/v2/players/$monarch/awards/$two", $A['parkOfficer'], 'awards:write');
        $this->assertSame(204, $r->status, 'RT-45 deletePlayerAward: ' . $r->body);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "awards WHERE awards_id = $two")->fetchColumn());

        // an EDIT-level park officer revokes every award the Monarch holds
        $three = $award();
        $four = $award();
        $r = $this->api('POST', "/v2/players/$monarch/awards/revocations", $editOfficer, 'awards:write', ['query' => ['confirm' => 'true'], 'body' => ['revocation' => 'RT-45 all']]);
        $this->assertSame(200, $r->status, 'RT-45 createPlayerAwardRevocations: ' . $r->body);
        $this->assertSame([1, 1], [$revoked($three), $revoked($four)]);
    }

    /** RT-23: the recommendation's author or recipient may dismiss it; a stranger may not. */
    public function testRt23AuthorOrRecipientDismisses(): void
    {
        $A = self::$world->sides['A'];
        $byAuthor = self::$world->recommendation($A, $A['member'], $A['author']);
        $byRecipient = self::$world->recommendation($A, $A['member'], $A['author']);
        $stranger = self::$world->recommendation($A, $A['member'], $A['author']);
        $this->assertSame(204, $this->api('DELETE', "/v2/recommendations/$byAuthor", 'A.author', 'recommendations:write')->status);
        $this->assertSame(204, $this->api('DELETE', "/v2/recommendations/$byRecipient", 'A.member', 'recommendations:write')->status);
        $this->assertSame(403, $this->api('DELETE', "/v2/recommendations/$stranger", 'B.member', 'recommendations:write')->status);
        $this->assertNull(self::$world->row('recommendations', 'recommendations_id', $stranger)['deleted_at']);
        $this->assertNotNull(self::$world->row('recommendations', 'recommendations_id', $byAuthor)['deleted_at']);
    }

    /** RT-24: a player may change the class on any of their own attendance rows; another player's row is 404. */
    public function testRt24OwnAttendanceClass(): void
    {
        $A = self::$world->sides['A'];
        $row = self::$world->fx->insert('attendance', [
            'mundane_id' => $A['member'], 'class_id' => 1, 'date' => '2026-04-04', 'date_year' => 2026, 'date_month' => 4, 'park_id' => $A['park'],
            'kingdom_id' => $A['kingdom'], 'event_id' => 0, 'event_calendardetail_id' => 0, 'credits' => 1, 'persona' => 'H02', 'by_whom_id' => $A['parkOfficer'],
            'entered_at' => '2026-04-04 12:00:00',
        ]);
        $this->assertSame(404, $this->api('PATCH', "/v2/me/attendance/$row", 'B.member', 'attendance:write', ['body' => ['class_id' => 2]])->status);
        $this->assertSame(1, (int) self::$world->row('attendance', 'attendance_id', $row)['class_id']);
        $r = $this->api('PATCH', "/v2/me/attendance/$row", 'A.member', 'attendance:write', ['body' => ['class_id' => 2]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(2, (int) self::$world->row('attendance', 'attendance_id', $row)['class_id']);
    }

    /**
     * RT-26, RT-29: a park officer moves an ordinary player of ANOTHER kingdom into their own park; the move resets
     * `waivered`; the officer may then set that player's credentials. A player holding a grant stays protected.
     */
    public function testRt26Rt29MoveFromAnyKingdom(): void
    {
        $A = self::$world->sides['A'];
        $B = self::$world->sides['B'];
        $x = self::$world->player(['kingdom_id' => $B['kingdom'], 'park_id' => $B['park']], 'Mover', ['waivered' => 1]);
        $r = $this->api('POST', "/v2/players/$x/moves", 'A.parkOfficer', 'players:write', ['body' => ['park_id' => $A['park']]]);
        $this->assertTrue($r->status >= 200 && $r->status < 300, 'RT-29 move: ' . $r->body);
        $row = self::$world->row('mundane', 'mundane_id', $x);
        $this->assertSame([$A['park'], $A['kingdom'], 0], [(int) $row['park_id'], (int) $row['kingdom_id'], (int) $row['waivered']], 'RT-26: moved, waiver reset');
        $op = $this->compiledRoute('setPlayerCredentials');
        $req = $this->shapeOn($op, 'A', ['shape' => ['path' => ['player_id' => $x], 'body' => ['password' => 'H02-long-enough-password']]]);
        $this->assertReached($this->send($op, $req, 'A.parkOfficer', true), 'RT-29: credentials of the moved player');

        $r = $this->api('POST', "/v2/players/{$B['parkOfficer']}/moves", 'A.parkOfficer', 'players:write', ['body' => ['park_id' => $A['park']]]);
        $this->assertSame(403, $r->status, 'RT-29: a player holding a grant is protected: ' . $r->body);
        $this->assertSame($B['park'], (int) self::$world->row('mundane', 'mundane_id', $B['parkOfficer'])['park_id']);
    }

    /** RT-27: a refused caller gets 404 for a player or park that visibly exists. */
    public function testRt27ParentlessFactOnPublicRow(): void
    {
        $A = self::$world->sides['A'];
        $this->assertSame(200, $this->call('GET', "/v2/players/{$A['member']}", ['key' => $this->key(['players:read'])])->status);
        $this->assertSame(404, $this->api('PUT', "/v2/players/{$A['member']}/suspension", 'B.kingdomOfficer', 'players:write', ['body' => ['suspended' => true]])->status);
        $this->assertSame(200, $this->call('GET', "/v2/parks/{$A['park']}")->status);
        $this->assertSame(404, $this->api('PUT', "/v2/parks/{$A['park']}/active", 'B.kingdomOfficer', 'org:write', ['body' => ['active' => false]])->status);
    }

    /**
     * RT-28: on every write an ORK admin passes only through the global-admin grant, a key without admin:write is 403
     * insufficient_scope; with admin:write it passes; an admin who also holds a real grant passes without it; reads
     * are unchanged. Writes an admin passes WITHOUT the cascade (authenticated, domain, link_token) are unaffected.
     */
    public function testRt28AdminOnlyAuthorityOnWrites(): void
    {
        $viaGrant = 0;
        foreach (self::routeProvider() as [$id]) {
            $op = $this->compiledRoute($id);
            $exp = $this->expectationFor($op);
            $req = $this->shapeOn($op, 'A', $exp);
            $scope = (string) $op['scope'] === 'public' ? 'players:read' : (string) $op['scope'];
            $isWrite = $req['write'] && !isset(PolicySupport::READ_ONLY_OPERATIONS[$id]);
            $full = $this->send($op, $req, 'admin', true, $this->key([$scope, 'admin:write']));
            if ($this->header($full, 'X-H02-Stub') !== 'reached') {
                // The admin is not admitted at all (an own-row `self` route): nothing to mask.
                $this->assertContains('self', self::leafNames($op['policy']), "$id: the admin should pass with admin:write: {$full->status} {$full->body}");
                continue;
            }
            // Without admin:write (a route whose own scope is admin:write is refused that scope by ScopeCheck, same code).
            $masked = $this->send($op, $req, 'admin', true, $this->key($scope === 'admin:write' ? ['players:read'] : [$scope]));
            $noCascade = array_diff(self::leafNames($op['policy']), ['authenticated', 'domain', 'link_token']) === [];
            if (!$isWrite || $noCascade) {
                $this->assertReached($masked, "$id: unchanged without admin:write");
                continue;
            }
            $this->assertSame(403, $masked->status, "$id: " . $masked->body);
            $this->assertSame('insufficient_scope', $this->json($masked)['code'] ?? null, $id);
            if (in_array($exp['correct'], ['A.kingdomOfficer', 'A.parkOfficer'], true)) {
                $this->assertReached($this->send($op, $req, 'adminWithGrant', true, $this->key([$scope])), "$id: an admin with a real grant on kingdom A");
                $viaGrant++;
            }
        }
        $this->assertGreaterThan(50, $viaGrant);
    }

    /**
     * Declared last on purpose: it changes the shared fixture. Every `domain` write's refusal in the matrix is the
     * domain's, so each is proved meaningful here: the same request (a `fresh` target where the write consumes one)
     * passes for the row's correct actor through the real handler. A shape the domain cannot use fails here.
     */
    public function testDomainWritesAdmitTheCorrectActor(): void
    {
        $seen = 0;
        foreach (self::compiledOps() as $op) {
            if (($op['policy']['name'] ?? '') !== 'domain' || self::sampler()->template($op['id'])[0] === 'GET') {
                continue;
            }
            $exp = $this->expectationFor($op);
            $this->assertNotNull($exp['correct'], "{$op['id']}: a domain write needs a correct actor");
            $req = $this->shapeOn($op, 'A', $exp);
            $r = $this->send($op, $req, $exp['correct'], false);
            if ($exp['ok'] !== null) {
                $this->assertSame($exp['ok'], $r->status, "{$op['id']} as {$exp['correct']}: " . $r->body);
            } else {
                $this->assertTrue($r->status >= 200 && $r->status < 300, "{$op['id']} as {$exp['correct']}: expected 2xx, got {$r->status} " . $r->body);
            }
            $seen++;
        }
        $this->assertGreaterThanOrEqual(20, $seen);
    }

    // ===================================================================================================== helpers

    /** @return list<array> the compiled operations */
    private static function compiledOps(): array
    {
        static $ops = null;
        $ops ??= (require dirname(__DIR__, 4) . '/orkservice/Api/generated/routes.v2.php')['ops'];
        return $ops;
    }

    /** A route needs its own OPS row when its policy is `domain`, combines policies or uses a fact reference. */
    private static function needsOwnRow(array $tree): bool
    {
        if (isset($tree['any']) || isset($tree['all'])) {
            return true;
        }
        return ($tree['name'] ?? '') === 'domain' || self::factIds($tree, true) !== [];
    }

    /**
     * The request ids that fact references of the tree read, as [source, name] (`path`/`query`/`body`), innermost
     * first; with $any, every fact reference counts even one whose id is itself a fact.
     *
     * @return list<array{0:string,1:string}>
     */
    private static function factIds(array $tree, bool $any = false): array
    {
        $out = [];
        $walk = static function ($n) use (&$walk, &$out, $any): void {
            if (!is_array($n)) {
                return;
            }
            if (isset($n['fact'])) {
                if (is_string($n['id']) && preg_match('/^(path|query|body)\.([A-Za-z0-9_]+)$/', $n['id'], $m) === 1) {
                    $out[] = [$m[1], $m[2]];
                } elseif ($any) {
                    $out[] = ['fact', (string) $n['fact']];
                }
                $walk($n['id']);
                return;
            }
            foreach ($n as $v) {
                $walk($v);
            }
        };
        $walk($tree);
        return array_values(array_unique($out, SORT_REGULAR));
    }

    /** @return list<string> policy names of every leaf */
    private static function leafNames(array $tree): array
    {
        if (isset($tree['any']) || isset($tree['all'])) {
            return array_merge(...array_map(self::leafNames(...), $tree['any'] ?? $tree['all']));
        }
        return [(string) ($tree['name'] ?? '')];
    }

    /** The expectation of one route: its OPS row over its policy's POLICIES row over the defaults. */
    private function expectationFor(array $op): array
    {
        $id = (string) $op['id'];
        foreach (self::leafNames($op['policy']) as $name) {
            $this->assertArrayHasKey($name, self::POLICIES, "$id: policy $name has no row in POLICIES");
        }
        $own = self::needsOwnRow($op['policy']);
        if ($own) {
            $this->assertArrayHasKey($id, self::OPS, "$id: a domain, fact-reference or combined policy needs an OPS row");
        }
        $base = $own ? [] : self::POLICIES[$op['policy']['name']];
        $e = (self::OPS[$id] ?? []) + $base + [
            'status' => 403, 'correct' => null, 'also' => [], 'down' => false, 'swap' => 404, 'real' => false, 'shape' => [], 'gate' => false, 'rt' => '',
            'fresh' => [], 'ok' => null,
        ];
        $this->assertNotFalse($e['matrix'] ?? true, "$id: policy {$op['policy']['name']} is outside the matrix");
        return $e;
    }

    /** A schema-valid request for $op on one fixture side; '@key' override values are that side's ids. */
    private function shapeOn(array $op, string $label, array $exp, array $extra = []): array
    {
        $side = self::$world->sides[$label];
        $fresh = [];
        foreach ($exp['fresh'] ?? [] as $src => $fields) {
            foreach ($fields as $name => $kind) {
                $fresh[$src][$name] = self::$world->fresh($kind, $label);
            }
        }
        $over = array_replace_recursive($exp['shape'], $fresh, $extra);
        array_walk_recursive($over, static function (&$v) use ($side): void {
            if (is_string($v) && str_starts_with($v, '@')) {
                $v = $side[substr($v, 1)];
            }
        });
        return self::shapeRequest($op, $side, self::$world->awardId, $over);
    }

    /** H-01's request builder over the committed route table (shared; H-02 adds only the fixture id map and overrides). */
    private static function sampler(): RouteSampler
    {
        static $sampler = null;
        return $sampler ??= RouteSampler::fromGenerated();
    }

    /**
     * One request for $op built by RouteSampler from one fixture side. H-02 adds what an authorization probe needs:
     *   - the side's ids by request name (IDS, LISTS, `authorization_id` by the path's scope, `award_id`);
     *   - every `*_type` enum prefers the kingdom (SCOPE_PREFERENCE), and its `*_id` sibling is that side's id of the type;
     *   - only REQUIRED query and body properties plus the ones the route's policy reads (ids and scope pairs) are sent:
     *     the optional fields RouteSampler would fill from the id map are dropped, so the policy decides on its own inputs;
     *   - multipart-only routes (uploads) get their fields and a 1x1 PNG `file` part (RouteSampler builds no files);
     *   - $over (`path`/`query`/`body`; null drops a field) is the OPS row's `shape` plus a test's own changes.
     *
     * @return array{method:string,path:string,query:array,body:array|string|null,headers:array,write:bool,params:array}
     */
    private static function shapeRequest(array $op, array $side, int $awardId, array $over): array
    {
        $id = (string) $op['id'];
        [$method, $template] = self::sampler()->template($id);
        $ids = ['award_id' => $awardId];
        foreach (self::IDS as $name => $key) {
            if (isset($side[$key])) {
                $ids[$name] = $side[$key];
            }
        }
        foreach (['/kingdoms/' => 'kingdom_grant', '/parks/' => 'park_grant', '/units/' => 'unit_grant', '/events/' => 'event_grant'] as $needle => $key) {
            if (str_contains($template, $needle) && str_contains($template, '{authorization_id}')) {
                $ids['authorization_id'] = $side[$key];
                break;
            }
        }
        $multipart = in_array('multipart/form-data', $op['body_types'] ?? [], true) && !in_array('application/json', $op['body_types'] ?? [], true);
        $refs = self::policyRefs($op['policy']);
        $nodes = ['query' => is_array($op['query'] ?? null) ? $op['query'] : [], 'body' => is_array($op['body'] ?? null) ? $op['body'] : []];
        $keep = [];
        foreach ($nodes as $src => $node) {
            $props = $node['properties'] ?? [];
            foreach ($props as $name => $prop) {
                if (str_ends_with((string) $name, '_type') && isset($prop['enum'])) {
                    foreach (self::SCOPE_PREFERENCE as $type) {
                        if (in_array($type, $prop['enum'], true)) {
                            $ids[$name] = $type;
                            $sibling = substr((string) $name, 0, -5) . '_id';
                            $min = (int) ($props[$sibling]['minimum'] ?? 0);
                            $ids[$sibling] = $type === 'ork' ? max(0, $min) : ($side[$type] ?? $side['kingdom']);
                            break;
                        }
                    }
                }
            }
            // Required properties, plus the optional ones the policy reads (ids and scope types), a scope pair together.
            $names = $node['required'] ?? [];
            foreach ($refs[$src] as $n) {
                if (isset($props[$n]) && (isset(self::IDS[$n]) || $n === 'scope_id' || str_ends_with($n, '_type'))) {
                    $names[] = $n;
                }
            }
            foreach (['scope_type' => 'scope_id', 'grantor_type' => 'grantor_id'] as $t => $i) {
                if (isset($props[$t], $props[$i]) && (in_array($t, $names, true) || in_array($i, $names, true))) {
                    array_push($names, $t, $i);
                }
            }
            $keep[$src] = array_values(array_unique($names));
            // Drop every optional property the id map would otherwise fill; a list takes the side's one item.
            foreach ($props as $name => $prop) {
                if (!in_array($name, $keep[$src], true) && !array_key_exists($name, $over[$src] ?? [])) {
                    $over[$src][$name] = null;
                } elseif (isset(self::LISTS[$name], $side[self::LISTS[$name]]) && !array_key_exists($name, $over[$src] ?? [])) {
                    $over[$src][$name] = [$side[self::LISTS[$name]]];
                }
            }
        }
        $sample = self::sampler()->sample($id, ['ids' => $ids, 'path' => $over['path'] ?? [], 'query' => $over['query'] ?? [], 'body' => $multipart ? [] : ($over['body'] ?? [])]);
        $headers = $sample['headers'];
        $body = $sample['body'];
        if ($multipart) {
            $fields = [];
            foreach ($keep['body'] as $n) {
                if (isset($nodes['body']['properties'][$n])) {
                    $fields[$n] = self::sampler()->value($nodes['body']['properties'][$n], $n, "$id:body.$n", $ids);
                }
            }
            foreach ($over['body'] ?? [] as $k => $v) {
                if ($v === null) {
                    unset($fields[$k]);
                } else {
                    $fields[$k] = $v;
                }
            }
            [$body, $headers['content-type']] = self::multipart($fields);
        }
        return ['method' => $method, 'path' => $sample['path'], 'query' => $sample['query'], 'body' => $body, 'headers' => $headers, 'write' => $method !== 'GET', 'params' => $sample['params']];
    }

    /** @return array{query:list<string>,body:list<string>} top-level query and body names the policy tree reads */
    private static function policyRefs(array $tree): array
    {
        $out = ['query' => [], 'body' => []];
        array_walk_recursive($tree, static function ($n) use (&$out): void {
            if (is_string($n) && preg_match('/^(query|body)\.([A-Za-z0-9_]+)/', $n, $m) === 1) {
                $out[$m[1]][] = $m[2];
            }
        });
        return $out;
    }

    /** A multipart body with the fields and a 1x1 PNG part named `file`. @return array{0:string,1:string} */
    private static function multipart(array $fields): array
    {
        $b = 'h02' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $name => $value) {
            $value = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            $body .= "--$b\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
        }
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $body .= "--$b\r\nContent-Disposition: form-data; name=\"file\"; filename=\"h02.png\"\r\nContent-Type: image/png\r\n\r\n" . $png . "\r\n--$b--\r\n";
        return [$body, "multipart/form-data; boundary=$b"];
    }

    /** The value side $label gives to one request field of $op. */
    private function sideValue(array $op, string $label, string $src, string $name): mixed
    {
        $req = $this->shapeOn($op, $label, ['shape' => []]);
        return match ($src) {
            'path' => $req['params'][$name],
            'query' => $req['query'][$name],
            default => $req['body'][$name],
        };
    }

    /** A player id for 'A.member', 'B.kingdomOfficer', 'admin', 'adminWithGrant', ... */
    private function actorId(string $who): int
    {
        if ($who === 'admin') {
            return self::$world->admin;
        }
        if ($who === 'adminWithGrant') {
            return self::$world->adminWithGrant;
        }
        [$side, $name] = explode('.', $who, 2);
        return self::$world->sides[$side][$name];
    }

    /** A secret key with these scopes, owned by the fixture's admin (so admin:* scopes are effective). */
    private function key(array $scopes): array
    {
        return ['key_type' => 'secret', 'scopes' => $scopes, 'owner_mundane_id' => self::$world->admin];
    }

    /** One call through the real handler as $who (a role name or a player id) on a key with $scope. */
    private function api(string $method, string $path, string|int $who, string $scope, array $opts = []): Response
    {
        unset($this->kernelOverrides['handlerFactory']);
        $opts += ['key' => $this->key([$scope])];
        $opts['actor'] = is_int($who) ? $who : $this->actorId($who);
        return $this->call($method, $path, $opts);
    }

    /** A secret key with the route's scope (and admin:write for the admin on a write), owned by the fixture's admin. */
    private function keyFor(array $op, string $who, array $req): array
    {
        $scope = (string) $op['scope'];
        $scopes = [$scope === 'public' ? 'players:read' : $scope];
        if ($who === 'admin' && $req['write']) {
            $scopes[] = 'admin:write';
        }
        return ['key_type' => 'secret', 'scopes' => array_values(array_unique($scopes)), 'owner_mundane_id' => self::$world->admin];
    }

    /** One call as $who; with $stub the handler is replaced by one that only says it was reached (nothing runs). */
    private function send(array $op, array $req, string $who, bool $stub, ?array $key = null): Response
    {
        // A fresh Idempotency-Key per call where the route takes one: a repeat by the same actor would be a replay, not a
        // new decision.
        if (isset($req['headers']['idempotency-key'])) {
            $req['headers']['idempotency-key'] = 'h02-' . bin2hex(random_bytes(8));
        }
        if ($stub) {
            $this->kernelOverrides['handlerFactory'] = static fn (array $h): callable => static fn (): Response => new Response(200, ['X-H02-Stub' => 'reached'], '');
        } else {
            unset($this->kernelOverrides['handlerFactory']);
        }
        $opts = ['key' => $key ?? $this->keyFor($op, $who, $req), 'query' => $req['query'], 'headers' => $req['headers']];
        if ($req['body'] !== null) {
            $opts['body'] = $req['body'] === [] ? '{}' : $req['body'];
        }
        if (isset($req['headers']['idempotency-key'])) {
            $this->sentKeys[] = $req['headers']['idempotency-key'];
        }
        if ($who !== '') {
            $opts['actor'] = $this->actorId($who);
        }
        $this->denials = [];
        $r = $this->call($req['method'], $req['path'], $opts);
        unset($this->kernelOverrides['handlerFactory']);
        return $r;
    }

    private function assertReached(Response $r, string $message): void
    {
        $this->assertSame('reached', $this->header($r, 'X-H02-Stub'), "$message: got {$r->status} " . $r->body);
    }

    /**
     * A refusal with $status. $by 'policy': the route's policy refused (one PolicyEngine denial with that status), so
     * a handler or domain check cannot hide a policy that lets the caller through; 'handler': the policy let the
     * caller through and the handler or the domain refused; null: either.
     */
    private function assertRefused(Response $r, int $status, string $message, ?string $by = null): void
    {
        $this->assertSame($status, $r->status, "$message: " . $r->body);
        $this->assertSame('', $this->header($r, 'X-H02-Stub'));
        $code = $this->json($r)['code'] ?? null;
        $this->assertSame($status === 404 ? 'not_found' : 'forbidden', $code, "$message: " . $r->body);
        if ($by === 'policy') {
            $this->assertSame([$status], array_column($this->denials, 'status'), "$message: the policy must be what refuses");
        } elseif ($by === 'handler') {
            $this->assertSame([], $this->denials, "$message: the policy lets this caller through; the handler or domain refuses");
        }
    }

    /** The engine's answer for one leaf as $who with these path params: null when allowed, else the status. */
    private function decide(PolicyEngine $engine, array $leaf, string $who, array $params, string $method = 'GET'): ?int
    {
        PolicySupport::useFacts(null);
        $request = new Request($method, '/v2/h02-probe', [], [], '', [], '127.0.0.1', Request::newRequestId());
        $request->params = $params;
        $request->route = ['id' => 'h02Probe'];
        $principal = new \Ork\Api\Auth\Principal(['api_key_id' => 0], $this->actorId($who), 'session', null, ['players:read']);
        try {
            $engine->enforce($leaf, $principal, $request);
            return null;
        } catch (\Ork\Api\Kernel\Problem $e) {
            return $e->status;
        } finally {
            PolicySupport::useFacts(null);
        }
    }
}

/** A memcached-like store for ApiAudit's burst aggregation (get/set/add/increment/delete), in memory. */
final class H02AuditStore
{
    /** @var array<string,mixed> */
    private array $data = [];

    public function get($k)
    {
        return $this->data[$k] ?? false;
    }

    public function set($k, $v, $ttl = 0): bool
    {
        $this->data[$k] = $v;
        return true;
    }

    public function add($k, $v, $ttl = 0): bool
    {
        if (array_key_exists($k, $this->data)) {
            return false;
        }
        $this->data[$k] = $v;
        return true;
    }

    public function increment($k, $by = 1)
    {
        if (!array_key_exists($k, $this->data)) {
            return false;
        }
        $this->data[$k] = (int) $this->data[$k] + $by;
        return $this->data[$k];
    }

    public function delete($k): bool
    {
        unset($this->data[$k]);
        return true;
    }
}
