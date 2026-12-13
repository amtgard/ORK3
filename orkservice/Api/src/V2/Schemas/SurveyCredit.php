<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/**
 * The bonus-credit status of a survey (SurveyCredit::status). Attributes only. Every property is `authenticated`: the
 * routes that return it need a signed-in caller and are decided by their policy, so the tier only keeps the fields
 * from an anonymous caller. The domain decides which switches the caller sees: all for a manager; for an officer
 * acting for a kingdom or park the survey reaches, only the switches related to that org.
 */
#[OA\Schema(
    schema: 'SurveyCredit',
    description: 'The bonus-credit panel of a survey: every switch the caller may see, their own organization\'s switch, and how many credits are owed.',
    properties: [
        new OA\Property(property: 'survey_title', type: 'string', description: 'Survey title.', example: 'Kingdom Feedback 2026', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'survey_status', type: 'string', description: 'Survey status.', example: 'open', enum: ['draft', 'open', 'closed', 'archived'], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'gate_enabled', type: 'boolean', description: 'The data gate is on (credits are given only to respondents who choose full ORK data).', example: true, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'category', description: 'The bonus-credit category the survey grants in; null before any org switched credit on.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyCreditCategory'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'category_name', type: 'string', description: 'Name the category has or will have.', example: 'Survey Bonus - Kingdom Feedback 2026', x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'configs', type: 'array', description: 'The credit switches the caller may see, earliest first.', example: [], maxItems: 1000, items: new OA\Items(ref: '#/components/schemas/SurveyCreditSwitch'), x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'mine', description: 'The switch of the org named by `grantor_type`/`grantor_id`; null when none was named or the caller may not act for it.', oneOf: [new OA\Schema(ref: '#/components/schemas/SurveyCreditMine'), new OA\Schema(type: 'null')], x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'pending', type: 'integer', description: 'Credits owed under the switches shown and not yet granted.', example: 0, x: ['ork-visibility' => 'authenticated']),
        new OA\Property(property: 'held', type: 'integer', description: 'Credits owed to banned or suspended players, granted when the sanction lifts.', example: 0, x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyCredit
{
}
