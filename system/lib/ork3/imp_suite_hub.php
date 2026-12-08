<?php

/**
 * ImpSuite's hub aggregate, handoff context and Mark posted (part of class
 * ImpSuite; see class.ImpSuite.php). Named without a second dot on purpose:
 * startup.php instantiates `class.X.php` files by name, and a trait cannot be
 * instantiated.
 *
 * The signatures are a frozen contract; the bodies are neutral until the hub
 * task fills them.
 */
trait ImpSuiteHub
{
    /** The Marketing home page for [k, p], in one call. */
    public function hub(int $k, int $p): array
    {
        return $this->fail('Not built yet.');
    }

    /**
     * The handoff context chip for a page of $targetModule opened with
     * handoff parameters ($params: plan, photo, event, size). null = no chip.
     */
    public function context(int $k, int $p, string $targetModule, array $params): ?array
    {
        return null;
    }

    /** Mark a Planner item posted from the hub (delegates to the Planner). */
    public function markPosted(int $k, int $p, int $itemId): array
    {
        return $this->fail('Not built yet.');
    }
}
