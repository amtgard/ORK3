<?php

/**
 * Thin pass-through to WaiverBulkExpire (system/lib/ork3/class.WaiverBulkExpire.php):
 * the selective Expire Waivers tool. No SQL and no business logic here.
 */
class Model_WaiverBulkExpire extends Model
{
    public function can_run(int $uid, string $scope, int $scopeId): bool
    {
        return WaiverBulkExpire::canRun($uid, $scope, $scopeId);
    }

    public function preview(int $uid, string $scope, int $scopeId, array $in): array
    {
        return WaiverBulkExpire::preview($uid, $scope, $scopeId, $in);
    }

    public function execute(int $uid, string $scope, int $scopeId, array $in, ?int $expectedCount): array
    {
        return WaiverBulkExpire::execute($uid, $scope, $scopeId, $in, $expectedCount);
    }
}
