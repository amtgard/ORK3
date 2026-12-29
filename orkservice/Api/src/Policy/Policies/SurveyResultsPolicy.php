<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/**
 * Survey::resultsAccess on the survey row: a manager, or a grantor of a shared lens. The optional
 * `context_type` / `context_id` name the park or kingdom the viewer asks as (Survey's own context).
 */
final class SurveyResultsPolicy extends ActorPolicy
{
    public const NAME = 'survey.results';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['survey'], 'optional' => ['context_type', 'context_id']];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $row = \Ork3::$Lib->survey->getRow(PolicySupport::id($args, 'survey'));
        if ($row === null) {
            return Decision::notFound();
        }
        $type = PolicySupport::str($args, 'context_type');
        $context = $type === '' ? null : ['type' => $type, 'id' => PolicySupport::id($args, 'context_id')];
        return self::allowIf(\Ork3::$Lib->survey->resultsAccess($actor, $row, $context) !== null);
    }
}
