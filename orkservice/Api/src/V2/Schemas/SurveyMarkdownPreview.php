<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Result of POST /v2/survey-markdown-previews (W-18.4). Attributes only. */
#[OA\Schema(
    schema: 'SurveyMarkdownPreview',
    description: 'Survey copy rendered to HTML exactly as respondents see it.',
    properties: [
        new OA\Property(property: 'html', type: 'string', description: 'The rendered HTML: raw HTML in the Markdown is escaped, and an image is kept only when it is one uploaded to a survey (any other image shows as its alt text).', example: '<h2>Welcome</h2>', x: ['ork-visibility' => 'authenticated']),
    ]
)]
final class SurveyMarkdownPreview
{
}
