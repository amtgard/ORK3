<?php

declare(strict_types=1);

namespace Ork\Api\V2\Resources;

use OpenApi\Attributes as OA;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Result;

/**
 * Recommendations read, part 3 (catalog section 10, R-15.2): the CSV export of the Recommendations Manager.
 *
 * The operation id keeps `Export` so the sensitive-read audit tags every call (P2-37). Rows come from the same paged
 * reader as the list, with the Principal's token (Monarchy Only rows only for the officers they are meant for),
 * streamed in 500-group batches as the website's export does. Every free-text cell (personas, park, award and court
 * names, reasons) is formula-escaped: a cell starting with `=`, `+`, `-`, `@` gets a
 * leading `'` (also for a leading tab, CR, LF and the full-width forms of those four), because those text values are written by ordinary players and a spreadsheet would run them.
 */
final class RecommendationsExportResource extends RecommendationMapping
{
    private const BATCH = 500;
    private const MAX_BATCHES = 2000;

    #[OA\Get(
        path: '/v2/recommendations/export.csv',
        operationId: 'getRecommendationsExportCsv',
        summary: 'Export a kingdom\'s or park\'s recommendations as CSV',
        description: 'Streams every recommendation group of a kingdom (with its counted principalities) or a park as a CSV file, newest first, '
            . 'with the columns of the website\'s Recommendations Manager export. For officers who may run courts for that kingdom or park '
            . '(and admins). Give `kingdom_id` or `park_id`. Text cells that a spreadsheet would read as a formula are prefixed with `\'`. '
            . 'A file cut short by an error ends with a row starting "ERROR". Every call is recorded in the audit log.',
        tags: ['Recommendations'],
        security: [['orkKey' => [], 'bearer' => []]],
        parameters: [
            new OA\Parameter(name: 'kingdom_id', in: 'query', required: false, description: 'Export this kingdom\'s recommendations.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 3)),
            new OA\Parameter(name: 'park_id', in: 'query', required: false, description: 'Export the recommendations of players whose home park is this park.', schema: new OA\Schema(type: 'integer', format: 'int64', minimum: 1, maximum: 4294967295, example: 7)),
            new OA\Parameter(name: 'include_dismissed', in: 'query', required: false, description: 'True also exports dismissed recommendations.', schema: new OA\Schema(type: 'boolean', default: false, example: false)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The CSV file.', content: new OA\MediaType(mediaType: 'text/csv', schema: new OA\Schema(type: 'string'))),
            new OA\Response(response: 401, ref: '#/components/responses/Problem401'),
            new OA\Response(response: 403, ref: '#/components/responses/Problem403'),
            new OA\Response(response: 404, ref: '#/components/responses/Problem404'),
            new OA\Response(response: 422, ref: '#/components/responses/Problem422'),
            new OA\Response(response: 429, ref: '#/components/responses/Problem429'),
        ],
        x: [
            'ork-scope' => 'recommendations:read',
            'ork-policy' => ['name' => 'court.scope', 'kingdom' => 'query.kingdom_id', 'park' => 'query.park_id'],
            'ork-cost' => 25,
            'ork-stream' => true,
        ]
    )]
    public function export(Request $request, Context $ctx): Result
    {
        $q = $request->input['query'];
        $parkId = (int) ($q['park_id'] ?? 0);
        // court.scope already proved the park exists and lies in kingdom_id when both are given.
        $kingdomId = $parkId > 0 ? (int) $ctx->domain(\ApiFacts::class)->park_scope($parkId)['kingdom_id'] : (int) $q['kingdom_id'];
        $includeDismissed = !empty($q['include_dismissed']);
        $token = $ctx->token();
        $actor = $ctx->actorId();
        $admin = self::viewerIsAdmin($ctx);
        $report = $ctx->domain(\Report::class);
        $courtMap = (array) $ctx->domain(\Court::class)->getRecommendationCourtMap($kingdomId, $parkId, true);
        $name = 'recommendations-' . ($parkId > 0 ? 'park-' . $parkId : 'kingdom-' . $kingdomId) . '-' . date('Y-m-d') . '.csv';

        return Result::stream('text/csv; charset=utf-8', static function () use ($report, $kingdomId, $parkId, $includeDismissed, $token, $actor, $admin, $courtMap): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Recipient', 'Park', 'Award', 'Rank', 'Recommended By', 'Date', 'Age (days)', 'Support', 'Already Has', 'Retired',
                'Legend', 'Snoozed', 'Passed To Local', 'Monarchy Only', 'On Court', 'Reason',
            ], ',', '"', '');
            $offset = 0;
            $batches = 0;
            $more = false;
            try {
                do {
                    $page = $report->PlayerAwardRecommendationsPage([
                        'KingdomId' => $parkId > 0 ? 0 : $kingdomId,
                        'ParkId' => $parkId,
                        'Eligibility' => 'all',
                        'SortKey' => 'date',
                        'SortDir' => 'desc',
                        'IncludeDismissed' => $includeDismissed,
                        'Limit' => self::BATCH,
                        'Offset' => $offset,
                        'SkipCount' => true,
                        'Token' => $token,
                        'RequestedBy' => $actor,
                    ]);
                    foreach ((array) ($page['Groups'] ?? []) as $g) {
                        fputcsv($out, self::row($g, $courtMap, $admin), ',', '"', '');
                    }
                    $next = (int) ($page['NextOffset'] ?? 0);
                    $more = !empty($page['HasMore']) && $next > $offset;
                    $offset = $next;
                } while ($more && ++$batches < self::MAX_BATCHES);
            } catch (\Throwable $e) {
                error_log('API recommendations export failed at offset ' . $offset . ': ' . $e->getMessage());
                fputcsv($out, ['ERROR - export incomplete after ' . $offset . ' rows. Re-run the export.'], ',', '"', '');
                $more = false;
            }
            if ($more) {
                fputcsv($out, ['ERROR - export incomplete: the batch limit was reached after ' . $offset . ' rows. Narrow the scope.'], ',', '"', '');
            }
            fclose($out);
        }, $name);
    }

    /** @return list<string|int> */
    private static function row(array $g, array $courtMap, bool $admin): array
    {
        $rank = (int) ($g['Rank'] ?? 0);
        $rankLabel = !empty($g['IsLadder']) ? ($rank > 0 ? (string) $rank : 'no rank set') : 'non-ladder';
        $members = (array) ($g['Members'] ?? []);
        $names = [];
        foreach ($members as $m) {
            $n = trim((string) ($m['RecommendedByName'] ?? ''));
            if (!empty($m['IsAnonymous']) && !$admin) {
                $n = 'Anonymous';
            }
            if ($n !== '') {
                $names[$n] = true;
            }
        }
        $courts = [];
        foreach ((array) ($g['MemberRecIds'] ?? []) as $rid) {
            foreach ((array) ($courtMap[(int) $rid] ?? []) as $c) {
                if (!empty($c['Name'])) {
                    $courts[(string) $c['Name']] = true;
                }
            }
        }
        $level = self::level($g['MonarchyOnlyLevel'] ?? 0);

        return [
            self::csvSafe($g['Persona'] ?? ''),
            self::csvSafe($members[0]['ParkName'] ?? ''),
            self::csvSafe($g['AwardName'] ?? ''),
            self::csvSafe($rankLabel),
            self::csvSafe(implode('; ', array_keys($names))),
            (string) (self::date($g['OldestDate'] ?? null) ?? ''),
            (int) ($g['OldestAgeDays'] ?? 0),
            (int) ($g['SupportCount'] ?? 0),
            !empty($g['AlreadyHas']) ? 'Yes' : 'No',
            !empty($g['IsRetired']) ? 'Yes' : 'No',
            !empty($g['IsLegend']) ? 'Yes' : 'No',
            !empty($g['IsSnoozed']) ? 'Yes' : 'No',
            !empty($g['PassedToLocal']) ? 'Yes' : 'No',
            $level === 'public' ? '' : ucfirst($level),
            self::csvSafe(implode('; ', array_keys($courts))),
            self::csvSafe($members[0]['Reason'] ?? ''),
        ];
    }

    /**
     * Neutralises spreadsheet formula injection (OWASP CSV injection): a cell starting with = + - @, their full-width
     * forms ＝ ＋ － ＠ (some spreadsheets fold them), or a tab, CR or LF (stripped before the formula test) gets a `'`.
     */
    private static function csvSafe(mixed $v): string
    {
        $v = (string) $v;
        return preg_match('/^[=+\-@\t\r\n\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $v) === 1 ? "'" . $v : $v;
    }
}
