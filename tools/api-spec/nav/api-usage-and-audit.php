<?php

declare(strict_types=1);

// Navigation manifest tag (DOC-IA). Operations in workflow order: find, create, read, update, lifecycle, remove.
// The explorer shows one path's methods together, in the order GET, PUT, POST, DELETE, PATCH (lint NAV-04).

return [
    'name' => 'API usage and audit',
    'description' => 'For ORK admins watching the API. [Usage over a window](op:getAdminApiUsage), [one key\'s usage](op:getAdminApiUsageKey), [usage of the older JSON service](op:getAdminApiUsageV1) and [the community-app versions in use](op:listAdminAppVersions) show who calls what. '
        . '[The v2 API audit log](op:listAdminApiAudit) and [the danger audit log](op:listAdminAuditLog), filtered by [its methods](op:listAdminAuditLogMethods), record sensitive actions.',
    'operations' => [
        'getAdminApiUsage',
        'getAdminApiUsageKey',
        'getAdminApiUsageV1',
        'listAdminAppVersions',
        'listAdminApiAudit',
        'listAdminAuditLog',
        'listAdminAuditLogMethods',
    ],
];
