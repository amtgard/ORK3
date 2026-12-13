<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** R-21 admin read schema. Attributes only; every property is admin tier (the routes are admin-only). */
#[OA\Schema(
    schema: 'AdminAuditMethod',
    description: 'A domain method that has at least one row in the danger audit log.',
    properties: [
        new OA\Property(property: 'method_call', type: 'string', description: 'The method name, usable as the `method` filter of the audit log.', example: 'Player/SetBan', x: ['ork-visibility' => 'admin']),
    ]
)]
final class AdminAuditMethod
{
}
