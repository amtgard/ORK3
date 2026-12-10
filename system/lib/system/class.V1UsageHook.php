<?php

/**
 * v1 usage recording (API v2 Phase 5, V-02): one ork_api_usage row per
 * dispatched v1 call, alongside the untouched ork_api_tally write.
 *
 * Client comes from V1ClientLabel (same-origin website calls are 'ORK-Web').
 * The key is 0 unless an earlier hook put one in V1Hooks context 'key_id'; the
 * status is the hook outcome unless a refusing hook put the real HTTP status
 * (401, 429) in context 'http_status'.
 * Registered last so it can see what the other hooks resolved.
 */
class V1UsageHook
{
    public function after_dispatch(string $class, string $method, float $seconds, int $outcome): void
    {
        try {
            $usage = (isset(Ork3::$Lib) && isset(Ork3::$Lib->apiusage) && Ork3::$Lib->apiusage instanceof ApiUsage)
                ? Ork3::$Lib->apiusage
                : new ApiUsage();
            $usage->record_call(
                1,
                (int)V1Hooks::context('key_id', 0),
                V1ClientLabel::resolve($_SERVER),
                $class . '/' . $method,
                (int)V1Hooks::context('http_status', 0) ?: $outcome,
                (int)round(max(0, $seconds) * 1000)
            );
        } catch (Throwable $e) {
            // Usage statistics must never cost a caller their response.
        }
    }
}
