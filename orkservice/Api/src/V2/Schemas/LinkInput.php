<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** One external link in the `links` list of an occurrence write. Attributes only. */
#[OA\Schema(
    schema: 'LinkInput',
    description: 'An external link shown on the occurrence: a web page (http or https) or an email address (mailto).',
    required: ['title', 'url'],
    additionalProperties: false,
    example: ['title' => 'Facebook event', 'url' => 'https://example.org/e/1', 'icon' => 'fab fa-facebook'],
    properties: [
        new OA\Property(property: 'title', type: 'string', description: 'Link label, 1 to 100 characters.', minLength: 1, maxLength: 100),
        new OA\Property(property: 'url', type: 'string', format: 'uri', description: 'Link target: an http, https or mailto address, up to 500 characters.', maxLength: 500),
        new OA\Property(property: 'icon', type: 'string', description: 'Icon to show, as the occurrence reads give it: `fab fa-facebook`, `fab fa-discord`, `fas fa-globe`, `far fa-clipboard`, `fas fa-link` or `fas fa-ticket-alt`. Default `fas fa-link`.', pattern: '^(fab fa-facebook|fab fa-discord|fas fa-globe|far fa-clipboard|fas fa-link|fas fa-ticket-alt)$', maxLength: 20, default: 'fas fa-link'),
    ]
)]
final class LinkInput
{
}
