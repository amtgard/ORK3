<?php

/**
 * Negative fixture for BridgeIsolationTest: an Api* class whose public method
 * has no underscore, so the v1 JSON bridge would expose it. Never loaded by
 * the application; the isolation check must reject it.
 */
class ApiBadExample extends Ork3
{
    public function listSecrets(): array
    {
        return [];
    }
}
