<?php

/**
 * ImpSuite's cross-module hooks: the takedown push, the park-transfer loop,
 * profile links and event actions (part of class ImpSuite; see
 * class.ImpSuite.php). Named without a second dot on purpose: startup.php
 * instantiates `class.X.php` files by name, and a trait cannot be
 * instantiated.
 *
 * The signatures are a frozen contract; the bodies are neutral until the
 * hooks task fills them.
 */
trait ImpSuiteHooks
{
    /** A library photo changed status (hidden, removed, active); tell every shipped provider. */
    public function photoStatusChanged(int $photoId, string $status): void
    {
    }

    /** How many module rows a park would carry into $newKingdomId. */
    public function parkRows(int $parkId, int $newKingdomId): int
    {
        return 0;
    }

    /** A park moved kingdoms; every provider re-homes or drops its rows. false = a provider failed. */
    public function parkTransferred(int $parkId, int $newKingdomId): bool
    {
        return true;
    }

    /** Rows for the kingdom/park profile: ['Key', 'Label', 'Icon', 'Route']. */
    public function profileLinks(int $k, int $p, int $uid): array
    {
        return [];
    }

    /** The event page's Promote menu rows. */
    public function eventActions(int $eventId): array
    {
        return [];
    }
}
