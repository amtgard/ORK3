<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/survey-markdown-previews (W-18.4). Attributes only. */
#[OA\Schema(
    schema: 'SurveyMarkdownInput',
    description: 'Survey copy to render.',
    required: ['markdown'],
    additionalProperties: false,
    example: ['markdown' => '## Welcome\n\nThanks for **taking part**.'],
    properties: [
        new OA\Property(property: 'markdown', type: 'string', maxLength: 20000, description: 'The Markdown to render, at most 20,000 characters; blockquotes and lists nested deeper than 8 levels are 422. The whole request body is at most 64 KiB (413 beyond that).', example: '## Welcome'),
    ]
)]
final class SurveyMarkdownInput
{
}
