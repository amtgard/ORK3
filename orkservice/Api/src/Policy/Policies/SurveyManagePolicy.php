<?php

declare(strict_types=1);

namespace Ork\Api\Policy\Policies;

use Ork\Api\Kernel\Request;
use Ork\Api\Policy\ActorPolicy;
use Ork\Api\Policy\Decision;
use Ork\Api\Policy\PolicySupport;

/** Survey::canManage on the survey row's own scope (loaded with Survey::getRow, never taken from the request). */
final class SurveyManagePolicy extends ActorPolicy
{
    public const NAME = 'survey.manage';

    /** Declared arguments (checked by PolicyEngine; see plan 3.6). */
    public const ARGS = ['required' => ['survey'], 'optional' => []];

    protected function authorize(int $actor, array $args, Request $request): Decision
    {
        $row = \Ork3::$Lib->survey->getRow(PolicySupport::id($args, 'survey'));
        if ($row === null) {
            return Decision::notFound();
        }
        return self::allowIf((bool)\Ork3::$Lib->survey->canManage($actor, $row));
    }
}
